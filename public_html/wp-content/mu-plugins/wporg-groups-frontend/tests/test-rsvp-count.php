<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp\Rsvp;
use WP_Block_Type_Registry;

use function WordCamp\Groups\Frontend\RSVP_Count\count_responses;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * The event card's count has to be GatherPress's own, without its roster.
 *
 * @group groups
 */
class Test_Groups_RSVP_Count extends Groups_TestCase {

	const BLOCK = '<!-- wp:gatherpress/rsvp-count {"fontSize":"small","style":{"typography":{"fontWeight":"600"}},"singularLabel":"%d attendee","pluralLabel":"%d attendees"%s} /-->';

	/** @var int[] User IDs that RSVP'd, in order. */
	private array $user_ids = array();

	/**
	 * Fails when GatherPress's block starts using more of the roster than the
	 * counts, for every kind of viewer and every status it can show.
	 */
	public function test_block_matches_gatherpress_exactly() {
		$event_id = $this->create_event_with_mixed_rsvps();

		foreach ( $this->viewers() as $viewer => $user_id ) {
			wp_set_current_user( $user_id );

			foreach ( array( '', ',"status":"waiting_list"', ',"status":"not_attending"', ',"status":"nonsense"' ) as $status ) {
				$expected = $this->without_our_count( fn() => $this->render( $event_id, $status ) );

				$this->assertSame( $expected, $this->render( $event_id, $status ), "$viewer, status '$status'" );
			}

			// 2 members, one of them with 2 guests. The deleted and the unapproved don't count.
			$this->assertStringContainsString( '>4 attendees<', $this->render( $event_id ), $viewer );
		}
	}

	/**
	 * Building a roster looks up an avatar for everyone on it.
	 */
	public function test_block_does_not_build_the_roster() {
		$event_id = $this->create_event_with_mixed_rsvps();
		$avatars  = 0;
		$count    = static function ( $value ) use ( &$avatars ) {
			++$avatars;
			return $value;
		};
		add_filter( 'pre_get_avatar_data', $count );

		foreach ( $this->viewers() as $viewer => $user_id ) {
			wp_set_current_user( $user_id );
			$this->without_our_count( fn() => $this->render( $event_id ) );
			$this->assertGreaterThan( 0, $avatars, "The roster no longer looks up avatars, so this test proves nothing ($viewer)." );

			delete_transient( 'gatherpress_rsvp_' . $event_id );
			$avatars = 0;
			$this->render( $event_id );
			$this->assertSame( 0, $avatars, $viewer );
		}
	}

	/**
	 * Every status has GatherPress's count and the same RSVPs behind it.
	 */
	public function test_counts_match_gatherpress_responses() {
		$event_id = $this->create_event_with_mixed_rsvps();

		wp_set_current_user( 1 );
		$this->assert_same_responses( ( new Rsvp( $event_id ) )->responses(), count_responses( $event_id ) );

		$empty = $this->create_event();
		$this->assert_same_responses( ( new Rsvp( $empty ) )->responses(), count_responses( $empty ) );

		$this->assertNull( count_responses( 0 ) );
	}

	/**
	 * A count never outlives the RSVPs it was made from.
	 */
	public function test_count_follows_every_change() {
		$event_id = $this->create_event();
		$rsvp     = new Rsvp( $event_id );
		$first    = self::factory()->user->create();
		$second   = self::factory()->user->create();

		$this->assertSame( '', $this->render( $event_id ) );

		$rsvp->save( $first, 'attending' );
		$this->assertStringContainsString( '>1 attendee<', $this->render( $event_id ) );

		$rsvp->save( $second, 'attending' );
		$this->assertStringContainsString( '>2 attendees<', $this->render( $event_id ) );

		update_comment_meta( $rsvp->get( $second )['comment_id'], 'gatherpress_rsvp_guests', 3 );
		$this->assertStringContainsString( '>5 attendees<', $this->render( $event_id ) );

		$rsvp->save( $second, 'not_attending' );
		$this->assertStringContainsString( '>1 attendee<', $this->render( $event_id ) );

		wp_set_comment_status( $rsvp->get( $first )['comment_id'], 'hold' );
		$this->assertSame( '', $this->render( $event_id ) );
	}

	/**
	 * Not being asked for the roster mustn't show the count to anyone new.
	 */
	public function test_count_stays_hidden_from_who_cannot_see_the_event() {
		$draft     = $this->create_event_with_mixed_rsvps( array( 'post_status' => 'draft' ) );
		$protected = $this->create_event_with_mixed_rsvps( array( 'post_password' => 'secret' ) );

		foreach ( array( $draft, $protected ) as $event_id ) {
			foreach ( $this->viewers() as $viewer => $user_id ) {
				wp_set_current_user( $user_id );
				$output = $this->render( $event_id );

				$this->assertSame( $this->without_our_count( fn() => $this->render( $event_id ) ), $output, $viewer );
				$this->assertSame( 'admin' === $viewer, str_contains( $output, '4 attendees' ), $viewer );
			}
		}
	}

	/**
	 * RSVPs without an account count differently depending on who looks, so
	 * GatherPress gets to count those itself.
	 */
	public function test_events_with_rsvps_without_an_account_are_left_to_gatherpress() {
		$event_id = $this->create_event_with_mixed_rsvps();
		( new Rsvp( $event_id ) )->save( 'someone@example.org', 'attending' );

		$this->assertNull( count_responses( $event_id ) );

		foreach ( $this->viewers() as $viewer => $user_id ) {
			wp_set_current_user( $user_id );
			$output = $this->render( $event_id );

			// The new RSVP, and the one that was waiting: saving moves it up.
			$this->assertStringContainsString( '>6 attendees<', $output, $viewer );
			$this->assertSame( $this->without_our_count( fn() => $this->render( $event_id ) ), $output, $viewer );
		}
	}

	/**
	 * What the block was handed is gone once it has rendered.
	 */
	public function test_rendering_leaves_the_roster_and_capabilities_alone() {
		$event_id = $this->create_event_with_mixed_rsvps();

		wp_set_current_user( $this->viewers()['admin'] );
		$this->render( $event_id );
		$this->assertTrue( current_user_can( 'moderate_comments' ) );
		$this->assertArrayHasKey( 'name', ( new Rsvp( $event_id ) )->responses()['attending']['records'][0] );

		wp_set_current_user( 0 );
		$this->render( $event_id );
		$this->assertFalse( get_transient( 'gatherpress_rsvp_' . $event_id ) );
		$this->assertArrayHasKey( 'name', ( new Rsvp( $event_id ) )->responses()['attending']['records'][0] );
	}

	/**
	 * A past event counts check-ins once there are any, from the same RSVPs.
	 */
	public function test_past_event_counts_check_ins() {
		$event_id = $this->create_event_with_mixed_rsvps( array(), '-7 days' );
		$original = fn() => $this->without_our_count( fn() => $this->render( $event_id ) );

		$this->assertStringContainsString( 'attended<', $this->render( $event_id ) );
		$this->assertSame( $original(), $this->render( $event_id ) );

		$rsvp = ( new Rsvp( $event_id ) )->get( $this->user_ids[1] );
		\WordCamp\Groups\Frontend\Check_In\set_checked_in( get_comment( $rsvp['comment_id'] ), true );

		$this->assertStringContainsString( '1 attended<', $this->render( $event_id ) );
		$this->assertSame( $original(), $this->render( $event_id ) );
	}

	/**
	 * User IDs by the kind of viewer.
	 */
	private function viewers(): array {
		return array(
			'admin'      => self::factory()->user->create( array( 'role' => 'administrator' ) ),
			'subscriber' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			'logged out' => 0,
		);
	}

	/**
	 * Create an event without RSVPs.
	 *
	 * @param array  $args Post arguments.
	 * @param string $when When it starts.
	 */
	private function create_event( array $args = array(), string $when = '+7 days' ): int {
		$event_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
				),
				$args
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $when ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( "$when +2 hours" ) ),
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * Two attending (one with 2 guests), one waiting, two not attending, plus
	 * an unapproved RSVP and one whose account was deleted.
	 *
	 * @param array  $args Post arguments.
	 * @param string $when When it starts.
	 */
	private function create_event_with_mixed_rsvps( array $args = array(), string $when = '+7 days' ): int {
		$event_id = $this->create_event( $args, $when );
		$rsvp     = new Rsvp( $event_id );
		$statuses = array( 'attending', 'attending', 'waiting_list', 'not_attending', 'not_attending', 'attending', 'attending' );

		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );
		$this->user_ids = array();

		foreach ( $statuses as $index => $status ) {
			$user_id = self::factory()->user->create();

			$rsvp->save( $user_id, $status, 0, 0 === $index ? 2 : 0 );
			$this->user_ids[] = $user_id;
		}

		// GatherPress moves anyone waiting up while there is room.
		wp_set_object_terms( $rsvp->get( $this->user_ids[2] )['comment_id'], 'waiting_list', '_gatherpress_rsvp_status' );
		wp_spam_comment( $rsvp->get( $this->user_ids[5] )['comment_id'] );
		$this->delete_account( $this->user_ids[6] );
		delete_transient( 'gatherpress_rsvp_' . $event_id );

		return $event_id;
	}

	/**
	 * Delete an account for good. `wpmu_delete_user()` needs super admins,
	 * which the network these tests create doesn't have.
	 *
	 * @param int $user_id User ID.
	 */
	private function delete_account( int $user_id ): void {
		global $wpdb;

		$user = get_userdata( $user_id );
		$wpdb->delete( $wpdb->users, array( 'ID' => $user_id ) );
		clean_user_cache( $user );
	}

	/**
	 * Render the block for an event, as a card in a query loop does.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $attrs    More attributes, as JSON starting with a comma.
	 */
	private function render( int $event_id, string $attrs = '' ): string {
		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$output = do_blocks( str_replace( '%s', $attrs, self::BLOCK ) );

		wp_reset_postdata();

		return $output;
	}

	/**
	 * Run a callback with the block as GatherPress registered it, and with our
	 * filter reading GatherPress's responses.
	 *
	 * @param callable $callback What to run.
	 * @return mixed What it returned.
	 */
	private function without_our_count( callable $callback ) {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( 'gatherpress/rsvp-count' );
		$wrapped    = $block_type->render_callback;
		$ours       = 'WordCamp\Groups\Frontend\RSVP_Count\wrap_rsvp_count_block';
		// An RSVP query that finds nothing we know how to count leaves it all to GatherPress.
		$no_rows    = static fn( string $query ): string => str_contains( $query, 'AS provider_taxonomy' ) ? 'SELECT 1 LIMIT 0' : $query;

		$this->assertSame( 10, has_filter( 'register_block_type_args', $ours ) );
		$block_type->render_callback = ( new \ReflectionFunction( $wrapped ) )->getStaticVariables()['render'];
		add_filter( 'query', $no_rows );
		delete_transient( 'gatherpress_rsvp_' . get_the_ID() );
		wp_cache_set_last_changed( 'comment' );

		try {
			return $callback();
		} finally {
			remove_filter( 'query', $no_rows );
			wp_cache_set_last_changed( 'comment' );
			$block_type->render_callback = $wrapped;
		}
	}

	/**
	 * Compare counts, and which RSVPs with how many guests make them up.
	 *
	 * @param array      $expected GatherPress's responses.
	 * @param array|null $actual   Ours.
	 */
	private function assert_same_responses( array $expected, ?array $actual ): void {
		$this->assertNotNull( $actual );
		$this->assertSameSets( array_keys( $expected ), array_keys( $actual ) );

		foreach ( $expected as $status => $group ) {
			$this->assertSame( $group['count'], $actual[ $status ]['count'], $status );
			$this->assertEqualSets(
				array_column( $group['records'], 'guests', 'commentId' ),
				array_column( $actual[ $status ]['records'], 'guests', 'commentId' ),
				$status
			);
			$this->assertSameSets( array_column( $group['records'], 'commentId' ), array_column( $actual[ $status ]['records'], 'commentId' ), $status );
		}
	}
}
