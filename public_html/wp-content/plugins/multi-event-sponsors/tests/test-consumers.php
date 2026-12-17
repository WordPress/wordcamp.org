<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the region-keyed consumers made group-aware: the public shortcode
 * and the organizer-reminders mailer.
 *
 * @group multi-event-sponsors
 * @group sponsor-groups
 */
class Test_MES_Consumers extends WP_UnitTestCase {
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
	 * A WCOR_Mailer instance without its constructor's trigger/hook wiring.
	 *
	 * @return WCOR_Mailer
	 */
	protected function bare_mailer() {
		return ( new ReflectionClass( 'WCOR_Mailer' ) )->newInstanceWithoutConstructor();
	}

	/**
	 * A camp targeted ONLY via a group (no legacy region anywhere).
	 *
	 * @return array [ $wordcamp_id, $sponsor_id, $level_id, $group_id ]
	 */
	protected function make_group_only_setup() {
		$group_id = self::factory()->term->create( array(
			'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG, 'name' => 'Global Program',
		) );
		$level_id = self::factory()->post->create( array(
			'post_type' => MES_Sponsorship_Level::POST_TYPE_SLUG, 'post_title' => 'Champion',
		) );

		$sponsor_id = self::factory()->post->create( array(
			'post_type'  => MES_Sponsor::POST_TYPE_SLUG,
			'post_title' => 'Groupy Sponsor Co',
		) );
		update_post_meta( $sponsor_id, 'mes_group_sponsorships', array( $group_id => $level_id ) );
		update_post_meta( $sponsor_id, 'mes_first_name', 'Grace' );
		update_post_meta( $sponsor_id, 'mes_last_name', 'Hopper' );
		update_post_meta( $sponsor_id, 'mes_email_address', 'grace@example.com' );

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_id ) );

		return array( $wordcamp_id, $sponsor_id, $level_id, $group_id );
	}

	/**
	 * Shortcode renders group section.
	 */
	public function test_shortcode_renders_group_section() {
		$this->make_group_only_setup();

		$mes    = new Multi_Event_Sponsors();
		$output = $mes->shortcode_multi_event_sponsors( array() );

		$this->assertStringContainsString( 'If your WordCamp is in the Global Program group:', $output );
		$this->assertStringContainsString( 'Groupy Sponsor Co', $output );
		$this->assertStringContainsString( 'Champion', $output );
	}

	/**
	 * Mailer mes info resolves level for group only camp.
	 */
	public function test_mailer_mes_info_resolves_level_for_group_only_camp() {
		list( $wordcamp_id ) = $this->make_group_only_setup();

		$info = $this->invoke( $this->bare_mailer(), 'get_mes_info', array( $wordcamp_id ) );

		$this->assertStringContainsString( 'Company: Groupy Sponsor Co', $info );
		$this->assertStringContainsString( 'Sponsorship Level: Champion', $info );
		$this->assertStringContainsString( 'Grace Hopper, grace@example.com', $info );
	}

	/**
	 * A reminder email post that goes to the camera kit wrangler.
	 *
	 * @return int Email post ID.
	 */
	protected function make_camera_wrangler_email() {
		// get_recipients() only reads the email's meta, so the post type doesn't matter here and a plain
		// post avoids depending on the reminders plugin's registration order.
		$email_id = self::factory()->post->create();

		add_post_meta( $email_id, 'wcor_send_where', 'wcor_send_camera_wrangler' );

		return $email_id;
	}

	/**
	 * The organizer email lists sponsors newest first, the way it did before groups, not grouped by level.
	 *
	 * Three sponsors at two levels: grouping by level would pull the oldest one up next to the newest.
	 */
	public function test_mailer_mes_info_lists_sponsors_newest_first_not_by_level() {
		$group_id = self::factory()->term->create( array( 'taxonomy' => MES_Sponsor_Group::TAXONOMY_SLUG ) );
		$gold     = self::factory()->post->create( array(
			'post_type'  => MES_Sponsorship_Level::POST_TYPE_SLUG,
			'post_title' => 'Gold',
		) );
		$silver   = self::factory()->post->create( array(
			'post_type'  => MES_Sponsorship_Level::POST_TYPE_SLUG,
			'post_title' => 'Silver',
		) );

		$sponsors = array(
			'Oldest Co' => array(
				'date'  => '2026-01-01 10:00:00',
				'level' => $gold,
			),
			'Middle Co' => array(
				'date'  => '2026-03-01 10:00:00',
				'level' => $silver,
			),
			'Newest Co' => array(
				'date'  => '2026-06-01 10:00:00',
				'level' => $gold,
			),
		);

		foreach ( $sponsors as $name => $sponsor ) {
			$date  = $sponsor['date'];
			$level = $sponsor['level'];
			$sponsor_id = self::factory()->post->create( array(
				'post_type'  => MES_Sponsor::POST_TYPE_SLUG,
				'post_title' => $name,
				'post_date'  => $date,
			) );
			update_post_meta( $sponsor_id, 'mes_group_sponsorships', array( $group_id => $level ) );
			update_post_meta( $sponsor_id, 'mes_email_address', sanitize_title( $name ) . '@example.com' );
		}

		$wordcamp_id = self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		update_post_meta( $wordcamp_id, 'mes_sponsor_groups', array( $group_id ) );

		$info = $this->invoke( $this->bare_mailer(), 'get_mes_info', array( $wordcamp_id ) );

		$newest = strpos( $info, 'Company: Newest Co' );
		$middle = strpos( $info, 'Company: Middle Co' );
		$oldest = strpos( $info, 'Company: Oldest Co' );

		$this->assertNotFalse( $newest );
		$this->assertNotFalse( $middle );
		$this->assertNotFalse( $oldest );
		$this->assertLessThan( $middle, $newest );
		$this->assertLessThan( $oldest, $middle );
		$this->assertMatchesRegularExpression( '/Company: Middle Co\s+Sponsorship Level: Silver/', $info );
	}

	/**
	 * A group-only camp's reminder reaches the camera kit wrangler set on its group.
	 */
	public function test_mailer_camera_wrangler_recipient_comes_from_the_camps_groups() {
		list( $wordcamp_id, , , $group_id ) = $this->make_group_only_setup();

		update_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'camera@example.com' );

		$recipients = $this->invoke( $this->bare_mailer(), 'get_recipients', array( $wordcamp_id, $this->make_camera_wrangler_email() ) );

		$this->assertSame( array( 'camera@example.com' ), array_values( $recipients ) );
	}

	/**
	 * The shortcode lists a sponsor once, under its group, even when it still has a region level.
	 */
	public function test_shortcode_lists_each_sponsor_once() {
		list( , $sponsor_id, $level_id ) = $this->make_group_only_setup();

		update_post_meta( $sponsor_id, 'mes_regional_sponsorships', array( 4242 => $level_id ) );

		$out = do_shortcode( '[multi-event-sponsors]' );

		$this->assertSame( 1, substr_count( $out, get_permalink( $sponsor_id ) ) );
	}

	/**
	 * The sponsor info the reminders use carries no regional levels.
	 */
	public function test_sponsor_info_has_no_regional_levels() {
		list( , $sponsor_id ) = $this->make_group_only_setup();

		$mes  = new Multi_Event_Sponsors();
		$info = $mes->get_sponsor_info( array( get_post( $sponsor_id ) ) );

		$this->assertArrayNotHasKey( 'sponsorship_levels', $info[ $sponsor_id ] );
	}

	/**
	 * A region's camera kit wrangler no longer gets the camp's reminders: only its groups' do.
	 */
	public function test_mailer_camera_wranglers_ignore_the_region_wrangler() {
		list( $wordcamp_id, , , $group_id ) = $this->make_group_only_setup();

		update_post_meta( $wordcamp_id, 'Multi-Event Sponsor Region', 4242 );
		update_option( 'mes_region_camera_wranglers', array( 4242 => 'region@example.com' ) );
		update_term_meta( $group_id, MES_Sponsor_Group::CAMERA_WRANGLER_META, 'group@example.com' );

		$recipients = $this->invoke( $this->bare_mailer(), 'get_recipients', array( $wordcamp_id, $this->make_camera_wrangler_email() ) );

		$this->assertSame( array( 'group@example.com' ), array_values( $recipients ) );
	}

	/**
	 * The [multi_event_sponsor_region] placeholder names the camp's groups, from the camp alone.
	 */
	public function test_mailer_audience_label_takes_only_the_camp() {
		list( $wordcamp_id ) = $this->make_group_only_setup();

		update_post_meta( $wordcamp_id, 'Multi-Event Sponsor Region', 4242 );

		$this->assertSame( 'Global Program', $this->invoke( $this->bare_mailer(), 'get_mes_audience_label', array( $wordcamp_id ) ) );
	}

	/**
	 * Groups picked in the same save as the status change still bring the camp's sponsors into the email.
	 *
	 * The "added to final schedule" reminder works out its recipients before the groups are stored.
	 */
	public function test_mailer_mes_recipients_include_groups_posted_in_the_same_save() {
		list( $wordcamp_id, , , $group_id ) = $this->make_group_only_setup();

		delete_post_meta( $wordcamp_id, MES_Sponsor_Group::CAMP_META_KEY );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		// The capability comes from a subrole: wcorg-subroles filters ad-hoc grants of it back out.
		$GLOBALS['wcorg_subroles'] = array( $user_id => array( 'wordcamp_wrangler' ) );
		wp_set_current_user( $user_id );

		$email_id = self::factory()->post->create();
		add_post_meta( $email_id, 'wcor_send_where', 'wcor_send_mes' );

		$_POST['post_ID'] = (string) $wordcamp_id;
		$_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] = array( (string) $group_id );

		try {
			$recipients = $this->invoke( $this->bare_mailer(), 'get_recipients', array( $wordcamp_id, $email_id ) );
		} finally {
			unset( $_POST['post_ID'], $_POST[ wcpt_key_to_str( MES_Sponsor_Group::WCPT_FIELD, 'wcpt_' ) ] );
			$GLOBALS['wcorg_subroles'] = array();
		}

		$this->assertContains( 'grace@example.com', $recipients );
	}
}
