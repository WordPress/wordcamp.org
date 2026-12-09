# events.wordpress.org lists (`wporg_events`)

- The local table is empty after January 2024: seed with high ids, delete after. The map code is the gitignored `mu-plugins-private/wporg-mu-plugins/pub-sync/` copy: patch it, restore from a backup. A new `get_events()` facet counts toward `is_cacheable()`'s one-facet limit.
- The `official-wordpress-events` importer locally: `docker cp` it in, shadow the table with a TEMPORARY copy, serve the feed from `events.wordpress.test` via `pre_http_request` (events.wordpress.org is production in the container), define `OFFICIAL_WP_EVENTS_GOOGLE_MAPS_API_KEY`, restore `owpe_log`.
- That repo's `phpcs-branch.php` diffs against trunk's tip: run full-file `phpcs --report=json`, keep lines added in `git diff -U0 origin/trunk...HEAD` (#1120).
- A new source under an existing `type` inherits its crons (`mark_deleted_meetups()`).
- `UNIQUE (type, url(255))`: long non-Latin slugs collide and upsert into one row. Seed a long-slug series.
- Rows without coordinates are never updated or deleted; `empty()` treats `0` as missing, and 2-decimal rounding zeroes near the equator or Greenwich (#2320).
- `date_utc` and `end_date` hold local time: compare `DATE_SUB( end_date, INTERVAL date_utc_offset SECOND )` with `UTC_TIMESTAMP()`, and test an Americas fixture (#1120).
- Fake `WP_Post`s from `inject_events_into_query()` get 404ing `/?p=` links and empty `pubDate`s unless filtered (#1561). Filter URLs split on `-`: check the ticked state after the redirect.
