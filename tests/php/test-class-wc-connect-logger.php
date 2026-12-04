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
	 * Other control characters and the Unicode line breaks are written as wp_json_encode() writes them.
	 */
	public function test_other_control_characters_are_escaped() {
		$entry = $this->log_entry( "a\tb\x00c\x1b[31md\x08e\x0cf\x7fg\xE2\x80\xA8h\xE2\x80\xA9i\xC2\x85j", "ctx\x01" );

		// DEL (0x7f) is not a control character for JSON and stays as it is.
		$this->assertSame( 'a\tb\u0000c\u001b[31md\be\ff' . "\x7f" . 'g\u2028h\u2029i\u0085j (ctx\u0001)', $entry );
	}

	/**
	 * Each character the logger escapes, alone in a message and in a context.
	 *
	 * @dataProvider provide_escaped_characters
	 *
	 * @param string $character Raw character.
	 * @param string $escaped   Text written in its place.
	 */
	public function test_each_escaped_character( $character, $escaped ) {
		$entry = $this->log_entry( 'a' . $character . 'b', $character );

		$this->assertSame( 'a' . $escaped . 'b (' . $escaped . ')', $entry, 'Character ' . bin2hex( $character ) . ' is not escaped as wp_json_encode() writes it.' );
	}

	/**
	 * The 32 control characters and the three Unicode line breaks, with the text written for each.
	 *
	 * @return array
	 */
	public function provide_escaped_characters() {
		return array(
			'0x00'     => array( "\x00", '\u0000' ),
			'0x01'     => array( "\x01", '\u0001' ),
			'0x02'     => array( "\x02", '\u0002' ),
			'0x03'     => array( "\x03", '\u0003' ),
			'0x04'     => array( "\x04", '\u0004' ),
			'0x05'     => array( "\x05", '\u0005' ),
			'0x06'     => array( "\x06", '\u0006' ),
			'0x07'     => array( "\x07", '\u0007' ),
			'0x08'     => array( "\x08", '\b' ),
			'0x09'     => array( "\x09", '\t' ),
			'0x0a'     => array( "\x0a", '\n' ),
			'0x0b'     => array( "\x0b", '\u000b' ),
			'0x0c'     => array( "\x0c", '\f' ),
			'0x0d'     => array( "\x0d", '\r' ),
			'0x0e'     => array( "\x0e", '\u000e' ),
			'0x0f'     => array( "\x0f", '\u000f' ),
			'0x10'     => array( "\x10", '\u0010' ),
			'0x11'     => array( "\x11", '\u0011' ),
			'0x12'     => array( "\x12", '\u0012' ),
			'0x13'     => array( "\x13", '\u0013' ),
			'0x14'     => array( "\x14", '\u0014' ),
			'0x15'     => array( "\x15", '\u0015' ),
			'0x16'     => array( "\x16", '\u0016' ),
			'0x17'     => array( "\x17", '\u0017' ),
			'0x18'     => array( "\x18", '\u0018' ),
			'0x19'     => array( "\x19", '\u0019' ),
			'0x1a'     => array( "\x1a", '\u001a' ),
			'0x1b'     => array( "\x1b", '\u001b' ),
			'0x1c'     => array( "\x1c", '\u001c' ),
			'0x1d'     => array( "\x1d", '\u001d' ),
			'0x1e'     => array( "\x1e", '\u001e' ),
			'0x1f'     => array( "\x1f", '\u001f' ),
			'NEL'      => array( "\xC2\x85", '\u0085' ),
			'LINE SEP' => array( "\xE2\x80\xA8", '\u2028' ),
			'PARA SEP' => array( "\xE2\x80\xA9", '\u2029' ),
		);
	}

	/**
	 * Several escaped characters next to each other, with backslashes, quotes and DEL left as they are.
	 */
	public function test_mixed_text_is_escaped() {
		$entry = $this->log_entry( "<p>\r\n\t\"C:\\dir\" \x7f\xC2\x85\xE2\x80\xA8\xE2\x80\xA9\x00</p>\n", 'WCS Tax' );

		$this->assertSame( '<p>\r\n\t"C:\dir" ' . "\x7f" . '\u0085\u2028\u2029\u0000</p>\n (WCS Tax)', $entry, 'Mixed text is not escaped as before.' );
	}

	/**
	 * Invalid UTF-8, including broken parts of the Unicode line breaks, is kept as it is around escaped characters.
	 */
	public function test_invalid_utf8_around_escaped_characters() {
		$entry = $this->log_entry( "bad\xFF\n\xC2\xE2\x80\n\xE2\x80\xE2\x80\xA8\xC3\x28", "ctx\xC2\x0a\x85" );

		$this->assertSame( "bad\xFF" . '\n' . "\xC2\xE2\x80" . '\n' . "\xE2\x80" . '\u2028' . "\xC3\x28 (ctx\xC2" . '\n' . "\x85)", $entry, 'Invalid UTF-8 next to escaped characters is not kept as before.' );
	}

	/**
	 * A Unicode line break that fits before the limit is kept and escaped; one across the limit is dropped whole.
	 */
	public function test_unicode_line_breaks_at_the_cut() {
		$fits = $this->log_entry( 'short', str_repeat( 'c', 8189 ) . "\xE2\x80\xA8" . 'tail' );
		$this->assertSame( 'short (' . str_repeat( 'c', 8189 ) . '\u2028 ... [cut, 8196 bytes])', $fits, 'A line break that ends at the limit must be kept and escaped.' );

		$this->logged = array();
		$across       = $this->log_entry( 'short', str_repeat( 'c', 8190 ) . "\xE2\x80\xA9" . 'tail' );
		$this->assertSame( 'short (' . str_repeat( 'c', 8190 ) . ' ... [cut, 8197 bytes])', $across, 'A line break across the limit must be dropped whole.' );

		$this->logged = array();
		$nel          = $this->log_entry( str_repeat( 'm', 65535 ) . "\xC2\x85" . 'x', 'WCS Tax' );
		$this->assertSame( str_repeat( 'm', 65535 ) . ' ... [cut, 65538 bytes] (WCS Tax)', $nel, 'A NEL across the message limit must be dropped whole.' );
	}

	/**
	 * A context over the limit is cut and marked with its original length.
	 */
	public function test_long_context_is_cut_and_marked() {
		$entry = $this->log_entry( 'short', str_repeat( 'c', 10000 ) );

		$this->assertSame( 'short (' . str_repeat( 'c', 8192 ) . ' ... [cut, 10000 bytes])', $entry );
	}

	/**
	 * A context of exactly the limit is not cut.
	 */
	public function test_context_at_the_limit_is_not_cut() {
		$context = str_repeat( 'c', 8192 );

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
		$entry = $this->log_entry( 'short', "a\n" . str_repeat( 'c', 9000 ) );

		$this->assertSame( 'short (a\n' . str_repeat( 'c', 8190 ) . ' ... [cut, 9002 bytes])', $entry );
	}

	/**
	 * A message and a context both over their limits are each cut and marked.
	 */
	public function test_message_and_context_over_their_limits_are_both_cut() {
		$entry = $this->log_entry( str_repeat( 'm', 70000 ), str_repeat( 'c', 10000 ) );

		$this->assertSame( str_repeat( 'm', 65536 ) . ' ... [cut, 70000 bytes] (' . str_repeat( 'c', 8192 ) . ' ... [cut, 10000 bytes])', $entry );
	}

	/**
	 * The cut never splits a multibyte character in the context.
	 */
	public function test_context_cut_does_not_split_a_multibyte_character() {
		// 8191 bytes, then a 3-byte euro sign across the 8192-byte limit.
		$entry = $this->log_entry( 'short', str_repeat( 'c', 8191 ) . "\xE2\x82\xAC" . 'tail' );

		$this->assertSame( 'short (' . str_repeat( 'c', 8191 ) . ' ... [cut, 8198 bytes])', $entry );
	}

	/**
	 * The cut never splits a multibyte character in the message.
	 */
	public function test_message_cut_does_not_split_a_multibyte_character() {
		// 65535 bytes, then a 3-byte euro sign across the 65536-byte limit.
		$entry = $this->log_entry( str_repeat( 'm', 65535 ) . "\xE2\x82\xAC" . 'x', 'WCS Tax' );

		$this->assertSame( str_repeat( 'm', 65535 ) . ' ... [cut, 65539 bytes] (WCS Tax)', $entry );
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
		$this->assertStringNotContainsString( "\n", trim( $written ) );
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
