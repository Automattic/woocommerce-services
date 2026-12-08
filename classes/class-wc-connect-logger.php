<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Logger' ) ) {

	/**
	 * Handles logging and debug output for WooCommerce Services.
	 */
	class WC_Connect_Logger {

		/**
		 * The WooCommerce logger instance.
		 *
		 * @var WC_Logger
		 */
		private $logger;

		/**
		 * Whether logging to file is enabled.
		 *
		 * @var bool
		 */
		private $is_logging_enabled = false;

		/**
		 * Whether debug notices are enabled.
		 *
		 * @var bool
		 */
		private $is_debug_enabled = false;

		/**
		 * Optional feature name used to namespace the log file.
		 *
		 * @var string
		 */
		private $feature;

		/**
		 * Constructor.
		 *
		 * @param WC_Logger $logger  The WooCommerce logger instance.
		 * @param string    $feature Optional. Feature name used to namespace the log file.
		 */
		public function __construct( WC_Logger $logger, $feature = '' ) {

			$this->logger  = $logger;
			$this->feature = strtolower( $feature );

			$this->is_logging_enabled = WC_Connect_Options::get_option( 'debug_logging_enabled', false );
			$this->is_debug_enabled   = WC_Connect_Options::get_option( 'debug_display_enabled', false );
		}

		/**
		 * Longest message kept in a log entry, in bytes of the original text.
		 */
		private const MESSAGE_LIMIT = 65536;

		/**
		 * Longest context kept in a log entry, in bytes of the original text.
		 */
		private const CONTEXT_LIMIT = 8192;

		/**
		 * Keep logged text on one line and within a length limit.
		 *
		 * Messages can carry text from a server, such as an error page, which may hold line
		 * breaks or be very long. Control characters and the Unicode line breaks (U+0085, U+2028,
		 * U+2029) are written the way wp_json_encode() writes them (a line break becomes \n), so
		 * one entry stays one line. Backslashes already in the text are left as they are, so the
		 * result is for reading, not for decoding back. Text over the limit is cut on a character
		 * boundary and marked with its length. Text that needs neither is returned as it is.
		 *
		 * @param mixed $text  Text to log. Anything that is not a string is returned as it is.
		 * @param int   $limit Most bytes of the original text to keep.
		 * @return mixed
		 */
		private function clean_for_log( $text, $limit ) {
			if ( ! is_string( $text ) ) {
				return $text;
			}

			$length  = strlen( $text );
			$is_long = $length > $limit;

			if ( $is_long ) {
				$text = function_exists( 'mb_strcut' )
					? mb_strcut( $text, 0, $limit, 'UTF-8' )
					: substr( $text, 0, $limit );
			}

			// A map built once keeps this to one pass, however many characters need escaping.
			$text = strtr( $text, self::get_escape_map() );

			if ( $is_long ) {
				$text .= sprintf( ' ... [cut, %d bytes]', $length );
			}

			return $text;
		}

		/**
		 * The characters clean_for_log() escapes, each mapped to the text wp_json_encode() writes for it.
		 *
		 * Built once from wp_json_encode() itself, so the escaped text cannot differ from it.
		 *
		 * @return array
		 */
		private static function get_escape_map() {
			static $map = null;

			if ( null === $map ) {
				$map        = array();
				$characters = array_map( 'chr', range( 0, 31 ) );
				// NEL (U+0085), LINE SEPARATOR (U+2028) and PARAGRAPH SEPARATOR (U+2029) in UTF-8.
				array_push( $characters, "\xC2\x85", "\xE2\x80\xA8", "\xE2\x80\xA9" );

				foreach ( $characters as $character ) {
					$map[ $character ] = substr( wp_json_encode( $character ), 1, -1 );
				}
			}

			return $map;
		}

		/**
		 * Format a message with optional context for logging.
		 *
		 * Each part is kept on one line and cut when it is too long, see clean_for_log().
		 *
		 * @param string|WP_Error $message Either a string message, or WP_Error object.
		 * @param string          $context Optional. Context for the logged message.
		 * @return string The formatted log message.
		 */
		protected function format_message( $message, $context = '' ) {

			$formatted_message = $message;

			if ( is_wp_error( $message ) ) {
				$formatted_message = $message->get_error_code() . ' ' . $message->get_error_message();
			}

			$formatted_message = $this->clean_for_log( $formatted_message, self::MESSAGE_LIMIT );

			if ( ! empty( $context ) ) {
				$formatted_message .= ' (' . $this->clean_for_log( (string) $context, self::CONTEXT_LIMIT ) . ')';
			}

			return $formatted_message;
		}

		/**
		 * Enable logging to file.
		 *
		 * @return void
		 */
		public function enable_logging() {
			WC_Connect_Options::update_option( 'debug_logging_enabled', true );
			$this->is_logging_enabled = true;
			$this->log( 'Logging enabled' );
		}

		/**
		 * Disable logging to file.
		 *
		 * @return void
		 */
		public function disable_logging() {
			$this->log( 'Logging disabled' );
			WC_Connect_Options::update_option( 'debug_logging_enabled', false );
			$this->is_logging_enabled = false;
		}

		/**
		 * Enable debug notices.
		 *
		 * @return void
		 */
		public function enable_debug() {
			WC_Connect_Options::update_option( 'debug_display_enabled', true );
			$this->is_debug_enabled = true;
			$this->log( 'Debug enabled' );
		}

		/**
		 * Disable debug notices.
		 *
		 * @return void
		 */
		public function disable_debug() {
			$this->log( 'Debug disabled' );
			WC_Connect_Options::update_option( 'debug_display_enabled', false );
			$this->is_debug_enabled = false;
		}

		/**
		 * Check whether debug notices are enabled.
		 *
		 * @return bool True when debug notices are enabled.
		 */
		public function is_debug_enabled() {
			return $this->is_debug_enabled;
		}

		/**
		 * Check whether logging to file is enabled.
		 *
		 * @return bool True when logging to file is enabled.
		 */
		public function is_logging_enabled() {
			return $this->is_logging_enabled;
		}

		/**
		 * Log debug by printing it as notice when debugging is enabled.
		 *
		 * @param string $message Debug message.
		 * @param string $type    Notice type.
		 */
		public function debug( $message, $type = 'notice' ) {
			if ( $this->is_debug_enabled() && ! wc_has_notice( $message, $type ) ) {
				wc_add_notice( $message, $type );
			}
		}

		/**
		 * Logs messages even if debugging is disabled.
		 *
		 * @param string $message Message to log.
		 * @param string $context Optional context (e.g. a class or function name).
		 */
		public function error( $message, $context = '' ) {
			WC_Connect_Error_Notice::instance()->enable_notice( $message );
			$this->log( $message, $context, true );
		}

		/**
		 * Logs messages to file and error_log if WP_DEBUG.
		 *
		 * @param WP_Error|string $message Message to log.
		 * @param string          $context Optional context (e.g. a class or function name).
		 * @param bool            $force   Optional. Log even when logging is disabled. Default false.
		 */
		public function log( $message, $context = '', $force = false ) {
			$log_message = $this->format_message( $message, $context );

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore QITStandard.PHP.DebugCode.DebugFunctionFound, WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intended debug logging when WP_DEBUG is enabled.
				error_log( $log_message );
			}

			if ( ! $this->is_logging_enabled() && ! $force ) {
				return;
			}

			$log_file = 'wc-services';

			if ( ! empty( $this->feature ) ) {
				$log_file .= '-' . $this->feature;
			}

			$this->logger->add( $log_file, $log_message );
		}
	}

}//end if
