### Fixed
- Exact and glob redirects with a trailing slash in the source, such as `/old/`, now match. Before, they returned a 404. An update also corrects existing redirects. If a corrected redirect would replace one that works, the update disables it and lists it in the migration output. ([#76](https://github.com/anvildevxyz/craft-beacon/issues/76))

### Changed
- The GraphQL query `beaconResolveRedirect` and the mutation `beaconTrack404` ignore a trailing slash in the URI when they match exact and glob redirects.

### Upgrade note
- This release changes existing redirects in the database. Run `php craft up` after you update, or apply the pending migration from the control panel.
