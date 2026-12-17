<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the mes_sponsor_group taxonomy, camp-side membership, and the
 * sponsor-side group → level map.
 *
 * @group multi-event-sponsors
 * @group sponsor-groups
 */
class Test_MES_Sponsor_Group extends WP_UnitTestCase {
	/**
	 * Invoke a protected/private method for testing.
	 *
	 * @param object $object The object to invoke the method on.
	 * @param string $method The method name.
	 * @param array  $args   Arguments to pass to the method.
	 *
	 * @return mixed
	 */
	protected function invoke( $object, $method, array $args = array() ) {
		// No `setAccessible()` call -- it's been a no-op since PHP 8.1, and deprecated since 8.5.
		$ref = new ReflectionMethod( $object, $method );

		return $ref->invokeArgs( $object, $args );
	}

	/**
	 * Taxonomy is registered.
	 */
	public function test_taxonomy_is_registered() {
		$this->assertTrue( taxonomy_exists( MES_Sponsor_Group::TAXONOMY_SLUG ) );
	}

	/**
	 * Taxonomy is attached to mes post type.
	 */
	public function test_taxonomy_is_attached_to_mes_post_type() {
		$taxonomies = get_object_taxonomies( MES_Sponsor::POST_TYPE_SLUG );

		$this->assertContains( MES_Sponsor_Group::TAXONOMY_SLUG, $taxonomies );
	}

	/**
	 * Group sponsorships save and read.
	 */
	public function test_group_sponsorships_save_and_read() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		$mes        = new MES_Sponsor();

		$submitted = array(
			'mes_group_sponsorships' => array(
				11 => 501,
				12 => 'null',
				13 => 502,
			),
		);

		$this->invoke( $mes, 'save_post_meta', array( $sponsor_id, $submitted ) );

		$map = MES_Sponsor::get_group_sponsorships( $sponsor_id );

		// 'null'/non-numeric dropped.
		$expected = array(
			11 => 501,
			13 => 502,
		);

		$this->assertSame( $expected, $map );
	}

	/**
	 * Group sponsorships read defaults to empty array.
	 */
	public function test_group_sponsorships_read_defaults_to_empty_array() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		$this->assertSame( array(), MES_Sponsor::get_group_sponsorships( $sponsor_id ) );
	}

	/**
	 * Camp groups save and read.
	 */
	public function test_camp_groups_save_and_read() {
		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( 11, 13, 0, '13' ) );

		$groups = MES_Sponsor_Group::get_camp_groups( $wordcamp_id );

		$this->assertSame( array( 11, 13 ), $groups ); // Ints, deduped, zero dropped.
	}

	/**
	 * Camp groups read defaults to empty array.
	 */
	public function test_camp_groups_read_defaults_to_empty_array() {
		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		$this->assertSame( array(), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * Log in as a user who may edit wrangler-protected wcpt fields.
	 *
	 * The capability is granted explicitly rather than relying on a super admin's
	 * blanket caps, so the test states exactly what the save path requires.
	 *
	 * @return int User ID.
	 */
	protected function set_current_user_as_wrangler() {
		global $wcorg_subroles;

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		// The capability comes from a subrole, not from add_cap(): wcorg-subroles
		// deliberately filters ad-hoc grants of it back out.
		$wcorg_subroles = array( $user_id => array( 'wordcamp_wrangler' ) );

		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Clear any subrole assignment so it can't leak into another test.
	 */
	public function tear_down() {
		$GLOBALS['wcorg_subroles'] = array();

		parent::tear_down();
	}

	/**
	 * `save_group_picker` writes sanitized selection.
	 */
	public function test_save_group_picker_writes_sanitized_selection() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );
		$first       = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$second      = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		$_POST[ $post_key ] = array( (string) $first, (string) $first, '0', $second );

		$group = new MES_Sponsor_Group();
		$group->save_group_picker( MES_Sponsor_Group::WCPT_FIELD, '', $wordcamp_id );

		unset( $_POST[ $post_key ] );

		$this->assertSame( array( $first, $second ), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * `save_group_picker` keeps only IDs that are sponsor groups: a made-up ID or a term from another
	 * taxonomy would otherwise be stored and count as a group.
	 */
	public function test_save_group_picker_drops_ids_that_are_not_groups() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );
		$real        = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$category    = self::factory()->term->create( array( 'taxonomy' => 'category' ) );

		$_POST[ $post_key ] = array( (string) $real, '999999', (string) $category );

		$group = new MES_Sponsor_Group();
		$group->save_group_picker( MES_Sponsor_Group::WCPT_FIELD, '', $wordcamp_id );

		unset( $_POST[ $post_key ] );

		$this->assertSame( array( $real ), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * Group sponsorships metabox renders selection.
	 */
	public function test_group_sponsorships_metabox_renders_selection() {
		$group_id = self::factory()->term->create( array(
			'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG, 'name' => 'Flagships',
		) );
		$level_id = self::factory()->post->create( array(
			'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG, 'post_title' => 'Champion',
		) );

		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		update_post_meta( $sponsor_id, 'mes_group_sponsorships', array( $group_id => $level_id ) );

		ob_start();
		( new MES_Sponsor() )->markup_meta_boxes( get_post( $sponsor_id ), array( 'id' => 'mes_group_sponsorships' ) );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Flagships', $html );
		$this->assertStringContainsString( 'name="mes_group_sponsorships[' . $group_id . ']"', $html );
		$this->assertMatchesRegularExpression( '/value="' . $level_id . '"\s+selected/', $html );
	}

	/**
	 * `save_group_picker` respects protected field.
	 */
	public function test_save_group_picker_respects_protected_field() {
		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );

		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( 5 ) );

		// No wrangler capability, so wcpt treats the field as locked.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$_POST[ $post_key ] = array( '7' );

		$group = new MES_Sponsor_Group();
		$group->save_group_picker( MES_Sponsor_Group::WCPT_FIELD, '', $wordcamp_id );

		unset( $_POST[ $post_key ] );

		$this->assertSame( array( 5 ), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * The field is offered to the WordCamp field groups.
	 */
	public function test_wcpt_field_is_offered_to_the_wordcamp_field_groups() {
		$group = new MES_Sponsor_Group();

		foreach ( array( 'wordcamp', 'all', '' ) as $meta_group ) {
			$keys = $group->register_wcpt_field( array(), $meta_group );

			$this->assertSame( array( MES_Sponsor_Group::WCPT_FIELD => 'mes-groups' ), $keys );
		}
	}

	/**
	 * The field is in the key set wcpt's own save loop walks.
	 *
	 * `Event_Admin::metabox_save()` asks for `meta_keys()` with no group, so a
	 * field offered only to `wordcamp` and `all` renders on the screen but is
	 * never saved.
	 */
	public function test_wcpt_field_is_in_the_save_loop_keys() {
		$this->assertArrayHasKey( MES_Sponsor_Group::WCPT_FIELD, WordCamp_Admin::meta_keys() );
	}

	/**
	 * A wrangler's selection is saved through wcpt's real metabox save.
	 */
	public function test_wrangler_selection_saves_through_wcpt_metabox_save() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );
		$first       = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$second      = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		$_POST = array(
			'action'   => 'editpost',
			'_wpnonce' => wp_create_nonce( 'update-post_' . $wordcamp_id ),
			$post_key  => array( (string) $first, (string) $second ),
		);

		// Only the per-field loop is under test. The after-save handlers geocode
		// the venue over HTTP and read form fields this request doesn't post.
		remove_all_actions( 'wcpt_metabox_save_done' );

		$GLOBALS['wordcamp_admin']->metabox_save( $wordcamp_id, get_post( $wordcamp_id ) );

		$_POST = array();

		$this->assertSame( array( $first, $second ), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * The field is not added to unrelated field groups.
	 */
	public function test_wcpt_field_is_not_offered_to_other_meta_groups() {
		$group = new MES_Sponsor_Group();

		$this->assertSame( array(), $group->register_wcpt_field( array(), 'venue' ) );
		$this->assertSame( array(), $group->register_wcpt_field( array(), 'organizer' ) );
	}

	/**
	 * The group screen's camera wrangler field saves a valid address, clears on empty, and ignores junk.
	 */
	public function test_save_camera_wrangler_writes_clears_and_rejects() {
		$this->set_current_user_as_wrangler();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$group_id = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group    = new MES_Sponsor_Group();

		$_POST['mes_group_camera_wrangler_nonce'] = wp_create_nonce( 'mes_group_camera_wrangler_' . $group_id );

		$_POST['camera-wrangler-email'] = 'camera@example.com';
		$group->save_camera_wrangler( $group_id );
		$this->assertSame( 'camera@example.com', get_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, true ) );

		$_POST['camera-wrangler-email'] = 'not an address';
		$group->save_camera_wrangler( $group_id );
		$this->assertSame( 'camera@example.com', get_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, true ) );

		$_POST['camera-wrangler-email'] = '';
		$group->save_camera_wrangler( $group_id );
		$this->assertSame( '', get_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, true ) );

		// Without a valid nonce nothing is written.
		$_POST['camera-wrangler-email']           = 'camera@example.com';
		$_POST['mes_group_camera_wrangler_nonce'] = 'nope';
		$group->save_camera_wrangler( $group_id );
		$this->assertSame( '', get_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, true ) );

		unset( $_POST['camera-wrangler-email'], $_POST['mes_group_camera_wrangler_nonce'] );
	}

	/**
	 * Create a sponsor group.
	 *
	 * @return int Term ID.
	 */
	protected function make_group() {
		return self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
	}

	/**
	 * Create a sponsorship level.
	 *
	 * @return int Level post ID.
	 */
	protected function make_level() {
		return self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
	}

	/**
	 * Create a sponsor with a saved group → level map.
	 *
	 * @param string $status Post status.
	 * @param array  $map    Group term ID => level post ID, stored as given.
	 *
	 * @return int Sponsor post ID.
	 */
	protected function make_sponsor( $status, array $map ) {
		$sponsor_id = self::factory()->post->create( array(
			'post_type'   => MES_Sponsor::POST_TYPE_SLUG,
			'post_status' => $status,
		) );

		update_post_meta( $sponsor_id, 'mes_group_sponsorships', $map );

		return $sponsor_id;
	}

	/**
	 * Create a WordCamp post with saved groups.
	 *
	 * @param string $status    Post status.
	 * @param mixed  $groups    Stored as the camp's group meta, as given.
	 * @param string $post_type Post type, `wordcamp` unless a test needs another.
	 *
	 * @return int Post ID.
	 */
	protected function make_camp( $status, $groups, $post_type = 'wordcamp' ) {
		$camp_id = self::factory()->post->create( array(
			'post_type'   => $post_type,
			'post_status' => $status,
		) );

		update_post_meta( $camp_id, MES_Sponsor_Group::CAMP_META_KEY, $groups );

		return $camp_id;
	}

	/**
	 * The camp counts a group is expected to have.
	 *
	 * @param int $active
	 * @param int $all
	 *
	 * @return array
	 */
	protected function expected_camps( $active, $all ) {
		return array(
			'active' => $active,
			'all'    => $all,
		);
	}

	/**
	 * Sponsors count where they're published and have a level; drafts don't.
	 */
	public function test_count_sponsors_counts_published_sponsors_with_a_level() {
		$group_a = $this->make_group();
		$group_b = $this->make_group();
		$level   = $this->make_level();

		$this->make_sponsor( 'publish', array( $group_a => $level ) );
		$this->make_sponsor(
			'publish',
			array(
				$group_a => $level,
				$group_b => $level,
			)
		);
		$this->make_sponsor( 'draft', array( $group_a => $level ) );

		$counts = MES_Sponsor_Group::count_sponsors_by_group();

		$this->assertSame( 2, $counts[ $group_a ] );
		$this->assertSame( 1, $counts[ $group_b ] );
	}

	/**
	 * A group with an empty level isn't one the sponsor is in.
	 */
	public function test_count_sponsors_skips_empty_levels() {
		$group_a = $this->make_group();
		$group_b = $this->make_group();

		$this->make_sponsor(
			'publish',
			array(
				$group_a => 0,
				$group_b => '',
			)
		);

		$counts = MES_Sponsor_Group::count_sponsors_by_group();

		$this->assertArrayNotHasKey( $group_a, $counts );
		$this->assertArrayNotHasKey( $group_b, $counts );
	}

	/**
	 * Active statuses count in both numbers, other statuses only in "all", trash in neither.
	 */
	public function test_count_camps_splits_active_and_all() {
		$group = $this->make_group();

		$this->make_camp( 'wcpt-scheduled', array( $group ) );
		$this->make_camp( 'wcpt-needs-site', array( $group ) );
		$this->make_camp( 'wcpt-closed', array( $group ) );
		$this->make_camp( 'trash', array( $group ) );

		$counts = MES_Sponsor_Group::count_camps_by_group();

		$this->assertSame( $this->expected_camps( 2, 3 ), $counts[ $group ] );
	}

	/**
	 * A camp in two groups counts in each.
	 */
	public function test_count_camps_counts_a_camp_in_each_of_its_groups() {
		$group_a = $this->make_group();
		$group_b = $this->make_group();

		$this->make_camp( 'wcpt-scheduled', array( $group_a, $group_b ) );

		$counts = MES_Sponsor_Group::count_camps_by_group();

		$this->assertSame( $this->expected_camps( 1, 1 ), $counts[ $group_a ] );
		$this->assertSame( $this->expected_camps( 1, 1 ), $counts[ $group_b ] );
	}

	/**
	 * A group listed more than once on a camp counts the camp once.
	 */
	public function test_count_camps_counts_a_repeated_group_once() {
		$group = $this->make_group();

		$this->make_camp( 'wcpt-scheduled', array( $group, $group, (string) $group ) );

		$counts = MES_Sponsor_Group::count_camps_by_group();

		$this->assertSame( $this->expected_camps( 1, 1 ), $counts[ $group ] );
	}

	/**
	 * Meta that isn't a list, and posts that aren't WordCamps, don't count.
	 */
	public function test_count_camps_ignores_non_array_meta_and_other_post_types() {
		$group = $this->make_group();

		$this->make_camp( 'wcpt-scheduled', 'oops' );
		$this->make_camp( 'publish', array( $group ), 'post' );

		$counts = MES_Sponsor_Group::count_camps_by_group();

		$this->assertArrayNotHasKey( $group, $counts );
	}

	/**
	 * An ID that's no longer a group doesn't get in the way of the real ones.
	 */
	public function test_count_camps_ignores_missing_terms() {
		$group = $this->make_group();

		$this->make_camp( 'wcpt-scheduled', array( $group, 999999 ) );

		$counts = MES_Sponsor_Group::count_camps_by_group();

		$this->assertSame( $this->expected_camps( 1, 1 ), $counts[ $group ] );
	}

	/**
	 * The stored groups read the same after the shared clean-up of the IDs.
	 */
	public function test_get_camp_groups_normalizes() {
		$camp_id = $this->make_camp( 'wcpt-scheduled', array( '3', 3, 0, '7' ) );

		$this->assertSame( array( 3, 7 ), MES_Sponsor_Group::get_camp_groups( $camp_id ) );
	}

	/**
	 * The Sponsor Groups screen's column filters are hooked.
	 */
	public function test_count_column_hooks_are_registered() {
		$this->assertNotFalse( has_filter(
			'manage_edit-' . MES_Sponsor_Group::TAXONOMY_SLUG . '_columns',
			array( $GLOBALS['mes_sponsor_group'], 'filter_count_columns' )
		) );
		$this->assertNotFalse( has_filter(
			'manage_' . MES_Sponsor_Group::TAXONOMY_SLUG . '_custom_column',
			array( $GLOBALS['mes_sponsor_group'], 'render_count_column' )
		) );
	}

	/**
	 * Core's Count column makes way for Sponsors and Camps, at the end.
	 */
	public function test_filter_count_columns_swaps_count_for_sponsors_and_camps() {
		$group = new MES_Sponsor_Group();
		$out   = $group->filter_count_columns( array(
			'cb'          => '<input type="checkbox" />',
			'name'        => 'Name',
			'description' => 'Description',
			'slug'        => 'Slug',
			'posts'       => 'Count',
		) );

		$this->assertSame( array( 'cb', 'name', 'description', 'slug', 'sponsors', 'camps' ), array_keys( $out ) );
		$this->assertSame( 'Sponsors', $out['sponsors'] );
		$this->assertSame( 'Camps', $out['camps'] );
	}

	/**
	 * Both cells show the group's real counts.
	 */
	public function test_render_count_column_fills_both_cells() {
		$group_id = $this->make_group();
		$level    = $this->make_level();

		$this->make_sponsor( 'publish', array( $group_id => $level ) );
		$this->make_sponsor( 'publish', array( $group_id => $level ) );
		$this->make_camp( 'wcpt-scheduled', array( $group_id ) );
		$this->make_camp( 'wcpt-needs-site', array( $group_id ) );
		$this->make_camp( 'wcpt-closed', array( $group_id ) );

		$group = new MES_Sponsor_Group();

		$this->assertSame( '2', $group->render_count_column( '', 'sponsors', $group_id ) );
		$this->assertSame( '2 active (3 in all)', $group->render_count_column( '', 'camps', $group_id ) );
	}

	/**
	 * A group nothing points at reads as zero, not blank.
	 */
	public function test_render_count_column_reads_zero_for_an_empty_group() {
		$group_id = $this->make_group();
		$group    = new MES_Sponsor_Group();

		$this->assertSame( '0', $group->render_count_column( '', 'sponsors', $group_id ) );
		$this->assertSame( '0 active (0 in all)', $group->render_count_column( '', 'camps', $group_id ) );
	}

	/**
	 * Other columns' content passes through untouched.
	 */
	public function test_render_count_column_leaves_other_columns_alone() {
		$group = new MES_Sponsor_Group();

		$this->assertSame( 'kept', $group->render_count_column( 'kept', 'slug', $this->make_group() ) );
	}

	/**
	 * The counts are worked out once per screen load, not once per cell.
	 */
	public function test_render_count_column_counts_once_per_request() {
		$group_id = $this->make_group();
		$level    = $this->make_level();
		$group    = new MES_Sponsor_Group();

		$this->make_sponsor( 'publish', array( $group_id => $level ) );
		$this->assertSame( '1', $group->render_count_column( '', 'sponsors', $group_id ) );

		$this->make_sponsor( 'publish', array( $group_id => $level ) );
		$this->assertSame( '1', $group->render_count_column( '', 'sponsors', $group_id ) );

		$fresh = new MES_Sponsor_Group();
		$this->assertSame( '2', $fresh->render_count_column( '', 'sponsors', $group_id ) );
	}

	/**
	 * The Sponsor Groups screen is always in the menu: there's no switch to turn it on.
	 */
	public function test_taxonomy_has_an_admin_screen() {
		$this->assertTrue( get_taxonomy( MES_Sponsor_Group::TAXONOMY_SLUG )->show_ui );
	}

	/**
	 * The group picker saves, with nothing switched on first.
	 */
	public function test_group_picker_saves() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );
		$first       = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$second      = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		$_POST[ $post_key ] = array( (string) $first, (string) $first, '0', $second );

		$group = new MES_Sponsor_Group();
		$group->save_group_picker( MES_Sponsor_Group::WCPT_FIELD, '', $wordcamp_id );

		unset( $_POST[ $post_key ] );

		$this->assertSame( array( $first, $second ), MES_Sponsor_Group::get_camp_groups( $wordcamp_id ) );
	}

	/**
	 * A sponsor's group levels save, with nothing switched on first.
	 */
	public function test_sponsor_group_map_saves() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		update_post_meta( $sponsor_id, 'mes_group_sponsorships', array( 11 => 501 ) );

		$submitted = array( 'mes_group_sponsorships' => array( 99 => 502 ) );

		$this->invoke( new MES_Sponsor(), 'save_post_meta', array( $sponsor_id, $submitted ) );

		$this->assertSame( array( 99 => 502 ), MES_Sponsor::get_group_sponsorships( $sponsor_id ) );
	}

	/**
	 * The sponsor screen always has the Group Sponsorships box.
	 */
	public function test_group_sponsorships_box_is_added() {
		global $wp_meta_boxes;

		$wp_meta_boxes = array();

		set_current_screen( MES_Sponsor::POST_TYPE_SLUG );

		$sponsor = new MES_Sponsor();
		$sponsor->add_meta_boxes();

		$registered = $wp_meta_boxes[ MES_Sponsor::POST_TYPE_SLUG ]['normal']['default'] ?? array();

		$this->assertArrayHasKey( 'mes_group_sponsorships', $registered );
	}

	/**
	 * A camp's camera kit wranglers come from its groups, with nothing switched on first.
	 */
	public function test_camera_wranglers_for_camp_read_groups() {
		$group_a = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group_b = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group_c = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group_d = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		update_term_meta( $group_a, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'one@example.com' );
		update_term_meta( $group_b, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'one@example.com' );
		update_term_meta( $group_c, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'not an address' );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_a, $group_b, $group_c, $group_d ) );

		$this->assertSame( array( 'one@example.com' ), MES_Sponsor_Group::get_camera_wranglers_for_camp( $wordcamp_id ) );
	}

	/**
	 * Render the WordCamp screen's group picker for a camp, the way wcpt does.
	 *
	 * @param int $wordcamp_id
	 *
	 * @return string The picker's HTML.
	 */
	protected function render_picker_for( $wordcamp_id ) {
		$GLOBALS['post'] = get_post( $wordcamp_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the edit screen sets this.

		ob_start();
		( new MES_Sponsor_Group() )->render_group_picker( MES_Sponsor_Group::WCPT_FIELD, '', 'wcpt_multi-event_sponsor_groups' );

		return ob_get_clean();
	}

	/**
	 * For a camp with a site, the picker offers to push new sponsors to it.
	 */
	public function test_group_picker_offers_the_push_checkbox_for_a_camp_with_a_site() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		update_post_meta( $wordcamp_id, '_site_id', 123 );

		$html = $this->render_picker_for( $wordcamp_id );

		$this->assertStringContainsString( 'name="wcpt_push-mes-sponsors"', $html );
		$this->assertStringContainsString( 'Push new sponsors to site', $html );
	}

	/**
	 * Without a site there's nowhere to push to, so the picker doesn't offer it.
	 */
	public function test_group_picker_has_no_push_checkbox_without_a_site() {
		$this->set_current_user_as_wrangler();

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		$this->assertStringNotContainsString( 'push-mes-sponsors', $this->render_picker_for( $wordcamp_id ) );
	}

	/**
	 * Someone who can't change the groups isn't offered the push either.
	 */
	public function test_group_picker_has_no_push_checkbox_when_the_field_is_protected() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		update_post_meta( $wordcamp_id, '_site_id', 123 );

		$this->assertStringNotContainsString( 'push-mes-sponsors', $this->render_picker_for( $wordcamp_id ) );
	}

	/**
	 * Regions are gone: no taxonomy, so no Regions screen.
	 */
	public function test_regions_taxonomy_is_not_registered() {
		$this->assertFalse( taxonomy_exists( 'mes-regions' ) );
	}

	/**
	 * The sponsor screen has no Regional Sponsorships box.
	 */
	public function test_regional_sponsorships_box_is_not_added() {
		global $wp_meta_boxes;

		$wp_meta_boxes = array();

		set_current_screen( MES_Sponsor::POST_TYPE_SLUG );

		( new MES_Sponsor() )->add_meta_boxes();

		$registered = $wp_meta_boxes[ MES_Sponsor::POST_TYPE_SLUG ]['normal']['default'] ?? array();

		$this->assertArrayNotHasKey( 'mes_regional_sponsorships', $registered );
	}

	/**
	 * Saving a sponsor leaves the region levels stored before the cleanup exactly as they were.
	 */
	public function test_saving_a_sponsor_leaves_its_regional_levels_alone() {
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		update_post_meta( $sponsor_id, 'mes_regional_sponsorships', array( 4242 => 7 ) );

		$submitted = array( 'mes_regional_sponsorships' => array( 4242 => 9 ) );

		$this->invoke( new MES_Sponsor(), 'save_post_meta', array( $sponsor_id, $submitted ) );

		$this->assertSame( array( 4242 => 7 ), get_post_meta( $sponsor_id, 'mes_regional_sponsorships', true ) );
	}

	/**
	 * Neither sponsors nor sponsorship levels carry a region taxonomy.
	 */
	public function test_mes_post_types_have_no_region_taxonomy() {
		$this->assertNotContains( 'mes-regions', get_object_taxonomies( MES_Sponsor::POST_TYPE_SLUG ) );
		$this->assertNotContains( 'mes-regions', get_object_taxonomies( MES_Sponsorship_Level::POST_TYPE_SLUG ) );
	}

	/**
	 * A group picked in the same save as the status change reaches its camera kit wrangler, like
	 * its sponsors do.
	 */
	public function test_camera_wranglers_count_groups_posted_in_the_same_save() {
		$this->set_current_user_as_wrangler();

		$group_id = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		update_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'camera@example.com' );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$post_key    = wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' );

		$_POST['post_ID']   = (string) $wordcamp_id;
		$_POST[ $post_key ] = array( (string) $group_id );

		try {
			$addresses = MES_Sponsor_Group::get_camera_wranglers_for_camp( $wordcamp_id );
		} finally {
			unset( $_POST['post_ID'], $_POST[ $post_key ] );
		}

		$this->assertSame( array( 'camera@example.com' ), $addresses );
	}
}
