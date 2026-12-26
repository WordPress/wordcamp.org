<?php
/**
 * Counting an event's RSVPs without loading its whole roster.
 *
 * GatherPress's `rsvp-count` block prints one number, but gets it from
 * `Rsvp::responses()`, which loads the name, avatar, profile link and role of
 * everyone who RSVP'd and sorts them. An event card needs none of that, and a
 * page of cards did it for every event on it.
 *
 * The block still renders itself, so its markup stays GatherPress's own. It
 * is only handed the counts where it would otherwise look up its cached
 * roster. Whenever that doesn't apply, it loads the roster as before.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\RSVP_Count;

use GatherPress\Core\Blocks\Setup as Blocks_Setup;
use GatherPress\Core\Rsvp\Cache;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider\User as User_Provider;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Rsvp;
use WP_Block;

defined( 'WPINC' ) || die();

/**
 * Hook up the block.
 */
function bootstrap(): void {
	add_filter( 'register_block_type_args', __NAMESPACE__ . '\wrap_rsvp_count_block', 10, 2 );
}

/**
 * Have GatherPress's count block render with the counts already at hand.
 *
 * @param array  $args Block type arguments.
 * @param string $name Block name.
 */
function wrap_rsvp_count_block( array $args, string $name ): array {
	$render = $args['render_callback'] ?? null;

	if ( 'gatherpress/rsvp-count' === $name && is_callable( $render ) ) {
		$args['render_callback'] = static fn( $attributes, $content, $block ) => render_with_counts( $render, $attributes, $content, $block );
	}

	return $args;
}

/**
 * Render the count block, answering its roster lookup with counts only.
 *
 * GatherPress reads a cached roster for anyone who can't manage RSVPs, and
 * always builds a fresh one for those who can. So for this one render nobody
 * manages RSVPs, and the cached roster is ours. Whether the viewer may see
 * the count doesn't depend on that capability, and is still up to the block.
 *
 * @param callable $render     GatherPress's render callback.
 * @param mixed    $attributes Block attributes.
 * @param mixed    $content    Block content.
 * @param WP_Block $block      Block instance.
 */
function render_with_counts( callable $render, $attributes, $content, $block ): string {
	$post_id   = $block instanceof WP_Block ? Blocks_Setup::get_instance()->get_post_id( $block->parsed_block ) : 0;
	$responses = count_responses( $post_id );

	if ( null === $responses ) {
		return (string) $render( $attributes, $content, $block );
	}

	$use_cache = static fn( array $caps, string $cap ): array => Rsvp::CAPABILITY === $cap ? array( 'do_not_allow' ) : $caps;
	$provide   = static fn(): array => $responses;
	$transient = 'pre_transient_' . sprintf( Cache::CACHE_KEY, $post_id );

	add_filter( 'map_meta_cap', $use_cache, PHP_INT_MAX, 2 );
	// After the recurring events plugin's own filter on the same transient.
	add_filter( $transient, $provide, PHP_INT_MAX );

	try {
		return (string) $render( $attributes, $content, $block );
	} finally {
		remove_filter( 'map_meta_cap', $use_cache, PHP_INT_MAX );
		remove_filter( $transient, $provide, PHP_INT_MAX );
	}
}

/**
 * An event's `Rsvp::responses()`, with only what counting needs.
 *
 * Same keys and counts, but each record holds just `commentId` and `guests`,
 * in no particular order. Goes through GatherPress's own RSVP query, so a
 * recurring event counts the date in context.
 *
 * GatherPress leaves out RSVPs of accounts that no longer exist, so this does
 * too. Its rules for RSVPs without an account depend on who is looking.
 * Groups don't take those, so an event that has any is left to GatherPress.
 *
 * @param int $post_id Event post ID.
 * @return array<string, array{records: array, count: int}>|null Null when only the full roster can tell.
 */
function count_responses( int $post_id ): ?array {
	static $counted = array(), $counted_for = null;

	if ( $post_id < 1 ) {
		return null;
	}

	$comment_ids = array_map(
		'intval',
		Query::get_instance()->get_rsvps(
			array(
				'post_id' => $post_id,
				'status'  => 'approve',
				'fields'  => 'ids',
			)
		)
	);

	// The block and our filter on it ask one after the other.
	$version = array(
		get_current_blog_id(),
		$comment_ids,
		wp_cache_get_last_changed( 'comment' ),
		wp_cache_get_last_changed( 'terms' ),
		wp_cache_get_last_changed( 'users' ),
	);

	if ( $version !== $counted_for ) {
		$counted     = tally( $comment_ids );
		$counted_for = $version;
	}

	return $counted;
}

/**
 * Sort RSVPs by status and add them up.
 *
 * @param int[] $comment_ids RSVP comment IDs.
 * @return array|null See `count_responses()`.
 */
function tally( array $comment_ids ): ?array {
	$responses = array_fill_keys(
		array( 'all', ...Status::values() ),
		array(
			'records' => array(),
			'count'   => 0,
		)
	);

	if ( ! $comment_ids ) {
		return $responses;
	}

	$rows = get_rsvp_rows( $comment_ids );

	// One row for each RSVP, or something is stored in a way this doesn't know.
	if ( count( $rows ) !== count( $comment_ids ) || count( array_unique( array_column( $rows, 'comment_id' ) ) ) !== count( $rows ) ) {
		return null;
	}

	$accounts = get_existing_user_ids( array_column( $rows, 'user_id' ) );

	foreach ( $rows as $row ) {
		if ( ! (int) $row->user_id || ! in_array( $row->provider, array( null, User_Provider::get_slug() ), true ) ) {
			return null;
		}

		if ( ! isset( $accounts[ (int) $row->user_id ] ) ) {
			continue;
		}

		$record = array(
			'commentId' => (int) $row->comment_id,
			'guests'    => max( 0, (int) $row->guests ),
		);

		foreach ( array( 'all', Status::try_from( (string) $row->status )->value ) as $key ) {
			$responses[ $key ]['records'][] = $record;
			$responses[ $key ]['count']    += 1 + $record['guests'];
		}
	}

	return $responses;
}

/**
 * Read the account, status, provider and guests of many RSVPs at once.
 *
 * @param int[] $comment_ids RSVP comment IDs.
 * @return object[] An RSVP with a second status, provider or guest count shows up twice.
 */
function get_rsvp_rows( array $comment_ids ): array {
	global $wpdb;

	$placeholders = implode( ',', array_fill( 0, count( $comment_ids ), '%d' ) );
	$term_join    = "{$wpdb->term_relationships} AS %1\$s_link
		INNER JOIN {$wpdb->term_taxonomy} AS %1\$s_taxonomy ON %1\$s_taxonomy.term_taxonomy_id = %1\$s_link.term_taxonomy_id
		INNER JOIN {$wpdb->terms} AS %1\$s ON %1\$s.term_id = %1\$s_taxonomy.term_id";
	$status_join  = sprintf( $term_join, 'status' );
	$provider     = sprintf( $term_join, 'provider' );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Only table names, fixed aliases and a generated `%d` list are interpolated.
	return (array) $wpdb->get_results(
		$wpdb->prepare(
			"SELECT comments.comment_ID AS comment_id, comments.user_id, status.slug AS status, provider.slug AS provider, guests.meta_value AS guests
			FROM {$wpdb->comments} AS comments
			LEFT JOIN ( {$status_join} ) ON status_link.object_id = comments.comment_ID AND status_taxonomy.taxonomy = %s
			LEFT JOIN ( {$provider} ) ON provider_link.object_id = comments.comment_ID AND provider_taxonomy.taxonomy = %s
			LEFT JOIN {$wpdb->commentmeta} AS guests ON guests.comment_id = comments.comment_ID AND guests.meta_key = 'gatherpress_rsvp_guests'
			WHERE comments.comment_ID IN ( {$placeholders} )",
			Status::TAXONOMY,
			Provider::TAXONOMY,
			...$comment_ids
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
}

/**
 * Which of these accounts still exist.
 *
 * A query of its own, because the users table can live on another database
 * server than a site's comments.
 *
 * @param array $user_ids User IDs.
 * @return array<int, int> Keyed by user ID.
 */
function get_existing_user_ids( array $user_ids ): array {
	global $wpdb;

	$user_ids     = array_unique( array_map( 'intval', $user_ids ) );
	$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- A generated `%d` list.
	$existing = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID IN ( {$placeholders} )", ...$user_ids ) );

	return array_flip( array_map( 'intval', $existing ) );
}
