<?php
/**
 * Tests for how the letter lays out once DomPDF renders it.
 *
 * The template tests check the markup. These render it, because what goes wrong in a PDF is
 * often the layout: text past the page edge is simply not printed.
 *
 * @package Camptix_Visa_Letters
 */

defined( 'WPINC' ) || die();

// The harness doesn't load the mu-plugins, which is where Composer's autoloader (and DomPDF) normally comes from.
require_once dirname( WP_PLUGIN_DIR ) . '/mu-plugins/vendor/autoload.php';

/**
 * Class Test_CampTix_Visa_Letters_Layout
 */
class Test_CampTix_Visa_Letters_Layout extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;
	use Visa_Letter_Fixtures;

	/**
	 * The letter template calls get_wordcamp_post(), which switches to the root blog.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_up_visa_fixtures();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$this->tear_down_visa_fixtures();
		parent::tear_down();
	}

	/**
	 * Render a letter with DomPDF and list the text that ends past the page's right margin.
	 *
	 * @param int $letter_id The visa letter ID.
	 *
	 * @return string[] The text of each run that sticks out, with how far it reaches.
	 */
	protected function get_text_past_the_right_margin( $letter_id ) {
		$right_margin = 0;
		$past         = array();

		/*
		 * Measure with a font DomPDF ships with, and fetch nothing remotely. DomPDF remembers which
		 * file each font family resolved to for the rest of the process, so a Noto Sans that an
		 * earlier test cached in a folder it has since removed would otherwise be looked up here.
		 */
		$html = str_replace(
			'</head>',
			'<style>body, strong, th { font-family: "DejaVu Sans", sans-serif; }</style></head>',
			CampTix_Addon_Visa_Letters::render_letter_html( $letter_id )
		);

		$dompdf = new \Dompdf\Dompdf( array( 'isRemoteEnabled' => false ) );
		$dompdf->loadHtml( $html );

		// DomPDF frees each page's frames once the page is drawn, so measure them while it draws.
		$dompdf->setCallbacks(
			array(
				array(
					'event' => 'begin_page_render',
					'f'     => function ( $page ) use ( &$right_margin ) {
						$content_area = $page->get_containing_block();
						$right_margin = $content_area['x'] + $content_area['w'];
					},
				),
				array(
					'event' => 'end_frame',
					'f'     => function ( $frame ) use ( &$right_margin, &$past ) {
						if ( ! $frame->is_text_node() || '' === trim( $frame->get_text() ) ) {
							return;
						}

						$right = $frame->get_position( 'x' ) + $frame->get_margin_width();

						if ( $right > $right_margin + 0.5 ) {
							$past[] = sprintf( '"%s" reaches %.1fpt, the margin is at %.1fpt', trim( $frame->get_text() ), $right, $right_margin );
						}
					},
				),
			)
		);

		$dompdf->render();

		return $past;
	}

	/**
	 * An ordinary letter fits between the margins.
	 */
	public function test_ordinary_letter_fits_the_page() {
		list( , $letter_id ) = $this->make_paid_letter( 'fits' );

		$this->assertSame( array(), $this->get_text_past_the_right_margin( $letter_id ) );
	}

	/**
	 * A home address without spaces is broken across lines, and the passport details stay on the page.
	 *
	 * DomPDF only breaks lines at spaces and hyphens, so this address widened the personal half of
	 * the details table, and the passport values were pushed past the page edge.
	 */
	public function test_address_without_spaces_keeps_the_details_table_on_the_page() {
		list( , $letter_id ) = $this->make_paid_letter(
			'nospaces',
			array( 'mailing_address' => 'H.No.12/3/456/A,RoadNo.5,BanjaraHills,Hyderabad,Telangana,500034,India' )
		);

		$this->assertSame( array(), $this->get_text_past_the_right_margin( $letter_id ) );
	}

	/**
	 * A custom note without spaces is broken across lines too.
	 */
	public function test_custom_note_without_spaces_stays_on_the_page() {
		list( , $letter_id ) = $this->make_paid_letter( 'nospacesnote' );

		$this->set_visa_options( array( 'visa-letter-custom-note' => str_repeat( 'PleaseContactTheOrganizers', 6 ) ) );

		$this->assertSame( array(), $this->get_text_past_the_right_margin( $letter_id ) );
	}
}
