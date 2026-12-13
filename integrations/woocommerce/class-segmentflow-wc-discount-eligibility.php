<?php
/**
 * Segmentflow WooCommerce discount eligibility.
 *
 * A coupon made by Segmentflow can be limited to returning customers (who
 * have a paid order in the store) or to new customers (who have none). The
 * choice is saved as coupon meta by the discount endpoints and enforced
 * here, twice:
 *
 *   1. When the code is applied, and whenever WooCommerce re-checks the
 *      cart's coupons, through `woocommerce_coupon_is_valid`. A shopper the
 *      store can't identify yet (a guest who hasn't typed an email) keeps the
 *      code in the cart; the decision waits for checkout.
 *   2. At checkout, with the billing email the shopper submitted: classic
 *      checkout through `woocommerce_after_checkout_validation`, block
 *      checkout through `woocommerce_checkout_validate_order_before_payment`.
 *
 * WooCommerce also re-checks the cart's coupons by itself on the cart page and
 * early in classic checkout. It removes a refused code and only says that it
 * is invalid, so `woocommerce_coupon_error` puts our reason in that notice.
 *
 * Earlier orders are matched by customer account or by billing email, and
 * only orders with a paid status (`wc_get_is_paid_statuses()`) count.
 *
 * The hooks run whenever WooCommerce is active, whether or not the plugin is
 * connected, so a code never becomes wider than the merchant chose.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Segmentflow_WC_Discount_Eligibility
 */
class Segmentflow_WC_Discount_Eligibility {

	/**
	 * Anyone can use the code.
	 */
	public const EVERYONE = 'everyone';

	/**
	 * Only shoppers with an earlier paid order can use the code.
	 */
	public const RETURNING_CUSTOMERS = 'returning_customers';

	/**
	 * Only shoppers without an earlier paid order can use the code.
	 */
	public const NEW_CUSTOMERS = 'new_customers';

	/**
	 * Coupon meta key holding the eligibility. A coupon without it is for everyone.
	 */
	public const META_KEY = '_segmentflow_eligibility';

	/**
	 * Every eligibility value this plugin can apply.
	 *
	 * @return string[]
	 */
	public static function supported_values(): array {
		return [ self::EVERYONE, self::RETURNING_CUSTOMERS, self::NEW_CUSTOMERS ];
	}

	/**
	 * Whether the plugin knows how to apply an eligibility value.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	public static function is_supported( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::supported_values(), true );
	}

	/**
	 * The eligibility saved on a coupon. Coupons without the meta (made by
	 * hand, or by an older plugin) are for everyone.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return string
	 */
	public static function get_for_coupon( WC_Coupon $coupon ): string {
		$value = $coupon->get_meta( self::META_KEY, true );
		return self::is_supported( $value ) ? $value : self::EVERYONE;
	}

	/**
	 * Register the WooCommerce hooks that enforce eligibility.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_coupon_is_valid', [ $this, 'filter_coupon_is_valid' ], 10, 3 );
		add_filter( 'woocommerce_coupon_error', [ $this, 'filter_removed_coupon_error' ], 10, 3 );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_classic_checkout' ], 10, 2 );
		add_action( 'woocommerce_checkout_validate_order_before_payment', [ $this, 'validate_order_before_payment' ], 10, 2 );
	}

	// =========================================================================
	// Hooks
	// =========================================================================

	/**
	 * Refuse the code when the shopper is known and doesn't match its eligibility.
	 *
	 * WooCommerce catches the exception and shows its message to the shopper.
	 *
	 * @param bool          $valid     Whether WooCommerce considers the coupon valid so far.
	 * @param WC_Coupon     $coupon    The coupon.
	 * @param WC_Discounts|null $discounts The discounts object (wraps a cart or an order).
	 * @return bool
	 * @throws Exception When the shopper can't use the code.
	 */
	public function filter_coupon_is_valid( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon ) {
			return $valid;
		}

		$object = $discounts instanceof WC_Discounts ? $discounts->get_object() : null;

		if ( $object instanceof WC_Order ) {
			$message = $this->refusal_for_order( $coupon, $object );
		} else {
			$message = $this->refusal_message( $coupon, get_current_user_id(), $this->session_emails() );
		}

		if ( null !== $message ) {
			throw new Exception( esc_html( $message ), (int) WC_Coupon::E_WC_COUPON_INVALID_FILTERED );
		}

		return $valid;
	}

	/**
	 * Say why a code was removed from the cart, when eligibility is the reason.
	 *
	 * WooCommerce validates the coupon, then asks for the "removed" message on
	 * the same object, which still holds the reason it was refused. A code
	 * removed for any other reason keeps WooCommerce's message.
	 *
	 * @param string         $error  The message for the shopper.
	 * @param int            $code   WooCommerce coupon error code.
	 * @param WC_Coupon|null $coupon The coupon.
	 * @return string
	 */
	public function filter_removed_coupon_error( $error, $code, $coupon = null ) {
		if ( WC_Coupon::E_WC_COUPON_INVALID_REMOVED !== (int) $code || ! $coupon instanceof WC_Coupon ) {
			return $error;
		}

		$message = $this->refusal_message( $coupon, get_current_user_id(), $this->session_emails() );
		if ( null === $message || esc_html( $message ) !== $coupon->get_error_message() ) {
			return $error;
		}

		return esc_html( $message );
	}

	/**
	 * Classic checkout: check every applied code against the submitted billing email.
	 *
	 * WooCommerce has usually removed a refused code by now (see
	 * filter_removed_coupon_error()). This catches one it kept because the
	 * submitted email didn't reach the session. The code is removed and the
	 * order is stopped with the reason, so the shopper sees the new total
	 * before paying.
	 *
	 * @param array    $data   Posted checkout data.
	 * @param WP_Error $errors Checkout errors.
	 */
	public function validate_classic_checkout( $data, $errors ): void {
		if ( ! $errors instanceof WP_Error || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$emails = [];
		if ( is_array( $data ) && isset( $data['billing_email'] ) ) {
			$emails[] = (string) $data['billing_email'];
		}
		$customer_id = get_current_user_id();
		if ( $customer_id > 0 ) {
			$emails[] = (string) wp_get_current_user()->user_email;
		}

		foreach ( WC()->cart->get_applied_coupons() as $code ) {
			$message = $this->refusal_message( new WC_Coupon( $code ), $customer_id, $emails );
			if ( null === $message ) {
				continue;
			}
			WC()->cart->remove_coupon( $code );
			$errors->add( 'segmentflow_coupon_not_eligible', $message );
		}
	}

	/**
	 * Block checkout: check every code on the order before payment.
	 *
	 * @param WC_Order $order  The order about to be paid.
	 * @param WP_Error $errors Validation errors; any error stops the payment.
	 */
	public function validate_order_before_payment( $order, $errors ): void {
		if ( ! $order instanceof WC_Order || ! $errors instanceof WP_Error ) {
			return;
		}

		foreach ( $order->get_coupon_codes() as $code ) {
			$message = $this->refusal_for_order( new WC_Coupon( $code ), $order );
			if ( null === $message ) {
				continue;
			}
			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->remove_coupon( $code );
			}
			$errors->add( 'segmentflow_coupon_not_eligible', $message );
		}
	}

	// =========================================================================
	// Decision
	// =========================================================================

	/**
	 * Why the shopper can't use the code, or null when they can.
	 *
	 * A shopper with neither an account nor an email is not known yet: the
	 * code is allowed, and checkout decides.
	 *
	 * @param WC_Coupon $coupon           The coupon.
	 * @param int       $customer_id      The shopper's user ID, or 0 for a guest.
	 * @param string[]  $emails           Emails that identify the shopper.
	 * @param int       $exclude_order_id An order not to count (the one being placed).
	 * @return string|null
	 */
	public function refusal_message( WC_Coupon $coupon, int $customer_id, array $emails, int $exclude_order_id = 0 ): ?string {
		$eligibility = self::get_for_coupon( $coupon );
		if ( self::EVERYONE === $eligibility ) {
			return null;
		}

		$emails = self::normalize_emails( $emails );
		if ( $customer_id <= 0 && empty( $emails ) ) {
			return null;
		}

		$has_ordered = $this->has_paid_order( $customer_id, $emails, $exclude_order_id );
		$code        = strtoupper( (string) $coupon->get_code() );

		if ( self::RETURNING_CUSTOMERS === $eligibility && ! $has_ordered ) {
			return sprintf(
				/* translators: %s: coupon code */
				__( 'Sorry, the code "%s" is only for customers who have ordered from us before.', 'segmentflow-connect' ),
				$code
			);
		}

		if ( self::NEW_CUSTOMERS === $eligibility && $has_ordered ) {
			return sprintf(
				/* translators: %s: coupon code */
				__( 'Sorry, the code "%s" is only for your first order with us.', 'segmentflow-connect' ),
				$code
			);
		}

		return null;
	}

	/**
	 * Whether the shopper has an earlier paid order, by account or by email.
	 *
	 * @param int      $customer_id      The shopper's user ID, or 0 for a guest.
	 * @param string[] $emails           Normalized emails.
	 * @param int      $exclude_order_id An order not to count.
	 * @return bool
	 */
	private function has_paid_order( int $customer_id, array $emails, int $exclude_order_id ): bool {
		$base = [
			'type'     => 'shop_order',
			'status'   => wc_get_is_paid_statuses(),
			'limit'    => 1,
			'return'   => 'ids',
			'exclude'  => $exclude_order_id > 0 ? [ $exclude_order_id ] : [],
			'paginate' => false,
		];

		if ( $customer_id > 0 && ! empty( wc_get_orders( array_merge( $base, [ 'customer_id' => $customer_id ] ) ) ) ) {
			return true;
		}

		foreach ( $emails as $email ) {
			if ( ! empty( wc_get_orders( array_merge( $base, [ 'billing_email' => $email ] ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The refusal for a code on an order, identified by the order's customer and billing email.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @param WC_Order  $order  The order.
	 * @return string|null
	 */
	private function refusal_for_order( WC_Coupon $coupon, WC_Order $order ): ?string {
		$customer_id = (int) $order->get_customer_id();
		$emails      = [ (string) $order->get_billing_email() ];
		if ( $customer_id > 0 ) {
			$user = get_userdata( $customer_id );
			if ( $user ) {
				$emails[] = (string) $user->user_email;
			}
		}

		return $this->refusal_message( $coupon, $customer_id, $emails, (int) $order->get_id() );
	}

	/**
	 * Emails known for the current shopper: the billing email in the session
	 * and, when logged in, the account email.
	 *
	 * @return string[]
	 */
	private function session_emails(): array {
		$emails = [];
		if ( function_exists( 'WC' ) && WC()->customer instanceof WC_Customer ) {
			$emails[] = (string) WC()->customer->get_billing_email();
		}
		if ( is_user_logged_in() ) {
			$emails[] = (string) wp_get_current_user()->user_email;
		}
		return $emails;
	}

	/**
	 * Lower-case, sanitize, and de-duplicate emails; drop empty ones.
	 *
	 * @param string[] $emails Raw emails.
	 * @return string[]
	 */
	private static function normalize_emails( array $emails ): array {
		$normalized = array_map(
			static fn( $email ) => strtolower( sanitize_email( (string) $email ) ),
			$emails
		);
		return array_values( array_unique( array_filter( $normalized ) ) );
	}
}
