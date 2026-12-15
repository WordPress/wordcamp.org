<?php
/**
 * How a letter's images are prepared before DomPDF reads them.
 *
 * @package Camptix_Visa_Letters
 */

defined( 'WPINC' ) || die();

require_once WP_PLUGIN_DIR . '/wordcamp-docs/classes/class-wordcamp-docs-pdf-generator.php';

/**
 * Class Test_CampTix_Visa_Letters_Images
 */
class Test_CampTix_Visa_Letters_Images extends WP_UnitTestCase {
	/**
	 * Skip without GD, which makes the test images.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! extension_loaded( 'gd' ) ) {
			$this->markTestSkipped( 'The test images are made with GD.' );
		}
	}

	/**
	 * A small PNG with transparency, as GD writes it, so without a color profile.
	 *
	 * @return string
	 */
	protected function png() {
		$image = imagecreatetruecolor( 4, 4 );
		imagesavealpha( $image, true );
		imagealphablending( $image, false );
		imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 255, 0, 0, 60 ) );

		ob_start();
		imagepng( $image );

		return ob_get_clean();
	}

	/**
	 * The same PNG with a color profile chunk after its header, like an uploaded logo might have.
	 *
	 * @param string $png PNG data without a profile.
	 * @return string
	 */
	protected function with_color_profile( $png ) {
		$body  = "ICC\0\0" . gzcompress( str_repeat( 'x', 200 ) ) . 'extra';
		$chunk = pack( 'N', strlen( $body ) ) . 'iCCP' . $body . pack( 'N', crc32( 'iCCP' . $body ) );

		// The signature (8 bytes) and IHDR chunk (25 bytes) come first.
		return substr( $png, 0, 33 ) . $chunk . substr( $png, 33 );
	}

	/**
	 * The color profile is removed and everything else is kept byte for byte.
	 */
	public function test_color_profile_is_removed() {
		$png = $this->png();

		$this->assertSame( $png, WordCamp_Docs_PDF_Generator::strip_png_color_profile( $this->with_color_profile( $png ) ) );
	}

	/**
	 * A PNG without a profile, and anything that isn't a well-formed PNG, pass through unchanged.
	 */
	public function test_other_data_is_untouched() {
		$png       = $this->png();
		$truncated = substr( $this->with_color_profile( $png ), 0, 60 );

		$this->assertSame( $png, WordCamp_Docs_PDF_Generator::strip_png_color_profile( $png ) );
		$this->assertSame( $truncated, WordCamp_Docs_PDF_Generator::strip_png_color_profile( $truncated ) );
		$this->assertSame( 'GIF89a', WordCamp_Docs_PDF_Generator::strip_png_color_profile( 'GIF89a' ) );
	}

	/**
	 * Assets copied into the working folder for DomPDF arrive without the profile.
	 */
	public function test_assets_are_copied_without_color_profile() {
		$png    = $this->png();
		$source = get_temp_dir() . uniqid( 'letter-logo-' ) . '.png';
		file_put_contents( $source, $this->with_color_profile( $png ) );

		$generator = new WordCamp_Docs_PDF_Generator();
		$generator->generate_pdf_from_file( '/nonexistent.html', 'letter.pdf', array( 'assets' => array( $source ) ) );

		$copied = file_get_contents( $generator->get_tmp_folder( basename( $source ) ) );

		$generator->delete_tmp_folder();
		wp_delete_file( $source );

		$this->assertSame( $png, $copied );
	}
}
