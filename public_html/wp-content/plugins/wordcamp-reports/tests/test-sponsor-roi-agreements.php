<?php
/**
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use WordCamp\Reports\Report\Sponsor_ROI;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/camptix/tests/trait-wordcamp-root-blog.php';
require_once dirname( __DIR__, 3 ) . '/mu-plugins/utilities/class-currency-xrt-client.php'; // The mu-plugins autoloader isn't loaded in tests.

/**
 * Tests for the agreement amounts in the Sponsor ROI report.
 *
 * The amounts are entered on the Multi-Event Sponsor agreement (multi-event-sponsors'
 * `MES_Agreement_Amounts`). These tests write that meta directly, so they don't depend on
 * the other plugin.
 *
 * @group wordcamp-reports
 * @group sponsor-roi
 */
class Test_Sponsor_ROI_Agreements extends WP_UnitTestCase {
	use \CampTix_Root_Blog_Fixture;

	/**
	 * Provision central, where the agreement posts live.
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
	 * Whether this test registered the `mes` post type itself.
	 *
	 * @var bool
	 */
	protected $registered_mes = false;

	/**
	 * Make sure `mes` is registered, as it always is on central.
	 *
	 * The multi-event-sponsors plugin registers it, but an earlier test may have unregistered
	 * it (sponsor-vetting's Test_Rest does). Saving a post of an unregistered type trips a
	 * `map_meta_cap` notice in that plugin's `save_post` handler.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! post_type_exists( 'mes' ) ) {
			register_post_type( 'mes' );
			$this->registered_mes = true;
		}
	}

	/**
	 * Leave the post types as this test found them.
	 */
	public function tear_down() {
		if ( $this->registered_mes ) {
			unregister_post_type( 'mes' );
			$this->registered_mes = false;
		}

		parent::tear_down();
	}

	/**
	 * A private report over the given range, not cached.
	 *
	 * @param string $start
	 * @param string $end
	 * @param int    $mes_id
	 * @param array  $options
	 *
	 * @return Sponsor_ROI
	 */
	protected function report( $start = '2025-01-01', $end = '2025-12-31', $mes_id = 0, array $options = array() ) {
		$options = array_merge(
			array(
				'cache_data' => false,
				'public'     => false,
			),
			$options
		);

		return new Sponsor_ROI( $start, $end, $mes_id, $options );
	}

	/**
	 * Create an agreement post on central with the given rows.
	 *
	 * @param array  $rows  Rows as MES_Agreement_Amounts stores them.
	 * @param string $title
	 *
	 * @return int
	 */
	protected function agreement( array $rows, $title = 'Acme' ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );

		$mes_id = self::factory()->post->create(
			array(
				'post_type'  => 'mes',
				'post_title' => $title,
			)
		);

		update_post_meta( $mes_id, Sponsor_ROI::AGREEMENT_AMOUNTS_META, $rows );
		restore_current_blog();

		return $mes_id;
	}

	/**
	 * A stored row, with $overrides applied.
	 *
	 * @param array $overrides
	 *
	 * @return array
	 */
	protected function row( array $overrides = array() ) {
		return array_merge(
			array(
				'amount'   => 1200.0,
				'currency' => 'USD',
				'start'    => '2025-01-01',
				'end'      => '2025-12-31',
				'group_id' => 0,
				'note'     => '',
				'error'    => '',
			),
			$overrides
		);
	}

	/**
	 * A row inside the date range counts in full.
	 */
	public function test_agreement_row_inside_the_range_counts_in_full() {
		$mes_id = $this->agreement( array( $this->row() ), 'Acme &amp; Co' );
		$totals = $this->report()->get_agreement_totals();

		$this->assertSame(
			array(
				$mes_id => array(
					'sponsor_name' => 'Acme & Co',
					'amount_usd'   => 1200.0,
					'prorated'     => false,
					'skipped'      => 0,
				),
			),
			$totals
		);
	}

	/**
	 * A row scoped to a group that's been deleted still counts toward the agreement.
	 */
	public function test_row_scoped_to_a_deleted_group_still_counts() {
		$mes_id = $this->agreement( array( $this->row( array( 'group_id' => 999999 ) ) ) );
		$totals = $this->report()->get_agreement_totals();

		$this->assertSame( 1200.0, $totals[ $mes_id ]['amount_usd'] );
		$this->assertSame( 0, $totals[ $mes_id ]['skipped'] );
	}

	/**
	 * A row reaching past the range counts only the days inside it.
	 */
	public function test_agreement_row_is_prorated_by_overlapping_days() {
		$mes_id = $this->agreement( array( $this->row( array( 'amount' => 36500.0 ) ) ) );
		$totals = $this->report( '2025-01-01', '2025-01-31' )->get_agreement_totals();

		$this->assertEqualsWithDelta( 3100.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
		$this->assertTrue( $totals[ $mes_id ]['prorated'] );
	}

	/**
	 * A row that starts before the range and ends after it counts only the days inside.
	 */
	public function test_agreement_row_spanning_both_ends_of_the_range() {
		$row = array(
			'amount' => 36500.0,
			'start'  => '2024-07-01',
			'end'    => '2025-06-30',
		);

		$mes_id = $this->agreement( array( $this->row( $row ) ) );
		$totals = $this->report( '2025-01-01', '2025-03-31' )->get_agreement_totals();

		$this->assertEqualsWithDelta( 9000.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
	}

	/**
	 * A one-day row inside the range counts in full.
	 */
	public function test_one_day_row_inside_the_range() {
		$row = array(
			'amount' => 500.0,
			'start'  => '2025-03-10',
			'end'    => '2025-03-10',
		);

		$mes_id = $this->agreement( array( $this->row( $row ) ) );
		$totals = $this->report()->get_agreement_totals();

		$this->assertEqualsWithDelta( 500.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
		$this->assertFalse( $totals[ $mes_id ]['prorated'] );
	}

	/**
	 * Every row of an agreement adds to its total.
	 */
	public function test_rows_of_one_agreement_add_up() {
		$first  = array(
			'amount' => 100.0,
			'start'  => '2025-01-01',
			'end'    => '2025-03-31',
		);
		$second = array(
			'amount' => 200.0,
			'start'  => '2025-04-01',
			'end'    => '2025-06-30',
		);

		$mes_id = $this->agreement( array( $this->row( $first ), $this->row( $second ) ) );
		$totals = $this->report()->get_agreement_totals();

		$this->assertEqualsWithDelta( 300.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
	}

	/**
	 * An agreement whose rows are all outside the range isn't reported.
	 */
	public function test_row_outside_the_range_is_left_out() {
		$row = array(
			'start' => '2026-01-01',
			'end'   => '2026-12-31',
		);

		$this->agreement( array( $this->row( $row ) ) );

		$this->assertSame( array(), $this->report()->get_agreement_totals() );
	}

	/**
	 * Rows saved with an error don't count.
	 */
	public function test_rows_with_an_error_are_left_out() {
		$invalid = array(
			'amount' => '900',
			'error'  => 'Pick a currency.',
		);

		$mes_id = $this->agreement( array( $this->row( array( 'amount' => 100.0 ) ), $this->row( $invalid ) ) );
		$totals = $this->report()->get_agreement_totals();

		$this->assertEqualsWithDelta( 100.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
		$this->assertSame( 1, $totals[ $mes_id ]['skipped'] );
	}

	/**
	 * An agreement whose only rows have errors is still reported, so the entered money doesn't
	 * vanish without a word.
	 */
	public function test_agreement_with_only_error_rows_is_reported() {
		$invalid = array(
			'end'   => '2024-12-31',
			'error' => 'The end date is before the start date.',
		);

		$mes_id = $this->agreement( array( $this->row( $invalid ) ) );
		$totals = $this->report()->get_agreement_totals();

		$this->assertArrayHasKey( $mes_id, $totals );
		$this->assertSame( 0.0, $totals[ $mes_id ]['amount_usd'] );
		$this->assertSame( 1, $totals[ $mes_id ]['skipped'] );
	}

	/**
	 * A row in another currency is converted at the rate on its start date.
	 */
	public function test_non_usd_row_is_converted_at_its_start_date() {
		$row = array(
			'amount'   => 1000.0,
			'currency' => 'EUR',
			'start'    => '2025-02-01',
			'end'      => '2025-02-28',
		);

		$mes_id = $this->agreement( array( $this->row( $row ) ) );
		$report = $this->report();

		// Rates are units of each currency per 1 USD.
		$report->xrt = new class() {
			/**
			 * The dates rates were asked for.
			 *
			 * @var string[]
			 */
			public $dates = array();

			/**
			 * Stubbed rates: a fixed EUR rate, no network call.
			 *
			 * @param string $date
			 *
			 * @return array
			 */
			public function get_rates( $date ) {
				$this->dates[] = $date;

				return array( 'EUR' => 0.8 );
			}
		};

		$totals = $report->get_agreement_totals();

		$this->assertEqualsWithDelta( 1250.0, $totals[ $mes_id ]['amount_usd'], 0.001 );
		$this->assertSame( array( '2025-02-01' ), $report->xrt->dates );
	}

	/**
	 * A failed rate lookup shows up as a report error, not a silent 0.
	 */
	public function test_failed_rate_lookup_is_reported() {
		$mes_id = $this->agreement( array( $this->row( array( 'currency' => 'EUR' ) ) ) );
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

		$totals = $report->get_agreement_totals();

		$this->assertSame( 0.0, $totals[ $mes_id ]['amount_usd'] );
		$this->assertNotEmpty( $report->error->get_error_messages() );
	}

	/**
	 * A failed rate lookup reaches the report screen as an error, with no results under it.
	 */
	public function test_render_html_shows_a_failed_rate_lookup() {
		$this->agreement( array( $this->row( array( 'currency' => 'EUR' ) ) ) );

		$options = array(
			'cache_data' => false,
			'public'     => false,
		);

		$report = new class( '2025-01-01', '2025-12-31', 0, $options ) extends Sponsor_ROI {
			/**
			 * No camp rows, so only the agreement's amount needs a rate.
			 *
			 * @return array
			 */
			public function get_data() {
				return array();
			}
		};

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

		ob_start();
		$report->render_html();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'API down', $html );
		$this->assertStringNotContainsString( 'MES agreement #', $html );
	}

	/**
	 * The report's agreement filter limits the agreements too.
	 */
	public function test_mes_filter_limits_the_agreements() {
		$this->agreement( array( $this->row() ), 'First' );
		$second = $this->agreement( array( $this->row() ), 'Second' );

		$totals = $this->report( '2025-01-01', '2025-12-31', $second )->get_agreement_totals();

		$this->assertSame( array( $second ), array_keys( $totals ) );
	}

	/**
	 * A trashed agreement doesn't count.
	 */
	public function test_trashed_agreement_is_left_out() {
		$mes_id = $this->agreement( array( $this->row() ) );

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		wp_trash_post( $mes_id );
		restore_current_blog();

		$this->assertSame( array(), $this->report()->get_agreement_totals() );
	}

	/**
	 * The amounts are private: a public report has none.
	 */
	public function test_public_context_has_no_agreement_totals() {
		$this->agreement( array( $this->row() ) );

		$report = $this->report( '2025-01-01', '2025-12-31', 0, array( 'public' => true ) );

		$this->assertSame( array(), $report->get_agreement_totals() );
	}

	/**
	 * Render the report's HTML for the given camp rows and agreement totals.
	 *
	 * @param array $data       Raw camp rows.
	 * @param array $agreements From get_agreement_totals().
	 *
	 * @return string
	 */
	protected function render( array $data, array $agreements ) {
		$options = array(
			'cache_data' => false,
			'public'     => false,
		);

		$report = new class( '2025-01-01', '2025-12-31', 0, $options ) extends Sponsor_ROI {
			/**
			 * Camp rows to report.
			 *
			 * @var array
			 */
			public $fixture_data = array();

			/**
			 * Agreement totals to report.
			 *
			 * @var array
			 */
			public $fixture_agreements = array();

			/**
			 * The fixture rows instead of a query.
			 *
			 * @return array
			 */
			public function get_data() {
				return $this->fixture_data;
			}

			/**
			 * The fixture totals instead of a query.
			 *
			 * @return array
			 */
			public function get_agreement_totals(): array {
				return $this->fixture_agreements;
			}
		};

		$report->fixture_data       = $data;
		$report->fixture_agreements = $agreements;

		ob_start();
		$report->render_html();

		return ob_get_clean();
	}

	/**
	 * An agreement's portfolio shows camp invoices, agreement amounts and their total.
	 */
	public function test_render_shows_agreement_amounts() {
		$agreements = array(
			7 => array(
				'sponsor_name' => 'Acme',
				'amount_usd'   => 900.0,
				'prorated'     => true,
			),
		);

		$html = $this->render( array(), $agreements );

		$this->assertStringContainsString( 'Camp invoices (USD)', $html );
		$this->assertStringContainsString( 'Agreement amounts (USD)', $html );
		$this->assertStringContainsString( '900.00', $html );
		$this->assertStringContainsString( 'prorated to the date range', $html );
		$this->assertStringContainsString( 'Total spend (USD)', $html );
	}

	/**
	 * The portfolio says how many of the agreement's amounts aren't counted.
	 */
	public function test_render_says_how_many_amounts_are_not_counted() {
		$agreements = array(
			7 => array(
				'sponsor_name' => 'Acme',
				'amount_usd'   => 0.0,
				'prorated'     => false,
				'skipped'      => 2,
			),
		);

		$html = $this->render( array(), $agreements );

		$this->assertStringContainsString( "2 amounts on the agreement have errors and aren't counted. Fix them on the agreement.", $html );
	}

	/**
	 * A sponsorship without an agreement keeps one spend line.
	 */
	public function test_render_without_agreement_money() {
		$row = array(
			'rollup_key'          => 'local-5-9',
			'mes_id'              => 0,
			'wordcamp_id'         => 9,
			'wordcamp_name'       => 'WordCamp Test',
			'event_date'          => '2025-05-01',
			'sponsor_name'        => 'Local Co',
			'tier'                => 'Gold',
			'spend_usd'           => 200.0,
			'has_invoice'         => true,
			'registered'          => 100,
			'attended'            => 60,
			'attendance_measured' => true,
		);

		$html = $this->render( array( $row ), array() );

		$this->assertStringContainsString( 'Total spend (USD, camp invoices)', $html );
		$this->assertStringNotContainsString( 'Agreement amounts (USD)', $html );
	}

	/**
	 * A camp row for the render tests, with $overrides applied.
	 *
	 * @param array $overrides
	 *
	 * @return array
	 */
	protected function camp_row( array $overrides = array() ) {
		return array_merge(
			array(
				'rollup_key'          => 'local-5-9',
				'mes_id'              => 0,
				'wordcamp_id'         => 9,
				'wordcamp_name'       => 'WordCamp Test',
				'event_date'          => '2025-05-01',
				'sponsor_name'        => 'Local Co',
				'tier'                => 'Gold',
				'spend_usd'           => 200.0,
				'has_invoice'         => true,
				'registered'          => 100,
				'attended'            => 60,
				'attendance_measured' => true,
			),
			$overrides
		);
	}

	/**
	 * An agreement with no events in the range shows its totals without an empty events table.
	 */
	public function test_render_leaves_out_the_events_table_without_events() {
		$agreements = array(
			7 => array(
				'sponsor_name' => 'Acme',
				'amount_usd'   => 900.0,
				'prorated'     => false,
			),
		);

		$html = $this->render( array(), $agreements );

		$this->assertStringContainsString( 'Total spend (USD)', $html );
		$this->assertStringNotContainsString( 'Event Date', $html );
	}

	/**
	 * A portfolio with events lists them.
	 */
	public function test_render_lists_the_events() {
		$html = $this->render( array( $this->camp_row() ), array() );

		$this->assertStringContainsString( 'Event Date', $html );
		$this->assertStringContainsString( 'WordCamp Test', $html );
	}

	/**
	 * When no event measured attendance, cost per checked-in attendee is a dash, with no note
	 * about the measured events' spend next to it.
	 */
	public function test_render_has_no_measured_spend_note_when_nothing_was_measured() {
		$row = $this->camp_row(
			array(
				'attended'            => 0,
				'attendance_measured' => false,
			)
		);

		$html = $this->render( array( $row ), array() );

		$this->assertStringContainsString( 'attendance not measured at', $html );
		$this->assertStringNotContainsString( 'spent at measured events', $html );
	}

	/**
	 * When only some events measured attendance, the note says how much of the spend the
	 * ratio uses.
	 */
	public function test_render_notes_the_measured_spend_when_some_events_were_measured() {
		$rows = array(
			$this->camp_row(
				array(
					'rollup_key'  => '7',
					'mes_id'      => 7,
					'wordcamp_id' => 1,
				)
			),
			$this->camp_row(
				array(
					'rollup_key'          => '7',
					'mes_id'              => 7,
					'wordcamp_id'         => 2,
					'attended'            => 0,
					'attendance_measured' => false,
				)
			),
		);

		$html = $this->render( $rows, array() );

		$this->assertMatchesRegularExpression( '/from the\s+200\.00\s+spent at measured events/', $html );
	}

	/**
	 * The methodology explains where agreement amounts come from.
	 */
	public function test_methodology_mentions_agreement_amounts() {
		$this->assertStringContainsString( 'Multi-Event Sponsor agreement whose dates overlap', Sponsor_ROI::$methodology );
	}
}
