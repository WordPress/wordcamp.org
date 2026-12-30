<?php
/**
 * The [multi-event-sponsors] shortcode: each sponsor group's sponsors, by level.
 *
 * @var array $sponsors_by_group  Group term ID => level post ID => sponsor post IDs.
 * @var array $sponsors           Sponsor posts, by ID.
 * @var array $groups             Sponsor group terms, by ID.
 * @var array $sponsorship_levels Sponsorship level posts, by ID.
 */

?>

<?php foreach ( $sponsors_by_group as $group_id => $levels ) : ?>

	<?php
	if ( empty( $groups[ $group_id ] ) ) {
		continue;
	}
	?>

	If your WordCamp is in the <?php echo esc_html( $groups[ $group_id ]->name ); ?> group:

	<ul>
		<?php foreach( $levels as $level_id => $sponsor_ids ) : ?>
			<?php foreach( $sponsor_ids as $sponsor_id ) : ?>

				<li>
					<a href="<?php echo esc_attr( esc_url( get_permalink( $sponsor_id ) ) ); ?>"><?php echo esc_html( $sponsors[ $sponsor_id ]->post_title ); ?></a> is a
					<a href="<?php echo esc_attr( esc_url( get_permalink( $level_id ) ) ); ?>"><?php echo esc_html( $sponsorship_levels[ $level_id ]->post_title ); ?></a> for your event.
				</li>

			<?php endforeach; ?>
		<?php endforeach; ?>
	</ul>

<?php endforeach;
