<?php
/**
 * Tests that pin how automated tax rates are saved to the rate table today (WOOTAX-314).
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Rate_Table_Keying
 *
 * Characterization tests. They change no behaviour: they record how a lookup saves
 * TaxJar's rates to WooCommerce > Settings > Tax on trunk, before WOOTAX-314 changes it.
 *
 * Today each saved rate is LOCATED by the address the customer typed: one location row
 * for the postcode (hyphen removed, ZIP+4 digits kept) and one for the city (upper-cased).
 * It is NAMED after the tax area TaxJar answered with (`COUNTY CITY : <Tax> Tax`). So
 * every new ZIP+4 or city spelling in one tax area adds another set of rows with the
 * same names, and WooCommerce Analytics lists each of them as its own line (WOOTAX-255).
 *
 * Tests whose name starts with `test_today_` pin a behaviour WOOTAX-314 is expected to
 * change. When it does, change the expectation on purpose and say so in that PR; do not
 * relax the assertion. The other tests pin rules WOOTAX-314 must keep.
 *
 * WOOTAX-314 saves rates by tax area behind the wc_services_save_tax_rates_by_tax_area
 * filter, off by default. The test_today_* tests run with it off and still pass. The
 * test_by_tax_area_* tests run with it on, and each names the test_today_* test whose
 * behaviour it changes. The test_merge_tool_* tests cover the tool that merges the rows
 * saved per typed address into the tax areas' sets.
 *
 * The 81323 (Dolores, CO) answers are the August 2026 probes for WOOTAX-315: in town
 * 7.3% (City 4%, Special 0.4%, State 2.9%), outside town 3.3% (Special 0.4%, State 2.9%),
 * both under the tax area MONTEZUMA / DOLORES; the misspelled town "Delores" was answered
 * as DOLORES / RICO at 8.97%. The store is in Denver, CO. TaxJar is not called.
 *
 * @group wootax-314
 */
class WP_Test_WC_Connect_TaxJar_Rate_Table_Keying extends WC_Unit_Test_Case {

	/**
	 * The label of the Dolores set saved second, outside town: the taxes it was saved with,
	 * by the names of its rows.
	 */
	const OUTSIDE_TOWN_SET = 'MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + SPECIAL TAX)';

	/**
	 * The product in every lookup.
	 *
	 * @var WC_Product
	 */
	private $product;

	/**
	 * The integration whose woocommerce_find_rates callback is hooked while rates are saved by tax area.
	 *
	 * @var WC_Connect_TaxJar_Integration|null
	 */
	private $reader = null;

	/**
	 * Request bodies sent to TaxJar, decoded.
	 *
	 * @var array[]
	 */
	private $requests = array();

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
	 * An empty rate table and a $100 product.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();
		WC()->customer->set_is_vat_exempt( false );

		$this->product = WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( 100 );
		$this->product->save();
	}

	/**
	 * Remove the fixture rows and the product.
	 */
	public function tear_down() {
		remove_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );
		if ( null !== $this->reader ) {
			remove_filter( 'woocommerce_find_rates', array( $this->reader, 'add_tax_area_rates' ), 10 );
			$this->reader = null;
		}
		$this->reset_rate_table();
		$this->product->delete( true );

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
	 * Dolores in town (81323, 81323-9733): 7.3%.
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function dolores_in_town() {
		return array(
			'jurisdictions' => array(
				'county' => 'MONTEZUMA',
				'city'   => 'DOLORES',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.073,
				'city_tax_rate'        => 0.04,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.004,
				'state_sales_tax_rate' => 0.029,
			),
		);
	}

	/**
	 * Dolores outside town (81323-9704): 3.3%, under the same tax area.
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function dolores_outside_town() {
		return array(
			'jurisdictions' => array(
				'county' => 'MONTEZUMA',
				'city'   => 'DOLORES',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.033,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.004,
				'state_sales_tax_rate' => 0.029,
			),
		);
	}

	/**
	 * A rural address in 81323 (29211 Highway 184, 81323-9308): 3.3%, answered with the
	 * county alone and no city.
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function dolores_rural_county_only() {
		return array(
			'jurisdictions' => array(
				'county' => 'MONTEZUMA',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.033,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.004,
				'state_sales_tax_rate' => 0.029,
			),
		);
	}

	/**
	 * The misspelled town "Delores" in 81323: answered as another tax area, 8.97%.
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function delores_typo() {
		return array(
			'jurisdictions' => array(
				'county' => 'DOLORES',
				'city'   => 'RICO',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.0897,
				'city_tax_rate'        => 0.05,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0107,
				'state_sales_tax_rate' => 0.029,
			),
		);
	}

	/**
	 * An exempt line: every rate 0%.
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function dolores_exempt() {
		return array(
			'jurisdictions' => array(
				'county' => 'MONTEZUMA',
				'city'   => 'DOLORES',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.0,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.0,
			),
		);
	}

	/**
	 * An integration whose TaxJar gives one answer for every line of the request.
	 *
	 * A new integration remembers nothing from an earlier one, as a new request.
	 *
	 * @param array $answer Jurisdictions and rates, as the fixtures above, and optionally
	 *                      `freight_taxable` (false when left out). Empty jurisdictions
	 *                      are left out of the answer.
	 * @param array $store  Store address.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function integration( array $answer, array $store = array() ) {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		$integration->method( 'get_store_settings' )->willReturn(
			array_merge(
				array(
					'country'  => 'US',
					'state'    => 'CO',
					'postcode' => '80202',
					'city'     => 'Denver',
					'street'   => '1437 Bannock St',
				),
				$store
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) use ( $answer ) {
				$body             = json_decode( $json, true );
				$this->requests[] = $body;
				$lines            = array();
				foreach ( $body['line_items'] ?? array() as $line_item ) {
					$lines[] = array_merge(
						array(
							'id'             => $line_item['id'],
							'taxable_amount' => (float) $line_item['unit_price'],
						),
						$answer['rates']
					);
				}

				$tax = array(
					'rate'            => $answer['rates']['combined_tax_rate'],
					'freight_taxable' => $answer['freight_taxable'] ?? false,
					'has_nexus'       => true,
					'breakdown'       => array( 'line_items' => $lines ),
				);
				if ( ! empty( $answer['jurisdictions'] ) ) {
					$tax['jurisdictions'] = $answer['jurisdictions'];
				}

				return array( 'body' => wp_json_encode( array( 'tax' => $tax ) ) );
			}
		);

		return $integration;
	}

	/**
	 * Look up the tax on the product at an address, as checkout does.
	 *
	 * @param array  $answer  Jurisdictions and rates TaxJar answers with.
	 * @param string $zip     Postcode as typed.
	 * @param string $city    City as typed.
	 * @param string $state   State.
	 * @param array  $store   Store address.
	 * @param string $country Country.
	 * @return array calculate_tax() result.
	 */
	private function look_up( array $answer, $zip, $city, $state = 'CO', array $store = array(), $country = 'US' ) {
		return $this->look_up_with( $this->integration( $answer, $store ), $zip, $city, $state, $country );
	}

	/**
	 * Look up the tax on the product at an address with a given integration, as checkout does.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration, see integration().
	 * @param string                        $zip         Postcode as typed.
	 * @param string                        $city        City as typed.
	 * @param string                        $state       State.
	 * @param string                        $country     Country.
	 * @return array calculate_tax() result.
	 */
	private function look_up_with( $integration, $zip, $city, $state = 'CO', $country = 'US' ) {
		$taxes = $integration->calculate_tax(
			array(
				'to_country'      => $country,
				'to_state'        => $state,
				'to_zip'          => $zip,
				'to_city'         => $city,
				'to_street'       => '',
				'shipping_amount' => 0,
				'line_items'      => array(
					array(
						'id'               => $this->line_id(),
						'quantity'         => 1,
						'product_tax_code' => '',
						'unit_price'       => 100.0,
						'discount'         => 0,
					),
				),
			)
		);

		$this->assertIsArray( $taxes, 'The lookup did not complete.' );

		return $taxes;
	}

	/**
	 * The id the product's line is sent to TaxJar with.
	 *
	 * @return string
	 */
	private function line_id() {
		return $this->product->get_id() . '-' . substr( md5( 'product' ), 0, 12 ) . '-0';
	}

	/**
	 * Every rate row with its locations, oldest first.
	 *
	 * @return array[] Rows with id, name, priority, rate, shipping, postcodes and cities.
	 */
	private function rows() {
		global $wpdb;

		$rates = $wpdb->get_results( "SELECT tax_rate_id, tax_rate_name, tax_rate_priority, tax_rate, tax_rate_shipping, tax_rate_state FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$rows = array();
		foreach ( $rates as $rate ) {
			$id          = (int) $rate['tax_rate_id'];
			$rows[ $id ] = array(
				'id'        => $id,
				'name'      => (string) $rate['tax_rate_name'],
				'state'     => (string) $rate['tax_rate_state'],
				'priority'  => (int) $rate['tax_rate_priority'],
				'rate'      => (float) $rate['tax_rate'],
				'shipping'  => (int) $rate['tax_rate_shipping'],
				'postcodes' => array(),
				'cities'    => array(),
			);
		}

		$locations = $wpdb->get_results( "SELECT tax_rate_id, location_type, location_code FROM {$wpdb->prefix}woocommerce_tax_rate_locations ORDER BY location_id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $locations as $location ) {
			$key = 'postcode' === $location['location_type'] ? 'postcodes' : 'cities';

			$rows[ (int) $location['tax_rate_id'] ][ $key ][] = (string) $location['location_code'];
		}

		return array_values( $rows );
	}

	/**
	 * The rows located at exactly one postcode and city, as `name => rate`, by priority.
	 *
	 * @param string $postcode Postcode as stored.
	 * @param string $city     City as stored.
	 * @return array<string, float>
	 */
	private function rates_located_at( $postcode, $city ) {
		$rates = array();
		foreach ( $this->rows() as $row ) {
			if ( array( $postcode ) === $row['postcodes'] && array( $city ) === $row['cities'] ) {
				$rates[ $row['priority'] . ' ' . $row['name'] ] = $row['rate'];
			}
		}
		ksort( $rates );

		return $rates;
	}

	/**
	 * Ids of the rows located at exactly one postcode and city, by priority.
	 *
	 * @param string $postcode Postcode as stored.
	 * @param string $city     City as stored.
	 * @return int[]
	 */
	private function ids_located_at( $postcode, $city ) {
		$ids = array();
		foreach ( $this->rows() as $row ) {
			if ( array( $postcode ) === $row['postcodes'] && array( $city ) === $row['cities'] ) {
				$ids[ $row['priority'] ] = $row['id'];
			}
		}
		ksort( $ids );

		return array_values( $ids );
	}

	/**
	 * What an order taxed from the table (a lookup TaxJar does not answer, a REST or POS order) is charged at an address.
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @param string $state    State.
	 * @return float Sum of the matched rates, as a percentage.
	 */
	private function table_rate( $postcode, $city, $state = 'CO' ) {
		return round( (float) array_sum( wp_list_pluck( $this->table_rates( $postcode, $city, $state ), 'rate' ) ), 4 );
	}

	/**
	 * The rate ids such an order is charged under at an address, by priority. WooCommerce
	 * Analytics groups the order's taxes by these ids (WOOTAX-255).
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @param string $state    State.
	 * @return int[]
	 */
	private function table_rate_ids( $postcode, $city, $state = 'CO' ) {
		return array_map( 'intval', array_keys( $this->table_rates( $postcode, $city, $state ) ) );
	}

	/**
	 * The rows WooCommerce matches at an address, by rate id.
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @param string $state    State.
	 * @return array[]
	 */
	private function table_rates( $postcode, $city, $state = 'CO' ) {
		return WC_Tax::find_rates(
			\Automattic\WCServices\Tax\Address::from_options(
				array(
					'to_country' => 'US',
					'to_state'   => $state,
					'to_zip'     => $postcode,
					'to_city'    => $city,
				)
			)->to_find_rates_args( '' )
		);
	}

	/**
	 * Whether this WooCommerce matches a ZIP+4 to rows limited to its 5-digit ZIP.
	 *
	 * WooCommerce 11.3.1 started to ("Match ZIP+4 postcodes against shipping zones and tax
	 * rates limited to their 5-digit ZIP code"). Before it, 81323-9733 matched no row
	 * limited to 81323. CI tests both, so a test whose answer depends on it asks here.
	 *
	 * @return bool
	 */
	private static function zip_plus_4_matches_its_zip() {
		return in_array( '81323', wc_get_wildcard_postcodes( '813239733', 'US' ), true );
	}

	/**
	 * A merchant's own row for all of Colorado (no postcode, no city).
	 *
	 * @param int $priority Priority.
	 * @return int Row id.
	 */
	private function insert_state_wide_row( $priority ) {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate_name'     => 'Colorado',
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => 1.0,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Today a lookup saves each tax in a row located at the postcode and city the customer
	 * typed (one location row each).
	 *
	 * WOOTAX-314 is expected to change where the rows are located. Which taxes get a row,
	 * and at what rate, is pinned by
	 * test_a_tax_answered_at_zero_gets_no_row_and_rows_follow_the_answer_on_shipping().
	 */
	public function test_today_rows_are_located_at_the_typed_postcode_and_city() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );

		$rows = $this->rows();
		$this->assertNotEmpty( $rows );

		foreach ( $rows as $row ) {
			$this->assertSame( array( 'CO', array( '81323' ), array( 'DOLORES' ) ), array( $row['state'], $row['postcodes'], $row['cities'] ), $row['name'] );
		}
	}

	/**
	 * A lookup saves each tax TaxJar answered above 0% in a row of its own, at the priority
	 * of its place among the US taxes (City 1, County 2, Special 3, State 4). A tax answered
	 * at 0% (County here) gets no row (WOOTAX-416). Each row is taxed on shipping when the
	 * answer says shipping is taxable, and not when it says it is not.
	 *
	 * This must stay true after WOOTAX-314, wherever the rows are located.
	 *
	 * @dataProvider provide_freight_taxable
	 *
	 * @param bool $freight_taxable Whether the answer taxes shipping.
	 * @param int  $shipping        The rows' Shipping setting.
	 */
	public function test_a_tax_answered_at_zero_gets_no_row_and_rows_follow_the_answer_on_shipping( $freight_taxable, $shipping ) {
		$answer                    = self::dolores_in_town();
		$answer['freight_taxable'] = $freight_taxable;

		$this->look_up( $answer, '81323', 'Dolores' );

		$this->assertSame(
			array(
				array( 1, 'MONTEZUMA DOLORES : City Tax', 4.0, $shipping ),
				array( 3, 'MONTEZUMA DOLORES : Special Tax', 0.4, $shipping ),
				array( 4, 'MONTEZUMA DOLORES : State Sales Tax', 2.9, $shipping ),
			),
			array_map(
				static function ( $row ) {
					return array( $row['priority'], $row['name'], $row['rate'], $row['shipping'] );
				},
				$this->rows()
			)
		);
	}

	/**
	 * Answers that tax shipping and answers that do not.
	 *
	 * @return array
	 */
	public function provide_freight_taxable() {
		return array(
			'shipping not taxed' => array( false, 0 ),
			'shipping taxed'     => array( true, 1 ),
		);
	}

	/**
	 * A lookup leaves a merchant's own state-wide rows as they are: one at the priority of
	 * an answered tax (State, 4) and one above the answered taxes (5), which the lookup
	 * keeps off the looked-up addresses with rows of its own.
	 *
	 * This must stay true after WOOTAX-314.
	 */
	public function test_a_lookup_leaves_a_merchants_state_wide_row_as_it_is() {
		$merchant_ids = array( $this->insert_state_wide_row( 4 ), $this->insert_state_wide_row( 5 ) );
		$before       = array_map( array( WC_Tax::class, '_get_tax_rate' ), $merchant_ids );

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertSame( $before, array_map( array( WC_Tax::class, '_get_tax_rate' ), $merchant_ids ), 'A merchant\'s row changed.' );

		foreach ( $this->rows() as $row ) {
			if ( in_array( $row['id'], $merchant_ids, true ) ) {
				$this->assertSame( array( array(), array() ), array( $row['postcodes'], $row['cities'] ), 'A merchant\'s row got a location.' );
			}
		}
	}

	/**
	 * A second lookup for the same typed address reuses its rows and adds none, also when
	 * the city is typed in another case or with extra spaces: the city is stored trimmed
	 * and upper-cased.
	 *
	 * This must stay true after WOOTAX-314 (the issue's "a second checkout inserts zero
	 * new rows").
	 */
	public function test_second_lookup_for_the_same_typed_address_adds_no_rows() {
		$first = $this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$ids   = wp_list_pluck( $this->rows(), 'id' );

		$second = $this->look_up( self::dolores_in_town(), '81323', '  dolores ' );

		$this->assertSame( $ids, wp_list_pluck( $this->rows(), 'id' ), 'A row was added or removed.' );
		$this->assertSame( $first['rate_ids'], $second['rate_ids'], 'The lookup charged other rows.' );
	}

	/**
	 * Today each ZIP+4 in one tax area gets its own set of rows. The postcode is stored
	 * without its hyphen and with its +4 digits, so 81323, 81323-9733 and 81323-9704 are
	 * three places to the rate table, though TaxJar answers all three with the tax area
	 * MONTEZUMA / DOLORES. Each set keeps its own address's rates: 81323-9704 is outside
	 * town and has no City tax, so its set has no City row.
	 *
	 * WOOTAX-314 is expected to change this: what replaces it (one set per tax area, or
	 * per ZIP code and tax area) is a decision.
	 */
	public function test_today_each_zip_plus_4_in_one_tax_area_gets_its_own_rows() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$this->assertCount( 8, $this->rows() );

		$in_town = array(
			'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
			'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
			'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
		);
		$this->assertSame( $in_town, $this->rates_located_at( '81323', 'DOLORES' ), '81323' );
		$this->assertSame( $in_town, $this->rates_located_at( '813239733', 'DOLORES' ), '81323-9733' );
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_located_at( '813239704', 'DOLORES' ),
			'81323-9704'
		);
	}

	/**
	 * Today each city spelling in one ZIP gets its own set of rows. A misspelled town is
	 * its own place to the rate table, and TaxJar can answer it as another tax area: its
	 * rows are named DOLORES RICO but located at 81323 / DELORES, beside the rows of the
	 * correct spelling.
	 *
	 * WOOTAX-314 is expected to change this for spellings TaxJar answers with the same tax area.
	 */
	public function test_today_each_city_spelling_in_one_zip_gets_its_own_rows() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores Town' );
		$this->look_up( self::delores_typo(), '81323', 'Delores' );

		$this->assertCount( 9, $this->rows() );

		$in_town = array(
			'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
			'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
			'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
		);
		$this->assertSame( $in_town, $this->rates_located_at( '81323', 'DOLORES' ) );
		$this->assertSame( $in_town, $this->rates_located_at( '81323', 'DOLORES TOWN' ) );
		$this->assertSame(
			array(
				'1 DOLORES RICO : City Tax'        => 5.0,
				'3 DOLORES RICO : Special Tax'     => 1.07,
				'4 DOLORES RICO : State Sales Tax' => 2.9,
			),
			$this->rates_located_at( '81323', 'DELORES' )
		);
	}

	/**
	 * Today orders in one tax area are taxed under a different rate id for each typed
	 * address, with the same name. WooCommerce Analytics groups taxes by rate id, so one
	 * town shows up as one line per typed address (the open part of WOOTAX-255).
	 *
	 * WOOTAX-314 is expected to change this.
	 */
	public function test_today_one_tax_area_is_charged_under_a_rate_id_per_typed_address() {
		$first  = $this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$second = $this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$third  = $this->look_up( self::dolores_in_town(), '81323', 'Dolores Town' );

		$state_ids = array();
		foreach ( array( $first, $second, $third ) as $taxes ) {
			$ids         = $taxes['rate_ids'][ $this->line_id() ];
			$state_ids[] = (int) $ids[3];

			$this->assertSame( 'MONTEZUMA DOLORES : State Sales Tax', WC_Tax::_get_tax_rate( $ids[3] )['tax_rate_name'] );
		}

		$this->assertCount( 3, array_unique( $state_ids ), 'Expected one State rate id per typed address.' );
	}

	/**
	 * Today the rate table taxes only the typed address a lookup saved rows for. That is
	 * what WooCommerce charges when TaxJar does not answer (an outage or a timeout) and
	 * what a REST or POS order is charged. Another ZIP+4 or spelling in the same tax area,
	 * never looked up, matches no row: a ZIP+4's rows do not cover the plain ZIP or another
	 * ZIP+4. (From WooCommerce 11.3.1 the plain ZIP's rows do cover its ZIP+4s, see
	 * test_today_from_wc_11_3_1_the_plain_zips_rows_also_tax_its_zip_plus_4s().)
	 *
	 * The matched-rates path (`allow_street_address_for_matched_rates()`, used for price
	 * display, shipping tax and coupons) finds the same rows.
	 *
	 * WOOTAX-314 is expected to change which addresses a saved set covers.
	 */
	public function test_today_the_table_taxes_only_the_typed_address_that_was_looked_up() {
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), 'The looked-up address' );
		$this->assertSame( 7.3, $this->table_rate( '813239733', 'DOLORES' ), 'The same address, typed without the hyphen' );
		$this->assertSame( 0.0, $this->table_rate( '81323', 'Dolores' ), 'The plain ZIP' );
		$this->assertSame( 0.0, $this->table_rate( '81323-9704', 'Dolores' ), 'Another ZIP+4' );
		$this->assertSame( 0.0, $this->table_rate( '81323-9733', 'Dolores Town' ), 'Another spelling' );

		$integration = $this->integration( self::dolores_in_town() );
		foreach (
			array(
				'looked up'     => array( array( 'US', 'CO', '81323-9733', 'Dolores' ), 7.3 ),
				'another ZIP+4' => array( array( 'US', 'CO', '81323-9704', 'Dolores' ), 0.0 ),
			) as $case => list( $tuple, $expected )
		) {
			$inject = static function () use ( $tuple ) {
				return $tuple;
			};
			add_filter( 'woocommerce_get_tax_location', $inject, 99 );
			try {
				$matched = $integration->allow_street_address_for_matched_rates( array(), '' );
			} finally {
				remove_filter( 'woocommerce_get_tax_location', $inject, 99 );
			}

			$this->assertSame( $expected, round( (float) array_sum( wp_list_pluck( $matched, 'rate' ) ), 4 ), $case );
		}
	}

	/**
	 * Today the rows saved for the plain ZIP also tax its ZIP+4s, from WooCommerce 11.3.1,
	 * which matches a ZIP+4 to rows limited to its 5-digit ZIP. Before 11.3.1 they do not.
	 *
	 * A ZIP+4 never looked up gets the plain ZIP's rates. A ZIP+4 looked up after the plain
	 * ZIP is charged under the plain ZIP's rows, not its own: both match it equally well,
	 * and WooCommerce takes the older row. So its orders are grouped under the plain ZIP's
	 * rate ids in WooCommerce Analytics (WOOTAX-255). At a priority where the ZIP+4 has no
	 * row, the plain ZIP's row matches too: 81323-9704 is outside town and TaxJar answers
	 * no City tax for it, so it gets no City row, and the table charges it the in-town City
	 * tax of 81323 (7.3% instead of 3.3%). Checkout charges the rate ids TaxJar answered,
	 * so this is what an order taxed from the table is charged (a lookup TaxJar does not
	 * answer, a REST or POS order).
	 *
	 * WOOTAX-314 is expected to change which addresses a saved set covers.
	 */
	public function test_today_from_wc_11_3_1_the_plain_zips_rows_also_tax_its_zip_plus_4s() {
		$covered = self::zip_plus_4_matches_its_zip();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$plain_zip = $this->ids_located_at( '81323', 'DOLORES' );

		$this->assertSame( $covered ? 7.3 : 0.0, $this->table_rate( '81323-9704', 'Dolores' ), 'A ZIP+4 never looked up' );

		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertSame(
			$covered ? $plain_zip : $this->ids_located_at( '813239733', 'DOLORES' ),
			$this->table_rate_ids( '81323-9733', 'Dolores' ),
			'The rate ids of a ZIP+4 looked up in town'
		);

		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$this->assertSame( $covered ? 7.3 : 3.3, $this->table_rate( '81323-9704', 'Dolores' ), 'A ZIP+4 looked up outside town' );
		$this->assertSame(
			$covered ? $plain_zip : $this->ids_located_at( '813239704', 'DOLORES' ),
			$this->table_rate_ids( '81323-9704', 'Dolores' ),
			'The rate ids of a ZIP+4 looked up outside town'
		);
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ), 'The plain ZIP' );
		$this->assertSame( $plain_zip, $this->table_rate_ids( '81323', 'Dolores' ), 'The rate ids of the plain ZIP' );
	}

	/**
	 * Each typed address's rows hold the last rate above 0% answered for that address
	 * only. A lookup at another address in the tax area does not change them, so the
	 * table keeps 7.3% in town and 3.3% outside town.
	 *
	 * WOOTAX-314 is expected to change this if rows are shared by a tax area: the two
	 * addresses would share one row per tax.
	 */
	public function test_today_rows_of_one_typed_address_keep_its_own_rate() {
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), 'In town' );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), 'Outside town' );
	}

	/**
	 * A 0% answer saves no row (WOOTAX-416). An exempt order at a new typed address in the
	 * tax area adds nothing, and the rows of the other addresses keep their rates.
	 *
	 * This must stay true after WOOTAX-314, where it matters more: a shared row would
	 * carry a 0% answer to every address in the tax area.
	 */
	public function test_zero_rate_answer_saves_no_rows_and_leaves_other_addresses_alone() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$before = $this->rows();

		$taxes = $this->look_up( self::dolores_exempt(), '81323-9733', 'Dolores' );

		$this->assertSame( $before, $this->rows(), 'The exempt answer changed the table.' );
		// An empty list is TaxJar's answer that the line is not taxed.
		$this->assertSame( array(), $taxes['rate_ids'][ $this->line_id() ], 'An exempt line got rate ids.' );
	}

	/**
	 * Today a lookup that answers fewer taxes removes the extra rows only for the typed
	 * address it answered for (WOOTAX-355 "our rows" = located at exactly that postcode
	 * and city). The same tax's row at another ZIP+4 in the tax area stays.
	 *
	 * WOOTAX-314 is expected to change which rows count as the address's own.
	 */
	public function test_today_removing_rows_a_lookup_no_longer_returns_stays_within_the_typed_address() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$fewer          = self::dolores_in_town();
		$fewer['rates'] = array(
			'combined_tax_rate' => 0.044,
			'city_tax_rate'     => 0.04,
			'county_tax_rate'   => 0.0,
			'special_tax_rate'  => 0.004,
		);
		$this->look_up( $fewer, '81323', 'Dolores' );

		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'    => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
			),
			$this->rates_located_at( '81323', 'DOLORES' ),
			'The State row of the address answered with fewer taxes was not removed.'
		);
		$this->assertArrayHasKey( '4 MONTEZUMA DOLORES : State Sales Tax', $this->rates_located_at( '813239733', 'DOLORES' ), 'Another ZIP+4 lost its State row.' );
	}

	/**
	 * Today a merchant's rate for all of Colorado above the answered taxes is kept off each
	 * typed address by a 0% row of its own (WOOTAX-342 / WOOTAX-355). That the merchant's
	 * row is not changed is pinned by test_a_lookup_leaves_a_merchants_state_wide_row_as_it_is().
	 *
	 * Before WooCommerce 11.3.1, the plain ZIP and its ZIP+4 get two such rows with the same
	 * name. From 11.3.1 the ZIP+4 matches the plain ZIP's 0% row, which outranks the
	 * merchant's row there too, so it gets none of its own. The table charges both
	 * addresses the answered 7.3% either way. A ZIP+4 never looked up gets the merchant's
	 * rate before 11.3.1, and the plain ZIP's 7.3% from 11.3.1.
	 *
	 * WOOTAX-314 is expected to change how many of these rows a tax area gets.
	 */
	public function test_today_a_state_wide_rate_is_kept_off_each_typed_address_by_its_own_zero_rate_row() {
		$this->insert_state_wide_row( 5 );

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$nullified = array();
		foreach ( $this->rows() as $row ) {
			if ( 'MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' === $row['name'] ) {
				$this->assertSame( array( 5, 0.0, 0 ), array( $row['priority'], $row['rate'], $row['shipping'] ) );
				$nullified[] = $row['postcodes'][0] . ' ' . $row['cities'][0];
			}
		}
		sort( $nullified );

		$this->assertSame( self::zip_plus_4_matches_its_zip() ? array( '81323 DOLORES' ) : array( '81323 DOLORES', '813239733 DOLORES' ), $nullified );
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ), 'The state-wide rate added to the town.' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), 'The state-wide rate added to the ZIP+4.' );
		// From WooCommerce 11.3.1 the plain ZIP's rows cover a ZIP+4 never looked up.
		$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 1.0, $this->table_rate( '81323-9704', 'Dolores' ), 'An address never looked up.' );
	}

	/**
	 * In a state that taxes at the store's location (Illinois), TaxJar answers with the
	 * store's tax area for an in-state customer. Today the rows are named after the
	 * store's tax area (COOK COUNTY CHICAGO) but located at the customer's typed address
	 * (Peoria), one set per customer address.
	 *
	 * WOOTAX-314 is expected to change this: keyed by tax area, every in-state address
	 * would share the store's set, and a store move would have to re-key it.
	 */
	public function test_today_origin_sourced_answer_is_named_after_the_store_and_located_at_the_customer() {
		$store   = array(
			'state'    => 'IL',
			'postcode' => '60601',
			'city'     => 'Chicago',
			'street'   => '100 W Randolph St',
		);
		$chicago = array(
			'jurisdictions' => array(
				'county' => 'COOK COUNTY',
				'city'   => 'CHICAGO',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.1025,
				'city_tax_rate'        => 0.0125,
				'county_tax_rate'      => 0.0175,
				'special_tax_rate'     => 0.01,
				'state_sales_tax_rate' => 0.0625,
			),
		);

		$this->look_up( $chicago, '61602', 'Peoria', 'IL', $store );
		$this->look_up( $chicago, '61604', 'Peoria', 'IL', $store );

		$expected = array(
			'1 COOK COUNTY CHICAGO : City Tax'        => 1.25,
			'2 COOK COUNTY CHICAGO : County Tax'      => 1.75,
			'3 COOK COUNTY CHICAGO : Special Tax'     => 1.0,
			'4 COOK COUNTY CHICAGO : State Sales Tax' => 6.25,
		);
		$this->assertSame( $expected, $this->rates_located_at( '61602', 'PEORIA' ) );
		$this->assertSame( $expected, $this->rates_located_at( '61604', 'PEORIA' ) );
		$this->assertCount( 8, $this->rows() );
	}

	/**
	 * Names of the rows a lookup writes. A US name carries the tax area from the answer and
	 * nothing of the typed address: the county alone when the answer has no city (a rural
	 * address, 81323-9308 at 29211 Highway 184, typed with the town Dolores), no prefix
	 * when it has neither. Outside the US the name is upper-cased, and a country-level rate
	 * in a VAT country is "VAT".
	 *
	 * This must stay true after WOOTAX-314 (WOOTAX-274 naming).
	 *
	 * @dataProvider provide_rate_names
	 *
	 * @param array    $answer   Jurisdictions and rates TaxJar answers with.
	 * @param array    $address  Country, state, postcode and city as typed.
	 * @param string[] $expected Names of the rows the line is taxed under, by priority.
	 */
	public function test_rate_name_carries_the_tax_area_of_the_answer( array $answer, array $address, array $expected ) {
		list( $country, $state, $zip, $city ) = $address;

		$taxes = $this->look_up( $answer, $zip, $city, $state, array(), $country );

		$this->assertSame(
			$expected,
			array_map(
				static function ( $id ) {
					return WC_Tax::_get_tax_rate( $id )['tax_rate_name'];
				},
				array_values( $taxes['rate_ids'][ $this->line_id() ] )
			),
			'The names the line is taxed under.'
		);
		$this->assertSame( $expected, wp_list_pluck( $this->rows(), 'name' ), 'The names of the rows saved.' );
	}

	/**
	 * Rate names.
	 *
	 * @return array
	 */
	public function provide_rate_names() {
		$no_tax_area                  = self::dolores_in_town();
		$no_tax_area['jurisdictions'] = array();

		return array(
			'county and city' => array(
				self::dolores_in_town(),
				array( 'US', 'CO', '81323', 'Dolores' ),
				array( 'MONTEZUMA DOLORES : City Tax', 'MONTEZUMA DOLORES : Special Tax', 'MONTEZUMA DOLORES : State Sales Tax' ),
			),
			'county only'     => array(
				self::dolores_rural_county_only(),
				array( 'US', 'CO', '81323-9308', 'Dolores' ),
				array( 'MONTEZUMA : Special Tax', 'MONTEZUMA : State Sales Tax' ),
			),
			'no tax area'     => array(
				$no_tax_area,
				array( 'US', 'CO', '81323', 'Dolores' ),
				array( 'City Tax', 'Special Tax', 'State Sales Tax' ),
			),
			'outside the US'  => array(
				array(
					'jurisdictions' => array(
						'country' => 'CA',
						'state'   => 'ON',
					),
					'rates'         => array(
						'combined_tax_rate' => 0.13,
						'gst_tax_rate'      => 0.05,
						'pst_tax_rate'      => 0.08,
					),
				),
				array( 'CA', 'ON', 'K1A 0B1', 'Ottawa' ),
				array( 'GST TAX', 'PST TAX' ),
			),
			'VAT country'     => array(
				array(
					'jurisdictions' => array( 'country' => 'DE' ),
					'rates'         => array(
						'combined_tax_rate' => 0.19,
						'country_tax_rate'  => 0.19,
					),
				),
				array( 'DE', '', '10115', 'Berlin' ),
				array( 'VAT' ),
			),
		);
	}

	/*
	 * Rates saved by tax area (WOOTAX-314), with the wc_services_save_tax_rates_by_tax_area
	 * filter on. Each test_by_tax_area_* test names the test_today_* test whose behaviour
	 * it changes. With the filter off (the default) the test_today_* tests above still pass.
	 */

	/**
	 * Turn saving by tax area on, and hook the table's reader as init() does.
	 */
	private function save_rates_by_tax_area() {
		add_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );

		$this->reader = $this->integration( self::dolores_in_town() );
		add_filter( 'woocommerce_find_rates', array( $this->reader, 'add_tax_area_rates' ), 10, 2 );
	}

	/**
	 * The rows located only at a tax area's label, with no postcode, as `priority name => rate`.
	 *
	 * @param string $label City location.
	 * @param string $state State.
	 * @return array<string, float>
	 */
	private function rates_at_area( $label, $state = 'CO' ) {
		$rates = array();
		foreach ( $this->rows() as $row ) {
			if ( array() === $row['postcodes'] && array( $label ) === $row['cities'] && $state === $row['state'] ) {
				$rates[ $row['priority'] . ' ' . $row['name'] ] = $row['rate'];
			}
		}
		ksort( $rates );

		return $rates;
	}

	/**
	 * What the matched-rates path (price display, shipping tax, coupons) charges at a location.
	 *
	 * @param array $tuple Country, state, postcode and city, as WooCommerce's tax location.
	 * @return float Sum of the matched rates, as a percentage.
	 */
	private function matched_rate( array $tuple ) {
		$inject = static function () use ( $tuple ) {
			return $tuple;
		};
		add_filter( 'woocommerce_get_tax_location', $inject, 99 );
		try {
			$matched = $this->integration( self::dolores_in_town() )->allow_street_address_for_matched_rates( array(), '' );
		} finally {
			remove_filter( 'woocommerce_get_tax_location', $inject, 99 );
		}

		return round( (float) array_sum( wp_list_pluck( $matched, 'rate' ) ), 4 );
	}

	/**
	 * The tax area set a typed address is matched to.
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @return array|null
	 */
	private function tax_area_of( $postcode, $city ) {
		return $this->tax_area_of_address( 'US', 'CO', $postcode, $city );
	}

	/**
	 * The tax area set a typed address in any country is matched to.
	 *
	 * @param string $country  Country.
	 * @param string $state    State.
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @return array|null
	 */
	private function tax_area_of_address( $country, $state, $postcode, $city ) {
		return ( new \Automattic\WCServices\Tax\TaxAreaLookup() )->get(
			\Automattic\WCServices\Tax\Address::from_options(
				array(
					'to_country' => $country,
					'to_state'   => $state,
					'to_zip'     => $postcode,
					'to_city'    => $city,
				)
			)
		);
	}

	/**
	 * Run the merge tool, as the WooCommerce > Status > Tools tool and WP-CLI do.
	 *
	 * @param bool          $dry_run     Only report.
	 * @param callable|null $transaction Runs the merge's transaction statements, see savepoints(). Default: the plugin's.
	 * @return array The report.
	 */
	private function merge( $dry_run, $transaction = null ) {
		$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'get_tax_area_rates' );
		$method->setAccessible( true );
		$rates = $method->invoke( $this->integration( self::dolores_in_town() ) );

		if ( null !== $transaction ) {
			$property = new ReflectionProperty( $rates, 'transaction' );
			$property->setAccessible( true );
			$property->setValue( $rates, $transaction );
		}

		return $rates->merge( $dry_run );
	}

	/**
	 * The merge's transactions as savepoints.
	 *
	 * Each test runs inside a transaction, which a START TRANSACTION would commit, and
	 * WooCommerce's test bootstrap turns wc_transaction_query() off. A savepoint undoes
	 * what a stopped step wrote, as MySQL undoes an uncommitted transaction when the
	 * stopped request's database connection closes.
	 *
	 * @return callable fn( string $type ): void, $type one of start, commit and rollback.
	 */
	private static function savepoints() {
		return static function ( $type ) {
			global $wpdb;

			$queries = array(
				'start'    => 'SAVEPOINT wcs_tax_area_merge',
				'commit'   => 'RELEASE SAVEPOINT wcs_tax_area_merge',
				'rollback' => 'ROLLBACK TO SAVEPOINT wcs_tax_area_merge',
			);
			$wpdb->query( $queries[ $type ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		};
	}

	/**
	 * Dolores in town as in-town rows used to be: the fixture with another State rate.
	 *
	 * @param float $state_rate State rate.
	 * @return array
	 */
	private static function dolores_in_town_with_state_rate( $state_rate ) {
		$answer                                  = self::dolores_in_town();
		$answer['rates']['state_sales_tax_rate'] = $state_rate;
		$answer['rates']['combined_tax_rate']    = 0.04 + 0.004 + $state_rate;

		return $answer;
	}

	/**
	 * By tax area, a lookup saves its rows at the tax area TaxJar answered with: no
	 * postcode, the area in the City location, the same names, priorities and rates.
	 * Changes test_today_rows_are_located_at_the_typed_postcode_and_city().
	 */
	public function test_by_tax_area_rows_are_located_at_the_tax_area() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );

		$this->assertSame(
			array(
				array( 'MONTEZUMA DOLORES : City Tax', 'CO', 1, 4.0, 0, array(), array( 'MONTEZUMA DOLORES' ) ),
				array( 'MONTEZUMA DOLORES : Special Tax', 'CO', 3, 0.4, 0, array(), array( 'MONTEZUMA DOLORES' ) ),
				array( 'MONTEZUMA DOLORES : State Sales Tax', 'CO', 4, 2.9, 0, array(), array( 'MONTEZUMA DOLORES' ) ),
			),
			array_map(
				static function ( $row ) {
					return array( $row['name'], $row['state'], $row['priority'], $row['rate'], $row['shipping'], $row['postcodes'], $row['cities'] );
				},
				$this->rows()
			)
		);
	}

	/**
	 * By tax area, every ZIP+4 and spelling TaxJar answers with the same tax area and the
	 * same taxes shares one set of rows, and is charged under one rate id per tax, so
	 * Analytics shows the town once per tax. A second lookup adds no rows. A misspelled
	 * town TaxJar answers as another tax area gets that area's set.
	 * Changes test_today_each_zip_plus_4_in_one_tax_area_gets_its_own_rows(),
	 * test_today_each_city_spelling_in_one_zip_gets_its_own_rows() and
	 * test_today_one_tax_area_is_charged_under_a_rate_id_per_typed_address().
	 */
	public function test_by_tax_area_zip_plus_4s_and_spellings_share_one_set() {
		$this->save_rates_by_tax_area();

		$first = $this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$ids   = wp_list_pluck( $this->rows(), 'id' );

		foreach ( array( array( '81323-9733', 'Dolores' ), array( '81323', '  dolores ' ), array( '81323', 'Dolores Town' ), array( '81323-9733', 'Dolores' ) ) as list( $zip, $city ) ) {
			$taxes = $this->look_up( self::dolores_in_town(), $zip, $city );

			$this->assertSame( $first['rate_ids'], $taxes['rate_ids'], "$zip $city was charged under other rows." );
		}

		$this->assertSame( $ids, wp_list_pluck( $this->rows(), 'id' ), 'A row was added or removed.' );

		$this->look_up( self::delores_typo(), '81323', 'Delores' );

		$this->assertCount( 6, $this->rows() );
		$this->assertSame(
			array(
				'1 DOLORES RICO : City Tax'        => 5.0,
				'3 DOLORES RICO : Special Tax'     => 1.07,
				'4 DOLORES RICO : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( 'DOLORES RICO' )
		);
	}

	/**
	 * By tax area, an address where TaxJar answers another set of taxes than the area's
	 * first set gets a second set, labelled in its City location as an alternate with the
	 * taxes it has (George, WOOTAX-314): "MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX +
	 * SPECIAL TAX)". In
	 * Dolores the 4 points between 7.3% in town and 3.3% outside town are the town's own
	 * City tax (the August probes: City 4% in town, 0% outside, Special 0.4% and State
	 * 2.9% in both), so the second set has no City row. Each set keeps its own rates.
	 * Changes test_today_rows_of_one_typed_address_keep_its_own_rate().
	 */
	public function test_by_tax_area_another_set_of_taxes_gets_its_own_variant() {
		$this->save_rates_by_tax_area();

		$in_town  = $this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$outside  = $this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$in_again = $this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertCount( 5, $this->rows() );
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( self::OUTSIDE_TOWN_SET )
		);

		$line = $this->line_id();
		$this->assertNotSame( $in_town['rate_ids'][ $line ][3], $outside['rate_ids'][ $line ][3], 'Both sets share a State row.' );
		$this->assertSame( $in_town['rate_ids'], $in_again['rate_ids'], 'In town moved to another set.' );
	}

	/**
	 * By tax area, a set is told apart by which taxes apply, not their rates: a new rate
	 * (a 1 January change, say) updates the set's row in place.
	 */
	public function test_by_tax_area_a_rate_change_updates_the_set_in_place() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$ids = wp_list_pluck( $this->rows(), 'id' );

		$this->look_up( self::dolores_in_town_with_state_rate( 0.03 ), '81323-9733', 'Dolores' );

		$this->assertSame( $ids, wp_list_pluck( $this->rows(), 'id' ) );
		$this->assertSame( 3.0, $this->rates_at_area( 'MONTEZUMA DOLORES' )['4 MONTEZUMA DOLORES : State Sales Tax'] );
	}

	/**
	 * Dolores with a county sales tax that has started: the fixture with a County rate.
	 *
	 * @param array $answer Dolores in town or outside town.
	 * @return array
	 */
	private static function with_county_tax( array $answer ) {
		$answer['rates']['county_tax_rate']    = 0.01;
		$answer['rates']['combined_tax_rate'] += 0.01;

		return $answer;
	}

	/**
	 * The City location of each set saved for a tax area, in the order the sets were saved.
	 *
	 * @return string[]
	 */
	private function area_labels() {
		$labels = array();
		foreach ( $this->rows() as $row ) {
			if ( array() === $row['postcodes'] && 1 === count( $row['cities'] ) ) {
				$labels[ $row['cities'][0] ] = true;
			}
		}

		return array_keys( $labels );
	}

	/**
	 * By tax area, an alternate set lists its taxes by the names of their rows, always in
	 * the same order (State, County, City, Special), whatever order TaxJar answers them in
	 * (George, WOOTAX-314). Here outside town is looked up first, so the in-town set is the
	 * alternate one.
	 */
	public function test_by_tax_area_an_alternate_set_lists_its_taxes_in_a_fixed_order() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$in_town          = self::dolores_in_town();
		$in_town['rates'] = array_reverse( $in_town['rates'], true );
		$this->look_up( $in_town, '81323-9733', 'Dolores' );

		$this->assertSame(
			array( 'MONTEZUMA DOLORES', 'MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + CITY TAX + SPECIAL TAX)' ),
			$this->area_labels()
		);
		$this->assertSame(
			array(
				'area'  => 'MONTEZUMA DOLORES',
				'label' => 'MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + CITY TAX + SPECIAL TAX)',
			),
			$this->tax_area_of( '81323-9733', 'Dolores' )
		);
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ) );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ) );
	}

	/**
	 * By tax area, a set keeps its name after it is saved (George, WOOTAX-314): a new rate,
	 * a new County tax in the set and a run of the merge tool leave both labels as they
	 * were, and each address stays matched to its set.
	 */
	public function test_by_tax_area_a_set_keeps_its_name_after_it_is_saved() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$labels = array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET );
		$this->assertSame( $labels, $this->area_labels() );

		$outside                                  = self::dolores_outside_town();
		$outside['rates']['state_sales_tax_rate'] = 0.03;
		$outside['rates']['combined_tax_rate']    = 0.034;
		$this->look_up( $outside, '81323-9704', 'Dolores' );
		$this->assertSame( $labels, $this->area_labels(), 'A new rate renamed a set.' );

		$this->look_up( self::with_county_tax( self::dolores_outside_town() ), '81323-9704', 'Dolores' );
		$this->assertSame( $labels, $this->area_labels(), 'A new tax renamed a set.' );

		$this->merge( false );
		$this->assertSame( $labels, $this->area_labels(), 'The merge renamed a set.' );

		$this->assertSame( 'MONTEZUMA DOLORES', $this->tax_area_of( '81323-9733', 'Dolores' )['label'] );
		$this->assertSame( self::OUTSIDE_TOWN_SET, $this->tax_area_of( '81323-9704', 'Dolores' )['label'] );
	}

	/**
	 * By tax area, a county that starts a sales tax updates the sets of its tax areas and
	 * adds none (George's scenario, WOOTAX-314): each address then gets an answer with one
	 * more tax, and each set gets a County row. An address never looked up before goes to
	 * the set with its City and Special taxes. The table taxes each address with the new
	 * tax.
	 */
	public function test_by_tax_area_a_new_county_tax_updates_the_sets_and_adds_none() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$labels = $this->area_labels();
		$this->assertSame( array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET ), $labels );

		$this->look_up( self::with_county_tax( self::dolores_in_town() ), '81323-9733', 'Dolores' );
		$this->look_up( self::with_county_tax( self::dolores_outside_town() ), '81323-9704', 'Dolores' );
		$this->look_up( self::with_county_tax( self::dolores_in_town() ), '81323-9600', 'Dolores' );
		$this->look_up( self::with_county_tax( self::dolores_outside_town() ), '81323-9701', 'Dolores' );

		$this->assertSame( $labels, $this->area_labels(), 'The number of sets grew.' );
		$this->assertCount( 7, $this->rows() );
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'2 MONTEZUMA DOLORES : County Tax'      => 1.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);
		$this->assertSame(
			array(
				'2 MONTEZUMA DOLORES : County Tax'      => 1.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( self::OUTSIDE_TOWN_SET )
		);

		$this->assertSame( 8.3, $this->table_rate( '81323-9733', 'Dolores' ), 'In town' );
		$this->assertSame( 8.3, $this->table_rate( '81323-9600', 'Dolores' ), 'In town, first looked up after the new tax' );
		$this->assertSame( 4.3, $this->table_rate( '81323-9704', 'Dolores' ), 'Outside town' );
		$this->assertSame( 4.3, $this->table_rate( '81323-9701', 'Dolores' ), 'Outside town, first looked up after the new tax' );
	}

	/**
	 * Saving by tax area applies only to US addresses (George, WOOTAX-314 point 8). A
	 * lookup in Canada, even with an answer that names a county and city, and a VAT lookup
	 * in Germany save the same rows with the filter on as with it off, and match no address
	 * to a tax area.
	 */
	public function test_by_tax_area_addresses_outside_the_us_are_saved_as_before() {
		$canada  = array(
			'jurisdictions' => array(
				'country' => 'CA',
				'state'   => 'BC',
				'county'  => 'GREATER VANCOUVER',
				'city'    => 'VANCOUVER',
			),
			'rates'         => array(
				'combined_tax_rate' => 0.12,
				'gst_tax_rate'      => 0.05,
				'pst_tax_rate'      => 0.07,
			),
		);
		$germany = array(
			'jurisdictions' => array( 'country' => 'DE' ),
			'rates'         => array(
				'combined_tax_rate' => 0.19,
				'country_tax_rate'  => 0.19,
			),
		);

		$saved = function () use ( $canada, $germany ) {
			$this->reset_rate_table();
			$this->look_up( $canada, 'V6B 1A1', 'Vancouver', 'BC', array(), 'CA' );
			$this->look_up( $germany, '10115', 'Berlin', '', array(), 'DE' );

			return array_map(
				static function ( $row ) {
					return array( $row['name'], $row['state'], $row['priority'], $row['rate'], $row['postcodes'], $row['cities'] );
				},
				$this->rows()
			);
		};

		$before = $saved();
		$this->assertContains( 'GST TAX', array_column( $before, 0 ), 'Expected the Canadian rows.' );
		$this->assertContains( 'VAT', array_column( $before, 0 ), 'Expected the VAT row.' );

		$this->save_rates_by_tax_area();

		$this->assertSame( $before, $saved() );
		$this->assertSame( array(), $this->area_labels() );
		$this->assertNull( $this->tax_area_of_address( 'CA', 'BC', 'V6B 1A1', 'Vancouver' ) );
	}

	/**
	 * By tax area, when TaxJar does not answer (or for a REST or POS order, a fee, price
	 * display), the table taxes each address a lookup answered from the set it was matched
	 * to: 7.3% in town and 3.3% outside town, in any spelling of the same typed address,
	 * whichever was looked up last. An address never looked up gets no automated rate, as
	 * today. The matched-rates path agrees.
	 * Changes test_today_the_table_taxes_only_the_typed_address_that_was_looked_up().
	 */
	public function test_by_tax_area_the_table_taxes_each_seen_address_from_its_set() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );

		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), 'In town' );
		$this->assertSame( 7.3, $this->table_rate( '813239733', 'DOLORES' ), 'In town, typed without the hyphen' );
		$this->assertSame( 7.3, $this->table_rate( '81323', ' dolores' ), 'The plain ZIP' );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), 'Outside town' );
		// From WooCommerce 11.3.1 a ZIP+4 never looked up is taxed as its plain ZIP, as on
		// trunk, see test_by_tax_area_a_zip_plus_4_never_looked_up_is_taxed_as_its_plain_zip().
		$never = self::zip_plus_4_matches_its_zip() ? 7.3 : 0.0;
		$this->assertSame( $never, $this->table_rate( '81323-9600', 'Dolores' ), 'Never looked up' );
		$this->assertSame( 0.0, $this->table_rate( '81323-9733', 'Dolores Town' ), 'Another spelling, never looked up' );

		$this->assertSame( 7.3, $this->matched_rate( array( 'US', 'CO', '81323-9733', 'Dolores' ) ), 'Matched, in town' );
		$this->assertSame( 3.3, $this->matched_rate( array( 'US', 'CO', '81323-9704', 'Dolores' ) ), 'Matched, outside town' );
		$this->assertSame( $never, $this->matched_rate( array( 'US', 'CO', '81323-9600', 'Dolores' ) ), 'Matched, never looked up' );
	}

	/**
	 * By tax area, an answer with fewer taxes than its address's set, as when a product in
	 * the cart is exempt from one of them, keeps the address on its set and adds no rows.
	 * The rows keep their rates: a 0% answer is not saved (WOOTAX-416).
	 */
	public function test_by_tax_area_a_partly_exempt_answer_keeps_the_address_on_its_set() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$before = $this->rows();

		$exempt_from_city                           = self::dolores_in_town();
		$exempt_from_city['rates']['city_tax_rate'] = 0.0;
		$this->look_up( $exempt_from_city, '81323', 'Dolores' );

		$this->assertSame( $before, $this->rows() );
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ) );
	}

	/**
	 * By tax area, a 0% answer still saves nothing, and does not match the address to a
	 * set: the shared rows must not carry it to the whole area.
	 */
	public function test_by_tax_area_zero_rate_answer_saves_nothing_and_matches_nothing() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$before = $this->rows();

		$taxes = $this->look_up( self::dolores_exempt(), '81323-9733', 'Dolores' );

		$this->assertSame( $before, $this->rows() );
		$this->assertSame( array(), $taxes['rate_ids'][ $this->line_id() ] );
		$this->assertNull( $this->tax_area_of( '81323-9733', 'Dolores' ), 'The exempt answer matched the address to a set.' );
		// From WooCommerce 11.3.1 the ZIP+4 gets its plain ZIP's set, as on trunk.
		$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 0.0, $this->table_rate( '81323-9733', 'Dolores' ) );
	}

	/**
	 * By tax area, a lookup that answers fewer taxes removes the extra rows of its set only.
	 * Changes test_today_removing_rows_a_lookup_no_longer_returns_stays_within_the_typed_address().
	 */
	public function test_by_tax_area_removing_rows_stays_within_the_set() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$fewer          = self::dolores_in_town();
		$fewer['rates'] = array(
			'combined_tax_rate' => 0.044,
			'city_tax_rate'     => 0.04,
			'county_tax_rate'   => 0.0,
			'special_tax_rate'  => 0.004,
		);
		$this->look_up( $fewer, '81323', 'Dolores' );

		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'    => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);
		$this->assertArrayHasKey( '4 MONTEZUMA DOLORES : State Sales Tax', $this->rates_at_area( self::OUTSIDE_TOWN_SET ), 'The other set lost its State row.' );
	}

	/**
	 * By tax area, a merchant's rate for all of Colorado above the answered taxes is kept
	 * off the tax area by one 0% row, however many addresses in it are looked up. An
	 * address never looked up still gets the merchant's rate, and the merchant's row is
	 * not changed.
	 * Changes test_today_a_state_wide_rate_is_kept_off_each_typed_address_by_its_own_zero_rate_row().
	 */
	public function test_by_tax_area_a_state_wide_rate_is_kept_off_the_area_by_one_zero_rate_row() {
		$merchant_id = $this->insert_state_wide_row( 5 );
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$nullified = array();
		foreach ( $this->rows() as $row ) {
			if ( 'MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' === $row['name'] ) {
				$this->assertSame( array( 5, 0.0, 0 ), array( $row['priority'], $row['rate'], $row['shipping'] ) );
				$nullified[] = array( $row['postcodes'], $row['cities'] );
			}
		}

		$this->assertSame( array( array( array(), array( 'MONTEZUMA DOLORES' ) ) ), $nullified );
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ), 'The state-wide rate added to the town.' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), 'The state-wide rate added to the town.' );
		// From WooCommerce 11.3.1 a ZIP+4 never looked up gets its plain ZIP's set, as on trunk.
		$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 1.0, $this->table_rate( '81323-9704', 'Dolores' ), 'An address never looked up gets the merchant rate.' );
		$this->assertSame( 1.0, $this->table_rate( '81324', 'Dove Creek' ), 'An address never looked up gets the merchant rate.' );

		$merchant = WC_Tax::_get_tax_rate( $merchant_id );
		$this->assertSame( array( 'Colorado', '1.0000', '5' ), array( $merchant['tax_rate_name'], $merchant['tax_rate'], (string) $merchant['tax_rate_priority'] ) );
	}

	/**
	 * By tax area, a merchant's own rate for a ZIP code at another priority still applies
	 * to an address in that ZIP: the location WooCommerce matches is not changed.
	 */
	public function test_by_tax_area_a_merchant_rate_for_a_zip_code_still_applies() {
		$merchant_id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate_name'     => 'Dolores surcharge',
				'tax_rate_priority' => 6,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => 1.0,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $merchant_id, '81323' );

		$this->save_rates_by_tax_area();
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );

		$this->assertSame( 8.3, $this->table_rate( '81323', 'Dolores' ) );
		$this->assertSame( 1.0, $this->table_rate( '81323', 'Somewhere Else' ), 'An address never looked up gets only the merchant rate.' );
	}

	/**
	 * By tax area, the address sent to TaxJar and the address a shipping answer is about
	 * stay as typed: only the rows move.
	 */
	public function test_by_tax_area_the_typed_address_is_still_what_is_sent_and_answered() {
		$this->save_rates_by_tax_area();

		$taxes = $this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$request = end( $this->requests );
		$this->assertSame( array( '81323-9733', 'Dolores' ), array( $request['to_zip'], $request['to_city'] ) );
		$this->assertSame( array( 'US', 'CO', '81323-9733', 'Dolores' ), $taxes['shipping_answer']['address'] );
	}

	/**
	 * By tax area, in a state that taxes at the store's location (Illinois), every in-state
	 * address shares the store's tax area set (COOK COUNTY CHICAGO). When the store moves,
	 * the matches made from the old store address are no longer used: an address is taxed
	 * from the table again only once a lookup from the new store answers it.
	 * Changes test_today_origin_sourced_answer_is_named_after_the_store_and_located_at_the_customer().
	 */
	public function test_by_tax_area_origin_sourced_answer_shares_the_store_set_until_the_store_moves() {
		$this->save_rates_by_tax_area();

		$store   = array(
			'state'    => 'IL',
			'postcode' => '60601',
			'city'     => 'Chicago',
			'street'   => '100 W Randolph St',
		);
		$chicago = array(
			'jurisdictions' => array(
				'county' => 'COOK COUNTY',
				'city'   => 'CHICAGO',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.1025,
				'city_tax_rate'        => 0.0125,
				'county_tax_rate'      => 0.0175,
				'special_tax_rate'     => 0.01,
				'state_sales_tax_rate' => 0.0625,
			),
		);

		$this->look_up( $chicago, '61602', 'Peoria', 'IL', $store );
		$this->look_up( $chicago, '61604', 'Peoria', 'IL', $store );

		$this->assertCount( 4, $this->rows() );
		$this->assertSame(
			array(
				'1 COOK COUNTY CHICAGO : City Tax'        => 1.25,
				'2 COOK COUNTY CHICAGO : County Tax'      => 1.75,
				'3 COOK COUNTY CHICAGO : Special Tax'     => 1.0,
				'4 COOK COUNTY CHICAGO : State Sales Tax' => 6.25,
			),
			$this->rates_at_area( 'COOK COUNTY CHICAGO', 'IL' )
		);
		$this->assertSame( 10.25, $this->table_rate( '61602', 'Peoria', 'IL' ) );

		// A lookup from the moved store, for another address.
		$moved = array_merge(
			$store,
			array(
				'postcode' => '62701',
				'city'     => 'Springfield',
				'street'   => '1 Old State Capitol Plz',
			)
		);
		$this->look_up( self::dolores_exempt(), '62702', 'Springfield', 'IL', $moved );

		$this->assertSame( 0.0, $this->table_rate( '61602', 'Peoria', 'IL' ), 'A match made from the old store address was used.' );
	}

	/**
	 * The merge tool's dry run lists what it would merge and changes nothing.
	 */
	public function test_merge_tool_dry_run_changes_nothing() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$this->look_up( self::delores_typo(), '81323', 'Delores' );
		$before = $this->rows();
		// 3.3% before WooCommerce 11.3.1. From 11.3.1 the plain ZIP's in-town City row also
		// taxes 81323-9704, which has none of its own: 7.3%.
		$outside_town = $this->table_rate( '81323-9704', 'Dolores' );
		$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 3.3, $outside_town );

		$this->save_rates_by_tax_area();
		$report = $this->merge( true );

		$this->assertSame( $before, $this->rows() );
		$this->assertTrue( $report['dry_run'] );
		$this->assertNull( $report['backed_up'] );
		$this->assertSame( array( 8, 3, 4 ), array( $report['kept'], $report['deleted'], $report['addresses'] ) );
		$this->assertCount( 8, $report['actions'] );
		$this->assertNull( $this->tax_area_of( '81323-9704', 'Dolores' ), 'The dry run matched an address.' );
		$this->assertSame( $outside_town, $this->table_rate( '81323-9704', 'Dolores' ), 'The rows saved per address still tax it.' );
	}

	/**
	 * The merge tool backs the rates up, keeps the oldest row of each tax in each set,
	 * moves it to its tax area and deletes the others. A row a lookup already saved for
	 * the set since rates are saved by tax area gives the kept row its rate, the latest
	 * answer (State 3% here). Each typed address it merged is matched to its set, so the
	 * table still taxes it: in town, outside town (3.3%), and the misspelled town TaxJar
	 * answered as DOLORES / RICO (8.97%).
	 */
	public function test_merge_tool_merges_rows_into_their_tax_area_sets() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$first_ids = wp_list_pluck( $this->rows(), 'id' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$this->look_up( self::delores_typo(), '81323', 'Delores' );

		$this->save_rates_by_tax_area();
		$this->look_up( self::dolores_in_town_with_state_rate( 0.03 ), '81323-9755', 'Dolores' );
		$this->assertCount( 14, $this->rows() );

		$report = $this->merge( false );

		$this->assertTrue( $report['backed_up'] );
		$this->assertSame( array( 8, 6, 4 ), array( $report['kept'], $report['deleted'], $report['addresses'] ) );
		$this->assertCount( 8, $this->rows() );
		foreach ( $this->rows() as $row ) {
			$this->assertSame( array(), $row['postcodes'], $row['name'] );
		}

		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 3.0,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( self::OUTSIDE_TOWN_SET )
		);
		$this->assertCount( 3, $this->rates_at_area( 'DOLORES RICO' ) );

		// The oldest rows, of the first address looked up, are the ones kept.
		$kept = array();
		foreach ( $this->rows() as $row ) {
			if ( array( 'MONTEZUMA DOLORES' ) === $row['cities'] ) {
				$kept[] = $row['id'];
			}
		}
		$this->assertSame( $first_ids, $kept );

		$this->assertSame( 7.4, $this->table_rate( '81323', 'Dolores' ) );
		$this->assertSame( 7.4, $this->table_rate( '81323-9733', 'Dolores' ) );
		$this->assertSame( 7.4, $this->table_rate( '81323-9755', 'Dolores' ) );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ) );
		$this->assertSame( 8.97, $this->table_rate( '81323', 'Delores' ) );
		$this->assertSame(
			array(
				'area'  => 'MONTEZUMA DOLORES',
				'label' => self::OUTSIDE_TOWN_SET,
			),
			$this->tax_area_of( '81323-9704', 'Dolores' )
		);

		// A lookup after the merge reuses the merged rows.
		$ids = wp_list_pluck( $this->rows(), 'id' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );
		$this->assertSame( $ids, wp_list_pluck( $this->rows(), 'id' ) );
	}

	/**
	 * Every rate row as WooCommerce's Import CSV restores it: all but its id and order, and
	 * the order of its postcodes and cities, which the backup sorts.
	 *
	 * @return array[]
	 */
	private function restorable_rows() {
		global $wpdb;

		$rates = $wpdb->get_results( "SELECT tax_rate_id, tax_rate_country, tax_rate_state, tax_rate, tax_rate_name, tax_rate_priority, tax_rate_compound, tax_rate_shipping, tax_rate_class FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$rows = array();
		foreach ( $this->rows() as $index => $row ) {
			$rate = $rates[ $index ];
			sort( $row['postcodes'] );
			sort( $row['cities'] );
			$rows[] = array(
				$rate['tax_rate_country'],
				$rate['tax_rate_state'],
				(float) $rate['tax_rate'],
				$rate['tax_rate_name'],
				(int) $rate['tax_rate_priority'],
				(int) $rate['tax_rate_compound'],
				(int) $rate['tax_rate_shipping'],
				$rate['tax_rate_class'],
				$row['postcodes'],
				$row['cities'],
			);
		}

		return $rows;
	}

	/**
	 * The merge tool's tax rate backups.
	 *
	 * @return string[] Paths.
	 */
	private static function tax_rate_backups() {
		$files = glob( wp_upload_dir()['basedir'] . '/woocommerce_uploads/taxes/taxjar-wc_tax_rates-*.csv' );

		return is_array( $files ) ? $files : array();
	}

	/**
	 * The merge is undone with WooCommerce's own Import CSV (WooCommerce > Settings > Tax),
	 * George's question on WOOTAX-314: after the merge, deleting all rates and importing the
	 * CSV backup the tool saved brings back every row as it was, with its tax class,
	 * locations, priority, compound and shipping settings. A merchant's rows in another tax
	 * class come back in that class. The table then taxes each address as before the merge,
	 * also with the filter still on (on WooCommerce 11.3.1 and later 81323-9704 also matches
	 * the plain ZIP's in-town City row, before the merge and after the restore, see #3107).
	 */
	public function test_merge_tool_backup_restores_the_rows_with_woocommerce_import_csv() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$merchant = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate_name'     => 'Reduced, two towns',
				'tax_rate_priority' => 2,
				'tax_rate_compound' => 1,
				'tax_rate_shipping' => 0,
				'tax_rate'          => '1.5000',
				'tax_rate_class'    => 'reduced-rate',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $merchant, '81323;81324' );
		WC_Tax::_update_tax_rate_cities( $merchant, 'DOLORES;CORTEZ' );

		$before = $this->restorable_rows();
		$this->assertContains( 'reduced-rate', array_column( $before, 7 ), 'Expected a row in another tax class.' );
		$charged = array( $this->table_rate( '81323-9733', 'Dolores' ), $this->table_rate( '81323-9704', 'Dolores' ) );

		// A backup's name has the second it was written, so one written by an earlier test in
		// the same second would be overwritten rather than added.
		foreach ( self::tax_rate_backups() as $old_backup ) {
			wp_delete_file( $old_backup );
		}

		$this->save_rates_by_tax_area();
		$report = $this->merge( false );
		$this->assertTrue( $report['backed_up'] );
		$this->assertNotSame( $before, $this->restorable_rows(), 'The merge changed nothing.' );

		$backup = self::tax_rate_backups();
		$this->assertCount( 1, $backup, 'Expected the merge\'s backup.' );

		// What the merchant does: delete the rates, then Import CSV with the backup.
		$this->reset_rate_table();
		require_once ABSPATH . 'wp-admin/includes/class-wp-importer.php';
		require_once WC()->plugin_path() . '/includes/admin/importers/class-wc-tax-rate-importer.php';
		$this->expectOutputRegex( '/imported <strong>' . count( $before ) . '<\/strong> tax rates/' );
		( new WC_Tax_Rate_Importer() )->import( $backup[0] );

		$this->assertSame( $before, $this->restorable_rows() );
		$this->assertSame( $charged, array( $this->table_rate( '81323-9733', 'Dolores' ), $this->table_rate( '81323-9704', 'Dolores' ) ) );
	}

	/**
	 * The merge tool leaves alone rows a merchant may have edited: a row of ours limited to
	 * a second postcode, with every other row of the address it covers, and the rows of a
	 * tax whose Shipping setting differs. The merchant's own rows are not touched.
	 */
	public function test_merge_tool_skips_rows_a_merchant_may_have_edited() {
		$merchant_id = $this->insert_state_wide_row( 7 );

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9744', 'Dolores' );

		$edited = array();
		foreach ( $this->rows() as $row ) {
			if ( array( '81323' ) === $row['postcodes'] && 'MONTEZUMA DOLORES : City Tax' === $row['name'] ) {
				WC_Tax::_update_tax_rate_postcodes( $row['id'], '81323;81324' );
				$edited['locations'] = $row['id'];
			}
			if ( array( '81323' ) === $row['postcodes'] && 'MONTEZUMA DOLORES : State Sales Tax' === $row['name'] ) {
				$edited['same address'] = $row['id'];
			}
			if ( array( '813239744' ) === $row['postcodes'] && 'MONTEZUMA DOLORES : State Sales Tax' === $row['name'] ) {
				WC_Tax::_update_tax_rate( $row['id'], array( 'tax_rate_shipping' => 1 ) );
				$edited['shipping'] = $row['id'];
			}
		}
		$this->assertCount( 3, $edited );

		$this->save_rates_by_tax_area();
		$report = $this->merge( false );

		$rows = array();
		foreach ( $this->rows() as $row ) {
			$rows[ $row['id'] ] = $row;
		}

		$this->assertSame( array( '81323', '81324' ), $rows[ $edited['locations'] ]['postcodes'], 'The row limited to a second postcode was changed.' );
		$this->assertSame( array( '81323' ), $rows[ $edited['same address'] ]['postcodes'], 'Another row of the edited address was merged.' );
		$this->assertSame( array( '813239744' ), $rows[ $edited['shipping'] ]['postcodes'], 'A row whose Shipping differs was merged.' );
		$this->assertSame( array( array(), array() ), array( $rows[ $merchant_id ]['postcodes'], $rows[ $merchant_id ]['cities'] ), "The merchant's row was changed." );

		// 81323: City, Special, State and its 0% row; and the two State rows that disagree.
		$this->assertCount( 6, $report['skipped'] );

		// Before WooCommerce 11.3.1 each ZIP+4 had a 0% row of its own, and the set keeps
		// one. From 11.3.1 the ZIP+4s matched the 0% row of 81323 instead (see
		// test_today_a_state_wide_rate_is_kept_off_each_typed_address_by_its_own_zero_rate_row()),
		// so the merge adds one to the set beside the merchant's state-wide row.
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'    => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
				'7 MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' => 0.0,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);
		$this->assertCount( self::zip_plus_4_matches_its_zip() ? 1 : 0, $report['nullified'] );

		// Either way the merchant's state-wide 1% stays off every address.
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ), '81323' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), '81323-9733' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9744', 'Dolores' ), '81323-9744' );
	}

	/**
	 * A plain ZIP and its ZIP+4 merged into different sets: 81323 outside town, 81323-9733
	 * in town, with a merchant's Colorado 1% at priority 7.
	 *
	 * Before WooCommerce 11.3.1 each address gets a 0% row of its own at 7, and each set
	 * keeps one. From 11.3.1 the ZIP+4, looked up after its plain ZIP, matches the plain
	 * ZIP's 0% row instead and gets none (see
	 * test_today_a_state_wide_rate_is_kept_off_each_typed_address_by_its_own_zero_rate_row()),
	 * so the merge would leave its set without one and the table would add the merchant's
	 * 1% to it: 8.3%. The merge adds a 0% row at 7 to each merged set that a state-wide rate
	 * above its taxes would match, so both addresses keep what the table charged before
	 * the merge on both versions. The dry run lists the rows it would add.
	 */
	public function test_merge_tool_keeps_a_state_wide_rate_off_a_set_split_from_its_plain_zip() {
		$merchant_id = $this->insert_state_wide_row( 7 );

		$this->look_up( self::dolores_outside_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );

		$this->assertSame( 3.3, $this->table_rate( '81323', 'Dolores' ), '81323 before the merge' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), '81323-9733 before the merge' );

		$this->save_rates_by_tax_area();
		$preview = $this->merge( true );
		$report  = $this->merge( false );
		$this->assertTrue( $report['backed_up'] );

		$this->assertSame( 3.3, $this->table_rate( '81323', 'Dolores' ), '81323 after the merge' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ), '81323-9733 after the merge' );

		$in_town      = $this->tax_area_of( '81323-9733', 'Dolores' );
		$outside_town = $this->tax_area_of( '81323', 'Dolores' );
		$this->assertNotNull( $in_town );
		$this->assertNotNull( $outside_town );
		$this->assertNotSame( $in_town['label'], $outside_town['label'], 'The two addresses were merged into one set.' );

		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				'7 MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' => 0.0,
			),
			$this->rates_at_area( $in_town['label'] )
		);
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				'7 MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' => 0.0,
			),
			$this->rates_at_area( $outside_town['label'] )
		);

		// The merchant's row is not changed, and still taxes an address no lookup answered.
		$merchant = WC_Tax::_get_tax_rate( $merchant_id );
		$this->assertSame( array( '7', '1.0000' ), array( (string) $merchant['tax_rate_priority'], (string) $merchant['tax_rate'] ) );
		$this->assertSame( 1.0, $this->table_rate( '80202', 'Denver' ) );

		// The dry run listed the 0% row the run added: only from 11.3.1 is one missing.
		$this->assertCount( self::zip_plus_4_matches_its_zip() ? 1 : 0, $preview['nullified'] ?? null, 'The dry run does not list the 0% row it would add.' );
		$this->assertSame( $preview['nullified'], $report['nullified'] );

		// A second run adds nothing.
		$this->assertSame( array(), $this->merge( false )['nullified'] );
	}

	/**
	 * A row of ours limited to one typed postcode and city, as a lookup saved it before.
	 *
	 * @param string $state    State.
	 * @param string $name     Row name.
	 * @param int    $priority Priority.
	 * @param float  $rate     Rate, as a percentage.
	 * @param string $postcode Postcode.
	 * @param string $city     City.
	 * @return int Row id.
	 */
	private function insert_typed_row( $state, $name, $priority, $rate, $postcode, $city ) {
		$id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $state,
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate'          => $rate,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $id, $postcode );
		WC_Tax::_update_tax_rate_cities( $id, $city );

		return (int) $id;
	}

	/**
	 * Before WOOTAX-416 every lookup saved a row for each tax it answered, 0% too. So a
	 * table saved then holds a 0% City row for Dolores outside town (81323-9704), and a
	 * 0% County row for both addresses. A 0% row charges no tax, so it is not one of the
	 * address's taxes: outside town still goes to a set of its own and keeps its 3.3%.
	 * The merge deletes the 0% rows, as the first lookup after the update does (D-6),
	 * since a lookup saves none now.
	 *
	 * Before WooCommerce 11.3.1, 81323-9704 is charged 3.3% from its own rows. From 11.3.1
	 * it also matches the plain ZIP's rows, and is charged their 7.3%.
	 */
	public function test_merge_tool_deletes_zero_rate_rows_saved_before_and_keeps_them_out_of_the_set() {
		foreach ( array(
			'81323'     => 4.0,
			'813239704' => 0.0,
		) as $postcode => $city_rate ) {
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : City Tax', 1, $city_rate, $postcode, 'DOLORES' );
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : County Tax', 2, 0.0, $postcode, 'DOLORES' );
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : Special Tax', 3, 0.4, $postcode, 'DOLORES' );
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : State Sales Tax', 4, 2.9, $postcode, 'DOLORES' );
		}
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ) );
		$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 3.3, $this->table_rate( '81323-9704', 'Dolores' ) );

		$this->save_rates_by_tax_area();
		$report = $this->merge( false );

		$this->assertSame( array( 5, 3, 2 ), array( $report['kept'], $report['deleted'], $report['addresses'] ) );
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ) );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), 'Outside town was merged into the set with the City tax.' );

		$in_town      = $this->tax_area_of( '81323', 'Dolores' );
		$outside_town = $this->tax_area_of( '81323-9704', 'Dolores' );
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( $in_town['label'] )
		);
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( $outside_town['label'] )
		);
		$this->assertCount( 5, $this->rows() );
	}

	/**
	 * Albany, NY 12207 as 3.7.7 saved a coat and a shirt in one cart, each answered in its
	 * own order: Special 0% at 1, County 4% at 2, a row named City Tax holding County's 4%
	 * at 3, State 4% at 4. The table charges 12% for an 8% address.
	 *
	 * With rates saved by tax area, the coat's lookup saves County and State for the area
	 * and matches the address to that set. Its typed rows still charge until the merge. The
	 * lookup's answer is newer than them, so the merge keeps the address on that set and
	 * deletes its rows for City and Special, which the lookup answered at 0%, as the first
	 * lookup after the update does with typed rows (D-6). County and State keep the typed
	 * rows' ids, the oldest. The table charges 8%. One TaxJar request, by the lookup.
	 */
	public function test_merge_tool_keeps_an_address_on_the_set_its_lookup_answered() {
		$ids = array();
		foreach ( array(
			'Special'     => 0.0,
			'County'      => 4.0,
			'City'        => 4.0,
			'State Sales' => 4.0,
		) as $tax => $rate ) {
			$ids[ $tax ] = $this->insert_typed_row( 'NY', 'ALBANY ALBANY : ' . $tax . ' Tax', count( $ids ) + 1, $rate, '12207', 'ALBANY' );
		}
		$this->assertSame( 12.0, $this->table_rate( '12207', 'Albany', 'NY' ) );

		$coat  = array(
			'jurisdictions' => array(
				'county' => 'ALBANY',
				'city'   => 'ALBANY',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.08,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.04,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.04,
			),
		);
		$store = array(
			'state'    => 'NY',
			'postcode' => '12207',
			'city'     => 'Albany',
			'street'   => '4 Pine West Plaza',
		);

		$this->save_rates_by_tax_area();
		$this->requests = array();
		$this->look_up( $coat, '12207', 'Albany', 'NY', $store );
		$report = $this->merge( false );

		$this->assertSame( 8.0, $this->table_rate( '12207', 'Albany', 'NY' ) );
		$this->assertSame(
			array(
				'area'  => 'ALBANY ALBANY',
				'label' => 'ALBANY ALBANY',
			),
			( new \Automattic\WCServices\Tax\TaxAreaLookup() )->get(
				\Automattic\WCServices\Tax\Address::from_options(
					array(
						'to_country' => 'US',
						'to_state'   => 'NY',
						'to_zip'     => '12207',
						'to_city'    => 'Albany',
					)
				)
			)
		);
		$this->assertSame(
			array(
				'2 ALBANY ALBANY : County Tax'      => 4.0,
				'4 ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->rates_at_area( 'ALBANY ALBANY', 'NY' )
		);
		$kept = array();
		foreach ( $this->rows() as $row ) {
			$kept[] = $row['id'];
		}
		$this->assertSame( array( $ids['County'], $ids['State Sales'] ), $kept );
		// Deleted: the lookup's two area rows, merged into the older typed rows, and the City and Special rows.
		$this->assertSame( 4, $report['deleted'] );
		$this->assertCount( 1, $this->requests, 'TaxJar requests' );
	}

	/**
	 * A set the merge tool made from rows saved before WOOTAX-416 keeps the oldest row's
	 * id of each tax, so its rows count as saved before the update. They are shared by
	 * every address in the set, so the once-only rule for those rows (D-6) leaves them to
	 * the new rule: a lookup that answers the set's City tax at 0% for one order, a product
	 * exempt from it, keeps the set's City row, and the table still charges 7.3% in town.
	 */
	public function test_merge_tool_a_merged_set_keeps_its_rows_for_a_zero_rate_answer() {
		foreach ( array(
			'City'        => array( 1, 4.0 ),
			'Special'     => array( 3, 0.4 ),
			'State Sales' => array( 4, 2.9 ),
		) as $tax => $row ) {
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : ' . $tax . ' Tax', $row[0], $row[1], '81323', 'DOLORES' );
		}

		$this->save_rates_by_tax_area();
		$this->merge( false );
		$merged = $this->rows();
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' )
		);

		$exempt_from_city          = self::dolores_in_town();
		$exempt_from_city['rates'] = array_merge(
			$exempt_from_city['rates'],
			array(
				'combined_tax_rate' => 0.033,
				'city_tax_rate'     => 0.0,
			)
		);
		$this->look_up( $exempt_from_city, '81323', 'Dolores' );

		$this->assertSame( $merged, $this->rows(), 'A 0% answer changed the merged set.' );
		$this->assertSame( 7.3, $this->table_rate( '81323', 'Dolores' ) );
	}

	/**
	 * The merge tool changes nothing when the backup fails.
	 */
	public function test_merge_tool_changes_nothing_without_a_backup() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$before = $this->rows();

		$name = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'generate_itemized_tax_rate_name' );
		$name->setAccessible( true );

		$rates  = new \Automattic\WCServices\Tax\TaxAreaRates(
			static function ( $key, $area ) use ( $name ) {
				return $name->invoke( null, $key, 'US', array( 'county' => $area ) );
			},
			static function ( $area ) {
				return $area . ' : Manual Rate Nullified (Automated Taxes)';
			},
			new \Automattic\WCServices\Tax\TaxAreaLookup(),
			'__return_false',
			'__return_empty_string'
		);
		$report = $rates->merge( false );

		$this->assertFalse( $report['backed_up'] );
		$this->assertSame( $before, $this->rows() );
		$this->assertNull( $this->tax_area_of( '81323-9733', 'Dolores' ), 'An address was matched.' );
	}

	/**
	 * The tools are in WooCommerce > Status > Tools only while rates are saved by tax area.
	 */
	public function test_merge_tools_are_listed_only_when_saving_by_tax_area() {
		$integration = $this->integration( self::dolores_in_town() );

		$this->assertSame( array(), $integration->add_tax_area_tools( array() ) );

		$this->save_rates_by_tax_area();

		$this->assertSame( array( 'wc_connect_preview_tax_area_merge', 'wc_connect_merge_tax_area_rates' ), array_keys( $integration->add_tax_area_tools( array() ) ) );
	}

	/**
	 * Montezuma, CO 80435, a town in Summit County: a made-up 3.65% answer (County 0.75%,
	 * State 2.9%).
	 *
	 * @return array{jurisdictions: array, rates: array}
	 */
	private static function montezuma_town() {
		return array(
			'jurisdictions' => array(
				'county' => 'SUMMIT',
				'city'   => 'MONTEZUMA',
			),
			'rates'         => array(
				'combined_tax_rate'    => 0.0365,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 0.0075,
				'special_tax_rate'     => 0.0,
				'state_sales_tax_rate' => 0.029,
			),
		);
	}

	/**
	 * By tax area, an answer with a county and no city saves its set at the county alone
	 * (MONTEZUMA), which is also how a customer types the town of Montezuma, CO 80435. The
	 * table taxes an address only from the set it was matched to, never from another
	 * area's set whose label is the city typed: Montezuma is charged nothing before it is
	 * looked up, as before, and its own 3.65% after, without the rural set's Special Tax.
	 * The rural address keeps its set, and a second rural lookup reuses its rows.
	 */
	public function test_by_tax_area_a_set_is_used_only_for_the_addresses_matched_to_it() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_rural_county_only(), '81323-9308', 'Dolores' );
		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA' ) );

		$this->assertSame( 0.0, $this->table_rate( '80435', 'Montezuma' ), 'Never looked up' );
		$this->assertSame( 0.0, $this->matched_rate( array( 'US', 'CO', '80435', 'Montezuma' ) ), 'Matched, never looked up' );

		$this->look_up( self::montezuma_town(), '80435', 'Montezuma' );

		$this->assertSame(
			array(
				'2 SUMMIT MONTEZUMA : County Tax'      => 0.75,
				'4 SUMMIT MONTEZUMA : State Sales Tax' => 2.9,
			),
			$this->rates_at_area( 'SUMMIT MONTEZUMA' )
		);
		$this->assertSame( 3.65, $this->table_rate( '80435', 'Montezuma' ), 'Montezuma' );
		$this->assertSame( 3.65, $this->matched_rate( array( 'US', 'CO', '80435', 'Montezuma' ) ), 'Matched, Montezuma' );
		$this->assertSame( 3.3, $this->table_rate( '81323-9308', 'Dolores' ), 'The rural address' );

		$rows = $this->rows();
		$this->look_up( self::dolores_rural_county_only(), '81323-9308', 'Dolores' );
		$this->look_up( self::montezuma_town(), '80435', 'Montezuma' );
		$this->assertSame( $rows, $this->rows(), 'A second lookup added rows.' );
	}

	/**
	 * By tax area, from WooCommerce 11.3.1, a ZIP+4 never looked up is taxed from the set
	 * of its plain ZIP in the same city, as the plain ZIP's rows tax it on trunk (see
	 * test_today_from_wc_11_3_1_the_plain_zips_rows_also_tax_its_zip_plus_4s()). Before
	 * 11.3.1 it is charged nothing, as on trunk. A ZIP+4 a lookup answered keeps its own
	 * set, and another city in the plain ZIP is not matched.
	 */
	public function test_by_tax_area_a_zip_plus_4_never_looked_up_is_taxed_as_its_plain_zip() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$never = self::zip_plus_4_matches_its_zip() ? 7.3 : 0.0;
		$this->assertSame( $never, $this->table_rate( '81323-9601', 'Dolores' ), 'Never looked up' );
		$this->assertSame( $never, $this->matched_rate( array( 'US', 'CO', '81323-9601', 'Dolores' ) ), 'Matched, never looked up' );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), 'Looked up' );
		$this->assertSame( 0.0, $this->table_rate( '81323-9601', 'Cahone' ), 'Another city' );
	}

	/**
	 * By tax area, a lookup holds a lock for its tax area while it picks the area's set and
	 * saves its rows, so two first lookups in one area at the same moment do not both save
	 * at the area itself. A lookup that cannot get the lock saves at the typed address, as
	 * with the filter off, and matches it to no set. The lock is released after each
	 * lookup.
	 */
	public function test_by_tax_area_a_lookup_saves_at_the_typed_address_while_another_saves_the_area() {
		$this->save_rates_by_tax_area();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = \Automattic\WCServices\Tax\TaxAreaLookup::lock_name( 'US', 'CO', 'MONTEZUMA DOLORES' );

		$integration = $this->integration( self::dolores_outside_town() );
		$property    = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'tax_area_lookup' );
		$property->setAccessible( true );
		$property->setValue( $integration, new \Automattic\WCServices\Tax\TaxAreaLookup( 0 ) );

		try {
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ), 'The test could not take the lock.' );

			$this->look_up_with( $integration, '81323-9704', 'Dolores' );

			$this->assertSame( array(), $this->rates_at_area( 'MONTEZUMA DOLORES' ) );
			$this->assertSame(
				array(
					'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
					'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				),
				$this->rates_located_at( '813239704', 'DOLORES' )
			);
			$this->assertNull( $this->tax_area_of( '81323-9704', 'Dolores' ) );

			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

			$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
			$this->assertCount( 3, $this->rates_at_area( 'MONTEZUMA DOLORES' ) );
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ), 'The lookup kept the lock.' );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			$other->close();
		}
	}

	/**
	 * Turning automated taxes on backs up the rate table and empties it. The addresses
	 * matched to the sets it held are forgotten with them: a set saved again under the
	 * same label can hold other taxes. Outside town, looked up first after that, is saved
	 * at MONTEZUMA DOLORES, and in town is not taxed from it.
	 */
	public function test_by_tax_area_emptying_the_rate_table_forgets_the_matches() {
		$this->save_rates_by_tax_area();

		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->assertSame( 7.3, $this->table_rate( '81323-9733', 'Dolores' ) );

		// TRUNCATE would end the test's transaction.
		$truncate = static function ( $query ) {
			return preg_replace( '/^TRUNCATE /', 'DELETE FROM ', $query );
		};
		add_filter( 'query', $truncate );
		try {
			$this->integration( self::dolores_in_town() )->backup_existing_tax_rates();
		} finally {
			remove_filter( 'query', $truncate );
		}
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
		$this->assertSame( array(), $this->rows() );

		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA DOLORES' ) );
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ) );
		$this->assertNull( $this->tax_area_of( '81323-9733', 'Dolores' ) );
		$this->assertSame( 0.0, $this->table_rate( '81323-9733', 'Dolores' ) );
	}

	/**
	 * The merge tool matches each address to its set before it moves or deletes a row, so a
	 * merge stopped part way (a timeout, a killed request) leaves no address with its rows
	 * deleted and no match.
	 */
	public function test_merge_tool_matches_the_addresses_before_it_changes_a_row() {
		$this->look_up( self::dolores_in_town(), '81323', 'Dolores' );
		$this->look_up( self::dolores_in_town(), '81323-9733', 'Dolores' );
		$this->look_up( self::dolores_outside_town(), '81323-9704', 'Dolores' );

		$this->save_rates_by_tax_area();

		$seen   = array();
		$record = function () use ( &$seen ) {
			if ( array() === $seen ) {
				foreach ( array( '81323', '81323-9733', '81323-9704' ) as $postcode ) {
					$seen[ $postcode ] = $this->tax_area_of( $postcode, 'Dolores' );
				}
			}
		};
		add_action( 'woocommerce_tax_rate_updated', $record );
		add_action( 'woocommerce_tax_rate_deleted', $record );
		try {
			$report = $this->merge( false );
		} finally {
			remove_action( 'woocommerce_tax_rate_updated', $record );
			remove_action( 'woocommerce_tax_rate_deleted', $record );
		}

		$this->assertTrue( $report['backed_up'] );
		$this->assertSame(
			array(
				'81323'      => array(
					'area'  => 'MONTEZUMA DOLORES',
					'label' => 'MONTEZUMA DOLORES',
				),
				'81323-9733' => array(
					'area'  => 'MONTEZUMA DOLORES',
					'label' => 'MONTEZUMA DOLORES',
				),
				'81323-9704' => array(
					'area'  => 'MONTEZUMA DOLORES',
					'label' => self::OUTSIDE_TOWN_SET,
				),
			),
			$seen
		);
	}

	/**
	 * Dolores as a table saved per typed address holds it: in town at 81323, 81323-9733 and
	 * 81323-9755 (City 4% at 1, Special 0.4% at 3, State 2.9% at 4), outside town at
	 * 81323-9704 (Special and State), and a 0% County row at 81323 and 81323-9755 as a
	 * lookup saved one before WOOTAX-416.
	 */
	private function insert_dolores_rows_saved_per_typed_address() {
		foreach ( array( '81323', '813239733', '813239755' ) as $postcode ) {
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : City Tax', 1, 4.0, $postcode, 'DOLORES' );
			if ( '813239733' !== $postcode ) {
				$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : County Tax', 2, 0.0, $postcode, 'DOLORES' );
			}
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : Special Tax', 3, 0.4, $postcode, 'DOLORES' );
			$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : State Sales Tax', 4, 2.9, $postcode, 'DOLORES' );
		}
		$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : Special Tax', 3, 0.4, '813239704', 'DOLORES' );
		$this->insert_typed_row( 'CO', 'MONTEZUMA DOLORES : State Sales Tax', 4, 2.9, '813239704', 'DOLORES' );
	}

	/**
	 * A merge stopped part way (a timeout, a killed request) is finished by the next run,
	 * wherever it stopped: before each query it writes (a match, a row's rate, postcode or
	 * City, a deleted row), the second run leaves the table as one uninterrupted run does.
	 * In town keeps its 7.3% set, outside town its 3.3% set, and no third set is started.
	 *
	 * The first run matches every address to its set before it changes a row, so the
	 * second run finds those matches beside sets that have only some of their rows yet.
	 * They are not a lookup's answer: read as one, the second run deleted in town's
	 * Special and State rows as taxes the address's last lookup did not answer, and the
	 * table charged in town 4% (CezaryDrewniak's review).
	 */
	public function test_merge_tool_a_second_run_finishes_a_merge_stopped_part_way() {
		$this->save_rates_by_tax_area();

		$expect_merged = function ( $message ) {
			$this->assertSame( array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET ), $this->area_labels(), $message );
			$this->assertSame(
				array(
					'1 MONTEZUMA DOLORES : City Tax'    => 4.0,
					'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
					'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				),
				$this->rates_at_area( 'MONTEZUMA DOLORES' ),
				$message
			);
			$this->assertSame(
				array(
					'3 MONTEZUMA DOLORES : Special Tax' => 0.4,
					'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				),
				$this->rates_at_area( self::OUTSIDE_TOWN_SET ),
				$message
			);
			$this->assertCount( 5, $this->rows(), $message );
			foreach ( array( '81323', '81323-9733', '81323-9755' ) as $postcode ) {
				$this->assertSame( 7.3, $this->table_rate( $postcode, 'Dolores' ), $message . ', in town at ' . $postcode );
			}
			$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), $message . ', outside town' );
			$this->assertSame( self::zip_plus_4_matches_its_zip() ? 7.3 : 0.0, $this->table_rate( '81323-9601', 'Dolores' ), $message . ', never looked up' );
		};

		for ( $stop_at = 1; $stop_at < 500; ++$stop_at ) {
			$this->reset_rate_table();
			( new \Automattic\WCServices\Tax\TaxAreaLookup() )->forget_all();
			$this->insert_dolores_rows_saved_per_typed_address();

			$writes = 0;
			$stop   = static function ( $query ) use ( &$writes, $stop_at ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $query ) && ++$writes === $stop_at ) {
					throw new RuntimeException( 'Stopped' );
				}

				return $query;
			};
			add_filter( 'query', $stop );
			$stopped = false;
			try {
				$this->merge( false );
			} catch ( RuntimeException $e ) {
				$stopped = true;
			} finally {
				remove_filter( 'query', $stop );
			}
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			wp_cache_flush();

			if ( ! $stopped ) {
				$expect_merged( 'One run' );
				break;
			}

			$this->merge( false );
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );

			$expect_merged( 'Stopped before write ' . $stop_at );
		}

		$this->assertGreaterThan( 20, $stop_at, 'The merge wrote too little to stop it part way.' );
		$this->assertLessThan( 500, $stop_at, 'The merge never ran through.' );
	}

	/**
	 * With the filter turned off after it was on, a set's rows still have its label as
	 * their City, and WooCommerce matches them for any customer who types it. The table
	 * keeps them off every address, as with the filter on for an address matched to no
	 * set: Montezuma, CO 80435 is charged nothing before its lookup, and its own 3.65%
	 * after it, without the rural set's Special Tax. The same after a merge.
	 */
	public function test_by_tax_area_turning_the_filter_off_keeps_a_set_off_other_addresses() {
		$this->save_rates_by_tax_area();
		$this->look_up( self::dolores_rural_county_only(), '81323-9308', 'Dolores' );
		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA' ) );

		remove_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );

		$this->assertSame( 0.0, $this->table_rate( '80435', 'Montezuma' ), 'Never looked up' );
		$this->assertSame( 0.0, $this->matched_rate( array( 'US', 'CO', '80435', 'Montezuma' ) ), 'Matched, never looked up' );

		$this->look_up( self::montezuma_town(), '80435', 'Montezuma' );

		$this->assertSame(
			array(
				'2 SUMMIT MONTEZUMA : County Tax'      => 0.75,
				'4 SUMMIT MONTEZUMA : State Sales Tax' => 2.9,
			),
			$this->rates_located_at( '80435', 'MONTEZUMA' )
		);
		$this->assertSame( 3.65, $this->table_rate( '80435', 'Montezuma' ), 'Looked up' );
		$this->assertSame( 3.65, $this->matched_rate( array( 'US', 'CO', '80435', 'Montezuma' ) ), 'Matched, looked up' );
		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA' ), 'The rural set changed.' );
	}

	/**
	 * The same after the merge tool ran: the merged rural set (City MONTEZUMA) is kept off
	 * Montezuma, CO 80435 with the filter off.
	 */
	public function test_by_tax_area_turning_the_filter_off_after_a_merge_keeps_the_set_off_other_addresses() {
		$this->insert_typed_row( 'CO', 'MONTEZUMA : Special Tax', 3, 0.4, '813239308', 'DOLORES' );
		$this->insert_typed_row( 'CO', 'MONTEZUMA : State Sales Tax', 4, 2.9, '813239308', 'DOLORES' );

		$this->save_rates_by_tax_area();
		$this->merge( false );
		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA' ) );
		$this->assertSame( 0.0, $this->table_rate( '80435', 'Montezuma' ), 'Filter on' );

		remove_filter( 'wc_services_save_tax_rates_by_tax_area', '__return_true' );

		$this->assertSame( 0.0, $this->table_rate( '80435', 'Montezuma' ), 'Filter off' );
		$this->assertSame( 0.0, $this->matched_rate( array( 'US', 'CO', '80435', 'Montezuma' ) ), 'Matched, filter off' );
	}

	/**
	 * An order with no postcode (a REST order, Recalculate on the order screen) and the
	 * city Montezuma is not taxed from the rural set whose label is MONTEZUMA: no lookup
	 * matched it, and the plugin does not ask TaxJar about a US address with no ZIP. Only
	 * a lookup saving the set reads it that way.
	 */
	public function test_by_tax_area_an_address_with_no_postcode_is_not_taxed_from_a_set_named_as_its_city() {
		$this->save_rates_by_tax_area();
		$this->look_up( self::dolores_rural_county_only(), '81323-9308', 'Dolores' );
		$this->assertCount( 2, $this->rates_at_area( 'MONTEZUMA' ) );

		$this->assertSame( 0.0, $this->table_rate( '', 'Montezuma' ), 'Table' );
		$this->assertSame( 0.0, $this->matched_rate( array( 'US', 'CO', '', 'Montezuma' ) ), 'Matched' );

		$rows = $this->rows();
		$this->look_up( self::dolores_rural_county_only(), '81323-9308', 'Dolores' );
		$this->assertSame( $rows, $this->rows(), 'A second lookup did not find its own set.' );
		$this->assertSame( 3.3, $this->table_rate( '81323-9308', 'Dolores' ) );
	}

	/**
	 * A row limited to a postcode is never a set's, even with a name a lookup gives and
	 * its area as the City: a row saved per typed address where the customer typed the
	 * county (MONTEZUMA) as the city. The table keeps using it for that address.
	 */
	public function test_by_tax_area_a_row_with_a_postcode_is_not_a_sets() {
		$this->insert_typed_row( 'CO', 'MONTEZUMA : Special Tax', 3, 0.4, '81323', 'MONTEZUMA' );
		$this->insert_typed_row( 'CO', 'MONTEZUMA : State Sales Tax', 4, 2.9, '81323', 'MONTEZUMA' );

		$this->save_rates_by_tax_area();

		$this->assertSame( 3.3, $this->table_rate( '81323', 'Montezuma' ) );
		$this->assertSame( 3.3, $this->matched_rate( array( 'US', 'CO', '81323', 'Montezuma' ) ) );
	}

	/**
	 * When two first lookups run together right after the version option is first
	 * written, the second request's update_option() finds the value already in the
	 * database, returns false and keeps the value it read before in its cache. Its match
	 * is still written under the key every later request reads (CezaryDrewniak's review:
	 * 23 of 24 runs lost a match before).
	 */
	public function test_tax_area_lookup_keeps_a_match_written_while_another_request_writes_the_version() {
		global $wpdb;

		$option  = \Automattic\WCServices\Tax\TaxAreaLookup::VERSION_OPTION;
		$origin  = 'store-' . wp_generate_password( 8, false );
		$address = \Automattic\WCServices\Tax\Address::from_options(
			array(
				'to_country' => 'US',
				'to_state'   => 'CO',
				'to_zip'     => '81323-9733',
				'to_city'    => 'Dolores',
			)
		);

		delete_option( $option );
		$lookup = new \Automattic\WCServices\Tax\TaxAreaLookup();
		$this->assertNull( $lookup->get( $address ), 'This request read the option before the other one wrote it.' );

		// The other request writes the version, past this request's cache.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			array(
				'option_name'  => $option,
				'option_value' => md5( $origin ),
				'autoload'     => 'off',
			)
		);

		$lookup->sync_origin( $origin );
		$lookup->set( $address, 'MONTEZUMA DOLORES', 'MONTEZUMA DOLORES' );

		// A later request.
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		$this->assertSame(
			array(
				'area'  => 'MONTEZUMA DOLORES',
				'label' => 'MONTEZUMA DOLORES',
			),
			( new \Automattic\WCServices\Tax\TaxAreaLookup() )->get( $address )
		);
	}

	/**
	 * Named locks are shared by every database on the MySQL server, so a tax area's lock
	 * is named after the site's database and table prefix too: two sites on one server
	 * never wait for each other's lookups.
	 */
	public function test_tax_area_lock_name_carries_the_database_and_table_prefix() {
		global $wpdb;

		$name = \Automattic\WCServices\Tax\TaxAreaLookup::lock_name( 'US', 'CO', 'Montezuma Dolores' );

		$this->assertSame( 'wc_connect_tax_area_' . md5( implode( '|', array( DB_NAME, $wpdb->prefix, 'US', 'CO', 'MONTEZUMA DOLORES' ) ) ), $name );
		$this->assertLessThanOrEqual( 64, strlen( $name ) );

		$prefix = $wpdb->prefix;
		try {
			$wpdb->prefix = 'other_';
			$this->assertNotSame( $name, \Automattic\WCServices\Tax\TaxAreaLookup::lock_name( 'US', 'CO', 'Montezuma Dolores' ) );
		} finally {
			$wpdb->prefix = $prefix;
		}
	}

	/**
	 * A database that refuses named locks gets rows at the typed address, as the lock
	 * test shows, without a database error in the log for each lookup.
	 */
	public function test_tax_area_lock_logs_no_database_error_where_named_locks_are_refused() {
		global $wpdb;

		$refuse = static function ( $query ) {
			return preg_replace( '/\b(GET_LOCK|RELEASE_LOCK)\b/', 'NO_SUCH_FUNCTION', $query );
		};

		$log      = wp_tempnam( 'wc-connect-lock-log' );
		$previous = ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$show     = $wpdb->show_errors( false );
		$lookup   = new \Automattic\WCServices\Tax\TaxAreaLookup( 0 );
		add_filter( 'query', $refuse );
		try {
			$this->assertFalse( $lookup->lock( 'US', 'CO', 'MONTEZUMA DOLORES' ) );
			$lookup->unlock();
		} finally {
			remove_filter( 'query', $refuse );
			$wpdb->show_errors( $show );
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		}

		$this->assertSame( '', (string) file_get_contents( $log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}

	/**
	 * A request waits for a tax area's lock once: after one wait ran out, its later
	 * lookups in that area (a cart and a checkout each ask more than once) save at the
	 * typed address without waiting again.
	 */
	public function test_tax_area_lock_is_waited_for_once_per_request() {
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = \Automattic\WCServices\Tax\TaxAreaLookup::lock_name( 'US', 'CO', 'MONTEZUMA DOLORES' );

		$lookup = new \Automattic\WCServices\Tax\TaxAreaLookup( 1 );
		try {
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ), 'The test could not take the lock.' );

			$this->assertFalse( $lookup->lock( 'US', 'CO', 'MONTEZUMA DOLORES' ) );

			$started = microtime( true );
			$this->assertFalse( $lookup->lock( 'US', 'CO', 'MONTEZUMA DOLORES' ) );
			$this->assertLessThan( 0.5, microtime( true ) - $started, 'The second lookup waited again.' );

			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

			$this->assertTrue( $lookup->lock( 'US', 'CO', 'MONTEZUMA DOLORES' ), 'The lock is free again.' );
			$lookup->unlock();
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			$other->close();
		}
	}

	/**
	 * Rows a lookup names, with no postcode and no city: each taxes every address in its state.
	 *
	 * @return string[] `priority name` of each.
	 */
	private function rows_without_a_place() {
		$rows = array();
		foreach ( $this->rows() as $row ) {
			if ( array() === $row['postcodes'] && array() === $row['cities'] && 0 === strpos( $row['name'], 'MONTEZUMA DOLORES : ' ) ) {
				$rows[] = $row['priority'] . ' ' . $row['name'];
			}
		}

		return $rows;
	}

	/**
	 * Dolores merged, with a merchant's Colorado 1% at priority 7: in town keeps 7.3% and
	 * outside town 3.3%, each set with a 0% row at 7, and the merchant's 1% still taxes
	 * every other address.
	 *
	 * @param string $message Assertion message.
	 */
	private function assert_dolores_merged_beside_a_state_wide_rate( $message ) {
		$this->assertSame( array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET ), $this->area_labels(), $message );
		$this->assertSame(
			array(
				'1 MONTEZUMA DOLORES : City Tax'        => 4.0,
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				'7 MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' => 0.0,
			),
			$this->rates_at_area( 'MONTEZUMA DOLORES' ),
			$message
		);
		$this->assertSame(
			array(
				'3 MONTEZUMA DOLORES : Special Tax'     => 0.4,
				'4 MONTEZUMA DOLORES : State Sales Tax' => 2.9,
				'7 MONTEZUMA DOLORES : Manual Rate Nullified (Automated Taxes)' => 0.0,
			),
			$this->rates_at_area( self::OUTSIDE_TOWN_SET ),
			$message
		);
		$this->assertCount( 8, $this->rows(), $message );
		foreach ( array( '81323', '81323-9733', '81323-9755' ) as $postcode ) {
			$this->assertSame( 7.3, $this->table_rate( $postcode, 'Dolores' ), $message . ', in town at ' . $postcode );
		}
		$this->assertSame( 3.3, $this->table_rate( '81323-9704', 'Dolores' ), $message . ', outside town' );
		$this->assertSame( 1.0, $this->table_rate( '81230', 'Gunnison' ), $message . ', Gunnison' );
		$this->assertSame( 1.0, $this->table_rate( '80202', 'Denver' ), $message . ', Denver' );
	}

	/**
	 * A merge stopped part way leaves each address taxed by its old rows or by its set,
	 * wherever it stopped. Moving a row, deleting one and adding a set's 0% row each take
	 * more than one query, and a stop between them left a row of ours with no postcode and
	 * no city, which taxes every address in the state until the rerun: Gunnison charged
	 * Dolores's City Tax, and a 0% row outranked a merchant's Colorado 1% everywhere
	 * (CezaryDrewniak's review). Each of those steps is one transaction now, so a stop
	 * undoes the step it stopped in. The rerun then finishes the merge.
	 *
	 * After a stop, each Dolores address pays no more than its old rows charged before the
	 * merge and no less than its set: before the merge the merchant's 1% adds to them (no
	 * lookup added their 0% rows), and from WooCommerce 11.3.1 outside-town 81323-9704
	 * also gets in town's City Tax from the 81323 rows (see #3107), which its set does not.
	 * Gunnison, and its ZIP typed with the city Dolores, pay only the merchant's 1%.
	 */
	public function test_merge_tool_stopped_part_way_leaves_no_row_without_a_place() {
		$this->save_rates_by_tax_area();

		// Each address and what its set charges after the merge.
		$addresses = array(
			'81323'      => 7.3,
			'81323-9733' => 7.3,
			'81323-9755' => 7.3,
			'81323-9704' => 3.3,
		);

		for ( $stop_at = 1; $stop_at < 500; ++$stop_at ) {
			$this->reset_rate_table();
			( new \Automattic\WCServices\Tax\TaxAreaLookup() )->forget_all();
			$this->insert_dolores_rows_saved_per_typed_address();
			$this->insert_state_wide_row( 7 );

			$before = array();
			foreach ( $addresses as $postcode => $merged ) {
				$before[ $postcode ] = $this->table_rate( $postcode, 'Dolores' );
			}

			$writes = 0;
			$stop   = static function ( $query ) use ( &$writes, $stop_at ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $query ) && ++$writes === $stop_at ) {
					throw new RuntimeException( 'Stopped' );
				}

				return $query;
			};
			add_filter( 'query', $stop );
			$stopped = false;
			try {
				$this->merge( false, self::savepoints() );
			} catch ( RuntimeException $e ) {
				$stopped = true;
			} finally {
				remove_filter( 'query', $stop );
			}
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			wp_cache_flush();

			if ( ! $stopped ) {
				$this->assert_dolores_merged_beside_a_state_wide_rate( 'One run' );
				break;
			}

			$message = 'Stopped before write ' . $stop_at;
			$this->assertSame( array(), $this->rows_without_a_place(), $message );
			$this->assertSame( 1.0, $this->table_rate( '81230', 'Gunnison' ), $message . ', Gunnison' );
			$this->assertSame( 1.0, $this->table_rate( '81230', 'Dolores' ), $message . ', another ZIP typed with the city Dolores' );
			$this->assertSame( 1.0, $this->table_rate( '80202', 'Denver' ), $message . ', Denver' );
			foreach ( $addresses as $postcode => $merged ) {
				$rate = $this->table_rate( $postcode, 'Dolores' );
				$this->assertGreaterThanOrEqual( $merged, $rate, $message . ', ' . $postcode . ' below its set' );
				$this->assertLessThanOrEqual( $before[ $postcode ], $rate, $message . ', ' . $postcode . ' above its old rows' );
			}

			$this->merge( false, self::savepoints() );
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );

			$this->assert_dolores_merged_beside_a_state_wide_rate( $message . ', then run again' );
		}

		$this->assertGreaterThan( 20, $stop_at, 'The merge wrote too little to stop it part way.' );
		$this->assertLessThan( 500, $stop_at, 'The merge never ran through.' );
	}

	/**
	 * A merge started while another runs (a second WP-CLI run, or a Tools click repeated
	 * after the first timed out) changes nothing, wherever the first one is. Both moved
	 * the same rows before: a kept row got its City twice, was no longer a set's row, and
	 * the table taxed its addresses from the merchant's rows (CezaryDrewniak's review).
	 * The second run is started inside the first, before each query it writes.
	 */
	public function test_merge_tool_a_merge_started_while_another_runs_changes_nothing() {
		$this->save_rates_by_tax_area();

		$seconds = array();

		for ( $start_at = 1; $start_at < 500; ++$start_at ) {
			$this->reset_rate_table();
			( new \Automattic\WCServices\Tax\TaxAreaLookup() )->forget_all();
			$this->insert_dolores_rows_saved_per_typed_address();
			$this->insert_state_wide_row( 7 );

			$writes = 0;
			$second = null;
			$start  = function ( $query ) use ( &$writes, &$second, $start_at ) {
				if ( null === $second && preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $query ) && ++$writes === $start_at ) {
					$second = array();
					$second = $this->merge( false );
				}

				return $query;
			};
			add_filter( 'query', $start );
			try {
				$this->merge( false );
			} finally {
				remove_filter( 'query', $start );
			}
			WC_Cache_Helper::invalidate_cache_group( 'taxes' );

			if ( null === $second ) {
				$this->assert_dolores_merged_beside_a_state_wide_rate( 'One run' );
				break;
			}

			$this->assert_dolores_merged_beside_a_state_wide_rate( 'Second run started before write ' . $start_at );
			$seconds[ $start_at ] = $second;
		}

		$this->assertGreaterThan( 20, $start_at, 'The merge wrote too little to start another inside it.' );
		$this->assertLessThan( 500, $start_at, 'The merge never ran through.' );

		foreach ( $seconds as $at => $second ) {
			$this->assertTrue( $second['running'] ?? false, 'Second run started before write ' . $at . ': it did not report the first.' );
			$this->assertNull( $second['backed_up'], 'Second run started before write ' . $at . ': it wrote a backup.' );
		}
	}

	/**
	 * While another database connection runs a merge (another request or WP-CLI process),
	 * a merge changes nothing and says so; a dry run still reports. Once that merge is
	 * done, the next run merges.
	 */
	public function test_merge_tool_changes_nothing_while_another_process_merges() {
		$this->insert_dolores_rows_saved_per_typed_address();
		$this->save_rates_by_tax_area();
		$before = $this->rows();

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = \Automattic\WCServices\Tax\TaxAreaRates::merge_lock_name();
		try {
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ), 'The test could not take the lock.' );

			$report = $this->merge( false );
			$this->assertTrue( $report['running'] );
			$this->assertNull( $report['backed_up'] );
			$this->assertSame( array( 0, 0, 0 ), array( $report['kept'], $report['deleted'], $report['addresses'] ) );
			$this->assertSame( $before, $this->rows() );
			$this->assertNull( $this->tax_area_of( '81323-9733', 'Dolores' ) );
			$this->assertStringContainsString( 'another merge', \Automattic\WCServices\Tax\TaxAreaRates::format_report( $report ) );

			$preview = $this->merge( true );
			$this->assertFalse( $preview['running'] );
			$this->assertSame( 5, $preview['kept'] );

			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

			$report = $this->merge( false );
			$this->assertFalse( $report['running'] );
			$this->assertTrue( $report['backed_up'] );
			$this->assertSame( array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET ), $this->area_labels() );
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ), 'The merge kept the lock.' );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			$other->close();
		}
	}

	/**
	 * A database that refuses named locks still merges, as before the lock.
	 */
	public function test_merge_tool_merges_where_named_locks_are_refused() {
		global $wpdb;

		$this->insert_dolores_rows_saved_per_typed_address();
		$this->save_rates_by_tax_area();

		$refuse = static function ( $query ) {
			return preg_replace( '/\b(GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\b/', 'NO_SUCH_FUNCTION', $query );
		};
		$show   = $wpdb->show_errors( false );
		add_filter( 'query', $refuse );
		try {
			$report = $this->merge( false );
		} finally {
			remove_filter( 'query', $refuse );
			$wpdb->show_errors( $show );
		}

		$this->assertFalse( $report['running'] );
		$this->assertTrue( $report['backed_up'] );
		$this->assertSame( array( 'MONTEZUMA DOLORES', self::OUTSIDE_TOWN_SET ), $this->area_labels() );
	}
}
