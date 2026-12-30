<?php
/*
 * Register the Sponsor Groups taxonomy and manage camp-side group membership.
 *
 * A group is a curated set of WordCamps a sponsor can target — e.g. "All Events",
 * "Flagships", or "Top 5 WPCC". A camp can belong to multiple groups, and a
 * sponsor maps each group to a sponsorship level (see
 * MES_Sponsor::get_group_sponsorships()). A camp's sponsors come from its groups.
 *
 * Camp-side membership is stored as post meta on the WordCamp post, NOT as
 * assigned terms — the WordCamp post lives on the central site while the
 * taxonomy belongs to the mes post type.
 */

class MES_Sponsor_Group {
	public const TAXONOMY_SLUG = 'mes_sponsor_group';
	public const CAMP_META_KEY = 'mes_sponsor_groups';
	public const WCPT_FIELD    = 'Multi-Event Sponsor Groups';

	/**
	 * Term meta holding a group's camera kit wrangler address.
	 */
	public const CAMERA_WRANGLER_META = 'mes_camera_wrangler_email';

	/**
	 * The Sponsor Groups screen's counts, worked out on the first cell that needs them.
	 *
	 * @var array|null { sponsors: int[], camps: array[] }, see render_count_column().
	 */
	protected $counts = null;

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'init',               array( $this, 'create_taxonomy' ) );
		add_action( 'wcpt_metabox_value', array( $this, 'render_group_picker' ), 10, 3 );
		add_action( 'wcpt_metabox_save',  array( $this, 'save_group_picker' ),   10, 3 );
		add_filter( 'wcpt_admin_meta_keys', array( $this, 'register_wcpt_field' ), 10, 2 );

		add_action( self::TAXONOMY_SLUG . '_add_form_fields',  array( $this, 'markup_camera_wrangler_field' ) );
		add_action( self::TAXONOMY_SLUG . '_edit_form_fields', array( $this, 'markup_camera_wrangler_field' ) );
		add_action( 'create_' . self::TAXONOMY_SLUG,           array( $this, 'save_camera_wrangler' ) );
		add_action( 'edited_' . self::TAXONOMY_SLUG,           array( $this, 'save_camera_wrangler' ) );

		add_filter( 'manage_edit-' . self::TAXONOMY_SLUG . '_columns',  array( $this, 'filter_count_columns' ) );
		add_filter( 'manage_' . self::TAXONOMY_SLUG . '_custom_column', array( $this, 'render_count_column' ), 10, 3 );
	}

	/**
	 * Offer the camp-side group field on the WordCamp admin screen.
	 *
	 * Registered from here rather than hardcoded into wcpt's own list, so the
	 * field lives with the rest of the group code. wcpt renders and saves
	 * unrecognised field types through the `wcpt_metabox_value` and
	 * `wcpt_metabox_save` actions, which this class already handles, so no
	 * change to wcpt is needed for the field itself.
	 *
	 * @param array  $keys       Field name => field type.
	 * @param string $meta_group Which group of fields wcpt is asking for.
	 *
	 * @return array
	 */
	public function register_wcpt_field( $keys, $meta_group ) {
		/*
		 * `''` is the group wcpt's own save loop asks for -- `metabox_save()`
		 * calls `meta_keys()` with no argument, which falls through to the
		 * `all` list. Without it the field renders but is never saved.
		 */
		if ( ! in_array( $meta_group, array( 'wordcamp', 'all', '' ), true ) ) {
			return $keys;
		}

		$keys[ self::WCPT_FIELD ] = 'mes-groups';

		return $keys;
	}

	/**
	 * Registers the sponsor groups taxonomy
	 */
	public function create_taxonomy() {
		$params = array(
			'label'        => __( 'Sponsor Group', 'wordcamporg' ),
			'labels'       => array(
				'name'          => __( 'Sponsor Groups', 'wordcamporg' ),
				'singular_name' => __( 'Sponsor Group', 'wordcamporg' ),
			),
			'hierarchical' => false,
			'rewrite'      => array( 'slug' => self::TAXONOMY_SLUG ),

			'show_ui'      => true,
			'show_in_menu' => true,
		);

		if ( ! taxonomy_exists( self::TAXONOMY_SLUG ) ) {
			register_taxonomy( self::TAXONOMY_SLUG, MES_Sponsor::POST_TYPE_SLUG, $params );
		}
	}

	/**
	 * Get the group term IDs a WordCamp belongs to, for deciding its sponsors.
	 *
	 * @param int $wordcamp_id WordCamp post ID (on central).
	 *
	 * @return int[] Unique, non-zero group term IDs.
	 */
	public static function get_camp_groups( $wordcamp_id ) {
		return self::normalize_group_ids( get_post_meta( $wordcamp_id, self::CAMP_META_KEY, true ) );
	}

	/**
	 * Get a WordCamp's groups, counting the ones its screen is saving right now.
	 *
	 * Status changes fire before `save_post`, so the "added to final schedule" reminders work
	 * out their recipients before metabox_save() stores the groups picked in the same save.
	 * While the request is saving this camp, and the current user can change its groups, the
	 * groups it saves are the camp's groups: the posted ones, or none when the WordCamp screen
	 * posts no groups field, which is what deselecting every group does. Otherwise, the stored
	 * ones are, as for Quick Edit, which has no groups field.
	 *
	 * @param int $wordcamp_id WordCamp post ID (on central).
	 *
	 * @return int[] Unique, existing group term IDs while saving; the stored groups otherwise.
	 */
	public static function get_camp_groups_including_posted( $wordcamp_id ) {
		if ( ! class_exists( 'WordCamp_Admin' ) || ! function_exists( 'wcpt_key_to_str' ) ) {
			return self::get_camp_groups( $wordcamp_id );
		}

		$post_key = wcpt_key_to_str( self::WCPT_FIELD, 'wcpt_' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only; core checks the nonce on every request that saves a post (post.php, inline-save).
		$this_camp = isset( $_POST['post_ID'] ) && absint( $_POST['post_ID'] ) === absint( $wordcamp_id );
		$posted    = isset( $_POST[ $post_key ] );
		$full_save = isset( $_POST['action'] ) && 'editpost' === sanitize_key( wp_unslash( $_POST['action'] ) );

		if ( $this_camp && ( $posted || $full_save ) && ! WordCamp_Admin::is_protected_field( self::WCPT_FIELD ) ) {
			return $posted ? self::sanitize_group_ids( (array) wp_unslash( $_POST[ $post_key ] ) ) : array();
		}
		// phpcs:enable

		return self::get_camp_groups( $wordcamp_id );
	}

	/**
	 * Clean up a camp's saved group list.
	 *
	 * @param mixed $raw The stored meta value.
	 *
	 * @return int[] Unique, non-zero group term IDs; empty if the value isn't a list.
	 */
	private static function normalize_group_ids( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) );
	}

	/**
	 * Count the published sponsors that have a level in each group.
	 *
	 * The same sponsors a camp's list is built from: drafts don't count.
	 *
	 * @return int[] Group term ID => number of sponsors. Groups without any are left out.
	 */
	public static function count_sponsors_by_group() {
		$counts   = array();
		$sponsors = get_posts( array(
			'post_type'   => MES_Sponsor::POST_TYPE_SLUG,
			'post_status' => 'publish',
			'numberposts' => -1,
		) );

		foreach ( $sponsors as $sponsor ) {
			foreach ( MES_Sponsor::get_group_sponsorships( $sponsor->ID ) as $group_id => $level_id ) {
				$group_id = absint( $group_id );

				if ( $group_id && absint( $level_id ) ) {
					$counts[ $group_id ] = ( $counts[ $group_id ] ?? 0 ) + 1;
				}
			}
		}

		return $counts;
	}

	/**
	 * Count the WordCamps in each group: the active ones, and all of them.
	 *
	 * Active means one of WordCamp_Loader::get_active_wordcamp_statuses(). All means any status
	 * but trash, so past and closed camps with groups are included.
	 *
	 * @return array Group term ID => array{ active: int, all: int }. Groups without camps are left out.
	 */
	public static function count_camps_by_group() {
		global $wpdb;

		/*
		 * One query for the one meta key, instead of loading every camp's meta (wordcamp posts
		 * carry dozens of fields each). No core API reads a meta value across posts without that.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once per screen load, see above.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.post_status, pm.meta_value
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s AND p.post_type = %s AND p.post_status <> 'trash'",
			self::CAMP_META_KEY,
			WCPT_POST_TYPE_ID
		) );

		$active_statuses = WordCamp_Loader::get_active_wordcamp_statuses();
		$counts          = array();

		foreach ( $rows as $row ) {
			$is_active = in_array( $row->post_status, $active_statuses, true );

			foreach ( self::normalize_group_ids( maybe_unserialize( $row->meta_value ) ) as $group_id ) {
				if ( ! isset( $counts[ $group_id ] ) ) {
					$counts[ $group_id ] = array(
						'active' => 0,
						'all'    => 0,
					);
				}

				++$counts[ $group_id ]['all'];

				if ( $is_active ) {
					++$counts[ $group_id ]['active'];
				}
			}
		}

		return $counts;
	}

	/**
	 * The camera kit wrangler addresses for a WordCamp, from the groups it's in.
	 *
	 * Organizer reminders sent to the camera kit wrangler go to these addresses. Groups picked in
	 * the same save count, as they do for the camp's sponsors.
	 *
	 * @param int $wordcamp_id WordCamp post ID (on central).
	 *
	 * @return string[] Distinct, valid addresses, in the order of the camp's groups.
	 */
	public static function get_camera_wranglers_for_camp( $wordcamp_id ) {
		$addresses = array();

		foreach ( self::get_camp_groups_including_posted( $wordcamp_id ) as $group_id ) {
			$address = get_term_meta( $group_id, self::CAMERA_WRANGLER_META, true );

			if ( is_email( $address ) ) {
				$addresses[] = $address;
			}
		}

		return array_values( array_unique( $addresses ) );
	}

	/**
	 * Render the camera kit wrangler field on the group's add and edit screens.
	 *
	 * @param string|WP_Term $term_or_taxonomy The term on the edit screen, the taxonomy slug on the add screen.
	 */
	public function markup_camera_wrangler_field( $term_or_taxonomy ) {
		$term                  = $term_or_taxonomy instanceof WP_Term ? $term_or_taxonomy : null;
		$camera_wrangler_email = $term ? get_term_meta( $term->term_id, self::CAMERA_WRANGLER_META, true ) : '';

		require dirname( __DIR__ ) . '/views/taxonomy-meta-group.php';
	}

	/**
	 * Save the camera kit wrangler posted from the group's add or edit screen.
	 *
	 * A valid address is stored, an empty field clears it, and anything else leaves the stored
	 * value alone.
	 *
	 * @param int $term_id
	 */
	public function save_camera_wrangler( $term_id ) {
		$taxonomy = get_taxonomy( self::TAXONOMY_SLUG );
		$nonce    = $_POST['mes_group_camera_wrangler_nonce'] ?? '';
		$is_valid = wp_verify_nonce( $nonce, 'mes_group_camera_wrangler_' . $term_id ) || wp_verify_nonce( $nonce, 'mes_group_camera_wrangler_new' );

		if ( ! $is_valid || ! $taxonomy || ! current_user_can( $taxonomy->cap->edit_terms ) || ! isset( $_POST['camera-wrangler-email'] ) ) {
			return;
		}

		$address = trim( sanitize_text_field( wp_unslash( $_POST['camera-wrangler-email'] ) ) );

		if ( '' === $address ) {
			delete_term_meta( $term_id, self::CAMERA_WRANGLER_META );
		} elseif ( is_email( $address ) ) {
			update_term_meta( $term_id, self::CAMERA_WRANGLER_META, $address );
		}
	}

	/**
	 * Swap core's Count column on the Sponsor Groups screen for Sponsors and Camps.
	 *
	 * Core counts assigned terms, and groups aren't assigned: sponsors and camps point at them
	 * through post meta, so Count read 0 for every group.
	 *
	 * @param array $columns Column ID => header.
	 *
	 * @return array
	 */
	public function filter_count_columns( $columns ) {
		unset( $columns['posts'] );

		$columns['sponsors'] = __( 'Sponsors', 'wordcamporg' );
		$columns['camps']    = __( 'Camps', 'wordcamporg' );

		return $columns;
	}

	/**
	 * Fill a Sponsors or Camps cell on the Sponsor Groups screen.
	 *
	 * @param string $content     The cell content so far.
	 * @param string $column_name Column ID.
	 * @param int    $term_id     Group term ID.
	 *
	 * @return string
	 */
	public function render_count_column( $content, $column_name, $term_id ) {
		if ( ! in_array( $column_name, array( 'sponsors', 'camps' ), true ) ) {
			return $content;
		}

		if ( null === $this->counts ) {
			$this->counts = array(
				'sponsors' => self::count_sponsors_by_group(),
				'camps'    => self::count_camps_by_group(),
			);
		}

		$term_id = absint( $term_id );

		if ( 'sponsors' === $column_name ) {
			return esc_html( number_format_i18n( $this->counts['sponsors'][ $term_id ] ?? 0 ) );
		}

		$camps = $this->counts['camps'][ $term_id ] ?? array(
			'active' => 0,
			'all'    => 0,
		);

		return esc_html( sprintf(
			/* translators: 1: number of active WordCamps in the group, 2: number of WordCamps in the group, in any status. */
			__( '%1$s active (%2$s in all)', 'wordcamporg' ),
			number_format_i18n( $camps['active'] ),
			number_format_i18n( $camps['all'] )
		) );
	}

	/**
	 * Render the group multi-select for the WordCamp Post Type plugin
	 *
	 * @param string $key
	 * @param string $value
	 * @param string $field_name
	 */
	public function render_group_picker( $key, $value, $field_name ) {
		if ( self::WCPT_FIELD !== $key ) {
			return;
		}

		global $post;

		$groups       = get_terms( array(
			'taxonomy'   => self::TAXONOMY_SLUG,
			'hide_empty' => false,
		) );
		$selected     = self::get_camp_groups( $post->ID );
		$protected    = WordCamp_Admin::is_protected_field( $key );
		$site_id      = get_post_meta( $post->ID, '_site_id', true );
		$cb_push_name = wcpt_key_to_str( 'push-mes-sponsors', 'wcpt_' );

		require dirname( __DIR__ ) . '/views/template-group-picker.php';
	}

	/**
	 * Save the group multi-select for the WordCamp Post Type plugin
	 *
	 * @param string $key
	 * @param string $value
	 * @param int    $post_id
	 */
	public function save_group_picker( $key, $value, $post_id ) {
		if ( self::WCPT_FIELD !== $key ) {
			return;
		}

		if ( WordCamp_Admin::is_protected_field( $key ) ) {
			return;
		}

		$post_key = wcpt_key_to_str( $key, 'wcpt_' );
		$selected = isset( $_POST[ $post_key ] ) ? (array) $_POST[ $post_key ] : array();

		update_post_meta( $post_id, self::CAMP_META_KEY, self::sanitize_group_ids( $selected ) );
	}

	/**
	 * Reduce a posted list of group IDs to the ones that are sponsor groups.
	 *
	 * The picker only offers real groups, but the request can carry anything. A made-up ID or a
	 * term from another taxonomy would otherwise be stored as a group, and count as one when the
	 * camp is scheduled.
	 *
	 * @param array $ids Raw IDs, as posted.
	 *
	 * @return int[] Unique, existing group term IDs, in the order posted.
	 */
	public static function sanitize_group_ids( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

		return array_values( array_filter(
			$ids,
			function ( $id ) {
				return (bool) term_exists( $id, self::TAXONOMY_SLUG );
			}
		) );
	}
} // end MES_Sponsor_Group
