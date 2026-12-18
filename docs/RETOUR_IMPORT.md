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

A large import can take some minutes. In a test, 3,000 redirects on three sites took about three minutes.

You can run the import again. It skips a source that already has a Beacon redirect on the same site. New regex redirects from a later import go after the existing ones. Change the order in the control panel if necessary.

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
- Regex redirects with `$0` in the target
- Redirects of a deleted site
- Sources on a domain that does not belong to a site
- Redirects that only add or remove a trailing slash
- Match types from other plugins

The import does not include hit counts or the 404 statistics.

## Check regex redirects

Retour replaces only the part of the URL that matches the regex. Beacon replaces the whole URL. For example, Retour sends `/old-blog/post` to `/blog/post` with the source `^/old-blog` and the target `/blog`. Beacon sends it to `/blog`.

The import shows a warning for these redirects. To get the same result, change the source to `^/old-blog(.*)$` and the target to `/blog$1`.

The import also shows a warning for a regex that can match a site path, such as `^/(de|en)/old$`. Beacon matches the URL without the site path, so use `^/old$` instead.

## Tested differences

We compared Retour 5.0.14 and Beacon on Craft 5.12.5. The test install had three sites: one with its own domain, and one with the base path `/de`. We requested 117 URLs with Retour. Then we ran the import, disabled Retour, and requested the same URLs with Beacon.

With the default settings of Retour, 104 answers were the same. We repeated the test with `preserveQueryString`, with `alwaysStripQueryString`, without `resolveCraftSites`, with full-URL redirects for changed entry URIs, and on PostgreSQL.

These are all the differences that we found:

| Case | Retour | Beacon |
|---|---|---|
| The request or the source has a trailing slash, and the other one does not | 404 | Redirects |
| The URL ends with a slash, and a wildcard matches the end | Keeps the slash in the target | Removes the slash |
| The redirect points to itself | Endless redirect | 404 |
| A regex has a group before the last wildcard, such as `^/a/(\d+)/(.*)$`, and the request is `/a/5/` | Redirects | 404 |
| The status code is 410 | 410 | 404, not imported |
| The target has a reference tag or `$0` | Redirects | 404, not imported |
| The regex matches only a part of the URL | Replaces only that part | Replaces the whole URL, with a warning |
| The regex matches the site path, such as `^/(de\|en)/old$` | Redirects | 404, with a warning |
| One site and all sites have a redirect with the same source | Can use the redirect for all sites | Uses the redirect for the one site |
| The target starts with the same letters as a site path, such as `/demo` and `/de` | Does not add the site path | Adds the site path |
| `preserveQueryString` is on, and the source or the target has a query string | Adds the query string of the request | Uses the target without changes |
| `alwaysStripQueryString` is on, and the source has a query string | 404 | Redirects |
