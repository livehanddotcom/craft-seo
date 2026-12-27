<?php

declare(strict_types=1);

namespace LiveHand\Seo\Publishing;

use CraftCms\Cms\Address\Elements\Address;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Addresses;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Data\MultiOptionsFieldData;
use CraftCms\Cms\Field\Data\OptionData;
use CraftCms\Cms\Field\Data\SingleOptionFieldData;
use CraftCms\Cms\Field\Date;
use CraftCms\Cms\Field\Elements\ContentBlock as Block;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Table;
use CraftCms\Cms\Field\Time;
use CraftCms\Cms\Field\Users;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Money as MoneyHelper;
use CraftCms\Cms\Twig\Contracts\SafeHtml;
use CraftCms\Cms\User\Elements\User;
use DateTimeInterface;
use Illuminate\Support\Collection;
use IntlDateFormatter;
use LiveHand\Seo\Cp\Text;
use LiveHand\Seo\Engine\Document\SeoDocument;
use LiveHand\Seo\Engine\Markdown\HtmlToMarkdown;
use LiveHand\Seo\Engine\Markdown\MarkdownPage;
use LiveHand\Seo\Engine\Markdown\MarkdownText;
use LiveHand\Seo\Field\SeoField;
use Money\Money;
use Throwable;
use Twig\Markup;

final class Markdown
{
    private const MAX_DEPTH = 3;

    public function __construct(private readonly Page $page, private readonly ?array $previewChoices = null) {}

    /** @return list<string> The handles of the chosen fields */
    public function selected(Entry|Block $element): array
    {
        $uid = $element instanceof Entry ? $element->getType()->uid : $element->getField()->uid;
        $choices = $this->previewChoices === null ? app(ProjectConfig::class)->get('livehandSeo.fullText.'.$uid)
            : ($this->previewChoices[$uid] ?? []);
        $handles = [];
        foreach ($element->getFieldLayout()?->getVisibleCustomFields($element) ?? [] as $field) {
            if (self::hasText($field) && in_array($field->layoutElement->uid ?? null, (array)$choices, true)) {
                $handles[] = $field->handle;
            }
        }

        return $handles;
    }

    public function build(SeoDocument $document, Defaults $defaults): ?MarkdownPage
    {
        $element = $this->page->entry;
        if (!$document->robots->index || $defaults->excludesFromMarkdown($element)
            || $defaults->paywall($element) || !$this->selected($element) || $element->getRoute() === null) {
            return null;
        }
        $title = trim((string)$element->title);

        return new MarkdownPage($title !== '' ? $title : (string)$document->title, (string)$this->page->url(),
            (string)$document->description, [], Visitor::of($element->getSite(), fn () => $this->blocks($element, 0)));
    }

    public static function hasText(FieldInterface $field): bool
    {
        return !$field instanceof SeoField && !$field instanceof Users && !$field instanceof Addresses;
    }

    public static function pageUri(string $path): ?string
    {
        $path = trim($path, '/');
        if (!str_ends_with(strtolower($path), '.md')) {
            return null;
        }
        $path = substr($path, 0, -3);
        foreach (['index.html', 'index'] as $index) {
            if (strtolower($path) === $index) {
                return '';
            }
            if (str_ends_with(strtolower($path), '/' . $index)) {
                return substr($path, 0, -strlen($index) - 1);
            }
        }

        return $path !== '' ? $path : null;
    }

    public static function markdownUrl(string $url): string
    {
        $cut = strcspn($url, '?#');
        $path = substr($url, 0, $cut);
        // Addresses ending in "/" name a folder: its index (as llmstxt.org suggests).
        $path = str_ends_with($path, '/') ? $path . 'index.html.md' : $path . '.md';

        return $path . substr($url, $cut);
    }

    private function blocks(Entry|Block $element, int $depth): array
    {
        $layout = $element->getFieldLayout();
        if ($layout === null) {
            return [];
        }
        $selected = $this->selected($element);
        $blocks = [];
        foreach ($layout->getVisibleCustomFields($element) as $field) {
            if ($field instanceof SeoField || !in_array($field->handle, $selected, true)) {
                continue;
            }
            try {
                $block = trim($this->field($element, $field, $depth));
            } catch (Throwable $e) {
                logger()->warning("Couldn’t write the {$field->handle} field of element {$element->id} as Markdown: " . $e->getMessage());
                continue;
            }
            if ($block !== '') {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    private function field(Entry|Block $owner, FieldInterface $field, int $depth): string
    {
        if ($field instanceof ContentBlock) {
            return implode("\n\n", $this->blocks(FieldPath::block($owner, $field), $depth));
        }
        $label = '**' . MarkdownText::escape(trim(Text::field($field))) . ':**';
        $value = $this->page->read($owner, $field);

        return match (true) {
            $value instanceof Markup, $value instanceof SafeHtml => HtmlToMarkdown::convert($this->page->html($owner, $field, $value), (string)$this->page->url(), 2),
            $field instanceof Matrix => $this->nested($this->page->elements($owner, $field), $depth),
            $value instanceof ElementQueryInterface, $value instanceof Collection => $this->related($label, $this->page->elements($owner, $field)),
            $value instanceof LinkData => ($link = $this->link($value)) !== '' ? $label . ' ' . $link : '',
            $value instanceof SingleOptionFieldData => $this->options($label, $field, ($value->value ?? '') !== '' ? [$value] : []),
            $value instanceof MultiOptionsFieldData => $this->options($label, $field, $value),
            $field instanceof Table && is_array($value) => $this->table($label, $field, $value),
            $field instanceof PlainText => MarkdownText::paragraphs((string)$value),
            $value instanceof DateTimeInterface => $label . ' ' . MarkdownText::escape(match (true) {
                $field instanceof Time => self::date($value, false, true),
                $field instanceof Date => self::date($value, $field->showDate, $field->showTime) . ($field->showTime && $field->showTimeZone ? $value->format(' T') : ''),
                default => self::date($value),
            }),
            $value instanceof Money => $label . ' ' . MarkdownText::escape((string)MoneyHelper::toString($value)),
            is_int($value), is_float($value) => $label . ' ' . $value,
            is_string($value) && trim($value) !== '' => $label . ' ' . MarkdownText::escape(trim((string)preg_replace('/\s+/u', ' ', $value))),
            default => '',
        };
    }

    private function nested(array $entries, int $depth): string
    {
        if ($depth >= self::MAX_DEPTH) {
            return '';
        }
        $parts = [];
        foreach ($entries as $entry) {
            // A type of block with no fields chosen: not its title either.
            if (!$entry instanceof Entry || !$this->selected($entry)) {
                continue;
            }
            $title = trim((string)$entry->title);
            if ($title !== '' && $entry->getType()->hasTitleField) {
                $parts[] = '### ' . MarkdownText::escape($title);
            }
            array_push($parts, ...$this->blocks($entry, $depth + 1));
        }

        return implode("\n\n", $parts);
    }

    private function related(string $label, array $elements): string
    {
        $images = [];
        $links = [];
        foreach ($elements as $element) {
            if ($element instanceof User || $element instanceof Address) {
                continue;
            }
            $url = $element instanceof Asset ? Page::fileUrl($element, $this->page->entry->getSite()) : $element->getUrl();
            $title = trim((string)$element);
            if ($element instanceof Asset) {
                if ($url === null) {
                    continue;
                }
                if ($element->kind === 'image') {
                    $images[] = MarkdownText::image((string)($element->alt ?: $element->title), $url);
                } else {
                    $links[] = '- ' . MarkdownText::link($title !== '' ? $title : $element->getFilename(), $url);
                }
                continue;
            }
            if ($title === '' && $url === null) {
                continue;
            }
            $links[] = '- ' . ($url !== null ? MarkdownText::link($title, $url) : MarkdownText::escape($title));
        }

        $parts = $images !== [] ? [implode("\n\n", $images)] : [];
        if ($links !== []) {
            $parts[] = $label . "\n" . implode("\n", $links);
        }

        return implode("\n\n", $parts);
    }

    /** Nothing for a link to an entry visitors can't see. */
    private function link(LinkData $link): string
    {
        $url = $link->getUrl(false);

        return $url !== '' ? MarkdownText::link((string)($link->getLabel() ?: $url), $this->page->link($url)) : '';
    }

    /** @param iterable<OptionData> $options */
    private function options(string $label, FieldInterface $field, iterable $options): string
    {
        $names = array_map(MarkdownText::escape(...), Text::options($field, $options));

        return $names !== [] ? $label . ' ' . implode(', ', $names) : '';
    }

    private function table(string $label, Table $field, array $rows): string
    {
        $columns = array_filter($field->columns, 'is_array');
        if ($columns === []) {
            return '';
        }
        $table = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [];
            foreach ($columns as $id => $column) {
                $cell = $row[$id] ?? $row[$column['handle'] ?? ''] ?? null;
                $isTime = $column['type'] === 'time';
                $cells[] = match (true) {
                    $cell instanceof LinkData => $this->link($cell),
                    $cell instanceof DateTimeInterface => MarkdownText::escape(self::date($cell, !$isTime, $isTime)),
                    is_bool($cell) => $cell ? '✓' : '',
                    is_scalar($cell) => MarkdownText::escape((string)$cell),
                    default => '',
                };
            }
            // A new table field starts with one empty row.
            if (implode('', $cells) !== '') {
                $table[] = $cells;
            }
        }
        if (!$table) {
            return '';
        }
        $headings = array_values(array_map(static fn(array $column): string => MarkdownText::escape(Text::heading($column)), $columns));

        return $label . "\n\n" . MarkdownText::table([$headings, ...$table], true, true);
    }

    /** As the site's language writes it, such as "December 23, 2026 at 9:30 AM". */
    private static function date(DateTimeInterface $date, bool $hasDate = true, bool $hasTime = false): string
    {
        return (string)(new IntlDateFormatter(app()->getLocale(), $hasDate ? IntlDateFormatter::LONG : IntlDateFormatter::NONE,
            $hasTime ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE, $date->getTimezone()))->format($date);
    }
}
