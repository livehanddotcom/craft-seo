<?php

namespace livehand\seo\helpers;

use Craft;
use livehand\seo\engine\Checks\CanonicalTarget;
use livehand\seo\engine\Checks\Catalog;
use livehand\seo\engine\Checks\Evidence;
use livehand\seo\engine\Checks\Severity;
use livehand\seo\Plugin;
use livehand\seo\services\RedirectChecks;

/**
 * How SEO findings read in the control panel: a short label, the specifics
 * for one page (from the finding's data), why it matters, and what to do.
 * The engine only gives IDs and facts, so all wording is translatable here.
 */
final class FindingText
{
    public static function label(string $id): string
    {
        return match ($id) {
            'title.missing' => Craft::t('livehand-seo', 'No title'),
            'title.duplicate' => Craft::t('livehand-seo', 'Same title as other pages'),
            'title.too-long' => Craft::t('livehand-seo', 'Title likely cut off'),
            'description.missing' => Craft::t('livehand-seo', 'No description'),
            'description.duplicate' => Craft::t('livehand-seo', 'Same description as other pages'),
            'description.too-long' => Craft::t('livehand-seo', 'Description likely cut off'),
            'robots.nosnippet' => Craft::t('livehand-seo', 'Kept out of snippets and AI answers'),
            'robots.noindex' => Craft::t('livehand-seo', 'Hidden from search engines'),
            'canonical.elsewhere' => Craft::t('livehand-seo', 'Points search engines to another URL'),
            'canonical.broken' => Craft::t('livehand-seo', 'Canonical URL leads nowhere'),
            'canonical.redirects' => Craft::t('livehand-seo', 'Canonical URL redirects'),
            'schema.required' => Craft::t('livehand-seo', 'Structured data is missing required properties'),
            'schema.invalid' => Craft::t('livehand-seo', 'Structured data has invalid values'),
            'video.no-thumbnail' => Craft::t('livehand-seo', 'Video without a thumbnail'),
            'image.no-alt' => Craft::t('livehand-seo', 'Images without alt text'),
            'social-image.missing' => Craft::t('livehand-seo', 'No social image'),
            'social-image.small' => Craft::t('livehand-seo', 'Social image too small'),
            'social-image.shape' => Craft::t('livehand-seo', 'Social image will be cropped'),
            'search.blocked' => Craft::t('livehand-seo', 'Search engines are kept away'),
            'search.hidden' => Craft::t('livehand-seo', 'Kept from search engines'),
            'live.error' => Craft::t('livehand-seo', 'Page doesn’t load'),
            'live.tags-missing' => Craft::t('livehand-seo', 'SEO tags aren’t in the page'),
            'live.noindex-added' => Craft::t('livehand-seo', 'Something else hides the page from search engines'),
            'live.duplicate-title' => Craft::t('livehand-seo', 'More than one title'),
            'live.tags-differ' => Craft::t('livehand-seo', 'Page serves different tags'),
            'live.duplicate-tags' => Craft::t('livehand-seo', 'Tags repeated with different values'),
            'live.redirects' => Craft::t('livehand-seo', 'Page’s address redirects'),
            'live.slow' => Craft::t('livehand-seo', 'Slow to answer'),
            'live.no-heading' => Craft::t('livehand-seo', 'No main heading (h1)'),
            'live.img-no-alt' => Craft::t('livehand-seo', 'Images in the page without alt text'),
            'live.broken-link' => Craft::t('livehand-seo', 'Broken links'),
            'live.redirect-broken' => Craft::t('livehand-seo', 'Redirect ends in an error'),
            'robots-txt.error' => Craft::t('livehand-seo', 'robots.txt doesn’t load'),
            'robots-txt.missing' => Craft::t('livehand-seo', 'robots.txt not found'),
            'robots-txt.differs' => Craft::t('livehand-seo', 'robots.txt isn’t the plugin’s'),
            'sitemap.error' => Craft::t('livehand-seo', 'Sitemap doesn’t load'),
            'sitemap.differs' => Craft::t('livehand-seo', 'Sitemap is an old copy or not the plugin’s'),
            'llms-txt.error' => Craft::t('livehand-seo', 'llms.txt doesn’t load'),
            'llms-txt.missing' => Craft::t('livehand-seo', 'llms.txt not found'),
            'llms-txt.differs' => Craft::t('livehand-seo', 'llms.txt isn’t the plugin’s'),
            'site-file.error' => Craft::t('livehand-seo', 'Site file doesn’t load'),
            'site-file.missing' => Craft::t('livehand-seo', 'Site file not found'),
            'site-file.differs' => Craft::t('livehand-seo', 'Site file isn’t the one entered'),
            'security-txt.expired' => Craft::t('livehand-seo', 'security.txt has expired'),
            'security-txt.expiring' => Craft::t('livehand-seo', 'security.txt expires soon'),
            'ads-txt.invalid' => Craft::t('livehand-seo', 'ads.txt lines buyers can’t read'),
            'https.missing' => Craft::t('livehand-seo', 'Site isn’t on HTTPS'),
            'https.no-redirect' => Craft::t('livehand-seo', 'http:// address doesn’t redirect to https://'),
            default => $id,
        };
    }

    /**
     * The specifics for one page.
     *
     * @param array<string, mixed> $data
     */
    public static function detail(string $id, array $data): ?string
    {
        $setOnPage = (bool)($data['setOnPage'] ?? false);
        // A page without an entry (see TemplatePages).
        $noEntry = (bool)($data['noEntry'] ?? false);

        return match ($id) {
            'title.too-long' => self::tooLong($data) . ' ' . match (true) {
                $setOnPage => Craft::t('livehand-seo', 'Shorten the SEO title on this page.'),
                $noEntry => Craft::t('livehand-seo', 'It comes from the page’s name: give it a shorter one, or an SEO title.'),
                default => Craft::t('livehand-seo', 'It comes from the defaults: shorten the entry’s title, or set an SEO title on this page.'),
            },
            'description.too-long' => self::tooLong($data) . ' '
                . ($setOnPage ? Craft::t('livehand-seo', 'Shorten the SEO description on this page.') : Craft::t('livehand-seo', 'It comes from the defaults: set a shorter SEO description on this page.')),
            // Only for a page whose defaults take it from a field.
            'description.missing' => ($data['field'] ?? '') !== '' ? Craft::t('livehand-seo', 'The defaults take it from “{field}”, which is empty here.', ['field' => (string)$data['field']]) : null,
            'social-image.missing' => ($data['field'] ?? '') !== '' ? Craft::t('livehand-seo', 'The defaults take it from “{field}”, which has none here.', ['field' => (string)$data['field']]) : null,
            'title.duplicate', 'description.duplicate' => trim(
                (isset($data['value']) && $data['value'] !== '' ? '“' . $data['value'] . '”. ' : '')
                . Craft::t('livehand-seo', '{count, plural, =1{1 other page has it.} other{# other pages have it.}}', self::numbers($data, ['count']))
            ),
            'robots.noindex', 'robots.nosnippet' => match (true) {
                $setOnPage && $noEntry => Craft::t('livehand-seo', 'Set on this page.'),
                $setOnPage => Craft::t('livehand-seo', 'Set in this page’s SEO field.'),
                default => Craft::t('livehand-seo', 'Set by the defaults.'),
            },
            'canonical.elsewhere' => Craft::t('livehand-seo', 'Canonical URL: {url}', ['url' => (string)($data['canonical'] ?? '')]),
            'canonical.broken' => match ($data['reason'] ?? null) {
                CanonicalTarget::GONE => Craft::t('livehand-seo', '{url} is gone (410).', ['url' => (string)($data['canonical'] ?? '')]),
                CanonicalTarget::REDIRECT_BROKEN => Craft::t('livehand-seo', '{url} redirects, but the redirects go round in circles or lead nowhere.', ['url' => (string)($data['canonical'] ?? '')]),
                default => Craft::t('livehand-seo', 'Nothing answers at {url}.', ['url' => (string)($data['canonical'] ?? '')]),
            } . ' ' . Craft::t('livehand-seo', 'Point it at a live page, or clear it so the page is canonical to itself.'),
            'canonical.redirects' => Craft::t('livehand-seo', '{url} redirects to {destination}. Use that address instead.', ['url' => (string)($data['canonical'] ?? ''), 'destination' => (string)($data['destination'] ?? '')]),
            'schema.required', 'schema.invalid' => Craft::t('livehand-seo', '{type}: {message}', ['type' => (string)($data['type'] ?? ''), 'message' => (string)($data['example'] ?? '')])
                . ((int)($data['count'] ?? 1) > 1 ? ' ' . Craft::t('livehand-seo', '({count, plural, =1{1 more} other{# more}} in the structured data preview.)', ['count' => (int)$data['count'] - 1]) : ''),
            'video.no-thumbnail' => Craft::t('livehand-seo', '{count, plural, =1{A video file} other{# video files}} in the content can’t be described: give the page a social image, which stands in as the thumbnail.', self::numbers($data, ['count'])),
            'image.no-alt' => Craft::t('livehand-seo', '{count, plural, =1{1 image} other{# images}} in the page’s fields {count, plural, =1{has} other{have}} no alt text, such as {examples}.', self::numbers($data, ['count']) + ['examples' => (string)($data['examples'] ?? '')])
                . (($data['noAltField'] ?? '') !== '' ? ' ' . Craft::t('livehand-seo', 'These volumes have no Alternative Text field to fill in: {volumes}.', ['volumes' => (string)$data['noAltField']]) : ''),
            'social-image.small' => Craft::t('livehand-seo', '{width}×{height} px. Large share cards need at least {minWidth}×{minHeight}.', self::numbers($data, ['width', 'height', 'minWidth', 'minHeight'])),
            'social-image.shape' => Craft::t('livehand-seo', '{width}×{height} px. Large share cards are 1.91:1, like 1200×630.', self::numbers($data, ['width', 'height'])),
            'search.blocked', 'search.hidden' => SearchAccess::text($data),
            'live.error', 'robots-txt.error', 'sitemap.error', 'llms-txt.error', 'site-file.error' => self::fetchError($data),
            // No parameters, so the braces are shown as they are.
            'live.tags-missing' => Craft::t('livehand-seo', 'None of the plugin’s tags are in the HTML this page serves.') . ' '
                . Craft::t('livehand-seo', 'Check that the template outputs {{ seo.head }} or has a </head> tag (for automatic insertion), and that no cache serves an old copy.'),
            'live.noindex-added' => ($data['source'] ?? null) === 'header'
                ? Craft::t('livehand-seo', 'The server sends an X-Robots-Tag header with noindex. Look for it in the web server, the CDN, another plugin, or Craft’s own setting {setting}.', ['setting' => 'disallowRobots'])
                : Craft::t('livehand-seo', 'The page has a robots meta tag with noindex that the plugin didn’t output. Look for it in the template or another plugin.'),
            'live.duplicate-title' => Craft::t('livehand-seo', '{count} title elements. The template likely outputs its own as well as the plugin’s: remove the template’s.', self::numbers($data, ['count'])),
            'live.tags-differ' => Craft::t('livehand-seo', 'Differs from what the plugin outputs: {tags}.', ['tags' => (string)($data['tags'] ?? '')]) . ' '
                . Craft::t('livehand-seo', 'A static cache or CDN may serve an old copy, or the template outputs its own tags.'),
            'live.duplicate-tags' => Craft::t('livehand-seo', 'More than one value for: {tags}. The template or another plugin outputs its own: remove those.', ['tags' => (string)($data['tags'] ?? '')]),
            'live.redirects' => Craft::t('livehand-seo', 'Redirects to {destination}.', ['destination' => (string)($data['destination'] ?? '')]) . ' '
                . Craft::t('livehand-seo', 'Check the site’s base URL (http or https, www or not) under Settings → Sites.'),
            'live.slow' => Craft::t('livehand-seo', 'Took {seconds} s to start answering, measured from the server itself: visitors wait longer.', ['seconds' => Craft::$app->getFormatter()->asDecimal((float)($data['seconds'] ?? 0), 2)]),
            'live.no-heading' => Craft::t('livehand-seo', 'The page as served has no h1 with text in it.'),
            'live.img-no-alt' => Craft::t('livehand-seo', '{count, plural, =1{1 image has} other{# images have}} no alt attribute, such as {examples}. Usually they come from the template.', self::numbers($data, ['count']) + ['examples' => (string)($data['examples'] ?? '')]),
            'live.broken-link' => Craft::t('livehand-seo', '{count, plural, =1{1 link} other{# links}} to this site {count, plural, =1{ends} other{end}} in an error, such as {link} ({result}). Broken: {examples}.', self::numbers($data, ['count']) + ['link' => (string)($data['link'] ?? ''), 'result' => RedirectChecks::endedWith($data), 'examples' => (string)($data['examples'] ?? '')]),
            'live.redirect-broken' => Craft::t('livehand-seo', 'The redirect from {source} ends at {destination} with {result}.', ['source' => (string)($data['source'] ?? ''), 'destination' => (string)($data['destination'] ?? ''), 'result' => RedirectChecks::endedWith($data)]),
            'robots-txt.missing' => Craft::t('livehand-seo', 'HTTP {status}. The web server or another rule may answer it instead of the plugin.', self::numbers($data, ['status']))
                . ((int)($data['status'] ?? 0) === 404 ? ' ' . Craft::t('livehand-seo', 'On nginx, look for a “location = /robots.txt” block in its configuration. Configurations made for Laravel often have one, such as Laravel Forge’s, and it keeps the 404. Add this line to it: try_files $uri /index.php?$query_string;') : ''),
            'robots-txt.differs' => match (true) {
                ($data['reason'] ?? null) === 'off-site' => Craft::t('livehand-seo', 'Redirects to {destination}, so the plugin’s robots.txt isn’t used.', ['destination' => (string)($data['destination'] ?? '')]),
                (bool)($data['file'] ?? false) => Craft::t('livehand-seo', 'There’s a robots.txt file in the web root, which the web server serves instead of the plugin’s. Delete it.'),
                default => Craft::t('livehand-seo', 'It isn’t the one built from Crawlers & AI. A web server rule, CDN or another plugin may answer it, or a cache may serve an old copy.'),
            },
            'llms-txt.missing' => Craft::t('livehand-seo', 'HTTP {status}. The web server or another rule may answer it instead of the plugin.', self::numbers($data, ['status'])),
            'llms-txt.differs' => match (true) {
                ($data['reason'] ?? null) === 'off-site' => Craft::t('livehand-seo', 'Redirects to {destination}, so the plugin’s llms.txt isn’t used.', ['destination' => (string)($data['destination'] ?? '')]),
                (bool)($data['file'] ?? false) => Craft::t('livehand-seo', 'There’s an llms.txt file in the web root, which the web server serves instead of the plugin’s. Delete it.'),
                default => Craft::t('livehand-seo', 'It isn’t the one set up under {nav} → llms.txt. A web server rule, CDN or another plugin may answer it, or a cache may serve an old copy.', ['nav' => Plugin::getInstance()->productName()]),
            },
            'site-file.missing' => Craft::t('livehand-seo', 'HTTP {status} for {file}. The web server or another rule may answer it instead of the plugin.', self::numbers($data, ['status']) + ['file' => (string)($data['file'] ?? '')]),
            'site-file.differs' => match (true) {
                ($data['reason'] ?? null) === 'off-site' => Craft::t('livehand-seo', 'Redirects to {destination}, so the {file} entered under Site files isn’t used.', ['destination' => (string)($data['destination'] ?? ''), 'file' => (string)($data['file'] ?? '')]),
                (bool)($data['physical'] ?? false) => Craft::t('livehand-seo', 'There’s a {file} file in the web root, which the web server serves instead of the one entered under Site files. Delete it, or clear the plugin’s.', ['file' => (string)($data['file'] ?? '')]),
                default => Craft::t('livehand-seo', 'It isn’t the {file} entered under Site files. A web server rule, CDN or another plugin may answer it, or a cache may serve an old copy.', ['file' => (string)($data['file'] ?? '')]),
            },
            'security-txt.expired' => isset($data['expires'])
                ? Craft::t('livehand-seo', 'Its Expires date, {date}, has passed. Set a new one under Site files.', ['date' => self::date($data['expires'])])
                : Craft::t('livehand-seo', 'The security.txt served has no readable Expires date, which it must have.'),
            'security-txt.expiring' => Craft::t('livehand-seo', 'It expires on {date}, in {days, plural, =1{1 day} other{# days}}. Set a new date under Site files.', ['date' => self::date($data['expires'] ?? null)] + self::numbers($data, ['days'])),
            'ads-txt.invalid' => Craft::t('livehand-seo', '{count, plural, =1{1 line} other{# lines}} in {file} can’t be read. Line {line}: {message}', self::numbers($data, ['count', 'line']) + ['file' => (string)($data['file'] ?? ''), 'message' => (string)($data['message'] ?? '')]),
            'sitemap.differs' => Craft::t('livehand-seo', 'It isn’t the sitemap the plugin builds. A cache or CDN may hold an old copy, or another plugin or rule answers it.'),
            'https.missing' => Craft::t('livehand-seo', 'The site’s base URL is {url}.', ['url' => (string)($data['url'] ?? '')]),
            'https.no-redirect' => Craft::t('livehand-seo', '{url} serves the page instead of redirecting to https://.', ['url' => (string)($data['url'] ?? '')]),
            default => null,
        };
    }

    /** Why it matters, in a sentence or two. */
    public static function why(string $id): string
    {
        return match ($id) {
            'title.missing' => Craft::t('livehand-seo', 'Search engines show the title as the link to your page. Without one, they make one up from the page.'),
            'title.duplicate' => Craft::t('livehand-seo', 'Google recommends a distinct title for each page, so people can tell the results apart and search engines can tell the pages apart.'),
            'title.too-long' => Craft::t('livehand-seo', 'Google cuts titles to fit the width of the results, so the end won’t show. The width is an estimate.'),
            'description.missing' => Craft::t('livehand-seo', 'Search engines will pick text from the page for the snippet, which may not be the part you’d choose.'),
            'description.duplicate' => Craft::t('livehand-seo', 'Google recommends a description written for each page. Identical ones are less likely to be used.'),
            'description.too-long' => Craft::t('livehand-seo', 'Google shows about two lines of a description, so the end won’t show. The width is an estimate.'),
            'robots.nosnippet' => Craft::t('livehand-seo', 'nosnippet (or max-snippet: 0) stops Google from showing text from this page in results, AI Overviews and AI Mode, so the page is unlikely to be used in AI answers.'),
            'robots.noindex' => Craft::t('livehand-seo', 'Search engines won’t list this page. Fine for pages like thank-you or search results; a mistake for a page people should find.'),
            'canonical.elsewhere' => Craft::t('livehand-seo', 'Search engines are asked to show that URL instead of this one. Right for duplicates of another page; a mistake for a page that should appear itself.'),
            'canonical.broken' => Craft::t('livehand-seo', 'Search engines are asked to show an address that doesn’t exist instead of this page. Google asks for a canonical URL that exists and has good content; otherwise the canonical may be ignored, or neither page shown.'),
            'canonical.redirects' => Craft::t('livehand-seo', 'A canonical URL should be the address search engines are to show. One that redirects sends mixed signals: name the address it ends at.'),
            'schema.required' => Craft::t('livehand-seo', 'Without these, Google won’t show this kind of rich result for the page.'),
            'schema.invalid' => Craft::t('livehand-seo', 'Values in the wrong format may be ignored, and can keep the page from getting a rich result.'),
            'video.no-thumbnail' => Craft::t('livehand-seo', 'Google only shows a video in results, and in its video sitemap entries, when it has a thumbnail.'),
            'social-image.missing' => Craft::t('livehand-seo', 'Links to this page shared on social networks and in chat apps will show without a picture.'),
            'social-image.small' => Craft::t('livehand-seo', 'Small images are shown as a thumbnail beside the link instead of a large card.'),
            'social-image.shape' => Craft::t('livehand-seo', 'Images far from the 1.91:1 shape are cropped in large share cards, which can cut off what matters.'),
            'search.blocked' => Craft::t('livehand-seo', 'Search engines leave out what they may not read or show, and AI answers built on them do too. Until this changes, no page of the site can be found there.'),
            'search.hidden' => Craft::t('livehand-seo', 'Right for a test copy, or a site that isn’t ready yet. On the public site it keeps pages out of search results.'),
            'live.error' => Craft::t('livehand-seo', 'Search engines can’t read a page that doesn’t load. Google crawls a site more slowly while it returns server errors, and drops pages that keep returning them.'),
            'live.tags-missing' => Craft::t('livehand-seo', 'Search engines, AI assistants and social networks read the tags in the HTML a page serves. Tags the plugin works out but the page doesn’t output have no effect.'),
            'live.noindex-added' => Craft::t('livehand-seo', 'When robots rules conflict, Google follows the more restrictive one, so the page is left out of search results.'),
            'live.duplicate-title' => Craft::t('livehand-seo', 'HTML allows one title per page. With more, each search engine decides which to use.'),
            'live.tags-differ' => Craft::t('livehand-seo', 'What search engines get isn’t what the SEO field shows.'),
            'live.duplicate-tags' => Craft::t('livehand-seo', 'With two values, crawlers and social networks pick one, and not always the one you set.'),
            'live.redirects' => Craft::t('livehand-seo', 'The canonical tag and the sitemap name this address, but the server sends visitors on, so search engines get mixed signals about which address to show.'),
            'live.slow' => Craft::t('livehand-seo', 'web.dev recommends a time to first byte of 0.8 seconds or less. Everything else on the page waits for it.'),
            'live.no-heading' => Craft::t('livehand-seo', 'Google recommends headings that describe the page’s content. A main heading is also how screen reader users find where the content starts. Google doesn’t require one, so this is a suggestion.'),
            'live.img-no-alt', 'image.no-alt' => Craft::t('livehand-seo', 'Google uses alt text to understand images, for image search and for the page. Screen readers read it out, and it shows when an image can’t load.'),
            'live.broken-link' => Craft::t('livehand-seo', 'Visitors who follow the link hit an error, and search engines waste their visits on it.'),
            'live.redirect-broken' => Craft::t('livehand-seo', 'Visitors and search engines who use the old address land on an error, which is worse than no redirect: the old page’s links and bookmarks lead nowhere.'),
            'robots-txt.error' => Craft::t('livehand-seo', 'When robots.txt returns a server error, Google stops crawling the whole site for 12 hours, then uses its last copy for up to 30 days.'),
            'robots-txt.missing' => Craft::t('livehand-seo', 'Google treats a missing robots.txt as allowing everything, so your crawler and AI settings aren’t applied.'),
            'robots-txt.differs' => Craft::t('livehand-seo', 'Crawlers follow the robots.txt the site serves, so the crawler and AI settings you chose aren’t applied.'),
            'sitemap.error' => Craft::t('livehand-seo', 'Search engines can’t read a sitemap that doesn’t load, so they find new and changed pages more slowly.'),
            'sitemap.differs' => Craft::t('livehand-seo', 'Search engines use the sitemap to find new and changed pages. An old copy leaves those out.'),
            'llms-txt.error', 'llms-txt.missing' => Craft::t('livehand-seo', 'AI tools that look for llms.txt find nothing. Few read it so far, so this matters less than a page or robots.txt.'),
            'llms-txt.differs' => Craft::t('livehand-seo', 'AI tools that read llms.txt get a different file from the one you set up.'),
            'site-file.error', 'site-file.missing' => Craft::t('livehand-seo', 'Ad buyers, security researchers and others who look for the file find nothing.'),
            'site-file.differs' => Craft::t('livehand-seo', 'Whoever reads the file gets a different one from the one you entered.'),
            'security-txt.expired' => Craft::t('livehand-seo', 'Researchers are told to treat a security.txt past its Expires date as stale, so they may not trust its contacts.'),
            'security-txt.expiring' => Craft::t('livehand-seo', 'Once it expires, researchers are told to treat it as stale.'),
            'ads-txt.invalid' => Craft::t('livehand-seo', 'Ad buyers skip lines they can’t read, so the sellers on those lines can lose their demand.'),
            'https.missing' => Craft::t('livehand-seo', 'Google prefers HTTPS pages over the same pages on HTTP.'),
            'https.no-redirect' => Craft::t('livehand-seo', 'The same page answers at two addresses. Google prefers HTTPS, and a redirect tells it which address to show.'),
            default => '',
        };
    }

    /**
     * What to do about it, in a sentence: shown with the why on issue
     * pages, in the SEO field and in the Doctor.
     *
     * @param array<string, mixed> $data the finding's, when it's about one page
     */
    public static function toFix(string $id, array $data = []): string
    {
        $field = (string)($data['field'] ?? '');
        // A page without an entry has its values on a screen of its own (see TemplatePages).
        $noEntry = (bool)($data['noEntry'] ?? false);

        return match (true) {
            $noEntry && str_starts_with($id, 'title.') => Craft::t('livehand-seo', 'Enter an SEO title for this page, or give it another name.'),
            $noEntry && str_starts_with($id, 'description.') => Craft::t('livehand-seo', 'Write an SEO description for this page.'),
            $noEntry && $id === 'social-image.missing' => Craft::t('livehand-seo', 'Choose a social image for this page, or a default image in SEO defaults.'),
            $noEntry && $id === 'robots.noindex' => Craft::t('livehand-seo', 'If people should find the page, turn off “Hide from search engines” for it or in the site’s SEO defaults, or remove the robots header rule that matches it.'),
            $noEntry && $id === 'robots.nosnippet' => Craft::t('livehand-seo', 'If the page should appear in AI answers, remove nosnippet from the robots header rule that matches it.'),
            $noEntry && $id === 'canonical.elsewhere' => Craft::t('livehand-seo', 'If the page should appear in search itself, clear its canonical URL.'),
            $noEntry && $id === 'canonical.broken' => Craft::t('livehand-seo', 'Change its canonical URL to an address that loads, or clear it so the page names itself.'),
            $field !== '' && $id === 'description.missing' => Craft::t('livehand-seo', 'Fill in “{field}”, or write an SEO description in the page’s SEO field.', ['field' => $field]),
            $field !== '' && $id === 'social-image.missing' => Craft::t('livehand-seo', 'Choose a picture in “{field}”, or a social image in the page’s SEO field.', ['field' => $field]),
            default => self::toFixAnywhere($id),
        };
    }

    /** The same for every page that has the problem. */
    private static function toFixAnywhere(string $id): string
    {
        return match ($id) {
            'title.missing' => Craft::t('livehand-seo', 'Enter an SEO title in the page’s SEO field, or set a title template for its entry type in SEO defaults.'),
            'title.duplicate' => Craft::t('livehand-seo', 'Give each page its own SEO title, or add a field that tells the pages apart to the title template in SEO defaults.'),
            'title.too-long' => Craft::t('livehand-seo', 'Shorten the SEO title, or the title template in SEO defaults if every page of this type is too long.'),
            'description.missing' => Craft::t('livehand-seo', 'Write an SEO description in the page’s SEO field, or use a summary field in the description template in SEO defaults.'),
            'description.duplicate' => Craft::t('livehand-seo', 'Write a description for each page, or use a field that differs per page in the description template in SEO defaults.'),
            'description.too-long' => Craft::t('livehand-seo', 'Shorten the SEO description, or limit the field the template uses (for example with |truncate).'),
            'robots.nosnippet' => Craft::t('livehand-seo', 'If the page should appear in AI answers, remove nosnippet from its SEO field, its defaults or a robots header rule.'),
            'robots.noindex' => Craft::t('livehand-seo', 'If people should find the page, turn off “Hide from search engines” in its SEO field or its defaults, or remove the robots header rule that matches it.'),
            'canonical.elsewhere' => Craft::t('livehand-seo', 'If the page should appear in search itself, clear the canonical URL in its SEO field.'),
            'canonical.broken' => Craft::t('livehand-seo', 'Change the canonical URL in the SEO field to an address that loads, or clear it so the page names itself.'),
            'canonical.redirects' => Craft::t('livehand-seo', 'Change the canonical URL to the address the redirect ends at.'),
            'schema.required' => Craft::t('livehand-seo', 'Map the missing properties to fields in the entry type’s SEO defaults, under Content type, or fill them in on the page.'),
            'schema.invalid' => Craft::t('livehand-seo', 'Check the field the property comes from in SEO defaults: it should hold a value of the kind named (a date, a number, a URL).'),
            'video.no-thumbnail' => Craft::t('livehand-seo', 'Give the page a social image (its SEO field or an image field in its defaults): video files use it as their thumbnail.'),
            'image.no-alt' => Craft::t('livehand-seo', 'Open each image in Assets and fill in its Alternative Text. If a volume has no such field, add it to the volume’s field layout under Settings → Assets.'),
            'social-image.missing' => Craft::t('livehand-seo', 'Choose a social image in the page’s SEO field, or an image field or default image for its entry type in SEO defaults.'),
            'social-image.small' => Craft::t('livehand-seo', 'Use an image at least 1200 × 630 pixels.'),
            'social-image.shape' => Craft::t('livehand-seo', 'Use a landscape image close to 1200 × 630, or set a focal point on the image so the crop keeps what matters.'),
            'search.blocked' => Craft::t('livehand-seo', 'Change the setting named, then run the Doctor again.'),
            'search.hidden' => Craft::t('livehand-seo', 'Nothing, if it’s on purpose. Otherwise change the setting named.'),
            'live.error' => Craft::t('livehand-seo', 'Open the address to see the error, and check the site’s logs.'),
            'live.tags-missing' => Craft::t('livehand-seo', 'Make sure the page’s layout template outputs the tags: turn on “Add SEO tags to pages automatically” in the plugin settings, or add {{ seo.head }} to the <head>.'),
            'live.noindex-added' => Craft::t('livehand-seo', 'Find what adds the other robots rule (the template, a header from the web server or another plugin) and remove it.'),
            'live.duplicate-title' => Craft::t('livehand-seo', 'Remove the <title> the template writes itself, or turn off the plugin’s for this layout.'),
            'live.tags-differ' => Craft::t('livehand-seo', 'Clear the site’s static cache, then check whether the template or another plugin writes its own tags.'),
            'live.duplicate-tags' => Craft::t('livehand-seo', 'Remove the tags the template or another plugin writes, so only one set is left.'),
            'live.redirects' => Craft::t('livehand-seo', 'Remove the redirect, or change the page’s address so it matches where visitors end up.'),
            'live.slow' => Craft::t('livehand-seo', 'Cache the page (Blitz or a CDN), or look for slow queries in its template.'),
            'live.no-heading' => Craft::t('livehand-seo', 'Have the template output the page’s title (or its main heading field) in an h1.'),
            'live.img-no-alt' => Craft::t('livehand-seo', 'Have the template output the asset’s alt text (asset.alt), or alt="" for purely decorative images.'),
            'live.broken-link' => Craft::t('livehand-seo', 'Fix or remove the link, or add a redirect from the broken address under Redirects.'),
            'live.redirect-broken' => Craft::t('livehand-seo', 'Under Redirects, point it at a page that works, or delete it.'),
            'robots-txt.error' => Craft::t('livehand-seo', 'Open /robots.txt to see the error, and check the site’s logs.'),
            'robots-txt.missing', 'robots-txt.differs' => Craft::t('livehand-seo', 'Remove the robots.txt file in the web root or the web server rule that answers it, so the plugin’s is served.'),
            'sitemap.error' => Craft::t('livehand-seo', 'Open the sitemap to see the error, and check the site’s logs.'),
            'sitemap.differs' => Craft::t('livehand-seo', 'Remove the sitemap file in the web root, or clear the static cache that keeps the old copy.'),
            'llms-txt.error' => Craft::t('livehand-seo', 'Open /llms.txt to see the error, and check the site’s logs.'),
            'llms-txt.missing', 'llms-txt.differs' => Craft::t('livehand-seo', 'Remove the llms.txt file in the web root or the rule that answers it, or turn off llms.txt in the plugin settings if you don’t want one.'),
            'site-file.error' => Craft::t('livehand-seo', 'Open the file’s address to see the error, and check the site’s logs.'),
            'site-file.missing', 'site-file.differs' => Craft::t('livehand-seo', 'Remove the file in the web root or the rule that answers it, so the one entered under Site files is served.'),
            'security-txt.expired', 'security-txt.expiring' => Craft::t('livehand-seo', 'Update the Expires line under Site files → security.txt (a date up to a year away).'),
            'ads-txt.invalid' => Craft::t('livehand-seo', 'Fix the line named: each needs a domain, an account ID and DIRECT or RESELLER, separated by commas.'),
            'https.missing' => Craft::t('livehand-seo', 'Serve the site over HTTPS and use https:// in the site’s base URL.'),
            'https.no-redirect' => Craft::t('livehand-seo', 'Have the web server redirect every http:// address to https://.'),
            default => '',
        };
    }

    public static function severity(string $severity): string
    {
        return match ($severity) {
            Severity::Critical->value => Craft::t('livehand-seo', 'Broken'),
            Severity::Warning->value => Craft::t('livehand-seo', 'Problem'),
            Severity::Opportunity->value => Craft::t('livehand-seo', 'Could be better'),
            default => Craft::t('livehand-seo', 'Note'),
        };
    }

    public static function evidence(string $evidence): string
    {
        return match ($evidence) {
            Evidence::Documented->value => Craft::t('livehand-seo', 'Documented'),
            Evidence::Studied->value => Craft::t('livehand-seo', 'Studied'),
            default => Craft::t('livehand-seo', 'Rule of thumb'),
        };
    }

    public static function evidenceHelp(string $evidence): string
    {
        return match ($evidence) {
            Evidence::Documented->value => Craft::t('livehand-seo', 'Search engines or the platform say so in their documentation.'),
            Evidence::Studied->value => Craft::t('livehand-seo', 'Backed by credible published data.'),
            default => Craft::t('livehand-seo', 'Sound practice, but the exact threshold is an estimate.'),
        };
    }

    /**
     * A finding as the templates use it.
     *
     * @param array{id: string, severity: string, evidence: string, data: array<string, mixed>, sourceUrl?: string|null} $finding
     * @return array<string, mixed>
     */
    public static function present(array $finding): array
    {
        return $finding + [
            'label' => self::label($finding['id']),
            'detail' => self::detail($finding['id'], $finding['data']),
            'why' => self::why($finding['id']),
            'toFix' => self::toFix($finding['id'], $finding['data']),
            'severityLabel' => self::severity($finding['severity']),
            'evidenceLabel' => self::evidence($finding['evidence']),
            'evidenceHelp' => self::evidenceHelp($finding['evidence']),
        ];
    }

    /**
     * A check as the issues list shows it, without one page's specifics.
     *
     * @return array<string, mixed>
     */
    public static function presentCheck(string $id): array
    {
        $check = Catalog::get($id);

        return ['detail' => null] + self::present([
            'id' => $id,
            'severity' => $check['severity']->value,
            'evidence' => $check['evidence']->value,
            'data' => [],
            'sourceUrl' => $check['source'],
        ]);
    }

    /**
     * How much too long, in plain words: "About 12% too long." The pixel
     * estimate it's based on is in the meter's tooltip.
     *
     * @param array<string, mixed> $data
     */
    private static function tooLong(array $data): string
    {
        $width = (int)($data['width'] ?? 0);
        $limit = (int)($data['limit'] ?? 0);
        if ($limit <= 0 || $width <= $limit) {
            return Craft::t('livehand-seo', 'Too long.');
        }

        return Craft::t('livehand-seo', 'About {percent}% too long.', ['percent' => max(1, (int)round(($width - $limit) / $limit * 100))]);
    }

    /**
     * Why a URL didn't load: no answer, redirects that go nowhere, or an
     * HTTP error.
     *
     * @param array<string, mixed> $data
     */
    private static function fetchError(array $data): string
    {
        $url = (string)($data['url'] ?? '');

        return match (true) {
            ($data['reason'] ?? null) === 'off-site' && !isset($data['destination']) => Craft::t('livehand-seo', '{url} isn’t on the site’s own address, so it wasn’t fetched.', ['url' => $url]),
            ($data['reason'] ?? null) === 'off-site' => Craft::t('livehand-seo', '{url} redirects to {destination}, on another host.', ['url' => $url, 'destination' => (string)$data['destination']]),
            ($data['reason'] ?? null) === 'invalid' => Craft::t('livehand-seo', '{url} isn’t a valid XML sitemap.', ['url' => $url]),
            in_array($data['reason'] ?? null, ['loop', 'too-many', 'redirects'], true) => Craft::t('livehand-seo', '{url} redirects in a loop or too many times.', ['url' => $url]),
            (int)($data['status'] ?? 0) === 0 => Craft::t('livehand-seo', 'No answer from {url}: {error}', ['url' => $url, 'error' => (string)($data['error'] ?? '')]),
            default => Craft::t('livehand-seo', '{url} answered with HTTP {status}.', ['url' => $url, 'status' => (int)$data['status']]),
        };
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     * @return array<string, int>
     */
    private static function numbers(array $data, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = (int)($data[$key] ?? 0);
        }

        return $out;
    }

    /** A stored ATOM date as the user's short date, or the raw text when it can't be read. */
    private static function date(mixed $value): string
    {
        $date = Dates::local($value);
        if ($date === null) {
            return is_string($value) ? $value : '';
        }

        return Craft::$app->getFormatter()->asDate($date, 'medium');
    }
}
