<?php
/**
 * The template for displaying Comments.
 *
 * The area of the page that contains both current comments
 * and the comment form. The actual display of comments is
 * handled by a callback to wcbs_comment() which is
 * located in the functions.php file.
 *
 * @package WCBS
 * @since WCBS 1.0
 */
?>

<?php
	/*
	 * If the current post is protected by a password and
	 * the visitor has not yet entered the password we will
	 * return early without loading the comments.
	 */
if ( post_password_required() ) {
	return;
}
?>

	<div id="comments" class="comments-area">

	<?php // You can start editing here -- including this comment! ?>

	<?php if ( have_comments() ) : ?>
		<h2 class="comments-title">
			<?php
			$comments_number = (int) get_comments_number();
			$comments_post   = '<span>' . get_the_title() . '</span>';

			if ( 1 === $comments_number ) {
				printf(
					/* translators: %s: Post title. */
					wp_kses_post( __( 'One thought on &ldquo;%s&rdquo;', 'wordcamporg' ) ),
					wp_kses_post( $comments_post )
				);
			} else {
				printf(
					/* translators: 1: Number of comments, 2: Post title. */
					wp_kses_post( _n( '%1$s thought on &ldquo;%2$s&rdquo;', '%1$s thoughts on &ldquo;%2$s&rdquo;', $comments_number, 'wordcamporg' ) ),
					esc_html( number_format_i18n( $comments_number ) ),
					wp_kses_post( $comments_post )
				);
			}
			?>
		</h2>

		<?php if ( get_comment_pages_count() > 1 && get_option( 'page_comments' ) ) : // are there comments to navigate through ?>
		<nav role="navigation" id="comment-nav-above" class="site-navigation comment-navigation">
			<h1 class="assistive-text"><?php esc_html_e( 'Comment navigation', 'wordcamporg' ); ?></h1>
			<div class="nav-previous"><?php previous_comments_link( '&larr; ' . esc_html__( 'Older Comments', 'wordcamporg' ) ); ?></div>
			<div class="nav-next"><?php next_comments_link( esc_html__( 'Newer Comments', 'wordcamporg' ) . ' &rarr;' ); ?></div>
		</nav>
		<?php endif; // check for comment navigation ?>

		<ol class="commentlist">
			<?php
				/*
				 Loop through and list the comments. Tell wp_list_comments()
				 * to use wcbs_comment() to format the comments.
				 * If you want to overload this in a child theme then you can
				 * define wcbs_comment() and that will be used instead.
				 * See wcbs_comment() in functions.php for more.
				 */
				wp_list_comments( array( 'callback' => 'wcbs_comment' ) );
			?>
		</ol>

		<?php if ( get_comment_pages_count() > 1 && get_option( 'page_comments' ) ) : // are there comments to navigate through ?>
		<nav role="navigation" id="comment-nav-below" class="site-navigation comment-navigation">
			<h1 class="assistive-text"><?php esc_html_e( 'Comment navigation', 'wordcamporg' ); ?></h1>
			<div class="nav-previous"><?php previous_comments_link( '&larr; ' . esc_html__( 'Older Comments', 'wordcamporg' ) ); ?></div>
			<div class="nav-next"><?php next_comments_link( esc_html__( 'Newer Comments', 'wordcamporg' ) . ' &rarr;' ); ?></div>
		</nav>
		<?php endif; // check for comment navigation ?>

	<?php endif; // have_comments() ?>

	<?php
		// If comments are closed and there are no comments, let's leave a little note, shall we?
	if ( ! comments_open() && '0' != get_comments_number() && post_type_supports( get_post_type(), 'comments' ) ) :
		?>
		<p class="nocomments"><?php esc_html_e( 'Comments are closed.', 'wordcamporg' ); ?></p>
	<?php endif; ?>

	<?php comment_form(); ?>

</div><!-- #comments .comments-area -->
