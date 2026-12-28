<?php
/**
 * Sponsor Invoices.
 *
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Report;

use Exception;
use WordCamp\Reports;
use WordCamp\Utilities\{ Currency_XRT_Client };
use WordPressdotorg\MU_Plugins\Utilities\{ Export_CSV };
use WordCamp\Quickbooks\Client;
use const WordCamp\Reports\CAPABILITY;
use function WordCamp\Reports\Validation\{ validate_wordcamp_id };
use WordCamp\Budgets_Dashboard\Sponsor_Invoices as WCBD_Sponsor_Invoices;

defined( 'WPINC' ) || die();

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- QBO API does not follow this rule.

/**
 * Class Sponsor_Invoices
 *
 * @package WordCamp\Reports\Report
 */
class Sponsor_Invoices extends Date_Range {
	/**
	 * Report name.
	 *
	 * @var string
	 */
	public static $name = 'Sponsor Invoices';

	/**
	 * Report slug.
	 *
	 * @var string
	 */
	public static $slug = 'sponsor-invoices';

	/**
	 * Report description.
	 *
	 * @var string
	 */
	public static $description = 'Sponsor invoices sent and paid.';

	/**
	 * Report methodology.
	 *
	 * @var string
	 */
	public static $methodology = "
		<ol>
			<li>Retrieve data from QuickBooks Online via their API for invoices sent during the specified date range.</li>
			<li>Match the invoice data against indexed invoices in the WordCamp database.</li>
			<li>Also via the QuickBooks Online API, retrieve data for payments made during the date range.</li>
			<li>Filter out payments that aren't related to invoices (but keep payments made to invoices not sent within the date range).</li>
		</ol>
	";

	/**
	 * Report group.
	 *
	 * @var string
	 */
	public static $group = 'finance';

	/**
	 * Shortcode tag for outputting the public report form.
	 *
	 * @var string
	 */
	public static $shortcode_tag = 'sponsor_invoices_report';

	/**
	 * WordCamp post ID.
	 *
	 * @var int The ID of the WordCamp post for this report.
	 */
	public $wordcamp_id = 0;

	/**
	 * WordCamp site ID.
	 *
	 * @var int The ID of the WordCamp site where the invoices are located.
	 */
	public $wordcamp_site_id = 0;

	/**
	 * Currency exchange rate client.
	 *
	 * @var Currency_XRT_Client Utility to handle currency conversion.
	 */
	protected $xrt = null;

	/**
	 * Data fields that can be visible in a public context.
	 *
	 * @var array An associative array of key/default value pairs.
	 */
	protected $public_data_fields = array(
		'date'          => '',
		'type'          => '',
		'invoice_id'    => 0,
		'wordcamp_name' => '',
		'sponsor_name'  => '',
		'invoice_title' => '',
		'currency'      => '',
		'amount'        => 0,
	);

	/**
	 * Sponsor_Invoices constructor.
	 *
	 * @param string $start_date  The start of the date range for the report.
	 * @param string $end_date    The end of the date range for the report.
	 * @param int    $wordcamp_id Optional. The ID of a WordCamp post to limit this report to.
	 * @param array  $options     {
	 *     Optional. Additional report parameters.
	 *     See Base::__construct and Date_Range::__construct for additional parameters.
	 * }
	 */
	public function __construct( $start_date, $end_date, $wordcamp_id = 0, array $options = array() ) {
		parent::__construct( $start_date, $end_date, $options );

		$this->xrt = new Currency_XRT_Client();

		if ( $wordcamp_id ) {
			try {
				$valid = validate_wordcamp_id( $wordcamp_id );

				$this->wordcamp_id      = $valid->post_id;
				$this->wordcamp_site_id = $valid->site_id;
			} catch ( Exception $e ) {
				$this->error->add(
					self::$slug . '-wordcamp-id-error',
					$e->getMessage()
				);
			}
		}
	}

	/**
	 * Generate a cache key.
	 *
	 * @return string
	 */
	protected function get_cache_key() {
		$cache_key = parent::get_cache_key();

		if ( $this->wordcamp_id ) {
			$cache_key .= '_' . $this->wordcamp_id;
		}

		return $cache_key;
	}

	/**
	 * Query and parse the data for the report.
	 *
	 * @todo Take into account refunded invoice payments.
	 *
	 * @return array
	 */
	public function get_data() {
		// Bail if there are errors.
		if ( ! empty( $this->error->get_error_messages() ) ) {
			return array();
		}

		// Maybe use cached data.
		$data = $this->maybe_get_cached_data();
		if ( is_array( $data ) ) {
			return $data;
		}

		$data = array();

		$indexed_invoices = $this->get_indexed_invoices();

		if ( ! empty( $indexed_invoices ) ) {
			$qbo_invoices = $this->get_qbo_invoices( $indexed_invoices );

			if ( is_wp_error( $qbo_invoices ) ) {
				$this->error = $this->merge_errors( $this->error, $qbo_invoices );

				return array();
			}

			$qbo_payments = $this->get_qbo_payments( $indexed_invoices );

			if ( is_wp_error( $qbo_payments ) ) {
				$this->error = $this->merge_errors( $this->error, $qbo_payments );

				return array();
			}

			$data = array_merge( $qbo_invoices, $qbo_payments );
		}

		$data = $this->filter_data_fields( $data );
		$this->maybe_cache_data( $data );

		return $data;
	}

	/**
	 * Compile the report data into results.
	 *
	 * @param array $data The data to compile.
	 *
	 * @return array
	 */
	public function compile_report_data( array $data ) {
		$invoices = $this->filter_transactions_by_type( $data, 'Invoice' );
		$payments = $this->filter_transactions_by_type( $data, 'Payment' );

		$compiled_data = array(
			'invoices' => $this->parse_transaction_stats( $invoices ),
			'payments' => $this->parse_transaction_stats( $payments ),
		);

		return $compiled_data;
	}

	/**
	 * Get invoices from the WordCamp database that that have a corresponding ID in QBO.
	 *
	 * Limit the returned invoices to a specific WordCamp if the `wordcamp_id` property has been set.
	 *
	 * @return array
	 */
	protected function get_indexed_invoices() {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$table_name = self::get_index_table_name();

		$where_clause = array();
		$where_values = array();
		$where        = '';

		// Invoices that don't have a corresponding entity in QBO yet have a `qbo_invoice_id` value of 0.
		$where_clause[] = 'qbo_invoice_id != 0';

		if ( $this->wordcamp_site_id ) {
			$where_clause[] = 'blog_id = %d';
			$where_values[] = $this->wordcamp_site_id;
		} else {
			$excluded_ids = implode( ',', array_map( 'absint', Reports\get_excluded_site_ids() ) );

			if ( $excluded_ids ) {
				$where_clause[] = "blog_id NOT IN ( $excluded_ids )";
			}
		}

		if ( ! empty( $where_clause ) ) {
			$where = 'WHERE ' . implode( ' AND ', $where_clause );
		}

		$sql = "
			SELECT qbo_invoice_id, blog_id, invoice_id, wordcamp_name, invoice_title, sponsor_name
			FROM $table_name
		" . $where;

		if ( $where_values ) {
			$query = $wpdb->prepare( $sql, $where_values );
		} else {
			$query = $sql;
		}
		$results = $wpdb->get_results( $query, ARRAY_A );

		if ( ! empty( $results ) ) {
			// Key the invoices array with the `qbo_invoice_id` field.
			$results = array_combine(
				wp_list_pluck( $results, 'qbo_invoice_id' ),
				$results
			);
		}

		return $results;
	}

	/**
	 * Get all the invoices created in QBO within the given date range.
	 *
	 * @param array $indexed_invoices Relevant invoices that are indexed in the WordCamp system.
	 *
	 * @return array|\WP_Error An array of invoices or an error object.
	 */
	protected function get_qbo_invoices( array $indexed_invoices ) {
		$qbo = new Client();

		$invoices = $qbo->read(
			'Invoice',
			array( 'Id', 'TxnDate', 'CurrencyRef', 'TotalAmt' ),
			array(
				sprintf( "TxnDate >= '%s'", $this->start_date->format( 'Y-m-d' ) ),
				sprintf( "TxnDate <= '%s'", $this->end_date->format( 'Y-m-d' ) ),
			)
		);

		if ( $qbo->has_error() ) {
			return $qbo->error;
		}

		$indexed_invoice_ids = array_keys( $indexed_invoices );

		// Filter out invoices that aren't in the index, or aren't for the specified WordCamp.
		$invoices = array_filter(
			$invoices,
			function( $invoice ) use ( $indexed_invoice_ids ) {
				if ( in_array( absint( $invoice->Id ), $indexed_invoice_ids, true ) ) {
					return true;
				}

				return false;
			}
		);

		// Normalize data keys.
		$normalized_invoices = array();

		foreach ( $invoices as $invoice ) {
			$normalized_invoices[] = array(
				'date'          => $invoice->TxnDate,
				'type'          => 'Invoice',
				'invoice_id'    => $invoice->Id,
				'wordcamp_name' => $indexed_invoices[ $invoice->Id ]['wordcamp_name'],
				'sponsor_name'  => $indexed_invoices[ $invoice->Id ]['sponsor_name'],
				'invoice_title' => $indexed_invoices[ $invoice->Id ]['invoice_title'],
				'currency'      => ( isset( $invoice->CurrencyRef->value ) ) ? $invoice->CurrencyRef->value : $invoice->CurrencyRef,
				'amount'        => $invoice->TotalAmt,
			);
		}

		return $normalized_invoices;
	}

	/**
	 * Get all the payment transactions created in QBO within the given date range.
	 *
	 * @param array $indexed_invoices Relevant invoices that are indexed in the WordCamp system.
	 *
	 * @return array|\WP_Error An array of payments or an error object.
	 */
	protected function get_qbo_payments( array $indexed_invoices ) {
		$qbo = new Client();

		$payments = $qbo->read(
			'Payment',
			array( 'Id', 'TxnDate', 'CurrencyRef', 'Line', 'TotalAmt' ),
			array(
				sprintf( "TxnDate >= '%s'", $this->start_date->format( 'Y-m-d' ) ),
				sprintf( "TxnDate <= '%s'", $this->end_date->format( 'Y-m-d' ) ),
			)
		);

		if ( $qbo->has_error() ) {
			return $qbo->error;
		}

		return $this->normalize_payments( $payments, $indexed_invoices );
	}

	/**
	 * Match payments to the invoices they're for, and normalize their data keys.
	 *
	 * @param array $payments         Payment objects from QBO.
	 * @param array $indexed_invoices Relevant invoices that are indexed in the WordCamp system.
	 *
	 * @return array Payments that are for one of the relevant invoices.
	 */
	protected function normalize_payments( array $payments, array $indexed_invoices ) {
		$normalized_payments = array();

		foreach ( $payments as $payment ) {
			$invoice_id = $this->get_payment_invoice_id( $payment, array_keys( $indexed_invoices ) );

			// Skip payments that aren't for relevant invoices.
			if ( ! $invoice_id ) {
				continue;
			}

			$normalized_payments[] = array(
				'date'          => $payment->TxnDate,
				'type'          => 'Payment',
				'invoice_id'    => $invoice_id,
				'wordcamp_name' => $indexed_invoices[ $invoice_id ]['wordcamp_name'],
				'sponsor_name'  => $indexed_invoices[ $invoice_id ]['sponsor_name'],
				'invoice_title' => $indexed_invoices[ $invoice_id ]['invoice_title'],
				'currency'      => ( isset( $payment->CurrencyRef->value ) ) ? $payment->CurrencyRef->value : $payment->CurrencyRef,
				'amount'        => $payment->TotalAmt,
			);
		}

		return $normalized_payments;
	}

	/**
	 * Get the ID of the relevant invoice that a payment is for.
	 *
	 * @param object $payment             Payment object from QBO.
	 * @param array  $indexed_invoice_ids QBO IDs of the relevant invoices.
	 *
	 * @return int The QBO invoice ID, or 0 if the payment isn't for a relevant invoice.
	 */
	protected function get_payment_invoice_id( $payment, array $indexed_invoice_ids ) {
		// QBO returns a lone item as an object rather than an array of one.
		$lines = $payment->Line ?? array();
		$lines = is_array( $lines ) ? $lines : array( $lines );

		foreach ( $lines as $line ) {
			$transactions = $line->LinkedTxn ?? array();
			$transactions = is_array( $transactions ) ? $transactions : array( $transactions );

			foreach ( $transactions as $transaction ) {
				$transaction_id = absint( $transaction->TxnId );

				if ( 'Invoice' === $transaction->TxnType && in_array( $transaction_id, $indexed_invoice_ids, true ) ) {
					return $transaction_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Out of an array of transactions, generate an array of only one type of transaction.
	 *
	 * @param array  $transactions The transactions to filter.
	 * @param string $type         The type to filter for.
	 *
	 * @return array
	 */
	protected function filter_transactions_by_type( array $transactions, $type ) {
		return array_filter(
			$transactions,
			function( $transaction ) use ( $type ) {
				if ( $type === $transaction['type'] ) {
					return true;
				}

				return false;
			}
		);
	}

	/**
	 * Gather statistics about a given collection of transactions.
	 *
	 * @param array $transactions A list of invoice or payment entities from QBO.
	 *
	 * @return array
	 */
	protected function parse_transaction_stats( array $transactions ) {
		$total_count = count( $transactions );

		$amount_by_currency = array();

		foreach ( $transactions as $transaction ) {
			$currency = $transaction['currency'];
			$amount   = $transaction['amount'];

			if ( ! isset( $amount_by_currency[ $currency ] ) ) {
				$amount_by_currency[ $currency ] = 0;
			}

			$amount_by_currency[ $currency ] += $amount;
		}

		ksort( $amount_by_currency );

		$converted_amounts = array();

		foreach ( $amount_by_currency as $currency => $amount ) {
			if ( 'USD' === $currency ) {
				$converted_amounts[ $currency ] = $amount;
			} else {
				$converted_amounts[ $currency ] = 0;

				$conversion = $this->xrt->convert( $amount, $currency, $this->end_date->format( 'Y-m-d' ) );

				if ( is_wp_error( $conversion ) ) {
					// Unsupported currencies are ok, but other errors should be surfaced.
					if ( 'unknown_currency' !== $conversion->get_error_code() ) {
						$this->merge_errors( $this->error, $conversion );
					}
				} else {
					$converted_amounts[ $currency ] = $conversion->USD;
				}
			}
		}

		$total_amount_converted = array_reduce(
			$converted_amounts,
			function( $carry, $item ) {
				return $carry + floatval( $item );
			},
			0
		);

		return array(
			'total_count'            => $total_count,
			'amount_by_currency'     => $amount_by_currency,
			'converted_amounts'      => $converted_amounts,
			'total_amount_converted' => $total_amount_converted,
		);
	}

	/**
	 * The name of the table containing an index of all sponsor invoices in the network.
	 *
	 * Wrapper method to help minimize coupling with the WordCamp Payments Network plugin.
	 *
	 * If this needs to be used outside of this class, move it to utilities.php.
	 *
	 * @return string
	 */
	protected static function get_index_table_name() {
		// Ensure the needed file is loaded.
		$wordcamp_payments_network_path = trailingslashit( str_replace( 'wordcamp-reports', 'wordcamp-payments-network', Reports\PLUGIN_DIR ) );
		require_once $wordcamp_payments_network_path . 'includes/sponsor-invoices-dashboard.php';

		return WCBD_Sponsor_Invoices\get_index_table_name();
	}

	/**
	 * Render an HTML version of the report output.
	 *
	 * @return void
	 */
	public function render_html() {
		if ( ! empty( $this->error->get_error_messages() ) ) {
			$this->render_error_html();
			return;
		}

		$now  = new \DateTime();
		$data = $this->compile_report_data( $this->get_data() );

		$start_date    = $this->start_date;
		$end_date      = $this->end_date;
		$xrt_date      = ( $end_date > $now ) ? $now : $end_date;
		$wordcamp_name = ( $this->wordcamp_site_id ) ? get_wordcamp_name( $this->wordcamp_site_id ) : '';
		$invoices      = $data['invoices'];
		$payments      = $data['payments'];

		include Reports\get_views_dir_path() . 'html/sponsor-invoices.php';
	}

	/**
	 * Render the page for this report in the WP Admin.
	 *
	 * @return void
	 */
	public static function render_admin_page() {
		$start_date  = wp_unslash( $_POST['start-date'] ?? '' );
		$end_date    = wp_unslash( $_POST['end-date'] ?? '' );
		$wordcamp_id = absint( $_POST['wordcamp-id'] ?? 0 );
		$refresh     = filter_input( INPUT_POST, 'refresh', FILTER_VALIDATE_BOOLEAN );
		$action      = wp_unslash( $_POST['action'] ?? '' );
		$nonce       = wp_unslash( $_POST[ self::$slug . '-nonce' ] ?? '' );

		$report = null;

		if ( 'Show results' === $action
			&& wp_verify_nonce( $nonce, 'run-report' )
			&& current_user_can( CAPABILITY )
		) {
			$options = array(
				'earliest_start' => new \DateTime( '2016-01-01' ), // No invoices in QBO before 2016.
			);

			if ( $refresh ) {
				$options['flush_cache'] = true;
			}

			$report = new self( $start_date, $end_date, $wordcamp_id, $options );

			// The report adjusts the end date in some circumstances.
			if ( empty( $report->error->get_error_messages() ) ) {
				$end_date = $report->end_date->format( 'Y-m-d' );
			}
		}

		include Reports\get_views_dir_path() . 'report/sponsor-invoices.php';
	}

	/**
	 * Export the report data to a file.
	 *
	 * @return void
	 */
	public static function export_to_file() {
		$start_date  = wp_unslash( $_POST['start-date'] ?? '' );
		$end_date    = wp_unslash( $_POST['end-date'] ?? '' );
		$wordcamp_id = absint( $_POST['wordcamp-id'] ?? 0 );
		$refresh     = filter_input( INPUT_POST, 'refresh', FILTER_VALIDATE_BOOLEAN );
		$action      = wp_unslash( $_POST['action'] ?? '' );
		$nonce       = wp_unslash( $_POST[ self::$slug . '-nonce' ] ?? '' );

		$report = null;

		if ( 'Export CSV' !== $action ) {
			return;
		}

		if ( wp_verify_nonce( $nonce, 'run-report' ) && current_user_can( CAPABILITY ) ) {
			$options = array(
				'earliest_start' => new \DateTime( '2016-01-01' ), // No invoices in QBO before 2016.
			);

			if ( $refresh ) {
				$options['flush_cache'] = true;
			}

			$report = new self( $start_date, $end_date, $wordcamp_id, $options );

			// The report adjusts the end date in some circumstances.
			if ( empty( $report->error->get_error_messages() ) ) {
				$end_date = $report->end_date->format( 'Y-m-d' );
			}

			$filename = array( $report::$name );
			if ( $report->wordcamp_site_id ) {
				$filename[] = get_wordcamp_name( $report->wordcamp_site_id );
			}
			$filename[] = $report->start_date->format( 'Y-m-d' );
			$filename[] = $report->end_date->format( 'Y-m-d' );

			$headers = array( 'Date', 'Type', 'QBO Invoice ID', 'WordCamp', 'Sponsor', 'Invoice Title', 'Currency', 'Amount' );

			$data = $report->get_data();

			$exporter = new Export_CSV( array(
				'filename' => $filename,
				'headers'  => $headers,
				'data'     => $data,
			) );

			if ( ! empty( $report->error->get_error_messages() ) ) {
				$exporter->error = $report->merge_errors( $report->error, $exporter->error );
			}

			$exporter->emit_file();
		}
	}

	/**
	 * Determine whether to render the public report form.
	 *
	 * This shortcode is limited to use on pages.
	 *
	 * @return string HTML content to display shortcode.
	 */
	public static function handle_shortcode() {
		$html = '';

		if ( 'page' === get_post_type() ) {
			ob_start();
			self::render_public_page();
			$html = ob_get_clean();
		}

		return $html;
	}

	/**
	 * Render the page for this report on the front end.
	 *
	 * @return void
	 */
	public static function render_public_page() {
		// Apparently 'year' is a reserved URL parameter on the front end, so we prepend 'report-'.
		$year        = filter_input( INPUT_GET, 'report-year', FILTER_VALIDATE_INT );
		$period      = wp_unslash( $_GET['period'] ?? '' );
		$wordcamp_id = absint( $_GET['wordcamp-id'] ?? 0 );
		$action      = wp_unslash( $_GET['action'] ?? '' );

		$years    = self::year_array( absint( gmdate( 'Y' ) ), 2016 );
		$quarters = self::quarter_array();
		$months   = self::month_array();

		if ( ! $year ) {
			$year = absint( gmdate( 'Y' ) );
		}

		if ( ! $period ) {
			$period = absint( gmdate( 'm' ) );
		}

		$report = null;

		if ( 'Show results' === $action ) {
			$range = self::convert_time_period_to_date_range( $year, $period );

			$options = array(
				'earliest_start' => new \DateTime( '2016-01-01' ), // No invoices in QBO before 2016.
			);

			$report = self::get_public_report( $range['start_date'], $range['end_date'], $wordcamp_id, $options );
		}

		include Reports\get_views_dir_path() . 'public/sponsor-invoices.php';
	}
}
