<?php
/**
 * Tests that turning automated taxes on backs up and clears the store's tax rates, whatever
 * saves the choice.
 *
 * @package WooCommerce_Services
 */

require_once __DIR__ . '/class-wcs-test-jetpack-connection.php';

/**
 * Automated taxes replace the store's own tax rates: when they are turned on, the rates are
 * written to a CSV backup and the rate table is emptied, so shoppers are not charged a manual
 * rate on top of the automated one. That must happen once, when the choice goes from off to
 * on, whether the settings page, the REST settings API (before or after the terms are
 * accepted) or the old setup wizard's choice turns them on.
 */
class WP_Test_WC_Connect_TaxJar_Backup_On_Turning_On extends WC_REST_Unit_Test_Case {

	/**
	 * Automated taxes option.
	 *
	 * @var string
	 */
	const AUTOMATED_TAXES = 'wc_connect_taxes_enabled';

	/**
	 * Option WooCommerce core sets when the merchant opts in during onboarding.
	 *
	 * @var string
	 */
	const OPT_IN = 'woocommerce_setup_jetpack_opted_in';

	/**
	 * The Jetpack connection owner, an administrator.
	 *
	 * @var int
	 */
	private $owner;

	/**
	 * A shop manager.
	 *
	 * @var int
	 */
	private $shop_manager;

	/**
	 * Option values to put back after each test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved_options = array();

	/**
	 * Load the classes under test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$classes = __DIR__ . '/../../classes/';
		require_once $classes . 'class-wc-connect-taxjar-integration.php';
		require_once $classes . 'class-wc-connect-custom-surcharge.php';
		require_once $classes . 'class-wc-connect-api-client.php';
		require_once $classes . 'class-wc-connect-logger.php';
		require_once $classes . 'class-wc-connect-tracks.php';
		require_once $classes . 'class-wc-connect-functions.php';
		require_once $classes . 'class-wc-connect-options.php';
		require_once $classes . 'class-wc-connect-jetpack.php';
		require_once $classes . 'class-wc-connect-nux.php';
	}

	/**
	 * A US store with core taxes on, automated taxes off, one manual rate and no backups.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'woocommerce_default_country', 'woocommerce_calc_taxes', self::AUTOMATED_TAXES, WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, self::OPT_IN, 'wc_connect_options' ) as $option ) {
			$this->saved_options[ $option ] = get_option( $option );
		}

		$this->owner        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->shop_manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );

		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( self::AUTOMATED_TAXES, 'no' );
		delete_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME );

		// The backup empties the rate tables with TRUNCATE, which commits the test's transaction
		// in MySQL, so every change the test made would outlive it. DELETE empties them the same way.
		add_filter( 'query', array( $this, 'delete_instead_of_truncate' ) );

		$this->delete_backups();
		$this->clear_rates();
		$this->add_manual_rate();
	}

	/**
	 * Put the options back and remove the rates and backups.
	 */
	public function tear_down() {
		WCS_Test_Jetpack_Connection::reset();
		unset( $_POST[ self::AUTOMATED_TAXES ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		foreach ( $this->saved_options as $option => $value ) {
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		$this->saved_options = array();

		$this->clear_rates();
		$this->delete_backups();
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Turn the backup's TRUNCATE of a tax rate table into a DELETE, which stays in the test's
	 * transaction.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function delete_instead_of_truncate( $query ) {
		return preg_replace( '/^TRUNCATE\s+/i', 'DELETE FROM ', $query );
	}

	/**
	 * An integration that has run init(), as it has on every request once the terms are accepted.
	 *
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function init_integration() {
		$integration = new WC_Connect_TaxJar_Integration(
			$this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock(),
			$this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock(),
			'https://example.com',
			$this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock()
		);
		$integration->init();

		return $integration;
	}

	/**
	 * Add a manual rate for the store's state.
	 *
	 * @return int Rate ID.
	 */
	private function add_manual_rate() {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '7.2500',
				'tax_rate_name'     => 'Manual CA',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Number of rows in WooCommerce's tax rate table.
	 *
	 * @return int
	 */
	private function count_rates() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Empty WooCommerce's tax rate tables.
	 */
	private function clear_rates() {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * Backup files of the tax rates.
	 *
	 * @return string[]
	 */
	private function backups() {
		$upload_dir = wp_upload_dir();

		return (array) glob( $upload_dir['basedir'] . '/woocommerce_uploads/taxes/taxjar-wc_tax_rates-*.csv' );
	}

	/**
	 * Delete the backup files of the tax rates.
	 */
	private function delete_backups() {
		foreach ( $this->backups() as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Save the automated taxes choice the way WooCommerce's tax task does: a JSON REST
	 * request, so nothing is in $_POST.
	 *
	 * @param string $value Option value.
	 * @return WP_REST_Response
	 */
	private function save_choice_over_rest( $value ) {
		$request = new WP_REST_Request( 'POST', '/wc/v3/settings/tax/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'    => self::AUTOMATED_TAXES,
						'value' => $value,
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'Precondition: the REST save must succeed.' );
		$this->assertArrayNotHasKey( 'error', $response->get_data()['update'][0], 'Precondition: the REST API must know the field.' );

		return $response;
	}

	/**
	 * Save the automated taxes choice the way the tax settings page does.
	 *
	 * @param string $value Option value.
	 */
	private function save_choice_from_settings_page( $value ) {
		$_POST[ self::AUTOMATED_TAXES ] = $value;
		WC_Admin_Settings::save_fields(
			array(
				array(
					'id'      => self::AUTOMATED_TAXES,
					'type'    => 'select',
					'default' => 'no',
					'options' => array(
						'no'  => 'No',
						'yes' => 'Yes',
					),
				),
			)
		);
		unset( $_POST[ self::AUTOMATED_TAXES ] );
	}

	/**
	 * Control: the settings page backs up and clears the rates when it turns automated taxes on.
	 */
	public function test_settings_page_backs_up_and_clears_rates() {
		$this->init_integration();

		$this->save_choice_from_settings_page( 'yes' );

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * Once the terms are accepted, the REST settings API turning automated taxes on backs up
	 * and clears the rates, like the settings page.
	 */
	public function test_rest_save_backs_up_and_clears_rates() {
		wp_set_current_user( $this->owner );
		$this->init_integration();

		$this->save_choice_over_rest( 'yes' );

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * Saving "on" again while automated taxes are already on keeps the rates added since.
	 */
	public function test_rest_save_while_already_on_keeps_rates() {
		wp_set_current_user( $this->owner );
		$this->init_integration();
		$this->save_choice_over_rest( 'yes' );
		$this->delete_backups();
		$this->add_manual_rate();

		$this->save_choice_over_rest( 'yes' );

		$this->assertSame( 1, $this->count_rates(), 'A rate added while automated taxes are on must stay.' );
		$this->assertCount( 0, $this->backups(), 'Nothing must be backed up again.' );
	}

	/**
	 * Turning automated taxes off over REST keeps the rates.
	 */
	public function test_rest_save_turning_off_keeps_rates() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		wp_set_current_user( $this->owner );
		$this->init_integration();

		$this->save_choice_over_rest( 'no' );

		$this->assertSame( 'no', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 1, $this->count_rates(), 'Turning automated taxes off must keep the rates.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * The old setup wizard's choice turns automated taxes on: the rates are backed up and
	 * cleared then too.
	 */
	public function test_setup_wizard_choice_backs_up_and_clears_rates() {
		update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );

		$this->init_integration();

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: the wizard choice must turn automated taxes on.' );
		$this->assertFalse( get_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME ) );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * The old setup wizard's choice on a store where automated taxes are already on keeps the
	 * rates.
	 */
	public function test_setup_wizard_choice_while_already_on_keeps_rates() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );

		$this->init_integration();

		$this->assertSame( 1, $this->count_rates(), 'Automated taxes were already on: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * Run pre_wc_init() as the given user, as the start of their request does.
	 *
	 * @param int $user_id User ID.
	 * @return WC_Connect_Loader The loader that ran.
	 */
	private function run_request_as( $user_id ) {
		wp_set_current_user( $user_id );
		$loader = new WC_Connect_Loader();
		$loader->pre_wc_init();

		return $loader;
	}

	/**
	 * Run the integration's init() of the given loader, as woocommerce_init does once the
	 * terms are accepted.
	 *
	 * @param WC_Connect_Loader $loader Loader that ran pre_wc_init().
	 */
	private function init_loader_integration( $loader ) {
		$property = new ReflectionProperty( $loader, 'taxjar' );
		$property->setAccessible( true );
		$property->getValue( $loader )->init();
	}

	/**
	 * Connect the site with an owner, terms not accepted, opt-in waiting.
	 */
	private function wait_for_owner() {
		WCS_Test_Jetpack_Connection::connect( $this->owner );
		update_option( 'wc_connect_options', array( 'tos_accepted' => false ) );
		update_option( self::OPT_IN, true );
	}

	/**
	 * Before the terms are accepted, the tax task's choice keeps the rates, as automated taxes
	 * do not run yet. Once the owner accepts the terms, the rates are backed up and cleared.
	 */
	public function test_choice_saved_while_opt_in_waits_backs_up_rates_once_terms_are_accepted() {
		$this->wait_for_owner();
		$this->run_request_as( $this->shop_manager );
		$this->save_choice_over_rest( 'yes' );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: the choice must be saved.' );
		$this->assertSame( 1, $this->count_rates(), 'Before the terms are accepted the store keeps its rates.' );
		$this->assertCount( 0, $this->backups() );

		$loader = $this->run_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );
		$this->init_loader_integration( $loader );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );

		// The next request does not back up again.
		$this->delete_backups();
		$this->add_manual_rate();
		$this->init_loader_integration( $this->run_request_as( $this->owner ) );

		$this->assertSame( 1, $this->count_rates(), 'A rate added after the backup must stay.' );
		$this->assertCount( 0, $this->backups(), 'Nothing must be backed up again.' );
	}

	/**
	 * A choice turned back off before the owner accepts the terms keeps the rates.
	 */
	public function test_choice_turned_off_again_while_opt_in_waits_keeps_rates() {
		$this->wait_for_owner();
		$this->run_request_as( $this->shop_manager );
		$this->save_choice_over_rest( 'yes' );
		$this->save_choice_over_rest( 'no' );

		$this->init_loader_integration( $this->run_request_as( $this->owner ) );

		$this->assertSame( 'no', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 1, $this->count_rates(), 'Automated taxes are off: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * Automated taxes that were on before the terms were reset keep the rates added since,
	 * once the terms are accepted again.
	 */
	public function test_already_on_before_terms_keeps_rates_once_terms_are_accepted() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		$this->wait_for_owner();
		$this->run_request_as( $this->shop_manager );

		$this->init_loader_integration( $this->run_request_as( $this->owner ) );

		$this->assertSame( 1, $this->count_rates(), 'Nothing turned automated taxes on: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
	}
}
