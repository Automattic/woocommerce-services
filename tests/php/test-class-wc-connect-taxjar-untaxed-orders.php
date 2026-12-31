<?php
/**
 * Tests for orders that get no tax because the tax service did not answer.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\StoreNotices\StoreNoticesNotifier;
use Automattic\WCServices\Tax\UntaxedOrdersNotice;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Internal\Tax\TaxRateDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Class WP_Test_WC_Connect_TaxJar_Untaxed_Orders
 *
 * The rule: when the tax lookup gets no answer (an outage, a timeout, a server error)
 * and the store has no saved tax rates for the address, the order is placed or kept
 * with $0 tax, and the merchant is told with an order note and an admin notice. The
 * same at checkout (classic, block, a phone order plugin's admin cart), on an unpaid
 * order's Recalculate, and for a new order made through the REST API.
 *
 * With saved rates for the address, WooCommerce taxes the order from them, as before,
 * and nothing new is said. An address the tax service refused (a 400) is not this case.
 *
 * The store is in Denver, CO. The customer is in Denver too. The fake tax service
 * answers 6% (2.9% state, 3.1% city) when it answers.
 */
class WP_Test_WC_Connect_TaxJar_Untaxed_Orders extends WC_Unit_Test_Case {

	/**
	 * How the fake tax service answers: 'answer', 'no_tax' (an answer of 0%, as for an
	 * exempt product), 'timeout', 'timeout_priced' (a timeout for a lookup with a priced
	 * line only), an HTTP status for an outage, 'unreadable' for a 200
	 * that is not an answer, or 'zip_not_in_state' (a 400) or 'not_found' (a 404) for
	 * an answer about the address.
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
	 * Time limit each lookup was sent with, in seconds, after the http_request_args
	 * filter WP_Http runs. proxy_request() sends every request with 60.
	 *
	 * @var int[]
	 */
	private $seen_timeouts = array();

	/**
	 * The city part of the tax service's answer. The state part is 2.9%.
	 *
	 * @var float
	 */
	private $city_rate = 0.031;

	/**
	 * The special district part of the tax service's answer, or 0 for none.
	 *
	 * @var float
	 */
	private $special_rate = 0;

	/**
	 * Parts of the tax service's answer that differ for Clothing (tax code 20010).
	 *
	 * @var array<string, float>
	 */
	private $clothing_rates = array();

	/**
	 * Failures the integration remembered with set_transient(), as name => expiration.
	 *
	 * @var array<string, int>
	 */
	private $remembered_failures = array();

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
	 * Carts the woocommerce_services_cart_tax_lookup_failed action was fired with.
	 *
	 * @var WC_Cart[]
	 */
	private $failed_carts = array();

	/**
	 * The order the last Recalculate gave WooCommerce to print in its response.
	 *
	 * @var WC_Order|null
	 */
	private $recalculate_response;

	/**
	 * Hooks a test added to act as WooCommerce Subscriptions, removed on tear down.
	 *
	 * @var array[] Hook name, callback, priority.
	 */
	private $subscriptions_hooks = array();

	/**
	 * The HPOS setting before use_order_storage() changed it, or null when it did not.
	 *
	 * @var string|false|null
	 */
	private $hpos_option = null;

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
	 * A Denver store with automated taxes on and an empty rate table.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1 Store St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		delete_option( UntaxedOrdersNotice::OPTION_NAME );

		$this->taxjar              = 'answer';
		$this->lookups             = 0;
		$this->seen_timeouts       = array();
		$this->remembered_failures = array();
		$this->failed_carts        = array();

		$this->integration = $this->make_integration();

		add_action(
			'woocommerce_services_cart_tax_lookup_failed',
			function ( $cart ) {
				$this->failed_carts[] = $cart;
			}
		);

		WC()->customer->set_is_vat_exempt( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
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
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks, new StoreNoticesNotifier( false ) );
		$integration->init();

		return $integration;
	}

	/**
	 * Start the next request: unhook the integration and hook a new one, which remembers
	 * nothing from this request. The order, the session and the cart stay, as they do
	 * between page loads.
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
	}

	/**
	 * Remove the fixture rows, products, options and request state.
	 */
	public function tear_down() {
		wc_get_container()->reset_replacement( TaxRateDataStore::class );
		foreach ( $this->subscriptions_hooks as $hook ) {
			remove_filter( $hook[0], $hook[1], $hook[2] );
		}
		$this->subscriptions_hooks = array();
		if ( class_exists( 'WC_Subscriptions_Synchroniser' ) ) {
			WC_Subscriptions_Synchroniser::reset();
		}
		if ( class_exists( 'WC_Subscriptions_Cart' ) ) {
			WC_Subscriptions_Cart::$calculation_type = 'none';
		}
		delete_option( 'woocommerce_feature_fulfillments_enabled' );
		if ( null !== $this->hpos_option ) {
			update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $this->hpos_option );
			$this->hpos_option = null;
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
		wc_clear_notices();
		WC()->cart->empty_cart();
		WC()->session->set( 'order_awaiting_payment', null );
		WC()->session->set( 'chosen_shipping_methods', array() );
		WC()->session->set( 'shipping_for_package_0', null );
		$this->reset_rate_table();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

		unset( $GLOBALS['current_screen'], $GLOBALS['wp']->query_vars['rest_route'] );
		$_POST = array();
		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME, UntaxedOrdersNotice::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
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
	 * Drop the tax service's cached answers.
	 */
	private function forget_cached_answers() {
		global $wpdb;
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_tj\\_tax\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}
	}

	/**
	 * Fake tax service, through the proxy.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array|WP_Error
	 */
	public function fake_taxjar( $path, $args ) {
		++$this->lookups;
		$body = json_decode( $args['body'], true );

		// proxy_request() sends every request with a 60 s limit, then WP_Http runs this filter.
		$sent                  = apply_filters( 'http_request_args', array( 'timeout' => 60 ), 'https://api.woocommerce.com/' . $path );
		$this->seen_timeouts[] = $sent['timeout'];

		if ( 'timeout' === $this->taxjar ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}

		// A lookup with a priced line times out, one of $0 lines is answered: a renewal's
		// lookup that times out beside a free trial's that gets through.
		if ( 'timeout_priced' === $this->taxjar ) {
			foreach ( $body['line_items'] ?? array() as $line_item ) {
				if ( 0 < (float) $line_item['unit_price'] ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
				}
			}
		}

		if ( is_int( $this->taxjar ) ) {
			return array(
				'response' => array( 'code' => $this->taxjar ),
				'body'     => '{"error":"Error","detail":"Something went wrong"}',
			);
		}

		if ( 'unreadable' === $this->taxjar ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '<html><body>Bad gateway</body></html>',
			);
		}

		if ( 'not_found' === $this->taxjar ) {
			return array(
				'response' => array( 'code' => 404 ),
				'body'     => '{"status":404,"error":"Not Found","detail":"No tax rates found for the address"}',
			);
		}

		if ( 'zip_not_in_state' === $this->taxjar ) {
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

		$rates      = array(
			'state_tax_rate' => 'no_tax' === $this->taxjar ? 0 : 0.029,
			'city_tax_rate'  => 'no_tax' === $this->taxjar ? 0 : $this->city_rate,
		);
		if ( $this->special_rate ) {
			$rates['special_tax_rate'] = $this->special_rate;
		}
		$line_items = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$line_rates   = '20010' === ( $line_item['product_tax_code'] ?? '' ) ? array_merge( $rates, $this->clothing_rates ) : $rates;
			$line_items[] = array_merge( array( 'id' => $line_item['id'] ), $line_rates, array( 'combined_tax_rate' => array_sum( $line_rates ) ) );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'tax' => array(
						'rate'            => array_sum( $rates ),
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
							'shipping'   => array_merge( $rates, array( 'combined_tax_rate' => array_sum( $rates ) ) ),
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
	 * Ways the tax service fails to answer.
	 *
	 * @return array
	 */
	public function provide_no_answer() {
		return array(
			'timeout'          => array( 'timeout' ),
			'server error 500' => array( 500 ),
			'unavailable 503'  => array( 503 ),
			'rate limited 429' => array( 429 ),
			'unreadable 200'   => array( 'unreadable' ),
		);
	}

	/**
	 * Ways the tax service answers about the address instead of with tax.
	 *
	 * @return array
	 */
	public function provide_refused_address() {
		return array(
			'zip not in state 400' => array( 'zip_not_in_state' ),
			'not found 404'        => array( 'not_found' ),
		);
	}

	/**
	 * A $100 product.
	 *
	 * @return WC_Product
	 */
	private function create_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '100' );
		$product->save();
		$this->products[] = $product;

		return $product;
	}

	/**
	 * A saved 6% Colorado rate, as an earlier lookup or the merchant leaves in the table.
	 *
	 * @return int The rate's id.
	 */
	private function save_colorado_rate() {
		return WC_Tax::_insert_tax_rate(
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
	}

	/**
	 * The customer's address, in the order's field shape.
	 *
	 * @return array
	 */
	private static function address() {
		return array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '80202',
			'city'      => 'Denver',
			'address_1' => '1 Test St',
			'email'     => 'shopper@example.com',
		);
	}

	/**
	 * A cart with the $100 product, for a Denver customer, totalled on the checkout page.
	 */
	private function fill_cart_at_checkout() {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->create_product()->get_id(), 1 );
		WC()->customer->set_billing_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_billing_address_1( '1 Test St' );
		WC()->customer->set_shipping_address_1( '1 Test St' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		WC()->cart->calculate_totals();
	}

	/**
	 * Create the order from the cart with WC_Checkout::create_order(), as classic
	 * checkout and phone order plugins do.
	 *
	 * @return WC_Order
	 */
	private function checkout_order() {
		$order_id = WC()->checkout()->create_order(
			array(
				'billing_email'     => 'shopper@example.com',
				'payment_method'    => 'bacs',
				'billing_country'   => 'US',
				'billing_state'     => 'CO',
				'billing_postcode'  => '80202',
				'billing_city'      => 'Denver',
				'billing_address_1' => '1 Test St',
				'shipping_country'  => 'US',
				'shipping_state'    => 'CO',
				'shipping_postcode' => '80202',
				'shipping_city'     => 'Denver',
			)
		);
		$this->assertIsInt( $order_id, 'The order was not created.' );

		return wc_get_order( $order_id );
	}

	/**
	 * Create the order from the cart as the Store API's checkout does, and fire its action.
	 *
	 * @param string        $status Status the order has when the action fires.
	 * @param WC_Order|null $retry  An unpaid order for the same cart, which the Store API
	 *                              places again when the checkout is retried.
	 * @return WC_Order
	 */
	private function store_api_order( $status = 'pending', $retry = null ) {
		$order = new WC_Order();
		if ( null !== $retry ) {
			$order = wc_get_order( $retry->get_id() );
			$order->remove_order_items();
		}
		WC()->checkout()->set_data_from_cart( $order );
		$order->set_status( $status );
		$order->save();

		do_action( 'woocommerce_store_api_checkout_order_processed', $order );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * An unpaid order made in the admin: the $100 product in Denver, no tax yet.
	 *
	 * @param string $status Order status.
	 * @return WC_Order
	 */
	private function admin_order( $status = 'pending' ) {
		$order = wc_create_order();
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );
		$order->add_product( $this->create_product(), 1 );
		$order->set_status( $status );
		$order->calculate_totals( false );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Press the order screen's Recalculate button for a Denver address.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $items   The order items form, as WooCommerce's wc_save_order_items() reads it. Empty: nothing edited.
	 * @param array    $address Address fields that differ from the Denver address in the form.
	 * @return WC_Order The order read back.
	 */
	private function press_recalculate( WC_Order $order, array $items = array(), array $address = array() ) {
		global $wp_filter;

		$post  = array_merge(
			array(
				'order_id' => $order->get_id(),
				'items'    => http_build_query( $items ),
				'country'  => 'US',
				'state'    => 'CO',
				'postcode' => '80202',
				'city'     => 'Denver',
				'street'   => '1 Test St',
			),
			$address
		);
		$_POST = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request Recalculate posts.

		$this->recalculate_response = null;
		$saved_hook                 = $wp_filter['wp_ajax_woocommerce_calc_line_taxes'] ?? null;
		remove_all_actions( 'wp_ajax_woocommerce_calc_line_taxes' );
		add_action(
			'wp_ajax_woocommerce_calc_line_taxes',
			function () use ( $post ) {
				$this->recalculate_response = wc_get_container()->get( Automattic\WooCommerce\Internal\Orders\TaxesController::class )->calc_line_taxes( $post );
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );

		try {
			do_action( 'wp_ajax_woocommerce_calc_line_taxes' );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_all_actions( 'wp_ajax_woocommerce_calc_line_taxes' );
			if ( null !== $saved_hook ) {
				$wp_filter['wp_ajax_woocommerce_calc_line_taxes'] = $saved_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the hook this helper swapped.
			}
			$_POST = array();
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Create an order through the REST API: the $100 product to Denver.
	 *
	 * @return WC_Order
	 */
	private function rest_create() {
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'billing'    => self::address(),
					'shipping'   => self::address(),
					'line_items' => array(
						array(
							'product_id' => $this->create_product()->get_id(),
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), 'REST request failed: ' . wp_json_encode( $response->get_data() ) );

		return wc_get_order( $response->get_data()['id'] );
	}

	/**
	 * The order's notes, newest first.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function notes( WC_Order $order ) {
		return wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
	}

	/**
	 * The notes that say the order got no tax because the tax service did not answer.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function untaxed_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				$this->notes( $order ),
				static function ( $note ) {
					return 'Sales tax could not be calculated for this order, because the sales tax service did not answer and the store has no saved tax rates for the order\'s address.' === $note;
				}
			)
		);
	}

	/**
	 * Order ids the admin notice lists.
	 *
	 * @return int[]
	 */
	private function noticed_order_ids() {
		return ( new UntaxedOrdersNotice() )->get_stored()['order_ids'];
	}

	/**
	 * Assert the order got no tax, one note that says why, and a place in the admin notice.
	 *
	 * @param WC_Order $order Order.
	 */
	private function assert_untaxed_and_told( WC_Order $order ) {
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The order has no tax.' );
		$this->assertCount( 1, $this->untaxed_notes( $order ), 'One note says why. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array( $order->get_id() ), $this->noticed_order_ids(), 'The admin notice lists the order.' );
	}

	/**
	 * Assert the order got the saved or looked-up 6% and nothing new is said.
	 *
	 * @param WC_Order $order Order.
	 */
	private function assert_taxed_and_quiet( WC_Order $order ) {
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The order is taxed at 6%.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note about an unanswered lookup.' );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
	}

	// -------------------------------------------------------------------------
	// Checkout
	// -------------------------------------------------------------------------

	/**
	 * @testdox Checkout with no answer and no saved rates: the order has no tax, a note and a place in the notice.
	 *
	 * @dataProvider provide_no_answer
	 *
	 * @param string|int $outage How the tax service fails.
	 */
	public function test_checkout_without_an_answer_or_saved_rates_is_untaxed_and_told( $outage ) {
		$this->taxjar = $outage;
		$this->fill_cart_at_checkout();

		$this->assert_untaxed_and_told( $this->checkout_order() );
	}

	/**
	 * @testdox Checkout with no answer and a saved rate: the saved rate taxes it, as before, and nothing is said.
	 */
	public function test_checkout_without_an_answer_uses_saved_rates_quietly() {
		$this->save_colorado_rate();
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();

		$this->assert_taxed_and_quiet( $this->checkout_order() );
	}

	/**
	 * @testdox Checkout with an answer: taxed, nothing is said.
	 */
	public function test_checkout_with_an_answer_is_quiet() {
		$this->fill_cart_at_checkout();

		$this->assert_taxed_and_quiet( $this->checkout_order() );
		$this->assertGreaterThan( 0, $this->lookups );
	}

	/**
	 * @testdox Checkout for an address the tax service refused is not this case: no note.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses the address.
	 */
	public function test_checkout_for_a_refused_address_adds_no_note( $refusal ) {
		$this->taxjar = $refusal;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();

		$this->assertGreaterThan( 0, $this->lookups, 'The address was sent.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * @testdox An order with nothing taxable on it is not noted.
	 */
	public function test_checkout_of_untaxable_products_adds_no_note() {
		$this->taxjar = 503;
		WC()->cart->empty_cart();
		$product = $this->create_product();
		$product->set_tax_status( 'none' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		WC()->cart->calculate_totals();

		$order = $this->checkout_order();

		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * A $100 product in WooCommerce's built-in Zero rate class.
	 *
	 * @return WC_Product
	 */
	private function create_zero_rate_product() {
		if ( ! in_array( 'zero-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Zero rate' );
		}
		$product = $this->create_product();
		$product->set_tax_class( 'zero-rate' );
		$product->save();
		$this->assertSame( 'zero-rate', $product->get_tax_class(), 'The product is in the Zero rate class.' );

		return $product;
	}

	/**
	 * Check out a cart of these products for a Denver customer.
	 *
	 * @param WC_Product[] $products Products, one of each.
	 * @return WC_Order
	 */
	private function checkout_products( array $products ) {
		WC()->cart->empty_cart();
		foreach ( $products as $product ) {
			WC()->cart->add_to_cart( $product->get_id(), 1 );
		}
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		WC()->cart->calculate_totals();

		return $this->checkout_order();
	}

	/**
	 * @testdox An order whose only taxable products are in the Zero rate class is not noted: the store charges them no tax anyway.
	 */
	public function test_checkout_of_zero_rate_products_adds_no_note() {
		$this->taxjar = 503;

		$order = $this->checkout_products( array( $this->create_zero_rate_product() ) );

		$this->assertGreaterThan( 0, $this->lookups, 'The lookup ran.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * @testdox An order with a Zero rate product and a product no saved rate applies to is noted.
	 */
	public function test_checkout_of_zero_rate_and_standard_products_is_told() {
		$this->taxjar = 503;

		$this->assert_untaxed_and_told( $this->checkout_products( array( $this->create_zero_rate_product(), $this->create_product() ) ) );
	}

	/**
	 * @testdox An order a saved 0% rate applied to is not noted: the store has a saved rate for the address.
	 */
	public function test_checkout_with_a_saved_zero_percent_rate_adds_no_note() {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'CO Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
		$this->taxjar = 503;

		$order = $this->checkout_products( array( $this->create_product() ) );

		$this->assertGreaterThan( 0, $this->lookups, 'The lookup ran.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * @testdox An order of Zero rate products with taxable shipping is noted when no saved rate applied to the shipping.
	 */
	public function test_checkout_of_zero_rate_products_with_shipping_is_told() {
		// The integration keeps shipping in the Standard class (woocommerce_shipping_tax_class '').
		$this->assertSame( '', get_option( 'woocommerce_shipping_tax_class' ), 'Shipping is in the Standard class.' );
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate' ) );
		$this->taxjar = 503;

		$order = $this->checkout_products( array( $this->create_zero_rate_product() ) );

		$this->assertCount( 1, $order->get_items( 'shipping' ), 'The order has shipping.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox An order of products in another tax class with no saved rates is noted: only the Zero rate class is skipped.
	 */
	public function test_checkout_of_products_in_a_class_with_no_saved_rates_is_told() {
		if ( ! in_array( 'reduced-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Reduced rate' );
		}
		$product = $this->create_product();
		$product->set_tax_class( 'reduced-rate' );
		$product->save();
		$this->save_colorado_rate();
		$this->taxjar = 503;

		$this->assert_untaxed_and_told( $this->checkout_products( array( $product ) ) );
	}

	/**
	 * @testdox A later total in the same request that gets an answer clears the earlier failure.
	 */
	public function test_checkout_after_a_failure_then_an_answer_in_the_same_request_is_quiet() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();

		// The next total is for a different cart, so it is not a remembered failure.
		$this->taxjar = 'answer';
		WC()->cart->add_to_cart( $this->create_product()->get_id(), 1 );
		WC()->cart->calculate_totals();
		$order = $this->checkout_order();

		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
	}

	/**
	 * @testdox An answer of no tax after an earlier failure in the same request adds no note: the tax service said no tax is due.
	 */
	public function test_checkout_answered_with_no_tax_after_a_failure_in_the_same_request_is_quiet() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();

		$this->taxjar = 'no_tax';
		WC()->cart->add_to_cart( $this->create_product()->get_id(), 1 );
		WC()->cart->calculate_totals();
		$order = $this->checkout_order();

		$this->assertGreaterThan( 1, $this->lookups, 'The second total was answered.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * @testdox Block checkout with no answer and no saved rates: the order has no tax, a note and a place in the notice.
	 */
	public function test_block_checkout_without_an_answer_or_saved_rates_is_untaxed_and_told() {
		$this->taxjar = 'timeout';
		$this->fill_cart_at_checkout();

		$this->assert_untaxed_and_told( $this->store_api_order() );
	}

	/**
	 * @testdox The block checkout's draft order gets no note: the order placed from it does.
	 */
	public function test_block_checkout_draft_is_not_noted() {
		$this->taxjar = 'timeout';
		$this->fill_cart_at_checkout();

		$order = $this->store_api_order( 'checkout-draft' );

		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	// -------------------------------------------------------------------------
	// The same order placed again: a resumed or retried checkout
	// -------------------------------------------------------------------------

	/**
	 * @testdox A checkout resumed in a later request for the same order during the outage adds no second note.
	 */
	public function test_resumed_checkout_during_an_outage_notes_the_order_once() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();
		$this->assert_untaxed_and_told( $order );
		// The payment did not go through: WooCommerce keeps the order for the cart.
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );

		$this->start_new_request();
		WC()->cart->calculate_totals();
		$resumed = $this->checkout_order();

		$this->assertSame( $order->get_id(), $resumed->get_id(), 'WooCommerce resumed the same order.' );
		$this->assert_untaxed_and_told( $resumed );
		$this->assertSame( 1, ( new UntaxedOrdersNotice() )->get_stored()['count'], 'The notice counts the order once.' );
	}

	/**
	 * @testdox A block checkout retried in a later request for the same order during the outage adds no second note, and does not list the order again after a dismiss.
	 */
	public function test_retried_block_checkout_during_an_outage_notes_the_order_once() {
		$this->taxjar = 'timeout';
		$this->fill_cart_at_checkout();
		$order = $this->store_api_order();
		$this->assert_untaxed_and_told( $order );
		// The merchant dismissed the notice: they have been told about this order.
		delete_option( UntaxedOrdersNotice::OPTION_NAME );

		$this->start_new_request();
		WC()->cart->calculate_totals();
		$retried = $this->store_api_order( 'pending', $order );

		$this->assertSame( $order->get_id(), $retried->get_id(), 'The Store API placed the same order again.' );
		$this->assertEqualsWithDelta( 0.0, (float) $retried->get_total_tax(), 0.001 );
		$this->assertCount( 1, $this->untaxed_notes( $retried ), 'One note. Notes: ' . wp_json_encode( $this->notes( $retried ) ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The order is not listed again.' );
	}

	/**
	 * @testdox Recalculate in a later request during the same outage adds no second note to an order noted at checkout.
	 */
	public function test_recalculate_during_the_same_outage_notes_a_checkout_order_once() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();

		$this->start_new_request();
		$order = $this->press_recalculate( $order );

		$this->assertGreaterThan( 1, $this->lookups, 'Recalculate asked again.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox A REST update in a later request during the same outage adds no second note to an order noted when it was made.
	 */
	public function test_rest_update_during_the_same_outage_notes_the_order_once() {
		$this->taxjar = 503;
		$order        = $this->rest_create();
		$this->assert_untaxed_and_told( $order );
		$lookups = $this->lookups;

		$this->start_new_request();
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'shipping' => array_merge( self::address(), array( 'postcode' => '80203' ) ) ) ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'REST request failed: ' . wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $order->get_id() );

		$this->assertGreaterThan( $lookups, $this->lookups, 'The new address was looked up.' );
		$this->assert_untaxed_and_told( $order );
		$this->assertCount( 1, $this->notes( $order ), 'Only that note: ' . wp_json_encode( $this->notes( $order ) ) );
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
	 * A REST edit that recalculates the order and changes nothing its tax is based on.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function rest_rename_customer( WC_Order $order ) {
		return $this->rest_update( $order, array( 'billing' => array( 'first_name' => 'Ann' ) ) );
	}

	/**
	 * @testdox An order placed while the tax service did not answer is looked up again on its next recalculation, and not after it is answered.
	 *
	 * @dataProvider provide_saved_rate_or_not
	 *
	 * @param bool $saved_rate Whether a saved rate taxed it at checkout.
	 */
	public function test_checkout_order_during_an_outage_is_looked_up_again_until_locked( $saved_rate ) {
		if ( $saved_rate ) {
			$this->save_colorado_rate();
		}
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();
		$this->assertEqualsWithDelta( $saved_rate ? 6.0 : 0.0, (float) $order->get_total_tax(), 0.001, 'Checkout tax' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The tax service is asked again' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );

		$this->start_new_request();
		$lookups = $this->lookups;
		$order   = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups, $this->lookups, 'Once answered, it is not asked again' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001 );
	}

	/**
	 * Whether a saved rate applies.
	 *
	 * @return array
	 */
	public function provide_saved_rate_or_not() {
		return array(
			'no saved rate' => array( false ),
			'saved rate'    => array( true ),
		);
	}

	/**
	 * @testdox A paid (locked) order placed while the tax service did not answer keeps the tax it was charged: an edit does not ask again.
	 */
	public function test_paid_checkout_order_during_an_outage_is_not_looked_up_again() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();
		$order->payment_complete();

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_update(
			$order,
			array(
				'line_items' => array(
					array(
						'id'       => current( $order->get_items() )->get_id(),
						'quantity' => 2,
						'subtotal' => '200.00',
						'total'    => '200.00',
					),
				),
			)
		);

		$this->assertSame( $lookups, $this->lookups, 'The tax service is not asked' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax charged' );
	}

	/**
	 * @testdox An order Recalculate taxed from a saved rate because the tax service did not answer is looked up again on its next recalculation.
	 */
	public function test_order_recalculated_during_an_outage_is_looked_up_again() {
		$this->save_colorado_rate();
		$order        = $this->admin_order();
		$this->taxjar = 503;
		$order        = $this->press_recalculate( $order );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the saved rate' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The tax service is asked again' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001 );
	}
	/**
	 * @testdox An order taxed since its note is noted again when a later outage leaves it with no tax.
	 */
	public function test_order_taxed_since_its_note_is_noted_again_in_a_later_outage() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();

		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = $this->press_recalculate( $order );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed once the tax service answered.' );

		// The merchant takes the tax lines off, as the order screen's delete icon on each
		// does. Recalculate keeps an order's tax when the tax service does not answer, so
		// only an order with no tax line is left with none by an outage.
		foreach ( $order->get_taxes() as $tax_item ) {
			wc_delete_order_item( $tax_item->get_id() );
			$order = wc_get_order( $order->get_id() );
			$order->calculate_totals( false );
		}

		$this->start_new_request();
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 503;
		$order        = $this->press_recalculate( $order );

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertCount( 2, $this->untaxed_notes( $order ), 'Noted for each outage. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array( $order->get_id() ), $this->noticed_order_ids() );
	}

	/**
	 * @testdox An order that gets tax later is taken off the notice; the other orders stay.
	 */
	public function test_order_taxed_later_is_taken_off_the_notice() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$taxed_later = $this->checkout_order();
		$still_zero  = $this->press_recalculate( $this->admin_order() );
		$this->assertSame( array( $taxed_later->get_id(), $still_zero->get_id() ), $this->noticed_order_ids(), 'Both are listed.' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$taxed_later  = $this->press_recalculate( $taxed_later );

		$this->assertEqualsWithDelta( 6.0, (float) $taxed_later->get_total_tax(), 0.001, 'Taxed once the tax service answered.' );
		$this->assertSame( array( $still_zero->get_id() ), $this->noticed_order_ids(), 'Only the order with no tax is listed.' );
		$this->assertSame( 1, ( new UntaxedOrdersNotice() )->get_stored()['count'], 'The notice counts one order.' );
	}

	/**
	 * @testdox An order that gets tax with only a copied mark leaves the order the mark was copied from on the notice.
	 */
	public function test_order_with_a_copied_mark_taxed_later_leaves_the_notice_alone() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$noted = $this->checkout_order();
		$copy  = $this->admin_order();
		$copy->update_meta_data( '_wc_connect_untaxed_order_noted', (string) $noted->get_id() );
		$copy->save();

		$this->start_new_request();
		$this->taxjar = 'answer';
		$reads        = 0;
		$count        = static function ( $pre ) use ( &$reads ) {
			++$reads;
			return $pre;
		};
		add_filter( 'pre_option_' . UntaxedOrdersNotice::OPTION_NAME, $count );
		$copy = $this->press_recalculate( $copy );
		remove_filter( 'pre_option_' . UntaxedOrdersNotice::OPTION_NAME, $count );

		$this->assertEqualsWithDelta( 6.0, (float) $copy->get_total_tax(), 0.001 );
		$this->assertSame( '', (string) $copy->get_meta( '_wc_connect_untaxed_order_noted' ), 'The copied mark is gone.' );
		$this->assertSame( 0, $reads, 'The notice\'s list is not even read for a copied mark.' );
		$this->assertSame( array( $noted->get_id() ), $this->noticed_order_ids(), 'The order it was copied from is still listed.' );
	}

	/**
	 * @testdox The mark copied to another order, as Subscriptions copies meta to a renewal, does not count as noted.
	 */
	public function test_a_copied_mark_does_not_count_as_noted() {
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$noted = $this->checkout_order();
		$copy  = $this->admin_order();
		foreach ( $noted->get_meta_data() as $meta ) {
			$copy->update_meta_data( $meta->key, $meta->value );
		}
		$copy->save();
		delete_option( UntaxedOrdersNotice::OPTION_NAME );

		$this->start_new_request();
		$this->assert_untaxed_and_told( $this->press_recalculate( $copy ) );
	}

	/**
	 * @testdox A subscription that gets tax later loses its mark and is taken off the notice, as an order is.
	 */
	public function test_subscription_taxed_later_is_taken_off_the_notice() {
		$this->taxjar = 503;
		$noted        = $this->press_recalculate( $this->admin_order() );
		$this->assertSame( array( $noted->get_id() ), $this->noticed_order_ids(), 'Listed.' );

		// WooCommerce Subscriptions' WC_Subscription is a WC_Order whose object type is
		// "subscription", so its saves fire woocommerce_before_subscription_object_save.
		$subscription = new class( $noted->get_id() ) extends WC_Order {
			/**
			 * As WC_Subscription.
			 *
			 * @var string
			 */
			protected $object_type = 'subscription';
		};
		$subscription->set_cart_tax( 6 );
		$subscription->save();

		$this->assertSame( '', (string) wc_get_order( $noted->get_id() )->get_meta( '_wc_connect_untaxed_order_noted' ), 'The mark is gone.' );
		$this->assertSame( array(), $this->noticed_order_ids(), 'Not listed any more.' );
	}

	// -------------------------------------------------------------------------
	// Phone and manual order plugins (admin AJAX carts)
	// -------------------------------------------------------------------------

	/**
	 * Serve the request as admin-ajax.php does for a phone order plugin that opted its cart in.
	 */
	private function as_opted_in_phone_order() {
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		do_action( 'woocommerce_cart_loaded_from_session', WC()->cart );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->integration->record_admin_ajax_user();
		add_filter( 'woocommerce_services_calculate_admin_ajax_cart_tax', '__return_true' );
	}

	/**
	 * @testdox A phone order cart with no answer fires the lookup-failed action, and the order made from it is noted.
	 */
	public function test_phone_order_without_an_answer_fires_the_action_and_notes_the_order() {
		$this->as_opted_in_phone_order();
		$this->taxjar = 503;

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->create_product()->get_id(), 1 );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		$this->failed_carts = array();
		WC()->cart->calculate_totals();

		$this->assertNotEmpty( $this->failed_carts, 'The action fired.' );
		$this->assertSame( WC()->cart, $this->failed_carts[0], 'The action got the cart.' );
		$this->assertEqualsWithDelta( 0.0, (float) WC()->cart->get_total_tax(), 0.001, 'The cart has no tax when the action fires.' );

		// Phone Orders for WooCommerce totals the cart, then calls WC_Checkout::create_order().
		$this->assert_untaxed_and_told( $this->checkout_order() );
	}

	/**
	 * @testdox The lookup-failed action does not fire for a cart that got an answer or a refused address.
	 */
	public function test_lookup_failed_action_fires_only_without_an_answer() {
		$this->fill_cart_at_checkout();
		$this->assertSame( array(), $this->failed_carts, 'An answer.' );

		$this->taxjar = 'zip_not_in_state';
		WC()->customer->set_shipping_location( 'US', 'CO', '80301', 'Boulder' );
		WC()->cart->calculate_totals();
		$this->assertSame( array(), $this->failed_carts, 'A refused address.' );

		$this->taxjar = 'timeout';
		WC()->customer->set_shipping_location( 'US', 'CO', '80203', 'Denver' );
		WC()->cart->calculate_totals();
		$this->assertCount( 1, $this->failed_carts, 'No answer.' );
	}

	/**
	 * @testdox The lookup-failed action fires for each way the tax service fails to answer.
	 *
	 * @dataProvider provide_no_answer
	 *
	 * @param string|int $outage How the tax service fails.
	 */
	public function test_lookup_failed_action_fires_for_each_outage( $outage ) {
		$this->taxjar = $outage;
		$this->fill_cart_at_checkout();

		$this->assertCount( 1, $this->failed_carts );
		$this->assertSame( WC()->cart, $this->failed_carts[0] );
	}

	/**
	 * @testdox The lookup-failed action does not fire for an address the tax service refused with a 400 or a 404.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses the address.
	 */
	public function test_lookup_failed_action_does_not_fire_for_a_refused_address( $refusal ) {
		$this->taxjar = $refusal;
		$this->fill_cart_at_checkout();

		$this->assertSame( array(), $this->failed_carts );
	}

	// -------------------------------------------------------------------------
	// Recalculate on the order screen
	// -------------------------------------------------------------------------

	/**
	 * @testdox Recalculate on an unpaid order with no answer and no saved rates: no tax, a note and a place in the notice.
	 *
	 * @dataProvider provide_no_answer
	 *
	 * @param string|int $outage How the tax service fails.
	 */
	public function test_recalculate_without_an_answer_or_saved_rates_is_untaxed_and_told( $outage ) {
		$order        = $this->admin_order();
		$this->taxjar = $outage;

		$this->assert_untaxed_and_told( $this->press_recalculate( $order ) );
	}

	/**
	 * @testdox Recalculate with no answer and a saved rate: the saved rate taxes it, as before, and nothing is said.
	 */
	public function test_recalculate_without_an_answer_uses_saved_rates_quietly() {
		$this->save_colorado_rate();
		$order        = $this->admin_order();
		$this->taxjar = 'timeout';

		$this->assert_taxed_and_quiet( $this->press_recalculate( $order ) );
	}

	/**
	 * @testdox Recalculate with an answer: taxed, nothing is said.
	 */
	public function test_recalculate_with_an_answer_is_quiet() {
		$order = $this->admin_order();

		$this->assert_taxed_and_quiet( $this->press_recalculate( $order ) );
	}

	/**
	 * An unpaid order Recalculate taxed from TaxJar's answer, $6.00, then the tax service
	 * stops answering. The saved rows the answer wrote are for this address; without them
	 * no rate applies. The cached answer is dropped too, as it is after an hour.
	 *
	 * @param int $lines Optional: how many $100 lines the order has. Default 1.
	 * @return WC_Order
	 */
	private function taxed_order_in_an_outage( $lines = 1 ) {
		$order = $this->admin_order();
		if ( 1 < $lines ) {
			for ( $line = 1; $line < $lines; $line++ ) {
				$order->add_product( $this->create_product(), 1 );
			}
			$order->calculate_totals( false );
			$order->save();
		}
		$order = $this->press_recalculate( $order );
		$this->assertEqualsWithDelta( 6.0 * $lines, (float) $order->get_total_tax(), 0.001, 'Taxed first.' );

		$this->start_new_request();
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 503;

		return $order;
	}

	/**
	 * The order items form with the order's one line set to a quantity of $100 each, and
	 * its tax scaled with it, as the order screen's script posts it.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $quantity New quantity.
	 * @return array
	 */
	private function quantity_form( WC_Order $order, $quantity ) {
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$taxes   = $item->get_taxes();
		$scale   = static function ( $tax ) use ( $item, $quantity ) {
			return wc_format_decimal( (float) $tax / max( 1, $item->get_quantity() ) * $quantity );
		};

		return array(
			'order_item_id'        => array( $item_id ),
			'order_item_name'      => array( $item_id => $item->get_name() ),
			'order_item_qty'       => array( $item_id => (string) $quantity ),
			'order_item_tax_class' => array( $item_id => $item->get_tax_class() ),
			'line_subtotal'        => array( $item_id => (string) ( 100 * $quantity ) ),
			'line_total'           => array( $item_id => (string) ( 100 * $quantity ) ),
			'line_subtotal_tax'    => array( $item_id => array_map( $scale, $taxes['subtotal'] ) ),
			'line_tax'             => array( $item_id => array_map( $scale, $taxes['total'] ) ),
		);
	}

	/**
	 * The note for an order whose tax could not be looked up and was kept.
	 *
	 * @return string
	 */
	private static function failed_lookup_note() {
		return 'Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. Check the order\'s address and its tax.';
	}

	/**
	 * @testdox Recalculate with no answer on an unpaid order that had tax keeps that tax, says the lookup failed, and asks again next time (decision D-1 on WOOTAX-436).
	 */
	public function test_recalculate_without_an_answer_keeps_an_unpaid_orders_tax() {
		$order     = $this->taxed_order_in_an_outage();
		$tax_lines = array_map(
			static function ( $tax_item ) {
				return array( $tax_item->get_rate_id(), $tax_item->get_label(), (float) $tax_item->get_tax_total() );
			},
			array_values( $order->get_taxes() )
		);

		$order = $this->press_recalculate( $order );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax the order had is kept.' );
		$this->assertSame(
			$tax_lines,
			array_map(
				static function ( $tax_item ) {
					return array( $tax_item->get_rate_id(), $tax_item->get_label(), (float) $tax_item->get_tax_total() );
				},
				array_values( $order->get_taxes() )
			),
			'Its tax lines are kept.'
		);
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The total keeps the tax.' );
		$this->assertEqualsWithDelta( 6.0, (float) $this->recalculate_response->get_total_tax(), 0.001, 'Recalculate\'s response shows the kept tax.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note says the order has no tax.' );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
		$this->assertSame( self::kept_tax_note(), $this->notes( $order )[0], 'The note says the lookup failed and the tax was kept.' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked: asked again next time.' );
		$this->assertStringContainsString( 'Tax not calculated:', $this->order_totals_after_tax( $order ) );
	}

	/**
	 * @testdox Recalculate with no answer after a quantity change taxes the new amount at the order's recorded rate.
	 */
	public function test_recalculate_without_an_answer_after_an_amount_change_uses_the_recorded_rate() {
		$order = $this->taxed_order_in_an_outage();

		$order = $this->press_recalculate( $order, $this->quantity_form( $order, 2 ) );

		$this->assertSame( 2, current( $order->get_items() )->get_quantity(), 'The new quantity is saved.' );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, '6% on $200.' );
		$this->assertEqualsWithDelta( 212.0, (float) $order->get_total(), 0.001 );
		$this->assertEqualsWithDelta( 12.0, (float) $this->recalculate_response->get_total_tax(), 0.001, 'Recalculate\'s response shows it.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
		$note = $this->notes( $order )[0];
		$this->assertStringStartsWith( self::failed_lookup_note() . ' Tax updated from ', $note );
		$this->assertStringContainsString( 'because the order changed. The tax rates already saved on the order were used.', $note );
	}

	/**
	 * @testdox Recalculate with no answer for a new address keeps the order's tax and says it was not updated for that address.
	 */
	public function test_recalculate_without_an_answer_for_a_new_address_keeps_the_tax() {
		$order = $this->taxed_order_in_an_outage();

		$order = $this->press_recalculate( $order, array(), array( 'postcode' => '80203' ) );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax the order had is kept.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
		$this->assertSame(
			'Tax could not be updated for the new address, because the tax service did not answer or did not accept the address. The tax this order already had was kept. Check the order\'s address and its tax.',
			$this->notes( $order )[0]
		);
	}

	/**
	 * @testdox An order Recalculate kept the tax of while the tax service did not answer is looked up on its next edit, and the answer replaces the kept tax.
	 */
	public function test_order_that_kept_its_tax_in_an_outage_is_looked_up_again() {
		$order = $this->press_recalculate( $this->taxed_order_in_an_outage() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Kept.' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The tax service is asked again.' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer.' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered: the mark goes.' );
	}

	/**
	 * @testdox A paid order keeps the tax it was charged on Recalculate with no answer, and gets no note about the lookup: its tax is locked.
	 */
	public function test_recalculate_of_a_paid_order_with_tax_without_an_answer_keeps_it() {
		$order = $this->taxed_order_in_an_outage();
		$order->set_status( 'processing' );
		$order->set_date_paid( time() );
		$order->save();
		$this->start_new_request();
		$lookups = $this->lookups;

		$order = $this->press_recalculate( $order );

		$this->assertSame( $lookups, $this->lookups, 'Not looked up.' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax charged.' );
		$this->assertNotContains( self::failed_lookup_note(), $this->notes( $order ) );
		$this->assertNotContains( self::kept_tax_note(), $this->notes( $order ) );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked.' );
	}

	/**
	 * An unpaid order TaxJar answered with no tax, so it has the "no tax charged"
	 * record; then the tax service stops answering, and no rate is saved for the address.
	 *
	 * @param WC_Order $order An order TaxJar has not answered for yet.
	 * @return WC_Order
	 */
	private function answered_with_no_tax_in_an_outage( WC_Order $order ) {
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar taxed none of it.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );

		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 503;
		$this->start_new_request();

		return $order;
	}

	/**
	 * @testdox Recalculate with no answer of an order TaxJar answered with no tax keeps $0 and adds no note that the store has no saved rates: the $0 is TaxJar's answer (decision D-6 on services#3083).
	 */
	public function test_recalculate_without_an_answer_of_an_order_answered_with_no_tax_is_not_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->press_recalculate( $this->admin_order() ) );
		$lookups      = $this->lookups;

		$order = $this->press_recalculate( $order );

		$this->assertGreaterThan( $lookups, $this->lookups, 'Recalculate asked.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Still no tax.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note says the store has no saved rates. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked: asked again next time.' );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, which changes nothing its tax is based on, keeps $0 and says the lookup failed, not that the store has no saved rates (decision D-6 on services#3083).
	 */
	public function test_rest_edit_without_an_answer_of_an_order_answered_with_no_tax_is_not_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->rest_create() );
		// Recalculate during the outage marks it, so the next edit asks again.
		$order = $this->press_recalculate( $order );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked.' );
		$this->start_new_request();
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Still no tax.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note says the store has no saved rates. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
		$this->assertSame( self::failed_lookup_note(), $this->notes( $order )[0], 'The note says the lookup failed.' );
	}

	/**
	 * @testdox Recalculate with no answer after a quantity change on an order TaxJar answered with no tax: the changed line got no tax because of the outage, so it is noted untaxed.
	 */
	public function test_recalculate_without_an_answer_of_a_changed_order_answered_with_no_tax_is_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->press_recalculate( $this->admin_order() ) );

		$order = $this->press_recalculate( $order, $this->quantity_form( $order, 2 ) );

		$this->assert_untaxed_and_told( $order );
	}

	// Recalculate in an outage after the order screen's Add item(s), Save or Update,
	// each its own request (review of services#3133).

	/**
	 * The order screen's item fields as the browser posts them (html-order-item.php):
	 * every line has a tax field for each tax rate on the order, holding the tax the line
	 * carries under that rate, or nothing.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $edits Optional changes, keyed by item id: 'qty' and 'total'.
	 * @return array
	 */
	private function order_screen_form( WC_Order $order, array $edits = array() ) {
		$rate_ids = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$rate_ids[] = (int) $tax_line->get_rate_id();
		}

		$form = array();
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			$edit  = $edits[ $item_id ] ?? array();
			$taxes = $item->get_taxes();

			$form['order_item_id'][]                  = $item_id;
			$form['order_item_name'][ $item_id ]      = $item->get_name();
			$form['order_item_qty'][ $item_id ]       = (string) ( $edit['qty'] ?? $item->get_quantity() );
			$form['order_item_tax_class'][ $item_id ] = $item->get_tax_class();
			$form['line_subtotal'][ $item_id ]        = (string) ( $edit['total'] ?? $item->get_subtotal() );
			$form['line_total'][ $item_id ]           = (string) ( $edit['total'] ?? $item->get_total() );
			foreach ( $rate_ids as $rate_id ) {
				$form['line_tax'][ $item_id ][ $rate_id ]          = (string) ( $taxes['total'][ $rate_id ] ?? '' );
				$form['line_subtotal_tax'][ $item_id ][ $rate_id ] = (string) ( $taxes['subtotal'][ $rate_id ] ?? '' );
			}
		}

		return $form;
	}

	/**
	 * Press the order screen's Add item(s) button, in its own request: what
	 * WC_AJAX::maybe_add_order_item() does to the order. It reads the order, saves the
	 * line edits the form sends with it, if any, adds the line to the order it read, and
	 * recalculates nothing.
	 *
	 * @param WC_Order   $order   Order.
	 * @param WC_Product $product Product to add.
	 * @param array      $items   Optional: the form's item fields, sent while lines are being edited. See order_screen_form().
	 * @return int The new line's id.
	 */
	private function press_add_items( WC_Order $order, WC_Product $product, array $items = array() ) {
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		if ( $items ) {
			wc_save_order_items( $order->get_id(), $items );
		}
		$item_id = $order->add_product( $product, 1, array( 'order' => $order ) );
		do_action( 'woocommerce_ajax_order_items_added', array( $item_id => $order->get_item( $item_id ) ), $order );
		$this->start_new_request();

		return $item_id;
	}

	/**
	 * Press the order screen's Save button after editing lines, in its own request:
	 * WC_AJAX::save_order_items() saves the form's item fields and recalculates nothing.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $items The form's item fields, see order_screen_form().
	 * @return WC_Order The order read back.
	 */
	private function press_save( WC_Order $order, array $items ) {
		$this->start_new_request();
		wc_save_order_items( $order->get_id(), $items );
		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Press the order screen's Update button, in its own request:
	 * woocommerce_process_shop_order_meta, with WooCommerce's two order meta boxes at
	 * their priorities. The items box saves the form's item fields (priority 10); the
	 * order data box then saves what the address pencil changed, and recalculates
	 * nothing (priority 40).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $items The form's item fields, see order_screen_form().
	 * @param array    $props Order props the order data box saves, such as 'shipping_postcode'.
	 * @return WC_Order The order read back.
	 */
	private function press_update( WC_Order $order, array $items, array $props = array() ) {
		$this->start_new_request();
		$order_id   = $order->get_id();
		$save_items = static function ( $id ) use ( $items ) {
			wc_save_order_items( $id, $items );
		};
		$save_order = static function ( $id ) use ( $props ) {
			$order = wc_get_order( $id );
			$order->set_props( $props );
			$order->save();
		};

		add_action( 'woocommerce_process_shop_order_meta', $save_items, 10 );
		add_action( 'woocommerce_process_shop_order_meta', $save_order, 40 );
		try {
			do_action( 'woocommerce_process_shop_order_meta', $order_id, wc_get_order( $order_id ) );
		} finally {
			remove_action( 'woocommerce_process_shop_order_meta', $save_items, 10 );
			remove_action( 'woocommerce_process_shop_order_meta', $save_order, 40 );
		}
		$this->start_new_request();

		return wc_get_order( $order_id );
	}

	/**
	 * A $50 product.
	 *
	 * @return WC_Product
	 */
	private function create_50_product() {
		$product = $this->create_product();
		$product->set_regular_price( '50' );
		$product->save();

		return $product;
	}

	/**
	 * The new Denver ZIP code the order's addresses are saved with.
	 *
	 * @return array Order props for press_update().
	 */
	private static function new_postcode_props() {
		return array(
			'billing_postcode'  => '80203',
			'shipping_postcode' => '80203',
		);
	}

	/**
	 * The note for an order whose tax could not be looked up on Recalculate and was kept
	 * as it was.
	 *
	 * @return string
	 */
	private static function kept_tax_note() {
		return 'Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. The tax this order already had was kept. Check the order\'s address and its tax.';
	}

	/**
	 * @testdox Recalculate with no answer after a line's total was saved with Save taxes the saved total at the order's recorded rates.
	 */
	public function test_recalculate_without_an_answer_after_a_saved_line_total_uses_the_recorded_rate() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Save recalculates nothing.' );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, '6% on the saved $50.' );
		$this->assertEqualsWithDelta( 53.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$note = $this->notes( $order )[0];
		$this->assertStringStartsWith( self::failed_lookup_note() . ' Tax updated from ', $note );
		$this->assertStringContainsString( 'because the order changed. The tax rates already saved on the order were used.', $note );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edit is taxed: nothing is left to remember.' );
	}

	/**
	 * @testdox Recalculate with no answer after a line's quantity was saved with Update taxes the saved quantity at the order's recorded rates.
	 */
	public function test_recalculate_without_an_answer_after_a_quantity_saved_with_update_uses_the_recorded_rate() {
		$order = $this->taxed_order_in_an_outage();
		$order = $this->press_update( $order, $this->quantity_form( $order, 2 ) );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, '6% on $200.' );
		$this->assertEqualsWithDelta( 212.0, (float) $order->get_total(), 0.001 );
	}

	/**
	 * @testdox Recalculate with no answer after Add item(s) taxes the added line at the recorded rates of the order's lines in its tax class.
	 */
	public function test_recalculate_without_an_answer_after_add_items_taxes_the_added_line() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = $this->press_add_items( $order, $this->create_50_product() );

		$order = $this->press_recalculate( wc_get_order( $order->get_id() ), $this->order_screen_form( wc_get_order( $order->get_id() ) ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_item( $item_id )->get_total_tax(), 0.001, '6% on the added $50.' );
		$this->assertEqualsWithDelta( 9.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertEqualsWithDelta( 159.0, (float) $order->get_total(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertStringStartsWith( self::failed_lookup_note() . ' Tax updated from ', $this->notes( $order )[0] );
	}

	/**
	 * Where orders are stored: in the HPOS tables, or in the posts tables.
	 *
	 * @return array
	 */
	public function provide_order_storage() {
		return array(
			'HPOS on'  => array( true ),
			'HPOS off' => array( false ),
		);
	}

	/**
	 * Store orders in the HPOS tables or in the posts tables for this test; tear_down()
	 * restores the setting.
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	private function use_order_storage( $hpos ) {
		if ( ! class_exists( OrderUtil::class ) || ! class_exists( DataSynchronizer::class ) ) {
			$this->markTestSkipped( 'This WooCommerce has no HPOS.' );
		}

		if ( OrderUtil::custom_orders_table_usage_is_enabled() !== $hpos ) {
			$synchronizer = wc_get_container()->get( DataSynchronizer::class );
			if ( ! $synchronizer->check_orders_table_exists() ) {
				$synchronizer->create_database_tables();
			}

			// Earlier tests' orders are not synced to the other tables: this one makes its own.
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			$this->hpos_option = get_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, false );
			update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $hpos ? 'yes' : 'no' );
		}

		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * @testdox Recalculate with no answer after Add item(s) was pressed while a line was being edited taxes both the edited line and the added one at the order's recorded rates.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_recalculate_without_an_answer_after_add_items_with_an_unsaved_line_edit_taxes_both( $hpos ) {
		$this->use_order_storage( $hpos );
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();

		// The $100 line is set to $40 in the editor, not saved: Add item(s) sends it along.
		$new_id = $this->press_add_items( $order, $this->create_50_product(), $this->order_screen_form( $order, array( $item_id => array( 'total' => '40' ) ) ) );
		$order  = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Add item(s) recalculates nothing.' );
		$this->assertCount( 1, $order->get_meta( '_wc_connect_taxjar_tax_base_edits', false ), 'One record of the edits.' );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 2.4, (float) $order->get_item( $item_id )->get_total_tax(), 0.001, '6% on the edited $40.' );
		$this->assertEqualsWithDelta( 3.0, (float) $order->get_item( $new_id )->get_total_tax(), 0.001, '6% on the added $50.' );
		$this->assertEqualsWithDelta( 5.4, (float) $order->get_total_tax(), 0.001 );
		$this->assertEqualsWithDelta( 95.4, (float) $order->get_total(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertStringStartsWith( self::failed_lookup_note() . ' Tax updated from ', $this->notes( $order )[0] );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edits are taxed: nothing is left to remember.' );
	}

	/**
	 * @testdox Recalculate with no answer after Save on one line, then Add item(s) while another line was being edited, taxes all three changes at the order's recorded rates.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_recalculate_without_an_answer_after_save_then_add_items_with_an_unsaved_line_edit_taxes_all_changes( $hpos ) {
		$this->use_order_storage( $hpos );
		$order    = $this->taxed_order_in_an_outage( 2 );
		$item_ids = array_keys( $order->get_items() );
		$first_id = $item_ids[0];
		$next_id  = $item_ids[1];

		$order  = $this->press_save( $order, $this->order_screen_form( $order, array( $first_id => array( 'total' => '50' ) ) ) );
		$new_id = $this->press_add_items( $order, $this->create_50_product(), $this->order_screen_form( $order, array( $next_id => array( 'total' => '40' ) ) ) );
		$order  = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, 'Save and Add item(s) recalculate nothing.' );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_item( $first_id )->get_total_tax(), 0.001, '6% on the saved $50.' );
		$this->assertEqualsWithDelta( 2.4, (float) $order->get_item( $next_id )->get_total_tax(), 0.001, '6% on the edited $40.' );
		$this->assertEqualsWithDelta( 3.0, (float) $order->get_item( $new_id )->get_total_tax(), 0.001, '6% on the added $50.' );
		$this->assertEqualsWithDelta( 8.4, (float) $order->get_total_tax(), 0.001 );
		$this->assertEqualsWithDelta( 148.4, (float) $order->get_total(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
	}

	/**
	 * @testdox Recalculate with no answer after the address was saved with Update keeps the tax and says it was not updated for the new address.
	 */
	public function test_recalculate_without_an_answer_after_an_address_saved_with_update_says_so() {
		$order = $this->taxed_order_in_an_outage();
		$order = $this->press_update( $order, $this->order_screen_form( $order ), self::new_postcode_props() );
		$this->assertSame( '80203', $order->get_shipping_postcode() );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ), array( 'postcode' => '80203' ) );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax the order had is kept.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame(
			'Tax could not be updated for the new address, because the tax service did not answer or did not accept the address. The tax this order already had was kept. Check the order\'s address and its tax.',
			$this->notes( $order )[0]
		);
	}

	/**
	 * @testdox Recalculate with no answer after Add item(s) on an order TaxJar answered with no tax: the added line got no tax because of the outage, so it is noted untaxed.
	 */
	public function test_recalculate_without_an_answer_after_add_items_on_an_order_answered_with_no_tax_is_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->press_recalculate( $this->admin_order() ) );
		$this->press_add_items( $order, $this->create_50_product() );

		$order = $this->press_recalculate( wc_get_order( $order->get_id() ), $this->order_screen_form( wc_get_order( $order->get_id() ) ) );

		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox A REST edit with no answer after Add item(s) on an order TaxJar answered with no tax: the added line got no tax because of the outage, so it is noted untaxed, as on Recalculate.
	 */
	public function test_rest_edit_without_an_answer_after_add_items_on_an_order_answered_with_no_tax_is_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->rest_create() );
		// Recalculate during the outage marks it, so the next edit asks again.
		$order = $this->press_recalculate( $order );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'Unchanged: TaxJar\'s $0 stands.' );
		$this->press_add_items( $order, $this->create_50_product() );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assert_untaxed_and_told( $order );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The REST edit did not tax the added line.' );
	}

	// A REST edit counts the order screen's edits as Recalculate does: only what is
	// still different from what the order was taxed on (review of services#3133).

	/**
	 * A REST order TaxJar answered with no tax, then marked by a Recalculate in the
	 * outage, so the next REST edit asks again. Recalculate leaves it unchanged: no note
	 * says the store has no saved rates.
	 *
	 * @return WC_Order
	 */
	private function rest_order_answered_with_no_tax_marked_in_an_outage() {
		$this->taxjar = 'no_tax';
		$order        = $this->press_recalculate( $this->answered_with_no_tax_in_an_outage( $this->rest_create() ) );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'Unchanged: TaxJar\'s $0 stands.' );

		return $order;
	}

	/**
	 * Press a line's delete icon on the order screen, in its own request: what
	 * WC_AJAX::remove_order_item() does once it has checked the request. It deletes the
	 * line, then taxes the order for the address in the form.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id The line to delete.
	 * @return WC_Order The order read back.
	 */
	private function press_delete( WC_Order $order, $item_id ) {
		global $wp_filter;

		$this->start_new_request();
		$post  = array(
			'order_id'       => $order->get_id(),
			'order_item_ids' => (string) $item_id,
			'country'        => 'US',
			'state'          => 'CO',
			'postcode'       => '80202',
			'city'           => 'Denver',
		);
		$_POST = $post; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The request the delete icon posts.

		$saved_hook = $wp_filter['wp_ajax_woocommerce_remove_order_item'] ?? null;
		remove_all_actions( 'wp_ajax_woocommerce_remove_order_item' );
		add_action(
			'wp_ajax_woocommerce_remove_order_item',
			static function () use ( $post ) {
				wc_delete_order_item( absint( $post['order_item_ids'] ) );
				$order = wc_get_order( $post['order_id'] );
				$order->calculate_taxes(
					array(
						'country'  => $post['country'],
						'state'    => $post['state'],
						'postcode' => $post['postcode'],
						'city'     => wc_strtoupper( $post['city'] ),
					)
				);
				$order->calculate_totals( false );
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );

		try {
			do_action( 'wp_ajax_woocommerce_remove_order_item' );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_all_actions( 'wp_ajax_woocommerce_remove_order_item' );
			if ( null !== $saved_hook ) {
				$wp_filter['wp_ajax_woocommerce_remove_order_item'] = $saved_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the hook this helper swapped.
			}
			$_POST = array();
		}
		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Assert a REST edit with no answer kept TaxJar's $0 and said only that the lookup failed.
	 *
	 * @param WC_Order $order   The order after the edit.
	 * @param int      $lookups Lookups before the edit.
	 */
	private function assert_rest_edit_keeps_answered_no_tax( WC_Order $order, $lookups ) {
		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Still no tax.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note says the store has no saved rates. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
		$this->assertSame( self::failed_lookup_note(), $this->notes( $order )[0], 'The note says the lookup failed.' );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, after a line was saved at another amount and saved back, keeps $0 with no untaxed note, as Recalculate does: the line is what it was taxed on.
	 */
	public function test_rest_edit_without_an_answer_after_a_line_amount_saved_back_is_not_noted_untaxed() {
		$order   = $this->rest_order_answered_with_no_tax_marked_in_an_outage();
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$total   = (string) $item->get_total();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => $total ) ) ) );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The first Save is remembered.' );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assert_rest_edit_keeps_answered_no_tax( $order, $lookups );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, after a line saved at another amount, is noted untaxed: the changed line got no tax because of the outage.
	 */
	public function test_rest_edit_without_an_answer_after_a_line_amount_saved_is_noted_untaxed() {
		$order   = $this->rest_order_answered_with_no_tax_marked_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, after a line was added with Add item(s) and deleted, keeps $0 with no untaxed note, as Recalculate does: the added line is gone.
	 */
	public function test_rest_edit_without_an_answer_after_add_items_and_delete_is_not_noted_untaxed() {
		$order   = $this->rest_order_answered_with_no_tax_marked_in_an_outage();
		$item_id = $this->press_add_items( $order, $this->create_50_product() );
		$order   = $this->press_delete( wc_get_order( $order->get_id() ), $item_id );
		$this->assertFalse( $order->get_item( $item_id ), 'The added line is deleted.' );
		$this->assertCount( 1, $order->get_items() );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'The delete is not noted untaxed. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assert_rest_edit_keeps_answered_no_tax( $order, $lookups );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, after its address was saved with Update and changed back, keeps $0 with no untaxed note, as Recalculate does: the order is at the address it was taxed at.
	 */
	public function test_rest_edit_without_an_answer_after_an_address_saved_back_is_not_noted_untaxed() {
		$order = $this->rest_order_answered_with_no_tax_marked_in_an_outage();
		$order = $this->press_update( $order, $this->order_screen_form( $order ), self::new_postcode_props() );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Update remembers the address it was taxed at.' );
		$order = $this->press_update(
			$order,
			$this->order_screen_form( $order ),
			array(
				'billing_postcode'  => '80202',
				'shipping_postcode' => '80202',
			)
		);
		$this->assertSame( '80202', $order->get_shipping_postcode() );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assert_rest_edit_keeps_answered_no_tax( $order, $lookups );
	}

	/**
	 * @testdox A REST edit with no answer of an order TaxJar answered with no tax, after its address was saved with Update, is noted untaxed: the $0 is not TaxJar's answer for that address.
	 */
	public function test_rest_edit_without_an_answer_after_an_address_saved_is_noted_untaxed() {
		$order   = $this->rest_order_answered_with_no_tax_marked_in_an_outage();
		$order   = $this->press_update( $order, $this->order_screen_form( $order ), self::new_postcode_props() );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox Recalculate with no answer after the address of an order TaxJar answered with no tax was saved with Update: the $0 is not TaxJar's answer for that address, so it is noted untaxed.
	 */
	public function test_recalculate_without_an_answer_after_an_address_saved_on_an_order_answered_with_no_tax_is_noted_untaxed() {
		$this->taxjar = 'no_tax';
		$order        = $this->answered_with_no_tax_in_an_outage( $this->press_recalculate( $this->admin_order() ) );
		$order        = $this->press_update( $order, $this->order_screen_form( $order ), self::new_postcode_props() );

		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ), array( 'postcode' => '80203' ) );

		$this->assert_untaxed_and_told( $order );
	}

	// Save or Update switches the shipping method to or from local pickup, which moves
	// the address the order is taxed at to or from the store's, then Recalculate or a
	// REST edit in an outage (review of services#3133).

	/**
	 * Customer addresses away from the Denver store, in the order's field shape: Portland,
	 * Oregon, which has no sales tax, so its orders are not looked up, and Boulder,
	 * Colorado, which is.
	 *
	 * @param string $where 'portland' or 'boulder'.
	 * @return array
	 */
	private static function customer_address( $where ) {
		$address = 'portland' === $where
			? array(
				'state'    => 'OR',
				'postcode' => '97201',
				'city'     => 'Portland',
			)
			: array(
				'state'    => 'CO',
				'postcode' => '80302',
				'city'     => 'Boulder',
			);

		return array_merge(
			array(
				'country'   => 'US',
				'address_1' => '1 Test Ave',
				'email'     => 'shopper@example.com',
			),
			$address
		);
	}

	/**
	 * A customer address as the order screen's Recalculate posts it.
	 *
	 * @param string $where 'portland' or 'boulder'.
	 * @return array Address fields for press_recalculate().
	 */
	private static function form_address( $where ) {
		$address = self::customer_address( $where );

		return array(
			'state'    => $address['state'],
			'postcode' => $address['postcode'],
			'city'     => $address['city'],
			'street'   => $address['address_1'],
		);
	}

	/**
	 * An unpaid order made in the admin for a customer away from the store: the $100
	 * product and a $10 shipping line, no tax yet.
	 *
	 * @param string $method_id The shipping method: 'flat_rate' or 'local_pickup'.
	 * @param string $where     'portland' or 'boulder'.
	 * @return WC_Order
	 */
	private function order_shipped_by( $method_id, $where ) {
		$order = wc_create_order();
		$order->set_address( self::customer_address( $where ), 'billing' );
		$order->set_address( self::customer_address( $where ), 'shipping' );
		$order->add_product( $this->create_product(), 1 );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			array(
				'method_id'    => $method_id,
				'method_title' => 'local_pickup' === $method_id ? 'Local pickup' : 'Flat rate',
				'total'        => '10',
			)
		);
		$order->add_item( $shipping );
		$order->calculate_totals( false );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * The order items form with the order's shipping lines set to a method, at the same
	 * cost, as the order screen's script posts them (html-order-shipping.php).
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $method_id The shipping method: 'flat_rate' or 'local_pickup'.
	 * @return array
	 */
	private function shipping_method_form( WC_Order $order, $method_id ) {
		$form     = $this->order_screen_form( $order );
		$rate_ids = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$rate_ids[] = (int) $tax_line->get_rate_id();
		}

		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$taxes = $item->get_taxes();

			$form['shipping_method_id'][]              = $item_id;
			$form['shipping_method'][ $item_id ]       = $method_id;
			$form['shipping_method_title'][ $item_id ] = 'local_pickup' === $method_id ? 'Local pickup' : 'Flat rate';
			$form['shipping_cost'][ $item_id ]         = (string) $item->get_total();
			$form['shipping_taxes'][ $item_id ]        = array();
			foreach ( $rate_ids as $rate_id ) {
				$form['shipping_taxes'][ $item_id ][ $rate_id ] = (string) ( $taxes['total'][ $rate_id ] ?? '' );
			}
		}

		return $form;
	}

	/**
	 * The order's shipping method ids.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private static function shipping_method_ids( WC_Order $order ) {
		$method_ids = array();
		foreach ( $order->get_shipping_methods() as $item ) {
			$method_ids[] = $item->get_method_id();
		}

		return $method_ids;
	}

	/**
	 * An order shipped by flat rate to a customer away from the store, with TaxJar's
	 * answer of no tax, then the tax service stops answering. A Portland order is not
	 * looked up: it records no tax charged all the same.
	 *
	 * @param string $where 'portland' or 'boulder'.
	 * @return WC_Order
	 */
	private function shipped_order_answered_with_no_tax_in_an_outage( $where ) {
		$this->taxjar = 'no_tax';
		$order        = $this->order_shipped_by( 'flat_rate', $where );
		$order        = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'flat_rate' ), self::form_address( $where ) );

		return $this->answered_with_no_tax_in_an_outage( $order );
	}

	/**
	 * Press Save with the order's shipping switched to another method.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $method_id The shipping method: 'flat_rate' or 'local_pickup'.
	 * @return WC_Order The order read back.
	 */
	private function save_shipping_method( WC_Order $order, $method_id ) {
		$order = $this->press_save( $order, $this->shipping_method_form( $order, $method_id ) );
		$this->assertSame( array( $method_id ), self::shipping_method_ids( $order ), 'Save switched the shipping method.' );
		$this->assertEqualsWithDelta( 10.0, (float) $order->get_shipping_total(), 0.001, 'At the same cost.' );

		return $order;
	}

	/**
	 * The country, state and ZIP code of the address the order's edits record it was
	 * taxed at.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	private static function recorded_taxed_at( WC_Order $order ) {
		$edits = $order->get_meta( '_wc_connect_taxjar_tax_base_edits' );

		return is_array( $edits['address'] ?? null ) ? array_slice( $edits['address'], 0, 3 ) : null;
	}

	/**
	 * Where the order is shipped to.
	 *
	 * @return array
	 */
	public function provide_portland_or_boulder() {
		return array(
			'Portland, Oregon'  => array( 'portland' ),
			'Boulder, Colorado' => array( 'boulder' ),
		);
	}

	/**
	 * Where orders are stored, and where the order is shipped to.
	 *
	 * @return array
	 */
	public function provide_order_storage_and_destination() {
		$cases = array();
		foreach ( $this->provide_order_storage() as $storage => list( $hpos ) ) {
			foreach ( $this->provide_portland_or_boulder() as $destination => list( $where ) ) {
				$cases[ $storage . ', ' . $destination ] = array( $hpos, $where );
			}
		}

		return $cases;
	}

	/**
	 * @testdox Recalculate with no answer after Save switched an order TaxJar answered with no tax to local pickup: the order is taxed at the store now, and the $0 is not TaxJar's answer for it, so it is noted untaxed.
	 *
	 * @dataProvider provide_order_storage_and_destination
	 *
	 * @param bool   $hpos  Whether orders are stored in the HPOS tables.
	 * @param string $where Where the order is shipped to.
	 */
	public function test_recalculate_without_an_answer_after_save_switched_to_local_pickup_is_noted_untaxed( $hpos, $where ) {
		$this->use_order_storage( $hpos );
		$order = $this->shipped_order_answered_with_no_tax_in_an_outage( $where );
		$order = $this->save_shipping_method( $order, 'local_pickup' );
		$this->assertSame( array( 'US', self::customer_address( $where )['state'], self::customer_address( $where )['postcode'] ), self::recorded_taxed_at( $order ), 'Save remembers the address the order was taxed at.' );
		$lookups = $this->lookups;

		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'local_pickup' ), self::form_address( $where ) );

		$this->assertGreaterThan( $lookups, $this->lookups, 'Recalculate asked about the store address.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox Recalculate with no answer after Save switched an order TaxJar answered with no tax to local pickup and back keeps $0 with no untaxed note: the order is taxed where TaxJar answered for it.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_recalculate_without_an_answer_after_save_switched_to_local_pickup_and_back_is_not_noted_untaxed( $hpos ) {
		$this->use_order_storage( $hpos );
		$order = $this->shipped_order_answered_with_no_tax_in_an_outage( 'boulder' );
		$order = $this->save_shipping_method( $order, 'local_pickup' );
		$order = $this->save_shipping_method( $order, 'flat_rate' );
		$this->assertCount( 1, $order->get_meta( '_wc_connect_taxjar_tax_base_edits', false ), 'One record of the edits.' );
		$lookups = $this->lookups;

		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'flat_rate' ), self::form_address( 'boulder' ) );

		$this->assertGreaterThan( $lookups, $this->lookups, 'Recalculate asked.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'Still no tax.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No note says the store has no saved rates. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
	}

	/**
	 * @testdox Recalculate with no answer after Update switched an order TaxJar answered with no tax to local pickup and saved a new ZIP code: the address it was taxed at is remembered, not the new one, and it is noted untaxed.
	 */
	public function test_recalculate_without_an_answer_after_update_switched_to_local_pickup_with_a_new_address_is_noted_untaxed() {
		$order = $this->shipped_order_answered_with_no_tax_in_an_outage( 'portland' );
		$order = $this->press_update(
			$order,
			$this->shipping_method_form( $order, 'local_pickup' ),
			array(
				'billing_postcode'  => '97204',
				'shipping_postcode' => '97204',
			)
		);
		$this->assertSame( array( 'local_pickup' ), self::shipping_method_ids( $order ) );
		$this->assertSame( '97204', $order->get_shipping_postcode() );
		$this->assertSame( array( 'US', 'OR', '97201' ), self::recorded_taxed_at( $order ), 'Update remembers the address the order was taxed at.' );

		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'local_pickup' ), array_merge( self::form_address( 'portland' ), array( 'postcode' => '97204' ) ) );

		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox Recalculate with no answer after Save switched an order taxed at the store for local pickup to flat rate shipping to Boulder keeps the tax and says it was not updated for the new address.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_recalculate_without_an_answer_after_save_switched_from_local_pickup_says_the_address_is_new( $hpos ) {
		$this->use_order_storage( $hpos );
		$order = $this->order_shipped_by( 'local_pickup', 'boulder' );
		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'local_pickup' ), self::form_address( 'boulder' ) );
		$tax   = (float) $order->get_total_tax();
		$this->assertGreaterThan( 0.0, $tax, 'Taxed at the store first.' );

		$this->start_new_request();
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 503;
		$order        = $this->save_shipping_method( $order, 'flat_rate' );
		$this->assertSame( array( 'US', 'CO', '80202' ), self::recorded_taxed_at( $order ), 'Save remembers the store address the order was taxed at.' );

		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'flat_rate' ), self::form_address( 'boulder' ) );

		$this->assertEqualsWithDelta( $tax, (float) $order->get_total_tax(), 0.001, 'The tax the order had is kept.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing.' );
		$this->assertSame(
			'Tax could not be updated for the new address, because the tax service did not answer or did not accept the address. The tax this order already had was kept. Check the order\'s address and its tax.',
			$this->notes( $order )[0]
		);
	}

	/**
	 * A Boulder order shipped by flat rate that TaxJar answered with no tax, then marked
	 * by a Recalculate in the outage, so the next REST edit asks again.
	 *
	 * @return WC_Order
	 */
	private function shipped_order_answered_with_no_tax_marked_in_an_outage() {
		$order = $this->shipped_order_answered_with_no_tax_in_an_outage( 'boulder' );
		$order = $this->press_recalculate( $order, $this->shipping_method_form( $order, 'flat_rate' ), self::form_address( 'boulder' ) );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'Unchanged: TaxJar\'s $0 stands.' );

		return $order;
	}

	/**
	 * @testdox A REST edit with no answer after Save switched an order TaxJar answered with no tax to local pickup is noted untaxed, as on Recalculate.
	 */
	public function test_rest_edit_without_an_answer_after_save_switched_to_local_pickup_is_noted_untaxed() {
		$order   = $this->shipped_order_answered_with_no_tax_marked_in_an_outage();
		$order   = $this->save_shipping_method( $order, 'local_pickup' );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The edit asked again.' );
		$this->assert_untaxed_and_told( $order );
	}

	/**
	 * @testdox A REST edit with no answer after Save switched an order TaxJar answered with no tax to local pickup and back keeps $0 with no untaxed note, as on Recalculate.
	 */
	public function test_rest_edit_without_an_answer_after_save_switched_to_local_pickup_and_back_is_not_noted_untaxed() {
		$order   = $this->shipped_order_answered_with_no_tax_marked_in_an_outage();
		$order   = $this->save_shipping_method( $order, 'local_pickup' );
		$order   = $this->save_shipping_method( $order, 'flat_rate' );
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( $order );

		$this->assert_rest_edit_keeps_answered_no_tax( $order, $lookups );
	}

	/**
	 * @testdox Recalculate with an answer after Save taxes the order from the answer and forgets the saved edit, so a later outage keeps that tax as it is.
	 */
	public function test_answered_recalculate_forgets_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Save remembers the edit.' );

		$this->taxjar = 'answer';
		$order        = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer.' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edit is taxed: nothing is left to remember.' );
	}

	/**
	 * Whether the tax service answers a REST edit made between Save and Recalculate.
	 *
	 * @return array
	 */
	public function provide_service_up_or_down() {
		return array(
			'service up'   => array( 'answer' ),
			'service down' => array( 503 ),
		);
	}

	/**
	 * @testdox A REST edit that changes nothing the tax is based on keeps the saved edit, so Recalculate with no answer still taxes the saved total at the order's recorded rates.
	 *
	 * @dataProvider provide_service_up_or_down
	 *
	 * @param string|int $taxjar How the tax service answers during the REST edit.
	 */
	public function test_rest_edit_that_keeps_the_tax_keeps_the_saved_edit( $taxjar ) {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );

		$this->taxjar = $taxjar;
		$order        = $this->rest_rename_customer( $order );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The rename asks nothing and keeps the tax.' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The tax still follows the order before Save.' );

		$this->start_new_request();
		$this->taxjar = 503;
		$order        = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, '6% on the saved $50.' );
		$this->assertEqualsWithDelta( 53.0, (float) $order->get_total(), 0.001 );
		$this->assertStringStartsWith( self::failed_lookup_note() . ' Tax updated from ', $this->notes( $order )[0] );
	}

	/**
	 * @testdox A REST edit whose lookup gets no answer keeps the saved edit, which that edit did not see, so a later Recalculate with no answer still taxes it.
	 */
	public function test_unanswered_rest_edit_keeps_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );

		$order = $this->rest_update( $order, array( 'shipping' => array( 'postcode' => '80203' ) ) );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The REST edit keeps the tax.' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The REST edit did not tax the saved $50.' );

		$this->start_new_request();
		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ), array( 'postcode' => '80203' ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, '6% on the saved $50.' );
	}

	/**
	 * @testdox A REST edit the tax service answers taxes the order from the answer and forgets the saved edit.
	 */
	public function test_answered_rest_edit_forgets_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );

		$this->taxjar = 'answer';
		$order        = $this->rest_update( $order, array( 'shipping' => array( 'postcode' => '80203' ) ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer.' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edit is taxed: nothing is left to remember.' );
	}

	/**
	 * @testdox Payment takes the saved edit off the order: a paid order's tax is not calculated again.
	 */
	public function test_payment_forgets_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );

		$order->payment_complete();

		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
	}

	/**
	 * @testdox A lookup with no answer after an answer in the same request keeps an edit saved between them, which no answer has taxed.
	 */
	public function test_unanswered_lookup_after_an_answer_in_one_request_keeps_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();

		// One request, as an integration that saves the order more than once: an edit the
		// tax service answers, the line saved at $50, then an edit whose lookup gets no answer.
		$this->taxjar = 'answer';
		$order        = $this->rest_update( $order, array( 'shipping' => array( 'postcode' => '80203' ) ) );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Nothing saved yet.' );
		wc_save_order_items( $order->get_id(), $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertTrue( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Save remembers the edit.' );
		$this->taxjar = 503;
		$order        = $this->rest_update( $order, array( 'shipping' => array( 'postcode' => '80202' ) ) );

		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The last lookup got no answer.' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'No answer taxed the saved $50.' );

		// Still in the outage, with no rows the answer saved.
		$this->start_new_request();
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );

		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, '6% on the saved $50.' );
	}

	/**
	 * @testdox A calculation that taxes the order's lines from an answer of the same request, as the Store API does from the cart's lookup, forgets the saved edit.
	 */
	public function test_answer_applied_to_the_lines_forgets_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item    = current( $order->get_items() );
		$item_id = $item->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Save remembers the edit.' );

		// This request's answer, for the line's product, applied to the order's line.
		$rate_id  = $this->save_colorado_rate();
		$property = new ReflectionProperty( $this->integration, 'response_rate_ids' );
		$property->setAccessible( true );
		$property->setValue( $this->integration, array( $item->get_product_id() . '-0' => array( $rate_id ) ) );
		$lookups = $this->lookups;

		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( $lookups, $this->lookups, 'Nothing else was asked.' );
		$this->assertEqualsWithDelta( 3.0, (float) $order->get_total_tax(), 0.001, '6% on the saved $50, from the answer.' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edit is taxed: nothing is left to remember.' );
	}

	/**
	 * @testdox Shipping an unpaid order takes the saved edit off at its next save: a shipped order's tax is not calculated again.
	 */
	public function test_shipping_forgets_the_saved_edit() {
		$order   = $this->taxed_order_in_an_outage();
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save( $order, $this->order_screen_form( $order, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );

		$this->ship( $order );
		$order = wc_get_order( $order->get_id() );
		$order->set_customer_note( 'Leave it at the door.' );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		$this->assertNull( $order->get_date_paid(), 'Not paid.' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
	}

	/**
	 * @testdox Save of an unchanged form, and Save on an order with no tax, remember nothing.
	 */
	public function test_save_without_a_change_remembers_nothing() {
		$order = $this->taxed_order_in_an_outage();
		$order = $this->press_save( $order, $this->order_screen_form( $order ) );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Nothing changed.' );

		$untaxed = $this->admin_order();
		$item_id = current( $untaxed->get_items() )->get_id();
		$untaxed = $this->press_save( $untaxed, $this->order_screen_form( $untaxed, array( $item_id => array( 'total' => '50' ) ) ) );
		$this->assertFalse( $untaxed->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'No tax to keep.' );
	}

	/**
	 * @testdox Recalculate with no answer on an unchanged order says the tax was kept, once per outage, however often it is pressed.
	 */
	public function test_recalculate_without_an_answer_notes_a_kept_tax_once() {
		$order = $this->taxed_order_in_an_outage();

		for ( $press = 0; $press < 3; $press++ ) {
			$order = $this->press_recalculate( $order );
			$this->start_new_request();
		}

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001 );
		$kept = array_values(
			array_filter(
				$this->notes( $order ),
				static function ( $note ) {
					return 0 === strpos( $note, 'Tax could not be calculated for this order' );
				}
			)
		);
		$this->assertSame( array( self::kept_tax_note() ), $kept, 'One note, which says the tax was kept.' );
	}

	/**
	 * @testdox After an answer, the next outage notes the kept tax again.
	 */
	public function test_recalculate_without_an_answer_notes_a_kept_tax_again_in_a_later_outage() {
		$order = $this->press_recalculate( $this->taxed_order_in_an_outage() );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = $this->press_recalculate( $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered.' );

		$this->start_new_request();
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 503;
		$order        = $this->press_recalculate( $order );

		$this->assertCount( 2, array_keys( $this->notes( $order ), self::kept_tax_note(), true ), 'Each outage notes it.' );
	}

	/**
	 * The "Tax not calculated" tip. It is true after a lookup with no answer and after an
	 * edit that asked nothing.
	 *
	 * @return string
	 */
	private static function tip_text() {
		return 'The tax on this order may be wrong, because it was not looked up after the last change, or the lookup failed. It is looked up again when you press Recalculate, and before the customer pays through the order\'s payment link.';
	}

	/**
	 * @testdox The order screen's "Tax not calculated" tip says the tax may be wrong, why, and what to do.
	 */
	public function test_tax_not_calculated_tip_says_the_tax_may_be_wrong() {
		$order = $this->press_recalculate( $this->taxed_order_in_an_outage() );

		$this->assertStringContainsString( self::tip_text(), html_entity_decode( $this->order_totals_after_tax( $order ), ENT_QUOTES ) );
	}

	/**
	 * @testdox Saving an order's items without Recalculate adds no note, even when the lookup gets no answer and code recalculates the order after.
	 */
	public function test_saving_order_items_without_recalculate_adds_no_note() {
		$order        = $this->admin_order();
		$this->taxjar = 503;
		$_POST        = array(
			'country'  => 'US',
			'state'    => 'CO',
			'postcode' => '80202',
			'city'     => 'Denver',
		);

		// The order was placed in an earlier request, so recalculating it from code asks the
		// tax service nothing: its items and address did not change.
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

		wc_save_order_items( $order->get_id(), array() );
		// Code that recalculates the order afterwards in the same request is not Recalculate.
		$order = wc_get_order( $order->get_id() );
		$order->calculate_totals( true );
		$order = wc_get_order( $order->get_id() );

		$this->assertGreaterThan( 0, $this->lookups, 'The lookup ran.' );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
	}

	/**
	 * @testdox Recalculate on a VAT exempt order with no answer adds no note: WooCommerce took its tax off, not a missing rate.
	 */
	public function test_recalculate_of_a_vat_exempt_order_adds_no_note() {
		$order = $this->admin_order();
		$order->update_meta_data( 'is_vat_exempt', 'yes' );
		$order->save();
		$this->taxjar = 503;

		$order = $this->press_recalculate( $order );

		$this->assertGreaterThan( 0, $this->lookups, 'The lookup ran.' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	/**
	 * @testdox A paid order that has no tax keeps it on Recalculate with no answer, and gets no note: its tax is locked.
	 */
	public function test_recalculate_of_a_paid_order_without_tax_adds_no_note() {
		$order = $this->admin_order( 'processing' );
		$order->set_date_paid( time() );
		$order->save();
		$this->taxjar = 503;

		// The order was paid in an earlier request. One created in this request, as an
		// import that creates an order already paid, is not locked yet.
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

		$order = $this->press_recalculate( $order );

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001 );
		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
	}

	// -------------------------------------------------------------------------
	// REST API
	// -------------------------------------------------------------------------

	/**
	 * @testdox A new REST order with no answer and no saved rates: no tax, one note that says why, and a place in the notice.
	 *
	 * @dataProvider provide_no_answer
	 *
	 * @param string|int $outage How the tax service fails.
	 */
	public function test_rest_order_without_an_answer_or_saved_rates_is_untaxed_and_told( $outage ) {
		$this->taxjar = $outage;

		$order = $this->rest_create();

		$this->assert_untaxed_and_told( $order );
		$this->assertCount( 1, $this->notes( $order ), 'Only that note: ' . wp_json_encode( $this->notes( $order ) ) );
	}

	/**
	 * @testdox A new REST order with no answer and a saved rate keeps its note from before, and is not listed.
	 */
	public function test_rest_order_without_an_answer_with_saved_rates_keeps_the_old_note() {
		$this->save_colorado_rate();
		$this->taxjar = 503;

		$order = $this->rest_create();

		$this->assert_taxed_and_quiet( $order );
		$notes = $this->notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'did not answer or did not accept the order\'s address', $notes[0] );
	}

	/**
	 * @testdox A new REST order for an address the tax service refused keeps its note from before, and is not listed.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses the address.
	 */
	public function test_rest_order_for_a_refused_address_keeps_the_old_note( $refusal ) {
		$this->taxjar = $refusal;

		$order = $this->rest_create();

		$this->assertSame( array(), $this->untaxed_notes( $order ) );
		$this->assertSame( array(), $this->noticed_order_ids() );
		$notes = $this->notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'did not answer or did not accept the order\'s address', $notes[0] );
	}

	// -------------------------------------------------------------------------
	// The admin notice
	// -------------------------------------------------------------------------

	/**
	 * Render the notice on a screen.
	 *
	 * @param string $screen Screen id.
	 * @return string
	 */
	private function render_notice( $screen ) {
		set_current_screen( $screen );
		ob_start();
		( new UntaxedOrdersNotice() )->render();

		return (string) ob_get_clean();
	}

	/**
	 * @testdox The notice lists the latest orders with links, on WooCommerce screens and the Dashboard.
	 */
	public function test_notice_shows_on_woocommerce_screens_and_the_dashboard() {
		$notice = new UntaxedOrdersNotice();
		$orders = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$orders[] = wc_create_order();
			$notice->record( end( $orders ) );
		}

		$html = $this->render_notice( 'woocommerce_page_wc-settings' );

		$this->assertStringContainsString( '7 orders got no sales tax, because the sales tax service did not answer and the store has no saved tax rates for their addresses. Each order has a note about it. Check whether tax is due on them.', $html );
		$this->assertStringContainsString( 'notice-dismiss', $html );
		$this->assertStringContainsString( '<span class="screen-reader-text">Dismiss this notice.</span></a>', $html, 'The dismiss link has a name for screen readers.' );
		$this->assertStringContainsString( '#' . $orders[6]->get_order_number(), $html, 'Newest is linked.' );
		$this->assertStringNotContainsString( '#' . $orders[1]->get_order_number() . '<', $html, 'Only the 5 latest are linked.' );
		$this->assertNotSame( '', $this->render_notice( 'dashboard' ) );
		$this->assertSame( '', $this->render_notice( 'edit-post' ), 'Not on other screens.' );
	}

	/**
	 * @testdox The notice for one order says so in the singular.
	 */
	public function test_notice_for_one_order() {
		$order = wc_create_order();
		( new UntaxedOrdersNotice() )->record( $order );

		$html = $this->render_notice( 'dashboard' );

		$this->assertStringContainsString( '1 order got no sales tax, because the sales tax service did not answer and the store has no saved tax rates for its address. The order has a note about it. Check whether tax is due on it.', $html );
		$this->assertStringContainsString( 'Latest: <a href="', $html );
		$this->assertStringContainsString( '#' . $order->get_order_number() . '</a>', $html );
	}

	/**
	 * @testdox The notice is shown only to users who can manage WooCommerce, and only when an order was listed.
	 */
	public function test_notice_needs_manage_woocommerce_and_an_order() {
		$this->assertSame( '', $this->render_notice( 'dashboard' ), 'Nothing listed.' );

		( new UntaxedOrdersNotice() )->record( wc_create_order() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->render_notice( 'dashboard' ) );
	}

	/**
	 * @testdox An order is listed once, the list keeps the latest 20, and the count goes on.
	 */
	public function test_notice_record_keeps_the_latest_orders_once() {
		$notice = new UntaxedOrdersNotice();
		$first  = wc_create_order();
		$notice->record( $first );
		$notice->record( wc_get_order( $first->get_id() ) );
		$this->assertSame( 1, $notice->get_stored()['count'] );

		for ( $i = 0; $i < 21; $i++ ) {
			$notice->record( wc_create_order() );
		}

		$stored = $notice->get_stored();
		$this->assertSame( 22, $stored['count'] );
		$this->assertCount( 20, $stored['order_ids'] );
		$this->assertNotContains( $first->get_id(), $stored['order_ids'] );
	}

	/**
	 * @testdox Forgetting a listed order takes it off and lowers the count; the last one removes the option.
	 */
	public function test_notice_forget_takes_a_listed_order_off() {
		$notice = new UntaxedOrdersNotice();
		$orders = array( wc_create_order(), wc_create_order(), wc_create_order() );
		foreach ( $orders as $order ) {
			$notice->record( $order );
		}

		$notice->forget( $orders[1]->get_id() );

		$this->assertSame(
			array(
				'count'     => 2,
				'order_ids' => array( $orders[0]->get_id(), $orders[2]->get_id() ),
			),
			$notice->get_stored()
		);

		$notice->forget( $orders[0]->get_id() );
		$notice->forget( $orders[2]->get_id() );

		$this->assertFalse( get_option( UntaxedOrdersNotice::OPTION_NAME ), 'Nothing left to show.' );
	}

	/**
	 * @testdox Forgetting an order that is not listed writes nothing; one past the kept list leaves the count.
	 */
	public function test_notice_forget_of_an_unlisted_order_writes_nothing() {
		global $wpdb;

		$notice = new UntaxedOrdersNotice();
		$first  = wc_create_order();
		$notice->record( $first );
		for ( $i = 0; $i < 21; $i++ ) {
			$notice->record( wc_create_order() );
		}
		$before = $notice->get_stored();
		$this->assertNotContains( $first->get_id(), $before['order_ids'], 'The first order is past the kept list.' );

		$writes = 0;
		$count  = static function ( $query ) use ( &$writes, $wpdb ) {
			if ( preg_match( '/^\s*(UPDATE|INSERT|DELETE)\b.*' . preg_quote( $wpdb->options, '/' ) . '/is', $query ) ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );
		$notice->forget( $first->get_id() );
		$notice->forget( 999999 );
		remove_filter( 'query', $count );

		$this->assertSame( 0, $writes, 'No option write.' );
		$this->assertSame( $before, $notice->get_stored() );

		$notice->forget( $before['order_ids'][0] );
		$this->assertSame( 21, $notice->get_stored()['count'] );
		$this->assertCount( 19, $notice->get_stored()['order_ids'] );
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", UntaxedOrdersNotice::OPTION_NAME ) ), 'Still not autoloaded.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @testdox Dismissing clears the notice until another order is listed; a bad nonce or a user who can't manage WooCommerce does nothing.
	 */
	public function test_dismiss_clears_the_notice() {
		$notice = new UntaxedOrdersNotice();
		$notice->record( wc_create_order() );

		$dismiss = function () use ( $notice ) {
			add_filter(
				'wp_redirect',
				static function () {
					throw new Exception( 'redirected' );
				}
			);
			try {
				$notice->handle_dismiss();
			} catch ( Exception $e ) {
				$this->assertSame( 'redirected', $e->getMessage() );
			}
			remove_all_filters( 'wp_redirect' );
		};

		$_GET['_wpnonce'] = 'bad';
		$dismiss();
		$this->assertSame( 1, $notice->get_stored()['count'], 'A bad nonce does nothing.' );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$_GET['_wpnonce'] = wp_create_nonce( UntaxedOrdersNotice::DISMISS_ACTION );
		$dismiss();
		$this->assertSame( 1, $notice->get_stored()['count'], 'An editor cannot dismiss it.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$_GET['_wpnonce'] = wp_create_nonce( UntaxedOrdersNotice::DISMISS_ACTION );
		$dismiss();
		unset( $_GET['_wpnonce'] );
		$this->assertSame( 0, $notice->get_stored()['count'], 'Dismissed.' );

		$notice->record( wc_create_order() );
		$this->assertSame( 1, $notice->get_stored()['count'], 'A new order shows it again.' );
	}

	/**
	 * @testdox A stored value of the wrong shape reads as an empty list.
	 */
	public function test_notice_reads_a_broken_option_as_empty() {
		update_option( UntaxedOrdersNotice::OPTION_NAME, 'broken' );

		$this->assertSame(
			array(
				'count'     => 0,
				'order_ids' => array(),
			),
			( new UntaxedOrdersNotice() )->get_stored()
		);
	}

	// -------------------------------------------------------------------------
	// An order whose last lookup got no answer: the order screen, and payment
	// through the order's payment link (George's ask 1 on WOOTAX-470).
	// -------------------------------------------------------------------------

	/**
	 * What the order screen prints after the tax rows of an order's totals.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function order_totals_after_tax( WC_Order $order ) {
		ob_start();
		do_action( 'woocommerce_admin_order_totals_after_tax', $order->get_id() );

		return (string) ob_get_clean();
	}

	/**
	 * Show the order's payment page, as WooCommerce does just before the form.
	 *
	 * @param WC_Order $order The order, which the page shows.
	 */
	private function show_pay_page( WC_Order $order ) {
		do_action( 'before_woocommerce_pay_form', $order, 'Pay for order', array() );
	}

	/**
	 * Submit the order's payment form, as WooCommerce does before it takes the payment.
	 *
	 * @param WC_Order $order The order being paid.
	 * @return bool Whether WooCommerce would take the payment: no error notice was added.
	 */
	private function submit_payment( WC_Order $order ) {
		do_action( 'woocommerce_before_pay_action', $order );

		return 0 === wc_notice_count( 'error' );
	}

	/**
	 * An order placed while the tax service did not answer, in a later request.
	 *
	 * @param bool $saved_rate Whether a saved 6% rate taxed it at checkout.
	 * @return WC_Order
	 */
	private function order_placed_during_an_outage( $saved_rate ) {
		if ( $saved_rate ) {
			$this->save_colorado_rate();
		}
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();
		$this->assertEqualsWithDelta( $saved_rate ? 6.0 : 0.0, (float) $order->get_total_tax(), 0.001, 'Checkout tax' );
		$this->assertTrue( $order->needs_payment(), 'The order waits for payment' );

		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Mark a shipment of all the order's lines fulfilled, with WooCommerce's order
	 * fulfillments, as a store does when it ships an order on account or cash on delivery
	 * before payment.
	 *
	 * @param WC_Order $order Order.
	 */
	private function ship( WC_Order $order ) {
		if ( ! class_exists( Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment::class ) ) {
			$this->markTestSkipped( 'Order fulfillments need WooCommerce 10.2 or later.' );
		}

		update_option( 'woocommerce_feature_fulfillments_enabled', 'yes' );
		wc_get_container()->get( Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsController::class )->initialize_fulfillments();

		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$items[] = array(
				'item_id' => $item_id,
				'qty'     => $item->get_quantity(),
			);
		}

		$fulfillment = new Automattic\WooCommerce\Admin\Features\Fulfillments\Fulfillment();
		$fulfillment->set_props(
			array(
				'entity_type' => WC_Order::class,
				'entity_id'   => (string) $order->get_id(),
				'status'      => 'fulfilled',
			)
		);
		$fulfillment->set_items( $items );
		$fulfillment->save();
	}

	/**
	 * @testdox The order screen shows "Tax not calculated" in the totals while the order's last lookup got no answer, and not once it is answered.
	 */
	public function test_order_screen_shows_tax_not_calculated_until_the_lookup_is_answered() {
		$order = $this->order_placed_during_an_outage( false );

		$this->assertStringContainsString( 'Tax not calculated:', $this->order_totals_after_tax( $order ) );

		$this->taxjar = 'answer';
		$order        = $this->rest_rename_customer( $order );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'Answered: nothing shown' );
	}

	/**
	 * @testdox The order screen shows nothing for a locked order whose lookup got no answer: it keeps the tax it was charged.
	 */
	public function test_order_screen_shows_nothing_for_a_locked_order() {
		$order = $this->order_placed_during_an_outage( false );
		$order->payment_complete();

		$this->assertSame( '', $this->order_totals_after_tax( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * @testdox The payment page of an order placed while the tax service did not answer asks TaxJar first, and shows the tax it answers.
	 *
	 * @dataProvider provide_saved_rate_or_not
	 *
	 * @param bool $saved_rate Whether a saved rate taxed it at checkout.
	 */
	public function test_pay_page_asks_the_tax_service_before_the_customer_pays( $saved_rate ) {
		$order        = $this->order_placed_during_an_outage( $saved_rate );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;

		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The page shows the tax answered' );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001, 'Saved' );
		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );

		$this->start_new_request();
		$lookups = $this->lookups;
		$order   = wc_get_order( $order->get_id() );
		$this->show_pay_page( $order );
		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertSame( $lookups, $this->lookups, 'Once answered, the page and the payment ask nothing' );
	}

	/**
	 * @testdox When TaxJar still does not answer, the payment page keeps the order's tax and its mark, adds no note, and asks once per request.
	 *
	 * @dataProvider provide_saved_rate_or_not
	 *
	 * @param bool $saved_rate Whether a saved rate taxed it at checkout.
	 */
	public function test_pay_page_lookup_that_fails_again_keeps_the_order_as_it_is( $saved_rate ) {
		$order   = $this->order_placed_during_an_outage( $saved_rate );
		$notes   = $this->notes( $order );
		$lookups = $this->lookups;

		$this->show_pay_page( $order );
		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request in the request' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( $saved_rate ? 6.0 : 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertSame( $notes, $this->notes( $order ), 'No new note' );
		$this->assertStringContainsString( 'Tax not calculated:', $this->order_totals_after_tax( $order ), 'Still marked' );
	}

	/**
	 * @testdox A payment while TaxJar still does not answer goes ahead with the order's tax, keeps the mark, and the note says so (D-4 on WOOTAX-470).
	 */
	public function test_payment_while_the_tax_service_still_does_not_answer_goes_ahead_with_a_note() {
		$order   = $this->order_placed_during_an_outage( false );
		$lookups = $this->lookups;

		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertStringContainsString( 'Tax not calculated:', $this->order_totals_after_tax( $order ), 'Still marked' );
		$this->assertStringStartsWith( 'Tax not calculated: the sales tax service did not answer when the customer paid', $this->notes( $order )[0] );

		// Once paid, the order is locked: it keeps the tax it was charged.
		$order->payment_complete();
		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups, $this->lookups, 'A paid order is not looked up' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'A locked order shows no mark' );
	}

	/**
	 * @testdox A payment whose lookup changes the total does not go ahead: the customer is asked to check the new total and pay again, and then pays it.
	 */
	public function test_payment_whose_lookup_changes_the_total_is_stopped_once() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;

		$this->assertFalse( $this->submit_payment( $order ), 'The payment does not go ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$this->assertSame( array( 'The tax on this order was updated. Check the new total, then pay again.' ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001, 'The new total is saved' );

		wc_clear_notices();
		$this->start_new_request();
		$this->assertTrue( $this->submit_payment( wc_get_order( $order->get_id() ) ), 'The next payment goes ahead' );
		$this->assertSame( $lookups + 1, $this->lookups, 'Without another request' );
	}

	/**
	 * @testdox A payment whose lookup keeps the total goes ahead, and the order's mark goes.
	 */
	public function test_payment_whose_lookup_keeps_the_total_goes_ahead() {
		$order        = $this->order_placed_during_an_outage( true );
		$this->taxjar = 'answer';

		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
	}

	/**
	 * @testdox A payment whose lookup the tax service refuses for the address (a 400 or 404) goes ahead with the order's tax, takes the mark off, and the note says the address was not accepted, not that the service did not answer.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses the address.
	 */
	public function test_payment_whose_lookup_is_refused_for_the_address_goes_ahead_with_a_note( $refusal ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = $refusal;
		$lookups      = $this->lookups;
		$notes        = $this->notes( $order );

		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The tax service answered: the mark goes' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No "Tax not calculated" row' );
		$new_notes = array_slice( $this->notes( $order ), 0, count( $this->notes( $order ) ) - count( $notes ) );
		$this->assertCount( 1, $new_notes, 'One note: ' . wp_json_encode( $new_notes ) );
		$this->assertStringStartsWith( 'Tax not calculated: the tax could not be looked up before the customer paid through the order\'s payment link, because the sales tax service did not accept the order\'s address. The order kept its current tax of ', $new_notes[0] );
		$this->assertStringEndsWith( 'Check the order\'s address and its tax.', $new_notes[0] );
		$this->assertStringNotContainsString( 'did not answer', $new_notes[0] );
	}

	/**
	 * @testdox A payment page whose lookup the tax service refuses for the address takes the mark off and adds one note: later views and the payment ask nothing.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses the address.
	 */
	public function test_pay_page_lookup_refused_for_the_address_takes_the_mark_off_with_one_note( $refusal ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = $refusal;
		$lookups      = $this->lookups;
		$notes        = count( $this->notes( $order ) );

		$this->show_pay_page( $order );

		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$this->show_pay_page( $order );
		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'Asked once, on the first view' );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The mark goes' );
		$this->assertCount( $notes + 1, $this->notes( $order ), 'One note' );
		$this->assertStringContainsString( 'because the sales tax service did not accept the order\'s address', $this->notes( $order )[0] );
	}

	/**
	 * Record the failures the integration remembers with set_transient().
	 */
	private function record_remembered_failures() {
		add_action(
			'set_transient',
			function ( $transient, $value, $expiration ) {
				if ( 0 === strpos( $transient, 'failed_' ) ) {
					$this->remembered_failures[ $transient ] = $expiration;
				}
			},
			10,
			3
		);
	}

	/**
	 * Count the saves of existing orders, which send the order.updated webhook.
	 *
	 * @return ArrayObject Its count() is the number of saves since this was called.
	 */
	private function count_order_saves() {
		$saves = new ArrayObject();
		add_action(
			'woocommerce_update_order',
			static function ( $order_id ) use ( $saves ) {
				$saves[] = $order_id;
			}
		);

		return $saves;
	}

	/**
	 * @testdox While TaxJar hangs, a payment page view waits at most the cart's time limit (10 s, wc_services_cart_tax_lookup_timeout), not the 60 s of other order lookups (D-5 on WOOTAX-470).
	 */
	public function test_pay_page_view_waits_at_most_the_cart_time_limit() {
		$order               = $this->order_placed_during_an_outage( false );
		$this->taxjar        = 'timeout';
		$this->seen_timeouts = array();

		$this->show_pay_page( $order );

		$this->assertSame( array( 10 ), $this->seen_timeouts, 'One TaxJar request, with the cart limit' );

		// A store that raised the cart limit raises this one too.
		$second = $this->order_placed_during_an_outage( false );
		add_filter(
			'wc_services_cart_tax_lookup_timeout',
			static function () {
				return 25;
			}
		);
		$this->taxjar        = 'timeout';
		$this->seen_timeouts = array();

		$this->show_pay_page( $second );

		$this->assertSame( array( 25 ), $this->seen_timeouts, 'The filtered limit' );
	}

	/**
	 * @testdox A payment page view whose lookup gets no answer is remembered for a minute for that order: views in that minute make no TaxJar request and do not recalculate or save the order (no order.updated webhook); another order still asks, and after the minute the view asks again.
	 */
	public function test_pay_page_view_failure_is_remembered_for_a_minute_per_order() {
		$order = $this->order_placed_during_an_outage( false );
		$other = $this->order_placed_during_an_outage( false );
		$this->record_remembered_failures();
		$this->taxjar = 'timeout';
		$lookups      = $this->lookups;

		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'The first view asks' );
		$this->assertSame( array( 60 ), array_values( $this->remembered_failures ), 'Remembered for one minute' );

		$this->start_new_request();
		$order    = wc_get_order( $order->get_id() );
		$modified = $order->get_date_modified()->getTimestamp();
		$saves    = $this->count_order_saves();
		$this->show_pay_page( $order );
		$this->start_new_request();
		$this->show_pay_page( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups + 1, $this->lookups, 'Views in that minute ask nothing' );
		$this->assertCount( 0, $saves, 'Nor save the order' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $modified, $order->get_date_modified()->getTimestamp(), 'Not modified' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );

		$this->show_pay_page( wc_get_order( $other->get_id() ) );
		$this->assertSame( $lookups + 2, $this->lookups, 'Another order\'s view asks' );

		foreach ( array_keys( $this->remembered_failures ) as $transient ) {
			delete_transient( $transient );
		}
		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = wc_get_order( $order->get_id() );
		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 3, $this->lookups, 'After the minute, the view asks again' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'And shows the tax answered' );
	}

	/**
	 * @testdox Pay after a payment page view whose lookup got no answer still asks TaxJar, with the full 60 s limit as placing an order does, and a view after it in that minute asks nothing.
	 */
	public function test_payment_after_a_failed_pay_page_view_asks_with_the_full_time_limit() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'timeout';
		add_filter(
			'wc_services_cart_tax_lookup_timeout',
			static function () {
				return 3;
			}
		);
		$this->show_pay_page( $order );
		$lookups             = $this->lookups;
		$this->seen_timeouts = array();

		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'Pay asks although the view failed less than a minute ago' );
		$this->assertSame( array( 60 ), $this->seen_timeouts, 'With the full limit, not the cart one' );
		$this->assertStringStartsWith( 'Tax not calculated: the sales tax service did not answer when the customer paid', $this->notes( wc_get_order( $order->get_id() ) )[0] );

		$this->start_new_request();
		$this->show_pay_page( wc_get_order( $order->get_id() ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'A view in the minute after Pay failed asks nothing' );
	}

	/**
	 * Pay for an order through the Store API (POST /wc/store/v1/checkout/<id>), with the
	 * cheque gateway, as a guest with the order's key.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $route_base The route of the payment, without the order's id.
	 * @return WP_REST_Response
	 */
	private function pay_through_store_api( WC_Order $order, $route_base = '/wc/store/v1/checkout/' ) {
		return $this->send_store_api_request( $route_base . $order->get_id(), $this->store_api_payment_body( $order ) );
	}

	/**
	 * Pay for orders with one batch request (POST /wc/store/v1/batch), as
	 * pay_through_store_api() does for one order.
	 *
	 * @param WC_Order[] $orders      The orders, one payment each.
	 * @param string     $route_base  The route of each payment, without the order's id.
	 * @param string     $batch_route The route of the batch request.
	 * @return array[] Status and body of each payment's response.
	 */
	private function pay_through_store_api_batch( array $orders, $route_base = '/wc/store/v1/checkout/', $batch_route = '/wc/store/v1/batch' ) {
		$requests = array();
		foreach ( $orders as $order ) {
			$requests[] = array(
				'method' => 'POST',
				'path'   => $route_base . $order->get_id() . '?key=' . $order->get_order_key(),
				'body'   => $this->store_api_payment_body( $order ),
			);
		}

		return $this->send_store_api_batch( $requests, $batch_route );
	}

	/**
	 * Send a batch request to the Store API.
	 *
	 * @param array[] $requests    The requests in it.
	 * @param string  $batch_route The route of the batch request.
	 * @return array[] Status and body of each response.
	 */
	private function send_store_api_batch( array $requests, $batch_route = '/wc/store/v1/batch' ) {
		$response = $this->send_store_api_request( $batch_route, array( 'requests' => $requests ) );
		$this->assertSame( 207, $response->get_status(), 'Batch: ' . wp_json_encode( $response->get_data() ) );

		return $response->get_data()['responses'];
	}

	/**
	 * The body of a Store API request that pays for an order with the cheque gateway.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private function store_api_payment_body( WC_Order $order ) {
		$address = array_merge(
			self::address(),
			array(
				'first_name' => 'Ann',
				'last_name'  => 'Lee',
				'phone'      => '5555555555',
			)
		);
		unset( $address['email'] );

		return array(
			'key'              => $order->get_order_key(),
			'billing_email'    => $order->get_billing_email(),
			'billing_address'  => array_merge( $address, array( 'email' => $order->get_billing_email() ) ),
			'shipping_address' => $address,
			'payment_method'   => 'cheque',
		);
	}

	/**
	 * Send a POST request to the Store API, with the cheque gateway on.
	 *
	 * @param string $route The route.
	 * @param array  $body  The body.
	 * @return WP_REST_Response
	 */
	private function send_store_api_request( $route, array $body ) {
		update_option(
			'woocommerce_cheque_settings',
			array(
				'enabled' => 'yes',
				'title'   => 'Check payments',
			)
		);
		WC()->payment_gateways()->init();
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

		// What WordPress sets for a REST request, which rest_get_server()->dispatch() does not.
		$GLOBALS['wp']->query_vars['rest_route'] = $route;

		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		try {
			return rest_get_server()->dispatch( $request );
		} finally {
			remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
			delete_option( 'woocommerce_cheque_settings' );
			WC()->payment_gateways()->init();
		}
	}

	/**
	 * @testdox A payment through the Store API's route for an order asks TaxJar first, as the payment page does: a new total stops the payment once, then it goes through.
	 */
	public function test_store_api_payment_asks_the_tax_service_and_stops_once_for_a_new_total() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 409, $response->get_status(), 'Stopped: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wc_services_order_tax_updated', $response->get_data()['code'] );
		$this->assertSame( 'The tax on this order was updated. Check the new total, then pay again.', $response->get_data()['message'] );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );

		$this->start_new_request();
		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'Without another request' );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * @testdox A payment through the Store API's route while TaxJar still does not answer goes ahead with the order's tax, keeps the mark, and the note says so.
	 */
	public function test_store_api_payment_while_the_tax_service_still_does_not_answer_goes_ahead_with_a_note() {
		$order   = $this->order_placed_during_an_outage( false );
		$lookups = $this->lookups;

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$payment_notes = array_filter(
			$this->notes( $order ),
			static function ( $note ) {
				return 0 === strpos( $note, 'Tax not calculated: the sales tax service did not answer when the customer paid through the order\'s payment link' );
			}
		);
		$this->assertCount( 1, $payment_notes, 'The note: ' . wp_json_encode( $this->notes( $order ) ) );
	}

	/**
	 * @testdox A payment sent in a Store API batch request asks TaxJar first, as the same payment sent on its own does (WOOTAX-528): a new total stops the payment once, then it goes through.
	 *
	 * @dataProvider provide_store_api_payment_routes
	 *
	 * @param string $route_base  The route of the payment, without the order's id.
	 * @param string $batch_route The route of the batch request.
	 */
	public function test_batched_store_api_payment_asks_the_tax_service_and_stops_once_for_a_new_total( $route_base, $batch_route ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;

		$payment = $this->pay_through_store_api_batch( array( $order ), $route_base, $batch_route )[0];

		$this->assertSame( 409, $payment['status'], 'Stopped: ' . wp_json_encode( $payment ) );
		$this->assertSame( 'wc_services_order_tax_updated', $payment['body']['code'] );
		$this->assertSame( 'The tax on this order was updated. Check the new total, then pay again.', $payment['body']['message'] );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertCount( 1, $this->recalculated_notes( $order ), 'The note: ' . wp_json_encode( $this->notes( $order ) ) );

		$this->start_new_request();
		$payment = $this->pay_through_store_api_batch( array( $order ), $route_base, $batch_route )[0];

		$this->assertSame( 200, $payment['status'], 'Paid: ' . wp_json_encode( $payment ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'Without another request' );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * The routes WooCommerce registers for the payment of an order, one in another case,
	 * which WordPress matches too, and WordPress's own batch route.
	 *
	 * @return array[]
	 */
	public function provide_store_api_payment_routes() {
		return array(
			'versioned'               => array( '/wc/store/v1/checkout/', '/wc/store/v1/batch' ),
			'not versioned'           => array( '/wc/store/checkout/', '/wc/store/v1/batch' ),
			'in another case'         => array( '/wc/store/v1/Checkout/', '/wc/store/v1/batch' ),
			'WordPress\'s batch route' => array( '/wc/store/v1/checkout/', '/batch/v1' ),
		);
	}

	/**
	 * @testdox A payment through the Store API's route without a version (/wc/store/checkout/<id>) is stopped once for a new total too (WOOTAX-528).
	 */
	public function test_store_api_payment_without_a_route_version_stops_once_for_a_new_total() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;

		$response = $this->pay_through_store_api( $order, '/wc/store/checkout/' );

		$this->assertSame( 409, $response->get_status(), 'Stopped: ' . wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );

		$this->start_new_request();
		$response = $this->pay_through_store_api( $order, '/wc/store/checkout/' );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
	}

	/**
	 * @testdox A payment through the Store API is stopped for a new total too when the id in its body, which WooCommerce reads before the one in the route, is the order's (WOOTAX-528).
	 *
	 * @dataProvider provide_batched_or_not
	 *
	 * @param bool $batched Whether the payment is sent in a batch request.
	 */
	public function test_store_api_payment_with_the_order_id_in_its_body_is_stopped_for_a_new_total( $batched ) {
		$other        = $this->admin_order();
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$route        = '/wc/store/v1/checkout/' . $other->get_id();
		$body         = array_merge( $this->store_api_payment_body( $order ), array( 'id' => $order->get_id() ) );

		if ( $batched ) {
			$payment = $this->send_store_api_batch(
				array(
					array(
						'method' => 'POST',
						'path'   => $route,
						'body'   => $body,
					),
				)
			)[0];
			$status  = $payment['status'];
		} else {
			$status = $this->send_store_api_request( $route, $body )->get_status();
		}

		$this->assertSame( 409, $status, 'Stopped' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );
	}

	/**
	 * @testdox A payment through the Store API goes through at once when code recalculated the order earlier in the same process and TaxJar answered then: the payment itself changes no total (WOOTAX-528, iyut).
	 *
	 * @dataProvider provide_batched_or_not
	 *
	 * @param bool $batched Whether the payment is sent in a batch request.
	 */
	public function test_store_api_payment_is_not_stopped_for_a_total_changed_before_it_in_the_same_process( $batched ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$order->calculate_totals( true );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001, 'Recalculated before the payment' );
		$lookups = $this->lookups;

		$status = $batched ? $this->pay_through_store_api_batch( array( $order ) )[0]['status'] : $this->pay_through_store_api( $order )->get_status();

		$this->assertSame( 200, $status, 'Paid' );
		$this->assertSame( $lookups, $this->lookups, 'TaxJar is not asked again' );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * @testdox A payment sent in a Store API batch request while TaxJar still does not answer goes ahead with the order's tax, keeps the mark, and the note says so (WOOTAX-528).
	 */
	public function test_batched_store_api_payment_while_the_tax_service_does_not_answer_goes_ahead_with_a_note() {
		$order          = $this->order_placed_during_an_outage( false );
		$untaxed_before = count( $this->untaxed_notes( $order ) );
		$this->total_cart_without_an_answer( 503 );
		$lookups = $this->lookups;

		$payment = $this->pay_through_store_api_batch( array( $order ) )[0];

		$this->assertSame( 200, $payment['status'], 'Paid: ' . wp_json_encode( $payment ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once, for the order' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertCount( 1, $this->paid_without_answer_notes( $order ), 'The note: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertCount( $untaxed_before, $this->untaxed_notes( $order ), 'No checkout note for an order that was not placed' );
	}

	/**
	 * @testdox A payment sent in a Store API batch request for an order that waits for no lookup asks TaxJar nothing, and the order gets no checkout note and no mark from the shopper's cart (WOOTAX-528).
	 */
	public function test_batched_store_api_payment_leaves_an_unmarked_order_alone() {
		$order        = $this->admin_order();
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$this->total_cart_without_an_answer( 503 );
		$lookups = $this->lookups;

		$payment = $this->pay_through_store_api_batch( array( $order ) )[0];

		$this->assertSame( 200, $payment['status'], 'Paid: ' . wp_json_encode( $payment ) );
		$this->assertSame( $lookups, $this->lookups, 'TaxJar is not asked' );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No checkout note for an order that was not placed from the cart' );
	}

	/**
	 * @testdox Payments for two orders in one Store API batch request are each stopped for their own new total (WOOTAX-528).
	 */
	public function test_batched_store_api_payments_for_two_orders_are_each_stopped() {
		$first        = $this->order_placed_during_an_outage( false );
		$second       = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';

		$payments = $this->pay_through_store_api_batch( array( $first, $second ) );

		foreach ( array( $first, $second ) as $i => $order ) {
			$this->assertSame( 409, $payments[ $i ]['status'], "Payment $i: " . wp_json_encode( $payments[ $i ] ) );
			$order = wc_get_order( $order->get_id() );
			$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, "Order $i has its new total" );
			$this->assertTrue( $order->needs_payment(), "Order $i is not paid" );
		}
	}

	/**
	 * @testdox Two payments for the same order in one Store API batch request are both stopped for its new total: the customer has not seen it yet (WOOTAX-528).
	 *
	 * @dataProvider provide_new_totals
	 *
	 * @param bool $answered Whether TaxJar answers, or the saved rates change the total while it does not.
	 */
	public function test_batched_store_api_payments_for_the_same_order_are_both_stopped( $answered ) {
		$order = $this->order_placed_during_an_outage( false );
		if ( $answered ) {
			$this->taxjar = 'answer';
		} else {
			$this->save_colorado_rate();
		}
		$lookups = $this->lookups;

		$payments = $this->pay_through_store_api_batch( array( $order, $order ) );

		$this->assertSame( array( 409, 409 ), wp_list_pluck( $payments, 'status' ), wp_json_encode( $payments ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );

		// The next request pays, also in the same process: its sender got the answer to this one.
		$payment = $this->pay_through_store_api_batch( array( $order ) )[0];
		$this->assertSame( 200, $payment['status'], 'Paid: ' . wp_json_encode( $payment ) );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * Where an order's new total comes from.
	 *
	 * @return array[]
	 */
	public function provide_new_totals() {
		return array(
			'TaxJar answers'             => array( true ),
			'saved rates, no new answer' => array( false ),
		);
	}

	/**
	 * @testdox A payment through the Store API is still stopped for a new total when code sends other REST requests while it runs, also one that throws (WOOTAX-528).
	 *
	 * @dataProvider provide_batched_or_not
	 *
	 * @param bool $batched Whether the payment is sent in a batch request.
	 */
	public function test_store_api_payment_is_stopped_when_other_requests_run_inside_it( $batched ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$inner        = 0;
		$throw        = static function () {
			throw new RuntimeException( 'The inner request failed.' );
		};
		$send_inner   = static function () use ( &$inner, $throw ) {
			rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
			add_filter( 'rest_dispatch_request', $throw );
			try {
				rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
			} catch ( RuntimeException $e ) {
				++$inner;
			}
			remove_filter( 'rest_dispatch_request', $throw );
			rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		};
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $send_inner );

		$status = $batched ? $this->pay_through_store_api_batch( array( $order ) )[0]['status'] : $this->pay_through_store_api( $order )->get_status();

		remove_action( 'woocommerce_store_api_checkout_update_order_from_request', $send_inner );
		$this->assertSame( 1, $inner, 'The inner requests ran' );
		$this->assertSame( 409, $status, 'Stopped' );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * With and without a batch request.
	 *
	 * @return array[]
	 */
	public function provide_batched_or_not() {
		return array(
			'batched'     => array( true ),
			'not batched' => array( false ),
		);
	}

	/**
	 * @testdox A block checkout (POST /wc/store/v1/checkout) in the same Store API batch request as a payment for another order still notes and marks the order it places when TaxJar does not answer (WOOTAX-528).
	 */
	public function test_batched_block_checkout_after_an_order_payment_still_notes_and_marks_the_order() {
		$paid = $this->order_placed_during_an_outage( false );
		$this->fill_cart_at_checkout();
		$placed = array();
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			static function ( $order ) use ( &$placed ) {
				$placed[] = $order->get_id();
			}
		);
		$checkout = $this->store_api_payment_body( $paid );
		unset( $checkout['key'], $checkout['billing_email'] );

		$responses = $this->send_store_api_batch(
			array(
				array(
					'method' => 'POST',
					'path'   => '/wc/store/v1/checkout/' . $paid->get_id(),
					'body'   => $this->store_api_payment_body( $paid ),
				),
				array(
					'method' => 'POST',
					'path'   => '/wc/store/v1/checkout',
					'body'   => $checkout,
				),
			)
		);

		$this->assertSame( array( 200, 200 ), wp_list_pluck( $responses, 'status' ), wp_json_encode( $responses ) );
		$this->assertCount( 2, $placed );
		$this->assertCount( 1, $this->paid_without_answer_notes( wc_get_order( $paid->get_id() ) ), 'The payment is noted as one' );
		$order = wc_get_order( $placed[1] );
		$this->assertNotSame( $paid->get_id(), $order->get_id() );
		$this->assertCount( 1, $this->untaxed_notes( $order ), 'The checkout note: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertContains( $order->get_id(), $this->noticed_order_ids(), 'The admin notice lists the order' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked' );
		$this->assertSame( array(), $this->paid_without_answer_notes( $order ), 'Not noted as a payment for an order' );
	}

	/**
	 * The order's notes as plain text, newest first.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function plain_notes( WC_Order $order ) {
		return array_map(
			static function ( $note ) {
				return html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES, 'UTF-8' );
			},
			$this->notes( $order )
		);
	}

	/**
	 * Total the shopper's cart while TaxJar does not answer, as WooCommerce does when it
	 * loads the session at the start of a request whose session has no cart totals, or
	 * that merges a saved cart after login. The lookup can also be a failure remembered
	 * from the checkout moments ago.
	 *
	 * @param string|int $outage How TaxJar fails for the cart (see fake_taxjar()).
	 */
	private function total_cart_without_an_answer( $outage ) {
		$this->assertNotEmpty( WC()->cart->get_cart(), 'The cart holds the item' );
		$taxjar       = $this->taxjar;
		$failed       = count( $this->failed_carts );
		$this->taxjar = $outage;
		WC()->cart->calculate_totals();
		$this->taxjar = $taxjar;
		$this->assertCount( $failed + 1, $this->failed_carts, 'The cart lookup got no answer' );
	}

	/**
	 * @testdox A payment through the Store API's route asks TaxJar for the order even when the shopper's cart was totalled in the same request without an answer (WOOTAX-506): a new total stops the payment once.
	 */
	public function test_store_api_payment_asks_the_tax_service_after_a_failed_cart_lookup_in_the_same_request() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$this->total_cart_without_an_answer( 'timeout' );
		$lookups = $this->lookups;

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 409, $response->get_status(), 'Stopped: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wc_services_order_tax_updated', $response->get_data()['code'] );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once, for the order' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
	}

	/**
	 * @testdox A payment through the Store API's route asks TaxJar for the order with the full time limit even when the shopper's cart sent the same lookup earlier in the request and it timed out on the cart's shorter limit (WOOTAX-506).
	 */
	public function test_store_api_payment_asks_again_after_the_same_lookup_timed_out_for_the_cart_in_the_same_request() {
		$this->record_remembered_failures();
		$order = $this->order_placed_during_an_outage( false );
		// A minute later: the checkout's failure is no longer remembered, so the cart's lookup goes out.
		foreach ( array_keys( $this->remembered_failures ) as $transient ) {
			delete_transient( $transient );
		}
		$this->taxjar        = 'answer';
		$lookups             = $this->lookups;
		$this->seen_timeouts = array();
		$this->total_cart_without_an_answer( 'timeout' );
		$this->assertSame( $lookups + 1, $this->lookups, 'The cart lookup went out' );
		$this->assertSame( array( 10 ), $this->seen_timeouts, 'With the cart limit' );

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 409, $response->get_status(), 'Stopped: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wc_services_order_tax_updated', $response->get_data()['code'] );
		$this->assertSame( $lookups + 2, $this->lookups, 'TaxJar is asked again, for the order' );
		$this->assertSame( array( 10, 60 ), $this->seen_timeouts, 'The payment waits the full limit' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
	}

	/**
	 * @testdox A payment through the Store API's route after the shopper's cart was totalled in the same request without an answer, while TaxJar still does not answer, goes ahead with the note that says so, and no checkout note (WOOTAX-506).
	 */
	public function test_store_api_payment_after_a_failed_cart_lookup_while_the_tax_service_does_not_answer_goes_ahead_with_a_note() {
		$order          = $this->order_placed_during_an_outage( false );
		$untaxed_before = count( $this->untaxed_notes( $order ) );
		$this->total_cart_without_an_answer( 503 );
		$lookups = $this->lookups;

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once, for the order' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertCount( 1, $this->paid_without_answer_notes( $order ), 'The note: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertCount( $untaxed_before, $this->untaxed_notes( $order ), 'No checkout note for an order that was not placed' );
	}

	/**
	 * @testdox A block checkout on the Store API's own route (POST /wc/store/v1/checkout) with no answer still notes and marks the order it places: only the route that pays for an existing order is skipped (WOOTAX-506).
	 */
	public function test_block_checkout_route_without_an_answer_still_notes_and_marks_the_order() {
		$this->taxjar = 'timeout';
		$this->fill_cart_at_checkout();
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/checkout';

		$order = $this->store_api_order();

		$this->assert_untaxed_and_told( $order );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked' );
	}

	/**
	 * @testdox A payment through the Store API's route for an order that was not placed from the cart gets no checkout note and no mark when the shopper's cart was totalled in the same request without an answer (WOOTAX-506).
	 */
	public function test_store_api_payment_after_a_failed_cart_lookup_leaves_an_unmarked_order_alone() {
		$order        = $this->admin_order();
		$this->taxjar = 503;
		$this->fill_cart_at_checkout();
		$this->total_cart_without_an_answer( 503 );
		$lookups = $this->lookups;

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups, $this->lookups, 'TaxJar is not asked for an order that is not marked' );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'No checkout note for an order that was not placed from the cart' );
	}

	/**
	 * The notes that say the order's tax was recalculated, as plain text.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function recalculated_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				$this->plain_notes( $order ),
				static function ( $note ) {
					return 0 === strpos( $note, 'Tax recalculated from ' );
				}
			)
		);
	}

	/**
	 * The notes that say a payment went ahead while the tax service did not answer.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function paid_without_answer_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				$this->notes( $order ),
				static function ( $note ) {
					return 0 === strpos( $note, 'Tax not calculated: the sales tax service did not answer when the customer paid through the order\'s payment link' );
				}
			)
		);
	}

	/**
	 * @testdox A payment whose lookup gets no answer but whose total the saved rates change does not go ahead: the customer is asked to check the new total and pay again, and then pays it with the note (Abdalsalaam, Boulder $100 charged $106).
	 */
	public function test_payment_whose_failed_lookup_changes_the_total_is_stopped_once() {
		$order = $this->order_placed_during_an_outage( false );
		// Another checkout saved a rate for the address since the order was placed.
		$this->save_colorado_rate();
		$lookups = $this->lookups;

		$this->assertFalse( $this->submit_payment( $order ), 'The payment does not go ahead' );

		$this->assertSame( $lookups + 1, $this->lookups, 'TaxJar is asked once' );
		$this->assertSame( array( 'The tax on this order was updated. Check the new total, then pay again.' ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked: the tax service did not answer' );
		$this->assertSame( array(), $this->paid_without_answer_notes( $order ), 'No note that the payment went ahead' );

		wc_clear_notices();
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $this->submit_payment( $order ), 'The next payment goes ahead' );

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'At the total the customer was shown' );
		$this->assertCount( 1, $this->paid_without_answer_notes( $order ), 'The note says the payment went ahead without an answer' );
	}

	/**
	 * @testdox A payment through the Store API's route whose lookup gets no answer but whose total the saved rates change is stopped once, then goes through (Abdalsalaam, $400 charged $424).
	 */
	public function test_store_api_payment_whose_failed_lookup_changes_the_total_is_stopped_once() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();

		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 409, $response->get_status(), 'Stopped: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wc_services_order_tax_updated', $response->get_data()['code'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertTrue( $order->needs_payment(), 'Not paid' );

		$this->start_new_request();
		$response = $this->pay_through_store_api( $order );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertEqualsWithDelta( 106.0, (float) wc_get_order( $order->get_id() )->get_total(), 0.001 );
	}

	/**
	 * @testdox A payment whose lookup the tax service refuses for the address, but whose total the saved rates change, is stopped once with the note, and the next payment goes ahead without another request.
	 */
	public function test_payment_whose_refused_lookup_changes_the_total_is_stopped_once() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->taxjar = 'zip_not_in_state';
		$lookups      = $this->lookups;

		$this->assertFalse( $this->submit_payment( $order ), 'The payment does not go ahead' );

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 106.0, (float) $order->get_total(), 0.001, 'The new total is saved' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The tax service answered: the mark goes' );
		$this->assertStringContainsString( 'because the sales tax service did not accept the order\'s address', $this->notes( $order )[0] );

		wc_clear_notices();
		$this->start_new_request();
		$this->assertTrue( $this->submit_payment( wc_get_order( $order->get_id() ) ), 'The next payment goes ahead' );
		$this->assertSame( $lookups + 1, $this->lookups, 'Without another request' );
	}

	/**
	 * @testdox An order at $0 tax whose lookup got no answer gets a "Tax recalculated" note when a lookup gives it tax: on its payment page, at payment, and on an edit (Abdalsalaam).
	 *
	 * @dataProvider provide_how_a_marked_order_is_looked_up
	 *
	 * @param string $how How the order is looked up again.
	 */
	public function test_marked_order_at_no_tax_that_gets_tax_is_noted( $how ) {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';

		if ( 'pay page' === $how ) {
			$this->show_pay_page( $order );
		} elseif ( 'payment' === $how ) {
			$this->submit_payment( $order );
		} else {
			$this->rest_rename_customer( $order );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame(
			array( 'Tax recalculated from $0.00 to $6.00 with today\'s rates for Denver, CO, 80202, US.' ),
			$this->recalculated_notes( $order ),
			'Notes: ' . wp_json_encode( $this->plain_notes( $order ) )
		);
	}

	/**
	 * Ways an order whose lookup got no answer is looked up again.
	 *
	 * @return array
	 */
	public function provide_how_a_marked_order_is_looked_up() {
		return array(
			'pay page'  => array( 'pay page' ),
			'payment'   => array( 'payment' ),
			'REST edit' => array( 'REST edit' ),
		);
	}

	/**
	 * @testdox An order at $0 tax whose lookup got no answer gets the "Tax recalculated" note from $0 when a saved rate taxed it before the lookup gave it tax: on the Store API's route, and after a payment page view or a payment during the outage (Abdalsalaam, Boulder $400 charged $424).
	 *
	 * @dataProvider provide_how_a_saved_rate_taxes_a_marked_order_first
	 *
	 * @param string $first How a saved rate taxes the order before the answer.
	 * @param string $then  How the order is then looked up with an answer.
	 */
	public function test_marked_order_at_no_tax_taxed_from_a_saved_rate_first_is_noted_from_no_tax( $first, $then ) {
		$order = $this->order_placed_during_an_outage( false );
		// Another checkout saved a rate for the address since the order was placed.
		$this->save_colorado_rate();

		if ( 'pay page' === $first ) {
			$this->show_pay_page( $order );
		} elseif ( 'payment' === $first ) {
			$this->assertFalse( $this->submit_payment( $order ), 'The new total stops the payment' );
			wc_clear_notices();
		} elseif ( 'Store API' === $first ) {
			$this->assertSame( 409, $this->pay_through_store_api( $order )->get_status(), 'The new total stops the payment' );
		}
		if ( 'none' !== $first ) {
			$this->assertEqualsWithDelta( 6.0, (float) wc_get_order( $order->get_id() )->get_total_tax(), 0.001, 'Taxed from the saved rate' );
			$this->assertSame( (string) $order->get_id(), wc_get_order( $order->get_id() )->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
			$this->assertSame( array(), $this->recalculated_notes( wc_get_order( $order->get_id() ) ), 'No note yet' );
			delete_transient( 'failed_tj_tax_order_' . $order->get_id() );
			$this->start_new_request();
		}

		$this->taxjar = 'answer';
		$order        = wc_get_order( $order->get_id() );
		if ( 'pay page' === $then ) {
			$this->show_pay_page( $order );
		} elseif ( 'payment' === $then ) {
			$this->submit_payment( $order );
		} else {
			$this->pay_through_store_api( $order );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rates goes with the mark' );
		// The Store API's route sends the street too.
		$address = 'Store API' === $then ? '1 Test St, Denver, CO, 80202, US' : 'Denver, CO, 80202, US';
		$this->assertSame(
			array( 'Tax recalculated from $0.00 to $6.00 with today\'s rates for ' . $address . '.' ),
			$this->recalculated_notes( $order ),
			'Notes: ' . wp_json_encode( $this->plain_notes( $order ) )
		);
	}

	/**
	 * How a saved rate taxes an order whose lookup got no answer before a lookup is
	 * answered, and how that lookup is made.
	 *
	 * @return array
	 */
	public function provide_how_a_saved_rate_taxes_a_marked_order_first() {
		return array(
			'Store API route, the same request'           => array( 'none', 'Store API' ),
			'pay page during the outage, then pay page'   => array( 'pay page', 'pay page' ),
			'pay page during the outage, then payment'    => array( 'pay page', 'payment' ),
			'pay page during the outage, then Store API'  => array( 'pay page', 'Store API' ),
			'payment during the outage, then payment'     => array( 'payment', 'payment' ),
			'Store API during the outage, then Store API' => array( 'Store API', 'Store API' ),
		);
	}

	/**
	 * @testdox An order a saved rate taxed at checkout during the outage gets no "Tax recalculated" note when the answer gives it the same tax.
	 */
	public function test_marked_order_taxed_from_a_saved_rate_at_checkout_and_answered_the_same_is_not_noted() {
		$order        = $this->order_placed_during_an_outage( true );
		$this->taxjar = 'answer';

		$this->show_pay_page( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertSame( array(), $this->recalculated_notes( $order ) );
	}

	/**
	 * Set the quantity of the order's $100 line through the REST API.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $quantity New quantity.
	 * @return WC_Order The order read back.
	 */
	private function rest_set_quantity( WC_Order $order, $quantity ) {
		$amount = wc_format_decimal( 100 * $quantity, 2 );

		return $this->rest_update(
			$order,
			array(
				'line_items' => array(
					array(
						'id'       => current( $order->get_items() )->get_id(),
						'quantity' => $quantity,
						'subtotal' => $amount,
						'total'    => $amount,
					),
				),
			)
		);
	}

	/**
	 * @testdox A marked order whose saved-rate tax a later edit during the outage noted gets no "Tax recalculated" note when the answer gives it the noted tax (Cezary).
	 */
	public function test_answer_after_a_noted_edit_starts_from_the_noted_tax() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->show_pay_page( $order );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The page view taxed it from the saved rate' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );

		delete_transient( 'failed_tj_tax_order_' . $order->get_id() );
		$this->start_new_request();
		$order = $this->rest_set_quantity( $order, 2 );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, 'The recorded rate taxes the edit' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertStringContainsString( 'Tax updated from $6.00 to $12.00 because the order changed.', $this->plain_notes( $order )[0] );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The note told the tax' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$this->show_pay_page( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertSame( array(), $this->recalculated_notes( $order ), 'Notes: ' . wp_json_encode( $this->plain_notes( $order ) ) );
	}

	/**
	 * @testdox A marked order at $0 tax that a saved rate taxed on a REST edit during the outage, with only the "Tax could not be calculated" note, gets the "Tax recalculated" note from $0 when the answer gives it the same tax (Abdalsalaam).
	 */
	public function test_answer_after_an_unnoted_saved_rate_edit_starts_from_no_tax() {
		$order = $this->order_placed_during_an_outage( false );
		// Another checkout saved a rate for the address since the order was placed.
		$this->save_colorado_rate();

		// Only the billing phone changes, as in Abdalsalaam's test.
		$order = $this->rest_update( $order, array( 'billing' => array( 'phone' => '555-0100' ) ) );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The saved rate taxes it' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertStringStartsWith( 'Tax could not be calculated for this order', $this->plain_notes( $order )[0], 'The edit\'s note' );
		$this->assertStringNotContainsString( '$6.00', implode( ' ', $this->plain_notes( $order ) ), 'No note says the new tax' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = $this->rest_rename_customer( $order );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate goes with the mark' );
		$this->assertSame(
			array( 'Tax recalculated from $0.00 to $6.00 with today\'s rates for Denver, CO, 80202, US.' ),
			$this->recalculated_notes( $order ),
			'Notes: ' . wp_json_encode( $this->plain_notes( $order ) )
		);
	}

	/**
	 * @testdox A new REST order a saved rate taxed during the outage gets no "Tax recalculated" note when the answer gives it the same tax: it had no tax before.
	 */
	public function test_new_rest_order_taxed_from_a_saved_rate_is_not_noted_from_no_tax() {
		$this->save_colorado_rate();
		$this->taxjar = 503;
		$order        = $this->rest_create();
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The saved rate taxes it' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'Nothing kept for a new order' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = $this->rest_rename_customer( $order );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame( array(), $this->recalculated_notes( $order ), 'Notes: ' . wp_json_encode( $this->plain_notes( $order ) ) );
	}

	/**
	 * @testdox Recalculations of a marked order in one long-running process note each answer from the tax the order was last told to have, as separate requests do (Cezary).
	 */
	public function test_answers_in_one_process_start_from_the_tax_last_told() {
		$order        = $this->order_placed_during_an_outage( false );
		$this->taxjar = 'answer';
		$order        = $this->rest_rename_customer( $order );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );

		$this->taxjar = 503;
		$order        = $this->rest_set_quantity( $order, 2 );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, 'The recorded rates tax the edit' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked again' );
		$this->assertStringContainsString( 'Tax updated from $6.00 to $12.00 because the order changed.', $this->plain_notes( $order )[0] );

		// The service is back. The same process failed the two-item request, so the next edit
		// sends another one.
		$this->taxjar = 'answer';
		$order        = $this->rest_set_quantity( $order, 3 );

		$this->assertEqualsWithDelta( 18.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertSame(
			array(
				'Tax recalculated from $12.00 to $18.00 with today\'s rates for Denver, CO, 80202, US.',
				'Tax recalculated from $0.00 to $6.00 with today\'s rates for Denver, CO, 80202, US.',
			),
			$this->recalculated_notes( $order ),
			'The second answer starts from the noted $12: ' . wp_json_encode( $this->plain_notes( $order ) )
		);
	}

	/**
	 * @testdox A copy of another order's tax before the saved rates does not count: the order's answer with the same tax gets no "Tax recalculated" note (Cezary).
	 */
	public function test_copied_tax_before_saved_rates_does_not_count() {
		$order = $this->order_placed_during_an_outage( true );
		// As Subscriptions copies an order's meta to a renewal.
		$order->update_meta_data(
			'_wc_connect_taxjar_tax_before_saved_rates',
			array(
				'order_id' => $order->get_id() + 1,
				'tax'      => '0',
			)
		);
		$order->save();

		$this->taxjar = 'answer';
		$this->show_pay_page( wc_get_order( $order->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame( array(), $this->recalculated_notes( $order ), 'Notes: ' . wp_json_encode( $this->plain_notes( $order ) ) );
	}

	/**
	 * @testdox A lookup refused for the address takes the tax before the saved rates off with the mark, so a later mark does not start from it (Cezary).
	 */
	public function test_refused_lookup_takes_the_tax_before_saved_rates_off() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->show_pay_page( $order );
		$this->assertTrue( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );

		delete_transient( 'failed_tj_tax_order_' . $order->get_id() );
		$this->start_new_request();
		$this->taxjar = 'zip_not_in_state';
		$this->show_pay_page( wc_get_order( $order->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The tax service answered: the mark goes' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate goes with it' );
	}

	/**
	 * @testdox A marked order at $0 tax that a saved rate taxed during the outage, then paid by cheque during the outage with the note of its current tax, gets no "Tax recalculated" note when a later edit's answer gives it that tax (Cezary).
	 *
	 * @dataProvider provide_how_a_saved_rate_taxes_a_marked_order_before_its_payment
	 *
	 * @param string $first How a saved rate taxes the order before the payment.
	 */
	public function test_answer_after_a_payment_during_the_outage_starts_from_the_paid_tax( $first ) {
		$order = $this->order_placed_during_an_outage( false );
		// Another checkout saved a rate for the address since the order was placed.
		$this->save_colorado_rate();
		if ( 'pay page' === $first ) {
			$this->show_pay_page( $order );
		} else {
			$this->rest_update( $order, array( 'billing' => array( 'phone' => '555-0100' ) ) );
		}
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The saved rate taxes it' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );

		// The customer pays by cheque, still during the outage.
		delete_transient( 'failed_tj_tax_order_' . $order->get_id() );
		$this->start_new_request();
		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );
		$order = wc_get_order( $order->get_id() );
		$this->assertStringContainsString( 'the payment went ahead with the order\'s current tax of $6.00.', $this->plain_notes( $order )[0] );
		// A cheque leaves the order on hold with no payment date, so it is not locked.
		$order->update_status( 'on-hold' );
		$this->assertNull( $order->get_date_paid(), 'Not paid yet' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups + 1, $this->lookups, 'The order is not locked: the edit asks TaxJar' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertSame( array(), $this->recalculated_notes( $order ), 'Notes: ' . wp_json_encode( $this->plain_notes( $order ) ) );
	}

	/**
	 * How a saved rate taxes an order whose lookup got no answer, during the outage,
	 * before its customer pays.
	 *
	 * @return array
	 */
	public function provide_how_a_saved_rate_taxes_a_marked_order_before_its_payment() {
		return array(
			'pay page'  => array( 'pay page' ),
			'REST edit' => array( 'REST edit' ),
		);
	}

	/**
	 * @testdox A marked order that a saved rate taxed during the outage and that then got a refund is locked: its payment asks nothing and adds no note, the tax before the saved rate goes (the payment went ahead with the tax charged), and Recalculate keeps its tax and shows no mark (WOOTAX-413).
	 */
	public function test_payment_of_a_marked_order_with_a_refund_restarts_the_tax_before_saved_rates() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->show_pay_page( $order );
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );
		$this->refund_some_tax( $order );
		$notes = $this->notes( wc_get_order( $order->get_id() ) );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$this->assertTrue( $this->submit_payment( wc_get_order( $order->get_id() ) ), 'The payment goes ahead' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $notes, $this->notes( $order ), 'No note' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The payment went ahead with the tax charged' );

		$this->start_new_request();
		$order = $this->press_recalculate( $order );

		$this->assertSame( $lookups, $this->lookups, 'Locked: TaxJar is not asked' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );
	}

	/**
	 * @testdox A marked order with a refund that a saved rate taxed during the outage, paid by cheque during the outage, gets no "Tax recalculated" note when the refund is deleted and a later REST edit's answer gives it that tax (Cezary).
	 */
	public function test_answer_after_a_deleted_refund_starts_from_the_paid_tax() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->show_pay_page( $order );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The saved rate taxes it' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );
		$this->refund_some_tax( $order );

		// The customer pays by cheque, still during the outage. The order has a refund, so it is locked.
		$this->start_new_request();
		$this->assertTrue( $this->submit_payment( wc_get_order( $order->get_id() ) ), 'The payment goes ahead' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( array(), $this->tax_not_calculated_notes( $order ), 'Locked: no "Tax not calculated" note' );
		// A cheque leaves the order on hold with no payment date.
		$order->update_status( 'on-hold' );
		$this->assertNull( $order->get_date_paid(), 'Not paid yet' );

		// The merchant deletes the refund on the order screen, as WC_AJAX::delete_refund() does.
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds, 'One refund' );
		$refund_id = $refunds[0]->get_id();
		$refunds[0]->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( array(), $order->get_refunds(), 'The refund is gone' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'No refund and not paid: not locked, the edit asks TaxJar' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
		$this->assertSame( array(), $this->recalculated_notes( $order ), 'Notes: ' . wp_json_encode( $this->plain_notes( $order ) ) );
	}

	/**
	 * @testdox An untaxed line (a gift card) added during the outage to a marked order at $0 tax that a saved rate taxed keeps the tax before the saved rate: no note told the tax, so the answer is noted from $0 (Cezary).
	 */
	public function test_untaxed_line_added_during_the_outage_keeps_the_tax_before_saved_rates() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->show_pay_page( $order );
		$this->assertTrue( wc_get_order( $order->get_id() )->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'The tax before the saved rate is kept' );

		$gift_card = $this->create_product();
		$gift_card->set_tax_status( 'none' );
		$gift_card->save();
		$this->start_new_request();
		$order = $this->rest_update(
			wc_get_order( $order->get_id() ),
			array(
				'line_items' => array(
					array(
						'product_id' => $gift_card->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The gift card adds no tax' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'No note told the tax' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$order        = $this->rest_rename_customer( $order );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame(
			array( 'Tax recalculated from $0.00 to $6.00 with today\'s rates for Denver, CO, 80202, US.' ),
			$this->recalculated_notes( $order ),
			'Notes: ' . wp_json_encode( $this->plain_notes( $order ) )
		);
	}

	/**
	 * @testdox An edit whose lookup is refused for the address does not keep the tax before the saved rates: the tax service answered (Cezary).
	 */
	public function test_refused_edit_lookup_keeps_no_tax_before_saved_rates() {
		$order = $this->order_placed_during_an_outage( false );
		$this->save_colorado_rate();
		$this->taxjar = 'zip_not_in_state';

		$order = $this->rest_update( $order, array( 'billing' => array( 'phone' => '555-0100' ) ) );

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The saved rate taxes it' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The tax service answered: the mark goes' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_before_saved_rates' ), 'Nothing kept' );
	}

	/**
	 * @testdox An order's first tax from a lookup gets no "Tax recalculated" note: it had no tax to recalculate.
	 */
	public function test_first_tax_of_a_new_order_is_not_noted_as_recalculated() {
		$order = $this->rest_create();

		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertSame( array(), $this->recalculated_notes( $order ) );
	}

	/**
	 * Refund $1 of the tax of the order's first line, as a REST refund can on an unpaid order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function refund_some_tax( WC_Order $order ) {
		$items = $order->get_items();
		$taxes = $order->get_taxes();
		$this->assertNotEmpty( $taxes, 'The order has tax to refund' );

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 1.00,
				'line_items' => array(
					key( $items ) => array(
						'qty'          => 0,
						'refund_total' => 0,
						'refund_tax'   => array( reset( $taxes )->get_rate_id() => 1.00 ),
					),
				),
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'Refunded: ' . ( is_wp_error( $refund ) ? $refund->get_error_message() : '' ) );
	}

	/**
	 * The notes that start with "Tax not calculated", as plain text.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function tax_not_calculated_notes( WC_Order $order ) {
		return array_values(
			array_filter(
				$this->plain_notes( $order ),
				static function ( $note ) {
					return 0 === strpos( $note, 'Tax not calculated' );
				}
			)
		);
	}

	/**
	 * @testdox The payment page and Pay of an order whose lookup got no answer and which has a refund ask nothing and do not recalculate or save it; Pay goes ahead with no note, and the order screen shows no "Tax not calculated" mark: the order is locked (WOOTAX-413).
	 */
	public function test_order_with_a_refund_is_locked_before_payment() {
		$order = $this->order_placed_during_an_outage( true );
		$this->refund_some_tax( $order );
		$this->taxjar = 'answer';

		$this->start_new_request();
		$order   = wc_get_order( $order->get_id() );
		$tax     = (float) $order->get_total_tax();
		$notes   = $this->notes( $order );
		$lookups = $this->lookups;
		$saves   = $this->count_order_saves();

		$this->show_pay_page( $order );
		$this->start_new_request();
		$this->show_pay_page( wc_get_order( $order->get_id() ) );
		$this->start_new_request();
		$this->assertTrue( $this->submit_payment( wc_get_order( $order->get_id() ) ), 'The payment goes ahead' );

		$this->assertSame( $lookups, $this->lookups, 'No TaxJar request' );
		$this->assertCount( 0, $saves, 'The order is not saved, so no order.updated webhook' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( $tax, (float) $order->get_total_tax(), 0.001, 'The tax stays' );
		$this->assertSame( $notes, $this->notes( $order ), 'No note' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );
	}

	/**
	 * @testdox Recalculate on an order whose lookup got no answer and which has a refund asks nothing and keeps the tax it was charged: the order is locked (WOOTAX-413).
	 */
	public function test_recalculate_keeps_the_tax_of_an_order_with_a_refund() {
		$order = $this->order_placed_during_an_outage( true );
		$this->refund_some_tax( $order );
		$this->taxjar = 'answer';
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );

		$lookups = $this->lookups;
		$order   = $this->press_recalculate( $order );

		$this->assertSame( $lookups, $this->lookups, 'Recalculate asks nothing' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );
	}

	/**
	 * @testdox A payment through the Store API's route of an order whose lookup got no answer and which has a refund asks nothing, goes through, and adds no note (WOOTAX-413).
	 */
	public function test_store_api_payment_of_an_order_with_a_refund_goes_ahead_without_a_note() {
		$order = $this->order_placed_during_an_outage( true );
		$this->refund_some_tax( $order );
		$this->taxjar = 'answer';
		$this->start_new_request();
		$lookups = $this->lookups;

		$response = $this->pay_through_store_api( wc_get_order( $order->get_id() ) );

		$this->assertSame( 200, $response->get_status(), 'Paid: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $lookups, $this->lookups, 'No TaxJar request' );
		$this->assertSame( array(), $this->tax_not_calculated_notes( wc_get_order( $order->get_id() ) ), 'No "Tax not calculated" note' );
	}

	/**
	 * @testdox A REST edit of an order whose lookup got no answer and which has a refund asks nothing and shows no mark: the order is locked (WOOTAX-413).
	 */
	public function test_edit_of_a_marked_order_with_a_refund_asks_nothing_and_shows_no_mark() {
		$order = $this->order_placed_during_an_outage( true );
		$this->refund_some_tax( $order );
		$this->taxjar = 'answer';
		$this->start_new_request();
		$lookups = $this->lookups;

		$order = $this->rest_rename_customer( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups, $this->lookups, 'No TaxJar request' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark shown' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked, so it is looked up again if its refund is deleted' );
	}

	/**
	 * An order placed while TaxJar answered, in a later request: $100 at 6%, waiting for
	 * payment, not marked.
	 *
	 * @return WC_Order
	 */
	private function answered_order_waiting_for_payment() {
		$this->taxjar = 'answer';
		$this->fill_cart_at_checkout();
		$order = $this->checkout_order();
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'Checkout tax' );
		$this->assertTrue( $order->needs_payment(), 'The order waits for payment' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered: not marked' );

		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Change the quantity of the order's line to 2 ($200) through the REST API.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function rest_double_the_line( WC_Order $order ) {
		return $this->rest_update(
			$order,
			array(
				'line_items' => array(
					array(
						'id'       => key( $order->get_items() ),
						'quantity' => 2,
						'subtotal' => '200.00',
						'total'    => '200.00',
					),
				),
			)
		);
	}

	/**
	 * Delete the order's only refund, as WC_AJAX::delete_refund() does on the order screen.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function delete_the_only_refund( WC_Order $order ) {
		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds, 'One refund' );
		$refund_id = $refunds[0]->get_id();
		$refunds[0]->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( array(), $order->get_refunds(), 'The refund is gone' );

		return $order;
	}

	/**
	 * @testdox An unpaid order edited while a refund locked it keeps its tax and asks nothing; once its only refund is deleted, the order screen shows "Tax not calculated" with a tip that says why, and its payment page asks TaxJar once and shows the new tax (iyut on #3141).
	 */
	public function test_order_edited_while_a_refund_locked_it_is_looked_up_before_payment_once_the_refund_is_deleted() {
		$order = $this->answered_order_waiting_for_payment();
		$this->refund_some_tax( $order );

		$this->start_new_request();
		$lookups = $this->lookups;
		$order   = $this->rest_double_the_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups, $this->lookups, 'Locked by the refund: TaxJar is not asked' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertEqualsWithDelta( 206.0, (float) $order->get_total(), 0.001, '$200 with the tax it was charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'Locked: no mark shown' );

		$order = $this->delete_the_only_refund( $order );
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$shown = html_entity_decode( $this->order_totals_after_tax( $order ), ENT_QUOTES );
		$this->assertStringContainsString( 'Tax not calculated:', $shown );
		$this->assertStringContainsString( 'This order was changed while it had a refund, so it kept the tax it was charged', $shown );
		$this->assertStringNotContainsString( 'did not answer', $shown );

		$lookups = $this->lookups;
		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request before the customer pays' );
		$this->assertEqualsWithDelta( 12.0, (float) $order->get_total_tax(), 0.001, 'The page shows the tax for $200' );
		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( 212.0, (float) $order->get_total(), 0.001, 'Saved' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered: the mark goes' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_kept_for_refund' ), 'Answered: the reason goes' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'Answered: nothing shown' );
	}

	/**
	 * @testdox An unpaid order whose address is changed with the order screen's Update while a refund locks it keeps its tax and asks nothing, and is marked; once its only refund is deleted, the order screen shows "Tax not calculated" with the refund tip, and its payment page asks TaxJar once.
	 */
	public function test_address_saved_with_update_while_a_refund_locked_the_order_is_looked_up_once_the_refund_is_deleted() {
		$order = $this->answered_order_waiting_for_payment();
		$this->refund_some_tax( $order );

		$lookups = $this->lookups;
		$order   = $this->press_update( wc_get_order( $order->get_id() ), $this->order_screen_form( wc_get_order( $order->get_id() ) ), self::new_postcode_props() );

		$this->assertSame( '80203', $order->get_shipping_postcode(), 'The address was saved' );
		$this->assertSame( $lookups, $this->lookups, 'Locked by the refund: TaxJar is not asked' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Marked' );
		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_tax_kept_for_refund' ), 'Marked for the refund' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'Locked: no mark shown' );

		$order = $this->delete_the_only_refund( $order );
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$shown = html_entity_decode( $this->order_totals_after_tax( $order ), ENT_QUOTES );
		$this->assertStringContainsString( 'Tax not calculated:', $shown );
		$this->assertStringContainsString( 'This order was changed while it had a refund, so it kept the tax it was charged', $shown );

		$lookups = $this->lookups;
		$this->show_pay_page( $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request before the customer pays' );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered: the mark goes' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_kept_for_refund' ), 'Answered: the reason goes' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'Answered: nothing shown' );
	}

	/**
	 * @testdox An unpaid order edited while a refund locks it, with a change that its tax is not based on, is not marked: once its only refund is deleted, it shows no mark and its payment page asks nothing.
	 */
	public function test_order_edited_while_a_refund_locked_it_with_no_tax_change_is_not_marked() {
		$order = $this->answered_order_waiting_for_payment();
		$this->refund_some_tax( $order );

		$this->start_new_request();
		$lookups = $this->lookups;
		$order   = $this->rest_rename_customer( wc_get_order( $order->get_id() ) );

		$this->assertSame( $lookups, $this->lookups, 'Locked by the refund: TaxJar is not asked' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_kept_for_refund' ), 'Not marked for the refund' );

		$order = $this->delete_the_only_refund( $order );
		$this->start_new_request();
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark shown' );

		$this->show_pay_page( $order );

		$this->assertSame( $lookups, $this->lookups, 'Not marked: TaxJar is not asked before the customer pays' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
	}

	/**
	 * @testdox An order whose lookup got no answer, edited while a refund locks it, keeps only that mark: once its only refund is deleted, the "Tax not calculated" tip says the tax service did not answer.
	 */
	public function test_order_marked_in_an_outage_and_edited_while_refunded_keeps_the_outage_tip() {
		$order = $this->order_placed_during_an_outage( true );
		$this->refund_some_tax( $order );
		$this->taxjar = 'answer';

		$this->start_new_request();
		$order = $this->rest_double_the_line( wc_get_order( $order->get_id() ) );

		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_kept_for_refund' ), 'Not marked for the refund' );

		$order = $this->delete_the_only_refund( $order );
		$this->start_new_request();
		$shown = html_entity_decode( $this->order_totals_after_tax( wc_get_order( $order->get_id() ) ), ENT_QUOTES );
		$this->assertStringContainsString( self::tip_text(), $shown );
		$this->assertStringNotContainsString( 'changed while it had a refund', $shown );
	}

	/**
	 * @testdox When the lookup of an order unlocked by deleting its refund gets no answer, the "Tax not calculated" tip says the tax service did not answer.
	 */
	public function test_failed_lookup_after_a_deleted_refund_says_the_service_did_not_answer() {
		$order = $this->answered_order_waiting_for_payment();
		$this->refund_some_tax( $order );
		$this->start_new_request();
		$order = $this->rest_double_the_line( wc_get_order( $order->get_id() ) );
		$order = $this->delete_the_only_refund( $order );

		$this->start_new_request();
		$this->taxjar = 503;
		$order        = $this->rest_rename_customer( $order );

		$this->assertSame( (string) $order->get_id(), $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Still marked' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_kept_for_refund' ), 'The reason is now the outage' );
		$this->assertStringContainsString( self::tip_text(), html_entity_decode( $this->order_totals_after_tax( $order ), ENT_QUOTES ) );
	}

	/**
	 * @testdox A paid order edited while it has a refund is not marked: it stays locked when the refund is deleted, and is not looked up.
	 */
	public function test_paid_order_edited_while_it_has_a_refund_is_not_marked() {
		$order = $this->answered_order_waiting_for_payment();
		$order->payment_complete();
		$this->refund_some_tax( wc_get_order( $order->get_id() ) );

		$this->start_new_request();
		$lookups = $this->lookups;
		$order   = $this->rest_double_the_line( wc_get_order( $order->get_id() ) );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Not marked' );

		$order = $this->delete_the_only_refund( $order );
		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups, $this->lookups, 'Paid: locked, TaxJar is not asked' );
		$this->assertEqualsWithDelta( 6.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );
	}

	/**
	 * @testdox An order shipped before payment (on account, cash on delivery) is locked: it keeps its tax, is not looked up on its payment page, at payment or on an edit, and shows no mark (George's ask 2).
	 */
	public function test_order_shipped_before_payment_is_locked_and_not_looked_up() {
		$order = $this->order_placed_during_an_outage( false );
		$this->ship( $order );
		$order        = wc_get_order( $order->get_id() );
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$notes        = $this->notes( $order );

		$this->show_pay_page( $order );
		$this->assertTrue( $this->submit_payment( $order ), 'The payment goes ahead' );
		$order = $this->rest_rename_customer( $order );

		$this->assertSame( $lookups, $this->lookups, 'TaxJar is not asked' );
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The tax it was charged' );
		$this->assertSame( $notes, $this->notes( $order ), 'No note' );
		$this->assertSame( '', $this->order_totals_after_tax( $order ), 'No mark' );
	}

	// -------------------------------------------------------------------------
	// WooCommerce Subscriptions: a free trial, its subscription and its renewals
	// (George's ask 3 on WOOTAX-470, the AI review's secondary finding).
	// -------------------------------------------------------------------------

	/**
	 * Recurring cart key Subscriptions gives a monthly product.
	 */
	const RECURRING_CART_KEY = '2026_12_02_monthly';

	/**
	 * Add a hook, removed on tear down.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 */
	private function add_subscriptions_hook( $hook, $callback, $priority = 10, $args = 1 ) {
		add_filter( $hook, $callback, $priority, $args );
		$this->subscriptions_hooks[] = array( $hook, $callback, $priority );
	}

	/**
	 * Act as WooCommerce Subscriptions (8.5) does for a $100 monthly product with a free
	 * trial, and fill the cart with it at checkout.
	 *
	 * While a cart is totalled, the product costs $0 in the initial cart (the free trial)
	 * and $100 in the recurring cart; the price filter is taken off again on
	 * woocommerce_after_calculate_totals at priority 10. The recurring cart is a copy of
	 * the cart, totalled inside the cart's total on woocommerce_calculated_total, and a
	 * copy of it is kept for checkout. The initial cart goes to TaxJar at the first
	 * payment through the doubles: $0.
	 *
	 * @return WC_Cart The recurring cart Subscriptions keeps.
	 */
	private function fill_cart_with_a_free_trial() {
		require_once __DIR__ . '/class-wc-subscription-test-double.php';
		require_once __DIR__ . '/wcs-functions-test-double.php';
		require_once __DIR__ . '/class-wc-subscriptions-cart-test-double.php';
		require_once __DIR__ . '/class-wc-subscriptions-synchroniser-test-double.php';

		WC_Subscriptions_Synchroniser::$deferred_first_payment = true;
		WC_Subscriptions_Cart::$calculation_type               = 'none';

		$product        = $this->create_product();
		$pricing        = false;
		$recurring_cart = null;

		$this->add_subscriptions_hook(
			'woocommerce_before_calculate_totals',
			static function () use ( &$pricing ) {
				$pricing = true;
			}
		);
		$this->add_subscriptions_hook(
			'woocommerce_after_calculate_totals',
			static function () use ( &$pricing ) {
				$pricing = false;
			}
		);
		$this->add_subscriptions_hook(
			'woocommerce_product_get_price',
			static function ( $price, $priced ) use ( &$pricing, $product ) {
				return $pricing && 'none' === WC_Subscriptions_Cart::$calculation_type && $priced->get_id() === $product->get_id() ? '0' : $price;
			},
			100,
			2
		);
		$this->add_subscriptions_hook(
			'woocommerce_calculated_total',
			static function ( $total, $cart ) use ( &$recurring_cart ) {
				if ( WC()->cart !== $cart || 'none' !== WC_Subscriptions_Cart::$calculation_type ) {
					return $total;
				}
				WC_Subscriptions_Cart::$calculation_type = 'recurring_total';
				$cart_copy                               = clone $cart;
				$cart_copy->recurring_cart_key           = self::RECURRING_CART_KEY;
				$cart_copy->calculate_totals();
				$recurring_cart                          = clone $cart_copy;
				WC_Subscriptions_Cart::$calculation_type = 'none';

				return $total;
			},
			1000,
			2
		);

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_billing_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_shipping_location( 'US', 'CO', '80202', 'Denver' );
		WC()->customer->set_billing_address_1( '1 Test St' );
		WC()->customer->set_shipping_address_1( '1 Test St' );
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		WC()->cart->calculate_totals();
		$this->assertInstanceOf( WC_Cart::class, $recurring_cart, 'The recurring cart was totalled' );

		return $recurring_cart;
	}

	/**
	 * Create the subscription from its recurring cart, as Subscriptions' checkout does
	 * (WC_Subscriptions_Checkout::create_subscription()): the order's meta is copied to
	 * it first, then its lines and tax lines come from the recurring cart, and
	 * woocommerce_checkout_create_subscription fires before the save.
	 *
	 * @param WC_Order $order          The order placed.
	 * @param WC_Cart  $recurring_cart The recurring cart.
	 * @param bool     $untaxed        Whether to take the tax off its lines, as when no
	 *                                 saved rate applied to its recurring cart.
	 * @return WC_Order The subscription.
	 */
	private function create_subscription( WC_Order $order, WC_Cart $recurring_cart, $untaxed = false ) {
		$subscription = new WC_Subscription();
		$subscription->set_address( self::address(), 'billing' );
		$subscription->set_address( self::address(), 'shipping' );
		$subscription->save();

		foreach ( $order->get_meta_data() as $meta ) {
			$subscription->update_meta_data( $meta->key, $meta->value );
		}
		WC()->checkout()->create_order_line_items( $subscription, $recurring_cart );
		if ( $untaxed ) {
			foreach ( $subscription->get_items() as $item ) {
				$item->set_taxes( false );
			}
			$subscription->set_total( $recurring_cart->get_subtotal() );
		} else {
			WC()->checkout()->create_order_tax_lines( $subscription, $recurring_cart );
			$subscription->set_cart_tax( $recurring_cart->get_cart_contents_tax() );
			$subscription->set_shipping_tax( $recurring_cart->get_shipping_tax() );
			$subscription->set_total( $recurring_cart->get_total( 'edit' ) );
		}

		do_action( 'woocommerce_checkout_create_subscription', $subscription, array(), $order, $recurring_cart );
		$subscription->save();

		return $subscription;
	}

	/**
	 * Create a renewal order, as Subscriptions does (wcs_create_order_from_subscription()):
	 * the subscription's meta, lines and tax lines are copied with their tax, nothing is
	 * recalculated, and wcs_renewal_order_created filters the order.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @return WC_Order The renewal order, read back.
	 */
	private function create_renewal( WC_Order $subscription ) {
		$renewal = wc_create_order();
		$renewal->set_address( self::address(), 'billing' );
		$renewal->set_address( self::address(), 'shipping' );
		foreach ( $subscription->get_meta_data() as $meta ) {
			$renewal->update_meta_data( $meta->key, $meta->value );
		}
		foreach ( $subscription->get_items() as $item ) {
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
			$renewal->add_item( $copy );
		}
		foreach ( $subscription->get_taxes() as $tax ) {
			$copy = new WC_Order_Item_Tax();
			$copy->set_props(
				array(
					'rate_id'            => $tax->get_rate_id(),
					'rate_code'          => $tax->get_rate_code(),
					'label'              => $tax->get_label(),
					'compound'           => $tax->get_compound(),
					'tax_total'          => $tax->get_tax_total(),
					'shipping_tax_total' => $tax->get_shipping_tax_total(),
					'rate_percent'       => $tax->get_rate_percent(),
				)
			);
			$renewal->add_item( $copy );
		}
		$renewal->set_cart_tax( $subscription->get_cart_tax() );
		$renewal->set_total( $subscription->get_total() );
		$renewal->save();

		$renewal = apply_filters( 'wcs_renewal_order_created', $renewal, $subscription );
		$this->assertInstanceOf( WC_Order::class, $renewal );

		return wc_get_order( $renewal->get_id() );
	}

	/**
	 * @testdox A free-trial subscription of a taxable product whose recurring cart TaxJar answered: the trial order is $0, the subscription and its renewals are taxed.
	 */
	public function test_free_trial_subscription_renews_with_tax() {
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$order          = $this->checkout_order();
		$subscription   = $this->create_subscription( $order, $recurring_cart );

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The free trial order is $0' );
		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'The subscription is taxed at 6% of $100' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'No no tax record' );

		$this->start_new_request();
		$lookups = $this->lookups;
		$renewal = $this->create_renewal( $subscription );

		$this->assertEqualsWithDelta( 6.0, (float) $renewal->get_total_tax(), 0.001, 'The renewal is taxed' );
		$this->assertSame( $lookups, $this->lookups, 'A renewal copies the tax: no TaxJar request' );
	}

	/**
	 * @testdox A subscription whose recurring cart got no answer is taxed from the saved rates the trial order's answer left, is marked, and its next recalculation asks TaxJar.
	 *
	 * The recurring cart is totalled first, gets no answer, and is totalled again after
	 * the trial order's answer saved the Denver rates, so WooCommerce taxes it from them.
	 */
	public function test_subscription_whose_recurring_cart_got_no_answer_is_looked_up_again() {
		$this->taxjar   = 'timeout_priced';
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$order          = $this->checkout_order();
		$subscription   = wc_get_order( $this->create_subscription( $order, $recurring_cart )->get_id() );

		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The free trial order is $0' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'TaxJar answered for the trial order' );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'The saved rates' );
		$this->assertSame( (string) $subscription->get_id(), $subscription->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Its own mark' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$subscription->calculate_totals();
		$subscription->save();

		$this->assertSame( $lookups + 1, $this->lookups, 'A recalculation that changes nothing asks TaxJar' );
		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'Taxed from the answer' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'Answered' );
	}

	/**
	 * @testdox A subscription left with no tax because its recurring cart got no answer does not record "no tax charged" from the main cart's answer: it is marked, and its next recalculation asks TaxJar and taxes it.
	 */
	public function test_untaxed_subscription_does_not_take_the_main_cart_answer_as_its_record() {
		$this->taxjar   = 'timeout_priced';
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$order          = $this->checkout_order();
		$subscription   = wc_get_order( $this->create_subscription( $order, $recurring_cart, true )->get_id() );

		$this->assertSame( array(), $subscription->get_taxes(), 'No tax lines' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'TaxJar did not answer for the subscription' );
		$this->assertSame( (string) $subscription->get_id(), $subscription->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Its own mark' );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$subscription->calculate_totals();
		$subscription->save();

		$this->assertSame( $lookups + 1, $this->lookups, 'A recalculation that changes nothing asks TaxJar' );
		$this->assertEqualsWithDelta( 6.0, (float) wc_get_order( $subscription->get_id() )->get_total_tax(), 0.001, 'Taxed from the answer' );
	}

	/**
	 * @testdox A renewal of a subscription whose recurring cart got no answer asks TaxJar for the subscription and the renewal, instead of copying the $0 tax.
	 *
	 * The renewal's request is the subscription's again, so it is answered from the cache.
	 */
	public function test_renewal_of_a_subscription_whose_lookup_got_no_answer_is_looked_up() {
		$this->taxjar   = 'timeout_priced';
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$subscription   = $this->create_subscription( $this->checkout_order(), $recurring_cart );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		$renewal      = $this->create_renewal( wc_get_order( $subscription->get_id() ) );

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request for the subscription; the renewal\'s is answered from the cache' );
		$this->assertEqualsWithDelta( 6.0, (float) $renewal->get_total_tax(), 0.001, 'The renewal is taxed' );
		$this->assertFalse( $renewal->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The renewal was answered' );
		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'The subscription is taxed' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The subscription was answered' );

		$this->start_new_request();
		$lookups = $this->lookups;
		$renewal = $this->create_renewal( $subscription );

		$this->assertSame( $lookups, $this->lookups, 'The next renewal copies the tax: no TaxJar request' );
		$this->assertEqualsWithDelta( 6.0, (float) $renewal->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox A renewal created in an AJAX request, as the Action Scheduler's async runner creates it, asks TaxJar for the subscription and the renewal too.
	 */
	public function test_renewal_created_in_an_ajax_request_is_looked_up() {
		$this->taxjar   = 'timeout_priced';
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$subscription   = $this->create_subscription( $this->checkout_order(), $recurring_cart );

		$this->start_new_request();
		$this->taxjar = 'answer';
		$lookups      = $this->lookups;
		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			$renewal = $this->create_renewal( wc_get_order( $subscription->get_id() ) );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		$this->assertSame( $lookups + 1, $this->lookups, 'One TaxJar request for the subscription; the renewal\'s is answered from the cache' );
		$this->assertEqualsWithDelta( 6.0, (float) $renewal->get_total_tax(), 0.001, 'The renewal is taxed' );
		$this->assertFalse( $renewal->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The renewal was answered' );
		$subscription = wc_get_order( $subscription->get_id() );
		$this->assertEqualsWithDelta( 6.0, (float) $subscription->get_total_tax(), 0.001, 'The subscription is taxed' );
		$this->assertFalse( $subscription->meta_exists( '_wc_connect_taxjar_lookup_unanswered' ), 'The subscription was answered' );
	}

	/**
	 * @testdox A renewal while TaxJar still does not answer is taxed from the saved rates, and the renewal and the subscription stay marked.
	 *
	 * The trial order's answer saved the Denver rates, so WooCommerce taxes the renewal
	 * from them, as any order whose lookup gets no answer.
	 */
	public function test_renewal_while_the_tax_service_still_does_not_answer_stays_marked() {
		$this->taxjar   = 'timeout_priced';
		$recurring_cart = $this->fill_cart_with_a_free_trial();
		$subscription   = $this->create_subscription( $this->checkout_order(), $recurring_cart );

		$this->start_new_request();
		$this->taxjar = 503;
		$renewal      = $this->create_renewal( wc_get_order( $subscription->get_id() ) );

		$this->assertEqualsWithDelta( 6.0, (float) $renewal->get_total_tax(), 0.001, 'The saved rates' );
		$this->assertSame( (string) $renewal->get_id(), $renewal->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The renewal is marked' );
		$this->assertStringContainsString( 'Tax not calculated:', $this->order_totals_after_tax( $renewal ) );
		$this->assertSame( (string) $subscription->get_id(), wc_get_order( $subscription->get_id() )->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'The subscription stays marked' );
	}

	// -------------------------------------------------------------------------
	// Order screen edits that WooCommerce taxes from the rate table alone (WOOTAX-509).
	// The buttons run WooCommerce's own AJAX handlers. The rate is 8.81%.

	/**
	 * Press a button of the order screen, in its own request, through WooCommerce's handler.
	 *
	 * @param string   $action The AJAX action, without 'woocommerce_'.
	 * @param WC_Order $order  Order.
	 * @param array    $post   Optional: posted fields that differ from the order's Denver address.
	 * @param bool     $works  Optional: whether WooCommerce accepts the edit.
	 * @return WC_Order The order read back.
	 */
	private function press_button( $action, WC_Order $order, array $post = array(), $works = true ) {
		global $wp_current_filter;

		$this->start_new_request();

		$_POST = array_merge(
			array(
				'order_id' => $order->get_id(),
				'country'  => 'US',
				'state'    => 'CO',
				'postcode' => '80202',
				'city'     => 'Denver',
				'street'   => '1 Test St',
			),
			// The browser sends the lines with Recalculate, and with the others only while one is being edited.
			'calc_line_taxes' === $action ? array( 'items' => http_build_query( $this->order_screen_form( $order ) ) ) : array(),
			$post
		);

		$_REQUEST['security'] = wp_create_nonce( 'calc_line_taxes' === $action ? 'calc-totals' : 'order-item' );

		// Not an Exception: the handlers catch those.
		$end_request = static function () {
			return static function ( $message ) {
				throw new Error( '-1' === (string) $message ? 'WooCommerce refused the request.' : 'End of the AJAX request.' );
			};
		};
		$running     = $wp_current_filter;
		$buffers     = ob_get_level();
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $end_request );
		ob_start();
		try {
			do_action( 'wp_ajax_woocommerce_' . $action );
		} catch ( Error $error ) {
			$this->assertSame( 'End of the AJAX request.', $error->getMessage(), (string) $error );
		} finally {
			$response = '';
			while ( ob_get_level() > $buffers ) {
				$response .= ob_get_clean();
			}
			// The request ended inside the action, which WordPress still counts as running.
			$wp_current_filter = $running; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Ends the action.
			remove_filter( 'wp_die_ajax_handler', $end_request );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST = array();
			unset( $_REQUEST['security'] );
		}
		$this->assertSame( ! $works, is_int( strpos( $response, '"success":false' ) ), $response );
		$this->start_new_request();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Whether "Add product(s)" applies the order's coupons again and so calculates its tax,
	 * and a percent fee is a share of the lines before tax. Before WooCommerce 11.4, adding a
	 * product calculates nothing, and the share is taken of the total with tax.
	 *
	 * @return bool
	 */
	private static function adding_a_product_calculates() {
		return version_compare( WC_VERSION, '11.4', '>=' );
	}

	/**
	 * An unpaid order taxed at 8.81% by Recalculate. Then the tax service fails and, when
	 * asked, the store's saved rates are gone.
	 *
	 * @param array      $lines       One [ amount, tax class ] per line.
	 * @param string|int $outage      How the tax service fails next.
	 * @param bool       $saved_rates Whether the saved rates stay.
	 * @return WC_Order
	 */
	private function order_at_881( array $lines = array( array( 100, '' ) ), $outage = 500, $saved_rates = false ) {
		$this->city_rate    = 0.0481;
		$this->special_rate = 0.011;
		$this->taxjar       = 'answer';

		$order = wc_create_order();
		$order->set_address( self::address(), 'billing' );
		$order->set_address( self::address(), 'shipping' );
		foreach ( $lines as list( $price, $tax_class ) ) {
			$order->add_product( $this->create_priced_product( $price, $tax_class ), 1 );
		}
		$order->set_status( 'pending' );
		$order->calculate_totals( false );
		$order->save();

		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assertGreaterThan( 0.0, (float) $order->get_total_tax(), 'Taxed first.' );

		if ( ! $saved_rates ) {
			$this->reset_rate_table();
		}
		$this->forget_cached_answers();
		$this->taxjar = $outage;

		return $order;
	}

	/**
	 * A product with a price and a tax class.
	 *
	 * @param float  $price     Price.
	 * @param string $tax_class Tax class.
	 * @return WC_Product
	 */
	private function create_priced_product( $price, $tax_class = '' ) {
		if ( 'reduced-rate' === $tax_class && ! in_array( 'reduced-rate', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Reduced rate' );
		}
		$product = $this->create_product();
		$product->set_name( trim( "Product $price $tax_class" ) );
		$product->set_regular_price( (string) $price );
		$product->set_tax_class( $tax_class );
		$product->save();

		return $product;
	}

	/**
	 * The notes this plugin wrote about the order's tax, newest first, as plain text.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	private function tax_notes( WC_Order $order ) {
		$notes = array();
		foreach ( $this->notes( $order ) as $note ) {
			$note = html_entity_decode( wp_strip_all_tags( $note ), ENT_QUOTES );
			if ( preg_match( '/\btax\b/i', $note ) ) {
				$notes[] = $note;
			}
		}

		return $notes;
	}

	/**
	 * Assert an order's tax and total, on the order and on its lines, and that it is not
	 * reported as an order with no tax.
	 *
	 * @param float    $tax   Expected tax.
	 * @param float    $total Expected total.
	 * @param WC_Order $order Order.
	 */
	private function assert_tax_and_total( $tax, $total, WC_Order $order ) {
		$this->assertEqualsWithDelta( $tax, (float) $order->get_total_tax(), 0.001, 'Tax. Notes: ' . wp_json_encode( $this->notes( $order ) ) );
		$this->assertEqualsWithDelta( $total, (float) $order->get_total(), 0.001, 'Total' );

		$tax_lines = 0.0;
		foreach ( $order->get_taxes() as $tax_line ) {
			$tax_lines += (float) $tax_line->get_tax_total() + (float) $tax_line->get_shipping_tax_total();
		}
		$this->assertEqualsWithDelta( $tax, $tax_lines, 0.001, 'The tax lines add up to the tax' );
		$this->assertSame( array(), $this->untaxed_notes( $order ), 'Not noted untaxed' );
		$this->assertSame( array(), $this->noticed_order_ids(), 'The admin notice lists nothing' );
	}

	/**
	 * Assert whether an order is marked to be looked up again, and shows it.
	 *
	 * @param bool     $marked Whether it is marked.
	 * @param WC_Order $order  Order.
	 */
	private function assert_marked( $marked, WC_Order $order ) {
		$this->assertSame( $marked ? (string) $order->get_id() : '', $order->get_meta( '_wc_connect_taxjar_lookup_unanswered' ), 'Mark' );
		$this->assertSame( $marked ? 1 : 0, substr_count( $this->order_totals_after_tax( $order ), 'Tax not calculated:' ), 'Row on the order screen' );
	}

	/**
	 * Every refusal, in each order storage.
	 *
	 * @return array
	 */
	public function provide_refused_address_and_storage() {
		$cases = array();
		foreach ( $this->provide_refused_address() as $name => list( $refusal ) ) {
			foreach ( $this->provide_order_storage() as $storage => list( $hpos ) ) {
				$cases[ "$name, $storage" ] = array( $refusal, $hpos );
			}
		}

		return $cases;
	}

	/**
	 * @testdox Recalculate that the tax service refuses with a 400 or 404 keeps an unpaid order's tax, says so once, and is marked, as when the tax service does not answer.
	 *
	 * @dataProvider provide_refused_address_and_storage
	 *
	 * @param string $refusal How the tax service refuses.
	 * @param bool   $hpos    Whether orders are stored in the HPOS tables.
	 */
	public function test_refused_recalculate_keeps_an_unpaid_orders_tax( $refusal, $hpos ) {
		$this->use_order_storage( $hpos );
		$order   = $this->order_at_881( array( array( 100, '' ) ), $refusal );
		$lookups = $this->lookups;

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assertSame( $lookups + 1, $this->lookups, 'Asked' );
		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::kept_tax_note() ), $this->tax_notes( $order ) );

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assertCount( 1, $this->tax_notes( $order ), 'Noted once' );
	}

	/**
	 * @testdox A refused Recalculate after the quantity was changed and saved taxes the new amount at the order's recorded rates.
	 *
	 * @dataProvider provide_refused_address
	 *
	 * @param string $refusal How the tax service refuses.
	 */
	public function test_refused_recalculate_after_a_saved_quantity_uses_the_recorded_rates( $refusal ) {
		$order   = $this->order_at_881( array( array( 100, '' ) ), $refusal );
		$item_id = current( $order->get_items() )->get_id();
		$order   = $this->press_save(
			$order,
			$this->order_screen_form(
				$order,
				array(
					$item_id => array(
						'qty'   => 2,
						'total' => 200,
					),
				)
			)
		);

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 17.62, 217.62, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::failed_lookup_note() . ' ' . self::updated_note( '8.81', '17.62' ) ), $this->tax_notes( $order ) );
	}

	/**
	 * The note for tax the order's recorded rates moved.
	 *
	 * @param string $from Tax before.
	 * @param string $to   Tax after.
	 * @return string
	 */
	private static function updated_note( $from, $to ) {
		return "Tax updated from \$$from to \$$to because the order changed. The tax rates already saved on the order were used.";
	}

	/**
	 * @testdox A refused Recalculate after a product or shipping was added taxes it at the order's recorded rates.
	 */
	public function test_refused_recalculate_after_a_line_was_added_uses_the_recorded_rates() {
		$order = $this->order_at_881( array( array( 100, '' ) ), 'not_found' );
		$this->press_add_items( $order, $this->create_priced_product( 50 ) );

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 13.22, 163.22, $order );
		$this->assert_marked( true, $order );
		$this->assertCount( 1, $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A refused Recalculate after shipping was added taxes it at the order's recorded rates.
	 */
	public function test_refused_recalculate_after_shipping_was_added_uses_the_recorded_rates() {
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_name( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '20' );
		$order = $this->order_at_881( array( array( 100, '' ) ), 'answer' );
		$order->add_item( $shipping );
		$order->save();
		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assertEqualsWithDelta( 10.57, (float) $order->get_total_tax(), 0.001, 'Taxed with $20 shipping.' );
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 'not_found';
		$shipping     = current( $order->get_shipping_methods() );
		$shipping_id  = $shipping->get_id();
		$form         = array_merge(
			$this->order_screen_form( $order ),
			array(
				'shipping_method_id'    => array( $shipping_id ),
				'shipping_method'       => array( $shipping_id => 'flat_rate' ),
				'shipping_method_title' => array( $shipping_id => 'Flat rate' ),
				'shipping_cost'         => array( $shipping_id => '10' ),
				'shipping_taxes'        => array( $shipping_id => $shipping->get_taxes()['total'] ),
			)
		);
		$order        = $this->press_save( $order, $form );

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 9.69, 119.69, $order );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox A refused Recalculate for a new address keeps the tax with the note about the new address, as with no answer.
	 */
	public function test_refused_recalculate_for_a_new_address_keeps_the_tax() {
		$order = $this->order_at_881( array( array( 100, '' ) ), 'zip_not_in_state' );

		$order = $this->press_button( 'calc_line_taxes', $order, array( 'postcode' => '90210' ) );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
		$this->assertStringStartsWith( 'Tax could not be updated for the new address, because the tax service did not answer or did not accept the address.', $this->tax_notes( $order )[0] );
	}

	/**
	 * @testdox A refused Recalculate leaves the mark of an earlier outage, and an answer after it lets the next refusal be noted again.
	 */
	public function test_refused_recalculate_leaves_the_mark_of_an_earlier_outage() {
		$order = $this->press_button( 'calc_line_taxes', $this->order_at_881() );
		$this->assert_marked( true, $order );

		$this->taxjar = 'not_found';
		$order        = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::kept_tax_note() ), $this->tax_notes( $order ), 'The same note is not added again.' );

		$this->taxjar = 'answer';
		$this->forget_cached_answers();
		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = 'not_found';
		$order        = $this->press_button( 'calc_line_taxes', $order );

		$this->assertCount( 2, array_keys( $this->tax_notes( $order ), self::kept_tax_note(), true ), 'Noted again after an answer.' );
	}

	/**
	 * @testdox A refused Recalculate the store's saved rates cover changes nothing it did not change before: no note, and an earlier mark stays.
	 */
	public function test_refused_recalculate_with_saved_rates_is_quiet() {
		$order = $this->press_button( 'calc_line_taxes', $this->order_at_881( array( array( 100, '' ) ), 500, true ) );
		$this->assert_marked( true, $order );
		$notes = $this->notes( $order );

		$this->taxjar = 'not_found';
		$order        = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( $notes, $this->notes( $order ) );
	}

	/**
	 * @testdox A refused Recalculate of an order that never had tax, or that is VAT exempt, stays at $0 with no note and no mark.
	 */
	public function test_refused_recalculate_of_an_untaxed_or_exempt_order_says_nothing() {
		$exempt = $this->order_at_881( array( array( 100, '' ) ), 'not_found' );
		$exempt->update_meta_data( 'is_vat_exempt', 'yes' );
		$exempt->save();

		foreach ( array( $this->admin_order(), $exempt ) as $order ) {
			$order = $this->press_button( 'calc_line_taxes', $order );

			$this->assert_tax_and_total( 0.0, 100.0, $order );
			$this->assert_marked( false, $order );
			$this->assertSame( array(), $this->tax_notes( $order ) );
		}
	}

	/**
	 * @testdox Recalculate that our own checks stop, or for a state the store has no nexus in, is not a refusal: WooCommerce's result stands.
	 */
	public function test_recalculate_that_sends_nothing_is_not_a_refusal() {
		$cases = array(
			'no ZIP code'      => array( 'postcode' => '' ),
			'no nexus'         => array(
				'state'    => 'NY',
				'postcode' => '10001',
				'city'     => 'New York',
			),
			'malformed ZIP'    => array( 'postcode' => '8020A' ),
			'no store country' => array(),
		);
		foreach ( $cases as $name => $address ) {
			update_option( 'woocommerce_default_country', 'US:CO' );
			$order = $this->order_at_881( array( array( 100, '' ) ), 'not_found' );
			if ( 'no store country' === $name ) {
				update_option( 'woocommerce_default_country', '' );
			}
			$lookups = $this->lookups;

			$order = $this->press_button( 'calc_line_taxes', $order, $address );

			$this->assertSame( $lookups, $this->lookups, "$name: nothing sent" );
			$this->assert_tax_and_total( 0.0, 100.0, $order );
			$this->assert_marked( false, $order );
			$this->assertSame( array(), $this->tax_notes( $order ), $name );
		}
	}

	/**
	 * Each order storage, with the tax service down, refusing and up.
	 *
	 * @return array
	 */
	public function provide_order_storage_and_service() {
		$cases = array();
		foreach ( $this->provide_order_storage() as $storage => list( $hpos ) ) {
			foreach ( array( 500, 'not_found', 'answer' ) as $service ) {
				$cases[ "$storage, $service" ] = array( $hpos, $service );
			}
		}

		return $cases;
	}

	/**
	 * Assert an order screen edit with no saved rates kept the order's tax: one note says
	 * what the recorded rates made it, and the order is marked to be looked up again.
	 *
	 * @param float    $before Tax before the edit.
	 * @param float    $tax    Expected tax.
	 * @param float    $total  Expected total.
	 * @param WC_Order $order  Order.
	 */
	private function assert_edit_kept_tax( $before, $tax, $total, WC_Order $order ) {
		$this->assert_tax_and_total( $tax, $total, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::updated_note( number_format( $before, 2 ), number_format( $tax, 2 ) ) ), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Deleting a line takes off that line's tax only, asks nothing, and marks the order; Recalculate then gets the tax and takes the mark off.
	 *
	 * @dataProvider provide_order_storage_and_service
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $service What the tax service would do.
	 */
	public function test_deleting_a_line_without_saved_rates_keeps_the_other_lines_tax( $hpos, $service ) {
		$this->use_order_storage( $hpos );
		$order   = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), $service );
		$lookups = $this->lookups;

		$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );

		$this->assertCount( 1, $order->get_items() );
		$this->assertSame( $lookups, $this->lookups, 'Nothing asked' );
		$this->assert_edit_kept_tax( 13.22, 8.81, 108.81, $order );
		$this->assertStringContainsString( self::tip_text(), html_entity_decode( $this->order_totals_after_tax( $order ), ENT_QUOTES ) );

		$this->taxjar = 'answer';
		$this->forget_cached_answers();
		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( false, $order );
	}

	/**
	 * @testdox A fee gets the rates the order's lines of its class were taxed at, and the lines keep their tax.
	 *
	 * @dataProvider provide_order_storage_and_service
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $service What the tax service would do.
	 */
	public function test_adding_a_fee_without_saved_rates_keeps_the_orders_tax( $hpos, $service ) {
		$this->use_order_storage( $hpos );
		$cases = array(
			'20'  => array( 10.57, 130.57 ),
			'10'  => array( 9.69, 119.69 ),
			'-20' => array( 7.05, 87.05 ),
			'10%' => self::adding_a_product_calculates() ? array( 9.69, 119.69 ) : array( 9.77, 120.65 ),
		);
		foreach ( $cases as $amount => list( $tax, $total ) ) {
			$order   = $this->order_at_881( array( array( 100, '' ) ), $service );
			$lookups = $this->lookups;

			$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => (string) $amount ) );

			$this->assertSame( $lookups, $this->lookups, 'Nothing asked' );
			$this->assert_edit_kept_tax( 8.81, $tax, $total, $order );
		}
	}

	/**
	 * A coupon for $10 off the order.
	 */
	private function create_ten_dollar_coupon() {
		WC_Helper_Coupon::create_coupon(
			'ten-off',
			array(
				'discount_type' => 'fixed_cart',
				'coupon_amount' => '10',
			)
		);
	}

	/**
	 * @testdox Applying a coupon, adding a product to the order with it, and removing it each keep the tax with one note, although WooCommerce calculates twice.
	 *
	 * @dataProvider provide_order_storage_and_service
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $service What the tax service would do.
	 */
	public function test_coupon_edits_without_saved_rates_keep_the_orders_tax( $hpos, $service ) {
		$this->use_order_storage( $hpos );
		$this->create_ten_dollar_coupon();
		$order   = $this->order_at_881( array( array( 100, '' ) ), $service );
		$lookups = $this->lookups;

		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );
		$this->assert_edit_kept_tax( 8.81, 7.93, 97.93, $order );

		$order = $this->press_button(
			'add_order_item',
			$order,
			array(
				'data' => array(
					array(
						'id'  => $this->create_priced_product( 50 )->get_id(),
						'qty' => 1,
					),
				),
			)
		);
		$notes = 1;
		$tax   = '7.93';
		if ( self::adding_a_product_calculates() ) {
			$this->assert_tax_and_total( 12.35, 152.35, $order );
			$this->assertContains( self::updated_note( '7.93', '12.35' ), $this->tax_notes( $order ) );
			++$notes;
			$tax = '12.35';
		}
		$this->assertCount( $notes, $this->tax_notes( $order ), 'One note for each edit' );

		$order = $this->press_button( 'remove_order_coupon', $order, array( 'coupon' => 'ten-off' ) );
		$this->assert_tax_and_total( 13.22, 163.22, $order );
		$this->assertContains( self::updated_note( $tax, '13.22' ), $this->tax_notes( $order ) );
		$this->assertCount( $notes + 1, $this->tax_notes( $order ), 'One note for each edit' );
		$this->assert_marked( true, $order );
		$this->assertSame( $lookups, $this->lookups, 'Nothing asked' );
	}

	/**
	 * @testdox Removing the only coupon brings the tax back to what it was without it.
	 */
	public function test_removing_a_coupon_without_saved_rates_taxes_the_full_price() {
		$this->create_ten_dollar_coupon();
		$order = $this->press_button( 'add_coupon_discount', $this->order_at_881(), array( 'coupon' => 'ten-off' ) );

		$order = $this->press_button( 'remove_order_coupon', $order, array( 'coupon' => 'ten-off' ) );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
		$this->assertCount( 2, $this->tax_notes( $order ) );
	}

	/**
	 * The order's form with its first line set to quantity 2.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function two_of_the_first_line( WC_Order $order ) {
		$edit = array(
			'qty'   => 2,
			'total' => 200,
		);

		return $this->order_screen_form( $order, array( array_key_first( $order->get_items() ) => $edit ) );
	}

	/**
	 * @testdox A quantity saved earlier and then a coupon: WooCommerce calculates the tax before and after the coupon, and a note says what each made it.
	 */
	public function test_coupon_after_a_saved_quantity_without_saved_rates_notes_both_changes() {
		$this->create_ten_dollar_coupon();
		$order = $this->order_at_881();
		$order = $this->press_save( $order, $this->two_of_the_first_line( $order ) );

		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );

		$this->assert_tax_and_total( 16.74, 206.74, $order );
		$this->assert_marked( true, $order );
		$this->assertEqualsCanonicalizing( array( self::updated_note( '8.81', '17.62' ), self::updated_note( '17.62', '16.74' ) ), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Deleting a line taxes a quantity saved before it at the recorded rates.
	 */
	public function test_deleting_a_line_after_a_saved_quantity_taxes_the_new_quantity() {
		$order = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ) );
		$order = $this->press_save( $order, $this->two_of_the_first_line( $order ) );

		$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );

		$this->assert_edit_kept_tax( 13.22, 17.62, 217.62, $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The edit is taxed: nothing is left to remember.' );
	}

	/**
	 * @testdox Deleting a line, or adding one to an order with a coupon, while a quantity is still being edited asks the tax service: with no answer or a refusal the tax is kept and the order marked.
	 */
	public function test_order_screen_edit_with_unsaved_quantity_keeps_the_tax_after_a_failed_lookup() {
		$this->create_ten_dollar_coupon();
		foreach ( array( 500, 'not_found' ) as $service ) {
			$order   = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), $service );
			$lookups = $this->lookups;
			$order   = $this->press_button(
				'remove_order_item',
				$order,
				array(
					'order_item_ids' => array( array_key_last( $order->get_items() ) ),
					'items'          => http_build_query( $this->two_of_the_first_line( $order ) ),
				)
			);

			$this->assertSame( $lookups + 1, $this->lookups, 'Asked once' );
			$this->assert_tax_and_total( 17.62, 217.62, $order );
			$this->assert_marked( true, $order );
			$this->assertSame( array( self::failed_lookup_note() . ' ' . self::updated_note( '13.22', '17.62' ) ), $this->tax_notes( $order ) );

			if ( ! self::adding_a_product_calculates() ) {
				continue;
			}
			$order = $this->press_button( 'add_coupon_discount', $this->order_at_881( array( array( 100, '' ) ), $service ), array( 'coupon' => 'ten-off' ) );
			$form  = $this->two_of_the_first_line( $order );
			$order = $this->press_button(
				'add_order_item',
				$order,
				array(
					'items' => http_build_query( $form ),
					'data'  => array(
						array(
							'id'  => $this->create_priced_product( 50 )->get_id(),
							'qty' => 1,
						),
					),
				)
			);

			$this->assert_tax_and_total( 21.14, 261.14, $order );
			$this->assertContains( self::failed_lookup_note() . ' ' . self::updated_note( '7.93', '21.14' ), $this->tax_notes( $order ) );
			$this->assert_marked( true, $order );
		}
	}

	/**
	 * @testdox Deleting a line while a quantity is still being edited, when the tax service answers with no tax, takes the order's tax off, with no note and no mark.
	 */
	public function test_order_screen_edit_with_unsaved_quantity_takes_an_answer_of_no_tax() {
		$order   = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), 'no_tax' );
		$lookups = $this->lookups;

		$this->special_rate = 0;

		$order = $this->press_button(
			'remove_order_item',
			$order,
			array(
				'order_item_ids' => array( array_key_last( $order->get_items() ) ),
				'items'          => http_build_query( $this->two_of_the_first_line( $order ) ),
			)
		);

		$this->assertSame( $lookups + 1, $this->lookups, 'Asked once' );
		$this->assert_tax_and_total( 0, 200, $order );
		$this->assert_marked( false, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * The order screen edits that calculate the order's tax, on an order with a $100 and a $50 line and a coupon.
	 *
	 * @param WC_Order $order Order.
	 * @return array[] Posted fields, keyed by action.
	 */
	private function order_screen_edits( WC_Order $order ) {
		$edits = array(
			'add_order_fee'       => array( 'amount' => '20' ),
			'add_order_item'      => array(
				'data' => array(
					array(
						'id'  => $this->create_priced_product( 50 )->get_id(),
						'qty' => 1,
					),
				),
			),
			'remove_order_item'   => array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ),
			'remove_order_coupon' => array( 'coupon' => 'ten-off' ),
			'add_coupon_discount' => array( 'coupon' => 'five-off' ),
		);
		if ( ! self::adding_a_product_calculates() ) {
			unset( $edits['add_order_item'] );
		}

		return $edits;
	}

	/**
	 * An order with a $100 and a $50 line and a $10 coupon, taxed at 8.81% ($12.35).
	 *
	 * @param bool $saved_rates Whether the saved rates stay.
	 * @return WC_Order
	 */
	private function couponed_order( $saved_rates = false ) {
		if ( ! wc_get_coupon_id_by_code( 'ten-off' ) ) {
			$this->create_ten_dollar_coupon();
			WC_Helper_Coupon::create_coupon(
				'five-off',
				array(
					'discount_type' => 'fixed_cart',
					'coupon_amount' => '5',
				)
			);
		}
		$order = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), 500, true );
		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );
		$this->assert_tax_and_total( 12.35, 152.35, $order );
		$this->assert_marked( false, $order );
		if ( ! $saved_rates ) {
			$this->reset_rate_table();
		}

		return $order;
	}

	/**
	 * @testdox Order screen edits the store's saved rates cover are taxed from them, as before: no note, no mark, nothing asked, nothing written on the order.
	 */
	public function test_order_screen_edits_with_saved_rates_are_quiet() {
		$expected = array(
			'add_order_fee'       => array( 14.11, 174.11 ),
			'add_order_item'      => array( 16.71, 206.71 ),
			'remove_order_item'   => array( 8.38, 103.38 ),
			'remove_order_coupon' => array( 13.22, 163.22 ),
			'add_coupon_discount' => array( 11.89, 146.89 ),
		);
		foreach ( $expected as $action => list( $tax, $total ) ) {
			if ( 'add_order_item' === $action && ! self::adding_a_product_calculates() ) {
				continue;
			}
			$order   = $this->couponed_order( true );
			$meta    = wp_list_pluck( $order->get_meta_data(), 'key' );
			$lookups = $this->lookups;

			$order = $this->press_button( $action, $order, $this->order_screen_edits( $order )[ $action ] );

			$this->assertSame( $lookups, $this->lookups, $action );
			$this->assert_tax_and_total( $tax, $total, $order );
			$this->assert_marked( false, $order );
			$this->assertSame( array(), $this->tax_notes( $order ), $action );
			$added = array_diff( wp_list_pluck( $order->get_meta_data(), 'key' ), $meta );
			$this->assertSame( array(), array_values( array_diff( $added, array( '_wc_connect_taxjar_tax_base_edits' ) ) ), "$action: no new meta" );
		}
	}

	/**
	 * @testdox Order screen edits of a paid, VAT exempt or never taxed order with no saved rates do what they did before: no mark, and no note that the recorded rates were used.
	 */
	public function test_order_screen_edits_of_orders_with_no_tax_to_keep_are_as_before() {
		foreach ( array( 'paid', 'exempt', 'never taxed' ) as $kind ) {
			foreach ( array_keys( $this->order_screen_edits( $this->couponed_order() ) ) as $action ) {
				$order = $this->couponed_order();
				if ( 'paid' === $kind ) {
					$order->set_date_paid( time() );
				} elseif ( 'exempt' === $kind ) {
					$order->update_meta_data( 'is_vat_exempt', 'yes' );
				} else {
					$order->remove_order_items( 'tax' );
					foreach ( $order->get_items() as $item ) {
						$item->set_taxes( false );
					}
					$order->set_cart_tax( 0 );
				}
				$order->save();

				$order = $this->press_button( $action, $order, $this->order_screen_edits( $order )[ $action ] );

				$this->assertEqualsWithDelta( 'paid' === $kind ? 12.35 : 0.0, (float) $order->get_total_tax(), 0.001, "$kind, $action" );
				$this->assert_marked( false, $order );
				$this->assertStringNotContainsString( 'were used', implode( ' ', $this->tax_notes( $order ) ), "$kind, $action" );
				$this->assertSame( array(), $this->untaxed_notes( $order ) );
			}
		}
	}

	/**
	 * @testdox Only the order named in the request, and only WooCommerce's five actions, keep tax: another AJAX request, or another order calculated in the same one, is taxed as before.
	 */
	public function test_other_ajax_calculations_do_not_keep_tax() {
		$calculate = static function ( $order_id ) {
			$order = wc_get_order( $order_id );
			$order->calculate_taxes();
			$order->calculate_totals( false );
		};
		$order     = $this->order_at_881();
		$other     = $this->order_at_881();
		$third     = static function () use ( $calculate, $order ) {
			$calculate( $order->get_id() );
			wp_die();
		};
		$nested    = static function () use ( $calculate, $other ) {
			$calculate( $other->get_id() );
		};

		add_action( 'wp_ajax_woocommerce_some_other_action', $third );
		$order = $this->press_button( 'some_other_action', $order );
		remove_action( 'wp_ajax_woocommerce_some_other_action', $third );
		$this->assert_tax_and_total( 0.0, 100.0, $order );
		$this->assert_marked( false, $order );

		$order = $this->order_at_881();
		add_action( 'wp_ajax_woocommerce_add_order_fee', $nested, 1 );
		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		remove_action( 'wp_ajax_woocommerce_add_order_fee', $nested, 1 );
		$this->assert_tax_and_total( 10.57, 130.57, $order );
		$other = wc_get_order( $other->get_id() );
		$this->assert_tax_and_total( 0.0, 100.0, $other );
		$this->assert_marked( false, $other );
	}

	/**
	 * @testdox An order screen edit of an order that is now taxed at another address does not keep the old address's tax: typed in the form, saved with Update, or a pickup line that was deleted.
	 */
	public function test_order_screen_edits_at_a_new_address_do_not_keep_the_old_tax() {
		$fee   = array( 'amount' => '20' );
		$typed = $this->press_button( 'add_order_fee', $this->order_at_881(), $fee + array( 'postcode' => '80203' ) );

		$saved = $this->order_at_881();
		$saved = $this->press_update( $saved, $this->order_screen_form( $saved ), self::new_postcode_props() );
		$saved = $this->press_button( 'add_order_fee', $saved, $fee + array( 'postcode' => '80203' ) );

		foreach ( array( $typed, $saved ) as $order ) {
			$this->assert_tax_and_total( 0.0, 120.0, $order );
			$this->assert_marked( false, $order );
			$this->assertSame( array(), $this->tax_notes( $order ) );
		}

		update_option( 'woocommerce_store_postcode', '80203' );
		$pickup = $this->order_at_881( array( array( 100, '' ) ), 'answer' );
		$line   = new WC_Order_Item_Shipping();
		$line->set_method_id( 'local_pickup' );
		$line->set_total( '0' );
		$pickup->add_item( $line );
		$pickup->save();
		$pickup = $this->press_button( 'calc_line_taxes', $pickup );
		$this->assert_tax_and_total( 8.81, 108.81, $pickup );
		$this->reset_rate_table();

		$pickup = $this->press_button( 'remove_order_item', $pickup, array( 'order_item_ids' => array( array_key_first( $pickup->get_shipping_methods() ) ) ) );

		$this->assert_tax_and_total( 0.0, 100.0, $pickup );
		$this->assert_marked( false, $pickup );
	}

	/**
	 * @testdox Every order screen edit with a ZIP code that is typed and not saved ends as WooCommerce taxes it, with no note and no mark, whether or not that ZIP code has saved rates.
	 */
	public function test_order_screen_edits_with_a_typed_zip_code_are_left_to_woocommerce() {
		// With the typed ZIP code's saved 10%. WooCommerce ends a new coupon at the saved address.
		$expected = array(
			'add_order_fee'       => array( 16.0, 160.0 ),
			'add_order_item'      => array( 19.01, 190.0 ),
			'remove_order_item'   => array( 9.5, 95.0 ),
			'remove_order_coupon' => array( 15.0, 150.0 ),
			'add_coupon_discount' => array( 0.0, 135.0 ),
		);
		foreach ( array( false, true ) as $has_rate ) {
			foreach ( array_keys( $this->order_screen_edits( $this->couponed_order() ) ) as $action ) {
				$order = $this->couponed_order();
				if ( $has_rate ) {
					$rate_id = WC_Tax::_insert_tax_rate(
						array(
							'tax_rate_country'  => 'US',
							'tax_rate_state'    => 'CO',
							'tax_rate'          => '10.0000',
							'tax_rate_name'     => 'Tax',
							'tax_rate_priority' => 1,
							'tax_rate_compound' => 0,
							'tax_rate_shipping' => 1,
							'tax_rate_order'    => 0,
							'tax_rate_class'    => '',
						)
					);
					WC_Tax::_update_tax_rate_postcodes( $rate_id, '80203' );
				}

				$order = $this->press_button( $action, $order, array( 'postcode' => '80203' ) + $this->order_screen_edits( $order )[ $action ] );

				list( $tax, $net ) = $expected[ $action ];
				$tax               = $has_rate ? $tax : 0.0;
				$this->assertSame( array(), $this->tax_notes( $order ), $action );
				$this->assert_tax_and_total( $tax, $net + $tax, $order );
				$this->assert_marked( false, $order );
			}
		}
	}

	/**
	 * @testdox A Recalculate refused for a ZIP code that is typed and not saved leaves the mark of an earlier outage, so the payment page still asks about the saved address.
	 */
	public function test_refused_typed_zip_code_leaves_the_mark_of_an_earlier_outage() {
		$order = $this->press_button( 'calc_line_taxes', $this->order_at_881() );
		$this->assert_marked( true, $order );
		$this->taxjar = 'zip_not_in_state';

		$order = $this->press_button( 'calc_line_taxes', $order, array( 'postcode' => '90210' ) );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );

		$this->taxjar = 'answer';
		$this->forget_cached_answers();
		$this->start_new_request();
		$lookups = $this->lookups;
		$this->show_pay_page( $order );
		$this->assertSame( $lookups + 1, $this->lookups, 'Asked before the customer pays' );
	}

	/**
	 * An outage, then a refusal of the saved address, with and without a product added in between.
	 *
	 * @return array
	 */
	public function provide_added_product() {
		return array(
			'nothing added' => array( false, 8.81, 108.81, 10.0, 110.0 ),
			'product added' => array( true, 12.33, 152.33, 14.0, 154.0 ),
		);
	}

	/**
	 * @testdox An outage, a Recalculate refused for the saved ZIP code, and the ZIP code corrected with Update: the payment page asks, and the customer pays the tax of the corrected address.
	 *
	 * @dataProvider provide_added_product
	 *
	 * @param bool  $added       Whether a $40 product was added in the outage.
	 * @param float $kept_tax    Tax while the lookups fail.
	 * @param float $kept_total  Total while the lookups fail.
	 * @param float $right_tax   Tax at the corrected address.
	 * @param float $right_total Total at the corrected address.
	 */
	public function test_payment_page_asks_after_a_refused_recalculate_and_a_corrected_zip_code( $added, $kept_tax, $kept_total, $right_tax, $right_total ) {
		$order = $this->order_at_881();
		if ( $added ) {
			$this->press_add_items( $order, $this->create_priced_product( 40 ) );
		}
		$this->press_button( 'calc_line_taxes', $order );
		$this->taxjar = 'not_found';
		$order        = $this->press_button( 'calc_line_taxes', $order );
		$this->assert_tax_and_total( $kept_tax, $kept_total, $order );

		$order = $this->press_update( $order, $this->order_screen_form( $order ), self::new_postcode_props() );
		$this->forget_cached_answers();
		$this->taxjar    = 'answer';
		$this->city_rate = 0.06;
		$this->start_new_request();
		$this->show_pay_page( wc_get_order( $order->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$this->assert_tax_and_total( $right_tax, $right_total, $order );
		$this->assert_marked( false, $order );
	}

	/**
	 * @testdox A payment page that is refused for an order a refused Recalculate marked keeps the order's tax and takes the mark off.
	 */
	public function test_payment_page_refused_after_a_refused_recalculate_keeps_the_tax() {
		$order = $this->press_button( 'calc_line_taxes', $this->order_at_881( array( array( 100, '' ) ), 'not_found' ) );
		$this->assert_marked( true, $order );

		$this->show_pay_page( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( false, $order );
	}

	/**
	 * @testdox A refused Recalculate after a saved quantity, on an order that does not record its rates, keeps the tax and says it was not updated, as with no answer.
	 */
	public function test_refused_recalculate_of_an_order_with_no_recorded_rates_keeps_its_tax() {
		foreach ( array( 500, 'not_found' ) as $failure ) {
			$order = $this->order_at_881( array( array( 100, '' ) ), $failure );
			$order = $this->press_save( $order, $this->two_of_the_first_line( $order ) );
			foreach ( $order->get_taxes() as $tax_line ) {
				$tax_line->set_rate_percent( 0 );
				$tax_line->save();
			}

			$order = $this->press_button( 'calc_line_taxes', $order );

			$this->assertGreaterThan( 0.0, (float) $order->get_total_tax() );
			$this->assert_marked( true, $order );
			$this->assertStringContainsString( 'the order does not record the tax rates it was placed with', $this->tax_notes( $order )[0] );
		}
	}

	/**
	 * @testdox An order screen edit that leaves nothing to tax, by the store's saved rates, gets $0 tax with no note and no mark: only untaxed shipping is left, all is discounted, or a line at 0% is left.
	 */
	public function test_edits_after_which_the_right_tax_is_zero_are_quiet() {
		global $wpdb;
		WC_Helper_Coupon::create_coupon(
			'all-off',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '100',
			)
		);
		foreach ( array( 'delete', 'coupon', '0% line' ) as $case ) {
			$lines = array( array( 100, '' ), array( 50, '' ) );
			if ( '0% line' === $case ) {
				$lines[] = array( 40, 'reduced-rate' );
			}
			$order    = $this->order_at_881( $lines, 'answer', true );
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_id( 'flat_rate' );
			$shipping->set_total( '10' );
			$order->add_item( $shipping );
			$order->save();
			$wpdb->query( "UPDATE {$wpdb->prefix}woocommerce_tax_rates SET tax_rate_shipping = 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( "{$wpdb->prefix}woocommerce_tax_rates", array( 'tax_rate' => 0 ), array( 'tax_rate_class' => 'reduced-rate' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			$ids   = array_keys( $order->get_items() );
			$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( $ids[1] ) ) );
			$net   = '0% line' === $case ? 150.0 : 110.0;
			$this->assert_tax_and_total( 8.81, $net + 8.81, $order );

			$order = 'coupon' === $case
				? $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'all-off' ) )
				: $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( $ids[0] ) ) );

			$this->assertSame( array(), $this->tax_notes( $order ), $case );
			$this->assert_tax_and_total( 0.0, $net - 100, $order );
			$this->assert_marked( false, $order );
		}
	}

	/**
	 * An order with a $100 Standard and a $40 Reduced rate line, each taxed at 8.81% by its
	 * own class's rates, and an optional $10 shipping line. The first line is then set to
	 * quantity 2 with Save, which gives every line every rate of the order, the other
	 * class's at $0.
	 *
	 * @param string|int  $outage   How the tax service fails next.
	 * @param string|null $shipping Optional: 'taxed' or 'untaxed' shipping.
	 * @return WC_Order
	 */
	private function saved_order_in_two_classes( $outage = 500, $shipping = null ) {
		$order = $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), 'answer', true );
		if ( $shipping ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_method_id( 'flat_rate' );
			$item->set_total( '10' );
			if ( 'taxed' === $shipping ) {
				$line_taxes = current( $order->get_items() )->get_taxes()['total'];
				$item->set_taxes( array( 'total' => array_map( static fn( $tax ) => (string) ( $tax / 10 ), $line_taxes ) ) );
			}
			$order->add_item( $item );
			$order->update_taxes();
			$order->calculate_totals( false );
			$order->save();
		}
		$this->reset_rate_table();
		$this->forget_cached_answers();
		$this->taxjar = $outage;

		$form = array_merge( $this->shipping_method_form( $order, 'flat_rate' ), $this->two_of_the_first_line( $order ) );

		return $this->press_save( $order, $form );
	}

	/**
	 * Assert each line and fee of an order is taxed at 8.81% once.
	 *
	 * @param WC_Order $order Order.
	 */
	private function assert_each_line_taxed_once( WC_Order $order ) {
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$this->assertEqualsWithDelta( 0.0881 * (float) $item->get_total(), (float) $item->get_total_tax(), 0.011, $item->get_name() );
		}
	}

	/**
	 * @testdox Add fee after Save, on an order in two tax classes with no saved rates, taxes the fee in its own class only.
	 */
	public function test_fee_added_after_save_is_taxed_in_one_class() {
		$order = $this->press_button( 'add_order_fee', $this->saved_order_in_two_classes(), array( 'amount' => '20' ) );

		$this->assertCount( 1, $order->get_fees() );
		$this->assert_each_line_taxed_once( $order );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox A REST edit after Save that replaces the only Standard line with a fee taxes the fee at that line's own rates.
	 */
	public function test_fee_that_replaces_the_last_line_of_a_class_after_save_is_taxed_in_one_class() {
		$order = $this->saved_order_in_two_classes();

		$order = $this->rest_update(
			$order,
			array(
				'line_items' => array(
					array(
						'id'       => array_key_first( $order->get_items() ),
						'quantity' => 0,
					),
				),
				'fee_lines'  => array(
					array(
						'name'  => 'Service',
						'total' => '20',
					),
				),
			)
		);

		$this->assertCount( 1, $order->get_items() );
		$this->assertCount( 1, $order->get_fees() );
		$this->assert_each_line_taxed_once( $order );
	}

	/**
	 * @testdox A product added after Save to an order with a coupon, whose Reduced rate has no saved rates, is taxed in its own class only.
	 */
	public function test_product_added_after_save_to_a_couponed_order_is_taxed_in_one_class() {
		if ( ! self::adding_a_product_calculates() ) {
			$this->markTestSkipped( 'Adding a product calculates nothing before WooCommerce 11.4.' );
		}
		$this->create_ten_dollar_coupon();
		$order = $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), 500, true );
		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );
		$this->delete_saved_rates_of_class( 'reduced-rate' );
		$order = $this->press_save( $order, $this->two_of_the_first_line( $order ) );

		$added = array(
			'id'  => $this->create_priced_product( 50 )->get_id(),
			'qty' => 1,
		);
		$order = $this->press_button( 'add_order_item', $order, array( 'data' => array( $added ) ) );

		$this->assertCount( 3, $order->get_items() );
		$this->assert_each_line_taxed_once( $order );
	}

	/**
	 * @testdox A Recalculate with no answer or a refusal, after Save and after a product moved to the Reduced rate class, taxes the moved line in its new class only.
	 *
	 * @dataProvider provide_failures
	 *
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_moved_line_after_save_is_taxed_in_one_class( $failure ) {
		$order   = $this->saved_order_in_two_classes( $failure );
		$product = current( $order->get_items() )->get_product();
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assertSame( 'reduced-rate', current( $order->get_items() )->get_tax_class() );
		$this->assert_each_line_taxed_once( $order );
		$this->assert_marked( true, $order );
	}

	/**
	 * Ways a lookup fails: no answer, and the two refusals.
	 *
	 * @return array
	 */
	public function provide_failures() {
		return array(
			'no answer 500'   => array( 500 ),
			'refused 404'     => array( 'not_found' ),
			'refused ZIP 400' => array( 'zip_not_in_state' ),
		);
	}

	/**
	 * @testdox A REST edit after Save taxes a new fee in one class, and new shipping as the order's shipping: at one class's rates, or not at all.
	 *
	 * @testWith ["taxed"]
	 *           ["untaxed"]
	 *
	 * @param string $shipping Whether the order's shipping is taxed.
	 */
	public function test_rest_edit_after_save_taxes_new_lines_in_one_class( $shipping ) {
		$order = $this->rest_update(
			$this->saved_order_in_two_classes( 500, $shipping ),
			array(
				'fee_lines'      => array(
					array(
						'name'  => 'Service',
						'total' => '20',
					),
				),
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Second',
						'total'        => '30',
					),
				),
			)
		);

		$this->assertCount( 1, $order->get_fees() );
		$this->assertCount( 2, $order->get_shipping_methods() );
		// The quantity saved before stays for the next Recalculate: only the new lines are taxed.
		$rate         = 'untaxed' === $shipping ? 0.0 : 0.0881;
		$new_shipping = array_values( $order->get_shipping_methods() )[1];
		$this->assertEqualsWithDelta( 20 * 0.0881, (float) current( $order->get_fees() )->get_total_tax(), 0.011 );
		$this->assertEqualsWithDelta( 30 * $rate, (float) $new_shipping->get_total_tax(), 0.011 );
	}

	/**
	 * @testdox A REST edit after Save that replaces the order's untaxed shipping leaves the new shipping untaxed.
	 */
	public function test_shipping_that_replaces_untaxed_shipping_after_save_is_not_taxed() {
		$order = $this->saved_order_in_two_classes( 500, 'untaxed' );
		$order = $this->rest_update(
			$order,
			array(
				'shipping_lines' => array(
					array(
						'id'        => array_key_first( $order->get_shipping_methods() ),
						'method_id' => null,
					),
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Second',
						'total'        => '30',
					),
				),
			)
		);

		$this->assertSame( 30.0, (float) $order->get_shipping_total() );
		$this->assertSame( 0.0, (float) $order->get_shipping_tax() );
	}

	/**
	 * @testdox A fee added after Save, in a class with a paid and a free line, is taxed at the paid line's rates. With only a free line it is named, with no tax.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $paid Whether the class also holds a paid line.
	 */
	public function test_fee_added_after_save_ignores_the_other_rates_a_free_line_carries( $paid ) {
		$lines = array( array( 0, '' ), array( 40, 'reduced-rate' ) );
		if ( $paid ) {
			$lines[] = array( 100, '' );
		}
		$order = $this->order_at_881( $lines );
		$order = $this->press_save( $order, $this->order_screen_form( $order ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );

		$this->assertSame( $paid ? 1.76 : 0.0, (float) current( $order->get_fees() )->get_total_tax() );
		$this->assertStringContainsString( $paid ? 'Tax updated from' : 'No tax was added for', implode( ' ', $this->tax_notes( $order ) ) );
		$this->assert_marked( true, $order );
	}

	/**
	 * Empty the tax fields of an order's first line on the order screen and press Save.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function press_save_with_no_tax_on_the_first_line( WC_Order $order ) {
		$form    = $this->order_screen_form( $order );
		$item_id = array_key_first( $order->get_items() );
		foreach ( array( 'line_tax', 'line_subtotal_tax' ) as $field ) {
			$form[ $field ][ $item_id ] = array_fill_keys( array_keys( $form[ $field ][ $item_id ] ), '' );
		}

		return $this->press_save( $order, $form );
	}

	/**
	 * @testdox A product added after the tax fields of the only Standard line were emptied by hand is taxed at that line's rates.
	 *
	 * @dataProvider provide_failures
	 *
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_product_added_after_tax_fields_were_emptied_is_taxed_at_the_orders_rates( $failure ) {
		// A refusal keeps the tax only when a line loses some: the Reduced rate line does.
		$order = 500 === $failure ? $this->order_at_881() : $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), $failure, true );
		$this->delete_saved_rates_of_class( 'reduced-rate' );
		$order = $this->press_save_with_no_tax_on_the_first_line( $order );
		$added = $this->press_add_items( $order, $this->create_priced_product( 50 ) );
		$order = $this->press_button( 'calc_line_taxes', wc_get_order( $order->get_id() ) );

		$this->assertEqualsWithDelta( 4.41, (float) $order->get_item( $added )->get_total_tax(), 0.011 );
		$this->assertEqualsWithDelta( 500 === $failure ? 4.41 : 7.93, (float) $order->get_total_tax(), 0.011 );
	}

	/**
	 * @testdox A REST fee added to, or in place of, a line whose tax fields were emptied by hand is taxed at that line's rates only.
	 *
	 * @testWith [false, false]
	 *           [false, true]
	 *           [true, false]
	 *           [true, true]
	 *
	 * @param bool $replace     Whether the fee replaces the line.
	 * @param bool $two_classes Whether the order also has a Reduced rate line.
	 */
	public function test_rest_fee_after_tax_fields_were_emptied_is_taxed_at_the_orders_rates( $replace, $two_classes ) {
		$order = $this->order_at_881( $two_classes ? array( array( 100, '' ), array( 40, 'reduced-rate' ) ) : array( array( 100, '' ) ) );
		$order = $this->press_save_with_no_tax_on_the_first_line( $order );
		$line  = array(
			'id'       => array_key_first( $order->get_items() ),
			'quantity' => 0,
		);
		$order = $this->rest_update(
			$order,
			array(
				'line_items' => $replace ? array( $line ) : array(),
				'fee_lines'  => array(
					array(
						'name'  => 'Service',
						'total' => '20',
					),
				),
			)
		);

		$this->assertSame( 1.76, (float) current( $order->get_fees() )->get_total_tax() );
	}

	/**
	 * @testdox A REST edit in an outage that adds a free and a paid shipping line to an order without shipping taxes neither, as the order has no shipping rates.
	 */
	public function test_free_shipping_added_with_paid_shipping_is_not_saved_free_shipping() {
		$order = $this->order_at_881( array( array( 100, '' ) ), 500, true );
		$lines = array();
		foreach ( array( '0', '10' ) as $total ) {
			$lines[] = array(
				'method_id'    => 'flat_rate',
				'method_title' => "Flat rate $total",
				'total'        => $total,
			);
		}
		$order = $this->rest_update( $order, array( 'shipping_lines' => $lines ) );

		$this->assertSame( 10.0, (float) $order->get_shipping_total() );
		$this->assertSame( 0.0, (float) $order->get_shipping_tax() );
	}

	/**
	 * An order with a $100 and a $50 Standard line at 8.81%, and a $40 Reduced rate line that
	 * TaxJar taxed none of. The Standard rates are saved, no Reduced rate is.
	 *
	 * @param string|int $failure   How the tax service fails next.
	 * @param bool       $zero_rate Whether the Reduced rate line has a rate of its own, at 0%.
	 * @return WC_Order
	 */
	private function order_with_an_exempt_class( $failure, $zero_rate ) {
		$order  = $this->order_at_881( array( array( 100, '' ), array( 50, '' ), array( 40, 'reduced-rate' ) ), $failure, true );
		$items  = $order->get_items();
		$exempt = end( $items );
		$taxes  = array();
		if ( $zero_rate ) {
			$rate_id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'CO',
					'tax_rate'          => '0.0000',
					'tax_rate_name'     => 'Zero',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => 'reduced-rate',
				)
			);
			$taxes   = array( $rate_id => '0' );
		}
		$exempt->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			)
		);
		$exempt->save();
		$order->update_taxes();
		$order->calculate_totals( false );
		$this->delete_saved_rates_of_class( 'reduced-rate' );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * How the tax service fails, with no rate in the exempt class or one at 0%.
	 *
	 * @return array
	 */
	public function provide_failures_and_zero_rate() {
		$cases = array();
		foreach ( $this->provide_failures() as $name => list( $failure ) ) {
			$cases[ "$name, no rate" ] = array( $failure, false );
			$cases[ "$name, 0% rate" ] = array( $failure, true );
		}

		return $cases;
	}

	/**
	 * @testdox After Save, a line added to a class the order was charged nothing in, or a product moved to it, is not taxed at another class's rates.
	 *
	 * @dataProvider provide_failures_and_zero_rate
	 *
	 * @param string|int $failure   How the tax service fails.
	 * @param bool       $zero_rate Whether the class has a rate at 0%.
	 */
	public function test_line_in_an_exempt_class_after_save_is_not_taxed_at_other_rates( $failure, $zero_rate ) {
		$order = $this->order_with_an_exempt_class( $failure, $zero_rate );
		$this->press_add_items( $order, $this->create_priced_product( 50, 'reduced-rate' ) );
		$order = wc_get_order( $order->get_id() );
		$order = $this->press_save( $order, $this->order_screen_form( $order ) );
		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 13.22, 253.22, $order );
		// A refusal marks only a line with no rate at all: 0% is a rate.
		$this->assert_marked( ! $zero_rate || 500 === $failure, $order );

		$order   = $this->order_with_an_exempt_class( $failure, $zero_rate );
		$order   = $this->press_save( $order, $this->order_screen_form( $order ) );
		$product = array_values( $order->get_items() )[1]->get_product();
		$product->set_tax_class( 'reduced-rate' );
		$product->save();
		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 198.81, $order );
		$this->assert_marked( ! $zero_rate || 500 === $failure, $order );
	}

	/**
	 * @testdox After Save, a REST edit that replaces the only Standard line with a fee in a class the order was charged nothing in does not tax the fee at the removed line's rates.
	 */
	public function test_rest_fee_in_an_exempt_class_is_not_taxed_at_the_removed_lines_rates() {
		$order = $this->order_with_an_exempt_class( 500, false );
		$order = $this->press_save( $order, $this->order_screen_form( $order ) );

		$removed = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( '' === $item->get_tax_class() ) {
				$removed[] = array(
					'id'       => $item_id,
					'quantity' => 0,
				);
			}
		}

		$order = $this->rest_update(
			$order,
			array(
				'line_items' => $removed,
				'fee_lines'  => array(
					array(
						'name'      => 'Service',
						'tax_class' => 'reduced-rate',
						'total'     => '20',
					),
				),
			)
		);

		$this->assertSame( 0.0, (float) current( $order->get_fees() )->get_total_tax() );
		$this->assertSame( 0.0, (float) $order->get_total_tax() );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox After Save, a REST edit that replaces a charged and a free line of one class with a fee, and the free shipping, taxes the new ones in one class.
	 */
	public function test_rest_edit_after_save_that_replaces_free_items_taxes_in_one_class() {
		$order    = $this->order_at_881( array( array( 100, '' ), array( 0, '' ), array( 40, 'reduced-rate' ) ) );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '0' );
		$order->add_item( $shipping );
		$order->save();
		$order = $this->press_save( $order, $this->shipping_method_form( $order, 'flat_rate' ) );
		$ids   = array_keys( $order->get_items() );

		$order = $this->rest_update(
			$order,
			array(
				'line_items'     => array(
					array(
						'id'       => $ids[0],
						'quantity' => 0,
					),
					array(
						'id'       => $ids[1],
						'quantity' => 0,
					),
				),
				'fee_lines'      => array(
					array(
						'name'  => 'Service',
						'total' => '20',
					),
				),
				'shipping_lines' => array(
					array(
						'id'        => $shipping->get_id(),
						'method_id' => null,
					),
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Second',
						'total'        => '30',
					),
				),
			)
		);

		$this->assertCount( 1, $order->get_items() );
		$this->assertSame( 1.76, (float) current( $order->get_fees() )->get_total_tax() );
		$this->assertEqualsWithDelta( 2.64, (float) $order->get_shipping_tax(), 0.011 );
	}

	/**
	 * @testdox Without a Save, a REST edit that gives a free line and free shipping an amount uses every rate they were charged $0 at.
	 */
	public function test_rest_edit_without_save_uses_the_rates_a_free_line_was_charged_nothing_at() {
		$order    = $this->order_at_881( array( array( 100, '' ), array( 0, '' ) ) );
		$items    = array_values( $order->get_items() );
		$charged  = $items[0]->get_taxes()['total'];
		$local    = array( array_key_first( $charged ) => current( $charged ) );
		$nothing  = array_map( static fn() => '0', $charged );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '0' );
		$shipping->set_taxes( array( 'total' => $nothing ) );
		$items[0]->set_taxes(
			array(
				'total'    => $local,
				'subtotal' => $local,
			)
		);
		$items[0]->save();
		$items[1]->set_taxes(
			array(
				'total'    => $nothing,
				'subtotal' => $nothing,
			)
		);
		$items[1]->save();
		$order->add_item( $shipping );
		$order->save();
		$this->start_new_request();

		$order = $this->rest_update(
			wc_get_order( $order->get_id() ),
			array(
				'line_items'     => array(
					array(
						'id'       => $items[1]->get_id(),
						'subtotal' => '50',
						'total'    => '50',
					),
				),
				'shipping_lines' => array(
					array(
						'id'    => $shipping->get_id(),
						'total' => '50',
					),
				),
			)
		);

		$this->assertEqualsWithDelta( 4.41, (float) $order->get_item( $items[1]->get_id() )->get_total_tax(), 0.011 );
		$this->assertEqualsWithDelta( 4.41, (float) $order->get_shipping_tax(), 0.011 );
	}

	/**
	 * @testdox A free line given a price after Save, by Recalculate with no answer or a refusal, is taxed in its own class only.
	 *
	 * @dataProvider provide_failures
	 *
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_free_line_given_a_price_after_save_is_taxed_in_one_class( $failure ) {
		$order = $this->order_at_881( array( array( 100, '' ), array( 0, '' ), array( 40, 'reduced-rate' ) ), $failure );
		$order = $this->press_save( $order, $this->order_screen_form( $order ) );
		$price = array( array_keys( $order->get_items() )[1] => array( 'total' => 50 ) );

		$order = $this->press_button( 'calc_line_taxes', $order, array( 'items' => http_build_query( $this->order_screen_form( $order, $price ) ) ) );

		$this->assert_each_line_taxed_once( $order );
		$this->assertEqualsWithDelta( 16.74, (float) $order->get_total_tax(), 0.02 );
	}

	/**
	 * Free shipping on an order in one or two tax classes, and how the tax service fails.
	 *
	 * @return array
	 */
	public function provide_classes_and_failures() {
		$cases = array();
		foreach ( $this->provide_failures() as $name => list( $failure ) ) {
			$cases[ "one class, $name" ]    = array( array( array( 100, '' ) ), $failure );
			$cases[ "two classes, $name" ]  = array( array( array( 40, 'reduced-rate' ), array( 100, '' ) ), $failure );
			$cases[ "Reduced only, $name" ] = array( array( array( 40, 'reduced-rate' ) ), $failure );
		}

		return $cases;
	}

	/**
	 * @testdox Free shipping given a cost after Save, by Recalculate with no answer or a refusal, is taxed at one class's rates.
	 *
	 * @dataProvider provide_classes_and_failures
	 *
	 * @param array      $lines   The order's lines.
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_free_shipping_given_a_cost_after_save_is_taxed_in_one_class( $lines, $failure ) {
		$order = $this->order_at_881( $lines, $failure );
		$item  = new WC_Order_Item_Shipping();
		$item->set_method_id( 'flat_rate' );
		$item->set_total( '0' );
		$order->add_item( $item );
		$order->save();
		$order = $this->press_save( $order, $this->shipping_method_form( $order, 'flat_rate' ) );
		$form  = $this->shipping_method_form( $order, 'flat_rate' );

		$form['shipping_cost'][ $item->get_id() ] = '50';
		$order                                    = $this->press_button( 'calc_line_taxes', $order, array( 'items' => http_build_query( $form ) ) );

		$this->assertSame( 50.0, (float) $order->get_shipping_total() );
		$this->assertEqualsWithDelta( 4.41, (float) $order->get_shipping_tax(), 0.011 );
		$this->assert_each_line_taxed_once( $order );
	}

	/**
	 * @testdox A failed Recalculate after one of two products moved to a class with no saved rates says that product got no tax, marks the order, and the payment page asks.
	 *
	 * @dataProvider provide_failures
	 *
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_failed_recalculate_names_a_moved_line_with_no_saved_rate( $failure ) {
		$this->create_priced_product( 1, 'reduced-rate' );
		$order   = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), $failure, true );
		$items   = $order->get_items();
		$product = end( $items )->get_product();
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 8.81, 158.81, $order );
		$this->assert_marked( true, $order );
		$this->assertCount( 1, $this->tax_notes( $order ) );
		$this->assertStringContainsString( 'Product 50', $this->tax_notes( $order )[0] );

		$this->taxjar = 'answer';
		$this->forget_cached_answers();
		$this->show_pay_page( $order );
		$this->assert_tax_and_total( 13.22, 163.22, wc_get_order( $order->get_id() ) );
	}

	/**
	 * @testdox A 100% coupon applied and then removed with no saved rates gives the order its tax back.
	 */
	public function test_full_coupon_applied_and_removed_gives_the_tax_back() {
		WC_Helper_Coupon::create_coupon(
			'all-off',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '100',
			)
		);
		$order = $this->press_button( 'add_coupon_discount', $this->order_at_881(), array( 'coupon' => 'all-off' ) );
		$this->assert_tax_and_total( 0.0, 0.0, $order );
		$this->assert_marked( true, $order );

		$order = $this->press_button( 'remove_order_coupon', $order, array( 'coupon' => 'all-off' ) );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox A line with no saved and no recorded rate is named once when a coupon is applied, although WooCommerce calculates twice.
	 */
	public function test_line_with_no_rate_at_all_is_named_once_when_a_coupon_is_applied() {
		$this->create_ten_dollar_coupon();
		$this->create_priced_product( 1, 'reduced-rate' );
		$order = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), 500, true );
		$form  = $this->order_screen_form( $order );

		$form['order_item_tax_class'][ array_key_last( $order->get_items() ) ] = 'reduced-rate';
		$order = $this->press_save( $order, $form );
		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );

		$this->assertSame( array( self::no_recorded_rate_note( 'Product 50' ) ), $this->tax_notes( $order ) );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox A coupon WooCommerce does not accept changes nothing: the tax stays, with no note and no mark.
	 */
	public function test_wrong_coupon_does_not_mark_the_order() {
		$order = $this->press_button( 'add_coupon_discount', $this->order_at_881(), array( 'coupon' => 'no-such-coupon' ), false );

		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assert_marked( false, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox The first failed Recalculate after an order screen edit is noted, also when one before the edit was; the next one is not.
	 */
	public function test_first_failure_after_an_edit_is_noted() {
		$order = $this->press_button( 'calc_line_taxes', $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), 'not_found' ) );
		$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );
		$this->assertCount( 2, $this->tax_notes( $order ) );
		$this->taxjar = 500;

		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assertCount( 2, array_keys( $this->tax_notes( $order ), self::kept_tax_note(), true ), 'Noted before and after the line was deleted' );

		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assert_tax_and_total( 8.81, 108.81, $order );
		$this->assertCount( 3, $this->tax_notes( $order ), 'Not noted again' );
	}

	/**
	 * @testdox An edit that moves the tax by less than a cent writes no note that it went from an amount to the same amount.
	 */
	public function test_edit_that_moves_the_tax_by_less_than_a_cent_is_not_noted() {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$order = $this->order_at_881( array( array( 82.61, '' ) ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '0.01' ) );

		$this->assertEqualsWithDelta( 7.28, (float) $order->get_total_tax(), 0.005 );
		$this->assertSame( array(), $this->tax_notes( $order ) );
		$this->assert_marked( true, $order );
	}

	/**
	 * @testdox Deleting a line of an order that does not record its rates does not keep the deleted line's tax.
	 */
	public function test_deleting_a_line_of_an_order_with_no_recorded_rates_does_not_keep_its_tax() {
		$order = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ) );
		foreach ( $order->get_taxes() as $tax_line ) {
			$tax_line->set_rate_percent( 0 );
			$tax_line->save();
		}

		$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );

		$this->assert_tax_and_total( 0.0, 100.0, $order );
		$this->assert_marked( false, $order );
	}

	// -------------------------------------------------------------------------
	// Only some tax classes still have saved rates.

	/**
	 * Delete the store's saved rates of one tax class.
	 *
	 * @param string $tax_class Tax class slug.
	 */
	private function delete_saved_rates_of_class( $tax_class ) {
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}woocommerce_tax_rates", array( 'tax_rate_class' => $tax_class ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * An order taxed at 8.81% whose Reduced rate lines have no saved rates left. The
	 * Standard rates are still saved.
	 *
	 * @param array      $lines  One [ amount, tax class ] per line.
	 * @param string|int $outage How the tax service fails next.
	 * @return WC_Order
	 */
	private function order_without_reduced_rates( array $lines, $outage = 500 ) {
		$order = $this->order_at_881( $lines, $outage, true );
		$this->delete_saved_rates_of_class( 'reduced-rate' );

		return $order;
	}

	/**
	 * @testdox Recalculate with no answer or refused, when one tax class lost its saved rates, keeps the whole order's tax with a note.
	 *
	 * @dataProvider provide_order_storage_and_failure
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_recalculate_with_some_saved_rates_keeps_the_orders_tax( $hpos, $failure ) {
		$this->use_order_storage( $hpos );
		$order = $this->order_without_reduced_rates( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), $failure );

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 12.33, 152.33, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::kept_tax_note() ), $this->tax_notes( $order ) );
	}

	/**
	 * Each order storage, with the tax service down and refusing.
	 *
	 * @return array
	 */
	public function provide_order_storage_and_failure() {
		return array_filter(
			$this->provide_order_storage_and_service(),
			static function ( $data ) {
				return 'answer' !== $data[1];
			}
		);
	}

	/**
	 * @testdox Deleting a line or adding a fee, when one tax class lost its saved rates, keeps the tax of the lines in it.
	 *
	 * @dataProvider provide_order_storage_and_service
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $service What the tax service would do.
	 */
	public function test_order_screen_edits_with_some_saved_rates_keep_the_orders_tax( $hpos, $service ) {
		$this->use_order_storage( $hpos );
		$order   = $this->order_without_reduced_rates( array( array( 100, '' ), array( 40, 'reduced-rate' ), array( 50, '' ) ), $service );
		$lookups = $this->lookups;

		$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );
		$this->assert_edit_kept_tax( 16.74, 12.33, 152.33, $order );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 14.09, 174.09, $order );
		$this->assertContains( self::updated_note( '12.33', '14.09' ), $this->tax_notes( $order ) );
		$this->assert_marked( true, $order );
		$this->assertSame( $lookups, $this->lookups, 'Nothing asked' );
	}

	/**
	 * The note for a line in a class the order has no recorded rate for.
	 *
	 * @param string $name Line name.
	 * @return string
	 */
	private static function no_recorded_rate_note( $name ) {
		return "No tax was added for $name, because the order has no recorded tax rate for it. Check the tax on this order.";
	}

	/**
	 * @testdox A new line in a class with no saved and no recorded rate gets no tax and a note that names it; the lines the saved rates cover are taxed from them.
	 */
	public function test_new_line_in_a_class_with_no_rate_at_all_is_named() {
		foreach ( array( 500, 'not_found' ) as $failure ) {
			$order = $this->order_at_881( array( array( 100, '' ) ), $failure, true );
			$this->press_add_items( $order, $this->create_priced_product( 40, 'reduced-rate' ) );

			$order = $this->press_button( 'calc_line_taxes', $order );

			$this->assert_tax_and_total( 8.81, 148.81, $order );
			$this->assert_marked( true, $order );
			$this->assertSame( array( self::no_recorded_rate_note( 'Product 40 reduced-rate' ) ), $this->tax_notes( $order ) );

			$order = $this->press_button( 'calc_line_taxes', $order );
			$this->assertCount( 1, $this->tax_notes( $order ), 'Named once' );
		}

		if ( ! self::adding_a_product_calculates() ) {
			return;
		}
		$this->create_ten_dollar_coupon();
		$order = $this->order_at_881( array( array( 100, '' ) ), 500, true );
		$order = $this->press_button( 'add_coupon_discount', $order, array( 'coupon' => 'ten-off' ) );
		$this->assert_marked( false, $order );
		$order = $this->press_button(
			'add_order_item',
			$order,
			array(
				'data' => array(
					array(
						'id'  => $this->create_priced_product( 40, 'reduced-rate' )->get_id(),
						'qty' => 1,
					),
				),
			)
		);

		$this->assertGreaterThan( 0.0, (float) $order->get_total_tax() );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 40 reduced-rate' ) ), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A line in a class with no saved rates that the tax service had answered with no tax, or that has a saved 0% rate, did not lose tax: WooCommerce's result stands with no note.
	 */
	public function test_line_that_had_no_tax_before_did_not_lose_it() {
		$order = $this->order_without_reduced_rates( array( array( 100, '' ), array( 40, 'reduced-rate' ) ) );
		$item  = $order->get_item( array_key_last( $order->get_items() ), false );
		foreach ( array_keys( $item->get_taxes()['total'] ) as $rate_id ) {
			foreach ( $order->get_taxes() as $tax_line_id => $tax_line ) {
				if ( (int) $rate_id === (int) $tax_line->get_rate_id() ) {
					$order->remove_item( $tax_line_id );
				}
			}
		}
		$item->set_taxes( false );
		$order->set_cart_tax( 8.81 );
		$order->set_total( 148.81 );
		$order->save();
		$this->assert_tax_and_total( 8.81, 148.81, $order );

		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assert_tax_and_total( 8.81, 148.81, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 10.57, 170.57, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );

		$order = $this->order_without_reduced_rates( array( array( 100, '' ), array( 40, 'reduced-rate' ) ) );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'None',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => 'reduced-rate',
			)
		);
		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 10.57, 170.57, $order );
		$this->assert_marked( false, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox Recalculate for a new address that only some classes have saved rates for keeps none of the old address's tax: WooCommerce's result stands and a note says the line got no tax.
	 */
	public function test_recalculate_for_a_new_address_with_some_saved_rates_does_not_keep_the_old_tax() {
		foreach ( array( 500, 'not_found' ) as $failure ) {
			$order = $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), $failure );
			$this->save_colorado_rate();

			$order = $this->press_button( 'calc_line_taxes', $order, array( 'postcode' => '80203' ) );

			$this->assert_tax_and_total( 6.0, 146.0, $order );
			$this->assert_marked( true, $order );
			$this->assertSame(
				array( 500 === $failure ? 'Product 40 reduced-rate got no tax, because the sales tax service did not answer and the store has no saved Reduced rate tax rates for the order\'s address.' : self::failed_lookup_note() ),
				$this->tax_notes( $order )
			);

			$order = $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ) ), $failure );
			$this->save_colorado_rate();
			$order = $this->press_button(
				'add_order_fee',
				$order,
				array(
					'amount'   => '20',
					'postcode' => '80203',
				)
			);
			$this->assert_tax_and_total( 7.2, 167.2, $order );
			$this->assert_marked( false, $order );
			$this->assertSame( array(), $this->tax_notes( $order ) );
		}
	}

	/**
	 * An order with $40 and $80 of Clothing taxed at 2.9%, whose saved rates were cleared.
	 * Another order at the address then saved the Standard rates of 8.81%.
	 *
	 * @param string|int $failure How the tax service fails next, or 'answer'.
	 * @return WC_Order
	 */
	private function clothing_order_with_saved_standard_rates( $failure ) {
		if ( ! in_array( 'clothing-20010', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Clothing 20010', 'clothing-20010' );
		}
		$this->clothing_rates = array(
			'city_tax_rate'    => 0,
			'special_tax_rate' => 0,
		);

		$order = $this->order_at_881( array( array( 40, 'clothing-20010' ), array( 80, 'clothing-20010' ) ) );
		$this->assert_tax_and_total( 3.48, 123.48, $order );
		$this->order_at_881( array( array( 100, '' ) ), $failure, true );

		return $order;
	}

	/**
	 * The note's sentence for lines taxed from the store's saved rates.
	 *
	 * @param string $names Line names.
	 * @return string
	 */
	private static function saved_rates_used_note( $names ) {
		return "The store's saved tax rates were used for $names, because the order has no recorded tax rate for it.";
	}

	/**
	 * @testdox A product and a fee added in a class the order records no rate for keep the tax of the store's saved rates, while the lines whose class lost its saved rates keep the recorded tax. The lookup before the customer pays gives the same tax.
	 *
	 * @dataProvider provide_order_storage_and_service
	 *
	 * @param bool       $hpos    Whether orders are stored in the HPOS tables.
	 * @param string|int $service What the tax service would do.
	 */
	public function test_new_lines_keep_the_saved_rates_when_the_order_records_none_for_them( $hpos, $service ) {
		$this->use_order_storage( $hpos );
		$order = $this->clothing_order_with_saved_standard_rates( $service );
		$this->press_add_items( $order, $this->create_priced_product( 100 ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );

		$this->assert_tax_and_total( 14.05, 254.05, $order );
		$this->assert_marked( true, $order );
		$notes = $this->tax_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringStartsWith( self::updated_note( '3.48', '14.05' ) . " The store's saved tax rates were used for Product 100, ", $notes[0] );

		$this->taxjar = 'answer';
		$this->forget_cached_answers();
		$this->start_new_request();
		$lookups = $this->lookups;
		$this->show_pay_page( wc_get_order( $order->get_id() ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $lookups + 1, $this->lookups, 'Asked before the customer pays' );
		$this->assert_tax_and_total( 14.05, 254.05, $order );
		$this->assert_marked( false, $order );
	}

	/**
	 * @testdox A failed Recalculate also keeps the tax of the store's saved rates on a new line the order records no rate for.
	 *
	 * @dataProvider provide_failures
	 *
	 * @param string|int $failure How the tax service fails.
	 */
	public function test_failed_recalculate_keeps_the_saved_rates_on_a_new_line( $failure ) {
		$order = $this->clothing_order_with_saved_standard_rates( $failure );
		$this->press_add_items( $order, $this->create_priced_product( 100 ) );

		$order = $this->press_button( 'calc_line_taxes', $order );

		$this->assert_tax_and_total( 12.29, 232.29, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::failed_lookup_note() . ' ' . self::updated_note( '3.48', '12.29' ) . ' ' . self::saved_rates_used_note( 'Product 100' ) ), $this->tax_notes( $order ) );

		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assert_tax_and_total( 12.29, 232.29, $order );
		$this->assertCount( 1, $this->tax_notes( $order ), 'Noted once' );
	}

	/**
	 * @testdox A REST edit whose lookup fails, and an edit of a paid order, still take no rate from the store's saved rates for a line the order records none for.
	 */
	public function test_rest_and_paid_orders_take_no_saved_rate_for_a_new_line() {
		$order = $this->rest_update(
			$this->clothing_order_with_saved_standard_rates( 500 ),
			array(
				'fee_lines' => array(
					array(
						'name'  => 'Service',
						'total' => '20',
					),
				),
			)
		);
		$this->assert_tax_and_total( 3.48, 143.48, $order );
		$this->assert_marked( true, $order );
		$this->assertStringContainsString( self::no_recorded_rate_note( 'Service' ), implode( ' ', $this->tax_notes( $order ) ) );

		$order = $this->clothing_order_with_saved_standard_rates( 500 );
		$order->set_date_paid( time() );
		$order->save();
		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 3.48, 143.48, $order );
		$this->assert_marked( false, $order );
		$this->assertStringNotContainsString( "The store's saved tax rates were used", implode( ' ', $this->notes( $order ) ) );
	}

	/**
	 * @testdox A failed Recalculate for a new address that keeps the old tax still names a new line whose class has only a saved 0% rate there.
	 */
	public function test_new_address_with_a_saved_zero_rate_still_names_the_new_line() {
		$order = $this->order_at_881( array( array( 100, '' ) ) );
		$this->press_add_items( $order, $this->create_priced_product( 40, 'reduced-rate' ) );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'None',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => 'reduced-rate',
			)
		);

		$order = $this->press_button( 'calc_line_taxes', $order, array( 'postcode' => '80203' ) );

		$this->assert_tax_and_total( 8.81, 148.81, $order );
		$this->assert_marked( true, $order );
		$this->assertStringContainsString( self::no_recorded_rate_note( 'Product 40 reduced-rate' ), $this->tax_notes( $order )[0] );
	}

	/**
	 * An unmarked order with a $100 Standard line taxed at 8.81% and one Reduced rate line that
	 * TaxJar answered with no tax. The Standard rates are saved. TaxJar's 0% saves no rate.
	 *
	 * @param float $exempt_price Unit price of the Reduced rate line.
	 * @return WC_Order
	 */
	private function order_with_a_line_answered_with_no_tax( $exempt_price ) {
		$order  = $this->order_at_881( array( array( 100, '' ), array( $exempt_price, 'reduced-rate' ) ), 'answer', true );
		$items  = $order->get_items();
		$exempt = end( $items );
		$exempt->set_taxes( false );
		$exempt->save();
		$order->update_taxes();
		$order->calculate_totals( false );
		$this->delete_saved_rates_of_class( 'reduced-rate' );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox With the tax service working, a product added to a class the order was charged nothing in, and then a fee, adds no note and no mark.
	 */
	public function test_new_line_in_a_class_answered_with_no_tax_is_not_named() {
		$order = $this->order_with_a_line_answered_with_no_tax( 40 );
		$this->press_add_items( $order, $this->create_priced_product( 40, 'reduced-rate' ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );

		$this->assert_tax_and_total( 10.57, 210.57, $order );
		$this->assert_marked( false, $order );
		$this->assertSame( array(), $this->tax_notes( $order ) );
	}

	/**
	 * @testdox A new line in a class the order was charged nothing in is still named, and the order marked, when it costs more per unit than the untaxed line, the order was marked before, or a lookup failed.
	 */
	public function test_new_line_in_a_class_answered_with_no_tax_is_named_when_it_can_be_taxed() {
		// A class can be exempt up to a price, as clothing is in New York.
		$dearer = $this->order_with_a_line_answered_with_no_tax( 50 );
		$this->press_add_items( $dearer, $this->create_priced_product( 300, 'reduced-rate' ) );
		$dearer = $this->press_button( 'add_order_fee', $dearer, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 10.57, 480.57, $dearer );
		$this->assert_marked( true, $dearer );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 300 reduced-rate' ) ), $this->tax_notes( $dearer ) );

		// The $300 line is two of $150: its unit price counts, not its amount.
		$dearer   = $this->order_with_a_line_answered_with_no_tax( 300 );
		$items    = $dearer->get_items();
		$two_of_a = end( $items );
		$two_of_a->set_quantity( 2 );
		$two_of_a->save();
		$this->press_add_items( $dearer, $this->create_priced_product( 200, 'reduced-rate' ) );
		$dearer = $this->press_button( 'add_order_fee', $dearer, array( 'amount' => '20' ) );
		$this->assert_marked( true, $dearer );

		$marked = $this->order_with_a_line_answered_with_no_tax( 40 );
		$marked->update_meta_data( '_wc_connect_taxjar_lookup_unanswered', (string) $marked->get_id() );
		$marked->save();
		$this->press_add_items( $marked, $this->create_priced_product( 40, 'reduced-rate' ) );
		$marked = $this->press_button( 'add_order_fee', $marked, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 10.57, 210.57, $marked );
		$this->assert_marked( true, $marked );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 40 reduced-rate' ) ), $this->tax_notes( $marked ) );

		$refused      = $this->order_with_a_line_answered_with_no_tax( 40 );
		$this->taxjar = 'not_found';
		$this->press_add_items( $refused, $this->create_priced_product( 40, 'reduced-rate' ) );
		$refused = $this->press_button( 'calc_line_taxes', $refused );
		$this->assert_marked( true, $refused );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 40 reduced-rate' ) ), $this->tax_notes( $refused ) );
	}

	/**
	 * @testdox An untaxed line that had no amount, is not taxable, or was moved to the class, says nothing about the class: a new line in it is still named.
	 */
	public function test_free_not_taxable_or_moved_line_does_not_make_its_class_untaxed() {
		$free = $this->order_with_a_line_answered_with_no_tax( 0 );
		$this->press_add_items( $free, $this->create_priced_product( 40, 'reduced-rate' ) );
		$free = $this->press_button( 'add_order_fee', $free, array( 'amount' => '20' ) );
		$this->assert_marked( true, $free );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 40 reduced-rate' ) ), $this->tax_notes( $free ) );

		$not_taxable = $this->order_with_a_line_answered_with_no_tax( 40 );
		$items       = $not_taxable->get_items();
		$item        = end( $items );
		$product     = $item->get_product();
		$product->set_tax_status( 'none' );
		$product->save();
		$this->assertSame( 'none', wc_get_order( $not_taxable->get_id() )->get_item( $item->get_id() )->get_tax_status() );
		$this->press_add_items( $not_taxable, $this->create_priced_product( 30, 'reduced-rate' ) );
		$not_taxable = $this->press_button( 'add_order_fee', $not_taxable, array( 'amount' => '20' ) );
		$this->assert_marked( true, $not_taxable );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 30 reduced-rate' ) ), $this->tax_notes( $not_taxable ) );

		$moved = $this->order_at_881( array( array( 100, '' ), array( 50, '' ) ), 'answer', true );
		$items = $moved->get_items();
		$item  = end( $items );
		$item->set_taxes( false );
		$item->save();
		$moved->update_taxes();
		$moved->calculate_totals( false );
		$this->press_add_items( $moved, $this->create_priced_product( 40, 'reduced-rate' ) );
		$moved = wc_get_order( $moved->get_id() );
		$moved = $this->press_save( $moved, array_merge( $this->order_screen_form( $moved ), array( 'order_item_tax_class' => array( $item->get_id() => 'reduced-rate' ) ) ) );
		$this->assertSame( 'reduced-rate', $moved->get_item( $item->get_id() )->get_tax_class() );
		$moved = $this->press_button( 'add_order_fee', $moved, array( 'amount' => '20' ) );
		$this->assert_marked( true, $moved );
		$this->assertStringContainsString( 'Product 40 reduced-rate', $this->tax_notes( $moved )[0] );
	}

	/**
	 * @testdox When the order was charged nothing in one class, a cheaper new product in another class with no rate, and a cheaper new fee in the same class, are still named.
	 */
	public function test_untaxed_line_says_nothing_about_another_class_or_a_fee() {
		if ( ! in_array( 'clothing-20010', WC_Tax::get_tax_class_slugs(), true ) ) {
			WC_Tax::create_tax_class( 'Clothing 20010', 'clothing-20010' );
		}
		$order = $this->order_with_a_line_answered_with_no_tax( 40 );
		$this->press_add_items( $order, $this->create_priced_product( 30, 'clothing-20010' ) );
		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 10.57, 200.57, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::no_recorded_rate_note( 'Product 30 clothing-20010' ) ), $this->tax_notes( $order ) );

		// The order was charged nothing in the Standard class, which the new fee is in.
		$order    = $this->order_at_881( array( array( 100, 'reduced-rate' ), array( 40, '' ) ), 'answer', true );
		$items    = $order->get_items();
		$standard = end( $items );
		$standard->set_taxes( false );
		$standard->save();
		$order->update_taxes();
		$order->calculate_totals( false );
		$this->delete_saved_rates_of_class( '' );
		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );
		$this->assert_tax_and_total( 8.81, 168.81, $order );
		$this->assert_marked( true, $order );
		$this->assertSame( array( self::no_recorded_rate_note( '$20.00 fee' ) ), $this->tax_notes( $order ) );
	}

	/**
	 * A line TaxJar answered with no tax, and a new line of its class. The stored total of
	 * the first is rounded to the store's decimals.
	 *
	 * @return array
	 */
	public function provide_unit_prices() {
		return array(
			// Decimals, quantity and total of the untaxed line, quantity and price of the new one, whether it is named.
			'1 and 3 at 64.99'               => array( 2, 1, 64.99, 3, 64.99, false ),
			'1 and 3 at 9.95'                => array( 2, 1, 9.95, 3, 9.95, false ),
			'3 and 1 at 64.99'               => array( 2, 3, 194.97, 1, 64.99, false ),
			'1 and 1, a cent more'           => array( 2, 1, 64.99, 1, 65, true ),
			'1 and 3, a cent more each'      => array( 2, 1, 64.99, 3, 65, true ),
			'3 and 1, a cent more'           => array( 2, 3, 29.85, 1, 9.96, true ),
			'3 and 3, a cent more each'      => array( 2, 3, 29.85, 3, 9.96, true ),
			'rounded total'                  => array( 2, 3, 10, 1, 3.334, false ),
			'rounded total, 3 and 3'         => array( 2, 3, 10, 3, 3.334, false ),
			'rounded total, no decimals'     => array( 0, 3, 100, 1, 33.4, false ),
			'no decimals, one more'          => array( 0, 1, 33, 1, 34, true ),
			'rounded total, 3 decimals'      => array( 3, 3, 10, 1, 3.3334, false ),
			'3 decimals, a thousandth more'  => array( 3, 1, 3.333, 1, 3.334, true ),
		);
	}

	/**
	 * @testdox A new line in a class the order was charged nothing in is named only when it costs more per unit, not when a line total was rounded.
	 *
	 * @dataProvider provide_unit_prices
	 *
	 * @param int   $decimals     The store's price decimals.
	 * @param int   $exempt_qty   Quantity of the untaxed line.
	 * @param float $exempt_total Its total.
	 * @param int   $new_qty      Quantity of the new line.
	 * @param float $new_price    Its unit price.
	 * @param bool  $is_named     Whether a note names it.
	 */
	public function test_unit_price_comparison_allows_for_rounded_totals( $decimals, $exempt_qty, $exempt_total, $new_qty, $new_price, $is_named ) {
		update_option( 'woocommerce_price_num_decimals', $decimals );
		$order  = $this->order_with_a_line_answered_with_no_tax( $exempt_total );
		$items  = $order->get_items();
		$exempt = end( $items );
		$exempt->set_quantity( $exempt_qty );
		$exempt->save();
		$product = $this->create_priced_product( $new_price, 'reduced-rate' );
		$data    = array(
			array(
				'id'  => $product->get_id(),
				'qty' => $new_qty,
			),
		);
		$order   = $this->press_button( 'add_order_item', $order, array( 'data' => $data ) );

		$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );

		$this->assertSame( $is_named ? array( self::no_recorded_rate_note( $product->get_name() ) ) : array(), $this->tax_notes( $order ) );
		$this->assert_marked( $is_named, $order );
	}

	/**
	 * @testdox When the edit keeps the order's tax, a new line in a class the order was charged nothing in is not named either, and the order is marked as before. A dearer one is named.
	 */
	public function test_kept_tax_does_not_name_a_new_line_in_a_class_answered_with_no_tax() {
		foreach ( array( 40, 41 ) as $price ) {
			$order = $this->order_with_a_line_answered_with_no_tax( 40 );
			$this->reset_rate_table();
			$this->press_add_items( $order, $this->create_priced_product( $price, 'reduced-rate' ) );

			$order = $this->press_button( 'add_order_fee', $order, array( 'amount' => '20' ) );

			$this->assert_tax_and_total( 10.57, 170.57 + $price, $order );
			$this->assert_marked( true, $order );
			$note = self::updated_note( '8.81', '10.57' );
			$this->assertSame( array( 40 === $price ? $note : $note . ' ' . self::no_recorded_rate_note( 'Product 41 reduced-rate' ) ), $this->tax_notes( $order ) );
		}
	}

	/**
	 * @testdox A VAT exempt order that some classes have no saved rates for gets no tax and no note.
	 */
	public function test_vat_exempt_order_with_some_saved_rates_is_left_alone() {
		foreach ( array( 'calc_line_taxes', 'add_order_fee' ) as $action ) {
			$order = $this->order_without_reduced_rates( array( array( 100, '' ), array( 40, 'reduced-rate' ) ) );
			$order->update_meta_data( 'is_vat_exempt', 'yes' );
			$order->save();

			$order = $this->press_button( $action, $order, array( 'amount' => '0' ) );

			$this->assert_tax_and_total( 0.0, 140.0, $order );
			$this->assertSame( array(), $this->tax_notes( $order ) );
		}
	}

	/**
	 * @testdox Shipping loses its tax when its tax class has no saved rate, and not when the saved rate says shipping is not taxed.
	 */
	public function test_shipping_without_a_saved_rate_keeps_its_tax_unless_the_rate_leaves_shipping_out() {
		global $wpdb;

		foreach ( array( 'no rate', 'rate without shipping' ) as $case ) {
			$order    = $this->order_at_881( array( array( 100, '' ), array( 40, 'reduced-rate' ), array( 50, 'reduced-rate' ) ), 'answer' );
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_id( 'flat_rate' );
			$shipping->set_total( '10' );
			$order->add_item( $shipping );
			$order->save();
			$order = $this->press_button( 'calc_line_taxes', $order );
			$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_first( $order->get_items() ) ) ) );
			$this->assert_marked( false, $order );
			$this->assertEqualsWithDelta( 0.88, (float) $order->get_shipping_tax(), 0.001, 'Shipping is taxed in the Standard class.' );

			if ( 'no rate' === $case ) {
				$this->delete_saved_rates_of_class( '' );
			} else {
				$wpdb->update( "{$wpdb->prefix}woocommerce_tax_rates", array( 'tax_rate_shipping' => 0 ), array( 'tax_rate_class' => '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			}
			$order = $this->press_button( 'remove_order_item', $order, array( 'order_item_ids' => array( array_key_last( $order->get_items() ) ) ) );

			$kept = 'no rate' === $case;
			$this->assert_tax_and_total( $kept ? 4.40 : 3.52, $kept ? 54.40 : 53.52, $order );
			$this->assert_marked( $kept, $order );
		}
	}

	/**
	 * An unpaid order TaxJar answered with no tax: a $50 T-shirt and $10 shipping, $60 in
	 * all. The store has saved City 4.875% and State 4% rates for its address, and the tax
	 * service is down.
	 *
	 * @param string $postcode The ZIP code the saved rates are for, or '' for the whole state.
	 * @return WC_Order
	 */
	private function order_answered_with_no_tax( $postcode = '80202' ) {
		$this->taxjar = 'no_tax';
		$request      = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'billing'        => self::address(),
					'shipping'       => self::address(),
					'line_items'     => array( self::one_of( $this->create_priced_product( 50, 'reduced-rate' ) ) ),
					'shipping_lines' => array(
						array(
							'method_id'    => 'flat_rate',
							'method_title' => 'Flat rate',
							'total'        => '10.00',
						),
					),
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), 'Test setup: the order is created.' );

		$this->reset_rate_table();
		$this->forget_cached_answers();
		foreach ( array( '', 'reduced-rate' ) as $tax_class ) {
			foreach ( array(
				'City Tax'  => '4.8750',
				'State Tax' => '4.0000',
			) as $name => $rate ) {
				$rate_id = WC_Tax::_insert_tax_rate(
					array(
						'tax_rate_country'  => 'US',
						'tax_rate_state'    => 'CO',
						'tax_rate'          => $rate,
						'tax_rate_name'     => $name,
						'tax_rate_priority' => 'City Tax' === $name ? 1 : 2,
						'tax_rate_compound' => 0,
						'tax_rate_shipping' => 1,
						'tax_rate_order'    => 0,
						'tax_rate_class'    => $tax_class,
					)
				);
				WC_Tax::_update_tax_rate_postcodes( $rate_id, $postcode );
			}
		}
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		$this->taxjar = 503;
		$this->start_new_request();

		$order = wc_get_order( $response->get_data()['id'] );
		$this->assert_tax_and_total( 0.0, 60.0, $order );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Test setup: TaxJar taxed none of it.' );

		return $order;
	}

	/**
	 * One of a product, as a new REST line item.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private static function one_of( WC_Product $product ) {
		return array(
			'product_id' => $product->get_id(),
			'quantity'   => 1,
		);
	}

	/**
	 * A REST body that sets the amount of an order's first line item.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $amount Its new subtotal and total.
	 * @return array
	 */
	private static function first_line_at( WC_Order $order, $amount ) {
		return array(
			'line_items' => array(
				array(
					'id'       => array_key_first( $order->get_items() ),
					'subtotal' => $amount,
					'total'    => $amount,
				),
			),
		);
	}

	/**
	 * Edit an order through the REST API in its own request.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $body  Request body.
	 * @return WC_Order The order read back.
	 */
	private function rest_update_later( WC_Order $order, array $body ) {
		$this->start_new_request();

		return $this->rest_update( wc_get_order( $order->get_id() ), $body );
	}

	/**
	 * @testdox An item added to an order TaxJar answered with no tax is taxed at the saved rates while the tax service does not answer, the other lines are not, and the next answer replaces it.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $hpos Whether orders are stored in the HPOS tables.
	 */
	public function test_item_added_to_an_order_answered_with_no_tax_gets_the_saved_rates( $hpos ) {
		$this->use_order_storage( $hpos );
		$order = $this->order_answered_with_no_tax();

		$order = $this->rest_update_later( $order, array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ) );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
		$tax_lines = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$tax_lines[ $tax_line->get_label() ] = round( (float) $tax_line->get_tax_total() + (float) $tax_line->get_shipping_tax_total(), 2 );
		}
		$this->assertSame(
			array(
				'City Tax'  => 7.31,
				'State Tax' => 6.0,
			),
			$tax_lines
		);
		$this->assertSame( array(), array_filter( current( $order->get_items() )->get_taxes()['total'] ), 'TaxJar answered for the T-shirt: no tax.' );
		$this->assertStringStartsWith( 'Tax could not be calculated for this order', $this->tax_notes( $order )[0] );

		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 13.31, 223.31, $order );

		$this->start_new_request();
		$this->taxjar = 'no_tax';
		$order        = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 0.0, 210.0, $order );
		$this->assert_marked( false, $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'The answer covers every line.' );
	}

	/**
	 * Edits of an order answered with no tax that are taken back, each a list of steps for
	 * edit_order_answered_with_no_tax().
	 *
	 * @return array
	 */
	public function provide_edits_taken_back() {
		return array(
			'lowered and back'        => array(
				array(
					'40.00' => 0.0,
					'50.00' => 0.0,
				),
			),
			'raised and back'         => array(
				array(
					'60.00' => 5.33,
					'50.00' => 0.0,
				),
			),
			'raised twice, then back' => array(
				array(
					'60.00' => 5.33,
					'70.00' => 6.21,
					'50.00' => 0.0,
				),
			),
		);
	}

	/**
	 * @testdox While the tax service does not answer, a line is compared with the amount TaxJar answered for, not with the last save.
	 *
	 * @dataProvider provide_edits_taken_back
	 *
	 * @param array<string, float> $steps The tax expected, by the amount set on the T-shirt.
	 */
	public function test_line_is_compared_with_the_amount_answered_with_no_tax( $steps ) {
		$order = $this->order_answered_with_no_tax();

		foreach ( $steps as $amount => $tax ) {
			$order = $this->rest_update_later( $order, self::first_line_at( $order, $amount ) );
			$this->assert_tax_and_total( $tax, (float) $amount + 10 + $tax, $order );
		}
	}

	/**
	 * @testdox A coupon sent again, or applied and removed, during an outage leaves an order answered with no tax at no tax.
	 */
	public function test_coupon_edits_keep_an_order_answered_with_no_tax_at_no_tax() {
		$this->create_ten_dollar_coupon();
		$coupon = array( 'coupon_lines' => array( array( 'code' => 'ten-off' ) ) );
		$order  = $this->order_answered_with_no_tax();

		foreach ( array( 'applied', 'sent again' ) as $step ) {
			$order = $this->rest_update_later( $order, $coupon );
			$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, $step );
		}

		$order = $this->rest_update_later( $order, array( 'coupon_lines' => array() ) );
		$this->assert_tax_and_total( 0.0, 60.0, $order );
	}

	/**
	 * @testdox A product taken off an order answered with no tax and added again during an outage is not taxed; it is when it costs more.
	 */
	public function test_product_added_again_to_an_order_answered_with_no_tax_is_not_taxed() {
		$order    = $this->order_answered_with_no_tax();
		$shirt    = current( $order->get_items() )->get_product();
		$add      = array( 'line_items' => array( self::one_of( $shirt ) ) );
		$take_off = static function ( WC_Order $order ) {
			return array(
				'line_items' => array(
					array(
						'id'       => array_key_first( $order->get_items() ),
						'quantity' => 0,
					),
				),
			);
		};

		$order = $this->rest_update_later( $order, $take_off( $order ) );
		$order = $this->rest_update_later( $order, $add );
		$this->assert_tax_and_total( 0.0, 60.0, $order );

		$shirt->set_regular_price( '80' );
		$shirt->save();
		$order = $this->rest_update_later( $order, $take_off( $order ) );
		$order = $this->rest_update_later( $order, $add );
		$this->assert_tax_and_total( 7.10, 97.10, $order );
	}

	/**
	 * @testdox A new address taxes every line of an order answered with no tax at the saved rates during an outage, and the old address again gives no tax.
	 */
	public function test_new_address_taxes_an_order_answered_with_no_tax_until_it_is_changed_back() {
		$order       = $this->order_answered_with_no_tax( '' );
		$new_address = array_merge( self::address(), array( 'postcode' => '80203' ) );

		foreach ( array(
			'5.33' => $new_address,
			'0.00' => self::address(),
		) as $tax => $address ) {
			$order = $this->rest_update_later(
				$order,
				array(
					'billing'  => $address,
					'shipping' => $address,
				)
			);
			$this->assert_tax_and_total( (float) $tax, 60 + (float) $tax, $order );
		}
	}

	/**
	 * @testdox A discount fee takes off only the tax of the added item, on an order answered with no tax.
	 */
	public function test_discount_fee_beside_an_added_item_on_an_order_answered_with_no_tax() {
		$order = $this->rest_update_later(
			$this->order_answered_with_no_tax(),
			array(
				'line_items' => array( self::one_of( $this->create_priced_product( 150 ) ) ),
				'fee_lines'  => array(
					array(
						'name'  => 'Discount',
						'total' => '-20.00',
					),
				),
			)
		);

		// $13.31 on the $150 item, less its share of the $20: 150 of 210.
		$this->assert_tax_and_total( 12.04, 202.04, $order );
	}

	/**
	 * @testdox Recalculate and a later edit in the same outage keep the saved rates' tax of an item added to an order answered with no tax, once no saved rate is left.
	 */
	public function test_recalculate_keeps_the_tax_of_an_item_added_to_an_order_answered_with_no_tax() {
		$order = $this->rest_update_later( $this->order_answered_with_no_tax(), array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ) );
		$this->reset_rate_table();

		$this->start_new_request();
		$order = $this->press_recalculate( $order, $this->order_screen_form( $order ) );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_no_tax_charged' ), 'What TaxJar answered for is not known any more.' );

		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
	}

	/**
	 * @testdox While the tax service answers, an edit that changes the tax of an order answered with no tax asks once, another edit asks nothing, and no edits are stored.
	 *
	 * @dataProvider provide_no_tax_or_tax
	 *
	 * @param string $service 'no_tax' or 'answer': what the tax service answers.
	 * @param float  $tax     The tax of the order with the jacket.
	 */
	public function test_answered_edits_of_an_order_answered_with_no_tax_ask_once_and_store_nothing( $service, $tax ) {
		$order        = $this->order_answered_with_no_tax();
		$this->taxjar = $service;
		$record       = 'no_tax' === $service ? 'yes' : '';
		$steps        = array(
			array( array( 'billing' => array( 'first_name' => 'Ann' ) ), 0, 0.0, 60.0, 'yes' ),
			array( array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ), 1, $tax, 210.0, $record ),
			array( array( 'billing' => array( 'first_name' => 'Bea' ) ), 0, $tax, 210.0, $record ),
		);

		foreach ( $steps as list( $body, $lookups, $step_tax, $net, $step_record ) ) {
			$before = $this->lookups;
			$order  = $this->rest_update_later( $order, $body );
			$this->assertSame( $lookups, $this->lookups - $before, 'Lookups' );
			$this->assert_tax_and_total( $step_tax, $net + $step_tax, $order );
			$this->assertSame( $step_record, $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ) );
			$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
			$this->assert_marked( false, $order );
		}
	}

	/**
	 * What the tax service answers, and the tax of a $210 order then.
	 *
	 * @return array
	 */
	public function provide_no_tax_or_tax() {
		return array(
			'no tax' => array( 'no_tax', 0.0 ),
			'6%'     => array( 'answer', 12.60 ),
		);
	}

	/**
	 * An order answered with no tax to which a $150 item was added during the outage: the
	 * saved rates tax only that item, $13.31. Then the next request.
	 *
	 * @param array $more Optional: more REST fields of the edit.
	 * @return WC_Order
	 */
	private function order_with_a_taxed_item_added( array $more = array() ) {
		$order = $this->rest_update_later( $this->order_answered_with_no_tax(), array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ) + $more );
		$this->start_new_request();

		return $order;
	}

	/**
	 * Save an order's lines on the order screen with a tax typed on one of them, all of it
	 * in the first tax row.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id The line.
	 * @param string   $tax     The tax typed.
	 * @return WC_Order The order read back.
	 */
	private function press_save_with_typed_tax( WC_Order $order, $item_id, $tax ) {
		$form = $this->order_screen_form( $order );
		foreach ( array( 'line_tax', 'line_subtotal_tax' ) as $field ) {
			$rate_ids                   = array_keys( $form[ $field ][ $item_id ] );
			$form[ $field ][ $item_id ] = array( $rate_ids[0] => $tax ) + array_fill_keys( $rate_ids, '' );
		}

		return $this->press_save( $order, $form );
	}

	/**
	 * Order screen edits of an order with a taxed item added during an outage. The tax each
	 * leaves, then the tax after a REST edit of the name, one that lowers the $50 line to
	 * $40, and one that raises it back.
	 *
	 * @return array
	 */
	public function provide_order_screen_edits_after_an_added_item() {
		return array(
			'Save, tax typed on the $50 line'   => array( 'save', array( 17.75, 17.75, 15.26, 15.75 ) ),
			'Save, tax typed on the added item' => array( 'save_added', array( 9.0, 9.0, 9.0, 9.0 ) ),
			'Update, nothing edited'            => array( 'update', array( 13.31, 13.31, 13.31, 13.31 ) ),
			'Update, new address'               => array( 'update_address', array( 13.31, 13.31, 13.31, 13.31 ) ),
			'Recalculate'                       => array( 'calc_line_taxes', array( 18.64, 18.64, 17.75, 18.64 ) ),
			'Add item(s)'                       => array( 'add_item', array( 13.31, 13.31, 13.31, 13.31 ) ),
			'delete a line'                     => array( 'remove_order_item', array( 5.33, 5.33, 4.44, 5.33 ) ),
			// WooCommerce keeps the order's tax total when a row is deleted.
			'delete a tax row'                  => array( 'remove_order_tax', array( 13.31, 13.31, 13.31, 13.31 ) ),
			'delete all tax rows'               => array( 'remove_all_taxes', array( 13.31, 0.0, 0.0, 0.0 ) ),
			'Add fee'                           => array( 'add_order_fee', array( 20.42, 20.42, 19.53, 20.42 ) ),
			'apply a coupon'                    => array( 'add_coupon_discount', array( 17.75, 17.75, 17.31, 18.20 ) ),
			'remove a coupon'                   => array( 'remove_order_coupon', array( 18.64, 18.64, 17.75, 18.64 ) ),
		);
	}

	/**
	 * Edit an order with a taxed item added on the order screen.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $edit  An edit of provide_order_screen_edits_after_an_added_item().
	 * @return WC_Order The order read back.
	 */
	private function edit_on_the_order_screen( WC_Order $order, $edit ) {
		$item_ids = array_keys( $order->get_items() );
		$tax_ids  = array_keys( $order->get_taxes() );

		switch ( $edit ) {
			case 'save':
				return $this->press_save_with_typed_tax( $order, $item_ids[0], '4.44' );
			case 'save_added':
				return $this->press_save_with_typed_tax( $order, $item_ids[1], '9.00' );
			case 'update':
				return $this->press_update( $order, $this->order_screen_form( $order ) );
			case 'update_address':
				$props = array(
					'billing_postcode'  => '80203',
					'shipping_postcode' => '80203',
				);
				return $this->press_update( $order, $this->order_screen_form( $order ), $props );
			case 'add_item':
				$this->press_add_items( $order, $this->create_priced_product( 150, 'reduced-rate' ) );
				return wc_get_order( $order->get_id() );
			case 'remove_all_taxes':
				$this->press_button( 'remove_order_tax', $order, array( 'rate_id' => $tax_ids[0] ) );
				return $this->press_button( 'remove_order_tax', $order, array( 'rate_id' => $tax_ids[1] ) );
		}

		$post = array(
			'order_item_ids' => array( $item_ids[1] ),
			'rate_id'        => $tax_ids[0],
			'amount'         => '20',
			'coupon'         => 'ten-off',
		);

		return $this->press_button( $edit, $order, $post );
	}

	/**
	 * @testdox After an order screen edit, an order answered with no tax is taxed as one without that record, and stays at no tax once all its tax is deleted.
	 *
	 * @dataProvider provide_order_screen_edits_after_an_added_item
	 *
	 * @param string  $edit  The order screen edit.
	 * @param float[] $taxes The tax after it, and after each later edit.
	 */
	public function test_order_screen_tax_outlasts_a_no_tax_record( $edit, array $taxes ) {
		$this->create_ten_dollar_coupon();
		$order = $this->order_with_a_taxed_item_added( 'remove_order_coupon' === $edit ? array( 'coupon_lines' => array( array( 'code' => 'ten-off' ) ) ) : array() );
		$order = $this->edit_on_the_order_screen( $order, $edit );
		$this->assertEqualsWithDelta( $taxes[0], (float) $order->get_total_tax(), 0.001, 'The order screen' );

		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );
		$this->assertEqualsWithDelta( $taxes[1], (float) $order->get_total_tax(), 0.001, 'Renamed' );

		$order = $this->rest_update_later( $order, self::first_line_at( $order, '40.00' ) );
		$this->assertEqualsWithDelta( $taxes[2], (float) $order->get_total_tax(), 0.001, 'Lowered' );

		$order = $this->rest_update_later( $order, self::first_line_at( $order, '50.00' ) );
		$this->assertEqualsWithDelta( $taxes[3], (float) $order->get_total_tax(), 0.001, 'Raised back' );

		$this->start_new_request();
		$this->show_pay_page( $order );
		$this->assertEqualsWithDelta( $taxes[3], (float) wc_get_order( $order->get_id() )->get_total_tax(), 0.001, 'The payment page' );
	}

	/**
	 * @testdox An item added during an outage, taken off and added again is the only one taxed, on an order answered with no tax.
	 */
	public function test_added_item_taken_off_and_added_again_is_the_only_one_taxed() {
		$order    = $this->order_with_a_taxed_item_added();
		$item_ids = array_keys( $order->get_items() );
		$added    = $order->get_item( $item_ids[1] )->get_product();

		$order = $this->rest_update_later(
			$order,
			array(
				'line_items' => array(
					array(
						'id'       => $item_ids[1],
						'quantity' => 0,
					),
				),
			)
		);
		$this->assert_tax_and_total( 0.0, 60.0, $order );

		$order = $this->rest_update_later( $order, array( 'line_items' => array( self::one_of( $added ) ) ) );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
	}

	/**
	 * @testdox A line of an order answered with no tax that moves to another tax class during an outage is taxed at the saved rates, until it is moved back.
	 */
	public function test_line_answered_with_no_tax_is_taxed_in_another_tax_class_until_it_is_moved_back() {
		$order = $this->order_answered_with_no_tax();

		foreach ( array(
			''             => 4.44,
			'reduced-rate' => 0.0,
		) as $tax_class => $tax ) {
			$line  = array(
				'id'        => array_key_first( $order->get_items() ),
				'tax_class' => $tax_class,
			);
			$order = $this->rest_update_later( $order, array( 'line_items' => array( $line ) ) );
			$this->assert_tax_and_total( $tax, 60 + $tax, $order );
		}
	}

	/**
	 * @testdox An item taxed during an outage and then raised keeps the rates saved on the order, also when the store's saved rates are other ones now.
	 */
	public function test_added_item_raised_later_keeps_the_rates_saved_on_the_order() {
		$order = $this->order_with_a_taxed_item_added();
		foreach ( WC_Tax::get_rates_for_tax_class( 'reduced-rate' ) as $rate ) {
			WC_Tax::_update_tax_rate( $rate->tax_rate_id, array( 'tax_rate' => '7.4375' ) );
		}

		$line  = array(
			'id'       => array_key_last( $order->get_items() ),
			'subtotal' => '160.00',
			'total'    => '160.00',
		);
		$order = $this->rest_update_later( $order, array( 'line_items' => array( $line ) ) );
		$this->assert_tax_and_total( 14.20, 234.20, $order );
	}

	/**
	 * Order screen edits made between two REST edits, and the tax and the net total after
	 * the second one.
	 *
	 * @return array
	 */
	public function provide_order_screen_edits_between_rest_edits() {
		return array(
			'Save, line raised'   => array( 'raise', 5.33, 68.0 ),
			'Add item(s)'         => array( 'add_item', 13.31, 208.0 ),
			'Update, new address' => array( 'update_address', 5.15, 58.0 ),
		);
	}

	/**
	 * @testdox An order screen edit between two REST edits of an order answered with no tax, all during an outage, is taxed at the saved rates by the second one.
	 *
	 * @dataProvider provide_order_screen_edits_between_rest_edits
	 *
	 * @param string $edit The edit.
	 * @param float  $tax  The tax expected.
	 * @param float  $net  The order's total without it.
	 */
	public function test_order_screen_edit_between_unanswered_rest_edits_is_taxed( $edit, $tax, $net ) {
		$order    = $this->order_answered_with_no_tax( '' );
		$shipping = array(
			'shipping_lines' => array(
				array(
					'id'    => array_key_first( $order->get_shipping_methods() ),
					'total' => '8.00',
				),
			),
		);
		$order    = $this->rest_update_later( $order, $shipping );
		$this->assert_tax_and_total( 0.0, 58.0, $order );

		if ( 'raise' === $edit ) {
			$edits = array( array_key_first( $order->get_items() ) => array( 'total' => '60' ) );
			$order = $this->press_save( $order, $this->order_screen_form( $order, $edits ) );
		} else {
			$order = $this->edit_on_the_order_screen( $order, $edit );
		}
		$this->assertEqualsWithDelta( 0.0, (float) $order->get_total_tax(), 0.001, 'The order screen asks and taxes nothing' );

		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( $tax, $net + $tax, $order );
	}

	/**
	 * @testdox Save or Update with no line, tax or address changed does not count as an edit of an order answered with no tax.
	 */
	public function test_save_without_a_change_keeps_what_was_answered_with_no_tax() {
		$new_address = array_merge( self::address(), array( 'postcode' => '80203' ) );
		foreach ( array( 'press_save', 'press_update' ) as $press ) {
			$order = $this->order_answered_with_no_tax( '' );
			$order = $this->rest_update_later( $order, self::first_line_at( $order, '60.00' ) );
			$this->assert_tax_and_total( 5.33, 75.33, $order );

			$this->start_new_request();
			$order = $this->$press( $order, $this->order_screen_form( $order ) );
			$order = $this->rest_update_later( $order, self::first_line_at( $order, '50.00' ) );
			$this->assert_tax_and_total( 0.0, 60.0, $order );

			foreach ( array(
				'5.33' => $new_address,
				'0.00' => self::address(),
			) as $tax => $address ) {
				$order = $this->$press( $order, $this->order_screen_form( $order ) );
				$order = $this->rest_update_later(
					$order,
					array(
						'billing'  => $address,
						'shipping' => $address,
					)
				);
				$this->assert_tax_and_total( (float) $tax, 60 + (float) $tax, $order );
			}
		}
	}

	/**
	 * @testdox A fee added to a renewal while it is created is taxed on top of the tax copied with it, and the order tax is the sum of its lines.
	 */
	public function test_fee_added_to_a_new_renewal_is_taxed_beside_the_copied_tax() {
		$source = $this->order_with_a_taxed_item_added();
		$add    = static function ( WC_Order $renewal ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_props(
				array(
					'name'      => 'Gift wrap',
					'total'     => '20',
					'tax_class' => 'reduced-rate',
				)
			);
			$renewal->add_item( $fee );
			$renewal->calculate_totals();
			return $renewal;
		};
		add_filter( 'wcs_renewal_order_created', $add, 5 );
		$renewal = $this->create_renewal( $source );
		remove_filter( 'wcs_renewal_order_created', $add, 5 );

		$line_taxes = 0.0;
		foreach ( $renewal->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$line_taxes += (float) $item->get_total_tax();
		}
		$this->assertEqualsWithDelta( 15.09, $line_taxes, 0.01, 'The lines' );
		$this->assert_tax_and_total( 15.09, 235.09, $renewal );
	}

	/**
	 * @testdox A renewal made during the outage, and a later edit of it, has the tax of its subscription, whose lines the tax service had answered with no tax.
	 *
	 * @dataProvider provide_edits_before_a_renewal
	 *
	 * @param bool  $adds_item Whether the edit before it adds a $150 item, or lowers a line.
	 * @param float $tax       The tax of the subscription.
	 */
	public function test_renewal_has_the_tax_of_a_subscription_answered_with_no_tax( $adds_item, $tax ) {
		$source = $this->order_answered_with_no_tax();
		$source = $this->rest_update_later(
			$source,
			array(
				'shipping_lines' => array(
					array(
						'id'        => array_key_first( $source->get_items( 'shipping' ) ),
						'method_id' => null,
					),
				),
			)
		);
		$source = $this->rest_update_later( $source, $adds_item ? array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ) : self::first_line_at( $source, '40.00' ) );
		$this->assertEqualsWithDelta( $tax, (float) $source->get_total_tax(), 0.001, 'The subscription' );

		$this->start_new_request();
		$renewal = $this->create_renewal( $source );
		$this->assertEqualsWithDelta( $tax, (float) $renewal->get_total_tax(), 0.001, 'The renewal' );
		$this->assertEqualsWithDelta( (float) $source->get_total(), (float) $renewal->get_total(), 0.001, 'Its total' );
		$this->assertEqualsWithDelta( $tax, (float) wc_get_order( $source->get_id() )->get_total_tax(), 0.001, 'The subscription after it' );

		$this->start_new_request();
		$renewal = $this->rest_rename_customer( $renewal );
		$this->assertEqualsWithDelta( $tax, (float) $renewal->get_total_tax(), 0.001, 'The renewal, edited' );
	}

	/**
	 * Edits before a renewal, and the tax they leave.
	 *
	 * @return array
	 */
	public function provide_edits_before_a_renewal() {
		return array(
			'a line lowered' => array( false, 0.0 ),
			'an item added'  => array( true, 13.31 ),
		);
	}

	/**
	 * @testdox An order copied without a lookup from one with a taxed item added keeps that tax through its own unanswered edit.
	 */
	public function test_copied_no_tax_record_beside_tax_does_not_untax_the_copy() {
		$source = $this->order_with_a_taxed_item_added();
		$copy   = wc_create_order();
		$copy->set_address( self::address(), 'billing' );
		$copy->set_address( self::address(), 'shipping' );
		foreach ( $source->get_items( array( 'line_item', 'shipping', 'tax' ) ) as $item ) {
			$item = clone $item;
			$item->set_id( 0 );
			$copy->add_item( $item );
		}
		foreach ( $source->get_meta_data() as $meta ) {
			$copy->update_meta_data( $meta->key, $meta->value );
		}
		$copy->set_cart_tax( $source->get_cart_tax() );
		$copy->set_total( $source->get_total() );
		$copy->save();

		$copy = $this->rest_update_later(
			$copy,
			array(
				'fee_lines' => array(
					array(
						'name'       => 'Gift wrap',
						'total'      => '20.00',
						'tax_status' => 'none',
					),
				),
			)
		);
		$this->assertEqualsWithDelta( 13.31, (float) $copy->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox An address refused after an outage follows the same rule as no answer: the line raised and set back is not taxed, and the record stays with the stored edits.
	 */
	public function test_refusal_after_an_outage_compares_with_the_amount_answered_with_no_tax() {
		$order = $this->order_answered_with_no_tax();
		$order = $this->rest_update_later( $order, self::first_line_at( $order, '60.00' ) );
		$this->assert_tax_and_total( 5.33, 75.33, $order );

		$this->taxjar = 'zip_not_in_state';
		foreach ( array(
			'50.00' => 0.0,
			'60.00' => 5.33,
		) as $amount => $tax ) {
			$order = $this->rest_update_later( $order, self::first_line_at( $order, $amount ) );
			$this->assert_tax_and_total( $tax, (float) $amount + 10 + $tax, $order );
			$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ) );
			$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
		}

		$this->start_new_request();
		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 5.33, 75.33, $order );
	}

	/**
	 * @testdox An address refused for the first edit of an order answered with no tax keeps it at no tax.
	 */
	public function test_refusal_without_stored_edits_keeps_no_tax() {
		$order        = $this->order_answered_with_no_tax();
		$this->taxjar = 'zip_not_in_state';
		$order        = $this->rest_update_later( $order, self::first_line_at( $order, '60.00' ) );

		$this->assert_tax_and_total( 0.0, 70.0, $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
	}

	/**
	 * @testdox Recalculate without saved rates keeps the tax of a shipping line added through the REST API during the outage.
	 */
	public function test_recalculate_keeps_the_tax_of_shipping_added_to_an_order_answered_with_no_tax() {
		$order = $this->rest_update_later(
			$this->order_answered_with_no_tax(),
			array(
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Express',
						'total'        => '20.00',
					),
				),
			)
		);
		$this->assert_tax_and_total( 1.78, 81.78, $order );

		$this->reset_rate_table();
		$order = $this->press_button( 'calc_line_taxes', $order );
		$this->assert_tax_and_total( 1.78, 81.78, $order );
	}

	/**
	 * A tax class whose saved rates are missing, an edit, and the tax then of an order with
	 * a $150 item in the reduced class ($13.31) and a $10 Standard item ($0.89) added.
	 *
	 * @return array
	 */
	public function provide_edits_with_rates_missing_for_a_class() {
		return array(
			'Standard, new address' => array( '', 'address', 18.64 ),
			'Standard, lowered'     => array( '', 'lower', 14.20 ),
			'Standard, raised'      => array( '', 'raise', 15.09 ),
			'Standard, renamed'     => array( '', 'rename', 14.20 ),
			'Standard, pay page'    => array( '', 'pay', 14.20 ),
			'reduced, new address'  => array( 'reduced-rate', 'address', 15.09 ),
			'reduced, lowered'      => array( 'reduced-rate', 'lower', 14.20 ),
			'reduced, raised'       => array( 'reduced-rate', 'raise', 15.09 ),
			'reduced, renamed'      => array( 'reduced-rate', 'rename', 14.20 ),
			'reduced, pay page'     => array( 'reduced-rate', 'pay', 14.20 ),
		);
	}

	/**
	 * @testdox An added item whose tax class has no saved rate any more is taxed as on an order without the "no tax charged" record.
	 *
	 * @dataProvider provide_edits_with_rates_missing_for_a_class
	 *
	 * @param string $tax_class The class without rates.
	 * @param string $edit      The edit.
	 * @param float  $tax       The order's tax after it.
	 */
	public function test_added_items_keep_their_tax_when_a_class_has_no_saved_rate( $tax_class, $edit, $tax ) {
		$added = array();
		foreach ( array( true, false ) as $has_record ) {
			$order = $this->order_answered_with_no_tax( '' );
			$items = array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ), self::one_of( $this->create_priced_product( 10 ) ) );
			$order = $this->rest_update_later( $order, array( 'line_items' => $items ) );
			$this->assertEqualsWithDelta( 14.20, (float) $order->get_total_tax(), 0.001, 'Added' );
			if ( ! $has_record ) {
				$order->delete_meta_data( '_wc_connect_taxjar_no_tax_charged' );
				$order->delete_meta_data( '_wc_connect_taxjar_tax_base_edits' );
				$order->save();
			}
			foreach ( WC_Tax::get_rates_for_tax_class( $tax_class ) as $rate ) {
				WC_Tax::_delete_tax_rate( $rate->tax_rate_id );
			}

			$item_ids = array_keys( $order->get_items() );
			$address  = array_merge( self::address(), array( 'postcode' => '80203' ) );
			$bodies   = array(
				'address' => array(
					'billing'  => $address,
					'shipping' => $address,
				),
				'lower'   => self::first_line_at( $order, '40.00' ),
				'raise'   => array(
					'line_items' => array(
						array(
							'id'       => $item_ids[1],
							'subtotal' => '160.00',
							'total'    => '160.00',
						),
					),
				),
				'rename'  => array( 'billing' => array( 'first_name' => 'Ann' ) ),
			);
			if ( 'pay' === $edit ) {
				$this->start_new_request();
				$this->show_pay_page( $order );
				$order = wc_get_order( $order->get_id() );
			} else {
				$order = $this->rest_update_later( $order, $bodies[ $edit ] );
			}

			$lines   = array_map( array( $order, 'get_item' ), array_slice( $item_ids, 1 ) );
			$added[] = array(
				$lines[0]->get_taxes()['total'] ? wc_format_decimal( $lines[0]->get_total_tax(), 2 ) : '',
				wc_format_decimal( $lines[1]->get_total_tax(), 2 ),
			);
			if ( $has_record ) {
				$this->assert_tax_and_total( $tax, (float) $order->get_total() - (float) $order->get_total_tax() + $tax, $order );
			}
		}//end foreach
		$this->assertSame( $added[1], $added[0], 'The added lines' );
	}

	/**
	 * @testdox A tax class changed through the REST API during the outage is not taxed again by a later rename.
	 */
	public function test_new_tax_class_is_taxed_once_on_an_order_answered_with_no_tax() {
		$order   = $this->rest_update_later( $this->order_answered_with_no_tax(), array( 'line_items' => array( self::one_of( $this->create_priced_product( 150 ) ) ) ) );
		$item_id = array_key_last( $order->get_items() );
		$order   = $this->rest_update_later(
			$order,
			array(
				'line_items' => array(
					array(
						'id'        => $item_id,
						'tax_class' => 'reduced-rate',
					),
				),
			)
		);
		$this->assert_tax_and_total( 13.31, 223.31, $order );
		$this->assertSame( '', $order->get_item( $item_id )->get_meta( '_wc_connect_taxed_tax_class' ) );

		foreach ( WC_Tax::get_rates_for_tax_class( 'reduced-rate' ) as $rate ) {
			WC_Tax::_update_tax_rate( $rate->tax_rate_id, array( 'tax_rate' => '7.4375' ) );
		}
		$this->start_new_request();
		$this->assert_tax_and_total( 13.31, 223.31, $this->rest_rename_customer( $order ) );
	}

	/**
	 * Address changes, and the tax they add to an order answered with no tax.
	 *
	 * @return array
	 */
	public function provide_address_changes() {
		return array(
			'street'            => array( array( 'address_1' => '99 Other Street' ), 0.0 ),
			'city, letter case' => array( array( 'city' => 'DENVER' ), 0.0 ),
			'city, spaces'      => array( array( 'city' => ' Denver ' ), 0.0 ),
			'ZIP code, a space' => array( array( 'postcode' => '80 202' ), 0.0 ),
			// WooCommerce's rate table reads a ZIP+4 as another code.
			'ZIP+4 of the ZIP'  => array( array( 'postcode' => '80202-1234' ), 5.33 ),
			'another city'      => array( array( 'city' => 'Boulder' ), 5.33 ),
		);
	}

	/**
	 * @testdox Only another country, state, ZIP code or city taxes the lines answered with no tax, also beside a taxed item.
	 *
	 * @dataProvider provide_address_changes
	 *
	 * @param array $change The address fields changed.
	 * @param float $tax    The tax it adds.
	 */
	public function test_new_address_of_an_order_answered_with_no_tax_is_another_location( array $change, $tax ) {
		$address = array_merge( self::address(), $change );
		$body    = array(
			'billing'  => $address,
			'shipping' => $address,
		);

		$order = $this->rest_update_later( $this->order_answered_with_no_tax( '' ), $body );
		$this->assert_tax_and_total( $tax, 60 + $tax, $order );

		$items = array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) );
		$order = $this->rest_update_later( $this->order_answered_with_no_tax( '' ), $items );
		$order = $this->rest_update_later( $order, $body );
		$this->assert_tax_and_total( 13.31 + $tax, 223.31 + $tax, $order );
	}

	/**
	 * Edits of the quantity and amount of a line TaxJar answered with no tax as one item at
	 * $50, or as four at $200, each a list of quantity, amount and the tax expected.
	 *
	 * @return array
	 */
	public function provide_quantity_edits() {
		return array(
			'second one, same price'        => array( array( array( 2, '100.00', 0.0 ) ) ),
			'second one, one cent dearer'   => array( array( array( 2, '100.02', 8.88 ) ) ),
			'one cent dearer'               => array( array( array( 1, '50.01', 4.44 ) ) ),
			'three, rounded total'          => array( array( array( 3, '150.01', 0.0 ) ) ),
			'four, then one that is dearer' => array( array( array( 4, '200.00', 0.0 ), array( 1, '150.00', 13.31 ) ) ),
			'cheaper, then half as many'    => array( array( array( 2, '80.00', 0.0 ), array( 1, '80.00', 7.1 ) ) ),
		);
	}

	/**
	 * @testdox While the tax service does not answer, a line answered with no tax is taxed when one item costs more than it did then, whatever the quantity.
	 *
	 * @dataProvider provide_quantity_edits
	 *
	 * @param array $steps Quantity, amount and tax of each edit.
	 */
	public function test_line_answered_with_no_tax_is_compared_by_the_price_of_one_item( array $steps ) {
		$order = $this->order_answered_with_no_tax();

		foreach ( $steps as list( $quantity, $amount, $tax ) ) {
			$body                              = self::first_line_at( $order, $amount );
			$body['line_items'][0]['quantity'] = $quantity;

			$order = $this->rest_update_later( $order, $body );
			$this->assert_tax_and_total( $tax, (float) $amount + 10 + $tax, $order );
		}
	}

	/**
	 * Change the store's saved City Tax to 9% for every tax class, as a later request finds it.
	 */
	private function raise_saved_city_rate() {
		foreach ( array( '', 'reduced-rate' ) as $tax_class ) {
			foreach ( WC_Tax::get_rates_for_tax_class( $tax_class ) as $rate ) {
				if ( 'City Tax' === $rate->tax_rate_name ) {
					WC_Tax::_update_tax_rate( $rate->tax_rate_id, array( 'tax_rate' => '9.0000' ) );
				}
			}
		}
		// WooCommerce keeps the rates it read for the rest of the request.
		if ( class_exists( TaxRateDataStore::class ) ) {
			wc_get_container()->replace( TaxRateDataStore::class, new TaxRateDataStore() );
		}
	}

	/**
	 * The percent of each tax row of an order, by its label.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, float>
	 */
	private static function tax_row_percents( WC_Order $order ) {
		$percents = array();
		foreach ( $order->get_taxes() as $tax_line ) {
			$percents[ $tax_line->get_label() ] = (float) $tax_line->get_rate_percent();
		}

		return $percents;
	}

	/**
	 * @testdox An order with an item taxed during an outage keeps the rates saved on it when the store's saved rates change, and a later edit uses them.
	 */
	public function test_edits_keep_the_rates_saved_on_an_order_answered_with_no_tax() {
		$order    = $this->order_with_a_taxed_item_added();
		$percents = array(
			'City Tax'  => 4.875,
			'State Tax' => 4.0,
		);
		$this->raise_saved_city_rate();

		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
		$this->assertSame( $percents, self::tax_row_percents( $order ), 'Renamed' );

		$line  = array(
			'id'       => array_key_last( $order->get_items() ),
			'quantity' => 2,
			'subtotal' => '300.00',
			'total'    => '300.00',
		);
		$order = $this->rest_update_later( $order, array( 'line_items' => array( $line ) ) );
		$this->assert_tax_and_total( 26.63, 386.63, $order );
		$this->assertSame( $percents, self::tax_row_percents( $order ), 'A second one' );
	}

	/**
	 * @testdox An order with an item taxed during an outage keeps the names of the rates saved on it when the store renames and changes them.
	 */
	public function test_edits_keep_the_names_of_the_rates_saved_on_the_order() {
		$order  = $this->order_with_a_taxed_item_added();
		$labels = array( 'City Tax', 'State Tax' );
		$this->assertSame( $labels, array_keys( self::tax_row_percents( $order ) ), 'Test setup' );

		$this->raise_saved_city_rate();
		foreach ( WC_Tax::get_rates_for_tax_class( 'reduced-rate' ) as $rate ) {
			WC_Tax::_update_tax_rate( $rate->tax_rate_id, array( 'tax_rate_name' => 'New ' . $rate->tax_rate_name ) );
		}

		$order = $this->rest_rename_customer( $order );
		$this->assert_tax_and_total( 13.31, 223.31, $order );
		$this->assertSame( $labels, array_keys( self::tax_row_percents( $order ) ) );
	}

	/**
	 * @testdox A renewal of a subscription with an item taxed during an outage keeps the rates saved on the subscription.
	 */
	public function test_renewal_keeps_the_rates_saved_on_the_subscription() {
		$source = $this->order_with_a_taxed_item_added();
		$this->raise_saved_city_rate();

		$renewal = $this->create_renewal( $source );
		$this->assertEqualsWithDelta( 13.31, (float) $renewal->get_total_tax(), 0.001 );
		$this->assertSame(
			array(
				'City Tax'  => 4.875,
				'State Tax' => 4.0,
			),
			self::tax_row_percents( $renewal )
		);
	}

	/**
	 * @testdox The note of an edit that uses both the rates saved on the order and the store's saved rates names the lines the store's rates were used for.
	 */
	public function test_note_names_the_lines_taxed_at_the_stores_saved_rates() {
		$order   = $this->order_answered_with_no_tax( '' );
		$order   = $this->rest_update_later( $order, array( 'line_items' => array( self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) ) ) ) );
		$items   = array_values( $order->get_items() );
		$address = array_merge( self::address(), array( 'postcode' => '80203' ) );
		foreach ( array( 'T-shirt', 'Jacket' ) as $index => $name ) {
			$items[ $index ]->set_name( $name );
			$items[ $index ]->save();
		}

		$order = $this->rest_update_later(
			$order,
			array(
				'billing'  => $address,
				'shipping' => $address,
			)
		);
		$this->assert_tax_and_total( 18.64, 228.64, $order );
		$note = $this->tax_notes( $order )[0];
		$this->assertStringContainsString( 'The tax rates already saved on the order were used instead', $note );
		$this->assertStringEndsWith( 'The store\'s saved tax rates were used for T-shirt, Flat rate.', $note );

		$line  = array(
			'id'       => $items[1]->get_id(),
			'subtotal' => '160.00',
			'total'    => '160.00',
		);
		$order = $this->rest_update_later( $order, array( 'line_items' => array( $line ) ) );
		$this->assertStringNotContainsString( 'The store\'s saved tax rates', $this->tax_notes( $order )[0], 'Only the rates on the order were used.' );
	}

	/**
	 * @testdox The note names only the item added at the store's saved rates, not the lines answered with no tax.
	 */
	public function test_note_does_not_name_the_lines_answered_with_no_tax() {
		$order = $this->order_with_a_taxed_item_added();
		$order = $this->rest_update_later( $order, array( 'line_items' => array( array( 'name' => 'Cap' ) + self::one_of( $this->create_priced_product( 20, 'reduced-rate' ) ) ) ) );

		$this->assert_tax_and_total( 15.09, 245.09, $order );
		$this->assertStringEndsWith( 'The store\'s saved tax rates were used for Cap.', $this->tax_notes( $order )[0] );
	}

	/**
	 * An order answered with no tax with only the $50 T-shirt on it, no shipping.
	 *
	 * @return WC_Order
	 */
	private function unshipped_order_answered_with_no_tax() {
		$order  = $this->order_answered_with_no_tax( '' );
		$remove = array(
			'shipping_lines' => array(
				array(
					'id'        => array_key_first( $order->get_shipping_methods() ),
					'method_id' => null,
				),
			),
		);
		// The service still answers for this edit.
		$this->taxjar = 'no_tax';
		$order        = $this->rest_update_later( $order, $remove );
		$this->forget_cached_answers();
		$this->taxjar = 503;
		$this->assert_tax_and_total( 0.0, 50.0, $order );
		$this->assertSame( 'yes', $order->get_meta( '_wc_connect_taxjar_no_tax_charged' ), 'Test setup' );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ), 'Test setup' );

		return $order;
	}

	/**
	 * @testdox The only line of an order answered with no tax is not taxed when it is taken off and added again, or set to $0 and back, during an outage; an item added then is.
	 */
	public function test_order_that_goes_to_nothing_and_back_during_an_outage_is_not_taxed() {
		$order = $this->unshipped_order_answered_with_no_tax();
		foreach ( array(
			'0.00'  => 0.0,
			'50.00' => 50.0,
		) as $amount => $total ) {
			$order = $this->rest_update_later( $order, self::first_line_at( $order, $amount ) );
			$this->assert_tax_and_total( 0.0, $total, $order );
		}

		$order  = $this->unshipped_order_answered_with_no_tax();
		$shirt  = self::one_of( current( $order->get_items() )->get_product() );
		$jacket = self::one_of( $this->create_priced_product( 150, 'reduced-rate' ) );
		foreach ( array( 'nothing stored yet', 'after an edit without an answer' ) as $step ) {
			$lines = array();
			foreach ( array_keys( $order->get_items() ) as $item_id ) {
				$lines[] = array(
					'id'       => $item_id,
					'quantity' => 0,
				);
			}
			$order = $this->rest_update_later( $order, array( 'line_items' => $lines ) );
			$this->assertCount( 0, $order->get_items(), $step );
			$this->assert_tax_and_total( 0.0, 0.0, $order );

			$order = $this->rest_update_later( $order, array( 'line_items' => array( $shirt ) ) );
			$this->assert_tax_and_total( 0.0, 50.0, $order );

			$order = $this->rest_update_later( $order, array( 'line_items' => array( $jacket ) ) );
			$this->assert_tax_and_total( 13.31, 213.31, $order );
		}
	}

	/**
	 * @testdox What was taken off an order answered with no tax while the service works is forgotten with the next answer.
	 */
	public function test_order_that_goes_to_nothing_stores_the_edit_until_the_next_answer() {
		$order        = $this->unshipped_order_answered_with_no_tax();
		$this->taxjar = 'no_tax';
		$lookups      = $this->lookups;

		$order = $this->rest_update_later( $order, self::first_line_at( $order, '0.00' ) );
		$this->assertSame( $lookups, $this->lookups, 'There is nothing to ask about.' );
		$this->assert_tax_and_total( 0.0, 0.0, $order );
		$this->assertTrue( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
		$this->assert_marked( false, $order );

		$order = $this->rest_update_later( $order, self::first_line_at( $order, '50.00' ) );
		$this->assertSame( $lookups + 1, $this->lookups );
		$this->assert_tax_and_total( 0.0, 50.0, $order );
		$this->assertFalse( $order->meta_exists( '_wc_connect_taxjar_tax_base_edits' ) );
	}
}
