<?php

namespace WordCamp\SpeakerFeedback\Query;

use WP_Comment, WP_Comment_Query, WP_Error, WP_REST_Response;
use const WordCamp\SpeakerFeedback\Comment\COMMENT_TYPE;

defined( 'WPINC' ) || die();

add_action( 'pre_get_comments', __NAMESPACE__ . '\pre_get_comments', 99 );
add_filter( 'rest_prepare_comment', __NAMESPACE__ . '\rest_prepare_comment', PHP_INT_MAX, 2 );
add_filter( 'rest_comment_query', __NAMESPACE__ . '\rest_comment_query' );
add_filter( 'comment_feed_where', __NAMESPACE__ . '\comment_feed_where' );

/**
 * Only return feedback comments from the query when that type is specifically called for.
 *
 * @param WP_Comment_Query $query_ref Current instance of WP_Comment_Query (passed by reference).
 *
 * @return void
 */
function pre_get_comments( &$query_ref ) {
	$type_vars = array_intersect_key(
		$query_ref->query_vars,
		array_fill_keys( array( 'type', 'type__in', 'type__not_in' ), '' )
	);

	// Make sure all the type vars are arrays instead of strings.
	$type_vars = array_map(
		function( $var ) {
			return (array) $var;
		},
		$type_vars
	);

	$wants_feedback = in_array( COMMENT_TYPE, array_merge( $type_vars['type'], $type_vars['type__in'] ), true );

	if ( ! $wants_feedback ) {
		$type_vars['type__not_in'][] = COMMENT_TYPE;
	}

	$query_ref->query_vars['type__not_in'] = $type_vars['type__not_in'];
}

/**
 * Leave feedback comments out of comment feeds.
 *
 * Comment feeds build their own SQL instead of using WP_Comment_Query, so `pre_get_comments` doesn't reach them.
 *
 * @param string $where
 *
 * @return string
 */
function comment_feed_where( $where ) {
	global $wpdb;

	return $where . $wpdb->prepare( " AND {$wpdb->comments}.comment_type != %s", COMMENT_TYPE );
}

/**
 * Leave feedback comments out of REST comment lists for users who can't moderate them.
 *
 * @param array $args
 *
 * @return array
 */
function rest_comment_query( $args ) {
	if ( ! current_user_can( 'moderate_comments' ) ) {
		$args['type__not_in']   = (array) ( $args['type__not_in'] ?? array() );
		$args['type__not_in'][] = COMMENT_TYPE;
	}

	return $args;
}

/**
 * Only return feedback comments over REST to users who can read them.
 *
 * @param WP_REST_Response $response
 * @param WP_Comment       $comment
 *
 * @return WP_REST_Response
 */
function rest_prepare_comment( $response, $comment ) {
	if ( COMMENT_TYPE === $comment->comment_type && ! current_user_can( 'read_' . COMMENT_TYPE, $comment ) ) {
		return rest_convert_error_to_response( new WP_Error(
			'rest_comment_invalid_id',
			__( 'Invalid comment ID.', 'wordcamporg' ),
			array( 'status' => 404 )
		) );
	}

	return $response;
}
