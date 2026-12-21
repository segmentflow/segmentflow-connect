<?php
/**
 * Segmentflow WooCommerce coupon groups: a unique code for each customer.
 *
 * A Segmentflow Discount with a unique code for each customer
 * (segmentflow-main#4891) is one coupon group in WooCommerce:
 *
 *   - The group's first coupon is created by POST /discounts with
 *     `codeStyle: "unique"`. Its ID is the Discount's provider ID, and every
 *     group-wide change is asked of it. It is marked with STYLE_META_KEY.
 *   - Each customer's code is its own coupon, added by POST
 *     /discounts/{id}/codes. It copies the first coupon's terms and status,
 *     and points back to it with GROUP_META_KEY.
 *   - Every coupon of the group works once (`usage_limit` 1).
 *
 * Pause, resume, a new end date and delete act on every coupon of the group,
 * a page at a time (see Segmentflow_WC_Discounts). While a change is still
 * reaching every coupon, the validity check below follows the first coupon:
 * a customer's code never works while the group is paused, deleted or past
 * its end date.
 *
 * @package Segmentflow_Connect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Segmentflow_WC_Coupon_Group
 */
class Segmentflow_WC_Coupon_Group {

	/**
	 * Meta key on each customer's coupon: the group's first coupon ID.
	 */
	public const GROUP_META_KEY = '_segmentflow_coupon_group';

	/**
	 * Meta key on a group's first coupon: the code style, `unique`.
	 */
	public const STYLE_META_KEY = '_segmentflow_code_style';

	/**
	 * One code shared by every customer (the default).
	 */
	public const SHARED = 'shared';

	/**
	 * A unique code for each customer.
	 */
	public const UNIQUE = 'unique';

	/**
	 * Most codes one POST /discounts/{id}/codes call adds.
	 */
	public const ADD_CODES_MAX = 100;

	/**
	 * Most coupons one group-wide change updates or deletes per call.
	 */
	public const PAGE_SIZE = 200;

	/**
	 * Allowed coupon code charset and length (as Segmentflow_WC_Discounts).
	 */
	private const CODE_PATTERN = '/^[A-Z0-9_\-]{3,20}$/';

	/**
	 * The code styles the create endpoint accepts.
	 *
	 * @return string[]
	 */
	public static function code_styles(): array {
		return [ self::SHARED, self::UNIQUE ];
	}

	/**
	 * Whether the coupon is the first coupon of a unique-code group.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return bool
	 */
	public static function is_group( WC_Coupon $coupon ): bool {
		return self::UNIQUE === $coupon->get_meta( self::STYLE_META_KEY, true );
	}

	/**
	 * The coupon's code style.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return string
	 */
	public static function code_style( WC_Coupon $coupon ): string {
		return self::is_group( $coupon ) ? self::UNIQUE : self::SHARED;
	}

	/**
	 * The group's first coupon ID for a customer's coupon, or 0.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return int
	 */
	public static function group_id_of( WC_Coupon $coupon ): int {
		return absint( $coupon->get_meta( self::GROUP_META_KEY, true ) );
	}

	/**
	 * Make a new coupon the first of a unique-code group. Call before save.
	 *
	 * @param WC_Coupon $coupon The unsaved coupon.
	 */
	public static function start_group( WC_Coupon $coupon ): void {
		$coupon->set_usage_limit( 1 );
		$coupon->update_meta_data( self::STYLE_META_KEY, self::UNIQUE );
	}

	/**
	 * The group's customer coupon IDs after a cursor, in ID order.
	 *
	 * Trashed coupons are included, so a delete leaves none behind.
	 *
	 * @param int $group_id The group's first coupon ID.
	 * @param int $after    Only IDs greater than this.
	 * @param int $limit    Most IDs returned.
	 * @return int[]
	 */
	public static function member_ids( int $group_id, int $after, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged walk over a coupon group; a cached copy could skip coupons.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE m.meta_value = %s AND p.post_type = 'shop_coupon' AND p.ID > %d
				ORDER BY p.ID ASC LIMIT %d",
				self::GROUP_META_KEY,
				(string) $group_id,
				$after,
				$limit
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * Add one single-use coupon per code to the group.
	 *
	 * A code the group already holds counts as added, so a retried batch is
	 * safe. A code another coupon uses, or that isn't a valid code, is
	 * refused with the reason.
	 *
	 * @param WC_Coupon $group The group's first coupon.
	 * @param string[]  $codes The codes to add.
	 * @return array{added: string[], refused: array<int, array{code: string, reason: string}>}
	 */
	public static function add_codes( WC_Coupon $group, array $codes ): array {
		$added   = [];
		$refused = [];
		$seen    = [];

		foreach ( $codes as $raw ) {
			$code = is_string( $raw ) ? strtoupper( $raw ) : '';
			if ( '' === $code || 1 !== preg_match( self::CODE_PATTERN, $code ) ) {
				$refused[] = [
					'code'   => is_scalar( $raw ) ? (string) $raw : '',
					'reason' => __( 'A code must be 3 to 20 letters, numbers, dashes or underscores.', 'segmentflow-connect' ),
				];
				continue;
			}
			if ( isset( $seen[ $code ] ) ) {
				continue;
			}
			$seen[ $code ] = true;

			$reason = self::add_code( $group, $code );
			if ( null === $reason ) {
				$added[] = $code;
			} else {
				$refused[] = [
					'code'   => $code,
					'reason' => $reason,
				];
			}
		}

		return [
			'added'   => $added,
			'refused' => $refused,
		];
	}

	/**
	 * Register the check that keeps a customer's code in step with its group.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_coupon_is_valid', [ $this, 'filter_coupon_is_valid' ], 10, 2 );
	}

	/**
	 * Refuse a customer's code when its group is paused, deleted or past its end date.
	 *
	 * @param bool      $valid  Whether WooCommerce considers the coupon valid so far.
	 * @param WC_Coupon $coupon The coupon.
	 * @return bool
	 * @throws Exception When the group no longer takes the code.
	 */
	public function filter_coupon_is_valid( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon ) {
			return $valid;
		}

		$group_id = self::group_id_of( $coupon );
		if ( 0 === $group_id ) {
			return $valid;
		}

		$group = new WC_Coupon( $group_id );
		if ( 0 === $group->get_id() || 'publish' !== $group->get_status() ) {
			throw new Exception(
				esc_html( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_NOT_EXIST ) ),
				(int) WC_Coupon::E_WC_COUPON_NOT_EXIST
			);
		}

		$expires = $group->get_date_expires();
		if ( $expires && $expires->getTimestamp() < time() ) {
			throw new Exception(
				esc_html( $coupon->get_coupon_error( WC_Coupon::E_WC_COUPON_EXPIRED ) ),
				(int) WC_Coupon::E_WC_COUPON_EXPIRED
			);
		}

		return $valid;
	}

	/**
	 * Add one code, or say why it can't be added.
	 *
	 * @param WC_Coupon $group The group's first coupon.
	 * @param string    $code  An upper-cased, valid code.
	 * @return string|null Null when the group holds the code.
	 */
	private static function add_code( WC_Coupon $group, string $code ): ?string {
		$existing_ids = self::coupon_ids_with_code( $code );
		if ( [] !== $existing_ids ) {
			$existing_id = $existing_ids[0];
			$in_group    = $existing_id === $group->get_id()
				|| self::group_id_of( new WC_Coupon( $existing_id ) ) === $group->get_id();
			return $in_group ? null : __( 'Another WooCommerce coupon already uses this code.', 'segmentflow-connect' );
		}

		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_status( $group->get_status() );
		$coupon->set_description( $group->get_description() );
		$coupon->set_discount_type( $group->get_discount_type() );
		$coupon->set_amount( $group->get_amount() );
		$coupon->set_minimum_amount( $group->get_minimum_amount() );
		$coupon->set_date_expires( $group->get_date_expires() );
		$coupon->set_usage_limit_per_user( $group->get_usage_limit_per_user() );
		$coupon->set_usage_limit( 1 );
		$coupon->update_meta_data(
			Segmentflow_WC_Discount_Eligibility::META_KEY,
			Segmentflow_WC_Discount_Eligibility::get_for_coupon( $group )
		);
		$coupon->update_meta_data( self::GROUP_META_KEY, (string) $group->get_id() );

		if ( ! $coupon->save() ) {
			return __( 'WooCommerce could not save this code.', 'segmentflow-connect' );
		}

		return null;
	}

	/**
	 * Every coupon with this code, whatever its status, but not trashed.
	 *
	 * `wc_get_coupon_id_by_code()` finds published coupons only, and a paused
	 * group's coupons are drafts.
	 *
	 * @param string $code The code.
	 * @return int[]
	 */
	private static function coupon_ids_with_code( string $code ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must see draft coupons, uncached, before making a code.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_title = %s AND post_type = 'shop_coupon' AND post_status != 'trash'
				ORDER BY ID ASC",
				wc_format_coupon_code( $code )
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}
}
