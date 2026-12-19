<?php

namespace livehand\seo\services;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\web\RedirectRule;
use DateTime;
use DateTimeZone;
use livehand\seo\db\Table;
use livehand\seo\engine\Import\CraftConfigImporter;
use livehand\seo\engine\Import\DolphiqImporter;
use livehand\seo\engine\Import\ImportBatch;
use livehand\seo\engine\Import\ImportedRedirect;
use livehand\seo\engine\Import\ImportSite;
use livehand\seo\engine\Import\RedirectCsv;
use livehand\seo\engine\Import\RecranetImporter;
use livehand\seo\engine\Import\RedirectImportPlanner;
use livehand\seo\engine\Import\Ether\EtherRedirects;
use livehand\seo\engine\Import\RetourImporter;
use livehand\seo\engine\Import\SiteMap;
use livehand\seo\engine\Import\SproutImporter;
use livehand\seo\engine\Import\VenveoImporter;
use livehand\seo\engine\Redirect\MatchType;
use livehand\seo\engine\Redirect\RedirectPath;
use livehand\seo\Feature;
use livehand\seo\Plugin;
use Throwable;
use yii\base\Component;

/**
 * Imports redirects from Retour, SEO by Ether, Craft's config/redirects.php and CSV
 * files, and exports them as CSV.
 *
 * Every import is planned first (see RedirectImportPlanner): the preview
 * shows the plan, and importing saves it. Nothing that exists is
 * overwritten, so running an import twice is safe.
 */
class RedirectImports extends Component
{
    public const SOURCE_RETOUR = 'retour';
    public const SOURCE_CONFIG = 'config';
    public const SOURCE_CSV = 'csv';
    public const SOURCE_ETHER = 'ether';
    public const SOURCE_DOLPHIQ = 'dolphiq';
    public const SOURCE_VENVEO = 'venveo';
    public const SOURCE_SPROUT = 'sprout';
    public const SOURCE_RECRANET = 'recranet';

    /**
     * Other redirect plugins whose redirects can be imported: their name,
     * plugin handle, table, and columns that tell the table is theirs.
     */
    private const PLUGINS = [
        self::SOURCE_DOLPHIQ => ['name' => 'Redirect Manager (Dolphiq)', 'handle' => 'redirect', 'table' => '{{%dolphiq_redirects}}', 'columns' => ['sourceUrl', 'destinationUrl', 'statusCode']],
        self::SOURCE_VENVEO => ['name' => 'Redirects (Venveo)', 'handle' => 'vredirect', 'table' => '{{%venveo_redirects}}', 'columns' => ['sourceUrl', 'type', 'destinationElementId']],
        self::SOURCE_SPROUT => ['name' => 'Sprout Redirects', 'handle' => 'sprout-redirects', 'table' => '{{%sprout_redirects}}', 'columns' => ['oldUrl', 'newUrl', 'matchStrategy']],
        self::SOURCE_RECRANET => ['name' => 'Redirects (Recranet)', 'handle' => 'redirects', 'table' => '{{%redirects}}', 'columns' => ['fromUrl', 'toUrl', 'matchType']],
    ];

    private const RETOUR_TABLE = '{{%retour_static_redirects}}';

    /** SEO by Ether's redirects (its plugin handle is "seo"). */
    private const ETHER_TABLE = '{{%seo_redirects}}';

    /** Rows per insert statement. */
    private const CHUNK = 500;

    // Sources ----------------------------------------------------------------

    /** How many redirects Retour's table holds, or null if there's no such table. */
    public function retourCount(): ?int
    {
        if (Craft::$app->getDb()->getTableSchema(self::RETOUR_TABLE) === null) {
            return null;
        }

        return (int)(new Query())->from(self::RETOUR_TABLE)->count();
    }

    /** Whether Retour is installed and enabled, so it would still answer 404s. */
    public function retourActive(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled('retour');
    }

    /**
     * How many redirects SEO by Ether's table holds, or null if there's no
     * such table (or it's another plugin's).
     */
    public function etherCount(): ?int
    {
        $schema = Craft::$app->getDb()->getTableSchema(self::ETHER_TABLE);
        if ($schema === null || $schema->getColumn('uri') === null || $schema->getColumn('to') === null) {
            return null;
        }

        return (int)(new Query())->from(self::ETHER_TABLE)->count();
    }

    /** Whether SEO by Ether is installed and enabled, so it would still answer 404s. */
    public function etherActive(): bool
    {
        return Craft::$app->getPlugins()->isPluginEnabled('seo') && class_exists('ether\\seo\\Seo');
    }

    /** The other redirect plugins' sources ("dolphiq", "venveo"…). @return list<string> */
    public static function pluginSources(): array
    {
        return array_keys(self::PLUGINS);
    }

    /** A redirect plugin's name, or null for a source that isn't one. */
    public static function pluginName(string $source): ?string
    {
        return self::PLUGINS[$source]['name'] ?? null;
    }

    /**
     * How many redirects one of the other redirect plugins' tables holds,
     * or null if there's no such table (or it's another plugin's).
     */
    public function pluginCount(string $source): ?int
    {
        $plugin = self::PLUGINS[$source] ?? null;
        if ($plugin === null) {
            return null;
        }
        $schema = Craft::$app->getDb()->getTableSchema($plugin['table']);
        if ($schema === null) {
            return null;
        }
        foreach ($plugin['columns'] as $column) {
            if ($schema->getColumn($column) === null) {
                return null;
            }
        }

        return (int)(new Query())->from($plugin['table'])->count();
    }

    /** Whether one of the other redirect plugins is installed and enabled, so it would still answer 404s. */
    public function pluginActive(string $source): bool
    {
        $handle = self::PLUGINS[$source]['handle'] ?? null;

        return $handle !== null && Craft::$app->getPlugins()->isPluginEnabled($handle);
    }

    /**
     * The other redirect plugins with a redirects table here.
     *
     * @return list<array{source: string, name: string, count: int, active: bool}>
     */
    public function otherPlugins(): array
    {
        $found = [];
        foreach (array_keys(self::PLUGINS) as $source) {
            $count = $this->pluginCount($source);
            if ($count !== null) {
                $found[] = ['source' => $source, 'name' => self::PLUGINS[$source]['name'], 'count' => $count, 'active' => $this->pluginActive($source)];
            }
        }

        return $found;
    }

    /**
     * The other redirect plugins still installed and enabled.
     *
     * @return list<string> their names
     */
    public function activePluginNames(): array
    {
        $names = [];
        foreach (self::PLUGINS as $source => $plugin) {
            if ($this->pluginActive($source)) {
                $names[] = $plugin['name'];
            }
        }

        return $names;
    }

    /** How many rules config/redirects.php has. */
    public function configCount(): int
    {
        return count($this->configRules());
    }

    public function read(string $source, ?string $csv = null): ImportBatch
    {
        $sites = $this->sites();
        $batch = match ($source) {
            self::SOURCE_RETOUR => RetourImporter::read($this->retourRows(), $sites),
            self::SOURCE_CONFIG => CraftConfigImporter::read($this->configRules(), $sites, \craft\web\UrlRule::regexTokens()),
            self::SOURCE_CSV => RedirectCsv::read((string)$csv, $sites),
            self::SOURCE_ETHER => EtherRedirects::read($this->etherRows(), $sites),
            self::SOURCE_DOLPHIQ => DolphiqImporter::read($this->elementRows(self::SOURCE_DOLPHIQ), $sites),
            self::SOURCE_VENVEO => VenveoImporter::read($this->elementRows(self::SOURCE_VENVEO), $sites),
            self::SOURCE_SPROUT => SproutImporter::read($this->elementRows(self::SOURCE_SPROUT), $sites),
            self::SOURCE_RECRANET => RecranetImporter::read($this->recranetRows(), $sites),
            default => throw new \InvalidArgumentException("Unknown import source: {$source}"),
        };

        return $this->checkElements($batch, $sites);
    }

    /** What an import would do, without saving anything. */
    public function plan(ImportBatch $batch): ImportBatch
    {
        if (!Plugin::getInstance()->hasFeature(Feature::PatternRedirects)) {
            $exact = new ImportBatch([], $batch->skipped);
            foreach ($batch->redirects as $redirect) {
                if ($redirect->matchType === MatchType::Exact) {
                    $exact->add($redirect);
                } else {
                    $exact->skip($redirect->ref, $redirect->source, 'Pattern redirects aren’t included in this edition.');
                }
            }
            $batch = $exact;
        }

        return RedirectImportPlanner::plan(
            $batch,
            Plugin::getInstance()->getRedirects()->store(),
            fn(?string $siteId, string $source, MatchType $matchType): bool => (new Query())
                ->from(Table::REDIRECTS)
                ->where([
                    'sourceHash' => Redirects::storedSource($source, $matchType)['sourceHash'],
                    'siteId' => $siteId !== null ? (int)$siteId : null,
                    'matchType' => $matchType->value,
                ])
                ->exists(),
        );
    }

    /** Saves a plan. Returns how many redirects were added. */
    public function save(ImportBatch $plan): int
    {
        $columns = ['siteId', 'sourceHash', 'source', 'destination', 'statusCode', 'matchType', 'elementId', 'enabled', 'hitCount', 'lastHitAt'];
        $rows = [];
        $saved = 0;
        foreach ($plan->redirects as $redirect) {
            $stored = Redirects::storedSource($redirect->source, $redirect->matchType);
            $rows[] = [
                $redirect->siteId !== null ? (int)$redirect->siteId : null,
                $stored['sourceHash'],
                $stored['source'],
                self::storedDestination($redirect),
                $redirect->statusCode,
                $redirect->matchType->value,
                $redirect->elementId !== null ? (int)$redirect->elementId : null,
                $redirect->enabled,
                $redirect->hitCount,
                self::date($redirect->lastHit),
            ];
            if (count($rows) === self::CHUNK) {
                $saved += Db::batchInsert(Table::REDIRECTS, $columns, $rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            $saved += Db::batchInsert(Table::REDIRECTS, $columns, $rows);
        }
        Plugin::getInstance()->getRedirects()->changed();

        // These addresses have an answer now.
        $log = Plugin::getInstance()->getNotFoundLog();
        $bySite = [];
        $patterns = false;
        foreach ($plan->redirects as $redirect) {
            if ($redirect->enabled && $redirect->matchType === MatchType::Exact) {
                $bySite[$redirect->siteId ?? ''][] = $redirect->source;
            }
            $patterns = $patterns || ($redirect->enabled && $redirect->matchType !== MatchType::Exact);
        }
        foreach ($bySite as $siteId => $sources) {
            $log->forget($sources, $siteId === '' ? null : (int)$siteId);
        }
        if ($patterns) {
            $log->forgetAnsweredBy(Plugin::getInstance()->getRedirects()->patterns(), null);
        }

        return $saved;
    }

    // Export -----------------------------------------------------------------

    /**
     * Every redirect as CSV, in the format the importer reads back.
     * Automatic redirects are written with the page's current address, as
     * a fixed destination: element IDs mean nothing in another install.
     */
    public function exportCsv(): string
    {
        $sites = Craft::$app->getSites();
        $elements = Craft::$app->getElements();
        $rows = function() use ($sites, $elements): \Generator {
            $query = (new Query())->from(Table::REDIRECTS)->orderBy(['id' => SORT_ASC]);
            foreach ($query->each(500) as $row) {
                /** @var array<string, mixed> $row */
                $siteId = $row['siteId'] !== null ? (int)$row['siteId'] : null;
                $destination = $row['destination'] !== null ? (string)$row['destination'] : null;
                if ($row['elementId'] !== null) {
                    $element = $elements->getElementById((int)$row['elementId'], null, $siteId);
                    $uri = $element?->uri;
                    $destination = $uri === null ? $destination : ($uri === '__home__' ? '/' : $uri);
                }
                yield [
                    'source' => (string)$row['source'],
                    'destination' => $destination,
                    'statusCode' => (int)$row['statusCode'],
                    'site' => $siteId !== null ? (string)$sites->getSiteById($siteId)?->handle : '',
                    'enabled' => (bool)$row['enabled'],
                    'match' => (string)$row['matchType'],
                ];
            }
        };

        return RedirectCsv::write($rows());
    }

    // Helpers ----------------------------------------------------------------

    public function sites(): SiteMap
    {
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $sites[] = ImportSite::fromBaseUrl((string)$site->id, (string)$site->handle, (string)$site->getBaseUrl());
        }

        return new SiteMap($sites);
    }

    /** @return \Generator<array<string, mixed>> SEO by Ether's redirects, in its order */
    private function etherRows(): \Generator
    {
        if ($this->etherCount() === null) {
            return;
        }
        foreach ((new Query())->from(self::ETHER_TABLE)->orderBy(['order' => SORT_ASC, 'id' => SORT_ASC])->each(500) as $row) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    /**
     * Dolphiq's, Venveo's and Sprout's redirects are elements: one row per
     * site it's switched on for (the others don't use it), "enabled" when
     * the redirect as a whole is. Drafts, revisions and deleted ones are
     * left out; so are Sprout's nested structure entries, which Sprout
     * itself ignores.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function elementRows(string $source): \Generator
    {
        if ($this->pluginCount($source) === null) {
            return;
        }
        $table = self::PLUGINS[$source]['table'];
        $query = (new Query())
            ->select(['r.*', 'es.siteId', 'elementEnabled' => 'e.enabled'])
            ->from(['r' => $table])
            ->innerJoin(['e' => \craft\db\Table::ELEMENTS], '[[e.id]] = [[r.id]]')
            ->innerJoin(['es' => \craft\db\Table::ELEMENTS_SITES], '[[es.elementId]] = [[r.id]]')
            ->where(['e.dateDeleted' => null, 'e.draftId' => null, 'e.revisionId' => null, 'es.enabled' => true]);
        $order = ['r.id' => SORT_ASC, 'es.siteId' => SORT_ASC];
        if ($source === self::SOURCE_VENVEO) {
            $query->andWhere(['r.dateDeleted' => null]);
        } elseif ($source === self::SOURCE_SPROUT) {
            // Sprout keeps its redirects in a structure and only uses the top level, in structure order.
            $query->innerJoin(['se' => \craft\db\Table::STRUCTUREELEMENTS], '[[se.elementId]] = [[r.id]]')->andWhere(['se.level' => 1]);
            $order = ['se.lft' => SORT_ASC, 'es.siteId' => SORT_ASC];
        } elseif ($source === self::SOURCE_DOLPHIQ && Craft::$app->getDb()->getTableSchema($table)?->getColumn('priority') !== null) {
            $order = ['r.priority' => SORT_ASC] + $order;
        }
        foreach ($query->orderBy($order)->each(500) as $row) {
            /** @var array<string, mixed> $row */
            $row['enabled'] = self::isOn($row['elementEnabled'] ?? null);
            yield $row;
        }
    }

    /** @return \Generator<array<string, mixed>> Recranet's redirects, in the order it tries them */
    private function recranetRows(): \Generator
    {
        if ($this->pluginCount(self::SOURCE_RECRANET) === null) {
            return;
        }
        $table = self::PLUGINS[self::SOURCE_RECRANET]['table'];
        $order = Craft::$app->getDb()->getTableSchema($table)?->getColumn('priority') !== null
            ? ['priority' => SORT_ASC, 'id' => SORT_ASC]
            : ['id' => SORT_ASC];
        foreach ((new Query())->from($table)->orderBy($order)->each(500) as $row) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    /** A boolean column as MySQL (1/0) or PostgreSQL (true/false) returns it. */
    private static function isOn(mixed $value): bool
    {
        return is_bool($value) ? $value : !in_array(strtolower(trim((string)(is_scalar($value) ? $value : ''))), ['', '0', 'f', 'false'], true);
    }

    /** @return \Generator<array<string, mixed>> */
    private function retourRows(): \Generator
    {
        if (Craft::$app->getDb()->getTableSchema(self::RETOUR_TABLE) === null) {
            return;
        }
        foreach ((new Query())->from(self::RETOUR_TABLE)->orderBy(['id' => SORT_ASC])->each(500) as $row) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    /**
     * The rules in config/redirects.php, with rule objects turned into
     * arrays. Rules with a custom match function come back as null.
     *
     * @return array<string, mixed>
     */
    private function configRules(): array
    {
        try {
            $config = Craft::$app->getConfig()->getConfigFromFile('redirects');
        } catch (Throwable $e) {
            Craft::warning('Couldn’t read config/redirects.php: ' . $e->getMessage(), __METHOD__);

            return [];
        }
        if (!is_array($config)) {
            return [];
        }

        $rules = [];
        foreach ($config as $from => $rule) {
            if ($rule instanceof RedirectRule) {
                $from = is_string($from) ? $from : $rule->from;
                $rule = self::usesCustomMatch($rule) ? null : ['to' => $rule->to, 'statusCode' => $rule->statusCode];
            }
            $rules[(string)$from] = $rule;
        }

        return $rules;
    }

    private static function usesCustomMatch(RedirectRule $rule): bool
    {
        // The closure is private; reading it is the only way to tell.
        $property = new \ReflectionProperty(RedirectRule::class, '_match');

        return $property->isInitialized($rule);
    }

    /**
     * Element-following redirects (Retour short links) need their element
     * to exist here; otherwise they keep the address Retour had stored.
     */
    private function checkElements(ImportBatch $batch, SiteMap $sites): ImportBatch
    {
        $checked = new ImportBatch([], $batch->skipped);
        $elements = Craft::$app->getElements();
        foreach ($batch->redirects as $redirect) {
            if ($redirect->elementId === null || $elements->getElementTypeById((int)$redirect->elementId) !== null) {
                $checked->add($redirect);
                continue;
            }
            $site = $sites->byId($redirect->siteId);
            $destination = $site !== null && $redirect->destination !== null ? $sites->destinationFor($redirect->destination, $site) : null;
            if ($destination === null || $destination === '') {
                $checked->skip($redirect->ref, $redirect->source, 'It follows an element that doesn’t exist here.');
                continue;
            }
            $checked->add(new ImportedRedirect(
                $redirect->siteId, $redirect->source, $destination, $redirect->statusCode, $redirect->ref,
                $redirect->enabled, null, $redirect->hitCount, $redirect->lastHit,
            ));
        }

        return $checked;
    }

    /**
     * As Redirects::saveManual() stores it: paths without the leading
     * slash, "" for the home page; nothing for 410s and element redirects.
     */
    private static function storedDestination(ImportedRedirect $redirect): ?string
    {
        if ($redirect->statusCode === 410 || $redirect->elementId !== null || $redirect->destination === null) {
            return null;
        }
        $destination = trim($redirect->destination);

        return RedirectPath::isAbsolute($destination) ? $destination : ltrim($destination, '/');
    }

    /** Dates from other plugins are stored in UTC, like Craft's own. */
    private static function date(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return Db::prepareDateForDb(new DateTime($value, new DateTimeZone('UTC')));
        } catch (Throwable) {
            return null;
        }
    }
}
