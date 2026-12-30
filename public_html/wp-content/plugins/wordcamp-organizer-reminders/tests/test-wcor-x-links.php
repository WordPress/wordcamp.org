<?php

defined( 'WPINC' ) || die();

/**
 * The X links in reminder emails.
 *
 * @group organizer-reminders
 */
class Test_WCOR_X_Links extends WP_UnitTestCase {
	/**
	 * Build a URL with the mailer's helper.
	 *
	 * @param string $value Stored field value.
	 * @param string $path  Optional path.
	 *
	 * @return string
	 */
	protected function url( $value, $path = '' ) {
		return ( new ReflectionMethod( 'WCOR_Mailer', 'get_x_url' ) )->invoke( $GLOBALS['WCOR_Mailer'] ?? new WCOR_Mailer(), $value, $path );
	}

	/**
	 * Every way of writing the handle or hashtag gives the same link.
	 */
	public function test_handles_and_hashtags_are_normalized() {
		foreach ( array( 'wordcamp', '@wordcamp', ' https://twitter.com/wordcamp ', 'x.com/wordcamp?lang=en' ) as $value ) {
			$this->assertSame( 'https://x.com/wordcamp', $this->url( $value ), $value );
		}

		foreach ( array( 'wcus', '#wcus', 'https://twitter.com/hashtag/wcus' ) as $value ) {
			$this->assertSame( 'https://x.com/hashtag/wcus', $this->url( $value, 'hashtag/' ), $value );
		}
	}

	/**
	 * A field with no name in it is not linked.
	 */
	public function test_empty_value_is_not_linked() {
		foreach ( array( '', '@', '#', 'https://twitter.com/' ) as $value ) {
			$this->assertSame( 'N/A', $this->url( $value ), $value );
		}
	}
}
