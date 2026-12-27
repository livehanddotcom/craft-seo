<?php

namespace livehand\seo\integrations\feedme;

use craft\elements\Asset;
use craft\feedme\base\Field;
use craft\feedme\base\FieldInterface;
use craft\feedme\helpers\DataHelper;
use craft\feedme\Plugin as FeedMe;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\fields\SeoField;
use livehand\seo\helpers\FieldPath;

/**
 * Feed Me: maps a feed's columns onto each part of the LiveHand SEO field.
 *
 * Only the parts that are mapped change. The others keep what the page
 * already has, so a feed that only brings descriptions leaves titles
 * alone. An empty value keeps what's there too, unless the feed is set
 * to "Set empty values", which clears it (back to the defaults).
 *
 * Loaded only by Feed Me, through FeedMe::registerListeners().
 */
class SeoFieldMapping extends Field implements FieldInterface
{
    public static string $name = 'LiveHand SEO';
    public static string $class = SeoField::class;

    /** The field's parts, by the key Overrides stores them under (the mapping template lists the same). */
    private const TEXT_PARTS = ['title', 'description', 'canonical', 'ogTitle', 'ogDescription'];
    private const IMAGE_PART = 'ogImageRef';
    private const FLAG_PARTS = ['noindex', 'nofollow', 'excludeFromSitemap'];

    public function getMappingTemplate(): string
    {
        return 'livehand-seo/_feedme/seo-field';
    }

    public function parseField(): mixed
    {
        $mapped = is_array($this->fieldInfo['fields'] ?? null) ? $this->fieldInfo['fields'] : [];
        $values = $this->current()->toArray();
        $setEmpty = (bool)($this->feed['setEmptyValues'] ?? false);
        $changed = false;

        foreach ([...self::TEXT_PARTS, self::IMAGE_PART, ...self::FLAG_PARTS] as $key) {
            $info = $mapped[$key] ?? null;
            if (!is_array($info) || ($info['node'] ?? '') === '' || ($info['node'] ?? '') === 'noimport') {
                continue;
            }
            // Not fetchValue(): it splits on "|", which a title may well contain.
            $raw = DataHelper::fetchSimpleValue($this->feedData, ['node' => $this->path($info['node'])] + $info);
            $raw = is_scalar($raw) ? trim((string)$raw) : '';
            if ($raw === '') {
                if ($setEmpty) {
                    $values[$key] = null;
                    $changed = true;
                }
                continue;
            }
            $value = match (true) {
                in_array($key, self::FLAG_PARTS, true) => self::flag($raw),
                $key === self::IMAGE_PART => self::assetId($raw),
                default => $raw,
            };
            if ($value === null) {
                FeedMe::info('LiveHand SEO: `{value}` isn’t a usable value for {part}; kept what the page has.', ['value' => $raw, 'part' => $key]);
                continue;
            }
            $values[$key] = $value;
            $changed = true;
        }

        return $changed ? $values : null;
    }

    /**
     * What the field has now. The element is always the page, also for a
     * field in one of its Content Blocks. A field in a Matrix block has
     * nothing yet: Feed Me makes new blocks on each import.
     */
    private function current(): Overrides
    {
        foreach (FieldPath::all($this->element?->getFieldLayout()) as $path => [$field]) {
            if ($field instanceof SeoField && $field->layoutElement?->uid === $this->field?->layoutElement?->uid) {
                [$owner] = FieldPath::find($this->element, $path) ?? [null];
                $value = $owner?->getFieldValue((string)$field->handle);

                return $value instanceof Overrides ? $value : new Overrides();
            }
        }

        return new Overrides();
    }

    /**
     * Where a column's value is. In a list, such as the blocks of a Matrix
     * field, that has a number: "blocks/0/title".
     */
    private function path(string $column): string
    {
        if (!isset($this->feedData[$column])) {
            foreach (array_keys($this->feedData) as $path) {
                if (preg_replace('~^\d+/|/\d+(?=/|$)~', '', (string)$path) === $column) {
                    return (string)$path;
                }
            }
        }

        return $column;
    }

    /** yes/no, true/false, 1/0, on/off; anything else isn't a value. */
    public static function flag(string $raw): ?bool
    {
        return match (strtolower($raw)) {
            '1', 'yes', 'y', 'true', 'on' => true,
            '0', 'no', 'n', 'false', 'off' => false,
            default => null,
        };
    }

    /**
     * An existing image asset, by ID, or by filename (from a URL or path
     * too). Images aren't uploaded: put them in a volume first.
     */
    public static function assetId(string $raw): ?string
    {
        if (ctype_digit($raw)) {
            $asset = Asset::find()->id((int)$raw)->kind(Asset::KIND_IMAGE)->status(null)->one();
        } else {
            $path = parse_url($raw, PHP_URL_PATH);
            $filename = rawurldecode(basename(is_string($path) && $path !== '' ? $path : $raw));
            $asset = $filename === '' ? null : Asset::find()->filename($filename)->kind(Asset::KIND_IMAGE)->status(null)->orderBy(['elements.id' => SORT_ASC])->one();
        }

        return $asset instanceof Asset ? (string)$asset->id : null;
    }
}
