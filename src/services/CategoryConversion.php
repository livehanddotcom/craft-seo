<?php

namespace livehand\seo\services;

use Craft;
use craft\console\controllers\EntrifyController;
use craft\db\Query;
use craft\db\Table;
use craft\models\EntryType;
use livehand\seo\Plugin;
use yii\base\ActionEvent;
use yii\base\Event;
use yii\console\ExitCode;

/**
 * Entrify changes the element type with SQL. The normal element-save
 * listeners never see the old group and the new entry type together.
 */
final class CategoryConversion
{
    private const CONFLICTS = 'livehandSeo.categoryConflicts';

    public static function register(): void
    {
        Event::on(EntrifyController::class, EntrifyController::EVENT_BEFORE_ACTION, static function(ActionEvent $event): void {
            $controller = $event->sender;
            if ($event->action->id !== 'categories' || !$controller instanceof EntrifyController || !self::writable()) {
                return;
            }

            // The command may prompt for the group after this event. Keep one
            // real ID per configured group, including a record of empty groups.
            $groups = [];
            foreach (self::sources() as $uid => $_) {
                $group = Craft::$app->getCategories()->getGroupByUid($uid);
                if ($group !== null) {
                    $groups[$uid] = (new Query())->from(['c' => Table::CATEGORIES])
                        ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[c.id]]')
                        ->where(['c.groupId' => $group->id, 'e.dateDeleted' => null])
                        ->select('c.id')->scalar();
                }
            }
            $controller->on(EntrifyController::EVENT_AFTER_ACTION, static function(ActionEvent $after) use ($groups, $controller): void {
                if ($after->action->id !== 'categories' || $after->result !== ExitCode::OK || !self::writable()) {
                    return;
                }
                foreach ($groups as $uid => $id) {
                    $type = self::target($controller, $uid, $id);
                    if ($type === null) {
                        continue;
                    }
                    if (!self::assign($uid, $type)) {
                        $controller->stderr("LiveHand SEO kept the existing defaults for $type->name. The category settings are still available under SEO issues.\n");
                        if (Craft::$app->getCategories()->getGroupByUid($uid)) {
                            Craft::$app->getProjectConfig()->set(self::CONFLICTS . ".$uid", $type->uid);
                        }
                    }
                }
            });
        });
    }

    private static function target(EntrifyController $controller, string $uid, mixed $id): ?EntryType
    {
        $entries = Craft::$app->getEntries();
        if ($id) {
            $typeId = (new Query())->from(Table::ENTRIES)->where(['id' => $id])->select('typeId')->scalar();
            return $typeId ? $entries->getEntryTypeById((int)$typeId) : null;
        }

        // An empty group has no element ID. Require both a deletion in this
        // command and an unambiguous choice in the command's section.
        if (Craft::$app->getCategories()->getGroupByUid($uid) || !$controller->section) {
            return null;
        }
        $types = $entries->getSectionByHandle($controller->section)?->getEntryTypes() ?? [];
        if ($controller->entryType !== null) {
            $types = array_filter($types, static fn(EntryType $type): bool => $type->handle === $controller->entryType);
        }

        return count($types) === 1 ? reset($types) : null;
    }

    public static function writable(): bool
    {
        $config = Craft::$app->getProjectConfig();
        return !$config->readOnly && !$config->getIsApplyingExternalChanges()
            && Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    /** @return array<string, array<string, array<string, mixed>>> Group UID → config parent → values. */
    private static function sources(): array
    {
        $config = Craft::$app->getProjectConfig();
        $root = Defaults::CONFIG_KEY;
        $groups = [];
        foreach ((array)$config->get("$root.categoryGroups") as $uid => $values) {
            if (is_array($values) && $values !== []) {
                $groups[$uid][$root] = $values;
            }
        }
        foreach (Plugin::getInstance()->getDefaults()->allSiteOverrides() as $site => $kinds) {
            foreach ($kinds[Defaults::KIND_CATEGORY_GROUPS] ?? [] as $uid => $values) {
                $groups[$uid]["$root.siteOverrides.$site"] = $values;
            }
        }

        return $groups;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public static function issues(): array
    {
        $conflicts = (array)Craft::$app->getProjectConfig()->get(self::CONFLICTS);
        return array_filter(self::sources(), static fn(string $uid): bool =>
            isset($conflicts[$uid]) || !Craft::$app->getCategories()->getGroupByUid($uid), ARRAY_FILTER_USE_KEY);
    }

    public static function assign(string $uid, EntryType $type): bool
    {
        $values = self::sources()[$uid] ?? [];
        if (!$values || !self::writable()) {
            return false;
        }
        $config = Craft::$app->getProjectConfig();
        // Check all translations before writing any of them. A partial move
        // could mix one group's shared defaults with another site's exceptions.
        foreach ($values as $root => $data) {
            $existing = $config->get("$root.entryTypes.$type->uid");
            if ($existing && $existing !== $data) {
                return false;
            }
        }
        foreach ($values as $root => $data) {
            $config->set("$root.entryTypes.$type->uid", $data, 'Carry category SEO defaults to an entry type');
        }
        foreach ($values as $root => $_) {
            $config->remove("$root.categoryGroups.$uid");
            if ($config->get("$root.categoryGroups") === []) {
                $config->remove("$root.categoryGroups");
            }
        }
        if ($config->get(self::CONFLICTS . ".$uid")) {
            $config->remove(self::CONFLICTS . ".$uid");
        }

        return true;
    }
}
