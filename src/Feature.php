<?php

declare(strict_types=1);

namespace LiveHand\Seo;

/**
 * Every gated capability of the plugin.
 *
 * Code checks features, never editions: `Plugin::getInstance()->hasFeature(Feature::Redirects)`.
 * Today every feature belongs to the single edition. To add an edition,
 * list it in Plugin::editions() (lowest to highest) and change the map in
 * minimumEdition(). Nothing else has to change.
 *
 * Don't call Plugin::is() with an edition that isn't in editions(): Craft
 * throws InvalidArgumentException for unknown editions.
 */
enum Feature: string
{
    case MetaTags = 'meta-tags';
    case StructuredData = 'structured-data';
    case ExtendedSchema = 'extended-schema';
    case Sitemaps = 'sitemaps';
    case NewsSitemap = 'news-sitemap';
    case VideoSitemap = 'video-sitemap';
    case FoundVideos = 'found-videos';
    case IndexNow = 'indexnow';
    case CrawlerPolicy = 'crawler-policy';
    case XRobotsTagRules = 'x-robots-tag-rules';
    case GraphQl = 'graphql';
    case McpTools = 'mcp-tools';
    case SiteFiles = 'site-files';
    case LlmsTxt = 'llms-txt';
    case LlmsFullTxt = 'llms-full-txt';
    case MarkdownEndpoints = 'markdown-endpoints';
    case Redirects = 'redirects';
    case PatternRedirects = 'pattern-redirects';
    case NotFoundLog = 'not-found-log';
    case RedirectChecks = 'redirect-checks';
    case BulkEditor = 'bulk-editor';
    case TemplatePages = 'template-pages';
    case LocalChecks = 'local-checks';
    case Doctor = 'doctor';
    case BotAnalytics = 'bot-analytics';
    case VerifiedBotLog = 'verified-bot-log';
    case Importers = 'importers';
    case CopySiteDefaults = 'copy-site-defaults';
    case SetupWizard = 'setup-wizard';
    case GetFound = 'get-found';
    case WhiteLabel = 'white-label';
    case SettingsTransfer = 'settings-transfer';

    public function enabled(): bool
    {
        return Plugin::getInstance()->hasFeature($this);
    }

    /** The lowest edition that includes this feature. */
    public function minimumEdition(): string
    {
        return match ($this) {
            default => Plugin::EDITION_STANDARD,
        };
    }
}
