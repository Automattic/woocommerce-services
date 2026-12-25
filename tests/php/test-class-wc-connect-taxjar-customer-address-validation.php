<?php
/**
 * Tests for the customer address check before a TaxJar lookup (WOOTAX-315).
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\Tax\CustomerAddressValidator;
use Automattic\WCServices\Tax\OrderTaxAddress;
use Automattic\WCServices\Tax\TaxAreaLookup;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Class WP_Test_WC_Connect_TaxJar_Customer_Address_Validation
 *
 * The store is in Denver, CO. The customer types 1000 Railroad Ave N, Dolores, CO with
 * an invented ZIP+4, 81323-2100. TaxJar's address validation knows the address as
 * 81323-9733, which is in town (WOOTAX-315's measurements). The tax lookup must send
 * the checked address; the order, and the rate rows WooCommerce looks up, keep the
 * typed one.
 */
class WP_Test_WC_Connect_TaxJar_Customer_Address_Validation extends WC_Unit_Test_Case {

	/**
	 * Integration under test.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * Requests sent to the fake proxy: path and decoded body.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * What the fake address validation answers: 'match', 'cortez' (one match in another
	 * ZIP-5), 'not_found' or 'down'.
	 *
	 * @var string
	 */
	private $validation = 'match';

	/**
	 * Whether the fake tax lookup names the town (DOLORES) only for the checked ZIP+4, and
	 * answers anything else with the county alone, as for an address outside town.
	 *
	 * @var bool
	 */
	private $town_only_at_checked_zip = false;

	/**
	 * Product used for the lines.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * The HPOS setting before use_hpos() changed it, or null when it did not.
	 *
	 * @var mixed
	 */
	private $hpos_option = null;

	/**
	 * The HPOS sync setting before use_posts_with_sync() changed it, or null when it did not.
	 *
	 * @var mixed
	 */
	private $sync_option = null;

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
	 * Enable automated taxes against a fake TaxJar, with the customer address check on.
	 */
	public function set_up() {
		parent::set_up();

		// The suite turns the check off (tests/php/bootstrap.php); these tests are about it.
		remove_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CO' );
		update_option( 'woocommerce_store_address', '1437 Bannock St' );
		update_option( 'woocommerce_store_city', 'Denver' );
		update_option( 'woocommerce_store_postcode', '80202' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, 'yes' );
		WC()->customer->set_is_vat_exempt( false );

		$this->requests                 = array();
		$this->validation               = 'match';
		$this->town_only_at_checked_zip = false;

		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_proxy' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks );
		$this->integration->init();

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 100 );
		$this->product->save();
	}

	/**
	 * Remove the fixture rows, caches and options.
	 */
	public function tear_down() {
		global $wpdb;
		remove_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );
		( new TaxAreaLookup() )->forget_all();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%tj_tax_%' OR option_name LIKE '_transient%wcs_tax_addr_%'" );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		wp_cache_flush();

		$this->product->delete( true );

		if ( null !== $this->hpos_option ) {
			update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $this->hpos_option );
			$this->hpos_option = null;
		}

		if ( null !== $this->sync_option ) {
			update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, $this->sync_option );
			$this->sync_option = null;
		}

		foreach ( array( 'woocommerce_calc_taxes', 'woocommerce_tax_based_on', 'woocommerce_store_address', 'woocommerce_store_city', 'woocommerce_store_postcode', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
	}

	/**
	 * Fake Connect proxy: address validation and tax lookups.
	 *
	 * @param string $path Proxy path.
	 * @param array  $args Request args.
	 * @return array|WP_Error
	 */
	public function fake_proxy( $path, $args ) {
		$body             = json_decode( $args['body'], true );
		$this->requests[] = array(
			'path' => $path,
			'body' => $body,
		);

		if ( 'taxjar/v2/addresses/validate' === $path ) {
			if ( 'down' === $this->validation ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}

			if ( 'not_found' === $this->validation ) {
				return self::response(
					404,
					array(
						'detail' => 'Resource can not be found',
						'status' => 404,
						'error'  => 'Not Found',
					)
				);
			}

			$match = 'cortez' === $this->validation
				? array(
					'zip'     => '81321-2924',
					'street'  => '1000 Railroad Ave N',
					'state'   => 'CO',
					'country' => 'US',
					'city'    => 'Cortez',
				)
				: array(
					'zip'     => '81323-9733',
					'street'  => '1000 Railroad Ave N',
					'state'   => 'CO',
					'country' => 'US',
					'city'    => 'Dolores',
				);

			return self::response( 200, array( 'addresses' => array( $match ) ) );
		}

		// The tax lookup: 7.3% in town (the checked ZIP+4), 6.8% in Cortez (ZIP 81321),
		// 3.3% for anything else.
		if ( '81323-9733' === $body['to_zip'] ) {
			$rate = 0.073;
		} elseif ( 0 === strpos( $body['to_zip'], '81321' ) ) {
			$rate = 0.068;
		} else {
			$rate = 0.033;
		}
		$jurisdictions = array(
			'country' => 'US',
			'state'   => 'CO',
			'county'  => 'MONTEZUMA',
			'city'    => 'DOLORES',
		);
		if ( $this->town_only_at_checked_zip && '81323-9733' !== $body['to_zip'] ) {
			unset( $jurisdictions['city'] );
		}
		$lines = array();
		foreach ( $body['line_items'] ?? array() as $line_item ) {
			$lines[] = array(
				'id'                   => $line_item['id'],
				'taxable_amount'       => (float) $line_item['unit_price'],
				'combined_tax_rate'    => $rate,
				'state_sales_tax_rate' => $rate,
			);
		}

		return self::response(
			200,
			array(
				'tax' => array(
					'rate'            => $rate,
					'has_nexus'       => true,
					'freight_taxable' => false,
					'jurisdictions'   => $jurisdictions,
					'breakdown'       => array( 'line_items' => $lines ),
				),
			)
		);
	}

	/**
	 * A response shaped like WC_Connect_API_Client::proxy_request()'s.
	 *
	 * @param int   $code HTTP status.
	 * @param array $body Body.
	 * @return array
	 */
	private static function response( $code, array $body ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => wp_json_encode( $body ),
		);
	}

	/**
	 * Requests sent to one proxy path.
	 *
	 * @param string $endpoint 'validate' or 'taxes'.
	 * @return array[] Decoded bodies.
	 */
	private function sent( $endpoint ) {
		$path = 'validate' === $endpoint ? 'taxjar/v2/addresses/validate' : 'taxjar/v2/taxes';

		return array_values( wp_list_pluck( wp_list_filter( $this->requests, array( 'path' => $path ) ), 'body' ) );
	}

	/**
	 * Look up the tax on the product at an address, as checkout does.
	 *
	 * @param array $overrides Address fields to change, in calculate_tax()'s to_* shape.
	 * @return array|false calculate_tax() result.
	 */
	private function look_up( array $overrides = array() ) {
		return $this->integration->calculate_tax(
			array_merge(
				array(
					'to_country'      => 'US',
					'to_state'        => 'CO',
					'to_zip'          => '81323-2100',
					'to_city'         => 'Dolores',
					'to_street'       => '1000 Railroad Ave N',
					'shipping_amount' => 0,
					'line_items'      => array(
						array(
							'id'               => $this->product->get_id() . '-abc-0',
							'quantity'         => 1,
							'product_tax_code' => '',
							'unit_price'       => 100.0,
							'discount'         => 0,
						),
					),
				),
				$overrides
			)
		);
	}

	/**
	 * An unpaid order to the typed address, with the product.
	 *
	 * @param string $street Street of both addresses.
	 * @return WC_Order
	 */
	private function create_order( $street = '1000 Railroad Ave N' ) {
		$address = array(
			'country'   => 'US',
			'state'     => 'CO',
			'postcode'  => '81323-2100',
			'city'      => 'Dolores',
			'address_1' => $street,
		);

		$order = wc_create_order( array( 'status' => 'on-hold' ) );
		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );
		$order->add_product( $this->product, 1 );
		$order->save();

		return $order;
	}

	/**
	 * Press Recalculate on the order screen for an order, with its saved address posted.
	 *
	 * @param WC_Order $order Order.
	 */
	private function recalculate( WC_Order $order ) {
		$saved = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; saved and restored.
		$_POST = array(
			'country'  => $order->get_shipping_country(),
			'state'    => $order->get_shipping_state(),
			'postcode' => $order->get_shipping_postcode(),
			'city'     => $order->get_shipping_city(),
			'street'   => $order->get_shipping_address_1(),
		);

		try {
			$this->integration->calculate_backend_totals( $order->get_id() );
		} finally {
			$_POST = $saved;
		}
	}

	/**
	 * Press the order screen's Recalculate button: the wp_ajax_woocommerce_calc_line_taxes
	 * action, with WooCommerce's handler (nonce, HTML, wp_die) swapped for the call it makes,
	 * and the order's saved lines and address posted as the screen posts them.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order The order read back.
	 */
	private function press_recalculate( WC_Order $order ) {
		global $wp_filter;

		$form = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$form['order_item_id'][]                  = $item_id;
			$form['order_item_name'][ $item_id ]      = $item->get_name();
			$form['order_item_qty'][ $item_id ]       = (string) $item->get_quantity();
			$form['order_item_tax_class'][ $item_id ] = $item->get_tax_class();
			$form['line_subtotal'][ $item_id ]        = (string) $item->get_subtotal();
			$form['line_total'][ $item_id ]           = (string) $item->get_total();
		}

		$post = array(
			'order_id' => $order->get_id(),
			'items'    => http_build_query( $form ),
			'country'  => $order->get_shipping_country(),
			'state'    => $order->get_shipping_state(),
			'postcode' => $order->get_shipping_postcode(),
			'city'     => $order->get_shipping_city(),
			'street'   => $order->get_shipping_address_1(),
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
	 * Forget what this request remembers, as in a later request: the integration's
	 * validator, with its in-request results, and the orders created in this request.
	 */
	private function forget_request_memory() {
		$validator = new ReflectionProperty( $this->integration, 'customer_address_validator' );
		$validator->setAccessible( true );
		$validator->setValue( $this->integration, null );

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
	 * Store orders in the HPOS tables for this test; tear_down() restores the setting.
	 */
	private function use_hpos() {
		if ( ! class_exists( OrderUtil::class ) || ! class_exists( DataSynchronizer::class ) ) {
			$this->markTestSkipped( 'This WooCommerce has no HPOS.' );
		}

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return;
		}

		$this->hpos_option = get_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, false );

		$synchronizer = wc_get_container()->get( DataSynchronizer::class );
		if ( ! $synchronizer->check_orders_table_exists() ) {
			$synchronizer->create_database_tables();
		}

		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'yes' );
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Store orders in the posts tables with HPOS sync on, so each order save copies the
	 * order to the HPOS tables, for this test; tear_down() restores the settings.
	 */
	private function use_posts_with_sync() {
		if ( ! class_exists( OrderUtil::class ) || ! class_exists( DataSynchronizer::class ) ) {
			$this->markTestSkipped( 'This WooCommerce has no HPOS.' );
		}

		$synchronizer = wc_get_container()->get( DataSynchronizer::class );
		if ( ! $synchronizer->check_orders_table_exists() ) {
			$synchronizer->create_database_tables();
		}

		$this->sync_option = get_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, false );
		update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'yes' );

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->hpos_option = get_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, false );
			update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'no' );
		}

		$this->assertFalse( OrderUtil::custom_orders_table_usage_is_enabled() );
		$this->assertTrue( $synchronizer->data_sync_is_enabled() );
	}

	/**
	 * The kept address rows of an order in the HPOS meta table.
	 *
	 * @param int $order_id Order ID.
	 * @return string[] Meta values.
	 */
	private function hpos_meta_rows( $order_id ) {
		global $wpdb;

		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = %s",
				$order_id,
				OrderTaxAddress::META_KEY
			)
		);
	}

	// -------------------------------------------------------------------------
	// Checkout lookups
	// -------------------------------------------------------------------------

	/**
	 * @testdox The tax lookup sends the address TaxJar's address validation checked, and is taxed in town.
	 */
	public function test_lookup_sends_checked_address() {
		$taxes = $this->look_up();

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$this->assertSame( '81323-2100', $this->sent( 'validate' )[0]['zip'], 'the typed address is checked' );

		$taxes_sent = $this->sent( 'taxes' );
		$this->assertCount( 1, $taxes_sent );
		$this->assertSame( '81323-9733', $taxes_sent[0]['to_zip'] );
		$this->assertSame( 'Dolores', $taxes_sent[0]['to_city'] );
		$this->assertSame( '1000 Railroad Ave N', $taxes_sent[0]['to_street'] );
		$this->assertSame( 'CO', $taxes_sent[0]['to_state'] );
		$this->assertEqualsWithDelta( 0.073, (float) $taxes['tax_rate'], 0.00001 );
	}

	/**
	 * @testdox The rate rows stay under the typed address, where WooCommerce looks them up.
	 */
	public function test_rate_rows_stay_on_typed_address() {
		$this->look_up();

		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'CO',
				'postcode'  => '81323-2100',
				'city'      => 'DOLORES',
				'tax_class' => '',
			)
		);

		$this->assertNotEmpty( $rates );
		$this->assertEqualsWithDelta( 7.3, (float) array_sum( wp_list_pluck( $rates, 'rate' ) ), 0.0001 );
	}

	/**
	 * @testdox With rates saved by tax area (WOOTAX-314), the typed address is matched to the tax area TaxJar answered for the checked address, and WooCommerce taxes the typed address from that set.
	 */
	public function test_rates_by_tax_area_match_typed_address_to_area_of_checked_address() {
		global $wpdb;
		add_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );
		// The invented 81323-2100 would be answered with the county alone, so an area of
		// MONTEZUMA DOLORES can only come from the answer for the checked 81323-9733.
		$this->town_only_at_checked_zip = true;

		$taxes = $this->look_up();

		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'], 'the checked address is sent' );
		$this->assertEqualsWithDelta( 0.073, (float) $taxes['tax_rate'], 0.00001 );

		$address = static function ( $postcode ) {
			return Automattic\WCServices\Tax\Address::from_options(
				array(
					'to_country' => 'US',
					'to_state'   => 'CO',
					'to_zip'     => $postcode,
					'to_city'    => 'Dolores',
				)
			);
		};
		$this->assertSame(
			array(
				'area'  => 'MONTEZUMA DOLORES',
				'label' => 'MONTEZUMA DOLORES',
			),
			( new TaxAreaLookup() )->get( $address( '81323-2100' ) ),
			'the typed address is matched to the area of the checked address'
		);
		$this->assertNull( ( new TaxAreaLookup() )->get( $address( '81323-9733' ) ), 'the checked address, which the order does not keep as its address, is not matched' );

		// The rows are the area's: no postcode, the area in the City column.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$locations = $wpdb->get_results( "SELECT location_type, location_code FROM {$wpdb->prefix}woocommerce_tax_rate_locations", ARRAY_A );
		$this->assertNotEmpty( $locations );
		foreach ( $locations as $location ) {
			$this->assertSame( array( 'city', 'MONTEZUMA DOLORES' ), array( $location['location_type'], $location['location_code'] ) );
		}

		// When TaxJar does not answer, WooCommerce taxes the typed address from the set.
		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'CO',
				'postcode'  => '81323-2100',
				'city'      => 'DOLORES',
				'tax_class' => '',
			)
		);
		$this->assertEqualsWithDelta( 7.3, (float) array_sum( wp_list_pluck( $rates, 'rate' ) ), 0.0001 );
	}

	/**
	 * @testdox A cart totalled again sends the address to validation only once.
	 */
	public function test_address_is_checked_once() {
		$this->look_up();
		$this->look_up();

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox With no match, the typed address is sent, as before.
	 */
	public function test_no_match_sends_typed_address() {
		$this->validation = 'not_found';

		$this->look_up();

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$this->assertSame( '81323-2100', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox A match in another ZIP-5 is not used: the typed address is sent, and the typed ZIP's rate rows keep its own rate.
	 */
	public function test_match_in_other_zip5_sends_typed_address() {
		// Cezary's mock on services#3126: 81323 Dolores answered with 81321 Cortez.
		$this->validation = 'cortez';

		$taxes = $this->look_up();

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$taxes_sent = $this->sent( 'taxes' );
		$this->assertCount( 1, $taxes_sent );
		$this->assertSame( '81323-2100', $taxes_sent[0]['to_zip'] );
		$this->assertSame( 'Dolores', $taxes_sent[0]['to_city'] );
		$this->assertEqualsWithDelta( 0.033, (float) $taxes['tax_rate'], 0.00001, 'not taxed at Cortez\'s rate' );

		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'CO',
				'postcode'  => '81323-2100',
				'city'      => 'DOLORES',
				'tax_class' => '',
			)
		);
		$this->assertEqualsWithDelta( 3.3, (float) array_sum( wp_list_pluck( $rates, 'rate' ) ), 0.0001, 'the rate rows of 81323 don\'t hold Cortez\'s rate' );
	}

	/**
	 * @testdox When the check fails, the lookup still runs with the typed address, and later lookups don't wait on another check.
	 */
	public function test_failed_check_never_blocks_lookup() {
		$this->validation = 'down';

		$taxes = $this->look_up();
		$this->look_up( array( 'to_street' => '18680 Highway 145' ) );

		$this->assertIsArray( $taxes );
		$this->assertCount( 1, $this->sent( 'validate' ), 'checks pause after a failure' );
		$this->assertCount( 2, $this->sent( 'taxes' ) );
		$this->assertSame( '81323-2100', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox An address in a state without nexus is neither checked nor looked up.
	 */
	public function test_out_of_state_address_is_not_checked() {
		$this->look_up(
			array(
				'to_state' => 'UT',
				'to_zip'   => '84101',
				'to_city'  => 'Salt Lake City',
			)
		);

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @testdox An address without a street, like the cart's shipping estimate, is looked up as typed without a check.
	 */
	public function test_address_without_street_is_not_checked() {
		$this->look_up( array( 'to_street' => '' ) );

		$this->assertCount( 0, $this->sent( 'validate' ) );
		$this->assertSame( '81323-2100', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox The filter turns the check off.
	 */
	public function test_filter_turns_check_off() {
		add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );

		$this->look_up();

		$this->assertCount( 0, $this->sent( 'validate' ) );
		$this->assertSame( '81323-2100', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox The woocommerce_services_override_tax_rate filter gets the address as typed in its third argument, as before the check, and the request sent to TaxJar in its fourth (WOOTAX-515).
	 */
	public function test_override_filter_gets_typed_address_and_sent_body() {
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

		// The typed city and street differ from the checked ones the stand-in answers, so a
		// fix that put back only the typed ZIP fails here.
		$this->look_up(
			array(
				'to_zip'    => '81323',
				'to_city'   => 'Dolors',
				'to_street' => '1000 Railroad Avenue N',
			)
		);

		$this->assertCount( 1, $this->sent( 'taxes' ) );
		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'], 'TaxJar still gets the checked address' );
		$this->assertSame( 'Dolores', $this->sent( 'taxes' )[0]['to_city'], 'TaxJar still gets the checked city' );
		$this->assertSame( '1000 Railroad Ave N', $this->sent( 'taxes' )[0]['to_street'], 'TaxJar still gets the checked street' );

		$this->assertCount( 1, $calls );
		list( $body, $sent_body ) = $calls[0];

		$this->assertSame( '81323', $body['to_zip'], 'the third argument holds the ZIP as typed' );
		$this->assertSame( 'Dolors', $body['to_city'], 'the third argument holds the city as typed' );
		$this->assertSame( '1000 Railroad Avenue N', $body['to_street'], 'the third argument holds the street as typed' );
		$this->assertSame( 'CO', $body['to_state'] );
		$this->assertSame( 'US', $body['to_country'] );
		$this->assertArrayHasKey( 'line_items', $body, 'the third argument is still the whole request body' );

		$sent = $this->sent( 'taxes' )[0];
		foreach ( array( 'to_country', 'to_state', 'to_zip', 'to_city', 'to_street' ) as $key ) {
			$this->assertSame( $sent[ $key ], $sent_body[ $key ], "the fourth argument holds the {$key} sent to TaxJar" );
		}
		$this->assertSame( array_diff_key( $body, array_flip( array( 'to_zip', 'to_city', 'to_street' ) ) ), array_diff_key( $sent_body, array_flip( array( 'to_zip', 'to_city', 'to_street' ) ) ), 'only the checked address fields differ' );
	}

	/**
	 * @testdox An override for the typed ZIP still applies when TaxJar's check returns a ZIP+4 (WOOTAX-515's snippet).
	 */
	public function test_override_for_typed_zip_still_applies_after_check() {
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body ) {
				return '81323' === $body['to_zip'] ? 0 : $rate;
			},
			10,
			3
		);

		$taxes = $this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'] );
		$this->assertEqualsWithDelta( 0.0, (float) $taxes['tax_rate'], 0.00001, 'the merchant\'s override applies' );
	}

	/**
	 * @testdox Without a check, the override filter's third and fourth arguments are the same body.
	 */
	public function test_override_filter_bodies_match_without_check() {
		add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );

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

		$this->look_up();

		$this->assertCount( 1, $calls );
		$this->assertSame( $calls[0][0], $calls[0][1] );
		$this->assertSame( '81323-2100', $calls[0][0]['to_zip'] );
	}

	/**
	 * @testdox A direct call to maybe_override_taxjar_tax() after a lookup gives the filter its own body as the fourth argument, not the body that lookup sent (WOOTAX-515).
	 */
	public function test_override_filter_direct_call_after_lookup_gets_its_own_body() {
		$sent_bodies = array();
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body, $sent_body ) use ( &$sent_bodies ) {
				$sent_bodies[] = $sent_body;
				return $rate;
			},
			10,
			4
		);

		$this->look_up( array( 'to_zip' => '81323' ) );

		$body = array( 'to_zip' => '80202' );
		$this->integration->maybe_override_taxjar_tax( (object) array( 'rate' => 0.05 ), $body );

		$this->assertCount( 2, $sent_bodies );
		$this->assertSame( '81323-9733', $sent_bodies[0]['to_zip'], 'the lookup passes the body it sent' );
		$this->assertSame( $body, $sent_bodies[1], 'the direct call does not get the body the lookup sent' );
	}

	/**
	 * @testdox A direct call to maybe_override_taxjar_tax() from inside an override filter callback gives the filter its own body as the fourth argument, not the body the outer lookup sent (WOOTAX-532).
	 */
	public function test_override_filter_nested_direct_call_gets_its_own_body() {
		$nested_body = array( 'to_zip' => '80202' );
		$calls       = array();
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body, $sent_body ) use ( &$calls, $nested_body ) {
				$calls[] = array( $body, $sent_body );
				if ( 1 === count( $calls ) ) {
					$this->integration->maybe_override_taxjar_tax( (object) array( 'rate' => 0.05 ), $nested_body );
				}
				return $rate;
			},
			10,
			4
		);

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '81323', $calls[0][0]['to_zip'], 'the outer lookup passes the ZIP as typed' );
		$this->assertSame( '81323-9733', $calls[0][1]['to_zip'], 'the outer lookup passes the body it sent' );
		$this->assertSame( array( $nested_body, $nested_body ), $calls[1], 'the nested direct call gets its own body as both the third and the fourth argument' );
	}

	/**
	 * @testdox A tax lookup run from inside an override filter callback passes its own sent body, and the outer lookup's filter call is not changed by it (WOOTAX-532).
	 */
	public function test_override_filter_nested_lookup_gets_its_own_sent_body() {
		$calls = array();
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body, $sent_body ) use ( &$calls ) {
				$calls[] = array( $body, $sent_body );
				if ( 1 === count( $calls ) ) {
					add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
					$this->look_up( array( 'to_zip' => '80202' ) );
					remove_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
				}
				return $rate;
			},
			10,
			4
		);

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '81323-9733', $calls[0][1]['to_zip'], 'the outer lookup passes the body it sent' );
		$this->assertSame( '80202', $calls[1][0]['to_zip'], 'the nested lookup passes its own typed ZIP' );
		$this->assertSame( $calls[1][0], $calls[1][1], 'the nested lookup, with no check, passes its own body as the fourth argument' );
	}

	/**
	 * @testdox A subclass whose maybe_override_taxjar_tax() runs a tax lookup before it calls the parent still gives the outer filter call the body the outer lookup sent (WOOTAX-532).
	 */
	public function test_override_filter_subclass_lookup_before_parent_keeps_outer_sent_body() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_proxy' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$this->integration = new class( $api_client, $logger, 'https://example.com', $tracks ) extends WC_Connect_TaxJar_Integration {
			/**
			 * Runs once, before the first call reaches the parent.
			 *
			 * @var callable|null
			 */
			public $before_parent = null;

			/**
			 * Run $before_parent, then the parent method.
			 *
			 * @param mixed $taxjar_resp_tax TaxJar response tax node.
			 * @param array $body            Body of the TaxJar request.
			 * @return mixed
			 */
			public function maybe_override_taxjar_tax( $taxjar_resp_tax, $body ) {
				if ( $this->before_parent ) {
					$before_parent       = $this->before_parent;
					$this->before_parent = null;
					$before_parent();
				}
				return parent::maybe_override_taxjar_tax( $taxjar_resp_tax, $body );
			}
		};
		$this->integration->before_parent = function () {
			add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
			$this->look_up( array( 'to_zip' => '80202' ) );
			remove_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
		};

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

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '80202', $calls[0][1]['to_zip'], 'the nested lookup passes its own body' );
		$this->assertSame( '81323', $calls[1][0]['to_zip'], 'the outer lookup passes the ZIP as typed' );
		$this->assertSame( '81323-9733', $calls[1][1]['to_zip'], 'the outer lookup still passes the body it sent after the nested lookup' );
	}

	/**
	 * @testdox A subclass that calls the parent maybe_override_taxjar_tax() twice in one lookup gives the filter the body that lookup sent both times (WOOTAX-535).
	 */
	public function test_override_filter_second_parent_call_gets_the_sent_body() {
		$this->use_integration_with_override(
			function ( $tax, $body, $call_parent ) {
				$call_parent( $tax, $body );
				return $call_parent( $tax, $body );
			}
		);
		$calls = $this->record_override_filter_calls();

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '81323', $calls[0][0]['to_zip'], 'the first call passes the ZIP as typed' );
		$this->assertSame( '81323-9733', $calls[0][1]['to_zip'], 'the first call passes the body the lookup sent' );
		$this->assertSame( $calls[0], $calls[1], 'the second call passes the same two bodies' );
	}

	/**
	 * @testdox A subclass that calls the parent maybe_override_taxjar_tax() again with another body gives the filter that body as the third argument, and still the body the lookup sent as the fourth (WOOTAX-535).
	 */
	public function test_override_filter_second_parent_call_with_another_body_gets_the_sent_body() {
		$other_body = array( 'to_zip' => '80202' );
		$this->use_integration_with_override(
			function ( $tax, $body, $call_parent ) use ( $other_body ) {
				$call_parent( $tax, $body );
				return $call_parent( $tax, $other_body );
			}
		);
		$calls = $this->record_override_filter_calls();

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '81323-9733', $calls[0][1]['to_zip'], 'the first call passes the body the lookup sent' );
		$this->assertSame( $other_body, $calls[1][0], 'the second call passes the body it was given' );
		$this->assertSame( $calls[0][1], $calls[1][1], 'the second call still passes the body the lookup sent' );
	}

	/**
	 * @testdox When an override filter callback throws and a subclass calls the parent maybe_override_taxjar_tax() again, the filter still gets the body the lookup sent (WOOTAX-535).
	 */
	public function test_override_filter_parent_call_after_throwing_callback_gets_the_sent_body() {
		$this->use_integration_with_override(
			function ( $tax, $body, $call_parent ) {
				try {
					return $call_parent( $tax, $body );
				} catch ( RuntimeException $e ) {
					return $call_parent( $tax, $body );
				}
			}
		);
		$calls = $this->record_override_filter_calls(
			function ( $call ) {
				if ( 1 === $call ) {
					throw new RuntimeException( 'The callback failed.' );
				}
			}
		);

		$this->look_up( array( 'to_zip' => '81323' ) );

		$this->assertCount( 2, $calls );
		$this->assertSame( '81323-9733', $calls[0][1]['to_zip'], 'the call that threw got the body the lookup sent' );
		$this->assertSame( $calls[0], $calls[1], 'the call after it passes the same two bodies' );
	}

	/**
	 * @testdox When an override filter callback throws out of a lookup, a later direct call to maybe_override_taxjar_tax() gets its own body as the fourth argument (WOOTAX-535).
	 */
	public function test_override_filter_direct_call_after_lookup_that_threw_gets_its_own_body() {
		$calls = $this->record_override_filter_calls(
			function ( $call ) {
				if ( 1 === $call ) {
					throw new RuntimeException( 'The callback failed.' );
				}
			}
		);

		$thrown = null;
		try {
			$this->look_up( array( 'to_zip' => '81323' ) );
		} catch ( RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		$this->assertSame( 'The callback failed.', $thrown, 'the exception leaves the lookup' );

		$body = array( 'to_zip' => '80202' );
		$this->integration->maybe_override_taxjar_tax( (object) array( 'rate' => 0.05 ), $body );

		$this->assertCount( 2, $calls );
		$this->assertSame( array( $body, $body ), $calls[1], 'the direct call does not get the body the lookup sent' );
	}

	/**
	 * @testdox A direct call and a tax lookup run from inside an override filter callback get their own bodies, and a second parent call after them still gets the body the outer lookup sent (WOOTAX-535).
	 */
	public function test_override_filter_second_parent_call_after_nested_calls_gets_the_sent_body() {
		$this->use_integration_with_override(
			function ( $tax, $body, $call_parent ) {
				$call_parent( $tax, $body );
				return $call_parent( $tax, $body );
			}
		);
		$calls = $this->record_override_filter_calls(
			function ( $call ) {
				if ( 1 !== $call ) {
					return;
				}
				add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
				$this->look_up( array( 'to_zip' => '80202' ) );
				remove_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );
				$this->integration->maybe_override_taxjar_tax( (object) array( 'rate' => 0.05 ), array( 'to_zip' => '80301' ) );
			}
		);

		$this->look_up( array( 'to_zip' => '81323' ) );

		// Each call of the overridden method runs the filter twice.
		$this->assertSame(
			array(
				array( '81323', '81323-9733' ),
				array( '80202', '80202' ),
				array( '80202', '80202' ),
				array( '80301', '80301' ),
				array( '80301', '80301' ),
				array( '81323', '81323-9733' ),
			),
			array_map(
				function ( $bodies ) {
					return array( $bodies[0]['to_zip'], $bodies[1]['to_zip'] );
				},
				$calls->getArrayCopy()
			),
			'the typed and the sent ZIP of: the outer call, the nested lookup, the nested direct call, the outer second call'
		);
	}

	/**
	 * Use an integration whose maybe_override_taxjar_tax() is overridden, as a subclass in
	 * a store's own code does.
	 *
	 * @param callable $override Gets the tax node, the body and a callable that runs the
	 *                           parent method; returns the tax node.
	 */
	private function use_integration_with_override( callable $override ) {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_proxy' ) );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		$this->integration = new class( $api_client, $logger, 'https://example.com', $tracks ) extends WC_Connect_TaxJar_Integration {
			/**
			 * Runs in place of maybe_override_taxjar_tax().
			 *
			 * @var callable
			 */
			public $override;

			/**
			 * Run $override, which can call the parent method.
			 *
			 * @param mixed $taxjar_resp_tax TaxJar response tax node.
			 * @param array $body            Body of the TaxJar request.
			 * @return mixed
			 */
			public function maybe_override_taxjar_tax( $taxjar_resp_tax, $body ) {
				return ( $this->override )(
					$taxjar_resp_tax,
					$body,
					function ( $tax, $parent_body ) {
						return parent::maybe_override_taxjar_tax( $tax, $parent_body );
					}
				);
			}
		};

		$this->integration->override = $override;
	}

	/**
	 * Record the typed and the sent body of each override filter call.
	 *
	 * @param callable|null $then Runs in the callback after a call is recorded, with the
	 *                            number of calls so far.
	 * @return ArrayObject List of array( $body, $sent_body ), filled as the filter runs.
	 */
	private function record_override_filter_calls( $then = null ) {
		$calls = new ArrayObject();
		add_filter(
			'woocommerce_services_override_tax_rate',
			function ( $rate, $tax, $body, $sent_body ) use ( $calls, $then ) {
				$calls[] = array( $body, $sent_body );
				if ( $then ) {
					$then( count( $calls ) );
				}
				return $rate;
			},
			10,
			4
		);
		return $calls;
	}

	// -------------------------------------------------------------------------
	// Orders
	// -------------------------------------------------------------------------

	/**
	 * The two checkout hooks: the classic checkout and the block (Store API) checkout.
	 *
	 * @return array[]
	 */
	public function provide_checkout_hooks() {
		return array(
			'classic checkout' => array( 'woocommerce_checkout_order_created' ),
			'block checkout'   => array( 'woocommerce_store_api_checkout_order_processed' ),
		);
	}

	/**
	 * @testdox A new order keeps the address checked during its checkout, without another check ($hook).
	 * @dataProvider provide_checkout_hooks
	 *
	 * @param string $hook Checkout hook.
	 */
	public function test_checkout_order_keeps_checked_address( $hook ) {
		$this->look_up();
		$this->requests = array();

		$order = $this->create_order();
		do_action( $hook, $order );

		$this->assertSame( array(), $this->requests, 'keeping it sends nothing' );
		$saved = wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY );
		$this->assertSame( '81323-9733', $saved['address']['zip'] );
		$this->assertSame( '81323-2100', wc_get_order( $order->get_id() )->get_shipping_postcode(), 'the order keeps the typed address' );
	}

	/**
	 * @testdox A new order whose address was not checked at checkout keeps nothing and sends nothing.
	 */
	public function test_checkout_order_without_check_keeps_nothing() {
		$order = $this->create_order();
		do_action( 'woocommerce_store_api_checkout_order_processed', $order );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY ) );
	}

	/**
	 * @testdox Recalculate uses the address the order keeps, without a check, even after the shared cache is gone.
	 */
	public function test_recalculate_uses_kept_address() {
		$this->look_up();
		$order = $this->create_order();
		do_action( 'woocommerce_checkout_order_created', $order );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%wcs_tax_addr_%' OR option_name LIKE '_transient%tj_tax_%'" );
		wp_cache_flush();
		$this->validation = 'down';
		$this->requests   = array();

		// As in a later request: nothing remembered in memory.
		$tracks     = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback( array( $this, 'fake_proxy' ) );
		$logger            = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$this->integration = new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks );

		$this->recalculate( wc_get_order( $order->get_id() ) );

		$this->assertCount( 0, $this->sent( 'validate' ) );
		$this->assertCount( 1, $this->sent( 'taxes' ) );
		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'] );
	}

	/**
	 * @testdox Recalculate after the order's address changed checks the new address and replaces what the order keeps.
	 */
	public function test_recalculate_after_address_change_checks_again() {
		$this->look_up();
		$order = $this->create_order();
		do_action( 'woocommerce_checkout_order_created', $order );
		$this->requests = array();

		$order = wc_get_order( $order->get_id() );
		$order->set_shipping_address_1( '1000 Railroad Avenue North' );
		$order->save();

		$this->recalculate( $order );

		$this->assertCount( 1, $this->sent( 'validate' ) );
		$this->assertSame( '1000 Railroad Avenue North', $this->sent( 'validate' )[0]['street'] );
		$saved = wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY );
		$this->assertSame( CustomerAddressValidator::fingerprint( Automattic\WCServices\Tax\Address::from_order( $order, 'shipping' ) ), $saved['for'] );
	}

	/**
	 * @testdox An order edit that looks up the tax uses the address the order keeps, without a check, even after the shared cache is gone and with TaxJar's check down.
	 */
	public function test_order_edit_uses_kept_address() {
		$this->look_up();
		$order = $this->create_order();
		do_action( 'woocommerce_checkout_order_created', $order );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%wcs_tax_addr_%' OR option_name LIKE '_transient%tj_tax_%'" );
		wp_cache_flush();
		$this->forget_request_memory();
		$this->validation = 'down';
		$this->requests   = array();

		// A REST update or an edit on the order screen that retypes the street in capitals:
		// the order's address changed, so TaxJar is asked (lookup_order_taxes()), but it is
		// the same address for the check.
		$order = wc_get_order( $order->get_id() );
		$order->set_shipping_address_1( '1000 RAILROAD AVE N' );
		$order->save();
		$order->calculate_totals();

		$this->assertCount( 0, $this->sent( 'validate' ) );
		$this->assertCount( 1, $this->sent( 'taxes' ) );
		$this->assertSame( '81323-9733', $this->sent( 'taxes' )[0]['to_zip'] );
		$this->assertEqualsWithDelta( 7.3, (float) wc_get_order( $order->get_id() )->get_total_tax(), 0.001 );
	}

	/**
	 * @testdox Recalculate on an order that is not locked asks about a line moved to its product's new tax class at the address the order keeps, without a check.
	 */
	public function test_recalculate_moving_line_to_product_tax_class_uses_kept_address() {
		$created  = WC_Tax::create_tax_class( 'Clothing 20010' );
		$clothing = is_wp_error( $created ) ? 'clothing-20010' : $created['slug'];

		try {
			$this->look_up();
			$order = $this->create_order();
			do_action( 'woocommerce_checkout_order_created', $order );

			// A later request, with the shared cache gone and TaxJar's check down.
			global $wpdb;
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%wcs_tax_addr_%' OR option_name LIKE '_transient%tj_tax_%'" );
			wp_cache_flush();
			$this->forget_request_memory();
			$this->validation = 'down';
			$this->requests   = array();

			// The product moves to the clothing class after the order was placed.
			$this->product->set_tax_class( $clothing );
			$this->product->save();

			$order   = $this->press_recalculate( wc_get_order( $order->get_id() ) );
			$item_id = key( $order->get_items() );
			$item    = $order->get_item( $item_id );

			$this->assertSame( $clothing, $item->get_tax_class(), 'the line follows its product' );
			$this->assertCount( 0, $this->sent( 'validate' ), 'the kept address is used, without a check' );
			$taxes_sent = $this->sent( 'taxes' );
			$this->assertCount( 1, $taxes_sent, 'Recalculate asks the tax service once' );
			$this->assertSame( '81323-9733', $taxes_sent[0]['to_zip'], 'at the checked address' );
			$this->assertSame( '20010', (string) $taxes_sent[0]['line_items'][0]['product_tax_code'], 'in the new class' );

			$rate_ids = array_keys( $item->get_taxes()['total'] );
			$this->assertNotEmpty( $rate_ids );
			foreach ( $rate_ids as $rate_id ) {
				$this->assertSame( $clothing, WC_Tax::_get_tax_rate( $rate_id )['tax_rate_class'], 'taxed at a Clothing 20010 rate' );
			}
			$this->assertEqualsWithDelta( 7.3, (float) $order->get_total_tax(), 0.001, 'taxed in town, at the checked address' );
		} finally {
			WC_Tax::delete_tax_class_by( 'slug', $clothing );
		}
	}

	/**
	 * @testdox A paid order's tax is locked: Recalculate neither checks its address nor looks it up.
	 */
	public function test_locked_order_is_not_checked() {
		$order = $this->create_order();
		$order->set_date_paid( time() );
		$order->save();

		$this->recalculate( $order );

		$this->assertSame( array(), $this->requests );
	}

	/**
	 * @testdox With HPOS, keeping the checked address on a saved order saves only the meta: the order's save hooks don't run.
	 */
	public function test_keeping_checked_address_saves_only_meta_with_hpos() {
		$this->use_hpos();

		$order = $this->create_order();
		// HPOS adds its whole-order save only when the order was not modified this second.
		$order->set_date_modified( time() - HOUR_IN_SECONDS );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore', $order->get_data_store()->get_current_class_name() );

		$result = array(
			'for'        => CustomerAddressValidator::fingerprint( Automattic\WCServices\Tax\Address::from_order( $order, 'shipping' ) ),
			'address'    => null,
			'checked_at' => time(),
		);
		$saves  = did_action( 'woocommerce_update_order' );

		OrderTaxAddress::save( $order, $result );

		$this->assertSame( $saves, did_action( 'woocommerce_update_order' ) );
		$this->assertSame( $result, wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY ) );
	}

	/**
	 * The personal data erasers: WooCommerce's for orders, and Subscriptions' for
	 * subscriptions. Subscriptions copies order meta to the subscription, and its
	 * eraser fires its own action.
	 *
	 * @return array[]
	 */
	public function provide_erasers() {
		return array(
			'order'        => array( 'woocommerce_privacy_remove_order_personal_data' ),
			'subscription' => array( 'woocommerce_privacy_remove_subscription_personal_data' ),
		);
	}

	/**
	 * @testdox Erasing the personal data removes the address the order keeps, and the cached check of that address ($action).
	 * @dataProvider provide_erasers
	 *
	 * @param string $action Eraser action.
	 */
	public function test_personal_data_eraser_removes_kept_address( $action ) {
		$this->look_up();
		$order = $this->create_order();
		do_action( 'woocommerce_checkout_order_created', $order );
		$kept = wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY );
		$this->assertNotSame( '', $kept );
		$this->assertNotFalse( get_transient( CustomerAddressValidator::CACHE_PREFIX . $kept['for'] ) );

		do_action( $action, wc_get_order( $order->get_id() ) );

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( OrderTaxAddress::META_KEY ) );
		$this->assertFalse( get_transient( CustomerAddressValidator::CACHE_PREFIX . $kept['for'] ) );
	}

	/**
	 * @testdox On posts storage with HPOS sync on, erasing the personal data removes the kept address from the posts and the HPOS tables ($action).
	 * @dataProvider provide_erasers
	 *
	 * @param string $action Eraser action.
	 */
	public function test_personal_data_eraser_removes_kept_address_from_synced_hpos_copy( $action ) {
		$this->use_posts_with_sync();

		$this->look_up();
		$order = $this->create_order();
		do_action( 'woocommerce_checkout_order_created', $order );
		// A later save of the order, such as its payment, copies the kept address to the HPOS tables.
		wc_get_order( $order->get_id() )->save();
		$this->assertNotSame( '', get_post_meta( $order->get_id(), OrderTaxAddress::META_KEY, true ) );
		$this->assertCount( 1, $this->hpos_meta_rows( $order->get_id() ), 'the HPOS copy holds the kept address' );

		// As the erasers do: they save the erased order, then fire the action.
		$erased = wc_get_order( $order->get_id() );
		$erased->save();
		do_action( $action, $erased );

		$this->assertSame( '', get_post_meta( $order->get_id(), OrderTaxAddress::META_KEY, true ), 'posts copy' );
		$this->assertSame( array(), $this->hpos_meta_rows( $order->get_id() ), 'HPOS copy' );
	}
}
