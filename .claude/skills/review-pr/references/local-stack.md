# Local stack

```bash
# PHPUnit suite (names in phpunit.xml.dist)
docker exec wordcamporg-phpunit_wp-1 bash -lc 'cd /app && phpunit --testsuite "<suite>"'
# Changed-lines PHPCS as CI. Bare branch name: origin/production scans nothing and exits 0
BASE_REF=production php .github/bin/phpcs-branch.php
# Workspace; build/ is gitignored, rebuild after every checkout
cd public_html/wp-content/mu-plugins/<workspace> && npm run build && npm test
# PHP in the container via stdin (root-file writes go stale on virtiofs)
docker compose exec -T wordcamp.test wp eval-file - --url=<site> < script.php
# Language behaviour at the shipping PHP
docker compose exec -T phpunit_wp php -r '<snippet>'
# Login cookie: wordpress_logged_in_ + COOKIEHASH (`wp eval 'echo LOGGED_IN_COOKIE;'`)
docker compose exec -T wordcamp.test wp eval 'echo wp_generate_auth_cookie( <id>, time() + 3600, "logged_in" );' --url=<site>
# Raw response
curl -ksi https://<site>/<path> | head -40
# Database (collation decides comparisons)
docker compose exec -T wordcamp.db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -t wordcamp_dev -e "<query>"'
```

- An older cookie on a narrower path, or a stray `wordpress_sec_` (read first over HTTPS), wins: expire it and check the toolbar. wp-admin also needs `secure_auth`, set as SECURE_AUTH_COOKIE on `path=/wp-admin`.

## Worktrees and containers

- Review in a `git worktree`. `cp -cR` in the gitignored deps: `public_html/mu`, `wp-config.php`, `wp-cli.yml`, `mu-plugins/vendor`, `mu-plugins-private`, ignored plugins and themes (`git status --ignored`), `build/` dirs (then rebuild), and each workspace's `node_modules` before its first build (else Jest resolves the root's packages).
- Bind mounts need every mountpoint pre-created ("outside of rootfs"); `rmdir` the empty dirs Docker leaves in the main checkout. Run phpcs from main's `vendor/bin` with the worktree's `phpcs.xml.dist`.
- Subagents share the scratchpad and `rm` their own paths there: keep your scripts, overrides and logs in a sibling dir of the scratchpad.
- Throwaway stubs go in `mu-plugins/sandbox-functionality.php` (gitignored, auto-loaded).
- Serve a worktree from a second `wordcamp-test-local` container on `wordcamporg_default` (`-p <free port>:443`, shared DB); `curl --resolve events.wordpress.test:<port>:127.0.0.1`. Cookies ignore ports: destroy those sessions (`WP_Session_Tokens::destroy()`) after. One plugin changed: mount just it over main. `docker run` needs `--entrypoint bash` and `.docker/local`.
- PHPUnit on a worktree: a second phpunit container with its own `DB_NAME` (`wp-tests-config.php` copy) and a writable `.docker/test_suite` copy. A fresh `mariadb:12.0` needs `--skip-ssl`. Never two runs on one test DB: the first exits 0 on missing tables.
- PR folders mounted over a main checkout behind `origin/production` fail untouched tests: mount from a worktree at the PR's base.
- 80/443 held by another stack: don't stop it. Keep an existing repo-root `.env` and use its ports. With none, create one setting `WORDCAMP_HTTP_PORT` and `WORDCAMP_HTTPS_PORT` to free ports, and delete only a `.env` you created.
- nginx times out at 60s, then 502s "no live upstreams" for ~10s: the stack, not the PR.
- `up -d` with a different `-f` set recreates the container and wipes its `/tmp`: keep snapshots on the host.
- opcache revalidates every 2s: wait after swapping a file before concluding the old code doesn't reproduce either.

## PHPUnit, local vs CI

- The local image runs its own PHPUnit (`/tmp/vendor`); Composer packages load only through the bootstrap autoloader. Check a red suite against `production`, alone and full, before blaming the branch.
- CI fails any run that writes to the PHP error log, deprecations included; local hides it. Reproduce: `php -d log_errors=On -d auto_prepend_file=<defines WP_DEBUG> $(command -v phpunit) …`, read "Unexpected entries". Catches `Logger\log()` codes with spaces and `wp_list_pluck()` over rows missing the key. New log lines on shared paths fire in other suites: run the full suite (#1748).
- The bootstrap requires `mu-plugins-private/wporg-mu-plugins/pub-sync/utilities/class-freescout.php`: old local copies lack it (empty placeholder, delete after). CI installs the latest `wporg-mu-plugins`, so upstream can redden CI alone: mount its `build` branch file (#2320).

## Versions, data, WP-CLI

- Local core lags production (`?ver=` on `wp-includes` assets): check loading/`fetchpriority` claims against production's anonymous HTML.
- Containers run `C.UTF-8` with no `en_US.UTF-8`: `iconv` TRANSLIT bugs show only on macOS PHP or under `setlocale( LC_CTYPE, 'C' )` (#2439).
- `wp user create --role=` adds a site membership; real accounts have none. Use `wpmu_create_user()` before judging Network Admin or My Sites.
- `wp-config.php` globals (`$trusted_deputies`, `$wcorg_subroles`) aren't global under WP-CLI: judge deputy access in the browser.
- Central sideloads fail with cURL 60: `--require` a file calling `WP_CLI::add_wp_hook( 'https_ssl_verify', '__return_false' )`.
- Can't run locally: `WCOR_Mailer::mail()` under WP-CLI (trigger from wp-admin), `wordcamp-qbo`. DomPDF works: replay with `fetch()`, check `%PDF-` and page count.
- `wp_die()` returns 500 and logs nothing: log through `wp_die_handler` and a shutdown function.

## Putting things back

- Delete seeds by recorded ID, never title or date.
- `wp theme activate` moves widgets and writes `theme_mods_*` both ways: restore `sidebars_widgets` from the snapshot, drop the snapshot and new mods. A theme outside WP-CLI's roots: set `template`/`stylesheet` directly, then delete the `theme_mods_<new>` the first render writes.
