<?php

/*
 * Main class to provide functionality common to all other classes
 */
class WordCamp_Budgets {
	public const VERSION                       = '0.1.4';
	public const PAYMENT_INFO_RETENTION_PERIOD = 7; // Days.

	public const VIEWER_CAP = 'publish_posts';
	public const ADMIN_CAP  = 'manage_options';

	/**
	 * The post types that make up the budget workflow and live under the Budget menu.
	 *
	 * Literal slugs, not each type's `POST_TYPE` constant: this class loads on requests where those files don't.
	 */
	public const PAYMENT_POST_TYPES = array(
		'wcb_reimbursement',
		'wcp_payment_request',
		'wcb_sponsor_invoice',
	);

	/**
	 * Capability map shared by the payment post types.
	 *
	 * Routes the list, creation and delete capabilities through VIEWER_CAP so they match the Budget menu the
	 * screens live under, instead of the generic post capabilities they would otherwise inherit.
	 */
	public const POST_TYPE_CAPABILITIES = array(
		'edit_posts'   => self::VIEWER_CAP,
		'create_posts' => self::VIEWER_CAP,
		'delete_posts' => self::VIEWER_CAP,
	);

	/**
	 * The status each budget request held before the save that is currently running, keyed by post ID.
	 *
	 * `save_post` runs after the new status is stored, so a requester submitting a draft would otherwise be
	 * judged on the status the submission moved it to, and refused the save that writes the fields entered
	 * alongside it. Written as each save begins and dropped as it ends, so it only ever describes a save that
	 * is still in flight.
	 *
	 * @var array<int, string>
	 */
	protected static $status_before_save = array();

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'init',                   array( __CLASS__, 'register_post_statuses' )               );
		add_action( 'admin_menu',             array( $this, 'register_budgets_menu' )                    );
		add_action( 'admin_enqueue_scripts',  array( $this, 'enqueue_common_assets' ),             11    );
		add_filter( 'user_has_cap',           array( __CLASS__, 'user_can_view_payment_details' ), 10, 4 );
		add_filter( 'default_title',          array( $this, 'set_default_payments_title' ),        10, 2 );
		add_action( 'pre_get_posts',          array( __CLASS__, 'restrict_payment_queries' )             );
		add_filter( 'post_row_actions',       array( __CLASS__, 'remove_quick_edit' ),             10, 2 );

		foreach ( self::PAYMENT_POST_TYPES as $post_type ) {
			add_filter( "bulk_actions-edit-$post_type", array( __CLASS__, 'remove_bulk_edit' ) );
		}
	}

	/**
	 * Don't offer Quick Edit on the budget post types.
	 *
	 * Quick Edit's status dropdown only has the core statuses. When a post is in one of the budget statuses
	 * ("Invoice sent to sponsor", "Paid", ...), no option matches, so the dropdown shows "Published" and the
	 * save moves the post out of its budget status. A sent sponsor invoice then never shows as paid.
	 *
	 * @param array   $actions The row actions.
	 * @param WP_Post $post    The post in the row.
	 *
	 * @return array
	 */
	public static function remove_quick_edit( $actions, $post ) {
		if ( in_array( $post->post_type, self::PAYMENT_POST_TYPES, true ) ) {
			unset( $actions['inline hide-if-no-js'] );
		}

		return $actions;
	}

	/**
	 * Don't offer Bulk Edit on the budget post types.
	 *
	 * It has the same status dropdown as Quick Edit. Left at "No change" it doesn't help either: a bulk save of
	 * sponsor invoices still runs `set_invoice_status()`, which checks a sponsor the request doesn't name, and can
	 * turn each invoice into a draft.
	 *
	 * Hooked to `bulk_actions-edit-{$post_type}` for each of `PAYMENT_POST_TYPES` only.
	 *
	 * @param array $actions The bulk actions.
	 *
	 * @return array
	 */
	public static function remove_bulk_edit( $actions ) {
		unset( $actions['edit'] );

		return $actions;
	}

	/**
	 * Confine budget list queries to users who can access the Budget screens.
	 *
	 * A second line of defence behind the post types' `edit_posts` capability: it enforces VIEWER_CAP on the
	 * query itself, so the rows returned match the access the Budget screens grant even if the screen and the
	 * query were to resolve their post type differently. Scoped to the admin main query, which is the list
	 * table's query.
	 *
	 * @param WP_Query $query
	 */
	public static function restrict_payment_queries( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$queried_types = (array) $query->get( 'post_type' );

		if ( ! array_intersect( $queried_types, self::PAYMENT_POST_TYPES ) ) {
			return;
		}

		if ( current_user_can( self::VIEWER_CAP ) ) {
			return;
		}

		// The caller cannot access the Budget screens, so this query must not return any budget records.
		$query->set( 'post__in', array( 0 ) );
		$query->set( 'p', 0 );
		$query->set( 'page_id', 0 );
		$query->set( 'attachment_id', 0 );
	}

	/**
	 * Register all post statuses used by any CPTs.
	 */
	public static function register_post_statuses() {
		// Uses core's draft status too.

		register_post_status(
			'wcb-incomplete',
			array(
				'label'       => esc_html_x( 'Incomplete', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Incomplete <span class="count">(%s)</span>',
					'Incomplete <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-pending-approval',
			array(
				'label'       => esc_html_x( 'Pending Approval', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Pending Approval <span class="count">(%s)</span>',
					'Pending Approval <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-needs-followup',
			array(
				'label'       => esc_html_x( 'Needs Follow-up', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Needs Follow-up <span class="count">(%s)</span>',
					'Needs Follow-up <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-approved',
			array(
				'label'       => esc_html_x( 'Approved', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Approved <span class="count">(%s)</span>',
					'Approved <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-pending-payment',
			array(
				'label'       => esc_html_x( 'Payment Sent', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Payment Sent <span class="count">(%s)</span>',
					'Payment Sent <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-paid',
			array(
				'label'       => esc_html_x( 'Paid', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Paid <span class="count">(%s)</span>',
					'Paid <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-failed',
			array(
				'label'       => esc_html_x( 'Failed', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Failed <span class="count">(%s)</span>',
					'Failed <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);

		register_post_status(
			'wcb-cancelled',
			array(
				'label'       => esc_html_x( 'Canceled', 'payment request', 'wordcamporg' ),
				'public'      => false,
				'protected'   => true,
				'label_count' => _nx_noop(
					'Canceled <span class="count">(%s)</span>',
					'Canceled <span class="count">(%s)</span>',
					'payment request',
					'wordcamporg'
				),
			)
		);
	}

	/**
	 * Register the Budgets menu
	 *
	 * This is just an empty page so that a top-level menu can be created to hold the various post types and pages.
	 *
	 * @todo This may no longer be needed once the Budgets post type and Overview pages are added
	 */
	public function register_budgets_menu() {
		add_menu_page(
			esc_html__( 'WordCamp Budget', 'wordcamporg' ),
			esc_html__( 'Budget',          'wordcamporg' ),
			self::VIEWER_CAP,
			'wordcamp-budget',
			function() {
				do_action( 'wcb_render_budget_page' );
			},
			plugins_url( 'images/dollar-sign-icon.svg', dirname( __FILE__ ) ),
			30
		);
	}

	/**
	 * Set default post title for reimbursements, vendor payments and sponsor invoices.
	 *
	 * @param  string  $post_title Default post title.
	 * @param  WP_Post $post       Current post object.
	 *
	 * @return string $post_title Post title.
	 */
	public function set_default_payments_title( $post_title, $post ) {
		if ( $post instanceof WP_Post && ! empty( $post->post_type ) ) {
			$new_title = '';

			// Generate default title for payment CPTs.
			switch ( $post->post_type ) {
				case 'wcb_reimbursement':
					$new_title = __( 'Reimbursement Request', 'wordcamporg' );
					break;
				case 'wcp_payment_request':
					$new_title = __( 'Vendor Payment', 'wordcamporg' );
					break;
				case 'wcb_sponsor_invoice':
					$new_title = __( 'Sponsor Invoice', 'wordcamporg' );
					break;
			}

			// Prepend title with post ID to make it unique.
			if ( $new_title ) {
				$post_title = sprintf( __( '[%1$s] Untitled %2$s', 'wordcamporg' ), $post->ID, $new_title );
			}
		}

		return $post_title;
	}

	/**
	 * Enqueue scripts and stylesheets common to all modules
	 *
	 * @todo setup grunt to concat/minify js
	 */
	public function enqueue_common_assets() {
		wp_enqueue_script(
			'wordcamp-budgets',
			plugins_url( 'javascript/wordcamp-budgets.js', __DIR__ ),
			array( 'jquery', 'jquery-ui-datepicker', 'media-upload', 'media-views' ),
			filemtime( WORDCAMP_PAYMENTS_PATH . '/javascript/wordcamp-budgets.js' ),
			true
		);

		wp_register_script(
			'wcb-attached-files',
			plugins_url( 'javascript/attached-files.js', __DIR__ ),
			array( 'wordcamp-budgets', 'backbone', 'wp-util' ),
			filemtime( WORDCAMP_PAYMENTS_PATH . '/javascript/attached-files.js' ),
			true
		);

		wp_localize_script(
			'wordcamp-budgets',
			'wcbLocalizedStrings',      // todo merge into WordCampBudgets var
			array(
				'uploadModalTitle'  => esc_html__( 'Attach Supporting Documentation', 'wordcamporg' ),
				'uploadModalButton' => esc_html__( 'Attach Files', 'wordcamporg' ),
				'fileAlreadyAttached' => esc_html__( 'That file is already attached to another request. Please upload a fresh copy of the file to this request instead.', 'wordcamporg' ),
			)
		);

		// Let's still include our .css file even if these are unavailable.
		$soft_deps = array( 'jquery-ui', 'wp-datepicker-skins' );
		foreach ( $soft_deps as $key => $handle ) {
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				unset( $soft_deps[ $key ] );
			}
		}

		// Enqueue it on every screen, because it styles the menu icon
		wp_enqueue_style(
			'wordcamp-budgets',
			plugins_url( 'css/wordcamp-budgets.css', __DIR__ ),
			$soft_deps,
			filemtime( WORDCAMP_PAYMENTS_PATH . '/css/wordcamp-budgets.css' ),
		);
	}

	/**
	 * Validate an amount value
	 *
	 * @param string $amount
	 *
	 * @return float
	 */
	public static function validate_amount( $amount ) {
		$amount = sanitize_text_field( $amount );
		$amount = preg_replace( '#[^\d.-]+#', '', $amount );
		$amount = round( floatval( $amount ), 2 );

		return $amount;
	}

	/**
	 * Get payment methods as slug => label pairs.
	 *
	 * Existing payment method slugs retain their original string values
	 * for backward compatibility with stored post meta.
	 *
	 * @param string $post_type
	 *
	 * @return array Associative array of slug => translated label.
	 */
	public static function get_payment_methods( $post_type ) {
		$methods = array(
			'Direct Deposit' => __( 'Direct Deposit', 'wordcamporg' ),
			'Check'          => __( 'Check', 'wordcamporg' ),
			'sepa_transfer'  => __( 'Euro SEPA Transfer', 'wordcamporg' ),
			'Wire'           => __( 'Wire', 'wordcamporg' ),
		);

		if ( WCP_Payment_Request::POST_TYPE === $post_type ) {
			$methods['Credit Card'] = __( 'Credit Card', 'wordcamporg' );
		}

		$methods['Other'] = __( 'Other', 'wordcamporg' );

		return $methods;
	}

	/**
	 * Get the translated label for a payment method slug.
	 *
	 * @param string $slug Payment method slug.
	 *
	 * @return string Translated label, or the slug itself if not found.
	 */
	public static function get_payment_method_label( $slug ) {
		$methods = self::get_payment_methods( WCP_Payment_Request::POST_TYPE );

		return isset( $methods[ $slug ] ) ? $methods[ $slug ] : $slug;
	}

	/**
	 * Get a list of valid payment method slugs.
	 *
	 * @param string $post_type
	 *
	 * @return array List of payment method slugs.
	 */
	public static function get_valid_payment_methods( $post_type ) {
		return array_keys( self::get_payment_methods( $post_type ) );
	}

	/**
	 * Validate and save payment method fields
	 *
	 * @param int $post_id
	 */
	public static function validate_save_payment_method_fields( $post_id, $meta_key_prefix ) {
		if ( ! current_user_can( 'view_wordcamp_payment_details' ) ) {
			return;
		}

		foreach ( $_POST as $key => $unsafe_value ) {
			$unsafe_value = wp_unslash( $unsafe_value );

			switch ( $key ) {
				case 'invoice_number':
				case 'bank_name':
				case 'bank_street_address':
				case 'bank_city':
				case 'bank_state':
				case 'bank_zip_code':
				case 'bank_bic':

				case 'interm_bank_name':
				case 'interm_bank_street_address':
				case 'interm_bank_city':
				case 'interm_bank_state':
				case 'interm_bank_zip_code':
				case 'interm_bank_swift':
				case 'interm_bank_account':

				case 'beneficiary_account_number':
				case 'beneficiary_name':
				case 'beneficiary_street_address':
				case 'beneficiary_city':
				case 'beneficiary_state':
				case 'beneficiary_zip_code':

				case 'payable_to':
				case 'check_street_address':
				case 'check_city':
				case 'check_state':
				case 'check_zip_code':

				case 'ach_bank_name':
				case 'ach_routing_number':
				case 'ach_account_number':
				case 'ach_account_holder_name':
				case 'sepa_account_name':
				case 'sepa_bic':
				case 'sepa_iban':
					$safe_value = sanitize_text_field( $unsafe_value );
					break;

				case 'other_payment_method_note':
					$safe_value = sanitize_textarea_field( $unsafe_value );
					break;

				case 'ach_account_type':
					if ( in_array( $unsafe_value, array( 'Personal', 'Company' ) ) ) {
						$safe_value = $unsafe_value;
					} else {
						$safe_value = false;
					}
					break;

				case 'payment_method':
					if ( in_array( $unsafe_value, self::get_valid_payment_methods( $_POST['post_type'] ), true ) ) {
						$safe_value = $unsafe_value;
					} else {
						$safe_value = false;
					}
					break;

				/**
				 * Country names now come from CLDR instead of directly from ISO-3166. These meta key
				 * names are therefore legacy, but still technically accurate, and not worth changing.
				 */
				case 'vendor_country_iso3166':
				case 'bank_country_iso3166':
				case 'payment_receipt_country_iso3166':
				case 'interm_bank_country_iso3166':
				case 'beneficiary_country_iso3166':
				case 'check_country':
					if ( array_key_exists( $unsafe_value, wcorg_get_countries() ) ) {
						$safe_value = $unsafe_value;
					}
					break;

				default:
					$safe_value = null;
					break;
			}

			if ( is_null( $safe_value ) ) {
				continue;
			}

			if ( in_array( $key, self::get_encrypted_fields() ) ) {
				$encrypted_value = WCP_Encryption::encrypt( $safe_value );

				if ( ! is_wp_error( $encrypted_value ) ) {
					$safe_value = $encrypted_value;
				}
			}

			update_post_meta( $post_id, "_{$meta_key_prefix}_" . $key, $safe_value );
		}

		// Checkboxes
		foreach ( array( 'needs_intermediary_bank' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				update_post_meta( $post_id, "_{$meta_key_prefix}_" . $key, sanitize_text_field( $_POST[ $key ] ) );
			} else {
				delete_post_meta( $post_id, "_{$meta_key_prefix}_" . $key );
			}
		}
	}

	/**
	 * Get the names of all the fields that should be encrypted
	 *
	 * @return array
	 */
	public static function get_encrypted_fields() {
		return array(
			'payable_to',
			'check_street_address',
			'check_city',
			'check_state',
			'check_zip_code',
			'check_country',
			'beneficiary_name',
			'beneficiary_account_number',
			'beneficiary_street_address',
			'beneficiary_city',
			'beneficiary_state',
			'beneficiary_zip_code',
			'beneficiary_country_iso3166',
			'bank_name',
			'bank_street_address',
			'bank_city',
			'bank_state',
			'bank_zip_code',
			'bank_country_iso3166',
			'payment_receipt_country_iso3166',
			'bank_bic',
			'interm_bank_name',
			'interm_bank_street_address',
			'interm_bank_city',
			'interm_bank_state',
			'interm_bank_zip_code',
			'interm_bank_country_iso3166',
			'interm_bank_swift',
			'interm_bank_account',
			'ach_bank_name',
			'ach_routing_number',
			'ach_account_number',
			'ach_account_holder_name',
			'sepa_account_name',
			'sepa_bic',
			'sepa_iban',
		);
	}

	/**
	 * Get a list of ISO 4217 currencies, sorted by name.
	 *
	 * @todo Move this to helper-functions.php so it can be more cleanly reused, and update calls to it.
	 *
	 * @return array
	 */
	public static function get_currencies() {
		$currencies = array(
			'AFN' => 'Afghan Afghani',
			'ALL' => 'Albanian Lek',
			'DZD' => 'Algerian Dinar',
			'AOA' => 'Angolan Kwanza',
			'ARS' => 'Argentine Peso',
			'AMD' => 'Armenian Dram',
			'AWG' => 'Aruban Florin',
			'AUD' => 'Australian Dollar',
			'AZN' => 'Azerbaijan Manat',
			'BSD' => 'Bahamian Dollar',
			'BHD' => 'Bahraini Dinar',
			'BDT' => 'Bangladeshi Taka',
			'BBD' => 'Barbados Dollar',
			'BYN' => 'Belarusian Ruble',
			'BZD' => 'Belize Dollar',
			'BMD' => 'Bermudian Dollar',
			'BTN' => 'Bhutanese Ngultrum',
			'BOB' => 'Bolivian Boliviano',
			'BOV' => 'Bolivian Mvdol',
			'BAM' => 'Bosnia and Herzegovina Convertible Mark',
			'BWP' => 'Botswana Pula',
			'BRL' => 'Brazilian Real',
			'BND' => 'Bruneian Dollar',
			'BGN' => 'Bulgarian Lev',
			'MMK' => 'Burmese (Myanmar) Kyat',
			'BIF' => 'Burundian Franc',
			'CVE' => 'Cabo Verde Escudo',
			'KHR' => 'Cambodian Riel',
			'CAD' => 'Canadian Dollar',
			'KYD' => 'Cayman Islands Dollar',
			'XAF' => 'Central African CFA Franc BEAC',
			'XPF' => 'Change Franc Pacifique (CFP) Franc',
			'CLP' => 'Chilean Peso',
			'CNY' => 'Chinese Yuan Renminbi',
			'COP' => 'Colombian Peso',
			'KMF' => 'Comorian Franc ',
			'CDF' => 'Congolese Franc',
			'NIO' => 'Cordoba Oro',
			'CRC' => 'Costa Rican Colon',
			'HRK' => 'Croatian Kuna',
			'CUC' => 'Cuban Convertible Peso',
			'CUP' => 'Cuban Peso',
			'CZK' => 'Czech Koruna',
			'DKK' => 'Danish Krone',
			'DJF' => 'Djibouti Franc',
			'DOP' => 'Dominican Peso',
			'XCD' => 'East Caribbean Dollar',
			'XSU' => 'Ecuadorian Sucre',
			'EGP' => 'Egyptian Pound',
			'SVC' => 'El Salvador Colon',
			'ERN' => 'Eritrean Nakfa',
			'ETB' => 'Ethiopian Birr',
			'EUR' => 'European Zone Euro',
			'FKP' => 'Falkland Islands Pound',
			'FJD' => 'Fiji Dollar',
			'GMD' => 'Gambian Dalasi',
			'GEL' => 'Georgian Lari',
			'GHS' => 'Ghana Cedi',
			'GIP' => 'Gibraltar Pound',
			'GTQ' => 'Guatemalan Quetzal',
			'GNF' => 'Guinean Franc',
			'GYD' => 'Guyana Dollar',
			'HTG' => 'Haitian Gourde',
			'HNL' => 'Honduran Lempira',
			'HKD' => 'Hong Kong Dollar',
			'HUF' => 'Hungarian Forint',
			'ISK' => 'Iceland Krona',
			'INR' => 'Indian Rupee',
			'IDR' => 'Indonesian Rupiah',
			'IRR' => 'Iranian Rial',
			'IQD' => 'Iraqi Dinar',
			'JMD' => 'Jamaican Dollar',
			'JPY' => 'Japanese Yen',
			'JOD' => 'Jordanian Dinar',
			'KZT' => 'Kazakhstani Tenge',
			'KES' => 'Kenyan Shilling',
			'KWD' => 'Kuwaiti Dinar',
			'KGS' => 'Kyrgystani Som',
			'LAK' => 'Lao Kip',
			'LBP' => 'Lebanese Pound',
			'LSL' => 'Lesotho Loti',
			'LRD' => 'Liberian Dollar',
			'LYD' => 'Libyan Dinar',
			'MOP' => 'Macanese Pataca',
			'MKD' => 'Macedonian Denar',
			'MGA' => 'Malagasy Ariary',
			'MWK' => 'Malawi Kwacha',
			'MYR' => 'Malaysian Ringgit',
			'MVR' => 'Maldivian Rufiyaa',
			'MRO' => 'Mauritanian Ouguiya',
			'MUR' => 'Mauritius Rupee',
			'MXN' => 'Mexican Peso',
			'MXV' => 'Mexican Unidad de Inversion (UDI)',
			'MDL' => 'Moldovan Leu',
			'MNT' => 'Mongolian Tugrik',
			'MAD' => 'Moroccan Dirham',
			'MZN' => 'Mozambique Metical',
			'NAD' => 'Namibia Dollar',
			'NPR' => 'Nepalese Rupee',
			'ANG' => 'Netherlands Antillean Guilder',
			'ILS' => 'New Israeli Sheqel',
			'TWD' => 'New Taiwan Dollar',
			'NZD' => 'New Zealand Dollar',
			'NGN' => 'Nigerian Naira',
			'KPW' => 'North Korean Won',
			'NOK' => 'Norwegian Krone',
			'PKR' => 'Pakistan Rupee',
			'PAB' => 'Panamanian Balboa',
			'PGK' => 'Papua New Guinean Kina',
			'PYG' => 'Paraguayan Guarani',
			'PEN' => 'Peruvian Sol',
			'UYU' => 'Peso Uruguayo',
			'PHP' => 'Philippine Piso',
			'PLN' => 'Polish Zloty',
			'QAR' => 'Qatari Rial',
			'OMR' => 'Rial Omani',
			'RON' => 'Romanian Leu',
			'RUB' => 'Russian Ruble',
			'RWF' => 'Rwanda Franc',
			'SHP' => 'Saint Helena Pound',
			'WST' => 'Samoan Tala',
			'SAR' => 'Saudi Riyal',
			'RSD' => 'Serbian Dinar',
			'SCR' => 'Seychelles Rupee',
			'SLL' => 'Sierra Leonean Leone',
			'SGD' => 'Singapore Dollar',
			'SBD' => 'Solomon Islands Dollar',
			'SOS' => 'Somali Shilling',
			'ZAR' => 'South African Rand',
			'KRW' => 'South Korean Won',
			'SSP' => 'South Sudanese Pound',
			'LKR' => 'Sri Lanka Rupee',
			'SDG' => 'Sudanese Pound',
			'SRD' => 'Surinam Dollar',
			'SZL' => 'Swazi Lilangeni',
			'SEK' => 'Swedish Krona',
			'CHF' => 'Swiss Franc',
			'SYP' => 'Syrian Pound',
			'STD' => 'São Tomé & Príncipe Dobra',
			'TJS' => 'Tajikistani Somoni',
			'TZS' => 'Tanzanian Shilling',
			'THB' => 'Thai Baht',
			'TOP' => 'Tongan Paʻanga',
			'TTD' => 'Trinidad and Tobago Dollar',
			'TND' => 'Tunisian Dinar',
			'TRY' => 'Turkish Lira',
			'TMT' => 'Turkmenistan New Manat',
			'UGX' => 'Uganda Shilling',
			'UAH' => 'Ukrainian Hryvnia',
			'CLF' => 'Unidad de Fomento',
			'COU' => 'Unidad de Valor Real',
			'AED' => 'United Arab Emirates Dirham',
			'GBP' => 'United Kingdom Pound Sterling',
			'USD' => 'United States Dollar',
			'UZS' => 'Uzbekistan Sum',
			'VUV' => 'Vanuatu Vatu',
			'VEF' => 'Venezuelan Bolívar',
			'VND' => 'Vietnamese Dong',
			'CHE' => 'WIR Euro',
			'CHW' => 'WIR Franc',
			'XOF' => 'West African CFA Franc',
			'YER' => 'Yemeni Rial',
			'ZMW' => 'Zambian Kwacha',
			'ZWL' => 'Zimbabwe Dollar',
		);

		return $currencies;
	}

	/**
	 * Define the payment categories
	 *
	 * The slugs are explicitly registered in English so they will match across sites that use different locales,
	 * which facilitates aggregating the data into reports.
	 *
	 * @return array
	 */
	public static function get_payment_categories() {
		$categories = array(
			// Changes here may need to be synchronized with `_get_default_budget()`.
			'after-party'     => esc_html__( 'After Party',                    'wordcamporg' ),
			'audio-visual'    => esc_html__( 'Audio Visual',                   'wordcamporg' ),
			'camera-shipping' => esc_html__( 'Camera Shipping',                'wordcamporg' ),
			'comped-tickets'  => esc_html__( 'Complimentary Tickets',          'wordcamporg' ),
			'food-beverages'  => esc_html__( 'Food & Beverage',                'wordcamporg' ),
			'office-supplies' => esc_html__( 'Office Supplies',                'wordcamporg' ),
			'signage-badges'  => esc_html__( 'Signage & Badges',               'wordcamporg' ),
			'speaker-event'   => esc_html__( 'Speaker Event',                  'wordcamporg' ),
			'swag'            => esc_html__( 'Swag (t-shirts, stickers, etc)', 'wordcamporg' ),
			'venue'           => esc_html__( 'Venue',                          'wordcamporg' ),
			'other'           => esc_html__( 'Other',                          'wordcamporg' ), // This one is intentionally last, regardless of alphabetical order
		);

		if ( is_wordcamp_type('next-gen') ) {
			unset($categories['speaker-event'], $categories['after-party'], $categories['camera-shipping']);
		}

		return $categories;
	}

	/**
	 * Record the status a budget request holds, before the save that is currently running overwrites it.
	 *
	 * Called from each budget CPT's own `wp_insert_post_data` callback, past the post-type guard those already
	 * carry. That hook runs before the row is written, so the stored status is still the one the request had
	 * when the save began -- and it means this needs no hook of its own. `post_updated` would hand over the old
	 * post directly, but it, like `wp_after_insert_post`, fires for every post on every site in the network,
	 * and none of them but these three has any use for it.
	 *
	 * The cleanup is attached here rather than at file scope for the same reason: until a budget request is
	 * actually saved there is nothing to clean up, so on the requests that save anything else the hook is
	 * simply not there.
	 *
	 * @param int|string $post_id The request being saved. Absent for a request being created.
	 */
	public static function remember_status_before_save( $post_id ) {
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		$post_id = (int) $post_id;
		$status  = get_post_status( $post_id );

		if ( ! $status ) {
			return;
		}

		if ( ! self::$status_before_save ) {
			add_action( 'wp_after_insert_post', array( __CLASS__, 'forget_status_before_save' ), PHP_INT_MAX );
		}

		self::$status_before_save[ $post_id ] = $status;
	}

	/**
	 * Forget the status recorded above, once the save it describes has finished.
	 *
	 * Runs on `wp_after_insert_post`, at the lowest priority, so every `save_post` handler has already had its
	 * answer, and detaches itself once there is nothing left to forget.
	 *
	 * @param int $post_id
	 */
	public static function forget_status_before_save( $post_id ) {
		unset( self::$status_before_save[ (int) $post_id ] );

		if ( ! self::$status_before_save ) {
			remove_action( 'wp_after_insert_post', array( __CLASS__, 'forget_status_before_save' ), PHP_INT_MAX );
		}
	}

	/**
	 * The status to judge a budget request's editability on.
	 *
	 * During a save that's the status the request held before it, so a draft being submitted is judged as the
	 * draft it was rather than as the status the submission moved it to. Everywhere else it's simply the
	 * stored status.
	 *
	 * The recorded status is only honoured while a save of this post is running, which is where every caller
	 * that needs it sits. That bounds the answer to the handlers this exists for, rather than to whether the
	 * cleanup below got a chance to run -- `wp_insert_post()` skips `wp_after_insert_post` when a caller
	 * passes `$fire_after_hooks = false`, and an entry left behind must not widen anything.
	 *
	 * What it reports is read off the row itself, so it is always a status the request genuinely held moments
	 * earlier -- there is no value a caller can put here that the request did not already have. It can widen
	 * the answer only across the transition the request just made, and only for the request that made it.
	 *
	 * @param \WP_Post|object $post
	 *
	 * @return string
	 */
	public static function get_status_for_edit_check( $post ) {
		$recorded = isset( $post->ID ) ? self::$status_before_save[ (int) $post->ID ] ?? null : null;

		if ( ! is_null( $recorded ) && self::is_inside_a_save( $post ) ) {
			return $recorded;
		}

		return $post->post_status ?? '';
	}

	/**
	 * Whether a `save_post` for the given post is running right now.
	 *
	 * Both forms count. `save_post_{$post_type}` fires before the untyped hook, so reading only the latter
	 * would leave a handler on the typed one judging the request by the status the save had just written --
	 * the same fields dropped, one hook earlier. Nothing here uses the typed hook today; this keeps it from
	 * behaving differently if something does.
	 *
	 * @param \WP_Post|object $post
	 *
	 * @return bool
	 */
	protected static function is_inside_a_save( $post ) {
		if ( doing_action( 'save_post' ) ) {
			return true;
		}

		$post_type = $post->post_type ?? '';

		return $post_type && doing_action( "save_post_{$post_type}" );
	}

	/**
	 * Determines whether we want to perform actions on the given post based on the current context.
	 *
	 * Examples of actions we might perform are saving the meta fields during the `save_post` hook, or send out an
	 * e-mail notification during the `transition_post_status` hook.
	 *
	 * This function is called by several other functions, each of which may require additional checks that are
	 * specific to their circumstances. This function only covers checks that are common to all of its callers.
	 *
	 * @param WP_Post|array $post
	 * @param string        $valid_post_type
	 *
	 * @return bool
	 */
	public static function post_edit_is_actionable( $post, $valid_post_type ) {
		if ( is_array( $post ) ) {
			$post = (object) $post;
		}

		$is_actionable   = true;
		$ignored_actions = array( 'trash', 'untrash', 'restore', 'bulk_edit' ); // todo ignore bulk deletion too

		// Don't take action on other post types
		if ( ! $post || $post->post_type != $valid_post_type ) {
			$is_actionable = false;
		}

		// Don't take action if the user isn't allowed. The ID will be missing from new posts during `wp_insert_post_data`, though, so skip it then.
		if ( $is_actionable && isset( $post->ID ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			$is_actionable = false;
		}

		// Don't take action while trashing the post, etc
		if ( $is_actionable && isset( $_GET['action'] ) && in_array( $_GET['action'], $ignored_actions ) ) {
			$is_actionable = false;
		}

		// Don't take action during autosaves
		if ( $is_actionable && ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || $post->post_status == 'auto-draft' ) ) {
			$is_actionable = false;
		}

		return $is_actionable;
	}

	/**
	 * Get the name of the requester
	 *
	 * @param int $post_author_id
	 *
	 * @return string
	 */
	public static function get_requester_name( $post_author_id ) {
		$requester_name = '';

		$author = get_user_by( 'id', $post_author_id );

		if ( is_a( $author, 'WP_User' ) ) {
			$requester_name = $author->get( 'display_name' );
		}

		return $requester_name;
	}

	/**
	 * Get the e-mail address of the requester in `Name <address>` format
	 *
	 * @param int $post_author_id
	 *
	 * @return false|string
	 */
	public static function get_requester_formatted_email( $post_author_id ) {
		$address   = false;
		$requester = get_user_by( 'id', $post_author_id );

		if ( is_a( $requester, 'WP_User' ) ) {
			$address = sprintf( '%s <%s>', $requester->get( 'display_name' ), $requester->get( 'user_email' ) );
		}

		return $address;
	}

	/**
	 * Check if a request post meets the requirements to be submitted for review.
	 *
	 * @param WP_Post $post
	 */
	public static function can_submit_request( $post ) {
		if ( ! current_user_can( 'manage_network' ) ) {
			// A request must have documentation attached before it can be submitted.
			$files = self::get_attached_files( $post );
			if ( empty( $files ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get the files attached to a post
	 *
	 * The statuses are named so that `WP_Query` doesn't gate `private` on `read_private_posts`, which a requester
	 * who is only an Author lacks. Who may see each file is decided by `privacy.php`, through the filters below.
	 *
	 * @param WP_Post $post
	 *
	 * @return array
	 */
	public static function get_attached_files( $post ) {
		$files = get_posts( array(
			'post_parent'    => $post->ID,
			'post_type'      => 'attachment',
			'post_status'    => array( 'inherit', 'private' ),
			'posts_per_page' => 100,
			'orderby'        => 'title',
			'order'          => 'ASC',

			// Make sure that `WordCamp\Budgets\Privacy\hide_others_payment_files()` runs.
			'suppress_filters' => false,
		) );

		foreach ( $files as &$file ) {
			$file->filename = wp_basename( $file->guid );
			$file->url      = wp_get_attachment_url( $file->ID );
		}

		return $files;
	}

	/**
	 * Attach unattached files to the Vendor Payment post
	 *
	 * Sometimes users will upload the files manually to the Media Library, instead of using the Add Files button,
	 * and we need to attach them to the request so that they show up in the metabox.
	 *
	 * NOTE: The calling function must remove any of its save_post callbacks before calling this, in order to
	 * avoid infinite recursion
	 *
	 * @param int   $post_id
	 * @param array $request
	 */
	public static function attach_existing_files( $post_id, $request ) {
		if ( empty( $request['wcb_existing_files_to_attach'] ) ) {
			return;
		}

		$files = json_decode( $request['wcb_existing_files_to_attach'] );

		if ( ! is_array( $files ) ) {
			return;
		}

		/*
		 * Both callers reach this from `save_post`, behind `post_edit_is_actionable()`, which asks the same
		 * question -- but this is a public helper that writes to whatever request it's handed, so it shouldn't
		 * depend on a caller having asked.
		 */
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		foreach ( $files as $file_id ) {
			if ( ! self::is_file_attachable( $file_id, $post_id ) ) {
				continue;
			}

			wp_update_post( array(
				'ID'          => absint( $file_id ),
				'post_parent' => $post_id,
			) );
		}
	}

	/**
	 * Whether one of the files a request names may be attached to it.
	 *
	 * The Files metabox only offers files that are unattached, or already on this request, but it assembles that
	 * list in the browser. `wp_update_post()` checks nothing of its own, so the same rules have to hold here for
	 * whatever comes back in the field.
	 *
	 * Two of them. A file already sitting on another post keeps the post it has. And attaching a file is what
	 * makes it a payment file, which `privacy.php` records on the attachment as it is reparented, so it takes
	 * the same capability any other route to `post_parent` would, which is where the guard there applies.
	 *
	 * @param mixed $file_id An entry from the field, which is whatever JSON the browser sent.
	 * @param int   $post_id The request the file would be attached to.
	 *
	 * @return bool
	 */
	protected static function is_file_attachable( $file_id, $post_id ) {
		if ( ! is_numeric( $file_id ) ) {
			return false;
		}

		$file = get_post( absint( $file_id ) );

		if ( ! $file instanceof WP_Post || 'attachment' !== $file->post_type ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $file->ID ) ) {
			return false;
		}

		return 0 === (int) $file->post_parent || (int) $file->post_parent === (int) $post_id;
	}

	/**
	 * Display the indicator that marks a form field as required
	 */
	public static function render_form_field_required_indicator() {
		require dirname( __DIR__ ) . '/views/wordcamp-budgets/form-field-required-indicator.php';
	}

	/**
	 * Get the post that a `map_meta_cap` callback is being asked about
	 *
	 * That's the object named in $args. The global $post is only a fallback for checks that don't name one,
	 * because it's often a different post -- e.g., during a bulk edit, or while a list table builds the row
	 * actions for a post other than the one in the loop.
	 *
	 * @param array $args The $args that was passed to the `map_meta_cap` callback.
	 *
	 * @return WP_Post|null
	 */
	public static function get_map_meta_cap_post( $args ) {
		if ( isset( $args[0] ) ) {
			if ( $args[0] instanceof WP_Post ) {
				return $args[0];
			}

			/*
			 * $args[0] is whatever was passed to `current_user_can()`, so an ID can arrive as an int or as a
			 * string -- `wp_ajax_upload_attachment()`, for example, passes `$_REQUEST['post_id']` as-is. The
			 * numeric check and the cast mirror `get_post()`'s own contract, so this resolves the post Core's
			 * `map_meta_cap()` resolves, and resolves nothing where Core resolves nothing.
			 */
			return is_numeric( $args[0] ) ? get_post( (int) $args[0] ) : null;
		}

		/*
		 * Use a reference to the global $post if it already exists, but don't create one otherwise
		 *
		 * i.e., Don't use `global $post` and then assign the result of `get_post()` to that.
		 *
		 * If $GLOBAL['post'] didn't already exist and then we created one, then that could have unintentional
		 * side-effects outside of this function.
		 */
		return isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
	}

	/**
	 * Limit access to payment details to protect privacy.
	 *
	 * Only network admins and the request's author should be able to see the details. Trusted deputies
	 * do not need access, since they can't issue payments.
	 *
	 * @filter user_has_cap.
	 *
	 * @param array   $users_capabilities  All of the user's capabilities.
	 * @param array   $mapped_capabilities All capabilities required to perform the given capability.
	 * @param array   $args                (optional) Additional parameters passed to WP_User::has_cap().
	 * @param WP_User $user                The user whose capabilities we're modifying.
	 *
	 * @return array
	 */
	public static function user_can_view_payment_details( $users_capabilities, $mapped_capabilities, $args, $user ) {
		global $post;

		$target_capability                        = 'view_wordcamp_payment_details';
		$users_capabilities[ $target_capability ] = false;

		/*
		 * We also want network admins to have access, but it isn't necessary to explicitly add them
		 * here, because `has_cap()` always returns `true` for them.
		 */
		if ( in_array( $target_capability, $args ) && isset( $post->post_author ) && $post->post_author == $user->ID ) {
			$users_capabilities[ $target_capability ] = true;
		}

		return $users_capabilities;
	}

	/**
	 * Insert an entry into a log for one of the custom post types
	 *
	 * @param int    $post_id The post ID.
	 * @param string $message A log message.
	 * @param array  $data    Optional data.
	 */
	public static function log( $post_id, $user_id, $message, $data = array() ) {
		global $wpdb;

		$data['user_id'] = $user_id; // for backwards-compatibility

		$entry = array(
			'timestamp' => time(),
			'message'   => $message,
			'data'      => $data,
		);

		$log = get_post_meta( $post_id, '_wcp_log', true );
		if ( empty( $log ) ) {
			$log = '[]';
		}

		$log   = json_decode( $log, true );
		$log[] = $entry;
		$log   = json_encode( $log );

		update_post_meta( $post_id, '_wcp_log', wp_slash( $log ) );
	}

	/**
	 * Generate a SEPA Credit Transfer XML file (pain.001.003.03).
	 *
	 * @param array $payments Array of payment arrays with keys: amount, account_name, bic, iban, reference, invoice.
	 *
	 * @return string XML content.
	 */
	public static function generate_sepa_xml( $payments ) {
		if ( empty( $payments ) ) {
			return '';
		}

		$message_id    = 'WCORG-' . gmdate( 'YmdHis' ) . '-' . wp_rand( 1000, 9999 );
		$total_amount  = 0;
		$payment_count = count( $payments );

		foreach ( $payments as $payment ) {
			$total_amount += $payment['amount'];
		}

		$initiator_name = 'WordPress Community Support PBC';
		$debtor_name    = $initiator_name;
		$debtor_bic     = apply_filters( 'wcb_sepa_debtor_bic', '' );
		$debtor_iban    = apply_filters( 'wcb_sepa_debtor_iban', '' );

		$dom = new DOMDocument( '1.0', 'UTF-8' );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMDocument native property.
		$dom->formatOutput = true;

		$root = $dom->createElementNS( 'urn:iso:std:iso:20022:tech:xsd:pain.001.003.03', 'Document' );
		$dom->appendChild( $root );

		$cst_trf_init = $dom->createElement( 'CstmrCdtTrfInitn' );
		$root->appendChild( $cst_trf_init );

		// Group Header.
		$grp_hdr = $dom->createElement( 'GrpHdr' );
		$cst_trf_init->appendChild( $grp_hdr );

		$grp_hdr->appendChild( $dom->createElement( 'MsgId', $message_id ) );
		$grp_hdr->appendChild( $dom->createElement( 'CreDtTm', gmdate( 'Y-m-d\TH:i:s\Z' ) ) );
		$grp_hdr->appendChild( $dom->createElement( 'NbOfTxs', $payment_count ) );
		$grp_hdr->appendChild( $dom->createElement( 'CtrlSum', number_format( $total_amount, 2, '.', '' ) ) );

		$init_pty = $dom->createElement( 'InitgPty' );
		$init_pty->appendChild( $dom->createElement( 'Nm', $initiator_name ) );
		$grp_hdr->appendChild( $init_pty );

		// Payment Information.
		$pmt_inf = $dom->createElement( 'PmtInf' );
		$cst_trf_init->appendChild( $pmt_inf );

		$pmt_inf->appendChild( $dom->createElement( 'PmtInfId', $message_id . '-1' ) );
		$pmt_inf->appendChild( $dom->createElement( 'PmtMtd', 'TRF' ) );
		$pmt_inf->appendChild( $dom->createElement( 'NbOfTxs', $payment_count ) );
		$pmt_inf->appendChild( $dom->createElement( 'CtrlSum', number_format( $total_amount, 2, '.', '' ) ) );

		$pmt_tp_inf = $dom->createElement( 'PmtTpInf' );
		$svc_lvl    = $dom->createElement( 'SvcLvl' );
		$svc_lvl->appendChild( $dom->createElement( 'Cd', 'SEPA' ) );
		$pmt_tp_inf->appendChild( $svc_lvl );
		$pmt_inf->appendChild( $pmt_tp_inf );

		$pmt_inf->appendChild( $dom->createElement( 'ReqdExctnDt', gmdate( 'Y-m-d' ) ) );

		$dbtr = $dom->createElement( 'Dbtr' );
		$dbtr->appendChild( $dom->createElement( 'Nm', $debtor_name ) );
		$pmt_inf->appendChild( $dbtr );

		$dbtr_acct = $dom->createElement( 'DbtrAcct' );
		$dbtr_id   = $dom->createElement( 'Id' );
		$dbtr_id->appendChild( $dom->createElement( 'IBAN', $debtor_iban ) );
		$dbtr_acct->appendChild( $dbtr_id );
		$pmt_inf->appendChild( $dbtr_acct );

		$dbtr_agt     = $dom->createElement( 'DbtrAgt' );
		$fin_instn_id = $dom->createElement( 'FinInstnId' );
		$fin_instn_id->appendChild( $dom->createElement( 'BIC', $debtor_bic ) );
		$dbtr_agt->appendChild( $fin_instn_id );
		$pmt_inf->appendChild( $dbtr_agt );

		$pmt_inf->appendChild( $dom->createElement( 'ChrgBr', 'SLEV' ) );

		// Individual transactions.
		foreach ( $payments as $payment ) {
			$iban = preg_replace( '/\s/', '', $payment['iban'] );
			$bic  = preg_replace( '/\s/', '', $payment['bic'] ?? '' );

			$tx = $dom->createElement( 'CdtTrfTxInf' );

			$pmt_id   = $dom->createElement( 'PmtId' );
			$end_to_end = substr( $payment['reference'], 0, 35 );
			$pmt_id->appendChild( $dom->createElement( 'EndToEndId', $end_to_end ) );
			$tx->appendChild( $pmt_id );

			$amt     = $dom->createElement( 'Amt' );
			$instd   = $dom->createElement( 'InstdAmt', number_format( $payment['amount'], 2, '.', '' ) );
			$instd->setAttribute( 'Ccy', 'EUR' );
			$amt->appendChild( $instd );
			$tx->appendChild( $amt );

			if ( ! empty( $bic ) ) {
				$cdtr_agt     = $dom->createElement( 'CdtrAgt' );
				$cdtr_fin_id  = $dom->createElement( 'FinInstnId' );
				$cdtr_fin_id->appendChild( $dom->createElement( 'BIC', $bic ) );
				$cdtr_agt->appendChild( $cdtr_fin_id );
				$tx->appendChild( $cdtr_agt );
			}

			$cdtr = $dom->createElement( 'Cdtr' );
			$cdtr->appendChild( $dom->createElement( 'Nm', substr( $payment['account_name'], 0, 70 ) ) );
			$tx->appendChild( $cdtr );

			$cdtr_acct = $dom->createElement( 'CdtrAcct' );
			$cdtr_id   = $dom->createElement( 'Id' );
			$cdtr_id->appendChild( $dom->createElement( 'IBAN', $iban ) );
			$cdtr_acct->appendChild( $cdtr_id );
			$tx->appendChild( $cdtr_acct );

			if ( ! empty( $payment['invoice'] ) ) {
				$rmt_inf = $dom->createElement( 'RmtInf' );
				$rmt_inf->appendChild( $dom->createElement( 'Ustrd', substr( $payment['invoice'], 0, 140 ) ) );
				$tx->appendChild( $rmt_inf );
			}

			$pmt_inf->appendChild( $tx );
		}

		return $dom->saveXML();
	}
}
