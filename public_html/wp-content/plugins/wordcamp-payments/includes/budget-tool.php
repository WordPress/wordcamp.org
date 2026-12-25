<?php

use WordCamp\Utilities\Currency_XRT_Client;
use WordPressdotorg\MU_Plugins\Utilities\Export_CSV;
use function WordCamp\Sunrise\get_top_level_domain;

class WordCamp_Budget_Tool {

	/**
	 * Option holding the deputies' notes on this camp's budget (#1023).
	 *
	 * Kept out of `wcb_budget` on purpose. The budget page prints the whole of `wcb_budget` into a
	 * hidden field for everyone who can open it, organizers included, and validate() rebuilds the line
	 * lists on every save. In their own option the notes stay private, and no save, approval, Reset or
	 * backup rotation touches them.
	 */
	public const NOTES_OPTION = 'wcb_budget_notes';

	/**
	 * Attach hooks & filters on load.
	 */
	public static function load() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_filter( 'heartbeat_received', array( __CLASS__, 'heartbeat_received' ), 10, 2 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 10, 4 );
		add_action( 'admin_post_wcb_budget_add_note', array( __CLASS__, 'handle_add_note' ) );
	}

	/**
	 * Add the budget-related pages to the admin menu.
	 */
	public static function admin_menu() {
		add_submenu_page(
			'wordcamp-budget',
			esc_html__( 'WordCamp Budget', 'wordcamporg' ),
			esc_html__( 'Budget', 'wordcamporg' ),
			WordCamp_Budgets::VIEWER_CAP,
			'wordcamp-budget'
		);

		register_setting(
			'wcb_budget_noop',
			'wcb_budget_noop',
			array( __CLASS__, 'validate' )
		);

		add_action( 'wcb_render_budget_page', array( __CLASS__, 'render' ) );
	}

	/**
	 * If there is form data, validate and process/save it.
	 */
	public static function validate( $noop ) {
		if ( empty( $_POST['_wcb_budget_data'] ) ) {
			return;
		}

		if ( empty( $_REQUEST['_wpnonce'] ) || ! wp_verify_nonce( $_REQUEST['_wpnonce'], 'wcb_budget_noop-options' ) ) {
			return;
		}

		if ( ! current_user_can( WordCamp_Budgets::ADMIN_CAP ) ) {
			return;
		}

		$budget = self::_get_budget();
		$data   = json_decode( wp_unslash( $_POST['_wcb_budget_data'] ), true );
		$user   = get_user_by( 'id', get_current_user_id() );

		$valid_attributes = array( 'type', 'category', 'amount', 'note', 'link', 'name', 'value' );
		foreach ( $data as &$item ) {
			$_item = array();
			foreach ( $item as $key => $value ) {
				if ( ! in_array( $key, $valid_attributes ) ) {
					continue;
				}

				if ( 'amount' === $key ) {
					$value = round( floatval( $value ), 2 );
				}

				$_item[ $key ] = $value;
			}

			$item = $_item;
		}

		if ( ! empty( $_POST['wcb-budget-download-csv'] ) ) {
			$column_headers = Export_CSV::esc_csv( array( 'Type', 'Category', 'Detail', 'Amount', 'Link', 'Total' ) );
			$csv_data       = array();

			$meta = wp_list_filter( $data, array( 'type' => 'meta' ) );

			foreach ( $data as $raw ) {
				if ( 'meta' === $raw['type'] ) {
					continue;
				}
				$raw['amount'] = 'income' === $raw['type'] ? (float) $raw['amount'] : (float) $raw['amount'] * -1;

				$total = self::_get_real_value( $raw['amount'], $raw['link'], $meta );
				$row   = array(
					$raw['type'],
					$raw['category'],
					$raw['note'],
					$raw['amount'],
					$raw['link'],
					$total,
				);

				$csv_data[] = Export_CSV::esc_csv( $row );
			}

			$exporter = new Export_CSV( array(
				'filename' => array( 'budget', get_wordcamp_name(), wp_date( 'Y-m-d' ) ),
				'headers'  => $column_headers,
				'data'     => $csv_data,
			) );

			$exporter->emit_file();
			return;
		}

		if ( 'draft' === $budget['status'] && ! empty( $_POST['wcb-budget-save-draft'] ) ) {
			// Save draft.
			$budget['prelim'] = $data;
		} elseif ( 'draft' === $budget['status'] && ! empty( $_POST['wcb-budget-submit'] ) ) {
			// Submit for Approval.
			$budget['prelim'] = $data;
			$budget['status'] = 'pending';
			$event_name       = get_wordcamp_name();
			$budget_link      = esc_url_raw( add_query_arg( 'page', 'wordcamp-budget', admin_url( 'admin.php' ) ) );
			$wordcamp         = get_wordcamp_post();
			$tracker_link     = self::_get_tracker_url( $wordcamp );
			$sender           = $wordcamp->meta['E-mail Address'][0] ?? '';
			$headers          = $sender ? array( 'Reply-To: ' . $sender ) : array();

			$content  = "A budget approval request has been submitted for {$event_name} by {$user->user_login}:\n\n";
			$content .= "Budget page: {$budget_link}\n";
			if ( $tracker_link ) {
				$content .= "Tracker entry: {$tracker_link}\n";
			}
			$content .= "\nYours, Mr. Budget Tool";

			wp_mail( 'support@wordcamp.org', 'Budget Approval Requested: ' . $event_name, $content, $headers );

		} elseif ( 'draft' === $budget['status'] && ! empty( $_POST['wcb-budget-request-review'] ) ) {
			// Save draft and request review.
			$budget['prelim'] = $data;
			$event_name       = get_wordcamp_name();
			$budget_link      = esc_url_raw( add_query_arg( 'page', 'wordcamp-budget', admin_url( 'admin.php' ) ) );
			$wordcamp         = get_wordcamp_post();
			$tracker_link     = self::_get_tracker_url( $wordcamp );
			$sender           = $wordcamp->meta['E-mail Address'][0] ?? '';
			$headers          = $sender ? array( 'Reply-To: ' . $sender ) : array();

			$content  = "A budget review has been requested for {$event_name} by {$user->user_login}:\n\n";
			$content .= "Budget page: {$budget_link}\n";
			if ( $tracker_link ) {
				$content .= "Tracker entry: {$tracker_link}\n";
			}
			$content .= "\nYours, Mr. Budget Tool";

			wp_mail( 'support@wordcamp.org', 'Budget Review Requested: ' . $event_name, $content, $headers );

		} elseif ( 'pending' === $budget['status'] && current_user_can( 'wcb_approve_budget' ) ) {
			if ( ! empty( $_POST['wcb-budget-reject'] ) ) {
				$budget['status'] = 'draft';
			} elseif ( ! empty( $_POST['wcb-budget-approve'] ) ) {
				$budget['status']      = 'approved';
				$budget['approved_by'] = $user->ID;

				// Clone the approved prelim. budget.
				$budget['approved'] = $budget['prelim'];
				$budget['working']  = $budget['prelim'];

				self::update_sponsorship_grant( $budget['approved'] );
			}
		} elseif ( 'approved' === $budget['status'] && ! empty( $_POST['wcb-budget-update-working'] ) ) {
			$budget['working'] = $data;
		} elseif ( 'approved' === $budget['status'] && ! empty( $_POST['wcb-budget-reset'] ) ) {
			$budget['working'] = $budget['approved'];
		}

		$budget['updated']    = time();
		$budget['updated_by'] = $user->ID;

		self::rotate_backups();
		update_option( 'wcb_budget', $budget, 'no' );
		return;
	}

	/**
	 * Copy the approved Community Sponsorships income to the camp's Global Sponsorship Grant on its tracker entry.
	 *
	 * @param array $lines The approved budget's lines.
	 */
	private static function update_sponsorship_grant( array $lines ): void {
		$grant_lines = wp_list_filter(
			$lines,
			array(
				'type' => 'income',
				'note' => 'Community Sponsorships',
			)
		);

		$meta   = wp_list_filter( $lines, array( 'type' => 'meta' ) );
		$amount = 0;

		foreach ( $grant_lines as $line ) {
			$amount += self::_get_real_value( (float) $line['amount'], $line['link'] ?? null, $meta );
		}

		// Every new budget starts with the line at 0, so an untouched line mustn't wipe a grant entered by hand.
		if ( round( $amount, 2 ) <= 0 ) {
			return;
		}

		$currency = (string) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'currency' ) ), 'value' ) );
		$wordcamp = get_wordcamp_post();

		// The budget is posted by the organizer, so only a currency the tracker offers is copied.
		if ( ! $wordcamp || ! array_key_exists( $currency, WordCamp_Budgets::get_currencies() ) ) {
			return;
		}

		$amount = number_format( $amount, 2, '.', '' );

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );

		update_post_meta( $wordcamp->ID, 'Global Sponsorship Grant Amount', $amount );
		update_post_meta( $wordcamp->ID, 'Global Sponsorship Grant Currency', $currency );

		// Shows on the tracker entry's log, like the notes deputies add there.
		add_post_meta(
			$wordcamp->ID,
			'_note',
			array(
				'timestamp' => time(),
				'user_id'   => get_current_user_id(),
				'message'   => sprintf( 'Global Sponsorship Grant set to %1$s %2$s from the approved budget.', $amount, $currency ),
			)
		);

		restore_current_blog();
	}

	/**
	 * Get the latest exchange rates, so the budget page can show each amount in US dollars.
	 *
	 * Kept network-wide until the next UTC midnight, so the rates service is asked once a day rather than once per camp.
	 *
	 * @return float[] Units of each currency per US dollar, keyed by currency code. Empty when the rates can't be fetched.
	 */
	private static function get_usd_rates(): array {
		$rates = get_site_transient( 'wcb_budget_usd_rates' );

		if ( is_array( $rates ) ) {
			return $rates;
		}

		$rates = ( new Currency_XRT_Client() )->get_rates( gmdate( 'Y-m-d' ) );
		$rates = is_wp_error( $rates ) ? array() : $rates;

		// A failed fetch retries for several seconds, so it's remembered too, though not for as long.
		set_site_transient( 'wcb_budget_usd_rates', $rates, $rates ? strtotime( 'tomorrow' ) - time() : HOUR_IN_SECONDS );

		return $rates;
	}

	/**
	 * Whether the current user can read and add budget notes.
	 *
	 * Notes are internal to deputies and program managers, so this is the same check as the
	 * Approve and Reject buttons. Organizers don't see them.
	 *
	 * @return bool
	 */
	public static function can_manage_notes() {
		return current_user_can( 'wcb_approve_budget' );
	}

	/**
	 * Get the notes on this camp's budget, oldest first.
	 *
	 * @return array[] Each note has `timestamp`, `author_id`, `message` and `status`, the budget's
	 *                 status when the note was written.
	 */
	public static function get_notes() {
		$notes = get_option( self::NOTES_OPTION, array() );

		return is_array( $notes ) ? $notes : array();
	}

	/**
	 * Add a note to this camp's budget. It doesn't change the budget itself.
	 *
	 * @param string $message   The note, unslashed.
	 * @param int    $author_id
	 *
	 * @return bool False when the note is empty.
	 */
	public static function add_note( $message, $author_id ) {
		$message = sanitize_textarea_field( $message );

		if ( '' === $message ) {
			return false;
		}

		$notes   = self::get_notes();
		$notes[] = array(
			'timestamp' => time(),
			'author_id' => (int) $author_id,
			'message'   => $message,
			'status'    => self::_get_budget()['status'],
		);

		return update_option( self::NOTES_OPTION, $notes, false );
	}

	/**
	 * Save a note from the budget page's notes form, then go back to the tab it was added on.
	 */
	public static function handle_add_note() {
		check_admin_referer( 'wcb_budget_add_note', 'wcb_budget_note_nonce' );

		if ( ! self::can_manage_notes() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to add budget notes.', 'wordcamporg' ), 403 );
		}

		$message = isset( $_POST['wcb_budget_note'] ) ? wp_unslash( $_POST['wcb_budget_note'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized in add_note().
		$added   = self::add_note( $message, get_current_user_id() );

		// Not a query arg: the page's tab links and the budget form's referer would carry it on, and
		// the notice would show again after the next save or approval.
		set_transient( self::note_notice_key(), $added ? 'added' : 'empty', MINUTE_IN_SECONDS );

		$view = isset( $_POST['wcb-view'] ) ? sanitize_key( $_POST['wcb-view'] ) : '';
		$args = array( 'page' => 'wordcamp-budget' );

		if ( in_array( $view, array( 'prelim', 'working', 'approved' ), true ) ) {
			$args['wcb-view'] = $view;
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Get the result of the current user's last note, and clear it so it's only shown once.
	 *
	 * @return string `added`, `empty`, or an empty string when there's nothing to show.
	 */
	public static function pop_note_notice() {
		$notice = get_transient( self::note_notice_key() );
		delete_transient( self::note_notice_key() );

		return in_array( $notice, array( 'added', 'empty' ), true ) ? $notice : '';
	}

	/**
	 * The transient holding the current user's note result, for the notice after the redirect.
	 *
	 * @return string
	 */
	private static function note_notice_key() {
		return 'wcb_budget_note_notice_' . get_current_user_id();
	}

	/**
	 * Rotate the backup of budgets to make room for a new one.
	 *
	 * _This must be called before a new budget is written to the `wcb_budget` option._
	 *
	 * There've been a few reports of budgets being lost while saving, but so far we haven't been able to
	 * reproduce the bug. The budget is critical information, and time-consuming to re-enter, so having a backup
	 * gives us a safety net until we can find and fix the bug, and protects against future bugs and user error as
	 * well.
	 *
	 * 3 backups are kept, because the organizer might make several changes before they realized they lost
	 * something, or in an attempt to recover it.
	 */
	private static function rotate_backups() {
		update_option( 'wcb_budget_backup_3', get_option( 'wcb_budget_backup_2' ), false );
		update_option( 'wcb_budget_backup_2', get_option( 'wcb_budget_backup_1' ), false );
		update_option( 'wcb_budget_backup_1', get_option( 'wcb_budget'          ), false );
	}

	/**
	 * Enqueue the JS used to render the budget UI.
	 */
	public static function enqueue_scripts() {
		$screen = get_current_screen();

		wp_enqueue_script( 'select2' );
		wp_enqueue_style( 'select2' );

		if ( 'toplevel_page_wordcamp-budget' === $screen->id ) {
			wp_enqueue_script(
				'wcb-budget-tool',
				plugins_url( 'javascript/budget-tool.js', __DIR__ ),
				array( 'backbone', 'jquery', 'jquery-ui-sortable', 'heartbeat', 'underscore', 'select2' ),
				4,
				true
			);

			wp_localize_script(
				'wcb-budget-tool',
				'networkStatus',
				array(
					'isNextGenWordCamp' => is_wordcamp_type('next-gen'),
				)
			);
		}
	}

	/**
	 * Helper function to get the real (total) value of an entry.
	 * For example, if a line item is 10 per attendee, with 100 attendees, the result will be 1000.
	 *
	 * See wcb.linkData in ../javascript/budget-tool.js.
	 *
	 * @param float       $value The value of the current entry.
	 * @param string|null $link  The quantity-type of the entry (per attendee, per day, etc), or null if plain value.
	 * @param array       $meta  The metadata for this budget, which contains the attendee, speaker, etc counts.
	 * @return int
	 */
	private static function _get_real_value( float $value, $link, $meta ) {
		// The metadata is an array of arrays, so we can filter out the relevant item, pluck just the value, then retrieve it.
		$count_speakers   = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'speakers' ) ), 'value' ) );
		$count_volunteers = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'volunteers' ) ), 'value' ) );
		$count_organizers = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'organizers' ) ), 'value' ) );
		$count_sponsors   = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'sponsor-tickets' ) ), 'value' ) );
		$count_attendees  = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'attendees' ) ), 'value' ) );
		$count_days       = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'days' ) ), 'value' ) );
		$count_tracks     = (int) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'tracks' ) ), 'value' ) );
		$ticket_price     = (float) current( wp_list_pluck( wp_list_filter( $meta, array( 'name' => 'ticket-price' ) ), 'value' ) );

		switch ( $link ) {
			case 'per-speaker':
				return $value * $count_speakers;
			case 'per-volunteer':
				return $value * $count_volunteers;
			case 'per-organizer':
				return $value * $count_organizers;
			case 'per-sponsor':
				return $value * $count_sponsors;
			case 'per-speaker-volunteer':
				return $value * $count_speakers + $value * $count_volunteers;
			case 'per-speaker-volunteer-organizer':
				return $value * $count_speakers + $value * $count_volunteers + $value * $count_organizers;
			case 'per-attendee':
				return $value * $count_attendees;
			case 'per-attendee-sponsor':
				return $value * $count_attendees + $value * $count_sponsors;
			case 'per-day':
				return $value * $count_days;
			case 'per-track':
				return $value * $count_tracks;
			case 'ticket-price-x-attendees':
				return $ticket_price * $count_attendees;
		}

		return $value;
	}

	/**
	 * Get the URL to the WordCamp tracker entry on central.wordcamp.org.
	 */
	private static function _get_tracker_url( $wordcamp = null ) {
		if ( ! $wordcamp ) {
			$wordcamp = get_wordcamp_post();
		}
		if ( ! $wordcamp ) {
			return '';
		}

		return sprintf(
			'https://central.wordcamp.%s/wp-admin/post.php?post=%d&action=edit',
			get_top_level_domain(),
			$wordcamp->ID
		);
	}

	/**
	 * Helper function to get the current budget.
	 */
	private static function _get_budget() {
		$budget = get_option(
			'wcb_budget',
			array(
				'status' => 'draft',
				'prelim' => self::_get_default_budget(),
			)
		);

		return $budget;
	}

	/**
	 * Helper function to get the default budget.
	 */
	private static function _get_default_budget() {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$default_budget = array(
			array( 'type' => 'meta', 'name' => 'attendees', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'days', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'tracks', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'speakers', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'volunteers', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'organizers', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'sponsor-tickets', 'value' => 0 ),
			array( 'type' => 'meta', 'name' => 'currency', 'value' => 'USD' ),
			array( 'type' => 'meta', 'name' => 'ticket-price', 'value' => 0 ),

			array( 'type' => 'income', 'category' => 'other', 'note' => 'Tickets Income', 'amount' => 0, 'link' => 'ticket-price-x-attendees' ),
			array( 'type' => 'income', 'category' => 'other', 'note' => 'Community Sponsorships', 'amount' => 0 ),
			array( 'type' => 'income', 'category' => 'other', 'note' => 'Local Sponsorships', 'amount' => 0 ),
			array( 'type' => 'income', 'category' => 'other', 'note' => 'Microsponsors', 'amount' => 0 ),

			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Venue', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Wifi Costs', 'amount' => 0, 'link' => 'per-day' ),
			array( 'type' => 'expense', 'category' => 'audio-visual', 'note' => 'Video recording', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'audio-visual', 'note' => 'Projector rental', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'audio-visual', 'note' => 'Livestream', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'signage-badges', 'note' => 'Printing', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'signage-badges', 'note' => 'Badges', 'amount' => 0, 'link' => 'per-attendee' ),
			array( 'type' => 'expense', 'category' => 'food-beverages', 'note' => 'Snacks', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'food-beverages', 'note' => 'Lunch', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'food-beverages', 'note' => 'Coffee', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'swag', 'note' => 'T-shirts', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'speaker-event', 'note' => 'Speakers Dinner', 'amount' => 0, 'link' => 'per-speaker' ),
			array( 'type' => 'expense', 'category' => 'comped-tickets', 'note' => 'For speakers, special guests, members of the press, volunteers, etc.', 'amount' => 0 ),
		);

		$extra_budget_for_next_gen = array(
			array( 'type' => 'meta', 'name' => 'format', 'value' => '', 'placeholder' => 'e.g. Workshop, Contributing, Networking' ),
		);

		if ( is_wordcamp_type('next-gen') ) {
			// $extra_budget_for_next_gen should be positioned after the 'days' element for proper ordering.
			$insert_position = array_search( 'days', array_column( $default_budget, 'name' ), true ) + 1;
			array_splice( $default_budget, $insert_position, 0, $extra_budget_for_next_gen );

			// Filter out items.
			$default_budget = array_filter(
				$default_budget,
				function ( $item ) {
					return (
						( ! isset($item['category']) || 'speaker-event' !== $item['category'] ) &&
						( ! isset($item['name']) || 'tracks' !== $item['name'] )
					);
				}
			);
		}

		if ( self::_is_campus_connect() ) {
			$default_budget = self::_get_campus_connect_budget( $default_budget );
		}

		return $default_budget;
		// phpcs:enable
	}

	/**
	 * Whether the current site belongs to a Campus Connect event.
	 *
	 * The subtype is stored on the event's tracker post on Central, not on the event site itself.
	 *
	 * @return bool
	 */
	private static function _is_campus_connect() {
		$wordcamp = get_wordcamp_post();

		return $wordcamp && isset( $wordcamp->meta['event_subtype'][0] ) && 'campusconnect' === $wordcamp->meta['event_subtype'][0];
	}

	/**
	 * Build the default budget for Campus Connect events.
	 *
	 * Keeps the meta rows (attendees, days, etc.) from the standard budget, but replaces the income and expense
	 * rows. There is no ticket income or microsponsor income. Campus Connect events are typically funded by the
	 * Global Sponsorship, and the host university covers the venue and equipment, so those rows start at 0.
	 *
	 * @param array $standard_budget The default budget after any network-specific changes.
	 *
	 * @return array
	 */
	private static function _get_campus_connect_budget( $standard_budget ) {
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$meta_rows = array_filter(
			$standard_budget,
			function ( $item ) {
				return 'meta' === $item['type'];
			}
		);

		$income = array(
			array( 'type' => 'income', 'category' => 'other', 'note' => 'Community Sponsorships', 'amount' => 0 ),
			array( 'type' => 'income', 'category' => 'other', 'note' => 'Local Sponsorships', 'amount' => 0 ),
		);

		$expenses = array(
			// Typically covered by the Global Sponsorship.
			array( 'type' => 'expense', 'category' => 'food-beverages', 'note' => 'Refreshments (light snacks & hydration)', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'swag', 'note' => 'Stickers', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'signage-badges', 'note' => 'Flyers & Signs', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'other', 'note' => 'Certificates', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'office-supplies', 'note' => 'Markers, name tags', 'amount' => 0 ),

			// Typically covered by the university.
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Room/venue', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'audio-visual', 'note' => 'Projector & screen', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'audio-visual', 'note' => 'Microphone & speakers', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'WiFi/internet', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Tables & chairs', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Registration/check-in table', 'amount' => 0 ),
			array( 'type' => 'expense', 'category' => 'venue', 'note' => 'Power/electricity', 'amount' => 0 ),
		);
		// phpcs:enable

		return array_merge( array_values( $meta_rows ), $income, $expenses );
	}

	/**
	 * Render the budget UI.
	 */
	public static function render() {
		$budget = self::_get_budget();

		$view = ! empty( $_GET['wcb-view'] ) ? $_GET['wcb-view'] : 'prelim';
		if ( ! in_array( $view, array( 'prelim', 'working', 'approved' ) ) ) {
			$view = 'prelim';
		}

		// Don't allow accessing a budget that's not yet available.
		if ( ! isset( $budget[ $view ] ) ) {
			$view = 'prelim';
		}

		if ( 'prelim' === $view && 'approved' === $budget['status'] ) {
			$view = 'approved';
		}

		$editable = false;
		if ( 'prelim' === $view && 'draft' === $budget['status'] ) {
			$editable = true;
		} elseif ( 'working' === $view && 'approved' === $budget['status'] ) {
			$editable = true;
		}

		$inspire_urls = get_site_transient( 'wcb-inspire-urls' );
		if ( ! $inspire_urls ) {
			$urls = array( 'https://jawordpressorg.github.io/wapuu/wapuu-archive/original-wapuu.png' );
			$r    = wp_remote_get( 'https://jawordpressorg.github.io/wapuu-api/v1/wapuu.json' );
			if ( ! is_wp_error( $r ) && wp_remote_retrieve_response_code( $r ) == 200 ) {
				$body       = json_decode( wp_remote_retrieve_body( $r ), true );
				$maybe_urls = wp_list_pluck( wp_list_pluck( $body, 'wapuu' ), 'src' );
				if ( count( $maybe_urls ) > 0 ) {
					$inspire_urls = $maybe_urls;
				}
			}

			set_site_transient( 'wcb-inspire-urls', $inspire_urls, 30 * DAY_IN_SECONDS );
		}

		$currencies = WordCamp_Budgets::get_currencies();
		foreach ( $currencies as $key => $value ) {
			if ( substr( $key, 0, 4 ) == 'null' ) {
				unset( $currencies[ $key ] );
			}
		}

		$usd_rates = self::get_usd_rates();

		require dirname( __DIR__ ) . '/views/budget-tool/main.php';
	}

	/**
	 * Respond to heartbeat with a custom nonce.
	 */
	public static function heartbeat_received( $response, $data ) {
		if ( empty( $data['wcb_budgets_heartbeat'] ) ) {
			return $response;
		}

		$response['wcb_budgets'] = array(
			'nonce' => wp_create_nonce( 'wcb_budget_noop-options' ),
		);

		return $response;
	}

	/**
	 * Dynamically add the budget capability to site admins, superadmins, and trusted deputies.
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		global $trusted_deputies;

		if ( 'wcb_approve_budget' === $cap ) {
			if ( user_can( $user_id, is_multisite() ? 'manage_network' : 'manage_options' ) ) {
				$caps = array( 'exist' );
			} elseif ( in_array( $user_id, (array) $trusted_deputies ) ) {
				$caps = array( 'exist' );
			}
		}

		return $caps;
	}
}

WordCamp_Budget_Tool::load();
