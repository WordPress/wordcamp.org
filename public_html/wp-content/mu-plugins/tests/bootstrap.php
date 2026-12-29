<?php

namespace WordCamp\Tests;

if ( 'cli' !== php_sapi_name() ) {
	return;
}

/**
 * Load the plugins that we'll need to be active for the tests
 */
function manually_load_plugins() {
	define( 'WORDCAMP_ENVIRONMENT', 'local' );
	define( 'NOBLOGREDIRECT',       'https://central.wordcamp.test' );
	define( 'SANDBOX_SLACK_USERNAME',                'UABCD1234' );
	define( 'WORDCAMP_LOGS_SLACK_CHANNEL',           '#logs' );
	define( 'WORDCAMP_LOGS_GUTENBERG_SLACK_CHANNEL', '#logs-gutenberg' );
	define( 'WORDCAMP_LOGS_JETPACK_SLACK_CHANNEL',   '#logs-jetpack' );

	define( 'DISALLOW_UNFILTERED_HTML', true );
	define( 'DISALLOW_FILE_MODS',       true );
	define( 'DISALLOW_FILE_EDIT',       true );

	// This isn't called by default when running tests because it's a `SHORTINIT` context.
	ms_upload_constants();

	require_once dirname( dirname( __DIR__ ) ) . '/sunrise.php';
	require_once dirname( dirname( __DIR__ ) ) . '/sunrise-events.php';

	require_once dirname( __DIR__ ) . '/3-helpers-misc.php';
	require_once dirname( __DIR__ ) . '/site-url-history.php';
	require_once dirname( __DIR__ ) . '/0-error-handling.php';
	require_once dirname( __DIR__ ) . '/wordcamp/lets-encrypt-helper.php';
	require_once dirname( __DIR__ ) . '/latest-site-hints.php';
	require_once dirname( __DIR__ ) . '/dangling-hosts.php';
	require_once dirname( __DIR__ ) . '/trusted-deputy-capabilities.php';
	require_once dirname( __DIR__ ) . '/wcorg-subroles.php';
	require_once dirname( __DIR__ ) . '/wcorg-network-theme-control.php';
	require_once dirname( __DIR__ ) . '/jetpack-tweaks/import-meta.php';
	require_once dirname( __DIR__ ) . '/importer-tweaks.php';
	require_once dirname( __DIR__ ) . '/sponsor-agreements.php';
	require_once dirname( __DIR__ ) . '/pingbacks.php';
	require_once dirname( __DIR__ ) . '/script-translations.php';
	require_once dirname( __DIR__ ) . '/security.php';
	require_once dirname( __DIR__ ) . '/attachment-parents.php';
	require_once dirname( __DIR__ ) . '/list-screens.php';
	require_once dirname( __DIR__ ) . '/page-cache.php';
}

tests_add_filter( 'muplugins_loaded', __NAMESPACE__ . '\manually_load_plugins' );
