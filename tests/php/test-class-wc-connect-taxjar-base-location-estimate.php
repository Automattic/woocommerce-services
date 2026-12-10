<?php
/**
 * Tests for WooCommerce 11.4's tax estimate at the store.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Base_Location_Estimate
 *
 * Since WooCommerce 11.4, a shopper who has not entered a postcode or city, at the
 * default customer location "Shop base address", is taxed at the store: a callback on
 * `woocommerce_customer_taxable_address` fills in the store postcode and city
 * (BaseLocationTaxEstimate::estimate_base_location_address()). The street stays empty.
 * The integration adds the store street, so the lookup is the one local pickup sends.
 *
 * TaxJar is faked at the API client, so the integration's own lookup cache runs and
 * every request that would leave the site is counted.
 */
class WP_Test_WC_Connect_TaxJar_Base_Location_Estimate extends WC_Unit_Test_Case {

	/**
	 * Store street.
	 */
	const STORE_STREET = '100 Congress Ave';

	/**
	 * Request bodies sent to TaxJar, decoded, in order.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * The integration under test, hooked as init() hooks it.
	 *
	 * @var WC_Connect_TaxJar_Integration|null
	 */
	private $integration;

	/**
	 * The integration's woocommerce_before_calculate_totals callback, hooked as init() hooks it.
	 *
	 * @var Closure|null
	 */
	private $forget_answers_before_main_cart_total;

	/**
	 * WooCommerce's own estimate callbacks, unhooked for the test when this WooCommerce has
	 * one: each with its priority and accepted arguments, so tear_down() can hook it back.
	 *
	 * @var array[]
	 */
	private $core_estimate_callbacks = array();

	/**
	 * $100 product in the cart.
	 *
	 * @var WC_Product|null
	 */
	private $product;

	/**
	 * Load the classes under test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
	}

	/**
	 * A store at 100 Congress Ave, Austin, TX 78701, with free flat rate shipping, local
	 * pickup, taxes on, an empty rate table, and the default customer location at the
	 * shop base. The shopper is a guest WooCommerce put in Texas, with no postcode, city
	 * or street.
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		update_option( 'woocommerce_default_country', 'US:TX' );
		update_option( 'woocommerce_store_address', self::STORE_STREET );
		update_option( 'woocommerce_store_city', 'Austin' );
		update_option( 'woocommerce_store_postcode', '78701' );
		update_option( 'woocommerce_default_customer_address', 'base' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		WC_Helper_Shipping::create_simple_flat_rate( 0 );
		add_filter( 'woocommerce_package_rates', array( $this, 'add_local_pickup' ) );
		WC()->customer->set_is_vat_exempt( false );
		$this->set_shopper( '', '', '' );

		// Look like a Store API request, so calculate_totals() runs.
		$GLOBALS['wp']->query_vars['rest_route'] = '/wc/store/v1/batch';

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 100 );
		$this->product->save();

		// The test decides whether WooCommerce estimates, whatever this WooCommerce is.
		// Found by class, not through wc_get_container()->get(): WooCommerce's test bootstrap
		// swaps in a testing container, so get() returns another instance than the one
		// WooCommerce hooked when it loaded (seen on WooCommerce 11.4.0-beta.1).
		$this->core_estimate_callbacks = array();
		$core_class                    = 'Automattic\WooCommerce\Internal\Tax\BaseLocationTaxEstimate';
		$hook                          = isset( $GLOBALS['wp_filter']['woocommerce_customer_taxable_address'] ) ? $GLOBALS['wp_filter']['woocommerce_customer_taxable_address'] : null;
		if ( $hook instanceof WP_Hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof $core_class && 'estimate_base_location_address' === $function[1] ) {
						$this->core_estimate_callbacks[] = array( $function, $priority, $callback['accepted_args'] );
					}
				}
			}
		}
		foreach ( $this->core_estimate_callbacks as $core_callback ) {
			remove_filter( 'woocommerce_customer_taxable_address', $core_callback[0], $core_callback[1] );
		}

		$this->integration                           = $this->new_integration();
		$this->forget_answers_before_main_cart_total = ( new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'forget_answers_before_main_cart_total' ) )->getClosure( $this->integration );
		add_action( 'woocommerce_before_calculate_totals', $this->forget_answers_before_main_cart_total, PHP_INT_MIN );
		add_action( 'woocommerce_after_calculate_totals', array( $this->integration, 'maybe_calculate_totals' ), 20 );
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this->integration, 'override_cart_item_tax_rates' ), 10, 3 );
		add_filter( 'woocommerce_customer_taxable_address', array( $this->integration, 'append_base_address_to_customer_taxable_address' ), 10, 1 );
		add_filter( 'woocommerce_matched_rates', array( $this->integration, 'allow_street_address_for_matched_rates' ), 10, 2 );
	}

	/**
	 * Undo set_up().
	 */
	public function tear_down() {
		remove_action( 'woocommerce_before_calculate_totals', $this->forget_answers_before_main_cart_total, PHP_INT_MIN );
		remove_action( 'woocommerce_after_calculate_totals', array( $this->integration, 'maybe_calculate_totals' ), 20 );
		remove_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this->integration, 'override_cart_item_tax_rates' ), 10 );
		remove_filter( 'woocommerce_customer_taxable_address', array( $this->integration, 'append_base_address_to_customer_taxable_address' ), 10 );
		remove_filter( 'woocommerce_customer_taxable_address', array( $this, 'estimate_base_location_address' ), 10 );
		remove_filter( 'woocommerce_matched_rates', array( $this->integration, 'allow_street_address_for_matched_rates' ), 10 );
		remove_filter( 'woocommerce_package_rates', array( $this, 'add_local_pickup' ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );

		foreach ( $this->core_estimate_callbacks as $core_callback ) {
			add_filter( 'woocommerce_customer_taxable_address', $core_callback[0], $core_callback[1], $core_callback[2] );
		}
		$this->core_estimate_callbacks = array();

		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', array() );
		$this->set_shopper( '', '', '' );
		WC_Helper_Product::delete_product( $this->product->get_id() );
		delete_option( 'woocommerce_calc_taxes' );
		delete_option( 'woocommerce_default_customer_address' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );

		parent::tear_down();
	}

	/**
	 * WooCommerce 11.4's BaseLocationTaxEstimate::estimate_base_location_address(), as
	 * released: with taxes on and the default customer location at the shop base, a
	 * shopper with no postcode and no city, in the store's country and state, gets the
	 * store postcode and city. The street at index 4 is kept as it is.
	 *
	 * @param array $taxable_address Country, state, postcode, city and any street.
	 * @param mixed $customer        Customer, unused, as in core.
	 * @return array
	 */
	public function estimate_base_location_address( $taxable_address, $customer ) {
		unset( $customer );

		if ( ! is_array( $taxable_address ) || count( $taxable_address ) < 4 ) {
			return $taxable_address;
		}

		if ( ! wc_tax_enabled() || 'base' !== get_option( 'woocommerce_default_customer_address', 'base' ) ) {
			return $taxable_address;
		}

		list( $country, $state, $postcode, $city ) = array_values( $taxable_address );

		if ( '' !== (string) $postcode || '' !== (string) $city ) {
			return $taxable_address;
		}

		$countries = WC()->countries;
		if ( (string) $country !== (string) $countries->get_base_country() || (string) $state !== (string) $countries->get_base_state() ) {
			return $taxable_address;
		}

		$taxable_address    = array_values( $taxable_address );
		$base_postcode      = (string) $countries->get_base_postcode();
		$taxable_address[2] = '' !== wc_normalize_postcode( $base_postcode ) ? wc_format_postcode( $base_postcode, (string) $country ) : '';
		$taxable_address[3] = (string) $countries->get_base_city();

		return $taxable_address;
	}

	/**
	 * Hook the WooCommerce 11.4 estimate, as core registers it: two arguments.
	 */
	private function enable_core_estimate() {
		add_filter( 'woocommerce_customer_taxable_address', array( $this, 'estimate_base_location_address' ), 10, 2 );
	}

	/**
	 * Offer local pickup next to flat rate.
	 *
	 * @param WC_Shipping_Rate[] $rates Rates for the package.
	 * @return WC_Shipping_Rate[]
	 */
	public function add_local_pickup( $rates ) {
		$rates['local_pickup:1'] = new WC_Shipping_Rate( 'local_pickup:1', 'Local pickup', 0, array(), 'local_pickup', 1 );

		return $rates;
	}

	/**
	 * An integration whose TaxJar answers 8.25% anywhere in Texas. Each request that
	 * reaches the API client is recorded.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function new_integration() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback(
			function ( $path, $args ) {
				$body             = json_decode( $args['body'], true );
				$this->requests[] = $body;

				$components = array(
					'city_tax_rate'        => 0.01,
					'county_tax_rate'      => 0.0,
					'special_tax_rate'     => 0.01,
					'state_sales_tax_rate' => 0.0625,
				);
				$lines      = array();
				foreach ( $body['line_items'] ?? array() as $line_item ) {
					$amount  = $line_item['unit_price'] * $line_item['quantity'] - $line_item['discount'];
					$lines[] = array_merge(
						array(
							'id'                => $line_item['id'],
							'tax_collectable'   => round( $amount * array_sum( $components ), 2 ),
							'combined_tax_rate' => array_sum( $components ),
						),
						$components
					);
				}

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'tax' => array(
								'rate'            => array_sum( $components ),
								'freight_taxable' => true,
								'has_nexus'       => true,
								'jurisdictions'   => array(
									'county' => 'TRAVIS',
									'city'   => strtoupper( (string) ( $body['to_city'] ?? '' ) ),
								),
								'breakdown'       => array(
									'line_items' => $lines,
									'shipping'   => array_merge( array( 'combined_tax_rate' => array_sum( $components ) ), $components ),
								),
							),
						)
					),
				);
			}
		);

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		return new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks );
	}

	/**
	 * Put the shopper in Texas with the given postcode, city and street, on both
	 * addresses. All three empty is a guest WooCommerce placed at the shop base.
	 *
	 * @param string $postcode Postcode.
	 * @param string $city     City.
	 * @param string $street   Street.
	 */
	private function set_shopper( $postcode, $city, $street ) {
		WC()->customer->set_billing_location( 'US', 'TX', $postcode, $city );
		WC()->customer->set_shipping_location( 'US', 'TX', $postcode, $city );
		WC()->customer->set_billing_address_1( $street );
		WC()->customer->set_shipping_address_1( $street );
	}

	/**
	 * Choose a shipping method and total the cart, as a select-shipping-rate request does.
	 *
	 * @param string $rate_id Rate id.
	 */
	private function choose_shipping( $rate_id ) {
		WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
		WC()->cart->calculate_totals();
	}

	/**
	 * The address part of a request body.
	 *
	 * @param array $body Decoded request body.
	 * @return array
	 */
	private function destination( array $body ) {
		return array(
			'to_country' => $body['to_country'] ?? null,
			'to_state'   => $body['to_state'] ?? null,
			'to_zip'     => $body['to_zip'] ?? null,
			'to_city'    => $body['to_city'] ?? null,
			'to_street'  => $body['to_street'] ?? null,
		);
	}

	/**
	 * Run get_taxable_address() on the integration under test.
	 *
	 * @param string $location_type Location type.
	 * @return mixed The filtered taxable address.
	 */
	private function get_taxable_address( $location_type ) {
		$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'get_taxable_address' );
		$method->setAccessible( true );

		return $method->invoke( $this->integration, $location_type );
	}

	/**
	 * @testdox Should send no lookup for a guest at the shop base when WooCommerce does not estimate (11.3 and earlier).
	 */
	public function test_guest_without_core_estimate_sends_no_lookup() {
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$this->choose_shipping( 'flat_rate' );

		$this->assertCount( 0, $this->requests, 'A US address with no ZIP code is never sent.' );
	}

	/**
	 * @testdox Should send the store street with WooCommerce 11.4's estimate for a guest at the shop base.
	 */
	public function test_guest_estimate_at_the_store_sends_the_store_street() {
		$this->enable_core_estimate();
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$this->choose_shipping( 'flat_rate' );

		$this->assertCount( 1, $this->requests, 'One lookup for the estimate.' );
		$this->assertSame(
			array(
				'to_country' => 'US',
				'to_state'   => 'TX',
				'to_zip'     => '78701',
				'to_city'    => 'Austin',
				'to_street'  => self::STORE_STREET,
			),
			$this->destination( $this->requests[0] )
		);
		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'The guest sees the store rate.' );
	}

	/**
	 * @testdox Should answer the estimate and local pickup with one TaxJar lookup when shipping is free, as they then send the same request.
	 */
	public function test_guest_estimate_and_local_pickup_share_one_lookup() {
		$this->enable_core_estimate();
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$this->choose_shipping( 'local_pickup:1' );
		$this->choose_shipping( 'flat_rate' );

		$this->assertCount( 1, $this->requests, 'Local pickup and the estimate are answered by one lookup.' );
		$this->assertSame( self::STORE_STREET, $this->requests[0]['to_street'], 'The lookup is for the store street.' );
		$this->assertEqualsWithDelta( 8.25, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'The guest sees the store rate.' );
	}

	/**
	 * @testdox Should add the store street to the estimate for the shipping and billing addresses alike.
	 *
	 * @testWith ["shipping"]
	 *           ["billing"]
	 *
	 * @param string $location_type Location type.
	 */
	public function test_estimate_gets_the_store_street_for_each_customer_address( $location_type ) {
		$this->enable_core_estimate();

		$this->assertSame( array( 'US', 'TX', '78701', 'Austin', self::STORE_STREET ), $this->get_taxable_address( $location_type ) );
	}

	/**
	 * @testdox Should match the store when WooCommerce formats the store postcode.
	 *
	 * WooCommerce formats the postcode it fills in (wc_format_postcode()), while the store
	 * settings keep it as the merchant typed it.
	 */
	public function test_estimate_matches_the_store_across_postcode_format() {
		update_option( 'woocommerce_default_country', 'GB' );
		update_option( 'woocommerce_store_postcode', 'sw1a1aa' );
		update_option( 'woocommerce_store_city', 'london' );
		update_option( 'woocommerce_store_address', '10 Downing St' );
		WC()->customer->set_shipping_location( 'GB', '', '', '' );
		$this->enable_core_estimate();

		$this->assertSame( array( 'GB', '', 'SW1A 1AA', 'london', '10 Downing St' ), $this->get_taxable_address( 'shipping' ) );
	}

	/**
	 * @testdox Should return a non-array taxable address from another filter unchanged.
	 */
	public function test_estimate_leaves_a_non_array_address_unchanged() {
		$this->enable_core_estimate();
		$not_an_array = static function () {
			return 'not-an-address';
		};
		add_filter( 'woocommerce_customer_taxable_address', $not_an_array, 20 );

		$this->assertSame( 'not-an-address', $this->get_taxable_address( 'shipping' ) );

		remove_filter( 'woocommerce_customer_taxable_address', $not_an_array, 20 );
	}

	/**
	 * @testdox Should leave the address of a shopper who entered one unchanged, and send their own street.
	 */
	public function test_addressed_shopper_is_unchanged() {
		$this->enable_core_estimate();
		$this->set_shopper( '78702', 'Austin', '1 Test St' );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$this->choose_shipping( 'flat_rate' );

		$this->assertCount( 1, $this->requests );
		$this->assertSame(
			array(
				'to_country' => 'US',
				'to_state'   => 'TX',
				'to_zip'     => '78702',
				'to_city'    => 'Austin',
				'to_street'  => '1 Test St',
			),
			$this->destination( $this->requests[0] )
		);
	}

	/**
	 * @testdox Should leave a shopper who entered only a postcode unchanged, with no street.
	 */
	public function test_shopper_with_only_their_own_postcode_is_unchanged() {
		$this->enable_core_estimate();
		$this->set_shopper( '78702', '', '' );
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );

		$this->choose_shipping( 'flat_rate' );

		$this->assertCount( 1, $this->requests );
		$this->assertSame(
			array(
				'to_country' => 'US',
				'to_state'   => 'TX',
				'to_zip'     => '78702',
				'to_city'    => '',
				'to_street'  => '',
			),
			$this->destination( $this->requests[0] )
		);
	}

	/**
	 * @testdox Should not add the store street when the shopper entered the store postcode and city themselves.
	 *
	 * The shipping calculator asks for a postcode and a city, not a street. A shopper in
	 * the store's ZIP code and city is not at the store.
	 */
	public function test_shopper_who_entered_the_store_postcode_and_city_gets_no_street() {
		$this->enable_core_estimate();
		$this->set_shopper( '78701', 'Austin', '' );

		$this->assertSame( array( 'US', 'TX', '78701', 'Austin', '' ), $this->get_taxable_address( 'shipping' ) );
	}

	/**
	 * @testdox Should not add the store street when the store settings filter moves the store away from WooCommerce's base address.
	 */
	public function test_estimate_at_another_address_than_the_store_settings_gets_no_street() {
		$this->enable_core_estimate();
		$store_settings = static function ( $settings ) {
			$settings['postcode'] = '78702';
			return $settings;
		};
		add_filter( 'taxjar_store_settings', $store_settings );

		try {
			$address = $this->get_taxable_address( 'shipping' );
		} finally {
			remove_filter( 'taxjar_store_settings', $store_settings );
		}

		$this->assertSame( array( 'US', 'TX', '78701', 'Austin', '' ), $address );
	}

	/**
	 * @testdox Should return the filtered base address unchanged when WC()->customer is null (admin, REST, cron).
	 */
	public function test_base_address_with_no_customer_is_unchanged() {
		$this->enable_core_estimate();
		$drop_street = static function ( $taxable_address ) {
			$taxable_address[4] = '';
			return $taxable_address;
		};
		add_filter( 'woocommerce_customer_taxable_address', $drop_street, 20 );
		$original_customer = WC()->customer;
		WC()->customer     = null;

		try {
			$address = $this->get_taxable_address( 'base' );
		} finally {
			WC()->customer = $original_customer;
			remove_filter( 'woocommerce_customer_taxable_address', $drop_street, 20 );
		}

		$this->assertSame( array( 'US', 'TX', '78701', 'Austin', '' ), $address, 'A callback\'s change to the base address stands.' );
	}
}
