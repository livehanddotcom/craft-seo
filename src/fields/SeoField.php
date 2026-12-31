<?php

namespace livehand\seo\fields;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\helpers\Json;
use craft\elements\Entry;
use GraphQL\Type\Definition\Type;
use livehand\seo\Feature;
use livehand\seo\gql\GraphQl;
use livehand\seo\helpers\FieldPath;
use livehand\seo\engine\Subject\Overrides;
use livehand\seo\Plugin;
use livehand\seo\web\assets\field\FieldAsset;
use Throwable;
use yii\db\Schema;

/**
 * Per-entry SEO overrides. The stored value is exactly the core's
 * Overrides::toArray(), so it versions with drafts and revisions and moves
 * between CMS adapters unchanged.
 */
class SeoField extends Field
{
    /** Flags edited through "Use default / Yes / No" selects. */
    private const TRI_STATE_FLAGS = ['noindex', 'nofollow', 'excludeFromSitemap'];

    /**
     * New SEO fields are translated per site: a German page needs its own
     * title and description. (Craft's default shares one value across
     * every site.) Saved fields keep their own setting.
     *
     * @param array<string, mixed> $config
     */
    public function __construct($config = [])
    {
        $config['translationMethod'] ??= self::TRANSLATION_METHOD_SITE;
        parent::__construct($config);
    }

    public static function displayName(): string
    {
        return Craft::t('livehand-seo', 'SEO');
    }

    public static function icon(): string
    {
        return 'magnifying-glass';
    }

    public static function phpType(): string
    {
        return Overrides::class;
    }

    public static function dbType(): array|string|null
    {
        return Schema::TYPE_JSON;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof Overrides) {
            return $value;
        }

        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }
        if (!is_array($value)) {
            return new Overrides();
        }

        // Posted selects arrive as '' (use default), '1' or '0'.
        foreach (self::TRI_STATE_FLAGS as $flag) {
            if (isset($value[$flag]) && is_string($value[$flag])) {
                $value[$flag] = match ($value[$flag]) {
                    '1' => true,
                    '0' => false,
                    default => null,
                };
            }
        }

        // Element select inputs post a list of IDs.
        if (isset($value['ogImageRef']) && is_array($value['ogImageRef'])) {
            $first = reset($value['ogImageRef']);
            $value['ogImageRef'] = $first === false ? null : (string)$first;
        }

        return Overrides::fromArray($value);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $value instanceof Overrides && !$value->isEmpty() ? $value->toArray() : null;
    }

    /**
     * The page's SEO tags as they're output (what the field's values end
     * up as), the same as the element's `livehandSeo` field.
     */
    public function getContentGqlType(): Type|array
    {
        if (!Plugin::getInstance()->hasFeature(Feature::GraphQl)) {
            return parent::getContentGqlType();
        }

        return GraphQl::elementField($this->handle);
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return !$value instanceof Overrides || $value->isEmpty();
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        // In a Content Block, $element is the block.
        $page = FieldPath::page($element);
        $entryType = $page instanceof Entry ? $page->getType() : null;

        return self::form(
            $this->handle,
            $value instanceof Overrides ? $value : new Overrides(),
            $page !== null ? self::preview($page) : null,
            $element?->siteId,
            $entryType !== null ? 'livehand/seo/defaults/entry-types/' . $entryType->id : null,
        );
    }

    /**
     * The inputs, with previews and what the checks find. A page without an
     * entry has the same (see TemplatePagesController).
     *
     * @param string $name what the inputs post under
     * @param array<string, mixed>|null $preview see Documents::preview()
     * @param string|null $defaultsUrl where the defaults of its entry type are
     */
    public static function form(string $name, Overrides $value, ?array $preview, ?int $siteId, ?string $defaultsUrl = null): string
    {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(FieldAsset::class);
        $view->registerTranslations('livehand-seo', [
            'No description: search engines will pick text from the page.',
            'No title.',
            'Too long: Google will likely cut off the end',
            'Should fit in Google’s results',
            'About {width} of {limit} px wide',
            '{count} characters',
            'default',
            'No social image',
        ]);

        $canEditDefaults = Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_DEFAULTS);

        return $view->renderTemplate('livehand-seo/_field/input', [
            'name' => $name,
            'value' => $value,
            'siteId' => $siteId,
            'preview' => $preview,
            'canEditDefaults' => $canEditDefaults,
            'defaultsUrl' => $canEditDefaults ? $defaultsUrl : null,
        ]);
    }

    /**
     * The preview is a convenience: if resolving fails (e.g. a broken
     * custom field), the inputs still render and the error is logged.
     *
     * @return array<string, mixed>|null
     */
    private static function preview(Element $element): ?array
    {
        try {
            return Plugin::getInstance()->getDocuments()->preview($element);
        } catch (Throwable $e) {
            Craft::warning('SEO preview failed: ' . $e->getMessage(), __METHOD__);

            return null;
        }
    }
}
