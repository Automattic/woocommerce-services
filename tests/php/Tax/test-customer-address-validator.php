<?php
/**
 * Tests for Automattic\WCServices\Tax\CustomerAddressValidator.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\Tax\Address;
use Automattic\WCServices\Tax\CustomerAddressValidator;

/**
 * Class WP_Test_WCServices_Tax_Customer_Address_Validator
 *
 * The addresses are the ones measured on WOOTAX-315: in ZIP 81323 (Dolores, CO) the
 * real ZIP+4 is what places an address in or out of town.
 */
class WP_Test_WCServices_Tax_Customer_Address_Validator extends WC_Unit_Test_Case {

	/**
	 * TaxJar's 404 body when it can't match an address, as recorded from the live API.
	 */
	const TAXJAR_NOT_FOUND = array(
		'detail' => 'Resource can not be found',
		'status' => 404,
		'error'  => 'Not Found',
	);

	/**
	 * The System Under Test.
	 *
	 * @var CustomerAddressValidator
	 */
	private $sut;

	/**
	 * Mocked API client.
	 *
	 * @var WC_Connect_API_Client|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $api_client;

	/**
	 * Mocked logger.
	 *
	 * @var WC_Connect_Logger|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logger;

	/**
	 * Load required classes before running tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-tracks.php';
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		// The suite turns the check off (tests/php/bootstrap.php); these tests are about it.
		remove_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );

		$this->api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();

		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )
			->disableOriginalConstructor()
			->getMock();

		$taxjar = new WC_Connect_TaxJar_Integration( $this->api_client, $this->logger, 'https://example.com', $tracks );

		$this->sut = new CustomerAddressValidator( $this->api_client, $taxjar );
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%wcs_tax_addr_%'" );
		wp_cache_flush();

		parent::tear_down();
	}

	/**
	 * A response shaped like WC_Connect_API_Client::proxy_request()'s.
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $body Body; arrays are JSON-encoded.
	 * @return array
	 */
	private function response( $code, $body ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => is_array( $body ) ? wp_json_encode( $body ) : $body,
		);
	}

	/**
	 * An address as a customer typed it.
	 *
	 * @param string $postcode ZIP.
	 * @param string $city     City.
	 * @param string $street   Street.
	 * @param string $state    State.
	 * @param string $country  Country.
	 * @return Address
	 */
	private function typed( $postcode = '81323', $city = 'Dolores', $street = '1000 Railroad Ave N', $state = 'CO', $country = 'US' ) {
		return Address::from_options(
			array(
				'to_country' => $country,
				'to_state'   => $state,
				'to_zip'     => $postcode,
				'to_city'    => $city,
				'to_street'  => $street,
			)
		);
	}

	/**
	 * The store address the tests compare against.
	 *
	 * @return Address
	 */
	private function store() {
		return Address::from_options(
			array(
				'to_country' => 'US',
				'to_state'   => 'CO',
				'to_zip'     => '80202',
				'to_city'    => 'Denver',
				'to_street'  => '1 Store St',
			)
		);
	}

	/**
	 * TaxJar's match for the in-town Dolores address.
	 *
	 * @return array
	 */
	private static function in_town_match() {
		return array(
			'zip'     => '81323-9733',
			'street'  => '1000 Railroad Ave N',
			'state'   => 'CO',
			'country' => 'US',
			'city'    => 'Dolores',
		);
	}

	// -------------------------------------------------------------------------
	// classify_response()
	// -------------------------------------------------------------------------

	/**
	 * @testdox One match in the typed state is used, with its ZIP+4.
	 */
	public function test_one_match_in_same_state_is_validated() {
		$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( self::in_town_match() ) ) ) );

		$this->assertSame( CustomerAddressValidator::STATUS_VALIDATED, $result['status'] );
		$this->assertSame(
			array(
				'country' => 'US',
				'state'   => 'CO',
				'zip'     => '81323-9733',
				'city'    => 'Dolores',
				'street'  => '1000 Railroad Ave N',
			),
			$result['address']
		);
	}

	/**
	 * @testdox The same match listed twice counts as one.
	 */
	public function test_duplicate_matches_count_as_one() {
		$match  = self::in_town_match();
		$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( $match, $match ) ) ) );

		$this->assertSame( CustomerAddressValidator::STATUS_VALIDATED, $result['status'] );
	}

	/**
	 * @testdox Several different matches are not guessed between.
	 */
	public function test_several_matches_are_no_match() {
		$other        = self::in_town_match();
		$other['zip'] = '81323-9704';

		$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( self::in_town_match(), $other ) ) ) );

		$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, $result['status'] );
		$this->assertNull( $result['address'] );
	}

	/**
	 * @testdox A match in another state is not used: it would change whether the store collects tax.
	 */
	public function test_match_in_other_state_is_no_match() {
		$match          = self::in_town_match();
		$match['state'] = 'UT';

		$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( $match ) ) ) );

		$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, $result['status'] );
	}

	/**
	 * @testdox A match with a ZIP that isn't a US ZIP, or without a city or street, is not used.
	 */
	public function test_incomplete_match_is_no_match() {
		foreach ( array(
			'zip'    => '8132',
			'city'   => '',
			'street' => '',
		) as $field => $value ) {
			$match           = self::in_town_match();
			$match[ $field ] = $value;

			$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( $match ) ) ) );

			$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, $result['status'], $field );
		}
	}

	/**
	 * @testdox A lower-case state in the match is compared and kept upper case.
	 */
	public function test_match_state_is_upper_cased() {
		$match          = self::in_town_match();
		$match['state'] = 'co';

		$result = CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array( $match ) ) ) );

		$this->assertSame( CustomerAddressValidator::STATUS_VALIDATED, $result['status'] );
		$this->assertSame( 'CO', $result['address']['state'] );
	}

	/**
	 * @testdox A match with another ZIP-5 is not used: the address is taxed as typed.
	 */
	public function test_match_with_other_zip5_is_no_match() {
		// Cezary's mock on services#3126: 81323 Dolores answered with 81321 Cortez.
		$cortez = array(
			'zip'     => '81321-2924',
			'street'  => '1000 Railroad Ave N',
			'state'   => 'CO',
			'country' => 'US',
			'city'    => 'Cortez',
		);

		foreach ( array( '81323', '81323-2100', '813232100' ) as $typed_zip ) {
			$result = CustomerAddressValidator::classify_response( $this->typed( $typed_zip ), $this->response( 200, array( 'addresses' => array( $cortez ) ) ) );

			$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, $result['status'], $typed_zip );
			$this->assertNull( $result['address'], $typed_zip );
		}
	}

	/**
	 * @testdox A match with the typed ZIP-5 is used when it corrects the +4, the city or the street.
	 */
	public function test_match_with_same_zip5_corrects_plus4_city_and_street() {
		$typed = array(
			'invented +4'                => $this->typed( '81323-2100' ),
			'+4 as WooCommerce saves it' => $this->typed( '813232100' ),
			'misspelled city'            => $this->typed( '81323', 'Dolorez' ),
			'short street'               => $this->typed( '81323', 'Dolores', '1000 Railroad Ave' ),
		);

		foreach ( $typed as $name => $address ) {
			$result = CustomerAddressValidator::classify_response( $address, $this->response( 200, array( 'addresses' => array( self::in_town_match() ) ) ) );

			$this->assertSame( CustomerAddressValidator::STATUS_VALIDATED, $result['status'], $name );
			$this->assertSame( '81323-9733', $result['address']['zip'], $name );
			$this->assertSame( 'Dolores', $result['address']['city'], $name );
			$this->assertSame( '1000 Railroad Ave N', $result['address']['street'], $name );
		}
	}

	/**
	 * @testdox TaxJar's 404 and an empty list mean no match.
	 */
	public function test_not_found_and_empty_list_are_no_match() {
		$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, CustomerAddressValidator::classify_response( $this->typed(), $this->response( 404, self::TAXJAR_NOT_FOUND ) )['status'] );
		$this->assertSame( CustomerAddressValidator::STATUS_NO_MATCH, CustomerAddressValidator::classify_response( $this->typed(), $this->response( 200, array( 'addresses' => array() ) ) )['status'] );
	}

	/**
	 * @testdox A failed request, another 404, a rate limit, a server error or an unreadable answer is an error.
	 */
	public function test_failures_are_errors() {
		$responses = array(
			'wp_error'    => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
			'route_404'   => $this->response( 404, '<!DOCTYPE html><pre>Cannot POST /taxjar/v2/addresses/validate</pre>' ),
			'rate_limit'  => $this->response(
				429,
				array(
					'error'  => 'Too Many Requests',
					'detail' => 'You have exceeded your API rate limit.',
					'status' => 429,
				)
			),
			'server_500'  => $this->response( 500, array( 'error' => 'Internal Server Error' ) ),
			'no_list'     => $this->response( 200, array( 'tax' => array() ) ),
			'not_json'    => $this->response( 200, 'not json' ),
			'not_a_reply' => 'nonsense',
		);

		foreach ( $responses as $name => $response ) {
			$this->assertSame( CustomerAddressValidator::STATUS_ERROR, CustomerAddressValidator::classify_response( $this->typed(), $response )['status'], $name );
		}
	}

	// -------------------------------------------------------------------------
	// should_check()
	// -------------------------------------------------------------------------

	/**
	 * @testdox A full US address is checked.
	 */
	public function test_full_us_address_is_checked() {
		$this->assertTrue( $this->sut->should_check( $this->typed(), $this->store() ) );
		$this->assertTrue( $this->sut->should_check( $this->typed( '81323-9733' ), $this->store() ), 'ZIP+4' );
		$this->assertTrue( $this->sut->should_check( $this->typed( '813239733' ), $this->store() ), 'ZIP+4 as WooCommerce saves it' );
	}

	/**
	 * @testdox Addresses outside the US, without a street or state, or with a ZIP that isn't valid are not checked.
	 */
	public function test_incomplete_or_foreign_address_is_not_checked() {
		$this->assertFalse( $this->sut->should_check( $this->typed( 'M5V 2T6', 'Toronto', '1 King St', 'ON', 'CA' ), $this->store() ), 'outside the US' );
		$this->assertFalse( $this->sut->should_check( $this->typed( '81323', 'Dolores', '' ), $this->store() ), 'no street' );
		$this->assertFalse( $this->sut->should_check( $this->typed( '81323', 'Dolores', '1 Main St', '' ), $this->store() ), 'no state' );
		$this->assertFalse( $this->sut->should_check( $this->typed( '8132' ), $this->store() ), 'invalid ZIP' );
	}

	/**
	 * @testdox The store's own address is not checked, whatever the case of its street.
	 */
	public function test_store_address_is_not_checked() {
		$this->assertFalse( $this->sut->should_check( $this->typed( '80202', 'Denver', '1 STORE ST' ), $this->store() ) );
	}

	/**
	 * @testdox The filter turns the check off.
	 */
	public function test_filter_turns_check_off() {
		add_filter( CustomerAddressValidator::ENABLED_FILTER, '__return_false' );

		$this->assertFalse( $this->sut->should_check( $this->typed(), $this->store() ) );
	}

	// -------------------------------------------------------------------------
	// check()
	// -------------------------------------------------------------------------

	/**
	 * @testdox An address is sent to TaxJar's address validation once; later checks use the stored result.
	 */
	public function test_check_asks_once_and_caches() {
		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->with(
				'taxjar/v2/addresses/validate',
				$this->callback(
					function ( $args ) {
						$body = json_decode( $args['body'], true );

						return 'POST' === $args['method']
							&& 'US' === $body['country']
							&& 'CO' === $body['state']
							&& '81323' === $body['zip']
							&& 'DOLORES' === strtoupper( $body['city'] )
							&& '1000 Railroad Ave N' === $body['street'];
					}
				)
			)
			->willReturn( $this->response( 200, array( 'addresses' => array( self::in_town_match() ) ) ) );

		$first = $this->sut->check( $this->typed() );
		$this->assertSame( '81323-9733', $first['address']['zip'] );
		$this->assertSame( CustomerAddressValidator::fingerprint( $this->typed() ), $first['for'] );

		// A new object, as in the next request: the transient answers.
		$tracks = $this->getMockBuilder( 'WC_Connect_Tracks' )->disableOriginalConstructor()->getMock();
		$next   = new CustomerAddressValidator( $this->api_client, new WC_Connect_TaxJar_Integration( $this->api_client, $this->logger, 'https://example.com', $tracks ) );

		$this->assertSame( $first, $next->check( $this->typed() ) );
		$this->assertSame( $first, $next->get_cached( $this->typed() ) );
	}

	/**
	 * @testdox No match is stored too, so the address isn't sent again.
	 */
	public function test_no_match_is_cached() {
		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->willReturn( $this->response( 404, self::TAXJAR_NOT_FOUND ) );

		$result = $this->sut->check( $this->typed() );
		$this->assertIsArray( $result );
		$this->assertNull( $result['address'] );

		$this->assertSame( $result, $this->sut->check( $this->typed() ) );
	}

	/**
	 * @testdox A failed check returns nothing, is logged, and pauses checks of every address for a few minutes.
	 */
	public function test_failed_check_pauses_checks() {
		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->willReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$this->logger->expects( $this->once() )
			->method( 'log' )
			->with( $this->stringContains( 'Customer address check failed' ), 'WCS Tax', true );

		$this->assertNull( $this->sut->check( $this->typed() ) );
		$this->assertNull( $this->sut->check( $this->typed( '81323', 'Dolores', '18680 Highway 145' ) ), 'another address is not sent while paused' );
		$this->assertNull( $this->sut->get_cached( $this->typed() ), 'a failure is not stored as a result' );
	}

	/**
	 * @testdox A 400 is an answer about the typed address: no match, stored for that address, and checks of other addresses go on.
	 */
	public function test_bad_request_is_no_match_and_does_not_pause() {
		$this->api_client->expects( $this->exactly( 2 ) )
			->method( 'proxy_request' )
			->willReturn(
				$this->response(
					400,
					array(
						'error'  => 'Bad Request',
						'detail' => 'zip 81323 is not used within state CO',
						'status' => 400,
					)
				)
			);
		$this->logger->expects( $this->never() )->method( 'log' );

		$result = $this->sut->check( $this->typed() );
		$this->assertIsArray( $result );
		$this->assertNull( $result['address'] );
		$this->assertSame( $result, $this->sut->check( $this->typed() ), 'stored for the address' );

		$this->assertIsArray( $this->sut->check( $this->typed( '81323', 'Dolores', '18680 Highway 145' ) ), 'another address is still checked' );
		$this->assertFalse( get_transient( CustomerAddressValidator::PAUSE_TRANSIENT ) );
	}

	/**
	 * @testdox The failure line written with logging off doesn't keep TaxJar's answer, which can repeat the address.
	 */
	public function test_failure_log_line_leaves_out_the_answer() {
		$this->api_client->method( 'proxy_request' )->willReturn(
			$this->response(
				500,
				array(
					'error'  => 'Internal Server Error',
					'detail' => 'Could not validate 1000 Railroad Ave N, Dolores, CO 81323',
				)
			)
		);
		$this->logger->expects( $this->once() )
			->method( 'log' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'Customer address check failed' ),
					$this->stringContains( 'HTTP 500' ),
					$this->logicalNot( $this->stringContains( 'Railroad' ) )
				),
				'WCS Tax',
				true
			);

		$this->assertNull( $this->sut->check( $this->typed() ) );
	}

	/**
	 * @testdox The check has a short time limit of its own.
	 */
	public function test_check_has_short_timeout() {
		$timeout = null;
		$this->api_client->method( 'proxy_request' )->willReturnCallback(
			function ( $path ) use ( &$timeout ) {
				$args    = apply_filters( 'http_request_args', array( 'timeout' => 60 ), 'https://api.woocommerce.com/' . $path );
				$timeout = $args['timeout'];

				return $this->response( 200, array( 'addresses' => array( self::in_town_match() ) ) );
			}
		);

		$this->sut->check( $this->typed() );

		$this->assertSame( CustomerAddressValidator::TIMEOUT, $timeout );
		$after = apply_filters( 'http_request_args', array( 'timeout' => 60 ), 'https://api.woocommerce.com/taxjar/v2/addresses/validate' );
		$this->assertSame( 60, $after['timeout'], 'the limit is removed after the check' );
	}

	// -------------------------------------------------------------------------
	// address_for_tax()
	// -------------------------------------------------------------------------

	/**
	 * @testdox The checked address replaces the typed one; no result or no match keeps the typed one.
	 */
	public function test_address_for_tax() {
		$typed = $this->typed( '81323-2100', 'Dolorez' );

		$checked = CustomerAddressValidator::address_for_tax(
			array(
				'for'     => CustomerAddressValidator::fingerprint( $typed ),
				'address' => array(
					'country' => 'US',
					'state'   => 'CO',
					'zip'     => '81323-9733',
					'city'    => 'Dolores',
					'street'  => '1000 Railroad Ave N',
				),
			),
			$typed
		);

		$this->assertSame(
			array(
				'to_country' => 'US',
				'to_state'   => 'CO',
				'to_zip'     => '81323-9733',
				'to_city'    => 'Dolores',
				'to_street'  => '1000 Railroad Ave N',
			),
			$checked->to_taxjar_body()
		);
		$this->assertSame( $typed, CustomerAddressValidator::address_for_tax( null, $typed ) );
		$this->assertSame(
			$typed,
			CustomerAddressValidator::address_for_tax(
				array(
					'for'     => 'x',
					'address' => null,
				),
				$typed
			)
		);
	}
}
