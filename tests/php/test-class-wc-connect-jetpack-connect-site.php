<?php
/**
 * Tests for the site registration started by the Connect button.
 *
 * @package WooCommerce_Services
 */

require_once __DIR__ . '/class-wcs-test-jetpack-connection.php';

/**
 * WC_Connect_Jetpack::connect_site() runs only when a merchant clicks Connect, so it forces
 * the registration. Jetpack Connection 9.11+ holds back unforced attempts for a while after
 * a failed one and returns the earlier error.
 */
class WP_Test_WC_Connect_Jetpack_Connect_Site extends WC_Unit_Test_Case {

	/**
	 * Registration requests sent to WordPress.com during the test.
	 *
	 * @var string[]
	 */
	private $registration_requests = array();

	/**
	 * Load the class under test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		require_once __DIR__ . '/../../classes/class-wc-connect-jetpack.php';
	}

	/**
	 * Start from a site that is not connected, and fail every registration request.
	 */
	public function set_up() {
		parent::set_up();

		WCS_Test_Jetpack_Connection::reset();
		add_filter( 'pre_http_request', array( $this, 'fail_registration_request' ), 10, 3 );
	}

	/**
	 * Remove the connection state the failed attempts left behind.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fail_registration_request' ), 10 );
		WCS_Test_Jetpack_Connection::reset();

		parent::tear_down();
	}

	/**
	 * Record a registration request and answer it with an error.
	 *
	 * @param false|array|WP_Error $response Response so far.
	 * @param array                $args     Request arguments.
	 * @param string               $url      Request URL.
	 * @return WP_Error
	 */
	public function fail_registration_request( $response, $args, $url ) {
		if ( false !== strpos( $url, 'jetpack.register' ) ) {
			$this->registration_requests[] = $url;
		}

		return new WP_Error( 'http_blocked', 'Blocked in tests' );
	}

	/**
	 * Run connect_site() and return the message it died with.
	 *
	 * @return string
	 */
	private function click_connect() {
		try {
			WC_Connect_Jetpack::connect_site( admin_url() );
		} catch ( WPDieException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'connect_site() must stop when the registration fails.' );
	}

	/**
	 * A second click after a failed registration tries again.
	 */
	public function test_connect_after_a_failed_registration_tries_again() {
		$this->click_connect();
		$this->assertCount( 1, $this->registration_requests, 'The first click must try to register the site.' );

		$this->click_connect();
		$this->assertCount( 2, $this->registration_requests, 'The second click must try again instead of returning the earlier error.' );
	}
}
