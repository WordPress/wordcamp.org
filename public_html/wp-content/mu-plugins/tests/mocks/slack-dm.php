<?php

defined( 'WPINC' ) || die();

/**
 * Stand-in for the function that sends Slack messages, which only exists in production.
 *
 * @param string $message
 * @param string $recipient
 */
function slack_dm( $message, $recipient ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
	WordCamp\Tests\Test_QuickBooks_Connection_Check::$slack_messages[] = $message;
}
