<?php
/**
 * Multi-select of the sponsor groups a WordCamp belongs to.
 *
 * @var string $field_name   Name attribute for the field.
 * @var array  $groups       Available mes_sponsor_group terms.
 * @var array  $selected     Term IDs currently assigned to the camp.
 * @var bool   $protected    Whether the field is locked for this user.
 * @var int    $site_id      The camp's site, if it has one.
 * @var string $cb_push_name Name attribute for the "Push new sponsors to site" checkbox.
 */

?>
<select
	id="<?php echo esc_attr( $field_name ); ?>"
	name="<?php echo esc_attr( $field_name ); ?>[]"
	multiple
	size="<?php echo esc_attr( min( 8, max( 3, count( $groups ) ) ) ); ?>"
	<?php disabled( $protected ); ?>
>
	<?php foreach ( $groups as $group ) : ?>
		<option value="<?php echo esc_attr( $group->term_id ); ?>" <?php selected( in_array( $group->term_id, $selected, true ) ); ?>>
			<?php echo esc_html( $group->name ); ?>
		</option>
	<?php endforeach; ?>
</select>

<br />
<em>A camp can belong to multiple groups. Sponsors targeting any of them are placed on this camp.</em>

<?php if ( $site_id && ! $protected ) : ?>
	<br />
	<label>
		<input type="checkbox" name="<?php echo esc_attr( $cb_push_name ); ?>" value="1" />
		Push new sponsors to site
	</label>

	<br />
	<em>That won't push updates from existing sponsors. For that, please <a href="<?php echo esc_url( admin_url( 'edit.php?post_type=mes' ) ); ?>">Edit a sponsor</a> and click the
	<span class="dashicons dashicons-heart">
		<span class="screen-reader-text">heart</span>
	</span>
	icon in the toolbar.</em>

<?php endif;
