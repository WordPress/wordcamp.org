<?php
/**
 * Tests for the rendered letter content.
 *
 * The letter is the artifact an embassy reads, so its wording and its date formatting
 * are behaviour, not presentation detail.
 *
 * @package Camptix_Visa_Letters
 */

defined( 'WPINC' ) || die();

/**
 * Class Test_CampTix_Visa_Letters_Template
 */
class Test_CampTix_Visa_Letters_Template extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;
	use Visa_Letter_Fixtures;

	/**
	 * The letter template calls get_wordcamp_post(), which switches to the root blog.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_up_visa_fixtures();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$this->remove_added_uploads();
		$this->tear_down_visa_fixtures();
		parent::tear_down();
	}

	/**
	 * The default logo is referenced by its filename, and handed to the PDF generator.
	 *
	 * The template printed the logo's full path on the server. The PDF generator only lets
	 * DomPDF read its own working folder, so the logo came out as a broken-image box.
	 */
	public function test_default_logo_is_referenced_by_filename() {
		list( , $letter_id ) = $this->make_paid_letter( 'logo' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( '<img src="wp-community-support.png"', $html );
		$this->assertStringNotContainsString( CTX_VL_DIR, $html );
		$this->assertSame(
			array( CTX_VL_DIR . '/admin/images/wp-community-support.png' ),
			CampTix_Addon_Visa_Letters::get_letter_image_files()
		);
	}

	/**
	 * An uploaded logo and signature are handed to the generator and referenced by filename.
	 */
	public function test_uploaded_logo_and_signature_are_referenced_by_filename() {
		$logo_id      = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$signature_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.png' );

		list( , $letter_id ) = $this->make_paid_letter( 'uploads' );

		$this->set_visa_options(
			array(
				'visa-letter-logo'      => $logo_id,
				'visa-letter-signature' => $signature_id,
			)
		);

		$logo      = get_attached_file( $logo_id );
		$signature = get_attached_file( $signature_id );
		$html      = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertSame( array( $logo, $signature ), CampTix_Addon_Visa_Letters::get_letter_image_files() );
		$this->assertStringContainsString( '<img src="' . basename( $logo ) . '"', $html );
		$this->assertStringContainsString( '<img src="' . basename( $signature ) . '"', $html );
		$this->assertStringNotContainsString( dirname( $logo ), $html );
	}

	/**
	 * An image that is gone from disk is not handed to the generator, which would fail to copy it.
	 */
	public function test_missing_image_file_is_not_handed_to_the_generator() {
		$logo_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		wp_delete_file( get_attached_file( $logo_id ) );

		$this->set_visa_options( array( 'visa-letter-logo' => $logo_id ) );

		$this->assertSame( array(), CampTix_Addon_Visa_Letters::get_letter_image_files() );
	}

	/**
	 * Assert that the details table has a row with this label and value.
	 *
	 * @param string $label The row's label, colon included.
	 * @param string $value The row's value.
	 * @param string $html  The rendered letter.
	 */
	protected function assert_details_row( $label, $value, $html ) {
		$this->assertMatchesRegularExpression(
			'#<td[^>]*class="[^"]*label[^"]*"[^>]*>\s*' . preg_quote( $label, '#' ) . '\s*</td>\s*<td[^>]*class="[^"]*value[^"]*"[^>]*>\s*' . preg_quote( $value, '#' ) . '\s*</td>#',
			$html,
			"The details table should have a \"$label\" row saying \"$value\"."
		);
	}

	/**
	 * The personal and passport details are laid out in a table, with the dates formatted.
	 */
	public function test_details_table_lists_the_personal_and_passport_details() {
		list( , $letter_id ) = $this->make_paid_letter( 'details' );

		$this->set_visa_options( array( 'visa-letter-date-format' => 'F j, Y' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'Personal details', $html );
		$this->assertStringContainsString( 'Passport details', $html );

		$this->assert_details_row( 'Nationality:', 'Croatian', $html );
		$this->assert_details_row( 'Date of birth:', 'April 17, 1990', $html );
		$this->assert_details_row( 'Home address:', '1 Example Street, Zagreb, Croatia', $html );
		$this->assert_details_row( 'Number:', 'AB1234567', $html );
		$this->assert_details_row( 'Issuing country:', 'Croatia', $html );
		$this->assert_details_row( 'Issuing authority:', 'Ministry of the Interior, Zagreb', $html );
		$this->assert_details_row( 'Issue date:', 'March 5, 2021', $html );
		$this->assert_details_row( 'Expiry date:', 'March 5, 2031', $html );

		$this->assertStringNotContainsString( '2021-03-05', $html );
		$this->assertStringNotContainsString( '2031-03-05', $html );
	}

	/**
	 * The details are stated once, in the table, and the opening sentence no longer repeats them.
	 */
	public function test_details_are_in_the_table_and_not_repeated_in_the_prose() {
		list( , $letter_id ) = $this->make_paid_letter( 'onceonly' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertSame( 1, substr_count( $html, 'AB1234567' ) );
		$this->assertStringNotContainsString( 'who holds', $html );
		$this->assertStringNotContainsString( 'was born on', $html );
		$this->assertStringNotContainsString( 'The issuing authority of the passport is', $html );
		$this->assertStringNotContainsString( 'The home address of', $html );
	}

	/**
	 * The opening sentence names the attendee in bold and says what the letter confirms.
	 */
	public function test_opening_sentence_names_the_attendee_in_bold() {
		list( , $letter_id ) = $this->make_paid_letter( 'opening' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'This letter is to confirm that <strong>Eva Horvat</strong> has purchased a ticket to attend', $html );
		$this->assertStringContainsString( 'The details for <strong>Eva Horvat</strong> are as follows:', $html );
	}

	/**
	 * A letter issued before the passport's authority and dates were collected has no rows for them.
	 */
	public function test_letter_without_passport_details_omits_their_rows() {
		list( , $letter_id ) = $this->make_paid_letter(
			'nopassportdetails',
			array(
				'passport_authority'   => '',
				'passport_issue_date'  => '',
				'passport_expiry_date' => '',
			)
		);

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assert_details_row( 'Number:', 'AB1234567', $html );
		$this->assertStringNotContainsString( 'Issuing authority:', $html );
		$this->assertStringNotContainsString( 'Issue date:', $html );
		$this->assertStringNotContainsString( 'Expiry date:', $html );
	}

	/**
	 * With only one of the two dates, the table lists just that one.
	 */
	public function test_letter_with_only_an_expiry_date_lists_just_that() {
		list( , $letter_id ) = $this->make_paid_letter( 'expiryonly', array( 'passport_issue_date' => '' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assert_details_row( 'Expiry date:', 'March 5, 2031', $html );
		$this->assertStringNotContainsString( 'Issue date:', $html );
	}

	/**
	 * The address is presented as the attendee's home address, keeping its line breaks.
	 */
	public function test_letter_presents_the_address_as_the_home_address() {
		list( , $letter_id ) = $this->make_paid_letter(
			'homeaddress',
			array( 'mailing_address' => "1 Example Street\nZagreb" )
		);

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertMatchesRegularExpression( '#Home address:\s*</td>\s*<td[^>]*>\s*1 Example Street<br ?/?>\s*Zagreb\s*</td>#', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'mailing address', $html );
	}

	/**
	 * A letter with no address and no date of birth, as an organizer can create one, has no empty rows.
	 */
	public function test_details_table_leaves_out_empty_personal_rows() {
		list( , $letter_id ) = $this->make_paid_letter(
			'sparse',
			array(
				'mailing_address' => '',
				'date_of_birth'   => '',
			)
		);

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assert_details_row( 'Nationality:', 'Croatian', $html );
		$this->assertStringNotContainsString( 'Home address:', $html );
		$this->assertStringNotContainsString( 'Date of birth:', $html );
	}

	/**
	 * The letter head gives the sender's name and address.
	 */
	public function test_letter_head_gives_the_sender_address() {
		list( , $letter_id ) = $this->make_paid_letter( 'sender' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'WordPress Community Support, PBC', $html );
		$this->assertStringContainsString( '660 4th St #119', $html );
		$this->assertStringContainsString( 'San Francisco, CA 94107, USA', $html );
	}

	/**
	 * A site can change the sender's address, or leave it out, with a filter.
	 */
	public function test_sender_address_can_be_filtered() {
		list( , $letter_id ) = $this->make_paid_letter( 'senderfilter' );

		$other_sender = static fn() => array( 'Example Events e.V.', '1 Example Square <b>', 'Berlin' );

		add_filter( 'camptix_visa_letter_sender_address', $other_sender );
		$replaced = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );
		remove_filter( 'camptix_visa_letter_sender_address', $other_sender );

		add_filter( 'camptix_visa_letter_sender_address', '__return_empty_array' );
		$removed = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );
		remove_filter( 'camptix_visa_letter_sender_address', '__return_empty_array' );

		// WordPress prints the break as `<br>` or `<br />`, depending on its version.
		$this->assertMatchesRegularExpression( '#Example Events e\.V\.<br ?/?>1 Example Square#', $replaced );
		$this->assertStringContainsString( '1 Example Square &lt;b&gt;', $replaced );
		$this->assertStringNotContainsString( 'WordPress Community Support, PBC', $replaced );
		$this->assertStringNotContainsString( 'WordPress Community Support, PBC', $removed );
	}

	/**
	 * The letter head states where the letter is from, taken from the WordCamp, before its date.
	 */
	public function test_letter_head_states_the_place_with_the_date() {
		$wordcamp_id = $this->make_wordcamp_post( '2027-05-27', '2027-05-29' );

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		update_post_meta( $wordcamp_id, 'Location', 'Zagreb, Croatia' );
		restore_current_blog();

		list( , $letter_id ) = $this->make_paid_letter( 'place' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );
		$date = get_the_date( 'F j, Y', $letter_id );

		$this->assertMatchesRegularExpression( '#<br />\s*Zagreb, Croatia, ' . preg_quote( $date, '#' ) . '\s*</td>#', $html );
	}

	/**
	 * Without a place to state, the letter head carries the date alone.
	 */
	public function test_letter_head_states_the_date_alone_without_a_place() {
		list( , $letter_id ) = $this->make_paid_letter( 'noplace' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );
		$date = get_the_date( 'F j, Y', $letter_id );

		$this->assertMatchesRegularExpression( '#<br />\s*' . preg_quote( $date, '#' ) . '\s*</td>#', $html );
	}

	/**
	 * The letter no longer pulls in its own web font over an insecure URL.
	 *
	 * It uses the fonts every other WordCamp PDF uses, which the generator keeps cached.
	 */
	public function test_letter_does_not_load_its_own_web_font() {
		list( , $letter_id ) = $this->make_paid_letter( 'fonts' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringNotContainsString( 'Open+Sans', $html );
		$this->assertStringNotContainsString( 'http://fonts.googleapis.com', $html );

		if ( class_exists( 'WordCamp_Docs_Template' ) ) {
			$this->assertStringContainsString( 'Noto+Sans', $html );
		}
	}

	/**
	 * The closing paragraph appears once.
	 */
	public function test_closing_paragraph_is_not_duplicated() {
		list( , $letter_id ) = $this->make_paid_letter( 'closing' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringNotContainsString( 'I would be happy to provide any further information', $html );
	}

	/**
	 * The date of birth is presented in the configured letter format, not raw ISO.
	 */
	public function test_date_of_birth_uses_the_configured_format() {
		$this->set_visa_options( array( 'visa-letter-date-format' => 'F j, Y' ) );

		list( , $letter_id ) = $this->make_paid_letter( 'dob' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'April 17, 1990', $html );
		$this->assertStringNotContainsString( '1990-04-17', $html );
	}

	/**
	 * A different configured format is honoured too, so the first test is not a fluke.
	 */
	public function test_date_format_setting_is_respected() {
		list( , $letter_id ) = $this->make_paid_letter( 'dobformat' );

		$this->set_visa_options( array( 'visa-letter-date-format' => 'j F Y' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( '17 April 1990', $html );
	}

	/**
	 * The letter shows the passport number it was issued with.
	 */
	public function test_letter_states_the_passport_number() {
		list( , $letter_id ) = $this->make_paid_letter( 'passport' );

		$this->assertStringContainsString(
			'AB1234567',
			CampTix_Addon_Visa_Letters::render_letter_html( $letter_id )
		);
	}

	/**
	 * With Canadian mode off, none of the Canada-specific content appears.
	 */
	public function test_canadian_content_is_absent_when_the_mode_is_off() {
		list( , $letter_id ) = $this->make_paid_letter(
			'nocanada',
			array(
				'entry_date' => '2026-11-03',
				'exit_date'  => '2026-11-10',
			)
		);

		$this->set_visa_options( array( 'visa-letter-canadian' => 0 ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringNotContainsString( 'enter Canada', $html );
		$this->assertStringNotContainsString( 'Registration confirmation number', $html );
	}

	/**
	 * With Canadian mode on, the letter carries the IRCC additions.
	 */
	public function test_canadian_mode_adds_confirmation_number_and_travel_dates() {
		list( , $letter_id ) = $this->make_paid_letter(
			'canada',
			array(
				'entry_date'      => '2026-11-03',
				'exit_date'       => '2026-11-10',
				'accommodation'   => 'Hotel Vancouver, 900 W Georgia St',
				'transaction_id'  => 'txn-canada',
			)
		);

		$this->set_visa_options(
			array(
				'visa-letter-canadian'    => 1,
				'visa-letter-date-format' => 'F j, Y',
			)
		);

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'Registration confirmation number', $html );
		$this->assertStringContainsString( 'txn-canada', $html );
		$this->assertStringContainsString( 'enter Canada', $html );
		$this->assertStringContainsString( 'November 3, 2026', $html );
		$this->assertStringContainsString( 'November 10, 2026', $html );
		$this->assertStringContainsString( 'Hotel Vancouver', $html );
	}
}
