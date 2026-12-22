<?php
/**
 * Stand-in for WC_Subscription_Line_Item_Switched, copied from WooCommerce Subscriptions
 * 9.3.0: the old item of a subscription once a switch is done. See
 * class-wc-order-item-pending-switch-test-double.php.
 *
 * @package WooCommerce\Tests
 */

if ( ! class_exists( 'WC_Subscription_Line_Item_Switched' ) ) {
	/**
	 * Double for WC_Subscription_Line_Item_Switched: the old item once the switch is done.
	 */
	class WC_Subscription_Line_Item_Switched extends WC_Order_Item_Product {

		/**
		 * The item's type.
		 *
		 * @return string
		 */
		public function get_type() {
			return 'line_item_switched';
		}
	}
}
