const { defineConfig, devices } = require( '@playwright/test' );
const { loadDotEnv, siteOrigin } = require( './tests/e2e/utils/env' );

// The dev stack's host bindings are overridable via `.env` (see
// `.env.example`), so the target origin is derived rather than hardcoded.
loadDotEnv();

/**
 * E2E config for the Groups/GatherPress front-end integration.
 *
 * Assumes the local dev stack (`docker compose up`) is already running with
 * GatherPress installed and active on the groups network — see the
 * groups-gatherpress-compat-test skill for setup steps. This config does not
 * start a webServer itself; it targets the existing dev site.
 */
module.exports = defineConfig( {
	testDir: 'tests/e2e',
	fullyParallel: true,
	forbidOnly: !! process.env.CI,
	retries: process.env.CI ? 2 : 0,
	// The CI runner has 4 CPUs; Playwright's default of half of them leaves the specs on 2 workers.
	workers: process.env.CI ? 4 : undefined,
	reporter: process.env.CI ? [ [ 'github' ], [ 'list' ] ] : 'list',
	use: {
		// Trailing slash matters: Playwright/URL resolution treats a
		// leading-slash path in `page.goto()` as relative to the origin
		// root, not to this path — specs must use relative paths without a
		// leading slash (e.g. `page.goto( 'members/' )`, not `'/members/'`)
		// or they'll silently drop the `/group/sunshine-coast-qld` prefix.
		baseURL: `${ siteOrigin() }/group/sunshine-coast-qld/`,
		// The local dev cert is self-signed (matches the `-k` flag used
		// throughout the project's curl-based test plans).
		ignoreHTTPSErrors: true,
		// 'on-first-retry' only captures starting from the first retry --
		// for a flaky test that recovers, that's the attempt that PASSED,
		// leaving nothing to actually debug the failure with (see #1883).
		// 'retain-on-failure' traces every attempt and keeps the ones that
		// failed, whichever attempt number that is.
		trace: 'retain-on-failure',
	},
	projects: [
		// Logs in once per test account; the specs reuse the saved sessions.
		{
			name: 'setup',
			testMatch: /auth\.setup\.js/,
		},
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
			dependencies: [ 'setup' ],
		},
	],
} );
