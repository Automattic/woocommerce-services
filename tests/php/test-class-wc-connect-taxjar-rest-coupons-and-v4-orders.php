<?php
/**
 * Tests for coupons changed through the REST API, and for WooCommerce's v4 orders API.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Rest_Coupons_And_V4_Orders
 *
 * WOOTAX-346: cases the order lookup was not checked against. The rules (WOOTAX-470):
 * until an order's tax is locked (a payment date, or a shipment marked fulfilled) its
 * tax must be right whoever changed it, so a change that can change the tax asks
 * TaxJar. A locked order keeps the tax it was charged, with a note.
 *
 * The store is in Denver, CO 80202. A fake TaxJar answers per ZIP:
 *
 *   80202 (Denver)   state 2.9% + city 3.1% = 6%
 *   80301 (Boulder)  state 2.9% + city 5.1% = 8%
 *
 * The placed order most tests start from was taxed at 6% in Denver, under one saved
 * "CO Tax" rate of 6%:
 *
 *   Product A   $10.00  tax 0.60
 *   Product B   $20.00  tax 1.20
 *   Shipping    $10.00  tax 0.60
 *   ------------------------------
 *   cart tax 1.80, shipping tax 0.60, total 42.40
 *
 * The coupon is 50% off the products: A $5, B $10, shipping untouched.
 */
class WP_Test_WC_Connect_TaxJar_Rest_Coupons_And_V4_Orders extends WC_Unit_Test_Case {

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
	 * Rate id the fixture order was taxed with.
	 *
	 * @var int
	 */
	private $rate_id;

	/**
	 * Products created for the fixture, deleted on tear down.
	 *
	 * @var WC_Product[]
	 */
	private $products = array();

	/**
	 * The 50% coupon.
	 *
	 * @var WC_Coupon
	 */
	private $coupon;

	/**
	 * Callback that turns on WooCommerce's rest-api-v4 feature.
	 *
	 * @var callable
	 */
	private $v4_feature;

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
	 * Automated taxes against a fake TaxJar, the hooks registered as on a store, the v4
	 * orders API turned on (it is behind a feature flag, off by default).
	 */
	public function set_up() {
		parent::set_up();

		// The flag decides which namespaces the REST server registers, so it is on before
		// the server is built. It is added after parent::set_up(): the first test of a run
		// saves the hooks there, and a filter added before would be restored for every
		// test class after this one.
		$this->v4_feature = static function ( $features ) {
			$features[] = 'rest-api-v4';
			return $features;
		};
		add_filter( 'woocommerce_admin_features', $this->v4_feature );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Rebuilt with the v4 routes.

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		$this->requests = array();

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_taxjar' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false ) );
		$this->integration->init();

		$this->coupon = WC_Helper_Coupon::create_coupon(
			'half',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '50',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows, products, coupon, options and the v4 flag.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();
		$this->coupon->delete( true );

		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		remove_filter( 'woocommerce_admin_features', $this->v4_feature );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Rebuilt without the v4 routes.

		parent::tear_down();
	}

	/**
	 * Fake TaxJar proxy: records the request and answers with the rates in the class docblock.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array
	 */
	public function fake_taxjar( $path, $args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The proxy's signature.
		$body             = json_decode( $args['body'], true );
		$this->requests[] = $body;

		$rates = array( 'state_tax_rate' => 0.029 );
		if ( '80202' === $body['to_zip'] ) {
			$rates['city_tax_rate'] = 0.031;
		} elseif ( '80301' === $body['to_zip'] ) {
			$rates['city_tax_rate'] = 0.051;
		}
		$combined = array_sum( $rates );

		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$amount       = (float) $line_item['unit_price'] * (float) $line_item['quantity'] - (float) ( $line_item['discount'] ?? 0 );
			$line_items[] = array_merge(
				array( 'id' => $line_item['id'] ),
				$rates,
				array(
					'combined_tax_rate' => $combined,
					'taxable_amount'    => $amount,
				)
			);
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => $combined,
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
							'shipping'   => array_merge( $rates, array( 'combined_tax_rate' => $combined ) ),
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
	 * Create a simple product.
	 *
	 * @param string $price Regular price.
	 * @return WC_Product
	 */
	private function create_product( $price ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * An address in the order's field shape.
	 *
	 * @param string $postcode ZIP.
	 * @param string $city     City.
	 * @return array
	 */
	private static function address( $postcode = '80202', $city = 'Denver' ) {
		return array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => $postcode,
			'city'      => $city,
			'address_1' => '1 Main St',
		);
	}

	/**
	 * Forget which orders and items this PHP request created: on a store the order was
	 * placed in an earlier request than the edit.
	 */
	private function forget_created_in_request() {
		foreach ( array( 'orders_created_in_request', 'order_items_created_in_request' ) as $name ) {
			$property = new ReflectionProperty( $this->integration, $name );
			$property->setAccessible( true );
			$property->setValue(
				$this->integration,
				array(
					'objects' => array(),
					'ids'     => array(),
				)
			);
		}
	}

	/**
	 * Build the placed order described in the class docblock.
	 *
	 * @param string $status 'on-hold' (no payment date: not locked) or 'processing' (paid: locked).
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function create_placed_order( $status = 'on-hold' ) {
		$this->rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		$order = wc_create_order();
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );

		$a_id = $order->add_product( $this->create_product( '10' ), 1 );
		$b_id = $order->add_product( $this->create_product( '20' ), 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10' );
		$shipping->set_taxes( array( 'total' => array( $this->rate_id => '0.6' ) ) );
		$order->add_item( $shipping );

		$item_taxes = array(
			$a_id => '0.6',
			$b_id => '1.2',
		);
		foreach ( $item_taxes as $item_id => $tax ) {
			$order->get_item( $item_id, false )->set_taxes(
				array(
					'total'    => array( $this->rate_id => $tax ),
					'subtotal' => array( $this->rate_id => $tax ),
				)
			);
		}

		$tax_line = new WC_Order_Item_Tax();
		$tax_line->set_rate_id( $this->rate_id );
		$tax_line->set_rate_code( 'US-CO-CO TAX-1' );
		$tax_line->set_label( 'CO Tax' );
		$tax_line->set_rate_percent( 6.0 );
		$tax_line->set_compound( false );
		$tax_line->set_tax_total( '1.8' );
		$tax_line->set_shipping_tax_total( '0.6' );
		$order->add_item( $tax_line );

		$order->set_shipping_total( '10' );
		$order->set_cart_tax( '1.8' );
		$order->set_shipping_tax( '0.6' );
		$order->set_total( '42.4' );
		$order->set_status( $status );
		$order->save();
		$this->forget_created_in_request();

		return array(
			'order' => wc_get_order( $order->get_id() ),
			'a'     => $a_id,
			'b'     => $b_id,
		);
	}

	/**
	 * Send a request to an orders REST API, as the apps, POS and integrations do.
	 *
	 * @param string $method   HTTP method.
	 * @param string $route    Route.
	 * @param array  $body     Request body.
	 * @param int    $expected Expected status.
	 * @return WC_Order The order read back.
	 */
	private function rest( $method, $route, array $body, $expected ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( $expected, $response->get_status(), $route . ' failed: ' . wp_json_encode( $response->get_data() ) );

		return wc_get_order( $response->get_data()['id'] );
	}

	/**
	 * The body of a new order: A ($10), B ($20) and $10 shipping to Boulder.
	 *
	 * @return array
	 */
	private function new_order_body() {
		return array(
			'billing'        => self::address( '80301', 'Boulder' ),
			'shipping'       => self::address( '80301', 'Boulder' ),
			'line_items'     => array(
				array(
					'product_id' => $this->create_product( '10' )->get_id(),
					'quantity'   => 1,
				),
				array(
					'product_id' => $this->create_product( '20' )->get_id(),
					'quantity'   => 1,
				),
			),
			'shipping_lines' => array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
			),
		);
	}

	/**
	 * Assert the order-level tax figures and total, and that the tax lines add up.
	 *
	 * @param WC_Order $order        Order.
	 * @param float    $cart_tax     Expected cart tax.
	 * @param float    $shipping_tax Expected shipping tax.
	 * @param float    $total        Expected order total.
	 */
	private function assert_order_tax( WC_Order $order, $cart_tax, $shipping_tax, $total ) {
		$this->assertEqualsWithDelta( $cart_tax, (float) $order->get_cart_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( $shipping_tax, (float) $order->get_shipping_tax(), 0.001, 'shipping tax' );
		$this->assertEqualsWithDelta( $total, (float) $order->get_total(), 0.001, 'order total' );

		$line_cart     = 0.0;
		$line_shipping = 0.0;
		foreach ( $order->get_taxes() as $line ) {
			$line_cart     += (float) $line->get_tax_total();
			$line_shipping += (float) $line->get_shipping_tax_total();
		}
		$this->assertEqualsWithDelta( $cart_tax, $line_cart, 0.011, 'tax lines add up to the cart tax' );
		$this->assertEqualsWithDelta( $shipping_tax, $line_shipping, 0.011, 'tax lines add up to the shipping tax' );
	}

	/**
	 * Assert the order's tax came from TaxJar's answer, not from the saved "CO Tax" row
	 * the placed order was taxed under: TaxJar's rates are stored as rows of their own.
	 *
	 * @param WC_Order $order Order.
	 */
	private function assert_taxed_from_an_answer( WC_Order $order ) {
		$rate_ids = array();
		foreach ( $order->get_taxes() as $line ) {
			$rate_ids[] = (int) $line->get_rate_id();
		}
		$this->assertNotEmpty( $rate_ids, 'The order has tax lines' );
		$this->assertNotContains( (int) $this->rate_id, $rate_ids, 'Not the saved rate the order was placed with' );
	}

	/**
	 * Discount TaxJar was told about, over all lines of a request.
	 *
	 * @param array $request A request body.
	 * @return float
	 */
	private static function discount_sent( array $request ) {
		return (float) array_sum( array_map( 'floatval', wp_list_pluck( $request['line_items'] ?? array(), 'discount' ) ) );
	}

	/**
	 * Notes this plugin wrote about the order's tax, newest first, as a merchant reads them.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function tax_notes( WC_Order $order ) {
		$notes = array();
		foreach ( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ) as $note ) {
			if ( false !== stripos( $note, 'tax' ) && false === stripos( $note, 'Adjusted stock' ) ) {
				$notes[] = html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
			}
		}

		return $notes;
	}

	/**
	 * The notes written for edits of a locked order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function locked_order_notes( WC_Order $order ) {
		return array_values( preg_grep( '/after its tax was charged/', $this->tax_notes( $order ) ) );
	}

	/**
	 * Add the 50% coupon to an order through the v3 API.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order
	 */
	private function v3_add_coupon( WC_Order $order ) {
		return $this->rest( 'PUT', '/wc/v3/orders/' . $order->get_id(), array( 'coupon_lines' => array( array( 'code' => 'half' ) ) ), 200 );
	}

	/**
	 * Remove every coupon from an order through the v3 API.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order
	 */
	private function v3_remove_coupons( WC_Order $order ) {
		return $this->rest( 'PUT', '/wc/v3/orders/' . $order->get_id(), array( 'coupon_lines' => array() ), 200 );
	}

	// -------------------------------------------------------------------------
	// (1) A coupon added or removed through the REST API.
	// -------------------------------------------------------------------------

	/**
	 * @testdox A coupon added through the REST API to an order that is not locked asks TaxJar once, about the discounted lines, and the order gets TaxJar's tax.
	 */
	public function test_coupon_added_over_rest_to_an_unlocked_order_asks_taxjar() {
		$fixture = $this->create_placed_order();

		$order = $this->v3_add_coupon( $fixture['order'] );

		$this->assertCount( 1, $this->requests, 'One TaxJar request' );
		$this->assertEqualsWithDelta( 15.0, self::discount_sent( $this->requests[0] ), 0.001, 'TaxJar was told about the $15 discount' );
		// Denver on A $5 and B $10, rounded per rate as WooCommerce rounds a tax line:
		// 2.9% 0.145 + 0.29 = 0.435 -> 0.44, 3.1% 0.155 + 0.31 = 0.465 -> 0.47; cart tax
		// 0.91. The shipping keeps 0.60. Total 15 + 10 + 0.91 + 0.60 = 26.51.
		$this->assert_order_tax( $order, 0.91, 0.60, 26.51 );
		$this->assert_taxed_from_an_answer( $order );
		$this->assertSame( array(), $this->locked_order_notes( $order ) );
	}

	/**
	 * @testdox A coupon removed through the REST API from an order that is not locked asks TaxJar once, and the order gets TaxJar's tax on the full prices.
	 */
	public function test_coupon_removed_over_rest_from_an_unlocked_order_asks_taxjar() {
		$fixture = $this->create_placed_order();
		$this->v3_add_coupon( $fixture['order'] );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->v3_remove_coupons( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertCount( 1, $this->requests, 'One TaxJar request' );
		$this->assertEqualsWithDelta( 0.0, self::discount_sent( $this->requests[0] ), 0.001, 'No discount sent' );
		$this->assertSame( array(), $order->get_coupons(), 'The coupon is gone' );
		// Denver 6% on A $10 and B $20, and the shipping: 1.80 + 0.60, total 42.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assert_taxed_from_an_answer( $order );
	}

	/**
	 * @testdox A coupon added through the REST API to a paid (locked) order does not ask TaxJar: the order keeps the tax it was charged, with the locked order's note.
	 */
	public function test_coupon_added_over_rest_to_a_locked_order_keeps_the_charged_tax() {
		$fixture = $this->create_placed_order( 'processing' );
		$this->assertNotNull( $fixture['order']->get_date_paid( 'edit' ), 'The fixture order is paid' );

		$order = $this->v3_add_coupon( $fixture['order'] );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertCount( 1, $order->get_coupons(), 'The coupon is applied' );
		// The $2.40 charged stays: 15 + 10 + 1.80 + 0.60 = 27.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 27.40 );
		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes, 'The locked order note. Notes: ' . wp_json_encode( $this->tax_notes( $order ) ) );
		$this->assertStringContainsString( 'The tax stays at $2.40', $notes[0] );
	}

	/**
	 * @testdox A coupon removed through the REST API from a paid (locked) order does not ask TaxJar: the order keeps the tax it was charged, with the locked order's note.
	 */
	public function test_coupon_removed_over_rest_from_a_locked_order_keeps_the_charged_tax() {
		$fixture = $this->create_placed_order();
		$order   = $this->v3_add_coupon( $fixture['order'] );
		// As test_coupon_added_over_rest_to_an_unlocked_order_asks_taxjar.
		$this->assert_order_tax( $order, 0.91, 0.60, 26.51 );
		$order->set_date_paid( time() );
		$order->set_status( 'processing' );
		$order->save();
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->v3_remove_coupons( wc_get_order( $order->get_id() ) );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertSame( array(), $order->get_coupons(), 'The coupon is gone' );
		// The $1.51 charged stays: 10 + 20 + 10 + 0.91 + 0.60 = 41.51.
		$this->assert_order_tax( $order, 0.91, 0.60, 41.51 );
		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes, 'The locked order note. Notes: ' . wp_json_encode( $this->tax_notes( $order ) ) );
		$this->assertStringContainsString( 'The tax stays at $1.51', $notes[0] );
	}

	// -------------------------------------------------------------------------
	// (3) WooCommerce's v4 orders API: on an update it changes the order's lines and saves
	// the order before it recalculates; v3 recalculates first and saves after. The same
	// request through each must give the same tax.
	// -------------------------------------------------------------------------

	/**
	 * @testdox The v4 orders API is registered in these tests.
	 */
	public function test_v4_orders_route_is_registered() {
		$this->assertArrayHasKey( '/wc/v4/orders', rest_get_server()->get_routes(), 'WooCommerce has the v4 orders API behind its rest-api-v4 flag' );
	}

	/**
	 * @testdox An order created through the v4 API asks TaxJar once and gets the same tax as the same order created through v3.
	 */
	public function test_v4_created_order_is_taxed_as_v3() {
		$v3 = $this->rest( 'POST', '/wc/v3/orders', $this->new_order_body(), 201 );
		$this->assertCount( 1, $this->requests, 'v3: one TaxJar request' );

		$this->requests = array();
		$v4             = $this->rest( 'POST', '/wc/v4/orders', $this->new_order_body(), 201 );
		$this->assertCount( 1, $this->requests, 'v4: one TaxJar request' );

		// Boulder 8%: A 0.80, B 1.60, shipping 0.80; total 30 + 10 + 2.40 + 0.80 = 43.20.
		$this->assert_order_tax( $v3, 2.40, 0.80, 43.20 );
		$this->assert_order_tax( $v4, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox An address change through the v4 API on an order that is not locked asks TaxJar once and taxes the order at the new address, as v3 does.
	 */
	public function test_v4_address_change_is_taxed_as_v3() {
		$v3_fixture = $this->create_placed_order();
		$v3         = $this->rest( 'PUT', '/wc/v3/orders/' . $v3_fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ), 200 );
		$this->assertCount( 1, $this->requests, 'v3: one TaxJar request' );

		$this->requests = array();
		$v4_fixture     = $this->create_placed_order();
		$v4             = $this->rest( 'PUT', '/wc/v4/orders/' . $v4_fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ), 200 );
		$this->assertCount( 1, $this->requests, 'v4: one TaxJar request' );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'v4: TaxJar was asked about the new address' );

		// Boulder 8%: A 0.80, B 1.60, shipping 0.80; total 43.20.
		$this->assert_order_tax( $v3, 2.40, 0.80, 43.20 );
		$this->assert_order_tax( $v4, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox A quantity change through the v4 API on an order that is not locked asks TaxJar once and gets TaxJar's tax, as v3 does.
	 */
	public function test_v4_quantity_change_is_taxed_as_v3() {
		$v3_fixture = $this->create_placed_order();
		$v3         = $this->rest(
			'PUT',
			'/wc/v3/orders/' . $v3_fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $v3_fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			),
			200
		);
		$this->assertCount( 1, $this->requests, 'v3: one TaxJar request' );

		$this->requests = array();
		$v4_fixture     = $this->create_placed_order();
		// v4 removes every line a request leaves out, so B is sent as it is.
		$v4 = $this->rest(
			'PUT',
			'/wc/v4/orders/' . $v4_fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $v4_fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
					array( 'id' => $v4_fixture['b'] ),
				),
			),
			200
		);
		$this->assertCount( 1, $this->requests, 'v4: one TaxJar request' );

		// Denver 6%: A $20 1.20, B 1.20, shipping 0.60; total 40 + 10 + 2.40 + 0.60 = 53.00.
		$this->assert_order_tax( $v3, 2.40, 0.60, 53.00 );
		$this->assert_order_tax( $v4, 2.40, 0.60, 53.00 );
		$this->assert_taxed_from_an_answer( $v4 );
	}

	/**
	 * @testdox A coupon added through the v4 API to an order that is not locked asks TaxJar once and gets TaxJar's tax, as v3 does.
	 */
	public function test_v4_coupon_added_is_taxed_as_v3() {
		$v3_fixture = $this->create_placed_order();
		$v3         = $this->v3_add_coupon( $v3_fixture['order'] );
		$this->assertCount( 1, $this->requests, 'v3: one TaxJar request' );

		$this->requests = array();
		$v4_fixture     = $this->create_placed_order();
		$v4             = $this->rest( 'PUT', '/wc/v4/orders/' . $v4_fixture['order']->get_id(), array( 'coupon_lines' => array( array( 'code' => 'half' ) ) ), 200 );

		$this->assertCount( 1, $this->requests, 'v4: one TaxJar request' );
		$this->assertEqualsWithDelta( 15.0, self::discount_sent( $this->requests[0] ), 0.001, 'v4: TaxJar was told about the $15 discount' );
		$this->assertCount( 1, $v4->get_coupons(), 'v4: the coupon is applied' );
		// As test_coupon_added_over_rest_to_an_unlocked_order_asks_taxjar: 0.91 + 0.60, total 26.51.
		$this->assert_order_tax( $v3, 0.91, 0.60, 26.51 );
		$this->assert_order_tax( $v4, 0.91, 0.60, 26.51 );
		$this->assert_taxed_from_an_answer( $v4 );
	}

	/**
	 * @testdox A coupon removed through the v4 API from an order that is not locked asks TaxJar once and gets TaxJar's tax on the full prices, as v3 does.
	 *
	 * Both remove the coupons a request leaves out. v3's calculate_coupons() removes every
	 * coupon and applies the listed ones again (a coupon line without a code is a 400), and
	 * v4 removes every line a request leaves out. Only the save differs: v4 removes the
	 * coupon and saves before it recalculates, v3 recalculates before it saves.
	 */
	public function test_v4_coupon_removed_is_taxed_as_v3() {
		$v3_fixture = $this->create_placed_order();
		$this->v3_add_coupon( $v3_fixture['order'] );
		$this->forget_created_in_request();
		$this->requests = array();
		$v3             = $this->v3_remove_coupons( wc_get_order( $v3_fixture['order']->get_id() ) );
		$this->assertCount( 1, $this->requests, 'v3: one TaxJar request' );
		$this->assertSame( array(), $v3->get_coupons(), 'v3: the coupon is gone' );

		$v4_fixture = $this->create_placed_order();
		$this->rest( 'PUT', '/wc/v4/orders/' . $v4_fixture['order']->get_id(), array( 'coupon_lines' => array( array( 'code' => 'half' ) ) ), 200 );
		$this->forget_created_in_request();
		$this->requests = array();
		$v4             = $this->rest( 'PUT', '/wc/v4/orders/' . $v4_fixture['order']->get_id(), array( 'coupon_lines' => array() ), 200 );

		$this->assertCount( 1, $this->requests, 'v4: one TaxJar request' );
		$this->assertEqualsWithDelta( 0.0, self::discount_sent( $this->requests[0] ), 0.001, 'v4: no discount sent' );
		$this->assertSame( array(), $v4->get_coupons(), 'v4: the coupon is gone' );
		// As test_coupon_removed_over_rest_from_an_unlocked_order_asks_taxjar: 1.80 + 0.60, total 42.40.
		$this->assert_order_tax( $v3, 1.80, 0.60, 42.40 );
		$this->assert_order_tax( $v4, 1.80, 0.60, 42.40 );
		$this->assert_taxed_from_an_answer( $v4 );
	}

	/**
	 * @testdox A coupon added through the v4 API to a paid (locked) order does not ask TaxJar: the order keeps the tax it was charged, with the locked order's note, as v3 does.
	 */
	public function test_v4_coupon_added_to_a_locked_order_keeps_the_charged_tax() {
		$fixture = $this->create_placed_order( 'processing' );

		$order = $this->rest( 'PUT', '/wc/v4/orders/' . $fixture['order']->get_id(), array( 'coupon_lines' => array( array( 'code' => 'half' ) ) ), 200 );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertCount( 1, $order->get_coupons(), 'The coupon is applied' );
		// As test_coupon_added_over_rest_to_a_locked_order_keeps_the_charged_tax: the $2.40
		// charged stays, 15 + 10 + 1.80 + 0.60 = 27.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 27.40 );
		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes, 'The locked order note. Notes: ' . wp_json_encode( $this->tax_notes( $order ) ) );
		$this->assertStringContainsString( 'The tax stays at $2.40', $notes[0] );
	}

	/**
	 * @testdox An address change through the v4 API on a paid (locked) order does not ask TaxJar: the order keeps the tax it was charged, with the locked order's note, as v3 does.
	 */
	public function test_v4_address_change_on_a_locked_order_keeps_the_charged_tax() {
		$fixture = $this->create_placed_order( 'processing' );

		$order = $this->rest( 'PUT', '/wc/v4/orders/' . $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ), 200 );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes, 'The locked order note. Notes: ' . wp_json_encode( $this->tax_notes( $order ) ) );
		$this->assertStringStartsWith( "This order's shipping address changed after its tax was charged.", $notes[0] );
	}
}
