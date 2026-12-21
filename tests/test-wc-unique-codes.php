<?php
/**
 * Tests for unique codes: one single-use WooCommerce coupon per customer,
 * grouped under the Segmentflow Discount (segmentflow-main#4891).
 *
 * Drives the discount REST endpoints through WP_REST_Server::dispatch(), and
 * WooCommerce's own coupon validation for the group check.
 *
 * @package Segmentflow_Connect
 */

/**
 * Class Test_WC_Unique_Codes
 */
class Test_WC_Unique_Codes extends WP_UnitTestCase {

	/**
	 * Shared HMAC secret used in tests.
	 */
	private const SECRET = 'test_webhook_secret_value';

	/**
	 * REST server instance.
	 */
	private WP_REST_Server $server;

	/**
	 * Skip without WooCommerce; register the routes and the group check.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WC_Coupon' ) || ! class_exists( 'Segmentflow_WC_Coupon_Group' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active in this environment.' );
		}

		update_option( 'segmentflow_webhook_secret', self::SECRET );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;

		$discounts = new Segmentflow_WC_Discounts( new Segmentflow_Options() );
		add_action( 'rest_api_init', [ $discounts, 'register_routes' ] );
		do_action( 'rest_api_init' );

		// Restored by WP_UnitTestCase::tear_down(); a second registration next
		// to the plugin's own is harmless.
		( new Segmentflow_WC_Coupon_Group() )->register_hooks();
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		delete_option( 'segmentflow_webhook_secret' );
		global $wp_rest_server;
		$wp_rest_server = null;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		parent::tear_down();
	}

	// =========================================================================
	// Capabilities and create
	// =========================================================================

	/**
	 * The plugin says it can give each customer their own code.
	 */
	public function test_capabilities_report_unique_codes(): void {
		$response = $this->dispatch( 'GET', '/segmentflow/v1/discounts/capabilities' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['uniqueCodes'] );
	}

	/**
	 * A unique-code create starts a group: its first coupon works once.
	 */
	public function test_create_unique_starts_a_single_use_group(): void {
		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'      => 'WELCOME-FIRST234',
				'kind'      => 'percentage',
				'amount'    => 15,
				'codeStyle' => 'unique',
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( 'unique', $response->get_data()['codeStyle'] );

		$coupon = new WC_Coupon( (int) $response->get_data()['providerId'] );
		$this->assertSame( 1, $coupon->get_usage_limit() );
		$this->assertTrue( Segmentflow_WC_Coupon_Group::is_group( $coupon ) );
	}

	/**
	 * A create without a code style makes one shared code, used without limit.
	 */
	public function test_create_without_code_style_is_shared(): void {
		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'   => 'SHARED10',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);

		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( 'shared', $response->get_data()['codeStyle'] );
		$this->assertSame( 0, ( new WC_Coupon( (int) $response->get_data()['providerId'] ) )->get_usage_limit() );
	}

	/**
	 * An unknown code style is refused before any coupon is made.
	 */
	public function test_create_refuses_unknown_code_style(): void {
		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'      => 'ODDSTYLE10',
				'kind'      => 'percentage',
				'amount'    => 10,
				'codeStyle' => 'per_order',
			]
		);

		$this->assertEquals( 400, $response->get_status() );
		$this->assertSame( 'segmentflow_invalid_code_style', $response->get_data()['code'] );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'ODDSTYLE10' ) );
	}

	/**
	 * Lookups say a group's first coupon has unique codes.
	 */
	public function test_get_reports_code_style(): void {
		$group_id = $this->create_group( 'WELCOME-LOOKUP23' );

		$response = $this->dispatch( 'GET', '/segmentflow/v1/discounts/' . $group_id );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'unique', $response->get_data()['codeStyle'] );
	}

	// =========================================================================
	// POST /discounts/{id}/codes
	// =========================================================================

	/**
	 * Each code becomes its own single-use coupon with the group's terms.
	 */
	public function test_add_codes_makes_one_single_use_coupon_per_code(): void {
		$group_id = $this->create_group(
			'WELCOME-TERMS234',
			[
				'amount'            => 20,
				'minPurchaseAmount' => 40,
				'expiresAt'         => '2031-01-01T00:00:00Z',
				'eligibility'       => 'new_customers',
				'oncePerCustomer'   => true,
			]
		);

		$response = $this->add_codes( $group_id, [ 'welcome-aaaa2345', 'WELCOME-BBBB2345' ] );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			[
				'added'   => [ 'WELCOME-AAAA2345', 'WELCOME-BBBB2345' ],
				'refused' => [],
			],
			$response->get_data()
		);

		$coupon = new WC_Coupon( wc_get_coupon_id_by_code( 'WELCOME-AAAA2345' ) );
		$this->assertNotSame( 0, $coupon->get_id() );
		$this->assertSame( 'percent', $coupon->get_discount_type() );
		$this->assertEquals( 20, (float) $coupon->get_amount() );
		$this->assertEquals( 40, (float) $coupon->get_minimum_amount() );
		$this->assertSame( strtotime( '2031-01-01T00:00:00Z' ), $coupon->get_date_expires()->getTimestamp() );
		$this->assertSame( 'new_customers', Segmentflow_WC_Discount_Eligibility::get_for_coupon( $coupon ) );
		$this->assertSame( 1, $coupon->get_usage_limit_per_user() );
		$this->assertSame( 1, $coupon->get_usage_limit() );
		$this->assertSame( $group_id, Segmentflow_WC_Coupon_Group::group_id_of( $coupon ) );
	}

	/**
	 * A retried batch counts the codes already made as added and makes no copies.
	 */
	public function test_add_codes_retry_is_safe(): void {
		$group_id = $this->create_group( 'WELCOME-RETRY234' );
		$this->add_codes( $group_id, [ 'WELCOME-CCCC2345' ] );

		$response = $this->add_codes( $group_id, [ 'WELCOME-CCCC2345', 'WELCOME-DDDD2345', 'WELCOME-RETRY234' ] );

		$this->assertSame( [ 'WELCOME-CCCC2345', 'WELCOME-DDDD2345', 'WELCOME-RETRY234' ], $response->get_data()['added'] );
		$this->assertCount( 2, Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 10 ) );
	}

	/**
	 * A code another coupon uses, or a malformed one, is refused with a reason.
	 */
	public function test_add_codes_refuses_taken_and_invalid_codes(): void {
		$this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'   => 'TAKEN-2345',
				'kind'   => 'percentage',
				'amount' => 5,
			]
		);
		$group_id = $this->create_group( 'WELCOME-REFUSE23' );

		$response = $this->add_codes( $group_id, [ 'TAKEN-2345', 'no spaces allowed', 'WELCOME-EEEE2345' ] );
		$data     = $response->get_data();

		$this->assertSame( [ 'WELCOME-EEEE2345' ], $data['added'] );
		$this->assertSame( [ 'TAKEN-2345', 'no spaces allowed' ], array_column( $data['refused'], 'code' ) );
		$this->assertStringContainsString( 'Another WooCommerce coupon', $data['refused'][0]['reason'] );
		$this->assertCount( 1, Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 10 ) );
	}

	/**
	 * Codes added to a paused group are paused too, and a retry still finds them.
	 */
	public function test_add_codes_to_paused_group_makes_drafts(): void {
		$group_id = $this->create_group( 'WELCOME-PAUSED23' );
		$this->set_status( $group_id, false );

		$this->add_codes( $group_id, [ 'WELCOME-FFFF2345' ] );
		$retry = $this->add_codes( $group_id, [ 'WELCOME-FFFF2345' ] );

		$member_ids = Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 10 );
		$this->assertCount( 1, $member_ids );
		$this->assertSame( 'draft', ( new WC_Coupon( $member_ids[0] ) )->get_status() );
		$this->assertSame( [ 'WELCOME-FFFF2345' ], $retry->get_data()['added'] );
	}

	/**
	 * Codes can only be added to a unique-code group, in batches of 100 at most.
	 */
	public function test_add_codes_refuses_bad_requests(): void {
		$shared   = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'   => 'PLAIN10',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);
		$group_id = $this->create_group( 'WELCOME-LIMITS23' );

		$not_group = $this->add_codes( (int) $shared->get_data()['providerId'], [ 'PLAIN-2345' ] );
		$this->assertEquals( 409, $not_group->get_status() );
		$this->assertSame( 'segmentflow_not_unique_codes', $not_group->get_data()['code'] );

		$too_many = $this->add_codes( $group_id, array_fill( 0, Segmentflow_WC_Coupon_Group::ADD_CODES_MAX + 1, 'WELCOME-GGGG2345' ) );
		$this->assertEquals( 400, $too_many->get_status() );
		$this->assertSame( 'segmentflow_too_many_codes', $too_many->get_data()['code'] );

		$empty = $this->add_codes( $group_id, [] );
		$this->assertEquals( 400, $empty->get_status() );

		$missing = $this->add_codes( 9999999, [ 'WELCOME-HHHH2345' ] );
		$this->assertEquals( 404, $missing->get_status() );
	}

	/**
	 * The add-codes route needs the HMAC signature.
	 */
	public function test_add_codes_requires_signature(): void {
		$group_id = $this->create_group( 'WELCOME-SIGNED23' );

		$request = new WP_REST_Request( 'POST', '/segmentflow/v1/discounts/' . $group_id . '/codes' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( [ 'codes' => [ 'WELCOME-JJJJ2345' ] ] ) );

		$this->assertEquals( 401, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'WELCOME-JJJJ2345' ) );
	}

	// =========================================================================
	// Group-wide pause, resume, end date and delete
	// =========================================================================

	/**
	 * Pausing a group pauses every code in it; resuming brings them all back.
	 */
	public function test_pause_and_resume_act_on_the_whole_group(): void {
		$group_id = $this->create_group( 'WELCOME-STATUS23' );
		$this->add_codes( $group_id, [ 'WELCOME-KKKK2345', 'WELCOME-MMMM2345' ] );

		$paused = $this->set_status( $group_id, false );
		$this->assertNull( $paused->get_data()['next'] );
		foreach ( $this->group_coupons( $group_id ) as $coupon ) {
			$this->assertSame( 'draft', $coupon->get_status() );
		}

		$this->set_status( $group_id, true );
		foreach ( $this->group_coupons( $group_id ) as $coupon ) {
			$this->assertSame( 'publish', $coupon->get_status() );
		}
	}

	/**
	 * A call with a cursor changes only the group's codes after it.
	 */
	public function test_status_with_cursor_changes_the_next_page_only(): void {
		$group_id = $this->create_group( 'WELCOME-CURSOR23' );
		$this->add_codes( $group_id, [ 'WELCOME-NNNN2345', 'WELCOME-PPPP2345' ] );
		$member_ids = Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 10 );

		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts/' . $group_id . '/status',
			[
				'active' => false,
				'after'  => $member_ids[0],
			]
		);

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'publish', ( new WC_Coupon( $group_id ) )->get_status() );
		$this->assertSame( 'publish', ( new WC_Coupon( $member_ids[0] ) )->get_status() );
		$this->assertSame( 'draft', ( new WC_Coupon( $member_ids[1] ) )->get_status() );
	}

	/**
	 * The group's codes are walked in ID order, a page at a time.
	 */
	public function test_member_ids_page_through_the_group(): void {
		$group_id = $this->create_group( 'WELCOME-PAGING23' );
		$this->add_codes( $group_id, [ 'WELCOME-QQQQ2345', 'WELCOME-RRRR2345', 'WELCOME-SSSS2345' ] );

		$first = Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 2 );
		$rest  = Segmentflow_WC_Coupon_Group::member_ids( $group_id, end( $first ), 2 );

		$this->assertCount( 2, $first );
		$this->assertCount( 1, $rest );
		$this->assertGreaterThan( $first[1], $rest[0] );
	}

	/**
	 * A bad cursor is refused.
	 */
	public function test_status_refuses_bad_cursor(): void {
		$group_id = $this->create_group( 'WELCOME-BADCUR23' );

		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts/' . $group_id . '/status',
			[
				'active' => false,
				'after'  => 'later',
			]
		);

		$this->assertEquals( 400, $response->get_status() );
		$this->assertSame( 'segmentflow_invalid_after', $response->get_data()['code'] );
	}

	/**
	 * A new end date reaches every code of the group; null clears it.
	 */
	public function test_expiry_moves_the_whole_group(): void {
		$group_id = $this->create_group( 'WELCOME-EXPIRY23', [ 'expiresAt' => '2030-01-01T00:00:00Z' ] );
		$this->add_codes( $group_id, [ 'WELCOME-TTTT2345' ] );

		$moved = $this->set_expiry( $group_id, '2032-06-01T00:00:00Z' );
		$this->assertEquals( 200, $moved->get_status() );
		$this->assertSame( '2032-06-01T00:00:00+00:00', $moved->get_data()['expiresAt'] );
		foreach ( $this->group_coupons( $group_id ) as $coupon ) {
			$this->assertSame( strtotime( '2032-06-01T00:00:00Z' ), $coupon->get_date_expires()->getTimestamp() );
		}

		$cleared = $this->set_expiry( $group_id, null );
		$this->assertNull( $cleared->get_data()['expiresAt'] );
		foreach ( $this->group_coupons( $group_id ) as $coupon ) {
			$this->assertNull( $coupon->get_date_expires() );
		}
	}

	/**
	 * A shared coupon's end date moves in place too.
	 */
	public function test_expiry_moves_a_shared_coupon(): void {
		$created = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			[
				'code'   => 'MOVEME10',
				'kind'   => 'percentage',
				'amount' => 10,
			]
		);
		$id      = (int) $created->get_data()['providerId'];

		$response = $this->set_expiry( $id, '2033-03-03T00:00:00Z' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['next'] );
		$this->assertSame( $id, wc_get_coupon_id_by_code( 'MOVEME10' ) );
		$this->assertSame( strtotime( '2033-03-03T00:00:00Z' ), ( new WC_Coupon( $id ) )->get_date_expires()->getTimestamp() );
	}

	/**
	 * The end date must be a timestamp or null, and the coupon must exist.
	 */
	public function test_expiry_refuses_bad_requests(): void {
		$group_id = $this->create_group( 'WELCOME-BADEXP23' );

		$this->assertEquals( 400, $this->dispatch( 'POST', '/segmentflow/v1/discounts/' . $group_id . '/expiry', [] )->get_status() );
		$this->assertEquals( 400, $this->set_expiry( $group_id, 'not a date' )->get_status() );
		$this->assertEquals( 404, $this->set_expiry( 9999999, null )->get_status() );
	}

	/**
	 * Deleting a group deletes every code in it.
	 */
	public function test_delete_removes_the_whole_group(): void {
		$group_id = $this->create_group( 'WELCOME-DELETE23' );
		$this->add_codes( $group_id, [ 'WELCOME-UUUU2345', 'WELCOME-VVVV2345' ] );

		$response = $this->dispatch( 'DELETE', '/segmentflow/v1/discounts/' . $group_id );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['deleted'] );
		$this->assertSame( [], Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 10 ) );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'WELCOME-UUUU2345' ) );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'WELCOME-DELETE23' ) );
	}

	// =========================================================================
	// Validity follows the group
	// =========================================================================

	/**
	 * A customer's code works while its group is live.
	 */
	public function test_code_is_valid_while_group_is_live(): void {
		$group_id = $this->create_group( 'WELCOME-LIVE2345' );
		$this->add_codes( $group_id, [ 'WELCOME-WWWW2345' ] );

		$coupon = new WC_Coupon( 'WELCOME-WWWW2345' );

		$this->assertTrue( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $coupon ) );
	}

	/**
	 * A code the pause hasn't reached yet is refused once its group is paused.
	 */
	public function test_code_is_refused_when_group_is_paused(): void {
		$group_id = $this->create_group( 'WELCOME-HALF2345' );
		$this->add_codes( $group_id, [ 'WELCOME-XXXX2345' ] );
		$coupon = new WC_Coupon( 'WELCOME-XXXX2345' );

		$group = new WC_Coupon( $group_id );
		$group->set_status( 'draft' );
		$group->save();

		$this->assertWPError( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $coupon ) );
	}

	/**
	 * A code is refused once its group's end date has passed.
	 */
	public function test_code_is_refused_when_group_has_expired(): void {
		$group_id = $this->create_group( 'WELCOME-OVER2345' );
		$this->add_codes( $group_id, [ 'WELCOME-YYYY2345' ] );
		$coupon = new WC_Coupon( 'WELCOME-YYYY2345' );

		$group = new WC_Coupon( $group_id );
		$group->set_date_expires( time() - DAY_IN_SECONDS );
		$group->save();

		$this->assertWPError( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $coupon ) );
	}

	/**
	 * A code is refused once its group's first coupon is gone.
	 */
	public function test_code_is_refused_when_group_is_deleted(): void {
		$group_id = $this->create_group( 'WELCOME-GONE2345' );
		$this->add_codes( $group_id, [ 'WELCOME-ZZZZ2345' ] );
		$coupon = new WC_Coupon( 'WELCOME-ZZZZ2345' );

		( new WC_Coupon( $group_id ) )->delete( true );

		$this->assertWPError( ( new WC_Discounts( $this->cart() ) )->is_coupon_valid( $coupon ) );
	}

	// =========================================================================
	// Helpers
	// =========================================================================

	/**
	 * Create a unique-code group through the API.
	 *
	 * @param string               $code  The group's first code.
	 * @param array<string, mixed> $extra More create fields.
	 * @return int The group's first coupon ID.
	 */
	private function create_group( string $code, array $extra = [] ): int {
		$response = $this->dispatch(
			'POST',
			'/segmentflow/v1/discounts',
			array_merge(
				[
					'code'      => $code,
					'kind'      => 'percentage',
					'amount'    => 10,
					'codeStyle' => 'unique',
				],
				$extra
			)
		);
		$this->assertEquals( 201, $response->get_status(), 'Group creation should succeed.' );
		return (int) $response->get_data()['providerId'];
	}

	/**
	 * POST codes to a group.
	 *
	 * @param int      $group_id The group's first coupon ID.
	 * @param string[] $codes    The codes.
	 * @return WP_REST_Response
	 */
	private function add_codes( int $group_id, array $codes ): WP_REST_Response {
		return $this->dispatch( 'POST', '/segmentflow/v1/discounts/' . $group_id . '/codes', [ 'codes' => $codes ] );
	}

	/**
	 * Pause or resume a coupon.
	 *
	 * @param int  $id     The coupon ID.
	 * @param bool $active Whether it should work.
	 * @return WP_REST_Response
	 */
	private function set_status( int $id, bool $active ): WP_REST_Response {
		return $this->dispatch( 'POST', '/segmentflow/v1/discounts/' . $id . '/status', [ 'active' => $active ] );
	}

	/**
	 * Move a coupon's end date.
	 *
	 * @param int         $id         The coupon ID.
	 * @param string|null $expires_at ISO 8601, or null to clear it.
	 * @return WP_REST_Response
	 */
	private function set_expiry( int $id, ?string $expires_at ): WP_REST_Response {
		return $this->dispatch( 'POST', '/segmentflow/v1/discounts/' . $id . '/expiry', [ 'expiresAt' => $expires_at ] );
	}

	/**
	 * The group's first coupon and every customer coupon.
	 *
	 * @param int $group_id The group's first coupon ID.
	 * @return WC_Coupon[]
	 */
	private function group_coupons( int $group_id ): array {
		$ids = array_merge( [ $group_id ], Segmentflow_WC_Coupon_Group::member_ids( $group_id, 0, 100 ) );
		$this->assertGreaterThan( 1, count( $ids ) );
		return array_map(
			static function ( int $id ): WC_Coupon {
				return new WC_Coupon( $id );
			},
			$ids
		);
	}

	/**
	 * Dispatch a signed request.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $route  REST route.
	 * @param array<string, mixed>|null $body   JSON body, or null for none.
	 * @return WP_REST_Response
	 */
	private function dispatch( string $method, string $route, ?array $body = null ): WP_REST_Response {
		$raw = null === $body ? '' : (string) wp_json_encode( $body );
		$ts  = (string) time();

		$_SERVER['REQUEST_URI'] = $route;

		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'x-segmentflow-timestamp', $ts );
		$request->set_header(
			'x-segmentflow-signature',
			Segmentflow_WC_Discounts::compute_signature( self::SECRET, $ts, $method, $route, $raw )
		);
		if ( '' !== $raw ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( $raw );
		}

		return $this->server->dispatch( $request );
	}

	/**
	 * The shopper's cart.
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
