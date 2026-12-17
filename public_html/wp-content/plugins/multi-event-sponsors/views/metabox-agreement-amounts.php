<?php
/**
 * The Agreement Amounts box on a Multi-Event Sponsor: one row per payment in the agreement.
 *
 * @var array     $rows       Saved rows, from MES_Agreement_Amounts::get_rows().
 * @var int       $blank_rows How many empty rows to add after them.
 * @var array     $currencies ISO code => name; empty when the list isn't available.
 * @var WP_Term[] $groups     Available mes_sponsor_group terms.
 */

$field     = MES_Agreement_Amounts::FIELD;
$group_ids = array_map( 'intval', wp_list_pluck( $groups, 'term_id' ) );
$all       = array_merge(
	$rows,
	array_fill(
		0,
		$blank_rows,
		array(
			'amount'   => '',
			'currency' => 'USD',
			'start'    => '',
			'end'      => '',
			'group_id' => 0,
			'note'     => '',
			'error'    => '',
		)
	)
);

?>
<p>
	Amounts from the sponsor agreement, for the Sponsor ROI report.
	Enter each payment as its own row, with the dates it covers.
	Only network admins can see or change this box.
	The amounts appear in the Sponsor ROI report to anyone who can run it, and are never shown on sponsor pages or copied to WordCamp sites.
</p>

<table class="widefat mes-agreement-amounts">
	<thead>
		<tr>
			<th scope="col">Amount</th>
			<th scope="col">Currency</th>
			<th scope="col">Start</th>
			<th scope="col">End</th>
			<th scope="col">Sponsor group</th>
			<th scope="col">Note</th>
		</tr>
	</thead>

	<tbody>
		<?php foreach ( $all as $index => $row ) : ?>
			<?php
			$name          = "{$field}[{$index}]";
			$amount        = is_float( $row['amount'] ) ? number_format( $row['amount'], 2, '.', '' ) : $row['amount'];
			$deleted_group = $row['group_id'] && ! in_array( (int) $row['group_id'], $group_ids, true );
			?>

			<tr>
				<td>
					<input
						type="text"
						inputmode="decimal"
						name="<?php echo esc_attr( $name ); ?>[amount]"
						value="<?php echo esc_attr( $amount ); ?>"
						aria-label="Amount"
						size="12"
					/>
				</td>

				<td>
					<?php if ( $currencies ) : ?>
						<select name="<?php echo esc_attr( $name ); ?>[currency]" aria-label="Currency">
							<?php if ( ! isset( $currencies[ $row['currency'] ] ) ) : ?>
								<option value="" selected>&mdash;</option>
							<?php endif; ?>

							<?php foreach ( $currencies as $code => $currency_name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $row['currency'], $code ); ?>>
									<?php echo esc_html( "$code — $currency_name" ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php else : ?>
						<input
							type="text"
							name="<?php echo esc_attr( $name ); ?>[currency]"
							value="<?php echo esc_attr( $row['currency'] ); ?>"
							aria-label="Currency"
							maxlength="3"
							size="4"
						/>
					<?php endif; ?>
				</td>

				<td>
					<input type="date" name="<?php echo esc_attr( $name ); ?>[start]" value="<?php echo esc_attr( $row['start'] ); ?>" aria-label="Start" />
				</td>

				<td>
					<input type="date" name="<?php echo esc_attr( $name ); ?>[end]" value="<?php echo esc_attr( $row['end'] ); ?>" aria-label="End" />
				</td>

				<td>
					<select name="<?php echo esc_attr( $name ); ?>[group_id]" aria-label="Sponsor group">
						<option value="0">Whole agreement</option>

						<?php if ( $deleted_group ) : ?>
							<?php // Keep the deleted group selected, so saving doesn't quietly re-scope the row. ?>
							<option value="<?php echo esc_attr( $row['group_id'] ); ?>" selected='selected'>
								<?php echo esc_html( sprintf( 'Deleted group (#%d)', $row['group_id'] ) ); ?>
							</option>
						<?php endif; ?>

						<?php foreach ( $groups as $group ) : ?>
							<option value="<?php echo esc_attr( $group->term_id ); ?>" <?php selected( $row['group_id'], $group->term_id ); ?>>
								<?php echo esc_html( $group->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>

				<td>
					<input type="text" name="<?php echo esc_attr( $name ); ?>[note]" value="<?php echo esc_attr( $row['note'] ); ?>" aria-label="Note" maxlength="200" />
				</td>
			</tr>

			<?php if ( '' !== $row['error'] ) : ?>
				<tr>
					<td colspan="6">
						<p class="mes-agreement-amounts-error"><?php echo esc_html( $row['error'] ); ?></p>
					</td>
				</tr>
			<?php endif; ?>

			<?php if ( $deleted_group ) : ?>
				<tr>
					<td colspan="6">
						<p class="mes-agreement-amounts-notice">
							<?php if ( '' === $row['error'] ) : ?>
								That sponsor group no longer exists. The amount still counts toward the agreement. Pick another group, or Whole agreement.
							<?php else : ?>
								<?php // The error above already says why the row doesn't count. ?>
								That sponsor group no longer exists. Pick another group, or Whole agreement.
							<?php endif; ?>
						</p>
					</td>
				</tr>
			<?php endif; ?>
		<?php endforeach; ?>
	</tbody>
</table>

<p class="description">To remove a row, clear its amount and update.</p>

<?php wp_nonce_field( MES_Agreement_Amounts::NONCE_ACTION, MES_Agreement_Amounts::NONCE_FIELD ); ?>
