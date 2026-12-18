# Changelog — Beacon

## 2.0.0-beta.1 — 2026-12-18

### Breaking changes
- Beacon 2 requires Craft CMS 6 (`craftcms/cms` 6.0.0-beta.1 or newer), `craftcms/yii2-adapter` 6.0.0-beta.1 or newer, and PHP 8.5. For Craft 5, use Beacon 1.x.
- This is a beta release for the Craft 6 beta.

### Fixed
- Front-end site routes (`robots.txt`, `llms.txt`, `sitemap.xml`, the Markdown export and others) no longer give a 500 error on Craft 6. A missing element now gives a 404.
- Redirects and short links work for front-end 404 responses on Craft 6, and Beacon saves their hit counts and the 404 log.
- Beacon logs AI bot visits on Craft 6. Before, the bot log stayed empty.
- `Accept: text/markdown` negotiation and the AI bot auto-serve of GEO Markdown work on Craft 6 entry pages. Before, these requests got HTML.
- `craft.beacon.head()` sends the `Link`, `X-Robots-Tag` and `Content-Usage` response headers on Craft 6.
- The GEO Markdown export and the GEO score no longer contain the Craft 6 view placeholders (`CRAFT-BLOCK-*`) as text.
- Redirects, short links and authors are validated on Craft 6. Before, Craft 6 saved a redirect with an invalid regex, an empty target or an unknown type, a short link without a destination, and an author with an invalid `sameAs` URL.
- The settings page, the entry type mapping, the schema editor and the link index recognize the Craft 6 core fields (Plain Text, Assets, Entries, Date, Number and the relation fields). Before, the settings page gave a 500 error.
- Schema migrations run on Craft 6 with MySQL. Before, a migration that changed the schema failed with "There is no active transaction" and left the site in maintenance mode.
- The GraphQL schema, the MCP tools and their permissions, and `beforePrepare()` on the element queries work on Craft 6.
- Large element batches (Markdown generation, IndexNow, link indexing, WebMCP) no longer crash on Craft 6.
- The Schemas and MCP Tokens screens no longer crash on Craft 6 when an attribute is null.

### Upgrade notes
- Update to Craft CMS 6 first. Then run `php artisan craft:migrate:all` to apply the pending Beacon migrations.

## 1.9.0 — 2026-12-10

### Added
- `Plugin::EVENT_REGISTER_SITEMAPS` lets another plugin or module register a standalone sitemap. Beacon serves it at `sitemap-{handle}.xml`, with its own document. Beacon does not merge its entries into `sitemap.xml`. Each sitemap can have a `Sitemap:` line in `robots.txt` and an entry in the `sitemap.xml` index. `EVENT_REGISTER_SITEMAP_URLS` does not change. See [Recipe 11](https://github.com/anvildevxyz/craft-beacon/blob/main/docs/EXTENSIBILITY_COOKBOOK.md#recipe-11-register-a-standalone-sitemap). ([#62](https://github.com/anvildevxyz/craft-beacon/issues/62))
- Twig functions for "Ask AI about this page" links: `craft.beacon.aiChatUrl(provider, element?, prompt?)`, with `chatGptUrl()`, `claudeUrl()` and `perplexityUrl()`. Each link opens the assistant with a prompt to read the page's Markdown export. The default prompt is in the language of the element's site. See [Twig API](https://github.com/anvildevxyz/craft-beacon/blob/main/docs/TWIG_API.md#markdown-export-and-ai-chat-links). ([#60](https://github.com/anvildevxyz/craft-beacon/issues/60))
- `craft.beacon.markdownUrl(element?)` returns the URL of an element's Markdown export, or `null` when Beacon does not export the element. ([#60](https://github.com/anvildevxyz/craft-beacon/issues/60))

### Changed
- The `<link rel="alternate" type="text/markdown">` tag and `Link` header, the GEO provenance citations and the "GEO Markdown" preview target use the same URL as `craft.beacon.markdownUrl()`. The URL comes from the entry URI, not from the SEO canonical override. When the `.md` suffix is off, and on the homepage, the alternate tag now shows with `/geo/export?id=…`. Commerce product pages get the tag when the Commerce Markdown export is on. In Live Preview, a draft gets the URL of its live entry. The `rel="describedby"` link to `llms.txt` still shows only with the alternate tag. ([#86](https://github.com/anvildevxyz/craft-beacon/issues/86))
- `BeaconVariable::isHomepageEntryUri()` is deprecated. Use `GeoMarkdownExportService::isHomepageUri()`.

### Fixed
- Beacon no longer advertises a Markdown export that gives a 404. This applies to: ([#86](https://github.com/anvildevxyz/craft-beacon/issues/86))
  - entries outside the section allowlist,
  - entries with the AI Markdown override "exclude",
  - the provenance citations when GEO Markdown is off.
- On sites without pretty URLs, the alternate tag no longer points to `index.php.md?p=…`.
- Beacon no longer serves stored Markdown for an element that it no longer exports. Before, Beacon still served a stored row after an operator removed the section from the allowlist or turned GEO Markdown off. `/geo/export?id=…` now gives 404 when GEO Markdown is off, the same as `/{uri}.md`. `craft beacon/markdown/generate --sync` now deletes the stored row of an element that it skips, the same as the queue job. ([#88](https://github.com/anvildevxyz/craft-beacon/issues/88))
- Stored GEO Markdown no longer keeps old content after a setting that shapes the Markdown changes, for example the excerpt length or full-page render. Each stored row now records a fingerprint of these settings, the section front matter, the site URL and the Beacon version. Beacon rebuilds a row with another fingerprint on the next request. Run `craft up` for the new column. After the update, Beacon rebuilds each existing row one time; to do this ahead of traffic, run `craft beacon/markdown/generate`. ([#90](https://github.com/anvildevxyz/craft-beacon/issues/90))
- `llms.txt` no longer keeps old page descriptions after a change to the entry type defaults. A save of the plugin settings now clears the `llms.txt` render cache when these defaults change. ([#93](https://github.com/anvildevxyz/craft-beacon/issues/93))
- A save of the plugin settings now also clears the schemamap cache when an identity setting changes, for example the organization name or the social profiles. Before, the schemamap was out of date for up to 30 minutes. ([#93](https://github.com/anvildevxyz/craft-beacon/issues/93))
- The "GEO Markdown coverage" widget now uses the same rule as the Markdown export. It no longer counts entries that Beacon does not export, for example noindex entries or entries with the AI Markdown override "exclude". It now counts entries with the override "include" outside the allowlist, and Commerce products. Only the rows that Beacon serves count as generated: a row with an old settings fingerprint waits for a rebuild. ([#91](https://github.com/anvildevxyz/craft-beacon/issues/91))
- `craft beacon/markdown/generate` now also builds the entries outside the section allowlist whose AI Markdown override is "include". Before, these entries got Markdown only on their first request. `--section` still limits the command to that section, and `--limit` counts these entries too. To find these entries, the command loads the live entries outside the allowlist, so a run on a large site takes longer. ([#96](https://github.com/anvildevxyz/craft-beacon/issues/96))
- The "Queue depth" of the "GEO Markdown coverage" widget now counts the Markdown jobs in every language. Before, it showed 0 when the jobs were pushed in a language other than English. The Markdown and AI visibility jobs now store their description as a message key, and the CP queue shows it in the language of each user. The count no longer includes failed jobs, and it is no longer cached. Jobs that are already in the queue when you update do not count. ([#97](https://github.com/anvildevxyz/craft-beacon/issues/97))
- For the homepage entry, the "GEO Markdown" preview target pointed to `https://example.com.md`, a different domain. It now uses `/geo/export?id=…`.

### Upgrade notes
- This release adds a database column. Run `php craft up` after you update, or apply the pending migration from the control panel. After the update, Beacon rebuilds each stored GEO Markdown row one time, on its next request. To do this ahead of traffic, run `php craft beacon/markdown/generate`.
- A CDN can still serve its copy of `llms.txt` or `schemamap.json` for up to 30 minutes (`max-age=1800`). To update it at once, purge the `beacon-llms` or `beacon-schemamap` cache tag.
- Jobs that are already in the queue when you update do not count in the "Queue depth" of the coverage widget until they run.

## 1.8.2 — 2026-12-04

### Fixed
- The GraphQL mutation `beaconTrack404` logs a URI with and without a trailing slash as one entry in the 404 log. Existing duplicate entries stay until you handle them or the log cleanup removes them.
- A 404 without a referer no longer removes the referer that the 404 log already has.
- Regex redirects without a trailing slash, such as `^/old$`, match GraphQL requests for `/old/`.

## 1.8.1 — 2026-12-04

### Fixed
- Exact and glob redirects with a trailing slash in the source, such as `/old/`, now match. Before, they returned a 404. An update also corrects existing redirects. If a corrected redirect would replace one that works, the update disables it and lists it in the migration output. ([#76](https://github.com/anvildevxyz/craft-beacon/issues/76))

### Changed
- The GraphQL query `beaconResolveRedirect` and the mutation `beaconTrack404` ignore a trailing slash in the URI when they match exact and glob redirects.

### Upgrade note
- This release changes existing redirects in the database. Run `php craft up` after you update, or apply the pending migration from the control panel.

## 1.8.0 — 2026-12-03

### Added
- **Entry type defaults** for SEO meta. Per section and entry type, pick the Plain Text or CKEditor field that feeds the SEO title and description, the Assets field that feeds the social image, and a default Open Graph type and Twitter card. Edit them under **Settings → Content**. The resolution order is now: per-entry override → entry type defaults → section defaults → global defaults. A mapped title field replaces the `{title}` token, so the title template still applies; it is shortened to 70 characters. Sites without entry type defaults see no change. ([#61](https://github.com/anvildevxyz/craft-beacon/issues/61))
- Feeds, `llms.txt`, the MCP and WebMCP tools, and the GEO Markdown excerpt fallback use the mapped description field when the SEO field has no description. ([#61](https://github.com/anvildevxyz/craft-beacon/issues/61))
- `php craft beacon/redirects/import-retour` imports the redirects of the Retour plugin. Use `--dry-run` to see the result first. Redirects that Beacon cannot match are skipped and listed with a reason. See [Retour import](https://github.com/anvildevxyz/craft-beacon/blob/main/docs/RETOUR_IMPORT.md).

### Changed
- When the social image asset has no public URL or is an SVG, Beacon now uses the next image source (entry image → entry type defaults image → default social image), instead of outputting no image or an SVG that Open Graph and Twitter cards do not support.

### Fixed
- A regex redirect with an optional last group no longer sends visitors to a URL with a literal `$1` when that group does not match.
- A redirect never sends visitors to the URL that they requested. Before, such a redirect was endless.
- Regex redirects with a named group work. Before, they returned a 404.
- On servers that send the path in the query string, such as Apache with the standard Craft `.htaccess`, redirects no longer add `?p=…` to the target, and redirects with a query string in the source match.

### Upgrade note
- This release adds a database column. Run `php craft up` after you update, or apply the pending migration from the control panel.

## 1.7.0 — 2026-12-02

### Added
- `craft.beacon.headTags()` returns the same meta `head()` renders as a flat, ordered list of tag descriptors (`{tag, attrs, content}`) instead of an HTML string, for JS head-management libraries (react-helmet, `unhead`, vue-meta, …) that manage the document `<head>` client-side. The same data is queryable via GraphQL as `beacon { headTags { tag attrs { name value } content } }`. ([#63](https://github.com/anvildevxyz/craft-beacon/issues/63))
- GEO: an opt-in, unauthenticated browser-side AI-agent tools script, served at `/webmcp.js` per site. Exposes read-only tools — search site content (scoped to the sitemap's included sections), fetch a page's structured content (title, description, GEO Markdown), and list public sections — for an AI agent running in a visitor's browser. `navigateTo` is purely client-side with a same-origin check; no tool can write or mutate data. The script registers the four tools with the browser's WebMCP API (`document.modelContext.registerTool()`) when available, and `craft.beacon.head()` adds the `<script>` tag automatically while the feature is on. Off by default; enable per site under **Crawlers → WebMCP**. ([#59](https://github.com/anvildevxyz/craft-beacon/issues/59))

### Upgrade note
- This release adds a database table. Run `php craft up` after you update, or apply the pending migration from the control panel.

## 1.6.0 — 2026-11-08

### Added
- Beacon’s existing MCP operations also register with Craft 5.12’s built-in server. The plugin’s own HTTP endpoint, tokens, and audit log are unchanged.
- GEO: `llms.txt` v2 discovery — entry pages and Markdown export responses now carry a `rel="describedby"` pointer back to `/llms.txt`, alongside the existing `rel="alternate"; type="text/markdown"` relation, as both an in-page `<link>` tag and a `Link:` HTTP header. Suppressed per-site when llms.txt is disabled. ([#48](https://github.com/anvildevxyz/craft-beacon/issues/48))
- GEO: refreshed the default AI-bot list — `Claude-Web` is replaced by `Claude-User` and `Claude-SearchBot`, and `Perplexity-User`, `Meta-ExternalAgent`, `Meta-ExternalFetcher` are added — and every bot now carries a **purpose** (training / search index / user agent). The AI crawlers screen can filter by purpose and bulk-apply an Allow/Disallow crawler policy to every bot of one purpose at once. ([#49](https://github.com/anvildevxyz/craft-beacon/issues/49))

### Changed
- Docs: each GEO score pillar's "Research basis" line in `GEO_CONTENT_SCORING.md` now carries a source-type tag (peer-reviewed / preprint / industry test / vendor report / source unspecified), with a table explaining what each tag means. No scoring logic, weights, or behavior changed. ([#50](https://github.com/anvildevxyz/craft-beacon/issues/50))

## 1.5.0 — 2026-09-24

### Added
- An opt-in **Auto self-canonical** setting (General tab): when an entry's SEO field leaves canonical blank, Beacon outputs the entry's own URL (query string stripped) as a self-referencing canonical instead of no canonical tag at all. Off by default. ([#44](https://github.com/anvildevxyz/craft-beacon/issues/44))

### Fixed
- Atom/JSON feed responses now carry `X-Robots-Tag: noindex, nofollow`, matching the Markdown surfaces. Feeds are linked from the GEO provenance JSON-LD citation list, so search engines were crawling and flagging them as "Crawled – currently not indexed". Single sections no longer get a feed route or a feed citation. ([#43](https://github.com/anvildevxyz/craft-beacon/issues/43))
- The breadcrumb JSON-LD section item now uses an absolute URL. It previously used a bare path (e.g. `/diensten`), which also dropped the site's language prefix on multi-site installs — Google reported "Invalid URL in field 'id'". ([#44](https://github.com/anvildevxyz/craft-beacon/issues/44))

## 1.4.0 — 2026-08-06

### Added
- The Beacon SEO field is now queryable in GraphQL with a subselection (`BeaconSeoFieldValue`): title/description/canonical overrides, granular robots directives (incl. `notranslate`, `maxSnippet`, `unavailableAfter`), `aiUsage`, `schemaAddons`, `authorIds`, `entities`, and the `aiMarkdown` override. Beacon redirect-sources fields resolve as `[String!]`. Previously both fields were typed as `String` and any query touching them failed with "String cannot represent value". ([#38](https://github.com/anvildevxyz/craft-beacon/issues/38))
- `beaconFiles(siteId)` GraphQL query (schema component `beaconPublicFiles:read`) exposing the rendered bodies of robots.txt, sitemap.xml (+ `sitemapPart(part)` chunks), llms.txt, llms-full.txt, ads.txt, and humans.txt — headless sites can re-serve them from their own domain. Fields render lazily and share the render cache with the HTTP routes. ([#37](https://github.com/anvildevxyz/craft-beacon/issues/37))
- `beaconResolveRedirect(siteId, uri)` GraphQL query: resolves a URI through the full redirect matcher (exact/glob/regex/custom + query-string modes) without touching hit counters. ([#39](https://github.com/anvildevxyz/craft-beacon/issues/39))
- `beaconTrack404` GraphQL mutation (schema component `beaconRedirect404s:log`): runs the native 404 pipeline for headless frontends — bumps the matched redirect's hit counter and returns it, or records the URI in the 404 log (honouring the *Log 404s* setting and the AI-bot filter). ([#39](https://github.com/anvildevxyz/craft-beacon/issues/39))

### Changed
- Public-file rendering (robots.txt, sitemap.xml, llms.txt, llms-full.txt, ads.txt, humans.txt) moved from the controllers into the site-parameterized `PublicFilesService`; the HTTP routes are unchanged and keep serving the same cached bodies.

## 1.3.0 — 2026-07-26

> Reconciles the two release lines. The 1.2.x releases were tagged off the
> internal-links branch while `main` carried the GEO/LLM work; both are now on
> `main`. Sites on 1.1.x gain the internal-links feature, sites on 1.2.x gain
> the GEO/LLM feature set, and both gain the performance work below.

### Added
- **Internal links** and the **GEO/LLM feature set** are now available in a single release — see the 1.2.0 and 1.1.0 entries for their details.

### Changed
- Beacon no longer queries on every front-end request: the settings, schema, AI-bot and site-settings rows it reads on each page are cached across requests and dropped by tag when the underlying record is written.
- `beacon_render_cache.contentKey` is now `NOT NULL` (empty string for a type's master document), which lets writes become a single upsert and closes a duplicate-row window — both databases treated `NULL` keys as distinct in the unique index, so master rows were never covered by it.
- GEO rescoring targets are coalesced per request and processed in batches of 100 rather than one queue job per element.
- 404s no longer pay for a short-link lookup on sites that have no short links.

### Fixed
- The AI provider key is no longer written to the on-disk cache in the clear; it is encrypted with the app security key.
- Cache-tag invalidation now also fires after the element-save transaction commits, so a concurrent request can no longer re-cache a pre-write value against the bumped tag — which could leave short links unresolvable or settings stale indefinitely.
- A value built while a write lands mid-rebuild is no longer stored as fresh.
- Cached record payloads carry a 5-minute ceiling, bounding divergence on multi-server deployments where tag invalidation only reaches one node.
- Buffered GEO rescoring targets survive a request that dies before its after-request event, and drain after every queue job rather than waiting for a long-lived worker to exit.
- A failing element in a batched GEO rescore no longer abandons the rest of the batch.
- The Sitemap Health widget labels an unchunked site's sitemap `(single)` again instead of rendering a blank cell.

## 1.2.1 — 2026-06-29

### Fixed
- PHPStan: use `Http::request()` for JSON detection in `RequiresLinksEnabledTrait`.
- PHPStan: add `Action<Controller>` generic to `LinksController::beforeAction()`.

## 1.2.0 — 2026-06-29

### Added
- **Internal links** feature: TF-IDF keyword index, optional AI-embedding suggestions, CP reports (overview, orphans, link map, link detail, click depth, broken links, anchor text, external links), entry-editor sidebar, dashboard widget, `craft.beacon.links.*` Twig API, and console commands (`beacon/link-index`, `link-snapshot`, `link-report`, `link-audit`).
- Master **Enable internal links** toggle on Links → Settings — disables indexing, sidebar, reports, Twig helpers, and console (except `link-index/clear`).
- Per-suggestion **Highlight** buttons in the entry sidebar, mutually exclusive with highlight-all.

### Fixed
- SSRF guard for IPv6-only hosts in broken-link audit (#9).
- Protocol-relative URL classification in link parser (#10).
- AI content controller error handling (#11).
- Rate limiter TTL reset for active editors (#12).
- robots.txt cache invalidation after AI-usage policy changes (#13).
- Citation/competitor substring false positives (#14).
- Avg-links KPI denominator consistency (#15).
- URI resolution when site URL substring repeats (#16).
- Shared index pipeline via `IndexesEntries` trait (#17).
- Atomic `Db::upsert` in suggestion `recordInteraction()` (#18).

## 1.1.0 — 2026-06-24

### Added
- GEO/LLM feature set: AI-assisted content generation, AI-visibility citation tracking across benchmark prompts, licensing/usage signals, token-aware `llms-full.txt`, and entity linking.
- Read/write MCP tool surface (`beacon.*`) for redirects, 404s, llms.txt, entry SEO/meta, and GEO scores, gated by Beacon permissions.

### Security
- MCP entry read tools (`get_entry_seo`, `get_geo_score`) now enforce element-level `canView` authorization in addition to the dashboard permission.
- `set_entry_meta` requires an authenticated token user with `canSave` on the target entry and declares an explicit edit permission.
- AI-visibility benchmark prompts are now site-scoped on save and delete, preventing cross-site edits/deletions.

### Changed
- Capped AI-visibility probes per run at 100 to stay within queue-job time limits.

## 1.0.0 — 2026-06-09
