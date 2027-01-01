<?php
/**
 * Plugin reports use WooCommerce authentication, independent of checkout traffic.
 *
 * @package Segmentflow_Connect
 */

/** Intercept the actual HTTP client so these tests never contact a live store. */
class Test_WC_Status extends WP_UnitTestCase {
	private Segmentflow_Options $options;
	private Segmentflow_WC_Status $status;
	private array $requests = [];
	private bool $succeed   = true;

	/** Set up a connected store. */
	public function set_up(): void {
		parent::set_up();
		$this->options = new Segmentflow_Options();
		$this->status  = new Segmentflow_WC_Status( $this->options, new Segmentflow_API( $this->options ) );
		$this->options->create_defaults();
		$this->options->set( 'write_key', 'test-key' );
		$this->options->set( 'organization_id', 'org-1' );
		$this->options->set( 'webhook_secret', 'test-secret' );
		add_filter( 'pre_http_request', [ $this, 'intercept' ], 10, 3 );
	}

	/** Capture the signed request. */
	public function intercept( $response, $args, $url ) {
		$this->requests[] = [ $url, $args ];
		return $this->succeed ? [
			'response' => [ 'code' => 200 ],
			'body'     => '{"success":true}',
		] : new WP_Error( 'offline' );
	}

	/** Simulate a one-off cron event after WordPress has removed it from the queue. */
	private function run_job(): void {
		$this->assertNotFalse( wp_next_scheduled( Segmentflow_WC_Status::HOOK ) );
		wp_clear_scheduled_hook( Segmentflow_WC_Status::HOOK );
		do_action( Segmentflow_WC_Status::HOOK );
	}

	/** Sign only plugin state, including false, and refresh after a change. */
	public function test_status_changes_and_daily_refresh(): void {
		update_option( 'active_plugins', [ 'woocommerce/woocommerce.php' ] );
		$this->status->schedule();
		$this->assertCount( 0, $this->requests );
		$this->run_job();
		[ $url, $args ] = $this->requests[0];
		$this->assertStringEndsWith( '/api/v1/public/webhooks/woocommerce/org-1/plugin-status', $url );
		$this->assertSame( 'POST', $args['method'] );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Check the signature against the exact request body.
		$this->assertSame( hash_hmac( 'sha256', $args['body'], 'test-secret', true ), base64_decode( $args['headers']['X-WC-Webhook-Signature'], true ) );
		$body = json_decode( $args['body'], true );
		$this->assertSame( [ 'version', 'smsSoftOptInEnabled', 'reportedAt' ], array_keys( $body ) );
		$this->assertSame( SEGMENTFLOW_VERSION, $body['version'] );
		$this->assertFalse( $body['smsSoftOptInEnabled'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $body['reportedAt'] );
		$this->status->schedule();
		$this->assertFalse( wp_next_scheduled( Segmentflow_WC_Status::HOOK ) );

		$this->options->set( 'wc_sms_opt_out', true );
		$this->run_job();
		$this->assertTrue( json_decode( $this->requests[1][1]['body'], true )['smsSoftOptInEnabled'] );
		$this->options->set( 'wc_sms_opt_out', false );
		$this->run_job();
		$this->assertFalse( json_decode( $this->requests[2][1]['body'], true )['smsSoftOptInEnabled'] );
		$this->options->set( 'wc_sms_opt_out', true );
		$this->run_job();
		$this->options->set( 'wc_enabled', false );
		$this->run_job();
		$this->assertFalse( json_decode( $this->requests[4][1]['body'], true )['smsSoftOptInEnabled'] );

		$last         = $this->options->get( 'wc_status_sent' );
		$last['time'] = time() - DAY_IN_SECONDS;
		$this->options->set( 'wc_status_sent', $last );
		$this->status->schedule();
		$this->run_job();
		$this->assertCount( 6, $this->requests );
	}

	/** A version change requires no reconnect or checkout. */
	public function test_upgrade_and_retry(): void {
		$this->status->schedule();
		$this->run_job();
		$last            = $this->options->get( 'wc_status_sent' );
		$last['version'] = '2.8.0';
		$this->options->set( 'wc_status_sent', $last );
		$this->succeed = false;
		$this->status->schedule();
		$this->run_job();
		$this->assertSame( $last, $this->options->get( 'wc_status_sent' ) );
		$this->assertGreaterThan( time(), wp_next_scheduled( Segmentflow_WC_Status::HOOK ) );
		$this->succeed = true;
		$this->run_job();
		$this->assertSame( SEGMENTFLOW_VERSION, $this->options->get( 'wc_status_sent' )['version'] );
	}

	/** A queued job must stop after disconnect. */
	public function test_no_report_without_a_bridge(): void {
		$this->options->delete( 'webhook_secret' );
		wp_clear_scheduled_hook( Segmentflow_WC_Status::HOOK );
		$this->status->schedule();
		$this->status->report();
		$this->assertFalse( wp_next_scheduled( Segmentflow_WC_Status::HOOK ) );
		$this->assertCount( 0, $this->requests );
	}
}
