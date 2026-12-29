<?php

defined( 'WPINC' ) || die();

require_once __DIR__ . '/trait-wordcamp-root-blog.php';

/**
 * Tests for when the sold and remaining stats are recounted.
 *
 * @covers CampTix_Plugin::queue_stats_recount
 * @covers CampTix_Plugin::recount_queued_stats
 */
class Test_CampTix_Stats extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * @var CampTix_Plugin
	 */
	protected static $camptix;

	/**
	 * Set up shared fixtures before any tests run.
	 *
	 * @param WP_UnitTest_Factory $factory Test factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::create_wordcamp_root_blog( $factory );

		self::$camptix = $GLOBALS['camptix'];
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Start with nothing queued by earlier tests.
	 */
	public function set_up() {
		parent::set_up();

		self::$camptix->load_options();
		$this->set_queue( array() );
	}

	/**
	 * Leave nothing queued for later tests.
	 */
	public function tear_down() {
		$this->set_queue( array() );

		parent::tear_down();

		self::$camptix->load_options();
	}

	/**
	 * Saving attendees doesn't recount until the request ends, and then does it once.
	 */
	public function test_saves_are_recounted_once_at_the_end() {
		$attendees = $this->create_attendees( $this->create_ticket( 10 ), 3 );
		self::$camptix->update_stats( array(
			'sold'      => 0,
			'remaining' => 0,
		) );

		$recounts = $this->count_recounts( function () use ( $attendees ) {
			foreach ( $attendees as $attendee_id ) {
				wp_update_post( array( 'ID' => $attendee_id ) );
				wp_update_post( array( 'ID' => $attendee_id ) );
			}
		} );

		$this->assertSame( 0, $recounts );
		$this->assertSame( 0, self::$camptix->get_stats( 'sold' ) );

		$this->assertSame( 1, $this->count_recounts( array( self::$camptix, 'recount_queued_stats' ) ) );
		$this->assertSame( 3, self::$camptix->get_stats( 'sold' ) );
		$this->assertSame( 7, self::$camptix->get_stats( 'remaining' ) );

		// Nothing is left to do.
		$this->assertSame( 0, $this->count_recounts( array( self::$camptix, 'recount_queued_stats' ) ) );
	}

	/**
	 * A draft holds a seat but isn't counted by transition_post_status(), so only the recount sees it.
	 */
	public function test_draft_seat_is_taken_off_remaining() {
		$attendees = $this->create_attendees( $this->create_ticket( 10 ), 2, 'draft' );
		wp_update_post( array( 'ID' => $attendees[0] ) );

		self::$camptix->recount_queued_stats();

		$this->assertSame( 0, self::$camptix->get_stats( 'sold' ) );
		$this->assertSame( 8, self::$camptix->get_stats( 'remaining' ) );
	}

	/**
	 * The recount is hooked to shutdown, after the add-ons that still save attendees there.
	 */
	public function test_recount_runs_after_other_shutdown_callbacks() {
		$this->assertGreaterThan( 10, has_action( 'shutdown', array( self::$camptix, 'recount_queued_stats' ) ) );
	}

	/**
	 * A job that keeps saving attendees recounts as it goes.
	 */
	public function test_long_job_recounts_as_it_goes() {
		$attendees = $this->create_attendees( $this->create_ticket( 10 ), 1 );
		self::$camptix->update_stats( 'sold', 0 );
		$this->set_queue( array( get_current_blog_id() => time() - CampTix_Plugin::STATS_RECOUNT_MAX_WAIT ) );

		wp_update_post( array( 'ID' => $attendees[0] ) );
		$this->assertSame( 1, self::$camptix->get_stats( 'sold' ) );

		// The next save waits again.
		self::$camptix->update_stats( 'sold', 0 );
		wp_update_post( array( 'ID' => $attendees[0] ) );
		$this->assertSame( 0, self::$camptix->get_stats( 'sold' ) );
	}

	/**
	 * Attendees saved on another site, as the Stripe webhook does, are recounted on that site.
	 */
	public function test_recount_runs_on_the_site_the_attendee_was_saved_on() {
		self::$camptix->update_stats( 'sold', 99 );
		$original_blog = get_current_blog_id();
		$other_blog    = self::factory()->blog->create();

		switch_to_blog( $other_blog );
		$options                         = self::$camptix->get_default_options();
		$options['reservations_enabled'] = true;
		update_option( 'camptix_options', $options );
		$ticket_id = $this->create_ticket( 10 );
		$reservation = array(
			'id'        => 'speakers',
			'token'     => 'speakertoken',
			'quantity'  => 4,
			'name'      => 'Speakers',
			'ticket_id' => $ticket_id,
		);
		add_post_meta( $ticket_id, 'tix_reservation', $reservation );
		$attendees = $this->create_attendees( $ticket_id, 2 );
		wp_update_post( array( 'ID' => $attendees[0] ) );
		restore_current_blog();

		self::$camptix->recount_queued_stats();

		$this->assertSame( $original_blog, get_current_blog_id() );
		$this->assertSame( 99, self::$camptix->get_stats( 'sold' ) );
		$this->assertFalse( (bool) self::$camptix->get_options()['reservations_enabled'] );

		// 10, less 2 sold, less the 4 that only the other site's options know to reserve.
		$stats = get_blog_option( $other_blog, 'camptix_stats' );
		$this->assertSame( 2, $stats['sold'] );
		$this->assertSame( 4, $stats['remaining'] );
	}

	/**
	 * The [camptix_stats] shortcode shows what this request has saved.
	 */
	public function test_shortcode_is_up_to_date() {
		$attendees = $this->create_attendees( $this->create_ticket( 10 ), 2, 'draft' );
		wp_update_post( array( 'ID' => $attendees[0] ) );

		$this->assertSame( '8', do_shortcode( '[camptix_stats stat="remaining"]' ) );
	}

	/**
	 * Create a ticket type.
	 *
	 * @param int $quantity Seats on sale.
	 * @return int Post ID.
	 */
	protected function create_ticket( $quantity ) {
		return self::factory()->post->create( array(
			'post_type'  => 'tix_ticket',
			'meta_input' => array( 'tix_quantity' => $quantity ),
		) );
	}

	/**
	 * Create attendees holding a ticket.
	 *
	 * @param int    $ticket_id Ticket post ID.
	 * @param int    $count     How many.
	 * @param string $status    Post status.
	 * @return int[] Post IDs.
	 */
	protected function create_attendees( $ticket_id, $count, $status = 'publish' ) {
		$attendee = array(
			'post_type'   => 'tix_attendee',
			'post_status' => $status,
			'meta_input'  => array( 'tix_ticket_id' => $ticket_id ),
		);

		return self::factory()->post->create_many( $count, $attendee );
	}

	/**
	 * Count the recounts a callback causes, by the attendee count each makes for the one ticket type.
	 *
	 * @param callable $callback What to run.
	 * @return int
	 */
	protected function count_recounts( $callback ) {
		$recounts = 0;
		$counter  = function ( $remaining ) use ( &$recounts ) {
			++$recounts;
			return $remaining;
		};

		add_filter( 'camptix_get_remaining_tickets', $counter );
		$callback();
		remove_filter( 'camptix_get_remaining_tickets', $counter );

		return $recounts;
	}

	/**
	 * Replace the plugin's recount queue.
	 *
	 * @param int[] $queue Blog ID => when the recount was queued.
	 */
	protected function set_queue( $queue ) {
		$property = new ReflectionProperty( CampTix_Plugin::class, 'stats_recount_queue' );
		$property->setValue( self::$camptix, $queue );
	}
}
