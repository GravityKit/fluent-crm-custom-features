<?php
/**
 * FluentCRM Advanced Filter: which email links a contact clicked.
 *
 * @package FluentCRM\CustomFeatures
 */

namespace CustomCRM;

/**
 * "Email Link Clicks" Advanced Filter group: contacts who clicked a tracked email link whose
 * address contains one of the given words (clicks in `fc_campaign_url_metrics`, addresses in
 * `fc_url_stores`).
 *
 * Link scanners, which open every link in an email seconds after it arrives, are ignored unless
 * the condition asks to count them: a contact's clicks in one email are a scanner's when they
 * reach SCANNER_MIN_LINKS different links within SCANNER_MAX_SECONDS.
 */
class LinkClickRules {

	/** Provider key: the group name FluentCRM routes to `fluentcrm_contacts_filter_{provider}`. */
	const PROVIDER = 'link_clicks';

	/** Property: the clicked link's address contains one of the words. */
	const PROPERTY_URL_CONTAINS = 'url_contains';

	/** Operator: clicked a matching link, scanner clicks left out. */
	const OPERATOR_CLICKED = 'clicked';

	/** Operator: clicked a matching link, scanner clicks included. */
	const OPERATOR_CLICKED_COUNT_SCANNERS = 'clicked_count_scanners';

	/** Operator: never clicked a matching link; a scanner's click is not a click. */
	const OPERATOR_NOT_CLICKED = 'not_clicked';

	/** Scanner rule: different links clicked in one email... */
	const SCANNER_MIN_LINKS = 3;

	/** ...within this many seconds. */
	const SCANNER_MAX_SECONDS = 10;

	/** Most words one condition takes, so a pasted list can't build an unbounded query. */
	const MAX_WORDS = 50;

	/** Transient prefix for the stored links that match a word list. */
	const URL_CACHE_PREFIX = 'customcrm_link_click_urls_';

	/** Stored links checked again on every lookup, in case a lower ID was saved after a higher one. */
	const URL_RESCAN_OVERLAP = 1000;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'fluentcrm_advanced_filter_options', [ $this, 'addFilterGroup' ], 11, 1 );
		add_action( 'fluentcrm_contacts_filter_' . self::PROVIDER, [ $this, 'applyFilters' ], 10, 2 );
	}

	/**
	 * Add the "Email Link Clicks" group to the Advanced Filter.
	 *
	 * @param array<string,mixed> $groups Filter groups.
	 *
	 * @return array<string,mixed>
	 */
	public function addFilterGroup( $groups ) {
		$groups[ self::PROVIDER ] = [
			'label'    => __( 'Email Link Clicks', 'fluent-crm-custom-features' ),
			'value'    => self::PROVIDER,
			'children' => [
				[
					'value'            => self::PROPERTY_URL_CONTAINS,
					'label'            => __( 'Clicked a link containing', 'fluent-crm-custom-features' ),
					'type'             => 'text',
					'help'             => __( 'Separate words with commas, for example: /mcp, anthropic.com. Matches any email FluentCRM sent with click tracking. Link scanners are email security filters that open every link in an email seconds after it arrives.', 'fluent-crm-custom-features' ),
					'custom_operators' => [
						self::OPERATOR_CLICKED     => __( 'clicked, ignoring link scanners', 'fluent-crm-custom-features' ),
						self::OPERATOR_CLICKED_COUNT_SCANNERS => __( 'clicked, counting link scanners', 'fluent-crm-custom-features' ),
						self::OPERATOR_NOT_CLICKED => __( 'never clicked', 'fluent-crm-custom-features' ),
					],
				],
			],
		];

		return $groups;
	}

	/**
	 * Apply the group's conditions to the contacts query.
	 *
	 * @param \FluentCrm\Framework\Database\Query\Builder $query   Contacts query.
	 * @param array<int,array<string,mixed>>              $filters Conditions in this group.
	 *
	 * @return void
	 */
	public function applyFilters( $query, $filters ) {
		foreach ( (array) $filters as $filter ) {
			$property = $filter['property'] ?? '';

			if ( self::PROPERTY_URL_CONTAINS !== $property ) {
				continue;
			}

			$operator       = $filter['operator'] ?? self::OPERATOR_CLICKED;
			$is_never       = ( self::OPERATOR_NOT_CLICKED === $operator );
			$count_scanners = ( self::OPERATOR_CLICKED_COUNT_SCANNERS === $operator );
			$words          = self::parseWords( $filter['value'] ?? '' );
			$clicker_ids    = $words ? self::clickerIds( $words, $count_scanners ) : [];

			// Fail closed: a blank condition must not put the whole list in a segment.
			$matches_nobody = ! $words || ( ! $is_never && ! $clicker_ids );

			if ( $matches_nobody ) {
				$query->whereRaw( '1 = 0' );
			} elseif ( ! $is_never ) {
				$query->whereIn( 'id', $clicker_ids );
			} elseif ( $clicker_ids ) {
				$query->whereNotIn( 'id', $clicker_ids );
			}
			// "Never clicked" with nobody having clicked leaves the list as it is.
		}
	}

	/**
	 * Split the condition's value into lowercase match words.
	 *
	 * @param mixed $value Comma- or newline-separated string (filter screen, MCP), or an array of words.
	 *
	 * @return string[] Unique, non-empty, at most MAX_WORDS.
	 */
	public static function parseWords( $value ) {
		$parts = is_array( $value ) ? $value : preg_split( '/[,\r\n]+/', (string) $value );
		$words = [];

		foreach ( (array) $parts as $part ) {
			$word = strtolower( trim( (string) $part ) );

			if ( '' === $word ) {
				continue;
			}

			$words[ $word ] = true;
		}

		return array_slice( array_keys( $words ), 0, self::MAX_WORDS );
	}

	/**
	 * IDs of contacts who clicked a link containing any of the words.
	 *
	 * The contacts list runs the same filter for its count and for each page, so results are
	 * kept for the rest of the request.
	 *
	 * @param string[] $words          Lowercase match words.
	 * @param bool     $count_scanners Whether a scanner's clicks count.
	 *
	 * @return int[]
	 */
	public static function clickerIds( array $words, $count_scanners ) {
		static $cache = [];
		$cache_key    = md5( wp_json_encode( [ $words, (bool) $count_scanners ] ) );

		if ( ! isset( $cache[ $cache_key ] ) ) {
			$cache[ $cache_key ] = self::findClickerIds( $words, $count_scanners );
		}

		return $cache[ $cache_key ];
	}

	/**
	 * Query the clicks behind clickerIds().
	 *
	 * @param string[] $words          Lowercase match words.
	 * @param bool     $count_scanners Whether a scanner's clicks count.
	 *
	 * @return int[]
	 */
	private static function findClickerIds( array $words, $count_scanners ) {
		global $wpdb;

		$metrics = $wpdb->prefix . 'fc_campaign_url_metrics';

		// Matching links first, so the click lookup can use the url_id index.
		$url_ids = self::matchingUrlIds( $words );

		if ( ! $url_ids ) {
			return [];
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer ID lists and prepared values only.
		$pairs = $wpdb->get_results(
			"SELECT DISTINCT subscriber_id, campaign_id
			FROM `{$metrics}`
			WHERE type = 'click'
				AND subscriber_id IS NOT NULL
				AND url_id IN (" . implode( ',', $url_ids ) . ')',
			ARRAY_A
		);

		$clicker_ids = array_values( array_unique( array_map( 'intval', array_column( $pairs, 'subscriber_id' ) ) ) );

		if ( $count_scanners || ! $clicker_ids ) {
			return $clicker_ids;
		}

		// Every email in which these contacts' clicks look like a scanner's.
		$scanner_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT subscriber_id, campaign_id
				FROM `{$metrics}` FORCE INDEX (subscriber_id)
				WHERE subscriber_id IN (" . implode( ',', $clicker_ids ) . ")
					AND type = 'click'
				GROUP BY subscriber_id, campaign_id
				HAVING COUNT(DISTINCT url_id) >= %d
					AND TIMESTAMPDIFF(SECOND, MIN(created_at), MAX(created_at)) <= %d",
				self::SCANNER_MIN_LINKS,
				self::SCANNER_MAX_SECONDS
			),
			ARRAY_A
		);
		// phpcs:enable

		$scanner_emails = [];
		foreach ( $scanner_rows as $row ) {
			$scanner_emails[ $row['subscriber_id'] . ':' . $row['campaign_id'] ] = true;
		}

		// A contact counts when at least one of their matching clicks came from a person.
		$people = [];
		foreach ( $pairs as $pair ) {
			if ( ! isset( $scanner_emails[ $pair['subscriber_id'] . ':' . $pair['campaign_id'] ] ) ) {
				$people[ (int) $pair['subscriber_id'] ] = true;
			}
		}

		return array_keys( $people );
	}

	/**
	 * IDs of stored links whose address contains one of the words.
	 *
	 * Scanning every stored link takes seconds, and FluentCRM only ever adds links, so matches are
	 * kept between requests and a lookup scans only links added since. A failed query is never saved.
	 *
	 * @param string[] $words Lowercase match words.
	 *
	 * @return int[]
	 */
	private static function matchingUrlIds( array $words ) {
		global $wpdb;

		$urls      = $wpdb->prefix . 'fc_url_stores';
		$cache_key = self::URL_CACHE_PREFIX . md5( wp_json_encode( $words ) );
		$saved     = get_transient( $cache_key );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$newest_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM `{$urls}`" );

		if ( '' !== $wpdb->last_error ) {
			return [];
		}

		// FluentCRM's "delete all data" tools empty the table, which starts its IDs again from 1.
		$is_current = is_array( $saved ) && isset( $saved['max_id'], $saved['ids'] ) && $saved['max_id'] <= $newest_id;

		if ( ! $is_current ) {
			$saved = [
				'max_id' => 0,
				'ids'    => [],
			];
		} elseif ( $saved['max_id'] === $newest_id ) {
			return $saved['ids'];
		}

		$likes = [];
		foreach ( $words as $word ) {
			$likes[] = $wpdb->prepare( 'LOWER(url) LIKE %s', '%' . $wpdb->esc_like( $word ) . '%' );
		}

		$from_id = max( 0, $saved['max_id'] - self::URL_RESCAN_OVERLAP );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integer bounds and prepared LIKEs.
		$found = $wpdb->get_col( "SELECT id FROM `{$urls}` WHERE id > {$from_id} AND id <= {$newest_id} AND (" . implode( ' OR ', $likes ) . ')' );

		if ( '' !== $wpdb->last_error ) {
			return $saved['ids'];
		}

		$ids = array_values( array_unique( array_merge( $saved['ids'], array_map( 'intval', $found ) ) ) );

		set_transient(
			$cache_key,
			[
				'max_id' => $newest_id,
				'ids'    => $ids,
			],
			30 * DAY_IN_SECONDS
		);

		return $ids;
	}
}
