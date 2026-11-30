# WebMCP (browser-side AI-agent tools)

`/webmcp.js` is an opt-in, unauthenticated script that gives an AI agent running inside a *visitor's* browser a small set of read-only tools: search the site, fetch a page's content, and list the public sections. It targets the emerging [WebMCP](https://github.com/webmachinelearning/webmcp) pattern — an in-page toolset a browser-embedded agent can call on the visitor's behalf.

This is distinct from Beacon's existing **server-side** MCP server at `/beacon/mcp`, which is token-authenticated and targets coding/editorial agents that manage SEO data (entries, GEO scores, redirects, sitemap state) — also registered with Craft 5.12's own built-in MCP server. WebMCP is public, has no token, and only ever reads.

Configure it per site at **`/admin/beacon/crawlers/webmcp`**.

## Settings

| Field | Default | Notes |
|---|---|---|
| `enabled` | `false` | Master toggle. When `false`, `/webmcp.js` and all three JSON endpoints return 404. |

There is no other configuration — no rate-limit override, no tool allowlist. Scope is controlled entirely through the site's existing **Sitemap** settings (below).

## The script

`GET /webmcp.js` serves a small, dependency-free IIFE that defines `window.beaconWebMcp` with four methods:

| Method | Backed by | Notes |
|---|---|---|
| `searchContent(query, limit?)` | `GET /beacon/webmcp/search` | `limit` defaults to 10, capped at 25. |
| `getPage(url)` | `GET /beacon/webmcp/page` | Accepts an absolute URL or a bare path. |
| `listSections()` | `GET /beacon/webmcp/sections` | No arguments. |
| `navigateTo(url)` | *(client-side only — no server round trip)* | Rejects same-page-origin violations before calling `window.location.assign()`. |

All four return Promises. A non-2xx JSON response rejects with `Error('Beacon WebMCP request failed: ' + status)`.

## The tools

### `searchContent`

```js
await window.beaconWebMcp.searchContent('return policy', 5);
// → { results: [{ title, url, snippet }, ...] }
```

Searches live entries using Craft's native element search, and returns up to `limit` matches as `{ title, url, snippet }` (`snippet` is the entry's resolved SEO description, or `null`).

**Scope:** only entries in a section the site's **Sitemap** settings include (the same `sections` list `sitemap.xml` and `listSections` use), and only when the entry itself is indexable (not `noindex`, has a resolved URL). A site that hasn't configured any sitemap sections gets empty search results — configure **Sitemap** before enabling WebMCP.

### `getPage`

```js
await window.beaconWebMcp.getPage('/blog/my-post');
// → { title, url, description, markdown } or 404
```

Resolves a URL (absolute or a bare path, with the site's base path stripped) to its live entry — or, when `craftcms/commerce` is installed, a live Commerce product — and returns the same structured Markdown body served at that page's `.md` export (see the GEO Markdown settings in [Settings reference](SETTINGS.md)). Returns 404 when the URL doesn't resolve, the element is `noindex`, or it has no Markdown export.

Unlike `searchContent`, `getPage` is **not** scoped to sitemap-included sections — it follows the same rule as the plugin's existing `.md` export: any live, indexable element's Markdown is fetchable by direct URL, sitemap inclusion aside.

### `listSections`

```js
await window.beaconWebMcp.listSections();
// → { sections: [{ handle, name }, ...] }
```

Lists the sections included in the site's sitemap — the same scope `searchContent` searches within. Useful for an agent deciding what's worth asking about before it calls `searchContent`.

### `navigateTo`

Purely client-side. Resolves `url` against `window.location.href`, rejects when the resolved origin doesn't match the current page's origin, and otherwise calls `window.location.assign()`. No server round trip, no way to navigate off-site.

## Write access

None. Every tool is read-only. There is no mutation endpoint, no way to submit, edit, or delete anything through WebMCP — by design, since the script runs unauthenticated in an arbitrary visitor's browser.

## Rate limiting

Each JSON endpoint is throttled independently (buckets `webmcp_search`, `webmcp_page`, `webmcp_sections`) at **60 requests/minute per IP** (plus logged-in user, when applicable). A breach returns `429 Too Many Requests`. This is the same throttle mechanism the GEO Markdown export uses.

## Caching

`/webmcp.js` itself is render-cached per site (`max-age=300`, tag `beacon-webmcp` + `beacon-site-{N}`) and invalidates when WebMCP settings are saved. The three JSON endpoints are **not** cached — each call runs a live query.

## See also

- [GEO operational playbook](GEO_OPERATIONAL_PLAYBOOK.md) — full GEO surface inventory + governance.
- [Settings reference](SETTINGS.md) — all other config keys, including GEO Markdown export settings `getPage` reuses.
- [Permissions reference](PERMISSIONS.md) — the `beacon:editCrawlers` permission gates this settings screen.
