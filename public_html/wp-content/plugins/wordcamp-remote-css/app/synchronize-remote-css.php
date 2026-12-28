<?php

namespace WordCamp\RemoteCSS;
use WordCamp\Jetpack_Tweaks;
use WordCamp\Logger;
use Exception;

defined( 'WPINC' ) || die();

/**
 * Synchronizes the local safe/cached copy of the CSS with the canonical, remote source.
 *
 * @todo Minification was removed from Jetpack 4.2.2, but will probably be added back in the future. Once it is,
 *       make sure that it's being run here.
 *
 * @param string $remote_css_url
 */
function synchronize_remote_css( $remote_css_url ) {
	$unsafe_css = fetch_unsafe_remote_css( $remote_css_url );
	$safe_css   = Jetpack_Tweaks\sanitize_unsafe_css( $unsafe_css );

	save_safe_css( $safe_css );
	update_option( OPTION_LAST_UPDATE, time() );
}

/**
 * Fetch the unsafe CSS from the remote server
 *
 * @param string $remote_css_url
 *
 * @throws Exception If the response body could not be retrieved for any reason.
 *
 * @return string
 */
function fetch_unsafe_remote_css( $remote_css_url ) {
	$response = wp_remote_get(
		$remote_css_url,
		array(
			'user-agent'         => USER_AGENT,
			'reject_unsafe_urls' => true,
		)
	);

	if ( is_wp_error( $response ) ) {
		Logger\log( 'request_error', compact( 'remote_css_url', 'response' ) );
		throw new Exception( $response->get_error_message() );
	}

	$response_code = (int) wp_remote_retrieve_response_code( $response );

	if ( ! in_array( $response_code, array( 200, 301, 302, 303, 307, 308 ), true ) ) {
		Logger\log( 'invalid_response_code', compact( 'remote_css_url', 'response' ) );

		throw new Exception( sprintf(
			__( 'The remote server responded with status code <code>%d</code>, which is not valid.', 'wordcamporg' ),
			$response_code
		) );
	}

	return apply_filters( 'wcrcss_unsafe_remote_css', wp_remote_retrieve_body( $response ), $remote_css_url );
}

/**
 * Save the safe CSS
 *
 * @param string $safe_css
 */
function save_safe_css( $safe_css ) {
	$post               = get_safe_css_post();
	$post->post_content = $safe_css;

	/*
	 * We don't want KSES running because it will mangle valid CSS. For example, `body > div { color: red; }` will
	 * become `body &gt; div { color: red; }`. It's also not necessary, since we've already sanitized the CSS.
	 */
	kses_remove_filters();
	wp_update_post( $post );
	kses_init();
}
