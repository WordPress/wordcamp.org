<?php
/**
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use WordCamp\Reports\Report\Sponsor_ROI;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/camptix/tests/trait-wordcamp-root-blog.php';

/**
 * A Sponsor_ROI subclass with camp enumeration stubbed to a single test subsite.
 *
 * Camp enumeration (WordCamp_Details) and site resolution (validate_wordcamp_id)
 * depend on the wcpt plugin, which isn't loaded in the isolated suite. Everything
 * downstream — the per-camp gatherer, spend join, currency, reach — runs for real
 * against a factory-created subsite.
 */
class Stubbed_Sponsor_ROI extends Sponsor_ROI {
	/**
	 * The single camp this stub reports, as [ wordcamp_id, site_id, name, start_timestamp ].
	 *
	 * @var array
	 */
	public $test_camp = array();

	/**
	 * Return the single fixture camp instead of querying WordCamp_Details.
	 *
	 * @return array
	 */
	protected function get_wordcamps() {
		return array(
			$this->test_camp[0] => array(
				'ID'                      => $this->test_camp[0],
				'Name'                    => $this->test_camp[2],
				'URL'                     => 'https://test.wordcamp.test',
				'Start Date (YYYY-mm-dd)' => $this->test_camp[3],
				'Status'                  => 'wcpt-closed',
			),
		);
	}

	/**
	 * Resolve the fixture camp without wcpt, which the isolated harness lacks.
	 *
	 * @param int $wordcamp_id
	 *
	 * @return array|null
	 */
	protected function resolve_wordcamp( $wordcamp_id ) {
		$valid          = new \stdClass();
		$valid->post_id = $this->test_camp[0];
		$valid->site_id = $this->test_camp[1];

		return $valid;
	}
}

/**
 * Cross-site integration tests for the Sponsor ROI report.
 *
 * @group wordcamp-reports
 * @group sponsor-roi
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- the stub above is only meaningful to this test case.
class Test_Sponsor_ROI_Integration extends WP_UnitTestCase {
	use \CampTix_Root_Blog_Fixture;

	/**
	 * Provision central — see the same fixture in Test_Sponsor_ROI for why.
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
	 * Register the invoice statuses and sponsor-level taxonomy the join needs.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'wcbsi_paid', 'wcbsi_approved', 'wcbsi_submitted' ) as $status ) {
			register_post_status( $status );
		}

		register_taxonomy( 'wcb_sponsor_level', 'wcb_sponsor' );
	}

	/**
	 * Build a stubbed report pointed at a fresh subsite.
	 *
	 * @return Stubbed_Sponsor_ROI
	 */
	protected function stubbed_report() {
		$site_id = self::factory()->blog->create();

		$report            = new Stubbed_Sponsor_ROI( '2024-01-01',
			'2024-12-31',
			0,
			array(
				'cache_data' => false,
				'public'     => false,
			)
		);
		$report->test_camp = array( 987, $site_id, 'WordCamp Test', strtotime( '2024-06-01' ) );

		return $report;
	}

	/**
	 * `get_data` emits one row per sponsor per camp.
	 */
	public function test_get_data_emits_one_row_per_sponsor_per_camp() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		switch_to_blog( $site_id );

		$sponsor_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'PayPal',
		) );
		update_post_meta( $sponsor_id, '_mes_id', 4242 );
		update_post_meta( $sponsor_id, '_wcpt_sponsor_website', 'https://paypal.com' );
		update_post_meta( $sponsor_id, '_wcpt_sponsor_company_name', 'PayPal' );

		wp_set_object_terms( $sponsor_id, 'Gold', 'wcb_sponsor_level' );

		// Suspend wordcamp-payments' invoice status workflow for the fixture insert —
		// see make_invoice() in Test_Sponsor_ROI.
		$intercepted = remove_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10 );

		$invoice_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor_invoice',
			'post_status' => 'wcbsi_paid',
		) );

		if ( $intercepted ) {
			add_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10, 2 );
		}
		update_post_meta( $invoice_id, '_wcbsi_sponsor_id', $sponsor_id );
		update_post_meta( $invoice_id, '_wcbsi_amount', 5000 );
		update_post_meta( $invoice_id, '_wcbsi_currency', 'USD' );

		$attendee_id = self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		update_post_meta( $attendee_id, 'tix_attended', true );

		restore_current_blog();

		$rows = $report->get_data();

		$this->assertCount( 1, $rows );

		$row = $rows[0];

		$this->assertSame( '4242', $row['rollup_key'] );
		$this->assertSame( 4242, $row['mes_id'] );
		$this->assertSame( 987, $row['wordcamp_id'] );
		$this->assertSame( $site_id, $row['site_id'] );
		$this->assertSame( 'WordCamp Test', $row['wordcamp_name'] );
		$this->assertSame( '2024-06-01', $row['event_date'] );
		$this->assertSame( 'PayPal', $row['sponsor_name'] );
		$this->assertSame( 'Gold', $row['tier'] );
		$this->assertSame( 'https://paypal.com', $row['website'] );
		$this->assertSame( 5000.0, $row['spend_usd'] );
		$this->assertTrue( $row['has_invoice'] );
		$this->assertSame( 1, $row['registered'] );
		$this->assertSame( 1, $row['attended'] );
		$this->assertTrue( $row['attendance_measured'] );
	}

	/**
	 * The tier is read even where `wcb_sponsor_level` isn't registered. The report runs on
	 * Central, and `wc-post-types` only registers the taxonomy on camp sites, so the term API
	 * answered `invalid_taxonomy` and every tier came out blank (#2193).
	 */
	public function test_get_data_reads_the_tier_without_the_taxonomy_registered() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		switch_to_blog( $site_id );
		$sponsor_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'PayPal',
		) );
		wp_set_object_terms( $sponsor_id, 'Gold', 'wcb_sponsor_level' );
		restore_current_blog();

		unregister_taxonomy( 'wcb_sponsor_level' );

		$rows = $report->get_data();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Gold', $rows[0]['tier'] );
	}

	/**
	 * Camp, sponsor and tier names are stored HTML-encoded (`&amp;`), which showed up as-is in
	 * the CSV and was escaped a second time in the HTML view (#2193).
	 */
	public function test_get_data_decodes_names() {
		$report               = $this->stubbed_report();
		$report->test_camp[2] = 'WordCamp Test &amp; Friends';
		$site_id              = $report->test_camp[1];

		switch_to_blog( $site_id );
		$sponsor_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Smith & Co',
		) );
		wp_set_object_terms( $sponsor_id, 'Bronze & Up', 'wcb_sponsor_level' );
		$stored_title = get_post_field( 'post_title', $sponsor_id, 'raw' );
		restore_current_blog();

		$rows = $report->get_data();

		$this->assertSame( 'WordCamp Test & Friends', $rows[0]['wordcamp_name'] );
		$this->assertSame( 'Smith & Co', $rows[0]['sponsor_name'] );
		$this->assertSame( 'Bronze & Up', $rows[0]['tier'] );
		$this->assertStringContainsString( '&amp;', $stored_title, 'fixture: WordPress stores the title encoded' );
	}

	/**
	 * A failed exchange-rate lookup must not be cached as $0 spend.
	 *
	 * The failed run reports the error; the next run must recompute spend
	 * rather than serve the zeroed rows from cache with no error.
	 */
	public function test_get_data_does_not_cache_a_failed_conversion() {
		$site_id = self::factory()->blog->create();
		$camp    = array( 987, $site_id, 'WordCamp Test', strtotime( '2024-06-01' ) );
		$options = array(
			'cache_data' => true,
			'public'     => false,
		);

		switch_to_blog( $site_id );

		$sponsor_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Euro Sponsor',
		) );

		// See test_get_data_emits_one_row_per_sponsor_per_camp().
		$intercepted = remove_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10 );

		$invoice_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor_invoice',
			'post_status' => 'wcbsi_paid',
		) );

		if ( $intercepted ) {
			add_filter( 'wp_insert_post_data', 'WordCamp\\Budgets\\Sponsor_Invoices\\set_invoice_status', 10, 2 );
		}
		update_post_meta( $invoice_id, '_wcbsi_sponsor_id', $sponsor_id );
		update_post_meta( $invoice_id, '_wcbsi_amount', 100 );
		update_post_meta( $invoice_id, '_wcbsi_currency', 'EUR' );

		restore_current_blog();

		$failed            = new Stubbed_Sponsor_ROI( '2024-01-01', '2024-12-31', 0, $options );
		$failed->test_camp = $camp;
		$failed->xrt       = new class() {
			/**
			 * Stubbed rates lookup that fails, as when the rates API is down.
			 *
			 * @param string $date
			 *
			 * @return \WP_Error
			 */
			public function get_rates( $date ) {
				return new \WP_Error( 'http_response_code', '503: Service Unavailable' );
			}
		};

		$failed->get_data();

		$this->assertNotEmpty( $failed->error->get_error_messages() );

		$retry            = new Stubbed_Sponsor_ROI( '2024-01-01', '2024-12-31', 0, $options );
		$retry->test_camp = $camp;
		$retry->xrt       = new class() {
			/**
			 * Stubbed rates lookup: 0.8 EUR per USD.
			 *
			 * @param string $date
			 *
			 * @return array
			 */
			public function get_rates( $date ) {
				return array( 'EUR' => 0.8 );
			}
		};

		$rows = $retry->get_data();

		$this->assertEmpty( $retry->error->get_error_messages() );
		$this->assertCount( 1, $rows );
		$this->assertEqualsWithDelta( 125.0, $rows[0]['spend_usd'], 0.001 );
	}

	/**
	 * `get_data` flags missing invoice and unmeasured attendance.
	 */
	public function test_get_data_flags_missing_invoice_and_unmeasured_attendance() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		switch_to_blog( $site_id );

		// A sponsor with no invoice at all, on a camp that never used check-in.
		self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Local Hosting Co',
		) );

		self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );

		restore_current_blog();

		$rows = $report->get_data();

		$this->assertCount( 1, $rows );

		$row = $rows[0];

		$this->assertSame( "local-{$site_id}-{$row['sponsor_id']}", $row['rollup_key'] );
		$this->assertSame( 0, $row['mes_id'] );
		$this->assertSame( 0.0, $row['spend_usd'] );
		$this->assertFalse( $row['has_invoice'] );
		$this->assertSame( 1, $row['registered'] );
		$this->assertSame( 0, $row['attended'] );
		$this->assertFalse( $row['attendance_measured'] );
	}

	/**
	 * `get_data` filters by `mes_id`.
	 */
	public function test_get_data_filters_by_mes_id() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		$filtered            = new Stubbed_Sponsor_ROI(
			'2024-01-01',
			'2024-12-31',
			4242,
			array(
				'cache_data' => false,
				'public'     => false,
			)
		);
		$filtered->test_camp = $report->test_camp;

		switch_to_blog( $site_id );

		$match = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Matching Global Sponsor',
		) );
		update_post_meta( $match, '_mes_id', 4242 );

		$other = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Other Sponsor',
		) );
		update_post_meta( $other, '_mes_id', 1111 );

		restore_current_blog();

		$rows = $filtered->get_data();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Matching Global Sponsor', $rows[0]['sponsor_name'] );
	}

	/**
	 * A sponsor post linked to an agreement case by case (`wp mes link-sponsor`) rolls up into
	 * that agreement's portfolio, like a pushed copy does.
	 */
	public function test_get_data_rolls_up_a_linked_flagship_post() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		switch_to_blog( $site_id );

		$sponsor = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Flagship Sponsor',
		) );
		update_post_meta( $sponsor, Sponsor_ROI::LINKED_AGREEMENT_META, 9 );

		restore_current_blog();

		$rows = $report->get_data();

		$this->assertCount( 1, $rows );
		$this->assertSame( 9, $rows[0]['mes_id'] );
		$this->assertSame( '9', $rows[0]['rollup_key'] );
	}

	/**
	 * The agreement filter finds linked posts as well as pushed copies.
	 */
	public function test_get_data_mes_filter_matches_linked_posts() {
		$report  = $this->stubbed_report();
		$site_id = $report->test_camp[1];

		$filtered            = new Stubbed_Sponsor_ROI(
			'2024-01-01',
			'2024-12-31',
			9,
			array(
				'cache_data' => false,
				'public'     => false,
			)
		);
		$filtered->test_camp = $report->test_camp;

		switch_to_blog( $site_id );

		$pushed = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Pushed Copy',
		) );
		update_post_meta( $pushed, '_mes_id', 9 );

		$linked = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Linked Flagship Post',
		) );
		update_post_meta( $linked, Sponsor_ROI::LINKED_AGREEMENT_META, 9 );

		$other = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
			'post_title'  => 'Other Sponsor',
		) );
		update_post_meta( $other, '_mes_id', 1111 );

		restore_current_blog();

		$data  = $filtered->get_data();
		$names = wp_list_pluck( $data, 'sponsor_name' );
		sort( $names );

		$this->assertSame( array( 'Linked Flagship Post', 'Pushed Copy' ), $names );

		// Both posts are at one camp, so its reach counts once in the agreement's portfolio.
		$this->assertSame( 1, $filtered->compile_report_data( $data )['9']['totals']['camp_count'] );
	}
}
