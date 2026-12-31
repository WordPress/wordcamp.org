<?php

namespace WordCamp\WCPT\Tests;
use WordPress_Community\Applications\Events_Application;
use WordPress_Community\Applications\Meetup_Application;
use WordPress_Community\Applications\WordCamp_Application;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the application submitter rate limit.
 *
 * @group wcpt
 */
class Test_Event_Application_Rate_Limit extends WP_UnitTestCase {

	const LIMIT = 3;
	const IP    = '203.0.113.99';

	/**
	 * The application under test.
	 *
	 * @var WordCamp_Application
	 */
	protected $application;

	/**
	 * The address in place before the test replaced it.
	 *
	 * @var string|null
	 */
	protected $original_remote_addr;

	/**
	 * Set up the application and a known submitter address.
	 */
	public function set_up() {
		parent::set_up();

		$this->application          = new WordCamp_Application();
		$this->original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR']     = self::IP;
	}

	/**
	 * Put the address back. The harness resets `$_GET`, `$_POST` and `$_REQUEST`
	 * between tests, but leaves `$_SERVER` alone, so this would otherwise leak into
	 * every class that runs after it.
	 */
	public function tear_down() {
		if ( null === $this->original_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->original_remote_addr;
		}

		parent::tear_down();
	}

	/**
	 * Create applications attributed to the fixture address.
	 *
	 * @param int $count How many to create.
	 *
	 * @return int[] The created post IDs.
	 */
	protected function create_applications( $count ) {
		$ids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id = self::factory()->post->create( array(
				'post_type'   => WCPT_POST_TYPE_ID,
				'post_status' => WCPT_DEFAULT_STATUS,
			) );

			add_post_meta( $id, '_application_submitter_ip_address', self::IP );
			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * @covers WordPress_Community\Applications\Event_Application::is_rate_limited
	 */
	public function test_not_limited_below_the_threshold() {
		$this->create_applications( self::LIMIT - 1 );

		$this->assertFalse( $this->application->is_rate_limited() );
	}

	/**
	 * The cap is per address, so another submitter is unaffected.
	 *
	 * @covers WordPress_Community\Applications\Event_Application::is_rate_limited
	 */
	public function test_other_addresses_are_not_limited() {
		$this->create_applications( self::LIMIT );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';

		$this->assertFalse( $this->application->is_rate_limited() );
	}

	/**
	 * Trashing the applications must not hand the submitter a fresh allowance.
	 *
	 * @covers WordPress_Community\Applications\Event_Application::is_rate_limited
	 */
	public function test_trashed_applications_still_count() {
		global $wcorg_subroles;

		$applications = $this->create_applications( self::LIMIT );

		/*
		 * Trashing is a status change, and `WordCamp_Status_Guard` only lets a wrangler make
		 * one. Asserted, because an untrashed application still counts and this test would
		 * pass without ever trashing anything.
		 */
		$wrangler       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$wcorg_subroles = array( $wrangler => array( 'wordcamp_wrangler' ) );
		wp_set_current_user( $wrangler );

		foreach ( $applications as $id ) {
			wp_trash_post( $id );
			$this->assertSame( 'trash', get_post_status( $id ), 'The fixture was not trashed.' );
		}

		$wcorg_subroles = array();
		wp_set_current_user( 0 );

		$this->assertTrue( $this->application->is_rate_limited() );
	}

	/**
	 * Applications older than the window do not count.
	 *
	 * @covers WordPress_Community\Applications\Event_Application::is_rate_limited
	 */
	public function test_older_applications_are_outside_the_window() {
		$stale = gmdate( 'Y-m-d H:i:s', time() - ( 2 * HOUR_IN_SECONDS ) );

		foreach ( $this->create_applications( self::LIMIT ) as $id ) {
			wp_update_post( array(
				'ID'            => $id,
				'post_date'     => $stale,
				'post_date_gmt' => $stale,
			) );
		}

		$this->assertFalse( $this->application->is_rate_limited() );
	}

	/**
	 * The cap counts by post status, so it only works where they are registered.
	 * The Campus Connect handler registers them before calling this, because the
	 * events network does not.
	 *
	 * @covers WordPress_Community\Applications\Event_Application::is_rate_limited
	 */
	public function test_counting_depends_on_registered_statuses() {
		$this->create_applications( self::LIMIT );

		$this->assertTrue( $this->application->is_rate_limited(), 'Should count where the statuses are registered.' );

		// Drop them the way a site that never ran the loader's `init` hook would have
		// them, then confirm the cap stops counting. This is why the Campus Connect
		// handler registers them before it asks.
		$registered = array();

		foreach ( array_keys( \WordCamp_Loader::get_post_statuses() ) as $status ) {
			if ( isset( $GLOBALS['wp_post_statuses'][ $status ] ) ) {
				$registered[ $status ] = $GLOBALS['wp_post_statuses'][ $status ];
				unset( $GLOBALS['wp_post_statuses'][ $status ] );
			}
		}

		$limited_without_statuses = $this->application->is_rate_limited();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring what the test removed.
		$GLOBALS['wp_post_statuses'] = array_merge( $GLOBALS['wp_post_statuses'], $registered );

		$this->assertFalse( $limited_without_statuses, 'Should not count where the statuses are unregistered.' );
		$this->assertTrue( $this->application->is_rate_limited(), 'Restoring the statuses restores counting.' );
	}

	/**
	 * Each application form, with the name of its email field.
	 *
	 * @return array[]
	 */
	public function data_application_forms() {
		return array(
			'WordCamp' => array( WordCamp_Application::class, 'q_1079059_email' ),
			'Events'   => array( Events_Application::class, 'q_email' ),
			'Meetup'   => array( Meetup_Application::class, 'q_email' ),
		);
	}

	/**
	 * Every form records the submitter, so the cap applies to each of them.
	 *
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\Event_Application::submit_application
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_each_form_stops_at_the_threshold( $class_name, $email_field ) {
		add_filter( 'wcpt_slack_notifications_enabled', '__return_false' );
		add_filter( 'pre_wp_mail', '__return_true' );

		// The Events and Meetup forms fall back to this account as an author.
		self::factory()->user->create( array( 'user_email' => 'support@wordcamp.org' ) );

		$applicant = self::factory()->user->create_and_get( array( 'user_login' => 'applicant' ) );
		wp_set_current_user( $applicant->ID );

		/** @var \WordPress_Community\Applications\Event_Application $application */
		$application = new $class_name();
		$data        = array();

		foreach ( $application->get_default_application_values() as $key => $default ) {
			$data[ $key ] = is_array( $default ) ? array() : 'Answer';
		}

		foreach ( array( 'q_4236565_wporg_username', 'q_wporg_username' ) as $field ) {
			$data[ $field ] = $applicant->user_login;
		}

		$data['q_1079060_country'] = '';
		$data[ $email_field ]      = 'ana@example.org';
		$notices              = array();

		for ( $i = 0; $i <= self::LIMIT; $i++ ) {
			// Each one differs, so that the duplicate check doesn't swallow it.
			$data[ $email_field ] = "ana+$i@example.org";

			ob_start();
			$application->submit_application( $data );
			$notices[] = ob_get_clean();
		}

		$created = get_posts( array(
			'post_type'      => $application->get_event_type(),
			'post_status'    => get_post_stati(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		) );

		$this->assertCount( self::LIMIT, $created );
		$this->assertStringContainsString( 'notice-success', $notices[ self::LIMIT - 1 ] );
		$this->assertStringContainsString( 'notice-error', $notices[ self::LIMIT ] );

		foreach ( $created as $id ) {
			$this->assertSame( self::IP, get_post_meta( $id, '_application_submitter_ip_address', true ) );
		}
	}

	/**
	 * Sending the same application twice creates one post, and both times reports success.
	 *
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\Event_Application::is_duplicate_submission
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_identical_resubmission_is_not_saved_twice( $class_name, $email_field ) {
		add_filter( 'wcpt_slack_notifications_enabled', '__return_false' );
		add_filter( 'pre_wp_mail', '__return_true' );

		self::factory()->user->create( array( 'user_email' => 'support@wordcamp.org' ) );

		$applicant = self::factory()->user->create_and_get( array( 'user_login' => 'applicant' ) );
		wp_set_current_user( $applicant->ID );

		/** @var \WordPress_Community\Applications\Event_Application $application */
		$application = new $class_name();
		$data        = array();

		foreach ( $application->get_default_application_values() as $key => $default ) {
			$data[ $key ] = is_array( $default ) ? array() : 'Answer';
		}

		foreach ( array( 'q_4236565_wporg_username', 'q_wporg_username' ) as $field ) {
			$data[ $field ] = $applicant->user_login;
		}

		$data['q_1079060_country'] = '';
		$data[ $email_field ]      = "o'ana@example.org";

		// Posted data arrives slashed.
		$data = wp_slash( $data );

		for ( $i = 0; $i < 2; $i++ ) {
			ob_start();
			$application->submit_application( $data );
			$this->assertStringContainsString( 'notice-success', ob_get_clean() );
		}

		$created = get_posts( array(
			'post_type'      => $application->get_event_type(),
			'post_status'    => get_post_stati(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		) );

		$this->assertCount( 1, $created );
	}

	/**
	 * The address is stored with the post, before the rest of its fields.
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::create_post
	 */
	public function test_address_is_stored_before_the_other_fields() {
		add_filter( 'wcpt_slack_notifications_enabled', '__return_false' );
		add_filter( 'pre_wp_mail', '__return_true' );

		$applicant = self::factory()->user->create_and_get( array( 'user_login' => 'applicant' ) );
		wp_set_current_user( $applicant->ID );

		$application = new \WordPress_Community\Applications\WordCamp_Application();
		$data        = array();

		foreach ( $application->get_default_application_values() as $key => $default ) {
			$data[ $key ] = is_array( $default ) ? array() : 'Answer';
		}

		$data['q_4236565_wporg_username'] = $applicant->user_login;
		$data['q_1079059_email']          = 'ana@example.org';
		$data['q_1079060_country']        = array( 'PT' );

		ob_start();
		try {
			$application->submit_application( $data );
		} catch ( \TypeError $error ) {
			// The country lookup doesn't expect a list.
			unset( $error );
		} finally {
			ob_end_clean();
		}

		$created = get_posts( array(
			'post_type'      => WCPT_POST_TYPE_ID,
			'post_status'    => get_post_stati(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
		) );

		$this->assertCount( 1, $created );
		$this->assertSame( self::IP, get_post_meta( $created[0], '_application_submitter_ip_address', true ) );
	}
}
