<?php

namespace WordCamp\Groups\Tests;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * Coverage for the intro copy on group sites' archive headers.
 *
 * "Meetup" is a trademark, so the copy doesn't use it as a generic noun (#2482).
 *
 * @group groups
 */
class Test_Groups_Site_Intro_Copy extends Groups_TestCase {

	const THEME_DIR = SUT_WP_CONTENT_DIR . 'themes/groups-site/';

	/**
	 * Render a pattern file the way WordPress does: include it and capture its output.
	 *
	 * @param string $slug The pattern's file name, without extension.
	 */
	private function render_pattern( string $slug ): string {
		ob_start();
		include self::THEME_DIR . 'patterns/' . $slug . '.php';

		return ob_get_clean();
	}

	/**
	 * The headers' intro copy doesn't call events "meetups".
	 *
	 * @dataProvider data_headers
	 *
	 * @param string $slug     The pattern's file name, without extension.
	 * @param string $expected Text the intro still carries.
	 */
	public function test_intro_does_not_use_meetup_as_a_generic_term( string $slug, string $expected ) {
		$html = $this->render_pattern( $slug );

		$this->assertStringContainsString( $expected, $html );
		$this->assertStringNotContainsStringIgnoringCase( 'meetup', $html );
	}

	/**
	 * Data provider for test_intro_does_not_use_meetup_as_a_generic_term().
	 */
	public function data_headers(): array {
		return array(
			'events archive'   => array( 'archive-events-header', 'Gatherings, workshops, and socials' ),
			'groups directory' => array( 'groups-directory-header', 'host gatherings, workshops, and socials' ),
		);
	}
}
