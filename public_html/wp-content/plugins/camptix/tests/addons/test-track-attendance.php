<?php
defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/trait-wordcamp-root-blog.php';

/**
 * @covers CampTix_Track_Attendance
 */
class Test_Camptix_Track_Attendance_Addon extends \WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * The Notify screen offers attendance as a segment field.
	 *
	 * @covers CampTix_Track_Attendance::add_notify_segment_field
	 */
	public function test_notify_segment_fields_include_attended() {
		$fields = apply_filters( 'camptix_notify_segment_fields', array() );
		$fields = array_column( $fields, null, 'option_value' );

		$this->assertArrayHasKey( 'attended', $fields );
		$this->assertSame( array( 'yes', 'no' ), wp_list_pluck( $fields['attended']['values'], 'value' ) );
	}

	/**
	 * "Yes" matches the attendees marked as attended, and "No" matches everyone else.
	 *
	 * @covers CampTix_Track_Attendance::filter_notify_segment_query
	 */
	public function test_notify_attended_segments() {
		$ids = $this->create_segment_attendees();

		$this->assertSame(
			array( 'attended' ),
			$this->get_segment_shapes( 'and', array( $this->segment_condition( 'attended', 'yes' ) ), $ids )
		);

		$this->assertSame(
			array( 'never_marked', 'unmarked', 'zero' ),
			$this->get_segment_shapes( 'and', array( $this->segment_condition( 'attended', 'no' ) ), $ids )
		);
	}

	/**
	 * "Is not" turns the chosen value around.
	 *
	 * @covers CampTix_Track_Attendance::filter_notify_segment_query
	 */
	public function test_notify_attended_segment_is_not() {
		$ids = $this->create_segment_attendees();

		$this->assertSame(
			array( 'never_marked', 'unmarked', 'zero' ),
			$this->get_segment_shapes( 'and', array( $this->segment_condition( 'attended', 'yes', 'is not' ) ), $ids )
		);
	}

	/**
	 * Attendance combines with the other segment fields, with both "all of" and "any of".
	 *
	 * @covers CampTix_Plugin::get_segment
	 */
	public function test_notify_attended_segment_with_ticket() {
		$ids    = $this->create_segment_attendees();
		$ticket = self::factory()->post->create( array( 'post_type' => 'tix_ticket' ) );

		update_post_meta( $ids['attended'], 'tix_ticket_id', $ticket );
		update_post_meta( $ids['never_marked'], 'tix_ticket_id', $ticket );

		$conditions = array(
			$this->segment_condition( 'attended', 'no' ),
			$this->segment_condition( 'ticket', (string) $ticket ),
		);

		$this->assertSame( array( 'never_marked' ), $this->get_segment_shapes( 'and', $conditions, $ids ) );
		$this->assertSame(
			array( 'attended', 'never_marked', 'unmarked', 'zero' ),
			$this->get_segment_shapes( 'or', $conditions, $ids )
		);
	}

	/**
	 * Create one attendee of each attendance shape.
	 *
	 * @return int[] Attendee IDs, keyed by shape.
	 */
	protected function create_segment_attendees() {
		$ids = array();

		foreach ( array( 'attended', 'never_marked', 'unmarked', 'zero' ) as $shape ) {
			$ids[ $shape ] = self::factory()->post->create( array(
				'post_type'   => 'tix_attendee',
				'post_status' => 'publish',
			) );
			update_post_meta( $ids[ $shape ], 'tix_email', "$shape@example.org" );
		}

		// Stored the way the attendee screen and the Attendance UI store it.
		update_post_meta( $ids['attended'], 'tix_attended', true );

		// Marked as attended, then unticked: the meta is deleted.
		update_post_meta( $ids['unmarked'], 'tix_attended', true );
		delete_post_meta( $ids['unmarked'], 'tix_attended' );

		update_post_meta( $ids['zero'], 'tix_attended', '0' );

		return $ids;
	}

	/**
	 * Build a segment condition, as posted by the Notify form.
	 *
	 * @param string $field The segment field.
	 * @param string $value The chosen value.
	 * @param string $op    The operator.
	 *
	 * @return array
	 */
	protected function segment_condition( $field, $value, $op = 'is' ) {
		return array(
			'field' => $field,
			'op'    => $op,
			'value' => $value,
		);
	}

	/**
	 * Run a Notify segment and name the attendees it matched.
	 *
	 * @param string $relation   'and' or 'or'.
	 * @param array  $conditions Segment conditions, as posted by the Notify form.
	 * @param int[]  $ids        Attendee IDs, keyed by shape.
	 *
	 * @return string[] The matched shapes, sorted.
	 */
	protected function get_segment_shapes( $relation, $conditions, $ids ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$shapes = array_keys( array_intersect( $ids, $camptix->get_segment( $relation, $conditions ) ) );
		sort( $shapes );

		return $shapes;
	}
}
