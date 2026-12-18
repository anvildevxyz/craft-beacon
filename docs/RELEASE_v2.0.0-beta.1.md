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
