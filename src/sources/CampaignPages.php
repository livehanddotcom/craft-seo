<?php

namespace livehand\seo\sources;

use Craft;
use craft\base\Element;
use craft\elements\db\ElementQueryInterface;
use craft\models\FieldLayout;
use putyourlightson\campaign\Campaign;
use putyourlightson\campaign\elements\CampaignElement;
use putyourlightson\campaign\elements\db\CampaignElementQuery;
use putyourlightson\campaign\models\CampaignTypeModel;
use putyourlightson\campaign\services\CampaignTypesService;
use Throwable;
use yii\base\Event;

/**
 * Campaign's web versions of emails ("view in browser"), by campaign type.
 * They're copies of newsletters, so they stay out of search results, the
 * sitemap and llms.txt unless a campaign type's defaults say otherwise.
 *
 * A campaign type has one site, and URLs when it has a URI format.
 * Campaign has no GraphQL API, so its pages have no livehandSeo field.
 */
final class CampaignPages extends PageSource
{
    private const PLUGIN_CLASS = 'putyourlightson\campaign\Campaign';
    private const TYPES_SERVICE = 'putyourlightson\campaign\services\CampaignTypesService';

    private ?bool $active = null;

    public function handle(): string
    {
        return 'campaigns';
    }

    public function kind(): string
    {
        return 'campaignType';
    }

    public function configKey(): string
    {
        return 'campaignTypes';
    }

    public function cpSegment(): string
    {
        return 'campaign-types';
    }

    public function elementType(): string
    {
        return CampaignElement::class;
    }

    public function isActive(): bool
    {
        return $this->active ??= class_exists(self::PLUGIN_CLASS)
            && Craft::$app->getPlugins()->getPlugin('campaign') !== null;
    }

    public function forget(): void
    {
        $this->active = null;
    }

    public function groupLabel(): string
    {
        return 'Campaign type';
    }

    public function groupsLabel(): string
    {
        return 'Campaign types';
    }

    public function screenTitle(PageGroup $group): string
    {
        return Craft::t('livehand-seo', 'SEO defaults for “{type}” campaigns', ['type' => $group->name]);
    }

    public function entryNote(): string
    {
        return Craft::t('livehand-seo', 'Here, {entry} is the campaign.', ['entry' => '<code>entry</code>']);
    }

    public function jsonLdNote(): string
    {
        return Craft::t('livehand-seo', 'Extra structured data for every campaign of this type.');
    }

    public function groups(): array
    {
        if (!$this->isActive()) {
            return [];
        }
        $types = array_values(Campaign::$plugin->campaignTypes->getAllCampaignTypes());
        usort($types, static fn(CampaignTypeModel $a, CampaignTypeModel $b): int => strcasecmp((string)$a->name, (string)$b->name));

        return array_map(fn(CampaignTypeModel $type): PageGroup => $this->group($type), $types);
    }

    public function groupById(int $id): ?PageGroup
    {
        return $this->isActive() ? $this->group(Campaign::$plugin->campaignTypes->getCampaignTypeById($id)) : null;
    }

    public function groupByUid(string $uid): ?PageGroup
    {
        return $this->isActive() ? $this->group(Campaign::$plugin->campaignTypes->getCampaignTypeByUid($uid)) : null;
    }

    public function groupByHandle(string $handle): ?PageGroup
    {
        return $this->isActive() ? $this->group(Campaign::$plugin->campaignTypes->getCampaignTypeByHandle($handle)) : null;
    }

    public function groupOf(Element $element): ?PageGroup
    {
        if (!$element instanceof CampaignElement || $element->campaignTypeId === null) {
            return null;
        }

        try {
            return $this->group($element->getCampaignType());
        } catch (Throwable) {
            return null; // its type was deleted
        }
    }

    public function fieldLayout(PageGroup $group): ?FieldLayout
    {
        return $group->model instanceof CampaignTypeModel ? $group->model->getFieldLayout() : null;
    }

    public function hasUrls(PageGroup $group, int $siteId): bool
    {
        return $group->model instanceof CampaignTypeModel
            && (int)$group->model->siteId === $siteId
            && trim((string)$group->model->uriFormat) !== '';
    }

    public function restrictQuery(ElementQueryInterface $query, int $groupId): void
    {
        if ($query instanceof CampaignElementQuery) {
            $query->campaignTypeId($groupId);
        }
    }

    public function groupTable(): ?array
    {
        return ['{{%campaign_campaigns}}', 'id', 'campaignTypeId'];
    }

    public function canGqlRead(PageGroup $group): bool
    {
        return false;
    }

    public function gqlInterface(): ?string
    {
        return null;
    }

    public function defaultFlags(): array
    {
        return ['noindex' => true, 'excludeFromSitemap' => true];
    }

    public function defaultFlagsNote(): ?string
    {
        return Craft::t('livehand-seo', 'Campaign pages are web versions of emails, so they’re hidden from search engines and left out of the sitemap and llms.txt. Choose No below to list them.');
    }

    public function registerListeners(callable $structureChanged): void
    {
        if (!class_exists(self::PLUGIN_CLASS)) {
            return;
        }
        // A campaign type's handle names its sitemap file.
        Event::on(self::TYPES_SERVICE, CampaignTypesService::EVENT_AFTER_SAVE_CAMPAIGN_TYPE, static fn() => $structureChanged());
        Event::on(self::TYPES_SERVICE, CampaignTypesService::EVENT_AFTER_DELETE_CAMPAIGN_TYPE, static fn() => $structureChanged());
    }

    private function group(?CampaignTypeModel $type): ?PageGroup
    {
        return $type !== null && $type->id !== null
            ? new PageGroup($this, (int)$type->id, (string)$type->uid, (string)$type->handle, (string)$type->name, $type)
            : null;
    }
}
