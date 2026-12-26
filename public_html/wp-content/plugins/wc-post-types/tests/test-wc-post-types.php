<?php

namespace WordCamp\WC_Post_Types\Tests;
use WordCamp_Post_Types_Plugin;
use WP_UnitTestCase, WP_UnitTest_Factory;

defined( 'WPINC' ) || die();

/**
 * @group wc-post-types
 */
class Test_WordCamp_New_Site extends WP_UnitTestCase {
	/**
	 * Set up shared fixtures for these tests.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) : void {
		$factory->post->create( array(
			'post_type'  => 'wcb_sponsor',
			'meta_input' => array(
				'_wcpt_sponsor_website' => 'https://godaddy.com/pro',
			),
		) );

		$factory->post->create( array(
			'post_type'  => 'wcb_sponsor',
			'meta_input' => array(
				'_wcpt_sponsor_website' => 'https://www.bluehost.com/',
			),
		) );

		// No website value.
		$factory->post->create( array(
			'post_type' => 'wcb_sponsor',
		) );

		// Empty website value.
		$factory->post->create( array(
			'post_type'  => 'wcb_sponsor',
			'meta_input' => array(
				'_wcpt_sponsor_website' => '',
			),
		) );
	}

	/**
	 * @covers WordCamp_Post_Types_Plugin::add_nofollow_to_sponsor_links
	 * @covers WordCamp_Post_Types_Plugin::get_sponsor_domains
	 *
	 * @dataProvider data_add_nofollow_to_sponsor_links
	 */
	public function test_add_nofollow_to_sponsor_links( string $content, string $expected ) : void {
		$actual = WordCamp_Post_Types_Plugin::add_nofollow_to_sponsor_links( $content );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Test cases for test_add_nofollow_to_sponsor_links().
	 */
	public function data_add_nofollow_to_sponsor_links() : array {
		return array(
			// Based on https://santaclarita.wordcamp.org/2021/sponsor/godaddy-pro/
			'sponsor with existing rel, sponsor with empty rel, non-sponsor' => array(
				'content'  => '<p><strong><a rel="noreferrer noopener" href="https://godaddy.com/pro/hub-dashboard?utm_source=wcglobal_2021_sponsorship&amp;utm_medium=events&amp;utm_campaign=en-us_events_prg_awa_partners_part_open_001" target="_blank">GoDaddy Pro</a></strong> was built by and for website designers and developers. Whether you’re new to web design or growing your existing business, you’ll find free tools, products, guidance, and expert support to help you more efficiently create and maintain beautiful sites — and wow clients!</p>
								<p>this is an extra link that shouldn\'t be changed because it\'s not a sponsor: <a href="https://en.wikipedia.org/wiki/Super_Bock_Arena_-_Pavilh%C3%A3o_Rosa_Mota">venue</a> </p>
								<p>Learn more about <a href="https://godaddy.com/pro/hub-dashboard?utm_source=wcglobal_2021_sponsorship&amp;utm_medium=events&amp;utm_campaign=en-us_events_prg_awa_partners_part_open_001"><strong>GoDaddy Pro</strong></a> today. </p>',
				'expected' => '<p><strong><a href="https://godaddy.com/pro/hub-dashboard?utm_source=wcglobal_2021_sponsorship&amp;utm_medium=events&amp;utm_campaign=en-us_events_prg_awa_partners_part_open_001" target="_blank" rel="noreferrer noopener nofollow">GoDaddy Pro</a></strong> was built by and for website designers and developers. Whether you’re new to web design or growing your existing business, you’ll find free tools, products, guidance, and expert support to help you more efficiently create and maintain beautiful sites — and wow clients!</p>
								<p>this is an extra link that shouldn\'t be changed because it\'s not a sponsor: <a href="https://en.wikipedia.org/wiki/Super_Bock_Arena_-_Pavilh%C3%A3o_Rosa_Mota">venue</a> </p>
								<p>Learn more about <a href="https://godaddy.com/pro/hub-dashboard?utm_source=wcglobal_2021_sponsorship&amp;utm_medium=events&amp;utm_campaign=en-us_events_prg_awa_partners_part_open_001" rel="nofollow"><strong>GoDaddy Pro</strong></a> today. </p>',
			),

			'www.{domain} works for sponsor with canonical domain' => array(
				'content'  => '<p><a href="https://godaddy.com/pro/">GoDaddy Pro</a> lorum ipsum.</p>
								<p>Learn more about <a href="https://www.godaddy.com/pro/">GoDaddy Pro</a> lorum ipsum.</p>',
				'expected' => '<p><a href="https://godaddy.com/pro/" rel="nofollow">GoDaddy Pro</a> lorum ipsum.</p>
								<p>Learn more about <a href="https://www.godaddy.com/pro/" rel="nofollow">GoDaddy Pro</a> lorum ipsum.</p>',
			),

			'canonical domain works for sponsor with www.domain' => array(
				'content'  => '<p><a href="https://bluehost.com/">BlueHost</a> lorum ipsum.</p>
								<p>Learn more about <a href="https://www.bluehost.com/">BlueHost</a> lorum ipsum.</p>',
				'expected' => '<p><a href="https://bluehost.com/" rel="nofollow">BlueHost</a> lorum ipsum.</p>
								<p>Learn more about <a href="https://www.bluehost.com/" rel="nofollow">BlueHost</a> lorum ipsum.</p>',
			),
		);
	}

	/**
	 * @covers WordCamp_Post_Types_Plugin::add_nofollow_to_sponsor_links
	 */
	public function test_content_without_links_skips_sponsor_lookup(): void {
		$content = '<p>No links here, just an <abbr>abbr</abbr>.</p>';
		$before  = get_num_queries();

		$this->assertSame( $content, WordCamp_Post_Types_Plugin::add_nofollow_to_sponsor_links( $content ) );
		$this->assertSame( $before, get_num_queries() );
	}

	/**
	 * The number of queries shouldn't depend on the number of sponsors.
	 *
	 * @covers WordCamp_Post_Types_Plugin::get_sponsor_domains
	 */
	public function test_sponsor_domains_are_not_queried_one_by_one(): void {
		$few = $this->count_sponsor_domain_queries();

		self::factory()->post->create_many(
			10,
			array(
				'post_type'  => 'wcb_sponsor',
				'meta_input' => array(
					'_wcpt_sponsor_website' => 'https://example.net/',
				),
			)
		);

		$this->assertSame( $few, $this->count_sponsor_domain_queries() );
		$this->assertContains( 'www.example.net', WordCamp_Post_Types_Plugin::get_sponsor_domains() );
	}

	/**
	 * Edits made earlier in the same request must be reflected, and drafts must stay out.
	 *
	 * @covers WordCamp_Post_Types_Plugin::get_sponsor_domains
	 */
	public function test_sponsor_domains_follow_edits_in_same_request(): void {
		$sponsor_id = self::factory()->post->create( array(
			'post_type'  => 'wcb_sponsor',
			'meta_input' => array(
				'_wcpt_sponsor_website' => 'https://old.example/',
			),
		) );

		$this->assertContains( 'old.example', WordCamp_Post_Types_Plugin::get_sponsor_domains() );

		update_post_meta( $sponsor_id, '_wcpt_sponsor_website', 'https://new.example/' );
		$domains = WordCamp_Post_Types_Plugin::get_sponsor_domains();
		$this->assertContains( 'new.example', $domains );
		$this->assertNotContains( 'old.example', $domains );

		wp_update_post( array(
			'ID'          => $sponsor_id,
			'post_status' => 'draft',
		) );
		$this->assertNotContains( 'new.example', WordCamp_Post_Types_Plugin::get_sponsor_domains() );
	}

	/**
	 * @covers WordCamp_Post_Types_Plugin::get_sponsor_domains
	 */
	public function test_sponsor_domains_are_per_site(): void {
		$this->assertContains( 'godaddy.com', WordCamp_Post_Types_Plugin::get_sponsor_domains() );

		switch_to_blog( self::factory()->blog->create() );
		$other_site = WordCamp_Post_Types_Plugin::get_sponsor_domains();
		restore_current_blog();

		$this->assertSame( array(), $other_site );
		$this->assertContains( 'godaddy.com', WordCamp_Post_Types_Plugin::get_sponsor_domains() );
	}

	/**
	 * Count the queries needed to look up the sponsor domains with an empty cache.
	 */
	protected function count_sponsor_domain_queries(): int {
		wp_cache_flush();
		get_option( 'home' ); // Load the options outside of the measurement.
		$before = get_num_queries();

		WordCamp_Post_Types_Plugin::get_sponsor_domains();

		return get_num_queries() - $before;
	}
}
