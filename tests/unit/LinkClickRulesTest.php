<?php

namespace CustomCRM\Tests;

use CustomCRM\LinkClickRules;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * "Clicked a link containing": word parsing, scanner handling and the constraint each operator adds.
 */
class LinkClickRulesTest extends TestCase {

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		$this->previous_wpdb        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['test_transients'] = [];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
	}

	public function test_words_are_split_trimmed_lowercased_and_unique(): void {
		$this->assertSame(
			[ '/mcp', 'anthropic.com', 'with-ai' ],
			LinkClickRules::parseWords( " /MCP , anthropic.com\n\nWith-AI, /mcp ,, " )
		);
	}

	public function test_an_array_value_is_accepted(): void {
		$this->assertSame( [ '/mcp', 'claude.ai' ], LinkClickRules::parseWords( [ '/mcp', ' Claude.ai ', '' ] ) );
	}

	public function test_words_are_capped(): void {
		$many = implode( ',', array_map( 'strval', range( 1, 80 ) ) );

		$this->assertCount( LinkClickRules::MAX_WORDS, LinkClickRules::parseWords( $many ) );
	}

	public function test_an_empty_condition_matches_nobody(): void {
		$query = new FakeContactsQuery();

		( new LinkClickRules() )->applyFilters( $query, [ $this->condition( LinkClickRules::OPERATOR_CLICKED, ' , ' ) ] );

		$this->assertSame( [ [ 'whereRaw', '1 = 0' ] ], $query->calls );
	}

	// clickerIds() keeps results for the request, keyed by the words, so each test uses its own word.
	public function test_a_click_counts_when_one_email_was_clicked_by_a_person(): void {
		// Contact 2 scanned email 10 but clicked by hand in email 11; contact 3 only scanned.
		$GLOBALS['wpdb'] = new FakeClicksDb(
			[ [ 1, 10 ], [ 2, 10 ], [ 2, 11 ], [ 3, 12 ] ],
			[ [ 2, 10 ], [ 3, 12 ] ]
		);

		$this->assertSame( [ 1, 2 ], LinkClickRules::clickerIds( [ 'person-test' ], false ) );
		$this->assertSame( [ 1, 2, 3 ], LinkClickRules::clickerIds( [ 'person-test' ], true ) );
	}

	public function test_scanner_rule_is_sent_to_the_database(): void {
		$db              = new FakeClicksDb( [ [ 1, 10 ] ], [] );
		$GLOBALS['wpdb'] = $db;

		LinkClickRules::clickerIds( [ 'rule-test' ], false );

		$this->assertStringContainsString( 'COUNT(DISTINCT url_id) >= ' . LinkClickRules::SCANNER_MIN_LINKS, $db->scanner_sql );
		$this->assertStringContainsString( '<= ' . LinkClickRules::SCANNER_MAX_SECONDS, $db->scanner_sql );
	}

	public function test_clicked_limits_the_list_to_the_clickers(): void {
		$GLOBALS['wpdb'] = new FakeClicksDb( [ [ 5, 1 ], [ 9, 1 ] ], [] );
		$query           = new FakeContactsQuery();

		( new LinkClickRules() )->applyFilters( $query, [ $this->condition( LinkClickRules::OPERATOR_CLICKED, 'clicked-test' ) ] );

		$this->assertSame( [ [ 'whereIn', 'id', [ 5, 9 ] ] ], $query->calls );
	}

	public function test_never_clicked_excludes_the_clickers(): void {
		$GLOBALS['wpdb'] = new FakeClicksDb( [ [ 5, 1 ] ], [] );
		$query           = new FakeContactsQuery();

		( new LinkClickRules() )->applyFilters( $query, [ $this->condition( LinkClickRules::OPERATOR_NOT_CLICKED, 'never-test' ) ] );

		$this->assertSame( [ [ 'whereNotIn', 'id', [ 5 ] ] ], $query->calls );
	}

	public function test_no_matching_link_means_nobody_clicked_and_everybody_never_did(): void {
		$GLOBALS['wpdb'] = new FakeClicksDb( [], [], [] );

		$clicked = new FakeContactsQuery();
		( new LinkClickRules() )->applyFilters( $clicked, [ $this->condition( LinkClickRules::OPERATOR_CLICKED, 'no-link-test' ) ] );
		$this->assertSame( [ [ 'whereRaw', '1 = 0' ] ], $clicked->calls );

		$never = new FakeContactsQuery();
		( new LinkClickRules() )->applyFilters( $never, [ $this->condition( LinkClickRules::OPERATOR_NOT_CLICKED, 'no-link-test' ) ] );
		$this->assertSame( [], $never->calls );
	}

	public function test_link_matches_are_kept_and_only_new_links_are_scanned(): void {
		$db              = new FakeClicksDb( [], [], [ 7, 4999 ] );
		$db->newest_id   = 5000;
		$GLOBALS['wpdb'] = $db;

		$this->assertSame( [ 7, 4999 ], $this->matchingUrlIds( [ 'kept-test' ] ) );
		$this->assertStringContainsString( 'id > 0 AND id <= 5000', $db->url_sql[0] );

		// No links added: nothing is scanned.
		$this->assertSame( [ 7, 4999 ], $this->matchingUrlIds( [ 'kept-test' ] ) );
		$this->assertCount( 1, $db->url_sql );

		// Links added: only the new ones, plus the overlap, are scanned.
		$db->newest_id = 5200;
		$db->url_ids   = [ 4999, 5150 ];
		$this->assertSame( [ 7, 4999, 5150 ], $this->matchingUrlIds( [ 'kept-test' ] ) );
		$this->assertStringContainsString( 'id > 4000 AND id <= 5200', $db->url_sql[1] );

		// Table emptied and its IDs restarted: everything is scanned again.
		$db->newest_id = 30;
		$db->url_ids   = [ 3 ];
		$this->assertSame( [ 3 ], $this->matchingUrlIds( [ 'kept-test' ] ) );
		$this->assertStringContainsString( 'id > 0 AND id <= 30', $db->url_sql[2] );
	}

	public function test_a_failed_link_scan_is_not_saved(): void {
		$db              = new FakeClicksDb( [], [], [ 7 ] );
		$db->newest_id   = 100;
		$GLOBALS['wpdb'] = $db;
		$this->matchingUrlIds( [ 'failed-test' ] );

		$db->newest_id = 200;
		$db->url_ids   = [];
		$db->fail_scan = true;
		$this->assertSame( [ 7 ], $this->matchingUrlIds( [ 'failed-test' ] ) );

		// The next lookup still scans the links the failed one missed.
		$db->fail_scan = false;
		$db->url_ids   = [ 7, 150 ];
		$this->assertSame( [ 7, 150 ], $this->matchingUrlIds( [ 'failed-test' ] ) );
		$this->assertCount( 3, $db->url_sql );
	}

	public function test_other_properties_are_left_alone(): void {
		$query = new FakeContactsQuery();

		( new LinkClickRules() )->applyFilters( $query, [ [ 'property' => 'something_else', 'operator' => 'clicked', 'value' => 'x' ] ] );

		$this->assertSame( [], $query->calls );
	}

	/**
	 * The link lookup on its own; clickerIds() keeps a per-request result that would hide repeat calls.
	 *
	 * @param string[] $words Match words.
	 *
	 * @return int[]
	 */
	private function matchingUrlIds( array $words ): array {
		$method = new \ReflectionMethod( LinkClickRules::class, 'matchingUrlIds' );
		$method->setAccessible( true );
		return $method->invoke( null, $words );
	}

	/**
	 * @return array<string,string>
	 */
	private function condition( string $operator, string $value ): array {
		return [
			'property' => LinkClickRules::PROPERTY_URL_CONTAINS,
			'operator' => $operator,
			'value'    => $value,
		];
	}
}

/**
 * Records the constraints a filter adds to the contacts query.
 */
class FakeContactsQuery {

	/** @var array<int,array<int,mixed>> */
	public $calls = [];

	public function whereRaw( $sql ) {
		$this->calls[] = [ 'whereRaw', $sql ];
		return $this;
	}

	public function whereIn( $column, $values ) {
		$this->calls[] = [ 'whereIn', $column, $values ];
		return $this;
	}

	public function whereNotIn( $column, $values ) {
		$this->calls[] = [ 'whereNotIn', $column, $values ];
		return $this;
	}
}

/**
 * Answers LinkClickRules' three queries: matching link IDs, the contact/email pairs that clicked
 * them, and which of those emails look like a scanner's.
 */
class FakeClicksDb {

	/** @var string */
	public $prefix = 'wp_';

	/** @var string */
	public $scanner_sql = '';

	/** @var array<int,array<string,int>> */
	private $pairs;

	/** @var array<int,array<string,int>> */
	private $scanner_rows;

	/** @var int[] Matching link IDs the next scan returns. */
	public $url_ids;

	/** @var int Highest stored link ID. */
	public $newest_id = 1;

	/** @var string[] Every link scan, in order. */
	public $url_sql = [];

	/** @var bool Whether the next link scan fails. */
	public $fail_scan = false;

	/** @var string */
	public $last_error = '';

	/**
	 * @param array<int,int[]> $pairs        [ subscriber_id, campaign_id ] that clicked a matching link.
	 * @param array<int,int[]> $scanner_rows [ subscriber_id, campaign_id ] whose clicks look like a scanner's.
	 * @param int[]            $url_ids      Matching link IDs.
	 */
	public function __construct( array $pairs, array $scanner_rows, array $url_ids = [ 1 ] ) {
		$this->pairs        = self::rows( $pairs );
		$this->scanner_rows = self::rows( $scanner_rows );
		$this->url_ids      = $url_ids;
	}

	/**
	 * @param array<int,int[]> $list [ subscriber_id, campaign_id ] pairs.
	 *
	 * @return array<int,array<string,int>>
	 */
	private static function rows( array $list ): array {
		$rows = [];
		foreach ( $list as $pair ) {
			$rows[] = [ 'subscriber_id' => $pair[0], 'campaign_id' => $pair[1] ];
		}
		return $rows;
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}

	public function get_var( $sql ) {
		$this->last_error = '';
		return $this->newest_id;
	}

	public function get_col( $sql ) {
		$this->url_sql[]  = $sql;
		$this->last_error = $this->fail_scan ? 'scan failed' : '';
		return $this->fail_scan ? [] : $this->url_ids;
	}

	public function get_results( $sql ) {
		if ( false !== strpos( $sql, 'GROUP BY' ) ) {
			$this->scanner_sql = $sql;
			return $this->scanner_rows;
		}
		return $this->pairs;
	}
}
