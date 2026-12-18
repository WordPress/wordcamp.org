<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;
use WP_REST_Response;
use WordCamp\Groups\Frontend\Local_Sponsors;
use WordCamp\Groups\Frontend\Sponsors;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * A group's own sponsors, set on the settings screen's Sponsors tab (#2659).
 *
 * Who may use the route is covered by the authorization matrix in
 * `test-rest-authorization.php`.
 *
 * @group groups
 */
class Test_Groups_Local_Sponsors extends Groups_TestCase {

	/**
	 * Act as an organizer, who may change this group's settings.
	 */
	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Sponsors\flush_cache();
	}

	/**
	 * Remove what a test set.
	 */
	protected function tearDown(): void {
		delete_option( Local_Sponsors\OPTION );
		Sponsors\flush_cache();

		parent::tearDown();
	}

	/**
	 * An image in the media library.
	 *
	 * @param string $file File name.
	 */
	private function create_image( string $file = 'venue-logo.png' ): int {
		$image_id = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/png',
			)
		);

		wp_update_attachment_metadata(
			$image_id,
			array(
				'width'  => 400,
				'height' => 200,
				'file'   => $file,
			)
		);

		return $image_id;
	}

	/**
	 * Save the list through the REST API, so the argument schema applies.
	 *
	 * @param array $sponsors Sponsors to send.
	 */
	private function save( array $sponsors ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/local-sponsors' );
		$request->set_body_params( array( 'sponsors' => $sponsors ) );

		return rest_do_request( $request );
	}

	/**
	 * Read the list through the REST API.
	 */
	private function read(): array {
		return rest_do_request( new WP_REST_Request( 'GET', '/wporg-groups/v1/local-sponsors' ) )->get_data();
	}

	/**
	 * A global sponsor on the store site, as `test-sponsors.php` creates them.
	 *
	 * @param string $name Sponsor name.
	 */
	private function create_global_sponsor( string $name ): void {
		$group_id = get_current_blog_id();

		switch_to_blog( self::$events_root_site_id );
		self::factory()->post->create(
			array(
				'post_type'   => Sponsors\POST_TYPE,
				'post_title'  => $name,
				'post_status' => 'publish',
			)
		);
		restore_current_blog();

		$this->assertSame( $group_id, get_current_blog_id() );
		Sponsors\flush_cache();
	}

	/**
	 * The list is saved in order, with every field, and read back the same way.
	 */
	public function test_saves_and_reads_the_list_in_order() {
		$logo     = $this->create_image();
		$response = $this->save(
			array(
				array(
					'name'        => 'Greenfield Community College',
					'url'         => 'https://gcc.example.org/',
					'description' => 'Venue sponsor',
					'logo'        => $logo,
				),
				array( 'name' => 'Pizza Place' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );

		$sponsors = $this->read()['sponsors'];

		$this->assertSame( array( 'Greenfield Community College', 'Pizza Place' ), wp_list_pluck( $sponsors, 'name' ) );
		$this->assertSame( 'https://gcc.example.org/', $sponsors[0]['url'] );
		$this->assertSame( 'Venue sponsor', $sponsors[0]['description'] );
		$this->assertSame( $logo, $sponsors[0]['logo'] );
		$this->assertStringContainsString( 'venue-logo.png', $sponsors[0]['logoUrl'] );
		$this->assertSame( '', $sponsors[1]['url'] );
		$this->assertSame( 0, $sponsors[1]['logo'] );
	}

	/**
	 * An empty list removes every sponsor.
	 */
	public function test_an_empty_list_removes_every_sponsor() {
		$this->save( array( array( 'name' => 'Pizza Place' ) ) );

		$response = $this->save( array() );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $this->read()['sponsors'] );
		$this->assertFalse( get_option( Local_Sponsors\OPTION ) );
	}

	/**
	 * A sponsor without a name can't be shown, so the save fails and says which one.
	 */
	public function test_a_sponsor_needs_a_name() {
		$this->save( array( array( 'name' => 'Pizza Place' ) ) );

		$response = $this->save(
			array(
				array( 'name' => 'Venue' ),
				array(
					'name' => '   ',
					'url'  => 'https://example.org/',
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_sponsor_name_required', $response->get_data()['code'] );
		$this->assertSame( 1, $response->get_data()['data']['index'] );
		// Nothing was saved.
		$this->assertSame( array( 'Pizza Place' ), wp_list_pluck( $this->read()['sponsors'], 'name' ) );
	}

	/**
	 * A link that isn't a web address fails the save rather than being dropped.
	 *
	 * @dataProvider data_unusable_urls
	 *
	 * @param string $url The link sent.
	 */
	public function test_an_unusable_link_is_refused( string $url ) {
		$response = $this->save(
			array(
				array(
					'name' => 'Venue',
					'url'  => $url,
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_invalid_sponsor_url', $response->get_data()['code'] );
		$this->assertFalse( get_option( Local_Sponsors\OPTION ) );
	}

	/**
	 * Links `sanitize_url()` can't use.
	 */
	public function data_unusable_urls(): array {
		return array(
			'javascript' => array( 'javascript:alert(1)' ),
			'data'       => array( 'data:text/html,hi' ),
			'mailto'     => array( 'mailto:someone@example.org' ),
			'typo'       => array( 'htps//example.org' ),
			'no host'    => array( 'https://' ),
			'one word'   => array( 'greenfield' ),
		);
	}

	/**
	 * An address typed without its scheme is kept, as a link.
	 */
	public function test_an_address_without_a_scheme_is_kept() {
		$response = $this->save(
			array(
				array(
					'name' => 'Venue',
					'url'  => 'gcc.example.org/about',
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'http://gcc.example.org/about', $this->read()['sponsors'][0]['url'] );
	}

	/**
	 * Only images from the media library can be a logo.
	 */
	public function test_the_logo_must_be_an_image() {
		$not_an_image = self::factory()->attachment->create_object(
			array(
				'file'           => 'flyer.pdf',
				'post_mime_type' => 'application/pdf',
			)
		);

		foreach ( array( $not_an_image, self::factory()->post->create(), PHP_INT_MAX ) as $logo ) {
			$response = $this->save(
				array(
					array(
						'name' => 'Venue',
						'logo' => $logo,
					),
				)
			);

			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'wporg_groups_invalid_sponsor_logo', $response->get_data()['code'] );
		}
	}

	/**
	 * Text fields are stored as plain text, within their length limits.
	 */
	public function test_text_is_cleaned_and_capped() {
		$response = $this->save(
			array(
				array(
					'name'        => '<b>Venue</b> ' . str_repeat( 'a', 200 ),
					'description' => '<script>alert(1)</script>Thanks ' . str_repeat( 'b', 200 ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );

		$sponsor = $this->read()['sponsors'][0];

		$this->assertStringStartsWith( 'Venue a', $sponsor['name'] );
		$this->assertSame( Local_Sponsors\MAX_NAME_LENGTH, mb_strlen( $sponsor['name'] ) );
		$this->assertStringStartsWith( 'Thanks b', $sponsor['description'] );
		$this->assertSame( Local_Sponsors\MAX_DESCRIPTION_LENGTH, mb_strlen( $sponsor['description'] ) );
	}

	/**
	 * A group can't list more than the cap.
	 */
	public function test_the_list_is_capped() {
		$sponsors = array_fill( 0, Local_Sponsors\MAX_SPONSORS + 1, array( 'name' => 'Venue' ) );

		$response = $this->save( $sponsors );

		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_option( Local_Sponsors\OPTION ) );

		$response = $this->save( array_slice( $sponsors, 1 ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A logo deleted from the media library counts as none.
	 */
	public function test_a_deleted_logo_counts_as_none() {
		$logo = $this->create_image();
		$this->save(
			array(
				array(
					'name' => 'Venue',
					'logo' => $logo,
				),
			)
		);

		wp_delete_attachment( $logo, true );

		$this->assertSame( 0, $this->read()['sponsors'][0]['logo'] );
		$this->assertSame( '', Local_Sponsors\get_sponsors()[0]['logo'] );
	}

	/**
	 * The block shows the group's own sponsors ahead of the global ones,
	 * so the "Show all" limit doesn't hide a venue sponsor.
	 */
	public function test_block_renders_local_sponsors_first() {
		$this->create_global_sponsor( 'Global Sponsor' );
		$this->save(
			array(
				array(
					'name'        => 'Greenfield Community College',
					'url'         => 'https://gcc.example.org/',
					'description' => 'Venue sponsor',
				),
			)
		);

		$output = do_blocks( '<!-- wp:wporg/sponsors {"limit":1} /-->' );

		$local  = strpos( $output, 'Greenfield Community College' );
		$global = strpos( $output, 'Global Sponsor' );

		$this->assertNotFalse( $local );
		$this->assertNotFalse( $global );
		$this->assertLessThan( $global, $local );
		$this->assertStringContainsString( 'href="https://gcc.example.org/"', $output );
		$this->assertStringContainsString( 'Venue sponsor', $output );

		// Past the limit of 1, so the global one starts hidden.
		$global_item = substr( $output, strrpos( substr( $output, 0, $global ), '<li' ), $global );
		$local_item  = substr( $output, strrpos( substr( $output, 0, $local ), '<li' ), $local );

		$this->assertStringContainsString( 'hidden', strstr( $global_item, '>', true ) );
		$this->assertStringNotContainsString( 'hidden', strstr( $local_item, '>', true ) );
	}

	/**
	 * A group with only its own sponsors still gets the block.
	 */
	public function test_block_renders_local_sponsors_without_global_ones() {
		$this->save( array( array( 'name' => 'Pizza Place' ) ) );

		$output = do_blocks( '<!-- wp:wporg/sponsors /-->' );

		$this->assertStringContainsString( 'Pizza Place', $output );
	}

	/**
	 * With no sponsors of either kind, the block still renders nothing.
	 */
	public function test_block_renders_nothing_without_any_sponsors() {
		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/sponsors /-->' ) ) );
	}

	/**
	 * Local sponsors stay on their own group.
	 */
	public function test_local_sponsors_are_not_shown_on_other_groups() {
		$this->save( array( array( 'name' => 'Pizza Place' ) ) );

		$other_group = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/testing-local-sponsors/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		switch_to_blog( $other_group );
		$output = do_blocks( '<!-- wp:wporg/sponsors /-->' );
		restore_current_blog();

		wp_delete_site( $other_group );

		$this->assertStringNotContainsString( 'Pizza Place', $output );
	}

	/**
	 * A stored list that isn't the expected shape is ignored, not fatal.
	 */
	public function test_malformed_stored_list_is_ignored() {
		update_option( Local_Sponsors\OPTION, array( 'junk', array( 'url' => 'https://example.org/' ), array( 'name' => 'Venue' ) ) );

		$this->assertSame( array( 'Venue' ), wp_list_pluck( Local_Sponsors\get_sponsors(), 'name' ) );

		update_option( Local_Sponsors\OPTION, 'junk' );

		$this->assertSame( array(), Local_Sponsors\get_sponsors() );
	}
}
