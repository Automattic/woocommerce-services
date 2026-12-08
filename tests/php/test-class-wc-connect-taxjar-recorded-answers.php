<?php
/**
 * Tests that replay real TaxJar answers, with no network.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Recorded_Answers
 *
 * Each fixture in tests/php/test_data/taxjar/ holds an answer TaxJar really gave, copied
 * from a debug log on a Linear issue (the fixture's "source" says which one). Only the line
 * item id and the store's street were replaced. The API client is a mock that hands the
 * recorded answer back, so the whole lookup runs as it does at checkout: the request body,
 * its validation, the cache, and the rate rows written from the answer. Nothing is sent over
 * the network.
 *
 * - Littleton, CO store to Aurora 80013 and to Colorado Springs 80903 (WOOTAX-289). Colorado
 *   home-rule cities charge city tax only when the nexus sent is in that city, so both
 *   answers have a 0% city tax.
 * - San Tan Valley, AZ store to Glendale 85301 (WOOTAX-308). Arizona taxes an in-state sale
 *   where the seller is, so the answer names the store's place, PINAL / SAN TAN VALLEY.
 *
 * The nexus tests use the "Option A" filter recipe given to Colorado merchants on
 * WOOTAX-289: it sends the customer's address as the nexus, but only when both the store
 * and the customer are in Colorado.
 */
class WP_Test_WC_Connect_TaxJar_Recorded_Answers extends WC_Unit_Test_Case {

	/**
	 * The fixture product, priced as in the recorded request.
	 *
	 * @var WC_Product|null
	 */
	private $product;

	/**
	 * Decoded request bodies the mocked API client received, in order.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * Load the integration's dependencies.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
	}

	/**
	 * An empty rate table.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();
		$this->sent = array();
	}

	/**
	 * Remove the rows, the product and the filters a test added.
	 */
	public function tear_down() {
		$this->reset_rate_table();

		if ( $this->product ) {
			$this->product->delete( true );
			$this->product = null;
		}

		remove_all_filters( 'taxjar_store_settings' );
		remove_all_filters( 'woocommerce_taxjar_nexus_address' );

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
	 * A recorded fixture.
	 *
	 * @param string $name File name in tests/php/test_data/taxjar/.
	 * @return array{source: string, note: string, request: array|null, answer: array}
	 */
	private static function fixture( $name ) {
		$json = file_get_contents( __DIR__ . '/test_data/taxjar/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return json_decode( $json, true );
	}

	/**
	 * The store in the Colorado fixtures: the nexus address of the recorded requests, with a
	 * made-up street.
	 *
	 * @return array Store settings.
	 */
	private static function littleton_store() {
		return array(
			'street'   => '100 Example St',
			'city'     => 'Littleton',
			'state'    => 'CO',
			'country'  => 'US',
			'postcode' => '80120',
		);
	}

	/**
	 * The store in the Arizona fixture, from the WOOTAX-308 repro steps, with a made-up street.
	 *
	 * @return array Store settings.
	 */
	private static function san_tan_valley_store() {
		return array(
			'street'   => '200 Example Rd',
			'city'     => 'San Tan Valley',
			'state'    => 'AZ',
			'country'  => 'US',
			'postcode' => '85140',
		);
	}

	/**
	 * A New York store, for the cross-state case.
	 *
	 * @return array Store settings.
	 */
	private static function albany_store() {
		return array(
			'street'   => '4 Pine West Plaza',
			'city'     => 'Albany',
			'state'    => 'NY',
			'country'  => 'US',
			'postcode' => '12207',
		);
	}

	/**
	 * The Aurora address in the Option A recipe's own example.
	 *
	 * @return array calculate_tax() address options.
	 */
	private static function aurora_destination() {
		return array(
			'to_country' => 'US',
			'to_state'   => 'CO',
			'to_zip'     => '80013',
			'to_city'    => 'Aurora',
			'to_street'  => '15151 E Alameda Pkwy',
		);
	}

	/**
	 * The "Option A" recipe from WOOTAX-289 (comment of 2026-05-06), as merchants were given it.
	 *
	 * For an order from a Colorado store to a Colorado customer, it sends the customer's
	 * address as the nexus. Any other order keeps the nexus it was given.
	 *
	 * @param array $nexus_address The nexus address.
	 * @param array $body          The TaxJar request body.
	 * @return array
	 */
	public static function option_a_recipe( $nexus_address, $body ) {
		$is_intrastate_co = isset( $body['from_country'], $body['to_country'], $body['from_state'], $body['to_state'] )
			&& 'US' === $body['from_country']
			&& 'US' === $body['to_country']
			&& 'CO' === $body['from_state']
			&& 'CO' === $body['to_state'];

		if ( ! $is_intrastate_co ) {
			return $nexus_address;
		}

		return array(
			'country' => $body['to_country'],
			'state'   => $body['to_state'],
			'zip'     => $body['to_zip'],
			'city'    => $body['to_city'],
			'street'  => isset( $body['to_street'] ) ? $body['to_street'] : '',
		);
	}

	/**
	 * A product priced as the recorded line item.
	 *
	 * @param float $price Unit price.
	 * @return string The line item id the cart would send for it.
	 */
	private function create_product( $price ) {
		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( $price );
		$this->product->save();

		return $this->product->get_id() . '-recorded';
	}

	/**
	 * An integration whose API client answers every lookup with a recorded answer.
	 *
	 * The answer's line items take the ids of the request's line items, in order, as
	 * TaxJar answers with the ids it was sent. Every request body is kept in $this->sent.
	 *
	 * @param array $store  Store settings.
	 * @param array $answer Recorded TaxJar answer.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function integration_answering( array $store, array $answer ) {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();
		$api_client->method( 'proxy_request' )->willReturnCallback(
			function ( $path, $args ) use ( $answer ) {
				$body         = json_decode( $args['body'], true );
				$this->sent[] = $body;

				foreach ( array_values( $body['line_items'] ?? array() ) as $index => $line_item ) {
					if ( isset( $answer['tax']['breakdown']['line_items'][ $index ] ) ) {
						$answer['tax']['breakdown']['line_items'][ $index ]['id'] = $line_item['id'];
					}
				}

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $answer ),
				);
			}
		);

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		add_filter(
			'taxjar_store_settings',
			static function () use ( $store ) {
				return $store;
			},
			99
		);
		WC()->customer->set_is_vat_exempt( false );

		return new WC_Connect_TaxJar_Integration(
			$api_client,
			$logger,
			'https://example.com',
			$tracks,
			new Automattic\WCServices\StoreNotices\StoreNoticesNotifier( false )
		);
	}

	/**
	 * The options checkout passes to calculate_tax() for a recorded request.
	 *
	 * @param array  $request Recorded request body.
	 * @param string $line_id The id to send the line item with.
	 * @return array
	 */
	private static function options_from_request( array $request, $line_id ) {
		$line_items = $request['line_items'];
		foreach ( $line_items as $index => $line_item ) {
			$line_items[ $index ]['id'] = $line_id;
		}

		return array(
			'to_country'      => $request['to_country'],
			'to_state'        => $request['to_state'],
			'to_zip'          => $request['to_zip'],
			'to_city'         => $request['to_city'],
			'to_street'       => $request['to_street'],
			'shipping_amount' => $request['shipping'],
			'line_items'      => $line_items,
		);
	}

	/**
	 * The rows in the rate table for a state, by name.
	 *
	 * @param string $state State code.
	 * @return array[] Rows by name: `rate` and `priority`.
	 */
	private static function rows_for_state( $state ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tax_rate_name, tax_rate, tax_rate_priority FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_state = %s",
				$state
			),
			ARRAY_A
		);

		$by_name = array();
		foreach ( $rows as $row ) {
			$by_name[ $row['tax_rate_name'] ] = array(
				'rate'     => (float) $row['tax_rate'],
				'priority' => (int) $row['tax_rate_priority'],
			);
		}
		ksort( $by_name );

		return $by_name;
	}

	/**
	 * The tax WooCommerce charges from the rate table for a price at an address.
	 *
	 * @param array $options calculate_tax() address options.
	 * @param float $price   Price of the line.
	 * @return array{rate_ids: int[], tax: float}
	 */
	private static function charged_from_table( array $options, $price ) {
		$rates = WC_Tax::find_rates(
			array(
				'country'   => $options['to_country'],
				'state'     => $options['to_state'],
				'postcode'  => $options['to_zip'],
				'city'      => $options['to_city'],
				'tax_class' => '',
			)
		);

		$rate_ids = array_map( 'intval', array_keys( $rates ) );
		sort( $rate_ids );

		return array(
			'rate_ids' => $rate_ids,
			'tax'      => round( array_sum( WC_Tax::calc_tax( $price, $rates, false ) ), 2 ),
		);
	}

	/**
	 * Replay a recorded Colorado call and check what was sent and what was written.
	 *
	 * @param string $fixture       Fixture file name.
	 * @param array  $expected_rows Rows expected in the table, by name: `rate` and `priority`.
	 */
	private function assert_colorado_replay( $fixture, array $expected_rows ) {
		$recorded = self::fixture( $fixture );
		$line_id  = $this->create_product( (float) $recorded['request']['line_items'][0]['unit_price'] );
		$options  = self::options_from_request( $recorded['request'], $line_id );

		$taxes = $this->integration_answering( self::littleton_store(), $recorded['answer'] )->calculate_tax( $options );

		// The request is the one the recorded answer was given for.
		$this->assertCount( 1, $this->sent, 'Expected exactly one lookup.' );
		$expected_request                        = $recorded['request'];
		$expected_request['line_items'][0]['id'] = $line_id;
		$this->assertEquals( $expected_request, $this->sent[0] );

		// One nexus, the store, and no from_* fields beside it.
		$this->assertCount( 1, $this->sent[0]['nexus_addresses'] );
		$this->assertSame( '80120', $this->sent[0]['nexus_addresses'][0]['zip'] );
		foreach ( array( 'from_country', 'from_state', 'from_zip', 'from_city', 'from_street' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $this->sent[0] );
		}

		// Rows named after TaxJar's jurisdictions, not the city the request was sent with.
		// The 0% city tax gets no row (WOOTAX-416), so no $0 "City Tax" line (#3076).
		$this->assertIsArray( $taxes );
		$this->assertSame( 1, $taxes['has_nexus'] );
		$this->assertSame( $expected_rows, self::rows_for_state( 'CO' ) );

		// What the table charges for the address is TaxJar's amount, under the rate ids the
		// lookup returned for the line.
		$charged  = self::charged_from_table( $options, (float) $recorded['request']['line_items'][0]['unit_price'] );
		$line_ids = array_map( 'intval', array_values( $taxes['rate_ids'][ $line_id ] ) );
		sort( $line_ids );

		$this->assertSame( $charged['rate_ids'], $line_ids );
		$this->assertSame( (float) $recorded['answer']['tax']['amount_to_collect'], $charged['tax'] );
	}

	/**
	 * Littleton store to Aurora 80013: one nexus, the store, and the Aurora rows without city tax.
	 */
	public function test_littleton_store_to_aurora_replays_recorded_answer() {
		$this->assert_colorado_replay(
			'co-littleton-to-aurora-80013.json',
			array(
				'ARAPAHOE AURORA : County Tax'      => array(
					'rate'     => 0.25,
					'priority' => 2,
				),
				'ARAPAHOE AURORA : Special Tax'     => array(
					'rate'     => 1.1,
					'priority' => 3,
				),
				'ARAPAHOE AURORA : State Sales Tax' => array(
					'rate'     => 2.9,
					'priority' => 4,
				),
			)
		);
	}

	/**
	 * Littleton store to Colorado Springs 80903: the El Paso rows without city tax.
	 */
	public function test_littleton_store_to_colorado_springs_replays_recorded_answer() {
		$this->assert_colorado_replay(
			'co-littleton-to-colorado-springs-80903.json',
			array(
				'EL PASO COLORADO SPRINGS : County Tax'  => array(
					'rate'     => 1.23,
					'priority' => 2,
				),
				'EL PASO COLORADO SPRINGS : Special Tax' => array(
					'rate'     => 1.0,
					'priority' => 3,
				),
				'EL PASO COLORADO SPRINGS : State Sales Tax' => array(
					'rate'     => 2.9,
					'priority' => 4,
				),
			)
		);
	}

	/**
	 * San Tan Valley store to Glendale 85301: the store is the nexus, and the rows for the
	 * Glendale address carry the store's jurisdiction, as WOOTAX-308 reported.
	 */
	public function test_san_tan_valley_store_to_glendale_replays_recorded_answer() {
		$recorded = self::fixture( 'az-san-tan-valley-to-glendale-85301.json' );
		$price    = (float) $recorded['answer']['tax']['breakdown']['line_items'][0]['taxable_amount'];
		$line_id  = $this->create_product( $price );
		$options  = array(
			'to_country'      => 'US',
			'to_state'        => 'AZ',
			'to_zip'          => '85301',
			'to_city'         => 'Glendale',
			'to_street'       => '5605 W Northern Ave',
			'shipping_amount' => 0,
			'line_items'      => array(
				array(
					'id'               => $line_id,
					'quantity'         => 1,
					'product_tax_code' => '',
					'unit_price'       => $price,
					'discount'         => 0,
				),
			),
		);

		$taxes = $this->integration_answering( self::san_tan_valley_store(), $recorded['answer'] )->calculate_tax( $options );

		$this->assertCount( 1, $this->sent, 'Expected exactly one lookup.' );
		$this->assertSame(
			array(
				array(
					'country' => 'US',
					'zip'     => '85140',
					'state'   => 'AZ',
					'city'    => 'San Tan Valley',
					'street'  => '200 Example Rd',
				),
			),
			$this->sent[0]['nexus_addresses']
		);
		$this->assertArrayNotHasKey( 'from_state', $this->sent[0] );

		$this->assertIsArray( $taxes );
		$this->assertSame( 1, $taxes['has_nexus'] );
		$this->assertSame(
			array(
				'PINAL SAN TAN VALLEY : County Tax'      => array(
					'rate'     => 1.1,
					'priority' => 2,
				),
				'PINAL SAN TAN VALLEY : State Sales Tax' => array(
					'rate'     => 5.6,
					'priority' => 4,
				),
			),
			self::rows_for_state( 'AZ' )
		);

		$charged  = self::charged_from_table( $options, $price );
		$line_ids = array_map( 'intval', array_values( $taxes['rate_ids'][ $line_id ] ) );
		sort( $line_ids );

		$this->assertSame( $charged['rate_ids'], $line_ids );
		$this->assertSame( (float) $recorded['answer']['tax']['amount_to_collect'], $charged['tax'] );
	}

	/**
	 * With the Option A recipe, a Colorado store sends the Colorado customer's address as
	 * the only nexus.
	 */
	public function test_option_a_recipe_sends_customer_address_for_colorado_store_and_customer() {
		$recorded = self::fixture( 'co-littleton-to-aurora-80013.json' );
		$line_id  = $this->create_product( 50 );
		$options  = array_merge(
			self::aurora_destination(),
			array(
				'shipping_amount' => 0,
				'line_items'      => array(
					array(
						'id'         => $line_id,
						'quantity'   => 1,
						'unit_price' => '50',
					),
				),
			)
		);

		$integration = $this->integration_answering( self::littleton_store(), $recorded['answer'] );
		add_filter( 'woocommerce_taxjar_nexus_address', array( __CLASS__, 'option_a_recipe' ), 10, 2 );

		$integration->calculate_tax( $options );

		$this->assertCount( 1, $this->sent, 'Expected exactly one lookup.' );
		$this->assertSame(
			array(
				array(
					'country' => 'US',
					'state'   => 'CO',
					'zip'     => '80013',
					'city'    => 'Aurora',
					'street'  => '15151 E Alameda Pkwy',
				),
			),
			$this->sent[0]['nexus_addresses']
		);
		$this->assertArrayNotHasKey( 'from_state', $this->sent[0] );
	}

	/**
	 * The Option A recipe leaves the nexus alone for a store outside Colorado: the store
	 * stays the nexus, and the order to Colorado is cross-state, so no lookup is made and
	 * no tax applies.
	 */
	public function test_option_a_recipe_keeps_store_nexus_for_new_york_store() {
		$recorded = self::fixture( 'co-littleton-to-aurora-80013.json' );
		$line_id  = $this->create_product( 50 );
		$options  = array_merge(
			self::aurora_destination(),
			array(
				'shipping_amount' => 0,
				'line_items'      => array(
					array(
						'id'         => $line_id,
						'quantity'   => 1,
						'unit_price' => '50',
					),
				),
			)
		);

		$integration = $this->integration_answering( self::albany_store(), $recorded['answer'] );
		add_filter( 'woocommerce_taxjar_nexus_address', array( __CLASS__, 'option_a_recipe' ), 10, 2 );

		$nexus_after_recipe = null;
		add_filter(
			'woocommerce_taxjar_nexus_address',
			static function ( $nexus_address ) use ( &$nexus_after_recipe ) {
				$nexus_after_recipe = $nexus_address;

				return $nexus_address;
			},
			20
		);

		$taxes = $integration->calculate_tax( $options );

		$this->assertSame( 'NY', $nexus_after_recipe['state'] );
		$this->assertSame( '12207', $nexus_after_recipe['zip'] );

		$this->assertSame( array(), $this->sent, 'A cross-state order was looked up.' );
		$this->assertIsArray( $taxes );
		$this->assertSame( 0, $taxes['has_nexus'] );
		$this->assertSame( array(), $taxes['rate_ids'] );
		$this->assertSame( array(), self::rows_for_state( 'CO' ) );
	}
}
