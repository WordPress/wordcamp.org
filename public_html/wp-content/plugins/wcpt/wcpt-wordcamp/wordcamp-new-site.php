<?php

// PHPCS note: Nonces are verified in Event_Admin::metabox_save (if applicable), we don't need to re-verify.
// phpcs:disable WordPress.WP.CapitalPDangit -- This has false positives on all the `events.wordpress.org` URLs in this file.

use \WordCamp\Logger;

use function WordCamp\Sunrise\{ get_top_level_domain, get_domain_network_id };

use const WordCamp\Sunrise\{ PATTERN_CITY_SLASH_YEAR_DOMAIN_PATH, PATTERN_CITY_YEAR_TYPE_PATH, PATTERN_CITY_PATH };

class WordCamp_New_Site {
	protected $new_site_id;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->new_site_id = false;

		add_action( 'wcpt_metabox_value',     array( $this, 'render_site_url_field'  ), 10, 3 );
		add_action( 'wcpt_metabox_save',      array( $this, 'save_site_url_field'    ), 10, 3 );
		add_action( 'wcpt_metabox_save_done', array( $this, 'maybe_create_new_sites' ), 10, 1 );
		add_action( 'wcpt_metabox_save_done', array( $this, 'maybe_push_mes'         ), 10, 1 );
	}

	/**
	 * Render the URL field
	 *
	 * @action wcpt_metabox_value
	 *
	 * @param string $key
	 * @param string $field_type
	 * @param string $object_name
	 */
	public function render_site_url_field( $key, $field_type, $object_name ) {
		global $post_id;

		if (
			'wc-url' != $field_type ||
			! in_array( $key, array( 'URL', 'Secondary Site' ) )
		) {
			return;
		}

		$is_primary_site = ( 'URL' === $key );

		$event_subtype = get_post( $post_id )->event_subtype ?: 'wordcamp';
		$city          = sanitize_title_with_dashes( get_post( $post_id )->Location ?: 'city' );

		if ( $is_primary_site ) {
			$placeholder = 'https://' . $city . '.wordcamp.org/' . wp_date( 'Y' ) . '/';
			if ( 'other' === $event_subtype ) {
				$placeholder = 'https://events.wordpress.org/city/' . wp_date( 'Y' ) . '/type/';
			} elseif ( 'campusconnect' === $event_subtype ) {
				$placeholder = 'https://events.wordpress.org/campusconnect/' . wp_date( 'Y' ) . '/' . $city . '/';
			} elseif ( 'student-club' === $event_subtype ) {
				$placeholder = 'https://campus.wordpress.org/' . $city . '/';
			}
		} else {
			$placeholder = 'https://' . $city . '.wordcamp.org/' . wp_date( 'Y' ) . '-locale/';
			if ( 'other' === $event_subtype ) {
				$placeholder = 'https://events.wordpress.org/' . $city . '/' . wp_date( 'Y' ) . '/type/';
			} elseif ( 'campusconnect' === $event_subtype ) {
				$placeholder = 'https://campus.wordpress.org/' . $city . '/';
			}
		}

		if ( $is_primary_site ) {
			$value = get_post_meta( $post_id, $key, true );
			$this->_render_site_url_field( $post_id, $key, $field_type, $object_name, $value, $placeholder, $is_primary_site );
		} else {
			// Multiple.
			$values = get_post_meta( $post_id, $key ) ?: [ '' ]; // At least one value.
			foreach ( $values as $i => $value ) {
				$key = $value ?: $i;
				$this->_render_site_url_field( $post_id, $key, $field_type, "{$object_name}[{$key}]", $value, $placeholder );
			}

			// Render the 'Add another' link.
			echo '<a class="add" style="display: block; cursor: pointer">+ Add</a>';
		}
	}

	/**
	 * Render the site URL field input
	 *
	 * @param int    $post_id      The WordCamp post ID.
	 * @param string $key          The meta key.
	 * @param string $field_type   The field type.
	 * @param string $object_name  The name of the object.
	 * @param string $value        The current value of the field.
	 * @param string $placeholder  The placeholder text for the input.
	 */
	public function _render_site_url_field( $post_id, $key, $field_type, $object_name, $value, $placeholder ) {
		?>
		<input
			type="text"
			size="36"
			class="field-wc-url-input"
			name="<?php echo esc_attr( $object_name ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			data-orig-value="<?php echo esc_attr( $value ); ?>"
			placeholder="<?php echo esc_attr( $placeholder ); ?>"
		/>

		<?php
		if ( ! current_user_can( 'manage_sites' ) ) {
			return;
		}

		// Add the checkbox to create the site, if applicable.
		$url        = $value;
		$url        = wp_parse_url( filter_var( $url, FILTER_VALIDATE_URL ) );
		$valid_url  = isset( $url['host'], $url['path'] );
		$network_id = $valid_url ? get_domain_network_id( $url['host'] ) : false;
		$we_host_it = $valid_url && 'doaction.org' !== $url['host'];
		?>

		<?php if ( $valid_url && $we_host_it && domain_exists( $url['host'], $url['path'], $network_id ) ) : ?>
			<?php
				$blog_details = get_blog_details(
					array(
						'domain' => $url['host'],
						'path'   => $url['path'],
					),
					true
				);
				$edit_url     = add_query_arg( 'id', $blog_details->blog_id, get_network_specific_network_url( $network_id, 'site-info.php' ) );
			?>

			<a target="_blank" href="<?php echo esc_url( $edit_url ); ?>">Edit</a> |
			<a target="_blank" href="<?php echo esc_url( $blog_details->siteurl ); ?>/wp-admin/">Dashboard</a> |
			<a target="_blank" href="<?php echo esc_url( $blog_details->siteurl ); ?>">Visit</a>

		<?php elseif ( $we_host_it ) : ?>
			<?php $checkbox_id = wcpt_key_to_str( 'create-site-in-network-' . $object_name, 'wcpt_' ); ?>

			<label for="<?php echo esc_attr( $checkbox_id ); ?>">
				<input id="<?php echo esc_attr( $checkbox_id ); ?>" class="create-site-checkbox" type="checkbox" name="<?php echo esc_attr( $checkbox_id ); ?>" />
				Create site in network
			</label>
		<?php endif; // Domain exists. ?>

		<?php if ( $valid_url && ! self::url_matches_expected_format( $url['host'], $url['path'], $post_id ) ) : ?>
			<br /><br />

			<span class="notice notice-large notice-warning">
				Warning: This URL doesn't match the expected format. It should be either <code>city.wordcamp.org/year/</code> or <code>events.wordpress.org/city/year/type/</code>.
			</span>
		<?php endif;
	}

	/**
	 * Save the URL field value
	 *
	 * @param string $key
	 * @param string $field_type
	 * @param int    $wordcamp_id
	 */
	public function save_site_url_field( $key, $field_type, $wordcamp_id ) {
		global $switched;

		// No updating if the blog has been switched.
		if ( $switched || did_action( 'wcpt_metabox_save_done' ) > 1 ) {
			return;
		}

		$is_primary_site  = ( 'URL' === $key );
		$field_name       = wcpt_key_to_str( $key, 'wcpt_' );
		$site_id_meta_key = $is_primary_site ? '_site_id' : '_secondary_site_id';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		if ( ! in_array( $key, array( 'URL', 'Secondary Site' ) ) || 'wc-url' !== $field_type || ! isset( $_POST[ $field_name ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		if ( empty( $_POST[ $field_name ] ) ) {
			delete_post_meta( $wordcamp_id, $key );
			delete_post_meta( $wordcamp_id, $site_id_meta_key );
			return;
		}

		$validate_url       = static function ( $url ) use ( $wordcamp_id, $key ) {
			$url = str_starts_with( $url, 'http' ) ? $url : 'http://' . $url;
			$url = set_url_scheme( esc_url_raw( $url ), 'https' );

			$url = filter_var( $url, FILTER_VALIDATE_URL );

			if ( ! $url ) {
				return false;
			}

			$url        = trailingslashit( $url );
			$parsed_url = wp_parse_url( $url );

			if ( ! self::url_matches_expected_format( $parsed_url['host'], $parsed_url['path'], $wordcamp_id ) ) {
				wp_die(
					"The URL doesn't match the expected format. It should be either <code>city.wordcamp.org/year/</code>, <code>events.wordpress.org/city/year/type/</code>, or <code>campus.wordpress.org/campus-name/</code>.",
					'',
					array( 'back_link' => true )
				);
			}

			$url = esc_url( $url );

			// Normalised so that a save which leaves the field alone is always allowed through.
			$stored_urls = array_map(
				static function ( $stored_url ) {
					return esc_url( trailingslashit( set_url_scheme( $stored_url, 'https' ) ) );
				},
				(array) get_post_meta( $wordcamp_id, $key, false )
			);

			// Unless its site is already another event's.
			if ( self::url_names_another_events_site( $url, $wordcamp_id ) ) {
				$stored_urls = array();
			}

			if ( ! in_array( $url, $stored_urls, true ) && ! current_user_can( 'wordcamp_wrangle_wordcamps' ) ) {
				// Site creation needs `manage_sites`, so anyone else naming a live site is aiming `_site_id` at another event's.
				if ( self::url_names_an_existing_site( $url ) ) {
					wp_die(
						'That URL already belongs to a site on the network. Update it, or ask a WordCamp wrangler for help.',
						'',
						array( 'back_link' => true )
					);
				}

				// The site doesn't exist yet, but two events waiting on the same URL would both resolve to it.
				if ( self::url_is_claimed( $url, $wordcamp_id ) ) {
					wp_die(
						'That URL is already in use by another event. Update it, or ask a WordCamp wrangler for help.',
						'',
						array( 'back_link' => true )
					);
				}
			}

			return $url;
		};
		$find_existing_site = static function ( $url ) {
			if ( ! $url ) {
				return false;
			}

			$parsed_url = wp_parse_url( $url );
			$network_id = get_domain_network_id( $parsed_url['host'], $parsed_url['path'] );

			return domain_exists( $parsed_url['host'], $parsed_url['path'], $network_id );
		};

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		$url = $_POST[ $field_name ] ?? '';
		if ( is_array( $url ) ) {
			$urls = array_filter( array_map( $validate_url, $url ) ); // Remove any invalid URLs.

			// Store the URLs, as individual post meta values for query purposes.
			$existing_stored_urls = get_post_meta( $wordcamp_id, $key, false );
			foreach ( array_diff( $urls, $existing_stored_urls ) as $new_url ) {
				add_post_meta( $wordcamp_id, $key, esc_url( $new_url ) );
			}
			foreach ( array_diff( $existing_stored_urls, $urls ) as $old_url ) {
				delete_post_meta( $wordcamp_id, $key, esc_url( $old_url ) );
			}

			// Now, find the matching sites for those URLs.
			$existing_site_ids      = array_filter( array_map( $find_existing_site, $urls ) );
			$existing_stored_values = get_post_meta( $wordcamp_id, $site_id_meta_key, false );
			foreach ( array_diff( $existing_site_ids, $existing_stored_values ) as $new_site_id ) {
				add_post_meta( $wordcamp_id, $site_id_meta_key, absint( $new_site_id ) );
			}
			foreach ( array_diff( $existing_stored_values, $existing_site_ids ) as $old_site_id ) {
				delete_post_meta( $wordcamp_id, $site_id_meta_key, absint( $old_site_id ) );
			}
		} else {
			$url = $validate_url( $url );

			// Store it.
			update_post_meta( $wordcamp_id, $key, esc_url( $url ) );

			// Find the Site ID for the URL.
			$existing_site_id = $find_existing_site( $url );

			if ( $existing_site_id ) {
				update_post_meta( $wordcamp_id, $site_id_meta_key, absint( $existing_site_id ) );
			} else {
				delete_post_meta( $wordcamp_id, $site_id_meta_key );
			}
		}
	}

	/**
	 * Check if the given URL matches the expected format.
	 *
	 * @param string $domain
	 * @param string $path
	 * @param int    $wordcamp_id
	 *
	 * @return bool
	 */
	public static function url_matches_expected_format( $domain, $path, $wordcamp_id ) {
		$tld                            = get_top_level_domain();
		$last_permitted_external_domain = 2341;
		$external_domain_exceptions     = array( 169459 );
		$is_external_domain             = ! preg_match( "@ \.wordcamp\.$tld | \.buddycamp\.$tld | events\.wordpress\.$tld | campus\.wordpress\.$tld @ix", $domain );
		$can_have_external_domain       = $wordcamp_id <= $last_permitted_external_domain || in_array( $wordcamp_id, $external_domain_exceptions );

		// DoAction is not hosted within the WordCamp infrastructure, so can have an external domain.
		if ( 'doaction.org' === $domain ) {
			$can_have_external_domain = true;
		}

		if ( $is_external_domain && $can_have_external_domain ) {
			// Many old camps had external websites.
			return true;
		}

		if ( "events.wordpress.$tld" === $domain ) {
			$match = preg_match( PATTERN_CITY_YEAR_TYPE_PATH, $path );
		} elseif ( "campus.wordpress.$tld" === $domain ) {
			$match = preg_match( PATTERN_CITY_PATH, $path );
		} else {
			$match = preg_match( PATTERN_CITY_SLASH_YEAR_DOMAIN_PATH, $domain . $path );
		}

		return 1 === $match;
	}

	/**
	 * Check if a URL names a site that already exists on the network.
	 *
	 * @param string $url The normalised URL being saved.
	 *
	 * @return bool
	 */
	protected static function url_names_an_existing_site( $url ) {
		$parsed_url = wp_parse_url( $url );

		if ( ! isset( $parsed_url['host'], $parsed_url['path'] ) ) {
			return true;
		}

		return (bool) domain_exists( $parsed_url['host'], $parsed_url['path'], get_domain_network_id( $parsed_url['host'], $parsed_url['path'] ) );
	}

	/**
	 * Check if a URL has already been claimed by a different event post.
	 *
	 * Callers reject URLs that name an existing site first, so nothing can be pointing a `_site_id` at it yet.
	 *
	 * @param string $url         The normalised URL being saved.
	 * @param int    $wordcamp_id The event post being saved.
	 *
	 * @return bool
	 */
	protected static function url_is_claimed( $url, $wordcamp_id ) {
		// Expanded rather than normalising the stored side, which would mean loading every event's URL meta.
		$url_variants = array();

		foreach ( array( 'https', 'http' ) as $scheme ) {
			$variant        = set_url_scheme( $url, $scheme );
			$url_variants[] = $variant;
			$url_variants[] = untrailingslashit( $variant );
		}

		return self::another_event_has_meta( $wordcamp_id, array( 'URL', 'Secondary Site' ), array_values( array_unique( $url_variants ) ) );
	}

	/**
	 * Check if a URL names a site that a different event post is mapped to, and this one isn't.
	 *
	 * @param string $url         The normalised URL being saved.
	 * @param int    $wordcamp_id The event post being saved.
	 *
	 * @return bool
	 */
	protected static function url_names_another_events_site( $url, $wordcamp_id ) {
		$parsed_url = wp_parse_url( $url );
		$site_id    = absint( domain_exists( $parsed_url['host'], $parsed_url['path'], get_domain_network_id( $parsed_url['host'], $parsed_url['path'] ) ) );
		$site_keys  = array( '_site_id', '_secondary_site_id' );

		if ( ! $site_id ) {
			return false;
		}

		foreach ( $site_keys as $site_key ) {
			if ( in_array( $site_id, array_map( 'absint', get_post_meta( $wordcamp_id, $site_key, false ) ), true ) ) {
				return false;
			}
		}

		return self::another_event_has_meta( $wordcamp_id, $site_keys, array( $site_id ) );
	}

	/**
	 * Check if an event post other than the given one has one of the given meta values.
	 *
	 * @param int      $wordcamp_id The event post to leave out.
	 * @param string[] $keys        The meta keys.
	 * @param array    $values      The meta values.
	 *
	 * @return bool
	 */
	protected static function another_event_has_meta( $wordcamp_id, $keys, $values ) {
		return (bool) get_posts( array(
			'post_type'      => WCPT_POST_TYPE_ID,

			// Not `any`, which would exclude trashed events -- their sites outlive the post.
			'post_status'    => array_merge(
				array_keys( WordCamp_Loader::get_post_statuses() ),
				array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' )
			),

			'posts_per_page' => 1,
			'fields'         => 'ids',
			'post__not_in'   => array( $wordcamp_id ),
			'cache_results'  => false,

			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only runs when an event's URL is saved.
			'meta_query'     => array(
				array(
					'key'     => $keys,
					'value'   => $values,
					'compare' => 'IN',
				),
			),
		) );
	}

	/**
	 * Maybe create a new site in the network
	 *
	 * @param int $wordcamp_id
	 */
	public function maybe_create_new_sites( $wordcamp_id ) {
		$wordcamp = get_post( $wordcamp_id );

		if ( ! $wordcamp instanceof WP_Post || WCPT_POST_TYPE_ID !== $wordcamp->post_type ) {
			return;
		}

		/*
		 * If this were to be called again before it had finished -- e.g., when `WCORMailer::replace_placeholders()`
		 * calls `WordCamp_Admin::metabox_save()` -- then it would `wpmu_create_blog()` would return a `blog_taken`
		 * `WP_Error` and `configure_site()` would never be called.
		 *
		 * @todo - If no other problems crop up with new site creation by 2016-12-01, then all of the logging
		 * that was added in r4254 can be removed, to make the code less cluttered and more readable.
		 */
		if ( 1 !== did_action( 'wcpt_metabox_save_done' ) ) {
			Logger\log( 'return_redundant_call' );
			return;
		}

		if ( ! current_user_can( 'manage_sites' ) ) {
			$current_user_id = get_current_user_id();
			Logger\log( 'return_no_cap', compact( 'wordcamp_id', 'current_user_id' ) );
			return;
		}

		// A sponsor group is required so we can import the relevant sponsors and levels.
		$sponsor_groups = class_exists( 'MES_Sponsor_Group' ) ? MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) : array();
		if ( ! $sponsor_groups ) {
			Logger\log( 'return_no_region', compact( 'wordcamp_id', 'sponsor_groups' ) );
			return;
		}

		// Two different fields can be used to create a site, depending on whether it's the primary or secondary site.

		$url = get_post_meta( $wordcamp_id, 'URL', true );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		if ( $url && isset( $_POST[ wcpt_key_to_str( 'create-site-in-network-wcpt_url', 'wcpt_' ) ] ) ) {
			$site_id = $this->_create_site( $wordcamp, $url );
			if ( $site_id ) {
				// `_site_id` is used in other plugins to map the `wordcamp` post to it's corresponding site.
				update_post_meta( $wordcamp_id, '_site_id', $site_id );
			}
		}

		$secondary_urls = get_post_meta( $wordcamp_id, 'Secondary Site', false );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		if ( $secondary_urls && isset( $_POST[ wcpt_key_to_str( 'create-site-in-network-wcpt_secondary_site', 'wcpt_' ) ] ) ) {
			$url_keys = array();
			foreach ( $secondary_urls as $i => $url ) {
				$url_keys[ wcpt_key_to_str( $url ) ] = $url;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
			foreach ( $_POST[ wcpt_key_to_str( 'create-site-in-network-wcpt_secondary_site', 'wcpt_' ) ] as $url => $value ) {
				$url = $url_keys[ $url ] ?? ( $secondary_urls[ $url ] ?? '' );
				if ( 'on' === strtolower( $value ) && $url ) {
					$site_id = $this->_create_site( $wordcamp, $url );
					if ( $site_id ) {
						add_post_meta( $wordcamp_id, '_secondary_site_id', $site_id );
					}
				}
			}
		}
	}

	/**
	 * Create a new site in the network.
	 *
	 * @param WP_Post $wordcamp The WordCamp post object.
	 * @param string  $url      The URL to create the site at.
	 * @return void
	 */
	protected function _create_site( $wordcamp, $url ) {
		$wordcamp_id = $wordcamp->ID;

		$url_components = wp_parse_url( $url );
		if ( ! $url_components || empty( $url_components['scheme'] ) || empty( $url_components['host'] ) ) {
			Logger\log( 'return_invalid_url', compact( 'wordcamp_id', 'url', 'url_components' ) );
			return;
		}

		// The lead organizer owns the site, so a username the save rejected, cleaned as the save cleans it, doesn't create it.
		$username = esc_attr( wp_unslash( $_POST[ wcpt_key_to_str( 'WordPress.org Username', 'wcpt_' ) ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file

		if ( $username && is_wp_error( Event_Admin::standardize_usernames( explode( ',', $username ), 'error' ) ) ) {
			$GLOBALS['wordcamp_admin']->active_admin_notices[] = 6;
			Logger\log( 'return_unknown_lead_organizer', compact( 'wordcamp_id', 'url' ) );
			return;
		}

		$path           = isset( $url_components['path'] ) ? $url_components['path'] : '';
		$wordcamp_meta  = get_post_custom( $wordcamp_id );
		$lead_organizer = $this->get_user_or_current_user( $wordcamp_meta['WordPress.org Username'][0] );

		$blog_name = apply_filters( 'the_title', $wordcamp->post_title );
		if ( ! empty( $wordcamp->{'Start Date (YYYY-mm-dd)'} ) ) {
			$blog_name .= wp_date( ' Y', $wordcamp->{'Start Date (YYYY-mm-dd)'} );
		}

		$this->new_site_id = wp_insert_site( array(
			'network_id' => get_domain_network_id( $url_components['host'] ),
			'domain'     => $url_components['host'],
			'path'       => $path,
			'title'      => $blog_name,
			'user_id'    => $lead_organizer->ID,
		) );

		if ( is_int( $this->new_site_id ) ) {
			do_action( 'wcor_wordcamp_site_created', $wordcamp_id );

			add_post_meta(
				$wordcamp_id,
				'_note',
				array(
					'timestamp' => time(),
					'user_id'   => get_current_user_id(),
					'message'   => sprintf( 'Created site at <a href="%s">%s</a>', $url, $url ),
				)
			);

			$this->configure_new_site( $wordcamp_id, $wordcamp );

			$new_site_id = $this->new_site_id;
			Logger\log( 'finished', compact( 'wordcamp_id', 'url', 'lead_organizer', 'new_site_id', 'blog_name' ) );
		} else {
			$new_site_id = $this->new_site_id;
			Logger\log( 'no_site_id', compact( 'wordcamp_id', 'url', 'lead_organizer', 'new_site_id', 'blog_name' ) );
		}

		return $this->new_site_id;
	}

	/**
	 * Maybe push multi-event sponsors out.
	 *
	 * This is only used when _manually_ pushing new sponsors to an existing site via the 'Push Sponsor to Site' checkbox.
	 * create_post_stubs() is used when the sponsors are automatically pushed to a newly-created site.
	 *
	 * @param int $wordcamp_id The WordCamp post id.
	 */
	public function maybe_push_mes( $wordcamp_id ) {
		if ( ! current_user_can( 'manage_sites' ) ) {
			return;
		}

		// A sponsor group is required so we can import the relevant sponsors and levels.
		if ( ! class_exists( 'MES_Sponsor_Group' ) || ! MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- see note at top of file
		if ( empty( $_POST[ wcpt_key_to_str( 'push-mes-sponsors', 'wcpt_' ) ] ) ) {
			return;
		}

		if ( WordCamp_Admin::is_protected_field( MES_Sponsor_Group::WCPT_FIELD ) ) {
			return;
		}

		$wordcamp              = get_post( $wordcamp_id );
		$meta                  = get_post_custom( $wordcamp_id );
		$blog_id               = get_wordcamp_site_id( $wordcamp );
		$lead_organizer        = $this->get_user_or_current_user( $meta['WordPress.org Username'][0] );
		$assigned_sponsor_data = $this->get_assigned_sponsor_data( $wordcamp->ID );
		$me_sponsor_stubs      = $this->get_stub_me_sponsors( $assigned_sponsor_data );
		$existing_me_sponsors  = array();

		switch_to_blog( $blog_id );

		$site_sponsors = get_posts( array(
			'fields'         => 'ids',
			'post_type'      => 'wcb_sponsor',
			'post_status'    => 'any',
			'posts_per_page' => - 1,
			'cache_results'  => false,
		) );

		update_meta_cache( 'post', $site_sponsors );

		foreach ( $site_sponsors as $new_post_id ) {
			$mes_id = get_post_meta( $new_post_id, '_mes_id', true );
			if ( $mes_id ) {
				$existing_me_sponsors[] = absint( $mes_id );
			}
		}

		add_filter( 'upload_dir', array( $this, '_fix_wc_upload_dir' ) );

		foreach ( $me_sponsor_stubs as $me_stub ) {
			// Skip existing sponsors.
			if ( in_array( absint( $me_stub['meta']['_mes_id'] ), $existing_me_sponsors ) ) {
				continue;
			}

			$new_post_id = wp_insert_post( array(
				'post_type'    => $me_stub['type'],
				'post_status'  => 'draft',
				'post_author'  => $lead_organizer->ID,
				'post_title'   => $me_stub['title'],
				'post_content' => $me_stub['content'],
			) );

			if ( $new_post_id ) {
				foreach ( $me_stub['meta'] as $key => $value ) {
					update_post_meta( $new_post_id, $key, $value );
				}

				// So a later Push to Active WordCamps can tell whether organizers edited it.
				if ( is_callable( array( 'MES_Sponsor', 'record_pushed_copy' ) ) ) {
					MES_Sponsor::record_pushed_copy( $new_post_id );
				}

				// Set featured image.
				if ( ! empty( $me_stub['featured_image'] ) ) {
					$results = media_sideload_image( $me_stub['featured_image'], $new_post_id );

					if ( ! is_wp_error( $results ) ) {
						$attachment_id = get_posts( array(
							'posts_per_page' => 1,
							'post_type'      => 'attachment',
							'post_parent'    => $new_post_id,
						) );

						if ( isset( $attachment_id[0]->ID ) ) {
							set_post_thumbnail( $new_post_id, $attachment_id[0]->ID );
						}
					}
				}
			}
		}

		remove_filter( 'upload_dir', array( $this, '_fix_wc_upload_dir' ) );

		restore_current_blog();
	}

	/**
	 * Fix upload directories when in a switched to blog context.
	 *
	 * WordCamp.org runs with WordPress in its own directory (mu) as an external.
	 * When switching to a subsite, WordPress thinks the upload directory is
	 * relative to ABSPATH, so we need so trip out the /mu part.
	 *
	 * @param array $data Data from wp_upload_dir().
	 *
	 * @return array Result.
	 */
	public function _fix_wc_upload_dir( $data ) {
		$data['path'] = str_replace(
			'public_html/mu/wp-content',
			'public_html/wp-content',
			$data['path']
		);

		$data['basedir'] = str_replace(
			'public_html/mu/wp-content',
			'public_html/wp-content',
			$data['basedir']
		);

		return $data;
	}

	/**
	 * Get the requested user, but fall back to the current user
	 *
	 * @param string $username
	 *
	 * @return WP_User
	 */
	protected function get_user_or_current_user( $username ) {
		$lead_organizer = get_user_by( 'login', $username );

		if ( ! $lead_organizer ) {
			$lead_organizer = wp_get_current_user();
		}

		return $lead_organizer;
	}

	/**
	 * Configure a new site and populate it with default content
	 *
	 * @param int     $wordcamp_id
	 * @param WP_Post $wordcamp
	 */
	protected function configure_new_site( $wordcamp_id, $wordcamp ) {
		if ( ! defined( 'WCPT_POST_TYPE_ID' ) || WCPT_POST_TYPE_ID != $wordcamp->post_type || ! is_numeric( $this->new_site_id ) ) {
			$new_site_id = $this->new_site_id;
			Logger\log( 'return_invalid_type_or_id', compact( 'wordcamp_id', 'new_site_id' ) );
			return;
		}

		$meta = get_post_custom( $wordcamp_id );

		$mentor = wcorg_get_user_by_canonical_names( $meta['Mentor WordPress.org User Name'][0] );
		if ( $mentor ) {
			add_user_to_blog( get_wordcamp_site_id( $wordcamp ), $mentor->ID, 'administrator' );
		}

		// The event subtype is post meta on the central site, so it has to be read before switching to the new site.
		// Afterwards `$wordcamp->event_subtype` looks in the new site's postmeta table, finds nothing, and every new
		// site gets the default theme.
		$event_subtype = $wordcamp->event_subtype ?: 'wordcamp';

		switch_to_blog( $this->new_site_id );

		add_filter( 'upload_dir', array( $this, '_fix_wc_upload_dir' ) );

		$lead_organizer = $this->get_user_or_current_user( $meta['WordPress.org Username'][0] );

		if ( 'campusconnect' === $event_subtype ) {
			switch_theme( 'campus-connect' );
		} elseif ( 'student-club' === $event_subtype ) {
			switch_theme( 'student-clubs' );
		} else {
			switch_theme( 'twentytwentyfour' );
		}

		$this->set_default_options( $wordcamp, $meta );
		$this->create_post_stubs( $wordcamp, $meta, $lead_organizer );

		if ( 'campusconnect' === $event_subtype ) {
			$this->configure_campus_connect_site();
		}

		Jetpack::activate_default_modules( false, false, array(), false, false, false, false );

		/**
		 * Hook into the configuration process for a new WordCamp site.
		 *
		 * This fires in the context of the newly created site, after the theme has been set and the
		 * default options and post stubs have been created.
		 *
		 * @param int     $wordcamp_id The ID of the new site.
		 * @param WP_Post $wordcamp    The post object of the WordCamp on Central.
		 */
		do_action( 'wcpt_configure_new_site', $wordcamp_id, $wordcamp );

		remove_filter( 'upload_dir', array( $this, '_fix_wc_upload_dir' ) );

		restore_current_blog();

		Logger\log( 'finished', compact( 'wordcamp_id', 'wordcamp', 'meta', 'lead_organizer' ) );
	}

	/**
	 * Set the default options
	 *
	 * @param WP_Post $wordcamp
	 * @param array   $meta
	 */
	protected function set_default_options( $wordcamp, $meta ) {
		/** @var $WCCSP_Settings WCCSP_Settings */
		global $WCCSP_Settings; // phpcs:ignore WordPress.NamingConventions
		global $wp_rewrite;

		$admin_email                     = is_email( $meta['E-mail Address'][0] ) ? $meta['E-mail Address'][0] : get_site_option( 'admin_email' );
		$coming_soon_settings            = $WCCSP_Settings->get_settings(); // phpcs:ignore WordPress.NamingConventions
		$coming_soon_settings['enabled'] = 'on';

		update_option( 'admin_email',                  $admin_email );
		update_option( 'blogdescription',              __( 'Just another WordCamp', 'wordcamporg' ) );
		update_option( 'timezone_string',              $meta['Event Timezone'][0] );
		update_option( 'close_comments_for_old_posts', 1 );
		update_option( 'close_comments_days_old',      30 );
		update_option( 'wccsp_settings',               $coming_soon_settings );

		/*
		 * Avoids URLs like `narnia.wordcamp.org/2020/2010/06/04/foo`. See `redirect_date_permalinks_to_post_slug()`.
		 *
		 * If this ever changes, the link in `stubs/page/sponsors.php may need to be updated.
		 */
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		delete_option( 'rewrite_rules' ); // Delete because can't be flushed during `switch_to_blog()`.

		// Make sure the new blog is https.
		update_option( 'siteurl', set_url_scheme( get_option( 'siteurl' ), 'https' ) );
		update_option( 'home',    set_url_scheme( get_option( 'home' ),    'https' ) );

		Logger\log( 'finished', compact( 'admin_email' ) );
	}

	/**
	 * Create stubs for commonly-used posts
	 *
	 * @param WP_Post $wordcamp
	 * @param array   $meta
	 * @param WP_User $lead_organizer
	 */
	protected function create_post_stubs( $wordcamp, $meta, $lead_organizer ) {
		$assigned_sponsor_data = $this->get_assigned_sponsor_data( $wordcamp->ID );
		$this->create_sponsorship_levels( $assigned_sponsor_data['assigned_sponsors'] );

		// Get stub content.
		$stubs = array_merge(
			$this->get_stub_posts( $wordcamp, $meta ),
			$this->get_stub_pages( $wordcamp, $meta ),
			$this->get_stub_me_sponsors( $assigned_sponsor_data ),
			$this->get_stub_me_sponsor_thank_yous( $assigned_sponsor_data['assigned_sponsors'] )
		);

		// Create actual posts from stubs.
		foreach ( $stubs as $page ) {
			$page_id = wp_insert_post(
				array(
					'post_type'    => $page['type'],
					'post_status'  => $page['status'],
					'post_author'  => $lead_organizer->ID,
					'post_title'   => $page['title'],
					'post_content' => $page['content'],
				),
				true
			);

			if ( is_wp_error( $page_id ) ) {
				Logger\log( 'insert_post_failed', compact( 'page_id', 'page' ) );
				continue;
			}

			// Save post meta.
			if ( ! empty( $page['meta'] ) ) {
				foreach ( $page['meta'] as $key => $value ) {
					update_post_meta( $page_id, $key, $value );
				}
			}

			// Set featured image.
			if ( isset( $page['featured_image'] ) ) {
				$results = media_sideload_image( $page['featured_image'], $page_id );

				Logger\log( 'featured_image', compact( 'wordcamp', 'page', 'results' ) );

				if ( ! is_wp_error( $results ) ) {
					$attachment_id = get_posts( array(
						'posts_per_page' => 1,
						'post_type'      => 'attachment',
						'post_parent'    => $page_id,
					) );

					if ( isset( $attachment_id[0]->ID ) ) {
						set_post_thumbnail( $page_id, $attachment_id[0]->ID );
					}
				}
			}

			// Assign sponsorship level.
			if ( 'wcb_sponsor' == $page['type'] && isset( $page['term'] ) ) {
				wp_set_object_terms( $page_id, $page['term'], 'wcb_sponsor_level', true );
			}
		}

		Logger\log( 'finished', compact( 'assigned_sponsor_data', 'stubs' ) );
	}

	/**
	 * Get the content for page stubs
	 *
	 * @param WP_Post $wordcamp
	 * @param array   $meta
	 *
	 * @return array
	 */
	protected function get_stub_pages( $wordcamp, $meta ) {
		if ( 'campusconnect' === ( $meta['event_subtype'][0] ?? '' ) ) {
			return $this->get_campus_connect_stub_pages( $wordcamp );
		}

		$pages = array(
			array(
				'title'   => __( 'Schedule', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'schedule' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Speakers', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'speakers' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Sessions', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'sessions' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Sponsors', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'sponsors' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Location', 'wordcamporg' ),
				'content' => '',
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Organizers', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'organizers' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Tickets', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'tickets' ),
				'status'  => 'draft',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Attendees', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'attendees' ),
				'status'  => 'draft',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Videos', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'videos' ),
				'status'  => 'draft',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Slideshow', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'slideshow' ),
				'status'  => 'draft',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Contact', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'contact' ),
				'status'  => 'publish',
				'type'    => 'page',
			),

			array(
				'title'   => __( 'Offline', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'offline', $wordcamp ),
				'status'  => 'publish',
				'type'    => 'page',
				'meta'    => array(
					'wc_page_offline' => 'yes',
				),
			),

			array(
				'title'   => __( 'Day Of Event', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'day-of-event', $wordcamp ),
				'status'  => 'draft',
				'type'    => 'page',
			),
		);

		if ( isset( $meta['Virtual event only'][0] ) && $meta['Virtual event only'][0] ) {
			$pages[] = array(
				'title'   => __( 'Code of Conduct', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'code-of-conduct-online' ),
				'status'  => 'publish',
				'type'    => 'page',
			);
		} else {
			$pages[] = array(
				'title'   => __( 'Code of Conduct', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'page', 'code-of-conduct' ),
				'status'  => 'publish',
				'type'    => 'page',
			);
		}

		return $pages;
	}

	/**
	 * Get the page stubs for Campus Connect events.
	 *
	 * Campus Connect events are single-day workshops, so they don't need most of the WordCamp pages (Schedule,
	 * Speakers, Tickets, etc.). The content of these pages was designed alongside the `campus-connect` theme.
	 *
	 * The Home and News pages are empty on purpose: the theme's `front-page` and `home` templates render them.
	 * See `configure_campus_connect_site()`.
	 *
	 * @param WP_Post $wordcamp
	 *
	 * @return array
	 */
	protected function get_campus_connect_stub_pages( $wordcamp ) {
		$published = array(
			'home'            => __( 'Home', 'wordcamporg' ),
			'about'           => __( 'About', 'wordcamporg' ),
			'activities'      => __( 'Activities', 'wordcamporg' ),
			'team'            => __( 'Team', 'wordcamporg' ),
			'sponsors'        => __( 'Sponsors', 'wordcamporg' ),
			'news'            => __( 'News', 'wordcamporg' ),
			'code-of-conduct' => __( 'Code of Conduct', 'wordcamporg' ),
			'contact'         => __( 'Contact', 'wordcamporg' ),
		);

		$pages = array();

		foreach ( $published as $slug => $title ) {
			$pages[] = array(
				'title'   => $title,
				'content' => $this->get_stub_content( 'page', "campus-connect/$slug", $wordcamp ),
				'status'  => 'publish',
				'type'    => 'page',
				'meta'    => array( '_wcorg_stub_slug' => $slug ),
			);
		}

		$pages[] = array(
			'title'   => __( 'Offline', 'wordcamporg' ),
			'content' => $this->get_stub_content( 'page', 'campus-connect/offline', $wordcamp ),
			'status'  => 'publish',
			'type'    => 'page',
			'meta'    => array(
				'wc_page_offline' => 'yes',
			),
		);

		return $pages;
	}

	/**
	 * Finish setting up a Campus Connect site, after the stub pages and posts exist.
	 *
	 * - Use the Home page as the front page, and the News page for posts. The `campus-connect` theme has separate
	 *   `front-page` and `home` templates; without a static front page both would try to render at the site root,
	 *   and there would be no URL for the list of posts.
	 * - Remove the "Hello world!" post and "Sample Page" that `wp_install_defaults()` adds to every new site, so
	 *   they don't show up in the theme's news sections or menu.
	 * - Create the header menu. The theme's navigation block has no menu assigned, so it uses the most recently
	 *   published one. Without one it lists every page, including Offline.
	 *
	 * Pages are looked up by the meta key set in `get_campus_connect_stub_pages()`, rather than by slug, so that
	 * this still works if a translated title produced a different slug.
	 */
	protected function configure_campus_connect_site() {
		$page_ids = array();

		foreach ( array( 'home', 'about', 'activities', 'team', 'sponsors', 'news', 'code-of-conduct', 'contact' ) as $slug ) {
			$ids = get_posts( array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'meta_key'       => '_wcorg_stub_slug',
				'meta_value'     => $slug,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			) );

			if ( $ids ) {
				$page_ids[ $slug ] = $ids[0];
			}
		}

		if ( isset( $page_ids['home'], $page_ids['news'] ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $page_ids['home'] );
			update_option( 'page_for_posts', $page_ids['news'] );
		} else {
			Logger\log( 'campus_connect_reading_pages_missing', compact( 'page_ids' ) );
		}

		foreach ( array( array( 'post', 'hello-world' ), array( 'page', 'sample-page' ) ) as list( $post_type, $post_name ) ) {
			$default_post = get_page_by_path( $post_name, OBJECT, $post_type );
			if ( $default_post ) {
				wp_delete_post( $default_post->ID, true );
			}
		}

		$menu_items = '';
		foreach ( array( 'about', 'activities', 'team', 'sponsors', 'news', 'code-of-conduct', 'contact' ) as $slug ) {
			if ( empty( $page_ids[ $slug ] ) ) {
				continue;
			}

			$menu_items .= get_comment_delimited_block_content(
				'core/navigation-link',
				array(
					'label' => get_the_title( $page_ids[ $slug ] ),
					'type'  => 'page',
					'id'    => $page_ids[ $slug ],
					'url'   => get_permalink( $page_ids[ $slug ] ),
					'kind'  => 'post-type',
				),
				''
			) . "\n\n";
		}

		if ( $menu_items ) {
			wp_insert_post( array(
				'post_type'    => 'wp_navigation',
				'post_status'  => 'publish',
				'post_title'   => __( 'Header', 'wordcamporg' ),
				'post_content' => trim( $menu_items ),
			) );
		}
	}

	/**
	 * Get the content for post stubs
	 *
	 * @param WP_Post $wordcamp
	 * @param array   $meta
	 *
	 * @return array
	 */
	protected function get_stub_posts( $wordcamp, $meta ) {
		if ( 'campusconnect' === ( $meta['event_subtype'][0] ?? '' ) ) {
			return array(
				array(
					// translators: %s: site title.
					'title'   => sprintf( __( 'Welcome to %s', 'wordcamporg' ), get_option( 'blogname' ) ),
					'content' => $this->get_stub_content( 'post', 'campus-connect/welcome' ),
					'status'  => 'publish',
					'type'    => 'post',
				),
			);
		}

		$posts = array(
			array(
				// translators: %s: site title.
				'title'   => sprintf( __( 'Welcome to %s', 'wordcamporg' ), get_option( 'blogname' ) ),
				'content' => $this->get_stub_content( 'post', 'welcome' ),
				'status'  => 'publish',
				'type'    => 'post',
			),

			array(
				'title'   => __( 'Call for Sponsors', 'wordcamporg' ),
				// Update the slug in `sponsors.php` if the slug below ever changes.
				'content' => $this->get_stub_content( 'post', 'call-for-sponsors' ),
				'status'  => 'draft',
				'type'    => 'post',
				'meta'    => array(
					'wcfd-key' => 'call-for-sponsors',
				),
			),

			array(
				'title'   => __( 'Call for Speakers', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'post', 'call-for-speakers' ),
				'status'  => 'draft',
				'type'    => 'post',
				'meta'    => array(
					'wcfd-key' => 'call-for-speakers',
				),
			),

			array(
				'title'   => __( 'Call for Volunteers', 'wordcamporg' ),
				'content' => $this->get_stub_content( 'post', 'call-for-volunteers' ),
				'status'  => 'draft',
				'type'    => 'post',
				'meta'    => array(
					'wcfd-key' => 'call-for-volunteers',
				),
			),
		);

		return $posts;
	}

	/**
	 * Load the content for a stub from an include file.
	 *
	 * @param string  $post_type
	 * @param string  $stub_name
	 * @param WP_Post $wordcamp
	 *
	 * @return string
	 */
	protected function get_stub_content( $post_type, $stub_name, $wordcamp = false ) {
		$content   = '';
		$stub_file = WCPT_DIR . "stubs/$post_type/$stub_name.php";

		if ( is_readable( $stub_file ) ) {
			ob_start();
			require $stub_file;
			$content = ob_get_clean();
		}

		return $content;
	}

	/**
	 * Create the sponsorship levels for the assigned Multi-Event Sponsors
	 *
	 * @param array $assigned_sponsors
	 */
	protected function create_sponsorship_levels( $assigned_sponsors ) {
		foreach ( $assigned_sponsors as $sponsorship_level_id ) {
			$sponsorship_level = $sponsorship_level_id[0]->sponsorship_level;

			wp_insert_term(
				$sponsorship_level->post_title,
				'wcb_sponsor_level',
				array(
					'slug' => $sponsorship_level->post_name,
				)
			);
		}
	}

	/**
	 * Get the content for sponsor stubs
	 *
	 * These are just the multi-event sponsors. Each camp will also have local sponsors, but they'll add those manually.
	 *
	 * @param array $assigned_sponsor_data
	 *
	 * @return array
	 */
	protected function get_stub_me_sponsors( $assigned_sponsor_data ) {
		$me_sponsors = array();

		foreach ( $assigned_sponsor_data['assigned_sponsors'] as $sponsorship_level_id => $assigned_sponsors ) {
			foreach ( $assigned_sponsors as $assigned_sponsor ) {
				$me_sponsors[] = array(
					'title'          => $assigned_sponsor->post_title,
					'content'        => $assigned_sponsor->post_content,
					'status'         => 'publish',
					'type'           => 'wcb_sponsor',
					'term'           => $assigned_sponsor->sponsorship_level->post_name,
					'featured_image' => isset( $assigned_sponsor_data['featured_images'][ $assigned_sponsor->ID ] ) ? $assigned_sponsor_data['featured_images'][ $assigned_sponsor->ID ] : '',
					'meta'           => $this->get_stub_me_sponsors_meta( $assigned_sponsor ),
				);
			}
		}

		return $me_sponsors;
	}

	/**
	 * Get the meta data for a `mes` post and prepare it for importing into a `wcb_sponsor` post
	 *
	 * @param WP_Post $assigned_sponsor
	 *
	 * @return array
	 */
	public static function get_stub_me_sponsors_meta( $assigned_sponsor ) {
		$sponsor_meta    = array( '_mes_id' => $assigned_sponsor->ID );
		$meta_field_keys = array(
			'company_name', 'website', 'first_name', 'last_name', 'email_address', 'phone_number',
			'twitter_handle', 'street_address1', 'street_address2', 'city', 'state', 'zip_code', 'country',
		);

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID ); // Switch to central.wordcamp.org.

		foreach ( $meta_field_keys as $key ) {
			$sponsor_meta[ "_wcpt_sponsor_$key" ] = get_post_meta( $assigned_sponsor->ID, "mes_$key", true );
		}

		// Always set the first-time sponsor value to 'no' for Multi Event (ME) Sponsors.
		$sponsor_meta['_wcb_sponsor_first_time'] = 'no';

		restore_current_blog();

		return $sponsor_meta;
	}

	/**
	 * Get the assigned Multi-Event Sponsors and their sponsorship levels for the given WordCamp
	 *
	 * @param int $wordcamp_id
	 *
	 * @return array
	 */
	protected function get_assigned_sponsor_data( $wordcamp_id ) {
		/** @var $multi_event_sponsors Multi_Event_Sponsors */
		global $multi_event_sponsors;
		$data = array();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID ); // Switch to central.wordcamp.org.

		$data['featured_images']   = array();
		$data['assigned_sponsors'] = $multi_event_sponsors->get_wordcamp_me_sponsors( $wordcamp_id, 'sponsor_level' );

		foreach ( $data['assigned_sponsors'] as $sponsorship_level_id => $sponsors ) {
			foreach ( $sponsors as $sponsor ) {
				$attachment_id = get_post_thumbnail_id( $sponsor->ID );
				if ( ! $attachment_id ) {
					continue;
				}

				$attachment = wp_get_attachment_image_src( $attachment_id, 'full' );
				if ( ! $attachment ) {
					continue;
				}

				$data['featured_images'][ $sponsor->ID ] = $attachment[0];
			}
		}

		restore_current_blog();

		return $data;
	}

	/**
	 * Generate stub posts for thanking Multi-Event Sponsors
	 *
	 * The MES_Sponsorship_Level post excerpts contain the intro text for these messages, and the MES_Sponsor
	 * post excerpts contain the blurb for each sponsor.
	 *
	 * @param array $assigned_sponsor_data
	 *
	 * @return array
	 */
	protected function get_stub_me_sponsor_thank_yous( $assigned_sponsor_data ) {
		/** @var $multi_event_sponsors Multi_Event_Sponsors */
		global $multi_event_sponsors;
		$pages = array();

		foreach ( $assigned_sponsor_data as $sponsorship_level_id ) {
			$sponsorship_level = $sponsorship_level_id[0]->sponsorship_level;

			$pages[] = array(
				// translators: %s: sponsorship level.
				'title'   => sprintf( __( 'Thank you to our %s sponsors', 'wordcamporg' ), $sponsorship_level->post_title ),
				'content' => sprintf(
					'%s %s',
					str_replace(
						'[sponsor_names]',
						$multi_event_sponsors->get_sponsor_names( $sponsorship_level_id ),
						$sponsorship_level->post_excerpt
					),
					$multi_event_sponsors->get_sponsor_excerpts( $sponsorship_level_id )
				),
				'status'  => 'draft',
				'type'    => 'post',
			);
		}

		return $pages;
	}
} // WordCamp_New_Site
