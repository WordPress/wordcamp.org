<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the amounts entered on a Multi-Event Sponsor agreement.
 *
 * @group multi-event-sponsors
 */
class Test_MES_Agreement_Amounts extends WP_UnitTestCase {
	/**
	 * The root blog this class provisioned, if it wasn't already present.
	 *
	 * @var int|null
	 */
	protected static $created_root_blog;

	/**
	 * Provision central, where the `mes` posts live. See Test_MES_Push_To_Active_Camps.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			self::$created_root_blog = $factory->blog->create( array(
				'blog_id'    => WORDCAMP_ROOT_BLOG_ID,
				'network_id' => defined( 'WORDCAMP_NETWORK_ID' ) ? WORDCAMP_NETWORK_ID : 1,
			) );
		}
	}

	/**
	 * Remove the root blog this class created.
	 */
	public static function wpTearDownAfterClass() {
		if ( self::$created_root_blog ) {
			wp_delete_site( self::$created_root_blog );
			self::$created_root_blog = null;
		}
	}

	/**
	 * Run on central.
	 */
	public function set_up() {
		parent::set_up();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
	}

	/**
	 * Back to the starting blog.
	 */
	public function tear_down() {
		restore_current_blog();

		parent::tear_down();
	}

	/**
	 * A row that passes every check, with $overrides applied.
	 *
	 * @param array $overrides
	 *
	 * @return array
	 */
	protected function valid_row( array $overrides = array() ) {
		return array_merge(
			array(
				'amount'   => '1000',
				'currency' => 'USD',
				'start'    => '2027-01-01',
				'end'      => '2027-03-31',
				'group_id' => '0',
				'note'     => '',
			),
			$overrides
		);
	}

	/**
	 * A valid row comes back clean and typed.
	 */
	public function test_sanitize_rows_keeps_a_valid_row() {
		$rows = MES_Agreement_Amounts::sanitize_rows( array(
			array(
				'amount'   => '12000.5',
				'currency' => 'eur',
				'start'    => '2027-01-01',
				'end'      => '2027-12-31',
				'group_id' => '0',
				'note'     => ' Q1 <b>invoice</b> ',
			),
		) );

		$this->assertSame(
			array(
				array(
					'amount'   => 12000.5,
					'currency' => 'EUR',
					'start'    => '2027-01-01',
					'end'      => '2027-12-31',
					'group_id' => 0,
					'note'     => 'Q1 invoice',
					'error'    => '',
				),
			),
			$rows
		);
	}

	/**
	 * Clearing a row's amount removes the row; it isn't an error.
	 */
	public function test_sanitize_rows_skips_rows_with_a_blank_amount() {
		$this->assertSame(
			array(),
			MES_Agreement_Amounts::sanitize_rows( array(
				array(
					'amount'   => '  ',
					'currency' => 'USD',
					'start'    => '2027-01-01',
					'end'      => '2027-03-31',
				),
			) )
		);
	}

	/**
	 * A row that fails a check is kept, with the reason, so nothing typed is lost.
	 *
	 * @dataProvider data_invalid_rows
	 *
	 * @param array  $overrides Changes to a valid row.
	 * @param string $error     The reason expected.
	 */
	public function test_sanitize_rows_keeps_an_invalid_row_with_its_reason( $overrides, $error ) {
		$rows = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( $overrides ) ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( $error, $rows[0]['error'] );
	}

	/**
	 * Rows that fail one check each.
	 *
	 * @return array
	 */
	public function data_invalid_rows() {
		return array(
			'zero amount'         => array( array( 'amount' => '0' ), 'Enter an amount above 0.' ),
			'text amount'         => array( array( 'amount' => 'abc' ), 'Enter an amount above 0.' ),
			'no currency'         => array( array( 'currency' => '' ), 'Pick a currency.' ),
			'unknown currency'    => array( array( 'currency' => 'EURO' ), 'Pick a currency.' ),
			'no start date'       => array( array( 'start' => '' ), 'Enter a start and an end date.' ),
			'impossible date'     => array( array( 'start' => '2027-02-30' ), 'Enter a start and an end date.' ),
			'end before start'    => array( array( 'end' => '2026-12-31' ), 'The end date is before the start date.' ),
			'group doesnt exist'  => array( array( 'group_id' => '999999' ), 'That sponsor group no longer exists.' ),
		);
	}

	/**
	 * A row can be scoped to a sponsor group that exists.
	 */
	public function test_sanitize_rows_accepts_an_existing_group() {
		$group = wp_insert_term( 'India', MES_Sponsor_Group::TAXONOMY_SLUG );
		$rows  = MES_Agreement_Amounts::sanitize_rows( array( $this->valid_row( array( 'group_id' => (string) $group['term_id'] ) ) ) );

		$this->assertSame( (int) $group['term_id'], $rows[0]['group_id'] );
		$this->assertSame( '', $rows[0]['error'] );
	}

	/**
	 * Rows come back in date order, whatever order they were entered in.
	 */
	public function test_sanitize_rows_sorts_by_start_date() {
		$rows = MES_Agreement_Amounts::sanitize_rows( array(
			$this->valid_row( array( 'start' => '2027-07-01', 'end' => '2027-09-30' ) ),
			$this->valid_row( array( 'start' => '2027-01-01', 'end' => '2027-03-31' ) ),
		) );

		$this->assertSame( array( '2027-01-01', '2027-07-01' ), wp_list_pluck( $rows, 'start' ) );
	}

	/**
	 * Anything that isn't a list of rows gives no rows.
	 */
	public function test_sanitize_rows_ignores_non_array_input() {
		$this->assertSame( array(), MES_Agreement_Amounts::sanitize_rows( 'x' ) );
		$this->assertSame( array(), MES_Agreement_Amounts::sanitize_rows( array( 'x' ) ) );
	}

	/**
	 * The saved rows are read back sanitized.
	 */
	public function test_get_rows_reads_the_saved_meta() {
		$mes_id = self::factory()->post->create( array( 'post_type' => MES_Sponsor::POST_TYPE_SLUG ) );

		update_post_meta( $mes_id, MES_Agreement_Amounts::META_KEY, array( $this->valid_row( array( 'currency' => 'usd' ) ) ) );

		$rows = MES_Agreement_Amounts::get_rows( $mes_id );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'USD', $rows[0]['currency'] );
		$this->assertSame( 1000.0, $rows[0]['amount'] );
	}
}
