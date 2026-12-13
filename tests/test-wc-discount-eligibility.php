<?php
/**
 * Tests for discount eligibility enforcement (segmentflow-main#4056).
 *
 * "Returning customers" codes work only for shoppers with an earlier paid
 * order; "New customers" codes only for shoppers without one. The shopper is
 * matched by account or by billing email. These tests drive WooCommerce's own
 * coupon validation (WC_Discounts::is_coupon_valid) and the two checkout
 * hooks, and check what the shopper is told.
 *
 * @package Segmentflow_Connect
 */

/**
 * Class Test_WC_Discount_Eligibility
 */
class Test_WC_Discount_Eligibility extends WP_UnitTestCase {

	/**
	 * Refusal shown to a first-time buyer of a returning-customers code.
	 */
	private const RETURNING_ONLY = 'is only for customers who have ordered from us before';

	/**
	 * Refusal shown to a returning buyer of a new-customers code.
	 */
	private const NEW_ONLY = 'is only for your first order with us';

	/**
	 * The enforcement under test.
	 */
	private Segmentflow_WC_Discount_Eligibility $eligibility;

	/**
	 * Skip without WooCommerce; register the hooks.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WC_Coupon' ) || ! class_exists( 'Segmentflow_WC_Discount_Eligibility' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active in this environment.' );
		}

		// Hooks are restored by WP_UnitTestCase::tear_down(); a second
		// registration next to the plugin's own is harmless.
		$this->eligibility = new Segmentflow_WC_Discount_Eligibility();
		$this->eligibility->register_hooks();
	}

	/**
	 * Log out between tests.
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
			WC()->cart->set_applied_coupons( [] );
		}
		if ( function_exists( 'WC' ) && WC()->customer ) {
			WC()->customer->set_billing_email( '' );
		}
		parent::tear_down();
	}

	// =========================================================================
	// Checkout check: guest, by billing email (block checkout validates the order)
	// =========================================================================

	/**
	 * "Returning customers" refuses a first-time guest.
	 */
	public function test_returning_refuses_first_time_guest(): void {
		$coupon = $this->make_coupon( 'BACK10', 'returning_customers' );
		$order  = $this->checkout_order( 'BACK10', 'first@example.com' );

		$this->assert_refused( $coupon, $order, self::RETURNING_ONLY );
	}

	/**
	 * "Returning customers" accepts a guest whose billing email has a paid order.
	 */
	public function test_returning_accepts_returning_guest(): void {
		$coupon = $this->make_coupon( 'BACK11', 'returning_customers' );
		$this->paid_order( 0, 'Returning@Example.com' );
		$order = $this->checkout_order( 'BACK11', 'returning@example.com' );

		$this->assert_accepted( $coupon, $order );
	}

	/**
	 * "New customers" accepts a first-time guest.
	 */
	public function test_new_accepts_first_time_guest(): void {
		$coupon = $this->make_coupon( 'WELCOME11', 'new_customers' );
		$order  = $this->checkout_order( 'WELCOME11', 'first@example.com' );

		$this->assert_accepted( $coupon, $order );
	}

	/**
	 * "New customers" refuses a guest whose billing email has a paid order.
	 */
	public function test_new_refuses_returning_guest(): void {
		$coupon = $this->make_coupon( 'WELCOME12', 'new_customers' );
		$this->paid_order( 0, 'returning@example.com' );
		$order = $this->checkout_order( 'WELCOME12', 'returning@example.com' );

		$this->assert_refused( $coupon, $order, self::NEW_ONLY );
	}

	/**
	 * Only paid orders count: a pending order doesn't make a returning customer.
	 */
	public function test_unpaid_order_does_not_count(): void {
		$coupon  = $this->make_coupon( 'BACK12', 'returning_customers' );
		$pending = wc_create_order();
		$pending->set_billing_email( 'pending@example.com' );
		$pending->set_status( 'pending' );
		$pending->save();
		$order = $this->checkout_order( 'BACK12', 'pending@example.com' );

		$this->assert_refused( $coupon, $order, self::RETURNING_ONLY );
	}

	// =========================================================================
	// Checkout check: logged-in customer, by account
	// =========================================================================

	/**
	 * "Returning customers" refuses a logged-in customer without paid orders.
	 */
	public function test_returning_refuses_first_time_customer(): void {
		$coupon  = $this->make_coupon( 'BACK20', 'returning_customers' );
		$user_id = self::factory()->user->create( [ 'user_email' => 'newbie@example.com' ] );
		$order   = $this->checkout_order( 'BACK20', 'newbie@example.com', $user_id );

		$this->assert_refused( $coupon, $order, self::RETURNING_ONLY );
	}

	/**
	 * "Returning customers" accepts a logged-in customer whose account has a
	 * paid order, even under another billing email.
	 */
	public function test_returning_accepts_customer_by_account(): void {
		$coupon  = $this->make_coupon( 'BACK21', 'returning_customers' );
		$user_id = self::factory()->user->create( [ 'user_email' => 'loyal@example.com' ] );
		$this->paid_order( $user_id, 'old-address@example.com' );
		$order = $this->checkout_order( 'BACK21', 'new-address@example.com', $user_id );

		$this->assert_accepted( $coupon, $order );
	}

	/**
	 * "New customers" refuses a logged-in customer whose account has a paid order.
	 */
	public function test_new_refuses_returning_customer_by_account(): void {
		$coupon  = $this->make_coupon( 'WELCOME21', 'new_customers' );
		$user_id = self::factory()->user->create( [ 'user_email' => 'loyal2@example.com' ] );
		$this->paid_order( $user_id, 'old-address2@example.com' );
		$order = $this->checkout_order( 'WELCOME21', 'new-address2@example.com', $user_id );

		$this->assert_refused( $coupon, $order, self::NEW_ONLY );
	}

	/**
	 * "New customers" accepts a logged-in customer without paid orders.
	 */
	public function test_new_accepts_first_time_customer(): void {
		$coupon  = $this->make_coupon( 'WELCOME22', 'new_customers' );
		$user_id = self::factory()->user->create( [ 'user_email' => 'fresh@example.com' ] );
		$order   = $this->checkout_order( 'WELCOME22', 'fresh@example.com', $user_id );

		$this->assert_accepted( $coupon, $order );
	}

	// =========================================================================
	// When the code is applied (cart)
	// =========================================================================

	/**
	 * An unknown guest keeps either code in the cart; checkout decides.
	 */
	public function test_unknown_guest_is_allowed_when_code_is_applied(): void {
		$returning = $this->make_coupon( 'BACK30', 'returning_customers' );
		$new       = $this->make_coupon( 'WELCOME30', 'new_customers' );

		$this->assertTrue( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $returning ) );
		$this->assertTrue( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $new ) );
	}

	/**
	 * A logged-in customer is known when the code is applied.
	 */
	public function test_logged_in_customer_is_checked_when_code_is_applied(): void {
		$returning = $this->make_coupon( 'BACK31', 'returning_customers' );
		$new       = $this->make_coupon( 'WELCOME31', 'new_customers' );
		$user_id   = self::factory()->user->create( [ 'user_email' => 'cart-newbie@example.com' ] );
		wp_set_current_user( $user_id );

		$refused = ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $returning );
		$this->assertWPError( $refused );
		$this->assertStringContainsString( self::RETURNING_ONLY, $refused->get_error_message() );
		$this->assertTrue( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $new ) );
	}

	/**
	 * A guest whose billing email is already in the session is checked by it.
	 */
	public function test_guest_with_session_email_is_checked_when_code_is_applied(): void {
		$new = $this->make_coupon( 'WELCOME32', 'new_customers' );
		$this->paid_order( 0, 'session@example.com' );
		WC()->customer->set_billing_email( 'session@example.com' );

		$refused = ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $new );
		$this->assertWPError( $refused );
		$this->assertStringContainsString( self::NEW_ONLY, $refused->get_error_message() );
	}

	/**
	 * Codes for everyone are never checked against order history.
	 */
	public function test_everyone_code_is_not_restricted(): void {
		$coupon = $this->make_coupon( 'ALL10', 'everyone' );
		$this->paid_order( 0, 'anyone@example.com' );
		$order = $this->checkout_order( 'ALL10', 'anyone@example.com' );

		$this->assert_accepted( $coupon, $order );
		$this->assertNull( $this->eligibility->refusal_message( $coupon, 0, [ 'first@example.com' ] ) );
	}

	// =========================================================================
	// Classic checkout hook
	// =========================================================================

	/**
	 * Classic checkout stops the order, says why and removes the refused code.
	 */
	public function test_classic_checkout_refuses_first_time_guest_and_removes_code(): void {
		$this->make_coupon( 'BACK40', 'returning_customers' );
		$this->make_coupon( 'ALL40', 'everyone' );
		$cart = $this->cart();
		$cart->set_applied_coupons( [ 'back40', 'all40' ] );

		$errors = new WP_Error();
		$this->eligibility->validate_classic_checkout( [ 'billing_email' => 'first@example.com' ], $errors );

		$this->assertSame( [ 'segmentflow_coupon_not_eligible' ], $errors->get_error_codes() );
		$this->assertStringContainsString( self::RETURNING_ONLY, $errors->get_error_message() );
		$this->assertSame( [ 'all40' ], array_values( $cart->get_applied_coupons() ) );
	}

	/**
	 * Classic checkout lets a returning guest through with the code.
	 */
	public function test_classic_checkout_accepts_returning_guest(): void {
		$this->make_coupon( 'BACK41', 'returning_customers' );
		$this->paid_order( 0, 'returning@example.com' );
		$cart = $this->cart();
		$cart->set_applied_coupons( [ 'back41' ] );

		$errors = new WP_Error();
		$this->eligibility->validate_classic_checkout( [ 'billing_email' => 'returning@example.com' ], $errors );

		$this->assertFalse( $errors->has_errors() );
		$this->assertSame( [ 'back41' ], array_values( $cart->get_applied_coupons() ) );
	}

	/**
	 * Classic checkout tells a first-time guest why the code was refused, when
	 * the code was applied before the email was known. WooCommerce re-checks the
	 * cart's coupons, and removes refused ones, before our checkout hook runs.
	 */
	public function test_classic_place_order_says_returning_customers_only(): void {
		$this->make_coupon( 'BACK43', 'returning_customers' );

		$messages = $this->place_classic_order( 'back43', 'first@example.com' );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( self::RETURNING_ONLY, $messages[0] );
		$this->assertSame( [], $this->cart()->get_applied_coupons() );
	}

	/**
	 * Classic checkout tells a returning guest why a new-customers code was refused.
	 */
	public function test_classic_place_order_says_first_order_only(): void {
		$this->make_coupon( 'WELCOME43', 'new_customers' );
		$this->paid_order( 0, 'returning@example.com' );

		$messages = $this->place_classic_order( 'welcome43', 'returning@example.com' );

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( self::NEW_ONLY, $messages[0] );
		$this->assertSame( [], $this->cart()->get_applied_coupons() );
	}

	/**
	 * An eligible guest places a classic order with the code and sees no error.
	 */
	public function test_classic_place_order_accepts_returning_guest(): void {
		$this->make_coupon( 'BACK44', 'returning_customers' );
		$this->paid_order( 0, 'returning@example.com' );

		$this->assertSame( [], $this->place_classic_order( 'back44', 'returning@example.com' ) );
		$this->assertSame( [ 'back44' ], array_values( $this->cart()->get_applied_coupons() ) );
	}

	/**
	 * A code removed for another reason keeps WooCommerce's own message, even
	 * when the shopper isn't eligible for it either.
	 */
	public function test_classic_place_order_keeps_woocommerce_message_for_other_reasons(): void {
		$coupon = $this->make_coupon( 'BACK45', 'returning_customers' );
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();

		$messages = $this->place_classic_order( 'back45', 'first@example.com' );

		$this->assertCount( 1, $messages );
		$this->assertStringNotContainsString( self::RETURNING_ONLY, $messages[0] );
		$this->assertStringContainsString( 'back45', $messages[0] );
	}

	/**
	 * Block checkout's order validation hook refuses a returning guest's new-customers code.
	 */
	public function test_block_checkout_hook_refuses_returning_guest(): void {
		$this->make_coupon( 'WELCOME42', 'new_customers' );
		$this->paid_order( 0, 'returning@example.com' );
		$order = $this->checkout_order( 'WELCOME42', 'returning@example.com' );

		$errors = new WP_Error();
		do_action( 'woocommerce_checkout_validate_order_before_payment', $order, $errors );

		$this->assertContains( 'segmentflow_coupon_not_eligible', $errors->get_error_codes() );
		$this->assertStringContainsString( self::NEW_ONLY, $errors->get_error_message( 'segmentflow_coupon_not_eligible' ) );
	}

	// =========================================================================
	// helpers
	// =========================================================================

	/**
	 * Assert WooCommerce refuses the code on the order, with the given reason.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @param WC_Order  $order  The order being placed.
	 * @param string    $reason Expected part of the refusal.
	 */
	private function assert_refused( WC_Coupon $coupon, WC_Order $order, string $reason ): void {
		$result = ( new WC_Discounts( $order ) )->is_coupon_valid( $coupon );
		$this->assertWPError( $result );
		$this->assertStringContainsString( $reason, $result->get_error_message() );
	}

	/**
	 * Assert WooCommerce accepts the code on the order.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @param WC_Order  $order  The order being placed.
	 */
	private function assert_accepted( WC_Coupon $coupon, WC_Order $order ): void {
		$result = ( new WC_Discounts( $order ) )->is_coupon_valid( $coupon );
		$this->assertTrue( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * Make a percentage coupon with an eligibility.
	 *
	 * @param string $code        Coupon code.
	 * @param string $eligibility Eligibility value.
	 * @return WC_Coupon
	 */
	private function make_coupon( string $code, string $eligibility ): WC_Coupon {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '10' );
		$coupon->update_meta_data( Segmentflow_WC_Discount_Eligibility::META_KEY, $eligibility );
		$coupon->save();
		return new WC_Coupon( $coupon->get_id() );
	}

	/**
	 * Make an earlier, paid order.
	 *
	 * @param int    $customer_id   User ID, or 0 for a guest.
	 * @param string $billing_email Billing email.
	 * @return WC_Order
	 */
	private function paid_order( int $customer_id, string $billing_email ): WC_Order {
		$order = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->set_billing_email( $billing_email );
		$order->set_total( 50 );
		$order->set_status( 'completed' );
		$order->save();
		return $order;
	}

	/**
	 * The order being placed at checkout, carrying the code.
	 *
	 * @param string $code          Coupon code.
	 * @param string $billing_email Billing email submitted at checkout.
	 * @param int    $customer_id   User ID, or 0 for a guest.
	 * @return WC_Order
	 */
	private function checkout_order( string $code, string $billing_email, int $customer_id = 0 ): WC_Order {
		$order = wc_create_order( [ 'customer_id' => $customer_id ] );
		$order->set_billing_email( $billing_email );
		$item = new WC_Order_Item_Coupon();
		$item->set_code( $code );
		$order->add_item( $item );
		$order->set_status( 'checkout-draft' );
		$order->save();
		return $order;
	}

	/**
	 * Run the classic checkout's own validation, as "Place order" does: the
	 * submitted email is saved to the session first, then WooCommerce checks
	 * the cart and fires the checkout hooks.
	 *
	 * @param string $code          Code applied before the email was known.
	 * @param string $billing_email Billing email submitted at checkout.
	 * @return string[] Every error about the code that the shopper sees.
	 */
	private function place_classic_order( string $code, string $billing_email ): array {
		$cart = $this->cart();
		$cart->set_applied_coupons( [ $code ] );
		wc_clear_notices();
		WC()->customer->set_billing_email( $billing_email );

		$data     = [
			'billing_email'             => $billing_email,
			'billing_country'           => 'US',
			'shipping_country'          => 'US',
			'ship_to_different_address' => false,
			'shipping_method'           => [],
			'payment_method'            => '',
		];
		$errors   = new WP_Error();
		$validate = new ReflectionMethod( WC_Checkout::class, 'validate_checkout' );
		if ( PHP_VERSION_ID < 80100 ) {
			$validate->setAccessible( true );
		}
		$validate->invokeArgs( WC()->checkout(), [ &$data, &$errors ] );

		$messages = array_merge(
			array_column( wc_get_notices( 'error' ), 'notice' ),
			$errors->get_error_messages( 'segmentflow_coupon_not_eligible' )
		);
		wc_clear_notices();

		return array_values(
			array_filter(
				$messages,
				static fn( $message ) => false !== stripos( $message, $code )
			)
		);
	}

	/**
	 * WooCommerce's cart, loaded for the request.
	 *
	 * @return WC_Cart
	 */
	private function cart(): WC_Cart {
		if ( ! WC()->cart ) {
			wc_load_cart();
		}
		return WC()->cart;
	}
}
