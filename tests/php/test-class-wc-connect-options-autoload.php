<?php
/**
 * Tests for how WC_Connect_Options stores the service schemas without autoload.
 *
 * @package WooCommerce_Services
 */

/**
 * The service schemas are large and only some pages need them, so they are stored with
 * autoload off. Sites that saved them before are switched on their next request.
 */
class WP_Test_WC_Connect_Options_Autoload extends WC_Unit_Test_Case {

	/**
	 * Option that holds the service schemas.
	 *
	 * @var string
	 */
	const SERVICES = 'wc_connect_services';

	/**
	 * Start every test without any of the options these tests write.
	 */
	public function set_up() {
		parent::set_up();
		foreach ( array( self::SERVICES, 'wc_connect_services_last_update', 'wc_connect_error_notice' ) as $option ) {
			delete_option( $option );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Remove what the tests wrote.
	 */
	public function tear_down() {
		foreach ( array( self::SERVICES, 'wc_connect_services_last_update', 'wc_connect_error_notice' ) as $option ) {
			delete_option( $option );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_installing( false );
		parent::tear_down();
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
	 * The raw value stored in the database for an option.
	 *
	 * @param string $option Option name.
	 * @return string|null
	 */
	private function value_in_db( $option ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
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
	 * Store a row the way older versions did: autoloaded.
	 *
	 * @param mixed  $value    Value to store.
	 * @param string $autoload Autoload value for the row.
	 */
	private function store_autoloaded_row( $value, $autoload = 'auto' ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => self::SERVICES,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => $autoload,
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( self::SERVICES, 'options' );
	}

	/**
	 * Number of queries a callback runs.
	 *
	 * @param callable $callback Code to run.
	 * @return int
	 */
	private function count_queries( $callback ) {
		global $wpdb;
		$before = $wpdb->num_queries;
		$callback();
		return $wpdb->num_queries - $before;
	}

	/**
	 * A first save of the schemas stores them with autoload off.
	 */
	public function test_services_are_added_with_autoload_off() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		$this->assertArrayNotHasKey( self::SERVICES, wp_load_alloptions() );
	}

	/**
	 * A changed answer saved over an autoloaded row turns its autoload off.
	 */
	public function test_services_update_turns_autoload_off() {
		$this->store_autoloaded_row( $this->schemas(), 'on' );

		WC_Connect_Options::update_option( 'services', $this->schemas( 'USPS changed' ) );

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		$this->assertEquals( $this->schemas( 'USPS changed' ), WC_Connect_Options::get_option( 'services' ) );
	}

	/**
	 * The other options keep the autoload value WordPress gives them.
	 */
	public function test_other_non_compact_options_keep_default_autoload() {
		WC_Connect_Options::update_option( 'services_last_update', 1234 );
		WC_Connect_Options::update_option( 'error_notice', 'Something failed' );

		$this->assertSame( 'auto', $this->autoload_in_db( 'wc_connect_services_last_update' ) );
		$this->assertSame( 'auto', $this->autoload_in_db( 'wc_connect_error_notice' ) );
	}

	/**
	 * Readers still get the schemas when they are not autoloaded.
	 */
	public function test_schemas_are_read_back_with_autoload_off() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );
		wp_cache_delete( self::SERVICES, 'options' );

		$this->assertEquals( $this->schemas(), WC_Connect_Options::get_option( 'services' ) );
	}

	/**
	 * Data provider: autoload values WordPress loads on every request.
	 *
	 * @return array
	 */
	public function autoloaded_values() {
		return array(
			'auto'    => array( 'auto' ),
			'on'      => array( 'on' ),
			'yes'     => array( 'yes' ),
			'auto-on' => array( 'auto-on' ),
		);
	}

	/**
	 * A row saved by an older version is switched off, and its value is not touched.
	 *
	 * @dataProvider autoloaded_values
	 *
	 * @param string $autoload Autoload value of the old row.
	 */
	public function test_migration_turns_autoload_off_and_keeps_the_value( $autoload ) {
		$this->store_autoloaded_row( $this->schemas(), $autoload );
		$value_before = $this->value_in_db( self::SERVICES );

		WC_Connect_Options::maybe_disable_autoload();

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		$this->assertSame( $value_before, $this->value_in_db( self::SERVICES ) );
		$this->assertArrayNotHasKey( self::SERVICES, wp_load_alloptions() );
		$this->assertEquals( $this->schemas(), WC_Connect_Options::get_option( 'services' ) );
	}

	/**
	 * Once switched, the next call has nothing to do and runs no query.
	 */
	public function test_migration_runs_once() {
		$this->store_autoloaded_row( $this->schemas() );
		WC_Connect_Options::maybe_disable_autoload();

		$this->assertSame( 0, $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) ) );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * A row that is already off costs no query.
	 */
	public function test_migration_runs_no_query_when_the_row_is_off() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );
		wp_load_alloptions();

		$this->assertSame( 0, $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) ) );
	}

	/**
	 * A site with no schemas yet costs no query and gets no row.
	 */
	public function test_migration_runs_no_query_when_there_is_no_row() {
		wp_load_alloptions();

		$this->assertSame( 0, $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) ) );
		$this->assertNull( $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * The migration leaves every other option as it was.
	 */
	public function test_migration_leaves_other_options_alone() {
		$this->store_autoloaded_row( $this->schemas() );
		WC_Connect_Options::update_option( 'services_last_update', 1234 );
		update_option( 'wc_connect_options', array( 'tos_accepted' => true ) );

		WC_Connect_Options::maybe_disable_autoload();

		$this->assertSame( 'auto', $this->autoload_in_db( 'wc_connect_services_last_update' ) );
		$this->assertSame( 'auto', $this->autoload_in_db( 'wc_connect_options' ) );
		$this->assertArrayHasKey( 'wc_connect_services_last_update', wp_load_alloptions() );
	}

	/**
	 * Nothing runs while WordPress is being installed.
	 */
	public function test_migration_does_nothing_while_installing() {
		$this->store_autoloaded_row( $this->schemas() );
		wp_installing( true );

		WC_Connect_Options::maybe_disable_autoload();

		wp_installing( false );
		$this->assertSame( 'auto', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * When a cached copy of the autoloaded options still lists a row that is already off,
	 * the cached copy is dropped, so the next request does not try again.
	 */
	public function test_migration_drops_a_stale_cached_alloptions() {
		WC_Connect_Options::update_option( 'services', $this->schemas() );
		$alloptions                   = wp_load_alloptions();
		$alloptions[ self::SERVICES ] = maybe_serialize( $this->schemas() );
		wp_cache_set( 'alloptions', $alloptions, 'options' );

		WC_Connect_Options::maybe_disable_autoload();

		$this->assertArrayNotHasKey( self::SERVICES, wp_load_alloptions() );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * A key that a filter adds to the autoloaded options is not a stored row: no query runs and
	 * the cached autoloaded options are kept, however often the check runs.
	 */
	public function test_key_added_by_a_filter_runs_no_query_and_keeps_the_cache() {
		add_filter(
			'alloptions',
			function ( $alloptions ) {
				$alloptions[ self::SERVICES ] = 'added by a filter';
				return $alloptions;
			}
		);
		wp_load_alloptions();

		$this->assertSame( 0, $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) ) );
		$this->assertSame( 0, $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) ) );

		$cached = wp_cache_get( 'alloptions', 'options' );
		$this->assertIsArray( $cached );
		$this->assertArrayHasKey( 'siteurl', $cached );
		$this->assertNull( $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * When the row cannot be switched (the UPDATE changes nothing, as on a read-only database),
	 * only this key leaves the cached autoloaded options, and the next check runs no query.
	 */
	public function test_failed_update_removes_only_this_key_from_the_cache() {
		$this->store_autoloaded_row( $this->schemas() );
		wp_load_alloptions();
		$no_op_update = function ( $query ) {
			if ( 0 === strpos( $query, 'UPDATE' ) && false !== strpos( $query, self::SERVICES ) ) {
				global $wpdb;
				return "UPDATE {$wpdb->options} SET autoload = autoload WHERE 1 = 0";
			}
			return $query;
		};
		add_filter( 'query', $no_op_update );

		WC_Connect_Options::maybe_disable_autoload();
		$queries_next_time = $this->count_queries( array( 'WC_Connect_Options', 'maybe_disable_autoload' ) );

		remove_filter( 'query', $no_op_update );
		$cached = wp_cache_get( 'alloptions', 'options' );
		$this->assertIsArray( $cached );
		$this->assertArrayHasKey( 'siteurl', $cached );
		$this->assertArrayNotHasKey( self::SERVICES, $cached );
		$this->assertSame( 0, $queries_next_time );
		$this->assertSame( 'auto', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * The plugin switches the row while it loads, before anything reads the schemas.
	 */
	public function test_plugin_load_runs_the_migration() {
		$this->store_autoloaded_row( $this->schemas() );

		$loader = new WC_Connect_Loader();
		$loader->on_plugins_loaded();

		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
	}

	/**
	 * The row is switched also when the plugin stays idle because WooCommerce Shipping and
	 * WooCommerce Tax handle coexistence.
	 */
	public function test_plugin_load_runs_the_migration_under_coexistence() {
		$this->store_autoloaded_row( $this->schemas() );
		add_filter( 'wc_services_will_handle_coexistence_with_woo_shipping_and_woo_tax', '__return_true' );

		$loader = new WC_Connect_Loader();
		$loader->on_plugins_loaded();

		remove_filter( 'wc_services_will_handle_coexistence_with_woo_shipping_and_woo_tax', '__return_true' );
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		$this->assertFalse( has_action( 'before_woocommerce_init', array( $loader, 'pre_wc_init' ) ) );
	}

	/**
	 * On multisite each site switches its own row, and no other site's row is touched.
	 *
	 * @group ms-required
	 */
	public function test_migration_switches_only_the_current_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs multisite.' );
		}

		$other_site = self::factory()->blog->create();
		switch_to_blog( $other_site );
		$this->store_autoloaded_row( $this->schemas() );
		restore_current_blog();

		$this->store_autoloaded_row( $this->schemas() );
		WC_Connect_Options::maybe_disable_autoload();
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );

		switch_to_blog( $other_site );
		$this->assertSame( 'auto', $this->autoload_in_db( self::SERVICES ) );
		WC_Connect_Options::maybe_disable_autoload();
		$this->assertSame( 'off', $this->autoload_in_db( self::SERVICES ) );
		restore_current_blog();
	}
}
