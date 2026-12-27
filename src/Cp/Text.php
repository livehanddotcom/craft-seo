<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Field\BaseOptionsField;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Data\OptionData;
use CraftCms\Cms\Support\Facades\I18N;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Text
{
    public static function t(string $message, array $params = []): string
    {
        return \CraftCms\Cms\t($message, $params, 'livehand-seo');
    }

    /** For the names and progress of jobs: Craft translates them for each person who looks at the queue. */
    public static function prep(string $message, array $params = []): string
    {
        return I18N::prep($message, $params, 'livehand-seo');
    }

    /** What the owner of the site calls something. Craft lets them translate it. */
    public static function name(string $name): string
    {
        $translation = \CraftCms\Cms\t($name, category: 'site');

        // Craft gives nothing for "0".
        return $translation !== '' ? $translation : $name;
    }

    /** A field's name where it's used. If its label is hidden there, Craft calls the field itself "__blank__". */
    public static function field(FieldInterface $field): string
    {
        $label = $field->layoutElement?->label();

        return is_string($label) && $label !== '' ? $label : (string)$field->handle;
    }

    /** @param array<string,mixed> $column Without a heading if it was left blank */
    public static function heading(array $column): string
    {
        $heading = $column['heading'] ?? '';

        return is_scalar($heading) ? self::name((string)$heading) : '';
    }

    /**
     * The names of what somebody chose. An option which an author typed in has none, so it's
     * shown as it is. One which is gone from the field has none either, and isn't shown.
     *
     * @param iterable<OptionData> $options
     * @return list<string>
     */
    public static function options(FieldInterface $field, iterable $options): array
    {
        $isOpen = $field instanceof BaseOptionsField && $field->customOptions;
        $names = [];
        foreach ($options as $option) {
            $name = $option->valid ? self::name((string)$option->label) : ($isOpen ? (string)$option->value : '');
            if ($option->selected && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Only the rows with this text somewhere in one of the columns, whatever its capitals.
     *
     * @param list<string> $columns
     */
    public static function find(Builder $query, array $columns, string $text): void
    {
        $pattern = '%'.addcslashes(trim($text), '%_\\').'%';
        $isSqlite = DB::connection()->isSqlite();
        $query->where(static function (Builder $query) use ($columns, $pattern, $isSqlite) {
            foreach ($columns as $column) {
                // SQLite has to be told that a backslash escapes.
                $isSqlite
                    ? $query->orWhereRaw($query->getGrammar()->wrap($column)." like ? escape '\\'", [$pattern])
                    : $query->orWhereLike($column, $pattern);
            }
        });
    }
}
