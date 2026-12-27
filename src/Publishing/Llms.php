<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Database\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LiveHand\Seo\Engine\Llms\LlmsSettings;
use LiveHand\Seo\Engine\Llms\LlmsSectionSettings;
use LiveHand\Seo\Engine\Llms\PageOrder;

final class Llms
{
    public const CONFIG_KEY = 'livehandSeo.llms';
    public const SINGLES_KEY = 'singles';

    public function settings(Site $site): LlmsSettings
    {
        $value = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(self::configPath($site));

        $data = is_array($value) ? $value : [];
        if (is_array($data['sections'] ?? null)) {
            $data['sections'] = array_filter($data['sections'], self::available(...));
        }

        return LlmsSettings::fromArray($data);
    }

    private static function available(mixed $row): bool
    {
        $key = $row['key'] ?? null;
        return is_string($key) && ($key === self::SINGLES_KEY || $key === 'elementType:entry' || str_starts_with($key, 'section:'));
    }

    public function save(Site $site, LlmsSettings $settings): void
    {
        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        $message = "Update llms.txt for “{$site->handle}”";
        $data = $settings->toArray();
        // Only replace groups this version can edit. Preserve the original
        // settings and positions of unavailable groups, even on import.
        $saved = $projectConfig->get(self::configPath($site).'.sections');
        $sections = array_values(array_filter($data['sections'] ?? [], self::available(...)));
        foreach (array_values((array)$saved) as $position => $row) {
            if (!self::available($row)) {
                array_splice($sections, $position, 0, [$row]);
            }
        }
        if ($sections) {
            $data['sections'] = $sections;
        } else {
            unset($data['sections']);
        }
        if ($data !== []) {
            $projectConfig->set(self::configPath($site), $data, $message);

            return;
        }

        // Nothing set: remove the site's entry, and parents it leaves empty,
        // so no empty YAML file stays behind.
        $path = self::configPath($site);
        $projectConfig->remove($path, $message);
        while (($dot = strrpos($path, '.')) !== false && ($path = substr($path, 0, $dot)) !== 'livehandSeo') {
            if ($projectConfig->get($path) !== []) {
                break;
            }
            $projectConfig->remove($path, $message);
        }
    }

    private static function configPath(Site $site): string
    {
        return self::CONFIG_KEY . '.sites.' . $site->uid;
    }

    public function handwrittenSites(): array
    {
        $names = [];
        foreach (app(\CraftCms\Cms\Site\Sites::class)->getAllSites() as $site) {
            if ($site->hasUrls && $this->settings($site)->isCustom()) {
                $names[] = $site->getName();
            }
        }

        return $names;
    }

    public function physicalFile(Site $site): ?string
    {
        $path = parse_url((string)$site->getBaseUrl(), PHP_URL_PATH);
        $folder = is_string($path) ? trim($path, '/') : '';
        $file = public_path(($folder !== '' ? $folder . '/' : '') . 'llms.txt');
        if (!is_file($file)) {
            return null;
        }

        return $file;
    }

    public function homeDescription(Site $site): string
    {
        $home = Lookups::entryAt($site->id, '');

        return $home ? (Views::document($home)->description ?? '') : '';
    }

    /**
     * The groups of pages a site can offer: its single pages together, then each section
     * by name, then nested entries which have an address of their own.
     *
     * @return array<string,array{name: string, count: int, sections: list<?int>, structureId: ?int}>
     */
    public function groups(Site $site): array
    {
        $groups = [];
        foreach (app(Files::class)->groups($site) as $row) {
            $section = $row['section'];
            $isSingle = $section?->type === SectionType::Single;
            $key = $isSingle ? self::SINGLES_KEY : $row['key'];
            $groups[$key] ??= [
                'name' => $isSingle ? \CraftCms\Cms\t('Main pages', [], 'livehand-seo', $site->language) : $row['label'],
                'count' => 0,
                'sections' => [],
                'structureId' => $section?->type === SectionType::Structure ? $section->structureId : null,
            ];
            $groups[$key]['count'] += $row['count'];
            $groups[$key]['sections'][] = $section?->id;
        }
        uksort($groups, static fn (string $a, string $b): int => [$a !== self::SINGLES_KEY, $groups[$a]['sections'] === [null]]
            <=> [$b !== self::SINGLES_KEY, $groups[$b]['sections'] === [null]] ?: strnatcasecmp($groups[$a]['name'], $groups[$b]['name']));

        return $groups;
    }

    public function pages(Site $site, LlmsSectionSettings $section, array $group): Collection
    {
        $pages = Pages::listed($site->id)->limit($section->safeLimit());
        if ($group['sections'] === [null]) {
            $pages->whereNull('n.sectionId');
        } else {
            $pages->whereIntegerInRaw('n.sectionId', $group['sections']);
        }
        if ($section->order === PageOrder::Auto && $section->key === self::SINGLES_KEY) {
            $uri = DB::connection()->getQueryGrammar()->wrap('s.uri');
            $pages->orderByRaw("CASE WHEN $uri = '__home__' THEN 0 ELSE 1 END")->orderBy('s.title');
        } elseif ($section->order === PageOrder::Auto && $group['structureId'] !== null) {
            $pages->leftJoin(Table::STRUCTUREELEMENTS.' as t', static fn ($join) => $join->on('t.elementId', '=', 'p.elementId')
                ->where('t.structureId', $group['structureId']))->orderBy('t.lft');
        } elseif ($section->order === PageOrder::Title) {
            $pages->orderBy('s.title');
        } else {
            $grammar = DB::connection()->getQueryGrammar();
            $pages->orderByRaw('COALESCE('.$grammar->wrap('n.postDate').', '.$grammar->wrap('e.dateCreated').') DESC')->orderByDesc('p.elementId');
        }
        // Sort without the stored text, and read it afterwards.
        $ids = $pages->orderBy('p.elementId')->pluck('p.elementId');
        $rows = Pages::listed($site->id)->whereIntegerInRaw('p.elementId', $ids->all())
            ->get(['p.elementId', 'p.url', 'p.source', 'p.policy', 'p.document', 'p.text', 's.title', 'e.dateUpdated'])->keyBy('elementId');

        return $ids->map(static fn ($id) => $rows->get($id))->filter();
    }
}
