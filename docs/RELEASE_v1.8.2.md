### Fixed
- The GraphQL mutation `beaconTrack404` logs a URI with and without a trailing slash as one entry in the 404 log. Existing duplicate entries stay until you handle them or the log cleanup removes them.
- A 404 without a referer no longer removes the referer that the 404 log already has.
- Regex redirects without a trailing slash, such as `^/old$`, match GraphQL requests for `/old/`.
