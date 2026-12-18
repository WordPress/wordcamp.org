<?php
/*
 * The amounts entered on a Multi-Event Sponsor agreement, for the Sponsor ROI report.
 *
 * Global sponsorships aren't billed per camp, so camp invoices alone can't show what an agreement
 * costs. Network admins enter its payments here instead, one row each: an amount, its currency, the
 * dates it covers, and optionally the sponsor group it's for. See #1946.
 *
 * The rows are private. They're stored in `_`-prefixed meta that isn't registered, so they're not in
 * the REST API. Only network admins see the box. And `WordCamp_New_Site::get_stub_me_sponsors_meta()`
 * copies an allowlist of fields to camp sites, which doesn't include them.
 */

class MES_Agreement_Amounts {
	public const META_KEY     = '_mes_agreement_amounts';
	public const CAPABILITY   = 'manage_network';
	public const FIELD        = 'mes_agreement_amounts';
	public const NONCE_ACTION = 'mes_agreement_amounts_save';
	public const NONCE_FIELD  = 'mes_agreement_amounts_nonce';
	public const BLANK_ROWS   = 4;

	/**
	 * Notes longer than this are cut.
	 */
	protected const NOTE_LENGTH = 200;

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'add_meta_boxes_' . MES_Sponsor::POST_TYPE_SLUG, array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . MES_Sponsor::POST_TYPE_SLUG, array( $this, 'save' ), 10, 2 );
	}

	/**
	 * Add the Agreement Amounts box, for network admins only.
	 */
	public function add_meta_box(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		add_meta_box(
			'mes_agreement_amounts',
			__( 'Agreement Amounts', 'wordcamporg' ),
			array( $this, 'render_meta_box' ),
			MES_Sponsor::POST_TYPE_SLUG,
			'normal',
			'default'
		);
	}

	/**
	 * Render the Agreement Amounts box: the saved rows, then blank ones to add more.
	 *
	 * @param WP_Post $post
	 */
	public function render_meta_box( WP_Post $post ): void {
		$rows       = self::get_rows( $post->ID );
		$blank_rows = self::BLANK_ROWS;
		$currencies = class_exists( 'WordCamp_Budgets' ) ? WordCamp_Budgets::get_currencies() : array();
		$groups     = get_terms(
			array(
				'taxonomy'   => MES_Sponsor_Group::TAXONOMY_SLUG,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $groups ) ) {
			$groups = array();
		}

		require dirname( __DIR__ ) . '/views/metabox-agreement-amounts.php';
	}

	/**
	 * Save the rows submitted from the box.
	 *
	 * The block editor also saves the post over REST, without the meta box fields, so a save
	 * without them leaves the stored rows alone.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}

		if ( ! isset( $_POST[ self::FIELD ] ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ?? '' ) ), self::NONCE_ACTION ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_rows() sanitizes every field.
		$rows = self::sanitize_rows( wp_unslash( $_POST[ self::FIELD ] ) );

		if ( $rows ) {
			update_post_meta( $post_id, self::META_KEY, $rows );
		} else {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}

	/**
	 * Get the rows saved on an agreement.
	 *
	 * @param int $mes_id The `mes` post ID, on central.
	 *
	 * @return array See sanitize_rows().
	 */
	public static function get_rows( int $mes_id ): array {
		return self::sanitize_rows( get_post_meta( $mes_id, self::META_KEY, true ) );
	}

	/**
	 * Clean up rows as submitted (or as stored), in date order.
	 *
	 * A row whose amount is blank is dropped: that's how a row is removed. A row that fails any other
	 * check is kept, with the reason in `error`, so the box can show it and nothing typed is lost.
	 * The report skips rows with an error.
	 *
	 * @param mixed $raw A list of rows, each an array of field => value.
	 *
	 * @return array[] {
	 *     @type float|string $amount   Rounded to 2 decimals; the text as typed when `error` isn't empty.
	 *     @type string       $currency ISO 4217 code, uppercase.
	 *     @type string       $start    'Y-m-d', the first day the amount covers.
	 *     @type string       $end      'Y-m-d', the last day the amount covers.
	 *     @type int          $group_id A `mes_sponsor_group` term ID, or 0 for the whole agreement. It can
	 *                                   name a group that's since been deleted; that isn't an error.
	 *     @type string       $note
	 *     @type string       $error    Why the row doesn't count, or ''.
	 * }
	 */
	public static function sanitize_rows( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$rows = array();

		foreach ( $raw as $input ) {
			if ( ! is_array( $input ) ) {
				continue;
			}

			$amount = self::get_text( $input, 'amount' );

			if ( '' === $amount ) {
				continue;
			}

			$row = array(
				'amount'   => $amount,
				'currency' => strtoupper( self::get_text( $input, 'currency' ) ),
				'start'    => self::get_text( $input, 'start' ),
				'end'      => self::get_text( $input, 'end' ),
				'group_id' => absint( self::get_text( $input, 'group_id' ) ),
				'note'     => mb_substr( self::get_text( $input, 'note' ), 0, self::NOTE_LENGTH ),
				'error'    => '',
			);

			$row['error'] = self::get_row_error( $row );

			if ( '' === $row['error'] ) {
				$row['amount'] = round( (float) self::normalize_amount( $amount ), 2 );
			}

			$rows[] = $row;
		}

		usort(
			$rows,
			function ( $a, $b ) {
				return array( $a['start'], $a['end'] ) <=> array( $b['start'], $b['end'] );
			}
		);

		return $rows;
	}

	/**
	 * Say why a row can't count, or return '' when it can.
	 *
	 * @param array $row A row from sanitize_rows(), before its amount is converted.
	 *
	 * @return string
	 */
	protected static function get_row_error( array $row ): string {
		if ( ! self::is_amount( $row['amount'] ) ) {
			return __( 'Enter the amount in digits, with a dot before any cents, like 12000.50.', 'wordcamporg' );
		}

		if ( (float) self::normalize_amount( $row['amount'] ) <= 0 ) {
			return __( 'Enter an amount above 0.', 'wordcamporg' );
		}

		if ( ! self::is_currency( $row['currency'] ) ) {
			return __( 'Pick a currency.', 'wordcamporg' );
		}

		if ( ! self::is_date( $row['start'] ) || ! self::is_date( $row['end'] ) ) {
			return __( 'Enter a start and an end date.', 'wordcamporg' );
		}

		if ( $row['end'] < $row['start'] ) {
			return __( 'The end date is before the start date.', 'wordcamporg' );
		}

		/*
		 * A group that's since been deleted isn't an error: a group only labels an amount, which
		 * counts toward the whole agreement either way. The box keeps it selected and flags it.
		 */

		return '';
	}

	/**
	 * Read one field of a submitted row as plain text.
	 *
	 * @param array  $input
	 * @param string $key
	 *
	 * @return string
	 */
	protected static function get_text( array $input, string $key ): string {
		$value = $input[ $key ] ?? '';

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Check an amount's format: digits, optionally in groups of three split by commas or spaces,
	 * and a dot before up to two decimals.
	 *
	 * Anything else is refused rather than guessed at: "40.000" or "1.234,56" are thousands and
	 * cents in many countries, and stripping separators would silently save a different number.
	 *
	 * @param string $amount
	 *
	 * @return bool
	 */
	protected static function is_amount( string $amount ): bool {
		return 1 === preg_match( '/^(\d+|\d{1,3}([, ]\d{3})+)(\.\d{1,2})?$/', $amount );
	}

	/**
	 * Drop the thousands separators people type in amounts.
	 *
	 * @param string $amount
	 *
	 * @return string
	 */
	protected static function normalize_amount( string $amount ): string {
		return str_replace( array( ',', ' ' ), '', $amount );
	}

	/**
	 * Check a currency code against the ones invoices use.
	 *
	 * @param string $currency Uppercase.
	 *
	 * @return bool
	 */
	protected static function is_currency( string $currency ): bool {
		if ( '' === $currency ) {
			return false;
		}

		if ( class_exists( 'WordCamp_Budgets' ) ) {
			return array_key_exists( $currency, WordCamp_Budgets::get_currencies() );
		}

		return 1 === preg_match( '/^[A-Z]{3}$/', $currency );
	}

	/**
	 * Check that a string is a real 'Y-m-d' date.
	 *
	 * @param string $date
	 *
	 * @return bool
	 */
	protected static function is_date( string $date ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );

		return $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}
}
