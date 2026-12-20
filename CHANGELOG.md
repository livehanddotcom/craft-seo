# Release Notes for LiveHand SEO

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
