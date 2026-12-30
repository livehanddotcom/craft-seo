<?php

namespace livehand\seo\controllers;

use Craft;
use craft\web\Controller;
use livehand\seo\engine\Crawl\BotAccess;
use livehand\seo\engine\Crawl\BotPurpose;
use livehand\seo\engine\Crawl\BotRegistry;
use livehand\seo\engine\Crawl\CrawlPolicy;
use livehand\seo\engine\Crawl\RobotsHeaderRule;
use livehand\seo\engine\Crawl\RobotsHeaderRules;
use livehand\seo\engine\Crawl\RobotsTxtLinter;
use livehand\seo\Feature;
use livehand\seo\helpers\SearchAccess;
use livehand\seo\Plugin;
use livehand\seo\services\Crawl;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The "Crawlers & AI" screen: which AI purposes may crawl the site, the
 * robots.txt that produces, and what each known bot actually gets.
 *
 * The policy lives in Project Config, so like the defaults it can only be
 * changed where admin changes are allowed.
 */
class CrawlController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_SETTINGS);

        return true;
    }

    /**
     * @param array<string, mixed>|null $policy posted choices after a failed save
     */
    public function actionIndex(?array $policy = null, ?string $extraRules = null, ?string $error = null): Response
    {
        $plugin = Plugin::getInstance();
        $crawl = $plugin->getCrawl();
        $policy = $policy !== null ? CrawlPolicy::fromArray($policy) : $crawl->policy();
        $extraRules ??= $crawl->extraRules();

        // What crawlers get in production: the web root file if there is
        // one (the web server serves it first), else ours.
        $physical = $crawl->physicalFile();
        $hosts = [];
        foreach ($crawl->hostSites() as $origin => $site) {
            $hosts[] = ['origin' => $origin, 'site' => $site, 'robotsTxt' => $crawl->robotsTxt($site, production: true)];
        }
        $served = $physical ?? ($hosts[0]['robotsTxt'] ?? '');

        $access = [];
        foreach (BotAccess::check($served, $policy) as $item) {
            $access[$item->bot->purpose->value][] = $item;
        }

        return $this->renderTemplate('livehand-seo/crawl/_index', [
            'policy' => $policy,
            'extraRules' => $extraRules,
            'error' => $error,
            'presets' => CrawlPolicy::presetNames(),
            'purposes' => [
                BotPurpose::AiSearch->value => BotRegistry::forPurpose(BotPurpose::AiSearch),
                BotPurpose::AiUserFetch->value => BotRegistry::forPurpose(BotPurpose::AiUserFetch),
                BotPurpose::AiTraining->value => BotRegistry::forPurpose(BotPurpose::AiTraining),
            ],
            'hosts' => $hosts,
            'access' => $access,
            'extraIssues' => RobotsTxtLinter::lint($extraRules, forEveryone: true),
            'physical' => $physical,
            'physicalIssues' => $physical !== null ? RobotsTxtLinter::lint($physical) : [],
            'hasTemplate' => $crawl->hasRobotsTemplate(),
            'enabled' => $plugin->getSettings()->robotsTxtEnabled,
            'searchAccess' => SearchAccess::note(),
            'blocksEverything' => $crawl->blocksEverything(),
            'registryVersion' => BotRegistry::VERSION,
            'robotsHeadersAvailable' => $plugin->hasFeature(Feature::XRobotsTagRules),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    /**
     * Per-path X-Robots-Tag rules: what Craft adds to its responses (and
     * to matching pages' robots directives), and the web server lines for
     * files Craft doesn't serve.
     *
     * @param array<array-key, mixed>|null $rows posted rows after a failed save
     * @param array<int, array<string, string>>|null $errors
     */
    public function actionHeaders(?array $rows = null, ?array $errors = null): Response
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->hasFeature(Feature::XRobotsTagRules)) {
            throw new NotFoundHttpException();
        }
        $rules = $plugin->getCrawl()->robotsHeaderRules();

        return $this->renderTemplate('livehand-seo/crawl/_headers', [
            'rows' => $rows ?? $rules->toArray(),
            'errors' => $errors ?? [],
            'nginx' => $rules->nginx(),
            'apache' => $rules->apache(),
            'directives' => RobotsHeaderRule::DIRECTIVES,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSaveHeaders(): ?Response
    {
        $this->requirePostRequest();
        if (!Plugin::getInstance()->hasFeature(Feature::XRobotsTagRules)) {
            throw new NotFoundHttpException();
        }
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('Robots header rules can only be changed where admin changes are allowed.');
        }
        $posted = $this->request->getBodyParam('rules');
        $posted = is_array($posted) ? array_values($posted) : [];
        $errors = RobotsHeaderRules::errors($posted);
        if ($errors !== []) {
            $translated = array_map(static fn(array $row): array => array_map(static fn(string $m): string => Craft::t('livehand-seo', $m), $row), $errors);

            return $this->asFailure(Craft::t('livehand-seo', 'Couldn’t save the rules.'), ['errors' => $translated], [
                'rows' => RobotsHeaderRules::rows($posted),
                'errors' => $translated,
            ]);
        }
        Plugin::getInstance()->getCrawl()->saveRobotsHeaders($posted);

        return $this->asSuccess(Craft::t('livehand-seo', 'Robots header rules saved. Matching pages are being updated in the background.'));
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            throw new ForbiddenHttpException('The crawler policy can only be changed where admin changes are allowed.');
        }

        $flag = fn(string $name): bool => (bool)$this->request->getBodyParam($name);
        $policy = new CrawlPolicy(
            aiSearch: $flag('aiSearch'),
            aiUserFetch: $flag('aiUserFetch'),
            aiTraining: $flag('aiTraining'),
            contentSignal: $flag('contentSignal'),
        );
        $extraRules = $this->request->getBodyParam('extraRules');
        $extraRules = is_string($extraRules) ? $extraRules : '';

        if (mb_strlen($extraRules) > Crawl::EXTRA_RULES_MAX) {
            $error = Craft::t('livehand-seo', 'Additional rules can be at most {max} characters.', ['max' => Crawl::EXTRA_RULES_MAX]);

            return $this->asFailure($error, [], ['policy' => $policy->toArray(), 'extraRules' => $extraRules, 'error' => $error]);
        }

        Plugin::getInstance()->getCrawl()->save($policy, $extraRules);

        return $this->asSuccess(Craft::t('livehand-seo', 'Crawler policy saved.'));
    }
}
