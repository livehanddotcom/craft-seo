<?php

namespace livehand\seo\sources;

use craft\base\Element;
use craft\db\Query;
use craft\db\Table;
use craft\elements\db\ElementQueryInterface;
use craft\models\FieldLayout;
use DateTimeInterface;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\StoreOffer;

/**
 * Pages another plugin adds, in groups that get defaults like entry types
 * and category groups do: Commerce products by product type, Calendar
 * events by calendar. Each source is a thin adapter; PageSources lists
 * them, and the defaults, sitemaps, bulk editor, Doctor, GraphQL and
 * Markdown read them from there.
 *
 * Other plugins are optional. A source touches its plugin's classes only
 * when isActive() says it's installed and enabled; class-name strings,
 * instanceof checks and type declarations are safe without it.
 */
abstract class PageSource
{
    /** Its sitemap file prefix (products-mugs.xml), lowercase letters only. */
    abstract public function handle(): string;

    /**
     * What its groups are called in keys: sitemap groups and context keys
     * ("productType:{uid}"), defaults screen targets, bulk editor sources.
     */
    abstract public function kind(): string;

    /** Where its defaults live under livehandSeo.defaults (keyed by group UID). */
    abstract public function configKey(): string;

    /** Its defaults screens' URL segment: livehand/seo/defaults/{segment}/{id}. */
    abstract public function cpSegment(): string;

    /** @return class-string<Element> */
    abstract public function elementType(): string;

    /** Whether its plugin is installed and enabled. */
    abstract public function isActive(): bool;

    /** "Product type" */
    abstract public function groupLabel(): string;

    /** "Product types" */
    abstract public function groupsLabel(): string;

    /** The defaults screen's title, e.g. "SEO defaults for “Mugs” products". */
    abstract public function screenTitle(PageGroup $group): string;

    /** For the template help: "Here, {entry} is the product." */
    abstract public function entryNote(): string;

    /** The custom JSON-LD field's instructions: "Extra structured data for every product of this type." */
    abstract public function jsonLdNote(): string;

    /** @return list<PageGroup> sorted by name; empty when inactive */
    abstract public function groups(): array;

    abstract public function groupById(int $id): ?PageGroup;

    abstract public function groupByUid(string $uid): ?PageGroup;

    abstract public function groupByHandle(string $handle): ?PageGroup;

    /** The group of one of its elements. */
    abstract public function groupOf(Element $element): ?PageGroup;

    abstract public function fieldLayout(PageGroup $group): ?FieldLayout;

    /** Whether the group's pages have URLs in a site. */
    abstract public function hasUrls(PageGroup $group, int $siteId): bool;

    /** Limits a query for its elements to one group. */
    abstract public function restrictQuery(ElementQueryInterface $query, int $groupId): void;

    /**
     * The table with each element's group, for SQL that only has element
     * IDs (the bulk editor): table, element ID column, group ID column.
     * Null when it has one group (Shopify): all its elements.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    abstract public function groupTable(): ?array;

    /**
     * Narrows a query of rows with element IDs (the bulk editor's) to one
     * group's elements; to none for an unknown group.
     *
     * @param string $idColumn the column with the element ID, e.g. "[[d.elementId]]"
     */
    public function restrictIds(Query $query, string $idColumn, ?PageGroup $group): void
    {
        if ($group === null) {
            $query->andWhere('0 = 1');

            return;
        }
        $table = $this->groupTable();
        if ($table === null) {
            $query->innerJoin(['g' => Table::ELEMENTS], "[[g.id]] = {$idColumn}")->andWhere(['g.type' => $this->elementType()]);

            return;
        }
        [$name, $elementColumn, $groupColumn] = $table;
        $query->innerJoin(['g' => $name], "[[g.{$elementColumn}]] = {$idColumn}")->andWhere(["g.{$groupColumn}" => $group->id]);
    }

    /** Whether the active GraphQL schema may read the group's elements. */
    abstract public function canGqlRead(PageGroup $group): bool;

    /** The GraphQL interface of its elements, which gets the livehandSeo field; null when its plugin has no GraphQL. */
    abstract public function gqlInterface(): ?string;

    /** The content type its pages get when their defaults don't choose one. */
    public function defaultPageType(): ?PageType
    {
        return null;
    }

    /** "Default (product)": the content type menu's empty choice when there's a default type. */
    public function defaultPageTypeLabel(): ?string
    {
        return null;
    }

    /**
     * Switches its pages get unless their group's defaults set them
     * (Campaign: copies of emails stay out of search results and sitemaps).
     *
     * @return array<string, bool> by flag (see Defaults::FLAGS)
     */
    public function defaultFlags(): array
    {
        return [];
    }

    /** Said on the defaults screen when it has default switches: why. */
    public function defaultFlagsNote(): ?string
    {
        return null;
    }

    /**
     * Property templates its pages get for an entity content type when
     * their defaults leave them empty (Calendar: the event's start and end).
     *
     * @return array<string, string> templates by property path
     */
    public function defaultProperties(PageType $type): array
    {
        return [];
    }

    /**
     * Structured data it fills in itself, for the defaults screen: entity
     * type, then property path, then where the value comes from.
     *
     * @return array<string, array<string, string>>
     */
    public function filledProperties(): array
    {
        return [];
    }

    /** Said above the properties it fills: "The price, … come from Commerce." */
    public function filledNote(): ?string
    {
        return null;
    }

    /**
     * Element paths whose changes show in its pages without saving them
     * (Commerce variants: prices and stock). Refreshes eager-load them.
     *
     * @return list<string>
     */
    public function refreshPaths(): array
    {
        return [];
    }

    /**
     * Reads what resolving these elements needs for the whole batch at once
     * (Commerce: stock and price schedules). Called with none when the
     * batch is done, to let go of it.
     *
     * @param list<Element> $elements
     */
    public function preload(array $elements): void
    {
    }

    /** A product's price and stock; null for everything else. */
    public function storeOffer(Element $element): ?StoreOffer
    {
        return null;
    }

    /**
     * Whether the element is published beyond Craft's own enabled switches
     * and post and expiry dates (a Shopify product that's a draft in
     * Shopify isn't). Pages that aren't stay out of sitemaps, llms.txt and
     * IndexNow.
     */
    public function isPublished(Element $element): bool
    {
        return true;
    }

    /**
     * When the element's page next changes without it being saved (a sale
     * starting or ending), so it's resolved again then; null for no such
     * time. See Documents::scheduleNextChange().
     */
    public function nextChange(Element $element): ?DateTimeInterface
    {
        return null;
    }

    /**
     * A template token for one of its elements' own attributes, like
     * {entry.startDate} for a Calendar event, as a plain value (dates in
     * ISO 8601). Null when it has no such attribute; fields are read after.
     */
    public function value(Element $element, string $path): string|int|float|bool|null
    {
        return null;
    }

    /**
     * The plugin's own attributes that value() gives, for the defaults
     * screen's field picker: handle => [label, property kinds]
     * (Calendar: startDate => ['Start date', ['date']]).
     *
     * @return array<string, array{string, list<string>}>
     */
    public function mappableAttributes(): array
    {
        return [];
    }

    /**
     * Facts the Markdown version lists under the title, besides the price
     * and stock (Calendar: when the event is), by translated label.
     *
     * @return array<string, string>
     */
    public function facts(Element $element, string $language): array
    {
        return [];
    }

    /**
     * The page's own main text as HTML, when its plugin keeps it outside
     * custom fields (Shopify: the product description). The Markdown version
     * writes it before the fields; null for none.
     */
    public function contentHtml(Element $element): ?string
    {
        return null;
    }

    /**
     * The page's own image, when its plugin keeps images outside assets
     * fields (Shopify: the first product image). Shared on social media when
     * no image field is chosen, or the field is empty; null for none.
     */
    public function image(Element $element): ?Image
    {
        return null;
    }

    /** What image() gives, for the defaults screen; null when the source has no image of its own. */
    public function imageNote(): ?string
    {
        return null;
    }

    /** When the page was published, if its element has a post date; null for its creation date. */
    public function postDate(Element $element): ?DateTimeInterface
    {
        return null;
    }

    /**
     * Listens for its plugin's changes that change SEO output without
     * saving pages. Runs at plugin init, before its plugin may be
     * initialized: register class-level events only.
     *
     * @param callable(): void $structureChanged call when group handles or URLs change (sitemap names)
     */
    public function registerListeners(callable $structureChanged): void
    {
    }

    /**
     * What facts() and storeOffer() give its Markdown versions ("Price, stock
     * and SKU"), for choosing what's published (see services\FullText);
     * null when they give nothing.
     */
    public function factsLabel(): ?string
    {
        return null;
    }

    /** What contentHtml() gives, for the same; null when it gives nothing. */
    public function contentLabel(): ?string
    {
        return null;
    }

    /** Forgets what it cached, for tests that install or uninstall its plugin mid-request. */
    public function forget(): void
    {
    }
}
