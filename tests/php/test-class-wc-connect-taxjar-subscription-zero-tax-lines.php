<?php
/**
 * Tests for the $0 tax lines existing subscriptions got from lookups before 3.7.8.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\StoreNotices\StoreNoticesNotifier;

/**
 * Class WP_Test_WC_Connect_TaxJar_Subscription_Zero_Tax_Lines
 *
 * WOOTAX-428. Before 3.7.8 (WOOTAX-422, services#3076), a tax that did not apply still
 * got a tax line with $0, such as "State Tax 4%" on a $50 clothing item in Manhattan,
 * NY. WooCommerce Subscriptions copies a subscription's tax lines to every renewal order
 * and does not recalculate them, so each renewal of such a subscription got the same $0
 * lines. Just before a renewal order is created, the subscription's $0 tax lines from
 * rates a lookup wrote are removed, with a note, and the renewal copies the corrected
 * subscription. Nothing else changes: the totals, the orders the subscription already
 * created, and the merchant's own rates.
 *
 * Subscriptions is not installed in the test environment. The subscriptions here are
 * made as the old lookups left them, and renewals are created as
 * wcs_create_order_from_subscription() and wcs_create_renewal_order() (Subscriptions
 * 7.8 to 9.3) create them, through the same filters.
 *
 * Manhattan (10001): the fake TaxJar answers City 4.875% and State 4%, and nothing on
 * clothing under $110. Albany (12207): County 4% and State 4%, and only the county's on
 * clothing under $110.
 */
class WP_Test_WC_Connect_TaxJar_Subscription_Zero_Tax_Lines extends WC_Unit_Test_Case {

	/**
	 * Tax class of the clothing products. The code at the end goes to TaxJar.
	 */
	private const CLOTHING = 'Clothing 20010';

	/**
	 * How the fake tax service answers: 'answer', or an HTTP status for an outage.
	 *
	 * @var string|int
	 */
	private $taxjar = 'answer';

	/**
	 * Lookups sent to the fake tax service.
	 *
	 * @var int
	 */
	private $lookups = 0;

	/**
	 * Messages the integration logged.
	 *
	 * @var string[]
	 */
	private $logged = array();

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
	 * Hooks a test added, removed on tear down.
	 *
	 * @var array[] Hook name, callback, priority.
	 */
	private $hooks = array();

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
	}

	/**
	 * A New York store with automated taxes on, an empty rate table and a clothing class.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:NY' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'New York' );
		update_option( 'woocommerce_store_postcode', '10001' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );

		if ( ! in_array( sanitize_title( self::CLOTHING ), WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( self::CLOTHING );
		}

		$this->taxjar  = 'answer';
		$this->lookups = 0;
		$this->logged  = array();

		$this->integration = $this->make_integration();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Remove the fixture rows, products, options and hooks.
	 */
	public function tear_down() {
		foreach ( $this->hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->hooks = array();

		$this->reset_rate_table();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

		WC_Tax::delete_tax_class_by( 'slug', sanitize_title( self::CLOTHING ) );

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
		$logger->method( 'log' )->willReturnCallback(
			function ( $message ) {
				$this->logged[] = (string) $message;
			}
		);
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
					if ( is_object( $owner ) && ( $owner === $this->integration || $owner instanceof \Automattic\WCServices\Tax\SubscriptionTaxLineCorrection ) ) {
						remove_filter( $hook_name, $function, $priority );
					}
				}
			}
		}

		$this->integration = $this->make_integration();
	}

	/**
	 * Add a hook, removed on tear down.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 */
	private function add_hook( $hook, $callback, $priority = 10, $args = 1 ) {
		add_filter( $hook, $callback, $priority, $args );
		$this->hooks[] = array( $hook, $callback, $priority );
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
	 * The two places, as the customer's address, TaxJar's jurisdictions and its rates.
	 *
	 * @param string $place 'manhattan' or 'albany'.
	 * @return array
	 */
	private static function place( $place ) {
		if ( 'albany' === $place ) {
			return array(
				'address'       => array(
					'country'   => 'US',
					'state'     => 'NY',
					'postcode'  => '12207',
					'city'      => 'Albany',
					'address_1' => '1 Test St',
					'email'     => 'shopper@example.com',
				),
				'jurisdictions' => 'ALBANY ALBANY',
				// Component => rate, priority, and whether clothing under $110 is taxed.
				'rates'         => array(
					'county' => array( 0.04, 2, true ),
					'state'  => array( 0.04, 4, false ),
				),
			);
		}

		return array(
			'address'       => array(
				'country'   => 'US',
				'state'     => 'NY',
				'postcode'  => '10001',
				'city'      => 'New York',
				'address_1' => '1 Test St',
				'email'     => 'shopper@example.com',
			),
			'jurisdictions' => 'NEW YORK NEW YORK',
			'rates'         => array(
				'city'  => array( 0.04875, 1, false ),
				'state' => array( 0.04, 4, false ),
			),
		);
	}

	/**
	 * Fake tax service, through the proxy.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array
	 */
	public function fake_taxjar( $path, $args ) {
		++$this->lookups;
		$body = json_decode( $args['body'], true );

		if ( is_int( $this->taxjar ) ) {
			return array(
				'response' => array( 'code' => $this->taxjar ),
				'body'     => '{"error":"Error","detail":"Something went wrong"}',
			);
		}

		$place = self::place( '12207' === ( $body['to_zip'] ?? '' ) ? 'albany' : 'manhattan' );

		$line_items = array();
		$any_taxed  = false;
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$clothing = '20010' === (string) ( $line_item['product_tax_code'] ?? '' ) && (float) $line_item['unit_price'] < 110;
			$rates    = array();
			foreach ( $place['rates'] as $component => $rate ) {
				$rates[ $component . '_tax_rate' ] = ( ! $clothing || $rate[2] ) ? $rate[0] : 0;
			}
			$any_taxed    = $any_taxed || 0 < array_sum( $rates );
			$line_items[] = array_merge( array( 'id' => $line_item['id'] ), $rates, array( 'combined_tax_rate' => array_sum( $rates ) ) );
		}

		$shipping = array();
		foreach ( $place['rates'] as $component => $rate ) {
			$shipping[ $component . '_tax_rate' ] = $any_taxed ? $rate[0] : 0;
		}

		$names = explode( ' ', $place['jurisdictions'] );

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => array_sum( $shipping ),
						'has_nexus'       => true,
						'freight_taxable' => true,
						'jurisdictions'   => array(
							'country' => 'US',
							'state'   => 'NY',
							'county'  => count( $names ) > 2 ? $names[0] . ' ' . $names[1] : $names[0],
							'city'    => count( $names ) > 2 ? $names[2] . ' ' . $names[3] : $names[1],
						),
						'breakdown'       => array(
							'line_items' => $line_items,
							'shipping'   => array_merge( $shipping, array( 'combined_tax_rate' => array_sum( $shipping ) ) ),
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
	 * The rate rows a lookup before 3.7.8 left for a place, in one tax class: one per tax
	 * TaxJar answered, limited to the place's postcode and city.
	 *
	 * @param string $place     'manhattan' or 'albany'.
	 * @param string $tax_class Tax class: the clothing class, or '' for the standard class.
	 * @return int[] Rate id by component.
	 */
	private function lookup_rows( $place, $tax_class = self::CLOTHING ) {
		$place = self::place( $place );
		$ids   = array();

		foreach ( $place['rates'] as $component => $rate ) {
			$id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'NY',
					'tax_rate'          => wc_format_decimal( $rate[0] * 100, 4 ),
					'tax_rate_name'     => $place['jurisdictions'] . ' : ' . ucwords( $component ) . ' Tax',
					'tax_rate_priority' => $rate[1],
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => sanitize_title( $tax_class ),
				)
			);
			WC_Tax::_update_tax_rate_postcodes( $id, $place['address']['postcode'] );
			WC_Tax::_update_tax_rate_cities( $id, strtoupper( $place['address']['city'] ) );

			$ids[ $component ] = $id;
		}

		return $ids;
	}

	/**
	 * A rate row the merchant entered for New York, limited to no place.
	 *
	 * @param string $name     Row name.
	 * @param int    $priority Priority.
	 * @return int Rate id.
	 */
	private function merchant_row( $name, $priority ) {
		return WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => sanitize_title( self::CLOTHING ),
			)
		);
	}

	/**
	 * A product, clothing unless another tax class is given.
	 *
	 * @param string $name      Name.
	 * @param float  $price     Price.
	 * @param string $tax_class Tax class: the clothing class, or '' for the standard class.
	 * @return WC_Product
	 */
	private function product( $name, $price, $tax_class = self::CLOTHING ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( $name );
		$product->set_regular_price( (string) $price );
		$product->set_tax_class( sanitize_title( $tax_class ) );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * A subscription as a checkout before 3.7.8 left it: its items' tax by rate id, $0
	 * entries too, and one tax line for each rate any item has an entry under.
	 *
	 * @param string $place    'manhattan' or 'albany'.
	 * @param array  $lines    Each: name, price, tax by rate id, and optionally the tax
	 *                         class (clothing when not given).
	 * @param array  $shipping Shipping cost and its tax by rate id, or an empty array.
	 * @return WC_Order The subscription, read back.
	 */
	private function existing_subscription( $place, array $lines, array $shipping = array() ) {
		$address      = self::place( $place )['address'];
		$subscription = new WC_Subscription();
		$subscription->set_address( $address, 'billing' );
		$subscription->set_address( $address, 'shipping' );
		$subscription->set_status( 'active' );

		$line_taxes = array();
		$cart_tax   = 0.0;
		$subtotal   = 0.0;
		foreach ( $lines as $line ) {
			$product = $this->product( $line['name'], $line['price'], $line['class'] ?? self::CLOTHING );
			$item    = new WC_Order_Item_Product();
			$item->set_props(
				array(
					'name'       => $line['name'],
					'product_id' => $product->get_id(),
					'quantity'   => 1,
					'tax_class'  => $product->get_tax_class(),
					'subtotal'   => $line['price'],
					'total'      => $line['price'],
					'taxes'      => array(
						'total'    => $line['taxes'],
						'subtotal' => $line['taxes'],
					),
				)
			);
			$subscription->add_item( $item );

			foreach ( $line['taxes'] as $rate_id => $tax ) {
				$line_taxes[ $rate_id ] = ( $line_taxes[ $rate_id ] ?? 0.0 ) + $tax;
			}
			$cart_tax += array_sum( $line['taxes'] );
			$subtotal += $line['price'];
		}

		$shipping_taxes = array();
		$shipping_tax   = 0.0;
		$shipping_total = 0.0;
		if ( $shipping ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_props(
				array(
					'method_title' => 'Flat rate',
					'method_id'    => 'flat_rate',
					'total'        => $shipping['total'],
					'taxes'        => array( 'total' => $shipping['taxes'] ),
				)
			);
			$subscription->add_item( $item );
			$shipping_taxes = $shipping['taxes'];
			$shipping_tax   = array_sum( $shipping['taxes'] );
			$shipping_total = $shipping['total'];
		}

		foreach ( array_keys( $line_taxes + $shipping_taxes ) as $rate_id ) {
			$tax_line = new WC_Order_Item_Tax();
			$tax_line->set_props(
				array(
					'rate_id'            => $rate_id,
					'rate_code'          => WC_Tax::get_rate_code( $rate_id ),
					'label'              => WC_Tax::get_rate_label( $rate_id ),
					'compound'           => false,
					'rate_percent'       => WC_Tax::get_rate_percent_value( $rate_id ),
					'tax_total'          => $line_taxes[ $rate_id ] ?? 0,
					'shipping_tax_total' => $shipping_taxes[ $rate_id ] ?? 0,
				)
			);
			$subscription->add_item( $tax_line );
		}

		$subscription->set_cart_tax( $cart_tax );
		$subscription->set_shipping_total( $shipping_total );
		$subscription->set_shipping_tax( $shipping_tax );
		$subscription->set_total( $subtotal + $shipping_total + $cart_tax + $shipping_tax );
		$subscription->save();

		return wc_get_order( $subscription->get_id() );
	}

	/**
	 * Copy the subscription's items and tax lines to a new order, as
	 * wcs_create_order_from_subscription() does, through the filters it applies.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @param bool     $filtered     Whether to apply the filters Subscriptions applies.
	 * @return WC_Order The new order.
	 */
	private function copy_subscription( WC_Order $subscription, $filtered ) {
		$new_order = wc_create_order();
		$new_order->set_address( $subscription->get_address( 'billing' ), 'billing' );
		$new_order->set_address( $subscription->get_address( 'shipping' ), 'shipping' );

		// wcs_copy_order_meta() copies the meta and the totals first.
		foreach ( $subscription->get_meta_data() as $meta ) {
			$new_order->update_meta_data( $meta->key, $meta->value );
		}
		$new_order->set_cart_tax( $subscription->get_cart_tax() );
		$new_order->set_shipping_total( $subscription->get_shipping_total() );
		$new_order->set_shipping_tax( $subscription->get_shipping_tax() );
		$new_order->set_total( $subscription->get_total() );
		$new_order->save();

		$items = $subscription->get_items( array( 'line_item', 'fee', 'shipping', 'tax', 'coupon' ) );
		if ( $filtered ) {
			$items = apply_filters( 'wcs_new_order_items', $items, $new_order, $subscription );
			$items = apply_filters( 'wcs_renewal_order_items', $items, $new_order, $subscription );
		}

		foreach ( $items as $item ) {
			$copy = null;
			if ( $item instanceof WC_Order_Item_Product ) {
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
			} elseif ( $item instanceof WC_Order_Item_Shipping ) {
				$copy = new WC_Order_Item_Shipping();
				$copy->set_props(
					array(
						'method_title' => $item->get_method_title(),
						'method_id'    => $item->get_method_id(),
						'total'        => $item->get_total(),
						'taxes'        => $item->get_taxes(),
					)
				);
			} elseif ( $item instanceof WC_Order_Item_Tax ) {
				$copy = new WC_Order_Item_Tax();
				$copy->set_props(
					array(
						'rate_id'            => $item->get_rate_id(),
						'rate_code'          => $item->get_rate_code(),
						'label'              => $item->get_label(),
						'compound'           => $item->get_compound(),
						'tax_total'          => $item->get_tax_total(),
						'shipping_tax_total' => $item->get_shipping_tax_total(),
						'rate_percent'       => $item->get_rate_percent(),
					)
				);
			}
			if ( $copy ) {
				$new_order->add_item( $copy );
			}
		}
		$new_order->save();

		return wc_get_order( $new_order->get_id() );
	}

	/**
	 * An order the subscription created before this update, without the filters: its
	 * sign-up order or an earlier renewal.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @param bool     $paid         Whether it was paid.
	 * @return WC_Order The order, read back.
	 */
	private function earlier_order( WC_Order $subscription, $paid ) {
		$order = $this->copy_subscription( $subscription, false );
		if ( $paid ) {
			$order->set_date_paid( time() - DAY_IN_SECONDS );
			$order->set_status( 'completed' );
		}
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Create a renewal order, as wcs_create_renewal_order() does: the order is created
	 * from the subscription, then wcs_renewal_order_created filters it.
	 *
	 * @param WC_Order $subscription The subscription, as Subscriptions loads it.
	 * @return WC_Order The renewal order, read back.
	 */
	private function renew( WC_Order $subscription ) {
		$renewal = $this->copy_subscription( $subscription, true );
		$renewal = apply_filters( 'wcs_renewal_order_created', $renewal, $subscription );
		$this->assertInstanceOf( WC_Order::class, $renewal );

		return wc_get_order( $renewal->get_id() );
	}

	/**
	 * Update an order through the REST API.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $body  Request body.
	 * @return WC_Order The order read back.
	 */
	private function rest_update( WC_Order $order, array $body ) {
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'REST request failed: ' . wp_json_encode( $response->get_data() ) );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Each tax line of an order, as "label: tax".
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private static function tax_lines( WC_Order $order ) {
		$lines = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$lines[] = $tax_line->get_label() . ': ' . wc_format_decimal( (float) $tax_line->get_tax_total() + (float) $tax_line->get_shipping_tax_total(), 2 );
		}
		sort( $lines );

		return $lines;
	}

	/**
	 * The rate ids of an item's tax entries, 'total' and 'subtotal'.
	 *
	 * @param WC_Order_Item $item Item.
	 * @return array
	 */
	private static function entry_rate_ids( WC_Order_Item $item ) {
		$taxes = $item->get_taxes();

		return array(
			'total'    => array_map( 'intval', array_keys( $taxes['total'] ?? array() ) ),
			'subtotal' => array_map( 'intval', array_keys( $taxes['subtotal'] ?? array() ) ),
		);
	}

	/**
	 * Press Update on the subscription's order screen: wc_save_order_items() with the
	 * fields the browser posts (html-order-item.php, html-order-shipping.php). Every line
	 * has a tax field for each tax line of the order, holding the tax the line carries
	 * under that rate, or nothing; WooCommerce saves an empty field as ''.
	 *
	 * @param WC_Order $order The subscription.
	 * @return WC_Order The subscription read back.
	 */
	private function update_on_order_screen( WC_Order $order ) {
		$order    = wc_get_order( $order->get_id() );
		$rate_ids = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$rate_ids[] = (int) $tax_line->get_rate_id();
		}

		$form = array();
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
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

		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$taxes = $item->get_taxes();

			$form['shipping_method_id'][]              = $item_id;
			$form['shipping_method'][ $item_id ]       = $item->get_method_id();
			$form['shipping_method_title'][ $item_id ] = $item->get_method_title();
			$form['shipping_cost'][ $item_id ]         = (string) $item->get_total();
			foreach ( $rate_ids as $rate_id ) {
				$form['shipping_taxes'][ $item_id ][ $rate_id ] = (string) ( $taxes['total'][ $rate_id ] ?? '' );
			}
		}

		wc_save_order_items( $order->get_id(), $form );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * The notes the correction added to an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function correction_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ),
				static function ( $note ) {
					return false !== strpos( $note, 'Earlier tax lookups added these taxes with no amount' );
				}
			)
		);
	}

	/**
	 * The Manhattan subscription of the issue: a $50 clothing item and $10 shipping, with
	 * "City 4.875% $0" and "State 4% $0".
	 *
	 * @return array{subscription: WC_Order, rows: int[]}
	 */
	private function manhattan_subscription() {
		$rows = $this->lookup_rows( 'manhattan' );

		$subscription = $this->existing_subscription(
			'manhattan',
			array(
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => array(
						$rows['city']  => 0,
						$rows['state'] => 0,
					),
				),
			),
			array(
				'total' => 10,
				'taxes' => array(
					$rows['city']  => 0,
					$rows['state'] => 0,
				),
			)
		);

		return array(
			'subscription' => $subscription,
			'rows'         => $rows,
		);
	}

	/**
	 * An Albany subscription a checkout before 3.7.8 left: a $150 Box in the standard
	 * class and a $50 clothing T-shirt, with $10 Flat rate shipping. Each is taxed under
	 * the rows of its own class, so the two classes have a County Tax and a State Tax row
	 * each, with the same labels. The T-shirt has "State Tax 4% $0". Total $224.80.
	 *
	 * @param bool $zero_entry Whether the T-shirt has the $0 State entry, as before 3.7.8;
	 *                         false for a subscription bought since.
	 * @return array{subscription: WC_Order, standard: int[], clothing: int[]}
	 */
	private function albany_box_subscription( $zero_entry = true ) {
		$standard = $this->lookup_rows( 'albany', '' );
		$clothing = $this->lookup_rows( 'albany' );

		$subscription = $this->existing_subscription(
			'albany',
			array(
				array(
					'name'  => 'Box',
					'price' => 150,
					'class' => '',
					'taxes' => array(
						$standard['county'] => 6,
						$standard['state']  => 6,
					),
				),
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => $zero_entry
						? array(
							$clothing['county'] => 2,
							$clothing['state']  => 0,
						)
						: array( $clothing['county'] => 2 ),
				),
			),
			array(
				'total' => 10,
				'taxes' => array(
					$standard['county'] => 0.4,
					$standard['state']  => 0.4,
				),
			)
		);
		$this->assertSame( '224.80', $subscription->get_total() );

		return array(
			'subscription' => $subscription,
			'standard'     => $standard,
			'clothing'     => $clothing,
		);
	}

	// -------------------------------------------------------------------------
	// The acceptance criteria
	// -------------------------------------------------------------------------

	/**
	 * @testdox An existing $50 clothing subscription in Manhattan with "City 4.875% $0" and "State 4% $0" has no tax lines after its next renewal, and the same total; nothing asks TaxJar.
	 */
	public function test_manhattan_subscription_loses_its_zero_tax_lines() {
		$fixture      = $this->manhattan_subscription();
		$subscription = $fixture['subscription'];
		$this->assertCount( 2, $subscription->get_taxes(), 'As the old lookup left it' );
		$this->assertSame( '60.00', $subscription->get_total() );

		$this->start_new_request();
		$this->renew( $subscription );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( array(), $subscription->get_taxes(), 'No tax lines' );
		$this->assertSame( '60.00', $subscription->get_total(), 'Same total' );
		$this->assertEqualsWithDelta( 0.0, (float) $subscription->get_total_tax(), 0.001 );
		foreach ( $subscription->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
			$this->assertSame( array(), array_filter( self::entry_rate_ids( $item ) ), $item->get_name() . ' has no tax entries' );
		}
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox Its next renewal order has no tax lines, $0 tax, and the same total as the renewal before it.
	 */
	public function test_next_renewal_has_no_tax_lines_and_the_same_total() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$before       = $this->earlier_order( $subscription, true );

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$this->assertSame( array(), $renewal->get_taxes(), 'No tax lines' );
		$this->assertEqualsWithDelta( 0.0, (float) $renewal->get_total_tax(), 0.001, '$0 tax' );
		$this->assertSame( $before->get_total(), $renewal->get_total(), 'Same total as the renewal before it' );
		$this->assertSame( '60.00', $renewal->get_total() );
		foreach ( $renewal->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
			$this->assertSame( array(), array_filter( self::entry_rate_ids( $item ) ), $item->get_name() . ' has no tax entries' );
		}
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox Its earlier sign-up and renewal orders, paid or not, still have their $0 lines.
	 */
	public function test_earlier_orders_keep_their_zero_tax_lines() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$signup       = $this->earlier_order( $subscription, true );
		$paid_renewal = $this->earlier_order( $subscription, true );
		$unpaid       = $this->earlier_order( $subscription, false );
		$expected     = self::tax_lines( $signup );
		$this->assertCount( 2, $expected );

		$this->start_new_request();
		$this->renew( $subscription );

		foreach ( array( $signup, $paid_renewal, $unpaid ) as $order ) {
			$order = wc_get_order( $order->get_id() );
			$this->assertSame( $expected, self::tax_lines( $order ), 'Order #' . $order->get_id() . ' keeps its tax lines' );
			$this->assertSame( '60.00', $order->get_total() );
			$this->assertSame( array(), $this->correction_notes( $order ), 'No note on the order' );
		}
	}

	/**
	 * @testdox The subscription gets a note that says which tax lines were removed and why.
	 */
	public function test_subscription_gets_a_note() {
		$subscription = $this->manhattan_subscription()['subscription'];

		$this->start_new_request();
		$this->renew( $subscription );

		$notes = $this->correction_notes( $subscription );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Removed tax lines that charged no tax from this subscription:', $notes[0] );
		// Checkout stores the label without the county and city (see cleanup_tax_label()).
		$this->assertStringContainsString( 'City Tax (4.875%), State Tax (4%).', $notes[0] );
		$this->assertStringContainsString( 'The subscription\'s total does not change', $notes[0] );
	}

	/**
	 * @testdox Albany subscription with a $150 and a $50 clothing item: State 4% and County stay, the $50 item loses its $0 State entry, and the total does not change.
	 */
	public function test_albany_subscription_keeps_the_taxed_lines() {
		$rows         = $this->lookup_rows( 'albany' );
		$subscription = $this->existing_subscription(
			'albany',
			array(
				array(
					'name'  => 'Coat',
					'price' => 150,
					'taxes' => array(
						$rows['county'] => 6,
						$rows['state']  => 6,
					),
				),
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => array(
						$rows['county'] => 2,
						$rows['state']  => 0,
					),
				),
			)
		);
		$this->assertSame( '214.00', $subscription->get_total() );

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$expected = array( 'County Tax: 8.00', 'State Tax: 6.00' );
		foreach ( array( wc_get_order( $subscription->get_id() ), $renewal ) as $order ) {
			$this->assertSame( $expected, self::tax_lines( $order ), 'State and County stay' );
			$this->assertSame( '214.00', $order->get_total(), 'Total unchanged' );
			$items = array_values( $order->get_items() );
			$this->assertSame(
				array(
					'total'    => array( $rows['county'], $rows['state'] ),
					'subtotal' => array( $rows['county'], $rows['state'] ),
				),
				self::entry_rate_ids( $items[0] ),
				'The $150 item keeps both'
			);
			$this->assertSame(
				array(
					'total'    => array( $rows['county'] ),
					'subtotal' => array( $rows['county'] ),
				),
				self::entry_rate_ids( $items[1] ),
				'The $50 item has no State entry'
			);
		}

		$notes = $this->correction_notes( $subscription );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Removed State Tax (4%) from the items it charged no tax on: T-shirt.', $notes[0] );
		$this->assertStringNotContainsString( 'Removed tax lines', $notes[0] );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox A subscription left with no tax lines gets the "no tax charged" record, and so does its renewal order; a save of the unpaid renewal that changes nothing keeps $0 and asks nothing.
	 */
	public function test_subscription_left_without_tax_lines_gets_the_record() {
		$subscription = $this->manhattan_subscription()['subscription'];

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$this->assertSame( 'yes', wc_get_order( $subscription->get_id() )->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'The subscription' );
		$this->assertSame( 'yes', $renewal->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Its renewal order' );

		// The saved rates would tax the $50 T-shirt at 8.875% without the record.
		$this->start_new_request();
		$renewal = $this->rest_update( $renewal, array( 'billing' => array( 'first_name' => 'Ann' ) ) );

		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
		$this->assertEqualsWithDelta( 0.0, (float) $renewal->get_total_tax(), 0.001, 'Still $0' );
		$this->assertSame( '60.00', $renewal->get_total() );
		$this->assertSame( array(), $renewal->get_taxes() );
	}

	/**
	 * @testdox A $0 line from a rate the merchant entered stays, also one named like a lookup's; the lookup's $0 line goes and the subscription gets no "no tax charged" record.
	 */
	public function test_merchant_zero_rate_line_stays() {
		$rows      = $this->lookup_rows( 'manhattan' );
		$zero_rate = $this->merchant_row( 'Zero rate', 5 );
		$lookalike = $this->merchant_row( 'State Tax', 6 );

		$subscription = $this->existing_subscription(
			'manhattan',
			array(
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => array(
						$rows['city'] => 0,
						$zero_rate    => 0,
						$lookalike    => 0,
					),
				),
			)
		);

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		foreach ( array( wc_get_order( $subscription->get_id() ), $renewal ) as $order ) {
			$this->assertSame( array( 'State Tax: 0.00', 'Zero rate: 0.00' ), self::tax_lines( $order ), 'The merchant\'s lines stay' );
			$this->assertSame(
				array(
					'total'    => array( $zero_rate, $lookalike ),
					'subtotal' => array( $zero_rate, $lookalike ),
				),
				self::entry_rate_ids( current( $order->get_items() ) )
			);
			$this->assertSame( '50.00', $order->get_total() );
			$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'It has tax lines' );
		}
		$this->assertCount( 1, $this->correction_notes( $subscription ) );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox A subscription with only taxed lines is not changed and gets no note.
	 */
	public function test_subscription_with_only_taxed_lines_is_not_changed() {
		$rows           = $this->lookup_rows( 'manhattan' );
		$subscription   = $this->existing_subscription(
			'manhattan',
			array(
				array(
					'name'  => 'Coat',
					'price' => 150,
					'taxes' => array(
						$rows['city']  => 7.31,
						$rows['state'] => 6,
					),
				),
			)
		);
		$expected_lines = self::tax_lines( $subscription );
		$expected_taxes = current( $subscription->get_items() )->get_taxes();
		$saved_on       = $subscription->get_date_modified();

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( $expected_lines, self::tax_lines( $subscription ) );
		$this->assertSame( $expected_taxes, current( $subscription->get_items() )->get_taxes() );
		$this->assertEquals( $saved_on, $subscription->get_date_modified(), 'Not saved' );
		$this->assertSame( $expected_lines, self::tax_lines( $renewal ) );
		$this->assertSame( '163.31', $renewal->get_total() );
		$this->assertSame( array(), $this->correction_notes( $subscription ), 'No note' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_no_tax_charged' ) );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox A subscription corrected once is not corrected or noted again at its next renewal.
	 */
	public function test_subscription_is_corrected_once() {
		$subscription = $this->manhattan_subscription()['subscription'];

		$this->start_new_request();
		$first = $this->renew( $subscription );
		$this->start_new_request();
		$second = $this->renew( wc_get_order( $subscription->get_id() ) );

		$this->assertCount( 1, $this->correction_notes( $subscription ), 'One note' );
		$this->assertSame( array(), $second->get_taxes() );
		$this->assertSame( $first->get_total(), $second->get_total() );
		$this->assertSame( 'yes', $second->get_meta( '_wc_connect_taxjar_no_tax_charged' ) );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * Throw from a hook while the correction runs, that is while Subscriptions filters
	 * the renewal's items through wcs_renewal_order_items.
	 *
	 * @param string $hook Hook to throw from.
	 */
	private function fail_during_correction( $hook ) {
		$armed = false;
		$this->add_hook(
			'wcs_renewal_order_items',
			static function ( $items ) use ( &$armed ) {
				$armed = true;
				return $items;
			},
			9
		);
		$this->add_hook(
			'wcs_renewal_order_items',
			static function ( $items ) use ( &$armed ) {
				$armed = false;
				return $items;
			},
			11
		);
		$this->add_hook(
			$hook,
			static function ( $value ) use ( &$armed ) {
				if ( $armed ) {
					throw new Exception( 'The database went away' );
				}
				return $value;
			}
		);
	}

	/**
	 * @testdox When the correction fails before it changes anything, the renewal order is still created as before, with the $0 lines, and can be paid; the subscription is unchanged and the failure is logged.
	 */
	public function test_failure_does_not_stop_the_renewal() {
		$subscription    = $this->manhattan_subscription()['subscription'];
		$subscription_id = $subscription->get_id();
		$expected        = self::tax_lines( $subscription );

		$this->start_new_request();
		$this->fail_during_correction( 'woocommerce_order_item_get_taxes' );
		$renewal = $this->renew( $subscription );

		$this->assertSame( $expected, self::tax_lines( $renewal ), 'The renewal copies the lines as before' );
		$this->assertSame( '60.00', $renewal->get_total() );
		foreach ( $renewal->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
			$this->assertCount( 2, self::entry_rate_ids( $item )['total'], $item->get_name() . ' keeps its entries' );
		}
		$subscription = wc_get_order( $subscription_id );
		$this->assertSame( $expected, self::tax_lines( $subscription ), 'The subscription is unchanged' );
		$this->assertSame( array(), $this->correction_notes( $subscription ) );
		$logged = implode( "\n", $this->logged );
		$this->assertStringContainsString( 'Could not remove the $0 tax lines of subscription #' . $subscription_id, $logged );
		$this->assertStringContainsString( 'The database went away', $logged );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );

		$renewal->payment_complete();
		$this->assertSame( 'processing', wc_get_order( $renewal->get_id() )->get_status(), 'Paid' );
	}

	/**
	 * @testdox When the correction fails after it saved the subscription, the renewal order copies the corrected subscription and can be paid; the failure is logged.
	 */
	public function test_failure_after_the_save_copies_the_corrected_subscription() {
		$subscription    = $this->manhattan_subscription()['subscription'];
		$subscription_id = $subscription->get_id();

		$this->start_new_request();
		$this->fail_during_correction( 'woocommerce_new_order_note_data' );
		$renewal = $this->renew( $subscription );

		$this->assertSame( array(), wc_get_order( $subscription_id )->get_taxes(), 'The subscription was corrected' );
		$this->assertSame( array(), $renewal->get_taxes(), 'The renewal copies it' );
		$this->assertSame( '60.00', $renewal->get_total() );
		$this->assertStringContainsString( 'but could not finish: The database went away', implode( "\n", $this->logged ) );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );

		$renewal->payment_complete();
		$this->assertSame( 'processing', wc_get_order( $renewal->get_id() )->get_status(), 'Paid' );
	}

	// -------------------------------------------------------------------------
	// N-729's checks: the record after services#3103, its renewal lookup, locked orders
	// -------------------------------------------------------------------------

	/**
	 * @testdox After services#3103, an edit of the unpaid renewal that changes its amounts asks TaxJar, and the record keeps it at no tax while TaxJar taxes none of it.
	 */
	public function test_amount_edit_of_the_unpaid_renewal_asks_taxjar() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$this->start_new_request();
		$renewal = $this->rest_update(
			$renewal,
			array(
				'line_items' => array(
					array(
						'id'       => current( $renewal->get_items() )->get_id(),
						'quantity' => 2,
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertSame( 1, $this->lookups, 'TaxJar is asked' );
		$this->assertEqualsWithDelta( 0.0, (float) $renewal->get_total_tax(), 0.001, 'TaxJar taxes none of it' );
		$this->assertSame( array(), $renewal->get_taxes() );
		$this->assertSame( 'yes', $renewal->get_meta( '_wc_connect_taxjar_no_tax_charged' ) );
	}

	/**
	 * @testdox A corrected renewal order once paid is locked: an edit asks nothing and it stays at no tax.
	 */
	public function test_paid_renewal_is_locked() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$this->start_new_request();
		$renewal = $this->renew( $subscription );
		$renewal->set_date_paid( time() );
		$renewal->set_status( 'processing' );
		$renewal->save();

		$this->start_new_request();
		$renewal = $this->rest_update(
			$renewal,
			array(
				'line_items' => array(
					array(
						'id'       => current( $renewal->get_items() )->get_id(),
						'quantity' => 2,
						'subtotal' => '100.00',
						'total'    => '100.00',
					),
				),
			)
		);

		$this->assertSame( 0, $this->lookups, 'No TaxJar request for a locked order' );
		$this->assertEqualsWithDelta( 0.0, (float) $renewal->get_total_tax(), 0.001, 'Still no tax' );
		$this->assertSame( array(), $renewal->get_taxes() );
	}

	/**
	 * @testdox A subscription with $0 lines whose last lookup got no answer (services#3103) is left to the lookup its renewal makes: both end with no tax lines, the record and no mark.
	 */
	public function test_unanswered_subscription_with_zero_lines_is_looked_up_at_renewal() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$subscription->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', (string) $subscription->get_id() );
		$subscription->save();

		$this->start_new_request();
		$renewal = $this->renew( wc_get_order( $subscription->get_id() ) );

		$this->assertSame( 1, $this->lookups, 'One TaxJar request for the subscription; the renewal\'s is answered from the cache' );
		foreach ( array( wc_get_order( $subscription->get_id() ), $renewal ) as $order ) {
			$this->assertSame( array(), $order->get_taxes(), 'No tax lines' );
			$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
			$this->assertSame( '60.00', $order->get_total() );
			$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar taxed none of it' );
			$this->assertNotSame( (string) $order->get_id(), (string) $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked' );
		}
		$this->assertSame( array(), $this->correction_notes( $subscription ), 'The lookup took the lines off, not the correction' );
	}

	/**
	 * @testdox A subscription with $0 lines whose last lookup got no answer, renewed while TaxJar still does not answer: its lines stay, the renewal charges what the renewal before it charged, and both stay marked.
	 *
	 * Without its $0 lines, the store's saved rates would tax the renewal's $50 T-shirt at
	 * 8.875%: $64.44.
	 */
	public function test_unanswered_subscription_with_zero_lines_renewed_during_an_outage() {
		$subscription = $this->manhattan_subscription()['subscription'];
		$subscription->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', (string) $subscription->get_id() );
		$subscription->save();
		$before = $this->earlier_order( $subscription, true );

		$this->start_new_request();
		$this->taxjar = 503;
		$renewal      = $this->renew( wc_get_order( $subscription->get_id() ) );

		$this->assertSame( 1, $this->lookups, 'One failed TaxJar request (services#3103\'s, for the subscription)' );
		$this->assertSame( $before->get_total(), $renewal->get_total(), 'The same total as the renewal before it' );
		$this->assertSame( (string) $renewal->get_id(), $renewal->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The renewal is marked' );
		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertSame( (string) $subscription->get_id(), $subscription->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The subscription stays marked' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'Its tax is not known: no record' );
		$this->assertCount( 2, $subscription->get_taxes(), 'Its lines stay until TaxJar answers' );
		$this->assertSame( array(), $this->correction_notes( $subscription ) );
	}

	/**
	 * @testdox A $0 line whose rate row a later lookup deleted is removed too: its label is a lookup's.
	 */
	public function test_zero_line_of_a_deleted_lookup_row_is_removed() {
		$fixture = $this->manhattan_subscription();
		WC_Tax::_delete_tax_rate( $fixture['rows']['city'] );

		$this->start_new_request();
		$renewal = $this->renew( $fixture['subscription'] );

		$this->assertSame( array(), wc_get_order( $fixture['subscription']->get_id() )->get_taxes() );
		$this->assertSame( array(), $renewal->get_taxes() );
		$this->assertSame( '60.00', $renewal->get_total() );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	// -------------------------------------------------------------------------
	// Review: the order screen's Update, and the note
	// -------------------------------------------------------------------------

	/**
	 * @testdox Update on the order screen writes '' under every tax line for a line with no tax there; a renewal after it neither changes the subscription nor adds a note, for a corrected subscription and for one bought since 3.7.8.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $corrected Whether the subscription was corrected before (else bought since 3.7.8, with no $0 entry).
	 */
	public function test_update_on_order_screen_adds_no_note_at_the_next_renewal( $corrected ) {
		$fixture      = $this->albany_box_subscription( $corrected );
		$subscription = $fixture['subscription'];
		if ( $corrected ) {
			$this->start_new_request();
			$this->renew( $subscription );
		}
		$notes_before = $this->correction_notes( $subscription );
		$this->assertCount( $corrected ? 1 : 0, $notes_before );

		for ( $round = 1; $round <= 2; $round++ ) {
			$this->start_new_request();
			$subscription = $this->update_on_order_screen( $subscription );
			$box_taxes    = current( $subscription->get_items() )->get_taxes();
			$this->assertSame( '', $box_taxes['total'][ $fixture['clothing']['county'] ] ?? null, 'The order screen wrote \'\' under the T-shirt\'s County Tax row on the Box' );
			$expected_lines = self::tax_lines( $subscription );
			$expected_taxes = array();
			foreach ( $subscription->get_items( array( 'line_item', 'shipping' ) ) as $item_id => $item ) {
				$expected_taxes[ $item_id ] = $item->get_taxes();
			}

			$this->start_new_request();
			$renewal = $this->renew( $subscription );

			$subscription = wc_get_order( $subscription->get_id() );
			$this->assertSame( $notes_before, $this->correction_notes( $subscription ), 'Round ' . $round . ': no new note' );
			$this->assertSame( $expected_lines, self::tax_lines( $subscription ), 'Round ' . $round . ': the tax lines stay' );
			foreach ( $subscription->get_items( array( 'line_item', 'shipping' ) ) as $item_id => $item ) {
				$this->assertSame( $expected_taxes[ $item_id ], $item->get_taxes(), 'Round ' . $round . ': ' . $item->get_name() . ' keeps its entries' );
			}
			$this->assertSame( '224.80', $renewal->get_total(), 'Round ' . $round . ': the renewal\'s total' );
			$this->assertSame( array( 'County Tax: 2.00', 'County Tax: 6.40', 'State Tax: 6.40' ), self::tax_lines( $renewal ) );
		}
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox An Albany subscription from before 3.7.8, updated on the order screen and then renewed: the note names the $0 State Tax line it removed, and not the Box or the shipping, which still pay County Tax; the '' entries under the removed line go with it, and the total does not change.
	 */
	public function test_note_after_update_on_order_screen_names_only_the_zero_entries() {
		$fixture      = $this->albany_box_subscription();
		$subscription = $this->update_on_order_screen( $fixture['subscription'] );

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$subscription = wc_get_order( $subscription->get_id() );
		$notes        = $this->correction_notes( $subscription );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Removed tax lines that charged no tax from this subscription: State Tax (4%).', $notes[0] );
		$this->assertStringNotContainsString( 'from the items it charged no tax on', $notes[0] );
		$this->assertStringNotContainsString( 'Box', $notes[0] );
		$this->assertStringNotContainsString( 'Flat rate', $notes[0] );

		foreach ( array( $subscription, $renewal ) as $order ) {
			$this->assertSame( array( 'County Tax: 2.00', 'County Tax: 6.40', 'State Tax: 6.40' ), self::tax_lines( $order ) );
			$this->assertSame( '224.80', $order->get_total() );
			foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
				$entry_rate_ids = self::entry_rate_ids( $item );
				$this->assertNotContains( $fixture['clothing']['state'], $entry_rate_ids['total'], $item->get_name() . ' has no total entry under the removed line' );
				$this->assertNotContains( $fixture['clothing']['state'], $entry_rate_ids['subtotal'], $item->get_name() . ' has no subtotal entry under the removed line' );
			}
		}
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}

	/**
	 * @testdox A subscription whose clothing and shipping were taxed under the rows of two classes, with the same labels: the note names each removed label once.
	 */
	public function test_note_names_each_removed_label_once() {
		$standard     = $this->lookup_rows( 'manhattan', '' );
		$clothing     = $this->lookup_rows( 'manhattan' );
		$subscription = $this->existing_subscription(
			'manhattan',
			array(
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => array(
						$clothing['city']  => 0,
						$clothing['state'] => 0,
					),
				),
			),
			array(
				'total' => 10,
				'taxes' => array(
					$standard['city']  => 0,
					$standard['state'] => 0,
				),
			)
		);
		$this->assertCount( 4, $subscription->get_taxes() );

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$this->assertSame( array(), $renewal->get_taxes() );
		$this->assertSame( '60.00', $renewal->get_total() );
		$notes = $this->correction_notes( $subscription );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Removed tax lines that charged no tax from this subscription: City Tax (4.875%), State Tax (4%).', $notes[0] );
	}

	/**
	 * @testdox An Albany subscription whose T-shirt has a $0 entry under the clothing class's State Tax row and whose Flat rate has one under the standard class's, with the same label: both lines stay, and the note names State Tax (4%) once, with both items.
	 */
	public function test_note_names_a_label_of_two_rows_once_for_the_entries_it_removed() {
		$standard     = $this->lookup_rows( 'albany', '' );
		$clothing     = $this->lookup_rows( 'albany' );
		$subscription = $this->existing_subscription(
			'albany',
			array(
				array(
					'name'  => 'Box',
					'price' => 150,
					'class' => '',
					'taxes' => array(
						$standard['county'] => 6,
						$standard['state']  => 6,
					),
				),
				array(
					'name'  => 'Coat',
					'price' => 150,
					'taxes' => array(
						$clothing['county'] => 6,
						$clothing['state']  => 6,
					),
				),
				array(
					'name'  => 'T-shirt',
					'price' => 50,
					'taxes' => array(
						$clothing['county'] => 2,
						$clothing['state']  => 0,
					),
				),
			),
			array(
				'total' => 10,
				'taxes' => array(
					$standard['county'] => 0.4,
					$standard['state']  => 0,
				),
			)
		);
		$this->assertSame( '386.40', $subscription->get_total() );

		$this->start_new_request();
		$renewal = $this->renew( $subscription );

		$subscription = wc_get_order( $subscription->get_id() );
		foreach ( array( $subscription, $renewal ) as $order ) {
			$this->assertSame( array( 'County Tax: 6.40', 'County Tax: 8.00', 'State Tax: 6.00', 'State Tax: 6.00' ), self::tax_lines( $order ), 'Both State Tax lines stay' );
			$this->assertSame( '386.40', $order->get_total() );
			foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
				if ( in_array( $item->get_name(), array( 'T-shirt', 'Flat rate' ), true ) ) {
					$this->assertNotContains( $clothing['state'], self::entry_rate_ids( $item )['total'], $item->get_name() . ' has no clothing State entry' );
					$this->assertNotContains( $standard['state'], self::entry_rate_ids( $item )['total'], $item->get_name() . ' has no standard State entry' );
				}
			}
		}

		$notes = $this->correction_notes( $subscription );
		$this->assertCount( 1, $notes );
		$this->assertSame( 1, substr_count( $notes[0], 'Removed State Tax (4%)' ), 'One sentence for the label: ' . $notes[0] );
		$this->assertStringContainsString( 'Removed State Tax (4%) from the items it charged no tax on: T-shirt, Flat rate.', $notes[0] );
		$this->assertStringNotContainsString( 'Removed tax lines', $notes[0] );
		$this->assertSame( 0, $this->lookups, 'No TaxJar request' );
	}
}
