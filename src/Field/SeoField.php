<?php

declare(strict_types=1);

namespace LiveHand\Seo\Field;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\AssetSelect;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\Spacing;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use LiveHand\Seo\Cp\Text as Words;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Publishing\FailSafe;
use LiveHand\Seo\Publishing\FieldPath;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ContentBlock;
use CraftCms\Cms\Ui\Controls\Control;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as Input;
use CraftCms\Cms\Ui\Ui;
use LiveHand\Seo\Engine\Subject\Overrides;

final class SeoField extends Field
{
    private const FLAGS = [
        'noindex' => 'Hide from search engines (noindex)',
        'nofollow' => 'Don’t follow links (nofollow)',
        'excludeFromSitemap' => 'Leave out of the sitemap',
    ];

    public function __construct($config = [])
    {
        parent::__construct($config + ['translationMethod' => 'site']);
    }

    /**
     * The first SEO field in a list. If an entry has several, this is the one which counts.
     *
     * @param iterable<FieldInterface>|null $fields
     */
    public static function first(?iterable $fields): ?self
    {
        foreach ($fields ?? [] as $field) {
            if ($field instanceof self) {
                return $field;
            }
        }

        return null;
    }

    public static function displayName(): string
    {
        return 'SEO';
    }

    public function getContentGqlType(): \GraphQL\Type\Definition\Type|array
    {
        return \LiveHand\Seo\Feature::GraphQl->enabled()
            ? \LiveHand\Seo\Api\GraphQl::elementField($this->handle)
            : parent::getContentGqlType();
    }

    public static function dbType(): string
    {
        return Query::TYPE_JSON;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): Overrides
    {
        if ($value instanceof Overrides) {
            return $value;
        }

        if ($value === null || $value === '') {
            return new Overrides();
        }

        try {
            return $this->decode($value);
        } catch (\Throwable $error) {
            \LiveHand\Seo\Publishing\FailSafe::run(static fn () => logger()->warning(
                'Invalid stored SEO overrides. Using empty settings.', ['elementId' => $element?->id, 'reason' => $error::class]
            ));

            return new Overrides();
        }
    }

    private function decode(mixed $value): Overrides
    {
        if (is_string($value)) {
            $value = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \UnexpectedValueException('Expected an SEO settings object.');
        }

        foreach (self::FLAGS as $key => $label) {
            if (is_string($value[$key] ?? null)) {
                $value[$key] = match ($value[$key]) {
                    '1' => true,
                    '0' => false,
                    default => null,
                };
            }
        }

        if (is_array($value['ogImageRef'] ?? null)) {
            $value['ogImageRef'] = $value['ogImageRef'][0] ?? null;
        }
        if (is_int($value['ogImageRef'] ?? null)) {
            $value['ogImageRef'] = (string)$value['ogImageRef'];
        }

        return Overrides::fromArray($value);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): ?array
    {
        $overrides = $this->normalizeValue($value, $element);

        return $overrides->isEmpty() ? null : $overrides->toArray();
    }

    public function uiControl(FieldContext $context): Control
    {
        $values = $this->normalizeValue($context->value, $context->element)->toArray();
        $entry = FieldPath::entry($context->element);
        $preview = $entry && ($entry->sectionId || $entry->uri !== null)
            ? FailSafe::run(fn () => app(Documents::class)->preview($entry)) : null;
        $defaults = $preview['defaults'] ?? [];
        /** @var array<string, string> $html */
        $html = $preview ? (FailSafe::run(fn () => FieldHtml::parts(FieldHtml::page($entry), $this->handle, $preview, $entry->getType()->id)) ?? []) : [];

        // The group gives everything in it the space Craft has between fields.
        $ui = Ui::make([Group::make('seo-'.$this->handle, array_values(array_filter([
            $this->html('top', $html),
            $this->explained('title', Input::make(Words::t('SEO title'), Text::make('title')->value($values['title'])
                ->placeholder($defaults['title'] ?? ''))->instructions(Words::t('Leave blank to use the default.')), $html),
            $this->explained('description', Input::make(Words::t('SEO description'), Textarea::make('description')->rows(3)
                ->value($values['description'])->placeholder($defaults['description'] ?? ''))
                ->instructions(Words::t('Leave blank to use the default.')), $html),
            $this->html('previews', $html),
            Input::make(Words::t('Social image'), AssetSelect::make('ogImageRef')->elementType(Asset::class)
                ->criteria(['kind' => 'image'])->single()->value($values['ogImageRef'] ? (int)$values['ogImageRef'] : null))
                ->instructions(Words::t('Shown when the page is shared. 1200 × 630 works everywhere.')),
            $this->explained('ogTitle', Input::make(Words::t('Social title'), Text::make('ogTitle')->value($values['ogTitle'])), $html),
            $this->explained('ogDescription', Input::make(Words::t('Social description'), Textarea::make('ogDescription')->value($values['ogDescription'])), $html),
            $this->advanced($values, $defaults, $preview['url'] ?? '', $html),
            $this->html('schema', $html),
        ])))]);

        return ContentBlock::make($context->path)->clearable(false)->ui($ui)->value([]);
    }

    /**
     * Rarely needed and easy to get wrong, so folded away unless the page sets any of them.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $defaults
     * @param array<string, string> $html
     */
    private function advanced(array $values, array $defaults, string $url, array $html): Group
    {
        $flags = [];
        foreach (self::FLAGS as $key => $label) {
            $flags[$key] = Input::make(Words::t($label), Choice::make($key)->options([
                ['label' => Words::t(($defaults[$key] ?? false) ? 'Default (Yes)' : 'Default (No)'), 'value' => ''],
                ['label' => Words::t('Yes'), 'value' => '1'],
                ['label' => Words::t('No'), 'value' => '0'],
            ])->value(match ($values[$key]) {
                true => '1',
                false => '0',
                default => '',
            }));
        }
        // Hidden by its defaults: worth seeing without opening anything.
        $note = match (true) {
            (bool)($defaults['noindex'] ?? false) => Words::t('hidden from search engines by default'),
            (bool)($defaults['excludeFromSitemap'] ?? false) => Words::t('left out of the sitemap by default'),
            default => '',
        };
        $isSet = !empty($values['canonical']) || array_any(array_keys(self::FLAGS), static fn (string $key): bool => $values[$key] !== null);

        return Group::make('advanced-'.$this->handle, [
            $this->explained('canonical', Input::make(Words::t('Canonical URL'), Text::make('canonical')->value($values['canonical'])->placeholder($url))
                ->instructions(Words::t('Only set this if another URL should rank instead of this page.')), $html),
            $flags['noindex'],
            $this->explained('robots', $flags['nofollow'], $html),
            $flags['excludeFromSitemap'],
        ])->collapsible()->expanded($isSet || $note !== '')
            ->label(Words::t('Advanced: canonical URL, search engine visibility, sitemap').($note !== '' ? " ({$note})" : ''));
    }

    /**
     * An input with what we say about it right below: how long it is, and where its value comes from.
     *
     * @param array<string, string> $html
     */
    private function explained(string $key, Input $input, array $html): Node
    {
        $below = $this->html($key, $html);

        return $below ? Group::make("seo-{$this->handle}-{$key}", [$input, $below])->gap(Spacing::Small) : $input;
    }

    /**
     * Our own HTML between the inputs. There is none where a page has no preview.
     *
     * @param array<string, string> $html
     */
    private function html(string $key, array $html): ?TemplateContent
    {
        return ($html[$key] ?? '') === '' ? null
            : TemplateContent::make("seo-{$this->handle}-{$key}-html", $html[$key])->trusted();
    }
}
