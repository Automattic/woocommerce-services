<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WC_REST_Connect_Account_Settings_Controller' ) ) {
	return;
}

/**
 * Handles the connect account settings REST endpoint.
 */
class WC_REST_Connect_Account_Settings_Controller extends WC_REST_Connect_Base_Controller {

	/**
	 * The settings this route saves. Anything else in the body is ignored.
	 */
	private const SETTINGS_KEYS = array(
		'selected_payment_method_id',
		'enabled',
		'email_receipts',
		'use_last_service',
		'use_last_package',
		'paper_size',
	);

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'connect/account/settings';

	/**
	 * The payment methods store instance.
	 *
	 * @var WC_Connect_Payment_Methods_Store
	 */
	protected $payment_methods_store;

	/**
	 * The account settings instance.
	 *
	 * @var WC_Connect_Account_Settings
	 */
	protected $account_settings;

	/**
	 * Constructor.
	 *
	 * @param WC_Connect_API_Client             $api_client            The API client instance.
	 * @param WC_Connect_Service_Settings_Store $settings_store        The service settings store instance.
	 * @param WC_Connect_Logger                 $logger                The logger instance.
	 * @param WC_Connect_Payment_Methods_Store  $payment_methods_store The payment methods store instance.
	 */
	public function __construct( WC_Connect_API_Client $api_client, WC_Connect_Service_Settings_Store $settings_store, WC_Connect_Logger $logger, WC_Connect_Payment_Methods_Store $payment_methods_store ) {
		parent::__construct( $api_client, $settings_store, $logger );
		$this->payment_methods_store = $payment_methods_store;

		$this->account_settings = new WC_Connect_Account_Settings(
			$settings_store,
			$payment_methods_store
		);
	}

	/**
	 * Get the account settings.
	 *
	 * @return WP_REST_Response The account settings response.
	 */
	public function get() {
		return new WP_REST_Response(
			array_merge(
				array( 'success' => true ),
				$this->account_settings->get()
			),
			200
		);
	}

	/**
	 * Update the account settings.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 * @return WP_Error|WP_REST_Response The response on success, or a WP_Error on failure.
	 */
	public function post( $request ) {
		$settings = $request->get_json_params();

		// No body, a form-encoded body and JSON scalars all arrive as something other than an array.
		// A JSON list, or an object whose keys are all numbers, arrives as a list.
		// [] is let through, as it decodes the same as {}.
		if ( ! is_array( $settings ) || ( ! empty( $settings ) && wp_is_numeric_array( $settings ) ) ) {
			return new WP_Error(
				'invalid_settings',
				__( 'Account settings must be a JSON object.', 'woocommerce-services' ),
				array( 'status' => 400 )
			);
		}

		$known_keys = array_flip( self::SETTINGS_KEYS );
		$settings   = array_intersect_key( $settings, $known_keys );

		if ( ! $this->settings_store->can_user_manage_payment_methods() ) {
			// Ignore the user-provided payment method ID if they don't have permission to change it.
			unset( $settings['selected_payment_method_id'] );
		}

		// The store replaces the saved settings, so start from them: a setting the request leaves
		// out keeps its value. The paper size is left out of the base, so it is saved only when
		// the request sends it.
		$base = array_intersect_key( $this->settings_store->get_account_settings(), $known_keys );
		unset( $base['paper_size'] );

		$result = $this->settings_store->update_account_settings( array_replace( $base, $settings ) );

		if ( is_wp_error( $result ) ) {
			$error = new WP_Error(
				'save_failed',
				sprintf(
					/* translators: %s: error message */
					__( 'Unable to update settings. %s', 'woocommerce-services' ),
					$result->get_error_message()
				),
				array_merge(
					array( 'status' => 400 ),
					$result->get_error_data()
				)
			);
			$this->logger->log( $error, __CLASS__ );
			return $error;
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * The label modal reads these settings, so reading keeps the label check. Changing them
	 * affects the whole store and also needs manage_woocommerce.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public function check_permission( $request ) {
		if ( in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return parent::check_permission( $request );
		}

		return $this->check_store_permission( $request );
	}
}
