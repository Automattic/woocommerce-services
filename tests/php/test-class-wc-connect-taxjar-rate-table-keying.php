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
 * The 81323 (Dolores, CO) answers are the August 2026 probes for WOOTAX-315: in town
 * 7.3% (City 4%, Special 0.4%, State 2.9%), outside town 3.3% (Special 0.4%, State 2.9%),
 * both under the tax area MONTEZUMA / DOLORES; the misspelled town "Delores" was answered
 * as DOLORES / RICO at 8.97%. The store is in Denver, CO. TaxJar is not called.
 *
 * @group wootax-314
 */
class WP_Test_WC_Connect_TaxJar_Rate_Table_Keying extends WC_Unit_Test_Case {

	/**
	 * The product in every lookup.
	 *
	 * @var WC_Product
	 */
	private $product;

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
				$body  = json_decode( $json, true );
				$lines = array();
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
		$taxes = $this->integration( $answer, $store )->calculate_tax(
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
	 * @return float Sum of the matched rates, as a percentage.
	 */
	private function table_rate( $postcode, $city ) {
		return round( (float) array_sum( wp_list_pluck( $this->table_rates( $postcode, $city ), 'rate' ) ), 4 );
	}

	/**
	 * The rate ids such an order is charged under at an address, by priority. WooCommerce
	 * Analytics groups the order's taxes by these ids (WOOTAX-255).
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @return int[]
	 */
	private function table_rate_ids( $postcode, $city ) {
		return array_map( 'intval', array_keys( $this->table_rates( $postcode, $city ) ) );
	}

	/**
	 * The rows WooCommerce matches at an address, by rate id.
	 *
	 * @param string $postcode Postcode as typed.
	 * @param string $city     City as typed.
	 * @return array[]
	 */
	private function table_rates( $postcode, $city ) {
		return WC_Tax::find_rates(
			\Automattic\WCServices\Tax\Address::from_options(
				array(
					'to_country' => 'US',
					'to_state'   => 'CO',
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
}
