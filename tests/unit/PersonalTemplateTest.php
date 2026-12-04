<?php

use CustomCRM\Email\PersonalTemplate;
use PHPUnit\Framework\TestCase;

class PersonalTemplateTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['test_filters'] = [];
	}

	private function email( string $template, array $settings = [] ) {
		$campaign                  = new stdClass();
		$campaign->design_template = $template;
		$campaign->settings        = $settings;

		$email           = new stdClass();
		$email->campaign = $campaign;

		return $email;
	}

	public function test_register_adds_template_render_tracking_and_header_hooks() {
		PersonalTemplate::register();

		foreach ( [ 'fluent_crm/email_design_templates', 'fluent_crm/email-design-template-gk_personal', 'fluentcrm_email_body_text', 'fluent_crm/enable_unsub_header' ] as $hook ) {
			$this->assertArrayHasKey( $hook, $GLOBALS['test_filters'], $hook );
		}
	}

	public function test_template_is_added_to_the_picker_with_the_plain_left_config() {
		$templates = PersonalTemplate::addTemplate( [
			'simple'  => [ 'id' => 'simple' ],
			'classic' => [ 'id' => 'classic', 'config' => [ 'body_bg_color' => '#fff' ] ],
		] );

		$this->assertSame( [ 'simple', 'classic', 'gk_personal' ], array_keys( $templates ) );
		$this->assertSame( 'Personal', $templates['gk_personal']['label'] );
		$this->assertTrue( $templates['gk_personal']['use_gutenberg'] );
		$this->assertSame( [ 'body_bg_color' => '#fff' ], $templates['gk_personal']['config'] );
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $templates['gk_personal']['image'] );
	}

	public function test_template_list_that_is_not_an_array_is_returned_unchanged() {
		$this->assertNull( PersonalTemplate::addTemplate( null ) );
	}

	public function test_render_has_the_body_and_no_footer_or_browser_link() {
		$html = PersonalTemplate::render( 'raw', [
			'email_body'  => '<p>Hi Sam,</p>',
			'preHeader'   => '',
			'footer_text' => '<p>PO Box 5 <a href="https://example.com/unsubscribe">Unsubscribe</a></p>',
		] );

		$this->assertStringContainsString( '<p>Hi Sam,</p>', $html );
		$this->assertStringNotContainsString( 'Unsubscribe', $html );
		$this->assertStringNotContainsString( 'crm_global_email_footer', $html );
		$this->assertStringNotContainsString( 'web_preview_url', $html );
		$this->assertStringNotContainsString( 'display:none', $html );
	}

	public function test_render_hides_an_escaped_preheader() {
		$html = PersonalTemplate::render( '', [ 'email_body' => '<p>x</p>', 'preHeader' => 'Quick <question>' ] );

		$this->assertStringContainsString( 'display:none', $html );
		$this->assertStringContainsString( 'Quick &lt;question&gt;', $html );
	}

	public function test_personal_email_has_open_and_click_tracking_turned_off() {
		$email = $this->email( 'gk_personal', [ 'open_tracker' => 'yes', 'other' => 1 ] );

		$this->assertSame( 'body', PersonalTemplate::disableTracking( 'body', null, $email ) );
		$this->assertSame( 'no', $email->campaign->settings['open_tracker'] );
		$this->assertSame( 'no', $email->campaign->settings['click_tracker'] );
		$this->assertSame( 1, $email->campaign->settings['other'] );
	}

	public function test_other_templates_keep_their_tracking() {
		$email = $this->email( 'simple', [ 'open_tracker' => 'yes' ] );

		PersonalTemplate::disableTracking( 'body', null, $email );

		$this->assertSame( [ 'open_tracker' => 'yes' ], $email->campaign->settings );
	}

	public function test_email_without_a_campaign_is_left_alone() {
		$email           = new stdClass();
		$email->campaign = null;

		$this->assertSame( 'body', PersonalTemplate::disableTracking( 'body', null, $email ) );
		$this->assertSame( 'body', PersonalTemplate::disableTracking( 'body', null, null ) );
		$this->assertTrue( PersonalTemplate::disableUnsubscribeHeader( true, [], null, $email ) );
	}

	public function test_personal_email_gets_no_unsubscribe_header() {
		$this->assertFalse( PersonalTemplate::disableUnsubscribeHeader( true, [], null, $this->email( 'gk_personal' ) ) );
	}

	public function test_other_templates_keep_the_unsubscribe_header() {
		$this->assertTrue( PersonalTemplate::disableUnsubscribeHeader( true, [], null, $this->email( 'simple' ) ) );
	}
}
