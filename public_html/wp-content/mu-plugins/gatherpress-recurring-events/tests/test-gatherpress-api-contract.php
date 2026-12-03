<?php
/**
 * Asserts every GatherPress class/method/constant/property this extension
 * calls directly still exists, with the expected shape.
 *
 * @package WordPressdotorg\GatherPress_Recurring_Events\Tests
 */

namespace WordPressdotorg\GatherPress_Recurring_Events\Tests;

use WordPressdotorg\GatherPress_Recurring_Events\Rest_API;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * This is the class of test that would have caught the GATHERPRESS_CACHE_GROUP
 * bug faster if the mistake had instead been calling a real-but-wrong
 * GatherPress method or constant: a class_exists() guard (what the plugin
 * itself uses to decide whether to bootstrap at all) passes as long as the
 * class is real, even when the specific method/constant/property this
 * integration actually calls has been renamed or removed. Nothing short of
 * checking the exact member against the exact class catches that — see the
 * `groups-gatherpress-compat-test` skill, section 8/9, which documents this
 * exact pattern (and the wrong-class bug, #1874, it was written to prevent)
 * for the sibling Groups integration.
 *
 * Keep this list in sync with what the extension actually calls — grep
 * `GatherPress\\Core` across `mu-plugins/gatherpress-recurring-events/includes`
 * to find anything this list is missing. A method/constant/property this
 * list doesn't cover isn't protected by this test — the coverage is only as
 * good as the list.
 *
 * @group gatherpress-recurring-events
 */
final class Test_GatherPress_Api_Contract extends WP_UnitTestCase {

	/**
	 * Every class this extension imports, and the methods/constants
	 * actually called on it (including `save_datetimes()`, which only this
	 * test suite's own fixtures call, to seed a real GatherPress event date
	 * the same way GatherPress itself would).
	 *
	 * No properties since 0.36.0 removed `Event::$rsvp`, the only one read;
	 * a property read here would need its own check again.
	 */
	const CONTRACT = array(
		'GatherPress\Core\Event\Event'          => array(
			'methods' => array( 'can_read_rsvps', 'has_event_past', 'maybe_get_online_event_link', 'save_datetimes' ),
		),
		'GatherPress\Core\Rsvp\Rsvp'            => array(
			'methods'   => array( 'save', 'responses', 'is_enabled' ),
			'constants' => array( 'COMMENT_TYPE' ),
		),
		'GatherPress\Core\Rsvp\Cache'           => array(
			'methods'   => array( 'get', 'set', 'delete' ),
			// `Rsvp_Cache` filters the transient this names, so a rename
			// upstream would silently stop guarding the cache rather than
			// fatal. Nothing else would catch that.
			'constants' => array( 'CACHE_KEY' ),
		),
		'GatherPress\Core\Rsvp\Response\Status' => array(
			'methods' => array( 'values' ),
		),
		// Series reminders are held back by this mail type's name.
		'GatherPress\Core\Event\Email' => array(
			'constants' => array( 'REMINDER_TYPE' ),
		),
		'GatherPress\Core\Calendar\External\External' => array(
			'methods' => array( 'get_ical_event_string' ),
		),
		// `Ical::serve_feed()` sends a feed's response out of these, the way `send_ics_file()` does.
		'GatherPress\Core\Calendar\External\Setup' => array(
			'methods'   => array( 'get_ics_body', 'get_ics_cache_key', 'generate_ics_filename', 'get_etag', 'is_not_modified', 'send_ics_headers' ),
			'constants' => array( 'ICAL_SLUG' ),
		),
		'GatherPress\Core\Calendar\External\Cache' => array(
			'methods' => array( 'remember', 'get_last_modified', 'mark_changed' ),
		),
		// Only this suite's fixtures call this, to sign a block template the
		// same way the server does when it emits one.
		'GatherPress\Core\Blocks\Rsvp_Template' => array(
			'methods' => array( 'sign_template', 'verify_template' ),
		),
		'GatherPress\Core\Utility'              => array(
			'methods' => array(
				'ensure_user_authentication',
				// The front-end event form's Time zone control is built from
				// these two: the grouped choices it offers, and the allowlist
				// it validates a submission against (#2021).
				'timezone_choices',
				'list_timezone_and_utc_offsets',
			),
		),
	);

	/**
	 * @dataProvider provide_contract_classes
	 */
	public function test_class_exists( string $class ) {
		$this->assertTrue(
			class_exists( $class ),
			"Expected class {$class} to exist — plugin.php guards its own bootstrap with a class_exists() check, so this failing means the extension is silently going dormant, not fataling."
		);
	}

	/**
	 * @dataProvider provide_contract_methods
	 */
	public function test_method_exists( string $class, string $method ) {
		$this->assertTrue(
			method_exists( $class, $method ),
			"Expected {$class}::{$method}() to exist. If GatherPress renamed or removed it, find every call site with `grep -rn '{$method}(' public_html/wp-content/mu-plugins/gatherpress-recurring-events/includes` and update them."
		);
	}

	/**
	 * @dataProvider provide_contract_constants
	 */
	public function test_constant_exists( string $class, string $constant ) {
		$this->assertTrue(
			defined( "{$class}::{$constant}" ),
			"Expected {$class}::{$constant} to be defined."
		);
	}

	/**
	 * The REST namespace this extension appends occurrence identity to.
	 *
	 * Not a class member, so it needs its own case: `Rest_API::upstream_context()`
	 * matches route names against it, and a silent fallback would leave
	 * GatherPress's own RSVP routes unscoped again.
	 */
	public function test_rest_namespace_constant_exists() {
		$this->assertTrue(
			defined( 'GATHERPRESS_REST_NAMESPACE' ),
			'Expected GATHERPRESS_REST_NAMESPACE to be defined.'
		);
		$this->assertSame( GATHERPRESS_REST_NAMESPACE, Rest_API::upstream_namespace() );
	}

	/** Data provider: one case per class in CONTRACT. */
	public function provide_contract_classes(): array {
		$cases = array();
		foreach ( array_keys( self::CONTRACT ) as $class ) {
			$cases[ $class ] = array( $class );
		}
		return $cases;
	}

	/** Data provider: one case per class/method pair in CONTRACT. */
	public function provide_contract_methods(): array {
		$cases = array();
		foreach ( self::CONTRACT as $class => $members ) {
			foreach ( $members['methods'] ?? array() as $method ) {
				$cases[ "{$class}::{$method}" ] = array( $class, $method );
			}
		}
		return $cases;
	}

	/** Data provider: one case per class/constant pair in CONTRACT. */
	public function provide_contract_constants(): array {
		$cases = array();
		foreach ( self::CONTRACT as $class => $members ) {
			foreach ( $members['constants'] ?? array() as $constant ) {
				$cases[ "{$class}::{$constant}" ] = array( $class, $constant );
			}
		}
		return $cases;
	}
}
