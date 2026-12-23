<?php
/**
 * Stands in for the Akismet plugin, which isn't installed for these tests.
 */

/**
 * Flags Akismet's own test phrase.
 */
class Akismet {

	/**
	 * Check a message.
	 */
	public static function comment_check( array $data ): object {
		return (object) array( 'is_spam' => str_contains( $data['comment_content'], 'akismet-guaranteed-spam' ) );
	}
}
