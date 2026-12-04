<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit();
}

if ( class_exists( 'WC_REST_Connect_Subscription_Activate_Controller' ) ) {
	return;
}

class WC_REST_Connect_Subscription_Activate_Controller extends WC_REST_Connect_Base_Controller {
	protected $rest_base = 'connect/subscription/(?P<subscription_key>.+)/activate';

	/**
	 * Activate a WooCommerce.com subscription on this store.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error Success only when WooCommerce.com answers 200.
	 */
	public function post( $request ) {
		$subscription_key = $request['subscription_key'];

		$response = $this->api_client->activate_subscription( $subscription_key );
		if ( is_wp_error( $response ) ) {
			$this->logger->log( $response, __CLASS__ );
			return $response;
		}

		if ( 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_REST_Response(
				array(
					'success' => true,
				)
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['code'] ) && 'already_connected' === $body['code'] ) {
			return new WP_Error(
				'already_active',
				__( 'The subscription is already active.', 'woocommerce-services' )
			);
		}

		$message = isset( $body['message'] ) && is_string( $body['message'] ) && '' !== trim( $body['message'] )
			? $body['message']
			: __( 'The subscription could not be activated.', 'woocommerce-services' );

		$error = new WP_Error( 'activation_failed', $message, array( 'status' => 400 ) );
		$this->logger->log( $error, __CLASS__ );

		return $error;
	}

	/**
	 * Subscriptions belong to the whole store, so the label capability alone is not enough.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public function check_permission( $request ) {
		return $this->check_store_permission( $request );
	}
}
