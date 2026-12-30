<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Email;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp\Rsvp;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Event_Directions\append_to_venue_block;
use function WordCamp\Groups\Frontend\Event_Directions\get_event_directions;
use function WordCamp\Groups\Frontend\Event_Directions\sanitize;
use function WordCamp\Groups\Frontend\Event_Directions\set_event_directions;
use function WordCamp\Groups\Frontend\REST\create_event;
use function WordCamp\Groups\Frontend\REST\get_event_form_data;
use function WordCamp\Groups\Frontend\REST\save_draft;
use function WordCamp\Groups\Frontend\REST\update_event;

use const WordCamp\Groups\Frontend\Event_Directions\MAX_LENGTH;
use const WordCamp\Groups\Frontend\Event_Directions\META_KEY;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 *
 * Covers the "How to find us" note under an event's venue (#2505): saved from
 * the event form, shown under the venue on the event page, and in the emails
 * attendees get.
 */
class Test_Groups_Event_Directions extends Groups_TestCase {

	/**
	 * A note with a line break, as an organizer would type it.
	 */
	const NOTE = "Enter by Gate 3 & take the lift to floor 2.\nCall Ana at the door: 555 0100.";

	/**
	 * An organizer, who may create and publish events on this group.
	 *
	 * @var int
	 */
	private $editor_id;

	/**
	 * Mail captured during the current test, via `pre_wp_mail`.
	 *
	 * @var array[]
	 */
	private $sent_mail = array();

	/**
	 * Creates the organizer each test acts as, and captures mail.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->sent_mail = array();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Removes the mail capture and the confirmation hook a test may have added.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		remove_action( 'set_object_terms', 'WordCamp\Groups\Frontend\RSVP_Confirmation\send_confirmation', 10 );

		parent::tearDown();
	}

	/**
	 * Record mail instead of sending it.
	 *
	 * @param null|bool $short_circuit Whether to short-circuit `wp_mail()`.
	 * @param array     $atts          `wp_mail()` arguments.
	 * @return bool
	 */
	public function capture_mail( $short_circuit, $atts ) {
		$this->sent_mail[] = $atts;

		return true;
	}

	/**
	 * A minimal valid set of event params, at a new venue.
	 */
	private function base_event_params(): array {
		return array(
			'title'             => 'Directions Event',
			'date'              => current_datetime()->modify( '+1 week' )->format( 'Y-m-d' ),
			'time_start'        => '18:00',
			'time_end'          => '20:00',
			'new_venue_name'    => 'Campus Hall ' . uniqid(),
			'new_venue_address' => '1 University Road, Testville',
		);
	}

	/**
	 * A request run through the route's own schema, so `sanitize_callback`
	 * applies the way it does in a real request.
	 *
	 * @param array  $params Body params.
	 * @param string $route  Route.
	 */
	private function event_request( array $params, string $route = '/wporg-groups/v1/event' ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );
		$request->set_attributes( array( 'args' => \WordCamp\Groups\Frontend\REST\event_args_schema() ) );
		$request->sanitize_params();

		return $request;
	}

	/**
	 * Create a published event through the form's route, as the organizer.
	 *
	 * @param array $params Params to add to or override the defaults with.
	 */
	private function create_event( array $params = array() ): int {
		wp_set_current_user( $this->editor_id );

		$response = create_event( $this->event_request( array_merge( $this->base_event_params(), $params ) ) );

		$this->assertNotWPError( $response );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Render the venue block's filter for an event, as its own page would.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $page_id  Event whose page it renders on. Defaults to the event itself.
	 */
	private function render_venue( int $event_id, int $page_id = 0 ): string {
		$this->go_to( home_url( '?p=' . ( $page_id ? $page_id : $event_id ) . '&post_type=gatherpress_event' ) );

		$block = new \WP_Block(
			array(
				'blockName'    => 'gatherpress/venue',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array( 'postId' => $event_id )
		);

		$this->assertSame( $event_id, $block->context['postId'] ?? 0, 'The venue block should take the event from its context.' );

		return append_to_venue_block( '<div class="wp-block-gatherpress-venue">Campus Hall</div>', array(), $block );
	}

	/**
	 * The note keeps its line breaks and loses its markup.
	 */
	public function test_sanitize_keeps_plain_text_and_line_breaks() {
		$this->assertSame( "Gate 3\nFloor 2", sanitize( "  Gate 3\r\nFloor 2  " ) );
		$this->assertSame( "Gate 3\n\nFloor 2", sanitize( "Gate 3\n\n\n\n\nFloor 2" ) );
		$this->assertSame( 'Room bold', sanitize( 'Room <b>bold</b><script>alert(1)</script>' ) );
		$this->assertSame( 'Hall < 100 seats & a café', sanitize( 'Hall < 100 seats & a café' ) );
		$this->assertSame( '', sanitize( array( 'Gate 3' ) ) );
	}

	/**
	 * Only real tags go: text in angle brackets is kept, and nothing is
	 * decoded, so running it again changes nothing.
	 */
	public function test_sanitize_keeps_text_in_angle_brackets() {
		$notes = array(
			'Parking <2h free, >2h paid',
			'Call Ana <ana@example.org> at the door',
			'Press &lt;Enter&gt; on the keypad',
			'Use the N\\S stairwell',
		);

		foreach ( $notes as $note ) {
			$this->assertSame( $note, sanitize( $note ) );
			$this->assertSame( sanitize( $note ), sanitize( sanitize( $note ) ) );
		}
	}

	/**
	 * A backslash survives the save.
	 */
	public function test_note_keeps_backslashes() {
		$event_id = self::factory()->post->create( array( 'post_type' => 'gatherpress_event' ) );

		set_event_directions( $event_id, 'Use the N\\S stairwell, room 4\\5' );

		$this->assertSame( 'Use the N\\S stairwell, room 4\\5', get_event_directions( $event_id ) );
	}

	/**
	 * A note longer than the cap is cut, by characters rather than bytes.
	 */
	public function test_sanitize_caps_the_length() {
		$long = str_repeat( 'é', MAX_LENGTH + 50 );

		$this->assertSame( MAX_LENGTH, mb_strlen( sanitize( $long ) ) );
	}

	/**
	 * The form saves the note, sanitized, on create.
	 */
	public function test_create_saves_the_note() {
		$event_id = $this->create_event( array( 'directions' => "<em>Gate 3</em>\r\nFloor 2" ) );

		$this->assertSame( "Gate 3\nFloor 2", get_post_meta( $event_id, META_KEY, true ) );
	}

	/**
	 * An update without the field leaves the note alone, and an empty one
	 * clears it.
	 */
	public function test_update_keeps_or_clears_the_note() {
		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );
		$venue_id = \WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id( $event_id );
		$params   = array_merge(
			$this->base_event_params(),
			array(
				'id'       => $event_id,
				'venue_id' => $venue_id,
			)
		);
		unset( $params['new_venue_name'], $params['new_venue_address'] );

		$this->assertNotWPError( update_event( $this->event_request( $params, "/wporg-groups/v1/event/{$event_id}" ) ) );
		$this->assertSame( self::NOTE, get_event_directions( $event_id ) );

		$this->assertNotWPError( update_event( $this->event_request( $params + array( 'directions' => '' ), "/wporg-groups/v1/event/{$event_id}" ) ) );
		$this->assertSame( '', get_event_directions( $event_id ) );
		$this->assertFalse( metadata_exists( 'post', $event_id, META_KEY ) );
	}

	/**
	 * A draft saves the note too.
	 */
	public function test_draft_saves_the_note() {
		wp_set_current_user( $this->editor_id );

		$response = save_draft(
			$this->event_request(
				array(
					'title'      => 'Draft',
					'directions' => 'Side door',
				),
				'/wporg-groups/v1/draft'
			)
		);

		$this->assertSame( 'Side door', get_event_directions( (int) $response->get_data()['id'] ) );
	}

	/**
	 * The form reads the note back when editing, and carries it into a copy
	 * along with the venue it describes.
	 */
	public function test_form_data_returns_the_note() {
		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );
		$this->assertSame( self::NOTE, get_event_form_data( $request )->get_data()['fields']['directions'] );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'template_id', $event_id );
		$request->set_param( 'copy', 1 );
		$this->assertSame( self::NOTE, get_event_form_data( $request )->get_data()['fields']['directions'] );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$this->assertSame( '', get_event_form_data( $request )->get_data()['fields']['directions'] );
	}

	/**
	 * The note shows under the venue on the event page, escaped, with its
	 * line breaks.
	 */
	public function test_note_renders_under_the_venue() {
		$event_id = $this->create_event( array( 'directions' => "<b>Gate 3</b> & lift\nFloor 2 \"B\"" ) );
		wp_set_current_user( 0 );

		$output = $this->render_venue( $event_id );

		$this->assertStringStartsWith( '<div class="wp-block-gatherpress-venue">Campus Hall</div>', $output );
		$this->assertStringContainsString( 'How to find us', $output );
		$this->assertStringContainsString( 'Gate 3 &amp; lift<br>' . "\n" . 'Floor 2 &quot;B&quot;', $output );
		$this->assertStringNotContainsString( '<b>', $output );
	}

	/**
	 * A password-protected event keeps the note behind its password, along
	 * with the venue.
	 */
	public function test_note_is_hidden_behind_the_password() {
		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );
		wp_update_post(
			array(
				'ID'            => $event_id,
				'post_password' => 'secret-pass',
			)
		);
		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( 'Gate 3', $this->render_venue( $event_id ) );

		// And when the gate has already blanked the venue, nothing is stranded.
		$this->assertSame( '', append_to_venue_block( '' ) );
	}

	/**
	 * Nothing to find for an event without a venue post, and nothing on
	 * another event's card on this one's page.
	 */
	public function test_note_needs_a_venue_and_the_viewed_event() {
		$online_id = $this->create_event(
			array(
				'directions'        => 'Online only',
				'new_venue_name'    => '',
				'new_venue_address' => '',
				'is_online'         => true,
				'online_event_link' => 'https://example.org/call',
			)
		);
		$this->assertSame( 'Online only', get_event_directions( $online_id ) );
		$this->assertStringNotContainsString( 'Online only', $this->render_venue( $online_id ) );

		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );
		$this->assertStringContainsString( 'Gate 3', $this->render_venue( $event_id ) );
		$this->assertStringNotContainsString( 'Gate 3', $this->render_venue( $event_id, $online_id ) );
	}

	/**
	 * An attendee who signs up for an event and RSVPs as attending.
	 *
	 * @param int $event_id Event post ID.
	 * @return int User ID.
	 */
	private function add_attendee( int $event_id ): int {
		$user_id = self::factory()->user->create();
		add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );
		update_user_meta( $user_id, 'gatherpress_event_reminders_opt_in', '1' );
		update_user_meta( $user_id, 'gatherpress_event_updates_opt_in', '1' );
		wp_set_current_user( $user_id );

		( new Rsvp( $event_id ) )->save( $user_id, 'attending' );

		return $user_id;
	}

	/**
	 * The mail that reached one user.
	 *
	 * @param int $user_id User ID.
	 */
	private function mail_to( int $user_id ): array {
		$email = get_userdata( $user_id )->user_email;

		foreach ( $this->sent_mail as $atts ) {
			if ( str_contains( implode( ',', (array) $atts['to'] ), $email ) ) {
				return $atts;
			}
		}

		$this->fail( 'The user did not get an email.' );
	}

	/**
	 * The RSVP confirmation carries the note under the venue, as plain text.
	 */
	public function test_confirmation_email_includes_the_note() {
		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );

		add_action( 'set_object_terms', 'WordCamp\Groups\Frontend\RSVP_Confirmation\send_confirmation', 10, 6 );
		$user_id = $this->add_attendee( $event_id );

		$message = $this->mail_to( $user_id )['message'];

		$this->assertStringContainsString( "How to find us:\n" . self::NOTE . "\n", $message );
		$this->assertStringNotContainsString( '&amp;', $message );
	}

	/**
	 * The confirmation for an event without a note has no empty heading.
	 */
	public function test_confirmation_email_without_a_note() {
		$event_id = $this->create_event();

		add_action( 'set_object_terms', 'WordCamp\Groups\Frontend\RSVP_Confirmation\send_confirmation', 10, 6 );
		$user_id = $this->add_attendee( $event_id );

		$this->assertStringNotContainsString( 'How to find us', $this->mail_to( $user_id )['message'] );
	}

	/**
	 * Run the first batch of a queued GatherPress email here instead of on cron.
	 *
	 * @param string $type    Mail type.
	 * @param array  $payload Payload it was queued with.
	 */
	private function run_mail_job( string $type, array $payload ): void {
		// Only this job's mail, not the RSVP confirmation before it.
		$this->sent_mail = array();

		add_filter( 'gatherpress_email_recipient_consent', '__return_true', PHP_INT_MAX );

		try {
			Mailer::get_instance()->process_job( $type, $payload );
		} finally {
			remove_filter( 'gatherpress_email_recipient_consent', '__return_true', PHP_INT_MAX );
		}
	}

	/**
	 * GatherPress's reminder carries the note right under the venue line.
	 */
	public function test_reminder_email_includes_the_note() {
		$event_id = $this->create_event( array( 'directions' => "Gate 3 & lift\nFloor 2" ) );
		$user_id  = $this->add_attendee( $event_id );
		$start    = (string) get_post_meta( $event_id, Scheduler::START_META_KEY, true );

		$this->assertNotSame( '', $start );

		$this->run_mail_job(
			Email::REMINDER_TYPE,
			array(
				'post_id' => $event_id,
				'start'   => $start,
			)
		);

		$message = $this->mail_to( $user_id )['message'];

		$this->assertMatchesRegularExpression(
			'#<!-- Venue -->\s*<p\b[^>]*>.*?Campus Hall.*?</p>\s*<p style="text-align: center;"><strong>How to find us:</strong><br>Gate 3 &amp; lift<br>\s*Floor 2</p>#s',
			$message,
			'The note should follow the venue line; check the marker in GatherPress\'s event-email.php.'
		);
		$this->assertStringContainsString( 'View or change your attendance', $message );
	}

	/**
	 * The waiting list promotion email says "attending", not "RSVP".
	 */
	public function test_promotion_email_does_not_say_rsvp() {
		$event_id = $this->create_event();
		$user_id  = $this->add_attendee( $event_id );
		$comments = get_comments(
			array(
				'post_id' => $event_id,
				'user_id' => $user_id,
				'type'    => Rsvp::COMMENT_TYPE,
				'fields'  => 'ids',
			)
		);

		$this->run_mail_job(
			Email::PROMOTION_TYPE,
			array(
				'post_id'    => $event_id,
				'comment_id' => (int) $comments[0],
			)
		);

		$mail = $this->mail_to( $user_id );

		$this->assertStringContainsString( 'You are now attending', $mail['subject'] );
		$this->assertStringContainsString( 'you are now attending', $mail['message'] );
		$this->assertStringNotContainsString( 'RSVP', wp_strip_all_tags( $mail['subject'] . $mail['message'] ) );
	}

	/**
	 * An update an organizer sends to every member does not carry the note:
	 * it goes to members who never RSVP'd.
	 */
	public function test_member_update_email_leaves_the_note_out() {
		$event_id = $this->create_event( array( 'directions' => self::NOTE ) );
		$user_id  = $this->add_attendee( $event_id );

		$this->run_mail_job(
			Email::EVENT_TYPE,
			array(
				'post_id' => $event_id,
				'send'    => array(
					'all'           => true,
					'attending'     => false,
					'waiting_list'  => false,
					'not_attending' => false,
				),
				'message' => 'Hello',
				'subject' => '',
			)
		);

		$message = $this->mail_to( $user_id )['message'];

		$this->assertStringContainsString( '<!-- Venue -->', $message );
		$this->assertStringNotContainsString( 'How to find us', $message );
	}
}
