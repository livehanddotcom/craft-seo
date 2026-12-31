<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use Closure;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Middleware\ResolveSite;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Sections;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Sites;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Background\CheckPages;
use LiveHand\Seo\Background\IndexNow;
use LiveHand\Seo\Cp\Crawl;
use LiveHand\Seo\Cp\SiteFiles;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Llms\LlmsFullTxtWriter;
use LiveHand\Seo\Engine\Llms\LlmsGroup;
use LiveHand\Seo\Engine\Llms\LlmsLink;
use LiveHand\Seo\Engine\Llms\LlmsSettings;
use LiveHand\Seo\Engine\Llms\LlmsTxtBuilder;
use LiveHand\Seo\Engine\Llms\LlmsTxtWriter;
use LiveHand\Seo\Engine\Markdown\MarkdownPage;
use LiveHand\Seo\Engine\SiteFiles\SiteFile;
use LiveHand\Seo\Engine\Sitemap\CustomUrls;
use LiveHand\Seo\Engine\Sitemap\NewsArticle;
use LiveHand\Seo\Engine\Sitemap\NewsSitemap;
use LiveHand\Seo\Engine\Sitemap\SitemapFile;
use LiveHand\Seo\Engine\Sitemap\SitemapRow;
use LiveHand\Seo\Engine\Sitemap\SitemapXml;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Plugin;

/**
 * The files at fixed addresses. This is middleware for the addresses at which no route
 * of the site answers. What we don't have, or what's turned off, is left to the site.
 */
final class Files
{
    public const SIZE = 2000;
    /** Nested entries which have an address of their own. */
    private const NESTED = 'type-entry';
    /** The names of our sitemaps in /sitemaps/. A site can have more of its own there. */
    private const SITEMAPS = 'news|(custom|'.self::NESTED.'|entries-(\w+))-([1-9][0-9]{0,7})';
    private const ROBOTS = 'robots.txt';
    /** Where security.txt was before RFC 9116 */
    private const OLD_SECURITY = 'security.txt';

    public function __construct(private readonly Sites $sites, private readonly Sections $sections,
        private readonly ProjectConfig $config, private readonly SitemapXml $xml) {}

    /** Our file comes before an entry or a template of the site. */
    public function handle(Request $request, Closure $next): mixed
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }
        $site = $this->sites->getCurrentSite();
        $path = $this->sites->getRequestPath($request);
        // robots.txt belongs to a host, whatever sites are there.
        $body = FailSafe::run(fn () => ResolveSite::requestPath($request) === self::ROBOTS
            ? $this->robotsTxt(app(Crawl::class)->siteAt($request) ?? $site) : $this->read($site, $path), false);
        if ($body === null) {
            return $next($request);
        }
        $isXml = str_ends_with($path, '.xml');
        // These are for machines. Nobody should find them in a search.
        $headers = $isXml || str_starts_with($path, 'llms') ? ['X-Robots-Tag' => 'noindex'] : [];
        if ($body === false) {
            // Not an empty file, which a crawler would keep.
            return response('', 503, $headers + ['Retry-After' => '60', 'Cache-Control' => 'no-store']);
        }
        // Nothing clears them from a shared cache, so a lifetime which the site gives its pages isn't for these.
        $headers['Cache-Control'] = 'no-cache, private';
        if ($path === self::OLD_SECURITY) {
            return redirect(app(SiteFiles::class)->url($site, SiteFile::Security), 301, $headers);
        }
        $response = response($body, 200, $headers + ['Content-Type' => ($isXml ? 'application/xml' : 'text/plain').'; charset=UTF-8']);
        // A crawler which has this version already only gets a 304.
        $response->setEtag(md5($body))->isNotModified($request);

        return $response;
    }

    /**
     * One of our files, by its address below the site's.
     *
     * @return string|false|null Null if we have none there, false if it isn't ready yet
     */
    public function read(Site $site, string $path): string|false|null
    {
        return match (true) {
            $path === 'sitemap.xml' => $this->indexXml($site),
            $path === self::ROBOTS => app(SiteFiles::class)->isAtHostRoot($site) ? $this->robotsTxt($site) : null,
            $path === 'llms.txt' => $this->llmsTxt($site, false),
            $path === 'llms-full.txt' => $this->llmsTxt($site, true),
            preg_match('~^sitemaps/(.+)\.xml$~D', $path, $match) === 1 => $this->sitemapXml($site, $match[1]),
            default => self::siteFileText($site, $path) ?? self::indexNowKey($path),
        };
    }

    private static function url(Site $site, string $path): string
    {
        return rtrim((string)$site->getBaseUrl(), '/').'/'.$path;
    }

    private function custom(Site $site): array
    {
        return (array)$this->config->get('livehandSeo.sitemaps.'.$site->uid);
    }

    /**
     * What's in custom-1.xml and so on: the addresses people and modules add, then the listed
     * pages without an entry. Each once, as somebody can have added such a page here before.
     *
     * @return list<SitemapRow>
     */
    public function customRows(Site $site): array
    {
        $rows = [];
        $urls = [...($this->custom($site)['urls'] ?? []), ...app(\LiveHand\Seo\Cp\Sitemaps::class)->registeredUrls($site)];
        foreach ([...CustomUrls::rows($urls, $site->getBaseUrl()), ...PageList::sitemapRows($site)] as $row) {
            $rows[rtrim($row->loc, '/')] ??= $row;
        }

        return array_values($rows);
    }

    /**
     * A site's pages by section. Each section has its own sitemap files, and so do
     * nested entries which have an address of their own.
     *
     * @return list<array{key: string, name: string, label: string, section: ?Section, count: int, lastModified: ?DateTimeImmutable, urls: list<string>}>
     */
    public function groups(Site $site): array
    {
        $latest = DB::connection()->getQueryGrammar()->wrap('p.lastModified');
        $groups = [];
        foreach (Pages::listed($site->id)->groupBy('n.sectionId')->select('n.sectionId')
            ->selectRaw("count(*) as total, MAX($latest) as latest")->get() as $row) {
            $section = $row->sectionId ? $this->sections->getSectionById((int)$row->sectionId) : null;
            if ($row->sectionId && !$section) {
                // It was deleted a moment ago.
                continue;
            }
            $name = $section ? "entries-$section->handle" : self::NESTED;
            $groups[] = [
                'key' => $section ? "section:$section->uid" : 'elementType:entry',
                'name' => $name,
                'label' => $section ? Text::name($section->name) : Entry::displayName(),
                'section' => $section,
                'count' => (int)$row->total,
                'lastModified' => self::utc($row->latest),
                'urls' => array_map(static fn (int $page) => self::url($site, "sitemaps/$name-$page.xml"),
                    range(1, (int)ceil($row->total / self::SIZE))),
            ];
        }
        usort($groups, static fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $groups;
    }

    /**
     * Part of a section, in the order of its sitemap files.
     *
     * @param ?int $sectionId Null for nested entries
     */
    public function pages(Site $site, ?int $sectionId, int $offset, int $limit): Collection
    {
        // Find the pages first, and only then read their stored text.
        $ids = Pages::listed($site->id)->where('n.sectionId', $sectionId)->orderBy('p.elementId')
            ->offset($offset)->limit($limit)->pluck('p.elementId')->all();

        return DB::table(Pages::TABLE)->where('siteId', $site->id)->whereIntegerInRaw('elementId', $ids)
            ->whereNotNull('sitemap')->orderBy('elementId')->get(['elementId', 'url', 'lastModified', 'sitemap']);
    }

    private static function utc(?string $date): ?DateTimeImmutable
    {
        return $date ? new DateTimeImmutable($date, new DateTimeZone('UTC')) : null;
    }

    private function indexXml(Site $site): ?string
    {
        if (!Plugin::settings()->sitemapsEnabled) {
            return null;
        }
        $files = [];
        foreach ($this->groups($site) as $group) {
            foreach ($group['urls'] as $url) {
                $files[] = new SitemapFile($url, $group['lastModified']);
            }
        }
        $news = $this->articles($site);
        if ($news !== null) {
            $files[] = new SitemapFile(self::url($site, 'sitemaps/news.xml'), $news[0]->publicationDate ?? null);
        }
        foreach (array_chunk($this->customRows($site), self::SIZE) as $n => $rows) {
            $dates = array_filter(array_column($rows, 'lastModified'));
            $files[] = new SitemapFile(self::url($site, 'sitemaps/custom-'.($n + 1).'.xml'), $dates ? max($dates) : null);
        }

        return $this->xml->index([...$files, ...CustomUrls::sitemapFiles($this->custom($site)['sitemaps'] ?? [], $site->getBaseUrl())]);
    }

    public function articles(Site $site): ?array
    {
        if (!Feature::NewsSitemap->enabled()) {
            return null;
        }
        $sections = $this->config->get('livehandSeo.newsSitemap.sections') ?? [];
        $ids = [];
        foreach ($sections as $uid) {
            $section = $this->sections->getSectionByUid($uid);
            if ($section && $section->type !== SectionType::Single && ($section->getSiteSettings()[$site->id]->hasUrls ?? false)) {
                $ids[] = $section->id;
            }
        }
        if (!$ids) {
            return null;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return NewsSitemap::select(Pages::listed($site->id)->whereIntegerInRaw('n.sectionId', $ids)
            ->where('n.postDate', '>=', NewsSitemap::cutoff($now))->orderByDesc('n.postDate')->limit(NewsSitemap::MAX_ARTICLES)
            ->get(['p.url', 's.title', 'n.postDate'])
            ->map(static fn (object $row) => new NewsArticle($row->url, (string)$row->title, self::utc($row->postDate))), $now);
    }

    private function sitemapXml(Site $site, string $name): ?string
    {
        if (!Plugin::settings()->sitemapsEnabled) {
            return null;
        }
        if ($name === 'news') {
            $articles = $this->articles($site);
            $publication = $this->config->get('livehandSeo.newsSitemap.names.'.$site->uid) ?? app(\LiveHand\Seo\Cp\NewsSitemap::class)->defaultName($site);

            return $articles === null ? null : $this->xml->news($articles, $publication, NewsSitemap::language($site->language));
        }
        if (!preg_match('/^(?:'.self::SITEMAPS.')$/D', $name, $match)) {
            return null;
        }
        $offset = ((int)$match[3] - 1) * self::SIZE;
        if ($match[1] === 'custom') {
            $rows = array_slice($this->customRows($site), $offset, self::SIZE);

            return $rows ? $this->xml->urlset($rows) : null;
        }
        $section = $match[2] !== '' ? $this->sections->getSectionByHandle($match[2]) : null;
        if ($match[2] !== '' && !$section) {
            return null;
        }
        $urls = $this->pages($site, $section?->id, $offset, self::SIZE)->pluck('sitemap')->all();

        return $urls ? $this->xml->urlsetOf($urls) : null;
    }

    /** The one of a site's host. Crawlers only read it at the root of a host, even if there's no site there. */
    public function robotsTxt(Site $site): ?string
    {
        return Plugin::settings()->robotsTxtEnabled ? app(Crawl::class)->robotsTxt($site) : null;
    }

    private static function siteFileText(Site $site, string $path): ?string
    {
        $files = app(SiteFiles::class);
        $file = $path === self::OLD_SECURITY ? SiteFile::Security
            : array_find(SiteFile::cases(), static fn (SiteFile $file) => $file->path() === $path);

        return $file && Feature::SiteFiles->enabled() && $files->isAtHostRoot($site) ? $files->text($site, $file) : null;
    }

    /** The file which proves to search engines that notices come from this site. */
    private static function indexNowKey(string $path): ?string
    {
        $key = app(IndexNow::class)->key();

        return $path === "$key.txt" ? $key : null;
    }

    /** @return ?array{string, string} The page whose Markdown version has this address below the site's, and its canonical URL */
    public function markdown(Site $site, string $path): ?array
    {
        $uri = Rules::hasMarkdown() ? Markdown::pageUri($path) : null;
        $page = $uri === null ? null : Lookups::entryAt((int)$site->id, $uri);

        return $page?->getRoute() !== null ? Views::markdown($page) : null;
    }

    private function llmsTxt(Site $site, bool $isFull): string|false|null
    {
        $settings = Plugin::settings();
        if (!$settings->llmsTxtEnabled || !Feature::LlmsTxt->enabled()
            || ($isFull && (!$settings->llmsFullTxt || !Feature::LlmsFullTxt->enabled()))) {
            return null;
        }
        $choices = app(Llms::class)->settings($site);
        if ($choices->isCustom()) {
            return $isFull ? null : LlmsTxtWriter::custom($choices->custom);
        }

        return $this->buildLlms($site, $choices, $isFull);
    }

    /** @return string|false False while the pages' text is being made again under new rules */
    public function buildLlms(Site $site, LlmsSettings $settings, bool $isFull = false): string|false
    {
        $llms = app(Llms::class);
        $groups = $pages = [];
        $available = $llms->groups($site);
        $policy = $isFull ? Rules::text() : null;
        $isOutdated = false;
        foreach ($settings->arrange(array_keys($available)) as $choice) {
            if (!$choice->include) {
                continue;
            }
            $group = $available[$choice->key];
            $links = [];
            foreach ($llms->pages($site, $choice, $group) as $row) {
                $links[] = new LlmsLink((string)$row->title, $row->url, Pages::decode($row->document)['description'] ?? '');
                if (!$isFull) {
                    continue;
                }
                // Only text made under the current rules, from the page as it is now.
                if ($row->policy !== $policy) {
                    $isOutdated = true;
                } elseif ($row->source === $row->dateUpdated && ($text = Pages::decode($row->text))) {
                    $pages[] = new MarkdownPage(...$text);
                }
            }
            if ($links) {
                $groups[] = new LlmsGroup($choice->key, $group['name'], $links);
            }
        }
        // A page which can't be rendered keeps its old text. Don't wait for that one.
        if ($isOutdated && CheckPages::isWaiting()) {
            return false;
        }
        $file = LlmsTxtBuilder::build($settings, (new Defaults())->siteName($site), $groups, $llms->homeDescription($site),
            \CraftCms\Cms\t('More', category: 'livehand-seo', locale: $site->getLanguage()));

        return $isFull ? LlmsFullTxtWriter::write($file, $pages) : LlmsTxtWriter::write($file);
    }
}
