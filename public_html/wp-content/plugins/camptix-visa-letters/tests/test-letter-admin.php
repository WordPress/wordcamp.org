<?php
/**
 * Tests for the wp-admin letter metaboxes, where organizers read and correct a letter.
 *
 * @package Camptix_Visa_Letters
 */

defined( 'WPINC' ) || die();

/**
 * Class Test_CampTix_Visa_Letters_Admin
 */
class Test_CampTix_Visa_Letters_Admin extends WP_UnitTestCase {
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
		unset( $_REQUEST['edit-visa-letter'] );
		$this->tear_down_visa_fixtures();
		parent::tear_down();
	}

	/**
	 * Render one of the letter metaboxes.
	 *
	 * @param callable $metabox   The metabox callback.
	 * @param int      $letter_id Letter post ID.
	 * @return string
	 */
	protected function render_metabox( $metabox, $letter_id ) {
		ob_start();
		$metabox( get_post( $letter_id ) );

		return ob_get_clean();
	}

	/**
	 * A letter as issued before the passport's authority and dates were collected.
	 *
	 * @param string $slug Unique-ish slug.
	 * @return int Letter post ID.
	 */
	protected function make_letter_without_passport_details( $slug ) {
		$this->set_visa_options();

		$details = array_diff_key(
			$this->letter_details(),
			array(
				'passport_authority'   => '',
				'passport_issue_date'  => '',
				'passport_expiry_date' => '',
			)
		);

		$attendee_id = $this->make_attendee( $slug, 'publish', $details );

		do_action( 'camptix_payment_result', "token-$slug", 2, array() );

		return $this->letters_for( $attendee_id )[0]->ID;
	}

	/**
	 * Submit the editable metabox for a letter, as an organizer saving the letter does.
	 *
	 * @param int   $letter_id Letter post ID.
	 * @param array $metas     The submitted `visa_letter_metas`.
	 */
	protected function submit_metabox( $letter_id, $metas ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$nonce = wp_create_nonce( 'edit-visa-letter-' . $user_id . '-' . $letter_id );
		$_POST = array(
			'edit-visa-letter'  => $nonce,
			'user_ID'           => $user_id,
			'post_ID'           => $letter_id,
			'visa_letter_metas' => $metas,
		);

		$_REQUEST['edit-visa-letter'] = $nonce;

		ctx_vl_save_letter_details( $letter_id );
	}

	/**
	 * An issued letter shows the passport details it was issued with, and a home address.
	 */
	public function test_sent_metabox_shows_the_passport_details() {
		list( , $letter_id ) = $this->make_paid_letter( 'adminsent' );

		$html = $this->render_metabox( 'ctx_vl_metabox_sent', $letter_id );

		$this->assertStringContainsString( 'Ministry of the Interior, Zagreb', $html );
		$this->assertStringContainsString( '2021-03-05', $html );
		$this->assertStringContainsString( '2031-03-05', $html );
		$this->assertStringContainsString( 'Home address', $html );
		$this->assertStringNotContainsString( 'Mailing address', $html );
	}

	/**
	 * A letter issued before the passport details were collected still shows, without a notice.
	 */
	public function test_sent_metabox_tolerates_a_letter_without_passport_details() {
		$letter_id = $this->make_letter_without_passport_details( 'adminlegacy' );

		$html = $this->render_metabox( 'ctx_vl_metabox_sent', $letter_id );

		$this->assertStringContainsString( 'AB1234567', $html );
		$this->assertStringContainsString( 'Passport issuing authority', $html );
	}

	/**
	 * The editable metabox offers the passport details, prefilled and decrypted.
	 */
	public function test_editable_metabox_offers_the_passport_details() {
		list( , $letter_id ) = $this->make_paid_letter( 'adminedit' );

		$html = $this->render_metabox( 'ctx_vl_metabox_editable', $letter_id );

		$this->assertStringContainsString( 'name="visa_letter_metas[passport_authority]"', $html );
		$this->assertStringContainsString( 'name="visa_letter_metas[passport_issue_date]"', $html );
		$this->assertStringContainsString( 'name="visa_letter_metas[passport_expiry_date]"', $html );
		$this->assertStringContainsString( 'value="Ministry of the Interior, Zagreb"', $html );
		$this->assertStringContainsString( 'value="2021-03-05"', $html );
		$this->assertStringContainsString( 'value="2031-03-05"', $html );
		$this->assertStringContainsString( 'Home address', $html );
	}

	/**
	 * The editable metabox renders for a letter that has no passport details yet.
	 */
	public function test_editable_metabox_tolerates_a_letter_without_passport_details() {
		$letter_id = $this->make_letter_without_passport_details( 'admineditlegacy' );

		$html = $this->render_metabox( 'ctx_vl_metabox_editable', $letter_id );

		$this->assertStringContainsString( 'name="visa_letter_metas[passport_expiry_date]"', $html );
		$this->assertStringContainsString( 'value="AB1234567"', $html );
	}

	/**
	 * Saving the metabox keeps the passport details, with the dates sealed.
	 *
	 * The save rebuilds the metas from a fixed list of fields, so a field missing from
	 * that list is dropped from the letter the moment an organizer corrects it.
	 */
	public function test_saving_the_metabox_keeps_the_passport_details() {
		list( , $letter_id ) = $this->make_paid_letter( 'adminsave' );

		$this->submit_metabox(
			$letter_id,
			$this->letter_details(
				array(
					'passport_authority'   => 'Police Administration Split',
					'passport_issue_date'  => '2022-06-01',
					'passport_expiry_date' => '2032-06-01',
				)
			)
		);

		$raw    = get_post_meta( $letter_id, 'visa_letter_metas', true );
		$stored = ctx_vl_open_metas( $raw );

		$this->assertSame( 'Police Administration Split', $stored['passport_authority'] );
		$this->assertSame( '2022-06-01', $stored['passport_issue_date'] );
		$this->assertSame( '2032-06-01', $stored['passport_expiry_date'] );
		$this->assertStringStartsWith( 'ctxvl1:', $raw['passport_issue_date'] );
		$this->assertStringStartsWith( 'ctxvl1:', $raw['passport_expiry_date'] );
	}

	/**
	 * Saving the metabox with the passport details left empty stores them empty, not as an error.
	 */
	public function test_saving_the_metabox_without_passport_details_is_allowed() {
		$letter_id = $this->make_letter_without_passport_details( 'adminsavelegacy' );

		$this->submit_metabox(
			$letter_id,
			array(
				'first_name'       => 'Eva',
				'last_name'        => 'Horvat',
				'email'            => 'eva@example.org',
				'passport_country' => 'Croatia',
				'passport_number'  => 'AB1234567',
				'nationality'      => 'Croatian',
			)
		);

		$stored = ctx_vl_open_metas( get_post_meta( $letter_id, 'visa_letter_metas', true ) );

		$this->assertSame( 'AB1234567', $stored['passport_number'] );
		$this->assertSame( '', $stored['passport_authority'] );
		$this->assertSame( '', $stored['passport_issue_date'] );
		$this->assertSame( '', $stored['passport_expiry_date'] );
		$this->assertFalse( CampTix_Addon_Visa_Letters::is_letter_incomplete( $letter_id ) );
	}
}
