<?php

declare(strict_types=1);

namespace LiveHand\Seo\Api;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Gql\Events\GqlTypeFieldsResolving;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Gql\Queries\Query;
use CraftCms\Cms\Gql\Resolvers\Elements\Entry as EntryResolver;
use CraftCms\Cms\Site\Sites;
use GraphQL\Deferred;
use GraphQL\Type\Definition\Type;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Redirect\RedirectUrl;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Publishing\FieldPath;
use LiveHand\Seo\Publishing\Output;
use LiveHand\Seo\Publishing\PageCache;
use LiveHand\Seo\Publishing\Pages;
use LiveHand\Seo\Publishing\TemplatePages;
use LiveHand\Seo\Redirects\RedirectChecks;
use LiveHand\Seo\Redirects\Redirects;

final class GraphQl extends Query
{
    public const FIELD = 'livehandSeo';

    /** The schema component for the `livehandSeo` query. */
    public const COMPONENT = 'livehandSeo';

    /** The `livehandSeoRedirect` query and its schema component. */
    public const REDIRECT_FIELD = 'livehandSeoRedirect';
    public const REDIRECTS_COMPONENT = 'livehandSeoRedirects';

    public function handle(GqlSchemaComponentsResolving|GqlTypeFieldsResolving $event): void
    {
        if (!Feature::GraphQl->enabled()) {
            return;
        }
        if ($event instanceof GqlTypeFieldsResolving) {
            if ($event->typeName === 'EntryInterface') {
                $event->fields[self::FIELD] = self::elementField(self::FIELD);
            }
            return;
        }
        $event->queries[Text::t('LiveHand SEO')] = [
            self::COMPONENT.':read' => ['label' => Text::t('Query SEO tags by URI')],
            self::REDIRECTS_COMPONENT.':read' => ['label' => Text::t('Query redirects by URI')],
        ];
    }

    public static function getQueries(bool $checkToken = true): array
    {
        $queries = [];
        if (!Feature::GraphQl->enabled()) {
            return [];
        }
        if (Feature::Redirects->enabled() && GqlHelper::canSchema(self::REDIRECTS_COMPONENT)) {
            $queries[self::REDIRECT_FIELD] = [
                'name' => self::REDIRECT_FIELD,
                'type' => Types::redirect(),
                'args' => [
                    'uri' => [
                        'name' => 'uri',
                        'type' => Type::nonNull(Type::string()),
                        'description' => 'The address that wasn’t found, e.g. `old/page?ref=mail`.',
                    ],
                    'site' => [
                        'name' => 'site',
                        'type' => Type::string(),
                        'description' => 'The site’s handle; the current site when left out.',
                    ],
                ],
                'description' => 'The LiveHand SEO redirect for an address, for a headless front end to answer its 404s with; null when there’s none. Craft’s own config/craft/redirects.php isn’t included.',
                'resolve' => static fn(mixed $root, array $arguments): ?array => self::resolveRedirect((string)$arguments['uri'], $arguments['site'] ?? null),
            ];
        }
        if (GqlHelper::canSchema(self::COMPONENT)) {
            $queries[self::FIELD] = [
                'name' => self::FIELD,
                'type' => Types::document(),
                'args' => [
                    'uri' => [
                        'name' => 'uri',
                        'type' => Type::nonNull(Type::string()),
                        'description' => 'The page’s URI, e.g. `blog/hello-world`; an empty string for the homepage.',
                    ],
                    'site' => [
                        'name' => 'site',
                        'type' => Type::string(),
                        'description' => 'The site’s handle; the current site when left out.',
                    ],
                ],
                'description' => 'A page’s SEO tags by its URI. For an element’s URI, that element’s (null if the schema can’t query it, or it isn’t live); otherwise the site’s defaults for that path.',
                'resolve' => static fn(mixed $root, array $arguments): Deferred|SeoDocument|null => self::resolveUri((string)$arguments['uri'], $arguments['site'] ?? null),
            ];
        }
        return $queries;
    }

    /**
     * The field for an element's SEO tags: on element types, and the SEO
     * field's own (see SeoField::getContentGqlType()).
     *
     * @return array<string, mixed>
     */
    public static function elementField(string $name): array
    {
        return [
            'name' => $name,
            'type' => Types::document(),
            'description' => 'The page’s SEO tags (LiveHand SEO); null for elements without a URL.',
            'resolve' => static function (mixed $source): ?Deferred {
                $entry = $source instanceof ElementInterface ? FieldPath::entry($source) : null;

                return $entry && self::inSchema($entry) ? app(DocumentLoader::class)->load($entry) : null;
            },
        ];
    }

    /** @return array{statusCode: int, destination: string|null, gone: bool}|null */
    private static function resolveRedirect(string $uri, ?string $siteHandle): ?array
    {
        $sites = app(Sites::class);
        $site = $siteHandle !== null ? $sites->getSiteByHandle($siteHandle) : $sites->getCurrentSite();
        if ($site === null || !GqlHelper::canSchema("sites.{$site->uid}", 'read')) {
            return null;
        }
        $query = '';
        if (($mark = strpos($uri, '?')) !== false) {
            $query = substr($uri, $mark + 1);
            $uri = substr($uri, 0, $mark);
        }
        // Before looking: "no redirect" is cached too, and one may be added.
        // Dropped when a redirect changes, or a page one leads to moves.
        PageCache::collect([RedirectChecks::CACHE_TAG]);
        $redirects = app(Redirects::class);
        $match = $redirects->match($uri, (int)$site->id);
        if ($match === null) {
            return null;
        }
        if ($match->isGone()) {
            return ['statusCode' => 410, 'destination' => null, 'gone' => true];
        }

        return [
            'statusCode' => $match->statusCode,
            'destination' => RedirectUrl::withQuery($redirects->absoluteUrl((string)$match->destination, (int)$site->id), $query),
            'gone' => false,
        ];
    }

    private static function resolveUri(string $uri, ?string $siteHandle): Deferred|SeoDocument|null
    {
        $sites = app(Sites::class);
        $site = $siteHandle !== null ? $sites->getSiteByHandle($siteHandle) : $sites->getCurrentSite();
        if ($site === null || !GqlHelper::canSchema("sites.{$site->uid}", 'read')) {
            return null;
        }

        $uri = trim($uri, '/');
        DocumentLoader::tagCachedResult($site->id);
        $element = app(Elements::class)->getElementByUri($uri, $site->id);
        if ($element instanceof Entry && Pages::isPublic($element) && self::canQuery($element)) {
            return app(DocumentLoader::class)->load($element);
        }
        // Another entry can get this address, or this one can be published. Craft clears this tag when any entry changes.
        PageCache::collect(['element::'.Entry::class.'::*']);

        return $element === null ? Output::forEnvironment(TemplatePages::document($site, $uri)) : null;
    }

    /** Whether Craft's own `entries` query would return this public entry. */
    private static function canQuery(Entry $entry): bool
    {
        if (!self::inSchema($entry)) {
            return false;
        }
        if ($entry->getSection() !== null) {
            return true;
        }
        // For a nested entry, what's around it can matter too. That rule is Craft's, so Craft answers.
        for ($owner = $entry->getOwner(); $owner !== null; $owner = $owner instanceof NestedElementInterface ? $owner->getOwner() : null) {
            PageCache::collect([], $owner);
        }
        $query = EntryResolver::prepareQuery(null, ['id' => [$entry->id], 'siteId' => [$entry->siteId]]);
        return $query instanceof ElementQueryInterface && $query->exists();
    }

    private static function inSchema(Entry $element): bool
    {
        $section = $element->getSection();
        // A nested entry can have an address of its own.
        $scope = $section ? "sections.{$section->uid}" : "nestedentryfields.{$element->getField()?->uid}";
        return GqlHelper::canSchema($scope) && GqlHelper::canSchema("sites.{$element->getSite()->uid}");
    }
}
