<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use LiveHand\Seo\Feature;
use CraftCms\Cms\Element\Events\ElementEditorPayloadResolving;
use CraftCms\Cms\Element\Events\ElementSidebarHtmlResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Field\FieldHtml;
use LiveHand\Seo\Plugin;
use LiveHand\Seo\Redirects\Redirects;

use function CraftCms\Cms\template;

final class Sidebar
{
    public function handle(ElementSidebarHtmlResolving|ElementEditorPayloadResolving $event): void
    {
        FailSafe::run(function () use ($event) {
            $entry = $event->element;
            if (!$entry instanceof Entry || !$entry->id || !Pages::isPage($entry) || $entry->getIsRevision()) {
                return;
            }
            $panel = template('livehand-seo/_sidebar/checks', [
                'findings' => app(Documents::class)->preview($entry)['findings'],
                'hasField' => FieldPath::seo($entry->getFieldLayout()?->getVisibleCustomFields($entry)) !== null,
                'shown' => 3,
                'page' => FieldHtml::page($entry),
            ], TemplateMode::Cp);
            if (Feature::Redirects->enabled() && Gate::allows(Plugin::PERMISSION_REDIRECTS) && !$entry->getIsUnpublishedDraft()) {
                $panel .= FailSafe::run(fn () => $this->redirects($entry), '');
            }
            if ($event instanceof ElementSidebarHtmlResolving) {
                $event->html .= $panel;
            } else {
                $event->data['metadataHtml'] = ($event->data['metadataHtml'] ?? '').$panel;
            }
        });
    }

    private function redirects(Entry $element): string
    {
        $canonical = $element->getIsCanonical() ? $element : $element->getCanonical();
        $context = app(Redirects::class)->inContext($canonical);
        $siteHandle = $canonical->getSite()->handle;
        $uri = (string)$canonical->uri;

        return template('livehand-seo/redirects/_sidebar', [
            'total' => $context['total'],
            'rows' => array_map(static fn(array $row): array => [
                'id' => (int)$row['id'],
                'source' => '/' . $row['source'],
                'statusCode' => (int)$row['statusCode'],
                'automatic' => $row['elementId'] !== null,
                'enabled' => (bool)$row['enabled'],
                'hitCount' => (int)$row['hitCount'],
                'allSites' => $row['siteId'] === null,
            ], $context['rows']),
            'shadowed' => $context['shadowed'] !== null ? ['id' => (int)$context['shadowed']['id'], 'source' => '/' . $context['shadowed']['source']] : null,
            'allUrl' => Url::cpUrl('livehand/seo/redirects', ['element' => $canonical->id, 'forSite' => $siteHandle]),
            'addUrl' => Url::cpUrl('livehand/seo/redirects/new', [
                'destination' => $uri === '__home__' ? '/' : $uri,
                'siteId' => $canonical->siteId,
                'from' => 'element:' . $canonical->id,
            ]),
            'serving' => Plugin::settings()->redirectsEnabled,
            'canChangeSettings' => \CraftCms\Cms\currentUser()?->isAdmin()
                && app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges,
            'links' => \Illuminate\Support\Facades\Route::has('livehand-seo.redirects'),
        ], TemplateMode::Cp);
    }
}
