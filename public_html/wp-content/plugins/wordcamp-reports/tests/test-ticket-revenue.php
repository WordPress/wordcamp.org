<?php
/**
 * Tests for the ticket details in the Ticket Revenue report.
 *
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use ReflectionMethod;
use WordCamp\Reports\Report\Ticket_Revenue;

defined( 'WPINC' ) || die();

/**
 * @group wordcamp-reports
 *
 * @covers \WordCamp\Reports\Report\Ticket_Revenue::get_ticket_details
 * @covers \WordCamp\Reports\Report\Ticket_Revenue::get_ticket_meta
 */
class Test_Ticket_Revenue extends WP_UnitTestCase {
	/**
	 * Call the report's `get_ticket_details()` for the current site.
	 *
	 * @param array $ticket_ids
	 *
	 * @return array
	 */
	protected function get_ticket_details( array $ticket_ids ) {
		$report = new Ticket_Revenue( '2019-01-01', '2019-01-31' );
		$method = new ReflectionMethod( $report, 'get_ticket_details' );

		return $method->invoke( $report, get_current_blog_id(), $ticket_ids );
	}

	/**
	 * Create a post with the given meta, to stand in for an attendee.
	 *
	 * The report only reads meta, and a real `tix_attendee` post would run CampTix's save hooks.
	 *
	 * @param array $meta
	 *
	 * @return int
	 */
	protected function create_attendee( array $meta = array() ) {
		return self::factory()->post->create( array( 'meta_input' => $meta ) );
	}

	/**
	 * Each ticket gets its own values, with defaults for whatever is missing.
	 */
	public function test_ticket_details_values_and_defaults() {
		update_option( 'camptix_options', array( 'currency' => 'EUR' ) );

		$paid = $this->create_attendee( array(
			'tix_payment_method'          => 'stripe',
			'tix_ticket_price'            => '40.50',
			'tix_ticket_discounted_price' => '30.25',
		) );

		$empty_method = $this->create_attendee( array(
			'tix_payment_method' => '',
			'tix_ticket_price'   => '',
		) );

		$no_meta = $this->create_attendee();

		$deleted = $this->create_attendee( array( 'tix_payment_method' => 'paypal' ) );
		wp_delete_post( $deleted, true );

		$details = $this->get_ticket_details( array( (string) $paid, (string) $empty_method, (string) $no_meta, (string) $deleted ) );
		$prefix  = get_current_blog_id() . '_';
		$default = array(
			'method'           => 'none',
			'currency'         => 'EUR',
			'full_price'       => 0.0,
			'discounted_price' => 0.0,
		);

		$this->assertSame(
			array(
				$prefix . $paid         => array(
					'method'           => 'stripe',
					'currency'         => 'EUR',
					'full_price'       => 40.5,
					'discounted_price' => 30.25,
				),
				$prefix . $empty_method => $default,
				$prefix . $no_meta      => $default,
				$prefix . $deleted      => $default,
			),
			$details
		);
	}

	/**
	 * When a meta key has several rows, the first one is used, the same as `get_post_meta()`.
	 */
	public function test_first_row_wins_for_duplicate_meta() {
		$ticket = $this->create_attendee( array(
			'tix_payment_method'          => 'paypal',
			'tix_ticket_price'            => '10',
			'tix_ticket_discounted_price' => '5',
		) );

		add_post_meta( $ticket, 'tix_payment_method', 'stripe' );
		add_post_meta( $ticket, 'tix_ticket_price', '99' );
		add_post_meta( $ticket, 'tix_ticket_discounted_price', '98' );

		$details = array_values( $this->get_ticket_details( array( $ticket ) ) )[0];

		$this->assertSame( get_post_meta( $ticket, 'tix_payment_method', true ), $details['method'] );
		$this->assertSame( 10.0, $details['full_price'] );
		$this->assertSame( 5.0, $details['discounted_price'] );
	}

	/**
	 * The number of queries depends on the number of batches, not on the number of tickets.
	 */
	public function test_tickets_are_queried_in_batches() {
		global $wpdb;

		$last_ticket = $this->create_attendee( array( 'tix_payment_method' => 'stripe' ) );

		// These don't need to exist, the report has to handle deleted attendees too.
		$ticket_ids   = range( $last_ticket + 1, $last_ticket + Ticket_Revenue::TICKET_BATCH_SIZE );
		$ticket_ids[] = $last_ticket;

		get_option( 'camptix_options' );
		$before  = $wpdb->num_queries;
		$details = $this->get_ticket_details( $ticket_ids );

		$this->assertSame( 2, $wpdb->num_queries - $before );
		$this->assertCount( Ticket_Revenue::TICKET_BATCH_SIZE + 1, $details );
		$this->assertSame( 'stripe', end( $details )['method'] );
	}

	/**
	 * Building the report leaves the site's post caches alone.
	 */
	public function test_post_caches_are_not_invalidated() {
		$ticket = $this->create_attendee();

		wp_cache_set_posts_last_changed();
		$last_changed = wp_cache_get_last_changed( 'posts' );

		$this->get_ticket_details( array( $ticket ) );

		$this->assertSame( $last_changed, wp_cache_get_last_changed( 'posts' ) );
	}
}
