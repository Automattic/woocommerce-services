<?php

/**
 * Unit tests for WC_REST_Connect_Shipping_Carriers_Controller.
 */
class WP_Test_WC_REST_Connect_Shipping_Carriers_Controller extends WC_Unit_Test_Case {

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
		require_once __DIR__ . '/../../../classes/class-wc-rest-connect-shipping-carriers-controller.php';
	}

	/**
	 * Mock only the client's request() so the controller runs the real client method.
	 */
	public function set_up() {
		$this->api_client_mock = $this->getMockBuilder( WC_Connect_API_Client_Live::class )
			->disableOriginalConstructor()
			->setMethods( array( 'request' ) )
			->getMock();

		$this->setting_store_mock  = $this->createMock( WC_Connect_Service_Settings_Store::class );
		$this->connect_logger_mock = $this->createMock( WC_Connect_Logger::class );
	}

	/**
	 * @testdox GET connect/shipping/carriers returns the carrier accounts from the Connect server.
	 */
	public function test_get() {
		$api_response = json_decode( '{"carriers":[{"id":"ca_123","carrier":"UPS","type":"UpsAccount","account":"A1B2C3"}]}' );

		$this->api_client_mock->expects( $this->once() )
			->method( 'request' )
			->with( 'GET', '/shipping/carriers' )
			->willReturn( $api_response );

		$controller = new WC_REST_Connect_Shipping_Carriers_Controller( $this->api_client_mock, $this->setting_store_mock, $this->connect_logger_mock );

		$this->assertSame( $api_response, $controller->get() );
	}

	/**
	 * @testdox GET connect/shipping/carriers logs and returns an error from the Connect server.
	 */
	public function test_get_with_error() {
		$api_response = new WP_Error( 'error_code_123', 'something is wrong' );

		$this->api_client_mock->expects( $this->once() )
			->method( 'request' )
			->with( 'GET', '/shipping/carriers' )
			->willReturn( $api_response );

		$this->connect_logger_mock->expects( $this->once() )
			->method( 'log' )
			->with( $this->isInstanceOf( WP_Error::class ), WC_REST_Connect_Shipping_Carriers_Controller::class );

		$controller = new WC_REST_Connect_Shipping_Carriers_Controller( $this->api_client_mock, $this->setting_store_mock, $this->connect_logger_mock );
		$actual     = $controller->get();

		$this->assertInstanceOf( WP_Error::class, $actual );
		$this->assertSame( 'error_code_123', $actual->get_error_code() );
		$this->assertSame( 'something is wrong', $actual->get_error_message() );
		$this->assertSame( array( 'message' => 'something is wrong' ), $actual->get_error_data() );
	}
}
