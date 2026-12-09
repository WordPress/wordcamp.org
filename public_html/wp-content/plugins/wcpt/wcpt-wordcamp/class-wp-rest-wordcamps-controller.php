<?php

/**
 * Class to access WordCamp CPT posts via the v2 REST API.
 *
 * @see WP_REST_Posts_Controller
 */
class WordCamp_REST_WordCamps_Controller extends WP_REST_Posts_Controller {
	/**
	 * Retrieves the WordCamp post's schema, conforming to JSON Schema.
	 *
	 * WordCamp-specific modifications to the standard post schema.
	 *
	 * @access public
	 *
	 * @return array Item schema data.
	 */
	public function get_item_schema() {
		$schema = parent::get_item_schema();

		// Since there is more than one public post status, show it in REST response
		if ( false === array_search( 'view', $schema['properties']['status']['context'] ) ) {
			$schema['properties']['status']['context'][] = 'view';
		}

		return $this->add_additional_fields_schema( $schema );
	}

	/**
	 * Sanitizes and validates the list of post statuses, including whether the
	 * user can query private statuses.
	 *
	 * Based on the method in WP_REST_Posts_Controller, but takes into account that
	 * there are multiple public statuses for the WordCamp CPT.
	 *
	 * @access public
	 *
	 * @param  string|array    $statuses  One or more post statuses.
	 * @param  WP_REST_Request $request   Full details about the request.
	 * @param  string          $parameter Additional parameter to pass to validation.
	 * @return array|WP_Error A list of valid statuses, otherwise WP_Error object.
	 */
	public function sanitize_post_statuses( $statuses, $request, $parameter ) {
		$statuses = wp_parse_slug_list( $statuses );

		$public_statuses = WordCamp_Loader::get_public_post_statuses();

		// Left empty, `WP_Query` would pick the statuses itself, and in wp-admin it picks all of them.
		if ( ! $statuses ) {
			return $public_statuses;
		}

		/*
		 * Cancelled camps stay queryable for Official WordPress Events. Which of them come
		 * back is decided per post, in `WordCamp_Loader::hide_unscheduled_cancellations()`.
		 */
		$public_statuses[] = 'wcpt-cancelled';

		/*
		 * @todo This was originally added so that the Official Events plugin could update the status of postponed
		 * camps, but it only covered the pre-planning status. There are other statuses that could be used during
		 * postponement, so https://meta.trac.wordpress.org/changeset/9786/ was added to cover all the use cases.
		 * Now that this is in the API, though, it shouldn't be removed, because that could break back-compat with
		 * other possible clients. It can be removed in a future version, though, since there's no longer a known
		 * need for it.
		 */
		$public_statuses[] = 'wcpt-pre-planning';

		foreach ( $statuses as $status ) {
			if ( in_array( $status, $public_statuses, true ) ) {
				continue;
			}

			$post_type_obj = get_post_type_object( $this->post_type );

			// The people who see every application in wp-admin, see `WordCamp_Admin::limit_list_to_editable_wordcamps()`.
			if ( current_user_can( $post_type_obj->cap->read_private_posts ) || current_user_can( 'manage_options' ) ) {
				$result = rest_validate_request_arg( $status, $request, $parameter );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			} else {
				return new WP_Error( 'rest_forbidden_status', __( 'Status is forbidden.' ), array( 'status' => rest_authorization_required_code() ) );
			}
		}

		return $statuses;
	}

	/**
	 * Checks if user can read the WordCamp post.
	 *
	 * First make our custom check against public WordCamp statuses and
	 * after that fallback to default WP_REST_Posts_Controller for assurance.
	 *
	 * @access public
	 *
	 * @param object $post Post object.
	 * @return bool Whether the post can be read.
	 */
	public function check_read_permission( $post ) {
		// A single-item read fetches the post rather than running a query, so it does not
		// inherit `WordCamp_Loader::hide_unscheduled_cancellations()`.
		if ( 'wcpt-cancelled' === $post->post_status && ! WordCamp_Loader::was_ever_scheduled( $post ) ) {
			return WordCamp_Loader::can_read_unscheduled_cancellation( $post );
		}

		/*
		 * The public statuses plus cancelled, not `get_publicly_viewable_post_statuses()`,
		 * which also carries the six pre-planning statuses. Those resolve at their permalink
		 * but are refused here, and aligning the two would publish the meta
		 * `WordCamp_Loader::register_rest_public_fields()` exposes, including `Organizer Name`
		 * and `WordPress.org Username`, which the permalink template does not render. That is
		 * its own change, not a side effect of this one. See the `@todo` above.
		 */
		$readable_statuses   = WordCamp_Loader::get_public_post_statuses();
		$readable_statuses[] = 'wcpt-cancelled';

		if ( ! in_array( $post->post_status, $readable_statuses, true ) ) {
			return false;
		}

		// Fallback to default read permission check.
		return WP_REST_Posts_Controller::check_read_permission( $post );
	}
}
