<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use function WordCamp\Groups\Frontend\Event_Flyer\get_short_url;
use function WordCamp\Groups\Frontend\Event_Share\describe_event_preview;
use function WordCamp\Groups\Frontend\Event_Share\get_share_links;
use function WordCamp\Groups\Frontend\Event_Share\get_share_text;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Sharing an event (#2504): the share links and the link preview they show.
 *
 * @group groups
 */
class Test_Event_Share extends Groups_TestCase {

	/**
	 * PHP_SELF as the suite left it, restored after each test.
	 *
	 * @var string|null
	 */
	private $php_self;

	/**
	 * Pretty permalinks, so `go_to()` an event's permalink lands on the event.
	 */
	protected function setUp(): void {
		parent::setUp();

		// Another suite's bootstrap leaves PHP_SELF on a wp-admin URL, and
		// WP::parse_request() drops every permalink query var for admin
		// requests, so no pretty URL would route. Look like the front end.
		$this->php_self      = $_SERVER['PHP_SELF'] ?? null;
		$_SERVER['PHP_SELF'] = '/index.php';

		$this->set_permalink_structure( '/%postname%/' );

		update_option( 'blogname', 'WordPress Share Test' );
	}

	/**
	 * Restores PHP_SELF.
	 */
	protected function tearDown(): void {
		$_SERVER['PHP_SELF'] = $this->php_self;

		parent::tearDown();
	}

	/**
	 * A published event on 2026-12-10, 18:00 to 20:00 UTC.
	 *
	 * @param array $args Post fields to override.
	 */
	private function create_event( array $args = array() ): int {
		$event_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => Event::POST_TYPE,
					'post_status'  => 'publish',
					'post_title'   => 'Share Test Meetup',
					'post_excerpt' => '',
					'post_content' => '<!-- wp:paragraph --><p>Talks &amp; pizza.</p><!-- /wp:paragraph -->',
				),
				$args
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => '2026-12-10 18:00:00',
				'datetime_end'   => '2026-12-10 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * The query args of one of the share links.
	 *
	 * @param string $url Share link.
	 */
	private function query_args( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );

		return $args;
	}

	/**
	 * Attach a venue to an event, the way GatherPress links them: a shadow
	 * term in `_gatherpress_venue` named after the venue's slug.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $name     Venue name.
	 * @param string $password Venue password, if any.
	 */
	private function attach_venue( int $event_id, string $name, string $password = '' ): void {
		$venue_id = self::factory()->post->create(
			array(
				'post_type'     => 'gatherpress_venue',
				'post_status'   => 'publish',
				'post_title'    => $name,
				'post_name'     => sanitize_title( $name ),
				'post_password' => $password,
			)
		);

		$slug = '_' . get_post_field( 'post_name', $venue_id );
		$term = get_term_by( 'slug', $slug, '_gatherpress_venue' );

		if ( ! $term ) {
			$inserted = wp_insert_term( $name, '_gatherpress_venue', array( 'slug' => $slug ) );
			$term     = get_term( $inserted['term_id'], '_gatherpress_venue' );
		}

		wp_set_object_terms( $event_id, array( (int) $term->term_id ), '_gatherpress_venue', false );
	}

	/**
	 * The preview description for an event, as its page would print it.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function preview_for( int $event_id ): string {
		$this->go_to( get_permalink( $event_id ) );

		return describe_event_preview( array( 'og:description' => '' ) )['og:description'];
	}

	/**
	 * The share message is the title then the date, as the event page shows it.
	 */
	public function test_share_text_has_the_title_and_date() {
		$event_id = $this->create_event();
		$when     = ( new Event( $event_id ) )->get_display_datetime();

		$this->assertSame( 'Share Test Meetup, ' . $when, get_share_text( $event_id ) );
		$this->assertStringContainsString( '2026', $when );
	}

	/**
	 * Entities in a title are written as characters, since every place the
	 * message goes escapes it again.
	 */
	public function test_share_text_decodes_the_title() {
		$event_id = $this->create_event( array( 'post_title' => 'Q&A night' ) );

		$this->assertStringStartsWith( 'WordPress Share Test: Q&A night, ', get_share_text( $event_id ) );
	}

	/**
	 * A title that doesn't say which group meets is led by the group's name.
	 */
	public function test_share_text_adds_the_group_name() {
		$event_id = $this->create_event( array( 'post_title' => 'Monthly Meetup #12' ) );
		$when     = ( new Event( $event_id ) )->get_display_datetime();

		$this->assertSame( 'WordPress Share Test: Monthly Meetup #12, ' . $when, get_share_text( $event_id ) );
	}

	/**
	 * A title that already names the group, in any case and with or without
	 * "WordPress", is left as it is.
	 *
	 * @dataProvider data_titles_naming_the_group
	 *
	 * @param string $title Event title.
	 */
	public function test_share_text_keeps_a_title_naming_the_group( string $title ) {
		$event_id = $this->create_event( array( 'post_title' => $title ) );

		$this->assertStringStartsWith( $title . ', ', get_share_text( $event_id ) );
	}

	/**
	 * Titles that already name the group.
	 */
	public function data_titles_naming_the_group(): array {
		return array(
			'full name'          => array( 'WordPress Share Test Meetup' ),
			'without WordPress'  => array( 'Share Test: Block themes' ),
			'different case'     => array( 'SHARE TEST social' ),
		);
	}

	/**
	 * A group name with an apostrophe matches the title as it was typed,
	 * not as WordPress curls it for display.
	 */
	public function test_share_text_matches_a_name_with_an_apostrophe() {
		update_option( 'blogname', "WordPress Coeur d'Alene" );
		$event_id = $this->create_event( array( 'post_title' => "Coeur d'Alene WordPress Meetup" ) );

		$this->assertStringStartsWith( "Coeur d'Alene WordPress Meetup, ", get_share_text( $event_id ) );
	}

	/**
	 * A protected event's title isn't prefixed with "Protected: " once its
	 * password has been entered.
	 */
	public function test_share_text_has_no_protected_prefix() {
		$event_id = $this->create_event(
			array(
				'post_title'    => 'Share Test Meetup',
				'post_password' => 'secret-pass',
			)
		);

		// WordPress adds the prefix only outside wp-admin.
		set_current_screen( 'front' );
		$this->assertStringStartsWith( 'Protected: ', get_the_title( $event_id ) );

		$this->assertStringStartsWith( 'Share Test Meetup, ', get_share_text( $event_id ) );
	}

	/**
	 * An event without a date yet is shared by title alone, not with
	 * GatherPress's placeholder dash.
	 */
	public function test_share_text_without_a_date_is_the_title() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Date to be announced',
			)
		);

		$this->assertSame( 'WordPress Share Test: Date to be announced', get_share_text( $event_id ) );
	}

	/**
	 * WhatsApp and X get the message with the short link; LinkedIn, which
	 * only takes a URL, gets the permalink.
	 */
	public function test_share_links_carry_the_message_and_link() {
		$event_id = $this->create_event();
		$links    = get_share_links( $event_id );
		$text     = get_share_text( $event_id );

		$this->assertSame( array( 'whatsapp', 'linkedin', 'x' ), array_keys( $links ) );

		$this->assertStringStartsWith( 'https://wa.me/?', $links['whatsapp']['url'] );
		$this->assertSame( $text . ' ' . get_short_url( $event_id ), $this->query_args( $links['whatsapp']['url'] )['text'] );

		$this->assertStringStartsWith( 'https://www.linkedin.com/sharing/share-offsite/?', $links['linkedin']['url'] );
		$this->assertSame( get_permalink( $event_id ), $this->query_args( $links['linkedin']['url'] )['url'] );

		$this->assertStringStartsWith( 'https://x.com/intent/post?', $links['x']['url'] );
		$this->assertSame( $text, $this->query_args( $links['x']['url'] )['text'] );
		$this->assertSame( get_short_url( $event_id ), $this->query_args( $links['x']['url'] )['url'] );
	}

	/**
	 * The links survive `esc_url()` whole, so the block prints what was built.
	 */
	public function test_share_links_survive_escaping() {
		$event_id = $this->create_event( array( 'post_title' => 'Q&A night: "WordPress" + you' ) );

		foreach ( get_share_links( $event_id ) as $link ) {
			$this->assertSame( $link['url'], html_entity_decode( esc_url( $link['url'] ), ENT_QUOTES, 'UTF-8' ) );
		}
	}

	/**
	 * The block lists the three networks, opening in a new tab, with the
	 * share sheet button hidden until its script finds a share sheet.
	 */
	public function test_block_renders_the_links() {
		$event_id = $this->create_event();

		$this->go_to( get_permalink( $event_id ) );
		$output = do_blocks( '<!-- wp:wporg/event-share /-->' );

		$this->assertSame( 3, substr_count( $output, 'class="wporg-event-share__link ' ) );
		$this->assertSame( 3, substr_count( $output, 'target="_blank" rel="noopener noreferrer"' ) );
		$this->assertStringContainsString( 'aria-label="Share on WhatsApp (opens in a new tab)"', $output );
		$this->assertMatchesRegularExpression( '/<button[^>]*class="wporg-event-share__more"[^>]*\bhidden\b/s', $output );
		$this->assertStringContainsString( 'data-url="' . esc_url( get_short_url( $event_id ) ) . '"', $output );
	}

	/**
	 * A password-protected event's date isn't offered for sharing.
	 */
	public function test_no_share_links_behind_the_password_gate() {
		$event_id = $this->create_event( array( 'post_password' => 'secret-pass' ) );

		$this->go_to( get_permalink( $event_id ) );

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/event-share /-->' ) ) );
	}

	/**
	 * On an event page the preview says when first, then the start of the
	 * description as plain text.
	 */
	public function test_preview_description_leads_with_the_date() {
		$event_id = $this->create_event();
		$when     = ( new Event( $event_id ) )->get_display_datetime();

		$this->go_to( get_permalink( $event_id ) );
		$tags = describe_event_preview(
			array(
				'og:description'      => 'Talks &amp;#821',
				'twitter:description' => 'Talks &amp;#821',
			)
		);

		$this->assertSame( $when . '. Talks & pizza.', $tags['og:description'] );
		$this->assertSame( $tags['og:description'], $tags['twitter:description'] );
	}

	/**
	 * A long description is cut at a word, and no tag or entity is left in it.
	 */
	public function test_preview_description_is_cut_at_a_word() {
		$event_id = $this->create_event(
			array(
				'post_content' => '<p>' . str_repeat( 'Networking &#8211; talks ', 40 ) . '</p>',
			)
		);

		$this->go_to( get_permalink( $event_id ) );
		$description = describe_event_preview( array( 'og:description' => '' ) )['og:description'];

		$this->assertStringEndsWith( '…', $description );
		$this->assertStringNotContainsString( '&', $description );
		$this->assertStringNotContainsString( '<', $description );
		$this->assertStringContainsString( 'Networking – talks', $description );
	}

	/**
	 * The venue's name follows the date.
	 */
	public function test_preview_names_the_venue() {
		$event_id = $this->create_event();
		$this->attach_venue( $event_id, 'Salty Spaces' );

		$this->assertStringContainsString( ' · Salty Spaces. Talks & pizza.', $this->preview_for( $event_id ) );
	}

	/**
	 * A venue with its own password stays out of the preview, as it does on the page.
	 */
	public function test_preview_leaves_out_a_protected_venue() {
		$event_id = $this->create_event();
		$this->attach_venue( $event_id, 'Secret Loft', 'venue-pass' );

		$description = $this->preview_for( $event_id );

		$this->assertStringNotContainsString( 'Secret Loft', $description );
		$this->assertStringEndsWith( '. Talks & pizza.', $description );
	}

	/**
	 * The excerpt, when there is one, is the summary.
	 */
	public function test_preview_uses_the_excerpt() {
		$event_id = $this->create_event( array( 'post_excerpt' => 'Our year-end social.' ) );

		$this->assertStringEndsWith( '. Our year-end social.', $this->preview_for( $event_id ) );
	}

	/**
	 * An event edited in wp-admin carries GatherPress's own blocks; their
	 * interface text stays out, and a line break still separates words.
	 */
	public function test_preview_skips_interface_text_and_keeps_line_breaks() {
		$event_id = $this->create_event(
			array(
				'post_content' => '<!-- wp:gatherpress/add-to-calendar --><div class="wp-block-gatherpress-add-to-calendar"><p>Add to calendar</p><a href="#">Google Calendar</a></div><!-- /wp:gatherpress/add-to-calendar -->'
					. '<!-- wp:paragraph --><p>Short intro.<br>What to bring</p><!-- /wp:paragraph -->'
					. '<!-- wp:gatherpress/rsvp --><div class="wp-block-gatherpress-rsvp"><p>Login Required</p></div><!-- /wp:gatherpress/rsvp -->',
			)
		);

		$description = $this->preview_for( $event_id );

		$this->assertStringEndsWith( '. Short intro. What to bring', $description );
		$this->assertStringNotContainsString( 'Add to calendar', $description );
		$this->assertStringNotContainsString( 'Login Required', $description );
	}

	/**
	 * Text written without spaces is still cut to the preview's length.
	 */
	public function test_preview_caps_text_without_spaces() {
		$event_id = $this->create_event(
			array(
				'post_content' => '<!-- wp:paragraph --><p>' . str_repeat( 'ワードプレスの勉強会です。', 60 ) . '</p><!-- /wp:paragraph -->',
			)
		);

		$description = $this->preview_for( $event_id );

		$this->assertLessThanOrEqual( 200, mb_strlen( $description ) );
		$this->assertStringEndsWith( '…', $description );
	}

	/**
	 * Without a Twitter description of its own, none is added.
	 */
	public function test_preview_adds_no_twitter_description() {
		$event_id = $this->create_event();

		$this->go_to( get_permalink( $event_id ) );

		$this->assertArrayNotHasKey( 'twitter:description', describe_event_preview( array( 'og:description' => '' ) ) );
	}

	/**
	 * A password-protected event keeps Jetpack's description.
	 */
	public function test_preview_leaves_a_protected_event_alone() {
		$event_id = $this->create_event( array( 'post_password' => 'secret-pass' ) );

		$this->go_to( get_permalink( $event_id ) );

		$this->assertSame( array( 'og:description' => 'Protected' ), describe_event_preview( array( 'og:description' => 'Protected' ) ) );
	}

	/**
	 * Pages other than an event's keep Jetpack's description.
	 */
	public function test_preview_leaves_other_pages_alone() {
		$post_id = self::factory()->post->create( array( 'post_content' => 'A news post.' ) );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame( array( 'og:description' => 'News' ), describe_event_preview( array( 'og:description' => 'News' ) ) );
	}

	/**
	 * The filter is hooked after the WordCamp Jetpack tweaks.
	 */
	public function test_preview_filter_is_hooked() {
		$this->assertSame( 20, has_filter( 'jetpack_open_graph_tags', 'WordCamp\Groups\Frontend\Event_Share\describe_event_preview' ) );
	}
}
