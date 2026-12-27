<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Site\Sites;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Engine\Redirect\RedirectUrl;
use CraftCms\Cms\Entry\Elements\Entry;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\Llms;
use LiveHand\Seo\Publishing\Lookups;
use LiveHand\Seo\Publishing\Markdown;
use LiveHand\Seo\Publishing\Rules;
use LiveHand\Seo\Redirects\Redirects;

final class FullTextController extends Screen
{
    public function index()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $types = array_values(app(FullText::class)->types());

        return $this->screen('llms-txt', Text::t('Full text for AI tools'))->addCrumb('llms.txt','livehand/seo/llms-txt')
            ->contentTemplate('livehand-seo/full-text/_index', [
            'pageTypes' => array_values(array_filter($types, static fn(array $type): bool => !$type['isBlock'])),
            'blockTypes' => array_values(array_filter($types, static fn(array $type): bool => $type['isBlock'])),
            'markdownOn' => Rules::hasMarkdown(),
            'handwrittenSites' => app(Llms::class)->handwrittenSites(),
            'fullOn' => Feature::LlmsTxt->enabled() && Feature::LlmsFullTxt->enabled() && Plugin::settings()->llmsTxtEnabled && Plugin::settings()->llmsFullTxt,
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin() && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'readOnly' => !app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
        ]);
    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        if (!app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges) {
            throw new AccessDeniedHttpException('The fields can only be changed where admin changes are allowed.');
        }
        $fullText = app(FullText::class);
        $fullText->save($fullText->submitted((array)request()->input('fields', [])));

        $message = Text::t('Fields saved.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/full-text')->with('success', $message);
    }

    public function preview()
    {
        Gate::authorize(Plugin::PERMISSION_SETTINGS);
        $address = trim(Input::text(request()->input('address')));
        $element = $address !== '' ? $this->byAddress($address) : $this->newest(Input::text(request()->input('type')));
        $user = \CraftCms\Cms\currentUserElement();
        if ($element === null || $user === null || !$element->canView($user)) {
            return $this->asFailure($address !== ''
                ? Text::t('No page of yours at this address.')
                : Text::t('There’s no live page of this type yet.'));
        }

        $fullText = app(FullText::class);
        $types = $fullText->types();

        $uid = $element->getType()->uid;
        $documents = new Documents();
        $page = $documents->page($element);
        $document = $documents->resolve($page)->document;
        $choices = $fullText->submitted((array)request()->input('fields', []));
        $markdown = new Markdown($page,$choices);
        $text = $markdown->build($document,$documents->defaults);
        $selected = $markdown->selected($element);
        $names = static fn(bool $chosen): array => array_column(array_filter(
            $types[$uid]['fields'] ?? [],
            static fn(array $field): bool => in_array($field['handle'],$selected,true) === $chosen,
        ), 'name');

        return response()->json([
            'title' => (string)$element->title,
            'url' => (string)$element->getUrl(),
            'markdownUrl' => Markdown::markdownUrl((string)$element->getUrl()),
            'published' => $text !== null,
            'hidden' => $text === null && !empty($choices[$uid]),
            'text' => $text?->toMarkdown() ?? '',
            'included' => $names(true),
            'left' => $names(false),
        ]);
    }

    private function byAddress(string $address): ?Entry
    {
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $site = $sites->getPrimarySite();
        $path = RedirectPath::normalizeKeepCase($address);
        if (RedirectPath::isAbsolute($address)) {
            $located = RedirectUrl::locate($address, Redirects::siteUrls());
            if ($located === null) {
                return null;
            }
            [$site, $path] = [$sites->getSiteById((int)$located[0]), RedirectPath::normalizeKeepCase($located[1])];
        }
        return Lookups::entryAt($site->id, $path);
    }

    private function newest(string $uid): ?Entry
    {
        $type = app(\CraftCms\Cms\Entry\EntryTypes::class)->getEntryTypeByUid($uid);
        if ($type === null) {
            return null;
        }
        $query = Entry::find()->typeId($type->id)->whereNotNull('elements_sites.uri')->orderByDesc('entries.postDate');
        return (clone $query)->siteId(app(Sites::class)->getPrimarySite()->id)->one() ?? $query->site('*')->one();
    }
}
