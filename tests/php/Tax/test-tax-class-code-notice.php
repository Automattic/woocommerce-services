<?php
/**
 * Tests for Automattic\WCServices\Tax\TaxClassCodeNotice and ProductTaxCodeList.
 *
 * @package WooCommerce\Tests
 */

use Automattic\WCServices\Tax\ProductTaxCodeList;
use Automattic\WCServices\Tax\TaxClassCodeNotice;

/**
 * Class WP_Test_WCServices_Tax_Class_Code_Notice
 */
class WP_Test_WCServices_Tax_Class_Code_Notice extends WC_Unit_Test_Case {

	/**
	 * Codes TaxJar's list answers with in these tests. All are on the shipped copy too.
	 */
	const LISTED = array( '31000', '20010', '81162000A0000', '40030' );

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
	 * Tax classes created by a test, by name.
	 *
	 * @var string[]
	 */
	private $created_classes = array();

	/**
	 * Load required classes before running tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once __DIR__ . '/../../../classes/class-wc-connect-taxjar-integration.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-api-client.php';
		require_once __DIR__ . '/../../../classes/class-wc-connect-logger.php';
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		$this->api_client = $this->getMockBuilder( 'WC_Connect_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->logger = $this->getMockBuilder( 'WC_Connect_Logger' )
			->disableOriginalConstructor()
			->getMock();

		delete_transient( ProductTaxCodeList::TRANSIENT );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'woocommerce_page_wc-settings' );
		$_GET['tab'] = 'tax';
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		foreach ( $this->created_classes as $name ) {
			WC_Tax::delete_tax_class_by( 'name', $name );
		}
		$this->created_classes = array();
		delete_transient( ProductTaxCodeList::TRANSIENT );
		unset( $_GET['tab'] );
		wp_set_current_user( 0 );
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * Add tax classes.
	 *
	 * @param string ...$names Class names.
	 */
	private function add_classes( ...$names ) {
		foreach ( $names as $name ) {
			WC_Tax::create_tax_class( $name );
			$this->created_classes[] = $name;
		}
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
	 * TaxJar's categories answer listing the given codes.
	 *
	 * @param string[] $codes Product tax codes.
	 * @return array
	 */
	private function categories_response( array $codes ) {
		$categories = array();
		foreach ( $codes as $code ) {
			$categories[] = array(
				'name'             => 'Category ' . $code,
				'description'      => 'Description of ' . $code,
				'product_tax_code' => $code,
			);
		}

		return $this->response( 200, array( 'categories' => $categories ) );
	}

	/**
	 * The plugin's own reader of the code a tax class slug sends, the one checkout uses.
	 *
	 * @return callable
	 */
	private function checkout_code_reader() {
		$method = new ReflectionMethod( WC_Connect_TaxJar_Integration::class, 'get_product_tax_code_from_tax_class' );
		$method->setAccessible( true );

		return function ( $tax_class ) use ( $method ) {
			return $method->invoke( null, $tax_class );
		};
	}

	/**
	 * The notice under test.
	 *
	 * @return TaxClassCodeNotice
	 */
	private function notice() {
		return new TaxClassCodeNotice( new ProductTaxCodeList( $this->api_client, $this->logger ), $this->checkout_code_reader() );
	}

	/**
	 * Print the notice and return its HTML.
	 *
	 * @return string
	 */
	private function render() {
		ob_start();
		$this->notice()->render();
		return (string) ob_get_clean();
	}

	/**
	 * TaxJar answers the categories request once with the test codes.
	 */
	private function expect_one_categories_request() {
		$is_get = function ( $args ) {
			return 'GET' === $args['method'];
		};

		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->with( ProductTaxCodeList::CATEGORIES_PATH, $this->callback( $is_get ) )
			->willReturn( $this->categories_response( self::LISTED ) );
	}

	/**
	 * @testdox A tax class ending in a code that isn't on TaxJar's list is named, with "probably".
	 */
	public function test_unlisted_code_at_the_end_is_warned() {
		$this->add_classes( 'Gadgets 12345' );
		$this->expect_one_categories_request();

		$html = $this->render();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Gadgets 12345 ends in 12345, which isn&#039;t in TaxJar&#039;s list of product tax codes. TaxJar will probably tax these products at the general rate.', $html );
	}

	/**
	 * @testdox Tax classes ending in listed codes, digits or with a letter, get no notice.
	 */
	public function test_listed_codes_get_no_notice() {
		$this->add_classes( 'Digital Goods 31000', 'Clothing (20010)', 'SaaS 81162000A0000' );
		$this->expect_one_categories_request();

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox Codes TaxJar accepts though they aren't on its list (99999, 11111) get no notice.
	 */
	public function test_accepted_unlisted_codes_get_no_notice() {
		$this->add_classes( 'Exempt 99999', 'Other 11111' );
		$this->expect_one_categories_request();

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox A listed code that isn't at the end of the name is named, with the name of the class to add.
	 */
	public function test_listed_code_elsewhere_in_the_name_is_warned_with_a_new_name() {
		$this->add_classes( '31000 Digital Goods', 'Software - 81162000a0000 - SaaS' );
		$this->expect_one_categories_request();

		$html = $this->render();

		$this->assertStringContainsString( '31000 Digital Goods contains TaxJar code 31000, but codes are only read from the end of the name. Add a tax class named Digital Goods 31000, move the products from 31000 Digital Goods to it, then remove 31000 Digital Goods.', $html );
		$this->assertStringContainsString( 'Software - 81162000a0000 - SaaS contains TaxJar code 81162000A0000, but codes are only read from the end of the name. Add a tax class named Software - SaaS 81162000A0000, move the products from Software - 81162000a0000 - SaaS to it, then remove Software - 81162000a0000 - SaaS.', $html );
	}

	/**
	 * @testdox The unlisted codes TaxJar accepts (99999, 11111) are named too when they aren't at the end of the name.
	 */
	public function test_accepted_unlisted_codes_elsewhere_in_the_name_are_warned() {
		$this->add_classes( '99999 Exempt', 'Exempt 99999 items', '11111 Other' );
		$this->expect_one_categories_request();

		$html = $this->render();

		$this->assertStringContainsString( '99999 Exempt contains TaxJar code 99999, but codes are only read from the end of the name. Add a tax class named Exempt 99999,', $html );
		$this->assertStringContainsString( 'Exempt 99999 items contains TaxJar code 99999, but codes are only read from the end of the name. Add a tax class named Exempt items 99999,', $html );
		$this->assertStringContainsString( '11111 Other contains TaxJar code 11111, but codes are only read from the end of the name. Add a tax class named Other 11111,', $html );
	}

	/**
	 * @testdox When a class with the suggested name or its slug already exists, the products are moved to that class instead of a new one.
	 */
	public function test_an_existing_class_with_the_suggested_slug_gets_the_products() {
		$this->add_classes( '99999 Exempt', 'Exempt - 99999', '31000 Digital Goods', 'Digital Goods 31000' );
		$this->expect_one_categories_request();

		$warnings = $this->notice()->get_warnings();

		$this->assertEqualsCanonicalizing(
			array(
				'99999 Exempt contains TaxJar code 99999, but codes are only read from the end of the name. Move the products from 99999 Exempt to the tax class Exempt - 99999, then remove 99999 Exempt.',
				'31000 Digital Goods contains TaxJar code 31000, but codes are only read from the end of the name. Move the products from 31000 Digital Goods to the tax class Digital Goods 31000, then remove 31000 Digital Goods.',
			),
			$warnings
		);
	}

	/**
	 * @testdox A class with the suggested name gets the products even when its slug was made under another site language.
	 */
	public function test_an_existing_class_with_the_suggested_name_and_another_slug_gets_the_products() {
		// A German site saves "Bücher 31000" as buecher-31000; sanitize_title() here makes bucher-31000, so only the name matches.
		WC_Tax::create_tax_class( 'Bücher 31000', 'buecher-31000' );
		$this->created_classes[] = 'Bücher 31000';
		$this->add_classes( '31000 Bücher' );
		$this->expect_one_categories_request();

		$this->assertSame(
			array( '31000 Bücher contains TaxJar code 31000, but codes are only read from the end of the name. Move the products from 31000 Bücher to the tax class Bücher 31000, then remove 31000 Bücher.' ),
			$this->notice()->get_warnings()
		);
	}

	/**
	 * @testdox A class that ends in a listed code gets no notice, even with another code earlier in its name.
	 */
	public function test_a_listed_code_at_the_end_wins_over_one_in_the_middle() {
		$this->add_classes( 'Clothing 31000 kids 20010' );
		$this->expect_one_categories_request();

		$this->assertSame( array(), $this->notice()->get_warnings() );
	}

	/**
	 * @testdox A class with two listed codes before its end gets one warning, for the first code.
	 */
	public function test_two_codes_in_the_middle_get_one_warning() {
		$this->add_classes( '31000 20010 Goods' );
		$this->expect_one_categories_request();

		$warnings = $this->notice()->get_warnings();

		$this->assertCount( 1, $warnings );
		$this->assertStringStartsWith( '31000 20010 Goods contains TaxJar code 31000,', $warnings[0] );
	}

	/**
	 * @testdox A quote pair is moved with the code only when it sits right next to it, so quotes around two other words stay.
	 */
	public function test_quotes_around_other_words_stay() {
		$this->add_classes( '"Kids" 20010 "Boys"', "Kids' 20010 's toys" );
		$this->expect_one_categories_request();

		$text = implode( "\n", $this->notice()->get_warnings() );

		$this->assertStringContainsString( 'Add a tax class named "Kids" "Boys" 20010,', $text );
		$this->assertStringContainsString( "Add a tax class named Kids' 's toys 20010,", $text );
	}

	/**
	 * @testdox A code in quotes is moved without leaving the empty quotes behind.
	 */
	public function test_a_code_in_quotes_is_moved_with_its_quotes() {
		$this->add_classes( 'Kids "20010" & co', "Toys '20010' kids", 'Shoes “20010” kids' );
		$this->expect_one_categories_request();

		$warnings = $this->notice()->get_warnings();

		$this->assertCount( 3, $warnings );
		$text = implode( "\n", $warnings );
		$this->assertStringContainsString( 'Add a tax class named Kids & co 20010,', $text );
		$this->assertStringContainsString( 'Add a tax class named Toys kids 20010,', $text );
		$this->assertStringContainsString( 'Add a tax class named Shoes kids 20010,', $text );
	}

	/**
	 * @testdox A code in quotes with spaces inside is moved with its quotes too.
	 */
	public function test_a_code_in_quotes_with_spaces_inside_is_moved_with_its_quotes() {
		$this->add_classes( 'Kids " 20010 " & co', "Toys ' 20010 ' kids", 'Shoes “ 20010 ” kids' );
		$this->expect_one_categories_request();

		$warnings = $this->notice()->get_warnings();

		$this->assertCount( 3, $warnings );
		$text = implode( "\n", $warnings );
		$this->assertStringContainsString( 'Add a tax class named Kids & co 20010,', $text );
		$this->assertStringContainsString( 'Add a tax class named Toys kids 20010,', $text );
		$this->assertStringContainsString( 'Add a tax class named Shoes kids 20010,', $text );
	}

	/**
	 * @testdox A number in the name that isn't on TaxJar's list and isn't at the end is not named.
	 */
	public function test_unlisted_number_elsewhere_in_the_name_is_not_warned() {
		$this->add_classes( '12345 Gadgets' );
		$this->expect_one_categories_request();

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox Stores whose tax classes hold nothing shaped like a code get no notice and send no request.
	 */
	public function test_classes_without_codes_get_no_notice_and_no_request() {
		$this->add_classes( 'Rate 2', 'Books' );
		$this->api_client->expects( $this->never() )->method( 'proxy_request' );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox The notice shows only on the Tax settings screen, so other screens send no request.
	 */
	public function test_only_the_tax_settings_screen_shows_it() {
		$this->add_classes( 'Gadgets 12345' );
		$this->api_client->expects( $this->never() )->method( 'proxy_request' );

		$_GET['tab'] = 'general';
		$this->assertSame( '', $this->render() );

		$_GET['tab'] = 'tax';
		set_current_screen( 'edit-post' );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox Users who can't manage WooCommerce see no notice.
	 */
	public function test_users_who_cant_manage_woocommerce_see_nothing() {
		$this->add_classes( 'Gadgets 12345' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->api_client->expects( $this->never() )->method( 'proxy_request' );

		$this->assertSame( '', $this->render() );
	}

	/**
	 * @testdox TaxJar's list is fetched once and kept for a week.
	 */
	public function test_the_list_is_kept_for_a_week() {
		$this->add_classes( 'Gadgets 12345' );
		$this->expect_one_categories_request();

		$this->render();
		$html = $this->render();

		$this->assertStringContainsString( 'Gadgets 12345 ends in 12345', $html );
		$timeout = (int) get_option( '_transient_timeout_' . ProductTaxCodeList::TRANSIENT );
		$this->assertEqualsWithDelta( time() + WEEK_IN_SECONDS, $timeout, 5 );
	}

	/**
	 * @testdox When TaxJar's list can't be fetched, the shipped copy is used without an error, and the fetch is tried again after an hour.
	 */
	public function test_a_failed_fetch_uses_the_shipped_copy() {
		// 40030 is on the shipped copy; 31001 isn't.
		$this->add_classes( 'Books 40030', 'Gadgets 31001' );
		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->willReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$this->logger->expects( $this->once() )->method( 'log' );

		$html = $this->render();
		$this->render();

		$this->assertStringNotContainsString( 'Books 40030', $html );
		$this->assertStringContainsString( 'Gadgets 31001 ends in 31001', $html );
		$timeout = (int) get_option( '_transient_timeout_' . ProductTaxCodeList::TRANSIENT );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $timeout, 5 );
	}

	/**
	 * @testdox When neither TaxJar's list nor the shipped copy can be read, the fetch waits an hour too instead of running on every Tax settings load.
	 */
	public function test_an_empty_list_waits_for_the_next_try() {
		// What a failed fetch saves for an hour when the shipped copy can't be read.
		set_transient( ProductTaxCodeList::TRANSIENT, array(), ProductTaxCodeList::RETRY_AFTER );
		$this->add_classes( 'Gadgets 12345' );
		$this->api_client->expects( $this->never() )->method( 'proxy_request' );

		$this->assertSame( '', $this->render(), 'No list to compare with, so no warning' );
		$this->assertSame( array(), ( new ProductTaxCodeList( $this->api_client, $this->logger ) )->get_codes() );
	}

	/**
	 * Answers that are not a usable list.
	 *
	 * @return array
	 */
	public function provide_unusable_answers() {
		return array(
			'server error'   => array( 500, array( 'error' => 'Internal Server Error' ) ),
			'not JSON'       => array( 200, '<html>Bad gateway</html>' ),
			'no categories'  => array( 200, array( 'categories' => array() ) ),
			'no usable code' => array(
				200,
				array(
					'categories' => array(
						'not a category',
						array( 'name' => 'No code' ),
						array( 'product_tax_code' => array( '31000' ) ),
						array( 'product_tax_code' => 'not-a-code' ),
					),
				),
			),
		);
	}

	/**
	 * @testdox An answer that isn't a list of codes ($_dataName) also falls back to the shipped copy.
	 * @dataProvider provide_unusable_answers
	 *
	 * @param int   $code HTTP status.
	 * @param mixed $body Body.
	 */
	public function test_an_unusable_answer_uses_the_shipped_copy( $code, $body ) {
		$this->api_client->method( 'proxy_request' )->willReturn( $this->response( $code, $body ) );

		$codes = ( new ProductTaxCodeList( $this->api_client, $this->logger ) )->get_codes();

		$this->assertSame( ProductTaxCodeList::get_shipped_codes(), $codes );
		$this->assertContains( '81162000A0000', $codes );
		$this->assertCount( 868, $codes );
	}

	/**
	 * @testdox From TaxJar's answer only code-shaped product tax codes are kept, in upper case, once each and sorted.
	 */
	public function test_only_code_shaped_codes_are_kept_from_the_answer() {
		$this->api_client->method( 'proxy_request' )->willReturn(
			$this->response(
				200,
				array(
					'categories' => array(
						'not a category',
						array( 'name' => 'No code' ),
						array( 'product_tax_code' => array( '31000' ) ),
						array( 'product_tax_code' => 'not-a-code' ),
						array( 'product_tax_code' => ' 81162000a0000 ' ),
						array( 'product_tax_code' => 40030 ),
						array( 'product_tax_code' => '31000' ),
						array( 'product_tax_code' => '31000' ),
					),
				)
			)
		);
		$this->logger->expects( $this->never() )->method( 'log' );

		$codes = ( new ProductTaxCodeList( $this->api_client, $this->logger ) )->get_codes();

		$this->assertSame( array( '31000', '40030', '81162000A0000' ), $codes );
		$this->assertSame( $codes, get_transient( ProductTaxCodeList::TRANSIENT ) );
	}

	/**
	 * @testdox The fetch of TaxJar's list waits at most 5 seconds, and other requests keep their own time limit.
	 */
	public function test_the_fetch_waits_at_most_five_seconds() {
		$server   = 'https://api.woocommerce.com/';
		$timeouts = array();

		$this->api_client->expects( $this->once() )
			->method( 'proxy_request' )
			->willReturnCallback(
				function () use ( $server, &$timeouts ) {
					$timeouts['categories'] = apply_filters( 'http_request_args', array( 'timeout' => 30 ), $server . ProductTaxCodeList::CATEGORIES_PATH )['timeout'];
					$timeouts['other']      = apply_filters( 'http_request_args', array( 'timeout' => 30 ), $server . 'taxjar/v2/taxes' )['timeout'];

					return $this->categories_response( self::LISTED );
				}
			);

		( new ProductTaxCodeList( $this->api_client, $this->logger ) )->get_codes();

		$this->assertSame( 5, $timeouts['categories'] );
		$this->assertSame( 30, $timeouts['other'] );
		$after = apply_filters( 'http_request_args', array( 'timeout' => 30 ), $server . ProductTaxCodeList::CATEGORIES_PATH );
		$this->assertSame( 30, $after['timeout'], 'The 5 second limit is only for the fetch itself.' );
	}

	/**
	 * @testdox An integration built without a logger still falls back to the shipped copy, with no error.
	 */
	public function test_a_failed_fetch_without_a_logger_uses_the_shipped_copy() {
		$this->api_client->method( 'proxy_request' )->willReturn( new WP_Error( 'http_request_failed', 'timed out' ) );

		$codes = ( new ProductTaxCodeList( $this->api_client, null ) )->get_codes();

		$this->assertSame( ProductTaxCodeList::get_shipped_codes(), $codes );
	}

	/**
	 * @testdox The notice reads codes exactly as checkout sends them: only from the end of the slug, and only code-shaped words.
	 */
	public function test_the_notice_agrees_with_what_checkout_sends() {
		$read = $this->checkout_code_reader();
		$this->assertSame( '12345', $read( 'gadgets-12345' ) );
		$this->assertSame( '', $read( 'rate-2' ) );

		// "Rate 2" sends nothing and holds no code, so it is not named.
		$this->add_classes( 'Rate 2', 'Gadgets 12345' );
		$this->expect_one_categories_request();

		$html = $this->render();
		$this->assertStringNotContainsString( 'Rate 2', $html );
		$this->assertStringContainsString( 'Gadgets 12345', $html );
	}
}
