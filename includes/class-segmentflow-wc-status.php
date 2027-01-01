<?php
/**
 * Report the connected store's plugin settings without waiting for an order.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/** Only the background job makes a request. No shopper data is sent. */
final class Segmentflow_WC_Status {
	public const HOOK = 'segmentflow_report_wc_status';

	/** Use the same connection as WooCommerce webhooks. */
	public function __construct(
		private Segmentflow_Options $options,
		private Segmentflow_API $api
	) {}

	/** Existing stores also run this after automatic plugin upgrades. */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'schedule' ] );
		add_action( self::HOOK, [ $this, 'report' ] );
		foreach ( [ 'wc_sms_opt_out', 'wc_enabled', 'webhook_secret' ] as $key ) {
			add_action( 'add_option_segmentflow_' . $key, [ $this, 'schedule' ] );
			add_action( 'update_option_segmentflow_' . $key, [ $this, 'schedule' ] );
		}
	}

	/** A plain WordPress site has no WooCommerce webhook connection. */
	private function connected(): bool {
		return $this->options->is_connected()
			&& (bool) $this->options->get( 'organization_id' )
			&& (bool) $this->options->get( 'webhook_secret' );
	}

	/** Mirror the gates that register the checkout choice, including the integration toggle. */
	private function enabled(): bool {
		return Segmentflow_Helper::is_woocommerce_active()
			&& $this->options->is_wc_enabled()
			&& (bool) $this->options->get( 'wc_sms_opt_out' );
	}

	/** Queue a single job for a changed setting, a new version or the daily refresh. */
	public function schedule(): void {
		if ( ! $this->connected() ) {
			return;
		}

		$last = $this->options->get( 'wc_status_sent', [] );
		if ( ( $last['version'] ?? null ) === SEGMENTFLOW_VERSION
			&& ( $last['enabled'] ?? null ) === $this->enabled()
			&& ( $last['organization'] ?? null ) === $this->options->get( 'organization_id' )
			&& ( $last['time'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/** Read current settings when the job runs, even after a quick on/off or disconnect. */
	public function report(): void {
		if ( ! $this->connected() ) {
			return;
		}

		$organization = (string) $this->options->get( 'organization_id' );
		$body         = [
			'version'             => SEGMENTFLOW_VERSION,
			'smsSoftOptInEnabled' => $this->enabled(),
			'reportedAt'          => ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s.v\Z' ),
		];
		$secret       = (string) $this->options->get( 'webhook_secret' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WooCommerce signatures are base64-encoded HMACs.
		$signature = base64_encode( hash_hmac( 'sha256', wp_json_encode( $body ), $secret, true ) );
		$response  = $this->api->request(
			'POST',
			'/api/v1/public/webhooks/woocommerce/' . rawurlencode( $organization ) . '/plugin-status',
			$body,
			[ 'X-WC-Webhook-Signature' => $signature ]
		);

		if ( ! $response['success'] || true !== ( $response['data']['success'] ?? false ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::HOOK );
			return;
		}
		$this->options->set(
			'wc_status_sent',
			[
				'version'      => SEGMENTFLOW_VERSION,
				'enabled'      => $body['smsSoftOptInEnabled'],
				'organization' => $organization,
				'time'         => time(),
			]
		);
	}
}
