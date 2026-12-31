<?php
/**
 * Optional refusal of SMS marketing on a WooCommerce order.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/** Records the checkout choice without creating an SMS subscription. */
final class Segmentflow_WC_SMS_Checkout {
	private const FIELD = 'segmentflow/refuse-sms';

	/** Support shortcode and block checkouts. */
	public static function register_hooks(): void {
		add_action( 'woocommerce_after_checkout_billing_form', [ self::class, 'classic_field' ] );
		add_action( 'woocommerce_checkout_create_order', [ self::class, 'classic_order' ] );
		add_action( 'woocommerce_init', [ self::class, 'block_field' ] );
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', [ self::class, 'block_script' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ self::class, 'block_order' ], 10, 2 );
	}

	/** The choice is a refusal. An unchecked box never means express consent. */
	private static function label(): string {
		return __( 'No marketing texts, please. Otherwise, we may text you about similar products. Opt out free anytime.', 'segmentflow-connect' );
	}

	/** Only a checkout that renders the field posts the hidden fallback. */
	public static function classic_field(): void {
		echo '<input type="hidden" name="segmentflow_sms" value="offered">';
		echo '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox"><input type="checkbox" name="segmentflow_sms" value="declined"> ';
		echo esc_html( self::label() );
		echo '</label>';
	}

	/**
	 * Store the buyer's selection on the order before the first save.
	 *
	 * @param WC_Order $order WooCommerce order.
	 */
	public static function classic_order( WC_Order $order ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce validates checkout before creating the order.
		$value = isset( $_POST['segmentflow_sms'] ) && is_string( $_POST['segmentflow_sms'] ) ? sanitize_key( wp_unslash( $_POST['segmentflow_sms'] ) ) : '';
		self::record_choice( $order, $value );
	}

	/** Pass an untouched checkbox to the Store API only when the checkout displayed it. */
	public static function block_script(): void {
		wp_enqueue_script(
			'segmentflow-sms-checkout',
			SEGMENTFLOW_URL . 'assets/js/sms-checkout.iife.js',
			[ 'wc-blocks-checkout-events', 'wc-blocks-data-store', 'wp-data' ],
			SEGMENTFLOW_VERSION,
			true
		);
	}

	/** A per-order field avoids remembering a previous order's answer. */
	public static function block_field(): void {
		if ( function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			woocommerce_register_additional_checkout_field(
				[
					'id'       => self::FIELD,
					'label'    => self::label(),
					'location' => 'order',
					'type'     => 'checkbox',
					'required' => false,
				]
			);
		}
	}

	/**
	 * Require an explicit field value. Express checkouts can omit it.
	 *
	 * @param WC_Order        $order   Checkout order.
	 * @param WP_REST_Request $request Validated Store API request.
	 */
	public static function block_order( WC_Order $order, WP_REST_Request $request ): void {
		$fields = $request->get_param( 'additional_fields' );
		$value  = $fields[ self::FIELD ] ?? null;
		self::record_choice( $order, is_bool( $value ) ? ( $value ? 'declined' : 'offered' ) : '' );
	}

	/**
	 * A block checkout may update the same draft order several times.
	 *
	 * @param WC_Order $order  Checkout order.
	 * @param string   $choice The submitted choice or an empty string.
	 */
	private static function record_choice( WC_Order $order, string $choice ): void {
		$order->delete_meta_data( 'segmentflow_sms_since' );
		if ( ! in_array( $choice, [ 'offered', 'declined' ], true ) ) {
			if ( 'offered' === $order->get_meta( 'segmentflow_sms' ) ) {
				$order->delete_meta_data( 'segmentflow_sms' );
			}
			return;
		}
		$order->update_meta_data( 'segmentflow_sms', $choice );
		$since = get_option( 'segmentflow_wc_sms_since' );
		if ( 'offered' === $choice && $since ) {
			$order->update_meta_data( 'segmentflow_sms_since', $since );
		}
	}
}
