<?php

namespace WordCamp\Groups\Tests;

use WordCamp\Groups\Frontend\Contact;
use WordCamp\Groups\Frontend\Contact\Admin;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Covers visitors contacting a group's organizers (#2660).
 *
 * @group groups
 */
class Test_Groups_Contact extends Groups_TestCase {

	const MESSAGE = array(
		'contact_name'    => 'Ada & Co',
		'contact_email'   => 'ada&co@example.test',
		'contact_message' => "Is parking free?\nI <3 WordPress & \"blocks\"",
	);

	/**
	 * Emails captured by the current test.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * Capture emails, and stand in for Akismet.
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'Akismet' ) ) {
			require_once __DIR__ . '/stub-akismet.php';
		}

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/**
	 * Clear what the form keeps for the rest of a request.
	 */
	protected function tearDown(): void {
		Contact\form_state(
			array(
				'values' => array(),
				'errors' => new \WP_Error(),
			)
		);

		parent::tearDown();
	}

	/**
	 * Keep an email instead of sending it.
	 */
	public function capture_mail( $short_circuit, $atts ) {
		$this->sent[] = $atts;

		return true;
	}

	/**
	 * Create a member with a role.
	 */
	private function create_member( string $role, string $name ): \WP_User {
		return self::factory()->user->create_and_get(
			array(
				'role'         => $role,
				'display_name' => $name,
			)
		);
	}

	/**
	 * Post the form on the Contact page.
	 *
	 * @return string Where the visitor was redirected, or the page's HTML if they weren't.
	 */
	private function post_form( array $fields = array() ): string {
		$page_id = Contact\create_page( 0 );
		$this->go_to( home_url( "?page_id=$page_id" ) );
		$_POST = wp_slash( array_merge( self::MESSAGE, $fields ) );

		$location = '';
		$redirect = static function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirected' );
		};

		add_filter( 'wp_redirect', $redirect );

		try {
			Contact\handle_form_submission();
		} catch ( \Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		remove_filter( 'wp_redirect', $redirect );

		return $location ?: do_blocks( get_post( $page_id )->post_content );
	}

	/**
	 * The saved messages in one of the message list's views.
	 *
	 * @return \WP_Post[]
	 */
	private function get_messages( string $view ): array {
		return get_posts( array_merge( array( 'post_type' => Contact\POST_TYPE ), Admin\get_views()[ $view ]['query'] ) );
	}

	/**
	 * Addresses the captured emails went to.
	 *
	 * @return string[]
	 */
	private function get_addressees(): array {
		$addresses = array_merge( ...array_column( $this->sent, 'to' ) );
		sort( $addresses );

		return $addresses;
	}

	/**
	 * A message is saved as typed, and emailed to the lead alone by default.
	 */
	public function test_message_is_saved_and_emailed_to_the_lead() {
		$lead = $this->create_member( 'lead_organizer', 'Lea Lead' );
		$this->create_member( 'editor', 'Omar Organizer' );

		$this->assertStringContainsString( Contact\SENT_ARG . '=1', $this->post_form() );

		$messages = $this->get_messages( 'inbox' );
		$this->assertCount( 1, $messages );
		$this->assertSame( array_values( self::MESSAGE ), array_values( Contact\get_message_fields( $messages[0] ) ) );

		$this->assertSame( array( $lead->user_email ), $this->get_addressees() );
		$this->assertStringStartsWith( self::MESSAGE['contact_message'], $this->sent[0]['message'] );
		$this->assertStringContainsString( Admin\get_url(), $this->sent[0]['message'] );
		$this->assertStringNotContainsString( 'Lea Lead', $this->sent[0]['message'] );
		$this->assertContains( 'Reply-To: ' . self::MESSAGE['contact_email'], $this->sent[0]['headers'] );
	}

	/**
	 * Chosen organizers each get their own email, until they step down. The
	 * lead's place goes to the new lead, and an empty list to the lead.
	 */
	public function test_chosen_organizers_get_the_email() {
		$lead   = $this->create_member( 'lead_organizer', 'Lea Lead' );
		$chosen = $this->create_member( 'editor', 'Omar Organizer' );
		$other  = $this->create_member( 'editor', 'Una Unchosen' );

		$this->assertTrue( Admin\save_settings( array( 'recipients' => array( (string) $lead->ID, (string) $chosen->ID ) ) ) );
		$this->post_form();

		$this->assertCount( 2, $this->sent );
		$this->assertEqualSets( array( $lead->user_email, $chosen->user_email ), $this->get_addressees() );
		$this->assertStringContainsString( 'Lea Lead, Omar Organizer', $this->sent[0]['message'] );

		$this->sent = array();
		$lead->set_role( 'editor' );
		$other->set_role( 'lead_organizer' );
		$chosen->set_role( 'subscriber' );
		$this->post_form();

		$this->assertSame( array( $other->user_email ), $this->get_addressees() );

		$this->sent = array();
		$this->assertTrue( Admin\save_settings( array( 'recipients' => array( (string) $lead->ID ) ) ) );
		$lead->set_role( 'subscriber' );
		$this->post_form();

		$this->assertSame( array( $other->user_email ), $this->get_addressees() );

		// Someone chosen before becoming the lead still gets the emails.
		$this->sent = array();
		$chosen->set_role( 'editor' );
		$lead->set_role( 'editor' );
		$this->assertTrue( Admin\save_settings( array( 'recipients' => array( (string) $lead->ID, (string) $chosen->ID ) ) ) );
		$other->set_role( 'editor' );
		$chosen->set_role( 'lead_organizer' );
		$this->post_form();

		$this->assertEqualSets( array( $lead->user_email, $chosen->user_email ), $this->get_addressees() );
	}

	/**
	 * A refused message isn't saved, and the form keeps what was typed.
	 */
	public function test_invalid_message_shows_the_form_again() {
		$html = $this->post_form( array( 'contact_email' => 'ada@' ) );

		$this->assertStringContainsString( 'id="wporg-group-contact-email-error"', $html );
		$this->assertStringContainsString( 'value="ada@"', $html );
		$this->assertStringContainsString( 'I &lt;3 WordPress &amp; &quot;blocks&quot;</textarea>', $html );
		$this->assertStringNotContainsString( 'wporg-group-contact-name-error', $html );
		$this->assertSame( array(), $this->get_messages( 'inbox' ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * A refused message is shown again as typed, brackets and punctuation included.
	 */
	public function test_refused_message_is_shown_as_typed() {
		$typed = array(
			'name'    => 'Ada Wordpress [note]she/her[/note]',
			'email'   => '[note]ada[/note]@',
			'message' => "Is [note]parking[/note] free?\nSee [1] & <b>[/note] -- a 2x4 room... for Wordpress",
		);

		add_shortcode( 'note', static fn( $atts, $content ) => "<p>$content</p>" );
		$this->post_form( array_combine( array( 'contact_name', 'contact_email', 'contact_message' ), $typed ) );
		$html = apply_filters( 'the_content', get_queried_object()->post_content );
		remove_shortcode( 'note' );

		$shown = array();
		$tags  = new \WP_HTML_Tag_Processor( $html );

		while ( $tags->next_tag() ) {
			$field = str_replace( 'contact_', '', (string) $tags->get_attribute( 'name' ) );

			if ( isset( $typed[ $field ] ) ) {
				$shown[ $field ] = 'TEXTAREA' === $tags->get_tag() ? $tags->get_modifiable_text() : $tags->get_attribute( 'value' );
			}
		}

		$this->assertSame( $typed, $shown );
		$this->assertStringNotContainsString( '[note]', $html );
	}

	/**
	 * Spam is kept for organizers to check, without an email.
	 */
	public function test_spam_is_saved_without_an_email() {
		$this->create_member( 'lead_organizer', 'Lea Lead' );
		wp_clear_scheduled_hook( 'wp_scheduled_delete' );

		$this->assertStringContainsString( Contact\SENT_ARG . '=1', $this->post_form( array( 'contact_message' => 'akismet-guaranteed-spam' ) ) );

		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), $this->get_messages( 'inbox' ) );
		$this->assertSame( array(), $this->get_messages( 'trash' ) );

		$spam = $this->get_messages( 'spam' );
		$this->assertCount( 1, $spam );
		$this->assertNotFalse( wp_next_scheduled( 'wp_scheduled_delete' ) );

		$this->assertTrue( Admin\apply_action( 'restore', $spam[0]->ID ) );
		$this->assertCount( 1, $this->get_messages( 'inbox' ) );
		$this->assertSame( array(), $this->get_messages( 'spam' ) );
	}

	/**
	 * One network address can't keep sending messages.
	 */
	public function test_repeated_messages_are_throttled() {
		$this->create_member( 'lead_organizer', 'Lea Lead' );

		for ( $i = 0; $i < 8; $i++ ) {
			$this->assertStringContainsString( Contact\SENT_ARG . '=1', $this->post_form() );
		}

		$this->assertStringContainsString( 'Too many messages', $this->post_form() );
		$this->assertCount( 8, $this->sent );
	}

	/**
	 * Every organizer can read a message, and nobody below that can, even its sender.
	 */
	public function test_only_organizers_can_open_messages() {
		$this->create_member( 'lead_organizer', 'Lea Lead' );
		$sender = $this->create_member( 'author', 'Ed Event-Organizer' );
		wp_set_current_user( $sender->ID );
		$this->post_form();

		$message_id = $this->get_messages( 'inbox' )[0]->ID;

		$this->assertFalse( user_can( $sender->ID, 'edit_post', $message_id ) );
		$this->assertFalse( user_can( $sender->ID, 'delete_post', $message_id ) );
		$this->assertFalse( user_can( $sender->ID, Admin\CAPABILITY ) );
		$this->assertTrue( user_can( $this->create_member( 'editor', 'Omar Organizer' )->ID, 'edit_post', $message_id ) );
		$this->assertFalse( is_post_publicly_viewable( $message_id ) );
	}

	/**
	 * Saved links show on the home page card and the Contact page. A bad one is refused.
	 */
	public function test_links_show_on_the_home_page_and_contact_page() {
		$card = '<!-- wp:wporg/group-contact {"variant":"card"} /-->';

		$this->assertSame( '', trim( do_blocks( $card ) ) );
		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/group-contact {"variant":"links"} /-->' ) ) );

		$bad = array(
			'label' => 'Slack',
			'url'   => 'htps//example.org',
		);
		$this->assertWPError( Admin\save_settings( array( 'links' => array( $bad ) ) ) );

		$good = array(
			'label' => 'Slack',
			'url'   => 'https://example.slack.com/',
		);
		$this->assertTrue(
			Admin\save_settings(
				array(
					'links' => array(
						$good,
						array(
							'label' => '',
							'url'   => '',
						),
					),
				)
			)
		);
		$this->assertSame( array( $good ), Contact\get_links() );

		$page = get_post( Contact\create_page( 0 ) );
		$this->assertStringContainsString( 'href="https://example.slack.com/"', do_blocks( $page->post_content ) );

		$html = do_blocks( $card );
		$this->assertStringContainsString( 'href="https://example.slack.com/"', $html );
		$this->assertStringContainsString( esc_url( get_permalink( $page ) ), $html );
		$this->assertStringNotContainsString( '<form', $html );
	}
}
