<?php

defined( 'WPINC' ) || die();

/**
 * Tests for linking a camp's sponsor post to an agreement for the Sponsor ROI report.
 *
 * @group multi-event-sponsors
 */
class Test_MES_Link_Sponsor extends WP_UnitTestCase {
	/**
	 * The root blog this class provisioned, if it wasn't already present.
	 *
	 * @var int|null
	 */
	protected static $created_root_blog;

	/**
	 * A camp site.
	 *
	 * @var int
	 */
	protected $site_id;

	/**
	 * An agreement on central.
	 *
	 * @var int
	 */
	protected $mes_id;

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
	 * A camp site and an agreement.
	 */
	public function set_up() {
		parent::set_up();

		$this->site_id = self::factory()->blog->create();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$this->mes_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		restore_current_blog();
	}

	/**
	 * A post on the camp site.
	 *
	 * @param string $post_type
	 * @param int    $pushed_mes_id `_mes_id` to set, as a push would; 0 for none.
	 *
	 * @return int
	 */
	protected function camp_post( $post_type = 'wcb_sponsor', $pushed_mes_id = 0 ) {
		switch_to_blog( $this->site_id );

		$post_id = self::factory()->post->create( array( 'post_type' => $post_type ) );

		if ( $pushed_mes_id ) {
			update_post_meta( $post_id, '_mes_id', $pushed_mes_id );
		}

		restore_current_blog();

		return $post_id;
	}

	/**
	 * Read a meta value of a post on the camp site.
	 *
	 * @param int    $post_id
	 * @param string $key
	 *
	 * @return mixed
	 */
	protected function camp_meta( $post_id, $key ) {
		switch_to_blog( $this->site_id );
		$value = get_post_meta( $post_id, $key, true );
		restore_current_blog();

		return $value;
	}

	/**
	 * Linking sets the report's key and leaves `_mes_id` alone, so pushes and the camp's
	 * Sponsor Agreement box don't treat the post as the agreement's copy.
	 */
	public function test_link_sets_the_report_key_only() {
		$sponsor_id = $this->camp_post();
		$result     = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );

		$this->assertSame(
			array(
				'linked' => true,
				'error'  => '',
			),
			$result
		);
		$this->assertSame( (string) $this->mes_id, $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
		$this->assertSame( '', $this->camp_meta( $sponsor_id, '_mes_id' ) );
	}

	/**
	 * A post that a push already linked doesn't need linking.
	 */
	public function test_link_refuses_a_post_already_pushed() {
		$sponsor_id = $this->camp_post( 'wcb_sponsor', 5 );
		$result     = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( 'That sponsor post is already linked to agreement 5 by a push.', $result['error'] );
		$this->assertSame( '', $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * Only sponsor posts can be linked.
	 */
	public function test_link_refuses_something_that_is_not_a_sponsor() {
		$post_id = $this->camp_post( 'post' );
		$result  = MES_Link_Sponsor::link( $this->site_id, $post_id, $this->mes_id );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( "Post $post_id on that site is not a sponsor.", $result['error'] );
	}

	/**
	 * The agreement must be a Multi-Event Sponsor on central.
	 */
	public function test_link_refuses_an_unknown_agreement() {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$not_an_agreement = self::factory()->post->create();
		restore_current_blog();

		$sponsor_id = $this->camp_post();
		$result     = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $not_an_agreement );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( "There is no Multi-Event Sponsor $not_an_agreement.", $result['error'] );
	}

	/**
	 * The site must exist.
	 */
	public function test_link_refuses_an_unknown_site() {
		$result = MES_Link_Sponsor::link( 999999, 1, $this->mes_id );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( 'There is no site 999999.', $result['error'] );
	}

	/**
	 * A dry run says what would happen and writes nothing.
	 */
	public function test_link_dry_run_writes_nothing() {
		$sponsor_id = $this->camp_post();
		$result     = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id, true );

		$this->assertTrue( $result['linked'] );
		$this->assertSame( '', $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * Unlinking removes the report's key.
	 */
	public function test_unlink_removes_the_report_key() {
		$sponsor_id = $this->camp_post();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$result = MES_Link_Sponsor::unlink( $this->site_id, $sponsor_id );

		$this->assertSame(
			array(
				'unlinked' => true,
				'error'    => '',
			),
			$result
		);
		$this->assertSame( '', $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * Unlinking a post that isn't linked says so.
	 */
	public function test_unlink_refuses_a_post_that_is_not_linked() {
		$sponsor_id = $this->camp_post();
		$result     = MES_Link_Sponsor::unlink( $this->site_id, $sponsor_id );

		$this->assertFalse( $result['unlinked'] );
		$this->assertSame( "That sponsor post isn't linked to an agreement.", $result['error'] );
	}

	/**
	 * `--site` takes a blog ID or the site's URL.
	 */
	public function test_resolve_site_takes_an_id_or_a_url() {
		$site = get_site( $this->site_id );

		$this->assertSame( $this->site_id, MES_Link_Sponsor::resolve_site( (string) $this->site_id ) );
		$this->assertSame( $this->site_id, MES_Link_Sponsor::resolve_site( 'https://' . $site->domain . rtrim( $site->path, '/' ) ) );
		$this->assertSame( 0, MES_Link_Sponsor::resolve_site( 'https://nowhere.example' ) );
	}

	/**
	 * A second agreement on the root blog.
	 *
	 * @return int
	 */
	protected function other_agreement() {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$mes_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		restore_current_blog();

		return $mes_id;
	}

	/**
	 * Trash an agreement on the root blog.
	 *
	 * @param int $mes_id
	 */
	protected function trash_agreement( $mes_id ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		wp_trash_post( $mes_id );
		restore_current_blog();
	}

	/**
	 * A post linked to one agreement isn't moved to another without an unlink first.
	 */
	public function test_link_refuses_a_post_linked_to_another_agreement() {
		$sponsor_id = $this->camp_post();
		$other      = $this->other_agreement();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$result = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $other );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( sprintf( 'That sponsor post is already linked to agreement %d. Unlink it first with --unlink.', $this->mes_id ), $result['error'] );
		$this->assertSame( (string) $this->mes_id, $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * A dry run refuses the same move.
	 */
	public function test_link_dry_run_reports_the_same_refusal() {
		$sponsor_id = $this->camp_post();
		$other      = $this->other_agreement();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$result = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $other, true );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( sprintf( 'That sponsor post is already linked to agreement %d. Unlink it first with --unlink.', $this->mes_id ), $result['error'] );
	}

	/**
	 * Linking again to the same agreement is fine.
	 */
	public function test_link_again_to_the_same_agreement_succeeds() {
		$sponsor_id = $this->camp_post();
		$expected   = array(
			'linked' => true,
			'error'  => '',
		);

		$this->assertSame( $expected, MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id ) );
		$this->assertSame( $expected, MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id ) );
		$this->assertSame( (string) $this->mes_id, $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * An agreement in the Trash can't be linked to.
	 */
	public function test_link_refuses_a_trashed_agreement() {
		$sponsor_id = $this->camp_post();

		$this->trash_agreement( $this->mes_id );
		$result = MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );

		$this->assertFalse( $result['linked'] );
		$this->assertSame( sprintf( 'Agreement %d is in the Trash.', $this->mes_id ), $result['error'] );
		$this->assertSame( '', $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * A link to an agreement that's since been trashed can still be removed.
	 */
	public function test_unlink_works_when_the_agreement_is_trashed() {
		$sponsor_id = $this->camp_post();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$this->trash_agreement( $this->mes_id );
		$result = MES_Link_Sponsor::unlink( $this->site_id, $sponsor_id );

		$this->assertTrue( $result['unlinked'] );
		$this->assertSame( '', $this->camp_meta( $sponsor_id, MES_Link_Sponsor::META_KEY ) );
	}

	/**
	 * The links-changed counter.
	 *
	 * @return int
	 */
	protected function links_changed() {
		return (int) get_site_option( MES_Link_Sponsor::LINKS_CHANGED_OPTION, 0 );
	}

	/**
	 * Each real link and unlink moves the counter the report keys its cache on.
	 */
	public function test_link_and_unlink_bump_the_links_changed_counter() {
		$sponsor_id = $this->camp_post();
		$before     = $this->links_changed();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$this->assertSame( $before + 1, $this->links_changed() );

		MES_Link_Sponsor::unlink( $this->site_id, $sponsor_id );
		$this->assertSame( $before + 2, $this->links_changed() );
	}

	/**
	 * Nothing that leaves the link as it was moves the counter.
	 */
	public function test_dry_runs_refusals_and_relinks_leave_the_counter_alone() {
		$sponsor_id = $this->camp_post();
		$not_one    = $this->camp_post( 'post' );
		$before     = $this->links_changed();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id, true );
		MES_Link_Sponsor::link( $this->site_id, $not_one, $this->mes_id );
		$this->assertSame( $before, $this->links_changed() );

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		$linked = $this->links_changed();

		MES_Link_Sponsor::link( $this->site_id, $sponsor_id, $this->mes_id );
		MES_Link_Sponsor::unlink( $this->site_id, $sponsor_id, true );
		$this->assertSame( $linked, $this->links_changed() );
	}
}
