<?php
/**
 * Tests for Automattic\WCServices\Tax\DamagedRatesNotice.
 *
 * Until 3.7.1 (WOOTAX-342), a tax lookup could rename a merchant's rate that covers a whole
 * state after one town and set it to that town's rate, often 0%. Such a row still decides
 * the tax of every order from that state when the lookup fails. The notice lists those rows on the Tax
 * settings screen and tells the merchant to contact support. It changes nothing.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\Tax\DamagedRatesNotice;

/**
 * Class WP_Test_WCServices_Tax_Damaged_Rates_Notice
 */
class WP_Test_WCServices_Tax_Damaged_Rates_Notice extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var DamagedRatesNotice
	 */
	private $sut;

	/**
	 * Queries that read the rate locations, recorded by count_location_queries().
	 *
	 * @var string[]
	 */
	private $location_queries = array();

	/**
	 * Load the integration, which hooks the notice.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-tracks.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-custom-surcharge.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-functions.php';
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		$this->reset_rate_table();
		delete_option( DamagedRatesNotice::OPTION_NAME );

		$this->sut = new DamagedRatesNotice();
		$this->sut->init();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->open_tax_settings();
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		// WP_UnitTestCase restores the hooks.
		$this->reset_rate_table();
		delete_option( DamagedRatesNotice::OPTION_NAME );
		delete_option( WC_Connect_TaxJar_Integration::OPTION_NAME );

		unset( $_GET['tab'], $_GET['_wpnonce'], $_GET['action'], $_GET['shown'] );
		wp_set_current_user( 0 );
		set_current_screen( 'front' );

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
	 * Show WooCommerce > Settings > Tax.
	 */
	private function open_tax_settings() {
		set_current_screen( 'woocommerce_page_wc-settings' );
		$_GET['tab'] = 'tax';
	}

	/**
	 * Save a rate row.
	 *
	 * @param array $fields Row fields to set, over a state-wide 0% Michigan row at priority 1.
	 * @return int The row's id.
	 */
	private function add_rate( array $fields = array() ) {
		return (int) WC_Tax::_insert_tax_rate(
			array_merge(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'MI',
					'tax_rate'          => '0.0000',
					'tax_rate_name'     => 'WAYNE DETROIT : City Tax',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 0,
					'tax_rate_class'    => '',
				),
				$fields
			)
		);
	}

	/**
	 * The ids of the rows the check flags, without its stored result.
	 *
	 * @return int[]
	 */
	private function flagged_ids() {
		delete_option( DamagedRatesNotice::OPTION_NAME );

		return array_map(
			function ( $row ) {
				return $row['id'];
			},
			$this->sut->get_damaged_rows()
		);
	}

	/**
	 * Render the notice and return its HTML.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		$this->sut->render();
		return ob_get_clean();
	}

	/**
	 * Record each query that reads the rate locations, as the check does.
	 */
	private function count_location_queries() {
		$this->location_queries = array();
		add_filter(
			'query',
			function ( $query ) {
				if ( false !== strpos( $query, 'woocommerce_tax_rate_locations' ) ) {
					$this->location_queries[] = $query;
				}
				return $query;
			}
		);
	}

	/* ──── What the check flags ──── */

	/**
	 * Names a lookup gave its rows: the current ones, with the county and city on every
	 * tax, and the ones from before WOOTAX-274, with the county alone on County Tax.
	 *
	 * @return array
	 */
	public function provide_lookup_names() {
		return array(
			'city tax'                => array( 'WAYNE DETROIT : City Tax', 1 ),
			'county tax'              => array( 'WAYNE DETROIT : County Tax', 2 ),
			'special tax'             => array( 'WAYNE DETROIT : Special Tax', 3 ),
			'state sales tax'         => array( 'WAYNE DETROIT : State Sales Tax', 4 ),
			'county tax, before 274'  => array( 'WAYNE : County Tax', 2 ),
			'city tax, two-word city' => array( 'MARQUETTE ISHPEMING TOWNSHIP : City Tax', 1 ),
		);
	}

	/**
	 * @testdox A 0% row named like a lookup's, with no ZIP code or city, at a lookup's priority, is flagged.
	 *
	 * @dataProvider provide_lookup_names
	 *
	 * @param string $name     Row name.
	 * @param int    $priority Row priority.
	 */
	public function test_flags_a_state_wide_zero_row_named_like_a_lookup( $name, $priority ) {
		$id = $this->add_rate(
			array(
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
			)
		);

		$this->assertSame( array( $id ), $this->flagged_ids() );
	}

	/**
	 * @testdox The flagged row is described by its id, name, state, tax class and priority.
	 */
	public function test_describes_the_flagged_row() {
		$id = $this->add_rate( array( 'tax_rate_class' => 'reduced-rate' ) );

		delete_option( DamagedRatesNotice::OPTION_NAME );
		$rows = $this->sut->get_damaged_rows();

		$this->assertSame(
			array(
				array(
					'id'       => $id,
					'name'     => 'WAYNE DETROIT : City Tax',
					'country'  => 'US',
					'state'    => 'MI',
					'class'    => 'reduced-rate',
					'priority' => 1,
				),
			),
			$rows
		);
	}

	/**
	 * @testdox A row for every US state, with no state set, is flagged too.
	 */
	public function test_flags_a_row_with_no_state() {
		$id = $this->add_rate( array( 'tax_rate_state' => '' ) );

		$this->assertSame( array( $id ), $this->flagged_ids() );
	}

	/**
	 * @testdox A merchant's own 0% row for a whole state is not flagged.
	 */
	public function test_does_not_flag_a_merchants_own_zero_row() {
		$this->add_rate( array( 'tax_rate_name' => 'MI Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'Exempt : resale' ) );
		$this->add_rate( array( 'tax_rate_name' => '' ) );

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * @testdox A row named like a lookup's that is limited to a ZIP code or a city is not flagged.
	 */
	public function test_does_not_flag_a_row_limited_to_a_place() {
		$by_zip = $this->add_rate();
		WC_Tax::_update_tax_rate_postcodes( $by_zip, '48226' );

		$by_city = $this->add_rate();
		WC_Tax::_update_tax_rate_cities( $by_city, 'DETROIT' );

		$by_both = $this->add_rate();
		WC_Tax::_update_tax_rate_postcodes( $by_both, '48226' );
		WC_Tax::_update_tax_rate_cities( $by_both, 'DETROIT' );

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * @testdox A row named like a lookup's for a whole state is flagged at any rate: 3.7.0 also left the town's City rate on it.
	 */
	public function test_flags_a_row_above_zero() {
		// Cezary's review: one 3.7.0 checkout to Denver turned a Colorado "CO Tax" 2.9% row into this.
		$denver = $this->add_rate(
			array(
				'tax_rate_state' => 'CO',
				'tax_rate'       => '4.8100',
				'tax_rate_name'  => 'DENVER DENVER : City Tax',
			)
		);
		$tiny   = $this->add_rate( array( 'tax_rate' => '0.0001' ) );

		$this->assertSame( array( $denver, $tiny ), $this->flagged_ids() );
	}

	/**
	 * @testdox A row named like a lookup's at a priority no lookup writes is not flagged.
	 */
	public function test_does_not_flag_a_row_at_another_priority() {
		$this->add_rate( array( 'tax_rate_priority' => 5 ) );
		$this->add_rate( array( 'tax_rate_priority' => 0 ) );

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * Names lookups gave a row before 3.3.0, and still give one where TaxJar returns no
	 * county or city: the tax alone.
	 *
	 * @return array
	 */
	public function provide_plain_lookup_names() {
		return array(
			'city tax'    => array( 'City Tax', 1 ),
			'county tax'  => array( 'County Tax', 2 ),
			'special tax' => array( 'Special Tax', 3 ),
		);
	}

	/**
	 * @testdox A 0% row named only after a local tax, with no ZIP code or city, at a lookup's priority, is flagged: lookups named rows that way before 3.3.0.
	 *
	 * @dataProvider provide_plain_lookup_names
	 *
	 * @param string $name     Row name.
	 * @param int    $priority Row priority.
	 */
	public function test_flags_a_state_wide_zero_row_named_only_after_a_local_tax( $name, $priority ) {
		$id = $this->add_rate(
			array(
				'tax_rate_name'     => $name,
				'tax_rate_priority' => $priority,
			)
		);

		$this->assertSame( array( $id ), $this->flagged_ids() );
	}

	/**
	 * @testdox A row named only after a local tax is not flagged above 0%, nor in the Zero rate class: a merchant could have named their own rate that way.
	 */
	public function test_does_not_flag_a_row_named_only_after_a_local_tax_above_zero() {
		$this->add_rate(
			array(
				'tax_rate_name' => 'City Tax',
				'tax_rate'      => '2.0000',
			)
		);
		$this->add_rate(
			array(
				'tax_rate_name'  => 'City Tax',
				'tax_rate_class' => 'zero-rate',
			)
		);

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * @testdox Names without the county and city, or not a lookup's tax, are not flagged.
	 */
	public function test_does_not_flag_other_names() {
		$this->add_rate( array( 'tax_rate_name' => 'State Sales Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'Sales Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'MI City Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => ' : City Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : Sales Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : Manual Rate Nullified (Automated Taxes)' ) );
		$this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : No Other Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : City Surtax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'County Exempt' ) );
		$this->add_rate( array( 'tax_rate_name' => 'City Exempt' ) );
		$this->add_rate( array( 'tax_rate_name' => 'County Surtax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'City Surtax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'US Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'US-MI Sales Tax' ) );
		$this->add_rate( array( 'tax_rate_name' => 'US-MI-WAYNE-DETROIT Surtax' ) );
		// A combined name with the state alone: lookups wrote it only when TaxJar returned no county or city.
		$this->add_rate(
			array(
				'tax_rate_name' => 'US-MI Tax',
				'tax_rate'      => '6.0000',
			)
		);
		// Cezary's review: merchant rows named like that were flagged.
		$this->add_rate(
			array(
				'tax_rate_name'  => 'US-NY Tax',
				'tax_rate_state' => 'NY',
				'tax_rate'       => '4.0000',
			)
		);
		$this->add_rate(
			array(
				'tax_rate_name'  => 'US-CA Tax',
				'tax_rate_state' => 'CA',
				'tax_rate'       => '7.2500',
			)
		);

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * @testdox A name that ends with "Tax" in the site's language is flagged too: lookups name rows in it.
	 */
	public function test_flags_a_name_with_the_translated_tax_word() {
		add_filter(
			'gettext_woocommerce-services',
			function ( $translation, $text ) {
				return 'Tax' === $text ? 'Steuer' : $translation;
			},
			10,
			2
		);

		$itemized = $this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : City Steuer' ) );
		$plain    = $this->add_rate( array( 'tax_rate_name' => 'County Steuer' ) );
		$english  = $this->add_rate( array( 'tax_rate_name' => 'WAYNE DETROIT : County Tax' ) );

		$this->assertSame( array( $itemized, $plain, $english ), $this->flagged_ids() );
	}

	/**
	 * Names lookups gave a row before 3.2.0 with one combined rate: country, state, county
	 * and city joined by "-", then " Tax" (2.8.9, and 3.1.1 "As a single total").
	 *
	 * @return array
	 */
	public function provide_combined_lookup_names() {
		return array(
			'county and city' => array( 'US-CO-DENVER-DENVER Tax', 'CO', '8.8100' ),
			'two-word city'   => array( 'US-MI-MARQUETTE-ISHPEMING TOWNSHIP Tax', 'MI', '6.0000' ),
			'county only'     => array( 'US-MI-WAYNE Tax', 'MI', '0.0000' ),
		);
	}

	/**
	 * @testdox A row with a combined name as lookups wrote it before 3.2.0, with no ZIP code or city, is flagged at any rate.
	 *
	 * @dataProvider provide_combined_lookup_names
	 *
	 * @param string $name  Row name.
	 * @param string $state Row state.
	 * @param string $rate  Row rate.
	 */
	public function test_flags_a_state_wide_row_with_a_combined_lookup_name( $name, $state, $rate ) {
		// Cezary's review: 2.8.9 renamed a Colorado "CO Tax" 2.9% row to "US-CO-DENVER-DENVER Tax" at 8.81%.
		$id = $this->add_rate(
			array(
				'tax_rate_name'  => $name,
				'tax_rate_state' => $state,
				'tax_rate'       => $rate,
			)
		);

		$scoped = $this->add_rate(
			array(
				'tax_rate_name'  => $name,
				'tax_rate_state' => $state,
				'tax_rate'       => $rate,
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $scoped, '80202' );

		$this->assertSame( array( $id ), $this->flagged_ids() );
	}

	/**
	 * @testdox A row for another country is not flagged: lookups name only US rows after a county and city.
	 */
	public function test_does_not_flag_a_row_for_another_country() {
		$this->add_rate(
			array(
				'tax_rate_country' => 'CA',
				'tax_rate_state'   => 'ON',
			)
		);

		$this->assertSame( array(), $this->flagged_ids() );
	}

	/**
	 * @testdox A 0% row in the Zero rate class is not flagged: lookups send that class as exempt, so the row's rate is unchanged.
	 */
	public function test_does_not_flag_a_zero_rate_class_row() {
		$this->add_rate( array( 'tax_rate_class' => 'zero-rate' ) );
		$reduced = $this->add_rate( array( 'tax_rate_class' => 'reduced-rate' ) );
		$above   = $this->add_rate(
			array(
				'tax_rate_class' => 'zero-rate',
				'tax_rate'       => '6.0000',
			)
		);

		$this->assertSame( array( $reduced, $above ), $this->flagged_ids() );
	}

	/**
	 * @testdox Only the damaged rows are flagged, oldest first, among a lookup's scoped rows and the merchant's own.
	 */
	public function test_flags_only_the_damaged_rows_in_a_mixed_table() {
		$first = $this->add_rate();

		$scoped = $this->add_rate(
			array(
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'MARQUETTE ISHPEMING : State Sales Tax',
				'tax_rate_priority' => 4,
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $scoped, '49849' );
		WC_Tax::_update_tax_rate_cities( $scoped, 'ISHPEMING' );

		$this->add_rate(
			array(
				'tax_rate'          => '6.0000',
				'tax_rate_name'     => 'MI Tax',
				'tax_rate_priority' => 1,
			)
		);

		$second = $this->add_rate(
			array(
				'tax_rate_state'    => 'OH',
				'tax_rate_name'     => 'FRANKLIN COLUMBUS : Special Tax',
				'tax_rate_priority' => 3,
			)
		);

		$this->assertSame( array( $first, $second ), $this->flagged_ids() );
	}

	/* ──── When the check runs ──── */

	/**
	 * @testdox The result is stored: later page loads don't read the rate table again.
	 */
	public function test_result_is_stored_across_page_loads() {
		$id = $this->add_rate();
		$this->count_location_queries();

		$this->assertCount( 1, $this->sut->get_damaged_rows() );
		wp_cache_flush();
		$this->assertCount( 1, $this->sut->get_damaged_rows() );
		wp_cache_flush();
		$this->assertSame( $id, $this->sut->get_damaged_rows()[0]['id'] );

		$this->assertCount( 1, $this->location_queries );
	}

	/**
	 * @testdox An empty result is stored too.
	 */
	public function test_empty_result_is_stored() {
		$this->count_location_queries();

		$this->assertSame( array(), $this->sut->get_damaged_rows() );
		wp_cache_flush();
		$this->assertSame( array(), $this->sut->get_damaged_rows() );

		$this->assertCount( 1, $this->location_queries );
	}

	/**
	 * @testdox Adding, changing or deleting a rate row checks again.
	 */
	public function test_rate_changes_check_again() {
		$this->assertSame( array(), $this->sut->get_damaged_rows() );

		$id = $this->add_rate();
		$this->assertSame( array( $id ), wp_list_pluck( $this->sut->get_damaged_rows(), 'id' ) );

		WC_Tax::_update_tax_rate( $id, array( 'tax_rate_name' => 'MI Tax' ) );
		$this->assertSame( array(), $this->sut->get_damaged_rows() );

		WC_Tax::_update_tax_rate( $id, array( 'tax_rate_name' => 'WAYNE DETROIT : City Tax' ) );
		$this->assertSame( array( $id ), wp_list_pluck( $this->sut->get_damaged_rows(), 'id' ) );

		WC_Tax::_delete_tax_rate( $id );
		$this->assertSame( array(), $this->sut->get_damaged_rows() );
	}

	/**
	 * @testdox Saving the rate table on the Tax settings screen checks again, also when only a ZIP code or city changed.
	 */
	public function test_saving_the_rate_table_checks_again() {
		$id = $this->add_rate();
		$this->assertCount( 1, $this->sut->get_damaged_rows() );

		// Hooked before WooCommerce's handler, which ends the request.
		$this->assertSame( 1, has_action( 'wp_ajax_woocommerce_tax_rates_save_changes', array( $this->sut, 'forget' ) ) );
		remove_all_actions( 'wp_ajax_woocommerce_tax_rates_save_changes' );
		add_action( 'wp_ajax_woocommerce_tax_rates_save_changes', array( $this->sut, 'forget' ), 1 );

		// WooCommerce writes a location change without a tax rate hook.
		WC_Tax::_update_tax_rate_postcodes( $id, '48226' );
		do_action( 'wp_ajax_woocommerce_tax_rates_save_changes' );

		$this->assertSame( array(), $this->sut->get_damaged_rows() );
	}

	/**
	 * @testdox A REST API edit that changes only the ZIP codes or cities checks again.
	 */
	public function test_rest_edit_of_locations_checks_again() {
		$id = $this->add_rate();
		$this->assertCount( 1, $this->sut->get_damaged_rows() );

		// WooCommerce skips _update_tax_rate(), and its hook, when no rate field changed.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/taxes/' . $id );
		$request->set_body_params( array( 'postcodes' => array( '48226' ) ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( array(), $this->sut->get_damaged_rows() );
	}

	/**
	 * @testdox Deleting a tax class on the Tax settings screen checks again: WooCommerce deletes its rates with no tax rate hook.
	 */
	public function test_deleting_a_tax_class_in_tax_options_checks_again() {
		$class = WC_Tax::create_tax_class( 'Damaged Notice Test' );
		$this->add_rate( array( 'tax_rate_class' => $class['slug'] ) );
		$this->assertCount( 1, $this->sut->get_damaged_rows() );

		// What WooCommerce's Tax options save does for a class removed from the list.
		WC_Tax::delete_tax_class_by( 'slug', $class['slug'] );
		do_action( 'woocommerce_update_options_tax' );

		$this->assertSame( array(), $this->sut->get_damaged_rows() );
	}

	/**
	 * @testdox Deleting a tax class through the REST API checks again.
	 */
	public function test_rest_delete_of_a_tax_class_checks_again() {
		$class = WC_Tax::create_tax_class( 'Damaged Notice Test' );
		$this->add_rate( array( 'tax_rate_class' => $class['slug'] ) );
		$this->assertCount( 1, $this->sut->get_damaged_rows() );

		$request = new WP_REST_Request( 'DELETE', '/wc/v3/taxes/classes/' . $class['slug'] );
		$request->set_param( 'force', true );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( array(), $this->sut->get_damaged_rows() );
	}

	/**
	 * @testdox Turning automated taxes on empties the rate table with no rate hook: the stored result and dismissed rows are dropped.
	 */
	public function test_emptying_the_rate_table_drops_the_stored_result() {
		$this->add_rate();
		$this->assertNotSame( '', $this->render() );
		$this->sut->dismiss();

		// TRUNCATE commits the test's transaction. DELETE empties the table the same way,
		// and fires no WooCommerce hook either.
		add_filter(
			'query',
			function ( $query ) {
				return preg_replace( '/^TRUNCATE /', 'DELETE FROM ', $query );
			}
		);
		$backups = $this->backup_files();
		$this->new_integration()->backup_existing_tax_rates();
		foreach ( array_diff( $this->backup_files(), $backups ) as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $this->sut->get_damaged_rows(), 'No deleted row is listed.' );
		$this->assertSame( '', $this->render() );

		// TRUNCATE starts the IDs again from 1, so a dismissed ID can name a new row.
		$stored = get_option( DamagedRatesNotice::OPTION_NAME );
		$this->assertSame( array(), $stored['dismissed'] );
	}

	/**
	 * @testdox When the rate table could not be emptied, the dismissed rows are kept: the rows and their IDs are unchanged.
	 */
	public function test_failed_emptying_keeps_the_dismissed_rows() {
		global $wpdb;

		$this->add_rate();
		$this->assertNotSame( '', $this->render() );
		$this->sut->dismiss();

		// The rate table's TRUNCATE fails, as it does without the DROP privilege. The locations'
		// runs as DELETE: TRUNCATE commits the test's transaction.
		$rates_table = $wpdb->prefix . 'woocommerce_tax_rates';
		add_filter(
			'query',
			function ( $query ) use ( $rates_table, $wpdb ) {
				if ( 'TRUNCATE ' . $rates_table === $query ) {
					return "SELECT * FROM {$wpdb->prefix}wcs_no_such_table";
				}
				return preg_replace( '/^TRUNCATE /', 'DELETE FROM ', $query );
			}
		);
		$suppress = $wpdb->suppress_errors( true );
		$backups  = $this->backup_files();
		$this->new_integration()->backup_existing_tax_rates();
		foreach ( array_diff( $this->backup_files(), $backups ) as $file ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ), 'Precondition: the rate row must stay.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '', $this->render(), 'The dismissed row stays dismissed.' );
	}

	/**
	 * The tax rate backup files on disk.
	 *
	 * @return string[]
	 */
	private function backup_files() {
		$upload_dir = wp_upload_dir();
		$files      = array_merge(
			glob( $upload_dir['basedir'] . '/woocommerce_uploads/taxes/taxjar-wc_tax_rates-*.csv' ),
			glob( $upload_dir['basedir'] . '/taxjar-wc_tax_rates-*.csv' )
		);

		return is_array( $files ) ? $files : array();
	}

	/**
	 * @testdox A result older than a day is checked again, for changes made without WooCommerce's functions.
	 */
	public function test_old_result_is_checked_again() {
		$this->assertSame( array(), $this->sut->get_damaged_rows() );

		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"{$wpdb->prefix}woocommerce_tax_rates",
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'MI',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'WAYNE DETROIT : City Tax',
				'tax_rate_priority' => 1,
				'tax_rate_class'    => '',
			)
		);
		$this->assertSame( array(), $this->sut->get_damaged_rows(), 'Within a day the stored result holds.' );

		$stored               = get_option( DamagedRatesNotice::OPTION_NAME );
		$stored['checked_at'] = time() - DAY_IN_SECONDS - 1;
		update_option( DamagedRatesNotice::OPTION_NAME, $stored, false );

		$this->assertSame( array( (int) $wpdb->insert_id ), wp_list_pluck( $this->sut->get_damaged_rows(), 'id' ) );
	}

	/**
	 * @testdox A broken stored result is read as no result, and the rows are checked.
	 */
	public function test_broken_stored_result_is_checked_again() {
		$id = $this->add_rate();
		update_option( DamagedRatesNotice::OPTION_NAME, 'broken', false );

		$this->assertSame( array( $id ), wp_list_pluck( $this->sut->get_damaged_rows(), 'id' ) );
	}

	/* ──── The notice ──── */

	/**
	 * @testdox The notice lists each damaged row by id and name, says what it does, and sends the merchant to support.
	 */
	public function test_notice_lists_the_rows_and_sends_to_support() {
		$id = $this->add_rate();

		$html = $this->render();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Rate ID ' . $id . ': WAYNE DETROIT : City Tax (MI, Standard rates)', wp_strip_all_tags( $html ) );
		$this->assertStringContainsString( 'Some of your tax rates may have been changed by an earlier tax lookup.', $html );
		$this->assertStringContainsString( 'Each of these covers a whole state but carries the name of a local tax, so it may hold one town&#039;s or county&#039;s rate instead of yours:', $html );
		$this->assertStringContainsString( 'When the sales tax service does not answer, these rates can charge orders from the places they cover the wrong tax, or no tax.', $html );
		$this->assertStringContainsString( 'Contact WooCommerce support before you delete or change them.', $html );
		$this->assertStringContainsString( 'https://woocommerce.com/my-account/contact-support/', $html );
	}

	/**
	 * @testdox The notice names the tax class and says when a row covers every state.
	 */
	public function test_notice_names_the_class_and_a_row_for_every_state() {
		WC_Tax::create_tax_class( 'Reduced rate' );
		$id = $this->add_rate(
			array(
				'tax_rate_state' => '',
				'tax_rate_class' => 'reduced-rate',
			)
		);

		$text = wp_strip_all_tags( $this->render() );

		$this->assertStringContainsString( 'Rate ID ' . $id . ': WAYNE DETROIT : City Tax (every US state, Reduced rate rates)', $text );
	}

	/**
	 * @testdox The notice escapes the row's name.
	 */
	public function test_notice_escapes_the_name() {
		$this->add_rate( array( 'tax_rate_name' => 'WAYNE <b>DETROIT</b> : City Tax' ) );

		$html = $this->render();

		$this->assertStringNotContainsString( '<b>DETROIT</b>', $html );
		$this->assertStringContainsString( '&lt;b&gt;DETROIT&lt;/b&gt;', $html );
	}

	/**
	 * @testdox The notice offers no fix: no button, nothing that changes the rates.
	 */
	public function test_notice_offers_no_fix() {
		$this->add_rate();

		$html = $this->render();

		$this->assertStringNotContainsString( 'button', $html );
		$this->assertSame( 1, substr_count( $html, 'admin-post.php' ), 'Only the dismiss link posts anything.' );
		$this->assertStringContainsString( 'action=' . DamagedRatesNotice::DISMISS_ACTION, $html );
	}

	/**
	 * @testdox The notice lists at most 10 rows and says how many more there are.
	 */
	public function test_notice_lists_at_most_ten_rows() {
		$ids = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$ids[] = $this->add_rate();
		}

		$text = wp_strip_all_tags( $this->render() );

		$this->assertStringContainsString( 'Rate ID ' . $ids[9] . ':', $text );
		$this->assertStringNotContainsString( 'Rate ID ' . $ids[10] . ':', $text );
		$this->assertStringContainsString( 'And 2 more.', $text );
	}

	/**
	 * @testdox The notice is shown only on the Tax settings screen, to users who can manage WooCommerce.
	 */
	public function test_notice_only_on_tax_settings_for_store_managers() {
		$this->add_rate();
		$this->assertNotSame( '', $this->render() );

		$_GET['tab'] = 'general';
		$this->assertSame( '', $this->render(), 'Other settings tabs.' );

		unset( $_GET['tab'] );
		$this->assertSame( '', $this->render(), 'Settings with no tab.' );

		$this->open_tax_settings();
		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->render(), 'Dashboard.' );

		set_current_screen( 'edit-shop_order' );
		$this->assertSame( '', $this->render(), 'Another WooCommerce screen.' );

		$this->open_tax_settings();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->render(), 'A user who cannot manage WooCommerce.' );
	}

	/**
	 * @testdox No damaged rows, no notice.
	 */
	public function test_no_notice_without_damaged_rows() {
		$this->add_rate( array( 'tax_rate_name' => 'MI Tax' ) );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox Dismissing hides the notice until a row that wasn't listed looks damaged.
	 */
	public function test_dismiss_hides_the_notice_until_another_row_is_flagged() {
		$this->add_rate();
		$this->assertNotSame( '', $this->render() );

		$this->sut->dismiss();
		$this->assertSame( '', $this->render() );

		wp_cache_flush();
		$this->assertSame( '', $this->render(), 'Still hidden on the next page load.' );

		$second = $this->add_rate( array( 'tax_rate_state' => 'OH' ) );
		$text   = wp_strip_all_tags( $this->render() );

		$this->assertStringContainsString( 'Rate ID ' . $second . ':', $text );
	}

	/**
	 * @testdox After dismissing more than 10 rows, a row flagged later is listed first.
	 */
	public function test_dismiss_lists_the_newly_flagged_row_first() {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->add_rate();
		}
		$this->sut->dismiss();
		$this->assertSame( '', $this->render() );

		$new  = $this->add_rate( array( 'tax_rate_state' => 'OH' ) );
		$text = wp_strip_all_tags( $this->render() );

		$this->assertStringContainsString( 'Rate ID ' . $new . ':', $text );
		$this->assertStringContainsString( 'And 3 more.', $text );
	}

	/**
	 * @testdox The dismiss link works only with its nonce, for a store manager, and goes back to the page.
	 */
	public function test_dismiss_link_needs_its_nonce_and_a_store_manager() {
		$this->add_rate();
		$this->use_dismiss_link( $this->render() );

		$_GET['_wpnonce'] = 'wrong';
		$this->handle_dismiss();
		$this->assertNotSame( '', $this->render(), 'A wrong nonce dismisses nothing.' );

		$editor = $this->factory->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$_GET['_wpnonce'] = wp_create_nonce( DamagedRatesNotice::DISMISS_ACTION );
		$this->handle_dismiss();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotSame( '', $this->render(), 'A user who cannot manage WooCommerce dismisses nothing.' );

		$_GET['_wpnonce'] = wp_create_nonce( DamagedRatesNotice::DISMISS_ACTION );
		$redirect         = $this->handle_dismiss();
		$this->assertSame( '', $this->render() );
		$this->assertStringContainsString( 'page=wc-settings&tab=tax', $redirect );
	}

	/**
	 * Set the request's arguments to those of the dismiss link in the notice's HTML.
	 *
	 * @param string $html The notice, from render().
	 */
	private function use_dismiss_link( $html ) {
		$this->assertSame( 1, preg_match( '/<a href="([^"]+)"[^>]*class="notice-dismiss"/', $html, $match ), 'The notice must have a dismiss link.' );

		$args = array();
		parse_str( (string) wp_parse_url( html_entity_decode( $match[1] ), PHP_URL_QUERY ), $args );
		foreach ( $args as $name => $value ) {
			$_GET[ $name ] = $value;
		}
	}

	/**
	 * Run the dismiss link's handler and return where it redirects.
	 *
	 * @return string
	 */
	private function handle_dismiss() {
		add_filter( 'wp_redirect', array( $this, 'stop_at_redirect' ) );

		try {
			$this->sut->handle_dismiss();
		} catch ( RuntimeException $e ) {
			return substr( $e->getMessage(), strlen( 'redirect:' ) );
		}

		$this->fail( 'The handler did not redirect.' );
	}

	/**
	 * Stop the dismiss link's handler where it redirects, before it exits.
	 *
	 * @param string $location Where it redirects.
	 * @throws RuntimeException Always, with the location.
	 */
	public function stop_at_redirect( $location ) {
		throw new RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test only, never shown.
	}

	/**
	 * @testdox The dismiss link dismisses nothing when a row was flagged after the page was shown: the notice then lists it.
	 */
	public function test_dismiss_link_keeps_a_row_flagged_after_the_page_was_shown() {
		$this->add_rate();
		$html  = $this->render();
		$later = $this->add_rate( array( 'tax_rate_state' => 'OH' ) );

		$this->use_dismiss_link( $html );
		$this->handle_dismiss();

		$this->assertStringContainsString( 'Rate ID ' . $later . ':', wp_strip_all_tags( $this->render() ), 'A row the merchant was not shown is not dismissed.' );

		$this->use_dismiss_link( $this->render() );
		$this->handle_dismiss();

		$this->assertSame( '', $this->render(), 'The link on the page as it is now dismisses both rows.' );
	}

	/**
	 * @testdox The dismiss link dismisses nothing when a row it was shown with was renamed since.
	 */
	public function test_dismiss_link_dismisses_nothing_when_a_shown_row_changed() {
		$first  = $this->add_rate();
		$second = $this->add_rate( array( 'tax_rate_state' => 'OH' ) );
		$html   = $this->render();
		WC_Tax::_update_tax_rate( $second, array( 'tax_rate_name' => 'FRANKLIN COLUMBUS : Special Tax' ) );

		$this->use_dismiss_link( $html );
		$this->handle_dismiss();

		$text = wp_strip_all_tags( $this->render() );
		$this->assertStringContainsString( 'Rate ID ' . $first . ':', $text );
		$this->assertStringContainsString( 'Rate ID ' . $second . ': FRANKLIN COLUMBUS : Special Tax', $text );
	}

	/**
	 * @testdox A dismiss link without the rows the notice showed dismisses nothing: it cannot tell which rows the store manager saw.
	 */
	public function test_dismiss_link_without_the_shown_rows_dismisses_nothing() {
		$this->add_rate();
		$this->use_dismiss_link( $this->render() );
		unset( $_GET[ DamagedRatesNotice::SHOWN_ARG ] );

		$this->handle_dismiss();

		$this->assertNotSame( '', $this->render() );
	}

	/**
	 * @testdox A new row that takes a dismissed row's ID is listed: MySQL before 8.0 can reuse a deleted row's ID after a restart.
	 */
	public function test_new_row_with_a_dismissed_rows_id_is_listed() {
		global $wpdb;

		$id = $this->add_rate();
		$this->assertNotSame( '', $this->render() );
		$this->sut->dismiss();
		WC_Tax::_delete_tax_rate( $id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			"{$wpdb->prefix}woocommerce_tax_rates",
			array(
				'tax_rate_id'       => $id,
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'OH',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'FRANKLIN COLUMBUS : Special Tax',
				'tax_rate_priority' => 3,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
		$this->sut->forget(); // A raw insert fires no tax rate hook.

		$this->assertStringContainsString( 'Rate ID ' . $id . ': FRANKLIN COLUMBUS : Special Tax', wp_strip_all_tags( $this->render() ) );
	}

	/**
	 * @testdox A dismissed row stays dismissed when only its rate changes, which the notice does not show.
	 */
	public function test_dismissed_row_stays_dismissed_when_its_rate_changes() {
		$id = $this->add_rate();
		$this->assertNotSame( '', $this->render() );
		$this->sut->dismiss();

		WC_Tax::_update_tax_rate( $id, array( 'tax_rate' => '2.5000' ) );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox A dismissed row stays dismissed when only its priority changes, which the notice does not show.
	 */
	public function test_dismissed_row_stays_dismissed_when_its_priority_changes() {
		$id = $this->add_rate();
		$this->assertNotSame( '', $this->render() );
		$this->sut->dismiss();

		WC_Tax::_update_tax_rate( $id, array( 'tax_rate_priority' => 2 ) );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox The dismiss link dismisses every row the notice counts, also those past the first 10.
	 */
	public function test_dismiss_link_dismisses_the_rows_past_the_first_ten() {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->add_rate();
		}
		$this->sut->dismiss();
		$this->add_rate( array( 'tax_rate_state' => 'OH' ) );

		$html = $this->render();
		$this->assertStringContainsString( 'And 3 more.', wp_strip_all_tags( $html ) );

		$this->use_dismiss_link( $html );
		$this->handle_dismiss();

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox The check makes no tax lookups and changes no rate row.
	 */
	public function test_check_changes_nothing() {
		global $wpdb;
		$id     = $this->add_rate();
		$before = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$writes = array();
		add_filter(
			'query',
			function ( $query ) use ( &$writes ) {
				if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b.*woocommerce_tax_rate/i', $query ) ) {
					$writes[] = $query;
				}
				return $query;
			}
		);
		$http       = 0;
		$count_http = function ( $pre ) use ( &$http ) {
			++$http;
			return $pre;
		};
		add_filter( 'pre_http_request', $count_http );

		$this->render();
		$this->sut->dismiss();
		remove_filter( 'pre_http_request', $count_http );

		$this->assertSame( array(), $writes );
		$this->assertSame( 0, $http );
		$this->assertSame( $before, $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates", ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( $id ), wp_list_pluck( $this->sut->get_damaged_rows(), 'id' ) );
	}

	/* ──── Where it is hooked ──── */

	/**
	 * The DamagedRatesNotice instances hooked to admin_notices.
	 *
	 * @return DamagedRatesNotice[]
	 */
	private function hooked_notices() {
		global $wp_filter;

		$notices = array();
		foreach ( isset( $wp_filter['admin_notices'] ) ? $wp_filter['admin_notices']->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof DamagedRatesNotice && $callback['function'][0] !== $this->sut ) {
					$notices[] = $callback['function'][0];
				}
			}
		}

		return $notices;
	}

	/**
	 * Hook a new TaxJar integration, by default on a US store.
	 *
	 * @param string $automated_taxes Automated taxes setting.
	 * @param string $store_country   Store country and state.
	 */
	private function init_integration( $automated_taxes, $store_country = 'US:MI' ) {
		update_option( 'woocommerce_default_country', $store_country );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, $automated_taxes );

		$this->new_integration()->init();
	}

	/**
	 * A TaxJar integration with mocked services.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function new_integration() {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock();
		$logger     = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$tracks     = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();

		return new WC_Connect_TaxJar_Integration( $api_client, $logger, 'https://example.com', $tracks );
	}

	/**
	 * @testdox With automated taxes on, the integration hooks the notice.
	 */
	public function test_integration_hooks_the_notice_with_automated_taxes_on() {
		$this->init_integration( 'yes' );
		$this->assertCount( 1, $this->hooked_notices(), 'Automated taxes on.' );

		remove_all_actions( 'admin_notices' );
		$this->init_integration( 'yes', 'CA:ON' );
		$this->assertCount( 1, $this->hooked_notices(), 'Automated taxes on, store outside the US.' );
	}

	/**
	 * @testdox With automated taxes off, the integration hooks the notice on a US store only.
	 */
	public function test_integration_hooks_the_notice_with_automated_taxes_off_on_a_us_store() {
		$this->init_integration( 'no' );
		$this->assertCount( 1, $this->hooked_notices(), 'US store.' );

		remove_all_actions( 'admin_notices' );
		$this->init_integration( 'no', 'CA:ON' );
		$this->assertCount( 0, $this->hooked_notices(), 'Store outside the US.' );
	}

	/**
	 * @testdox With automated taxes off, the notice says the rows decide the tax of orders, not only when the tax service does not answer.
	 */
	public function test_notice_wording_with_automated_taxes_off() {
		$id = $this->add_rate();

		$this->init_integration( 'no' );
		ob_start();
		$this->hooked_notices()[0]->render();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'Rate ID ' . $id . ': WAYNE DETROIT : City Tax (MI, Standard rates)', wp_strip_all_tags( $html ) );
		$this->assertStringContainsString( 'Automated taxes are off, so these rates can charge orders from the places they cover the wrong tax, or no tax.', $html );
		$this->assertStringNotContainsString( 'When the sales tax service does not answer', $html );
		$this->assertStringContainsString( 'Contact WooCommerce support before you delete or change them.', $html );

		$this->init_integration( 'yes' );
		ob_start();
		$this->hooked_notices()[1]->render();
		$this->assertStringContainsString( 'When the sales tax service does not answer, these rates can charge orders from the places they cover the wrong tax, or no tax.', ob_get_clean() );
	}
}
