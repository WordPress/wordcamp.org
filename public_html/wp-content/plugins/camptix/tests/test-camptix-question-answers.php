<?php

namespace CampTix\Tests;

use CampTix_Plugin;
use ReflectionMethod;
use WordCamp\CampTix_Tweaks\Extra_Fields;

defined( 'WPINC' ) || die();

/**
 * Tests for how ticket question answers are cleaned and read back.
 *
 * @group camptix
 */
class Test_CampTix_Question_Answers extends \WP_UnitTestCase {
	/**
	 * Call CampTix's answer cleanup for a question of the given type.
	 *
	 * @param string $type   The question type.
	 * @param mixed  $answer The submitted answer.
	 *
	 * @return mixed
	 */
	protected function clean( $type, $answer ) {
		/** @var CampTix_Plugin $camptix */
		global $camptix;

		$method = new ReflectionMethod( $camptix, 'clean_question_answer' );
		$method->setAccessible( true );

		return $method->invoke( $camptix, (object) array( 'tix_type' => $type ), $answer );
	}

	/**
	 * Checkbox questions keep each checked value.
	 */
	public function test_checkbox_answer_keeps_its_values() {
		$submitted = array(
			'a' => ' One ',
			'b' => '<b>Two</b>',
			'c' => array( 'x' ),
		);

		$this->assertSame(
			array(
				'a' => 'One',
				'b' => 'Two',
			),
			$this->clean( 'checkbox', $submitted )
		);
	}

	/**
	 * Every other question type holds a single value.
	 *
	 * @dataProvider data_single_value_types
	 *
	 * @param string $type The question type.
	 */
	public function test_single_value_question_takes_one_value( $type ) {
		$this->assertSame( '', $this->clean( $type, array( 'yes' ) ) );
		$this->assertSame( 'yes', $this->clean( $type, ' <i>yes</i> ' ) );
	}

	/**
	 * Question types that hold one value.
	 *
	 * @return array
	 */
	public function data_single_value_types() {
		return array(
			'text'     => array( 'text' ),
			'textarea' => array( 'textarea' ),
			'select'   => array( 'select' ),
			'radio'    => array( 'radio' ),
			'tshirt'   => array( 'tshirt' ),
			'url'      => array( 'url' ),
		);
	}

	/**
	 * The extra fields read their stored value as one value.
	 */
	public function test_extra_field_reads_a_single_value() {
		if ( ! class_exists( Extra_Fields::class ) ) {
			require_once SUT_WPMU_PLUGIN_DIR . '/camptix-tweaks/addons/extra-fields.php';
		}

		// A field of its own, as the WordCamp fields register themselves as CampTix addons when loaded.
		$field = new class() extends Extra_Fields {
			public const SLUG = 'accommodations';

			/**
			 * Set up the options.
			 */
			public function init() {
				$this->question = 'Question';
				$this->options  = array(
					'yes' => 'Yes',
					'no'  => 'No',
				);
			}
		};

		$field->init();

		// The readers only use the post's meta. An attendee post would make CampTix look up the WordCamp on Central.
		$attendee = self::factory()->post->create_and_get();

		update_post_meta( $attendee->ID, 'tix_accommodations', 'yes' );
		$this->assertSame( $field->options['yes'], $field->add_export_column_value( '', $attendee ) );

		update_post_meta( $attendee->ID, 'tix_accommodations', array( 'yes' ) );
		$this->assertSame( '', $field->add_export_column_value( '', $attendee ) );
		$this->assertSame( array(), $field->export_attendee_prop( array(), 'tix_accommodations', 'Label', $attendee ) );
		$this->assertSame( array( 'accommodations' => '' ), $field->populate_attendee_answer( array(), $attendee ) );

		$summary = array();
		$field->summarize( $summary, $attendee );
		$this->assertCount( 1, $summary );
	}
}
