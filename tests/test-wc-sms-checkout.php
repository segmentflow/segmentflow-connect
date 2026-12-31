<?php
/**
 * Checkout refusal capture for the order webhook.
 *
 * @package Segmentflow_Connect
 */

/** The two WooCommerce checkouts must agree on the order attribute. */
class Test_WC_SMS_Checkout extends WP_UnitTestCase {
	/** Skip on the WordPress-only test environment. */
	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'Requires WooCommerce.' );
		}
	}

	/** One setting covers both checkouts until it is turned off. */
	public function test_automatic_start_date(): void {
		Segmentflow_Admin_Settings::register_woocommerce();
		update_option( 'segmentflow_wc_sms_opt_out', true );
		$this->assertSame( gmdate( 'Y-m-d' ), get_option( 'segmentflow_wc_sms_since' ) );
		update_option( 'segmentflow_wc_sms_since', '2025-01-01' );
		update_option( 'segmentflow_wc_sms_opt_out', true );

		$order   = new WC_Order();
		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'additional_fields', [ 'segmentflow/refuse-sms' => false ] );
		Segmentflow_WC_SMS_Checkout::block_order( $order, $request );
		$this->assertSame( '2025-01-01', $order->get_meta( 'segmentflow_sms_since' ) );
		$request->set_param( 'additional_fields', [] );
		Segmentflow_WC_SMS_Checkout::block_order( $order, $request );
		$this->assertSame( '', $order->get_meta( 'segmentflow_sms' ) );
		$this->assertSame( '', $order->get_meta( 'segmentflow_sms_since' ) );
		update_option( 'segmentflow_wc_sms_opt_out', false );
		$this->assertFalse( get_option( 'segmentflow_wc_sms_since' ) );
		update_option( 'segmentflow_wc_sms_opt_out', true );
		$this->assertSame( gmdate( 'Y-m-d' ), get_option( 'segmentflow_wc_sms_since' ) );
	}

	/** The checkout never preselects an answer. */
	public function test_classic_field_label(): void {
		ob_start();
		Segmentflow_WC_SMS_Checkout::classic_field();
		$field = ob_get_clean();
		$this->assertStringContainsString( 'No marketing texts, please.', $field );
		$this->assertStringContainsString( 'value="declined"', $field );
		$this->assertStringNotContainsString( 'checked', $field );
	}

	/** A missing marker (for example, express checkout) proves nothing. */
	public function test_classic_choice(): void {
		update_option( 'segmentflow_wc_sms_since', '2025-01-01' );
		$order = new WC_Order();
		try {
			unset( $_POST['segmentflow_sms'] );
			Segmentflow_WC_SMS_Checkout::classic_order( $order );
			$this->assertSame( '', $order->get_meta( 'segmentflow_sms' ) );
			foreach ( [ 'offered', 'declined' ] as $choice ) {
				$_POST['segmentflow_sms'] = $choice;
				Segmentflow_WC_SMS_Checkout::classic_order( $order );
				$this->assertSame( $choice, $order->get_meta( 'segmentflow_sms' ) );
				$this->assertSame( 'offered' === $choice ? '2025-01-01' : '', $order->get_meta( 'segmentflow_sms_since' ) );
			}
		} finally {
			unset( $_POST['segmentflow_sms'] );
		}
	}

	/** False is a rendered checkbox. Omitting the field is a different case. */
	public function test_block_choice(): void {
		$order   = new WC_Order();
		$request = new WP_REST_Request( 'POST' );
		Segmentflow_WC_SMS_Checkout::block_order( $order, $request );
		$this->assertSame( '', $order->get_meta( 'segmentflow_sms' ) );
		$request->set_param( 'additional_fields', [ 'segmentflow/refuse-sms' => false ] );
		Segmentflow_WC_SMS_Checkout::block_order( $order, $request );
		$this->assertSame( 'offered', $order->get_meta( 'segmentflow_sms' ) );
		$request->set_param( 'additional_fields', [ 'segmentflow/refuse-sms' => true ] );
		Segmentflow_WC_SMS_Checkout::block_order( $order, $request );
		$this->assertSame( 'declined', $order->get_meta( 'segmentflow_sms' ) );
	}
}
