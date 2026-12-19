<?php

namespace livehand\seo\helpers;

use Craft;
use craft\commerce\base\Purchasable;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\events\InventoryMovementEvent;
use craft\commerce\events\UpdateInventoryLevelEvent;
use craft\commerce\models\ProductType;
use craft\commerce\services\Inventory;
use craft\commerce\services\ProductTypes;
use craft\commerce\Plugin as CommercePlugin;
use craft\commerce\queue\jobs\CatalogPricing as CatalogPricingJob;
use craft\commerce\records\CatalogPricingRule as CatalogPricingRuleRecord;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use livehand\seo\engine\Schema\StoreOffer;
use livehand\seo\Plugin;
use livehand\seo\sources\PageSources;
use Throwable;
use yii\base\Event;
use yii\db\BaseActiveRecord;
use yii\queue\ExecEvent;
use yii\queue\Queue;

/**
 * Craft Commerce, when it's installed: product types (which get defaults
 * and sitemaps like sections) and each product's price and stock (its
 * Product structured data).
 *
 * Commerce is optional. Nothing here touches a Commerce class unless
 * isActive() says it's installed and enabled; instanceof checks and type
 * declarations are safe without it.
 */
final class Commerce
{
    private static ?bool $active = null;

    /** When the Commerce catalog pricing job running in this process started (see pricesRegenerated()). */
    private static ?string $pricingStartedAt = null;

    /**
     * The next catalog pricing change of the purchasables in the batch
     * being resolved (see preload()), by purchasable ID and store ID; a
     * purchasable that's here with no stores has none scheduled.
     *
     * @var array<int, array<int, string>>
     */
    private static array $nextChanges = [];

    /** @var array<int, true> purchasables whose stock changed in this request */
    private static array $stockChanges = [];

    /** Purchasables a changed pricing rule priced before the change, refreshed after the next regeneration. */
    private const RULE_PURCHASABLES_KEY = 'livehandSeo:pricingRulePurchasables';

    /** Purchasables refreshed after one regeneration, at most (a full regeneration refreshes the rest on their next save). */
    private const MAX_REPRICED = 20000;

    /** Stock changes collected before their refreshes are queued. */
    private const STOCK_FLUSH_EVERY = 1000;

    /**
     * Listens for what changes products' SEO output without saving them:
     * stock moving (orders, transfers, edits on the inventory screen),
     * catalog pricing rules (Commerce regenerates prices in a queue job, or
     * deletes them with a rule), and product types (sitemap names). Saving
     * a variant refreshes its product already: variants are nested elements.
     * Rules that start or end on a date are handled by nextPriceChange().
     *
     * Class-level events need no Commerce classes loaded, so this is safe
     * before Commerce initializes, and when it never does.
     *
     * @param callable(): void $structureChanged
     */
    public static function registerListeners(callable $structureChanged): void
    {
        if (!class_exists(CommercePlugin::class)) {
            return;
        }

        Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT, static function(InventoryMovementEvent $event): void {
            self::stockChanged($event->inventoryMovement->getInventoryItem()?->purchasableId);
        });
        Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL, static function(UpdateInventoryLevelEvent $event): void {
            self::stockChanged($event->updateInventoryLevel->getInventoryItem()?->purchasableId);
        });
        Event::on(ProductTypes::class, ProductTypes::EVENT_AFTER_SAVE_PRODUCTTYPE, static fn() => $structureChanged());

        // Prices Commerce regenerated: its job deletes and re-inserts rows.
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, static function(ExecEvent $event): void {
            if ($event->job instanceof CatalogPricingJob) {
                self::$pricingStartedAt ??= Db::prepareDateForDb((new DateTime())->modify('-1 second'));
            }
        });
        foreach ([Queue::EVENT_AFTER_EXEC, Queue::EVENT_AFTER_ERROR] as $name) {
            Event::on(Queue::class, $name, static function(ExecEvent $event): void {
                if ($event->job instanceof CatalogPricingJob) {
                    self::pricesRegenerated();
                }
            });
        }
        // A rule that changes may stop applying to products it priced; a
        // deleted rule takes its prices with it, without regenerating.
        Event::on(CatalogPricingRuleRecord::class, BaseActiveRecord::EVENT_BEFORE_UPDATE, static function(Event $event): void {
            self::rememberRulePurchasables($event->sender->id ?? null);
        });
        Event::on(CatalogPricingRuleRecord::class, BaseActiveRecord::EVENT_BEFORE_DELETE, static function(Event $event): void {
            self::refreshPurchasables(self::rulePurchasables($event->sender->id ?? null));
        });
    }

    /**
     * When the price of any of these purchasables in a store next changes
     * because a catalog pricing rule starts or ends, or null when none is
     * scheduled. Commerce works out the current price when it's asked, so a
     * stored page would keep the old one until then.
     *
     * @param list<int> $purchasableIds
     */
    public static function nextPriceChange(array $purchasableIds, ?int $storeId): ?DateTime
    {
        if (!self::isActive() || $purchasableIds === []) {
            return null;
        }
        if (array_diff($purchasableIds, array_keys(self::$nextChanges)) === []) {
            // Read for the whole batch already. A time that has passed since
            // (a long batch) means the change after it isn't known: read again.
            $now = Db::prepareDateForDb(new DateTime());
            $times = [];
            $passed = false;
            foreach ($purchasableIds as $id) {
                foreach (self::$nextChanges[$id] as $store => $time) {
                    if ($storeId === null || $store === $storeId) {
                        $time > $now ? $times[] = $time : $passed = true;
                    }
                }
            }
            if (!$passed) {
                $at = $times === [] ? null : DateTimeHelper::toDateTime(min($times));

                return $at instanceof DateTime ? $at : null;
            }
        }
        try {
            $now = Db::prepareDateForDb(new DateTime());
            $next = static fn(string $column): mixed => (new Query())
                ->from(CommerceTable::CATALOG_PRICING)
                ->where(['purchasableId' => $purchasableIds])
                ->andWhere(['not', ['catalogPricingRuleId' => null]])
                ->andFilterWhere(['storeId' => $storeId])
                ->andWhere(['>', $column, $now])
                ->min("[[{$column}]]");
            $times = array_filter([$next('dateFrom'), $next('dateTo')], static fn(mixed $time): bool => is_string($time) && $time !== '');
            if ($times === []) {
                return null;
            }
            $at = DateTimeHelper::toDateTime(min($times));

            return $at instanceof DateTime ? $at : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn’t read when prices next change: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }

    /** Queues a refresh of every page whose purchasables Commerce just repriced. */
    private static function pricesRegenerated(): void
    {
        $since = self::$pricingStartedAt;
        self::$pricingStartedAt = null;
        if ($since === null) {
            return;
        }
        try {
            $ids = (new Query())
                ->select(['purchasableId'])
                ->distinct()
                ->from(CommerceTable::CATALOG_PRICING)
                ->where(['>=', 'dateCreated', $since])
                ->limit(self::MAX_REPRICED)
                ->column();
            $cache = Craft::$app->getCache();
            $remembered = $cache->get(self::RULE_PURCHASABLES_KEY);
            $cache->delete(self::RULE_PURCHASABLES_KEY);
            self::refreshPurchasables([...$ids, ...(is_array($remembered) ? $remembered : [])]);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t queue the SEO refresh after Commerce repriced: {$e->getMessage()}", __METHOD__);
        }
    }

    private static function rememberRulePurchasables(mixed $ruleId): void
    {
        $ids = self::rulePurchasables($ruleId);
        if ($ids === []) {
            return;
        }
        $cache = Craft::$app->getCache();
        $remembered = $cache->get(self::RULE_PURCHASABLES_KEY);
        $all = array_slice(array_values(array_unique([...(is_array($remembered) ? $remembered : []), ...$ids])), 0, self::MAX_REPRICED);
        $cache->set(self::RULE_PURCHASABLES_KEY, $all, 86400);
    }

    /** @return list<int> the purchasables a rule prices now */
    private static function rulePurchasables(mixed $ruleId): array
    {
        if (!is_numeric($ruleId)) {
            return [];
        }
        try {
            return array_map('intval', (new Query())
                ->select(['purchasableId'])
                ->distinct()
                ->from(CommerceTable::CATALOG_PRICING)
                ->where(['catalogPricingRuleId' => (int)$ruleId])
                ->limit(self::MAX_REPRICED)
                ->column());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Queues a refresh of the pages these purchasables are sold on: a
     * variant's product, or a purchasable that's a page itself (a digital
     * product).
     *
     * @param list<int|string> $purchasableIds
     */
    private static function refreshPurchasables(array $purchasableIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $purchasableIds)));
        if ($ids === []) {
            return;
        }
        $documents = Plugin::getInstance()->getDocuments();
        $queued = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $variants = Variant::find()->id($chunk)->status(null)->site('*')->unique()->all();
            $found = [];
            $ownerIds = [];
            foreach ($variants as $variant) {
                $found[] = (int)$variant->id;
                $ownerId = $variant->getPrimaryOwnerId() ?? $variant->getOwnerId();
                if ($ownerId !== null) {
                    $ownerIds[$ownerId] = true;
                }
            }
            // Their products in one query, not one per variant.
            $owners = $ownerIds === [] ? [] : Product::find()->id(array_keys($ownerIds))->status(null)->site('*')->unique()->all();
            foreach ($owners as $product) {
                if (!isset($queued[$product->id])) {
                    $queued[$product->id] = true;
                    $documents->enqueue($product);
                }
            }
            $elements = Craft::$app->getElements();
            foreach (array_diff($chunk, $found) as $id) {
                $type = $elements->getElementTypeById($id);
                if ($type === null || PageSources::forElementType($type) === null || isset($queued[$id])) {
                    continue;
                }
                /** @var class-string<\craft\base\ElementInterface> $type */
                $query = $type::find();
                if ($query instanceof ElementQuery) {
                    $element = $query->id($id)->status(null)->site('*')->unique()->one();
                    if ($element !== null) {
                        $queued[$id] = true;
                        $documents->enqueue($element);
                    }
                }
            }
        }
    }

    /**
     * Queues a refresh of the product a variant belongs to, in every site:
     * its availability may have changed. A product already waiting is
     * queued once (see Documents::enqueue()).
     */
    private static function stockChanged(?int $purchasableId): void
    {
        if ($purchasableId === null) {
            return;
        }
        // Collected and looked up together when the request's refreshes are
        // queued: a stock import of thousands of rows costs a few queries.
        self::$stockChanges[$purchasableId] = true;
        // A long stock import queues as it goes, not only when it ends.
        if (count(self::$stockChanges) >= self::STOCK_FLUSH_EVERY) {
            self::flushStockChanges();

            return;
        }
        Plugin::getInstance()->getDocuments()->beforeFlush('commerce:stock', static fn() => self::flushStockChanges());
    }

    /** Queues the refreshes for the stock changes collected so far. */
    private static function flushStockChanges(): void
    {
        $ids = array_keys(self::$stockChanges);
        self::$stockChanges = [];
        if ($ids === []) {
            return;
        }
        try {
            self::refreshPurchasables($ids);
        } catch (Throwable $e) {
            Craft::warning("Couldn’t queue the SEO refresh after a stock change: {$e->getMessage()}", __METHOD__);
        }
    }

    /** Whether Commerce is installed and enabled. */
    public static function isActive(): bool
    {
        return self::$active ??= class_exists(CommercePlugin::class)
            && Craft::$app->getPlugins()->getPlugin('commerce') !== null;
    }

    /** For tests that install or uninstall Commerce mid-request. */
    public static function forget(): void
    {
        self::$active = null;
        self::$nextChanges = [];
    }

    /** @return list<ProductType> sorted by name; empty without Commerce */
    public static function productTypes(): array
    {
        if (!self::isActive()) {
            return [];
        }
        $types = array_values(CommercePlugin::getInstance()->getProductTypes()->getAllProductTypes());
        usort($types, static fn(ProductType $a, ProductType $b): int => strcasecmp((string)$a->name, (string)$b->name));

        return $types;
    }

    public static function productTypeById(int $id): ?ProductType
    {
        return self::isActive() ? CommercePlugin::getInstance()->getProductTypes()->getProductTypeById($id) : null;
    }

    public static function productTypeByUid(string $uid): ?ProductType
    {
        return self::isActive() ? CommercePlugin::getInstance()->getProductTypes()->getProductTypeByUid($uid) : null;
    }

    public static function productTypeByHandle(string $handle): ?ProductType
    {
        return self::isActive() ? CommercePlugin::getInstance()->getProductTypes()->getProductTypeByHandle($handle) : null;
    }

    /**
     * Reads, for a batch of pages at once, what their offers and price
     * schedules would otherwise read per purchasable: the stock at each
     * inventory location (one query instead of one per variant and
     * location) and when catalog pricing next changes (one instead of two
     * per page). Anything that fails here is read the usual way. Called
     * with none once the batch is done.
     *
     * @param list<Purchasable> $purchasables
     */
    public static function preload(array $purchasables): void
    {
        if ($purchasables === []) {
            self::$nextChanges = [];
            return;
        }
        if (!self::isActive()) {
            return;
        }
        $ids = array_values(array_unique(array_map(static fn(Purchasable $p): int => (int)$p->id, $purchasables)));

        try {
            $now = Db::prepareDateForDb(new DateTime());
            $rows = (new Query())
                ->select([
                    'purchasableId',
                    'storeId',
                    'nextFrom' => "MIN(CASE WHEN [[dateFrom]] > :now THEN [[dateFrom]] END)",
                    'nextTo' => "MIN(CASE WHEN [[dateTo]] > :now THEN [[dateTo]] END)",
                ])
                ->from(CommerceTable::CATALOG_PRICING)
                ->where(['purchasableId' => $ids])
                ->andWhere(['not', ['catalogPricingRuleId' => null]])
                ->andWhere(['or', ['>', 'dateFrom', $now], ['>', 'dateTo', $now]])
                ->addParams([':now' => $now])
                ->groupBy(['purchasableId', 'storeId'])
                ->all();
            $next = array_fill_keys($ids, []);
            foreach ($rows as $row) {
                $times = array_filter([$row['nextFrom'], $row['nextTo']], static fn(mixed $t): bool => is_string($t) && $t !== '');
                if ($times !== []) {
                    $next[(int)$row['purchasableId']][(int)$row['storeId']] = min($times);
                }
            }
            self::$nextChanges = $next + self::$nextChanges;
        } catch (Throwable $e) {
            Craft::warning("Couldn’t read when prices next change: {$e->getMessage()}", __METHOD__);
        }

        self::preloadStock($purchasables);
    }

    /**
     * Each tracked purchasable's stock in its store, as Commerce works it out
     * (available quantities at the store's locations, those above zero),
     * from one query. Commerce keeps it on the purchasable, so its own
     * availability checks then run no queries.
     *
     * @param list<Purchasable> $purchasables
     */
    private static function preloadStock(array $purchasables): void
    {
        $tracked = array_values(array_filter($purchasables, static fn(Purchasable $p): bool => $p::hasInventory() && $p->inventoryTracked));
        if ($tracked === []) {
            return;
        }
        try {
            $property = new \ReflectionProperty(Purchasable::class, '_stock');
            $available = [];
            $rows = (new Query())
                ->select(['ii.purchasableId', 'it.inventoryLocationId', 'quantity' => 'SUM([[it.quantity]])'])
                ->from(['ii' => CommerceTable::INVENTORYITEMS])
                ->innerJoin(['it' => CommerceTable::INVENTORYTRANSACTIONS], '[[it.inventoryItemId]] = [[ii.id]]')
                ->where(['ii.purchasableId' => array_map(static fn(Purchasable $p): int => (int)$p->id, $tracked), 'it.type' => 'available'])
                ->groupBy(['ii.purchasableId', 'it.inventoryLocationId'])
                ->all();
            foreach ($rows as $row) {
                $available[(int)$row['purchasableId']][(int)$row['inventoryLocationId']] = (int)$row['quantity'];
            }
            $locations = [];
            foreach ($tracked as $purchasable) {
                $storeId = (int)$purchasable->getStore()->id;
                $locations[$storeId] ??= CommercePlugin::getInstance()->getInventoryLocations()->getInventoryLocations($storeId)->pluck('id')->map(static fn(mixed $id): int => (int)$id)->all();
                $stock = 0;
                foreach ($locations[$storeId] as $locationId) {
                    $quantity = $available[(int)$purchasable->id][$locationId] ?? 0;
                    if ($quantity > 0) {
                        $stock += $quantity;
                    }
                }
                $property->setValue($purchasable, $stock);
            }
        } catch (Throwable $e) {
            // Commerce reads each one itself.
            Craft::warning("Couldn’t read stock for a batch of products: {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * The product's price and stock in its site's store, from its enabled
     * variants (see purchasablesOffer()).
     */
    public static function storeOffer(Product $product): ?StoreOffer
    {
        return self::purchasablesOffer($product->getVariants(false), $product);
    }

    /**
     * The offer of a page sold as one or more purchasables (a product's
     * variants, or a digital product itself) in its site's store: their
     * sale prices (promotions included), whether any can be bought now (in
     * stock, or on back order where out-of-stock purchases are allowed),
     * and the SKU when there's one. Null without a priced purchasable or a
     * store currency.
     *
     * @param iterable<Purchasable> $purchasables
     * @param Purchasable|Product $page what the store and log message come from
     */
    public static function purchasablesOffer(iterable $purchasables, Purchasable|Product $page): ?StoreOffer
    {
        try {
            $currency = $page->getStore()->getCurrency()?->getCode();
            if ($currency === null || $currency === '') {
                return null;
            }

            $prices = [];
            $regular = [];
            $skus = [];
            $available = false;
            $inStock = false;
            foreach ($purchasables as $purchasable) {
                $price = $purchasable->getSalePrice();
                if ($price === null) {
                    continue;
                }
                $prices[] = $price;
                // Under a promotion, the price it was before.
                $before = $purchasable->getPrice();
                $regular[] = $before !== null && (float)$before > (float)$price ? (float)$before : null;
                $skus[] = $purchasable->getSkuAsText();
                if ($purchasable->getIsAvailable()) {
                    $available = true;
                    $inStock = $inStock || $purchasable->hasStock();
                }
            }
            if ($prices === []) {
                return null;
            }

            $format = static fn(float $price): string => Currencies::format($price, $currency);

            return new StoreOffer(
                lowPrice: $format(min($prices)),
                highPrice: $format(max($prices)),
                currency: $currency,
                offerCount: count($prices),
                availability: $inStock ? StoreOffer::IN_STOCK : ($available ? StoreOffer::BACK_ORDER : StoreOffer::OUT_OF_STOCK),
                sku: count($skus) === 1 && $skus[0] !== '' ? $skus[0] : null,
                // A list price only when every variant has the same one.
                listPrice: count(array_unique($regular, SORT_REGULAR)) === 1 && is_float($regular[0]) ? $format($regular[0]) : null,
            );
        } catch (Throwable $e) {
            // Structured data without a price beats a page that fails to save.
            Craft::warning("Couldn’t read the price of product {$page->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
