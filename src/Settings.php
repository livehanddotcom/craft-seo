<?php

declare(strict_types=1);

namespace LiveHand\Seo;

use CraftCms\Cms\Plugin\PluginSettings;

final class Settings extends PluginSettings
{
    public bool $autoInjectHead = true;
    public string $titleSeparator = '–';
    public bool $sitemapsEnabled = true;
    public bool $structuredDataEnabled = true;
    public bool $foundVideos = true;
    /** On in new installs, see Cp\NewInstall. */
    public bool $largeImagePreviews = false;
    public bool $robotsTxtEnabled = true;
    public bool $llmsTxtEnabled = true;
    public bool $llmsFullTxt = false;
    public bool $markdownPages = false;
    public bool $markdownAcceptHeader = false;
    public bool $redirectsEnabled = true;
    public bool $autoRedirects = true;
    public bool $notFoundLog = true;
    public bool $notFoundIgnoreProbes = true;
    public int $notFoundRetentionDays = 90;
    public int $notFoundMaxRows = 10000;
    public bool $aiTraffic = true;
    public bool $verifyBots = true;
    public bool $noindexNonProduction = true;
    public array $productionEnvironments = ['production', 'prod', 'live'];
    public bool $doctorDaily = true;
    public string $indexNowKey = '';
    public string $cpName = '';
    public array $xDefaultSites = [];
}
