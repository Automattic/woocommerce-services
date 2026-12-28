<?php
/**
 * Tests for the tax of a cart collected at a Block checkout pickup location.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WooCommerce\Blocks\Shipping\PickupLocation;
use Automattic\WooCommerce\Blocks\Shipping\ShippingController;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Utilities\ShippingUtil;

/**
 * Class WP_Test_WC_Connect_TaxJar_Pickup_Location_Cart
 *
 * The store is at 1 Store St, Littleton, CO 80120. Pickup location 0 is in Boulder, CO 80301.
 * The shopper lives in Denver, CO 80202. The product is $20, and every shipping method costs $10.
 *
 * The fake TaxJar answers per ZIP, and taxes shipping only when a test says so:
 *
 *   80120 (Littleton) state 2.9% + city 5.1% = 8%
 *   80301 (Boulder)   state 2.9% + city 5.7% = 8.6%
 *   other CO ZIPs     state 2.9%
 *
 * WooCommerce moves the cart's tax address to the pickup location, and the integration's
 * callback on the same filter runs after it.
 */
class WP_Test_WC_Connect_TaxJar_Pickup_Location_Cart extends WC_Unit_Test_Case {

	const TAXABLE_ADDRESS_HOOK = 'woocommerce_customer_taxable_address';

	/**
	 * Boulder, the address of pickup location 0.
	 */
	const BOULDER = array(
		'address_1' => '5 Pickup Rd',
		'city'      => 'Boulder',
		'state'     => 'CO',
		'postcode'  => '80301',
		'country'   => 'US',
	);

	/**
	 * Integration under test.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * Request bodies sent to the fake TaxJar, decoded.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * When true the fake TaxJar does not answer.
	 *
	 * @var bool
	 */
	private $taxjar_down = false;

	/**
	 * When true the fake TaxJar taxes shipping.
	 *
	 * @var bool
	 */
	private $shipping_taxed = false;

	/**
	 * The product in the cart.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * Shipping zone instance ids by method id.
	 *
	 * @var int[]
	 */
	private $instances = array();

	/**
	 * Load the integration's dependencies.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-custom-surcharge.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-functions.php';
	}

	/**
	 * Build the store and the cart, and register the integration's hooks as a store does.
	 */
	public function set_up() {
		parent::set_up();
		$this->clear_rates();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Littleton' );
		update_option( 'woocommerce_store_postcode', '80120' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		update_option(
			'woocommerce_pickup_location_settings',
			array(
				'enabled'    => 'yes',
				'title'      => 'Pickup',
				'tax_status' => 'taxable',
				'cost'       => '10',
			)
		);
		$this->set_location( self::BOULDER );

		$zone = new WC_Shipping_Zone( 0 );
		foreach ( array( 'flat_rate', 'local_pickup' ) as $method ) {
			$this->instances[ $method ] = $zone->add_shipping_method( $method );
			update_option(
				"woocommerce_{$method}_{$this->instances[ $method ]}_settings",
				array(
					'title'      => $method,
					'tax_status' => 'taxable',
					'cost'       => '10',
				)
			);
		}
		// WooCommerce registers it only while the checkout page has the Checkout block.
		add_action( 'woocommerce_load_shipping_methods', array( $this, 'register_pickup_location' ) );

		$this->requests       = array();
		$this->taxjar_down    = false;
		$this->shipping_taxed = false;

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_taxjar' ) );
		$logger   = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks   = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();
		$notifier = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );

		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, $notifier );
		$this->integration->init();

		WC()->customer->set_is_vat_exempt( false );
		WC()->customer->set_billing_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_billing_address_1( '9 Main St' );
		WC()->customer->set_shipping_address_1( '9 Main St' );

		// Look like a Store API request, so calculate_totals() runs.
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/batch';

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 20 );
		$this->product->save();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// The bug needs WooCommerce's own callback, run before the integration's.
		$this->assertNotNull( $this->get_blocks_callback(), 'WooCommerce does not hook its pickup location callback in this test.' );
	}

	/**
	 * Undo set_up().
	 */
	public function tear_down() {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		remove_action( 'woocommerce_load_shipping_methods', array( $this, 'register_pickup_location' ) );
		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', array() );
		WC()->session->set( 'previous_shipping_methods', null );
		$zone = new WC_Shipping_Zone( 0 );
		foreach ( $this->instances as $instance_id ) {
			$zone->delete_shipping_method( $instance_id );
		}
		$this->instances = array();
		WC()->shipping()->unregister_shipping_methods();
		$this->product->delete( true );
		$this->clear_rates();

		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', 'woocommerce_pickup_location_settings', 'pickup_location_pickup_locations', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
	}

	/**
	 * Register WooCommerce's pickup location method, as the Checkout block does.
	 */
	public function register_pickup_location() {
		WC()->shipping()->register_shipping_method( new PickupLocation() );
	}

	/**
	 * Fake TaxJar proxy: records the request and answers with the rates in the class docblock.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array|WP_Error
	 */
	public function fake_taxjar( $path, $args ) {
		$body             = json_decode( $args['body'], true );
		$this->requests[] = $body;

		if ( $this->taxjar_down ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}

		$city     = array(
			'80120' => 0.051,
			'80301' => 0.057,
		);
		$rates    = array(
			'state_tax_rate' => 0.029,
			'city_tax_rate'  => $city[ $body['to_zip'] ] ?? 0.0,
		);
		$combined = array( 'combined_tax_rate' => array_sum( $rates ) );

		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$line_items[] = array_merge(
				array(
					'id'             => $line_item['id'],
					'taxable_amount' => (float) $line_item['unit_price'] * (float) $line_item['quantity'],
				),
				$rates,
				$combined
			);
		}
		$breakdown = array( 'line_items' => $line_items );
		if ( $this->shipping_taxed && (float) $body['shipping'] > 0 ) {
			$breakdown['shipping'] = array_merge( $rates, $combined );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => array_sum( $rates ),
						'has_nexus'       => true,
						'freight_taxable' => $this->shipping_taxed,
						'jurisdictions'   => array(
							'country' => 'US',
							'state'   => 'CO',
							'county'  => 'COUNTY',
							'city'    => strtoupper( (string) $body['to_city'] ),
						),
						'breakdown'       => $breakdown,
					),
				)
			),
		);
	}

	/**
	 * Delete the saved tax rates and lookups.
	 */
	private function clear_rates() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Save one pickup location.
	 *
	 * @param array $address Its address.
	 * @param int   $index   Its index.
	 */
	private function set_location( array $address, $index = 0 ) {
		update_option(
			'pickup_location_pickup_locations',
			array(
				$index => array(
					'name'    => 'Location',
					'address' => $address,
					'details' => '',
					'enabled' => true,
				),
			)
		);
	}

	/**
	 * WooCommerce's callback that moves the cart's tax address to the pickup location.
	 *
	 * @return array|null The callback and its priority.
	 */
	private function get_blocks_callback() {
		foreach ( $GLOBALS['wp_filter'][ self::TAXABLE_ADDRESS_HOOK ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && $function[0] instanceof ShippingController && 'filter_taxable_address' === $function[1] ) {
					return array( $function, $priority );
				}
			}
		}

		return null;
	}

	/**
	 * Choose a rate for each package and total the cart, as a shopper on the checkout does.
	 *
	 * The first total lists the rates: WooCommerce ignores a chosen rate it did not list.
	 *
	 * @param string ...$rate_ids Rate id for each package.
	 */
	private function choose( ...$rate_ids ) {
		WC()->cart->calculate_totals();
		$this->requests = array();
		WC()->session->set( 'chosen_shipping_methods', $rate_ids );
		WC()->cart->calculate_totals();
		$this->assertSame( $rate_ids, WC()->session->get( 'chosen_shipping_methods' ), 'WooCommerce kept the chosen rates' );
	}

	/**
	 * Rate id of a zone's method.
	 *
	 * @param string $method Method id.
	 * @return string
	 */
	private function zone_rate( $method ) {
		return $method . ':' . $this->instances[ $method ];
	}

	/**
	 * Split the cart in two packages with the same product.
	 */
	private function split_into_two_packages() {
		add_filter(
			'woocommerce_cart_shipping_packages',
			static function ( $packages ) {
				return array( $packages[0], array_merge( $packages[0], array( 'second' => true ) ) );
			}
		);
	}

	/**
	 * Where the last lookup asked: street, city, ZIP.
	 *
	 * @return string[]
	 */
	private function asked_at() {
		$this->assertNotEmpty( $this->requests, 'TaxJar was asked' );
		$body = end( $this->requests );

		return array( $body['to_street'], strtoupper( $body['to_city'] ), $body['to_zip'] );
	}

	/**
	 * Create the order from the cart, as the Store API's checkout does.
	 *
	 * @return WC_Order The order reloaded from the database.
	 */
	private function store_api_order() {
		$order = ( new OrderController() )->create_order_from_cart();
		$order->set_status( 'on-hold' );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Press Recalculate on the order screen: post the customer's address, as core's script does.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order reloaded from the database.
	 */
	private function admin_recalculate( WC_Order $order ) {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = array(
			'order_id' => $order->get_id(),
			'country'  => 'US',
			'state'    => 'CO',
			'postcode' => '80202',
			'city'     => 'Denver',
			'street'   => '9 Main St',
			'items'    => '',
		);

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$_POST      = wp_slash( $post );
		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\Orders\TaxesController::class )->calc_line_taxes( $post );
		} finally {
			$_POST = $saved_post;
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Assert an order's item tax, shipping tax and total.
	 *
	 * @param WC_Order $order        Order.
	 * @param float    $cart_tax     Expected item tax.
	 * @param float    $shipping_tax Expected shipping tax.
	 * @param string   $message      Which step it is.
	 */
	private function assert_order_tax( WC_Order $order, $cart_tax, $shipping_tax, $message ) {
		$this->assertEqualsWithDelta( $cart_tax, (float) $order->get_cart_tax(), 0.001, "$message: item tax" );
		$this->assertEqualsWithDelta( $shipping_tax, (float) $order->get_shipping_tax(), 0.001, "$message: shipping tax" );
		$this->assertEqualsWithDelta( 30 + $cart_tax + $shipping_tax, (float) $order->get_total(), 0.001, "$message: total" );
	}

	/**
	 * Pass an address to the integration's callback.
	 *
	 * @param array $address Address.
	 * @return array
	 */
	private function filter_address( array $address ) {
		return $this->integration->append_base_address_to_customer_taxable_address( $address );
	}

	// -------------------------------------------------------------------------
	// Taxed at the pickup location.
	// -------------------------------------------------------------------------

	/**
	 * @testdox A cart collected at a pickup location in another town is taxed there.
	 */
	public function test_cart_is_taxed_at_the_pickup_location() {
		$this->choose( 'pickup_location:0' );

		$this->assertSame( array( '', 'BOULDER', '80301' ), $this->asked_at() );
		$this->assertEqualsWithDelta( 1.72, (float) WC()->cart->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox A Store API order collected at a pickup location is charged that town's tax, and Recalculate keeps it.
	 */
	public function test_store_api_order_keeps_its_tax_on_recalculate() {
		$this->choose( 'pickup_location:0' );

		$order = $this->store_api_order();
		$this->assert_order_tax( $order, 1.72, 0.0, 'placed' );
		$this->assert_order_tax( $this->admin_recalculate( $order ), 1.72, 0.0, 'recalculated' );
	}

	/**
	 * @testdox Where shipping is taxed, the cart, the Store API order and Recalculate tax the pickup cost the same.
	 */
	public function test_taxed_pickup_cost_is_the_same_in_cart_and_order() {
		$this->shipping_taxed = true;
		$this->choose( 'pickup_location:0' );

		$this->assertEqualsWithDelta( 0.86, (float) WC()->cart->get_shipping_tax(), 0.001, 'cart' );
		$order = $this->store_api_order();
		$this->assert_order_tax( $order, 1.72, 0.86, 'placed' );
		$this->assert_order_tax( $this->admin_recalculate( $order ), 1.72, 0.86, 'recalculated' );
	}

	/**
	 * @testdox A pickup cost set to "Not taxable" gets no tax in the cart, the order and Recalculate, where shipping is taxed.
	 */
	public function test_not_taxable_pickup_cost_is_not_taxed_on_the_order() {
		$this->shipping_taxed = true;
		$settings             = get_option( 'woocommerce_pickup_location_settings' );
		update_option( 'woocommerce_pickup_location_settings', array_merge( $settings, array( 'tax_status' => 'none' ) ) );
		$this->choose( 'pickup_location:0' );

		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'cart' );
		$order = $this->store_api_order();
		$this->assert_order_tax( $order, 1.72, 0.0, 'placed' );
		$this->assert_order_tax( $this->admin_recalculate( $order ), 1.72, 0.0, 'recalculated' );
	}

	/**
	 * @testdox When TaxJar does not answer, the cart uses the pickup location's saved rate.
	 */
	public function test_failed_lookup_uses_the_saved_rate_of_the_pickup_location() {
		foreach ( array( array( '80120', 'LITTLETON', '8.0000' ), array( '80301', 'BOULDER', '8.6000' ) ) as list( $postcode, $city, $rate ) ) {
			$rate_id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'CO',
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'Tax',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => '',
				)
			);
			WC_Tax::_update_tax_rate_postcodes( $rate_id, $postcode );
			WC_Tax::_update_tax_rate_cities( $rate_id, $city );
		}
		$this->taxjar_down = true;

		$this->choose( 'pickup_location:0' );

		$this->assertEqualsWithDelta( 1.72, (float) WC()->cart->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox The callback keeps the pickup location's address, with the number of values it was given.
	 */
	public function test_callback_keeps_the_pickup_location_address() {
		$this->choose( 'pickup_location:0' );

		$this->assertSame( array( 'US', 'CO', '80301', 'Boulder' ), $this->filter_address( array( 'US', 'CO', '80301', 'Boulder' ) ) );
		$this->assertSame( array( 'US', 'CO', '80301', 'Boulder', '' ), $this->filter_address( array( 'US', 'CO', '80301', 'Boulder', '' ) ) );
	}

	/**
	 * @testdox With two packages, a pickup location chosen for the first one decides the tax address, as in WooCommerce.
	 */
	public function test_pickup_location_first_and_local_pickup_second_is_taxed_at_the_location() {
		$this->split_into_two_packages();
		$this->choose( 'pickup_location:0', $this->zone_rate( 'local_pickup' ) );

		$this->assertSame( array( '', 'BOULDER', '80301' ), $this->asked_at() );
	}

	// -------------------------------------------------------------------------
	// Not taxed at the pickup location.
	// -------------------------------------------------------------------------

	/**
	 * @testdox With two packages, local pickup chosen for the first one is taxed at the store.
	 */
	public function test_local_pickup_first_and_pickup_location_second_is_taxed_at_the_store() {
		$this->split_into_two_packages();
		$this->choose( $this->zone_rate( 'local_pickup' ), 'pickup_location:0' );

		$this->assertSame( array( '1 Store St', 'LITTLETON', '80120' ), $this->asked_at() );
		// Also when another callback passes the location's address.
		$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), $this->filter_address( array( 'US', 'CO', '80301', 'Boulder' ) ) );
	}

	/**
	 * @testdox A pickup location with no usable address leaves the store address in place, not the customer's.
	 *
	 * @dataProvider provide_unusable_locations
	 *
	 * @param array|null $address Address saved for the location, null when it was deleted.
	 */
	public function test_unusable_pickup_location_uses_the_store_address( $address ) {
		$this->choose( 'pickup_location:0' );
		if ( null === $address ) {
			update_option( 'pickup_location_pickup_locations', array() );
		} else {
			$this->set_location( $address );
		}

		$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), $this->filter_address( array( 'US', 'CO', '80202', 'Denver' ) ) );
		$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), WC()->customer->get_taxable_address() );
	}

	/**
	 * Locations WooCommerce does not move the cart to, or whose address is incomplete.
	 *
	 * @return array[]
	 */
	public static function provide_unusable_locations() {
		return array(
			'deleted'    => array( null ),
			'no address' => array( array() ),
			'no country' => array( array_merge( self::BOULDER, array( 'country' => '' ) ) ),
			'no ZIP'     => array( array_merge( self::BOULDER, array( 'postcode' => '' ) ) ),
			'no city'    => array( array_merge( self::BOULDER, array( 'city' => '' ) ) ),
		);
	}

	/**
	 * @testdox Without WooCommerce's callback, a chosen pickup location is taxed at the store, not at the customer's address.
	 */
	public function test_removed_woocommerce_callback_uses_the_store_address() {
		$this->choose( 'pickup_location:0' );
		list( $function, $priority ) = $this->get_blocks_callback();
		remove_filter( self::TAXABLE_ADDRESS_HOOK, $function, $priority );

		try {
			$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), $this->filter_address( array( 'US', 'CO', '80202', 'Denver' ) ) );
			$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), WC()->customer->get_taxable_address() );
		} finally {
			add_filter( self::TAXABLE_ADDRESS_HOOK, $function, $priority );
		}
	}

	/**
	 * @testdox A chosen pickup location that is not listed for the cart changes nothing.
	 *
	 * Since WooCommerce 11.2.2 it does not count as chosen, so the customer's address stays.
	 * Before, it counts, and the store address is used.
	 */
	public function test_unlisted_pickup_location_is_handled_as_before() {
		$this->choose( 'pickup_location:0' );
		WC()->session->set( 'previous_shipping_methods', array( array( $this->zone_rate( 'flat_rate' ) ) ) );

		$expected = method_exists( ShippingUtil::class, 'filter_chosen_shipping_methods' ) ? array( 'US', 'CO', '80202', 'Denver' ) : array( 'US', 'CO', '80120', 'LITTLETON' );
		$this->assertSame( $expected, $this->filter_address( array( 'US', 'CO', '80202', 'Denver' ) ) );
	}

	/**
	 * @testdox An unlisted pickup location before a listed local pickup does not decide the address.
	 */
	public function test_unlisted_pickup_location_before_local_pickup_uses_the_store_address() {
		if ( ! method_exists( ShippingUtil::class, 'filter_chosen_shipping_methods' ) ) {
			$this->markTestSkipped( 'WooCommerce ignores unlisted methods since 11.2.2.' );
		}
		$this->split_into_two_packages();
		$this->choose( 'pickup_location:0', $this->zone_rate( 'local_pickup' ) );
		$listed    = WC()->session->get( 'previous_shipping_methods' );
		$listed[0] = array( $this->zone_rate( 'flat_rate' ) );
		WC()->session->set( 'previous_shipping_methods', $listed );

		$this->assertSame( array( 'US', 'CO', '80120', 'LITTLETON' ), $this->filter_address( array( 'US', 'CO', '80301', 'Boulder' ) ) );
	}

	/**
	 * @testdox Classic local pickup is taxed at the store, with its street.
	 */
	public function test_classic_local_pickup_is_taxed_at_the_store() {
		$this->choose( $this->zone_rate( 'local_pickup' ) );

		$this->assertSame( array( '1 Store St', 'LITTLETON', '80120' ), $this->asked_at() );
		$this->assertEqualsWithDelta( 1.60, (float) WC()->cart->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox Classic local pickup is taxed at the store when its number matches a pickup location's.
	 *
	 * WooCommerce 11.2.0 moves local_pickup:N to pickup location N, which drops the street.
	 */
	public function test_classic_local_pickup_with_the_number_of_a_location_is_taxed_at_the_store() {
		$this->set_location( self::BOULDER, $this->instances['local_pickup'] );
		$this->choose( $this->zone_rate( 'local_pickup' ) );

		$this->assertSame( array( 'LITTLETON', '80120' ), array_slice( $this->asked_at(), 1 ) );
		$this->assertEqualsWithDelta( 1.60, (float) WC()->cart->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox A delivery is taxed at the customer's address.
	 */
	public function test_delivery_is_taxed_at_the_customer() {
		WC()->cart->calculate_totals();
		WC()->session->set( 'chosen_shipping_methods', array( $this->zone_rate( 'flat_rate' ) ) );
		WC()->cart->calculate_totals();
		$this->assertSame( array( $this->zone_rate( 'flat_rate' ) ), WC()->session->get( 'chosen_shipping_methods' ), 'WooCommerce kept the chosen rate' );

		$this->assertSame( array( '9 Main St', 'DENVER', '80202' ), $this->asked_at() );
	}

	/**
	 * @testdox With base tax for local pickup turned off, a pickup is taxed at the customer's address.
	 */
	public function test_base_tax_filter_off_is_taxed_at_the_customer() {
		add_filter( 'woocommerce_apply_base_tax_for_local_pickup', '__return_false' );

		WC()->cart->calculate_totals();
		WC()->session->set( 'chosen_shipping_methods', array( 'pickup_location:0' ) );
		WC()->cart->calculate_totals();
		$this->assertSame( array( 'pickup_location:0' ), WC()->session->get( 'chosen_shipping_methods' ), 'WooCommerce kept the chosen rate' );

		foreach ( $this->requests as $body ) {
			$this->assertSame( '80202', $body['to_zip'] );
		}
		$this->assertNotEmpty( $this->requests );
	}

	/**
	 * @testdox A pickup location in another state is not looked up.
	 */
	public function test_pickup_location_in_another_state_is_not_looked_up() {
		$this->set_location(
			array(
				'address_1' => '1 Main St',
				'city'      => 'Goodland',
				'state'     => 'KS',
				'postcode'  => '67735',
				'country'   => 'US',
			)
		);
		$this->choose( 'pickup_location:0' );

		$this->assertCount( 0, $this->requests );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_total_tax(), 0.001 );
	}

	// -------------------------------------------------------------------------
	// The store street.
	// -------------------------------------------------------------------------

	/**
	 * @testdox For a pickup location in the store's own town, checkout asks at the store's street, as Recalculate does.
	 */
	public function test_location_in_the_store_town_sends_the_store_street() {
		$this->set_location(
			array(
				'address_1' => '1 Store St',
				'city'      => 'Littleton',
				'state'     => 'CO',
				'postcode'  => '80120',
				'country'   => 'US',
			)
		);
		$this->choose( 'pickup_location:0' );

		$this->assertSame( array( '1 Store St', 'LITTLETON', '80120' ), $this->asked_at() );
		$order          = $this->store_api_order();
		$this->requests = array();
		$this->clear_rates();
		$this->admin_recalculate( $order );
		$this->assertSame( array( '1 Store St', 'LITTLETON', '80120' ), $this->asked_at(), 'Recalculate' );
	}

	/**
	 * @testdox For a pickup location without a ZIP, or with the store's city in capitals, checkout asks at the same address as Recalculate.
	 *
	 * @dataProvider provide_locations_like_the_store
	 *
	 * @param array  $address Address saved for the location.
	 * @param string $street  Street both ask at.
	 */
	public function test_location_like_the_store_is_asked_about_as_on_recalculate( array $address, $street ) {
		$this->set_location( array_merge( self::BOULDER, $address ) );
		$this->choose( 'pickup_location:0' );

		$this->assertSame( array( $street, 'LITTLETON', '80120' ), $this->asked_at(), 'Checkout' );
		$order          = $this->store_api_order();
		$this->requests = array();
		$this->clear_rates();
		$this->admin_recalculate( $order );
		$this->assertSame( array( $street, 'LITTLETON', '80120' ), $this->asked_at(), 'Recalculate' );
	}

	/**
	 * Pickup locations that are looked up at the store's ZIP and city.
	 *
	 * @return array[]
	 */
	public static function provide_locations_like_the_store() {
		return array(
			'no ZIP'           => array( array( 'postcode' => '' ), '1 Store St' ),
			'city in capitals' => array(
				array(
					'city'     => 'LITTLETON',
					'postcode' => '80120',
				),
				'',
			),
		);
	}

	/**
	 * @testdox A street another callback adds to a pickup location in the store's town is kept.
	 */
	public function test_street_from_another_callback_is_kept() {
		$this->set_location(
			array(
				'address_1' => '2 Dock Rd',
				'city'      => 'Littleton',
				'state'     => 'CO',
				'postcode'  => '80120',
				'country'   => 'US',
			)
		);
		add_filter(
			self::TAXABLE_ADDRESS_HOOK,
			static function ( $address ) {
				$address[4] = '2 Dock Rd';

				return $address;
			},
			20
		);
		$this->choose( 'pickup_location:0' );

		$this->assertSame( array( '2 Dock Rd', 'LITTLETON', '80120' ), $this->asked_at() );
	}

	/**
	 * @testdox A customer in the store's own town keeps their own street for a delivery.
	 *
	 * @dataProvider provide_customer_address_types
	 *
	 * @param string $type Address the tax is based on.
	 */
	public function test_customer_in_the_store_town_keeps_their_street( $type ) {
		update_option( 'woocommerce_tax_based_on', $type );
		WC()->customer->set_billing_location( 'US', 'CO', '80120', 'Littleton' );
		WC()->customer->set_shipping_location( 'US', 'CO', '80120', 'Littleton' );
		WC()->customer->set_billing_address_1( '9 Main St' );
		WC()->customer->set_shipping_address_1( '9 Main St' );
		WC()->cart->calculate_totals();
		WC()->session->set( 'chosen_shipping_methods', array( $this->zone_rate( 'flat_rate' ) ) );
		WC()->cart->calculate_totals();
		$this->assertSame( array( $this->zone_rate( 'flat_rate' ) ), WC()->session->get( 'chosen_shipping_methods' ), 'WooCommerce kept the chosen rate' );

		$this->assertSame( array( '9 Main St', 'LITTLETON', '80120' ), $this->asked_at() );
	}

	/**
	 * Address types of a customer.
	 *
	 * @return array[]
	 */
	public static function provide_customer_address_types() {
		return array(
			'shipping' => array( 'shipping' ),
			'billing'  => array( 'billing' ),
		);
	}
}
