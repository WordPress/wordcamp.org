<?php

defined( 'WPINC' ) || die();

require_once __DIR__ . '/trait-wordcamp-root-blog.php';

/**
 * Who can change an order's payment details.
 *
 * @covers CampTix_Plugin::protect_payment_meta
 * @covers CampTix_Plugin::skip_imported_payment_meta
 */
class Test_CampTix_Payment_Meta extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * @var int
	 */
	protected $attendee_id;

	/**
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
	 * An organizer, and an attendee of their event with a recorded payment.
	 */
	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/post.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->attendee_id = self::factory()->post->create( array(
			'post_type'   => 'tix_attendee',
			'post_status' => 'publish',
		) );

		update_post_meta( $this->attendee_id, 'tix_transaction_id', 'txn-1' );
	}

	/**
	 * Reset the custom field form.
	 */
	public function tear_down() {
		unset( $_POST['metakeyselect'], $_POST['metakeyinput'], $_POST['metavalue'] );

		parent::tear_down();
	}

	/**
	 * Submit the custom field form of the attendee's edit screen.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 */
	protected function submit_custom_field( $key, $value ) {
		$_POST['metakeyselect'] = '#NONE#';
		$_POST['metakeyinput']  = $key;
		$_POST['metavalue']     = $value;

		add_meta( $this->attendee_id );
	}

	/**
	 * @dataProvider data_payment_keys
	 */
	public function test_payment_details_are_not_custom_fields( $key ) {
		$this->assertTrue( current_user_can( 'edit_post', $this->attendee_id ) );

		$this->assertTrue( is_protected_meta( $key, 'post' ) );
		$this->assertFalse( current_user_can( 'add_post_meta', $this->attendee_id, $key ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $this->attendee_id, $key ) );
		$this->assertFalse( current_user_can( 'delete_post_meta', $this->attendee_id, $key ) );
	}

	/**
	 * Payment details CampTix records.
	 */
	public function data_payment_keys() {
		return array(
			'tix_order_total'         => array( 'tix_order_total' ),
			'tix_payment_method'      => array( 'tix_payment_method' ),
			'tix_refund_amount'       => array( 'tix_refund_amount' ),
			'tix_transaction_details' => array( 'tix_transaction_details' ),
			'tix_transaction_id'      => array( 'tix_transaction_id' ),
		);
	}

	/**
	 * The edit screen's custom field form keeps the recorded transaction.
	 */
	public function test_custom_field_form_keeps_the_transaction() {
		$this->submit_custom_field( 'tix_transaction_id', 'txn-2' );

		$this->assertSame( array( 'txn-1' ), get_post_meta( $this->attendee_id, 'tix_transaction_id' ) );
	}

	/**
	 * Other custom fields still save.
	 */
	public function test_custom_field_form_saves_other_fields() {
		$this->submit_custom_field( 'tix_note', 'Front row' );

		$this->assertSame( 'Front row', get_post_meta( $this->attendee_id, 'tix_note', true ) );
	}

	/**
	 * XML-RPC's custom fields keep the recorded transaction too, added or updated.
	 */
	public function test_xmlrpc_custom_fields_keep_the_transaction() {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

		global $wpdb;

		$meta_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT meta_id FROM $wpdb->postmeta WHERE post_id = %d AND meta_key = 'tix_transaction_id'",
			$this->attendee_id
		) );

		$server = new wp_xmlrpc_server();
		$server->set_custom_fields(
			$this->attendee_id,
			array(
				array(
					'key'   => 'tix_transaction_id',
					'value' => 'txn-2',
				),
				array(
					'id'    => $meta_id,
					'key'   => 'tix_transaction_id',
					'value' => 'txn-3',
				),
				array(
					'key'   => 'tix_note',
					'value' => 'Front row',
				),
			)
		);

		$this->assertSame( array( 'txn-1' ), get_post_meta( $this->attendee_id, 'tix_transaction_id' ) );
		$this->assertSame( 'Front row', get_post_meta( $this->attendee_id, 'tix_note', true ) );
	}

	/**
	 * Imported content leaves payment details behind. The importer asks this filter about every meta key.
	 *
	 * @dataProvider data_payment_keys
	 *
	 * @param string $key
	 */
	public function test_imports_skip_payment_details( $key ) {
		$this->assertFalse( apply_filters( 'import_post_meta_key', $key, $this->attendee_id, array() ) );
	}

	/**
	 * Imported content keeps its other fields.
	 */
	public function test_imports_keep_other_fields() {
		$this->assertSame( 'tix_note', apply_filters( 'import_post_meta_key', 'tix_note', $this->attendee_id, array() ) );
		$this->assertSame( 'tix_email', apply_filters( 'import_post_meta_key', 'tix_email', $this->attendee_id, array() ) );

		// The order's token groups its attendees, so cancelling and the pending payment checks still find them.
		$this->assertSame( 'tix_payment_token', apply_filters( 'import_post_meta_key', 'tix_payment_token', $this->attendee_id, array() ) );
	}
}
