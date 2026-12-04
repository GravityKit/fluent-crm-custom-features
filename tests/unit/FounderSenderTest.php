<?php

use CustomCRM\Email\FounderSender;
use PHPUnit\Framework\TestCase;

/**
 * Calls the hooks in the order Gravity SMTP runs them for one FluentCRM email:
 * tagHeaders, then armForMessage, then the option filter, then afterMailUpdated.
 */
class FounderSenderTest extends TestCase {

	private const FOUNDER = 'founder@gravitykit.com';

	private const FOUNDER_FROM = 'From: Pat Founder <founder@gravitykit.com>';

	private const SETTINGS = '{"is_primary":true,"api_key":"","from_email":"hello@gravitykit.com","force_from_email":true,"from_name":"Team GravityKit","force_from_name":true,"region":"us","domain":"mg.gravitykit.com","use_return_path":true}';

	protected function setUp(): void {
		FounderSender::reset();
		$GLOBALS['test_options']       = [
			FounderSender::OPTION => [
				self::FOUNDER => [ 'name' => 'Pat Founder', 'reply_to' => self::FOUNDER ],
			],
		];
		$GLOBALS['test_apply_filters'] = [];
		$GLOBALS['test_filters']       = [];
	}

	private function fluentHeaders( string $from ): array {
		$headers = [ 'Content-Type: text/html; charset=UTF-8', 'From: ' . $from ];
		return FounderSender::tagHeaders( $headers, [ 'headers' => [ 'From' => $from ] ] );
	}

	private function founderHeaders(): array {
		return $this->fluentHeaders( 'Pat Founder <' . self::FOUNDER . '>' );
	}

	private function markerLines( array $headers ): array {
		return array_values( array_filter( $headers, function ( $h ) {
			return 0 === stripos( $h, FounderSender::HEADER . ':' );
		} ) );
	}

	private function send( array $headers ): array {
		return FounderSender::armForMessage( [ 'to' => 'a@example.com', 'subject' => 's', 'message' => 'm', 'headers' => $headers, 'attachments' => [] ] );
	}

	public function test_allowlisted_from_gets_one_marker_with_token() {
		$markers = $this->markerLines( $this->founderHeaders() );

		$this->assertCount( 1, $markers );
		$this->assertMatchesRegularExpression( '/^X-GK-Founder-Sender: [0-9a-f]{32}$/', $markers[0] );
	}

	public function test_from_not_on_list_is_not_tagged() {
		$headers = $this->fluentHeaders( 'Team GravityKit <hello@gravitykit.com>' );

		$this->assertCount( 0, $this->markerLines( $headers ) );
	}

	/**
	 * @dataProvider fromFormats
	 */
	public function test_address_parsing( string $from, string $expected ) {
		$this->assertSame( $expected, FounderSender::parseAddress( $from ) );
	}

	public function fromFormats(): array {
		return [
			'name and address' => [ 'Pat Founder <founder@gravitykit.com>', 'founder@gravitykit.com' ],
			'bare address'     => [ 'founder@gravitykit.com', 'founder@gravitykit.com' ],
			'mixed case'       => [ 'Pat <Founder@GravityKit.com>', 'founder@gravitykit.com' ],
			'quoted comma'     => [ '"Founder, Pat" <founder@gravitykit.com>', 'founder@gravitykit.com' ],
		];
	}

	public function test_empty_allowlist_tags_nothing_and_leaves_option_alone() {
		$GLOBALS['test_options'] = [];

		$headers = $this->founderHeaders();
		$this->assertCount( 0, $this->markerLines( $headers ) );
		$this->send( $headers );
		$this->assertSame( self::SETTINGS, FounderSender::filterConnectorSettings( self::SETTINGS ) );
	}

	public function test_register_adds_no_hooks_with_empty_allowlist() {
		$GLOBALS['test_options'] = [];

		FounderSender::register();

		$this->assertSame( [], $GLOBALS['test_filters'] );
	}

	public function test_register_hooks_the_founder_connector_only() {
		FounderSender::register();

		$this->assertArrayHasKey( 'option_gravitysmtp_amazon', $GLOBALS['test_filters'] );
		$this->assertArrayNotHasKey( 'option_gravitysmtp_mailgun', $GLOBALS['test_filters'] );
		$this->assertArrayHasKey( 'gravitysmtp_connector_for_sending', $GLOBALS['test_filters'] );
		$this->assertArrayHasKey( 'fluent_crm/email_headers', $GLOBALS['test_filters'] );
	}

	public function test_sender_outside_gravitykit_domain_is_ignored() {
		$GLOBALS['test_options'][ FounderSender::OPTION ]['someone@example.com']          = [ 'name' => 'X' ];
		$GLOBALS['test_options'][ FounderSender::OPTION ]['a@gravitykit.com.example.net'] = [ 'name' => 'Y' ];

		$this->assertSame( [ self::FOUNDER ], array_keys( FounderSender::senders() ) );
		$this->assertCount( 0, $this->markerLines( $this->fluentHeaders( 'X <someone@example.com>' ) ) );
	}

	public function test_armed_swaps_six_keys_and_keeps_the_rest() {
		$this->send( $this->founderHeaders() );

		$out = json_decode( FounderSender::filterConnectorSettings( self::SETTINGS ), true );
		$in  = json_decode( self::SETTINGS, true );

		$this->assertSame( self::FOUNDER, $out['from_email'] );
		$this->assertTrue( $out['force_from_email'] );
		$this->assertSame( 'Pat Founder', $out['from_name'] );
		$this->assertTrue( $out['force_from_name'] );
		$this->assertSame( self::FOUNDER, $out['reply_to_email'] );
		$this->assertTrue( $out['force_reply_to_email'] );
		foreach ( [ 'api_key', 'domain', 'region', 'use_return_path', 'is_primary' ] as $key ) {
			$this->assertSame( $in[ $key ], $out[ $key ], $key );
		}
	}

	/**
	 * Same shape as Gravity SMTP's Opts_Data_Store::save(): read the option (filtered), change one key, write all of it.
	 */
	private function saveOneSetting( string $key, $value ): array {
		$GLOBALS['test_options']['gravitysmtp_amazon'] = self::SETTINGS;

		$read         = json_decode( FounderSender::filterConnectorSettings( self::SETTINGS ), true );
		$read[ $key ] = $value;

		return json_decode( FounderSender::keepStoredSender( json_encode( $read ) ), true );
	}

	public function test_register_guards_connector_settings_writes() {
		FounderSender::register();

		$this->assertArrayHasKey( 'pre_update_option_gravitysmtp_amazon', $GLOBALS['test_filters'] );
	}

	public function test_settings_save_while_armed_keeps_stored_sender() {
		$this->send( $this->founderHeaders() );

		$written = $this->saveOneSetting( 'access_token', 'new-token' );
		$stored  = json_decode( self::SETTINGS, true );

		$this->assertSame( 'hello@gravitykit.com', $written['from_email'] );
		$this->assertSame( 'Team GravityKit', $written['from_name'] );
		$this->assertTrue( $written['force_from_email'] );
		$this->assertArrayNotHasKey( 'reply_to_email', $written );
		$this->assertArrayNotHasKey( 'force_reply_to_email', $written );
		$this->assertSame( 'new-token', $written['access_token'] );
		$this->assertSame( $stored['api_key'], $written['api_key'] );
	}

	public function test_settings_save_while_armed_stays_armed() {
		$this->send( $this->founderHeaders() );
		$this->saveOneSetting( 'access_token', 'new-token' );

		$this->assertSame( self::FOUNDER, json_decode( FounderSender::filterConnectorSettings( self::SETTINGS ), true )['from_email'] );
	}

	public function test_settings_save_while_not_armed_is_untouched() {
		$value = '{"from_email":"other@gravitykit.com","api_key":"k"}';

		$this->assertSame( $value, FounderSender::keepStoredSender( $value ) );
	}

	public function test_settings_save_when_reading_stored_option_fails_drops_swapped_values() {
		$this->send( $this->founderHeaders() );
		$read = json_decode( FounderSender::filterConnectorSettings( self::SETTINGS ), true );

		$GLOBALS['test_options_throw'] = true;
		try {
			$written = json_decode( FounderSender::keepStoredSender( json_encode( $read ) ), true );
		} finally {
			$GLOBALS['test_options_throw'] = false;
		}

		$this->assertArrayNotHasKey( 'from_email', $written );
		$this->assertSame( 'mg.gravitykit.com', $written['domain'] );
	}

	public function test_not_armed_returns_option_byte_for_byte() {
		$this->send( [ 'From: Team GravityKit <hello@gravitykit.com>' ] );

		$this->assertSame( self::SETTINGS, FounderSender::filterConnectorSettings( self::SETTINGS ) );
	}

	/**
	 * @dataProvider tokenStates
	 */
	public function test_forged_marker_does_not_arm_and_is_removed( bool $request_has_token ) {
		if ( $request_has_token ) {
			$this->founderHeaders();
		}

		$atts = $this->send( [ self::FOUNDER_FROM, FounderSender::HEADER . ': ' . str_repeat( 'a', 32 ) ] );

		$this->assertNull( FounderSender::active() );
		$this->assertCount( 0, $this->markerLines( $atts['headers'] ) );
	}

	public function tokenStates(): array {
		return [
			'token exists in request' => [ true ],
			'no token in request'     => [ false ],
		];
	}

	public function test_right_token_but_from_changed_off_list_does_not_arm() {
		$headers    = $this->founderHeaders();
		$headers[1] = 'From: Someone <hello@gravitykit.com>';

		$this->send( $headers );

		$this->assertNull( FounderSender::active() );
	}

	public function test_marker_removed_from_array_and_string_headers_keeping_type() {
		$headers = $this->founderHeaders();

		$array_atts = $this->send( $headers );
		$this->assertIsArray( $array_atts['headers'] );
		$this->assertCount( 0, $this->markerLines( $array_atts['headers'] ) );
		$this->assertNotNull( FounderSender::active() );

		$string_atts = FounderSender::armForMessage( [ 'headers' => implode( "\r\n", $headers ) ] );
		$this->assertIsString( $string_atts['headers'] );
		$this->assertStringNotContainsString( FounderSender::HEADER, $string_atts['headers'] );
		$this->assertStringContainsString( self::FOUNDER_FROM, $string_atts['headers'] );
		$this->assertNotNull( FounderSender::active() );
	}

	/**
	 * The state from one message must never reach the next one in a batch.
	 */
	public function test_second_message_in_a_row_is_not_armed() {
		$this->send( $this->founderHeaders() );
		$this->assertNotNull( FounderSender::active() );

		$this->send( [ 'From: Team GravityKit <hello@gravitykit.com>' ] );

		$this->assertNull( FounderSender::active() );
		$this->assertSame( self::SETTINGS, FounderSender::filterConnectorSettings( self::SETTINGS ) );
	}

	public function test_message_without_headers_disarms() {
		$this->send( $this->founderHeaders() );

		FounderSender::armForMessage( [ 'to' => 'a@example.com', 'headers' => '' ] );

		$this->assertNull( FounderSender::active() );
	}

	public function test_founder_email_gets_list_id_for_gmail_filters() {
		$atts = $this->send( $this->founderHeaders() );

		$this->assertContains( 'List-Id: ' . FounderSender::LIST_ID, $atts['headers'] );
	}

	/**
	 * PHPMailer Q-encodes a custom header value longer than 63 - (8 + strlen('us-ascii')) characters
	 * when building SES emails, which breaks the `<id>` Gmail's `list:` filter matches on.
	 */
	public function test_list_id_is_short_enough_to_send_unencoded() {
		$this->assertLessThanOrEqual( 47, strlen( FounderSender::LIST_ID ) );
		$this->assertMatchesRegularExpression( '/^<[a-z0-9.-]+>$/', FounderSender::LIST_ID );
	}

	public function test_list_id_is_not_added_to_other_emails_or_duplicated() {
		$plain = $this->send( [ 'From: Team GravityKit <hello@gravitykit.com>' ] );
		$this->assertSame( [ 'From: Team GravityKit <hello@gravitykit.com>' ], $plain['headers'] );

		$forged = $this->send( [ self::FOUNDER_FROM, FounderSender::HEADER . ': ' . str_repeat( 'a', 32 ) ] );
		$this->assertSame( [ self::FOUNDER_FROM ], $forged['headers'] );

		$headers   = $this->founderHeaders();
		$headers[] = 'List-Id: Existing <existing.example.com>';
		$atts      = $this->send( $headers );
		$lists     = array_filter( $atts['headers'], function ( $h ) {
			return 0 === stripos( $h, 'List-Id:' );
		} );
		$this->assertSame( [ 'List-Id: Existing <existing.example.com>' ], array_values( $lists ) );
	}

	private function setDefaultSender( $email ): void {
		$GLOBALS['test_options']['fluentcrm-global-settings'] = [ 'email_settings' => [ 'from_email' => $email ] ];
	}

	public function test_register_adds_picker_filter() {
		FounderSender::register();

		$this->assertArrayHasKey( 'fluent_crm/verfied_email_senders', $GLOBALS['test_filters'] );
		$this->assertSame( [ FounderSender::class, 'addPickerSenders' ], $GLOBALS['test_filters']['fluent_crm/verfied_email_senders'][0][0] );
	}

	public function test_register_adds_no_picker_filter_with_empty_allowlist() {
		$GLOBALS['test_options'] = [];

		FounderSender::register();

		$this->assertArrayNotHasKey( 'fluent_crm/verfied_email_senders', $GLOBALS['test_filters'] );
	}

	public function test_picker_lists_default_sender_then_founder() {
		$this->setDefaultSender( 'hello@gravitykit.com' );

		$this->assertSame( [ 'hello@gravitykit.com', self::FOUNDER ], FounderSender::addPickerSenders( [] ) );
	}

	public function test_picker_keeps_existing_entries_first() {
		$this->setDefaultSender( 'hello@gravitykit.com' );

		$picker = FounderSender::addPickerSenders( [ 'smtp@example.com' ] );

		$this->assertSame( [ 'smtp@example.com', 'hello@gravitykit.com', self::FOUNDER ], $picker );
	}

	public function test_picker_removes_duplicates_ignoring_case_and_spaces() {
		$this->setDefaultSender( ' Hello@GravityKit.com ' );

		$picker = FounderSender::addPickerSenders( [ 'HELLO@gravitykit.com', 'Founder@GravityKit.com' ] );

		$this->assertSame( [ 'hello@gravitykit.com', self::FOUNDER ], $picker );
	}

	public function test_picker_drops_invalid_entries() {
		$this->setDefaultSender( 'not an email' );

		$picker = FounderSender::addPickerSenders( [ '', 'nope', null, 42, [ 'x' ] ] );

		$this->assertSame( [ self::FOUNDER ], $picker );
	}

	public function test_picker_handles_missing_or_odd_default_settings() {
		unset( $GLOBALS['test_options']['fluentcrm-global-settings'] );
		$this->assertSame( [ self::FOUNDER ], FounderSender::addPickerSenders( [] ) );

		$GLOBALS['test_options']['fluentcrm-global-settings'] = 'broken';
		$this->assertSame( [ self::FOUNDER ], FounderSender::addPickerSenders( [] ) );

		$GLOBALS['test_options']['fluentcrm-global-settings'] = [ 'email_settings' => [ 'from_email' => [ 'array' ] ] ];
		$this->assertSame( [ self::FOUNDER ], FounderSender::addPickerSenders( [] ) );
	}

	public function test_picker_accepts_non_array_input() {
		$this->setDefaultSender( 'hello@gravitykit.com' );

		$this->assertSame( [ 'hello@gravitykit.com', self::FOUNDER ], FounderSender::addPickerSenders( null ) );
		$this->assertSame( [ 'hello@gravitykit.com', self::FOUNDER ], FounderSender::addPickerSenders( 'hello@gravitykit.com' ) );
	}

	public function test_picker_omits_senders_outside_gravitykit() {
		$this->setDefaultSender( 'hello@gravitykit.com' );
		$GLOBALS['test_options'][ FounderSender::OPTION ]['someone@example.com'] = [ 'name' => 'X' ];

		$this->assertNotContains( 'someone@example.com', FounderSender::addPickerSenders( [] ) );
	}

	public function test_picker_lists_every_allowlisted_sender() {
		$this->setDefaultSender( 'hello@gravitykit.com' );
		$GLOBALS['test_options'][ FounderSender::OPTION ]['second@gravitykit.com'] = [ 'name' => 'Sam Second' ];

		$this->assertSame( [ 'hello@gravitykit.com', self::FOUNDER, 'second@gravitykit.com' ], FounderSender::addPickerSenders( [] ) );
	}

	public function test_picker_returns_existing_list_when_reading_settings_fails() {
		$GLOBALS['test_options_throw'] = true;

		try {
			$picker = FounderSender::addPickerSenders( [ 'smtp@example.com' ] );
		} finally {
			$GLOBALS['test_options_throw'] = false;
		}

		$this->assertSame( [ 'smtp@example.com' ], $picker );
	}

	public function test_picker_address_is_one_founder_emails_actually_send_from() {
		$this->setDefaultSender( 'hello@gravitykit.com' );
		$picked = FounderSender::addPickerSenders( [] )[1];

		$this->send( $this->fluentHeaders( 'Pat Founder <' . $picked . '>' ) );

		$this->assertSame( $picked, FounderSender::active()['email'] );
	}

	public function test_status_update_disarms_and_other_updates_do_not() {
		$this->send( $this->founderHeaders() );

		FounderSender::afterMailUpdated( 5, [ 'message' => 'x' ] );
		$this->assertNotNull( FounderSender::active() );

		FounderSender::afterMailUpdated( 5, [ 'status' => 'sent' ] );
		$this->assertNull( FounderSender::active() );
	}

	public function test_second_attempt_with_original_headers_rearms() {
		$headers = $this->founderHeaders();

		$this->send( $headers );
		FounderSender::afterMailUpdated( 7, [ 'status' => 'failed' ] );
		$this->assertNull( FounderSender::active() );

		$this->send( $headers );
		$this->assertSame( self::FOUNDER, json_decode( FounderSender::filterConnectorSettings( self::SETTINGS ), true )['from_email'] );
	}

	public function test_founder_email_is_forced_to_ses_without_backup() {
		$route = FounderSender::routeConnector( 'mailgun', [ 'headers' => $this->founderHeaders() ] );

		$this->assertSame( [ 'force' => true, 'connector' => 'amazon' ], $route );
	}

	public function test_other_emails_keep_their_connector() {
		$this->assertSame( 'amazon', FounderSender::routeConnector( 'amazon', [ 'headers' => [ 'From: Team GravityKit <hello@gravitykit.com>' ] ] ) );

		$this->founderHeaders();
		$forged = [ self::FOUNDER_FROM, FounderSender::HEADER . ': ' . str_repeat( 'a', 32 ) ];
		$this->assertSame( 'amazon', FounderSender::routeConnector( 'amazon', [ 'headers' => $forged ] ) );

		$this->assertFalse( FounderSender::routeConnector( false, null ) );
	}

	public function test_connector_can_be_changed_by_filter() {
		$GLOBALS['test_apply_filters']['customcrm/founder_sender/connector'] = [ function () {
			return 'mailgun';
		} ];

		$route = FounderSender::routeConnector( false, [ 'headers' => $this->founderHeaders() ] );

		$this->assertSame( 'mailgun', $route['connector'] );
	}

	public function test_non_string_or_broken_option_is_returned_unchanged() {
		$this->send( $this->founderHeaders() );

		$this->assertSame( [ 'a' => 1 ], FounderSender::filterConnectorSettings( [ 'a' => 1 ] ) );
		$this->assertSame( '{broken', FounderSender::filterConnectorSettings( '{broken' ) );
		$this->assertFalse( FounderSender::filterConnectorSettings( false ) );
	}

	public function test_data_without_headers_key_returns_headers_unchanged() {
		$headers = [ self::FOUNDER_FROM ];

		$this->assertSame( $headers, FounderSender::tagHeaders( $headers, [] ) );
		$this->assertSame( $headers, FounderSender::tagHeaders( $headers, null ) );
	}

	public function test_typed_name_is_used_and_cleaned() {
		$this->send( $this->fluentHeaders( '"Pat \"the founder\"" <' . self::FOUNDER . '>' ) );
		$this->assertSame( 'Pat the founder', FounderSender::active()['name'] );

		$this->assertSame( 'Pat Founder', FounderSender::cleanName( "Pat\r\nFounder" ) );
		$this->assertSame( 64, strlen( FounderSender::cleanName( str_repeat( 'a', 100 ) ) ) );
	}

	public function test_bare_address_falls_back_to_allowlist_name() {
		$this->send( $this->fluentHeaders( self::FOUNDER ) );

		$this->assertSame( 'Pat Founder', FounderSender::active()['name'] );
	}

	public function test_missing_reply_to_defaults_to_sender() {
		$GLOBALS['test_options'][ FounderSender::OPTION ] = [ self::FOUNDER => [ 'name' => 'Pat Founder' ] ];

		$this->assertSame( self::FOUNDER, FounderSender::senders()[ self::FOUNDER ]['reply_to'] );
	}

	public function test_option_stored_as_json_string_is_read() {
		$GLOBALS['test_options'][ FounderSender::OPTION ] = '{"founder@gravitykit.com":{"name":"Pat Founder"}}';

		$this->assertArrayHasKey( self::FOUNDER, FounderSender::senders() );
	}
}
