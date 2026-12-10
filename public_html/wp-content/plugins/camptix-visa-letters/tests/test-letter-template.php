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
	 * The letter names the passport's issuing authority and states its dates, formatted.
	 */
	public function test_letter_states_the_passport_authority_and_dates() {
		list( , $letter_id ) = $this->make_paid_letter( 'passportdetails' );

		$this->set_visa_options( array( 'visa-letter-date-format' => 'F j, Y' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'The issuing authority of the passport is Ministry of the Interior, Zagreb.', $html );
		$this->assertStringContainsString( 'The passport was issued on March 5, 2021 and is valid until March 5, 2031.', $html );
		$this->assertStringNotContainsString( '2021-03-05', $html );
		$this->assertStringNotContainsString( '2031-03-05', $html );
	}

	/**
	 * A letter issued before these fields existed says nothing about them.
	 */
	public function test_letter_without_passport_details_omits_them() {
		list( , $letter_id ) = $this->make_paid_letter(
			'nopassportdetails',
			array(
				'passport_authority'   => '',
				'passport_issue_date'  => '',
				'passport_expiry_date' => '',
			)
		);

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringNotContainsString( 'issuing authority', $html );
		$this->assertStringNotContainsString( 'The passport was issued on', $html );
		$this->assertStringNotContainsString( 'valid until', $html );
	}

	/**
	 * With only one of the two dates, the letter states just that one.
	 */
	public function test_letter_with_only_an_expiry_date_states_just_that() {
		list( , $letter_id ) = $this->make_paid_letter( 'expiryonly', array( 'passport_issue_date' => '' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'The passport is valid until March 5, 2031.', $html );
		$this->assertStringNotContainsString( 'The passport was issued on', $html );
	}

	/**
	 * The address is presented as the attendee's home address.
	 */
	public function test_letter_presents_the_address_as_the_home_address() {
		list( , $letter_id ) = $this->make_paid_letter( 'homeaddress' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'The home address of Eva Horvat is:', $html );
		$this->assertStringContainsString( '1 Example Street, Zagreb, Croatia', $html );
		$this->assertStringNotContainsString( 'mailing address', $html );
	}

	/**
	 * Nationality reads as an adjective, and the passport is attributed to its issuer.
	 *
	 * The prototype produced "a citizen of Croatian" and did not say who issued the
	 * passport.
	 */
	public function test_nationality_and_passport_issuer_read_correctly() {
		list( , $letter_id ) = $this->make_paid_letter( 'wording' );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'who holds Croatian citizenship', $html );
		$this->assertStringContainsString( 'issued by Croatia', $html );
		$this->assertStringNotContainsString( 'a citizen of Croatian', $html );
	}

	/**
	 * A nationality that starts with a vowel needs no article fix-up.
	 *
	 * The sentence hardcoded "a %s citizen", so the letter read "a Indian citizen".
	 */
	public function test_nationality_starting_with_a_vowel_reads_correctly() {
		list( , $letter_id ) = $this->make_paid_letter( 'vowel', array( 'nationality' => 'Indian' ) );

		$html = CampTix_Addon_Visa_Letters::render_letter_html( $letter_id );

		$this->assertStringContainsString( 'who holds Indian citizenship', $html );
		$this->assertStringNotContainsString( 'a Indian', $html );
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
