<?php

class WP_Test_WC_Connect_Service_Settings_Store extends WC_Unit_Test_Case {

	protected $labels_data = array(
		array(
			'label_id'          => 143,
			'tracking'          => '9405536897846106800337',
			'refundable_amount' => 5.95,
			'created'           => 1492165890165,
			'carrier_id'        => 'usps',
			'service_name'      => 'USPS - Priority Mail',
			'package_name'      => 'Boxy "The Box" McBoxface',
			'product_names'     => array( 'the "product"' ),
		),
	);

	protected $multiple_labels_data = array(
		array(
			'label_id'          => 143,
			'tracking'          => '9405536897846106800337',
			'refundable_amount' => 5.95,
			'created'           => 1492165890165,
			'carrier_id'        => 'usps',
			'service_name'      => 'USPS - Priority Mail',
			'package_name'      => 'Boxy "The Box" McBoxface',
			'product_names'     => array( 'the "product"' ),
		),
		array(
			'label_id'          => 144,
			'tracking'          => '9405536897846106800338',
			'refundable_amount' => 7.95,
			'created'           => 1492165890165,
			'carrier_id'        => 'usps',
			'service_name'      => 'USPS - Priority Mail',
			'package_name'      => '"Boxinator 5000"',
			'product_names'     => array( 'the "product"', 'another "product"' ),
		),
	);

	protected $order_id;

	public static function set_up_before_class() {
		require_once __DIR__ . '/../../classes/class-wc-connect-service-settings-store.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client-live.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-service-schemas-store.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
	}

	private function get_settings_store( $service_schemas_store = false, $api_client = false, $logger = false ) {
		if ( ! $api_client ) {
			$api_client = $this->getMockBuilder( 'WC_Connect_API_Client_Live' )
				->disableOriginalConstructor()
				->setMethods( null )
				->getMock();
		}

		if ( ! $service_schemas_store ) {
			$service_schemas_store = $this->getMockBuilder( 'WC_Connect_Service_Schemas_Store' )
				->disableOriginalConstructor()
				->setMethods( null )
				->getMock();
		}

		if ( ! $logger ) {
			$logger = $this->getMockBuilder( 'WC_Connect_Logger' )
				->disableOriginalConstructor()
				->setMethods( null )
				->getMock();
		}

		return new WC_Connect_Service_Settings_Store( $service_schemas_store, $api_client, $logger );
	}

	public function set_up() {
		$order          = wc_create_order();
		$this->order_id = $order->get_id();
	}

	public function tear_down() {
		$order = wc_get_order( $this->order_id );
		$order->delete_meta_data( 'wc_connect_labels' );
		$order->save();
	}

	public function test_get_label_order_meta_data_regular_json() {
		$labels_data                     = $this->labels_data;
		$labels_data[0]['package_name']  = 'box';
		$labels_data[0]['product_names'] = array( 'product' );
		$order                           = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', json_encode( $labels_data ) );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $labels_data );
	}

	public function test_get_label_order_meta_data_escaped_json() {
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', json_encode( $this->labels_data ) );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->labels_data );
	}

	public function test_get_label_order_meta_data_unescaped_json() {
		// create a json and ensure that quotes are unescaped
		$json = json_encode( $this->labels_data );
		$json = str_replace( '\"', '"', $json );

		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', $json );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->labels_data );
	}

	public function test_get_label_order_meta_data_array() {
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', $this->labels_data );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->labels_data );
	}

	public function test_get_label_order_meta_data_not_set() {
		$expected = array();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $expected );
	}

	public function test_get_label_order_meta_data_multiple_labels_regular_json() {
		$labels_data                     = $this->multiple_labels_data;
		$labels_data[0]['package_name']  = 'box';
		$labels_data[0]['product_names'] = array( 'product' );
		$order                           = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', json_encode( $labels_data ) );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $labels_data );
	}

	public function test_get_label_order_meta_data_multiple_labels_escaped_json() {
		$json  = json_encode( $this->multiple_labels_data );
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', $json );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->multiple_labels_data );
	}

	public function test_get_label_order_meta_data_multiple_labels_unescaped_json() {
		// create a json and ensure that quotes are unescaped
		$json  = json_encode( $this->multiple_labels_data );
		$json  = str_replace( '\"', '"', $json );
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', $json );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->multiple_labels_data );
	}

	public function test_get_label_order_meta_data_multiple_labels_array() {
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', $this->multiple_labels_data );
		$order->save();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $this->multiple_labels_data );
	}

	public function test_get_label_order_meta_data_invalid_string() {
		$order = wc_get_order( $this->order_id );
		$order->update_meta_data( 'wc_connect_labels', 'this"is"not}a{json}' );
		$order->save();

		$expected = array();

		$settings_store = $this->get_settings_store();
		$actual         = $settings_store->get_label_order_meta_data( $this->order_id );

		$this->assertEquals( $actual, $expected );
	}

	/**
	 * Test that creating custom packages extends the existing custom packages in the settings store.
	 */
	public function test_create_packages_extends_existing_packages() {
		// Given.
		$settings_store    = $this->get_settings_store();
		$package_1         = array(
			'is_user_defined'  => true,
			'name'             => 'Fun box',
			'inner_dimensions' => '10 x 20 x 5',
			'box_weight'       => 0.23,
			'max_weight'       => 0,
		);
		$package_2         = array(
			'is_user_defined'  => true,
			'name'             => 'Fun envelope',
			'inner_dimensions' => '12 x 16 x 11',
			'box_weight'       => 0.5,
			'max_weight'       => 0,
		);
		$existing_packages = array( $package_1 );
		$new_packages      = array( $package_2 );
		$settings_store->update_packages( $existing_packages );

		// When.
		$settings_store->create_packages( $new_packages );

		// Then.
		$actual   = $settings_store->get_packages();
		$expected = array( $package_1, $package_2 );

		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Test that creating predefined packages extends the existing predefined packages in the settings store.
	 */
	public function test_create_predefined_packages_extends_existing_packages() {
		// Given.
		$settings_store               = $this->get_settings_store();
		$existing_predefined_packages = array(
			'usps' => array(
				'flat_envelope',
				'padded_flat_envelope',
			),
		);
		$new_predefined_packages      = array(
			'dhlexpress' => array(
				'SmallPaddedPouch',
				'Box2Cube',
			),
			'usps'       => array(
				'legal_flat_envelope',
			),
		);
		$settings_store->update_predefined_packages( $existing_predefined_packages );

		// When.
		$settings_store->create_predefined_packages( $new_predefined_packages );

		// Then.
		$actual   = $settings_store->get_predefined_packages();
		$expected = array(
			'usps'       => array(
				'flat_envelope',
				'padded_flat_envelope',
				'legal_flat_envelope',
			),
			'dhlexpress' => array(
				'SmallPaddedPouch',
				'Box2Cube',
			),
		);

		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Add a raw shipping zone method row of the given type, bypassing the check that the
	 * method type is registered with WooCommerce.
	 *
	 * @param WC_Shipping_Zone $zone      Zone to add the method to.
	 * @param string           $method_id Method id to store.
	 * @return int Instance id of the new row.
	 */
	private function add_zone_method( $zone, $method_id ) {
		return WC_Data_Store::load( 'shipping-zone' )->add_method( $zone->get_id(), $method_id, 1 );
	}

	/**
	 * The enabled-services query binds each id through prepare(), so ids that need
	 * escaping match their rows and the rest of the row comes back intact.
	 */
	public function test_get_enabled_services_by_ids_binds_each_id() {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( "Zone o'test" );
		$zone->save();

		$quoted_id   = "wc_services_o'quoted";
		$instance_id = $this->add_zone_method( $zone, $quoted_id );
		$this->add_zone_method( $zone, 'wc_services_other' );

		$settings_store = $this->get_settings_store();

		$services = $settings_store->get_enabled_services_by_ids( array( $quoted_id, 'wc_services_missing' ) );

		$this->assertCount( 1, $services );
		$this->assertSame( $quoted_id, $services[0]->method_id );
		$this->assertEquals( $instance_id, $services[0]->instance_id );
		$this->assertSame( "Zone o'test", $services[0]->zone_name );
		$this->assertSame( 'shipping', $services[0]->service_type );

		$both = $settings_store->get_enabled_services_by_ids( array( $quoted_id, 'wc_services_other' ) );
		$this->assertCount( 2, $both );

		$zone->delete( true );
	}

	/**
	 * Ids that match no zone method, and arguments that are not a list at all, return
	 * an empty array instead of a broken query.
	 */
	public function test_get_enabled_services_by_ids_returns_empty_for_no_match_or_non_array() {
		$settings_store = $this->get_settings_store();

		$this->assertSame( array(), $settings_store->get_enabled_services_by_ids( array( 'wc_services_nothing_here' ) ) );
		$this->assertSame( array(), $settings_store->get_enabled_services_by_ids( 'wc_services_nothing_here' ) );
		$this->assertSame( array(), $settings_store->get_enabled_services_by_ids( array() ) );
	}

	/**
	 * Store account settings that differ from every default, so a reset shows.
	 */
	private function store_non_default_account_settings() {
		WC_Connect_Options::update_option(
			'account_settings',
			array(
				'selected_payment_method_id' => 123,
				'enabled'                    => false,
				'email_receipts'             => false,
				'use_last_service'           => true,
				'use_last_package'           => false,
			)
		);
		WC_Connect_Options::update_option( 'paper_size', 'label' );
	}

	/**
	 * @testdox Saving no account settings keeps the stored ones and the paper size.
	 */
	public function test_update_account_settings_with_empty_array_keeps_stored_settings() {
		$this->store_non_default_account_settings();
		$settings_store = $this->get_settings_store();
		$before         = $settings_store->get_account_settings();

		$settings_store->update_account_settings( array() );

		$this->assertSame( $before, $settings_store->get_account_settings() );
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox Saving only the paper size changes only the paper size.
	 */
	public function test_update_account_settings_with_only_paper_size_changes_only_paper_size() {
		$this->store_non_default_account_settings();
		$settings_store = $this->get_settings_store();
		$expected       = $settings_store->get_account_settings();

		$settings_store->update_account_settings( array( 'paper_size' => 'a4' ) );

		$expected['paper_size'] = 'a4';
		$this->assertSame( $expected, $settings_store->get_account_settings() );
	}

	/**
	 * @testdox Saving some account settings changes those and keeps the rest.
	 */
	public function test_update_account_settings_merges_into_stored_settings() {
		$this->store_non_default_account_settings();
		$settings_store = $this->get_settings_store();

		$settings_store->update_account_settings(
			array(
				'selected_payment_method_id' => 456,
				'email_receipts'             => true,
			)
		);

		$this->assertSame(
			array(
				'selected_payment_method_id' => 456,
				'enabled'                    => false,
				'email_receipts'             => true,
				'use_last_service'           => true,
				'use_last_package'           => false,
			),
			WC_Connect_Options::get_option( 'account_settings' )
		);
		$this->assertSame( 'label', WC_Connect_Options::get_option( 'paper_size' ) );
	}

	/**
	 * @testdox A setting saved as false replaces a stored true.
	 */
	public function test_update_account_settings_saves_false_over_true() {
		WC_Connect_Options::update_option(
			'account_settings',
			array(
				'enabled'          => true,
				'use_last_package' => true,
			)
		);
		$settings_store = $this->get_settings_store();

		$settings_store->update_account_settings(
			array(
				'enabled'          => false,
				'use_last_package' => false,
				'paper_size'       => 'letter',
			)
		);

		$settings = $settings_store->get_account_settings();
		$this->assertFalse( $settings['enabled'] );
		$this->assertFalse( $settings['use_last_package'] );
	}

	/**
	 * @testdox Choosing a payment method keeps the other account settings.
	 */
	public function test_set_selected_payment_method_id_keeps_other_settings() {
		$this->store_non_default_account_settings();
		$settings_store = $this->get_settings_store();
		$expected       = $settings_store->get_account_settings();

		$settings_store->set_selected_payment_method_id( 456 );

		$expected['selected_payment_method_id'] = 456;
		$this->assertEquals( $expected, $settings_store->get_account_settings() );
	}

	/**
	 * @testdox A stored value that is not an array is replaced by the saved settings.
	 */
	public function test_update_account_settings_replaces_a_stored_non_array() {
		WC_Connect_Options::update_option( 'account_settings', 'broken' );
		$settings_store = $this->get_settings_store();

		$settings_store->update_account_settings( array( 'enabled' => false ) );

		$this->assertSame( array( 'enabled' => false ), WC_Connect_Options::get_option( 'account_settings' ) );
	}

	/**
	 * @testdox A value that is not an array is refused and changes nothing.
	 */
	public function test_update_account_settings_refuses_a_non_array() {
		$this->store_non_default_account_settings();
		$settings_store = $this->get_settings_store( false, false, $this->createMock( WC_Connect_Logger::class ) );
		$before         = WC_Connect_Options::get_option( 'account_settings' );

		$this->assertFalse( $settings_store->update_account_settings( 'enabled' ) );
		$this->assertSame( $before, WC_Connect_Options::get_option( 'account_settings' ) );
	}
}
