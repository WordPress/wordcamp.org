<?php
/**
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Views\HTML\Sponsor_ROI;
defined( 'WPINC' ) || die();

/** @var array $compiled The portfolio map from compile_report_data(). */
?>

<?php if ( empty( $compiled ) ) : ?>
	<p>No sponsors found for the given parameters.</p>
<?php else : ?>
	<?php foreach ( $compiled as $key => $portfolio ) : ?>
		<h3>
			<?php echo esc_html( $portfolio['sponsor_name'] ); ?>
			<?php if ( $portfolio['mes_id'] ) : ?>
				<small>(MES agreement #<?php echo absint( $portfolio['mes_id'] ); ?>)</small>
			<?php else : ?>
				<small>(local sponsorship)</small>
			<?php endif; ?>
		</h3>

		<table class="widefat striped" style="max-width: 700px;">
			<tbody>
			<tr>
				<td>Events sponsored</td>
				<td><?php echo esc_html( number_format_i18n( $portfolio['totals']['camp_count'] ) ); ?></td>
			</tr>
			<?php if ( $portfolio['mes_id'] ) : ?>
				<tr>
					<td>Camp invoices (USD)</td>
					<td><?php echo esc_html( number_format_i18n( $portfolio['totals']['invoice_spend_usd'], 2 ) ); ?></td>
				</tr>
				<tr>
					<td>Agreement amounts (USD)</td>
					<td>
						<?php echo esc_html( number_format_i18n( $portfolio['totals']['agreement_usd'], 2 ) ); ?>
						<?php if ( $portfolio['totals']['agreement_prorated'] ) : ?>
							<em>— prorated to the date range</em>
						<?php endif; ?>
						<?php if ( 1 === $portfolio['totals']['agreement_skipped'] ) : ?>
							<br /><em>1 amount on the agreement has an error and isn't counted. Fix it on the agreement.</em>
						<?php elseif ( $portfolio['totals']['agreement_skipped'] > 1 ) : ?>
							<br /><em><?php echo absint( $portfolio['totals']['agreement_skipped'] ); ?> amounts on the agreement have errors and aren't counted. Fix them on the agreement.</em>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<td>Total spend (USD)</td>
					<td><?php echo esc_html( number_format_i18n( $portfolio['totals']['spend_usd'], 2 ) ); ?></td>
				</tr>
			<?php else : ?>
				<tr>
					<td>Total spend (USD, camp invoices)</td>
					<td><?php echo esc_html( number_format_i18n( $portfolio['totals']['spend_usd'], 2 ) ); ?></td>
				</tr>
			<?php endif; ?>
			<tr>
				<td>Registered attendees reached</td>
				<td><?php echo esc_html( number_format_i18n( $portfolio['totals']['registered'] ) ); ?></td>
			</tr>
			<tr>
				<td>Checked-in attendees reached</td>
				<td>
					<?php echo esc_html( number_format_i18n( $portfolio['totals']['attended'] ) ); ?>
					<?php if ( $portfolio['totals']['unmeasured_camps'] > 0 ) : ?>
						<em>
							— attendance not measured at
							<?php echo absint( $portfolio['totals']['unmeasured_camps'] ); ?>
							of
							<?php echo absint( $portfolio['totals']['camp_count'] ); ?>
							events
						</em>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<td>Cost per registered attendee</td>
				<td>
					<?php echo null !== $portfolio['ratios']['cost_per_registered'] ? esc_html( number_format_i18n( $portfolio['ratios']['cost_per_registered'], 2 ) ) : '—'; ?>
				</td>
			</tr>
			<tr>
				<td>Cost per checked-in attendee</td>
				<td>
					<?php echo null !== $portfolio['ratios']['cost_per_attended'] ? esc_html( number_format_i18n( $portfolio['ratios']['cost_per_attended'], 2 ) ) : '—'; ?>
					<?php if ( $portfolio['totals']['unmeasured_camps'] > 0 && null !== $portfolio['ratios']['cost_per_attended'] ) : ?>
						<em>
							— from the
							<?php echo esc_html( number_format_i18n( $portfolio['totals']['measured_spend_usd'], 2 ) ); ?>
							spent at measured events
						</em>
					<?php endif; ?>
				</td>
			</tr>
			</tbody>
		</table>

		<?php if ( ! empty( $portfolio['camps'] ) ) : ?>
			<table class="widefat striped" style="max-width: 900px; margin-top: 8px;">
				<thead>
				<tr>
					<th>WordCamp</th>
					<th>Event Date</th>
					<th>Tier</th>
					<th>Spend (USD)</th>
					<th>Registered</th>
					<th>Checked In</th>
				</tr>
				</thead>
				<tbody>
				<?php foreach ( $portfolio['camps'] as $camp ) : ?>
					<tr>
						<td><?php echo esc_html( $camp['wordcamp_name'] ); ?></td>
						<td><?php echo esc_html( $camp['event_date'] ); ?></td>
						<td><?php echo esc_html( $camp['tier'] ); ?></td>
						<td>
							<?php echo esc_html( number_format_i18n( $camp['spend_usd'] ?? 0, 2 ) ); ?>
							<?php if ( empty( $camp['has_invoice'] ) ) : ?>
								<em>(no invoice)</em>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( number_format_i18n( $camp['registered'] ) ); ?></td>
						<td>
							<?php if ( ! empty( $camp['attendance_measured'] ) ) : ?>
								<?php echo esc_html( number_format_i18n( $camp['attended'] ) ); ?>
							<?php elseif ( ! empty( $camp['attended'] ) ) : ?>
								not measured (only <?php echo esc_html( number_format_i18n( $camp['attended'] ) ); ?> checked in)
							<?php else : ?>
								not measured
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	<?php endforeach; ?>

	<p class="description" style="margin-top: 16px;">
		Camp invoices count paid invoices only (optionally paid + sent), normalized to USD at the event-date exchange rate.
		Registered = published attendee records; Checked In = attendees marked as attended via CampTix check-in.
		"Not measured" means in-platform check-in wasn't used at that event, or too few attendees were checked in (under 25% by default) to count — the attendance there is unknown, not zero.
		Reach numbers are whole-event audiences reached by the sponsor's placement, not per-sponsor interactions.
		Agreement amounts are entered on the Multi-Event Sponsor agreement by network admins, as agreed, not as paid, and Total spend adds them to the camp invoices.
		Each is converted to USD at its start date, and when its dates reach outside the date range, only the days inside count.
		For cost per checked-in attendee, agreement amounts are split across events by registered attendees, and only the measured events' share counts.
	</p>
<?php endif; ?>
