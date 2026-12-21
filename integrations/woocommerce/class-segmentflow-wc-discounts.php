<?php
/**
 * Segmentflow WooCommerce discount endpoints.
 *
 * Exposes a versioned REST contract under /wp-json/segmentflow/v1/discounts so
 * the Segmentflow backend can drive coupon CRUD on the WooCommerce store
 * without speaking direct WP REST. All endpoints are HMAC-authenticated using
 * the same shared `webhook_secret` that signs outgoing WC webhooks.
 *
 * Slice 1.3 scope (issue #179):
 *   - kind: 'percentage' only on create. fixed/free_shipping deferred to #3.1.
 *   - hard delete, plus a reversible pause: POST /discounts/{id}/status sets
 *     the coupon to draft (WooCommerce refuses draft coupons at checkout) or
 *     publishes it again.
 *   - redemptions endpoint walks orders since a cursor and emits one row per
 *     (order, coupon) pair as the safety net for missed redemption webhooks.
 *
 * Discount terms (segmentflow-main#4056):
 *   - create accepts `eligibility` and `oncePerCustomer`, echoes what it saved,
 *     and refuses an eligibility it can't apply, so no code is wider than chosen.
 *   - lookups by code and by ID return both terms.
 *   - GET /discounts/capabilities reports the kinds and terms this plugin can
 *     apply. SegmentFlow.ai detects the feature by this route, not by version.
 *
 * A unique code for each customer (segmentflow-main#4891):
 *   - create accepts `codeStyle: "unique"` and starts a coupon group (see
 *     Segmentflow_WC_Coupon_Group); capabilities report `uniqueCodes`.
 *   - POST /discounts/{id}/codes adds one single-use coupon per code.
 *   - status, POST /discounts/{id}/expiry and delete act on the whole group,
 *     a page at a time: status and expiry answer `next`, the cursor to send
 *     back as `after`, and delete answers `deleted: false` until it is done.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Segmentflow_WC_Discounts
 *
 * REST controller for discount CRUD + redemption listing. Backed by native
 * WC_Coupon and wc_get_orders so the plugin stays inside WooCommerce's
 * supported APIs (HPOS-safe via wc_get_orders).
 */
class Segmentflow_WC_Discounts {

	/**
	 * REST namespace.
	 */
	public const REST_NAMESPACE = 'segmentflow/v1';

	/**
	 * Maximum age (in seconds) accepted for the X-Segmentflow-Timestamp header.
	 * Mirrors Stripe's 5-minute replay window.
	 */
	public const SIGNATURE_TOLERANCE_SECONDS = 300;

	/**
	 * Maximum number of orders scanned per /redemptions call. Callers paginate
	 * by re-querying with the last `createdAt` they saw as the new `since`.
	 */
	public const REDEMPTIONS_PAGE_SIZE = 500;

	/**
	 * Allowed coupon code charset and length (intersection of Shopify and Woo).
	 */
	private const CODE_PATTERN     = '/^[A-Z0-9_\-]{3,20}$/';
	private const CODE_REGEX_PARAM = '[A-Za-z0-9_\-]{3,20}';

	/**
	 * Discount kinds this plugin can create.
	 */
	private const SUPPORTED_KINDS = [ 'percentage' ];

	/**
	 * Options instance.
	 */
	private Segmentflow_Options $options;

	/**
	 * Constructor.
	 *
	 * @param Segmentflow_Options $options The options instance.
	 */
	public function __construct( Segmentflow_Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register the rest_api_init hook.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the discount endpoints.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_coupon' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/by-code/(?P<code>' . self::CODE_REGEX_PARAM . ')',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_coupon_by_code' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/capabilities',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_capabilities' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		// /redemptions must be registered before /(?P<id>\d+) so the literal
		// path doesn't get swallowed by the numeric capture. WP routes are
		// matched in registration order within a namespace.
		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/redemptions',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_redemptions' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/(?P<id>\d+)',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_coupon' ],
					'permission_callback' => [ $this, 'verify_hmac' ],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_coupon' ],
					'permission_callback' => [ $this, 'verify_hmac' ],
				],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/(?P<id>\d+)/status',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'set_coupon_status' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/(?P<id>\d+)/expiry',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'set_coupon_expiry' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/discounts/(?P<id>\d+)/codes',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'add_codes' ],
				'permission_callback' => [ $this, 'verify_hmac' ],
			]
		);
	}

	/**
	 * Verify the inbound HMAC signature.
	 *
	 * Signature scheme (Stripe-style, plus method + path so a leaked sig can't
	 * be replayed against a different endpoint within the tolerance window):
	 *
	 *   signed_payload = "{timestamp}\n{METHOD}\n{path-with-query}\n{raw_body}"
	 *   signature      = hex(HMAC-SHA256(webhook_secret, signed_payload))
	 *
	 * Headers:
	 *   X-Segmentflow-Timestamp: unix seconds
	 *   X-Segmentflow-Signature: hex string
	 *
	 * @param WP_REST_Request $request The incoming request.
	 * @return true|WP_Error True if valid, WP_Error with 401 otherwise.
	 */
	public function verify_hmac( WP_REST_Request $request ): bool|WP_Error {
		$secret = (string) $this->options->get( 'webhook_secret' );
		if ( '' === $secret ) {
			return new WP_Error(
				'segmentflow_not_connected',
				__( 'Plugin is not connected to Segmentflow.', 'segmentflow-connect' ),
				[ 'status' => 401 ]
			);
		}

		$timestamp = (string) $request->get_header( 'x-segmentflow-timestamp' );
		$signature = (string) $request->get_header( 'x-segmentflow-signature' );

		if ( '' === $timestamp || '' === $signature ) {
			return new WP_Error(
				'segmentflow_missing_signature',
				__( 'Missing Segmentflow signature headers.', 'segmentflow-connect' ),
				[ 'status' => 401 ]
			);
		}

		if ( ! ctype_digit( $timestamp ) ) {
			return new WP_Error(
				'segmentflow_invalid_timestamp',
				__( 'Invalid Segmentflow timestamp.', 'segmentflow-connect' ),
				[ 'status' => 401 ]
			);
		}

		$skew = abs( time() - (int) $timestamp );
		if ( $skew > self::SIGNATURE_TOLERANCE_SECONDS ) {
			return new WP_Error(
				'segmentflow_stale_signature',
				__( 'Segmentflow signature timestamp is outside the tolerance window.', 'segmentflow-connect' ),
				[ 'status' => 401 ]
			);
		}

		$expected = self::compute_signature(
			$secret,
			$timestamp,
			$request->get_method(),
			self::path_with_query( $request ),
			(string) $request->get_body()
		);

		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_Error(
				'segmentflow_bad_signature',
				__( 'Segmentflow signature mismatch.', 'segmentflow-connect' ),
				[ 'status' => 401 ]
			);
		}

		return true;
	}

	/**
	 * Compute the canonical HMAC signature for a request.
	 *
	 * Exposed publicly so backend integration tests and the #1.4 adapter can
	 * sign requests with the exact same canonicalization the plugin verifies.
	 *
	 * @param string $secret    Shared HMAC secret.
	 * @param string $timestamp Unix seconds, as a decimal string.
	 * @param string $method    HTTP method (will be uppercased).
	 * @param string $path      Path with query string (e.g. "/wp-json/segmentflow/v1/discounts/redemptions?since=...").
	 * @param string $body      Raw request body (empty string for GET/DELETE).
	 * @return string Hex-encoded HMAC-SHA256.
	 */
	public static function compute_signature(
		string $secret,
		string $timestamp,
		string $method,
		string $path,
		string $body
	): string {
		$payload = $timestamp . "\n" . strtoupper( $method ) . "\n" . $path . "\n" . $body;
		return hash_hmac( 'sha256', $payload, $secret );
	}

	/**
	 * Best-effort recovery of the request path + query string from $_SERVER.
	 *
	 * REST_REQUEST is dispatched after WordPress strips the rewrite prefix, so
	 * $request->get_route() only gives us the namespaced path. We sign over
	 * the actual on-the-wire URI so the backend doesn't have to know whether
	 * the site is using pretty permalinks or ?rest_route=.
	 *
	 * @param WP_REST_Request $request The request (unused; reserved for future canonicalization).
	 * @return string The path-with-query portion of REQUEST_URI, or '' if unavailable.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	private static function path_with_query( WP_REST_Request $request ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Reserved for future canonicalization.
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		// REQUEST_URI is the full request line (e.g. "/wp-json/segmentflow/v1/...?since=...").
		return (string) wp_unslash( $_SERVER['REQUEST_URI'] );
	}

	// =========================================================================
	// POST /discounts
	// =========================================================================

	/**
	 * Create a coupon.
	 *
	 * Body:
	 *   {
	 *     "code": "SUMMER20",
	 *     "kind": "percentage",
	 *     "amount": 20,
	 *     "minPurchaseAmount": 50,        // optional
	 *     "expiresAt": "2026-09-01T00:00:00Z", // optional, ISO 8601
	 *     "currency": "USD",              // advisory; Woo coupons are not currency-typed
	 *     "eligibility": "returning_customers", // optional: everyone (default) | returning_customers | new_customers
	 *     "oncePerCustomer": true,        // optional boolean, default false
	 *     "codeStyle": "unique"           // optional: shared (default) | unique
	 *   }
	 *
	 * Response (201):
	 *   { "providerId": 123, "code": "summer20", "eligibility": "returning_customers", "oncePerCustomer": true, "codeStyle": "shared" }
	 *
	 * `codeStyle: "unique"` makes this coupon the first of a group that holds
	 * one single-use code per customer, added by POST /discounts/{id}/codes.
	 *
	 * `code` is the stored code, which WooCommerce lower-cases. The terms in the response are read back from the saved coupon. A payload
	 * without the terms makes a code for everyone, usable on every order.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = [];
		}

		$code         = isset( $params['code'] ) ? strtoupper( (string) $params['code'] ) : '';
		$kind         = isset( $params['kind'] ) ? (string) $params['kind'] : '';
		$amount       = $params['amount'] ?? null;
		$min_purchase = $params['minPurchaseAmount'] ?? null;
		$expires_at   = isset( $params['expiresAt'] ) ? (string) $params['expiresAt'] : '';
		$eligibility  = $params['eligibility'] ?? Segmentflow_WC_Discount_Eligibility::EVERYONE;
		$once         = $params['oncePerCustomer'] ?? false;
		$code_style   = $params['codeStyle'] ?? Segmentflow_WC_Coupon_Group::SHARED;

		if ( '' === $code || 1 !== preg_match( self::CODE_PATTERN, $code ) ) {
			return new WP_Error(
				'segmentflow_invalid_code',
				__( 'Coupon code must be 3-20 chars of [A-Z0-9_-].', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! in_array( $kind, self::SUPPORTED_KINDS, true ) ) {
			return new WP_Error(
				'segmentflow_unsupported_kind',
				/* translators: %s: discount kind */
				sprintf( __( 'Discount kind "%s" is not supported in this plugin version. Only "percentage" is supported.', 'segmentflow-connect' ), $kind ),
				[ 'status' => 400 ]
			);
		}

		if ( ! is_numeric( $amount ) || (float) $amount <= 0 || (float) $amount > 100 ) {
			return new WP_Error(
				'segmentflow_invalid_amount',
				__( 'Amount must be a number between 0 (exclusive) and 100 for percentage discounts.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		if ( null !== $min_purchase && ( ! is_numeric( $min_purchase ) || (float) $min_purchase < 0 ) ) {
			return new WP_Error(
				'segmentflow_invalid_min_purchase',
				__( 'minPurchaseAmount must be a non-negative number.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! Segmentflow_WC_Discount_Eligibility::is_supported( $eligibility ) ) {
			return new WP_Error(
				'segmentflow_unsupported_eligibility',
				sprintf(
					/* translators: 1: eligibility value sent, 2: comma-separated list of supported values */
					__( 'Discount eligibility "%1$s" is not supported in this plugin version. Supported: %2$s.', 'segmentflow-connect' ),
					is_scalar( $eligibility ) ? (string) $eligibility : gettype( $eligibility ),
					implode( ', ', Segmentflow_WC_Discount_Eligibility::supported_values() )
				),
				[
					'status'    => 400,
					'supported' => Segmentflow_WC_Discount_Eligibility::supported_values(),
				]
			);
		}

		if ( ! is_bool( $once ) ) {
			return new WP_Error(
				'segmentflow_invalid_once_per_customer',
				__( 'oncePerCustomer must be true or false.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! in_array( $code_style, Segmentflow_WC_Coupon_Group::code_styles(), true ) ) {
			return new WP_Error(
				'segmentflow_invalid_code_style',
				__( 'codeStyle must be "shared" or "unique".', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		$expires_timestamp = null;
		if ( '' !== $expires_at ) {
			$expires_timestamp = strtotime( $expires_at );
			if ( false === $expires_timestamp ) {
				return new WP_Error(
					'segmentflow_invalid_expires_at',
					__( 'expiresAt must be a parseable ISO 8601 timestamp.', 'segmentflow-connect' ),
					[ 'status' => 400 ]
				);
			}
		}

		$existing_id = wc_get_coupon_id_by_code( $code );
		if ( $existing_id > 0 ) {
			return new WP_Error(
				'segmentflow_coupon_exists',
				/* translators: %s: coupon code */
				sprintf( __( 'A coupon with code "%s" already exists.', 'segmentflow-connect' ), $code ),
				[ 'status' => 409 ]
			);
		}

		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( (string) $amount );

		if ( null !== $min_purchase ) {
			$coupon->set_minimum_amount( (string) $min_purchase );
		}

		if ( null !== $expires_timestamp ) {
			$coupon->set_date_expires( $expires_timestamp );
		}

		// WooCommerce counts uses per user by account, and by billing email for a guest.
		if ( $once ) {
			$coupon->set_usage_limit_per_user( 1 );
		}

		$coupon->update_meta_data( Segmentflow_WC_Discount_Eligibility::META_KEY, $eligibility );

		if ( Segmentflow_WC_Coupon_Group::UNIQUE === $code_style ) {
			Segmentflow_WC_Coupon_Group::start_group( $coupon );
		}

		$saved_id = $coupon->save();
		if ( ! $saved_id ) {
			return new WP_Error(
				'segmentflow_save_failed',
				__( 'Failed to save the coupon.', 'segmentflow-connect' ),
				[ 'status' => 500 ]
			);
		}

		// Echo the terms as stored, so SegmentFlow.ai can confirm the plugin applied them.
		$saved = new WC_Coupon( (int) $saved_id );

		return new WP_REST_Response(
			array_merge(
				[
					'providerId' => (int) $saved_id,
					'code'       => $coupon->get_code(),
				],
				self::serialize_terms( $saved )
			),
			201
		);
	}

	// =========================================================================
	// GET /discounts/capabilities
	// =========================================================================

	/**
	 * Report the discount kinds and terms this plugin can apply.
	 *
	 * Response (200):
	 *   {
	 *     "kinds": ["percentage"],
	 *     "eligibility": ["everyone", "returning_customers", "new_customers"],
	 *     "oncePerCustomer": true,
	 *     "uniqueCodes": true
	 *   }
	 *
	 * `uniqueCodes` is new in the release after 2.7.2: a plugin that leaves it
	 * out can't give each customer their own code. A plugin older than this route answers `rest_no_route` (404), which
	 * means percentage codes for everyone, not once per customer.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function get_capabilities( WP_REST_Request $request ): WP_REST_Response|WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		return new WP_REST_Response(
			[
				'kinds'           => self::SUPPORTED_KINDS,
				'eligibility'     => Segmentflow_WC_Discount_Eligibility::supported_values(),
				'oncePerCustomer' => true,
				'uniqueCodes'     => true,
			],
			200
		);
	}

	// =========================================================================
	// GET /discounts/by-code/{code}
	// =========================================================================

	/**
	 * Fetch a coupon by code.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_coupon_by_code( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$code = strtoupper( (string) $request['code'] );
		$id   = wc_get_coupon_id_by_code( $code );
		if ( 0 === $id ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( $this->serialize_coupon( new WC_Coupon( $id ) ), 200 );
	}

	// =========================================================================
	// GET /discounts/{id}
	// =========================================================================

	/**
	 * Fetch a coupon by provider ID.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$id     = (int) $request['id'];
		$coupon = new WC_Coupon( $id );
		if ( 0 === $coupon->get_id() ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}

		return new WP_REST_Response( $this->serialize_coupon( $coupon ), 200 );
	}

	// =========================================================================
	// DELETE /discounts/{id}
	// =========================================================================

	/**
	 * Hard-delete a coupon.
	 *
	 * A unique-code group's coupons go with it, a page at a time and the first
	 * coupon last: while some are left the answer is `deleted: false`, and the
	 * caller asks again.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_coupon( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$id     = (int) $request['id'];
		$coupon = new WC_Coupon( $id );
		if ( 0 === $coupon->get_id() ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}

		if ( Segmentflow_WC_Coupon_Group::is_group( $coupon ) ) {
			$member_ids = Segmentflow_WC_Coupon_Group::member_ids( $id, 0, Segmentflow_WC_Coupon_Group::PAGE_SIZE );
			foreach ( $member_ids as $member_id ) {
				( new WC_Coupon( $member_id ) )->delete( true );
			}
			if ( count( $member_ids ) >= Segmentflow_WC_Coupon_Group::PAGE_SIZE ) {
				return new WP_REST_Response(
					[
						'providerId' => $id,
						'deleted'    => false,
					],
					200
				);
			}
		}

		$coupon->delete( true );

		return new WP_REST_Response(
			[
				'providerId' => $id,
				'deleted'    => true,
			],
			200
		);
	}

	// =========================================================================
	// POST /discounts/{id}/status
	// =========================================================================

	/**
	 * Pause or resume a coupon without deleting it.
	 *
	 * Body: { "active": false } sets the coupon to draft, which WooCommerce
	 * refuses at checkout and leaves out of by-code lookups. { "active": true }
	 * publishes it again. The coupon's amount and expiry are untouched, so
	 * resuming needs nothing else. Idempotent.
	 *
	 * For a unique-code group, the first call changes the group's first
	 * coupon and a page of its customers' coupons. A non-null `next` means
	 * more are left: send it back as `after`. Response:
	 *   { "providerId": 123, "active": false, "next": 456 }
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_coupon_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) || ! isset( $params['active'] ) || ! is_bool( $params['active'] ) ) {
			return new WP_Error(
				'segmentflow_invalid_status',
				__( 'Body must be {"active": true} or {"active": false}.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		$id     = (int) $request['id'];
		$coupon = new WC_Coupon( $id );
		if ( 0 === $coupon->get_id() ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}

		$after = self::after_cursor( $params );
		if ( null === $after ) {
			return self::invalid_after_error();
		}

		$active = $params['active'];
		$next   = self::update_group_page(
			$coupon,
			$after,
			static function ( WC_Coupon $target ) use ( $active ): void {
				$target->set_status( $active ? 'publish' : 'draft' );
			}
		);

		return new WP_REST_Response(
			[
				'providerId' => $id,
				'active'     => $active,
				'next'       => $next,
			],
			200
		);
	}

	// =========================================================================
	// POST /discounts/{id}/expiry
	// =========================================================================

	/**
	 * Move a coupon's end date in place, keeping its ID and code.
	 *
	 * Body: { "expiresAt": "2026-09-01T00:00:00Z" } or { "expiresAt": null }
	 * to clear it, plus `after` for the next page of a unique-code group (as
	 * POST /discounts/{id}/status). Response:
	 *   { "providerId": 123, "expiresAt": "2026-09-01T00:00:00+00:00", "next": null }
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_coupon_expiry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$params = $request->get_json_params();
		if (
			! is_array( $params )
			|| ! array_key_exists( 'expiresAt', $params )
			|| ! ( null === $params['expiresAt'] || is_string( $params['expiresAt'] ) )
		) {
			return new WP_Error(
				'segmentflow_invalid_expires_at',
				__( 'Body must be {"expiresAt": "<ISO 8601>"} or {"expiresAt": null}.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		$expires_timestamp = null;
		if ( null !== $params['expiresAt'] ) {
			$expires_timestamp = strtotime( $params['expiresAt'] );
			if ( false === $expires_timestamp ) {
				return new WP_Error(
					'segmentflow_invalid_expires_at',
					__( 'expiresAt must be a parseable ISO 8601 timestamp.', 'segmentflow-connect' ),
					[ 'status' => 400 ]
				);
			}
		}

		$after = self::after_cursor( $params );
		if ( null === $after ) {
			return self::invalid_after_error();
		}

		$id     = (int) $request['id'];
		$coupon = new WC_Coupon( $id );
		if ( 0 === $coupon->get_id() ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}

		$next = self::update_group_page(
			$coupon,
			$after,
			static function ( WC_Coupon $target ) use ( $expires_timestamp ): void {
				$target->set_date_expires( $expires_timestamp );
			}
		);

		$expires = ( new WC_Coupon( $id ) )->get_date_expires();

		return new WP_REST_Response(
			[
				'providerId' => $id,
				'expiresAt'  => $expires ? $expires->format( DATE_ATOM ) : null,
				'next'       => $next,
			],
			200
		);
	}

	// =========================================================================
	// POST /discounts/{id}/codes
	// =========================================================================

	/**
	 * Add one single-use coupon per code to a unique-code group.
	 *
	 * Body: { "codes": ["WELCOME-7KQ2M9XA", ...] } with at most
	 * Segmentflow_WC_Coupon_Group::ADD_CODES_MAX codes. Each new coupon has
	 * the group's terms, end date and status. Response (200):
	 *   { "added": ["WELCOME-7KQ2M9XA"], "refused": [{ "code": "...", "reason": "..." }] }
	 *
	 * A code the group already holds is in `added`, so a retry is safe.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_codes( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$params = $request->get_json_params();
		$codes  = is_array( $params ) ? ( $params['codes'] ?? null ) : null;
		if ( ! is_array( $codes ) || [] === $codes || ! array_is_list( $codes ) ) {
			return new WP_Error(
				'segmentflow_invalid_codes',
				__( 'Body must be {"codes": ["CODE", ...]} with at least one code.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}
		if ( count( $codes ) > Segmentflow_WC_Coupon_Group::ADD_CODES_MAX ) {
			return new WP_Error(
				'segmentflow_too_many_codes',
				sprintf(
					/* translators: %d: most codes per request */
					__( 'Send at most %d codes per request.', 'segmentflow-connect' ),
					Segmentflow_WC_Coupon_Group::ADD_CODES_MAX
				),
				[
					'status' => 400,
					'max'    => Segmentflow_WC_Coupon_Group::ADD_CODES_MAX,
				]
			);
		}

		$id    = (int) $request['id'];
		$group = new WC_Coupon( $id );
		if ( 0 === $group->get_id() ) {
			return new WP_Error(
				'segmentflow_coupon_not_found',
				__( 'Coupon not found.', 'segmentflow-connect' ),
				[ 'status' => 404 ]
			);
		}
		if ( ! Segmentflow_WC_Coupon_Group::is_group( $group ) ) {
			return new WP_Error(
				'segmentflow_not_unique_codes',
				__( 'This coupon was not created with a unique code for each customer.', 'segmentflow-connect' ),
				[ 'status' => 409 ]
			);
		}

		return new WP_REST_Response( Segmentflow_WC_Coupon_Group::add_codes( $group, $codes ), 200 );
	}

	// =========================================================================
	// GET /discounts/redemptions?since=...
	// =========================================================================

	/**
	 * List orders that used a coupon since the given cursor.
	 *
	 * Returns one row per (order, coupon) pair. Orders are returned in
	 * ascending `createdAt` order so callers can advance the `since` cursor
	 * to the last seen `createdAt` and resume cleanly.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_redemptions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return new WP_Error(
				'segmentflow_woocommerce_inactive',
				__( 'WooCommerce is not active on this site.', 'segmentflow-connect' ),
				[ 'status' => 503 ]
			);
		}

		$since_param = (string) $request->get_param( 'since' );
		if ( '' === $since_param ) {
			return new WP_Error(
				'segmentflow_missing_since',
				__( '`since` query parameter is required (ISO 8601).', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		$since_timestamp = strtotime( $since_param );
		if ( false === $since_timestamp ) {
			return new WP_Error(
				'segmentflow_invalid_since',
				__( '`since` must be a parseable ISO 8601 timestamp.', 'segmentflow-connect' ),
				[ 'status' => 400 ]
			);
		}

		$orders = wc_get_orders(
			[
				'limit'        => self::REDEMPTIONS_PAGE_SIZE,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'date_created' => '>' . $since_timestamp,
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
			]
		);

		$redemptions = [];
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$coupon_items = $order->get_items( 'coupon' );
			if ( empty( $coupon_items ) ) {
				continue;
			}

			$created    = $order->get_date_created();
			$created_at = $created ? $created->format( DATE_ATOM ) : null;
			$customer   = $order->get_customer_id();

			foreach ( $coupon_items as $coupon_item ) {
				if ( ! $coupon_item instanceof WC_Order_Item_Coupon ) {
					continue;
				}
				$redemptions[] = [
					'providerOrderId' => (string) $order->get_id(),
					'code'            => strtoupper( (string) $coupon_item->get_code() ),
					'customerId'      => $customer > 0 ? (string) $customer : null,
					'email'           => $order->get_billing_email(),
					'amount'          => (float) $coupon_item->get_discount(),
					'currency'        => $order->get_currency(),
					'createdAt'       => $created_at,
				];
			}
		}

		return new WP_REST_Response(
			[
				'redemptions' => $redemptions,
				'hasMore'     => count( $orders ) >= self::REDEMPTIONS_PAGE_SIZE,
			],
			200
		);
	}

	// =========================================================================
	// helpers
	// =========================================================================

	/**
	 * Serialize a WC_Coupon to the API contract shape.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return array<string, mixed>
	 */
	private function serialize_coupon( WC_Coupon $coupon ): array {
		$expires    = $coupon->get_date_expires();
		$min_amount = $coupon->get_minimum_amount();

		return [
			'providerId'        => (int) $coupon->get_id(),
			'code'              => $coupon->get_code(),
			'kind'              => self::map_discount_type( (string) $coupon->get_discount_type() ),
			'amount'            => (float) $coupon->get_amount(),
			'minPurchaseAmount' => '' === $min_amount || null === $min_amount ? null : (float) $min_amount,
			'expiresAt'         => $expires ? $expires->format( DATE_ATOM ) : null,
			'currency'          => Segmentflow_WC_Helper::get_currency(),
		] + self::serialize_terms( $coupon );
	}

	/**
	 * The coupon's discount terms in the API contract shape.
	 *
	 * `oncePerCustomer` is true when WooCommerce limits the coupon to one use
	 * per user, whoever set that limit.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return array{eligibility: string, oncePerCustomer: bool}
	 */
	private static function serialize_terms( WC_Coupon $coupon ): array {
		return [
			'eligibility'     => Segmentflow_WC_Discount_Eligibility::get_for_coupon( $coupon ),
			'oncePerCustomer' => 1 === (int) $coupon->get_usage_limit_per_user(),
			'codeStyle'       => Segmentflow_WC_Coupon_Group::code_style( $coupon ),
		];
	}

	/**
	 * Apply a change to a coupon, or to one page of a unique-code group.
	 *
	 * With no cursor the coupon itself changes first, so customer coupons
	 * added meanwhile copy the new state. Then the group's customer coupons
	 * after the cursor change, a page at a time.
	 *
	 * @param WC_Coupon $coupon The coupon the request names.
	 * @param int       $after  The cursor: 0 for the first call.
	 * @param callable  $change Sets the change on a coupon (not saved yet).
	 * @return int|null The cursor for the next call, or null when done.
	 */
	private static function update_group_page( WC_Coupon $coupon, int $after, callable $change ): ?int {
		if ( 0 === $after ) {
			$change( $coupon );
			$coupon->save();
		}
		if ( ! Segmentflow_WC_Coupon_Group::is_group( $coupon ) ) {
			return null;
		}

		$member_ids = Segmentflow_WC_Coupon_Group::member_ids( $coupon->get_id(), $after, Segmentflow_WC_Coupon_Group::PAGE_SIZE );
		foreach ( $member_ids as $member_id ) {
			$member = new WC_Coupon( $member_id );
			$change( $member );
			$member->save();
		}

		return count( $member_ids ) >= Segmentflow_WC_Coupon_Group::PAGE_SIZE ? (int) end( $member_ids ) : null;
	}

	/**
	 * The request's `after` cursor: 0 when left out, null when invalid.
	 *
	 * @param array<string, mixed> $params The JSON body.
	 * @return int|null
	 */
	private static function after_cursor( array $params ): ?int {
		$after = $params['after'] ?? 0;
		return is_int( $after ) && $after >= 0 ? $after : null;
	}

	/**
	 * The error for an `after` cursor that isn't a non-negative integer.
	 *
	 * @return WP_Error
	 */
	private static function invalid_after_error(): WP_Error {
		return new WP_Error(
			'segmentflow_invalid_after',
			__( 'after must be a non-negative integer.', 'segmentflow-connect' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Map a WooCommerce discount_type to the Segmentflow `kind` vocabulary.
	 *
	 * Slice 1.3 only writes 'percent', but reads may surface coupons created
	 * outside the plugin — we map them honestly so the backend can decide
	 * whether to expose them.
	 *
	 * @param string $wc_type WooCommerce discount type.
	 * @return string
	 */
	private static function map_discount_type( string $wc_type ): string {
		return match ( $wc_type ) {
			'percent'                       => 'percentage',
			'fixed_cart', 'fixed_product'   => 'fixed',
			default                         => 'unsupported',
		};
	}
}
