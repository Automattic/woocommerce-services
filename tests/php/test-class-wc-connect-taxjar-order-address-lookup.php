<?php
/**
 * Tests for the live TaxJar lookup on orders created or re-addressed outside the cart.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Order_Address_Lookup
 *
 * The store is in Denver, CO 80202. A fake TaxJar answers with fixed rates per ZIP:
 *
 *   80202 (Denver)   state 2.9% + city 3.1% = 6%
 *   80301 (Boulder)  state 2.9% + city 5.1% = 8%
 *   other CO ZIPs    state 2.9%
 *
 * Out-of-state US addresses never reach TaxJar (the store has nexus in CO only).
 *
 * The placed order used by most tests was taxed at 6% in Denver:
 *
 *   Product A   $10.00  tax 0.60
 *   Product B   $20.00  tax 1.20
 *   Shipping    $10.00  tax 0.60
 *   ------------------------------
 *   cart tax 1.80, shipping tax 0.60, total 42.40
 *
 * Shipping is $10 so that every rate splits into whole cents: WooCommerce rounds
 * shipping tax per rate, which would otherwise blur the expected figures.
 *
 * The rule under test: TaxJar is asked only when the address the order is taxed on
 * changed, or when a new order has no tax yet. If it cannot answer, the tax the
 * order had is kept and a note says so.
 */
class WP_Test_WC_Connect_TaxJar_Order_Address_Lookup extends WC_Unit_Test_Case {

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
	 * When true the fake TaxJar fails every request.
	 *
	 * @var bool
	 */
	private $taxjar_down = false;

	/**
	 * Whether the fake TaxJar rejects the request as a ZIP that is not in the state.
	 *
	 * @var bool
	 */
	private $zip_not_in_state = false;

	/**
	 * When true the fake TaxJar exempts lines of $20 or more from the state rate, the
	 * way thresholds (such as clothing in some states) make two lines differ.
	 *
	 * @var bool
	 */
	private $state_threshold = false;

	/**
	 * When true the fake TaxJar taxes nothing: every line at 0%, and shipping not taxed,
	 * as for an order of clothing under the threshold in New York.
	 *
	 * @var bool
	 */
	private $taxes_nothing = false;

	/**
	 * When true the fake TaxJar exempts lines under $110 from every rate, as New York
	 * does clothing.
	 *
	 * @var bool
	 */
	private $exempt_under_110 = false;

	/**
	 * When true the fake TaxJar does not tax shipping, as in a state that doesn't.
	 *
	 * @var bool
	 */
	private $shipping_not_taxed = false;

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
	 * Enable automated taxes against a fake TaxJar and register the hooks as a store does.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		$this->requests           = array();
		$this->taxjar_down        = false;
		$this->zip_not_in_state   = false;
		$this->state_threshold    = false;
		$this->taxes_nothing      = false;
		$this->exempt_under_110   = false;
		$this->shipping_not_taxed = false;

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_taxjar' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		// Real notifier: the request path clears its notices, a no-op without a WC session.
		$notifier = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );

		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, $notifier );
		$this->integration->init();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows, products and options.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

		remove_all_filters( 'woocommerce_order_is_vat_exempt' );
		remove_all_actions( 'woocommerce_order_item_shipping_after_calculate_taxes' );
		// Leave the integration's own callback; drop only what a test added.
		remove_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'exempt_product_b' ), 20 );
		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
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

		if ( $this->zip_not_in_state ) {
			return array(
				'response' => array( 'code' => 400 ),
				'body'     => wp_json_encode(
					array(
						'status' => 400,
						'error'  => 'Bad Request',
						'detail' => 'to_zip ' . $body['to_zip'] . ' is not used within to_state ' . $body['to_state'],
					)
				),
			);
		}

		$rates = array( 'state_tax_rate' => 0.029 );
		if ( '80202' === $body['to_zip'] ) {
			$rates['city_tax_rate'] = 0.031;
		} elseif ( '80301' === $body['to_zip'] ) {
			$rates['city_tax_rate'] = 0.051;
		}
		$combined = array_sum( $rates );

		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$line_rates = $rates;
			if ( $this->taxes_nothing || '99999' === (string) $line_item['product_tax_code'] || ( $this->exempt_under_110 && (float) $line_item['unit_price'] < 110 ) ) {
				$line_rates = array_map( '__return_zero', $rates );
			} elseif ( $this->state_threshold && (float) $line_item['unit_price'] >= 20 ) {
				$line_rates['state_tax_rate'] = 0;
			}
			// As TaxJar answers: nothing taxable when no rate applies, and a $0 line at the
			// full rate with nothing taxable.
			$amount       = (float) $line_item['unit_price'] * (float) $line_item['quantity'] - (float) ( $line_item['discount'] ?? 0 );
			$line_items[] = array_merge(
				array( 'id' => $line_item['id'] ),
				$line_rates,
				array(
					'combined_tax_rate' => array_sum( $line_rates ),
					'taxable_amount'    => array_sum( $line_rates ) > 0 ? $amount : 0.0,
				)
			);
		}

		$breakdown = array( 'line_items' => $line_items );
		if ( ! $this->taxes_nothing && ! $this->shipping_not_taxed ) {
			$breakdown['shipping'] = array_merge( $rates, array( 'combined_tax_rate' => $combined ) );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => $combined,
						'has_nexus'       => true,
						'freight_taxable' => ! $this->taxes_nothing && ! $this->shipping_not_taxed,
						'jurisdictions'   => array(
							'country' => 'US',
							'state'   => 'CO',
							'county'  => 'DENVER',
							'city'    => 'DENVER',
						),
						'breakdown'       => $breakdown,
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
	 * @param string $street   Street.
	 * @param string $state    State.
	 * @return array
	 */
	private static function address( $postcode = '80202', $city = 'Denver', $street = '1 Main St', $state = 'CO' ) {
		return array(
			'country'   => 'US',
			'state'     => $state,
			'postcode'  => $postcode,
			'city'      => $city,
			'address_1' => $street,
		);
	}

	/**
	 * Forget which orders and items this PHP request created.
	 *
	 * Fixtures are built in the same request as the edit under test; on a store they
	 * were placed in an earlier one.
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
	 * Build the placed fixture order described in the class docblock.
	 *
	 * @param array $overrides Optional: 'a_tax' (hand-typed tax on A), 'shipping_method', 'status'
	 *                         (default on-hold with no payment date, so its tax is not locked).
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function create_placed_order( array $overrides = array() ) {
		$a_tax = $overrides['a_tax'] ?? '0.6';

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
		$rate_id       = $this->rate_id;

		$order = wc_create_order();
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );

		$a_id = $order->add_product( $this->create_product( '10' ), 1 );
		$b_id = $order->add_product( $this->create_product( '20' ), 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( $overrides['shipping_method'] ?? 'flat_rate' );
		$shipping->set_total( '10' );
		$shipping->set_taxes( array( 'total' => array( $rate_id => '0.6' ) ) );
		$order->add_item( $shipping );

		$order->get_item( $a_id, false )->set_taxes(
			array(
				'total'    => array( $rate_id => $a_tax ),
				'subtotal' => array( $rate_id => $a_tax ),
			)
		);
		$order->get_item( $b_id, false )->set_taxes(
			array(
				'total'    => array( $rate_id => '1.2' ),
				'subtotal' => array( $rate_id => '1.2' ),
			)
		);

		$cart_tax = round( (float) $a_tax + 1.2, 2 );

		$tax_line = new WC_Order_Item_Tax();
		$tax_line->set_rate_id( $rate_id );
		$tax_line->set_rate_code( 'US-CO-CO TAX-1' );
		$tax_line->set_label( 'CO Tax' );
		$tax_line->set_rate_percent( 6.0 );
		$tax_line->set_compound( false );
		$tax_line->set_tax_total( $cart_tax );
		$tax_line->set_shipping_tax_total( '0.6' );
		$order->add_item( $tax_line );

		$order->set_shipping_total( '10' );
		$order->set_cart_tax( $cart_tax );
		$order->set_shipping_tax( '0.6' );
		$order->set_total( 30 + 10 + $cart_tax + 0.6 );
		$order->set_status( $overrides['status'] ?? 'on-hold' );
		$order->save();
		$this->forget_created_in_request();

		return array(
			'order' => $order,
			'a'     => $a_id,
			'b'     => $b_id,
		);
	}

	/**
	 * Send a request to the orders REST API, as the POS app and integrations do.
	 *
	 * @param string $method   HTTP method.
	 * @param string $route    Route.
	 * @param array  $body     Request body.
	 * @param int    $expected Expected status.
	 * @return WC_Order The order reloaded from the database.
	 */
	private function rest( $method, $route, array $body, $expected ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( $expected, $response->get_status(), 'REST request failed: ' . wp_json_encode( $response->get_data() ) );

		// Every request starts clean; a new order's tax must come from TaxJar, not a warm cache.
		return wc_get_order( $response->get_data()['id'] );
	}

	/**
	 * Update an order through the REST API.
	 *
	 * @param int   $order_id Order id.
	 * @param array $body     Request body.
	 * @return WC_Order
	 */
	private function rest_update( $order_id, array $body ) {
		return $this->rest( 'PUT', '/wc/v3/orders/' . $order_id, $body, 200 );
	}

	/**
	 * Create an order through the REST API with A ($10), B ($20) and $10 shipping.
	 *
	 * @param array $overrides Body keys to replace.
	 * @return WC_Order
	 */
	private function rest_create( array $overrides = array() ) {
		$body = array_merge(
			array(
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
			),
			$overrides
		);

		return $this->rest( 'POST', '/wc/v3/orders', $body, 201 );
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
	 * Total tax on one order item.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Item id.
	 * @return float
	 */
	private function item_tax( WC_Order $order, $item_id ) {
		$taxes = $order->get_item( $item_id )->get_taxes();

		return (float) array_sum( $taxes['total'] );
	}

	/**
	 * Notes this plugin wrote about the order's tax, newest first.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function tax_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ),
				function ( $note ) {
					return false !== stripos( $note, 'tax' ) && false === stripos( $note, 'Adjusted stock' );
				}
			)
		);
	}

	// -------------------------------------------------------------------------
	// Address changes ask TaxJar.
	// -------------------------------------------------------------------------

	/**
	 * @testdox Moving the shipping address to another town taxes the order at that town's rate.
	 */
	public function test_address_change_taxes_order_at_new_rate() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		// 8%: A 0.80, B 1.60, shipping 0.80.
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001 );
		$this->assertEqualsWithDelta( 1.60, $this->item_tax( $order, $fixture['b'] ), 0.001 );

		$this->assertCount( 1, $this->requests, 'one TaxJar request' );
		$this->assertSame( '80301', $this->requests[0]['to_zip'] );
		$this->assertEqualsWithDelta( 10.0, (float) $this->requests[0]['shipping'], 0.001, 'shipping is sent' );

		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '80301', $notes[0], 'the note names the address' );
		$this->assertStringContainsString( '2.40', $notes[0], 'old tax' );
		$this->assertStringContainsString( '3.20', $notes[0], 'new tax' );
		$this->assertMatchesRegularExpression( '/recalculated from .*2\.40.* to .*3\.20.* with today\'s rates/', $notes[0], 'old tax first, in words' );
	}

	/**
	 * @testdox A street-only change asks TaxJar with the new street; two streets in one ZIP can differ.
	 */
	public function test_street_only_change_asks_taxjar() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => array( 'address_1' => '99 Other Rd' ) ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '99 OTHER RD', strtoupper( $this->requests[0]['to_street'] ) );
		// Same ZIP, same fake rate: the tax stays, and the note still records the lookup.
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 1, $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Moving the address out of the state the store collects in removes the tax, without a request.
	 */
	public function test_out_of_state_address_removes_tax() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '90210', 'Beverly Hills', '1 Rodeo Dr', 'CA' ) ) );

		$this->assert_order_tax( $order, 0.0, 0.0, 40.00 );
		$this->assertCount( 0, $order->get_taxes(), 'no tax lines left' );
		$this->assertCount( 0, $this->requests, 'no nexus, no request' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'using the store\'s tax rates', $notes[0] );
		$this->assertMatchesRegularExpression( '/updated from .*2\.40.* to .*0\.00/', $notes[0], 'old tax first, in words' );
		$this->assertStringNotContainsString( 'today\'s rates', $notes[0], 'TaxJar was not asked' );
	}

	/**
	 * Add a rate the merchant set up by hand for a state the store has no nexus in.
	 *
	 * @return int Rate id.
	 */
	private function insert_manual_ohio_rate() {
		return WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'OH',
				'tax_rate'          => '7.0000',
				'tax_rate_name'     => 'OH Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * @testdox Moving the address to a state with a manual rate charges that rate, as checkout does.
	 */
	public function test_out_of_state_address_keeps_manual_rate() {
		$fixture = $this->create_placed_order();
		$this->insert_manual_ohio_rate();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '43215', 'Columbus', '1 High St', 'OH' ) ) );

		// 7% of $30 and of $10 shipping.
		$this->assert_order_tax( $order, 2.10, 0.70, 42.80 );
		$this->assertCount( 0, $this->requests, 'no nexus, no request' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Columbus', $notes[0] );
		$this->assertStringContainsString( 'using the store\'s tax rates', $notes[0] );
	}

	/**
	 * @testdox An address change and a quantity change in one request tax the new amounts at the new rate.
	 */
	public function test_address_and_amount_change_together() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		// 8%: A $20 1.60, B 1.60, shipping 0.80.
		$this->assert_order_tax( $order, 3.20, 0.80, 54.00 );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @testdox A hand-typed tax is replaced when the address changes, and the note records it.
	 */
	public function test_hand_typed_tax_replaced_on_address_change() {
		$fixture = $this->create_placed_order( array( 'a_tax' => '1.00' ) );

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001 );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '2.80', $notes[0], 'old tax includes the typed figure' );
	}

	/**
	 * @testdox On an address change, a taxable fee is taxed at its class's new rate and a non-taxable fee stays untaxed.
	 */
	public function test_fees_on_address_change() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'  => self::address( '80301', 'Boulder' ),
				'fee_lines' => array(
					array(
						'name'       => 'Service',
						'total'      => '10.00',
						'tax_status' => 'taxable',
						'tax_class'  => '',
					),
					array(
						'name'       => 'Deposit',
						'total'      => '5.00',
						'tax_status' => 'none',
					),
				),
			)
		);

		$fees = array();
		foreach ( $order->get_fees() as $fee ) {
			$fees[ $fee->get_name() ] = $fee;
		}
		// 8% of the $10 fee; nothing on the deposit.
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fees['Service']->get_id() ), 0.001 );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fees['Deposit']->get_id() ), 0.001 );
		// A 0.80 + B 1.60 + fee 0.80; shipping 0.80; 30 + 10 + 15 + 3.20 + 0.80.
		$this->assert_order_tax( $order, 3.20, 0.80, 59.00 );
	}

	// -------------------------------------------------------------------------
	// A discount fee on a looked-up order takes off only the tax charged (WOOTAX-442).
	//
	// The rule (WOOTAX-471): a taxable negative fee is shared across the items that add
	// to the order by what they cost, taxed or not, and takes off at each rate:
	//
	// Fee tax at a rate = fee x (the items' tax at that rate) / (the items' cost)
	//
	// Before, the lookup taxed the fee's whole amount at its class's full rate.
	// -------------------------------------------------------------------------

	/**
	 * An item's taxes by rate id, as floats.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Item id.
	 * @return float[]
	 */
	private function taxes_by_rate( WC_Order $order, $item_id ) {
		return array_map( 'floatval', $order->get_item( $item_id )->get_taxes()['total'] );
	}

	/**
	 * The rate id under which an item was charged a given tax.
	 *
	 * @param float[] $taxes  Taxes by rate id.
	 * @param float   $amount Tax charged.
	 * @return int
	 */
	private function rate_id_charged( array $taxes, $amount ) {
		foreach ( $taxes as $rate_id => $tax ) {
			if ( abs( $tax - $amount ) < 0.0001 ) {
				return (int) $rate_id;
			}
		}
		$this->fail( 'No rate charged ' . $amount . ' in ' . wp_json_encode( $taxes ) );
	}

	/**
	 * Assert a discount fee's taxes, by the rates its order's product was charged.
	 *
	 * @param WC_Order $order      Order.
	 * @param int      $fee_id     Fee item id.
	 * @param int      $product_id Item id of a product charged every rate.
	 * @param array    $expected   [ tax the product was charged at a rate, fee tax expected at that rate ].
	 */
	private function assert_fee_taxes_by_charged_rate( WC_Order $order, $fee_id, $product_id, array $expected ) {
		$product_taxes = $this->taxes_by_rate( $order, $product_id );
		$fee_taxes     = $this->taxes_by_rate( $order, $fee_id );

		$this->assertCount( count( $expected ), $fee_taxes, 'one fee tax per rate charged: ' . wp_json_encode( $fee_taxes ) );
		foreach ( $expected as list( $charged, $fee_tax ) ) {
			$rate_id = $this->rate_id_charged( $product_taxes, $charged );
			$this->assertArrayHasKey( $rate_id, $fee_taxes, 'fee taxed at the rate the product was charged ' . $charged );
			$this->assertEqualsWithDelta( $fee_tax, $fee_taxes[ $rate_id ], 0.000001, 'fee tax at the rate the product was charged ' . $charged );
		}
	}

	/**
	 * Create through the REST API, at Denver, the order of WOOTAX-442: a $20 taxable
	 * product, a $10 product that is not taxable and a taxable -$10 fee.
	 *
	 * @param array  $shipping_lines Shipping lines. Default none.
	 * @param array  $more           More body keys, such as coupon_lines. Default none.
	 * @param string $fee_tax_status Optional: the fee's tax status. Default taxable
	 *                               ('none' gives the order of WOOTAX-444).
	 * @return array{order: WC_Order, taxable: int, untaxed: int, fee: int}
	 */
	private function rest_create_with_discount_fee( array $shipping_lines = array(), array $more = array(), $fee_tax_status = 'taxable' ) {
		$untaxed = $this->create_product( '10' );
		$untaxed->set_tax_status( 'none' );
		$untaxed->save();

		$order = $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( '20' )->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $untaxed->get_id(),
						'quantity'   => 1,
					),
				),
				'fee_lines'      => array(
					array(
						'name'       => 'Discount',
						'total'      => '-10.00',
						'tax_status' => $fee_tax_status,
						'tax_class'  => '',
					),
				),
				'shipping_lines' => $shipping_lines,
			) + $more
		);

		$lines = array_keys( $order->get_items() );
		$fees  = array_keys( $order->get_fees() );

		return array(
			'order'   => $order,
			'taxable' => $lines[0],
			'untaxed' => $lines[1],
			'fee'     => $fees[0],
		);
	}

	/**
	 * @testdox A REST-created order with a discount fee takes off only the tax its items are charged, as Recalculate does.
	 */
	public function test_rest_created_discount_fee_takes_off_only_charged_tax() {
		$created = $this->rest_create_with_discount_fee();
		$order   = $created['order'];

		// Denver, 2.9% + 3.1%. The $20 product: 0.58 + 0.62 = 1.20. The $10 product: none.
		// The fee is shared over 20 + 10 = 30:
		// 2.9%: -10 x 0.58 / 30 = -0.193333
		// 3.1%: -10 x 0.62 / 30 = -0.206667   (together -0.40, 6% of the taxed $6.67 share)
		// Cart tax 1.20 - 0.40 = 0.80; total 20 + 10 - 10 + 0.80 = 20.80.
		// Trunk took the full 6% off the whole fee: -0.60, total 20.60.
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $created['taxable'] ), 0.001, 'taxable product' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $created['untaxed'] ), 0.001, 'product that is not taxable' );
		$this->assert_fee_taxes_by_charged_rate(
			$order,
			$created['fee'],
			$created['taxable'],
			array(
				array( 0.58, -0.193333 ),
				array( 0.62, -0.206667 ),
			)
		);
		$this->assert_order_tax( $order, 0.80, 0.0, 20.80 );
		$this->assertCount( 1, $this->requests, 'one lookup; the split asks nothing more' );
		$this->assertSame( array(), $this->tax_notes( $order ), 'a new order gets no tax note' );

		// Recalculate on the order screen gives the same fee tax and total.
		$this->forget_created_in_request();
		$recalculated = $this->admin_recalculate( $order );

		$this->assert_fee_taxes_by_charged_rate(
			$recalculated,
			$created['fee'],
			$created['taxable'],
			array(
				array( 0.58, -0.193333 ),
				array( 0.62, -0.206667 ),
			)
		);
		$this->assert_order_tax( $recalculated, 0.80, 0.0, 20.80 );
	}

	/**
	 * @testdox WOOTAX-444: a REST-created order with a discount fee that is not taxable takes off only the tax its items are charged, as Recalculate does: $20.80 on both.
	 */
	public function test_rest_created_not_taxable_discount_fee_takes_off_only_charged_tax() {
		$created = $this->rest_create_with_discount_fee( array(), array(), 'none' );
		$order   = $created['order'];

		// As for a taxable fee: Denver, 2.9% + 3.1%, the $20 product 0.58 + 0.62, the fee
		// over 20 + 10 = 30: -0.193333 and -0.206667. Cart tax 0.80; total 20.80.
		// Trunk gave the fee no tax: cart tax 1.20, total 21.20; Recalculate then 20.80.
		$expected = array(
			array( 0.58, -0.193333 ),
			array( 0.62, -0.206667 ),
		);
		$this->assertSame( 'none', $order->get_item( $created['fee'] )->get_tax_status(), 'the fee stays not taxable' );
		$this->assert_fee_taxes_by_charged_rate( $order, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $order, 0.80, 0.0, 20.80 );
		$this->assertCount( 1, $this->requests, 'one lookup; the split asks nothing more' );

		$this->forget_created_in_request();
		$recalculated = $this->admin_recalculate( $order );

		$this->assert_fee_taxes_by_charged_rate( $recalculated, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $recalculated, 0.80, 0.0, 20.80 );
	}

	/**
	 * @testdox WOOTAX-444: an address change on an order with a discount fee that is not taxable takes off only the tax charged at the new address.
	 */
	public function test_address_change_with_not_taxable_discount_fee_takes_off_only_charged_tax() {
		$created = $this->rest_create_with_discount_fee(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
			),
			array(),
			'none'
		);
		$this->forget_created_in_request();

		$order = $this->rest_update( $created['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		// As for a taxable fee: Boulder, 2.9% + 5.1%, the fee over 20 + 10 + 10 = 40:
		// -0.2175 and -0.3825. Cart tax 1.60 - 0.60 = 1.00, shipping tax 0.80, total 31.80.
		// Trunk gave the fee no tax: cart tax 1.60, total 32.40.
		$this->assert_fee_taxes_by_charged_rate(
			$order,
			$created['fee'],
			$created['taxable'],
			array(
				array( 0.58, -0.2175 ),
				array( 1.02, -0.3825 ),
			)
		);
		$this->assert_order_tax( $order, 1.00, 0.80, 31.80 );
		$this->assertCount( 2, $this->requests, 'one lookup to create, one for the new address' );
	}

	/**
	 * @testdox A REST edit that adds a product and leaves the discount fee as it was splits the fee again, as Recalculate does. The edit changes what the tax is based on, so it asks TaxJar (D-3 on WOOTAX-470).
	 */
	public function test_rest_edit_beside_unchanged_discount_fee_splits_it_again() {
		$created = $this->rest_create_with_discount_fee();
		$this->forget_created_in_request();

		$order = $this->rest_update(
			$created['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		// The $100 product takes the $20 product's rates: 2.90 + 3.10. The fee is shared
		// over 20 + 10 + 100 = 130, charged 2.9% 0.58 + 2.90 = 3.48 and 3.1% 0.62 + 3.10 = 3.72:
		// 2.9%: -10 x 3.48 / 130 = -0.267692
		// 3.1%: -10 x 3.72 / 130 = -0.286154
		// Cart tax 0.58 + 2.90 - 0.27 + 0.62 + 3.10 - 0.29 = 6.64; total 120 + 6.64 = 126.64.
		// Kept as it was, the fee would take off -0.40, for 6.80 and 126.80.
		$expected = array(
			array( 0.58, -0.267692 ),
			array( 0.62, -0.286154 ),
		);
		$this->assert_fee_taxes_by_charged_rate( $order, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $order, 6.64, 0.0, 126.64 );
		$this->assertCount( 2, $this->requests, 'the creation and the edit, which adds a product, asked TaxJar' );

		// A later Recalculate keeps that total.
		$this->forget_created_in_request();
		$recalculated = $this->admin_recalculate( $order );

		$this->assert_fee_taxes_by_charged_rate( $recalculated, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $recalculated, 6.64, 0.0, 126.64 );
	}

	/**
	 * @testdox A REST-created order with a coupon and a discount fee splits the fee over the discounted items, as Recalculate does.
	 */
	public function test_rest_created_discount_fee_with_coupon_is_split_over_discounted_items() {
		$coupon = WC_Helper_Coupon::create_coupon(
			'tenoff',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '10',
			)
		);

		$created = $this->rest_create_with_discount_fee(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
			),
			array( 'coupon_lines' => array( array( 'code' => 'tenoff' ) ) )
		);
		$order   = $created['order'];

		// WooCommerce shares the fixed $10 coupon on an order evenly over the two lines: the
		// $20 product is left at $15, the $10 one at $5; the shipping keeps its $10. Denver,
		// 2.9% + 3.1%: the product's $15 is charged 0.435 + 0.465, the shipping 0.29 + 0.31.
		// The fee is shared over 15 + 5 + 10 = 30:
		// 2.9%: -10 x (0.435 + 0.29) / 30 = -0.241667
		// 3.1%: -10 x (0.465 + 0.31) / 30 = -0.258333
		// Cart tax 0.44 + 0.47 - 0.24 - 0.26 = 0.41, shipping tax 0.60,
		// total 15 + 5 + 10 - 10 + 0.41 + 0.60 = 21.01.
		// Split before the coupon (over 20 + 10 + 10 = 40), the fee would keep -0.2175 and
		// -0.2325.
		$expected = array(
			array( 0.435, -0.241667 ),
			array( 0.465, -0.258333 ),
		);
		$this->assert_fee_taxes_by_charged_rate( $order, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $order, 0.41, 0.60, 21.01 );

		$this->forget_created_in_request();
		$recalculated = $this->admin_recalculate( $order );

		$this->assert_fee_taxes_by_charged_rate( $recalculated, $created['fee'], $created['taxable'], $expected );
		$this->assert_order_tax( $recalculated, 0.41, 0.60, 21.01 );

		$coupon->delete( true );
	}

	/**
	 * @testdox A REST edit that leaves no taxed line beside a discount fee leaves the order at no tax, never below $0.
	 */
	public function test_rest_edit_that_leaves_no_taxed_line_beside_discount_fee_takes_no_tax_off() {
		$created = $this->rest_create_with_discount_fee();
		$this->forget_created_in_request();

		$order = $this->rest_update(
			$created['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $created['taxable'],
						'quantity' => 0,
					),
				),
			)
		);

		// Only the $10 product that is not taxable is left: the fee takes no tax off.
		// Kept as it was, it would take off -0.40, for tax of -0.40.
		$this->assertSame( array(), array_filter( $this->taxes_by_rate( $order, $created['fee'] ) ), 'the fee takes no tax off' );
		$this->assert_order_tax( $order, 0.0, 0.0, 0.0 );
		$this->assertCount( 2, $this->requests, 'the creation and the edit, which removes the taxed line, asked TaxJar' );
	}

	/**
	 * @testdox An address change on an order with a discount fee takes off only the tax charged at the new address.
	 */
	public function test_address_change_with_discount_fee_takes_off_only_charged_tax() {
		$created = $this->rest_create_with_discount_fee(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
			)
		);

		// Denver, 2.9% + 3.1%: product 0.58 + 0.62, shipping 0.29 + 0.31; the fee over
		// 20 + 10 + 10 = 40: -10 x 0.87 / 40 = -0.2175 and -10 x 0.93 / 40 = -0.2325.
		// Cart tax 1.20 - 0.45 = 0.75, shipping tax 0.60, total 30 + 0.75 + 0.60 = 31.35.
		$this->assert_order_tax( $created['order'], 0.75, 0.60, 31.35 );
		$this->forget_created_in_request();

		$order = $this->rest_update( $created['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		// Boulder, 2.9% + 5.1%. Product: 0.58 + 1.02 = 1.60. Shipping: 0.29 + 0.51 = 0.80.
		// Charged: 2.9% 0.58 + 0.29 = 0.87; 5.1% 1.02 + 0.51 = 1.53. Cost 20 + 10 + 10 = 40.
		// 2.9%: -10 x 0.87 / 40 = -0.2175
		// 5.1%: -10 x 1.53 / 40 = -0.3825   (together -0.60)
		// Cart tax 1.60 - 0.60 = 1.00, shipping tax 0.80, total 30 + 1.00 + 0.80 = 31.80.
		// Trunk took the full 8% off the whole fee: -0.80, total 31.60.
		$this->assert_fee_taxes_by_charged_rate(
			$order,
			$created['fee'],
			$created['taxable'],
			array(
				array( 0.58, -0.2175 ),
				array( 1.02, -0.3825 ),
			)
		);
		$this->assert_order_tax( $order, 1.00, 0.80, 31.80 );
		$this->assertCount( 2, $this->requests, 'one lookup to create, one for the new address' );
	}

	/**
	 * @testdox A discount fee added in an edit that asks TaxJar takes off only the tax charged.
	 */
	public function test_discount_fee_added_with_address_change_takes_off_only_charged_tax() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'  => self::address( '80301', 'Boulder' ),
				'fee_lines' => array(
					array(
						'name'       => 'Discount',
						'total'      => '-10.00',
						'tax_status' => 'taxable',
						'tax_class'  => '',
					),
					array(
						'name'       => 'Deposit',
						'total'      => '10.00',
						'tax_status' => 'none',
					),
				),
			)
		);

		$fees = array();
		foreach ( $order->get_fees() as $fee_id => $fee ) {
			$fees[ $fee->get_name() ] = $fee_id;
		}

		// Boulder, 2.9% + 5.1%. A $10: 0.29 + 0.51. B $20: 0.58 + 1.02. Shipping $10: 0.29 + 0.51.
		// The $10 deposit is not taxed but takes its share. Cost 10 + 20 + 10 + 10 = 50.
		// Charged: 2.9% 0.29 + 0.58 + 0.29 = 1.16; 5.1% 0.51 + 1.02 + 0.51 = 2.04.
		// 2.9%: -10 x 1.16 / 50 = -0.232
		// 5.1%: -10 x 2.04 / 50 = -0.408   (together -0.64)
		// Cart tax 0.80 + 1.60 - 0.64 = 1.76, shipping tax 0.80,
		// total 10 + 20 + 10 - 10 + 10 + 1.76 + 0.80 = 42.56.
		// Trunk took the full 8% off the whole fee: -0.80, total 42.40.
		$this->assert_fee_taxes_by_charged_rate(
			$order,
			$fees['Discount'],
			$fixture['b'],
			array(
				array( 0.58, -0.232 ),
				array( 1.02, -0.408 ),
			)
		);
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fees['Deposit'] ), 0.001, 'deposit' );
		$this->assert_order_tax( $order, 1.76, 0.80, 42.56 );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @testdox A programmatic address change saved before the recalculation still asks TaxJar.
	 */
	public function test_programmatic_address_change_saved_first() {
		$fixture = $this->create_placed_order();
		$order   = wc_get_order( $fixture['order']->get_id() );

		$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
		$order->save();
		$order->calculate_totals();

		$order = wc_get_order( $order->get_id() );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @testdox Recalculating twice after one address change asks and notes once.
	 */
	public function test_second_recalculation_does_not_ask_again() {
		$fixture = $this->create_placed_order();
		$order   = wc_get_order( $fixture['order']->get_id() );

		$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
		$order->calculate_totals();
		$order->calculate_totals();

		$order = wc_get_order( $order->get_id() );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, $this->tax_notes( $order ) );
	}

	/**
	 * @testdox The lookup works without a customer session, as in cron or WP-CLI.
	 */
	public function test_lookup_without_customer_session() {
		$fixture       = $this->create_placed_order();
		$customer      = WC()->customer;
		WC()->customer = null;

		try {
			$order = wc_get_order( $fixture['order']->get_id() );
			$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
			$order->calculate_totals();
		} finally {
			WC()->customer = $customer;
		}

		$this->assert_order_tax( wc_get_order( $order->get_id() ), 2.40, 0.80, 43.20 );
	}

	// -------------------------------------------------------------------------
	// Lookup failures keep the tax.
	// -------------------------------------------------------------------------

	/**
	 * @testdox If TaxJar does not answer, an address change keeps the order's tax and notes it.
	 */
	public function test_failed_lookup_keeps_tax_and_notes_it() {
		$fixture           = $this->create_placed_order();
		$this->taxjar_down = true;

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 1, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
	}

	/**
	 * @testdox If TaxJar does not answer, an address and quantity change re-apply the recorded rate.
	 */
	public function test_failed_lookup_with_amount_change_reapplies_recorded_rate() {
		$fixture           = $this->create_placed_order();
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		// 6% recorded: A $20 1.20, B 1.20, shipping 0.60.
		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes, 'one note for one update' );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
		$this->assertStringContainsString( 'already saved on the order were used instead', $notes[0] );
		$this->assertStringContainsString( '2.40', $notes[0], 'old tax: 1.80 + 0.60' );
		$this->assertStringContainsString( '3.00', $notes[0], 'new tax: 2.40 + 0.60' );
		$this->assertMatchesRegularExpression( '/went from .*2\.40.* to .*3\.00/', $notes[0], 'old tax first, in words' );
		$this->assertStringNotContainsString( 'when the order was placed', $notes[0] );
		$this->assertStringNotContainsString( 'was kept', $notes[0], 'The tax changed, so the note must not say it was kept.' );
		$this->assertStringNotContainsString( 'because the order changed', $notes[0], 'the change is told once' );
	}

	// -------------------------------------------------------------------------
	// An order that has a refund is locked (WOOTAX-413).
	// -------------------------------------------------------------------------

	/**
	 * Refund item A of the fixture order, with or without its tax.
	 *
	 * @param array $fixture    Result of create_placed_order().
	 * @param bool  $refund_tax Whether the refund includes A's tax.
	 */
	private function refund_item_a( array $fixture, $refund_tax = true ) {
		$refund = wc_create_refund(
			array(
				'order_id'   => $fixture['order']->get_id(),
				'amount'     => $refund_tax ? 10.60 : 10.00,
				'line_items' => array(
					$fixture['a'] => array(
						'qty'          => 1,
						'refund_total' => 10.00,
						'refund_tax'   => $refund_tax ? array( $this->rate_id => 0.60 ) : array(),
					),
				),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'Refunded: ' . ( is_wp_error( $refund ) ? $refund->get_error_message() : '' ) );
		$this->forget_created_in_request();
	}

	/**
	 * Refund an amount of the fixture order with no lines, as "Refund manually" with only
	 * an amount does.
	 *
	 * @param array $fixture Result of create_placed_order().
	 * @return WC_Order_Refund
	 */
	private function refund_amount_only( array $fixture ) {
		$refund = wc_create_refund(
			array(
				'order_id' => $fixture['order']->get_id(),
				'amount'   => 5.00,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'Refunded: ' . ( is_wp_error( $refund ) ? $refund->get_error_message() : '' ) );
		$this->forget_created_in_request();

		return $refund;
	}

	/**
	 * Assert that an order that has a refund got one locked-order note, and that the note
	 * does not say the order was paid: it has no payment date.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $first The note's first line.
	 */
	private function assert_one_unpaid_locked_note( WC_Order $order, $first ) {
		$this->assertNull( $order->get_date_paid( 'edit' ), 'Precondition: no payment date' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes, 'Notes: ' . wp_json_encode( $notes ) );
		$locked = $this->locked_order_notes( $order );
		$this->assertCount( 1, $locked, 'The locked-order note' );
		$this->assertStringStartsWith( $first, $locked[0] );
		$this->assertStringContainsString( 'The tax stays at', $locked[0] );
		$this->assertDoesNotMatchRegularExpression( '/\bpaid\b/i', $locked[0], 'The order has no payment date' );
		$this->assertStringNotContainsString( 'refunded tax', $notes[0], 'No refunded-tax note' );
	}

	/**
	 * @testdox An address and tax class change on an order that can't be edited ask TaxJar, and the note doesn't say the tax was kept.
	 */
	public function test_address_and_class_change_on_locked_order_asks_taxjar_without_kept_note() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'        => $fixture['a'],
						'tax_class' => 'reduced-rate',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'one TaxJar request' );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['a'] )->get_tax_class() );

		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'with today\'s rates', $notes[0] );
		$this->assertStringNotContainsString( 'can no longer be edited', $notes[0] );
	}

	/**
	 * @testdox WOOTAX-413: on an order with no payment date whose $10 line was refunded in full with its tax, changing that line's amount to $5 keeps its $0.60 tax, asks nothing, and gets the locked-order note.
	 */
	public function test_amount_change_of_a_refunded_line_keeps_its_tax() {
		$fixture = $this->create_placed_order();
		$this->refund_item_a( $fixture );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 1,
						'subtotal' => '5.00',
						'total'    => '5.00',
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A keeps the tax it was charged' );
		$this->assertEqualsWithDelta( 0.60, $order->get_tax_refunded_for_item( $fixture['a'], $this->rate_id ), 0.001, 'the refund still matches it' );
		// Charged: A 0.60 + B 1.20 = 1.80, shipping 0.60. Total 5 + 20 + 10 + 2.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 37.40 );
		$this->assert_one_unpaid_locked_note( $order, 'This order changed after its tax was charged.' );
	}

	/**
	 * @testdox WOOTAX-413: on the same order, changing the refunded line's tax class keeps its $0.60 tax and the order total, and gets the locked-order note.
	 */
	public function test_class_change_of_a_refunded_line_keeps_its_tax() {
		$fixture = $this->create_placed_order();
		$this->refund_item_a( $fixture );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'        => $fixture['a'],
						'tax_class' => 'reduced-rate',
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A keeps the tax it was charged' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assert_one_unpaid_locked_note( $order, 'This order changed after its tax was charged.' );
	}

	/**
	 * @testdox An address change on an order with refunded tax keeps the tax charged without a lookup, with the locked-order address note instead of a refunded-tax note.
	 */
	public function test_address_change_with_refunded_tax_keeps_charged_tax() {
		$fixture = $this->create_placed_order();
		$this->refund_item_a( $fixture );

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertSame( array( $this->rate_id ), array_map( fn( $line ) => (int) $line->get_rate_id(), array_values( $order->get_taxes() ) ), 'the tax line keeps its rate id' );
		$this->assertEqualsWithDelta( 0.60, $order->get_tax_refunded_for_item( $fixture['a'], $this->rate_id ), 0.001, 'the refund still matches a rate on the order' );
		$this->assert_one_unpaid_locked_note( $order, "This order's shipping address changed after its tax was charged." );
	}

	/**
	 * @testdox A refund with no tax on a line charged no tax locks the order too: a later edit does not add tax to that line (George on WOOTAX-413, case 1).
	 */
	public function test_refund_of_a_line_charged_no_tax_locks_the_order() {
		$fixture = $this->create_placed_order( array( 'a_tax' => '0' ) );
		$this->refund_item_a( $fixture, false );
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $fixture['order']->get_id() )->get_total_tax_refunded(), 0.001, 'Precondition: no tax refunded' );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A stays at no tax' );
		// Charged: B 1.20, shipping 0.60. Total 20 + 20 + 10 + 1.80.
		$this->assert_order_tax( $order, 1.20, 0.60, 51.80 );
		$this->assert_one_unpaid_locked_note( $order, 'This order changed after its tax was charged.' );
	}

	/**
	 * @testdox A refund of an amount with no lines records no refunded tax, and still locks the order (George on WOOTAX-413, case 2).
	 */
	public function test_amount_only_refund_locks_the_order() {
		$fixture = $this->create_placed_order();
		$this->refund_amount_only( $fixture );
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $fixture['order']->get_id() )->get_total_tax_refunded(), 0.001, 'An amount-only refund records no refunded tax' );

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assert_one_unpaid_locked_note( $order, "This order's shipping address changed after its tax was charged." );
	}

	/**
	 * @testdox A refund of $0 that only returns a line locks the order too: any refund counts (WOOTAX-413).
	 */
	public function test_zero_refund_locks_the_order() {
		$fixture = $this->create_placed_order();
		$refund  = wc_create_refund(
			array(
				'order_id'   => $fixture['order']->get_id(),
				'amount'     => 0,
				'line_items' => array(
					$fixture['a'] => array(
						'qty'          => 1,
						'refund_total' => 0,
						'refund_tax'   => array(),
					),
				),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'Refunded: ' . ( is_wp_error( $refund ) ? $refund->get_error_message() : '' ) );
		$this->forget_created_in_request();
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $fixture['order']->get_id() )->get_total_refunded(), 0.001, 'Precondition: nothing refunded' );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['b'],
						'quantity' => 1,
						'subtotal' => '5.00',
						'total'    => '5.00',
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B keeps the tax it was charged' );
		// Charged: A 0.60 + B 1.20, shipping 0.60. Total 10 + 5 + 10 + 2.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 27.40 );
		$this->assert_one_unpaid_locked_note( $order, 'This order changed after its tax was charged.' );
	}

	/**
	 * @testdox Deleting an order's only refund unlocks it again: its next edit asks TaxJar and follows it (George on WOOTAX-413).
	 */
	public function test_deleting_the_only_refund_unlocks_the_order() {
		$fixture = $this->create_placed_order();
		$refund  = $this->refund_amount_only( $fixture );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);
		$this->assertCount( 0, $this->requests, 'Locked while it has the refund' );
		// Charged: 1.80 + 0.60. Total 20 + 20 + 10 + 2.40.
		$this->assert_order_tax( $order, 1.80, 0.60, 52.40 );

		// The merchant deletes the refund on the order screen, as WC_AJAX::delete_refund() does.
		$refund_id = $refund->get_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_refunds(), 'The refund is gone' );

		$order = $this->rest_update( $order->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 1, $this->requests, 'Not locked: the edit asks TaxJar' );
		// Boulder 8%: A $20 1.60, B $20 1.60, shipping $10 0.80. Total 20 + 20 + 10 + 4.00.
		$this->assert_order_tax( $order, 3.20, 0.80, 54.00 );
	}

	/**
	 * @testdox An order with no refund and no payment date still follows its edits: changing a line's amount re-taxes it (WOOTAX-413).
	 */
	public function test_order_without_refund_or_payment_follows_its_edits() {
		$fixture           = $this->create_placed_order();
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 1,
						'subtotal' => '5.00',
						'total'    => '5.00',
					),
				),
			)
		);

		// The tax service does not answer, so the recorded 6% is re-applied: A $5 0.30.
		$this->assertEqualsWithDelta( 0.30, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A is re-taxed' );
		$this->assert_order_tax( $order, 1.50, 0.60, 37.10 );
		$this->assertSame( array(), $this->locked_order_notes( $order ), 'Not locked' );
	}

	// -------------------------------------------------------------------------
	// Everything else makes no request.
	// -------------------------------------------------------------------------

	/**
	 * @testdox A save that changes nothing about the taxed address makes no request.
	 */
	public function test_no_request_without_address_change() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'billing'  => array( 'phone' => '555-0100' ),
				'shipping' => self::address(),
			)
		);

		$this->assertCount( 0, $this->requests, 're-sending the same address is not a change' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A quantity change on an order that is not locked asks TaxJar.
	 */
	public function test_quantity_change_asks_taxjar() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Denver 6%: A 1.20, B 1.20, shipping 0.60.
		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );
	}

	/**
	 * @testdox With tax based on billing, a shipping address change makes no request.
	 */
	public function test_billing_based_ignores_shipping_change() {
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox With no shipping country, the billing address is the taxed one, and changing it asks TaxJar.
	 */
	public function test_shipping_based_falls_back_to_billing() {
		$fixture = $this->create_placed_order();
		$order   = wc_get_order( $fixture['order']->get_id() );
		$order->set_address( array_fill_keys( array( 'country', 'state', 'postcode', 'city', 'address_1' ), '' ), 'shipping' );
		$order->save();
		$this->forget_created_in_request();

		$order = $this->rest_update( $order->get_id(), array( 'billing' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'] );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox With tax based on billing, a billing address change asks TaxJar.
	 */
	public function test_billing_based_asks_on_billing_change() {
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'billing' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'] );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox A local pickup order is taxed at the store, so a customer address change makes no request.
	 */
	public function test_local_pickup_ignores_address_change() {
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * Move the store to Boulder, so the store address and the fixture's Denver customer differ in rate.
	 */
	private function move_store_to_boulder() {
		update_option( 'woocommerce_store_city', 'Boulder' );
		update_option( 'woocommerce_store_postcode', '80301' );
	}

	/**
	 * Change the fixture order's shipping method over REST, keeping its amount.
	 *
	 * @param WC_Order $order     Fixture order.
	 * @param string   $method_id New method id.
	 * @return WC_Order
	 */
	private function rest_switch_shipping_method( WC_Order $order, $method_id ) {
		$shipping_ids = array_keys( $order->get_shipping_methods() );

		return $this->rest_update(
			$order->get_id(),
			array(
				'shipping_lines' => array(
					array(
						'id'           => reset( $shipping_ids ),
						'method_id'    => $method_id,
						'method_title' => $method_id,
						'total'        => '10.00',
					),
				),
			)
		);
	}

	/**
	 * @testdox Switching a delivery order to local pickup taxes it at the store address.
	 */
	public function test_switch_to_local_pickup_asks_at_store_address() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();

		$order = $this->rest_switch_shipping_method( $fixture['order'], 'local_pickup' );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		// 8%: A 0.80, B 1.60, shipping 0.80.
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertCount( 1, $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Switching a local pickup order to delivery taxes it at the customer's address.
	 */
	public function test_switch_to_delivery_asks_at_customer_address() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );

		$order = $this->rest_switch_shipping_method( $fixture['order'], 'flat_rate' );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 1, $this->tax_notes( $order ) );
	}

	/**
	 * @testdox With base tax for local pickup turned off, switching to local pickup is not a change.
	 */
	public function test_switch_to_local_pickup_without_base_tax_makes_no_request() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();
		add_filter( 'woocommerce_apply_base_tax_for_local_pickup', '__return_false' );

		try {
			$order = $this->rest_switch_shipping_method( $fixture['order'], 'local_pickup' );
		} finally {
			remove_filter( 'woocommerce_apply_base_tax_for_local_pickup', '__return_false' );
		}

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox A REST order created with local pickup is taxed at the store and gets no note.
	 */
	public function test_rest_created_local_pickup_order_is_taxed_at_store() {
		$this->move_store_to_boulder();

		$order = $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'shipping_lines' => array(
					array(
						'method_id'    => 'local_pickup',
						'method_title' => 'Pickup',
						'total'        => '10.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'] );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertSame( array(), $this->tax_notes( $order ), 'a new order gets no tax note' );
	}

	// -------------------------------------------------------------------------
	// Admin Recalculate taxes a local pickup order at the store, as WooCommerce does.
	// -------------------------------------------------------------------------

	/**
	 * Press Recalculate on the order screen: post the customer's address, as core's script does.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $items Items form fields, as the order screen posts them.
	 * @return WC_Order The order reloaded from the database.
	 */
	private function admin_recalculate( WC_Order $order, array $items = array() ) {
		$address = self::address();
		$post    = array(
			'order_id' => $order->get_id(),
			'country'  => $address['country'],
			'state'    => $address['state'],
			'postcode' => $address['postcode'],
			'city'     => $address['city'],
			'street'   => $address['address_1'],
			'items'    => http_build_query( $items ),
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
	 * Add a taxable -$10 fee to the order, saved, as a merchant adds a discount.
	 *
	 * @param WC_Order $order Order.
	 * @return int Fee item id.
	 */
	private function add_discount_fee( WC_Order $order ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Discount' );
		$fee->set_amount( '-10' );
		$fee->set_total( '-10' );
		$fee->set_tax_status( 'taxable' );
		$fee->set_tax_class( '' );
		$order->add_item( $fee );
		$order->save();
		$this->forget_created_in_request();

		return $fee->get_id();
	}

	/**
	 * @testdox Recalculate on a local pickup order asks TaxJar at the store, not at the customer's posted address.
	 */
	public function test_recalculate_local_pickup_order_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );

		$order = $this->admin_recalculate( $fixture['order'] );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assertSame( 'Boulder', $this->requests[0]['to_city'] );
		// 8%: A 0.80, B 1.60, shipping 0.80; 30 + 10 + 2.40 + 0.80.
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001 );
		$this->assertEqualsWithDelta( 1.60, $this->item_tax( $order, $fixture['b'] ), 0.001 );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate on a local pickup order taxes its products and a discount fee at the same store rate.
	 */
	public function test_recalculate_local_pickup_order_taxes_products_and_fee_at_store() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$fee_id  = $this->add_discount_fee( $fixture['order'] );

		$order = $this->admin_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		// WooCommerce taxes the fee at the store: -10 at 8%. The products are taxed there too.
		$this->assertEqualsWithDelta( -0.80, $this->item_tax( $order, $fee_id ), 0.001, 'fee' );
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
		$this->assertEqualsWithDelta( 1.60, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B' );
		// A 0.80 + B 1.60 - fee 0.80; shipping 0.80; 30 + 10 - 10 + 1.60 + 0.80.
		$this->assert_order_tax( $order, 1.60, 0.80, 32.40 );
	}

	/**
	 * @testdox Recalculate on a delivery order still asks TaxJar at the address the form posted.
	 */
	public function test_recalculate_delivery_order_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();

		$order = $this->admin_recalculate( $fixture['order'] );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assertSame( '1 Main St', $this->requests[0]['to_street'] );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate after changing the shipping method to local pickup in the form asks at the store.
	 */
	public function test_recalculate_with_method_changed_to_local_pickup_in_form_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order();
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method'       => array( $shipping_id => 'local_pickup' ),
				'shipping_method_title' => array( $shipping_id => 'Pickup' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertSame( 'local_pickup', current( $order->get_shipping_methods() )->get_method_id(), 'core saved the posted method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate with a slashed local pickup method posted asks at the store, as core unslashes the method again and saves local pickup.
	 */
	public function test_recalculate_with_slashed_local_pickup_posted_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order();
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		// A hand-built request: the items string carries local%5C_pickup, which parse_str() reads as local\_pickup.
		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method'       => array( $shipping_id => 'local\_pickup' ),
				'shipping_method_title' => array( $shipping_id => 'Pickup' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertSame( 'local_pickup', current( $order->get_shipping_methods() )->get_method_id(), 'core saved the unslashed method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate after changing a local pickup line to delivery in the form asks at the posted address.
	 */
	public function test_recalculate_with_method_changed_to_delivery_in_form_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method'       => array( $shipping_id => 'flat_rate' ),
				'shipping_method_title' => array( $shipping_id => 'Flat rate' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate with local pickup posted for a shipping line whose id the form did not post asks at the posted address, as core keeps the saved method.
	 */
	public function test_recalculate_with_pickup_posted_without_its_line_id_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order();
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];
		$saved       = $fixture['order']->get_item( $shipping_id )->get_method_id();

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method'       => array( $shipping_id => 'local_pickup' ),
				'shipping_method_title' => array( $shipping_id => 'Pickup' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertNotSame( 'local_pickup', $saved );
		$this->assertSame( $saved, $order->get_item( $shipping_id )->get_method_id(), 'core kept the saved method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate on a local pickup order with delivery posted for a shipping line whose id the form did not post asks at the store, as core keeps the saved method.
	 */
	public function test_recalculate_with_delivery_posted_without_its_line_id_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method'       => array( $shipping_id => 'flat_rate' ),
				'shipping_method_title' => array( $shipping_id => 'Flat rate' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertSame( 'local_pickup', $order->get_item( $shipping_id )->get_method_id(), 'core kept the saved method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate on a local pickup order whose shipping line id is posted without a method asks at the posted address, as core saves the line with no method.
	 */
	public function test_recalculate_with_line_id_posted_without_its_method_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method_title' => array( $shipping_id => 'Pickup' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertSame( '', $order->get_item( $shipping_id )->get_method_id(), 'core saved the line with no method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate on a local pickup order whose method is posted as an array asks at the posted address, as core saves the line with no method.
	 */
	public function test_recalculate_with_method_posted_as_array_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method'       => array( $shipping_id => array( 'local_pickup' ) ),
				'shipping_method_title' => array( $shipping_id => 'Pickup' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
			)
		);

		$this->assertSame( '', $order->get_item( $shipping_id )->get_method_id(), 'core saved the line with no method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate with local pickup posted under a line id with trailing text asks at the store, as core saves it on the line with that numeric id.
	 */
	public function test_recalculate_with_pickup_posted_under_suffixed_line_id_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order();
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];
		$posted_id   = $shipping_id . 'abc';

		$order = $this->admin_recalculate(
			$fixture['order'],
			array(
				'shipping_method_id'    => array( $posted_id ),
				'shipping_method'       => array( $posted_id => 'local_pickup' ),
				'shipping_method_title' => array( $posted_id => 'Pickup' ),
				'shipping_cost'         => array( $posted_id => '10' ),
			)
		);

		$this->assertSame( 'local_pickup', $order->get_item( $shipping_id )->get_method_id(), 'core saved the method on the numeric id' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox With base tax for local pickup turned off, Recalculate on a local pickup order asks at the posted address.
	 */
	public function test_recalculate_local_pickup_without_base_tax_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		add_filter( 'woocommerce_apply_base_tax_for_local_pickup', '__return_false' );

		try {
			$order = $this->admin_recalculate( $fixture['order'] );
		} finally {
			remove_filter( 'woocommerce_apply_base_tax_for_local_pickup', '__return_false' );
		}

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox A method added to woocommerce_local_pickup_methods is taxed at the store on Recalculate.
	 */
	public function test_recalculate_filtered_local_pickup_method_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'curbside_pickup' ) );
		$methods = static function ( $methods ) {
			$methods[] = 'curbside_pickup';
			return $methods;
		};
		add_filter( 'woocommerce_local_pickup_methods', $methods );

		try {
			$order = $this->admin_recalculate( $fixture['order'] );
		} finally {
			remove_filter( 'woocommerce_local_pickup_methods', $methods );
		}

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox With taxes based on the store address, Recalculate asks at the store, not at the posted billing address.
	 */
	public function test_recalculate_with_tax_based_on_store_asks_at_store() {
		$this->move_store_to_boulder();
		update_option( 'woocommerce_tax_based_on', 'base' );
		$fixture = $this->create_placed_order();

		$order = $this->admin_recalculate( $fixture['order'] );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate on a REST-created local pickup order gives the tax the REST API gave it.
	 */
	public function test_recalculate_local_pickup_order_matches_rest() {
		$this->move_store_to_boulder();
		$rest = $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'shipping_lines' => array(
					array(
						'method_id'    => 'local_pickup',
						'method_title' => 'Pickup',
						'total'        => '10.00',
					),
				),
			)
		);
		$this->forget_created_in_request();
		$by_item = array();
		foreach ( $rest->get_items( array( 'line_item', 'shipping' ) ) as $item_id => $item ) {
			$by_item[ $item_id ] = (float) $item->get_total_tax();
		}

		$order = $this->admin_recalculate( $rest );

		foreach ( $by_item as $item_id => $tax ) {
			$this->assertEqualsWithDelta( $tax, (float) $order->get_item( $item_id )->get_total_tax(), 0.001, 'item ' . $item_id );
		}
		$this->assertEqualsWithDelta( (float) $rest->get_cart_tax(), (float) $order->get_cart_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( (float) $rest->get_shipping_tax(), (float) $order->get_shipping_tax(), 0.001, 'shipping tax' );
		$this->assertEqualsWithDelta( (float) $rest->get_total(), (float) $order->get_total(), 0.001, 'order total' );
		// The REST answer itself, so the comparison is not two wrong answers agreeing.
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox Recalculate on a paid local pickup order keeps the tax it was charged.
	 */
	public function test_recalculate_paid_local_pickup_order_keeps_charged_tax() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order(
			array(
				'shipping_method' => 'local_pickup',
				'status'          => 'processing',
			)
		);
		$fixture['order']->set_date_paid( time() );
		$fixture['order']->save();

		$order = $this->admin_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
	}

	/**
	 * @testdox Recalculate on an order with a delivery line and a local pickup line asks at the store, as core taxes it there.
	 */
	public function test_recalculate_order_with_pickup_and_delivery_lines_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();
		$pickup  = new WC_Order_Item_Shipping();
		$pickup->set_method_title( 'Pickup' );
		$pickup->set_method_id( 'local_pickup' );
		$pickup->set_total( '10' );
		$fixture['order']->add_item( $pickup );
		$fixture['order']->set_shipping_total( '20' );
		$fixture['order']->save();
		$this->forget_created_in_request();

		$order = $this->admin_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		// 8%: A 0.80, B 1.60.
		$this->assertEqualsWithDelta( 2.40, (float) $order->get_cart_tax(), 0.001, 'cart tax' );
	}

	/**
	 * @testdox Saving the items of a local pickup order without Recalculate sends nothing to TaxJar, as nothing is taxed after it.
	 */
	public function test_saving_items_of_local_pickup_order_sends_no_request() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );

		// The order screen's Save button posts the items form and no address.
		$post       = array(
			'order_id' => $fixture['order']->get_id(),
			'items'    => '',
		);
		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$_POST      = wp_slash( $post );
		try {
			wc_save_order_items( $fixture['order']->get_id(), array() );
		} finally {
			$_POST = $saved_post;
		}

		$this->assertCount( 0, $this->requests );
	}

	/**
	 * Delete an order line on the order screen with unsaved form edits, as WC_AJAX::remove_order_item() does.
	 *
	 * Posts the customer's address, as core's script does, saves the posted items,
	 * deletes the line, then taxes the order at the posted address.
	 *
	 * @param int   $order_id Order id.
	 * @param int   $item_id  Id of the line to delete.
	 * @param array $items    Items form fields, as the order screen posts them.
	 * @return WC_Order The order reloaded from the database.
	 */
	private function admin_delete_item( $order_id, $item_id, array $items ) {
		$address = self::address();
		$post    = array(
			'action'         => 'woocommerce_remove_order_item',
			'order_id'       => $order_id,
			'order_item_ids' => (string) $item_id,
			'country'        => $address['country'],
			'state'          => $address['state'],
			'postcode'       => $address['postcode'],
			'city'           => $address['city'],
			'street'         => $address['address_1'],
			'items'          => http_build_query( $items ),
		);

		// WC_AJAX::remove_order_item(): save the posted items, delete the line, then tax at the posted address.
		$remove = static function () use ( $order_id, $item_id, $items, $post ) {
			wc_save_order_items( $order_id, $items );
			wc_delete_order_item( $item_id );
			$order = wc_get_order( $order_id );
			$order->calculate_taxes(
				array(
					'country'  => $post['country'],
					'state'    => $post['state'],
					'postcode' => $post['postcode'],
					'city'     => strtoupper( $post['city'] ),
				)
			);
			$order->calculate_totals( false );
		};
		// Core's own handler checks a nonce and ends the request; it is stood in for by $remove.
		$core_handler = array( 'WC_AJAX', 'remove_order_item' );
		$core_removed = remove_action( 'wp_ajax_woocommerce_remove_order_item', $core_handler );
		add_action( 'wp_ajax_woocommerce_remove_order_item', $remove, 1 );
		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$_POST      = wp_slash( $post );
		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			do_action( 'wp_ajax_woocommerce_remove_order_item' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's AJAX action, fired as admin-ajax.php fires it.
		} finally {
			$_POST = $saved_post;
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_action( 'wp_ajax_woocommerce_remove_order_item', $remove, 1 );
			if ( $core_removed ) {
				add_action( 'wp_ajax_woocommerce_remove_order_item', $core_handler );
			}
		}

		return wc_get_order( $order_id );
	}

	/**
	 * Items form fields for the order's one shipping line, unchanged, as the order screen posts them.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function shipping_form_fields( WC_Order $order ) {
		$shipping = current( $order->get_shipping_methods() );

		return array(
			'shipping_method_id'    => array( $shipping->get_id() ),
			'shipping_method'       => array( $shipping->get_id() => $shipping->get_method_id() ),
			'shipping_method_title' => array( $shipping->get_id() => $shipping->get_method_title() ),
			'shipping_cost'         => array( $shipping->get_id() => $shipping->get_total() ),
		);
	}

	/**
	 * @testdox Deleting the local pickup line with unsaved form edits asks at the posted address, where core taxes the order after the delete.
	 */
	public function test_deleting_pickup_line_with_unsaved_edits_asks_at_posted_address() {
		$this->move_store_to_boulder();
		$fixture     = $this->create_placed_order( array( 'shipping_method' => 'local_pickup' ) );
		$order_id    = $fixture['order']->get_id();
		$shipping_id = array_keys( $fixture['order']->get_shipping_methods() )[0];
		$items       = array(
			'shipping_method_id'    => array( $shipping_id ),
			'shipping_method'       => array( $shipping_id => 'local_pickup' ),
			'shipping_method_title' => array( $shipping_id => 'Pickup' ),
			'shipping_cost'         => array( $shipping_id => '10' ),
		);

		$order = $this->admin_delete_item( $order_id, $shipping_id, $items );

		$this->assertCount( 0, $order->get_shipping_methods(), 'core deleted the line' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'], 'asked at the customer' );
		// 6%: A 0.60, B 1.20; no shipping left.
		$this->assert_order_tax( $order, 1.80, 0.0, 31.80 );
	}

	/**
	 * Make the fixture's shipping line a Block checkout pickup at a location in Littleton, CO 80120.
	 *
	 * WooCommerce saves the chosen location's address on the line, and taxes the order there.
	 *
	 * @param WC_Order $order Fixture order.
	 */
	private function pick_up_in_littleton( WC_Order $order ) {
		$shipping = current( $order->get_shipping_methods() );
		$shipping->set_method_id( 'pickup_location' );
		$shipping->set_method_title( 'Pickup' );
		$shipping->update_meta_data(
			'_pickup_location_address',
			array(
				'address_1' => '5 Pickup Rd',
				'city'      => 'Littleton',
				'state'     => 'CO',
				'postcode'  => '80120',
				'country'   => 'US',
			)
		);
		$shipping->save();
	}

	/**
	 * @testdox Recalculate on a Block checkout pickup order asks at the pickup location, where WooCommerce taxes its fee.
	 */
	public function test_recalculate_block_pickup_order_asks_at_pickup_location() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();
		$this->pick_up_in_littleton( $fixture['order'] );
		$fee_id = $this->add_discount_fee( wc_get_order( $fixture['order']->get_id() ) );

		$order = $this->admin_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80120', $this->requests[0]['to_zip'], 'asked at the pickup location' );
		$this->assertSame( 'Littleton', $this->requests[0]['to_city'] );
		// 2.9%: A 0.29, B 0.58, fee -0.29, shipping 0.29; 30 + 10 - 10 + 0.58 + 0.29.
		$this->assertEqualsWithDelta( -0.29, $this->item_tax( $order, $fee_id ), 0.001, 'fee' );
		$this->assertEqualsWithDelta( 0.29, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
		$this->assertEqualsWithDelta( 0.58, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B' );
		$this->assert_order_tax( $order, 0.58, 0.29, 30.87 );
	}

	/**
	 * @testdox Recalculate on a Block checkout pickup order gives the tax the REST API gives the same order.
	 */
	public function test_recalculate_block_pickup_order_matches_rest() {
		$this->move_store_to_boulder();
		$rest = $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'shipping_lines' => array(
					array(
						'method_id'    => 'pickup_location',
						'method_title' => 'Pickup',
						'total'        => '10.00',
						'meta_data'    => array(
							array(
								'key'   => '_pickup_location_address',
								'value' => array(
									'address_1' => '5 Pickup Rd',
									'city'      => 'Littleton',
									'state'     => 'CO',
									'postcode'  => '80120',
									'country'   => 'US',
								),
							),
						),
					),
				),
			)
		);
		$this->forget_created_in_request();
		$by_item = array();
		foreach ( $rest->get_items( array( 'line_item', 'shipping' ) ) as $item_id => $item ) {
			$by_item[ $item_id ] = (float) $item->get_total_tax();
		}

		$order = $this->admin_recalculate( $rest );

		foreach ( $by_item as $item_id => $tax ) {
			$this->assertEqualsWithDelta( $tax, (float) $order->get_item( $item_id )->get_total_tax(), 0.001, 'item ' . $item_id );
		}
		$this->assertEqualsWithDelta( (float) $rest->get_total(), (float) $order->get_total(), 0.001, 'order total' );
		// The REST answer itself: 2.9% at the pickup location.
		$this->assert_order_tax( $order, 0.87, 0.29, 41.16 );
	}

	/**
	 * @testdox With taxes based on the store, deleting a Block checkout pickup line asks at the store, where core taxes the order after the delete.
	 */
	public function test_deleting_block_pickup_line_with_tax_based_on_store_asks_at_store() {
		$this->move_store_to_boulder();
		update_option( 'woocommerce_tax_based_on', 'base' );
		$fixture = $this->create_placed_order();
		$this->pick_up_in_littleton( $fixture['order'] );
		$order       = wc_get_order( $fixture['order']->get_id() );
		$shipping_id = array_keys( $order->get_shipping_methods() )[0];

		$order = $this->admin_delete_item( $order->get_id(), $shipping_id, self::shipping_form_fields( $order ) );

		$this->assertCount( 0, $order->get_shipping_methods(), 'core deleted the line' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		// 8%: A 0.80, B 1.60; no shipping left.
		$this->assert_order_tax( $order, 2.40, 0.0, 32.40 );
	}

	/**
	 * @testdox With taxes based on the store, Recalculate after changing a Block checkout pickup line to delivery in the form asks at the store, not at the old pickup location.
	 */
	public function test_recalculate_with_block_pickup_changed_to_delivery_in_form_asks_at_store() {
		$this->move_store_to_boulder();
		update_option( 'woocommerce_tax_based_on', 'base' );
		$fixture = $this->create_placed_order();
		$this->pick_up_in_littleton( $fixture['order'] );
		$fee_id      = $this->add_discount_fee( wc_get_order( $fixture['order']->get_id() ) );
		$order       = wc_get_order( $fixture['order']->get_id() );
		$shipping_id = array_keys( $order->get_shipping_methods() )[0];
		$items       = self::shipping_form_fields( $order );

		$items['shipping_method'][ $shipping_id ] = 'flat_rate';

		$order = $this->admin_recalculate( $order, $items );

		$this->assertSame( 'flat_rate', $order->get_item( $shipping_id )->get_method_id(), 'core saved the posted method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		// 8%: A 0.80, B 1.60, fee -0.80, shipping 0.80; 30 + 10 - 10 + 1.60 + 0.80.
		$this->assertEqualsWithDelta( -0.80, $this->item_tax( $order, $fee_id ), 0.001, 'fee' );
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
		$this->assertEqualsWithDelta( 1.60, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B' );
		$this->assert_order_tax( $order, 1.60, 0.80, 32.40 );
	}

	/**
	 * @testdox Deleting a product line after changing a Block checkout pickup line to delivery in the form, with a local pickup line left, asks at the store, where core taxes the fee.
	 */
	public function test_deleting_product_with_block_pickup_changed_to_delivery_in_form_asks_at_store() {
		$this->move_store_to_boulder();
		$fixture = $this->create_placed_order();
		$this->pick_up_in_littleton( $fixture['order'] );
		$order  = wc_get_order( $fixture['order']->get_id() );
		$pickup = new WC_Order_Item_Shipping();
		$pickup->set_method_title( 'Local pickup' );
		$pickup->set_method_id( 'local_pickup' );
		$pickup->set_total( '0' );
		$order->add_item( $pickup );
		$order->save();
		$fee_id    = $this->add_discount_fee( wc_get_order( $order->get_id() ) );
		$order     = wc_get_order( $order->get_id() );
		$block_id  = array_keys( $order->get_shipping_methods() )[0];
		$pickup_id = $pickup->get_id();
		$items     = array(
			'shipping_method_id'    => array( $block_id, $pickup_id ),
			'shipping_method'       => array(
				$block_id  => 'flat_rate',
				$pickup_id => 'local_pickup',
			),
			'shipping_method_title' => array(
				$block_id  => 'Pickup',
				$pickup_id => 'Local pickup',
			),
			'shipping_cost'         => array(
				$block_id  => '10',
				$pickup_id => '0',
			),
		);

		$order = $this->admin_delete_item( $order->get_id(), $fixture['a'], $items );

		$this->assertFalse( $order->get_item( $fixture['a'] ), 'core deleted the line' );
		$this->assertSame( 'flat_rate', $order->get_item( $block_id )->get_method_id(), 'core saved the posted method' );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'], 'asked at the store' );
		// 8%: B 1.60, fee -0.80, shipping 0.80; 20 - 10 + 10 + 0.80 + 0.80.
		$this->assertEqualsWithDelta( -0.80, $this->item_tax( $order, $fee_id ), 0.001, 'fee' );
		$this->assertEqualsWithDelta( 1.60, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B' );
		$this->assert_order_tax( $order, 0.80, 0.80, 21.60 );
	}

	/**
	 * @testdox A woocommerce_order_get_tax_location filter decides where the order is taxed, as in core.
	 */
	public function test_order_tax_location_filter_is_honoured() {
		$fixture  = $this->create_placed_order();
		$location = static function ( $location ) {
			return array_merge(
				$location,
				array(
					'postcode' => '80301',
					'city'     => 'Boulder',
				)
			);
		};
		add_filter( 'woocommerce_order_get_tax_location', $location );

		try {
			// Pinned to one place: a customer address change does not move it.
			$unchanged = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80203', 'Denver', '2 Other St' ) ) );
			$this->assertCount( 0, $this->requests, 'the filtered location did not move' );
			$this->assert_order_tax( $unchanged, 1.80, 0.60, 42.40 );

			// A new order is looked up at the filtered location, with no street.
			$order = $this->rest_create( array( 'shipping' => self::address() ) );
		} finally {
			remove_filter( 'woocommerce_order_get_tax_location', $location );
		}

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80301', $this->requests[0]['to_zip'] );
		$this->assertEmpty( $this->requests[0]['to_street'] ?? '' );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
	}

	/**
	 * @testdox A VAT-exempt order makes no request.
	 */
	public function test_vat_exempt_order_makes_no_request() {
		$fixture = $this->create_placed_order();
		add_filter( 'woocommerce_order_is_vat_exempt', '__return_true' );

		$this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 0, $this->requests );
	}

	// -------------------------------------------------------------------------
	// New orders ask TaxJar (WOOTAX-346).
	// -------------------------------------------------------------------------

	// -------------------------------------------------------------------------
	// Tax another plugin sets while WooCommerce calculates is kept.
	// -------------------------------------------------------------------------

	/**
	 * Product id the exemption snippet zeroes; see exempt_product_b().
	 *
	 * @var int
	 */
	private $exempt_product_id = 0;

	/**
	 * Stand-in for an exemption plugin: zero one product's tax as WooCommerce calculates it.
	 *
	 * @param WC_Order_Item $item The item WooCommerce just taxed.
	 */
	public function exempt_product_b( $item ) {
		if ( is_callable( array( $item, 'get_product_id' ) ) && $this->exempt_product_id === $item->get_product_id() ) {
			$item->set_taxes( false );
		}
	}

	/**
	 * Create a REST order of A ($10) and B ($20), with B exempted by another plugin.
	 *
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function rest_create_with_exempt_b() {
		$a                       = $this->create_product( '10' );
		$b                       = $this->create_product( '20' );
		$this->exempt_product_id = $b->get_id();
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'exempt_product_b' ), 20 );

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $a->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $b->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$ids = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$ids[ $item->get_product_id() === $b->get_id() ? 'b' : 'a' ] = $item_id;
		}

		return array_merge( array( 'order' => $order ), $ids );
	}

	/**
	 * @testdox A new REST order keeps the $0 tax another plugin gives an item while WooCommerce calculates.
	 */
	public function test_rest_created_order_keeps_tax_set_by_another_plugin() {
		$fixture = $this->rest_create_with_exempt_b();
		$order   = $fixture['order'];

		$this->assertCount( 1, $this->requests, 'TaxJar is still asked' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B stays exempt' );
		// 8%: A 0.80, shipping 0.80.
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['a'] ), 0.001 );
		$this->assert_order_tax( $order, 0.80, 0.80, 41.60 );
	}

	/**
	 * @testdox A quantity change keeps the $0 tax another plugin gives the changed item.
	 */
	public function test_quantity_change_keeps_tax_set_by_another_plugin() {
		$fixture        = $this->rest_create_with_exempt_b();
		$this->requests = array();
		$this->forget_created_in_request();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['b'],
						'quantity' => 2,
						'subtotal' => '40.00',
						'total'    => '40.00',
					),
				),
			)
		);

		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B stays exempt' );
		$this->assert_order_tax( $order, 0.80, 0.80, 61.60 );
	}

	/**
	 * @testdox After a lookup, the item hook runs once more for each item re-taxed from the answer.
	 */
	public function test_item_hook_runs_again_for_items_retaxed_from_a_lookup() {
		$fixture        = $this->rest_create_with_exempt_b();
		$this->requests = array();
		$this->forget_created_in_request();

		$runs = array();
		$spy  = static function ( $item ) use ( &$runs ) {
			$runs[] = $item->get_id();
		};
		add_action( 'woocommerce_order_item_after_calculate_taxes', $spy, 30 );

		try {
			$this->rest_update(
				$fixture['order']->get_id(),
				array(
					'line_items' => array(
						array(
							'id'       => $fixture['b'],
							'quantity' => 2,
							'subtotal' => '40.00',
							'total'    => '40.00',
						),
					),
				)
			);
		} finally {
			remove_action( 'woocommerce_order_item_after_calculate_taxes', $spy, 30 );
		}

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$counts = array_count_values( $runs );
		$this->assertSame( 2, $counts[ $fixture['a'] ], 'A was re-taxed from the answer: the hook ran again on that tax' );
		$this->assertSame( 2, $counts[ $fixture['b'] ], 'B was re-taxed: the hook ran again on that tax' );
	}

	/**
	 * @testdox A changed item re-taxed at the order's recorded rate, when TaxJar doesn't answer, goes through the other plugin's hook too.
	 */
	public function test_reapplied_rate_goes_through_other_plugin() {
		$fixture                 = $this->create_placed_order();
		$this->exempt_product_id = $fixture['order']->get_item( $fixture['b'] )->get_product_id();
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'exempt_product_b' ), 20 );
		// TaxJar doesn't answer, so the order's recorded rate is re-applied.
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['b'],
						'quantity' => 2,
						'subtotal' => '40.00',
						'total'    => '40.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['b'] ), 0.001, 'the plugin zeroed the re-applied tax' );
		// A keeps 0.60 at the recorded 6%; shipping 0.60.
		$this->assert_order_tax( $order, 0.60, 0.60, 61.20 );
	}

	/**
	 * @testdox A non-taxable item on a new REST order goes through the item hook again too.
	 */
	public function test_non_taxable_item_runs_item_hook_again() {
		$product = $this->create_product( '5' );
		$product->set_tax_status( 'none' );
		$product->save();

		$runs = array();
		$spy  = static function ( $item ) use ( &$runs, $product ) {
			if ( $product->get_id() === $item->get_product_id() ) {
				$runs[] = $item->get_id();
			}
		};
		add_action( 'woocommerce_order_item_after_calculate_taxes', $spy, 30 );

		try {
			$this->rest_create(
				array(
					'line_items' => array(
						array(
							'product_id' => $product->get_id(),
							'quantity'   => 1,
						),
					),
				)
			);
		} finally {
			remove_action( 'woocommerce_order_item_after_calculate_taxes', $spy, 30 );
		}

		$this->assertCount( 2, $runs, 'once from WooCommerce, once on the tax set here' );
	}

	/**
	 * @testdox Shipping tax another plugin sets while WooCommerce calculates is kept on a new REST order.
	 */
	public function test_rest_created_order_keeps_shipping_tax_set_by_another_plugin() {
		add_action(
			'woocommerce_order_item_shipping_after_calculate_taxes',
			static function ( $item ) {
				$item->set_taxes( false );
			}
		);

		$order = $this->rest_create();

		// 8%: A 0.80, B 1.60; shipping left untaxed by the other plugin.
		$this->assert_order_tax( $order, 2.40, 0.0, 42.40 );
	}

	/**
	 * @testdox An order created through the REST API is taxed by TaxJar, not by leftover rate rows.
	 */
	public function test_rest_created_order_is_taxed_by_taxjar() {
		$order = $this->rest_create();

		// 8%: 0.80 + 1.60, shipping 0.80.
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertCount( 1, $this->requests );
		$this->assertCount( 2, $this->requests[0]['line_items'], 'both items are sent' );
		$this->assertSame( array(), $this->tax_notes( $order ), 'a new order gets no tax note' );
	}

	/**
	 * @testdox An order created through the REST API for a state with a manual rate is charged that rate.
	 */
	public function test_rest_created_order_out_of_state_keeps_manual_rate() {
		$this->insert_manual_ohio_rate();

		$order = $this->rest_create(
			array(
				'billing'  => self::address( '43215', 'Columbus', '1 High St', 'OH' ),
				'shipping' => self::address( '43215', 'Columbus', '1 High St', 'OH' ),
			)
		);

		$this->assert_order_tax( $order, 2.10, 0.70, 42.80 );
		$this->assertCount( 0, $this->requests, 'no nexus, no request' );
		$this->assertSame( array(), $this->tax_notes( $order ), 'a new order gets no tax note' );
	}

	/**
	 * @testdox Each line is taxed at the rates TaxJar returned for it, even when two lines share a rate row.
	 */
	public function test_each_line_taxed_at_its_own_answer() {
		$this->state_threshold = true;

		$order = $this->rest_create(
			array(
				'billing'  => self::address(),
				'shipping' => self::address(),
			)
		);

		// A $10: 2.9% + 3.1% = 0.60. B $20: state exempt, 3.1% = 0.62. Shipping 6% = 0.60.
		// Both lines' state rate is stored in one row, which ends up holding one value.
		$items = array_values( $order->get_items() );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $items[0]->get_id() ), 0.001, 'A' );
		$this->assertEqualsWithDelta( 0.62, $this->item_tax( $order, $items[1]->get_id() ), 0.001, 'B' );
		$this->assert_order_tax( $order, 1.22, 0.60, 41.82 );
	}

	/**
	 * @testdox An order created in code gets its tax from TaxJar without a "tax changed" note.
	 */
	public function test_order_created_in_code_gets_no_note() {
		$order = wc_create_order();
		$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
		$order->save();
		$order->add_product( $this->create_product( '10' ), 1 );
		$order->calculate_totals();

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 1, $this->requests );
		$this->assert_order_tax( $order, 0.80, 0.0, 10.80 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox An in-person order with no customer address is taxed at the store address.
	 */
	public function test_created_order_without_address_uses_store_address() {
		$order = $this->rest_create(
			array(
				'billing'        => array( 'email' => 'walk-in@example.com' ),
				'shipping'       => array(),
				'shipping_lines' => array(),
			)
		);

		$this->assertCount( 1, $this->requests );
		$this->assertSame( '80202', $this->requests[0]['to_zip'] );
		$this->assertSame( '1 STORE ST', strtoupper( $this->requests[0]['to_street'] ) );
		// 6%: 0.60 + 1.20.
		$this->assert_order_tax( $order, 1.80, 0.0, 31.80 );
	}

	/**
	 * A new REST order with a reduced-rate product and a standard-class taxable fee.
	 *
	 * @return WC_Order
	 */
	private function rest_create_with_unmatched_fee() {
		$product = $this->create_product( '10' );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		return $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'line_items'     => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
				'fee_lines'      => array(
					array(
						'name'       => 'Custom amount',
						'total'      => '10.00',
						'tax_status' => 'taxable',
						'tax_class'  => '',
					),
				),
				'shipping_lines' => array(),
			)
		);
	}

	/**
	 * @testdox A taxable fee with no product in its tax class keeps the tax WooCommerce gave it.
	 */
	public function test_fee_without_matching_product_keeps_woocommerce_tax() {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '5.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		$order = $this->rest_create_with_unmatched_fee();

		$fees = $order->get_fees();
		$fee  = reset( $fees );
		// The product at TaxJar's 6%, the fee at the stored standard 5%, a rate TaxJar never returned.
		$this->assertEqualsWithDelta( 0.50, $this->item_tax( $order, $fee->get_id() ), 0.001, 'fee' );
		$this->assert_order_tax( $order, 1.10, 0.0, 21.10 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A taxable fee with no product in its tax class and no stored rate is noted as untaxed.
	 */
	public function test_untaxed_fee_without_matching_product_is_noted() {
		$order = $this->rest_create_with_unmatched_fee();

		$fees = $order->get_fees();
		$fee  = reset( $fees );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fee->get_id() ), 0.001, 'fee' );
		$this->assert_order_tax( $order, 0.60, 0.0, 20.60 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'No tax was added for Custom amount', $notes[0] );
		$this->assertStringContainsString( 'no product in its tax class has a tax rate from the tax service', $notes[0] );
		$this->assertStringNotContainsString( 'recorded tax rate', $notes[0], 'nothing here came from recorded rates' );
	}

	/**
	 * @testdox An address change that leaves a fee untaxed writes one note with the new tax and the untaxed fee.
	 */
	public function test_address_change_with_untaxed_fee_writes_one_note() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'  => self::address( '80301', 'Boulder' ),
				'fee_lines' => array(
					array(
						'name'       => 'Custom amount',
						'total'      => '10.00',
						'tax_status' => 'taxable',
						'tax_class'  => 'reduced-rate',
					),
				),
			)
		);

		$fees = $order->get_fees();
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, reset( $fees )->get_id() ), 0.001, 'no product in the fee\'s class was looked up' );
		// 8%: A 0.80, B 1.60, shipping 0.80; 30 + 10 + 10 + 2.40 + 0.80.
		$this->assert_order_tax( $order, 2.40, 0.80, 53.20 );

		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes, 'one note for one update' );
		$this->assertStringContainsString( '80301', $notes[0], 'the address' );
		$this->assertStringContainsString( '3.20', $notes[0], 'new tax' );
		$this->assertStringContainsString( 'No tax was added for Custom amount', $notes[0] );
		$this->assertStringContainsString( 'no product in its tax class has a tax rate from the tax service', $notes[0] );
	}

	/**
	 * @testdox A fee whose tax class has only a non-taxable product is noted as untaxed, though the product was looked up.
	 */
	public function test_untaxed_fee_with_non_taxable_product_in_its_class_is_noted() {
		$product = $this->create_product( '10' );
		$product->set_tax_class( 'reduced-rate' );
		$product->set_tax_status( 'none' );
		$product->save();

		$order = $this->rest_create(
			array(
				'billing'        => self::address(),
				'shipping'       => self::address(),
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( '10' )->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
				'fee_lines'      => array(
					array(
						'name'       => 'Custom amount',
						'total'      => '10.00',
						'tax_status' => 'taxable',
						'tax_class'  => 'reduced-rate',
					),
				),
				'shipping_lines' => array(),
			)
		);

		$this->assertSame( '99999', $this->requests[0]['line_items'][1]['product_tax_code'], 'the product was sent as exempt' );
		$fees = $order->get_fees();
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, reset( $fees )->get_id() ), 0.001, 'fee' );
		// 6% on the standard $10 product only.
		$this->assert_order_tax( $order, 0.60, 0.0, 30.60 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'No tax was added for Custom amount', $notes[0] );
		$this->assertStringContainsString( 'no product in its tax class has a tax rate from the tax service', $notes[0] );
		$this->assertStringNotContainsString( 'looked up', $notes[0], 'the product was looked up' );
	}

	/**
	 * @testdox If TaxJar does not answer for a new order, WooCommerce's own result stands and a note says so.
	 */
	public function test_failed_lookup_on_new_order_notes_it() {
		$this->taxjar_down = true;

		$order = $this->rest_create();

		// No rate rows exist, so WooCommerce finds no tax: what it did before the lookup.
		$this->assert_order_tax( $order, 0.0, 0.0, 40.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be calculated', $notes[0] );
		$this->assertStringContainsString( 'the sales tax service did not answer', $notes[0] );
	}

	/**
	 * An order that can't be edited and was charged no tax: A ($10), B ($20) and $10
	 * shipping in Denver, $40 in all, processing. The rate table has a 6% Colorado row,
	 * as TaxJar writes from other orders, so WooCommerce's own calculation would add tax.
	 *
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function create_untaxed_placed_order() {
		WC_Tax::_insert_tax_rate(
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
		$order->add_item( $shipping );

		$order->set_shipping_total( '10' );
		$order->set_total( 40 );
		$order->set_status( 'processing' );
		$order->save();
		$this->forget_created_in_request();

		$this->assert_order_tax( wc_get_order( $order->get_id() ), 0.0, 0.0, 40.00 );

		return array(
			'order' => $order,
			'a'     => $a_id,
			'b'     => $b_id,
		);
	}

	/**
	 * @testdox On an untaxed paid order, a tax class and address change keeps no tax without a lookup, with one address note.
	 */
	public function test_address_and_class_change_keeps_no_tax_on_untaxed_locked_order() {
		$fixture           = $this->create_untaxed_placed_order();
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'        => $fixture['a'],
						'tax_class' => 'reduced-rate',
					),
				),
			)
		);

		// A paid order is not looked up. Without the guard, the CO row gives B $1.20 and shipping $0.60.
		$this->assertCount( 0, $this->requests );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['a'] )->get_tax_class() );
		$this->assert_order_tax( $order, 0.0, 0.0, 40.00 );
		$this->assertCount( 0, $order->get_taxes() );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( "This order's shipping address changed after its tax was charged.", $notes[0] );
		$this->assertStringContainsString( 'tax class changed from Standard to Reduced rate.', $notes[0] );
		$this->assertStringContainsString( 'The tax for the new address was not calculated.', $notes[0] );
	}

	/**
	 * @testdox On an untaxed paid order, a line added is left untaxed like the rest, without a lookup.
	 */
	public function test_added_line_stays_untaxed_on_untaxed_locked_order() {
		$fixture           = $this->create_untaxed_placed_order();
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '5' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		// A paid order is not looked up. Without the guard, the CO row gives 6% of $35 and of $10 shipping.
		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 0.0, 0.0, 45.00 );
		foreach ( $order->get_items() as $item_id => $item ) {
			$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $item_id ), 0.001, $item->get_name() );
		}
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'This order changed after its tax was charged.', $notes[0] );
		$this->assertStringContainsString( 'added.', $notes[0] );
	}

	/**
	 * @testdox An order created as paid in this request, whose lookup fails, gets WooCommerce's own result, as before.
	 */
	public function test_failed_lookup_on_new_paid_order_keeps_woocommerce_result() {
		$this->create_untaxed_placed_order();
		$this->taxjar_down = true;

		$order = wc_create_order( array( 'status' => 'processing' ) );
		$order->set_address( self::address( '80301', 'Boulder' ), 'billing' );
		$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
		$order->add_product( $this->create_product( '10' ), 1 );
		$order->add_product( $this->create_product( '20' ), 1 );
		$order->calculate_totals();

		// The CO row: 6% of $30. It charged nothing before, so there is no "no tax" to keep.
		$this->assertCount( 1, $this->requests );
		$this->assert_order_tax( wc_get_order( $order->get_id() ), 1.80, 0.0, 31.80 );
	}

	/**
	 * The tax hooks fire from WC_Abstract_Order, so a refund can reach them. A refund has
	 * no is_editable(), address or get_address(), so the hooks must leave it alone.
	 * WooCommerce's own calculate_taxes() can't run on a refund (it reads the refund's
	 * address), so the hook is fired directly, with and without AJAX.
	 *
	 * @testdox The tax hooks leave a refund alone instead of failing on it.
	 */
	public function test_tax_hooks_leave_refund_alone() {
		$fixture = $this->create_placed_order();
		$refund  = wc_create_refund(
			array(
				'order_id' => $fixture['order']->get_id(),
				'amount'   => 5,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );

		do_action( 'woocommerce_order_before_calculate_taxes', array(), $refund );

		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			do_action( 'woocommerce_order_before_calculate_taxes', array(), $refund );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		// The restore half, which WooCommerce fires from calculate_totals().
		do_action( 'woocommerce_order_after_calculate_totals', true, $refund );

		$this->assertEqualsWithDelta( -5.0, (float) wc_get_order( $refund->get_id() )->get_total(), 0.001 );
		$this->assertSame( array(), $this->tax_notes( $fixture['order'] ) );
	}

	/**
	 * @testdox A tax calculation that isn't preserved drops the snapshot an admin save took for a paid order.
	 */
	public function test_rejected_calculation_drops_pre_save_snapshot() {
		$fixture  = $this->create_placed_order( array( 'status' => 'processing' ) );
		$order_id = $fixture['order']->get_id();
		$property = new ReflectionProperty( $this->integration, 'pre_save_tax_snapshots' );
		$property->setAccessible( true );

		$this->integration->calculate_backend_totals( $order_id );
		$this->assertArrayHasKey( $order_id, $property->getValue( $this->integration ), 'the admin save took a snapshot' );

		// A VAT-exempt order isn't preserved.
		add_filter( 'woocommerce_order_is_vat_exempt', '__return_true' );
		wc_get_order( $order_id )->calculate_taxes();

		$this->assertArrayNotHasKey( $order_id, $property->getValue( $this->integration ) );
	}

	/**
	 * @testdox A Store API checkout draft is not locked: WooCommerce's own tax stands when nothing is looked up.
	 */
	public function test_store_api_checkout_draft_keeps_woocommerce_tax() {
		WC_Tax::_insert_tax_rate(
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

		// The draft as the Store API created it in an earlier request: an address, no tax lines yet.
		$order = wc_create_order( array( 'status' => 'checkout-draft' ) );
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );
		$order->add_product( $this->create_product( '100' ), 1 );
		$order->set_total( 100 );
		$order->save();
		$this->forget_created_in_request();
		$this->assertFalse( $order->is_editable(), 'WooCommerce does not count a checkout draft as editable' );

		// The Store API syncs the draft from the cart; with no TaxJar answer, WooCommerce's rates apply.
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
		try {
			$order = wc_get_order( $order->get_id() );
			$order->calculate_totals( true );
		} finally {
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
		}

		// Treating the draft as locked would keep it at the no tax it started with: $100, not $106.
		$this->assert_order_tax( wc_get_order( $order->get_id() ), 6.00, 0.0, 106.00 );
		$this->assertCount( 0, $this->requests );
	}

	/**
	 * @testdox Adding items to an untaxed draft order asks TaxJar.
	 */
	public function test_items_added_to_untaxed_order_ask_taxjar() {
		$order = wc_create_order();
		$order->set_address( self::address( '80301', 'Boulder' ), 'shipping' );
		$order->save();
		$this->assertCount( 0, $this->requests );

		// The draft was created in an earlier request; only the new item may trigger the lookup.
		$this->forget_created_in_request();

		$order = wc_get_order( $order->get_id() );
		$order->add_product( $this->create_product( '10' ), 1 );
		$order->calculate_totals();

		$this->assertCount( 1, $this->requests );
		$this->assert_order_tax( wc_get_order( $order->get_id() ), 0.80, 0.0, 10.80 );
	}

	/**
	 * Run a callback without a WooCommerce session, as REST, cron and WP-CLI requests do.
	 *
	 * @param callable $callback Callback.
	 * @return mixed The callback's return value.
	 */
	private function without_wc_session( callable $callback ) {
		$session      = WC()->session;
		WC()->session = null;

		try {
			return $callback();
		} finally {
			WC()->session = $session;
		}
	}

	/**
	 * Replace the integration's logger with a mock that expects the error to be logged.
	 *
	 * @param string $contains Text the logged error must contain.
	 */
	private function expect_logged_error( $contains ) {
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->atLeastOnce() )->method( 'error' )->with( $this->stringContains( $contains ) );
		$this->integration->logger = $logger;
	}

	/**
	 * @testdox A REST edit whose ZIP is not in the state keeps the tax, notes it and logs the error, without a session.
	 */
	public function test_zip_not_in_state_without_session_keeps_tax() {
		$fixture                = $this->create_placed_order();
		$this->zip_not_in_state = true;
		$this->expect_logged_error( 'is not used within to_state' );

		$order = $this->without_wc_session(
			function () use ( $fixture ) {
				return $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '43215', 'Boulder' ) ) );
			}
		);

		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 1, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'did not accept the address', $notes[0] );
	}

	/**
	 * @testdox A REST order created with a malformed ZIP is saved with a note and the error is logged, without a session.
	 */
	public function test_malformed_zip_on_create_without_session_does_not_fatal() {
		$this->expect_logged_error( 'zip code has incorrect format' );

		$order = $this->without_wc_session(
			function () {
				return $this->rest_create(
					array(
						'billing'  => self::address( '8030A', 'Boulder' ),
						'shipping' => self::address( '8030A', 'Boulder' ),
					)
				);
			}
		);

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertCount( 0, $this->requests, 'A malformed ZIP is rejected before any request is sent.' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'has a state or ZIP code that is not valid', $notes[0] );
	}

	/**
	 * @testdox The store notifier reports no notice and adds none when there is no session.
	 */
	public function test_notifier_without_session_does_not_fatal() {
		$notifier = new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false );

		$has_notice = $this->without_wc_session(
			function () use ( $notifier ) {
				$notifier->error( 'ZIP/Postal code does not match the selected state.', array(), 'taxjar' );

				return $notifier->has_notice( 'ZIP/Postal code does not match the selected state.', 'error', array(), 'taxjar' );
			}
		);

		$this->assertFalse( $has_notice );
	}

	// -------------------------------------------------------------------------
	// The note names the address when no request could be sent.
	// -------------------------------------------------------------------------

	/**
	 * New orders whose address cannot be sent to TaxJar.
	 *
	 * @return array[]
	 */
	public function incomplete_address_provider() {
		return array(
			'shipping country and state, no ZIP' => array(
				array(
					'billing'  => array(),
					'shipping' => array(
						'country' => 'US',
						'state'   => 'CO',
					),
				),
			),
			'shipping country only'              => array(
				array(
					'billing'  => array(),
					'shipping' => array( 'country' => 'US' ),
				),
			),
			'billing country and state only'     => array(
				array(
					'billing'  => array(
						'country' => 'US',
						'state'   => 'CO',
					),
					'shipping' => array(),
				),
			),
		);
	}

	/**
	 * @testdox A new order with an incomplete address is not sent to TaxJar, and the note says the address is incomplete.
	 * @dataProvider incomplete_address_provider
	 *
	 * @param array $addresses Billing and shipping for the new order.
	 */
	public function test_incomplete_address_on_create_is_noted_as_address( array $addresses ) {
		$order = $this->rest_create( $addresses );

		$this->assertCount( 0, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'because its address is incomplete', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
	}

	/**
	 * @testdox Moving an order to a malformed ZIP keeps its tax, sends nothing, and the note blames the ZIP code.
	 */
	public function test_malformed_zip_on_update_is_noted_as_address() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '8030A', 'Boulder' ) ) );

		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 0, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'has a state or ZIP code that is not valid', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
	}

	/**
	 * @testdox A ZIP code that is sent to TaxJar is not blamed when TaxJar does not answer.
	 */
	public function test_sent_zip_is_not_blamed_for_failed_request() {
		$fixture           = $this->create_placed_order();
		$this->taxjar_down = true;

		// Four digits: not a valid US ZIP, but only 5- and 10-character ones are checked before sending.
		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '8030', 'Boulder' ) ) );

		$this->assertCount( 1, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
	}

	// -------------------------------------------------------------------------
	// The note names the store address when that is what stopped the request.
	// -------------------------------------------------------------------------

	/**
	 * Store addresses that cannot be sent to TaxJar.
	 *
	 * @return array[]
	 */
	public function bad_store_address_provider() {
		return array(
			'US store with a malformed ZIP' => array( 'US:CO', '4985A' ),
			'store without a country'       => array( '', '80202' ),
		);
	}

	/**
	 * @testdox Moving an order when the store address cannot be sent keeps its tax, and the note points at the store address.
	 * @dataProvider bad_store_address_provider
	 *
	 * @param string $country  Store country and state option.
	 * @param string $postcode Store postcode.
	 */
	public function test_bad_store_address_on_update_is_noted_as_store_address( $country, $postcode ) {
		$fixture = $this->create_placed_order();
		update_option( 'woocommerce_default_country', $country );
		update_option( 'woocommerce_store_postcode', $postcode );

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 0, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the store address has no country or has a ZIP code that is not valid', $notes[0] );
		$this->assertStringContainsString( 'WooCommerce > Settings > General', $notes[0] );
		$this->assertStringContainsString( 'was kept', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
		$this->assertStringNotContainsString( 'order\'s address', $notes[0] );
	}

	/**
	 * @testdox A new order when the store address cannot be sent gets a note that points at the store address.
	 */
	public function test_bad_store_address_on_create_is_noted_as_store_address() {
		update_option( 'woocommerce_store_postcode', '4985A' );

		$order = $this->rest_create();

		$this->assertCount( 0, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be calculated', $notes[0] );
		$this->assertStringContainsString( 'the store address has no country or has a ZIP code that is not valid', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
	}

	/**
	 * @testdox When the store address cannot be sent and the amounts changed too, the note says the recorded rates were used.
	 */
	public function test_bad_store_address_with_amount_change_says_recorded_rates_were_used() {
		$fixture = $this->create_placed_order();
		update_option( 'woocommerce_store_postcode', '4985A' );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes, 'one note for one update' );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'the store address has no country', $notes[0] );
		$this->assertStringContainsString( 'already saved on the order were used instead', $notes[0] );
		$this->assertStringContainsString( '3.00', $notes[0], 'new tax: 2.40 + 0.60' );
		$this->assertStringNotContainsString( 'when the order was placed', $notes[0] );
		$this->assertStringNotContainsString( 'was kept', $notes[0] );
	}

	/**
	 * @testdox A store outside the US is not blamed for its ZIP code when TaxJar does not answer.
	 */
	public function test_non_us_store_is_not_blamed_for_failed_request() {
		$fixture = $this->create_placed_order();
		update_option( 'woocommerce_default_country', 'CA:ON' );
		update_option( 'woocommerce_store_postcode', 'M5V 3L9' );
		$this->taxjar_down = true;

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder' ) ) );

		$this->assertCount( 1, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
	}

	// -------------------------------------------------------------------------
	// The REST API takes a state name as well as a code.
	// -------------------------------------------------------------------------

	/**
	 * State names the REST API accepts for Colorado.
	 *
	 * @return array[]
	 */
	public function state_name_provider() {
		return array(
			'as WooCommerce lists it' => array( 'Colorado' ),
			'in lower case'           => array( 'colorado' ),
		);
	}

	/**
	 * US states TaxJar cannot be asked about.
	 *
	 * @return array[]
	 */
	public function unusable_state_provider() {
		return array(
			'empty'   => array( '' ),
			'unknown' => array( 'Narnia' ),
		);
	}

	/**
	 * @testdox Moving an order to an address with a state name asks TaxJar with the state's code and keeps the name on the order.
	 * @dataProvider state_name_provider
	 *
	 * @param string $state State as the client sent it.
	 */
	public function test_state_name_on_update_is_looked_up_as_its_code( $state ) {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder', '1 Main St', $state ) ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'CO', $this->requests[0]['to_state'] );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertSame( $state, $order->get_shipping_state(), 'the saved address is left as sent' );

		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'CO, 80301', $notes[0], 'the note names the state that was asked about' );
	}

	/**
	 * @testdox A new order with a state name is taxed by TaxJar at the state's code.
	 * @dataProvider state_name_provider
	 *
	 * @param string $state State as the client sent it.
	 */
	public function test_state_name_on_create_is_looked_up_as_its_code( $state ) {
		$order = $this->rest_create(
			array(
				'billing'  => self::address( '80301', 'Boulder', '1 Main St', $state ),
				'shipping' => self::address( '80301', 'Boulder', '1 Main St', $state ),
			)
		);

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'CO', $this->requests[0]['to_state'] );
		$this->assert_order_tax( $order, 2.40, 0.80, 43.20 );
		$this->assertSame( $state, $order->get_shipping_state(), 'the saved address is left as sent' );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Moving an order to a US address with an empty or unknown state keeps its tax, sends nothing, and the note blames the address.
	 * @dataProvider unusable_state_provider
	 *
	 * @param string $state State as the client sent it.
	 */
	public function test_unusable_state_on_update_keeps_tax( $state ) {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update( $fixture['order']->get_id(), array( 'shipping' => self::address( '80301', 'Boulder', '1 Main St', $state ) ) );

		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertCount( 0, $this->requests );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be updated', $notes[0] );
		$this->assertStringContainsString( 'state or ZIP code that is not valid', $notes[0] );
		$this->assertStringContainsString( 'was kept', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
	}

	/**
	 * @testdox A new US order with an empty or unknown state is not sent to TaxJar, and the note blames the address.
	 * @dataProvider unusable_state_provider
	 *
	 * @param string $state State as the client sent it.
	 */
	public function test_unusable_state_on_create_is_noted_as_address( $state ) {
		$order = $this->rest_create(
			array(
				'billing'  => self::address( '80301', 'Boulder', '1 Main St', $state ),
				'shipping' => self::address( '80301', 'Boulder', '1 Main St', $state ),
			)
		);

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 0.0, 0.0, 40.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'could not be calculated', $notes[0] );
		$this->assertStringContainsString( 'state or ZIP code that is not valid', $notes[0] );
		$this->assertStringNotContainsString( 'tax service', $notes[0] );
	}

	// -------------------------------------------------------------------------
	// Items TaxJar does not tax get no tax line
	// -------------------------------------------------------------------------

	/**
	 * A REST order TaxJar taxed none of, with A ($10), B ($20) and $10 shipping.
	 *
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function rest_create_untaxed() {
		$this->taxes_nothing = true;
		$order               = $this->rest_create();
		$this->taxes_nothing = false;

		$ids = array_keys( $order->get_items() );
		$this->forget_created_in_request();

		return array(
			'order' => $order,
			'a'     => $ids[0],
			'b'     => $ids[1],
		);
	}

	/**
	 * @testdox A new REST order TaxJar taxed none of has no tax lines, and records that no tax was charged.
	 */
	public function test_rest_created_order_taxjar_taxed_none_of_has_no_tax_lines() {
		$order = $this->rest_create_untaxed()['order'];

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 40.00 );
		$this->assertSame( array(), $order->get_taxes(), 'Tax lines' );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'No tax charged' );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox An amount change on an order TaxJar taxed none of, not locked yet, asks TaxJar again, and the order stays at no tax while TaxJar still taxes none of it.
	 */
	public function test_edit_of_an_order_taxjar_taxed_none_of_asks_taxjar_again() {
		$fixture        = $this->rest_create_untaxed();
		$this->requests = array();

		// A merchant's Colorado row, so WooCommerce's own calculation would add tax.
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 3,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		$this->taxes_nothing = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['b'],
						'subtotal' => '300.00',
						'total'    => '300.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		// TaxJar still taxes none of it.
		$this->assert_order_tax( $order, 0.0, 0.0, 320.00 );
		$this->assertSame( array(), $order->get_taxes(), 'Tax lines' );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Still no tax charged' );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Without the record, the same edit asks TaxJar, as for a new order.
	 */
	public function test_edit_of_an_untaxed_order_without_the_record_is_looked_up() {
		$fixture = $this->rest_create_untaxed();
		$fixture['order']->delete_meta_data( '_wc_connect_taxjar_no_tax_charged' );
		$fixture['order']->save();
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['b'],
						'subtotal' => '300.00',
						'total'    => '300.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8%: A 0.80, B 24.00, shipping 0.80.
		$this->assert_order_tax( $order, 24.80, 0.80, 345.60 );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
	}

	/**
	 * @testdox An address change on an order TaxJar taxed none of asks TaxJar again, and the record goes once the order has tax.
	 */
	public function test_address_change_of_an_order_taxjar_taxed_none_of_is_looked_up() {
		$fixture        = $this->rest_create_untaxed();
		$this->requests = array();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array( 'shipping' => self::address( '80202', 'Denver' ) )
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked for the new address' );
		// Denver 6%: A 0.60, B 1.20, shipping 0.60.
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
	}

	/**
	 * @testdox A REST order whose second line TaxJar does not tax at the state rate gives that line no state tax.
	 */
	public function test_rest_line_taxjar_does_not_tax_at_a_rate_gets_no_tax_under_it() {
		$this->state_threshold = true;
		$order                 = $this->rest_create();

		$ids   = array_keys( $order->get_items() );
		$rates = array();
		foreach ( $order->get_taxes() as $tax ) {
			$rates[ $tax->get_rate_id() ] = $tax->get_label();
		}
		$state = array_search( 'State Tax', $rates, true );
		$this->assertNotFalse( $state, 'The order has a state tax line: ' . wp_json_encode( $rates ) );

		$a_taxes = $order->get_item( $ids[0] )->get_taxes()['total'];
		$b_taxes = $order->get_item( $ids[1] )->get_taxes()['total'];
		$this->assertArrayHasKey( $state, $a_taxes, 'A ($10) pays state tax' );
		$this->assertArrayNotHasKey( $state, $b_taxes, 'B ($20) has no state tax' );
		$this->assertCount( 1, $b_taxes, 'B pays city tax only' );
	}

	/**
	 * @testdox A fee on a REST order TaxJar taxed none of gets no tax, and no note says it was left untaxed.
	 */
	public function test_fee_on_a_rest_order_taxjar_taxed_none_of_gets_no_tax() {
		WC_Tax::_insert_tax_rate(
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

		$this->taxes_nothing = true;
		$order               = $this->rest_create(
			array(
				'fee_lines' => array(
					array(
						'name'       => 'Gift wrap',
						'total'      => '5.00',
						'tax_status' => 'taxable',
					),
				),
			)
		);

		$this->assert_order_tax( $order, 0.0, 0.0, 45.00 );
		$this->assertSame( array(), $order->get_taxes(), 'Tax lines' );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A fee on a REST order whose first line is discounted to $0 is taxed at the rates TaxJar answered for that line, as before.
	 */
	public function test_fee_beside_a_first_line_discounted_to_zero_keeps_its_tax() {
		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '20' )->get_id(),
						'quantity'   => 1,
						'subtotal'   => '20.00',
						'total'      => '0.00',
					),
					array(
						'product_id' => $this->create_product( '10' )->get_id(),
						'quantity'   => 1,
					),
				),
				'fee_lines'  => array(
					array(
						'name'       => 'Gift wrap',
						'total'      => '5.00',
						'tax_status' => 'taxable',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$fee = array_values( $order->get_fees() )[0];
		$this->assertSame( array(), $order->get_item( $ids[0] )->get_taxes()['total'], 'The line discounted to $0' );
		$this->assertEqualsWithDelta( 0.40, array_sum( array_map( 'floatval', $fee->get_taxes()['total'] ) ), 0.001, 'The fee, at 8%' );
		// Boulder 8% on the $10 line and the $5 fee, rounded per rate (state 0.435, city
		// 0.765); shipping 0.80.
		$this->assert_order_tax( $order, 1.21, 0.80, 27.01 );
	}

	/**
	 * @testdox A REST line discounted to $0 gets no tax: TaxJar answers it at the full rate with nothing taxable.
	 */
	public function test_rest_line_discounted_to_zero_gets_no_tax() {
		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '10' )->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $this->create_product( '20' )->get_id(),
						'quantity'   => 1,
						'subtotal'   => '20.00',
						'total'      => '0.00',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->assertCount( 2, $order->get_item( $ids[0] )->get_taxes()['total'], 'The $10 line pays state and city tax' );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The line discounted to $0' );
		// Boulder 8%: $10 0.80, shipping 0.80.
		$this->assert_order_tax( $order, 0.80, 0.80, 21.60 );
	}

	/**
	 * @testdox A REST order whose only line is $0, with no shipping, has no tax lines: TaxJar has nothing to be asked about, and the line's tax is $0 at any rate.
	 */
	public function test_rest_order_of_only_a_zero_line_gets_no_tax_lines() {
		// An earlier Boulder order wrote the rate rows WooCommerce would tax the line from.
		$this->rest_create();
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_create(
			array(
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
						'subtotal'   => '0.00',
						'total'      => '0.00',
					),
				),
				'shipping_lines' => array(),
			)
		);

		$line_id = array_keys( $order->get_items() )[0];
		$this->assertCount( 0, $this->requests, 'Nothing to ask TaxJar about' );
		$this->assertSame( array(), $order->get_item( $line_id )->get_taxes()['total'], 'The $0 line' );
		$this->assertSame( array(), $order->get_taxes(), 'Tax lines' );
		$this->assert_order_tax( $order, 0.0, 0.0, 0.0 );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar did not answer for it' );
		$this->forget_created_in_request();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $line_id,
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'Priced later, it is asked about' );
		// Boulder 8% on $100.
		$this->assert_order_tax( $order, 8.00, 0.0, 108.00 );
	}

	/**
	 * A REST order of two items TaxJar does not tax (Zero rate, sent as exempt), $10 and
	 * $20, with no shipping: TaxJar taxed none of it.
	 *
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function rest_create_exempt_without_shipping() {
		$a = $this->create_product( '10' );
		$b = $this->create_product( '20' );
		foreach ( array( $a, $b ) as $product ) {
			$product->set_tax_class( 'zero-rate' );
			$product->save();
		}

		$order = $this->rest_create(
			array(
				'line_items'     => array(
					array(
						'product_id' => $a->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $b->get_id(),
						'quantity'   => 1,
					),
				),
				'shipping_lines' => array(),
			)
		);
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar taxed none of it' );

		$ids = array_keys( $order->get_items() );
		$this->forget_created_in_request();
		$this->requests = array();

		return array(
			'order' => $order,
			'a'     => $ids[0],
			'b'     => $ids[1],
		);
	}

	/**
	 * @testdox A taxable item added to an order TaxJar taxed none of asks TaxJar, as on an order with no tax yet.
	 */
	public function test_taxable_item_added_to_an_order_taxjar_taxed_none_of_is_looked_up() {
		$fixture = $this->rest_create_exempt_without_shipping();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on the $100 item; the Zero rate items stay untaxed.
		$this->assert_order_tax( $order, 8.00, 0.0, 138.00 );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
	}

	/**
	 * @testdox An item moved to a taxed class on an order TaxJar taxed none of asks TaxJar.
	 */
	public function test_item_reclassed_on_an_order_taxjar_taxed_none_of_is_looked_up() {
		$fixture = $this->rest_create_exempt_without_shipping();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'        => $fixture['b'],
						'tax_class' => '',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on B ($20); A stays in Zero rate.
		$this->assert_order_tax( $order, 1.60, 0.0, 31.60 );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
	}

	/**
	 * @testdox A line TaxJar answered at $0, set back to $100, asks TaxJar: its $0 answer said nothing about its tax.
	 */
	public function test_line_answered_at_zero_and_set_back_is_looked_up() {
		// As at a checkout with a 100% coupon: TaxJar answers the line at $0.
		$order = $this->rest_create(
			array(
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
						'subtotal'   => '100.00',
						'total'      => '0.00',
					),
				),
				'shipping_lines' => array(),
			)
		);

		$line_id = array_keys( $order->get_items() )[0];
		$this->assert_order_tax( $order, 0.0, 0.0, 0.0 );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar taxed none of it' );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $line_id,
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on $100.
		$this->assert_order_tax( $order, 8.00, 0.0, 108.00 );
	}

	/**
	 * @testdox When TaxJar does not answer for a line answered at $0 beside a taxed line and set back to $100, the line is taxed at the rates of the taxed line, and the note says so.
	 */
	public function test_failed_lookup_for_a_line_beside_a_taxed_line_and_set_back_takes_its_class_rates() {
		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
					// As at a checkout with a 100% coupon on this line: TaxJar answers it at $0.
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
						'subtotal'   => '100.00',
						'total'      => '0.00',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The $0 line has no tax' );
		// Boulder 8%: $100 8.00, $10 shipping 0.80.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$this->forget_created_in_request();
		$this->requests    = array();
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $ids[1],
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// 8% of each $100 line, and of $10 shipping.
		$this->assert_order_tax( $order, 16.00, 0.80, 226.80 );
		$this->assertEqualsWithDelta( 8.00, $this->item_tax( $order, $ids[1] ), 0.001, 'The line set back' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
		$this->assertStringContainsString( 'Tax updated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox A line discounted to $0 beside a line of $other in its tax class, set back to $amount, asks TaxJar: the other line's rates are not its rates.
	 *
	 * TaxJar exempts lines of $20 or more from the state rate here, as New York exempts
	 * clothing under $110 from its state rate. Each line's rates depend on its own
	 * amount, so the other line's rates say nothing about the line set back.
	 *
	 * @testWith ["100", "10", 5.10, 0.80, 2]
	 *           ["10", "100", 0.80, 5.10, 1]
	 *
	 * @param string $other      Price of the other line.
	 * @param string $amount     Amount the $0 line is set back to.
	 * @param float  $other_tax  Tax on the other line: 8% under $20, the 5.1% city rate from $20.
	 * @param float  $line_tax   Tax on the line set back, by the same rule.
	 * @param int    $line_rates Number of rates the line set back is taxed at.
	 */
	public function test_line_discounted_to_zero_beside_a_line_with_other_rates_and_set_back_is_looked_up( $other, $amount, $other_tax, $line_tax, $line_rates ) {
		$this->state_threshold = true;

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( $other )->get_id(),
						'quantity'   => 1,
					),
					// As at a checkout with a 100% coupon on this line: TaxJar answers it at $0.
					array(
						'product_id' => $this->create_product( $amount )->get_id(),
						'quantity'   => 1,
						'subtotal'   => $amount,
						'total'      => '0.00',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The $0 line has no tax' );
		$this->assertEqualsWithDelta( $other_tax, $this->item_tax( $order, $ids[0] ), 0.001, 'The other line' );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $ids[1],
						'subtotal' => $amount,
						'total'    => $amount,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertEqualsWithDelta( $line_tax, $this->item_tax( $order, $ids[1] ), 0.001, 'The line set back' );
		$this->assertCount( $line_rates, array_filter( $order->get_item( $ids[1] )->get_taxes()['total'] ), 'The rates of the line set back' );
		$this->assertEqualsWithDelta( $other_tax, $this->item_tax( $order, $ids[0] ), 0.001, 'The other line' );
		// Boulder: the two lines as above, and $10 shipping at 8%.
		$this->assert_order_tax( $order, 5.90, 0.80, 126.70 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox A line created at $0 over REST beside a taxed line ($shape), priced at $100 later, asks TaxJar and is taxed at its answer, with a note.
	 *
	 * A line with no price is not sent to TaxJar, so it has no rates of its own.
	 *
	 * @testWith ["a priced product sent with no amount"]
	 *           ["a free product"]
	 *
	 * @param string $shape How the line is $0.
	 */
	public function test_line_created_at_zero_beside_a_taxed_line_and_priced_later_is_looked_up( $shape ) {
		$zero_line = 'a free product' === $shape
			? array(
				'product_id' => $this->create_product( '0' )->get_id(),
				'quantity'   => 1,
			)
			: array(
				'product_id' => $this->create_product( '100' )->get_id(),
				'quantity'   => 1,
				'subtotal'   => '0.00',
				'total'      => '0.00',
			);

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
					$zero_line,
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The $0 line has no tax' );
		// Boulder 8%: $100 8.00, $10 shipping 0.80.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $ids[1],
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on each $100 line, and on $10 shipping.
		$this->assert_order_tax( $order, 16.00, 0.80, 226.80 );
		$this->assertEqualsWithDelta( 8.00, $this->item_tax( $order, $ids[1] ), 0.001, 'The line priced later' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
	}

	/**
	 * @testdox A line discounted to $0, alone in its tax class, that is still $0 after an edit gets no tax and no note.
	 */
	public function test_line_still_at_zero_after_an_edit_gets_no_note() {
		$reduced = $this->create_product( '100' );
		$reduced->set_tax_class( 'reduced-rate' );
		$reduced->save();

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $reduced->get_id(),
						'quantity'   => 1,
						'subtotal'   => '100.00',
						'total'      => '0.00',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $ids[1],
						'subtotal' => '200.00',
						'total'    => '0.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'The edit changed the line: TaxJar is asked' );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The line still at $0' );
		// Boulder 8% on the $100 line and $10 shipping, as before the edit.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * Create over REST an order with a $100 Standard line and a $100 Reduced rate line
	 * TaxJar answers at $0, as at a checkout with a 100% coupon on it. The Reduced rate
	 * line is the only one in its tax class, so its class has no rates on the order.
	 *
	 * @return array{order: WC_Order, standard: int, reduced: int}
	 */
	private function rest_create_with_a_reduced_line_at_zero() {
		$reduced = $this->create_product( '100' );
		$reduced->set_name( 'Reduced Product' );
		$reduced->set_tax_class( 'reduced-rate' );
		$reduced->save();

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $reduced->get_id(),
						'quantity'   => 1,
						'subtotal'   => '100.00',
						'total'      => '0.00',
					),
				),
			)
		);

		$ids = array_keys( $order->get_items() );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The $0 line has no tax' );
		// Boulder 8%: $100 8.00, $10 shipping 0.80.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$this->forget_created_in_request();
		$this->requests = array();

		return array(
			'order'    => $order,
			'standard' => $ids[0],
			'reduced'  => $ids[1],
		);
	}

	/**
	 * Set an order's line to $100 over REST.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id The line.
	 * @return WC_Order
	 */
	private function rest_set_line_to_100( WC_Order $order, $item_id ) {
		return $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $item_id,
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);
	}

	/**
	 * @testdox A line discounted to $0, alone in its tax class, set back to $100 on an unpaid order, asks TaxJar and is taxed at its class's rates.
	 *
	 * Its class has no rates on the order to take: the other line is in another class.
	 */
	public function test_line_discounted_to_zero_alone_in_its_class_and_set_back_is_looked_up() {
		$fixture = $this->rest_create_with_a_reduced_line_at_zero();

		$order = $this->rest_set_line_to_100( $fixture['order'], $fixture['reduced'] );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on each $100 line, and on $10 shipping.
		$this->assert_order_tax( $order, 16.00, 0.80, 226.80 );
		$this->assertEqualsWithDelta( 8.00, $this->item_tax( $order, $fixture['reduced'] ), 0.001, 'The line set back' );
		$this->assertEqualsWithDelta( 8.00, $this->item_tax( $order, $fixture['standard'] ), 0.001, 'The Standard line' );

		$rate_ids = array_keys( array_filter( $order->get_item( $fixture['reduced'] )->get_taxes()['total'] ) );
		$this->assertCount( 2, $rate_ids, 'State and city' );
		foreach ( $rate_ids as $rate_id ) {
			$this->assertSame( 'reduced-rate', WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'], 'A rate of its own class' );
		}

		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox When TaxJar does not answer for a line discounted to $0, alone in its tax class and set back, the order keeps its tax, and the note says so.
	 */
	public function test_failed_lookup_for_a_line_alone_in_its_class_and_set_back_keeps_the_tax() {
		$fixture           = $this->rest_create_with_a_reduced_line_at_zero();
		$this->taxjar_down = true;

		$order = $this->rest_set_line_to_100( $fixture['order'], $fixture['reduced'] );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertSame( array(), $order->get_item( $fixture['reduced'] )->get_taxes()['total'], 'The line set back' );
		// The Standard line and shipping keep their tax.
		$this->assert_order_tax( $order, 8.00, 0.80, 218.80 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
		$this->assertStringContainsString( 'No tax was added for Reduced Product', $notes[0] );
		$this->assertStringNotContainsString( 'new address', $notes[0] );
	}

	/**
	 * @testdox A line discounted to $0, alone in its tax class, set back to $100 on a paid order, does not ask TaxJar: the order keeps the tax it was charged.
	 */
	public function test_line_alone_in_its_class_set_back_on_a_paid_order_is_not_looked_up() {
		$fixture = $this->rest_create_with_a_reduced_line_at_zero();
		$fixture['order']->set_status( 'processing' );
		$fixture['order']->save();
		$this->forget_created_in_request();

		$order = $this->rest_set_line_to_100( $fixture['order'], $fixture['reduced'] );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertSame( array(), $order->get_item( $fixture['reduced'] )->get_taxes()['total'], 'The line set back' );
		$this->assert_order_tax( $order, 8.00, 0.80, 218.80 );
		$this->assertCount( 1, $this->locked_order_notes( $order ), 'The locked order note' );
	}

	/**
	 * @testdox A line discounted to $0, alone in its tax class, set back on an order with refunded tax does not ask TaxJar: the order has a refund, so it is locked and keeps the tax it was charged (WOOTAX-413).
	 */
	public function test_line_alone_in_its_class_set_back_on_an_order_with_refunded_tax_is_not_looked_up() {
		$fixture  = $this->rest_create_with_a_reduced_line_at_zero();
		$rate_ids = array_keys( array_filter( $fixture['order']->get_item( $fixture['standard'] )->get_taxes()['total'] ) );
		wc_create_refund(
			array(
				'order_id'   => $fixture['order']->get_id(),
				'amount'     => 1.00,
				'line_items' => array(
					$fixture['standard'] => array(
						'qty'          => 0,
						'refund_total' => 0,
						'refund_tax'   => array( $rate_ids[0] => 1.00 ),
					),
				),
			)
		);
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_set_line_to_100( wc_get_order( $fixture['order']->get_id() ), $fixture['reduced'] );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertSame( array(), $order->get_item( $fixture['reduced'] )->get_taxes()['total'], 'The line set back' );
		$this->assert_order_tax( $order, 8.00, 0.80, 218.80 );
		$this->assert_one_unpaid_locked_note( $order, 'This order changed after its tax was charged.' );
	}

	/**
	 * @testdox A line TaxJar answered as exempt, alone in its tax class, whose amount changes asks TaxJar, and stays exempt while TaxJar says so.
	 */
	public function test_exempt_line_alone_in_its_class_with_a_new_amount_is_looked_up() {
		$created = WC_Tax::create_tax_class( 'Exempt 99999' );
		$this->assertIsArray( $created );

		try {
			$exempt = $this->create_product( '20' );
			$exempt->set_tax_class( $created['slug'] );
			$exempt->save();

			$order = $this->rest_create(
				array(
					'line_items' => array(
						array(
							'product_id' => $this->create_product( '100' )->get_id(),
							'quantity'   => 1,
						),
						array(
							'product_id' => $exempt->get_id(),
							'quantity'   => 1,
						),
					),
				)
			);

			$ids = array_keys( $order->get_items() );
			$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'TaxJar answered the line at 0%' );
			$this->forget_created_in_request();
			$this->requests = array();

			$order = $this->rest_update(
				$order->get_id(),
				array(
					'line_items' => array(
						array(
							'id'       => $ids[1],
							'quantity' => 2,
							'subtotal' => '40.00',
							'total'    => '40.00',
						),
					),
				)
			);

			$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
			$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The exempt line' );
			// Boulder 8% on the $100 line and $10 shipping, as before the edit.
			$this->assert_order_tax( $order, 8.00, 0.80, 158.80 );
		} finally {
			WC_Tax::delete_tax_class_by( 'slug', $created['slug'] );
		}
	}

	/**
	 * @testdox A $0 fee set to $5 over REST asks TaxJar (answered from the cache), and is taxed at the rates of the order's lines in its tax class.
	 *
	 * A $0 fee was charged no tax at any rate, so it has no rates of its own.
	 */
	public function test_fee_at_zero_set_to_an_amount_is_looked_up() {
		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
				'fee_lines'  => array(
					array(
						'name'       => 'Handling',
						'total'      => '0.00',
						'tax_status' => 'taxable',
					),
				),
			)
		);

		$fee_id = (int) current( array_keys( $order->get_fees() ) );
		$this->assertSame( array(), $order->get_item( $fee_id )->get_taxes()['total'], 'The $0 fee has no tax' );
		$this->forget_created_in_request();
		$this->requests = array();

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'fee_lines' => array(
					array(
						'id'    => $fee_id,
						'total' => '5.00',
					),
				),
			)
		);

		// A fee is not sent to TaxJar, so the request is the one the order was created
		// with, answered from the cache.
		$this->assertCount( 0, $this->requests, 'TaxJar is asked, from the cache' );
		$this->assertEqualsWithDelta( 0.40, array_sum( array_map( 'floatval', $order->get_item( $fee_id )->get_taxes()['total'] ) ), 0.001, 'The fee, at 8%' );
		// Boulder 8% on the $100 line and the $5 fee, rounded per rate (state 3.045,
		// city 5.355); shipping 0.80.
		$this->assert_order_tax( $order, 8.41, 0.80, 124.21 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * Create over REST an order with a $100 line and the given shipping lines.
	 *
	 * @param array $shipping_lines Shipping lines, as REST takes them.
	 * @return WC_Order
	 */
	private function rest_create_with_shipping( array $shipping_lines ) {
		$order = $this->rest_create(
			array(
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
				'shipping_lines' => $shipping_lines,
			)
		);
		$this->forget_created_in_request();
		$this->requests = array();

		return $order;
	}

	/**
	 * Create over REST an order with a $100 line and $0 shipping.
	 *
	 * @return array{order: WC_Order, shipping: int}
	 */
	private function rest_create_with_zero_shipping() {
		$order = $this->rest_create_with_shipping(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '0.00',
				),
			)
		);

		$shipping_id = (int) current( array_keys( $order->get_shipping_methods() ) );
		$this->assertSame( array(), $order->get_item( $shipping_id )->get_taxes()['total'], 'The $0 shipping has no tax' );
		// Boulder 8% on the $100 line.
		$this->assert_order_tax( $order, 8.00, 0.00, 108.00 );

		return array(
			'order'    => $order,
			'shipping' => $shipping_id,
		);
	}

	/**
	 * Set an order's shipping line to an amount over REST.
	 *
	 * @param WC_Order $order       Order.
	 * @param int      $shipping_id The shipping line.
	 * @param string   $total       The new amount.
	 * @return WC_Order
	 */
	private function rest_set_shipping( WC_Order $order, $shipping_id, $total ) {
		return $this->rest_update(
			$order->get_id(),
			array(
				'shipping_lines' => array(
					array(
						'id'    => $shipping_id,
						'total' => $total,
					),
				),
			)
		);
	}

	/**
	 * @testdox $0 shipping set to $10 on an unpaid order with no other shipping asks TaxJar, and the shipping is taxed.
	 *
	 * $0 shipping was charged no tax at any rate, so it has no rates of its own, and the
	 * order has no other shipping to take them from.
	 */
	public function test_zero_shipping_set_to_an_amount_is_looked_up() {
		$fixture = $this->rest_create_with_zero_shipping();

		$order = $this->rest_set_shipping( $fixture['order'], $fixture['shipping'], '10.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on the $100 line and on $10 shipping.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$this->assertEqualsWithDelta( 0.80, $this->item_tax( $order, $fixture['shipping'] ), 0.001, 'The shipping' );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox $0 shipping set to an amount beside taxed shipping asks TaxJar, and is taxed at the shipping rates.
	 */
	public function test_zero_shipping_set_to_an_amount_beside_taxed_shipping_is_looked_up() {
		$order = $this->rest_create_with_shipping(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Second flat rate',
					'total'        => '0.00',
				),
			)
		);

		$ids = array_keys( $order->get_shipping_methods() );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The $0 shipping has no tax' );
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$rate_ids = array_keys( $order->get_item( $ids[0] )->get_taxes()['total'] );

		$order = $this->rest_set_shipping( $order, $ids[1], '10.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertSame( $rate_ids, array_keys( $order->get_item( $ids[1] )->get_taxes()['total'] ), 'The other shipping\'s rates' );
		// Boulder 8% on the $100 line and on each $10 shipping line.
		$this->assert_order_tax( $order, 8.00, 1.60, 129.60 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox $0 shipping set to an amount on an order whose address does not tax shipping asks TaxJar, and stays untaxed.
	 *
	 * As in a state that does not tax shipping.
	 */
	public function test_zero_shipping_set_to_an_amount_beside_untaxed_shipping_stays_untaxed() {
		$order = $this->rest_create_with_shipping(
			array(
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Flat rate',
					'total'        => '10.00',
				),
				array(
					'method_id'    => 'flat_rate',
					'method_title' => 'Second flat rate',
					'total'        => '0.00',
				),
			)
		);

		$ids = array_keys( $order->get_shipping_methods() );
		// The address does not tax shipping.
		$shipping = $order->get_item( $ids[0] );
		$shipping->set_taxes( false );
		$shipping->save();
		$order = wc_get_order( $order->get_id() );
		$order->update_taxes();
		$order->set_total( '118.00' );
		$order->save();
		$this->assert_order_tax( $order, 8.00, 0.00, 118.00 );
		$this->forget_created_in_request();
		$this->requests           = array();
		$this->shipping_not_taxed = true;

		$order = $this->rest_set_shipping( $order, $ids[1], '10.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertSame( array(), $order->get_item( $ids[1] )->get_taxes()['total'], 'The shipping set to $10' );
		$this->assert_order_tax( $order, 8.00, 0.00, 128.00 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox When TaxJar does not answer for $0 shipping set to $10, the order keeps its tax, and the note says so.
	 */
	public function test_failed_lookup_for_zero_shipping_set_to_an_amount_keeps_the_tax() {
		$fixture           = $this->rest_create_with_zero_shipping();
		$this->taxjar_down = true;

		$order = $this->rest_set_shipping( $fixture['order'], $fixture['shipping'], '10.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assertSame( array(), $order->get_item( $fixture['shipping'] )->get_taxes()['total'], 'The shipping' );
		$this->assert_order_tax( $order, 8.00, 0.00, 118.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'the tax service did not answer', $notes[0] );
		$this->assertStringContainsString( 'No tax was added for Flat rate', $notes[0] );
		$this->assertStringNotContainsString( 'new address', $notes[0] );
	}

	/**
	 * @testdox $0 shipping set to $10 on a paid order does not ask TaxJar: the order keeps the tax it was charged.
	 */
	public function test_zero_shipping_set_to_an_amount_on_a_paid_order_is_not_looked_up() {
		$fixture = $this->rest_create_with_zero_shipping();
		$fixture['order']->set_status( 'processing' );
		$fixture['order']->save();
		$this->forget_created_in_request();

		$order = $this->rest_set_shipping( $fixture['order'], $fixture['shipping'], '10.00' );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assertSame( array(), $order->get_item( $fixture['shipping'] )->get_taxes()['total'], 'The shipping' );
		$this->assert_order_tax( $order, 8.00, 0.00, 118.00 );
		$this->assertCount( 1, $this->locked_order_notes( $order ), 'The locked order note' );
	}

	/**
	 * @testdox Shipping added to a taxed order without shipping, not locked yet, asks TaxJar, and is taxed.
	 *
	 * Only shipping that was $0 on the order is asked about.
	 */
	public function test_shipping_added_to_a_taxed_order_without_shipping_is_looked_up() {
		$order = $this->rest_create_with_shipping( array() );
		$this->assert_order_tax( $order, 8.00, 0.00, 108.00 );

		$order = $this->rest_update(
			$order->get_id(),
			array(
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Flat rate',
						'total'        => '10.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on the $100 line and on the new $10 shipping.
		$this->assert_order_tax( $order, 8.00, 0.80, 118.80 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Tax recalculated from', $notes[0] );
		$this->assertStringNotContainsString( 'No tax was added', $notes[0] );
	}

	/**
	 * @testdox An edit of an order whose shipping is still $0 asks TaxJar for the line, and the shipping stays untaxed.
	 */
	public function test_edit_of_an_order_with_zero_shipping_keeps_it_untaxed() {
		$fixture = $this->rest_create_with_zero_shipping();
		$line_id = (int) current( array_keys( $fixture['order']->get_items() ) );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $line_id,
						'quantity' => 2,
						'subtotal' => '200.00',
						'total'    => '200.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'The line changed: TaxJar is asked' );
		$this->assertSame( array(), $order->get_item( $fixture['shipping'] )->get_taxes()['total'], 'The shipping' );
		$this->assert_order_tax( $order, 16.00, 0.00, 216.00 );
	}

	/**
	 * @testdox Shipping added to an order TaxJar taxed none of asks TaxJar: its answer said nothing about shipping.
	 */
	public function test_shipping_added_to_an_order_taxjar_taxed_none_of_is_looked_up() {
		$fixture = $this->rest_create_exempt_without_shipping();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Flat rate',
						'total'        => '10.00',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// The fake TaxJar taxes Boulder shipping at 8%; the Zero rate items stay untaxed.
		$this->assert_order_tax( $order, 0.0, 0.80, 40.80 );
	}

	/**
	 * @testdox Removing an item, or adding an item that isn't taxable, asks TaxJar again, and an order TaxJar taxed none of stays at no tax.
	 */
	public function test_untaxable_edit_of_an_order_taxjar_taxed_none_of_keeps_no_tax() {
		$fixture = $this->rest_create_exempt_without_shipping();
		$product = $this->create_product( '100' );
		$product->set_tax_status( 'none' );
		$product->save();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 0,
					),
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'Items changed: TaxJar is asked again' );
		$this->assert_order_tax( $order, 0.0, 0.0, 120.00 );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Still no tax charged' );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A failed lookup for an item added to an order TaxJar taxed none of taxes that item at the saved rates, and says so.
	 */
	public function test_failed_lookup_for_an_item_added_to_an_order_taxjar_taxed_none_of_uses_saved_rates() {
		$fixture = $this->rest_create_exempt_without_shipping();
		// A merchant's Colorado row, so WooCommerce's own calculation would add tax.
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 3,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% and the merchant's 6% on the $100 item.
		$this->assert_order_tax( $order, 14.00, 0.0, 144.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringStartsWith( 'Tax could not be calculated', $notes[0], 'The saved rate applied, so not the untaxed order note' );
		$this->assertSame( array(), ( new \Automattic\WCServices\Tax\UntaxedOrdersNotice() )->get_stored()['order_ids'], 'The admin notice lists nothing' );
	}

	/**
	 * @testdox An item added to an order TaxJar taxed none of, with no answer and no saved rates: no tax, the untaxed order note and a place in the notice.
	 *
	 * With no saved rate for the address the added item gets no tax either, so the order gets the note and the admin notice place of an order that
	 * got no tax because the tax service did not answer, not the general failed lookup note.
	 */
	public function test_failed_lookup_for_an_item_added_to_an_order_taxjar_taxed_none_of_without_saved_rates_is_told() {
		global $wpdb;
		$fixture = $this->rest_create_exempt_without_shipping();
		// No saved rates: drop the rows TaxJar's answers wrote.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 130.00 );
		$this->assertSame(
			array( 'Sales tax could not be calculated for this order, because the sales tax service did not answer and the store has no saved tax rates for the order\'s address.' ),
			$this->tax_notes( $order )
		);
		$this->assertSame( array( $order->get_id() ), ( new \Automattic\WCServices\Tax\UntaxedOrdersNotice() )->get_stored()['order_ids'] );
	}

	/**
	 * An order TaxJar taxed none of, with a merchant's Colorado row, to which a $100
	 * taxable item was added while the tax service did not answer: the item has
	 * the saved rates' $14 tax. The tax service answers again afterwards.
	 *
	 * @return array{order: WC_Order, a: int, b: int, added: int}
	 */
	private function add_an_item_while_the_tax_service_does_not_answer() {
		$fixture = $this->rest_create_exempt_without_shipping();
		// A merchant's Colorado row, so WooCommerce's own calculation would add tax.
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 3,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
		$this->taxjar_down = true;

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% and the merchant's 6% on the $100 item.
		$this->assert_order_tax( $order, 14.00, 0.0, 144.00 );

		$this->taxjar_down = false;
		$this->requests    = array();
		$this->forget_created_in_request();
		// The next edit is a later request: it does not remember this request's failure.
		$property = new ReflectionProperty( $this->integration, 'failed_lookups_in_request' );
		$property->setAccessible( true );
		$property->setValue( $this->integration, array() );
		$fixture['order'] = $order;
		$fixture['added'] = max( array_keys( $order->get_items() ) );

		return $fixture;
	}

	/**
	 * Set the quantity of an order's line over REST, with its amount.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $item_id  The line.
	 * @param int      $quantity Its new quantity.
	 * @param float    $price    Its unit price.
	 * @return WC_Order
	 */
	private function rest_set_quantity( WC_Order $order, $item_id, $quantity, $price ) {
		$amount = wc_format_decimal( $quantity * $price, 2 );

		return $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $item_id,
						'quantity' => $quantity,
						'subtotal' => $amount,
						'total'    => $amount,
					),
				),
			)
		);
	}

	/**
	 * @testdox On an order that is not locked, the next edit that changes its tax asks TaxJar again after a lookup the tax service did not answer, instead of keeping the saved rates' tax.
	 */
	public function test_edit_after_a_failed_lookup_for_an_item_added_to_an_order_taxjar_taxed_none_of_asks_again() {
		$fixture = $this->add_an_item_while_the_tax_service_does_not_answer();

		$order = $this->rest_set_quantity( $fixture['order'], $fixture['added'], 2, 100 );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		// Boulder 8% on the 2 x $100 item; the Zero rate items stay untaxed.
		$this->assert_order_tax( $order, 16.00, 0.0, 246.00 );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'TaxJar answered' );

		$this->requests = array();
		$order          = $this->rest_set_quantity( $order, $fixture['added'], 3, 100 );

		$this->assertCount( 1, $this->requests, 'The next edit that changes the line asks again, as on any order that is not locked' );
		$this->assert_order_tax( $order, 24.00, 0.0, 354.00 );
	}

	/**
	 * @testdox While the tax service still does not answer, each edit that changes the tax of an order that is not locked asks once, and the saved rates tax the added item until it answers.
	 */
	public function test_edit_while_the_tax_service_still_does_not_answer_asks_once_per_edit() {
		$fixture           = $this->add_an_item_while_the_tax_service_does_not_answer();
		$this->taxjar_down = true;

		$order = $this->rest_set_quantity( $fixture['order'], $fixture['added'], 2, 100 );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		$this->assert_order_tax( $order, 28.00, 0.0, 258.00 );
		$this->assertStringStartsWith( 'Tax could not be calculated', $this->tax_notes( $order )[0] );

		$this->taxjar_down = false;
		$this->requests    = array();
		$order             = $this->rest_set_quantity( $order, $fixture['added'], 3, 100 );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		// Boulder 8% on the 3 x $100 item.
		$this->assert_order_tax( $order, 24.00, 0.0, 354.00 );
	}

	/**
	 * @testdox After a lookup the tax service did not answer, any recalculation of the order asks again while it is not locked, also one that changes nothing the tax is based on.
	 */
	public function test_any_recalculation_after_a_failed_lookup_asks_again() {
		$fixture = $this->add_an_item_while_the_tax_service_does_not_answer();
		$body    = array(
			'billing'    => array( 'first_name' => 'Ann' ),
			'line_items' => array(
				array(
					'id'       => $fixture['added'],
					'quantity' => 1,
				),
			),
		);

		$order = $this->rest_update( $fixture['order']->get_id(), $body );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		// Boulder 8% on the $100 item.
		$this->assert_order_tax( $order, 8.00, 0.0, 138.00 );

		$this->requests = array();
		$order          = $this->rest_update( $order->get_id(), $body );

		$this->assertCount( 0, $this->requests, 'Once answered, the same edit asks nothing' );
		$this->assert_order_tax( $order, 8.00, 0.0, 138.00 );
	}

	/**
	 * @testdox Recalculate asks TaxJar after a lookup the tax service did not answer, and the order gets the tax.
	 */
	public function test_recalculate_after_a_failed_lookup_asks_taxjar() {
		$fixture = $this->add_an_item_while_the_tax_service_does_not_answer();

		$order = $this->admin_recalculate( $fixture['order'] );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Recalculate posts Denver: 6% on the $100 item.
		$this->assert_order_tax( $order, 6.00, 0.0, 136.00 );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'TaxJar answered' );
	}

	/**
	 * @testdox A paid (locked) order keeps the tax it was charged after a lookup the tax service did not answer: an edit or Recalculate does not ask TaxJar.
	 */
	public function test_paid_order_after_a_failed_lookup_is_not_looked_up_again() {
		$fixture = $this->add_an_item_while_the_tax_service_does_not_answer();
		$fixture['order']->set_status( 'processing' );
		$fixture['order']->save();
		$this->forget_created_in_request();

		$order = $this->rest_set_quantity( $fixture['order'], $fixture['added'], 2, 100 );

		$this->assertCount( 0, $this->requests, 'An edit does not ask TaxJar' );
		$this->assert_order_tax( $order, 14.00, 0.0, 244.00 );
		$this->assertCount( 1, $this->locked_order_notes( $order ), 'The locked order note' );

		$order = $this->admin_recalculate( $order );

		$this->assertCount( 0, $this->requests, 'Recalculate does not ask TaxJar' );
		$this->assert_order_tax( $order, 14.00, 0.0, 244.00 );
	}

	/**
	 * @testdox A lookup marked on one order does not count on a copy of its meta, as a renewal order gets.
	 */
	public function test_copied_unanswered_lookup_mark_does_not_count() {
		$fixture = $this->add_an_item_while_the_tax_service_does_not_answer();
		$mark    = $fixture['order']->get_meta( '_wc_connect_taxjar_lookup_unanswered' );
		$this->assertNotSame( '', $mark, 'The failed lookup is marked' );

		$copy = $this->rest_create_exempt_without_shipping();
		$copy['order']->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', $mark );
		$copy['order']->save();
		// The edit is a later request: it does not remember this request's answer for the copy.
		$this->forget_created_in_request();
		$property = new ReflectionProperty( $this->integration, 'orders_answered_in_request' );
		$property->setAccessible( true );
		$property->setValue( $this->integration, array() );

		// An edit that changes nothing the tax is based on.
		$order = $this->rest_update( $copy['order']->get_id(), array( 'billing' => array( 'first_name' => 'Ann' ) ) );

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 30.00 );
		$this->assertSame( $mark, $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The copied mark is not acted on: no lookup was made for it' );
	}

	/**
	 * @testdox After TaxJar did not answer for a line alone in its tax class and set back, the next edit that changes the tax asks again and taxes the line.
	 */
	public function test_edit_after_a_failed_lookup_for_a_line_alone_in_its_class_asks_again() {
		$fixture           = $this->rest_create_with_a_reduced_line_at_zero();
		$this->taxjar_down = true;
		$order             = $this->rest_set_line_to_100( $fixture['order'], $fixture['reduced'] );
		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assert_order_tax( $order, 8.00, 0.80, 218.80 );

		$this->taxjar_down = false;
		$this->requests    = array();
		$order             = $this->rest_set_quantity( $order, $fixture['standard'], 2, 100 );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked again' );
		// Boulder 8% on 2 x $100 Standard and the $100 Reduced line, and on $10 shipping.
		$this->assert_order_tax( $order, 24.00, 0.80, 334.80 );
		$this->assertEqualsWithDelta( 8.00, $this->item_tax( $order, $fixture['reduced'] ), 0.001, 'The line set back' );
	}

	/**
	 * @testdox Recalculate asks TaxJar about an order it taxed none of, not locked yet, and the order stays at no tax when TaxJar still taxes none of it.
	 */
	public function test_recalculate_of_an_order_taxjar_taxed_none_of_asks_taxjar() {
		$fixture = $this->rest_create_exempt_without_shipping();

		$order = $this->admin_recalculate( $fixture['order'] );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 30.00 );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Still no tax charged' );
	}

	// -------------------------------------------------------------------------
	// On an order that is not locked, an edit that changes what its tax is based on asks TaxJar.
	// -------------------------------------------------------------------------

	/**
	 * Set one line of an order to an amount over REST.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id The line.
	 * @param string   $amount  Its new amount.
	 * @return WC_Order
	 */
	private function rest_set_line_amount( WC_Order $order, $item_id, $amount ) {
		return $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $item_id,
						'subtotal' => $amount,
						'total'    => $amount,
					),
				),
			)
		);
	}

	/**
	 * Create over REST an order of one product at a price, with no shipping, while the
	 * fake TaxJar exempts lines under $110, as New York does clothing.
	 *
	 * @param string $price The product's price.
	 * @return array{order: WC_Order, line: int}
	 */
	private function rest_create_clothing_order( $price ) {
		$this->exempt_under_110 = true;

		$order = $this->rest_create(
			array(
				'line_items'     => array(
					array(
						'product_id' => $this->create_product( $price )->get_id(),
						'quantity'   => 1,
					),
				),
				'shipping_lines' => array(),
			)
		);
		$this->assertCount( 1, $this->requests, 'TaxJar is asked for the new order' );
		$this->forget_created_in_request();
		$this->requests = array();

		return array(
			'order' => $order,
			'line'  => (int) current( array_keys( $order->get_items() ) ),
		);
	}

	/**
	 * @testdox A line TaxJar exempted under a threshold, raised past it on an order that is not locked, asks TaxJar and is taxed (New York clothing $50 to $300).
	 */
	public function test_line_raised_past_a_threshold_on_an_order_taxjar_taxed_none_of_is_looked_up() {
		$fixture = $this->rest_create_clothing_order( '50' );
		$this->assert_order_tax( $fixture['order'], 0.0, 0.0, 50.00 );
		$this->assertSame( 'yes', $fixture['order']->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar taxed none of it' );

		$order = $this->rest_set_line_amount( $fixture['order'], $fixture['line'], '300.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Boulder 8% on $300.
		$this->assert_order_tax( $order, 24.00, 0.0, 324.00 );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'The order has tax' );
	}

	/**
	 * @testdox A taxed line lowered under a threshold on an order that is not locked asks TaxJar and loses its tax.
	 */
	public function test_line_lowered_under_a_threshold_is_looked_up() {
		$fixture = $this->rest_create_clothing_order( '150' );
		// Boulder 8% on $150.
		$this->assert_order_tax( $fixture['order'], 12.00, 0.0, 162.00 );

		$order = $this->rest_set_line_amount( $fixture['order'], $fixture['line'], '50.00' );

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 50.00 );
	}

	/**
	 * @testdox A line amount changed on an order that is not locked asks TaxJar once; the same request again is answered from the cache.
	 */
	public function test_amount_change_asks_taxjar_and_a_repeated_request_is_cached() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_set_line_amount( $fixture['order'], $fixture['a'], '20.00' );
		$this->assertCount( 1, $this->requests, 'A to $20 asks TaxJar' );
		// Denver 6%: A 1.20, B 1.20, shipping 0.60.
		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );

		$order = $this->rest_set_line_amount( $order, $fixture['a'], '30.00' );
		$this->assertCount( 2, $this->requests, 'A to $30 asks TaxJar' );
		$this->assert_order_tax( $order, 3.00, 0.60, 63.60 );

		$order = $this->rest_set_line_amount( $order, $fixture['a'], '20.00' );
		$this->assertCount( 2, $this->requests, 'A back to $20 is the first request again, answered from the cache' );
		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );
	}

	/**
	 * @testdox An item in a tax class that has rates on the order, added to an order that is not locked, asks TaxJar.
	 */
	public function test_item_added_in_a_class_with_rates_is_looked_up() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '100' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Denver 6%: A 0.60, B 1.20, the $100 item 6.00, shipping 0.60.
		$this->assert_order_tax( $order, 7.80, 0.60, 148.40 );
	}

	/**
	 * @testdox An item in a tax class with no rates on the order, added to an order that is not locked, asks TaxJar and is taxed (WOOTAX-454).
	 */
	public function test_item_added_in_a_class_without_rates_is_looked_up() {
		$fixture = $this->create_placed_order();
		$product = $this->create_product( '100' );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Denver 6% on the $100 Reduced rate item too.
		$this->assert_order_tax( $order, 7.80, 0.60, 148.40 );
		foreach ( $this->tax_notes( $order ) as $note ) {
			$this->assertStringNotContainsString( 'No tax was added', $note );
		}
	}

	/**
	 * @testdox A fee added to an order that is not locked asks TaxJar, and the fee is taxed at the products' rates.
	 */
	public function test_fee_added_is_looked_up() {
		$fixture = $this->create_placed_order();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'fee_lines' => array(
					array(
						'name'       => 'Handling',
						'total'      => '10.00',
						'tax_status' => 'taxable',
					),
				),
			)
		);

		$this->assertCount( 1, $this->requests, 'TaxJar is asked' );
		// Denver 6%: A 0.60, B 1.20, the $10 fee 0.60, shipping 0.60.
		$this->assert_order_tax( $order, 2.40, 0.60, 53.00 );
	}

	/**
	 * @testdox A taxable item added to a paid order TaxJar taxed none of keeps it at no tax, with the locked order's note naming the item.
	 */
	public function test_taxable_item_added_to_a_paid_order_taxjar_taxed_none_of_keeps_no_tax_and_is_noted() {
		$fixture = $this->rest_create_exempt_without_shipping();
		$fixture['order']->set_status( 'processing' );
		$fixture['order']->save();
		$this->forget_created_in_request();

		$product = $this->create_product( '100' );
		$product->set_name( 'Lamp' );
		$product->save();

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests, 'TaxJar is not asked' );
		$this->assert_order_tax( $order, 0.0, 0.0, 130.00 );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Lamp added', $notes[0] );
		$this->assertStringContainsString( 'The tax stays at', $notes[0] );
	}

	/**
	 * @testdox The fee handlers that leave out $0 taxes under TaxJar's rates are hooked where WooCommerce taxes fees.
	 */
	public function test_fee_tax_handlers_are_hooked() {
		$this->assertSame( 10, has_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this->integration, 'drop_untaxed_fee_taxes' ) ), 'Cart fees' );
		$this->assertSame( 10, has_action( 'woocommerce_order_item_after_calculate_taxes', array( $this->integration, 'drop_untaxed_order_fee_taxes' ) ), 'Order fee that adds to the order' );
		$this->assertSame( 10, has_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( $this->integration, 'drop_untaxed_order_fee_taxes' ) ), 'Order fee that takes off' );
	}

	// -------------------------------------------------------------------------
	// A paid order keeps the tax it was charged when its address changes.
	// -------------------------------------------------------------------------

	/**
	 * The notes written for edits of a locked order, as a merchant reads them.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function locked_order_notes( WC_Order $order ) {
		return array_values(
			array_map(
				static function ( $note ) {
					return html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
				},
				preg_grep( '/after its tax was charged/', $this->tax_notes( $order ) )
			)
		);
	}

	/**
	 * @testdox On a paid order, a shipping address change keeps the tax charged without a lookup, with the address note.
	 */
	public function test_paid_order_shipping_address_change_keeps_charged_tax_with_note() {
		$fixture = $this->create_placed_order( array( 'status' => 'processing' ) );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array( 'shipping' => self::address( '80301', 'Boulder', '2 Pearl St' ) )
		);

		$this->assertCount( 0, $this->requests, 'a paid order is not looked up' );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );

		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes );
		$lines = explode( "\n", $notes[0] );
		$this->assertSame( "This order's shipping address changed after its tax was charged.", $lines[0] );
		$this->assertMatchesRegularExpression( '/^Changed: .+\.$/', $lines[1] );
		$this->assertSame(
			array(
				'Change: Shipping address changed from 1 Main St, Denver, CO, 80202, US to 2 Pearl St, Boulder, CO, 80301, US.',
				'Order total: $42.40 (no change).',
				// A $10, B $20 and shipping $10, all at 6%.
				'Tax charged: $2.40 (6% on $40.00). The tax stays at $2.40.',
				'The tax for the new address was not calculated. It can be different, even in the same state.',
				'No payment or refund was made for this change.',
				'Next step: if the new address has a different tax rate, refund this order and create a new order with the new address. If you sent the customer an invoice for this order, also issue a corrective document that refers to that invoice.',
			),
			array_slice( $lines, 2 )
		);
	}

	/**
	 * @testdox On a paid order taxed on its shipping address, a billing address change gets no note.
	 */
	public function test_paid_order_other_address_change_gets_no_note() {
		$fixture = $this->create_placed_order( array( 'status' => 'processing' ) );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array( 'billing' => self::address( '80301', 'Boulder' ) )
		);

		$this->assertCount( 0, $this->requests );
		$this->assert_order_tax( $order, 1.80, 0.60, 42.40 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox On a paid order, an address and quantity change in one edit get one address note that lists both.
	 */
	public function test_paid_order_address_and_quantity_change_get_one_address_note() {
		$fixture = $this->create_placed_order( array( 'status' => 'processing' ) );

		$order = $this->rest_update(
			$fixture['order']->get_id(),
			array(
				'shipping'   => self::address( '80301', 'Boulder' ),
				'line_items' => array(
					array(
						'id'       => $fixture['a'],
						'quantity' => 2,
						'subtotal' => '20.00',
						'total'    => '20.00',
					),
				),
			)
		);

		$this->assertCount( 0, $this->requests );
		// The $2.40 charged stays; 40 + 10 + 1.80 + 0.60.
		$this->assert_order_tax( $order, 1.80, 0.60, 52.40 );

		$notes = $this->locked_order_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( "This order's shipping address changed after its tax was charged.", $notes[0] );
		$this->assertStringContainsString( 'Change: Shipping address changed from 1 Main St, Denver, CO, 80202, US to 1 Main St, Boulder, CO, 80301, US. Dummy Product quantity changed from 1 to 2.', $notes[0] );
		$this->assertStringContainsString( 'Items: from $30.00 to $40.00. Order total: from $42.40 to $52.40.', $notes[0] );
		$this->assertStringNotContainsString( 'as it is now', $notes[0], 'the order\'s rates belong to the old address' );
		$this->assertStringContainsString( 'refund this order and create a new order with the new address', $notes[0] );
	}
}
