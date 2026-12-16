<?php

/**
 * Unit tests for WC_REST_Connect_Subscription_Activate_Controller.
 */
class WP_Test_WC_REST_Connect_Subscription_Activate_Controller extends WC_Unit_Test_Case {

	/** @var WC_Connect_API_Client_Live $api_client_mock */
	protected $api_client_mock;

	/** @var WC_Connect_Service_Settings_Store $setting_store_mock */
	protected $setting_store_mock;

	/** @var WC_Connect_Logger $connect_logger_mock */
	protected $connect_logger_mock;

	/**
	 * @inherit
	 */
	public static function set_up_before_class() {
		require_once __DIR__ . '/../../../classes/class-wc-connect-api-client-live.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-service-settings-store.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-logger.php';
		require_once __DIR__ . '/../../../classes/class-wc-rest-connect-base-controller.php';
		require_once __DIR__ . '/../../../classes/class-wc-rest-connect-subscription-activate-controller.php';
	}

	/**
	 * Setup the test case.
	 *
	 * @see WC_Unit_Test_Case::setUp()
	 */
	public function set_up() {
		parent::set_up();

		// Only activate_subscription() is mocked, so no request is sent to WooCommerce.com.
		$this->api_client_mock = $this->getMockBuilder( WC_Connect_API_Client_Live::class )
			->disableOriginalConstructor()
			->setMethods( array( 'activate_subscription' ) )
			->getMock();

		$this->setting_store_mock  = $this->createMock( WC_Connect_Service_Settings_Store::class );
		$this->connect_logger_mock = $this->createMock( WC_Connect_Logger::class );
	}

	/**
	 * Build a response in the shape wp_remote_request() returns.
	 *
	 * @param int|string $code HTTP status code.
	 * @param string     $body Response body.
	 * @return array
	 */
	private function http_response( $code, $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Run the controller with the given answer from WooCommerce.com.
	 *
	 * @param array|WP_Error $api_response What activate_subscription() returns.
	 * @return WP_REST_Response|WP_Error
	 */
	private function activate( $api_response ) {
		$this->api_client_mock->expects( $this->once() )
			->method( 'activate_subscription' )
			->with( 'test-key-123' )
			->willReturn( $api_response );

		$controller = new WC_REST_Connect_Subscription_Activate_Controller( $this->api_client_mock, $this->setting_store_mock, $this->connect_logger_mock );
		$request    = new WP_REST_Request( 'POST', '/wc/v1/connect/subscription/test-key-123/activate' );
		$request->set_url_params( array( 'subscription_key' => 'test-key-123' ) );

		return $controller->post( $request );
	}

	/**
	 * Assert the response is the activation_failed error with the given message.
	 *
	 * @param mixed  $actual  Controller result.
	 * @param string $message Expected message.
	 */
	private function assert_activation_failed( $actual, $message ) {
		$this->assertInstanceOf( WP_Error::class, $actual, 'A failed activation must return a WP_Error.' );
		$this->assertSame( 'activation_failed', $actual->get_error_code(), 'A failed activation must use the activation_failed code.' );
		$this->assertSame( $message, $actual->get_error_message(), 'The message shown to the merchant is wrong.' );
		$this->assertSame( array( 'status' => 400 ), $actual->get_error_data(), 'A failed activation must answer HTTP 400.' );
	}

	/**
	 * Expect exactly one log line with the given text.
	 *
	 * @param string $text Expected log text.
	 */
	private function expect_logged_once( $text ) {
		$this->connect_logger_mock->expects( $this->once() )
			->method( 'log' )
			->with( $text, WC_REST_Connect_Subscription_Activate_Controller::class );
	}

	/**
	 * Status codes WooCommerce.com can send for a successful activation.
	 *
	 * @return array
	 */
	public function success_code_provider() {
		return array(
			'integer 200' => array( 200 ),
			'string 200'  => array( '200' ),
		);
	}

	/**
	 * A 200 answer is a successful activation, whether the code is an integer or a string.
	 *
	 * @dataProvider success_code_provider
	 *
	 * @param int|string $code HTTP status code.
	 */
	public function test_200_response_returns_success( $code ) {
		$this->connect_logger_mock->expects( $this->never() )->method( 'log' );

		$actual = $this->activate( $this->http_response( $code, '{"success":true}' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $actual, 'A 200 answer must return a REST response.' );
		$this->assertSame( 200, $actual->get_status(), 'A 200 answer must answer HTTP 200.' );
		$this->assertSame( array( 'success' => true ), $actual->get_data(), 'A 200 answer must report success.' );
	}

	/**
	 * A 200 answer is a success whatever its body says.
	 */
	public function test_200_response_with_already_connected_code_returns_success() {
		$this->connect_logger_mock->expects( $this->never() )->method( 'log' );

		$actual = $this->activate( $this->http_response( 200, '{"code":"already_connected","message":"Already connected."}' ) );

		$this->assertInstanceOf( WP_REST_Response::class, $actual, 'A 200 answer must return a REST response.' );
		$this->assertSame( array( 'success' => true ), $actual->get_data(), 'A 200 answer must report success.' );
	}

	/**
	 * A 2xx answer other than 200 is not a successful activation.
	 */
	public function test_201_response_returns_generic_error() {
		$this->expect_logged_once( 'activation_failed HTTP 201: The subscription could not be activated.' );

		$actual = $this->activate( $this->http_response( 201, '{"success":true}' ) );

		$this->assert_activation_failed( $actual, 'The subscription could not be activated.' );
	}

	/**
	 * A non-200 answer with an error code returns the server's message as an error.
	 */
	public function test_non_200_response_returns_error_with_server_message() {
		$this->expect_logged_once( 'activation_failed HTTP 404: Invalid product key.' );

		$actual = $this->activate( $this->http_response( 404, '{"code":"invalid_product_key","message":"Invalid product key."}' ) );

		$this->assert_activation_failed( $actual, 'Invalid product key.' );
	}

	/**
	 * A non-200 answer with an empty body returns the generic error.
	 */
	public function test_non_200_response_with_empty_body_returns_generic_error() {
		$this->expect_logged_once( 'activation_failed HTTP 500: The subscription could not be activated.' );

		$actual = $this->activate( $this->http_response( 500, '' ) );

		$this->assert_activation_failed( $actual, 'The subscription could not be activated.' );
	}

	/**
	 * A non-200 answer that is not JSON returns the generic error and logs the status, not the body.
	 */
	public function test_non_200_response_with_non_json_body_returns_generic_error() {
		$this->expect_logged_once( 'activation_failed HTTP 500: The subscription could not be activated.' );

		$actual = $this->activate( $this->http_response( 500, '<html><body>Server error</body></html>' ) );

		$this->assert_activation_failed( $actual, 'The subscription could not be activated.' );
	}

	/**
	 * Server messages that cannot be shown to the merchant.
	 *
	 * @return array
	 */
	public function unusable_message_provider() {
		return array(
			'not a string'    => array( '{"code":"expired","message":{"text":"Expired."}}' ),
			'empty string'    => array( '{"code":"expired","message":""}' ),
			'only whitespace' => array( '{"code":"expired","message":"   "}' ),
		);
	}

	/**
	 * A server message that is not a usable string is not passed on.
	 *
	 * @dataProvider unusable_message_provider
	 *
	 * @param string $body Response body.
	 */
	public function test_non_200_response_with_unusable_message_returns_generic_error( $body ) {
		$this->expect_logged_once( 'activation_failed HTTP 403: The subscription could not be activated.' );

		$actual = $this->activate( $this->http_response( 403, $body ) );

		$this->assert_activation_failed( $actual, 'The subscription could not be activated.' );
	}

	/**
	 * A non-200 already_connected answer keeps the already_active error.
	 */
	public function test_non_200_already_connected_response_returns_already_active_error() {
		$this->connect_logger_mock->expects( $this->never() )->method( 'log' );

		$actual = $this->activate( $this->http_response( 400, '{"code":"already_connected","message":"Already connected."}' ) );

		$this->assertInstanceOf( WP_Error::class, $actual );
		$this->assertSame( 'already_active', $actual->get_error_code() );
		$this->assertSame( 'The subscription is already active.', $actual->get_error_message() );
		$this->assertNull( $actual->get_error_data() );
	}

	/**
	 * A WP_Error from the API client is logged and returned as is.
	 */
	public function test_wp_error_from_api_client_is_logged_and_returned() {
		$error = new WP_Error( 'http_request_failed', 'Operation timed out.' );

		$this->connect_logger_mock->expects( $this->once() )
			->method( 'log' )
			->with( $error, WC_REST_Connect_Subscription_Activate_Controller::class );

		$actual = $this->activate( $error );

		$this->assertSame( $error, $actual );
	}
}
