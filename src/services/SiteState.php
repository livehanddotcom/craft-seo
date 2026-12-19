<?php

namespace livehand\seo\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Site;
use livehand\seo\db\Table;
use livehand\seo\gql\GraphQl;
use livehand\seo\helpers\XDefault;
use livehand\seo\jobs\RefreshDocuments;
use livehand\seo\Plugin;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * Notices when sites change without Craft saying so, and refreshes their
 * pages. Stored tags and sitemap rows hold full URLs, and a site's address
 * is often an environment variable: a new domain, or a production database
 * copied to staging, changes it with no save and no project config change.
 * So do a site's name or language set that way, and x-default choices in
 * config/livehand-seo.php.
 *
 * What the stored pages were made with is kept in the database with them
 * (Table::STATE), so a copied database brings it along. Compared at the end
 * of control panel and console requests (one indexed query); never on the
 * front end.
 */
class SiteState extends Component
{
    private const NAME = 'sites';

    /**
     * Refreshes for changed sites, at most, in CHANGE_WINDOW seconds. An
     * address worked out from the request can differ between the control
     * panel and the console; every switch would refresh every page.
     */
    private const MAX_CHANGES = 3;
    private const CHANGE_WINDOW = 86400;

    /** @return int how many sites changed and are being refreshed */
    public function refreshIfSitesChanged(): int
    {
        $plugin = Plugin::getInstance();
        if (!Craft::$app->getIsInstalled() || !$plugin->isInstalled || Craft::$app->getPlugins()->isPluginUpdatePending($plugin)) {
            return 0;
        }
        $current = $this->current();
        if ($this->isSame($this->stored(), $current)) {
            return 0;
        }

        $mutex = Craft::$app->getMutex();
        $lock = 'livehand-seo:site-state';
        if (!$mutex->acquire($lock)) {
            return 0; // another request is on it
        }
        try {
            return $this->refreshChanged($current);
        } finally {
            $mutex->release($lock);
        }
    }

    /** @param array<string, array{shared: string, own: string}> $current */
    private function refreshChanged(array $current): int
    {
        $stored = $this->stored(); // again, under the lock
        if ($this->isSame($stored, $current)) {
            return 0;
        }
        $before = $stored['sites'] ?? [];
        if ($stored === null) {
            // A first install can have Craft pages but no SEO documents yet.
            $recovering = (new Query())->from(Table::DOCUMENTS)->exists();
            if ($recovering || (new Query())->from(CraftTable::ELEMENTS_SITES)->where(['not', ['uri' => null]])->exists()) {
                $this->recover();
            }
            // Only recovery counts towards the daily address change limit.
            $this->store(['sites' => $current, 'changes' => $recovering ? [time()] : []]);

            return $recovering ? count($current) : 0;
        }

        $groups = [];
        $alone = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $now = $current[(string)$site->uid] ?? null;
            $then = $before[(string)$site->uid] ?? null;
            if ($now === null || $then === null) {
                // Its address depends on the request, or the site is new:
                // its pages are saved as Craft adds them to it.
                continue;
            }
            if ($then['shared'] !== $now['shared']) {
                $groups[(int)$site->groupId] = true;
            } elseif ($then['own'] !== $now['own']) {
                $alone[(int)$site->id] = (int)$site->groupId;
            }
        }
        $alone = array_keys(array_filter($alone, static fn(int $groupId): bool => !isset($groups[$groupId])));
        $changes = array_values(array_filter($stored['changes'] ?? [], static fn(mixed $at): bool => is_int($at) && $at > time() - self::CHANGE_WINDOW));

        if ($groups !== [] || $alone !== []) {
            if (count($changes) >= self::MAX_CHANGES) {
                if (Craft::$app->getCache()->add('livehand-seo:site-state-held', 1, 3600)) {
                    Craft::warning('LiveHand SEO: the sites’ addresses, names or languages keep changing between requests, so pages aren’t being refreshed for now. Check that each site’s base URL is the same in the control panel and on the command line.', __METHOD__);
                }

                return 0;
            }
            $changes[] = time();
            $plugin = Plugin::getInstance();
            $defaults = $plugin->getDefaults();
            foreach (array_keys($groups) as $groupId) {
                $defaults->refreshGroup($groupId);
            }
            foreach ($alone as $siteId) {
                $defaults->refreshOneSite($siteId);
            }
            // What's cached holds the old addresses too.
            $plugin->getSitemaps()->invalidateAll();
            TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
            GraphQl::invalidateCaches();
            Craft::info('Refreshing SEO tags: a site’s address, name, language or x-default changed.', __METHOD__);
        }
        // Sites whose address depends on the request keep what was recorded.
        $this->store(['sites' => $current + array_intersect_key($before, $this->siteUids()), 'changes' => $changes]);

        return count($groups) + count($alone);
    }

    /** Catch up on saves we missed, including links between translations. */
    public function recover(?Site $site = null): void
    {
        $plugin = Plugin::getInstance();
        $sites = Craft::$app->getSites();
        $ids = $site === null ? null : array_map(static fn(Site $s): int => (int)$s->id, $sites->getSitesByGroupId((int)$site->groupId, true));
        if ($ids !== null && count($ids) === count($sites->getAllSites(true))) {
            $ids = null;
        }

        // Trash applies to the whole element. Only collect notifications
        // for removals, never for the refresh of all the surviving pages.
        $documents = $plugin->getDocuments();
        $documents->forgetTrashed();
        $plugin->getIndexNow()->collecting(fn() => $documents->forgetWithoutUrl(null, $ids));
        $plugin->getSitemaps()->invalidateAll();
        TagDependency::invalidate(Craft::$app->getCache(), Documents::PAGE_HEAD_TAG);
        GraphQl::invalidateCaches();

        foreach ($ids ?? [null] as $siteId) {
            foreach (Craft::$app->getElements()->getAllElementTypes() as $type) {
                /** @var class-string<ElementInterface> $type */
                if ($type::hasUris()) {
                    RefreshDocuments::queue(['elementType' => $type, 'siteId' => $siteId, 'contentMayHaveChanged' => true]);
                }
            }
        }
    }

    /**
     * What each site's pages are made with now: `shared` is what other
     * sites in its group show too (hreflang links), `own` only its own
     * pages. Sites whose address depends on the request are left out.
     *
     * @return array<string, array{shared: string, own: string}> by site UID
     */
    private function current(): array
    {
        $current = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            if (self::dependsOnRequest($site)) {
                continue;
            }
            $current[(string)$site->uid] = [
                'shared' => self::hash([(string)$site->getBaseUrl(), $site->language, (bool)$site->getEnabled(), (bool)$site->primary, XDefault::isXDefault($site)]),
                'own' => self::hash([$site->getName()]),
            ];
        }

        return $current;
    }

    /**
     * Whether Craft works the site's address out from each request: `@web`
     * without an alias of its own. It's then different on the command line.
     */
    private static function dependsOnRequest(Site $site): bool
    {
        if (!Craft::$app->getRequest()->isWebAliasSetDynamically) {
            return false;
        }
        $url = (string)$site->getBaseUrl(false);
        $aliases = Craft::$app->getConfig()->getGeneral()->aliases;
        for ($i = 0; $i < 5; $i++) {
            if (preg_match('/^\$(\w+)(.*)$/s', $url, $match)) {
                $url = (string)App::env($match[1]) . $match[2];
            } elseif (str_starts_with($url, '@web')) {
                return true;
            } elseif (preg_match('~^(@[^/]+)(.*)$~s', $url, $match) && is_string($aliases[$match[1]] ?? null)) {
                $url = $aliases[$match[1]] . $match[2];
            } else {
                return false;
            }
        }

        return false;
    }

    /**
     * @param array{sites: array<string, array{shared: string, own: string}>, changes: list<int>}|null $stored
     * @param array<string, array{shared: string, own: string}> $current
     */
    private function isSame(?array $stored, array $current): bool
    {
        // Sites left out of $current (see dependsOnRequest()) don't count;
        // neither do sites that are gone (see Defaults::handleDeletedCraftSite()).
        return $stored !== null && array_intersect_key($stored['sites'], $current) == $current;
    }

    /** @return array<string, true> */
    private function siteUids(): array
    {
        $uids = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $uids[(string)$site->uid] = true;
        }

        return $uids;
    }

    /** @return array{sites: array<string, array{shared: string, own: string}>, changes: list<int>}|null */
    private function stored(): ?array
    {
        $value = (new Query())->select(['value'])->from(Table::STATE)->where(['name' => self::NAME])->scalar();
        $data = is_string($value) ? Json::decodeIfJson($value) : null;
        if (!is_array($data) || !is_array($data['sites'] ?? null)) {
            return null;
        }
        $sites = array_filter($data['sites'], static fn(mixed $site): bool => is_array($site) && is_string($site['shared'] ?? null) && is_string($site['own'] ?? null));

        return ['sites' => $sites, 'changes' => array_values(array_filter((array)($data['changes'] ?? []), 'is_int'))];
    }

    /** @param array{sites: array<string, array{shared: string, own: string}>, changes: list<int>} $state */
    private function store(array $state): void
    {
        $value = Json::encode($state);
        Db::upsert(Table::STATE, ['name' => self::NAME, 'value' => $value], ['value' => $value]);
    }

    /** @param list<mixed> $values */
    private static function hash(array $values): string
    {
        return substr(hash('sha256', Json::encode($values)), 0, 16);
    }

    /**
     * Nothing recorded, as before the first check: the next one refreshes
     * every stored page. Done when the plugin is disabled (see
     * Plugin::registerTurnOff()), and by tests.
     */
    public function forget(): void
    {
        Db::delete(Table::STATE, ['name' => self::NAME]);
    }
}
