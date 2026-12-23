<?php

namespace livehand\seo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Entry;
use craft\fields\data\LinkData;
use craft\helpers\Db;
use DateTime;
use livehand\seo\Plugin;

/**
 * Which pages visitors can open. Craft also finds a page by its address
 * before it's published and after it has expired, although nobody can open it.
 *
 * @phpstan-type Address array{uri: string, isKnown: bool, isLive: bool}
 */
final class LivePages
{
    private const CHUNK = 500;

    /** Enabled, published and not expired. */
    public static function isLive(ElementInterface $element): bool
    {
        return in_array($element->getStatus(), [Element::STATUS_ENABLED, Entry::STATUS_LIVE], true);
    }

    /** The page visitors see at an address ("" is the home page). */
    public static function at(string $uri, ?int $siteId): ?ElementInterface
    {
        $element = Craft::$app->getElements()->getElementByUri($uri, $siteId, true);

        return $element !== null && self::isLive($element) ? $element : null;
    }

    /**
     * Where a link leads and what it's called. There's no address if it
     * leads to something visitors can't open.
     *
     * @return array{url: string|null, label: string, elementId: int|null}
     */
    public static function link(LinkData $link): array
    {
        $query = $link->getElementQuery();
        if ($query === null) {
            return [
                'url' => $link->getValue() !== '' ? $link->getUrl() : null,
                'label' => (string)$link->getLabel(),
                'elementId' => null,
            ];
        }

        // Asked again for each job. Craft keeps its first answer for as long
        // as the process lives, so one that works through a long queue would
        // never notice that an editor has hidden the entry.
        [$id, $url, $title] = Plugin::getInstance()->getDocuments()->getLookups()->remember(
            'link:' . serialize([$query->elementType, $query->id, $query->siteId, $query->preferSites]),
            static function() use ($query): array {
                $element = $query->one();

                return $element instanceof ElementInterface
                    ? [(int)$element->getCanonicalId(), self::isLive($element) ? (string)$element->getUrl() : '', (string)$element]
                    : [null, '', ''];
            },
        );

        return [
            'url' => $url !== '' ? $url . $link->urlSuffix : null,
            'label' => (string)($link->getLabel(true) ?? $title),
            'elementId' => $id,
        ];
    }

    /** Whether a page has a date on which it goes away again. */
    public static function expires(ElementInterface $element): bool
    {
        // Entries have one, and products and events of some plugins.
        return property_exists($element, 'expiryDate') && $element->expiryDate !== null;
    }

    /**
     * Those of many pages which visitors can open.
     *
     * @template T of array{elementId: int|string, siteId: int|string, type: string, ...}
     * @param list<T> $rows
     * @return list<T>
     */
    public static function filter(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_subclass_of($row['type'], ElementInterface::class)) {
                $ids[$row['type']][(int)$row['siteId']][(int)$row['elementId']] = true;
            }
        }
        $live = [];
        foreach ($ids as $type => $bySite) {
            foreach ($bySite as $siteId => $elementIds) {
                foreach (array_chunk(array_keys($elementIds), self::CHUNK) as $chunk) {
                    foreach ($type::find()->id($chunk)->siteId($siteId)->ids() as $id) {
                        $live["$id|$siteId"] = true;
                    }
                }
            }
        }

        return array_values(array_filter($rows, static fn(array $row): bool => isset($live[(int)$row['elementId'] . '|' . (int)$row['siteId']])));
    }

    /**
     * Where a page is on each site, as stored now: whether visitors can open
     * it there, and whether they know that address, also if it has expired
     * since, but not before it's published. Nobody asks the server for
     * "faq#shipping", which is a place on another page.
     *
     * @return array<int, Address> by site ID
     */
    public static function addresses(Element $element, ?int $siteId = null): array
    {
        $isEntry = $element instanceof Entry;
        $general = Craft::$app->getConfig()->getGeneral();
        // Since Craft 5.7
        $isStatic = $isEntry && property_exists($general, 'staticStatuses') && $general->staticStatuses;
        $query = (new Query())
            ->select(['es.siteId', 'es.uri', 'isEnabled' => 'e.enabled', 'isSiteEnabled' => 'es.enabled'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            // While Craft publishes a new page, its row still says that it's a draft.
            ->where(['es.elementId' => $element->id, 'e.draftId' => null, 'e.dateDeleted' => null])
            ->andWhere(['not', ['es.uri' => null]])
            ->andWhere(['not', ['es.uri' => '']])
            ->andFilterWhere(['es.siteId' => $siteId]);
        if ($isEntry) {
            $query->leftJoin(['n' => CraftTable::ENTRIES], '[[n.id]] = [[es.elementId]]')
                ->addSelect($isStatic ? ['n.status'] : ['n.postDate', 'n.expiryDate']);
        }
        $statuses = $isEntry ? [] : self::statuses($element, $siteId);
        // Craft counts the whole current minute as now.
        $now = new DateTime();
        $now = Db::prepareDateForDb($now->setTime((int)$now->format('H'), (int)$now->format('i'), 59));

        $addresses = [];
        foreach ($query->all() as $row) {
            $status = match (true) {
                $isStatic => (string)$row['status'],
                !$isEntry => $statuses[(int)$row['siteId']] ?? Element::STATUS_ENABLED,
                $row['postDate'] === null || $row['postDate'] > $now => Entry::STATUS_PENDING,
                $row['expiryDate'] !== null && $row['expiryDate'] <= $now => Entry::STATUS_EXPIRED,
                default => Entry::STATUS_LIVE,
            };
            $isKnown = $row['isEnabled'] && $row['isSiteEnabled'] && $status !== Entry::STATUS_PENDING
                && strpbrk((string)$row['uri'], '?#') === false;
            $addresses[(int)$row['siteId']] = [
                'uri' => (string)$row['uri'],
                'isKnown' => $isKnown,
                'isLive' => $isKnown && $status !== Entry::STATUS_EXPIRED,
            ];
        }

        return $addresses;
    }

    /**
     * The status on each site of an element which can be scheduled but isn't
     * an entry, like a product. Its plugin knows where the dates are.
     *
     * @return array<int, string|null> by site ID
     */
    private static function statuses(Element $element, ?int $siteId): array
    {
        if (!$element::hasStatuses() || !isset($element::statuses()[Entry::STATUS_PENDING])) {
            return [];
        }
        $statuses = [];
        foreach ($element::find()->id($element->id)->siteId($siteId ?? '*')->status(null)->all() as $stored) {
            $statuses[(int)$stored->siteId] = $stored->getStatus();
        }

        return $statuses;
    }
}
