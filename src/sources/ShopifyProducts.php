<?php

namespace livehand\seo\sources;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Gql;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\shopify\elements\Product;
use craft\shopify\models\Variant;
use DateTimeInterface;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Schema\PageType;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\helpers\Currencies;
use Throwable;

/**
 * Products synced from Shopify by Craft's Shopify plugin. They share one
 * URI format, template and field layout, so they're one group: "Shopify
 * products", with one set of defaults.
 *
 * Products are described as Products unless their defaults say otherwise,
 * with the price, stock and SKU from the variants Shopify synced, the
 * vendor as the brand and the first product image as the image. Everything
 * is read from what's stored in Craft: pages never call Shopify.
 */
final class ShopifyProducts extends PageSource
{
    private const PLUGIN_CLASS = 'craft\shopify\Plugin';

    /** The one group's ID, UID and handle: products-… sitemaps, defaults key. */
    private const GROUP_ID = 1;
    private const GROUP_KEY = 'products';

    /** Shopify's own records (variants, images, the shop) as the plugin stores them. */
    private const DATA_TABLE = '{{%shopify_data}}';

    private ?bool $active = null;

    /** @var array{currency: ?string}|null the stored shop, read once */
    private ?array $shop = null;

    public function handle(): string
    {
        return 'shopify';
    }

    public function kind(): string
    {
        return 'shopify';
    }

    public function configKey(): string
    {
        return 'shopify';
    }

    public function cpSegment(): string
    {
        return 'shopify';
    }

    public function elementType(): string
    {
        return Product::class;
    }

    public function isActive(): bool
    {
        return $this->active ??= class_exists(self::PLUGIN_CLASS)
            && Craft::$app->getPlugins()->getPlugin('shopify') !== null;
    }

    public function forget(): void
    {
        $this->active = null;
        $this->shop = null;
    }

    public function groupLabel(): string
    {
        return 'Shopify';
    }

    public function groupsLabel(): string
    {
        return 'Shopify';
    }

    public function screenTitle(PageGroup $group): string
    {
        return Craft::t('livehand-seo', 'SEO defaults for Shopify products');
    }

    public function entryNote(): string
    {
        return Craft::t('livehand-seo', 'Here, {entry} is the product: {vendor}, {type} and {description} come from Shopify.', [
            'entry' => '<code>entry</code>',
            'vendor' => '<code>{entry.vendor}</code>',
            'type' => '<code>{entry.productType}</code>',
            'description' => '<code>{entry.description}</code>',
        ]);
    }

    public function jsonLdNote(): string
    {
        return Craft::t('livehand-seo', 'Extra structured data for every Shopify product.');
    }

    public function groups(): array
    {
        return $this->isActive() ? [$this->group()] : [];
    }

    public function groupById(int $id): ?PageGroup
    {
        return $this->isActive() && $id === self::GROUP_ID ? $this->group() : null;
    }

    public function groupByUid(string $uid): ?PageGroup
    {
        return $this->isActive() && $uid === self::GROUP_KEY ? $this->group() : null;
    }

    public function groupByHandle(string $handle): ?PageGroup
    {
        return $this->isActive() && $handle === self::GROUP_KEY ? $this->group() : null;
    }

    public function groupOf(Element $element): ?PageGroup
    {
        return $element instanceof Product ? $this->group() : null;
    }

    public function fieldLayout(PageGroup $group): ?FieldLayout
    {
        return Craft::$app->getFields()->getLayoutByType(Product::class);
    }

    /** Drafts and archived products in Shopify aren't for sale. */
    public function isPublished(Element $element): bool
    {
        return ($element->shopifyStatus ?? 'active') === 'active';
    }

    public function hasUrls(PageGroup $group, int $siteId): bool
    {
        return $this->isActive() && trim((string)\craft\shopify\Plugin::getInstance()->getSettings()->uriFormat) !== '';
    }

    public function restrictQuery(ElementQueryInterface $query, int $groupId): void
    {
        // One group: all products.
    }

    public function groupTable(): ?array
    {
        return null;
    }

    public function canGqlRead(PageGroup $group): bool
    {
        return Gql::canSchema((new Product())->getGqlTypeName(), 'read');
    }

    public function gqlInterface(): ?string
    {
        return 'ShopifyProductInterface';
    }

    public function defaultPageType(): ?PageType
    {
        return PageType::Product;
    }

    public function defaultPageTypeLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Default (product)');
    }

    public function defaultProperties(PageType $type): array
    {
        return $type === PageType::Product ? ['brand.name' => '{entry.vendor}', 'image' => '{entry.image}'] : [];
    }

    public function filledProperties(): array
    {
        return [PageType::Product->value => [
            'image' => Craft::t('livehand-seo', 'the first product image in Shopify'),
            'brand.name' => Craft::t('livehand-seo', 'the vendor in Shopify'),
            'sku' => Craft::t('livehand-seo', 'the SKU in Shopify, for a product with one variant'),
            'offers.price' => Craft::t('livehand-seo', 'the price in Shopify (a price range when variants differ)'),
            'offers.priceCurrency' => Craft::t('livehand-seo', 'the shop’s currency'),
            'offers.availability' => Craft::t('livehand-seo', 'in stock, back order or out of stock, from Shopify'),
        ]];
    }

    public function filledNote(): ?string
    {
        return Craft::t('livehand-seo', 'The image, brand, price, currency, stock and SKU come from Shopify. Fill them in here only to use something else.');
    }

    public function mappableAttributes(): array
    {
        return [
            'vendor' => [Craft::t('livehand-seo', 'Vendor'), ['text']],
            'productType' => [Craft::t('livehand-seo', 'Product type'), ['text']],
            'description' => [Craft::t('livehand-seo', 'Description'), ['text']],
            'image' => [Craft::t('livehand-seo', 'First product image'), ['url']],
        ];
    }

    public function value(Element $element, string $path): string|int|float|bool|null
    {
        if (!$element instanceof Product) {
            return null;
        }

        try {
            return match ($path) {
                'vendor' => self::text($element->vendor),
                'productType' => self::text($element->productType),
                'description' => self::text(trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(
                    (string)preg_replace('#</(p|div|li|h[1-6])>|<br\s*/?>#i', ' $0', (string)$element->getDescriptionHtml())
                ), ENT_QUOTES | ENT_HTML5, 'UTF-8')))),
                'image' => self::firstImage($element)['url'] ?? null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    public function factsLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Price, stock and SKU');
    }

    public function storeOffer(Element $element): ?StoreOffer
    {
        if (!$element instanceof Product || !$this->isActive()) {
            return null;
        }

        try {
            $currency = $this->currency();
            if ($currency === null) {
                return null;
            }

            $prices = [];
            $compareAt = [];
            $skus = [];
            $available = false;
            $inStock = false;
            foreach ($element->getVariants() as $variant) {
                /** @var Variant $variant */
                $data = $variant->getData();
                if (!is_numeric($data['price'] ?? null)) {
                    continue;
                }
                $prices[] = (float)$data['price'];
                // Shopify's "compare-at" price: the regular price while it's on sale.
                $compareAt[] = is_numeric($data['compareAtPrice'] ?? null) ? (float)$data['compareAtPrice'] : null;
                $skus[] = (string)($data['sku'] ?? '');
                $tracked = (bool)($data['inventoryItem']['tracked'] ?? true);
                $quantity = (int)($data['inventoryQuantity'] ?? 0);
                if (!$tracked || $quantity > 0) {
                    $available = $inStock = true;
                } elseif (strtoupper((string)($data['inventoryPolicy'] ?? '')) === 'CONTINUE') {
                    $available = true;
                }
            }
            if ($prices === []) {
                return null;
            }

            return new StoreOffer(
                lowPrice: Currencies::format(min($prices), $currency),
                highPrice: Currencies::format(max($prices), $currency),
                currency: $currency,
                offerCount: count($prices),
                availability: $inStock ? StoreOffer::IN_STOCK : ($available ? StoreOffer::BACK_ORDER : StoreOffer::OUT_OF_STOCK),
                sku: count($skus) === 1 && $skus[0] !== '' ? $skus[0] : null,
                listPrice: self::listPrice($compareAt, $currency),
            );
        } catch (Throwable $e) {
            // Structured data without a price beats a page that fails to save.
            Craft::warning("Couldn’t read the price of Shopify product {$element->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    public function image(Element $element): ?Image
    {
        if (!$element instanceof Product) {
            return null;
        }
        try {
            $image = self::firstImage($element);

            return $image !== null ? new Image($image['url'], $image['width'], $image['height'], $image['alt']) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function imageNote(): ?string
    {
        return Craft::t('livehand-seo', 'With no image field, or an empty one, the first product image in Shopify is used.');
    }

    public function contentLabel(): ?string
    {
        return Craft::t('livehand-seo', 'Product description');
    }

    public function contentHtml(Element $element): ?string
    {
        return $element instanceof Product ? self::text($element->getDescriptionHtml()) : null;
    }

    public function postDate(Element $element): ?DateTimeInterface
    {
        return $element instanceof Product ? $element->publishedAt : null;
    }

    /** The shop's currency, from the shop details the plugin stored; null before it has any. */
    private function currency(): ?string
    {
        if ($this->shop === null) {
            $data = (new Query())->select(['data'])->from(self::DATA_TABLE)->where(['type' => 'Shop'])->scalar();
            $shop = is_string($data) ? Json::decodeIfJson($data) : null;
            $code = is_array($shop) ? ($shop['currencyCode'] ?? null) : null;
            $this->shop = ['currency' => is_string($code) && preg_match('/^[A-Z]{3}$/', $code) ? $code : null];
        }

        return $this->shop['currency'];
    }

    /**
     * The first product image Shopify synced, served over HTTPS.
     *
     * @return array{url: string, width: ?int, height: ?int, alt: ?string}|null
     */
    private static function firstImage(Product $product): ?array
    {
        foreach ($product->getImages() as $image) {
            $data = is_array($image) ? $image : (is_string($image) ? Json::decodeIfJson($image) : null);
            $file = is_array($data) && is_array($data['image'] ?? null) ? $data['image'] : [];
            $url = $file['url'] ?? null;
            if (is_string($url) && str_starts_with($url, 'https://')) {
                return [
                    'url' => $url,
                    'width' => is_numeric($file['width'] ?? null) ? (int)$file['width'] : null,
                    'height' => is_numeric($file['height'] ?? null) ? (int)$file['height'] : null,
                    'alt' => self::text(is_string($file['altText'] ?? null) ? $file['altText'] : (is_string($data['alt'] ?? null) ? $data['alt'] : null)),
                ];
            }
        }

        return null;
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string)$value);

        return $value !== '' ? $value : null;
    }

    private function group(): PageGroup
    {
        return new PageGroup($this, self::GROUP_ID, self::GROUP_KEY, self::GROUP_KEY, Craft::t('livehand-seo', 'Shopify products'), $this);
    }

    /**
     * The regular price of a sale, when every variant has the same one
     * (StoreOffer shows it only above a single price).
     *
     * @param list<float|null> $compareAt each variant's compare-at price
     */
    private static function listPrice(array $compareAt, string $currency): ?string
    {
        $unique = array_unique($compareAt, SORT_REGULAR);

        return count($unique) === 1 && is_float($unique[array_key_first($unique)]) ? Currencies::format($unique[array_key_first($unique)], $currency) : null;
    }
}
