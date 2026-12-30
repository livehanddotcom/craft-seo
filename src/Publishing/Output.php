<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Route\MatchedElement;
use CraftCms\Cms\Site\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Events\TwigCreated;
use CraftCms\Cms\View\Events\PageTemplateRendered;
use CraftCms\Cms\View\Events\PageTemplateRendering;
use CraftCms\Cms\View\TemplateManager;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Str;
use LiveHand\Seo\Background\SiteState;
use LiveHand\Seo\Engine\Document\Image;
use LiveHand\Seo\Engine\Document\PageOverrides;
use LiveHand\Seo\Engine\Document\Robots;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Plugin;
use Twig\Markup;

final class Output
{
    public function handle(PageTemplateRendering|PageTemplateRendered|TwigCreated $event): void
    {
        if ($event instanceof TwigCreated && $event->templateMode === TemplateMode::Cp) {
            $event->twig->addExtension(new \LiveHand\Seo\Cp\CpExtension());
        }
        if ($event->templateMode !== TemplateMode::Site) {
            return;
        }

        FailSafe::run(function () use ($event) {
            if ($event instanceof TwigCreated) {
                $event->twig->addGlobal('livehandSeo', $this);
                $other = app(\CraftCms\Cms\Plugin\Plugins::class)->getPlugin('seo');
                if (!$other || !str_starts_with(strtolower($other::class), 'ether\\')) {
                    $event->twig->addGlobal('seo', $this);
                }
                return;
            }
            if ($event instanceof PageTemplateRendering) {
                request()->attributes->set('livehand.status', (int)($event->variables['statusCode'] ?? 200));
                return;
            }
            if (request()->attributes->get('livehand.placeholder')) {
                // Twig escapes it if a filter such as |trim has made it an ordinary string.
                $places = [HeadPlaceholder::HTML, e(HeadPlaceholder::HTML)];
                if (Str::contains($event->output, $places)) {
                    $event->output = str_replace($places, $this->finishedTags(), $event->output);
                }
            }
            if (!Plugin::settings()->autoInjectHead || request()->attributes->get('livehand.head')) {
                $event->output = $this->named($event->output);
                return;
            }
            if (($end = stripos($event->output, '</head>')) === false) {
                return;
            }
            $html = self::withoutTagsIn((string)$this->tags(page: $event->output), substr($event->output, 0, $end));
            if ($html !== '') {
                $event->output = substr_replace($event->output, $html."\n", $end, 0);
            }
        });
    }

    /**
     * Names a page without an entry after its main heading, where {{ seo.head }} has output its
     * tags. The heading comes later in the page, so the template got them without a name. Tags
     * which a template has changed stay the way it made them.
     */
    private function named(string $html): string
    {
        if (MatchedElement::get() || stripos($html, '<h1') === false) {
            return $html;
        }
        // A {% cache %} tag can have them from another visit.
        $unnamed = request()->attributes->get('livehand.tags') ?? (string)$this->tags(false);
        $position = $unnamed === '' ? false : strpos($html, $unnamed);

        return $position === false ? $html
            : substr_replace($html, (string)$this->tags(page: $html), $position, strlen($unnamed));
    }

    private static function withoutTagsIn(string $head, string $pageHead): string
    {
        $tags = [
            '~<title[\s>]~i' => '~<title>.*?</title>\n?~s',
            '~<meta\s[^>]*name=["\']description["\']~i' => '~<meta name="description"[^>]*>\n?~',
            '~<link\s[^>]*rel=["\']canonical["\']~i' => '~<link rel="canonical"[^>]*>\n?~',
        ];
        foreach ($tags as $onPage => $ours) {
            if (preg_match($onPage, $pageHead)) {
                $head = (string)preg_replace($ours, '', $head, 1);
            }
        }

        return $head;
    }

    /**
     * The tags, or a placeholder if the page has to be rendered for them. Then its own template goes
     * first: a plugin can add the script of its forms only once for each request, and a script which
     * is added while we render doesn't reach the page.
     */
    public function head(): Markup|HeadPlaceholder
    {
        request()->attributes->set('livehand.head', true);
        $tags = FailSafe::run(fn () => $this->tags(false) ?? (self::canWait() ? null : $this->tags()), '');
        if ($tags !== null) {
            request()->attributes->set('livehand.tags', $tags);

            return new Markup($tags, 'UTF-8');
        }
        request()->attributes->set('livehand.placeholder', true);

        return new HeadPlaceholder($this->finishedTags(...));
    }

    private function finishedTags(): string
    {
        return (string)FailSafe::run(fn () => $this->tags(), '');
    }

    /** Whether a placeholder can be used here. If so, no {% cache %} tag keeps it. */
    private static function canWait(): bool
    {
        $element = MatchedElement::get();
        if (!$element || !app(TemplateManager::class)->isRenderingPageTemplate() || request()->wantsJson()) {
            return false;
        }
        if (SiteState::dependsOnRequest($element->getSite())) {
            // Its pages are rendered for every visit, so a cache has to be able to keep them.
            return !PageCache::isInTag();
        }
        self::expire();

        return true;
    }

    /**
     * @param ?string $page The finished page. Without an entry it's named after its main heading.
     * @return ?string Null if the page has to be rendered for them, and may not be yet
     */
    private function tags(bool $canRender = true, ?string $page = null): ?string
    {
        $request = request();
        if ($request->isActionRequest() || $request->attributes->get('livehand.status', 200) !== 200) {
            return '';
        }
        $element = MatchedElement::get();
        $entry = $element instanceof Entry ? $element : null;
        $site = $entry?->getSite() ?? app(Sites::class)->getCurrentSite();
        PageCache::collect([PageCache::page((int)$entry?->id), PageCache::site((int)$site->id)], $entry);
        $isPreview = $entry && ($request->isPreview() || Pages::isDraft($entry));
        if ($element && !$isPreview && (!$entry || $entry->getStatus() !== Entry::STATUS_LIVE)) {
            return '';
        }
        $trigger = Cms::config()->routing->getPageTriggerParam();
        $number = $request->integer($trigger, 1);
        $changes = $request->attributes->get('livehand.overrides');
        $path = $entry ? '' : app(Sites::class)->getRequestPath($request, $site);
        if (!$isPreview && $number < 2 && !$changes instanceof PageOverrides && !self::isHidden()) {
            // Nearly every visit ends here. An entry takes one query, and other pages none.
            $head = $entry ? Views::head($entry, $canRender) : TemplatePages::head($site, $path, $page);
            if ($head !== null || $entry) {
                return $head;
            }
        }

        $made = match (true) {
            !$entry => [TemplatePages::document($site, $path, $page), false],
            !$isPreview => Views::tags($entry, $canRender),
            default => $canRender ? [(new Documents())->resolve(new Page($entry))->document, false] : null,
        };
        if (!$made) {
            return null;
        }
        [$document, $hasText] = $made;
        $url = $entry ? Pages::url($entry) : $document->canonical;
        if ($url && $number > 1) {
            $document = $document->forPage($number, $url, static fn (string $link) =>
                $link.(str_contains($link, '?') ? '&' : '?').rawurlencode($trigger).'='.$number);
        }
        if ($changes instanceof PageOverrides) {
            $document = $changes->applyTo($document);
        }

        return Rendered::html(self::forEnvironment($document), $hasText, (string)$url);
    }

    public static function forEnvironment(SeoDocument $document): SeoDocument
    {
        return self::isHidden() ? $document->withRobots(Robots::noindex()) : $document;
    }

    /** Whether search engines must stay away, because this isn't production. */
    private static function isHidden(): bool
    {
        $settings = Plugin::settings();

        return $settings->noindexNonProduction && !app()->environment($settings->productionEnvironments);
    }

    /** Nobody may keep this response, not even on a route which collects no cache tags. */
    public static function expire(): void
    {
        PageCache::expire();
        request()->attributes->set('livehand.uncacheable', true);
    }

    private const KEYS = [
        'title', 'description', 'socialTitle', 'socialDescription',
        'canonical', 'noindex', 'nofollow', 'image',
    ];

    private function overrides(string $call): PageOverrides
    {
        $request = request()->attributes;
        if ($request->get('livehand.head')) {
            $this->problem("{$call} was called after {{ seo.head }} was output, so it has no effect. Call it before.");
            return new PageOverrides();
        }
        if (!$request->has('livehand.overrides')) {
            $request->set('livehand.overrides', new PageOverrides());
        }

        return $request->get('livehand.overrides');
    }

    public function set(array $values): void
    {
        $overrides = $this->overrides('seo.set()');

        foreach ($values as $key => $value) {
            if (!in_array($key, self::KEYS, true)) {
                $this->problem(sprintf('seo.set() has no "%s" key. Use one of: %s.', $key, implode(', ', self::KEYS)));
                continue;
            }

            match ($key) {
                'title' => $overrides->setTitle(self::text($value)),
                'description' => $overrides->setDescription(self::text($value)),
                'socialTitle' => $overrides->setSocialTitle(self::text($value)),
                'socialDescription' => $overrides->setSocialDescription(self::text($value)),
                'canonical' => $this->setCanonical($overrides, $value),
                'noindex' => $overrides->setIndexing($value === null ? null : !$value, null),
                'nofollow' => $overrides->setIndexing(null, $value === null ? null : !$value),
                'image' => $overrides->setImage($this->image($value)),
            };
        }
    }

    public function addJsonLd(array $node): void
    {
        if (!$this->overrides('seo.addJsonLd()')->addJsonLd($node)) {
            $this->problem('seo.addJsonLd() needs an "@type", and takes at most ' . PageOverrides::MAX_JSON_LD_NODES . ' nodes a page.');
        }
    }

    public function removeJsonLd(string $type): void
    {
        $this->overrides('seo.removeJsonLd()')->removeJsonLd($type);
    }

    private function setCanonical(PageOverrides $overrides, mixed $value): void
    {
        $url = self::text($value);
        if ($url !== null && !preg_match('#^https?://#i', $url)) {
            $this->problem('seo.set() canonical must be a full URL starting with http:// or https://.');
            return;
        }
        $overrides->setCanonical($url);
    }

    private function image(mixed $value): ?Image
    {
        if ($value === null) {
            return null;
        }
        $site = app(Sites::class)->getCurrentSite();
        if ($value instanceof Asset) {
            return Page::assetImage($value, $site, true);
        }
        $url = (string)self::text($value);
        if (str_starts_with($url, '/')) {
            $url = Url::absoluteUrl($url, (string)$site->getBaseUrl());
        }
        if (!preg_match('~^https?://~i', $url)) {
            $this->problem('seo.set() image must be an asset or an image URL.');
            return null;
        }

        return new Image($url);
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim(is_scalar($value) || $value instanceof \Stringable ? (string)$value : '');

        return $text !== '' ? $text : null;
    }

    private function problem(string $message): void
    {
        if (config('app.debug')) {
            throw new \InvalidArgumentException($message);
        }
        logger()->warning($message);
    }
}
