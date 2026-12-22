# WordPress and WordCamp traps

## Tests that lie

- `wp_safe_redirect(); exit;` reached through `go_to()` dies: PHPUnit exits 0 and skips the rest. Compare test counts; make `wp_redirect` throw `WPDieException` (`test-require-login.php`) in every test on the route (#2225). For `wp_send_json()`, filter `wp_doing_ajax` and `wp_die_ajax_handler` (`as_ajax_request()`) (#2203).
- E2E may run a stale Gutenberg (CI caches the zip as version `999`): look for "Downloading wordpress-plugin/gutenberg" (#2364).
- wp-admin functions exist under PHPUnit, so front-end "not a valid callback" fatals don't reproduce there: `has_action()` plus a real request. A fatal in `wp_print_media_templates()` hides in `<script type="text/html">`: check the response ends `</html>` (#2362).
- `delete_with_user => false` covers only `wp_delete_user()`; `wpmu_delete_user()` deletes posts network-wide: test that path (#2327). Groups Network suite: pin `$GLOBALS['super_admins']`.
- `LIMIT 1` counts hide a second row; fixtures at a fixed UTC hour flip after it (#2410).

## Core

- List tables: the screen and `load-edit.php` hooks read `$_REQUEST['post_type']`, the query reads `$_GET`. A `post__in` scope must survive a POSTed `post_type`; the split itself leaks other types' titles to contributors (core: keep it out of public text). `p`/`page_id`/`attachment_id` redirect first; use `subpost_id`. Always-active plugins (`wcorg-network-plugin-control.php`) can be off locally: activate before calling a route dead.
- After `switch_to_blog()`, registrations stay the origin's (PHPUnit can't see it):
  - Central → camp: no `wcb_*` taxonomies; term writes return `invalid_taxonomy`.
  - Events network: `wcpt-*` statuses unregistered, so `WP_Query` counts every camp (#2175): print `$query->request`.
  - Groups root: the `gatherpress_event` rewrite slug stays `event`; each site uses its own `events_url` (#2277).
  - Group → store site (47): `get_attached_file()` points at a missing path, so file checks fail open (#2324).
- `term_exists()` tries slug before name; `wp_insert_term()` rejects only duplicate names. Use `sanitize_title()`.
- Same hook and priority run in load order: check `wp-settings.php`.
- Core's 404 slug guessing can match fixtures (`flyer-review-…` swallowed `…/flyer/`).
- Pingbacks: 7.1 disables `pingback.ping` outside production (filter `wp_should_disable_pings_for_environment`). The source must resolve publicly (`example.com`, stubbed); unhook `check_comment_flood_db` for reruns, `xmlrpc_pingback_error` to see real faults. Camps close comments at 30 days; on a non-default port, include it. `mt.getTrackbackPings` lists only trackbacks. Also test via `system.multicall`.

## Translations

- `wp_get_available_translations()` without `GLOTPRESS_LOCALES_PATH` calls api.wordpress.org per uncached request, PHPUnit included: count with a `pre_http_request` logger (#2422). `WP_Locale_Switcher` fixes languages at boot; WP-CLI ignores profile locales mid-run.
- `wordcamporg` strings follow `get_user_locale()`, not `determine_locale()`.
- Regexes over translated output match only English: test another `.po`, or build the needle with `__()`.
- Text-domain renames: grep the merge for the retired domain.

## Camps and trackers

- Loops over camps: check what they select. `post_status => any` is every camp since 2006 (all local ones are past). Groups are network 4: `get_current_network_id()` with `--url=events.wordpress.org` finds none (#2231).
- A field added to `get_required_fields( 'scheduled' )` applies on every save: events without it drop status on next edit (#2246). Ask for a backfill or a transition-only check.
- `disabled` wcpt fields post nothing: `$_POST` checks see them empty for non-wranglers. Local `contributorrole` (6) has every wrangler subrole. Mentor fixture: `authorrole` (5) as a Central contributor.
- A seeded `wordcamp` post needs a `URL` passing `url_matches_expected_format()` (`https://campus.wordpress.test/<slug>/`), or saves `wp_die()`.
- Campus Connect applications never run `WordCamp_Admin` hooks: drive `create_campus_connect_tracker()` (#2249).
- MES treats a copy as edited when `post_modified !== post_date`, but drafts reset `post_date` each save: Push to Active Camps overwrites edited drafts.
- A new `wordcamp/*` block shows in the editor only if added to `WordCampBlocks` on `init`, with no screen check.
- Block-theme camps wrap posts in `mu-plugins/theme-templates/block-templates/`, outside the password form: switch a camp to `twentytwentyfour` to test.
- Seattle and Shiny New 2023 use uninstalled `twentytwenty` with Coming Soon on: switch to `campsite-2017`.
- No local camp has sessions. Speaker Feedback: seed a published `wcb_session` (`_wcpt_session_type=session`, past `_wcpt_session_time`); form at `…/session/<slug>/feedback/`.
