<?php

namespace WordCamp\WCPT\Tests;

use MES_Sponsor_Group;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/trait-wordcamp-fixtures.php';

defined( 'WPINC' ) || die();

/**
 * Tests for the metadata a WordCamp needs before it can be added to the schedule.
 *
 * @group wcpt
 */
class Test_WordCamp_Scheduled_Meta extends WP_UnitTestCase {

	use \WordCamp_Fixtures;

	/**
	 * The camp being scheduled.
	 *
	 * @var int
	 */
	protected $camp;

	/**
	 * Create a camp as its organizer, then switch to a wrangler, who can schedule it.
	 */
	public function set_up() {
		parent::set_up();

		global $wcorg_subroles;

		$wcorg_subroles = array();
		$this->camp     = $this->create_wordcamp( $this->become_contributor() );

		$this->become_wrangler();

		// The rule only applies above the site ID it went live for, which no factory post reaches.
		add_filter( 'wcpt_require_complete_meta_min_site_id', '__return_zero' );
	}

	/**
	 * Leave the globals clean for whatever runs next.
	 */
	public function tear_down() {
		global $wcorg_subroles;

		$wcorg_subroles = array();
		$_POST          = array();

		parent::tear_down();
	}

	/**
	 * Post every field scheduling requires, except the sponsor groups, the way the WordCamp screen does.
	 */
	protected function post_every_scheduled_field_but_the_groups() {
		foreach ( \WordCamp_Admin::get_required_fields( 'scheduled', $this->camp ) as $field ) {
			if ( ! in_array( $field, array( 'Multi-Event Sponsor Groups', 'Multi-Event Sponsor Region' ), true ) ) {
				$_POST[ wcpt_key_to_str( $field, 'wcpt_' ) ] = 'filled in';
			}
		}
	}

	/**
	 * Ask for the camp to be scheduled, and return the status it ends up in.
	 *
	 * @return string
	 */
	protected function schedule() {
		wp_update_post(
			array(
				'ID'          => $this->camp,
				'post_status' => 'wcpt-scheduled',
			)
		);

		return get_post_status( $this->camp );
	}

	/**
	 * Scheduling asks for sponsor groups, not a region.
	 *
	 * @covers WordCamp_Admin::get_required_fields
	 */
	public function test_required_fields_name_the_groups_not_the_region() {
		$required = \WordCamp_Admin::get_required_fields( 'scheduled', $this->camp );

		$this->assertContains( 'Multi-Event Sponsor Groups', $required );
		$this->assertNotContains( 'Multi-Event Sponsor Region', $required );
	}

	/**
	 * The WordCamp screen has no Region field.
	 *
	 * @covers WordCamp_Admin::meta_keys
	 */
	public function test_region_field_is_not_on_the_wordcamp_screen() {
		$this->assertArrayNotHasKey( 'Multi-Event Sponsor Region', \WordCamp_Admin::meta_keys( 'wordcamp' ) );
		$this->assertArrayNotHasKey( 'Multi-Event Sponsor Region', \WordCamp_Admin::meta_keys( 'all' ) );
	}

	/**
	 * A region no longer gets a camp its sponsors, so it doesn't get it scheduled either.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_a_camp_with_only_a_region_is_not_scheduled() {
		$this->post_every_scheduled_field_but_the_groups();
		$_POST['wcpt_multi-event_sponsor_region'] = '4242';

		$this->assertSame( 'wcpt-needs-schedule', $this->schedule() );
	}

	/**
	 * A scheduled camp whose groups are gone goes back to Needs Schedule when a wrangler saves it,
	 * the way a camp with no region and no group always has.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_an_already_scheduled_camp_with_no_group_is_demoted_when_saved() {
		$this->post_every_scheduled_field_but_the_groups();
		$_POST['wcpt_multi-event_sponsor_groups'] = array( (string) self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) ) );

		$this->assertSame( 'wcpt-scheduled', $this->schedule() );

		delete_post_meta( $this->camp, MES_Sponsor_Group::CAMP_META_KEY );
		unset( $_POST['wcpt_multi-event_sponsor_groups'] );

		$this->assertSame( 'wcpt-needs-schedule', $this->schedule() );
	}

	/**
	 * A camp with no sponsor group can't be scheduled, since it would get no sponsors.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_a_camp_with_no_group_is_not_scheduled() {
		$this->post_every_scheduled_field_but_the_groups();

		$this->assertSame( 'wcpt-needs-schedule', $this->schedule() );
	}

	/**
	 * A camp with a sponsor group can be scheduled, with nothing switched on first.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_a_group_only_camp_can_be_scheduled() {
		$this->post_every_scheduled_field_but_the_groups();
		$_POST['wcpt_multi-event_sponsor_groups'] = array( (string) self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) ) );

		$this->assertSame( 'wcpt-scheduled', $this->schedule() );
	}

	/**
	 * Put the camp in the schedule directly, as if a wrangler had scheduled it earlier.
	 */
	protected function mark_scheduled() {
		global $wpdb;

		$wpdb->update( $wpdb->posts, array( 'post_status' => 'wcpt-scheduled' ), array( 'ID' => $this->camp ) );
		clean_post_cache( $this->camp );
	}

	/**
	 * Someone who can't change the groups (a mentor) gets a disabled picker that posts nothing, so the
	 * saved groups count for them. Otherwise their save would take a group-only camp off the schedule.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_a_saved_group_keeps_the_camp_scheduled_when_the_user_cannot_change_groups() {
		update_post_meta( $this->camp, MES_Sponsor_Group::CAMP_META_KEY, array( self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) ) ) );
		$this->mark_scheduled();
		$this->become_contributor();

		$this->post_every_scheduled_field_but_the_groups();

		$this->assertSame( 'wcpt-scheduled', $this->schedule() );
	}

	/**
	 * Groups posted by someone who can't change them don't count: they'd never be saved.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_posted_groups_do_not_count_when_the_user_cannot_change_groups() {
		$this->mark_scheduled();
		$this->become_contributor();

		$this->post_every_scheduled_field_but_the_groups();
		$_POST['wcpt_multi-event_sponsor_groups'] = array( (string) self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) ) );

		$this->assertSame( 'wcpt-needs-schedule', $this->schedule() );
	}

	/**
	 * A posted group ID that isn't a sponsor group doesn't count.
	 *
	 * @covers WordCamp_Admin::require_complete_meta_to_publish_wordcamp
	 */
	public function test_a_made_up_group_id_does_not_schedule_the_camp() {
		$this->post_every_scheduled_field_but_the_groups();
		$_POST['wcpt_multi-event_sponsor_groups'] = array( '999999' );

		$this->assertSame( 'wcpt-needs-schedule', $this->schedule() );
	}
}
