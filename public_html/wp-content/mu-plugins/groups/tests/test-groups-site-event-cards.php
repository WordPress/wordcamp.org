<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';
require_once __DIR__ . '/trait-groups-site-patterns.php';

/**
 * Regression coverage for the `groups-site` theme's shared event card.
 *
 * The front page and the events archive draw the same card, defined once in
 * `patterns/event-card.php` and pulled into both `core/post-template`s with a
 * `wp:pattern` reference. Nothing but those two pages renders it, and the
 * indirection costs a thumbnail cache core would otherwise prime — see
 * `WordCamp\Groups\Site\prime_event_card_thumbnails()` for why, and the
 * query-count test below for what keeps it in place.
 *
 * @group groups
 */
class Test_Groups_Site_Event_Cards extends Groups_TestCase {
	use Groups_Site_Patterns;


	const THEME_DIR = SUT_WP_CONTENT_DIR . 'themes/groups-site/';

	/**
	 * A card grid shaped exactly the way both templates shape theirs: a
	 * `core/post-template` whose only inner block is the shared pattern.
	 *
	 * The query itself is deliberately plainer than the archive's — no
	 * `gatherpress_event_query`, so GatherPress's upcoming/past SQL stays out
	 * of a test that is about thumbnails, and the loop returns whichever
	 * events the test created.
	 */
	const GRID = '<!-- wp:query {"query":{"postType":"gatherpress_event","perPage":12,"offset":0,"inherit":false},"className":"gatherpress-event-query"} -->
		<div class="wp-block-query gatherpress-event-query">
			<!-- wp:post-template {"layout":{"type":"grid","columnCount":3}} -->
				<!-- wp:pattern {"slug":"groups-site/event-card"} /-->
			<!-- /wp:post-template -->
		</div>
		<!-- /wp:query -->';

	/**
	 * The templates whose card grids share the pattern.
	 */
	const CARD_GRID_TEMPLATES = array( 'front-page.html', 'archive-gatherpress_event.html' );

	/**
	 * Load the theme's hooks and register its card pattern.
	 *
	 * `groups-site` isn't the active theme in this suite, so neither its
	 * `functions.php` nor its `patterns/` directory is picked up on its own.
	 * Both are what's under test here: the pattern draws the card, and
	 * `functions.php` supplies the thumbnail priming and the placeholder that
	 * stands in for a missing image.
	 *
	 * @param \WP_UnitTest_Factory $factory Shared fixture factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		require_once self::THEME_DIR . 'functions.php';

		ob_start();
		include self::THEME_DIR . 'patterns/event-card.php';
		$card_content = ob_get_clean();

		register_block_pattern(
			'groups-site/event-card',
			array(
				'title'   => 'Event card',
				'content' => $card_content,
			)
		);
	}

	/**
	 * Drops the pattern registered above so it can't leak into other classes.
	 */
	public static function wpTearDownAfterClass() {
		unregister_block_pattern( 'groups-site/event-card' );
		self::unregister_groups_site_patterns();

		parent::wpTearDownAfterClass();
	}

	/**
	 * Re-add the theme's hooks for every test: `WP_UnitTestCase` restores its
	 * per-process hook snapshot after each one, so what `wpSetUpBeforeClass()`
	 * registered is gone from the second test on.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter(
			'render_block_core/post-featured-image',
			'WordCamp\\Groups\\Site\\filter_event_card_featured_image',
			10,
			2
		);
		add_action( 'loop_start', 'WordCamp\\Groups\\Site\\prime_event_card_thumbnails' );
		add_action( 'begin_fetch_post_thumbnail_html', 'WordCamp\\Groups\\Site\\start_archive_event_card_image' );
		add_action( 'end_fetch_post_thumbnail_html', 'WordCamp\\Groups\\Site\\end_archive_event_card_image' );
	}

	/**
	 * Create a published event, optionally with a featured image.
	 *
	 * @param string $title      The event title.
	 * @param bool   $with_image Whether to attach a featured image.
	 *
	 * @return int The attachment ID, or 0 when the event has no image.
	 */
	private function create_event( string $title, bool $with_image ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_content' => 'An evening of talks, demos and questions about the web.',
			)
		);

		if ( ! $with_image ) {
			return 0;
		}

		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'event.jpg',
				'post_parent'    => $event_id,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $title . ' poster',
			)
		);

		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'width'  => 1200,
				'height' => 675,
				'file'   => 'event.jpg',
				'sizes'  => array(
					// Core only prints `srcset` and `sizes` with a second size to offer.
					'medium' => array(
						'file'      => 'event-300x169.jpg',
						'width'     => 300,
						'height'    => 169,
						'mime-type' => 'image/jpeg',
					),
				),
			)
		);

		set_post_thumbnail( $event_id, $attachment_id );

		return $attachment_id;
	}

	/**
	 * Every card image comes out of one batched fetch, not one lookup per
	 * card. Without the priming on `loop_start`, each card runs its own
	 * `SELECT ... WHERE ID = <attachment>` (plus a meta read behind it), so
	 * a full archive page of twelve cards adds two dozen queries.
	 */
	public function test_card_grid_does_not_look_up_thumbnails_card_by_card() {
		$attachment_ids = array();

		for ( $i = 1; $i <= 6; $i++ ) {
			$attachment_ids[] = $this->create_event( "Event {$i}", true );
		}

		// Creating the attachments left them all in the object cache, which
		// would hide the very lookups this test is counting.
		foreach ( $attachment_ids as $attachment_id ) {
			clean_post_cache( $attachment_id );
		}

		$statements = array();
		$logger     = static function ( $sql ) use ( &$statements ) {
			$statements[] = $sql;

			return $sql;
		};

		add_filter( 'query', $logger );
		$output = do_blocks( self::GRID );
		remove_filter( 'query', $logger );

		$this->assertSame(
			count( $attachment_ids ),
			substr_count( $output, 'wp-post-image' ),
			'Every card should have rendered its featured image.'
		);

		$looked_up_individually = array();

		foreach ( $attachment_ids as $attachment_id ) {
			foreach ( $statements as $sql ) {
				if ( preg_match( '/\bID\s*=\s*' . $attachment_id . '\b/', $sql ) ) {
					$looked_up_individually[] = $attachment_id;
					break;
				}
			}
		}

		$this->assertSame(
			array(),
			$looked_up_individually,
			'Card thumbnails were fetched one at a time; the loop_start priming is no longer reaching this query.'
		);
	}

	/**
	 * The archive grid renders from the main query, so core treats its first
	 * cards as the page's leading content: no lazy-loading for the images in
	 * the first viewport, and the first one fetched at high priority. It is
	 * the page's largest contentful paint. A grid on its own query would
	 * lazy-load every card.
	 */
	public function test_archive_grid_loads_its_first_card_images_eagerly() {
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_event( "Event {$i}", true );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a template file from disk.
		$markup = file_get_contents( self::THEME_DIR . 'templates/archive-gatherpress_event.html' );
		$grid   = $this->find_block( parse_blocks( $markup ), 'core/query' );

		$this->assertNotNull( $grid, 'archive-gatherpress_event.html no longer holds a core/query.' );
		$this->assertTrue( $grid['attrs']['query']['inherit'] ?? false, 'The archive grid no longer inherits the main query.' );

		/*
		 * The test events have no dates, so only the "All" view lists them.
		 * This bootstrap defines `WP_ADMIN`, and both the archive's main query
		 * and core's lazy-loading rules stand aside in the admin. `go_to()`
		 * clears `$current_screen`, so the front-end screen goes in from
		 * `parse_request`, inside it, ahead of the main query.
		 */
		$front = static function (): void {
			set_current_screen( 'front' );
		};

		add_action( 'parse_request', $front );
		$this->go_to( home_url( '/?post_type=gatherpress_event&event_time=all' ) );
		remove_action( 'parse_request', $front );

		// Both counters are per request in core, and earlier tests moved them.
		wp_increase_content_media_count( - wp_increase_content_media_count( 0 ) );
		wp_high_priority_element_flag( true );

		$output = render_block( $grid );

		$_GET = array();

		$processor = new \WP_HTML_Tag_Processor( $output );
		$images    = array();

		while ( $processor->next_tag( 'img' ) ) {
			$images[] = array(
				'loading'       => $processor->get_attribute( 'loading' ),
				'fetchpriority' => $processor->get_attribute( 'fetchpriority' ),
				'sizes'         => $processor->get_attribute( 'sizes' ),
			);
		}

		$grid_sizes = \WordCamp\Groups\Site\archive_event_card_image_sizes();

		$this->assertCount( 4, $images, 'Every card should have rendered its featured image.' );
		$this->assertNull( $images[0]['loading'], 'The first card image is lazy-loaded.' );
		$this->assertSame( 'high', $images[0]['fetchpriority'], 'The first card image is not fetched at high priority.' );
		$this->assertNull( $images[1]['loading'], 'The second card image is lazy-loaded.' );
		$this->assertSame( 'lazy', $images[3]['loading'], 'Card images past the first viewport should still be lazy-loaded.' );
		$this->assertSame( $grid_sizes, $images[0]['sizes'], 'An eager card image should describe the grid width, or it downloads a near full-size file.' );
		$this->assertSame( 'auto, ' . $grid_sizes, $images[3]['sizes'], 'A lazy card image should keep core\'s `auto` ahead of the grid width.' );
		$this->assertFalse( has_filter( 'wp_calculate_image_sizes', 'WordCamp\\Groups\\Site\\archive_event_card_image_sizes' ), 'The grid width should not reach images rendered after the cards.' );
	}

	/**
	 * The grid's width only applies on the archive. The same card sits in a
	 * narrower column on the front page.
	 */
	public function test_card_images_outside_the_archive_keep_cores_sizes() {
		$this->create_event( 'Group meetup', true );

		$processor = new \WP_HTML_Tag_Processor( do_blocks( self::GRID ) );

		$this->assertTrue( $processor->next_tag( 'img' ) );
		$this->assertStringNotContainsString(
			\WordCamp\Groups\Site\archive_event_card_image_sizes(),
			(string) $processor->get_attribute( 'sizes' )
		);
	}

	/**
	 * The card renders the event's featured image, with the image link kept
	 * out of the tab order and hidden from screen readers. It goes where the
	 * title link goes, and the image's alt text is the event title, so
	 * leaving it exposed announces every event twice.
	 */
	public function test_card_renders_the_featured_image() {
		$this->create_event( 'Winter Meetup', true );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'Winter Meetup', $output );
		$this->assertStringContainsString( 'wp-post-image', $output );
		$this->assertStringNotContainsString( 'groups-site-featured-placeholder', $output );

		$processor = new \WP_HTML_Tag_Processor( $output );

		$this->assertTrue(
			$processor->next_tag( array( 'class_name' => 'wp-block-post-featured-image' ) ),
			'The card has no featured-image block.'
		);
		$this->assertTrue( $processor->next_tag( 'a' ), 'The featured image is no longer a link.' );
		$this->assertSame( '-1', $processor->get_attribute( 'tabindex' ), 'The image link is back in the tab order.' );
		$this->assertSame( 'true', $processor->get_attribute( 'aria-hidden' ), 'The image link is exposed to screen readers again.' );
	}

	/**
	 * On an event page, only the event's own image loads right away. The
	 * single template renders inside the main loop, so core counted the
	 * "More events" cards at the bottom of the page among the first images
	 * on it and downloaded them alongside the event's image.
	 */
	public function test_event_page_lazy_loads_other_events_images() {
		$this->create_event( 'Other Meetup 1', true );
		$this->create_event( 'Other Meetup 2', true );

		$viewed_id = get_post( $this->create_event( 'Viewed Meetup', true ) )->post_parent;

		$this->assertSame(
			array( '/high', 'lazy/', 'lazy/' ),
			$this->render_event_page_images( $viewed_id ),
			'Only the event\'s own image should load right away; the "More events" cards should be lazy.'
		);
	}

	/**
	 * An event without an image of its own has no hero for core to give the
	 * high fetch priority to, so core gives it to the first "More events"
	 * card instead. That card is lazy, and an image can't be both.
	 */
	public function test_event_page_without_an_image_gives_no_card_high_priority() {
		$this->create_event( 'Other Meetup 1', true );
		$this->create_event( 'Other Meetup 2', true );

		$this->assertSame(
			array( 'lazy/', 'lazy/' ),
			$this->render_event_page_images( $this->create_event_post( 'Viewed Meetup' ) )
		);
	}

	/**
	 * Render an event page's own image and its "More events" grid, the way
	 * the single template does, and list each image's loading attributes.
	 *
	 * @param int $viewed_id The event whose page this is.
	 * @return string[] `loading/fetchpriority` for each image, in page order.
	 */
	private function render_event_page_images( int $viewed_id ): array {
		add_filter( 'query_loop_block_query_vars', 'WordCamp\\Groups\\Site\\exclude_current_event_from_query', 10, 2 );
		add_action( 'begin_fetch_post_thumbnail_html', 'WordCamp\\Groups\\Site\\start_other_event_thumbnail' );
		add_action( 'end_fetch_post_thumbnail_html', 'WordCamp\\Groups\\Site\\end_other_event_thumbnail' );

		// Core keeps its per-page image count and high-priority flag in
		// statics, so start this page from zero like a real request does.
		wp_increase_content_media_count( - wp_increase_content_media_count( 0 ) );
		wp_high_priority_element_flag( true );

		$this->go_to( home_url( "?p={$viewed_id}&post_type=gatherpress_event" ) );
		$this->assertTrue( is_singular( 'gatherpress_event' ) );

		// Core skips all of this in the admin, which the suite otherwise is.
		set_current_screen( 'front' );

		// A block theme renders the whole single template inside this loop.
		the_post();

		$hero = new \WP_Block(
			parse_blocks( '<!-- wp:post-featured-image /-->' )[0],
			array(
				'postId'   => $viewed_id,
				'postType' => 'gatherpress_event',
			)
		);
		$grid = str_replace( '"inherit":false', '"inherit":false,"groups_site_exclude_current":true', self::GRID );

		$images    = array();
		$processor = new \WP_HTML_Tag_Processor( $hero->render() . do_blocks( $grid ) );

		while ( $processor->next_tag( 'IMG' ) ) {
			$images[] = $processor->get_attribute( 'loading' ) . '/' . $processor->get_attribute( 'fetchpriority' );
		}

		return $images;
	}

	/**
	 * The "More events" cards on an event page get the same treatment as
	 * the archive's: the image link is hidden from screen readers and out of
	 * the tab order, and an image-less card gets the placeholder. The event's
	 * own image at the top of the page isn't a card, so an event with no
	 * image still gets no placeholder there.
	 */
	public function test_event_page_cards_get_the_card_image_treatment() {
		$this->create_event( 'Pictured Meetup', true );
		$this->create_event( 'Imageless Meetup', false );

		$viewed_id = $this->create_event_post( 'Viewed Meetup' );

		add_filter( 'query_loop_block_query_vars', 'WordCamp\\Groups\\Site\\exclude_current_event_from_query', 10, 2 );

		$this->go_to( home_url( "?p={$viewed_id}&post_type=gatherpress_event" ) );
		$this->assertTrue( is_singular( 'gatherpress_event' ) );

		// A block theme renders the whole single template inside this loop.
		the_post();

		$hero = new \WP_Block(
			parse_blocks( '<!-- wp:post-featured-image /-->' )[0],
			array(
				'postId'   => $viewed_id,
				'postType' => 'gatherpress_event',
			)
		);

		$this->assertSame( '', trim( $hero->render() ), "The event's own missing image gained a placeholder." );

		$grid = do_blocks( str_replace( '"inherit":false', '"inherit":false,"groups_site_exclude_current":true', self::GRID ) );

		$this->assertSame( 1, substr_count( $grid, 'groups-site-featured-placeholder' ), 'The image-less card has no placeholder.' );

		$processor = new \WP_HTML_Tag_Processor( $grid );
		$links     = 0;

		while ( $processor->next_tag( array( 'class_name' => 'wp-block-post-featured-image' ) ) ) {
			// The placeholder hides its wrapper; a real image hides its link.
			$wrapper_hidden = 'true' === $processor->get_attribute( 'aria-hidden' );

			$this->assertTrue( $processor->next_tag( 'a' ), 'A card image is no longer a link.' );
			$this->assertSame( '-1', $processor->get_attribute( 'tabindex' ), 'A card image link is in the tab order.' );
			$this->assertTrue(
				$wrapper_hidden || 'true' === $processor->get_attribute( 'aria-hidden' ),
				'A card image link is exposed to screen readers.'
			);
			++$links;
		}

		$this->assertSame( 2, $links, 'Both "More events" cards should have an image region.' );
	}

	/**
	 * An event with no image keeps the same 16:9 region so its neighbors in
	 * the grid row don't start their titles at a different height. Core
	 * renders the featured-image block as an empty string in that case, so
	 * the theme substitutes a decorative placeholder — flat blueberry-4 in
	 * the stylesheet, per docs/design/groups-site.md.
	 */
	public function test_card_falls_back_to_the_placeholder_without_an_image() {
		$this->create_event( 'Imageless Meetup', false );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'Imageless Meetup', $output );
		$this->assertStringContainsString( 'groups-site-featured-placeholder', $output );
		$this->assertStringContainsString( 'aria-hidden="true"', $output );
		$this->assertStringNotContainsString( 'wp-post-image', $output );
	}

	/**
	 * The placeholder links to its event, the way core links a real
	 * thumbnail. Without it the media region of an image-less card opened
	 * nothing while its neighbors' did (#2055).
	 *
	 * The link is decorative — it repeats the title link right below it — so
	 * it stays out of the tab order and inside the `aria-hidden` wrapper.
	 * `custom.css` also stretches the title link across the whole card, which
	 * is what actually receives the click; this anchor is what makes the
	 * markup say so. The stretch is hit-tested in
	 * `tests/e2e/event-card-clickability.spec.js`, which is the only place a
	 * layout regression can be caught.
	 */
	public function test_placeholder_links_to_its_event() {
		$this->create_event( 'Imageless Meetup', false );

		$event_ids = get_posts(
			array(
				'post_type' => 'gatherpress_event',
				'fields'    => 'ids',
			)
		);

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString(
			sprintf(
				'<div class="wp-block-post-featured-image groups-site-featured-placeholder" aria-hidden="true"><a tabindex="-1" href="%s"></a></div>',
				esc_url( get_permalink( $event_ids[0] ) )
			),
			$output,
			'The placeholder no longer carries a decorative, non-tabbable link to its event.'
		);
	}

	/**
	 * The card's date line carries the start time as well as the date, so a
	 * member can tell whether an event is viable without opening it (#2063).
	 *
	 * The format matches the one the "My upcoming events" cards already use
	 * (`inc/../src/blocks/my-events/render.php`) — the design guide calls
	 * that block the compact variant of this card and asks the two to share
	 * their date typography, and they disagreed until now.
	 *
	 * The time is the event's own, not the viewer's: rendering in the
	 * viewer's timezone is #2021's and its follow-up's scope.
	 */
	public function test_card_shows_the_start_time_beside_the_date() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Timed Meetup',
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => '2030-05-20 18:30:00',
				'datetime_end'   => '2030-05-20 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'Timed Meetup', $output );
		$this->assertStringContainsString(
			'May 20, 2030 · 6:30 PM',
			$output,
			"The card's date line no longer shows the event's start time."
		);
	}

	/**
	 * The card names the event's time zone, as the event page and the
	 * "My upcoming events" cards do, so the time isn't ambiguous for
	 * members in other countries (#2450).
	 */
	public function test_card_shows_the_event_time_zone() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Zoned Meetup',
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => '2030-05-20 18:30:00',
				'datetime_end'   => '2030-05-20 20:00:00',
				'timezone'       => 'Asia/Kolkata',
			)
		);

		$output = do_blocks( self::GRID );

		$this->assertMatchesRegularExpression( '/6:30 PM\s*(<[^>]+>\s*)*IST/', $output );
	}

	/**
	 * Both grids draw the one shared card — which is also the condition that
	 * makes the priming above necessary.
	 */
	public function test_both_card_grids_reference_the_shared_pattern() {
		foreach ( self::CARD_GRID_TEMPLATES as $template ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a template file from disk, as test-groups-site-event-info-card.php does.
			$markup = file_get_contents( self::THEME_DIR . 'templates/' . $template );

			$this->assertNotFalse( $markup, "Could not read {$template}." );

			// The front page's first loop is the "Next event" card's. The grids set their columns.
			$grids = array_filter(
				$this->flatten_blocks( parse_blocks( $markup ) ),
				static fn( array $block ): bool => 'core/post-template' === $block['blockName'] && isset( $block['attrs']['layout'] )
			);

			$this->assertCount( 1, $grids, "{$template} no longer holds one card grid." );

			$post_template = reset( $grids );
			$inner_names   = wp_list_pluck( $post_template['innerBlocks'], 'blockName' );

			$this->assertSame(
				array( 'core/pattern' ),
				$inner_names,
				"{$template}'s card is no longer the shared pattern alone."
			);
			$this->assertSame(
				'groups-site/event-card',
				$post_template['innerBlocks'][0]['attrs']['slug'],
				"{$template} references a different card pattern."
			);
		}
	}

	/**
	 * Each grid's cards sit under an `h2`, so their `h3` titles don't skip a
	 * level. The front page has its visible "Upcoming events" heading; the
	 * archive has only its `h1`, so it carries a visually hidden one.
	 */
	public function test_card_grids_sit_under_an_h2() {
		self::register_groups_site_patterns();

		foreach ( self::CARD_GRID_TEMPLATES as $template ) {
			$last_heading_level = null;

			foreach ( $this->flatten_blocks( $this->parse_groups_site_template( 'templates/' . $template ) ) as $block ) {
				if ( 'core/post-template' === $block['blockName'] ) {
					break;
				}

				if ( 'core/heading' === $block['blockName'] ) {
					$last_heading_level = $block['attrs']['level'] ?? 2;
				}
			}

			$this->assertSame( 2, $last_heading_level, "The cards in {$template} no longer follow an h2." );
		}
	}

	/**
	 * The card's title is its only heading. The venue name is a paragraph:
	 * as an `h4` it doubled the number of headings on a page of cards.
	 */
	public function test_card_venue_is_not_a_heading() {
		ob_start();
		include self::THEME_DIR . 'patterns/event-card.php';
		$blocks = $this->flatten_blocks( parse_blocks( ob_get_clean() ) );

		$venue = $this->find_block( $blocks, 'gatherpress/venue' );

		$this->assertNotNull( $venue, 'The card no longer shows its venue.' );

		$venue_title = $this->find_block( $venue['innerBlocks'], 'core/post-title' );

		$this->assertNotNull( $venue_title, "The card's venue no longer shows its name." );
		$this->assertSame( 0, $venue_title['attrs']['level'] ?? null, "The card's venue name is a heading again." );

		$titles = array_filter(
			$blocks,
			static function ( $block ) {
				return 'core/post-title' === $block['blockName'];
			}
		);

		$this->assertSame( 3, reset( $titles )['attrs']['level'] ?? null, "The card's title is no longer an h3." );
	}

	/**
	 * List a parsed block tree in document order, parents before children.
	 *
	 * @param array $blocks Parsed blocks to walk.
	 *
	 * @return array The blocks, flattened.
	 */
	private function flatten_blocks( array $blocks ): array {
		$flat = array();

		foreach ( $blocks as $block ) {
			$flat[] = $block;

			if ( ! empty( $block['innerBlocks'] ) ) {
				$flat = array_merge( $flat, $this->flatten_blocks( $block['innerBlocks'] ) );
			}
		}

		return $flat;
	}

	/**
	 * Create a published event post and return its post ID.
	 *
	 * @param string $title The event title.
	 * @return int The event post ID.
	 */
	private function create_event_post( string $title ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'gatherpress_event',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => 'An evening of talks, demos and questions about the web.',
			)
		);
	}

	/**
	 * Assign event venue terms (online sentinel and/or physical venue term).
	 *
	 * @param int  $event_id   Event post ID.
	 * @param bool $is_online  Whether event has the online-event term.
	 * @param bool $with_venue Whether event has a physical venue term.
	 */
	private function set_event_format_terms( int $event_id, bool $is_online, bool $with_venue ): void {
		if ( ! taxonomy_exists( '_gatherpress_venue' ) ) {
			register_taxonomy( '_gatherpress_venue', 'gatherpress_event' );
		}

		$term_ids = array();

		if ( $with_venue ) {
			$venue_term = term_exists( '_test-venue', '_gatherpress_venue' );
			if ( ! $venue_term ) {
				$venue_term = wp_insert_term( 'Test Venue', '_gatherpress_venue', array( 'slug' => '_test-venue' ) );
			}
			$term_ids[] = is_array( $venue_term ) ? (int) $venue_term['term_id'] : (int) $venue_term;
		}

		if ( $is_online ) {
			$online_term = term_exists( 'online-event', '_gatherpress_venue' );
			if ( ! $online_term ) {
				$online_term = wp_insert_term( 'Online event', '_gatherpress_venue', array( 'slug' => 'online-event' ) );
			}
			$term_ids[] = is_array( $online_term ) ? (int) $online_term['term_id'] : (int) $online_term;
		}

		wp_set_object_terms( $event_id, $term_ids, '_gatherpress_venue', false );
	}

	/**
	 * Test that event cards in the grid render the format badge correctly for in-person events.
	 */
	public function test_card_renders_event_format_badge_in_person() {
		$event_id = $this->create_event_post( 'In Person Card Event' );
		$this->set_event_format_terms( $event_id, false, true );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'is-format-in-person', $output );
		$this->assertStringContainsString( 'In person', $output );
	}

	/**
	 * An event with no venue and no online link has nowhere to go yet, so its
	 * card shows no format badge rather than "In person" (#2449).
	 */
	public function test_card_renders_no_format_badge_without_a_location() {
		$this->create_event_post( 'Location TBA Card Event' );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'Location TBA Card Event', $output );
		$this->assertStringNotContainsString( 'groups-site-event-format', $output );
		$this->assertStringNotContainsString( 'In person', $output );
	}

	/**
	 * An online link alone still makes the event online.
	 */
	public function test_card_renders_online_badge_for_a_link_without_a_venue() {
		$event_id = $this->create_event_post( 'Link Only Card Event' );
		update_post_meta( $event_id, 'gatherpress_online_event_link', 'https://meet.example.test/link-only' );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'is-format-online', $output );
	}

	/**
	 * Test that event cards in the grid render the format badge correctly for online events.
	 */
	public function test_card_renders_event_format_badge_online() {
		$event_id = $this->create_event_post( 'Online Card Event' );
		$this->set_event_format_terms( $event_id, true, false );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'is-format-online', $output );
		$this->assertStringContainsString( 'Online', $output );
	}

	/**
	 * Test that event cards in the grid render the format badge correctly for hybrid events.
	 */
	public function test_card_renders_event_format_badge_hybrid() {
		$event_id = $this->create_event_post( 'Hybrid Card Event' );
		$this->set_event_format_terms( $event_id, true, true );

		$output = do_blocks( self::GRID );

		$this->assertStringContainsString( 'is-format-hybrid', $output );
		$this->assertStringContainsString( 'Hybrid', $output );
	}

	/**
	 * Japanese titles on cards and heroes use phrase-boundary word breaking (#2258).
	 */
	public function test_japanese_titles_have_auto_phrase_word_break() {
		$css = file_get_contents( self::THEME_DIR . 'assets/css/custom.css' );

		$this->assertMatchesRegularExpression(
			'/:lang\(ja\)[^{]*\.wp-block-post-title[^{]*\{[^}]*word-break:\s*auto-phrase;[^}]*overflow-wrap:\s*anywhere;/',
			$css,
			'custom.css must set word-break: auto-phrase and overflow-wrap: anywhere under :lang(ja) for post titles.'
		);
	}


	/**
	 * Find the first block of a given name in a parsed block tree.
	 *
	 * @param array  $blocks Parsed blocks to walk.
	 * @param string $name   The block name to look for.
	 *
	 * @return array|null The block, or null when it isn't present.
	 */
	private function find_block( array $blocks, string $name ): ?array {
		foreach ( $blocks as $block ) {
			if ( $name === $block['blockName'] ) {
				return $block;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = $this->find_block( $block['innerBlocks'], $name );

				if ( null !== $found ) {
					return $found;
				}
			}
		}

		return null;
	}
}
