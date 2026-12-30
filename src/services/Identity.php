<?php

namespace livehand\seo\services;

use Craft;
use craft\elements\Asset;
use craft\events\ConfigEvent;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\models\SiteGroup;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\engine\Document\Image;
use livehand\seo\engine\Schema\Identity as SchemaIdentity;
use livehand\seo\engine\Schema\IdentityType;
use livehand\seo\engine\Schema\OpeningHours;
use livehand\seo\engine\Schema\PostalAddress;
use livehand\seo\engine\Schema\SchemaIssue;
use livehand\seo\helpers\Assets;
use livehand\seo\Plugin;
use yii\base\Component;

/**
 * Who each site belongs to, for structured data: an organization, a local
 * business or a person. Stored per site group in Project Config, because
 * a group's sites are usually one brand in several languages:
 *
 *   livehandSeo.identity.{siteGroupUid}: { type, displayName, alternateName,
 *     description, logo (asset UID), sameAs (list), email, telephone,
 *     address: { streetAddress, addressLocality, addressRegion, postalCode, addressCountry } }
 *
 * The name is stored as displayName, never "name": Craft labels a UID with
 * the "name" of any config item stored under that UID, and these items are
 * keyed by the site group's UID. A "name" here would rename the site group
 * in the YAML comments, and removing it would erase the group's label.
 *
 * The logo is stored by UID, not ID: project config deploys to other
 * environments, where an ID can belong to a different asset. A UID either
 * finds the same asset or nothing (the identity screen then says so).
 */
class Identity extends Component
{
    public const CONFIG_KEY = 'livehandSeo.identity';

    public const TEXT_FIELDS = ['displayName', 'alternateName', 'description', 'email', 'telephone'];

    /** @var array<int, SchemaIdentity|null> per site, for this request */
    private array $resolved = [];

    public function registerProjectConfigHandlers(): void
    {
        Craft::$app->getProjectConfig()
            ->onAdd(self::CONFIG_KEY . '.{uid}', [$this, 'handleChanged'])
            ->onUpdate(self::CONFIG_KEY . '.{uid}', [$this, 'handleChanged'])
            ->onRemove(self::CONFIG_KEY . '.{uid}', [$this, 'handleChanged']);
    }

    /**
     * When the logo asset of an identity is saved (replaced, renamed, new
     * alt text) or deleted, the pages of that group need its new URL or
     * none at all.
     */
    public function handleAssetChanged(Asset $asset): void
    {
        $value = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY);
        foreach (is_array($value) ? $value : [] as $groupUid => $config) {
            if (is_array($config) && ($config['logo'] ?? null) === $asset->uid) {
                $this->resolved = [];
                $group = Craft::$app->getSites()->getGroupByUid((string)$groupUid);
                if ($group !== null) {
                    Plugin::getInstance()->getDefaults()->refreshGroup((int)$group->id);
                }
            }
        }
    }

    /** Drops identities resolved in this request (queue workers run many jobs). */
    public function forget(): void
    {
        $this->resolved = [];
    }

    /** @return array<string, mixed> */
    public function getConfig(SiteGroup $group): array
    {
        $value = Craft::$app->getProjectConfig()->get(self::CONFIG_KEY . '.' . $group->uid);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $config output of clean() */
    public function save(SiteGroup $group, array $config): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $path = self::CONFIG_KEY . '.' . $group->uid;
        if (($config['displayName'] ?? '') === '') {
            $projectConfig->remove($path, 'Remove the site identity');
        } else {
            $projectConfig->set($path, $config, 'Update the site identity');
        }
        $this->resolved = [];
    }

    /** The identity for a site's pages, or null when its group has none. */
    public function forSite(Site $site): ?SchemaIdentity
    {
        if (array_key_exists($site->id, $this->resolved)) {
            return $this->resolved[$site->id];
        }

        $group = $site->getGroup();
        $config = $this->getConfig($group);
        $logoAsset = $this->logoAsset($config, $site);
        $logo = $logoAsset !== null ? $this->logo($logoAsset, $site) : null;

        $config['name'] = $config['displayName'] ?? null;

        return $this->resolved[$site->id] = SchemaIdentity::fromArray($config, $logo);
    }

    /**
     * What Google's rules say about a site's identity, the most serious first.
     *
     * @return list<SchemaIssue>
     */
    public function issues(Site $site): array
    {
        $issues = $this->forSite($site)?->issues(rtrim((string)$site->getBaseUrl(), '/') . '/') ?? [];

        // The address of the site itself comes from its settings, not from here.
        return array_values(array_filter($issues, static fn(SchemaIssue $issue): bool => $issue->path !== 'url'));
    }

    /**
     * What the identities lack that Google requires, each said once. Every
     * page carries its site's identity, so it's one thing to fix, in one
     * place, and not a problem of each page.
     *
     * @param int|null $siteId null: the identities of all sites
     * @return list<array{text: string, url: string}>
     */
    public function gaps(?int $siteId = null): array
    {
        if (!Plugin::getInstance()->getDocuments()->structuredDataEnabled()) {
            return [];
        }
        $gaps = [];
        foreach (Craft::$app->getSites()->getAllGroups() as $group) {
            $site = array_values(array_filter($group->getSites(), static fn(Site $site): bool => $site->hasUrls && ($siteId === null || $site->id === $siteId)))[0] ?? null;
            foreach ($site !== null ? $this->issues($site) : [] as $issue) {
                if (!in_array($issue->severity, [Severity::Critical, Severity::Warning], true)) {
                    continue;
                }
                $name = (string)($this->getConfig($group)['displayName'] ?? '');
                $gaps[] = [
                    'text' => $issue->path === 'address'
                        ? Craft::t('livehand-seo', 'The address of “{name}” is missing. Google requires one for a local business.', ['name' => $name])
                        : Craft::t('livehand-seo', '{type}: {message}', ['type' => $name, 'message' => $issue->message]),
                    'url' => UrlHelper::cpUrl('livehand/seo/identity/' . $group->id),
                ];
            }
        }

        return $gaps;
    }

    /**
     * Keeps known keys with real values. Returns the clean config and
     * error messages keyed by field.
     *
     * @param array<array-key, mixed> $posted
     * @return array{array<string, mixed>, array<string, string>}
     */
    public static function clean(array $posted): array
    {
        $config = [];
        $errors = [];

        $type = is_string($posted['type'] ?? null) ? IdentityType::tryFrom($posted['type']) : null;
        $config['type'] = ($type ?? IdentityType::Organization)->value;

        foreach (self::TEXT_FIELDS as $field) {
            $value = is_string($posted[$field] ?? null) ? trim($posted[$field]) : '';
            if ($value !== '') {
                $config[$field] = $value;
            }
        }

        // The element select posts asset IDs; store the UID (see class docs).
        $logo = $posted['logo'] ?? null;
        $logo = is_array($logo) ? reset($logo) : $logo;
        if (is_numeric($logo)) {
            $asset = Assets::find((int)$logo);
            if ($asset instanceof Asset) {
                $config['logo'] = $asset->uid;
            }
        }

        $sameAs = [];
        $invalid = [];
        $lines = is_string($posted['sameAs'] ?? null) ? preg_split('/\R/', $posted['sameAs']) ?: [] : [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('~^https?://~i', $line) && filter_var($line, FILTER_VALIDATE_URL) !== false) {
                $sameAs[] = $line;
            } else {
                $invalid[] = $line;
            }
        }
        if ($sameAs !== []) {
            $config['sameAs'] = array_values(array_unique($sameAs));
        }
        if ($invalid !== []) {
            $errors['sameAs'] = Craft::t('livehand-seo', 'Use full addresses starting with https://. Not valid: {list}', ['list' => implode(', ', $invalid)]);
        }

        if (isset($config['email']) && filter_var($config['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = Craft::t('livehand-seo', 'Enter a valid email address.');
        }

        $address = [];
        $postedAddress = is_array($posted['address'] ?? null) ? $posted['address'] : [];
        foreach (PostalAddress::FIELDS as $field) {
            $value = is_string($postedAddress[$field] ?? null) ? trim($postedAddress[$field]) : '';
            if ($value !== '') {
                $address[$field] = $value;
            }
        }
        if (isset($address['addressCountry']) && !preg_match('/^[A-Za-z]{2}$/', $address['addressCountry'])) {
            $errors['addressCountry'] = Craft::t('livehand-seo', 'Use the two-letter country code, like US or DE.');
        } elseif (isset($address['addressCountry'])) {
            $address['addressCountry'] = strtoupper($address['addressCountry']);
        }
        if ($address !== []) {
            $config['address'] = $address;
        }

        // A local business's kind, hours, price range and map location.
        if ($config['type'] === IdentityType::LocalBusiness->value) {
            $businessType = is_string($posted['businessType'] ?? null) ? trim($posted['businessType']) : '';
            if ($businessType !== '' && isset(SchemaIdentity::BUSINESS_TYPES[$businessType])) {
                $config['businessType'] = $businessType;
            } elseif ($businessType !== '') {
                $errors['businessType'] = Craft::t('livehand-seo', 'Choose one of the listed kinds.');
            }

            $hours = is_array($posted['openingHours'] ?? null) ? $posted['openingHours'] : [];
            $hourErrors = OpeningHours::errors($hours);
            foreach ($hourErrors as $key => $message) {
                $errors['openingHours.' . $key] = Craft::t('livehand-seo', $message);
            }
            // With errors nothing is saved: keep what was typed, to show again.
            $clean = $hourErrors === [] ? OpeningHours::fromArray($hours)->toArray() : $hours;
            if ($clean !== []) {
                $config['openingHours'] = $clean;
            }

            $priceRange = is_string($posted['priceRange'] ?? null) ? trim($posted['priceRange']) : '';
            if (mb_strlen($priceRange) > SchemaIdentity::PRICE_RANGE_MAX) {
                $errors['priceRange'] = Craft::t('livehand-seo', 'Keep it under {max} characters.', ['max' => SchemaIdentity::PRICE_RANGE_MAX]);
            } elseif ($priceRange !== '') {
                $config['priceRange'] = $priceRange;
            }

            $geo = is_array($posted['geo'] ?? null) ? $posted['geo'] : [];
            $lat = is_scalar($geo['latitude'] ?? null) ? trim((string)$geo['latitude']) : '';
            $lng = is_scalar($geo['longitude'] ?? null) ? trim((string)$geo['longitude']) : '';
            if ($lat !== '' || $lng !== '') {
                $parsed = SchemaIdentity::geo(['latitude' => $lat, 'longitude' => $lng]);
                if ($parsed === null) {
                    $errors['geo'] = Craft::t('livehand-seo', 'Add both, as decimal degrees, like 52.5200 and 13.4050.');
                } else {
                    $config['geo'] = ['latitude' => $parsed[0], 'longitude' => $parsed[1]];
                }
            }
        }

        if (!isset($config['displayName']) && count($config) > 1) {
            $errors['displayName'] = Craft::t('livehand-seo', 'Add a name, or clear the other fields to output no identity.');
        }

        return [$config, $errors];
    }

    /**
     * Runs on add, update and remove, including on `project-config/apply`.
     * Every page in the group's sites carries the identity.
     */
    public function handleChanged(ConfigEvent $event): void
    {
        $this->resolved = [];
        $uid = (string)($event->tokenMatches[0] ?? '');
        foreach (Craft::$app->getSites()->getAllGroups() as $group) {
            if ($group->uid === $uid) {
                Plugin::getInstance()->getDefaults()->refreshGroup((int)$group->id);
            }
        }
    }

    /**
     * The configured logo asset, or null when none is set or it doesn't
     * exist in this environment.
     *
     * @param array<string, mixed> $config
     */
    public function logoAsset(array $config, ?Site $site = null): ?Asset
    {
        $uid = $config['logo'] ?? null;
        if (!is_string($uid) || $uid === '') {
            return null;
        }
        return Assets::find($uid, $site?->id);
    }

    /** The logo at its own size: Google wants at least 112 × 112 pixels, and no crop. */
    private function logo(Asset $asset, Site $site): ?Image
    {
        $url = $asset->getUrl();
        $url = $url !== null ? Assets::absoluteUrl($url, $site) : null;
        if ($url === null) {
            return null;
        }

        $width = $asset->getWidth();
        $height = $asset->getHeight();

        return new Image(
            url: $url,
            width: is_numeric($width) ? (int)$width : null,
            height: is_numeric($height) ? (int)$height : null,
            alt: $asset->alt ?: null,
        );
    }
}
