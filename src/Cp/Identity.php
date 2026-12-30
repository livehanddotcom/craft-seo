<?php

declare(strict_types=1);

namespace LiveHand\Seo\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Cms\Site\Data\SiteGroup;
use CraftCms\Cms\Site\SiteGroups;
use CraftCms\Cms\Support\Url;
use LiveHand\Seo\Engine\Checks\Severity;
use LiveHand\Seo\Engine\Schema\Identity as SchemaIdentity;
use LiveHand\Seo\Engine\Schema\IdentityType;
use LiveHand\Seo\Engine\Schema\OpeningHours;
use LiveHand\Seo\Engine\Schema\PostalAddress;
use LiveHand\Seo\Engine\Schema\SchemaIssue;
use LiveHand\Seo\Publishing\Documents;

final class Identity
{
    public const CONFIG_KEY = 'livehandSeo.identity';
    public const TEXT_FIELDS = ['displayName', 'alternateName', 'description', 'email', 'telephone'];

    public function getConfig(SiteGroup $group): array
    {
        $value = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class)->get(self::CONFIG_KEY . '.' . $group->uid);

        return is_array($value) ? $value : [];
    }

    public function save(SiteGroup $group, array $config): void
    {
        $projectConfig = app(\CraftCms\Cms\ProjectConfig\ProjectConfig::class);
        $path = self::CONFIG_KEY . '.' . $group->uid;
        if (($config['displayName'] ?? '') === '') {
            $projectConfig->remove($path, 'Remove the site identity');
        } else {
            $projectConfig->set($path, $config, 'Update the site identity');
        }
    }

    /**
     * What Google's rules say about a site's identity, the most serious first.
     *
     * @return list<SchemaIssue>
     */
    public function issues(Site $site): array
    {
        $issues = (new Documents())->identity($site)?->issues(rtrim((string)$site->getBaseUrl(), '/').'/') ?? [];

        // The address of the site itself comes from its settings, not from here.
        return array_values(array_filter($issues, static fn (SchemaIssue $issue): bool => $issue->path !== 'url'));
    }

    /**
     * What the identities lack that Google requires, each said once. Every
     * page carries its site's identity, so it's one thing to fix, in one
     * place, and not a problem of each page.
     *
     * @param int|list<int>|null $siteId one site, some of them, or null for the identities of all
     * @return list<array{text: string, url: string}>
     */
    public function gaps(int|array|null $siteId = null): array
    {
        if (!Documents::hasStructuredData()) {
            return [];
        }
        $gaps = [];
        foreach (app(SiteGroups::class)->getAllGroups() as $group) {
            $site = $group->getSites()->first(static fn (Site $site): bool => $site->hasUrls && ($siteId === null || in_array($site->id, (array)$siteId, true)));
            foreach ($site ? $this->issues($site) : [] as $issue) {
                if (!in_array($issue->severity, [Severity::Critical, Severity::Warning], true)) {
                    continue;
                }
                $name = (string)($this->getConfig($group)['displayName'] ?? '');
                $gaps[] = [
                    'text' => $issue->path === 'address'
                        ? Text::t('The address of “{name}” is missing. Google requires one for a local business.', ['name' => $name])
                        : Text::t('{type}: {message}', ['type' => $name, 'message' => $issue->message]),
                    'url' => Url::cpUrl("livehand/seo/identity/$group->id"),
                ];
            }
        }

        return $gaps;
    }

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
            $asset = Asset::find()->id((int)$logo)->site('*')->one();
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
            $errors['sameAs'] = Text::t('Use full addresses starting with https://. Not valid: {list}', ['list' => implode(', ', $invalid)]);
        }

        if (isset($config['email']) && filter_var($config['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = Text::t('Enter a valid email address.');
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
            $errors['addressCountry'] = Text::t('Use the two-letter country code, like US or DE.');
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
                $errors['businessType'] = Text::t('Choose one of the listed kinds.');
            }

            $hours = is_array($posted['openingHours'] ?? null) ? $posted['openingHours'] : [];
            $hourErrors = OpeningHours::errors($hours);
            foreach ($hourErrors as $key => $message) {
                $errors['openingHours.' . $key] = Text::t($message);
            }
            // With errors nothing is saved: keep what was typed, to show again.
            $clean = $hourErrors === [] ? OpeningHours::fromArray($hours)->toArray() : $hours;
            if ($clean !== []) {
                $config['openingHours'] = $clean;
            }

            $priceRange = is_string($posted['priceRange'] ?? null) ? trim($posted['priceRange']) : '';
            if (mb_strlen($priceRange) > SchemaIdentity::PRICE_RANGE_MAX) {
                $errors['priceRange'] = Text::t('Keep it under {max} characters.', ['max' => SchemaIdentity::PRICE_RANGE_MAX]);
            } elseif ($priceRange !== '') {
                $config['priceRange'] = $priceRange;
            }

            $geo = is_array($posted['geo'] ?? null) ? $posted['geo'] : [];
            $lat = is_scalar($geo['latitude'] ?? null) ? trim((string)$geo['latitude']) : '';
            $lng = is_scalar($geo['longitude'] ?? null) ? trim((string)$geo['longitude']) : '';
            if ($lat !== '' || $lng !== '') {
                $parsed = SchemaIdentity::geo(['latitude' => $lat, 'longitude' => $lng]);
                if ($parsed === null) {
                    $errors['geo'] = Text::t('Add both, as decimal degrees, like 52.5200 and 13.4050.');
                } else {
                    $config['geo'] = ['latitude' => $parsed[0], 'longitude' => $parsed[1]];
                }
            }
        }

        if (!isset($config['displayName']) && count($config) > 1) {
            $errors['displayName'] = Text::t('Add a name, or clear the other fields to output no identity.');
        }

        return [$config, $errors];
    }

    public function logoAsset(array $config, ?Site $site = null): ?Asset
    {
        $uid = $config['logo'] ?? null;
        if (!is_string($uid) || $uid === '') {
            return null;
        }
        return Asset::find()->uid($uid)->site('*')->preferSites([$site?->id])->one();
    }
}
