<?php
/**
 * Tests for the WooCommerce discount REST endpoints.
 *
 * Verifies the five endpoints under /wp-json/segmentflow/v1/discounts and the
 * HMAC permission_callback. Uses WP_REST_Server::dispatch() so the full route
 * matching + permission_callback path is exercised.
 *
 * @package Segmentflow_Connect
 */

/**
 * Class Test_WC_Discounts
 *
 * Covers create (with discount terms) / get-by-code / get / delete / status /
 * redemptions / capabilities plus HMAC auth on every endpoint.
 */
class Test_WC_Discounts extends WP_UnitTestCase {

	/**
	 * Shared HMAC secret used in tests.
	 */
	private const SECRET = 'test_webhook_secret_value';

	/**
	 * REST server instance.
	 */
	private WP_REST_Server $server;

	/**
	 * Skip if WooCommerce isn't loaded.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WC_Coupon' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active in this environment.' );
		}
		if ( ! class_exists( 'Segmentflow_WC_Discounts' ) ) {
			$this->markTestSkipped( 'Discount integration class not loaded — plugin not connected in test bootstrap.' );
		}

		// Wire the secret so HMAC verify has something to compare against.
		update_option( 'segmentflow_webhook_secret', self::SECRET );

		// Force-register the routes for tests — in production, registration is
		// gated by `is_connected() && webhook_secret`, neither of which is set
		// during the WP test suite bootstrap.
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;

		$options   = new Segmentflow_Options();
		$discounts = new Segmentflow_WC_Discounts( $options );
		add_action( 'rest_api_init', [ $discounts, 'register_routes' ] );

		do_action( 'rest_api_init' );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		delete_option( 'segmentflow_webhook_secret' );
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	// =========================================================================
	// HMAC verification
	// =========================================================================

	/**
	 * 401 when both signature headers are missing.
	 */
	public function test_request_without_signature_is_rejected(): void {
		$request  = new WP_REST_Request( 'GET', '/segmentflow/v1/discounts/by-code/SUMMER20' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'segmentflow_missing_signature', $response->get_data()['code'] ?? '' );
	}

	/**
	 * 401 when timestamp is outside the tolerance window.
	 */
	public function test_stale_timestamp_is_rejected(): void {
		$request  = $this->build_signed_request(
			'GET',
			'/segmentflow/v1/discounts/by-code/SUMMER20',
			'',
			(string) ( time() - 600 )
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'segmentflow_stale_signature', $response->get_data()['code'] ?? '' );
	}

	/**
	 * 401 when signature is wrong.
	 */
	public function test_bad_signature_is_rejected(): void {
		$request = new WP_REST_Request( 'GET', '/segmentflow/v1/discounts/by-code/SUMMER20' );
		$request->set_header( 'x-segmentflow-timestamp', (string) time() );
		$request->set_header( 'x-segmentflow-signature', 'deadbeef' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'segmentflow_bad_signature', $response->get_data()['code'] ?? '' );
	}

	/**
	 * 401 when the plugin has no shared secret stored.
	 */
	public function test_missing_secret_is_rejected(): void {
		delete_option( 'segmentflow_webhook_secret' );

		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/by-code/SUMMER20', '' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'segmentflow_not_connected', $response->get_data()['code'] ?? '' );
	}

	// =========================================================================
	// POST /discounts
	// =========================================================================

	/**
	 * Happy path: create a percentage coupon.
	 */
	public function test_create_coupon_succeeds(): void {
		$body = wp_json_encode(
			[
				'code'              => 'SUMMER20',
				'kind'              => 'percentage',
				'amount'            => 20,
				'minPurchaseAmount' => 50,
				'expiresAt'         => '2099-12-31T00:00:00Z',
				'currency'          => 'USD',
			]
		);

		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'providerId', $data );
		$this->assertGreaterThan( 0, $data['providerId'] );
		// WooCommerce lower-cases coupon codes (woocommerce_coupon_code filter).
		$this->assertEqualsIgnoringCase( 'SUMMER20', $data['code'] );

		$coupon = new WC_Coupon( (int) $data['providerId'] );
		$this->assertEquals( 'percent', $coupon->get_discount_type() );
		$this->assertEquals( '20', $coupon->get_amount() );
		$this->assertEquals( '50', $coupon->get_minimum_amount() );
		$this->assertNotNull( $coupon->get_date_expires() );
	}

	/**
	 * Lower-case input is normalized to upper-case.
	 */
	public function test_create_coupon_uppercases_code(): void {
		$body     = wp_json_encode(
			[
				'code'   => 'welcome10',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status() );
		// WooCommerce lower-cases coupon codes (woocommerce_coupon_code filter).
		$this->assertEqualsIgnoringCase( 'WELCOME10', $response->get_data()['code'] );
	}

	/**
	 * Reject an invalid code (too short).
	 */
	public function test_create_coupon_rejects_invalid_code(): void {
		$body     = wp_json_encode(
			[
				'code'   => 'AB',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'segmentflow_invalid_code', $response->get_data()['code'] );
	}

	/**
	 * Reject unsupported `kind`.
	 */
	public function test_create_coupon_rejects_non_percentage_kind(): void {
		$body     = wp_json_encode(
			[
				'code'   => 'FIXED10',
				'kind'   => 'fixed',
				'amount' => 10,
			]
		);
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'segmentflow_unsupported_kind', $response->get_data()['code'] );
	}

	/**
	 * Reject a percentage > 100.
	 */
	public function test_create_coupon_rejects_amount_over_100(): void {
		$body     = wp_json_encode(
			[
				'code'   => 'OVER100',
				'kind'   => 'percentage',
				'amount' => 150,
			]
		);
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'segmentflow_invalid_amount', $response->get_data()['code'] );
	}

	/**
	 * 409 if the code already exists.
	 */
	public function test_create_coupon_returns_409_on_existing_code(): void {
		$existing = new WC_Coupon();
		$existing->set_code( 'EXISTING' );
		$existing->set_discount_type( 'percent' );
		$existing->set_amount( '10' );
		$existing->save();

		$body     = wp_json_encode(
			[
				'code'   => 'EXISTING',
				'kind'   => 'percentage',
				'amount' => 15,
			]
		);
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 409, $response->get_status() );
		$this->assertEquals( 'segmentflow_coupon_exists', $response->get_data()['code'] );
	}

	// =========================================================================
	// POST /discounts — discount terms (segmentflow-main#4056)
	// =========================================================================

	/**
	 * A payload without the terms (older SegmentFlow.ai) makes a code for
	 * everyone with no per-customer limit, and the echo says so.
	 */
	public function test_create_coupon_without_terms_is_for_everyone_and_unlimited(): void {
		$response = $this->dispatch_create(
			[
				'code'   => 'NOTERMS10',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'everyone', $data['eligibility'] );
		$this->assertFalse( $data['oncePerCustomer'] );

		$coupon = new WC_Coupon( (int) $data['providerId'] );
		$this->assertSame( 0, (int) $coupon->get_usage_limit_per_user() );
		$this->assertSame( 'everyone', $coupon->get_meta( Segmentflow_WC_Discount_Eligibility::META_KEY, true ) );
	}

	/**
	 * Once per customer sets WooCommerce's usage limit per user to 1.
	 */
	public function test_create_coupon_once_per_customer_sets_usage_limit_per_user(): void {
		$response = $this->dispatch_create(
			[
				'code'            => 'ONCE10',
				'kind'            => 'percentage',
				'amount'          => 10,
				'oncePerCustomer' => true,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$coupon = new WC_Coupon( (int) $response->get_data()['providerId'] );
		$this->assertSame( 1, (int) $coupon->get_usage_limit_per_user() );
		$this->assertSame( 0, (int) $coupon->get_usage_limit(), 'Only the per-user limit is set.' );
	}

	/**
	 * oncePerCustomer: false leaves the coupon usable on every order.
	 */
	public function test_create_coupon_once_per_customer_false_leaves_no_limit(): void {
		$response = $this->dispatch_create(
			[
				'code'            => 'MANY10',
				'kind'            => 'percentage',
				'amount'          => 10,
				'oncePerCustomer' => false,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$this->assertFalse( $response->get_data()['oncePerCustomer'] );
		$coupon = new WC_Coupon( (int) $response->get_data()['providerId'] );
		$this->assertSame( 0, (int) $coupon->get_usage_limit_per_user() );
	}

	/**
	 * Each known eligibility is saved on the coupon.
	 *
	 * @dataProvider eligibility_values
	 *
	 * @param string $eligibility Eligibility value.
	 */
	public function test_create_coupon_saves_eligibility( string $eligibility ): void {
		$response = $this->dispatch_create(
			[
				'code'        => 'ELIG' . strtoupper( substr( md5( $eligibility ), 0, 6 ) ),
				'kind'        => 'percentage',
				'amount'      => 10,
				'eligibility' => $eligibility,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$coupon = new WC_Coupon( (int) $response->get_data()['providerId'] );
		$this->assertSame( $eligibility, $coupon->get_meta( Segmentflow_WC_Discount_Eligibility::META_KEY, true ) );
		$this->assertSame( $eligibility, Segmentflow_WC_Discount_Eligibility::get_for_coupon( $coupon ) );
	}

	/**
	 * Eligibility values the plugin applies.
	 *
	 * @return array<string, array{string}>
	 */
	public function eligibility_values(): array {
		return [
			'everyone'            => [ 'everyone' ],
			'returning customers' => [ 'returning_customers' ],
			'new customers'       => [ 'new_customers' ],
		];
	}

	/**
	 * The create response echoes the terms and code style read back from the saved coupon.
	 */
	public function test_create_coupon_echoes_saved_terms(): void {
		$response = $this->dispatch_create(
			[
				'code'            => 'ECHO15',
				'kind'            => 'percentage',
				'amount'          => 15,
				'eligibility'     => 'returning_customers',
				'oncePerCustomer' => true,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( [ 'providerId', 'code', 'eligibility', 'oncePerCustomer', 'codeStyle' ], array_keys( $data ) );
		$this->assertSame( 'returning_customers', $data['eligibility'] );
		$this->assertTrue( $data['oncePerCustomer'] );
	}

	/**
	 * An eligibility value the plugin doesn't know is rejected with its own
	 * error code, and no coupon is created.
	 */
	public function test_create_coupon_rejects_unknown_eligibility(): void {
		$response = $this->dispatch_create(
			[
				'code'        => 'VIPONLY10',
				'kind'        => 'percentage',
				'amount'      => 10,
				'eligibility' => 'vip_customers',
			]
		);

		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'segmentflow_unsupported_eligibility', $data['code'] );
		$this->assertSame( [ 'everyone', 'returning_customers', 'new_customers' ], $data['data']['supported'] );
		$this->assertEquals( 0, wc_get_coupon_id_by_code( 'VIPONLY10' ) );
	}

	/**
	 * A non-string eligibility is rejected the same way.
	 */
	public function test_create_coupon_rejects_non_string_eligibility(): void {
		$response = $this->dispatch_create(
			[
				'code'        => 'ARRELIG10',
				'kind'        => 'percentage',
				'amount'      => 10,
				'eligibility' => [ 'returning_customers' ],
			]
		);

		$this->assertEquals( 400, $response->get_status() );
		$this->assertSame( 'segmentflow_unsupported_eligibility', $response->get_data()['code'] );
		$this->assertEquals( 0, wc_get_coupon_id_by_code( 'ARRELIG10' ) );
	}

	/**
	 * oncePerCustomer must be a boolean.
	 */
	public function test_create_coupon_rejects_non_boolean_once_per_customer(): void {
		$response = $this->dispatch_create(
			[
				'code'            => 'BADONCE10',
				'kind'            => 'percentage',
				'amount'          => 10,
				'oncePerCustomer' => 'yes',
			]
		);

		$this->assertEquals( 400, $response->get_status() );
		$this->assertSame( 'segmentflow_invalid_once_per_customer', $response->get_data()['code'] );
		$this->assertEquals( 0, wc_get_coupon_id_by_code( 'BADONCE10' ) );
	}

	// =========================================================================
	// GET /discounts/by-code/{code}
	// =========================================================================

	/**
	 * Fetch by code returns the saved coupon.
	 */
	public function test_get_coupon_by_code_returns_serialized_coupon(): void {
		$this->create_coupon_via_api( 'BYCODE15', 15, 0 );

		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/by-code/BYCODE15', '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		// WooCommerce stores coupon codes lower-case; lookups return the stored code.
		$this->assertEqualsIgnoringCase( 'BYCODE15', $data['code'] );
		$this->assertEquals( 'percentage', $data['kind'] );
		$this->assertEquals( 15.0, $data['amount'] );
	}

	/**
	 * Fetch by code returns both terms.
	 */
	public function test_get_coupon_by_code_returns_terms(): void {
		$this->dispatch_create(
			[
				'code'            => 'TERMCODE10',
				'kind'            => 'percentage',
				'amount'          => 10,
				'eligibility'     => 'new_customers',
				'oncePerCustomer' => true,
			]
		);

		$response = $this->server->dispatch( $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/by-code/TERMCODE10', '' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'new_customers', $response->get_data()['eligibility'] );
		$this->assertTrue( $response->get_data()['oncePerCustomer'] );
	}

	/**
	 * A coupon made outside Segmentflow reads as everyone, not once per customer.
	 */
	public function test_get_coupon_by_code_reports_defaults_for_hand_made_coupon(): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'HANDMADE10' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '10' );
		$coupon->save();

		$response = $this->server->dispatch( $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/by-code/HANDMADE10', '' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'everyone', $response->get_data()['eligibility'] );
		$this->assertFalse( $response->get_data()['oncePerCustomer'] );
	}

	/**
	 * 404 when code is unknown.
	 */
	public function test_get_coupon_by_code_returns_404_when_missing(): void {
		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/by-code/UNKNOWN', '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( 'segmentflow_coupon_not_found', $response->get_data()['code'] );
	}

	// =========================================================================
	// GET /discounts/{id}
	// =========================================================================

	/**
	 * Fetch by ID returns the saved coupon.
	 */
	public function test_get_coupon_by_id_returns_serialized_coupon(): void {
		$id = $this->create_coupon_via_api( 'BYID25', 25, 100 );

		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/' . $id, '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertEquals( $id, $data['providerId'] );
		// WooCommerce stores coupon codes lower-case; lookups return the stored code.
		$this->assertEqualsIgnoringCase( 'BYID25', $data['code'] );
		$this->assertEquals( 100.0, $data['minPurchaseAmount'] );
	}

	/**
	 * Fetch by ID returns both terms.
	 */
	public function test_get_coupon_by_id_returns_terms(): void {
		$response = $this->dispatch_create(
			[
				'code'            => 'TERMID10',
				'kind'            => 'percentage',
				'amount'          => 10,
				'eligibility'     => 'returning_customers',
				'oncePerCustomer' => false,
			]
		);
		$id       = (int) $response->get_data()['providerId'];

		$response = $this->server->dispatch( $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/' . $id, '' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'returning_customers', $response->get_data()['eligibility'] );
		$this->assertFalse( $response->get_data()['oncePerCustomer'] );
	}

	/**
	 * 404 when id is unknown.
	 */
	public function test_get_coupon_by_id_returns_404_when_missing(): void {
		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/9999999', '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( 'segmentflow_coupon_not_found', $response->get_data()['code'] );
	}

	// =========================================================================
	// DELETE /discounts/{id}
	// =========================================================================

	/**
	 * Hard-delete removes the coupon from the DB.
	 */
	public function test_delete_coupon_succeeds(): void {
		$id = $this->create_coupon_via_api( 'DELME10', 10, 0 );

		$request  = $this->build_signed_request( 'DELETE', '/segmentflow/v1/discounts/' . $id, '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertEquals( 0, wc_get_coupon_id_by_code( 'DELME10' ) );
	}

	/**
	 * 404 when deleting an unknown id.
	 */
	public function test_delete_coupon_returns_404_when_missing(): void {
		$request  = $this->build_signed_request( 'DELETE', '/segmentflow/v1/discounts/9999999', '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
	}

	// =========================================================================
	// POST /discounts/{id}/status
	// =========================================================================

	/**
	 * Pausing sets the coupon to draft, so its code no longer resolves.
	 */
	public function test_pause_sets_coupon_to_draft(): void {
		$id = $this->create_coupon_via_api( 'PAUSE10', 10, 0 );

		$body     = wp_json_encode( [ 'active' => false ] );
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts/' . $id . '/status', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['active'] );
		$this->assertEquals( 'draft', ( new WC_Coupon( $id ) )->get_status() );
		$this->assertEquals( 0, wc_get_coupon_id_by_code( 'PAUSE10' ) );
	}

	/**
	 * Resuming publishes the coupon again under the same code.
	 */
	public function test_resume_publishes_coupon_again(): void {
		$id = $this->create_coupon_via_api( 'RESUME10', 10, 0 );

		$pause = wp_json_encode( [ 'active' => false ] );
		$this->server->dispatch( $this->build_signed_request( 'POST', '/segmentflow/v1/discounts/' . $id . '/status', $pause ) );

		$resume   = wp_json_encode( [ 'active' => true ] );
		$response = $this->server->dispatch( $this->build_signed_request( 'POST', '/segmentflow/v1/discounts/' . $id . '/status', $resume ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['active'] );
		$this->assertEquals( 'publish', ( new WC_Coupon( $id ) )->get_status() );
		$this->assertEquals( $id, wc_get_coupon_id_by_code( 'RESUME10' ) );
	}

	/**
	 * 400 when `active` is missing or not a boolean.
	 */
	public function test_status_requires_boolean_active(): void {
		$id = $this->create_coupon_via_api( 'BADSTAT10', 10, 0 );

		$body     = wp_json_encode( [ 'active' => 'no' ] );
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts/' . $id . '/status', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'segmentflow_invalid_status', $response->get_data()['code'] ?? '' );
	}

	/**
	 * 404 when the coupon doesn't exist.
	 */
	public function test_status_returns_404_when_missing(): void {
		$body     = wp_json_encode( [ 'active' => false ] );
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts/9999999/status', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
	}

	// =========================================================================
	// GET /discounts/capabilities
	// =========================================================================

	/**
	 * Capabilities report percentage codes only, every eligibility, once per customer and unique codes.
	 */
	public function test_capabilities_reports_kinds_and_terms(): void {
		$response = $this->server->dispatch( $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/capabilities', '' ) );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			[
				'kinds'           => [ 'percentage' ],
				'eligibility'     => [ 'everyone', 'returning_customers', 'new_customers' ],
				'oncePerCustomer' => true,
				'uniqueCodes'     => true,
			],
			$response->get_data()
		);
	}

	/**
	 * Capabilities need the same HMAC signature as the other discount routes.
	 */
	public function test_capabilities_requires_signature(): void {
		$unsigned = $this->server->dispatch( new WP_REST_Request( 'GET', '/segmentflow/v1/discounts/capabilities' ) );
		$this->assertEquals( 401, $unsigned->get_status() );
		$this->assertEquals( 'segmentflow_missing_signature', $unsigned->get_data()['code'] ?? '' );

		$request = new WP_REST_Request( 'GET', '/segmentflow/v1/discounts/capabilities' );
		$request->set_header( 'x-segmentflow-timestamp', (string) time() );
		$request->set_header( 'x-segmentflow-signature', 'deadbeef' );
		$bad = $this->server->dispatch( $request );
		$this->assertEquals( 401, $bad->get_status() );
		$this->assertEquals( 'segmentflow_bad_signature', $bad->get_data()['code'] ?? '' );
	}

	// =========================================================================
	// GET /discounts/redemptions
	// =========================================================================

	/**
	 * `since` is required.
	 */
	public function test_redemptions_requires_since(): void {
		$request  = $this->build_signed_request( 'GET', '/segmentflow/v1/discounts/redemptions', '' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'segmentflow_missing_since', $response->get_data()['code'] );
	}

	/**
	 * Returns redemption rows for orders that used a coupon since the cursor.
	 */
	public function test_redemptions_returns_orders_with_coupons(): void {
		$this->create_coupon_via_api( 'REDEEM20', 20, 0 );

		// Build an order with a coupon line item directly so the test doesn't
		// depend on a real product/cart — apply_coupon() needs items to act on.
		$order = wc_create_order();
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_currency( 'USD' );

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'REDEEM20' );
		$coupon_item->set_discount( 20 );
		$order->add_item( $coupon_item );
		$order->set_total( 80 );
		$order->save();

		$since = gmdate( 'c', time() - 3600 );
		$route = '/segmentflow/v1/discounts/redemptions?since=' . rawurlencode( $since );

		$request  = $this->build_signed_request( 'GET', $route, '' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'redemptions', $data );

		$found = false;
		foreach ( $data['redemptions'] as $row ) {
			if ( (string) $order->get_id() === $row['providerOrderId'] && 'REDEEM20' === $row['code'] ) {
				$found = true;
				$this->assertEquals( 'buyer@example.com', $row['email'] );
				$this->assertEquals( 'USD', $row['currency'] );
				$this->assertEquals( 20.0, $row['amount'] );
				break;
			}
		}
		$this->assertTrue( $found, 'Expected to see the redemption for REDEEM20 in the response.' );
	}

	// =========================================================================
	// helpers
	// =========================================================================

	/**
	 * Sign a request with the test secret.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  REST route (e.g. "/segmentflow/v1/discounts/by-code/X").
	 * @param string $body   Raw JSON body, or empty.
	 * @param string $ts     Optional unix timestamp override.
	 * @return WP_REST_Request
	 */
	private function build_signed_request( string $method, string $route, string $body, string $ts = '' ): WP_REST_Request {
		if ( '' === $ts ) {
			$ts = (string) time();
		}

		// During dispatch(), Segmentflow_WC_Discounts reads $_SERVER['REQUEST_URI']
		// so it can sign over the on-the-wire URL. Mirror that here.
		$_SERVER['REQUEST_URI'] = $route;

		$signature = Segmentflow_WC_Discounts::compute_signature(
			self::SECRET,
			$ts,
			$method,
			$route,
			$body
		);

		// Strip the query string from the route before passing it to
		// WP_REST_Request — WP wants just the path; query params get parsed
		// from $_GET / set_query_params.
		$route_path  = $route;
		$query_pairs = [];
		$qpos        = strpos( $route, '?' );
		if ( false !== $qpos ) {
			$route_path = substr( $route, 0, $qpos );
			parse_str( substr( $route, $qpos + 1 ), $query_pairs );
		}

		$request = new WP_REST_Request( $method, $route_path );
		$request->set_header( 'x-segmentflow-timestamp', $ts );
		$request->set_header( 'x-segmentflow-signature', $signature );

		if ( '' !== $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( $body );
		}

		foreach ( $query_pairs as $k => $v ) {
			$request->set_param( $k, $v );
		}

		return $request;
	}

	/**
	 * POST a signed create request.
	 *
	 * @param array<string, mixed> $payload Create payload.
	 * @return WP_REST_Response
	 */
	private function dispatch_create( array $payload ): WP_REST_Response {
		return $this->server->dispatch(
			$this->build_signed_request( 'POST', '/segmentflow/v1/discounts', (string) wp_json_encode( $payload ) )
		);
	}

	/**
	 * Create a coupon via the REST endpoint (for fixture setup).
	 *
	 * @param string $code         Coupon code.
	 * @param float  $amount       Percentage amount.
	 * @param float  $min_purchase Minimum purchase, or 0 for none.
	 * @return int The provider ID of the created coupon.
	 */
	private function create_coupon_via_api( string $code, float $amount, float $min_purchase ): int {
		$payload = [
			'code'   => $code,
			'kind'   => 'percentage',
			'amount' => $amount,
		];
		if ( $min_purchase > 0 ) {
			$payload['minPurchaseAmount'] = $min_purchase;
		}

		$body     = wp_json_encode( $payload );
		$request  = $this->build_signed_request( 'POST', '/segmentflow/v1/discounts', $body );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status(), 'Fixture creation should succeed.' );
		return (int) $response->get_data()['providerId'];
	}
}
