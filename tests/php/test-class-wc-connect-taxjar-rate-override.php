<?php
/**
 * Tests for the tax an overridden rate charges on each way to tax an order.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Rate_Override
 *
 * The rate returned by the `woocommerce_services_override_tax_rate` filter replaces the
 * whole rate TaxJar answered (WOOTAX-527). Since 3.2.0 it was saved as one more rate, a
 * Country Tax beside City, County, Special and State: 1% charged 8.3% for a 7.3% address,
 * and 0% charged 7.3% on every order taxed from the itemized rates.
 *
 * The store is in Dolores, CO 81323: City 4%, County 0%, Special 0.4%, State 2.9%. Shipping
 * is taxed. The integration is registered with init(), as on a store, and only the
 * request to TaxJar is replaced.
 */
class WP_Test_WC_Connect_TaxJar_Rate_Override extends WC_Unit_Test_Case {

	private const DOLORES = array(
		'city_tax_rate'        => 0.04,
		'county_tax_rate'      => 0.0,
		'special_tax_rate'     => 0.004,
		'state_sales_tax_rate' => 0.029,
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
	 * Id of a product TaxJar answers as exempt.
	 *
	 * @var int
	 */
	private $exempt_product_id = 0;

	/**
	 * Products created by a test.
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
	 * A Dolores store with automated taxes and an empty rate table.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();
		$this->rates             = self::DOLORES;
		$this->taxjar_down       = false;
		$this->freight_taxable   = true;
		$this->exempt_product_id = 0;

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
		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();
		$this->reset_rate_table();

		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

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
		$rate  = round( array_sum( $this->rates ), 6 );
		$lines = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$amount  = $line_item['unit_price'] * $line_item['quantity'] - $line_item['discount'];
			$exempt  = $this->exempt_product_id && 0 === strpos( $line_item['id'], $this->exempt_product_id . '-' );
			$lines[] = array_merge(
				$exempt ? array_fill_keys( array_keys( $this->rates ), 0.0 ) : $this->rates,
				array(
					'id'                => $line_item['id'],
					'combined_tax_rate' => $exempt ? 0.0 : $rate,
					'taxable_amount'    => $exempt ? 0.0 : $amount,
				)
			);
		}

		$shipping = array_merge( $this->rates, array( 'combined_tax_rate' => $rate ) );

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
						) + ( $this->freight_taxable ? array( 'shipping' => $shipping ) : array() ),
					),
				)
			),
		);
	}

	/**
	 * Override the rate, as a store's snippet does.
	 *
	 * @param mixed $rate Rate returned by the filter.
	 */
	private function override_rate( $rate ) {
		add_filter(
			'woocommerce_services_override_tax_rate',
			static function () use ( $rate ) {
				return $rate;
			}
		);
	}

	/**
	 * A product.
	 *
	 * @param string $price     Price.
	 * @param string $tax_class Tax class.
	 * @return WC_Product
	 */
	private function product( $price = '100', $tax_class = '' ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->set_tax_class( $tax_class );
		$product->save();
		$this->products[] = $product;

		return $product;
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
	 * Create an order with a $100 product and $10 shipping through the REST API.
	 *
	 * @param array $more Body keys to add or replace.
	 * @return WC_Order
	 */
	private function rest_create( array $more = array() ) {
		$address = array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '81323',
			'city'      => 'Dolores',
			'address_1' => '1000 Railroad Avenue N',
		);

		return $this->rest(
			'POST',
			'/wc/v3/orders',
			array_merge(
				array(
					'billing'        => $address,
					'shipping'       => $address,
					'line_items'     => array(
						array(
							'product_id' => $this->product()->get_id(),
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
				$more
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
	 * Total a cart with a $100 product and $10 shipping, and place the order.
	 *
	 * @return WC_Order
	 */
	private function checkout() {
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';

		WC()->customer->set_billing_location( 'US', 'CO', '81323', 'Dolores' );
		WC()->customer->set_shipping_location( 'US', 'CO', '81323', 'Dolores' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$address = array(
			'country'  => 'US',
			'state'    => 'CO',
			'postcode' => '81323',
			'city'     => 'Dolores',
		);
		$data    = array(
			'billing_email'  => 'a@example.com',
			'payment_method' => 'bacs',
		);
		foreach ( $address as $key => $value ) {
			$data[ 'billing_' . $key ]  = $value;
			$data[ 'shipping_' . $key ] = $value;
		}
		$order_id = WC()->checkout()->create_order( $data );
		$this->assertIsInt( $order_id );

		return wc_get_order( $order_id );
	}

	/**
	 * Look up a line for an address, as every way to tax an order does.
	 *
	 * @param array $address Address in the `to_*` shape.
	 * @return array
	 */
	private function look_up( array $address ) {
		$taxes = $this->integration->calculate_tax(
			array_merge(
				array(
					'to_street'       => '1 Main St',
					'shipping_amount' => 10,
					'line_items'      => array(
						array(
							'id'               => $this->product()->get_id() . '-abc-0',
							'quantity'         => 1,
							'product_tax_code' => '',
							'unit_price'       => 100.0,
							'discount'         => 0,
						),
					),
				),
				$address
			)
		);
		$this->assertIsArray( $taxes );

		return $taxes;
	}

	/**
	 * Save rows for Dolores as a lookup before this change did.
	 *
	 * @param array $percents Percentages by row name.
	 * @return int[] Row ids, by name.
	 */
	private function save_rows( array $percents ) {
		$ids      = array();
		$priority = 1;
		foreach ( $percents as $name => $percent ) {
			if ( null !== $percent ) {
				$ids[ $name ] = $this->integration->create_or_update_tax_rate(
					array(
						'to_country' => 'US',
						'to_state'   => 'CO',
						'to_zip'     => '81323',
						'to_city'    => 'Dolores',
						'from_state' => 'CO',
					),
					$percent,
					'',
					1,
					$priority,
					'MONTEZUMA DOLORES : ' . $name
				);
			}
			++$priority;
		}

		return $ids;
	}

	/**
	 * The rows trunk saved for a 1% override: TaxJar's, and the Country row beside them.
	 *
	 * @return int[] Row ids, by name.
	 */
	private function save_added_on_top_rows() {
		return $this->save_rows(
			array(
				'City Tax'        => 4.0,
				'County Tax'      => null,
				'Special Tax'     => 0.4,
				'State Sales Tax' => 2.9,
				'Country Tax'     => 1.0,
			)
		);
	}

	/**
	 * Place an order as another customer at the same address, whose rate is overridden.
	 *
	 * @param float $rate Rate returned by the filter.
	 */
	private function as_another_customer( $rate ) {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		$this->start_new_request();
		$this->override_rate( $rate );
		$this->assertEqualsWithDelta( 110 * $rate, (float) $this->rest_create()->get_total_tax(), 0.001, 'The override was not charged.' );
		remove_all_filters( 'woocommerce_services_override_tax_rate' );
	}

	/**
	 * Refund a part of every line of an order, with its taxes, as the order screen does.
	 *
	 * @param WC_Order $order Order.
	 * @param float    $part  Part, from 0 to 1.
	 * @return WC_Order_Refund
	 */
	private function refund( WC_Order $order, $part ) {
		$items = array();
		foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $id => $item ) {
			$items[ $id ] = array(
				'qty'          => 0,
				'refund_total' => $part * (float) $item->get_total(),
				'refund_tax'   => array_map(
					static function ( $tax ) use ( $part ) {
						return $part * (float) $tax;
					},
					$item->get_taxes()['total']
				),
			);
		}

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => wc_format_decimal( $part * (float) $order->get_total(), 2 ),
				'line_items' => $items,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, is_wp_error( $refund ) ? $refund->get_error_message() : '' );

		return wc_get_order( $refund->get_id() );
	}

	/**
	 * The rate id and code of each of an order's tax lines.
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 * @return array<int, string>
	 */
	private static function rate_codes( $order ) {
		$codes = array();
		foreach ( $order->get_taxes() as $tax ) {
			$codes[ $tax->get_rate_id() ] = $tax->get_rate_code();
		}

		return $codes;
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
	 * Percentages in the rate table, by "priority name".
	 *
	 * @return array<string, float>
	 */
	private function table() {
		global $wpdb;
		$rows  = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_priority, tax_rate_id" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$table = array();
		foreach ( $rows as $row ) {
			$table[ $row->tax_rate_priority . ' ' . $row->tax_rate_name ] = (float) $row->tax_rate;
		}

		return $table;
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
	 * Overrides, and the tax lines each gives an order with a $100 product and $10 shipping.
	 * The tax lines' labels leave out the county and city in the row's name.
	 *
	 * @return array[]
	 */
	public function provide_overrides() {
		$taxjar  = array(
			'City Tax'        => 4.4,
			'Special Tax'     => 0.44,
			'State Sales Tax' => 3.19,
		);
		$country = 'Country Tax';

		return array(
			'0'                         => array( 0, array() ),
			'1%'                        => array( 0.01, array( $country => 1.1 ) ),
			'above TaxJar\'s rate'      => array( 0.1, array( $country => 11.0 ) ),
			'a numeric string'          => array( '0.01', array( $country => 1.1 ) ),
			'null, as 0'                => array( null, array() ),
			'false, as 0'               => array( false, array() ),
			'TaxJar\'s rate'            => array( 0.073, $taxjar ),
			'TaxJar\'s rate, as string' => array( '0.073', $taxjar ),
			'a negative rate'           => array( -0.01, $taxjar ),
		);
	}

	/**
	 * @testdox The overridden rate is the whole tax on a REST order, on its update and on Recalculate.
	 *
	 * @dataProvider provide_overrides
	 *
	 * @param mixed $rate     Rate returned by the filter.
	 * @param array $expected Tax lines.
	 */
	public function test_override_on_rest_order_and_recalculate( $rate, array $expected ) {
		$this->override_rate( $rate );

		$order = $this->rest_create();
		$this->assertSame( $expected, self::tax_lines( $order ), 'REST create' );
		$this->assertEqualsWithDelta( array_sum( $expected ), (float) $order->get_total_tax(), 0.001 );
		$this->assertEqualsWithDelta( 110 + array_sum( $expected ), (float) $order->get_total(), 0.001 );

		$this->start_new_request();
		$order = $this->recalculate( $order );
		$this->assertSame( $expected, self::tax_lines( $order ), 'Recalculate' );

		$this->start_new_request();
		$item  = current( $order->get_items() );
		$order = $this->rest(
			'PUT',
			'/wc/v3/orders/' . $order->get_id(),
			array(
				'line_items' => array(
					array(
						'id'       => $item->get_id(),
						'quantity' => 1,
						'total'    => '210.00',
						'subtotal' => '210.00',
					),
				),
			)
		);
		// $220 taxed instead of $110.
		$doubled = array_map(
			static function ( $tax ) {
				return round( 2 * $tax, 2 );
			},
			$expected
		);
		$this->assertSame( $doubled, self::tax_lines( $order ), 'REST update' );
	}

	/**
	 * @testdox The overridden rate is the whole tax at checkout, and Recalculate leaves it.
	 *
	 * @dataProvider provide_overrides
	 *
	 * @param mixed $rate     Rate returned by the filter.
	 * @param array $expected Tax lines.
	 */
	public function test_override_at_checkout( $rate, array $expected ) {
		$this->override_rate( $rate );

		$order = $this->checkout();
		$this->assertSame( $expected, self::tax_lines( $order ), 'checkout' );
		$this->assertEqualsWithDelta( 110 + array_sum( $expected ), (float) $order->get_total(), 0.001 );

		$this->start_new_request();
		$this->assertSame( $expected, self::tax_lines( $this->recalculate( $order ) ), 'Recalculate' );
	}

	/**
	 * The rows are shared: a store can override the rate of some customers only.
	 *
	 * @testdox An override keeps the rates saved for the address's other customers, with a merchant's changes.
	 *
	 * @testWith [0]
	 *           [0.01]
	 *
	 * @param float $rate Rate of the customers with an override.
	 */
	public function test_override_for_some_customers_keeps_the_saved_rates( $rate ) {
		$this->checkout();
		$ids = $this->row_ids();
		$this->assertCount( 3, $ids );

		// The merchant unticks "Shipping" on the State rate.
		WC_Tax::_update_tax_rate( $ids['State Sales Tax'], array( 'tax_rate_shipping' => 0 ) );
		$expected = array(
			'City Tax'        => 4.4,
			'Special Tax'     => 0.44,
			'State Sales Tax' => 2.9,
		);

		for ( $i = 0; $i < 3; $i++ ) {
			$this->as_another_customer( $rate );

			$this->start_new_request();
			$this->assertSame( $expected, self::tax_lines( $this->checkout() ) );
			$this->assertSame( $ids, $this->row_ids() );
		}
	}

	/**
	 * @testdox After another customer's override, an earlier order recalculates and refunds under its own rates.
	 *
	 * @testWith [0]
	 *           [0.01]
	 *
	 * @param float $rate Rate of the other customer.
	 */
	public function test_override_for_another_customer_leaves_earlier_orders( $rate ) {
		$unpaid = $this->rest_create();
		$paid   = $this->rest_create();
		$paid->payment_complete();
		$lines = self::tax_lines( $paid );
		$codes = self::rate_codes( $paid );
		$this->assertCount( 3, $codes );

		$this->as_another_customer( $rate );

		$this->start_new_request();
		$unpaid = $this->recalculate( $unpaid );
		$this->assertSame( $lines, self::tax_lines( $unpaid ) );
		$this->assertSame( $codes, self::rate_codes( $unpaid ) );

		// The refund lines' names and codes are what the tax reports group by.
		$this->as_another_customer( $rate );
		$this->start_new_request();
		foreach ( array( 0.25, 0.75 ) as $part ) {
			$refund = $this->refund( $paid, $part );
			$this->assertSame( $codes, self::rate_codes( $refund ) );
			$this->assertSame( array_keys( $lines ), array_keys( self::tax_lines( $refund ) ) );
		}
		$this->assertEqualsWithDelta( 0.0, (float) wc_get_order( $paid->get_id() )->get_remaining_refund_amount(), 0.001 );
	}

	/**
	 * @testdox An order placed after another customer's override keeps the rates its cart showed.
	 *
	 * @testWith [0]
	 *           [0.01]
	 *
	 * @param float $rate Rate of the other customer.
	 */
	public function test_override_for_another_customer_during_checkout( $rate ) {
		$placed = $this->checkout();
		$this->as_another_customer( $rate );

		$this->start_new_request();
		$order = $this->checkout();

		$this->assertSame( self::tax_lines( $placed ), self::tax_lines( $order ) );
		$this->assertSame( self::rate_codes( $placed ), self::rate_codes( $order ) );
		foreach ( $order->get_taxes() as $tax ) {
			$this->assertNotEmpty( WC_Tax::_get_tax_rate( $tax->get_rate_id() ) );
		}
	}

	/**
	 * WooCommerce taxes a cart fee, and a fee on Recalculate, from the rate table, where the
	 * rows of the address's other customers stay.
	 *
	 * @testdox A fee is taxed at the overridden rate where TaxJar's rates were saved before.
	 *
	 * @testWith [0, true, 0.0]
	 *           [0.01, true, 1.2]
	 *           [0, false, 0.0]
	 *           [0.01, false, 1.1]
	 *
	 * @param float $rate            Rate returned by the filter.
	 * @param bool  $freight_taxable Whether TaxJar taxes shipping.
	 * @param float $expected        Tax on a $100 product, $10 shipping and a $10 fee.
	 */
	public function test_fee_is_taxed_at_the_overridden_rate( $rate, $freight_taxable, $expected ) {
		$this->freight_taxable = $freight_taxable;
		$this->save_added_on_top_rows();
		$this->override_rate( $rate );
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ) {
				$cart->add_fee( 'Handling', 10, true );
			}
		);

		$order = $this->checkout();
		$this->assertCount( 1, $order->get_fees() );
		$this->assertEqualsWithDelta( $expected, (float) $order->get_total_tax(), 0.001, 'checkout' );

		$this->start_new_request();
		$this->assertEqualsWithDelta( $expected, (float) $this->recalculate( $order )->get_total_tax(), 0.001, 'Recalculate' );
	}

	/**
	 * Only an override takes a saved rate off a fee. A 0% answer is about the product.
	 *
	 * @testdox Without an override, a fee beside a product answered at 0% is taxed at the saved rates.
	 */
	public function test_fee_keeps_the_saved_rates_without_an_override() {
		$this->rest_create();
		$this->start_new_request();
		$this->rates           = array_fill_keys( array_keys( self::DOLORES ), 0.0 );
		$this->freight_taxable = false;
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ) {
				$cart->add_fee( 'Handling', 10, true );
			}
		);

		$this->assertSame(
			array(
				'City Tax'        => 0.4,
				'Special Tax'     => 0.04,
				'State Sales Tax' => 0.29,
			),
			self::tax_lines( $this->checkout() )
		);
	}

	/**
	 * @testdox An order whose lookup fails is taxed at the last overridden rate where no other rate was saved.
	 */
	public function test_failed_lookup_uses_the_overridden_rate() {
		$this->override_rate( 0.01 );
		$this->rest_create();

		$this->start_new_request();
		$this->taxjar_down = true;

		$this->assertEqualsWithDelta( 1.1, (float) $this->rest_create()->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox Once the filter leaves the rate alone, the address has TaxJar's rates at their priorities, and no Country rate.
	 *
	 * @testWith [0]
	 *           [0.01]
	 *
	 * @param float $rate Rate returned by the filter before.
	 */
	public function test_taxjar_rates_come_back_without_the_override( $rate ) {
		$this->override_rate( $rate );
		$this->rest_create();

		remove_all_filters( 'woocommerce_services_override_tax_rate' );
		$this->start_new_request();

		$this->assertEqualsWithDelta( 8.03, (float) $this->rest_create()->get_total_tax(), 0.001 );
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->table()
		);
	}

	/**
	 * @testdox A filter that returns the rate it got changes no saved rate, and an exempt answer still leaves the rows.
	 */
	public function test_unchanged_rate_leaves_the_saved_rates() {
		$this->rest_create();
		$table = $this->table();
		$this->assertCount( 3, $table );

		add_filter(
			'woocommerce_services_override_tax_rate',
			static function ( $rate ) {
				return $rate;
			}
		);
		$this->start_new_request();
		$this->rest_create();
		$this->assertSame( $table, $this->table() );

		$this->rates = array_fill_keys( array_keys( self::DOLORES ), 0.0 );
		$this->start_new_request();
		$this->rest_create();
		$this->assertSame( $table, $this->table() );
	}

	/**
	 * @testdox The rates of a merchant and of other addresses stay, and a state-wide rate is not added to the override.
	 */
	public function test_override_leaves_other_rates() {
		$row       = array(
			'tax_rate_country'  => 'US',
			'tax_rate_state'    => 'CO',
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => 1,
			'tax_rate_class'    => '',
		);
		$state     = WC_Tax::_insert_tax_rate(
			$row + array(
				'tax_rate_name'     => 'My state tax',
				'tax_rate_priority' => 1,
				'tax_rate'          => 2,
			)
		);
		$other_zip = WC_Tax::_insert_tax_rate(
			$row + array(
				'tax_rate_name'     => 'MONTEZUMA DOLORES : City Tax',
				'tax_rate_priority' => 1,
				'tax_rate'          => 4,
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $other_zip, '81327' );
		WC_Tax::_update_tax_rate_cities( $other_zip, 'DOLORES' );
		$own_row = WC_Tax::_insert_tax_rate(
			$row + array(
				'tax_rate_name'     => 'My local tax',
				'tax_rate_priority' => 9,
				'tax_rate'          => 0.5,
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $own_row, '81323' );
		WC_Tax::_update_tax_rate_cities( $own_row, 'DOLORES' );

		$this->override_rate( 0.01 );
		$this->assertEqualsWithDelta( 1.1, (float) $this->rest_create()->get_total_tax(), 0.001 );

		foreach ( array( $state, $other_zip, $own_row ) as $id ) {
			$this->assertNotEmpty( WC_Tax::_get_tax_rate( $id ) );
		}

		// The state-wide rate would be added in an order taxed from the table.
		$rates = WC_Tax::find_rates(
			array(
				'country'  => 'US',
				'state'    => 'CO',
				'postcode' => '81323',
				'city'     => 'DOLORES',
			)
		);
		$this->assertEqualsWithDelta( 1.5, array_sum( wp_list_pluck( $rates, 'rate' ) ), 0.0001 );
		$this->assertContains( 'MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)', wp_list_pluck( $rates, 'label' ) );
	}

	/**
	 * @testdox A line TaxJar answers as exempt stays untaxed beside a line at the overridden rate.
	 */
	public function test_exempt_line_stays_untaxed() {
		$exempt                  = $this->product();
		$this->exempt_product_id = $exempt->get_id();
		$this->override_rate( 0.01 );

		$order = $this->rest_create(
			array(
				'line_items' => array(
					array(
						'product_id' => $exempt->get_id(),
						'quantity'   => 1,
					),
					array(
						'product_id' => $this->product()->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);
		$taxes = array_map( 'floatval', array_values( wp_list_pluck( array_map( static fn( $item ) => $item->get_data(), $order->get_items() ), 'total_tax' ) ) );

		$this->assertSame( array( 0.0, 1.0 ), $taxes );
	}

	/**
	 * @testdox The override replaces GST and PST in Canada, and leaves their rows to the address's other customers.
	 */
	public function test_override_in_canada() {
		$this->set_store( 'CA:BC', 'V6B 1A1', 'Vancouver' );
		$this->rates = array(
			'gst_tax_rate' => 0.05,
			'pst_tax_rate' => 0.07,
			'qst_tax_rate' => 0.0,
		);
		$address     = array(
			'to_country' => 'CA',
			'to_state'   => 'BC',
			'to_zip'     => 'V6B 1A1',
			'to_city'    => 'Vancouver',
		);

		$this->look_up( $address );
		$taxjar = array(
			'1 GST TAX' => 5.0,
			'2 PST TAX' => 7.0,
		);
		$this->assertSame( $taxjar, $this->table() );
		$ids = $this->row_ids();

		$this->override_rate( 0.01 );
		$this->start_new_request();
		$taxes = $this->look_up( $address );
		$this->assertSame(
			array( '4 COUNTRY TAX' ),
			array_map(
				static function ( $id ) {
					$row = WC_Tax::_get_tax_rate( $id );
					return $row['tax_rate_priority'] . ' ' . $row['tax_rate_name'];
				},
				array_values( current( $taxes['rate_ids'] ) )
			)
		);

		remove_all_filters( 'woocommerce_services_override_tax_rate' );
		$this->start_new_request();
		$this->look_up( $address );
		$this->assertSame( $taxjar, $this->table() );
		$this->assertSame( $ids, $this->row_ids() );
	}

	/**
	 * @testdox In a VAT country the override is the VAT rate, as before.
	 */
	public function test_override_in_a_vat_country() {
		$this->set_store( 'DE:DE-BE', '10115', 'Berlin' );
		$this->rates = array( 'country_tax_rate' => 0.21 );
		$this->override_rate( 0.19 );

		$this->look_up(
			array(
				'to_country' => 'DE',
				'to_state'   => 'DE-BE',
				'to_zip'     => '10115',
				'to_city'    => 'Berlin',
			)
		);

		$this->assertSame( array( '1 VAT' => 19.0 ), $this->table() );
	}

	/**
	 * @testdox With rates saved by tax area, an override leaves the rates the area's other addresses share.
	 */
	public function test_override_leaves_the_rates_of_a_tax_area() {
		add_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );
		$this->rest_create();
		$table = $this->table();
		$this->assertCount( 3, $table );

		$this->override_rate( 0 );
		$this->start_new_request();
		$this->assertEqualsWithDelta( 0.0, (float) $this->rest_create()->get_total_tax(), 0.001 );

		$this->assertSame( $table, $this->table() );
	}
}
