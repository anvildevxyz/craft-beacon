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
