<?php
/**
 * Where a visa letter's PDF is written, and what generating it leaves behind.
 *
 * @package Camptix_Visa_Letters
 */

defined( 'WPINC' ) || die();

require_once WP_PLUGIN_DIR . '/wordcamp-docs/classes/class-wordcamp-docs-pdf-generator.php';

/**
 * Class Test_CampTix_Visa_Letters_File
 */
class Test_CampTix_Visa_Letters_File extends WP_UnitTestCase {
	/**
	 * A theme folder with a plain letter template, so rendering needs no web fonts.
	 *
	 * @var string
	 */
	protected $theme_dir;

	/**
	 * The theme folders `locate_template()` looked in before the test.
	 *
	 * @var array
	 */
	protected $theme_paths;

	/**
	 * A font cache folder for the test, so nothing touches the real one.
	 *
	 * @var string
	 */
	protected $font_dir;

	/**
	 * Register the letter post type and its meta.
	 *
	 * That normally happens while CampTix loads its add-ons, and the registered meta doesn't outlive a test.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! registered_meta_key_exists( 'post', 'visa_letter_document', 'tix_visa_letter' ) ) {
			register_tix_visa_letter();
		}

		$this->theme_paths = array( $GLOBALS['wp_stylesheet_path'] ?? null, $GLOBALS['wp_template_path'] ?? null );
	}

	/**
	 * Remove what the test wrote.
	 */
	public function tear_down() {
		unset( $_POST['metakeyselect'], $_POST['metakeyinput'], $_POST['metavalue'] );

		list( $GLOBALS['wp_stylesheet_path'], $GLOBALS['wp_template_path'] ) = $this->theme_paths; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring them.

		$letters_dir = ctx_vl_get_letters_dir();
		$leftovers   = array_merge(
			glob( $letters_dir . '/*.pdf' ),
			glob( dirname( $letters_dir ) . '/ctx-vl-outside*' ),
			glob( '/tmp/ctx-vl-outside*' )
		);

		foreach ( $leftovers as $file ) {
			wp_delete_file( $file );
		}

		foreach ( array( $this->theme_dir, $this->font_dir ) as $folder ) {
			if ( $folder && is_dir( $folder ) ) {
				array_map( 'wp_delete_file', glob( $folder . '/*' ) );
				rmdir( $folder );
			}
		}

		parent::tear_down();
	}

	/**
	 * A visa letter.
	 *
	 * @param string $status Post status.
	 * @return int Letter post ID.
	 */
	protected function create_letter( $status = 'draft' ) {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tix_visa_letter',
				'post_status' => $status,
				'post_title'  => 'Visa letter for Eva Horvat',
				'meta_input'  => array(
					'visa_letter_metas' => array(
						'first_name'       => 'Eva',
						'last_name'        => 'Horvat',
						'passport_country' => 'Croatia',
						'nationality'      => 'Croatian',
					),
				),
			)
		);
	}

	/**
	 * Store a meta value as it was before the add-on registered the key.
	 *
	 * @param int    $letter_id Letter post ID.
	 * @param string $key       Meta key.
	 * @param string $value     Meta value.
	 */
	protected function store_unregistered_meta( $letter_id, $key, $value ) {
		global $wpdb;

		delete_post_meta( $letter_id, $key );

		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $letter_id,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		wp_cache_delete( $letter_id, 'post_meta' );
	}

	/**
	 * Generate PDFs from a plain letter template, with the font cache in a folder of the test's own.
	 */
	protected function generate_plain_letters() {
		$this->theme_dir = get_temp_dir() . uniqid( 'ctx-vl-theme-' );
		$this->font_dir  = get_temp_dir() . uniqid( 'ctx-vl-fonts-' );

		wp_mkdir_p( $this->theme_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $this->theme_dir . '/visa-letter-template.php', '<html><body><p>Letter <?php echo esc_html( $letter_number ); ?></p></body></html>' );

		// Where `locate_template()` looks. Both, or it looks the theme up again.
		$GLOBALS['wp_stylesheet_path'] = $this->theme_dir; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
		$GLOBALS['wp_template_path']   = $this->theme_dir; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().

		add_filter( 'wordcamp_docs_font_cache_folder', fn() => $this->font_dir );
		add_filter( 'ctx_vl_pdf_generator_available', '__return_true', 20 );
	}

	/**
	 * Stored file names, and what's kept of them.
	 *
	 * @return array
	 */
	public function data_stored_file_names() {
		return array(
			'a generated name'      => array( '7-VL-2026-12-AbCdEf123456.pdf', '7-VL-2026-12-AbCdEf123456.pdf' ),
			'a generated name path' => array( 'letters/7-VL-2026-12-AbCdEf123456.pdf', '7-VL-2026-12-AbCdEf123456.pdf' ),
			'a parent folder'       => array( '../letter', '' ),
			'another extension'     => array( '7-VL-2026-12-AbCdEf123456.html', '' ),
			'a second extension'    => array( '7-VL-2026-12-AbCdEf123456.pdf.html', '' ),
			'a short random part'   => array( '7-VL-2026-12-AbCdEf.pdf', '' ),
			'a list'                => array( array( '7-VL-2026-12-AbCdEf123456.pdf' ), '' ),
		);
	}

	/**
	 * A letter's file name is stored only in the shape the add-on generates.
	 *
	 * @dataProvider data_stored_file_names
	 *
	 * @param string $value    The value written.
	 * @param string $expected The value stored.
	 */
	public function test_file_names_keep_the_generated_shape( $value, $expected ) {
		$letter_id = $this->create_letter();

		update_post_meta( $letter_id, 'visa_letter_document', $value );

		$this->assertSame( $expected, get_post_meta( $letter_id, 'visa_letter_document', true ) );
	}

	/**
	 * A letter number keeps only the characters the add-on uses.
	 */
	public function test_letter_numbers_keep_their_characters() {
		$letter_id = $this->create_letter();

		update_post_meta( $letter_id, 'visa_letter_number', 'letters/7-VL-2026-12' );

		$this->assertSame( 'letters7-VL-2026-12', get_post_meta( $letter_id, 'visa_letter_number', true ) );

		update_post_meta( $letter_id, 'visa_letter_number', array( '7-VL-2026-12' ) );

		$this->assertSame( '', get_post_meta( $letter_id, 'visa_letter_number', true ) );
	}

	/**
	 * An organizer can edit a letter, but not its file name or number.
	 */
	public function test_file_name_and_number_are_not_custom_fields() {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$letter_id = $this->create_letter();

		$this->assertTrue( current_user_can( 'edit_post', $letter_id ) );

		foreach ( array( 'visa_letter_document', 'visa_letter_number' ) as $key ) {
			$this->assertFalse( current_user_can( 'add_post_meta', $letter_id, $key ), $key );
			$this->assertFalse( current_user_can( 'edit_post_meta', $letter_id, $key ), $key );
		}

		$_POST['metakeyselect'] = '#NONE#';
		$_POST['metakeyinput']  = 'visa_letter_document';
		$_POST['metavalue']     = '7-VL-2026-12-AbCdEf123456.pdf';

		add_meta( $letter_id );

		$this->assertFalse( metadata_exists( 'post', $letter_id, 'visa_letter_document' ) );
	}

	/**
	 * A letter is written to the letters folder under a generated name, whatever was stored before.
	 */
	public function test_letters_are_written_to_the_letters_folder() {
		$letter_id = $this->create_letter( 'publish' );

		$this->store_unregistered_meta( $letter_id, 'visa_letter_document', '../ctx-vl-outside' );
		$this->store_unregistered_meta( $letter_id, 'visa_letter_number', '../ctx-vl-number' );
		$this->generate_plain_letters();

		$this->assertTrue( CampTix_Addon_Visa_Letters::create_letter_document( $letter_id ) );

		$filename = get_post_meta( $letter_id, 'visa_letter_document', true );

		$this->assertMatchesRegularExpression( '/^ctx-vl-number-[A-Za-z0-9]{12}\.pdf$/', $filename );
		$this->assertStringStartsWith( '%PDF-', file_get_contents( ctx_vl_get_letters_dir() . '/' . $filename ) );
		$this->assertSame( array(), glob( dirname( ctx_vl_get_letters_dir() ) . '/ctx-vl-outside*' ) );
		$this->assertSame( array(), glob( '/tmp/ctx-vl-outside*' ) );
	}

	/**
	 * Generating a letter leaves no working files behind.
	 */
	public function test_generating_leaves_no_working_files() {
		$letter_id     = $this->create_letter( 'publish' );
		$letter_number = uniqid( 'ctx-vl-' );
		$working_files = array();

		update_post_meta( $letter_id, 'visa_letter_number', $letter_number );
		$this->generate_plain_letters();

		// Runs mid-generation. Other test processes share `/tmp`, so find this letter's folder by its unique number.
		add_filter(
			'wordcamp_docs_font_cache_folder',
			function ( $font_dir ) use ( $letter_number, &$working_files ) {
				$working_files = glob( "/tmp/wcdocs_*/$letter_number-*.html" );
				return $font_dir;
			}
		);

		$this->assertTrue( CampTix_Addon_Visa_Letters::create_letter_document( $letter_id ) );
		$this->assertCount( 1, $working_files );
		$this->assertDirectoryDoesNotExist( dirname( $working_files[0] ) );
	}

	/**
	 * A file name the add-on didn't generate is never moved into the letters folder.
	 */
	public function test_only_generated_names_are_recorded() {
		$letter_id = $this->create_letter( 'publish' );
		$pdf       = get_temp_dir() . uniqid( 'ctx-vl-test-' ) . '.pdf';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $pdf, '%PDF-1.4 test' );

		$this->assertFalse( CampTix_Addon_Visa_Letters::record_letter_document( $letter_id, $pdf, '../ctx-vl-outside.pdf' ) );
		$this->assertSame( array(), glob( dirname( ctx_vl_get_letters_dir() ) . '/ctx-vl-outside*' ) );
		$this->assertFalse( metadata_exists( 'post', $letter_id, 'visa_letter_document' ) );

		wp_delete_file( $pdf );
	}

	/**
	 * A name the add-on didn't generate, stored while it wasn't checking, finds and deletes no file.
	 */
	public function test_only_generated_names_are_read_or_deleted() {
		$letter_id   = $this->create_letter( 'publish' );
		$other_id    = $this->create_letter( 'publish' );
		$other_file  = '7-VL-2026-12-AbCdEf123456.pdf';
		$letters_dir = ctx_vl_get_letters_dir();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $letters_dir . '/' . $other_file, '%PDF-1.4 test' );
		$this->store_unregistered_meta( $other_id, 'visa_letter_document', $other_file );

		foreach ( array( 'index.php', '.htaccess', '../' . $other_file . '.html' ) as $stored ) {
			$this->store_unregistered_meta( $letter_id, 'visa_letter_document', $stored );

			$this->assertFalse( ctx_vl_locate_letter( $letter_id ), $stored );

			CampTix_Addon_Visa_Letters::delete_letter_document( $letter_id );

			$this->assertFalse( metadata_exists( 'post', $letter_id, 'visa_letter_document' ), $stored );
			$this->assertFileExists( $letters_dir . '/index.php', $stored );
			$this->assertFileExists( $letters_dir . '/.htaccess', $stored );
		}

		$this->assertSame( $letters_dir . '/' . $other_file, ctx_vl_locate_letter( $other_id ) );
	}
}
