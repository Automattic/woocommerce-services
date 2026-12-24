<?php
/**
 * Checks the customer's address with TaxJar's address validation, for tax only.
 *
 * TaxJar places a US address in a tax jurisdiction from its ZIP, ZIP+4, city and
 * street. A customer who types an invented ZIP+4 or misspells the city can be taxed
 * in the wrong place (WOOTAX-315). TaxJar's `v2/addresses/validate` answers with the
 * address as the postal service knows it, including the real ZIP+4, so the tax
 * lookup sends that address instead of the typed one.
 *
 * Only the TaxJar tax request uses the checked address. The address on the order,
 * receipts and invoices stays as the customer typed it, and so do the rate rows the
 * plugin saves, because WooCommerce finds them by the typed address.
 *
 * The check never blocks a tax lookup. When TaxJar can't answer, or answers with
 * nothing usable, the typed address is sent, as before.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Connect_API_Client;
use WC_Connect_TaxJar_Integration;
use WC_Validation;

defined( 'ABSPATH' ) || exit;

/**
 * Customer address validation against TaxJar.
 */
final class CustomerAddressValidator {

	/**
	 * Proxy path of TaxJar's address validation endpoint.
	 */
	const VALIDATE_PATH = 'taxjar/v2/addresses/validate';

	/**
	 * Prefix of the transient that holds the result for one address.
	 */
	const CACHE_PREFIX = 'wcs_tax_addr_';

	/**
	 * How long a result is kept. Short, because it holds a customer's address: long
	 * enough for every step of one checkout. An order keeps its own copy, see OrderTaxAddress.
	 */
	const CACHE_TIME = HOUR_IN_SECONDS;

	/**
	 * Transient set after a failed check, so an outage costs one wait, not one per step.
	 */
	const PAUSE_TRANSIENT = 'wcs_tax_addr_check_paused';

	/**
	 * How long checks are skipped after a failed one.
	 */
	const PAUSE_TIME = 5 * MINUTE_IN_SECONDS;

	/**
	 * Time limit, in seconds, for one check. A shopper may be waiting on it.
	 */
	const TIMEOUT = 5;

	/**
	 * Filter that turns the check off.
	 */
	const ENABLED_FILTER = 'wc_services_validate_customer_tax_address';

	const STATUS_VALIDATED = 'validated';
	const STATUS_NO_MATCH  = 'no_match';
	const STATUS_ERROR     = 'error';

	/**
	 * Client used to reach TaxJar through the Connect server.
	 *
	 * @var WC_Connect_API_Client
	 */
	private $api_client;

	/**
	 * Supplies the log.
	 *
	 * @var WC_Connect_TaxJar_Integration
	 */
	private $taxjar;

	/**
	 * Results of this request, by fingerprint, so a cart totalled many times checks once
	 * even when the object cache drops transients.
	 *
	 * @var array<string, array>
	 */
	private $results_in_request = array();

	/**
	 * Constructor.
	 *
	 * @param WC_Connect_API_Client         $api_client API client.
	 * @param WC_Connect_TaxJar_Integration $taxjar     TaxJar integration.
	 */
	public function __construct( WC_Connect_API_Client $api_client, WC_Connect_TaxJar_Integration $taxjar ) {
		$this->api_client = $api_client;
		$this->taxjar     = $taxjar;
	}

	/**
	 * Fingerprint of an address as typed. A different fingerprint means a different address.
	 * Case doesn't make a different address.
	 *
	 * @param Address $address Address.
	 * @return string
	 */
	public static function fingerprint( Address $address ) {
		return md5(
			wp_json_encode(
				array(
					$address->country(),
					$address->state(),
					$address->postcode(),
					wc_strtoupper( $address->city() ),
					wc_strtoupper( $address->street() ),
				)
			)
		);
	}

	/**
	 * Is this address worth checking?
	 *
	 * Only a US address with a valid ZIP and a street: TaxJar's check is US-only, and a
	 * ZIP without a street (the cart's shipping estimate) can be matched to the wrong
	 * town. A ZIP+4 without its dash, as the REST API can save it, is a valid ZIP. Never the store's own address, which StoreAddressVerifier checks: local
	 * pickup taxes there, and WooCommerce 11.4 fills it in for guests.
	 *
	 * @param Address $address Address the tax lookup would send.
	 * @param Address $store   Store address the tax lookup sends as the origin.
	 * @return bool
	 */
	public function should_check( Address $address, Address $store ) {
		/**
		 * Filters whether the plugin checks a customer's US address with TaxJar's address
		 * validation before it looks up the tax.
		 *
		 * The checked address is used for the tax lookup only. Return false to send the
		 * address as typed, as before 3.7.9.
		 *
		 * @since 3.7.9
		 *
		 * @param bool    $check   Whether to check the address. Default true.
		 * @param Address $address The address as typed.
		 */
		if ( true !== apply_filters( 'wc_services_validate_customer_tax_address', true, $address ) ) {
			return false;
		}

		return 'US' === $address->country()
			&& '' !== $address->state()
			&& '' !== $address->street()
			&& WC_Validation::is_postcode( wc_format_postcode( $address->postcode(), 'US' ), 'US' )
			&& self::fingerprint( $address ) !== self::fingerprint( $store );
	}

	/**
	 * The stored result for an address, without asking TaxJar.
	 *
	 * @param Address $address Address as typed.
	 * @return array|null A result (see check()), or null when there is none.
	 */
	public function get_cached( Address $address ) {
		$fingerprint = self::fingerprint( $address );

		if ( isset( $this->results_in_request[ $fingerprint ] ) ) {
			return $this->results_in_request[ $fingerprint ];
		}

		$result = get_transient( self::CACHE_PREFIX . $fingerprint );

		return self::is_result_for( $result, $fingerprint ) ? $result : null;
	}

	/**
	 * Check an address: the stored result, or ask TaxJar.
	 *
	 * @param Address $address Address as typed.
	 * @return array|null `{for: fingerprint, address: array|null, checked_at: int}`, where
	 *                    `address` is null when TaxJar found no single match. Null when
	 *                    the check failed or is paused after a failure: nothing is known.
	 */
	public function check( Address $address ) {
		$cached = $this->get_cached( $address );
		if ( null !== $cached ) {
			return $cached;
		}

		if ( false !== get_transient( self::PAUSE_TRANSIENT ) ) {
			$this->taxjar->_log( 'Not checking the customer address: a check failed less than ' . ( self::PAUSE_TIME / MINUTE_IN_SECONDS ) . ' minutes ago.' );

			return null;
		}

		$response   = $this->request_validation( $address );
		$classified = self::classify_response( $address, $response );

		if ( self::STATUS_ERROR === $classified['status'] ) {
			set_transient( self::PAUSE_TRANSIENT, time(), self::PAUSE_TIME );
			// Forced, so it is written with logging off: the tax lookup goes on with the typed
			// address and nothing else shows the check failed. TaxJar's answer can repeat
			// the address, so it is logged only when the merchant turned logging on.
			$this->taxjar->logger->log( 'Customer address check failed; using the address as typed: ' . self::describe_response( $response ), 'WCS Tax', true );
			if ( is_array( $response ) ) {
				$this->taxjar->_log( 'Customer address check answer: ' . substr( (string) wp_remote_retrieve_body( $response ), 0, 300 ) );
			}

			return null;
		}

		$fingerprint = self::fingerprint( $address );
		$result      = array(
			'for'        => $fingerprint,
			'address'    => $classified['address'],
			'checked_at' => time(),
		);

		set_transient( self::CACHE_PREFIX . $fingerprint, $result, self::CACHE_TIME );
		$this->results_in_request[ $fingerprint ] = $result;

		$this->taxjar->_log( self::STATUS_VALIDATED === $classified['status'] ? 'Customer address checked: ' . wp_json_encode( $classified['address'] ) : 'Customer address check found no single match in the typed state and ZIP; using the address as typed.' );

		return $result;
	}

	/**
	 * The address to send TaxJar for a result.
	 *
	 * @param array|null $result Result from check() or OrderTaxAddress.
	 * @param Address    $typed  Address as typed.
	 * @return Address The checked address, or the typed one when the result has none.
	 */
	public static function address_for_tax( $result, Address $typed ) {
		if ( ! is_array( $result ) || empty( $result['address'] ) || ! is_array( $result['address'] ) ) {
			return $typed;
		}

		$checked = $result['address'];

		return Address::from_options(
			array(
				'to_country' => (string) ( $checked['country'] ?? '' ),
				'to_state'   => (string) ( $checked['state'] ?? '' ),
				'to_zip'     => (string) ( $checked['zip'] ?? '' ),
				'to_city'    => (string) ( $checked['city'] ?? '' ),
				'to_street'  => (string) ( $checked['street'] ?? '' ),
			)
		);
	}

	/**
	 * Is this a well-formed result for the address with this fingerprint?
	 *
	 * @param mixed  $result      Stored value.
	 * @param string $fingerprint Fingerprint of the typed address.
	 * @return bool
	 */
	public static function is_result_for( $result, $fingerprint ) {
		return is_array( $result )
			&& isset( $result['for'] ) && $fingerprint === $result['for']
			&& array_key_exists( 'address', $result )
			&& ( null === $result['address'] || is_array( $result['address'] ) );
	}

	/**
	 * Turn a TaxJar response into a status and, when there is one, the checked address.
	 *
	 * The checked address is used only when TaxJar returns one address in the typed
	 * state and with the typed 5-digit ZIP. Several different addresses are a guess, and
	 * another state would change whether the store collects tax at all, so both keep the
	 * typed address. Another ZIP-5 keeps the typed address too: the rate rows the plugin
	 * saves are keyed on the typed ZIP, so they would hold another ZIP's rate, and the
	 * customer is never shown the change. The check may correct the +4, the city and the
	 * street, never the ZIP-5.
	 *
	 * @param Address         $address  Address that was checked.
	 * @param array|\WP_Error $response Response from WC_Connect_API_Client::proxy_request().
	 * @return array{status: string, address: array|null}
	 */
	public static function classify_response( Address $address, $response ) {
		$error    = array(
			'status'  => self::STATUS_ERROR,
			'address' => null,
		);
		$no_match = array(
			'status'  => self::STATUS_NO_MATCH,
			'address' => null,
		);

		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return $error;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 404 === $code ) {
			// TaxJar's answer when it can't match the address. Any other 404 (the route
			// missing on the Connect server) says nothing about the address.
			return is_array( $body ) && isset( $body['detail'] ) && 'Resource can not be found' === $body['detail'] ? $no_match : $error;
		}

		if ( 400 === $code ) {
			// An answer about this address, as the tax lookup takes a 400: a shopper's
			// input must not pause the checks of every other shopper.
			return $no_match;
		}

		if ( 200 !== $code || ! is_array( $body ) || ! isset( $body['addresses'] ) || ! is_array( $body['addresses'] ) ) {
			return $error;
		}

		$candidates = array();
		foreach ( $body['addresses'] as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}

			$checked = array(
				'country' => 'US',
				'state'   => self::candidate_field( $candidate, 'state' ),
				'zip'     => self::candidate_field( $candidate, 'zip' ),
				'city'    => self::candidate_field( $candidate, 'city' ),
				'street'  => self::candidate_field( $candidate, 'street' ),
			);

			$candidates[ wc_strtoupper( implode( '|', $checked ) ) ] = $checked;
		}

		if ( 1 !== count( $candidates ) ) {
			return $no_match;
		}

		$checked = reset( $candidates );

		if (
			wc_strtoupper( $checked['state'] ) !== $address->state()
			|| ! WC_Validation::is_postcode( $checked['zip'], 'US' )
			|| self::zip5( $checked['zip'] ) !== self::zip5( $address->postcode() )
			|| '' === $checked['city']
			|| '' === $checked['street']
		) {
			return $no_match;
		}

		$checked['state'] = wc_strtoupper( $checked['state'] );

		return array(
			'status'  => self::STATUS_VALIDATED,
			'address' => $checked,
		);
	}

	/**
	 * The 5-digit ZIP of a US postcode, whatever its +4 looks like (`81323-2100`,
	 * `81323 2100`, `813232100`).
	 *
	 * @param string $zip Postcode.
	 * @return string
	 */
	private static function zip5( $zip ) {
		return substr( preg_replace( '/[^0-9]/', '', (string) $zip ), 0, 5 );
	}

	/**
	 * One field of a candidate, as a trimmed string.
	 *
	 * @param array  $candidate One entry of the response's `addresses`.
	 * @param string $field     Field name.
	 * @return string
	 */
	private static function candidate_field( array $candidate, $field ) {
		return isset( $candidate[ $field ] ) && is_scalar( $candidate[ $field ] ) ? trim( (string) $candidate[ $field ] ) : '';
	}

	/**
	 * Send the address to TaxJar, with a short time limit.
	 *
	 * @param Address $address Address to check.
	 * @return array|\WP_Error
	 */
	private function request_validation( Address $address ) {
		$limit_timeout = static function ( $args, $url ) {
			if ( is_array( $args ) && is_string( $url ) && false !== strpos( $url, self::VALIDATE_PATH ) ) {
				$args['timeout'] = self::TIMEOUT;
			}

			return $args;
		};

		// proxy_request() always sets its own long time limit; shorten it for this one call only.
		add_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX, 2 );

		try {
			return $this->api_client->proxy_request(
				self::VALIDATE_PATH,
				array(
					'method'  => 'POST',
					'headers' => array(
						'Content-Type' => 'application/json',
					),
					'body'    => wp_json_encode(
						array(
							'country' => $address->country(),
							'state'   => $address->state(),
							'zip'     => $address->postcode(),
							'city'    => $address->city(),
							'street'  => $address->street(),
						)
					),
				)
			);
		} finally {
			remove_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX );
		}//end try
	}

	/**
	 * Short description of a failed response for the log, without the body.
	 *
	 * @param array|\WP_Error $response Response.
	 * @return string
	 */
	private static function describe_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_code() . ': ' . $response->get_error_message();
		}

		if ( ! is_array( $response ) ) {
			return 'unexpected response type';
		}

		return 'HTTP ' . wp_remote_retrieve_response_code( $response );
	}
}
