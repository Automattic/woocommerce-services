<?php
/**
 * Tests for a WooCommerce Subscriptions switch: the switch order and the subscription
 * it changes.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\StoreNotices\StoreNoticesNotifier;

/**
 * Class WP_Test_WC_Connect_TaxJar_Subscription_Switch
 *
 * WOOTAX-346: a subscription switch was not checked against the order lookup. The
 * rules (WOOTAX-470): a subscription is never locked, so any change that can change
 * its tax asks TaxJar; the orders it makes are locked once paid.
 *
 * Subscriptions is not installed. The doubles act as Subscriptions 9.3.0 does for an
 * upgrade from a $100 monthly product to a $200 monthly product, on the same billing
 * date, with the upgrade prorated to $50:
 *
 * - At the switch checkout the cart's line costs $50 (Subscriptions charges the
 *   prorated cost as a sign-up fee, with the mock free trial
 *   WC_Subscriptions_Switcher gives the cart item while the cart is totalled) and its
 *   recurring cart $200. WC_Subscriptions_Switcher::process_checkout() adds the $200
 *   item to the subscription as a line_item_pending_switch with the recurring cart's tax.
 * - When the switch order is paid, complete_subscription_switches() changes the new
 *   item's type to line_item and the old item's to line_item_switched, saves the
 *   subscription, reads it again and calls calculate_totals() on it.
 *
 * The store and the customer are in Denver, CO. The fake tax service answers 6%
 * (2.9% state, 3.1% city).
 */
class WP_Test_WC_Connect_TaxJar_Subscription_Switch extends WC_Unit_Test_Case {

	/**
	 * Recurring cart key Subscriptions gives a monthly product.
	 */
	const RECURRING_CART_KEY = '2026_12_11_monthly';

	/**
	 * Request bodies sent to the fake tax service, decoded.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * The integration, hooked by init() as on a store.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * Products created for the fixture.
	 *
	 * @var WC_Product[]
	 */
	private $products = array();

	/**
	 * The customer's billing and shipping address before the test, put back afterwards.
	 *
	 * @var array[]
	 */
	private $customer_address = array();

	/**
	 * Load the integration's dependencies and the Subscriptions doubles.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-custom-surcharge.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-functions.php';
		require_once __DIR__ . '/class-wc-subscription-test-double.php';
		require_once __DIR__ . '/wcs-functions-test-double.php';
		require_once __DIR__ . '/class-wc-subscriptions-cart-test-double.php';
		require_once __DIR__ . '/class-wc-subscriptions-synchroniser-test-double.php';
		require_once __DIR__ . '/class-wc-subscriptions-switcher-test-double.php';
		require_once __DIR__ . '/class-wc-order-item-pending-switch-test-double.php';
		require_once __DIR__ . '/class-wc-subscription-line-item-switched-test-double.php';
	}

	/**
	 * A Denver store with automated taxes on and an empty rate table, and the item types
	 * Subscriptions registers.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		$this->requests    = array();
		$this->integration = $this->make_integration();

		// The item types Subscriptions registers for a switch, with their data stores,
		// classes and groups.
		add_filter(
			'woocommerce_data_stores',
			static function ( $stores ) {
				$stores['order-item-line_item_pending_switch'] = 'WC_Order_Item_Product_Data_Store';
				$stores['order-item-line_item_switched']       = 'WC_Order_Item_Product_Data_Store';
				return $stores;
			}
		);
		add_filter(
			'woocommerce_get_order_item_classname',
			static function ( $classname, $item_type ) {
				return 'line_item_switched' === $item_type ? 'WC_Subscription_Line_Item_Switched' : $classname;
			},
			10,
			2
		);
		add_filter(
			'woocommerce_order_type_to_group',
			static function ( $groups ) {
				$groups['line_item_switched'] = 'switched_line_items';
				return $groups;
			}
		);

		$this->customer_address = array(
			'billing'  => WC()->customer->get_billing( 'edit' ),
			'shipping' => WC()->customer->get_shipping( 'edit' ),
		);
		WC()->customer->set_is_vat_exempt( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows, products, options and request state, and put the
	 * customer's address back.
	 */
	public function tear_down() {
		foreach ( $this->customer_address as $type => $address ) {
			foreach ( $address as $field => $value ) {
				WC()->customer->{"set_{$type}_{$field}"}( $value );
			}
		}
		WC_Subscriptions_Synchroniser::reset();
		WC_Subscriptions_Switcher::$free_trial   = false;
		WC_Subscriptions_Cart::$calculation_type = 'none';
		WC_Subscriptions_Cart::$sign_up_fee      = 0.0;
		wc_clear_notices();
		WC()->cart->empty_cart();
		WC()->session->set( 'order_awaiting_payment', null );
		$this->reset_rate_table();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
	}

	/**
	 * A new integration, hooked by init() as on a store.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function make_integration() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_taxjar' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, new StoreNoticesNotifier( false ) );
		$integration->init();

		return $integration;
	}

	/**
	 * Start the next request: unhook the integration and hook a new one, which remembers
	 * nothing from this request.
	 */
	private function start_new_request() {
		global $wp_filter;

		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$owner    = is_array( $function ) ? $function[0] : null;
					if ( $function instanceof Closure ) {
						$owner = ( new ReflectionFunction( $function ) )->getClosureThis();
					}
					if ( $owner === $this->integration ) {
						remove_filter( $hook_name, $function, $priority );
					}
				}
			}
		}

		$this->integration = $this->make_integration();
	}

	/**
	 * Empty the rate table.
	 */
	private function reset_rate_table() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Fake tax service, through the proxy: 6% in Denver for every line and shipping.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array
	 */
	public function fake_taxjar( $path, $args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The proxy's signature.
		$body             = json_decode( $args['body'], true );
		$this->requests[] = $body;

		$rates      = array(
			'state_tax_rate' => 0.029,
			'city_tax_rate'  => 0.031,
		);
		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$line_items[] = array_merge( array( 'id' => $line_item['id'] ), $rates, array( 'combined_tax_rate' => array_sum( $rates ) ) );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => array_sum( $rates ),
						'has_nexus'       => true,
						'freight_taxable' => true,
						'jurisdictions'   => array(
							'country' => 'US',
							'state'   => 'CO',
							'county'  => 'DENVER',
							'city'    => 'DENVER',
						),
						'breakdown'       => array(
							'line_items' => $line_items,
							'shipping'   => array_merge( $rates, array( 'combined_tax_rate' => array_sum( $rates ) ) ),
						),
					),
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Fixture helpers
	// -------------------------------------------------------------------------

	/**
	 * A virtual product at a price.
	 *
	 * @param string $price Price.
	 * @param string $name  Name.
	 * @return WC_Product
	 */
	private function create_product( $price, $name ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->set_name( $name );
		$product->set_virtual( true );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * The customer's address, in the order's field shape.
	 *
	 * @return array
	 */
	private static function address() {
		return array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '80202',
			'city'      => 'Denver',
			'address_1' => '1 Test St',
			'email'     => 'shopper@example.com',
		);
	}

	/**
	 * Load an order as a subscription from now on, as Subscriptions does.
	 *
	 * @param int $order_id Order id.
	 */
	private function load_as_subscription( $order_id ) {
		add_filter(
			'woocommerce_order_class',
			static function ( $classname, $order_type = null, $id = null ) use ( $order_id ) {
				return (int) $id === (int) $order_id ? 'WC_Subscription' : $classname;
			},
			PHP_INT_MAX,
			3
		);
		$this->forget_cached_order( $order_id );
		$this->assertInstanceOf( 'WC_Subscription', wc_get_order( $order_id ) );
	}

	/**
	 * Drop an order from WooCommerce's caches, as wcs_update_order_item_type() does.
	 *
	 * @param int $order_id Order id.
	 */
	private function forget_cached_order( $order_id ) {
		wp_cache_delete( 'order-items-' . $order_id, 'orders' );
		if ( class_exists( Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
	}

	/**
	 * A subscription to the $100 product, taxed from TaxJar's answer in an earlier request.
	 *
	 * @return array{subscription: WC_Order, item: int}
	 */
	private function create_subscription() {
		$order = wc_create_order();
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );
		$item_id = $order->add_product( $this->create_product( '100', 'Basic plan' ), 1 );
		$order->calculate_totals();
		$order->save();

		$this->load_as_subscription( $order->get_id() );
		$subscription = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'The subscription is taxed at 6% of $100' );

		$this->start_new_request();
		$this->requests = array();

		return array(
			'subscription' => $subscription,
			'item'         => $item_id,
		);
	}

	/**
	 * Act as Subscriptions does for a switch of the subscription to a $200 product with
	 * a $50 prorated upgrade cost, and fill the cart with it at checkout.
	 *
	 * The switch is not to a synced product, so the synchroniser gives it no free trial.
	 * WC_Subscriptions_Switcher gives the cart item a mock free trial on
	 * woocommerce_before_calculate_totals (priority 100), so while WooCommerce totals the
	 * cart the product costs the sign-up fee Subscriptions sets to the upgrade cost, and
	 * takes the trial off on woocommerce_subscriptions_calculated_total (priority 10000),
	 * after the recurring carts are totalled. Subscriptions' price filter is on only
	 * between woocommerce_before_calculate_totals and woocommerce_after_calculate_totals
	 * (priority 10). The recurring cart is a copy of the cart totalled inside the cart's
	 * total, at the $200 price.
	 *
	 * @param WC_Product $product The product switched to.
	 * @return WC_Cart The recurring cart Subscriptions keeps.
	 */
	private function fill_cart_with_a_switch( WC_Product $product ) {
		WC_Subscriptions_Cart::$calculation_type = 'none';
		WC_Subscriptions_Cart::$sign_up_fee      = 50.0;

		$pricing        = false;
		$recurring_cart = null;

		add_action( 'woocommerce_before_calculate_totals', array( 'WC_Subscriptions_Switcher', 'maybe_set_free_trial' ), 100 );
		add_filter( 'woocommerce_subscriptions_calculated_total', array( 'WC_Subscriptions_Switcher', 'maybe_unset_free_trial' ), 10000 );
		add_action(
			'woocommerce_before_calculate_totals',
			static function () use ( &$pricing ) {
				$pricing = true;
			}
		);
		add_action(
			'woocommerce_after_calculate_totals',
			static function () use ( &$pricing ) {
				$pricing = false;
			}
		);
		add_filter(
			'woocommerce_product_get_price',
			static function ( $price, $priced ) use ( &$pricing, $product ) {
				return $pricing && 'none' === WC_Subscriptions_Cart::$calculation_type && WC_Subscriptions_Switcher::$free_trial && $priced->get_id() === $product->get_id() ? '50' : $price;
			},
			100,
			2
		);
		add_filter(
			'woocommerce_calculated_total',
			static function ( $total, $cart ) use ( &$recurring_cart ) {
				if ( WC()->cart !== $cart || 'none' !== WC_Subscriptions_Cart::$calculation_type ) {
					return $total;
				}
				WC_Subscriptions_Cart::$calculation_type = 'recurring_total';
				$cart_copy                               = clone $cart;
				$cart_copy->recurring_cart_key           = self::RECURRING_CART_KEY;
				$cart_copy->calculate_totals();
				$recurring_cart                          = clone $cart_copy;
				WC_Subscriptions_Cart::$calculation_type = 'none';

				return apply_filters( 'woocommerce_subscriptions_calculated_total', $total ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Subscriptions' filter, applied as it applies it.
			},
			1000,
			2
		);

		WC()->cart->empty_cart();
		// The cart item of a switch whose first payment is not today, as Subscriptions adds it.
		WC()->cart->add_to_cart( $product->get_id(), 1, 0, array(), array( 'subscription_switch' => array( 'first_payment_timestamp' => strtotime( '+1 month' ) ) ) );
		WC()->customer->set_billing_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_billing_address_1( '1 Test St' );
		WC()->customer->set_shipping_address_1( '1 Test St' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		WC()->cart->calculate_totals();
		$this->assertInstanceOf( WC_Cart::class, $recurring_cart, 'The recurring cart was totalled' );

		return $recurring_cart;
	}

	/**
	 * Place the switch order from the cart with WC_Checkout::create_order().
	 *
	 * @return WC_Order
	 */
	private function checkout_order() {
		$order_id = WC()->checkout()->create_order(
			array(
				'billing_email'     => 'shopper@example.com',
				'payment_method'    => 'bacs',
				'billing_country'   => 'US',
				'billing_state'     => 'CO',
				'billing_postcode'  => '80202',
				'billing_city'      => 'Denver',
				'billing_address_1' => '1 Test St',
				'shipping_country'  => 'US',
				'shipping_state'    => 'CO',
				'shipping_postcode' => '80202',
				'shipping_city'     => 'Denver',
			)
		);
		$this->assertIsInt( $order_id, 'The switch order was not created.' );

		return wc_get_order( $order_id );
	}

	/**
	 * Add the new item to the subscription as WC_Subscriptions_Switcher::process_checkout()
	 * does for a single-item subscription on the same schedule: a line_item_pending_switch
	 * with the recurring cart's amounts and tax.
	 *
	 * @param int     $subscription_id The subscription.
	 * @param WC_Cart $recurring_cart  The recurring cart.
	 * @return int The new item's id.
	 */
	private function add_pending_switch_item( $subscription_id, WC_Cart $recurring_cart ) {
		$subscription = wc_get_order( $subscription_id );
		$this->assertInstanceOf( 'WC_Subscription', $subscription );

		foreach ( $recurring_cart->get_cart() as $cart_item_key => $cart_item ) {
			$item = new WC_Order_Item_Pending_Switch();
			$item->set_props(
				array(
					'quantity'     => $cart_item['quantity'],
					'variation'    => $cart_item['variation'],
					'subtotal'     => $cart_item['line_subtotal'],
					'total'        => $cart_item['line_total'],
					'subtotal_tax' => $cart_item['line_subtotal_tax'],
					'total_tax'    => $cart_item['line_tax'],
					'taxes'        => $cart_item['line_tax_data'],
				)
			);
			$product = $cart_item['data'];
			$item->set_props(
				array(
					'name'         => $product->get_name(),
					'tax_class'    => $product->get_tax_class(),
					'product_id'   => $product->get_id(),
					'variation_id' => 0,
				)
			);

			do_action( 'woocommerce_checkout_create_order_line_item', $item, $cart_item_key, $cart_item, $subscription ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core action, fired as Subscriptions fires it.

			$subscription->add_item( $item );
			$subscription->save();

			return $item->get_id();
		}

		$this->fail( 'The recurring cart is empty' );
	}

	/**
	 * Change an item's type in place, as wcs_update_order_item_type() does.
	 *
	 * @param int    $item_id         Item id.
	 * @param string $new_type        New type.
	 * @param int    $subscription_id The subscription it is on.
	 */
	private function update_order_item_type( $item_id, $new_type, $subscription_id ) {
		wc_update_order_item( $item_id, array( 'order_item_type' => $new_type ) );
		wp_cache_delete( 'item-' . $item_id, 'order-items' );
		$this->forget_cached_order( $subscription_id );
	}

	/**
	 * Complete the switch as WC_Subscriptions_Switcher::complete_subscription_switches()
	 * (9.3.0) does when the switch order is paid.
	 *
	 * @param int $subscription_id The subscription.
	 * @param int $new_item_id     The pending switch item.
	 * @param int $old_item_id     The item switched from.
	 * @return WC_Order The subscription, read back.
	 */
	private function complete_switch( $subscription_id, $new_item_id, $old_item_id ) {
		$this->update_order_item_type( $new_item_id, 'line_item', $subscription_id );
		$this->update_order_item_type( $old_item_id, 'line_item_switched', $subscription_id );

		$subscription = wc_get_order( $subscription_id );
		$subscription->add_order_note( 'Customer switched from: Basic plan to Pro plan.' );
		$subscription->save();

		$refreshed = wc_get_order( $subscription_id );
		$refreshed->calculate_totals();

		return wc_get_order( $subscription_id );
	}

	/**
	 * Create a renewal order, as Subscriptions does (wcs_create_order_from_subscription()):
	 * the subscription's lines and tax lines are copied with their tax, nothing is
	 * recalculated, and wcs_renewal_order_created filters the order.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @return WC_Order The renewal order, read back.
	 */
	private function create_renewal( WC_Order $subscription ) {
		$renewal = wc_create_order();
		$renewal->set_address( self::address(), 'billing' );
		$renewal->set_address( self::address(), 'shipping' );
		foreach ( $subscription->get_meta_data() as $meta ) {
			$renewal->update_meta_data( $meta->key, $meta->value );
		}
		foreach ( $subscription->get_items() as $item ) {
			$copy = new WC_Order_Item_Product();
			$copy->set_props(
				array(
					'name'       => $item->get_name(),
					'product_id' => $item->get_product_id(),
					'quantity'   => $item->get_quantity(),
					'tax_class'  => $item->get_tax_class(),
					'subtotal'   => $item->get_subtotal(),
					'total'      => $item->get_total(),
					'taxes'      => $item->get_taxes(),
				)
			);
			$renewal->add_item( $copy );
		}
		foreach ( $subscription->get_taxes() as $tax ) {
			$copy = new WC_Order_Item_Tax();
			$copy->set_props(
				array(
					'rate_id'            => $tax->get_rate_id(),
					'rate_code'          => $tax->get_rate_code(),
					'label'              => $tax->get_label(),
					'compound'           => $tax->get_compound(),
					'tax_total'          => $tax->get_tax_total(),
					'shipping_tax_total' => $tax->get_shipping_tax_total(),
					'rate_percent'       => $tax->get_rate_percent(),
				)
			);
			$renewal->add_item( $copy );
		}
		$renewal->set_cart_tax( $subscription->get_cart_tax() );
		$renewal->set_total( $subscription->get_total() );
		$renewal->save();

		$renewal = apply_filters( 'wcs_renewal_order_created', $renewal, $subscription ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Subscriptions' filter, applied as it applies it.
		$this->assertInstanceOf( WC_Order::class, $renewal );

		return wc_get_order( $renewal->get_id() );
	}

	/**
	 * Unit prices of the lines TaxJar was asked about, over all requests so far.
	 *
	 * @return float[]
	 */
	private function unit_prices_sent() {
		$prices = array();
		foreach ( $this->requests as $request ) {
			foreach ( $request['line_items'] ?? array() as $line_item ) {
				$prices[] = (float) $line_item['unit_price'];
			}
		}

		return $prices;
	}

	// -------------------------------------------------------------------------
	// (2) A subscription switch.
	// -------------------------------------------------------------------------

	/**
	 * @testdox The switch order is taxed from TaxJar's answer at checkout, though TaxJar is asked about the $200 price plus the $50 upgrade cost, not the $50 the order charges; the recurring cart asks about the $200 price.
	 *
	 * get_line_items() turns on only the synchroniser's free trial, and Subscriptions has
	 * taken the switcher's off by woocommerce_after_calculate_totals, so the line is sent
	 * at the price plus the sign-up fee. At a rate that doesn't depend on the amount the
	 * order still gets the right tax, as here. Where the rate depends on the amount (a
	 * clothing exemption under a price), it doesn't. This pins how it is now (WOOTAX-508): when
	 * get_line_items() also turns on the switcher's free trial, the line is sent at $50.
	 */
	public function test_switch_order_is_taxed_from_taxjar_at_checkout() {
		$this->create_subscription();
		$product_200 = $this->create_product( '200', 'Pro plan' );

		$recurring_cart = $this->fill_cart_with_a_switch( $product_200 );
		$switch_order   = $this->checkout_order();

		$this->assertContains( 250.0, $this->unit_prices_sent(), 'TaxJar was asked about the $200 price plus the $50 upgrade cost' );
		$this->assertNotContains( 50.0, $this->unit_prices_sent(), 'Not about the $50 the switch order charges' );
		$this->assertContains( 200.0, $this->unit_prices_sent(), 'TaxJar was asked about the $200 the subscription will charge' );
		// 6% of $50.
		$this->assertEqualsWithDelta( 3.0, (float) $switch_order->get_total_tax(), 0.001, 'The switch order is taxed' );
		$this->assertEqualsWithDelta( 53.0, (float) $switch_order->get_total(), 0.001 );
		$this->assertFalse( $switch_order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		// 6% of $200, the tax the new item takes to the subscription.
		$this->assertEqualsWithDelta( 12.0, (float) $recurring_cart->get_cart_contents_tax(), 0.001, 'The recurring cart is taxed' );
	}

	/**
	 * Place a switch of the subscription to the $200 product, up to the switch order's
	 * payment.
	 *
	 * @return array{subscription_id: int, old_item: int, new_item: int, switch_order: WC_Order}
	 */
	private function place_switch() {
		$fixture        = $this->create_subscription();
		$recurring_cart = $this->fill_cart_with_a_switch( $this->create_product( '200', 'Pro plan' ) );
		$switch_order   = $this->checkout_order();

		return array(
			'subscription_id' => $fixture['subscription']->get_id(),
			'old_item'        => $fixture['item'],
			'new_item'        => $this->add_pending_switch_item( $fixture['subscription']->get_id(), $recurring_cart ),
			'switch_order'    => $switch_order,
		);
	}

	/**
	 * Drop the tax service's cached answers, which live an hour.
	 */
	private function forget_cached_answers() {
		global $wpdb;
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_tj\\_tax\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}

	/**
	 * Assert the subscription holds only the $200 item, taxed at TaxJar's 6%, with the
	 * lookup note when it was looked up and without one when it was not.
	 *
	 * @param WC_Order $subscription The subscription, read back.
	 * @param int      $new_item_id  The item switched to.
	 * @param bool     $looked_up    Whether the recalculation looked the subscription up.
	 */
	private function assert_retaxed_on_the_new_item( WC_Order $subscription, $new_item_id, $looked_up = true ) {
		$this->assertSame( array( $new_item_id ), array_keys( $subscription->get_items() ), 'Only the new item is on the subscription' );
		// 6% of $200: tax 12, total 212.
		$this->assertEqualsWithDelta( 12.0, (float) $subscription->get_total_tax(), 0.001, 'The subscription is taxed on $200' );
		$this->assertEqualsWithDelta( 212.0, (float) $subscription->get_total(), 0.001 );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$notes = array_map(
			static function ( $note ) {
				return html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
			},
			wp_list_pluck( wc_get_order_notes( array( 'order_id' => $subscription->get_id() ) ), 'content' )
		);
		if ( ! $looked_up ) {
			// Newest first: only the notes written after the switch's own, since the
			// subscription got a lookup note when it was first taxed.
			$switch_note = array_search( 'Customer switched from: Basic plan to Pro plan.', $notes, true );
			$this->assertIsInt( $switch_note, 'The switch note. Notes: ' . wp_json_encode( $notes ) );
			$this->assertEmpty( preg_grep( '/^Tax recalculated/', array_slice( $notes, 0, $switch_note ) ), 'No lookup note after the switch. Notes: ' . wp_json_encode( $notes ) );
			return;
		}
		$this->assertStringStartsWith( 'Tax recalculated from $6.00 to $12.00 with today\'s rates', $notes[0], 'The note of a looked-up order' );
	}

	/**
	 * @testdox When the switch order is paid in a later request within the hour, the subscription's recalculation looks it up, answered from the cache of the recurring cart's identical request, and the subscription and its next renewal are taxed on the $200 product alone.
	 */
	public function test_switch_completed_in_a_later_request_retaxes_the_subscription() {
		$switch = $this->place_switch();

		// The payment gateway confirms the payment in its own request (an IPN or webhook).
		$this->start_new_request();
		$this->requests = array();
		$switch['switch_order']->payment_complete();
		$subscription = $this->complete_switch( $switch['subscription_id'], $switch['new_item'], $switch['old_item'] );

		// The recurring cart asked TaxJar about the same $200 line at the same address at
		// the switch checkout; that answer is cached for an hour.
		$this->assertCount( 0, $this->requests, 'Answered from the cache' );
		$this->assert_retaxed_on_the_new_item( $subscription, $switch['new_item'] );

		$this->start_new_request();
		$renewal = $this->create_renewal( $subscription );

		$this->assertCount( 0, $this->requests, 'The renewal copies the tax: no TaxJar request' );
		$this->assertEqualsWithDelta( 12.0, (float) $renewal->get_total_tax(), 0.001, 'The renewal charges the $200 product\'s tax' );
		$this->assertEqualsWithDelta( 212.0, (float) $renewal->get_total(), 0.001 );
	}

	/**
	 * @testdox When the switch order is paid after the cached answer expired (a bank transfer marked paid the next day), the subscription's recalculation asks TaxJar once and is taxed on the $200 product alone.
	 */
	public function test_switch_completed_after_the_cache_expired_asks_taxjar() {
		$switch = $this->place_switch();

		$this->start_new_request();
		$this->forget_cached_answers();
		$this->requests = array();
		$switch['switch_order']->payment_complete();
		$subscription = $this->complete_switch( $switch['subscription_id'], $switch['new_item'], $switch['old_item'] );

		$this->assertCount( 1, $this->requests, 'One TaxJar request for the changed subscription' );
		$this->assertSame( array( 200.0 ), array_map( 'floatval', wp_list_pluck( $this->requests[0]['line_items'], 'unit_price' ) ), 'About the $200 item alone' );
		$this->assert_retaxed_on_the_new_item( $subscription, $switch['new_item'] );
	}

	/**
	 * @testdox When the switch order is paid in the checkout's own request (a card payment), the subscription is taxed on the $200 product alone from the rates TaxJar's answer to the checkout saved, with no new request.
	 *
	 * In a request whose cart TaxJar answered, the order path leaves every order to
	 * WooCommerce (should_preserve_order_taxes()), and WooCommerce takes the rates the
	 * answer for this address saved. So no note is written.
	 */
	public function test_switch_completed_in_the_checkout_request_retaxes_the_subscription() {
		$switch = $this->place_switch();

		$this->requests = array();
		$switch['switch_order']->payment_complete();
		$subscription = $this->complete_switch( $switch['subscription_id'], $switch['new_item'], $switch['old_item'] );

		$this->assertCount( 0, $this->requests, 'No new TaxJar request' );
		$this->assert_retaxed_on_the_new_item( $subscription, $switch['new_item'], false );
	}
}
