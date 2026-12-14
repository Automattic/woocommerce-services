<?php
/**
 * Keeps the checked tax address on the order.
 *
 * Checkout checks the customer's address with TaxJar (CustomerAddressValidator). The
 * result is saved in hidden order meta with a fingerprint of the typed address, so
 * later lookups for the order (an edit, Recalculate) send the same address without
 * checking it again, even after the shared cache has expired or while TaxJar is down.
 * When the order's address changes, the fingerprint no longer matches, the new
 * address is checked and the meta is replaced.
 *
 * The meta holds a customer address, so it is erased with the order's other
 * personal data. Subscriptions copies order meta to the subscription and its renewals;
 * its eraser fires an action of its own, which erases the subscription's copy.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The checked tax address of an order.
 */
final class OrderTaxAddress {

	/**
	 * Order meta key. Leading underscore: hidden from the custom fields box.
	 */
	const META_KEY = '_wcs_tax_validated_address';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( self::class, 'erase' ), 10, 1 );
		add_action( 'woocommerce_privacy_remove_subscription_personal_data', array( self::class, 'erase' ), 10, 1 );
	}

	/**
	 * The saved result for this order, if it was made for this address.
	 *
	 * @param WC_Order $order   Order.
	 * @param Address  $address Address the order is taxed at, as typed.
	 * @return array|null A result in CustomerAddressValidator::check()'s shape, or null.
	 */
	public static function get( WC_Order $order, Address $address ) {
		$result = $order->get_meta( self::META_KEY, true, 'edit' );

		return CustomerAddressValidator::is_result_for( $result, CustomerAddressValidator::fingerprint( $address ) ) ? $result : null;
	}

	/**
	 * Save a result on the order.
	 *
	 * Saves only the meta when the order exists, so the order's own save hooks don't
	 * run in the middle of a tax calculation. With HPOS, WooCommerce also saves the
	 * whole order after a meta change when the order has no other changes; that save is
	 * skipped here. An order not saved yet gets the meta with its first save.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $result Result from CustomerAddressValidator::check().
	 */
	public static function save( WC_Order $order, array $result ) {
		$current = $order->get_meta( self::META_KEY, true, 'edit' );
		if ( $current === $result ) {
			return;
		}

		$order->update_meta_data( self::META_KEY, $result );

		if ( $order->get_id() ) {
			self::save_meta_only( $order );
		}
	}

	/**
	 * Save the order's meta without the whole-order save HPOS adds after a meta change,
	 * with the filter WooCommerce has for this since 8.8.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function save_meta_only( WC_Order $order ) {
		// A closure of its own, so removing it can't remove another plugin's __return_false.
		$skip_order_save = static function () {
			return false;
		};

		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_order_save, PHP_INT_MAX );

		try {
			$order->save_meta_data();
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $skip_order_save, PHP_INT_MAX );
		}
	}

	/**
	 * Remove the saved address when the personal data of an order or a subscription is
	 * erased, and the cached check of that address (CustomerAddressValidator), which
	 * would otherwise keep it until it expires.
	 *
	 * @param mixed $order Order or subscription passed by the privacy eraser.
	 */
	public static function erase( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$saved = $order->get_meta( self::META_KEY, true, 'edit' );
		if ( '' === $saved ) {
			return;
		}

		if ( is_array( $saved ) && isset( $saved['for'] ) && is_string( $saved['for'] ) && '' !== $saved['for'] ) {
			delete_transient( CustomerAddressValidator::CACHE_PREFIX . $saved['for'] );
		}

		$order->delete_meta_data( self::META_KEY );
		// A full save, not save_meta_data(): on posts storage with HPOS sync on, only the
		// order's save copies the delete to the HPOS tables. The eraser has saved the
		// order before this action, so the save hooks have run for it already.
		$order->save();
	}
}
