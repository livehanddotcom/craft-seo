<?php

namespace livehand\seo\sources;

use Craft;
use craft\base\Element;
use craft\commerce\elements\db\ProductQuery;
use craft\commerce\elements\Product;
use craft\commerce\models\ProductType;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Gql;
use craft\models\FieldLayout;
use DateTimeInterface;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\helpers\Commerce;

/**
 * Craft Commerce products, by product type. Products are described as
 * Products unless their type's defaults say otherwise, with the price and
 * stock from Commerce (see Commerce::storeOffer()).
 */
final class CommerceProducts extends PageSource
{
    public function handle(): string
    {
        return 'products';
    }

    public function kind(): string
    {
        return 'productType';
    }

    public function configKey(): string
    {
        return 'productTypes';
    }

    public function cpSegment(): string
    {
        return 'product-types';
    }

    public function elementType(): string
    {
        return Product::class;
    }

    public function isActive(): bool
    {
        return Commerce::isActive();
    }

    public function groupLabel(): string
    {
        return 'Product type';
    }

    public function groupsLabel(): string
    {
        return 'Product types';
    }

    public function screenTitle(PageGroup $group): string
    {
        return Craft::t('livehand-seo', 'SEO defaults for “{type}” products', ['type' => $group->name]);
    }

    public function entryNote(): string
    {
        return Craft::t('livehand-seo', 'Here, {entry} is the product.', ['entry' => '<code>entry</code>']);
    }

    public function jsonLdNote(): string
    {
        return Craft::t('livehand-seo', 'Extra structured data for every product of this type.');
    }

    public function groups(): array
    {
        return array_map(fn(ProductType $type): PageGroup => $this->group($type), Commerce::productTypes());
    }

    public function groupById(int $id): ?PageGroup
    {
        return $this->group(Commerce::productTypeById($id));
    }

    public function groupByUid(string $uid): ?PageGroup
    {
        return $this->group(Commerce::productTypeByUid($uid));
    }

    public function groupByHandle(string $handle): ?PageGroup
    {
        return $this->group(Commerce::productTypeByHandle($handle));
    }

    public function groupOf(Element $element): ?PageGroup
    {
        return $element instanceof Product ? $this->group($element->getType()) : null;
    }

    public function fieldLayout(PageGroup $group): ?FieldLayout
    {
        return $group->model instanceof ProductType ? $group->model->getFieldLayout() : null;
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
        return ['{{%commerce_products}}', 'id', 'typeId'];
    }

    public function canGqlRead(PageGroup $group): bool
    {
        return Gql::canSchema("productTypes.{$group->uid}", 'read');
    }

    public function gqlInterface(): ?string
    {
        return 'ProductInterface';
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
            'sku' => Craft::t('livehand-seo', 'the SKU in Commerce, for a product with one variant'),
            'offers.price' => Craft::t('livehand-seo', 'the price in Commerce, promotions included (a price range when variants differ)'),
            'offers.priceCurrency' => Craft::t('livehand-seo', 'the store’s currency'),
            'offers.availability' => Craft::t('livehand-seo', 'in stock, back order or out of stock, from Commerce'),
        ]];
    }

    public function filledNote(): ?string
    {
        return Craft::t('livehand-seo', 'The price, currency, stock and SKU come from Commerce. Fill them in here only to use something else.');
    }

    public function refreshPaths(): array
    {
        return ['variants'];
    }

    public function preload(array $elements): void
    {
        if (!Commerce::isActive()) {
            return;
        }
        $variants = [];
        foreach ($elements as $element) {
            if ($element instanceof Product) {
                // Eager-loaded with the batch (refreshPaths()), disabled ones included.
                array_push($variants, ...$element->getVariants(true)->all());
            }
        }
        Commerce::preload($elements === [] ? [] : $variants);
    }

    public function factsLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Price, stock and SKU');
    }

    public function storeOffer(Element $element): ?StoreOffer
    {
        return $element instanceof Product && Commerce::isActive() ? Commerce::storeOffer($element) : null;
    }

    /** When a catalog pricing rule for one of its variants starts or ends. */
    public function nextChange(Element $element): ?DateTimeInterface
    {
        if (!$element instanceof Product || !Commerce::isActive()) {
            return null;
        }
        $ids = [];
        foreach ($element->getVariants(true) as $variant) {
            $ids[] = (int)$variant->id;
        }

        return Commerce::nextPriceChange($ids, $element->getStore()->id);
    }

    public function postDate(Element $element): ?DateTimeInterface
    {
        return $element instanceof Product ? $element->postDate : null;
    }

    public function registerListeners(callable $structureChanged): void
    {
        Commerce::registerListeners($structureChanged);
    }

    public function forget(): void
    {
        Commerce::forget();
    }

    private function group(?ProductType $type): ?PageGroup
    {
        return $type !== null
            ? new PageGroup($this, (int)$type->id, (string)$type->uid, (string)$type->handle, (string)$type->name, $type)
            : null;
    }
}
