<?php
/**
 * Tests for the tax rates an order created or edited outside the cart charges on shipping.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Order_Shipping_Setting
 *
 * An unticked "Shipping" box keeps its tax rate off shipping at checkout and on Recalculate.
 * An order looked up outside the cart, as one created through the REST API, was charged
 * every rate TaxJar answered for shipping (WOOTAX-540).
 *
 * The store is in Dolores, CO 81323: City 4%, County 0%, Special 0.4%, State 2.9%. An order
 * has a $100 product and $10 shipping. The integration is registered with init(), as on a
 * store, and only the request to TaxJar is replaced.
 */
class WP_Test_WC_Connect_TaxJar_Order_Shipping_Setting extends WC_Unit_Test_Case {

	private const DOLORES = array(
		'city_tax_rate'        => 0.04,
		'county_tax_rate'      => 0.0,
		'special_tax_rate'     => 0.004,
		'state_sales_tax_rate' => 0.029,
	);

	/**
	 * Tax lines when shipping is taxed at every rate: $8.03.
	 */
	private const ALL_TICKED = array(
		'City Tax'        => 4.4,
		'Special Tax'     => 0.44,
		'State Sales Tax' => 3.19,
	);

	/**
	 * Tax lines when the State rate is off shipping: $7.74.
	 */
	private const STATE_UNTICKED = array(
		'City Tax'        => 4.4,
		'Special Tax'     => 0.44,
		'State Sales Tax' => 2.9,
	);

	/**
	 * Integration under test.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * TaxJar's rates, by key.
	 *
	 * @var array<string, float>
	 */
	private $rates = self::DOLORES;

	/**
	 * TaxJar's rates for a ZIP code that has others, by ZIP code.
	 *
	 * @var array<string, array<string, float>>
	 */
	private $rates_by_zip = array();

	/**
	 * Whether TaxJar answers.
	 *
	 * @var bool
	 */
	private $taxjar_down = false;

	/**
	 * Whether TaxJar taxes shipping. When it does not, the answer has no shipping rates.
	 *
	 * @var bool
	 */
	private $freight_taxable = true;

	/**
	 * Whether a taxable answer names the rates for shipping.
	 *
	 * @var bool
	 */
	private $shipping_breakdown = true;

	/**
	 * Where orders ship to.
	 *
	 * @var array<string, string>
	 */
	private $address = array(
		'country'   => 'US',
		'state'     => 'CO',
		'postcode'  => '81323',
		'city'      => 'Dolores',
		'address_1' => '1000 Railroad Avenue N',
	);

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
	 * A Dolores store with automated taxes and an empty rate table.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$this->set_store( 'US:CO', '81323', 'Dolores' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
		WC()->session->set( 'shipping_for_package_0', null );
		WC()->customer->set_is_vat_exempt( false );

		$this->start_new_request();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Undo set_up().
	 */
	public function tear_down() {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', array() );

		parent::tear_down();
	}

	/**
	 * Empty the rate table and the cached answers.
	 */
	private function reset_rate_table() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Set the store address.
	 *
	 * @param string $country  Country and state, as WooCommerce saves them.
	 * @param string $postcode Postcode.
	 * @param string $city     City.
	 */
	private function set_store( $country, $postcode, $city ) {
		update_option( 'woocommerce_default_country', $country );
		update_option( 'woocommerce_store_address', '420 Central Ave' );
		update_option( 'woocommerce_store_city', $city );
		update_option( 'woocommerce_store_postcode', $postcode );
	}

	/**
	 * Replace the integration with a new one, which remembers nothing, as in a new request.
	 */
	private function start_new_request() {
		if ( $this->integration ) {
			global $wp_filter;
			foreach ( $wp_filter as $hook => $callbacks ) {
				foreach ( $callbacks->callbacks as $priority => $by_priority ) {
					foreach ( $by_priority as $callback ) {
						if ( is_array( $callback['function'] ) && $callback['function'][0] === $this->integration ) {
							remove_filter( $hook, $callback['function'], $priority );
						}
					}
				}
			}
		}

		$this->integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->setConstructorArgs(
				array(
					$this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock(),
					$this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock(),
					'https://example.com',
					$this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock(),
					new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false ),
				)
			)
			->onlyMethods( array( 'smartcalcs_cache_request' ) )
			->getMock();
		$this->integration->method( 'smartcalcs_cache_request' )->willReturnCallback( array( $this, 'answer' ) );
		$this->integration->init();
	}

	/**
	 * TaxJar's answer to a request.
	 *
	 * @param string $json Request body.
	 * @return array|null
	 */
	public function answer( $json ) {
		if ( $this->taxjar_down ) {
			return null;
		}

		$body  = json_decode( $json, true );
		$rates = $this->rates_by_zip[ $body['to_zip'] ] ?? $this->rates;
		$rate  = round( array_sum( $rates ), 6 );
		$lines = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			// A product with a tax code is exempt below $110, as clothing in New York.
			$exempt  = '' !== (string) ( $line_item['product_tax_code'] ?? '' ) && $line_item['unit_price'] < 110;
			$amount  = $line_item['unit_price'] * $line_item['quantity'] - $line_item['discount'];
			$lines[] = array_merge(
				$exempt ? array_fill_keys( array_keys( $rates ), 0.0 ) : $rates,
				array(
					'id'                => $line_item['id'],
					'combined_tax_rate' => $exempt ? 0.0 : $rate,
					'taxable_amount'    => $exempt ? 0.0 : $amount,
				)
			);
		}

		$shipping = array_merge( $rates, array( 'combined_tax_rate' => $rate ) );

		return array(
			'body' => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => $rate,
						'has_nexus'       => true,
						'freight_taxable' => $this->freight_taxable,
						'jurisdictions'   => array(
							'county' => 'MONTEZUMA',
							'city'   => 'DOLORES',
						),
						'breakdown'       => array(
							'combined_tax_rate' => $rate,
							'line_items'        => $lines,
						) + ( $this->freight_taxable && $this->shipping_breakdown ? array( 'shipping' => $shipping ) : array() ),
					),
				)
			),
		);
	}

	/**
	 * A $100 product.
	 *
	 * @return int Product id.
	 */
	private function product() {
		return WC_Helper_Product::create_simple_product( true, array( 'regular_price' => '100' ) )->get_id();
	}

	/**
	 * A $100 product TaxJar answers at 0%, by the tax code in its tax class.
	 *
	 * @return int Product id.
	 */
	private function exempt_product() {
		if ( ! in_array( 'clothing-20010', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Clothing - 20010', 'clothing-20010' );
		}
		$product = wc_get_product( $this->product() );
		$product->set_tax_class( 'clothing-20010' );
		$product->save();

		return $product->get_id();
	}

	/**
	 * A $100 product taxed at the store.
	 *
	 * @return int Product id.
	 */
	private function product_taxed_at_the_store() {
		$id = $this->product();
		add_filter(
			'woocommerce_tax_line_item_location',
			static function ( $location, $product ) use ( $id ) {
				return $product->get_id() === $id ? 'base' : $location;
			},
			10,
			2
		);

		return $id;
	}

	/**
	 * Send a request to the orders REST API.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $body   Body.
	 * @return WC_Order The order, from the database.
	 */
	private function rest( $method, $route, array $body ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertLessThan( 300, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return wc_get_order( $response->get_data()['id'] );
	}

	/**
	 * Create an order with $10 shipping through the REST API.
	 *
	 * @param int[]|null $products Product ids, or null for one $100 product.
	 * @param array      $extra    Fields to send instead of the usual ones, or beside them.
	 * @return WC_Order
	 */
	private function rest_create( ?array $products = null, array $extra = array() ) {
		$line_items = array();
		foreach ( $products ?? array( $this->product() ) as $id ) {
			$line_items[] = array(
				'product_id' => $id,
				'quantity'   => 1,
			);
		}

		return $this->rest(
			'POST',
			'/wc/v3/orders',
			$extra + array(
				'billing'        => $this->address,
				'shipping'       => $this->address,
				'line_items'     => $line_items,
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Flat rate',
						'total'        => '10.00',
					),
				),
			)
		);
	}

	/**
	 * Press Recalculate on the order screen.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order, from the database.
	 */
	private function recalculate( WC_Order $order ) {
		$post = array(
			'order_id' => $order->get_id(),
			'country'  => $order->get_shipping_country(),
			'state'    => $order->get_shipping_state(),
			'postcode' => $order->get_shipping_postcode(),
			'city'     => $order->get_shipping_city(),
			'street'   => $order->get_shipping_address_1(),
			'items'    => '',
		);

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$_POST      = $post;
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
	 * Total a cart with $10 shipping, and place the order.
	 *
	 * @param int[]|null $products Product ids, or null for one $100 product.
	 * @return WC_Order
	 */
	private function checkout( ?array $products = null ) {
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';

		WC()->customer->set_billing_location( $this->address['country'], $this->address['state'], $this->address['postcode'], $this->address['city'] );
		WC()->customer->set_shipping_location( $this->address['country'], $this->address['state'], $this->address['postcode'], $this->address['city'] );
		WC()->cart->empty_cart();
		foreach ( $products ?? array( $this->product() ) as $id ) {
			WC()->cart->add_to_cart( $id, 1 );
		}
		WC()->cart->calculate_totals();

		$data = array(
			'billing_email'  => 'a@example.com',
			'payment_method' => 'bacs',
		);
		foreach ( $this->address as $key => $value ) {
			$data[ 'billing_' . $key ]  = $value;
			$data[ 'shipping_' . $key ] = $value;
		}
		$order_id = WC()->checkout()->create_order( $data );
		$this->assertIsInt( $order_id );

		return wc_get_order( $order_id );
	}

	/**
	 * Ids of the saved rows, by the tax in their name.
	 *
	 * @return array<string, int>
	 */
	private function row_ids() {
		global $wpdb;
		$ids = array();
		foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_priority, tax_rate_id" ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$ids[ str_replace( 'MONTEZUMA DOLORES : ', '', $row->tax_rate_name ) ] = (int) $row->tax_rate_id;
		}

		return $ids;
	}

	/**
	 * The order's tax lines: item and shipping tax by label.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return array<string, float>
	 */
	private static function tax_lines( $order ) {
		$lines = array();
		foreach ( $order->get_taxes() as $tax ) {
			$lines[ $tax->get_label() ] = round( (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total(), 2 );
		}

		return $lines;
	}

	/**
	 * Untick "Shipping" on saved rates.
	 *
	 * @param string[] $names Names of the rates.
	 */
	private function untick_shipping( array $names ) {
		$ids = $this->row_ids();
		foreach ( $names as $name ) {
			WC_Tax::_update_tax_rate( $ids[ $name ], array( 'tax_rate_shipping' => 0 ) );
		}
	}

	/**
	 * The rates on an order's shipping line, by name.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function shipping_rates( WC_Order $order ) {
		$shipping = current( $order->get_shipping_methods() );

		return array_keys( array_intersect( $this->row_ids(), array_keys( $shipping->get_taxes()['total'] ) ) );
	}

	/**
	 * Assert what an order is taxed.
	 *
	 * @param array    $expected Tax lines.
	 * @param string[] $shipping Names of the rates on shipping.
	 * @param WC_Order $order    Order.
	 * @param string   $when     How the order was taxed.
	 */
	private function assert_taxed( array $expected, array $shipping, WC_Order $order, $when ) {
		$this->assertSame( $expected, self::tax_lines( $order ), $when );
		$this->assertSame( $shipping, $this->shipping_rates( $order ), "$when: rates on shipping" );
		$this->assertEqualsWithDelta( array_sum( $expected ), (float) $order->get_total_tax(), 0.001, "$when: tax" );
		$this->assertEqualsWithDelta( (float) $order->get_subtotal() + (float) $order->get_shipping_total() + array_sum( $expected ), (float) $order->get_total(), 0.001, "$when: total" );
	}

	/**
	 * Place the same order at checkout and through the REST API, and recalculate the second.
	 *
	 * @param int[]|null $products Product ids, or null for one $100 product.
	 * @return array<string, WC_Order> The order each path saved.
	 */
	private function order_on_every_path( ?array $products = null ) {
		$this->start_new_request();
		$orders = array( 'Checkout' => $this->checkout( $products ) );

		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		$this->start_new_request();
		$orders['REST create'] = $this->rest_create( $products );

		$this->start_new_request();
		$orders['Recalculate'] = $this->recalculate( $orders['REST create'] );

		return $orders;
	}

	/**
	 * Assert that checkout, a REST order and Recalculate tax an order the same.
	 *
	 * @param array    $expected Tax lines.
	 * @param string[] $shipping Names of the rates on shipping.
	 */
	private function assert_same_on_every_path( array $expected, array $shipping ) {
		foreach ( $this->order_on_every_path() as $when => $order ) {
			$this->assert_taxed( $expected, $shipping, $order, $when );
		}
	}

	/**
	 * Assert the shipping tax on each path.
	 *
	 * @param array<string, float> $expected Shipping tax by path.
	 * @param int[]|null           $products Product ids, or null for one $100 product.
	 */
	private function assert_shipping_tax( array $expected, ?array $products = null ) {
		$actual = array();
		foreach ( $this->order_on_every_path( $products ) as $when => $order ) {
			$actual[ $when ] = round( (float) $order->get_shipping_tax(), 2 );
		}
		$this->assertSame( $expected, $actual );
	}

	/**
	 * Rates a merchant unticks "Shipping" on, and what an order is taxed.
	 *
	 * @return array[]
	 */
	public function provide_unticked_rates() {
		return array(
			'none'  => array( array(), self::ALL_TICKED, array( 'City Tax', 'Special Tax', 'State Sales Tax' ) ),
			'State' => array( array( 'State Sales Tax' ), self::STATE_UNTICKED, array( 'City Tax', 'Special Tax' ) ),
			'all'   => array(
				array( 'City Tax', 'Special Tax', 'State Sales Tax' ),
				array(
					'City Tax'        => 4.0,
					'Special Tax'     => 0.4,
					'State Sales Tax' => 2.9,
				),
				array(),
			),
		);
	}

	/**
	 * @testdox A REST order leaves a rate with Shipping unticked off shipping, as checkout and Recalculate do.
	 *
	 * @dataProvider provide_unticked_rates
	 *
	 * @param string[] $unticked Names of the unticked rates.
	 * @param array    $expected Tax lines.
	 * @param string[] $shipping Names of the rates on shipping.
	 */
	public function test_unticked_rates_stay_off_shipping( array $unticked, array $expected, array $shipping ) {
		$this->rest_create();
		$this->untick_shipping( $unticked );

		$this->assert_same_on_every_path( $expected, $shipping );
	}

	/**
	 * @testdox A merchant's own rate for the ZIP code, with Shipping unticked, keeps its priority off shipping on a REST order too.
	 */
	public function test_unticked_merchant_rate_keeps_its_priority_off_shipping() {
		$merchant = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate_name'     => 'My local tax',
				'tax_rate_priority' => 4,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate'          => '5',
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $merchant, '81323;81327' );

		$this->assert_same_on_every_path( self::STATE_UNTICKED, array( 'City Tax', 'Special Tax' ) );
	}

	/**
	 * @testdox A REST edit that asks TaxJar again leaves an unticked rate off shipping.
	 */
	public function test_rest_edit_leaves_unticked_rate_off_shipping() {
		$order = $this->rest_create();
		$this->assert_taxed( self::ALL_TICKED, array( 'City Tax', 'Special Tax', 'State Sales Tax' ), $order, 'REST create' );
		$this->untick_shipping( array( 'State Sales Tax' ) );

		$this->start_new_request();
		$order = $this->rest_double_quantity( $order );

		$this->assert_taxed(
			array(
				'City Tax'        => 8.4,
				'Special Tax'     => 0.84,
				'State Sales Tax' => 5.8,
			),
			array( 'City Tax', 'Special Tax' ),
			$order,
			'REST edit'
		);
	}

	/**
	 * @testdox The payment page's lookup of an order TaxJar did not answer for leaves an unticked rate off shipping.
	 */
	public function test_payment_page_leaves_unticked_rate_off_shipping() {
		$this->rest_create();
		$this->untick_shipping( array( 'State Sales Tax' ) );

		$this->start_new_request();
		$this->taxjar_down = true;
		$order             = $this->rest_create();
		// The mocked request counts no failure, so the mark a failed lookup leaves is set here.
		$order->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', (string) $order->get_id() );
		$order->save();

		$this->start_new_request();
		$this->taxjar_down = false;
		$order             = wc_get_order( $order->get_id() );
		do_action( 'before_woocommerce_pay_form', $order, 'Pay for order', array() );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'TaxJar was asked and answered.' );
		$this->assert_taxed( self::STATE_UNTICKED, array( 'City Tax', 'Special Tax' ), $order, 'Payment page' );
	}

	/**
	 * @testdox Shipping TaxJar does not tax stays untaxed, whatever the Shipping boxes say.
	 */
	public function test_shipping_taxjar_does_not_tax_stays_untaxed() {
		$this->rest_create();
		$this->freight_taxable = false;

		$this->assert_same_on_every_path(
			array(
				'City Tax'        => 4.0,
				'Special Tax'     => 0.4,
				'State Sales Tax' => 2.9,
			),
			array()
		);
	}

	/**
	 * @testdox Shipping is taxed at the order's address when its first line is taxed at the store.
	 */
	public function test_shipping_follows_its_own_address_beside_a_line_taxed_at_the_store() {
		$this->set_store( 'US:CO', '80301', 'Boulder' );
		$this->rates_by_zip['80301'] = array(
			'city_tax_rate'        => 0.061,
			'state_sales_tax_rate' => 0.029,
		);
		$this->rest_create();
		$this->untick_shipping( array( 'State Sales Tax' ) );

		$this->start_new_request();
		$order = $this->rest_create( array( $this->product_taxed_at_the_store(), $this->product() ) );

		// 9% in Boulder and 7.3% in Dolores; 4.4% of the $10 shipping to Dolores.
		$this->assertEqualsWithDelta( 16.3, (float) $order->get_cart_tax(), 0.001 );
		$this->assertEqualsWithDelta( 0.44, (float) $order->get_shipping_tax(), 0.001 );
	}

	/**
	 * @testdox Shipping to a state TaxJar is not asked about gets no tax from a line taxed at the store.
	 */
	public function test_shipping_to_another_state_beside_a_line_taxed_at_the_store() {
		$this->address = array(
			'country'   => 'US',
			'state'     => 'TX',
			'postcode'  => '78701',
			'city'      => 'Austin',
			'address_1' => '1100 Congress Avenue',
		);

		$this->assert_shipping_tax(
			array(
				'Checkout'    => 0.0,
				'REST create' => 0.0,
				'Recalculate' => 0.0,
			),
			array( $this->product_taxed_at_the_store(), $this->product() )
		);
	}

	/**
	 * A Miami store shipping to Orlando. TaxJar answers 6.5% and that shipping is not taxable.
	 */
	private function sell_in_florida() {
		$this->set_store( 'US:FL', '33101', 'Miami' );
		$this->address         = array(
			'country'   => 'US',
			'state'     => 'FL',
			'postcode'  => '32801',
			'city'      => 'Orlando',
			'address_1' => '400 South Orange Avenue',
		);
		$this->rates           = array(
			'county_tax_rate'      => 0.005,
			'state_sales_tax_rate' => 0.06,
		);
		$this->freight_taxable = false;
	}

	/**
	 * Double the quantity of an order's product through the REST API.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order, from the database.
	 */
	private function rest_double_quantity( WC_Order $order ) {
		return $this->rest(
			'PUT',
			'/wc/v3/orders/' . $order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => current( $order->get_items() )->get_id(),
						'quantity' => 2,
						'total'    => '200.00',
						'subtotal' => '200.00',
					),
				),
			)
		);
	}

	/**
	 * Mark an order's product as shipped, with WooCommerce's order fulfillments.
	 *
	 * @param WC_Order $order Order.
	 */
	private function ship( WC_Order $order ) {
		update_option( 'woocommerce_feature_fulfillments_enabled', 'yes' );
		wc_get_container()->get( Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsController::class )->initialize_fulfillments();

		$fulfillment = new Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment();
		$fulfillment->set_props(
			array(
				'entity_type' => WC_Order::class,
				'entity_id'   => (string) $order->get_id(),
				'status'      => 'fulfilled',
			)
		);
		$fulfillment->set_items(
			array(
				array(
					'item_id' => current( $order->get_items() )->get_id(),
					'qty'     => 1,
				),
			)
		);
		$fulfillment->save();
	}

	/**
	 * Rates a merchant unticks "Shipping" on in Florida, and the tax on $10 shipping.
	 *
	 * @return array[]
	 */
	public function provide_florida_unticked_rates() {
		return array(
			'none'  => array( array(), 0.65 ),
			'State' => array( array( 'State Sales Tax' ), 0.05 ),
			'all'   => array( array( 'County Tax', 'State Sales Tax' ), 0.0 ),
		);
	}

	/**
	 * @testdox Florida shipping TaxJar does not tax is charged from the rate table on every path.
	 *
	 * @dataProvider provide_florida_unticked_rates
	 *
	 * @param string[] $unticked Names of the unticked rates.
	 * @param float    $tax      Shipping tax.
	 */
	public function test_florida_shipping_taxjar_does_not_tax( array $unticked, $tax ) {
		$this->sell_in_florida();
		$this->rest_create();
		$this->untick_shipping( $unticked );

		$this->assert_shipping_tax( array_fill_keys( array( 'Checkout', 'REST create', 'Recalculate' ), $tax ) );
	}

	/**
	 * @testdox The first order to a Florida address, with no saved rates yet, is charged tax on shipping.
	 *
	 * @testWith ["FL"]
	 *           ["Florida"]
	 *
	 * @param string $state State, as the request sends it.
	 */
	public function test_first_rest_order_to_a_florida_address( $state ) {
		$this->sell_in_florida();
		$this->address['state'] = $state;

		$order = $this->rest_create();
		$this->assertEqualsWithDelta( 0.65, (float) $order->get_shipping_tax(), 0.001 );
		$this->assertEqualsWithDelta( 7.15, (float) $order->get_total_tax(), 0.001 );
		$this->assertEqualsWithDelta( 117.15, (float) $order->get_total(), 0.001 );
	}

	/**
	 * @testdox Florida shipping stays untaxed on an exempt order, and when the rule is turned off.
	 *
	 * @testWith [true, 0]
	 *           [false, 6.5]
	 *
	 * @param bool  $exempt Whether the order is exempt. If not, the rule is off.
	 * @param float $tax    The order's tax.
	 */
	public function test_florida_shipping_stays_untaxed( $exempt, $tax ) {
		$this->sell_in_florida();
		$this->rest_create();
		$extra = array();
		if ( $exempt ) {
			$extra['meta_data'] = array(
				array(
					'key'   => 'is_vat_exempt',
					'value' => 'yes',
				),
			);
		} else {
			add_filter( 'woocommerce_taxjar_enable_florida_shipping_tax', '__return_false' );
		}

		$this->start_new_request();
		$order = $this->rest_create( null, $extra );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001 );
		$this->assertEqualsWithDelta( $tax, (float) $order->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox Each shipping line of a Florida order is taxed on its own amount.
	 *
	 * @testWith [["10.00", "20.00"], 1.95]
	 *           [["0.00"], 0]
	 *
	 * @param string[] $amounts Shipping lines.
	 * @param float    $tax     Shipping tax.
	 */
	public function test_florida_shipping_lines( array $amounts, $tax ) {
		$this->sell_in_florida();
		$lines = array();
		foreach ( $amounts as $amount ) {
			$lines[] = array(
				'method_id'    => 'flat_rate',
				'method_title' => 'Flat rate',
				'total'        => $amount,
			);
		}

		$order = $this->rest_create( null, array( 'shipping_lines' => $lines ) );
		$this->assertEqualsWithDelta( $tax, (float) $order->get_shipping_tax(), 0.001 );
	}

	/**
	 * @testdox Shipping based on the cart items' tax class uses the class of the order's only product.
	 */
	public function test_florida_shipping_in_the_class_of_the_items() {
		$this->sell_in_florida();
		add_filter(
			'pre_option_woocommerce_shipping_tax_class',
			static function () {
				return 'inherit';
			}
		);
		$product = wc_get_product( $this->product() );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		// There are no Standard rows, so only the Reduced rate rows can give this tax.
		$this->assert_shipping_tax( array_fill_keys( array( 'Checkout', 'REST create', 'Recalculate' ), 0.65 ), array( $product->get_id() ) );
		$classes = array_map(
			static function ( $id ) {
				return WC_Tax::_get_tax_rate( $id )['tax_rate_class'];
			},
			array_values( $this->row_ids() )
		);
		$this->assertSame( array( 'reduced-rate' ), array_values( array_unique( $classes ) ) );
	}

	/**
	 * Tax classes of an order's products, and the tax on $10 shipping.
	 *
	 * @return array[]
	 */
	public function provide_tax_classes_of_products() {
		return array(
			'Standard after another class'          => array( array( 'reduced-rate', '' ), 0.75 ),
			'two others, not in the settings order' => array( array( 'special-rate', 'reduced-rate' ), 0.85 ),
		);
	}

	/**
	 * @testdox Shipping based on the cart items uses Standard, or the first class in the settings that a product has.
	 *
	 * @dataProvider provide_tax_classes_of_products
	 *
	 * @param string[] $classes Tax class of each product.
	 * @param float    $tax     Shipping tax.
	 */
	public function test_florida_shipping_with_products_in_several_classes( array $classes, $tax ) {
		$this->sell_in_florida();
		add_filter(
			'pre_option_woocommerce_shipping_tax_class',
			static function () {
				return 'inherit';
			}
		);
		WC_Tax::create_tax_class( 'Special rate', 'special-rate' );

		// The merchant's own rate on top of 6.5%, another one in each class.
		foreach ( array(
			''             => '1.0000',
			'reduced-rate' => '2.0000',
			'special-rate' => '3.0000',
		) as $class => $rate ) {
			$rate_id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'FL',
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'Own',
					'tax_rate_priority' => 9,
					'tax_rate_shipping' => 1,
					'tax_rate_class'    => $class,
				)
			);
			WC_Tax::_update_tax_rate_postcodes( $rate_id, '32801' );
		}

		$products = array();
		foreach ( $classes as $class ) {
			$product = wc_get_product( $this->product() );
			$product->set_tax_class( $class );
			$products[] = $product->save();
		}

		$this->assert_shipping_tax( array_fill_keys( array( 'Checkout', 'REST create', 'Recalculate' ), $tax ), $products );
	}

	/**
	 * @testdox Florida shipping is taxed when an exempt product comes before a taxed one in the same tax class.
	 */
	public function test_florida_shipping_with_an_exempt_product_before_a_taxed_one_in_its_class() {
		$this->sell_in_florida();
		// Saves the rates.
		$this->rest_create();

		$taxed = wc_get_product( $this->exempt_product() );
		$taxed->set_regular_price( '150' );
		$taxed->save();

		$this->assert_shipping_tax( array_fill_keys( array( 'Checkout', 'REST create', 'Recalculate' ), 0.65 ), array( $this->exempt_product(), $taxed->get_id() ) );
	}

	/**
	 * @testdox A REST edit of a Florida order made at checkout keeps its shipping tax.
	 */
	public function test_rest_edit_keeps_florida_shipping_tax_of_a_checkout_order() {
		$this->sell_in_florida();
		$order = $this->checkout();
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		$this->assertEqualsWithDelta( 0.65, (float) $order->get_shipping_tax(), 0.001, 'Checkout' );

		$this->start_new_request();
		$order = $this->rest_double_quantity( $order );
		$this->assertEqualsWithDelta( 13.0, (float) $order->get_cart_tax(), 0.001, 'The edit was taxed.' );
		$this->assertEqualsWithDelta( 0.65, (float) $order->get_shipping_tax(), 0.001, 'REST edit' );
	}

	/**
	 * @testdox An edit adds the shipping tax a Florida order was not charged, but not when it is paid, shipped or refunded.
	 *
	 * @testWith ["unpaid", 0.65, 13.65]
	 *           ["paid", 0, 6.5]
	 *           ["shipped", 0, 6.5]
	 *           ["refunded", 0, 6.5]
	 *
	 * @param string $state        What happened to the order.
	 * @param float  $shipping_tax Shipping tax after the edit.
	 * @param float  $tax          The order's tax after the edit.
	 */
	public function test_locked_florida_order_keeps_its_tax( $state, $shipping_tax, $tax ) {
		$this->sell_in_florida();
		// Saves the rates with Shipping ticked.
		$this->rest_create();
		// Charged no shipping tax, as REST orders were before.
		add_filter( 'woocommerce_taxjar_enable_florida_shipping_tax', '__return_false' );
		$order = $this->rest_create();
		remove_filter( 'woocommerce_taxjar_enable_florida_shipping_tax', '__return_false' );

		if ( 'paid' === $state ) {
			$order->set_date_paid( time() );
			$order->save();
		} elseif ( 'shipped' === $state ) {
			$this->ship( $order );
		} elseif ( 'refunded' === $state ) {
			wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => 5,
				)
			);
		}

		$this->start_new_request();
		$order = $this->rest_double_quantity( wc_get_order( $order->get_id() ) );
		$this->assertEqualsWithDelta( $shipping_tax, (float) $order->get_shipping_tax(), 0.001 );
		$this->assertEqualsWithDelta( $tax, (float) $order->get_total_tax(), 0.001 );
	}

	/**
	 * Answers that leave shipping to the rate table, and the shipping tax of a REST order.
	 *
	 * @return array[]
	 */
	public function provide_orders_with_exempt_products() {
		return array(
			'Florida, only exempt'               => array( 'florida', false, 0.0 ),
			'Florida, exempt and taxable'        => array( 'florida', true, 0.65 ),
			'no shipping rates, only exempt'     => array( 'no shipping rates', false, 0.0 ),
			'no shipping rates, with taxable'    => array( 'no shipping rates', true, 0.73 ),
			// As before: the rates TaxJar answered for shipping.
			'shipping class, only exempt'        => array( 'shipping class', false, 0.73 ),
			'shipping class, exempt and taxable' => array( 'shipping class', true, 0.2 ),
		);
	}

	/**
	 * @testdox Shipping of a REST order is taxed from the rate table only when a product is taxed.
	 *
	 * @dataProvider provide_orders_with_exempt_products
	 *
	 * @param string $answer       Why the answer leaves shipping to the rate table.
	 * @param bool   $with_taxable Whether the order also has a taxable product.
	 * @param float  $tax          Shipping tax.
	 */
	public function test_shipping_of_exempt_products( $answer, $with_taxable, $tax ) {
		if ( 'florida' === $answer ) {
			$this->sell_in_florida();
		} elseif ( 'shipping class' === $answer ) {
			$this->give_shipping_its_own_class();
		}
		// Saves the rates.
		$this->rest_create();
		$this->shipping_breakdown = 'no shipping rates' !== $answer;

		$products = array( $this->exempt_product() );
		if ( $with_taxable ) {
			$products[] = $this->product();
		}

		$this->start_new_request();
		$this->assertEqualsWithDelta( $tax, (float) $this->rest_create( $products )->get_shipping_tax(), 0.001 );
	}

	/**
	 * @testdox Florida shipping is taxed on a REST order with a product discounted to $0, as at checkout.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $with_exempt Whether the order also has an exempt product.
	 */
	public function test_florida_shipping_of_a_product_discounted_to_zero( $with_exempt ) {
		$this->sell_in_florida();
		// Saves the rates.
		$this->rest_create();

		$line_items = array(
			array(
				'product_id' => $this->product(),
				'quantity'   => 1,
				'subtotal'   => '100.00',
				'total'      => '0.00',
			),
		);
		if ( $with_exempt ) {
			array_unshift(
				$line_items,
				array(
					'product_id' => $this->exempt_product(),
					'quantity'   => 1,
				)
			);
		}

		$this->start_new_request();
		$order = $this->rest_create( null, array( 'line_items' => $line_items ) );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_cart_tax(), 0.001 );
		$this->assertEqualsWithDelta( 0.65, (float) $order->get_shipping_tax(), 0.001, 'REST create' );

		$this->start_new_request();
		$this->assertEqualsWithDelta( 0.65, (float) $this->recalculate( $order )->get_shipping_tax(), 0.001, 'Recalculate' );
	}

	/**
	 * @testdox The payment page's lookup charges tax on Florida shipping.
	 */
	public function test_payment_page_charges_florida_shipping() {
		$this->sell_in_florida();
		$this->taxjar_down = true;
		$order             = $this->rest_create();
		$order->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', (string) $order->get_id() );
		$order->save();

		$this->start_new_request();
		$this->taxjar_down = false;
		do_action( 'before_woocommerce_pay_form', wc_get_order( $order->get_id() ), 'Pay for order', array() );

		$this->assertEqualsWithDelta( 0.65, (float) wc_get_order( $order->get_id() )->get_shipping_tax(), 0.001 );
	}

	/**
	 * @testdox An order loaded again between its taxes and its totals is charged tax on Florida shipping.
	 */
	public function test_order_loaded_again_before_its_totals() {
		$this->sell_in_florida();
		$this->taxjar_down = true;
		$order             = $this->rest_create();
		$this->taxjar_down = false;

		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$order->set_shipping_postcode( '32803' );
		$order->calculate_taxes();

		$again = wc_get_order( $order->get_id() );
		$again->calculate_totals( false );

		$this->assertEqualsWithDelta( 6.5, (float) $again->get_cart_tax(), 0.001, 'TaxJar was asked.' );
		$this->assertEqualsWithDelta( 0.65, (float) $again->get_shipping_tax(), 0.001 );
	}

	/**
	 * @testdox A taxable answer that names no shipping rates leaves shipping to the rate table on every path.
	 */
	public function test_taxable_answer_without_shipping_rates() {
		$this->shipping_breakdown = false;

		$this->assert_shipping_tax( array_fill_keys( array( 'Checkout', 'REST create', 'Recalculate' ), 0.73 ) );
	}

	/**
	 * Tax shipping in the Reduced rate class, at 2%.
	 */
	private function give_shipping_its_own_class() {
		// The plugin sets the option back on every load, so only a filter keeps a class.
		add_filter(
			'pre_option_woocommerce_shipping_tax_class',
			static function () {
				return 'reduced-rate';
			}
		);
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate_name'     => 'Reduced',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => '2',
				'tax_rate_class'    => 'reduced-rate',
			)
		);
	}

	/**
	 * @testdox A shipping tax class of its own is charged from the rate table on every path.
	 */
	public function test_shipping_tax_class_of_its_own() {
		$this->give_shipping_its_own_class();

		$this->assert_shipping_tax(
			array(
				'Checkout'    => 0.2,
				'REST create' => 0.2,
				'Recalculate' => 0.2,
			)
		);
	}

	/**
	 * @testdox A percentage the merchant edited is set back by the lookup, so it changes no path's shipping tax.
	 */
	public function test_edited_percentage_does_not_change_shipping_tax() {
		$this->rest_create();
		WC_Tax::_update_tax_rate( $this->row_ids()['State Sales Tax'], array( 'tax_rate' => '9.0000' ) );

		$this->start_new_request();
		$this->assert_taxed( self::ALL_TICKED, array( 'City Tax', 'Special Tax', 'State Sales Tax' ), $this->rest_create(), 'REST create' );
	}

	/**
	 * @testdox A compound rate is charged on shipping as on Recalculate, with another rate unticked.
	 */
	public function test_compound_rate_beside_an_unticked_rate() {
		$this->rest_create();
		WC_Tax::_update_tax_rate( $this->row_ids()['State Sales Tax'], array( 'tax_rate_compound' => 1 ) );
		$this->untick_shipping( array( 'Special Tax' ) );

		// State is 2.9% of $104.40 and of $10.40: 3.0276 + 0.3016.
		$this->assert_same_on_every_path(
			array(
				'City Tax'        => 4.4,
				'Special Tax'     => 0.4,
				'State Sales Tax' => 3.33,
			),
			array( 'City Tax', 'State Sales Tax' )
		);
	}

	/**
	 * @testdox An overridden rate is charged on shipping although a rate it replaces is unticked.
	 */
	public function test_overridden_rate_is_charged_on_shipping() {
		$this->rest_create();
		$this->untick_shipping( array( 'State Sales Tax' ) );
		add_filter(
			'woocommerce_services_override_tax_rate',
			static function () {
				return 0.01;
			}
		);

		$this->assert_same_on_every_path( array( 'Country Tax' => 1.1 ), array( 'Country Tax' ) );
	}
}
