<?php
/**
 * Groups Site theme functions.
 *
 * Default theme for individual WordPress Group sites on events.wordpress.org.
 * Designed to pair with the GatherPress plugin (events, RSVPs, venues).
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Theme support.
 */
function setup() {
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'editor-styles' );
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'automatic-feed-links' );

	// The front page shows the logo beside the group's name, so it's decorative
	// there: `unlink-homepage-logo` gives it an empty alt, and screen readers
	// don't hear the name twice.
	add_theme_support(
		'custom-logo',
		array(
			'flex-width'           => true,
			'flex-height'          => true,
			'unlink-homepage-logo' => true,
		)
	);
}
add_action( 'after_setup_theme', __NAMESPACE__ . '\setup' );

/**
 * Enqueue theme stylesheets.
 *
 * Loads the theme's own CSS on top of the parent (`wporg-parent-2021`) sheet
 * and the wporg global font stack, mirroring the pattern in
 * `wporg-events-2023`.
 */
function enqueue_assets() {
	wp_enqueue_style(
		'groups-site-custom',
		get_theme_file_uri( 'assets/css/custom.css' ),
		array_filter( array(
			wp_style_is( 'wporg-parent-2021-style', 'registered' ) ? 'wporg-parent-2021-style' : '',
			wp_style_is( 'wporg-global-fonts', 'registered' ) ? 'wporg-global-fonts' : '',
		) ),
		filemtime( get_theme_file_path( 'assets/css/custom.css' ) )
	);

	wp_enqueue_style(
		'groups-site-responsive',
		get_theme_file_uri( 'assets/css/responsive.css' ),
		array( 'groups-site-custom' ),
		filemtime( get_theme_file_path( 'assets/css/responsive.css' ) )
	);

	if ( is_post_type_archive( 'gatherpress_event' ) ) {
		wp_enqueue_script(
			'groups-site-events-search',
			get_theme_file_uri( 'assets/js/events-search.js' ),
			array(),
			filemtime( get_theme_file_path( 'assets/js/events-search.js' ) ),
			true
		);
	}

	if ( is_front_page() || is_post_type_archive( 'gatherpress_event' ) ) {
		wp_enqueue_script(
			'groups-site-calendar-subscribe',
			get_theme_file_uri( 'assets/js/calendar-subscribe.js' ),
			array(),
			filemtime( get_theme_file_path( 'assets/js/calendar-subscribe.js' ) ),
			true
		);
	}

	if ( is_singular( 'gatherpress_event' ) ) {
		wp_enqueue_script(
			'groups-site-online-event-link',
			get_theme_file_uri( 'assets/js/online-event-link.js' ),
			array(),
			filemtime( get_theme_file_path( 'assets/js/online-event-link.js' ) ),
			true
		);
	}
}

add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets' );
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\enqueue_assets' );

/**
 * Keep Jetpack's sharing styles off the members page, which never shows the buttons.
 *
 * @param bool $enqueue
 * @return bool
 */
function skip_sharing_assets_on_members_page( $enqueue ) {
	return is_page( 'members' ) ? false : $enqueue;
}
add_filter( 'sharing_enqueue_scripts', __NAMESPACE__ . '\skip_sharing_assets_on_members_page' );

/**
 * The current page's description: a public post's own words, the group's tagline otherwise.
 */
function get_meta_description(): string {
	$text = '';
	$post = is_singular() && ! is_front_page() ? get_queried_object() : null;

	if (
		$post instanceof \WP_Post &&
		! post_password_required( $post ) &&
		function_exists( '\WordCamp\Groups\Events_Feed\get_description' )
	) {
		$text = \WordCamp\Groups\Events_Feed\get_description( $post );
	}

	if ( '' === $text ) {
		$text = get_bloginfo( 'description', 'display' );
	}

	// Escaped first, or trimming strips a tag written out as text: "the <button> element".
	return wp_trim_words( esc_html( $text ), 30, '&hellip;' );
}

/**
 * Print the page's meta description.
 */
function print_meta_description(): void {
	if ( is_404() ) {
		return;
	}

	$description = get_meta_description();

	if ( '' !== $description ) {
		printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
	}
}
add_action( 'wp_head', __NAMESPACE__ . '\print_meta_description', 1 );

/**
 * Give the post editor canvas a side gutter. See #1967.
 *
 * Not `styles.spacing.padding` in `theme.json`: root padding also hits
 * `.wp-site-blocks`, stacking with the gutter the templates already set.
 *
 * @param array                    $settings Block editor settings.
 * @param \WP_Block_Editor_Context $context  Editor context.
 */
function add_post_editor_canvas_gutter( $settings, $context ) {
	// Post editor only. The site editor draws the template's own gutter.
	if ( empty( $context->post ) ) {
		return $settings;
	}

	// The title is a sibling of the block canvas, not a block in it, so it
	// needs its own padding or it hangs off the left of the body text.
	$settings['styles'][] = array(
		'css' => '.is-root-container,
			.editor-visual-editor__post-title-wrapper {
				padding-left: var(--wp--preset--spacing--edge-space);
				padding-right: var(--wp--preset--spacing--edge-space);
			}',
	);

	return $settings;
}
add_filter( 'block_editor_settings_all', __NAMESPACE__ . '\add_post_editor_canvas_gutter', 10, 2 );

/**
 * Adjust the featured image inside event card grids.
 *
 * Two changes, applied to every event card grid: the archive, the front page
 * and an event page's "More events from this group". On an event page only
 * the event's own image, the page's hero, is left alone. It isn't a card,
 * has no link, and shouldn't gain a placeholder when the event has no image.
 *
 *   - Take the image link out of the tab order and hide it from screen
 *     readers. It goes to the same place as the title link, and its image's
 *     alt text is the event title, so without this a screen reader announced
 *     every event twice and keyboard users tabbed through each card twice.
 *     The title link keeps the card reachable.
 *   - Substitute a placeholder when the event has no thumbnail. Core renders
 *     the block as an empty string in that case, so one image-less event in a
 *     row of three used to start its date where its neighbours started their
 *     image — the cards shared a grid row but no baseline. The placeholder
 *     holds the same 16:9 region; `custom.css` fills it with flat
 *     Blueberry 4 rather than invented artwork. It carries the same link
 *     core gives a real thumbnail, so the region opens the event whether or
 *     not the event has an image. The link is decorative — it duplicates the
 *     title link, so it stays out of the tab order and inside the
 *     `aria-hidden` wrapper rather than announcing itself twice.
 *
 * @param string $content The rendered featured-image block.
 * @param array  $block   The parsed block, including its context.
 */
function filter_event_card_featured_image( string $content, array $block ): string {
	$post_type = $block['context']['postType'] ?? get_post_type();
	$post_id   = (int) ( $block['context']['postId'] ?? get_the_ID() );

	if ( 'gatherpress_event' !== $post_type ) {
		return $content;
	}

	if ( is_singular( 'gatherpress_event' ) && get_queried_object_id() === $post_id ) {
		return $content;
	}

	if ( '' === trim( $content ) ) {
		$permalink = get_permalink( $post_id );

		return sprintf(
			'<div class="wp-block-post-featured-image groups-site-featured-placeholder" aria-hidden="true">%s</div>',
			$permalink ? sprintf( '<a tabindex="-1" href="%s"></a>', esc_url( $permalink ) ) : ''
		);
	}

	$processor = new \WP_HTML_Tag_Processor( $content );

	if ( $processor->next_tag( 'a' ) ) {
		$processor->set_attribute( 'tabindex', '-1' );
		$processor->set_attribute( 'aria-hidden', 'true' );
	}

	return $processor->get_updated_html();
}
add_filter( 'render_block_core/post-featured-image', __NAMESPACE__ . '\filter_event_card_featured_image', 10, 2 );

/**
 * Tell the browser how wide the events archive's card images really are.
 *
 * Core's default `sizes` says the image fills the viewport. Core only makes up
 * for that with `auto` on lazy images, and the archive's first cards aren't
 * lazy, so desktop browsers would download a near full-size file for each one.
 * Core fires these hooks around each featured image, so the filter only applies
 * to event card images on the archive. The front page's cards are narrower.
 *
 * @param int $post_id The post whose featured image is being rendered.
 */
function start_archive_event_card_image( $post_id ): void {
	if ( ( is_post_type_archive( 'gatherpress_event' ) || is_attended_events() ) && 'gatherpress_event' === get_post_type( $post_id ) ) {
		add_filter( 'wp_calculate_image_sizes', __NAMESPACE__ . '\archive_event_card_image_sizes' );
	}
}
add_action( 'begin_fetch_post_thumbnail_html', __NAMESPACE__ . '\start_archive_event_card_image' );

/**
 * Remove the filter `start_archive_event_card_image()` added.
 */
function end_archive_event_card_image(): void {
	remove_filter( 'wp_calculate_image_sizes', __NAMESPACE__ . '\archive_event_card_image_sizes' );
}
add_action( 'end_fetch_post_thumbnail_html', __NAMESPACE__ . '\end_archive_event_card_image' );

/**
 * The archive grid's card width, for an image's `sizes`.
 *
 * One column up to 480px and two up to 781px (`responsive.css`), three above
 * that, never wider than 414px. Rounded up slightly so the browser never picks
 * a smaller image. Core still adds `auto` in front of this on lazy images.
 *
 * @return string The card image's `sizes`.
 */
function archive_event_card_image_sizes(): string {
	return '(max-width: 480px) 90vw, (max-width: 781px) 46vw, (max-width: 1376px) 30vw, 414px';
}

/**
 * `sizes` for each hero image, keyed by its block's class.
 *
 * Measured from the templates' layouts, so they change when a hero's layout does.
 */
const HERO_IMAGE_SIZES = array(
	'groups-site-event-hero-image' => '(max-width: 781px) calc(100vw - 40px), (max-width: 1280px) 38vw, 480px',
	'groups-site-home-hero-image'  => '(max-width: 781px) calc(100vw - 140px), (max-width: 1428px) 35vw, 500px',
);

/**
 * Give a hero image its real `sizes`. Core's default says it fills the viewport.
 *
 * Matched by the block's class, because the event flyer draws the same image
 * at another size.
 *
 * @param string $sizes
 * @return string
 */
function hero_image_sizes( $sizes ) {
	$block = \WP_Block_Supports::$block_to_render;

	if ( 'core/post-featured-image' !== ( $block['blockName'] ?? '' ) ) {
		return $sizes;
	}

	$classes = explode( ' ', $block['attrs']['className'] ?? '' );

	foreach ( HERO_IMAGE_SIZES as $class => $hero_sizes ) {
		if ( in_array( $class, $classes, true ) ) {
			return $hero_sizes;
		}
	}

	return $sizes;
}
add_filter( 'wp_calculate_image_sizes', __NAMESPACE__ . '\hero_image_sizes' );

/**
 * Give the front page hero's image block its class, wherever the template was saved.
 *
 * Front-page templates saved in the Site Editor before #2350 have the hero's
 * featured image block without `groups-site-home-hero-image`. From #1957 on,
 * the block sits in the `groups-site-hero-card` group; in the layout before
 * that (#1915) it had `groups-site-hero-media` itself. The class is added
 * here, so `render_home_hero_image()` and `hero_image_sizes()` find the hero
 * in all of them.
 *
 * Matched by the parent, not by being outside a query loop: core's post
 * template doesn't pass `queryId` to its inner blocks, so the event cards'
 * images look the same as the hero's from inside the block.
 *
 * @param array          $parsed_block The block being rendered.
 * @param array          $source_block The block before any filter changed it.
 * @param \WP_Block|null $parent_block The block it's inside, if any.
 * @return array
 */
function name_the_home_hero_image( array $parsed_block, array $source_block, $parent_block = null ): array {
	if ( 'core/post-featured-image' !== ( $parsed_block['blockName'] ?? '' ) ) {
		return $parsed_block;
	}

	$classes = array_filter( explode( ' ', $parsed_block['attrs']['className'] ?? '' ) );

	if ( in_array( 'groups-site-home-hero-image', $classes, true ) ) {
		return $parsed_block;
	}

	$parent_classes = $parent_block instanceof \WP_Block
		? explode( ' ', $parent_block->parsed_block['attrs']['className'] ?? '' )
		: array();

	$is_hero = in_array( 'groups-site-hero-card', $parent_classes, true )
		|| ( in_array( 'groups-site-hero-media', $classes, true ) && is_front_page() );

	if ( $is_hero ) {
		$classes[]                          = 'groups-site-home-hero-image';
		$parsed_block['attrs']['className'] = implode( ' ', $classes );
	}

	return $parsed_block;
}
add_filter( 'render_block_data', __NAMESPACE__ . '\name_the_home_hero_image', 10, 3 );

/**
 * Draw the group's cover image in the front page hero.
 *
 * The hero's `core/post-featured-image` block would show the featured image
 * of whatever post is current, but group sites have no static Home page:
 * the front page lists posts, so that's the latest news post's image. The
 * cover is set on the settings screen instead, and
 * `WordCamp\Groups\Frontend\REST\get_cover_image_id()` says which image
 * it is. Without one the block prints nothing, and the stylesheet drops the
 * media column.
 *
 * The hero is the block with the `groups-site-home-hero-image` class, which
 * `name_the_home_hero_image()` adds in templates saved without it.
 *
 * @param string $content The rendered block.
 * @param array  $block   The parsed block.
 * @return string
 */
function render_home_hero_image( string $content, array $block ): string {
	$classes = explode( ' ', $block['attrs']['className'] ?? '' );
	$is_hero = in_array( 'groups-site-home-hero-image', $classes, true );

	if ( ! $is_hero || ! function_exists( 'WordCamp\Groups\Frontend\REST\get_cover_image_id' ) ) {
		return $content;
	}

	$attributes = array(
		// Set here: `hero_image_sizes()` only sees the block while core renders it.
		'sizes' => HERO_IMAGE_SIZES['groups-site-home-hero-image'],
		'style' => 'width:100%;height:100%;object-fit:cover;',
	);

	/*
	 * Core has already rendered the block's own image, and spent the page's
	 * `fetchpriority="high"` on it when it's the first large image. Keep its
	 * loading hints on the image drawn instead, so the hero isn't left without them.
	 */
	$processor = new \WP_HTML_Tag_Processor( $content );

	if ( $processor->next_tag( 'img' ) ) {
		$fetchpriority = $processor->get_attribute( 'fetchpriority' );
		$loading       = $processor->get_attribute( 'loading' );

		$attributes['fetchpriority'] = is_string( $fetchpriority ) ? $fetchpriority : false;
		$attributes['loading']       = is_string( $loading ) ? $loading : false;
	}

	$cover_id = \WordCamp\Groups\Frontend\REST\get_cover_image_id();
	$image    = $cover_id ? wp_get_attachment_image( $cover_id, 'large', false, $attributes ) : '';

	if ( ! $image ) {
		return '';
	}

	return sprintf(
		'<figure class="wp-block-post-featured-image groups-site-home-hero-image" style="aspect-ratio:16/9;">%s</figure>',
		$image
	);
}
add_filter( 'render_block_core/post-featured-image', __NAMESPACE__ . '\render_home_hero_image', 10, 2 );

/**
 * Prime the featured-image cache for the theme's event card grids.
 *
 * `core/post-template` primes it itself — but only after
 * `block_core_post_template_uses_featured_image()` finds a literal
 * `core/post-featured-image` among its *parsed* inner blocks. The event
 * grids on the front page and the events archive reference their card
 * through `wp:pattern`, which core only expands at render time, so that
 * scan sees a lone `core/pattern` and skips the priming. Every card then
 * resolves its own thumbnail: one `get_post()` for the attachment plus one
 * `wp_get_attachment_metadata()` lookup per card.
 *
 * `loop_start` fires from the first `the_post()` of the loop, before any
 * card renders, which is exactly where core would have primed. Scoped to
 * secondary `gatherpress_event` queries: the events archive renders its grid
 * from the main query, which `get_the_post_thumbnail()` primes on its own
 * while in the loop, and no other loop on these sites draws card thumbnails.
 *
 * @param \WP_Query $query The query starting its loop.
 */
function prime_event_card_thumbnails( $query ) {
	if ( ! $query instanceof \WP_Query || $query->is_main_query() ) {
		return;
	}

	$post_types = (array) $query->get( 'post_type' );

	if ( array( 'gatherpress_event' ) !== $post_types ) {
		return;
	}

	update_post_thumbnail_cache( $query );

	if ( ! empty( $query->posts ) ) {
		update_object_term_cache( wp_list_pluck( $query->posts, 'ID' ), 'gatherpress_event' );
	}
}
add_action( 'loop_start', __NAMESPACE__ . '\prime_event_card_thumbnails' );

/**
 * Leave the event being viewed out of the "More events from this group" grid.
 *
 * The grid in `templates/single-event.html` opts in with a
 * `groups_site_exclude_current` key on its query; the Query Loop block has no
 * attribute for "not this post". Excluding the post drops every date of a
 * recurring series along with it, which is intended: the next date of the
 * same meetup isn't another event.
 *
 * @param array     $query_vars The query variables built from the block.
 * @param \WP_Block $block      The post template block.
 *
 * @return array The query variables.
 */
function exclude_current_event_from_query( array $query_vars, \WP_Block $block ): array {
	if ( empty( $block->context['query']['groups_site_exclude_current'] ) || ! is_singular( 'gatherpress_event' ) ) {
		return $query_vars;
	}

	$query_vars['post__not_in'] = array_merge(
		(array) ( $query_vars['post__not_in'] ?? array() ),
		array( get_queried_object_id() )
	);

	return $query_vars;
}
add_filter( 'query_loop_block_query_vars', __NAMESPACE__ . '\exclude_current_event_from_query', 10, 2 );

/**
 * Get or set the event the front page's "Next event" card shows.
 *
 * @param \WP_Post|null $post The event to remember, or null to only read.
 *
 * @return \WP_Post|null The event, or null when the card isn't on the page. One date of a series has its `gpre_occurrence`.
 */
function next_event( ?\WP_Post $post = null ): ?\WP_Post {
	static $next_event = null;

	$next_event = $post ?? $next_event;

	return $next_event;
}

/**
 * Pick the event for the front page's "Next event" card, and leave it out of the grid below.
 *
 * The card skips canceled events, canceled dates of a series, and events behind
 * a password, none of which can be attended from it. The grid leaves out every
 * date of a featured series, as "More events from this group" does.
 *
 * @param array     $query_vars The query variables built from the block.
 * @param \WP_Block $block      The post template block.
 *
 * @return array The query variables.
 */
function filter_next_event_queries( array $query_vars, \WP_Block $block ): array {
	$block_query = $block->context['query'] ?? array();

	if ( ! empty( $block_query['groups_site_next_event'] ) ) {
		$query_vars['groups_site_next_event'] = true;
		$query_vars['gpre_skip_cancelled']    = true;
		$query_vars['has_password']           = false;
		$query_vars['tax_query']              = array_merge(
			(array) ( $query_vars['tax_query'] ?? array() ),
			array(
				array(
					'taxonomy' => '_gatherpress_event_status',
					'field'    => 'slug',
					'terms'    => 'canceled',
					'operator' => 'NOT IN',
				),
			)
		);
	}

	if ( ! empty( $block_query['groups_site_exclude_next_event'] ) ) {
		$query_vars['groups_site_exclude_next_event'] = true;

		if ( next_event() ) {
			$query_vars['post__not_in'] = array_merge(
				(array) ( $query_vars['post__not_in'] ?? array() ),
				array( next_event()->ID )
			);
		}
	}

	return $query_vars;
}
add_filter( 'query_loop_block_query_vars', __NAMESPACE__ . '\filter_next_event_queries', 10, 2 );

/**
 * Get, or add to, the event dates the front page's "Upcoming events" section shows.
 *
 * @param \WP_Post[] $posts Events to add. One date of a series has its `gpre_occurrence`.
 *
 * @return \WP_Post[] Every event added so far.
 */
function listed_events( array $posts = array() ): array {
	static $listed_events = array();

	$listed_events = array_merge( $listed_events, $posts );

	return $listed_events;
}

/**
 * Remember what the "Upcoming events" section's card and grid are about to show.
 *
 * @param \WP_Query $query The query starting its loop.
 */
function remember_listed_events( $query ): void {
	if ( ! $query instanceof \WP_Query || ! $query->posts ) {
		return;
	}

	if ( $query->get( 'groups_site_next_event' ) ) {
		next_event( $query->posts[0] );
	}

	if ( $query->get( 'groups_site_next_event' ) || $query->get( 'groups_site_exclude_next_event' ) ) {
		listed_events( $query->posts );
	}
}
add_action( 'loop_start', __NAMESPACE__ . '\remember_listed_events' );

/**
 * Leave the dates "Upcoming events" shows out of "My upcoming events", since their cards show the member's status.
 *
 * Only those dates: a member's other dates of the same series stay listed. A
 * series they organize has no recurrence ID until its first date passes.
 *
 * @param array $entries The member's upcoming dates.
 *
 * @return array The dates to list.
 */
function exclude_listed_events_from_my_events( array $entries ): array {
	foreach ( listed_events() as $post ) {
		$entries = array_filter(
			$entries,
			static fn( array $entry ): bool => $entry['event_id'] !== $post->ID ||
				! in_array( $entry['recurrence_id'], array( '', $post->gpre_occurrence ?? '' ), true )
		);
	}

	return $entries;
}
add_filter( 'wporg_groups_frontend_my_upcoming_events', __NAMESPACE__ . '\exclude_listed_events_from_my_events' );

/**
 * Drop the front page's grid of other events, with its "No upcoming events" message, when the "Next event" card shows the only one.
 *
 * @param string $block_content The rendered Query Loop block.
 * @param array  $parsed_block  The block that produced it.
 *
 * @return string The block, or an empty string.
 */
function hide_empty_other_events( $block_content, $parsed_block ) {
	$class_name = $parsed_block['attrs']['className'] ?? '';

	if ( ! next_event() || ! in_array( 'groups-site-other-events', explode( ' ', $class_name ), true ) ) {
		return $block_content;
	}

	return false === strpos( $block_content, 'wp-block-post-template' ) ? '' : $block_content;
}
add_filter( 'render_block_core/query', __NAMESPACE__ . '\hide_empty_other_events', 10, 2 );

/**
 * Lazy-load other events' images on an event page.
 *
 * A block theme renders the whole single template inside the main query's
 * loop, so core counts every image on the page towards the first few it
 * loads right away (`wp_omit_loading_attr_threshold()`, 3 by default). The
 * event's own image is the first. The next two were the first cards of the
 * "More events from this group" grid at the bottom of the page, which then
 * downloaded alongside the event's image, the page's Largest Contentful
 * Paint, and slowed it down.
 *
 * Any featured image on an event page that isn't the event's own is now
 * lazy. Core fires `begin_fetch_post_thumbnail_html` and
 * `end_fetch_post_thumbnail_html` around each featured image, so the filter
 * applies to that one image only. Core still adds `auto` to its `sizes`,
 * because the image is lazy by the time `sizes` is built.
 *
 * @param int $post_id The post whose featured image is about to render.
 */
function start_other_event_thumbnail( $post_id ): void {
	if ( is_singular( 'gatherpress_event' ) && get_queried_object_id() !== (int) $post_id ) {
		add_filter( 'wp_get_loading_optimization_attributes', __NAMESPACE__ . '\lazy_load_other_event_thumbnail' );
	}
}
add_action( 'begin_fetch_post_thumbnail_html', __NAMESPACE__ . '\start_other_event_thumbnail' );

/**
 * Remove the filter `start_other_event_thumbnail()` added.
 */
function end_other_event_thumbnail(): void {
	remove_filter( 'wp_get_loading_optimization_attributes', __NAMESPACE__ . '\lazy_load_other_event_thumbnail' );
}
add_action( 'end_fetch_post_thumbnail_html', __NAMESPACE__ . '\end_other_event_thumbnail' );

/**
 * Make an image lazy and drop any high fetch priority core gave it.
 *
 * @param array $loading_attrs The loading attributes core chose.
 * @return array The loading attributes to use.
 */
function lazy_load_other_event_thumbnail( $loading_attrs ): array {
	unset( $loading_attrs['fetchpriority'] );
	$loading_attrs['loading'] = 'lazy';

	return $loading_attrs;
}

/**
 * Drop the "More events from this group" section, or the "Next event" card's block, when it has nothing to show.
 *
 * The Post Template renders nothing for an empty query, but the section's
 * heading and links would still render around it.
 *
 * @param string $block_content The rendered Query Loop block.
 * @param array  $parsed_block  The block that produced it.
 *
 * @return string The block, or an empty string.
 */
function hide_empty_more_events_section( $block_content, $parsed_block ) {
	$class_name = $parsed_block['attrs']['className'] ?? '';

	if ( ! array_intersect( array( 'groups-site-more-events', 'groups-site-next-event' ), explode( ' ', $class_name ) ) ) {
		return $block_content;
	}

	if ( false === strpos( $block_content, 'wp-block-post-template' ) ) {
		return '';
	}

	return $block_content;
}
add_filter( 'render_block_core/query', __NAMESPACE__ . '\hide_empty_more_events_section', 10, 2 );

/**
 * Drop the event sidebar's info card while the event's password is required.
 *
 * Every block in the card hides itself behind the password: GatherPress's
 * date, venue, online event and add-to-calendar blocks since 0.36.1, and our
 * RSVP, language and topics blocks. The card's "Date and time" label is
 * static text, so without this the viewer gets a bordered box holding only
 * that label.
 *
 * @param string $block_content The rendered block.
 * @param array  $parsed_block  The parsed block.
 *
 * @return string The block, or an empty string.
 */
function hide_event_info_card_for_protected_event( $block_content, $parsed_block ) {
	$class_name = $parsed_block['attrs']['className'] ?? '';

	if ( ! in_array( 'groups-site-event-info-card', explode( ' ', $class_name ), true ) ) {
		return $block_content;
	}

	return post_password_required() ? '' : $block_content;
}
add_filter( 'render_block_core/group', __NAMESPACE__ . '\hide_event_info_card_for_protected_event', 10, 2 );

/**
 * Drop the event's "Details" section when the event has no description.
 *
 * Post Content renders nothing for a blank description, see
 * `strip_event_metadata_blocks()`, but the heading would still render.
 *
 * @param string $block_content The rendered block.
 * @param array  $parsed_block  The parsed block.
 *
 * @return string The block, or an empty string.
 */
function hide_empty_event_details( $block_content, $parsed_block ) {
	$class_name = $parsed_block['attrs']['className'] ?? '';

	if ( ! in_array( 'groups-site-event-details', explode( ' ', $class_name ), true ) ) {
		return $block_content;
	}

	return false === strpos( $block_content, 'wp-block-post-content' ) ? '' : $block_content;
}
add_filter( 'render_block_core/group', __NAMESPACE__ . '\hide_empty_event_details', 10, 2 );

/**
 * Describe the events archive's view state on `<body>` so the stylesheet can
 * react to it.
 *
 * Adds `groups-site-events-view-{upcoming|past|all}`, mirroring the Time
 * filter. Past events shouldn't wear the same blue "coming up" date
 * treatment as upcoming ones, and the query loop itself has no idea which
 * mode it rendered in.
 */
function event_archive_body_classes( array $classes ): array {
	// Every date on the attended list has passed, so it takes the past view's look.
	if ( is_attended_events() ) {
		$classes[] = 'groups-site-events-view-past';

		return $classes;
	}

	if ( ! is_post_type_archive( 'gatherpress_event' ) ) {
		return $classes;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	$time = isset( $_GET['event_time'] ) ? sanitize_key( wp_unslash( $_GET['event_time'] ) ) : 'upcoming';
	if ( function_exists( '\WordCamp\Groups\GatherPress_Tweaks\normalize_event_time_filter' ) ) {
		$time = \WordCamp\Groups\GatherPress_Tweaks\normalize_event_time_filter( $time );
	} elseif ( isset( $_GET['s'] ) && '' === trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) && 'all' === $time ) {
		$time = 'upcoming';
	}
	if ( ! in_array( $time, array( 'upcoming', 'past', 'all' ), true ) ) {
		$time = 'upcoming';
	}

	$classes[] = 'groups-site-events-view-' . $time;

	return $classes;
}
add_filter( 'body_class', __NAMESPACE__ . '\event_archive_body_classes' );

/**
 * Let the `post-author-name` block render just the name.
 *
 * The parent theme prefixes every instance with "By " (see
 * `render_author_prefix()` in its `inc/gutenberg-tweaks.php`). The news
 * byline supplies its own context, pairing the name with the author's
 * avatar, so the prefix only produces a stray "By".
 *
 * Removed on `after_setup_theme` because the child theme's `functions.php`
 * loads first: at parse time the parent hasn't added the filter yet.
 */
function remove_parent_author_prefix() {
	remove_filter(
		'render_block_core/post-author-name',
		'WordPressdotorg\Theme\Parent_2021\Gutenberg_Tweaks\render_author_prefix',
		10
	);
}
add_action( 'after_setup_theme', __NAMESPACE__ . '\remove_parent_author_prefix', 11 );

/**
 * Point author links at WordPress.org profiles.
 *
 * Core author links target the local author archive, a view these sites
 * don't offer. People are always linked to their WordPress.org profile here
 * (event hosts, speaker cards, the member directory), so send author links
 * to the same place.
 *
 * @param string $link             The author archive URL.
 * @param int    $author_id        The author's user ID.
 * @param string $author_nicename  The author's nicename (profile slug).
 */
function author_profile_link( $link, $author_id, $author_nicename ) {
	return sprintf( 'https://profiles.wordpress.org/%s/', $author_nicename );
}
add_filter( 'author_link', __NAMESPACE__ . '\author_profile_link', 10, 3 );

/**
 * Answer author archives with a 404.
 *
 * Nothing links to them (see `author_profile_link()`), and Core keeps them
 * alive for any member of the site, even one with no posts. So
 * `?author=<id>` was a way to walk user IDs and list a group's members,
 * names included, without the login the Members page asks for.
 *
 * Runs before `redirect_canonical()`, so it can't redirect `?author=<id>`
 * to a slug first.
 */
function disable_author_archives() {
	if ( ! is_author() ) {
		return;
	}

	global $wp_query;

	$wp_query->set_404();
	status_header( 404 );
	nocache_headers();
}
add_action( 'template_redirect', __NAMESPACE__ . '\disable_author_archives', 0 );

/**
 * Register a block pattern category for the theme.
 */
function register_pattern_category() {
	register_block_pattern_category(
		'groups-site',
		array(
			'label' => __( 'Groups Site', 'wordcamporg' ),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\register_pattern_category' );

/**
 * Trim the auto-generated page list in the theme's primary navigation.
 *
 * Hides:
 *   - The static front page (`page_on_front`). The theme renders it from
 *     a "Home" page so the page would otherwise appear in the nav as a
 *     redundant entry — clicking the site title already lands you there.
 *   - Any page named "Leave Feedback" / slug `feedback`. WordCamp.org
 *     auto-creates this on every subsite at provisioning time as a way
 *     to collect feedback during a camp; on a Group site it's not
 *     useful and just clutters the nav.
 *
 * Filters `get_pages` (used by the `core/page-list` block) rather than
 * `wp_list_pages_excludes` (used by the legacy `wp_list_pages()`).
 *
 * @param \WP_Post[]|false $pages List of page objects, false on early bail.
 * @return \WP_Post[]|false
 */
function filter_nav_page_list( $pages ) {
	if ( ! is_array( $pages ) ) {
		return $pages;
	}

	$front_id = (int) get_option( 'page_on_front' );

	return array_values(
		array_filter(
			$pages,
			static function ( $page ) use ( $front_id ) {
				if ( $front_id && (int) $page->ID === $front_id ) {
					return false;
				}
				if ( 'feedback' === $page->post_name || 'Leave Feedback' === $page->post_title ) {
					return false;
				}
				return true;
			}
		)
	);
}
add_filter( 'get_pages', __NAMESPACE__ . '\filter_nav_page_list' );

/**
 * Supply the menu items for the header's local navigation bar.
 *
 * The `header-local-navigation` pattern renders a
 * `core/navigation {"menuSlug":"local-navigation"}` block, which the wporg
 * navigation extension (`wporg-mu-plugins/pub-sync/blocks/navigation`)
 * resolves through this filter — hardcoded items, no per-site nav menu to
 * provision.
 *
 * Built at render time, so the member-facing items can react to the visitor:
 * logged-out visitors — the ones served from the page cache — all get the
 * same "Log in" link and no "My events", while logged-in views bypass the
 * cache, so the per-user nonce in the logout URL is safe.
 *
 * @param array $menus Menus keyed by slug, each an array of label/url items.
 * @return array
 */
function add_local_navigation_menus( $menus ) {
	global $wp;

	// The list of groups isn't a group: it has no events, members or login to offer.
	if ( is_groups_directory() ) {
		$menus['local-navigation'] = array(
			array(
				'label' => __( 'Upcoming events', 'wordcamporg' ),
				'url'   => \WordCamp\Groups\Frontend\Groups_Directory\get_events_site_url( '/upcoming-events/' ),
			),
		);

		return $menus;
	}

	// Return the visitor to the page they logged in or out from.
	// `$wp->request` is the current path relative to the site's home, so
	// this stays correct on path-based multisite; it's empty in the admin,
	// where the fallback is harmless.
	$current_url = home_url( empty( $wp->request ) ? '/' : trailingslashit( $wp->request ) );

	$items = array(
		array(
			'label' => __( 'All Events', 'wordcamporg' ),
			'url'   => get_post_type_archive_link( 'gatherpress_event' ) ?: home_url( '/event/' ),
		),
	);

	/*
	 * The member list is otherwise reachable only through the small member
	 * count under the group's title, which testers found too easy to miss
	 * (#2037). The list is public, so the item is the same for every visitor
	 * and safe on cached views. It needs the published `members` page that
	 * provisioning creates, since `page-members.html` only resolves there;
	 * the item is left out where that page is missing rather than linking
	 * to a 404. The URL is relative so the navigation extension resolves it
	 * to the page and marks the item current on the member list.
	 */
	$members_page = get_page_by_path( 'members' );
	if ( $members_page && 'publish' === $members_page->post_status ) {
		$items[] = array(
			'label' => __( 'Members', 'wordcamporg' ),
			'url'   => '/members/',
		);
	}

	/*
	 * A direct route to the member's own events (#2060), which otherwise have
	 * to be found by scrolling the group's front page. The destination is the
	 * `wporg/my-events` section on that page rather than a page of its own,
	 * and the item is offered on the same terms the block renders on: members
	 * of this group, since that's who the block has anything to show.
	 */
	if ( is_user_member_of_blog() ) {
		$items[] = array(
			'label' => __( 'My events', 'wordcamporg' ),
			'url'   => home_url( '/#my-events' ),
		);
	}

	$items[] = is_user_logged_in()
		? array(
			'label' => __( 'Log out', 'wordcamporg' ),
			// The attended-events page needs a login, so logging out there would land on the login form.
			'url'   => wp_logout_url( is_attended_events() ? home_url( '/' ) : $current_url ),
		)
		: array(
			'label' => __( 'Log in', 'wordcamporg' ),
			'url'   => wp_login_url( $current_url ),
		);

	$menus['local-navigation'] = $items;

	return $menus;
}
add_filter( 'wporg_block_navigation_menus', __NAMESPACE__ . '\add_local_navigation_menus' );

/**
 * Correct the breadcrumb trail for views the block can't infer.
 *
 * The `header-local-navigation` pattern renders a `wporg/site-breadcrumbs`
 * block in the bar's left slot. Its default trail is "{site} / {the title}",
 * which covers singular views — event, page, news post, venue — but the
 * group's other views need help: `get_the_title()` on the events archive
 * yields the first event in the loop, and the block's stock labels
 * ("Archives", "Results") don't match the h1s our templates render.
 *
 * On the group's front page the trail collapses to just the group name,
 * unlinked: it's the current page, not a route back to somewhere else.
 *
 * @param array $breadcrumbs Crumbs as [url => string|false, title => string];
 *                           a crumb without a URL renders as the current page.
 * @return array
 */
function filter_site_breadcrumbs( $breadcrumbs ) {
	// The network root is a placeholder whose own name isn't meant to be read.
	if ( is_groups_directory() ) {
		return array(
			array(
				'url'   => false,
				'title' => __( 'WordPress Groups', 'wordcamporg' ),
			),
		);
	}

	// Routed without a post, so it would otherwise read as the front page. A page past the end keeps the 404 crumb.
	if ( is_attended_events() && ! is_404() ) {
		return array(
			array(
				'url'   => home_url( '/' ),
				'title' => get_bloginfo( 'name', 'display' ),
			),
			array(
				'url'   => false,
				'title' => __( 'Events I attended', 'wordcamporg' ),
			),
		);
	}

	if ( is_front_page() ) {
		return array(
			array(
				'url'   => false,
				'title' => get_bloginfo( 'name', 'display' ),
			),
		);
	}

	$title = '';

	if ( is_post_type_archive( 'gatherpress_event' ) ) {
		$title = __( 'Events', 'wordcamporg' );
	} elseif ( is_home() ) {
		$title = __( 'Latest posts', 'wordcamporg' );
	} elseif ( is_search() ) {
		$title = __( 'Search results', 'wordcamporg' );
	} elseif ( is_404() ) {
		$title = __( 'Page not found', 'wordcamporg' );
	}

	if ( $title ) {
		$breadcrumbs[ array_key_last( $breadcrumbs ) ]['title'] = $title;
	}

	return $breadcrumbs;
}
add_filter( 'wporg_block_site_breadcrumbs', __NAMESPACE__ . '\filter_site_breadcrumbs' );

/**
 * Inject the theme's custom GatherPress templates into the template hierarchy.
 *
 * The templates are registered via `customTemplates` in `theme.json` so they're
 * pickable in the editor, but `customTemplates` doesn't auto-apply them. This
 * filter prepends the matching template slug to the hierarchy so a fresh
 * `gatherpress_event` / `gatherpress_venue` post picks up `single-event` /
 * `single-venue` without anyone having to set it by hand.
 *
 * An event's printable flyer (`…/flyer/`, routed by `wporg-groups-frontend`)
 * is the same singular request, so it goes ahead of everything else,
 * including a template picked for that one event. It isn't listed in
 * `customTemplates`: it only makes sense as the flyer, never as an event's
 * page.
 *
 * Note: the archive template uses the standard slug `archive-gatherpress_event`
 * which WordPress resolves automatically for block themes.
 */
function single_template_hierarchy( $templates ) {
	$post_type = get_post_type();
	if ( 'gatherpress_event' === $post_type ) {
		array_unshift( $templates, 'single-event' );

		if (
			function_exists( '\WordCamp\Groups\Frontend\Event_Flyer\is_flyer_request' ) &&
			\WordCamp\Groups\Frontend\Event_Flyer\is_flyer_request()
		) {
			array_unshift( $templates, 'single-event-flyer' );
		}
	} elseif ( 'gatherpress_venue' === $post_type ) {
		array_unshift( $templates, 'single-venue' );
	}
	return $templates;
}
add_filter( 'single_template_hierarchy', __NAMESPACE__ . '\single_template_hierarchy' );

/**
 * Whether this request is for the list of every group, at `/group/`.
 */
function is_groups_directory(): bool {
	return function_exists( '\WordCamp\Groups\Frontend\Groups_Directory\is_directory_request' )
		&& \WordCamp\Groups\Frontend\Groups_Directory\is_directory_request();
}

/**
 * Render the list of groups with its own template.
 *
 * Hooked to three hierarchies: the root site's missing settings decide which one WordPress uses.
 *
 * @param string[] $templates
 * @return string[]
 */
function directory_template_hierarchy( $templates ) {
	if ( is_groups_directory() ) {
		array_unshift( $templates, 'groups-directory' );
	}

	return $templates;
}
add_filter( 'frontpage_template_hierarchy', __NAMESPACE__ . '\directory_template_hierarchy' );
add_filter( 'home_template_hierarchy', __NAMESPACE__ . '\directory_template_hierarchy' );
add_filter( 'index_template_hierarchy', __NAMESPACE__ . '\directory_template_hierarchy' );

/**
 * Whether this request is for a member's full attended-events list, at `/attended-events/`.
 */
function is_attended_events(): bool {
	return function_exists( '\WordCamp\Groups\Frontend\Attended_Events\is_attended_events_request' )
		&& \WordCamp\Groups\Frontend\Attended_Events\is_attended_events_request();
}

/**
 * Render the attended-events list (routed by `wporg-groups-frontend`) with its own template.
 *
 * The route carries no post, so WordPress treats it as the front page.
 *
 * @param string[] $templates
 * @return string[]
 */
function attended_events_template_hierarchy( $templates ) {
	if ( is_attended_events() ) {
		array_unshift( $templates, 'attended-events' );
	}

	return $templates;
}
add_filter( 'frontpage_template_hierarchy', __NAMESPACE__ . '\attended_events_template_hierarchy' );
add_filter( 'home_template_hierarchy', __NAMESPACE__ . '\attended_events_template_hierarchy' );
add_filter( 'index_template_hierarchy', __NAMESPACE__ . '\attended_events_template_hierarchy' );


/**
 * GatherPress blocks the single-event template already renders itself.
 *
 * GatherPress seeds new events with starter blocks baked into `post_content`.
 * `single-event.html` renders each of these in its own place: date, venue,
 * online link and calendar in the sidebar info card, RSVP through
 * `wporg/event-rsvp`, and who is going through `wporg/event-attendees` in the
 * main column. Left in the content, they showed up twice.
 */
const EVENT_TEMPLATE_BLOCKS = array(
	'gatherpress/event-date',
	'gatherpress/venue',
	'gatherpress/add-to-calendar',
	'gatherpress/online-event',
	'gatherpress/rsvp',
	'gatherpress/rsvp-response',
);

/**
 * Strip GatherPress metadata blocks from `the_content` on the single-event view,
 * so `post-content` only renders the organizer's description.
 *
 * A description left as blank blocks becomes empty, since the event form
 * seeds new events with an empty paragraph.
 */
function strip_event_metadata_blocks( $content ) {
	if ( ! is_singular( 'gatherpress_event' ) || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}

	$blocks = strip_blocks( parse_blocks( $content ), EVENT_TEMPLATE_BLOCKS );

	if ( ! array_filter( $blocks, fn( $block ) => ! is_blank_block( $block ) ) ) {
		return '';
	}

	return serialize_blocks( $blocks );
}

/**
 * Whether a parsed block is an empty paragraph or the whitespace between blocks.
 */
function is_blank_block( array $block ): bool {
	if ( null === $block['blockName'] ) {
		return '' === trim( $block['innerHTML'] );
	}

	return 'core/paragraph' === $block['blockName'] && preg_match( '#^\s*<p[^>]*>\s*</p>\s*$#', $block['innerHTML'] );
}

/**
 * Remove the named blocks from a parsed block tree, at any depth.
 *
 * Organizers rearrange the seeded blocks in wp-admin, so they're not always
 * top level: putting the online link and calendar side by side nests them in
 * a group. A group left empty by that goes too, rather than leaving a gap.
 *
 * @param array    $blocks Parsed blocks, as `parse_blocks()` returns them.
 * @param string[] $names  Block names to remove.
 * @return array The blocks that remain.
 */
function strip_blocks( array $blocks, array $names ): array {
	$kept = array();

	foreach ( $blocks as $block ) {
		if ( in_array( $block['blockName'], $names, true ) ) {
			continue;
		}

		if ( ! empty( $block['innerBlocks'] ) ) {
			$inner_blocks  = array();
			$inner_content = array();
			$index         = 0;

			// `innerContent` holds a `null` where each inner block goes, so
			// it has to lose the same placeholders the inner blocks do.
			foreach ( $block['innerContent'] as $chunk ) {
				if ( null !== $chunk ) {
					$inner_content[] = $chunk;
					continue;
				}

				$child = strip_blocks( array( $block['innerBlocks'][ $index++ ] ), $names );
				if ( $child ) {
					$inner_blocks[]  = $child[0];
					$inner_content[] = null;
				}
			}

			if ( ! $inner_blocks && 'core/group' === $block['blockName'] ) {
				continue;
			}

			$block['innerBlocks']  = $inner_blocks;
			$block['innerContent'] = $inner_content;
		}

		$kept[] = $block;
	}

	return $kept;
}
add_filter( 'the_content', __NAMESPACE__ . '\strip_event_metadata_blocks', 5 );

/**
 * Post types whose singular view uses the compact discussion composer.
 *
 * `single-event.html` and `single.html` render the same "Discussion" section
 * and share one block of comment styling, so both need the same form
 * defaults. See `compact_comment_form_defaults()` for what a post type left
 * off this list gets instead.
 */
const COMPACT_COMMENT_FORM_POST_TYPES = array( 'gatherpress_event', 'post' );

/**
 * Whether the current request is a singular view that uses that composer.
 */
function has_compact_comment_form(): bool {
	return is_singular( COMPACT_COMMENT_FORM_POST_TYPES );
}

/**
 * Reshape the comment form into a compact "leave a reply" composer.
 *
 * Drops the "Leave a Reply" heading, the "Logged in as…" boilerplate, and the
 * notes-before/after copy. Replaces the comment field with a placeholder
 * textarea so it reads like a meetup-style discussion box.
 *
 * Emptying `title_reply_before`/`title_reply_after` also takes the
 * `#reply-title` wrapper out of the markup, which is load-bearing: core nests
 * `#cancel-comment-reply-link` inside that wrapper and `custom.css` hides it,
 * so without this the Cancel reply link is unreachable and a reader who clicks
 * Reply can't get back to writing a top-level comment.
 */
function compact_comment_form_defaults( $defaults ) {
	if ( ! has_compact_comment_form() ) {
		return $defaults;
	}

	$defaults['title_reply']          = '';
	$defaults['title_reply_to']       = '';
	$defaults['title_reply_before']   = '';
	$defaults['title_reply_after']    = '';
	$defaults['comment_notes_before'] = '';
	$defaults['comment_notes_after']  = '';
	$defaults['logged_in_as']         = '';

	// Core wraps the Cancel reply link in a `<small>`. Dropping the wrapper
	// leaves the link a direct child of `#respond`, so while it's hidden it
	// generates no line box above the composer — and `custom.css` sizes it
	// rather than the browser's `<small>` default.
	$defaults['cancel_reply_before'] = '';
	$defaults['cancel_reply_after']  = '';

	$defaults['label_submit'] = __( 'Post comment', 'wordcamporg' );
	$defaults['class_submit'] = 'submit wp-element-button';

	$defaults['comment_field'] = sprintf(
		'<p class="comment-form-comment"><label class="screen-reader-text" for="comment">%1$s</label><textarea id="comment" name="comment" cols="45" rows="3" maxlength="65525" required placeholder="%2$s"></textarea></p>',
		esc_html__( 'Comment', 'wordcamporg' ),
		esc_attr__( 'Add a comment&hellip;', 'wordcamporg' )
	);

	return $defaults;
}
add_filter( 'comment_form_defaults', __NAMESPACE__ . '\compact_comment_form_defaults' );

/**
 * Say "Reply" and "Log in to comment" on the singulars that use the compact
 * composer, rather than core's longer defaults.
 */
function compact_comment_reply_link_args( $args ) {
	if ( has_compact_comment_form() ) {
		$args['reply_text'] = __( 'Reply', 'wordcamporg' );
		$args['login_text'] = __( 'Log in to comment', 'wordcamporg' );
	}
	return $args;
}
add_filter( 'comment_reply_link_args', __NAMESPACE__ . '\compact_comment_reply_link_args' );

/**
 * Block attribute carrying the online-event label for the state a render is
 * *not* in — see `label_the_online_event_link()`. Deliberately not registered
 * with the block, so it never reaches GatherPress's own render.
 */
const ONLINE_EVENT_LINK_TEXT_ATTR = 'groupsSiteDescriptionLinkText';

/**
 * Say "Join event" once the online-event link is one.
 *
 * GatherPress renders the online-event label in a `<span>` until the viewer
 * is attending an event that hasn't happened yet, and in an `<a>` to the
 * meeting URL after that. Both states carried the same words, which
 * `single-event.html` supplies: "Online event", wrapped in a tooltip saying
 * the link is for attendees only. That describes the event's format rather
 * than offering an action — right while there is nothing to click, wrong
 * once there is, and the attendees-only tooltip is stale by then too
 * (#2057).
 *
 * Chosen here rather than in the template because the template holds one
 * string and the right one depends on the viewer. This settles the page load;
 * an RSVP made in place is `assets/js/online-event-link.js`, which needs both
 * strings and gets them from `label_the_online_event_link()`.
 *
 * @param array          $parsed_block The block about to render.
 * @param array          $source_block The block as it was parsed.
 * @param \WP_Block|null $parent_block The parent block, if any.
 *
 * @return array The block, with the label replaced where it links.
 */
function name_the_online_event_link_action( $parsed_block, $source_block, $parent_block ) {
	if ( 'gatherpress/online-event-link' !== ( $parsed_block['blockName'] ?? '' ) ) {
		return $parsed_block;
	}

	// The theme is expected to survive GatherPress being deactivated.
	if ( ! class_exists( '\GatherPress\Core\Event\Event' ) ) {
		return $parsed_block;
	}

	// Resolve the event the same way the block's own render does: its
	// explicit override first, then the context its `online-event` parent
	// provides, then the post in the loop.
	$post_id = (int) ( $parsed_block['attrs']['postId'] ?? 0 );

	if ( ! $post_id && $parent_block instanceof \WP_Block ) {
		$post_id = (int) ( $parent_block->context['postId'] ?? 0 );
	}

	if ( ! $post_id ) {
		$post_id = (int) get_the_ID();
	}

	if ( 'gatherpress_event' !== get_post_type( $post_id ) ) {
		return $parsed_block;
	}

	$event = new \GatherPress\Core\Event\Event( $post_id );

	// Empty for everyone the link isn't for: non-attendees, and attendees of
	// an event that has already happened. Those keep the description and its
	// tooltip, because there is still nothing to click.
	if ( '' === $event->maybe_get_online_event_link() ) {
		return $parsed_block;
	}

	// Kept so `label_the_online_event_link()` can hand the browser the words
	// for the state this render isn't in.
	$parsed_block['attrs'][ ONLINE_EVENT_LINK_TEXT_ATTR ] = (string) ( $parsed_block['attrs']['linkText'] ?? '' );

	$parsed_block['attrs']['linkText'] = __( 'Join event', 'wordcamporg' );

	return $parsed_block;
}
add_filter( 'render_block_data', __NAMESPACE__ . '\name_the_online_event_link_action', 10, 3 );

/**
 * Put both online-event labels on the rendered element.
 *
 * `name_the_online_event_link_action()` picks the right words for the viewer
 * this page load has. An RSVP made without a reload moves the viewer to the
 * other state, and `assets/js/online-event-link.js` rewrites the element in
 * place — so it needs the words for both states, not just the rendered one
 * (#2094). They ride on the element because that is where the script finds
 * them, and because the "attendees only" wording lives in
 * `templates/single-event.html` rather than in this file.
 *
 * @param string $block_content The rendered block.
 * @param array  $parsed_block  The block that produced it.
 *
 * @return string The block, with its two labels attached.
 */
function label_the_online_event_link( $block_content, $parsed_block ) {
	if ( '' === trim( (string) $block_content ) ) {
		return $block_content;
	}

	$linking     = isset( $parsed_block['attrs'][ ONLINE_EVENT_LINK_TEXT_ATTR ] );
	$join        = $linking ? (string) ( $parsed_block['attrs']['linkText'] ?? '' ) : __( 'Join event', 'wordcamporg' );
	$description = $linking
		? (string) $parsed_block['attrs'][ ONLINE_EVENT_LINK_TEXT_ATTR ]
		: (string) ( $parsed_block['attrs']['linkText'] ?? '' );

	$tags = new \WP_HTML_Tag_Processor( $block_content );

	if ( ! $tags->next_tag() ) {
		return $block_content;
	}

	$tags->set_attribute( 'data-groups-site-join-label', $join );
	$tags->set_attribute( 'data-groups-site-description-label', $description );

	return $tags->get_updated_html();
}
add_filter( 'render_block_gatherpress/online-event-link', __NAMESPACE__ . '\label_the_online_event_link', 10, 2 );

/**
 * Hold a venue's interactive map back until it scrolls into view.
 *
 * Points the block's `data-wp-init` at `assets/js/venue-map.js`. A static map
 * has none and is left alone.
 *
 * @param string $block_content
 * @return string
 */
function defer_venue_map( $block_content ) {
	$tags = new \WP_HTML_Tag_Processor( (string) $block_content );

	if ( ! $tags->next_tag() || 'callbacks.init' !== $tags->get_attribute( 'data-wp-init' ) ) {
		return $block_content;
	}

	wp_enqueue_script_module(
		'groups-site-venue-map',
		get_theme_file_uri( 'assets/js/venue-map.js' ),
		array( '@wordpress/interactivity' ),
		filemtime( get_theme_file_path( 'assets/js/venue-map.js' ) ),
		array(
			'in_footer'     => true,
			'fetchpriority' => 'low',
		)
	);

	$tags->set_attribute( 'data-wp-init', 'groups-site/venue-map::callbacks.init' );

	return $tags->get_updated_html();
}
add_filter( 'render_block_gatherpress/venue-map', __NAMESPACE__ . '\defer_venue_map' );

/**
 * Determine the event format: 'hybrid', 'online', 'in-person', or ''.
 *
 * GatherPress assigns the `online-event` sentinel term to `_gatherpress_venue`
 * for online and hybrid events. A hybrid event has both `online-event` and
 * a physical venue term; an online event has only `online-event`; and an
 * in-person event has only a physical venue term.
 *
 * An event with neither a venue nor an online link has no format yet, rather
 * than defaulting to in person: a badge saying "In person" tells attendees
 * there's somewhere to go when there isn't (#2449).
 *
 * @param int $event_id Event post ID.
 * @return string 'hybrid', 'online', 'in-person', or '' without a location.
 */
function get_event_format( int $event_id ): string {
	$terms = get_the_terms( $event_id, '_gatherpress_venue' );

	$has_online   = false;
	$has_physical = false;

	if ( is_array( $terms ) && ! empty( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( 'online-event' === $term->slug ) {
				$has_online = true;
			} else {
				$has_physical = true;
			}
		}
	}

	if ( ! $has_online ) {
		$online_link = get_post_meta( $event_id, 'gatherpress_online_event_link', true );
		if ( ! empty( $online_link ) ) {
			$has_online = true;
		}
	}

	if ( $has_online && $has_physical ) {
		return 'hybrid';
	}

	if ( $has_online ) {
		return 'online';
	}

	return $has_physical ? 'in-person' : '';
}

/**
 * Retrieve human-readable label for an event format.
 *
 * @param string $format Event format slug ('hybrid', 'online', or 'in-person').
 * @return string Localized label.
 */
function get_event_format_label( string $format ): string {
	switch ( $format ) {
		case 'hybrid':
			return __( 'Hybrid', 'wordcamporg' );
		case 'online':
			return __( 'Online', 'wordcamporg' );
		case 'in-person':
		default:
			return __( 'In person', 'wordcamporg' );
	}
}

/**
 * Render callback for the `groups-site/event-format` block.
 *
 * @param array          $attributes Block attributes.
 * @param string         $content    Block inner content.
 * @param \WP_Block|null $block      Block instance.
 * @return string Rendered HTML.
 */
function render_event_format_block( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
	$post_id = ( $block instanceof \WP_Block && isset( $block->context['postId'] ) )
		? (int) $block->context['postId']
		: (int) get_the_ID();
	if ( ! $post_id ) {
		return '';
	}

	$post_type = ( $block instanceof \WP_Block && isset( $block->context['postType'] ) )
		? (string) $block->context['postType']
		: (string) get_post_type( $post_id );
	if ( 'gatherpress_event' !== $post_type ) {
		return '';
	}

	$format = get_event_format( (int) $post_id );

	// No venue and no online link yet: no badge, rather than a guess.
	if ( '' === $format ) {
		return '';
	}

	$label = get_event_format_label( $format );

	$wrapper_classes = array(
		'wp-block-groups-site-event-format',
		'groups-site-event-format',
		'is-format-' . sanitize_html_class( $format ),
	);

	if ( ! empty( $attributes['className'] ) ) {
		$wrapper_classes[] = $attributes['className'];
	}

	return sprintf(
		'<div class="%1$s"><span class="groups-site-event-format__badge">%2$s</span></div>',
		esc_attr( implode( ' ', $wrapper_classes ) ),
		esc_html( $label )
	);
}

/**
 * Render callback for the `groups-site/event-cancelled` block.
 *
 * A recurring series is one post with many dates, and cancelling one of them
 * cancels only that date. The archive and the front page list those dates
 * individually, but nothing on the card said which of them were off, so a
 * cancelled date advertised itself as an ordinary upcoming event (#2023).
 *
 * The occurrence is read from `Context`, which `Query::posts()` has already
 * populated for the exact row this iteration of the loop is on -- the same
 * source the occurrence selector reads, so a card and the selector cannot
 * disagree. A non-recurring event has no occurrence and renders nothing, which
 * is correct: cancelling one of those is unpublishing it.
 *
 * @param array          $attributes Block attributes.
 * @param string         $content    Block inner content.
 * @param \WP_Block|null $block      Block instance.
 * @return string Rendered HTML.
 */
function render_event_cancelled_block( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
	$post_id = ( $block instanceof \WP_Block && isset( $block->context['postId'] ) )
		? (int) $block->context['postId']
		: (int) get_the_ID();
	if ( ! $post_id ) {
		return '';
	}

	$post_type = ( $block instanceof \WP_Block && isset( $block->context['postType'] ) )
		? (string) $block->context['postType']
		: (string) get_post_type( $post_id );
	if ( 'gatherpress_event' !== $post_type ) {
		return '';
	}

	if ( ! class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Context' ) ) {
		return '';
	}

	$occurrence = \WordPressdotorg\GatherPress_Recurring_Events\Context::get();

	if ( ! $occurrence || 'cancelled' !== ( $occurrence->status ?? '' ) ) {
		return '';
	}

	$wrapper_classes = array(
		'wp-block-groups-site-event-cancelled',
		'groups-site-event-cancelled',
	);

	if ( ! empty( $attributes['className'] ) ) {
		$wrapper_classes[] = $attributes['className'];
	}

	return sprintf(
		'<div class="%1$s"><span class="groups-site-event-cancelled__badge">%2$s</span></div>',
		esc_attr( implode( ' ', $wrapper_classes ) ),
		esc_html__( 'Canceled', 'wordcamporg' )
	);
}

/**
 * Register the event-cancelled block for event card grids.
 */
function register_event_cancelled_block(): void {
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'groups-site/event-cancelled' ) ) {
		return;
	}

	register_block_type(
		'groups-site/event-cancelled',
		array(
			'api_version'     => 3,
			'title'           => __( 'Event Canceled', 'wordcamporg' ),
			'category'        => 'groups-site',
			'description'     => __( 'Marks an event card whose date has been canceled.', 'wordcamporg' ),
			'uses_context'    => array( 'postId', 'postType' ),
			'supports'        => array(
				'html' => false,
			),
			'render_callback' => __NAMESPACE__ . '\render_event_cancelled_block',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\register_event_cancelled_block' );

if ( did_action( 'init' ) ) {
	register_event_cancelled_block();
}

/**
 * Register the event-format block for event card grids.
 */
function register_event_format_block(): void {
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'groups-site/event-format' ) ) {
		return;
	}

	register_block_type(
		'groups-site/event-format',
		array(
			'api_version'     => 3,
			'title'           => __( 'Event Format', 'wordcamporg' ),
			'category'        => 'groups-site',
			'description'     => __( 'Displays the event format (in person, online, or hybrid).', 'wordcamporg' ),
			'uses_context'    => array( 'postId', 'postType' ),
			'supports'        => array(
				'html' => false,
			),
			'render_callback' => __NAMESPACE__ . '\render_event_format_block',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\register_event_format_block' );

if ( did_action( 'init' ) ) {
	register_event_format_block();
}

/**
 * Get the current user's status for an upcoming event date.
 *
 * @param int    $event_id      The event.
 * @param string $recurrence_id The date of a series, or an empty string.
 *
 * @return string `attending`, `waiting_list`, or an empty string.
 */
function get_my_event_status( int $event_id, string $recurrence_id ): string {
	static $statuses = array();

	$user_id = get_current_user_id();

	if ( ! $user_id || ! function_exists( '\WordCamp\Groups\Frontend\My_Events\get_upcoming_events' ) ) {
		return '';
	}

	// Once per page, not once per card.
	if ( ! isset( $statuses[ $user_id ] ) ) {
		$statuses[ $user_id ] = array();

		foreach ( \WordCamp\Groups\Frontend\My_Events\get_upcoming_events( $user_id ) as $entry ) {
			$statuses[ $user_id ][ $entry['event_id'] . '|' . $entry['recurrence_id'] ] = $entry['status'];
		}
	}

	return $statuses[ $user_id ][ $event_id . '|' . $recurrence_id ] ?? '';
}

/**
 * Render callback for the `groups-site/event-my-status` block.
 *
 * @param array          $attributes Block attributes.
 * @param string         $content    Block inner content.
 * @param \WP_Block|null $block      Block instance.
 * @return string Rendered HTML.
 */
function render_event_my_status_block( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
	$post_id       = (int) ( $block->context['postId'] ?? get_the_ID() );
	$occurrence    = class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Context' )
		? \WordPressdotorg\GatherPress_Recurring_Events\Context::get()
		: null;
	$recurrence_id = $occurrence && (int) $occurrence->series_post_id === $post_id ? (string) $occurrence->recurrence_id : '';
	$labels        = array(
		'attending'    => __( "You're attending", 'wordcamporg' ),
		'waiting_list' => __( "You're on the waiting list", 'wordcamporg' ),
	);
	$status        = get_my_event_status( $post_id, $recurrence_id );

	if ( ! isset( $labels[ $status ] ) ) {
		return '';
	}

	return sprintf(
		'<div class="wp-block-groups-site-event-my-status groups-site-event-my-status%1$s"><span class="groups-site-event-my-status__badge">%2$s</span></div>',
		'waiting_list' === $status ? ' is-waiting' : '',
		esc_html( $labels[ $status ] )
	);
}

/**
 * Register the event-my-status block for event card grids.
 */
function register_event_my_status_block(): void {
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'groups-site/event-my-status' ) ) {
		return;
	}

	register_block_type(
		'groups-site/event-my-status',
		array(
			'api_version'     => 3,
			'title'           => __( 'My Event Status', 'wordcamporg' ),
			'category'        => 'groups-site',
			'description'     => __( 'Marks an event card the current member is attending or on the waiting list for.', 'wordcamporg' ),
			'uses_context'    => array( 'postId', 'postType' ),
			'supports'        => array(
				'html' => false,
			),
			'render_callback' => __NAMESPACE__ . '\render_event_my_status_block',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\register_event_my_status_block' );

if ( did_action( 'init' ) ) {
	register_event_my_status_block();
}
