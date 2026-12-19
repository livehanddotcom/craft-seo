<?php

namespace livehand\seo\sources;

use Craft;
use craft\base\Element;
use craft\digitalproducts\elements\db\ProductQuery;
use craft\digitalproducts\elements\Product;
use craft\digitalproducts\models\ProductType;
use craft\digitalproducts\Plugin as DigitalProductsPlugin;
use craft\digitalproducts\services\ProductTypes;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Gql;
use craft\models\FieldLayout;
use DateTimeInterface;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\helpers\Commerce;
use Throwable;
use yii\base\Event;

/**
 * Digital products (Craft's Digital Products plugin, on Commerce), by
 * digital product type. They're described as Products unless their type's
 * defaults say otherwise, with the price, currency and SKU from Commerce.
 * Each product is its own purchasable: one price, and nothing to run out of.
 */
final class DigitalProducts extends PageSource
{
    private ?bool $active = null;

    public function handle(): string
    {
        return 'digital-products';
    }

    public function kind(): string
    {
        return 'digitalProductType';
    }

    public function configKey(): string
    {
        return 'digitalProductTypes';
    }

    public function cpSegment(): string
    {
        return 'digital-product-types';
    }

    public function elementType(): string
    {
        return Product::class;
    }

    public function isActive(): bool
    {
        return $this->active ??= Commerce::isActive()
            && class_exists(DigitalProductsPlugin::class)
            && Craft::$app->getPlugins()->isPluginEnabled('digital-products');
    }

    public function forget(): void
    {
        $this->active = null;
    }

    public function groupLabel(): string
    {
        return 'Digital product type';
    }

    public function groupsLabel(): string
    {
        return 'Digital product types';
    }

    public function screenTitle(PageGroup $group): string
    {
        return Craft::t('livehand-seo', 'SEO defaults for “{type}” digital products', ['type' => $group->name]);
    }

    public function entryNote(): string
    {
        return Craft::t('livehand-seo', 'Here, {entry} is the digital product.', ['entry' => '<code>entry</code>']);
    }

    public function jsonLdNote(): string
    {
        return Craft::t('livehand-seo', 'Extra structured data for every digital product of this type.');
    }

    public function groups(): array
    {
        if (!$this->isActive()) {
            return [];
        }

        return array_values(array_filter(array_map(fn(ProductType $type): ?PageGroup => $this->group($type), self::types()->getAllProductTypes())));
    }

    public function groupById(int $id): ?PageGroup
    {
        return $this->isActive() ? $this->group(self::types()->getProductTypeById($id)) : null;
    }

    public function groupByUid(string $uid): ?PageGroup
    {
        return $this->isActive() ? $this->group(self::types()->getProductTypeByUid($uid)) : null;
    }

    public function groupByHandle(string $handle): ?PageGroup
    {
        return $this->isActive() ? $this->group(self::types()->getProductTypeByHandle($handle)) : null;
    }

    public function groupOf(Element $element): ?PageGroup
    {
        if (!$element instanceof Product) {
            return null;
        }
        try {
            return $this->group($element->getType());
        } catch (Throwable) {
            return null;
        }
    }

    public function fieldLayout(PageGroup $group): ?FieldLayout
    {
        return $group->model instanceof ProductType ? $group->model->getProductFieldLayout() : null;
    }

    public function hasUrls(PageGroup $group, int $siteId): bool
    {
        $settings = $group->model instanceof ProductType ? ($group->model->getSiteSettings()[$siteId] ?? null) : null;

        return $settings !== null && $settings->hasUrls;
    }

    public function restrictQuery(ElementQueryInterface $query, int $groupId): void
    {
        if ($query instanceof ProductQuery) {
            $query->typeId($groupId);
        }
    }

    public function groupTable(): ?array
    {
        return ['{{%digitalproducts_products}}', 'id', 'typeId'];
    }

    public function canGqlRead(PageGroup $group): bool
    {
        return Gql::canSchema("digitalProductTypes.{$group->uid}", 'read');
    }

    public function gqlInterface(): ?string
    {
        return 'DigitalProductInterface';
    }

    public function defaultPageType(): ?PageType
    {
        return PageType::Product;
    }

    public function defaultPageTypeLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Default (product)');
    }

    public function filledProperties(): array
    {
        return [PageType::Product->value => [
            'sku' => Craft::t('livehand-seo', 'the SKU in Digital Products'),
            'offers.price' => Craft::t('livehand-seo', 'the price in Commerce, promotions included'),
            'offers.priceCurrency' => Craft::t('livehand-seo', 'the store’s currency'),
            'offers.availability' => Craft::t('livehand-seo', 'in stock while the product is live'),
        ]];
    }

    public function filledNote(): ?string
    {
        return Craft::t('livehand-seo', 'The price, currency, availability and SKU come from Commerce. Fill them in here only to use something else.');
    }

    public function preload(array $elements): void
    {
        if (!$this->isActive()) {
            return;
        }
        $products = array_values(array_filter($elements, static fn(Element $element): bool => $element instanceof Product));
        Commerce::preload($products);
    }

    public function factsLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Price, stock and SKU');
    }

    public function storeOffer(Element $element): ?StoreOffer
    {
        return $element instanceof Product && $this->isActive() ? Commerce::purchasablesOffer([$element], $element) : null;
    }

    /** When a catalog pricing rule for it starts or ends. */
    public function nextChange(Element $element): ?DateTimeInterface
    {
        return $element instanceof Product && $this->isActive() ? Commerce::nextPriceChange([(int)$element->id], $element->getStore()->id) : null;
    }

    public function postDate(Element $element): ?DateTimeInterface
    {
        return $element instanceof Product ? $element->postDate : null;
    }

    public function registerListeners(callable $structureChanged): void
    {
        if (!class_exists(DigitalProductsPlugin::class)) {
            return;
        }

        // A type's handle names its sitemap files.
        Event::on(ProductTypes::class, ProductTypes::EVENT_AFTER_SAVE_PRODUCTTYPE, static fn() => $structureChanged());
    }

    private static function types(): ProductTypes
    {
        return DigitalProductsPlugin::getInstance()->getProductTypes();
    }

    private function group(?ProductType $type): ?PageGroup
    {
        return $type !== null
            ? new PageGroup($this, (int)$type->id, (string)$type->uid, (string)$type->handle, (string)$type->name, $type)
            : null;
    }
}
