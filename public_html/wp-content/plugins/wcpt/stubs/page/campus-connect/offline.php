<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40","top":"2rem","bottom":"4rem"}}},"layout":{"type":"constrained","contentSize":"700px"}} -->
<div class="wp-block-group" style="padding-top:2rem;padding-right:var(--wp--preset--spacing--40);padding-bottom:4rem;padding-left:var(--wp--preset--spacing--40)"><!-- wp:paragraph {"style":{"color":{"background":"#eeeeee"},"spacing":{"padding":{"top":"1em","right":"1em","bottom":"1em","left":"1em"}}}} -->
<p class="has-background" style="background-color:#eeeeee;padding-top:1em;padding-right:1em;padding-bottom:1em;padding-left:1em"><em>Organizers note:</em> Update this page with some basic information about your event. It will be stored in site visitors' browsers, and automatically shown if they try to visit the site without an internet connection.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>This page couldn't be loaded because you appear to be offline. Please try again once you have a network connection.</p>
<!-- /wp:paragraph -->

<!-- wp:heading -->
<h2 class="wp-block-heading">Location &amp; Date</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p><?php echo esc_html( get_wordcamp_date_range( $wordcamp ) ); ?><br>
<?php echo nl2br( esc_html( get_wordcamp_location( $wordcamp ) ) ); ?></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->
