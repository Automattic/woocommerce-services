<?php
/**
 * TaxJar's list of product tax codes.
 *
 * Merchants link a tax class to a TaxJar product category by ending the class name with
 * the category's product tax code. TaxJar answers a code it doesn't know with the general
 * rate and no error, so TaxClassCodeNotice compares the codes in the class names with this
 * list. The list is used only for that warning, never to decide what is sent.
 *
 * It is fetched from TaxJar's `v2/categories` through the Connect server and kept for a
 * week. When it can't be fetched, the copy shipped in taxjar-product-tax-codes.json is used,
 * and the fetch is tried again after an hour.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Connect_API_Client;
use WC_Connect_Logger;

defined( 'ABSPATH' ) || exit;

/**
 * TaxJar's product tax codes, fetched and cached, with a shipped fallback.
 */
final class ProductTaxCodeList {

	/**
	 * Transient holding the list. Not autoloaded: transients with an expiry never are.
	 */
	const TRANSIENT = 'wc_connect_taxjar_product_tax_codes';

	/**
	 * Proxy path of TaxJar's categories endpoint.
	 */
	const CATEGORIES_PATH = 'taxjar/v2/categories';

	/**
	 * How long a fetched list is kept.
	 */
	const KEEP_FOR = WEEK_IN_SECONDS;

	/**
	 * How long to wait before fetching again after a failed fetch.
	 */
	const RETRY_AFTER = HOUR_IN_SECONDS;

	/**
	 * Time limit, in seconds, for the fetch made while the merchant waits on the Tax settings screen.
	 */
	const TIMEOUT = 5;

	/**
	 * The copy of TaxJar's list shipped with the plugin.
	 */
	const SHIPPED_FILE = __DIR__ . '/taxjar-product-tax-codes.json';

	/**
	 * Client used to reach TaxJar through the Connect server.
	 *
	 * @var WC_Connect_API_Client
	 */
	private $api_client;

	/**
	 * Logger for a failed fetch, if the integration has one.
	 *
	 * @var WC_Connect_Logger|null
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * The integration's public api_client and logger properties are passed in. Code outside
	 * this plugin can build the integration without a logger, so it is optional here.
	 *
	 * @param WC_Connect_API_Client  $api_client API client.
	 * @param WC_Connect_Logger|null $logger     Logger.
	 */
	public function __construct( WC_Connect_API_Client $api_client, $logger = null ) {
		$this->api_client = $api_client;
		$this->logger     = $logger instanceof WC_Connect_Logger ? $logger : null;
	}

	/**
	 * TaxJar's product tax codes, in upper case.
	 *
	 * @return string[] Empty when neither TaxJar's list nor the shipped copy could be read.
	 */
	public function get_codes() {
		$cached = get_transient( self::TRANSIENT );
		// An empty list counts too: it is what a failed fetch saves when the shipped copy
		// can't be read, and it must wait for the next try like any other failed fetch.
		if ( is_array( $cached ) ) {
			return array_values( array_map( 'strval', $cached ) );
		}

		$codes = $this->fetch();
		if ( null !== $codes ) {
			set_transient( self::TRANSIENT, $codes, self::KEEP_FOR );
			return $codes;
		}

		$codes = self::get_shipped_codes();
		set_transient( self::TRANSIENT, $codes, self::RETRY_AFTER );

		return $codes;
	}

	/**
	 * The copy of TaxJar's list shipped with the plugin.
	 *
	 * @return string[] Codes in upper case; empty if the file can't be read.
	 */
	public static function get_shipped_codes() {
		static $codes = null;

		if ( null === $codes ) {
			$codes = array();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file shipped with the plugin, not a URL.
			$json = is_readable( self::SHIPPED_FILE ) ? file_get_contents( self::SHIPPED_FILE ) : false;
			$data = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( is_array( $data ) && isset( $data['product_tax_codes'] ) && is_array( $data['product_tax_codes'] ) ) {
				$codes = array_values( array_map( 'strtoupper', array_map( 'strval', $data['product_tax_codes'] ) ) );
			}
		}

		return $codes;
	}

	/**
	 * Fetch the list from TaxJar.
	 *
	 * @return string[]|null Codes in upper case, or null when the answer isn't a usable list.
	 */
	private function fetch() {
		$response = $this->request();

		if ( is_wp_error( $response ) ) {
			$this->log_failure( $response->get_error_code() . ': ' . $response->get_error_message() );
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $body ) || empty( $body['categories'] ) || ! is_array( $body['categories'] ) ) {
			$this->log_failure( 'HTTP ' . $status . ', no list of categories in the answer' );
			return null;
		}

		$codes = array();
		foreach ( $body['categories'] as $category ) {
			if ( ! is_array( $category ) || ! isset( $category['product_tax_code'] ) || ! is_scalar( $category['product_tax_code'] ) ) {
				continue;
			}

			$code = strtoupper( trim( (string) $category['product_tax_code'] ) );
			if ( preg_match( '/^[0-9A-Z]{1,32}$/', $code ) ) {
				$codes[ $code ] = true;
			}
		}

		if ( array() === $codes ) {
			$this->log_failure( 'HTTP ' . $status . ', no product tax codes in the answer' );
			return null;
		}

		// Numeric codes became integer keys.
		$codes = array_map( 'strval', array_keys( $codes ) );
		sort( $codes, SORT_STRING );

		return $codes;
	}

	/**
	 * Ask TaxJar for its categories.
	 *
	 * @return array|\WP_Error
	 */
	private function request() {
		$limit_timeout = static function ( $args, $url ) {
			if ( is_array( $args ) && is_string( $url ) && false !== strpos( $url, self::CATEGORIES_PATH ) ) {
				$args['timeout'] = self::TIMEOUT;
			}

			return $args;
		};

		// proxy_request() always sets its own long time limit; shorten it for this one call only.
		add_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX, 2 );

		try {
			return $this->api_client->proxy_request( self::CATEGORIES_PATH, array( 'method' => 'GET' ) );
		} finally {
			remove_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX );
		}
	}

	/**
	 * Log a failed fetch. Not logger->error(), which also turns on the site-wide error notice.
	 *
	 * @param string $why What went wrong.
	 */
	private function log_failure( $why ) {
		if ( null === $this->logger ) {
			return;
		}

		$this->logger->log( 'TaxJar\'s list of product tax codes could not be fetched, so the copy shipped with the plugin is used (' . $why . ').', 'WCS Tax', true );
	}
}
