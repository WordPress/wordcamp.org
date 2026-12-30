<?php

defined( 'WPINC' ) || die();

/**
 * Markup of the checkbox question field.
 *
 * @group camptix
 */
class Test_CampTix_Checkbox_Field extends WP_UnitTestCase {
	/**
	 * Render a checkbox question.
	 *
	 * @param array $values   The options to offer.
	 * @param bool  $required Whether an answer is required.
	 *
	 * @return string
	 */
	protected function render( $values, $required ) {
		global $camptix;

		$question = (object) array(
			'ID'         => 1,
			'post_title' => 'Which days?',
			'tix_values' => $values,
		);

		ob_start();
		$camptix->question_field_checkbox( 'days', '', $question, $required );

		return ob_get_clean();
	}

	/**
	 * A required group is marked for the script, without requiring every box.
	 */
	public function test_required_group_requires_one_box_not_all() {
		$html = $this->render( array( 'Friday', 'Saturday' ), true );

		$this->assertStringContainsString( 'tix-require-one', $html );
		$this->assertDoesNotMatchRegularExpression( '/\srequired\b/', $html );
	}

	/**
	 * Optional groups and single boxes are not marked.
	 */
	public function test_optional_group_and_single_box_are_not_marked() {
		$this->assertStringNotContainsString( 'tix-require-one', $this->render( array( 'Friday', 'Saturday' ), false ) );

		$html = $this->render( array( 'Friday' ), true );

		$this->assertStringNotContainsString( 'tix-require-one', $html );
		$this->assertMatchesRegularExpression( '/\srequired\b/', $html );
	}
}
