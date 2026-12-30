<?php
/**
 * A group's own sponsors (#2659).
 *
 * Most groups have at least one local sponsor, often the venue, and need to
 * credit them. Organizers manage the list on the settings screen's Sponsors
 * tab, and the `wporg/sponsors` block shows it ahead of the network's global
 * sponsors (see `sponsors.php`), on the group home and on event pages.
 *
 * The list is per-site data, so unlike the global sponsors it's a plain site
 * option read in the current site's context: no `switch_to_blog()`, no
 * cross-network cache.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Local_Sponsors;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings;
use function WordCamp\Groups\Frontend\Sponsors\is_oversized_original_logo;

defined( 'WPINC' ) || die();

/**
 * The option holding the group's sponsors, in display order.
 *
 * Each entry: `name`, `url`, `description`, `logo` (an attachment ID, or 0).
 */
const OPTION = 'wporg_groups_local_sponsors';

/**
 * The most sponsors a group can list.
 */
const MAX_SPONSORS = 20;

/**
 * The longest sponsor name, in characters.
 */
const MAX_NAME_LENGTH = 100;

/**
 * The longest note under a sponsor's name, in characters. Enough for
 * "Venue sponsor" or "Pizza and drinks at every meetup".
 */
const MAX_DESCRIPTION_LENGTH = 150;

/**
 * Bootstrap the feature.
 */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
}

/**
 * Register the route the Sponsors tab reads and saves through.
 */
function register_routes(): void {
	register_rest_route(
		'wporg-groups/v1',
		'/local-sponsors',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\rest_get_sponsors',
				'permission_callback' => __NAMESPACE__ . '\permissions_check',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\rest_save_sponsors',
				'permission_callback' => __NAMESPACE__ . '\permissions_check',
				'args'                => array(
					// The whole list, in order. An empty list removes every sponsor.
					'sponsors' => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => MAX_SPONSORS,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'name'        => array( 'type' => 'string' ),
								'url'         => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
								'logo'        => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
						),
					),
				),
			),
		)
	);
}

/**
 * Only organizers, who can change the group's other settings, can change its sponsors.
 */
function permissions_check(): bool {
	return current_user_can_manage_group_settings();
}

/**
 * The stored list, as saved.
 *
 * @return array<int, array{name: string, url: string, description: string, logo: int}>
 */
function get_stored_sponsors(): array {
	$stored = get_option( OPTION, array() );

	if ( ! is_array( $stored ) ) {
		return array();
	}

	$sponsors = array();

	foreach ( $stored as $sponsor ) {
		if ( ! is_array( $sponsor ) || empty( $sponsor['name'] ) ) {
			continue;
		}

		$sponsors[] = array(
			'name'        => (string) $sponsor['name'],
			'url'         => (string) ( $sponsor['url'] ?? '' ),
			'description' => (string) ( $sponsor['description'] ?? '' ),
			'logo'        => (int) ( $sponsor['logo'] ?? 0 ),
		);
	}

	return $sponsors;
}

/**
 * Check and clean a list of sponsors sent by the Sponsors tab.
 *
 * A bad entry fails the whole save rather than being dropped, so an
 * organizer never loses a sponsor, or a sponsor's link, without being told.
 *
 * @param mixed $raw The `sponsors` parameter.
 * @return array|WP_Error The list to store, or why it can't be.
 */
function sanitize_sponsors( $raw ) {
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'wporg_groups_invalid_sponsors', __( 'The sponsor list could not be read.', 'wordcamporg' ), array( 'status' => 400 ) );
	}

	if ( count( $raw ) > MAX_SPONSORS ) {
		return new WP_Error(
			'wporg_groups_too_many_sponsors',
			sprintf(
				/* translators: %d: the most sponsors a group can list. */
				__( 'A group can list up to %d sponsors.', 'wordcamporg' ),
				MAX_SPONSORS
			),
			array( 'status' => 400 )
		);
	}

	$sponsors = array();

	foreach ( array_values( $raw ) as $index => $sponsor ) {
		$position = $index + 1;

		if ( ! is_array( $sponsor ) ) {
			return new WP_Error( 'wporg_groups_invalid_sponsors', __( 'The sponsor list could not be read.', 'wordcamporg' ), array( 'status' => 400 ) );
		}

		$name = trim( sanitize_text_field( (string) ( $sponsor['name'] ?? '' ) ) );

		if ( '' === $name ) {
			return new WP_Error(
				'wporg_groups_sponsor_name_required',
				sprintf(
					/* translators: %d: the sponsor's position in the list. */
					__( 'Sponsor %d needs a name.', 'wordcamporg' ),
					$position
				),
				array(
					'status' => 400,
					'index'  => $index,
				)
			);
		}

		$raw_url = trim( (string) ( $sponsor['url'] ?? '' ) );
		$url     = '' === $raw_url ? '' : sanitize_url( $raw_url, array( 'http', 'https' ) );

		// `sanitize_url()` returns '' for anything it can't use, like
		// `javascript:`, and saving that would quietly drop the link. A
		// mistyped address it can't spot, like `htps//example.org`, comes
		// back as `http://htps//example.org`, which goes nowhere. A real
		// sponsor site has a dot in its host, so that's refused too.
		$host = '' === $url ? '' : (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( '' !== $raw_url && ( '' === $url || ! str_contains( $host, '.' ) ) ) {
			return new WP_Error(
				'wporg_groups_invalid_sponsor_url',
				sprintf(
					/* translators: %s: the sponsor's name. */
					__( 'The link for %s isn\'t a web address. Use a full address, like https://example.org/.', 'wordcamporg' ),
					$name
				),
				array(
					'status' => 400,
					'index'  => $index,
				)
			);
		}

		$logo = (int) ( $sponsor['logo'] ?? 0 );

		if ( $logo && ! wp_attachment_is_image( $logo ) ) {
			return new WP_Error(
				'wporg_groups_invalid_sponsor_logo',
				sprintf(
					/* translators: %s: the sponsor's name. */
					__( 'Choose an image from the media library for the %s logo.', 'wordcamporg' ),
					$name
				),
				array(
					'status' => 400,
					'index'  => $index,
				)
			);
		}

		$sponsors[] = array(
			'name'        => mb_substr( $name, 0, MAX_NAME_LENGTH ),
			'url'         => $url,
			'description' => mb_substr( trim( sanitize_text_field( (string) ( $sponsor['description'] ?? '' ) ) ), 0, MAX_DESCRIPTION_LENGTH ),
			'logo'        => $logo,
		);
	}

	return $sponsors;
}

/**
 * The list in the shape the Sponsors tab edits: the stored fields plus the
 * logo's preview URL.
 *
 * A logo deleted from the media library counts as none, so the tab offers to
 * choose another.
 *
 * @return array<int, array<string, mixed>>
 */
function get_form_sponsors(): array {
	return array_map(
		static function ( array $sponsor ): array {
			$logo_url = $sponsor['logo'] ? wp_get_attachment_image_url( $sponsor['logo'], 'medium' ) : false;

			$sponsor['logo']    = $logo_url ? $sponsor['logo'] : 0;
			$sponsor['logoUrl'] = (string) $logo_url;

			return $sponsor;
		},
		get_stored_sponsors()
	);
}

/**
 * GET handler.
 */
function rest_get_sponsors(): WP_REST_Response {
	return new WP_REST_Response(
		array(
			'sponsors'    => get_form_sponsors(),
			'maxSponsors' => MAX_SPONSORS,
		)
	);
}

/**
 * POST handler: replace the list.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response|WP_Error
 */
function rest_save_sponsors( WP_REST_Request $request ) {
	$sponsors = sanitize_sponsors( $request->get_param( 'sponsors' ) );

	if ( is_wp_error( $sponsors ) ) {
		return $sponsors;
	}

	if ( $sponsors ) {
		update_option( OPTION, $sponsors, false );
	} else {
		delete_option( OPTION );
	}

	return rest_get_sponsors();
}

/**
 * The group's sponsors, ready for the `wporg/sponsors` block.
 *
 * The same flat shape as the global sponsors' `prepare_sponsor()`, so the
 * block renders both lists with one loop.
 *
 * @return array<int, array<string, mixed>>
 */
function get_sponsors(): array {
	return array_map(
		static function ( array $sponsor ): array {
			$logo        = '';
			$logo_width  = 0;
			$logo_height = 0;

			if ( $sponsor['logo'] ) {
				$image = wp_get_attachment_image_src( $sponsor['logo'], 'medium' );

				if ( $image && ! is_oversized_original_logo( $sponsor['logo'], $image ) ) {
					list( $logo, $logo_width, $logo_height ) = $image;

					// See `prepare_sponsor()`: these mean broken metadata.
					if ( $logo_width < 2 || $logo_height < 2 ) {
						$logo_width  = 0;
						$logo_height = 0;
					}
				}
			}

			return array(
				'name'        => $sponsor['name'],
				'description' => $sponsor['description'],
				'url'         => $sponsor['url'],
				'logo'        => (string) $logo,
				'logo_width'  => (int) $logo_width,
				'logo_height' => (int) $logo_height,
			);
		},
		get_stored_sponsors()
	);
}
