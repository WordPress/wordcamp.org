<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Plugin;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Event_Hosts\set_event_hosts;
use function WordCamp\Groups\Frontend\Event_Photos\get_photos_to_show;
use function WordCamp\Groups\Frontend\Event_Photos\strip_with_gd;
use function WordCamp\Groups\Frontend\Event_Photos\strip_with_imagick;

use const WordCamp\Groups\Frontend\Event_Photos\DATE_META_KEY;
use const WordCamp\Groups\Frontend\Event_Photos\MAX_FILE_SIZE;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 *
 * Covers uploading, showing and removing the photos of a past event (#2469).
 */
class Test_Groups_Event_Photos extends Groups_TestCase {

	/**
	 * Temporary files to remove.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * A published event that ended last week, authored by an organizer.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * The organizer.
	 *
	 * @var int
	 */
	private $editor_id;

	/**
	 * Creates the organizer and the past event.
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/file.php';

		delete_site_option( 'upload_space_check_disabled' );

		// The network's defaults are far smaller than the limits under test.
		update_site_option( 'fileupload_maxk', 20 * KB_IN_BYTES );
		update_site_option( 'upload_filetypes', 'jpg jpeg png webp' );

		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->event_id  = self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $this->editor_id,
			)
		);
		$this->set_start( $this->event_id, '-7 days' );

		// Tests reach the group site with `switch_to_blog()`, where core's
		// upload path is relative and can't be written to. A real request
		// runs on the group's own site.
		add_filter( 'upload_dir', array( $this, 'use_temp_upload_dir' ) );
	}

	/**
	 * Save uploads under the system's temporary folder.
	 *
	 * @param array $uploads From `wp_upload_dir()`.
	 * @return array
	 */
	public function use_temp_upload_dir( array $uploads ): array {
		$basedir = get_temp_dir() . 'event-photo-uploads';

		return array_merge(
			$uploads,
			array(
				'basedir' => $basedir,
				'path'    => $basedir . $uploads['subdir'],
				'error'   => false,
			)
		);
	}

	/**
	 * Removes the temporary files and uploads.
	 */
	protected function tearDown(): void {
		array_map( 'wp_delete_file', array_filter( $this->files, 'file_exists' ) );
		$this->remove_added_uploads();

		parent::tearDown();
	}

	/**
	 * Give an event a two-hour slot.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $start    Start, relative to now.
	 */
	private function set_start( int $event_id, string $start ): void {
		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:00', strtotime( $start ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:00', strtotime( "{$start} +2 hours" ) ),
				'timezone'       => 'UTC',
			)
		);
	}

	/**
	 * A 40x20 JPEG carrying an EXIF block: orientation 6 and a GPS directory.
	 */
	private function jpeg_with_gps(): string {
		$path = wp_tempnam( 'photo.jpg' );
		imagejpeg( imagecreatetruecolor( 40, 20 ), $path );

		// Big-endian TIFF: IFD0 holds Orientation and the GPS IFD pointer.
		$tiff = 'MM' . pack( 'nN', 42, 8 )
			. pack( 'n', 2 )
			. pack( 'nnNnn', 0x0112, 3, 1, 6, 0 )
			. pack( 'nnNN', 0x8825, 4, 1, 38 )
			. pack( 'N', 0 )
			. pack( 'n', 1 )
			. pack( 'nnN', 0x0001, 2, 2 ) . "N\0\0\0"
			. pack( 'N', 0 );
		$exif = "Exif\0\0" . $tiff;
		$jpeg = file_get_contents( $path );

		file_put_contents( $path, substr( $jpeg, 0, 2 ) . "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 ) );
		$this->files[] = $path;

		return $path;
	}

	/**
	 * Upload a file to an event as a user.
	 *
	 * @param int    $user_id       User to act as.
	 * @param string $path          File to send, or `''` for a fresh photo.
	 * @param int    $event_id      Event, or 0 for the past one.
	 * @param string $recurrence_id Date of a series.
	 */
	private function upload( int $user_id, string $path = '', int $event_id = 0, string $recurrence_id = '' ) {
		wp_set_current_user( $user_id );

		$path     = $path ? $path : $this->jpeg_with_gps();
		$event_id = $event_id ? $event_id : $this->event_id;
		$request  = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/photos" );
		$request->set_file_params(
			array(
				'photo' => array(
					'name'     => 'Meetup photo.jpg',
					'tmp_name' => $path,
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $path ),
				),
			)
		);
		if ( $recurrence_id ) {
			$request->set_param( 'recurrence_id', $recurrence_id );
		}

		return rest_do_request( $request );
	}

	/**
	 * Remove a photo from an event as a user.
	 *
	 * @param int $user_id  User to act as.
	 * @param int $photo_id Attachment ID.
	 * @param int $event_id Event, or 0 for the past one.
	 */
	private function remove( int $user_id, int $photo_id, int $event_id = 0 ) {
		wp_set_current_user( $user_id );

		$event_id = $event_id ? $event_id : $this->event_id;

		return rest_do_request( new WP_REST_Request( 'DELETE', "/wporg-groups/v1/event/{$event_id}/photos/{$photo_id}" ) );
	}

	/**
	 * An organizer and a host can remove a photo, which deletes its file.
	 */
	public function test_organizers_and_hosts_remove_photos() {
		$host_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		set_event_hosts( $this->event_id, array( $host_id ) );

		foreach ( array( $this->editor_id, $host_id ) as $user_id ) {
			$photo_id = $this->upload( $this->editor_id )->get_data()['id'];
			$file     = get_attached_file( $photo_id );

			$this->assertSame( 200, $this->remove( $user_id, $photo_id )->get_status() );
			$this->assertNull( get_post( $photo_id ) );
			$this->assertFileDoesNotExist( $file );
		}
	}

	/**
	 * Other members and visitors can't remove photos.
	 */
	public function test_others_cannot_remove_photos() {
		$photo_id  = $this->upload( $this->editor_id )->get_data()['id'];
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( 403, $this->remove( $member_id, $photo_id )->get_status() );
		$this->assertSame( 401, $this->remove( 0, $photo_id )->get_status() );
		$this->assertNotNull( get_post( $photo_id ) );
	}

	/**
	 * The route only removes the event's own photos.
	 */
	public function test_only_the_events_photos_can_be_removed() {
		$photo_id = $this->upload( $this->editor_id )->get_data()['id'];
		$other_id = self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $this->editor_id,
			)
		);
		// Attached to the event, but not uploaded as its photo.
		$image_id = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $this->event_id,
				'post_status'    => 'inherit',
			)
		);

		$this->assertSame( 404, $this->remove( $this->editor_id, $image_id )->get_status() );
		$this->assertSame( 404, $this->remove( $this->editor_id, $photo_id, $other_id )->get_status() );
		$this->assertNotNull( get_post( $image_id ) );
		$this->assertNotNull( get_post( $photo_id ) );
	}

	/**
	 * Only those who may remove photos get the button, and a nonce.
	 */
	public function test_block_offers_removal_to_those_who_may() {
		$this->upload( $this->editor_id );

		$this->assertStringNotContainsString( 'wporg-event-photos__remove', $this->render_block() );
		$this->assertStringNotContainsString( 'restNonce', $this->render_block() );
		$this->assertStringContainsString( 'aria-label="Remove photo 1 of 1"', $this->render_block( $this->editor_id ) );
	}

	/**
	 * Turn the past event into a weekly series that started three weeks ago.
	 *
	 * @return array{0: string[], 1: string} Its past dates, and its next one.
	 */
	private function make_series(): array {
		Recurring_Events_Database::maybe_install();
		Plugin::with_schedule_unlocked(
			$this->event_id,
			function () {
				$this->set_start( $this->event_id, '-22 days' );
				update_post_meta( $this->event_id, Rule::META_PREFIX . 'interval', 1 );
				update_post_meta( $this->event_id, Rule::META_PREFIX . 'weekdays', array( strtoupper( substr( gmdate( 'D', strtotime( '-22 days' ) ), 0, 2 ) ) ) );
				update_post_meta( $this->event_id, Rule::META_PREFIX . 'frequency', 'weekly' );
			}
		);
		Occurrences::project( $this->event_id );

		return array(
			wp_list_pluck( Occurrences::all( $this->event_id, 'past' ), 'recurrence_id' ),
			Occurrences::select_for_series( $this->event_id )->recurrence_id,
		);
	}

	/**
	 * Render the block on the event's own page.
	 *
	 * @param int $user_id Viewer, logged out by default.
	 */
	private function render_block( int $user_id = 0 ): string {
		wp_set_current_user( $user_id );
		$this->go_to( home_url( "?p={$this->event_id}&post_type=gatherpress_event" ) );

		return do_blocks( '<!-- wp:wporg/event-photos /-->' );
	}

	/**
	 * A past event shows its photos, each with a name, and no other images.
	 */
	public function test_block_shows_the_events_photos() {
		$this->assertSame( '', $this->render_block(), 'Nothing without photos.' );

		$photo_id = $this->upload( $this->editor_id )->get_data()['id'];
		// An image attached to the event some other way, like a featured image.
		self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $this->event_id,
				'post_status'    => 'inherit',
			)
		);

		$html = $this->render_block();

		$this->assertStringContainsString( 'href="' . wp_get_attachment_url( $photo_id ) . '"', $html );
		$this->assertStringContainsString( 'alt="Photo 1 of 1 from ', $html );
		$this->assertSame( 1, substr_count( $html, '<img' ) );
	}

	/**
	 * Photos are hidden while the event is to come, and behind its password.
	 */
	public function test_block_is_hidden_before_the_end_and_behind_a_password() {
		$this->upload( $this->editor_id );

		$this->set_start( $this->event_id, '+7 days' );
		$this->assertSame( '', $this->render_block() );

		$this->set_start( $this->event_id, '-7 days' );
		wp_update_post(
			array(
				'ID'            => $this->event_id,
				'post_password' => 'secret-pass',
			)
		);
		$this->assertStringNotContainsString( '<img', $this->render_block() );
	}

	/**
	 * Each date of a series shows its own photos.
	 */
	public function test_series_shows_photos_per_date() {
		list( $past ) = $this->make_series();
		$this->upload( $this->editor_id, '', 0, $past[0] );
		wp_set_current_user( 0 );

		$counts = array();
		foreach ( array( $past[0], $past[1] ) as $date ) {
			Context::set( Occurrences::get( $this->event_id, $date ) );
			$counts[] = count( get_photos_to_show( $this->event_id ) );
		}
		Context::set( null );

		$this->assertSame( array( 1, 0 ), $counts );
	}

	/**
	 * An organizer's photo is attached to the event and marked as its photo.
	 */
	public function test_organizer_uploads_a_photo() {
		$response = $this->upload( $this->editor_id );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$attachment_id = $response->get_data()['id'];
		$this->assertSame( $this->event_id, wp_get_post_parent_id( $attachment_id ) );
		$this->assertTrue( metadata_exists( 'post', $attachment_id, DATE_META_KEY ) );
		$this->assertSame( '', get_post_meta( $attachment_id, DATE_META_KEY, true ) );
	}

	/**
	 * A host who is only a member can upload; a member who isn't a host can't.
	 */
	public function test_hosts_upload_and_other_members_do_not() {
		$host_id   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		set_event_hosts( $this->event_id, array( $host_id ) );

		$this->assertSame( 201, $this->upload( $host_id )->get_status() );
		$this->assertSame( 403, $this->upload( $member_id )->get_status() );
		$this->assertSame( 401, $this->upload( 0 )->get_status() );

		// A host who has left the group can't.
		remove_user_from_blog( $host_id, get_current_blog_id() );
		$this->assertSame( 403, $this->upload( $host_id )->get_status() );
	}

	/**
	 * Nothing can be added to an event still to come.
	 */
	public function test_upcoming_event_is_refused() {
		$this->set_start( $this->event_id, '+7 days' );

		$response = $this->upload( $this->editor_id );

		$this->assertSame( 'wporg_groups_event_not_past', $response->get_data()['code'] );
	}

	/**
	 * A series takes photos for its past dates only, and records which.
	 */
	public function test_series_takes_photos_per_past_date() {
		list( $past, $next ) = $this->make_series();

		$response = $this->upload( $this->editor_id, '', 0, $past[0] );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $past[0], get_post_meta( $response->get_data()['id'], DATE_META_KEY, true ) );
		$this->assertSame( 400, $this->upload( $this->editor_id, '', 0, $next )->get_status() );
		$this->assertSame( 400, $this->upload( $this->editor_id )->get_status(), 'A series needs a date.' );
	}

	/**
	 * The saved file has no location data and is turned upright.
	 */
	public function test_saved_photo_has_no_metadata_and_is_upright() {
		$source = $this->jpeg_with_gps();
		$this->assertArrayHasKey( 'GPSLatitudeRef', exif_read_data( $source ), 'The fixture carries GPS data.' );

		$response = $this->upload( $this->editor_id, $source );
		$saved    = get_attached_file( $response->get_data()['id'] );

		$this->assertStringNotContainsString( "Exif\0\0", file_get_contents( $saved ) );
		$this->assertSame( array( 20, 40 ), array_slice( getimagesize( $saved ), 0, 2 ) );
	}

	/**
	 * The GD fallback removes the data and turns the photo.
	 */
	public function test_gd_stripper() {
		$gd = $this->jpeg_with_gps();
		$this->assertTrue( strip_with_gd( $gd, 'image/jpeg' ) );
		$this->assertStringNotContainsString( "Exif\0\0", file_get_contents( $gd ) );
		$this->assertSame( array( 20, 40 ), array_slice( getimagesize( $gd ), 0, 2 ) );
	}

	/**
	 * Imagick removes the data and turns the photo.
	 */
	public function test_imagick_stripper() {
		if ( ! class_exists( 'Imagick' ) ) {
			$this->markTestSkipped( 'Imagick is not installed.' );
		}

		$imagick = $this->jpeg_with_gps();
		$this->assertTrue( strip_with_imagick( $imagick ) );
		$this->assertStringNotContainsString( 'GPS', (string) wp_json_encode( array_keys( exif_read_data( $imagick ) ) ) );
		$this->assertSame( array( 20, 40 ), array_slice( getimagesize( $imagick ), 0, 2 ) );
	}

	/**
	 * A file that isn't a photo, or is too large, is refused.
	 */
	public function test_bad_files_are_refused() {
		$text          = wp_tempnam( 'notes.jpg' );
		$this->files[] = $text;
		// Shorter and longer than the 12 bytes a type check reads.
		foreach ( array( 'Not a photo', str_repeat( 'Not a photo. ', 10 ) ) as $contents ) {
			file_put_contents( $text, $contents );
			clearstatcache();
			$this->assertSame( 415, $this->upload( $this->editor_id, $text )->get_status() );
		}

		$large = $this->jpeg_with_gps();
		file_put_contents( $large, str_repeat( "\0", MAX_FILE_SIZE ), FILE_APPEND );
		clearstatcache();
		$this->assertSame( 413, $this->upload( $this->editor_id, $large )->get_status() );
	}

	/**
	 * A group without room for the photo can't take it.
	 */
	public function test_full_group_is_refused() {
		update_option( 'blog_upload_space', 0 );
		add_filter( 'pre_get_space_used', '__return_true' );

		$response = $this->upload( $this->editor_id );

		$this->assertSame( 'wporg_groups_no_upload_space', $response->get_data()['code'] );
	}
}
