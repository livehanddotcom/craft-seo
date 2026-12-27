<?php

declare(strict_types=1);

namespace LiveHand\Seo\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Site\Sites;
use Illuminate\Console\Command;
use LiveHand\Seo\Engine\Import\Seomatic\DefaultsImport;
use LiveHand\Seo\Engine\Import\Seomatic\Fidelity;
use LiveHand\Seo\Engine\Import\Seomatic\Note;

/**
 * What the importer commands share: --dry-run, and printing the defaults
 * and notes an import gives.
 */
abstract class ImportCommand extends Command
{
    use CraftCommand;

    protected function stdout(string $text): void
    {
        $this->output->write($text, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
    }

    protected function printDefaults(DefaultsImport $import, string $sourceName): void
    {
        $this->stdout("Defaults\n");
        foreach ($import->sites as $uid => $values) {
            $this->stdout('  Site “' . (app(Sites::class)->getAllSites(true)->firstWhere('uid', $uid)?->getName() ?? $uid) . "”\n");
            $this->printValues($values);
        }
        foreach ($import->entryTypes as $uid => $values) {
            $entryType = app(EntryTypes::class)->getEntryTypeByUid($uid);
            $this->stdout('  Entry type “' . ($entryType?->getUiLabel() ?? $uid) . "”\n");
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
                $this->stdout('  Custom sitemap URLs for “' . (app(Sites::class)->getAllSites(true)->firstWhere('uid', $uid)?->getName() ?? $uid) . '”: ' . implode(', ', $urls) . "\n");
            }
        }
        if ($import->notes !== []) {
            $this->stdout("\nNot exactly as in {$sourceName}\n");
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
        $label = $note->fidelity === Fidelity::Unsupported ? 'not imported' : 'approximate';
        $where = trim($note->where . ' · ' . $note->setting, ' ·');
        $this->stdout("  [{$label}] ");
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
