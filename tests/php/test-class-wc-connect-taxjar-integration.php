<?php
/**
 * Tests for WC_Connect_TaxJar_Integration
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Integration
 *
 * Tests for the TaxJar integration class.
 */
class WP_Test_WC_Connect_TaxJar_Integration extends WC_Unit_Test_Case {

	/**
	 * TaxJar integration instance.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * Test product.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * Closure registered on `taxjar_store_settings` by the local-pickup helper.
	 *
	 * @var Closure|null
	 */
	private $store_settings_filter;

	/**
	 * Error messages logged during the last `capture_taxjar_request_json()` run.
	 *
	 * @var string[]
	 */
	private $captured_taxjar_errors = array();

	/**
	 * WC()->session before ensure_wc_session() ran, put back in tear_down(). False when untouched.
	 *
	 * @var WC_Session|null|false
	 */
	private $saved_wc_session = false;

	/**
	 * Load required classes before running tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-custom-surcharge.php';
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		// Create mock dependencies.
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();

		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		$this->integration = new WC_Connect_TaxJar_Integration(
			$api_client,
			$logger,
			'https://example.com',
			$tracks
		);
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		// Remove any filters added during tests.
		remove_all_filters( 'woocommerce_tax_line_item_location' );
		remove_all_filters( 'woocommerce_services_override_tax_rate' );
		remove_all_filters( 'woocommerce_product_is_taxable' );
		remove_all_filters( 'woocommerce_product_get_price' );

		delete_option( 'woocommerce_calc_taxes' );

		// Clean up products.
		if ( $this->product ) {
			WC_Helper_Product::delete_product( $this->product->get_id() );
			$this->product = null;
		}

		// Clear cart.
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		if ( false !== $this->saved_wc_session ) {
			Automattic\WCServices\StoreNotices\StoreNoticesNotifier::clear_notices();
			WC()->session           = $this->saved_wc_session;
			$this->saved_wc_session = false;
		}

		wc_get_container()->reset_replacement( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class );

		parent::tear_down();
	}

	/**
	 * Test that the preserve_order_taxes_on_recalculation hook is registered after init().
	 */
	public function test_preserve_order_taxes_hook_registered_after_init() {
		// Arrange: enable automated taxes option so init() does not bail early.
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Act.
		$this->integration->init();

		// Assert.
		$this->assertNotFalse(
			has_action( 'woocommerce_order_before_calculate_taxes', array( $this->integration, 'preserve_order_taxes_on_recalculation' ) ),
			'Hook woocommerce_order_before_calculate_taxes should be registered'
		);

		// Clean up.
		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		delete_option( WC_Connect_TaxJar_Integration::OPTION_NAME );
		delete_option( 'woocommerce_calc_taxes' );
	}

	/**
	 * Test that init() wires up the store address verifier and its admin notice (WOOTAX-392).
	 *
	 * Their instantiation sits behind a class_exists() guard against requests served mid-update,
	 * so this pins that the guard resolves true in a complete install and the feature stays wired.
	 */
	public function test_store_address_verifier_registered_after_init() {
		// Arrange: enable automated taxes option so init() does not bail early.
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Act.
		$this->integration->init();

		// Assert.
		$this->assertTrue(
			$this->hook_has_callback_on( Automattic\WCServices\Tax\StoreAddressVerifier::CRON_HOOK, Automattic\WCServices\Tax\StoreAddressVerifier::class ),
			'init() should register the store address verifier cron hook'
		);
		$this->assertTrue(
			$this->hook_has_callback_on( 'admin_notices', Automattic\WCServices\Tax\StoreAddressNotice::class ),
			'init() should register the store address notice renderer'
		);

		// Clean up.
		remove_all_actions( Automattic\WCServices\Tax\StoreAddressVerifier::CRON_HOOK );
		remove_all_actions( 'admin_notices' );
		delete_option( WC_Connect_TaxJar_Integration::OPTION_NAME );
		delete_option( 'woocommerce_calc_taxes' );
	}

	/**
	 * Test that init() wires up the tax area callbacks, and that a US rate table read still works (WOOTAX-520).
	 *
	 * They sit behind a class_exists() guard against requests served mid-update, like the
	 * store address verifier above, so this pins that the guard resolves true in a complete
	 * install: the callback that keeps a tax area set's rows off other addresses must stay
	 * hooked also with the filter off.
	 */
	public function test_tax_area_callbacks_registered_after_init() {
		// Arrange: enable automated taxes option so init() does not bail early. The tax area filter stays off.
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Act.
		$this->integration->init();
		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'CO',
				'postcode'  => '81323',
				'city'      => 'Dolores',
				'tax_class' => '',
			)
		);

		// Assert.
		$this->assertSame(
			10,
			has_filter( 'woocommerce_find_rates', array( $this->integration, 'add_tax_area_rates' ) ),
			'init() should hook the tax area rate table callback, also with the filter off'
		);
		$this->assertSame(
			10,
			has_filter( 'woocommerce_debug_tools', array( $this->integration, 'add_tax_area_tools' ) ),
			'init() should hook the tax area merge tools'
		);
		$this->assertSame( array(), $rates, 'a US address with no saved rates should match none' );

		// Clean up.
		remove_filter( 'woocommerce_find_rates', array( $this->integration, 'add_tax_area_rates' ), 10 );
		remove_filter( 'woocommerce_debug_tools', array( $this->integration, 'add_tax_area_tools' ) );
	}

	/**
	 * Test that the filter alone decides whether rates are saved by tax area in a complete install (WOOTAX-520).
	 *
	 * The check also needs the tax area classes, against requests served mid-update; that
	 * guard must not turn a store's opt-in off when the classes load.
	 */
	public function test_saving_rates_by_tax_area_follows_the_filter_when_its_classes_load() {
		$method = new ReflectionMethod( WC_Connect_TaxJar_Integration::class, 'is_saving_rates_by_tax_area' );
		$method->setAccessible( true );

		$this->assertFalse( $method->invoke( $this->integration ), 'off by default' );

		add_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );
		$on = $method->invoke( $this->integration );
		remove_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );

		$this->assertTrue( $on, 'on when the filter returns true and the classes load' );
	}

	/**
	 * init() no longer hooks the deprecated override_woocommerce_tax_rates() on
	 * woocommerce_calc_tax, while it still registers the tax hooks next to it.
	 */
	public function test_init_does_not_hook_deprecated_calc_tax_override() {
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$this->integration->init();

		// init() got as far as the tax calculation hooks.
		$this->assertSame( 10, has_filter( 'woocommerce_matched_rates', array( $this->integration, 'allow_street_address_for_matched_rates' ) ) );
		$this->assertSame( 10, has_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this->integration, 'override_cart_item_tax_rates' ) ) );
		$this->assertFalse( has_filter( 'woocommerce_calc_tax', array( $this->integration, 'override_woocommerce_tax_rates' ) ) );

		remove_all_filters( 'woocommerce_matched_rates' );
		remove_all_filters( 'woocommerce_cart_totals_get_item_tax_rates' );
		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		delete_option( WC_Connect_TaxJar_Integration::OPTION_NAME );
	}

	/**
	 * Calling the deprecated override_woocommerce_tax_rates() raises a deprecation notice
	 * and returns the taxes it was given, even when the old per-line match would apply.
	 */
	public function test_deprecated_calc_tax_override_returns_its_input() {
		$this->setExpectedDeprecated( 'WC_Connect_TaxJar_Integration::override_woocommerce_tax_rates' );

		// The one-id-per-line shape the old body matched on, with a line answer that
		// differs from the calculated tax, so any override would show.
		$set = function ( $name, $value ) {
			$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', $name );
			$property->setAccessible( true );
			$property->setValue( $this->integration, $value );
		};
		$set( 'response_rate_ids', array( 'line-0' => 7 ) );
		$set(
			'response_line_items',
			array(
				'line-0' => (object) array(
					'line_total'      => 10,
					'tax_collectable' => 9.99,
				),
			)
		);

		$taxes = array( 7 => wc_add_number_precision( 0.825 ) );
		$rates = array(
			7 => array(
				'rate'     => 8.25,
				'label'    => 'Tax',
				'shipping' => 'yes',
				'compound' => 'no',
			),
		);

		$this->assertSame( $taxes, $this->integration->override_woocommerce_tax_rates( $taxes, wc_add_number_precision( 10 ), $rates ) );
	}

	/**
	 * Whether any callback registered on a hook is a method of an instance of the given class.
	 *
	 * @param string $hook_name  Hook to inspect.
	 * @param string $class_name Expected receiver class of a registered callback.
	 * @return bool
	 */
	private function hook_has_callback_on( $hook_name, $class_name ) {
		if ( empty( $GLOBALS['wp_filter'][ $hook_name ] ) ) {
			return false;
		}
		foreach ( $GLOBALS['wp_filter'][ $hook_name ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof $class_name ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Helper to invoke protected methods via reflection.
	 *
	 * @param string $method_name Method name.
	 * @param array  $args        Method arguments.
	 * @return mixed Method result.
	 */
	private function invoke_protected_method( $method_name, $args = array() ) {
		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', $method_name );
		$reflection->setAccessible( true );
		return $reflection->invokeArgs( $this->integration, $args );
	}

	/**
	 * Helper to set private properties via reflection.
	 *
	 * @param string $property_name Property name.
	 * @param mixed  $value         Value to set.
	 */
	private function set_private_property( $property_name, $value ) {
		$reflection = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', $property_name );
		$reflection->setAccessible( true );
		$reflection->setValue( $this->integration, $value );
	}

	/**
	 * Helper to read private properties via reflection.
	 *
	 * @param string $property_name Property name.
	 * @return mixed Property value.
	 */
	private function get_private_property( $property_name ) {
		$reflection = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', $property_name );
		$reflection->setAccessible( true );
		return $reflection->getValue( $this->integration );
	}

	/**
	 * Test that get_line_items includes tax_location key with default value.
	 */
	public function test_get_line_items_includes_tax_location_with_default() {
		// Create a simple product.
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		// Add to cart.
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert we have line items.
		$this->assertNotEmpty( $line_items );
		$this->assertCount( 1, $line_items );

		// Line items are keyed by cart item key, so take the first value.
		$first_item = reset( $line_items );

		// Assert tax_location key exists.
		$this->assertArrayHasKey( 'tax_location', $first_item );

		// Default should be 'shipping' (the WooCommerce default).
		$this->assertEquals( 'shipping', $first_item['tax_location'] );
	}

	/**
	 * Test that get_line_items respects woocommerce_tax_based_on option.
	 */
	public function test_get_line_items_respects_tax_based_on_option() {
		// Set tax based on billing address.
		update_option( 'woocommerce_tax_based_on', 'billing' );

		// Create a simple product.
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		// Add to cart.
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert tax_location uses billing.
		$first_item = reset( $line_items );
		$this->assertEquals( 'billing', $first_item['tax_location'] );

		// Clean up option.
		delete_option( 'woocommerce_tax_based_on' );
	}

	/**
	 * Test that woocommerce_tax_line_item_location filter can override location.
	 */
	public function test_get_line_items_filter_can_override_location() {
		// Create a simple product.
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		// Add filter to return 'base' for all products.
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) {
				return 'base';
			},
			10,
			2
		);

		// Add to cart.
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert filter overrode the location.
		$first_item = reset( $line_items );
		$this->assertEquals( 'base', $first_item['tax_location'] );
	}

	/**
	 * Test that filter receives correct product object.
	 */
	public function test_get_line_items_filter_receives_product() {
		// Create a simple product.
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		$received_product  = null;
		$received_location = null;

		// Add filter to capture parameters.
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) use ( &$received_product, &$received_location ) {
				$received_location = $location;
				$received_product  = $product;
				return $location;
			},
			10,
			2
		);

		// Add to cart.
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// Get line items.
		$this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert filter received correct parameters.
		$this->assertNotNull( $received_product );
		$this->assertInstanceOf( 'WC_Product', $received_product );
		$this->assertEquals( $this->product->get_id(), $received_product->get_id() );
		$this->assertEquals( 'shipping', $received_location );
	}

	/**
	 * Test filter can return different locations for different products.
	 */
	public function test_get_line_items_filter_per_product_location() {
		// Create two products.
		$product_a = WC_Helper_Product::create_simple_product();
		$product_a->save();

		$product_b = WC_Helper_Product::create_simple_product();
		$product_b->save();

		$product_a_id = $product_a->get_id();

		// Add filter to return 'base' only for product A.
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) use ( $product_a_id ) {
				if ( $product && $product->get_id() === $product_a_id ) {
					return 'base';
				}
				return $location;
			},
			10,
			2
		);

		// Add both to cart.
		WC()->cart->add_to_cart( $product_a->get_id(), 1 );
		WC()->cart->add_to_cart( $product_b->get_id(), 1 );

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert we have 2 line items.
		$this->assertCount( 2, $line_items );

		// Find items by product ID (they're in format "product_id-fingerprint-occurrence").
		$item_a = null;
		$item_b = null;
		foreach ( $line_items as $item ) {
			if ( strpos( $item['id'], $product_a->get_id() . '-' ) === 0 ) {
				$item_a = $item;
			} elseif ( strpos( $item['id'], $product_b->get_id() . '-' ) === 0 ) {
				$item_b = $item;
			}
		}

		// Assert different locations.
		$this->assertNotNull( $item_a );
		$this->assertNotNull( $item_b );
		$this->assertEquals( 'base', $item_a['tax_location'] );
		$this->assertEquals( 'shipping', $item_b['tax_location'] );

		// Clean up.
		WC_Helper_Product::delete_product( $product_a->get_id() );
		WC_Helper_Product::delete_product( $product_b->get_id() );
	}

	/**
	 * Test that get_backend_line_items includes tax_location key.
	 */
	public function test_get_backend_line_items_includes_tax_location() {
		// Create an order with a product.
		$order = WC_Helper_Order::create_order();
		$order->save();

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		// Assert we have line items.
		$this->assertNotEmpty( $line_items );

		// Assert tax_location key exists on all items.
		foreach ( $line_items as $item ) {
			$this->assertArrayHasKey( 'tax_location', $item );
		}
	}

	/**
	 * Test that get_backend_line_items filter can override location.
	 */
	public function test_get_backend_line_items_filter_can_override_location() {
		// Create an order.
		$order = WC_Helper_Order::create_order();
		$order->save();

		// Add filter to return 'base'.
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) {
				return 'base';
			},
			10,
			2
		);

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		// Assert all items have 'base' location.
		foreach ( $line_items as $item ) {
			$this->assertEquals( 'base', $item['tax_location'] );
		}
	}

	/**
	 * Test that filter receives product object in backend context.
	 */
	public function test_get_backend_line_items_filter_receives_product() {
		// Create an order.
		$order = WC_Helper_Order::create_order();
		$order->save();

		$received_product = null;

		// Add filter to capture product.
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) use ( &$received_product ) {
				$received_product = $product;
				return $location;
			},
			10,
			2
		);

		// Get line items.
		$this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		// Assert filter received a product.
		$this->assertNotNull( $received_product );
		$this->assertInstanceOf( 'WC_Product', $received_product );
	}

	/**
	 * Test that line items contain all expected keys.
	 */
	public function test_get_line_items_structure() {
		// Create a simple product.
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		// Add to cart.
		WC()->cart->add_to_cart( $this->product->get_id(), 2 );

		// Get line items.
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		// Assert structure.
		$this->assertCount( 1, $line_items );

		$item = reset( $line_items );
		$this->assertArrayHasKey( 'id', $item );
		$this->assertArrayHasKey( 'quantity', $item );
		$this->assertArrayHasKey( 'product_tax_code', $item );
		$this->assertArrayHasKey( 'unit_price', $item );
		$this->assertArrayHasKey( 'discount', $item );
		$this->assertArrayHasKey( 'tax_location', $item );

		// Assert quantity.
		$this->assertEquals( 2, $item['quantity'] );
	}

	/**
	 * Test that a line emptied by a pricing filter after being added to the cart is skipped.
	 */
	public function test_get_line_items_skips_line_with_non_numeric_price() {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		WC()->cart->add_to_cart( $this->product->get_id(), 2 );

		add_filter( 'woocommerce_product_get_price', '__return_empty_string' );
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		remove_filter( 'woocommerce_product_get_price', '__return_empty_string' );

		$this->assertSame( array(), $line_items );
	}

	/**
	 * Test that a '-' price is skipped, being truthy and non-empty where '' is neither.
	 */
	public function test_get_line_items_skips_line_with_dash_price() {
		$this->assertSame( '-', wc_format_decimal( '-' ) );

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		WC()->cart->add_to_cart( $this->product->get_id(), 2 );

		$dash_price = function () {
			return '-';
		};

		add_filter( 'woocommerce_product_get_price', $dash_price );
		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		remove_filter( 'woocommerce_product_get_price', $dash_price );

		$this->assertSame( array(), $line_items );
	}

	/**
	 * Test that a zero price still reaches TaxJar, being falsy but numeric.
	 */
	public function test_get_line_items_keeps_line_priced_zero() {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 0 );
		$this->product->set_price( 0 );
		$this->product->save();

		WC()->cart->add_to_cart( $this->product->get_id(), 2 );

		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		$this->assertCount( 1, $line_items );
		$this->assertSame( '0', reset( $line_items )['unit_price'] );
	}

	// -------------------------------------------------------------------------
	// group_items_by_location() tests
	// -------------------------------------------------------------------------

	/**
	 * Test grouping items by tax_location key.
	 */
	public function test_group_items_by_location_groups_by_tax_location() {
		$line_items = array(
			array(
				'id'           => 'item-1',
				'tax_location' => 'shipping',
			),
			array(
				'id'           => 'item-2',
				'tax_location' => 'base',
			),
			array(
				'id'           => 'item-3',
				'tax_location' => 'shipping',
			),
		);

		$groups = $this->invoke_protected_method( 'group_items_by_location', array( $line_items, false ) );

		$this->assertCount( 2, $groups );
		$this->assertArrayHasKey( 'shipping', $groups );
		$this->assertArrayHasKey( 'base', $groups );
		$this->assertCount( 2, $groups['shipping'] );
		$this->assertCount( 1, $groups['base'] );
		$this->assertEquals( 'item-2', $groups['base'][0]['id'] );
	}

	/**
	 * Test local pickup forces all items to base.
	 */
	public function test_group_items_by_location_local_pickup_forces_base() {
		$line_items = array(
			array(
				'id'           => 'item-1',
				'tax_location' => 'shipping',
			),
			array(
				'id'           => 'item-2',
				'tax_location' => 'billing',
			),
		);

		$groups = $this->invoke_protected_method( 'group_items_by_location', array( $line_items, true ) );

		$this->assertCount( 1, $groups );
		$this->assertArrayHasKey( 'base', $groups );
		$this->assertCount( 2, $groups['base'] );
	}

	/**
	 * Test missing tax_location uses woocommerce_tax_based_on default.
	 */
	public function test_group_items_by_location_uses_default_when_missing() {
		update_option( 'woocommerce_tax_based_on', 'billing' );

		$line_items = array(
			array( 'id' => 'item-1' ), // No tax_location key.
		);

		$groups = $this->invoke_protected_method( 'group_items_by_location', array( $line_items, false ) );

		$this->assertArrayHasKey( 'billing', $groups );
		$this->assertCount( 1, $groups['billing'] );

		delete_option( 'woocommerce_tax_based_on' );
	}

	/**
	 * Test empty input returns empty groups.
	 */
	public function test_group_items_by_location_empty_input() {
		$groups = $this->invoke_protected_method( 'group_items_by_location', array( array(), false ) );

		$this->assertIsArray( $groups );
		$this->assertEmpty( $groups );
	}

	// -------------------------------------------------------------------------
	// get_taxable_address() tests
	// -------------------------------------------------------------------------

	/**
	 * Test that location_type 'base' returns store address.
	 */
	public function test_get_taxable_address_base_returns_store_address() {
		$store_country = WC()->countries->get_base_country();
		$store_state   = WC()->countries->get_base_state();

		$address = $this->invoke_protected_method( 'get_taxable_address', array( 'base' ) );

		$this->assertIsArray( $address );
		$this->assertEquals( $store_country, $address[0] );
		$this->assertEquals( $store_state, $address[1] );
	}

	/**
	 * A `taxjar_store_settings` callback returning a non-array must not fatal.
	 *
	 * The filter is public and unguarded. Before `get_store_settings()` enforced its own
	 * documented `@return array`, a callback returning null / false / a string reached
	 * `Address::from_store_settings( array $settings )` and raised an uncaught TypeError
	 * on every cart and checkout render resolving a base address. The unfiltered store
	 * address is used instead.
	 *
	 * @dataProvider provider_non_array_store_settings
	 *
	 * @param mixed $returned Value the filter callback returns.
	 */
	public function test_get_taxable_address_survives_non_array_store_settings( $returned ) {
		$callback = static function () use ( $returned ) {
			return $returned;
		};
		add_filter( 'taxjar_store_settings', $callback );

		$store_country = WC()->countries->get_base_country();
		$store_state   = WC()->countries->get_base_state();

		try {
			$address = $this->invoke_protected_method( 'get_taxable_address', array( 'base' ) );
		} finally {
			remove_filter( 'taxjar_store_settings', $callback );
		}

		$this->assertIsArray( $address );
		$this->assertEquals( $store_country, $address[0] );
		$this->assertEquals( $store_state, $address[1] );
	}

	/**
	 * Non-array return values a `taxjar_store_settings` callback might produce.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provider_non_array_store_settings() {
		return array(
			'null'   => array( null ),
			'false'  => array( false ),
			'string' => array( 'not-an-address' ),
			'object' => array( new stdClass() ),
		);
	}

	/**
	 * A `taxjar_store_settings` callback returning a partial array must not drop keys.
	 *
	 * Callers index the result directly, so a missing key used to raise undefined
	 * key warnings and feed null into strtoupper(). Missing keys are backfilled
	 * from the unfiltered store settings; keys the callback did set still win.
	 */
	public function test_get_store_settings_backfills_partial_array() {
		$callback = static function () {
			return array( 'postcode' => '90210' );
		};
		add_filter( 'taxjar_store_settings', $callback );

		try {
			$settings = $this->integration->get_store_settings();
		} finally {
			remove_filter( 'taxjar_store_settings', $callback );
		}

		$this->assertSame( '90210', $settings['postcode'] );

		foreach ( array( 'street', 'city', 'state', 'country' ) as $key ) {
			$this->assertArrayHasKey( $key, $settings );
		}

		$this->assertSame( WC()->countries->get_base_country(), $settings['country'] );
		$this->assertSame( WC()->countries->get_base_city(), $settings['city'] );
	}

	/**
	 * Test that location_type 'shipping' returns customer shipping address.
	 */
	public function test_get_taxable_address_shipping_returns_customer_address() {
		WC()->customer->set_shipping_country( 'US' );
		WC()->customer->set_shipping_state( 'NY' );
		WC()->customer->set_shipping_postcode( '10001' );

		$address = $this->invoke_protected_method( 'get_taxable_address', array( 'shipping' ) );

		$this->assertEquals( 'US', $address[0] );
		$this->assertEquals( 'NY', $address[1] );
		$this->assertEquals( '10001', $address[2] );
	}

	/**
	 * Test that location_type 'billing' returns customer billing address.
	 */
	public function test_get_taxable_address_billing_returns_billing_address() {
		WC()->customer->set_billing_country( 'US' );
		WC()->customer->set_billing_state( 'TX' );
		WC()->customer->set_billing_postcode( '73301' );

		$address = $this->invoke_protected_method( 'get_taxable_address', array( 'billing' ) );

		$this->assertEquals( 'US', $address[0] );
		$this->assertEquals( 'TX', $address[1] );
		$this->assertEquals( '73301', $address[2] );
	}

	/**
	 * Test that null location_type uses woocommerce_tax_based_on option (backward compat).
	 */
	public function test_get_taxable_address_null_uses_option() {
		update_option( 'woocommerce_tax_based_on', 'base' );

		$store_country = WC()->countries->get_base_country();

		$address = $this->invoke_protected_method( 'get_taxable_address', array( null ) );

		$this->assertEquals( $store_country, $address[0] );

		delete_option( 'woocommerce_tax_based_on' );
	}

	/**
	 * Test get_taxable_address returns early with empty array when WC()->customer is null.
	 */
	public function test_get_taxable_address_returns_empty_when_customer_is_null() {
		$original_customer = WC()->customer;
		WC()->customer     = null;

		$address = $this->invoke_protected_method( 'get_taxable_address', array( 'shipping' ) );

		$this->assertEquals( array( '', '', '', '', '' ), $address );

		WC()->customer = $original_customer;
	}

	/**
	 * Test get_taxable_address returns early for billing type when WC()->customer is null.
	 */
	public function test_get_taxable_address_billing_returns_empty_when_customer_is_null() {
		$original_customer = WC()->customer;
		WC()->customer     = null;

		$address = $this->invoke_protected_method( 'get_taxable_address', array( 'billing' ) );

		$this->assertEquals( array( '', '', '', '', '' ), $address );

		WC()->customer = $original_customer;
	}

	/**
	 * Test get_taxable_address base type still works when WC()->customer is null.
	 */
	public function test_get_taxable_address_base_works_when_customer_is_null() {
		$original_customer = WC()->customer;
		WC()->customer     = null;

		$store_country = WC()->countries->get_base_country();
		$address       = $this->invoke_protected_method( 'get_taxable_address', array( 'base' ) );

		$this->assertEquals( $store_country, $address[0] );

		WC()->customer = $original_customer;
	}

	/**
	 * Fire get_taxable_address() with a callback on `woocommerce_customer_taxable_address`
	 * that requires two arguments, as WooCommerce 11.4's BaseLocationTaxEstimate does.
	 *
	 * @param string $location_type Location type passed to get_taxable_address().
	 * @return array{address: array, calls: array<int, array{0: mixed, 1: mixed}>}
	 */
	private function get_taxable_address_with_two_argument_callback( $location_type ) {
		$calls    = array();
		$callback = static function ( $taxable_address, $customer ) use ( &$calls ) {
			$calls[] = array( $taxable_address, $customer );
			return $taxable_address;
		};
		add_filter( 'woocommerce_customer_taxable_address', $callback, 10, 2 );

		try {
			$address = $this->invoke_protected_method( 'get_taxable_address', array( $location_type ) );
		} finally {
			remove_filter( 'woocommerce_customer_taxable_address', $callback, 10 );
		}

		return array(
			'address' => $address,
			'calls'   => $calls,
		);
	}

	/**
	 * Location types get_taxable_address() resolves from the customer or the store.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_taxable_address_location_types() {
		return array(
			'shipping' => array( 'shipping' ),
			'billing'  => array( 'billing' ),
			'base'     => array( 'base' ),
		);
	}

	/**
	 * @testdox Should pass the customer as the 2nd argument of woocommerce_customer_taxable_address, as WooCommerce core does.
	 *
	 * WooCommerce 11.4 adds a callback that requires two arguments. Applying the filter
	 * with one argument threw an ArgumentCountError on the cart and the shortcode checkout.
	 *
	 * @dataProvider provider_taxable_address_location_types
	 *
	 * @param string $location_type Location type passed to get_taxable_address().
	 */
	public function test_get_taxable_address_passes_customer_to_filter( $location_type ) {
		WC()->customer->set_shipping_country( 'US' );
		WC()->customer->set_shipping_state( 'NY' );
		WC()->customer->set_shipping_postcode( '10001' );

		$result = $this->get_taxable_address_with_two_argument_callback( $location_type );

		$this->assertCount( 1, $result['calls'], 'The filter should run once.' );
		$this->assertSame( WC()->customer, $result['calls'][0][1], 'The 2nd argument should be WC()->customer.' );
		$this->assertSame( $result['calls'][0][0], $result['address'], 'The filtered tuple should be returned.' );
	}

	/**
	 * @testdox Should pass a WC_Customer, not null, to woocommerce_customer_taxable_address for the base address when WC()->customer is null.
	 *
	 * Core only fires the filter from WC_Customer::get_taxable_address(), so callbacks may
	 * rely on a customer object. A request with no customer (admin, REST, cron) gets an
	 * empty guest customer.
	 */
	public function test_get_taxable_address_base_passes_guest_customer_to_filter_when_customer_is_null() {
		$original_customer = WC()->customer;
		WC()->customer     = null;

		try {
			$result = $this->get_taxable_address_with_two_argument_callback( 'base' );
		} finally {
			WC()->customer = $original_customer;
		}

		$this->assertCount( 1, $result['calls'], 'The filter should still run for the base address.' );
		$this->assertInstanceOf( WC_Customer::class, $result['calls'][0][1] );
		$this->assertSame( 0, $result['calls'][0][1]->get_id(), 'The stand-in customer should be a guest.' );
		$this->assertSame( WC()->countries->get_base_country(), $result['address'][0] );
	}

	// -------------------------------------------------------------------------
	// aggregate_tax_totals() tests
	// -------------------------------------------------------------------------

	/**
	 * Test aggregation combines entries with same label.
	 */
	public function test_aggregate_tax_totals_combines_same_labels() {
		$tax_a         = new stdClass();
		$tax_a->label  = 'County Tax';
		$tax_a->amount = 0.25;

		$tax_b         = new stdClass();
		$tax_b->label  = 'County Tax';
		$tax_b->amount = 0.12;

		$tax_c         = new stdClass();
		$tax_c->label  = 'State Tax';
		$tax_c->amount = 1.50;

		$tax_totals = array(
			'US-CA-1' => $tax_a,
			'US-NY-1' => $tax_b,
			'US-CA-2' => $tax_c,
		);

		$result = $this->integration->aggregate_tax_totals( $tax_totals, WC()->cart );

		$this->assertCount( 2, $result );
		$this->assertArrayHasKey( 'County Tax', $result );
		$this->assertArrayHasKey( 'State Tax', $result );
		$this->assertEquals( 0.37, $result['County Tax']->amount );
		$this->assertEquals( 1.50, $result['State Tax']->amount );
	}

	/**
	 * Test aggregation returns input unchanged when count <= 1.
	 */
	public function test_aggregate_tax_totals_single_entry_unchanged() {
		$tax         = new stdClass();
		$tax->label  = 'Tax';
		$tax->amount = 1.00;

		$tax_totals = array( 'US-1' => $tax );

		$result = $this->integration->aggregate_tax_totals( $tax_totals, WC()->cart );

		$this->assertSame( $tax_totals, $result );
	}

	/**
	 * Test aggregation returns input unchanged when not an array.
	 */
	public function test_aggregate_tax_totals_non_array_unchanged() {
		$result = $this->integration->aggregate_tax_totals( null, WC()->cart );
		$this->assertNull( $result );
	}

	/**
	 * Test aggregation does not mutate original objects.
	 */
	public function test_aggregate_tax_totals_clones_objects() {
		$tax_a         = new stdClass();
		$tax_a->label  = 'Tax';
		$tax_a->amount = 1.00;

		$tax_b         = new stdClass();
		$tax_b->label  = 'Tax';
		$tax_b->amount = 2.00;

		$tax_totals = array(
			'A' => $tax_a,
			'B' => $tax_b,
		);

		$result = $this->integration->aggregate_tax_totals( $tax_totals, WC()->cart );

		// Original objects should not be modified.
		$this->assertEquals( 1.00, $tax_a->amount );
		$this->assertEquals( 2.00, $tax_b->amount );

		// Aggregated result should have combined amount.
		$this->assertEquals( 3.00, $result['Tax']->amount );
	}

	// -------------------------------------------------------------------------
	// override_cart_item_tax_rates() tests
	// -------------------------------------------------------------------------

	/**
	 * Test returns original rates when response_rate_ids is empty.
	 */
	public function test_override_cart_item_tax_rates_returns_original_when_no_response() {
		$original_rates = array( 1 => array( 'rate' => 8.5 ) );
		$item           = new stdClass();
		$item->product  = null;

		$result = $this->integration->override_cart_item_tax_rates( $original_rates, $item, WC()->cart );

		$this->assertSame( $original_rates, $result );
	}

	/**
	 * Test returns original rates when item has no product.
	 */
	public function test_override_cart_item_tax_rates_returns_original_when_no_product() {
		$this->set_private_property( 'response_rate_ids', array( '10-abc' => array( 1, 2 ) ) );

		$original_rates = array( 1 => array( 'rate' => 8.5 ) );
		$item           = new stdClass();

		$result = $this->integration->override_cart_item_tax_rates( $original_rates, $item, WC()->cart );

		$this->assertSame( $original_rates, $result );
	}

	/**
	 * Test returns original rates when no matching product in response_rate_ids.
	 */
	public function test_override_cart_item_tax_rates_returns_original_when_no_match() {
		$this->set_private_property( 'response_rate_ids', array( '999-abc' => array( 1, 2 ) ) );

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		$original_rates = array( 1 => array( 'rate' => 8.5 ) );
		$item           = new stdClass();
		$item->product  = $this->product;

		$result = $this->integration->override_cart_item_tax_rates( $original_rates, $item, WC()->cart );

		$this->assertSame( $original_rates, $result );
	}

	/**
	 * Test returns TaxJar rates when matching product found.
	 */
	public function test_override_cart_item_tax_rates_returns_taxjar_rates_when_matched() {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->save();

		// Insert a tax rate into the database.
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '8.5',
				'tax_rate_name'     => 'CA Tax',
				'tax_rate_shipping' => 'no',
				'tax_rate_compound' => 'no',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		$product_id = $this->product->get_id();
		$this->set_private_property( 'response_rate_ids', array( $product_id . '-abc123' => array( $rate_id ) ) );

		$original_rates = array();
		$item           = new stdClass();
		$item->product  = $this->product;

		$result = $this->integration->override_cart_item_tax_rates( $original_rates, $item, WC()->cart );

		$this->assertNotEmpty( $result );
		$this->assertArrayHasKey( $rate_id, $result );
		$this->assertEquals( 8.5, $result[ $rate_id ]['rate'] );
		$this->assertEquals( 'CA Tax', $result[ $rate_id ]['label'] );

		// Clean up.
		WC_Tax::_delete_tax_rate( $rate_id );
	}

	// -------------------------------------------------------------------------
	// override_order_item_taxes() tests
	// -------------------------------------------------------------------------

	/**
	 * Test no-op when response_rate_ids is empty (no TaxJar calc this request).
	 */
	public function test_override_order_item_taxes_noop_when_no_response() {
		$order = WC_Helper_Order::create_order();
		$items = $order->get_items();
		$item  = reset( $items );
		$orig  = $item->get_taxes();

		$this->integration->override_order_item_taxes( $item, array() );

		$this->assertSame( $orig, $item->get_taxes() );
		$order->delete( true );
	}

	/**
	 * Test no-op when item is not a WC_Order_Item_Product (e.g. fee or shipping).
	 */
	public function test_override_order_item_taxes_skips_non_product_items() {
		$this->set_private_property( 'response_rate_ids', array( '10-abc' => array( 1 ) ) );

		$fee = new WC_Order_Item_Fee();
		$fee->set_total( '5.00' );

		// Should not throw or modify.
		$this->integration->override_order_item_taxes( $fee, array() );

		$this->assertEmpty( $fee->get_taxes()['total'] );
	}

	/**
	 * Test no-op when the product is not found in response_rate_ids (cross-state item).
	 */
	public function test_override_order_item_taxes_skips_unmatched_product() {
		$this->set_private_property( 'response_rate_ids', array( '999-abc' => array( 1 ) ) );

		$order = WC_Helper_Order::create_order();
		$items = $order->get_items();
		$item  = reset( $items );
		$orig  = $item->get_taxes();

		$this->integration->override_order_item_taxes( $item, array() );

		$this->assertSame( $orig, $item->get_taxes() );
		$order->delete( true );
	}

	/**
	 * Test that TaxJar rates are applied for a matched base-group item.
	 */
	public function test_override_order_item_taxes_applies_taxjar_rates_when_matched() {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( '20.00' );
		$this->product->save();

		// Insert a tax rate into the database.
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'CA Tax',
				'tax_rate_shipping' => 'no',
				'tax_rate_compound' => 'no',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		$product_id = $this->product->get_id();
		$this->set_private_property( 'response_rate_ids', array( $product_id . '-abc123' => array( $rate_id ) ) );

		// Create an order item.
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product );
		$item->set_quantity( 1 );
		$item->set_total( '20.00' );
		$item->set_subtotal( '20.00' );

		$this->integration->override_order_item_taxes( $item, array() );

		$taxes = $item->get_taxes();
		$this->assertArrayHasKey( $rate_id, $taxes['total'] );
		$this->assertEquals( 2.0, (float) $taxes['total'][ $rate_id ] );
		$this->assertArrayHasKey( $rate_id, $taxes['subtotal'] );
		$this->assertEquals( 2.0, (float) $taxes['subtotal'][ $rate_id ] );

		// Clean up.
		WC_Tax::_delete_tax_rate( $rate_id );
	}

	/**
	 * A line TaxJar answered as exempt stays untaxed on the order, though it shares its
	 * rate rows with a taxed line of the same class that wrote them last.
	 */
	public function test_override_order_item_taxes_uses_each_lines_own_answer() {
		$shirt = WC_Helper_Product::create_simple_product();
		$coat  = WC_Helper_Product::create_simple_product();

		// The shared rows hold the coat's answer: it was stored after the shirt's.
		$rows     = array();
		$percents = array(
			'State' => 4.0,
			'City'  => 4.875,
		);
		foreach ( $percents as $name => $percent ) {
			$rows[] = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'NY',
					'tax_rate'          => (string) $percent,
					'tax_rate_name'     => $name,
					'tax_rate_shipping' => 'no',
					'tax_rate_compound' => 'no',
					'tax_rate_priority' => count( $rows ) + 1,
					'tax_rate_class'    => '',
				)
			);
		}

		$shirt_key = $shirt->get_id() . '-shirt-0';
		$coat_key  = $coat->get_id() . '-coat-0';
		$this->set_private_property(
			'response_rate_ids',
			array(
				$shirt_key => $rows,
				$coat_key  => $rows,
			)
		);
		$this->set_private_property(
			'response_line_items',
			array(
				$shirt_key => (object) array(
					'id'                => $shirt_key,
					'tax_collectable'   => 0,
					'combined_tax_rate' => 0,
					'state_tax_rate'    => 0,
					'city_tax_rate'     => 0,
				),
				$coat_key  => (object) array(
					'id'                => $coat_key,
					'tax_collectable'   => 13.31,
					'combined_tax_rate' => 0.08875,
					'state_tax_rate'    => 0.04,
					'city_tax_rate'     => 0.04875,
				),
			)
		);

		$taxed = array();
		$lines = array(
			'shirt' => array( $shirt, '50.00' ),
			'coat'  => array( $coat, '150.00' ),
		);
		foreach ( $lines as $name => list( $product, $total ) ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_total( $total );
			$item->set_subtotal( $total );

			$this->integration->override_order_item_taxes( $item, array() );

			$taxes          = $item->get_taxes();
			$taxed[ $name ] = (float) array_sum( $taxes['total'] );
		}

		$this->assertEqualsWithDelta( 0.0, $taxed['shirt'], 0.0001, 'TaxJar answered the shirt as exempt' );
		$this->assertEqualsWithDelta( 13.3125, $taxed['coat'], 0.0001 );

		foreach ( $rows as $rate_id ) {
			WC_Tax::_delete_tax_rate( $rate_id );
		}
		$shirt->delete( true );
		$coat->delete( true );
	}

	/**
	 * Total an order the way the Store API does at checkout: TaxJar has answered with a
	 * rate row for every line, and the row also carries the shipping tax.
	 *
	 * @param array $lines Lines, each as array( tax status, line total ).
	 * @return array {
	 *     @type WC_Order $order Order, read back.
	 *     @type float[]  $item_taxes Tax on each line, in the order given.
	 * }
	 */
	private function total_order_as_store_api_checkout( array $lines ) {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.875',
				'tax_rate_name'     => 'NY Tax',
				'tax_rate_shipping' => 1,
				'tax_rate_compound' => 'no',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);

		$order = new WC_Order();
		$order->set_shipping_country( 'US' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_city( 'New York' );

		$response_rate_ids = array();
		$products          = array();
		$items             = array();
		foreach ( $lines as $index => list( $tax_status, $total ) ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_tax_status( $tax_status );
			$product->save();
			$products[] = $product;

			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_total( $total );
			$item->set_subtotal( $total );
			$order->add_item( $item );
			$items[] = $item;

			$response_rate_ids[ $product->get_id() . '-line-' . $index ] = array( $rate_id );
		}

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10.00' );
		$order->add_item( $shipping );
		$order->save();

		$this->set_private_property( 'response_rate_ids', $response_rate_ids );

		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this->integration, 'override_order_item_taxes' ), 10, 2 );
		try {
			$order->calculate_totals();
		} finally {
			remove_action( 'woocommerce_order_item_after_calculate_taxes', array( $this->integration, 'override_order_item_taxes' ), 10 );
		}

		$item_taxes = array();
		foreach ( $items as $item ) {
			$item_taxes[] = (float) array_sum( $item->get_taxes()['total'] );
		}

		$order = wc_get_order( $order->get_id() );

		WC_Tax::_delete_tax_rate( $rate_id );
		delete_option( 'woocommerce_shipping_tax_class' );
		foreach ( $products as $product ) {
			$product->delete( true );
		}

		return array(
			'order'      => $order,
			'item_taxes' => $item_taxes,
		);
	}

	/**
	 * A "Shipping only" product pays no item tax on the order, as at checkout, and its
	 * rate row still carries the shipping tax. A $200 product and $10 shipping at 8.875%
	 * come to $210.89, the amount the checkout page showed.
	 */
	public function test_order_charges_no_item_tax_on_shipping_only_product() {
		$result = $this->total_order_as_store_api_checkout( array( array( 'shipping', '200.00' ) ) );

		$this->assertEqualsWithDelta( 0.0, $result['item_taxes'][0], 0.0001 );
		$this->assertEqualsWithDelta( 0.0, (float) $result['order']->get_cart_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 0.89, (float) $result['order']->get_shipping_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 210.89, (float) $result['order']->get_total(), 0.0001 );
	}

	/**
	 * The same order with a taxable product does pay item tax from the row, so the test
	 * above passes because of the product's tax status and not because of its setup.
	 */
	public function test_order_charges_item_tax_on_taxable_product_from_the_same_row() {
		$result = $this->total_order_as_store_api_checkout( array( array( 'taxable', '200.00' ) ) );

		$this->assertEqualsWithDelta( 17.75, $result['item_taxes'][0], 0.0001 );
		$this->assertEqualsWithDelta( 0.89, (float) $result['order']->get_shipping_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 228.64, (float) $result['order']->get_total(), 0.0001 );
	}

	/**
	 * Only the line that isn't taxable loses its item tax. The taxable line beside it,
	 * which shares its rate row, keeps its own.
	 *
	 * @dataProvider provide_untaxed_tax_statuses
	 *
	 * @param string $tax_status Tax status of the line that pays no item tax.
	 */
	public function test_order_charges_item_tax_only_on_the_taxable_line( $tax_status ) {
		$result = $this->total_order_as_store_api_checkout(
			array(
				array( $tax_status, '200.00' ),
				array( 'taxable', '80.00' ),
			)
		);

		$this->assertEqualsWithDelta( 0.0, $result['item_taxes'][0], 0.0001 );
		$this->assertEqualsWithDelta( 7.10, $result['item_taxes'][1], 0.0001 );
		$this->assertEqualsWithDelta( 0.89, (float) $result['order']->get_shipping_tax(), 0.0001 );
		$this->assertEqualsWithDelta( 297.99, (float) $result['order']->get_total(), 0.0001 );
	}

	/**
	 * Tax statuses WooCommerce charges no item tax for.
	 *
	 * @return array
	 */
	public function provide_untaxed_tax_statuses() {
		return array(
			'shipping only' => array( 'shipping' ),
			'none'          => array( 'none' ),
		);
	}

	// -------------------------------------------------------------------------
	// calculate_taxes_by_location() tests
	// -------------------------------------------------------------------------

	/**
	 * Test merges results from multiple location groups.
	 */
	public function test_calculate_taxes_by_location_merges_groups() {
		// Create a partial mock that stubs calculate_tax and get_address.
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', 'get_address', '_log' ) )
			->getMock();

		$integration->method( 'get_address' )->willReturnCallback(
			function ( $type ) {
				return array(
					'to_country' => 'US',
					'to_state'   => 'CA',
					'to_zip'     => '94110',
					'to_city'    => 'San Francisco',
					'to_street'  => '123 Main St',
				);
			}
		);

		$integration->method( 'calculate_tax' )->willReturnCallback(
			function ( $options ) {
				$has_shipping = ! empty( $options['shipping_amount'] );
				return array(
					'rate_ids'   => $has_shipping ? array( 'ship-item' => array( 5 ) ) : array( 'base-item' => array( 6 ) ),
					'line_items' => $has_shipping ? array( 'ship-item' => array( 'tax' => 1.0 ) ) : array( 'base-item' => array( 'tax' => 0.5 ) ),
				);
			}
		);

		$items_by_location = array(
			'shipping' => array( array( 'id' => 'ship-item' ) ),
			'base'     => array( array( 'id' => 'base-item' ) ),
		);

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'calculate_taxes_by_location' );
		$reflection->setAccessible( true );
		$result = $reflection->invokeArgs( $integration, array( $items_by_location, 10.0 ) );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'ship-item', $result['rate_ids'] );
		$this->assertArrayHasKey( 'base-item', $result['rate_ids'] );
		$this->assertArrayHasKey( 'ship-item', $result['line_items'] );
		$this->assertArrayHasKey( 'base-item', $result['line_items'] );
	}

	/**
	 * Test shipping amount only applied to shipping group.
	 */
	public function test_calculate_taxes_by_location_shipping_only_on_shipping_group() {
		$received_options = array();

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', 'get_address', '_log' ) )
			->getMock();

		$integration->method( 'get_address' )->willReturn(
			array(
				'to_country' => 'US',
				'to_state'   => 'CA',
				'to_zip'     => '94110',
				'to_city'    => 'San Francisco',
				'to_street'  => '',
			)
		);

		$integration->method( 'calculate_tax' )->willReturnCallback(
			function ( $options ) use ( &$received_options ) {
				$received_options[] = $options;
				return array(
					'rate_ids'   => array( 'x' => array( 1 ) ),
					'line_items' => array( 'x' => array() ),
				);
			}
		);

		$items_by_location = array(
			'base'     => array( array( 'id' => 'item-1' ) ),
			'shipping' => array( array( 'id' => 'item-2' ) ),
		);

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'calculate_taxes_by_location' );
		$reflection->setAccessible( true );
		$reflection->invokeArgs( $integration, array( $items_by_location, 15.0 ) );

		// Base group should have 0 shipping.
		$this->assertEquals( 0, $received_options[0]['shipping_amount'] );
		// Shipping group should have full shipping amount.
		$this->assertEquals( 15.0, $received_options[1]['shipping_amount'] );
	}

	/**
	 * Test returns false when calculate_tax returns false for any group.
	 */
	public function test_calculate_taxes_by_location_returns_false_on_error() {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', 'get_address', '_log' ) )
			->getMock();

		$integration->method( 'get_address' )->willReturn(
			array(
				'to_country' => 'US',
				'to_state'   => 'CA',
				'to_zip'     => '94110',
				'to_city'    => 'San Francisco',
				'to_street'  => '',
			)
		);

		// First group succeeds, second group fails.
		$integration->method( 'calculate_tax' )->willReturnOnConsecutiveCalls(
			array(
				'rate_ids'   => array( 'a' => array( 1 ) ),
				'line_items' => array( 'a' => array() ),
			),
			false
		);

		$items_by_location = array(
			'base'     => array( array( 'id' => 'item-1' ) ),
			'shipping' => array( array( 'id' => 'item-2' ) ),
		);

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'calculate_taxes_by_location' );
		$reflection->setAccessible( true );
		$result = $reflection->invokeArgs( $integration, array( $items_by_location, 0 ) );

		$this->assertFalse( $result );
	}

	/**
	 * Test cross-state group returns empty taxes, other groups still proceed.
	 */
	public function test_calculate_taxes_by_location_cross_state_skips_group() {
		$call_count = 0;

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', 'get_address', 'get_store_settings', '_log' ) )
			->getMock();

		// Store is in CA.
		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'CA',
				'postcode' => '94110',
				'city'     => 'San Francisco',
				'street'   => '',
			)
		);

		$integration->method( 'get_address' )->willReturnCallback(
			function ( $type ) {
				if ( 'base' === $type ) {
					return array(
						'to_country' => 'US',
						'to_state'   => 'CA',
						'to_zip'     => '94110',
						'to_city'    => 'San Francisco',
						'to_street'  => '',
					);
				}
				// Shipping group goes to NY (cross-state).
				return array(
					'to_country' => 'US',
					'to_state'   => 'NY',
					'to_zip'     => '10001',
					'to_city'    => 'New York',
					'to_street'  => '',
				);
			}
		);

		$integration->method( 'calculate_tax' )->willReturnCallback(
			function ( $options ) use ( &$call_count ) {
				$call_count++;
				$to_state = strtoupper( $options['to_state'] );
				// Cross-state returns empty taxes (the behavior under test).
				if ( 'NY' === $to_state ) {
					return array(
						'freight_taxable' => 1,
						'has_nexus'       => 0,
						'line_items'      => array(),
						'rate_ids'        => array(),
						'tax_rate'        => 0,
					);
				}
				return array(
					'rate_ids'   => array( 'base-item' => array( 1, 2 ) ),
					'line_items' => array( 'base-item' => array( 'tax' => 1.04 ) ),
				);
			}
		);

		$items_by_location = array(
			'base'     => array( array( 'id' => 'base-item' ) ),
			'shipping' => array( array( 'id' => 'ship-item' ) ),
		);

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'calculate_taxes_by_location' );
		$reflection->setAccessible( true );
		$result = $reflection->invokeArgs( $integration, array( $items_by_location, 0 ) );

		// Should not be false — base group has taxes.
		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'base-item', $result['rate_ids'] );
		// Both groups were called.
		$this->assertEquals( 2, $call_count );
	}

	/**
	 * Test all groups empty (all cross-state) returns false.
	 */
	public function test_calculate_taxes_by_location_all_empty_returns_false() {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', 'get_address', '_log' ) )
			->getMock();

		$integration->method( 'get_address' )->willReturn(
			array(
				'to_country' => 'US',
				'to_state'   => 'NY',
				'to_zip'     => '10001',
				'to_city'    => 'New York',
				'to_street'  => '',
			)
		);

		// All groups return empty taxes (cross-state).
		$integration->method( 'calculate_tax' )->willReturn(
			array(
				'freight_taxable' => 1,
				'has_nexus'       => 0,
				'line_items'      => array(),
				'rate_ids'        => array(),
				'tax_rate'        => 0,
			)
		);

		$items_by_location = array(
			'shipping' => array( array( 'id' => 'item-1' ) ),
		);

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'calculate_taxes_by_location' );
		$reflection->setAccessible( true );
		$result = $reflection->invokeArgs( $integration, array( $items_by_location, 0 ) );

		$this->assertFalse( $result );
	}

	// -------------------------------------------------------------------------
	// calculate_tax() cross-state change tests
	// -------------------------------------------------------------------------

	/**
	 * Test US cross-state returns empty taxes array, not false.
	 */
	public function test_calculate_tax_cross_state_returns_empty_taxes() {
		// Set store to California.
		update_option( 'woocommerce_default_country', 'US:CA' );

		// Set customer to not VAT exempt so the early return doesn't trigger.
		WC()->customer->set_is_vat_exempt( false );

		$result = $this->invoke_protected_method(
			'calculate_tax',
			array(
				array(
					'to_country'      => 'US',
					'to_state'        => 'NY',
					'to_zip'          => '10001',
					'to_city'         => 'New York',
					'to_street'       => '123 Broadway',
					'shipping_amount' => 0,
					'line_items'      => array(
						array(
							'id'         => 'test-item',
							'quantity'   => 1,
							'unit_price' => '25.00',
						),
					),
				),
			)
		);

		// Should be an array (empty taxes), not false.
		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'rate_ids', $result );
		$this->assertArrayHasKey( 'line_items', $result );
		$this->assertEmpty( $result['rate_ids'] );
		$this->assertEmpty( $result['line_items'] );
		$this->assertEquals( 0, $result['has_nexus'] );
	}

	/**
	 * Test that preserve_order_taxes_on_recalculation skips when the cart/checkout
	 * flow already populated response_rate_ids.
	 */
	public function test_preserve_order_taxes_skips_when_response_rate_ids_populated() {
		$this->set_private_property( 'response_rate_ids', array( 'product-key' => array( 1, 2 ) ) );

		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'pre_recalculation_tax_snapshots', array( 123 => array( 'tax_lines' => array() ) ) );

		$order = $this->getMockBuilder( 'WC_Order' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id' ) )
			->getMock();
		$order->method( 'get_id' )->willReturn( 123 );

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		// The first gate returns without snapshotting or arming the restore handler,
		// and the snapshot left by an earlier recalculation is dropped.
		$this->assertSame( array(), $this->get_private_property( 'pre_recalculation_tax_snapshots' ) );
		$this->assertFalse( has_action( 'woocommerce_order_after_calculate_totals', array( $this->integration, 'restore_order_taxes_after_recalculation' ) ) );
	}

	/**
	 * Test that preserve_order_taxes_on_recalculation skips admin AJAX recalculations,
	 * which are handled by calculate_backend_totals().
	 */
	public function test_preserve_order_taxes_skips_when_doing_ajax() {
		// Use a filter instead of define() so the constant does not leak into other tests.
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->set_private_property( 'response_rate_ids', array() );

		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'pre_recalculation_tax_snapshots', array( 123 => array( 'tax_lines' => array() ) ) );

		$order = $this->getMockBuilder( 'WC_Order' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id' ) )
			->getMock();
		$order->method( 'get_id' )->willReturn( 123 );

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		remove_filter( 'wp_doing_ajax', '__return_true' );

		// The AJAX gate returns without snapshotting or arming the restore handler,
		// and the snapshot left by an earlier recalculation is dropped.
		$this->assertSame( array(), $this->get_private_property( 'pre_recalculation_tax_snapshots' ) );
		$this->assertFalse( has_action( 'woocommerce_order_after_calculate_totals', array( $this->integration, 'restore_order_taxes_after_recalculation' ) ) );
	}

	/**
	 * Test that preserve_order_taxes_on_recalculation skips a new order (id 0) and
	 * does not register a restore callback.
	 */
	public function test_preserve_order_taxes_skips_when_order_id_is_zero() {
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$order = $this->getMockBuilder( 'WC_Order' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_id' ) )
			->getMock();
		$order->method( 'get_id' )->willReturn( 0 );

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		$this->assertFalse( has_action( 'woocommerce_order_after_calculate_totals' ) );
	}

	/**
	 * Test that preserve_order_taxes_on_recalculation does not register a restore when
	 * the order has no existing tax lines, so a first-time calculation runs normally.
	 */
	public function test_preserve_order_taxes_skips_when_no_existing_tax_lines() {
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$order = wc_create_order();

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		$this->assertFalse(
			has_action( 'woocommerce_order_after_calculate_totals' ),
			'No restore should be registered for an order without existing tax lines.'
		);

		$order->delete( true );
	}

	/**
	 * Test that preserve_order_taxes_on_recalculation registers a restore callback when
	 * the order already has tax lines.
	 */
	public function test_preserve_order_taxes_registers_restore_when_order_has_taxes() {
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$order    = wc_create_order();
		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 6 );
		$tax_item->set_tax_total( '1.76' );
		$order->add_item( $tax_item );
		$order->save();

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		$this->assertGreaterThan(
			0,
			has_action( 'woocommerce_order_after_calculate_totals' ),
			'A restore should be registered for an order that already has tax lines.'
		);

		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$order->delete( true );
	}

	// -------------------------------------------------------------------------
	// snapshot_order_taxes() and restore_order_taxes() tests
	// -------------------------------------------------------------------------

	/**
	 * Test that snapshot_order_taxes captures the full tax-line metadata, per-item
	 * taxes, and order-level tax totals.
	 */
	public function test_snapshot_order_taxes_captures_full_tax_state() {
		$order = wc_create_order();

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_code( 'US-CA-TAX-1' );
		$tax_item->set_rate_id( 6 );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_rate_percent( 8.25 );
		$tax_item->set_compound( false );
		$tax_item->set_tax_total( '1.76' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '1.76' );
		$order->save();

		$snapshot = $this->invoke_protected_method( 'snapshot_order_taxes', array( $order ) );

		$this->assertArrayHasKey( 'tax_lines', $snapshot );
		$this->assertArrayHasKey( 'item_taxes', $snapshot );
		$this->assertEquals( '1.76', $snapshot['cart_tax'] );
		$this->assertCount( 1, $snapshot['tax_lines'] );

		$saved = reset( $snapshot['tax_lines'] );
		$this->assertEquals( 6, $saved['rate_id'] );
		$this->assertEquals( 'US-CA-TAX-1', $saved['rate_code'] );
		$this->assertEquals( 'CA Tax', $saved['label'] );
		$this->assertEquals( 8.25, $saved['rate_percent'] );
		$this->assertEquals( '1.76', $saved['tax_total'] );

		$order->delete( true );
	}

	/**
	 * Test that restore_order_taxes re-adds tax lines with their full metadata and
	 * keeps the order tax totals in sync.
	 */
	public function test_restore_order_taxes_restores_tax_lines_with_metadata() {
		$order = wc_create_order();

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_code( 'US-CA-TAX-1' );
		$tax_item->set_rate_id( 6 );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_rate_percent( 8.25 );
		$tax_item->set_tax_total( '1.76' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '1.76' );
		$order->set_total( 1.76 );
		$order->save();

		$snapshot = $this->invoke_protected_method( 'snapshot_order_taxes', array( $order ) );

		// Simulate WC wiping the taxes for a changed address.
		foreach ( $order->get_taxes() as $t ) {
			$order->remove_item( $t->get_id() );
		}
		$order->set_cart_tax( 0 );
		$order->set_total( 0 );
		$order->save();
		$this->assertCount( 0, $order->get_taxes() );

		$this->invoke_protected_method( 'restore_order_taxes', array( $order, $snapshot ) );

		$restored = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $restored->get_taxes() );

		$taxes = $restored->get_taxes();
		$line  = reset( $taxes );
		$this->assertEquals( 6, $line->get_rate_id() );
		$this->assertEquals( 'US-CA-TAX-1', $line->get_rate_code() );
		$this->assertEquals( 'CA Tax', $line->get_label() );
		$this->assertEquals( '1.76', $line->get_tax_total() );
		$this->assertEqualsWithDelta( 1.76, (float) $restored->get_total_tax(), 0.001 );

		$order->delete( true );
	}

	// -------------------------------------------------------------------------
	// End-to-end preservation test
	// -------------------------------------------------------------------------

	/**
	 * An integration whose TaxJar requests all fail, as when the service is down.
	 *
	 * An address change asks TaxJar for the new address; these tests pin what happens
	 * when it cannot answer.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function get_integration_with_unreachable_taxjar() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		return new WC_Connect_TaxJar_Integration(
			$api_client,
			$logger,
			'https://example.com',
			$tracks,
			new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false )
		);
	}

	/**
	 * End-to-end: a recalculation triggered by an address change on an existing order
	 * preserves the recorded taxes instead of wiping them to zero when TaxJar cannot
	 * answer for the new address, and rebases the order total on the preserved tax.
	 */
	public function test_preserve_order_taxes_end_to_end_on_address_change() {
		$this->integration = $this->get_integration_with_unreachable_taxjar();
		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( '100' );
		$this->product->save();

		$order   = wc_create_order();
		$item_id = $order->add_product( $this->product, 1 );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_state( 'CA' );
		$order->set_shipping_postcode( '90210' );

		// Record a TaxJar-style tax of 8.25% on the line item and the order.
		$line_item = $order->get_item( $item_id );
		$line_item->set_taxes(
			array(
				'total'    => array( 6 => '8.25' ),
				'subtotal' => array( 6 => '8.25' ),
			)
		);

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 6 );
		$tax_item->set_rate_code( 'US-CA-TAX-1' );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_rate_percent( 8.25 );
		$tax_item->set_tax_total( '8.25' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '8.25' );
		$order->set_total( 108.25 );
		$order->save();

		$this->assertEqualsWithDelta( 8.25, (float) $order->get_total_tax(), 0.001 );

		// Recalculate as a REST/programmatic update would after an address change.
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this->integration, 'preserve_order_taxes_on_recalculation' ), 10, 2 );
		$order->set_shipping_postcode( '90211' );
		$order->calculate_totals( true );

		$reloaded = wc_get_order( $order->get_id() );

		// The recorded tax is preserved rather than wiped to zero.
		$this->assertEqualsWithDelta( 8.25, (float) $reloaded->get_total_tax(), 0.001, 'Recorded tax should be preserved.' );
		$this->assertCount( 1, $reloaded->get_taxes(), 'The original tax line should be preserved.' );

		$taxes    = $reloaded->get_taxes();
		$restored = reset( $taxes );
		$this->assertEquals( 'CA Tax', $restored->get_label(), 'Tax label should survive the recalculation.' );
		$this->assertEquals( 6, $restored->get_rate_id() );

		// The total reflects the preserved tax on top of the (unchanged) line total.
		$this->assertEqualsWithDelta( 108.25, (float) $reloaded->get_total(), 0.01, 'Order total should include the preserved tax.' );

		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$order->delete( true );
	}

	/**
	 * End-to-end: when a recalculation also changes the shipping amount, the
	 * preserved tax is rebased onto the new non-tax total (so the total reflects the
	 * updated shipping while the recorded tax is kept). TaxJar cannot answer for the
	 * new address.
	 */
	public function test_preserve_order_taxes_rebases_total_when_shipping_changes() {
		$this->integration = $this->get_integration_with_unreachable_taxjar();
		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( '100' );
		$this->product->save();

		$order   = wc_create_order();
		$item_id = $order->add_product( $this->product, 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );

		$order->set_shipping_country( 'US' );
		$order->set_shipping_state( 'CA' );
		$order->set_shipping_postcode( '90210' );

		// Record 8.25% tax on the $100 product (shipping not taxed).
		$line_item = $order->get_item( $item_id );
		$line_item->set_taxes(
			array(
				'total'    => array( 6 => '8.25' ),
				'subtotal' => array( 6 => '8.25' ),
			)
		);

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 6 );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_tax_total( '8.25' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '8.25' );
		$order->set_shipping_total( '10' );
		$order->set_total( 118.25 );
		$order->save();

		// Recalculate with a changed shipping amount ($10 -> $25) and address.
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this->integration, 'preserve_order_taxes_on_recalculation' ), 10, 2 );
		$order->set_shipping_postcode( '90211' );
		foreach ( $order->get_shipping_methods() as $ship ) {
			$ship->set_total( '25' );
			$order->add_item( $ship );
		}
		$order->calculate_totals( true );

		$reloaded = wc_get_order( $order->get_id() );

		// Tax preserved, total rebased on the new $25 shipping: 100 + 25 + 8.25.
		$this->assertEqualsWithDelta( 8.25, (float) $reloaded->get_total_tax(), 0.001, 'Recorded tax should be preserved.' );
		$this->assertEqualsWithDelta( 133.25, (float) $reloaded->get_total(), 0.01, 'Total should use the new shipping amount plus the preserved tax.' );

		remove_all_actions( 'woocommerce_order_before_calculate_taxes' );
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$order->delete( true );
	}

	/**
	 * Test that snapshot/restore round-trips every tax line when an order has more than one.
	 */
	public function test_restore_order_taxes_restores_multiple_tax_lines() {
		$order = wc_create_order();

		$state_tax = new WC_Order_Item_Tax();
		$state_tax->set_rate_id( 6 );
		$state_tax->set_rate_code( 'US-CA-STATE-1' );
		$state_tax->set_label( 'CA State Tax' );
		$state_tax->set_rate_percent( 6.0 );
		$state_tax->set_tax_total( '6.00' );
		$state_tax->set_shipping_tax_total( '0.00' );
		$order->add_item( $state_tax );

		$county_tax = new WC_Order_Item_Tax();
		$county_tax->set_rate_id( 7 );
		$county_tax->set_rate_code( 'US-CA-COUNTY-1' );
		$county_tax->set_label( 'LA County Tax' );
		$county_tax->set_rate_percent( 2.25 );
		$county_tax->set_tax_total( '2.25' );
		$county_tax->set_shipping_tax_total( '0.00' );
		$order->add_item( $county_tax );

		$order->set_cart_tax( '8.25' );
		$order->set_total( 8.25 );
		$order->save();

		$snapshot = $this->invoke_protected_method( 'snapshot_order_taxes', array( $order ) );
		$this->assertCount( 2, $snapshot['tax_lines'], 'Both tax lines should be snapshotted.' );

		foreach ( $order->get_taxes() as $t ) {
			$order->remove_item( $t->get_id() );
		}
		$order->set_cart_tax( 0 );
		$order->set_total( 0 );
		$order->save();

		$this->invoke_protected_method( 'restore_order_taxes', array( $order, $snapshot ) );

		$restored = wc_get_order( $order->get_id() );
		$this->assertCount( 2, $restored->get_taxes(), 'Both tax lines should be restored.' );

		$labels = array();
		foreach ( $restored->get_taxes() as $line ) {
			$labels[ $line->get_rate_id() ] = $line->get_label();
		}
		$this->assertEquals( 'CA State Tax', $labels[6], 'State tax label should be restored.' );
		$this->assertEquals( 'LA County Tax', $labels[7], 'County tax label should be restored.' );
		$this->assertEqualsWithDelta( 8.25, (float) $restored->get_total_tax(), 0.001, 'Combined tax should be restored.' );

		$order->delete( true );
	}

	/**
	 * Test that a compound tax line's compound flag survives snapshot and restore.
	 */
	public function test_restore_order_taxes_preserves_compound_flag() {
		$order = wc_create_order();

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 8 );
		$tax_item->set_rate_code( 'CA-GST-1' );
		$tax_item->set_label( 'GST' );
		$tax_item->set_rate_percent( 5.0 );
		$tax_item->set_compound( true );
		$tax_item->set_tax_total( '5.00' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '5.00' );
		$order->set_total( 5.00 );
		$order->save();

		$snapshot = $this->invoke_protected_method( 'snapshot_order_taxes', array( $order ) );

		foreach ( $order->get_taxes() as $t ) {
			$order->remove_item( $t->get_id() );
		}
		$order->save();

		$this->invoke_protected_method( 'restore_order_taxes', array( $order, $snapshot ) );

		$restored = wc_get_order( $order->get_id() );
		$taxes    = $restored->get_taxes();
		$line     = reset( $taxes );
		$this->assertTrue( $line->get_compound(), 'Compound flag should survive snapshot and restore.' );

		$order->delete( true );
	}

	/**
	 * Test that the order-level discount tax total is restored from the snapshot.
	 */
	public function test_restore_order_taxes_restores_discount_tax() {
		$order = wc_create_order();

		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 6 );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_tax_total( '1.76' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '1.76' );
		$order->set_discount_tax( '0.50' );
		$order->set_total( 1.76 );
		$order->save();

		$snapshot = $this->invoke_protected_method( 'snapshot_order_taxes', array( $order ) );
		$this->assertEqualsWithDelta( 0.50, (float) $snapshot['discount_tax'], 0.001, 'Discount tax should be snapshotted.' );

		foreach ( $order->get_taxes() as $t ) {
			$order->remove_item( $t->get_id() );
		}
		$order->set_discount_tax( 0 );
		$order->save();

		$this->invoke_protected_method( 'restore_order_taxes', array( $order, $snapshot ) );

		$restored = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.50, (float) $restored->get_discount_tax(), 0.001, 'Discount tax should be restored.' );

		$order->delete( true );
	}

	/**
	 * Test that a bare calculate_taxes() leaves the snapshot pending (documented gap:
	 * no restore fires on that hook), and that the pending snapshot is then restored by
	 * the handler a following calculate_totals() invokes, without double-applying.
	 */
	public function test_preserve_order_taxes_pending_snapshot_restores_via_handler() {
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$this->set_private_property( 'response_rate_ids', array() );

		$order    = wc_create_order();
		$tax_item = new WC_Order_Item_Tax();
		$tax_item->set_rate_id( 6 );
		$tax_item->set_label( 'CA Tax' );
		$tax_item->set_tax_total( '8.25' );
		$tax_item->set_shipping_tax_total( '0.00' );
		$order->add_item( $tax_item );
		$order->set_cart_tax( '8.25' );
		$order->set_total( 8.25 );
		$order->save();

		$this->integration->preserve_order_taxes_on_recalculation( array(), $order );

		$this->assertNotFalse(
			has_action( 'woocommerce_order_after_calculate_totals', array( $this->integration, 'restore_order_taxes_after_recalculation' ) ),
			'A single restore handler should be registered.'
		);

		// Simulate WC wiping the tax lines during the recalculation.
		foreach ( $order->get_taxes() as $t ) {
			$order->remove_item( $t->get_id() );
		}
		$order->set_cart_tax( 0 );
		$order->set_total( 0 );
		$order->save();

		$this->integration->restore_order_taxes_after_recalculation( true, $order );

		$restored = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $restored->get_taxes(), 'The recorded tax line should be restored.' );
		$this->assertEqualsWithDelta( 8.25, (float) $restored->get_total_tax(), 0.001, 'The recorded tax should be restored.' );

		// The snapshot is cleared once restored, so a second handler call is a no-op and
		// cannot duplicate the tax or leak into a later recalculation.
		$this->integration->restore_order_taxes_after_recalculation( true, wc_get_order( $order->get_id() ) );
		$again = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $again->get_taxes(), 'Restoring twice must not duplicate tax lines.' );

		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
		$order->delete( true );
	}

	/**
	 * A tax calculation whose taxable amount is zero must not zero out the tax rate.
	 *
	 * When a subscription is switched, or when a free-trial subscription's initial
	 * cart total is $0, TaxJar returns a response whose top-level `rate` (and
	 * `amount_to_collect`) is 0 because `taxable_amount` is 0 — yet the real
	 * per-jurisdiction rates are still present inside `breakdown.line_items`. The
	 * itemized rate builder must persist those real rates and must never write the
	 * zeroed top-level rate, which previously clobbered an existing tax rate to
	 * 0.0000%.
	 *
	 * Regression test for WOOTAX-25 (free-trial renewal charged no tax) and
	 * WOOTAX-18 (subscription switch zeroed an existing rate). The fixture mirrors
	 * the exact response captured in WOOTAX-18.
	 */
	public function test_zero_amount_response_persists_real_itemized_rates() {
		$options = array(
			'to_country' => 'US',
			'to_state'   => 'MO',
			'to_zip'     => '64150',
			'to_city'    => 'RIVERSIDE',
		);

		// taxable_amount and the top-level rate are 0, but the line item still
		// carries the real jurisdiction rates (city 1.5%, county 1.25%, state 4.225%).
		$line_item    = (object) array(
			'id'                   => '351-regressionkey',
			'city_tax_rate'        => 0.015,
			'county_tax_rate'      => 0.0125,
			'state_sales_tax_rate' => 0.04225,
			'special_tax_rate'     => 0.0,
			'combined_tax_rate'    => 0.06975,
			'taxable_amount'       => 0.0,
		);
		$taxjar_taxes = (object) array(
			'freight_taxable' => 0,
			'has_nexus'       => 1,
			'rate'            => 0.0,
			'jurisdictions'   => (object) array(
				'country' => 'US',
				'state'   => 'MO',
				'county'  => 'PLATTE COUNTY',
				'city'    => 'RIVERSIDE',
			),
			'breakdown'       => (object) array(
				'line_items' => array( $line_item ),
			),
		);

		$taxes = array(
			'freight_taxable' => 1,
			'has_nexus'       => 0,
			'line_items'      => array(),
			'rate_ids'        => array(),
			'tax_rate'        => 0,
		);

		$result = $this->invoke_protected_method( 'get_itemized_tax_rates', array( $taxes, $taxjar_taxes, $options ) );

		$this->assertArrayHasKey( '351-regressionkey', $result['rate_ids'] );

		$persisted = array();
		foreach ( $result['rate_ids']['351-regressionkey'] as $rate_id ) {
			$rate        = WC_Tax::_get_tax_rate( $rate_id );
			$persisted[] = (float) $rate['tax_rate'];
		}
		sort( $persisted );

		// One row per jurisdiction component (city, county, state). The special
		// district's 0% is not stored.
		$this->assertCount( 3, $persisted );
		$this->assertEqualsWithDelta( 1.25, $persisted[0], 0.0001, 'County rate.' );
		$this->assertEqualsWithDelta( 1.5, $persisted[1], 0.0001, 'City rate.' );
		$this->assertEqualsWithDelta( 4.225, $persisted[2], 0.0001, 'State rate.' );

		// The combined persisted rate must equal the real 6.975%, never the zeroed
		// top-level rate. This is the core guard against the zeroing-out regression.
		$this->assertEqualsWithDelta( 6.975, array_sum( $persisted ), 0.0001, 'Existing tax rate must not be zeroed out by a $0 calculation.' );
	}

	/**
	 * `normalize_city()` strips semicolons and collapses whitespace.
	 *
	 * `WC_Tax::_update_tax_rate_cities()` treats `;` as a multi-city separator,
	 * but `WC_Tax::find_rates()` treats it as a literal character. `normalize_city()`
	 * strips `;` (and collapses whitespace) so the round-trip stays symmetric.
	 *
	 * @see WOOTAX-19
	 *
	 * @dataProvider normalize_city_provider
	 *
	 * @param string $input    Raw city value to normalize.
	 * @param string $expected Expected normalized output.
	 */
	public function test_normalize_city_strips_semicolons_and_normalizes_whitespace( $input, $expected ) {
		$this->setExpectedDeprecated( 'WC_Connect_TaxJar_Integration::normalize_city' );

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'normalize_city' );
		$reflection->setAccessible( true );

		$this->assertSame( $expected, $reflection->invoke( null, $input ) );
	}

	/**
	 * The deprecated `normalize_city()` agrees with the value object it delegates to.
	 *
	 * `WC_Connect_TaxJar_Integration::normalize_city()` is `protected static`, so an
	 * out-of-repo subclass may call it. It is deprecated in favour of
	 * `Address::normalize_city()` but deliberately retained, and this pins the two
	 * to the same answer so the deprecation cannot silently fork behaviour.
	 *
	 * String inputs must match exactly. Non-string inputs are the one deliberate
	 * difference: the deprecated method keeps returning them untouched, while the
	 * value object's signature does not accept them at all.
	 *
	 * The expected deprecation notice is itself part of the contract: it can only be
	 * raised now that no in-repo caller is left, and asserting on it here is what
	 * would catch a call site being reintroduced.
	 *
	 * @dataProvider normalize_city_provider
	 *
	 * @param mixed $input    Raw city value to normalize.
	 * @param mixed $expected Expected normalized output.
	 */
	public function test_deprecated_normalize_city_delegates_to_address_value_object( $input, $expected ) {
		$this->setExpectedDeprecated( 'WC_Connect_TaxJar_Integration::normalize_city' );

		$reflection = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'normalize_city' );
		$reflection->setAccessible( true );

		$actual = $reflection->invoke( null, $input );

		if ( ! is_string( $input ) ) {
			$this->assertSame( $expected, $actual, 'Non-string input must be returned untouched.' );
			return;
		}

		$this->assertSame( \Automattic\WCServices\Tax\Address::normalize_city( $input ), $actual );
	}

	/**
	 * Data provider for `test_normalize_city_strips_semicolons_and_normalizes_whitespace`.
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public function normalize_city_provider() {
		return array(
			'no semicolon — unchanged'            => array( 'New York', 'New York' ),
			'simple semicolon between words'      => array( 'Casse;Berry', 'Casse Berry' ),
			'semicolon with following space'      => array( 'Casse; Berry', 'Casse Berry' ),
			'leading semicolon'                   => array( ';Casselberry', 'Casselberry' ),
			'trailing semicolon'                  => array( 'Casselberry;', 'Casselberry' ),
			'consecutive semicolons'              => array( 'Casse;;Berry', 'Casse Berry' ),
			'wrapped in whitespace'               => array( '  Casselberry  ', 'Casselberry' ),
			'tab and newline collapse to space'   => array( "Casse;\t\nBerry", 'Casse Berry' ),
			'empty string'                        => array( '', '' ),
			'multi-segment with mixed separators' => array( ' Casse; ;Berry ', 'Casse Berry' ),
			'null — returned unchanged'           => array( null, null ),
			'false — returned unchanged'          => array( false, false ),
		);
	}

	/**
	 * `get_backend_address()` strips a semicolon from an admin order city.
	 *
	 * The admin "Recalculate" path builds its taxable address from `$_POST`, so a
	 * `;`-bearing city must be normalized there too — otherwise backend recalculations
	 * would reintroduce the stored/looked-up asymmetry the frontend path now avoids.
	 *
	 * The city is no longer upper-cased here. That was this path's own historic
	 * behaviour, unmatched by `get_address()`, and the only reason to keep it was that
	 * the value reaches the `wp_woocommerce_tax_rates` city column — which the
	 * rate-table seam now upper-cases at both the write and the lookup. Asserted
	 * explicitly rather than dropped, because it is the casing that must *not* come
	 * back: the cart and the admin recalculate have to agree.
	 *
	 * @see WOOTAX-19
	 */
	public function test_get_backend_address_normalizes_semicolon_city() {
		$_POST['country']  = 'US';
		$_POST['state']    = 'FL';
		$_POST['postcode'] = '33033';
		$_POST['city']     = 'Casse;Berry';

		try {
			$address = $this->invoke_protected_method( 'get_backend_address' );
		} finally {
			unset( $_POST['country'], $_POST['state'], $_POST['postcode'], $_POST['city'] );
		}

		$this->assertStringNotContainsString( ';', $address['to_city'], 'Backend order city must not retain a semicolon — `_update_tax_rate_cities()` would split it.' );
		$this->assertSame( 'Casse Berry', $address['to_city'], 'The admin path must hand back the city in the same casing the cart path does.' );
	}

	/**
	 * `create_or_update_tax_rate()` is idempotent across semicolon-bearing cities.
	 *
	 * Regression test for the unbounded `wp_woocommerce_tax_rates` growth:
	 * `create_or_update_tax_rate()` called twice with the same semicolon-bearing
	 * city must reuse the existing rate row instead of inserting a duplicate.
	 *
	 * @see WOOTAX-19
	 */
	public function test_create_or_update_tax_rate_does_not_duplicate_rows_for_semicolon_city() {
		global $wpdb;

		$location = array(
			'to_country' => 'US',
			'to_state'   => 'FL',
			'to_zip'     => '33033',
			'to_city'    => 'Casse;Berry',
			'from_state' => 'FL',
		);

		// Snapshot the row count BEFORE the first call so the test isn't sensitive
		// to fixtures/seed data (test DB might already have rates from other tests).
		$rates_table        = $wpdb->prefix . 'woocommerce_tax_rates';
		$initial_rate_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rates_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$first_id  = $this->integration->create_or_update_tax_rate( $location, 0.07, '', 1, 1, 'Tax' );
		$second_id = $this->integration->create_or_update_tax_rate( $location, 0.07, '', 1, 1, 'Tax' );

		// Same row id on both calls — find_rates() matched the second time.
		$this->assertSame( (int) $first_id, (int) $second_id, 'Second create_or_update_tax_rate() inserted a new row instead of reusing the existing one — find_rates() city lookup is asymmetric with _update_tax_rate_cities() storage.' );

		// Exactly one new row added, not two.
		$final_rate_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rates_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( $initial_rate_count + 1, $final_rate_count, 'Expected exactly one new tax rate row after two create_or_update_tax_rate() calls with the same Casse;Berry city.' );

		// Stored city in the locations table should be normalized — no `;`.
		$locations_table = $wpdb->prefix . 'woocommerce_tax_rate_locations';
		$stored_cities   = $wpdb->get_col( $wpdb->prepare( "SELECT location_code FROM {$locations_table} WHERE tax_rate_id = %d AND location_type = %s", (int) $first_id, 'city' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertNotEmpty( $stored_cities );
		foreach ( $stored_cities as $city ) {
			$this->assertStringNotContainsString( ';', $city, 'Tax rate city stored with a semicolon — `_update_tax_rate_cities()` will split it and break find_rates() on subsequent lookups.' );
		}
	}

	/**
	 * Build a well-formed TaxJar tax response object (as returned under
	 * $taxjar_response->tax) with a base rate of 0.08.
	 *
	 * @return object
	 */
	private function build_taxjar_tax_response() {
		return (object) array(
			'rate'      => 0.08,
			'breakdown' => (object) array(
				'combined_tax_rate' => 0.08,
				'country_tax_rate'  => 0.0,
				'shipping'          => (object) array(
					'combined_tax_rate' => 0.08,
					'country_tax_rate'  => 0.0,
				),
				'line_items'        => array(
					(object) array(
						'combined_tax_rate'       => 0.08,
						'country_tax_rate'        => 0.0,
						'country_taxable_amount'  => 100.0,
						'taxable_amount'          => 100.0,
						'country_tax_collectable' => 0.0,
						'tax_collectable'         => 8.0,
					),
				),
			),
		);
	}

	/**
	 * The override filter should still rewrite every rate on a well-formed
	 * response (behavior preserved).
	 */
	public function test_maybe_override_taxjar_tax_applies_override_to_wellformed_response() {
		add_filter( 'woocommerce_services_override_tax_rate', '__return_zero' );

		$resp   = $this->build_taxjar_tax_response();
		$result = $this->integration->maybe_override_taxjar_tax( $resp, array() );

		$this->assertSame( 0.0, $result->rate );
		$this->assertSame( 0.0, $result->breakdown->combined_tax_rate );
		$this->assertSame( 0.0, $result->breakdown->country_tax_rate );
		$this->assertSame( 0.0, $result->breakdown->shipping->combined_tax_rate );
		$this->assertSame( 0.0, $result->breakdown->shipping->country_tax_rate );

		$line_item = $result->breakdown->line_items[0];
		$this->assertSame( 0.0, $line_item->combined_tax_rate );
		$this->assertSame( 0.0, $line_item->country_tax_rate );
		$this->assertSame( 0.0, $line_item->country_tax_collectable );
		$this->assertSame( 0.0, $line_item->tax_collectable );
	}

	/**
	 * A third-party call to the public maybe_override_taxjar_tax() with two arguments
	 * gives the filter that body as both its third and fourth argument (WOOTAX-515).
	 */
	public function test_maybe_override_taxjar_tax_passes_body_as_sent_body() {
		$calls = array();
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body, $sent_body ) use ( &$calls ) {
				$calls[] = array( $body, $sent_body );
				return $rate;
			},
			10,
			4
		);

		$body = array( 'to_zip' => '81323' );
		$this->integration->maybe_override_taxjar_tax( $this->build_taxjar_tax_response(), $body );

		$this->assertSame( array( array( $body, $body ) ), $calls );
	}

	/**
	 * A null (or otherwise non-object) line item must not fatal; it is left
	 * untouched while valid line items are still overridden. Regression for the
	 * reported "Attempt to assign property on null" fatal (WOOTAX-74).
	 */
	public function test_maybe_override_taxjar_tax_survives_null_line_item() {
		add_filter( 'woocommerce_services_override_tax_rate', '__return_zero' );

		$resp                        = $this->build_taxjar_tax_response();
		$valid_line_item             = $resp->breakdown->line_items[0];
		$resp->breakdown->line_items = array( null, $valid_line_item );

		$result = $this->integration->maybe_override_taxjar_tax( $resp, array() );

		$this->assertSame( 0.0, $result->rate );
		$this->assertNull( $result->breakdown->line_items[0] );
		$this->assertSame( 0.0, $result->breakdown->line_items[1]->combined_tax_rate );
	}

	/**
	 * A response with no breakdown must not fatal. Regression for WOOTAX-74.
	 */
	public function test_maybe_override_taxjar_tax_survives_missing_breakdown() {
		add_filter( 'woocommerce_services_override_tax_rate', '__return_zero' );

		$resp = (object) array( 'rate' => 0.08 );

		$result = $this->integration->maybe_override_taxjar_tax( $resp, array() );

		$this->assertSame( 0.0, $result->rate );
		$this->assertObjectNotHasProperty( 'breakdown', $result );
	}

	/**
	 * A breakdown missing its shipping member must not fatal. Regression for WOOTAX-74.
	 */
	public function test_maybe_override_taxjar_tax_survives_missing_shipping() {
		add_filter( 'woocommerce_services_override_tax_rate', '__return_zero' );

		$resp = $this->build_taxjar_tax_response();
		unset( $resp->breakdown->shipping );

		$result = $this->integration->maybe_override_taxjar_tax( $resp, array() );

		$this->assertSame( 0.0, $result->rate );
		$this->assertSame( 0.0, $result->breakdown->combined_tax_rate );
	}

	/**
	 * With no override filter registered the response is returned unchanged.
	 */
	public function test_maybe_override_taxjar_tax_returns_unchanged_without_override() {
		$resp = $this->build_taxjar_tax_response();

		$result = $this->integration->maybe_override_taxjar_tax( $resp, array() );

		// The method mutates and returns the same handle, so identity alone proves
		// nothing — assert the individual fields are untouched at every level.
		$this->assertSame( $resp, $result );
		$this->assertSame( 0.08, $result->rate );
		$this->assertSame( 0.08, $result->breakdown->combined_tax_rate );
		$this->assertSame( 0.08, $result->breakdown->shipping->combined_tax_rate );
		$this->assertSame( 0.08, $result->breakdown->line_items[0]->combined_tax_rate );
	}

	/**
	 * A non-object tax node is returned unchanged rather than fataling.
	 *
	 * The override filter is what makes this reachable: with a filter that leaves
	 * the rate at 0 the method early-returns anyway, so only a filter returning a
	 * *different* rate drives execution as far as the `->rate` write. calculate_tax()
	 * validates the tax node so this cannot happen in-plugin, but the method is
	 * public and third-party callers are not bound by that guarantee.
	 *
	 * @dataProvider provide_non_object_tax_nodes
	 *
	 * @param mixed $tax_node Non-object value passed in place of the tax node.
	 */
	public function test_maybe_override_taxjar_tax_returns_non_object_unchanged( $tax_node ) {
		add_filter(
			'woocommerce_services_override_tax_rate',
			function () {
				return 0.15;
			}
		);

		$this->assertSame( $tax_node, $this->integration->maybe_override_taxjar_tax( $tax_node, array() ) );
	}

	/**
	 * Non-object values a third-party caller could pass as the tax node.
	 *
	 * @return array
	 */
	public function provide_non_object_tax_nodes() {
		return array(
			'null'   => array( null ),
			'false'  => array( false ),
			'array'  => array( array( 'rate' => 0.08 ) ),
			'string' => array( 'not a tax object' ),
		);
	}

	// -------------------------------------------------------------------------
	// Read seam — address tuple arity, empty-value representation, slashing
	// -------------------------------------------------------------------------

	/**
	 * Force the local-pickup branch of `append_base_address_to_customer_taxable_address()`
	 * and give the store a non-empty street.
	 *
	 * @param string $street Store street to report through `taxjar_store_settings`.
	 * @return void
	 */
	private function force_local_pickup_with_store_street( $street ) {
		// Since WC 11.2.2, a chosen rate only counts if the session lists it as offered.
		WC()->session->set( 'previous_shipping_methods', array( array( 'local_pickup:1' ) ) );
		WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );

		$this->store_settings_filter = function ( $settings ) use ( $street ) {
			$settings['street']   = $street;
			$settings['city']     = 'Homestead';
			$settings['postcode'] = '33033';
			return $settings;
		};
		add_filter( 'taxjar_store_settings', $this->store_settings_filter );
	}

	/**
	 * Undo `force_local_pickup_with_store_street()`.
	 *
	 * @return void
	 */
	private function reset_local_pickup_with_store_street() {
		WC()->session->set( 'chosen_shipping_methods', array() );
		WC()->session->set( 'previous_shipping_methods', null );

		if ( $this->store_settings_filter ) {
			remove_filter( 'taxjar_store_settings', $this->store_settings_filter );
			$this->store_settings_filter = null;
		}
	}

	/**
	 * `append_base_address_to_customer_taxable_address()` must not change the length
	 * of the tuple it was handed.
	 *
	 * WooCommerce core fires `woocommerce_customer_taxable_address` with a **four**
	 * element tuple (`WC_Customer::get_taxable_address()` — no street), and
	 * `WC_Tax::get_rates_from_location()` gates on `count( $location ) === 4` with a
	 * strict comparison. Returning five elements there makes core skip
	 * `WC_Tax::find_rates()` entirely and hand back an empty rate set.
	 *
	 * That is exactly what happens today on a local-pickup checkout: the callback
	 * substitutes the store street into the empty slot, which flips the return from
	 * four elements to five. The plugin's own `allow_street_address_for_matched_rates()`
	 * override happens to paper over it for `woocommerce_matched_rates` consumers, but
	 * every other caller of `WC_Tax::get_rates()` sees zero rates.
	 */
	public function test_append_base_address_preserves_four_element_core_tuple() {
		$this->force_local_pickup_with_store_street( '1 Store Street' );

		try {
			$address = $this->integration->append_base_address_to_customer_taxable_address(
				array( 'US', 'FL', '33030', 'Miami' )
			);
		} finally {
			$this->reset_local_pickup_with_store_street();
		}

		$this->assertCount(
			4,
			$address,
			'WC_Tax::get_rates_from_location() requires exactly 4 elements; returning 5 makes core return an empty rate set.'
		);

		/*
		 * The arity assertion above only means something while the local-pickup base
		 * substitution actually runs. If it stops running — a session not started under
		 * a different bootstrap, another test leaving `woocommerce_apply_base_tax_for_local_pickup`
		 * filtered false, a change in `wc_get_chosen_shipping_method_ids()` semantics —
		 * then `$street` stays empty, and the pre-fix implementation returned four
		 * elements too. The test would keep passing against the very defect it exists to
		 * catch.
		 *
		 * Asserting the substituted values makes that failure loud instead of silent: the
		 * store postcode and city (33033 / HOMESTEAD) are observable proof the branch was
		 * taken, and neither matches the customer values fed in (33030 / Miami).
		 */
		$this->assertSame(
			array( 'US', 'FL', '33033', 'HOMESTEAD' ),
			$address,
			'The local-pickup base substitution did not run, so the arity assertion above is vacuous.'
		);
	}

	/**
	 * The mirror of the above: a five-element tuple in must stay five elements out.
	 *
	 * `WC_Connect_TaxJar_Integration::get_taxable_address()` fires the same filter with
	 * a five-element tuple and `get_address()` reads index `[4]` off the result. Dropping
	 * the trailing element whenever the street is empty means the plugin's own contract
	 * silently changes arity based on the data, which is what allows a populated street to
	 * be lost when the tuple is rebuilt downstream.
	 */
	public function test_append_base_address_preserves_five_element_plugin_tuple() {
		$address = $this->integration->append_base_address_to_customer_taxable_address(
			array( 'US', 'FL', '33030', 'Miami', '' )
		);

		$this->assertCount( 5, $address, 'A 5-tuple in must stay a 5-tuple out — get_address() reads index [4].' );
		$this->assertSame( '', $address[4] );
	}

	/**
	 * Without local pickup, core's four-element tuple passes through unchanged.
	 *
	 * This is the most common core path: no substitution runs and the callback
	 * must behave as a no-op.
	 */
	public function test_append_base_address_passes_through_core_tuple_without_local_pickup() {
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );

		$address = $this->integration->append_base_address_to_customer_taxable_address(
			array( 'US', 'FL', '33030', 'Miami' )
		);

		$this->assertSame( array( 'US', 'FL', '33030', 'Miami' ), $address );
	}

	/**
	 * A malformed short tuple is padded up to the four fields every consumer reads.
	 */
	public function test_append_base_address_pads_short_tuple_to_four_elements() {
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );

		$address = $this->integration->append_base_address_to_customer_taxable_address(
			array( 'US', 'FL', '33030' )
		);

		$this->assertSame( array( 'US', 'FL', '33030', '' ), $address );
	}

	/**
	 * Anything past the street slot is dropped: the output is clamped to five
	 * elements even when an earlier callback appended a sixth.
	 */
	public function test_append_base_address_clamps_long_tuple_to_five_elements() {
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );

		$address = $this->integration->append_base_address_to_customer_taxable_address(
			array( 'US', 'FL', '33030', 'Miami', '123 Ocean Drive', 'extra' )
		);

		$this->assertSame( array( 'US', 'FL', '33030', 'Miami', '123 Ocean Drive' ), $address );
	}

	/**
	 * A populated street survives the round trip untouched.
	 *
	 * Note: this is a behavior pin, not one of the defect reproductions. The
	 * pre-fix code also passed it, since a populated street already returned a
	 * five-element tuple with the street intact.
	 */
	public function test_append_base_address_keeps_populated_street() {
		$address = $this->integration->append_base_address_to_customer_taxable_address(
			array( 'US', 'FL', '33030', 'Miami', '123 Ocean Drive' )
		);

		$this->assertCount( 5, $address );
		$this->assertSame( '123 Ocean Drive', $address[4] );
	}

	/**
	 * `get_address()` and `get_backend_address()` must represent an empty field the
	 * same way.
	 *
	 * Both feed `calculate_tax()`, which builds the TaxJar request body straight from
	 * these values — so the two paths currently put different JSON on the wire for the
	 * same empty input: the cart path sends `false`, the admin-recalculate path sends
	 * `""`. `Address::to_legacy_options()` is the single source of that decision.
	 */
	public function test_read_seam_uses_one_empty_value_representation() {
		// WC()->customer is a singleton that outlives this test; restore it below.
		$original_shipping = array(
			'country'  => WC()->customer->get_shipping_country(),
			'state'    => WC()->customer->get_shipping_state(),
			'postcode' => WC()->customer->get_shipping_postcode(),
			'city'     => WC()->customer->get_shipping_city(),
			'address'  => WC()->customer->get_shipping_address(),
		);

		WC()->customer->set_shipping_country( 'US' );
		WC()->customer->set_shipping_state( 'FL' );
		WC()->customer->set_shipping_postcode( '33033' );
		WC()->customer->set_shipping_city( '' );
		WC()->customer->set_shipping_address( '' );

		$_POST['country']  = 'US';
		$_POST['state']    = 'FL';
		$_POST['postcode'] = '33033';
		$_POST['city']     = '';
		$_POST['street']   = '';

		try {
			$frontend = $this->invoke_protected_method( 'get_address', array( 'shipping' ) );
			$backend  = $this->invoke_protected_method( 'get_backend_address' );
		} finally {
			unset( $_POST['country'], $_POST['state'], $_POST['postcode'], $_POST['city'], $_POST['street'] );

			WC()->customer->set_shipping_country( $original_shipping['country'] );
			WC()->customer->set_shipping_state( $original_shipping['state'] );
			WC()->customer->set_shipping_postcode( $original_shipping['postcode'] );
			WC()->customer->set_shipping_city( $original_shipping['city'] );
			WC()->customer->set_shipping_address( $original_shipping['address'] );
		}

		$this->assertSame(
			$frontend['to_city'],
			$backend['to_city'],
			'Cart and admin-recalculate paths disagree on how an empty city is represented.'
		);
		$this->assertSame(
			$frontend['to_street'],
			$backend['to_street'],
			'Cart and admin-recalculate paths disagree on how an empty street is represented.'
		);
		$this->assertFalse( $backend['to_city'] );
		$this->assertFalse( $backend['to_street'] );
	}

	/**
	 * `get_backend_address()` must unslash `$_POST` before sanitizing it.
	 *
	 * WordPress slashes every superglobal, and `wc_clean()` sanitizes without
	 * unslashing. So an apostrophe in an admin order address arrives as `O\'Brien`
	 * and is passed through verbatim — into the TaxJar request body and, via
	 * `create_or_update_tax_rate()`, into the `wp_woocommerce_tax_rates` city column,
	 * where it can never match the unslashed value the cart path stores.
	 */
	public function test_get_backend_address_unslashes_post_values() {
		$_POST['country'] = 'US';
		$_POST['state']   = 'FL';
		$_POST['city']    = "O\\'Brien";
		$_POST['street']  = "123 O\\'Malley Way";

		try {
			$address = $this->invoke_protected_method( 'get_backend_address' );
		} finally {
			unset( $_POST['country'], $_POST['state'], $_POST['city'], $_POST['street'] );
		}

		$this->assertSame( "O'Brien", $address['to_city'], 'Backend city retained the WordPress-added slash.' );
		$this->assertSame( "123 O'Malley Way", $address['to_street'], 'Backend street retained the WordPress-added slash.' );
	}

	/**
	 * Run calculate_backend_totals() the way the Recalculate button does and return
	 * the street it handed to calculate_tax().
	 *
	 * @param WC_Order $order         Saved order.
	 * @param array    $post          Request body, unslashed.
	 * @param string   $tax_based_on  The `woocommerce_tax_based_on` setting.
	 * @return string|false
	 */
	private function backend_street_sent_for( $order, $post, $tax_based_on ) {
		$captured    = null;
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_tax', '_log' ) )
			->getMock();
		$integration->method( 'calculate_tax' )->willReturnCallback(
			function ( $options ) use ( &$captured ) {
				$captured = $options;
				return array( 'rate_ids' => array() );
			}
		);

		$original_post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$original_based = get_option( 'woocommerce_tax_based_on' );
		$_POST          = wp_slash( $post );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );

		try {
			$integration->calculate_backend_totals( $order->get_id() );
		} finally {
			$_POST = $original_post;
			update_option( 'woocommerce_tax_based_on', $original_based );
		}

		$this->assertNotNull( $captured, 'calculate_backend_totals() did not call calculate_tax().' );

		return $captured['to_street'];
	}

	/**
	 * An order saved with a shipping and a billing address in the same ZIP, on
	 * different streets, so the test can tell which side a street came from.
	 *
	 * @param bool $with_shipping Whether the order has a shipping address.
	 * @return WC_Order
	 */
	private function create_order_for_backend_street( $with_shipping = true ) {
		$order = new WC_Order();
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'CO' );
		$order->set_billing_postcode( '81323' );
		$order->set_billing_city( 'Dolores' );
		$order->set_billing_address_1( '400 Central Ave' );
		if ( $with_shipping ) {
			$order->set_shipping_country( 'US' );
			$order->set_shipping_state( 'CO' );
			$order->set_shipping_postcode( '81323' );
			$order->set_shipping_city( 'Dolores' );
			$order->set_shipping_address_1( '18680 Highway 145' );
		}
		$order->save();

		return $order;
	}

	/**
	 * Core's Recalculate request without our script: the four fields, no `street` key.
	 *
	 * @return array
	 */
	private function recalculate_post_without_street() {
		return array(
			'country'  => 'US',
			'state'    => 'CO',
			'postcode' => '81323',
			'city'     => 'Dolores',
		);
	}

	/**
	 * When the order-screen script did not add `street`, the saved street of the
	 * address core posted is sent, so TaxJar does not rate the ZIP alone.
	 */
	public function test_backend_totals_uses_saved_shipping_street_when_script_did_not_send_one() {
		$order = $this->create_order_for_backend_street();

		$this->assertSame( '18680 Highway 145', $this->backend_street_sent_for( $order, $this->recalculate_post_without_street(), 'shipping' ) );
	}

	/**
	 * With no shipping country, core posts the billing fields, so the billing street
	 * is the one that belongs to them.
	 */
	public function test_backend_totals_uses_saved_billing_street_when_order_has_no_shipping_address() {
		$order = $this->create_order_for_backend_street( false );

		$this->assertSame( '400 Central Ave', $this->backend_street_sent_for( $order, $this->recalculate_post_without_street(), 'shipping' ) );
	}

	/**
	 * The posted fields are cleaned before the compare, so the saved ones must be too.
	 * A saved postcode with a double space still matches itself coming back from the form.
	 */
	public function test_backend_totals_matches_a_saved_address_that_cleaning_changes() {
		$order = $this->create_order_for_backend_street( false );
		$order->set_billing_postcode( '81323  1234' );
		$order->save();
		$post             = $this->recalculate_post_without_street();
		$post['postcode'] = '81323  1234';

		$this->assertSame( '400 Central Ave', $this->backend_street_sent_for( $order, $post, 'shipping' ) );
	}

	/**
	 * Only the side core read from counts. Taxes based on billing, the billing
	 * address was edited without saving, and the posted fields happen to equal the
	 * saved shipping address: the shipping street does not belong to this request.
	 */
	public function test_backend_totals_does_not_borrow_the_street_from_the_other_side() {
		$order = $this->create_order_for_backend_street();
		$order->set_billing_postcode( '80120' );
		$order->save();

		$this->assertFalse( $this->backend_street_sent_for( $order, $this->recalculate_post_without_street(), 'billing' ) );
	}

	/**
	 * The merchant changed the ZIP without saving the order. The saved street is from
	 * the old address, and a new ZIP with an old street is worse than no street.
	 */
	public function test_backend_totals_sends_no_street_when_the_address_was_edited_without_saving() {
		$order            = $this->create_order_for_backend_street();
		$post             = $this->recalculate_post_without_street();
		$post['postcode'] = '81321';

		$this->assertFalse( $this->backend_street_sent_for( $order, $post, 'shipping' ) );
	}

	/**
	 * A street the form posted empty is what the merchant has on screen. It is not
	 * replaced by the saved one.
	 */
	public function test_backend_totals_keeps_a_street_posted_empty() {
		$order          = $this->create_order_for_backend_street();
		$post           = $this->recalculate_post_without_street();
		$post['street'] = '';

		$this->assertFalse( $this->backend_street_sent_for( $order, $post, 'shipping' ) );
	}

	/**
	 * A posted street always wins over the saved one.
	 */
	public function test_backend_totals_keeps_a_posted_street() {
		$order          = $this->create_order_for_backend_street();
		$post           = $this->recalculate_post_without_street();
		$post['street'] = '1 Edited St';

		$this->assertSame( '1 Edited St', $this->backend_street_sent_for( $order, $post, 'shipping' ) );
	}

	// -------------------------------------------------------------------------
	// Request seam — the address that gets validated must be the address that
	// gets sent.
	// -------------------------------------------------------------------------

	/**
	 * A plain US:CA store.
	 *
	 * @return array
	 */
	private function default_store_settings() {
		return array(
			'street'   => '1 Store Way',
			'city'     => 'Beverly Hills',
			'state'    => 'CA',
			'country'  => 'US',
			'postcode' => '90210',
		);
	}

	/**
	 * Options for an in-state destination, so `calculate_tax()` runs past the
	 * cross-state no-nexus gate and actually assembles a request.
	 *
	 * @return array
	 */
	private function in_state_options() {
		return array(
			'to_country'      => 'US',
			'to_state'        => 'CA',
			'to_zip'          => '94103',
			'to_city'         => 'San Francisco',
			'to_street'       => '1 Market St',
			'shipping_amount' => 0,
			'line_items'      => array(
				array(
					'id'         => 'test-item',
					'quantity'   => 1,
					'unit_price' => '25.00',
				),
			),
		);
	}

	/**
	 * Point the store address at an arbitrary value for one test.
	 *
	 * Uses the public `taxjar_store_settings` filter rather than options, so nothing
	 * leaks into global state.
	 *
	 * @param array $settings Store settings shape `{street, city, state, country, postcode}`.
	 * @return callable The registered filter, for removal.
	 */
	private function force_store_settings( array $settings ) {
		$filter = function () use ( $settings ) {
			return $settings;
		};

		add_filter( 'taxjar_store_settings', $filter, 99 );

		return $filter;
	}

	/**
	 * Run `calculate_tax()` against an API client that intercepts the proxy call, and
	 * return the decoded JSON body that would have gone to TaxJar.
	 *
	 * This is the only seam that shows the finished request: the
	 * `woocommerce_taxjar_nexus_address` filter fires before `nexus_addresses` is
	 * written, so a body captured there is always incomplete. Returning a `WP_Error`
	 * ends the call cleanly — `calculate_tax()` logs and returns false, and no
	 * transient is written.
	 *
	 * @param array         $options      Options passed to `calculate_tax()`.
	 * @param callable|null $nexus_filter Optional `woocommerce_taxjar_nexus_address` callback.
	 * @param array|null    $store        Store settings override; defaults to a US:CA store.
	 * @return array|null Decoded request body, or null if no request was attempted.
	 */
	private function capture_taxjar_request_json( array $options, $nexus_filter = null, $store = null ) {
		$sent = null;

		$this->captured_taxjar_errors = array();

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback(
			function ( $path, $args ) use ( &$sent ) {
				$sent = $args['body'];

				return new WP_Error( 'test_intercepted', 'Request intercepted by the test.' );
			}
		);

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();
		$logger->method( 'error' )->willReturnCallback(
			function ( $message ) {
				$this->captured_taxjar_errors[] = (string) $message;
			}
		);
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		// A real notifier rather than a mock: `clear_notices()` is static, which a mock
		// cannot stand in for.
		$notifier = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );

		$integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, $notifier );

		$was_vat_exempt = WC()->customer->is_vat_exempt();

		// Everything that touches shared state happens inside the try, so a throw
		// anywhere leaves no filter and no customer flag behind.
		try {
			$store_filter = $this->force_store_settings( null === $store ? $this->default_store_settings() : $store );
			if ( is_callable( $nexus_filter ) ) {
				add_filter( 'woocommerce_taxjar_nexus_address', $nexus_filter, 10, 2 );
			}
			WC()->customer->set_is_vat_exempt( false );

			$integration->calculate_tax( $options );
		} finally {
			if ( is_callable( $nexus_filter ) ) {
				remove_filter( 'woocommerce_taxjar_nexus_address', $nexus_filter, 10 );
			}
			if ( isset( $store_filter ) ) {
				remove_filter( 'taxjar_store_settings', $store_filter, 99 );
			}
			WC()->customer->set_is_vat_exempt( $was_vat_exempt );
		}

		return null === $sent ? null : json_decode( $sent, true );
	}

	/**
	 * Error notices the integration queued for the shopper.
	 *
	 * @return array
	 */
	private function queued_error_notices() {
		$notices = WC()->session->get( Automattic\WCServices\StoreNotices\StoreNoticesNotifier::WC_SESSION_KEY, array() );

		return $notices['error'] ?? array();
	}

	/**
	 * A store with no ZIP code must not block checkout with an error about the shopper's ZIP.
	 *
	 * The store ZIP is the merchant's setting. The request is still stopped, but the error is
	 * logged instead of shown, so the order goes through.
	 */
	public function test_missing_store_zip_is_logged_and_does_not_block_checkout() {
		WC()->session->set( Automattic\WCServices\StoreNotices\StoreNoticesNotifier::WC_SESSION_KEY, array() );
		$store             = $this->default_store_settings();
		$store['postcode'] = '';

		$body = $this->capture_taxjar_request_json( $this->in_state_options(), null, $store );

		$this->assertNull( $body, 'A store with no ZIP was sent to TaxJar.' );
		$this->assertSame( array(), $this->queued_error_notices() );
		$this->assertNotEmpty( preg_grep( '/Country store is set to US but the zip code has incorrect format/', $this->captured_taxjar_errors ) );
	}

	/**
	 * A malformed shopper ZIP is still shown to the shopper, not logged.
	 */
	public function test_malformed_destination_zip_is_still_shown_to_the_shopper() {
		WC()->session->set( Automattic\WCServices\StoreNotices\StoreNoticesNotifier::WC_SESSION_KEY, array() );
		$options           = $this->in_state_options();
		$options['to_zip'] = '9410A';

		$body = $this->capture_taxjar_request_json( $options );

		$this->assertNull( $body );
		$this->assertStringContainsString( 'is not formatted correctly', wp_json_encode( $this->queued_error_notices() ) );
		$this->assertEmpty( preg_grep( '/zip code has incorrect format/', $this->captured_taxjar_errors ) );
	}

	/**
	 * A comma-separated store postcode must be reduced to its first segment, exactly
	 * as the destination postcode already is.
	 *
	 * `calculate_tax()` applied `explode( ',', ... )` to `to_zip` but never to
	 * `from_zip`, so a store postcode entered as a list reached
	 * `validate_taxjar_request()` intact, failed `WC_Validation::is_postcode()`, and
	 * aborted the calculation before any request was made — while the identical
	 * customer-supplied value was handled.
	 */
	public function test_store_postcode_comma_list_is_reduced_like_the_destination() {
		$store             = $this->default_store_settings();
		$store['postcode'] = '90210, 90211';

		$body = $this->capture_taxjar_request_json( $this->in_state_options(), null, $store );

		$this->assertIsArray( $body, 'A comma-separated store postcode aborted the request instead of being reduced.' );
		$this->assertSame( '90210', $body['nexus_addresses'][0]['zip'] );

		// And again with the nexus address disabled, so the `from_*` fields are what
		// actually carries the store postcode onto the wire.
		$without_nexus = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			'__return_false',
			$store
		);

		$this->assertIsArray( $without_nexus, 'A comma-separated store postcode aborted the request instead of being reduced.' );
		$this->assertArrayNotHasKey( 'nexus_addresses', $without_nexus );
		$this->assertSame( '90210', $without_nexus['from_zip'] );
	}

	/**
	 * `get_address_parts()` must report the postcodes the body actually carries.
	 *
	 * It upper-cased them before handing them to `validate_taxjar_request()`, so the
	 * value that was validated was not the value that was sent. Country and state are
	 * a different case: they are compared against the literal `'US'` and against each
	 * other, and this is reachable from the public `validate_taxjar_request()` with a
	 * hand-built body, so those stay normalized.
	 */
	public function test_get_address_parts_reports_postcodes_verbatim() {
		$body = array(
			'from_country' => 'CA',
			'from_state'   => 'ON',
			'from_zip'     => 'k1a 0b1',
			'to_country'   => 'ca',
			'to_state'     => 'on',
			'to_zip'       => 'm5v 3l9',
		);

		$parts = $this->invoke_protected_method( 'get_address_parts', array( $body ) );

		$this->assertSame( 'k1a 0b1', $parts['from_zip'], 'from_zip was validated in a different case than it is sent.' );
		$this->assertSame( 'm5v 3l9', $parts['to_zip'], 'to_zip was validated in a different case than it is sent.' );
		$this->assertSame( 'CA', $parts['to_country'], 'Country is compared against a literal and must stay normalized.' );
		$this->assertSame( 'ON', $parts['to_state'], 'State is compared against from_state and must stay normalized.' );
	}

	/**
	 * `validate_taxjar_request()` is public and accepts any hand-built body, so the
	 * verbatim-postcode contract has to hold through it, not just through the
	 * private projection.
	 */
	public function test_validate_taxjar_request_handles_a_hand_built_body() {
		$body = array(
			'from_country' => 'US',
			'from_state'   => 'CA',
			'from_zip'     => '90210',
			'to_country'   => 'US',
			'to_state'     => 'CA',
			'to_zip'       => '94103',
		);

		$this->assertTrue(
			$this->integration->validate_taxjar_request( wp_json_encode( $body ) ),
			'A well-formed US body failed public validation.'
		);

		unset( $body['from_country'] );

		$this->assertFalse(
			$this->integration->validate_taxjar_request( wp_json_encode( $body ) ),
			'A body without an origin country passed public validation.'
		);
	}

	/**
	 * Destination fields the caller omitted reach the body as empty strings.
	 *
	 * The body is built from the value object, which types every field as a string.
	 * `to_city` and `to_street` were sent as `null` when absent from the options;
	 * `""` is the new wire value, and the changed JSON shifts the md5 transient
	 * key, turning over one cache generation.
	 */
	public function test_omitted_destination_fields_are_sent_as_empty_strings() {
		$options = $this->in_state_options();
		unset( $options['to_city'], $options['to_street'] );

		$body = $this->capture_taxjar_request_json( $options );

		$this->assertIsArray( $body, 'Omitting optional destination fields aborted the request.' );
		$this->assertSame( '', $body['to_city'] );
		$this->assertSame( '', $body['to_street'] );
	}

	/**
	 * A nexus address whose required field is present but blank must be rejected, so
	 * the request falls back to the store address.
	 *
	 * The old schema check skipped any field that was present-but-empty, so
	 * `array( 'country' => '' )` passed validation, replaced the `from_*` fields, and
	 * then failed the "From country is missing" gate — aborting a calculation that
	 * would have succeeded had the nexus simply been dropped.
	 */
	public function test_blank_required_nexus_field_falls_back_instead_of_aborting() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['country'] = '';

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A blank nexus country aborted the request instead of falling back to the store address.' );
		$this->assertArrayNotHasKey( 'nexus_addresses', $body, 'An invalid nexus address was forwarded.' );
		$this->assertSame( 'US', $body['from_country'] );
		$this->assertNotEmpty(
			preg_grep( '/Nexus Address ERRORS/', $this->captured_taxjar_errors ),
			'The rejected nexus address was dropped without logging an error.'
		);
	}

	/**
	 * A nexus address is validated in the same shape it is sent.
	 *
	 * The schema requires an upper-case country code, so a filter returning `'us'`
	 * used to be discarded silently. Normalizing before validating accepts it and
	 * sends the normalized value, so "what was checked" and "what was sent" are the
	 * same string.
	 */
	public function test_nexus_address_is_sent_in_the_shape_it_was_validated() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['country'] = 'us';
				$nexus_address['state']   = 'ca';

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A lower-case nexus country aborted the request.' );
		$this->assertArrayHasKey(
			'nexus_addresses',
			$body,
			'A lower-case country from the filter was dropped instead of being normalized.'
		);
		$this->assertSame( 'US', $body['nexus_addresses'][0]['country'] );
		$this->assertSame( 'CA', $body['nexus_addresses'][0]['state'] );
	}

	/**
	 * Keys the filter added that the value object does not know about must survive.
	 *
	 * `woocommerce_taxjar_nexus_address` is documented as array-in / array-or-false-out.
	 * This passed before the change too — it is a guard against the new normalization
	 * turning that contract into a whitelist, not a demonstration of a fixed bug.
	 */
	public function test_nexus_address_passes_through_unknown_keys() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['custom_key'] = 'kept';

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A nexus address with an unknown key aborted the request.' );
		$this->assertArrayHasKey( 'nexus_addresses', $body );
		$this->assertSame( 'kept', $body['nexus_addresses'][0]['custom_key'] );
	}

	/**
	 * A key the filter removed must stay removed.
	 *
	 * Normalisation writes back only the keys the filter kept. Merging the full
	 * normalised shape instead would resurrect a removed key as a blank string, so
	 * a filter that unset `street` would start sending `"street": ""`.
	 */
	public function test_nexus_key_removed_by_filter_is_not_resurrected() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				unset( $nexus_address['street'] );

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'Removing an optional nexus key aborted the request.' );
		$this->assertArrayHasKey( 'nexus_addresses', $body );
		$this->assertArrayNotHasKey(
			'street',
			$body['nexus_addresses'][0],
			'A key the filter removed was resurrected as a blank string.'
		);
	}

	/**
	 * A non-scalar field must be rejected rather than coerced.
	 *
	 * The old schema check rejected non-strings outright. The value object casts every
	 * field to string instead, so without an explicit guard an array would trigger an
	 * array-to-string conversion and be sent as the literal `"Array"`. This passed
	 * before the change too — it pins behaviour across the migration rather than
	 * demonstrating a fixed bug.
	 */
	public function test_non_scalar_nexus_field_is_rejected() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['city'] = array( 'Beverly Hills' );

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A non-scalar nexus field aborted the request instead of falling back.' );
		$this->assertArrayNotHasKey( 'nexus_addresses', $body, 'A nexus address with a non-scalar field was forwarded.' );
		$this->assertNotEmpty(
			preg_grep( '/Nexus Address ERRORS/', $this->captured_taxjar_errors ),
			'The rejected nexus address was dropped without logging an error.'
		);
	}

	/**
	 * A numeric nexus postcode is accepted and sent as a string.
	 *
	 * The old schema rejected every non-string; the scalar guard deliberately lets
	 * numbers through and the value object casts them. This pins the accept side of
	 * that delta — the reject side is covered by the boolean and array tests.
	 */
	public function test_numeric_nexus_postcode_is_accepted() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['zip'] = 90210;

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A numeric nexus postcode aborted the request.' );
		$this->assertArrayHasKey(
			'nexus_addresses',
			$body,
			'A numeric nexus postcode was rejected instead of being cast to a string.'
		);
		$this->assertSame( '90210', $body['nexus_addresses'][0]['zip'] );
	}

	/**
	 * City and street normalisation applies to the assembled body.
	 *
	 * The value object strips semicolons and collapses whitespace in cities and
	 * trims streets. These values reach the wire and the md5 transient key, so the
	 * normalisation is part of the request contract, not an internal detail.
	 */
	public function test_body_fields_are_normalised_on_assembly() {
		$options              = $this->in_state_options();
		$options['to_city']   = 'San;  Francisco';
		$options['to_street'] = ' 1 Market St ';

		$store         = $this->default_store_settings();
		$store['city'] = 'Beverly;  Hills';

		$body = $this->capture_taxjar_request_json( $options, null, $store );

		$this->assertIsArray( $body, 'A city containing a semicolon aborted the request.' );
		$this->assertSame( 'San Francisco', $body['to_city'] );
		$this->assertSame( '1 Market St', $body['to_street'] );
		$this->assertSame( 'Beverly Hills', $body['nexus_addresses'][0]['city'] );
	}

	/**
	 * A boolean nexus field is rejected, not cast.
	 *
	 * `false` casts to `""` and `true` to `"1"`, either of which silently changes
	 * the origin TaxJar rates against. The old schema rejected non-strings
	 * outright; booleans keep that treatment while numeric postcodes are accepted.
	 */
	public function test_boolean_nexus_field_is_rejected() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['zip'] = false;

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A boolean nexus field aborted the request instead of falling back.' );
		$this->assertArrayNotHasKey(
			'nexus_addresses',
			$body,
			'A nexus address with a boolean field was forwarded.'
		);
		$this->assertNotEmpty(
			preg_grep( '/Nexus Address ERRORS/', $this->captured_taxjar_errors ),
			'The rejected nexus address was dropped without logging an error.'
		);
	}

	/**
	 * A non-scalar value under an unknown key must not reject the whole address.
	 *
	 * The non-scalar guard exists because the value object casts the fields it reads to
	 * string. Keys it does not read are never cast — they are merged back untouched —
	 * so they carry no conversion risk. Checking them anyway would make a single
	 * custom key holding an array discard the entire nexus address, silently swapping
	 * which nexus TaxJar is asked about.
	 */
	public function test_non_scalar_unknown_nexus_key_is_passed_through() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['meta'] = array( 'source' => 'erp' );

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A non-scalar value under an unknown nexus key aborted the request.' );
		$this->assertArrayHasKey(
			'nexus_addresses',
			$body,
			'A non-scalar value under an unknown key rejected the whole nexus address.'
		);
		$this->assertSame( array( 'source' => 'erp' ), $body['nexus_addresses'][0]['meta'] );
		$this->assertSame( 'US', $body['nexus_addresses'][0]['country'] );
	}

	/**
	 * A store outside the US keeps its own nexus address even with a blank state.
	 *
	 * `to_nexus_array()` always emits a `state` key, blank for a store with no base
	 * state configured. The old inline schema skipped blank fields, so that nexus
	 * always passed; `Address::validate()` fails a blank required field, so requiring
	 * state everywhere would newly reject the store's own nexus on every calculation.
	 * The US-only requirement prevents that regression.
	 *
	 * The provider mixes countries WooCommerce gives no states with ones it does.
	 * Both groups belong here: measured against the live TaxJar API, every one of
	 * them rates a blank-state nexus identically to a populated one, because only
	 * the US derives nexus from the origin state.
	 *
	 * @dataProvider provider_non_us_store_countries
	 *
	 * @param string $country   Two-letter country code.
	 * @param string $postcode  A postcode valid for that country.
	 * @param string $to_state  Destination state. Only CA needs one — `validate_taxjar_request()`
	 *                          requires a destination state for US and CA, which is a rule about
	 *                          where the customer is, not about the store's nexus.
	 */
	public function test_non_us_store_keeps_its_nexus_address_without_a_state( $country, $postcode, $to_state = '' ) {
		$store = array(
			'street'   => '1 Store Way',
			'city'     => 'Somewhere',
			'state'    => '',
			'country'  => $country,
			'postcode' => $postcode,
		);

		$options               = $this->in_state_options();
		$options['to_country'] = $country;
		$options['to_state']   = $to_state;
		$options['to_zip']     = $postcode;
		$options['to_city']    = 'Somewhere';

		$body = $this->capture_taxjar_request_json( $options, null, $store );

		$this->assertIsArray( $body, sprintf( 'A %s store aborted the tax calculation.', $country ) );
		$this->assertArrayHasKey(
			'nexus_addresses',
			$body,
			sprintf( 'The store nexus was rejected for %s, where TaxJar does not need an origin state.', $country )
		);
		$this->assertSame( $country, $body['nexus_addresses'][0]['country'] );
		$this->assertSame( '', $body['nexus_addresses'][0]['state'] );
	}

	/**
	 * Non-US TaxJar-supported countries, one row per behaviour class: a country
	 * WooCommerce gives no states, one it does, and CA, which needs a destination
	 * state to clear `validate_taxjar_request()` while the store's own state stays
	 * blank. Every row drives the same non-US branch, so more rows add runtime, not
	 * coverage.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provider_non_us_store_countries() {
		return array(
			// No states in WooCommerce.
			'GB' => array( 'GB', 'SW1A 1AA', '' ),

			// States in WooCommerce, but TaxJar rates from the destination anyway.
			'DE' => array( 'DE', '10117', '' ),

			// CA needs a destination state to clear `validate_taxjar_request()`; the
			// store's own state stays blank, which is what this test is about.
			'CA' => array( 'CA', 'M5H 2N2', 'ON' ),
		);
	}

	/**
	 * The US keeps the strict requirement, because there a blank state loses the tax.
	 *
	 * This is the one country the relaxation must not reach. US nexus is derived from
	 * the origin state, and TaxJar does not reject a blank one — it returns HTTP 200
	 * with `has_nexus: false` and zero tax, so an accepted blank-state US nexus is a
	 * silent under-collection. Rejecting it here falls back to the store's `from_*`
	 * address, which carries the real state.
	 *
	 * The old schema skipped blank fields, so this nexus was accepted, forwarded
	 * with a blank state, and the US cross-state gate then dropped the calculation
	 * without a request. This test fails on the base branch for that reason.
	 */
	public function test_blank_state_is_still_rejected_for_a_us_nexus() {
		$body = $this->capture_taxjar_request_json(
			$this->in_state_options(),
			function ( $nexus_address ) {
				$nexus_address['state'] = '';

				return $nexus_address;
			}
		);

		$this->assertIsArray( $body, 'A blank nexus state aborted the request instead of falling back.' );
		$this->assertArrayNotHasKey(
			'nexus_addresses',
			$body,
			'A US nexus address with a blank state was forwarded.'
		);
		$this->assertNotEmpty(
			preg_grep( '/Nexus Address ERRORS/', $this->captured_taxjar_errors ),
			'The rejected nexus address was dropped without logging an error.'
		);
	}

	/*
	 * ─────────────────────── Rate-table seam: characterization ───────────────────────
	 *
	 * Golden master for `create_or_update_tax_rate()` and
	 * `allow_street_address_for_matched_rates()` — the write and read ends of the
	 * `wp_woocommerce_tax_rates` round trip.
	 *
	 * These tests were written *before* the seam was migrated onto the address value
	 * object, and they pin the observable contract that migration must not change:
	 * given a `$location`, which columns land in the rate row, which `location_code`
	 * rows land beside it, and — the part that matters — whether calling the method a
	 * second time with the same address reuses the row or inserts a duplicate.
	 *
	 * Duplicate rate rows are the failure mode this seam produces when the value
	 * written and the value looked up diverge. It is silent: taxes are still charged
	 * at the right rate, so nothing surfaces until `wp_woocommerce_tax_rates` has
	 * grown a row per checkout. Every case below therefore calls twice and asserts on
	 * the row delta, not just on the stored values.
	 *
	 * Cases that duplicate *today* are marked in the provider. They are pinned as-is
	 * so the fix is visible as a deliberate change to this file rather than as an
	 * unexplained diff in behaviour.
	 */

	/**
	 * Empty both tax-rate tables so a characterization case starts from a known state.
	 *
	 * `DELETE` rather than `TRUNCATE` on purpose: the WP test case wraps each test in a
	 * transaction, and `TRUNCATE` forces an implicit commit in MySQL, which would leak
	 * the test's writes past the rollback.
	 *
	 * The cache-group invalidation is required, not hygiene — `WC_Tax::find_rates()`
	 * memoises through `wp_cache_get()`, and deleting rows behind its back leaves it
	 * answering from a cache that no longer matches the table.
	 */
	private function reset_tax_rate_tables() {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Number of rows currently in `wp_woocommerce_tax_rates`.
	 *
	 * @return int
	 */
	private function count_tax_rate_rows() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Snapshot the persisted shape of one tax rate: the identity columns plus every
	 * `location_code` written beside it.
	 *
	 * @param int $rate_id Tax rate id.
	 * @return array{country: string, state: string, name: string, priority: int, rate: string, postcodes: string[], cities: string[]}
	 */
	private function tax_rate_snapshot( $rate_id ) {
		global $wpdb;

		$rate_id = (int) $rate_id;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT tax_rate_country, tax_rate_state, tax_rate_name, tax_rate_priority, tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id = %d", $rate_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$codes_of = function ( $type ) use ( $wpdb, $rate_id ) {
			$codes = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT location_code FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id = %d AND location_type = %s ORDER BY location_code", $rate_id, $type ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);

			return array_map( 'strval', $codes );
		};

		return array(
			'country'   => (string) $row['tax_rate_country'],
			'state'     => (string) $row['tax_rate_state'],
			'name'      => (string) $row['tax_rate_name'],
			'priority'  => (int) $row['tax_rate_priority'],
			'rate'      => (string) $row['tax_rate'],
			'postcodes' => $codes_of( 'postcode' ),
			'cities'    => $codes_of( 'city' ),
		);
	}

	/**
	 * Address shapes the rate-table seam has to survive, with the row behaviour each
	 * one produces.
	 *
	 * `duplicates` records whether a second call with the *same* address inserts a
	 * second row instead of reusing the first. `matched` records whether
	 * `allow_street_address_for_matched_rates()` — a *different* reader, on a
	 * different core path — can find the row that `create_or_update_tax_rate()` just
	 * wrote.
	 *
	 * Both are now `false`/`true` for every case, which is the point: one address in,
	 * one row, visible to both readers. Three cases reached that state by being fixed,
	 * and their notes say what used to happen and why. Keep the flags rather than
	 * asserting unconditionally — a case that regresses should fail with the shape of
	 * the regression visible, and a new address shape can be added with whatever
	 * behaviour it actually has.
	 *
	 * @return array<string, array{0: array, 1: string, 2: array}>
	 */
	public function provide_rate_table_round_trips() {
		return array(
			// Baseline. Nothing exotic; establishes that the round trip closes at all.
			'plain US address'                 => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033',
					'to_city'    => 'Homestead',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			/*
			 * A1 in the program plan — "written normalised, read raw" — is real but
			 * NOT reachable. The write applies `wc_normalize_postcode()`, which strips
			 * the hyphen; the read passes the postcode through untouched. It matches
			 * anyway because `WC_Tax::find_rates()` applies the identical
			 * `wc_normalize_postcode( wc_clean( … ) )` to its own argument before
			 * querying. Core reconciles the divergence for us.
			 */
			'ZIP+4 destination'                => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033-1234',
					'to_city'    => 'Homestead',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '330331234' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			/*
			 * A comma-list postcode used to be stored whole (`33033,33034`) and looked
			 * up whole, so it round-tripped — but against a location_code matching no
			 * real ZIP, and one the TaxJar request never carried: the request body has
			 * taken the first segment since the request seam moved onto the value
			 * object. The rate row is now keyed by the segment the rate was quoted for.
			 */
			'comma-list postcode'              => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033, 33034',
					'to_city'    => 'Homestead',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			/*
			 * A2's casing half is masked: core upper-cases the city on the write
			 * (`format_tax_rate_city()`) and again inside the lookup SQL, so the
			 * plugin's own asymmetric `strtoupper()` cannot be observed here.
			 */
			'lower-case city'                  => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033',
					'to_city'    => 'homestead',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			// Same story for country/state: core upper-cases both ends.
			'lower-case country and state'     => array(
				array(
					'to_country' => 'us',
					'to_state'   => 'fl',
					'to_zip'     => '33033',
					'to_city'    => 'Homestead',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			// WOOTAX-19's case, already fixed; kept here so the seam migration cannot regress it.
			'semicolon city'                   => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033',
					'to_city'    => 'Casse;Berry',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'CASSE BERRY' ),
				),
			),

			/*
			 * A3, and it is not what the program plan describes. The plan has the
			 * state "stripped for find_rates but stored un-stripped"; measured, core
			 * stores it *more* aggressively than we look it up. `prepare_tax_rate()`
			 * pushes `tax_rate_state` through `sanitize_key()` before formatting it,
			 * so `'N Y'` lands in the column as `'NY'`.
			 *
			 * That accident is what used to make this case round-trip: the plugin's
			 * `str_replace( ' ', '' )` on the lookup happened to agree with
			 * `sanitize_key()` for a space, and only for a space. See the next case
			 * for what happened when they disagreed.
			 *
			 * `matched` was false before the seam moved onto the value object —
			 * `allow_street_address_for_matched_rates()` did no state normalisation at
			 * all, looked up `'N Y'`, and found nothing. Both readers now derive the
			 * state the same way, so both find the row.
			 */
			'state containing a space'         => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'N Y',
					'to_zip'     => '10001',
					'to_city'    => 'New York',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'NY',
					'postcodes'  => array( '10001' ),
					'cities'     => array( 'NEW YORK' ),
				),
			),

			/*
			 * The same divergence, where space-stripping was not enough.
			 * `sanitize_key()` drops the periods too, so the row was stored as `'NY'`
			 * while both readers asked for `'N.Y.'` — nothing ever matched and every
			 * calculation inserted a fresh row. A state carrying a character outside
			 * `[a-z0-9_-]` behaved this way only when something survived the stripping;
			 * see the two cases below for the boundary that qualifier draws.
			 *
			 * `Address::state_compact()` now mirrors `sanitize_key()` rather than
			 * approximating it, so the lookup asks for the value core actually stored.
			 */
			'state containing punctuation'     => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'N.Y.',
					'to_zip'     => '10001',
					'to_city'    => 'New York',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'NY',
					'postcodes'  => array( '10001' ),
					'cities'     => array( 'NEW YORK' ),
				),
			),

			/*
			 * The boundary the changelog entry has to respect: a state `sanitize_key()`
			 * empties *outright* never duplicated a row, not even before the fix. Core
			 * stores `''` and matches with `tax_rate_state IN ( %s, '' )`
			 * (`WC_Tax::get_matched_tax_rates()`), so the stored blank satisfies the
			 * second arm whatever the lookup asked for — the old space-stripping lookup
			 * asked for `'ЛЕН'` and still found the row. The rate is country-wide, which
			 * is a real behaviour worth pinning in its own right.
			 *
			 * Passes with and without the seam migration. That is what makes it a
			 * boundary characterization rather than a regression test, and it is here so
			 * the duplication story cannot be restated as "any non-ASCII state".
			 *
			 * The city is deliberately plain ASCII: this row is about the state
			 * dimension, and a multibyte city would confound it with the separate
			 * byte-parity contract `to_find_rates_args()` keeps with core.
			 */
			'state wholly non-Latin'           => array(
				array(
					'to_country' => 'RU',
					'to_state'   => 'ЛЕН',
					'to_zip'     => '190000',
					'to_city'    => 'Saint Petersburg',
					'from_state' => 'ЛЕН',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'RU',
					'state'      => '',
					'postcodes'  => array( '190000' ),
					'cities'     => array( 'SAINT PETERSBURG' ),
				),
			),

			/*
			 * The shape that actually duplicated, and the reason the changelog says "a
			 * character WooCommerce strips" rather than naming scripts. `sanitize_key()`
			 * drops the diacritic and keeps the rest, so the row was stored as `'F'`
			 * while the space-stripping lookup asked for `'ÎF'` — non-empty, different
			 * from the stored value, and so matching neither arm of the `IN` clause. A
			 * fresh row every calculation.
			 *
			 * Fails without the seam migration: two rows, and `first_id !== second_id`.
			 * Paired with the case above, the two of them are the narrowing — same
			 * "non-Latin character" trigger, opposite outcomes, decided by whether
			 * anything survives the stripping.
			 */
			'state partially collapsing'       => array(
				array(
					'to_country' => 'RO',
					'to_state'   => 'ÎF',
					'to_zip'     => '077100',
					'to_city'    => 'Buftea',
					'from_state' => 'ÎF',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'RO',
					'state'      => 'F',
					'postcodes'  => array( '077100' ),
					'cities'     => array( 'BUFTEA' ),
				),
			),

			/*
			 * A2's live half. The write sanitized the city with `wc_clean()` and the
			 * lookup did not, so anything `sanitize_text_field()` removes made the two
			 * ends disagree. Reachable because `create_or_update_tax_rate()` is public
			 * and takes the location it is handed. `wc_clean()` now runs once, when the
			 * address is built, so both ends see the same string.
			 */
			'city containing markup'           => array(
				array(
					'to_country' => 'US',
					'to_state'   => 'FL',
					'to_zip'     => '33033',
					'to_city'    => 'Home<b>stead</b>',
					'from_state' => 'CA',
				),
				'Tax',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'US',
					'state'      => 'FL',
					'postcodes'  => array( '33033' ),
					'cities'     => array( 'HOMESTEAD' ),
				),
			),

			/*
			 * VAT rates are country-wide: the state is blanked and no postcode or city
			 * location rows are written at all. Such a row matches core's
			 * "rates with no postcodes and cities" criterion, so it still round-trips.
			 */
			'VAT rate writes no location rows' => array(
				array(
					'to_country' => 'GB',
					'to_state'   => 'ENG',
					'to_zip'     => 'SW1A 1AA',
					'to_city'    => 'London',
					'from_state' => 'ENG',
				),
				'VAT',
				array(
					'duplicates' => false,
					'matched'    => true,
					'country'    => 'GB',
					'state'      => '',
					'postcodes'  => array(),
					'cities'     => array(),
				),
			),
		);
	}

	/**
	 * Golden master: `create_or_update_tax_rate()` called twice with one address.
	 *
	 * @dataProvider provide_rate_table_round_trips
	 *
	 * @param array  $location       Location array as the method receives it.
	 * @param string $tax_rate_name  Rate name ('VAT' takes the country-wide branch).
	 * @param array  $expected       Expected row behaviour — see the provider docblock.
	 */
	public function test_create_or_update_tax_rate_round_trip( $location, $tax_rate_name, $expected ) {
		$this->reset_tax_rate_tables();

		$before    = $this->count_tax_rate_rows();
		$first_id  = $this->integration->create_or_update_tax_rate( $location, 7.0, '', 1, 1, $tax_rate_name );
		$second_id = $this->integration->create_or_update_tax_rate( $location, 7.0, '', 1, 1, $tax_rate_name );
		$added     = $this->count_tax_rate_rows() - $before;

		if ( $expected['duplicates'] ) {
			$this->assertNotSame( (int) $first_id, (int) $second_id, 'Expected this address to insert a second row — the pinned defect is no longer reproducing, so the expectation needs revisiting rather than the assertion relaxing.' );
			$this->assertSame( 2, $added, 'Expected exactly two rows for the duplicating case.' );
		} else {
			$this->assertSame( (int) $first_id, (int) $second_id, 'Second call inserted a new rate row instead of reusing the first — the value written and the value looked up have diverged.' );
			$this->assertSame( 1, $added, 'Expected exactly one rate row after two calls with the same address.' );
		}

		$snapshot = $this->tax_rate_snapshot( $first_id );

		$this->assertSame( $expected['country'], $snapshot['country'], 'tax_rate_country' );
		$this->assertSame( $expected['state'], $snapshot['state'], 'tax_rate_state' );
		$this->assertSame( $expected['postcodes'], $snapshot['postcodes'], 'postcode location_code rows' );
		$this->assertSame( $expected['cities'], $snapshot['cities'], 'city location_code rows' );
		$this->assertSame( $tax_rate_name, $snapshot['name'], 'tax_rate_name' );
		$this->assertSame( 1, $snapshot['priority'], 'tax_rate_priority' );
	}

	/**
	 * Rate rows are matched by *ordinal position*, not by priority value.
	 *
	 * `create_or_update_tax_rate()` reads `array_keys( $wc_rates )[ $priority - 1 ]`,
	 * and `find_rates()` returns at most one rate per priority. So the lookup for
	 * priority N only lands on the intended row when priorities 1..N-1 already exist —
	 * which is true of the plugin's own caller, and is why the seam works today.
	 *
	 * Pinned because it is the constraint that makes the row identity positional. Any
	 * change to how rows are keyed has to keep this working or replace it outright.
	 */
	public function test_create_or_update_tax_rate_matches_priorities_by_ordinal_position() {
		$this->reset_tax_rate_tables();

		$location = array(
			'to_country' => 'US',
			'to_state'   => 'FL',
			'to_zip'     => '33033',
			'to_city'    => 'Homestead',
			'from_state' => 'CA',
		);

		$before = $this->count_tax_rate_rows();

		$state_id  = $this->integration->create_or_update_tax_rate( $location, 6.0, '', 1, 1, 'FL State Tax' );
		$county_id = $this->integration->create_or_update_tax_rate( $location, 1.0, '', 1, 2, 'FL County Tax' );

		$this->assertNotSame( (int) $state_id, (int) $county_id, 'Two priorities must occupy two rows.' );
		$this->assertSame( 2, $this->count_tax_rate_rows() - $before );

		// Recalculating the same cart must reuse both rows.
		$this->assertSame( (int) $state_id, (int) $this->integration->create_or_update_tax_rate( $location, 6.0, '', 1, 1, 'FL State Tax' ) );
		$this->assertSame( (int) $county_id, (int) $this->integration->create_or_update_tax_rate( $location, 1.0, '', 1, 2, 'FL County Tax' ) );
		$this->assertSame( 2, $this->count_tax_rate_rows() - $before, 'A second calculation for the same address must add no rows.' );

		$this->assertSame( 2, $this->tax_rate_snapshot( $county_id )['priority'] );
	}

	/**
	 * A changed rate updates the existing row rather than inserting beside it.
	 *
	 * This is the path that keeps historical orders pointing at a rate id that still
	 * resolves, so it is part of the contract even though it writes no locations.
	 */
	public function test_create_or_update_tax_rate_updates_rate_in_place() {
		$this->reset_tax_rate_tables();

		$location = array(
			'to_country' => 'US',
			'to_state'   => 'FL',
			'to_zip'     => '33033',
			'to_city'    => 'Homestead',
			'from_state' => 'CA',
		);

		$before   = $this->count_tax_rate_rows();
		$rate_id  = $this->integration->create_or_update_tax_rate( $location, 6.0, '', 1, 1, 'Tax' );
		$same_id  = $this->integration->create_or_update_tax_rate( $location, 7.5, '', 1, 1, 'Tax' );
		$snapshot = $this->tax_rate_snapshot( $rate_id );

		$this->assertSame( (int) $rate_id, (int) $same_id );
		$this->assertSame( 1, $this->count_tax_rate_rows() - $before );
		$this->assertSame( 7.5, (float) $snapshot['rate'], 'Changed rate must overwrite the existing row.' );
	}

	/**
	 * Insert a merchant-authored catch-all row: US / MI, no postcode or city, 6%.
	 *
	 * @return int Tax rate id.
	 */
	private function insert_michigan_catch_all_rate() {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'MI',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => '6.0000',
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Write the four components `get_itemized_tax_rates()` produces for a Michigan
	 * destination: City, County and Special District at 0%, State at 6%.
	 *
	 * @param string $zip          Destination postcode.
	 * @param string $city         Destination city.
	 * @param string $jurisdiction Name prefix, e.g. 'MARQUETTE GWINN'.
	 * @return int[] Rate ids keyed by component name.
	 */
	private function write_michigan_components( $zip, $city, $jurisdiction ) {
		$location = array(
			'from_country' => 'US',
			'from_state'   => 'MI',
			'to_country'   => 'US',
			'to_state'     => 'MI',
			'to_zip'       => $zip,
			'to_city'      => $city,
		);

		$components = array(
			array( 1, 0.0, 'City Tax' ),
			array( 2, 0.0, 'County Tax' ),
			array( 3, 0.0, 'Special District Tax' ),
			array( 4, 6.0, 'State Sales Tax' ),
		);

		$ids = array();
		foreach ( $components as $component ) {
			list( $priority, $rate, $name ) = $component;

			$ids[ $name ] = (int) $this->integration->create_or_update_tax_rate( $location, $rate, '', 1, $priority, $jurisdiction . ' : ' . $name );
		}

		return $ids;
	}

	/**
	 * What an order with no TaxJar correction step (REST, POS) is taxed at: the sum
	 * of the rates `WC_Tax::find_rates()` returns from the local table.
	 *
	 * @param string $zip  Postcode.
	 * @param string $city City.
	 * @return array{ids: int[], percent: float}
	 */
	private function michigan_rates_from_table( $zip, $city ) {
		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'MI',
				'postcode'  => $zip,
				'city'      => $city,
				'tax_class' => '',
			)
		);

		return array(
			'ids'     => array_map( 'intval', array_keys( $rates ) ),
			'percent' => (float) array_sum( wp_list_pluck( $rates, 'rate' ) ),
		);
	}

	/**
	 * A lookup must not rewrite a merchant's catch-all row into one of its components.
	 *
	 * The City component is priority 1, and matching is by ordinal position, so it used
	 * to land on the merchant's unscoped row and overwrite it to 0% without narrowing
	 * its scope. Every address in the state then matched only that row and was taxed
	 * at 0%, including in-person orders at the store's own address.
	 */
	public function test_create_or_update_tax_rate_leaves_merchant_catch_all_row_untouched() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		$catch_all    = $this->tax_rate_snapshot( $catch_all_id );

		$gwinn_ids = $this->write_michigan_components( '49841', 'Gwinn', 'MARQUETTE GWINN' );

		$this->assertNotContains( $catch_all_id, $gwinn_ids, 'A component was written into the merchant row.' );
		$this->assertSame( $catch_all, $this->tax_rate_snapshot( $catch_all_id ), 'The merchant row changed.' );
		$this->assertSame( 5, $this->count_tax_rate_rows(), 'Expected the catch-all plus four scoped components.' );

		foreach ( $gwinn_ids as $name => $rate_id ) {
			$snapshot = $this->tax_rate_snapshot( $rate_id );
			$this->assertSame( array( '49841' ), $snapshot['postcodes'], "$name postcode scope" );
			$this->assertSame( array( 'GWINN' ), $snapshot['cities'], "$name city scope" );
		}

		// In-person order at the store (Marquette), and a destination nobody has looked up.
		$unlooked_up = array(
			'49855' => 'Marquette',
			'48226' => 'Detroit',
		);

		foreach ( $unlooked_up as $zip => $city ) {
			$rates = $this->michigan_rates_from_table( (string) $zip, $city );
			$this->assertSame( array( $catch_all_id ), $rates['ids'], "$city should fall back to the merchant row." );
			$this->assertEqualsWithDelta( 6.0, $rates['percent'], 0.0001, "$city tax rate" );
		}

		// The looked-up destination uses its own components, never the catch-all.
		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( array_values( $gwinn_ids ), $gwinn['ids'], 'Gwinn should match its four components in priority order.' );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001, 'Gwinn tax rate' );
	}

	/**
	 * Inserting beside the catch-all must settle after the first lookup.
	 *
	 * The scoped row outranks the catch-all at its priority, so the next lookup for
	 * the same address lands on it and reuses it. A second destination adds its own
	 * four rows and still leaves the catch-all alone.
	 */
	public function test_create_or_update_tax_rate_beside_catch_all_is_stable_across_lookups() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		$catch_all    = $this->tax_rate_snapshot( $catch_all_id );

		$gwinn_ids = $this->write_michigan_components( '49841', 'Gwinn', 'MARQUETTE GWINN' );
		$this->assertSame( $gwinn_ids, $this->write_michigan_components( '49841', 'Gwinn', 'MARQUETTE GWINN' ), 'A repeat lookup must reuse the same four rows.' );
		$this->assertSame( 5, $this->count_tax_rate_rows() );

		$detroit_ids = $this->write_michigan_components( '48226', 'Detroit', 'WAYNE DETROIT' );
		$this->assertEmpty( array_intersect( $gwinn_ids, $detroit_ids ), 'Detroit reused a Gwinn row.' );
		$this->assertSame( $detroit_ids, $this->write_michigan_components( '48226', 'Detroit', 'WAYNE DETROIT' ), 'A repeat lookup must reuse the same four rows.' );
		$this->assertSame( 9, $this->count_tax_rate_rows() );

		$this->assertSame( $catch_all, $this->tax_rate_snapshot( $catch_all_id ), 'The merchant row changed.' );
		$this->assertEqualsWithDelta( 6.0, $this->michigan_rates_from_table( '49855', 'Marquette' )['percent'], 0.0001, 'Store address tax rate' );
	}

	/**
	 * An address with no postcode and no city writes no scope, so the new row would
	 * be exactly as broad as the one it matched and would never outrank it. Inserting
	 * it anyway would add a row on every calculation; it must keep reusing the matched
	 * row instead.
	 */
	public function test_create_or_update_tax_rate_scopeless_address_does_not_grow_the_table() {
		$this->reset_tax_rate_tables();

		$this->insert_michigan_catch_all_rate();

		$location = array(
			'from_country' => 'US',
			'from_state'   => 'MI',
			'to_country'   => 'US',
			'to_state'     => 'MI',
			'to_zip'       => '',
			'to_city'      => '',
		);

		$first_id  = $this->integration->create_or_update_tax_rate( $location, 6.0, '', 1, 1, 'Tax' );
		$second_id = $this->integration->create_or_update_tax_rate( $location, 6.0, '', 1, 1, 'Tax' );

		$this->assertSame( (int) $first_id, (int) $second_id );
		$this->assertSame( 1, $this->count_tax_rate_rows() );
	}

	/**
	 * Merchant rows limited to more than one town, and the towns a lookup and a
	 * table-only order go to.
	 *
	 * A row limited to one ZIP pattern and one city ranks the same as a row a lookup
	 * writes for one ZIP and one city, and WooCommerce then prefers the older row, so
	 * the merchant's row keeps coming first for the looked-up town. So does a row for
	 * the town's ZIP alone. A row at a priority above the first makes the lookup's
	 * position-based match land on it for a later component.
	 *
	 * @return array
	 */
	public function merchant_rows_covering_more_than_the_looked_up_town() {
		return array(
			'ZIP list'               => array( '49855;49841', '', '49841', 'Gwinn', '49855', 'Marquette' ),
			'ZIP wildcard'           => array( '49*', '', '49841', 'Gwinn', '49855', 'Marquette' ),
			'city only'              => array( '', 'MARQUETTE', '49855', 'Marquette', '49856', 'Marquette' ),
			'ZIP wildcard + city'    => array( '49*', 'GWINN', '49841', 'Gwinn', '49899', 'Gwinn' ),
			'ZIP only'               => array( '49841', '', '49841', 'Gwinn', '49841', 'Sands' ),
			'ZIP list + city'        => array( '49855;49841', 'GWINN', '49841', 'Gwinn', '49855', 'Gwinn' ),
			'ZIP list at priority 3' => array( '49855;49841', '', '49841', 'Gwinn', '49855', 'Marquette', 3 ),
		);
	}

	/**
	 * A lookup must not rewrite a merchant's row that covers more than the looked-up
	 * town into one of the town's components.
	 *
	 * Matching is by position, so the City component (priority 1) used to land on the
	 * merchant's priority 1 row, rename it and set it to 0% while it kept covering
	 * every place it did. Every other address it covered was then taxed at 0% by
	 * anything that taxes from the rate table. The lookup has to write its own row
	 * beside it, and find that row again on the next lookup rather than add another.
	 *
	 * @dataProvider merchant_rows_covering_more_than_the_looked_up_town
	 *
	 * @param string $postcodes  Merchant row postcodes.
	 * @param string $cities     Merchant row cities.
	 * @param string $zip        Looked-up postcode.
	 * @param string $city       Looked-up city.
	 * @param string $other_zip  Postcode of another address the merchant row covers.
	 * @param string $other_city City of that address.
	 * @param int    $priority   Merchant row priority.
	 */
	public function test_lookup_leaves_a_merchant_row_covering_more_than_the_town_untouched( $postcodes, $cities, $zip, $city, $other_zip, $other_city, $priority = 1 ) {
		$this->reset_tax_rate_tables();

		$merchant_id = $this->insert_michigan_rate( $priority, '6.0000', 'Tax', $postcodes, $cities );
		$merchant    = $this->tax_rate_snapshot( $merchant_id );

		$integration = $this->michigan_integration_taxing_every_rate();
		$first       = $this->looked_up_rate_ids( $this->lookup_michigan_taxes( $integration, $zip, $city ) );

		$this->assertSame( $merchant, $this->tax_rate_snapshot( $merchant_id ), 'The merchant row changed.' );
		$this->assertNotContains( $merchant_id, $first );
		$this->assertSame( 5, $this->count_tax_rate_rows(), 'Expected the merchant row and four components.' );

		foreach ( $first as $index => $rate_id ) {
			$snapshot = $this->tax_rate_snapshot( $rate_id );
			$this->assertSame( $index + 1, $snapshot['priority'] );
			$this->assertSame( array( $zip ), $snapshot['postcodes'] );
			$this->assertSame( array( strtoupper( $city ) ), $snapshot['cities'] );
		}

		// The next lookup for the town finds the same rows.
		$this->assertSame( $first, $this->looked_up_rate_ids( $this->lookup_michigan_taxes( $integration, $zip, $city ) ) );
		$this->assertSame( 5, $this->count_tax_rate_rows(), 'A repeat lookup added rows.' );

		// Another address the merchant row covers is still taxed at the merchant's rate.
		$other = $this->michigan_rates_from_table( $other_zip, $other_city );
		$this->assertSame( array( $merchant_id ), $other['ids'] );
		$this->assertEqualsWithDelta( 6.0, $other['percent'], 0.0001 );
	}

	/**
	 * A row limited to exactly the looked-up ZIP and city is the town's own, and is
	 * reused in place, as before.
	 */
	public function test_lookup_reuses_a_row_limited_to_exactly_the_town() {
		$this->reset_tax_rate_tables();

		$row_id = $this->insert_michigan_rate( 1, '6.0000', 'Tax', '49841', 'GWINN' );

		$looked_up = $this->looked_up_rate_ids( $this->lookup_michigan_taxes( $this->michigan_integration_taxing_every_rate(), '49841', 'Gwinn' ) );

		$this->assertSame( $row_id, $looked_up[0] );
		$this->assertSame( 'MARQUETTE GWINN : City Tax', $this->tax_rate_snapshot( $row_id )['name'] );
		$this->assertSame( 4, $this->count_tax_rate_rows() );
	}

	/**
	 * An integration whose TaxJar answer for any Michigan request is 6% state tax and
	 * 0% for the other three components, for a store in Marquette, MI.
	 *
	 * The components come back in the order the other Michigan tests write them in,
	 * so City is priority 1 and State priority 4. With `$freight_taxable`, shipping is
	 * taxed at the same components and the answer carries their shipping breakdown.
	 *
	 * @param bool          $answers         False to have the request fail.
	 * @param bool          $freight_taxable Whether TaxJar taxes shipping.
	 * @param float|null    $exempt_under    Answer 0% for lines priced under this, as a clothing threshold does.
	 * @param array|null    $components      Rates to answer with, by TaxJar key, in place of the default four.
	 * @param callable|null $components_for  Returns the rates to answer one request line with, in place of the above.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function michigan_integration( $answers = true, $freight_taxable = false, $exempt_under = null, $components = null, $components_for = null ) {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'MI',
				'postcode' => '49855',
				'city'     => 'Marquette',
				'street'   => '1 Main St',
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) use ( $answers, $freight_taxable, $exempt_under, $components, $components_for ) {
				if ( ! $answers ) {
					return false;
				}

				$components = $components ?? array(
					'combined_tax_rate'    => 0.06,
					'city_tax_rate'        => 0.0,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.0,
					'state_sales_tax_rate' => 0.06,
				);

				$body  = json_decode( $json, true );
				$lines = array();
				foreach ( $body['line_items'] ?? array() as $line_item ) {
					if ( is_callable( $components_for ) ) {
						$lines[] = array_merge( array( 'id' => $line_item['id'] ), $components_for( $line_item ) );
						continue;
					}
					$exempt  = null !== $exempt_under && (float) $line_item['unit_price'] < $exempt_under;
					$lines[] = array_merge( array( 'id' => $line_item['id'] ), $exempt ? array_map( '__return_zero', $components ) : $components );
				}

				$breakdown = array( 'line_items' => $lines );
				if ( $freight_taxable && ! empty( $body['shipping'] ) ) {
					$breakdown['shipping'] = $components;
				}

				return array(
					'body' => wp_json_encode(
						array(
							'tax' => array(
								'rate'            => 0.06,
								'freight_taxable' => $freight_taxable,
								'has_nexus'       => true,
								'jurisdictions'   => array(
									'county' => 'MARQUETTE',
									'city'   => strtoupper( (string) ( $body['to_city'] ?? '' ) ),
								),
								'breakdown'       => $breakdown,
							),
						)
					),
				);
			}
		);

		return $integration;
	}

	/**
	 * An integration whose TaxJar answer for any Michigan request taxes every component:
	 * City, County and Special 1% each, State 3%. 6% in all, as michigan_integration()
	 * answers. A 0% component is not stored, so this is what writes a row at each of the
	 * four priorities.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function michigan_integration_taxing_every_rate() {
		return $this->michigan_integration(
			true,
			false,
			null,
			array(
				'combined_tax_rate'    => 0.06,
				'city_tax_rate'        => 0.01,
				'county_tax_rate'      => 0.01,
				'special_tax_rate'     => 0.01,
				'state_sales_tax_rate' => 0.03,
			)
		);
	}

	/**
	 * A $100 order shipped to the given Michigan address.
	 *
	 * @param string $zip  Postcode.
	 * @param string $city City.
	 * @return WC_Order
	 */
	private function create_michigan_order( $zip, $city ) {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 100 );
		$this->product->save();

		$address = array(
			'country'   => 'US',
			'state'     => 'MI',
			'postcode'  => $zip,
			'city'      => $city,
			'address_1' => '1 Test St',
		);

		$order = wc_create_order();
		$order->set_billing_address( $address );
		$order->set_shipping_address( $address );
		$order->add_product( $this->product, 1 );
		$order->save();

		return $order;
	}

	/**
	 * Press Recalculate on an order: the same calls WooCommerce's admin AJAX handler
	 * makes, with the address the order screen posts.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration under test.
	 * @param WC_Order                      $order       Order.
	 * @param string                        $zip         Postcode.
	 * @param string                        $city        City.
	 * @return WC_Order The recalculated order, read back from the database.
	 */
	private function admin_recalculate( $integration, $order, $zip, $city ) {
		$post = array(
			'order_id' => $order->get_id(),
			'country'  => 'US',
			'state'    => 'MI',
			'postcode' => $zip,
			'city'     => $city,
			'street'   => '1 Test St',
			'items'    => '',
		);

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore after the simulated request.
		$_POST      = $post;

		// The hooks init() registers for this path.
		add_action( 'woocommerce_before_save_order_items', array( $integration, 'calculate_backend_totals' ), 20 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $integration, 'override_order_item_taxes' ), 10, 2 );

		try {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\Orders\TaxesController::class )->calc_line_taxes( $post );
		} finally {
			$_POST = $saved_post;
			remove_action( 'woocommerce_before_save_order_items', array( $integration, 'calculate_backend_totals' ), 20 );
			remove_action( 'woocommerce_order_item_after_calculate_taxes', array( $integration, 'override_order_item_taxes' ), 10 );
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Skip unless WooCommerce exposes the admin Recalculate handler programmatically.
	 */
	private function require_taxes_controller() {
		if ( ! class_exists( \Automattic\WooCommerce\Internal\Orders\TaxesController::class ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no TaxesController.' );
		}

		update_option( 'woocommerce_calc_taxes', 'yes' );
	}

	/**
	 * Rate ids of an order's tax lines.
	 *
	 * @param WC_Order $order Order.
	 * @return int[]
	 */
	private function order_tax_rate_ids( $order ) {
		$rate_ids = array();
		foreach ( $order->get_taxes() as $tax ) {
			$rate_ids[] = (int) $tax->get_rate_id();
		}

		return $rate_ids;
	}

	/**
	 * Merchant catch-all priorities around the four the components use.
	 *
	 * @return array
	 */
	public function catch_all_priorities() {
		return array(
			'same priority as the first component' => array( 1 ),
			'same priority as the last component'  => array( 4 ),
			'first priority no component uses'     => array( 5 ),
			'far above the components'             => array( 9 ),
		);
	}

	/**
	 * Recalculate charges what TaxJar returned, wherever the merchant's catch-all sits.
	 *
	 * A catch-all at a priority none of the components uses is not shadowed by them,
	 * so the rate table matches it as well as the four scoped rows. Recalculate must
	 * apply the rate ids TaxJar returned, as checkout does, and not the table's answer.
	 *
	 * The lookup also adds a 0% row that stops a state-wide row from stacking in the
	 * table (see shadow_unscoped_rates_above_components()), so here Recalculate and the
	 * table agree. The next test covers a row the lookup leaves alone.
	 *
	 * @dataProvider catch_all_priorities
	 *
	 * @param int $priority Catch-all priority.
	 */
	public function test_admin_recalculate_charges_the_looked_up_rate_beside_a_catch_all( $priority ) {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => $priority ) );

		$this->integration = $this->michigan_integration();
		$order             = $this->admin_recalculate( $this->integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		// $100 at TaxJar's 6%.
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Cart tax' );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'Order total' );
		$this->assertNotContains( $catch_all_id, $this->order_tax_rate_ids( $order ), 'The merchant row was charged on top of the looked-up rates.' );

		// The admin path must not pose as the cart flow; other code reads this as such.
		$this->assertEmpty( $this->get_private_property( 'response_rate_ids' ) );
	}

	/**
	 * Recalculate keeps a line TaxJar answered as exempt untaxed, though a taxed line
	 * of the same class wrote the shared rate rows after it.
	 */
	public function test_admin_recalculate_keeps_an_exempt_line_untaxed() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$order = $this->create_michigan_order( '49841', 'Gwinn' );
		$shirt = WC_Helper_Product::create_simple_product();
		$shirt->set_regular_price( 50 );
		$shirt->save();
		// Sent first, so the $100 product's answer is the one left on the shared rows.
		$items = $order->get_items();
		$order->remove_item( key( $items ) );
		$shirt_item = $order->add_product( $shirt, 1 );
		$order->add_product( $this->product, 1 );
		$order->save();

		$this->integration = $this->michigan_integration( true, false, 60 );
		$order             = $this->admin_recalculate( $this->integration, $order, '49841', 'Gwinn' );

		$shirt_taxes = $order->get_item( $shirt_item )->get_taxes();
		$this->assertEqualsWithDelta( 0.0, (float) array_sum( $shirt_taxes['total'] ), 0.001, 'TaxJar answered the $50 line as exempt' );
		// $100 at 6%.
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Cart tax' );

		$shirt->delete( true );
	}

	/**
	 * Check out the cart as the Store API does, shipping to Gwinn, MI.
	 *
	 * The cart is totalled for the request, and again when the order is synced from it,
	 * so a line TaxJar answered at 0% on the first pass is sent as exempt on the second.
	 * The order is then built from the cart and totalled.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration  Integration under test.
	 * @param bool                          $reload_items Total the order as loaded from the database, as a
	 *                                                    draft order whose items an earlier request created.
	 * @param bool                          $new_order    Build a new order that has no id until it is totalled,
	 *                                                    as the Store API's first checkout request does.
	 * @return WC_Order
	 */
	private function store_api_checkout( $integration, $reload_items = false, $new_order = false ) {
		$saved_route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;

		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
		WC()->customer->set_billing_location( 'US', 'MI', '49841', 'Gwinn' );
		WC()->customer->set_shipping_location( 'US', 'MI', '49841', 'Gwinn' );

		// The hooks init() registers for this path.
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $integration, 'override_cart_item_tax_rates' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $integration, 'remember_order_item_cart_item_key' ), 10, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $integration, 'override_order_item_taxes' ), 10, 2 );

		try {
			for ( $pass = 0; $pass < 2; $pass++ ) {
				WC()->cart->calculate_totals();
				$integration->calculate_totals( WC()->cart );
			}

			$address = array(
				'country'   => 'US',
				'state'     => 'MI',
				'postcode'  => '49841',
				'city'      => 'Gwinn',
				'address_1' => '1 Test St',
			);

			$order = $new_order ? new WC_Order() : wc_create_order();
			$order->set_billing_address( $address );
			$order->set_shipping_address( $address );
			WC()->checkout->create_order_line_items( $order, WC()->cart );
			if ( $reload_items ) {
				$order->save();
				$order = wc_get_order( $order->get_id() );
			}
			$order->calculate_totals();
			$order->save();
		} finally {
			remove_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $integration, 'override_cart_item_tax_rates' ), 10 );
			remove_action( 'woocommerce_checkout_create_order_line_item', array( $integration, 'remember_order_item_cart_item_key' ), 10 );
			remove_action( 'woocommerce_order_item_after_calculate_taxes', array( $integration, 'override_order_item_taxes' ), 10 );
			$GLOBALS['wp']->query_vars['rest_route'] = $saved_route;
		}

		return $order;
	}

	/**
	 * Total item tax on an order line.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @return float
	 */
	private static function item_tax( $item ) {
		$taxes = $item->get_taxes();

		return (float) array_sum( $taxes['total'] );
	}

	/**
	 * A product priced at the given amount.
	 *
	 * @param float $price Price.
	 * @return WC_Product_Simple
	 */
	private function priced_product( $price ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->save();

		return $product;
	}

	/**
	 * At checkout, a line TaxJar answered as exempt stays untaxed on the order, though a
	 * taxed line of the same class wrote the shared rows on the second pass.
	 */
	public function test_checkout_keeps_an_exempt_line_untaxed() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$shirt         = $this->priced_product( 50 );
		$this->product = $this->priced_product( 100 );
		WC()->cart->add_to_cart( $shirt->get_id(), 1 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ $item->get_product_id() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed[ $shirt->get_id() ], 0.001, 'TaxJar answered the $50 line as exempt' );
		$this->assertEqualsWithDelta( 6.0, $taxed[ $this->product->get_id() ], 0.001 );
		$this->assertEqualsWithDelta( (float) WC()->cart->get_cart_contents_tax(), (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );

		$shirt->delete( true );
	}

	/**
	 * At checkout, two lines of the same product at different prices each get their own
	 * answer, not the first line's.
	 */
	public function test_checkout_taxes_each_line_of_one_product_by_its_own_answer() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$add_on_key = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'add_on' => 'gift wrap' ) );
		WC()->cart->cart_contents[ $add_on_key ]['data']->set_price( 120 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed['50'], 0.001, 'TaxJar answered the $50 line as exempt' );
		$this->assertEqualsWithDelta( 7.2, $taxed['120'], 0.001, '$120 at 6%' );
		$this->assertEqualsWithDelta( (float) WC()->cart->get_cart_contents_tax(), (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );
	}

	/**
	 * At checkout, each line of one product finds its own answer by the cart item it
	 * was created from, though its amounts no longer match that cart line.
	 */
	public function test_checkout_finds_each_line_of_one_product_by_its_cart_item() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$add_on_key = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'add_on' => 'gift wrap' ) );
		WC()->cart->cart_contents[ $add_on_key ]['data']->set_price( 120 );

		$discount = self::take_a_dollar_off_each_order_item();
		try {
			$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );
		} finally {
			remove_action( 'woocommerce_checkout_create_order_line_item', $discount );
		}

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed['49'], 0.001, 'TaxJar answered the $50 cart line as exempt' );
		$this->assertEqualsWithDelta( 7.14, $taxed['119'], 0.001, '$119 at 6%' );
	}

	/**
	 * An order item loaded from the database has no record of its cart item, so each
	 * line of one product finds its own answer by the cart line with the same amounts.
	 */
	public function test_checkout_finds_each_reloaded_line_of_one_product_by_its_amounts() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$add_on_key = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'add_on' => 'gift wrap' ) );
		WC()->cart->cart_contents[ $add_on_key ]['data']->set_price( 120 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ), true );

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed['50'], 0.001, 'TaxJar answered the $50 line as exempt' );
		$this->assertEqualsWithDelta( 7.2, $taxed['120'], 0.001, '$120 at 6%' );
		$this->assertEqualsWithDelta( (float) WC()->cart->get_cart_contents_tax(), (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );
	}

	/**
	 * An order item with no record of its cart item, whose amounts match no cart line,
	 * is taxed at the answer of a line TaxJar taxed rather than cleared as exempt.
	 */
	public function test_checkout_without_a_matching_cart_line_keeps_a_taxed_line_taxed() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$add_on_key = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'add_on' => 'gift wrap' ) );
		WC()->cart->cart_contents[ $add_on_key ]['data']->set_price( 120 );

		$discount = self::take_a_dollar_off_each_order_item();
		try {
			$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ), true );
		} finally {
			remove_action( 'woocommerce_checkout_create_order_line_item', $discount );
		}

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		// Neither item can be told apart, so both take the taxed line's 6%.
		$this->assertEqualsWithDelta( 2.94, $taxed['49'], 0.001, '$49 at 6%' );
		$this->assertEqualsWithDelta( 7.14, $taxed['119'], 0.001, '$119 at 6%' );
	}

	/**
	 * Take $1 off each order item as checkout creates it, so no item matches its cart
	 * line on amounts.
	 *
	 * @return callable The hooked callback, to remove.
	 */
	private static function take_a_dollar_off_each_order_item() {
		$discount = function ( $item ) {
			$item->set_subtotal( (float) $item->get_subtotal() - 1 );
			$item->set_total( (float) $item->get_total() - 1 );
		};
		add_action( 'woocommerce_checkout_create_order_line_item', $discount );

		return $discount;
	}

	/**
	 * At checkout, a variation finds its own answer: the cart sends it under the
	 * variation id, not the parent's.
	 */
	public function test_checkout_finds_the_answer_for_a_variation() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$tee          = WC_Helper_Product::create_variation_product();
		$variation_id = $tee->get_children()[0];
		$attributes   = array(
			'attribute_pa_size'   => 'small',
			'attribute_pa_colour' => 'red',
			'attribute_pa_number' => '0',
		);
		$this->assertNotFalse( WC()->cart->add_to_cart( $tee->get_id(), 1, $variation_id, $attributes ) );
		$this->product = $this->priced_product( 100 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ $item->get_product_id() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed[ $tee->get_id() ], 0.001, 'TaxJar answered the $10 variation as exempt' );
		$this->assertEqualsWithDelta( 6.0, $taxed[ $this->product->get_id() ], 0.001 );

		$tee->delete( true );
	}

	/**
	 * Total a recurring cart inside every total of the main cart, as WooCommerce
	 * Subscriptions does: it filters woocommerce_calculated_total, copies the cart, keeps
	 * the subscription lines and totals the copy. TaxJar answers the copy after the main
	 * cart.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration     Integration under test.
	 * @param string                        $cart_item_key   The subscription line.
	 * @param float|null                    $recurring_price Its price in the recurring cart, when a sign-up fee
	 *                                                       makes the first payment differ.
	 * @param WC_Cart|null                  $recurring_cart  Set to the last recurring cart totalled.
	 * @return callable The hooked callback, to remove.
	 */
	private static function total_a_recurring_cart( $integration, $cart_item_key, $recurring_price = null, &$recurring_cart = null ) {
		$callback = function ( $total, $cart ) use ( $integration, $cart_item_key, $recurring_price, &$recurring_cart ) {
			if ( WC()->cart !== $cart ) {
				return $total;
			}

			$recurring_cart = clone $cart;
			foreach ( array_keys( $recurring_cart->cart_contents ) as $key ) {
				if ( $key !== $cart_item_key ) {
					unset( $recurring_cart->cart_contents[ $key ] );
				}
			}
			if ( null !== $recurring_price ) {
				// A product of its own, so the price stays out of the main cart.
				$recurring_cart->cart_contents[ $cart_item_key ]['data'] = clone $recurring_cart->cart_contents[ $cart_item_key ]['data'];
				$recurring_cart->cart_contents[ $cart_item_key ]['data']->set_price( $recurring_price );
			}

			$recurring_cart->calculate_totals();
			$integration->calculate_totals( $recurring_cart );

			return $total;
		};
		add_filter( 'woocommerce_calculated_total', $callback, 10, 2 );

		return $callback;
	}

	/**
	 * With a subscription in the cart, the order still taxes each line by the main
	 * cart's answer, though the recurring cart was answered after it.
	 */
	public function test_checkout_with_a_recurring_cart_keeps_an_exempt_line_untaxed() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$shirt         = $this->priced_product( 50 );
		$this->product = $this->priced_product( 100 );
		$box           = $this->priced_product( 100 );
		WC()->cart->add_to_cart( $shirt->get_id(), 1 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$box_key = WC()->cart->add_to_cart( $box->get_id(), 1 );

		$integration = $this->michigan_integration( true, false, 60 );
		$recurring   = self::total_a_recurring_cart( $integration, $box_key );
		try {
			$order = $this->store_api_checkout( $integration );

			$taxed = array();
			foreach ( $order->get_items() as $item ) {
				$taxed[ $item->get_product_id() ] = self::item_tax( $item );
			}
			$this->assertEqualsWithDelta( 0.0, $taxed[ $shirt->get_id() ], 0.001, 'TaxJar answered the $50 line as exempt' );
			$this->assertEqualsWithDelta( 6.0, $taxed[ $this->product->get_id() ], 0.001 );
			$this->assertEqualsWithDelta( 6.0, $taxed[ $box->get_id() ], 0.001 );
			$this->assertEqualsWithDelta( (float) WC()->cart->get_cart_contents_tax(), (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
			$shirt->delete( true );
			$box->delete( true );
		}
	}

	/**
	 * TaxJar's answer for clothing in Albany, NY: over $110 the state and county both tax
	 * it, and under $110 only the county does.
	 *
	 * @return callable For michigan_integration()'s $components_for.
	 */
	private static function partly_exempt_under_110() {
		return static function ( $line_item ) {
			$over = (float) $line_item['unit_price'] >= 110;

			return array(
				'combined_tax_rate'    => $over ? 0.08 : 0.04,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.04,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => $over ? 0.04 : 0.0,
			);
		};
	}

	/**
	 * The percent and tax of an order's tax lines, by priority of the rate they use.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @return array<int, array{0: float, 1: float}>
	 */
	private static function tax_lines_by_priority( $order ) {
		$lines = array();
		foreach ( $order->get_items( 'tax' ) as $line ) {
			$rate = WC_Tax::_get_tax_rate( $line->get_rate_id() );

			$lines[ (int) $rate['tax_rate_priority'] ] = array( (float) $line->get_rate_percent(), (float) $line->get_tax_total() );
		}

		return $lines;
	}

	/**
	 * The tax a failed lookup charges on a new $100 cart: WooCommerce's, from the rate rows.
	 *
	 * @return float
	 */
	private function tax_when_a_later_lookup_fails() {
		// A new request: calculate_totals() left the last instance hooked.
		remove_all_actions( 'woocommerce_after_calculate_totals', 20 );
		$product = $this->priced_product( 100 );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$saved_route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;

		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
		try {
			WC()->cart->calculate_totals();
			$this->michigan_integration( false )->calculate_totals( WC()->cart );
		} finally {
			$GLOBALS['wp']->query_vars['rest_route'] = $saved_route;
		}

		$tax = (float) WC()->cart->get_cart_contents_tax();
		WC()->cart->empty_cart();
		$product->delete( true );

		return $tax;
	}

	/**
	 * A renewal under the exempt threshold doesn't lower the rates the first payment was
	 * taxed at. The order's tax line and a later failed lookup both read the rows.
	 */
	public function test_exempt_renewal_leaves_the_rates_of_the_taxed_first_payment() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 100 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration    = $this->michigan_integration( true, false, 60 );
		$recurring_cart = null;
		$recurring      = self::total_a_recurring_cart( $integration, $box_key, 50, $recurring_cart );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		$this->assertEqualsWithDelta( 0.0, (float) $recurring_cart->get_cart_contents_tax(), 0.001, 'TaxJar answered the $50 renewal as exempt' );
		// Priority 4 is the state component: 6% of the $100 first payment.
		$lines = self::tax_lines_by_priority( $order );
		$this->assertEqualsWithDelta( 6.0, $lines[4][0], 0.001, 'State tax line percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[4][1], 0.001, 'State tax line amount' );
		$this->assertEqualsWithDelta( 6.0, $this->tax_when_a_later_lookup_fails(), 0.001, '6% of a new $100 cart' );
	}

	/**
	 * A first payment partly exempt under the threshold doesn't lower the rate the renewal
	 * is taxed at, so the subscription's tax lines show what it charges. Rows that held
	 * only the main cart's answer would show this renewal's state tax at 0%.
	 */
	public function test_partly_exempt_first_payment_leaves_the_rates_of_the_renewal() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration    = $this->michigan_integration( true, false, null, null, self::partly_exempt_under_110() );
		$recurring_cart = null;
		$recurring      = self::total_a_recurring_cart( $integration, $box_key, 150, $recurring_cart );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		// County (priority 2) 4% of the $50 first payment; no state tax on it.
		$this->assertEqualsWithDelta( 2.0, (float) $order->get_cart_tax(), 0.001, 'First payment tax' );
		$lines = self::tax_lines_by_priority( $order );
		$this->assertEqualsWithDelta( 4.0, $lines[2][0], 0.001, 'First payment county percent' );
		$this->assertEqualsWithDelta( 2.0, $lines[2][1], 0.001, 'First payment county amount' );

		// State and county each 4% of the $150 renewal.
		$subscription = new WC_Order();
		WC()->checkout->create_order_tax_lines( $subscription, $recurring_cart );
		$lines = self::tax_lines_by_priority( $subscription );
		$this->assertEqualsWithDelta( 4.0, $lines[4][0], 0.001, 'Renewal state percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[4][1], 0.001, 'Renewal state amount' );
		$this->assertEqualsWithDelta( 4.0, $lines[2][0], 0.001, 'Renewal county percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[2][1], 0.001, 'Renewal county amount' );
	}

	/**
	 * A renewal partly exempt under the threshold doesn't lower the state rate of the
	 * first payment, which the order's tax line would then show at 0%.
	 */
	public function test_partly_exempt_renewal_leaves_the_rates_of_the_first_payment() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 150 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration    = $this->michigan_integration( true, false, null, null, self::partly_exempt_under_110() );
		$recurring_cart = null;
		$recurring      = self::total_a_recurring_cart( $integration, $box_key, 50, $recurring_cart );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		// County 4% of the $50 renewal only.
		$this->assertEqualsWithDelta( 2.0, (float) $recurring_cart->get_cart_contents_tax(), 0.001, 'Renewal tax' );
		// State and county each 4% of the $150 first payment.
		$lines = self::tax_lines_by_priority( $order );
		$this->assertEqualsWithDelta( 4.0, $lines[4][0], 0.001, 'First payment state percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[4][1], 0.001, 'First payment state amount' );
		$this->assertEqualsWithDelta( 4.0, $lines[2][0], 0.001, 'First payment county percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[2][1], 0.001, 'First payment county amount' );
	}

	/**
	 * The order of two lines in the cart.
	 *
	 * @return array
	 */
	public function provide_order_of_two_prices() {
		return array(
			'$150 first' => array( array( 150, 50 ) ),
			'$50 first'  => array( array( 50, 150 ) ),
		);
	}

	/**
	 * A line partly exempt under the threshold doesn't lower the state rate of the other
	 * line in the cart, wherever it sits in the cart. No subscription is involved.
	 *
	 * @dataProvider provide_order_of_two_prices
	 *
	 * @param array $prices Line prices, in cart order.
	 */
	public function test_partly_exempt_line_leaves_the_rates_of_the_other_line( $prices ) {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$products = array();
		foreach ( $prices as $price ) {
			$products[] = $this->priced_product( $price );
			WC()->cart->add_to_cart( end( $products )->get_id(), 1 );
		}

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, null, null, self::partly_exempt_under_110() ) );

		// State 4% of $150 only; county 4% of both lines.
		$lines = self::tax_lines_by_priority( $order );
		$this->assertEqualsWithDelta( 4.0, $lines[4][0], 0.001, 'State percent' );
		$this->assertEqualsWithDelta( 6.0, $lines[4][1], 0.001, 'State amount' );
		$this->assertEqualsWithDelta( 4.0, $lines[2][0], 0.001, 'County percent' );
		$this->assertEqualsWithDelta( 8.0, $lines[2][1], 0.001, 'County amount' );

		foreach ( $products as $product ) {
			$product->delete( true );
		}
	}

	/**
	 * An order whose only line TaxJar answered as exempt stays untaxed, though the rate
	 * rows hold another cart's rate for its address. The order must not fall back to them.
	 */
	public function test_exempt_first_payment_stays_untaxed_when_the_rows_hold_the_renewals_rate() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration = $this->michigan_integration( true, false, 60 );
		$recurring   = self::total_a_recurring_cart( $integration, $box_key, 100 );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( reset( $state_rows ) )['tax_rate'], 'The rows hold the $100 renewal\'s rate' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart tax' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );

		// Nothing was taxed, so no tax line says a rate applied.
		$this->assertSame( array(), self::tax_lines_by_priority( $order ), 'Tax lines' );
	}

	/**
	 * Whether the Store API's order already has an id when it is taxed.
	 *
	 * @return array
	 */
	public function provide_checkout_order_ids() {
		return array(
			'draft order with an id' => array( false ),
			'new order, no id yet'   => array( true ),
		);
	}

	/**
	 * A cart whose only line TaxJar answered as exempt, at an address with no rate rows,
	 * makes an order with no tax lines: a 0% rate is not stored, so there is no row to
	 * make one from. The order records that TaxJar charged it no tax, also when checkout
	 * taxes it before it has an id.
	 *
	 * @dataProvider provide_checkout_order_ids
	 *
	 * @param bool $new_order Whether the order has no id until it is totalled.
	 */
	public function test_order_with_only_an_exempt_line_has_no_tax_lines( $new_order ) {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration = $this->michigan_integration( true, false, 60 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $integration, 'record_no_tax_charged' ), 20, 2 );
		try {
			$order = $this->store_api_checkout( $integration, false, $new_order );
		} finally {
			remove_action( 'woocommerce_order_after_calculate_totals', array( $integration, 'record_no_tax_charged' ), 20 );
		}

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_cart_tax(), 0.001, 'TaxJar answered the $50 line as exempt' );
		$this->assertSame( array(), self::tax_lines_by_priority( $order ), 'Tax lines' );
		$this->assertSame( 0, $this->count_tax_rate_rows(), 'Rate rows' );
		$this->assertSame( 'yes', wc_get_order( $order->get_id() )->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'No tax charged' );
	}

	/**
	 * An exempt line beside a taxed line has no rates of its own: the order has them from
	 * the taxed line.
	 */
	public function test_exempt_line_beside_a_taxed_line_has_no_rates() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$shirt         = $this->priced_product( 50 );
		$this->product = $this->priced_product( 100 );
		WC()->cart->add_to_cart( $shirt->get_id(), 1 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );

		$shirt_item = null;
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_product_id() === $shirt->get_id() ) {
				$shirt_item = $item;
			}
		}
		$this->assertNotNull( $shirt_item, 'The exempt line is on the order' );
		$this->assertSame( array(), $shirt_item->get_taxes()['total'] );

		$shirt->delete( true );
	}

	/**
	 * Check a cart out as an order of its own, in a request of its own: new cart, new
	 * integration, no answers or rate memory left from an earlier order.
	 *
	 * @param float $price Price of the one product in the cart.
	 * @return WC_Order
	 */
	private function check_out_in_a_new_request( $price ) {
		remove_all_actions( 'woocommerce_after_calculate_totals', 20 );
		WC()->cart->empty_cart();

		$product = $this->priced_product( $price );
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, 60 ) );

		WC()->cart->empty_cart();
		$product->delete( true );

		return $order;
	}

	/**
	 * A later order TaxJar answers as exempt doesn't lower the rate an earlier order
	 * stored for the address. When a lookup then fails, the next cart is charged that
	 * rate, not $0. Each order is checked out in a request of its own.
	 */
	public function test_later_exempt_order_leaves_the_rate_of_an_earlier_taxed_order() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		// 1. A $100 order, taxed at the 6% state rate.
		$this->assertEqualsWithDelta( 6.0, (float) $this->check_out_in_a_new_request( 100 )->get_cart_tax(), 0.001, 'First order' );
		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( $state_rows[0] )['tax_rate'] );

		// 2. A later $50 order, which TaxJar answers as exempt. It has no tax line: nothing
		// was taxed under the row.
		$exempt = $this->check_out_in_a_new_request( 50 );
		$this->assertEqualsWithDelta( 0.0, (float) $exempt->get_cart_tax(), 0.001, 'Exempt order' );
		$this->assertSame( array(), self::tax_lines_by_priority( $exempt ), 'Exempt order tax lines' );
		$this->assertSame( $state_rows, $this->tax_rate_ids_at_priority( 4 ) );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( $state_rows[0] )['tax_rate'], 'The exempt order lowered the stored rate.' );

		// 3. TaxJar does not answer for the next cart.
		$this->assertEqualsWithDelta( 6.0, $this->tax_when_a_later_lookup_fails(), 0.001, '6% of a new $100 cart' );
	}

	/**
	 * At an address with no rows, an exempt order stores none, so a failed lookup later
	 * charges no tax: there never was a rate above 0% for the address.
	 */
	public function test_exempt_order_at_a_new_address_stores_no_rate() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->assertEqualsWithDelta( 0.0, (float) $this->check_out_in_a_new_request( 50 )->get_cart_tax(), 0.001, 'Exempt order' );
		$this->assertSame( 0, $this->count_tax_rate_rows() );
		$this->assertEqualsWithDelta( 0.0, $this->tax_when_a_later_lookup_fails(), 0.001, 'No rate was ever stored' );
	}

	/**
	 * A line taxed at the state rate only stores the state rate. City, County and
	 * Special District answered at 0% get no row and no rate id, and the line keeps
	 * the State rate at its position in the answer. A repeat lookup finds the same row
	 * at priority 4, though the table has none at 1 to 3, and adds nothing.
	 */
	public function test_lookup_stores_only_the_rates_above_zero() {
		$this->reset_tax_rate_tables();

		$integration = $this->michigan_integration();
		$taxes       = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$this->assertSame( 1, $this->count_tax_rate_rows() );
		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$this->assertSame( array( 3 => $state_rows[0] ), $this->looked_up_rate_ids( $taxes ) );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( $state_rows[0] )['tax_rate'] );

		// What checkout charges the line: its answer's 6%, under the State row.
		$line_key = $this->product->get_id() . '-abcdefabcdef-0';
		$rates    = $this->invoke_protected_method( 'get_looked_up_rates', array( $taxes['rate_ids'][ $line_key ], $taxes['line_items'][ $line_key ] ) );
		$this->assertSame( array( $state_rows[0] ), array_keys( $rates ) );
		$this->assertEqualsWithDelta( 6.0, $rates[ $state_rows[0] ]['rate'], 0.0001 );

		$again = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$this->assertSame( 1, $this->count_tax_rate_rows(), 'A repeat lookup added rows.' );
		$this->assertSame( $this->looked_up_rate_ids( $taxes ), $this->looked_up_rate_ids( $again ) );
	}

	/**
	 * A later answer that taxes the line at every rate but the last keeps the row of the
	 * last rate, as stored by an earlier answer. It is the highest priority the address
	 * has, and an answer that ends at a lower priority removes the rows above it.
	 */
	public function test_partly_exempt_answer_keeps_the_row_of_its_last_rate() {
		$this->reset_tax_rate_tables();

		$this->lookup_michigan_taxes( $this->michigan_integration_taxing_every_rate(), '49841', 'Gwinn' );
		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows, 'State row after the first answer' );

		// City, County and Special still 1% each; State answered at 0%.
		$partly_exempt = array(
			'combined_tax_rate'    => 0.03,
			'city_tax_rate'        => 0.01,
			'county_tax_rate'      => 0.01,
			'special_tax_rate'     => 0.01,
			'state_sales_tax_rate' => 0.0,
		);
		$taxes         = $this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $partly_exempt ), '49841', 'Gwinn' );

		$this->assertSame( 4, $this->count_tax_rate_rows(), 'A row was removed.' );
		$this->assertSame( $state_rows, $this->tax_rate_ids_at_priority( 4 ), 'The State row was replaced.' );
		$this->assertSame( '3.0000', WC_Tax::_get_tax_rate( $state_rows[0] )['tax_rate'], 'The State rate was lowered.' );
		$this->assertNotContains( $state_rows[0], $this->looked_up_rate_ids( $taxes ), 'The line is taxed under the State row.' );
		$this->assertEqualsWithDelta( 6.0, $this->michigan_rates_from_table( '49841', 'Gwinn' )['percent'], 0.0001, 'What the table charges the town' );
	}

	/**
	 * Storing an answered rate gives the id of the address's row at the priority, also
	 * for a 0% rate that leaves the row as it is. The line is taxed only under the id
	 * of a rate above 0%.
	 */
	public function test_storing_a_rate_gives_the_id_of_the_row_it_keeps_or_writes() {
		$this->reset_tax_rate_tables();

		$location = array(
			'from_country' => 'US',
			'from_state'   => 'MI',
			'to_country'   => 'US',
			'to_state'     => 'MI',
			'to_zip'       => '49841',
			'to_city'      => 'Gwinn',
		);

		// A row saved since the update: the first lookup after it records the rows saved
		// before (see WP_Test_WC_Connect_TaxJar_Rate_Row_Names::test_rows_saved_before_the_update_get_the_old_rule_once()).
		$this->invoke_protected_method( 'get_old_rule_rows', array() );
		$row_id = (int) $this->integration->create_or_update_tax_rate( $location, 6.0, '', 0, 4, 'MI STATE TAX' );

		$this->assertSame(
			array(
				'rate_id' => null,
				'row_id'  => $row_id,
			),
			$this->invoke_protected_method( 'store_answered_rate', array( $location, 0.0, '', 0, 4, 'MI STATE TAX' ) ),
			'A 0% rate where the address has a row'
		);
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( $row_id )['tax_rate'], 'The kept row was changed.' );

		$this->assertSame(
			array(
				'rate_id' => $row_id,
				'row_id'  => $row_id,
			),
			$this->invoke_protected_method( 'store_answered_rate', array( $location, 5.0, '', 0, 4, 'MI STATE TAX' ) ),
			'A rate above 0% where the address has a row'
		);

		$this->assertSame(
			array(
				'rate_id' => null,
				'row_id'  => null,
			),
			$this->invoke_protected_method( 'store_answered_rate', array( $location, 0.0, '', 0, 3, 'MI SPECIAL TAX' ) ),
			'A 0% rate where the address has no row'
		);
		$this->assertSame( 1, $this->count_tax_rate_rows(), 'A row was added.' );
	}

	/**
	 * New York City clothing over $110: State 4%, County 0%, City 4.875%. They are stored
	 * in the order City, County, State (see get_answered_rates()). County gets no row, so
	 * the line's rate ids skip its position. The State rate is still paired with State's
	 * 4%, not County's 0%, and the line pays both rates.
	 */
	public function test_rate_after_a_zero_rate_keeps_its_own_percentage() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$nyc         = array(
			'combined_tax_rate'    => 0.08875,
			'state_sales_tax_rate' => 0.04,
			'county_tax_rate'      => 0.0,
			'city_tax_rate'        => 0.04875,
		);
		$integration = $this->michigan_integration( true, false, null, $nyc );

		$taxes = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$city_rows  = $this->tax_rate_ids_at_priority( 1 );
		$state_rows = $this->tax_rate_ids_at_priority( 3 );
		$this->assertCount( 1, $state_rows, 'State row' );
		$this->assertSame( array(), $this->tax_rate_ids_at_priority( 2 ), 'A row was stored for County\'s 0%.' );
		$this->assertCount( 1, $city_rows, 'City row' );
		$this->assertSame(
			array(
				0 => $city_rows[0],
				2 => $state_rows[0],
			),
			$this->looked_up_rate_ids( $taxes )
		);

		$line_key = $this->product->get_id() . '-abcdefabcdef-0';
		$rates    = $this->invoke_protected_method( 'get_looked_up_rates', array( $taxes['rate_ids'][ $line_key ], $taxes['line_items'][ $line_key ] ) );
		$this->assertSame( array( $city_rows[0], $state_rows[0] ), array_keys( $rates ), 'The State rate was left out.' );
		$this->assertEqualsWithDelta( 4.0, $rates[ $state_rows[0] ]['rate'], 0.0001 );
		$this->assertEqualsWithDelta( 4.875, $rates[ $city_rows[0] ]['rate'], 0.0001 );

		// A $150 coat at checkout: State $6.00 and City $7.31.
		$this->product->delete( true );
		$this->product = $this->priced_product( 150 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$order = $this->store_api_checkout( $integration );

		$this->assertEqualsWithDelta( 13.31, (float) $order->get_cart_tax(), 0.001, 'Order tax' );
		$this->assertSame(
			array(
				1 => array( 4.875, 7.31 ),
				3 => array( 4.0, 6.0 ),
			),
			self::tax_lines_by_priority( $order )
		);
	}

	/**
	 * A 0% rate where the address already has a 0% row, as trunk stored them, keeps that
	 * row. A $0 shipping tax under it is left out like one under a row written in the
	 * request, so the order gets no "City Tax" line with $0.
	 */
	public function test_zero_shipping_tax_under_a_kept_zero_rate_row_is_left_out() {
		$this->reset_tax_rate_tables();

		$location = array(
			'from_country' => 'US',
			'from_state'   => 'MI',
			'to_country'   => 'US',
			'to_state'     => 'MI',
			'to_zip'       => '49841',
			'to_city'      => 'Gwinn',
		);
		$old_row  = (int) $this->integration->create_or_update_tax_rate( $location, 0.0, '', 1, 1, 'MI CITY TAX' );

		// City, County and Special at 0%, State 6%.
		$integration = $this->michigan_integration( true, true );
		$taxes       = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn', 10 );

		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$this->assertSame( array( $old_row ), $this->tax_rate_ids_at_priority( 1 ), 'The old 0% row was not kept.' );
		$this->assertNotContains( $old_row, $this->looked_up_rate_ids( $taxes ) );

		$this->assertSame(
			array( $state_rows[0] => 0.6 ),
			$integration->drop_untaxed_shipping_taxes(
				array(
					$old_row       => 0.0,
					$state_rows[0] => 0.6,
				)
			),
			'Shipping taxes'
		);
	}

	/**
	 * A rate answered at 0% where a 0% row was added beside a merchant's state-wide rate
	 * leaves that row as it is. It still keeps the merchant's rate from adding to
	 * TaxJar's in the table, and is not one of the line's rates.
	 */
	public function test_zero_rate_leaves_the_rate_added_beside_a_state_wide_rate() {
		$this->reset_tax_rate_tables();

		// At priority 1, where TaxJar answers City at 0%.
		$catch_all_id = $this->insert_michigan_catch_all_rate();
		$catch_all    = $this->tax_rate_snapshot( $catch_all_id );

		$integration = $this->michigan_integration();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$nullified = $this->nullified_rate_ids();
		$this->assertCount( 1, $nullified, 'Expected a 0% row beside the merchant row.' );
		$this->assertSame( 1, $this->tax_rate_snapshot( $nullified[0] )['priority'] );
		$snapshot = $this->tax_rate_snapshot( $nullified[0] );

		$taxes = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$this->assertSame( $nullified, $this->nullified_rate_ids() );
		$this->assertSame( $snapshot, $this->tax_rate_snapshot( $nullified[0] ), 'The 0% row changed.' );
		$this->assertSame( $catch_all, $this->tax_rate_snapshot( $catch_all_id ), 'The merchant row changed.' );
		$this->assertSame( 3, $this->count_tax_rate_rows(), 'Expected the merchant row, the State row and one 0% row.' );
		$this->assertNotContains( $nullified[0], $this->looked_up_rate_ids( $taxes ) );

		// The table gives the town TaxJar's 6%, not the merchant's 6% on top.
		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001 );
		$this->assertNotContains( $catch_all_id, $gwinn['ids'] );
	}

	/**
	 * Recalculate keeps an order whose only line TaxJar answered as exempt untaxed, at an
	 * address with no rows of its own, though a merchant's state-wide rate applies there.
	 */
	public function test_admin_recalculate_keeps_an_exempt_line_untaxed_beside_a_state_wide_rate() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 4 ) );

		$order = $this->create_michigan_order( '49841', 'Gwinn' );
		$item  = current( $order->get_items() );
		$item->set_subtotal( 50 );
		$item->set_total( 50 );
		$item->save();

		$this->integration = $this->michigan_integration( true, false, 60 );
		$order             = $this->admin_recalculate( $this->integration, $order, '49841', 'Gwinn' );

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_cart_tax(), 0.001, 'TaxJar answered the $50 line as exempt' );
		$this->assertSame( array(), $this->order_tax_rate_ids( $order ) );
		$this->assertSame( 1, $this->count_tax_rate_rows(), 'Only the merchant row' );
	}

	/**
	 * A recurring cart whose only line TaxJar answered as exempt stays untaxed, at an
	 * address with no rows of its own, though a merchant's state-wide rate applies there.
	 * A recurring cart's exempt line is not marked as not taxable, so the cart's own
	 * answer is what keeps WooCommerce from taxing it at the merchant's rate.
	 */
	public function test_exempt_recurring_cart_stays_untaxed_beside_a_state_wide_rate() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 4 ) );

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		WC()->customer->set_billing_location( 'US', 'MI', '49841', 'Gwinn' );
		WC()->customer->set_shipping_location( 'US', 'MI', '49841', 'Gwinn' );

		// As Subscriptions builds it: a clone of the cart, with its key set.
		$recurring_cart                     = clone WC()->cart;
		$recurring_cart->recurring_cart_key = 'monthly';

		$integration = $this->michigan_integration( true, false, 60 );
		$saved_route = $GLOBALS['wp']->query_vars['rest_route'] ?? null;

		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $integration, 'override_cart_item_tax_rates' ), 10, 3 );
		try {
			$recurring_cart->calculate_totals();
			$integration->calculate_totals( $recurring_cart );
		} finally {
			remove_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $integration, 'override_cart_item_tax_rates' ), 10 );
			remove_all_actions( 'woocommerce_after_calculate_totals', 20 );
			$GLOBALS['wp']->query_vars['rest_route'] = $saved_route;
		}

		$this->assertSame( 'taxable', $this->product->get_tax_status(), 'The recurring cart marked its line as not taxable.' );
		$this->assertEqualsWithDelta( 0.0, (float) $recurring_cart->get_cart_contents_tax(), 0.001, 'Recurring cart tax' );
		$this->assertSame( 1, $this->count_tax_rate_rows(), 'Only the merchant row' );
	}

	/**
	 * Shipping answered at 0% stores no row either, and the answer says shipping is not
	 * taxed rather than leaving it to the table.
	 */
	public function test_shipping_answered_at_zero_stores_no_rate() {
		$this->reset_tax_rate_tables();

		$no_tax = array(
			'combined_tax_rate'    => 0.0,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.0,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.0,
		);

		$taxes = $this->lookup_michigan_taxes( $this->michigan_integration( true, true, null, $no_tax ), '49841', 'Gwinn', 10 );

		$this->assertSame( 0, $this->count_tax_rate_rows() );
		$this->assertSame( array(), $taxes['rate_ids']['shipping'] );
		$this->assertIsArray( $taxes['shipping_answer'] );
		$this->assertSame( array(), $taxes['shipping_answer']['rates'] );
	}

	/**
	 * A line taxed in a later lookup of the request gets a row, though shipping answered
	 * 0% for that row in an earlier one, before any line had written it.
	 */
	public function test_line_taxed_after_shipping_answered_zero_gets_a_row() {
		$this->reset_tax_rate_tables();

		$no_tax   = array(
			'combined_tax_rate'    => 0.0,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.0,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.0,
		);
		$line_tax = static function ( $line_item ) use ( $no_tax ) {
			if ( (float) $line_item['unit_price'] < 60 ) {
				return $no_tax;
			}

			return array_merge(
				$no_tax,
				array(
					'combined_tax_rate'    => 0.06,
					'state_sales_tax_rate' => 0.06,
				)
			);
		};

		$integration   = $this->michigan_integration( true, true, null, $no_tax, $line_tax );
		$this->product = WC_Helper_Product::create_simple_product();
		$lookup        = function ( $price, $shipping ) use ( $integration ) {
			return $integration->calculate_tax(
				array(
					'to_country'      => 'US',
					'to_state'        => 'MI',
					'to_zip'          => '49841',
					'to_city'         => 'Gwinn',
					'to_street'       => '1 Test St',
					'shipping_amount' => $shipping,
					'line_items'      => array(
						array(
							'id'               => $this->product->get_id() . '-abcdefabcdef-0',
							'quantity'         => 1,
							'product_tax_code' => '',
							'unit_price'       => $price,
							'discount'         => 0,
						),
					),
				)
			);
		};

		// An exempt line, and shipping at 0%: nothing is stored.
		$lookup( 50, 10 );
		$this->assertSame( 0, $this->count_tax_rate_rows() );

		// A recurring cart's line taxed at 6%, with no shipping.
		$taxes = $lookup( 100, 0 );

		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( $state_rows[0] )['tax_rate'] );
		$this->assertSame( array( 3 => $state_rows[0] ), $this->looked_up_rate_ids( $taxes ) );
	}

	/**
	 * The priorities of the rates an order item is taxed under.
	 *
	 * @param WC_Order_Item $item Order item.
	 * @return int[]
	 */
	private static function item_tax_priorities( $item ) {
		$priorities = array();
		foreach ( array_keys( $item->get_taxes()['total'] ) as $rate_id ) {
			$priorities[] = (int) WC_Tax::_get_tax_rate( $rate_id )['tax_rate_priority'];
		}
		sort( $priorities );

		return $priorities;
	}

	/**
	 * Albany, NY: a $150 and a $50 clothing line. The $50 line has county tax and no
	 * state tax, and the order has a state tax line for the $150 line only. Nothing is
	 * taxed under City or Special, so the order has no line for them.
	 */
	public function test_partly_exempt_line_gets_no_tax_under_the_rate_it_is_not_taxed_at() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$coat          = $this->priced_product( 150 );
		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $coat->get_id(), 1 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		try {
			$order = $this->store_api_checkout( $this->michigan_integration( true, false, null, null, self::partly_exempt_under_110() ) );
		} finally {
			$coat->delete( true );
		}

		// County (priority 2) 4% of both lines; state (priority 4) 4% of $150 only.
		$this->assertSame(
			array(
				2 => array( 4.0, 8.0 ),
				4 => array( 4.0, 6.0 ),
			),
			self::tax_lines_by_priority( $order )
		);

		foreach ( $order->get_items() as $item ) {
			if ( $item->get_product_id() === $this->product->get_id() ) {
				$this->assertSame( array( 2 ), self::item_tax_priorities( $item ), 'The $50 line: county only' );
				$this->assertEqualsWithDelta( 2.0, self::item_tax( $item ), 0.001, '$50 line tax' );
			} else {
				$this->assertSame( array( 2, 4 ), self::item_tax_priorities( $item ), 'The $150 line: county and state' );
				$this->assertEqualsWithDelta( 12.0, self::item_tax( $item ), 0.001, '$150 line tax' );
			}
		}
		$this->assertEqualsWithDelta( (float) WC()->cart->get_cart_contents_tax(), (float) $order->get_cart_tax(), 0.001, 'The order charges what the cart showed' );
	}

	/**
	 * A renewal TaxJar answers as exempt gives the subscription no tax lines, while the
	 * sign-up order keeps its state tax line.
	 */
	public function test_exempt_renewal_gives_the_subscription_no_tax_lines() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 100 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration    = $this->michigan_integration( true, false, 60 );
		$recurring_cart = null;
		$recurring      = self::total_a_recurring_cart( $integration, $box_key, 50, $recurring_cart );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		$this->assertSame( array( 4 => array( 6.0, 6.0 ) ), self::tax_lines_by_priority( $order ), 'Sign-up order' );

		$this->assertSame( array(), $recurring_cart->get_cart_contents_taxes(), 'Renewal cart taxes' );
		$subscription = new WC_Order();
		WC()->checkout->create_order_tax_lines( $subscription, $recurring_cart );
		$this->assertSame( array(), $subscription->get_taxes(), 'Subscription tax lines' );
	}

	/**
	 * The $0 sign-up order of a free trial has no tax lines. TaxJar answers a $0 line
	 * at the full rate, with nothing taxable.
	 */
	public function test_zero_priced_line_gets_no_tax_lines() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 0 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$answer = static function ( $line_item ) {
			return array(
				'combined_tax_rate'    => 0.06,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.06,
				'taxable_amount'       => (float) $line_item['unit_price'] * (float) $line_item['quantity'],
			);
		};

		$order = $this->store_api_checkout( $this->michigan_integration( true, false, null, null, $answer ) );

		$this->assertSame( array(), WC()->cart->get_cart_contents_taxes(), 'Cart taxes' );
		$this->assertSame( array(), self::tax_lines_by_priority( $order ), 'Order tax lines' );
	}

	/**
	 * Classic checkout and Subscriptions create the order from the cart without
	 * totalling it. An order or subscription TaxJar answered for with no tax lines
	 * records that no tax was charged; one with tax lines does not, and loses a record
	 * copied from another order.
	 */
	public function test_checkout_records_no_tax_charged_only_without_tax_lines() {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )->disableOriginalConstructor()->onlyMethods( array( '_log' ) )->getMock();
		$answers     = new ReflectionProperty( WC_Connect_TaxJar_Integration::class, 'response_line_items' );
		$answers->setAccessible( true );

		$untaxed = new WC_Order();
		$integration->record_no_tax_charged_at_checkout( $untaxed );
		$this->assertFalse( $untaxed->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'No answer, no record' );

		$answers->setValue( $integration, array( '1-a-1' => (object) array( 'combined_tax_rate' => 0 ) ) );
		$integration->record_no_tax_charged_at_checkout( $untaxed );
		$this->assertSame( 'yes', $untaxed->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Answered, no tax lines' );

		$taxed = new WC_Order();
		$taxed->update_meta_data( '_wc_connect_taxjar_no_tax_charged', 'yes' );
		$line = new WC_Order_Item_Tax();
		$line->set_rate_id( 1 );
		$line->set_tax_total( 1 );
		$taxed->add_item( $line );
		$integration->record_no_tax_charged_at_checkout( $taxed );
		$this->assertFalse( $taxed->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'Tax lines' );
	}

	/**
	 * Rows of two tax classes at one address keep their own rates: a lower rate in the
	 * second class isn't raised to the first's.
	 */
	public function test_rate_rows_of_two_tax_classes_keep_their_own_rates() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$coat = $this->priced_product( 100 );
		$hat  = $this->priced_product( 50 );
		$hat->set_tax_class( 'reduced-rate' );
		$hat->save();
		WC()->cart->add_to_cart( $coat->get_id(), 1 );
		WC()->cart->add_to_cart( $hat->get_id(), 1 );

		$answers = static function ( $line_item ) {
			$rate = (float) $line_item['unit_price'] >= 100 ? 0.06 : 0.03;

			return array(
				'combined_tax_rate'    => $rate,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => $rate,
			);
		};
		$order   = $this->store_api_checkout( $this->michigan_integration( true, false, null, null, $answers ) );

		$percents = array();
		foreach ( $order->get_items( 'tax' ) as $line ) {
			if ( 0.0 !== (float) $line->get_tax_total() ) {
				$percents[] = (float) $line->get_rate_percent();
			}
		}
		sort( $percents );
		$this->assertSame( array( 3.0, 6.0 ), $percents, 'Each class shows its own state rate' );

		$coat->delete( true );
		$hat->delete( true );
	}

	/**
	 * Rows of two addresses keep their own rates: a lower rate at the second address isn't
	 * raised to the first's, when one request looks up both.
	 */
	public function test_rate_rows_of_two_addresses_keep_their_own_rates() {
		$this->reset_tax_rate_tables();

		$answers     = static function () {
			static $rate = 0.06;
			$answer      = array(
				'combined_tax_rate'    => $rate,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => $rate,
			);
			$rate        = 0.03;

			return $answer;
		};
		$integration = $this->michigan_integration( true, false, null, null, $answers );

		$first  = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$second = $this->lookup_michigan_taxes( $integration, '49855', 'Marquette' );

		$first_ids  = $this->looked_up_rate_ids( $first );
		$second_ids = $this->looked_up_rate_ids( $second );
		$this->assertSame( '6.0000', WC_Tax::_get_tax_rate( end( $first_ids ) )['tax_rate'], 'State rate at the first address' );
		$this->assertSame( '3.0000', WC_Tax::_get_tax_rate( end( $second_ids ) )['tax_rate'], 'State rate at the second address' );
	}

	/**
	 * The rate rows remember the highest line answer for one order's lookup only. A
	 * process that recalculates several orders (a REST batch, WP-CLI, a scheduled job)
	 * still writes a later order's lower answer for the same row.
	 */
	public function test_a_later_order_in_the_same_process_writes_its_own_rate() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$answers     = static function () {
			static $rate = 0.06;
			$answer      = array(
				'combined_tax_rate'    => $rate,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => $rate,
			);
			$rate        = 0.03;

			return $answer;
		};
		$integration = $this->michigan_integration( true, false, null, null, $answers );

		$first  = $this->admin_recalculate( $integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );
		$second = $this->admin_recalculate( $integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		$this->assertEqualsWithDelta( 6.0, (float) $first->get_cart_tax(), 0.001, 'First order: 6% of $100' );
		$this->assertEqualsWithDelta( 3.0, (float) $second->get_cart_tax(), 0.001, 'Second order: 3% of $100' );
		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$this->assertSame( '3.0000', WC_Tax::_get_tax_rate( reset( $state_rows ) )['tax_rate'], 'The row holds the second order\'s own answer' );
	}

	/**
	 * Shipping shares the Standard class's rows with the lines, and WooCommerce charges it
	 * what the row holds. So the row ends on shipping's own answer, also when a line in the
	 * same lookup answered higher.
	 */
	public function test_shipping_answer_is_what_the_row_holds_after_a_higher_line() {
		$this->reset_tax_rate_tables();

		$shipping_tax = array(
			'combined_tax_rate'    => 0.02,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.0,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.02,
		);
		$line_tax     = static function () use ( $shipping_tax ) {
			return array_merge(
				$shipping_tax,
				array(
					'combined_tax_rate'    => 0.06,
					'state_sales_tax_rate' => 0.06,
				)
			);
		};

		$integration = $this->michigan_integration( true, true, null, $shipping_tax, $line_tax );
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn', 10 );

		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertSame( '2.0000', WC_Tax::_get_tax_rate( reset( $state_rows ) )['tax_rate'] );

		// A second lookup in the request, as a recurring cart makes, ends the same way.
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn', 10 );

		$this->assertSame( '2.0000', WC_Tax::_get_tax_rate( reset( $state_rows ) )['tax_rate'], 'After a second lookup' );
	}

	/**
	 * A later lookup in the request with no shipping breakdown leaves the row on shipping's
	 * answer. The row stays marked for shipping, so the line's higher rate would otherwise
	 * be charged on shipping again by a later calculation with no lookup.
	 *
	 * Live TaxJar sends a shipping breakdown for $0 shipping when shipping is taxable. This
	 * Michigan answer leaves it out for $0, which stands for any lookup without one.
	 */
	public function test_lookup_without_shipping_keeps_the_row_on_shippings_answer() {
		$this->reset_tax_rate_tables();

		$shipping_tax = array(
			'combined_tax_rate'    => 0.02,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.0,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.02,
		);
		$line_tax     = static function () use ( $shipping_tax ) {
			return array_merge(
				$shipping_tax,
				array(
					'combined_tax_rate'    => 0.06,
					'state_sales_tax_rate' => 0.06,
				)
			);
		};

		$integration = $this->michigan_integration( true, true, null, $shipping_tax, $line_tax );
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn', 10 );
		// The synced sign-up order of WOOTAX-399: $0 shipping, after the recurring cart's lookup.
		$taxes = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn', 0 );

		$this->assertArrayNotHasKey( 'shipping', $taxes['rate_ids'], 'The second lookup has no shipping breakdown.' );
		$state_rows = $this->tax_rate_ids_at_priority( 4 );
		$this->assertCount( 1, $state_rows );
		$state_row = WC_Tax::_get_tax_rate( reset( $state_rows ) );
		$this->assertSame( '2.0000', $state_row['tax_rate'], 'State rate' );
		$this->assertSame( '1', (string) $state_row['tax_rate_shipping'], 'The row still applies to shipping.' );
	}

	/**
	 * A line priced differently in the recurring cart is taxed by each cart's own answer:
	 * the recurring cart's and the order's.
	 *
	 * The recurring cart gets a product of its own here. Subscriptions shares the product
	 * objects between the carts, which this test leaves out.
	 */
	public function test_checkout_with_a_recurring_cart_taxes_each_cart_by_its_own_answer() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 100 );
		$box_key       = WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$integration    = $this->michigan_integration( true, false, 60 );
		$recurring_cart = null;
		$recurring      = self::total_a_recurring_cart( $integration, $box_key, 50, $recurring_cart );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		$this->assertInstanceOf( WC_Cart::class, $recurring_cart );
		$this->assertEqualsWithDelta( 0.0, (float) $recurring_cart->get_cart_contents_tax(), 0.001, 'TaxJar answered the $50 renewal as exempt' );
		// $100 first payment at 6%.
		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart tax' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Order tax' );
	}

	/**
	 * A product bought once and on subscription in the same cart: each order line still
	 * finds the main cart's answer by the cart item it was created from, though the
	 * recurring cart holds only the subscription line.
	 */
	public function test_checkout_with_a_recurring_cart_finds_each_line_of_one_product_by_its_cart_item() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$subscription_key = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'subscription' => 'monthly' ) );
		WC()->cart->cart_contents[ $subscription_key ]['data']->set_price( 120 );

		$integration = $this->michigan_integration( true, false, 60 );
		$recurring   = self::total_a_recurring_cart( $integration, $subscription_key );
		try {
			$order = $this->store_api_checkout( $integration );
		} finally {
			remove_filter( 'woocommerce_calculated_total', $recurring, 10 );
		}

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 0.0, $taxed['50'], 0.001, 'TaxJar answered the $50 cart line as exempt' );
		$this->assertEqualsWithDelta( 7.2, $taxed['120'], 0.001, '$120 at 6%' );
	}

	/**
	 * The cart shows the tax the order charges for a line TaxJar answered as partly
	 * exempt, though its rows were last written by a line taxed at other components.
	 */
	public function test_cart_and_order_agree_on_a_partly_exempt_line() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$shirt         = $this->priced_product( 50 );
		$this->product = $this->priced_product( 100 );
		$shirt_key     = WC()->cart->add_to_cart( $shirt->get_id(), 1 );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		// The $50 line: no state tax, 2% city tax. The $100 line: 6% state tax only.
		$integration = $this->michigan_integration(
			true,
			false,
			null,
			null,
			function ( $line_item ) {
				$partly_exempt = (float) $line_item['unit_price'] < 60;

				return array(
					'combined_tax_rate'    => $partly_exempt ? 0.02 : 0.06,
					'city_tax_rate'        => $partly_exempt ? 0.02 : 0.0,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.0,
					'state_sales_tax_rate' => $partly_exempt ? 0.0 : 0.06,
				);
			}
		);

		$order = $this->store_api_checkout( $integration );

		$this->assertEqualsWithDelta( 1.0, (float) WC()->cart->get_cart_item( $shirt_key )['line_tax'], 0.001, 'Cart: $50 at 2%' );
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_product_id() === $shirt->get_id() ) {
				$this->assertEqualsWithDelta( 1.0, self::item_tax( $item ), 0.001, 'Order: $50 at 2%' );
			}
		}
		$this->assertEqualsWithDelta( 7.0, (float) $order->get_cart_tax(), 0.001 );

		$shirt->delete( true );
	}

	/**
	 * In the cart and on the order, two taxed lines of the same product at different
	 * prices each use their own answer.
	 */
	public function test_cart_and_order_tax_each_line_of_one_product_by_its_own_answer() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$this->product = $this->priced_product( 50 );
		$plain_key     = WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$add_on_key    = WC()->cart->add_to_cart( $this->product->get_id(), 1, 0, array(), array( 'add_on' => 'gift wrap' ) );
		WC()->cart->cart_contents[ $add_on_key ]['data']->set_price( 120 );

		// The $50 line: 2% city tax only. The $120 line: 6% state tax only.
		$integration = $this->michigan_integration(
			true,
			false,
			null,
			null,
			function ( $line_item ) {
				$under = (float) $line_item['unit_price'] < 60;

				return array(
					'combined_tax_rate'    => $under ? 0.02 : 0.06,
					'city_tax_rate'        => $under ? 0.02 : 0.0,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.0,
					'state_sales_tax_rate' => $under ? 0.0 : 0.06,
				);
			}
		);

		$order = $this->store_api_checkout( $integration );

		$this->assertEqualsWithDelta( 1.0, (float) WC()->cart->get_cart_item( $plain_key )['line_tax'], 0.001, 'Cart: $50 at 2%' );
		$this->assertEqualsWithDelta( 7.2, (float) WC()->cart->get_cart_item( $add_on_key )['line_tax'], 0.001, 'Cart: $120 at 6%' );

		$taxed = array();
		foreach ( $order->get_items() as $item ) {
			$taxed[ (string) (float) $item->get_total() ] = self::item_tax( $item );
		}
		$this->assertEqualsWithDelta( 1.0, $taxed['50'], 0.001, 'Order: $50 at 2%' );
		$this->assertEqualsWithDelta( 7.2, $taxed['120'], 0.001, 'Order: $120 at 6%' );
	}

	/**
	 * A merchant's own row for a town that has been looked up, at a priority none of
	 * the components uses, is left alone by the lookup, so the table still stacks it
	 * on top of the components. Recalculate must charge what TaxJar returned anyway,
	 * as checkout does.
	 */
	public function test_admin_recalculate_charges_the_looked_up_rate_beside_a_local_merchant_rate() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		// Gwinn has been looked up before; the merchant then adds a rate for its ZIP.
		$this->lookup_michigan_taxes( $this->michigan_integration(), '49841', 'Gwinn' );

		$local_id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'MI',
				'tax_rate_name'     => 'Local',
				'tax_rate_priority' => 5,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => '6.0000',
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $local_id, '49841' );
		$local = $this->tax_rate_snapshot( $local_id );

		$this->assertEqualsWithDelta( 12.0, $this->michigan_rates_from_table( '49841', 'Gwinn' )['percent'], 0.0001, 'The table should stack the local row.' );

		$this->integration = $this->michigan_integration();
		$order             = $this->admin_recalculate( $this->integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Cart tax' );
		$this->assertNotContains( $local_id, $this->order_tax_rate_ids( $order ), 'The local row was charged on top of the looked-up rates.' );

		// The lookup left the merchant's local row alone and added nothing beside it.
		$this->assertSame( $local, $this->tax_rate_snapshot( $local_id ), 'The local row changed.' );
		$this->assertSame( array( $local_id ), $this->tax_rate_ids_at_priority( 5 ) );
	}

	/**
	 * Without an answer from TaxJar, Recalculate keeps WooCommerce's result, as before.
	 */
	public function test_admin_recalculate_without_an_answer_leaves_the_rate_table_result() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();

		$this->integration = $this->michigan_integration( false );
		$order             = $this->admin_recalculate( $this->integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001 );
		$this->assertSame( array( $catch_all_id ), $this->order_tax_rate_ids( $order ) );
	}

	/**
	 * The looked-up rate ids apply to the recalculation they were looked up for. A later
	 * recalculation of the same order in the same request, for another address, must
	 * read the rate table again rather than reuse Gwinn's rates.
	 */
	public function test_admin_recalculate_rate_ids_do_not_outlive_the_recalculation() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$this->integration = $this->michigan_integration();
		$order             = $this->admin_recalculate( $this->integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this->integration, 'override_order_item_taxes' ), 10, 2 );
		try {
			$order->calculate_taxes(
				array(
					'country'  => 'US',
					'state'    => 'MI',
					'postcode' => '48226',
					'city'     => 'DETROIT',
				)
			);
		} finally {
			remove_action( 'woocommerce_order_item_after_calculate_taxes', array( $this->integration, 'override_order_item_taxes' ), 10 );
		}

		// Nobody looked Detroit up: the catch-all is the only row that matches it.
		$this->assertSame( array( $catch_all_id ), $this->order_tax_rate_ids( $order ) );
	}

	/**
	 * Record every tax item saved to an order from here on.
	 *
	 * Other plugins see each one through `woocommerce_new_order_item`, so a tax item
	 * that is saved and dropped again still reaches them.
	 *
	 * @return ArrayObject Saved tax items, filled as they are saved.
	 */
	private function record_new_tax_items() {
		$saved = new ArrayObject();

		add_action(
			'woocommerce_new_order_item',
			function ( $item_id, $item ) use ( $saved ) {
				if ( $item instanceof WC_Order_Item_Tax ) {
					$saved[] = array(
						'rate_id' => (int) $item->get_rate_id(),
						'label'   => (string) $item->get_label(),
					);
				}
			},
			10,
			2
		);

		return $saved;
	}

	/**
	 * Recalculate saves only the tax items WooCommerce builds from the looked-up rates.
	 *
	 * Each saved tax item names a rate row and carries its label, and no notice is
	 * raised along the way. The order's tax lines are the four rows the lookup wrote,
	 * under their own names.
	 */
	public function test_admin_recalculate_saves_no_tax_item_without_a_rate() {
		$this->require_taxes_controller();
		$this->reset_tax_rate_tables();

		$saved = $this->record_new_tax_items();

		$this->integration = $this->michigan_integration_taxing_every_rate();
		$order             = $this->admin_recalculate( $this->integration, $this->create_michigan_order( '49841', 'Gwinn' ), '49841', 'Gwinn' );

		$this->assertArrayNotHasKey( 'wpdb::prepare', $this->caught_doing_it_wrong );

		// The lookup wrote one row per component, at priorities 1 to 4 and nowhere else.
		$component_ids = array();
		foreach ( array( 1, 2, 3, 4 ) as $priority ) {
			$at_priority = $this->tax_rate_ids_at_priority( $priority );
			$this->assertCount( 1, $at_priority, "Priority $priority" );
			$component_ids[] = $at_priority[0];
		}
		$this->assertSame( 4, $this->count_tax_rate_rows() );

		// One tax item per component, each under its own row's name. A tax item saved
		// without a rate gets id 1 and the fallback label "Tax", so a name check is
		// what tells it apart when the first component happens to be row 1.
		$expected = array();
		foreach ( $component_ids as $rate_id ) {
			$expected[] = array(
				'rate_id' => $rate_id,
				'label'   => $this->tax_rate_snapshot( $rate_id )['name'],
			);
		}
		$this->assertEqualsCanonicalizing( $expected, $saved->getArrayCopy() );

		$this->assertEqualsCanonicalizing( $component_ids, $this->order_tax_rate_ids( $order ) );
		foreach ( $order->get_taxes() as $tax ) {
			$this->assertSame( $this->tax_rate_snapshot( $tax->get_rate_id() )['name'], $tax->get_label() );
		}

		// $100 at TaxJar's 6%.
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Cart tax' );
	}

	/**
	 * Saving an order's items in the admin looks the tax up too. It must not save a
	 * tax item of its own: WooCommerce rebuilds the order's tax items right after.
	 */
	public function test_saving_order_items_saves_no_tax_item_without_a_rate() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->reset_tax_rate_tables();

		$order = $this->create_michigan_order( '49841', 'Gwinn' );
		$saved = $this->record_new_tax_items();

		$this->integration = $this->michigan_integration_taxing_every_rate();

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore after the simulated request.
		$_POST      = array(
			'order_id' => $order->get_id(),
			'country'  => 'US',
			'state'    => 'MI',
			'postcode' => '49841',
			'city'     => 'Gwinn',
			'street'   => '1 Test St',
		);
		add_action( 'woocommerce_before_save_order_items', array( $this->integration, 'calculate_backend_totals' ), 20 );

		try {
			wc_save_order_items( $order->get_id(), array() );
		} finally {
			$_POST = $saved_post;
			remove_action( 'woocommerce_before_save_order_items', array( $this->integration, 'calculate_backend_totals' ), 20 );
		}

		$this->assertSame( 4, $this->count_tax_rate_rows(), 'The lookup did not run.' );
		$this->assertArrayNotHasKey( 'wpdb::prepare', $this->caught_doing_it_wrong );
		$this->assertSame( array(), $saved->getArrayCopy() );
		$this->assertSame( array(), $this->order_tax_rate_ids( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Ask the Michigan integration for a $100 item shipped to a Michigan address, the
	 * way checkout and Recalculate do. Writes the components to the rate table.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration under test.
	 * @param string                        $zip         Postcode.
	 * @param string                        $city        City.
	 * @param float                         $shipping    Shipping amount.
	 * @return array calculate_tax() result.
	 */
	private function lookup_michigan_taxes( $integration, $zip, $city, $shipping = 0 ) {
		if ( ! $this->product ) {
			$this->product = WC_Helper_Product::create_simple_product();
		}

		WC()->customer->set_is_vat_exempt( false );

		$taxes = $integration->calculate_tax(
			array(
				'to_country'      => 'US',
				'to_state'        => 'MI',
				'to_zip'          => $zip,
				'to_city'         => $city,
				'to_street'       => '1 Test St',
				'shipping_amount' => $shipping,
				'line_items'      => array(
					array(
						'id'               => $this->product->get_id() . '-abcdefabcdef-0',
						'quantity'         => 1,
						'product_tax_code' => '',
						'unit_price'       => 100,
						'discount'         => 0,
					),
				),
			)
		);

		$this->assertIsArray( $taxes, 'The lookup did not complete.' );

		return $taxes;
	}

	/**
	 * The rate ids a lookup returned for its one line item, which checkout applies.
	 *
	 * @param array $taxes calculate_tax() result.
	 * @return int[]
	 */
	private function looked_up_rate_ids( $taxes ) {
		$line_rate_ids = $taxes['rate_ids'][ $this->product->get_id() . '-abcdefabcdef-0' ] ?? array();

		return array_map( 'intval', $line_rate_ids );
	}

	/**
	 * Ids of the rows at a priority, oldest first.
	 *
	 * @param int $priority Priority.
	 * @return int[]
	 */
	private function tax_rate_ids_at_priority( $priority ) {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_priority = %d ORDER BY tax_rate_id", $priority ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
	}

	/**
	 * Merchant state-wide row priorities no component uses.
	 *
	 * @return array
	 */
	public function state_wide_priorities_above_the_components() {
		return array(
			'first priority no component uses' => array( 5 ),
			'far above the components'         => array( 9 ),
		);
	}

	/**
	 * A state-wide row at a priority none of the components uses would stack on top of
	 * them, so the lookup adds a 0% row for the looked-up town at that priority. The
	 * table then gives the town what TaxJar returned, every other address still gets
	 * the merchant's row, and the merchant's row is not changed.
	 *
	 * @dataProvider state_wide_priorities_above_the_components
	 *
	 * @param int $priority Merchant row priority.
	 */
	public function test_lookup_shadows_a_state_wide_rate_above_the_components( $priority ) {
		global $wpdb;

		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => $priority ) );
		$catch_all = $this->tax_rate_snapshot( $catch_all_id );

		$taxes = $this->lookup_michigan_taxes( $this->michigan_integration_taxing_every_rate(), '49841', 'Gwinn' );

		$this->assertSame( 6, $this->count_tax_rate_rows(), 'Expected the merchant row, four components and one 0% row.' );
		$this->assertSame( $catch_all, $this->tax_rate_snapshot( $catch_all_id ), 'The merchant row changed.' );

		$at_priority = array_values( array_diff( $this->tax_rate_ids_at_priority( $priority ), array( $catch_all_id ) ) );
		$this->assertCount( 1, $at_priority, 'Expected one row beside the merchant row at its priority.' );
		$shadow_id = $at_priority[0];

		$this->assertSame(
			array(
				'country'   => 'US',
				'state'     => 'MI',
				'name'      => 'MARQUETTE GWINN : Manual Rate Nullified (Automated Taxes)',
				'priority'  => $priority,
				'rate'      => '0.0000',
				'postcodes' => array( '49841' ),
				'cities'    => array( 'GWINN' ),
			),
			$this->tax_rate_snapshot( $shadow_id )
		);
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_shipping FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id = %d", $shadow_id ) ), 'The 0% row must not be marked for shipping, or orders get a $0 tax line for it.' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( array_merge( $this->looked_up_rate_ids( $taxes ), array( $shadow_id ) ), $gwinn['ids'] );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001, 'Gwinn tax rate' );

		$unlooked_up = array(
			'49855' => 'Marquette',
			'48226' => 'Detroit',
		);

		foreach ( $unlooked_up as $zip => $city ) {
			$rates = $this->michigan_rates_from_table( (string) $zip, $city );
			$this->assertSame( array( $catch_all_id ), $rates['ids'], "$city should fall back to the merchant row." );
			$this->assertEqualsWithDelta( 6.0, $rates['percent'], 0.0001, "$city tax rate" );
		}
	}

	/**
	 * Where the components already take the merchant row's priority they outrank it,
	 * so nothing is added.
	 *
	 * @testWith [1]
	 *           [4]
	 *
	 * @param int $priority Merchant row priority.
	 */
	public function test_lookup_adds_no_rate_beside_a_state_wide_rate_the_components_outrank( $priority ) {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => $priority ) );

		$taxes = $this->lookup_michigan_taxes( $this->michigan_integration_taxing_every_rate(), '49841', 'Gwinn' );

		$this->assertSame( 5, $this->count_tax_rate_rows() );
		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( $this->looked_up_rate_ids( $taxes ), $gwinn['ids'] );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001 );
	}

	/**
	 * The next lookup for the same town finds the 0% row at the merchant's priority,
	 * not the merchant row, so it adds nothing. Another town gets its own.
	 */
	public function test_lookup_beside_a_state_wide_rate_is_stable_across_lookups() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );
		$catch_all = $this->tax_rate_snapshot( $catch_all_id );

		$integration = $this->michigan_integration_taxing_every_rate();

		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( 6, $this->count_tax_rate_rows() );

		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$this->assertSame( 6, $this->count_tax_rate_rows(), 'A repeat lookup added rows.' );
		$this->assertSame( $gwinn, $this->michigan_rates_from_table( '49841', 'Gwinn' ) );

		$this->lookup_michigan_taxes( $integration, '48226', 'Detroit' );
		$this->assertSame( 11, $this->count_tax_rate_rows() );
		$this->lookup_michigan_taxes( $integration, '48226', 'Detroit' );
		$this->assertSame( 11, $this->count_tax_rate_rows(), 'A repeat lookup added rows.' );

		$this->assertSame( $catch_all, $this->tax_rate_snapshot( $catch_all_id ), 'The merchant row changed.' );
		$this->assertEqualsWithDelta( 6.0, $this->michigan_rates_from_table( '48226', 'Detroit' )['percent'], 0.0001 );
		$this->assertEqualsWithDelta( 6.0, $this->michigan_rates_from_table( '49855', 'Marquette' )['percent'], 0.0001 );
	}

	/**
	 * Shipping read from the table gets what TaxJar returned for shipping: the state
	 * rate when TaxJar taxes shipping, nothing when it does not. The merchant row
	 * taxes shipping, so without the 0% row it would add 6% either way.
	 *
	 * @testWith [5, true, 6.0]
	 *           [5, false, 0.0]
	 *           [9, true, 6.0]
	 *           [9, false, 0.0]
	 *
	 * @param int   $priority        Merchant row priority.
	 * @param bool  $freight_taxable Whether TaxJar taxes shipping.
	 * @param float $expected        Expected shipping tax percentage.
	 */
	public function test_lookup_beside_a_state_wide_rate_gives_shipping_the_looked_up_rate( $priority, $freight_taxable, $expected ) {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => $priority ) );

		$this->lookup_michigan_taxes( $this->michigan_integration( true, $freight_taxable ), '49841', 'Gwinn', 10 );

		$rates = WC_Tax::find_shipping_rates(
			array(
				'country'   => 'US',
				'state'     => 'MI',
				'postcode'  => '49841',
				'city'      => 'GWINN',
				'tax_class' => '',
			)
		);

		$this->assertEqualsWithDelta( $expected, (float) array_sum( wp_list_pluck( $rates, 'rate' ) ), 0.0001 );
		$this->assertArrayNotHasKey( $catch_all_id, $rates );
	}

	/**
	 * An order taxed from the table alone, as REST and POS orders are, gets the rate
	 * TaxJar returned for a town that has been looked up.
	 *
	 * WooCommerce also records the 0% row as a $0 tax item, beside the $0 items TaxJar's
	 * own zero components already leave. The tax charged is right; the extra item is a
	 * known leftover, pinned here so a change to it is deliberate.
	 */
	public function test_table_only_order_is_taxed_at_the_looked_up_rate_beside_a_state_wide_rate() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$looked_up  = $this->looked_up_rate_ids( $this->lookup_michigan_taxes( $this->michigan_integration(), '49841', 'Gwinn' ) );
		$shadow_ids = array_values( array_diff( $this->tax_rate_ids_at_priority( 5 ), array( $catch_all_id ) ) );

		// No plugin hook is registered here, so WooCommerce reads the rate table.
		$order = $this->create_michigan_order( '49841', 'Gwinn' );
		$order->calculate_totals();

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001 );
		$this->assertNotContains( $catch_all_id, $this->order_tax_rate_ids( $order ) );
		$this->assertEqualsCanonicalizing( array_merge( $looked_up, $shadow_ids ), $this->order_tax_rate_ids( $order ) );
		foreach ( $order->get_taxes() as $tax ) {
			if ( in_array( (int) $tax->get_rate_id(), $shadow_ids, true ) ) {
				$this->assertSame( 0.0, (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total(), 'The 0% row must not charge anything.' );
			}
		}
	}

	/**
	 * Checkout applies only the rate ids TaxJar returned, so the 0% row is never
	 * among them: it exists only to stop the table from stacking.
	 */
	public function test_checkout_rates_leave_out_the_rate_added_beside_a_state_wide_rate() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$this->integration = $this->michigan_integration_taxing_every_rate();
		$taxes             = $this->lookup_michigan_taxes( $this->integration, '49841', 'Gwinn' );

		$shadow_ids = array_values( array_diff( $this->tax_rate_ids_at_priority( 5 ), array( $catch_all_id ) ) );
		$this->assertCount( 1, $shadow_ids );
		$this->assertNotContains( $shadow_ids[0], $this->looked_up_rate_ids( $taxes ) );

		$this->set_private_property( 'response_rate_ids', $taxes['rate_ids'] );
		$table_rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'MI',
				'postcode'  => '49841',
				'city'      => 'GWINN',
				'tax_class' => '',
			)
		);
		$item        = (object) array( 'product' => $this->product );
		$applied     = $this->integration->override_cart_item_tax_rates( $table_rates, $item, WC()->cart );

		$this->assertSame( $this->looked_up_rate_ids( $taxes ), array_keys( $applied ) );
		$this->assertEqualsWithDelta( 6.0, (float) array_sum( wp_list_pluck( $applied, 'rate' ) ), 0.0001 );
	}

	/**
	 * VAT rows are country-wide, so nothing is added beside a merchant row for a VAT
	 * lookup. The merchant's first row takes the VAT component, as before; the one at
	 * priority 5 must be left with no row beside it.
	 */
	public function test_vat_lookup_adds_no_rate_beside_a_country_wide_rate() {
		$this->reset_tax_rate_tables();

		foreach ( array( 1, 5 ) as $priority ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'DE',
					'tax_rate_state'    => '',
					'tax_rate_name'     => 'MwSt',
					'tax_rate_priority' => $priority,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate'          => '19.0000',
					'tax_rate_class'    => '',
				)
			);
		}
		$merchant_p5 = $this->tax_rate_ids_at_priority( 5 );

		$this->product = WC_Helper_Product::create_simple_product();
		$line_id       = $this->product->get_id() . '-abcdefabcdef-0';

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();
		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'MI',
				'postcode' => '49855',
				'city'     => 'Marquette',
				'street'   => '1 Main St',
			)
		);
		$integration->method( 'smartcalcs_cache_request' )->willReturn(
			array(
				'body' => wp_json_encode(
					array(
						'tax' => array(
							'rate'            => 0.19,
							'freight_taxable' => true,
							'has_nexus'       => true,
							'breakdown'       => array(
								'line_items' => array(
									array(
										'id'               => $line_id,
										'combined_tax_rate' => 0.19,
										'country_tax_rate' => 0.19,
									),
								),
							),
						),
					)
				),
			)
		);

		WC()->customer->set_is_vat_exempt( false );
		$taxes = $integration->calculate_tax(
			array(
				'to_country'      => 'DE',
				'to_state'        => '',
				'to_zip'          => '10115',
				'to_city'         => 'Berlin',
				'shipping_amount' => 0,
				'line_items'      => array(
					array(
						'id'               => $line_id,
						'quantity'         => 1,
						'product_tax_code' => '',
						'unit_price'       => 100,
						'discount'         => 0,
					),
				),
			)
		);

		$this->assertIsArray( $taxes, 'The lookup did not complete.' );
		$this->assertSame( 'VAT', WC_Tax::_get_tax_rate( $taxes['rate_ids'][ $line_id ][0] )['tax_rate_name'], 'Expected the VAT path.' );
		$this->assertSame( $merchant_p5, $this->tax_rate_ids_at_priority( 5 ), 'A row was added beside the merchant row.' );
		$this->assertSame( 2, $this->count_tax_rate_rows() );
	}

	/**
	 * An address with no postcode or city could only get a row as broad as the one it
	 * is meant to outrank, so nothing is added.
	 */
	public function test_shadowing_a_state_wide_rate_needs_a_postcode_or_city() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$location = array(
			'to_country' => 'US',
			'to_state'   => 'MI',
			'to_zip'     => '',
			'to_city'    => '',
		);

		$this->invoke_protected_method( 'shadow_unscoped_rates_above_components', array( $location, '', array( 1, 2, 3, 4 ), array() ) );

		$this->assertSame( array( $catch_all_id ), $this->tax_rate_ids_at_priority( 5 ) );
		$this->assertSame( 1, $this->count_tax_rate_rows() );
	}

	/**
	 * Insert a Michigan rate row the way a merchant would, limited to the given
	 * postcodes and cities.
	 *
	 * @param int    $priority  Priority.
	 * @param float  $rate      Rate percentage.
	 * @param string $name      Row name.
	 * @param string $postcodes Postcodes, `;`-separated, or empty.
	 * @param string $cities    Cities, `;`-separated, or empty.
	 * @param string $tax_class Tax class slug.
	 * @return int Tax rate id.
	 */
	private function insert_michigan_rate( $priority, $rate, $name, $postcodes = '', $cities = '', $tax_class = '' ) {
		$rate_id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'MI',
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => $rate,
				'tax_rate_class'    => $tax_class,
			)
		);

		WC_Tax::_update_tax_rate_postcodes( $rate_id, $postcodes );
		WC_Tax::_update_tax_rate_cities( $rate_id, $cities );

		return $rate_id;
	}

	/**
	 * TaxJar's answer for Gwinn with a 1% special district, then without one.
	 *
	 * @return array{0: array, 1: array} Components by TaxJar key: before, after.
	 */
	private function gwinn_answers_before_and_after_a_special_district_ends() {
		return array(
			array(
				'combined_tax_rate'    => 0.07,
				'city_tax_rate'        => 0.005,
				'county_tax_rate'      => 0.005,
				'special_tax_rate'     => 0.01,
				'state_sales_tax_rate' => 0.05,
			),
			array(
				'combined_tax_rate'    => 0.06,
				'city_tax_rate'        => 0.005,
				'county_tax_rate'      => 0.005,
				'state_sales_tax_rate' => 0.05,
			),
		);
	}

	/**
	 * When TaxJar returns fewer rates for a town than it did before, the rows the
	 * earlier lookup wrote above the new ones go.
	 *
	 * The first lookup writes City, County, Special and State at priorities 1 to 4.
	 * The second writes City, County and State at 1 to 3, reusing the rows at those
	 * priorities. Left in place, the old State row at priority 4 would still match the
	 * town, and anything taxed from the table would charge the state rate twice.
	 */
	public function test_lookup_with_fewer_rates_removes_the_rows_it_no_longer_returns() {
		$this->reset_tax_rate_tables();

		list( $before, $after ) = $this->gwinn_answers_before_and_after_a_special_district_ends();

		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $before ), '49841', 'Gwinn' );
		$this->assertSame( 4, $this->count_tax_rate_rows() );
		// 0.5% + 0.5% + 1% + 5%.
		$this->assertEqualsWithDelta( 7.0, $this->michigan_rates_from_table( '49841', 'Gwinn' )['percent'], 0.0001 );

		$taxes = $this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $after ), '49841', 'Gwinn' );

		$this->assertSame( 3, $this->count_tax_rate_rows() );
		$this->assertSame( array(), $this->tax_rate_ids_at_priority( 4 ) );

		// 0.5% + 0.5% + 5%, from exactly the rows checkout applies.
		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( $this->looked_up_rate_ids( $taxes ), $gwinn['ids'] );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001 );
	}

	/**
	 * An order taxed at a row a later lookup removed keeps that tax line's name, code
	 * and percent when its items are saved again.
	 *
	 * WooCommerce's update_taxes() reads them back from the rate table, which no longer
	 * has the row, so the line would turn into "Tax" at 0% with its amount kept. A later
	 * REST edit re-applies the percent recorded on the line, so it would charge 0%.
	 */
	public function test_order_keeps_the_details_of_a_rate_a_lookup_removed() {
		$this->reset_tax_rate_tables();
		add_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10, 1 );

		list( $before, $after ) = $this->gwinn_answers_before_and_after_a_special_district_ends();
		$rate_ids               = $this->looked_up_rate_ids( $this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $before ), '49841', 'Gwinn' ) );

		// The $100 item taxed at City, County (0.5% each), Special (1%) and State (5%), as checkout records it.
		$order = $this->create_michigan_order( '49841', 'Gwinn' );
		$item  = current( $order->get_items() );
		$taxes = array_combine( $rate_ids, array( '0.5', '0.5', '1', '5' ) );
		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$item->save();
		$order->update_taxes();

		// The second lookup reuses the rows at priorities 1 to 3 and removes State's at 4.
		$removed_id = $rate_ids[3];
		$recorded   = $this->tax_line_details( $order, $removed_id );
		$this->assertEqualsWithDelta( 5.0, $recorded['rate_percent'], 0.0001 );

		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $after ), '49841', 'Gwinn' );
		$this->assertEmpty( WC_Tax::_get_tax_rate( $removed_id ), 'The second lookup removed the row at priority 4.' );

		// What saving the order's items in the admin does, in a later request.
		$this->forget_cached_tax_rates();
		$order = wc_get_order( $order->get_id() );
		$order->update_taxes();

		$this->assertSame( $recorded, $this->tax_line_details( wc_get_order( $order->get_id() ), $removed_id ) );

		remove_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10 );
	}

	/**
	 * A row that still exists still gives the tax line its current details.
	 */
	public function test_order_tax_line_follows_a_rate_that_still_exists() {
		$this->reset_tax_rate_tables();
		add_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10, 1 );

		$rate_id = $this->insert_michigan_rate( 1, '6.0000', 'MI Tax' );
		$order   = $this->create_michigan_order( '49841', 'Gwinn' );
		$item    = current( $order->get_items() );
		$item->set_taxes(
			array(
				'total'    => array( $rate_id => '6' ),
				'subtotal' => array( $rate_id => '6' ),
			)
		);
		$item->save();
		$order->update_taxes();

		WC_Tax::_update_tax_rate( $rate_id, array( 'tax_rate_name' => 'Michigan Sales Tax' ) );
		$this->forget_cached_tax_rates();
		$order = wc_get_order( $order->get_id() );
		$order->update_taxes();

		$this->assertSame( 'Michigan Sales Tax', $this->tax_line_details( wc_get_order( $order->get_id() ), $rate_id )['label'] );

		remove_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10 );
	}

	/**
	 * Changes to a tax line whose row is gone, other than what the rate table gives for
	 * a missing row.
	 *
	 * @return array
	 */
	public function provider_deliberate_changes_to_a_removed_rate_line() {
		return array(
			'renamed'                     => array( 'MI Tax', true, 'label', 'Michigan Tax' ),
			'renamed, saved with no code' => array( 'MI Tax', false, 'label', 'Michigan Tax' ),
			'new percent, named Tax'      => array( 'Tax', true, 'rate_percent', 7.0 ),
			'set to 0%, still named Tax'  => array( 'Tax', true, 'rate_percent', 0.0 ),
		);
	}

	/**
	 * A change made on purpose to a tax line whose row is gone is saved, even when part
	 * of it matches what the rate table gives for a missing row.
	 *
	 * @dataProvider provider_deliberate_changes_to_a_removed_rate_line
	 *
	 * @param string $label    Name the line was saved with.
	 * @param bool   $has_code Whether the line was saved with its rate's code.
	 * @param string $field    Detail changed.
	 * @param mixed  $value    New value.
	 */
	public function test_deliberate_change_to_a_removed_rate_line_is_kept( $label, $has_code, $field, $value ) {
		$this->reset_tax_rate_tables();
		add_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10, 1 );

		$rate_id  = $this->insert_michigan_rate( 1, '6.0000', $label );
		$order    = $this->create_michigan_order( '49841', 'Gwinn' );
		$tax_line = new WC_Order_Item_Tax();
		$tax_line->set_rate_id( $rate_id );
		$tax_line->set_rate_code( $has_code ? WC_Tax::get_rate_code( $rate_id ) : '' );
		$tax_line->set_label( $label );
		$tax_line->set_rate_percent( 6.0 );
		$tax_line->set_compound( false );
		$tax_line->set_tax_total( 6 );
		$order->add_item( $tax_line );
		$order->save();

		WC_Tax::_delete_tax_rate( $rate_id );
		$this->forget_cached_tax_rates();

		$tax_line = current( wc_get_order( $order->get_id() )->get_taxes() );
		$tax_line->{'set_' . $field}( $value );
		$tax_line->save();

		$this->assertSame( $value, $this->tax_line_details( wc_get_order( $order->get_id() ), $rate_id )[ $field ] );

		remove_action( 'woocommerce_before_order_item_object_save', array( $this->integration, 'keep_details_of_removed_tax_rate' ), 10 );
	}

	/**
	 * Forget the rate rows WooCommerce read in this process, as a new request would.
	 */
	private function forget_cached_tax_rates() {
		// A fresh store has an empty cache. WooCommerce 11.0 has no cache to forget.
		if ( class_exists( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class ) ) {
			wc_get_container()->replace( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class, new Automattic\WooCommerce\Internal\Tax\TaxRateDataStore() );
		}
	}

	/**
	 * The details an order's tax line holds for a rate.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $rate_id Rate id.
	 * @return array|null
	 */
	private function tax_line_details( $order, $rate_id ) {
		foreach ( $order->get_taxes() as $tax_line ) {
			if ( (int) $tax_line->get_rate_id() === (int) $rate_id ) {
				return array(
					'rate_code'    => $tax_line->get_rate_code(),
					'label'        => $tax_line->get_label(),
					'rate_percent' => (float) $tax_line->get_rate_percent(),
					'compound'     => $tax_line->get_compound(),
					'tax_total'    => (float) $tax_line->get_tax_total(),
				);
			}
		}

		return null;
	}

	/**
	 * Only the rows a lookup wrote for exactly this town, in this tax class, go.
	 *
	 * Left alone: a merchant's row for exactly the same ZIP and city (its name is not
	 * one a lookup writes), a merchant's row for the ZIP alone that carries a lookup's
	 * name, the same town's rows in another tax class, and another town's rows.
	 */
	public function test_lookup_with_fewer_rates_keeps_rows_it_did_not_write_for_the_town() {
		$this->reset_tax_rate_tables();

		list( $before, $after ) = $this->gwinn_answers_before_and_after_a_special_district_ends();

		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $before ), '49841', 'Gwinn' );
		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $before ), '48226', 'Detroit' );
		$detroit_ids = $this->michigan_rates_from_table( '48226', 'Detroit' )['ids'];

		$location = array(
			'from_country' => 'US',
			'from_state'   => 'MI',
			'to_country'   => 'US',
			'to_state'     => 'MI',
			'to_zip'       => '49841',
			'to_city'      => 'Gwinn',
		);

		$kept = array(
			$this->insert_michigan_rate( 5, '0.5000', 'Gwinn Assessment', '49841', 'GWINN' ),
			$this->insert_michigan_rate( 6, '1.0000', 'MARQUETTE GWINN : Local Tax', '49841' ),
			(int) $this->integration->create_or_update_tax_rate( $location, 1.0, 'reduced-rate', 1, 4, 'MARQUETTE GWINN : Special Tax' ),
		);
		$kept = array_merge( $kept, $detroit_ids );

		$snapshots = array_map( array( $this, 'tax_rate_snapshot' ), $kept );

		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $after ), '49841', 'Gwinn' );

		$this->assertSame( $snapshots, array_map( array( $this, 'tax_rate_snapshot' ), $kept ) );
		// Gwinn's three components, the three kept Gwinn rows and Detroit's four.
		$this->assertSame( 10, $this->count_tax_rate_rows() );
		$this->assertEqualsWithDelta( 7.0, $this->michigan_rates_from_table( '48226', 'Detroit' )['percent'], 0.0001 );
	}

	/**
	 * An address with no postcode or city writes rows with no location, the same
	 * shape as a merchant's state-wide row, so nothing above the components is removed.
	 */
	public function test_removing_rows_above_the_components_needs_a_postcode_or_city() {
		$this->reset_tax_rate_tables();

		$state_wide_id = $this->insert_michigan_rate( 5, '6.0000', 'MARQUETTE : County Tax' );

		$location = array(
			'to_country' => 'US',
			'to_state'   => 'MI',
			'to_zip'     => '',
			'to_city'    => '',
		);

		$this->invoke_protected_method( 'remove_stale_components', array( $location, '', array( 1, 2, 3, 4 ), array( 'county' => 'MARQUETTE' ) ) );

		$this->assertSame( array( $state_wide_id ), $this->tax_rate_ids_at_priority( 5 ) );
	}

	/**
	 * Rows limited to exactly the looked-up postcode and city, above the components,
	 * and whether a lookup wrote a row with that name for the address.
	 *
	 * @return array
	 */
	public function rows_above_the_components_by_name() {
		$gwinn  = array( 'US', 'MI', '49841', 'Gwinn' );
		$ottawa = array( 'CA', 'ON', 'K1A 0B1', 'Ottawa' );
		$named  = array(
			'county' => 'MARQUETTE',
			'city'   => 'GWINN',
		);
		$none   = array(
			'county' => null,
			'city'   => null,
		);

		return array(
			'US, special component'                   => array( $gwinn, $named, 'MARQUETTE GWINN : Special Tax', true ),
			'US, state component'                     => array( $gwinn, $named, 'MARQUETTE GWINN : State Sales Tax', true ),
			'US, county only in the name'             => array( $gwinn, array( 'county' => 'MARQUETTE' ), 'MARQUETTE : County Tax', true ),
			'US, merchant name with the prefix'       => array( $gwinn, $named, 'MARQUETTE GWINN : Local Tax', false ),
			'US, component name without the prefix'   => array( $gwinn, $named, 'Special Tax', false ),
			'US, another town\'s prefix'              => array( $gwinn, $named, 'MARQUETTE SANDS : Special Tax', false ),
			'US, 0% row beside a state-wide rate'     => array( $gwinn, $named, 'MARQUETTE GWINN : Manual Rate Nullified (Automated Taxes)', false ),
			'US no jurisdictions, special component'  => array( $gwinn, $none, 'Special Tax', true ),
			'US no jurisdictions, merchant Local Tax' => array( $gwinn, $none, 'Gwinn Local Tax', false ),
			'US no jurisdictions, merchant Sales Tax' => array( $gwinn, $none, 'Sales Tax', false ),
			'Canada, PST component'                   => array( $ottawa, $none, 'PST TAX', true ),
			'Canada, GST component'                   => array( $ottawa, $none, 'GST TAX', true ),
			'Canada, merchant LOCAL TAX'              => array( $ottawa, $none, 'LOCAL TAX', false ),
			'Canada, merchant name in mixed case'     => array( $ottawa, $none, 'Pst Tax', false ),
		);
	}

	/**
	 * Only a row named as a lookup names a component for the address is removed. Any
	 * other name ending in "Tax" is a merchant's.
	 *
	 * @dataProvider rows_above_the_components_by_name
	 *
	 * @param array  $place         Country, state, postcode and city looked up.
	 * @param array  $jurisdictions County and city names TaxJar returned.
	 * @param string $name          Name of the row at priority 5.
	 * @param bool   $removed       Whether the row is removed.
	 */
	public function test_rows_above_the_components_are_removed_by_component_name( $place, $jurisdictions, $name, $removed ) {
		$this->reset_tax_rate_tables();

		$location = array(
			'from_country' => $place[0],
			'from_state'   => $place[1],
			'to_country'   => $place[0],
			'to_state'     => $place[1],
			'to_zip'       => $place[2],
			'to_city'      => $place[3],
		);

		// Written the way a lookup writes a row, so it is limited to exactly the address.
		$row_id = (int) $this->integration->create_or_update_tax_rate( $location, 1.0, '', 1, 5, $name );

		$this->invoke_protected_method( 'remove_stale_components', array( $location, '', array( 1, 2, 3, 4 ), $jurisdictions ) );

		$this->assertSame( ! $removed, (bool) WC_Tax::_get_tax_rate( $row_id ) );
	}

	/**
	 * Ids of the 0% rows added beside a state-wide rate, at any priority.
	 *
	 * @return int[]
	 */
	private function nullified_rate_ids() {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				"SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name LIKE '%Manual Rate Nullified (Automated Taxes)' ORDER BY tax_rate_id" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
	}

	/**
	 * Once the merchant deletes their state-wide rate, the next lookup for a town
	 * removes the 0% row it added beside that rate.
	 */
	public function test_lookup_removes_the_rate_added_beside_a_deleted_state_wide_rate() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$integration = $this->michigan_integration_taxing_every_rate();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$this->assertCount( 1, $this->nullified_rate_ids() );

		// A state-wide rate in another tax class does not keep it.
		$reduced_id = $this->insert_michigan_rate( 5, '3.0000', 'Reduced', '', '', 'reduced-rate' );

		WC_Tax::_delete_tax_rate( $catch_all_id );

		$taxes = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$this->assertSame( array(), $this->nullified_rate_ids() );
		$this->assertSame( array( $reduced_id ), $this->tax_rate_ids_at_priority( 5 ) );
		$this->assertSame( 5, $this->count_tax_rate_rows() );
		$this->assertSame( $this->looked_up_rate_ids( $taxes ), $this->michigan_rates_from_table( '49841', 'Gwinn' )['ids'] );
	}

	/**
	 * A merchant rate for every state, or every country, applies to the town as a
	 * state-wide one does, so the 0% row beside it stays across lookups.
	 *
	 * @testWith ["US", ""]
	 *           ["", ""]
	 *
	 * @param string $country Merchant row country.
	 * @param string $state   Merchant row state.
	 */
	public function test_lookup_keeps_the_rate_added_beside_a_rate_for_every_state( $country, $state ) {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate(
			$catch_all_id,
			array(
				'tax_rate_country'  => $country,
				'tax_rate_state'    => $state,
				'tax_rate_priority' => 5,
			)
		);

		$integration = $this->michigan_integration_taxing_every_rate();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$nullified = $this->nullified_rate_ids();
		$this->assertCount( 1, $nullified );

		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$this->assertSame( $nullified, $this->nullified_rate_ids() );
		$this->assertSame( 6, $this->count_tax_rate_rows() );
	}

	/**
	 * When the merchant moves their state-wide rate to another priority, the next
	 * lookup moves the 0% row with it, so the town has one, at the new priority.
	 * Left at the old priority too, an order taxed from the table would carry two $0
	 * "Manual Rate Nullified" tax lines.
	 */
	public function test_lookup_moves_the_rate_added_beside_a_state_wide_rate_that_moved() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$integration = $this->michigan_integration_taxing_every_rate();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 6 ) );

		$taxes = $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$nullified = $this->nullified_rate_ids();
		$this->assertCount( 1, $nullified );
		$this->assertSame( 6, $this->tax_rate_snapshot( $nullified[0] )['priority'] );
		$this->assertSame( array(), $this->tax_rate_ids_at_priority( 5 ) );
		// The merchant row, four components and one 0% row.
		$this->assertSame( 6, $this->count_tax_rate_rows() );

		$gwinn = $this->michigan_rates_from_table( '49841', 'Gwinn' );
		$this->assertSame( array_merge( $this->looked_up_rate_ids( $taxes ), $nullified ), $gwinn['ids'] );
		$this->assertEqualsWithDelta( 6.0, $gwinn['percent'], 0.0001 );
	}

	/**
	 * Only the town's own 0% rows are removed: a merchant's 0% row for the same ZIP and
	 * city, a row with the same name that is not 0% or covers more than the town, the
	 * town's row in another tax class, and another town's row all stay.
	 */
	public function test_lookup_removes_only_the_towns_own_rate_added_beside_a_state_wide_rate() {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$integration = $this->michigan_integration_taxing_every_rate();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$gwinn_nullified = $this->nullified_rate_ids();
		$this->lookup_michigan_taxes( $integration, '48226', 'Detroit' );

		$label     = 'MARQUETTE GWINN : Manual Rate Nullified (Automated Taxes)';
		$kept      = array_merge(
			array_diff( $this->nullified_rate_ids(), $gwinn_nullified ),
			array(
				$this->insert_michigan_rate( 7, '0.0000', 'Gwinn Exempt', '49841', 'GWINN' ),
				$this->insert_michigan_rate( 8, '1.0000', $label, '49841', 'GWINN' ),
				$this->insert_michigan_rate( 9, '0.0000', $label, '49841' ),
				$this->insert_michigan_rate( 10, '0.0000', $label, '49841', 'GWINN', 'reduced-rate' ),
			)
		);
		$snapshots = array_map( array( $this, 'tax_rate_snapshot' ), $kept );

		WC_Tax::_delete_tax_rate( $catch_all_id );

		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );

		$this->assertSame( $snapshots, array_map( array( $this, 'tax_rate_snapshot' ), $kept ) );
		$this->assertNotContains( $gwinn_nullified[0], $this->nullified_rate_ids(), "Gwinn's own 0% row stayed." );
		// Detroit's four components and 0% row, Gwinn's four components and the four kept rows.
		$this->assertSame( 13, $this->count_tax_rate_rows() );
	}

	/**
	 * What WooCommerce taxes shipping to Gwinn at, read from the table as checkout does.
	 *
	 * @return float Percentage.
	 */
	private function gwinn_shipping_tax_percent() {
		$rates = WC_Tax::find_shipping_rates(
			array(
				'country'   => 'US',
				'state'     => 'MI',
				'postcode'  => '49841',
				'city'      => 'GWINN',
				'tax_class' => '',
			)
		);

		return (float) array_sum( wp_list_pluck( $rates, 'rate' ) );
	}

	/**
	 * When a town gains a component, the component at the highest priority takes the
	 * 0% row added there beside a state-wide rate. That row is not marked for shipping,
	 * so the component must take TaxJar's answer for shipping instead of keeping the
	 * row's. Kept, it would drop out of shipping tax, and every order shipped to the
	 * town would under-collect it until the merchant ticked Shipping by hand.
	 *
	 * @testWith [true, "1", 7.0]
	 *           [false, "0", 0.0]
	 *
	 * @param bool   $freight_taxable   Whether TaxJar taxes shipping.
	 * @param string $expected_shipping Expected Shipping flag of the row.
	 * @param float  $expected_percent  Expected shipping tax percentage.
	 */
	public function test_component_written_over_the_rate_beside_a_state_wide_rate_takes_the_looked_up_shipping( $freight_taxable, $expected_shipping, $expected_percent ) {
		$this->reset_tax_rate_tables();

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 4 ) );

		list( $with_special, $without_special ) = $this->gwinn_answers_before_and_after_a_special_district_ends();

		// City, County and State at 1 to 3, and a 0% row beside the merchant's at 4.
		$this->lookup_michigan_taxes( $this->michigan_integration( true, $freight_taxable, null, $without_special ), '49841', 'Gwinn', 10 );
		$nullified = $this->nullified_rate_ids();
		$this->assertCount( 1, $nullified );
		$this->assertSame( array( $catch_all_id, $nullified[0] ), $this->tax_rate_ids_at_priority( 4 ) );

		// A special district starts: City, County, Special and State at 1 to 4.
		$this->lookup_michigan_taxes( $this->michigan_integration( true, $freight_taxable, null, $with_special ), '49841', 'Gwinn', 10 );

		$row = WC_Tax::_get_tax_rate( $nullified[0] );
		$this->assertSame( 'MARQUETTE GWINN : State Sales Tax', $row['tax_rate_name'], 'Expected the State component in the 0% row.' );
		$this->assertSame( $expected_shipping, (string) $row['tax_rate_shipping'] );
		// 0.5% + 0.5% + 1% + 5%, the merchant's row still outranked.
		$this->assertEqualsWithDelta( $expected_percent, $this->gwinn_shipping_tax_percent(), 0.0001 );
	}

	/**
	 * Rows the lookup reuses that are not one of its 0% rows keep the merchant's
	 * Shipping setting: a merchant's own 0% row, one of ours the merchant set to a
	 * rate, and a component the merchant took off shipping.
	 *
	 * @testWith ["0.0000", "Gwinn Exempt"]
	 *           ["1.0000", "MARQUETTE GWINN : Manual Rate Nullified (Automated Taxes)"]
	 *           ["5.0000", "MARQUETTE GWINN : State Sales Tax"]
	 *
	 * @param string $rate Rate of the row at priority 4.
	 * @param string $name Name of the row at priority 4.
	 */
	public function test_reused_row_that_is_not_a_rate_beside_a_state_wide_rate_keeps_its_shipping( $rate, $name ) {
		$this->reset_tax_rate_tables();

		list( $with_special, $without_special ) = $this->gwinn_answers_before_and_after_a_special_district_ends();

		// City, County and State at 1 to 3, so the row at 4 is the one matched there.
		$this->lookup_michigan_taxes( $this->michigan_integration( true, true, null, $without_special ), '49841', 'Gwinn', 10 );

		$row_id = $this->insert_michigan_rate( 4, $rate, $name, '49841', 'GWINN' );
		WC_Tax::_update_tax_rate( $row_id, array( 'tax_rate_shipping' => 0 ) );

		$this->lookup_michigan_taxes( $this->michigan_integration( true, true, null, $with_special ), '49841', 'Gwinn', 10 );

		$row = WC_Tax::_get_tax_rate( $row_id );
		$this->assertSame( 'MARQUETTE GWINN : State Sales Tax', $row['tax_rate_name'], 'Expected the State component in the row.' );
		$this->assertSame( '5.0000', $row['tax_rate'] );
		$this->assertSame( '0', (string) $row['tax_rate_shipping'], "The merchant's Shipping setting was overwritten." );
	}

	/**
	 * The write and the read are two different methods, and they have to agree.
	 *
	 * `create_or_update_tax_rate()` persists the row; `allow_street_address_for_matched_rates()`
	 * is what the `woocommerce_matched_rates` filter uses to find it again on the
	 * price-display, shipping-tax and coupon paths. They derive their lookup arguments
	 * independently today, so this test is the one that would catch them drifting
	 * apart — a drift that shows up as tax silently disappearing from those paths
	 * while the itemized cart totals stay correct.
	 *
	 * @dataProvider provide_rate_table_round_trips
	 *
	 * @param array  $location      Location array as `create_or_update_tax_rate()` receives it.
	 * @param string $tax_rate_name Rate name ('VAT' takes the country-wide branch).
	 * @param array  $expected      Expected row behaviour — see the provider docblock.
	 */
	public function test_matched_rates_lookup_finds_the_row_that_was_written( $location, $tax_rate_name, $expected ) {
		$this->reset_tax_rate_tables();

		$rate_id = (int) $this->integration->create_or_update_tax_rate( $location, 7.0, '', 1, 1, $tax_rate_name );

		$tuple = array(
			$location['to_country'],
			$location['to_state'],
			$location['to_zip'],
			$location['to_city'],
		);

		$inject = function () use ( $tuple ) {
			return $tuple;
		};

		add_filter( 'woocommerce_get_tax_location', $inject, 99 );

		try {
			$matched = $this->integration->allow_street_address_for_matched_rates( array(), '' );
		} finally {
			remove_filter( 'woocommerce_get_tax_location', $inject, 99 );
		}

		if ( $expected['matched'] ) {
			$this->assertArrayHasKey(
				$rate_id,
				$matched,
				'The matched-rates lookup did not find the row create_or_update_tax_rate() had just written for the same address.'
			);
		} else {
			$this->assertArrayNotHasKey(
				$rate_id,
				$matched,
				'Expected this address to be invisible to the matched-rates lookup — the pinned defect is no longer reproducing, so the expectation needs revisiting rather than the assertion relaxing.'
			);
		}
	}

	/**
	 * Find the TaxJar line item id emitted for a given product.
	 *
	 * The id is a composite of the product id and the cart/order item key, so tests
	 * must read it back from the request side rather than reconstruct it.
	 *
	 * @param array $line_items Line items as built for the TaxJar request.
	 * @param int   $product_id Product id to look for.
	 * @return string|null
	 */
	private function find_taxjar_line_item_id( $line_items, $product_id ) {
		foreach ( $line_items as $line_item ) {
			$chunks = explode( '-', $line_item['id'] );
			if ( (int) $chunks[0] === (int) $product_id ) {
				return $line_item['id'];
			}
		}
		return null;
	}

	/**
	 * Build a TaxJar response with an itemized breakdown.
	 *
	 * @param array $rate_by_key Map of TaxJar line item id => combined tax rate, in
	 *                           the order the breakdown should list them.
	 * @return object
	 */
	private function build_itemized_taxjar_response( $rate_by_key ) {
		$breakdown_line_items = array();
		foreach ( $rate_by_key as $line_item_key => $rate ) {
			$breakdown_line_items[] = (object) array(
				'id'                => $line_item_key,
				'combined_tax_rate' => $rate,
				'state_tax_rate'    => $rate,
			);
		}

		return (object) array(
			'freight_taxable' => 0,
			'has_nexus'       => 1,
			'rate'            => 0.0725,
			'jurisdictions'   => (object) array(
				'county' => '',
				'city'   => '',
			),
			'breakdown'       => (object) array(
				'line_items' => $breakdown_line_items,
			),
		);
	}

	/**
	 * Destination used by the itemized rate tests.
	 *
	 * @return array
	 */
	private function itemized_rate_options() {
		return array(
			'to_country' => 'US',
			'to_state'   => 'CA',
			'to_zip'     => '90210',
			'to_city'    => 'Beverly Hills',
		);
	}

	/**
	 * A non-taxable product (Tax Status = "None") that shares the standard Tax
	 * Class with a taxable product must not zero out the shared Standard rate row.
	 *
	 * TaxJar returns a 0% breakdown line for the exempt product (sent as code
	 * 99999). Because rate rows are keyed by tax class — and Tax Status "None"
	 * does not change the Tax Class — that 0% would overwrite the same Standard
	 * row the taxable product just populated, zeroing tax for the whole cart.
	 *
	 * Driven through get_line_items() first: the skip decision is recorded while the
	 * request is built, so a test that fabricates breakdown keys would not exercise it.
	 */
	public function test_get_itemized_tax_rates_non_taxable_line_does_not_zero_standard_rate() {
		// is_taxable() is false for every product while taxes are off, and this path only
		// runs on stores that have them on.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$taxable_product = WC_Helper_Product::create_simple_product();
		$taxable_product->set_tax_status( 'taxable' );
		$taxable_product->set_tax_class( '' );
		$taxable_product->save();

		$exempt_product = WC_Helper_Product::create_simple_product();
		$exempt_product->set_tax_status( 'none' );
		$exempt_product->set_tax_class( '' );
		$exempt_product->save();

		$taxable_id = $taxable_product->get_id();
		$exempt_id  = $exempt_product->get_id();

		WC()->cart->add_to_cart( $taxable_id, 1 );
		WC()->cart->add_to_cart( $exempt_id, 1 );

		$line_items  = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		$taxable_key = $this->find_taxjar_line_item_id( $line_items, $taxable_id );
		$exempt_key  = $this->find_taxjar_line_item_id( $line_items, $exempt_id );

		$this->assertNotNull( $taxable_key );
		$this->assertNotNull( $exempt_key );

		// Taxable line is listed first, so without the fix the exempt line would
		// overwrite the shared Standard rate row to 0% afterwards.
		$taxjar_taxes = $this->build_itemized_taxjar_response(
			array(
				$taxable_key => 0.0725,
				$exempt_key  => 0.0,
			)
		);

		$result = $this->invoke_protected_method(
			'get_itemized_tax_rates',
			array(
				array(
					'rate_ids'   => array(),
					'line_items' => array(),
				),
				$taxjar_taxes,
				$this->itemized_rate_options(),
			)
		);

		// The exempt line must not create or update any tax rate row.
		$this->assertArrayNotHasKey( $exempt_key, $result['rate_ids'], 'Non-taxable line item should not write a tax rate row.' );

		// The taxable line's Standard rate row must remain at 7.25%, not clobbered to 0.
		$this->assertArrayHasKey( $taxable_key, $result['rate_ids'] );
		$taxable_rate_id = $result['rate_ids'][ $taxable_key ][0];
		$rate_data       = WC_Tax::_get_tax_rate( $taxable_rate_id );
		$this->assertSame( 7.25, (float) $rate_data['tax_rate'], 'Standard rate row was zeroed by the non-taxable line item.' );

		WC_Helper_Product::delete_product( $taxable_id );
		WC_Helper_Product::delete_product( $exempt_id );
	}

	/**
	 * Taxability is filterable: woocommerce_product_is_taxable can make a product
	 * untaxed while it still reports Tax Status "taxable".
	 *
	 * get_line_items() sets the exempt code from is_taxable() (the filtered value),
	 * which is also what WC_Cart_Totals gates item tax on. A response-side guard that
	 * re-derives taxability from get_tax_status() (the raw value) disagrees with it,
	 * and the resulting 0% line zeroes the shared Standard rate row.
	 */
	public function test_get_itemized_tax_rates_filtered_non_taxable_line_does_not_zero_standard_rate() {
		// See the sibling "None" test: is_taxable() also depends on taxes being enabled.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$taxable_product = WC_Helper_Product::create_simple_product();
		$taxable_product->set_tax_status( 'taxable' );
		$taxable_product->set_tax_class( '' );
		$taxable_product->save();

		// Tax Status stays "taxable"; only is_taxable() is filtered off.
		$filtered_product = WC_Helper_Product::create_simple_product();
		$filtered_product->set_tax_status( 'taxable' );
		$filtered_product->set_tax_class( '' );
		$filtered_product->save();

		$taxable_id  = $taxable_product->get_id();
		$filtered_id = $filtered_product->get_id();

		add_filter(
			'woocommerce_product_is_taxable',
			function ( $taxable, $product ) use ( $filtered_id ) {
				return $product->get_id() === $filtered_id ? false : $taxable;
			},
			10,
			2
		);

		WC()->cart->add_to_cart( $taxable_id, 1 );
		WC()->cart->add_to_cart( $filtered_id, 1 );

		$line_items   = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		$taxable_key  = $this->find_taxjar_line_item_id( $line_items, $taxable_id );
		$filtered_key = $this->find_taxjar_line_item_id( $line_items, $filtered_id );

		$this->assertNotNull( $taxable_key );
		$this->assertNotNull( $filtered_key );

		// Input side: the filtered product is sent to TaxJar as exempt even though its
		// Tax Status is "taxable" — this is what makes TaxJar return the 0% line.
		foreach ( $line_items as $line_item ) {
			if ( $line_item['id'] === $filtered_key ) {
				$this->assertSame( '99999', $line_item['product_tax_code'], 'A product filtered non-taxable must be sent to TaxJar as exempt.' );
			}
		}

		$taxjar_taxes = $this->build_itemized_taxjar_response(
			array(
				$taxable_key  => 0.0725,
				$filtered_key => 0.0,
			)
		);

		$result = $this->invoke_protected_method(
			'get_itemized_tax_rates',
			array(
				array(
					'rate_ids'   => array(),
					'line_items' => array(),
				),
				$taxjar_taxes,
				$this->itemized_rate_options(),
			)
		);

		$this->assertArrayNotHasKey( $filtered_key, $result['rate_ids'], 'A line item filtered non-taxable should not write a tax rate row.' );

		$this->assertArrayHasKey( $taxable_key, $result['rate_ids'] );
		$taxable_rate_id = $result['rate_ids'][ $taxable_key ][0];
		$rate_data       = WC_Tax::_get_tax_rate( $taxable_rate_id );
		$this->assertSame( 7.25, (float) $rate_data['tax_rate'], 'Standard rate row was zeroed by a line item whose taxability was filtered off.' );

		WC_Helper_Product::delete_product( $taxable_id );
		WC_Helper_Product::delete_product( $filtered_id );
	}

	/**
	 * Cart path: a "Shipping only" product must NOT be recorded as non-taxable.
	 *
	 * The exempt branch in `get_line_items()` deliberately excludes Tax Status
	 * "shipping", so the line is sent to TaxJar as taxable and its breakdown comes back
	 * with a real, non-zero rate. Recording it would make `get_itemized_tax_rates()`
	 * skip that write and throw the rate away — the one case where the skip discards
	 * good data rather than preventing a 0% clobber.
	 *
	 * The row is not redundant: it carries `tax_rate_shipping`, and with the default
	 * `woocommerce_shipping_tax_class = 'inherit'` WooCommerce resolves the shipping tax
	 * class to this product's class and looks the rate up there. TaxJar's own shipping
	 * write only covers the standard class.
	 *
	 * The backend order path legitimately differs — there the same status *is* emitted
	 * as exempt, so there it *is* recorded. See
	 * `test_get_backend_line_items_sends_shipping_only_status_as_exempt()`.
	 */
	public function test_get_line_items_does_not_record_shipping_only_status_as_non_taxable() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_status( 'shipping' );
		$product->set_tax_class( '' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		$recorded   = $this->get_private_property( 'non_taxable_line_items' );

		$this->assertCount( 1, $line_items );

		// get_line_items() keys by cart item key, not position.
		$line_item = reset( $line_items );

		$this->assertNotSame(
			'99999',
			$line_item['product_tax_code'],
			'The cart path excludes "Shipping only" from the exempt branch, so it is sent to TaxJar as taxable.'
		);
		$this->assertSame(
			array(),
			$recorded,
			'Recording it would discard the real, non-zero rate TaxJar returns for this line.'
		);

		WC()->cart->empty_cart();
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * The other side of the same boundary: excluding "Shipping only" must not stop a
	 * genuinely untaxed product from being recorded.
	 *
	 * Tax Status "None" is emitted as exempt (99999) and comes back at 0%, which is the
	 * rate that would overwrite the shared Standard row. Pins that the `'shipping' !==`
	 * clause narrows the condition by exactly one status and no more.
	 */
	public function test_get_line_items_still_records_none_status_as_non_taxable() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_status( 'none' );
		$product->set_tax_class( '' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		$recorded   = $this->get_private_property( 'non_taxable_line_items' );

		$this->assertCount( 1, $line_items );

		// get_line_items() keys by cart item key, not position.
		$line_item = reset( $line_items );

		$this->assertSame(
			'99999',
			$line_item['product_tax_code'],
			'A "None" product is still emitted as exempt on the cart path.'
		);
		$this->assertArrayHasKey(
			$line_item['id'],
			$recorded,
			'A line emitted as exempt must stay recorded under its canonical id, or its 0% rate overwrites the shared Standard row.'
		);

		WC()->cart->empty_cart();
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * Tax Status "Shipping only" is exempt from item tax, and the backend order path
	 * sends it to TaxJar as exempt (code 99999) — unlike the cart path, which excludes
	 * that status from the exempt branch. This is the input side of the zeroing bug:
	 * an exempt code is what makes TaxJar return the 0% breakdown line.
	 */
	public function test_get_backend_line_items_sends_shipping_only_status_as_exempt() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_status( 'shipping' );
		$product->set_tax_class( '' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->save();

		$line_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		$this->assertCount( 1, $line_items );

		// get_backend_line_items() keys by order item ID, not position.
		$line_item = reset( $line_items );

		$this->assertSame(
			'99999',
			$line_item['product_tax_code'],
			'A "Shipping only" product must be sent to TaxJar as exempt on the backend order path.'
		);

		$order->delete( true );
		WC_Helper_Product::delete_product( $product->get_id() );
	}

	/**
	 * Output side of the same case: the 0% breakdown line TaxJar returns for a
	 * "Shipping only" product must not overwrite the shared Standard rate row.
	 *
	 * Guarding on `'none' === $tax_status` instead of `'taxable' !== $tax_status`
	 * passes the sibling "None" test while still zeroing the cart here.
	 */
	public function test_get_itemized_tax_rates_shipping_only_line_does_not_zero_standard_rate() {
		$taxable_product = WC_Helper_Product::create_simple_product();
		$taxable_product->set_tax_status( 'taxable' );
		$taxable_product->set_tax_class( '' );
		$taxable_product->save();

		$shipping_only_product = WC_Helper_Product::create_simple_product();
		$shipping_only_product->set_tax_status( 'shipping' );
		$shipping_only_product->set_tax_class( '' );
		$shipping_only_product->save();

		$taxable_id       = $taxable_product->get_id();
		$shipping_only_id = $shipping_only_product->get_id();

		// The backend order path is where "Shipping only" is emitted as exempt; the cart
		// path excludes that status from the exempt branch (see get_line_items()).
		$order = wc_create_order();
		$order->add_product( $taxable_product, 1 );
		$order->add_product( $shipping_only_product, 1 );
		$order->save();

		$line_items        = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );
		$taxable_key       = $this->find_taxjar_line_item_id( $line_items, $taxable_id );
		$shipping_only_key = $this->find_taxjar_line_item_id( $line_items, $shipping_only_id );

		$this->assertNotNull( $taxable_key );
		$this->assertNotNull( $shipping_only_key );

		// Taxable line first, so the exempt line would overwrite the shared row after it.
		$taxjar_taxes = $this->build_itemized_taxjar_response(
			array(
				$taxable_key       => 0.0725,
				$shipping_only_key => 0.0,
			)
		);

		$result = $this->invoke_protected_method(
			'get_itemized_tax_rates',
			array(
				array(
					'rate_ids'   => array(),
					'line_items' => array(),
				),
				$taxjar_taxes,
				$this->itemized_rate_options(),
			)
		);

		$this->assertArrayNotHasKey( $shipping_only_key, $result['rate_ids'], '"Shipping only" line item should not write a tax rate row.' );

		$this->assertArrayHasKey( $taxable_key, $result['rate_ids'] );
		$taxable_rate_id = $result['rate_ids'][ $taxable_key ][0];
		$rate_data       = WC_Tax::_get_tax_rate( $taxable_rate_id );
		$this->assertSame( 7.25, (float) $rate_data['tax_rate'], 'Standard rate row was zeroed by a "Shipping only" line item.' );

		$order->delete( true );
		WC_Helper_Product::delete_product( $taxable_id );
		WC_Helper_Product::delete_product( $shipping_only_id );
	}

	/**
	 * The cart path must key its return value by cart item key.
	 *
	 * calculate_totals() looks the canonical ID up by cart item key to decide which
	 * products to mark non-taxable, so this is a contract, not an implementation
	 * detail. Regression for WOOTAX-258.
	 */
	public function test_get_line_items_is_keyed_by_cart_item_key() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10.00' );
		$product->save();

		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();

		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		$this->assertArrayHasKey( $cart_item_key, $line_items );
		$this->assertNotEquals( $cart_item_key, $line_items[ $cart_item_key ]['id'], 'The id must be the canonical TaxJar id, not the cart item key.' );
	}

	/**
	 * The same basket must produce the same TaxJar line item id whether it was built
	 * from the cart or from a saved order.
	 *
	 * This is the substance of WOOTAX-258: the cart path used to emit
	 * "<product>-<cart item key>" and the order path "<product>-<order item id>", so
	 * the two request bodies never hashed alike and the admin order-save path always
	 * missed the transient cache written at checkout.
	 */
	public function test_canonical_line_item_id_matches_across_cart_and_order_paths() {
		// Taxes must be on: the cart path routes the tax code through is_taxable(),
		// which is false whenever taxes are globally disabled, while the order path
		// reads get_tax_status() directly. With taxes off the two paths disagree on
		// product_tax_code — but TaxJar is never called then either.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10.00' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();
		$cart_line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 2 );
		$item->set_subtotal( 20 );
		$item->set_total( 20 );
		$order->add_item( $item );
		$order->save();

		$order_line_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		$cart_item  = reset( $cart_line_items );
		$order_item = reset( $order_line_items );

		$this->assertNotFalse( $cart_item );
		$this->assertNotFalse( $order_item );
		$this->assertSame(
			$cart_item['id'],
			$order_item['id'],
			'Cart and order paths produced different TaxJar line item ids for the same product, quantity and price — the order path will always miss the cache.'
		);

		delete_option( 'woocommerce_calc_taxes' );
	}

	/**
	 * Two order lines that are identical in every tax-relevant respect must still
	 * receive distinct ids, or the second silently overwrites the first in the
	 * response map and loses its rate.
	 */
	public function test_canonical_line_item_id_distinguishes_identical_lines() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = new WC_Order();
		foreach ( array( 1, 2 ) as $unused ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_subtotal( 10 );
			$item->set_total( 10 );
			$order->add_item( $item );
		}
		$order->save();

		$line_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );
		$ids        = wp_list_pluck( $line_items, 'id' );

		$this->assertCount( 2, $ids );
		$this->assertCount( 2, array_unique( $ids ), 'Two identical order lines collapsed onto one TaxJar line item id.' );
	}

	/**
	 * get_itemized_tax_rates() recovers the product with explode( '-', $key )[0], and
	 * override_cart_item_tax_rates() matches on the "<product_id>-" prefix, so the
	 * product ID has to stay the first segment of the canonical id.
	 */
	public function test_canonical_line_item_id_keeps_product_id_prefix() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '10.00' );
		$product->save();

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$line_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );
		$item       = reset( $line_items );
		$chunks     = explode( '-', $item['id'] );

		$this->assertEquals( $product->get_id(), $chunks[0] );
		$this->assertSame( 0, strpos( $item['id'], $product->get_id() . '-' ) );
	}

	/**
	 * Rewriting the ids is what invalidates `$non_taxable_line_items`, so re-keying it
	 * belongs to the method that does the rewriting — not to each caller afterwards.
	 *
	 * Called directly here, with no caller involved, precisely so a future third caller
	 * of `assign_canonical_line_item_ids()` inherits the remap instead of having to
	 * remember it. Forgetting it has already caused one silent regression: the map
	 * stayed keyed by the pre-canonical id while `get_itemized_tax_rates()` looked up
	 * the canonical one, so the non-taxable guard never fired and no test failed.
	 *
	 * Two exempt lines, not one, because the re-key accumulates: the assignment sits
	 * inside an `isset()` guard, so with a single exempt line "add to the map" and
	 * "replace the map" are indistinguishable and a suite of one-exempt-item fixtures
	 * stays green either way. A cart with two exempt products would then leave only the
	 * last one guarded, and the first one's 0% breakdown line would overwrite the shared
	 * tax-class rate row — the exact WOOTAX-240 regression this seam exists to prevent.
	 */
	public function test_assign_canonical_line_item_ids_rekeys_non_taxable_map() {
		$line_items = array(
			'cart_key_exempt'   => array(
				'id'               => 101,
				'product_tax_code' => '99999',
				'quantity'         => 1,
				'unit_price'       => '10.00',
				'discount'         => '0.00',
				'tax_location'     => 'shipping',
			),
			'cart_key_exempt_2' => array(
				'id'               => 303,
				'product_tax_code' => '99999',
				'quantity'         => 1,
				'unit_price'       => '30.00',
				'discount'         => '0.00',
				'tax_location'     => 'shipping',
			),
			'cart_key_taxable'  => array(
				'id'               => 202,
				'product_tax_code' => '',
				'quantity'         => 1,
				'unit_price'       => '20.00',
				'discount'         => '0.00',
				'tax_location'     => 'shipping',
			),
		);

		// Keyed the way both callers record it: "<product_id>-<context-specific key>".
		$this->set_private_property(
			'non_taxable_line_items',
			array(
				'101-cart_key_exempt'   => true,
				'303-cart_key_exempt_2' => true,
			)
		);

		$result   = $this->invoke_protected_method( 'assign_canonical_line_item_ids', array( $line_items ) );
		$recorded = $this->get_private_property( 'non_taxable_line_items' );

		$this->assertSame(
			array(
				$result['cart_key_exempt']['id']   => true,
				$result['cart_key_exempt_2']['id'] => true,
			),
			$recorded,
			'Every exempt line must survive the re-key, accumulated onto its own canonical id — not just the last one.'
		);
		$this->assertArrayNotHasKey(
			'101-cart_key_exempt',
			$recorded,
			'The pre-canonical key must not survive, or the stale entry outlives the id it described.'
		);
	}

	/**
	 * Replacing the map wholesale is only safe because an entry with no surviving line
	 * item is meant to be dropped.
	 *
	 * `get_backend_line_items()` records the exempt status before the `if ( $unit_price )`
	 * guard decides whether the line is sent at all, so a zero-priced exempt item is
	 * recorded and then omitted. It has no canonical id to be re-keyed onto, and TaxJar
	 * never echoes a breakdown line for it, so carrying it forward would be dead state.
	 */
	public function test_assign_canonical_line_item_ids_drops_non_taxable_entries_without_a_line_item() {
		$line_items = array(
			'item_1' => array(
				'id'               => 101,
				'product_tax_code' => '',
				'quantity'         => 1,
				'unit_price'       => '10.00',
				'discount'         => '0.00',
				'tax_location'     => 'shipping',
			),
		);

		// 303 was recorded as exempt but never made it into $line_items.
		$this->set_private_property( 'non_taxable_line_items', array( '303-item_2' => true ) );

		$this->invoke_protected_method( 'assign_canonical_line_item_ids', array( $line_items ) );

		$this->assertSame(
			array(),
			$this->get_private_property( 'non_taxable_line_items' ),
			'An exempt record with no line item to re-key onto must be dropped, not carried forward.'
		);
	}

	/**
	 * Build a representative TaxJar request body for cache-signature tests.
	 *
	 * @param array $overrides Values to replace.
	 *
	 * @return string Encoded body.
	 */
	private function get_taxjar_request_body( $overrides = array() ) {
		$body = array_merge(
			array(
				'from_country' => 'US',
				'from_state'   => 'CA',
				'from_zip'     => '90210',
				'from_city'    => 'Beverly Hills',
				'from_street'  => '1 Main St',
				'to_country'   => 'US',
				'to_state'     => 'CA',
				'to_zip'       => '90210',
				'to_city'      => 'Beverly Hills',
				'to_street'    => '2 Other St',
				'shipping'     => '5.00',
				'plugin'       => 'woo',
				'line_items'   => array(
					array(
						'id'               => '42-abc123def456-0',
						'quantity'         => 2,
						'product_tax_code' => '',
						'unit_price'       => '10.00',
						'discount'         => '0',
						'tax_location'     => 'shipping',
					),
				),
			),
			$overrides
		);

		return wp_json_encode( $body );
	}

	/**
	 * Case and whitespace differences in the address must not split the cache.
	 *
	 * Raised by Sam Najian on WOOTAX-258: the key was an md5 of the raw JSON, so
	 * "Beverly Hills" and "beverly hills" were two entries for one answer.
	 */
	public function test_cache_signature_ignores_address_case_and_whitespace() {
		$baseline_body = $this->get_taxjar_request_body();
		$variant_body  = $this->get_taxjar_request_body(
			array(
				'to_city'   => ' beverly  hills ',
				'to_street' => '2 other st',
			)
		);

		// Baseline: these bodies are not byte-identical, so hashing the raw JSON —
		// what the plugin did before — produced two cache entries.
		$this->assertNotSame( $baseline_body, $variant_body );

		$baseline = $this->invoke_protected_method( 'get_cache_signature', array( $baseline_body ) );
		$variant  = $this->invoke_protected_method( 'get_cache_signature', array( $variant_body ) );

		$this->assertSame( $baseline, $variant );
	}

	/**
	 * Amounts reach the body as wc_format_decimal() strings of varying precision, so
	 * the same money must not hash differently.
	 */
	public function test_cache_signature_ignores_amount_formatting() {
		$baseline_body = $this->get_taxjar_request_body();
		$variant_body  = $this->get_taxjar_request_body(
			array(
				'shipping'   => 5,
				'line_items' => array(
					array(
						'id'               => '42-abc123def456-0',
						'quantity'         => '2',
						'product_tax_code' => '',
						'unit_price'       => 10,
						'discount'         => '0.000',
						'tax_location'     => 'shipping',
					),
				),
			)
		);

		// Baseline: byte-different, so the raw-JSON key missed.
		$this->assertNotSame( $baseline_body, $variant_body );

		$baseline = $this->invoke_protected_method( 'get_cache_signature', array( $baseline_body ) );
		$variant  = $this->invoke_protected_method( 'get_cache_signature', array( $variant_body ) );

		$this->assertSame( $baseline, $variant );
	}

	/**
	 * Line item order carries no meaning, and the cart and order paths do not
	 * necessarily iterate in the same order.
	 */
	public function test_cache_signature_ignores_line_item_order() {
		$first  = array(
			'id'               => '42-aaaaaaaaaaaa-0',
			'quantity'         => 1,
			'product_tax_code' => '',
			'unit_price'       => '10.00',
			'discount'         => '0',
			'tax_location'     => 'shipping',
		);
		$second = array(
			'id'               => '43-bbbbbbbbbbbb-0',
			'quantity'         => 1,
			'product_tax_code' => '',
			'unit_price'       => '20.00',
			'discount'         => '0',
			'tax_location'     => 'shipping',
		);

		$baseline_body = $this->get_taxjar_request_body( array( 'line_items' => array( $first, $second ) ) );
		$reversed_body = $this->get_taxjar_request_body( array( 'line_items' => array( $second, $first ) ) );

		// Baseline: byte-different, so the raw-JSON key missed.
		$this->assertNotSame( $baseline_body, $reversed_body );

		$baseline = $this->invoke_protected_method( 'get_cache_signature', array( $baseline_body ) );
		$reversed = $this->invoke_protected_method( 'get_cache_signature', array( $reversed_body ) );

		$this->assertSame( $baseline, $reversed );
	}

	/**
	 * A leading-zero ZIP must never be treated as a number — "01234" and "1234" are
	 * different places and must not share a cached tax response.
	 */
	public function test_cache_signature_preserves_leading_zero_zip() {
		$padded = $this->invoke_protected_method( 'get_cache_signature', array( $this->get_taxjar_request_body( array( 'to_zip' => '01234' ) ) ) );
		$bare   = $this->invoke_protected_method( 'get_cache_signature', array( $this->get_taxjar_request_body( array( 'to_zip' => '1234' ) ) ) );

		$this->assertNotSame( $padded, $bare );
	}

	/**
	 * Normalization must not become over-collapsing: anything that can change the
	 * tax owed still has to produce a fresh API call.
	 *
	 * @dataProvider provide_cache_signature_distinguishing_changes
	 *
	 * @param array $overrides Body values that differ from the baseline.
	 */
	public function test_cache_signature_changes_when_tax_relevant_input_changes( $overrides ) {
		$baseline = $this->invoke_protected_method( 'get_cache_signature', array( $this->get_taxjar_request_body() ) );
		$variant  = $this->invoke_protected_method( 'get_cache_signature', array( $this->get_taxjar_request_body( $overrides ) ) );

		$this->assertNotSame( $baseline, $variant );
	}

	/**
	 * Body changes that must each invalidate the cache.
	 *
	 * @return array
	 */
	public function provide_cache_signature_distinguishing_changes() {
		$line_item = array(
			'id'               => '42-abc123def456-0',
			'quantity'         => 2,
			'product_tax_code' => '',
			'unit_price'       => '10.00',
			'discount'         => '0',
			'tax_location'     => 'shipping',
		);

		return array(
			'destination zip'   => array( array( 'to_zip' => '10001' ) ),
			'destination state' => array( array( 'to_state' => 'NY' ) ),
			'origin zip'        => array( array( 'from_zip' => '10001' ) ),
			'shipping amount'   => array( array( 'shipping' => '7.00' ) ),
			'quantity'          => array( array( 'line_items' => array( array_merge( $line_item, array( 'quantity' => 3 ) ) ) ) ),
			'unit price'        => array( array( 'line_items' => array( array_merge( $line_item, array( 'unit_price' => '11.00' ) ) ) ) ),
			'discount'          => array( array( 'line_items' => array( array_merge( $line_item, array( 'discount' => '2.00' ) ) ) ) ),
			'tax code'          => array( array( 'line_items' => array( array_merge( $line_item, array( 'product_tax_code' => '99999' ) ) ) ) ),
			'tax location'      => array( array( 'line_items' => array( array_merge( $line_item, array( 'tax_location' => 'base' ) ) ) ) ),
			'extra line item'   => array( array( 'line_items' => array( $line_item, array_merge( $line_item, array( 'id' => '43-bbbbbbbbbbbb-0' ) ) ) ) ),
		);
	}

	/**
	 * A body that will not decode must fall back to hashing the raw string rather
	 * than collapsing every malformed request onto one cache entry.
	 */
	public function test_cache_signature_falls_back_for_undecodable_body() {
		$signature = $this->invoke_protected_method( 'get_cache_signature', array( 'not json' ) );
		$other     = $this->invoke_protected_method( 'get_cache_signature', array( 'also not json' ) );

		$this->assertSame( 'not json', $signature );
		$this->assertNotSame( $signature, $other );
	}

	// -------------------------------------------------------------------------
	// Encoded request body and cache-hit tests
	// -------------------------------------------------------------------------

	/**
	 * calculate_backend_totals() hands calculate_tax() the order-item-ID-keyed map
	 * from get_backend_line_items() without re-indexing it, so array_values() in
	 * calculate_tax() is the only thing keeping 'line_items' a JSON array. A
	 * string-keyed PHP array encodes as a JSON object, which TaxJar would reject —
	 * silently, on every admin-side request.
	 */
	public function test_calculate_tax_encodes_keyed_line_items_as_json_list() {
		$captured = null;

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		// Same state as the destination below, so the cross-state guard does not return early.
		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'CA',
				'postcode' => '94110',
				'city'     => 'San Francisco',
				'street'   => '1 Main St',
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) use ( &$captured ) {
				$captured = $json;
				// The encoded body is all this test needs; bail before any HTTP work.
				return false;
			}
		);

		WC()->customer->set_is_vat_exempt( false );

		$integration->calculate_tax(
			array(
				'to_country'      => 'US',
				'to_state'        => 'CA',
				'to_zip'          => '94110',
				'to_city'         => 'San Francisco',
				'to_street'       => '2 Other St',
				'shipping_amount' => 0,
				// Keyed by order item ID, exactly as get_backend_line_items() returns it.
				'line_items'      => array(
					'12' => array(
						'id'         => '42-abc123def456-0',
						'quantity'   => 1,
						'unit_price' => '25.00',
					),
					'34' => array(
						'id'         => '43-bbbbbbbbbbbb-0',
						'quantity'   => 2,
						'unit_price' => '10.00',
					),
				),
			)
		);

		$this->assertNotNull( $captured, 'calculate_tax() returned before encoding a request body.' );

		$decoded = json_decode( $captured, true );

		$this->assertArrayHasKey( 'line_items', $decoded );
		// A JSON object would decode to keys '12' and '34' instead.
		$this->assertSame( array( 0, 1 ), array_keys( $decoded['line_items'] ) );
		$this->assertSame( '42-abc123def456-0', $decoded['line_items'][0]['id'] );
		$this->assertSame( '43-bbbbbbbbbbbb-0', $decoded['line_items'][1]['id'] );
		// Assert on the raw JSON too, since json_decode() hides the array/object distinction.
		$this->assertStringContainsString( '"line_items":[{', $captured );
	}

	/**
	 * The point of the canonical signature: two bodies that differ only in
	 * formatting must share one cache entry, so the second request never reaches
	 * the API. Exercises smartcalcs_cache_request() end to end rather than
	 * comparing get_cache_signature() outputs in isolation.
	 */
	public function test_smartcalcs_cache_request_serves_equivalent_bodies_from_one_entry() {
		$call_count = 0;

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();

		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		// Real notifier: clear_notices() is static (so it cannot be stubbed) and is a
		// no-op without a WC session, which the unit-test context does not set up.
		$notifier = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );

		// Real constructor, so cache_time is populated and the transient is written with it.
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->setConstructorArgs( array( $api_client, $logger, 'https://example.com', $tracks, $notifier ) )
			->onlyMethods( array( 'smartcalcs_request' ) )
			->getMock();

		$api_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'tax' => array( 'amount_to_collect' => 2.5 ) ) ),
		);

		$integration->method( 'smartcalcs_request' )->willReturnCallback(
			function () use ( &$call_count, $api_response ) {
				++$call_count;
				return $api_response;
			}
		);

		$baseline = $this->get_taxjar_request_body();
		$variant  = $this->get_taxjar_request_body(
			array(
				'to_city'  => '  beverly   hills ',
				'shipping' => '5',
			)
		);

		// Documents the pre-fix baseline: without canonicalization these are two cache entries.
		$this->assertNotSame( $baseline, $variant, 'The two bodies must differ byte-wise or this test proves nothing.' );

		// from_state 'CA' skips the California nexus check on both the fresh and cached path.
		$first  = $integration->smartcalcs_cache_request( $baseline, 'CA' );
		$second = $integration->smartcalcs_cache_request( $variant, 'CA' );

		$this->assertSame( 1, $call_count, 'The equivalent second body should have been served from the cache.' );
		$this->assertEquals( $api_response, $first );
		$this->assertEquals( $api_response, $second );

		// The hit must come from the signature key, not the zip/state key — that one
		// only ever caches 400 zip-to-state mismatches and would mask a broken signature.
		$signature = $this->invoke_protected_method( 'get_cache_signature', array( $baseline ) );
		$this->assertEquals( $api_response, get_transient( 'tj_tax_' . hash( 'md5', $signature ) ) );
		$this->assertFalse( get_transient( 'tj_tax_90210_ca' ) );
	}

	/**
	 * Tax classes whose slug carries a TaxJar product tax code, and the code each
	 * builder must extract.
	 *
	 * The convention is "append TaxJar's code as the final segment of the class
	 * name". Expected codes come from that convention, not from either builder. The
	 * rows with more than one word before the code are the ones the order path used
	 * to drop, including two that extend WooCommerce's own built-in class names.
	 *
	 * @return array[] Tax class name, expected slug, expected product_tax_code.
	 */
	public function provide_tax_class_product_tax_codes() {
		return array(
			'standard class'                  => array( '', '', '' ),
			'built-in Reduced rate, no code'  => array( 'Reduced rate', 'reduced-rate', '' ),
			'two segments with code'          => array( 'Standard 12345', 'standard-12345', '12345' ),
			'one-word custom class with code' => array( 'Clothing 40030', 'clothing-40030', '40030' ),
			'built-in Reduced rate with code' => array( 'Reduced rate 12345', 'reduced-rate-12345', '12345' ),
			'built-in Zero rate with code'    => array( 'Zero rate 99999', 'zero-rate-99999', '99999' ),
			// The built-in Zero rate class is sent as exempt, whatever its tax status says.
			'built-in Zero rate, no code'     => array( 'Zero rate', 'zero-rate', '99999' ),
			'two-word custom class with code' => array( 'Digital Goods 31000', 'digital-goods-31000', '31000' ),
			'eight-digit code'                => array( 'AIaaS 10105001', 'aiaas-10105001', '10105001' ),
			// WordPress stores the slug in lower case; TaxJar only reads the code as listed.
			'letter code'                     => array( 'SaaS 81162000A0000', 'saas-81162000a0000', '81162000A0000' ),
			'letter code with a dash'         => array( 'Software - 43230000A1200', 'software-43230000a1200', '43230000A1200' ),
			// The one code on TaxJar's list with 7 digits before the letter.
			'seven-digit letter code'         => array( 'Swim Fins 4914606A0001', 'swim-fins-4914606a0001', '4914606A0001' ),
			// A number that is not shaped like a TaxJar code is not sent.
			'class name ending in a number'   => array( 'Rate 2', 'rate-2', '' ),
		);
	}

	/**
	 * Last slug segments that are, and are not, shaped like a TaxJar product tax code.
	 *
	 * Shapes come from TaxJar's category list: 5 digits, 8 digits, and 7 or 8
	 * digits + a letter + 4 digits.
	 *
	 * @return array[] Tax class slug, expected product_tax_code.
	 */
	public function provide_tax_class_slug_shapes() {
		return array(
			'standard'                       => array( '', '' ),
			'word'                           => array( 'reduced-rate', '' ),
			'five digits'                    => array( 'digital-goods-31000', '31000' ),
			'exempt'                         => array( 'exempt-99999', '99999' ),
			'eight digits'                   => array( 'fitness-50021001', '50021001' ),
			'slug is only the code'          => array( '81162000a0000', '81162000A0000' ),
			'letter code'                    => array( 'saas-81162000a0000', '81162000A0000' ),
			'letter code already upper case' => array( 'saas-81162000A0000', '81162000A0000' ),
			'seven-digit letter code'        => array( 'swim-fins-4914606a0001', '4914606A0001' ),
			'code not at the end'            => array( '31000-digital-goods', '' ),
			'one digit'                      => array( 'rate-2', '' ),
			'zero'                           => array( 'rate-0', '' ),
			'four digits'                    => array( 'rate-2024', '' ),
			'six digits'                     => array( 'rate-123456', '' ),
			'seven digits'                   => array( 'rate-1234567', '' ),
			'nine digits'                    => array( 'rate-123456789', '' ),
			'word with digits'               => array( 'rate-2a', '' ),
			'letter code, short suffix'      => array( 'saas-81162000a000', '' ),
			'letter code, long suffix'       => array( 'saas-81162000a00000', '' ),
			'letter code, six-digit prefix'  => array( 'saas-811620a0000', '' ),
			'letter code, nine-digit prefix' => array( 'saas-811620000a0000', '' ),
			'letter code, two letters'       => array( 'saas-81162000aa0000', '' ),
			'exponent number'                => array( 'rate-1e5', '' ),
			'trailing dash'                  => array( 'digital-goods-31000-', '' ),
		);
	}

	/**
	 * @testdox The product tax code is read from the end of the tax class slug only when it has the shape of a TaxJar code.
	 *
	 * @dataProvider provide_tax_class_slug_shapes
	 *
	 * @param string $slug          Tax class slug.
	 * @param string $expected_code Code to send to TaxJar.
	 */
	public function test_product_tax_code_is_read_only_from_code_shaped_slug_endings( $slug, $expected_code ) {
		$this->assertSame( $expected_code, $this->invoke_protected_method( 'get_product_tax_code_from_tax_class', array( $slug ) ) );
	}

	/**
	 * Cart and order must send TaxJar the same product_tax_code for the same tax class.
	 *
	 * Checkout prices through get_line_items() and an admin recalculation through
	 * get_backend_line_items(). If the two read the code differently, saving an order
	 * in wp-admin re-prices it at a different rate than the customer paid.
	 *
	 * @dataProvider provide_tax_class_product_tax_codes
	 *
	 * @param string $class_name    Tax class display name ('' for Standard).
	 * @param string $expected_slug Slug WooCommerce derives from the name.
	 * @param string $expected_code product_tax_code both paths must send.
	 */
	public function test_cart_and_order_paths_extract_the_same_product_tax_code( $class_name, $expected_slug, $expected_code ) {
		// is_taxable() is false with taxes off, which would route the cart through its
		// exempt branch and send 99999 regardless of the class.
		update_option( 'woocommerce_calc_taxes', 'yes' );

		$created_class = false;
		if ( '' !== $class_name && ! in_array( $expected_slug, WC_Tax::get_tax_class_slugs(), true ) ) {
			$created = WC_Tax::create_tax_class( $class_name );
			$this->assertIsArray( $created, 'Could not create the tax class under test.' );
			$created_class = true;
		}

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_tax_status( 'taxable' );
		$this->product->set_tax_class( $expected_slug );
		$this->product->save();

		// WC_Product::set_tax_class() silently falls back to Standard for an unknown
		// slug, which would make the empty-code rows pass for the wrong reason.
		$this->assertSame( $expected_slug, $this->product->get_tax_class() );

		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		$cart_items = $this->invoke_protected_method( 'get_line_items', array( WC()->cart ) );

		$order = wc_create_order();
		$order->add_product( $this->product, 1 );
		$order->save();
		$order_items = $this->invoke_protected_method( 'get_backend_line_items', array( $order ) );

		$this->assertCount( 1, $cart_items );
		$this->assertCount( 1, $order_items );
		$cart_item  = reset( $cart_items );
		$order_item = reset( $order_items );

		$this->assertSame( $expected_code, $cart_item['product_tax_code'], 'Cart path extracted the wrong product_tax_code.' );
		$this->assertSame( $expected_code, $order_item['product_tax_code'], 'Order path extracted the wrong product_tax_code.' );

		$order->delete( true );
		if ( $created_class ) {
			WC_Tax::delete_tax_class_by( 'slug', $expected_slug );
		}
	}

	/**
	 * @testdox The 0% row beside a state-wide rate is named for why the merchant's rate does not apply.
	 */
	public function test_nullified_rate_name_explains_the_row() {
		$method = new ReflectionMethod( WC_Connect_TaxJar_Integration::class, 'generate_nullified_rate_name' );
		$method->setAccessible( true );

		$this->assertSame(
			'MARQUETTE GWINN : Manual Rate Nullified (Automated Taxes)',
			$method->invoke(
				null,
				'US',
				array(
					'county' => 'MARQUETTE',
					'city'   => 'GWINN',
				)
			),
			'A US row carries the county and city prefix.'
		);
		$this->assertSame( 'Manual Rate Nullified (Automated Taxes)', $method->invoke( null, 'US', array() ), 'Without jurisdictions there is no prefix.' );
		$this->assertSame(
			'Manual Rate Nullified (Automated Taxes)',
			$method->invoke(
				null,
				'CA',
				array(
					'county' => 'X',
					'city'   => 'Y',
				)
			),
			'Outside the US the label is used as is, not upper-cased.'
		);
	}

	/**
	 * Translate the words in rate names into German when the language __() is answering
	 * in is German: the request's language, or the one switched to.
	 *
	 * The test install has no translations of this plugin, so this stands in for them.
	 *
	 * @param string $translation Translation so far.
	 * @param string $text        Text to translate.
	 * @param string $domain      Text domain.
	 * @return string
	 */
	public function translate_rate_name_words_into_german( $translation, $text, $domain ) {
		$german = array(
			'Tax'                                     => 'Steuer',
			'Manual Rate Nullified (Automated Taxes)' => 'Manueller Satz aufgehoben (Automatische Steuern)',
		);

		$language = is_locale_switched() ? get_locale() : determine_locale();

		if ( 'woocommerce-services' !== $domain || 'de_DE' !== $language || ! isset( $german[ $text ] ) ) {
			return $translation;
		}

		return $german[ $text ];
	}

	/**
	 * Run a callback in an admin request by a user whose language is German, as
	 * Recalculate runs, on a site in English. Translations come from
	 * translate_rate_name_words_into_german().
	 *
	 * @param callable $callback Callback.
	 * @return mixed What the callback returns.
	 */
	private function as_german_admin( callable $callback ) {
		$previous_user = get_current_user_id();

		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'   => 'administrator',
					'locale' => 'de_DE',
				)
			)
		);
		set_current_screen( 'dashboard' );

		try {
			return $callback();
		} finally {
			set_current_screen( 'front' );
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Start a test with no rate name words kept from an earlier one.
	 */
	private function forget_rate_name_words() {
		$property = new ReflectionProperty( WC_Connect_TaxJar_Integration::class, 'rate_name_words' );
		$property->setAccessible( true );
		$property->setValue( null, array() );
	}

	/**
	 * Names of every rate row, oldest first.
	 *
	 * @return string[]
	 */
	private function tax_rate_names() {
		global $wpdb;

		return $wpdb->get_col( "SELECT tax_rate_name FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_id" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Recalculate runs in the admin's language, checkout in the site's. When TaxJar
	 * returns fewer rates for a town, a Recalculate by an admin whose language is not
	 * the site's still removes the rows checkout wrote above the new ones, and leaves
	 * the names of the rows it reuses in the site's language.
	 */
	public function test_lookup_in_the_admins_language_removes_the_rows_checkout_wrote() {
		$this->reset_tax_rate_tables();
		$this->forget_rate_name_words();
		add_filter( 'gettext', array( $this, 'translate_rate_name_words_into_german' ), 10, 3 );

		$this->assertSame(
			'Steuer',
			$this->as_german_admin(
				function () {
					return __( 'Tax', 'woocommerce-services' );
				}
			),
			'The admin request is not in German, so this test proves nothing.'
		);

		list( $before, $after ) = $this->gwinn_answers_before_and_after_a_special_district_ends();

		$this->lookup_michigan_taxes( $this->michigan_integration( true, false, null, $before ), '49841', 'Gwinn' );
		$this->assertSame( 4, $this->count_tax_rate_rows() );

		$integration = $this->michigan_integration( true, false, null, $after );
		$taxes       = $this->as_german_admin(
			function () use ( $integration ) {
				return $this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
			}
		);

		$this->assertSame( array(), $this->tax_rate_ids_at_priority( 4 ), 'The row the lookup no longer returns stayed.' );
		$this->assertSame(
			array(
				'MARQUETTE GWINN : City Tax',
				'MARQUETTE GWINN : County Tax',
				'MARQUETTE GWINN : State Sales Tax',
			),
			$this->tax_rate_names()
		);
		$this->assertSame( $this->looked_up_rate_ids( $taxes ), $this->michigan_rates_from_table( '49841', 'Gwinn' )['ids'] );
	}

	/**
	 * Once the merchant deletes their state-wide rate, a Recalculate by an admin whose
	 * language is not the site's removes the 0% row checkout added beside it.
	 */
	public function test_lookup_in_the_admins_language_removes_the_rate_checkout_added_beside_a_state_wide_rate() {
		$this->reset_tax_rate_tables();
		$this->forget_rate_name_words();
		add_filter( 'gettext', array( $this, 'translate_rate_name_words_into_german' ), 10, 3 );

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$integration = $this->michigan_integration_taxing_every_rate();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$this->assertCount( 1, $this->nullified_rate_ids() );

		WC_Tax::_delete_tax_rate( $catch_all_id );

		$this->as_german_admin(
			function () use ( $integration ) {
				$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
			}
		);

		$this->assertSame( 4, $this->count_tax_rate_rows(), 'Expected only the four components.' );
		$this->assertSame( array(), $this->tax_rate_ids_at_priority( 5 ) );
	}

	/**
	 * Switching the locale reloads every text domain, so a lookup in the site's
	 * language does not switch at all, and one in another language switches once,
	 * however many names it builds.
	 */
	public function test_rate_names_switch_the_locale_only_once_and_only_when_needed() {
		$this->reset_tax_rate_tables();
		$this->forget_rate_name_words();

		$switches = 0;
		add_action(
			'switch_locale',
			function () use ( &$switches ) {
				++$switches;
			}
		);

		$catch_all_id = $this->insert_michigan_catch_all_rate();
		WC_Tax::_update_tax_rate( $catch_all_id, array( 'tax_rate_priority' => 5 ) );

		$integration = $this->michigan_integration();
		$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
		$this->assertSame( 0, $switches, 'A lookup in the site language switched the locale.' );

		// A new request.
		$this->forget_rate_name_words();
		$this->as_german_admin(
			function () use ( $integration ) {
				$this->lookup_michigan_taxes( $integration, '49841', 'Gwinn' );
				$this->lookup_michigan_taxes( $integration, '48226', 'Detroit' );
				$this->assertFalse( is_locale_switched(), 'The locale was left switched.' );
			}
		);
		$this->assertSame( 1, $switches );
	}

	/**
	 * Build an integration without a notifier, as the optional constructor argument allows.
	 *
	 * @param array|WP_Error $api_response What the API client returns for every request.
	 * @param object|null    $logger       Logger mock, or null for a plain one.
	 * @param object|null    $notifier     Notifier to pass, or null to leave it out.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function get_integration_for_notifier_tests( $api_response, $logger = null, $notifier = null ) {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturn( $api_response );
		$logger = $logger ? $logger : $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		if ( null === $notifier ) {
			return new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks );
		}

		return new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, $notifier );
	}

	/**
	 * Make sure a WC session exists, as on a front-end checkout request.
	 */
	private function ensure_wc_session() {
		$this->saved_wc_session = WC()->session;

		if ( empty( WC()->session ) ) {
			WC()->initialize_session();
		}
		WC()->session->set( Automattic\WCServices\StoreNotices\StoreNoticesNotifier::WC_SESSION_KEY, array() );
	}

	/**
	 * A tax calculation runs without a notifier instead of fatalling on the notice clear.
	 */
	public function test_tax_calculation_without_a_notifier_does_not_fatal() {
		$api_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'tax' => array( 'amount_to_collect' => 2.5 ) ) ),
		);
		$integration  = $this->get_integration_for_notifier_tests( $api_response );
		$this->ensure_wc_session();

		// from_state 'CA' skips the California nexus check.
		$response = $integration->smartcalcs_cache_request( $this->get_taxjar_request_body( array( 'to_zip' => '90211' ) ), 'CA' );

		$this->assertEquals( $api_response, $response );
	}

	/**
	 * Without a notifier, a customer-input error on the front end is logged instead of shown,
	 * through the debug log, so it does not replace a pending admin error notice.
	 */
	public function test_customer_input_error_without_a_notifier_is_logged() {
		// The logger's error() raises this notice, so load it to see it if that path is taken.
		require_once __DIR__ . '/../../classes/class-wc-connect-error-notice.php';

		$pending_notice = new WP_Error( 'product_missing_weight', 'Missing weight.', array( 'product_id' => 1 ) );
		WC_Connect_Options::update_option( 'error_notice', $pending_notice );
		WC_Connect_Options::update_option( 'debug_logging_enabled', true );

		$written   = array();
		$wc_logger = $this->getMockBuilder( 'WC_Logger' )->disableOriginalConstructor()->getMock();
		$wc_logger->method( 'add' )->willReturnCallback(
			function ( $handle, $message ) use ( &$written ) {
				$written[] = $message;
				return true;
			}
		);

		// log() also writes to error_log() under WP_DEBUG; keep that out of the test output.
		$previous_error_log = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$integration = $this->get_integration_for_notifier_tests( array(), new WC_Connect_Logger( $wc_logger ) );
			$this->ensure_wc_session();

			$integration->_error( "Error retrieving the tax rates. Received (400): to_zip 1234 isn't a valid postal code for US" );

			$this->assertCount( 1, $written );
			$this->assertStringContainsString( "isn't a valid postal code for", $written[0] );
			$this->assertSame( array(), Automattic\WCServices\StoreNotices\StoreNoticesNotifier::get_notices() );

			$notice = WC_Connect_Options::get_option( 'error_notice' );
			$this->assertInstanceOf( WP_Error::class, $notice );
			$this->assertSame( 'product_missing_weight', $notice->get_error_code() );
		} finally {
			ini_set( 'error_log', (string) $previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			WC_Connect_Options::delete_option( 'error_notice' );
			WC_Connect_Options::delete_option( 'debug_logging_enabled' );
		}
	}

	/**
	 * Without a notifier and with debug logging off, a customer-input error is not written at all.
	 * The log() call must follow the debug logging setting, not force the write.
	 */
	public function test_customer_input_error_without_a_notifier_is_not_logged_when_logging_is_off() {
		require_once __DIR__ . '/../../classes/class-wc-connect-error-notice.php';

		$pending_notice = new WP_Error( 'product_missing_weight', 'Missing weight.', array( 'product_id' => 1 ) );
		WC_Connect_Options::update_option( 'error_notice', $pending_notice );
		WC_Connect_Options::update_option( 'debug_logging_enabled', false );

		$written   = array();
		$wc_logger = $this->getMockBuilder( 'WC_Logger' )->disableOriginalConstructor()->getMock();
		$wc_logger->method( 'add' )->willReturnCallback(
			function ( $handle, $message ) use ( &$written ) {
				$written[] = $message;
				return true;
			}
		);

		// log() also writes to error_log() under WP_DEBUG; keep that out of the test output.
		$previous_error_log = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$integration = $this->get_integration_for_notifier_tests( array(), new WC_Connect_Logger( $wc_logger ) );
			$this->ensure_wc_session();

			$integration->_error( "Error retrieving the tax rates. Received (400): to_zip 1234 isn't a valid postal code for US" );

			$this->assertSame( array(), $written );
			$this->assertSame( array(), Automattic\WCServices\StoreNotices\StoreNoticesNotifier::get_notices() );

			$notice = WC_Connect_Options::get_option( 'error_notice' );
			$this->assertInstanceOf( WP_Error::class, $notice );
			$this->assertSame( 'product_missing_weight', $notice->get_error_code() );
		} finally {
			ini_set( 'error_log', (string) $previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			WC_Connect_Options::delete_option( 'error_notice' );
			WC_Connect_Options::delete_option( 'debug_logging_enabled' );
		}
	}

	/**
	 * With a notifier, the same error is shown to the customer and not logged, as before.
	 * log() must not run either: a missing return after the notifier would fall through to it.
	 */
	public function test_customer_input_error_with_a_notifier_is_shown() {
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->never() )->method( 'error' );
		$logger->expects( $this->never() )->method( 'log' );

		$notifier    = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );
		$integration = $this->get_integration_for_notifier_tests( array(), $logger, $notifier );
		$this->ensure_wc_session();

		$integration->_error( "Error retrieving the tax rates. Received (400): to_zip 1234 isn't a valid postal code for US" );

		$notices = Automattic\WCServices\StoreNotices\StoreNoticesNotifier::get_notices();
		$this->assertNotEmpty( $notices['error'] ?? array() );
	}
}
