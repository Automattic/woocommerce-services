<?php
/**
 * Tests for which rate row each tax in a TaxJar answer is saved in.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Rate_Row_Names
 *
 * A lookup saves each tax in TaxJar's answer (City, County, Special, State) in a rate
 * row of its own for the address. TaxJar usually lists them in that order, but not
 * always: real answers for Albany, NY came back as Special, City, County, State for a
 * $150 coat and Special, County, City, State for a $50 shirt. Each tax keeps its own
 * row whatever the order of the answer, so a row is never renamed to another tax and
 * no tax gets a second row.
 *
 * The store and the customer are in Albany, NY 12207. There the County and State rates
 * are 4% each and City and Special are 0%. Clothing under $110 has no State tax, so the
 * shirt is answered at County 4% only. The tool stands for a product the state taxes
 * with every local tax at 0%: State 4% only.
 *
 * A rate answered at 0% gets no row and leaves an existing row as it is (WOOTAX-416).
 * So City and Special get no row here, and each tax that does is saved at the priority
 * of its place among the US taxes: County at 2 and State at 4.
 */
class WP_Test_WC_Connect_TaxJar_Rate_Row_Names extends WC_Unit_Test_Case {

	/**
	 * Products created for the fixture, by name.
	 *
	 * @var WC_Product[]
	 */
	private $products = array();

	/**
	 * TaxJar requests the integrations made.
	 *
	 * @var int
	 */
	private $requests = 0;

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
	 * An empty rate table, a $150 coat, a $50 shirt and a $30 tool.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();
		WC()->customer->set_is_vat_exempt( false );

		foreach ( array(
			'coat'  => 150,
			'shirt' => 50,
			'tool'  => 30,
		) as $name => $price ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_regular_price( $price );
			$product->save();

			$this->products[ $name ] = $product;
		}
	}

	/**
	 * Remove the fixture rows and products.
	 */
	public function tear_down() {
		$this->reset_rate_table();

		foreach ( $this->products as $product ) {
			$product->delete( true );
		}
		$this->products = array();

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
	 * The coat's answer in the order TaxJar usually lists the taxes.
	 *
	 * @return array
	 */
	private static function coat_in_the_usual_order() {
		return array(
			'combined_tax_rate'    => 0.08,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.04,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.04,
		);
	}

	/**
	 * The coat's answer in the order a real answer listed the taxes: Special, City, County, State.
	 *
	 * @return array
	 */
	private static function coat_as_answered() {
		return array(
			'combined_tax_rate'    => 0.08,
			'special_tax_rate'     => 0.0,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.04,
			'state_sales_tax_rate' => 0.04,
		);
	}

	/**
	 * The shirt's answer in the order a real answer listed the taxes: Special, County, City, State.
	 *
	 * @return array
	 */
	private static function shirt_as_answered() {
		return array(
			'combined_tax_rate'    => 0.04,
			'special_tax_rate'     => 0.0,
			'county_tax_rate'      => 0.04,
			'city_tax_rate'        => 0.0,
			'state_sales_tax_rate' => 0.0,
		);
	}

	/**
	 * An answer the state taxes with every local tax at 0%: State 4%, County 0%.
	 *
	 * A 0% answer gives a row saved before the update the old rule only for a line the
	 * state taxes (see store_answered_rate()). The shirt's 0% State never does, so the
	 * tests of the record of old rows look up this answer after the coat: its 0% County
	 * would delete the County row the coat rewrote if the record lost it.
	 *
	 * @return array
	 */
	private static function tool_as_answered() {
		return array(
			'combined_tax_rate'    => 0.04,
			'special_tax_rate'     => 0.0,
			'county_tax_rate'      => 0.0,
			'city_tax_rate'        => 0.0,
			'state_sales_tax_rate' => 0.04,
		);
	}

	/**
	 * An integration whose TaxJar answers each line with the rates a callback gives.
	 *
	 * A new integration remembers nothing from an earlier one, as a new request.
	 *
	 * @param callable   $answer_for Returns the rates for one request line, by TaxJar key.
	 * @param array|null $shipping   Rates for shipping, by TaxJar key; null when shipping is not taxed.
	 * @param string     $county     County TaxJar names in the answer.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function albany_integration( callable $answer_for, $shipping = null, $county = 'ALBANY' ) {
		$integration = $this->getMockBuilder( 'WC_Connect_TaxJar_Integration' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'smartcalcs_cache_request', 'get_store_settings', '_log' ) )
			->getMock();

		$integration->method( 'get_store_settings' )->willReturn(
			array(
				'country'  => 'US',
				'state'    => 'NY',
				'postcode' => '12207',
				'city'     => 'Albany',
				'street'   => '4 Pine West Plaza',
			)
		);

		$integration->method( 'smartcalcs_cache_request' )->willReturnCallback(
			function ( $json ) use ( $answer_for, $shipping, $county ) {
				++$this->requests;
				$body  = json_decode( $json, true );
				$lines = array();
				foreach ( $body['line_items'] ?? array() as $line_item ) {
					$lines[] = array_merge(
						array(
							'id'             => $line_item['id'],
							'taxable_amount' => (float) $line_item['unit_price'],
						),
						$answer_for( $line_item )
					);
				}

				$breakdown = array( 'line_items' => $lines );
				if ( null !== $shipping ) {
					$breakdown['shipping'] = $shipping;
				}

				return array(
					'body' => wp_json_encode(
						array(
							'tax' => array(
								'rate'            => 0.08,
								'freight_taxable' => null !== $shipping,
								'has_nexus'       => true,
								'jurisdictions'   => array(
									'county' => $county,
									'city'   => 'ALBANY',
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
	 * Answers each product with its own rates.
	 *
	 * @param array $answers Rates by product name.
	 * @return callable
	 */
	private function answer_by_product( array $answers ) {
		return function ( $line_item ) use ( $answers ) {
			foreach ( $this->products as $name => $product ) {
				if ( 0 === strpos( $line_item['id'], $product->get_id() . '-' ) ) {
					return $answers[ $name ];
				}
			}

			return array();
		};
	}

	/**
	 * Look up the tax on products shipped to Albany 12207 (or another Albany ZIP), as checkout does.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration under test.
	 * @param string[]                      $names       Products in the cart, by name.
	 * @param float                         $shipping    Shipping amount.
	 * @param string                        $zip         ZIP code.
	 * @return array calculate_tax() result.
	 */
	private function look_up( $integration, array $names, $shipping = 0, $zip = '12207' ) {
		$line_items = array();
		foreach ( $names as $name ) {
			$product      = $this->products[ $name ];
			$line_items[] = array(
				'id'               => $this->line_id( $name ),
				'quantity'         => 1,
				'product_tax_code' => '',
				'unit_price'       => (float) $product->get_regular_price(),
				'discount'         => 0,
			);
		}

		$taxes = $integration->calculate_tax(
			array(
				'to_country'      => 'US',
				'to_state'        => 'NY',
				'to_zip'          => $zip,
				'to_city'         => 'Albany',
				'to_street'       => '4 Pine West Plaza',
				'shipping_amount' => $shipping,
				'line_items'      => $line_items,
			)
		);

		$this->assertIsArray( $taxes, 'The lookup did not complete.' );

		return $taxes;
	}

	/**
	 * The id a product's line is sent to TaxJar with.
	 *
	 * @param string $name Product name.
	 * @return string
	 */
	private function line_id( $name ) {
		return $this->products[ $name ]->get_id() . '-' . substr( md5( $name ), 0, 12 ) . '-0';
	}

	/**
	 * Every rate row, by name: id, priority and rate.
	 *
	 * @param string $tax_class Tax class.
	 * @return array<string, array{id: int, priority: int, rate: float}>
	 */
	private function rows_by_name( $tax_class = '' ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT tax_rate_id, tax_rate_name, tax_rate_priority, tax_rate FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_class = %s ORDER BY tax_rate_priority, tax_rate_id", $tax_class ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$by_name = array();
		foreach ( $rows as $row ) {
			$this->assertArrayNotHasKey( $row['tax_rate_name'], $by_name, 'Two rows for one tax: ' . $row['tax_rate_name'] );

			$by_name[ $row['tax_rate_name'] ] = array(
				'id'       => (int) $row['tax_rate_id'],
				'priority' => (int) $row['tax_rate_priority'],
				'rate'     => (float) $row['tax_rate'],
			);
		}

		return $by_name;
	}

	/**
	 * What an order taxed from the table (a failed lookup, a REST or POS order) is charged at Albany 12207.
	 *
	 * @param string $zip ZIP code.
	 * @return float Sum of the rates, as a percentage.
	 */
	private function table_rate( $zip = '12207' ) {
		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'NY',
				'postcode'  => $zip,
				'city'      => 'ALBANY',
				'tax_class' => '',
			)
		);

		return (float) array_sum( wp_list_pluck( $rates, 'rate' ) );
	}

	/**
	 * Save rows for Albany 12207 as 3.7.7 did: each tax at the priority of its place in the answer.
	 *
	 * @param array  $rates Rates as percentages, by TaxJar key, in the order of the answer.
	 * @param string $zip   ZIP code.
	 * @return int[] Row ids, by TaxJar key.
	 */
	private function save_rows_as_3_7_7( array $rates, $zip = '12207' ) {
		$ids      = array();
		$priority = 1;
		foreach ( $rates as $key => $rate ) {
			$id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'NY',
					'tax_rate_name'     => 'ALBANY ALBANY : ' . ucwords( str_replace( '_', ' ', str_replace( '_tax_rate', '', $key ) ) ) . ' Tax',
					'tax_rate_priority' => $priority++,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate'          => $rate,
					'tax_rate_class'    => '',
				)
			);
			WC_Tax::_update_tax_rate_postcodes( $id, $zip );
			WC_Tax::_update_tax_rate_cities( $id, 'ALBANY' );

			$ids[ $key ] = (int) $id;
		}

		return $ids;
	}

	/**
	 * Add a merchant's own New York rate, limited to no postcode or city, in the Standard class.
	 *
	 * @param string $name     Rate name.
	 * @param int    $priority Priority.
	 * @param float  $rate     Rate as a percentage.
	 * @return int Row id.
	 */
	private function add_state_wide_rate( $name, $priority, $rate ) {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => $rate,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Read the record of the rows saved before the update, as a lookup does when it starts.
	 *
	 * @param WC_Connect_TaxJar_Integration $integration Integration under test.
	 */
	private function read_old_rule_rows( $integration ) {
		$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'get_old_rule_rows' );
		$method->setAccessible( true );
		$method->invoke( $integration );
	}

	/**
	 * Store a 0% answer at priority 1 as a lookup does for a line the state taxes, on a new
	 * integration, and end the lookup, which gives rows saved before the update the old rule.
	 *
	 * @param array  $location  Location in the `to_*` shape.
	 * @param string $rate_name Name the lookup gives the tax.
	 */
	private function store_zero_rate( array $location, $rate_name ) {
		$integration = $this->albany_integration( '__return_empty_array' );
		$this->read_old_rule_rows( $integration );

		$taxed_by_state = new ReflectionProperty( 'WC_Connect_TaxJar_Integration', 'old_rule_line_taxed_by_state' );
		$taxed_by_state->setAccessible( true );
		$taxed_by_state->setValue( $integration, true );

		foreach ( array(
			'store_answered_rate' => array( $location, 0.0, '', 1, 1, $rate_name ),
			'apply_old_rule_once' => array(),
		) as $name => $args ) {
			$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', $name );
			$method->setAccessible( true );
			$method->invokeArgs( $integration, $args );
		}
	}

	/**
	 * The rates a line is charged from a lookup, by row name.
	 *
	 * @param array  $taxes       calculate_tax() result.
	 * @param string $name        Product name.
	 * @param array  $answer      The rates TaxJar answered for the line, by TaxJar key.
	 * @return array<string, float>
	 */
	private function charged_by_name( array $taxes, $name, array $answer ) {
		$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'get_looked_up_rates' );
		$method->setAccessible( true );

		$line  = (object) array_merge( array( 'taxable_amount' => (float) $this->products[ $name ]->get_regular_price() ), $answer );
		$rates = $method->invoke( $this->albany_integration( '__return_empty_array' ), $taxes['rate_ids'][ $this->line_id( $name ) ], $line );

		return array_column( $rates, 'rate', 'label' );
	}

	/**
	 * The rows an answer in the usual order writes: each tax at the priority of its place
	 * among City, County, Special and State, so County at 2 and State at 4. Rows saved
	 * before this keep their priorities. City and Special are answered at 0% and get no row.
	 */
	public function test_answer_in_the_usual_order_writes_each_tax_at_its_usual_priority() {
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ) ), array( 'coat' ) );

		$rows = $this->rows_by_name();

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => array( 2, 4.0 ),
				'ALBANY ALBANY : State Sales Tax' => array( 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['priority'], $row['rate'] );
				},
				$rows
			)
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * An answer that lists the same taxes in another order reuses each tax's own row:
	 * same id, same name, same priority, same rate. No row is renamed.
	 */
	public function test_answer_in_another_order_keeps_each_tax_in_its_own_row() {
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ) ), array( 'coat' ) );
		$before = $this->rows_by_name();

		$taxes = $this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_as_answered() ) ) ), array( 'coat' ) );

		$this->assertSame( $before, $this->rows_by_name() );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );

		// The line is charged County and State, each under its own name.
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 4.0,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->charged_by_name( $taxes, 'coat', self::coat_as_answered() )
		);
	}

	/**
	 * The first answer for an address in another order saves the taxes at the same
	 * priorities as one in the usual order. Taken in the answer's order, County would
	 * be at 3.
	 */
	public function test_first_answer_in_another_order_saves_the_taxes_at_their_usual_priorities() {
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_as_answered() ) ) ), array( 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 2,
				'ALBANY ALBANY : State Sales Tax' => 4,
			),
			wp_list_pluck( $this->rows_by_name(), 'priority' )
		);
	}

	/**
	 * The real Albany answers in separate requests: the coat (Special, City, County,
	 * State), then the shirt (Special, County, City, State), then the coat again. Each
	 * tax stays in one row, with the same id, through all three.
	 *
	 * Before, the shirt's answer renamed the County row at priority 3 to "City Tax" and
	 * the City row at priority 2 to "County Tax", and the coat's renamed them back.
	 *
	 * The shirt's State 0% leaves the State row at 4% (WOOTAX-416), and its 0% City and
	 * Special add no row.
	 */
	public function test_albany_answers_in_two_orders_keep_one_row_per_tax() {
		$answers = array(
			'coat'  => self::coat_as_answered(),
			'shirt' => self::shirt_as_answered(),
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );
		$after_coat = $this->rows_by_name();
		$this->assertCount( 2, $after_coat );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'shirt' ) );
		$after_shirt = $this->rows_by_name();
		$this->assertSame( wp_list_pluck( $after_coat, 'id' ), wp_list_pluck( $after_shirt, 'id' ), 'The shirt moved a tax to another row.' );
		$this->assertSame( wp_list_pluck( $after_coat, 'priority' ), wp_list_pluck( $after_shirt, 'priority' ) );
		$this->assertSame( 4.0, $after_shirt['ALBANY ALBANY : County Tax']['rate'] );
		$this->assertSame( 4.0, $after_shirt['ALBANY ALBANY : State Sales Tax']['rate'] );

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );
		$this->assertSame( $after_coat, $this->rows_by_name() );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * The coat and the shirt in one cart, each answer in its own order. The rows keep the
	 * highest rate a line answered for each tax, so the table charges the address's 8%.
	 *
	 * Before, the two lines' taxes met in the rows by position: the coat's County 4% and
	 * the shirt's County 4% landed in two rows, and the table charged 12%.
	 */
	public function test_albany_coat_and_shirt_in_one_cart_leave_the_table_at_the_address_rate() {
		$answers = array(
			'coat'  => self::coat_as_answered(),
			'shirt' => self::shirt_as_answered(),
		);

		$taxes = $this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat', 'shirt' ) );

		$rows = $this->rows_by_name();
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 4.0,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			wp_list_pluck( $rows, 'rate' )
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );

		// Both lines point at the same rows, and each is charged its own answer under the right names.
		$this->assertSame( $taxes['rate_ids'][ $this->line_id( 'coat' ) ], $taxes['rate_ids'][ $this->line_id( 'shirt' ) ] );
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 4.0,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->charged_by_name( $taxes, 'coat', self::coat_as_answered() )
		);
		$this->assertSame(
			array( 'ALBANY ALBANY : County Tax' => 4.0 ),
			$this->charged_by_name( $taxes, 'shirt', self::shirt_as_answered() )
		);
	}

	/**
	 * Each rate a line is charged carries the name of its own tax and its own percent,
	 * also when the answer lists the taxes in another order. All four rates differ here,
	 * as in Manhattan, where a city tax was once shown as "Special Tax 4.875%".
	 */
	public function test_each_charged_rate_has_the_name_of_its_own_tax() {
		$answer = array(
			'combined_tax_rate'    => 0.0925,
			'special_tax_rate'     => 0.00375,
			'county_tax_rate'      => 0.001,
			'city_tax_rate'        => 0.04875,
			'state_sales_tax_rate' => 0.04,
		);

		$taxes = $this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => $answer ) ) ), array( 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : City Tax'        => 4.875,
				'ALBANY ALBANY : County Tax'      => 0.1,
				'ALBANY ALBANY : Special Tax'     => 0.375,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->charged_by_name( $taxes, 'coat', $answer )
		);

		$rows = $this->rows_by_name();
		$this->assertSame( 4.875, $rows['ALBANY ALBANY : City Tax']['rate'] );
		$this->assertSame( 0.375, $rows['ALBANY ALBANY : Special Tax']['rate'] );
	}

	/**
	 * A rate other than the four US taxes goes after them, as it did when it came last in
	 * the answer. The `woocommerce_services_override_tax_rate` filter adds a Country rate
	 * to a US answer, for example.
	 */
	public function test_other_rates_follow_the_us_taxes() {
		$answer = array(
			'combined_tax_rate'    => 0.09,
			'state_sales_tax_rate' => 0.04,
			'country_tax_rate'     => 0.01,
			'special_tax_rate'     => 0.0,
			'county_tax_rate'      => 0.04,
			'city_tax_rate'        => 0.0,
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => $answer ) ) ), array( 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 2,
				'ALBANY ALBANY : State Sales Tax' => 4,
				'ALBANY ALBANY : Country Tax'     => 5,
			),
			wp_list_pluck( $this->rows_by_name(), 'priority' )
		);
	}

	/**
	 * A table 3.7.7 saved from an answer in another order (Special, City, County, State)
	 * holds County at 3 and City at 2. The coat's answer stores County at 2, and its 0%
	 * Special leaves the row at 3 as it is, so without moving the rows the table kept
	 * County twice: 12% for an 8% address, which a failed lookup charged.
	 *
	 * Each tax's row moves to its priority, with its id and rate, before the rates are
	 * stored. The 0% rows 3.7.7 saved were saved before the update, so this first lookup
	 * deletes them for the coat's 0% City and Special (see
	 * test_rows_saved_before_the_update_get_the_old_rule_once()).
	 */
	public function test_table_saved_by_3_7_7_in_another_order_ends_at_the_address_rate() {
		$ids = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'city_tax_rate'        => 0.0,
				'county_tax_rate'      => 4.0,
				'state_sales_tax_rate' => 4.0,
			)
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );

		$taxes = $this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ) ), array( 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => array( $ids['county_tax_rate'], 2, 4.0 ),
				'ALBANY ALBANY : State Sales Tax' => array( $ids['state_sales_tax_rate'], 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['id'], $row['priority'], $row['rate'] );
				},
				$this->rows_by_name()
			)
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 4.0,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->charged_by_name( $taxes, 'coat', self::coat_in_the_usual_order() )
		);
	}

	/**
	 * Manhattan's taxes saved by 3.7.7 in another order, City 4.5% at 2 and County 0% at
	 * 3, then an order answered 0% for every tax, as clothing under $110 is.
	 *
	 * The rows were saved before the update, but the state does not tax the line, so its
	 * 0% answers say nothing about the address: the rows move to their priorities and keep
	 * their rates, and the table stays at the address's 8.875%. The taxable lookup after it
	 * gives them the old rule (see test_rows_saved_before_the_update_get_the_old_rule_once()):
	 * its 0% County deletes the County row 3.7.7 saved. After that an exempt order leaves
	 * the rows as they are.
	 */
	public function test_table_saved_by_3_7_7_keeps_its_rates_for_an_exempt_first_lookup() {
		$this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.375,
				'city_tax_rate'        => 4.5,
				'county_tax_rate'      => 0.0,
				'state_sales_tax_rate' => 4.0,
			)
		);
		$this->assertEqualsWithDelta( 8.875, $this->table_rate(), 0.0001 );

		$exempt = array(
			'combined_tax_rate'    => 0.0,
			'city_tax_rate'        => 0.0,
			'county_tax_rate'      => 0.0,
			'special_tax_rate'     => 0.0,
			'state_sales_tax_rate' => 0.0,
		);
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'shirt' => $exempt ) ) ), array( 'shirt' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : City Tax'        => array( 1, 4.5 ),
				'ALBANY ALBANY : County Tax'      => array( 2, 0.0 ),
				'ALBANY ALBANY : Special Tax'     => array( 3, 0.375 ),
				'ALBANY ALBANY : State Sales Tax' => array( 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['priority'], $row['rate'] );
				},
				$this->rows_by_name()
			)
		);
		$this->assertEqualsWithDelta( 8.875, $this->table_rate(), 0.0001 );

		$taxable = array(
			'combined_tax_rate'    => 0.08875,
			'special_tax_rate'     => 0.00375,
			'city_tax_rate'        => 0.045,
			'county_tax_rate'      => 0.0,
			'state_sales_tax_rate' => 0.04,
		);
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => $taxable ) ) ), array( 'coat' ) );

		$after_taxable = $this->rows_by_name();
		$this->assertSame(
			array(
				'ALBANY ALBANY : City Tax'        => array( 1, 4.5 ),
				'ALBANY ALBANY : Special Tax'     => array( 3, 0.375 ),
				'ALBANY ALBANY : State Sales Tax' => array( 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['priority'], $row['rate'] );
				},
				$after_taxable
			)
		);
		$this->assertEqualsWithDelta( 8.875, $this->table_rate(), 0.0001 );

		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'shirt' => $exempt ) ) ), array( 'shirt' ) );

		$this->assertSame( $after_taxable, $this->rows_by_name() );
		$this->assertEqualsWithDelta( 8.875, $this->table_rate(), 0.0001 );
	}

	/**
	 * The coat and the shirt in one cart, each answered in its own order, as 3.7.7 saved
	 * them: it kept the highest rate at each priority and the last line's name, so the row
	 * named City Tax holds County's 4% (Special 0% at 1, County 4% at 2, City 4% at 3,
	 * State 4% at 4). The table charges 12% for Albany's 8%, and nothing in the table
	 * tells that row from a real 4% City rate. Under the rule that a 0% answer leaves a
	 * row as it is (WOOTAX-416), the coat's 0% City never touches it, so it never heals.
	 *
	 * Rows saved before the update get the rule from before WOOTAX-416 once (D-6): the
	 * highest rate id at the update is recorded, and the first lookup that answers for an
	 * old row deletes it for a 0% answer and rewrites it for an answer above 0%. A row it
	 * rewrote then follows the WOOTAX-416 rule. So the coat's lookup deletes the City and
	 * Special rows and keeps County and State, with their ids: 8%. A lookup the state
	 * taxes after it, with County at 0% (the tool), leaves the County row at 4%, as for
	 * any row saved since.
	 *
	 * One TaxJar request per lookup, as before.
	 */
	public function test_rows_saved_before_the_update_get_the_old_rule_once() {
		$ids = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'county_tax_rate'      => 4.0,
				'city_tax_rate'        => 4.0,
				'state_sales_tax_rate' => 4.0,
			)
		);
		$this->assertEqualsWithDelta( 12.0, $this->table_rate(), 0.0001 );

		$answers        = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);
		$this->requests = 0;

		$taxes = $this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );

		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001, 'The row 3.7.7 left holding County\'s rate under the City name is still charged.' );
		$after_coat = $this->rows_by_name();
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => array( $ids['county_tax_rate'], 2, 4.0 ),
				'ALBANY ALBANY : State Sales Tax' => array( $ids['state_sales_tax_rate'], 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['id'], $row['priority'], $row['rate'] );
				},
				$after_coat
			)
		);
		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => 4.0,
				'ALBANY ALBANY : State Sales Tax' => 4.0,
			),
			$this->charged_by_name( $taxes, 'coat', self::coat_as_answered() )
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool' ) );
		$this->assertSame( $after_coat, $this->rows_by_name(), 'A row the old rule rewrote got it again.' );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );

		$this->assertSame( 2, $this->requests, 'TaxJar requests' );
	}

	/**
	 * The same 3.7.7 table (12%), then a $50 shirt first, which New York's state tax
	 * exempts (clothing under $110), as jeans are: State 0%, County 4%. The state does not
	 * tax the line, so its 0% answers say nothing about the address: the State row keeps
	 * its 4% and the City row its 4%, and the table stays at 12%. Deleting the State row
	 * would charge a $150 coat ordered while TaxJar does not answer $6.00 instead of
	 * $12.00. The coat's lookup after it then gives the rows the old rule: 8%.
	 */
	public function test_rows_saved_before_the_update_keep_their_rates_for_a_line_the_state_exempts() {
		$ids = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'county_tax_rate'      => 4.0,
				'city_tax_rate'        => 4.0,
				'state_sales_tax_rate' => 4.0,
			)
		);

		$answers = array(
			'coat'  => self::coat_as_answered(),
			'shirt' => self::shirt_as_answered(),
		);
		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'shirt' ) );

		$this->assertSame( $ids['state_sales_tax_rate'], $this->rows_by_name()['ALBANY ALBANY : State Sales Tax']['id'] ?? null, 'The State row was deleted.' );
		$this->assertEqualsWithDelta( 12.0, $this->table_rate(), 0.0001 );

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => $ids['county_tax_rate'],
				'ALBANY ALBANY : State Sales Tax' => $ids['state_sales_tax_rate'],
			),
			wp_list_pluck( $this->rows_by_name(), 'id' )
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * The same 3.7.7 table, then the tool and the coat in one cart, the tool first. The
	 * state taxes the tool, yet its 0% County does not delete the County row the coat
	 * answers at 4% in the same lookup: as before WOOTAX-416, a row keeps the highest rate
	 * a line answered. So County and State keep their ids, and the City and Special rows
	 * go: 8%.
	 */
	public function test_rows_saved_before_the_update_keep_a_row_another_line_taxes() {
		$ids = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'county_tax_rate'      => 4.0,
				'city_tax_rate'        => 4.0,
				'state_sales_tax_rate' => 4.0,
			)
		);

		$answers = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);
		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool', 'coat' ) );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => $ids['county_tax_rate'],
				'ALBANY ALBANY : State Sales Tax' => $ids['state_sales_tax_rate'],
			),
			wp_list_pluck( $this->rows_by_name(), 'id' )
		);
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * Carts with the shirt, which the state exempts, and a line the state taxes: the coat,
	 * before or after the shirt, or shipping, which TaxJar answers as for the coat.
	 *
	 * @return array
	 */
	public function data_shirt_with_a_line_the_state_taxes() {
		return array(
			'shirt first'    => array( array( 'shirt', 'coat' ), false ),
			'coat first'     => array( array( 'coat', 'shirt' ), false ),
			'taxed shipping' => array( array( 'shirt' ), true ),
		);
	}

	/**
	 * The same 3.7.7 table, with the merchant's own New York rates, limited to no ZIP or
	 * city, at the priorities of its Special (1) and City (3) rows: 0.5% and 1%. The
	 * address's rows outrank them there, so the table charges 12%.
	 *
	 * The coat's lookup deletes the 0% Special and City rows saved before the update. Then
	 * nothing outranks the merchant's rates at those priorities, so a 0% row is added
	 * beside each (see shadow_unscoped_rates_above_components()): 8%. The shirt in the
	 * same cart, which the state exempts, keeps the old rows when it answers them at 0%,
	 * yet the coat's answer deletes them at the end of the lookup. The 0% rows are added
	 * all the same, so an order taxed from the table (a failed lookup, a REST or POS order)
	 * pays 8%, not 9.5%. The same for the shirt alone with shipping the state taxes. One
	 * TaxJar request. The merchant's rates stay as they were, and another New York address
	 * (10001) still pays them: 1.5%. A fix that deleted or zeroed them would also give 8%.
	 *
	 * @dataProvider data_shirt_with_a_line_the_state_taxes
	 *
	 * @param string[] $cart     Products in the cart, by name.
	 * @param bool     $shipping Whether shipping is answered and taxed, as for the coat.
	 */
	public function test_merchant_state_wide_rates_stay_outranked_where_a_cart_deletes_old_rows( array $cart, $shipping ) {
		$ids      = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'county_tax_rate'      => 4.0,
				'city_tax_rate'        => 4.0,
				'state_sales_tax_rate' => 4.0,
			)
		);
		$merchant = array(
			$this->add_state_wide_rate( 'New York extra', 1, 0.5 ) => 0.5,
			$this->add_state_wide_rate( 'New York local', 3, 1.0 ) => 1.0,
		);
		$this->assertEqualsWithDelta( 12.0, $this->table_rate(), 0.0001 );

		$answers        = array(
			'coat'  => self::coat_as_answered(),
			'shirt' => self::shirt_as_answered(),
		);
		$this->requests = 0;

		$this->look_up(
			$this->albany_integration( $this->answer_by_product( $answers ), $shipping ? self::coat_as_answered() : null ),
			$cart,
			$shipping ? 10 : 0
		);

		$names = array();
		foreach ( $ids as $id ) {
			$row = WC_Tax::_get_tax_rate( $id );
			if ( $row ) {
				$names[] = $row['tax_rate_name'];
			}
		}
		$this->assertEqualsCanonicalizing( array( 'ALBANY ALBANY : County Tax', 'ALBANY ALBANY : State Sales Tax' ), $names, 'The 0% Special and City rows saved before the update were not deleted, or the others were.' );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001, 'The merchant\'s state-wide rates are charged on top of the address\'s rates.' );
		foreach ( $merchant as $id => $rate ) {
			$row = WC_Tax::_get_tax_rate( $id );
			$this->assertEqualsWithDelta( $rate, (float) ( $row['tax_rate'] ?? -1 ), 0.0001, 'A merchant\'s state-wide rate was changed or deleted.' );
		}
		$this->assertEqualsWithDelta( 1.5, $this->table_rate( '10001' ), 0.0001, 'Another New York address lost the merchant\'s state-wide rates.' );
		$this->assertSame( 1, $this->requests, 'TaxJar requests' );
	}

	/**
	 * Rows saved after the update follow the WOOTAX-416 rule from the start: the first
	 * lookup on an empty table records the update, and a later 0% answer leaves the row
	 * it saved as it is.
	 */
	public function test_rows_saved_after_the_update_keep_their_rate_for_a_zero_rate_answer() {
		$answers = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );
		$after_coat = $this->rows_by_name();

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool' ) );

		$this->assertSame( $after_coat, $this->rows_by_name() );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * Lookups at two addresses each rewrite their old rows. The second adds its ids to the
	 * record and keeps the first's, so a later 0% answer at the first address leaves the
	 * rows the first lookup rewrote as they are: the tool's 0% County keeps Albany 12207
	 * at 8%.
	 */
	public function test_rows_rewritten_at_two_addresses_both_stay_done() {
		$rates   = array(
			'special_tax_rate'     => 0.0,
			'county_tax_rate'      => 4.0,
			'city_tax_rate'        => 4.0,
			'state_sales_tax_rate' => 4.0,
		);
		$ids     = $this->save_rows_as_3_7_7( $rates );
		$other   = $this->save_rows_as_3_7_7( $rates, '12208' );
		$answers = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );
		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ), 0, '12208' );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate( '12208' ), 0.0001 );

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool' ) );

		$this->assertNotEmpty( WC_Tax::_get_tax_rate( $ids['county_tax_rate'] ), 'The County row the coat rewrote at 12207 was deleted.' );
		$this->assertNotEmpty( WC_Tax::_get_tax_rate( $other['county_tax_rate'] ) );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * Two lookups running at the same time, in two requests: both read the record before
	 * either saves it. Each saves its ids on top of the record as it is when it saves, so
	 * the second does not overwrite the ids the first recorded, and the tool's 0% County
	 * at 12207 later leaves the County row the first lookup rewrote as it is.
	 */
	public function test_lookups_running_at_the_same_time_keep_each_others_done_rows() {
		$rates   = array(
			'special_tax_rate'     => 0.0,
			'county_tax_rate'      => 4.0,
			'city_tax_rate'        => 4.0,
			'state_sales_tax_rate' => 4.0,
		);
		$ids     = $this->save_rows_as_3_7_7( $rates );
		$other   = $this->save_rows_as_3_7_7( $rates, '12208' );
		$answers = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);

		$first  = $this->albany_integration( $this->answer_by_product( $answers ) );
		$second = $this->albany_integration( $this->answer_by_product( $answers ) );
		$this->read_old_rule_rows( $first );
		$this->read_old_rule_rows( $second );

		$this->look_up( $first, array( 'coat' ) );
		$this->look_up( $second, array( 'coat' ), 0, '12208' );

		$done = get_option( 'wc_connect_taxes_rows_saved_before_zero_rate_rule' )['done'];
		foreach ( array( $ids, $other ) as $rows ) {
			$this->assertContains( $rows['county_tax_rate'], $done );
			$this->assertContains( $rows['state_sales_tax_rate'], $done );
		}

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool' ) );

		$this->assertNotEmpty( WC_Tax::_get_tax_rate( $ids['county_tax_rate'] ), 'The County row the first lookup rewrote was deleted.' );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * A record that is not what the integration writes takes no row for an old one. The
	 * rows a lookup saved since the update keep their rate for a 0% answer, as they would
	 * with the record intact: the tool's 0% County leaves the County row at 4%.
	 */
	public function test_rows_saved_since_keep_their_rate_when_the_record_is_damaged() {
		$answers = array(
			'coat' => self::coat_as_answered(),
			'tool' => self::tool_as_answered(),
		);

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'coat' ) );
		$after_coat = $this->rows_by_name();

		update_option( 'wc_connect_taxes_rows_saved_before_zero_rate_rule', 'not a record', false );

		$this->look_up( $this->albany_integration( $this->answer_by_product( $answers ) ), array( 'tool' ) );

		$this->assertSame( $after_coat, $this->rows_by_name() );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * A VAT row saved before the update keeps its rate for a 0% answer. VAT rows are shared
	 * by the whole country, so an exempt order in one town would take VAT off every other.
	 */
	public function test_old_vat_row_keeps_its_rate_for_a_zero_rate_answer() {
		$id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'DE',
				'tax_rate_state'    => '',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => 19.0,
				'tax_rate_class'    => '',
			)
		);

		$this->store_zero_rate(
			array(
				'to_country' => 'DE',
				'to_state'   => '',
				'to_zip'     => '10115',
				'to_city'    => 'Berlin',
			),
			'VAT'
		);

		$this->assertNotEmpty( WC_Tax::_get_tax_rate( $id ), 'The VAT row was deleted.' );
	}

	/**
	 * A row saved before the update for exactly the address and priority, under another
	 * name than the one the lookup gives the tax (a merchant's own row, say), keeps its
	 * rate for a 0% answer: only rows with the tax's own name get the old rule.
	 */
	public function test_old_row_with_another_name_keeps_its_rate_for_a_zero_rate_answer() {
		$id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate_name'     => 'Albany city surcharge',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate'          => 1.0,
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $id, '12207' );
		WC_Tax::_update_tax_rate_cities( $id, 'ALBANY' );

		$this->store_zero_rate(
			array(
				'to_country' => 'US',
				'to_state'   => 'NY',
				'to_zip'     => '12207',
				'to_city'    => 'Albany',
			),
			'ALBANY ALBANY : City Tax'
		);

		$this->assertNotEmpty( WC_Tax::_get_tax_rate( $id ), 'The row of another name was deleted.' );
	}

	/**
	 * A table that holds one tax in two rows charges it twice. The lookup keeps the row
	 * at the tax's priority and removes the other.
	 */
	public function test_second_row_for_one_tax_is_removed() {
		$ids = $this->save_rows_as_3_7_7(
			array(
				'special_tax_rate'     => 0.0,
				'county_tax_rate'      => 4.0,
				'city_tax_rate'        => 0.0,
				'state_sales_tax_rate' => 4.0,
			)
		);

		$second = $this->save_rows_as_3_7_7( array( 'county_tax_rate' => 4.0 ) );
		WC_Tax::_update_tax_rate( $second['county_tax_rate'], array( 'tax_rate_priority' => 3 ) );
		WC_Tax::_delete_tax_rate( $ids['city_tax_rate'] );

		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ) ), array( 'coat' ) );

		$rows = $this->rows_by_name();
		$this->assertSame( $ids['county_tax_rate'], $rows['ALBANY ALBANY : County Tax']['id'] );
		$this->assertSame( 2, $rows['ALBANY ALBANY : County Tax']['priority'] );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * Shipping's answer can list the taxes in another order than the lines'. Shipping and
	 * Standard lines share the rows, so each tax keeps its own row for both.
	 */
	public function test_shipping_answer_in_another_order_keeps_each_tax_in_its_own_row() {
		$integration = $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ), self::coat_as_answered() );

		$taxes = $this->look_up( $integration, array( 'coat' ), 10 );

		$this->assertSame(
			array(
				'ALBANY ALBANY : County Tax'      => array( 2, 4.0 ),
				'ALBANY ALBANY : State Sales Tax' => array( 4, 4.0 ),
			),
			array_map(
				function ( $row ) {
					return array( $row['priority'], $row['rate'] );
				},
				$this->rows_by_name()
			)
		);
		$this->assertSame( $taxes['rate_ids'][ $this->line_id( 'coat' ) ], $taxes['rate_ids']['shipping'] );
	}

	/**
	 * Save rows limited to exactly Albany 12207, in the Standard class.
	 *
	 * @param array[] $rows Rows as name, priority and rate, then other columns to set, if any.
	 * @return int[] Row ids, in the order given.
	 */
	private function save_rows( array $rows ) {
		$ids = array();
		foreach ( $rows as $row ) {
			$id = (int) WC_Tax::_insert_tax_rate(
				array_merge(
					array(
						'tax_rate_country'  => 'US',
						'tax_rate_state'    => 'NY',
						'tax_rate_name'     => $row[0],
						'tax_rate_priority' => $row[1],
						'tax_rate_compound' => 0,
						'tax_rate_shipping' => 1,
						'tax_rate'          => $row[2],
						'tax_rate_class'    => '',
					),
					$row[3] ?? array()
				)
			);
			WC_Tax::_update_tax_rate_postcodes( $id, '12207' );
			WC_Tax::_update_tax_rate_cities( $id, 'ALBANY' );

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Record rows as 3.7.8 does those a lookup rewrote above 0%.
	 *
	 * @param int[] $ids  Every row saved before the update.
	 * @param int[] $done Rows rewritten since, by index in $ids.
	 */
	private function record_done( array $ids, array $done ) {
		if ( empty( $done ) ) {
			return;
		}

		update_option(
			'wc_connect_taxes_rows_saved_before_zero_rate_rule',
			array(
				'max_id' => max( $ids ),
				'done'   => array_values( array_intersect_key( $ids, array_flip( $done ) ) ),
			),
			false
		);
	}

	/**
	 * Look up the coat, answered in the usual order with City and Special at 0%.
	 */
	private function look_up_coat() {
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ) ), array( 'coat' ) );
	}

	/**
	 * Rows as older versions named them, for Albany's 8% (County 4%, State 4%).
	 *
	 * The second value lists the rows 3.7.8 rewrote above 0% and recorded as done, by index.
	 *
	 * @return array<string, array{0: array[], 1?: int[]}>
	 */
	public function data_rows_with_old_names() {
		$data = array(
			'2.8.9, all taxes in one row'          => array( array( array( 'US-NY-ALBANY-ALBANY Tax', 1, 8.0 ) ) ),
			'3.2.0, County listed first'           => array( array( array( 'County Tax', 1, 4.0 ), array( 'City Tax', 2, 0.0 ), array( 'Special Tax', 3, 0.0 ), array( 'State Sales Tax', 4, 4.0 ) ) ),
			'3.2.0, a Special tax that ended'      => array( array( array( 'City Tax', 1, 0.0 ), array( 'County Tax', 2, 4.0 ), array( 'Special Tax', 3, 1.0 ), array( 'State Sales Tax', 4, 4.0 ) ) ),
			'3.2.0 in Spanish, County first'       => array( array( array( 'County Impuesto', 1, 4.0 ), array( 'City Impuesto', 2, 0.0 ), array( 'Special Impuesto', 3, 0.0 ), array( 'State Sales Impuesto', 4, 4.0 ) ) ),
			'3.4.0, County listed first'           => array( array( array( 'ALBANY : County Tax', 1, 4.0 ), array( 'ALBANY ALBANY : City Tax', 2, 0.0 ), array( 'ALBANY ALBANY : Special Tax', 3, 0.0 ), array( 'State Sales Tax', 4, 4.0 ) ) ),
			'3.4.0, State listed first'            => array( array( array( 'State Sales Tax', 1, 4.0 ), array( 'ALBANY : County Tax', 2, 4.0 ), array( 'ALBANY ALBANY : City Tax', 3, 0.0 ), array( 'ALBANY ALBANY : Special Tax', 4, 0.0 ) ) ),
			'3.7.4, looked up by 3.7.8 since then' => array( array( array( 'ALBANY ALBANY : County Impuesto', 1, 4.0 ), array( 'ALBANY ALBANY : County Tax', 2, 4.0 ), array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 ) ) ),
			'2.8.9, looked up by 3.7.8 since then' => array( array( array( 'US-NY-ALBANY-ALBANY Tax', 1, 8.0 ), array( 'ALBANY ALBANY : County Tax', 2, 4.0 ), array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 ) ) ),
			'3.2.0, County first, looked up by 3.7.8 since then' => array( array( array( 'County Tax', 1, 4.0 ), array( 'ALBANY ALBANY : County Tax', 2, 4.0 ), array( 'Special Tax', 3, 0.0 ), array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 ) ), array( 1, 3 ) ),
			'3.2.0, a Special tax that ended, looked up by 3.7.8 since then' => array( array( array( 'City Tax', 1, 0.0 ), array( 'ALBANY ALBANY : County Tax', 2, 4.0 ), array( 'Special Tax', 3, 1.0 ), array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 ) ), array( 1, 3 ) ),
			'3.4.0, State first, looked up by 3.7.8 since then' => array( array( array( 'State Sales Tax', 1, 4.0 ), array( 'ALBANY ALBANY : County Tax', 2, 4.0 ), array( 'ALBANY ALBANY : City Tax', 3, 0.0 ), array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 ) ), array( 1, 3 ) ),
		);

		foreach ( array( 'Impuesto', 'Belasting', 'Daň', 'Порез', 'Impostos', 'مالیات', 'Moms', 'Налоги' ) as $word ) {
			$data[ "3.7.4 with \"$word\", County listed first" ] = array(
				array(
					array( "ALBANY ALBANY : County $word", 1, 4.0 ),
					array( "ALBANY ALBANY : City $word", 2, 0.0 ),
					array( "ALBANY ALBANY : Special $word", 3, 0.0 ),
					array( "ALBANY ALBANY : State Sales $word", 4, 4.0 ),
				),
			);
		}

		return $data;
	}

	/**
	 * WOOTAX-450: rows under the names older versions gave them end at the address's rate
	 * with the first lookup of a line the state taxes, as rows under today's names do.
	 *
	 * Taken for a merchant's own, a row answered at 0% stayed beside the rows the lookup
	 * added: the 2.8.9 row left the table at 16% for Albany's 8%.
	 *
	 * @dataProvider data_rows_with_old_names
	 *
	 * @param array[] $rows Rows an older version saved.
	 * @param int[]   $done Rows 3.7.8 rewrote since, by index.
	 */
	public function test_rows_with_old_names_end_at_the_address_rate( array $rows, array $done = array() ) {
		$this->record_done( $this->save_rows( $rows ), $done );

		for ( $lookup = 1; $lookup <= 2; $lookup++ ) {
			$this->look_up_coat();

			$this->assertSame(
				array(
					'ALBANY ALBANY : County Tax'      => array( 2, 4.0 ),
					'ALBANY ALBANY : State Sales Tax' => array( 4, 4.0 ),
				),
				array_map(
					function ( $row ) {
						return array( $row['priority'], $row['rate'] );
					},
					$this->rows_by_name()
				),
				"After lookup $lookup"
			);
			$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
		}
		$this->assertSame( 2, $this->requests, 'One request per lookup.' );
	}

	/**
	 * A 0% row an admin's Recalculate saved in another language is known as one: a lookup
	 * removes it where no state-wide rate needs it. A tax written into it is marked for
	 * shipping as TaxJar answered, not left off shipping as the 0% row was.
	 */
	public function test_zero_rate_row_saved_in_another_language_is_known() {
		$label = 'ALBANY ALBANY : Tipo manual anulado (impuestos automatizados)';
		$ids   = $this->save_rows(
			array(
				array( $label, 4, 0.0, array( 'tax_rate_shipping' => 0 ) ),
				array( $label, 5, 0.0, array( 'tax_rate_shipping' => 0 ) ),
				array( 'ALBANY ALBANY : exento', 6, 0.0 ),
			)
		);

		$coat = self::coat_in_the_usual_order();
		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => $coat ) ), $coat ), array( 'coat' ), 10 );

		$state = WC_Tax::_get_tax_rate( $ids[0] );
		$this->assertSame( 'ALBANY ALBANY : State Sales Tax', $state['tax_rate_name'] );
		$this->assertSame( 1, (int) $state['tax_rate_shipping'] );
		$this->assertNull( WC_Tax::_get_tax_rate( $ids[1] ) );
		$this->assertNotNull( WC_Tax::_get_tax_rate( $ids[2] ), 'A 0% row the merchant made stays.' );
	}

	/**
	 * A renamed row keeps its id, which old orders refer to, and its Shipping setting.
	 */
	public function test_row_with_an_old_name_keeps_its_id_and_shipping_setting() {
		$ids = $this->save_rows(
			array(
				array( 'ALBANY ALBANY : County Impuesto', 1, 4.0, array( 'tax_rate_shipping' => 0 ) ),
				array( 'ALBANY ALBANY : State Sales Impuesto', 4, 4.0 ),
			)
		);

		$this->look_up_coat();

		$rows = $this->rows_by_name();
		$this->assertSame( $ids[0], $rows['ALBANY ALBANY : County Tax']['id'] );
		$this->assertSame( $ids[1], $rows['ALBANY ALBANY : State Sales Tax']['id'] );
		$this->assertSame( 0, (int) WC_Tax::_get_tax_rate( $ids[0] )['tax_rate_shipping'] );
	}

	/**
	 * The one row 2.8.9 saved goes only with rates to replace it. An order the state
	 * exempts (the shirt) leaves it, and the next taxed one replaces it.
	 */
	public function test_row_with_all_taxes_stays_until_a_line_the_state_taxes() {
		$ids    = $this->save_rows( array( array( 'US-NY-ALBANY-ALBANY Tax', 1, 8.0 ) ) );
		$before = WC_Tax::_get_tax_rate( $ids[0] );

		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'shirt' => self::shirt_as_answered() ) ) ), array( 'shirt' ) );
		$this->assertSame( $before, WC_Tax::_get_tax_rate( $ids[0] ) );

		$this->look_up_coat();
		$this->assertNull( WC_Tax::_get_tax_rate( $ids[0] ) );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * Rows a merchant made by hand that look like an older version's.
	 *
	 * @return array<string, array>
	 */
	public function data_rows_made_by_hand() {
		$combined = 'US-NY-ALBANY-ALBANY Tax';
		$spanish  = 'ALBANY ALBANY : Special Impuesto';

		return array(
			'a similar name'                           => array( array( 'ALBANY ALBANY : City Surtax', 1, 1.0 ) ),
			'City Tax on its own'                      => array( array( 'City Tax', 1, 1.0 ) ),
			'Special Tax on its own'                   => array( array( 'Special Tax', 3, 1.0 ) ),
			'the state only'                           => array( array( 'US-NY Tax', 1, 1.0 ) ),
			'old name, compound'                       => array( array( $spanish, 3, 1.0, array( 'tax_rate_compound' => 1 ) ) ),
			'old name, its own priority'               => array( array( $spanish, 5, 1.0 ) ),
			'one row for all taxes, compound'          => array( array( $combined, 1, 1.0, array( 'tax_rate_compound' => 1 ) ) ),
			'one row for all taxes, its own priority'  => array( array( $combined, 3, 1.0 ) ),
			'one row for all taxes, another tax class' => array( array( $combined, 1, 1.0, array( 'tax_rate_class' => 'reduced-rate' ) ) ),
			'one row for all taxes, another ZIP'       => array( array( $combined, 1, 1.0 ), '12208' ),
			'one row for all taxes, a ZIP range'       => array( array( $combined, 1, 1.0 ), '12207;12208' ),
			'one row for all taxes, the whole city'    => array( array( $combined, 1, 1.0 ), '' ),
			'City Tax for the whole city'              => array( array( 'City Tax', 1, 1.0 ), '' ),
		);
	}

	/**
	 * A row a merchant made by hand stays exactly as it is.
	 *
	 * @dataProvider data_rows_made_by_hand
	 *
	 * @param array  $row       Name, priority, rate and other columns.
	 * @param string $postcodes Postcodes the row is limited to, separated by semicolons.
	 */
	public function test_rows_made_by_hand_stay_as_they_are( array $row, $postcodes = '12207' ) {
		$id = $this->save_rows( array( $row ) )[0];
		WC_Tax::_update_tax_rate_postcodes( $id, $postcodes );
		$before = WC_Tax::_get_tax_rate( $id );

		$this->look_up_coat();

		$this->assertSame( $before, WC_Tax::_get_tax_rate( $id ) );
	}

	/**
	 * Names with no place in them count only for the four rows a version saved together.
	 * With a row of the merchant's own among them, nothing tells which one that is.
	 */
	public function test_names_without_a_place_are_left_when_the_merchant_added_a_row() {
		$ids = $this->save_rows(
			array(
				array( 'City Tax', 1, 0.0 ),
				array( 'County Tax', 2, 4.0 ),
				array( 'Special Tax', 3, 0.0 ),
				array( 'State Sales Tax', 4, 4.0 ),
				array( 'Special Tax', 3, 1.0 ),
			)
		);

		$this->look_up_coat();

		$this->assertSame( 'Special Tax', WC_Tax::_get_tax_rate( $ids[4] )['tax_rate_name'] );
		$this->assertSame( 1.0, (float) WC_Tax::_get_tax_rate( $ids[4] )['tax_rate'] );
	}

	/**
	 * After 3.7.8 removed a 0% row, a merchant's own row can stand at its priority beside
	 * the rows 3.7.8 rewrote. It was not saved in one lookup with them, so it stays.
	 *
	 * @dataProvider data_own_row_beside_rewritten_rows
	 *
	 * @param array[] $rows Rows, in the order they were saved.
	 * @param int[]   $done Rows 3.7.8 rewrote, by index.
	 * @param int[]   $own  The merchant's rows, by index.
	 */
	public function test_own_row_beside_rows_a_lookup_rewrote_stays( array $rows, array $done, array $own ) {
		$ids = $this->save_rows( $rows );
		$this->record_done( $ids, $done );
		$before = array();
		foreach ( $own as $index ) {
			$before[ $index ] = WC_Tax::_get_tax_rate( $ids[ $index ] );
		}

		$this->look_up_coat();

		foreach ( $before as $index => $row ) {
			$this->assertSame( $row, WC_Tax::_get_tax_rate( $ids[ $index ] ) );
		}
	}

	/**
	 * A merchant's own rows beside the rows 3.7.8 rewrote.
	 *
	 * @return array<string, array{0: array[], 1: int[], 2: int[]}>
	 */
	public function data_own_row_beside_rewritten_rows() {
		$city    = array( 'ALBANY ALBANY : City Tax', 1, 1.0 );
		$county  = array( 'ALBANY ALBANY : County Tax', 2, 4.0 );
		$state   = array( 'ALBANY ALBANY : State Sales Tax', 4, 4.0 );
		$special = array( 'Special Tax', 3, 1.0 );

		return array(
			'Special Tax, saved after them'     => array( array( $city, $county, $state, $special ), array( 0, 1, 2 ), array( 3 ) ),
			'Special Tax, saved before them'    => array( array( $special, $city, $county, $state ), array( 1, 2, 3 ), array( 0 ) ),
			'City and Special Tax, saved after' => array( array( $county, $state, array( 'City Tax', 1, 1.0 ), $special ), array( 0, 1 ), array( 2, 3 ) ),
		);
	}

	/**
	 * Without a county in the answer, 3.3.0 to 3.5.0 named the County row "County Tax".
	 */
	public function test_rows_saved_without_a_county_end_at_the_address_rate() {
		$this->save_rows( array( array( 'County Tax', 1, 4.0 ), array( 'ALBANY : City Tax', 2, 0.0 ), array( 'ALBANY : Special Tax', 3, 0.0 ), array( 'State Sales Tax', 4, 4.0 ) ) );

		$this->look_up( $this->albany_integration( $this->answer_by_product( array( 'coat' => self::coat_in_the_usual_order() ) ), null, '' ), array( 'coat' ) );

		$this->assertSame( array( 'ALBANY : County Tax', 'ALBANY : State Sales Tax' ), array_keys( $this->rows_by_name() ) );
		$this->assertEqualsWithDelta( 8.0, $this->table_rate(), 0.0001 );
	}

	/**
	 * A row saved after the update is no older version's, whatever its name.
	 */
	public function test_row_added_since_the_update_keeps_its_name() {
		$this->look_up_coat();
		$id = $this->save_rows( array( array( 'US-NY-ALBANY-ALBANY Tax', 1, 1.0 ) ) )[0];

		$this->look_up_coat();

		$this->assertSame( 'US-NY-ALBANY-ALBANY Tax', WC_Tax::_get_tax_rate( $id )['tax_rate_name'] );
	}

	/**
	 * Rows outside the US are left alone: their names have no place in them.
	 */
	public function test_canadian_rows_keep_their_names() {
		$ids = $this->save_rows(
			array(
				array(
					'ON Tax',
					1,
					13.0,
					array(
						'tax_rate_country' => 'CA',
						'tax_rate_state'   => 'ON',
					),
				),
				array(
					'PST',
					2,
					8.0,
					array(
						'tax_rate_country' => 'CA',
						'tax_rate_state'   => 'ON',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			WC_Tax::_update_tax_rate_postcodes( $id, 'M5V3L9' );
			WC_Tax::_update_tax_rate_cities( $id, 'TORONTO' );
		}
		$before = array_map( array( 'WC_Tax', '_get_tax_rate' ), $ids );

		$method = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'seat_rows_by_tax' );
		$method->setAccessible( true );
		$method->invoke(
			$this->albany_integration( '__return_empty_array' ),
			array(
				'to_country' => 'CA',
				'to_state'   => 'ON',
				'to_zip'     => 'M5V 3L9',
				'to_city'    => 'Toronto',
			),
			'',
			array(
				'gst_tax_rate' => 0.05,
				'pst_tax_rate' => 0.08,
			),
			'CA',
			array(
				'county' => null,
				'city'   => 'TORONTO',
			)
		);

		$this->assertSame( $before, array_map( array( 'WC_Tax', '_get_tax_rate' ), $ids ) );
	}
}
