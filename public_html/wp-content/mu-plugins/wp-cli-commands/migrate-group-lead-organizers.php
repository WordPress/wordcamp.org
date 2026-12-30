<?php

defined( 'WP_CLI' ) || die();

require_once __DIR__ . '/group-lead-organizers-migration.php';

use function WordCamp\Groups\Lead_Organizer\Migration\migrate_site;

/**
 * WordCamp.org: Move group organizers off `administrator` (#2651).
 */
class WordCamp_CLI_Group_Lead_Organizers extends WP_CLI_Command {
	/**
	 * Give each group one lead organizer and make its other organizer administrators editors.
	 *
	 * The lead is the organizer administrator with the oldest account, unless
	 * `--lead` names someone else. Super admins and the support account keep
	 * `administrator`. Groups that already have a lead are skipped, so it's
	 * safe to run again.
	 *
	 * Run it on the Groups root site for every group, or on one group's URL.
	 *
	 * ## OPTIONS
	 *
	 * [--lead=<login>]
	 * : The lead for the one group given with --url.
	 *
	 * [--dry-run]
	 * : Report the changes without making them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wc-group-leads migrate --url=events.wordpress.org/group/ --dry-run
	 *     wp wc-group-leads migrate --url=events.wordpress.org/group/narnia/ --lead=jane
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function migrate( $args, $assoc_args ) {
		if ( ! function_exists( 'WordCamp\Groups\Lead_Organizer\get_lead_id' ) ) {
			WP_CLI::error( 'Run this on the Groups network, e.g. with --url=events.wordpress.org/group/.' );
		}

		$dry_run  = ! empty( $assoc_args['dry-run'] );
		$is_root  = GROUPS_ROOT_BLOG_ID === get_current_blog_id();
		$lead_id  = 0;
		$site_ids = array( get_current_blog_id() );

		if ( isset( $assoc_args['lead'] ) ) {
			$lead = get_user_by( 'login', $assoc_args['lead'] );

			if ( $is_root || ! $lead ) {
				WP_CLI::error( '--lead needs an existing login and one group given with --url.' );
			}

			$lead_id = $lead->ID;
		}

		if ( $is_root ) {
			$site_ids = wp_list_pluck( WordCamp\Groups\Archive\get_group_sites( true ), 'blog_id' );
		}

		$rows = array();

		foreach ( $site_ids as $site_id ) {
			$result  = migrate_site( (int) $site_id, $lead_id, $dry_run );
			$demoted = array_map( array( $this, 'login' ), $result['demoted'] );
			$note    = $result['skipped'];

			if ( ! $note && ! $lead_id && $demoted ) {
				$note = sprintf( 'oldest of %d organizer administrators', count( $demoted ) + 1 );
			}

			$rows[] = array(
				'site'    => get_home_url( $site_id, '/' ),
				'lead'    => $result['lead'] ? $this->login( $result['lead'] ) : '',
				'demoted' => implode( ', ', $demoted ),
				'note'    => $note,
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'site', 'lead', 'demoted', 'note' ) );
		WP_CLI::success( $dry_run ? 'Dry run, nothing changed.' : 'Done.' );
	}

	/**
	 * A user's login, for the report.
	 *
	 * @param int $user_id User ID.
	 */
	protected function login( $user_id ) {
		$user = get_userdata( $user_id );

		return $user ? $user->user_login : "#$user_id";
	}
}
