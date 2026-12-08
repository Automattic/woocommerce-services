<?php
/**
 * Tracks analytics integration for WooCommerce Services.
 *
 * @package WooCommerce_Services
 */

// No direct access please.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Tracks' ) ) {

	/**
	 * Records Tracks analytics events for WooCommerce Services.
	 */
	class WC_Connect_Tracks {
		/**
		 * The product name prefix used for event names.
		 *
		 * @var string
		 */
		public static $product_name = 'woocommerceconnect';

		/**
		 * The logger instance.
		 *
		 * @var WC_Connect_Logger
		 */
		protected $logger;

		/**
		 * Plugin file path.
		 *
		 * @var string
		 */
		public $plugin_file;

		/**
		 * Constructor.
		 *
		 * @param WC_Connect_Logger $logger      The logger instance.
		 * @param string            $plugin_file Plugin file path.
		 */
		public function __construct( WC_Connect_Logger $logger, $plugin_file ) {
			$this->logger      = $logger;
			$this->plugin_file = $plugin_file;
		}

		/**
		 * Register hooks for tracking events.
		 *
		 * @return void
		 */
		public function init() {
			add_action( 'wc_connect_shipping_zone_method_added', array( $this, 'shipping_zone_method_added' ), 10, 3 );
			add_action( 'wc_connect_shipping_zone_method_deleted', array( $this, 'shipping_zone_method_deleted' ), 10, 3 );
			add_action( 'wc_connect_shipping_zone_method_status_toggled', array( $this, 'shipping_zone_method_status_toggled' ), 10, 4 );
			add_action( 'wc_connect_saved_service_settings', array( $this, 'saved_service_settings' ), 10, 3 );
			register_deactivation_hook( $this->plugin_file, array( $this, 'opted_out' ) );
		}

		/**
		 * Record an opt-in event.
		 *
		 * @param string|null $source Optional. The source of the opt-in.
		 * @return void
		 */
		public function opted_in( $source = null ) {
			if ( is_null( $source ) ) {
				$this->record_user_event( 'opted_in' );
			} else {
				$this->record_user_event( 'opted_in', compact( 'source' ) );
			}
		}

		/**
		 * Record an opt-out event when the plugin is deactivated.
		 *
		 * @return void
		 */
		public function opted_out() {
			// Only send opted_out if user has previously opted in.
			if ( WC_Connect_Options::get_option( 'tos_accepted' ) ) {
				$this->record_user_event( 'opted_out' );
			}
		}

		/**
		 * Record a shipping zone method added event.
		 *
		 * @param int    $instance_id The shipping method instance ID.
		 * @param string $service_id  The service ID.
		 * @return void
		 */
		public function shipping_zone_method_added( $instance_id, $service_id ) {
			$this->record_user_event( 'shipping_zone_method_added' );
			$this->record_user_event( 'shipping_zone_' . $service_id . '_added' );
		}

		/**
		 * Record a shipping zone method deleted event.
		 *
		 * @param int    $instance_id The shipping method instance ID.
		 * @param string $service_id  The service ID.
		 * @return void
		 */
		public function shipping_zone_method_deleted( $instance_id, $service_id ) {
			$this->record_user_event( 'shipping_zone_method_deleted' );
			$this->record_user_event( 'shipping_zone_' . $service_id . '_deleted' );
		}

		/**
		 * Record a shipping zone method status toggled event.
		 *
		 * @param int    $instance_id The shipping method instance ID.
		 * @param string $service_id  The service ID.
		 * @param int    $zone_id     The shipping zone ID.
		 * @param bool   $enabled     Whether the method was enabled.
		 * @return void
		 */
		public function shipping_zone_method_status_toggled( $instance_id, $service_id, $zone_id, $enabled ) {
			if ( $enabled ) {
				$this->record_user_event( 'shipping_zone_method_enabled' );
				$this->record_user_event( 'shipping_zone_' . $service_id . '_enabled' );
			} else {
				$this->record_user_event( 'shipping_zone_method_disabled' );
				$this->record_user_event( 'shipping_zone_' . $service_id . '_disabled' );
			}
		}

		/**
		 * Record a saved service settings event.
		 *
		 * @param string $service_id The service ID.
		 * @return void
		 */
		public function saved_service_settings( $service_id ) {
			$this->record_user_event( 'saved_service_settings' );
			$this->record_user_event( 'saved_' . $service_id . '_settings' );
		}

		/**
		 * Record a user event in Tracks.
		 *
		 * @param string $event_type The event type name.
		 * @param array  $data       Optional. Additional event properties.
		 * @return void
		 */
		public function record_user_event( $event_type, $data = array() ) {
			$user = wp_get_current_user();

			// Check for WooCommerce.
			$wc_version = 'unavailable';
			if ( function_exists( 'WC' ) ) {
				$wc_version = WC()->version;
			}

			$jetpack_blog_id = WC_Connect_Jetpack::get_wpcom_site_id();
			if ( $jetpack_blog_id instanceof WP_Error ) {
				$jetpack_blog_id = -1;
			}

			if ( ! is_array( $data ) ) {
				$data = array();
			}

			$data['_via_ua']         = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			$data['_via_ip']         = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$data['_lg']             = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
			$data['blog_url']        = get_option( 'siteurl' );
			$data['blog_id']         = $jetpack_blog_id;
			$data['wcs_version']     = WC_Connect_Loader::get_wcs_version();
			$data['jetpack_version'] = 'embed-' . WC_Connect_Jetpack::get_jetpack_connection_package_version();
			$data['is_atomic']       = WC_Connect_Jetpack::is_atomic_site();
			$data['wc_version']      = $wc_version;
			$data['wp_version']      = get_bloginfo( 'version' );

			$event_type = self::$product_name . '_' . $event_type;

			$this->debug( 'Tracked the following event: ' . $event_type );
			WC_Connect_Jetpack::tracks_record_event( $user, $event_type, $data );
		}

		/**
		 * Log a debug message via the logger.
		 *
		 * @param string $message The message to log.
		 * @return void
		 */
		protected function debug( $message ) {
			if ( ! is_null( $this->logger ) ) {
				$this->logger->log( $message );
			}
		}
	}

}//end if
