<?php

use CustomCRM\Email\PersonalReply;
use CustomCRM\Email\PersonalTemplate;
use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'Gravity_Forms\\Gravity_SMTP\\Connectors\\Types\\Connector_Amazon' ) ) {
	eval( 'namespace Gravity_Forms\\Gravity_SMTP\\Connectors\\Types; class Connector_Amazon { public $headers = []; public function get_att( $name, $default = "" ) { return "headers" === $name ? $this->headers : $default; } }' );
}

/**
 * Stand-in for $wpdb: answers the three reads PersonalReply makes and records inserts.
 */
class PersonalReplyFakeWpdb {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $earlier    = null;
	public $reply_step = null;
	public $meta       = [];
	public $inserts    = [];
	public $queries    = [];
	public $deletes    = [ 1000, 1000, 12 ];

	public function prepare( $query, ...$args ) {
		return [ $query, $args ];
	}

	public function get_row( $prepared ) {
		$this->queries[] = $prepared;
		return $this->earlier;
	}

	public function get_var( $prepared ) {
		$this->queries[] = $prepared;
		if ( false !== strpos( $prepared[0], 'fc_campaigns' ) ) {
			return $this->reply_step;
		}
		return $this->meta[ $prepared[1][1] ] ?? null;
	}

	public function query( $prepared ) {
		$this->queries[] = $prepared;
		return array_shift( $this->deletes ) ?? 0;
	}

	public function insert( $table, $data ) {
		$this->inserts[] = [ $table, $data ];
		return 1;
	}
}

class PersonalReplyTest extends TestCase {

	private const EARLIER_ID = '<010f01a23d01a8b1-11d55103-ede1-41b4-80e0-68dfc2f8a3b2-000000@us-east-2.amazonses.com>';

	/** @var PersonalReplyFakeWpdb */
	private $wpdb;

	protected function setUp(): void {
		$GLOBALS['test_filters'] = [];
		$GLOBALS['test_cron']    = [];
		$GLOBALS['test_options'] = [];
		PersonalReply::reset();

		$this->wpdb      = new PersonalReplyFakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$GLOBALS['phpmailer']         = new stdClass();
		$GLOBALS['phpmailer']->Mailer = 'mail';
	}

	private function email( string $template = 'gk_personal_reply', string $type = 'funnel_email_campaign' ) {
		$campaign                  = new stdClass();
		$campaign->design_template = $template;
		$campaign->type            = $type;
		$campaign->parent_id       = 57;

		$email                = new stdClass();
		$email->id            = 900;
		$email->subscriber_id = 12;
		$email->campaign      = $campaign;

		return $email;
	}

	private function withEarlierEmail(): void {
		$this->wpdb->earlier = (object) [
			'id'              => 880,
			'email_subject'   => 'Your GravityView license',
			'email_headers'   => serialize( [ 'From' => 'Zack with GravityKit <hello@gravitykit.com>' ] ),
			'scheduled_at'    => '2026-12-02 15:14:00',
			'updated_at'      => '2026-12-02 15:14:05',
		];
		$this->wpdb->meta[880] = json_encode( [ 'id' => self::EARLIER_ID, 'references' => '', 'body' => '<p>Thanks for buying GravityView.</p>' ] );
	}

	private function send( array $headers = [ 'Content-Type: text/html; charset=UTF-8' ] ): array {
		$email = $this->email();
		$sent  = PersonalReply::prepare( $headers, [], null, $email );

		return [
			'to'      => 'sam@example.com',
			'subject' => 'Quick question',
			'message' => '<!doctype html><html><body><div dir="ltr"><p>Hi Sam,</p></div></body></html>',
			'headers' => $sent,
		];
	}

	private function header( array $headers, string $name ): ?string {
		foreach ( $headers as $line ) {
			if ( 0 === stripos( $line, $name . ':' ) ) {
				return trim( substr( $line, strlen( $name ) + 1 ) );
			}
		}
		return null;
	}

	public function test_register_adds_the_hooks() {
		PersonalReply::register();

		foreach ( [ 'fluent_crm/email_headers', 'wp_mail', 'gravitysmtp_email_attribute_headers', 'gravitysmtp_after_connector_init', 'http_api_debug', 'gravitysmtp_after_mail_updated', 'fluentcrm_before_subscribers_deleted', PersonalReply::CLEANUP_EVENT ] as $hook ) {
			$this->assertArrayHasKey( $hook, $GLOBALS['test_filters'], $hook );
		}
		$this->assertArrayHasKey( PersonalReply::CLEANUP_EVENT, $GLOBALS['test_cron'] );
	}

	public function test_option_turns_the_feature_off() {
		$this->assertTrue( PersonalReply::isEnabled() );

		$GLOBALS['test_options'][ PersonalReply::OFF_OPTION ] = '1';

		$this->assertFalse( PersonalReply::isEnabled() );
	}

	public function test_reply_template_is_in_the_picker_and_counts_as_personal() {
		$templates = PersonalTemplate::addTemplate( [ 'classic' => [ 'config' => [ 'a' => 1 ] ] ] );

		$this->assertSame( 'Personal reply', $templates['gk_personal_reply']['label'] );
		$this->assertSame( [ 'a' => 1 ], $templates['gk_personal_reply']['config'] );
		$this->assertTrue( PersonalTemplate::isPersonal( 'gk_personal_reply' ) );
		$this->assertFalse( PersonalTemplate::disableUnsubscribeHeader( true, [], null, $this->email() ) );
	}

	public function test_reply_gets_threading_headers_subject_and_quote() {
		$this->withEarlierEmail();

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( self::EARLIER_ID, $this->header( $atts['headers'], 'In-Reply-To' ) );
		$this->assertSame( self::EARLIER_ID, $this->header( $atts['headers'], 'References' ) );
		$this->assertNull( $this->header( $atts['headers'], PersonalReply::HEADER ) );
		$this->assertSame( 'Re: Your GravityView license', $atts['subject'] );
		$this->assertStringContainsString( 'On Wed, Dec 2, 2026 at 3:14 PM Zack with GravityKit &lt;hello@gravitykit.com&gt; wrote:', $atts['message'] );
		$this->assertStringContainsString( '<p>Thanks for buying GravityView.</p></blockquote>', $atts['message'] );
		$this->assertMatchesRegularExpression( '#<p>Hi Sam,</p></div>.*gmail_quote.*</body></html>$#s', $atts['message'] );
	}

	public function test_reply_looks_only_at_earlier_sent_emails_from_the_same_automation() {
		$this->withEarlierEmail();

		$this->send();

		$this->assertSame( [ 57, 'funnel_email_campaign', 12, 'sent', 900 ], $this->wpdb->queries[0][1] );
		$this->assertStringContainsString( 'ce.status = %s AND ce.id < %d', $this->wpdb->queries[0][0] );
		$this->assertStringContainsString( 'ce.created_at >= fs.created_at', $this->wpdb->queries[0][0], 'Current run only.' );
	}

	public function test_second_wp_mail_pass_gives_the_same_result() {
		$this->withEarlierEmail();
		$atts = $this->send();

		$once  = PersonalReply::applyReply( $atts );
		$twice = PersonalReply::applyReply( $atts );
		$again = PersonalReply::applyReply( $once );

		$this->assertSame( $once, $twice );
		$this->assertSame( 1, substr_count( $again['message'], 'gmail_attr' ) );
	}

	public function test_quote_is_added_once() {
		$quote   = PersonalReply::quoteHtml( '', 'Zack <zack@gravitykit.com>', '<p>x</p>' );
		$message = PersonalReply::withQuote( PersonalReply::withQuote( '<html><body><p>Hi</p></body></html>', $quote ), $quote );

		$this->assertSame( '<html><body><p>Hi</p>' . $quote . '</body></html>', $message );
		$this->assertSame( 'no body' . $quote, PersonalReply::withQuote( 'no body', $quote ) );
	}

	public function test_reply_through_ses_switches_phpmailer_until_the_send_is_logged() {
		$this->withEarlierEmail();
		$atts = $this->send();

		PersonalReply::applyReply( $atts );
		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer, 'Connector not set up yet.' );

		PersonalReply::afterConnectorInit( 5, new \Gravity_Forms\Gravity_SMTP\Connectors\Types\Connector_Amazon() );
		$this->assertSame( 'smtp', $GLOBALS['phpmailer']->Mailer );

		PersonalReply::afterMailUpdated( 5, [ 'subject' => 'x' ] );
		$this->assertSame( 'smtp', $GLOBALS['phpmailer']->Mailer, 'Log data written before the send.' );

		PersonalReply::afterMailUpdated( 5, [ 'status' => 'sent' ] );
		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
	}

	public function test_reply_with_a_bcc_keeps_mail_mode() {
		$this->withEarlierEmail();
		$connector          = new \Gravity_Forms\Gravity_SMTP\Connectors\Types\Connector_Amazon();
		$connector->headers = [ 'From: a@b.c', 'Bcc: audit@gravitykit.com' ];

		PersonalReply::applyReply( $this->send() );
		PersonalReply::afterConnectorInit( 5, $connector );

		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
	}

	public function test_next_automation_email_puts_mail_mode_back_without_a_log_update() {
		$this->withEarlierEmail();
		PersonalReply::applyReply( $this->send() );
		PersonalReply::afterConnectorInit( 5, new \Gravity_Forms\Gravity_SMTP\Connectors\Types\Connector_Amazon() );
		$this->assertSame( 'smtp', $GLOBALS['phpmailer']->Mailer );

		$this->wpdb->earlier = null;
		PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
	}

	public function test_reply_through_another_connector_leaves_phpmailer_alone() {
		$this->withEarlierEmail();
		$atts = $this->send();

		PersonalReply::applyReply( $atts );
		PersonalReply::afterConnectorInit( 5, new stdClass() );

		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
	}

	public function test_next_email_without_the_marker_puts_phpmailer_back() {
		$this->withEarlierEmail();
		$atts = $this->send();
		PersonalReply::applyReply( $atts );
		PersonalReply::afterConnectorInit( 5, new \Gravity_Forms\Gravity_SMTP\Connectors\Types\Connector_Amazon() );

		$other = PersonalReply::applyReply( [ 'to' => 'a@example.com', 'subject' => 'Receipt', 'message' => 'x', 'headers' => '' ] );

		$this->assertSame( 'mail', $GLOBALS['phpmailer']->Mailer );
		$this->assertSame( 'Receipt', $other['subject'] );
		$this->assertNull( PersonalReply::active() );
	}

	public function test_no_earlier_email_sends_a_plain_personal_email() {
		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'Quick question', $atts['subject'] );
		$this->assertNull( $this->header( $atts['headers'], 'In-Reply-To' ) );
		$this->assertStringNotContainsString( 'gmail_quote', $atts['message'] );
		$this->assertSame( 900, PersonalReply::active()['email_id'], 'Its own Message-ID is still recorded.' );
	}

	public function test_earlier_email_without_stored_html_gets_a_reply_with_no_quote() {
		$this->withEarlierEmail();
		$this->wpdb->meta[880] = json_encode( [ 'id' => self::EARLIER_ID, 'references' => '' ] );

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'Re: Your GravityView license', $atts['subject'] );
		$this->assertSame( self::EARLIER_ID, $this->header( $atts['headers'], 'In-Reply-To' ) );
		$this->assertStringNotContainsString( 'gmail_quote', $atts['message'] );
	}

	public function test_sent_html_is_kept_only_in_an_automation_with_a_reply_step() {
		PersonalReply::applyReply( $this->send() );
		$this->assertSame( '', PersonalReply::active()['body'] );

		PersonalReply::reset();
		$this->wpdb->reply_step = '1311';
		PersonalReply::applyReply( $this->send() );
		$this->assertSame( '<div dir="ltr"><p>Hi Sam,</p></div>', PersonalReply::active()['body'] );
		$this->assertSame( [ 57, 'funnel_email_campaign', 'gk_personal_reply' ], end( $this->wpdb->queries )[1] );
	}

	public function test_quoted_html_has_no_open_pixel() {
		$html = '<html><body><p>Hi</p><img src="https://www.gravitykit.com/?fluentcrm=1&#038;route=open&#038;_e_hash=x" alt="" width="1" height="1" /></body></html>';

		$this->assertSame( '<p>Hi</p>', PersonalReply::quotable( $html ) );
	}

	public function test_earlier_email_without_a_stored_message_id_sends_a_plain_personal_email() {
		$this->withEarlierEmail();
		$this->wpdb->meta = [];

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'Quick question', $atts['subject'] );
		$this->assertNull( $this->header( $atts['headers'], 'References' ) );
	}

	public function test_database_error_sends_a_plain_personal_email() {
		$this->withEarlierEmail();
		$this->wpdb->last_error = 'Table missing';

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'Quick question', $atts['subject'] );
	}

	public function test_broadcast_email_is_left_alone() {
		$headers = [ 'Content-Type: text/html' ];

		$this->assertSame( $headers, PersonalReply::prepare( $headers, [], null, $this->email( 'gk_personal_reply', 'campaign' ) ) );
		$this->assertSame( $headers, PersonalReply::prepare( $headers, [], null, null ) );
	}

	public function test_marker_with_another_token_is_removed_and_ignored() {
		$atts = PersonalReply::applyReply( [ 'subject' => 's', 'message' => 'm', 'headers' => "From: a@b.c\r\n" . PersonalReply::HEADER . ": forged" ] );

		$this->assertSame( 'From: a@b.c', $atts['headers'] );
		$this->assertNull( PersonalReply::active() );
	}

	public function test_ses_response_is_stored_with_the_references_the_email_was_sent_with() {
		$this->withEarlierEmail();
		PersonalReply::applyReply( $this->send() );

		$raw = "Date: Fri, 4 Dec 2026\r\nFrom: =?UTF-8?Q?Zack_K=C3=A4tz?=\r\n <zack@gravitykit.com>\r\nSubject: x\r\n\r\nFrom: body line";
		PersonalReply::captureMessageId(
			[ 'response' => [ 'code' => 200 ], 'body' => '<SendRawEmailResponse><SendRawEmailResult><MessageId>010f01a2-aaaa-000000</MessageId></SendRawEmailResult></SendRawEmailResponse>' ],
			'response',
			'Requests',
			[ 'body' => 'Action=SendRawEmail&RawMessage.Data=' . rawurlencode( base64_encode( $raw ) ) ],
			'https://email.us-east-2.amazonaws.com/'
		);
		PersonalReply::captureMessageId( [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>other</MessageId>' ], 'response', '', [ 'body' => 'Action=SendRawEmail' ], 'https://email.us-east-2.amazonaws.com/' );

		$this->assertCount( 1, $this->wpdb->inserts );
		[ $table, $row ] = $this->wpdb->inserts[0];
		$this->assertSame( 'wp_fc_meta', $table );
		$this->assertSame( [ 'gk_campaign_email', 900, 'message_id' ], [ $row['object_type'], $row['object_id'], $row['key'] ] );
		$this->assertSame(
			[ 'id' => '<010f01a2-aaaa-000000@us-east-2.amazonses.com>', 'references' => self::EARLIER_ID, 'subject' => 'Re: Your GravityView license', 'from' => 'Zack Kätz <zack@gravitykit.com>', 'body' => '', 'replied_to' => 880 ],
			json_decode( $row['value'], true )
		);
	}

	public function test_reply_to_a_reply_reuses_the_subject_it_was_sent_with() {
		$this->withEarlierEmail();
		$this->wpdb->meta[880] = json_encode( [ 'id' => self::EARLIER_ID, 'references' => '<first@x.com>', 'subject' => 'Re: The first subject' ] );

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertSame( 'Re: The first subject', $atts['subject'] );
		$this->assertSame( '<first@x.com> ' . self::EARLIER_ID, $this->header( $atts['headers'], 'References' ) );
	}

	public function test_first_reply_keeps_references_through_gravity_smtp() {
		$this->withEarlierEmail();
		$atts = PersonalReply::applyReply( $this->send() );

		$headers = PersonalReply::keepReferences( $atts['headers'] );

		$this->assertSame( ' ' . self::EARLIER_ID, $headers['References'] );
		$this->assertSame( self::EARLIER_ID, $this->header( array_filter( $headers, 'is_int', ARRAY_FILTER_USE_KEY ), 'In-Reply-To' ) );
		$this->assertNull( $this->header( array_filter( $headers, 'is_int', ARRAY_FILTER_USE_KEY ), 'References' ) );
		$this->assertSame( $headers, PersonalReply::keepReferences( $headers ) );
	}

	public function test_other_emails_keep_their_headers_in_gravity_smtp() {
		$headers = [ 'References: <a@b.c>' ];

		$this->assertSame( $headers, PersonalReply::keepReferences( $headers ) );
	}

	public function test_fallback_reason_is_stored_with_the_email() {
		$this->withEarlierEmail();
		$this->wpdb->meta = [];
		PersonalReply::applyReply( $this->send() );

		PersonalReply::captureMessageId( [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>m1</MessageId>' ], 'response', '', [ 'body' => 'Action=SendRawEmail' ], 'https://email.us-east-2.amazonaws.com/' );

		$value = json_decode( $this->wpdb->inserts[0][1]['value'], true );
		$this->assertSame( 'no_message_id', $value['fallback'] );
		$this->assertArrayNotHasKey( 'replied_to', $value );
	}

	public function test_non_reply_email_stores_no_outcome() {
		$email = $this->email( 'simple' );
		$atts  = PersonalReply::applyReply( [ 'subject' => 's', 'message' => 'm', 'headers' => PersonalReply::prepare( [], [], null, $email ) ] );

		PersonalReply::captureMessageId( [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>m2</MessageId>' ], 'response', '', [ 'body' => 'Action=SendRawEmail' ], 'https://email.us-east-2.amazonaws.com/' );

		$value = json_decode( $this->wpdb->inserts[0][1]['value'], true );
		$this->assertSame( [ 'id', 'references', 'subject', 'from', 'body' ], array_keys( $value ) );
		$this->assertSame( 's', $atts['subject'] );
	}

	public function test_quote_names_the_from_the_earlier_email_went_out_with() {
		$this->withEarlierEmail();
		$this->wpdb->meta[880] = json_encode( [ 'id' => self::EARLIER_ID, 'from' => 'GravityKit <hello@gravitykit.com>', 'body' => '<p>x</p>' ] );

		$atts = PersonalReply::applyReply( $this->send() );

		$this->assertStringContainsString( 'PM GravityKit &lt;hello@gravitykit.com&gt; wrote:', $atts['message'] );
		$this->assertStringNotContainsString( 'Zack with GravityKit', $atts['message'] );
	}

	public function test_from_in_a_mailgun_request() {
		$this->assertSame( 'Zack <zack@gravitykit.com>', PersonalReply::fromInRequest( [ 'body' => [ 'from' => "Zack <zack@gravitykit.com>\r\n" ] ] ) );
		$this->assertNull( PersonalReply::fromInRequest( [ 'body' => 'Action=SendRawEmail' ] ) );
		$this->assertNull( PersonalReply::fromInRequest( null ) );
	}

	public function test_deleting_contacts_deletes_their_rows() {
		PersonalReply::deleteForContacts( [ '12', 0, 40 ] );
		PersonalReply::deleteForContacts( [] );

		$this->assertCount( 1, $this->wpdb->queries );
		$this->assertStringContainsString( 'ce.subscriber_id IN (%d,%d)', $this->wpdb->queries[0][0] );
		$this->assertSame( [ [ 'gk_campaign_email', 12, 40 ] ], $this->wpdb->queries[0][1] );
	}

	public function test_old_rows_are_deleted_in_batches_by_site_time() {
		PersonalReply::deleteOld();

		$this->assertCount( 3, $this->wpdb->queries, 'Stops after a batch under 1000.' );
		$cutoff = $this->wpdb->queries[0][1][1];
		$this->assertSame( wp_date( 'Y-m-d', time() - 180 * DAY_IN_SECONDS ), substr( $cutoff, 0, 10 ) );
	}

	public function test_nothing_is_stored_outside_an_automation_send() {
		PersonalReply::captureMessageId( [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>x</MessageId>' ], 'response', '', [ 'body' => 'Action=SendRawEmail' ], 'https://email.us-east-2.amazonaws.com/' );

		$this->assertSame( [], $this->wpdb->inserts );
	}

	/**
	 * @dataProvider responses
	 */
	public function test_message_id_from_response( $response, $args, $url, $expected ) {
		$this->assertSame( $expected, PersonalReply::messageIdFromResponse( $response, $args, $url ) );
	}

	public function responses(): array {
		$ses  = [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>010f-abc-000000</MessageId>' ];
		$send = [ 'body' => 'Action=SendRawEmail&Version=2010-12-01' ];

		return [
			'SES us-east-2'          => [ $ses, $send, 'https://email.us-east-2.amazonaws.com/', '<010f-abc-000000@us-east-2.amazonses.com>' ],
			'SES us-east-1'          => [ $ses, $send, 'https://email.us-east-1.amazonaws.com/', '<010f-abc-000000@email.amazonses.com>' ],
			'SES array body'         => [ $ses, [ 'body' => [ 'Action' => 'SendRawEmail' ] ], 'https://email.eu-west-1.amazonaws.com/', '<010f-abc-000000@eu-west-1.amazonses.com>' ],
			'SES other action'       => [ $ses, [ 'body' => 'Action=GetSendQuota' ], 'https://email.us-east-2.amazonaws.com/', null ],
			'SES error'              => [ [ 'response' => [ 'code' => 400 ], 'body' => '<MessageId>x</MessageId>' ], $send, 'https://email.us-east-2.amazonaws.com/', null ],
			'SES odd id'             => [ [ 'response' => [ 'code' => 200 ], 'body' => '<MessageId>a>b</MessageId>' ], $send, 'https://email.us-east-2.amazonaws.com/', null ],
			'Mailgun'                => [ [ 'response' => [ 'code' => 200 ], 'body' => '{"id":"<20261204.abc@mg.gravitykit.com>","message":"Queued."}' ], [], 'https://api.mailgun.net/v3/mg.gravitykit.com/messages', '<20261204.abc@mg.gravitykit.com>' ],
			'Mailgun EU, bare id'    => [ [ 'response' => [ 'code' => 200 ], 'body' => '{"id":"x@mg.example.com"}' ], [], 'https://api.eu.mailgun.net/v3/mg.example.com/messages', '<x@mg.example.com>' ],
			'Mailgun other endpoint' => [ [ 'response' => [ 'code' => 200 ], 'body' => '{"id":"x@y"}' ], [], 'https://api.mailgun.net/v3/domains', null ],
			'Other host'             => [ $ses, $send, 'https://example.com/', null ],
			'WP_Error'               => [ null, $send, 'https://email.us-east-2.amazonaws.com/', null ],
		];
	}

	public function test_reply_subject() {
		$this->assertSame( 'Re: Hello', PersonalReply::replySubject( 'Hello' ) );
		$this->assertSame( 'RE: Hello', PersonalReply::replySubject( ' RE: Hello ' ) );
		$this->assertSame( 'Re: Two lines', PersonalReply::replySubject( "Two\r\nlines" ) );
	}

	public function test_references_chain_drops_bad_ids_and_keeps_the_last_ten() {
		$older = [];
		for ( $i = 1; $i <= 12; $i++ ) {
			$older[] = "<m{$i}@x.com>";
		}

		$refs = explode( ' ', PersonalReply::references( implode( ' ', $older ) . ' junk <m3@x.com>', '<new@x.com>' ) );

		$this->assertCount( 8, $refs );
		$this->assertSame( '<new@x.com>', end( $refs ) );
		$this->assertNotContains( 'junk', $refs );
		$this->assertSame( '<a@b>', PersonalReply::references( '', '<a@b>' ) );
	}

	public function test_quoted_body_drops_head_styles_and_comments() {
		$html = '<html><head><title>x</title><style>p{color:red}</style></head><body><!-- pixel --><style>a{}</style><p>Text</p><script>1</script></body></html>';

		$this->assertSame( '<p>Text</p>', PersonalReply::bodyContent( $html ) );
	}

	public function test_quote_without_a_send_time_still_names_the_sender() {
		$quote = PersonalReply::quoteHtml( '', 'Zack <zack@gravitykit.com>', '<p>x</p>' );

		$this->assertStringContainsString( '>Zack &lt;zack@gravitykit.com&gt; wrote:<br>', $quote );
	}
}
