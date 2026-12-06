<?php

/**
 * Saving account settings through POST /wc/v1/connect/account/settings.
 */
class WP_Test_WC_REST_Connect_Account_Settings_Controller extends WC_REST_Unit_Test_Case {

	const ROUTE = '/wc/v1/connect/account/settings';

	/**
	 * Settings that differ from every default, so a reset shows.
	 *
	 * @var array
	 */
	private static $stored = array(
		'selected_payment_method_id' => 123,
		'enabled'                    => false,
		'email_receipts'             => false,
		'use_last_service'           => true,
		'use_last_package'           => false,
	);

	/**
	 * Real store, with the payment method permission switchable.
	 *
	 * @var WC_Connect_Service_Settings_Store
	 */
	private $settings_store;

	/**
	 * {@inheritDoc}
	 */
	public static function set_up_before_class() {
		$classes = __DIR__ . '/../../../classes/';
		require_once $classes . 'class-wc-connect-logger.php';
		require_once $classes . 'class-wc-connect-api-client.php';
		require_once $classes . 'class-wc-connect-api-client-live.php';
		require_once $classes . 'class-wc-connect-service-schemas-store.php';
		require_once $classes . 'class-wc-connect-service-settings-store.php';
		require_once $classes . 'class-wc-connect-payment-methods-store.php';
		require_once $classes . 'class-wc-connect-account-settings.php';
		require_once $classes . 'class-wc-rest-connect-base-controller.php';
		require_once $classes . 'class-wc-rest-connect-account-settings-controller.php';
	}

	/**
	 * Swap in an empty REST server and register only this controller. Overrides setUp() rather
	 * than set_up() because WC_REST_Unit_Test_Case only creates the REST server after set_up() returns.
	 */
	public function setUp(): void {
		parent::setUp();

		// The base controller sends a no-cache header on dispatch; the spy server records it instead.
		$GLOBALS['wp_rest_server'] = new Spy_REST_Server();
		$this->server              = $GLOBALS['wp_rest_server'];

		$this->settings_store = new class(
			$this->createMock( WC_Connect_Service_Schemas_Store::class ),
			$this->createMock( WC_Connect_API_Client_Live::class ),
			$this->createMock( WC_Connect_Logger::class )
		) extends WC_Connect_Service_Settings_Store {
			/** @var bool */
			public $can_manage_payment_methods = true;

			/** @return bool */
			public function can_user_manage_payment_methods() {
				return $this->can_manage_payment_methods;
			}
		};

		$controller = new WC_REST_Connect_Account_Settings_Controller(
			$this->createMock( WC_Connect_API_Client_Live::class ),
			$this->settings_store,
			$this->createMock( WC_Connect_Logger::class ),
			$this->createMock( WC_Connect_Payment_Methods_Store::class )
		);
		$controller->register_routes();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		WC_Connect_Options::update_option( 'account_settings', self::$stored );
		WC_Connect_Options::update_option( 'paper_size', 'label' );
	}

	/**
	 * POST a raw body to the route.
	 *
	 * @param string|null $body         Raw body, or null for none.
	 * @param string      $content_type Content type header.
	 * @return WP_REST_Response
	 */
	private function post( $body, $content_type = 'application/json' ) {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_header( 'content-type', $content_type );
		if ( null !== $body ) {
			$request->set_body( $body );
		}

		return $this->server->dispatch( $request );
	}

	/**
	 * Assert the stored account settings option, whatever the order of its keys.
	 *
	 * @param array  $expected Expected option value.
	 * @param string $message  Failure message.
	 */
	private function assert_stored( array $expected, $message = '' ) {
		$stored = WC_Connect_Options::get_option( 'account_settings' );
		$this->assertIsArray( $stored, $message );
		ksort( $expected );
		ksort( $stored );
		$this->assertSame( $expected, $stored, $message );
	}

	/**
	 * @testdox An empty JSON object keeps every stored setting and the paper size.
	 */
	public function test_empty_object_keeps_stored_settings() {
		$response = $this->post( '{}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_stored( self::$stored );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox An empty JSON object on a store with no saved settings keeps the effective settings.
	 */
	public function test_empty_object_without_saved_settings_keeps_effective_settings() {
		WC_Connect_Options::delete_option( array( 'account_settings', 'paper_size' ) );
		$before = $this->settings_store->get_account_settings();

		$response = $this->post( '{}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertEquals( $before, $this->settings_store->get_account_settings() );
		$this->assertSame( '', WC_Connect_Options::get_option( 'paper_size', '' ), 'The paper size is not saved when it is not sent.' );
	}

	/**
	 * @testdox Only the paper size changes when only the paper size is sent.
	 */
	public function test_only_paper_size_changes_only_paper_size() {
		$response = $this->post( '{"paper_size":"a4"}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_stored( self::$stored );
		$this->assertSame( 'a4', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox The iOS app's save (card, receipts, paper size) keeps label creation off.
	 */
	public function test_ios_app_body_changes_only_its_keys() {
		$this->post( '{"selected_payment_method_id":456,"email_receipts":true,"paper_size":"a4"}' );

		$expected                               = self::$stored;
		$expected['selected_payment_method_id'] = 456;
		$expected['email_receipts']             = true;
		$this->assert_stored( $expected );
		$this->assertSame( 'a4', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox The Android app's save (card, receipts) keeps the paper size and label creation off.
	 */
	public function test_android_app_body_changes_only_its_keys() {
		$this->post( '{"selected_payment_method_id":456,"email_receipts":true}' );

		$expected                               = self::$stored;
		$expected['selected_payment_method_id'] = 456;
		$expected['email_receipts']             = true;
		$this->assert_stored( $expected );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox The settings screen's full save replaces every setting.
	 */
	public function test_full_body_replaces_every_setting() {
		$sent = array(
			'selected_payment_method_id' => 0,
			'enabled'                    => true,
			'email_receipts'             => true,
			'use_last_service'           => false,
			'use_last_package'           => true,
		);

		$response = $this->post( wp_json_encode( array_merge( $sent, array( 'paper_size' => 'letter' ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_stored( $sent );
		$this->assertSame( 'letter', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox A setting can be turned off and on again.
	 */
	public function test_booleans_change_both_ways() {
		$this->post( '{"enabled":true,"use_last_service":false}' );

		$expected                     = self::$stored;
		$expected['enabled']          = true;
		$expected['use_last_service'] = false;
		$this->assert_stored( $expected );

		$this->post( '{"enabled":false,"use_last_service":true}' );

		$this->assert_stored( self::$stored );
	}

	/**
	 * @testdox Keys the settings do not use are not saved.
	 */
	public function test_unknown_keys_are_not_saved() {
		$this->post( '{"foo":"bar","enabled":true}' );

		$expected            = self::$stored;
		$expected['enabled'] = true;
		$this->assert_stored( $expected );
	}

	/**
	 * Requests that save through the route.
	 *
	 * @return array[]
	 */
	public function saving_bodies() {
		return array(
			'empty object' => array( '{}' ),
			'partial save' => array( '{"email_receipts":false}' ),
		);
	}

	/**
	 * @testdox Keys an older version stored outside the known settings are dropped on the next save ($_dataName).
	 * @dataProvider saving_bodies
	 *
	 * @param string $body Raw body.
	 */
	public function test_save_drops_stored_unknown_keys( $body ) {
		$old_keys = array(
			'foo' => 'bar',
			7     => 'seven',
		);
		WC_Connect_Options::update_option( 'account_settings', self::$stored + $old_keys );

		$response = $this->post( $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_stored( self::$stored );
	}

	/**
	 * @testdox A save repairs a stored value that is not an array, and reading works after it.
	 */
	public function test_save_repairs_a_stored_non_array() {
		WC_Connect_Options::update_option( 'account_settings', 'broken' );

		$response = $this->post( '{"enabled":false}' );

		$this->assertSame( 200, $response->get_status() );
		$stored = WC_Connect_Options::get_option( 'account_settings' );
		$this->assertIsArray( $stored );
		$this->assertFalse( $stored['enabled'] );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['formData']['enabled'] );
	}

	/**
	 * Bodies that are not a JSON object.
	 *
	 * @return array[]
	 */
	public function non_object_bodies() {
		return array(
			'no body'              => array( null, 'application/json' ),
			'null'                 => array( 'null', 'application/json' ),
			'string'               => array( '"abc"', 'application/json' ),
			'number'               => array( '5', 'application/json' ),
			'true'                 => array( 'true', 'application/json' ),
			'form-encoded'         => array( 'enabled=1&paper_size=a4', 'application/x-www-form-urlencoded' ),
			'JSON list of numbers' => array( '[1,2]', 'application/json' ),
			'JSON list of strings' => array( '["a"]', 'application/json' ),
			'JSON list of objects' => array( '[{"enabled":false,"paper_size":"a4"}]', 'application/json' ),
		);
	}

	/**
	 * @testdox A body that is not a JSON object ($_dataName) gets a 400 and changes nothing.
	 * @dataProvider non_object_bodies
	 *
	 * @param string|null $body         Raw body.
	 * @param string      $content_type Content type header.
	 */
	public function test_non_object_body_is_refused( $body, $content_type ) {
		$response = $this->post( $body, $content_type );

		$this->assertSame( 400, $response->get_status(), 'A body that is not a JSON object should get a 400.' );
		$this->assertSame( 'invalid_settings', $response->as_error()->get_error_code(), 'The 400 should be invalid_settings.' );
		$this->assert_stored( self::$stored, 'The stored settings should not change.' );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ), 'The paper size should not change.' );
	}

	/**
	 * @testdox An empty JSON list decodes like an empty JSON object, so it gets a 200 and changes nothing.
	 */
	public function test_empty_list_keeps_stored_settings() {
		$response = $this->post( '[]' );

		$this->assertSame( 200, $response->get_status(), 'An empty list should be read like {} and get a 200.' );
		$this->assert_stored( self::$stored, 'The stored settings should not change.' );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ), 'The paper size should not change.' );
	}

	/**
	 * @testdox A JSON object whose only key is "0" decodes like the list ["x"], so it gets the same 400.
	 */
	public function test_object_with_only_numeric_keys_is_refused_like_a_list() {
		$response = $this->post( '{"0":"x"}' );

		$this->assertSame( 400, $response->get_status(), '{"0":"x"} decodes to array( 0 => "x" ), the same as ["x"], so it should get a 400.' );
		$this->assertSame( 'invalid_settings', $response->as_error()->get_error_code(), 'The 400 should be invalid_settings.' );
		$this->assert_stored( self::$stored, 'The stored settings should not change.' );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ), 'The paper size should not change.' );
	}

	/**
	 * @testdox A JSON object with a number key and a named key is saved, without the number key.
	 */
	public function test_object_with_numeric_and_named_keys_is_saved() {
		$response = $this->post( '{"0":"x","enabled":true}' );

		$expected            = self::$stored;
		$expected['enabled'] = true;

		$this->assertSame( 200, $response->get_status(), 'An object with one named key is not a list, so it should get a 200.' );
		$this->assert_stored( $expected, 'Only enabled should change, and the "0" key should not be stored.' );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ), 'The paper size should not change.' );
	}

	/**
	 * @testdox A JSON string from a user who cannot manage payment methods gets a 400, not an error.
	 */
	public function test_non_object_body_is_refused_for_a_non_owner() {
		$this->settings_store->can_manage_payment_methods = false;

		$response = $this->post( '"abc"' );

		$this->assertSame( 400, $response->get_status() );
		$this->assert_stored( self::$stored );
	}

	/**
	 * @testdox An empty JSON object from a user who cannot manage payment methods keeps every setting.
	 */
	public function test_empty_object_from_non_owner_keeps_stored_settings() {
		$this->settings_store->can_manage_payment_methods = false;

		$response = $this->post( '{}' );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_stored( self::$stored );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox A user who cannot manage payment methods cannot change the card, but can change the rest.
	 */
	public function test_non_owner_cannot_change_payment_method() {
		$this->settings_store->can_manage_payment_methods = false;

		$this->post( '{"selected_payment_method_id":456,"enabled":true}' );

		$expected            = self::$stored;
		$expected['enabled'] = true;
		$this->assert_stored( $expected );
	}

	/**
	 * @testdox A partial save without a card from a user who cannot manage payment methods keeps the saved card.
	 */
	public function test_non_owner_partial_save_keeps_saved_payment_method() {
		$this->settings_store->can_manage_payment_methods = false;

		$this->post( '{"email_receipts":true}' );

		$expected                   = self::$stored;
		$expected['email_receipts'] = true;
		$this->assert_stored( $expected );
	}
}
