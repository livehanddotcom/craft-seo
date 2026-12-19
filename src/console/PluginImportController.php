<?php

namespace livehand\seo\console;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use livehand\seo\helpers\Sites;
use livehand\seo\engine\Import\Seomatic\DefaultsImport;
use livehand\seo\engine\Import\Seomatic\Fidelity;
use livehand\seo\engine\Import\Seomatic\Note;
use livehand\seo\helpers\Commerce;

/**
 * What the importer commands share: --dry-run, and printing the defaults
 * and notes an import gives.
 */
abstract class PluginImportController extends Controller
{
    /** Show what would be imported without saving anything. */
    public bool $dryRun = false;

    public $defaultAction = 'import';

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'import') {
            $options[] = 'dryRun';
        }

        return $options;
    }

    protected function printDefaults(DefaultsImport $import, string $sourceName): void
    {
        $this->stdout("Defaults\n", Console::BOLD);
        foreach ($import->sites as $uid => $values) {
            $this->stdout('  Site “' . (Sites::byUid($uid)?->getName() ?? $uid) . "”\n");
            $this->printValues($values);
        }
        foreach ($import->entryTypes as $uid => $values) {
            $entryType = Craft::$app->getEntries()->getEntryTypeByUid($uid);
            $this->stdout('  Entry type “' . ($entryType?->getUiLabel() ?? $uid) . "”\n");
            $this->printValues($values);
        }
        foreach ($import->categoryGroups as $uid => $values) {
            $group = Craft::$app->getCategories()->getGroupByUid($uid);
            $this->stdout('  Category group “' . ($group->name ?? $uid) . "”\n");
            $this->printValues($values);
        }
        foreach ($import->productTypes as $uid => $values) {
            $productType = Commerce::productTypeByUid($uid);
            $this->stdout('  Product type “' . ($productType->name ?? $uid) . "”\n");
            $this->printValues($values);
        }
        foreach ($import->identities as $config) {
            $this->stdout("  Identity: {$config['type']} “" . ($config['displayName'] ?? '') . "”\n");
        }
        if ($import->titleSeparator !== null) {
            $this->stdout("  Title separator: {$import->titleSeparator}\n");
        }
        foreach ($import->sitemaps as $uid => $lists) {
            $urls = array_merge(array_column($lists['urls'], 'url'), array_column($lists['sitemaps'], 'url'));
            if ($urls !== []) {
                $this->stdout('  Custom sitemap URLs for “' . (Sites::byUid($uid)?->getName() ?? $uid) . '”: ' . implode(', ', $urls) . "\n");
            }
        }
        if ($import->notes !== []) {
            $this->stdout("\nNot exactly as in {$sourceName}\n", Console::BOLD);
            foreach ($import->notes as $note) {
                $this->printNote($note);
            }
        }
    }

    /** @param array<string, mixed> $values */
    protected function printValues(array $values): void
    {
        foreach ($values as $key => $value) {
            $text = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                is_array($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                default => (string)$value,
            };
            $this->stdout("    {$key}: {$text}\n");
        }
    }

    protected function printNote(Note $note, string $suffix = ''): void
    {
        $color = $note->fidelity === Fidelity::Unsupported ? Console::FG_RED : Console::FG_YELLOW;
        $label = $note->fidelity === Fidelity::Unsupported ? 'not imported' : 'approximate';
        $where = trim($note->where . ' · ' . $note->setting, ' ·');
        $this->stdout("  [{$label}] ", $color);
        $this->stdout("{$where}: {$note->message}{$suffix}\n");
    }

    /** @param list<array{note: Note, count: int, examples: list<string>}> $notes */
    protected function printPageNotes(array $notes): void
    {
        foreach ($notes as $group) {
            $this->printNote(
                new Note($group['note']->fidelity, '', $group['note']->setting, $group['note']->message),
                " ({$group['count']}: " . implode(', ', $group['examples']) . ($group['count'] > count($group['examples']) ? ', …' : '') . ')',
            );
        }
    }
}
