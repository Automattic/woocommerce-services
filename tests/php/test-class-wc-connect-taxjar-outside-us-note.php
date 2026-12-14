<?php
/**
 * Tests for the note that WooCommerce Tax is designed for stores based in the United States.
 *
 * @package WooCommerce\Tests
 */

/**
 * Class WP_Test_WC_Connect_TaxJar_Outside_US_Note
 *
 * Stores outside the US that can turn on automated taxes see a note under the
 * "Automated taxes" setting and on the WooCommerce > Status > WooCommerce Tax page.
 * US stores see no change. How taxes are calculated does not change.
 */
class WP_Test_WC_Connect_TaxJar_Outside_US_Note extends WC_Unit_Test_Case {

	/**
	 * Text every version of the note carries.
	 */
	const NOTE = 'WooCommerce Tax is designed for stores based in the United States.';

	/**
	 * TaxJar integration instance.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $integration;

	/**
	 * Option values to put back after each test.
	 *
	 * @var array<string, mixed>
	 */
	private $saved_options = array();

	/**
	 * Load required classes before running tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-tracks.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-help-view.php';
		require_once __DIR__ . '/../../classes/class-wc-connect-nux.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'woocommerce_default_country', 'woocommerce_calc_taxes', WC_Connect_TaxJar_Integration::OPTION_NAME ) as $option ) {
			$this->saved_options[ $option ] = get_option( $option );
		}

		$this->integration = new WC_Connect_TaxJar_Integration(
			$this->getMockBuilder( 'WC_Connect_API_Client' )->disableOriginalConstructor()->getMock(),
			$this->getMockBuilder( 'WC_Connect_Logger' )->disableOriginalConstructor()->getMock(),
			'https://example.com',
			$this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock()
		);
	}

	/**
	 * Put the options back.
	 */
	public function tear_down() {
		foreach ( $this->saved_options as $option => $value ) {
			if ( false === $value ) {
				delete_option( $option );
			} else {
				update_option( $option, $value );
			}
		}
		$this->saved_options = array();

		parent::tear_down();
	}

	/**
	 * Set the store country and whether core taxes and automated taxes are on.
	 *
	 * @param string $default_country Store location, as in the woocommerce_default_country option.
	 * @param bool   $automated_taxes Whether automated taxes are on.
	 */
	private function set_store( $default_country, $automated_taxes ) {
		update_option( 'woocommerce_default_country', $default_country );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( WC_Connect_TaxJar_Integration::OPTION_NAME, $automated_taxes ? 'yes' : 'no' );
	}

	/**
	 * The "Automated taxes" setting add_tax_settings() inserts.
	 *
	 * @return array
	 */
	private function get_automated_taxes_setting() {
		$settings = $this->integration->add_tax_settings(
			array(
				array(
					'type' => 'title',
					'id'   => 'tax_options',
				),
			)
		);

		foreach ( $settings as $setting ) {
			if ( isset( $setting['id'] ) && WC_Connect_TaxJar_Integration::OPTION_NAME === $setting['id'] ) {
				return $setting;
			}
		}

		$this->fail( 'add_tax_settings() did not add the Automated taxes setting.' );
	}

	/**
	 * The health item the WooCommerce > Status > WooCommerce Tax page shows for automated taxes.
	 *
	 * @return array
	 */
	private function get_tax_health_item() {
		$reflection = new ReflectionClass( 'WC_Connect_Help_View' );
		$help_view  = $reflection->newInstanceWithoutConstructor();

		$property = new ReflectionProperty( 'WC_Connect_Help_View', 'taxjar_integration' );
		$property->setAccessible( true );
		$property->setValue( $help_view, $this->integration );

		$method = new ReflectionMethod( 'WC_Connect_Help_View', 'get_tax_health_item' );
		$method->setAccessible( true );

		return $method->invoke( $help_view );
	}

	/**
	 * Countries that can turn on automated taxes and get the note.
	 *
	 * @return array[]
	 */
	public function provide_non_us_supported_countries() {
		return array(
			'Canada'         => array( 'CA:ON', 'CA' ),
			'Australia'      => array( 'AU:NSW', 'AU' ),
			'United Kingdom' => array( 'GB', 'GB' ),
			'Germany'        => array( 'DE', 'DE' ),
		);
	}

	/**
	 * @testdox A US store gets no note; any other store gets it.
	 */
	public function test_get_outside_us_note_is_empty_only_for_us() {
		$this->assertSame( '', $this->integration->get_outside_us_note( 'US' ) );

		foreach ( array( 'CA', 'AU', 'GB', 'DE', 'FR', 'BR' ) as $country ) {
			$this->assertStringStartsWith( self::NOTE, $this->integration->get_outside_us_note( $country ), $country );
		}
	}

	/**
	 * @testdox The Automated taxes setting of a store outside the US shows the note, with automated taxes off and on.
	 * @dataProvider provide_non_us_supported_countries
	 *
	 * @param string $default_country Store location.
	 * @param string $country         Store country code.
	 */
	public function test_setting_shows_note_for_non_us_store( $default_country, $country ) {
		$this->assertTrue( $this->integration->is_supported_country( $country ), 'The country can turn on automated taxes, as before.' );

		foreach ( array( false, true ) as $automated_taxes ) {
			$this->set_store( $default_country, $automated_taxes );

			$setting = $this->get_automated_taxes_setting();

			$this->assertStringStartsWith(
				'<p>' . esc_html( $this->integration->get_outside_us_note( $country ) ) . '</p>',
				$setting['desc'],
				$automated_taxes ? 'automated taxes on' : 'automated taxes off'
			);
		}
	}

	/**
	 * @testdox The Automated taxes setting of a US store has no note, with automated taxes off and on.
	 */
	public function test_setting_has_no_note_for_us_store() {
		foreach ( array( false, true ) as $automated_taxes ) {
			$this->set_store( 'US:CA', $automated_taxes );

			$setting = $this->get_automated_taxes_setting();

			$this->assertStringNotContainsString( self::NOTE, $setting['desc'], $automated_taxes ? 'automated taxes on' : 'automated taxes off' );
			$this->assertStringStartsWith( '<p>', $setting['desc'] );
		}
	}

	/**
	 * @testdox The status page warns a store outside the US that has automated taxes on.
	 * @dataProvider provide_non_us_supported_countries
	 *
	 * @param string $default_country Store location.
	 * @param string $country         Store country code.
	 */
	public function test_health_item_warns_non_us_store_with_automated_taxes_on( $default_country, $country ) {
		$this->set_store( $default_country, true );

		$item = $this->get_tax_health_item();

		$this->assertSame( 'warning', $item['state'] );
		$this->assertSame( 'tax', $item['settings_link_type'] );
		$this->assertSame( 'Automated taxes are enabled. ' . $this->integration->get_outside_us_note( $country ), $item['message'] );
	}

	/**
	 * @testdox The status page shows a US store with automated taxes on as before.
	 */
	public function test_health_item_success_for_us_store_with_automated_taxes_on() {
		$this->set_store( 'US:CA', true );

		$this->assertSame(
			array(
				'state'              => 'success',
				'settings_link_type' => 'tax',
				'message'            => 'Automated taxes are enabled',
			),
			$this->get_tax_health_item()
		);
	}

	/**
	 * @testdox A store outside the US with automated taxes off gets the same error as a US store, without the note.
	 */
	public function test_health_item_automated_taxes_off_unchanged_for_non_us_store() {
		$this->set_store( 'CA:ON', false );

		$item = $this->get_tax_health_item();

		$this->assertSame( 'error', $item['state'] );
		$this->assertSame( 'tax', $item['settings_link_type'] );
		$this->assertStringNotContainsString( self::NOTE, $item['message'] );
	}

	/**
	 * @testdox The status page tells a store in a country that cannot use automated taxes that WooCommerce Tax is designed for US stores.
	 */
	public function test_health_item_unavailable_country_message() {
		$this->set_store( 'BR:SP', true );

		$this->assertSame(
			array(
				'state'              => 'error',
				'settings_link_type' => '',
				'message'            => 'Automated taxes are not available for your store\'s country (BR). ' . self::NOTE,
			),
			$this->get_tax_health_item()
		);
	}

	/**
	 * Stores whose `taxjar_store_settings` filter changes the country.
	 *
	 * @return array[]
	 */
	public function provide_filtered_store_country() {
		return array(
			'Canada store, filter says US' => array( 'CA:ON', 'US', false ),
			'US store, filter says Canada' => array( 'US:CA', 'CA', true ),
		);
	}

	/**
	 * @testdox The status page and the Automated taxes setting agree on the note when the taxjar_store_settings filter changes the country.
	 * @dataProvider provide_filtered_store_country
	 *
	 * @param string $default_country  Store location, as in the woocommerce_default_country option.
	 * @param string $filtered_country Country the filter returns.
	 * @param bool   $expect_note      Whether both screens show the note.
	 */
	public function test_health_item_and_setting_use_filtered_store_country( $default_country, $filtered_country, $expect_note ) {
		$filter = static function ( $store_settings ) use ( $filtered_country ) {
			$store_settings['country'] = $filtered_country;
			return $store_settings;
		};
		add_filter( 'taxjar_store_settings', $filter );

		try {
			$this->set_store( $default_country, true );

			$setting = $this->get_automated_taxes_setting();
			$item    = $this->get_tax_health_item();
		} finally {
			remove_filter( 'taxjar_store_settings', $filter );
		}

		if ( $expect_note ) {
			$this->assertStringStartsWith( '<p>' . esc_html( $this->integration->get_outside_us_note( $filtered_country ) ) . '</p>', $setting['desc'] );
			$this->assertSame( 'warning', $item['state'] );
			$this->assertSame( 'Automated taxes are enabled. ' . $this->integration->get_outside_us_note( $filtered_country ), $item['message'] );
		} else {
			$this->assertStringNotContainsString( self::NOTE, $setting['desc'] );
			$this->assertSame( 'success', $item['state'] );
			$this->assertSame( 'Automated taxes are enabled', $item['message'] );
		}
	}

	/**
	 * @testdox The connect banners promise "automated sales tax calculation for US stores" to US stores and "automated tax calculation" to other stores that get them.
	 */
	public function test_banner_feature_list_by_country() {
		$reflection = new ReflectionClass( 'WC_Connect_Nux' );
		$nux        = $reflection->newInstanceWithoutConstructor();

		$this->assertSame( 'automated sales tax calculation for US stores', $nux->get_feature_list_for_country( 'US' ) );

		foreach ( array( 'CA', 'AU', 'DE' ) as $country ) {
			$this->assertSame( 'automated tax calculation', $nux->get_feature_list_for_country( $country ), $country );
		}

		// A country without automated taxes gets no tax promise, as before.
		$this->assertFalse( $nux->get_feature_list_for_country( 'BR' ) );
	}

	/**
	 * @testdox With PayPal Express Checkout active, the banners add smoother payment setup, with the same tax wording.
	 */
	public function test_banner_feature_list_with_payments() {
		$reflection = new ReflectionClass( 'WC_Connect_Nux' );
		$nux        = $reflection->newInstanceWithoutConstructor();

		$active_plugins = get_option( 'active_plugins' );
		update_option( 'active_plugins', array( 'woocommerce-gateway-paypal-express-checkout/woocommerce-gateway-paypal-express-checkout.php' ) );

		try {
			$this->assertSame( 'automated sales tax calculation for US stores and smoother payment setup', $nux->get_feature_list_for_country( 'US' ) );
			$this->assertSame( 'automated tax calculation and smoother payment setup', $nux->get_feature_list_for_country( 'DE' ) );
			$this->assertSame( 'smoother payment setup', $nux->get_feature_list_for_country( 'BR' ) );
		} finally {
			if ( false === $active_plugins ) {
				delete_option( 'active_plugins' );
			} else {
				update_option( 'active_plugins', $active_plugins );
			}
		}
	}
}
