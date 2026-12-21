# Groups, GatherPress, Meetup

## Local data

- The Groups root (52) has no `wc_52_user_roles`: trusted deputies fatal on Groups Network Admin. Lean on tests and say so.
- Sunshine Coast (51) has a static front page; real groups use `show_on_front=posts`. Set it for anything reading the home's global post (#2444).
- No theme is network-enabled: set `allowedthemes` on a throwaway group site.
- Language: write `WPLANG` with `$wpdb->update()`. Logged-in viewers get their profile locale. Real strings: the `meta/wordcamp/<lang>` `.mo` in `wp-content/languages/wordcamporg/`. Untranslated strings: a cookie-gated `gettext` wrapper, skipping GatherPress's `_x( 'Event', 'Post Type Singular Name' )` (#2377).
- Jetpack is inactive. For OG tags, a query-gated `wp_head` stub requiring `vendor/autoload_packages.php` and `functions.opengraph.php`, calling `jetpack_og_tags()`. Jetpack cuts `og:description` at 197 chars first. A multibyte `rtrim()` charlist breaks UTF-8 and `esc_attr()` prints it empty (#2525): end fixtures on シ/з/ष, trim with a `/u` regex.

## Events and RSVPs

- "Join & attend" calls `/members/join` first, so non-members never reach `save_rsvp()`: use the button (#2337).
- GatherPress PRs (incl. `gatherpress-private`): a worktree named `gatherpress` (wp-env maps the folder name), a `cp -cR` of `vendor` (symlinks don't resolve in the container) plus `composer dump-autoload`, and `npm run build`. ~125 suite failures are local: diff failing test names against the base branch. Repro a render fix on events.wordpress.test by mounting the one changed file over the local plugin, after checking it matches the PR's base (#gp37).
- "Join & RSVP" calls `/members/join` first, so non-members never reach `save_rsvp()`: use the button (#2337).
- RSVP rules hold on every writer: `/event/{id}/rsvp`, `/gatherpress/v1/event/rsvp`, `/gpre/v1/event/{recurrence_id}/rsvp` (no membership check, saves the current user), Meetup `import_rsvps()`, walk-in check-in, organizer auto-RSVP. `waiting_list` promotes to attending (#2465); a guard checking the request's `user_id` while saving the current user is bypassable (#2474). Drive real routes with `rest_do_request()`.
- Send a mismatched `recurrence_id`, then none on a series: gates read the request's date, series lists merge every date (#2273).
- Waiting-list fixtures need `gatherpress_capacity` set; without it GatherPress promotes `waiting_list` to attending on the next read. Check-in states are exclusive: adding `Check_In` clears GatherPress's `No_Show` (set from wp-admin) (#2560).
- Provisioned groups get `show_on_front=posts`; only fixture 51 has a static Home page. Features keyed on `page_on_front` miss every real group: test on Narnia (53) too (#2593).
- Guests (`gatherpress_guest_limit`): GatherPress 0.37.x checks capacity with the uncapped request, and on a full event it keeps the old count yet returns success. Drive over-limit and one-seat-left saves; every guest-inclusive count must match the past-event card (`render_past_rsvp_count()`) (#2674).
- RSVP names are entity-encoded: `textContent` prints `&amp;` (#2453).
- "Attended" follows check-ins where a date has them (`Check_In\event_has_check_ins`).
- A `pre_get_posts` hook that must beat GatherPress's (10): assert on returned posts (#2325).
- GatherPress drops what the site forbids: seed via the API and read back. Other event writers must match `persist_event()` (#2203).
- Event Organizers edit only their own events; the importer sets `post_author` once from the first matched host: check `edit_post` as the host (#2363).
- Publishing a seeded event emails every member: seed drafts.
- The event form has three entry points: the modal, Settings → Events, and "Edit this event". Click real buttons. The modal resumes in create mode, Settings in edit mode (#2275). Settings also saves via `/wp/v2/gatherpress_events/<id>`, so save hooks run twice (#2237).
- A `tax_query` on `_gatherpress_venue` drops protected events for non-editors, but not under `is_admin()` (PHPUnit): check anonymously over HTTP (#2454).

## Recurring series

- With an occurrence in context, `get_permalink()` already ends in the date: build from `Context::series_url()`.
- Event-content surfaces need a series fixture (selector prepended via `the_content`) and a wp-admin-built event (template blocks in `post_content`). Use `Defaults\extract_description_blocks()` or `Events_Feed\get_description()` (#2525).
- Occurrence rows outlive trashed or drafted series: join the series' `post_status`, test a trashed one (#2277).
- Series meta is one value for every date: key per-date data by recurrence ID (`check-in.php`). The undated URL means the next date, so data entered there lands on a future one (#2534).

## Meetup

- `https://api.meetup.com/gql-ext` answers public reads and introspection unauthenticated. `totalCount` isn't the list length: `memberships` also lists `INCOMPLETE` (#2375). Summed group counts double-count members: use `proNetwork { networkAnalytics }` (#2175).
- Run the real path once: events.wordpress.org has no token, so `Meetup_Client` sends an empty bearer and counts read 0 (#2175).
- New `Meetup_Client` callers must return on `has_errors()`: after a refused refresh, `maybe_reset_oauth_token()` deletes Central's shared token. Reproduce with an expired token, `oauth2/access` stubbed to `invalid_grant`, `MEETUP_OAUTH_*` set. Every client hooks the reset globally, and a mid-run 401 `auth_fail` triggers it too.
- Importing live data locally, from a throwaway mu-plugin: a fake token via `pre_site_option_meetup_access_token`; `pre_http_request` forwarding `gql-ext` without auth and blocking other Meetup URLs; the real client inside `wcorg_meetup_import_pre_fetch` and `…_pre_fetch_group` with the exact queries; other `…_pre_fetch_*` empty, but give organizers one edge. Import into a throwaway `create_group_site()`.
- A series keeps its first date's Meetup ID: a lookup that drops that match must still cover the date when its start moved (Meetup or the event form), or it imports a duplicate. Drive `plan_events()` with a moved start (#2616).
- Published events' recurrence can't change in the event form (`$schedule_editable`), so "organizer turned Repeats off" isn't a state of an imported series (#2616).
- `_wporg_meetup_event_id` is on every imported event, series and upcoming ones too, whose RSVPs are native: don't use it to mean "RSVPs came from Meetup" (#2558).
- Importers finding earlier work by recorded IDs must keep recording them on the skip path (#2300/#2303): rerun with the first IDs gone, over what the deployed importer wrote.
- Import and fix land in one second in fast tests: backdate (#2336, #2338).

## Network Admin tools

- `grant_super_admin()` throws in the Groups Network suite once `phpunit-database-testcase.php` has truncated `sitemeta`; a filtered run passes. Set `$GLOBALS['super_admins']` and run CI's suite pair `WordCamp Groups Network,WordCamp MU Plugins` (#2611).

## groups-site theme and blocks

- Blocks register from `build/`: mutate the built `render.php`.
- Blocks inside `core/post-template` get only `postId`/`postType` context, never `queryId`; `wp:pattern` drops context too. A test building `new WP_Block( $parsed, array( 'queryId' => 1 ) )` proves nothing: render the real front page and look at the event cards (#2593).
- `custom.css` is versioned by mtime, so same-second worktrees share a `?ver=`: fetch with `cache: 'reload'` and check the rule.
- Nav bar: insetting moves content, not the sticky W logo (#2447); `archive.html` stays at the gutter; RTL needs `inset-inline-start`; scope to `.wp-block-wporg-local-navigation-bar` (the global header's logo shares the class).
- RTL test: a query-gated stub setting `$wp_locale->text_direction` on `init` and `wp_styles()->text_direction` on `wp_enqueue_scripts`.
- Breadcrumbs start with text only on a group home and `/group/`; elsewhere a padded link. Compare text `Range`s, on both kinds of page (#2458).
- The editor loads every pattern file: a GatherPress-backed helper fatals it with GatherPress off. Check `wp --skip-plugins=gatherpress eval 'include "<pattern>";'` (#2457).
- Patterns cache by theme `Version` for 30 min: `wp_get_theme()->delete_pattern_cache()`; production needs a `Version` bump.
- Site Editor saves inline `wp:pattern` attributes, so pattern changes miss saved templates: filter `render_block_data` (#2452). Saves run kses: `<input>` in `wp:html` is lost (#2515).

## Cleanup

- `wp site delete` leaves `wc_<id>_gatherpress_occurrence*` tables: drop them.
- Deleted RSVP comments stay in the `gatherpress_rsvp_<post_id>` transient: delete it.
- A trashed venue's term stays `…__trashed` after untrash: use fresh venues; delete terms by ID.
