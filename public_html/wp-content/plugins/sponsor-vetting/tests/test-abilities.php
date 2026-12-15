<?php
/**
 * Tests for the abilities an agent vets sponsors with over MCP.
 *
 * @package WordCamp\Sponsor_Vetting
 */

declare( strict_types = 1 );

namespace WordCamp\Sponsor_Vetting\Tests;

use WordCamp\Tests\Database_TestCase;
use function WordCamp\Sponsor_Vetting\get_company_statuses;
use function WordCamp\Sponsor_Vetting\get_sponsorship_key;
use function WordCamp\Sponsor_Vetting\register_post_types;
use function WordCamp\Sponsor_Vetting\register_types;
use function WordCamp\Sponsor_Vetting\set_company_domains;
use const WordCamp\Sponsor_Vetting\COMPANY_POST_TYPE;
use const WordCamp\Sponsor_Vetting\SPONSORSHIP_POST_TYPE;

defined( 'WPINC' ) || die();

/**
 * Extends `Database_TestCase` for its camp sites, where the events' sponsors live.
 *
 * @group sponsor-vetting
 */
class Test_Abilities extends Database_TestCase {
	/**
	 * Registers the post types on Central, the only site where they're in REST.
	 */
	public function set_up(): void {
		parent::set_up();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		register_types();
		// Registered again, since an earlier test may have registered them from another site.
		register_post_types();
	}

	/**
	 * Clears the subroles and the REST server the abilities set up.
	 */
	public function tear_down(): void {
		unset( $GLOBALS['super_admins'] );

		$GLOBALS['wcorg_subroles'] = array();
		$GLOBALS['wp_rest_server'] = null;

		restore_current_blog();

		parent::tear_down();
	}

	/**
	 * Only sponsor vetters use the abilities: anyone else is refused before they ask anything.
	 *
	 * @dataProvider data_users
	 *
	 * @param string $subrole The user's subrole.
	 * @param string $code    The error's code, or an empty string if it runs.
	 */
	public function test_only_vetters_use_the_abilities( string $subrole, string $code ): void {
		$this->sign_in( $subrole );

		$result = wp_get_ability( 'sponsor-vetting/list-companies' )->execute();

		$this->assertSame( $code, is_wp_error( $result ) ? $result->get_error_code() : '' );
	}

	/**
	 * Only sponsor vetters who can also manage the network list invoices, matching the network sponsor invoices
	 * dashboard.
	 *
	 * @dataProvider data_invoice_users
	 *
	 * @param string $subrole       The user's subrole.
	 * @param bool   $network_admin Whether the user is a network admin.
	 * @param string $code          The error's code, or an empty string if it runs.
	 */
	public function test_only_network_admin_vetters_list_invoices( string $subrole, bool $network_admin, string $code ): void {
		$this->set_up_invoice_index();

		$this->sign_in( $subrole, $network_admin );

		$result = wp_get_ability( 'sponsor-vetting/list-invoices' )->execute();

		$this->assertSame( $code, is_wp_error( $result ) ? $result->get_error_code() : '' );
	}

	/**
	 * Who can list invoices.
	 *
	 * @return array[]
	 */
	public function data_invoice_users(): array {
		return array(
			'a network admin vetter'         => array( 'sponsor_vetter', true, '' ),
			'a vetter without network admin' => array( 'sponsor_vetter', false, 'ability_invalid_permissions' ),
			'a wrangler'                     => array( 'wordcamp_wrangler', false, 'ability_invalid_permissions' ),
		);
	}

	/**
	 * Who uses the abilities.
	 *
	 * @return array[]
	 */
	public function data_users(): array {
		return array(
			'a vetter'   => array( 'sponsor_vetter', '' ),
			'a wrangler' => array( 'wordcamp_wrangler', 'ability_invalid_permissions' ),
		);
	}

	/**
	 * An agent takes a new sponsorship from waiting for a company to approved: it creates the company, records its
	 * findings and contact, moves it through the queue to Compliant, which approves the sponsorship for the website
	 * vetted, and notes why. Each step lands where the vetting screen's would, under the agent's user.
	 */
	public function test_agent_vets_a_sponsor_start_to_finish(): void {
		$sponsorship_id = $this->create_camp_sponsorship( 'https://acme.test/' );
		// The event was told some other way, so approving sends it no email.
		update_post_meta( $sponsorship_id, '_sv_approval_notified', 1 );

		$this->sign_in( 'sponsor_vetter' );

		$company = $this->run_ability(
			'create-company',
			array(
				'name'        => 'Acme',
				'domains'     => array( 'acme.test' ),
				'sponsorship' => $sponsorship_id,
			)
		);
		$id      = $company['id'];

		$this->run_ability(
			'update-company',
			array(
				'id'                 => $id,
				'contact_email'      => 'Dana@Acme.test',
				'gpl_findings'       => '- Themes are **GPL**.',
				'trademark_findings' => '- No issues.',
			)
		);
		$this->run_ability(
			'set-company-status',
			array(
				'id'     => $id,
				'status' => 'sv-in-progress',
			)
		);
		$this->run_ability(
			'set-company-status',
			array(
				'id'     => $id,
				'status' => 'sv-compliant',
			)
		);
		$this->run_ability(
			'add-note',
			array(
				'id'   => $id,
				'note' => 'Checked the site.',
			)
		);

		$company = $this->run_ability( 'get-company', array( 'id' => $id ) );

		$this->assertSame(
			array(
				'name'         => 'Acme',
				'status'       => 'sv-compliant',
				'domains'      => array( 'acme.test' ),
				'email'        => 'dana@acme.test',
				'findings'     => array( '- Themes are **GPL**.', '- No issues.' ),
				'sponsorships' => array(
					array(
						'id'     => $sponsorship_id,
						'status' => 'svs-approved',
						'domain' => 'acme.test',
					),
				),
				'latest note'  => array(
					'by'   => wp_get_current_user()->display_name,
					'note' => 'Checked the site.',
				),
				// As the keys the abilities take, in any order: entries a second apart can share a time.
				'statuses'     => array( 'sv-compliant', 'sv-in-progress', 'sv-needs-vetting' ),
			),
			array(
				'name'         => $company['name'],
				'status'       => $company['status'],
				'domains'      => $company['domains'],
				'email'        => $company['contact']['email'],
				'findings'     => array( $company['gpl_findings'], $company['trademark_findings'] ),
				'sponsorships' => array_map( static fn( array $sponsorship ): array => array_intersect_key( $sponsorship, array_flip( array( 'id', 'status', 'domain' ) ) ), $company['sponsorships'] ),
				'latest note'  => array_intersect_key( $company['log'][0], array_flip( array( 'by', 'note' ) ) ),
				'statuses'     => $this->get_logged_statuses( $company['log'] ),
			)
		);
	}

	/**
	 * Details an agent gets wrong are refused, rather than cleaned away to nothing, which would delete the ones the
	 * company has.
	 *
	 * @dataProvider data_bad_details
	 *
	 * @param array  $input The details.
	 * @param string $code  The error's code.
	 */
	public function test_bad_details_are_refused_and_kept( array $input, string $code ): void {
		$company_id = self::factory()->post->create(
			array(
				'post_type'   => COMPANY_POST_TYPE,
				'post_status' => 'sv-in-progress',
				'meta_input'  => array( '_sv_contact_email' => 'dana@acme.test' ),
			)
		);

		set_company_domains( $company_id, array( 'acme.test' ) );

		$this->sign_in( 'sponsor_vetter' );

		$result  = wp_get_ability( 'sponsor-vetting/update-company' )->execute( array( 'id' => $company_id ) + $input );
		$company = $this->run_ability( 'get-company', array( 'id' => $company_id ) );

		$this->assertSame(
			array( $code, 'dana@acme.test', array( 'acme.test' ) ),
			array( is_wp_error( $result ) ? $result->get_error_code() : '', $company['contact']['email'], $company['domains'] )
		);
	}

	/**
	 * Details that would be cleaned away.
	 *
	 * @return array[]
	 */
	public function data_bad_details(): array {
		return array(
			'an email that isn’t an address' => array( array( 'contact_email' => 'dana at acme' ), 'sv_invalid_email' ),
			'a domain that isn’t a website'  => array( array( 'domains' => array( 'acme.test', 'acme' ) ), 'sv_invalid_domain' ),
		);
	}

	/**
	 * A company made for a sponsorship that can't be linked is taken back, so it doesn't sit in the queue and a
	 * retry doesn't add another.
	 */
	public function test_a_failed_link_leaves_no_company(): void {
		$company_id     = self::factory()->post->create(
			array(
				'post_type'   => COMPANY_POST_TYPE,
				'post_status' => 'sv-compliant',
			)
		);
		$sponsorship_id = $this->create_camp_sponsorship( 'https://acme.test/' );

		wp_update_post(
			array(
				'ID'          => $sponsorship_id,
				'post_parent' => $company_id,
				'post_status' => 'svs-approved',
			)
		);

		$this->sign_in( 'sponsor_vetter' );

		$result = wp_get_ability( 'sponsor-vetting/create-company' )->execute(
			array(
				'name'        => 'Acme Again',
				'sponsorship' => $sponsorship_id,
			)
		);

		$left = get_posts(
			array(
				'post_type'   => COMPANY_POST_TYPE,
				// Not `any`: it leaves out statuses excluded from search, which all of these are.
				'post_status' => array_keys( get_company_statuses() ),
				'title'       => 'Acme Again',
				'fields'      => 'ids',
			)
		);

		$this->assertSame( array( 'sv_approved', array() ), array( is_wp_error( $result ) ? $result->get_error_code() : '', $left ) );
	}

	/**
	 * A change the workflow refuses reaches the agent as an error, and leaves the record as it was, rather than
	 * looking like it worked.
	 *
	 * @dataProvider data_refusals
	 *
	 * @param string $ability The ability, after `sponsor-vetting/`.
	 * @param array  $input   Its input, without the ID, which is the company's or the sponsorship's.
	 * @param string $code    The error's code.
	 */
	public function test_refusals_reach_the_agent( string $ability, array $input, string $code ): void {
		$company_id     = self::factory()->post->create(
			array(
				'post_type'   => COMPANY_POST_TYPE,
				'post_status' => 'sv-not-eligible',
			)
		);
		$sponsorship_id = $this->create_camp_sponsorship( 'https://acme.test/' );

		wp_update_post(
			array(
				'ID'          => $sponsorship_id,
				'post_parent' => $company_id,
			)
		);

		$this->sign_in( 'sponsor_vetter' );

		$id     = str_contains( $ability, 'company' ) ? $company_id : $sponsorship_id;
		$result = wp_get_ability( 'sponsor-vetting/' . $ability )->execute( array( 'id' => $id ) + $input );

		$this->assertSame(
			array( $code, 'sv-not-eligible', 'svs-pending' ),
			array( is_wp_error( $result ) ? $result->get_error_code() : '', get_post_status( $company_id ), get_post_status( $sponsorship_id ) )
		);
	}

	/**
	 * Changes the workflow refuses.
	 *
	 * @return array[]
	 */
	public function data_refusals(): array {
		return array(
			'a status the company can’t move to'         => array( 'set-company-status', array( 'status' => 'sv-compliant' ), 'sv_status_not_allowed' ),
			'an approval without the website checked'    => array( 'set-sponsorship-status', array( 'status' => 'svs-approved' ), 'sv_domain_required' ),
			'an approval for another website than checked' => array(
				'set-sponsorship-status',
				array(
					'status' => 'svs-approved',
					'domain' => 'other.test',
				),
				'sv_website_changed_since_shown',
			),
			'a note that’s only markup'                  => array( 'add-note', array( 'note' => '<b></b>' ), 'sv_empty_note' ),
		);
	}

	/**
	 * The lists find what an agent works through: the companies still being vetted, a company by its website, and
	 * the sponsorships waiting for a company.
	 *
	 * @dataProvider data_lists
	 *
	 * @param string $ability The ability, after `sponsor-vetting/`.
	 * @param array  $input   Its input.
	 * @param string $key     Where the output lists the records.
	 * @param array  $names   The records listed, by name.
	 */
	public function test_lists_find_the_work( string $ability, array $input, string $key, array $names ): void {
		$companies = array(
			'Acme'   => 'sv-needs-vetting',
			'Nova'   => 'sv-in-progress',
			'Zenith' => 'sv-compliant',
		);

		foreach ( $companies as $name => $status ) {
			$companies[ $name ] = self::factory()->post->create(
				array(
					'post_type'   => COMPANY_POST_TYPE,
					'post_status' => $status,
					'post_title'  => $name,
				)
			);
		}

		set_company_domains( $companies['Zenith'], array( 'zenith.test' ) );

		$sponsorships = array(
			'Waiting' => 0,
			'Linked'  => $companies['Acme'],
		);

		foreach ( $sponsorships as $name => $company_id ) {
			self::factory()->post->create(
				array(
					'post_type'   => SPONSORSHIP_POST_TYPE,
					'post_status' => 'svs-pending',
					'post_title'  => $name,
					'post_parent' => $company_id,
					'meta_input'  => array( '_sv_blog_id' => self::$year_dot_2018_site_id ),
				)
			);
		}

		$this->sign_in( 'sponsor_vetter' );

		$listed = wp_list_pluck( $this->run_ability( $ability, $input )[ $key ], 'name' );
		sort( $listed );

		$this->assertSame( $names, $listed );
	}

	/**
	 * What an agent lists, and what it finds.
	 *
	 * @return array[]
	 */
	public function data_lists(): array {
		return array(
			'the companies still being vetted'          => array( 'list-companies', array(), 'companies', array( 'Acme', 'Nova' ) ),
			'a company by its website'                  => array( 'list-companies', array( 'domain' => 'https://www.zenith.test/about' ), 'companies', array( 'Zenith' ) ),
			'the sponsorships waiting for a company'    => array( 'list-sponsorships', array( 'company' => 0 ), 'sponsorships', array( 'Waiting' ) ),
		);
	}

	/**
	 * The invoice list reads the network index the dashboard reads, with each invoice's vetting as the dashboard
	 * words it, and pages through it oldest modified first.
	 */
	public function test_list_invoices_shows_vetting_and_pages(): void {
		$this->set_up_invoice_index();

		$blog_id = self::$year_dot_2018_site_id;

		$not_requested_sponsor = $this->create_camp_sponsor( $blog_id, 'https://acme.test/' );
		$not_requested         = $this->create_index_invoice( $blog_id, $not_requested_sponsor, '2026-01-01 00:00:00' );

		$pending_sponsor = $this->create_camp_sponsor( $blog_id, 'https://globex.test/' );
		$pending         = $this->create_index_invoice( $blog_id, $pending_sponsor, '2026-01-02 00:00:00' );
		$pending_reached = $this->create_invoice_sponsorship( $blog_id, $pending_sponsor, 'svs-pending', 0 );

		$approved_sponsor = $this->create_camp_sponsor( $blog_id, 'https://zenith.test/' );
		$approved         = $this->create_index_invoice( $blog_id, $approved_sponsor, '2026-01-03 00:00:00' );
		$company_id       = self::factory()->post->create(
			array(
				'post_type'   => COMPANY_POST_TYPE,
				'post_status' => 'sv-compliant',
			)
		);
		$approved_reached = $this->create_invoice_sponsorship( $blog_id, $approved_sponsor, 'svs-approved', $company_id );

		$this->sign_in( 'sponsor_vetter', true );

		$listed = $this->run_ability( 'list-invoices', array() );
		$by_id  = array_column( $listed['invoices'], null, 'invoice_id' );

		$this->assertSame(
			array(
				3,
				1,
				array(
					array( 'Not requested', 0, 0 ),
					array( 'Pending (no company linked yet)', $pending_reached, 0 ),
					array( 'Approved', $approved_reached, $company_id ),
				),
				array( 'Acme Inc.', 'acme.test', 'https://acme.test/', '2500.00', 'USD', 'wcbsi_submitted', array( 'name', 'date', 'end' ) ),
			),
			array(
				$listed['total'],
				$listed['total_pages'],
				array_map(
					static fn( int $invoice_id ): array => array( $by_id[ $invoice_id ]['vetting'], $by_id[ $invoice_id ]['sponsorship_id'], $by_id[ $invoice_id ]['company_id'] ),
					array( $not_requested, $pending, $approved )
				),
				array(
					$by_id[ $not_requested ]['sponsor_name'],
					$by_id[ $not_requested ]['sponsor_domain'],
					$by_id[ $not_requested ]['sponsor_website'],
					$by_id[ $not_requested ]['amount'],
					$by_id[ $not_requested ]['currency'],
					$by_id[ $not_requested ]['status'],
					array_keys( $by_id[ $not_requested ]['event'] ),
				),
			)
		);

		$page = $this->run_ability(
			'list-invoices',
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		);

		$this->assertSame(
			array( 3, 2, array( $approved ) ),
			array( $page['total'], $page['total_pages'], wp_list_pluck( $page['invoices'], 'invoice_id' ) )
		);

		$none = $this->run_ability( 'list-invoices', array( 'status' => array( 'wcbsi_paid' ) ) );

		$this->assertSame(
			array( array(), 0, 0 ),
			array( $none['invoices'], $none['total'], $none['total_pages'] )
		);
	}

	/**
	 * Lists the statuses a record's log says it changed to, in order of their keys.
	 *
	 * @param array[] $log The log.
	 * @return string[]
	 */
	private function get_logged_statuses( array $log ): array {
		$statuses = array_values( wp_list_pluck( array_filter( $log, static fn( array $entry ): bool => isset( $entry['to'] ) ), 'to' ) );
		sort( $statuses );

		return $statuses;
	}

	/**
	 * Runs an ability, failing the test if it returns an error.
	 *
	 * @param string $ability The ability, after `sponsor-vetting/`.
	 * @param array  $input   Its input.
	 * @return array Its output.
	 */
	private function run_ability( string $ability, array $input ): array {
		$result = wp_get_ability( 'sponsor-vetting/' . $ability )->execute( $input );

		$this->assertNotWPError( $result );

		return $result;
	}

	/**
	 * Signs in a new user with a subrole, and starts the REST API, as an MCP request has before any ability runs.
	 *
	 * The MCP adapter starts with it, and registers its own abilities only if that's before the first ability is
	 * looked up.
	 *
	 * @param string $subrole       The subrole.
	 * @param bool   $network_admin Whether to also grant network admin (`manage_network`).
	 */
	private function sign_in( string $subrole, bool $network_admin = false ): void {
		$user_id                   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$GLOBALS['wcorg_subroles'] = array( $user_id => array( $subrole ) );
		$GLOBALS['wp_rest_server'] = null;

		if ( $network_admin ) {
			// Set directly rather than through `site_admins`, which other tests in this suite can leave unusable.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- unset in tear_down().
			$GLOBALS['super_admins'] = array( get_userdata( $user_id )->user_login );
		}

		wp_set_current_user( $user_id );
		rest_get_server();
	}

	/**
	 * Creates a pending sponsorship, without a company, for a camp's sponsor with a website.
	 *
	 * @param string $website The website the camp entered.
	 * @return int The sponsorship.
	 */
	private function create_camp_sponsorship( string $website ): int {
		switch_to_blog( self::$year_dot_2018_site_id );
		$sponsor_id = self::factory()->post->create(
			array(
				'post_type'  => 'wcb_sponsor',
				'meta_input' => array( '_wcpt_sponsor_website' => $website ),
			)
		);
		restore_current_blog();

		return self::factory()->post->create(
			array(
				'post_type'   => SPONSORSHIP_POST_TYPE,
				'post_status' => 'svs-pending',
				'meta_input'  => array(
					'_sv_blog_id'    => self::$year_dot_2018_site_id,
					'_sv_sponsor_id' => $sponsor_id,
				),
			)
		);
	}

	/**
	 * Creates the network invoice index the dashboard reads, empty, as its upgrade does.
	 */
	private function set_up_invoice_index(): void {
		global $wpdb;

		$table   = $this->get_invoice_index_table();
		$charset = $wpdb->get_charset_collate();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The test index table, named by $wpdb.
		$created = $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
			blog_id        int( 11 )        unsigned NOT NULL default '0',
			invoice_id     int( 11 )        unsigned NOT NULL default '0',
			qbo_invoice_id int( 11 )        unsigned NOT NULL default '0',
			invoice_title  varchar( 75 )             NOT NULL default '',
			status         varchar( 30 )             NOT NULL default '',
			vetting_status varchar( 30 )             NOT NULL default '',
			sponsor_id     int( 11 )        unsigned NOT NULL default '0',
			wordcamp_name  varchar( 75 )             NOT NULL default '',
			sponsor_name   varchar( 75 )             NOT NULL default '',
			description    varchar( 75 )             NOT NULL default '',
			currency       varchar( 3  )             NOT NULL default '',
			due_date       int( 11 )        unsigned NOT NULL default '0',
			amount         numeric( 10, 2 ) unsigned NOT NULL default '0',
			last_modified  datetime                  NOT NULL default '0000-00-00 00:00:00',
			PRIMARY KEY (blog_id, invoice_id),
			KEY status (status),
			KEY last_modified (last_modified)
		) {$charset}" );

		$this->assertNotFalse( $created );

		$deleted = $wpdb->query( "DELETE FROM {$table}" );
		// phpcs:enable

		$this->assertNotFalse( $deleted );
	}

	/**
	 * The network invoice index's name, as the dashboard names it.
	 *
	 * @return string
	 */
	private function get_invoice_index_table(): string {
		global $wpdb;

		return $wpdb->get_blog_prefix( 0 ) . 'wcbd_sponsor_invoice_index';
	}

	/**
	 * Creates a camp sponsor with a website.
	 *
	 * @param int    $blog_id The camp site.
	 * @param string $website The sponsor's website.
	 * @return int The sponsor.
	 */
	private function create_camp_sponsor( int $blog_id, string $website ): int {
		switch_to_blog( $blog_id );

		$sponsor_id = self::factory()->post->create(
			array(
				'post_type'  => 'wcb_sponsor',
				'meta_input' => array(
					'_wcpt_sponsor_company_name' => 'Acme Inc.',
					'_wcpt_sponsor_website'      => $website,
				),
			)
		);

		restore_current_blog();

		return $sponsor_id;
	}

	/**
	 * Creates a submitted invoice for a camp sponsor, and its row in the network index.
	 *
	 * @param int    $blog_id       The camp site.
	 * @param int    $sponsor_id    The camp's sponsor.
	 * @param string $last_modified When the index row was last modified.
	 * @return int The invoice.
	 */
	private function create_index_invoice( int $blog_id, int $sponsor_id, string $last_modified ): int {
		switch_to_blog( $blog_id );

		$invoice_id = self::factory()->post->create(
			array(
				'post_type'   => 'wcb_sponsor_invoice',
				'post_status' => 'draft',
				'meta_input'  => array( '_wcbsi_sponsor_id' => $sponsor_id ),
			)
		);

		restore_current_blog();

		global $wpdb;

		$row = array(
			'blog_id'        => $blog_id,
			'invoice_id'     => $invoice_id,
			'qbo_invoice_id' => 0,
			'invoice_title'  => 'Acme invoice',
			'status'         => 'wcbsi_submitted',
			'vetting_status' => '',
			'sponsor_id'     => $sponsor_id,
			'wordcamp_name'  => 'WordCamp Seattle',
			'sponsor_name'   => 'Acme Inc.',
			'description'    => 'Gold sponsor',
			'currency'       => 'USD',
			'due_date'       => 0,
			'amount'         => '2500.00',
			'last_modified'  => $last_modified,
		);

		$this->assertNotFalse(
			$wpdb->replace(
				$this->get_invoice_index_table(),
				$row,
				array( '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%f', '%s' )
			)
		);

		return $invoice_id;
	}

	/**
	 * Creates a sponsorship for a camp sponsor, as intake does. Runs on Central.
	 *
	 * @param int    $blog_id    The camp site.
	 * @param int    $sponsor_id The camp's sponsor.
	 * @param string $status  The sponsorship's status.
	 * @param int    $company_id The company it's linked to, or 0 for none.
	 * @return int The sponsorship.
	 */
	private function create_invoice_sponsorship( int $blog_id, int $sponsor_id, string $status, int $company_id ): int {
		$sponsorship_id = self::factory()->post->create(
			array(
				'post_type'   => SPONSORSHIP_POST_TYPE,
				'post_status' => 'svs-pending',
				'post_parent' => $company_id,
				'meta_input'  => array(
					'_sv_blog_id'    => $blog_id,
					'_sv_sponsor_id' => $sponsor_id,
					'_sv_key'        => get_sponsorship_key( $blog_id, $sponsor_id ),
				),
			)
		);

		// Creating one already approved is put back to pending, so approve it the way the other tests do.
		if ( 'svs-pending' !== $status ) {
			wp_update_post(
				array(
					'ID'          => $sponsorship_id,
					'post_status' => $status,
				)
			);
		}

		return $sponsorship_id;
	}
}
