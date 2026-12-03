<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

if ( class_exists( 'WC_REST_Connect_Shipping_Carriers_Controller' ) ) {
	return;
}

class WC_REST_Connect_Shipping_Carriers_Controller extends WC_REST_Connect_Base_Controller {
	protected $rest_base = 'connect/shipping/carriers';

	/**
	 * Get the store's carrier accounts from the Connect server.
	 *
	 * @return object|WP_Error The server's response body, or the error it returned.
	 */
	public function get() {
		$response = $this->api_client->get_carrier_accounts();
		if ( is_wp_error( $response ) ) {
			$error = new WP_Error(
				$response->get_error_code(),
				$response->get_error_message(),
				array( 'message' => $response->get_error_message() )
			);
			$this->logger->log( $error, __CLASS__ );
			return $error;
		}

		return $response;
	}

	/**
	 * Carrier accounts belong to the whole store, so the label capability alone is not enough.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public function check_permission( $request ) {
		return $this->check_store_permission( $request );
	}
}
