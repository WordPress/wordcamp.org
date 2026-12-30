<?php

require_once __DIR__ . '/payment-stripe-webhook.php';

class CampTix_Payment_Method_Stripe extends CampTix_Payment_Method {
	use CampTix_Payment_Method_Stripe_Webhook;

	public $id          = 'stripe';
	public $name        = 'Credit Card (Stripe)';
	public $description = 'Credit card processing, powered by Stripe.';

	/**
	 * See https://support.stripe.com/questions/which-currencies-does-stripe-support.
	 *
	 * 1.7
	 * Removing SVC, because it is no longer in circulation and is rarely used. (https://www.xe.com/currency/svc-salvadoran-colon)
	 */
	public $supported_currencies = array(
		'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BMD',
		'BND', 'BOB', 'BRL', 'BSD', 'BWP', 'BZD', 'CAD', 'CDF', 'CHF', 'CNY', 'COP', 'CRC', 'CVE', 'CZK', 'DKK',
		'DOP', 'DZD', 'EGP', 'ETB', 'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GIP', 'GMD', 'GTQ', 'GYD', 'HKD', 'HNL',
		'HRK', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'ISK', 'JMD', 'KES', 'KGS', 'KHR', 'KYD', 'KZT', 'LAK', 'LBP',
		'LKR', 'LRD', 'LSL', 'MAD', 'MDL', 'MKD', 'MMK', 'MNT', 'MOP', 'MRO', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR',
		'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'QAR', 'RON',
		'RSD', 'RUB', 'SAR', 'SBD', 'SCR', 'SEK', 'SGD', 'SHP', 'SLL', 'SOS', 'SRD', 'STD', 'SZL', 'THB',
		'TJS', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'USD', 'UYU', 'UZS', 'WST', 'XCD', 'YER', 'ZAR',
		'ZMW',
		// Zero decimal currencies (https://stripe.com/docs/currencies#zero-decimal)
		'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
	);

	public $supported_features = array(
		'refund-single'  => true,
		'refund-all'     => true,
		'refund-partial' => true,
		'payment-lookup' => true,
	);

	/**
	 * We can have an array to store our options.
	 * Use `$this->get_payment_options()` to retrieve them.
	 */
	protected $options = array();

	/**
	 * Whether a lookup has already failed to reach Stripe this pass. The pending sweep, which
	 * runs after the timeout sweep, skips its own lookups then.
	 */
	protected $stripe_unreachable = false;

	/**
	 * Orders the pending sweep has already looked up this pass, by payment token.
	 */
	protected $pending_looked_up = array();

	/**
	 * Runs during camptix_init, loads our options and sets some actions.
	 *
	 * @see CampTix_Addon
	 */
	public function camptix_init() {
		$this->load_options();

		add_action( 'template_redirect', array( $this, 'template_redirect' ) );
		add_action( 'camptix_timeout_sweep_start', array( $this, 'reset_timeout_sweep_state' ) );
		// After CampTix's own draft timeout sweep, so a pass that found Stripe down skips this too.
		add_action( 'tix_scheduled_every_ten_minutes', array( $this, 'review_pending_payments' ), 20 );

		// register_rest_routes() is provided by CampTix_Payment_Method_Stripe_Webhook.
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Use specific name for EUR/INR as we support some local payment methods via Stripe.
		switch ( $this->camptix_options['currency'] ?? '' ) {
			case 'INR':
				$this->name = 'Credit Card or UPI (Stripe)';
				$this->description = 'Credit card and UPI processing, powered by Stripe.';
				break;
			case 'EUR':
				// iDEAL, Bancontact and EPS each only work in one country, so only name the
				// one that works where the event is held. Other EUR events keep the default.
				$local_methods = array(
					'NL' => 'iDEAL',
					'BE' => 'Bancontact',
					'AT' => 'EPS',
				);
				$wordcamp      = function_exists( 'get_wordcamp_post' ) ? get_wordcamp_post() : false;
				$country       = $wordcamp ? strtoupper( $wordcamp->meta['_venue_country_code'][0] ?? '' ) : '';

				if ( isset( $local_methods[ $country ] ) ) {
					$this->name        = sprintf( 'Credit Card or %s (Stripe)', $local_methods[ $country ] );
					$this->description = sprintf( 'Credit card and %s processing, powered by Stripe.', $local_methods[ $country ] );
				}
				break;
		}
	}

	/**
	 * Refresh `$this->camptix_options` and `$this->options` for the current site.
	 *
	 * Called from `camptix_init()` to populate the cache, and again from the
	 * centralized webhook handler after `switch_to_blog()` to refresh the
	 * cache for the switched-to site.
	 */
	public function load_options() {
		parent::load_options();

		$this->options = array_merge(
			array(
				'api_predef'          => '',
				'api_secret_key'      => '',
				'api_public_key'      => '',
				'api_test_secret_key' => '',
				'api_test_public_key' => '',
				'sandbox'             => true,
			),
			$this->get_payment_options()
		);
	}

	/**
	 * How long a Checkout Session stays payable. Stripe allows 30 minutes to 24 hours and
	 * defaults to 24; 30 minutes is plenty for a ticket and keeps an abandoned draft's seat
	 * held for the shortest time. A filtered value is clamped to Stripe's range. Sent as the
	 * session's expires_at and recorded on the order, so the draft dies when the session does.
	 *
	 * @return int Seconds.
	 */
	public function get_checkout_session_lifetime() {
		$lifetime = (int) apply_filters( 'camptix_stripe_checkout_session_lifetime', 30 * MINUTE_IN_SECONDS );

		return max( 30 * MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, $lifetime ) );
	}

	/**
	 * Get the credentials for the API account.
	 *
	 * If a standard account is setup, this will just use the value that's
	 * already in $this->options. If a predefined account is setup, though, it
	 * will use those instead.
	 *
	 * SECURITY WARNING: This must be called on the fly, and saved in a local
	 * variable instead of $this->options. Storing the predef credentials in
	 * $this->options would result in them being exposed to the user if they
	 * switched from a predefined account to a standard one. That happens because
	 * validate_options() will not strip the predefined credentials when options
	 * are saved in this scenario, so they would be saved to the database.
	 *
	 * validate_options() could be updated to protect against that, but that's
	 * more susceptible to human error. It's simpler, and therefore safer, to
	 * just never let predefined credentials into $this->options to begin with.
	 *
	 * @return array
	 */
	public function get_api_credentials() {
		$options = array_merge( $this->options, $this->get_predefined_account( $this->options['api_predef'] ) );

		$prefix = 'api_';
		if ( true === $options['sandbox'] ) {
			$prefix = 'api_test_';
		}

		return array(
			'api_public_key' => $options[ $prefix . 'public_key' ],
			'api_secret_key' => $options[ $prefix . 'secret_key' ],
		);
	}

	/**
	 * Convert an amount in the currency's base unit to its equivalent fractional unit.
	 *
	 * Stripe wants amounts in the fractional unit (e.g., pennies), not the base unit (e.g., dollars).
	 *
	 * The data here comes from https://stripe.com/docs/currencies
	 *
	 * @param string $order_currency
	 * @param int    $base_unit_amount
	 *
	 * @return int
	 * @throws Exception
	 */
	public function get_fractional_unit_amount( $order_currency, $base_unit_amount ) {
		$fractional_amount = null;

		$currency_multipliers = array(
			// Zero-decimal currencies
			1    => array(
				'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF',
				'XOF', 'XPF',
			),
			100  => array(
				'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN',
				'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BWP', 'BZD', 'CAD', 'CDF', 'CHF', 'CNY', 'COP',
				'CRC', 'CVE', 'CZK', 'DKK', 'DOP', 'DZD', 'EGP', 'ETB', 'EUR', 'FJD', 'FKP',
				'GBP', 'GEL', 'GIP', 'GMD', 'GTQ', 'GYD', 'HKD', 'HNL', 'HRK', 'HTG', 'HUF', 'IDR',
				'ILS', 'INR', 'JMD', 'KES', 'KGS', 'KHR', 'KYD', 'KZT',
				'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'MAD', 'MDL', 'MKD', 'MMK', 'MNT', 'MRO', 'MOP', 'MUR', 'MVR', 'MWK',
				'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'PAB', 'PEN', 'PGK', 'PHP', 'PKR',
				'PLN', 'QAR', 'RON', 'RSD', 'RUB', 'SAR', 'SBD', 'SCR', 'SEK', 'SGD', 'SHP', 'SLL',
				'SOS', 'SRD', 'STD', 'SZL', 'THB', 'TJS', 'TOP', 'TRY', 'TTD', 'TWD',
				'TZS', 'UAH', 'USD', 'UYU', 'UZS', 'WST', 'XCD', 'YER', 'ZAR', 'ZMW',
				// Zero-decimal currencies which MUST be passed with a 100x multiplier.
				// (See https://docs.stripe.com/currencies#special-cases).
				'ISK', 'UGX',
			),
		);

		foreach ( $currency_multipliers as $multiplier => $currencies ) {
			if ( in_array( $order_currency, $currencies, true ) ) {
				$fractional_amount = floatval( $base_unit_amount ) * $multiplier;
			}
		}

		if ( is_null( $fractional_amount ) ) {
			throw new Exception( "Unknown currency multiplier for $order_currency." );
		}

		return intval( $fractional_amount );
	}

	/**
	 * Add payment settings fields
	 *
	 * This runs during settings field registration in CampTix for the
	 * payment methods configuration screen. If your payment method has
	 * options, this method is the place to add them to. You can use the
	 * helper function to add typical settings fields. Don't forget to
	 * validate them all in validate_options.
	 */
	public function payment_settings_fields() {
		// Allow pre-defined accounts if any are defined by plugins.
		if ( count( $this->get_predefined_accounts() ) > 0 ) {
			$this->add_settings_field_helper( 'api_predef', __( 'Account', 'wordcamporg' ), array( $this, 'field_api_predef' ) );
		}

		// Settings fields are not needed when a predefined account is chosen.
		// These settings fields should *never* expose predefined credentials.
		if ( ! $this->get_predefined_account() ) {
			$this->add_settings_field_helper( 'api_secret_key', __( 'Secret Key',      'wordcamporg' ), array( $this, 'field_text' ) );
			$this->add_settings_field_helper( 'api_public_key', __( 'Publishable Key', 'wordcamporg' ), array( $this, 'field_text' ) );
			$this->add_settings_field_helper( 'api_test_secret_key', __( 'Test Secret Key',      'wordcamporg' ), array( $this, 'field_text' ) );
			$this->add_settings_field_helper( 'api_test_public_key', __( 'Test Publishable Key', 'wordcamporg' ), array( $this, 'field_text' ) );
			$this->add_settings_field_helper( 'sandbox',       __( 'Sandbox Mode',  'wordcamporg' ), array( $this, 'field_yesno' ),
				sprintf(
					__( 'When Sandbox Mode is enabled, the Test keys will be used for transactions. <a href="%s">Read more</a> about testing transactions with Stripe.', 'wordcamporg' ),
					'https://stripe.com/docs/testing'
				)
			);
		}
	}

	/**
	 * Predefined accounts field callback
	 *
	 * Renders a drop-down select with a list of predefined accounts
	 * to select from, as well as some js for better ux.
	 *
	 * @uses $this->get_predefined_accounts()
	 *
	 * @param array $args
	 */
	public function field_api_predef( $args ) {
		$accounts = $this->get_predefined_accounts();

		if ( empty( $accounts ) ) {
			return;
		}

		?>

		<select id="camptix-stripe-predef-select" name="<?php echo esc_attr( $args['name'] ); ?>">
			<option value=""><?php esc_html_e( 'Custom', 'wordcamporg' ); ?></option>

			<?php foreach ( $accounts as $key => $account ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $args['value'], $key ); ?>>
					<?php echo esc_html( $account['label'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<!-- Let's disable the rest of the fields unless None is selected -->
		<script>
			jQuery( document ).ready( function( $ ) {
				var select = $('#camptix-stripe-predef-select')[0];

				$( select ).on( 'change', function() {
					$( '[name^="camptix_payment_options_stripe"]' ).each( function() {
						// Don't disable myself.
						if ( this == select ) {
							return;
						}

						$( this ).prop( 'disabled', select.value.length > 0 );
						$( this ).toggleClass( 'disabled', select.value.length > 0 );
					});
				});
			});
		</script>

		<?php
	}

	/**
	 * Get an array of predefined Stripe accounts
	 *
	 * Runs an empty array through a filter, where one might specify a list of
	 * predefined stripe credentials, through a plugin or something.
	 *
	 * @static $predefs
	 *
	 * @return array An array of predefined accounts (or an empty one)
	 */
	public function get_predefined_accounts() {
		static $predefs = false;

		if ( false === $predefs ) {
			$predefs = apply_filters( 'camptix_stripe_predefined_accounts', array() );
		}

		return $predefs;
	}

	/**
	 * Get a predefined account
	 *
	 * If the $key argument is false or not set, this function will look up the active
	 * predefined account, otherwise it'll look up the one under the given key. After a
	 * predefined account is set, Stripe credentials will be overwritten during API
	 * requests, but never saved/exposed. Useful with array_merge().
	 *
	 * @param string $key
	 *
	 * @return array An array with credentials, or an empty array if key not found.
	 */
	public function get_predefined_account( $key = false ) {
		$accounts = $this->get_predefined_accounts();

		if ( false === $key ) {
			$key = $this->options['api_predef'];
		}

		if ( ! array_key_exists( $key, $accounts ) ) {
			return array();
		}

		return $accounts[ $key ];
	}

	/**
	 * Validate options
	 *
	 * @param array $input
	 *
	 * @return array
	 */
	public function validate_options( $input ) {
		$output = $this->options;

		if ( isset( $input['api_secret_key'] ) ) {
			$output['api_secret_key'] = $input['api_secret_key'];
		}

		if ( isset( $input['api_test_secret_key'] ) ) {
			$output['api_test_secret_key'] = $input['api_test_secret_key'];
		}

		if ( isset( $input['api_public_key'] ) ) {
			$output['api_public_key'] = $input['api_public_key'];
		}

		if ( isset( $input['api_test_public_key'] ) ) {
			$output['api_test_public_key'] = $input['api_test_public_key'];
		}

		if ( isset( $input['sandbox'] ) ) {
			$output['sandbox'] = (bool) $input['sandbox'];
		}

		if ( isset( $input['api_predef'] ) ) {
			// If a valid predefined account is set, erase the credentials array.
			// We do not store predefined credentials in options, only code.
			if ( $this->get_predefined_account( $input['api_predef'] ) ) {
				$output = array_merge( $output, array(
					'api_secret_key'      => '',
					'api_public_key'      => '',
					'api_test_secret_key' => '',
					'api_test_public_key' => '',
				) );
			} else {
				$input['api_predef'] = '';
			}

			$output['api_predef'] = $input['api_predef'];
		}

		return $output;
	}

	/**
	 * Watch for and process Stripe requests
	 *
	 * For Stripe we'll watch for some additional CampTix actions which may be
	 * fired from Stripe either with a redirect (cancel and return)
	 */
	public function template_redirect() {
		if ( ! isset( $_REQUEST['tix_payment_method'] ) || 'stripe' != $_REQUEST['tix_payment_method'] ) {
			return;
		}

		if ( isset( $_GET['tix_action'] ) ) {
			if ( 'payment_cancel' == $_GET['tix_action'] ) {
				$this->payment_cancel();
			}

			if ( 'payment_return' == $_GET['tix_action'] ) {
				$this->payment_return();
			}
		}
	}

	/**
	 * Get the payment data CampTix stores for a Stripe Checkout Session.
	 *
	 * @param array $session                   The Stripe Checkout Session.
	 * @param array $transaction_details_extra Extra transaction details to store.
	 *
	 * @return array
	 */
	protected function get_payment_data_for_session( $session, $transaction_details_extra = array() ) {
		$payment_intent = $session['payment_intent'] ?? array();
		$transaction_id = is_array( $payment_intent ) ? ( $payment_intent['latest_charge'] ?? '' ) : '';
		$details        = array_merge(
			array(
				'raw' => $session,
			),
			$transaction_details_extra
		);

		return array(
			'transaction_id'      => $transaction_id,
			'transaction_details' => $details,
		);
	}

	/**
	 * Process a fetched Stripe Checkout Session through the normal return flow.
	 *
	 * @param string $payment_token             CampTix payment token.
	 * @param array  $session                   Stripe Checkout Session.
	 * @param array  $order                     CampTix order data.
	 * @param bool   $interactive               Whether this request can redirect/die.
	 * @param array  $transaction_details_extra Extra transaction details to store.
	 *
	 * @return int|bool
	 */
	protected function process_payment_return_session( $payment_token, $session, $order, $interactive = true, $transaction_details_extra = array() ) {
		/** @var $camptix CampTix_Plugin */
		global $camptix;

		$session_status = $session['status'] ?? '';
		$payment_status = $session['payment_status'] ?? '';
		$payment_intent = $session['payment_intent'] ?? array();
		$intent_status  = is_array( $payment_intent ) ? ( $payment_intent['status'] ?? '' ) : '';

		// Confirm the fetched session actually belongs to this order before acting on
		// it. The interactive return path (payment_return()) reads the CampTix payment
		// token and the Stripe session id as two independent request values, so without
		// this check any complete/paid session from this account could be replayed to
		// complete any order. `client_reference_id` is the same value the webhook path
		// already trusts to locate the order, so this is a no-op there.
		$expected_reference = get_current_blog_id() . ':' . $payment_token;
		if ( ( $session['client_reference_id'] ?? '' ) !== $expected_reference ) {
			$camptix->log(
				'Refusing Stripe session: client_reference_id does not belong to this order.',
				$order['attendee_id'] ?? null,
				array(
					'payment_token'      => $payment_token,
					'expected_reference' => $expected_reference,
					'session_id'         => $session['id'] ?? '',
				)
			);

			if ( $interactive ) {
				wp_die( 'could not verify payment for this order' );
			}

			return false;
		}

		if ( ! $session_status ) {
			$camptix->log( "Dying because couldn't get Payment status", $order['attendee_id'], compact( 'payment_token', 'session' ) );

			if ( $interactive ) {
				wp_die( 'could not find payment details' );
			}

			return false;
		}

		if ( 'expired' === $session_status ) {
			return $camptix->payment_result(
				$payment_token,
				CampTix_Plugin::PAYMENT_STATUS_TIMEOUT,
				$this->get_payment_data_for_session( $session, $transaction_details_extra ),
				$interactive
			);
		}

		if ( 'open' === $session_status ) {
			$closed = $this->close_session( $session, $order['attendee_id'] );

			// Still payable, so the order keeps its seats until the session is settled.
			if ( is_wp_error( $closed ) || 'open' === ( $closed['status'] ?? 'open' ) ) {
				if ( $interactive ) {
					$this->die_payment_unconfirmed();
				}

				return false;
			}

			// The payment went through while the session was being closed.
			if ( 'complete' === $closed['status'] ) {
				return $this->process_payment_return_session( $payment_token, $closed, $order, $interactive, $transaction_details_extra );
			}
		}

		if ( 'open' === $session_status || in_array( $intent_status, array( 'canceled', 'requires_payment_method' ), true ) ) {
			return $this->process_payment_failed_session(
				$payment_token,
				$session,
				$interactive,
				array_merge(
					array(
						'error' => 'Error during Payment checkout',
					),
					$transaction_details_extra
				),
				$order['attendee_id']
			);
		}

		if (
			'complete' === $session_status &&
			in_array( $payment_status, array( 'paid', 'no_payment_required' ), true )
		) {
			// Confirm the amount paid matches the order total before completing, so a
			// correctly-referenced but cheaper session can't complete a pricier order.
			// The expected total is summed per line item exactly as create_session()
			// builds them (each item's fractional unit amount times its quantity), so
			// it equals Stripe's amount_total. Converting the whole order total in one
			// step would not match, because the per-unit fractional conversion truncates.
			$expected_amount = $this->get_expected_fractional_total( $order );

			if ( null === $expected_amount || (int) ( $session['amount_total'] ?? -1 ) !== $expected_amount ) {
				$camptix->log(
					'Stripe amount_total does not match the order total; marking the order pending for organizer review instead of completing it.',
					$order['attendee_id'] ?? null,
					compact( 'payment_token', 'expected_amount', 'session' )
				);

				// The buyer may well have been charged, so don't strand the order in
				// draft. Mark it pending non-interactively (so we control the buyer
				// message below); this surfaces it in the attendee list for an
				// organizer to reconcile.
				$camptix->payment_result(
					$payment_token,
					CampTix_Plugin::PAYMENT_STATUS_PENDING,
					$this->get_payment_data_for_session( $session, $transaction_details_extra ),
					false
				);

				if ( $interactive ) {
					wp_die( esc_html__( 'We could not automatically confirm the amount paid for your order. If you were charged, your payment was received — please contact the event organizers to have your ticket confirmed.', 'wordcamporg' ) );
				}

				return false;
			}

			return $camptix->payment_result(
				$payment_token,
				CampTix_Plugin::PAYMENT_STATUS_COMPLETED,
				$this->get_payment_data_for_session( $session, $transaction_details_extra ),
				$interactive
			);
		}

		if (
			( 'complete' === $session_status && 'unpaid' === $payment_status ) ||
			in_array( $intent_status, array( 'processing', 'requires_action', 'requires_capture', 'requires_confirmation' ), true )
		) {
			return $camptix->payment_result(
				$payment_token,
				CampTix_Plugin::PAYMENT_STATUS_PENDING,
				$this->get_payment_data_for_session( $session, $transaction_details_extra ),
				$interactive
			);
		}

		$camptix->log( "Dying because couldn't determine Payment status", $order['attendee_id'], compact( 'payment_token', 'session' ) );

		if ( $interactive ) {
			wp_die( 'could not determine payment status' );
		}

		return false;
	}

	/**
	 * The order total in Stripe's fractional currency unit (e.g. cents).
	 *
	 * Stripe's amount_total is the sum of each line item's unit_amount times its
	 * quantity, and create_session() sets unit_amount to
	 * get_fractional_unit_amount( item price ). That conversion truncates, so the
	 * expected total must be summed per line item the same way — converting the
	 * whole order total in a single step can differ by a few fractional units and
	 * would reject a legitimately fully-paid order.
	 *
	 * @param array $order The CampTix order (from get_order()).
	 *
	 * @return int|null Fractional total, or null if it cannot be determined.
	 */
	protected function get_expected_fractional_total( $order ) {
		if ( empty( $order['items'] ) || ! is_array( $order['items'] ) ) {
			return null;
		}

		$total = 0;

		foreach ( $order['items'] as $item ) {
			try {
				$unit_amount = (int) $this->get_fractional_unit_amount(
					$this->camptix_options['currency'],
					$item['price'] ?? 0
				);
			} catch ( Exception $e ) {
				return null;
			}

			$total += $unit_amount * (int) ( $item['quantity'] ?? 0 );
		}

		return $total;
	}

	/**
	 * Process a fetched Stripe Checkout Session as a failed payment.
	 *
	 * @param string $payment_token             CampTix payment token.
	 * @param array  $session                   Stripe Checkout Session.
	 * @param bool   $interactive               Whether this request can redirect/die.
	 * @param array  $transaction_details_extra Extra transaction details to store.
	 * @param int    $attendee_id               The attendee ID to log against.
	 *
	 * @return int|bool
	 */
	protected function process_payment_failed_session( $payment_token, $session, $interactive = true, $transaction_details_extra = array(), $attendee_id = null ) {
		/** @var $camptix CampTix_Plugin */
		global $camptix;

		$camptix->log( 'Error during post-stripe checkout.', $attendee_id, $session );

		return $camptix->payment_result(
			$payment_token,
			CampTix_Plugin::PAYMENT_STATUS_FAILED,
			$this->get_payment_data_for_session( $session, $transaction_details_extra ),
			$interactive
		);
	}

	/**
	 * Handle a canceled payment
	 *
	 * Runs when the user cancels their payment during checkout at Stripe. The Checkout Session is
	 * closed first, so the seats go back on sale only once the order can't be paid.
	 *
	 * @return int One of the CampTix_Plugin::PAYMENT_STATUS_{status} constants
	 */
	public function payment_cancel() {
		/** @var $camptix CampTix_Plugin */
		global $camptix;

		$camptix->log( sprintf( 'Running payment_cancel. Request data attached.' ), null, $_REQUEST );

		$payment_token = $_REQUEST['tix_payment_token'] ?? '';

		if ( ! $payment_token ) {
			wp_die( 'empty token' );
		}

		// The buyer can reach the cancel URL after the session completed, e.g. by going back
		// from Stripe in another tab. Settle the order from the session in that case, since
		// without the webhook nothing would revive a cancelled order that was paid.
		$session = $this->get_draft_order_session( $payment_token );
		$order   = $this->get_order( $payment_token );

		if ( is_array( $session ) ) {
			$session = $this->close_session( $session, $order['attendee_id'] ?? null );
		}

		// Still payable, so the order keeps its seats until the session is settled.
		if ( is_wp_error( $session ) || ( false !== $session && 'open' === ( $session['status'] ?? 'open' ) ) ) {
			$this->die_payment_unconfirmed();
		}

		if ( $order && $session && 'complete' === $session['status'] ) {
			$camptix->log( 'Stripe session already complete at cancel; processing it instead.', $order['attendee_id'], $session );

			return $this->process_payment_return_session( $payment_token, $session, $order );
		}

		// Set the associated attendees to cancelled.
		return $camptix->payment_result( $payment_token, CampTix_Plugin::PAYMENT_STATUS_CANCELLED );
	}


	/**
	 * Process a request to complete the order
	 *
	 * This runs when Stripe redirects the user back after the user has clicked
	 * Pay Now on Stipe. At this point, the user has been charged, so we don't
	 * verify the order, and just set it as complete. This method ends with a
	 * call to payment_result back to CampTix which will redirect the user to
	 * their tickets page, send receipts, etc.
	 *
	 * @return int One of the CampTix_Plugin::PAYMENT_STATUS_{status} constants
	 */
	public function payment_return() {
		/** @var $camptix CampTix_Plugin */
		global $camptix;

		$payment_token  = wp_unslash( $_REQUEST['tix_payment_token'] ?? '' );
		$stripe_session = wp_unslash( $_REQUEST['tix_stripe_session'] ?? '' );

		$camptix->log( 'User returning from Stripe', null, compact( 'payment_token' ) );

		if ( ! $payment_token || ! $stripe_session ) {
			$camptix->log( 'Dying because invalid Stripe return data', null, compact( 'payment_token', 'stripe_session' ) );
			wp_die( 'empty token' );
		}

		$order = $this->get_order( $payment_token );
		if ( ! $order ) {
			$camptix->log( "Dying because couldn't find order", null, compact( 'payment_token' ) );
			wp_die( 'could not find order' );
		}

		// Fetch the Payment details.
		$stripe  = new CampTix_Stripe_API_Client( $payment_token, $this->get_api_credentials()['api_secret_key'] );
		$session = $stripe->get_session( $stripe_session );

		// Stripe didn't answer (e.g. the request timed out). Leave the order as it is: the
		// webhook or the timeout sweep will settle it once Stripe can be reached.
		if ( is_wp_error( $session ) ) {
			$camptix->log( 'Could not fetch the Stripe session on return', $order['attendee_id'], $session );
			$this->die_payment_unconfirmed();
		}

		return $this->process_payment_return_session( $payment_token, $session, $order );
	}

	/**
	 * Tell the buyer that their payment may still go through.
	 */
	protected function die_payment_unconfirmed() {
		wp_die( esc_html__( 'We could not confirm your payment with Stripe just now. If you completed the payment, your tickets will be confirmed automatically and you will receive an email. Please do not pay again.', 'wordcamporg' ) );
	}

	/**
	 * Process a checkout request
	 *
	 * This method is the fire starter. It's called when the user initiates
	 * a checkout process with the selected payment method. In Stripe's case,
	 * if everything's okay, we redirect to the Stripe Checkout page with the
	 * details of our transaction. If something's wrong, we return a failed
	 * result back to CampTix immediately.
	 *
	 * @param string $payment_token
	 *
	 * @return int One of the CampTix_Plugin::PAYMENT_STATUS_{status} constants
	 */
	public function payment_checkout( $payment_token ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		if ( empty( $payment_token ) ) {
			return false;
		}

		if ( ! in_array( $this->camptix_options['currency'], $this->supported_currencies ) ) {
			wp_die( esc_html__( 'The selected currency is not supported by this payment method.', 'wordcamporg' ) );
		}

		$order = $this->get_order( $payment_token );

		// One final check before charging the user.
		if ( ! $camptix->verify_order( $order ) ) {
			$camptix->log( 'Could not verify order', $order['attendee_id'], array( 'payment_token' => $payment_token ), 'stripe' );
			wp_die( 'Something went wrong, order is not available.' );
		}

		$metadata    = array();
		$order_items = array();
		foreach ( $order['items'] as $item ) {
			$metadata[ $item['name'] ] = $item['quantity'];

			try {
				$item['fractional_price'] = $this->get_fractional_unit_amount( $this->camptix_options['currency'], $item['price'] );
			} catch ( Exception $e ) {
				$item['fractional_price'] = $item['price'];
			}

			// Prefix the Event name to the line item.
			$item['name'] = $this->camptix_options['event_name'] . ': ' . $item['name'];

			$order_items[] = $item;
		}

		$return_url = add_query_arg(
			array(
				'tix_action'         => 'payment_return',
				'tix_payment_token'  => $payment_token,
				'tix_payment_method' => 'stripe',
				'tix_stripe_session' => '{CHECKOUT_SESSION_ID}',
			),
			$camptix->get_tickets_url()
		);

		$cancel_url = add_query_arg(
			array(
				'tix_action'         => 'payment_cancel',
				'tix_payment_token'  => $payment_token,
				'tix_payment_method' => 'stripe',
			),
			$camptix->get_tickets_url()
		);

		$receipt_email = wp_unslash( $_REQUEST['tix_stripe_receipt_email'] ?? '' );
		if ( ! $receipt_email && 1 === count( array_unique( wp_list_pluck( $_REQUEST['tix_attendee_info'], 'email' ) ) ) ) {
			$receipt_email = end( $_REQUEST['tix_attendee_info'] )['email'];
		}

		$stripe     = new CampTix_Stripe_API_Client( $payment_token, $this->get_api_credentials()['api_secret_key'] );
		$expires_at = time() + $this->get_checkout_session_lifetime();
		$session    = $stripe->create_session( $this->camptix_options['event_name'], $order_items, $receipt_email, $return_url, $cancel_url, $metadata, $expires_at );

		if ( ! is_wp_error( $session ) && ! empty( $session['url'] ) ) {
			$camptix->log(
				'Got Stripe checkout session.',
				$order['attendee_id'],
				array(
					'stripe_payment_logs'   => esc_url( 'https://dashboard.stripe.com/payments/' . urlencode( $session['payment_intent'] ?? '' ) ),
					'camptix_payment_token' => $payment_token,
					'request_payload'       => compact( 'order_items', 'receipt_email' ),
					'response'              => $session,
				)
			);

			$this->record_checkout_session( $payment_token, $session['id'], $expires_at );

			wp_redirect( esc_url_raw( $session['url'] ) );
			die();
		}

		// Error has occurred.
		$camptix->log( 'Error during Stripe Checkout.', $order['attendee_id'], $session );

		return $camptix->payment_result(
			$payment_token,
			CampTix_Plugin::PAYMENT_STATUS_FAILED,
			array(
				'error_code' => is_wp_error( $session ) ? $session->get_error_code() : '',
				'raw'        => $session,
			)
		);
	}

	/**
	 * Submits a single, user-initiated refund request to Stripe and returns the result.
	 *
	 * @param string $payment_token
	 *
	 * @return int One of the CampTix_Plugin::PAYMENT_STATUS_{status} constants
	 */
	public function payment_refund( $payment_token ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$result = $this->send_refund_request( $payment_token );

		if ( CampTix_Plugin::PAYMENT_STATUS_REFUND_FAILED === $result['status'] ) {
			$order = $this->get_order( $payment_token );

			$camptix->log( 'Stripe refund failed', $order['attendee_id'], $result, 'stripe' );

			return $camptix->payment_result(
				$payment_token,
				CampTix_Plugin::PAYMENT_STATUS_REFUND_FAILED,
				$result
			);
		}

		return $camptix->payment_result( $payment_token, CampTix_Plugin::PAYMENT_STATUS_REFUNDED, $result );
	}

	/**
	 * Refund part of a charge, leaving the order's other tickets paid.
	 *
	 * The last refund on an order is sent without an amount, so Stripe refunds whatever
	 * is left of the charge. Charges are made from truncated per-item amounts (see
	 * get_expected_fractional_total()), so that is the only way the refunds add up to
	 * exactly what was charged.
	 *
	 * @param string $payment_token
	 * @param float  $amount            The amount to refund, in the currency's base unit.
	 * @param bool   $refunds_remainder Whether this refunds everything still paid on the order.
	 *
	 * @return array
	 */
	public function payment_refund_partial( $payment_token, $amount, $refunds_remainder ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$result = $this->send_refund_request( $payment_token, $refunds_remainder ? null : $amount );

		if ( CampTix_Plugin::PAYMENT_STATUS_REFUNDED !== $result['status'] ) {
			$order = $this->get_order( $payment_token );

			$camptix->log( 'Stripe partial refund failed', $order['attendee_id'] ?? null, $result, 'stripe' );
		}

		return $result;
	}

	/**
	 * Send a request to Stripe to refund a transaction.
	 *
	 * @param string     $payment_token
	 * @param float|null $amount Optional. The amount to refund, in the currency's base unit.
	 *                           Null refunds whatever is left of the charge.
	 *
	 * @return array
	 */
	public function send_refund_request( $payment_token, $amount = null ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$result = array(
			'status'                     => CampTix_Plugin::PAYMENT_STATUS_REFUND_FAILED,
			'transaction_id'             => '',
			'refund_transaction_id'      => '',
			'refund_transaction_details' => '',
		);

		$order          = $this->get_order( $payment_token );
		$transaction_id = $camptix->get_post_meta_from_payment_token( $payment_token, 'tix_transaction_id' );

		if ( empty( $order ) || ! $transaction_id ) {
			$camptix->log( 'Could not refund because could not find order', null, array( 'payment_token' => $payment_token ), 'stripe' );

			return $result;
		}

		$metadata = array(
			// Null without a POST body, e.g. when the refund-all cron sends it.
			'Refund reason' => (string) filter_input( INPUT_POST, 'tix_refund_request_reason', FILTER_UNSAFE_RAW ),
		);

		// Create a new Idempotency token for the refund request.
		// The same token can't be used for both a charge and a refund.
		$idempotency_token = md5( 'tix-idempotency-token' . $payment_token . time() . rand( 1, 9999 ) );
		$credentials       = $this->get_api_credentials();

		$fractional_amount = null;
		if ( null !== $amount ) {
			try {
				$fractional_amount = $this->get_fractional_unit_amount( $this->camptix_options['currency'], $amount );
			} catch ( Exception $e ) {
				$result['refund_transaction_details'] = $e->getMessage();

				return $result;
			}
		}

		$stripe = new CampTix_Stripe_API_Client( $idempotency_token, $credentials['api_secret_key'] );
		$refund = $stripe->request_refund( $transaction_id, $metadata, $fractional_amount );

		if ( is_wp_error( $refund ) ) {
			$result['refund_transaction_details'] = array(
				'errors'     => $refund->errors,
				'error_data' => $refund->error_data,
			);

			return $result;
		}

		$result['status']                     = CampTix_Plugin::PAYMENT_STATUS_REFUNDED;
		$result['transaction_id']             = $refund['charge'];
		$result['refund_transaction_id']      = $refund['id'];
		$result['refund_transaction_details'] = array(
			'raw' => array(
				'refund_transaction_id' => $refund['id'],
				'refund'                => $refund,
			),
		);

		return $result;
	}

	/**
	 * Record the Checkout Session on every attendee of the order: its id, so the timeout
	 * backstop can look it up from whichever attendee the sweep reaches first, and its expiry.
	 *
	 * @param string $payment_token CampTix payment token.
	 * @param string $session_id    Stripe Checkout Session id.
	 * @param int    $expires_at    Unix timestamp the session expires at.
	 */
	public function record_checkout_session( $payment_token, $session_id, $expires_at ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$camptix->update_payment_token_meta( $payment_token, '_stripe_checkout_session_id', $session_id );
		$camptix->set_order_session_expiry( $payment_token, $expires_at );
	}

	/**
	 * A new sweep pass: forget whether Stripe was reachable.
	 */
	public function reset_timeout_sweep_state() {
		$this->stripe_unreachable = false;
	}

	/**
	 * Before the sweep times a draft order out, ask Stripe what became of its Checkout Session.
	 *
	 * Only an expired session is left for the sweep. Anything else goes through the normal
	 * return handling: a paid session completes the order (the buyer paid in the session's last
	 * moments and neither the return nor the webhook reached us), a complete-but-unpaid one is
	 * a delayed payment still in flight and goes pending, a failed one fails. A session Stripe
	 * still reports open is reported open with Stripe's expiry; Stripe expires sessions a
	 * little after the timestamp, and a payment can still be confirming then (UPI, bank
	 * redirects), so the sweep keeps one already past it for the next pass. An error answer is
	 * reported unknown, including a 404, which only says the session isn't on the account and
	 * mode of the key asking; after a credentials edit every in-flight session 404s while still
	 * payable on the other key.
	 *
	 * @param string $payment_token CampTix payment token of a draft order.
	 *
	 * @return array See CampTix_Payment_Method::reconcile_payment().
	 */
	public function reconcile_payment( $payment_token ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$stripe_session_id = '';
		foreach ( $camptix->get_draft_attendee_ids_from_payment_token( $payment_token ) as $attendee_id ) {
			$stripe_session_id = get_post_meta( $attendee_id, '_stripe_checkout_session_id', true );
			if ( $stripe_session_id ) {
				break;
			}
		}
		if ( ! $stripe_session_id ) {
			return $this->lookup_result( self::LOOKUP_EXPIRED, 'no Stripe checkout session recorded' );
		}

		$stripe  = new CampTix_Stripe_API_Client( $payment_token, $this->get_api_credentials()['api_secret_key'] );
		$session = $stripe->get_session( $stripe_session_id );

		if ( is_wp_error( $session ) ) {
			if ( 0 !== strpos( $session->get_error_code(), 'camptix_stripe_request_error_' ) ) {
				$this->stripe_unreachable = true;
				return $this->lookup_result( self::LOOKUP_UNREACHABLE, 'could not reach Stripe', $session );
			}

			return $this->lookup_result( self::LOOKUP_UNKNOWN, 'Stripe answered with an error', $session );
		}

		if ( empty( $session['status'] ) ) {
			return $this->lookup_result( self::LOOKUP_UNKNOWN, 'Stripe answered without a session status', $session );
		}

		if ( 'expired' === $session['status'] ) {
			return $this->lookup_result( self::LOOKUP_EXPIRED, 'the Stripe checkout session expired', $session );
		}

		if ( 'open' === $session['status'] ) {
			return $this->lookup_result( self::LOOKUP_OPEN, 'the Stripe checkout session is still open past its expiry', $session, (int) ( $session['expires_at'] ?? 0 ) );
		}

		$order = $this->get_order( $payment_token );
		if ( ! $order ) {
			return $this->lookup_result( self::LOOKUP_EXPIRED, 'no order found for the payment token', $session );
		}

		$camptix->log( 'Stripe checkout timed out, but the session settled; processing it.', $attendee_id, $session );
		$this->process_payment_return_session( $payment_token, $session, $order, false /* non-interactive */ );

		return $this->lookup_result( self::LOOKUP_SETTLED, 'the Stripe checkout session settled', $session );
	}

	/**
	 * The Checkout Session of an order that is still in draft, fresh from Stripe.
	 *
	 * @param string $payment_token CampTix payment token.
	 *
	 * @return array|WP_Error|false The session, an error if Stripe can't say, or false if the order has no draft with a session.
	 */
	protected function get_draft_order_session( $payment_token ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		foreach ( $camptix->get_draft_attendee_ids_from_payment_token( $payment_token ) as $attendee_id ) {
			$stripe_session_id = get_post_meta( $attendee_id, '_stripe_checkout_session_id', true );
			if ( ! $stripe_session_id ) {
				continue;
			}

			$stripe  = new CampTix_Stripe_API_Client( $payment_token, $this->get_api_credentials()['api_secret_key'] );
			$session = $stripe->get_session( $stripe_session_id );

			if ( is_wp_error( $session ) ) {
				$camptix->log( 'Could not fetch the Stripe session.', $attendee_id, $session );
			}

			return $session;
		}

		return false;
	}

	/**
	 * Close an open Checkout Session before its order is cancelled or failed.
	 *
	 * @param array    $session     Stripe Checkout Session.
	 * @param int|null $attendee_id The attendee to log against.
	 *
	 * @return array|WP_Error The session as Stripe has it afterwards. It is still open if a payment is in progress.
	 */
	protected function close_session( $session, $attendee_id ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		if ( 'open' !== ( $session['status'] ?? '' ) ) {
			return $session;
		}

		// The buyer may be approving the payment in their bank or UPI app.
		if ( in_array( $session['payment_intent']['status'] ?? '', array( 'processing', 'requires_action', 'requires_capture', 'requires_confirmation' ), true ) ) {
			$camptix->log( 'Stripe payment in progress; keeping the session open.', $attendee_id, $session );
			return $session;
		}

		// Stripe refuses an idempotency key it has seen on a different request, and the payment token was used to create the session.
		$stripe = new CampTix_Stripe_API_Client( wp_generate_uuid4(), $this->get_api_credentials()['api_secret_key'] );
		$closed = $stripe->expire_session( $session['id'] ?? '' );

		if ( is_wp_error( $closed ) ) {
			$camptix->log( 'Could not close the Stripe session.', $attendee_id, $closed );

			// Stripe refuses if the buyer has just paid.
			return $stripe->get_session( $session['id'] ?? '' );
		}

		return $closed;
	}

	/**
	 * Settle `pending` Stripe orders whose webhook never arrived.
	 *
	 * A delayed payment (boleto, OXXO) leaves the order pending until Stripe reports the outcome
	 * through the webhook. If that webhook is lost, ask Stripe directly: once an order has been
	 * pending for an hour, and then at most once an hour. There's no age limit, since a voucher
	 * can stay payable for weeks.
	 */
	public function review_pending_payments() {
		if ( ! empty( $this->camptix_options['archived'] ) || $this->stripe_unreachable ) {
			return;
		}

		$this->pending_looked_up = array();
		$current_loop            = 1;
		$max_loops               = 50;
		$an_hour_ago             = time() - HOUR_IN_SECONDS;

		// Each order reviewed is stamped as checked, so the set shrinks as it's worked through.
		while ( $attendees = get_posts( array(
			'fields'         => 'ids',
			'post_type'      => 'tix_attendee',
			'post_status'    => 'pending',
			'posts_per_page' => 100,
			'cache_results'  => false,
			'date_query'     => array(
				array(
					'column' => 'post_modified_gmt',
					'before' => gmdate( 'Y-m-d H:i:s', $an_hour_ago ),
				),
			),
			'meta_query'     => array(
				array(
					'key'     => '_stripe_checkout_session_id',
					'compare' => 'EXISTS',
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => '_stripe_pending_checked_at',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_stripe_pending_checked_at',
						'compare' => '<',
						'value'   => $an_hour_ago,
						'type'    => 'NUMERIC',
					),
				),
			),
		) ) ) {
			foreach ( $attendees as $attendee_id ) {
				$this->review_pending_order( $attendee_id );

				if ( $this->stripe_unreachable ) {
					return;
				}
			}

			// Just in case we get stuck in here.
			if ( $current_loop++ >= $max_loops ) {
				break;
			}
		}
	}

	/**
	 * Ask Stripe about one pending order and settle it if the payment has succeeded or failed.
	 *
	 * Orders parked as pending because the amount paid didn't match the order total are left
	 * for the organizer: Stripe already reported those paid, so asking again changes nothing.
	 *
	 * @param int $attendee_id Any pending attendee of the order.
	 */
	protected function review_pending_order( $attendee_id ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$payment_token     = get_post_meta( $attendee_id, 'tix_payment_token', true );
		$stripe_session_id = get_post_meta( $attendee_id, '_stripe_checkout_session_id', true );
		if ( ! $payment_token || ! $stripe_session_id || isset( $this->pending_looked_up[ $payment_token ] ) ) {
			return;
		}
		$this->pending_looked_up[ $payment_token ] = true;

		$order_attendee_ids = get_posts( array(
			'fields'         => 'ids',
			'post_type'      => 'tix_attendee',
			'post_status'    => 'pending',
			'posts_per_page' => -1,
			'meta_query'     => array(
				array(
					'key'   => 'tix_payment_token',
					'value' => $payment_token,
				),
			),
		) );

		$recorded = get_post_meta( $attendee_id, 'tix_transaction_details', true );
		if ( in_array( $recorded['raw']['payment_status'] ?? '', array( 'paid', 'no_payment_required' ), true ) ) {
			$this->stamp_pending_checked( $order_attendee_ids );
			return;
		}

		$stripe  = new CampTix_Stripe_API_Client( $payment_token, $this->get_api_credentials()['api_secret_key'] );
		$session = $stripe->get_session( $stripe_session_id );

		if ( is_wp_error( $session ) ) {
			// Stripe answered with an error: try again in an hour. Stripe didn't answer at all:
			// leave the order unstamped and stop asking for the rest of this pass.
			if ( 0 === strpos( $session->get_error_code(), 'camptix_stripe_request_error_' ) ) {
				$this->stamp_pending_checked( $order_attendee_ids );
			} else {
				$this->stripe_unreachable = true;
			}

			$camptix->log( 'Could not look up a pending Stripe order.', $attendee_id, $session );
			return;
		}

		$this->stamp_pending_checked( $order_attendee_ids );

		$payment_intent = $session['payment_intent'] ?? array();
		$intent_status  = is_array( $payment_intent ) ? ( $payment_intent['status'] ?? '' ) : '';
		$paid           = in_array( $session['payment_status'] ?? '', array( 'paid', 'no_payment_required' ), true );
		$failed         = in_array( $intent_status, array( 'canceled', 'requires_payment_method' ), true );

		// Still in flight.
		if ( ! $paid && ! $failed ) {
			return;
		}

		$order = $this->get_order( $payment_token );
		if ( ! $order ) {
			return;
		}

		$camptix->log( 'Pending Stripe order settled without a webhook; processing it.', $attendee_id, $session );

		$this->process_payment_return_session( $payment_token, $session, $order, false /* non-interactive */ );
	}

	/**
	 * Record that the pending sweep has just asked Stripe about these attendees.
	 *
	 * @param int[] $attendee_ids Attendee IDs.
	 */
	protected function stamp_pending_checked( $attendee_ids ) {
		foreach ( $attendee_ids as $attendee_id ) {
			update_post_meta( $attendee_id, '_stripe_pending_checked_at', time() );
		}
	}
}

camptix_register_addon( 'CampTix_Payment_Method_Stripe' );

/**
 * Class CampTix_Stripe_API_Client
 *
 * A simple client for the Stripe API to handle the simple needs of CampTix.
 */
class CampTix_Stripe_API_Client {
	/**
	 * The Stripe API version every request is pinned to.
	 *
	 * Without this, requests run on the account's default version, which Stripe rate-limits once it is
	 * more than seven years old. Review the changelog for breaking changes before moving to a new major release.
	 *
	 * @see https://docs.stripe.com/upgrades
	 *
	 * @var string
	 */
	public const API_VERSION = '2026-09-30.endive';

	/**
	 * @var string
	 */
	protected $payment_token = '';

	/**
	 * @var string
	 */
	protected $api_secret_key = '';

	/**
	 * @var string
	 */
	protected $user_agent = '';

	/**
	 * @var string
	 */
	protected $currency = '';

	/**
	 * CampTix_Stripe_API_Client constructor.
	 *
	 * @param string $payment_token
	 * @param string $api_secret_key
	 */
	public function __construct( $payment_token, $api_secret_key ) {
		/* @var CampTix_Plugin $camptix */
		global $camptix;

		$camptix_options = $camptix->get_options();

		$this->payment_token  = $payment_token;
		$this->api_secret_key = $api_secret_key;
		$this->user_agent     = 'CampTix/' . $camptix->version;
		$this->currency       = $camptix_options['currency'];
	}

	/**
	 * Get the API's endpoint URL for the given request type.
	 *
	 * @param string $request_type 'refund', 'create_session', 'get_session', 'expire_session'.
	 *
	 * @return string
	 */
	protected function get_request_url( $request_type, &$args ) {
		$request_url = '';

		$api_base = 'https://api.stripe.com/';

		switch ( $request_type ) {
			case 'refund':
				$request_url = $api_base . 'v1/refunds';
				break;
			case 'create_session':
				$request_url = $api_base . '/v1/checkout/sessions';
				break;
			case 'get_session':
				$request_url = $api_base . '/v1/checkout/sessions/' . ( $args['session_id'] ?? '' );
				unset( $args['session_id'] );
				break;
			case 'expire_session':
				$request_url = $api_base . '/v1/checkout/sessions/' . ( $args['session_id'] ?? '' ) . '/expire';
				unset( $args['session_id'] );
				break;
		}

		return $request_url;
	}

	/**
	 * Send a request to the API and do basic processing on the response.
	 *
	 * @param string $type The type of API request. 'refund', 'create_session', 'get_session', or 'expire_session'.
	 * @param array  $args Parameters that will populate the body of the request.
	 *
	 * @return array|WP_Error
	 */
	protected function send_request( $type, $args, $method = 'POST' ) {
		$request_url = $this->get_request_url( $type, $args );

		if ( ! $request_url ) {
			return new WP_Error(
				'camptix_stripe_invalid_request_type',
				sprintf(
					__( '%s is not a valid request type.', 'wordcamporg' ),
					esc_html( $type )
				)
			);
		}

		$request_args = array(
			'method'     => $method,
			'user-agent' => $this->user_agent,
			'timeout'    => 30, // The default of 5 seconds can result in frequent timeouts.

			'body' => $args ? $args : null,

			'headers' => array(
				'Authorization'   => 'Bearer ' . $this->api_secret_key,
				'Idempotency-Key' => $this->payment_token,
				'Stripe-Version'  => self::API_VERSION,
			),
		);

		$response = wp_remote_request( $request_url, $request_args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $response_code ) {
			if ( ! is_array( $response_body ) || ! isset( $response_body['error'] ) ) {
				return new WP_Error(
					'camptix_stripe_unexpected_response',
					__( 'An unexpected error occurred.', 'wordcamporg' ),
					$response
				);
			}

			return $this->handle_error( $response_code, $response_body['error'] );
		}

		return $response_body;
	}

	/**
	 * Parse error codes and messages from the API.
	 *
	 * @param int   $error_code
	 * @param array $error_content
	 *
	 * @return WP_Error
	 */
	protected function handle_error( $error_code, $error_content ) {
		$error = new WP_Error();

		switch ( $error_content['type'] ) {
			case 'card_error':
				if ( isset( $error_content['message'] ) ) {
					$reason = $error_content['message'];
				} elseif ( isset( $error_content['decline_code'] ) ) {
					$reason = $error_content['decline_code'];
				} elseif ( isset( $error_content['code'] ) ) {
					$reason = $error_content['code'];
				} else {
					$reason = __( 'Unspecified error', 'wordcamporg' );
				}

				$message = sprintf(
					__( 'Card error: %s', 'wordcamporg' ),
					esc_html( $reason )
				);
				break;
			default:
				$message = sprintf(
					__( '%1$d error: %2$s', 'wordcamporg' ),
					$error_code,
					esc_html( $error_content['type'] )
				);
				break;
		}

		$error->add(
			sprintf( 'camptix_stripe_request_error_%d', $error_code ),
			$message,
			$error_content
		);

		return $error;
	}

	/**
	 * Create a checkout session on the Stripe API.
	 *
	 * @param string $description   The description of the payment for the card statement.
	 * @param array  $items         The line items for the payment.
	 * @param string $receipt_email The email of the user, if known.
	 * @param string $return_url    The location to redirect to upon a success.
	 * @param string $cancel_url    The location to redirect to upon a payment cancelation.
	 * @param array  $metadata      Any Key-Value pairs to attach to the payment.
	 *
	 * @return array|WP_Error
	 */
	public function create_session( $description, $items, $receipt_email, $return_url, $cancel_url, $metadata, $expires_at = 0 ) {
		$line_items = array();
		foreach ( $items as $item ) {
			$line_item = array(
				'quantity'     => $item['quantity'],
				'price_data'   => array(
					'product_data' => array(
						'name'       => $item['name'],
						'unit_label' => 'Ticket',
					),
					'unit_amount' => $item['fractional_price'],
					'currency'    => $this->currency,
				),
			);

			if ( ! empty( $item['description'] ) ) {
				$line_item['price_data']['product_data']['description'] = $item['description'];
			}

			$line_items[] = $line_item;
		}

		$statement_descriptor = sanitize_text_field( $description );
		$statement_descriptor = str_replace( array( '<', '>', '"', "'" ), '', $statement_descriptor );
		$statement_descriptor = $this->trim_string( $statement_descriptor, 22 );

		$args = array(
			'mode'                => 'payment',
			'submit_type'         => 'pay',
			'success_url'         => $return_url,
			'cancel_url'          => $cancel_url,
			'client_reference_id' => get_current_blog_id() . ':' . $this->payment_token,
			'line_items'          => $line_items,
			'payment_intent_data' => array(
				'description'          => $description, // Displayed in Stripe Dashboard.
				'statement_descriptor' => $statement_descriptor, // Displayed on purchasers statement.
			),
		);

		if ( ! empty( $receipt_email ) && is_email( $receipt_email ) ) {
			$args['customer_email'] = $receipt_email;
		}

		// When the session stops being payable; CampTix holds the draft's seat until then.
		if ( $expires_at > 0 ) {
			$args['expires_at'] = (int) $expires_at;
		}

		if ( is_array( $metadata ) && ! empty( $metadata ) ) {
			$args['payment_intent_data']['metadata'] = $this->clean_metadata( $metadata );
		}

		return $this->send_request( 'create_session', $args );
	}

	/**
	 * Retrieve a Payment session, expanding the payment_intent.
	 *
	 * @param string $session_id The Stripe Session ID.
	 *
	 * @return array|WP_Error
	 */
	public function get_session( $session_id ) {
		if ( ! is_string( $session_id ) || ! preg_match( '/\Acs_[A-Za-z0-9_]+\z/', $session_id ) ) {
			// The `camptix_stripe_request_error_` prefix keeps the sweeps going: the problem is this order, not Stripe.
			return new WP_Error( 'camptix_stripe_request_error_invalid_session_id', 'Not a Stripe Checkout Session ID.' );
		}

		return $this->send_request(
			'get_session',
			array(
				'session_id' => $session_id,
				'expand'     => array(
					'payment_intent',
				),
			),
			'GET'
		);
	}

	/**
	 * Expire an open Checkout Session, so it can't be paid. Stripe answers with an error if it isn't open.
	 *
	 * @param string $session_id The Stripe Session ID.
	 *
	 * @return array|WP_Error
	 */
	public function expire_session( $session_id ) {
		if ( ! is_string( $session_id ) || ! preg_match( '/\Acs_[A-Za-z0-9_]+\z/', $session_id ) ) {
			return new WP_Error( 'camptix_stripe_request_error_invalid_session_id', 'Not a Stripe Checkout Session ID.' );
		}

		return $this->send_request( 'expire_session', array( 'session_id' => $session_id ) );
	}

	/**
	 * Send a refund request to the API.
	 *
	 * @param string $transaction_id
	 * @param array  $metadata       Associative array of extra data to store with the transaction.
	 * @param int    $amount         Optional. The amount to refund, in fractional units (e.g. cents).
	 *                               Null refunds whatever is left of the charge.
	 *
	 * @return array|WP_Error
	 */
	public function request_refund( $transaction_id, $metadata = array(), $amount = null ) {
		$args = array(
			'charge' => $transaction_id,
			'reason' => 'requested_by_customer',
		);

		if ( null !== $amount ) {
			$args['amount'] = $amount;
		}

		if ( is_array( $metadata ) && ! empty( $metadata ) ) {
			$args['metadata'] = $this->clean_metadata( $metadata );
		}

		return $this->send_request( 'refund', $args );
	}

	/**
	 * Trim a string to a certain number of characters.
	 *
	 * @param string $string The original string.
	 * @param int    $chars  The max number of characters for the string.
	 * @param string $suffix A suffix to append if the string exceeds the max.
	 *
	 * @return string
	 */
	protected function trim_string( $string, $chars = 500, $suffix = '...' ) {
		if ( strlen( $string ) > $chars ) {
			if ( function_exists( 'mb_substr' ) ) {
				$string = mb_substr( $string, 0, ( $chars - mb_strlen( $suffix ) ) ) . $suffix;
			} else {
				$string = substr( $string, 0, ( $chars - strlen( $suffix ) ) ) . $suffix;
			}
		}

		return $string;
	}

	/**
	 * Clean up an array of metadata before passing to Stripe.
	 *
	 * @see https://stripe.com/docs/api#metadata
	 *
	 * @param array $metadata An associative array of metadata.
	 *
	 * @return array
	 */
	protected function clean_metadata( $metadata = array() ) {
		$cleaned = array();

		foreach ( $metadata as $key => $val ) {
			// A Stripe transaction can only have 20 metadata keys.
			if ( count( $cleaned ) > 20 ) {
				return $cleaned;
			}

			// Remove unsupported characters from the key.
			$key = str_replace( array( '[', ']' ), '', $key );
			
			// Trim the key to 40 chars.
			$key = $this->trim_string( $key, 40, '' );

			// Trim the val to 500 chars.
			$val = $this->trim_string( $val );

			$cleaned[ $key ] = $val;
		}

		return $cleaned;
	}
}
