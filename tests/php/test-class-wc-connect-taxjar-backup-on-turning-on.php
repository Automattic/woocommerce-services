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
	 * The note that the rates still need their backup, an option of its own.
	 *
	 * @var string
	 */
	const BACKUP_PENDING = 'wc_connect_automated_taxes_backup_pending';

	/**
	 * A new REST server for each test. WooCommerce 11.4's WC_REST_Unit_Test_Case keeps one per
	 * class, which would keep the routes and settings of the first test's request.
	 *
	 * @var bool
	 */
	protected static $reuse_rest_server = false;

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
	 * A file that a test gives as the uploads folder, so no backup can be written.
	 *
	 * @var string|null
	 */
	private $not_a_folder;

	/**
	 * Whether add_rate_after_rates_are_cleared() has added its rate.
	 *
	 * @var bool
	 */
	private $rate_added_after_clear = false;

	/**
	 * The request run_requests_together() runs inside the first one, until it starts.
	 *
	 * @var callable|null
	 */
	private $second_request;

	/**
	 * The first request's query that starts the second request.
	 *
	 * @var string
	 */
	private $second_request_starts_at = '';

	/**
	 * Whether the second request of run_requests_together() is running.
	 *
	 * @var bool
	 */
	private $in_second_request = false;

	/**
	 * The second request's own database connection, for its database locks.
	 *
	 * @var wpdb|null
	 */
	private $second_session;

	/**
	 * Queries recorded by lock_queries_on_a_database_that_cannot_lock() and
	 * record_lock_and_option_reload_queries().
	 *
	 * @var string[]
	 */
	private $lock_queries = array();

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
		require_once $classes . 'class-wc-connect-help-view.php';
	}

	/**
	 * A US store with core taxes on, automated taxes off, one manual rate and no backups.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'woocommerce_default_country', 'woocommerce_calc_taxes', self::AUTOMATED_TAXES, WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, self::OPT_IN, self::BACKUP_PENDING, 'wc_connect_options' ) as $option ) {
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

		if ( $this->not_a_folder ) {
			wp_delete_file( $this->not_a_folder );
			$this->not_a_folder = null;
		}

		if ( $this->second_session ) {
			$this->second_session->close();
			$this->second_session = null;
		}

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
	 * @param WC_Connect_Logger|null $logger Logger, or null for a mock that expects nothing.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function init_integration( $logger = null ) {
		$integration = $this->new_integration( $logger );
		$integration->init();

		return $integration;
	}

	/**
	 * An integration that has not run init() yet.
	 *
	 * @param WC_Connect_Logger|null $logger Logger, or null for a mock that expects nothing.
	 * @return WC_Connect_TaxJar_Integration
	 */
	private function new_integration( $logger = null ) {
		return new WC_Connect_TaxJar_Integration(
			$this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock(),
			$logger ? $logger : $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock(),
			'https://example.com',
			$this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock()
		);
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
	 * How the automated taxes choice is saved once the terms are accepted.
	 *
	 * @return array
	 */
	public function provide_save() {
		return array(
			'settings page'                => array( 'settings_page' ),
			'REST settings API (tax task)' => array( 'rest' ),
		);
	}

	/**
	 * Save the automated taxes choice.
	 *
	 * @param string $how   rest, settings_page or update_option.
	 * @param string $value Option value.
	 */
	private function save_choice( $how, $value ) {
		if ( 'rest' === $how ) {
			$this->save_choice_over_rest( $value );
		} elseif ( 'settings_page' === $how ) {
			$this->save_choice_from_settings_page( $value );
		} else {
			update_option( self::AUTOMATED_TAXES, $value );
		}
	}

	/**
	 * Once the terms are accepted, turning automated taxes on backs up and clears the rates: on
	 * the settings page, and through the REST settings API, which WooCommerce's tax task uses.
	 *
	 * @dataProvider provide_save
	 *
	 * @param string $how rest or settings_page.
	 */
	public function test_turning_on_backs_up_and_clears_rates( $how ) {
		wp_set_current_user( $this->owner );
		$this->init_integration();

		$this->save_choice( $how, 'yes' );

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
	 * terms are accepted. A request whose terms are not accepted does not run it.
	 *
	 * @param WC_Connect_Loader $loader Loader that ran pre_wc_init().
	 */
	private function init_loader_integration( $loader ) {
		if ( false === has_action( 'woocommerce_init', array( $loader, 'after_wc_init' ) ) ) {
			return;
		}

		$property = new ReflectionProperty( $loader, 'taxjar' );
		$property->setAccessible( true );
		$property->getValue( $loader )->init();
	}

	/**
	 * Run a whole request as the given user: pre_wc_init(), then init() when the terms are
	 * accepted.
	 *
	 * @param int $user_id User ID.
	 */
	private function run_full_request_as( $user_id ) {
		$this->init_loader_integration( $this->run_request_as( $user_id ) );
	}

	/**
	 * Whether the terms are accepted in the database, not in this request's cached copy.
	 *
	 * @return bool
	 */
	private function terms_accepted_in_database() {
		global $wpdb;

		$options = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wc_connect_options' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return is_array( $options ) && ! empty( $options['tos_accepted'] );
	}

	/**
	 * Shop manager chooses "Yes please" while the opt-in waits for the owner.
	 */
	private function shop_manager_turns_on_while_opt_in_waits() {
		$this->wait_for_owner();
		$this->run_request_as( $this->shop_manager );
		$this->save_choice_over_rest( 'yes' );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: the choice must be saved.' );
	}

	/**
	 * Give a file as the uploads folder, so the backup cannot be written.
	 *
	 * @param array $uploads wp_upload_dir() values.
	 * @return array
	 */
	public function uploads_in_a_file( $uploads ) {
		$uploads['basedir'] = $this->not_a_folder . '/uploads';

		return $uploads;
	}

	/**
	 * Run init() with the uploads folder not writable, see without_writable_uploads().
	 *
	 * @param WC_Connect_Logger|null $logger Logger.
	 */
	private function init_integration_without_writable_uploads( $logger = null ) {
		$this->without_writable_uploads(
			function () use ( $logger ) {
				$this->init_integration( $logger );
			}
		);
	}

	/**
	 * Run a step with the uploads folder not writable. Writing there fails with PHP warnings,
	 * which this test does not check.
	 *
	 * @param callable $step The step.
	 */
	private function without_writable_uploads( callable $step ) {
		if ( ! $this->not_a_folder ) {
			$this->not_a_folder = wp_tempnam( 'wcs-not-a-folder' );
		}
		add_filter( 'upload_dir', array( $this, 'uploads_in_a_file' ) );
		set_error_handler( '__return_true', E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		try {
			$step();
		} finally {
			restore_error_handler();
			remove_filter( 'upload_dir', array( $this, 'uploads_in_a_file' ) );
		}
	}

	/**
	 * Move the time of the failed backup in the note back, keeping what else the note holds.
	 *
	 * @param int $seconds How long ago the backup failed.
	 */
	private function backup_failed_ago( $seconds ) {
		$note = get_option( self::BACKUP_PENDING );
		$this->assertNotFalse( $note, 'Precondition: the note must be there.' );
		if ( is_array( $note ) ) {
			$note['failed_at'] = time() - $seconds;
		} else {
			$note = time() - $seconds;
		}
		update_option( self::BACKUP_PENDING, $note );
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
	 * do not run yet. The owner's request that accepts the terms keeps them too. The next
	 * request, which starts with the terms accepted, backs them up and clears them.
	 */
	public function test_choice_saved_while_opt_in_waits_backs_up_rates_once_terms_are_accepted() {
		$this->shop_manager_turns_on_while_opt_in_waits();
		$this->assertSame( 1, $this->count_rates(), 'Before the terms are accepted the store keeps its rates.' );
		$this->assertCount( 0, $this->backups() );

		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );
		$this->assertCount( 0, $this->backups() );

		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );

		// The next request does not back up again.
		$this->delete_backups();
		$this->add_manual_rate();
		$this->run_full_request_as( $this->owner );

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

		$this->run_full_request_as( $this->owner );
		$this->run_full_request_as( 0 );

		$this->assertSame( 'no', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 1, $this->count_rates(), 'Automated taxes are off: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * A store that saved "yes" through the tax task before the terms were accepted, on 3.7.8,
	 * which stored no note. Automated taxes are on while the setup opt-in waits, so its rates
	 * are backed up and cleared once the terms are accepted.
	 */
	public function test_store_that_saved_yes_before_terms_on_3_7_8_backs_up_rates_once_terms_are_accepted() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		$this->wait_for_owner();
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Precondition: 3.7.8 stored no note.' );

		$this->run_request_as( $this->shop_manager );
		$this->run_full_request_as( $this->owner );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );

		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * The same 3.7.8 store, when the first request after the update is the owner's, which
	 * accepts the terms.
	 */
	public function test_store_that_saved_yes_before_terms_on_3_7_8_backs_up_rates_when_the_owner_comes_first() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		$this->wait_for_owner();

		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );

		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * The old setup wizard's choice on a store whose setup opt-in waits: the owner's request that
	 * accepts the terms turns automated taxes on but keeps the rates. The next request, which
	 * starts with the terms accepted, backs them up and clears them, as for the tax task's choice.
	 */
	public function test_setup_wizard_choice_on_the_request_that_accepts_the_terms_keeps_rates_until_the_next_request() {
		update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
		$this->wait_for_owner();

		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'The wizard choice must turn automated taxes on.' );
		$this->assertFalse( get_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME ) );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );
		$this->assertCount( 0, $this->backups() );

		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * The old setup wizard's choice, when the terms the owner's request accepted are lost before
	 * the next request: automated taxes do not run, so the rates stay and the note waits for the
	 * terms.
	 */
	public function test_setup_wizard_choice_keeps_rates_when_the_terms_acceptance_does_not_stick() {
		update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
		$this->wait_for_owner();
		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );

		WC_Connect_Options::update_option( 'tos_accepted', false );
		$this->run_full_request_as( 0 );
		$this->run_full_request_as( $this->owner );

		$this->assertSame( 1, $this->count_rates(), 'The terms are not accepted: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'The note must wait for the terms.' );
	}

	/**
	 * Ways to turn automated taxes on during the owner's request that accepts the terms.
	 *
	 * @return array
	 */
	public function provide_save_on_the_request_that_accepts_the_terms() {
		return array(
			'REST settings API (tax task)'   => array( 'rest' ),
			'settings page'                  => array( 'settings_page' ),
			'update_option() outside saving' => array( 'update_option' ),
		);
	}

	/**
	 * Run the owner's request that accepts the terms from the setup opt-in, and turn automated
	 * taxes on during it.
	 *
	 * @param string $how rest, settings_page or update_option.
	 */
	private function turn_on_during_the_request_that_accepts_the_terms( $how ) {
		$this->wait_for_owner();
		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );

		$this->save_choice( $how, 'yes' );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: the choice must be saved.' );
	}

	/**
	 * Automated taxes turned on during the owner's request that accepts the terms, for example the
	 * tax task's REST save from a tab opened before: that request keeps the rates. The next
	 * request, which starts with the terms accepted, backs them up and clears them.
	 *
	 * @dataProvider provide_save_on_the_request_that_accepts_the_terms
	 *
	 * @param string $how rest, settings_page or update_option.
	 */
	public function test_choice_saved_on_the_request_that_accepts_the_terms_keeps_rates_until_the_next_request( $how ) {
		$this->turn_on_during_the_request_that_accepts_the_terms( $how );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'The request that accepts the terms must leave the note.' );

		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * Automated taxes turned on during the owner's request that accepts the terms, when that
	 * acceptance is lost before the next request: automated taxes do not run, so the rates stay
	 * and the note waits for the terms.
	 *
	 * @dataProvider provide_save_on_the_request_that_accepts_the_terms
	 *
	 * @param string $how rest, settings_page or update_option.
	 */
	public function test_choice_saved_on_the_request_that_accepts_the_terms_keeps_rates_when_the_acceptance_does_not_stick( $how ) {
		$this->turn_on_during_the_request_that_accepts_the_terms( $how );

		WC_Connect_Options::update_option( 'tos_accepted', false );
		$this->run_full_request_as( 0 );
		$this->run_full_request_as( $this->owner );

		$this->assertSame( 1, $this->count_rates(), 'The terms are not accepted: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'The note must wait for the terms.' );
	}

	/**
	 * Automated taxes turned on and off again during the owner's request that accepts the terms:
	 * no note is left, and the rates stay.
	 */
	public function test_choice_turned_off_again_on_the_request_that_accepts_the_terms_keeps_rates() {
		$this->turn_on_during_the_request_that_accepts_the_terms( 'rest' );
		$this->save_choice_over_rest( 'no' );

		$this->run_full_request_as( 0 );

		$this->assertSame( 1, $this->count_rates(), 'Automated taxes are off: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Turning automated taxes off must drop the note.' );
	}

	/**
	 * Automated taxes on while the terms are not accepted and no setup opt-in waits: no note,
	 * so nothing is backed up once the terms are accepted another way.
	 */
	public function test_already_on_without_opt_in_gets_no_note() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		$this->wait_for_owner();
		delete_option( self::OPT_IN );

		$this->run_full_request_as( $this->shop_manager );
		$this->run_full_request_as( $this->owner );

		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Without a waiting opt-in there must be no note.' );
		$this->assertSame( 1, $this->count_rates() );
	}

	/**
	 * Saving "no" while automated taxes are off keeps the rates.
	 *
	 * @dataProvider provide_save
	 *
	 * @param string $how rest or settings_page.
	 */
	public function test_save_of_off_while_off_keeps_rates( $how ) {
		wp_set_current_user( $this->owner );
		$this->init_integration();

		$this->save_choice( $how, 'no' );

		$this->assertSame( 'no', get_option( self::AUTOMATED_TAXES ) );
		$this->assertSame( 1, $this->count_rates(), 'Automated taxes stay off: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * A store that never saved the automated taxes option: the tax task's "Yes please" before the
	 * terms are accepted adds it, and the rates are backed up once the terms are accepted.
	 */
	public function test_choice_added_while_opt_in_waits_backs_up_rates_once_terms_are_accepted() {
		delete_option( self::AUTOMATED_TAXES );
		$this->shop_manager_turns_on_while_opt_in_waits();

		$this->run_full_request_as( $this->owner );
		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * Two owner requests overlap as the terms get accepted. The first stores the acceptance. The
	 * second read the options before that, so its own write of the same value changes no row,
	 * and its cached copy still says the terms are not accepted. That request must not write
	 * that copy back, and must not clear the rates.
	 */
	public function test_overlapping_owner_request_keeps_the_terms_accepted_and_the_rates() {
		global $wpdb;

		$this->shop_manager_turns_on_while_opt_in_waits();

		// The second request has read the options. Then the first one stores the acceptance.
		$options = get_option( 'wc_connect_options' );
		$this->assertEmpty( $options['tos_accepted'], 'Precondition: the second request has read the terms as not accepted.' );
		$options['tos_accepted'] = true;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $options ) ), array( 'option_name' => 'wc_connect_options' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->run_full_request_as( $this->owner );

		$this->assertTrue( $this->terms_accepted_in_database(), 'The terms must stay accepted.' );
		$this->assertSame( 1, $this->count_rates(), 'The request that accepts the terms must keep the rates.' );
		$this->assertCount( 0, $this->backups() );
	}

	/**
	 * The terms accepted by the owner's request are lost before the next request (another
	 * request overwrote them). Automated taxes do not run then, so the rates stay, and the
	 * note waits for the terms.
	 */
	public function test_rates_stay_when_the_terms_acceptance_does_not_stick() {
		$this->shop_manager_turns_on_while_opt_in_waits();
		$this->run_full_request_as( $this->owner );
		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Precondition: the owner request must accept the terms.' );

		WC_Connect_Options::update_option( 'tos_accepted', false );
		$this->run_full_request_as( 0 );
		$this->run_full_request_as( $this->owner );

		$this->assertSame( 1, $this->count_rates(), 'The terms are not accepted: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'The note must wait for the terms.' );
	}

	/**
	 * Dropping the note after the backup does not write wc_connect_options, so it cannot write
	 * back a copy of the terms that another request changed.
	 */
	public function test_dropping_the_note_does_not_write_wc_connect_options() {
		$this->shop_manager_turns_on_while_opt_in_waits();
		$this->run_full_request_as( $this->owner );

		$writes = 0;
		$count  = function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_wc_connect_options', $count );
		$this->run_full_request_as( 0 );
		remove_filter( 'pre_update_option_wc_connect_options', $count );

		$this->assertSame( 0, $this->count_rates(), 'Precondition: the rates must be backed up and cleared.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Precondition: the note must be dropped.' );
		$this->assertSame( 0, $writes, 'wc_connect_options must not be written.' );
	}

	/**
	 * When the backup cannot be written, the rates are kept, the failure is logged and the note
	 * stays. The backup is tried again an hour later, not on every request.
	 */
	public function test_failed_backup_keeps_rates_and_is_tried_again_an_hour_later() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->once() )->method( 'log' )->with( $this->stringContains( 'could not be backed up' ), 'WCS Tax', true );
		$this->init_integration_without_writable_uploads( $logger );

		$this->assertSame( 1, $this->count_rates(), 'Without a backup the rates must stay.' );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'The note must stay, so the backup is tried again.' );

		// The folder is writable again, but within the hour nothing is tried.
		$this->init_integration();
		$this->assertSame( 1, $this->count_rates(), 'The backup must not be tried again within the hour.' );
		$this->assertCount( 0, $this->backups() );

		$this->backup_failed_ago( HOUR_IN_SECONDS - MINUTE_IN_SECONDS );
		$this->init_integration();
		$this->assertSame( 1, $this->count_rates(), 'The backup must not be tried again a minute before the hour is up.' );
		$this->assertCount( 0, $this->backups() );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertSame( 0, $this->count_rates(), 'An hour later the rates must be backed up and cleared.' );
		$this->assertCount( 1, $this->backups() );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * A failed backup, then the merchant turns automated taxes off before the next try: the
	 * rates stay and the note is dropped.
	 */
	public function test_note_of_a_failed_backup_is_dropped_when_automated_taxes_are_turned_off() {
		update_option( self::AUTOMATED_TAXES, 'no' );
		update_option( self::BACKUP_PENDING, time() - HOUR_IN_SECONDS - 1 );

		$this->init_integration();

		$this->assertSame( 1, $this->count_rates(), 'Automated taxes are off: the rate must stay.' );
		$this->assertCount( 0, $this->backups() );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped.' );
	}

	/**
	 * Make the TRUNCATE of the tax rate tables fail, as for a database user without DROP.
	 * Runs before delete_instead_of_truncate(), which keeps the table name it is given.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function fail_truncate( $query ) {
		return preg_replace( '/^(TRUNCATE\s+\S+)/i', '$1_missing', $query );
	}

	/**
	 * The CSV is written but the rates cannot be cleared: that is what is logged, the note is
	 * dropped, and no other CSV is written later.
	 */
	public function test_backup_whose_rates_cannot_be_cleared_is_logged_once_and_not_repeated() {
		global $wpdb;

		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->once() )->method( 'log' )->with( $this->stringContains( 'could not be cleared' ), 'WCS Tax', true );

		add_filter( 'query', array( $this, 'fail_truncate' ), 9 );
		$suppress = $wpdb->suppress_errors( true );
		try {
			$this->init_integration( $logger );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', array( $this, 'fail_truncate' ), 9 );
		}

		$this->assertCount( 1, $this->backups(), 'Precondition: the CSV must be written.' );
		$this->assertSame( 1, $this->count_rates(), 'Precondition: the rates must not be cleared.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The rates are backed up: the note must be dropped.' );

		$this->init_integration();
		$this->assertCount( 1, $this->backups(), 'No other CSV must be written.' );
	}

	/**
	 * Add a rate right after the rate table was cleared, as a tax lookup on another request can.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function add_rate_after_rates_are_cleared( $query ) {
		global $wpdb;

		// Once, and without removing this filter while the query filters run: that could skip
		// delete_instead_of_truncate(), and a real TRUNCATE commits the test's transaction.
		if ( ! $this->rate_added_after_clear && 0 === stripos( $query, 'TRUNCATE ' . $wpdb->prefix . 'woocommerce_tax_rate_locations' ) ) {
			$this->rate_added_after_clear = true;
			$this->add_manual_rate();
		}

		return $query;
	}

	/**
	 * A rate written by another request between the clear and the end of the backup does not
	 * make the backup count as failed.
	 */
	public function test_rate_added_right_after_the_clear_does_not_count_as_a_failed_backup() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );

		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->never() )->method( 'log' );

		add_filter( 'query', array( $this, 'add_rate_after_rates_are_cleared' ), 9 );
		try {
			$this->init_integration( $logger );
		} finally {
			remove_filter( 'query', array( $this, 'add_rate_after_rates_are_cleared' ), 9 );
		}

		$this->assertSame( 1, $this->count_rates(), 'Precondition: the rate added after the clear must be there.' );
		$this->assertCount( 1, $this->backups() );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The rates were backed up: the note must be dropped.' );
	}

	/**
	 * How a store that has no waiting setup opt-in saves the automated taxes option before the
	 * terms are accepted, for example with wp option update.
	 *
	 * @return array
	 */
	public function provide_option_before_the_save() {
		return array(
			'option never saved' => array( false ),
			'option saved as no' => array( 'no' ),
		);
	}

	/**
	 * Automated taxes turned on outside the settings sanitizer while the terms are not accepted
	 * and no setup opt-in waits: the rates are backed up once the terms are accepted, for example
	 * through the plugin's own terms notice.
	 *
	 * @dataProvider provide_option_before_the_save
	 *
	 * @param string|false $before The option before the save, false when it does not exist.
	 */
	public function test_choice_saved_before_terms_without_opt_in_backs_up_rates_once_terms_are_accepted( $before ) {
		if ( false === $before ) {
			delete_option( self::AUTOMATED_TAXES );
		} else {
			update_option( self::AUTOMATED_TAXES, $before );
		}
		WCS_Test_Jetpack_Connection::connect( $this->owner );
		update_option( 'wc_connect_options', array( 'tos_accepted' => false ) );
		delete_option( self::OPT_IN );

		$this->run_full_request_as( $this->owner );
		update_option( self::AUTOMATED_TAXES, 'yes' );
		$this->assertSame( 1, $this->count_rates(), 'Before the terms are accepted the store keeps its rates.' );

		WC_Connect_Options::update_option( 'tos_accepted', true );
		$this->run_full_request_as( 0 );

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared once automated taxes run.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
	}

	/**
	 * While the opt-in waits, the check for automated taxes that are already on reads only
	 * autoloaded options, so it adds no query when the option was never saved.
	 */
	public function test_check_while_opt_in_waits_runs_no_query_when_the_option_was_never_saved() {
		global $wpdb;

		delete_option( self::AUTOMATED_TAXES );
		$this->wait_for_owner();
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Precondition: no note.' );
		$integration = $this->new_integration();
		wp_load_alloptions();
		wp_cache_delete( 'notoptions', 'options' );

		$queries = $wpdb->num_queries;
		$integration->remember_automated_taxes_on_while_opt_in_waits();

		$this->assertSame( $queries, $wpdb->num_queries, 'The check must not query the database.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ) );
	}

	/**
	 * A rate the merchant adds after a failed backup is kept by the retry, as a save while
	 * automated taxes are already on keeps rates added since, and is still charged. The CSV
	 * holds both rates; only the rates there at the failed try are cleared.
	 */
	public function test_retry_keeps_a_rate_added_after_the_failed_backup() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->init_integration_without_writable_uploads();
		$this->assertSame( 1, $this->count_rates(), 'Precondition: the backup must fail and keep the rate.' );

		$ny_rate = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.8750',
				'tax_rate_name'     => 'Manual NY',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertCount( 1, $this->backups(), 'The retry must write the CSV.' );
		$csv = file_get_contents( $this->backups()[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Manual CA', $csv, 'The CSV must hold the rate there at the failed try.' );
		$this->assertStringContainsString( 'Manual NY', $csv, 'The CSV must hold the whole table.' );
		$this->assertSame( 1, $this->count_rates(), 'Only the rate there at the failed try must be cleared.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );

		$rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'NY',
				'postcode'  => '10001',
				'city'      => 'New York',
				'tax_class' => '',
			)
		);
		$this->assertArrayHasKey( $ny_rate, $rates, 'The NY rate must still be charged.' );
		$ca_rates = WC_Tax::find_rates(
			array(
				'country'   => 'US',
				'state'     => 'CA',
				'postcode'  => '94105',
				'city'      => 'San Francisco',
				'tax_class' => '',
			)
		);
		$this->assertSame( array(), $ca_rates, 'The CA rate must be cleared.' );
	}

	/**
	 * Clearing the rates forgets the addresses matched to the tax areas' sets and a merge
	 * stopped part way, as the rows go: on the settings page's backup, which empties the
	 * table, and on the retry, which clears only the rates there at the failed try.
	 */
	public function test_clearing_the_rates_forgets_the_tax_area_matches() {
		$lookup = \Automattic\WCServices\Tax\TaxAreaLookup::GENERATION_OPTION;
		$merge  = \Automattic\WCServices\Tax\TaxAreaRates::MERGE_RUN_OPTION;

		update_option( $lookup, 'before', false );
		update_option( $merge, array( 'run' => 'stopped' ), false );
		$this->init_integration();
		$this->save_choice_from_settings_page( 'yes' );

		$this->assertSame( 0, $this->count_rates(), 'Precondition: the settings page must clear the rates.' );
		$this->assertNotSame( 'before', get_option( $lookup ), 'The settings page\'s backup must forget the matches.' );
		$this->assertFalse( get_option( $merge ), 'The settings page\'s backup must drop the stopped merge.' );

		$this->delete_backups();
		$this->add_manual_rate();
		$this->add_tax_area_set_row();
		update_option( self::BACKUP_PENDING, 0 );
		$this->init_integration_without_writable_uploads();
		$this->assertIsArray( get_option( self::BACKUP_PENDING ), 'Precondition: the backup must fail.' );
		$this->add_manual_rate();
		update_option( $lookup, 'before', false );
		update_option( $merge, array( 'run' => 'stopped' ), false );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertSame( 1, $this->count_rates(), 'Precondition: the retry must clear only the rates there at the failed try.' );
		$this->assertNotSame( 'before', get_option( $lookup ), 'The retry clears a tax area\'s set: it must forget the matches.' );
		$this->assertFalse( get_option( $merge ), 'The retry must drop the stopped merge.' );
	}

	/**
	 * Clearing the rates drops a stopped merge by the option's name, so it does so also on a
	 * request served mid-update that does not load TaxAreaRates. That request cannot be made
	 * here (a loaded class cannot be unloaded), so this pins the name to the class's.
	 */
	public function test_merge_run_option_name_matches_tax_area_rates() {
		$name = new ReflectionClassConstant( 'WC_Connect_TaxJar_Integration', 'TAX_AREA_MERGE_RUN_OPTION' );

		$this->assertSame( \Automattic\WCServices\Tax\TaxAreaRates::MERGE_RUN_OPTION, $name->getValue() );
	}

	/**
	 * Turning automated taxes on through the REST settings API, as WooCommerce's tax task does,
	 * empties the rate table with no tax rate hook: the damaged rows notice (WOOTAX-371) drops
	 * its stored result and dismissed rows, so it lists no deleted row.
	 */
	public function test_turning_on_over_rest_resets_the_damaged_rows_notice() {
		$damaged = $this->add_damaged_rate();
		$notice  = new \Automattic\WCServices\Tax\DamagedRatesNotice();
		wp_set_current_user( $this->owner );
		$this->init_integration();
		$this->assertSame( array( $damaged ), $this->damaged_ids( $notice ), 'Precondition: the notice must list the damaged rate.' );
		$notice->dismiss();

		$this->save_choice( 'rest', 'yes' );

		$this->assertSame( 0, $this->count_rates(), 'Precondition: turning on must clear the rates.' );
		$this->assertSame( array(), $notice->get_damaged_rows(), 'The notice must list no deleted row.' );
		$stored = get_option( \Automattic\WCServices\Tax\DamagedRatesNotice::OPTION_NAME, array() );
		$this->assertSame( array(), $stored['dismissed'] ?? array(), 'The dismissed rows must be dropped: the row IDs start again from 1.' );
	}

	/**
	 * The retry after a failed backup clears the rates there at the failed try with DELETE,
	 * which fires no tax rate hook: the damaged rows notice (WOOTAX-371) checks the rows again,
	 * so it lists no deleted row.
	 */
	public function test_retry_that_clears_the_rates_checks_the_damaged_rows_notice_again() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$damaged = $this->add_damaged_rate();
		$this->init_integration_without_writable_uploads();
		$this->assertIsArray( get_option( self::BACKUP_PENDING ), 'Precondition: the backup must fail.' );

		$notice = new \Automattic\WCServices\Tax\DamagedRatesNotice();
		$this->assertSame( array( $damaged ), $this->damaged_ids( $notice ), 'Precondition: the notice must list the damaged rate.' );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertSame( 0, $this->count_rates(), 'Precondition: the retry must clear the rates there at the failed try.' );
		$this->assertSame( array(), $notice->get_damaged_rows(), 'The notice must list no deleted row.' );
	}

	/**
	 * Add a rate as a lookup before 3.7.1 could leave it: a rate for the whole state, renamed
	 * after one town's tax and set to its 0% (WOOTAX-342).
	 *
	 * @return int Tax rate ID.
	 */
	private function add_damaged_rate() {
		return (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'MI',
				'tax_rate'          => '0.0000',
				'tax_rate_name'     => 'WAYNE DETROIT : City Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * IDs of the rows the damaged rows notice lists, which stores its result.
	 *
	 * @param \Automattic\WCServices\Tax\DamagedRatesNotice $notice The notice.
	 * @return int[]
	 */
	private function damaged_ids( $notice ) {
		return array_map( 'intval', wp_list_pluck( $notice->get_damaged_rows(), 'id' ) );
	}

	/**
	 * A retry that clears only the store's own rates keeps the addresses matched to the tax
	 * areas' sets a lookup saved after the failed try: their rows stay, and still tax those
	 * addresses when the tax service does not answer.
	 */
	public function test_retry_that_clears_no_tax_area_set_keeps_the_matches() {
		$lookup = \Automattic\WCServices\Tax\TaxAreaLookup::GENERATION_OPTION;

		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->init_integration_without_writable_uploads();
		$this->assertIsArray( get_option( self::BACKUP_PENDING ), 'Precondition: the backup must fail.' );
		$set_row = $this->add_tax_area_set_row();
		update_option( $lookup, 'before', false );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertCount( 1, $this->backups(), 'Precondition: the retry must write the CSV.' );
		$this->assertSame( 1, $this->count_rates(), 'Precondition: only the manual rate must be cleared.' );
		$this->assertNotNull( WC_Tax::_get_tax_rate( $set_row ), 'Precondition: the set\'s row must stay.' );
		$this->assertSame( 'before', get_option( $lookup ), 'The set\'s rows stay: its matches must be kept.' );
	}

	/**
	 * Add a row of a tax area's set, as a lookup saves it with rates saved by tax area: named
	 * after its area and tax, limited to the area's label as its City, with no postcode.
	 *
	 * @return int Rate ID.
	 */
	private function add_tax_area_set_row() {
		$name = new ReflectionMethod( 'WC_Connect_TaxJar_Integration', 'generate_itemized_tax_rate_name' );
		$name->setAccessible( true );

		$rate_id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '8.8100',
				'tax_rate_name'     => $name->invoke( null, 'state_sales_tax_rate', 'US', array( 'county' => 'DENVER' ) ),
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_cities( $rate_id, 'DENVER' );

		return $rate_id;
	}

	/**
	 * Give the store's rate postcodes, so a backup that loses them shows.
	 */
	private function add_postcodes_to_the_manual_rate() {
		$this->clear_rates();
		WC_Tax::_update_tax_rate_postcodes( $this->add_manual_rate(), '90210; 90211' );
	}

	/**
	 * Run a request, and inside it, at its first query that matches the given pattern, run a
	 * second request whole, as two requests that start together do: both read their options
	 * before either backs up.
	 *
	 * @param callable $first     The first request.
	 * @param callable $second    The second request.
	 * @param string   $starts_at Pattern of the first request's query that starts the second.
	 */
	private function run_requests_together( callable $first, callable $second, $starts_at ) {
		$this->second_request           = $second;
		$this->second_request_starts_at = $starts_at;
		add_filter( 'query', array( $this, 'lock_queries_of_second_request_on_its_own_session' ), 7 );
		add_filter( 'query', array( $this, 'run_second_request' ), 8 );
		try {
			$first();
		} finally {
			remove_filter( 'query', array( $this, 'run_second_request' ), 8 );
			remove_filter( 'query', array( $this, 'lock_queries_of_second_request_on_its_own_session' ), 7 );
		}

		$this->assertNull( $this->second_request, 'Precondition: the second request must have run inside the first.' );
	}

	/**
	 * Run the second request of run_requests_together() at the first request's query that
	 * starts it.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function run_second_request( $query ) {
		if ( $this->second_request && ! $this->in_second_request && preg_match( $this->second_request_starts_at, $query ) ) {
			$request              = $this->second_request;
			$this->second_request = null;

			$this->in_second_request = true;
			try {
				$request();
			} finally {
				$this->in_second_request = false;
			}
		}

		return $query;
	}

	/**
	 * Database locks belong to a connection, and each request has its own. The second request
	 * of run_requests_together() runs on this test's connection, so its lock queries run on a
	 * connection of its own.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function lock_queries_of_second_request_on_its_own_session( $query ) {
		if ( ! $this->in_second_request || ! preg_match( '/^\s*SELECT\s+(GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK)\s*\(/i', $query ) ) {
			return $query;
		}

		if ( ! $this->second_session ) {
			$this->second_session = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		}

		// The second connection's own query runs through this filter too.
		$this->in_second_request = false;
		try {
			$result = $this->second_session->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query was prepared by the code under test.
		} finally {
			$this->in_second_request = true;
		}

		return null === $result ? 'SELECT NULL' : 'SELECT ' . (int) $result;
	}

	/**
	 * Assert that there is one backup and that it holds the manual rate with its postcodes.
	 *
	 * @param string $message Message.
	 */
	private function assert_one_full_backup( $message ) {
		$this->assertCount( 1, $this->backups(), $message . ' There must be one backup.' );
		$csv = file_get_contents( $this->backups()[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'Manual CA', $csv, $message . ' The backup must hold the rate.' );
		$this->assertStringContainsString( '90210; 90211', $csv, $message . ' The backup must hold the rate\'s postcodes.' );
	}

	/**
	 * Two requests that start together both find the note. One backs up and clears the rates,
	 * and the other does not back them up again: reading the rates before the first request
	 * cleared them and their postcodes after, it would write a CSV that charges the rate
	 * statewide, over the first one when both land in the same second.
	 */
	public function test_two_requests_that_find_the_note_together_leave_one_full_backup() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->add_postcodes_to_the_manual_rate();

		$this->run_requests_together(
			function () {
				$this->init_integration();
			},
			function () {
				$this->init_integration();
			},
			"/location_type='postcode'/"
		);

		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assert_one_full_backup( 'Two requests together.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * The old setup wizard's choice on two requests that start together: both turn automated
	 * taxes on, and the rates are backed up once, with their postcodes. The request that lost
	 * the lock leaves the note, so the next request backs up what a tax lookup saved in between.
	 * Its CSV, written in the same second as the full one, gets a name of its own and does not
	 * replace the full one.
	 */
	public function test_setup_wizard_choice_on_two_requests_together_leaves_one_full_backup() {
		update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
		$this->add_postcodes_to_the_manual_rate();

		$this->run_requests_together(
			function () {
				$this->init_integration();
			},
			function () {
				$this->init_integration();
			},
			"/location_type='postcode'/"
		);

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: the wizard choice must turn automated taxes on.' );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assert_one_full_backup( 'Two requests together.' );
		$this->assertNotFalse( get_option( self::BACKUP_PENDING ), 'Precondition: the request that lost the lock must leave the note.' );
		$this->add_lookup_rate();

		$this->init_integration();

		$this->assertSame( 0, $this->count_rates(), 'The next request must back up and clear the lookup rate.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'No note must be left.' );
		$csvs = array_map( 'file_get_contents', $this->backups() );
		$full = array_filter(
			$csvs,
			function ( $csv ) {
				return false !== strpos( $csv, 'Manual CA' ) && false !== strpos( $csv, '90210; 90211' );
			}
		);
		$this->assertCount( 1, $full, 'The full backup must stay.' );
		$this->assertCount( 2, $csvs, 'The lookup rate must get a backup of its own.' );
	}

	/**
	 * A request that found the note, but backs up only after another request has backed up and
	 * dropped it, does not back up again. A rate a tax lookup saved in between stays, and the
	 * first CSV is not replaced by one that holds only that rate.
	 */
	public function test_request_that_found_the_note_before_another_backed_up_does_not_back_up_again() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->add_postcodes_to_the_manual_rate();

		$this->run_requests_together(
			function () {
				$this->init_integration();
			},
			function () {
				$this->init_integration();
				$this->assertSame( 0, $this->count_rates(), 'Precondition: the other request must back up and clear the rates.' );
				$this->add_manual_rate();
			},
			'/GET_LOCK/'
		);

		$this->assertSame( 1, $this->count_rates(), 'The rate saved after the backup must stay.' );
		$this->assert_one_full_backup( 'After the other request backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped.' );
	}

	/**
	 * A backup written in the same second as earlier ones gets a name of its own, and every
	 * earlier one stays as it was.
	 */
	public function test_backup_in_the_same_second_as_earlier_ones_keeps_them() {
		$upload_dir = wp_upload_dir();
		$backup_dir = $upload_dir['basedir'] . '/woocommerce_uploads/taxes';
		wp_mkdir_p( $backup_dir );
		$earlier = array();
		$now     = time();
		// The next seconds too, in case the clock ticks before the backup.
		for ( $second = $now; $second <= $now + 2; $second++ ) {
			foreach ( array( '', '-2' ) as $suffix ) {
				$name = 'taxjar-wc_tax_rates-' . gmdate( 'Y-m-d', $second ) . '-' . $second . $suffix;
				$file = $backup_dir . '/' . $name . '-' . wp_hash( $name ) . '.csv';
				file_put_contents( $file, 'earlier backup' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$earlier[] = $file;
			}
		}

		$this->assertTrue( WC_Connect_Functions::backup_existing_tax_rates() );

		foreach ( $earlier as $file ) {
			$this->assertSame( 'earlier backup', file_get_contents( $file ), basename( $file ) . ' must stay as it was.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$new = array_values( array_diff( $this->backups(), $earlier ) );
		$this->assertCount( 1, $new, 'The backup must get a name of its own.' );
		$this->assertStringContainsString( 'Manual CA', file_get_contents( $new[0] ), 'The new backup must hold the rate.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertMatchesRegularExpression( '/-(' . $now . '|' . ( $now + 1 ) . '|' . ( $now + 2 ) . ')-3-[0-9a-f]{32}\.csv$/', $new[0], 'The backup must take the next free number.' );
	}

	/**
	 * The name of a later backup in the same second passes the download's file name check.
	 */
	public function test_download_accepts_the_name_of_a_later_backup_in_the_same_second() {
		$name = 'taxjar-wc_tax_rates-' . gmdate( 'Y-m-d' ) . '-' . time() . '-2';
		wp_set_current_user( $this->owner );
		$help_view = ( new ReflectionClass( 'WC_Connect_Help_View' ) )->newInstanceWithoutConstructor();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The test sets the request.
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wcs_tax_backup_download' );
		$_GET['file']         = $name . '-' . wp_hash( $name ) . '.csv';

		try {
			$help_view->handle_tax_backup_download();
			$this->fail( 'The download of a missing file must stop.' );
		} catch ( WPDieException $e ) {
			// The file does not exist, so a name that passes the check stops at the missing file.
			$this->assertSame( 'File not found.', $e->getMessage() );
		} finally {
			unset( $_REQUEST['_wpnonce'], $_GET['file'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Add a rate as a tax lookup saves it.
	 */
	private function add_lookup_rate() {
		$rate_id = (int) WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CO',
				'tax_rate'          => '8.8100',
				'tax_rate_name'     => 'Lookup CO',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '0',
				'tax_rate_class'    => '',
			)
		);
		WC_Tax::_update_tax_rate_postcodes( $rate_id, '80202' );
	}

	/**
	 * Answer the database lock queries as a database that cannot take the lock does: NULL.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function lock_queries_on_a_database_that_cannot_lock( $query ) {
		if ( ! preg_match( '/^\s*SELECT\s+(GET_LOCK|RELEASE_LOCK)\s*\(/i', $query, $matches ) ) {
			return $query;
		}

		$this->lock_queries[] = strtoupper( $matches[1] );

		return 'SELECT NULL';
	}

	/**
	 * Turning automated taxes on backs up and clears the rates when the database cannot take
	 * the lock (NULL), as it did before the lock, and releases no lock it does not hold.
	 */
	public function test_turning_on_backs_up_when_the_database_cannot_take_the_lock() {
		add_filter( 'query', array( $this, 'lock_queries_on_a_database_that_cannot_lock' ) );
		try {
			$this->init_integration();
			$this->save_choice_from_settings_page( 'yes' );
		} finally {
			remove_filter( 'query', array( $this, 'lock_queries_on_a_database_that_cannot_lock' ) );
		}

		$this->assertSame( array( 'GET_LOCK' ), $this->lock_queries, 'Precondition: the backup must ask for the lock.' );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'No note must be left.' );
	}

	/**
	 * The note's backup runs when the database cannot take the lock (NULL), as it did before the
	 * lock, and releases no lock it does not hold.
	 */
	public function test_note_backs_up_when_the_database_cannot_take_the_lock() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );

		add_filter( 'query', array( $this, 'lock_queries_on_a_database_that_cannot_lock' ) );
		try {
			$this->init_integration();
		} finally {
			remove_filter( 'query', array( $this, 'lock_queries_on_a_database_that_cannot_lock' ) );
		}

		$this->assertSame( array( 'GET_LOCK' ), $this->lock_queries, 'Precondition: the backup must ask for the lock.' );
		$this->assertSame( 0, $this->count_rates(), 'The manual rate must be cleared.' );
		$this->assertCount( 1, $this->backups(), 'The rates must be backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped.' );
	}

	/**
	 * A request that found the note reads it again from the database once it holds the lock.
	 * Each request has its own copy of the options, so the copy it read at its start still holds
	 * the note another request dropped since.
	 */
	public function test_request_that_found_the_note_reads_it_again_from_the_database() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->add_postcodes_to_the_manual_rate();

		$this->run_requests_together(
			function () {
				$this->init_integration();
			},
			function () {
				$first_request_options    = wp_cache_get( 'alloptions', 'options' );
				$first_request_notoptions = wp_cache_get( 'notoptions', 'options' );
				$this->assertArrayHasKey( self::BACKUP_PENDING, $first_request_options, 'Precondition: the first request must have read the note.' );

				$this->init_integration();
				$this->assertSame( 0, $this->count_rates(), 'Precondition: the other request must back up and clear the rates.' );
				$this->add_manual_rate();

				wp_cache_set( 'alloptions', $first_request_options, 'options' );
				wp_cache_set( 'notoptions', $first_request_notoptions, 'options' );
			},
			'/GET_LOCK/'
		);

		$this->assertSame( 1, $this->count_rates(), 'The rate saved after the backup must stay.' );
		$this->assert_one_full_backup( 'After the other request backed up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped.' );
	}

	/**
	 * A retry an hour after a failed backup that cannot write the CSV either keeps the rates,
	 * logs the failure and keeps the note with the rates of the first failed try.
	 */
	public function test_retry_that_cannot_write_the_backup_keeps_the_rates() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->init_integration_without_writable_uploads();
		$note = get_option( self::BACKUP_PENDING );
		$this->assertIsArray( $note, 'Precondition: the first try must fail.' );
		$this->assertArrayHasKey( 'max_rate_id', $note, 'Precondition: the note must hold the rates of the failed try.' );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->once() )->method( 'log' )->with( $this->stringContains( 'could not be backed up' ), 'WCS Tax', true );
		$this->init_integration_without_writable_uploads( $logger );

		$this->assertSame( 1, $this->count_rates(), 'Without a backup the retry must keep the rates.' );
		$this->assertCount( 0, $this->backups() );
		$retry_note = get_option( self::BACKUP_PENDING );
		$this->assertIsArray( $retry_note, 'The note must stay, so the backup is tried again.' );
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, $retry_note['failed_at'], 'The next try must wait an hour from this one.' );
		$this->assertSame( $note['max_rate_id'], $retry_note['max_rate_id'], 'The note must keep the rates of the first failed try.' );
	}

	/**
	 * How automated taxes are turned on once the terms are accepted.
	 *
	 * @return array
	 */
	public function provide_turning_on() {
		return array(
			'settings page'                => array( 'settings_page' ),
			'REST settings API (tax task)' => array( 'rest' ),
			'old setup wizard choice'      => array( 'setup_wizard' ),
		);
	}

	/**
	 * Turning automated taxes on when the backup cannot be written keeps the rates, logs the
	 * failure and tries the backup again an hour later, as the note's backup does.
	 *
	 * @dataProvider provide_turning_on
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	public function test_failed_backup_on_turning_on_is_logged_and_tried_again_an_hour_later( $how ) {
		wp_set_current_user( $this->owner );
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->once() )->method( 'log' )->with( $this->stringContains( 'could not be backed up' ), 'WCS Tax', true );

		if ( 'setup_wizard' === $how ) {
			update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
			$this->init_integration_without_writable_uploads( $logger );
		} else {
			$this->init_integration( $logger );
			$this->without_writable_uploads(
				function () use ( $how ) {
					$this->save_choice( $how, 'yes' );
				}
			);
		}

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: automated taxes must be on.' );
		$this->assertSame( 1, $this->count_rates(), 'Without a backup the rates must stay.' );
		$this->assertCount( 0, $this->backups() );
		$note = get_option( self::BACKUP_PENDING );
		$this->assertIsArray( $note, 'The failure must be noted, so the backup is tried again.' );
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, $note['failed_at'], 'The next try must wait an hour from this one.' );

		$this->init_integration();
		$this->assertSame( 1, $this->count_rates(), 'The backup must not be tried again within the hour.' );
		$this->assertCount( 0, $this->backups() );

		$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		$this->init_integration();

		$this->assertSame( 0, $this->count_rates(), 'An hour later the rates must be backed up and cleared.' );
		$this->assertCount( 1, $this->backups() );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The note must be dropped after the backup.' );
	}

	/**
	 * Turning automated taxes on in a store without tax rates has nothing to back up: it writes
	 * no CSV, leaves no note of a failed backup and logs nothing.
	 *
	 * @dataProvider provide_turning_on
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	public function test_turning_on_without_rates_leaves_no_failed_backup( $how ) {
		wp_set_current_user( $this->owner );
		$this->clear_rates();
		$logger = $this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock();
		$logger->expects( $this->never() )->method( 'log' );

		if ( 'setup_wizard' === $how ) {
			update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
			$this->init_integration( $logger );
		} else {
			$this->init_integration( $logger );
			$this->save_choice( $how, 'yes' );
		}

		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Precondition: automated taxes must be on.' );
		$this->assertCount( 0, $this->backups(), 'There are no rates to back up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'No failed backup must be noted.' );
	}

	/**
	 * Leave the note of a backup that just failed, then turn core taxes off, so the next save of
	 * automated taxes counts as turning them on.
	 *
	 * @return int Highest rate ID the note holds.
	 */
	private function failed_backup_then_core_taxes_off() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option( self::BACKUP_PENDING, 0 );
		$this->init_integration_without_writable_uploads();
		$note = get_option( self::BACKUP_PENDING );
		$this->assertIsArray( $note, 'Precondition: the first try must fail.' );
		$this->assertArrayHasKey( 'max_rate_id', $note, 'Precondition: the note must hold the rates of the failed try.' );
		$this->assertSame( 1, $this->count_rates(), 'Precondition: the failed try must keep the rate.' );

		update_option( 'woocommerce_calc_taxes', 'no' );

		return (int) $note['max_rate_id'];
	}

	/**
	 * Turn automated taxes on while core taxes are off, so is_enabled() is false and the rates
	 * are backed up again.
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	private function turn_on_while_core_taxes_are_off( $how ) {
		wp_set_current_user( $this->owner );
		if ( 'setup_wizard' === $how ) {
			update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
			$this->init_integration();
		} else {
			$this->init_integration();
			$this->save_choice( $how, 'yes' );
		}
	}

	/**
	 * Add a rate under the given ID, as a rate added after a TRUNCATE gets the IDs from 1 again.
	 * The tests empty the tables with DELETE, which keeps counting, so the ID is set here.
	 *
	 * @param int $rate_id Rate ID.
	 */
	private function add_rate_with_id( $rate_id ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'woocommerce_tax_rates',
			array(
				'tax_rate_id'       => $rate_id,
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'NY',
				'tax_rate'          => '8.8750',
				'tax_rate_name'     => 'Manual NY',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );
	}

	/**
	 * A backup that is written on turning on drops the note of an earlier failed try. Its retry
	 * would clear the rates up to the noted ID, and after the TRUNCATE the rates added since get
	 * those IDs again (WOOTAX-523).
	 *
	 * @dataProvider provide_turning_on
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	public function test_backup_on_turning_on_drops_the_note_of_an_earlier_failed_backup( $how ) {
		$max_rate_id = $this->failed_backup_then_core_taxes_off();

		$this->turn_on_while_core_taxes_are_off( $how );

		$this->assertSame( 0, $this->count_rates(), 'Precondition: turning on must clear the rates.' );
		$this->assertCount( 1, $this->backups(), 'Precondition: turning on must back up the rates.' );

		// An hour after the failed try, a note left behind is tried again.
		if ( false !== get_option( self::BACKUP_PENDING ) ) {
			$this->backup_failed_ago( HOUR_IN_SECONDS + 1 );
		}
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->add_rate_with_id( $max_rate_id );
		$this->init_integration();

		$this->assertSame( 1, $this->count_rates(), 'A rate added after the backup must stay.' );
		$this->assertCount( 1, $this->backups(), 'Nothing must be backed up again.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'The backup must drop the note of the earlier failed try.' );
	}

	/**
	 * Turning on with no rates left drops the note of an earlier failed try too: there is
	 * nothing to back up, and its retry would clear rates added later under the noted IDs.
	 *
	 * @dataProvider provide_turning_on
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	public function test_turning_on_without_rates_drops_the_note_of_an_earlier_failed_backup( $how ) {
		$this->failed_backup_then_core_taxes_off();
		$this->clear_rates();

		$this->turn_on_while_core_taxes_are_off( $how );

		$this->assertCount( 0, $this->backups(), 'There are no rates to back up.' );
		$this->assertFalse( get_option( self::BACKUP_PENDING ), 'Turning on must drop the note of the earlier failed try.' );
	}

	/**
	 * Clearing the rates on turning on invalidates WooCommerce's taxes cache group, so a rate
	 * cached for an address before the clear is not charged after it, also from a persistent
	 * object cache when the tax service does not answer.
	 *
	 * @dataProvider provide_turning_on
	 *
	 * @param string $how rest, settings_page or setup_wizard.
	 */
	public function test_turning_on_invalidates_the_taxes_cache( $how ) {
		$location = array(
			'country' => 'US',
			'state'   => 'CA',
		);
		$this->assertCount( 1, WC_Tax::find_rates( $location ), 'Precondition: the manual rate must be found and cached.' );
		$prefix = WC_Cache_Helper::get_cache_prefix( 'taxes' );
		wp_set_current_user( $this->owner );

		if ( 'setup_wizard' === $how ) {
			update_option( WC_Connect_TaxJar_Integration::SETUP_WIZARD_OPTION_NAME, true );
			$this->init_integration();
		} else {
			$this->init_integration();
			$this->save_choice( $how, 'yes' );
		}

		$this->assertSame( 0, $this->count_rates(), 'Precondition: the manual rate must be cleared.' );
		$this->assertNotSame( $prefix, WC_Cache_Helper::get_cache_prefix( 'taxes' ), 'The taxes cache group must be invalidated.' );
		$this->assertSame( array(), WC_Tax::find_rates( $location ), 'The cleared rate must not be found in the cache.' );
	}

	/**
	 * Record the queries of the backup's database lock and of a reload of the autoloaded options.
	 *
	 * @param string $query SQL query.
	 * @return string
	 */
	public function record_lock_and_option_reload_queries( $query ) {
		global $wpdb;

		if ( preg_match( '/^\s*SELECT\s+GET_LOCK\s*\(/i', $query ) || preg_match( '/^\s*SELECT\s+option_name,\s*option_value\s+FROM\s+' . preg_quote( $wpdb->options, '/' ) . '\s+WHERE\s+autoload/i', $query ) ) {
			$this->lock_queries[] = $query;
		}

		return $query;
	}

	/**
	 * Within the hour after a failed backup, a request takes no lock and reloads no options: it
	 * only reads the note and the automated taxes option it already loaded.
	 */
	public function test_request_within_the_hour_after_a_failed_backup_takes_no_lock() {
		update_option( self::AUTOMATED_TAXES, 'yes' );
		update_option(
			self::BACKUP_PENDING,
			array(
				'failed_at'   => time() - HOUR_IN_SECONDS + MINUTE_IN_SECONDS,
				'max_rate_id' => PHP_INT_MAX,
			)
		);
		wp_load_alloptions();

		add_filter( 'query', array( $this, 'record_lock_and_option_reload_queries' ) );
		try {
			$this->init_integration();
		} finally {
			remove_filter( 'query', array( $this, 'record_lock_and_option_reload_queries' ) );
		}

		$this->assertSame( array(), $this->lock_queries, 'Within the hour no lock must be taken and no option reloaded.' );
		$this->assertSame( 1, $this->count_rates(), 'The backup must not be tried again within the hour.' );
		$this->assertIsArray( get_option( self::BACKUP_PENDING ), 'The note must stay.' );
	}
}
