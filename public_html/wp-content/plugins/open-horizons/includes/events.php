<?php
/**
 * Which flagship events take applications, and when.
 *
 * @package WordCamp\Open_Horizons
 */

declare( strict_types = 1 );

namespace WordCamp\Open_Horizons;

defined( 'WPINC' ) || die();

/**
 * The option holding the IDs of the flagship `wordcamp` posts reviewers picked.
 */
const EVENTS_OPTION = 'oh_flagship_events';

/**
 * Gets the flagship WordCamps reviewers picked.
 *
 * @return int[] `wordcamp` post IDs.
 */
function get_flagship_event_ids(): array {
	return array_values( array_filter( array_map( 'absint', (array) get_option( EVENTS_OPTION, array() ) ) ) );
}

/**
 * Gets when an event takes applications: from four months before it starts until two months before.
 *
 * Four months leaves time for visas; closing two months out leaves time to decide and to travel.
 *
 * @param int $wordcamp_id A `wordcamp` post ID.
 * @return array|null `start`, `opens` and `closes` (the last second applications are taken) timestamps, or null
 *                    without a start date.
 */
function get_application_window( int $wordcamp_id ): ?array {
	$start = (int) get_post_meta( $wordcamp_id, 'Start Date (YYYY-mm-dd)', true );

	if ( ! $start ) {
		return null;
	}

	return array(
		'start'  => $start,
		'opens'  => strtotime( '-4 months', $start ),
		// Inclusive, so the date shown to applicants is the last day they can apply.
		'closes' => strtotime( '-2 months', $start ) - 1,
	);
}

/**
 * Formats a day of an application window, which is counted in UTC.
 *
 * @param int $timestamp A timestamp within the day.
 * @return string
 */
function format_day( int $timestamp ): string {
	return wp_date( get_option( 'date_format' ), $timestamp, new \DateTimeZone( 'UTC' ) );
}

/**
 * Gets the events reviewers can pick: the upcoming flagship WordCamps, and whatever else is still picked.
 *
 * WordCamps aren't marked as flagships, so they're told apart by the site they're held on, from the list of sites
 * Multi-Event Sponsors keeps. Without that plugin, every upcoming event can be picked.
 *
 * @return \WP_Post[] `wordcamp` posts: the other picked ones, then the upcoming flagships, each soonest first.
 */
function get_pickable_events(): array {
	$post_type = defined( 'WCPT_POST_TYPE_ID' ) ? WCPT_POST_TYPE_ID : 'wordcamp';
	$sites     = class_exists( '\MES_Flagships' ) ? \MES_Flagships::default_domains() : array();
	$flagships = array(
		'key'     => 'URL',
		'value'   => '^https?://(' . implode( '|', array_map( 'preg_quote', $sites ) ) . ')\\.wordcamp\\.',
		'compare' => 'REGEXP',
	);
	$upcoming  = get_posts(
		array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => 100,
			'meta_key'       => 'Start Date (YYYY-mm-dd)', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin screen, few rows.
			'meta_value'     => time(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Admin screen, few rows.
			'meta_compare'   => '>',
			'meta_type'      => 'NUMERIC',
			'orderby'        => 'meta_value_num',
			'order'          => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin screen, few rows.
			'meta_query'     => $sites ? array( $flagships ) : array(),
		)
	);

	/*
	 * Whatever else is picked stays listed, or saving the form would unpick it unseen: a past flagship while its
	 * applications are still processed, or an event that isn't a flagship, which takes applications until it's
	 * unpicked here.
	 */
	$picked = array_diff( get_flagship_event_ids(), wp_list_pluck( $upcoming, 'ID' ) );

	if ( ! $picked ) {
		return $upcoming;
	}

	return array_merge(
		get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'post__in'       => $picked,
				'posts_per_page' => count( $picked ),
				'meta_key'       => 'Start Date (YYYY-mm-dd)', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin screen, few rows.
				'orderby'        => 'meta_value_num',
				'order'          => 'ASC',
			)
		),
		$upcoming
	);
}

/**
 * Gets the flagship events taking applications now.
 *
 * @return array[] `name` and `closes`, keyed by `wordcamp` post ID.
 */
function get_open_events(): array {
	$events = array();
	$now    = time();

	foreach ( get_flagship_event_ids() as $wordcamp_id ) {
		$window = get_application_window( $wordcamp_id );

		if ( $window && $window['opens'] <= $now && $now <= $window['closes'] ) {
			$events[ $wordcamp_id ] = array(
				'name'   => get_the_title( $wordcamp_id ),
				'closes' => $window['closes'],
			);
		}
	}

	return $events;
}

/**
 * Gets the flagship events that will take applications later, soonest first.
 *
 * @return array[] `name`, `opens` and `closes`, keyed by `wordcamp` post ID.
 */
function get_upcoming_events(): array {
	$events = array();
	$now    = time();

	foreach ( get_flagship_event_ids() as $wordcamp_id ) {
		$window = get_application_window( $wordcamp_id );

		if ( $window && $now < $window['opens'] ) {
			$events[ $wordcamp_id ] = array(
				'name'   => get_the_title( $wordcamp_id ),
				'opens'  => $window['opens'],
				'closes' => $window['closes'],
			);
		}
	}

	uasort( $events, static fn( array $a, array $b ): int => $a['opens'] <=> $b['opens'] );

	return $events;
}
