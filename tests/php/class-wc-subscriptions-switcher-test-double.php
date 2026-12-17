<?php
/**
 * Stand-in for the mock free trial WC_Subscriptions_Switcher gives a switch in the cart.
 *
 * Subscriptions is not installed in the test environment. For a switch whose first
 * payment is not today, Subscriptions charges only the upgrade cost at checkout: its
 * maybe_set_free_trial() gives the cart item a free trial on woocommerce_before_calculate_totals
 * (priority 100), so the item is priced at its sign-up fee, and its maybe_unset_free_trial()
 * takes the trial off again on woocommerce_subscriptions_calculated_total (priority 10000),
 * once the recurring carts are totalled. A test hooks both as Subscriptions does.
 *
 * Matches the Subscriptions 7.8.2 and 9.3.0 sources (includes/switching/class-wc-subscriptions-switcher.php):
 * both use the same condition and hook priorities.
 *
 * @package WooCommerce\Tests
 */

if ( ! class_exists( 'WC_Subscriptions_Switcher' ) ) {
	/**
	 * Double for WC_Subscriptions_Switcher's mock free trial.
	 */
	class WC_Subscriptions_Switcher {

		/**
		 * Whether a switch in the cart has the mock free trial on.
		 *
		 * @var bool
		 */
		public static $free_trial = false;

		/**
		 * Turn the free trial on when the cart holds a switch whose first payment is not today.
		 *
		 * @param mixed $total Passed through, as the real method is also a filter.
		 * @return mixed
		 */
		public static function maybe_set_free_trial( $total = '' ) {
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				if ( ! empty( $cart_item['subscription_switch']['first_payment_timestamp'] ) ) {
					self::$free_trial = true;
				}
			}

			return $total;
		}

		/**
		 * Turn the free trial off.
		 *
		 * @param mixed $total Passed through, as the real method is also a filter.
		 * @return mixed
		 */
		public static function maybe_unset_free_trial( $total = '' ) {
			self::$free_trial = false;

			return $total;
		}
	}
}
