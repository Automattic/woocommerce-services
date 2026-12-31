<?php
/**
 * Runs the taxable address code as wp-admin and WP-Cron requests do: with no
 * wc_get_chosen_shipping_method_ids(). The suite's own process has that function and cannot
 * unload it, so WP_Test_WC_Connect_TaxJar_No_Session runs this file in a PHP process of its own.
 *
 * Reads a JSON object from its first argument: "address" (a taxable address tuple) and, for a
 * request with a session, "chosen_shipping_methods". Prints a JSON object with the filtered
 * "address" and "is_local_pickup".
 *
 * @package WooCommerce_Services
 */

if ( 'cli' !== PHP_SAPI || ! isset( $argv[1] ) ) {
	exit( 1 );
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed -- Stand-ins for WordPress and WooCommerce.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Same.
// phpcs:disable Squiz.Commenting, Generic.CodeAnalysis.UnusedFunctionParameter -- Same.

define( 'ABSPATH', __DIR__ . '/' );

$input = json_decode( $argv[1], true );

function apply_filters( $hook, $value ) {
	return $value;
}

function wc_strtoupper( $value ) {
	return strtoupper( $value );
}

function WC() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- WooCommerce's name.
	static $woocommerce = null;

	if ( null === $woocommerce ) {
		$woocommerce = (object) array( 'session' => null );
	}

	return $woocommerce;
}

if ( array_key_exists( 'chosen_shipping_methods', $input ) ) {
	WC()->session = new class( $input['chosen_shipping_methods'] ) {
		private $chosen;

		public function __construct( $chosen ) {
			$this->chosen = $chosen;
		}

		public function get( $key, $fallback = null ) {
			return 'chosen_shipping_methods' === $key ? $this->chosen : $fallback;
		}
	};
}

require_once __DIR__ . '/../../src/Tax/Address.php';
require_once __DIR__ . '/../../classes/class-wc-connect-taxjar-integration.php';

$integration = new class() extends WC_Connect_TaxJar_Integration {
	public function __construct() {}

	public function get_store_settings() {
		return array(
			'street'   => '1 Store Street',
			'city'     => 'Homestead',
			'state'    => 'FL',
			'country'  => 'US',
			'postcode' => '33033',
		);
	}

	public function chose_local_pickup() {
		return $this->is_local_pickup();
	}
};

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded.
echo json_encode(
	array(
		'address'         => $integration->append_base_address_to_customer_taxable_address( $input['address'] ),
		'is_local_pickup' => $integration->chose_local_pickup(),
	)
);
