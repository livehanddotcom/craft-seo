<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Element\Elements;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\Validation\Rules\HandleRule;
use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LiveHand\Seo\Engine\Import\CraftConfigImporter;
use LiveHand\Seo\Engine\Import\DolphiqImporter;
use LiveHand\Seo\Engine\Import\Ether\EtherRedirects;
use LiveHand\Seo\Engine\Import\ImportBatch;
use LiveHand\Seo\Engine\Import\ImportSite;
use LiveHand\Seo\Engine\Import\ImportedRedirect;
use LiveHand\Seo\Engine\Import\RecranetImporter;
use LiveHand\Seo\Engine\Import\RedirectCsv;
use LiveHand\Seo\Engine\Import\RedirectImportPlanner;
use LiveHand\Seo\Engine\Import\RetourImporter;
use LiveHand\Seo\Engine\Import\SiteMap;
use LiveHand\Seo\Engine\Import\SproutImporter;
use LiveHand\Seo\Engine\Import\VenveoImporter;
use LiveHand\Seo\Engine\Redirect\MatchType;
use LiveHand\Seo\Engine\Redirect\RedirectPath;
use LiveHand\Seo\Feature;
use LiveHand\Seo\Redirects\NotFoundLog;
use LiveHand\Seo\Redirects\Redirects;
use Throwable;

final class RedirectImports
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
        self::SOURCE_DOLPHIQ => ['name' => 'Redirect Manager (Dolphiq)', 'handle' => 'redirect', 'table' => 'dolphiq_redirects', 'columns' => ['sourceUrl', 'destinationUrl', 'statusCode']],
        self::SOURCE_VENVEO => ['name' => 'Redirects (Venveo)', 'handle' => 'vredirect', 'table' => 'venveo_redirects', 'columns' => ['sourceUrl', 'type', 'destinationElementId']],
        self::SOURCE_SPROUT => ['name' => 'Sprout Redirects', 'handle' => 'sprout-redirects', 'table' => 'sprout_redirects', 'columns' => ['oldUrl', 'newUrl', 'matchStrategy']],
        self::SOURCE_RECRANET => ['name' => 'Redirects (Recranet)', 'handle' => 'redirects', 'table' => 'redirects', 'columns' => ['fromUrl', 'toUrl', 'matchType']],
    ];

    private const RETOUR_TABLE = 'retour_static_redirects';

    /** SEO by Ether's redirects (its plugin handle is "seo"). */
    private const ETHER_TABLE = 'seo_redirects';

    /** Rows per insert statement. */
    private const CHUNK = 500;

    // Sources ----------------------------------------------------------------

    /** How many redirects Retour's table holds, or null if there's no such table. */
    public function retourCount(): ?int
    {
        if (!Schema::hasTable(self::RETOUR_TABLE)) {
            return null;
        }

        return DB::table(self::RETOUR_TABLE)->count();
    }

    /** Whether Retour is installed and enabled, so it would still answer 404s. */
    public function retourActive(): bool
    {
        return app(Plugins::class)->isPluginEnabled('retour');
    }

    /**
     * How many redirects SEO by Ether's table holds, or null if there's no
     * such table (or it's another plugin's).
     */
    public function etherCount(): ?int
    {
        if (!Schema::hasColumns(self::ETHER_TABLE, ['uri', 'to'])) {
            return null;
        }

        return DB::table(self::ETHER_TABLE)->count();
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
        if (!Schema::hasColumns($plugin['table'], $plugin['columns'])) {
            return null;
        }

        return DB::table($plugin['table'])->count();
    }

    /** Whether one of the other redirect plugins is installed and enabled, so it would still answer 404s. */
    public function pluginActive(string $source): bool
    {
        $handle = self::PLUGINS[$source]['handle'] ?? null;

        return $handle !== null && app(Plugins::class)->isPluginEnabled($handle);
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

    /** How many rules config/craft/redirects.php has. */
    public function configCount(): int
    {
        return count($this->configRules());
    }

    public function read(string $source, ?string $csv = null): ImportBatch
    {
        $sites = $this->sites();
        $batch = match ($source) {
            self::SOURCE_RETOUR => RetourImporter::read($this->retourRows(), $sites),
            self::SOURCE_CONFIG => CraftConfigImporter::read($this->configRules(), $sites, self::tokens()),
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

    public static function named(): array
    {
        return ['config' => 'Craft redirects', 'ether' => 'SEO by Ether', 'retour' => 'Retour']
            + array_map(static fn (array $plugin) => $plugin['name'], self::PLUGINS);
    }

    public function sourceCount(string $source): ?int
    {
        return match ($source) {
            self::SOURCE_CONFIG => $this->configCount(),
            self::SOURCE_ETHER => $this->etherCount(),
            self::SOURCE_RETOUR => $this->retourCount(),
            default => $this->pluginCount($source),
        };
    }

    public function plan(ImportBatch $batch): ImportBatch
    {
        if (!Feature::PatternRedirects->enabled()) {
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
            app(Redirects::class)->store(),
            fn(?string $siteId, string $source, MatchType $matchType): bool => DB::table('livehandseo_redirects')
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
                $saved += self::insertBatch($columns, $rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            $saved += self::insertBatch($columns, $rows);
        }
        app(Redirects::class)->changed();

        // These addresses have an answer now.
        $log = app(NotFoundLog::class);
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
            $log->forgetAnsweredBy(app(Redirects::class)->patterns(), null);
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
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $elements = app(Elements::class);
        $rows = function() use ($sites, $elements): \Generator {
            $query = DB::table('livehandseo_redirects')->orderBy('id');
            foreach ($query->lazy(500) as $object) {
                $row = (array)$object;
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
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites(true) as $site) {
            $sites[] = ImportSite::fromBaseUrl((string)$site->id, (string)$site->handle, (string)$site->getBaseUrl());
        }

        return new SiteMap($sites);
    }

    private function etherRows(): \Generator
    {
        if ($this->etherCount() === null) {
            return;
        }
        foreach (DB::table(self::ETHER_TABLE)->orderBy('order')->orderBy('id')->lazy(self::CHUNK) as $row) {
            yield (array)$row;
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
        $query = DB::table("$table as r")
            ->select(['r.*', 'es.siteId', 'e.enabled as elementEnabled'])
            ->join('elements as e', 'e.id', '=', 'r.id')
            ->join('elements_sites as es', 'es.elementId', '=', 'r.id')
            ->whereNull('e.dateDeleted')->whereNull('e.draftId')->whereNull('e.revisionId')
            ->where('es.enabled', true);
        if ($source === self::SOURCE_VENVEO) {
            $query->whereNull('r.dateDeleted');
        } elseif ($source === self::SOURCE_SPROUT) {
            $query->join('structureelements as se', 'se.elementId', '=', 'r.id')
                ->where('se.level', 1)->orderBy('se.lft');
        } elseif (Schema::hasColumn($table, 'priority')) {
            $query->orderBy('r.priority');
        }
        foreach ($query->orderBy('r.id')->orderBy('es.siteId')->lazy(self::CHUNK) as $row) {
            yield ['enabled' => self::isOn($row->elementEnabled)] + (array)$row;
        }
    }

    /** @return \Generator<array<string, mixed>> Recranet's redirects, in the order it tries them */
    private function recranetRows(): \Generator
    {
        if ($this->pluginCount(self::SOURCE_RECRANET) === null) {
            return;
        }
        $table = self::PLUGINS[self::SOURCE_RECRANET]['table'];
        $query = DB::table($table);
        if (Schema::hasColumn($table, 'priority')) {
            $query->orderBy('priority');
        }
        foreach ($query->orderBy('id')->lazy(self::CHUNK) as $row) {
            yield (array)$row;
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
        if (!Schema::hasTable(self::RETOUR_TABLE)) {
            return;
        }
        foreach (DB::table(self::RETOUR_TABLE)->orderBy('id')->lazy(self::CHUNK) as $row) {
            yield (array)$row;
        }
    }

    private function configRules(): array
    {
        $rules = [];
        foreach (CraftRedirectRules::all() as $rule) {
            $rules[$rule->from] = $rule->match ? null : ['to' => $rule->to, 'statusCode' => $rule->statusCode];
        }
        return $rules;
    }

    /** Craft's RedirectRule expands these tokens privately. */
    private static function tokens(): array
    {
        $chars = '._-';
        $separator = Cms::config()->slugs->wordSeparator;
        if ($separator !== '/' && !str_contains($chars, $separator)) {
            $chars .= $separator;
        }
        return [
            '{slug}' => '(?:[\p{L}\p{N}\p{M}'.preg_quote($chars, '/').']+)',
            '{handle}' => '(?:'.HandleRule::$handlePattern.')',
            '{uid}' => '(?:'.\CraftCms\Cms\Support\Str::uuidPattern().')',
        ];
    }

    /**
     * Element-following redirects (Retour short links) need their element
     * to exist here; otherwise they keep the address Retour had stored.
     */
    private function checkElements(ImportBatch $batch, SiteMap $sites): ImportBatch
    {
        $checked = new ImportBatch([], $batch->skipped);
        $elements = app(Elements::class);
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

    private static function date(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTime($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    private static function insertBatch(array $columns, array $rows): int
    {
        $now = now()->utc();
        DB::table('livehandseo_redirects')->insert(array_map(static fn ($row) => array_combine($columns, $row)
            + ['uid' => (string)Str::uuid(), 'dateCreated' => $now, 'dateUpdated' => $now], $rows));

        return count($rows);
    }
}
