<?php

namespace livehand\seo\subjects;

use craft\elements\Asset;
use craft\models\Site;
use livehand\seo\engine\Document\Image;
use livehand\seo\helpers\Assets;

/**
 * Social images from assets, for any subject: found by ID or UID and
 * transformed to the Open Graph size, both remembered in Lookups.
 */
final class AssetImages
{
    /** Open Graph image size recommended by the major platforms. */
    private const WIDTH = 1200;
    private const HEIGHT = 630;

    /** An asset by ID or UID, preferring its version in $siteId. */
    public static function find(int|string $ref, int $siteId, Lookups $lookups): ?Asset
    {
        if ($ref === '') {
            return null;
        }

        return $lookups->remember("asset:{$ref}:{$siteId}", static fn(): ?Asset => Assets::find($ref, $siteId));
    }

    /** The asset as an og:image for a page in $site, with a full URL. */
    public static function image(Asset $asset, Site $site, Lookups $lookups): ?Image
    {
        return $lookups->remember("image:{$asset->id}:{$asset->siteId}:{$site->id}", static function() use ($asset, $site): ?Image {
            // Generate the transform now: this runs in a queue job, and the
            // stored head HTML must contain the final URL, not a generate URL.
            // Crop mode respects the asset's focal point.
            $url = $asset->getUrl([
                'width' => self::WIDTH,
                'height' => self::HEIGHT,
                'mode' => 'crop',
            ], true);

            $url = $url !== null ? Assets::absoluteUrl($url, $site) : null;
            if ($url === null) {
                return null;
            }

            return new Image(
                url: $url,
                width: self::WIDTH,
                height: self::HEIGHT,
                alt: $asset->alt ?: null,
            );
        });
    }
}
