<?php
/**
 * Shipping tax lines after a TaxJar lookup, end to end.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Shipping_Tax_Lines
 *
 * Drives the cart, classic and block checkout order creation, and the admin
 * Recalculate through the same hooks init() registers, with TaxJar mocked the way
 * it answers live: a `breakdown.shipping` whenever freight is taxable (even when
 * the request carried no shipping amount), none when it is not.
 */
class WP_Test_WC_Connect_TaxJar_Shipping_Tax_Lines extends WC_Unit_Test_Case {

	/**
	 * Store and destination addresses per state, and TaxJar's answer there.
	 *
	 * Component order is the order TaxJar's breakdown lists them in, so it is the
	 * priority order the rows are written at.
	 *
	 * @var array
	 */
	private static $places = array(
		'MI' => array(
			'store'           => array( 'MI', '49855', 'Marquette', '1 Main St' ),
			'to'              => array( 'MI', '49841', 'Gwinn' ),
			'county'          => 'MARQUETTE',
			'components'      => array(
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.06,
			),
			'freight_taxable' => false,
		),
		'TX' => array(
			'store'           => array( 'TX', '78701', 'Austin', '100 Congress Ave' ),
			'to'              => array( 'TX', '78664', 'Round Rock' ),
			'county'          => 'WILLIAMSON',
			'components'      => array(
				'city_tax_rate'        => 0.01,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.01,
				'state_sales_tax_rate' => 0.0625,
			),
			'freight_taxable' => true,
		),
		'FL' => array(
			'store'           => array( 'FL', '33101', 'Miami', '1 Main St' ),
			'to'              => array( 'FL', '32801', 'Orlando' ),
			'county'          => 'ORANGE',
			'components'      => array(
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.005,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.06,
			),
			'freight_taxable' => false,
		),
		// Not a real place's answer: shipping taxable, but at a lower rate than the line.
		'XX' => array(
			'store'               => array( 'MI', '49855', 'Marquette', '1 Main St' ),
			'to'                  => array( 'MI', '49841', 'Gwinn' ),
			'county'              => 'MARQUETTE',
			'components'          => array(
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.06,
			),
			// Above 0%: a 0% rate is not stored, so it can't be what a row holds.
			'shipping_components' => array(
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.02,
			),
			'freight_taxable'     => true,
		),
		// Colorado, shipping not taxed. CO answers 2% (the issue's Reduced line), C4 4%.
		'CO' => array(
			'store'           => array( 'CO', '80202', 'Denver', '1 Main St' ),
			'to'              => array( 'CO', '80203', 'Denver' ),
			'county'          => 'DENVER',
			'components'      => array(
				'state_sales_tax_rate' => 0.02,
			),
			'freight_taxable' => false,
		),
		'C4' => array(
			'store'           => array( 'CO', '80202', 'Denver', '1 Main St' ),
			'to'              => array( 'CO', '80203', 'Denver' ),
			'county'          => 'DENVER',
			'components'      => array(
				'state_sales_tax_rate' => 0.04,
			),
			'freight_taxable' => false,
		),
		// Denver with its several rates: state 2.9%, city 4.81%, special district 1.1%.
		// Shipping not taxed.
		'DN' => array(
			'store'           => array( 'CO', '80202', 'Denver', '1 Main St' ),
			'to'              => array( 'CO', '80203', 'Denver' ),
			'county'          => 'DENVER',
			'components'      => array(
				'city_tax_rate'        => 0.0481,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.011,
				'state_sales_tax_rate' => 0.029,
			),
			'freight_taxable' => false,
		),
		// Not a real place's answer: 4%, and shipping taxed at 4% too.
		'S4' => array(
			'store'           => array( 'CO', '80202', 'Denver', '1 Main St' ),
			'to'              => array( 'CO', '80203', 'Denver' ),
			'county'          => 'DENVER',
			'components'      => array(
				'state_sales_tax_rate' => 0.04,
			),
			'freight_taxable' => true,
		),
		'NY' => array(
			'store'           => array( 'NY', '10001', 'New York', '350 5th Ave' ),
			'to'              => array( 'NY', '10001', 'New York' ),
			'county'          => 'NEW YORK',
			'components'      => array(
				'city_tax_rate'        => 0.04875,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.04,
			),
			'freight_taxable' => true,
		),
	);

	/**
	 * Integrations hooked by hook(), unhooked in tear_down().
	 *
	 * @var WC_Connect_TaxJar_Integration[]
	 */
	private $hooked = array();

	/**
	 * Products created by a test.
	 *
	 * @var WC_Product[]
	 */
	private $products = array();

	/**
	 * TaxJar requests the mocked integrations got.
	 *
	 * @var int
	 */
	private $taxjar_requests = 0;

	/**
	 * Load the classes under test.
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
	 * A cart with flat rate shipping, taxes on, an empty rate table.
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		update_option( 'woocommerce_tax_round_at_subtotal', 'no' );

		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
		WC()->session->set( 'shipping_for_package_0', null );
		WC()->customer->set_is_vat_exempt( false );

		// Look like a Store API checkout request, so calculate_totals() runs.
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';
	}

	/**
	 * Undo set_up() and every hook a test added.
	 */
	public function tear_down() {
		foreach ( $this->hooked as $integration ) {
			$this->unhook( $integration );
		}
		$this->hooked = array();

		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		remove_all_filters( 'woocommerce_tax_line_item_location' );
		remove_all_filters( 'woocommerce_cart_shipping_packages' );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'woocommerce_taxjar_enable_florida_shipping_tax' );
		remove_all_filters( 'woocommerce_shipping_prices_include_tax' );
		remove_all_filters( 'woocommerce_local_pickup_methods' );

		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', array() );
		foreach ( $this->products as $product ) {
			WC_Helper_Product::delete_product( $product->get_id() );
		}
		$this->products = array();

		delete_option( 'woocommerce_calc_taxes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		parent::tear_down();
	}

	/**
	 * An integration for a store in `$state`, with TaxJar answering as it does there.
	 *
	 * @param string $state   Key of self::$places.
	 * @param bool   $answers False to have every TaxJar request fail.
	 * @param array  $item_components Components for line items with a product tax
	 *                                code, when they differ from the general ones.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function taxjar( $state, $answers = true, array $item_components = array() ) {
		$place       = self::$places[ $state ];
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => $place['store'][0],
				'postcode' => $place['store'][1],
				'city'     => $place['store'][2],
				'street'   => $place['store'][3],
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) use ( $place, $answers, $item_components ) {
				++$this->taxjar_requests;
				if ( ! $answers ) {
					return false;
				}

				$body  = json_decode( $json, true );
				$lines = array();
				foreach ( $body['line_items'] ?? array() as $line_item ) {
					$components = ( '' !== (string) $line_item['product_tax_code'] && $item_components ) ? $item_components : $place['components'];
					$amount     = $line_item['unit_price'] * $line_item['quantity'] - $line_item['discount'];
					$lines[]    = array_merge(
						array(
							'id'                => $line_item['id'],
							'tax_collectable'   => round( $amount * array_sum( $components ), 2 ),
							'combined_tax_rate' => array_sum( $components ),
						),
						$components
					);
				}

				$breakdown = array( 'line_items' => $lines );

				// Live TaxJar returns this whenever freight is taxable, also for shipping 0.
				if ( $place['freight_taxable'] ) {
					$shipping_components   = $place['shipping_components'] ?? $place['components'];
					$breakdown['shipping'] = array_merge( array( 'combined_tax_rate' => array_sum( $shipping_components ) ), $shipping_components );
				}

				return array(
					'body' => wp_json_encode(
						array(
							'tax' => array(
								'rate'            => array_sum( $place['components'] ),
								'freight_taxable' => $place['freight_taxable'],
								'has_nexus'       => true,
								'jurisdictions'   => array(
									'county' => $place['county'],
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
	 * The hooks init() registers for the cart, checkout and admin paths.
	 *
	 * @return array[] [ hook, method, priority, accepted args ]
	 */
	private function hooks() {
		return array(
			array( 'woocommerce_after_calculate_totals', 'maybe_calculate_totals', 20, 1 ),
			array( 'woocommerce_before_save_order_items', 'calculate_backend_totals', 20, 1 ),
			array( 'woocommerce_order_before_calculate_taxes', 'preserve_order_taxes_on_recalculation', 10, 2 ),
			array( 'woocommerce_customer_taxable_address', 'append_base_address_to_customer_taxable_address', 10, 1 ),
			array( 'woocommerce_matched_rates', 'allow_street_address_for_matched_rates', 10, 2 ),
			array( 'woocommerce_cart_totals_get_item_tax_rates', 'override_cart_item_tax_rates', 10, 3 ),
			array( 'woocommerce_order_item_after_calculate_taxes', 'override_order_item_taxes', 10, 2 ),
			array( 'woocommerce_calc_shipping_tax', 'drop_untaxed_shipping_taxes', 10, 1 ),
			array( 'woocommerce_order_item_shipping_after_calculate_taxes', 'drop_untaxed_order_shipping_taxes', 10, 1 ),
			array( 'woocommerce_cart_totals_get_fees_from_cart_taxes', 'drop_untaxed_fee_taxes', 10, 1 ),
			array( 'woocommerce_order_item_after_calculate_taxes', 'drop_untaxed_order_fee_taxes', 10, 1 ),
			array( 'woocommerce_order_item_fee_after_calculate_taxes', 'drop_untaxed_order_fee_taxes', 10, 1 ),
			array( 'woocommerce_order_after_calculate_totals', 'record_no_tax_charged', 20, 2 ),
			array( 'woocommerce_order_before_calculate_taxes', 'remember_order_calculating_taxes', 5, 2 ),
			array( 'woocommerce_order_item_after_calculate_taxes', 'split_negative_fees_by_charged_taxes', 20, 1 ),
			array( 'woocommerce_order_item_fee_after_calculate_taxes', 'split_negative_fees_by_charged_taxes', 20, 1 ),
			array( 'woocommerce_order_item_shipping_after_calculate_taxes', 'split_negative_fees_by_charged_taxes', 30, 1 ),
			array( 'woocommerce_order_after_calculate_totals', 'forget_order_calculating_taxes', PHP_INT_MIN, 2 ),
			array( 'woocommerce_cart_calculate_fees', 'remember_cart_calculating_fees', PHP_INT_MIN, 1 ),
			array( 'woocommerce_cart_totals_get_fees_from_cart_taxes', 'split_cart_negative_fee_by_charged_taxes', 20, 2 ),
			array( 'woocommerce_checkout_create_order', 'record_no_tax_charged_at_checkout', 10, 1 ),
			// Registered by some versions of the fix only.
			array( 'woocommerce_order_item_shipping_after_calculate_taxes', 'override_order_shipping_taxes', 10, 2 ),
			array( 'woocommerce_calc_shipping_tax', 'override_cart_shipping_taxes', 10, 2 ),
		);
	}

	/**
	 * Register an integration's hooks the way init() does.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function hook( $integration ) {
		foreach ( $this->hooks() as $hook ) {
			if ( method_exists( $integration, $hook[1] ) ) {
				add_filter( $hook[0], array( $integration, $hook[1] ), $hook[2], $hook[3] );
			}
		}
		$this->hooked[] = $integration;

		return $integration;
	}

	/**
	 * Remove an integration's hooks.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration.
	 */
	private function unhook( $integration ) {
		foreach ( $this->hooks() as $hook ) {
			remove_filter( $hook[0], array( $integration, $hook[1] ), $hook[2] );
		}
		remove_all_actions( 'woocommerce_order_after_calculate_totals' );
	}

	/**
	 * A merchant row with no postcode or city for the whole state.
	 *
	 * @param string $state    State.
	 * @param float  $rate     Percent.
	 * @param int    $priority Priority.
	 * @return int Rate id.
	 */
	private function merchant_state_rate( $state, $rate, $priority ) {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $state,
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => (string) $rate,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Point the customer's billing and shipping address at a place.
	 *
	 * @param array $to [ state, postcode, city ].
	 */
	private function ship_to( array $to ) {
		list( $state, $postcode, $city ) = $to;

		WC()->customer->set_billing_location( 'US', $state, $postcode, $city );
		WC()->customer->set_shipping_location( 'US', $state, $postcode, $city );
		WC()->customer->set_billing_address_1( '1 Test St' );
		WC()->customer->set_shipping_address_1( '1 Test St' );
	}

	/**
	 * A $100 simple product.
	 *
	 * @param string $tax_class Tax class slug.
	 * @return WC_Product
	 */
	private function product( $tax_class = '' ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 100 );
		$product->set_tax_class( $tax_class );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * Put products in the cart and calculate it, as the Store API does.
	 *
	 * @param WC_Product[] $products Products.
	 */
	private function calculate_cart( array $products ) {
		WC()->cart->empty_cart();
		foreach ( $products as $product ) {
			WC()->cart->add_to_cart( $product->get_id(), 1 );
		}
		WC()->cart->calculate_totals();
	}

	/**
	 * Create the order from the cart, as classic checkout does.
	 *
	 * @return WC_Order
	 */
	private function classic_checkout_order() {
		$customer = WC()->customer;
		$order_id = WC()->checkout()->create_order(
			array(
				'billing_email'     => 'a@b.com',
				'payment_method'    => 'bacs',
				'billing_country'   => $customer->get_billing_country(),
				'billing_state'     => $customer->get_billing_state(),
				'billing_postcode'  => $customer->get_billing_postcode(),
				'billing_city'      => $customer->get_billing_city(),
				'shipping_country'  => $customer->get_shipping_country(),
				'shipping_state'    => $customer->get_shipping_state(),
				'shipping_postcode' => $customer->get_shipping_postcode(),
				'shipping_city'     => $customer->get_shipping_city(),
			)
		);
		$this->assertIsInt( $order_id, 'The order was not created.' );

		return wc_get_order( $order_id );
	}

	/**
	 * Press Recalculate on the order in a later request, as the admin screen does.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $state Store state, for a fresh integration.
	 * @param bool     $answers Whether TaxJar answers.
	 * @param callable $integration Builds the integration, when `$state`'s is not the one wanted.
	 * @return WC_Order
	 */
	private function admin_recalculate( $order, $state, $answers = true, $integration = null ) {
		foreach ( $this->hooked as $hooked ) {
			$this->unhook( $hooked );
		}
		$this->hooked = array();
		$this->hook( $integration ? $integration() : $this->taxjar( $state, $answers ) );

		$post = array(
			'order_id' => $order->get_id(),
			'country'  => $order->get_shipping_country(),
			'state'    => $order->get_shipping_state(),
			'postcode' => $order->get_shipping_postcode(),
			'city'     => $order->get_shipping_city(),
			'street'   => '1 Test St',
			'items'    => '',
		);

		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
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
	 * Rate ids of an order's tax items.
	 *
	 * @param WC_Order $order Order.
	 * @return int[]
	 */
	private function tax_item_rate_ids( $order ) {
		$ids = array();
		foreach ( $order->get_taxes() as $tax ) {
			$ids[] = (int) $tax->get_rate_id();
		}
		sort( $ids );

		return $ids;
	}

	/**
	 * Rate ids on the order's shipping lines.
	 *
	 * @param WC_Order $order Order.
	 * @return int[]
	 */
	private function shipping_line_rate_ids( $order ) {
		$ids = array();
		foreach ( $order->get_shipping_methods() as $shipping ) {
			$ids = array_merge( $ids, array_map( 'intval', array_keys( $shipping->get_taxes()['total'] ?? array() ) ) );
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Ids of rows named "... : Manual Rate Nullified (Automated Taxes)", the 0% rows a lookup adds beside a
	 * state-wide rate.
	 *
	 * @return int[]
	 */
	private function nullified_rate_ids() {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name LIKE '%Manual Rate Nullified (Automated Taxes)'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Assert an order carries no tax item or shipping tax for the 0% "Manual Rate Nullified"
	 * rows and none for the merchant's row.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $merchant Merchant rate id.
	 * @param string   $when     Where the order came from.
	 */
	private function assert_no_extra_tax_items( $order, $merchant, $when ) {
		$shadow = $this->nullified_rate_ids();

		$this->assertEmpty( array_intersect( $shadow, $this->tax_item_rate_ids( $order ) ), "$when: a Manual Rate Nullified tax item is on the order." );
		$this->assertEmpty( array_intersect( $shadow, $this->shipping_line_rate_ids( $order ) ), "$when: the shipping line references a Manual Rate Nullified row." );
		$this->assertNotContains( $merchant, $this->tax_item_rate_ids( $order ), "$when: the merchant's state-wide row was charged." );
	}

	/**
	 * Michigan does not tax shipping. A state-wide 6% at priority 5 gets a 0% row
	 * for Gwinn beside it. $100 + $10 shipping comes to $6.00 tax, and no order
	 * made from the cart, re-taxed at order creation, or recalculated from the admin
	 * carries a tax item for that 0% row.
	 */
	public function test_michigan_orders_carry_no_tax_item_for_the_zero_rate_row() {
		$merchant = $this->merchant_state_rate( 'MI', 6, 5 );
		$this->ship_to( self::$places['MI']['to'] );
		$this->hook( $this->taxjar( 'MI' ) );

		$this->calculate_cart( array( $this->product() ) );

		$this->assertCount( 1, $this->nullified_rate_ids(), 'The lookup should add one 0% row beside the state-wide rate.' );
		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
		$this->assertEmpty( array_intersect( $this->nullified_rate_ids(), array_keys( WC()->cart->get_shipping_taxes() ) ), 'Cart shipping taxes include the 0% row.' );

		$order = $this->classic_checkout_order();
		$this->assert_no_extra_tax_items( $order, $merchant, 'Classic checkout' );
		$this->assertEqualsWithDelta( 116.0, (float) $order->get_total(), 0.001 );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assert_no_extra_tax_items( $order, $merchant, 'Block checkout' );
		$this->assertEqualsWithDelta( 116.0, (float) $order->get_total(), 0.001 );

		$order = $this->admin_recalculate( $order, 'MI' );
		$this->assert_no_extra_tax_items( $order, $merchant, 'Recalculate' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001 );
	}

	/**
	 * Shipping taxable at a lower rate than a line in the same lookup. They share the
	 * Standard rows, and WooCommerce charges shipping what the row holds, so the rows keep
	 * shipping's 2%. $100 at 6% and $10 at 2% come to $6.20 tax at the cart, at checkout
	 * and on Recalculate, which all look the tax up.
	 *
	 * A later calculation with no lookup has only the rows, so it taxes the line at 2%
	 * too: $110 with $2.20 tax. That is the trade-off of rows holding shipping's answer.
	 */
	public function test_shipping_taxed_lower_than_a_line_pays_its_own_answer() {
		// What stores run; configure_tax_settings() writes it on every load.
		update_option( 'woocommerce_shipping_tax_class', '' );

		$this->ship_to( self::$places['XX']['to'] );
		$this->hook( $this->taxjar( 'XX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.2, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Classic checkout shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Classic checkout total' );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Block checkout shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Block checkout total' );

		$order = $this->admin_recalculate( $order, 'XX' );
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Recalculate total' );

		// A later request with no lookup, as a REST or app edit can be: only the rows are left.
		foreach ( $this->hooked as $integration ) {
			$this->unhook( $integration );
		}
		$this->hooked = array();
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Shipping tax with no lookup' );
		$this->assertEqualsWithDelta( 2.0, (float) $order->get_cart_tax(), 0.001, 'Line tax with no lookup' );
		$this->assertEqualsWithDelta( 112.2, (float) $order->get_total(), 0.001, 'Total with no lookup' );
	}

	/**
	 * A Michigan order has a tax item for the state only. TaxJar answers City, County and
	 * Special District at 0%, so nothing is taxed under them and the order has no tax
	 * line saying they applied. A 0% rate is not stored, so they get no rate row either.
	 */
	public function test_michigan_orders_have_no_tax_item_for_taxjar_zero_rate_components() {
		$this->ship_to( self::$places['MI']['to'] );
		$this->hook( $this->taxjar( 'MI' ) );

		$this->calculate_cart( array( $this->product() ) );
		$order = $this->classic_checkout_order();

		$amounts = array();
		foreach ( $order->get_taxes() as $tax ) {
			$amounts[ $tax->get_label() ] = (float) $tax->get_tax_total();
		}
		ksort( $amounts );

		$this->assertSame(
			array(
				'MARQUETTE GWINN : State Sales Tax' => 6.0,
			),
			$amounts
		);
	}

	/**
	 * Texas taxes shipping and answers County at 0%. Neither the product nor shipping
	 * gets a County tax, so the order has no County tax line, at checkout or after
	 * Recalculate.
	 */
	public function test_shipping_gets_no_tax_under_a_component_taxjar_answers_at_zero() {
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
		$this->assertCount( 3, WC()->cart->get_shipping_taxes(), 'Cart shipping taxes: City, Special and State' );
		$this->assertNotContains( 0.0, array_map( 'floatval', WC()->cart->get_shipping_taxes() ), 'No $0 shipping tax' );

		// Block checkout builds a new order from the cart and totals it before it has an id.
		$customer = WC()->customer;
		$block    = new WC_Order();
		$block->set_shipping_country( $customer->get_shipping_country() );
		$block->set_shipping_state( $customer->get_shipping_state() );
		$block->set_shipping_postcode( $customer->get_shipping_postcode() );
		$block->set_shipping_city( $customer->get_shipping_city() );
		WC()->checkout->create_order_line_items( $block, WC()->cart );
		WC()->checkout->create_order_shipping_lines( $block, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
		$block->calculate_totals();
		$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $block ), 'Block checkout' );
		$this->assertEqualsWithDelta( 0.83, (float) $block->get_shipping_tax(), 0.001, 'Block checkout shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $order ), 'Classic checkout' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.001, 'Classic checkout shipping tax' );

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $order ), 'Recalculate' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
	}

	/**
	 * Texas answers County at 0%. A taxable $5 fee is taxed from the rate rows, as
	 * shipping is, so it gets no County tax either: no County tax line at checkout
	 * (block and classic) or after Recalculate. The fee's tax is 8.25%, as before.
	 */
	public function test_fee_gets_no_tax_under_a_component_taxjar_answers_at_zero() {
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );
		$add_fee = static function ( $cart ) {
			$cart->add_fee( 'Handling', 5, true );
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fee );

		try {
			$this->calculate_cart( array( $this->product() ) );
			$fees = array_values( WC()->cart->get_fees() );
			$this->assertCount( 1, $fees );
			$this->assertEqualsWithDelta( 0.41, (float) $fees[0]->tax, 0.006, 'Cart fee tax' );
			$this->assertCount( 3, $fees[0]->tax_data, 'Cart fee taxes: City, Special and State' );

			// Block checkout builds a new order from the cart and totals it before it has an id.
			$customer = WC()->customer;
			$block    = new WC_Order();
			$block->set_shipping_country( $customer->get_shipping_country() );
			$block->set_shipping_state( $customer->get_shipping_state() );
			$block->set_shipping_postcode( $customer->get_shipping_postcode() );
			$block->set_shipping_city( $customer->get_shipping_city() );
			WC()->checkout->create_order_line_items( $block, WC()->cart );
			WC()->checkout->create_order_fee_lines( $block, WC()->cart );
			WC()->checkout->create_order_shipping_lines( $block, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
			$block->calculate_totals();
			$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $block ), 'Block checkout' );

			$order = $this->classic_checkout_order();
			$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $order ), 'Classic checkout' );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fee );
		}

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assertSame( array( 'City Tax', 'Special Tax', 'State Sales Tax' ), self::tax_item_names( $order ), 'Recalculate' );
		$fee_taxes = array_values( $order->get_fees() )[0]->get_taxes()['total'];
		$this->assertCount( 3, $fee_taxes, 'Fee taxes after Recalculate' );
		$this->assertEqualsWithDelta( 0.41, array_sum( array_map( 'floatval', $fee_taxes ) ), 0.006, 'Fee tax after Recalculate' );
	}

	/**
	 * A line set to $0 on the order screen, then Recalculate: it is not sent to TaxJar,
	 * because it has no price, and gets no tax. WooCommerce would tax it from the rate
	 * rows at $0 each, which adds a City, County and Special Tax line at $0. Set back to
	 * $100, it pays Michigan's 6% again.
	 *
	 * Without shipping, an order whose only line is $0 has nothing to send to TaxJar.
	 *
	 * @testWith [1]
	 *           [2]
	 *           [1, false]
	 *
	 * @param int  $lines    How many $100 lines the order has; the last one is set to $0.
	 * @param bool $shipping Whether the order keeps its shipping line.
	 */
	public function test_line_set_to_zero_on_the_order_screen_gets_no_zero_tax_lines( $lines, $shipping = true ) {
		$this->ship_to( self::$places['MI']['to'] );
		$this->hook( $this->taxjar( 'MI' ) );

		$this->calculate_cart( 2 === $lines ? array( $this->product(), $this->product() ) : array( $this->product() ) );
		$order = $this->classic_checkout_order();
		if ( ! $shipping ) {
			// As the order screen's delete icon does: the totals follow.
			foreach ( array_keys( $order->get_shipping_methods() ) as $shipping_id ) {
				$order->remove_item( $shipping_id );
			}
			$order->calculate_totals( false );
		}
		$items = array_values( $order->get_items() );
		$item  = $items[ $lines - 1 ];

		// The order screen saves the line's new cost before Recalculate.
		$item->set_subtotal( 0 );
		$item->set_total( 0 );
		$item->save();
		$order = $this->admin_recalculate( wc_get_order( $order->get_id() ), 'MI' );

		$this->assertSame( 2 === $lines ? array( 'State Sales Tax' ) : array(), self::tax_item_names( $order ), 'Tax lines with the line at $0' );
		$this->assertSame( array(), $order->get_item( $item->get_id() )->get_taxes()['total'], 'The $0 line' );
		// 6% of the other $100 line.
		$this->assertEqualsWithDelta( 2 === $lines ? 6.0 : 0.0, (float) $order->get_cart_tax(), 0.001, 'Cart tax with the line at $0' );

		$item = $order->get_item( $item->get_id() );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->save();
		$order = $this->admin_recalculate( wc_get_order( $order->get_id() ), 'MI' );

		$this->assertSame( array( 'State Sales Tax' ), self::tax_item_names( $order ), 'Tax lines with the line set back' );
		// 6% of each $100 line.
		$this->assertEqualsWithDelta( 6.0 * $lines, (float) $order->get_cart_tax(), 0.001, 'Cart tax with the line set back' );
	}

	/**
	 * The component names of an order's tax items, sorted.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private static function tax_item_names( $order ) {
		$names = array();
		foreach ( $order->get_taxes() as $tax ) {
			$names[] = preg_replace( '/^.* : /', '', $tax->get_label() );
		}
		sort( $names );

		return $names;
	}

	/**
	 * Texas taxes shipping. $100 + $10 at 8.25% is $8.25 + $0.83; the merchant's
	 * 6.25% at priority 5 is not added and no tax item is made for the 0% row.
	 */
	public function test_texas_taxes_shipping_at_the_looked_up_rate_only() {
		$merchant = $this->merchant_state_rate( 'TX', 6.25, 5 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assert_no_extra_tax_items( $order, $merchant, 'Classic checkout' );

		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assert_no_extra_tax_items( $order, $merchant, 'Block checkout' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Block checkout shipping tax' );

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assert_no_extra_tax_items( $order, $merchant, 'Recalculate' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 8.25, (float) $order->get_cart_tax(), 0.011, 'Recalculate item tax' );
	}

	/**
	 * Florida to Florida: TaxJar says freight is not taxable (no shipping breakdown),
	 * but the plugin writes the rows as shipping-taxable on purpose (the
	 * `woocommerce_taxjar_enable_florida_shipping_tax` filter). Shipping stays taxed at
	 * the rows' 6.5%: $0.65 on $10, at checkout and on Recalculate.
	 */
	public function test_florida_shipping_stays_taxed() {
		$this->ship_to( self::$places['FL']['to'] );
		$this->hook( $this->taxjar( 'FL' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 6.5, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.65, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$order->calculate_totals();
		$this->assertEqualsWithDelta( 0.65, (float) wc_get_order( $order->get_id() )->get_shipping_tax(), 0.001, 'Block checkout shipping tax' );

		$order = $this->admin_recalculate( wc_get_order( $order->get_id() ), 'FL' );
		$this->assertEqualsWithDelta( 0.65, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
	}

	/**
	 * A store taxing at the billing address: checkout sends TaxJar no shipping
	 * amount, but TaxJar still returns the shipping breakdown where freight is
	 * taxable. $10 shipping in New York City at 8.875% is $0.89.
	 */
	public function test_billing_based_store_still_taxes_shipping() {
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->ship_to( self::$places['NY']['to'] );
		$this->hook( $this->taxjar( 'NY' ) );

		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 8.88, (float) WC()->cart->get_cart_contents_tax(), 0.011, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.89, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
	}

	/**
	 * A product a plugin taxes at the store (a booking, say) beside one shipped out
	 * of state. The parcel leaves Texas, so shipping is not taxed; the store's
	 * shipping components must not be applied to it.
	 */
	public function test_shipping_out_of_state_is_not_taxed_at_the_store_rate() {
		$this->ship_to( array( 'OK', '73102', 'Oklahoma City' ) );
		$this->hook( $this->taxjar( 'TX' ) );

		$booking = $this->product();
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) use ( $booking ) {
				return $product->get_id() === $booking->get_id() ? 'base' : $location;
			},
			10,
			2
		);

		$this->calculate_cart( array( $booking, $this->product() ) );

		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.011, 'Only the booking is taxed, at the store.' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
	}

	/**
	 * The plugin leaves a row's Shipping checkbox as the merchant set it
	 * (create_or_update_tax_rate()). With shipping unticked on the Round Rock rows,
	 * shipping is not taxed, in the cart and on Recalculate.
	 */
	public function test_merchant_unticked_shipping_on_looked_up_rows_is_kept() {
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );
		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.011, 'Shipping is taxed before the change.' );

		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}woocommerce_tax_rates SET tax_rate_shipping = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->admin_recalculate( $this->classic_checkout_order(), 'TX' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
	}

	/**
	 * Unticking one of the town's own rows keeps only that rate off shipping. With the 1%
	 * city row unticked, $10 shipping in Round Rock is taxed at the other 7.25%: $0.73.
	 */
	public function test_one_own_row_unticked_keeps_only_that_rate_off_shipping() {
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );
		$this->calculate_cart( array( $this->product() ) );

		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}woocommerce_tax_rates SET tax_rate_shipping = 0 WHERE tax_rate_priority = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.73, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );

		$order = $this->admin_recalculate( $this->classic_checkout_order(), 'TX' );
		$this->assertEqualsWithDelta( 0.73, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
	}

	/**
	 * A shipping tax class the merchant chose keeps applying: shipping is taxed from
	 * that class's rows (here 5% for products with tax code 20010), not from the
	 * standard-rate shipping components.
	 */
	public function test_shipping_tax_class_setting_is_kept() {
		$created = WC_Tax::create_tax_class( 'Clothing 20010' );
		$slug    = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];
		update_option( 'woocommerce_shipping_tax_class', $slug );

		$this->ship_to( self::$places['TX']['to'] );
		$this->hook(
			$this->taxjar(
				'TX',
				true,
				array(
					'city_tax_rate'        => 0.0,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.0,
					'state_sales_tax_rate' => 0.05,
				)
			)
		);

		$this->calculate_cart( array( $this->product( $slug ) ) );

		$this->assertEqualsWithDelta( 5.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.5, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		WC_Tax::delete_tax_class_by( 'slug', $slug );
	}

	/**
	 * TaxJar unreachable for a town looked up before: WooCommerce taxes from the
	 * table, which gives the looked-up rate, and shipping carries no 0% row.
	 */
	public function test_unreachable_taxjar_leaves_the_table_result_without_the_zero_rate_row_on_shipping() {
		$merchant = $this->merchant_state_rate( 'MI', 6, 5 );
		$this->ship_to( self::$places['MI']['to'] );

		$this->hook( $this->taxjar( 'MI' ) );
		$this->calculate_cart( array( $this->product() ) );
		$this->unhook( $this->hooked[0] );
		$this->hooked = array();

		$this->hook( $this->taxjar( 'MI', false ) );
		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
		$this->assertEmpty( array_intersect( $this->nullified_rate_ids(), array_keys( WC()->cart->get_shipping_taxes() ) ), 'Cart shipping taxes include the 0% row.' );
		$this->assertArrayNotHasKey( $merchant, WC()->cart->get_cart_contents_taxes() );
	}

	/**
	 * A merchant row at priority 1, where TaxJar answers City at 0%. The 0% City rate is
	 * not stored, so a 0% row is added beside the merchant's for the town instead, and
	 * the order is taxed at TaxJar's State rate alone.
	 */
	public function test_merchant_rate_at_priority_one_is_unchanged() {
		$merchant = $this->merchant_state_rate( 'MI', 6, 1 );
		$this->ship_to( self::$places['MI']['to'] );
		$this->hook( $this->taxjar( 'MI' ) );

		$this->calculate_cart( array( $this->product() ) );

		$nullified = $this->nullified_rate_ids();
		$this->assertCount( 1, $nullified );
		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001 );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001 );

		$order = $this->classic_checkout_order();
		$this->assertNotContains( $merchant, $this->tax_item_rate_ids( $order ) );
		$this->assertNotContains( $nullified[0], $this->tax_item_rate_ids( $order ) );
		$this->assertCount( 1, $order->get_taxes() );
	}

	/**
	 * Two shipping packages are each taxed at the looked-up rate, with no 0% row.
	 *
	 * @testWith ["TX", 1.65]
	 *           ["MI", 0.0]
	 *
	 * @param string $state    Store state.
	 * @param float  $expected Shipping tax on two $10 packages.
	 */
	public function test_each_shipping_package_is_taxed_at_the_looked_up_rate( $state, $expected ) {
		$this->merchant_state_rate( $state, 6, 5 );
		$this->ship_to( self::$places[ $state ]['to'] );
		$this->hook( $this->taxjar( $state ) );

		add_filter(
			'woocommerce_cart_shipping_packages',
			function ( $packages ) {
				$split = array();
				foreach ( $packages[0]['contents'] as $key => $item ) {
					$split[] = array_merge(
						$packages[0],
						array(
							'contents'      => array( $key => $item ),
							'contents_cost' => $item['line_total'],
						)
					);
				}

				return $split;
			}
		);
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate', 'flat_rate' ) );

		$this->calculate_cart( array( $this->product(), $this->product() ) );

		$this->assertEqualsWithDelta( 20.0, (float) WC()->cart->get_shipping_total(), 0.001, 'Two packages at $10.' );
		$this->assertEqualsWithDelta( $expected, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
		$this->assertEmpty( array_intersect( $this->nullified_rate_ids(), array_keys( WC()->cart->get_shipping_taxes() ) ), 'Cart shipping taxes include the 0% row.' );
	}

	/**
	 * A merchant row limited to places, with Shipping ticked unless told otherwise.
	 *
	 * @param string $state     State.
	 * @param string $postcodes Postcodes, `;` separated.
	 * @param string $cities    Cities, `;` separated.
	 * @param float  $rate      Percent.
	 * @param int    $shipping  1 for Shipping ticked, 0 for unticked.
	 * @param int    $priority  Priority.
	 * @return int Rate id.
	 */
	private function merchant_local_rate( $state, $postcodes, $cities, $rate, $shipping = 1, $priority = 1 ) {
		$id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $state,
				'tax_rate_name'     => 'Merchant Local',
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => $shipping,
				'tax_rate'          => (string) $rate,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $id, $postcodes );
		WC_Tax::_update_tax_rate_cities( $id, $cities );

		return $id;
	}

	/**
	 * An integration for a New York store, with TaxJar answering Brooklyn as it does live
	 * (read 2026-11-03): clothing under $110 is exempt, and shipping is only taxable when
	 * something in the request is.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function taxjar_new_york_clothing() {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'NY',
				'postcode' => '10001',
				'city'     => 'New York',
				'street'   => '350 5th Ave',
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) {
				$body       = json_decode( $json, true );
				$taxed      = array(
					'city_tax_rate'        => 0.04875,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.0,
					'state_sales_tax_rate' => 0.04,
				);
				$lines      = array();
				$is_taxable = false;
				foreach ( $body['line_items'] as $line_item ) {
					$exempt     = in_array( (string) $line_item['product_tax_code'], array( '20010', '99999' ), true );
					$components = $exempt ? array_map( '__return_zero', $taxed ) : $taxed;
					$is_taxable = $is_taxable || ! $exempt;
					$lines[]    = array_merge(
						array(
							'id'                => $line_item['id'],
							'tax_collectable'   => round( $line_item['unit_price'] * $line_item['quantity'] * array_sum( $components ), 2 ),
							'combined_tax_rate' => array_sum( $components ),
						),
						$components
					);
				}

				$breakdown = array( 'line_items' => $lines );
				if ( $is_taxable ) {
					$breakdown['shipping'] = array_merge( array( 'combined_tax_rate' => array_sum( $taxed ) ), $taxed );
				}

				return array(
					'body' => wp_json_encode(
						array(
							'tax' => array(
								'rate'            => $is_taxable ? array_sum( $taxed ) : 0,
								'freight_taxable' => $is_taxable,
								'has_nexus'       => true,
								'jurisdictions'   => array(
									'county' => 'KINGS',
									'city'   => 'BROOKLYN',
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
	 * The rows a merchant can limit to a place, the way WOOTAX-396's three kinds rank.
	 *
	 * @return array[] [ postcodes, cities ]
	 */
	public function merchant_local_rows() {
		return array(
			'ZIP list'     => array( '49866;49849', '' ),
			'ZIP wildcard' => array( '49*', '' ),
			'city'         => array( '', 'NEGAUNEE' ),
		);
	}

	/**
	 * The steps on the ticket: $100 to Negaunee, MI, with a merchant's 6% row covering the
	 * town. Michigan does not tax shipping that is listed separately, so tax is $6.00 on
	 * the item and nothing on $10 shipping: $116.00, at checkout and on Recalculate.
	 *
	 * @dataProvider merchant_local_rows
	 *
	 * @param string $postcodes Postcodes of the merchant's row.
	 * @param string $cities    Cities of the merchant's row.
	 */
	public function test_merchant_local_row_does_not_tax_shipping_where_taxjar_does_not( $postcodes, $cities ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'MI', $postcodes, $cities, 6 );
		$this->ship_to( array( 'MI', '49866', 'Negaunee' ) );
		$this->hook( $this->taxjar( 'MI' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
		$this->assertEqualsWithDelta( 116.0, (float) WC()->cart->get_total( 'edit' ), 0.001, 'Cart total' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001, 'Classic checkout shipping tax' );
		$this->assertSame( array(), $this->shipping_line_rate_ids( $order ), 'Classic checkout shipping line' );
		$this->assertNotContains( $merchant, $this->tax_item_rate_ids( $order ), 'Classic checkout' );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001, 'Block checkout shipping tax' );
		$this->assertEqualsWithDelta( 116.0, (float) $order->get_total(), 0.001, 'Block checkout total' );

		$order = $this->admin_recalculate( $order, 'MI' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_cart_tax(), 0.001, 'Recalculate item tax' );
		$this->assertEqualsWithDelta( 116.0, (float) $order->get_total(), 0.001, 'Recalculate total' );
		$this->assertNotContains( $merchant, $this->tax_item_rate_ids( $order ), 'Recalculate' );
	}

	/**
	 * The merchant's row is not changed, and keeps taxing shipping for what no lookup
	 * covered: its other ZIP code when read from the table, and that ZIP code at checkout
	 * when TaxJar does not answer.
	 */
	public function test_merchant_local_row_still_taxes_shipping_where_no_lookup_answered() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'MI', '49866;49849', '', 6 );
		$this->ship_to( array( 'MI', '49866', 'Negaunee' ) );
		$this->hook( $this->taxjar( 'MI' ) );
		$this->calculate_cart( array( $this->product() ) );

		$row = WC_Tax::_get_tax_rate( $merchant );
		$this->assertSame( 'Merchant Local', $row['tax_rate_name'] );
		$this->assertEqualsWithDelta( 6.0, (float) $row['tax_rate'], 0.001 );
		$this->assertSame(
			array( $merchant ),
			array_keys(
				WC_Tax::find_shipping_rates(
					array(
						'country'  => 'US',
						'state'    => 'MI',
						'postcode' => '49849',
						'city'     => 'ISHPEMING',
					)
				)
			)
		);

		$this->unhook( $this->hooked[0] );
		$this->hooked = array();
		$this->ship_to( array( 'MI', '49849', 'Ishpeming' ) );
		$this->hook( $this->taxjar( 'MI', false ) );
		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 0.6, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
		$this->assertSame( array( $merchant ), array_keys( WC()->cart->get_shipping_taxes() ) );
	}

	/**
	 * Where TaxJar taxes shipping, it is TaxJar's rate that is charged, and not the
	 * merchant's 5% row covering the town: $10 at 8.25% is $0.83, at checkout and on
	 * Recalculate.
	 */
	public function test_merchant_local_row_does_not_replace_the_shipping_rate_taxjar_returned() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'TX', '78664;78665', '', 5 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
		$this->assertArrayNotHasKey( $merchant, WC()->cart->get_shipping_taxes() );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Classic checkout shipping tax' );
		$this->assertNotContains( $merchant, $this->shipping_line_rate_ids( $order ), 'Classic checkout' );

		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Block checkout shipping tax' );
		$this->assertNotContains( $merchant, $this->shipping_line_rate_ids( $order ), 'Block checkout' );

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
		$this->assertNotContains( $merchant, $this->shipping_line_rate_ids( $order ), 'Recalculate' );
	}

	/**
	 * Round Rock rows a merchant can limit to a place, the three kinds WOOTAX-396 ranks.
	 *
	 * @return array[] [ postcodes, cities ]
	 */
	public function round_rock_local_rows() {
		return array(
			'ZIP list'     => array( '78664;78665', '' ),
			'ZIP wildcard' => array( '786*', '' ),
			'city'         => array( '', 'ROUND ROCK' ),
		);
	}

	/**
	 * A merchant's row covering Round Rock with Shipping unticked, at the city's priority,
	 * keeps that priority off shipping, although TaxJar taxes it there. Shipping pays the
	 * other 7.25% TaxJar answered: $0.73 on $10. The items keep TaxJar's 8.25%: $100 and $10
	 * shipping come to $8.98 tax and $118.98, at checkout and on Recalculate.
	 *
	 * @dataProvider round_rock_local_rows
	 *
	 * @param string $postcodes Postcodes of the merchant's row.
	 * @param string $cities    Cities of the merchant's row.
	 */
	public function test_merchant_local_row_with_shipping_unticked_keeps_its_priority_off_shipping( $postcodes, $cities ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'TX', $postcodes, $cities, 5, 0 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.011, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.73, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
		$this->assertEqualsWithDelta( 118.98, (float) WC()->cart->get_total( 'edit' ), 0.011, 'Cart total' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.73, (float) $order->get_shipping_tax(), 0.011, 'Classic checkout shipping tax' );
		$this->assertNotContains( $merchant, $this->shipping_line_rate_ids( $order ), 'Classic checkout shipping line' );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.73, (float) $order->get_shipping_tax(), 0.011, 'Block checkout shipping tax' );
		$this->assertEqualsWithDelta( 118.98, (float) $order->get_total(), 0.011, 'Block checkout total' );

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assertEqualsWithDelta( 0.73, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 8.25, (float) $order->get_cart_tax(), 0.011, 'Recalculate item tax' );
		$this->assertNotContains( $merchant, $this->tax_item_rate_ids( $order ), 'Recalculate' );
	}

	/**
	 * A merchant's row at a priority the lookup doesn't write, such as a local tax added on
	 * top, takes no rate of ours. With its Shipping unticked, shipping still gets TaxJar's
	 * 8.25%: $0.83 on $10.
	 */
	public function test_merchant_local_row_on_top_with_shipping_unticked_keeps_taxjar_shipping_tax() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'TX', '78664;78665', '', 1, 0, 9 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );

		$order = $this->admin_recalculate( $this->classic_checkout_order(), 'TX' );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
	}

	/**
	 * The priorities the Round Rock lookup writes, one per component in TaxJar's order, and
	 * what $10 shipping pays when the component at that priority is left off: the sum of
	 * the other three of city 1%, county 0%, special 1% and state 6.25%.
	 *
	 * @return array[] [ priority, shipping tax ]
	 */
	public function round_rock_priorities() {
		return array(
			'city 1%'     => array( 1, 0.73 ),
			'county 0%'   => array( 2, 0.83 ),
			'special 1%'  => array( 3, 0.73 ),
			'state 6.25%' => array( 4, 0.20 ),
		);
	}

	/**
	 * A merchant's 0% row for Round Rock ZIP codes with Shipping unticked, at a priority the
	 * lookup writes, keeps only that priority off shipping, like unticking the town's own
	 * row there. The other rates TaxJar answered for shipping are still charged, and the
	 * items keep TaxJar's 8.25%.
	 *
	 * @dataProvider round_rock_priorities
	 *
	 * @param int   $priority Priority of the merchant's row.
	 * @param float $expected Shipping tax on $10.
	 */
	public function test_merchant_local_row_with_shipping_unticked_keeps_only_its_priority_off_shipping( $priority, $expected ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'TX', '78664;78665', '', 0, 0, $priority );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.011, 'Cart item tax' );
		$this->assertEqualsWithDelta( $expected, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( $expected, (float) $order->get_shipping_tax(), 0.011, 'Classic checkout shipping tax' );
		$this->assertNotContains( $merchant, $this->shipping_line_rate_ids( $order ), 'Classic checkout' );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( $expected, (float) $order->get_shipping_tax(), 0.011, 'Block checkout shipping tax' );

		$order = $this->admin_recalculate( $order, 'TX' );
		$this->assertEqualsWithDelta( $expected, (float) $order->get_shipping_tax(), 0.011, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 8.25, (float) $order->get_cart_tax(), 0.011, 'Recalculate item tax' );
	}

	/**
	 * Two merchant rows with Shipping unticked, at the city's and the state's priority, keep
	 * both off shipping. $10 shipping pays the county's 0% and the special 1% left: $0.10.
	 */
	public function test_merchant_local_rows_unticked_at_two_priorities_keep_both_off_shipping() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'TX', '78664;78665', '', 0, 0, 1 );
		$this->merchant_local_rate( 'TX', '78664;78665', '', 0, 0, 4 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.10, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->admin_recalculate( $this->classic_checkout_order(), 'TX' );
		$this->assertEqualsWithDelta( 0.10, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
	}

	/**
	 * Shipping taxable at a lower rate than a line in the same lookup. They share the
	 * Standard rows, so what a row holds may be the line's rate. Shipping pays TaxJar's
	 * answer for shipping whichever it holds: $100 at 6% and $10 at 2% are $6.20 tax and
	 * $116.20 in all.
	 *
	 * @dataProvider data_row_holding_the_line_rate
	 *
	 * @param bool  $row_keeps_line_rate Whether the Standard row keeps the highest rate written to it.
	 * @param float $expected_row_rate   What the row holds after the lookup.
	 */
	public function test_shipping_below_a_line_in_the_same_row_pays_the_answer_for_shipping( $row_keeps_line_rate, $expected_row_rate ) {
		global $wpdb;

		// What stores run; configure_tax_settings() writes it on every load.
		update_option( 'woocommerce_shipping_tax_class', '' );

		if ( $row_keeps_line_rate ) {
			$highest  = array();
			$keep_row = function ( $rate_id, $row ) use ( &$highest, $wpdb ) {
				$highest[ $rate_id ] = max( (float) $row['tax_rate'], $highest[ $rate_id ] ?? 0.0 );
				$wpdb->update( $wpdb->prefix . 'woocommerce_tax_rates', array( 'tax_rate' => $highest[ $rate_id ] ), array( 'tax_rate_id' => $rate_id ) );
			};
			add_action( 'woocommerce_tax_rate_added', $keep_row, 10, 2 );
			add_action( 'woocommerce_tax_rate_updated', $keep_row, 10, 2 );
		}

		$this->ship_to( self::$places['XX']['to'] );
		$this->hook( $this->taxjar( 'XX' ) );

		$this->calculate_cart( array( $this->product() ) );

		$row_rates = $wpdb->get_col( "SELECT tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = ''" );
		$this->assertEqualsWithDelta( $expected_row_rate, max( array_map( 'floatval', $row_rates ) ), 0.001, 'What the Standard row holds' );

		$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.2, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Classic checkout shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Classic checkout total' );

		// Block checkout re-taxes the order it builds from the cart.
		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Block checkout shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Block checkout total' );

		$order = $this->admin_recalculate( $order, 'XX' );
		$this->assertEqualsWithDelta( 0.2, (float) $order->get_shipping_tax(), 0.001, 'Recalculate shipping tax' );
		$this->assertEqualsWithDelta( 116.2, (float) $order->get_total(), 0.001, 'Recalculate total' );
	}

	/**
	 * The two things the shared Standard row can hold after the lookup.
	 *
	 * @return array[]
	 */
	public function data_row_holding_the_line_rate() {
		return array(
			'the row holds the answer for shipping' => array( false, 2.0 ),
			'the row holds the rate of the line'    => array( true, 6.0 ),
		);
	}

	/**
	 * The report on the ticket: an order of a standard item to Brooklyn leaves the town's
	 * standard rows marked for shipping, and shipping is always read from those. Clothing
	 * under $110 is exempt there and TaxJar says its shipping is not taxable, so a
	 * clothing-only order pays no tax at all.
	 */
	public function test_exempt_clothing_order_pays_no_shipping_tax_after_a_taxable_order_to_the_same_town() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$created = WC_Tax::create_tax_class( 'Clothing - 20010' );
		$slug    = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];

		$this->ship_to( array( 'NY', '11201', 'Brooklyn' ) );
		$this->hook( $this->taxjar_new_york_clothing() );

		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.89, (float) WC()->cart->get_shipping_tax(), 0.011, 'A standard item: shipping is taxed.' );

		$clothing = $this->product( $slug );
		$this->calculate_cart( array( $clothing ) );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		$order = $this->classic_checkout_order();
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Classic checkout tax' );

		$order->calculate_totals();
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Block checkout tax' );

		$order = $this->admin_recalculate( $order, 'NY', true, array( $this, 'taxjar_new_york_clothing' ) );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Recalculate tax' );
		$this->assertEqualsWithDelta( 110.0, (float) $order->get_total(), 0.001, 'Recalculate total' );

		WC_Tax::delete_tax_class_by( 'slug', $slug );
	}

	/**
	 * Clothing beside a standard item: TaxJar taxes the standard item and the shipping.
	 * $100 and $10 at 8.875% are $8.88 and $0.89.
	 */
	public function test_clothing_beside_a_taxable_item_keeps_shipping_taxed() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$created = WC_Tax::create_tax_class( 'Clothing - 20010' );
		$slug    = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];

		$this->ship_to( array( 'NY', '11201', 'Brooklyn' ) );
		$this->hook( $this->taxjar_new_york_clothing() );

		$this->calculate_cart( array( $this->product( $slug ), $this->product() ) );

		$this->assertEqualsWithDelta( 8.88, (float) WC()->cart->get_cart_contents_tax(), 0.011, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.89, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );

		WC_Tax::delete_tax_class_by( 'slug', $slug );
	}

	/**
	 * Turning Florida's rule off means TaxJar's "not taxable" counts, also for rows the
	 * rule marked for shipping earlier.
	 */
	public function test_florida_rule_turned_off_follows_taxjar() {
		$this->ship_to( self::$places['FL']['to'] );
		$this->hook( $this->taxjar( 'FL' ) );
		$this->calculate_cart( array( $this->product() ) );
		$this->assertEqualsWithDelta( 0.65, (float) WC()->cart->get_shipping_tax(), 0.001, 'With the rule' );

		add_filter( 'woocommerce_taxjar_enable_florida_shipping_tax', '__return_false' );
		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Without the rule' );
	}

	/**
	 * A lookup that fails after one that answered for the same address must not reuse that
	 * answer, also for shipping already priced from it: the cart may have changed, so the
	 * table decides again. The city's case doesn't matter.
	 *
	 * @dataProvider data_answered_city
	 *
	 * @param string $answered_city City of the earlier answer.
	 */
	public function test_failed_lookup_does_not_reuse_the_earlier_shipping_answer( $answered_city ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'MI', '49866;49849', '', 6 );
		$this->ship_to( array( 'MI', '49866', 'Negaunee' ) );

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_taxes_by_location', 'get_store_settings', '_log' ) )
			->getMock();
		$integration->method( 'calculate_taxes_by_location' )->willReturn( false );

		$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'response_shipping_answer' );
		$property->setAccessible( true );
		$property->setValue(
			$integration,
			array(
				'address' => array( 'US', 'MI', '49866', $answered_city ),
				'rates'   => array(),
			)
		);

		$this->hook( $integration );
		$this->calculate_cart( array( $this->product() ) );

		$this->assertNull( $property->getValue( $integration ) );
		$this->assertEqualsWithDelta( 0.6, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
	}

	/**
	 * Cities for test_failed_lookup_does_not_reuse_the_earlier_shipping_answer().
	 *
	 * @return array
	 */
	public function data_answered_city() {
		return array(
			'as entered'  => array( 'Negaunee' ),
			'upper-cased' => array( 'NEGAUNEE' ),
		);
	}

	/**
	 * Another order in the checkout's request, going to another town, is not taxed from
	 * the cart's answer: its shipping stays what the table gives that town.
	 */
	public function test_cart_answer_is_not_applied_to_an_order_going_elsewhere() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$merchant = $this->merchant_local_rate( 'MI', '49866;49849', '', 6 );
		$this->ship_to( array( 'MI', '49866', 'Negaunee' ) );
		$this->hook( $this->taxjar( 'MI' ) );
		$this->calculate_cart( array( $this->product() ) );

		$order = $this->classic_checkout_order();
		$order->set_shipping_postcode( '49849' );
		$order->set_shipping_city( 'Ishpeming' );
		$order->save();
		$order->calculate_taxes();

		$this->assertSame( array( $merchant ), $this->shipping_line_rate_ids( $order ) );
		$this->assertEqualsWithDelta( 0.6, (float) $order->get_shipping_tax(), 0.001 );
	}

	/**
	 * Only the answer about the parcel counts. A booking taxed at the store and a clothing
	 * parcel going to the store's own town are two requests to the same address: shipping
	 * follows the parcel's, whichever comes first.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $booking_first Whether the booking is first in the cart.
	 */
	public function test_shipping_follows_the_answer_for_the_shipped_items_at_the_same_address( $booking_first ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$created = WC_Tax::create_tax_class( 'Clothing - 20010' );
		$slug    = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];

		$this->ship_to( array( 'NY', '10001', 'New York' ) );
		$this->hook( $this->taxjar_new_york_clothing() );

		$booking = $this->product();
		add_filter(
			'woocommerce_tax_line_item_location',
			function ( $location, $product ) use ( $booking ) {
				return $product->get_id() === $booking->get_id() ? 'base' : $location;
			},
			10,
			2
		);

		$clothing = $this->product( $slug );
		$this->calculate_cart( $booking_first ? array( $booking, $clothing ) : array( $clothing, $booking ) );

		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

		WC_Tax::delete_tax_class_by( 'slug', $slug );
	}

	/**
	 * Local pickup is taxed at the store, so the answer for the store decides a pickup fee.
	 * $10 at Austin's looked-up 8.25%, not at the merchant's 5% row: $0.83.
	 */
	public function test_local_pickup_fee_is_taxed_from_the_answer_for_the_store() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		update_option( 'woocommerce_default_country', 'US:TX' );
		update_option( 'woocommerce_store_postcode', '78701' );
		update_option( 'woocommerce_store_city', 'Austin' );
		add_filter(
			'woocommerce_local_pickup_methods',
			function () {
				return array( 'legacy_flat_rate' );
			}
		);

		$merchant = $this->merchant_local_rate( 'TX', '78701;78702', '', 5 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );

		$this->assertSame( '78701', WC_Tax::get_tax_location()[2], 'The fee is taxed at the store.' );
		$this->assertEqualsWithDelta( 0.83, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
		$this->assertArrayNotHasKey( $merchant, WC()->cart->get_shipping_taxes() );

		// Block checkout taxes the order again, at the store's city as entered.
		$order = $this->classic_checkout_order();
		$order->calculate_totals();
		$order    = wc_get_order( $order->get_id() );
		$shipping = current( $order->get_items( 'shipping' ) );
		$this->assertEqualsWithDelta( 0.83, (float) $order->get_shipping_tax(), 0.011, 'Block checkout shipping tax' );
		$this->assertArrayNotHasKey( $merchant, $shipping->get_taxes()['total'] );
	}

	/**
	 * With shipping prices that include tax (WooCommerce 10.6+), the tax is taken out of
	 * the price: $10 at 8.25% holds $0.76, leaving $9.24.
	 */
	public function test_shipping_prices_that_include_tax_are_taxed_inclusively() {
		add_filter( 'woocommerce_shipping_prices_include_tax', '__return_true' );
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'TX', '78664;78665', '', 5 );
		$this->ship_to( self::$places['TX']['to'] );
		$this->hook( $this->taxjar( 'TX' ) );

		$this->calculate_cart( array( $this->product() ) );

		$this->assertEqualsWithDelta( 0.76, (float) WC()->cart->get_shipping_tax(), 0.011, 'Cart shipping tax' );
		$this->assertEqualsWithDelta( 9.24, (float) WC()->cart->get_shipping_total(), 0.011, 'Cart shipping total' );
	}

	/**
	 * Two methods offered: each is taxed from the answer at its own price, also one that
	 * is not the method the cart's lookup was asked about.
	 */
	public function test_every_offered_shipping_method_is_taxed_from_the_answer() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'TX', '78664;78665', '', 5 );
		$this->ship_to( self::$places['TX']['to'] );

		$integration = $this->hook( $this->taxjar( 'TX' ) );
		$this->calculate_cart( array( $this->product() ) );

		$taxes = $integration->override_cart_shipping_taxes( array( 1 => 99.0 ), 25.0 );

		$this->assertEqualsWithDelta( 2.0625, array_sum( $taxes ), 0.001 );
	}

	/**
	 * Nothing changes before a lookup has answered, or with an input a callback broke.
	 */
	public function test_cart_shipping_taxes_are_left_alone_without_an_answer() {
		$integration = $this->taxjar( 'TX' );

		$this->assertSame( array( 7 => 1.5 ), $integration->override_cart_shipping_taxes( array( 7 => 1.5 ), 10.0 ) );
		$this->assertSame( 'not an array', $integration->override_cart_shipping_taxes( 'not an array', 10.0 ) );
	}

	/**
	 * init() registers the two shipping hooks, with the arguments they need.
	 */
	public function test_init_registers_the_shipping_hooks() {
		update_option( 'wc_connect_taxes_enabled', 'yes' );

		$integration = new WC_Connect_TaxJar_Integration(
			$this->createMock( WC_Connect_API_Client::class ),
			$this->createMock( WC_Connect_Logger::class ),
			'https://example.com',
			$this->createMock( WC_Connect_Tracks::class )
		);
		$integration->init();

		$this->assertSame( 10, has_filter( 'woocommerce_calc_shipping_tax', array( $integration, 'override_cart_shipping_taxes' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( $integration, 'override_order_shipping_taxes' ) ) );

		global $wp_filter;
		$callback = $wp_filter['woocommerce_order_item_shipping_after_calculate_taxes']->callbacks[10][ _wp_filter_build_unique_id( '', array( $integration, 'override_order_shipping_taxes' ), 10 ) ];
		$this->assertSame( 2, $callback['accepted_args'] );
	}

	/**
	 * The cart's discount fee is split by the charged tax: the cart is remembered before
	 * any other fee callback runs, and the split gets the fee as its second argument.
	 */
	public function test_init_registers_the_cart_discount_fee_split_hooks() {
		update_option( 'wc_connect_taxes_enabled', 'yes' );

		$integration = new WC_Connect_TaxJar_Integration(
			$this->createMock( WC_Connect_API_Client::class ),
			$this->createMock( WC_Connect_Logger::class ),
			'https://example.com',
			$this->createMock( WC_Connect_Tracks::class )
		);
		$integration->init();

		$this->assertSame( PHP_INT_MIN, has_action( 'woocommerce_cart_calculate_fees', array( $integration, 'remember_cart_calculating_fees' ) ) );
		$this->assertSame( 20, has_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $integration, 'split_cart_negative_fee_by_charged_taxes' ) ) );

		global $wp_filter;
		$callback = $wp_filter['woocommerce_cart_totals_get_fees_from_cart_taxes']->callbacks[20][ _wp_filter_build_unique_id( '', array( $integration, 'split_cart_negative_fee_by_charged_taxes' ), 20 ) ];
		$this->assertSame( 2, $callback['accepted_args'] );
	}

	/**
	 * A lookup that says shipping is taxable without saying at what rate has nothing to
	 * use, so the table's result stands.
	 */
	public function test_taxable_answer_without_a_shipping_breakdown_decides_nothing() {
		$integration = $this->taxjar( 'TX' );
		$method      = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'get_shipping_answer' );
		$method->setAccessible( true );

		$answer = $method->invoke(
			$integration,
			array(
				'freight_taxable' => 1,
				'rate_ids'        => array(),
			),
			array(
				'to_country' => 'US',
				'from_state' => 'TX',
				'to_state'   => 'TX',
				'to_zip'     => '78664',
				'to_city'    => 'Round Rock',
			)
		);

		$this->assertNull( $answer );
	}

	/**
	 * A plugin shipping a cart's packages to several addresses moves the customer for each:
	 * the answer is about the address looked up, so another one stays with the table.
	 */
	public function test_cart_answer_is_not_applied_to_a_rate_for_another_address() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->merchant_local_rate( 'MI', '49866;49849', '', 6 );
		$this->ship_to( array( 'MI', '49866', 'Negaunee' ) );
		$integration = $this->hook( $this->taxjar( 'MI' ) );
		$this->calculate_cart( array( $this->product() ) );

		$this->assertSame( array(), $integration->override_cart_shipping_taxes( array( 1 => 0.6 ), 10.0 ), 'The address looked up' );

		$this->ship_to( array( 'MI', '49849', 'Ishpeming' ) );
		$this->assertSame( array( 1 => 0.6 ), $integration->override_cart_shipping_taxes( array( 1 => 0.6 ), 10.0 ), 'Another address' );
	}

	/**
	 * Each answer an admin recalculation looked up applies to that recalculation. A later
	 * one in the same request, with no lookup of its own, stays with the table.
	 */
	public function test_admin_recalculation_answer_is_used_once() {
		$integration = $this->taxjar( 'MI' );

		$order = new WC_Order();
		$order->save();
		$item = new WC_Order_Item_Shipping();
		$item->set_order_id( $order->get_id() );
		$item->set_total( '10' );
		$item->set_taxes( array( 'total' => array( 5 => '0.6' ) ) );
		$item->save();

		$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'admin_recalculation_shipping_answers' );
		$property->setAccessible( true );
		$property->setValue(
			$integration,
			array(
				$order->get_id() => array(
					$item->get_id() => array(
						'address' => array( 'US', 'MI', '49866', 'NEGAUNEE' ),
						'rates'   => array(),
					),
				),
			)
		);

		$integration->override_order_shipping_taxes( $item );
		$this->assertSame( array(), $item->get_taxes()['total'], 'The recalculation it was looked up for' );

		$item->set_taxes( array( 'total' => array( 5 => '0.6' ) ) );
		$integration->override_order_shipping_taxes( $item );
		$this->assertSame( array( 5 => '0.6' ), $item->get_taxes()['total'], 'A later one' );
	}

	/**
	 * A shipping line that is not taxable keeps no tax, as WooCommerce left it, whatever
	 * the lookup said.
	 */
	public function test_shipping_line_that_is_not_taxable_is_left_alone() {
		$integration = $this->hook( $this->taxjar( 'TX' ) );
		$this->ship_to( self::$places['TX']['to'] );
		$this->calculate_cart( array( $this->product() ) );

		$item = new class() extends WC_Order_Item_Shipping {
			/**
			 * This line is not taxable.
			 *
			 * @param string $context Unused.
			 * @return string
			 */
			public function get_tax_status( $context = 'view' ) {
				return 'none';
			}
		};
		$item->set_total( '10' );

		$integration->override_order_shipping_taxes(
			$item,
			array(
				'country'  => 'US',
				'state'    => 'TX',
				'postcode' => '78664',
				'city'     => 'Round Rock',
			)
		);

		$this->assertSame( array(), $item->get_taxes()['total'] );
	}

	/**
	 * A cart totalled during the main cart's total (a Subscriptions recurring cart) gives
	 * the main cart its answer back, like the rest of what the main cart's lookup said.
	 */
	public function test_nested_cart_gives_the_main_cart_its_shipping_answer_back() {
		$this->ship_to( self::$places['MI']['to'] );
		$integration = $this->hook( $this->taxjar( 'MI' ) );

		$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'response_shipping_answer' );
		$property->setAccessible( true );

		$depth = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'main_cart_total_depth' );
		$depth->setAccessible( true );
		$depth->setValue( $integration, 1 );
		$property->setValue( $integration, array( 'main' ) );

		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );
		$other = clone WC()->cart;
		$integration->calculate_totals( $other );

		$this->assertSame( array( 'main' ), $property->getValue( $integration ) );
	}

	/**
	 * A cart totalled during the main cart's total whose lookup fails is priced again
	 * without the main cart's answers, and gives them all back afterwards.
	 */
	public function test_nested_cart_with_a_failed_lookup_gives_the_main_cart_its_answers_back() {
		$this->ship_to( self::$places['MI']['to'] );
		$integration = $this->hook( $this->taxjar( 'MI', false ) );
		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );

		$main = array(
			'response_rate_ids'        => array( 'main-line' => array( 1 ) ),
			'response_line_items'      => array( 'main-line' => (object) array( 'line_total' => 100 ) ),
			'response_cart_item_keys'  => array( 'main-key' => 'main-line' ),
			'response_shipping_answer' => array( 'main' ),
		);
		foreach ( $main as $name => $value ) {
			$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', $name );
			$property->setAccessible( true );
			$property->setValue( $integration, $value );
		}
		$depth = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'main_cart_total_depth' );
		$depth->setAccessible( true );
		$depth->setValue( $integration, 1 );

		$other = clone WC()->cart;
		$integration->calculate_totals( $other );

		foreach ( $main as $name => $value ) {
			$property = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', $name );
			$property->setAccessible( true );
			$this->assertEquals( $value, $property->getValue( $integration ), $name );
		}
	}

	/**
	 * When the main cart's lookup fails, pricing its shipping again does not tax its lines
	 * with another cart's answer. Subscriptions totals each recurring cart from
	 * woocommerce_calculated_total, inside the main cart's own total and before the main
	 * cart's lookup, so the recurring cart's answer is the one held when that lookup fails.
	 * The recurring cart shares the main cart's item keys. Here its answer is 0%, as for
	 * clothing under $110 in New York, while the main cart's line is taxed from the rate
	 * table, as on a failed lookup without the recurring cart.
	 */
	public function test_failed_main_lookup_does_not_tax_its_lines_with_a_recurring_carts_answer() {
		$this->merchant_state_rate( 'NY', 8, 1 );
		$zero = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate_name'     => 'Answered',
				'tax_rate_priority' => 2,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => '0',
				'tax_rate_class'    => '',
			)
		);
		$this->ship_to( self::$places['NY']['to'] );

		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'calculate_taxes_by_location', 'get_store_settings', '_log' ) )
			->getMock();

		// The recurring cart's lookups answer 0%. The main cart's fail.
		$totalling_recurring_cart = false;
		$lookups                  = array(
			'answered' => 0,
			'failed'   => 0,
		);
		$integration->method( 'calculate_taxes_by_location' )->willReturnCallback(
			function ( $items_by_location ) use ( &$totalling_recurring_cart, &$lookups, $zero ) {
				if ( ! $totalling_recurring_cart ) {
					++$lookups['failed'];
					return false;
				}
				++$lookups['answered'];

				$answer = array(
					'rate_ids'        => array(),
					'line_items'      => array(),
					'shipping_answer' => array(
						'address' => array( 'US', 'NY', '10001', 'NEW YORK' ),
						'rates'   => array(),
					),
				);
				foreach ( $items_by_location as $items ) {
					foreach ( $items as $item ) {
						$answer['rate_ids'][ $item['id'] ]   = array( $zero );
						$answer['line_items'][ $item['id'] ] = (object) array(
							'combined_tax_rate'    => 0.0,
							'state_sales_tax_rate' => 0.0,
						);
					}
				}

				return $answer;
			}
		);
		$this->hook( $integration );

		// add_to_cart() totals the cart. The recurring cart joins the next total, so the
		// request totals the main cart once, as in the store.
		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );
		add_filter(
			'woocommerce_calculated_total',
			function ( $total, $cart ) use ( &$totalling_recurring_cart ) {
				if ( $totalling_recurring_cart || WC()->cart !== $cart ) {
					return $total;
				}
				$totalling_recurring_cart           = true;
				$recurring_cart                     = clone $cart;
				$recurring_cart->recurring_cart_key = 'monthly';
				$recurring_cart->calculate_totals();
				$totalling_recurring_cart = false;

				return $total;
			},
			1000,
			2
		);

		WC()->cart->calculate_totals();
		remove_all_filters( 'woocommerce_calculated_total' );

		$this->assertGreaterThan( 0, $lookups['answered'], 'The recurring cart was answered' );
		$this->assertGreaterThan( 0, $lookups['failed'], 'The main cart was looked up' );
		$this->assertEqualsWithDelta( 8.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
		$this->assertEqualsWithDelta( 0.8, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );
	}

	/**
	 * Michigan does not tax shipping. A $100 product, $10 shipping and a taxable -$10
	 * discount fee: the cart takes off only the tax that was charged, the product's 6%
	 * on its share, and classic and block checkout keep the cart's split. Recalculate on
	 * the unpaid order, with TaxJar's answer, gives the same. A paid order keeps the tax
	 * it was charged.
	 */
	public function test_discount_fee_takes_off_only_charged_tax_on_recalculate_with_taxjar_answer() {
		$this->ship_to( self::$places['MI']['to'] );
		$this->hook( $this->taxjar( 'MI' ) );
		$add_fee = static function ( $cart ) {
			$cart->add_fee( 'Discount', -10, true );
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fee );

		try {
			$product = $this->product();
			$this->calculate_cart( array( $product ) );
			$fees = array_values( WC()->cart->get_fees() );
			$this->assertCount( 1, $fees );
			$cart_fee_tax = (float) $fees[0]->tax;
			$this->assertEqualsWithDelta( -0.545455, array_sum( array_map( 'floatval', $fees[0]->tax_data ) ), 0.000001, 'Cart fee tax' );
			$this->assertEqualsWithDelta( 6.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'Cart item tax' );
			$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_shipping_tax(), 0.001, 'Cart shipping tax' );

			// Block checkout builds a new order from the cart and totals it before it has an id.
			$customer = WC()->customer;
			$block    = new WC_Order();
			$block->set_shipping_country( $customer->get_shipping_country() );
			$block->set_shipping_state( $customer->get_shipping_state() );
			$block->set_shipping_postcode( $customer->get_shipping_postcode() );
			$block->set_shipping_city( $customer->get_shipping_city() );
			WC()->checkout->create_order_line_items( $block, WC()->cart );
			WC()->checkout->create_order_fee_lines( $block, WC()->cart );
			WC()->checkout->create_order_shipping_lines( $block, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
			$block->calculate_totals();
			$this->assertEqualsWithDelta( $cart_fee_tax, (float) array_values( $block->get_fees() )[0]->get_total_tax(), 0.001, 'Block checkout keeps the cart\'s split' );

			$order = $this->classic_checkout_order();
			$this->assertEqualsWithDelta( $cart_fee_tax, (float) array_values( $order->get_fees() )[0]->get_total_tax(), 0.001, 'Classic checkout keeps the cart\'s split' );

			$this->calculate_cart( array( $product ) );
			$paid = $this->classic_checkout_order();
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fee );
		}

		// The order costs $110 and was charged $6.00, all on the product: the fee takes
		// off -10 x 6 / 110 = -0.545455. The shipping's share was charged nothing.
		// Tax 6.00 - 0.55 = 5.45; total 100 + 10 - 10 + 5.45.
		$order     = $this->admin_recalculate( $order, 'MI' );
		$fee_taxes = array_values( $order->get_fees() )[0]->get_taxes()['total'];
		$this->assertEqualsWithDelta( -0.545455, array_sum( array_map( 'floatval', $fee_taxes ) ), 0.000001, 'Fee tax after Recalculate' );
		$this->assertEqualsWithDelta( 5.45, (float) $order->get_total_tax(), 0.001, 'Order tax after Recalculate' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_shipping_tax(), 0.001, 'Shipping tax after Recalculate' );
		$this->assertEqualsWithDelta( 105.45, (float) $order->get_total(), 0.001, 'Order total after Recalculate' );

		// Paid: the tax it was charged at checkout stays.
		$paid->set_status( 'processing' );
		$paid->save();
		$charged = (float) $paid->get_total_tax();
		$paid    = $this->admin_recalculate( $paid, 'MI' );
		$this->assertEqualsWithDelta( $cart_fee_tax, (float) array_values( $paid->get_fees() )[0]->get_total_tax(), 0.001, 'Paid order: the fee keeps its tax' );
		$this->assertEqualsWithDelta( $charged, (float) $paid->get_total_tax(), 0.001, 'Paid order: the tax stays' );
	}

	// -------------------------------------------------------------------------
	// WOOTAX-471: a discount fee at checkout takes off only the tax the cart's items
	// were charged, as Recalculate and the REST edit do.
	// The cart, the classic and block checkout orders and Recalculate give the same.
	// -------------------------------------------------------------------------

	/**
	 * A product at a price, in a tax class.
	 *
	 * @param string $price     Price.
	 * @param string $tax_class Tax class slug.
	 * @return WC_Product
	 */
	private function priced_product( $price, $tax_class = '' ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->set_tax_class( $tax_class );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * Taxes by rate id, rounded to 6 places, without $0 entries.
	 *
	 * @param array $taxes Taxes by rate id.
	 * @return array
	 */
	private static function rounded_taxes( $taxes ) {
		$out = array();
		foreach ( (array) $taxes as $rate_id => $tax ) {
			if ( 0.0 !== round( (float) $tax, 6 ) ) {
				$out[ (int) $rate_id ] = round( (float) $tax, 6 );
			}
		}
		ksort( $out );

		return $out;
	}

	/**
	 * The first negative fee's taxes, and the tax and total, of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{fee: array, tax: float, total: float}
	 */
	private static function order_discount_result( $order ) {
		foreach ( $order->get_fees() as $fee ) {
			if ( (float) $fee->get_total() < 0 ) {
				return array(
					'fee'   => self::rounded_taxes( $fee->get_taxes()['total'] ?? array() ),
					'tax'   => round( (float) $order->get_total_tax(), 2 ),
					'total' => round( (float) $order->get_total(), 2 ),
				);
			}
		}

		return array();
	}

	/**
	 * Run a cart with fees through the cart, classic checkout, block checkout and
	 * Recalculate (TaxJar answering again), and give each one's discount fee taxes, tax
	 * and total, and the TaxJar requests each step made.
	 *
	 * @param string       $state    Key of self::$places.
	 * @param WC_Product[] $products Products.
	 * @param array        $fees     [ name, amount, taxable ] in the order they are added.
	 * @param string[]     $coupons  Optional: coupon codes to apply to the cart too.
	 * @return array
	 */
	private function discount_fee_on_every_path( $state, array $products, array $fees, array $coupons = array() ) {
		$this->ship_to( self::$places[ $state ]['to'] );
		$this->hook( $this->taxjar( $state ) );
		$add_fees = static function ( $cart ) use ( $fees ) {
			foreach ( $fees as list( $name, $amount, $taxable ) ) {
				$cart->add_fee( $name, $amount, $taxable );
			}
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );

		$results  = array();
		$requests = array();

		// WooCommerce's order split warns when no line is in the shipping's class
		// (woocommerce/woocommerce#71373); it still taxes the order.
		$previous = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test only.
			static function ( $errno, $errstr, $errfile, $errline ) use ( &$previous ) {
				if ( E_WARNING === $errno && 'Undefined array key ""' === $errstr && 'class-wc-order-item-fee.php' === basename( $errfile ) ) {
					return true;
				}

				return $previous ? $previous( $errno, $errstr, $errfile, $errline ) : false;
			}
		);
		try {
			$this->taxjar_requests = 0;
			$this->calculate_cart( $products );
			if ( $coupons ) {
				foreach ( $coupons as $code ) {
					$this->assertTrue( WC()->cart->apply_coupon( $code ), "the coupon {$code} applies" );
				}
				WC()->cart->calculate_totals();
			}
			$requests['cart'] = $this->taxjar_requests;
			foreach ( WC()->cart->get_fees() as $fee ) {
				if ( (float) $fee->total < 0 ) {
					$results['cart'] = array(
						'fee'   => self::rounded_taxes( $fee->tax_data ),
						'tax'   => round( (float) WC()->cart->get_total_tax(), 2 ),
						'total' => round( (float) WC()->cart->get_total( 'edit' ), 2 ),
					);
				}
			}

			// Block checkout makes the order from the cart and totals it before it has an id.
			$this->taxjar_requests = 0;
			$customer              = WC()->customer;
			$block                 = new WC_Order();
			$block->set_shipping_country( $customer->get_shipping_country() );
			$block->set_shipping_state( $customer->get_shipping_state() );
			$block->set_shipping_postcode( $customer->get_shipping_postcode() );
			$block->set_shipping_city( $customer->get_shipping_city() );
			$block->set_billing_country( $customer->get_billing_country() );
			$block->set_billing_state( $customer->get_billing_state() );
			$block->set_billing_postcode( $customer->get_billing_postcode() );
			$block->set_billing_city( $customer->get_billing_city() );
			WC()->checkout->create_order_line_items( $block, WC()->cart );
			WC()->checkout->create_order_fee_lines( $block, WC()->cart );
			WC()->checkout->create_order_shipping_lines( $block, WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
			$block->calculate_totals();
			$results['block']  = self::order_discount_result( $block );
			$requests['block'] = $this->taxjar_requests;

			$this->taxjar_requests = 0;
			$order                 = $this->classic_checkout_order();
			$results['classic']    = self::order_discount_result( $order );
			$requests['classic']   = $this->taxjar_requests;
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
		}

		try {
			$this->assertFalse( $order->is_paid(), 'The checkout order is unpaid' );
			$this->taxjar_requests   = 0;
			$results['recalculate']  = self::order_discount_result( $this->admin_recalculate( $order, $state ) );
			$requests['recalculate'] = $this->taxjar_requests;
		} finally {
			restore_error_handler();
		}

		return array( $results, $requests );
	}

	/**
	 * Assert every path gave the same discount fee taxes, tax and total.
	 *
	 * @param array $results  What discount_fee_on_every_path() gave.
	 * @param array $expected [ fee taxes by rate id, tax, total ].
	 */
	private function assert_same_on_every_path( array $results, array $expected ) {
		list( $fee, $tax, $total ) = $expected;
		foreach ( array( 'cart', 'block', 'classic', 'recalculate' ) as $path ) {
			$this->assertArrayHasKey( $path, $results, "$path: no discount fee" );
			$this->assertEqualsWithDelta( $fee, $results[ $path ]['fee'], 0.000001, "$path: discount fee taxes" );
			$this->assertEqualsWithDelta( $tax, $results[ $path ]['tax'], 0.001, "$path: total tax" );
			$this->assertEqualsWithDelta( $total, $results[ $path ]['total'], 0.001, "$path: total" );
		}
	}

	/**
	 * The rate id the cart's lines were charged at (one rate).
	 *
	 * @return int
	 */
	private static function cart_line_rate_id() {
		$ids = array_keys( WC()->cart->get_cart_contents_taxes() );
		return (int) reset( $ids );
	}

	/**
	 * @testdox WOOTAX-471 at checkout: a $20 Reduced line at 2%, $10 untaxed shipping, a Standard 6% row and a -$10 fee: the fee takes off only -0.133333 at 2%, $20.27, on the cart, both checkouts and Recalculate.
	 *
	 * @testWith [""]
	 *           ["inherit"]
	 *
	 * @param string $shipping_tax_class The woocommerce_shipping_tax_class option.
	 */
	public function test_checkout_discount_fee_takes_off_only_charged_tax_without_line_in_shipping_class( $shipping_tax_class ) {
		update_option( 'woocommerce_shipping_tax_class', $shipping_tax_class );
		$standard = $this->merchant_state_rate( 'CO', 6, 1 );
		WC_Tax::_update_tax_rate( $standard, array( 'tax_rate_shipping' => 0 ) );

		list( $results, $requests ) = $this->discount_fee_on_every_path( 'CO', array( $this->priced_product( '20', 'reduced-rate' ) ), array( array( 'Discount', -10, true ) ) );
		$reduced                    = self::cart_line_rate_id();
		$this->assertNotSame( $standard, $reduced );

		// The order costs $30; the line's -$6.666667 share at the 2% it paid: -0.133333.
		// The untaxed shipping's share takes nothing off. Tax 0.40 - 0.13; 20 + 0.27.
		$this->assert_same_on_every_path( $results, array( array( $reduced => -0.133333 ), 0.27, 20.27 ) );
		$this->assertSame( 0, $requests['block'] + $requests['classic'], 'checkout asks TaxJar nothing more' );
	}

	/**
	 * @testdox WOOTAX-453 at checkout: a $20 Standard line at 4% and $10 untaxed shipping: a -$10 fee takes off -0.266667, $20.53, on the cart, both checkouts and Recalculate.
	 */
	public function test_checkout_discount_fee_takes_off_only_charged_tax_beside_untaxed_shipping() {
		update_option( 'woocommerce_shipping_tax_class', '' );

		list( $results, $requests ) = $this->discount_fee_on_every_path( 'C4', array( $this->priced_product( '20' ) ), array( array( 'Discount', -10, true ) ) );
		$rate                       = self::cart_line_rate_id();

		$this->assert_same_on_every_path( $results, array( array( $rate => -0.266667 ), 0.53, 20.53 ) );
		$this->assertSame( 0, $requests['block'] + $requests['classic'], 'checkout asks TaxJar nothing more' );
	}

	/**
	 * @testdox WOOTAX-444 at checkout: a $20 Standard line at 4%, $10 untaxed shipping and a -$10 fee that is not taxable: the fee takes off -0.266667, $20.53, on the cart, both checkouts and Recalculate, as a taxable one does.
	 */
	public function test_checkout_not_taxable_discount_fee_takes_off_only_charged_tax_beside_untaxed_shipping() {
		update_option( 'woocommerce_shipping_tax_class', '' );

		list( $results, $requests ) = $this->discount_fee_on_every_path( 'C4', array( $this->priced_product( '20' ) ), array( array( 'Discount', -10, false ) ) );
		$rate                       = self::cart_line_rate_id();

		// Trunk kept WooCommerce's -10 x 4% = -0.40 ($20.40) in the cart and at checkout.
		$this->assert_same_on_every_path( $results, array( array( $rate => -0.266667 ), 0.53, 20.53 ) );
		$this->assertSame( 0, $requests['block'] + $requests['classic'], 'checkout asks TaxJar nothing more' );
	}

	/**
	 * @testdox WOOTAX-444 at checkout: a $20 line at 4%, a $10 product that is not taxable, $10 untaxed shipping and a -$10 fee that is not taxable: -10 x 0.80 / 40 = -0.20, $30.60, on the cart, both checkouts and Recalculate.
	 */
	public function test_checkout_not_taxable_discount_fee_beside_a_product_that_is_not_taxable() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$untaxed = $this->priced_product( '10' );
		$untaxed->set_tax_status( 'none' );
		$untaxed->save();

		list( $results, $requests ) = $this->discount_fee_on_every_path( 'C4', array( $this->priced_product( '20' ), $untaxed ), array( array( 'Discount', -10, false ) ) );
		$rate                       = self::cart_line_rate_id();

		// The order costs 20 + 10 + 10 = $40 and was charged 0.80, all on the $20 line.
		// Tax 0.80 - 0.20 = 0.60; total 40 - 10 + 0.60 = 30.60. Trunk kept WooCommerce's
		// split, -10 x 30 / 40 x 4% = -0.30 ($30.50), in the cart and at checkout.
		$this->assert_same_on_every_path( $results, array( array( $rate => -0.20 ), 0.60, 30.60 ) );
		$this->assertSame( 0, $requests['block'] + $requests['classic'], 'checkout asks TaxJar nothing more' );
	}

	/**
	 * @testdox A discount fee added before a taxable $5 fee counts that fee's tax at checkout, as Recalculate does: -10 x (0.80 + 0.20) / 35 = -0.285714, $25.71.
	 */
	public function test_checkout_discount_fee_counts_a_positive_fee_added_after_it() {
		update_option( 'woocommerce_shipping_tax_class', '' );

		list( $results ) = $this->discount_fee_on_every_path(
			'C4',
			array( $this->priced_product( '20' ) ),
			array(
				array( 'Discount', -10, true ),
				array( 'Handling', 5, true ),
			)
		);
		$rate            = self::cart_line_rate_id();

		$this->assert_same_on_every_path( $results, array( array( $rate => -0.285714 ), 0.71, 25.71 ) );
	}

	/**
	 * The rate ids the cart's lines were charged at, by the row's percent ('2.9000').
	 *
	 * @return int[]
	 */
	private static function cart_line_rate_ids_by_percent() {
		$ids = array();
		foreach ( array_keys( WC()->cart->get_cart_contents_taxes() ) as $rate_id ) {
			$row                              = WC_Tax::_get_tax_rate( $rate_id );
			$ids[ (string) $row['tax_rate'] ] = (int) $rate_id;
		}

		return $ids;
	}

	/**
	 * @testdox A $40 line taxed at Denver's state 2.9%, city 4.81% and special district 1.1%, $10 untaxed shipping and a -$10 fee: each rate is taken off in proportion, $42.82, on the cart, both checkouts and Recalculate.
	 */
	public function test_checkout_discount_fee_takes_each_of_several_rates_off_in_proportion() {
		update_option( 'woocommerce_shipping_tax_class', '' );

		list( $results ) = $this->discount_fee_on_every_path( 'DN', array( $this->priced_product( '40' ) ), array( array( 'Discount', -10, true ) ) );
		$ids             = self::cart_line_rate_ids_by_percent();
		$this->assertSame( array( '1.1000', '2.9000', '4.8100' ), self::sorted_keys( $ids ), 'the line pays three rates' );

		// The line pays 1.16, 1.924 and 0.44; the order costs $50. Each rate gives up
		// -10 / 50 of it: -0.232, -0.3848, -0.088. The untaxed shipping's share takes
		// nothing off. Tax 1.16 + 1.92 + 0.44 - 0.23 - 0.38 - 0.09 = 2.82; 40 + 2.82.
		$this->assert_same_on_every_path(
			$results,
			array(
				array(
					$ids['2.9000'] => -0.232,
					$ids['4.8100'] => -0.3848,
					$ids['1.1000'] => -0.088,
				),
				2.82,
				42.82,
			)
		);
	}

	/**
	 * Array keys, sorted.
	 *
	 * @param array $values Array.
	 * @return array
	 */
	private static function sorted_keys( array $values ) {
		$keys = array_map( 'strval', array_keys( $values ) );
		sort( $keys );

		return $keys;
	}

	/**
	 * @testdox When a plugin has the cart tax a discount before a fee that adds, and leaves that fee untaxed, the discount counts the fee as untaxed, not at the rate table's rate.
	 */
	public function test_cart_discount_fee_counts_the_tax_a_later_fee_is_charged_not_the_rate_table() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees = static function ( $cart ) {
			$cart->add_fee( 'Discount', -10, true );
			$cart->add_fee( 'Handling', 5, true );
		};
		// WooCommerce sorts the fees that add first; here a plugin keeps the order they came in.
		$discount_first = static function ( $order, $a ) {
			return 'Discount' === $a->name ? -1 : 1;
		};
		$untax_handling = static function ( $taxes, $fee ) {
			return 'Handling' === ( $fee->object->name ?? '' ) ? array() : $taxes;
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		add_filter( 'woocommerce_sort_fees_callback', $discount_first, 10, 2 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $untax_handling, 15, 2 );
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
			$this->assertSame( array( 'Discount', 'Handling' ), array_values( wp_list_pluck( WC()->cart->get_fees(), 'name' ) ), 'the discount is taxed first' );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
			remove_filter( 'woocommerce_sort_fees_callback', $discount_first, 10 );
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $untax_handling, 15 );
		}

		$rate     = self::cart_line_rate_id();
		$discount = null;
		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( 'Discount' === $fee->name ) {
				$discount = $fee;
			}
		}
		$this->assertNotNull( $discount );

		// Charged: 0.80 on the $20 line; the $10 shipping and the $5 handling fee nothing.
		// -10 x 0.80 / 35 = -0.228571. The table's 4% for the handling fee would make it
		// -10 x 1.00 / 35 = -0.285714. Tax 0.80 - 0.23 = 0.57; total 20 + 10 - 10 + 5 + 0.57.
		$this->assertEqualsWithDelta( array( $rate => -0.228571 ), self::rounded_taxes( $discount->tax_data ), 0.000001, 'the discount fee taxes' );
		$this->assertEqualsWithDelta( -0.23, (float) $discount->tax, 0.001, 'the discount fee tax' );
		$this->assertEqualsWithDelta( 0.57, (float) WC()->cart->get_total_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 25.57, (float) WC()->cart->get_total( 'edit' ), 0.001, 'cart total' );
	}

	/**
	 * The cart's fees by name: their taxes by rate id and their tax.
	 *
	 * @return array[] [ taxes by rate id, tax ] by fee name, in the order WooCommerce taxed them.
	 */
	private static function cart_fee_results() {
		$out = array();
		foreach ( WC()->cart->get_fees() as $fee ) {
			$out[ $fee->name ] = array( self::rounded_taxes( $fee->tax_data ), round( (float) $fee->tax, 2 ) );
		}

		return $out;
	}

	/**
	 * @testdox WOOTAX-489: a plugin that zeroes the first of two discount fees after the split (priority 25) keeps it when the second is taxed: $20 at 4%, $10 untaxed shipping, -$3 and -$5: tax 0.67, $22.67.
	 */
	public function test_cart_discount_fee_keeps_a_later_callbacks_change_when_another_discount_is_taxed() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees   = static function ( $cart ) {
			$cart->add_fee( 'First', -3, true );
			$cart->add_fee( 'Second', -5, true );
		};
		$zero_first = static function ( $taxes, $fee ) {
			return 'First' === ( $fee->object->name ?? '' ) ? array() : $taxes;
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $zero_first, 25, 2 );
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $zero_first, 25 );
		}

		$rate = self::cart_line_rate_id();
		$fees = self::cart_fee_results();
		$this->assertSame( array( 'First', 'Second' ), array_keys( $fees ), 'the first discount is taxed first' );

		// First keeps the plugin's 0. Second: -5 x 0.80 / 30 = -0.133333.
		// Tax 0.80 - 0.13 = 0.67; total 20 + 10 - 3 - 5 + 0.67.
		$this->assertSame( array(), $fees['First'][0], 'the first discount keeps the taxes the plugin gave it' );
		$this->assertEqualsWithDelta( 0.0, $fees['First'][1], 0.001, 'the first discount fee tax' );
		$this->assertEqualsWithDelta( array( $rate => -0.133333 ), $fees['Second'][0], 0.000001, 'the second discount fee taxes' );
		$this->assertEqualsWithDelta( 0.67, (float) WC()->cart->get_total_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 22.67, (float) WC()->cart->get_total( 'edit' ), 0.001, 'cart total' );
	}

	/**
	 * @testdox WOOTAX-489: a plugin that halves the first of two discount fees' taxes after the split (priority 25) keeps that half when the second is taxed: -0.04 and -0.133333, tax 0.63, $22.63.
	 */
	public function test_cart_discount_fee_keeps_a_later_callbacks_new_taxes_when_another_discount_is_taxed() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees    = static function ( $cart ) {
			$cart->add_fee( 'First', -3, true );
			$cart->add_fee( 'Second', -5, true );
		};
		$halve_first = static function ( $taxes, $fee ) {
			if ( 'First' !== ( $fee->object->name ?? '' ) || ! is_array( $taxes ) ) {
				return $taxes;
			}

			return array_map(
				static function ( $tax ) {
					return $tax / 2;
				},
				$taxes
			);
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $halve_first, 25, 2 );
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $halve_first, 25 );
		}

		$rate = self::cart_line_rate_id();
		$fees = self::cart_fee_results();
		$this->assertSame( array( 'First', 'Second' ), array_keys( $fees ), 'the first discount is taxed first' );

		// First's split when it is taxed: -3 x 0.80 / 30 = -0.08; the plugin halves it to
		// -0.04, and it keeps that when Second is taxed. Second: -5 x 0.80 / 30 = -0.133333.
		// Tax 0.80 - 0.04 - 0.13 = 0.63; total 20 + 10 - 3 - 5 + 0.63.
		$this->assertEqualsWithDelta( array( $rate => -0.04 ), $fees['First'][0], 0.000001, 'the first discount keeps the taxes the plugin gave it' );
		$this->assertEqualsWithDelta( -0.04, $fees['First'][1], 0.001, 'the first discount fee tax' );
		$this->assertEqualsWithDelta( array( $rate => -0.133333 ), $fees['Second'][0], 0.000001, 'the second discount fee taxes' );
		$this->assertEqualsWithDelta( 0.63, (float) WC()->cart->get_total_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 22.63, (float) WC()->cart->get_total( 'edit' ), 0.001, 'cart total' );
	}

	/**
	 * @testdox WOOTAX-489: a discount a plugin changed after the split is left alone for the rest of that total, while the split's own discount is still split again for a fee taxed after it; the next total splits both again.
	 */
	public function test_cart_discount_fee_changed_by_a_later_callback_is_left_alone_until_the_next_total() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees = static function ( $cart ) {
			$cart->add_fee( 'First', -3, true );
			$cart->add_fee( 'Second', -5, true );
			$cart->add_fee( 'Handling', 5, true );
		};
		// WooCommerce sorts the fees that add first; here a plugin keeps the order they came in.
		$as_added   = static function ( $order, $a, $b ) {
			$rank = array(
				'First'    => 0,
				'Second'   => 1,
				'Handling' => 2,
			);

			return $rank[ $a->name ] <=> $rank[ $b->name ];
		};
		$zero_first = static function ( $taxes, $fee ) {
			return 'First' === ( $fee->object->name ?? '' ) ? array() : $taxes;
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		add_filter( 'woocommerce_sort_fees_callback', $as_added, 10, 3 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $zero_first, 25, 2 );
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
			$with_plugin = self::cart_fee_results();
			$tax         = (float) WC()->cart->get_total_tax();
			$total       = (float) WC()->cart->get_total( 'edit' );

			// The next total, without the plugin.
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $zero_first, 25 );
			WC()->cart->calculate_totals();
			$next       = self::cart_fee_results();
			$next_tax   = (float) WC()->cart->get_total_tax();
			$next_total = (float) WC()->cart->get_total( 'edit' );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
			remove_filter( 'woocommerce_sort_fees_callback', $as_added, 10 );
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $zero_first, 25 );
		}

		$rate = self::cart_line_rate_id();
		$this->assertSame( array( 'First', 'Second', 'Handling' ), array_keys( $with_plugin ), 'the discounts are taxed before the handling fee' );

		// Charged: 0.80 on the $20 line, 0.20 on the $5 handling fee, nothing on the $10
		// shipping. First keeps the plugin's 0 when Second and when Handling are taxed.
		// Second is split again once Handling is taxed: -5 x 1.00 / 35 = -0.142857.
		// Tax 0.80 + 0.20 - 0.14 = 0.86; total 20 + 10 - 3 - 5 + 5 + 0.86.
		$this->assertSame( array(), $with_plugin['First'][0], 'the first discount keeps the taxes the plugin gave it' );
		$this->assertEqualsWithDelta( array( $rate => -0.142857 ), $with_plugin['Second'][0], 0.000001, 'the second discount counts the handling fee' );
		$this->assertEqualsWithDelta( array( $rate => 0.2 ), $with_plugin['Handling'][0], 0.000001, 'the handling fee taxes' );
		$this->assertEqualsWithDelta( 0.86, $tax, 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 27.86, $total, 0.001, 'cart total' );

		// The next total starts afresh: First -3 x 1.00 / 35 = -0.085714, Second -0.142857.
		// Tax 0.80 + 0.20 - 0.09 - 0.14 = 0.77; total 27 + 0.77.
		$this->assertEqualsWithDelta( array( $rate => -0.085714 ), $next['First'][0], 0.000001, 'next total: the first discount is split again' );
		$this->assertEqualsWithDelta( array( $rate => -0.142857 ), $next['Second'][0], 0.000001, 'next total: the second discount' );
		$this->assertEqualsWithDelta( 0.77, $next_tax, 0.001, 'next total: cart tax' );
		$this->assertEqualsWithDelta( 27.77, $next_total, 0.001, 'next total: cart total' );
	}

	/**
	 * Calculate a cart of a $20 line at 4% and $10 untaxed shipping with taxable fees that
	 * WooCommerce taxes in the order they are added, with optional callbacks on the cart's
	 * fee taxes filter.
	 *
	 * @param array      $fees      Fee amounts by name, in the order they are added.
	 * @param callable[] $callbacks Callbacks on woocommerce_cart_totals_get_fees_from_cart_taxes, by priority.
	 * @return array[] What cart_fee_results() gives, then the cart tax and total.
	 */
	private function cart_with_fees_as_added( array $fees, array $callbacks = array() ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees = static function ( $cart ) use ( $fees ) {
			foreach ( $fees as $name => $amount ) {
				$cart->add_fee( $name, $amount, true );
			}
		};
		// WooCommerce sorts the fees that add first; here a plugin keeps the order they came in.
		$rank     = array_flip( array_keys( $fees ) );
		$as_added = static function ( $order, $a, $b ) use ( $rank ) {
			return $rank[ $a->name ] <=> $rank[ $b->name ];
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		add_filter( 'woocommerce_sort_fees_callback', $as_added, 10, 3 );
		foreach ( $callbacks as $priority => $callback ) {
			add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $callback, $priority, 2 );
		}
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
			$fees_now = self::cart_fee_results();
			$tax      = round( (float) WC()->cart->get_total_tax(), 2 );
			$total    = round( (float) WC()->cart->get_total( 'edit' ), 2 );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
			remove_filter( 'woocommerce_sort_fees_callback', $as_added, 10 );
			foreach ( $callbacks as $priority => $callback ) {
				remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $callback, $priority );
			}
		}
		$this->assertSame( array_keys( $fees ), array_keys( $fees_now ), 'the fees are taxed in the order they are added' );

		return array( $fees_now, $tax, $total );
	}

	/**
	 * @testdox WOOTAX-489: with no plugin, a discount taxed before two fees that add is split again when each of them is taxed and counts both: -3 x 1.20 / 40 = -0.09, tax 1.11, $38.11.
	 */
	public function test_cart_discount_fee_is_split_again_for_each_fee_that_adds_after_it() {
		list( $fees, $tax, $total ) = $this->cart_with_fees_as_added(
			array(
				'Discount' => -3,
				'Handling' => 5,
				'Packing'  => 5,
			)
		);
		$rate                       = self::cart_line_rate_id();

		// Charged: 0.80 on the $20 line, 0.20 on each $5 fee, nothing on the $10 shipping.
		// After Handling: -3 x 1.00 / 35 = -0.085714. After Packing: -3 x 1.20 / 40 = -0.09.
		// Tax 0.80 + 0.20 + 0.20 - 0.09 = 1.11; total 20 + 10 - 3 + 5 + 5 + 1.11.
		$this->assertEqualsWithDelta( array( $rate => -0.09 ), $fees['Discount'][0], 0.000001, 'the discount counts both fees' );
		$this->assertEqualsWithDelta( 1.11, $tax, 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 38.11, $total, 0.001, 'cart total' );
	}

	/**
	 * @testdox WOOTAX-489: a discount a plugin zeroed after the split, and another plugin set back to that split when the next fee was taxed, is still left alone for the rest of the total: -0.08, tax 1.12, $38.12.
	 */
	public function test_cart_discount_fee_changed_once_stays_alone_when_set_back_to_the_split() {
		$discount   = null;
		$split      = null;
		$zero_first = static function ( $taxes, $fee ) use ( &$discount, &$split ) {
			if ( 'Discount' !== ( $fee->object->name ?? '' ) ) {
				return $taxes;
			}
			$discount = $fee;
			$split    = $taxes;

			return array();
		};
		// Sets the discount back to the taxes the split gave it, once Handling is taxed.
		$set_back = static function ( $taxes, $fee ) use ( &$discount, &$split ) {
			if ( 'Handling' === ( $fee->object->name ?? '' ) && $discount ) {
				$discount->taxes            = $split;
				$discount->total_tax        = array_sum(
					array_map(
						static function ( $tax ) {
							return wc_round_tax_total( $tax, 0 );
						},
						$split
					)
				);
				$discount->object->tax_data = wc_remove_number_precision_deep( $split );
				$discount->object->tax      = wc_remove_number_precision_deep( $discount->total_tax );
			}

			return $taxes;
		};

		list( $fees, $tax, $total ) = $this->cart_with_fees_as_added(
			array(
				'Discount' => -3,
				'Handling' => 5,
				'Packing'  => 5,
			),
			array(
				25 => $zero_first,
				26 => $set_back,
			)
		);
		$rate                       = self::cart_line_rate_id();

		// The split when the discount is taxed: -3 x 0.80 / 30 = -0.08. The first plugin
		// zeroes it, so it is left alone when Handling is taxed; the second plugin then sets
		// it back to -0.08, and it is still left alone when Packing is taxed: not -0.09.
		// Tax 0.80 + 0.20 + 0.20 - 0.08 = 1.12; total 20 + 10 - 3 + 5 + 5 + 1.12.
		$this->assertEqualsWithDelta( array( $rate => -8.0 ), $split, 0.000001, 'the split when the discount is taxed, in cents' );
		$this->assertEqualsWithDelta( array( $rate => -0.08 ), $fees['Discount'][0], 0.000001, 'the discount keeps the split it was set back to' );
		$this->assertEqualsWithDelta( 1.12, $tax, 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 38.12, $total, 0.001, 'cart total' );
	}

	/**
	 * Kept on purpose, as on Recalculate: a plugin that rounds the discount fees' taxes
	 * on the cart's filter and on the order's fee hook keeps, in the cart, the split made
	 * before a fee that adds was taxed. The block checkout and Recalculate tax the order's
	 * fees when that fee already has its tax, so the rounding keeps the last split there:
	 * the order can differ from the cart by a few cents.
	 *
	 * @testdox WOOTAX-489: a plugin that rounds the discounts' taxes on the cart filter and the order fee hook: the cart and classic checkout give $27.78, the block checkout and Recalculate $27.77.
	 */
	public function test_rounding_callback_can_make_the_order_differ_from_the_cart_by_cents() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$rank       = array(
			'First'    => 0,
			'Second'   => 1,
			'Handling' => 2,
		);
		$as_added   = static function ( $order, $a, $b ) use ( $rank ) {
			return $rank[ $a->name ] <=> $rank[ $b->name ];
		};
		$round_cart = static function ( $taxes, $fee ) {
			return is_array( $taxes ) && (float) ( $fee->total ?? 0 ) < 0 ? array_map( 'round', $taxes ) : $taxes;
		};
		$round_fee  = static function ( $item ) {
			if ( $item instanceof WC_Order_Item_Fee && (float) $item->get_total() < 0 ) {
				$taxes = $item->get_taxes( 'edit' )['total'] ?? array();
				$item->set_taxes(
					array(
						'total' => array_map(
							static function ( $tax ) {
								return round( (float) $tax, 2 );
							},
							$taxes
						),
					)
				);
			}
		};
		add_filter( 'woocommerce_sort_fees_callback', $as_added, 10, 3 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $round_cart, 25, 2 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', $round_fee, 25, 1 );
		try {
			list( $results ) = $this->discount_fee_on_every_path(
				'C4',
				array( $this->priced_product( '20' ) ),
				array(
					array( 'First', -3, true ),
					array( 'Second', -5, true ),
					array( 'Handling', 5, true ),
				)
			);
		} finally {
			remove_filter( 'woocommerce_sort_fees_callback', $as_added, 10 );
			remove_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', $round_cart, 25 );
			remove_action( 'woocommerce_order_item_fee_after_calculate_taxes', $round_fee, 25 );
		}

		// Charged: 0.80 on the $20 line, 0.20 on Handling, nothing on the $10 shipping.
		// Cart: Second is split before Handling is taxed, -5 x 0.80 / 30 = -0.133333, and
		// rounded to -0.13, so it keeps that. First's split, -0.08, does not change when
		// rounded, so it is split again: -3 x 1.00 / 35 = -0.085714. Tax 0.80 + 0.20 - 0.09
		// - 0.13 = 0.78; total 20 + 10 - 3 - 5 + 5 + 0.78. The classic checkout copies it.
		// Block checkout and Recalculate: Handling already has its 0.20 when the discounts
		// are split, -0.085714 and -0.142857, rounded to -0.09 and -0.14: tax 0.77, $27.77.
		$this->assertEqualsWithDelta( array( -0.13 ), array_values( $results['cart']['fee'] ), 0.000001, 'cart: Second keeps its rounded split from before Handling' );
		foreach ( array( 'cart', 'classic' ) as $path ) {
			$this->assertEqualsWithDelta( 0.78, $results[ $path ]['tax'], 0.001, "$path: tax" );
			$this->assertEqualsWithDelta( 27.78, $results[ $path ]['total'], 0.001, "$path: total" );
		}
		foreach ( array( 'block', 'recalculate' ) as $path ) {
			$this->assertEqualsWithDelta( array( -0.09 ), array_values( $results[ $path ]['fee'] ), 0.000001, "$path: First" );
			$this->assertEqualsWithDelta( 0.77, $results[ $path ]['tax'], 0.001, "$path: tax" );
			$this->assertEqualsWithDelta( 27.77, $results[ $path ]['total'], 0.001, "$path: total" );
		}
	}

	/**
	 * A classic checkout order from a $20 line at 4%, $10 untaxed shipping and taxable fees.
	 *
	 * @param array $fees Fee amounts by name, in the order they are added.
	 * @return WC_Order
	 */
	private function checkout_order_with_fees( array $fees ) {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$this->ship_to( self::$places['C4']['to'] );
		$this->hook( $this->taxjar( 'C4' ) );
		$add_fees = static function ( $cart ) use ( $fees ) {
			foreach ( $fees as $name => $amount ) {
				$cart->add_fee( $name, $amount, true );
			}
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fees );
		try {
			$this->calculate_cart( array( $this->priced_product( '20' ) ) );
			$order = $this->classic_checkout_order();
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fees );
		}
		$this->assertFalse( $order->is_paid(), 'The checkout order is unpaid' );
		$this->assertCount( 1, $order->get_shipping_methods(), 'the order has its shipping line' );

		return $order;
	}

	/**
	 * An order's fees' taxes by rate id, by fee name.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function order_fee_taxes( $order ) {
		$out = array();
		foreach ( $order->get_fees() as $fee ) {
			$out[ $fee->get_name() ] = self::rounded_taxes( $fee->get_taxes()['total'] ?? array() );
		}

		return $out;
	}

	/**
	 * @testdox WOOTAX-489: on Recalculate, a plugin that zeroes a -$10 discount fee's taxes after the split (priority 25 on the fee hook) keeps it when the shipping is taxed: $20.80; the next Recalculate without it splits the fee again: $20.53.
	 */
	public function test_recalculate_keeps_a_later_callbacks_change_to_a_discount_fee_when_the_shipping_is_taxed() {
		$order       = $this->checkout_order_with_fees( array( 'Discount' => -10 ) );
		$integration = $this->hooked[0];
		$same        = static function () use ( $integration ) {
			return $integration;
		};
		$this->assertEquals( array( -0.266667 ), array_values( self::order_discount_result( $order )['fee'] ), 'checkout: -10 x 0.80 / 30' );

		$shipping_taxed = 0;
		$count_shipping = static function () use ( &$shipping_taxed ) {
			++$shipping_taxed;
		};
		$zero_discount  = static function ( $item ) {
			if ( $item instanceof WC_Order_Item_Fee && (float) $item->get_total() < 0 ) {
				$item->set_taxes( false );
			}
		};
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', $zero_discount, 25, 1 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', $count_shipping, 99 );
		try {
			$with_plugin = self::order_discount_result( $this->admin_recalculate( $order, 'C4', true, $same ) );
		} finally {
			remove_action( 'woocommerce_order_item_fee_after_calculate_taxes', $zero_discount, 25 );
			remove_action( 'woocommerce_order_item_shipping_after_calculate_taxes', $count_shipping, 99 );
		}
		$this->assertSame( 1, $shipping_taxed, 'Recalculate taxed the shipping after the fee' );

		// The fee keeps the plugin's no tax: tax 0.80; total 20 + 10 - 10 + 0.80.
		$this->assertSame( array(), $with_plugin['fee'], 'the discount fee keeps the taxes the plugin gave it' );
		$this->assertEqualsWithDelta( 0.80, $with_plugin['tax'], 0.001, 'order tax' );
		$this->assertEqualsWithDelta( 20.80, $with_plugin['total'], 0.001, 'order total' );

		// The next Recalculate, by the same integration, without the plugin: split again.
		$next = self::order_discount_result( $this->admin_recalculate( wc_get_order( $order->get_id() ), 'C4', true, $same ) );
		$this->assertEqualsWithDelta( array( -0.266667 ), array_values( $next['fee'] ), 0.000001, 'next Recalculate: the discount fee is split again' );
		$this->assertEqualsWithDelta( 0.53, $next['tax'], 0.001, 'next Recalculate: order tax' );
		$this->assertEqualsWithDelta( 20.53, $next['total'], 0.001, 'next Recalculate: order total' );
	}

	/**
	 * @testdox WOOTAX-489: on Recalculate, a plugin that zeroes the first of two discount fees after the split keeps it when the second fee and the shipping are taxed; the second is still split: -5 x 0.80 / 30, $22.67.
	 */
	public function test_recalculate_leaves_a_discount_fee_a_later_callback_changed_for_the_rest_of_the_calculation() {
		$order = $this->checkout_order_with_fees(
			array(
				'First'  => -3,
				'Second' => -5,
			)
		);
		$this->assertSame( array( 'First', 'Second' ), array_keys( self::order_fee_taxes( $order ) ), 'the order taxes the first discount first' );

		$zero_first = static function ( $item ) {
			if ( $item instanceof WC_Order_Item_Fee && 'First' === $item->get_name() ) {
				$item->set_taxes( false );
			}
		};
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', $zero_first, 25, 1 );
		try {
			$order = $this->admin_recalculate( $order, 'C4' );
		} finally {
			remove_action( 'woocommerce_order_item_fee_after_calculate_taxes', $zero_first, 25 );
		}

		// First keeps the plugin's no tax. Second: -5 x 0.80 / 30 = -0.133333.
		// Tax 0.80 - 0.13 = 0.67; total 20 + 10 - 3 - 5 + 0.67.
		$fees = self::order_fee_taxes( $order );
		$this->assertSame( array(), $fees['First'], 'the first discount keeps the taxes the plugin gave it' );
		$this->assertEqualsWithDelta( array( -0.133333 ), array_values( $fees['Second'] ), 0.000001, 'the second discount fee taxes' );
		$this->assertEqualsWithDelta( 0.67, round( (float) $order->get_total_tax(), 2 ), 0.001, 'order tax' );
		$this->assertEqualsWithDelta( 22.67, round( (float) $order->get_total(), 2 ), 0.001, 'order total' );
	}

	/**
	 * Kept on purpose: any change a later callback makes to a discount fee's taxes stands,
	 * rounding too, even when it keeps a split made before the shipping was taxed. A later
	 * callback has the final say. Ignoring changes as small as rounding could also swallow
	 * a real small change, and a rounding callback on these hooks is rare.
	 *
	 * @testdox WOOTAX-489: on Recalculate of a new order, a plugin that only rounds the discount fees' taxes (priority 25 on the fee hook) keeps the second at the split made before the shipping was taxed: -0.13, not -0.20; tax 0.95, $22.95.
	 */
	public function test_recalculate_keeps_a_discount_fee_a_later_callback_only_rounded_at_the_split_before_the_shipping() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		list( $state, $postcode, $city ) = self::$places['S4']['to'];

		$order = new WC_Order();
		$order->set_status( 'pending' );
		$order->add_product( $this->priced_product( '20' ), 1 );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->{"set_{$type}_country"}( 'US' );
			$order->{"set_{$type}_state"}( $state );
			$order->{"set_{$type}_postcode"}( $postcode );
			$order->{"set_{$type}_city"}( $city );
			$order->{"set_{$type}_address_1"}( '1 Test St' );
		}
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );
		$discounts = array(
			'First'  => '-3',
			'Second' => '-5',
		);
		foreach ( $discounts as $name => $amount ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( $name );
			$fee->set_amount( $amount );
			$fee->set_total( $amount );
			$fee->set_tax_status( 'taxable' );
			$order->add_item( $fee );
		}
		$order->save();
		$this->assertFalse( $order->is_paid(), 'The new order is unpaid' );
		foreach ( $order->get_shipping_methods() as $line ) {
			$this->assertSame( array(), self::rounded_taxes( $line->get_taxes()['total'] ?? array() ), 'the shipping has no tax before the Recalculate' );
		}

		$shipping_taxed = 0;
		$count_shipping = static function () use ( &$shipping_taxed ) {
			++$shipping_taxed;
		};
		$round_cents    = static function ( $item ) {
			if ( $item instanceof WC_Order_Item_Fee && (float) $item->get_total() < 0 ) {
				$taxes = $item->get_taxes( 'edit' )['total'] ?? array();
				$item->set_taxes(
					array(
						'total' => array_map(
							static function ( $tax ) {
								return round( (float) $tax, 2 );
							},
							$taxes
						),
					)
				);
			}
		};
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', $round_cents, 25, 1 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', $count_shipping, 99 );
		try {
			$order = $this->admin_recalculate( $order, 'S4' );
		} finally {
			remove_action( 'woocommerce_order_item_fee_after_calculate_taxes', $round_cents, 25 );
			remove_action( 'woocommerce_order_item_shipping_after_calculate_taxes', $count_shipping, 99 );
		}
		$this->assertSame( 1, $shipping_taxed, 'Recalculate taxed the shipping after the fees' );

		// Charged: 0.80 on the $20 line, 0.40 on the $10 shipping, which WooCommerce taxes
		// after the fees. When Second is taxed the shipping has no tax yet: -5 x 0.80 / 30 =
		// -0.133333, rounded by the plugin to -0.13, a change, so the shipping's hook leaves
		// it alone (split again it would be -5 x 1.20 / 30 = -0.20, tax 0.88). First's split,
		// -3 x 0.80 / 30 = -0.08, is the same once rounded, so it is split again:
		// -3 x 1.20 / 30 = -0.12. Tax 0.80 + 0.40 - 0.12 - 0.13 = 0.95;
		// total 20 + 10 - 3 - 5 + 0.95.
		$fees = self::order_fee_taxes( $order );
		$this->assertSame( array( 'First', 'Second' ), array_keys( $fees ), 'the order taxes the first discount first' );
		$this->assertEqualsWithDelta( array( -0.12 ), array_values( $fees['First'] ), 0.000001, 'the first discount is split again once the shipping is taxed' );
		$this->assertEqualsWithDelta( array( -0.13 ), array_values( $fees['Second'] ), 0.000001, 'the second discount keeps the rounded split from before the shipping was taxed' );
		foreach ( $order->get_shipping_methods() as $line ) {
			$this->assertEqualsWithDelta( array( 0.40 ), array_values( self::rounded_taxes( $line->get_taxes()['total'] ?? array() ) ), 0.000001, 'the shipping tax' );
		}
		$this->assertEqualsWithDelta( 0.95, round( (float) $order->get_total_tax(), 2 ), 0.001, 'order tax' );
		$this->assertEqualsWithDelta( 22.95, round( (float) $order->get_total(), 2 ), 0.001, 'order total' );
	}

	/**
	 * Run a cart with a fixed cart coupon through the cart, classic checkout and
	 * Recalculate, and give each one's tax and total.
	 *
	 * @param string       $state    Key of self::$places.
	 * @param WC_Product[] $products Products.
	 * @param string       $amount   Coupon amount.
	 * @param array        $meta     Optional: more coupon settings.
	 * @return array
	 */
	private function coupon_on_every_path( $state, array $products, $amount, array $meta = array() ) {
		$this->ship_to( self::$places[ $state ]['to'] );
		$this->hook( $this->taxjar( $state ) );
		$coupon = WC_Helper_Coupon::create_coupon(
			'take' . $amount,
			array_merge(
				array(
					'discount_type' => 'fixed_cart',
					'coupon_amount' => $amount,
				),
				$meta
			)
		);

		$results = array();
		try {
			$this->calculate_cart( $products );
			$this->assertTrue( WC()->cart->apply_coupon( $coupon->get_code() ), 'the coupon applies' );
			WC()->cart->calculate_totals();
			$results['cart'] = array(
				'tax'   => round( (float) WC()->cart->get_total_tax(), 2 ),
				'total' => round( (float) WC()->cart->get_total( 'edit' ), 2 ),
			);

			$order              = $this->classic_checkout_order();
			$results['classic'] = array(
				'tax'   => round( (float) $order->get_total_tax(), 2 ),
				'total' => round( (float) $order->get_total(), 2 ),
			);

			$order                  = $this->admin_recalculate( $order, $state );
			$results['recalculate'] = array(
				'tax'   => round( (float) $order->get_total_tax(), 2 ),
				'total' => round( (float) $order->get_total(), 2 ),
			);
		} finally {
			WC()->cart->remove_coupons();
			$coupon->delete( true );
			foreach ( $this->hooked as $hooked ) {
				$this->unhook( $hooked );
			}
			$this->hooked = array();
		}

		return $results;
	}

	/**
	 * @testdox A $10 coupon and a -$10 fee give the same tax when the shipping is taxed at the line's rate: $20 line and $10 shipping at 4%, $20.80 on the cart, classic checkout and Recalculate.
	 */
	public function test_coupon_and_discount_fee_give_the_same_tax_when_shipping_is_taxed_alike() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$product = $this->priced_product( '20' );

		// Coupon: the line costs $10 and pays 0.40, the shipping 0.40. Tax 0.80; 20.80.
		$coupon = $this->coupon_on_every_path( 'S4', array( $product ), '10' );
		// Fee: charged 0.80 + 0.40 on $30: -10 x 1.20 / 30 = -0.40. Tax 0.80; 20.80.
		list( $fee ) = $this->discount_fee_on_every_path( 'S4', array( $product ), array( array( 'Discount', -10, true ) ) );

		foreach ( array( 'cart', 'classic', 'recalculate' ) as $path ) {
			$this->assertEqualsWithDelta( 0.80, $coupon[ $path ]['tax'], 0.001, "$path: coupon tax" );
			$this->assertEqualsWithDelta( 20.80, $coupon[ $path ]['total'], 0.001, "$path: coupon total" );
			$this->assertEqualsWithDelta( $coupon[ $path ]['tax'], $fee[ $path ]['tax'], 0.001, "$path: the fee's tax is the coupon's" );
			$this->assertEqualsWithDelta( $coupon[ $path ]['total'], $fee[ $path ]['total'], 0.001, "$path: the fee's total is the coupon's" );
		}
	}

	/**
	 * @testdox A $10 coupon takes money off only the $20 line, a -$10 fee off the line and the $10 untaxed shipping: tax 0.40 and $20.40 with the coupon, 0.53 and $20.53 with the fee, on the cart, classic checkout and Recalculate.
	 */
	public function test_coupon_discounts_only_the_line_so_its_tax_differs_from_a_fee_beside_untaxed_shipping() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		$product = $this->priced_product( '20' );

		// Coupon: the line costs $10 and pays 4%, 0.40; the shipping pays none. 20.40.
		$coupon = $this->coupon_on_every_path( 'C4', array( $product ), '10' );
		// Fee: shared by value, -6.67 off the line and -3.33 off the shipping:
		// -10 x 0.80 / 30 = -0.266667. Tax 0.53; 20.53 (WOOTAX-453's case).
		list( $fee ) = $this->discount_fee_on_every_path( 'C4', array( $product ), array( array( 'Discount', -10, true ) ) );

		foreach ( array( 'cart', 'classic', 'recalculate' ) as $path ) {
			$this->assertEqualsWithDelta( 0.40, $coupon[ $path ]['tax'], 0.001, "$path: coupon tax" );
			$this->assertEqualsWithDelta( 20.40, $coupon[ $path ]['total'], 0.001, "$path: coupon total" );
			$this->assertEqualsWithDelta( 0.53, $fee[ $path ]['tax'], 0.001, "$path: fee tax" );
			$this->assertEqualsWithDelta( 20.53, $fee[ $path ]['total'], 0.001, "$path: fee total" );
		}
	}

	/**
	 * @testdox A $10 coupon that allows free shipping and a -$10 fee with free shipping give the same tax: a $20 line at 4% and $0 shipping, $10.40 on the cart, classic checkout and Recalculate.
	 */
	public function test_free_shipping_coupon_and_discount_fee_give_the_same_tax() {
		update_option( 'woocommerce_shipping_tax_class', '' );
		// Free shipping that a coupon unlocks. "Allow free shipping" on a coupon only makes
		// this method available: the shipping costs $0, it is not discounted.
		update_option(
			'woocommerce_free_shipping_settings',
			array(
				'enabled'      => 'yes',
				'title'        => 'Free shipping',
				'availability' => 'all',
				'countries'    => '',
				'requires'     => 'coupon',
				'min_amount'   => '',
			)
		);
		WC()->shipping()->load_shipping_methods();
		// Choose it whenever it is offered, as a customer with the coupon does.
		$choose_free = static function () {
			WC()->session->set( 'chosen_shipping_methods', array( 'legacy_free_shipping' ) );
		};
		add_action( 'woocommerce_before_calculate_totals', $choose_free );
		$product = $this->priced_product( '20' );

		try {
			// Coupon: the line costs $10 and pays 0.40; the shipping is $0. 10.40.
			$coupon = $this->coupon_on_every_path( 'C4', array( $product ), '10', array( 'free_shipping' => 'yes' ) );

			// Fee: a $0 coupon unlocks the free shipping. Charged 0.80 on $20:
			// -10 x 0.80 / 20 = -0.40. Tax 0.40; 20 - 10 + 0.40 = 10.40.
			$unlock      = WC_Helper_Coupon::create_coupon(
				'freeship',
				array(
					'coupon_amount' => '0',
					'free_shipping' => 'yes',
				)
			);
			list( $fee ) = $this->discount_fee_on_every_path( 'C4', array( $product ), array( array( 'Discount', -10, true ) ), array( $unlock->get_code() ) );
			$shipping    = (float) WC()->cart->get_shipping_total();
		} finally {
			remove_action( 'woocommerce_before_calculate_totals', $choose_free );
			WC()->cart->remove_coupons();
			delete_option( 'woocommerce_free_shipping_settings' );
			WC()->shipping()->load_shipping_methods();
		}

		$this->assertEqualsWithDelta( 0.0, $shipping, 0.001, 'the shipping is free' );
		foreach ( array( 'cart', 'classic', 'recalculate' ) as $path ) {
			$this->assertEqualsWithDelta( 0.40, $coupon[ $path ]['tax'], 0.001, "$path: coupon tax" );
			$this->assertEqualsWithDelta( 10.40, $coupon[ $path ]['total'], 0.001, "$path: coupon total" );
			$this->assertEqualsWithDelta( $coupon[ $path ]['tax'], $fee[ $path ]['tax'], 0.001, "$path: the fee's tax is the coupon's" );
			$this->assertEqualsWithDelta( $coupon[ $path ]['total'], $fee[ $path ]['total'], 0.001, "$path: the fee's total is the coupon's" );
		}
	}
}
