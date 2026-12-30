<?php
/**
 * A Shortcodes Addon for CampTix
 *
 * Implements a set of shortcodes that make something useful from the
 * CampTix data. Not all shortcodes are ready for production.
 *
 * @since 1.2
 */

class CampTix_Addon_Shortcodes extends CampTix_Addon {
	protected bool $did_shortcode_private_template_redirect = false;
	protected bool $update_last_modified = false;

	/**
	 * Runs during camptix_init, @see CampTix_Addon
	 */
	public function camptix_init() {
		global $camptix;

		add_action( 'save_post', array( $this, 'save_post' ) );
		add_action( 'shutdown', array( $this, 'shutdown' ) );
		add_action( 'template_redirect', array( $this, 'shortcode_private_template_redirect' ) );
		add_filter( 'update_post_metadata', array( $this, 'clear_view_token_on_email_change' ), 10, 4 );
		add_filter( 'add_post_metadata', array( $this, 'clear_view_token_on_email_change' ), 10, 4 );
		add_filter( 'posts_search', array( $this, 'leave_private_pages_out_of_search' ) );
		add_filter( 'jetpack_sync_prevent_sending_post_data', array( $this, 'leave_private_pages_out_of_sync' ), 10, 2 );

		add_shortcode( 'camptix_attendees', array( $this, 'shortcode_attendees' ) );
		add_shortcode( 'camptix_stats', array( $this, 'shortcode_stats' ) );
		add_shortcode( 'camptix_private', array( $this, 'shortcode_private' ) );

		// Pre-cache attendees list markup.
		if ( ! wp_next_scheduled( 'camptix_cache_all_attendees_shortcodes' ) ) {
			$camptix_options = $camptix->get_options();
			$interval        = ( $camptix_options['archived'] ) ? 'daily' : 'hourly';
			wp_schedule_event( time(), $interval, 'camptix_cache_all_attendees_shortcodes' );
		}
		add_action( 'camptix_cache_all_attendees_shortcodes', array( $this, 'cache_all_attendees_shortcodes' ) );
	}

	/**
	 * @param string $message
	 * @param int    $post_id
	 * @param null   $data
	 * @param string $module
	 *
	 * @return mixed
	 */
	public function log( $message, $post_id = 0, $data = null, $module = 'shortcode' ) {
		global $camptix;
		return $camptix->log( $message, $post_id, $data, $module );
	}

	/**
	 * Runs when a post is saved.
	 */
	public function save_post( $post_id ) {
		// Only real attendee posts.
		if ( wp_is_post_revision( $post_id ) || 'tix_attendee' != get_post_type( $post_id ) ) {
			return;
		}

		// Only non-draft attendees.
		$post = get_post( $post_id );
		if ( 'draft' === $post->post_status ) {
			return;
		}

		// Signal to update the last modified time ( see $this->shutdown ).
		$this->update_last_modified = true;
	}

	/**
	 * Runs during shutdown, right before php stops execution.
	 */
	public function shutdown() {
		global $camptix;

		if ( ! $this->update_last_modified ) {
			return;
		}

		// Bump the last modified time if we've been told to ( see $this->save_post ).
		$camptix->update_stats( 'last_modified', time() );
	}

	/**
	 * Routine to preemptively cache the content for all of a site's instances of
	 * the [camptix_attendees] shortcode.
	 */
	public function cache_all_attendees_shortcodes() {
		// Get posts containing the `camptix_attendees` shortcode.
		$params = array(
			'post_type'              => 'page',
			'post_status'            => 'publish',
			's'                      => '[camptix_attendees',
			'posts_per_page'         => 50,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		);
		$posts  = get_posts( $params );

		if ( ! $posts ) {
			return;
		}

		$regex = get_shortcode_regex( array( 'camptix_attendees' ) );

		foreach ( $posts as $post ) {
			$matches = array();

			if ( ! preg_match_all( "/$regex/", $post->post_content, $matches, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$attr = shortcode_parse_atts( $match[3] );
				$attr = $this->sanitize_attendees_atts( $attr );

				$this->get_attendees_shortcode_content( $attr );
			}
		}
	}

	/**
	 * Callback for the [camptix_attendees] shortcode.
	 */
	public function shortcode_attendees( $attr ) {
		$attr = $this->sanitize_attendees_atts( $attr );

		return $this->get_attendees_shortcode_content( $attr );
	}

	/**
	 * Generate the key for a particular configuration to use when
	 * setting or retrieving a cached value.
	 *
	 * @param array $attr Sanitized shortcode attributes.
	 *
	 * @return string     The cache key
	 */
	protected function generate_attendees_cache_key( $attr ) {
		// Increment this when the markup changes or there's some other reason to invalidate the cache on every site.
		$cache_buster = 2;

		return 'camptix-attendees-' . $cache_buster . '-' . md5( maybe_serialize( $attr ) );
	}

	/**
	 * Get the content for an instance of the [camptix_attendees] shortcode.
	 *
	 * This checks for a cached version first. If none is found, it generates
	 * the content and caches it before returning.
	 *
	 * @param array $attr Sanitized shortcode attributes.
	 * @param bool  $force_refresh True to generate the content even if cached value is found.
	 *
	 * @return string                 Rendered shortcode content
	 */
	public function get_attendees_shortcode_content( $attr, $force_refresh = false ) {
		global $camptix;

		// Enqueue style.
		wp_enqueue_style( 'camptix' );

		/**
		 * Action: Fires just before the [camptix_attendees] shortcode is rendered.
		 *
		 * @param array $attr The shortcode instance's attributes
		 */
		do_action( 'camptix_attendees_shortcode_init', $attr );

		$cache_key = $this->generate_attendees_cache_key( $attr );

		// Cache duration. 3 hours for active sites, day for archived sites.
		$camptix_options = $camptix->get_options();
		$cache_time      = ( $camptix_options['archived'] ) ? DAY_IN_SECONDS : HOUR_IN_SECONDS * 3;

		// Timestamp for last change in Camptix purchases/profile edits.
		$last_modified = $camptix->get_stats( 'last_modified' );

		// Return the cached value if nothing has changed since it was generated
		// Since key changed, backcompat with non-array cache values is no longer necessary.
		$cached = get_transient( $cache_key );
		if ( ! $force_refresh && false !== $cached ) {
			// Allow outdated cached content on non-cronjob requests to avoid long page loads for visitors.
			if ( $cached['time'] > $last_modified || ! defined( 'DOING_CRON' ) || ! DOING_CRON ) {
				return $cached['content'];
			}
		}

		$content = $this->render_attendees_list( $attr );

		set_transient(
			$cache_key,
			array(
				'time'    => time(),
				'content' => $content,
			),
			$cache_time
		);

		return $content;
	}

	/**
	 * Normalize, sanitize, and validate attribute values for the [camptix_attendees] shortcode.
	 *
	 * @param array $attr Raw attributes.
	 *
	 * @return array      Sanitized attributes
	 */
	public function sanitize_attendees_atts( $attr ) {
		$attr = shortcode_atts(
			array(
				'order'          => 'asc',
				'orderby'        => 'title',
				'posts_per_page' => 10000,
				'tickets'        => false,
				'columns'        => 3,
				'questions'      => '',
				'size'           => 96, // Default size for the gravatar
				'default_avatar' => '', // Image URL or Gravatar keyword. Empty uses the site's setting.
			),
			$attr,
			'camptix_attendees'
		);

		// @todo validate atts here

		if ( ! in_array( strtolower( $attr['order'] ), array( 'asc', 'desc' ) ) ) {
			$attr['order'] = 'asc';
		}

		if ( ! in_array( strtolower( $attr['orderby'] ), array( 'title', 'date' ) ) ) {
			$attr['orderby'] = 'title';
		}

		// ID of ticket types, not individual tickets. i.e. from wp-admin/edit.php?post_type=tix_ticket.
		if ( $attr['tickets'] ) {
			$attr['tickets'] = array_map( 'intval', explode( ',', $attr['tickets'] ) );
		}

		$attr['posts_per_page'] = absint( $attr['posts_per_page'] );
		$attr['size'] = absint( $attr['size'] );

		// Gravatar's `404` keyword is left out, because it shows a broken image.
		$keywords       = array( 'mp', 'mm', 'mystery', 'identicon', 'monsterid', 'wavatar', 'retro', 'robohash', 'blank', 'initials', 'color', 'gravatar_default' );
		$default_avatar = trim( $attr['default_avatar'] );

		if ( in_array( strtolower( $default_avatar ), $keywords, true ) ) {
			$attr['default_avatar'] = strtolower( $default_avatar );
		} elseif ( preg_match( '#^https?://#i', $default_avatar ) ) {
			$attr['default_avatar'] = esc_url_raw( $default_avatar, array( 'http', 'https' ) );
		} else {
			// `esc_url_raw()` would turn a plain word into a URL, e.g. `http://wapuu`.
			$attr['default_avatar'] = '';
		}

		return $attr;
	}

	/**
	 * Render the HTML markup for an instance of [camptix_attendees].
	 *
	 * @param array $attr Sanitized shortcode attributes.
	 *
	 * @return string     HTML
	 */
	protected function render_attendees_list( $attr ) {
		global $camptix;

		$query_args = array();
		if ( is_array( $attr['tickets'] ) && count( $attr['tickets'] ) > 0 ) {
			$query_args['meta_query'] = array(
				array(
					'key'     => 'tix_ticket_id',
					'compare' => 'IN',
					'value'   => $attr['tickets'],
				),
			);
		}

		$questions = $this->get_questions_from_titles( $attr['questions'] );

		ob_start();
		?>
		<div id="tix-attendees">
			<ul class="tix-attendee-list tix-columns-<?php echo absint( $attr['columns'] ); ?>">
				<?php
				$attendees = array();

				if ( $attr['posts_per_page'] > 0 ) {
					$attendee_args = apply_filters(
						'camptix_attendees_shortcode_query_args',
						array_merge(
							array(
								'post_type'        => 'tix_attendee',
								'posts_per_page'   => $attr['posts_per_page'],
								'post_status'      => array( 'publish', 'pending' ),
								'order'            => $attr['order'],
								'orderby'          => $attr['orderby'],
								'fields'           => 'ids', // ! no post objects
								'cache_results'    => false,
								'suppress_filters' => false, // Required for posts_orderby filter.
							),
							$query_args
						),
						$attr
					);

					// Use a Unicode 5.2 collation for locale-aware sorting when ordering by title.
					$collate_filter = null;
					if ( 'title' === $attr['orderby'] ) {
						$collate_filter = function ( $orderby ) {
							return str_replace(
								'.post_title ',
								'.post_title COLLATE utf8mb4_unicode_520_ci ',
								$orderby
							);
						};
						add_filter( 'posts_orderby', $collate_filter );
					}

					// Get every ID at once. Paging here would repeat the whole filtered sort for each page.
					$attendees = get_posts( $attendee_args );

					if ( $collate_filter ) {
						remove_filter( 'posts_orderby', $collate_filter );
					}
				}

				// Load the data in batches, to keep memory use down on large events.
				foreach ( array_chunk( $attendees, 200 ) as $attendee_ids ) {
					// Callbacks on `get_post_metadata` can ask for the post, so avoid a query for each attendee.
					_prime_post_caches( $attendee_ids, false, false );

					// Disable object cache for prepared metadata.
					$camptix->filter_post_meta = $camptix->prepare_metadata_for( $attendee_ids );

					foreach ( $attendee_ids as $attendee_id ) {
						$attendee_answers = (array) get_post_meta( $attendee_id, 'tix_questions', true );

						// Skip attendees marked as private.
						$privacy = get_post_meta( $attendee_id, 'tix_privacy', true );
						if ( 'private' === $privacy ) {
							continue;
						}

						echo '<li>';

						$first = get_post_meta( $attendee_id, 'tix_first_name', true );
						$last  = get_post_meta( $attendee_id, 'tix_last_name', true );

						echo get_avatar( get_post_meta( $attendee_id, 'tix_email', true ), $attr['size'], $attr['default_avatar'] ); // phpcs:ignore
						?>

						<div class="tix-field tix-attendee-name">
							<?php
								echo $camptix->format_name_string( // phpcs:ignore
									'<span class="tix-first">%first%</span> <span class="tix-last">%last%</span>',
									esc_html( $first ),
									esc_html( $last )
								);
							?>
						</div>

						<?php foreach ( $questions as $question ) :
							if ( ! empty( $attendee_answers[ $question->ID ] ) ) : ?>
								<div class="tix-field tix-<?php echo esc_attr( $question->post_name ); ?>">
									<?php
									$answer = $attendee_answers[ $question->ID ];

									/**
									 * Make sure values stored as arrays are displayed as a comma separated list.
									 */
									if ( is_array( $answer ) ) {
										/* translators: used between list items, there is a space after the comma */
										$answer = implode( __( ', ', 'wordcamporg' ), $answer );
									}

									echo esc_html( $answer );
									?>
								</div>
							<?php endif; ?>
						<?php endforeach; ?>

						<?php
						/**
						 * Action: Fires at the end of each item in the [camptix_attendees] list.
						 *
						 * @param WP_Post $attendee_id The post object for the attendee
						 */
						do_action( 'camptix_attendees_shortcode_item', $attendee_id );

						echo '</li>';
					} // foreach

					$camptix->filter_post_meta = false; // cleanup.
				} // foreach batch
				?>
			</ul>
		</div>
		<br class="tix-clear"/>
		<?php
		wp_reset_postdata();

		return ob_get_clean();
	}

	/**
	 * Get full `tix_question` posts from their corresponding titles
	 *
	 * @param string $titles Pipe-separated list of `tix_question` titles.
	 *
	 * @return array Array of question post objects matched to the given titles.
	 */
	protected function get_questions_from_titles( $titles ) {
		/** @var $camptix CampTix_Plugin */
		global $camptix;

		if ( empty( $titles ) ) {
			return array();
		}

		$slugs         = array_map( 'sanitize_title', explode( '|', $titles ) );
		$all_questions = $camptix->get_all_questions();
		$questions     = array();

		foreach ( $slugs as $slug ) {
			$matched = wp_list_filter( $all_questions, array( 'post_name' => $slug ) );

			if ( ! empty( $matched ) ) {
				$questions = array_merge( $questions, $matched );
			}
		}

		return $questions;
	}

	/**
	 * Callback for the [camptix_stats] shortcode.
	 */
	public function shortcode_stats( $atts ) {
		global $camptix;

		return isset( $atts['stat'] ) ? $camptix->get_stats( $atts['stat'] ) : '';
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing

	/**
	 * Executes during template_redirect, watches for the private
	 * shortcode form submission, searches attendees, sets view token cookies.
	 *
	 * @see shortcode_private
	 */
	public function shortcode_private_template_redirect() {
		global $camptix;

		// Indicates this function did run, nothing more.
		$this->did_shortcode_private_template_redirect = true;

		if ( isset( $_POST['tix_private_shortcode_submit'] ) ) {
			$email = isset( $_POST['tix_email'] ) ? trim( stripslashes( $_POST['tix_email'] ) ) : '';

			// Remove cookies if a previous one was set.
			if ( isset( $_COOKIE['tix_view_token'] ) ) {
				setcookie( 'tix_view_token', '', time() - 60 * 60, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
				unset( $_COOKIE['tix_view_token'] );
			}

			if ( empty( $email ) ) {
				return $camptix->error( __( 'Please enter the e-mail address that was used to register for your ticket.', 'wordcamporg' ) );
			}

			if ( ! is_email( $email ) ) {
				return $camptix->error( __( 'The e-mail address you have entered does not seem to be valid.', 'wordcamporg' ) );
			}

			$attendees = get_posts( array(
				'posts_per_page' => 50, // Get all tickets associated with this email, which can be more than 1.
				'post_type' => 'tix_attendee',
				'post_status' => 'publish',
				'meta_query' => array(
					array(
						'key' => 'tix_email',
						'value' => $email,
					),
				),
			) );

			if ( $attendees ) {
				$attendee = $attendees[0];

				$view_token = $this->get_view_token_for_attendee( $attendee->ID );
				setcookie( 'tix_view_token', $view_token, time() + 60 * 60 * 48, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
				$_COOKIE['tix_view_token'] = $view_token;

				foreach ( $attendees as $attendee ) {
					$count = get_post_meta( $attendee->ID, 'tix_private_form_submit_count', true );
					if ( ! $count ) {
						$count = 0;
					}
					$count++;
					update_post_meta( $attendee->ID, 'tix_private_form_submit_count', $count );
					add_post_meta( $attendee->ID, 'tix_private_form_submit_ip', @$_SERVER['REMOTE_ADDR'] ?? '' );
					$this->log( sprintf( 'Viewing private content using %s', $_SERVER['REMOTE_ADDR'] ?? '' ), $attendee->ID );
				}
			} else {
				$this->log( __( 'The information you have entered is incorrect. Please try again.', 'wordcamporg' ) );
			}
		}
	}

	/**
	 * Leaves pages with [camptix_private] sections out of search results for visitors.
	 *
	 * Only people who can edit those pages find them through search.
	 *
	 * @param string $search Search clause for the WHERE part of the query.
	 *
	 * @return string
	 */
	public function leave_private_pages_out_of_search( $search ) {
		global $wpdb;

		if ( '' === $search || current_user_can( 'edit_others_posts' ) ) {
			return $search;
		}

		return $search . $wpdb->prepare(
			" AND {$wpdb->posts}.post_content NOT LIKE %s",
			'%' . $wpdb->esc_like( '[camptix_private' ) . '%'
		);
	}

	/**
	 * Keeps pages with [camptix_private] sections out of what Jetpack syncs to WordPress.com.
	 *
	 * WordPress.com search then leaves them out too, like search on the site does.
	 *
	 * @param bool    $prevent Whether Jetpack should withhold the post data.
	 * @param WP_Post $post    The post Jetpack is about to send.
	 *
	 * @return bool
	 */
	public function leave_private_pages_out_of_sync( $prevent, $post ) {
		if ( $prevent ) {
			return $prevent;
		}

		return isset( $post->post_content ) && false !== stripos( $post->post_content, '[camptix_private' );
	}

	/**
	 * [camptix_private] shortcode callback, depends on the template redirect
	 * part to set cookies, looks for attendee by post by view token, compares
	 * requested ticket ids and shows content or login form.
	 *
	 * @see shortcode_private_template_redirect
	 * @see shortcode_private_login_form
	 * @see shortcode_private_display_content
	 */
	public function shortcode_private( $atts, $content ) {
		global $camptix;

		if ( ! $this->did_shortcode_private_template_redirect ) {
			return __( 'An error has occurred.', 'wordcamporg' );
		}

		// Lazy load the camptix js.
		wp_enqueue_script( 'camptix' );

		// Don't cache this page.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		$args = shortcode_atts(
			array(
				'ticket_ids'               => null,
				'logged_out_message'       => '',
				'logged_out_message_after' => '',
			),
			$atts
		);

		$can_view_content = false;

		// Look up attendees by the view token cookie. The meta_query compares with
		// the DB collation, which folds case and trailing spaces, so a matched
		// token is re-checked below with hash_equals().
		$view_token = isset( $_COOKIE['tix_view_token'] ) && is_string( $_COOKIE['tix_view_token'] )
			? $_COOKIE['tix_view_token']
			: '';

		if ( '' !== $view_token ) {
			$attendees_params = apply_filters(
				'camptix_private_attendees_parameters',
				array(
					'posts_per_page' => -1,
					'no_found_rows' => true,
					'post_type' => 'tix_attendee',
					'post_status' => 'publish',
					'meta_query' => array(
						array(
							'key' => self::VIEW_TOKEN_META_KEY,
							'value' => $view_token,
						),
					),
				)
			);
			$attendees        = get_posts( $attendees_params );

			// Having attendees is one piece of the puzzle.
			// Making sure they have the right tickets is the other.
			if ( $attendees ) {
				$attendee = $attendees[0];
				$stored   = (string) get_post_meta( $attendee->ID, self::VIEW_TOKEN_META_KEY, true );

				// The meta_query above compares with the DB collation, which folds
				// case and trailing spaces, so require an exact match here.
				$token_ok = hash_equals( $stored, $view_token );

				if ( $token_ok ) {
					if ( $args['ticket_ids'] ) {
						$args['ticket_ids'] = array_map( 'intval', explode( ',', $args['ticket_ids'] ) );
					} else {
						$can_view_content = true;
					}

					// If at least one ticket is found, break.
					if ( $args['ticket_ids'] ) {
						foreach ( $attendees as $attendee ) {
							if ( in_array( get_post_meta( $attendee->ID, 'tix_ticket_id', true ), $args['ticket_ids'] ) ) {
								$can_view_content = true;
								break;
							}
						}
					}
				}

				if ( ! $can_view_content && isset( $_POST['tix_private_shortcode_submit'] ) ) {
					$camptix->error( __( 'Sorry, but your ticket does not allow you to view this content.', 'wordcamporg' ) );
				}
			} else {
				if ( isset( $_POST['tix_private_shortcode_submit'] ) ) {
					$camptix->error( __( 'Sorry, but your ticket does not allow you to view this content.', 'wordcamporg' ) );
				}
			}
		}

		if ( $can_view_content && $attendee ) {
			if ( isset( $_POST['tix_private_shortcode_submit'] ) ) {
				$camptix->info( __( 'Success! Enjoy your content!', 'wordcamporg' ) );
			}

			return $this->shortcode_private_display_content( $args, $content );
		} else {
			if ( ! isset( $_POST['tix_private_shortcode_submit'] ) ) {
				$camptix->notice( __( 'The content on this page is private. Please log in using the form below.', 'wordcamporg' ) );
			}

			return $this->shortcode_private_login_form( $args, $content );
		}
	}

	/**
	 * [camptix_private] shortcode, displays the login form.
	 */
	public function shortcode_private_login_form( $atts, $content ) {
		$email = isset( $_POST['tix_email'] ) ? $_POST['tix_email'] : '';
		ob_start();

		// @todo Note that in order to include HTML markup in the logged out message, the shortcode
		// attribute needs to enclose the value in single instead of double quotes. TinyMCE enforces
		// double quotes on HTML attributes, which will break the shortcode if it also uses double quotes.
		if ( ! empty( $atts['logged_out_message'] ) ) {
			echo wp_kses_post( wpautop( $atts['logged_out_message'] ) );
		}

		?>
		<div id="tix">
			<?php do_action( 'camptix_notices' ); ?>
			<form method="POST" action="#tix">
				<input type="hidden" name="tix_private_shortcode_submit" value="1" />
				<input type="hidden" name="tix_post_id" value="<?php the_ID(); ?>" />
				<table class="tix-private-form">
					<tr>
						<th class="tix-left" colspan="2"><?php esc_html_e( 'Have a ticket? Sign in', 'wordcamporg' ); ?></th>
					</tr>
					<tr>
						<td class="tix-left"><?php esc_html_e( 'E-mail', 'wordcamporg' ); ?></td>
						<td class="tix-right"><input name="tix_email" value="<?php echo esc_attr( $email ); ?>" type="text" /></td>
					</tr>
				</table>
				<p class="tix-submit">
					<input type="submit" value="<?php esc_attr_e( 'Login &rarr;', 'wordcamporg' ); ?>">
					<br class="tix-clear">
				</p>
			</form>
		</div>
		<?php

		if ( isset( $atts['logged_out_message_after'] ) ) {
			// Call a callback function, for situations where advanced HTML, scripting, etc is desired.
			if ( 'callback' === $atts['logged_out_message_after'] ) {
				do_action( 'camptix_logged_out_message_after' );
			} else {
				echo wp_kses_post( wpautop( $atts['logged_out_message_after'] ) );
			}
		}

		$content = ob_get_contents();
		ob_end_clean();
		return $content;
	}

	/**
	 * [camptix_private] shortcode, this part displays the actual content in a #tix div
	 * with notices.
	 */
	public function shortcode_private_display_content( $atts, $content ) {
		ob_start();
		echo '<div id="tix">';
		do_action( 'camptix_notices' );

		echo do_shortcode( $content );

		echo '</div>';
		$content = ob_get_contents();
		ob_end_clean();
		return $content;
	}

	/**
	 * Meta key holding the [camptix_private] view token.
	 *
	 * Versioned so the previous IP-derived md5 values, stored under
	 * 'tix_view_token', are never read again and so cannot be replayed.
	 */
	const VIEW_TOKEN_META_KEY = 'tix_view_token_v2';

	/**
	 * Return the view token shared by every attendee record with this e-mail.
	 *
	 * Reuses a stored token or mints one, then writes it to any record whose value
	 * differs — on each form submission, so records added later pick it up.
	 *
	 * @param int $attendee_id
	 * @return string
	 */
	public function get_view_token_for_attendee( $attendee_id ) {
		$email = get_post_meta( $attendee_id, 'tix_email', true );

		$ids = get_posts( array(
			'posts_per_page' => -1, // The invariant needs every record for this e-mail.
			'no_found_rows'  => true,
			'post_type'      => 'tix_attendee',
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'   => 'tix_email',
					'value' => $email,
				),
			),
		) );

		if ( ! in_array( $attendee_id, $ids, true ) ) {
			$ids[] = $attendee_id;
		}

		// Reuse a token already stored for this e-mail.
		$view_token = '';
		foreach ( $ids as $id ) {
			$stored = get_post_meta( $id, self::VIEW_TOKEN_META_KEY, true );
			if ( $stored ) {
				$view_token = $stored;
				break;
			}
		}

		if ( ! $view_token ) {
			$view_token = wp_generate_password( 32, false );
		}

		// Converge every record sharing this e-mail on the one token.
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, self::VIEW_TOKEN_META_KEY, true ) !== $view_token ) {
				update_post_meta( $id, self::VIEW_TOKEN_META_KEY, $view_token );
			}
		}

		return $view_token;
	}

	/**
	 * Clear the view token when an attendee's e-mail actually changes.
	 *
	 * On the add/update_post_metadata filters (before the write), so the old
	 * e-mail is still readable to compare. Covers the form, admin edits and the
	 * privacy eraser; a name or answer edit does not clear it.
	 *
	 * @param mixed  $check
	 * @param int    $object_id
	 * @param string $meta_key
	 * @param mixed  $meta_value
	 * @return mixed
	 */
	public function clear_view_token_on_email_change( $check, $object_id, $meta_key, $meta_value ) {
		if ( 'tix_email' === $meta_key && 'tix_attendee' === get_post_type( $object_id ) ) {
			if ( get_post_meta( $object_id, 'tix_email', true ) !== $meta_value ) {
				delete_post_meta( $object_id, self::VIEW_TOKEN_META_KEY );
			}
		}

		return $check;
	}
}

// Register this class as a CampTix Addon.
camptix_register_addon( 'CampTix_Addon_Shortcodes' );
