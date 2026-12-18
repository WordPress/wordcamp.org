<?php

defined( 'WPINC' ) || die();

/**
 * @var array    $camptix_opts
 * @var string   $letter_number
 * @var string   $letter_date
 * @var array    $letter_metas
 * @var string   $logo
 * @var string[] $sender_address
 */

$first_name       = ! empty( $letter_metas['first_name'] ) ? $letter_metas['first_name'] : '';
$last_name        = ! empty( $letter_metas['last_name'] ) ? $letter_metas['last_name'] : '';
$full_name        = trim( $first_name . ' ' . $last_name );
$passport_country = ! empty( $letter_metas['passport_country'] ) ? $letter_metas['passport_country'] : '';
$passport_number  = ! empty( $letter_metas['passport_number'] ) ? $letter_metas['passport_number'] : '';
$date_of_birth    = ! empty( $letter_metas['date_of_birth'] ) ? $letter_metas['date_of_birth'] : '';
$nationality      = ! empty( $letter_metas['nationality'] ) ? $letter_metas['nationality'] : '';
$mailing_address  = ! empty( $letter_metas['mailing_address'] ) ? $letter_metas['mailing_address'] : '';

// Letters issued before these were collected have none of them.
$passport_authority   = ! empty( $letter_metas['passport_authority'] ) ? $letter_metas['passport_authority'] : '';
$passport_issue_date  = ! empty( $letter_metas['passport_issue_date'] ) ? $letter_metas['passport_issue_date'] : '';
$passport_expiry_date = ! empty( $letter_metas['passport_expiry_date'] ) ? $letter_metas['passport_expiry_date'] : '';

$event_name      = ! empty( $camptix_opts['event_name'] ) ? $camptix_opts['event_name'] : '';
$event_venue     = ! empty( $camptix_opts['visa-letter-event-venue'] ) ? $camptix_opts['visa-letter-event-venue'] : '';
$organizer_name  = ! empty( $camptix_opts['visa-letter-organizer-name'] ) ? $camptix_opts['visa-letter-organizer-name'] : '';
$organizer_title = ! empty( $camptix_opts['visa-letter-organizer-title'] ) ? $camptix_opts['visa-letter-organizer-title'] : __( 'Organizer', 'wordcamporg' );
$organizer_email = ! empty( $camptix_opts['visa-letter-organizer-email'] ) ? $camptix_opts['visa-letter-organizer-email'] : '';
$organizer_phone = ! empty( $camptix_opts['visa-letter-organizer-phone'] ) ? $camptix_opts['visa-letter-organizer-phone'] : '';
$custom_note     = ! empty( $camptix_opts['visa-letter-custom-note'] ) ? $camptix_opts['visa-letter-custom-note'] : '';

$letter_date_format = ! empty( $camptix_opts['visa-letter-date-format'] ) ? $camptix_opts['visa-letter-date-format'] : 'F j, Y';

// Present the date of birth in the configured letter date format.
if ( ! empty( $date_of_birth ) ) {
	$dob_timestamp = strtotime( $date_of_birth );
	if ( $dob_timestamp ) {
		$date_of_birth = date_i18n( $letter_date_format, $dob_timestamp );
	}
}

// Present the passport dates in the configured letter date format too.
foreach ( array( 'passport_issue_date', 'passport_expiry_date' ) as $vl_date_var ) {
	if ( ! empty( $$vl_date_var ) && strtotime( $$vl_date_var ) ) {
		$$vl_date_var = date_i18n( $letter_date_format, strtotime( $$vl_date_var ) );
	}
}

// Canadian compliance (IRCC) additions.
$canadian            = ! empty( $camptix_opts['visa-letter-canadian'] );
$transaction_id      = ! empty( $letter_metas['transaction_id'] ) ? $letter_metas['transaction_id'] : '';
$confirmation_number = $transaction_id ? $transaction_id : $letter_number;
$entry_date          = ! empty( $letter_metas['entry_date'] ) ? $letter_metas['entry_date'] : '';
$exit_date           = ! empty( $letter_metas['exit_date'] ) ? $letter_metas['exit_date'] : '';
$accommodation       = ! empty( $letter_metas['accommodation'] ) ? $letter_metas['accommodation'] : '';
foreach ( array( 'entry_date', 'exit_date' ) as $vl_date_var ) {
	if ( ! empty( $$vl_date_var ) && strtotime( $$vl_date_var ) ) {
		$$vl_date_var = date_i18n( $letter_date_format, strtotime( $$vl_date_var ) );
	}
}

// Signature image.
$signature_image = '';
if ( ! empty( $camptix_opts['visa-letter-signature'] ) ) {
	$signature_image = get_attached_file( $camptix_opts['visa-letter-signature'] );
}

// Try to get the event's dates and location from the WordCamp post.
$wordcamp_start = '';
$wordcamp_end   = '';
$letter_place   = '';
if ( function_exists( 'get_wordcamp_post' ) ) {
	$wordcamp = get_wordcamp_post();
	if ( $wordcamp ) {
		$wordcamp_start = ! empty( $wordcamp->meta['Start Date (YYYY-mm-dd)'][0] ) ? date_i18n( 'F j, Y', $wordcamp->meta['Start Date (YYYY-mm-dd)'][0] ) : '';
		$wordcamp_end   = ! empty( $wordcamp->meta['End Date (YYYY-mm-dd)'][0] ) ? date_i18n( 'F j, Y', $wordcamp->meta['End Date (YYYY-mm-dd)'][0] ) : $wordcamp_start;
		$letter_place   = ! empty( $wordcamp->meta['Location'][0] ) ? $wordcamp->meta['Location'][0] : '';
	}
}

// The two halves of the details table. A row with nothing to say is left out.
$personal_details = array_filter(
	array(
		__( 'Nationality:', 'wordcamporg' )   => esc_html( $nationality ),
		__( 'Date of birth:', 'wordcamporg' ) => esc_html( $date_of_birth ),
		__( 'Home address:', 'wordcamporg' )  => nl2br( esc_html( $mailing_address ) ),
	)
);
$passport_details = array_filter(
	array(
		__( 'Number:', 'wordcamporg' )            => esc_html( $passport_number ),
		__( 'Issuing country:', 'wordcamporg' )   => esc_html( $passport_country ),
		__( 'Issuing authority:', 'wordcamporg' ) => esc_html( $passport_authority ),
		__( 'Issue date:', 'wordcamporg' )        => esc_html( $passport_issue_date ),
		__( 'Expiry date:', 'wordcamporg' )       => esc_html( $passport_expiry_date ),
	)
);

$sender_address = isset( $sender_address ) ? (array) $sender_address : array();
$line_breaks    = array( 'br' => array() );

?>

<html>
<head>
	<meta charset="UTF-8">
	<?php
	// The fonts every other WordCamp PDF uses, which the generator keeps cached. WordCamp Docs
	// provides them along with the generator, so they are only missing when no PDF is made.
	if ( class_exists( 'WordCamp_Docs_Template' ) ) {
		WordCamp_Docs_Template::font_header_html();
	} else {
		echo '<style type="text/css">body { font-family: sans-serif; }</style>';
	}
	?>
	<style type="text/css">
		@page {
			margin: 12mm 20mm;
		}

		body {
			margin: 0;
			padding: 0;
			font-size: 10pt;
			font-weight: 400;
			/* DomPDF multiplies the font's own line height, which is already generous in Noto Sans. */
			line-height: 1;
			color: #000;
			/* DomPDF only breaks lines at spaces and hyphens, so a long value without them would widen the details table past the page. */
			overflow-wrap: anywhere;
		}

		p {
			margin: 0 0 1em;
		}

		table {
			border-collapse: collapse;
		}

		.logo img {
			max-width: 70mm;
			max-height: 18mm;
		}

		.letter-head {
			width: 100%;
			margin: 4mm 0 6mm;
		}

		.letter-head td {
			padding: 0;
			vertical-align: top;
		}

		.letter-head .sender {
			font-size: 9pt;
		}

		.letter-head .reference {
			text-align: right;
		}

		.details {
			width: 100%;
			margin: 0 0 1.3em;
			border: 0.75pt solid #c8c8c8;
		}

		.details .half {
			width: 50%;
			padding: 0;
			vertical-align: top;
		}

		.details .half + .half {
			border-left: 0.75pt solid #c8c8c8;
		}

		.details table {
			width: 100%;
		}

		.details th,
		.details .label,
		.details .value {
			padding: 1mm 1.5mm;
			text-align: left;
			vertical-align: top;
		}

		.details .label,
		.details .value {
			border-top: 0.75pt solid #c8c8c8;
		}

		.details .label {
			width: 1%;
			padding-right: 4mm;
			white-space: nowrap;
		}

		/* A table, because DomPDF never splits a table row: the signature moves to the next page whole. */
		.signature {
			margin-top: 1.3em;
		}

		.signature td {
			padding: 0;
		}

		.signature p {
			margin: 0;
		}

		.signature img {
			max-width: 55mm;
			max-height: 13mm;
			margin: 1mm 0;
		}

		.signature .room-to-sign {
			height: 13mm;
		}
	</style>
</head>
<body>

<div class="logo">
	<img src="<?php echo esc_attr( basename( $logo ) ); ?>" alt="">
</div>

<table class="letter-head">
	<tr>
		<td class="sender">
			<?php echo wp_kses( implode( '<br />', array_map( 'esc_html', $sender_address ) ), $line_breaks ); ?>
		</td>
		<td class="reference">
			<?php
			// translators: visa letter reference number.
			printf( esc_html__( 'Ref: %s', 'wordcamporg' ), esc_html( $letter_number ) );
			?>
			<br />
			<?php echo esc_html( $letter_place ? $letter_place . ', ' . $letter_date : $letter_date ); ?>
		</td>
	</tr>
</table>

<div class="letter-body">
	<p><?php esc_html_e( 'To Whom It May Concern:', 'wordcamporg' ); ?></p>

	<p>
		<?php
		printf(
			/* translators: 1: attendee's full name, 2: event name */
			esc_html__( 'This letter is to confirm that %1$s has purchased a ticket to attend %2$s, a community-organized event focusing on WordPress development and technology.', 'wordcamporg' ),
			'<strong>' . esc_html( $full_name ) . '</strong>',
			esc_html( $event_name )
		);
		?>
	</p>

	<p>
		<?php
		printf(
			/* translators: %s: attendee's full name */
			esc_html__( 'The details for %s are as follows:', 'wordcamporg' ),
			'<strong>' . esc_html( $full_name ) . '</strong>'
		);
		?>
	</p>

	<table class="details">
		<tr>
			<td class="half">
				<table>
					<tr>
						<th colspan="2"><?php esc_html_e( 'Personal details', 'wordcamporg' ); ?></th>
					</tr>
					<?php foreach ( $personal_details as $detail_label => $detail_value ) : ?>
					<tr>
						<td class="label"><?php echo esc_html( $detail_label ); ?></td>
						<td class="value"><?php echo wp_kses( $detail_value, $line_breaks ); ?></td>
					</tr>
					<?php endforeach; ?>
				</table>
			</td>
			<td class="half">
				<table>
					<tr>
						<th colspan="2"><?php esc_html_e( 'Passport details', 'wordcamporg' ); ?></th>
					</tr>
					<?php foreach ( $passport_details as $detail_label => $detail_value ) : ?>
					<tr>
						<td class="label"><?php echo esc_html( $detail_label ); ?></td>
						<td class="value"><?php echo wp_kses( $detail_value, $line_breaks ); ?></td>
					</tr>
					<?php endforeach; ?>
				</table>
			</td>
		</tr>
	</table>

	<?php if ( $canadian && ! empty( $confirmation_number ) ) : ?>
	<p>
		<?php
		printf(
			/* translators: %s: registration confirmation number */
			esc_html__( 'Registration confirmation number: %s', 'wordcamporg' ),
			esc_html( $confirmation_number )
		);
		?>
	</p>
	<?php endif; ?>

	<?php if ( ! empty( $wordcamp_start ) && ! empty( $event_venue ) ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: event name, 2: first name, 3: event venue, 4: start date, 5: end date */
			esc_html__( 'Attending %1$s will require %2$s to be at %3$s from %4$s through %5$s.', 'wordcamporg' ),
			esc_html( $event_name ),
			esc_html( $first_name ),
			esc_html( $event_venue ),
			esc_html( $wordcamp_start ),
			esc_html( $wordcamp_end )
		);
		?>
	</p>
	<?php elseif ( ! empty( $wordcamp_start ) ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: event name, 2: first name, 3: start date, 4: end date */
			esc_html__( 'Attending %1$s will require %2$s to be present from %3$s through %4$s.', 'wordcamporg' ),
			esc_html( $event_name ),
			esc_html( $first_name ),
			esc_html( $wordcamp_start ),
			esc_html( $wordcamp_end )
		);
		?>
	</p>
	<?php endif; ?>

	<?php if ( $canadian && ! empty( $entry_date ) && ! empty( $exit_date ) ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: first name, 2: last name, 3: entry date, 4: exit date */
			esc_html__( '%1$s %2$s intends to enter Canada on %3$s and depart on %4$s.', 'wordcamporg' ),
			esc_html( $first_name ),
			esc_html( $last_name ),
			esc_html( $entry_date ),
			esc_html( $exit_date )
		);
		?>
	</p>
	<?php endif; ?>

	<?php if ( $canadian && ! empty( $accommodation ) ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: first name, 2: last name */
			esc_html__( 'During their stay, %1$s %2$s will be accommodated at:', 'wordcamporg' ),
			esc_html( $first_name ),
			esc_html( $last_name )
		);
		?>
		<br />
		<?php echo nl2br( esc_html( $accommodation ) ); ?>
	</p>
	<?php endif; ?>

	<p>
		<?php esc_html_e( 'WordPress is web software used to create websites and blogs. The core software is built by hundreds of community volunteers. The mission of the WordPress open source project is to democratize publishing through Open Source, GPL software.', 'wordcamporg' ); ?>
	</p>

	<?php if ( ! empty( $custom_note ) ) : ?>
	<p><?php echo nl2br( esc_html( $custom_note ) ); ?></p>
	<?php endif; ?>

	<p>
		<?php
		printf(
			/* translators: 1: first name, 2: last name */
			esc_html__( 'We kindly request that you grant %1$s %2$s the necessary visa to attend this event. Should you require any additional information, please do not hesitate to contact us.', 'wordcamporg' ),
			esc_html( $first_name ),
			esc_html( $last_name )
		);
		?>
	</p>
</div>

<table class="signature">
	<tr>
		<td>
			<p><?php esc_html_e( 'Sincerely,', 'wordcamporg' ); ?></p>
			<?php if ( ! empty( $signature_image ) ) : ?>
				<div class="signature-image">
					<img src="<?php echo esc_attr( basename( $signature_image ) ); ?>" alt="<?php esc_attr_e( 'Signature', 'wordcamporg' ); ?>">
				</div>
			<?php else : ?>
				<div class="room-to-sign"></div>
			<?php endif; ?>
			<?php if ( ! empty( $organizer_name ) ) : ?>
				<p><?php echo esc_html( $organizer_name ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $organizer_title ) ) : ?>
				<p><?php echo esc_html( $organizer_title ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( $event_name ); ?></p>
			<?php if ( ! empty( $organizer_email ) ) : ?>
				<p><?php echo esc_html( $organizer_email ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $organizer_phone ) ) : ?>
				<p><?php echo esc_html( $organizer_phone ); ?></p>
			<?php endif; ?>
		</td>
	</tr>
</table>

</body>
</html>
