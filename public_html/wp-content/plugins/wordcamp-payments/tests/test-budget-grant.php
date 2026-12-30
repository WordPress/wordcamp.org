<?php
/**
 * Tests for copying an approved budget's sponsorship income to the tracker.
 *
 * @package WordCamp\Budgets
 */

declare( strict_types = 1 );

namespace WordCamp\Budgets\Tests;

use WP_UnitTestCase;
use WordCamp_Budget_Tool;

defined( 'WPINC' ) || die();

/**
 * Approving a budget sets the camp's Global Sponsorship Grant from its Community Sponsorships line.
 *
 * @group budgets
 */
class Test_Budget_Grant extends WP_UnitTestCase {
	/**
	 * A network admin, who can approve budgets.
	 *
	 * @var int
	 */
	protected static $network_admin;

	/**
	 * The camp's tracker entry on the central site.
	 *
	 * @var int
	 */
	protected static $wordcamp_id;

	/**
	 * The central site, when this class had to create it.
	 *
	 * @var int|null
	 */
	protected static $created_root_blog;

	/**
	 * Create the central site if needed, the approver and the tracker entry.
	 *
	 * The multisite test install only creates the default site, and `switch_to_blog()` doesn't check that one exists.
	 *
	 * @param \WP_UnitTest_Factory $factory The test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			self::$created_root_blog = $factory->blog->create(
				array(
					'blog_id'    => WORDCAMP_ROOT_BLOG_ID,
					'network_id' => WORDCAMP_NETWORK_ID,
				)
			);
		}

		self::$network_admin = $factory->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'grant-network-admin',
			)
		);

		$site_id = get_current_blog_id();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		self::$wordcamp_id = $factory->post->create(
			array(
				'post_type'   => 'wordcamp',
				'post_status' => 'wcpt-pre-planning',
			)
		);
		update_post_meta( self::$wordcamp_id, '_site_id', $site_id );
		restore_current_blog();
	}

	/**
	 * Remove the tracker entry, and the central site if this class created it.
	 *
	 * The test suite only clears the current site's tables, not the central site's.
	 */
	public static function wpTearDownAfterClass(): void {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		wp_delete_post( self::$wordcamp_id, true );
		restore_current_blog();

		if ( self::$created_root_blog ) {
			wp_delete_site( self::$created_root_blog );
			self::$created_root_blog = null;
		}
	}

	/**
	 * Make the approver a super admin.
	 */
	public function set_up(): void {
		parent::set_up();

		$GLOBALS['super_admins'] = array( 'grant-network-admin' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
	}

	/**
	 * Clear the request, the budget and the tracker's grant.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['super_admins'] );
		$_POST    = array();
		$_REQUEST = array();
		delete_option( 'wcb_budget' );
		wp_set_current_user( 0 );

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		delete_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Amount' );
		delete_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Currency' );
		delete_post_meta( self::$wordcamp_id, '_note' );
		restore_current_blog();

		parent::tear_down();
	}

	/**
	 * The Community Sponsorships amount and the budget's currency become the grant, and the tracker logs it.
	 */
	public function test_approval_sets_grant_from_community_sponsorships(): void {
		$this->approve_budget(
			array(
				array(
					'type'     => 'income',
					'category' => 'other',
					'note'     => 'Community Sponsorships',
					'amount'   => 6000.5,
				),
				array(
					'type'     => 'income',
					'category' => 'other',
					'note'     => 'Local Sponsorships',
					'amount'   => 2000,
				),
			)
		);

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$amount   = get_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Amount', true );
		$currency = get_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Currency', true );
		$note     = get_post_meta( self::$wordcamp_id, '_note', true );
		restore_current_blog();

		$this->assertSame( '6000.50', $amount );
		$this->assertSame( 'EUR', $currency );
		$this->assertSame( self::$network_admin, $note['user_id'] );
		$this->assertSame( 'Global Sponsorship Grant set to 6000.50 EUR from the approved budget.', $note['message'] );
	}

	/**
	 * The line every new budget starts with, left at 0, doesn't wipe a grant entered by hand.
	 */
	public function test_approval_with_untouched_community_sponsorships_keeps_grant(): void {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		update_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Amount', '1500.00' );
		update_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Currency', 'USD' );
		restore_current_blog();

		$this->approve_budget(
			array(
				array(
					'type'     => 'income',
					'category' => 'other',
					'note'     => 'Community Sponsorships',
					'amount'   => 0,
				),
				array(
					'type'     => 'income',
					'category' => 'other',
					'note'     => 'Local Sponsorships',
					'amount'   => 2000,
				),
			)
		);

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$amount   = get_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Amount', true );
		$currency = get_post_meta( self::$wordcamp_id, 'Global Sponsorship Grant Currency', true );
		restore_current_blog();

		$this->assertSame( 'approved', get_option( 'wcb_budget' )['status'] );
		$this->assertSame( '1500.00', $amount );
		$this->assertSame( 'USD', $currency );
	}

	/**
	 * Store a pending EUR budget with the given income lines, and approve it as the network admin.
	 *
	 * @param array $income The budget's income lines.
	 */
	protected function approve_budget( array $income ): void {
		$lines = array_merge(
			array(
				array(
					'type'  => 'meta',
					'name'  => 'currency',
					'value' => 'EUR',
				),
			),
			$income
		);

		update_option(
			'wcb_budget',
			array(
				'status' => 'pending',
				'prelim' => $lines,
			)
		);

		wp_set_current_user( self::$network_admin );

		$_POST['_wcb_budget_data']   = wp_slash( wp_json_encode( $lines ) );
		$_POST['wcb-budget-approve'] = '1';
		$_REQUEST['_wpnonce']        = wp_create_nonce( 'wcb_budget_noop-options' );

		WordCamp_Budget_Tool::validate( null );
	}
}
