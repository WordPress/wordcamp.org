<?php

/*
 * @todo Rework to take advantage of Additional CSS in 4.7, rather than duplicating syntax highlighting, etc
 */

namespace CampTix\Badge_Generator\HTML;
use CampTix\Badge_Generator;
use CampTix_Plugin;
use WP_Customize_Manager;

defined( 'WPINC' ) || die();

add_action( 'customize_register',                 __NAMESPACE__ . '\register_customizer_components'   );
add_action( 'customize_controls_enqueue_scripts', __NAMESPACE__ . '\enqueue_customizer_scripts'       );
add_action( 'customize_controls_print_styles',    __NAMESPACE__ . '\print_customizer_styles'          );
add_action( 'wp_enqueue_scripts',                 __NAMESPACE__ . '\remove_all_previewer_styles', 998 );
add_action( 'wp_enqueue_scripts',                 __NAMESPACE__ . '\enqueue_previewer_scripts',   999 );  // after remove_all_previewer_styles().
add_filter( 'template_include',                   __NAMESPACE__ . '\use_badges_template'              );
add_filter( 'show_admin_bar',                     __NAMESPACE__ . '\hide_admin_bar_on_badges'         );

/**
 * Register our Customizer settings, panels, sections, and controls
 *
 * @param WP_Customize_Manager $wp_customize
 */
function register_customizer_components( $wp_customize ) {
	ob_start();
	require_once( dirname( __DIR__ ) . '/views/html-badges/section-description.php' );
	$section_description = ob_get_clean();

	$wp_customize->add_section(
		'camptix_html_badges',
		array(
			'capability'  => Badge_Generator\REQUIRED_CAPABILITY,
			'type'        => 'cbgSection',
			'title'       => __( 'CampTix HTML Badges', 'wordcamporg' ),
			'description' => $section_description,
		)
	);

	$wp_customize->add_control(
		'cbg_print_badges',
		array(
			'section'     => 'camptix_html_badges',
			'settings'    => array(),
			'type'        => 'button',
			'priority'    => 1,
			'capability'  => Badge_Generator\REQUIRED_CAPABILITY,
			'input_attrs' => array(
				'class' => 'button button-primary',
				'value' => __( 'Print', 'wordcamporg' ),
			),
		)
	);

	$wp_customize->add_control(
		'cbg_reset_css',
		array(
			'section'     => 'camptix_html_badges',
			'settings'    => array(),
			'type'        => 'button',
			'priority'    => 1,
			'capability'  => Badge_Generator\REQUIRED_CAPABILITY,
			'input_attrs' => array(
				'class' => 'button button-secondary',
				'value' => __( 'Reset to Default', 'wordcamporg' ),
			),
		)
	);

	$wp_customize->add_setting(
		'cbg_qr_code_type',
		array(
			'default'           => 'none',
			'type'              => 'option',
			'capability'        => Badge_Generator\REQUIRED_CAPABILITY,
			'transport'         => 'refresh',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_qr_code_type',
		)
	);

	$wp_customize->add_control(
		'cbg_qr_code_type',
		array(
			'section'     => 'camptix_html_badges',
			'type'        => 'select',
			'priority'    => 2,
			'label'       => __( 'QR Code Destination', 'wordcamporg' ),
			'description' => __( 'Optionally include a QR code on each badge linking to the attendee profile.', 'wordcamporg' ),
			'choices'     => array(
				'none'     => __( 'None', 'wordcamporg' ),
				'gravatar' => __( 'Gravatar Profile (gravatar.com/...)', 'wordcamporg' ),
				'wporg'    => __( 'WordPress.org Profile (w.org/@username)', 'wordcamporg' ),
			),
		)
	);

	$wp_customize->add_setting(
		'cbg_use_gravatar_profiles',
		array(
			'default'           => false,
			'type'              => 'option',
			'capability'        => Badge_Generator\REQUIRED_CAPABILITY,
			'transport'         => 'refresh',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_checkbox',
		)
	);

	$wp_customize->add_control(
		'cbg_use_gravatar_profiles',
		array(
			'section'     => 'camptix_html_badges',
			'type'        => 'checkbox',
			'priority'    => 2,
			'label'       => __( 'Use Gravatar profiles', 'wordcamporg' ),
			'description' => __( "Show the hometown from each attendee's public Gravatar profile, when they've filled it in.", 'wordcamporg' ),
		)
	);

	$question_choices = get_question_choices();

	foreach ( Badge_Generator\get_badge_field_labels() as $field => $label ) {
		$setting_id = "cbg_field_questions[$field]";

		$wp_customize->add_setting(
			$setting_id,
			array(
				'default'           => 0,
				'type'              => 'option',
				'capability'        => Badge_Generator\REQUIRED_CAPABILITY,
				'transport'         => 'refresh',
				'sanitize_callback' => __NAMESPACE__ . '\sanitize_question_id',
			)
		);

		$wp_customize->add_control(
			$setting_id,
			array(
				'section'     => 'camptix_html_badges',
				'type'        => 'select',
				'priority'    => 2,
				// translators: %s: A badge field, like "Hometown".
				'label'       => sprintf( __( '%s question', 'wordcamporg' ), $label ),
				'description' => 'hometown' === $field
					? __( "The ticket question that asks attendees for this. It's used when their Gravatar profile doesn't have it.", 'wordcamporg' )
					: __( 'The ticket question that asks attendees for this.', 'wordcamporg' ),
				'choices'     => $question_choices,
			)
		);
	}

	$wp_customize->add_setting(
		'cbg_badge_css',
		array(
			'default'           => file_get_contents( dirname( __DIR__ ) . '/css/html-badges-default-styles.css' ),
			'type'              => 'option',
			'capability'        => Badge_Generator\REQUIRED_CAPABILITY,
			'transport'         => 'postMessage',
			'sanitize_callback' => 'esc_textarea',
		)
	);

	$wp_customize->add_control(
		'cbg_badge_css',
		array(
			'section'  => 'camptix_html_badges',
			'type'     => 'textarea',
			'priority' => 3,
			'label'    => __( 'Customize Badge CSS', 'wordcamporg' ),
		)
	);
}

/**
 * Sanitize QR code type setting
 *
 * @param string $value
 *
 * @return string
 */
function sanitize_qr_code_type( $value ) {
	$valid_types = array( 'none', 'gravatar', 'wporg' );

	return in_array( $value, $valid_types, true ) ? $value : 'none';
}

/**
 * Get the CampTix questions to choose from when mapping badge fields
 *
 * @return array Question titles keyed by ID, with `0` for not using a question.
 */
function get_question_choices() {
	/** @global CampTix_Plugin $camptix */
	global $camptix;

	$choices = array( 0 => __( 'None', 'wordcamporg' ) );

	foreach ( $camptix->get_all_questions() as $question ) {
		$choices[ $question->ID ] = $question->post_title;
	}

	return $choices;
}

/**
 * Sanitize a checkbox setting
 *
 * Saved as an integer, because update_option() skips saving `false` for an option that doesn't exist yet.
 *
 * @param mixed $value
 *
 * @return int
 */
function sanitize_checkbox( $value ) {
	return rest_sanitize_boolean( $value ) ? 1 : 0;
}

/**
 * Sanitize a question ID setting
 *
 * @param mixed $value
 *
 * @return int The ID, or 0 if it isn't a CampTix question.
 */
function sanitize_question_id( $value ) {
	$question = get_post( absint( $value ) );

	return $question && 'tix_question' === $question->post_type ? $question->ID : 0;
}

/**
 * Get the URL for the HTML Badges section in the Customizer
 *
 * @return string
 */
function get_customizer_section_url() {
	$url = add_query_arg(
		array(
			'autofocus[section]' => 'camptix_html_badges',
			'url'                => rawurlencode( get_badges_page_url() ),
		),
		admin_url( 'customize.php' )
	);

	return $url;
}

/**
 * Get the URL of the Badges page that the Previewer loads
 *
 * This matches the form the Previewer stores the URL in, so the Customizer script can compare them.
 *
 * @return string
 */
function get_badges_page_url() {
	return site_url( '/?camptix-badges=' );
}

/**
 * Check if the current page request is in the Customizer
 *
 * @return bool
 */
function is_customizer_request() {
	global $wp_customize;

	return ( $wp_customize instanceof WP_Customize_Manager );
}

/**
 * Enqueue scripts and styles for the Customizer
 */
function enqueue_customizer_scripts() {
	if ( ! is_customizer_request() ) {
		return;
	}

	// Enqueue our scripts.
	wp_enqueue_script(
		'camptix-html-badges-customizer',
		plugins_url( 'javascript/html-badges-customizer.js', __DIR__ ),
		array( 'jquery', 'customize-controls', 'code-editor' ),
		2,
		true
	);

	wp_localize_script(
		'camptix-html-badges-customizer',
		'cbgHtmlCustomizerData',
		array(
			'defaultCSS'     => file_get_contents( dirname( __DIR__ ) . '/css/html-badges-default-styles.css' ),
			'siteURL'        => site_url( '/' ),
			'badgesPageURL'  => get_badges_page_url(),
			'editorSettings' => wp_enqueue_code_editor( array( 'type' => 'text/css' ) ),
		)
	);
}

/**
 * Print styles for the Customizer
 */
function print_customizer_styles() {
	if ( ! is_customizer_request() ) {
		return;
	}

	?>

	<!-- BEGIN CampTix Badge Generator -->
	<style type="text/css">
		<?php require_once( dirname( __DIR__ ) . '/css/html-badges-customizer.css' ); ?>
	</style>
	<!-- END CampTix Badge Generator -->

	<?php
}

/**
 * Check if the current page is our section of the Previewer
 *
 * @return bool
 */
function is_badges_preview() {
	return isset( $_GET['camptix-badges'] ) && is_customize_preview();
}

/**
 * Hide the admin bar on the Badges page
 *
 * The page drops all theme and core styles, so the admin bar would show up unstyled across the badges.
 *
 * @param bool $show
 *
 * @return bool
 */
function hide_admin_bar_on_badges( $show ) {
	return is_badges_preview() ? false : $show;
}

/**
 * Use our custom template when the Badges page is requested
 *
 * @param string $template
 *
 * @return string
 */
function use_badges_template( $template ) {
	if ( ! is_badges_preview() ) {
		return $template;
	}

	if ( ! current_user_can( Badge_Generator\REQUIRED_CAPABILITY ) ) {
		return $template;
	}

	return dirname( __DIR__ ) . '/views/html-badges/template-badges.php';
}

/**
 * Render the template for HTML badges
 *
 * @todo Need some way of detecting failed HTTP requests for Gravatars and retrying them, like InDesign badges does
 */
function render_badges_template() {
	/** @global CampTix_Plugin $camptix */
	global $camptix;

	$allowed_html = array(
		'span' => array(
			'class' => true,
		),
	);

	$attendees = Badge_Generator\get_attendees( 'all' );

	Badge_Generator\prefetch_badge_data( $attendees );

	if ( $attendees ) {
		$attendees = array_merge( $attendees, get_blank_badges( count( $attendees ) ) );
	}

	require( dirname( __DIR__ ) . '/views/html-badges/template-badges.php' );
}

/**
 * Get stand-ins for attendees, to print blank badges after the real ones
 *
 * People keep registering after the badges are printed, so organizers need some that they can write a name on.
 * The default design prints two badges per page. These fill up the attendees' last page if it has room, and then
 * take a page of their own, so organizers can print as many copies of the last page as they need.
 *
 * @param int $attendee_count
 *
 * @return object[]
 */
function get_blank_badges( $attendee_count ) {
	$badges_per_page = 2;
	$blank_count     = $badges_per_page + $attendee_count % $badges_per_page;

	// The fields that the badge templates use.
	$blank_badge = (object) array(
		'css_classes'    => 'blank-badge',
		'avatar_url'     => '',
		'formatted_name' => '',
		'wporg_username' => '',
		'hometown'       => '',
		'website_label'  => '',
		'company'        => '',
		'qr_code_svg'    => '',
	);

	return array_fill( 0, $blank_count, $blank_badge );
}

/**
 * Remove all other styles from the Previewer, to avoid conflicts
 */
function remove_all_previewer_styles() {
	global $wp_styles;

	if ( ! is_badges_preview() ) {
		return;
	}

	foreach ( $wp_styles->queue as $stylesheet ) {
		wp_dequeue_style( $stylesheet );
	}

	remove_all_actions( 'wp_print_styles' );

	remove_action( 'wp_head', 'wp_custom_css_cb', 101 );
	remove_action( 'wp_head', array( 'Jetpack_Custom_CSS_Enhancements', 'wp_custom_css_cb' ), 101 );
}

/**
 * Enqueue scripts and styles for the Previewer
 */
function enqueue_previewer_scripts() {
	wp_register_script(
		'camptix-html-badges-previewer',
		plugins_url( 'javascript/html-badges-previewer.js', __DIR__ ),
		array( 'jquery', 'customize-preview' ),
		1,
		true
	);

	wp_register_style(
		'cbg_normalize',
		plugins_url( 'css/normalize.min.css', __DIR__ ),
		array(),
		'4.1.1'
	);

	if ( ! is_badges_preview() ) {
		return;
	}

	wp_enqueue_script( 'camptix-html-badges-previewer' );
	wp_enqueue_style( 'cbg_normalize' );

	/*
	 * Register the callback in this function so that the stylesheet is registered after remove_all_styles().
	 *
	 * Also, register it at wp_print_scripts instead of wp_print_styles, so that it gets printed _after_
	 * normalize.min.css.
	 */
	add_action( 'wp_print_scripts', __NAMESPACE__ . '\print_saved_styles' );
}

/**
 * Print the saved custom badge CSS
 */
function print_saved_styles() {
	if ( ! is_badges_preview() ) {
		return;
	}

	?>

	<style id="camptix-html-badges-css" type="text/css">
		<?php echo esc_html( get_option( 'cbg_badge_css' ) ); ?>
	</style>

	<?php
}
