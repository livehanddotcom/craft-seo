<?php

namespace livehand\seo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\SiteGroup;
use craft\web\Controller;
use livehand\seo\engine\Schema\Identity as SchemaIdentity;
use livehand\seo\engine\Schema\OpeningHours;
use livehand\seo\engine\Schema\SchemaIssue;
use livehand\seo\engine\Schema\SchemaValidator;
use livehand\seo\Plugin;
use livehand\seo\services\Identity;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The identity screen: who each site group belongs to. Stored in Project
 * Config, so it's read-only where admin changes aren't allowed.
 */
class IdentityController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);

        return true;
    }

    /**
     * @param array<string, mixed>|null $config posted values after a failed save
     * @param array<string, string>|null $errors
     */
    public function actionEdit(?int $groupId = null, ?array $config = null, ?array $errors = null): Response
    {
        $sites = Craft::$app->getSites();
        $groups = array_values(array_filter(
            $sites->getAllGroups(),
            static fn(SiteGroup $group): bool => $sites->getSitesByGroupId((int)$group->id, true) !== [],
        ));
        $group = $groupId !== null ? $sites->getGroupById($groupId) : ($groups[0] ?? null);
        if ($group === null) {
            throw new NotFoundHttpException('Site group not found');
        }

        $service = Plugin::getInstance()->getIdentity();
        $groupSites = $sites->getSitesByGroupId((int)$group->id, true);
        $site = $groupSites[0] ?? null;
        $config ??= $service->getConfig($group);
        $errors ??= [];

        // The example is what pages output now, so only show it for saved values.
        $node = null;
        $issues = [];
        $identity = $errors === [] && $site !== null ? $service->forSite($site) : null;
        if ($identity !== null && $site !== null) {
            $home = rtrim((string)$site->getBaseUrl(), '/') . '/';
            $node = $identity->node($home);
            $issues = array_filter(
                SchemaValidator::validate([$node]),
                static fn(SchemaIssue $issue): bool => $issue->path !== 'url',
            );
        }

        $logo = $service->logoAsset($config, $site);
        $logoMissing = $logo === null && is_string($config['logo'] ?? null) && $config['logo'] !== '';
        $readOnly = !self::canEdit();

        $response = $this->asCpScreen()
            ->title(Craft::t('livehand-seo', 'Identity'))
            ->selectedSubnavItem(Plugin::NAV_SUBNAV_IDENTITY)
            ->crumbs(self::crumbs($groups, $group))
            ->contentTemplate('livehand-seo/identity/_edit', [
                'groups' => $groups,
                'group' => $group,
                'groupSites' => $groupSites,
                'config' => $config,
                'errors' => $errors,
                'logo' => $logo,
                'logoMissing' => $logoMissing,
                'node' => $node,
                'businessTypes' => SchemaIdentity::BUSINESS_TYPES,
                'days' => OpeningHours::DAYS,
                'issues' => array_values($issues),
                'readOnly' => $readOnly,
            ]);

        if ($readOnly) {
            return $response->noticeHtml(Craft::t('livehand-seo', 'The identity is stored in project config. Change it where admin changes are allowed, then deploy.'));
        }

        return $response
            ->action('livehand-seo/identity/save')
            ->redirectUrl('livehand/seo/identity/' . $group->id);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!self::canEdit()) {
            throw new ForbiddenHttpException('The identity can only be changed where admin changes are allowed.');
        }

        $group = Craft::$app->getSites()->getGroupById((int)$this->request->getRequiredBodyParam('groupId'))
            ?? throw new BadRequestHttpException('Unknown site group');
        $posted = $this->request->getBodyParam('identity');
        [$config, $errors] = Identity::clean(is_array($posted) ? $posted : []);

        if ($errors !== []) {
            // Show the social profiles as typed, invalid lines included.
            if (is_array($posted) && is_string($posted['sameAs'] ?? null)) {
                $config['sameAs'] = $posted['sameAs'];
            }

            return $this->asFailure(
                Craft::t('livehand-seo', 'Couldn’t save the identity.'),
                ['errors' => $errors],
                ['config' => $config, 'errors' => $errors],
            );
        }

        Plugin::getInstance()->getIdentity()->save($group, $config);

        return $this->asSuccess(Craft::t('livehand-seo', 'Identity saved. Pages are being updated in the background.'));
    }

    private static function canEdit(): bool
    {
        return Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    /**
     * A "Site group" menu first when there are several groups (each has its
     * own identity), as Craft's site menu works on other screens.
     *
     * @param SiteGroup[] $groups
     * @return list<array<string, mixed>>
     */
    private static function crumbs(array $groups, SiteGroup $group): array
    {
        $crumbs = [['label' => Plugin::getInstance()->productName(), 'url' => UrlHelper::cpUrl(Plugin::NAV_URL)]];
        if (count($groups) > 1) {
            array_unshift($crumbs, [
                'id' => 'site-group-crumb',
                'icon' => 'world',
                'iconAltText' => Craft::t('livehand-seo', 'Site group'),
                'label' => Craft::t('site', $group->getName()),
                'menu' => [
                    'label' => Craft::t('livehand-seo', 'Select site group'),
                    'items' => array_map(static fn(SiteGroup $g): array => [
                        'label' => Craft::t('site', $g->getName()),
                        'url' => UrlHelper::cpUrl('livehand/seo/identity/' . $g->id),
                        'selected' => $g->id === $group->id,
                    ], array_values($groups)),
                ],
            ]);
        }

        return $crumbs;
    }
}
