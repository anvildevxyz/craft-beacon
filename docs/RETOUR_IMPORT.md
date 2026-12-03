# Retour Import

Beacon can import the static redirects of the [Retour](https://github.com/nystudio107/craft-retour) plugin.

## Steps

1. Make a database backup.
2. Install Beacon. Do not uninstall Retour yet, because that deletes its tables. You can disable it.
3. Run the import as a dry run. It saves nothing.

   ```
   php craft beacon/redirects/import-retour --dry-run
   ```

4. Read the list of skipped redirects and warnings.
5. Run the import.

   ```
   php craft beacon/redirects/import-retour
   ```

6. Test some redirects with Retour disabled. Then uninstall Retour.

You can run the import again. It skips a source that already has a Beacon redirect on the same site.

## What Beacon converts

- **Trailing slashes:** `/old/` becomes `/old`, because Beacon ignores a trailing slash in the request.
- **Site paths:** for a site with the base path `/de`, `/de/old` becomes `/old` on that site.
- **Full URLs:** an exact source such as `https://example.com/old` becomes `/old` on the site with that domain.
- **Letter case:** regex redirects get the prefix `(?i)`, because Retour ignores letter case.
- **Settings:** Beacon uses the `preserveQueryString`, `alwaysStripQueryString`, and `resolveCraftSites` settings of Retour.
- **Regex priority:** regex redirects keep the priority from Retour.

If the target is different for each site, Beacon creates one redirect for each site.

## What Beacon skips

- Disabled redirects
- Redirects with the status code 410
- Regex redirects that match the full URL
- Exact redirects with a reference tag in the target
- Sources on a domain that does not belong to a site
- Redirects that only add or remove a trailing slash
- Match types from other plugins

The import does not include hit counts or the 404 statistics.

## Check regex redirects

Retour replaces only the part of the URL that matches the regex. Beacon replaces the whole URL. For example, Retour sends `/old-blog/post` to `/blog/post` with the source `^/old-blog` and the target `/blog`. Beacon sends it to `/blog`.

The import shows a warning for these redirects. To get the same result, change the source to `^/old-blog(.*)$` and the target to `/blog$1`.

The import also shows a warning for a regex that can match a site path, such as `^/(de|en)/old$`. Beacon matches the URL without the site path, so use `^/old$` instead.

## PostgreSQL

On PostgreSQL, exact redirects in Beacon are case-sensitive. In Retour, they are not.
