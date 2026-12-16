<?php
/**
 * Tests that WooCommerce's tax task can save the automated taxes choice while the setup
 * opt-in waits for a user who may accept the Terms of Service.
 *
 * @package WooCommerce_Services
 */

require_once __DIR__ . '/class-wcs-test-jetpack-connection.php';

/**
 * WooCommerce's tax task treats a waiting opt-in as accepted terms and saves
 * wc_connect_taxes_enabled through the REST settings API. That setting must be accepted
 * while the opt-in waits, and kept for when the owner accepts.
 */
class WP_Test_WC_Connect_Loader_Automated_Taxes_While_Opt_In_Waits extends WC_REST_Unit_Test_Case {

	/**
	 * Option WooCommerce core sets when the merchant opts in during onboarding.
	 *
	 * @var string
	 */
	const OPT_IN = 'woocommerce_setup_jetpack_opted_in';

	/**
	 * Automated taxes option.
	 *
	 * @var string
	 */
	const AUTOMATED_TAXES = 'wc_connect_taxes_enabled';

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
	 * The store country and state before the test.
	 *
	 * @var string
	 */
	private $default_country;

	/**
	 * Load the classes under test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$classes = __DIR__ . '/../../classes/';
		require_once $classes . 'class-wc-connect-options.php';
		require_once $classes . 'class-wc-connect-jetpack.php';
		require_once $classes . 'class-wc-connect-nux.php';
	}

	/**
	 * Connect the site with an owner, terms not accepted, opt-in waiting.
	 */
	public function set_up() {
		parent::set_up();

		$this->owner        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->shop_manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );

		$this->default_country = get_option( 'woocommerce_default_country' );
		update_option( 'woocommerce_default_country', 'US:CA' );

		WCS_Test_Jetpack_Connection::connect( $this->owner );
		update_option( 'wc_connect_options', array( 'tos_accepted' => false ) );
		update_option( self::OPT_IN, true );
		delete_option( self::AUTOMATED_TAXES );
	}

	/**
	 * Undo the connection and the options.
	 */
	public function tear_down() {
		WCS_Test_Jetpack_Connection::reset();
		delete_option( 'wc_connect_options' );
		delete_option( self::OPT_IN );
		delete_option( self::AUTOMATED_TAXES );
		update_option( 'woocommerce_default_country', $this->default_country );
		wp_set_current_user( 0 );

		parent::tear_down();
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
	 * Save the automated taxes choice the way WooCommerce's tax task does.
	 *
	 * @param string $value Option value.
	 * @return WP_REST_Response
	 */
	private function save_choice( $value ) {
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

		return $this->server->dispatch( $request );
	}

	/**
	 * Ids of the settings the REST settings API lists for the tax group.
	 *
	 * @return string[]
	 */
	private function rest_tax_setting_ids() {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/settings/tax' ) );

		return wp_list_pluck( $response->get_data(), 'id' );
	}

	/**
	 * Control for the tests where the field must not be added: a request while the opt-in
	 * waits does add it. That request's filter is then removed, so the test's own request
	 * starts clean. Without the control, those tests would also pass if the field were
	 * never added at all.
	 */
	private function assert_waiting_request_adds_field() {
		$loader = $this->run_request_as( $this->shop_manager );
		$this->assertContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids(), 'Control: a request while the opt-in waits must add the field.' );
		remove_filter( 'woocommerce_tax_settings', array( $loader, 'add_automated_taxes_setting_while_opt_in_waits' ) );
	}

	/**
	 * A shop manager's choice is saved while the opt-in waits, and nothing else changes.
	 */
	public function test_choice_is_saved_while_opt_in_waits() {
		$this->run_request_as( $this->shop_manager );

		$response = $this->save_choice( 'yes' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'The choice must be saved.' );
		$this->assertFalse( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'Saving the choice must not accept the terms.' );
		$this->assertTrue( (bool) get_option( self::OPT_IN ), 'The opt-in must keep waiting for the owner.' );
	}

	/**
	 * The saved choice is still there once the owner's request accepts the terms.
	 */
	public function test_saved_choice_survives_owner_acceptance() {
		$this->run_request_as( $this->shop_manager );
		$this->save_choice( 'yes' );

		$loader = $this->run_request_as( $this->owner );

		$this->assertTrue( (bool) WC_Connect_Options::get_option( 'tos_accepted' ), 'The owner request must accept the terms.' );
		$this->assertNotFalse( has_action( 'woocommerce_init', array( $loader, 'after_wc_init' ) ), 'The plugin must be on.' );
		$this->assertSame( 'yes', get_option( self::AUTOMATED_TAXES ), 'Automated taxes must stay on.' );
	}

	/**
	 * Only the two values the integration offers are accepted.
	 */
	public function test_unknown_value_is_refused() {
		$this->run_request_as( $this->shop_manager );

		$response = $this->save_choice( 'maybe' );

		$this->assertSame( 'rest_setting_value_invalid', $response->get_data()['update'][0]['error']['code'], 'The field must refuse the value, not be missing.' );
		$this->assertFalse( get_option( self::AUTOMATED_TAXES ), 'An unknown value must not be saved.' );
	}

	/**
	 * The REST settings API lists the field while the opt-in waits.
	 */
	public function test_field_is_listed_while_opt_in_waits() {
		$this->run_request_as( $this->shop_manager );

		$this->assertContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
	}

	/**
	 * When something else already registered the field, it is not added a second time.
	 */
	public function test_field_is_not_added_twice() {
		$loader = $this->run_request_as( $this->shop_manager );
		$this->assertNotFalse( has_filter( 'woocommerce_tax_settings', array( $loader, 'add_automated_taxes_setting_while_opt_in_waits' ) ), 'Precondition: the field filter must run.' );
		add_filter(
			'woocommerce_tax_settings',
			static function ( $settings ) {
				$settings[] = array(
					'id'      => 'wc_connect_taxes_enabled',
					'type'    => 'select',
					'default' => 'no',
					'options' => array(
						'no'  => 'No',
						'yes' => 'Yes',
					),
				);
				return $settings;
			},
			5
		);

		$ids = $this->rest_tax_setting_ids();

		$this->assertSame( 1, count( array_keys( $ids, self::AUTOMATED_TAXES, true ) ) );
	}

	/**
	 * Without a waiting opt-in the field is not added, so nothing new is writable.
	 */
	public function test_field_is_not_added_without_opt_in() {
		$this->assert_waiting_request_adds_field();

		delete_option( self::OPT_IN );
		$this->run_request_as( $this->shop_manager );

		$this->assertNotContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
		$this->save_choice( 'yes' );
		$this->assertFalse( get_option( self::AUTOMATED_TAXES ), 'The choice must not be saved without a waiting opt-in.' );
	}

	/**
	 * On a store that is not connected nobody may accept the terms yet. A choice saved there
	 * would turn automated taxes on at the owner's first request after connecting, without
	 * the owner choosing them, so the field is not added.
	 */
	public function test_field_is_not_added_when_not_connected() {
		$this->assert_waiting_request_adds_field();

		WCS_Test_Jetpack_Connection::reset();
		WCS_Test_Jetpack_Connection::set_offline( false );
		$this->assertFalse( WC_Connect_Jetpack::is_connected(), 'Precondition: the store must not be connected.' );

		$loader = $this->run_request_as( $this->shop_manager );

		$this->assertFalse( has_filter( 'woocommerce_tax_settings', array( $loader, 'add_automated_taxes_setting_while_opt_in_waits' ) ) );
		$this->assertNotContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
		$this->save_choice( 'yes' );
		$this->assertFalse( get_option( self::AUTOMATED_TAXES ), 'The choice must not be saved on a store that is not connected.' );
	}

	/**
	 * A site-only connection has no owner who could accept the terms, so the field is not
	 * added either.
	 */
	public function test_field_is_not_added_on_site_only_connection() {
		$this->assert_waiting_request_adds_field();

		Jetpack_Options::delete_option( array( 'user_tokens', 'master_user' ) );
		WCS_Test_Jetpack_Connection::reset_caches();
		$this->assertTrue( WC_Connect_Jetpack::is_site_only_connection(), 'Precondition: the connection must be site-only.' );

		$this->run_request_as( $this->shop_manager );

		$this->assertNotContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
		$this->save_choice( 'yes' );
		$this->assertFalse( get_option( self::AUTOMATED_TAXES ), 'The choice must not be saved on a site-only connection.' );
	}

	/**
	 * Like the integration's own field, the field is not added for a store in a country
	 * where automated taxes cannot be turned on.
	 */
	public function test_field_is_not_added_for_unsupported_country() {
		update_option( 'woocommerce_default_country', 'JP' );
		$loader = $this->run_request_as( $this->shop_manager );
		$this->assertNotFalse( has_filter( 'woocommerce_tax_settings', array( $loader, 'add_automated_taxes_setting_while_opt_in_waits' ) ), 'Precondition: the field filter must run, so its country check is what leaves the field out.' );

		$this->assertNotContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
		$this->save_choice( 'yes' );
		$this->assertFalse( get_option( self::AUTOMATED_TAXES ), 'The choice must not be saved for an unsupported country.' );
	}

	/**
	 * A store outside the US in a country the integration supports still gets the field,
	 * as it does once the terms are accepted.
	 */
	public function test_field_is_listed_for_supported_country_outside_us() {
		update_option( 'woocommerce_default_country', 'CA:ON' );
		$this->run_request_as( $this->shop_manager );

		$this->assertContains( self::AUTOMATED_TAXES, $this->rest_tax_setting_ids() );
	}

	/**
	 * Once the terms are accepted the plugin's own integration owns the field, so this one
	 * is not added.
	 */
	public function test_field_is_not_added_once_terms_are_accepted() {
		$this->assert_waiting_request_adds_field();

		update_option( 'wc_connect_options', array( 'tos_accepted' => true ) );

		$loader = $this->run_request_as( $this->shop_manager );

		$this->assertFalse( has_filter( 'woocommerce_tax_settings', array( $loader, 'add_automated_taxes_setting_while_opt_in_waits' ) ) );
	}

	/**
	 * The settings page is unchanged: the field is added on REST requests only.
	 */
	public function test_settings_page_is_unchanged() {
		$loader = $this->run_request_as( $this->shop_manager );

		$settings = $loader->add_automated_taxes_setting_while_opt_in_waits( array( array( 'id' => 'woocommerce_prices_include_tax' ) ) );

		$this->assertSame( array( array( 'id' => 'woocommerce_prices_include_tax' ) ), $settings );
	}

	/**
	 * On a REST request, a value another filter returned that is not an array is passed
	 * through untouched.
	 */
	public function test_non_array_settings_are_passed_through() {
		$loader = $this->run_request_as( $this->shop_manager );

		add_filter( 'wp_is_rest_endpoint', '__return_true' );
		$this->assertTrue( wp_is_rest_endpoint(), 'Precondition: this must look like a REST request.' );

		$this->assertNull( $loader->add_automated_taxes_setting_while_opt_in_waits( null ) );
	}
}
