<?php
/**
 * Stand-in for WC_Order_Item_Pending_Switch, copied from WooCommerce Subscriptions 9.3.0.
 *
 * Subscriptions is not installed in the test environment. At the switch checkout it
 * adds the new item to the subscription as a line_item_pending_switch. When the switch
 * order is paid it changes that item's type to line_item, and the old item's type to
 * line_item_switched (see class-wc-subscription-line-item-switched-test-double.php),
 * with wcs_update_order_item_type(). A test registers the item types' data stores,
 * class names and groups as WCS_Custom_Order_Item_Manager and
 * WC_Subscriptions_Core_Plugin::add_data_stores() do.
 *
 * @package WooCommerce\Tests
 */

if ( ! class_exists( 'WC_Order_Item_Pending_Switch' ) ) {
	/**
	 * Double for WC_Order_Item_Pending_Switch: the new item while the switch order is unpaid.
	 */
	class WC_Order_Item_Pending_Switch extends WC_Order_Item_Product {

		/**
		 * The item's type.
		 *
		 * @return string
		 */
		public function get_type() {
			return 'line_item_pending_switch';
		}
	}
}
