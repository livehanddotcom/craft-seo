<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Support\Url;
use Illuminate\Support\Facades\Gate;
use LiveHand\Seo\Plugin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use CraftCms\Cms\Site\Data\SiteGroup;
use CraftCms\Cms\Site\SiteGroups;
use LiveHand\Seo\Publishing\Documents;
use LiveHand\Seo\Engine\Schema\Identity as SchemaIdentity;
use LiveHand\Seo\Engine\Schema\OpeningHours;
use LiveHand\Seo\Engine\Schema\SchemaIssue;
use LiveHand\Seo\Engine\Schema\SchemaValidator;

final class IdentityController extends Screen
{
    public function index(?int $groupId = null, ?array $config = null, ?array $errors = null)
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        $sites = app(\CraftCms\Cms\Site\Sites::class);
        $groups = array_values(array_filter(
            app(\CraftCms\Cms\Site\SiteGroups::class)->getAllGroups()->all(),
            static fn(SiteGroup $group): bool => $sites->getSitesByGroupId((int)$group->id, true)->isNotEmpty(),
        ));
        $group = $groupId !== null ? app(SiteGroups::class)->getGroupById($groupId) : ($groups[0] ?? null);
        if ($group === null) {
            throw new NotFoundHttpException('Site group not found');
        }

        $service = app(Identity::class);
        $groupSites = $sites->getSitesByGroupId((int)$group->id, true)->all();
        $site = $groupSites[0] ?? null;
        $config ??= $service->getConfig($group);
        $errors ??= [];

        // The example is what pages output now, so only show it for saved values.
        $node = null;
        $issues = [];
        $identity = $errors === [] && $site !== null ? app(Documents::class)->identity($site) : null;
        if ($identity !== null) {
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

        return $this->screen('identity', Text::t('Identity'), self::groupMenu($groups,$group))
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

    }

    public function save()
    {
        Gate::authorize(Plugin::PERMISSION_DEFAULTS);
        if (!self::canEdit()) {
            throw new AccessDeniedHttpException('The identity can only be changed where admin changes are allowed.');
        }

        $group = app(SiteGroups::class)->getGroupById((int)$this->required('groupId'))
            ?? throw new BadRequestHttpException('Unknown site group');
        $posted = request()->input('identity');
        [$config, $errors] = Identity::clean(is_array($posted) ? $posted : []);

        if ($errors !== []) {
            // Show the social profiles as typed, invalid lines included.
            if (is_array($posted) && is_string($posted['sameAs'] ?? null)) {
                $config['sameAs'] = $posted['sameAs'];
            }

            if (!request()->expectsJson()) {
                $this->setFailFlash(Text::t('Couldn’t save the identity.'));
                return $this->index($group->id,$config,$errors);
            }
            return $this->asFailure(
                Text::t('Couldn’t save the identity.'),
                ['errors' => $errors],
            );
        }

        app(Identity::class)->save($group, $config);

        $message = Text::t('Identity saved. Pages are being updated in the background.');
        return request()->expectsJson() ? $this->asSuccess($message)
            : $this->redirect('livehand/seo/identity/'.$group->id)->with('success', $message);
    }

    private static function canEdit(): bool
    {
        return app(\CraftCms\Cms\Config\GeneralConfig::class)->allowAdminChanges;
    }

    private static function groupMenu(array $groups, SiteGroup $group): ?array
    {
        if (count($groups) < 2) {
            return null;
        }
        return [
            'id' => 'site-group-crumb',
            'icon' => 'world',
            'ariaLabel' => Text::t('Site group'),
            'label' => Text::name($group->getName()),
            'items' => array_map(static fn(SiteGroup $g): array => [
                'label' => Text::name($g->getName()),
                'href' => Url::cpUrl('livehand/seo/identity/' . $g->id),
                'selected' => $g->id === $group->id,
            ], array_values($groups)),
        ];
    }
}
