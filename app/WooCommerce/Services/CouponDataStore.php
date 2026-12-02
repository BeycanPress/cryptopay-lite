<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\WooCommerce\Services;

// @phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

/**
 * WooCommerce's coupon data store for one cp_init (see Payment::excludeOwnCouponHolds()): the
 * coupon checks of the cart do not count the holds of the buyer's own order that this cart gives
 * back, as WooCommerce does not count that order's held stock. Nothing is released: other buyers'
 * checks count those holds, and a new hold (check_and_hold_coupon(), one atomic query) counts
 * every hold, so a coupon is never held beyond its usage limit.
 */
class CouponDataStore extends \WC_Coupon_Data_Store_CPT
{
    /**
     * The buyer's own order, whose holds the checks leave out.
     * @var \WC_Order
     */
    private \WC_Order $order;

    /**
     * @param \WC_Order $order
     */
    public function __construct(\WC_Order $order)
    {
        $this->order = $order;
    }

    /**
     * @param mixed $couponId
     * @return int the holds of the coupon, without the order's own
     */
    public function get_tentative_usage_count(mixed $couponId): int
    {
        $own = self::countHolds(
            (int) $couponId,
            $this->order->get_data_store()->get_coupon_held_keys($this->order, (int) $couponId)
        );

        return max(0, (int) parent::get_tentative_usage_count($couponId) - $own);
    }

    /**
     * @param mixed $couponId
     * @param mixed $userAliases
     * @return int the holds of the coupon for these user IDs and e-mail addresses, without the order's own
     */
    public function get_tentative_usages_for_user(mixed $couponId, mixed $userAliases): int
    {
        $own = self::countHolds(
            (int) $couponId,
            $this->order->get_data_store()->get_coupon_held_keys_for_users($this->order, (int) $couponId),
            (array) $userAliases
        );

        return max(0, (int) parent::get_tentative_usages_for_user($couponId, $userAliases) - $own);
    }

    /**
     * The hold an order keeps of a coupon (its held key), if WooCommerce counts it now: the row
     * exists and has not expired, and a customer's hold is for one of the aliases. These are
     * WooCommerce's own conditions for a tentative use, for this one row.
     * @param int $couponId
     * @param mixed $heldKey the order's held key for the coupon
     * @param array<mixed>|null $aliases user IDs and e-mail addresses for a customer's hold,
     * null for the coupon's usage limit
     * @return int 1 or 0
     */
    public static function countHolds(int $couponId, mixed $heldKey, ?array $aliases = null): int
    {
        global $wpdb;

        if (!is_string($heldKey) || '' === $heldKey || (null !== $aliases && [] === $aliases)) {
            return 0;
        }

        $prefix = null === $aliases ? '_coupon_held_' : '_maybe_used_by_';
        $query = "SELECT COUNT(meta_id) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s"
            . ' AND meta_key LIKE %s AND meta_key > %s';
        $args = [$couponId, $heldKey, $wpdb->esc_like($prefix) . '%', $prefix . time()];

        if (null !== $aliases) {
            $query .= ' AND meta_value IN (' . implode(', ', array_fill(0, count($aliases), '%s')) . ')';
            $args = array_merge($args, array_map('strval', $aliases));
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var($wpdb->prepare($query, $args));
    }
}
