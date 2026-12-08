<?php

defined( 'WPINC' ) || die();

/**
 * Tests for who can manage ticket questions and e-mail jobs.
 *
 * @covers CampTix_Plugin::register_post_types
 */
class Test_CampTix_Post_Type_Capabilities extends WP_UnitTestCase {
	/**
	 * Questions and e-mail jobs are managed by the same people as tickets.
	 *
	 * @dataProvider data_roles
	 */
	public function test_questions_and_email_jobs_follow_ticket_permissions( string $role, bool $allowed ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		foreach ( array( 'tix_ticket', 'tix_question', 'tix_email' ) as $post_type ) {
			$own_post_id = self::factory()->post->create( array(
				'post_type'   => $post_type,
				'post_status' => 'pending',
				'post_author' => get_current_user_id(),
			) );

			$this->assertSame( $allowed, current_user_can( get_post_type_object( $post_type )->cap->create_posts ), "Create $post_type" );
			$this->assertSame( $allowed, current_user_can( 'edit_post', $own_post_id ), "Edit $post_type" );
			$this->assertSame( $allowed, current_user_can( 'delete_post', $own_post_id ), "Delete $post_type" );
		}
	}

	/**
	 * Roles, and whether they manage tickets.
	 */
	public function data_roles(): array {
		return array(
			'contributor'   => array( 'contributor', false ),
			'editor'        => array( 'editor', false ),
			'administrator' => array( 'administrator', true ),
		);
	}
}
