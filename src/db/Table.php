<?php

namespace livehand\seo\db;

abstract class Table
{
    /** Precomputed head HTML + document JSON + trace, one row per element per site. */
    public const DOCUMENTS = '{{%livehandseo_documents}}';
    public const SITEMAP_ROWS = '{{%livehandseo_sitemap_rows}}';
    /** What each stored document was built from (see Dependencies), so changes there refresh it. */
    public const DEPENDENCIES = '{{%livehandseo_dependencies}}';
    public const REDIRECTS = '{{%livehandseo_redirects}}';
    public const NOT_FOUND = '{{%livehandseo_404s}}';
    /** 404s per site and day, for the 404 log's chart. */
    public const NOT_FOUND_DAILY = '{{%livehandseo_404s_daily}}';
    public const FINDINGS = '{{%livehandseo_findings}}';
    /** Doctor reports: the live site as fetched over HTTP. The last few runs are kept. */
    public const DOCTOR_RUNS = '{{%livehandseo_doctor_runs}}';
    /** IndexNow submissions, the last few kept for LiveHand → Sitemaps. */
    public const INDEXNOW_LOG = '{{%livehandseo_indexnow}}';
    /** Requests from known crawlers, counted per site, day, crawler, kind and status class. */
    public const BOT_HITS = '{{%livehandseo_bot_hits}}';
    /**
     * Crawler addresses checked by reverse DNS: a keyed hash of the address
     * and the verdict, kept a week. The address itself is kept only until
     * it's checked.
     */
    public const BOT_CHECKS = '{{%livehandseo_bot_checks}}';
    /** Crawler requests waiting for their address to be checked, folded into BOT_HITS once it is. */
    public const BOT_PENDING = '{{%livehandseo_bot_pending}}';
    /** Visits referred by AI assistants, counted per site, day, assistant and landing page. */
    public const AI_REFERRALS = '{{%livehandseo_ai_referrals}}';
    /** ads.txt, app-ads.txt, security.txt and humans.txt, per site. */
    public const SITE_FILES = '{{%livehandseo_site_files}}';
    /** Video sites' oEmbed answers (YouTube, Vimeo, Wistia, Loom), kept so pages are described without asking again. */
    public const VIDEOS = '{{%livehandseo_videos}}';
    /**
     * Pages that change later without a save: when to refresh them (a sale
     * or a post date), and whether an IndexNow ping waits for them to go live.
     */
    public const SCHEDULE = '{{%livehandseo_schedule}}';
    /** Pages without an entry: the ones people visited, listed or ignored, and their SEO values. */
    public const TEMPLATE_PAGES = '{{%livehandseo_template_pages}}';
    /** Small facts about the stored pages, by name (see services\SiteState). */
    public const STATE = '{{%livehandseo_state}}';
}
