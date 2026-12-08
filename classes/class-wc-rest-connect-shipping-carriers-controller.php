<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

if ( class_exists( 'WC_REST_Connect_Shipping_Carriers_Controller' ) ) {
	return;
}

/**
 * REST controller for retrieving the available shipping carriers.
 */
class WC_REST_Connect_Shipping_Carriers_Controller extends WC_REST_Connect_Base_Controller {
	/**
	 * The REST base for this controller.
	 *
	 * @var string
	 */
	protected $rest_base = 'connect/shipping/carriers';

	/**
	 * Get the store's carrier accounts from the Connect server.
	 *
	 * @return WP_REST_Response|WP_Error The carriers list (empty when the server sent no list), or the error it returned.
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

		return new WP_REST_Response(
			array(
				'success'  => true,
				'carriers' => isset( $response->carriers ) && is_array( $response->carriers ) ? $response->carriers : array(),
			)
		);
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
