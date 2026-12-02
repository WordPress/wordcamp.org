<?php
/**
 * The report: how many applications each flagship event has in each status, and what was awarded.
 *
 * @package WordCamp\Open_Horizons
 */

declare( strict_types = 1 );

namespace WordCamp\Open_Horizons;

defined( 'WPINC' ) || die();

/**
 * The statuses in which an application's awarded amount counts toward its event's total.
 */
const AWARDED_STATUSES = array( 'oh-accepted', 'oh-funded' );

/**
 * Counts the applications of each event by status, and adds up what was awarded.
 *
 * @return array[] Each event's `name`, `total`, `statuses` (counts keyed by status) and `awarded` (in USD, for
 *                 applications that are Accepted or Funded), keyed by `wordcamp` post ID, soonest event first.
 */
function get_report(): array {
	$statuses     = array_keys( get_statuses() );
	$applications = get_posts(
		array(
			'post_type'      => POST_TYPE,
			'post_status'    => $statuses,
			'posts_per_page' => -1,
		)
	);
	$report       = array();
	$event_ids    = array_unique(
		array_merge(
			get_flagship_event_ids(),
			array_map( static fn( \WP_Post $application ): int => (int) get_post_meta( $application->ID, '_oh_event_id', true ), $applications )
		)
	);

	foreach ( $event_ids as $event_id ) {
		// The file is plain text, and get_the_title() encodes entities.
		$name = html_entity_decode( get_the_title( $event_id ), ENT_QUOTES, 'UTF-8' );

		$report[ $event_id ] = array(
			'name'     => '' === $name ? __( '(deleted event)', 'wordcamporg' ) : $name,
			'total'    => 0,
			'statuses' => array_fill_keys( $statuses, 0 ),
			'awarded'  => 0.0,
		);
	}

	foreach ( $applications as $application ) {
		$event_id = (int) get_post_meta( $application->ID, '_oh_event_id', true );

		++$report[ $event_id ]['total'];
		++$report[ $event_id ]['statuses'][ $application->post_status ];

		if ( in_array( $application->post_status, AWARDED_STATUSES, true ) ) {
			$report[ $event_id ]['awarded'] += (float) get_post_meta( $application->ID, '_oh_awarded_amount', true );
		}
	}

	uksort(
		$report,
		static fn( int $a, int $b ): int => (int) get_post_meta( $a, 'Start Date (YYYY-mm-dd)', true ) <=> (int) get_post_meta( $b, 'Start Date (YYYY-mm-dd)', true )
	);

	return $report;
}

/**
 * Gets the report as rows of text, headings first: what the screen shows and the file holds.
 *
 * @return array[]
 */
function get_report_rows(): array {
	$rows = array(
		array_merge(
			array( __( 'Event', 'wordcamporg' ), __( 'Applications', 'wordcamporg' ) ),
			array_values( get_statuses() ),
			array( __( 'Awarded (USD)', 'wordcamporg' ) )
		),
	);

	foreach ( get_report() as $event ) {
		$rows[] = array_merge(
			array( $event['name'], (string) $event['total'] ),
			array_map( 'strval', array_values( $event['statuses'] ) ),
			array( number_format( $event['awarded'], 2, '.', '' ) )
		);
	}

	return $rows;
}

/**
 * Keeps a spreadsheet from running a cell as a formula: one that starts like a formula gets an apostrophe.
 *
 * @param string $value The cell.
 * @return string
 */
function esc_csv_cell( string $value ): string {
	return in_array( mb_substr( ltrim( $value ), 0, 1 ), array( '=', '+', '-', '@' ), true ) ? "'" . $value : $value;
}

/**
 * Adds the report's screen.
 */
function add_report_page(): void {
	add_submenu_page(
		'edit.php?post_type=' . POST_TYPE,
		__( 'Report', 'wordcamporg' ),
		__( 'Report', 'wordcamporg' ),
		CAPABILITY,
		'oh-report',
		__NAMESPACE__ . '\render_report_page'
	);
}
add_action( 'admin_menu', __NAMESPACE__ . '\add_report_page' );

/**
 * Renders the report's screen: the report as a table, and a link to download it.
 */
function render_report_page(): void {
	$rows     = get_report_rows();
	$headings = array_shift( $rows );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Report', 'wordcamporg' ); ?></h1>
		<p><?php esc_html_e( 'Applications for each flagship event, by status. The awarded amount adds up the applications that are Accepted or Funded.', 'wordcamporg' ); ?></p>

		<table class="widefat striped">
			<thead>
				<tr>
					<?php foreach ( $headings as $heading ) : ?>
						<th scope="col"><?php echo esc_html( $heading ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<?php foreach ( $row as $cell ) : ?>
							<td><?php echo esc_html( $cell ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<p>
			<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=oh_report' ), 'oh_report' ) ); ?>">
				<?php esc_html_e( 'Download CSV', 'wordcamporg' ); ?>
			</a>
		</p>
	</div>
	<?php
}

/**
 * Sends the report as a CSV file.
 */
function download_report(): void {
	check_admin_referer( 'oh_report' );

	if ( ! current_user_can( CAPABILITY ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to download this report.', 'wordcamporg' ), 403 );
	}

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="open-horizons-report-' . gmdate( 'Y-m-d' ) . '.csv"' );

	$file = fopen( 'php://output', 'w' );

	foreach ( get_report_rows() as $row ) {
		// Only the event's name: the other cells are numbers, which may start with a minus.
		$row[0] = esc_csv_cell( $row[0] );

		fputcsv( $file, $row, ',', '"', '' );
	}

	exit;
}
add_action( 'admin_post_oh_report', __NAMESPACE__ . '\download_report' );
