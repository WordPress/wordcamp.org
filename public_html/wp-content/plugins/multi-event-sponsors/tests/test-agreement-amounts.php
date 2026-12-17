<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the amounts entered on a Multi-Event Sponsor agreement.
 *
 * @group multi-event-sponsors
 */
class Test_MES_Agreement_Amounts extends WP_UnitTestCase {
	/**
	 * The root blog this class provisioned, if it wasn't already present.
	 *
	 * @var int|null
	 */
	protected static $created_root_blog;

	/**
	 * Provision central, where the `mes` posts live. See Test_MES_Push_To_Active_Camps.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			self::$created_root_blog = $factory->blog->create( array(
				'blog_id'    => WORDCAMP_ROOT_BLOG_ID,
				'network_id' => defined( 'WORDCAMP_NETWORK_ID' ) ? WORDCAMP_NETWORK_ID : 1,
			) );
		}
	}

	/**
	 * Remove the root blog this class created.
	 */
	public static function wpTearDownAfterClass() {
		if ( self::$created_root_blog ) {
			wp_delete_site( self::$created_root_blog );
			self::$created_root_blog = null;
		}
	}

	/**
	 * A network admin.
	 *
	 * @var int
	 */
	protected $network_admin;

	/**
	 * A Central editor: can edit `mes` posts (`capability_type => page`) but isn't a network admin.
	 *
	 * @var int
	 */
	protected $editor;

	/**
	 * Run on central, as a network admin.
	 */
	public function set_up() {
		parent::set_up();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );

		$this->network_admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'network-admin',
			)
		);
		$this->editor        = self::factory()->user->create( array( 'role' => 'editor' ) );

		$GLOBALS['super_admins'] = array( 'network-admin' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
		wp_set_current_user( $this->network_admin );
	}

	/**
	 * Back to the starting blog and user, with nothing left in $_POST.
	 */
	public function tear_down() {
		unset( $_POST[ MES_Agreement_Amounts::FIELD ], $_POST[ MES_Agreement_Amounts::NONCE_FIELD ], $GLOBALS['super_admins'] );
		wp_set_current_user( 0 );
		restore_current_blog();

		parent::tear_down();
	}

	/**
	 * Submit rows the way the edit screen does, for the current user.
	 *
	 * @param array       $rows
	 * @param string|null $nonce Default: a valid nonce for the current user.
	 */
	protected function submit( array $rows, $nonce = null ) {
		$_POST[ MES_Agreement_Amounts::FIELD ]       = $rows;
		$_POST[ MES_Agreement_Amounts::NONCE_FIELD ] = $nonce ?? wp_create_nonce( MES_Agreement_Amounts::NONCE_ACTION );
	}

	/**
	 * Save an agreement post the way the edit screen does.
	 *
	 * @param int $mes_id
	 */
	protected function save( $mes_id ) {
		$GLOBALS['mes_agreement_amounts']->save( $mes_id, get_post( $mes_id ) );
	}

	/**
	 * A new agreement post.
	 *
	 * @return int
	 */
	protected function create_agreement() {
		return self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
	}

	/**
	 * A row that passes every check, with $overrides applied.
	 *
	 * @param array $overrides
	 *
	 * @return array
	 */
	protected function valid_row( array $overrides = array() ) {
		return array_merge(
			array(
				'amount'   => '1000',
				'currency' => 'USD',
				'start'    => '2027-01-01',
				'end'      => '2027-03-31',
				'group_id' => '0',
				'note'     => '',
			),
			$overrides
		);
	}

	/**
	 * A valid row comes back clean and typed.
	 */
	public function test_sanitize_rows_keeps_a_valid_row() {
		$rows = MES_Agreement_Amounts::sanitize_rows( array(
			array(
				'amount'   => '12000.5',
				'currency' => 'eur',
				'start'    => '2027-01-01',
				'end'      => '2027-12-31',
				'group_id' => '0',
				'note'     => ' Q1 <b>invoice</b> ',
			),
		) );

		$this->assertSame(
			array(
				array(
					'amount'   => 12000.5,
					'currency' => 'EUR',
					'start'    => '2027-01-01',
					'end'      => '2027-12-31',
					'group_id' => 0,
					'note'     => 'Q1 invoice',
					'error'    => '',
				),
			),
			$rows
		);
	}

	/**
	 * Clearing a row's amount removes the row; it isn't an error.
	 */
	public function test_sanitize_rows_skips_rows_with_a_blank_amount() {
		$this->assertSame(
			array(),
			MES_Agreement_Amounts::sanitize_rows( array(
				array(
					'amount'   => '  ',
					'currency' => 'USD',
					'start'    => '2027-01-01',
					'end'      => '2027-03-31',
				),
			) )
		);
	}

	/**
	 * A row that fails a check is kept, with the reason, so nothing typed is lost.
	 *
	 * @dataProvider data_invalid_rows
	 *
	 * @param array  $overrides Changes to a valid row.
	 * @param string $error     The reason expected.
	 */
	public function test_sanitize_rows_keeps_an_invalid_row_with_its_reason( $overrides, $error ) {
		$rows = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( $overrides ) ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( $error, $rows[0]['error'] );
	}

	/**
	 * Rows that fail one check each.
	 *
	 * @return array
	 */
	public function data_invalid_rows() {
		return array(
			'zero amount'         => array( array( 'amount' => '0' ), 'Enter an amount above 0.' ),
			'text amount'         => array( array( 'amount' => 'abc' ), 'Enter the amount in digits, with a dot before any cents, like 12000.50.' ),
			'dot thousands'       => array( array( 'amount' => '40.000' ), 'Enter the amount in digits, with a dot before any cents, like 12000.50.' ),
			'comma decimals'      => array( array( 'amount' => '1.234,56' ), 'Enter the amount in digits, with a dot before any cents, like 12000.50.' ),
			'comma decimal'       => array( array( 'amount' => '12,5' ), 'Enter the amount in digits, with a dot before any cents, like 12000.50.' ),
			'negative amount'     => array( array( 'amount' => '-5' ), 'Enter the amount in digits, with a dot before any cents, like 12000.50.' ),
			'no currency'         => array( array( 'currency' => '' ), 'Pick a currency.' ),
			'unknown currency'    => array( array( 'currency' => 'EURO' ), 'Pick a currency.' ),
			'no start date'       => array( array( 'start' => '' ), 'Enter a start and an end date.' ),
			'impossible date'     => array( array( 'start' => '2027-02-30' ), 'Enter a start and an end date.' ),
			'end before start'    => array( array( 'end' => '2026-12-31' ), 'The end date is before the start date.' ),
		);
	}

	/**
	 * Amounts can be typed with thousands separators, and a dot before the cents.
	 *
	 * @dataProvider data_amount_formats
	 *
	 * @param string $typed
	 * @param float  $saved
	 */
	public function test_sanitize_rows_accepts_amount_formats( $typed, $saved ) {
		$rows = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'amount' => $typed ) ) ) );

		$this->assertSame( '', $rows[0]['error'] );
		$this->assertSame( $saved, $rows[0]['amount'] );
	}

	/**
	 * Amounts as people type them, and what's saved.
	 *
	 * @return array
	 */
	public function data_amount_formats() {
		return array(
			'plain'               => array( '7', 7.0 ),
			'cents'               => array( '12000.5', 12000.5 ),
			'comma thousands'     => array( '40,000', 40000.0 ),
			'space thousands'     => array( '12 000', 12000.0 ),
			'thousands and cents' => array( '1,234.56', 1234.56 ),
		);
	}

	/**
	 * A row can be scoped to a sponsor group that exists.
	 */
	public function test_sanitize_rows_accepts_an_existing_group() {
		$group = wp_insert_term( 'India', MES_Sponsor_Group::TAXONOMY_SLUG );
		$rows  = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'group_id' => (string) $group['term_id'] ) ) ) );

		$this->assertSame( (int) $group['term_id'], $rows[0]['group_id'] );
		$this->assertSame( '', $rows[0]['error'] );
	}

	/**
	 * Rows come back in date order, whatever order they were entered in.
	 */
	public function test_sanitize_rows_sorts_by_start_date() {
		$third_quarter = array(
			'start' => '2027-07-01',
			'end'   => '2027-09-30',
		);
		$first_quarter = array(
			'start' => '2027-01-01',
			'end'   => '2027-03-31',
		);

		$rows = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( $third_quarter ), $this->valid_row( $first_quarter ) ) );

		$this->assertSame( array( '2027-01-01', '2027-07-01' ), wp_list_pluck( $rows, 'start' ) );
	}

	/**
	 * Anything that isn't a list of rows gives no rows.
	 */
	public function test_sanitize_rows_ignores_non_array_input() {
		$this->assertSame( array(), MES_Agreement_Amounts::sanitize_rows( 'x' ) );
		$this->assertSame( array(), MES_Agreement_Amounts::sanitize_rows( array( 'x' ) ) );
	}

	/**
	 * The saved rows are read back sanitized.
	 */
	public function test_get_rows_reads_the_saved_meta() {
		$mes_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, array( $this->valid_row( array( 'currency' => 'usd' ) ) ) );

		$rows = MES_Agreement_Amounts::get_rows( $mes_id );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'USD', $rows[0]['currency'] );
		$this->assertSame( 1000.0, $rows[0]['amount'] );
	}

	/**
	 * A network admin's rows are saved, sanitized.
	 */
	public function test_save_stores_rows_for_a_network_admin() {
		$mes_id = $this->create_agreement();
		$input  = array( $this->valid_row( array( 'amount' => '2,500' ) ), $this->valid_row( array( 'amount' => '' ) ) );

		$this->submit( $input );
		$this->save( $mes_id );

		$this->assertSame( MES_Agreement_Amounts::sanitize_rows( $input ), get_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, true ) );
		$this->assertSame( 2500.0, get_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, true )[0]['amount'] );
	}

	/**
	 * The block editor saves the post over REST first, without the meta box fields. That save
	 * mustn't wipe the rows.
	 */
	public function test_save_leaves_rows_alone_without_the_field() {
		$mes_id = $this->create_agreement();
		$stored = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row() ) );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, $stored );

		// A valid nonce, so only the missing field can stop the save.
		$_POST[ MES_Agreement_Amounts::NONCE_FIELD ] = wp_create_nonce( MES_Agreement_Amounts::NONCE_ACTION );
		$this->save( $mes_id );

		$this->assertSame( $stored, get_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, true ) );
	}

	/**
	 * Central editors can edit agreement posts, but not their amounts, even with a forged request.
	 */
	public function test_save_ignores_users_without_manage_network() {
		$mes_id = $this->create_agreement();
		$stored = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row() ) );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, $stored );
		wp_set_current_user( $this->editor );
		$this->submit( array( $this->valid_row( array( 'amount' => '1' ) ) ) );
		$this->save( $mes_id );

		$this->assertSame( $stored, get_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, true ) );
	}

	/**
	 * A request without a valid nonce changes nothing.
	 */
	public function test_save_ignores_a_bad_nonce() {
		$mes_id = $this->create_agreement();
		$stored = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row() ) );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, $stored );
		$this->submit( array( $this->valid_row( array( 'amount' => '1' ) ) ), 'nope' );
		$this->save( $mes_id );

		$this->assertSame( $stored, get_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, true ) );
	}

	/**
	 * Clearing every amount removes the meta, rather than storing an empty list.
	 */
	public function test_save_deletes_the_meta_when_every_amount_is_cleared() {
		$mes_id = $this->create_agreement();

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row() ) ) );
		$this->submit( array( $this->valid_row( array( 'amount' => '' ) ) ) );
		$this->save( $mes_id );

		$this->assertFalse( metadata_exists( 'post', $mes_id, MES_Agreement_Amounts::META_KEY ) );
	}

	/**
	 * Only network admins get the box.
	 */
	public function test_meta_box_is_only_added_for_network_admins() {
		global $wp_meta_boxes;

		set_current_screen( MES_Sponsor::POST_TYPE_SLUG );

		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset for the test.
		$GLOBALS['mes_agreement_amounts']->add_meta_box();
		$for_admin = $wp_meta_boxes[ MES_Sponsor::POST_TYPE_SLUG ]['normal']['default'] ?? array();

		wp_set_current_user( $this->editor );
		$wp_meta_boxes = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset for the test.
		$GLOBALS['mes_agreement_amounts']->add_meta_box();
		$for_editor = $wp_meta_boxes[ MES_Sponsor::POST_TYPE_SLUG ]['normal']['default'] ?? array();

		$this->assertArrayHasKey( 'mes_agreement_amounts', $for_admin );
		$this->assertSame( 'Agreement Amounts', $for_admin['mes_agreement_amounts']['title'] );
		$this->assertArrayNotHasKey( 'mes_agreement_amounts', $for_editor );
	}

	/**
	 * The amounts never reach the REST API, which serves `mes` posts publicly.
	 */
	public function test_rows_are_not_in_the_rest_response() {
		$mes_id = $this->create_agreement();

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'amount' => '12000.5' ) ) ) ) );

		// A fresh server: one an earlier test left behind may predate the `mes` routes.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset for the test, and again below.

		$request = new WP_REST_Request( 'GET', '/wp/v2/' . MES_Sponsor::POST_TYPE_SLUG . '/' . $mes_id );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );
		$json     = wp_json_encode( $response->get_data() );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Don't leave this test's server to later tests.

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( MES_Agreement_Amounts::META_KEY, $json );
		$this->assertStringNotContainsString( '12000', $json );
	}

	/**
	 * Site creation and Push to Active WordCamps copy an allowlist of fields to camp sites, which
	 * leaves the amounts out.
	 */
	public function test_site_creation_stub_meta_leaves_out_amounts() {
		$mes_id = $this->create_agreement();

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row() ) ) );

		$this->assertArrayNotHasKey( MES_Agreement_Amounts::META_KEY, WordCamp_New_Site::get_stub_me_sponsors_meta( get_post( $mes_id ) ) );
	}

	/**
	 * The box shows the saved rows, blank rows to add more, and why a row doesn't count.
	 */
	public function test_render_shows_saved_rows_blank_rows_and_errors() {
		$mes_id = $this->create_agreement();

		update_post_meta(
			$mes_id,
			MES_Agreement_Amounts::META_KEY,
			MES_Agreement_Amounts::sanitize_rows( array(
				$this->valid_row(),
				$this->valid_row( array( 'end' => '2026-12-31' ) ),
			) )
		);

		ob_start();
		$GLOBALS['mes_agreement_amounts']->render_meta_box( get_post( $mes_id ) );
		$html = ob_get_clean();

		$this->assertSame( 2 + MES_Agreement_Amounts::BLANK_ROWS, preg_match_all( '/name="mes_agreement_amounts\[\d+\]\[amount\]"/', $html ) );
		$this->assertStringContainsString( 'The end date is before the start date.', $html );
		$this->assertStringContainsString( 'name="' . MES_Agreement_Amounts::NONCE_FIELD . '"', $html );
		$this->assertStringContainsString( 'The amounts appear in the Sponsor ROI report to anyone who can run it', $html );
	}

	/**
	 * Render the box for an agreement.
	 *
	 * @param int $mes_id
	 *
	 * @return string
	 */
	protected function render_box( $mes_id ) {
		ob_start();
		$GLOBALS['mes_agreement_amounts']->render_meta_box( get_post( $mes_id ) );

		return ob_get_clean();
	}

	/**
	 * A group that's been deleted stays on the row, and the row still counts.
	 */
	public function test_sanitize_rows_keeps_a_deleted_group_without_an_error() {
		$rows = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'group_id' => '999999' ) ) ) );

		$this->assertSame( 999999, $rows[0]['group_id'] );
		$this->assertSame( '', $rows[0]['error'] );
	}

	/**
	 * Saving keeps the deleted group, rather than re-scoping the row.
	 */
	public function test_save_keeps_a_deleted_group() {
		$mes_id = $this->create_agreement();

		$this->submit( array( $this->valid_row( array( 'group_id' => '999999' ) ) ) );
		$this->save( $mes_id );

		$rows = MES_Agreement_Amounts::get_rows( $mes_id );

		$this->assertSame( 999999, $rows[0]['group_id'] );
		$this->assertSame( '', $rows[0]['error'] );
	}

	/**
	 * The box keeps a deleted group selected and says what it means, without calling it an error.
	 */
	public function test_render_keeps_a_deleted_group_selected() {
		$mes_id = $this->create_agreement();

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'group_id' => '999999' ) ) ) ) );
		$html = $this->render_box( $mes_id );

		$this->assertStringContainsString( "<option value=\"999999\" selected='selected'>", $html );
		$this->assertStringContainsString( 'Deleted group (#999999)', $html );
		$this->assertStringContainsString( 'That sponsor group no longer exists. The amount still counts toward the agreement. Pick another group, or Whole agreement.', $html );
		$this->assertStringNotContainsString( 'mes-agreement-amounts-error', $html );
	}

	/**
	 * A row on a group that exists shows that group, with nothing about deleted groups.
	 */
	public function test_render_shows_an_existing_group_without_the_deleted_group_note() {
		$mes_id = $this->create_agreement();
		$group  = wp_insert_term( 'Europe', MES_Sponsor_Group::TAXONOMY_SLUG );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'group_id' => (string) $group['term_id'] ) ) ) ) );
		$html = $this->render_box( $mes_id );

		$this->assertMatchesRegularExpression( '/<option value="' . $group['term_id'] . '"\\s+selected=\'selected\'>/', $html );
		$this->assertStringNotContainsString( 'Deleted group', $html );
		$this->assertStringNotContainsString( 'mes-agreement-amounts-notice', $html );
	}

	/**
	 * A row with a deleted group and a real problem shows both.
	 */
	public function test_render_shows_an_error_and_a_deleted_group_together() {
		$mes_id = $this->create_agreement();
		$row    = $this->valid_row(
			array(
				'group_id' => '999999',
				'end'      => '2026-12-31',
			)
		);

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, MES_Agreement_Amounts::sanitize_rows( array( $row ) ) );
		$html = $this->render_box( $mes_id );

		$this->assertStringContainsString( 'The end date is before the start date.', $html );
		$this->assertStringContainsString( "<option value=\"999999\" selected='selected'>", $html );
		$this->assertStringContainsString( 'That sponsor group no longer exists. Pick another group, or Whole agreement.', $html );

		// The row has an error, so it doesn't count: the note mustn't say it does.
		$this->assertStringNotContainsString( 'still counts', $html );
	}

	/**
	 * The box and its save are hooked to the mes post type's own actions.
	 */
	public function test_hooks_are_registered() {
		$amounts = $GLOBALS['mes_agreement_amounts'];

		$this->assertSame( 10, has_action( 'add_meta_boxes_' . MES_Sponsor::POST_TYPE_SLUG, array( $amounts, 'add_meta_box' ) ) );
		$this->assertSame( 10, has_action( 'save_post_' . MES_Sponsor::POST_TYPE_SLUG, array( $amounts, 'save' ) ) );
	}

	/**
	 * Saving an agreement through WordPress's own hook stores the rows.
	 */
	public function test_save_runs_through_its_hook() {
		$mes_id = $this->create_agreement();

		$this->submit( array( $this->valid_row() ) );
		do_action( 'save_post_' . MES_Sponsor::POST_TYPE_SLUG, $mes_id, get_post( $mes_id ), true );

		$rows = MES_Agreement_Amounts::get_rows( $mes_id );

		$this->assertCount( 1, $rows );
		$this->assertSame( '', $rows[0]['error'] );
	}
}
