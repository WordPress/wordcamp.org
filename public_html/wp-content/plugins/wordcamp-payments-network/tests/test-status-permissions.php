<?php

namespace WordCamp\Budgets_Dashboard\Tests;

use WP_UnitTestCase;
use function WordCamp\Budgets\Reimbursement_Requests\set_request_status;
use function WordCamp\Budgets\Sponsor_Invoices\set_invoice_status;

defined( 'WPINC' ) || die();

/**
 * Who may set which status on the budget CPTs.
 *
 * Each of the three budget CPTs normalises `post_status` in a `wp_insert_post_data` filter as a request is
 * saved. Statuses past pending approval/submission (approval, payment, etc.) are reserved for network
 * admins; a non-network-admin editing their own request/invoice keeps a status within the requester-settable
 * set. These tests exercise those filters directly against a real, stored draft.
 *
 * @group budgets-dashboard
 */
class Test_Status_Permissions extends WP_UnitTestCase {
	/**
	 * A subsite administrator: authors requests, but is not a network admin.
	 *
	 * @var int
	 */
	protected static $requester_id;

	/**
	 * A network administrator: may approve requests.
	 *
	 * @var int
	 */
	protected static $network_admin_id;

	/**
	 * Create the shared users.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$requester_id     = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$network_admin_id = $factory->user->create( array( 'role' => 'administrator' ) );

		grant_super_admin( self::$network_admin_id );
	}

	/**
	 * Exercise the `wp_insert_post_data` status filters in isolation.
	 *
	 * The filters read the current user's caps and the raw POST, so keep both predictable. The `save_post`
	 * handlers are detached so creating the stored draft fixtures doesn't run their nonce checks (which
	 * `wp_die()` outside a real request), and restored in `tear_down()` so other suites are unaffected.
	 */
	public function set_up() {
		parent::set_up();

		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		remove_action( 'save_post', 'WordCamp\Budgets\Reimbursement_Requests\save_request', 10 );
		remove_action( 'save_post', 'WordCamp\Budgets\Sponsor_Invoices\save_invoice', 10 );
		remove_action( 'save_post', array( $GLOBALS['wcp_payment_request'], 'save_payment' ), 10 );
	}

	/**
	 * Re-attach the `save_post` handlers detached in `set_up()`.
	 */
	public function tear_down() {
		add_action( 'save_post', 'WordCamp\Budgets\Reimbursement_Requests\save_request', 10, 2 );
		add_action( 'save_post', 'WordCamp\Budgets\Sponsor_Invoices\save_invoice', 10, 2 );
		add_action( 'save_post', array( $GLOBALS['wcp_payment_request'], 'save_payment' ), 10, 2 );

		parent::tear_down();
	}

	/**
	 * Create a stored draft post of the given budget CPT, authored by the requester.
	 *
	 * @param string $post_type
	 *
	 * @return int
	 */
	protected function create_draft( $post_type ) {
		return self::factory()->post->create( array(
			'post_type'   => $post_type,
			'post_status' => 'draft',
			'post_author' => self::$requester_id,
		) );
	}

	/**
	 * Trash a stored draft of the given budget CPT as its requester, the way the Trash link does.
	 *
	 * @param string $post_type The budget CPT to create the draft as.
	 *
	 * @return string The draft's status afterwards.
	 */
	protected function trash_draft_as_requester( $post_type ) {
		wp_set_current_user( self::$requester_id );
		$draft = $this->create_draft( $post_type );

		$_GET['action']     = 'trash';
		$_REQUEST['action'] = 'trash';
		wp_trash_post( $draft );

		return get_post_status( $draft );
	}

	// -- Reimbursement requests -------------------------------------------------------------------------

	/**
	 * A non-network-admin submitting `wcb-approved` on their own draft is kept at pending approval.
	 */
	public function test_non_network_admin_cannot_set_approved_reimbursement() {
		wp_set_current_user( self::$requester_id );
		$draft = $this->create_draft( 'wcb_reimbursement' );

		$result = set_request_status(
			array(
				'post_type'   => 'wcb_reimbursement',
				'post_status' => 'wcb-approved',
			),
			array(
				'ID'          => $draft,
				'post_status' => 'wcb-approved',
			)
		);

		$this->assertSame( 'wcb-pending-approval', $result['post_status'] );
	}

	/**
	 * The "Submit for Review" path still promotes a draft to pending approval.
	 */
	public function test_requester_submit_promotes_reimbursement_to_pending() {
		wp_set_current_user( self::$requester_id );
		$draft = $this->create_draft( 'wcb_reimbursement' );

		$result = set_request_status(
			array(
				'post_type'   => 'wcb_reimbursement',
				'post_status' => 'draft',
			),
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
				'wcb-update'  => 'Submit for Review',
			)
		);

		$this->assertSame( 'wcb-pending-approval', $result['post_status'] );
	}

	/**
	 * A network admin may approve a reimbursement.
	 */
	public function test_network_admin_can_approve_reimbursement() {
		wp_set_current_user( self::$network_admin_id );
		$draft = $this->create_draft( 'wcb_reimbursement' );

		$result = set_request_status(
			array(
				'post_type'   => 'wcb_reimbursement',
				'post_status' => 'wcb-approved',
			),
			array(
				'ID'          => $draft,
				'post_status' => 'wcb-approved',
			)
		);

		$this->assertSame( 'wcb-approved', $result['post_status'] );
	}

	/**
	 * A requester trashing their own draft reimbursement sends it to the trash.
	 */
	public function test_requester_can_trash_draft_reimbursement() {
		$this->assertSame( 'trash', $this->trash_draft_as_requester( 'wcb_reimbursement' ) );
	}

	// -- Vendor payment requests ------------------------------------------------------------------------

	/**
	 * A non-network-admin submitting `wcb-approved` on their own draft payment is kept at pending approval.
	 */
	public function test_non_network_admin_cannot_set_approved_payment() {
		wp_set_current_user( self::$requester_id );
		$draft = $this->create_draft( 'wcp_payment_request' );

		$result = $GLOBALS['wcp_payment_request']->wp_insert_post_data(
			array(
				'post_type'     => 'wcp_payment_request',
				'post_status'   => 'wcb-approved',
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			),
			array(
				'ID'          => $draft,
				'post_status' => 'wcb-approved',
			)
		);

		$this->assertSame( 'wcb-pending-approval', $result['post_status'] );
	}

	/**
	 * A network admin may approve a vendor payment.
	 */
	public function test_network_admin_can_approve_payment() {
		wp_set_current_user( self::$network_admin_id );
		$draft = $this->create_draft( 'wcp_payment_request' );

		$result = $GLOBALS['wcp_payment_request']->wp_insert_post_data(
			array(
				'post_type'     => 'wcp_payment_request',
				'post_status'   => 'wcb-approved',
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			),
			array(
				'ID'          => $draft,
				'post_status' => 'wcb-approved',
			)
		);

		$this->assertSame( 'wcb-approved', $result['post_status'] );
	}

	/**
	 * A requester trashing their own draft payment sends it to the trash, rather than submitting it.
	 */
	public function test_requester_can_trash_draft_payment() {
		$this->assertSame( 'trash', $this->trash_draft_as_requester( 'wcp_payment_request' ) );
	}

	/**
	 * A requester can't move their own incomplete payment to the trash, since only drafts are theirs to delete.
	 */
	public function test_requester_cannot_trash_incomplete_payment() {
		wp_set_current_user( self::$requester_id );
		$incomplete = self::factory()->post->create( array(
			'post_type'   => 'wcp_payment_request',
			'post_status' => 'wcb-incomplete',
			'post_author' => self::$requester_id,
		) );

		$result = $GLOBALS['wcp_payment_request']->wp_insert_post_data(
			array(
				'post_type'     => 'wcp_payment_request',
				'post_status'   => 'trash',
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			),
			array(
				'ID'          => $incomplete,
				'post_status' => 'trash',
			)
		);

		$this->assertSame( 'wcb-pending-approval', $result['post_status'] );
	}

	// -- Sponsor invoices -------------------------------------------------------------------------------

	/**
	 * A non-network-admin submitting `wcbsi_approved` on their own draft invoice is kept at draft.
	 */
	public function test_non_network_admin_cannot_set_approved_invoice() {
		wp_set_current_user( self::$requester_id );
		$sponsor = $this->create_complete_sponsor();
		$draft   = $this->create_draft( 'wcb_sponsor_invoice' );

		$result = set_invoice_status(
			array(
				'post_type'   => 'wcb_sponsor_invoice',
				'post_status' => 'wcbsi_approved',
			),
			array_merge(
				array(
					'ID'          => $draft,
					'post_status' => 'wcbsi_approved',
				),
				$this->complete_invoice_fields( $sponsor )
			)
		);

		$this->assertSame( 'draft', $result['post_status'] );
	}

	/**
	 * A network admin may approve a sponsor invoice.
	 */
	public function test_network_admin_can_approve_invoice() {
		wp_set_current_user( self::$network_admin_id );
		$sponsor = $this->create_complete_sponsor();
		$draft   = $this->create_draft( 'wcb_sponsor_invoice' );

		$result = set_invoice_status(
			array(
				'post_type'   => 'wcb_sponsor_invoice',
				'post_status' => 'wcbsi_approved',
			),
			array_merge(
				array(
					'ID'          => $draft,
					'post_status' => 'wcbsi_approved',
				),
				$this->complete_invoice_fields( $sponsor )
			)
		);

		$this->assertSame( 'wcbsi_approved', $result['post_status'] );
	}

	/**
	 * A requester trashing their own draft invoice sends it to the trash.
	 */
	public function test_requester_can_trash_draft_invoice() {
		$this->create_complete_sponsor();

		$this->assertSame( 'trash', $this->trash_draft_as_requester( 'wcb_sponsor_invoice' ) );
	}

	// -- Every save path --------------------------------------------------------------------------------

	/**
	 * Statuses reserved for network admins, and what a requester's own draft keeps instead.
	 *
	 * @return array[]
	 */
	public function data_reserved_statuses() {
		return array(
			'approved reimbursement' => array( 'wcb_reimbursement', 'wcb-approved', 'wcb-pending-approval' ),
			'paid reimbursement'     => array( 'wcb_reimbursement', 'wcb-paid', 'wcb-pending-approval' ),
			'approved invoice'       => array( 'wcb_sponsor_invoice', 'wcbsi_approved', 'draft' ),
			'paid invoice'           => array( 'wcb_sponsor_invoice', 'wcbsi_paid', 'draft' ),
			'submitted invoice'      => array( 'wcb_sponsor_invoice', 'wcbsi_submitted', 'draft' ),
		);
	}

	/**
	 * Save the requester's own draft through the Edit screen's handler, `edit_post()`, asking for a status.
	 *
	 * @param string $post_type
	 * @param string $status The status the save asks for.
	 * @param string $action The `action` query var of the request the save arrives in.
	 *
	 * @return string The draft's status afterwards.
	 */
	protected function edit_draft_as_requester( $post_type, $status, $action ) {
		wp_set_current_user( self::$requester_id );

		$sponsor = $this->create_complete_sponsor();
		$draft   = $this->create_draft( $post_type );

		$_GET['action']     = $action;
		$_REQUEST['action'] = $action;

		edit_post( array_merge(
			array(
				'post_ID'     => $draft,
				'post_type'   => $post_type,
				'post_status' => $status,
				'action'      => 'editpost',
			),
			$this->complete_invoice_fields( $sponsor )
		) );

		return get_post_status( $draft );
	}

	/**
	 * The reserved statuses stay with network admins whichever action the save arrives under.
	 *
	 * @dataProvider data_reserved_statuses
	 *
	 * @param string $post_type
	 * @param string $status
	 * @param string $expected
	 */
	public function test_non_network_admin_cannot_set_reserved_status_under_any_action( $post_type, $status, $expected ) {
		foreach ( array( 'trash', 'untrash', 'restore', 'bulk_edit' ) as $action ) {
			$this->assertSame( $expected, $this->edit_draft_as_requester( $post_type, $status, $action ), $action );
		}
	}

	/**
	 * A network admin may still set them on any save.
	 *
	 * @dataProvider data_reserved_statuses
	 *
	 * @param string $post_type
	 * @param string $status
	 */
	public function test_network_admin_can_set_reserved_status_under_any_action( $post_type, $status ) {
		$sponsor = $this->create_complete_sponsor();
		$draft   = $this->create_draft( $post_type );

		wp_set_current_user( self::$network_admin_id );

		$_GET['action']     = 'trash';
		$_REQUEST['action'] = 'trash';

		edit_post( array_merge(
			array(
				'post_ID'     => $draft,
				'post_type'   => $post_type,
				'post_status' => $status,
				'action'      => 'editpost',
			),
			$this->complete_invoice_fields( $sponsor )
		) );

		$this->assertSame( $status, get_post_status( $draft ) );
	}

	/**
	 * Statuses reserved for network admins on new posts, and what a requester's new post gets instead.
	 *
	 * @return array[]
	 */
	public function data_reserved_statuses_on_insert() {
		return array(
			'approved reimbursement' => array( 'wcb_reimbursement', 'wcb-approved', 'wcb-pending-approval' ),
			'paid reimbursement'     => array( 'wcb_reimbursement', 'wcb-paid', 'wcb-pending-approval' ),
			'approved payment'       => array( 'wcp_payment_request', 'wcb-approved', 'wcb-pending-approval' ),
			'paid payment'           => array( 'wcp_payment_request', 'wcb-paid', 'wcb-pending-approval' ),
			'approved invoice'       => array( 'wcb_sponsor_invoice', 'wcbsi_approved', 'draft' ),
			'paid invoice'           => array( 'wcb_sponsor_invoice', 'wcbsi_paid', 'draft' ),
		);
	}

	/**
	 * A new post counts as a draft, so it starts within the requester's statuses too.
	 *
	 * @dataProvider data_reserved_statuses_on_insert
	 *
	 * @param string $post_type
	 * @param string $status
	 * @param string $expected
	 */
	public function test_non_network_admin_cannot_create_post_in_reserved_status( $post_type, $status, $expected ) {
		wp_set_current_user( self::$requester_id );

		$post_id = wp_insert_post( array_merge(
			array(
				'post_type'   => $post_type,
				'post_status' => $status,
				'post_title'  => 'New request',
			),
			$this->complete_invoice_fields( $this->create_complete_sponsor() )
		) );

		$this->assertSame( $expected, get_post_status( $post_id ) );
	}

	/**
	 * A network admin may create one in any status.
	 *
	 * @dataProvider data_reserved_statuses_on_insert
	 *
	 * @param string $post_type
	 * @param string $status
	 */
	public function test_network_admin_can_create_post_in_reserved_status( $post_type, $status ) {
		wp_set_current_user( self::$network_admin_id );

		$post_id = wp_insert_post( array_merge(
			array(
				'post_type'   => $post_type,
				'post_status' => $status,
				'post_title'  => 'New request',
			),
			$this->complete_invoice_fields( $this->create_complete_sponsor() )
		) );

		$this->assertSame( $status, get_post_status( $post_id ) );
	}

	/**
	 * Opening Add New still creates the requester's auto-draft.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_requester_can_start_a_new_post( $post_type ) {
		wp_set_current_user( self::$requester_id );

		$post = get_default_post_to_edit( $post_type, true );

		$this->assertSame( 'auto-draft', get_post_status( $post->ID ) );
	}

	/**
	 * @return array[]
	 */
	public function data_budget_post_types() {
		return array(
			'reimbursement' => array( 'wcb_reimbursement' ),
			'payment'       => array( 'wcp_payment_request' ),
			'invoice'       => array( 'wcb_sponsor_invoice' ),
		);
	}

	/**
	 * Create a sponsor whose required contact fields are all filled, so an invoice referencing it is
	 * considered "complete" and the status rule -- not the missing-fields fallback -- is what applies.
	 *
	 * @return int Sponsor post ID.
	 */
	protected function create_complete_sponsor() {
		$sponsor = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
		) );

		$fields = array(
			'company_name'    => 'ACME Corp',
			'first_name'      => 'Jane',
			'last_name'       => 'Doe',
			'email_address'   => 'jane@example.org',
			'phone_number'    => '555-1212',
			'street_address1' => '1 Main St',
			'city'            => 'Seattle',
			'state'           => 'WA',
			'zip_code'        => '98101',
			'country'         => 'US',
		);

		foreach ( $fields as $key => $value ) {
			update_post_meta( $sponsor, "_wcpt_sponsor_$key", $value );
		}

		return $sponsor;
	}

	/**
	 * The set of invoice fields that `set_invoice_status()` treats as required.
	 *
	 * @param int $sponsor_id
	 *
	 * @return array
	 */
	protected function complete_invoice_fields( $sponsor_id ) {
		return array(
			'_wcbsi_sponsor_id'   => (string) $sponsor_id,
			'_wcbsi_description'  => 'Gold sponsorship',
			'_wcbsi_currency'     => 'USD',
			'_wcbsi_amount'       => '5000',
			'_wcbsi_qbo_class_id' => '42',
		);
	}
}
