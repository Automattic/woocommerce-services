<?php
/**
 * Unit tests for the taxable address in requests where WooCommerce has not loaded its cart
 * functions and has no session: the order screen and WP-Cron.
 *
 * @package WooCommerce_Services
 */

/**
 * WOOTAX-58: AvaTax fires `woocommerce_customer_taxable_address` when an order is saved in
 * wp-admin and when a subscription renews. The plugin then read the session, which is null.
 */
class WP_Test_WC_Connect_TaxJar_No_Session extends WC_Unit_Test_Case {

	/**
	 * Run the taxable address code in a PHP process without WooCommerce's cart functions.
	 *
	 * @param array $input See taxable-address-without-woocommerce-cart-functions.php.
	 * @return array
	 */
	private function run_without_cart_functions( array $input ) {
		$output = array();
		$status = null;
		$script = __DIR__ . '/taxable-address-without-woocommerce-cart-functions.php';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- A function cannot be unloaded, so the test needs a new process.
		exec( implode( ' ', array_map( 'escapeshellarg', array( PHP_BINARY, '-d', 'display_errors=stderr', $script, wp_json_encode( $input ) ) ) ) . ' 2>&1', $output, $status );

		$output = implode( "\n", $output );
		$this->assertSame( 0, $status, $output );

		$result = json_decode( $output, true );
		$this->assertIsArray( $result, $output );

		return $result;
	}

	/**
	 * Addresses as WooCommerce and AvaTax pass them (four fields) and as this plugin does (five).
	 *
	 * @return array
	 */
	public function provide_addresses() {
		return array(
			'four fields' => array( array( 'US', 'FL', '33030', 'Miami' ) ),
			'five fields' => array( array( 'US', 'FL', '33030', 'Miami', '123 Ocean Drive' ) ),
		);
	}

	/**
	 * With no session there is no chosen shipping method: no fatal error, and the address is kept.
	 *
	 * @dataProvider provide_addresses
	 *
	 * @param array $address Taxable address.
	 */
	public function test_address_is_unchanged_without_a_session( $address ) {
		$result = $this->run_without_cart_functions( array( 'address' => $address ) );

		$this->assertSame( $address, $result['address'] );
		$this->assertFalse( $result['is_local_pickup'] );
	}

	/**
	 * A session that is there is still read when the cart functions are not.
	 */
	public function test_local_pickup_is_still_read_from_a_session() {
		$result = $this->run_without_cart_functions(
			array(
				'address'                 => array( 'US', 'FL', '33030', 'Miami' ),
				'chosen_shipping_methods' => array( 'legacy_local_pickup' ),
			)
		);

		$this->assertSame( array( 'US', 'FL', '33033', 'HOMESTEAD' ), $result['address'] );
		$this->assertTrue( $result['is_local_pickup'] );
	}

	/**
	 * A session where no method was chosen yet may hold something other than a list.
	 */
	public function test_session_without_a_list_of_methods_is_not_local_pickup() {
		$address = array( 'US', 'FL', '33030', 'Miami' );
		$result  = $this->run_without_cart_functions(
			array(
				'address'                 => $address,
				'chosen_shipping_methods' => null,
			)
		);

		$this->assertSame( $address, $result['address'] );
		$this->assertFalse( $result['is_local_pickup'] );
	}
}
