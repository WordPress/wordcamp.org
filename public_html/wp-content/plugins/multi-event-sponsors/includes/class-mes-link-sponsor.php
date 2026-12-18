<?php
/*
 * Link a camp's sponsor post to a Multi-Event Sponsor agreement, for the Sponsor ROI report only.
 *
 * A Global sponsor that also sponsors a flagship is billed through the flagship's own site, so the
 * flagship's sponsor post is made by its organizers and isn't a copy of the agreement. Linking it,
 * one post at a time (#1946: case by case), lets the report count its invoices in the agreement's
 * portfolio.
 *
 * The link is its own meta key, not `_mes_id`. `_mes_id` marks a pushed copy: Push to Active
 * WordCamps updates such a copy, and the camp's Sponsor Agreement box shows the agreement's PDF
 * instead of the post's own. A flagship's post needs neither.
 *
 * Run via WP-CLI on central:
 *   wp mes link-sponsor --site=<blog id or site URL> --post=<sponsor post id> (--mes=<id> | --unlink) [--dry-run]
 */

class MES_Link_Sponsor {
	public const META_KEY = '_mes_roi_agreement_id';

	/**
	 * Network option counting real links and unlinks. The Sponsor ROI report puts it in its cache
	 * key, so a change shows the next time the report runs instead of when the cache expires.
	 */
	public const LINKS_CHANGED_OPTION = 'mes_roi_links_changed';

	/**
	 * Link a camp's sponsor post to an agreement.
	 *
	 * @param int  $site_id    The camp's site.
	 * @param int  $sponsor_id A `wcb_sponsor` post on that site.
	 * @param int  $mes_id     A `mes` post on central.
	 * @param bool $dry_run    If true, check everything but write nothing.
	 *
	 * @return array { linked: bool, error: string }
	 */
	public static function link( int $site_id, int $sponsor_id, int $mes_id, bool $dry_run = false ): array {
		$error = self::check_sponsor( $site_id, $sponsor_id );

		if ( ! $error && MES_Sponsor::POST_TYPE_SLUG !== self::get_central_post_type( $mes_id ) ) {
			$error = sprintf( 'There is no Multi-Event Sponsor %d.', $mes_id );
		}

		if ( ! $error && 'trash' === self::get_central_post_status( $mes_id ) ) {
			$error = sprintf( 'Agreement %d is in the Trash.', $mes_id );
		}

		$linked_mes_id = 0;

		if ( ! $error ) {
			$pushed_mes_id = absint( self::get_sponsor_meta( $site_id, $sponsor_id, '_mes_id' ) );
			$linked_mes_id = absint( self::get_sponsor_meta( $site_id, $sponsor_id, self::META_KEY ) );

			if ( $pushed_mes_id ) {
				$error = sprintf( 'That sponsor post is already linked to agreement %d by a push.', $pushed_mes_id );
			} elseif ( $linked_mes_id && $linked_mes_id !== $mes_id ) {
				// Moving a link is a decision about two portfolios, so it takes an unlink first.
				$error = sprintf( 'That sponsor post is already linked to agreement %d. Unlink it first with --unlink.', $linked_mes_id );
			}
		}

		if ( $error ) {
			return array(
				'linked' => false,
				'error'  => $error,
			);
		}

		if ( $linked_mes_id === $mes_id ) {
			// Already linked to this agreement: nothing to write.
			return array(
				'linked' => true,
				'error'  => '',
			);
		}

		if ( ! $dry_run ) {
			switch_to_blog( $site_id );
			update_post_meta( $sponsor_id, self::META_KEY, $mes_id );
			restore_current_blog();

			self::bump_links_changed();
		}

		return array(
			'linked' => true,
			'error'  => '',
		);
	}

	/**
	 * Remove a camp's sponsor post's link to an agreement.
	 *
	 * @param int  $site_id    The camp's site.
	 * @param int  $sponsor_id A `wcb_sponsor` post on that site.
	 * @param bool $dry_run    If true, check everything but write nothing.
	 *
	 * @return array { unlinked: bool, error: string }
	 */
	public static function unlink( int $site_id, int $sponsor_id, bool $dry_run = false ): array {
		$error = self::check_sponsor( $site_id, $sponsor_id );

		if ( ! $error && ! self::get_sponsor_meta( $site_id, $sponsor_id, self::META_KEY ) ) {
			$error = "That sponsor post isn't linked to an agreement.";
		}

		if ( $error ) {
			return array(
				'unlinked' => false,
				'error'    => $error,
			);
		}

		if ( ! $dry_run ) {
			switch_to_blog( $site_id );
			delete_post_meta( $sponsor_id, self::META_KEY );
			restore_current_blog();

			self::bump_links_changed();
		}

		return array(
			'unlinked' => true,
			'error'    => '',
		);
	}

	/**
	 * Count a link or unlink, so the Sponsor ROI report's cached results go stale.
	 *
	 * A counter rather than a timestamp: two changes in the same second must still move it.
	 */
	protected static function bump_links_changed(): void {
		update_site_option( self::LINKS_CHANGED_OPTION, (int) get_site_option( self::LINKS_CHANGED_OPTION, 0 ) + 1 );
	}

	/**
	 * Find a site from `--site`: a blog ID, or the site's URL.
	 *
	 * @param string $site
	 *
	 * @return int The blog ID, or 0 when no site has that URL. A number is returned as is.
	 */
	public static function resolve_site( string $site ): int {
		if ( is_numeric( $site ) ) {
			return absint( $site );
		}

		$host = wp_parse_url( $site, PHP_URL_HOST );
		$path = wp_parse_url( $site, PHP_URL_PATH );

		if ( ! $host ) {
			return 0;
		}

		return (int) get_blog_id_from_url( $host, trailingslashit( $path ? $path : '/' ) );
	}

	/**
	 * Check that the site exists and the post on it is a sponsor.
	 *
	 * @param int $site_id
	 * @param int $sponsor_id
	 *
	 * @return string The problem, or ''.
	 */
	protected static function check_sponsor( int $site_id, int $sponsor_id ): string {
		if ( ! get_site( $site_id ) ) {
			return sprintf( 'There is no site %d.', $site_id );
		}

		switch_to_blog( $site_id );
		$post_type = get_post_type( $sponsor_id );
		restore_current_blog();

		if ( 'wcb_sponsor' !== $post_type ) {
			return sprintf( 'Post %d on that site is not a sponsor.', $sponsor_id );
		}

		return '';
	}

	/**
	 * Read a meta value of a sponsor post on its camp's site.
	 *
	 * @param int    $site_id
	 * @param int    $sponsor_id
	 * @param string $key
	 *
	 * @return mixed
	 */
	protected static function get_sponsor_meta( int $site_id, int $sponsor_id, string $key ) {
		switch_to_blog( $site_id );
		$value = get_post_meta( $sponsor_id, $key, true );
		restore_current_blog();

		return $value;
	}

	/**
	 * The status of a post on central.
	 *
	 * @param int $post_id
	 *
	 * @return string|false
	 */
	protected static function get_central_post_status( int $post_id ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$status = get_post_status( $post_id );
		restore_current_blog();

		return $status;
	}

	/**
	 * The post type of a post on central.
	 *
	 * @param int $post_id
	 *
	 * @return string|false
	 */
	protected static function get_central_post_type( int $post_id ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$post_type = get_post_type( $post_id );
		restore_current_blog();

		return $post_type;
	}
}
