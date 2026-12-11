<?php
/**
 * Regression tests for WOOTAX-412: a line whose tax class changed without being re-taxed
 * lends its old rates to its new class.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Reclassed_Without_Retax
 *
 * Every test starts from the placed order of the order recalculation tests, taxed at 6%
 * when it was sold:
 *
 *   Product A   $10.00  tax 0.60
 *   Product B   $20.00  tax 1.20
 *   Shipping     $5.00  tax 0.30
 *   ------------------------------
 *   cart tax 1.80, shipping tax 0.30, total 37.10
 *
 * The rate row the order points at is 0% in the table, so 6% can only come from the
 * order. The order has no Reduced rate. The store has no ZIP code, so an edit that asks
 * TaxJar sends nothing and falls back to the rates saved on the order.
 *
 * Line A is then moved to Reduced rate in a way that does not re-tax it in the same
 * request, and a later request adds a $30 Reduced rate product over REST.
 */
class WP_Test_WC_Connect_TaxJar_Reclassed_Without_Retax extends WC_Unit_Test_Case {

	/**
	 * Integration under test.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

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
	}

	/**
	 * Enable automated taxes and register the integration's hooks the way a store does.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		$this->integration = $this->make_integration();

		// The row the order was taxed with, since overwritten (0%, new name) in the table.
		$this->rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'Overwritten',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows and products.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

		delete_option( WC_Connect_TaxJar_Integration::OPTION_NAME );
		delete_option( 'woocommerce_calc_taxes' );
		wc_get_container()->reset_replacement( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Fixture helpers
	// -------------------------------------------------------------------------

	/**
	 * A new integration with its hooks registered. TaxJar never answers.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function make_integration() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false ) );
		$integration->init();

		return $integration;
	}

	/**
	 * The next PHP request: an integration that remembers nothing of this one, and an
	 * empty rate cache. The old integration's hooks are removed.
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

		if ( class_exists( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class ) ) {
			wc_get_container()->replace( Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class, new Automattic\WooCommerce\Internal\Tax\TaxRateDataStore() );
		}
	}

	/**
	 * Create a simple product.
	 *
	 * @param string $price     Regular price.
	 * @param string $tax_class Tax class slug.
	 * @return WC_Product
	 */
	private function create_product( $price, $tax_class = '' ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->set_tax_class( $tax_class );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * Build the placed fixture order described in the class docblock.
	 *
	 * @param string $status 'processing' (paid: it gets a payment date, so its tax is locked)
	 *                       or 'on-hold' (no payment date, so its tax is not locked).
	 * @return array{order: WC_Order, a: int, b: int}
	 */
	private function create_placed_order( $status ) {
		$rate_id = $this->rate_id;

		$order = wc_create_order();
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$order->{"set_{$type}_country"}( 'US' );
			$order->{"set_{$type}_state"}( 'CO' );
			$order->{"set_{$type}_postcode"}( '80202' );
			$order->{"set_{$type}_city"}( 'Denver' );
		}

		$a_id = $order->add_product( $this->create_product( '10' ), 1 );
		$b_id = $order->add_product( $this->create_product( '20' ), 1 );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '5' );
		$shipping->set_taxes( array( 'total' => array( $rate_id => '0.3' ) ) );
		$order->add_item( $shipping );

		foreach ( array(
			$a_id => '0.6',
			$b_id => '1.2',
		) as $item_id => $tax ) {
			$order->get_item( $item_id, false )->set_taxes(
				array(
					'total'    => array( $rate_id => $tax ),
					'subtotal' => array( $rate_id => $tax ),
				)
			);
		}

		$tax_line = new WC_Order_Item_Tax();
		$tax_line->set_rate_id( $rate_id );
		$tax_line->set_rate_code( 'US-CO-CO TAX-1' );
		$tax_line->set_label( 'CO Tax' );
		$tax_line->set_rate_percent( 6.0 );
		$tax_line->set_compound( false );
		$tax_line->set_tax_total( 1.8 );
		$tax_line->set_shipping_tax_total( '0.3' );
		$order->add_item( $tax_line );

		$order->set_shipping_total( '5' );
		$order->set_cart_tax( 1.8 );
		$order->set_shipping_tax( '0.3' );
		$order->set_total( 37.1 );
		$order->set_status( $status );
		$order->save();

		if ( 'processing' === $status ) {
			$this->assertNotNull( $order->get_date_paid( 'edit' ), 'the paid fixture has a payment date' );
		} else {
			$this->assertNull( $order->get_date_paid( 'edit' ), 'the unpaid fixture has no payment date' );
		}

		$this->start_new_request();

		return array(
			'order' => wc_get_order( $order->get_id() ),
			'a'     => $a_id,
			'b'     => $b_id,
		);
	}

	/**
	 * Update an order through the REST API, as the POS app and integrations do.
	 *
	 * @param int   $order_id Order id.
	 * @param array $body     Request body.
	 * @return WC_Order The order reloaded from the database.
	 */
	private function rest_update( $order_id, array $body ) {
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'REST update failed: ' . wp_json_encode( $response->get_data() ) );

		return wc_get_order( $order_id );
	}

	/**
	 * Move line A's product to Reduced rate in the catalog, then give the line its
	 * product again in code and save it, as third-party code does.
	 *
	 * @param array $fixture     See create_placed_order().
	 * @param bool  $recalculate Whether the code calls calculate_totals( true ) after.
	 * @return WC_Order The order, read again in the next request.
	 */
	private function reset_a_to_reduced_product_in_code( array $fixture, $recalculate ) {
		$order   = wc_get_order( $fixture['order']->get_id() );
		$product = wc_get_product( $order->get_item( $fixture['a'] )->get_product_id() );
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		$item = $order->get_item( $fixture['a'] );
		$item->set_product( wc_get_product( $product->get_id() ) );
		$item->save();
		if ( $recalculate ) {
			$order->calculate_totals( true );
		}
		$this->start_new_request();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['a'] )->get_tax_class(), 'A is saved as Reduced rate' );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A still carries its Standard 6%' );

		return $order;
	}

	/**
	 * Add a $30 Reduced rate product over REST.
	 *
	 * @param WC_Order $order Order.
	 * @return array{order: WC_Order, c: int}
	 */
	private function add_reduced_product( WC_Order $order ) {
		$known = array_keys( $order->get_items() );
		$order = $this->rest_update(
			$order->get_id(),
			array(
				'line_items' => array(
					array(
						'product_id' => $this->create_product( '30', 'reduced-rate' )->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$new = array_values( array_diff( array_keys( $order->get_items() ), $known ) );
		$this->assertCount( 1, $new, 'one line added' );

		return array(
			'order' => $order,
			'c'     => $new[0],
		);
	}

	/**
	 * A line's tax, all rates together.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Item id.
	 * @return float
	 */
	private function item_tax( WC_Order $order, $item_id ) {
		$taxes = $order->get_item( $item_id )->get_taxes();

		return round( array_sum( array_map( 'floatval', $taxes['total'] ?? array() ) ), 2 );
	}

	/**
	 * Order notes, newest first, as plain text.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function note_texts( WC_Order $order ) {
		return array_map(
			static function ( $note ) {
				return html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
			},
			wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' )
		);
	}

	/**
	 * The note for an edit of a locked order that this request wrote.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function newest_kept_tax_note( WC_Order $order ) {
		$notes = preg_grep( '/This order changed after its tax was charged\./', $this->note_texts( $order ) );
		$this->assertNotEmpty( $notes, 'the order has a locked-order note' );

		return reset( $notes );
	}

	/**
	 * The paid order's checks after the $30 Reduced rate product is added: the charged
	 * tax stays, the new line gets none, and the note does not tax the new line at the
	 * Standard 6% A lent to Reduced rate.
	 *
	 * @param array $added See add_reduced_product().
	 * @param int   $a_id  Line A's id.
	 */
	private function assert_paid_note_does_not_estimate_new_line_at_six_percent( array $added, $a_id ) {
		$order = $added['order'];

		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $a_id ), 0.001, 'A keeps its charged tax' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $added['c'] ), 0.001, 'the line added after the sale gets no tax' );
		$this->assertEqualsWithDelta( 1.80, (float) $order->get_cart_tax(), 0.001, 'the charged tax stays' );

		$note = $this->newest_kept_tax_note( $order );
		$this->assertStringNotContainsString( '$3.90', $note, 'the estimate does not tax the new Reduced rate line at 6%: ' . $note );
		$this->assertStringNotContainsString( 'Difference: $1.80', $note, 'the estimate does not tax the new Reduced rate line at 6%: ' . $note );
		$this->assertStringContainsString( 'was not calculated', $note, 'as without the class change, the order has no Reduced rate: ' . $note );
	}

	// -------------------------------------------------------------------------
	// WOOTAX-412 regression tests
	// -------------------------------------------------------------------------

	/**
	 * @testdox Control: on a paid order, a new Reduced rate item gets a note that says the tax was not calculated.
	 */
	public function test_paid_order_new_reduced_item_note_says_not_calculated_without_class_change() {
		$fixture = $this->create_placed_order( 'processing' );

		$added = $this->add_reduced_product( $fixture['order'] );

		$this->assert_paid_note_does_not_estimate_new_line_at_six_percent( $added, $fixture['a'] );
	}

	/**
	 * @testdox On a paid order, after code gives a line a Reduced rate product, the note for a new Reduced rate item does not estimate it at the line's old rate.
	 */
	public function test_paid_order_line_reclassed_in_code_lends_no_rate_to_new_item_in_note() {
		$fixture = $this->create_placed_order( 'processing' );
		$order   = $this->reset_a_to_reduced_product_in_code( $fixture, true );

		$added = $this->add_reduced_product( $order );

		$this->assert_paid_note_does_not_estimate_new_line_at_six_percent( $added, $fixture['a'] );
	}

	/**
	 * @testdox On a paid order, after a REST request sets a line's tax class to Reduced rate, the note for a new Reduced rate item does not estimate it at the line's old rate.
	 */
	public function test_paid_order_line_reclassed_over_rest_lends_no_rate_to_new_item_in_note() {
		$fixture = $this->create_placed_order( 'processing' );
		$order   = $this->rest_update(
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
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['a'] )->get_tax_class(), 'A is saved as Reduced rate' );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A keeps its Standard 6%' );
		$this->start_new_request();

		$added = $this->add_reduced_product( wc_get_order( $order->get_id() ) );

		$this->assert_paid_note_does_not_estimate_new_line_at_six_percent( $added, $fixture['a'] );
	}

	/**
	 * @testdox On an unpaid order, after code gives a line a Reduced rate product without re-taxing it, a new Reduced rate item and that line get no tax, with a note.
	 */
	public function test_unpaid_order_line_reclassed_in_code_without_recalculation_lends_no_rate_to_new_item() {
		$fixture = $this->create_placed_order( 'on-hold' );
		$order   = $this->reset_a_to_reduced_product_in_code( $fixture, false );

		$added = $this->add_reduced_product( $order );
		$order = $added['order'];

		// The order has no Reduced rate: A and C get none. 10 + 20 + 30 + 5 + B 1.20 + shipping 0.30.
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $added['c'] ), 0.001, 'the new Reduced rate line is not taxed at the Standard 6%' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['a'] ), 0.001, 'A, now Reduced rate, does not keep the Standard 6%' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['b'] ), 0.001, 'B keeps its tax' );
		$this->assertEqualsWithDelta( 1.20, (float) $order->get_cart_tax(), 0.001, 'cart tax: B only' );
		$this->assertEqualsWithDelta( 66.50, (float) $order->get_total(), 0.001, 'order total' );
		$this->assertNotEmpty( preg_grep( '/No tax was added/', $this->note_texts( $order ) ), 'the order gets the no-tax note: ' . implode( ' | ', $this->note_texts( $order ) ) );
	}
}
