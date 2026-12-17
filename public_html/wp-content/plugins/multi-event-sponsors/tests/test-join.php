<?php

defined( 'WPINC' ) || die();

/**
 * Tests for Multi_Event_Sponsors::get_wordcamp_me_sponsors(): a camp's sponsors come from its groups.
 *
 * @group multi-event-sponsors
 * @group sponsor-groups
 */
class Test_MES_Join extends WP_UnitTestCase {
	/**
	 * Start each test from a clean join, with no leftover request state.
	 */
	public function set_up() {
		parent::set_up();

		// The join reads the groups from $_POST, when the request is saving the camp.
		unset( $_POST['post_ID'], $_POST['action'], $_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] );
	}

	/**
	 * Leave no request state or subroles behind.
	 */
	public function tear_down() {
		unset( $_POST['post_ID'], $_POST['action'], $_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] );

		$GLOBALS['wcorg_subroles'] = array();

		parent::tear_down();
	}

	/**
	 * Log in as a wrangler, who can change a camp's groups.
	 *
	 * @return int The user ID.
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
	 * Create a sponsor, a camp, and a level, joined via a sponsor group.
	 *
	 * @return array [ $sponsor_id, $wordcamp_id, $level_id, $group_id ]
	 */
	protected function make_group_pair() {
		$group_id   = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$level_id   = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $sponsor_id, 'mes_group_sponsorships', array( $group_id => $level_id ) );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_id ) );

		return array( $sponsor_id, $wordcamp_id, $level_id, $group_id );
	}

	/**
	 * Group match includes sponsor.
	 */
	public function test_group_match_includes_sponsor() {
		list( $sponsor_id, $wordcamp_id ) = $this->make_group_pair();

		$mes = new Multi_Event_Sponsors();
		$ids = wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' );

		$this->assertContains( $sponsor_id, $ids );
	}

	/**
	 * Group grouped by level sets level.
	 */
	public function test_group_grouped_by_level_sets_level() {
		list( , $wordcamp_id, $level_id ) = $this->make_group_pair();

		$mes      = new Multi_Event_Sponsors();
		$by_level = $mes->get_wordcamp_me_sponsors( $wordcamp_id, 'sponsor_level' );

		$this->assertArrayHasKey( $level_id, $by_level );
	}

	/**
	 * Multiple matching groups pick the level with the highest contribution per attendee.
	 *
	 * That's how the rest of MES ranks levels. Levels have no settable menu_order,
	 * and the lower level is created first, so a fallback to post ID would pick it.
	 */
	public function test_multiple_matching_groups_pick_highest_contribution_level() {
		$group_a = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group_b = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		$low_level  = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
		$high_level = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );

		update_post_meta( $low_level, 'mes_contribution_per_attendee', 1.5 );
		update_post_meta( $high_level, 'mes_contribution_per_attendee', 4 );

		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta(
			$sponsor_id,
			'mes_group_sponsorships',
			array(
				$group_a => $low_level,
				$group_b => $high_level,
			)
		);

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_a, $group_b ) );

		$mes      = new Multi_Event_Sponsors();
		$by_level = $mes->get_wordcamp_me_sponsors( $wordcamp_id, 'sponsor_level' );

		$this->assertArrayHasKey( $high_level, $by_level );
		$this->assertArrayNotHasKey( $low_level, $by_level );
	}

	/**
	 * Levels with the same contribution tie, and the tie goes to the lowest level post ID.
	 *
	 * The higher-ID level is mapped through the group listed first, so an "order of groups"
	 * or "highest ID" rule would pick it instead.
	 */
	public function test_equal_contribution_levels_pick_the_lowest_level_id() {
		$group_a = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$group_b = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );

		$lower_id_level  = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
		$higher_id_level = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );

		update_post_meta( $lower_id_level, 'mes_contribution_per_attendee', 2 );
		update_post_meta( $higher_id_level, 'mes_contribution_per_attendee', 2 );

		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta(
			$sponsor_id,
			'mes_group_sponsorships',
			array(
				$group_a => $higher_id_level,
				$group_b => $lower_id_level,
			)
		);

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_a, $group_b ) );

		$mes      = new Multi_Event_Sponsors();
		$by_level = $mes->get_wordcamp_me_sponsors( $wordcamp_id, 'sponsor_level' );

		$this->assertArrayHasKey( $lower_id_level, $by_level );
		$this->assertArrayNotHasKey( $higher_id_level, $by_level );
	}

	/**
	 * A sponsor with only a region level isn't placed on a camp in that region: regions don't count.
	 */
	public function test_a_region_only_sponsor_is_not_placed_on_a_region_camp() {
		$level_id   = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
		$sponsor_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $sponsor_id, 'mes_regional_sponsorships', array( 4242 => $level_id ) );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, 'Multi-Event Sponsor Region', 4242 );

		$mes = new Multi_Event_Sponsors();

		$this->assertEmpty( $mes->get_wordcamp_me_sponsors( $wordcamp_id ) );
	}

	/**
	 * A camp with a stored region and a group gets the group's sponsors, and nothing from the region.
	 */
	public function test_a_camp_with_a_region_and_a_group_gets_only_the_group_sponsors() {
		list( $group_sponsor, $wordcamp_id, $level_id ) = $this->make_group_pair();

		$region_sponsor = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $region_sponsor, 'mes_regional_sponsorships', array( 4242 => $level_id ) );
		update_post_meta( $wordcamp_id, 'Multi-Event Sponsor Region', 4242 );

		$mes = new Multi_Event_Sponsors();

		$this->assertSame( array( $group_sponsor ), wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' ) );
	}

	/**
	 * While the WordCamp screen saves a camp, the groups it posted count before they're stored.
	 *
	 * The "added to final schedule" reminders work out their recipients in that save, before
	 * metabox_save() stores the groups.
	 */
	public function test_posted_groups_count_for_the_camp_being_saved() {
		list( $sponsor_id, $wordcamp_id, , $group_id ) = $this->make_group_pair();

		delete_post_meta( $wordcamp_id, MES_Sponsor_Group::CAMP_META_KEY );

		$this->set_current_user_as_wrangler();

		$_POST['post_ID'] = (string) $wordcamp_id;
		$_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] = array( (string) $group_id );

		$mes = new Multi_Event_Sponsors();

		$this->assertContains( $sponsor_id, wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' ) );
	}

	/**
	 * Groups posted while saving another post don't count for this camp.
	 */
	public function test_posted_groups_for_another_post_are_ignored() {
		list( , $wordcamp_id, , $group_id ) = $this->make_group_pair();

		delete_post_meta( $wordcamp_id, MES_Sponsor_Group::CAMP_META_KEY );

		$this->set_current_user_as_wrangler();

		$_POST['post_ID'] = (string) self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] = array( (string) $group_id );

		$mes = new Multi_Event_Sponsors();

		$this->assertEmpty( $mes->get_wordcamp_me_sponsors( $wordcamp_id ) );
	}

	/**
	 * A save that doesn't post the groups field, like Quick Edit, uses the stored groups.
	 */
	public function test_stored_groups_count_when_the_field_is_not_posted() {
		list( $sponsor_id, $wordcamp_id ) = $this->make_group_pair();

		$this->set_current_user_as_wrangler();

		$_POST['post_ID'] = (string) $wordcamp_id;

		$mes = new Multi_Event_Sponsors();

		$this->assertContains( $sponsor_id, wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' ) );
	}

	/**
	 * Someone who can't change a camp's groups can't change its sponsors by posting groups either.
	 */
	public function test_posted_groups_are_ignored_when_the_user_cannot_change_groups() {
		$stored_group = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$posted_group = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$level_id     = self::factory()->post->create( array( 'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG ) );
		$stored_one   = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );
		$posted_one   = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $stored_one, 'mes_group_sponsorships', array( $stored_group => $level_id ) );
		update_post_meta( $posted_one, 'mes_group_sponsorships', array( $posted_group => $level_id ) );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $wordcamp_id, MES_Sponsor_Group::CAMP_META_KEY, array( $stored_group ) );

		// No wrangler capability, so wcpt treats the groups field as locked.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$_POST['post_ID'] = (string) $wordcamp_id;
		$_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] = array( (string) $posted_group );

		$mes = new Multi_Event_Sponsors();

		$this->assertSame( array( $stored_one ), wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' ) );
	}

	/**
	 * Stored groups that aren't a list, or name no group, give no sponsors and no warning.
	 */
	public function test_a_camp_with_unusable_group_meta_gets_no_sponsors_and_no_warning() {
		$this->make_group_pair();

		$not_a_list = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$no_group   = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );

		update_post_meta( $not_a_list, MES_Sponsor_Group::CAMP_META_KEY, 'oops' );
		update_post_meta( $no_group, MES_Sponsor_Group::CAMP_META_KEY, array( 999999 ) );

		$mes = new Multi_Event_Sponsors();

		$this->assertSame( array(), $mes->get_wordcamp_me_sponsors( $not_a_list ) );
		$this->assertSame( array(), $mes->get_wordcamp_me_sponsors( $no_group ) );
	}

	/**
	 * Deselecting every group on the WordCamp screen posts no groups field at all. That save stores
	 * no groups, so while it runs the camp has none either.
	 */
	public function test_a_full_save_with_every_group_deselected_gives_no_sponsors() {
		list( , $wordcamp_id ) = $this->make_group_pair();

		$this->set_current_user_as_wrangler();

		$_POST['action']  = 'editpost';
		$_POST['post_ID'] = (string) $wordcamp_id;

		$mes = new Multi_Event_Sponsors();

		$this->assertSame( array(), $mes->get_wordcamp_me_sponsors( $wordcamp_id ) );
	}

	/**
	 * Quick Edit has no groups field, and doesn't change the groups, so the stored ones count.
	 */
	public function test_quick_edit_keeps_the_stored_groups() {
		list( $sponsor_id, $wordcamp_id ) = $this->make_group_pair();

		$this->set_current_user_as_wrangler();

		$_POST['action']  = 'inline-save';
		$_POST['post_ID'] = (string) $wordcamp_id;

		$mes = new Multi_Event_Sponsors();

		$this->assertContains( $sponsor_id, wp_list_pluck( $mes->get_wordcamp_me_sponsors( $wordcamp_id ), 'ID' ) );
	}
}
