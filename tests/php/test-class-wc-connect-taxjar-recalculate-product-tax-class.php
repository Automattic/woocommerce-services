<?php
/**
 * Tests for WOOTAX-406: Recalculate taxes a line by its product's current tax class on
 * an order that is not locked.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Recalculate_Product_Tax_Class
 *
 * The store is in Denver, CO 80202. A fake TaxJar answers each line with 6% (state 2.9%
 * + city 3.1%), or with the state's 2.9% alone for a line sent with the clothing product
 * tax code 20010, or with 0% for an exempt line (99999).
 *
 * The fixture order was taxed at 6% when it was placed:
 *
 *   T-shirt     $10.00  tax 0.60   (Standard)
 *   Mug         $20.00  tax 1.20   (Standard)
 *   ------------------------------
 *   cart tax 1.80, total 31.80
 *
 * The T-shirt's product is then moved to the "Clothing 20010" tax class. The line keeps
 * the class it was added in until Recalculate is pressed on an order whose tax is not
 * locked (no payment date and no shipment marked fulfilled).
 */
class WP_Test_WC_Connect_TaxJar_Recalculate_Product_Tax_Class extends WC_Unit_Test_Case {

	/**
	 * A tax class whose name ends in a TaxJar product tax code.
	 */
	const CLOTHING = 'Clothing 20010';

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
	 * Slug of the clothing tax class.
	 *
	 * @var string
	 */
	private $clothing_slug;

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
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		$created             = WC_Tax::create_tax_class( self::CLOTHING );
		$this->clothing_slug = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];

		$this->requests    = array();
		$this->taxjar_down = false;

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_taxjar' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false ) );
		$this->integration->init();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows, products, tax class and options.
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

		WC_Tax::delete_tax_class_by( 'slug', $this->clothing_slug );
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

		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$rates = array(
				'state_tax_rate' => 0.029,
				'city_tax_rate'  => 0.031,
			);
			if ( '20010' === (string) $line_item['product_tax_code'] ) {
				$rates['city_tax_rate'] = 0.0;
			} elseif ( '99999' === (string) $line_item['product_tax_code'] ) {
				// An exempt line, such as one in Zero rate.
				$rates = array(
					'state_tax_rate' => 0.0,
					'city_tax_rate'  => 0.0,
				);
			}

			$line_items[] = array_merge(
				array( 'id' => $line_item['id'] ),
				$rates,
				array(
					'combined_tax_rate' => array_sum( $rates ),
					'taxable_amount'    => (float) $line_item['unit_price'] * (float) $line_item['quantity'] - (float) ( $line_item['discount'] ?? 0 ),
				)
			);
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => 0.06,
						'has_nexus'       => true,
						'freight_taxable' => false,
						'jurisdictions'   => array(
							'country' => 'US',
							'state'   => 'CO',
							'county'  => 'DENVER',
							'city'    => 'DENVER',
						),
						'breakdown'       => array( 'line_items' => $line_items ),
					),
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Fixture helpers
	// -------------------------------------------------------------------------

	/**
	 * Create a simple product in the Standard class.
	 *
	 * @param string $name  Product name.
	 * @param string $price Regular price.
	 * @return WC_Product
	 */
	private function create_product( $name, $price ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( $name );
		$product->set_regular_price( $price );
		$product->save();
		$this->products[] = $product;

		return $product;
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
	 * @param string $status 'on-hold' (no payment date: its tax is not locked) or
	 *                       'processing' (it gets a payment date: its tax is locked).
	 * @return array{order: WC_Order, shirt: int, mug: int}
	 */
	private function create_placed_order( $status = 'on-hold' ) {
		$rate_id = WC_Tax::_insert_tax_rate(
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

		$address = array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '80202',
			'city'      => 'Denver',
			'address_1' => '1 Main St',
		);

		$order = wc_create_order();
		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );

		$shirt_id = $order->add_product( $this->create_product( 'T-shirt', '10' ), 1 );
		$mug_id   = $order->add_product( $this->create_product( 'Mug', '20' ), 1 );

		foreach ( array(
			$shirt_id => '0.6',
			$mug_id   => '1.2',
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
		$tax_line->set_shipping_tax_total( 0 );
		$order->add_item( $tax_line );

		$order->set_cart_tax( 1.8 );
		$order->set_total( 31.8 );
		$order->set_status( $status );
		$order->save();
		$this->forget_created_in_request();

		return array(
			'order' => wc_get_order( $order->get_id() ),
			'shirt' => $shirt_id,
			'mug'   => $mug_id,
		);
	}

	/**
	 * Delete the store's saved tax rates: those the fixture and the tax service's answers
	 * saved. The order keeps the rates it recorded.
	 */
	private function delete_saved_rates() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Move a line's product to another tax class in the catalog.
	 *
	 * @param WC_Order $order     Order.
	 * @param int      $item_id   The line whose product moves.
	 * @param string   $tax_class Tax class slug.
	 */
	private function move_product( WC_Order $order, $item_id, $tax_class ) {
		$product = wc_get_product( $order->get_item( $item_id )->get_product_id() );
		$product->set_tax_class( $tax_class );
		$product->save();
	}

	/**
	 * The order screen's items form, as the Recalculate, Save and Update buttons post it.
	 * Each line's saved tax class goes back in the hidden order_item_tax_class field.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function order_screen_form( WC_Order $order ) {
		$rate_ids = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$rate_ids[] = (int) $tax_line->get_rate_id();
		}

		$form = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$taxes = $item->get_taxes();

			$form['order_item_id'][]                  = $item_id;
			$form['order_item_name'][ $item_id ]      = $item->get_name();
			$form['order_item_qty'][ $item_id ]       = (string) $item->get_quantity();
			$form['order_item_tax_class'][ $item_id ] = $item->get_tax_class();
			$form['line_subtotal'][ $item_id ]        = (string) $item->get_subtotal();
			$form['line_total'][ $item_id ]           = (string) $item->get_total();
			foreach ( $rate_ids as $rate_id ) {
				$form['line_tax'][ $item_id ][ $rate_id ]          = (string) ( $taxes['total'][ $rate_id ] ?? '' );
				$form['line_subtotal_tax'][ $item_id ][ $rate_id ] = (string) ( $taxes['subtotal'][ $rate_id ] ?? '' );
			}
		}

		return $form;
	}

	/**
	 * Press the order screen's Recalculate button: the wp_ajax_woocommerce_calc_line_taxes
	 * action, with WooCommerce's handler (nonce, HTML, wp_die) swapped for the call it makes.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function press_recalculate( WC_Order $order ) {
		global $wp_filter;

		$post = array(
			'order_id' => $order->get_id(),
			'items'    => http_build_query( $this->order_screen_form( $order ) ),
			'country'  => 'US',
			'state'    => 'CO',
			'postcode' => '80202',
			'city'     => 'Denver',
			'street'   => '1 Main St',
		);

		$saved_hook = $wp_filter['wp_ajax_woocommerce_calc_line_taxes'] ?? null;
		remove_all_actions( 'wp_ajax_woocommerce_calc_line_taxes' );
		add_action(
			'wp_ajax_woocommerce_calc_line_taxes',
			static function () use ( $post ) {
				wc_get_container()->get( Automattic\WooCommerce\Internal\Orders\TaxesController::class )->calc_line_taxes( $post );
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		// The button posts the address too, which the lookup reads from $_POST.
		$saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore after the simulated request.
		$_POST      = $post;

		try {
			do_action( 'wp_ajax_woocommerce_calc_line_taxes' );
		} finally {
			$_POST = $saved_post;
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_all_actions( 'wp_ajax_woocommerce_calc_line_taxes' );
			if ( null !== $saved_hook ) {
				$wp_filter['wp_ajax_woocommerce_calc_line_taxes'] = $saved_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the hook this helper swapped.
			}
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Press the order screen's Save button (the items' Save after editing them): the
	 * items are saved and nothing is recalculated.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function press_save( WC_Order $order ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			wc_save_order_items( $order->get_id(), $this->order_screen_form( $order ) );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		return wc_get_order( $order->get_id() );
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
	 * The product tax code a TaxJar request sent for a line's product.
	 *
	 * @param array    $request Request body.
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Item id.
	 * @return string|null
	 */
	private function sent_tax_code( array $request, WC_Order $order, $item_id ) {
		$product_id = (string) $order->get_item( $item_id )->get_product_id();
		foreach ( $request['line_items'] ?? array() as $line_item ) {
			if ( 0 === strpos( (string) $line_item['id'], $product_id . '-' ) ) {
				return (string) $line_item['product_tax_code'];
			}
		}

		return null;
	}

	/**
	 * Order notes, oldest first, as plain text.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function note_texts( WC_Order $order ) {
		return array_reverse(
			array_map(
				static function ( $note ) {
					return html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
				},
				wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' )
			)
		);
	}

	/**
	 * The notes that say a line's tax class changed.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function class_notes( WC_Order $order ) {
		return array_values( preg_grep( '/Tax class of /', $this->note_texts( $order ) ) );
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	/**
	 * @testdox Recalculate on an order that is not locked moves a line to its product's tax class, asks the tax service about it in that class once, and says so in one note.
	 */
	public function test_recalculate_moves_line_to_product_tax_class() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line follows its product' );
		$this->assertSame( '', $order->get_item( $fixture['mug'] )->get_tax_class(), 'the Mug line stays Standard' );

		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertSame( '20010', $this->sent_tax_code( $this->requests[0], $order, $fixture['shirt'] ), 'the T-shirt is asked about as clothing' );
		$this->assertSame( '', $this->sent_tax_code( $this->requests[0], $order, $fixture['mug'] ), 'the Mug is asked about as Standard' );

		$this->assertEqualsWithDelta( 0.29, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: $10 at the clothing 2.9%' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['mug'] ), 0.001, 'Mug: $20 at 6%' );
		$this->assertEqualsWithDelta( 1.49, (float) $order->get_cart_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 31.49, (float) $order->get_total(), 0.001, 'order total' );

		$this->assertSame(
			array( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product.' ),
			$this->class_notes( $order ),
			'one note names the change'
		);
	}

	/**
	 * @testdox Recalculate writes the tax service's answer for a moved line to its new tax class only.
	 */
	public function test_recalculate_writes_moved_line_answer_to_new_tax_class() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $fixture['order'] );

		foreach ( array_keys( $order->get_item( $fixture['shirt'] )->get_taxes()['total'] ) as $rate_id ) {
			$this->assertSame( $this->clothing_slug, WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'], 'the T-shirt is taxed at a Clothing 20010 rate' );
		}
		foreach ( array_keys( $order->get_item( $fixture['mug'] )->get_taxes()['total'] ) as $rate_id ) {
			$this->assertSame( '', WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'], 'the Mug is taxed at a Standard rate' );
		}
	}

	/**
	 * @testdox Recalculate moves every line whose product changed tax class, with one note for all of them.
	 */
	public function test_recalculate_moves_several_lines_with_one_note() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$this->move_product( $fixture['order'], $fixture['mug'], 'reduced-rate' );

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['mug'] )->get_tax_class() );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertSame(
			array( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product. Tax class of Mug changed from Standard to Reduced rate to match the product.' ),
			$this->class_notes( $order )
		);
	}

	/**
	 * @testdox When the tax service doesn't answer, Recalculate still moves the line, and the one note also says the order got no tax.
	 */
	public function test_recalculate_without_answer_moves_line_and_writes_one_note() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$this->move_product( $fixture['order'], $fixture['mug'], $this->clothing_slug );
		$this->taxjar_down = true;

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['mug'] )->get_tax_class() );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		// The store has no saved Clothing 20010 rate.
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );

		$notes = $this->class_notes( $order );
		$this->assertCount( 1, $notes, 'one note: ' . implode( ' | ', $this->note_texts( $order ) ) );
		$this->assertStringStartsWith( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product. Tax class of Mug changed from Standard to Clothing 20010 to match the product. ', $notes[0] );
		$this->assertStringContainsString( 'could not be calculated for this order', $notes[0] );
	}

	/**
	 * @testdox When the tax service doesn't answer and the store has no saved rate for a moved line's new tax class, the note also says that line got no tax, though the order still has tax.
	 */
	public function test_recalculate_without_answer_notes_moved_line_that_got_no_tax() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$this->taxjar_down = true;

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class() );
		// The store has a saved Standard 6% rate and no Clothing 20010 rate.
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: no saved Clothing 20010 rate' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['mug'] ), 0.001, 'Mug: the saved Standard 6%' );
		$this->assertEqualsWithDelta( 31.20, (float) $order->get_total(), 0.001, 'order total' );

		$this->assertSame(
			array( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product. T-shirt got no tax, because the sales tax service did not answer and the store has no saved Clothing 20010 tax rates for the order\'s address.' ),
			$this->class_notes( $order ),
			'one note: ' . implode( ' | ', $this->note_texts( $order ) )
		);
	}

	/**
	 * @testdox When the tax service doesn't answer and the store has no saved rates for the address, the order keeps its tax and a moved line gets none: the rates of its old class are not lent to it, and the one note says so.
	 */
	public function test_recalculate_without_answer_or_saved_rates_keeps_tax_and_moved_line_gets_none() {
		$fixture = $this->create_placed_order();
		$this->delete_saved_rates();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$this->taxjar_down = true;

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line follows its product' );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: the order has no Clothing 20010 rate, and its Standard 6% is not lent to it' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['mug'] ), 0.001, 'Mug: unchanged, keeps its 6%' );
		$this->assertEqualsWithDelta( 1.20, (float) $order->get_cart_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 31.20, (float) $order->get_total(), 0.001, 'order total' );

		$this->assertSame(
			array( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product. Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. Check the order\'s address and its tax. Tax updated from $1.80 to $1.20 because the order changed. The tax rates already saved on the order were used. No tax was added for T-shirt, because the order has no recorded tax rate for it. Check the tax on this order.' ),
			$this->class_notes( $order ),
			'one note: ' . implode( ' | ', $this->note_texts( $order ) )
		);
	}

	/**
	 * @testdox When the tax service doesn't answer and the store has no saved rates for the address, a moved line is taxed at the rates the order already has in its new class.
	 */
	public function test_recalculate_without_answer_or_saved_rates_taxes_moved_line_at_order_rates_of_new_class() {
		$fixture = $this->create_placed_order();
		// An answered Recalculate moves the T-shirt: the order now has a Clothing 20010 rate (2.9%).
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$order = $this->press_recalculate( $fixture['order'] );
		$this->assertEqualsWithDelta( 1.49, (float) $order->get_cart_tax(), 0.001, 'answered: T-shirt 0.29 + Mug 1.20' );

		// The next Recalculate is a new request: it doesn't see what this one saved.
		$property = new ReflectionProperty( $this->integration, 'order_item_base_before_save' );
		$property->setAccessible( true );
		$property->setValue( $this->integration, array() );
		$this->forget_created_in_request();
		$this->requests = array();

		$this->delete_saved_rates();
		$this->move_product( $order, $fixture['mug'], $this->clothing_slug );
		$this->taxjar_down = true;

		$order = $this->press_recalculate( $order );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['mug'] )->get_tax_class(), 'the Mug line follows its product' );
		$this->assertEqualsWithDelta( 0.29, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: unchanged' );
		$this->assertEqualsWithDelta( 0.58, $this->item_tax( $order, $fixture['mug'] ), 0.001, 'Mug: $20 at the order\'s Clothing 20010 2.9%, not its old 6%' );
		$this->assertEqualsWithDelta( 0.87, (float) $order->get_cart_tax(), 0.001, 'cart tax' );
		$this->assertEqualsWithDelta( 30.87, (float) $order->get_total(), 0.001, 'order total' );

		$notes = $this->class_notes( $order );
		$this->assertSame(
			'Tax class of Mug changed from Standard to Clothing 20010 to match the product. Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. Check the order\'s address and its tax. Tax updated from $1.49 to $0.87 because the order changed. The tax rates already saved on the order were used.',
			end( $notes ),
			'one note: ' . implode( ' | ', $this->note_texts( $order ) )
		);
	}

	/**
	 * @testdox Recalculate on a VAT exempt order moves the line and leaves it no hidden tax class meta: WooCommerce takes the line's tax off.
	 */
	public function test_recalculate_on_vat_exempt_order_leaves_no_taxed_tax_class_meta() {
		$fixture = $this->create_placed_order();
		$fixture['order']->update_meta_data( 'is_vat_exempt', 'yes' );
		$fixture['order']->save();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $fixture['order'] );
		$shirt = $order->get_item( $fixture['shirt'] );

		$this->assertSame( $this->clothing_slug, $shirt->get_tax_class(), 'the T-shirt line follows its product' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'VAT exempt: no tax' );
		$this->assertFalse( $shirt->meta_exists( '_wc_connect_taxed_tax_class' ), 'the line is taxed in its own class: no tax' );
	}

	/**
	 * @testdox Recalculate leaves a line whose product is in its class as it is, with no note.
	 */
	public function test_recalculate_without_class_change_writes_no_class_note() {
		$fixture = $this->create_placed_order();

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertEqualsWithDelta( 1.80, (float) $order->get_cart_tax(), 0.001 );
		$this->assertSame( array(), $this->class_notes( $order ) );
	}

	/**
	 * @testdox Recalculate leaves the line of a deleted product in its class, with no note.
	 */
	public function test_recalculate_keeps_class_of_line_whose_product_was_deleted() {
		$fixture = $this->create_placed_order();
		wc_get_product( $fixture['order']->get_item( $fixture['shirt'] )->get_product_id() )->delete( true );

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertSame( array(), $this->class_notes( $order ) );
	}

	/**
	 * @testdox Save on the order screen doesn't move a line to its product's tax class: it recalculates no tax.
	 */
	public function test_save_keeps_line_tax_class() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_save( $fixture['order'] );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['shirt'] ), 0.001 );
		$this->assertCount( 0, $this->requests, 'Save asks the tax service nothing' );
		$this->assertSame( array(), $this->class_notes( $order ) );
	}

	/**
	 * @testdox Recalculate on a locked order keeps the line's tax class and the tax charged, and asks the tax service nothing.
	 */
	public function test_recalculate_keeps_line_tax_class_on_locked_order() {
		$fixture = $this->create_placed_order( 'processing' );
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $fixture['order'] );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['shirt'] ), 0.001 );
		$this->assertEqualsWithDelta( 1.80, (float) $order->get_cart_tax(), 0.001 );
		$this->assertCount( 0, $this->requests );
		$this->assertSame( array(), $this->class_notes( $order ) );
	}

	// -------------------------------------------------------------------------
	// WOOTAX-514: only a line whose class was copied from its product follows it
	// -------------------------------------------------------------------------

	/**
	 * The hidden meta that records where a line's tax class came from.
	 */
	const ORIGIN_META = '_wc_connect_tax_class_origin';

	/**
	 * Start the next PHP request: forget what this one saved and asked.
	 */
	private function start_new_request() {
		$property = new ReflectionProperty( $this->integration, 'order_item_base_before_save' );
		$property->setAccessible( true );
		$property->setValue( $this->integration, array() );
		$this->forget_created_in_request();
		$this->requests = array();
	}

	/**
	 * Take the T-shirt line's tax off, as an order whose T-shirt line is in Zero rate was
	 * charged: cart tax 1.20 (the Mug), total 31.20. Its class stays as it is.
	 *
	 * @param array $fixture See create_placed_order().
	 * @return WC_Order The order read back.
	 */
	private function untax_shirt( array $fixture ) {
		$order = wc_get_order( $fixture['order']->get_id() );
		$shirt = $order->get_item( $fixture['shirt'], false );
		$shirt->set_taxes( false );
		$shirt->save();
		foreach ( $order->get_taxes() as $tax_line ) {
			$tax_line->set_tax_total( 1.2 );
			$tax_line->save();
		}
		$order->set_cart_tax( 1.2 );
		$order->set_total( 31.2 );
		$order->save();
		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox Recalculate keeps a line in the tax class a per-customer woocommerce_product_get_tax_class filter gave it at checkout: the admin's Recalculate can't see the customer's class, and the product's own class did not change.
	 */
	public function test_recalculate_keeps_class_a_per_customer_filter_gave_the_line() {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$admin_id    = get_current_user_id();
		$filter      = static function ( $tax_class ) use ( $customer_id ) {
			return get_current_user_id() === $customer_id ? 'zero-rate' : $tax_class;
		};
		add_filter( 'woocommerce_product_get_tax_class', $filter );

		try {
			// Checkout: the customer is the current user, and each line gets the class the filter gives.
			wp_set_current_user( $customer_id );
			$fixture = $this->create_placed_order();
			wp_set_current_user( $admin_id );
			$this->assertSame( 'zero-rate', $fixture['order']->get_item( $fixture['shirt'] )->get_tax_class(), 'checkout gave the customer Zero rate' );
			$order = $this->untax_shirt( $fixture );

			$order = $this->press_recalculate( $order );
		} finally {
			remove_filter( 'woocommerce_product_get_tax_class', $filter );
		}

		$this->assertSame( 'zero-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps the class the customer got' );
		$this->assertSame( 'zero-rate', $order->get_item( $fixture['mug'] )->get_tax_class(), 'so does the Mug line' );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'the customer pays no tax' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox Recalculate keeps a line in a tax class code set on it on purpose, also after its product moved to another class.
	 */
	public function test_recalculate_keeps_class_set_on_the_line_in_code() {
		$fixture = $this->create_placed_order();
		$shirt   = $fixture['order']->get_item( $fixture['shirt'], false );
		$shirt->set_tax_class( 'zero-rate' );
		$shirt->save();
		$order = $this->untax_shirt( $fixture );
		$this->move_product( $order, $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $order );

		$this->assertSame( 'zero-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps the class set on it' );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: Zero rate' );
		$this->assertEqualsWithDelta( 1.20, $this->item_tax( $order, $fixture['mug'] ), 0.001, 'Mug: $20 at 6%' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox Recalculate keeps a line in a tax class a REST API request set on it, also after its product moved to another class.
	 */
	public function test_recalculate_keeps_class_set_on_the_line_through_rest() {
		$fixture = $this->create_placed_order();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $fixture['order']->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'line_items' => array(
						array(
							'id'        => $fixture['shirt'],
							'tax_class' => 'zero-rate',
						),
					),
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'REST update failed: ' . wp_json_encode( $response->get_data() ) );
		$this->start_new_request();

		$order = wc_get_order( $fixture['order']->get_id() );
		$this->assertSame( 'zero-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the request set Zero rate' );
		$this->move_product( $order, $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( $order );

		$this->assertSame( 'zero-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps the class the request set' );
		$this->assertEqualsWithDelta( 0.0, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: Zero rate' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox Recalculate keeps the class of a line saved before its origin was recorded, as before version 3.7.9, also after its product moved to another class.
	 */
	public function test_recalculate_keeps_class_of_line_with_no_record() {
		$fixture = $this->create_placed_order();
		$shirt   = $fixture['order']->get_item( $fixture['shirt'], false );
		$this->assertTrue( $shirt->meta_exists( self::ORIGIN_META ), 'a new line records where its class came from' );
		$shirt->delete_meta_data( self::ORIGIN_META );
		$shirt->save_meta_data();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps its class' );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertSame( '', $this->sent_tax_code( $this->requests[0], $order, $fixture['shirt'] ), 'the T-shirt is asked about in its own class' );
		$this->assertEqualsWithDelta( 0.60, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: $10 at 6%' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox Recalculate still moves a line whose product moved to another class after the line was added, when the order was saved in between.
	 */
	public function test_recalculate_moves_line_after_save_when_product_class_changed() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$order = $this->press_save( $fixture['order'] );
		$this->start_new_request();

		$order = $this->press_recalculate( $order );

		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line follows its product' );
		$this->assertEqualsWithDelta( 0.29, $this->item_tax( $order, $fixture['shirt'] ), 0.001, 'T-shirt: $10 at the clothing 2.9%' );
		$this->assertSame(
			array( 'Tax class of T-shirt changed from Standard to Clothing 20010 to match the product.' ),
			$this->class_notes( $order )
		);
	}

	/**
	 * @testdox A line Recalculate moved follows its product again when the product moves on, and stays when the product moves back to the class the line has.
	 */
	public function test_recalculate_moves_a_moved_line_again_when_product_moves_on() {
		$fixture = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		$order = $this->press_recalculate( $fixture['order'] );
		$this->assertSame( $this->clothing_slug, $order->get_item( $fixture['shirt'] )->get_tax_class() );
		$this->start_new_request();

		$this->move_product( $order, $fixture['shirt'], 'reduced-rate' );
		$order = $this->press_recalculate( $order );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the line follows its product again' );
		$this->start_new_request();

		$order = $this->press_recalculate( $order );
		$this->assertSame( 'reduced-rate', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'no change: the line stays' );
		$this->assertCount( 2, $this->class_notes( $order ), 'one note per move' );
	}

	/**
	 * @testdox Recalculate moves a variation line whose class is "Same as parent" when its parent product moves to another class.
	 */
	public function test_recalculate_moves_variation_line_when_parent_class_changes() {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Hoodie' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '10' );
		$variation->set_tax_class( 'parent' );
		$variation->save();
		$this->products[] = $variation;
		$this->products[] = $parent;

		$fixture = $this->create_placed_order();
		$order   = wc_get_order( $fixture['order']->get_id() );
		$hoodie  = $order->add_product( wc_get_product( $variation->get_id() ), 1 );
		$order->save();
		$this->start_new_request();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_item( $hoodie )->get_tax_class(), 'the line got its parent\'s Standard' );

		$parent = wc_get_product( $parent->get_id() );
		$parent->set_tax_class( $this->clothing_slug );
		$parent->save();
		// Recalculate is the next request: it reads the variation with its parent's class again.
		// WooCommerce's product instance cache keeps it for this request only.
		if ( class_exists( Automattic\WooCommerce\Internal\Caches\ProductCache::class ) ) {
			wc_get_container()->get( Automattic\WooCommerce\Internal\Caches\ProductCache::class )->remove( $variation->get_id() );
		}

		$order = wc_get_order( $order->get_id() );
		$order = $this->press_recalculate( $order );

		$this->assertSame( $this->clothing_slug, $order->get_item( $hoodie )->get_tax_class(), 'the Hoodie line follows its parent product' );
		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line stays' );
	}

	/**
	 * @testdox The order screen does not show the meta that records where a line's tax class came from.
	 */
	public function test_tax_class_origin_meta_is_hidden_on_order_screen() {
		$this->assertContains( self::ORIGIN_META, apply_filters( 'woocommerce_hidden_order_itemmeta', array() ) );
	}

	/**
	 * @testdox Recalculate keeps the class of a line whose record is malformed or no longer matches it, after its product moved: $record.
	 *
	 * @testWith ["not an array"]
	 *           ["copied not true"]
	 *           ["class changed without a save"]
	 *
	 * @param string $record Which record the line carries.
	 */
	public function test_recalculate_keeps_class_of_line_with_unusable_record( $record ) {
		$fixture = $this->create_placed_order();
		$values  = array(
			'not an array'                 => 'copied',
			'copied not true'              => array(
				'product_tax_class' => '',
				'copied'            => 1,
			),
			'class changed without a save' => array(
				'product_tax_class' => 'reduced-rate',
				'copied'            => true,
			),
		);
		$shirt   = $fixture['order']->get_item( $fixture['shirt'], false );
		$shirt->update_meta_data( self::ORIGIN_META, $values[ $record ] );
		$shirt->save_meta_data();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );

		$order = $this->press_recalculate( wc_get_order( $fixture['order']->get_id() ) );

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps its class' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox Recalculate keeps a line's class when a woocommerce_product_get_tax_class filter gives every visitor another class than the product's new own class: a checkout would not use the product's own class either.
	 */
	public function test_recalculate_keeps_class_when_a_filter_maps_the_products_new_class() {
		$clothing = $this->clothing_slug;
		$filter   = static function ( $tax_class ) use ( $clothing ) {
			return $clothing === $tax_class ? 'reduced-rate' : $tax_class;
		};
		$fixture  = $this->create_placed_order();
		$this->move_product( $fixture['order'], $fixture['shirt'], $this->clothing_slug );
		add_filter( 'woocommerce_product_get_tax_class', $filter );

		try {
			$order = $this->press_recalculate( wc_get_order( $fixture['order']->get_id() ) );
		} finally {
			remove_filter( 'woocommerce_product_get_tax_class', $filter );
		}

		$this->assertSame( '', $order->get_item( $fixture['shirt'] )->get_tax_class(), 'the T-shirt line keeps Standard, as before version 3.7.9' );
		$this->assertCount( 1, $this->requests, 'Recalculate asks the tax service once' );
		$this->assertSame( '', $this->sent_tax_code( $this->requests[0], $order, $fixture['shirt'] ), 'the T-shirt is asked about in its own class' );
		$this->assertSame( array(), $this->class_notes( $order ), 'no line moved' );
	}

	/**
	 * @testdox A new line copied from another line with its record keeps the record, so Recalculate treats it as the line it was copied from: $copied_line.
	 *
	 * @testWith ["a line whose class was copied from its product", "", "clothing"]
	 *           ["a line set to Zero rate on purpose", "zero-rate", "zero-rate"]
	 *
	 * @param string $copied_line Which line is copied.
	 * @param string $line_class  The class of the line copied.
	 * @param string $expected    The copy's class after Recalculate, "clothing" for the product's new class.
	 */
	public function test_new_line_copied_with_its_record_keeps_it( $copied_line, $line_class, $expected ) {
		$fixture = $this->create_placed_order();
		$order   = $fixture['order'];
		$shirt   = $order->get_item( $fixture['shirt'], false );
		if ( '' !== $line_class ) {
			$shirt->set_tax_class( $line_class );
			$shirt->save();
		}
		$this->move_product( $order, $fixture['shirt'], $this->clothing_slug );

		// Copied after the product moved, as a plugin copies a line with its props and meta.
		$copy = new WC_Order_Item_Product();
		$copy->set_props(
			array(
				'name'       => $shirt->get_name(),
				'product_id' => $shirt->get_product_id(),
				'quantity'   => $shirt->get_quantity(),
				'tax_class'  => $shirt->get_tax_class(),
				'subtotal'   => $shirt->get_subtotal(),
				'total'      => $shirt->get_total(),
			)
		);
		foreach ( $shirt->get_meta_data() as $meta ) {
			$copy->update_meta_data( $meta->key, $meta->value );
		}
		$order->add_item( $copy );
		$order->save();
		$this->start_new_request();

		$order = $this->press_recalculate( wc_get_order( $order->get_id() ) );

		$expected = 'clothing' === $expected ? $this->clothing_slug : $expected;
		$this->assertSame( $expected, $order->get_item( $copy->get_id() )->get_tax_class(), 'the copy is treated as the line it was copied from' );
	}

	/**
	 * @testdox A line added empty, then filled from another line with its record, keeps the record, as WooCommerce Subscriptions creates a renewal order's lines: $copied_line.
	 *
	 * @testWith ["a line whose class was copied from its product", "", "clothing"]
	 *           ["a line set to Zero rate on purpose", "zero-rate", "zero-rate"]
	 *
	 * @param string $copied_line Which line is copied.
	 * @param string $line_class  The class of the line copied.
	 * @param string $expected    The copy's class after Recalculate, "clothing" for the product's new class.
	 */
	public function test_line_saved_empty_then_filled_with_a_record_keeps_it( $copied_line, $line_class, $expected ) {
		$fixture = $this->create_placed_order();
		$order   = $fixture['order'];
		$shirt   = $order->get_item( $fixture['shirt'], false );
		if ( '' !== $line_class ) {
			$shirt->set_tax_class( $line_class );
			$shirt->save();
		}
		$this->move_product( $order, $fixture['shirt'], $this->clothing_slug );

		// Subscriptions adds the line with only a name and type, then copies the other
		// line's meta and props into it and saves it (wcs_create_order_from_subscription()).
		$copy_id = wc_add_order_item(
			$order->get_id(),
			array(
				'order_item_name' => $shirt->get_name(),
				'order_item_type' => 'line_item',
			)
		);
		$copy    = wc_get_order( $order->get_id() )->get_item( $copy_id, false );
		foreach ( $shirt->get_meta_data() as $meta ) {
			$copy->update_meta_data( $meta->key, $meta->value );
		}
		$copy->set_props(
			array(
				'product_id' => $shirt->get_product_id(),
				'quantity'   => $shirt->get_quantity(),
				'tax_class'  => $shirt->get_tax_class(),
				'subtotal'   => $shirt->get_subtotal(),
				'total'      => $shirt->get_total(),
			)
		);
		$copy->save();
		$this->start_new_request();

		$order = $this->press_recalculate( wc_get_order( $order->get_id() ) );

		$expected = 'clothing' === $expected ? $this->clothing_slug : $expected;
		$this->assertSame( $expected, $order->get_item( $copy_id )->get_tax_class(), 'the line is treated as the line it was filled from' );
	}
}
