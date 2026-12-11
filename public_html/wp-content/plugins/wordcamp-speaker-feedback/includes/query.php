<?php

namespace WordCamp\SpeakerFeedback\Query;

use WP_Comment, WP_Comment_Query, WP_Error, WP_REST_Response;
use const WordCamp\SpeakerFeedback\Comment\COMMENT_TYPE;

defined( 'WPINC' ) || die();

add_action( 'pre_get_comments', __NAMESPACE__ . '\pre_get_comments', 99 );
add_filter( 'rest_prepare_comment', __NAMESPACE__ . '\rest_prepare_comment', PHP_INT_MAX, 2 );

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
