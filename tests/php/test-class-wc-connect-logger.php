<?php
/**
 * Tests for WC_Connect_Logger::format_message(), through log() and error().
 *
 * @package WC_Connect
 */

/**
 * Each entry must be one line of bounded length, and ordinary entries must not change.
 */
class WP_Test_WC_Connect_Logger extends WC_Unit_Test_Case {

	/**
	 * Messages written to the WooCommerce log.
	 *
	 * @var array
	 */
	private $logged = array();

	/**
	 * Previous error_log destination, restored after each test.
	 *
	 * @var string|false
	 */
	private $previous_error_log;

	/**
	 * Load the classes under test.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		$classes = __DIR__ . '/../../classes/';
		require_once $classes . 'class-wc-connect-options.php';
		require_once $classes . 'class-wc-connect-logger.php';
		require_once $classes . 'class-wc-connect-error-notice.php';
	}

	/**
	 * Keep log() output away from the test output.
	 */
	public function set_up() {
		parent::set_up();

		// log() also writes to error_log() under WP_DEBUG.
		$this->previous_error_log = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$this->logged             = array();
	}

	/**
	 * Restore error_log and the options touched.
	 */
	public function tear_down() {
		ini_set( 'error_log', (string) $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		WC_Connect_Options::delete_option( 'error_notice' );

		parent::tear_down();
	}

	/**
	 * A logger whose WooCommerce logger records what it is given.
	 *
	 * @return WC_Connect_Logger
	 */
	private function get_logger() {
		$wc_logger = $this->createMock( WC_Logger::class );
		$wc_logger->method( 'add' )->willReturnCallback(
			function ( $handle, $message ) {
				$this->logged[] = $message;
				return true;
			}
		);

		return new WC_Connect_Logger( $wc_logger );
	}

	/**
	 * Log one entry, forced so the logging setting does not matter, and return what was written.
	 *
	 * @param mixed  $message Message.
	 * @param string $context Context.
	 * @return mixed
	 */
	private function log_entry( $message, $context = '' ) {
		$this->get_logger()->log( $message, $context, true );

		$this->assertCount( 1, $this->logged );

		return $this->logged[0];
	}

	/**
	 * Line breaks in the context are written escaped.
	 */
	public function test_line_breaks_in_the_context_are_escaped() {
		$entry = $this->log_entry( 'Address validation errors', "WC_REST\nFAKE ENTRY\r\nEND" );

		$this->assertSame( 'Address validation errors (WC_REST\nFAKE ENTRY\r\nEND)', $entry );
	}

	/**
	 * Line breaks in a message are written escaped.
	 */
	public function test_line_breaks_in_the_message_are_escaped() {
		$entry = $this->log_entry( "first line\nsecond line\r\nthird line", 'WCS Tax' );

		$this->assertSame( 'first line\nsecond line\r\nthird line (WCS Tax)', $entry );
	}

	/**
	 * Line breaks in a WP_Error message, for example text from a server, are written escaped.
	 */
	public function test_line_breaks_in_a_wp_error_message_are_escaped() {
		$error = new WP_Error( 'wcc_server_error_response', "Error: Line one\nLine two\r( 400 )" );

		$entry = $this->log_entry( $error, 'WC_REST_Connect_Shipping_Carriers_Controller' );

		$this->assertSame( 'wcc_server_error_response Error: Line one\nLine two\r( 400 ) (WC_REST_Connect_Shipping_Carriers_Controller)', $entry );
	}

	/**
	 * Other control characters and the Unicode line separators are written as wp_json_encode() writes them.
	 */
	public function test_other_control_characters_are_escaped() {
		$entry = $this->log_entry( "a\tb\x00c\x1b[31md\x08e\x0cf\x7fg\xE2\x80\xA8h\xE2\x80\xA9i", "ctx\x01" );

		// DEL (0x7f) is not a control character for JSON and stays as it is. The line separators
		// are built from a backslash (chr 92) so the expected text stays plain ASCII.
		$line_separator      = chr( 92 ) . 'u2028';
		$paragraph_separator = chr( 92 ) . 'u2029';
		$this->assertSame( 'a\tb\u0000c\u001b[31md\be\ff' . "\x7f" . 'g' . $line_separator . 'h' . $paragraph_separator . 'i (ctx\u0001)', $entry );
	}

	/**
	 * A context over the limit is cut and marked with its original length.
	 */
	public function test_long_context_is_cut_and_marked() {
		$entry = $this->log_entry( 'short', str_repeat( 'c', 5000 ) );

		$this->assertSame( 'short (' . str_repeat( 'c', 2048 ) . ' ... [cut, 5000 bytes])', $entry );
	}

	/**
	 * A context of exactly the limit is not cut.
	 */
	public function test_context_at_the_limit_is_not_cut() {
		$context = str_repeat( 'c', 2048 );

		$this->assertSame( 'short (' . $context . ')', $this->log_entry( 'short', $context ) );
	}

	/**
	 * A message over the limit is cut and marked with its original length.
	 */
	public function test_long_message_is_cut_and_marked() {
		$entry = $this->log_entry( str_repeat( 'm', 70000 ), 'WCS Tax' );

		$this->assertSame( str_repeat( 'm', 65536 ) . ' ... [cut, 70000 bytes] (WCS Tax)', $entry );
	}

	/**
	 * A message of exactly the limit is not cut.
	 */
	public function test_message_at_the_limit_is_not_cut() {
		$message = str_repeat( 'm', 65536 );

		$this->assertSame( $message . ' (WCS Tax)', $this->log_entry( $message, 'WCS Tax' ) );
	}

	/**
	 * The limit counts the original bytes, and the kept part is escaped after the cut.
	 */
	public function test_limit_counts_the_original_bytes() {
		$entry = $this->log_entry( 'short', "a\n" . str_repeat( 'c', 3000 ) );

		$this->assertSame( 'short (a\n' . str_repeat( 'c', 2046 ) . ' ... [cut, 3002 bytes])', $entry );
	}

	/**
	 * The cut never splits a multibyte character.
	 */
	public function test_cut_does_not_split_a_multibyte_character() {
		// 2047 bytes, then a 3-byte euro sign across the 2048-byte limit.
		$entry = $this->log_entry( 'short', str_repeat( 'c', 2047 ) . "\xE2\x82\xAC" . 'tail' );

		$this->assertSame( 'short (' . str_repeat( 'c', 2047 ) . ' ... [cut, 2054 bytes])', $entry );
	}

	/**
	 * Under WP_DEBUG the PHP error log gets the same one-line text.
	 */
	public function test_error_log_gets_the_same_one_line_text() {
		$this->assertTrue( defined( 'WP_DEBUG' ) && WP_DEBUG, 'This test needs WP_DEBUG, which makes log() call error_log().' );
		$error_log = wp_tempnam( 'wcs-logger' );
		ini_set( 'error_log', $error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		$entry = $this->log_entry( "first\nFAKE ENTRY", "WC_REST\rX" );

		$written = (string) file_get_contents( $error_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		unlink( $error_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		$this->assertSame( 'first\nFAKE ENTRY (WC_REST\rX)', $entry );
		$this->assertStringContainsString( $entry, $written );
		$this->assertSame( 1, substr_count( $written, "\n" ) );
	}

	/**
	 * Entries without control characters and within the limits are written exactly as before.
	 *
	 * @dataProvider provide_ordinary_entries
	 *
	 * @param mixed  $message  Message.
	 * @param string $context  Context.
	 * @param string $expected Entry written.
	 */
	public function test_ordinary_entries_are_unchanged( $message, $context, $expected ) {
		$this->assertSame( $expected, $this->log_entry( $message, $context ) );
	}

	/**
	 * Ordinary entries, including the ones the REST error log already encodes.
	 *
	 * @return array
	 */
	public function provide_ordinary_entries() {
		return array(
			'plain message, class context' => array( 'Successfully loaded service schemas from server response.', 'WC_Connect_Service_Schemas_Store', 'Successfully loaded service schemas from server response. (WC_Connect_Service_Schemas_Store)' ),
			'no context'                   => array( 'Logging enabled', '', 'Logging enabled' ),
			'non-ASCII'                    => array( "Z\xC3\xBCrich \xE2\x80\x93 \xE6\x9D\xB1\xE4\xBA\xAC \xE2\x82\xAC", 'WCS Tax', "Z\xC3\xBCrich \xE2\x80\x93 \xE6\x9D\xB1\xE4\xBA\xAC \xE2\x82\xAC (WCS Tax)" ),
			'json_encode output'           => array( '{"url":"https:\/\/x\/y","n":"a\nb"}', 'WCS Tax', '{"url":"https:\/\/x\/y","n":"a\nb"} (WCS Tax)' ),
			'plain WP_Error'               => array( new WP_Error( 'rest_invalid_json', 'Invalid JSON body passed.' ), 'POST "/wc/v1/connect/self-help"', 'rest_invalid_json Invalid JSON body passed. (POST "/wc/v1/connect/self-help")' ),
			'REST error log body line'     => array( 'POST "/wc/v1/connect/self-help"', 'body, 18 bytes: "{bad\nFAKE LOG LINE"', 'POST "/wc/v1/connect/self-help" (body, 18 bytes: "{bad\nFAKE LOG LINE")' ),
		);
	}

	/**
	 * Invalid UTF-8 is written as it is, as before.
	 */
	public function test_invalid_utf8_is_unchanged() {
		$this->assertSame( "bad\xFF\xFEbytes (ctx\xC3)", $this->log_entry( "bad\xFF\xFEbytes", "ctx\xC3" ) );
	}

	/**
	 * A message that is not a string is passed on as before.
	 */
	public function test_non_string_message_is_unchanged() {
		$this->assertSame( 42, $this->log_entry( 42 ) );
	}

	/**
	 * error() still stores the raw message for the admin notice.
	 */
	public function test_error_stores_the_raw_message_as_the_notice() {
		$this->get_logger()->error( "first\nsecond", 'WCS Tax' );

		$this->assertCount( 1, $this->logged );
		$this->assertSame( "first\nsecond", WC_Connect_Options::get_option( 'error_notice' ) );
	}
}
