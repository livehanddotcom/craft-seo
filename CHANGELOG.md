# Release Notes for LiveHand SEO

## 2.0.0-beta.5 - 2027-01-01

### Security
- Fixed a [moderate-severity](https://github.com/livehanddotcom/craft-seo/security/policy#severity) problem in pattern redirects. (GHSA-25j5-4g3g-6wm7)

### Redirects
- The redirect checks have a new issue, **No fixed domain**, for patterns whose new address doesn't say which domain it leads to, such as `https://$1/`. The plugin no longer uses these. Enter the new address with its whole domain.

### Fixed
- The import from SEO by Ether read an old address with a slash at both ends, such as `/shop/`, as a pattern, so every missing address with “shop” in it was redirected. If you've used this import, check your pattern redirects.
- The import from SEO by Ether left out old addresses such as `/contact/us`, and redirects that an older version of it stored for all sites.

## 2.0.0-beta.4 - 2026-12-31

Everything that 1.3.0 brings to Craft 5. It needs Craft 6.0.0-beta.7 or later, which closes security holes in Craft.

This version adds a table to the database. Updates in the control panel take care of that. With Composer, run `php craft up` right after it: until then, Craft answers visitors with a 503.

### Pages without an entry
- **Pages without an entry** is a new screen for the pages that only a template makes, such as the list of your articles. When somebody opens one, it's listed there as new. Add the ones that people should find in search, and give each a title, a description, a picture and the other values of the SEO field.
- The pages you add are in the sitemap, the SEO checks, the Doctor, the breadcrumbs of the pages below them, and the MCP tools.
- The screen has a permission of its own, **Edit pages without an entry**.

### Overview
- The overview starts with the **next step**: what's most worth doing now, with a button that leads there. It's in the dashboard widget, too.
- On the live site, **Get found** lists what the site's owner does elsewhere, such as in Google Search Console and Bing Webmaster Tools, with links to get there. Mark what's done.

### AI traffic
- If Google comes by for 30 days, but no AI search crawler does, the AI traffic screen, the overview and the MCP tool say so, and where to look. A firewall or CDN may turn them away before they reach the site.

### For developers
- `PagesChangedEvent` lists the addresses of changed pages without an entry in `urls`.

### Fixed
- For a week, the overview said that a background job had failed, even after somebody had retried it. Now it stops as soon as they do.
- On a phone, the 404 list ran out of its box. Now you can scroll it sideways.
- If a form can't be saved, screen readers now read what's wrong along with the field.
- What a Feed Me import skips, such as an image that can't be found, is in Craft's own log too. Feed Me's can miss it on a site without a queue worker.

## 2.0.0-beta.3 - 2026-12-30

Everything that 1.2.0 brings to Craft 5. After the update, the queue refreshes every page's tags, sitemap entry and checks once.

### Whether search engines may show the site
- If the site's own settings keep search engines away, the overview, the Doctor and Crawlers & AI say so first, with each cause and how to change it. The plugin looks at the environment, Craft's `disallowRobots` setting, the SEO defaults, the robots headers and `robots.txt`. On a test copy it's only a note.
- If Craft's `disallowRobots` is on, the Doctor says it once. Before, it reported it for every page.

### Setup
- For each entry type with pages, the setup fills in the fields that fit best as the description and the social image, and says why, such as "“Summary” is filled in on 26 of 30 pages". Nothing changes until you save.
- It asks for the address of a local business, and whether the pages of an entry type are blog posts, events or another kind of page.
- You can turn on large pictures in search results and IndexNow there. The plugin makes the key that IndexNow needs.
- The last step counts what the site has now, such as how many pages have a description.
- After an install in the control panel, the plugin points to the setup.

### SEO issues
- If pages have no description or social image, but their entry type has a field with one, the issue offers that field. One click uses it for every page of the type.
- What the identity lacks, such as the address of a local business, is said once instead of on every page.
- If the defaults take a description or a social image from a field that's empty on a page, the issue names the field.
- The overview has a new light, **Could be better**, for when nothing is wrong but the checks have suggestions.

### Writing pages
- Under the checks in the SEO field are three questions to ask yourself before you publish. No check can answer them.
- A title of the right width now "should fit in Google's results", because Google decides that itself.

### Tags
- **Large pictures in search results** is a new plugin setting (`max-image-preview:large`). Google Discover needs this, or AMP, for its large cards. It's on for new installs. On a site you update, turn it on yourself.
- A page without an entry, such as a search page, has its main heading in its title. Before, all such pages were called the same, unless their template had a title of its own.

### Doctor
- The Doctor also checks a home page that's only a template.
- A report that came with a database from another copy of the site is no longer shown as this one's.

### Control panel
- The SEO defaults screen no longer lists entry types without pages, such as the blocks of a Matrix field, unless they have defaults.

### Fixed
- Importing settings, or a title separator from another SEO plugin, could lose the choice for the hreflang `x-default` link.
- The **LiveHand SEO** item in the main nav didn't show that the Doctor had found something broken. Now it has a dot.
- The address fields under Identity were narrower than the others.

## 2.0.0-beta.2 - 2026-12-27

### Security
- The import from SEO by Ether ran template code that an editor had typed into a page's SEO title, as soon as an admin opened the import. Such a title is now imported as text, and the import reports it. Sites without data from SEO by Ether aren't affected.
- If your site still uses SEO by Ether, update that plugin to 5.0.1 or later first.

## 2.0.0-beta.1 - 2026-12-26

The first version for Craft 6. Like Craft 6, it's a beta, so try it on a copy of your site first. It needs Craft 6.0.0-beta.6 or later and PHP 8.5. On Craft 5, stay on 1.x.

It does everything 1.1.0 does, except for a few integrations that will follow. This is new:

### Upgrading
- Your settings, SEO values, redirects, 404s and reports come along. The steps are in the README, under “Upgrading from Craft 5”.
- Your 1.x license covers this version too, if your site updates while its year of updates is running.
- If a category group's SEO defaults still need an entry type, the upgrade stops and says so. Nothing gets lost.
- Your Feed Me feeds keep working, with Feed Me 6.19 or later. They can now also fill an SEO field in a Content Block or in the blocks of a Matrix field.
- Commerce, Digital Products, Calendar, Campaign, Shopify, Neo and Blitz will follow in later 2.x versions. Your settings for them stay in project config.

### Speed
- The plugin does less work on each page view and each save. A page with an entry takes one database lookup, other pages none.
- A page's tags, sitemap entry and text for AI tools are stored together.
- An edit is right on the next visit, also without a queue worker. If the stored tags are older than the entry, that visit makes new ones.

### Control panel
- The screens and the SEO field are made for Craft 6's new control panel, in light and dark.

### Tags
- Craft's generated fields work as tokens, so a title or description can have logic written in Twig.
- A description that comes from a rich text has only the words people read. The code of a script or style sheet and the labels of a form are left out.

### Moving from SEOmatic
- The import lists the rules you added to SEOmatic's robots.txt, so you can add the ones you still need.

### For developers
- `APP_ENV` says whether the site is in production, instead of `CRAFT_ENVIRONMENT`. Set it on every server: without it, a staging site counts as production.
- If you've added a route for `/robots.txt`, `/sitemap.xml` or another file of the plugin, your route always answers.
- Pages carry cache tags for Craft's HTTP cache package, which isn't released yet. For other caches, listen for `PagesChangedEvent`.
- On a live site, set up cron and a queue worker, as Craft 6 recommends. Without them, some background work waits until someone uses the control panel or visits the site. The Doctor says when Craft's scheduler isn't running.

## 1.1.0 - 2026-12-24

### Crawlers and AI
- With **AI training** off, `robots.txt` also has the shared line against AI training, `User-agent: __usage_ai-training`. It's for every AI company that follows it, including those whose training crawler has no name of its own. Anthropic follows it, Microsoft starts on 1 February 2027, and Google and OpenAI have said they will follow it too. If AI training is already off on your site, there's nothing to do.
- Two crawlers are new under **AI search**: Meta's `Meta-WebIndexer` and DuckDuckGo's `DuckAssistBot`. If you block AI search, `robots.txt` names them too, and AI traffic counts their visits.
- The **AI training** switch and the **Visible, but no training** preset now say that the Gemini app leaves your content out of its answers too. Google uses one name, `Google-Extended`, for training and for those answers, so this was already the case. Google Search isn't affected.

### Control panel
- The Google News sitemap screen no longer shows stray marks around `sitemaps/news.xml`.

## 1.0.2 - 2026-12-23

Fixes only. After the update, the queue refreshes every page's tags, sitemap entry and checks once.

### Redirects and 404s
- A redirect for all sites is checked on every site. If only the main site had a page at its old address, it was reported as hidden, with a fix that deletes it.
- Renaming a page that isn't published yet no longer makes a redirect. Neither does publishing a new page under another address than its draft had, or changing only capitals in an address.
- The old addresses of a page that has expired, or was deleted for good, no longer redirect to a 404. The list says when a redirect's page is gone.
- Every redirect in a chain counts as used. "Unused for a year" is left out in headless mode, and while a GraphQL schema can query redirects, since not every use can be counted there.
- The report no longer offers to delete a redirect that's waiting for a page to expire, or to skip a step of a chain that can still change.
- A redirect to a full URL of the site itself is followed like a path, so the form and the report notice when it leads back to where it started.
- The home page, `.md` addresses and templates with capitals in their names are no longer reported as leading nowhere.
- A changed pattern redirect works at once. The old one could stay in use for up to a day.
- The redirect list no longer shows the titles and addresses of pages you may not view. On PostgreSQL, its search ignores capitals.
- If an automatic redirect can't be saved, the form keeps what you typed.
- A page that's removed from only one site is added to that site's 404 log. The log's limit also holds when many requests come at once, and a 404 is logged whatever encoding the address of the linking page is in.
- Better suggestions for missing addresses on large sites, and in alphabets such as Thai, Hindi and Hebrew.

### Tags, sitemaps and checks
- Fields in a Content Block count like the page's own: the SEO field, tokens (`{entry.hero.heading}`), images, videos, lists and alt text.
- A page's tags are always what a visitor who isn't logged in gets on that site, whoever saves the page. Text from entries inside a CKEditor field could be in another site's language.
- Pages are refreshed after Craft's Find and Replace.
- Time fields give the time instead of today's date, and options an author typed into a field are no longer left out.
- An entry that's a place on another page, such as `faq#shipping`, is no longer listed in the sitemap or checked as a page.
- Videos, links and images have full addresses in structured data and sitemaps, also if your file storage's address has no domain.
- hreflang links leave out disabled sites, and a preview token for a disabled site no longer ends up in a page's address.
- If a CKEditor field parses embeds, refreshing a page no longer asks each video site for its player.
- If IndexNow is busy or can't be reached, changed addresses are sent again for up to a day. A new page is also sent if someone visits it before the queue gets to it.
- `robots.txt` lists the right sitemaps on a domain whose sites are all in folders.

### Text for AI tools
- Link fields no longer include the title and address of an entry that isn't live.
- The text is what a visitor who isn't logged in gets, whoever asks for it first. Dates, prices, and the names of fields and options are in the page's language.
- A field whose label is hidden is called by its name instead of `__blank__`.
- Markdown sent at a page's own address no longer says `noindex`.

### Control panel
- The settings import really leaves out a list it says it can't use.
- The examples during setup are only from entries you may view.

## 1.0.1 - 2026-12-19

- Converting categories to entries with Craft's `entrify/categories` command now carries each category group's SEO defaults, including per-site overrides, to the new entry type. If that entry type already has different defaults, they're kept and the command warns you.
- Converted categories on 1.0.0? Admins can now find the leftover category defaults under SEO → Issues and assign them to the right entry type.

## 1.0.0 - 2026-12-19

The first release.

### Pages and search results
- SEO titles, descriptions and social tags in layers: site defaults, entry type (and category group, Commerce product type, Calendar, Shopify products), then each page's SEO field.
- Defaults use simple tokens like `{entry.summary ?? entry.title}`, with a live example from a real page beside each one. Each site can have its own values.
- Tags are worked out when content is saved, so a page view costs one database lookup.
- The SEO field shows a search result preview, a social share preview, title widths estimated in pixels, and "Why this value?" for every setting.
- Paginated listings get their own canonical URL. `seo.set()` overrides the supported tags from a template, for pages without an entry.

### Structured data
- One JSON-LD graph per page: your organization, local business or person, breadcrumbs, and the page's own type.
- Articles, products, events, recipes, job postings, videos, courses, software, datasets, profile pages, FAQ pages and more, with each property mapped from your fields, including lists from Matrix, Neo and table rows.
- Structured data checks show what’s missing for a Google rich result.

### Sitemaps and indexing
- XML sitemaps with hreflang, every image in the content, videos found in the content, an optional Google News sitemap, and a `lastmod` that only changes when content does.
- IndexNow, robots.txt, robots headers by path, and site files (ads.txt, app-ads.txt, security.txt, humans.txt).
- hreflang only between pages search engines may index, with the x-default site you choose.

### Checks
- SEO checks on every page: titles and descriptions, indexing, canonical URLs, structured data, social images and alt text. Shown while editing, and site-wide on the SEO issues screen.
- The Doctor checks the live site once a day while the control panel is in use, or from cron, on up to ten pages per site by default: missing or duplicate tags, stale caches, `noindex` from the server, slow pages, missing headings, broken links, and redirects that end in an error.
- An Overview screen and dashboard widgets show what needs attention.

### Redirects and 404s
- Automatic redirects when a page's URL changes.
- Exact, wildcard and regular-expression redirects. Checks follow the exact ones and test patterns with a sample address, and flag loops, chains and redirects that lead nowhere, with one-click fixes for the simple ones.
- A 404 log with a 30-day chart, the last page that linked there, when known, suggested redirects and CSV export with time zone offsets.
- Craft's own `config/redirects.php` rules always come first.

### AI search
- Crawler control by purpose: AI search, AI assistants and AI training, with Content-Signal.
- llms.txt.
- Full text for AI tools: pages as Markdown and `llms-full.txt`. Off by default. You choose the fields and preview the public text, which includes the page's title and SEO description. Sites with a handwritten `llms.txt` don’t serve `llms-full.txt`.
- AI traffic: AI crawler visits, visitors sent by AI assistants, and real versus fake search engine crawlers.
- Each AI feature is labelled Documented, Emerging or Experimental.

### Working with it
- Bulk SEO editor with CSV export and import.
- Imports from SEOmatic, SEO by Ether, SEOMate and Retour, and redirects from Redirect Manager (Dolphiq), Redirects (Venveo), Sprout Redirects, Redirects (Recranet), `config/redirects.php` or CSV. Preview every import in the control panel, or with `--dry-run` on the command line.
- Settings in project config, settings export and import, permissions for each area, and your own name in the control panel.
- GraphQL for headless sites, and read-only MCP tools (Craft 5.12 and later).
- Works with Commerce, Digital Products, Calendar, Campaign, Shopify, Feed Me, Neo, CKEditor and Blitz.
