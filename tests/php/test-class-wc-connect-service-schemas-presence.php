<?php
/**
 * Tests for the cheap "are service schemas stored" check and the startup code that uses it.
 *
 * @package WooCommerce_Services
 */

/**
 * The plugin startup only needs to know whether schemas are stored. It answers that from the
 * small, autoloaded fetch time, so a normal request does not load the schemas at all.
 */
class WP_Test_WC_Connect_Service_Schemas_Presence extends WC_Unit_Test_Case {

	/**
	 * Option that holds the service schemas.
	 *
	 * @var string
	 */
	const SERVICES = 'wc_connect_services';

	/**
	 * Options these tests write.
	 *
	 * @var string[]
	 */
	private static $options = array(
		'wc_connect_services',
		'wc_connect_services_last_update',
		'wc_connect_services_last_result_code',
		'wc_connect_last_heartbeat',
		'wc_connect_only_tax',
	);

	/**
	 * Number of get_option( 'wc_connect_services' ) calls since set_up().
	 *
	 * @var int
	 */
	private $schema_reads = 0;

	/**
	 * Load the classes under test. The plugin loads them only once the terms are accepted.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$classes = __DIR__ . '/../../classes/';
		require_once $classes . 'class-wc-connect-api-client.php';
		require_once $classes . 'class-wc-connect-logger.php';
		require_once $classes . 'class-wc-connect-service-schemas-store.php';
	}

	/**
	 * Start without schemas, and count every read of them.
	 */
	public function set_up() {
		parent::set_up();
		$this->delete_options();
		$this->schema_reads = 0;
		add_filter(
			'pre_option_' . self::SERVICES,
			function ( $pre ) {
				++$this->schema_reads;
				return $pre;
			}
		);
	}

	/**
	 * Remove what the tests wrote.
	 */
	public function tear_down() {
		$this->delete_options();
		wp_clear_scheduled_hook( 'wc_connect_fetch_service_schemas' );
		parent::tear_down();
	}

	/**
	 * Delete the options and their caches.
	 */
	private function delete_options() {
		foreach ( self::$options as $option ) {
			delete_option( $option );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The autoload value stored in the database for an option.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function autoload_in_db( $option ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	}

	/**
	 * A small stand-in for the schemas the Connect server sends.
	 *
	 * @param string $title Title of the one shipping service, to make different answers.
	 * @return object
	 */
	private function schemas( $title = 'USPS' ) {
		return (object) array(
			'shipping' => array(
				(object) array(
					'id'           => 'usps',
					'method_id'    => 'wc_services_usps',
					'method_title' => $title,
				),
			),
			'boxes'    => (object) array( 'type' => 'array' ),
		);
	}

	/**
	 * Store schemas and the fetch time as a successful fetch does.
	 */
	private function store_schemas() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );
		WC_Connect_Options::update_option( 'services_last_update', time() );
		$this->schema_reads = 0;
	}

	/**
	 * A schemas store whose Connect server answers with the given value.
	 *
	 * @param mixed $answer Schemas object or WP_Error.
	 * @return WC_Connect_Service_Schemas_Store
	 */
	private function store_with_answer( $answer ) {
		$api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'get_service_schemas' ) )
			->getMockForAbstractClass();
		$api_client->method( 'get_service_schemas' )->willReturn( $answer );

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();

		return new WC_Connect_Service_Schemas_Store( $api_client, $logger );
	}

	/**
	 * A loader that uses the given schemas store.
	 *
	 * @param WC_Connect_Service_Schemas_Store $store Schemas store.
	 * @return WC_Connect_Loader
	 */
	private function loader_with_store( $store ) {
		$loader = new WC_Connect_Loader();
		$loader->set_service_schemas_store( $store );
		return $loader;
	}

	/**
	 * The hooks init_live_rates() registers only when schemas are stored.
	 *
	 * @param WC_Connect_Loader $loader Loader.
	 * @return array Hook name => whether the loader's callback is registered.
	 */
	private function live_rates_hooks( $loader ) {
		$hooks      = array(
			'woocommerce_shipping_methods'             => 'woocommerce_shipping_methods',
			'woocommerce_load_shipping_methods'        => 'woocommerce_load_shipping_methods',
			'woocommerce_payment_gateways'             => 'woocommerce_payment_gateways',
			'wc_connect_service_init'                  => 'init_service',
			'wc_connect_service_admin_options'         => 'localize_and_enqueue_service_script',
			'woocommerce_shipping_zone_method_added'   => 'shipping_zone_method_added',
			'wc_connect_shipping_zone_method_added'    => 'save_defaults_to_shipping_method',
			'woocommerce_shipping_zone_method_deleted' => 'shipping_zone_method_deleted',
			'woocommerce_shipping_zone_method_status_toggled' => 'shipping_zone_method_status_toggled',
		);
		$registered = array();
		foreach ( $hooks as $hook => $method ) {
			$registered[ $hook ] = false !== has_filter( $hook, array( $loader, $method ) );
		}
		return $registered;
	}

	/**
	 * Stored schemas are found from the fetch time, without reading the schemas.
	 */
	public function test_has_service_schemas_without_reading_them() {
		$this->store_schemas();
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertTrue( $store->has_service_schemas() );
		$this->assertSame( 0, $this->schema_reads );
	}

	/**
	 * Nothing stored means no schemas.
	 */
	public function test_has_no_service_schemas_when_nothing_is_stored() {
		$this->assertFalse( $this->store_with_answer( $this->schemas() )->has_service_schemas() );
	}

	/**
	 * Schemas stored without a fetch time are still found, by reading them.
	 */
	public function test_has_service_schemas_reads_them_when_there_is_no_fetch_time() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );

		$this->assertTrue( $this->store_with_answer( $this->schemas() )->has_service_schemas() );
	}

	/**
	 * A failed fetch does not set the fetch time, so a store that never had schemas is not
	 * reported as having them.
	 */
	public function test_failed_fetch_sets_no_fetch_time() {
		$store = $this->store_with_answer( new WP_Error( 'wcc_server_error', 'Down', array( 'response_status_code' => 500 ) ) );

		$this->assertFalse( $store->fetch_service_schemas_from_connect_server() );
		$this->assertNull( $store->get_last_fetch_timestamp() );
		$this->assertFalse( $store->has_service_schemas() );
	}

	/**
	 * An unchanged answer does not turn autoload back on for a row that was switched off.
	 */
	public function test_unchanged_refresh_keeps_autoload_off() {
		$this->store_schemas();
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertTrue( $store->fetch_service_schemas_from_connect_server() );

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * A changed answer is stored with autoload off, also over a row an older version autoloaded.
	 */
	public function test_changed_refresh_stores_autoload_off() {
		update_option( self::SERVICES, $this->schemas(), true );
		$store = $this->store_with_answer( $this->schemas( 'USPS changed' ) );

		$this->assertTrue( $store->fetch_service_schemas_from_connect_server() );

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		$this->assertEquals( $this->schemas( 'USPS changed' ), $store->get_service_schemas() );
	}

	/**
	 * When the fetch time is stored but the schemas row is gone (deleted by hand, or a partial
	 * import), the readers get no schemas, and the next fetch stores them again even when the
	 * server answer did not change.
	 */
	public function test_fetch_time_without_schemas_row_heals_on_next_fetch() {
		WC_Connect_Options::update_option( 'services_last_update', time() );
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertTrue( $store->has_service_schemas() );
		$this->assertNull( $store->get_service_schemas() );
		$this->assertSame( array(), $store->get_all_shipping_method_ids() );
		$this->assertNull( $store->get_service_schema_by_method_id( 'wc_services_usps' ) );

		$this->assertTrue( $store->fetch_service_schemas_from_connect_server() );

		$this->assertEquals( $this->schemas(), $store->get_service_schemas() );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * With schemas stored, the live rates hooks are registered without reading the schemas.
	 */
	public function test_init_live_rates_registers_hooks_without_reading_schemas() {
		$this->store_schemas();
		$loader = $this->loader_with_store( $this->store_with_answer( $this->schemas() ) );

		$loader->init_live_rates();

		$this->assertNotContains( false, $this->live_rates_hooks( $loader ) );
		$this->assertSame( 0, $this->schema_reads );
	}

	/**
	 * Without schemas, only the hooks that do not depend on them are registered.
	 */
	public function test_init_live_rates_registers_no_live_rates_hooks_without_schemas() {
		$store  = $this->store_with_answer( $this->schemas() );
		$loader = $this->loader_with_store( $store );

		$loader->init_live_rates();

		$this->assertNotContains( true, $this->live_rates_hooks( $loader ) );
		$this->assertNotFalse( has_action( 'wc_connect_fetch_service_schemas', array( $store, 'fetch_service_schemas_from_connect_server' ) ) );
		$this->assertNotFalse( has_filter( 'wc_connect_shipping_service_settings', array( $loader, 'shipping_service_settings' ) ) );
	}

	/**
	 * With the fetch time stored and the schemas row gone, the live rates hooks are registered
	 * and add no shipping method.
	 */
	public function test_live_rates_hooks_without_schemas_row_add_no_shipping_methods() {
		WC_Connect_Options::update_option( 'services_last_update', time() );
		$loader = $this->loader_with_store( $this->store_with_answer( $this->schemas() ) );

		$loader->init_live_rates();

		$this->assertNotContains( false, $this->live_rates_hooks( $loader ) );
		$this->assertSame( array( 'flat_rate' => 'WC_Shipping_Flat_Rate' ), $loader->woocommerce_shipping_methods( array( 'flat_rate' => 'WC_Shipping_Flat_Rate' ) ) );
		$this->assertFalse( $loader->is_wc_connect_shipping_service( 'wc_services_usps' ) );
	}

	/**
	 * A store with no schemas fetches them on the first request.
	 */
	public function test_schedule_fetches_now_when_nothing_is_stored() {
		$store  = $this->store_with_answer( $this->schemas() );
		$loader = $this->loader_with_store( $store );

		$loader->schedule_service_schemas_fetch();

		$this->assertEquals( $this->schemas(), $store->get_service_schemas() );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * A store with schemas schedules the daily fetch and does not read the schemas.
	 */
	public function test_schedule_only_schedules_when_schemas_are_stored() {
		$this->store_schemas();
		$store = $this->getMockBuilder( 'WC_Connect_Service_Schemas_Store' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'fetch_service_schemas_from_connect_server' ) )
			->getMock();
		$store->expects( $this->never() )->method( 'fetch_service_schemas_from_connect_server' );

		$this->loader_with_store( $store )->schedule_service_schemas_fetch();

		$this->assertNotFalse( wp_next_scheduled( 'wc_connect_fetch_service_schemas' ) );
		$this->assertSame( 0, $this->schema_reads );
	}

	/**
	 * A store whose last fetch was refused does not retry on every request.
	 */
	public function test_schedule_does_not_retry_an_auth_failure() {
		WC_Connect_Options::update_option( 'services_last_result_code', '401' );
		$store = $this->getMockBuilder( 'WC_Connect_Service_Schemas_Store' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'fetch_service_schemas_from_connect_server' ) )
			->getMock();
		$store->expects( $this->never() )->method( 'fetch_service_schemas_from_connect_server' );

		$this->loader_with_store( $store )->schedule_service_schemas_fetch();

		$this->assertNotFalse( wp_next_scheduled( 'wc_connect_fetch_service_schemas' ) );
	}

	/**
	 * A read that finds the fetch time but no schemas row clears the fetch time, so the next
	 * request fetches the schemas again.
	 */
	public function test_schema_read_without_row_clears_the_fetch_time() {
		WC_Connect_Options::update_option( 'services_last_update', time() );
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertNull( $store->get_service_schemas() );

		$this->assertNull( $store->get_last_fetch_timestamp() );
		$this->assertFalse( $store->has_service_schemas() );
	}

	/**
	 * After that read, the next startup fetches the schemas and stores them with the fetch time.
	 */
	public function test_next_startup_fetches_after_a_read_found_no_row() {
		WC_Connect_Options::update_option( 'services_last_update', time() );
		$store  = $this->store_with_answer( $this->schemas() );
		$loader = $this->loader_with_store( $store );
		$store->get_all_shipping_method_ids();

		$loader->schedule_service_schemas_fetch();

		$this->assertEquals( $this->schemas(), $store->get_service_schemas() );
		$this->assertNotNull( $store->get_last_fetch_timestamp() );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * With the schemas row there, a read writes and deletes nothing.
	 */
	public function test_schema_read_with_row_writes_nothing() {
		$this->store_schemas();
		$fetch_time = get_option( 'wc_connect_services_last_update' );
		$changes    = 0;
		$count      = function () use ( &$changes ) {
			++$changes;
		};
		add_action( 'added_option', $count );
		add_action( 'updated_option', $count );
		add_action( 'deleted_option', $count );

		$this->assertEquals( $this->schemas(), $this->store_with_answer( $this->schemas() )->get_service_schemas() );

		$this->assertSame( 0, $changes );
		$this->assertSame( $fetch_time, get_option( 'wc_connect_services_last_update' ) );
	}

	/**
	 * The first fetch on a new store keeps its fetch time.
	 */
	public function test_first_fetch_keeps_the_fetch_time() {
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertTrue( $store->fetch_service_schemas_from_connect_server() );

		$this->assertNotNull( $store->get_last_fetch_timestamp() );
		$this->assertEquals( $this->schemas(), $store->get_service_schemas() );
	}

	/**
	 * A store whose last fetch was refused still waits for the daily fetch after the fetch time
	 * was cleared, as a store without schemas does.
	 */
	public function test_auth_failure_is_not_retried_after_a_read_found_no_row() {
		WC_Connect_Options::update_option( 'services_last_update', time() );
		WC_Connect_Options::update_option( 'services_last_result_code', '401' );
		$store = $this->getMockBuilder( 'WC_Connect_Service_Schemas_Store' )
			->disableOriginalConstructor()
			->onlyMethods( array( 'fetch_service_schemas_from_connect_server' ) )
			->getMock();
		$store->expects( $this->never() )->method( 'fetch_service_schemas_from_connect_server' );
		$store->get_service_schemas();

		$this->loader_with_store( $store )->schedule_service_schemas_fetch();

		$this->assertNull( $store->get_last_fetch_timestamp() );
		$this->assertNotFalse( wp_next_scheduled( 'wc_connect_fetch_service_schemas' ) );
	}

	/**
	 * Store schemas and the fetch time, then replace the raw schemas value, as a search-replace
	 * that breaks the string lengths or a bad import can leave it.
	 *
	 * @param string $raw Raw option_value.
	 */
	private function store_raw_schemas_row( $raw ) {
		global $wpdb;
		$this->store_schemas();
		$wpdb->update( $wpdb->options, array( 'option_value' => $raw ), array( 'option_name' => self::SERVICES ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::SERVICES, 'options' );
		$this->schema_reads = 0;
	}

	/**
	 * Rows that exist but hold no schemas.
	 *
	 * @return array
	 */
	public function provide_unusable_rows() {
		return array(
			'does not unserialize' => array( 'O:8:"stdClass":1:{s:8:"shipping";s:99:"short";}' ),
			'empty'                => array( '' ),
		);
	}

	/**
	 * A read of a row that holds no schemas clears the fetch time, as a missing row does.
	 *
	 * @dataProvider provide_unusable_rows
	 *
	 * @param string $raw Raw option_value.
	 */
	public function test_unusable_row_clears_the_fetch_time( $raw ) {
		$this->store_raw_schemas_row( $raw );
		$store = $this->store_with_answer( $this->schemas() );

		$this->assertEmpty( $store->get_service_schemas() );

		$this->assertNull( $store->get_last_fetch_timestamp() );
		$this->assertFalse( $store->has_service_schemas() );
	}

	/**
	 * After that read, the next startup fetches the schemas and replaces the row.
	 *
	 * @dataProvider provide_unusable_rows
	 *
	 * @param string $raw Raw option_value.
	 */
	public function test_next_startup_replaces_an_unusable_row( $raw ) {
		$this->store_raw_schemas_row( $raw );
		$store  = $this->store_with_answer( $this->schemas() );
		$loader = $this->loader_with_store( $store );
		$store->get_all_shipping_method_ids();

		$loader->schedule_service_schemas_fetch();

		$this->assertEquals( $this->schemas(), $store->get_service_schemas() );
		$this->assertNotNull( $store->get_last_fetch_timestamp() );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * A request that reads the schemas while the first fetch saves them does not clear the
	 * fetch time, wherever it reads.
	 */
	public function test_read_during_first_fetch_keeps_the_fetch_time() {
		$store    = $this->store_with_answer( $this->schemas() );
		$parallel = $this->store_with_answer( $this->schemas() );
		$read     = function () use ( $parallel ) {
			$parallel->get_service_schemas();
		};
		add_action( 'added_option', $read );
		add_action( 'updated_option', $read );

		$this->assertTrue( $store->fetch_service_schemas_from_connect_server() );

		remove_action( 'added_option', $read );
		remove_action( 'updated_option', $read );
		$this->assertNotNull( $store->get_last_fetch_timestamp() );
		$this->schema_reads = 0;
		$this->assertTrue( $store->has_service_schemas() );
		$this->assertSame( 0, $this->schema_reads );
	}
}
