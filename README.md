# LiveHand SEO for Craft CMS

SEO and AEO (answer engine optimization) for Craft CMS: meta tags, structured data, sitemaps, AI crawler policy, llms.txt and redirects.

SEO output is computed when content is saved, not on every page view. A page view adds one indexed lookup.

This is version 2, for Craft 6. It's a beta, like Craft 6 itself. For Craft 5, use [version 1](https://github.com/livehanddotcom/craft-seo/tree/1.x).

**Documentation:** this page. The guide on [livehand.com](https://www.livehand.com/products/seo/craft-cms/docs) is about version 1, but most of it applies here too. · **Changes:** [CHANGELOG.md](CHANGELOG.md)

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Upgrading from Craft 5](#upgrading-from-craft-5)
- [Setup](#setup)
- [Overview](#overview)
  - [Get found](#get-found)
- [SEO defaults](#seo-defaults)
  - [Large pictures in search results](#large-pictures-in-search-results)
- [Sitemaps](#sitemaps)
  - [Videos](#videos)
  - [Google News](#google-news)
  - [Custom URLs and other sitemaps](#custom-urls-and-other-sitemaps)
  - [IndexNow](#indexnow)
- [Structured data](#structured-data)
- [SEO checks](#seo-checks)
- [Bulk SEO editor](#bulk-seo-editor)
- [Pages without an entry](#pages-without-an-entry)
- [The Doctor](#the-doctor)
- [Redirects](#redirects)
  - [Pattern redirects](#pattern-redirects)
  - [Redirects in context](#redirects-in-context)
  - [404 log](#404-log)
  - [Importing and exporting](#importing-and-exporting)
  - [Redirect checks](#redirect-checks)
- [Crawlers and AI](#crawlers-and-ai)
  - [When search engines are kept away](#when-search-engines-are-kept-away)
  - [When another robots.txt is served](#when-another-robotstxt-is-served)
  - [How well the AI features are backed](#how-well-the-ai-features-are-backed)
  - [Robots headers](#robots-headers)
- [llms.txt](#llmstxt)
- [Full text for AI tools](#full-text-for-ai-tools)
  - [Choose the fields](#choose-the-fields)
  - [What's never published](#whats-never-published)
  - [llms-full.txt](#llms-fulltxt)
  - [Markdown versions of pages](#markdown-versions-of-pages)
- [AI traffic](#ai-traffic)
  - [When AI search crawlers stay away](#when-ai-search-crawlers-stay-away)
  - [Real and fake search engine crawlers](#real-and-fake-search-engine-crawlers)
- [Site files](#site-files)
- [Exporting and importing settings](#exporting-and-importing-settings)
- [Your own name in the control panel](#your-own-name-in-the-control-panel)
- [Moving to Craft 6 with SEO data](#moving-to-craft-6-with-seo-data)
- [Moving from SEOmatic](#moving-from-seomatic)
- [Moving from SEO by Ether](#moving-from-seo-by-ether)
- [Moving from SEOMate](#moving-from-seomate)
- [Permissions](#permissions)
- [Integrations](#integrations)
  - [Feed Me](#feed-me)
- [Templates](#templates)
  - [Setting tags from a template](#setting-tags-from-a-template)
- [GraphQL](#graphql)
- [MCP tools](#mcp-tools)
- [Background work](#background-work)
  - [Static caches](#static-caches)
  - [Large sites: run two or more queue workers](#large-sites-run-two-or-more-queue-workers)
- [Development](#development)
- [License](#license)

## Requirements

- Craft CMS 6.0.0-beta.7 or later
- PHP 8.5 or later
- MySQL 8.0.17+, PostgreSQL 13+ or MariaDB 10.4.6+. SQLite 3.38+ works too, but Craft still calls its own support for it experimental.
- CKEditor 6 is optional. See [Integrations](#integrations).
- On a live site, cron and a queue worker. See [Installation](#installation).
- On a site run across several servers, a cache they all share (Redis, Memcached or the database), as Craft itself expects. With a separate cache on each server, a settings change can take up to a day to reach the pages the other servers serve.

## Installation

From the control panel: go to **Plugin Store**, search for **LiveHand SEO**, and click **Install**.

Or with Composer, from your project's folder:

```sh
composer require "livehand/craft-seo:^2.0.0-beta.5"
php craft plugin/install livehand-seo
```

You can try it free on development and staging sites, and buy a license when the site goes live.

New Craft 6 projects have a `public/robots.txt` file that allows everything, and the web server serves it instead of the plugin's. Delete it, and see [When another robots.txt is served](#when-another-robotstxt-is-served) if your server runs nginx.

Install the plugin in development and deploy it with `php craft up`. It builds your existing pages’ tags in the background. If someone visits a page before the queue reaches it, the plugin builds its tags on that first visit, including the links to its translations.

On a live site, set up two things:

- **Cron**, to run `php artisan schedule:run` in the project folder every minute.
- **A queue worker**, kept running with `php artisan queue:work`. See [Craft's queue documentation](https://craftcms.com/docs/6.x/system/queue).

Without them, some work waits until someone uses the control panel or visits the site: large changes, the daily checks, IndexNow, and adding pages with a future post date to the sitemap. The Doctor says when the scheduler isn't running.

## Upgrading from Craft 5

Version 2 keeps your settings, SEO values, pages without an entry, redirects, 404s, reports and page dates, and builds each page's tags again. Craft 6 and this version are both betas, so try the upgrade on a copy of your site first.

**Before the upgrade, on Craft 5:**

1. Update LiveHand SEO to the newest 1.x version.
2. If you want the SEO data of another plugin, import it now and check the pages. See [Moving to Craft 6 with SEO data](#moving-to-craft-6-with-seo-data).
3. Turn category groups with pages into sections, with `php craft entrify/categories`. In version 2, SEO values belong to entries, and a category page only gets the site's defaults. The group's SEO defaults move to the new entry type, and the command warns you if they can't. Its last lines have the command to run on your other servers. If you converted a group with LiveHand SEO 1.0.0, look at **LiveHand SEO → SEO issues** too: it asks which entry type gets the defaults that were left behind.
4. Let the queue finish: `php craft queue/run`. The upgrade drops jobs that are still waiting.
5. Back up the database, project config and uploaded files together. Export your settings as well (**SEO defaults → Export or import settings**).

**The upgrade:**

Follow [Craft's upgrade guide](https://craftcms.com/docs/6.x/upgrade). If Craft's upgrade tool says to remove LiveHand SEO, don't uninstall it: that deletes your redirects, 404s and reports. Ask for version 2 instead, before you run `composer update`:

```sh
composer require "livehand/craft-seo:^2.0.0-beta.5" --no-update
```

Check these before you run `php artisan craft:up`:

- **Environment**: set `APP_ENV` on every server. `CRAFT_ENVIRONMENT` no longer counts, and without `APP_ENV` a staging site counts as production, so search engines may list it.
- **Config file**: the tool moves yours to `config/craft/livehand-seo.php`. If it has settings per environment (a `'*'` key), write them with `env()` instead. The old form only works while Craft's adapter for older code is installed (`craftcms/yii2-adapter`).
- **Proxies and CDNs**: `trustProxies` replaces Craft's `trustedHosts`. See [Real and fake search engine crawlers](#real-and-fake-search-engine-crawlers).
- **robots.txt**: on nginx, see [When another robots.txt is served](#when-another-robotstxt-is-served).

You can also upgrade Craft first, with plugins turned off (`CRAFT_DISABLED_PLUGINS`) or without our package. Your data stays where it is. Turn the plugins on again, or run the command above without `--no-update`, then run `php artisan craft:up` once more.

Afterwards, set up [cron and a queue worker](#installation) and let the queue finish. Then check **LiveHand SEO → Doctor**, the tags of a few pages in each language, the sitemap and your redirects. Once the copy is right, deploy it and run `php artisan craft:up` on the server.

**If the upgrade stops:**

- *Category SEO defaults remain*: go back to your Craft 5 backup and do step 3.
- *A missing table or element*: the database isn't complete. Go back to a backup that is.
- After an upgrade that stopped, the site stays in maintenance mode, even when the next try works. `php artisan up` ends it.

Commerce, Digital Products, Solspace Calendar, Campaign, Shopify, Neo and Blitz aren't supported yet. Your settings for them stay in project config. An export from version 2 can leave them out, so keep the one from Craft 5.

## Setup

After install, **LiveHand SEO → Set up** walks through the essentials, one step each, and links to the full screen for everything else:

1. **Import**, if another SEO plugin's settings are found (SEOmatic, SEO by Ether or SEOMate; admins only). Comes first, so the steps after it start from what you already had.
2. **Identity**: who the site belongs to (type, name, logo, profiles elsewhere), for the primary site's group. A local business also gives its address.
3. **Page titles and descriptions**: the title, description and social image field of each entry type with pages, with an example from a real entry that updates as you type. If one of its fields fits, that field is filled in as a suggestion, with the reason, such as “Summary” is filled in on 26 of 30 pages. If the name of an entry type sounds like blog posts, events or another kind of page, the step asks about its content type. Nothing changes until you save.
4. **Add the SEO field** (optional; admins only): the entry types with pages, and whether each has an SEO field. Ticked ones get the field on a new **SEO** tab, reusing an existing SEO field or creating one (handle `seo`, translated per site).
5. **Crawlers & AI**: a preset for which AI crawlers may visit. Content-Signal and your own robots.txt rules are kept. Admins can also turn on [large pictures in search results](#large-pictures-in-search-results) and [IndexNow](#indexnow) here.
6. **Check the live site**: runs [the Doctor](#the-doctor).

The last page counts what the site has now, such as how many pages have a description, and says what's still open. Once the site is live, go on with [Get found](#get-found).

Each step saves through the same settings as its full screen, so a site set up by hand, by an import or by a deploy counts as set up. **Set up** stays in the nav until the identity, defaults and crawler steps are done, or until you choose **Finish setup**; it's offered only where admin changes are allowed, and only to people who can change those settings. It opens again from its URL, `admin/livehand/seo/setup`, or from the link in the plugin settings. After an install, **Set up** has a badge until you open it.

Then:

1. If you skipped the field step, create an **SEO** field (Settings → Fields → New field → type "SEO"). New SEO fields are translated per site, so each language version of a page gets its own title and description; change **Translation Method** if your sites share them.
2. Add it to your entry types. We recommend a tab of its own named **SEO**: it keeps the content tab focused and gives the search and social previews room.
3. Fine-tune the defaults under **LiveHand SEO → SEO defaults** (see [SEO defaults](#seo-defaults)). Blank fields in the SEO field use these defaults.

## Overview

**LiveHand SEO → Overview** starts with one **next step**: what's most worth doing now, with a button that leads there. What's broken on the live site comes first, then an unfinished setup and what the identity lacks, then issues on your pages and redirects. After those come what the site's owner does elsewhere ([Get found](#get-found)), new [pages without an entry](#pages-without-an-entry) and suggestions. Each person gets the first step they may do themselves.

Below it, each area has a light (**OK**, **Could be better**, **Needs attention**, **Broken**, **Info**) and a link to the screen with the details:

- **Live site check**: the Doctor's latest result.
- **Page issues**: the kinds of issue the SEO checks found, by severity, with the most common ones, what's missing in the identity, and new [pages without an entry](#pages-without-an-entry).
- **Redirects and 404s**: how many redirects were used this week, redirects that lead nowhere, loop or chain, and the addresses that returned "not found" this week.
- **Crawlers**: search engine and AI crawler visits this week, fake crawlers caught, visitors sent by AI assistants, crawler visits that got an error, and whether [AI search crawlers stay away](#when-ai-search-crawlers-stay-away).
- **Sitemaps and indexing**: pages listed in sitemaps, pages kept out of search on purpose, and the last IndexNow submission.
- **The plugin** (admins): its version, whether Craft has seen an update, and any of its background jobs that failed this week.
- **Set up**: steps left, while setup isn't finished.

If the site's own settings keep search engines away, the overview says so above the cards. See [When search engines are kept away](#when-search-engines-are-kept-away).

Each person sees only the cards for what they're allowed to see. Everything comes from data the plugin keeps on the site; the screen makes no outside requests (the update notice uses what Craft already fetched). Search performance (clicks, rankings, which pages Google has indexed) comes from Google Search Console, which the plugin doesn't connect to.

**Add to my dashboard** puts the **SEO overview** widget on your Craft dashboard: the same headline, the next step and one line per area. It's also in the dashboard's **New widget** menu.

### Get found

Part of what gets a site found happens elsewhere, with an account of the owner's. On the live site, the overview lists it at the bottom, with a link to each place and what to do there:

- **Google Search Console** and **Bing Webmaster Tools**: confirm that the site is yours, and submit its sitemaps. The list shows their addresses.
- **Google's AI answers**: the setting in Search Console that decides whether AI Overviews and AI Mode may show the site.
- **Google Business Profile** and **Bing Places for Business**, if the identity is a local business.
- **Google Merchant Center**, if the site has products.
- **Favorites at Google**, if the site publishes news.
- **AI crawlers**, for as long as [they stay away](#when-ai-search-crawlers-stay-away).

The plugin can't see any of that, so mark what's done, or what the site doesn't need. The list is there for everyone who may edit the SEO defaults. Each domain has one of its own, kept in the database: it works where admin changes aren't allowed, too.

## SEO defaults

**LiveHand SEO → SEO defaults** fills in every page's tags, in layers: the **site** defaults first, then the page's **entry type**, then the page's own SEO field. Blank settings inherit from the layer below. Defaults are project config, so they deploy with your code.

- **Templates** for the title, description and social title and description, with tokens: `{entry.title}`, any field by handle (`{entry.summary}`), a field in a Content Block (`{entry.hero.heading}`), `{site.name}`, filters like `|truncate(155)` and fallbacks like `{entry.summary ?? entry.title}`. Each field shows an example rendered for a real page.
- **A template with logic**: tokens have no conditions. If you need one, add it under **Generated Fields** in the entry type’s field layout, written in Twig, and use its handle as a token (`{entry.tagline}`). Craft works it out each time it saves an entry. After you add or change one, run `php artisan craft:resave:entries --type=article` for the entries you already have.
- **Site name in titles** (per site): what `{site.name}` gives, and the site name in social shares and structured data. Leave it blank to use the site's name from Settings → Sites, so a site called "English" can still appear as "Acme" in titles.
- **Social image**. Choose a default for each site and one for each entry type. With **Image from a field**, the first image in the assets field you choose comes first, then the entry type's image, then the site's. You can always choose a different image in a page's SEO field. Images are cropped to 1200 × 630 around their focal point.
- **Open Graph type**, **X card**, **noindex**, **nofollow** and **Leave out of the sitemap**.
- **Content type** and **custom JSON-LD** for structured data (see [Structured data](#structured-data)).
- **One site's own values**: on a multi-site project, an entry type's screen has a site menu. Choose **All sites** for the values every site gets, or one site to set its own titles, descriptions, social settings and search visibility on top of those, such as fixed words in that site's language. Blank fields use the values for all sites. Structured data is the same on every site. The defaults list says which types have a site's own values.
- **Copy to other sites**: from a site's defaults, **Copy these defaults to other sites** copies the settings you tick to the sites you choose (sites in the same language are ticked; the site name and verification codes aren't). Each chosen site's other settings stay. Sites that already match aren't saved, and pages shared by several sites are updated once.
- **Site verification** (per site): codes from Google Search Console, Bing Webmaster Tools, Pinterest, Facebook and Yandex. Paste the code or the whole `<meta>` tag the service gives you. The tag is added to the site's home page only, which is where the services look.

### Large pictures in search results

With **Large pictures in search results** on in the plugin settings, every page that isn't hidden from search engines tells them that they may show a large picture with its result (`max-image-preview:large`). Google Discover needs this, or AMP, for its large cards.

It's on for new installs. An update from an older version leaves it off, so turn it on there yourself.

## Sitemaps

Each site serves `/sitemap.xml`, an index of files grouped by section (`/sitemaps/entries-blog-1.xml`, 2,000 URLs per file). It lists live pages with a URL, and leaves out pages that are hidden from search engines, whose canonical URL points elsewhere, or that are set to be left out (in the SEO field, or for a whole site or entry type in the defaults). An entry with an address such as `faq#shipping` is a place on another page, so it isn't listed or checked as a page. Translations are listed as hreflang alternates. `lastmod` changes only when a page's content does, not when it's resaved. Each page lists its social image and every image in its content (assets fields, images in rich text, Matrix blocks), each once, up to 1,000.

**hreflang x-default**: by default, the primary site of each site group is the `x-default` version. Under **Sitemaps and indexing** in the plugin settings you can choose another site of the group, or no `x-default` link.

See what each site lists under **LiveHand SEO → Sitemaps**. If your site already has its own sitemap, turn off **XML sitemaps** in the plugin settings.

### Videos

A page whose structured data describes a video (an entry type with the **Video** content type, or a `VideoObject` in custom JSON-LD, including one nested in a recipe or article) lists it in its sitemap entry with Google's video tags: thumbnail, title, description, the video file or player URL, length and upload date. Google's optional tags come from the matching structured data: **Available until** (`expires`), **Only in countries** (`regionsAllowed`, or `ineligibleRegion` for countries it's blocked in), and from custom JSON-LD `isFamilyFriendly`, `requiresSubscription`, a live `BroadcastEvent` and a `WatchAction` view count. The sitemap and the structured data always describe the same video. To use a video from an asset field, map its URL to **Video file URL** with a token, like `{entry.video.one().url}`. A video without a thumbnail, title, description, or a file or player URL is left out, since Google rejects it; the SEO checks point out what's missing. The URL list under **LiveHand SEO → Sitemaps** has a Videos column.

Videos in a page's content are described without any setup: YouTube, Vimeo, Wistia and Loom videos embedded in rich text (CKEditor's media embeds, player iframes, Wistia's own embed codes), linked, or pasted as a URL in a text or link field, and video files in asset fields, Matrix blocks and Content Blocks included. Each gets a `VideoObject` in the page's structured data (so it's in the sitemap too), at most ten per page. Each video site is asked for its video's title and thumbnail (Wistia also gives the length, Loom the length and description, Vimeo the length, description and upload date) in a background job after the page is saved, never while a page is viewed. Their answers are kept, asked again monthly, and shared by every page showing the video; the page updates when they arrive. What a provider doesn't give comes from the page: the description and the post date. A private or deleted video is left out; if the video site can't be reached, the last answer stands. A video file uses its title, alt text and the file itself, with the page's social image as its thumbnail: a page with a video file and no social image gets an SEO check saying so. Pages that describe a video themselves (the **Video** content type, or a `VideoObject` in custom JSON-LD) are left as they are. Turn this off with **Videos in content** in the plugin settings.

### Google News

For sites in Google News, click **Set up** next to "No Google News sitemap" under **LiveHand SEO → Sitemaps** and choose the news sections (channels and structures with URLs). Each site then serves `/sitemaps/news.xml`, linked from its `/sitemap.xml`, listing the articles of those sections first published in the last two days (at most 1,000, newest first), with their title and post date, as Google requires. Articles stay in the regular sitemap after they leave it. Like the regular sitemap, it leaves out pages hidden from search engines or canonical elsewhere.

Each site's **publication name** must match the name its articles show on news.google.com. Leave it blank to use the site's identity name. The language comes from the site's language (`zh-cn` or `zh-tw` for Chinese, as Google wants). The settings are stored in project config.

### Custom URLs and other sitemaps

A page that a template of yours makes joins the sitemap when you add it under [Pages without an entry](#pages-without-an-entry). For others, such as the pages of another app on the same domain, click **Edit** next to a site under **LiveHand SEO → Sitemaps**. Add each URL as a path relative to the site (`/about`) or a full URL on the site's domain, with an optional date it last changed. They're listed in `/sitemaps/custom-1.xml`, linked from the site's `/sitemap.xml`. On the same screen, **Other sitemaps** links sitemap files made by something else on the same domain (a shop at `/shop/sitemap.xml`) from the index. Both are stored in project config, per site. URLs on another domain are refused, since search engines ignore them. Custom URLs aren't listed in llms.txt. When IndexNow is on, added URLs and URLs with a new date are sent, and so are removed ones.

To add URLs from your module, register a listener in your service provider. Give each page a path or a full URL on the site's domain. You can include the date it last changed as `YYYY-MM-DD` or a `DateTimeInterface`.

```php
use Illuminate\Support\Facades\Event;
use LiveHand\Seo\Publishing\RegisterSitemapUrlsEvent;

Event::listen(RegisterSitemapUrlsEvent::class, function (RegisterSitemapUrlsEvent $event) {
    if ($event->site->handle === 'default') {
        $event->urls[] = ['url' => '/store-locator', 'lastmod' => '2026-11-01'];
    }
});
```

The plugin keeps your list for up to an hour per site. When the list changes, clear the copy for that site.

```php
app(\LiveHand\Seo\Cp\Sitemaps::class)->invalidate($siteId);
```

### IndexNow

IndexNow tells Bing, Yandex, Seznam, Naver and other participating search engines when pages are added, changed or deleted, so they recrawl them within minutes instead of waiting for the sitemap. Bing's index also feeds Copilot and ChatGPT search.

Turn it on in the [setup](#setup), which makes the key it needs. Or set an **IndexNow key** in the plugin settings yourself: any 8 to 128 letters, digits and dashes (the field suggests one), or an environment variable such as `$INDEXNOW_KEY`. The key isn't secret: each site serves it at `/{key}.txt`, in its own folder (`/de/{key}.txt` for a site at `/de/`), where the search engines check it.

What's sent, in production only:

- pages that are new in the sitemap, or whose own content changed, when they're saved;
- pages that left the sitemap when they were saved (disabled, noindex, canonical elsewhere) or deleted.

Not sent: saves that change nothing, and every page whose tags change after a defaults change, a plugin update or the first build after installing. Pages are sent in the background, one request per site (up to 10,000 URLs each), so a slow endpoint never holds up saving. If the service is busy or can't be reached, the plugin sends them again after 5 minutes, and then less often, for up to a day. **LiveHand SEO → Sitemaps** shows whether IndexNow is on and the last submissions with what the search engines answered. A page with a future post date is sent when it goes live, not when it's saved, and so is a page moved to a later date. What still has to be sent is kept in the database, so clearing caches or the queue doesn't lose it.

To send IndexNow requests through your own client, register a listener in your service provider. Set `$event->statusCode` to the response code you get back. If you leave it unset, the plugin sends the request itself.

```php
use Illuminate\Support\Facades\Event;
use LiveHand\Seo\Background\SubmitIndexNowEvent;

Event::listen(SubmitIndexNowEvent::class, function (SubmitIndexNowEvent $event) {
    $event->statusCode = app(MyIndexNowClient::class)->submit($event->site, $event->request);
});
```

## Structured data

Every page gets JSON-LD that describes it, the site, and who is behind the site, as one graph:

- **Identity**: under **LiveHand SEO → Identity**, say whether the site belongs to an organization, a local business or a person. You can add a name, logo, profiles elsewhere (social, Wikipedia), contact details and an address. A local business also gets its kind (restaurant, store, dentist, …), weekly opening hours, a price range and its map location. Each site group has its own identity.
- **Website and page**: every page gets these, and is linked to the identity as publisher.
- **Breadcrumbs**: built from the page's URL, using the pages found at each parent URL (for example Home › Blog › Post).
- **Articles**: set an entry type's **Content type** to Article, Blog post or News article in **SEO defaults**. Its entries then get headline, dates, authors (by full name) and the social image. Entries without an author credit the identity.
- **Products, events, recipes, jobs and videos**: set an entry type's **Content type** to one of them, then choose where each detail comes from, with the same tokens as titles: `{entry.price}` for the price, `{entry.startDate}` for when an event starts. Date fields come out in the format Google expects; a recipe's ingredients and steps are one per line; times given in minutes become durations. Details left empty are left out, or come from the page: the name, description and social image, the post date, the authors, and the identity as an event's organizer or a job's employer. Each type offers what Google uses for its rich result, including ratings and reviews where Google shows stars.
- **Choosing fields**: each detail has a list of the entry type's fields that fit it (date fields for dates, asset fields for images, number and money fields for prices, tables and multi-line text for ingredients and steps), the page's own title, URL and dates. **Custom…** takes any template. A chosen field is saved as its token, so typed and chosen values are the same thing.
- **Field values in tokens**: an assets field gives its first file's full URL; entries, tags and users fields their titles (or names), separated by commas; a money field its amount; checkboxes and multi-select fields the chosen labels, and what an author typed in if the field allows custom options; a table one row per line, its cells separated by spaces. These work in titles and descriptions too. A page follows the elements it reads: rename a related entry and the page updates.
- **Apps, courses, datasets, services and profiles**: the same, for the other things Google shows rich results for, plus Service.
  - **Software app**: a web or mobile app, or software in general, with its category (one of Google's), operating systems, price (0 for free apps) and a rating or review, which Google needs.
  - **Course**: the provider is the identity unless mapped. Google's course list shows only when at least three courses are described, listed together on a page (not done by the plugin yet).
  - **Dataset**: for Google Dataset Search, with its license, download and coverage. The creator is the identity unless mapped.
  - **Service**: has no rich result, but tells search engines and AI assistants what you offer, where. The provider is the identity unless mapped.
  - **Profile page (a person)**: for team and author pages. The page becomes a `ProfilePage` about a `Person`, with the person's job title, photo and profiles elsewhere (one URL per line).
- **Lists from rows**: some details are lists, built from a Matrix or table field with a row per item, which can also be in a Content Block: choose the field, then which of its blocks' fields (or the table's columns) gives each part of an item. A block's own generated fields and Content Blocks count too. Disabled blocks are left out, and rows without the item's main part are skipped.
  - **FAQ page**: the page becomes an `FAQPage`, with a question per row (the question and its answer). Google stopped showing FAQ rich results in May 2026, but the markup does no harm, and AI assistants and other search engines can still read the questions and answers.
  - **Recipe steps**: a step per row, with a short name and an image if you like. Used instead of the one-step-per-line steps when the field has rows.
  - **Dataset downloads**: a file per row, with its format.
- **Paywalled content**: for articles only subscribers or members can read, set **Paywalled content** on a site or an entry type: every page, or only entries whose Lightswitch field is on. List the CSS classes of the parts your templates hide (like `.premium`), or leave them out when the whole page is paywalled. The article, or the page when it has no article, is marked as not free, so Google doesn't take the full text it sees for cloaking.
- **Custom JSON-LD**: entry types can add their own, for anything else. Text values can use tokens like `{entry.title}`.

Pages stay current on their own: when a parent page, a social image, the logo or a site name changes, the pages that show it are updated in the background.

The SEO field and the defaults screens show each page's structured data and check it against Google's requirements. If your templates already output their own JSON-LD, turn off **Structured data** in the plugin settings.

## SEO checks

Every page is checked whenever its SEO is worked out (on save, and in the background after a defaults change or a plugin update). The checks look at what the page actually outputs:

- **Titles and descriptions**: missing, the same as on another page in the site, or wider than search results show. Width is estimated in pixels, so `WWW` counts for more than `iii`.
- **Indexing**: pages hidden from search engines, pages whose canonical URL points elsewhere, and `nosnippet` (or `max-snippet: 0`), which keeps a page out of snippets and AI answers.
- **Canonical URLs**: a canonical URL on the site's own addresses that leads nowhere (no page, gone, or redirects that go nowhere), or that redirects, so it should name the address it ends at. It's followed the way the redirect checks follow addresses, so routes, templates and files count. Canonical URLs on other domains aren't checked.
- **Structured data**: properties Google requires for a rich result, and values in the wrong format. What the site's identity lacks, such as the address of a local business, is on every page. So it isn't counted page by page: the overview and the top of the SEO issues screen say it once.
- **Social image**: missing, too small for a large share card, or a shape that will be cropped.
- **Alt text**: images in the page's fields (assets in Assets, Matrix and Content Block fields, and images in rich text) with no alt text. In rich text an empty `alt=""` counts as missing too, because Craft's HTML cleanup adds it to every image that has none. When an image's volume has no **Alternative Text** field in its layout, the issue says so, so you know to add it.

Search checks skip pages that aren't meant to be found (hidden, or canonical to another URL); the social image is checked on every page. Same-title and same-description checks only compare indexable pages in the same site, ignoring case and spacing. Checks that depend on other pages (same titles and descriptions, canonical URLs) follow those pages: on the SEO issues screen they're refreshed as soon as a page or a redirect changes.

Each finding says how serious it is (**Broken**, **Problem**, **Could be better**, **Note**), why it matters, and what it rests on: **Documented** (a search engine or platform says so in its documentation, linked as the source) or **Rule of thumb** (sound practice, but the threshold is an estimate, like the width at which a title is cut). If the defaults take a description or a social image from a field that's empty on a page, the finding names that field.

- **In the SEO field**: each entry lists what the checks find on it as it is now, draft changes included, and the list refreshes after each autosave. Under it are three questions to ask yourself before you publish. No check can answer them, and nothing about them is saved.
- **In the sidebar**: an **SEO issues** box on each page's edit screen counts what was found and names the most serious few; **Show details** jumps to the full list in the SEO field. Where the entry type has no SEO field, the box shows the full list and the questions itself. It refreshes after each autosave too. When you edit a page in a slide-out, its boxes are in the **Info** panel.
- **LiveHand SEO → SEO issues**: every issue across the site, most serious first, with how many pages have it. Click one to list those pages, with a link to edit each. The [pages without an entry](#pages-without-an-entry) that you added are among them. Filter by site. If pages have no description or social image, and their entry type has a field that does, the issue offers that field: one click uses it for every page of the type. This changes the SEO defaults, so it takes the permission to edit those, and a site where admin changes are allowed.

## Bulk SEO editor

**LiveHand SEO → Bulk SEO editor** lists a site's pages with their SEO title and description, to edit many at once. Narrow it to a section, to pages with a title or description issue (missing, the same as another page's, or too wide), or search titles and URIs. On an SEO issues screen for one of those issues, **Fix in the bulk editor** opens it already narrowed.

- A blank box uses the default, which shows as the placeholder. Each box measures the width of what will be served, against the width search results show.
- **Save changes** (in the screen header, or Cmd/Ctrl+S) saves only the pages you changed. Each page is saved as you, with your permissions and a revision note (for entries), just as if you'd saved it from its edit page. Only what a page needs to be saved is validated, so an unrelated required field that's empty doesn't block it.
- **Reset selected to defaults** clears the SEO title and description of the pages you tick.
- **With any issue** lists every page with one of those title or description issues.
- Pages you can view but not edit, and pages whose field layout has no SEO field, are listed read-only with the reason. Pages you can't view aren't listed, exported or imported; the screen says how many it left out.

**Export CSV** downloads every page that matches the filters (up to 20,000), with its ID, site, URL, page title, SEO title and description, and what's served now. Edit the **seo title** and **seo description** columns in a spreadsheet and bring the file back with **Import CSV**. Rows are matched by ID; the other columns are ignored. An empty cell clears the value; a column left out of the file is left alone on every page. The preview shows each change before and after, and why any row is skipped (an unknown ID, a page you can't edit, a row for another site). More than 50 changes are saved in the background.

The editor lists the pages LiveHand SEO has tags for: live pages with a URL. It only changes the SEO field's title and description; the rest of the field, and every other field, are left as they are.

## Pages without an entry

Some pages have no entry: a template makes them at an address of their own, like the list of your articles at `/blog`. They get the site's tags, with their main heading in the title. Under **LiveHand SEO → Pages without an entry** you say which of them people should find in search, and what each is called there.

- **New**: when somebody opens such a page, it's listed here. **Add** the ones that belong in search. **Ignore** the others, like a cart or a thank-you page.
- **Added**: these are in the sitemap, the SEO checks, [the Doctor](#the-doctor) and the breadcrumbs of the pages below them (Home › Blog › Post). Each has what an entry has in its SEO field, with the same previews: title, description, social image, canonical URL, and whether search engines may show it. **Name** is what it's called in its title and in breadcrumbs. Leave it blank to use the page's main heading.
- **Ignored**: the plugin doesn't ask about these again. What you entered is kept.
- **Add a page** adds one by its address, before anybody has opened it.

Good to know:

- **The template wins.** If it sets a title, a description or another value itself, with [`seo.set()`](#setting-tags-from-a-template) or a tag of its own, the page keeps that. The screen says which values those are.
- **Not everything is listed as new**: not the pages a template or a [robots header rule](#robots-headers) hides from search engines, addresses with a query string, page 2 of a list, or addresses with a space, a percent sign or something like an order number in them. An address can also have a part that changes, like the month of a calendar. So the plugin lists ten new pages of one template at most. Add more by their address.
- If an entry has the same address, visitors get the entry. The list tells you, and also when a page no longer seems to exist.
- They're content, not project config, so people with the **Edit pages without an entry** permission can change them on the live site.
- What the plugin needs for such a page is cached, so most views take no database query for it.

## The Doctor

The [SEO checks](#seo-checks) look at what the plugin outputs. **LiveHand SEO → Doctor** checks what the site actually serves: it fetches the live pages over HTTP, the way a crawler does, and compares them with what the plugin outputs. That catches what no setting can show, such as a template without `{{ seo.head }}`, a static cache or CDN serving an old copy, a theme adding its own title or canonical tag, or a server rule adding `noindex`. The report starts with whether the site's own settings [keep search engines away](#when-search-engines-are-kept-away).

Per site it fetches the homepage, also if it's only a template, the most recently updated page of each section, and [pages without an entry](#pages-without-an-entry) that you added: 10 pages per site at most. It also fetches `sitemap.xml` and its first file, `llms.txt`, and the site files it has (ads.txt, app-ads.txt, security.txt, humans.txt). Per host it fetches `robots.txt` and the `http://` address of an `https://` site. Each page is checked for:

- **Loading**: errors, no answer, redirect loops, and the page's own address redirecting (often a base URL with the wrong scheme or `www`).
- **The plugin's tags**: none of them in the page (broken), some different (an old cached copy, or the template's own), a second `<title>`, or a second canonical, description, robots or Open Graph tag with a different value.
- **Hidden from search engines**: `noindex` in an `X-Robots-Tag` header or a robots meta tag the plugin didn't output.
- **Speed**: more than 0.8 s to the first byte, measured from the server itself (web.dev's guidance).
- **Main heading**: no `<h1>` with text (or an image) in the page. Google recommends headings but doesn't require them, so it's a suggestion. More than one `<h1>` is fine and isn't flagged.
- **Images in the template**: `<img>` tags with no `alt` attribute at all. `alt=""` (decorative), hidden images and tracking pixels aren't counted.
- **Broken links**: links from the checked pages to the site's own addresses that end in a 404, 410, a server error, no answer or a redirect loop. Up to 150 links per site are checked, the ones most pages link to first; pages the Doctor already fetched aren't fetched twice. Links to other sites aren't checked.

It also follows the site's redirects (exact ones, up to 30 per site, the most used first) from their old address to wherever they finally lead, other sites included, and reports those that end in an error, no answer or a loop. On the **Redirects** screen those are marked **Ends in an error**, with where they ended, until the redirect is changed. Other sites are only requested at addresses on the public internet: a redirect to `localhost`, a private network or a cloud metadata address isn't followed (or reported). For other sites the Doctor connects directly to the checked address, allows ten seconds and reads up to 64 KiB. It skips those checks when a proxy is configured in Craft, Guzzle or the environment.

`robots.txt` must load (Google stops crawling a site whose robots.txt returns a server error) and be the plugin's, not a file in the web root or a cached copy. Sitemaps must load, be valid UTF-8 XML, and be the plugin's. `llms.txt` must load and be the plugin's too; few AI tools read it, so a problem with it is never marked broken. Each site file must load and be the one entered under **Site files**, not a file in the web root or a cached copy. Then the file actually served is read: a `security.txt` past its `Expires` date, or without one, is a problem, and one that expires within 30 days is flagged too; so are `ads.txt` and `app-ads.txt` lines ad buyers would skip. These files aren't about search, so they're never marked broken. A site on `http://` is flagged, and so is an `https://` site whose `http://` address serves the page instead of redirecting.

Each URL gets a light (**OK**, **Problem**, **Broken**), and each finding says why it matters and links its source, as the SEO checks do. Click **Run the Doctor** to run it in the queue; the screen updates when it's done. The last 10 reports are kept. If you copy the database to another server, its reports go along. They aren't shown there as that copy's own, and a new check is due.

When the latest check finds something broken, the **LiveHand SEO** item in the main nav has a dot, on every screen of the control panel, and its **Doctor** link shows how many URLs are broken. Everyone who can view SEO issues sees this. The **Doctor** dashboard widget shows the latest result, with what's broken first.

It runs once a day by itself: when the latest report is more than a day old, Craft's scheduler queues a check (at most one attempt an hour). Where the scheduler isn't running, a check is queued when someone uses the control panel. Turn off **Run the Doctor every day** in the plugin settings (or set `doctorDaily` to `false` in `config/craft/livehand-seo.php`) if cron runs the command instead, or if the server can't reach its own address.

From the command line, or nightly from cron:

```sh
php craft livehand-seo/doctor                       # every site; exits 1 when something is broken, 78 when a site couldn't be checked
php craft livehand-seo/doctor --site=de --pages=20
```

When checking pages, the Doctor only requests the sites' own addresses (their scheme, host and port, in `http` and `https`), checked again at every redirect. A page redirecting to another host is reported, not followed. Its own requests aren't logged as 404s or counted as redirect use. Requests carry no cookies, time out after 20 seconds, and use Craft's Guzzle settings (`config/craft/guzzle.php`), so a proxy applies. The server must be able to reach its own public address.

## Redirects

When a page's URL changes, because of a new slug, a move in a structure or a parent page's new slug, its old address redirects to it. These automatic redirects follow the page, so moving it again doesn't create a chain. Renaming a page that isn't published yet makes no redirect, since nobody knows its old address. While the page is disabled or in the trash, and after it's gone for good, its old addresses return 404, unless you redirect the page's own address (for example from the 404 log after deleting it): then the old addresses follow that redirect too, in one hop. Restoring the page sends them back to it.

Under **LiveHand SEO → Redirects** you can add redirects by hand (301, 302, 307, 308, or 410 for removed pages), for one site or all sites, and see how often each is used. In a chain, every redirect counts as used. Tick several to delete them at once. A destination can be a path on the site or a full URL. A full URL of the site itself is followed like a path. Loops are rejected. Redirects are content, not project config, so editors with the **Manage redirects** permission can change them on the live site.

Redirects only apply to addresses no page answers. They're looked up when Craft is about to show a 404, so pages that exist never pay for them, and a page always wins over a redirect. Chains are served as a single redirect to the final address, and the visitor's query string is kept. An address in an old encoding, such as `/caf%E9`, is first sent to the same one in UTF-8 (`/caf%C3%A9`), and a redirect from there works like any other. To use another redirect plugin instead, turn off **Redirects** in the plugin settings.

**Craft's own redirects come first.** Rules a developer sets in Craft's `config/craft/redirects.php` always win: when one answers an address, this plugin stands aside. The Redirects screen lists them read-only under **Craft's own redirects**, and marks any redirect of ours they hide as **Not used**. Craft itself doesn't redirect a page whose URL changes; the plugin's automatic redirects do that. Redirects set at the hosting level (Craft Cloud's `craft-cloud.yaml`, web server rules) run before Craft sees the request at all.

### Pattern redirects

One redirect can cover many old addresses. On the redirect form, set **Match**:

- **Exact address** (the default): one address, like `blog/old-post`.
- **Wildcard**: each `*` stands for any part of the address, slashes included. To carry that part over, put `*` in the new address too (or `$1` for the first `*`, `$2` for the second).

  | Old address | New address | Example |
  |---|---|---|
  | `/old-blog/*` | `/blog/*` | `/old-blog/2019/My-Post` → `/blog/2019/My-Post` |
  | `/shop/*/item-*` | `/products/$2?category=$1` | `/shop/shoes/item-42` → `/products/42?category=shoes` |

- **Regular expression**: for developers. A PHP (PCRE) regular expression, without delimiters, tested against the address with a leading slash and without the query string, like `/news/2019/my-post`. Start with `^` and end with `$` to match the whole address; without them it matches anywhere in it. Put captured parts in the new address as `$1`, `$2`… or `${name}`. Example: `^/news/(\d{4})/(.+)$` with `/blog/$2` sends `/news/2019/my-post` to `/blog/my-post`.

Things to know:

- **Case.** Upper and lower case are treated the same when matching, but captured parts keep the case they were requested in, so `/GO/AbC123` with `^/go/(.+)$` → `https://shop.example.com/item/$1` reaches `…/item/AbC123`.
- **Order.** Patterns are only tried when no exact redirect matches, and pages always win over both. Among patterns, the site's own come before those for all sites, then the highest **Priority**, then the oldest. Leave Priority at 0 unless two patterns overlap.
- **Safety.** Captured parts are URL-encoded before they go into the new address, and the domain stays the one you entered, so a request can't change which domain a redirect leads to. Only a subdomain can come from the old address, as in `https://$1.example.com/`. Do that only with a domain of your own: on a shared one, such as `github.io`, anybody can get a subdomain. Matching is capped, so a slow expression can't stall a request, and patterns are only looked up when Craft is about to show a 404.
- **Checks before saving.** The form rejects invalid expressions, patterns that would catch every address (`/*`, `^/(.*)$`), expressions that take too long (nested repeats like `(a+)+`), `$n` references to parts the pattern doesn't capture, new addresses without a fixed domain (`https://$1/`), and new addresses that would match the pattern again (which would loop).
- **Test an address.** Below the form, type an address and press **Test** to see where the redirect would send it, using the values in the form. Nothing is saved.
- Saving a pattern removes the addresses it now answers from the 404 log.

### Redirects in context

Each page's edit screen has a **Redirects to this page** box in the sidebar. It lists the old addresses that lead to the page (automatic redirects and redirects to its address or full URL), links to all of them, and has **Add a redirect to this page**, which comes back to the page after saving. If a redirect exists *from* the page's own address, the box says so: it's never used while the page is live there.

When a page is deleted, on every site or only on one, its addresses there go into the 404 log straight away, labelled with the page's title, so you can redirect them before anyone follows an old link. Addresses that a redirect already answers are left out. Restoring the page removes them again.

### 404 log

**LiveHand SEO → 404s** lists the addresses on your site that ended in "Page not found", most requested first. For each one it shows the last page that linked to it, how many requests came from crawlers (and which one last), and up to three pages it could redirect to: the same address written differently (`/About_Us.html` → `about-us`), a page with the same name in another place, a similar name (a typo), or the page above it (`/blog/old-post` → `blog`). **Redirect…** opens a new redirect filled in with the address and the best suggestion. An address leaves the list as soon as a redirect or a page answers there; **Mark as gone (410)**, in each row's menu, answers it with 410 Gone, for pages removed on purpose. **Ignore** hides one you don't want to fix, while it keeps being counted. Tick several rows to mark them as gone, ignore them or remove them at once; the list keeps your place after each action.

Only requests that really end in a 404 are logged, and not links followed from the control panel. Addresses answered by a redirect, by `config/craft/redirects.php`, by another plugin, or with a 410 aren't, and neither are requests from vulnerability scanners (`/wp-login.php`, `/.env`, database dumps) unless you turn **Ignore vulnerability scanners** off. Pages that exist never pay for the log: it's written once per 404, never on a normal page view.

What's stored, per address and site: the address, the number of requests (and how many were crawlers), the first and last request, the last referring page without its query string, and the last crawler's name. No IP addresses, no user agents, no cookies. Addresses no one requests for 90 days are forgotten (**Forget 404s after** in the settings), and at most 10,000 are kept (`notFoundMaxRows` in `config/craft/livehand-seo.php`); cleanup runs with Craft's garbage collection. Turn the log off with **Log 404s**.

A chart above the list shows how many requests ended in "not found" each day over the last 30 days (hover a day for its count and how many were crawlers), for the site chosen or all sites. It counts every 404, even when the log is full; only the number per site and day is kept, for 90 days. **Export CSV** downloads the list as shown (one site or all, to fix or ignored), with each address's site, requests, crawler requests, last crawler, first and last request, last referrer and whether it's ignored.

### Importing and exporting

**Import** on the Redirects screen reads redirects from Retour's table, from SEO by Ether's table, from four other redirect plugins (see below), from Craft's `config/craft/redirects.php`, or from a CSV file: this plugin's own export, Retour's CSV export, or a plain file with the old address, the new address and an optional status code on each line. Each import shows a preview first, including everything it skips and why (loops, unsafe destinations, addresses not on any site, patterns that fail the checks above). Addresses that already have a redirect keep it, so running an import twice is safe. Retour's hit counts come along, and its short links follow their entry. Retour's regular-expression redirects and `config/craft/redirects.php` rules with `<tokens>` become regular-expression redirects. Those match the full path from the domain (`/de/alt/…`), while ours match the address within each site (`/alt/…`), so the import works out exactly where each one applies, site by site:

- **Sites at the root of their domain** get the expression unchanged, unless it can only match another site's addresses (on a domain with a site at `/de/`, `^/de/…` belongs to that site).
- **Sites with a base path** like `/de/` get it with the base path taken off when it spells that out (`^/de/alt/(.*)$` → `^/alt/(.*)$`). They don't get one that can't match there (`^/blog/…`, `^/(\d{4})/…`). An expression without `^` stays as it is when no match could overlap `/de/`.
- **Anything else isn't guessed.** When an expression may or may not match a site's addresses and can't be rewritten exactly for that site (`^/(.*)\.html$` on a site under `/de/`), the preview lists it as skipped for that site, with the reason, and imports it everywhere it does apply. Add it to that site by hand if it should work there.

New addresses are placed the same way: `/blog/$1` from the site under `/de/` is the blog at the domain's root, as it was in Retour. Retour rules that match the full URL, domain included, are skipped. So are old addresses with a query string (`/index.php?id=12`): redirects match the path only, so it would catch every address with that path. Add a redirect for the path by hand if that's what you want. The CSV export includes each redirect's match type.

SEO by Ether matched each address against the full path from the domain, and treated every address as a case-insensitive regular expression. The import keeps plain addresses as exact redirects, in the site Ether matched them in. It turns addresses with pattern characters into regular-expression redirects. A redirect for one site whose address isn't under that site's URL is skipped, because Ether never matched it.

**Other redirect plugins.** The import also reads the redirects of Redirect Manager by Dolphiq, Redirects by Venveo, Sprout Redirects and Redirects by Recranet, as each of them would use them:

- **Redirect Manager (Dolphiq):** exact and prefix redirects, `<name>` patterns and `*` wildcards, and regular expressions, in the site each is switched on for. Its addresses are full paths from the domain and its destinations are within the site, as Dolphiq treats them.
- **Redirects (Venveo):** static and dynamic redirects, with `$1` in destinations filled in, and redirects to an entry, which keep following it. A dynamic pattern that matches only part of an address made Venveo build a broken address; imported, it goes to the destination.
- **Sprout Redirects:** exact and regular-expression redirects, with their hit counts. The 404s Sprout logs as redirects are left out.
- **Redirects (Recranet):** exact and regular-expression redirects, for one site or all sites.

Their regular expressions that rewrite the address (`old-(\d+)` → `new-$1` turns `blog/old-5` into `blog/new-5`) are converted so each address goes exactly where it went before. Redirects outside their start and end dates come in switched off. Ones that depend on the query string (`?…`) are listed in the preview instead. Dolphiq, Venveo and Sprout match addresses with case, and this plugin doesn't, so imported redirects also catch an address written in other capitals.

After importing from any of these plugins, uninstall it: both plugins answer 404s. The Redirects screen says so while one is still installed. Rules imported from `config/craft/redirects.php` only take over once they're removed from the file, because Craft's own rules always win.

From the command line:

```sh
php craft livehand-seo/redirects/import retour --dry-run   # or: ether, dolphiq, venveo, sprout, recranet, config, or a path to a CSV file
php craft livehand-seo/redirects/export > redirects.csv
php craft livehand-seo/redirects/check                     # exits 1 on broken redirects
```

### Redirect checks

The Redirects screen checks every enabled redirect by following it the way a visitor would, and sums up what it finds, most serious first:

- **Broken:** a **loop**, or **too many steps** (more than 10): visitors get "Page not found".
- **Problem:** it **leads nowhere** (an address on the site that no page, route, template or file answers), its **page isn't live** (an automatic redirect to a disabled or deleted page), it's **hidden by a page** at its old address and never used (unless that page has an expiry date), or (for a pattern) its new address has **no fixed domain**, so it isn't used, or it's **overlapped by another pattern** that's tried first.
- **Could be better:** a **chain** (it leads to another redirect, unless a later one is automatic or temporary and can still change), a **full URL to this site** (breaks if the domain changes), or a redirect that's been **temporary for months**.
- **Note:** **unused for a year**. In headless mode, or while a GraphQL schema can query redirects, the plugin can't count every use, so it leaves this out.

**Redirects for all sites** are followed on each site, because each has its own pages. An issue is listed only if every site that uses the redirect has it, except a loop or too many steps, where one site is enough. A redirect is hidden by a page only if a page answers its old address on every site.

**Pattern redirects** are checked from one address they match, made up from the pattern (`/old-blog/*` is tested with `/old-blog/example`), and the list shows that address next to the issue. A pattern with a fixed new address (`/old-shop/*` → `/shop`) gets every check an exact redirect gets. One that builds the new address from the old one (`/blog/*`) is checked for loops and chains, but not for leading nowhere, since the made-up address has no real page. **Overlapped by another pattern** means a pattern tried first answers that address: typically an older, more general one (`/blog/*` before `/blog/2019/*`). Give the more specific one a higher priority.

Click an issue to list those redirects. Where the fix is clear, each row has a one-click fix: point the redirect straight at the end of the chain, use a path instead of the full URL, make it permanent, or delete one that's never used. The others need a person to choose. Chains, full URLs, temporary redirects and redirects hidden by a page can also be fixed all at once. A fix checks the redirect again first, so it never acts on a stale result. Results are cached for an hour and refreshed whenever a redirect or a page changes; **Check again** runs them now.

"Leads nowhere" knows about pages, files in the web root, public templates, the routes in `routes/web.php` and Settings → Routes, and this plugin's own URLs. A route another plugin adds only on front-end requests can't be seen from the control panel, so a redirect to it may be listed as leading nowhere.

From the command line, `php craft livehand-seo/redirects/check` lists the issues and exits with 1 when a redirect is broken or has a problem, for a deploy or CI step.

## Crawlers and AI

The plugin serves `/robots.txt`. Under **LiveHand SEO → Crawlers & AI**, choose which AI crawlers may read the site:

- **AI search**: indexing for answers in ChatGPT, Claude, Perplexity and others.
- **AI assistants opening a page**: fetches made when a person asks an AI about a page.
- **AI training**: collecting content to train models.

Presets cover the common choices, and you can add your own rules; rules before any `User-agent` line are for every crawler. Search engines are always allowed. robots.txt lists the sitemap of every site on the same host. The screen also shows what each known crawler actually gets, and warns when a `robots.txt` file in the web root is served instead.

With **AI training** off, robots.txt names every training crawler on the list, and has the shared line against AI training that Anthropic, Google, Microsoft and OpenAI announced in October 2026:

```
User-agent: __usage_ai-training
Disallow: /
```

It's for every AI company that follows it, also those whose training crawler has no name of its own, such as Microsoft. It's only about how your content is used: it doesn't block crawlers, and changes nothing for search.

One of the names, Google's `Google-Extended`, also covers the answers in the Gemini app, so with AI training off the app doesn't use your content there either. Google Search stays the same, AI Overviews and AI Mode included.

Outside production, robots.txt blocks every crawler and every page is `noindex` (**Block search engines outside production** in the plugin settings). Production is an `APP_ENV` of `production`, `prod` or `live`; set `productionEnvironments` in `config/craft/livehand-seo.php` for other names. With no `APP_ENV` set, the site counts as production, so set one on staging sites (`APP_ENV=staging`). If your site already has its own robots.txt, turn off **robots.txt** in the plugin settings.

### When search engines are kept away

A site can be hidden from search engines by a single setting, often one that was meant for the test copy. If the site's own settings do that, the **Overview**, the **Doctor** and **Crawlers & AI** say so first, with each cause and how to change it:

- The environment isn't production, so every page is `noindex` and robots.txt blocks every crawler.
- Craft's own `disallowRobots` setting is on (`CRAFT_DISALLOW_ROBOTS`). It adds `noindex` to everything the site sends.
- The [robots headers](#robots-headers) hide the home page.
- **Hide from search engines** is on in the SEO defaults of a site.
- robots.txt keeps Google or Bing from the home page, by rules you added or by a file in the web root.

On the public site this counts as **Broken**. On a test copy it's as it should be, so it's only a note, with what the public site needs. It's also only a note if just some of the sites are hidden, or if only Bing is kept away.

The plugin can't see in the settings what a web server, CDN or firewall does. The Doctor finds that, because it fetches the pages.

### When another robots.txt is served

Web servers serve a file before they ask Craft, so a `robots.txt` in the web root replaces the plugin's. New Craft 6 projects have one, `public/robots.txt`, that allows everything. Delete it.

On nginx, also look for a `location = /robots.txt` block in the site's configuration. Laravel's recommended setup has one. Without the file, it serves the plugin's rules with the status 404, and crawlers then act as if there were none. Add `try_files` to the block:

```nginx
location = /robots.txt { try_files $uri /index.php?$query_string; access_log off; log_not_found off; }
```

The Doctor finds both.

### How well the AI features are backed

AI search is new and changes fast, and some of what the plugin offers for it is a bet on where it's going. Each AI feature's screen says how well it's backed, and this table is reviewed before each release (last reviewed 2026-12-30). Features move between levels, or are removed, as the evidence changes.

| Feature | Evidence | Why |
|---|---|---|
| Rules for AI crawlers (robots.txt) | Documented | AI companies publish their crawlers' names and say they follow robots.txt. |
| Shared line against AI training (robots.txt) | Documented | Anthropic follows it. Microsoft starts on 1 February 2027, and Google and OpenAI have said they will follow it too. |
| Real and fake search engine crawlers | Documented | Google, Bing and Apple document checking their crawlers by reverse DNS. |
| Markdown versions of pages (off by default) | Emerging | Some AI coding agents ask for them; AI search and assistants haven't said they use them. |
| llms.txt, and llms-full.txt (off by default) | Experimental | A proposed standard. No major AI product has said it reads it, and most sites see few or no requests for it. |
| Content-Signal line | Experimental | A proposed robots.txt line. Following it is voluntary, and no major AI company has said it does. |

- **Documented:** the companies say they use it.
- **Emerging:** some tools use it; the big AI products haven't said so.
- **Experimental:** proposed, with little or no sign it's used yet. It's cheap to offer, so it stays while that may change.

The llms.txt screen and the plugin settings show how often known crawlers asked for llms.txt and Markdown versions in the last 30 days (with **AI traffic** on), so you can see whether they're used on your site.

Structured data isn't on the list: Google says AI features need no special markup, so the plugin describes pages for search results, not as an AI boost.

### Robots headers

robots.txt stops crawling, but it can't keep an address out of search results: a blocked page can still be listed if other sites link to it. To do that, send an `X-Robots-Tag` header. Under **LiveHand SEO → Crawlers & AI → Robots headers**, add a rule per path:

- **Path**: matched from the start of the address, as in robots.txt. `*` matches anything and a final `$` ends the match, so `/search` covers `/search?q=shoes`, `/tag/*` covers every tag page and `/*.pdf$` every PDF. The query string is part of the address, so `/*.pdf$` doesn't match `/report.pdf?download=1`. Type paths as they read (`/café/*`); encoded requests (`/caf%C3%A9/menu`) match too.
- **Directives**: `noindex`, `nofollow`, `none`, `nosnippet`, `noarchive`, `noimageindex` or `notranslate`, separated by commas.
- **Crawler** (optional): a crawler's token, like `googlebot`, to send `googlebot: noindex` instead of `noindex`.

Every matching rule sends its own header with every response Craft sends, 404s included. Rules for every crawler also go into matching pages' robots meta tag, so a `noindex` page leaves the sitemap and hreflang links, and the Doctor and checks agree with what's served.

Files the web server sends without Craft (PDFs and images in the web root, or anything on a CDN) don't get the header from Craft. The screen shows nginx and Apache lines that send the same headers; add them to the server's configuration. Apache's lines leave out rules with a query string (`?`), which Apache can't match there. A full-page cache (a static file or a CDN) only keeps the header if it stores headers too.

The rules are project config, so change them where admin changes are allowed, then deploy. At most 100 rules.

## llms.txt

The plugin serves `/llms.txt` for each site, at the site's own address (`/llms.txt`, `/de/llms.txt`): a Markdown file in the [llms.txt format](https://llmstxt.org/) that tells AI tools what the site is and points them to its main pages. Few AI tools read it so far, and search engines don't use it, so it's a small extra, not a ranking factor.

The file is built from the site's pages: the site name as its title, a summary (by default the home page's description), and a section per part of the site (sections, all singles together), listing each page's title, URL and description. Only pages the sitemap lists are included, and the file updates as pages change. Under **LiveHand SEO → llms.txt** you can, per site:

- write the summary, and add more about the site in Markdown;
- choose which sections are listed and in what order, rename them, describe them, and set how many pages each lists (25 by default) and in what order (the structure's order or newest first, or by title);
- add links of your own in a last section, such as documentation or pages on other sites;
- or write the whole file by hand. It starts from the built file, and the screen points out what doesn't follow the format.

The settings are project config, so change them where admin changes are allowed, then deploy. The file is sent with `X-Robots-Tag: noindex`, so it doesn't show up in search results. If the site already has its own llms.txt, turn off **llms.txt** in the plugin settings; the screen warns when an `llms.txt` file in the web root is served instead, and the Doctor checks what's actually served.

llms.txt lists pages by title and description. Their full text is a separate choice: see [Full text for AI tools](#full-text-for-ai-tools).

## Full text for AI tools

Two outputs give AI tools whole pages as text. Both are **off** until you turn them on in the plugin settings:

- **Markdown versions of pages**: each page at its address plus `.md`.
- **llms-full.txt**: the pages llms.txt lists, in full, in one file per site.

**Anyone with the address can read this text.** It's made from fields, not by rendering your templates, so a login check or a `{% if currentUser %}` in a template doesn't hide anything here. That's why turning an output on publishes nothing by itself: you also choose the fields.

### Choose the fields

Under **LiveHand SEO → llms.txt → Full text for AI tools** (`livehand/seo/full-text`), tick the fields to publish for each entry type:

- A choice follows that copy of the field in the layout, even when you rename it. A second copy, or a new field with the old handle, needs its own tick. Removing the last chosen field stops publication for that type.
- A type of page with nothing ticked isn't published.
- Blocks (Matrix entry types and Content Blocks) have their own lists, used where the field that holds them is ticked too. A block with nothing ticked is left out, its title included.
- User, address and SEO fields are never published, so they aren't listed.
- The page's title and SEO description always go with its text. If a description is built from a field (`{entry.summary}`), that text is in it. A chosen field that links to other entries can also include their titles.

**Preview** shows exactly what a page would publish with the fields ticked on the screen, before you save: the newest page of a type, or any page by its address. Look through it for members-only text and internal notes before turning an output on.

The choices are project config, so change them where admin changes are allowed, then deploy. An import matches fields by handle on the destination site. Review the fields listed for each type before importing. Types missing from the file keep their choices. Removing a field takes effect at once, including in text cached by the plugin. A static cache or CDN in front of the site keeps its copy until it expires or you clear it.

### What's never published

Whatever you tick, these pages have no Markdown version and aren't in llms-full.txt:

- pages that aren't live, or that Craft doesn't render with a template;
- pages hidden from search engines;
- paywalled pages (see **Paywalled content** under Structured data);
- pages whose SEO defaults set **No Markdown version**. Use it for types of pages only some visitors may see.

### llms-full.txt

`/llms-full.txt` (and `/de/llms-full.txt`) has llms.txt's title and summary, then each page llms.txt lists with the address it came from. It needs llms.txt turned on and follows its section settings. The file is put together from the pages' stored text each time it's requested, so an edit shows as soon as the page is published, and a page you take down is gone at once. After you change the fields, a noindex default or a robots header rule, neither output uses text made under the old rules. Until the pages have been made again in the background, `/llms-full.txt` answers 503 (try again later), not an empty file. It does the same if the plugin can't check permission to publish.

Writing a site’s llms.txt by hand makes its `/llms-full.txt` return 404. Other sites and individual Markdown pages keep their settings. Switch back to the built file to restore that site’s full file if enabled.

### Markdown versions of pages

With **Markdown versions of pages** on, each page is also served as Markdown at its address plus `.md` (`/blog/hello-world.md`; `/index.html.md` for the home page, and `/about/index.html.md` for an address ending in `/`), for AI tools that read Markdown more easily than HTML. Menus, footers and scripts never get in:

- the title, then the SEO description (unless the content already starts with it);
- each ticked field in the field layout's order: rich text (CKEditor) as Markdown with headings, links, lists, quotes, code and tables; plain text as paragraphs; Matrix blocks and Content Blocks in order, each with its own ticked fields; images with their alt text; related entries and files as links; dropdowns, dates, numbers, links and tables with the field's name.

Pages link to their version with `<link rel="alternate" type="text/markdown">`. At a `.md` address, the Markdown is sent with `X-Robots-Tag: noindex` and a `Link: <…>; rel="canonical"` header pointing at the page, so it doesn't compete with the page in search results. `.md` addresses are answered only where Craft would otherwise show a 404, so a page, route or template of the site's own is never hidden. The Markdown is stored with the page's tags and changes when they do, also when the text comes from another entry, such as a related entry's title. A repeat request for an unchanged page gets a 304.

Turn on **Also at the page's own address** in the plugin settings to answer requests for the page itself that prefer Markdown (`Accept: text/markdown`) with its Markdown version, without the `noindex` header. Pages are then sent with `Vary: Accept`. Only do this if your static cache and CDN keep responses apart by that header: one that doesn't could cache the Markdown and show it to visitors. Caches that do keep them apart store each page twice (and once more for every other Accept value browsers send), so expect a lower cache hit rate. If your cache always serves HTML, use the `.md` addresses instead.

## AI traffic

**LiveHand SEO → AI traffic** shows how AI tools use the site, for the last 7 or 30 days against the period before, per site or for all sites:

- **Crawlers**, grouped like on Crawlers & AI (AI search, AI assistants opening a page for someone, AI training) with search engines for comparison: how many requests each made, for what (pages, Markdown versions, llms.txt, robots.txt, sitemaps), how many ended in an error, when it last came and to which address, and whether your robots.txt allows it. A crawler your robots.txt blocks that still asks for pages is pointed out.
- **Visits from AI assistants**: people who came from ChatGPT, Perplexity, Claude, Gemini, Copilot, DeepSeek, Grok, Meta AI, Mistral and others, by assistant, and the pages they landed on. A visit counts when the assistant's address is the referrer or the link is tagged with it (`utm_source=chatgpt.com`, which ChatGPT adds). Many assistant apps send neither, so the real number is higher.
- Requests per day for both, as charts.

Crawlers are recognized by the name in their user agent, from the same list as Crawlers & AI. Bots that aren't on the list aren't counted. User agents can be faked, so read most of these as trends. The search engines that publish how to check their crawlers are checked, as below.

### When AI search crawlers stay away

A firewall or CDN can turn AI crawlers away before they reach the site, whatever robots.txt says. Cloudflare has settings for that, for example. Nothing on the site can see it, but there's a sign: Google comes by, and no AI search crawler does.

If it's been like that for 30 days, and robots.txt lets them in, the AI traffic screen says so, with where to look. It's a hint, not an issue: a cache in front of the site may have answered them, or they haven't found the site yet. The overview has it among the crawlers and under [Get found](#get-found).

### Real and fake search engine crawlers

Scrapers and SEO tools often call themselves Googlebot to get past rules meant for others. Requests claiming to be **Googlebot**, **Bingbot** or **Applebot** are checked the way Google, Microsoft and Apple describe. The address must reverse-resolve to a name in the operator's domain (`googlebot.com` or `google.com`; `search.msn.com`; `applebot.apple.com`), and that name must resolve back to the same address. A PTR record alone isn't enough, since anyone can point their own address's PTR at `googlebot.com`. Google also lists `googleusercontent.com` for some of its fetchers, but any Google Cloud customer's server resolves there too, so it doesn't count as proof.

- **Fake crawlers** lists the requests that failed, by the crawler they claimed to be, with the last address they asked for. They're left out of the counts and charts above.
- The search engines' table gets a **Checked** column: how many requests were verified, and how many were fakes. Crawlers whose operator publishes no domains to check (DuckDuckBot, and every AI crawler) say "Can't be checked".

Pages never wait for DNS. The first request from a new address is set aside, and a background job does the lookups and adds the requests set aside to the counts, so they show up once the queue runs. A verified verdict stands for a week, any other verdict for a day. If DNS fails, the queue tries up to three times in all, then counts those visits as unchecked. Once about 500 addresses are waiting, new ones count as unchecked.

**Addresses.** The plugin clears each crawler address once checked and keeps a keyed hash (HMAC) with the verdict. It cleans up leftovers regularly on crawler and control panel requests and during Craft’s garbage collection. Disabling the plugin clears pending addresses and counts those requests as unchecked.

**Behind a proxy or CDN**, the address Craft sees depends on the proxies it trusts, which you set with [`trustProxies`](https://laravel.com/docs/13.x/requests#configuring-trusted-proxies) in `bootstrap/app.php`:

- If Craft doesn't trust the proxy, every request seems to come from the proxy, and real crawlers look fake. That's the default on most servers.
- If it trusts every address (`0.0.0.0/0`), it believes a forwarded address from anyone, so a fake crawler could claim Google's address in a header and pass the check.

The Doctor warns about either case when it sees one. Trust only your proxy's or CDN's addresses. `at: '*'` trusts whichever server connects to yours, so use it only if nothing but the proxy can.

Turn checking off with **Check search engine crawlers** in the plugin settings; requests are then counted as before, unchecked.

The plugin counts crawler requests and referred visits after sending the response. Checking a new crawler address can take extra database writes. Other visits add nothing to these counts. Requests a static cache or CDN answers, and files the web server serves directly, never reach Craft, so they aren't counted. What's stored, per site and day: each crawler's request count by kind and status class (2xx, 3xx, 4xx, 5xx) with the last address it asked for, and each assistant's visit count per landing page (without its query string). The daily counts contain no IP addresses, user agents, cookies or referring URLs. Counts are kept for 90 days; cleanup runs with Craft's garbage collection. Turn counting off with **Count AI traffic** in the plugin settings.

**Export CSV** downloads the daily counts for the site and period shown (**Export all 90 days** for everything kept), for spreadsheets and client reports. Each row is one day, site and crawler or assistant, with these columns:

| Column | Crawlers | AI assistants |
|---|---|---|
| `date`, `site` | The day (site time zone) and the site's handle | The same |
| `type` | `crawler` | `referral` |
| `name`, `operator` | The crawler's user-agent name and who runs it, e.g. `GPTBot`, `OpenAI` | The assistant, e.g. `ChatGPT` |
| `purpose` | `AI search`, `AI assistant`, `AI training` or `search engine` | `visit` |
| `requested` | `page`, `markdown`, `llms`, `robots` or `sitemap` | The landing page, e.g. `/blog/hello` |
| `status` | `2xx`, `3xx`, `4xx` or `5xx` | |
| `checked` | `verified`, `fake`, `not checked` (not yet, or checking is off) or `can’t be checked` | |
| `count` | Requests | Visits |

The values are the same English words whatever the control panel's language, so formulas and pivot tables keep working.

## Site files

**LiveHand SEO → Site files** serves plain-text files that services look for at the root of a domain, per site:

- `/ads.txt` lists the ad systems allowed to sell ad space on the site ([IAB ads.txt](https://iabtechlab.com/ads-txt/)), and `/app-ads.txt` the same for ads in your mobile apps. Paste the lines your ad networks give you. The screen points out lines ad buyers would skip: missing fields, a relationship other than DIRECT or RESELLER, a domain that isn't one, unknown variables and duplicates.
- `/.well-known/security.txt` tells people who find a vulnerability how to report it ([RFC 9116](https://www.rfc-editor.org/rfc/rfc9116)). Fill in the contacts (an email address, a https:// page or a tel: number), when it expires, and optionally a policy, encryption key, acknowledgments page, security jobs and preferred languages. It's written in the standard's format with a `Canonical` line, and `/security.txt` redirects there. A contact and a future expiry are required. The screen warns 30 days before it expires, says when it has (so does the Doctor, which runs daily), and advises an expiry less than a year away so the details get checked.
- `/humans.txt` credits the people who made the site, in any form ([humanstxt.org](https://humanstxt.org/)).

A file is served only once it has content, as `text/plain`, and only for sites at the root of their domain (`https://example.com/`, not `https://example.com/de/`), since that's the only place these files are looked for. On a site without the file, the plugin doesn't answer its address at all, so a template of your own keeps working there. If you've added a route for one of these addresses, or for `/robots.txt`, `/sitemap.xml` or `/llms.txt`, your route always answers. The screen warns when a file of the same name in the web root is served instead, or when your templates already have one.

The files are content, stored in the database rather than project config, so they can be changed on the live site too.

## Exporting and importing settings

To start a new project from a setup you like (an agency starter kit, say) or copy one between projects, go to **SEO defaults → Export or import settings**. Admins only.

The export is a JSON file with:

- plugin settings, except the IndexNow key, which belongs to one domain;
- SEO defaults for sites and entry types;
- identities;
- crawler and robots.txt rules, and robots headers;
- llms.txt, the fields chosen for full text, custom sitemap URLs and the Google News sitemap;
- site files (ads.txt, security.txt, humans.txt).

Redirects (they have their own CSV export), the 404 log and each page's own SEO stay out.

Keep your Craft 5 settings export. A 2.x export leaves out groups for integrations you don't have installed, even if their settings are still in project config.

Project config refers to sites, entry types and the like by UIDs that differ between projects, so the file names them by handle instead: site groups by name, and images (a default social image, a logo) by their volume's handle and path. An import looks them up again. Something the other project doesn't have is skipped, and an image that isn't there is left out.

Importing shows what will change before anything is saved. What the file has for a site, an entry type or a setting replaces what's set for it; anything the file doesn't mention stays as it is. Values are checked as their screens check them, so one that isn't valid here (a field this entry type doesn't have, a custom URL on another domain) is left out, with a note. Importing changes project config, so do it where admin changes are allowed, then deploy.

From the command line:

```sh
php craft livehand-seo/settings/export starter-kit.json
php craft livehand-seo/settings/import starter-kit.json --dry-run
php craft livehand-seo/settings/import starter-kit.json
```

The import exits with 1 when something was skipped.

## Your own name in the control panel

Agencies can show their own name in place of "LiveHand SEO": in the control panel menu, breadcrumbs, screen titles and help text. Set **Name in the control panel** in the plugin settings, or put it in `config/craft/livehand-seo.php` to use the same name in every project:

```php
return [
    'cpName' => 'Acme SEO',
];
```

Everything works the same. Craft's Plugin Store, **Settings → Plugins** and licence still say LiveHand SEO. Redirects send the name in their `X-Redirect-By` header. The name is part of the plugin settings, so a settings export carries it too.

## Moving to Craft 6 with SEO data

If possible, import with LiveHand SEO on Craft 5 and check the pages before you upgrade. Make a backup first. If you have already upgraded, LiveHand SEO can read the retained SEOmatic and SEO by Ether data even when Craft lists their fields as missing. Keep the database tables, project config and field layouts until you have verified the result. Uninstalling a plugin can delete that data.

For SEOMate, keep the settings in `config/craft/seomate.php` or `config/seomate.php`. The first file takes precedence. A settings export from Craft 5 can refer to a category group. The importer looks for a section with the same handle and a single entry type. Check the preview for any groups that could not be matched.

## Moving from SEOmatic

**LiveHand SEO → SEO defaults** links to the import when SEOmatic's settings are found (admins only). Nothing is saved until you click **Run the import**: first it shows every default it will set next to the current value, the identity, the title separator, how many pages have values to bring over, and everything that won't come across exactly.

The import:

- turns SEOmatic's global settings into **site defaults** (site name, title, description, og:type, X card, robots, default image, verification codes), its section and entry-type settings into **entry-type defaults**, and converted categories into entry type defaults. Values the site default already gives are left to it. Entry-type defaults are shared by all sites, so where SEOmatic's differ between sites the primary site's are used, with a note.
- sets the **identity** of each site group (type, name, logo, address, social profiles, and for a local business its kind, opening hours, price range and map location) and the **title separator**.
- sets the **content type** of entry types SEOmatic describes as a product, event, recipe, job posting or video. SEOmatic's details for them are Twig, so map them again under SEO defaults; the import says which.
- adds the sections SEOmatic lists in a **news sitemap** to the Google News sitemap, with each site's publication name where none is set yet. LiveHand SEO has one publication name per site; when a site's sections have different ones in SEOmatic, the first is kept and the others are noted.
- adds SEOmatic's **additional sitemap URLs** and **additional sitemaps** to each site's custom URLs and other sitemaps. Change frequency and priority aren't kept, since search engines ignore them. URLs with Twig in them, or on another domain, are reported instead.
- lists the **tracking scripts** SEOmatic adds (Google tag, Tag Manager, Meta Pixel, LinkedIn, HubSpot, Pinterest, Fathom, Matomo, Plausible), with their IDs, the sites that use them, and a snippet to paste into your templates where the provider's code is short and standard. LiveHand SEO doesn't add tracking scripts, so add them before uninstalling SEOmatic. SEOmatic only adds them on live sites by default, so you may not see them locally.
- adds SEOmatic's **ads.txt**, **security.txt** and **humans.txt**, where turned on there, to LiveHand SEO → Site files, for sites at the root of their domain that don't have them yet. The site URL is filled in where SEOmatic's template asks for it. SEOmatic moves security.txt's expiry forward by itself; the import sets it to a year from now, so renew it before then. Links that aren't https:// are left out of security.txt, and files with other Twig in them (SEOmatic's default humans.txt has some) are reported for you to add by hand.
- lists the **rules you added to SEOmatic's robots.txt**. LiveHand SEO writes its own robots.txt, so add the ones you still need under LiveHand SEO → Crawlers & AI.
- adds a **LiveHand SEO** field next to SEOmatic's SEO Settings field in each field layout, and copies each page's SEOmatic values into it in the background: title (with the site name placed as SEOmatic did), description, social title and description, image, canonical URL, robots and sitemap settings. Only values SEOmatic actually used are copied: ones its field enables, and robots and sitemap values only where they differ from the defaults.

SEOmatic stores Twig. The import reads it without running it and turns entry fields, the site name, literals, `~`, `??`/`|default` and a few filters into tokens. Anything else is reported rather than guessed at. A template with logic can become a generated field (see [SEO defaults](#seo-defaults)). Values already set in LiveHand SEO fields and defaults are kept, so running the import twice is safe.

Import before uninstalling SEOmatic: uninstalling deletes its settings. The import also works with SEOmatic disabled. While SEOmatic is still installed, both plugins output SEO tags, so check a few pages after importing, then uninstall it. Import redirects from Retour separately (see [Importing and exporting](#importing-and-exporting)).

The import changes project config, so run it where admin changes are allowed, then deploy. From the command line:

```sh
php craft livehand-seo/seomatic/import --dry-run   # shows what would be imported and what won't come across exactly
php craft livehand-seo/seomatic/import
```

## Moving from SEO by Ether

**LiveHand SEO → SEO defaults** links to the import when SEO by Ether's fields or settings are found (admins only). As with SEOmatic, nothing is saved until you click **Run the import**, and the preview lists everything that won't come across exactly. The import:

- turns SEO by Ether's settings into **site defaults** (the title with its separator, description, social image and robots). Each SEO field with its own settings gives the **entry types** that use it their own defaults. Its Twig (`{title}`, `{{ siteName }}`, `{summary}`) is read the same way as SEOmatic's.
- carries over its **sitemap** choices: sections it left out are left out here too, and its custom URLs are added to each site.
- adds a **LiveHand SEO** field next to SEO by Ether's in each field layout, and copies each page's own values into it in the background: title (as SEO by Ether showed it), description, social title, description and image, robots and canonical URL. Values the defaults give anyway aren't copied. Values saved by SEO 3 come along too.

The import reports what differs:

- Social titles leave out the site name (`og:site_name` gives it).
- X shares Facebook's title, description and image.
- `twitter:site` and `fb:app_id` aren't output.
- Pages without SEO by Ether's field get the default title, where Ether gave them only the site name.
- If someone typed template code into a page's title, like `{title}` or `{{ siteName }}`, it's imported as text, the way SEO by Ether shows it since 5.0.1.
- SEO by Ether's own template reads only a field with the handle `seo`. If your templates didn't pass a field with another handle to `getSeoField()`, that field's values now show up for the first time.

While SEO by Ether is installed, use `{{ livehandSeo.head }}` instead of `{{ seo.head }}` if you place the tags yourself (see [Templates](#templates)). After importing, remove `{% hook 'seo' %}` from your layout, check a few pages, then uninstall SEO by Ether. The import also works with it disabled. Import its redirects separately (see [Importing and exporting](#importing-and-exporting)).

```sh
php craft livehand-seo/ether/import --dry-run
php craft livehand-seo/ether/import
php craft livehand-seo/redirects/import ether --dry-run
php craft livehand-seo/redirects/import ether
```

## Moving from SEOMate

SEOMate has no fields of its own. Its config (`config/craft/seomate.php`) points each tag at a list of your own fields, and the first one with a value wins. Those fields and their values stay as they are, so the import turns the config into defaults that read the same fields:

- each entry type gets its **field profile** (chosen by `profileMap` the way SEOMate chooses it, else `defaultProfile`): a title like `{entry.seoTitle ?? entry.title}`, a description, a social title and description, and the image field. Only fields the layout has are used.
- `siteName`, `sitenameSeparator`, `sitenamePosition` and `includeSitenameInTitle` become the **title**, the separator and each site's name in titles.
- `defaultMeta`'s description and image become each **site's** description and image, copied from the global set (or single) as they are now.
- `sitemapConfig` decides what's **left out of the sitemaps**, and its custom paths and other sitemaps are added to each site.

The import reports what doesn't map:

- functions, Matrix and nested-field paths, and object templates inside a list of fields;
- the X tags;
- `additionalMeta`;
- `applyRestrictions`, `outputAlternate` and a custom `metaTemplate`;
- an entry type shared by sections whose profiles differ.

**LiveHand SEO → SEO defaults** links to the import when the config file exists. It works whether or not SEOMate is installed. After importing, remove `{% hook 'seomateMeta' %}` from your layout, check a few pages, then uninstall SEOMate.

```sh
php craft livehand-seo/seomate/import --dry-run
php craft livehand-seo/seomate/import
```

## Permissions

On Craft Team and Pro, give editors what they need under Settings → Users → (a group or user) → **LiveHand SEO**. Admins have everything.

| Permission | What it opens |
|---|---|
| **Edit SEO defaults for sections and entry types** | SEO defaults, Identity and Sitemaps, and the SEO field's links to the defaults. Defaults and the identity are project config, so they can only be changed where admin changes are allowed. |
| **Manage redirects** | Redirects (with import, export and checks) and 404s, and the Redirects box on entry edit screens. Redirects are content, so they can be managed on the live site too. |
| **Manage SEO settings** | Crawlers & AI, llms.txt (with Full text for AI tools) and Site files. Crawlers & AI and llms.txt are project config, so they can only be changed where admin changes are allowed; site files can be changed anywhere. |
| **View SEO issues** | SEO issues and the Doctor (seeing its report and running it). Anyone who can edit an entry sees its own checks in the SEO field and the sidebar. |
| **Edit pages without an entry** | Pages without an entry, in the sites they can edit. They're content, so they can be changed on the live site too. |
| **View AI traffic** | AI traffic. |
| **Use the bulk SEO editor (on pages they can edit)** | The bulk SEO editor, with CSV export and import. Changing a page still needs permission to save it (for entries, **Save entries** in its section, and access to the site on multi-site installs). Pages they can view but not save are listed read-only; pages they can't view aren't listed. |

Anyone who can edit an entry can fill in its SEO field and see its previews. The **LiveHand SEO** item in the main nav lists only the screens a person can open, and opens the **Overview** (or, for someone who can't see it, the first screen they can open). Setup shows each person only the steps their permissions allow.

## Integrations

You can use CKEditor 6 fields in description templates and SEO checks. If you choose one for Markdown or llms-full.txt, you also publish the text of any entries it embeds. Check what they show first.

Support for Commerce, Digital Products, Solspace Calendar, Campaign, Shopify, Neo and Blitz will follow in later 2.x releases. If you upgrade from Craft 5, your defaults, sitemap exclusions and llms.txt choices for them stay in project config.

### Feed Me

With [Feed Me](https://plugins.craftcms.com/feed-me), a LiveHand SEO field gets a row for each of its parts on a feed's mapping screen: title, description, canonical URL, social title, social description, social image, and the noindex, nofollow and "Leave out of the sitemap" switches. Map the columns you have; each part can also have a default.

- Only mapped parts change. The others keep what each page already has, so a feed that only brings descriptions leaves titles alone. An empty value keeps what's there too, unless the feed is set to **Set empty values**, which clears it (back to the defaults).
- **Social image**: an existing image's ID or filename (a URL works too: its filename is used). Images aren't uploaded, so add them to a volume first. One that can't be found is skipped and logged.
- **Switches**: yes or no (also true/false, 1/0, on/off). Anything else is skipped and logged.
- What was skipped is in Feed Me's logs and in Craft's own (`storage/logs`). If your site has no queue worker, look in Craft's: Feed Me's can miss it.
- Values are taken whole: a `|` in a title isn't read as Feed Me's separator for lists. If a column has several values, the first one counts.

Imported pages get their tags, sitemap entries and checks like any saved page. Feeds you made on Craft 5 keep working.

On Craft 6, use Feed Me 6.19 or later. It needs Craft's adapter for older code (`craftcms/yii2-adapter`). A site that was upgraded with Craft's tool already has it. On a new site, install the two together:

```sh
composer config allow-plugins.yiisoft/yii2-composer true
composer require craftcms/feed-me craftcms/yii2-adapter --with-all-dependencies
php artisan craft:plugin:install feed-me
```

## Templates

Tags are inserted before `</head>` automatically. To place them yourself, turn off **Add SEO tags to pages automatically** in the plugin settings and add this to your layout's `<head>`:

```twig
{{ seo.head }}
```

`livehandSeo` is the same variable (`{{ livehandSeo.head }}`). While SEO by Ether is enabled, only `livehandSeo` is there: Ether reads a `seo` variable in its own templates, so the plugin leaves that name to Ether until you remove it.

Change the tags with [`seo.set()`](#setting-tags-from-a-template), not with a filter such as `|replace`. In a preview, and until a change to the page has been stored, they're only put in when the rest of the page is ready, so a filter wouldn't see them.

Pages with no element behind them (a template Craft routes to directly, or a custom route) get the site's tags, and what you entered for them under [Pages without an entry](#pages-without-an-entry). A title, description or canonical the template outputs itself is kept. If the template has no title of its own, the page's main heading (`<h1>`) goes into the site's title template, also if you place the tags with `{{ seo.head }}`. The home page is named after the site.

### Setting tags from a template

A template can replace tags for the page it renders, for that request only. Nothing is saved:

```twig
{% do seo.set({
    title: 'Search results for ' ~ query,
    description: 'Everything we have about ' ~ query ~ '.',
    noindex: true,
}) %}
{% do seo.addJsonLd({ '@type': 'Event', name: event.title, startDate: event.startDate|atom }) %}
{% do seo.removeJsonLd('BreadcrumbList') %}
```

`seo.set()` takes `title`, `description`, `socialTitle`, `socialDescription` (the social ones follow the title and description unless set), `canonical` (a full URL; one pointing elsewhere drops the hreflang links), `noindex`, `nofollow` and `image` (an asset, cropped like other social images, or an image URL). `seo.addJsonLd()` adds a node to the page's structured data, up to 20; `seo.removeJsonLd()` takes out every node of a type. Call them before `{{ seo.head }}` if you place the tags yourself; with automatic tags, anywhere in the template. In dev mode, an unknown key or a call after `{{ seo.head }}` is an error; otherwise it's logged. Pages whose template sets tags aren't kept in the page-tag cache, so search pages don't fill it.

Page 2 onwards of a paginated listing (`{% paginate %}`, so `/blog/p2`, or `/blog?page=2` with a `?page` page trigger) is a page of its own: its canonical, `og:url` and hreflang links point at that page, not page 1. A canonical set to another address is kept. There are no `rel="prev"`/`"next"` links: Google no longer uses them, and the plugin can't know how many pages a template shows.

## GraphQL

Entries with a page have a `livehandSeo` field. It returns the tags from the page’s stored SEO document.

```graphql
{
  entry(section: "blog", slug: "hello-world") {
    livehandSeo {
      title
      description
      canonical
      robots            # null when there's no robots tag
      noindex
      alternates { hreflang url }
      openGraph { type title description siteName locale image { url width height alt } }
      twitterCard { card title description image { url alt } }
      jsonLd            # one JSON object: { "@context": …, "@graph": [ … ] }
      verification { service name code }   # home page only; an empty list elsewhere
      headHtml          # every tag as HTML, for the page's <head>
    }
  }
}
```

The SEO field returns the same object under its own handle. If an entry type has multiple SEO fields, the first in field layout order supplies the page’s overrides. One in a Content Block counts too. Both fields respect site and section access. Pages marked noindex still return their tags so a headless site can render the robots directive. A query for many entries reads all their tags at once, in one database query.

To get a page by its URI instead, give the schema **Query SEO tags by URI** (under LiveHand SEO) and query `livehandSeo(uri: "blog/hello-world", site: "de")`. Leave out `site` for the current site. Use `""` for the homepage. For an entry’s URI the query returns null if the schema lacks site or section access or the entry isn’t live. Any other URI gets the site's tags for that path, as a page without an element does.

For a headless front end, give the schema **Query redirects by URI** and ask `livehandSeoRedirect(uri: "old/page?ref=mail", site: "de")` when a page isn't found. It returns `statusCode`, `destination` (an absolute URL, with the query string kept; null for 410) and `gone`, or null when no redirect answers the address. Craft's own `config/craft/redirects.php` isn't included. Lookups through GraphQL aren't counted as use, so while a schema has this permission, the redirect checks don't report unused redirects.

Drafts (`draftId`) get the draft's tags, for previews. Craft's GraphQL cache is cleared of results with SEO tags whenever a page's tags change.

## MCP tools

Craft 6’s MCP server lets AI agents work with the site as a signed-in user. LiveHand SEO adds seven read-only tools when the server is available.

| Tool | What it answers | Needs |
|---|---|---|
| `livehand_seo_page` | A page's SEO tags as served (title, description, canonical, robots, hreflang, Open Graph, X card, structured data), the issues found on it, its Markdown version if it has one, and its edit link. By URL, path or element ID. Also for a page without an entry that you added. | No additional permission for live pages by address. Looking up an element ID requires permission to view it. |
| `livehand_seo_issues` | Every SEO issue with how many pages have it, and what the site's identity lacks; or the pages with one issue. By site and section. | **View SEO issues** |
| `livehand_seo_doctor` | The Doctor's latest check of the live site: what's broken or has a problem, URL by URL. | **View SEO issues** |
| `livehand_seo_redirect_check` | What happens at an address: the redirect that answers it and every step of a chain, a loop, a page, or a 404 (with its request count and pages it could redirect to). | **Manage redirects** |
| `livehand_seo_not_found` | The most requested 404s, with suggested pages. | **Manage redirects** |
| `livehand_seo_sitemaps` | Each site's sitemap files and URL counts, custom URLs and IndexNow. | **Edit SEO defaults** |
| `livehand_seo_ai_traffic` | AI crawler requests and AI referrals for the last 7 or 30 days, and whether AI search crawlers stay away. | **View AI traffic** |

Craft only offers an agent the tools its user's permissions allow, and because every tool is read-only, a token with Craft's "Read only" access can use them all. None of them changes anything or calls LiveHand. To change a page's SEO, an agent edits the page's LiveHand SEO field with Craft's own element tools; the defaults and the pages without an entry are changed in the control panel. The tools also add a short guide to the instructions Craft's `info_get` gives agents.

## Background work

When you save an entry, Craft sends the response first. LiveHand SEO then publishes the entry’s tags on all its sites, and updates the pages that use the entry. Whoever saves it, each page is made as a visitor who isn’t logged in gets it on that site. These go to the queue instead:

- Large changes: more than about 50 pages in one request, counting each site.
- Changes made by commands and queue jobs, such as an import or resaving entries. These pages keep their last tags until the queue has run.
- Pages a changed default applies to.

Visitors don’t wait for any of this. Stored tags only count if they were made from the entry as it is now. If they weren’t, the page is worked out during the visit and stored after the response, so an edit, a new address or a page you’ve hidden is right at once. Until the queue has run, pages that only use a changed entry, or a changed default, keep their last tags.

Once a day, the plugin also checks every page in the background. It builds the page’s tags and compares them with the stored ones. This picks up changes made directly in the database, by an import or by another plugin. Pages that haven’t changed aren’t written again, and their caches stay in place.

The plugin also checks site addresses and languages when you use the control panel or run a console command. If you change an environment variable such as `$PRIMARY_SITE_URL`, it refreshes the affected pages in the background. To let it spot those changes, use a full URL or an environment variable for each site’s base URL. An address based on `@web` depends on the request. Give the web server and the command line the same environment and configuration. If they differ, the plugin sees a change each time it goes from one to the other. It then stops after three refreshes in a day and writes a warning to the log.

Stop queue workers before disabling or uninstalling the plugin. Start them again afterwards. Disabling or uninstalling the plugin removes its waiting jobs if your queue is in the database. In another queue, such as Redis, they end without changing anything.

When you enable the plugin again, it queues a check of every page. That picks up edits made while it was off, and removes pages that are gone. Unchanged pages keep their dates.

Craft’s `disabledPlugins` setting gives the plugin no notice. After removing it from that list, check the pages yourself and let the queue finish. You can also use this command after changing the database directly, instead of waiting for the daily check. With `--site`, it includes the other sites in the group, so translations agree.

```sh
php craft livehand-seo/pages/refresh
php craft livehand-seo/pages/refresh --site=de
```

Craft’s queue indicator shows the progress. You can use Craft’s automatic queue runner or keep `php artisan queue:work` running. Changes to your settings reach running workers automatically. When you deploy new code or edit `config/craft/livehand-seo.php`, run `php artisan queue:restart`. Workers finish their current jobs, then your process manager starts them again.

### Static caches

Pages carry cache tags for their site and entry. Craft’s [HTTP cache package](https://github.com/craftcms/http-cache), which isn’t released yet, uses those tags with Cloudflare (all plans), Fastly, Varnish or a static cache. Craft clears the entry’s cached pages when you save it, just before its new tags are published. If the tags changed, the plugin clears the same pages once more, so that a cache can’t keep a copy from in between. For changes it picks up in the background, it clears each page whose tags changed. If there are more than 200, it clears their sites once at the end instead. Settings that affect how the tags are displayed, such as the language or x-default site, clear the affected sites even if the stored text stays the same.

For other caches, listen for `PagesChangedEvent` in your service provider so your listener runs in queue workers too. Use the element IDs together with the site IDs. The addresses of changed pages without an entry are in `urls`.

```php
use Illuminate\Support\Facades\Event;
use LiveHand\Seo\Publishing\PagesChangedEvent;

Event::listen(PagesChangedEvent::class, function (PagesChangedEvent $event) {
    foreach ($event->elementIds as $elementType => $ids) {
        // Refresh these IDs for the sites in $event->siteIds.
    }
    // and the ones in $event->urls, which have no element
});
```

If you run a headless site, revalidate on this event. Craft’s save event comes before the new tags are stored. If the tags stay the same, you get no event. If a server stops in the middle of this, the plugin clears those caches and sends the event later, so the same event can come twice.

### Large sites: run two or more queue workers

When you change a default, a background job checks the pages it applies to. It works for about 10 seconds, then queues the next job, so editors’ saves get their turn. If you change another setting before it finishes, the same check includes it. A second worker can handle other jobs in the meantime. Your editors’ own changes don’t wait for it: an edited entry, a page you take down and one you mark noindex are right on the next visit.

Time your longest job, including a large import. Allow enough memory and set the worker timeout above the time the job needs. A job can set its own timeout (1,800 seconds for imports). Keep the queue connection’s `retry_after` longer than the timeout so a second worker won’t pick up a job that’s still running. For automatic processing, include your low-priority queue in Craft’s `queue.trackedNames`. A dedicated worker can process an untracked queue.

Run two or more copies of `php artisan queue:work` with a process manager such as Supervisor. If you’ve given Craft’s low-priority queue a separate name, include it after the regular queue in `--queue` so editors’ saves go first.

## Development

`src/Engine/` is a generated copy of the LiveHand SEO engine, the framework-agnostic PHP that resolves, renders and checks SEO output. Don't edit it here: change the engine at its source and run `bin/sync-engine.sh` (or `composer sync-engine`). CI runs `bin/sync-engine.sh --check` to catch a stale copy.

## License

LiveHand SEO is commercial software under the [Craft License](LICENSE.md). Copyright © LiveHand Inc.
