<?php
/**
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use WordCamp\Reports\Report\Sponsor_ROI;
use WordCamp\Reports\Utility\Date_Range;
use function WordCamp\Reports\get_report_classes;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/camptix/tests/trait-wordcamp-root-blog.php';
require_once dirname( __DIR__, 3 ) . '/mu-plugins/utilities/class-currency-xrt-client.php'; // The mu-plugins autoloader isn't loaded in tests.

/**
 * Unit tests for the Sponsor ROI report.
 *
 * @group wordcamp-reports
 * @group sponsor-roi
 */
class Test_Sponsor_ROI extends WP_UnitTestCase {
	use \CampTix_Root_Blog_Fixture;

	/**
	 * Provision central, so attendee saves don't query a blog that doesn't exist.
	 *
	 * Saving a `tix_attendee` runs CampTix's `is_wordcamp_closed()`, which does
	 * `switch_to_blog( WORDCAMP_ROOT_BLOG_ID )` without checking that the blog
	 * exists.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Remove the root blog this class created.
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Register the custom invoice statuses the spend join filters by.
	 *
	 * In production these are registered by wordcamp-payments
	 * (includes/sponsor-invoice.php); WP_Query silently ignores
	 * unregistered statuses, so the isolated suite must register them.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'wcbsi_paid', 'wcbsi_approved', 'wcbsi_submitted', 'wcbsi_uncollectible', 'wcbsi_refunded' ) as $status ) {
			register_post_status( $status );
		}
	}

	/**
	 * Invoke a protected/private method for testing.
	 *
	 * @param object $instance The object to invoke the method on.
	 * @param string $method   The method name.
	 * @param array  $args     Arguments to pass to the method.
	 *
	 * @return mixed
	 */
	protected function invoke( $instance, $method, array $args = array() ) {
		$ref = new \ReflectionMethod( $instance, $method );

		return $ref->invokeArgs( $instance, $args );
	}

	/**
	 * Create published attendees on the current site, the first $checked_in of them checked in.
	 *
	 * @param int $registered How many attendees to create.
	 * @param int $checked_in How many of them are checked in.
	 */
	protected function create_attendees( $registered, $checked_in ) {
		for ( $i = 0; $i < $registered; $i++ ) {
			$attendee_id = self::factory()->post->create( array(
				'post_type'   => 'tix_attendee',
				'post_status' => 'publish',
			) );

			if ( $i < $checked_in ) {
				update_post_meta( $attendee_id, 'tix_attended', true );
			}
		}
	}

	/**
	 * Build a raw data row with sensible defaults, overridden by $overrides.
	 *
	 * @param array $overrides Values to override the defaults.
	 *
	 * @return array
	 */
	protected function row( array $overrides = array() ) {
		return array_merge(
			array(
				'rollup_key'          => '',
				'mes_id'              => 0,
				'wordcamp_id'         => 0,
				'site_id'             => 0,
				'wordcamp_name'       => '',
				'event_date'          => '',
				'sponsor_id'          => 0,
				'sponsor_name'        => '',
				'tier'                => '',
				'website'             => '',
				'country'             => '',
				'first_time'          => '',
				'spend_usd'           => 0.0,
				'has_invoice'         => false,
				'registered'          => 0,
				'attended'            => 0,
				'attendance_measured' => false,
			),
			$overrides
		);
	}

	/**
	 * Build a report instance with a valid date range.
	 *
	 * @param array $options Optional report options.
	 *
	 * @return Sponsor_ROI
	 */
	protected function report( array $options = array() ) {
		$options = array_merge( array( 'cache_data' => false ), $options );

		return new Sponsor_ROI( '2024-01-01', '2024-12-31', 0, $options );
	}

	/**
	 * Report is registered.
	 */
	public function test_report_is_registered() {
		$this->assertContains(
			'WordCamp\Reports\Report\Sponsor_ROI',
			get_report_classes()
		);
	}

	/**
	 * Slug and group.
	 */
	public function test_slug_and_group() {
		$this->assertSame( 'sponsor-roi', Sponsor_ROI::$slug );
		$this->assertSame( 'wordcamp', Sponsor_ROI::$group );
	}

	/**
	 * Invalid date range yields error and empty data.
	 */
	public function test_invalid_date_range_yields_error_and_empty_data() {
		$report = new Sponsor_ROI( 'not-a-date', 'also-not-a-date' );

		$this->assertNotEmpty( $report->error->get_error_messages() );
		$this->assertSame( array(), $report->get_data() );
	}

	/**
	 * Create a sponsor invoice post with the meta the spend join relies on.
	 *
	 * @param int    $sponsor_id Local wcb_sponsor post ID.
	 * @param float  $amount     Invoice amount.
	 * @param string $currency   ISO currency code.
	 * @param string $status     Invoice post status.
	 *
	 * @return int The invoice post ID.
	 */
	protected function make_invoice( $sponsor_id, $amount, $currency, $status ) {
		// When the integrated suite loads wordcamp-payments, its `set_invoice_status()`
		// forces invoices with incomplete request data back to `draft` on insert. The
		// plugin itself removes this filter before programmatic status writes; do the same.
		$intercepted = remove_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10 );

		$id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor_invoice',
			'post_status' => $status,
		) );

		if ( $intercepted ) {
			add_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10, 2 );
		}

		update_post_meta( $id, '_wcbsi_sponsor_id', $sponsor_id );
		update_post_meta( $id, '_wcbsi_amount', $amount );
		update_post_meta( $id, '_wcbsi_currency', $currency );

		return $id;
	}

	/**
	 * `get_sponsor_invoice_totals` sums and filters by status.
	 */
	public function test_get_sponsor_invoice_totals_sums_and_filters_by_status() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => 'wcb_sponsor' ) );
		$other_id   = self::factory()->post->create( array( 'post_type' => 'wcb_sponsor' ) );

		$this->make_invoice( $sponsor_id, 3000, 'USD', 'wcbsi_paid' );
		$this->make_invoice( $sponsor_id, 2000, 'USD', 'wcbsi_paid' );
		$this->make_invoice( $sponsor_id, 1500, 'EUR', 'wcbsi_paid' );
		$this->make_invoice( $sponsor_id, 9999, 'USD', 'wcbsi_submitted' ); // Excluded by status.
		$this->make_invoice( $other_id, 8888, 'USD', 'wcbsi_paid' );        // Excluded by sponsor.

		$report = $this->report();
		$totals = $this->invoke( $report, 'get_sponsor_invoice_totals', array( $sponsor_id, Sponsor_ROI::COUNTED_STATUSES_PAID ) );

		$this->assertEqualSets( array( 'USD', 'EUR' ), array_keys( $totals ) );
		$this->assertSame( 5000.0, $totals['USD'] );
		$this->assertSame( 1500.0, $totals['EUR'] );
	}

	/**
	 * `get_sponsor_invoice_totals` filters even when statuses unregistered.
	 */
	public function test_get_sponsor_invoice_totals_filters_even_when_statuses_unregistered() {
		// WP_Query silently drops unregistered statuses from post_status, failing
		// open. Simulate a context where the wcbsi_* statuses were never registered
		// (found live: a submitted invoice inflated spend in the pilot run).
		$sponsor_id = self::factory()->post->create( array( 'post_type' => 'wcb_sponsor' ) );

		$this->make_invoice( $sponsor_id, 5000, 'USD', 'wcbsi_paid' );
		$this->make_invoice( $sponsor_id, 99999, 'USD', 'wcbsi_submitted' );

		foreach ( array( 'wcbsi_paid', 'wcbsi_approved', 'wcbsi_submitted', 'wcbsi_uncollectible', 'wcbsi_refunded' ) as $status ) {
			unset( $GLOBALS['wp_post_statuses'][ $status ] );
		}

		$totals = $this->invoke( $this->report(), 'get_sponsor_invoice_totals', array( $sponsor_id, Sponsor_ROI::COUNTED_STATUSES_PAID ) );

		$this->assertSame( 5000.0, $totals['USD'] );
	}

	/**
	 * `get_sponsor_invoice_totals` includes sent when configured.
	 */
	public function test_get_sponsor_invoice_totals_includes_sent_when_configured() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => 'wcb_sponsor' ) );

		$this->make_invoice( $sponsor_id, 1000, 'USD', 'wcbsi_paid' );
		$this->make_invoice( $sponsor_id, 500, 'USD', 'wcbsi_approved' );

		$report = $this->report();

		$paid_only = $this->invoke( $report, 'get_sponsor_invoice_totals', array( $sponsor_id, Sponsor_ROI::COUNTED_STATUSES_PAID ) );
		$paid_sent = $this->invoke( $report, 'get_sponsor_invoice_totals', array( $sponsor_id, Sponsor_ROI::COUNTED_STATUSES_PAID_SENT ) );

		$this->assertSame( 1000.0, $paid_only['USD'] );
		$this->assertSame( 1500.0, $paid_sent['USD'] );
	}

	/**
	 * `to_base_currency` short circuits usd.
	 */
	public function test_to_base_currency_short_circuits_usd() {
		$report = $this->report();

		$this->assertSame( 1234.5, $this->invoke( $report, 'to_base_currency', array( 1234.5, 'USD', '2024-06-01' ) ) );
	}

	/**
	 * `to_base_currency` divides by the date's rate.
	 */
	public function test_to_base_currency_reads_converted_value() {
		$report = $this->report();

		// Stub the XRT client: rates are units of each currency per 1 USD.
		$report->xrt = new class() {
			/**
			 * Stubbed rates: a fixed EUR rate, no network call.
			 *
			 * @param string $date
			 *
			 * @return array
			 */
			public function get_rates( $date ) {
				return array( 'EUR' => 0.8 );
			}
		};

		$this->assertEqualsWithDelta( 125.0, $this->invoke( $report, 'to_base_currency', array( 100.0, 'EUR', '2024-06-01' ) ), 0.001 );
	}

	/**
	 * `to_base_currency` tolerates unknown currency.
	 */
	public function test_to_base_currency_tolerates_unknown_currency() {
		$report = $this->report();

		$report->xrt = new class() {
			/**
			 * Stubbed rates that don't include the requested currency.
			 *
			 * @param string $date
			 *
			 * @return array
			 */
			public function get_rates( $date ) {
				return array( 'EUR' => 0.8 );
			}
		};

		$this->assertSame( 0.0, $this->invoke( $report, 'to_base_currency', array( 50.0, 'XYZ', '2024-06-01' ) ) );
		$this->assertEmpty( $report->error->get_error_messages() ); // Tolerated, not surfaced.
	}

	/**
	 * `get_camp_reach` counts registered and attended.
	 */
	public function test_get_camp_reach_counts_registered_and_attended() {
		// 3 published attendees, 2 of them checked in; 1 draft (ignored).
		$a1 = self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		$a2 = self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'draft',
		) );

		update_post_meta( $a1, 'tix_attended', true );
		update_post_meta( $a2, 'tix_attended', true );

		$reach = $this->invoke( $this->report(), 'get_camp_reach' );

		$this->assertSame( 3, $reach['registered'] );
		$this->assertSame( 2, $reach['attended'] );
		$this->assertTrue( $reach['measured'] );
	}

	/**
	 * `get_camp_reach` flags unmeasured attendance.
	 */
	public function test_get_camp_reach_flags_unmeasured_attendance() {
		// Attendees exist but none were ever checked in: attendance was not measured.
		self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );

		$reach = $this->invoke( $this->report(), 'get_camp_reach' );

		$this->assertSame( 2, $reach['registered'] );
		$this->assertSame( 0, $reach['attended'] );
		$this->assertFalse( $reach['measured'] );
	}

	/**
	 * A few check-ins at a camp that didn't really use check-in don't count as measured.
	 */
	public function test_get_camp_reach_needs_a_minimum_share_checked_in() {
		$this->create_attendees( 8, 1 ); // 12.5% checked in.

		$reach = $this->invoke( $this->report(), 'get_camp_reach' );

		$this->assertSame( 8, $reach['registered'] );
		$this->assertSame( 1, $reach['attended'] );
		$this->assertFalse( $reach['measured'] );
	}

	/**
	 * Exactly the minimum share counts as measured.
	 */
	public function test_get_camp_reach_counts_the_minimum_share_as_measured() {
		$this->create_attendees( 4, 1 ); // 25% checked in.

		$reach = $this->invoke( $this->report(), 'get_camp_reach' );

		$this->assertTrue( $reach['measured'] );
	}

	/**
	 * A camp with no attendees isn't measured.
	 */
	public function test_get_camp_reach_without_attendees_is_not_measured() {
		$reach = $this->invoke( $this->report(), 'get_camp_reach' );

		$this->assertSame( 0, $reach['registered'] );
		$this->assertFalse( $reach['measured'] );
	}

	/**
	 * The minimum share can be changed with a filter.
	 */
	public function test_minimum_checkin_share_is_filterable() {
		$this->create_attendees( 4, 1 ); // 25% checked in.

		$set_half = function () {
			return 0.5;
		};
		add_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_half );
		$report = $this->report();
		remove_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_half );

		$this->assertFalse( $this->invoke( $report, 'get_camp_reach' )['measured'] );
	}

	/**
	 * A filtered share below 0 is clamped to 0, and a camp with no check-ins is still not measured.
	 */
	public function test_minimum_checkin_share_below_zero_still_needs_a_checkin() {
		$this->create_attendees( 4, 0 );

		$set_negative = function () {
			return -1;
		};
		add_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_negative );
		$report = $this->report();
		remove_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_negative );

		$this->assertFalse( $this->invoke( $report, 'get_camp_reach' )['measured'] );
	}

	/**
	 * A filtered share above 1 is clamped to 1, so a camp with everyone checked in is still measured.
	 */
	public function test_minimum_checkin_share_above_one_is_clamped() {
		$this->create_attendees( 4, 4 );

		$set_too_high = function () {
			return 5;
		};
		add_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_too_high );
		$report = $this->report();
		remove_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_too_high );

		$this->assertTrue( $this->invoke( $report, 'get_camp_reach' )['measured'] );
	}

	/**
	 * `to_base_currency` surfaces other errors.
	 */
	public function test_to_base_currency_surfaces_other_errors() {
		$report = $this->report();

		$report->xrt = new class() {
			/**
			 * Stubbed rates lookup that fails.
			 *
			 * @param string $date
			 *
			 * @return \WP_Error
			 */
			public function get_rates( $date ) {
				return new \WP_Error( 'request_error', 'API down' );
			}
		};

		$this->assertSame( 0.0, $this->invoke( $report, 'to_base_currency', array( 50.0, 'EUR', '2024-06-01' ) ) );
		$this->assertNotEmpty( $report->error->get_error_messages() );
	}

	/**
	 * An unsupported currency at one camp must not zero out spend at later camps.
	 *
	 * Runs the real Currency_XRT_Client, with the rates API answered locally. The
	 * client keeps one error object for its lifetime and returns it from every later
	 * rate fetch, so a single `unknown_currency` would make a successful fetch for
	 * another camp's date look like an unknown currency too.
	 */
	public function test_to_base_currency_unknown_currency_does_not_poison_later_dates() {
		$answer_rates = function ( $preempt, $args, $url ) {
			if ( false === strpos( $url, 'openexchangerates.org' ) ) {
				return $preempt;
			}

			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( array( 'rates' => array( 'EUR' => 0.8 ) ) ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $answer_rates, 10, 3 );

		$report = $this->report();

		$first  = $this->invoke( $report, 'to_base_currency', array( 50.0, 'XYZ', '2024-06-01' ) );
		$second = $this->invoke( $report, 'to_base_currency', array( 100.0, 'EUR', '2024-09-01' ) );

		remove_filter( 'pre_http_request', $answer_rates, 10 );

		$this->assertSame( 0.0, $first ); // Unsupported currency: counted as zero, as before.
		$this->assertEqualsWithDelta( 125.0, $second, 0.001 ); // 100 EUR at 0.8 EUR per USD.
		$this->assertEmpty( $report->error->get_error_messages() );
	}

	/**
	 * `compile_report_data` rolls up by rollup key.
	 */
	public function test_compile_report_data_rolls_up_by_rollup_key() {
		$rows = array(
			// PayPal at two camps under the same agreement (mes_id 42).
			$this->row( array(
				'rollup_key' => '42', 'mes_id' => 42, 'sponsor_name' => 'PayPal', 'wordcamp_id' => 1, 'tier' => 'Gold', 'spend_usd' => 5000.0, 'registered' => 2000, 'attended' => 1800, 'attendance_measured' => true,
			) ),
			$this->row( array(
				'rollup_key' => '42', 'mes_id' => 42, 'sponsor_name' => 'PayPal', 'wordcamp_id' => 2, 'tier' => 'Silver', 'spend_usd' => 3000.0, 'registered' => 1000, 'attended' => 900, 'attendance_measured' => true,
			) ),
			// A local-only sponsor (no agreement).
			$this->row( array(
				'rollup_key' => 'local-9-7', 'mes_id' => 0, 'sponsor_name' => 'Local Co', 'wordcamp_id' => 2, 'tier' => 'Bronze', 'spend_usd' => 500.0, 'registered' => 1000, 'attended' => 900, 'attendance_measured' => true,
			) ),
		);

		$compiled = $this->report()->compile_report_data( $rows );

		$this->assertArrayHasKey( '42', $compiled );

		$paypal = $compiled['42'];

		$this->assertSame( 'PayPal', $paypal['sponsor_name'] );
		$this->assertSame( 8000.0, $paypal['totals']['spend_usd'] );
		$this->assertSame( 3000, $paypal['totals']['registered'] );
		$this->assertSame( 2700, $paypal['totals']['attended'] );
		$this->assertSame( 2, $paypal['totals']['camp_count'] );
		$this->assertSame( 0, $paypal['totals']['unmeasured_camps'] );
		$expected_tiers = array(
			1 => 'Gold',
			2 => 'Silver',
		);

		$this->assertSame( $expected_tiers, $paypal['tiers'] );
		$this->assertCount( 2, $paypal['camps'] );

		// cost_per_attended = 8000 / 2700.
		$this->assertEqualsWithDelta( 2.963, $paypal['ratios']['cost_per_attended'], 0.001 );
		$this->assertEqualsWithDelta( 2.667, $paypal['ratios']['cost_per_registered'], 0.001 );

		$this->assertArrayHasKey( 'local-9-7', $compiled );
	}

	/**
	 * `compile_report_data` null ratio when no attendance.
	 */
	public function test_compile_report_data_null_ratio_when_no_attendance() {
		$rows = array(
			$this->row( array(
				'rollup_key' => '7', 'mes_id' => 7, 'spend_usd' => 100.0, 'registered' => 0, 'attended' => 0, 'attendance_measured' => true,
			) ),
		);

		$compiled = $this->report()->compile_report_data( $rows );

		$this->assertNull( $compiled['7']['ratios']['cost_per_attended'] );
		$this->assertNull( $compiled['7']['ratios']['cost_per_registered'] );
	}

	/**
	 * Cache key varies with range and filters.
	 */
	public function test_cache_key_varies_with_range_and_filters() {
		$a = new Sponsor_ROI( '2024-01-01', '2024-12-31' );
		$b = new Sponsor_ROI( '2025-01-01', '2025-12-31' );
		$c = new Sponsor_ROI( '2024-01-01', '2024-12-31', 4242 );
		$d = new Sponsor_ROI( '2024-01-01', '2024-12-31', 0, array( 'include_sent_invoices' => true ) );
		$e = new Sponsor_ROI( '2024-01-01', '2024-12-31' );

		$set_half = function () {
			return 0.5;
		};
		add_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_half );
		$f = new Sponsor_ROI( '2024-01-01', '2024-12-31' );
		remove_filter( 'wordcamp_reports_sponsor_roi_min_checkin_share', $set_half );

		$keys = array(
			'a' => $this->invoke( $a, 'get_cache_key' ),
			'b' => $this->invoke( $b, 'get_cache_key' ),
			'c' => $this->invoke( $c, 'get_cache_key' ),
			'd' => $this->invoke( $d, 'get_cache_key' ),
			'f' => $this->invoke( $f, 'get_cache_key' ),
		);

		// A different range, MES filter, status policy or check-in share must never share a cache entry.
		$this->assertSame( count( $keys ), count( array_unique( $keys ) ) );

		// Identical parameters must share one.
		$this->assertSame( $keys['a'], $this->invoke( $e, 'get_cache_key' ) );
	}

	/**
	 * Linking or unlinking a sponsor post moves the cache key, so the next run recalculates.
	 */
	public function test_cache_key_changes_when_links_change() {
		$before = $this->invoke( new Sponsor_ROI( '2024-01-01', '2024-12-31' ), 'get_cache_key' );

		update_site_option( Sponsor_ROI::LINKS_CHANGED_OPTION, (int) get_site_option( Sponsor_ROI::LINKS_CHANGED_OPTION, 0 ) + 1 );

		$after = $this->invoke( new Sponsor_ROI( '2024-01-01', '2024-12-31' ), 'get_cache_key' );

		$this->assertNotSame( $before, $after );
		$this->assertSame( $after, $this->invoke( new Sponsor_ROI( '2024-01-01', '2024-12-31' ), 'get_cache_key' ) );
		$this->assertStringContainsString( 'links-', $after );
	}

	/**
	 * Before anything has been linked, the key carries a 0, with no warning.
	 */
	public function test_cache_key_starts_at_links_0() {
		delete_site_option( Sponsor_ROI::LINKS_CHANGED_OPTION );

		$this->assertStringContainsString( '_links-0_', $this->invoke( new Sponsor_ROI( '2024-01-01', '2024-12-31' ), 'get_cache_key' ) );
	}

	/**
	 * A range that ends at the start of today gets the short cache expiry.
	 *
	 * `generate_cache_duration()` compares against the beginning of the current
	 * day, so a range ending at today's midnight still includes "today".
	 */
	public function test_cache_duration_is_short_when_the_range_ends_today() {
		$today = new \DateTimeImmutable( 'today' );
		$range = new Date_Range( $today->modify( '-7 days' ), $today );

		$this->assertSame( HOUR_IN_SECONDS, $range->generate_cache_duration( WEEK_IN_SECONDS ) );
	}

	/**
	 * Private fields excluded from public safelist.
	 */
	public function test_private_fields_excluded_from_public_safelist() {
		$public  = new Sponsor_ROI( '2024-01-01', '2024-12-31', 0, array( 'public' => true ) );
		$private = new Sponsor_ROI( '2024-01-01', '2024-12-31', 0, array( 'public' => false ) );

		$public_keys  = array_keys( $public->get_data_fields_safelist() );
		$private_keys = array_keys( $private->get_data_fields_safelist() );

		// Spend is internal-only.
		$this->assertNotContains( 'spend_usd', $public_keys );
		$this->assertNotContains( 'has_invoice', $public_keys );
		$this->assertContains( 'spend_usd', $private_keys );

		// Reach aggregates are public-safe.
		$this->assertContains( 'registered', $public_keys );
		$this->assertContains( 'attended', $public_keys );
		$this->assertContains( 'attendance_measured', $public_keys );
	}

	/**
	 * Export to file does nothing without capability.
	 */
	public function test_export_to_file_does_nothing_without_capability() {
		// No nonce, no cap, wrong action: must not emit and must not fatal.
		$_POST = array();

		$this->assertNull( Sponsor_ROI::export_to_file() );
	}

	/**
	 * `compile_report_data` excludes unmeasured camps from attended.
	 */
	public function test_compile_report_data_excludes_unmeasured_camps_from_attended() {
		$rows = array(
			$this->row( array(
				'rollup_key' => '42', 'wordcamp_id' => 1, 'spend_usd' => 1000.0, 'registered' => 500, 'attended' => 450, 'attendance_measured' => true,
			) ),
			// Check-in never used here: registered counts, attended must not count as zero.
			$this->row( array(
				'rollup_key' => '42', 'wordcamp_id' => 2, 'spend_usd' => 1000.0, 'registered' => 300, 'attended' => 0, 'attendance_measured' => false,
			) ),
		);

		$compiled = $this->report()->compile_report_data( $rows );

		$totals = $compiled['42']['totals'];

		$this->assertSame( 800, $totals['registered'] );
		$this->assertSame( 450, $totals['attended'] );
		$this->assertSame( 2, $totals['camp_count'] );
		$this->assertSame( 1, $totals['unmeasured_camps'] );
	}

	/**
	 * `compile_report_data` leaves unmeasured camps' spend out of cost per checked-in attendee.
	 */
	public function test_compile_report_data_cost_per_attended_uses_measured_spend_only() {
		$rows = array(
			$this->row( array(
				'rollup_key' => '42', 'wordcamp_id' => 1, 'spend_usd' => 1000.0, 'registered' => 500, 'attended' => 400, 'attendance_measured' => true,
			) ),
			// Its check-ins don't count, so neither may its spend.
			$this->row( array(
				'rollup_key' => '42', 'wordcamp_id' => 2, 'spend_usd' => 3000.0, 'registered' => 300, 'attended' => 10, 'attendance_measured' => false,
			) ),
		);

		$compiled = $this->report()->compile_report_data( $rows );

		$portfolio = $compiled['42'];

		$this->assertSame( 4000.0, $portfolio['totals']['spend_usd'] );
		$this->assertSame( 1000.0, $portfolio['totals']['measured_spend_usd'] );

		// 1000 / 400, not 4000 / 400.
		$this->assertEqualsWithDelta( 2.5, $portfolio['ratios']['cost_per_attended'], 0.001 );

		// Registered is counted at every camp, so it keeps the full spend: 4000 / 800.
		$this->assertEqualsWithDelta( 5.0, $portfolio['ratios']['cost_per_registered'], 0.001 );
	}

	/**
	 * `compile_report_data` null cost per checked-in attendee when no camp was measured.
	 */
	public function test_compile_report_data_null_cost_per_attended_when_nothing_measured() {
		$rows = array(
			$this->row( array(
				'rollup_key' => '42', 'wordcamp_id' => 1, 'spend_usd' => 1000.0, 'registered' => 500, 'attended' => 5, 'attendance_measured' => false,
			) ),
		);

		$compiled = $this->report()->compile_report_data( $rows );

		$this->assertSame( 0.0, $compiled['42']['totals']['measured_spend_usd'] );
		$this->assertNull( $compiled['42']['ratios']['cost_per_attended'] );
		$this->assertEqualsWithDelta( 2.0, $compiled['42']['ratios']['cost_per_registered'], 0.001 );
	}

	/**
	 * An agreement for the camp spend it rolls up.
	 *
	 * @param float $amount_usd
	 *
	 * @return array
	 */
	protected function agreement_totals( $amount_usd = 900.0 ) {
		return array(
			7 => array(
				'sponsor_name' => 'Acme',
				'amount_usd'   => $amount_usd,
				'prorated'     => false,
			),
		);
	}

	/**
	 * The agreement amount adds to the portfolio's spend, next to camp invoices.
	 */
	public function test_compile_adds_agreement_amount_to_the_portfolio() {
		$rows = array(
			$this->row(
				array(
					'rollup_key'          => '7',
					'mes_id'              => 7,
					'spend_usd'           => 100.0,
					'registered'          => 100,
					'attended'            => 50,
					'attendance_measured' => true,
				)
			),
		);

		$totals = $this->report()->compile_report_data( $rows, $this->agreement_totals() )['7'];

		$this->assertSame( 100.0, $totals['totals']['invoice_spend_usd'] );
		$this->assertSame( 900.0, $totals['totals']['agreement_usd'] );
		$this->assertFalse( $totals['totals']['agreement_prorated'] );
		$this->assertSame( 1000.0, $totals['totals']['spend_usd'] );
		$this->assertEqualsWithDelta( 10.0, $totals['ratios']['cost_per_registered'], 0.001 );
	}

	/**
	 * Cost per checked-in attendee only counts the measured camps' share of the agreement,
	 * split by registered attendees.
	 */
	public function test_compile_allocates_agreement_to_measured_camps_by_registered_share() {
		$rows = array(
			$this->row(
				array(
					'rollup_key'          => '7',
					'mes_id'              => 7,
					'wordcamp_id'         => 1,
					'registered'          => 300,
					'attended'            => 150,
					'attendance_measured' => true,
				)
			),
			$this->row(
				array(
					'rollup_key'          => '7',
					'mes_id'              => 7,
					'wordcamp_id'         => 2,
					'registered'          => 100,
					'attended'            => 3,
					'attendance_measured' => false,
				)
			),
		);

		$portfolio = $this->report()->compile_report_data( $rows, $this->agreement_totals( 1000.0 ) )['7'];

		$this->assertSame( 300, $portfolio['totals']['measured_registered'] );
		$this->assertEqualsWithDelta( 750.0, $portfolio['totals']['measured_spend_usd'], 0.001 );
		$this->assertEqualsWithDelta( 5.0, $portfolio['ratios']['cost_per_attended'], 0.001 );
		$this->assertEqualsWithDelta( 2.5, $portfolio['ratios']['cost_per_registered'], 0.001 );
	}

	/**
	 * Money entered on an agreement shows even when none of its camps are in the range.
	 */
	public function test_compile_keeps_an_agreement_without_camps() {
		$compiled = $this->report()->compile_report_data( array(), $this->agreement_totals() );

		$this->assertArrayHasKey( '7', $compiled );
		$this->assertSame( 'Acme', $compiled['7']['sponsor_name'] );
		$this->assertSame( 7, $compiled['7']['mes_id'] );
		$this->assertSame( array(), $compiled['7']['camps'] );
		$this->assertSame( 0, $compiled['7']['totals']['camp_count'] );
		$this->assertSame( 900.0, $compiled['7']['totals']['spend_usd'] );
		$this->assertNull( $compiled['7']['ratios']['cost_per_registered'] );
		$this->assertNull( $compiled['7']['ratios']['cost_per_attended'] );
	}

	/**
	 * Without agreement amounts, the total is the camp invoices, as before.
	 */
	public function test_compile_without_agreements_keeps_invoice_spend_as_total() {
		$rows = array(
			$this->row(
				array(
					'rollup_key'          => '42',
					'mes_id'              => 42,
					'spend_usd'           => 5000.0,
					'registered'          => 2000,
					'attended'            => 1800,
					'attendance_measured' => true,
				)
			),
		);

		$totals = $this->report()->compile_report_data( $rows )['42']['totals'];

		$this->assertSame( 0.0, $totals['agreement_usd'] );
		$this->assertSame( 5000.0, $totals['invoice_spend_usd'] );
		$this->assertSame( $totals['invoice_spend_usd'], $totals['spend_usd'] );
	}

	/**
	 * A sponsorship with no agreement never gets an agreement's money.
	 */
	public function test_local_sponsorships_never_get_agreement_money() {
		$rows = array(
			$this->row(
				array(
					'rollup_key' => 'local-5-9',
					'spend_usd'  => 200.0,
					'registered' => 100,
				)
			),
		);

		$compiled = $this->report()->compile_report_data( $rows, $this->agreement_totals() );

		$this->assertSame( 0.0, $compiled['local-5-9']['totals']['agreement_usd'] );
		$this->assertSame( 200.0, $compiled['local-5-9']['totals']['spend_usd'] );
		$this->assertSame( 900.0, $compiled['7']['totals']['agreement_usd'] );
	}

	/**
	 * The count of an agreement's amounts that have errors is passed on to the view.
	 */
	public function test_compile_passes_on_skipped_amounts() {
		$agreements = array(
			7 => array(
				'sponsor_name' => 'Acme',
				'amount_usd'   => 0.0,
				'prorated'     => false,
				'skipped'      => 1,
			),
		);

		$totals = $this->report()->compile_report_data( array(), $agreements )['7']['totals'];

		$this->assertSame( 1, $totals['agreement_skipped'] );
		$this->assertSame( 0, $this->report()->compile_report_data( array(), $this->agreement_totals() )['7']['totals']['agreement_skipped'] );
	}

	/**
	 * Two sponsor posts for one agreement at one camp (a pushed copy and a linked post) count
	 * the camp's reach once, and both posts' spend.
	 */
	public function test_compile_counts_a_camps_reach_once_per_portfolio() {
		$camp = array(
			'rollup_key'          => '7',
			'mes_id'              => 7,
			'wordcamp_id'         => 3,
			'registered'          => 200,
			'attended'            => 100,
			'attendance_measured' => true,
		);

		$rows = array(
			$this->row( array_merge( $camp, array( 'spend_usd' => 100.0 ) ) ),
			$this->row( array_merge( $camp, array( 'spend_usd' => 50.0 ) ) ),
		);

		$portfolio = $this->report()->compile_report_data( $rows )['7'];

		$this->assertSame( 1, $portfolio['totals']['camp_count'] );
		$this->assertSame( 200, $portfolio['totals']['registered'] );
		$this->assertSame( 100, $portfolio['totals']['attended'] );
		$this->assertSame( 200, $portfolio['totals']['measured_registered'] );
		$this->assertSame( 150.0, $portfolio['totals']['invoice_spend_usd'] );
		$this->assertSame( 150.0, $portfolio['totals']['measured_spend_usd'] );
		$this->assertCount( 2, $portfolio['camps'] );
	}

	/**
	 * An agreement's portfolio is named after the agreement, not after whichever of its
	 * sponsor posts comes first, such as a flagship's own post linked case by case.
	 */
	public function test_compile_names_a_portfolio_after_its_agreement() {
		$rows = array(
			$this->row(
				array(
					'rollup_key'   => '7',
					'mes_id'       => 7,
					'wordcamp_id'  => 1,
					'sponsor_name' => 'Acme at WordCamp Flagship',
				)
			),
			$this->row(
				array(
					'rollup_key'   => '7',
					'mes_id'       => 7,
					'wordcamp_id'  => 2,
					'sponsor_name' => 'Acme Inc.',
				)
			),
		);

		$compiled = $this->report()->compile_report_data( $rows, $this->agreement_totals() );

		$this->assertSame( 'Acme', $compiled['7']['sponsor_name'] );
	}

	/**
	 * Without the agreement's totals, a portfolio keeps the name of its first sponsor post.
	 */
	public function test_compile_names_a_portfolio_after_its_first_post_without_agreement_totals() {
		$rows = array(
			$this->row(
				array(
					'rollup_key'   => '7',
					'mes_id'       => 7,
					'wordcamp_id'  => 1,
					'sponsor_name' => 'Acme Inc.',
				)
			),
		);

		$this->assertSame( 'Acme Inc.', $this->report()->compile_report_data( $rows )['7']['sponsor_name'] );
	}
}
