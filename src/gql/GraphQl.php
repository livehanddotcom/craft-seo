<?php

namespace livehand\seo\gql;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\DefineGqlTypeFieldsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\gql\TypeManager;
use craft\helpers\Gql as GqlHelper;
use craft\services\Gql;
use GraphQL\Deferred;
use GraphQL\Type\Definition\Type;
use livehand\seo\engine\Document\SeoDocument;
use livehand\seo\engine\Redirect\RedirectUrl;
use livehand\seo\Feature;
use livehand\seo\helpers\FieldPath;
use livehand\seo\services\RedirectChecks;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSource;
use livehand\seo\sources\PageSources;
use yii\base\Event;
use yii\caching\TagDependency;

/**
 * SEO tags in Craft's GraphQL API, typed:
 *
 *   - a `livehandSeo` field on entries, categories and other plugins' pages (Commerce products, Calendar events)
 *     (and on the SEO field itself), for queries that already fetch them;
 *   - a `livehandSeo(uri:, site:)` query for a page by its URI, element or
 *     not, which needs the "Query SEO tags by URI" schema component.
 *
 * Documents load in batches (see DocumentLoader). Craft caches GraphQL
 * results; those showing SEO tags are dropped whenever a page's stored
 * output or an asset changes. (Craft's cache keys already change with
 * the project config, where the plugin's settings and defaults live.)
 */
final class GraphQl
{
    public const FIELD = 'livehandSeo';

    /** The schema component for the `livehandSeo` query. */
    public const COMPONENT = 'livehandSeo';

    /** The `livehandSeoRedirect` query and its schema component. */
    public const REDIRECT_FIELD = 'livehandSeoRedirect';
    public const REDIRECTS_COMPONENT = 'livehandSeoRedirects';

    /** Element types (GraphQL interfaces) whose pages get the field, besides the page sources'. */
    private const INTERFACES = ['EntryInterface', 'CategoryInterface'];

    public static function register(): void
    {
        Event::on(TypeManager::class, TypeManager::EVENT_DEFINE_GQL_TYPE_FIELDS, static function(DefineGqlTypeFieldsEvent $event): void {
            $interfaces = [...self::INTERFACES, ...array_filter(array_map(static fn(PageSource $source): ?string => $source->gqlInterface(), PageSources::known()))];
            if (in_array($event->typeName, $interfaces, true)) {
                $event->fields[self::FIELD] = self::elementField(self::FIELD);
            }
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, static function(RegisterGqlSchemaComponentsEvent $event): void {
            $event->queries[Craft::t('livehand-seo', 'LiveHand SEO')] = [
                self::COMPONENT . ':read' => ['label' => Craft::t('livehand-seo', 'Query SEO tags by URI')],
                self::REDIRECTS_COMPONENT . ':read' => ['label' => Craft::t('livehand-seo', 'Query redirects by URI')],
            ];
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, static function(RegisterGqlQueriesEvent $event): void {
            if (!GqlHelper::canSchema(self::REDIRECTS_COMPONENT, 'read') || !Plugin::getInstance()->hasFeature(Feature::Redirects)) {
                return;
            }
            $event->queries[self::REDIRECT_FIELD] = [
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
                'description' => 'The LiveHand SEO redirect for an address, for a headless front end to answer its 404s with; null when there’s none. Craft’s own config/redirects.php isn’t included.',
                'resolve' => static fn(mixed $root, array $arguments): ?array => self::resolveRedirect((string)$arguments['uri'], $arguments['site'] ?? null),
            ];
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, static function(RegisterGqlQueriesEvent $event): void {
            if (!GqlHelper::canSchema(self::COMPONENT, 'read')) {
                return;
            }
            $event->queries[self::FIELD] = [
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
        });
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
            'resolve' => static function(mixed $source): ?Deferred {
                $page = $source instanceof ElementInterface ? FieldPath::page($source) : null;

                return $page !== null ? DocumentLoader::load($page) : null;
            },
        ];
    }

    /** Drops cached GraphQL results that show SEO tags. */
    public static function invalidateCaches(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), DocumentLoader::CACHE_TAG);
    }

    /** @return array{statusCode: int, destination: string|null, gone: bool}|null */
    private static function resolveRedirect(string $uri, ?string $siteHandle): ?array
    {
        $sites = Craft::$app->getSites();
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
        Craft::$app->getElements()->collectCacheTags([RedirectChecks::CACHE_TAG]);
        $redirects = Plugin::getInstance()->getRedirects();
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
        $sites = Craft::$app->getSites();
        $site = $siteHandle !== null ? $sites->getSiteByHandle($siteHandle) : $sites->getCurrentSite();
        if ($site === null || !GqlHelper::canSchema("sites.{$site->uid}", 'read')) {
            return null;
        }

        $uri = trim($uri, '/');
        $element = Craft::$app->getElements()->getElementByUri($uri === '' ? Element::HOMEPAGE_URI : $uri, (int)$site->id);
        if ($element !== null) {
            $live = in_array($element->getStatus(), [Element::STATUS_ENABLED, Entry::STATUS_LIVE], true);

            return $live && self::inSchema($element) ? DocumentLoader::load($element) : null;
        }

        DocumentLoader::tagCachedResult();

        return Plugin::getInstance()->getDocuments()->pageDocument($site, $uri);
    }

    /** Whether the active schema may query this element. */
    private static function inSchema(ElementInterface $element): bool
    {
        $scope = match (true) {
            $element instanceof Entry => ($section = $element->getSection()) !== null ? "sections.{$section->uid}" : null,
            $element instanceof Category => "categorygroups.{$element->getGroup()->uid}",
            default => null,
        };
        if ($scope !== null) {
            return GqlHelper::canSchema($scope, 'read');
        }
        $group = PageSources::groupOf($element);

        return $group !== null && $group->source->canGqlRead($group);
    }
}
