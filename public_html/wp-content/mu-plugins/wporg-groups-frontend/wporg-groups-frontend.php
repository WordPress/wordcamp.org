<?php
/**
 * Plugin Name: WordPress Groups Frontend
 * Description: Front-end management UI for WordPress Group sites on events.wordpress.org. Lets organizers create and edit GatherPress events without touching wp-admin, via a React modal that talks to a REST API.
 * Author:      WordPress.org Meta Team
 * License:     GPL-2.0-or-later
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend;

defined( 'WPINC' ) || die();

const VERSION = '0.2.0';

require_once __DIR__ . '/inc/capabilities.php';
require_once __DIR__ . '/inc/defaults.php';
require_once __DIR__ . '/inc/group-location.php';
require_once __DIR__ . '/inc/site-language.php';
require_once __DIR__ . '/inc/groups-directory.php';
require_once __DIR__ . '/inc/event-date-format.php';
require_once __DIR__ . '/inc/event-timezone.php';
require_once __DIR__ . '/inc/event-language.php';
require_once __DIR__ . '/inc/event-directions.php';
require_once __DIR__ . '/inc/event-resources.php';
require_once __DIR__ . '/inc/event-flyer.php';
require_once __DIR__ . '/inc/event-share.php';
require_once __DIR__ . '/inc/share-image.php';
require_once __DIR__ . '/inc/event-topics.php';
require_once __DIR__ . '/inc/event-hosts.php';
require_once __DIR__ . '/inc/event-speakers.php';
require_once __DIR__ . '/inc/rsvp-labels.php';
require_once __DIR__ . '/inc/rsvp-questions.php';
require_once __DIR__ . '/inc/rsvp-window.php';
require_once __DIR__ . '/inc/rsvp-confirmation.php';
require_once __DIR__ . '/inc/organizer-rsvp.php';
require_once __DIR__ . '/inc/rest.php';
require_once __DIR__ . '/inc/post-titles.php';
require_once __DIR__ . '/inc/export.php';
require_once __DIR__ . '/inc/modal.php';
require_once __DIR__ . '/inc/blocks.php';
require_once __DIR__ . '/inc/block-directives.php';
require_once __DIR__ . '/inc/event-email.php';
require_once __DIR__ . '/inc/my-events.php';
require_once __DIR__ . '/inc/attended-events.php';
require_once __DIR__ . '/inc/check-in.php';
require_once __DIR__ . '/inc/attendance-record.php';
require_once __DIR__ . '/inc/leave-cleanup.php';
require_once __DIR__ . '/inc/member-joined.php';
require_once __DIR__ . '/inc/member-bans.php';
require_once __DIR__ . '/inc/role-change-email.php';
require_once __DIR__ . '/inc/class-members-controller.php';
require_once __DIR__ . '/inc/class-ownership-transfer-controller.php';
require_once __DIR__ . '/inc/notifications.php';
require_once __DIR__ . '/inc/group-message.php';
require_once __DIR__ . '/inc/contact.php';
require_once __DIR__ . '/inc/contact-admin.php';
require_once __DIR__ . '/inc/sponsors.php';
require_once __DIR__ . '/inc/local-sponsors.php';
require_once __DIR__ . '/inc/upload-space.php';

/**
 * Bootstrap the plugin.
 *
 * Only loads when GatherPress is active on the current site — without
 * GatherPress there's no event post type and no work to do.
 */
function bootstrap(): void {
	// Sponsors are network-level data with no connection to events, and the
	// network root site where they're edited doesn't run GatherPress at all,
	// so this has to be registered before the guard below.
	Sponsors\bootstrap();

	// The Meetup import adds members from the network root site, which
	// doesn't run GatherPress either.
	Member_Joined\bootstrap();
	Member_Bans\bootstrap();

	// The list of groups is served from the network root, which may not run GatherPress.
	Groups_Directory\bootstrap();

	// Every group site's media library, in wp-admin too.
	Upload_Space\bootstrap();

	if ( ! class_exists( '\GatherPress\Core\Event\Event' ) ) {
		return;
	}

	Blocks\bootstrap();
	Block_Directives\bootstrap();
	REST\bootstrap();
	Local_Sponsors\bootstrap();
	Post_Titles\bootstrap();
	Export\bootstrap();
	RSVP_Questions\bootstrap();
	Member_Bans\bootstrap_rsvp_guards();
	Check_In\bootstrap();
	Event_Date_Format\bootstrap();
	Event_Language\bootstrap();
	Event_Directions\bootstrap();
	Event_Resources\bootstrap();
	Event_Flyer\bootstrap();
	Event_Share\bootstrap();
	Share_Image\bootstrap();
	Attended_Events\bootstrap();
	RSVP_Confirmation\bootstrap();
	Organizer_RSVP\bootstrap();
	Modal\bootstrap();
	Notifications\bootstrap();
	Event_Email\bootstrap();
	Group_Message\bootstrap();
	Contact\bootstrap();
	Role_Change_Email\bootstrap();
	Contact\Admin\bootstrap();

	add_action(
		'rest_api_init',
		function () {
			$controller = new Members\Members_Controller();
			$controller->register_routes();

			$ownership_transfer_controller = new Ownership_Transfer\Ownership_Transfer_Controller();
			$ownership_transfer_controller->register_routes();
		}
	);
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\bootstrap' );
