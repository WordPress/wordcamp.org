<?php /** @var $sponsors_by_group  array */ ?>
<?php /** @var $sponsors           array */ ?>
<?php /** @var $groups             array */ ?>
<?php /** @var $sponsorship_levels array */ ?>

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
