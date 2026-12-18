<?php
/**
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Report;
defined( 'WPINC' ) || die();

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use WordCamp\Reports\Utility\Date_Range;
use WordCamp\Utilities\Currency_XRT_Client;
use WordPressdotorg\MU_Plugins\Utilities\Export_CSV;
use const WordCamp\Reports\CAPABILITY;
use function WordCamp\Reports\get_views_dir_path;
use function WordCamp\Reports\Validation\validate_date_range;

/**
 * Class Sponsor_ROI
 *
 * Joins sponsor spend (Sponsor Invoices) with event reach (registered + checked-in attendee
 * counts), rolled up across each sponsor's portfolio (their Multi-Event Sponsor agreement).
 * Aggregates only — no new tracking.
 *
 * @package WordCamp\Reports\Report
 */
class Sponsor_ROI extends Base {
	/**
	 * Invoice statuses that count toward spend, default mode: paid only.
	 *
	 * @var array
	 */
	const COUNTED_STATUSES_PAID = array( 'wcbsi_paid' );

	/**
	 * Bump when the shape or meaning of the cached rows changes, so rows cached by an older
	 * version aren't served after a deploy. 2: tiers read on Central, names decoded (#2193).
	 * 3: "measured" needs a minimum share checked in (#1946).
	 * 4: flagship posts linked case by case (#1946).
	 */
	const CACHE_VERSION = 4;

	/**
	 * The share of registered attendees that must be checked in for a camp's attendance
	 * to count as measured. Filterable with `wordcamp_reports_sponsor_roi_min_checkin_share`.
	 *
	 * @var float
	 */
	const DEFAULT_MIN_CHECKIN_SHARE = 0.25;

	/**
	 * Invoice statuses that count toward spend when including sent invoices.
	 *
	 * @var array
	 */
	const COUNTED_STATUSES_PAID_SENT = array( 'wcbsi_paid', 'wcbsi_approved' );

	/**
	 * The currency that all spend amounts are normalized to.
	 *
	 * @var string
	 */
	const BASE_CURRENCY = 'USD';

	/**
	 * Sponsor country meta key.
	 *
	 * @var string
	 */
	const COUNTRY_META = '_wcpt_sponsor_country';

	/**
	 * Meta on a Multi-Event Sponsor agreement (a `mes` post on central): the amounts entered for it.
	 *
	 * Written by `MES_Agreement_Amounts` in multi-event-sponsors; see its `sanitize_rows()` for the
	 * row shape. Read here as raw meta, so the report doesn't depend on that plugin.
	 *
	 * @var string
	 */
	const AGREEMENT_AMOUNTS_META = '_mes_agreement_amounts';

	/**
	 * Meta on a camp's sponsor post: the agreement it was linked to case by case, for this report.
	 *
	 * Written by `wp mes link-sponsor` (`MES_Link_Sponsor` in multi-event-sponsors) for a post that
	 * isn't a pushed copy, such as a flagship's own sponsor post. A pushed copy has `_mes_id`.
	 *
	 * @var string
	 */
	const LINKED_AGREEMENT_META = '_mes_roi_agreement_id';

	/**
	 * Network option holding a count of sponsor post links and unlinks.
	 *
	 * Written by `wp mes link-sponsor` (`MES_Link_Sponsor` in multi-event-sponsors). It's part of the
	 * cache key, so a link or unlink shows the next time the report runs, not when the cache expires.
	 *
	 * @var string
	 */
	const LINKS_CHANGED_OPTION = 'mes_roi_links_changed';

	/**
	 * Report name.
	 *
	 * @var string
	 */
	public static $name = 'Sponsor ROI';

	/**
	 * Report slug.
	 *
	 * @var string
	 */
	public static $slug = 'sponsor-roi';

	/**
	 * Report description.
	 *
	 * @var string
	 */
	public static $description = 'Sponsor spend joined with event reach (registered + checked-in), rolled up across each sponsor\'s portfolio.';

	/**
	 * Report methodology.
	 *
	 * @var string
	 */
	public static $methodology = "
		<ol>
			<li>Retrieve the WordCamps whose start date falls within the specified date range (WordCamp Details report), skipping camps without a website.</li>
			<li>On each camp site, list published Sponsor posts. For each sponsor, sum their Sponsor Invoice amounts — paid invoices only by default — grouped by currency, and normalize to USD at the event-date exchange rate.</li>
			<li>Add the amounts entered on each Multi-Event Sponsor agreement whose dates overlap the date range, prorated by day and normalized to USD at each amount's start date. They are added to the agreement's portfolio, not to any one event.</li>
			<li>Count the camp's reach: published attendee records (registered) and attendees marked as attended via CampTix check-in (checked in). When fewer than 25% of registered attendees (by default) were checked in, check-in probably wasn't really used there, so the camp is flagged 'attendance not measured' and both its check-ins and its spend are left out of cost per checked-in attendee rather than counted.</li>
			<li>Roll the per-camp rows up into one portfolio per Multi-Event Sponsor agreement (sponsors without an agreement stay as single-camp rows) and compute cost per registered / checked-in attendee.</li>
		</ol>
	";

	/**
	 * Report group.
	 *
	 * @var string
	 */
	public static $group = 'wordcamp';

	/**
	 * The date range that defines the scope of the report data.
	 *
	 * @var null|Date_Range
	 */
	public $range = null;

	/**
	 * Optional Multi-Event Sponsor agreement filter (0 = all).
	 *
	 * @var int
	 */
	public $mes_id = 0;

	/**
	 * Exchange-rate client. Settable for tests.
	 *
	 * @var Currency_XRT_Client|object|null
	 */
	public $xrt = null;

	/**
	 * Memoized camp list from the WordCamp Details report.
	 *
	 * @var array|null
	 */
	protected $wordcamps = null;

	/**
	 * The share of registered attendees that must be checked in for attendance to count as measured.
	 *
	 * @var float
	 */
	protected $min_checkin_share = self::DEFAULT_MIN_CHECKIN_SHARE;

	/**
	 * Data fields that can be visible in a public context.
	 *
	 * @var array An associative array of key/default value pairs.
	 */
	protected $public_data_fields = array(
		'rollup_key'          => '',
		'mes_id'              => 0,
		'wordcamp_id'         => 0,
		'wordcamp_name'       => '',
		'event_date'          => '',
		'sponsor_name'        => '',
		'tier'                => '',
		'website'             => '',
		'country'             => '',
		'first_time'          => '',
		'registered'          => 0,
		'attended'            => 0,
		'attendance_measured' => false,
	);

	/**
	 * Data fields that should only be visible in a private context.
	 *
	 * @var array An associative array of key/default value pairs.
	 */
	protected $private_data_fields = array(
		'site_id'     => 0,
		'sponsor_id'  => 0,
		'spend_usd'   => 0.0,
		'has_invoice' => false,
	);

	/**
	 * Sponsor_ROI constructor.
	 *
	 * @param string $start_date The start of the date range for the report.
	 * @param string $end_date   The end of the date range for the report.
	 * @param int    $mes_id     Optional. Filter the report to one MES agreement.
	 * @param array  $options    Optional. Additional report parameters. See Base::__construct
	 *                          and the functions in WordCamp\Reports\Validation for the full set.
	 */
	public function __construct( $start_date, $end_date, $mes_id = 0, array $options = array() ) {
		parent::__construct( $options );

		$this->mes_id = absint( $mes_id );

		/**
		 * Filter the share of registered attendees that must be checked in for a camp's
		 * attendance to count as measured in the Sponsor ROI report.
		 *
		 * @param float $min_checkin_share Between 0 and 1. Default 0.25.
		 */
		$min_checkin_share       = (float) apply_filters( 'wordcamp_reports_sponsor_roi_min_checkin_share', self::DEFAULT_MIN_CHECKIN_SHARE );
		$this->min_checkin_share = min( 1.0, max( 0.0, $min_checkin_share ) );

		try {
			$this->range = validate_date_range( $start_date, $end_date, $options );
		} catch ( Exception $e ) {
			$this->error->add(
				self::$slug . '-date-error',
				$e->getMessage()
			);
		}
	}

	/**
	 * Generate a cache key.
	 *
	 * The base key only varies by report slug and public/private context; without
	 * the range and filters in the key, a 2024 run would serve cached 2025 data.
	 *
	 * @return string
	 */
	protected function get_cache_key() {
		$cache_key_segments = array(
			parent::get_cache_key(),
			'v' . self::CACHE_VERSION,
			'links-' . (int) get_site_option( self::LINKS_CHANGED_OPTION, 0 ),
			$this->range->generate_cache_key_segment(),
		);

		if ( $this->mes_id ) {
			$cache_key_segments[] = 'mes-' . $this->mes_id;
		}

		if ( ! empty( $this->options['include_sent_invoices'] ) ) {
			$cache_key_segments[] = '+sent';
		}

		if ( self::DEFAULT_MIN_CHECKIN_SHARE !== $this->min_checkin_share ) {
			$cache_key_segments[] = 'checkin-' . $this->min_checkin_share;
		}

		return implode( '_', $cache_key_segments );
	}

	/**
	 * Generate a cache expiration interval.
	 *
	 * @return int A time interval in seconds.
	 */
	protected function get_cache_expiration() {
		return $this->range->generate_cache_duration( parent::get_cache_expiration() );
	}

	/**
	 * Query and parse the data for the report.
	 *
	 * Emits one raw row per sponsor per camp. Reach counts are whole-event
	 * numbers repeated on every sponsor row for that camp — the audience the
	 * sponsor's placement reached, not a per-sponsor figure.
	 *
	 * @return array
	 */
	public function get_data() {
		// Bail if there are errors.
		if ( ! empty( $this->error->get_error_messages() ) ) {
			return array();
		}

		// Maybe use cached data.
		$cached = $this->maybe_get_cached_data();
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$camp_rows = array();
		$wordcamps = $this->get_wordcamps();

		foreach ( $wordcamps as $wordcamp_id => $info ) {
			$valid = $this->resolve_wordcamp( $wordcamp_id );

			if ( ! $valid ) {
				continue; // Skip camps without a usable subsite.
			}

			$event_date = $info['Start Date (YYYY-mm-dd)']
				? gmdate( 'Y-m-d', (int) $info['Start Date (YYYY-mm-dd)'] )
				: '';

			$camp_rows[] = $this->get_camp_sponsors( $valid->site_id, $valid->post_id, $info['Name'], $event_date );
		}

		$data = $camp_rows ? array_merge( ...$camp_rows ) : array();

		$data = $this->filter_data_fields( $data );

		// A failed exchange-rate lookup counts that spend as 0 and records an error. Caching
		// those rows would serve them for up to a week with no error, so only cache clean runs.
		if ( empty( $this->error->get_error_messages() ) ) {
			$this->maybe_cache_data( $data );
		}

		return $data;
	}

	/**
	 * Get the list of WordCamps in the date range from the WordCamp Details report.
	 *
	 * @return array Camp post ID => array with ID, Name, URL, Start Date, Status.
	 */
	protected function get_wordcamps() {
		if ( is_array( $this->wordcamps ) ) {
			return $this->wordcamps;
		}

		$details_report = new WordCamp_Details( $this->range, array(), false, array( 'public' => false ) );

		if ( ! empty( $details_report->error->get_error_messages() ) ) {
			$this->error = $this->merge_errors( $this->error, $details_report->error );

			return array();
		}

		$wordcamps = array_filter(
			$details_report->get_data(),
			function ( $wordcamp ) {
				return ! empty( $wordcamp['URL'] );
			}
		);

		$this->wordcamps = array_reduce(
			$wordcamps,
			function ( $carry, $item ) {
				$keep = array(
					'ID'                      => '',
					'Name'                    => '',
					'URL'                     => '',
					'Start Date (YYYY-mm-dd)' => '',
					'Status'                  => '',
				);

				$carry[ $item['ID'] ] = array_intersect_key( $item, $keep );

				return $carry;
			},
			array()
		);

		return $this->wordcamps;
	}

	/**
	 * Resolve a WordCamp post ID to its site/post ID pair, or null when unusable.
	 *
	 * @param int $wordcamp_id WordCamp post ID on the central site.
	 *
	 * @return object|null Object with site_id and post_id properties, or null.
	 */
	protected function resolve_wordcamp( $wordcamp_id ) {
		try {
			return \WordCamp\Reports\Validation\validate_wordcamp_id( $wordcamp_id );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Gather one raw row per sponsor on a single camp subsite.
	 *
	 * @param int    $site_id       The camp's subsite blog ID.
	 * @param int    $wordcamp_id   The WordCamp post ID on the central site.
	 * @param string $wordcamp_name The camp's name.
	 * @param string $event_date    The camp's start date, 'Y-m-d'.
	 *
	 * @return array
	 */
	protected function get_camp_sponsors( $site_id, $wordcamp_id, $wordcamp_name, $event_date ) {
		$rows           = array();
		$count_statuses = $this->get_counted_statuses();

		switch_to_blog( $site_id );

		$sponsor_query = array(
			'post_type'      => 'wcb_sponsor',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
		);

		if ( $this->mes_id ) {
			$sponsor_query['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'   => '_mes_id',
					'value' => $this->mes_id,
				),
				array(
					'key'   => self::LINKED_AGREEMENT_META,
					'value' => $this->mes_id,
				),
			);
		}

		$sponsors = get_posts( $sponsor_query );

		if ( empty( $sponsors ) ) {
			restore_current_blog();

			return $rows;
		}

		$reach = $this->get_camp_reach();

		foreach ( $sponsors as $sponsor ) {
			$mes_id = absint( get_post_meta( $sponsor->ID, '_mes_id', true ) );

			if ( ! $mes_id ) {
				$mes_id = absint( get_post_meta( $sponsor->ID, self::LINKED_AGREEMENT_META, true ) );
			}

			$totals = $this->get_sponsor_invoice_totals( $sponsor->ID, $count_statuses );

			$spend_usd = 0.0;
			foreach ( $totals as $currency => $amount ) {
				$spend_usd += $this->to_base_currency( $amount, $currency, $event_date );
			}

			$levels       = $this->get_sponsor_level_names( $sponsor->ID );
			$company_name = (string) get_post_meta( $sponsor->ID, '_wcpt_sponsor_company_name', true );

			$rows[] = array(
				'rollup_key'          => $mes_id ? (string) $mes_id : "local-{$site_id}-{$sponsor->ID}",
				'mes_id'              => $mes_id,
				'wordcamp_id'         => (int) $wordcamp_id,
				'site_id'             => (int) $site_id,
				'wordcamp_name'       => self::decode( $wordcamp_name ),
				'event_date'          => (string) $event_date,
				'sponsor_id'          => (int) $sponsor->ID,
				'sponsor_name'        => self::decode( '' !== $company_name ? $company_name : $sponsor->post_title ),
				'tier'                => $levels ? self::decode( $levels[0] ) : '',
				'website'             => (string) get_post_meta( $sponsor->ID, '_wcpt_sponsor_website', true ),
				'country'             => (string) get_post_meta( $sponsor->ID, self::COUNTRY_META, true ),
				'first_time'          => (string) get_post_meta( $sponsor->ID, '_wcb_sponsor_first_time', true ),
				'spend_usd'           => $spend_usd,
				'has_invoice'         => ! empty( $totals ),
				'registered'          => $reach['registered'],
				'attended'            => $reach['attended'],
				'attendance_measured' => $reach['measured'],
			);
		}

		restore_current_blog();

		return $rows;
	}

	/**
	 * A sponsor's level names, read straight from the term tables.
	 *
	 * The report runs on Central and switches into each camp, but `wcb_sponsor_level` is only
	 * registered on camp sites (`wc-post-types` returns early on Central), so the term API
	 * answers `invalid_taxonomy` here. Sorted by name, as `wp_get_post_terms()` did.
	 *
	 * Must be called within switch_to_blog() of the sponsor's subsite.
	 *
	 * @param int $sponsor_id The `wcb_sponsor` post ID.
	 *
	 * @return string[]
	 */
	protected function get_sponsor_level_names( $sponsor_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The term API can't be used for a taxonomy that isn't registered on this site; the report caches its own results.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.name
				FROM {$wpdb->terms} AS t
				INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_id = t.term_id
				INNER JOIN {$wpdb->term_relationships} AS tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE tt.taxonomy = %s AND tr.object_id = %d
				ORDER BY t.name ASC",
				'wcb_sponsor_level',
				$sponsor_id
			)
		);
	}

	/**
	 * Turn a stored name back into plain text.
	 *
	 * Post titles and term names are stored HTML-encoded (`&amp;`). The CSV wants plain text,
	 * and the HTML view escapes on output, so encoded names showed up as `&amp;` in both.
	 *
	 * @param string $text
	 *
	 * @return string
	 */
	protected static function decode( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Counted invoice statuses, honoring the include-sent option.
	 *
	 * @return array
	 */
	protected function get_counted_statuses() {
		return ! empty( $this->options['include_sent_invoices'] )
			? self::COUNTED_STATUSES_PAID_SENT
			: self::COUNTED_STATUSES_PAID;
	}

	/**
	 * Compile the raw rows into per-portfolio totals and ratios.
	 *
	 * Camps where attendance wasn't measured contribute to `registered` but not
	 * to `attended` — unknown is not zero — and are counted in `unmeasured_camps`
	 * so the display layer can caveat the cost-per-attended ratio. Their spend is
	 * left out of `measured_spend_usd` too, so cost per checked-in attendee only
	 * divides the spend of camps whose check-ins it counts.
	 *
	 * Agreement amounts (see get_agreement_totals()) add to their portfolio's
	 * `spend_usd`, next to the camp invoices in `invoice_spend_usd`. They aren't billed
	 * per camp, so for cost per checked-in attendee they're split by registered
	 * attendees: only the measured camps' share (`measured_registered / registered`)
	 * goes into `measured_spend_usd`. An agreement with amounts but no camp rows still
	 * gets a portfolio, so the money doesn't go missing.
	 *
	 * A portfolio is named after its first sponsor post, unless the agreement totals name the
	 * agreement: then the agreement's title wins, so a flagship's own post linked case by case
	 * can't head the agreement's portfolio.
	 *
	 * A camp's reach is counted once per portfolio, even when it has more than one of the
	 * agreement's sponsor posts (a pushed copy and a post linked case by case). Their spend is
	 * added up.
	 *
	 * @param array $data             The data to compile.
	 * @param array $agreement_totals Optional. From get_agreement_totals().
	 *
	 * @return array
	 */
	public function compile_report_data( array $data, array $agreement_totals = array() ) {
		$portfolios = array();
		$counted    = array(); // Camps whose reach a portfolio already has: portfolio key => wordcamp_id => true.

		foreach ( $data as $row ) {
			$key      = $row['rollup_key'];
			$spend    = $row['spend_usd'] ?? 0.0; // Private field, absent in a public context.
			$measured = ! empty( $row['attendance_measured'] );

			if ( ! isset( $portfolios[ $key ] ) ) {
				$portfolios[ $key ] = self::empty_portfolio( $row['sponsor_name'], $row['mes_id'] );
			}

			$portfolios[ $key ]['camps'][]                      = $row;
			$portfolios[ $key ]['tiers'][ $row['wordcamp_id'] ] = $row['tier'];
			$portfolios[ $key ]['totals']['invoice_spend_usd'] += $spend;

			if ( $measured ) {
				$portfolios[ $key ]['totals']['measured_spend_usd'] += $spend;
			}

			if ( isset( $counted[ $key ][ $row['wordcamp_id'] ] ) ) {
				continue;
			}

			$counted[ $key ][ $row['wordcamp_id'] ] = true;

			$portfolios[ $key ]['totals']['registered'] += $row['registered'];
			++$portfolios[ $key ]['totals']['camp_count'];

			if ( $measured ) {
				$portfolios[ $key ]['totals']['attended']            += $row['attended'];
				$portfolios[ $key ]['totals']['measured_registered'] += $row['registered'];
			} else {
				++$portfolios[ $key ]['totals']['unmeasured_camps'];
			}
		}

		foreach ( $agreement_totals as $mes_id => $agreement ) {
			$key = (string) $mes_id;

			if ( ! isset( $portfolios[ $key ] ) ) {
				$portfolios[ $key ] = self::empty_portfolio( $agreement['sponsor_name'], (int) $mes_id );
			}

			$portfolios[ $key ]['sponsor_name']                 = $agreement['sponsor_name'];
			$portfolios[ $key ]['totals']['agreement_usd']      = (float) $agreement['amount_usd'];
			$portfolios[ $key ]['totals']['agreement_prorated'] = (bool) $agreement['prorated'];
			$portfolios[ $key ]['totals']['agreement_skipped']  = (int) ( $agreement['skipped'] ?? 0 );
		}

		foreach ( $portfolios as &$portfolio ) {
			$totals     = &$portfolio['totals'];
			$registered = $totals['registered'];
			$attended   = $totals['attended'];

			$totals['spend_usd'] = $totals['invoice_spend_usd'] + $totals['agreement_usd'];

			if ( $registered > 0 ) {
				$totals['measured_spend_usd'] += $totals['agreement_usd'] * $totals['measured_registered'] / $registered;
			}

			$portfolio['ratios']['cost_per_registered'] = $registered > 0 ? $totals['spend_usd'] / $registered : null;
			$portfolio['ratios']['cost_per_attended']   = $attended > 0 ? $totals['measured_spend_usd'] / $attended : null;

			unset( $totals );
		}
		unset( $portfolio );

		return $portfolios;
	}

	/**
	 * A portfolio with nothing counted yet.
	 *
	 * @param string $sponsor_name
	 * @param int    $mes_id       0 for a sponsorship without an agreement.
	 *
	 * @return array
	 */
	protected static function empty_portfolio( $sponsor_name, $mes_id ) {
		return array(
			'sponsor_name' => $sponsor_name,
			'mes_id'       => $mes_id,
			'camps'        => array(),
			'tiers'        => array(),
			'totals'       => array(
				'spend_usd'           => 0.0,
				'invoice_spend_usd'   => 0.0,
				'agreement_usd'       => 0.0,
				'agreement_prorated'  => false,
				'agreement_skipped'   => 0,
				'measured_spend_usd'  => 0.0,
				'registered'          => 0,
				'measured_registered' => 0,
				'attended'            => 0,
				'camp_count'          => 0,
				'unmeasured_camps'    => 0,
			),
			'ratios'       => array(
				'cost_per_registered' => null,
				'cost_per_attended'   => null,
			),
		);
	}

	/**
	 * The amounts entered on each agreement, prorated to the date range and converted to USD.
	 *
	 * Global sponsorships aren't billed per camp, so these amounts belong to the agreement's
	 * portfolio as a whole, never to one camp's row. They're read fresh on every run rather
	 * than cached with the camp rows, so an edited amount shows up at once.
	 *
	 * A row whose dates reach outside the range counts only the days inside it. Each row is
	 * converted at the rate on its start date. Rows saved with an error don't count, but they're
	 * counted in `skipped`, so the report can say so instead of the money silently going missing.
	 *
	 * @return array {
	 *     Keyed by `mes` post ID; empty in a public context. An agreement with no row in the
	 *     range is left out, unless some of its rows have errors.
	 *
	 *     @type string $sponsor_name The agreement's title, decoded.
	 *     @type float  $amount_usd
	 *     @type bool   $prorated     True when any row counted only in part.
	 *     @type int    $skipped      How many rows have errors and don't count.
	 * }
	 */
	public function get_agreement_totals(): array {
		if ( false !== ( $this->options['public'] ?? true ) || ! $this->range ) {
			return array();
		}

		$switched = false;

		if ( (int) WORDCAMP_ROOT_BLOG_ID !== get_current_blog_id() ) {
			$switched = switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		}

		$query = array(
			'post_type'      => 'mes',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'meta_key'       => self::AGREEMENT_AMOUNTS_META,
		);

		if ( $this->mes_id ) {
			$query['include'] = array( $this->mes_id );
		}

		$agreements = array();

		foreach ( get_posts( $query ) as $agreement ) {
			$agreements[ $agreement->ID ] = array(
				'sponsor_name' => self::decode( $agreement->post_title ),
				'rows'         => get_post_meta( $agreement->ID, self::AGREEMENT_AMOUNTS_META, true ),
			);
		}

		if ( $switched ) {
			restore_current_blog();
		}

		$totals = array();

		foreach ( $agreements as $mes_id => $agreement ) {
			$amount_usd = 0.0;
			$prorated   = false;
			$counted    = false;
			$skipped    = 0;

			foreach ( (array) $agreement['rows'] as $row ) {
				if ( ! self::is_valid_agreement_row( $row ) ) {
					++$skipped;
					continue;
				}

				$share = self::overlap_share( $row['start'], $row['end'], $this->range );

				if ( $share <= 0 ) {
					continue;
				}

				$counted     = true;
				$prorated    = $prorated || $share < 1;
				$amount_usd += $this->to_base_currency( (float) $row['amount'] * $share, $row['currency'], $row['start'] );
			}

			if ( $counted || $skipped ) {
				$totals[ $mes_id ] = array(
					'sponsor_name' => $agreement['sponsor_name'],
					'amount_usd'   => $amount_usd,
					'prorated'     => $prorated,
					'skipped'      => $skipped,
				);
			}
		}

		return $totals;
	}

	/**
	 * Check that a stored agreement row can count: no error, an amount, a currency and real dates.
	 *
	 * The plugin that saves the rows checks them too; this guards against anything else in the meta.
	 *
	 * @param mixed $row
	 *
	 * @return bool
	 */
	protected static function is_valid_agreement_row( $row ) {
		if ( ! is_array( $row ) || '' !== ( $row['error'] ?? '' ) ) {
			return false;
		}

		if ( ! is_numeric( $row['amount'] ?? null ) || (float) $row['amount'] <= 0 ) {
			return false;
		}

		if ( ! is_string( $row['currency'] ?? null ) || '' === $row['currency'] ) {
			return false;
		}

		foreach ( array( 'start', 'end' ) as $key ) {
			$date = is_string( $row[ $key ] ?? null ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $row[ $key ] ) : false;

			if ( ! $date || $date->format( 'Y-m-d' ) !== $row[ $key ] ) {
				return false;
			}
		}

		return $row['end'] >= $row['start'];
	}

	/**
	 * The share of a row's days that fall inside the date range, counting both ends.
	 *
	 * @param string     $start 'Y-m-d', the row's first day.
	 * @param string     $end   'Y-m-d', the row's last day.
	 * @param Date_Range $range The report's range. Its end is 23:59:59, so that day counts whole.
	 *
	 * @return float Between 0 and 1.
	 */
	protected static function overlap_share( string $start, string $end, Date_Range $range ): float {
		$utc         = new DateTimeZone( 'UTC' );
		$row_start   = DateTimeImmutable::createFromFormat( '!Y-m-d', $start, $utc );
		$row_end     = DateTimeImmutable::createFromFormat( '!Y-m-d', $end, $utc );
		$range_start = DateTimeImmutable::createFromFormat( '!Y-m-d', $range->start->format( 'Y-m-d' ), $utc );
		$range_end   = DateTimeImmutable::createFromFormat( '!Y-m-d', $range->end->format( 'Y-m-d' ), $utc );

		if ( ! $row_start || ! $row_end || $row_end < $row_start ) {
			return 0.0;
		}

		$from = max( $row_start, $range_start );
		$to   = min( $row_end, $range_end );

		if ( $to < $from ) {
			return 0.0;
		}

		$row_days     = $row_start->diff( $row_end )->days + 1;
		$overlap_days = $from->diff( $to )->days + 1;

		return min( 1.0, $overlap_days / $row_days );
	}

	/**
	 * Sum a sponsor's invoice amounts, grouped by currency, filtered by status.
	 *
	 * Must be called within switch_to_blog() of the sponsor's subsite.
	 *
	 * @param int   $sponsor_id     Local wcb_sponsor post ID.
	 * @param array $count_statuses Invoice post statuses that count toward spend.
	 *
	 * @return array Map of currency code => summed amount (float).
	 */
	protected function get_sponsor_invoice_totals( $sponsor_id, array $count_statuses ) {
		$totals = array();

		$invoices = get_posts( array(
			'post_type'      => 'wcb_sponsor_invoice',
			'post_status'    => $count_statuses,
			'posts_per_page' => -1,
			'meta_key'       => '_wcbsi_sponsor_id',
			'meta_value'     => absint( $sponsor_id ),
		) );

		foreach ( $invoices as $invoice ) {
			// WP_Query silently drops statuses that aren't registered in the current
			// context, which makes the query fail OPEN (returns every status). Re-check
			// in PHP so an unregistered status can never inflate spend.
			if ( ! in_array( $invoice->post_status, $count_statuses, true ) ) {
				continue;
			}

			$currency = (string) get_post_meta( $invoice->ID, '_wcbsi_currency', true );
			$amount   = floatval( get_post_meta( $invoice->ID, '_wcbsi_amount', true ) );

			if ( '' === $currency ) {
				continue;
			}

			$totals[ $currency ] = ( $totals[ $currency ] ?? 0.0 ) + $amount;
		}

		return $totals;
	}

	/**
	 * Convert an amount to the base currency (USD).
	 *
	 * @param float  $amount   Amount in $currency.
	 * @param string $currency ISO currency code.
	 * @param string $date     'Y-m-d' rate date (the event date).
	 *
	 * @return float Amount in base currency; 0.0 if the currency is unknown, or if the
	 *               rates lookup fails (which is recorded in the report's errors).
	 */
	protected function to_base_currency( $amount, $currency, $date ) {
		if ( self::BASE_CURRENCY === $currency ) {
			return (float) $amount; // convert() has no special case for the base currency.
		}

		if ( null === $this->xrt ) {
			$this->xrt = new Currency_XRT_Client( self::BASE_CURRENCY );
		}

		/*
		 * Look the rate up directly rather than calling convert(). The client keeps one error
		 * object for its lifetime, and once convert() records an unknown currency on it, every
		 * later rate fetch returns that error. This report converts at each camp's own date,
		 * so that would silently zero out spend at every later camp.
		 */
		$rates = $this->xrt->get_rates( $date );

		if ( is_wp_error( $rates ) ) {
			$this->merge_errors( $this->error, $rates );

			return 0.0;
		}

		if ( empty( $rates[ $currency ] ) ) {
			return 0.0; // Unsupported currency; counted as 0, like the other spend reports.
		}

		return (float) $amount / $rates[ $currency ];
	}

	/**
	 * Count registered and checked-in attendees for the current (switched) site.
	 *
	 * `measured` distinguishes "check-in wasn't used at this event" from a real zero,
	 * so events checked in with external tools aren't reported as 100% no-show. A camp
	 * only counts as measured once a minimum share of its attendees were checked in,
	 * so a test scan or a handful of check-ins doesn't make the rest look like no-shows.
	 *
	 * @return array { 'registered' => int, 'attended' => int, 'measured' => bool }
	 */
	protected function get_camp_reach() {
		$registered = new \WP_Query( array(
			'post_type'      => 'tix_attendee',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => false,
		) );

		$attended = new \WP_Query( array(
			'post_type'      => 'tix_attendee',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => 'tix_attended',
			'meta_value'     => '1', // A boolean true lands in the database as the string '1'.
		) );

		$registered_count = (int) $registered->found_posts;
		$attended_count   = (int) $attended->found_posts;

		return array(
			'registered' => $registered_count,
			'attended'   => $attended_count,
			'measured'   => $attended_count > 0 && $attended_count >= $registered_count * $this->min_checkin_share,
		);
	}

	/**
	 * Flat CSV headers (one row per sponsor-per-camp; internal export).
	 *
	 * @return array Map of row key => column label.
	 */
	public function get_data_headers() {
		return array(
			'rollup_key'          => 'Portfolio Key',
			'mes_id'              => 'MES ID',
			'sponsor_name'        => 'Sponsor',
			'wordcamp_name'       => 'WordCamp',
			'event_date'          => 'Event Date',
			'tier'                => 'Tier',
			'spend_usd'           => 'Spend (USD)',
			'has_invoice'         => 'Has Invoice',
			'registered'          => 'Registered',
			'attended'            => 'Checked In',
			'attendance_measured' => 'Attendance Measured',
			'website'             => 'Sponsor Website',
			'country'             => 'Country',
		);
	}

	/**
	 * Render an HTML version of the report output.
	 *
	 * @return void
	 */
	public function render_html() {
		$data       = $this->get_data();
		$agreements = $this->get_agreement_totals();

		if ( ! empty( $this->error->get_error_messages() ) ) {
			$this->render_error_html();

			return;
		}

		$compiled = $this->compile_report_data( $data, $agreements );

		include get_views_dir_path() . 'html/sponsor-roi.php';
	}

	/**
	 * Render the page for this report in the WP Admin.
	 *
	 * @return void
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( CAPABILITY ) ) {
			return;
		}

		$start_date = wp_unslash( $_POST['start-date'] ?? '' );
		$end_date   = wp_unslash( $_POST['end-date'] ?? '' );
		$mes_id     = absint( $_POST['mes-id'] ?? 0 );
		$refresh    = filter_input( INPUT_POST, 'refresh', FILTER_VALIDATE_BOOLEAN );
		$action     = wp_unslash( $_POST['action'] ?? '' );
		$nonce      = wp_unslash( $_POST[ self::$slug . '-nonce' ] ?? '' );

		$report = null;

		if ( 'Show results' === $action
			&& wp_verify_nonce( $nonce, 'run-report' )
			&& current_user_can( CAPABILITY )
		) {
			$options = array(
				'earliest_start' => new DateTime( '2015-01-01' ), // No indexed payment data before 2015.
				'public'         => false,
			);

			if ( $refresh ) {
				$options['flush_cache'] = true;
			}

			$report = new self( $start_date, $end_date, $mes_id, $options );
		}

		include get_views_dir_path() . 'report/sponsor-roi.php';
	}

	/**
	 * Export the report data to a file.
	 *
	 * @return void
	 */
	public static function export_to_file() {
		$start_date = wp_unslash( $_POST['start-date'] ?? '' );
		$end_date   = wp_unslash( $_POST['end-date'] ?? '' );
		$mes_id     = absint( $_POST['mes-id'] ?? 0 );
		$action     = wp_unslash( $_POST['action'] ?? '' );
		$report     = wp_unslash( $_GET['report'] ?? '' );
		$nonce      = wp_unslash( $_POST[ self::$slug . '-nonce' ] ?? '' );

		if ( $report !== self::$slug ) {
			return;
		}
		if ( 'Export CSV' !== $action ) {
			return;
		}
		if ( ! wp_verify_nonce( $nonce, 'run-report' ) || ! current_user_can( CAPABILITY ) ) {
			return;
		}

		$report = new self( $start_date,
			$end_date,
			$mes_id,
			array(
				'earliest_start' => new DateTime( '2015-01-01' ),
				'public'         => false,
			)
		);

		$filename = array( $report::$name, wp_date( 'Y-m-d' ) );

		$exporter = new Export_CSV( array(
			'filename' => $filename,
			'headers'  => array_values( $report->get_data_headers() ),
			'data'     => self::flatten_for_csv( $report->get_data(), array_keys( $report->get_data_headers() ) ),
		) );

		if ( ! empty( $report->error->get_error_messages() ) ) {
			$exporter->error = $report->merge_errors( $report->error, $exporter->error );
		}

		$exporter->emit_file();
	}

	/**
	 * Reduce raw rows to ordered scalar columns for CSV.
	 *
	 * @param array $rows    Raw data rows.
	 * @param array $columns Ordered list of row keys to keep.
	 *
	 * @return array
	 */
	protected static function flatten_for_csv( array $rows, array $columns ) {
		return array_map(
			function ( $row ) use ( $columns ) {
				$out = array();

				foreach ( $columns as $col ) {
					$value = $row[ $col ] ?? '';

					if ( is_bool( $value ) ) {
						$value = $value ? 'Yes' : 'No';
					}

					$out[ $col ] = $value;
				}

				return $out;
			},
			$rows
		);
	}
}
