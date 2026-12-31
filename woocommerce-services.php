<?php
/**
 * Plugin Name: WooCommerce Tax
 * Requires Plugins: woocommerce
 * Plugin URI: https://woocommerce.com/
 * Description: Automated sales tax calculation for WooCommerce stores in the United States.
 * Author: WooCommerce
 * Author URI: https://woocommerce.com/
 * Text Domain: woocommerce-services
 * Domain Path: /i18n/languages/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Version: 3.7.8
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * Requires at least: 7.1
 * WC requires at least: 11.2
 * WC tested up to: 11.4
 *
 * Copyright (c) 2017-2023 Automattic
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 * WooCommerce Tax incorporates code from WooCommerce Sales Tax Plugin by TaxJar, Copyright 2014-2017 TaxJar.
 * WooCommerce Sales Tax Plugin by TaxJar is distributed under the terms of the GNU GPL, Version 2 (or later).
 *
 * @package WooCommerce Services
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/autoload_packages.php';

require_once __DIR__ . '/classes/class-wc-connect-extension-compatibility.php';
require_once __DIR__ . '/classes/class-wc-connect-functions.php';
require_once __DIR__ . '/classes/class-wc-connect-jetpack.php';
require_once __DIR__ . '/classes/class-wc-connect-options.php';

use Automattic\WCServices\StoreNotices\StoreNoticesController;
use Automattic\WCServices\StoreNotices\StoreNoticesNotifier;
use Automattic\WCServices\Integrations\WooCommerceBlocksIntegration;
use Automattic\WCServices\StoreApi\Extensions\StoreNoticesExtension;
use Automattic\WCServices\StoreApi\StoreApiExtendSchema;
use Automattic\WCServices\StoreApi\StoreApiExtensionController;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\Utilities\OrderUtil;

if ( ! class_exists( 'WC_Connect_Loader' ) ) {
	define( 'WOOCOMMERCE_CONNECT_MINIMUM_WOOCOMMERCE_VERSION', '2.6' );
	define( 'WOOCOMMERCE_CONNECT_MAX_JSON_DECODE_DEPTH', 32 );

	if ( ! defined( 'WOOCOMMERCE_CONNECT_SERVER_API_VERSION' ) ) {
		define( 'WOOCOMMERCE_CONNECT_SERVER_API_VERSION', '5' );
	}

	define( 'WCSERVICES_PLUGIN_FILE', __FILE__ );
	define( 'WCSERVICES_PLUGIN_DIR', __DIR__ );
	define( 'WCSERVICES_PLUGIN_DIST_DIR', WCSERVICES_PLUGIN_DIR . '/dist/' );
	define( 'WCSERVICES_PLUGIN_URL', plugin_dir_url( WCSERVICES_PLUGIN_FILE ) );
	define( 'WCSERVICES_PLUGIN_DIST_URL', plugin_dir_url( WCSERVICES_PLUGIN_FILE ) . 'dist/' );
	define( 'WCSERVICES_ASSETS_URL', WCSERVICES_PLUGIN_URL . 'assets/' );
	define( 'WCSERVICES_STYLESHEETS_URL', WCSERVICES_ASSETS_URL . 'stylesheets/' );
	define( 'WCSERVICES_ASSETS_DIR', WCSERVICES_PLUGIN_DIR . '/assets/' );
	define( 'WCSERVICES_STYLESHEETS_DIR', WCSERVICES_ASSETS_DIR . 'stylesheets/' );

	/**
	 * Main plugin bootstrap class.
	 *
	 * Wires up loggers, API client, REST controllers, settings stores and the
	 * shipping/tax integrations that make up WooCommerce Tax.
	 */
	class WC_Connect_Loader {

		/**
		 * Nonce action prefix guarding the "dismiss this notice" links on server-supplied notices.
		 *
		 * The notice id is appended, so a nonce only dismisses the notice it was issued for.
		 *
		 * @var string
		 */
		const DISMISS_SERVER_NOTICE_NONCE_ACTION = 'wc_connect_dismiss_server_notice';

		/**
		 * Query argument carrying the server-notice dismissal nonce.
		 *
		 * A dedicated name (rather than `_wpnonce`) so the dismiss link cannot overwrite a
		 * nonce the surrounding admin screen already put on the current URL.
		 *
		 * @var string
		 */
		const DISMISS_SERVER_NOTICE_NONCE_NAME = '_wc_connect_notice_nonce';

		/**
		 * Most bytes of a request body log_rest_api_errors() writes to the log.
		 *
		 * @var int
		 */
		private const REST_ERROR_LOG_BODY_LIMIT = 1024;

		/**
		 * Logger instance.
		 *
		 * @var WC_Connect_Logger
		 */
		protected $logger;

		/**
		 * Logger instance used for shipping-specific logging.
		 *
		 * @var WC_Connect_Logger
		 */
		protected $shipping_logger;

		/**
		 * API client for communicating with the Connect server.
		 *
		 * @var WC_Connect_API_Client
		 */
		protected $api_client;

		/**
		 * Store for cached service schemas.
		 *
		 * @var WC_Connect_Service_Schemas_Store
		 */
		protected $service_schemas_store;

		/**
		 * Store for service settings.
		 *
		 * @var WC_Connect_Service_Settings_Store
		 */
		protected $service_settings_store;

		/**
		 * Store for saved payment methods.
		 *
		 * @var WC_Connect_Payment_Methods_Store
		 */
		protected $payment_methods_store;

		/**
		 * REST controller for account settings.
		 *
		 * @var WC_REST_Connect_Account_Settings_Controller
		 */
		protected $rest_account_settings_controller;

		/**
		 * REST controller for packages.
		 *
		 * @var WC_REST_Connect_Packages_Controller
		 */
		protected $rest_packages_controller;

		/**
		 * REST controller for services.
		 *
		 * @var WC_REST_Connect_Services_Controller
		 */
		protected $rest_services_controller;

		/**
		 * REST controller for the self-help page.
		 *
		 * @var WC_REST_Connect_Self_Help_Controller
		 */
		protected $rest_self_help_controller;

		/**
		 * REST controller for shipping labels.
		 *
		 * @var WC_REST_Connect_Shipping_Label_Controller
		 */
		protected $rest_shipping_label_controller;

		/**
		 * REST controller for shipping label status.
		 *
		 * @var WC_REST_Connect_Shipping_Label_Status_Controller
		 */
		protected $rest_shipping_label_status_controller;

		/**
		 * REST controller for shipping label refunds.
		 *
		 * @var WC_REST_Connect_Shipping_Label_Refund_Controller
		 */
		protected $rest_shipping_label_refund_controller;

		/**
		 * REST controller for shipping label previews.
		 *
		 * @var WC_REST_Connect_Shipping_Label_Preview_Controller
		 */
		protected $rest_shipping_label_preview_controller;

		/**
		 * REST controller for printing shipping labels.
		 *
		 * @var WC_REST_Connect_Shipping_Label_Print_Controller
		 */
		protected $rest_shipping_label_print_controller;

		/**
		 * REST controller for shipping rates.
		 *
		 * @var WC_REST_Connect_Shipping_Rates_Controller
		 */
		protected $rest_shipping_rates_controller;

		/**
		 * REST controller for address normalization.
		 *
		 * @var WC_REST_Connect_Address_Normalization_Controller
		 */
		protected $rest_address_normalization_controller;

		/**
		 *
		 * WC_REST_Connect_Shipping_Carrier_Types_Controller
		 *
		 * @var WC_REST_Connect_Shipping_Carrier_Types_Controller
		 */
		protected $rest_carrier_types_controller;

		/**
		 * WC_REST_Connect_Assets_Controller
		 *
		 * @var WC_REST_Connect_Assets_Controller
		 */
		protected $rest_assets_controller;

		/**
		 * WC_REST_Connect_Shipping_Carrier_Controller
		 *
		 * @var WC_REST_Connect_Shipping_Carrier_Controller
		 */
		protected $rest_carrier_controller;

		/**
		 * Notifier for store notices.
		 *
		 * @var StoreNoticesNotifier
		 */
		protected $store_notices_notifier;

		/**
		 * WC_REST_Connect_Shipping_Carriers_Controller
		 *
		 * @var WC_REST_Connect_Shipping_Carriers_Controller
		 */
		protected $rest_carriers_controller;

		/**
		 * WC_REST_Connect_Subscriptions_Controller
		 *
		 * @var WC_REST_Connect_Subscriptions_Controller
		 */
		protected $rest_subscriptions_controller;

		/**
		 * WC_REST_Connect_Subscription_Activate_Controller
		 *
		 * @var WC_REST_Connect_Subscription_Activate_Controller
		 */
		protected $rest_subscription_activate_controller;

		/**
		 * WC_REST_Connect_Shipping_Carrier_Delete_Controller
		 *
		 * @var WC_REST_Connect_Shipping_Carrier_Delete_Controller
		 */
		protected $rest_carrier_delete_controller;

		/**
		 * WC_REST_Connect_Migration_Flag_Controller
		 *
		 * @var WC_REST_Connect_Migration_Flag_Controller
		 */
		protected $rest_migration_flag_controller;

		/**
		 * Validator for service schemas.
		 *
		 * @var WC_Connect_Service_Schemas_Validator
		 */
		protected $service_schemas_validator;

		/**
		 * Settings pages handler.
		 *
		 * @var WC_Connect_Settings_Pages
		 */
		protected $settings_pages;

		/**
		 * Help view handler.
		 *
		 * @var WC_Connect_Help_View
		 */
		protected $help_view;

		/**
		 * Shipping label handler.
		 *
		 * @var WC_Connect_Shipping_Label
		 */
		protected $shipping_label;

		/**
		 * New user experience (NUX) handler.
		 *
		 * @var WC_Connect_Nux
		 */
		protected $nux;

		/**
		 * TaxJar integration handler.
		 *
		 * @var WC_Connect_TaxJar_Integration
		 */
		protected $taxjar;

		/**
		 * PayPal Express Checkout integration handler.
		 *
		 * @var WC_Connect_PayPal_EC
		 */
		protected $paypal_ec;

		/**
		 * Tracks event recorder.
		 *
		 * @var WC_Connect_Tracks
		 */
		protected $tracks;

		/**
		 * Label reports handler.
		 *
		 * @var WC_Connect_Label_Reports
		 */
		protected $label_reports;

		/**
		 * REST controller for the Terms of Service.
		 *
		 * @var WC_REST_Connect_Tos_Controller
		 */
		protected $rest_tos_controller;

		/**
		 * Registered service instances.
		 *
		 * @var array
		 */
		protected $services = array();

		/**
		 * Runtime cache of instantiated service objects.
		 *
		 * @var array
		 */
		protected $service_object_cache = array();

		/**
		 * Base URL of the WooCommerce Connect server.
		 *
		 * @var string
		 */
		protected $wc_connect_base_url;

		/**
		 * Cached plugin version string.
		 *
		 * @var string
		 */
		protected static $wcs_version;

		public const MIGRATION_DISMISSAL_COOKIE_KEY        = 'wcst-wcshipping-migration-dismissed';
		private const SIFT_FETCH_IN_PROGRESS_TRANSIENT_KEY = 'wc_connect_sift_fetch_in_progress';

		/**
		 * Handles plugin deactivation cleanup.
		 *
		 * @return void
		 */
		public static function plugin_deactivation() {
			wp_clear_scheduled_hook( 'wc_connect_fetch_service_schemas' );

			/*
			 * When we deactivate the plugin after wcshipping_migration_state has started,
			 * that means the migration is done. We can mark it as completed before we deactivate the plugin.
			 */
			require_once __DIR__ . '/classes/class-wc-connect-logger.php';
			require_once __DIR__ . '/classes/class-wc-connect-tracks.php';
			require_once __DIR__ . '/classes/class-wc-connect-wcst-to-wcshipping-migration-state-enum.php';

			/*
			 * Deactivation can run while WooCommerce is inactive - for example through the
			 * WordPress.com plugin management API - and recording the event needs WooCommerce:
			 * WC_Logger here, and wc_clean() inside WC_Connect_Tracks::record_user_event().
			 * Skip the event rather than fatal inside the deactivate_ hook, which WordPress runs
			 * before it saves the new active-plugins list - a fatal there leaves the plugin
			 * impossible to turn off.
			 */
			$migration_state = intval( get_option( 'wcshipping_migration_state' ) );
			if ( WC_Connect_WCST_To_WCShipping_Migration_State_Enum::COMPLETED === $migration_state && class_exists( 'WC_Logger' ) ) {
				$core_logger = new WC_Logger();
				$logger      = new WC_Connect_Logger( $core_logger );
				$tracks      = new WC_Connect_Tracks( $logger, __FILE__ );
				$tracks->record_user_event(
					'migration_flag_state_update',
					array(
						'migration_state' => $migration_state,
						'updated'         => false,
					)
				);
			}
		}

		/**
		 * Handles plugin uninstall cleanup.
		 *
		 * @return void
		 */
		public static function plugin_uninstall() {
			WC_Connect_Options::delete_all_options();
			self::delete_notices();
		}

		/**
		 * Deletes WC Admin notices.
		 */
		public static function delete_notices() {
			if ( self::can_add_wc_admin_notice() ) {
				require_once __DIR__ . '/classes/class-wc-connect-note-dhl-live-rates-available.php';
				WC_Connect_Note_DHL_Live_Rates_Available::possibly_delete_note();
			}
		}
		/**
		 * Checks if WC Admin is active and includes needed classes.
		 *
		 * @return bool true|false.
		 */
		public static function can_add_wc_admin_notice() {
			if ( ! class_exists( 'WC_Data_Store' ) ) {
				return false;
			}

			try {
				WC_Data_Store::load( 'admin-note' );
			} catch ( Exception $e ) {
				return false;
			}

			return trait_exists( 'Automattic\WooCommerce\Admin\Notes\NoteTraits' ) && class_exists( 'Automattic\WooCommerce\Admin\Notes\Note' );
		}

		/**
		 * Get WCS plugin version
		 *
		 * @return string
		 */
		public static function get_wcs_version() {
			if ( null === self::$wcs_version ) {
				$plugin_data       = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
				self::$wcs_version = $plugin_data['Version'];
			}
			return self::$wcs_version;
		}

		/**
		 * Get base url.
		 *
		 * @return string
		 */
		private static function get_wc_connect_base_url() {
			return trailingslashit( defined( 'WOOCOMMERCE_CONNECT_DEV_SERVER_URL' ) ? WOOCOMMERCE_CONNECT_DEV_SERVER_URL : plugins_url( 'dist/', __FILE__ ) );
		}

		/**
		 * Get WCS admin script url.
		 *
		 * @return string
		 */
		public static function get_wcs_admin_script_url() {
			return self::get_wc_connect_base_url() . 'woocommerce-services-' . self::get_wcs_version() . '.js';
		}

		/**
		 * Get WCS admin css url.
		 *
		 * @return string
		 */
		public static function get_wcs_admin_style_url() {
			if ( ! defined( 'WOOCOMMERCE_CONNECT_DEV_SERVER_URL' ) ) {
				return self::get_wc_connect_base_url() . 'woocommerce-services-' . self::get_wcs_version() . '.css';
			} else {
				return '';
			}
		}

		/**
		 * Constructor. Registers core hooks and feature-coexistence filters.
		 */
		public function __construct() {
			$this->wc_connect_base_url = self::get_wc_connect_base_url();
			add_action(
				'before_woocommerce_init',
				function () {
					if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
						\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', 'woocommerce-services/woocommerce-services.php' );
					}
				}
			);

			add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ) );
			add_action( 'after_setup_theme', array( $this, 'ensure_jetpack_connection' ), 1 );

			/**
			 * Used to let WC Tax know WCS&T will handle the plugin's coexistence.
			 *
			 * WCS&T does it by not registering its functionality and displaying an appropriate notice
			 * in WP admin.
			 *
			 * The filter also includes "woo_shipping" in its name, but we've since implemented conditional
			 * loading of all shipping functionality inside WCS&T, so there's no special need for any
			 * "parallel support" being done in WC Shipping anymore.
			 *
			 * This new feature is represented via the "wc_services_will_disable_shipping_logic" hook.
			 */
			if ( $this->are_woo_shipping_and_woo_tax_active() ) {
				add_filter( 'wc_services_will_handle_coexistence_with_woo_shipping_and_woo_tax', '__return_true' );
			}

			// Let WC Shipping know that the current version of WCS&T supports conditional shipping logic loading.
			add_filter( 'wc_services_will_disable_shipping_logic', '__return_true' );
		}

		/**
		 * Gets the logger instance.
		 *
		 * @return WC_Connect_Logger
		 */
		public function get_logger() {
			return $this->logger;
		}

		/**
		 * Sets the logger instance.
		 *
		 * @param WC_Connect_Logger $logger Logger instance.
		 *
		 * @return void
		 */
		public function set_logger( WC_Connect_Logger $logger ) {
			$this->logger = $logger;
		}

		/**
		 * Gets the shipping logger instance.
		 *
		 * @return WC_Connect_Logger
		 */
		public function get_shipping_logger() {
			return $this->shipping_logger;
		}

		/**
		 * Sets the shipping logger instance.
		 *
		 * @param WC_Connect_Logger $logger Logger instance.
		 *
		 * @return void
		 */
		public function set_shipping_logger( WC_Connect_Logger $logger ) {
			$this->shipping_logger = $logger;
		}

		/**
		 * Gets the API client instance.
		 *
		 * @return WC_Connect_API_Client
		 */
		public function get_api_client() {
			return $this->api_client;
		}

		/**
		 * Sets the API client instance.
		 *
		 * @param WC_Connect_API_Client $api_client API client instance.
		 *
		 * @return void
		 */
		public function set_api_client( WC_Connect_API_Client $api_client ) {
			$this->api_client = $api_client;
		}

		/**
		 * Gets the service schemas store.
		 *
		 * @return WC_Connect_Service_Schemas_Store
		 */
		public function get_service_schemas_store() {
			return $this->service_schemas_store;
		}

		/**
		 * Sets the service schemas store.
		 *
		 * @param WC_Connect_Service_Schemas_Store $schemas_store Service schemas store.
		 *
		 * @return void
		 */
		public function set_service_schemas_store( WC_Connect_Service_Schemas_Store $schemas_store ) {
			$this->service_schemas_store = $schemas_store;
		}

		/**
		 * Gets the service settings store.
		 *
		 * @return WC_Connect_Service_Settings_Store
		 */
		public function get_service_settings_store() {
			return $this->service_settings_store;
		}

		/**
		 * Sets the service settings store.
		 *
		 * @param WC_Connect_Service_Settings_Store $settings_store Service settings store.
		 *
		 * @return void
		 */
		public function set_service_settings_store( WC_Connect_Service_Settings_Store $settings_store ) {
			$this->service_settings_store = $settings_store;
		}

		/**
		 * Gets the payment methods store.
		 *
		 * @return WC_Connect_Payment_Methods_Store
		 */
		public function get_payment_methods_store() {
			return $this->payment_methods_store;
		}

		/**
		 * Sets the payment methods store.
		 *
		 * @param WC_Connect_Payment_Methods_Store $payment_methods_store Payment methods store.
		 *
		 * @return void
		 */
		public function set_payment_methods_store( WC_Connect_Payment_Methods_Store $payment_methods_store ) {
			$this->payment_methods_store = $payment_methods_store;
		}

		/**
		 * Gets the Tracks event recorder.
		 *
		 * @return WC_Connect_Tracks
		 */
		public function get_tracks() {
			return $this->tracks;
		}

		/**
		 * Sets the Tracks event recorder.
		 *
		 * @param WC_Connect_Tracks $tracks Tracks event recorder.
		 *
		 * @return void
		 */
		public function set_tracks( WC_Connect_Tracks $tracks ) {
			$this->tracks = $tracks;
		}

		/**
		 * Gets the REST account settings controller.
		 *
		 * @return WC_REST_Connect_Account_Settings_Controller
		 */
		public function get_rest_account_settings_controller() {
			return $this->rest_account_settings_controller;
		}

		/**
		 * Sets the REST Terms of Service controller.
		 *
		 * @param WC_REST_Connect_Tos_Controller $rest_tos_controller REST ToS controller.
		 *
		 * @return void
		 */
		public function set_rest_tos_controller( WC_REST_Connect_Tos_Controller $rest_tos_controller ) {
			$this->rest_tos_controller = $rest_tos_controller;
		}

		/**
		 * Sets the REST assets controller.
		 *
		 * @param WC_REST_Connect_Assets_Controller $rest_assets_controller REST assets controller.
		 *
		 * @return void
		 */
		public function set_rest_assets_controller( WC_REST_Connect_Assets_Controller $rest_assets_controller ) {
			$this->rest_assets_controller = $rest_assets_controller;
		}

		/**
		 * Sets the REST carriers controller.
		 *
		 * @param WC_REST_Connect_Shipping_Carriers_Controller $rest_carriers_controller REST carriers controller.
		 *
		 * @return void
		 */
		public function set_rest_carriers_controller( WC_REST_Connect_Shipping_Carriers_Controller $rest_carriers_controller ) {
			$this->rest_carriers_controller = $rest_carriers_controller;
		}

		/**
		 * Sets the REST subscriptions controller.
		 *
		 * @param WC_REST_Connect_Subscriptions_Controller $rest_subscriptions_controller REST subscriptions controller.
		 *
		 * @return void
		 */
		public function set_rest_subscriptions_controller( WC_REST_Connect_Subscriptions_Controller $rest_subscriptions_controller ) {
			$this->rest_subscriptions_controller = $rest_subscriptions_controller;
		}

		/**
		 * Sets the REST subscription activate controller.
		 *
		 * @param WC_REST_Connect_Subscription_Activate_Controller $rest_subscription_activate_controller REST subscription activate controller.
		 *
		 * @return void
		 */
		public function set_rest_subscription_activate_controller( WC_REST_Connect_Subscription_Activate_Controller $rest_subscription_activate_controller ) {
			$this->rest_subscription_activate_controller = $rest_subscription_activate_controller;
		}

		/**
		 * Sets the REST shipping carrier controller.
		 *
		 * @param WC_REST_Connect_Shipping_Carrier_Controller $rest_carrier_controller REST carrier controller.
		 *
		 * @return void
		 */
		public function set_rest_carrier_controller( WC_REST_Connect_Shipping_Carrier_Controller $rest_carrier_controller ) {
			$this->rest_carrier_controller = $rest_carrier_controller;
		}

		/**
		 * Sets the REST shipping carrier delete controller.
		 *
		 * @param WC_REST_Connect_Shipping_Carrier_Delete_Controller $rest_carrier_delete_controller REST carrier delete controller.
		 *
		 * @return void
		 */
		public function set_rest_carrier_delete_controller( WC_REST_Connect_Shipping_Carrier_Delete_Controller $rest_carrier_delete_controller ) {
			$this->rest_carrier_delete_controller = $rest_carrier_delete_controller;
		}

		/**
		 * Sets the REST packages controller.
		 *
		 * @param WC_REST_Connect_Packages_Controller $rest_packages_controller REST packages controller.
		 *
		 * @return void
		 */
		public function set_rest_packages_controller( WC_REST_Connect_Packages_Controller $rest_packages_controller ) {
			$this->rest_packages_controller = $rest_packages_controller;
		}

		/**
		 * Sets the REST account settings controller.
		 *
		 * @param WC_REST_Connect_Account_Settings_Controller $rest_account_settings_controller REST account settings controller.
		 *
		 * @return void
		 */
		public function set_rest_account_settings_controller( WC_REST_Connect_Account_Settings_Controller $rest_account_settings_controller ) {
			$this->rest_account_settings_controller = $rest_account_settings_controller;
		}

		/**
		 * Gets the REST services controller.
		 *
		 * @return WC_REST_Connect_Services_Controller
		 */
		public function get_rest_services_controller() {
			return $this->rest_services_controller;
		}

		/**
		 * Sets the REST services controller.
		 *
		 * @param WC_REST_Connect_Services_Controller $rest_services_controller REST services controller.
		 *
		 * @return void
		 */
		public function set_rest_services_controller( WC_REST_Connect_Services_Controller $rest_services_controller ) {
			$this->rest_services_controller = $rest_services_controller;
		}

		/**
		 * Gets the REST self-help controller.
		 *
		 * @return WC_REST_Connect_Self_Help_Controller
		 */
		public function get_rest_self_help_controller() {
			return $this->rest_self_help_controller;
		}

		/**
		 * Sets the REST self-help controller.
		 *
		 * @param WC_REST_Connect_Self_Help_Controller $rest_self_help_controller REST self-help controller.
		 *
		 * @return void
		 */
		public function set_rest_self_help_controller( WC_REST_Connect_Self_Help_Controller $rest_self_help_controller ) {
			$this->rest_self_help_controller = $rest_self_help_controller;
		}

		/**
		 * Gets the REST shipping label controller.
		 *
		 * @return WC_REST_Connect_Shipping_Label_Controller
		 */
		public function get_rest_shipping_label_controller() {
			return $this->rest_shipping_label_controller;
		}

		/**
		 * Sets the REST shipping label controller.
		 *
		 * @param WC_REST_Connect_Shipping_Label_Controller $rest_shipping_label_controller REST shipping label controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_label_controller( WC_REST_Connect_Shipping_Label_Controller $rest_shipping_label_controller ) {
			$this->rest_shipping_label_controller = $rest_shipping_label_controller;
		}

		/**
		 * Gets the REST shipping label status controller.
		 *
		 * @return WC_REST_Connect_Shipping_Label_Status_Controller
		 */
		public function get_rest_shipping_label_status_controller() {
			return $this->rest_shipping_label_status_controller;
		}

		/**
		 * Sets the REST shipping label status controller.
		 *
		 * @param WC_REST_Connect_Shipping_Label_Status_Controller $rest_shipping_label_status_controller REST shipping label status controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_label_status_controller( WC_REST_Connect_Shipping_Label_Status_Controller $rest_shipping_label_status_controller ) {
			$this->rest_shipping_label_status_controller = $rest_shipping_label_status_controller;
		}

		/**
		 * Gets the REST shipping label refund controller.
		 *
		 * @return WC_REST_Connect_Shipping_Label_Refund_Controller
		 */
		public function get_rest_shipping_label_refund_controller() {
			return $this->rest_shipping_label_refund_controller;
		}

		/**
		 * Sets the REST shipping label refund controller.
		 *
		 * @param WC_REST_Connect_Shipping_Label_Refund_Controller $rest_shipping_label_refund_controller REST shipping label refund controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_label_refund_controller( WC_REST_Connect_Shipping_Label_Refund_Controller $rest_shipping_label_refund_controller ) {
			$this->rest_shipping_label_refund_controller = $rest_shipping_label_refund_controller;
		}

		/**
		 * Gets the REST shipping label preview controller.
		 *
		 * @return WC_REST_Connect_Shipping_Label_Preview_Controller
		 */
		public function get_rest_shipping_label_preview_controller() {
			return $this->rest_shipping_label_preview_controller;
		}

		/**
		 * Sets the REST shipping label preview controller.
		 *
		 * @param WC_REST_Connect_Shipping_Label_Preview_Controller $rest_shipping_label_preview_controller REST shipping label preview controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_label_preview_controller( WC_REST_Connect_Shipping_Label_Preview_Controller $rest_shipping_label_preview_controller ) {
			$this->rest_shipping_label_preview_controller = $rest_shipping_label_preview_controller;
		}

		/**
		 * Gets the REST shipping label print controller.
		 *
		 * @return WC_REST_Connect_Shipping_Label_Print_Controller
		 */
		public function get_rest_shipping_label_print_controller() {
			return $this->rest_shipping_label_print_controller;
		}

		/**
		 * Sets the REST shipping label print controller.
		 *
		 * @param WC_REST_Connect_Shipping_Label_Print_Controller $rest_shipping_label_print_controller REST shipping label print controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_label_print_controller( WC_REST_Connect_Shipping_Label_Print_Controller $rest_shipping_label_print_controller ) {
			$this->rest_shipping_label_print_controller = $rest_shipping_label_print_controller;
		}

		/**
		 * Sets the REST shipping rates controller.
		 *
		 * @param WC_REST_Connect_Shipping_Rates_Controller $rest_shipping_rates_controller REST shipping rates controller.
		 *
		 * @return void
		 */
		public function set_rest_shipping_rates_controller( WC_REST_Connect_Shipping_Rates_Controller $rest_shipping_rates_controller ) {
			$this->rest_shipping_rates_controller = $rest_shipping_rates_controller;
		}

		/**
		 * Sets the REST address normalization controller.
		 *
		 * @param WC_REST_Connect_Address_Normalization_Controller $rest_address_normalization_controller REST address normalization controller.
		 *
		 * @return void
		 */
		public function set_rest_address_normalization_controller( WC_REST_Connect_Address_Normalization_Controller $rest_address_normalization_controller ) {
			$this->rest_address_normalization_controller = $rest_address_normalization_controller;
		}

		/**
		 * Sets the REST shipping carrier types controller.
		 *
		 * @param WC_REST_Connect_Shipping_Carrier_Types_Controller $rest_carrier_types_controller REST carrier types controller.
		 *
		 * @return void
		 */
		public function set_carrier_types_controller( WC_REST_Connect_Shipping_Carrier_Types_Controller $rest_carrier_types_controller ) {
			$this->rest_carrier_types_controller = $rest_carrier_types_controller;
		}

		/**
		 * Sets the REST migration flag controller.
		 *
		 * @param WC_REST_Connect_Migration_Flag_Controller $rest_migration_flag_controller REST migration flag controller.
		 *
		 * @return void
		 */
		public function set_rest_migration_flag_controller( WC_REST_Connect_Migration_Flag_Controller $rest_migration_flag_controller ) {
			$this->rest_migration_flag_controller = $rest_migration_flag_controller;
		}

		/**
		 * Gets the REST shipping carrier types controller.
		 *
		 * @return WC_REST_Connect_Shipping_Carrier_Types_Controller
		 */
		public function get_carrier_types_controller() {
			return $this->rest_carrier_types_controller;
		}

		/**
		 * Gets the service schemas validator.
		 *
		 * @return WC_Connect_Service_Schemas_Validator
		 */
		public function get_service_schemas_validator() {
			return $this->service_schemas_validator;
		}

		/**
		 * Sets the service schemas validator.
		 *
		 * @param WC_Connect_Service_Schemas_Validator $validator Service schemas validator.
		 *
		 * @return void
		 */
		public function set_service_schemas_validator( WC_Connect_Service_Schemas_Validator $validator ) {
			$this->service_schemas_validator = $validator;
		}

		/**
		 * Gets the settings pages handler.
		 *
		 * @return WC_Connect_Settings_Pages
		 */
		public function get_settings_pages() {
			return $this->settings_pages;
		}

		/**
		 * Sets the settings pages handler.
		 *
		 * @param WC_Connect_Settings_Pages $settings_pages Settings pages handler.
		 *
		 * @return void
		 */
		public function set_settings_pages( WC_Connect_Settings_Pages $settings_pages ) {
			$this->settings_pages = $settings_pages;
		}

		/**
		 * Gets the help view handler.
		 *
		 * @return WC_Connect_Help_View
		 */
		public function get_help_view() {
			return $this->help_view;
		}

		/**
		 * Sets the help view handler.
		 *
		 * @param WC_Connect_Help_View $help_view Help view handler.
		 *
		 * @return void
		 */
		public function set_help_view( WC_Connect_Help_View $help_view ) {
			$this->help_view = $help_view;
		}

		/**
		 * Sets the shipping label handler.
		 *
		 * @param WC_Connect_Shipping_Label $shipping_label Shipping label handler.
		 *
		 * @return void
		 */
		public function set_shipping_label( WC_Connect_Shipping_Label $shipping_label ) {
			$this->shipping_label = $shipping_label;
		}

		/**
		 * Sets the NUX handler.
		 *
		 * @param WC_Connect_Nux $nux NUX handler.
		 *
		 * @return void
		 */
		public function set_nux( WC_Connect_Nux $nux ) {
			$this->nux = $nux;
		}

		/**
		 * Sets the TaxJar integration handler.
		 *
		 * @param WC_Connect_TaxJar_Integration $taxjar TaxJar integration handler.
		 *
		 * @return void
		 */
		public function set_taxjar( WC_Connect_TaxJar_Integration $taxjar ) {
			$this->taxjar = $taxjar;
		}

		/**
		 * Sets the PayPal Express Checkout integration handler.
		 *
		 * @param WC_Connect_PayPal_EC $paypal_ec PayPal Express Checkout handler.
		 *
		 * @return void
		 */
		public function set_paypal_ec( WC_Connect_PayPal_EC $paypal_ec ) {
			$this->paypal_ec = $paypal_ec;
		}

		/**
		 * Sets the label reports handler.
		 *
		 * @param WC_Connect_Label_Reports $label_reports Label reports handler.
		 *
		 * @return void
		 */
		public function set_label_reports( WC_Connect_Label_Reports $label_reports ) {
			$this->label_reports = $label_reports;
		}

		/**
		 * Gets the store notices notifier.
		 *
		 * @return StoreNoticesNotifier
		 */
		public function get_store_notices_notifier() {
			return $this->store_notices_notifier;
		}

		/**
		 * Sets the store notices notifier.
		 *
		 * @param StoreNoticesNotifier $store_notices_notifier Store notices notifier.
		 *
		 * @return void
		 */
		public function set_store_notices_notifier( StoreNoticesNotifier $store_notices_notifier ) {
			$this->store_notices_notifier = $store_notices_notifier;
		}

		/**
		 * Load our textdomain
		 *
		 * @codeCoverageIgnore
		 */
		public function load_textdomain() {
			load_plugin_textdomain( 'woocommerce-services', false, dirname( plugin_basename( __FILE__ ) ) . '/i18n/languages' );
		}

		/**
		 * Ensures the Jetpack connection package is configured.
		 *
		 * @return void
		 */
		public function ensure_jetpack_connection() {
			$jetpack_config = new Automattic\Jetpack\Config();
			$jetpack_config->ensure(
				'connection',
				array(
					'slug' => WC_Connect_Jetpack::JETPACK_PLUGIN_SLUG,
					'name' => $this->get_plugin_name_for_new_sites(),
				)
			);
		}

		/**
		 * Initializes the plugin once all plugins are loaded.
		 *
		 * @return void
		 */
		public function on_plugins_loaded() {
			// First, so the schemas row stops being autoloaded even where the plugin stays idle below.
			WC_Connect_Options::maybe_disable_autoload();

			/**
			 * Allow third party logic to determine if this plugin should initiate its logic.
			 *
			 * The primary purpose here is to allow a smooth transition between the new WC Tax plugin
			 * and WooCommerce Tax (this plugin), by letting them take over all responsibilities if all three
			 * plugins are activated at the same time.
			 *
			 * @since 2.5.5
			 *
			 * @param bool $status The value will determine if we should initiate the plugins logic or not.
			 */
			if ( apply_filters( 'wc_services_will_handle_coexistence_with_woo_shipping_and_woo_tax', false ) ) {
				// Show message that WCS&T is no longer doing anything.
				add_action( 'admin_notices', array( $this, 'display_woo_shipping_and_woo_tax_are_active_notice' ) );

				// Bail, so none of our tax and shipping logic will be initiated.
				return;
			}

			if ( ! class_exists( 'WooCommerce' ) ) {
				add_action(
					'admin_notices',
					function () {
						/* translators: %s WC download URL link. */
						echo '<div class="error"><p><strong>' . sprintf( esc_html__( 'WooCommerce Tax requires the WooCommerce plugin to be installed and active. You can download %s here.', 'woocommerce-services' ), '<a href="https://wordpress.org/plugins/woocommerce/" target="_blank">WooCommerce</a>' ) . '</strong></p></div>';
					}
				);
				return;
			}

			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_blocks_integration' ) );
			add_action( 'woocommerce_blocks_loaded', array( $this, 'extend_store_api' ) );
			add_action( 'before_woocommerce_init', array( $this, 'pre_wc_init' ) );
		}

		/**
		 * Register the WooCommerceBlocks integration.
		 */
		public function register_blocks_integration() {
			add_action(
				'woocommerce_blocks_checkout_block_registration',
				function ( $integration_registry ) {
					$integration_registry->register( new WooCommerceBlocksIntegration() );
				}
			);
			add_action(
				'woocommerce_blocks_cart_block_registration',
				function ( $integration_registry ) {
					$integration_registry->register( new WooCommerceBlocksIntegration() );
				}
			);
		}

		/**
		 * Perform plugin bootstrapping that needs to happen before WC init.
		 *
		 * This allows the modification of extensions, integrations, etc.
		 */
		public function pre_wc_init() {
			$this->load_textdomain();
			$this->load_dependencies();

			$tos_accepted          = WC_Connect_Options::get_option( 'tos_accepted' );
			$tos_accepted_at_start = $tos_accepted;

			// Automated taxes already on while the opt-in waits (saved before the terms on 3.7.8, or
			// on before the terms were reset) get their rates backed up once the terms are accepted.
			// Before the acceptance below, so the request that accepts the terms remembers it too.
			if ( ! $tos_accepted && get_option( 'woocommerce_setup_jetpack_opted_in' ) ) {
				$this->taxjar->remember_automated_taxes_on_while_opt_in_waits();
			}

			// Prevent presenting users with TOS they've already
			// accepted in the core WC Setup Wizard or on WP.com.
			if ( ! $tos_accepted &&
			( $this->can_accept_tos_from_setup_opt_in() || WC_Connect_Jetpack::is_atomic_site() )
			) {
				WC_Connect_Options::update_option( 'tos_accepted', true );
				delete_option( 'woocommerce_setup_jetpack_opted_in' );

				$tos_accepted = true;

				// Rates turned on before the terms are backed up by the next request, which starts
				// with the terms accepted. Two requests that overlap here can lose the acceptance
				// again, and the rates must stay then.
				$this->taxjar->defer_backup_turned_on_before_tos();
			}

			add_action( 'admin_init', array( $this, 'admin_enqueue_scripts' ) );
			add_action( 'admin_init', array( $this->nux, 'set_up_nux_notices' ) );
			add_filter( 'all_plugins', array( $this, 'maybe_rename_plugin' ) );
			// Last, so a later filter that returns null cannot discard the refusal.
			add_filter( 'rest_dispatch_request', array( 'WC_Connect_Nux', 'restrict_tos_change_through_core_options' ), PHP_INT_MAX, 4 );

			// Automated taxes turned on before the terms are accepted do not run yet, so the store's
			// rates are backed up and cleared once the terms are accepted (the integration's init()
			// on the first request that starts with them accepted). On the request that accepts the
			// terms, update_option() outside the settings sanitizer leaves the note too.
			if ( ! $tos_accepted_at_start ) {
				add_action( 'add_option_' . WC_Connect_TaxJar_Integration::OPTION_NAME, array( $this->taxjar, 'remember_automated_taxes_added_before_tos' ), 10, 2 );
				add_action( 'update_option_' . WC_Connect_TaxJar_Integration::OPTION_NAME, array( $this->taxjar, 'remember_automated_taxes_updated_before_tos' ), 10, 2 );
			}

			if ( WC_Connect_Nux::JETPACK_NOT_CONNECTED === $this->nux->get_jetpack_install_status() ) {
				return;
			}

			// Below the return: on a store that is not connected (or has a site-only connection), a
			// saved choice would turn automated taxes on at the owner's first request after connecting.
			if ( ! $tos_accepted && get_option( 'woocommerce_setup_jetpack_opted_in' ) ) {
				add_filter( 'woocommerce_tax_settings', array( $this, 'add_automated_taxes_setting_while_opt_in_waits' ) );
			}

			add_action( 'rest_api_init', array( $this, 'tos_rest_init' ) );

			// The entire plugin should be enabled if dev mode or connected + TOS.
			if ( ! $tos_accepted ) {
				return;
			}

			add_action( 'woocommerce_init', array( $this, 'after_wc_init' ) );
		}

		/**
		 * Whether the WooCommerce setup opt-in may be stored as an accepted ToS on this request.
		 *
		 * Any shop manager can set the opt-in, and WooCommerce sets it when Jetpack registers the
		 * site, so only a user who can manage WooCommerce and may accept the terms (the connection
		 * owner, or any such user in offline mode) turns it into an accepted ToS. Every other
		 * request leaves it for that user.
		 *
		 * This runs on before_woocommerce_init, during init. A user logged in with a cookie, and
		 * WP-CLI's --user, are set by then. A REST request authenticated with an application
		 * password or a WooCommerce API key, and an XML-RPC request, still run as user 0 here,
		 * so they leave the opt-in.
		 *
		 * @since 3.7.8
		 *
		 * @return bool
		 */
		private function can_accept_tos_from_setup_opt_in() {
			return get_option( 'woocommerce_setup_jetpack_opted_in' )
				&& current_user_can( 'manage_woocommerce' )
				&& WC_Connect_Nux::current_user_can_accept_tos();
		}

		/**
		 * Let the REST settings API save the automated taxes choice while the setup opt-in waits
		 * for a user who may accept the terms.
		 *
		 * WooCommerce's tax task treats a waiting opt-in as accepted terms, so it offers "Yes
		 * please" and saves wc_connect_taxes_enabled through the REST settings API. The automated
		 * taxes setting is normally registered only once the terms are accepted, so without this
		 * the save is dropped and automated taxes stay off after the owner accepts. Only REST
		 * requests get the field: the settings page is unchanged, and nothing is sent to the tax
		 * service until the terms are accepted. Like the integration's own field, it is added
		 * only for a store in a country get_supported_countries() lists.
		 *
		 * @internal
		 *
		 * @since 3.7.8
		 *
		 * @param mixed $tax_settings Settings of the WooCommerce tax section.
		 * @return mixed The settings, with the automated taxes field added on a REST request.
		 */
		public function add_automated_taxes_setting_while_opt_in_waits( $tax_settings ) {
			// The integration does not add the field when the TaxJar plugin is active, so neither does this.
			if ( ! is_array( $tax_settings ) || ! wp_is_rest_endpoint() || class_exists( 'WC_Taxjar' ) ) {
				return $tax_settings;
			}

			// Like the integration, only for a store in a country where automated taxes can be turned on.
			$store_settings = $this->taxjar->get_store_settings();
			if ( ! $this->taxjar->is_supported_country( $store_settings['country'] ) ) {
				return $tax_settings;
			}

			foreach ( $tax_settings as $setting ) {
				if ( is_array( $setting ) && isset( $setting['id'] ) && WC_Connect_TaxJar_Integration::OPTION_NAME === $setting['id'] ) {
					return $tax_settings;
				}
			}

			$tax_settings[] = array(
				'title'   => __( 'Automated taxes', 'woocommerce-services' ),
				'id'      => WC_Connect_TaxJar_Integration::OPTION_NAME,
				'default' => 'no',
				'type'    => 'select',
				'options' => array(
					'no'  => __( 'Disable automated taxes', 'woocommerce-services' ),
					'yes' => __( 'Enable automated taxes', 'woocommerce-services' ),
				),
			);

			return $tax_settings;
		}

		/**
		 * Gets the default values from a service schema, nested objects included.
		 *
		 * @param object $schema Service schema, or one of its object properties.
		 * @return array Default values by property ID. Empty when the schema has no properties.
		 */
		public function get_service_schema_defaults( $schema ) {
			$defaults = array();

			if ( ! property_exists( $schema, 'properties' ) ) {
				return $defaults;
			}

			foreach ( get_object_vars( $schema->properties ) as $prop_id => $prop_schema ) {
				if ( property_exists( $prop_schema, 'default' ) ) {
					$defaults[ $prop_id ] = $prop_schema->default;
				}

				if (
				property_exists( $prop_schema, 'type' ) &&
				'object' === $prop_schema->type
				) {
					$defaults[ $prop_id ] = $this->get_service_schema_defaults( $prop_schema );
				}
			}

			return $defaults;
		}

		/**
		 * Saves schema default settings to a shipping method instance.
		 *
		 * @param int    $instance_id Shipping method instance ID.
		 * @param string $service_id  Service ID.
		 * @param int    $zone_id     Shipping zone ID.
		 *
		 * @return void
		 */
		public function save_defaults_to_shipping_method( $instance_id, $service_id, $zone_id ) {
			$shipping_method = WC_Shipping_Zones::get_shipping_method( $instance_id );
			$schema          = $shipping_method->get_service_schema();
			$defaults        = (object) $this->get_service_schema_defaults( $schema->service_settings );
			WC_Connect_Options::update_shipping_method_option( 'form_settings', $defaults, $service_id, $instance_id );
		}

		/**
		 * Adds a shipping method to a shipping zone.
		 *
		 * @param int    $zone_id   Shipping zone ID.
		 * @param string $method_id Service/method ID to add.
		 *
		 * @return void
		 */
		protected function add_method_to_shipping_zone( $zone_id, $method_id ) {
			$method = $this->get_service_schemas_store()->get_service_schema_by_id( $method_id );
			if ( empty( $method ) ) {
				return;
			}

			$zone        = WC_Shipping_Zones::get_zone( $zone_id );
			$instance_id = $zone->add_shipping_method( $method->method_id );
			$zone->save();

			// Dismiss the "add a method to zone" pointer.
			$this->nux->dismiss_pointer( 'wc_services_add_service_to_zone' );
		}

		/**
		 * Bootstrap our plugin and hook into WP/WC core.
		 *
		 * @codeCoverageIgnore
		 */
		public function after_wc_init() {
			$this->schedule_service_schemas_fetch();
			$this->service_settings_store->migrate_legacy_services();
			$this->attach_hooks();
			$this->init_store_notices();
		}

		/**
		 * Load all plugin dependencies.
		 */
		public function load_dependencies() {
			require_once __DIR__ . '/classes/class-wc-connect-wcst-to-wcshipping-migration-state-enum.php';
			require_once __DIR__ . '/classes/class-wc-connect-utils.php';
			require_once __DIR__ . '/classes/class-wc-connect-logger.php';
			require_once __DIR__ . '/classes/class-wc-connect-service-schemas-validator.php';
			require_once __DIR__ . '/classes/class-wc-connect-taxjar-integration.php';
			require_once __DIR__ . '/classes/class-wc-connect-custom-surcharge.php';
			require_once __DIR__ . '/classes/class-wc-connect-error-notice.php';
			require_once __DIR__ . '/classes/class-wc-connect-compatibility.php';
			require_once __DIR__ . '/classes/class-wc-connect-compatibility-wcshipping-packages.php';
			require_once __DIR__ . '/classes/class-wc-connect-shipping-method.php';
			require_once __DIR__ . '/classes/class-wc-connect-service-schemas-store.php';
			require_once __DIR__ . '/classes/class-wc-connect-service-settings-store.php';
			require_once __DIR__ . '/classes/class-wc-connect-payment-methods-store.php';
			require_once __DIR__ . '/classes/class-wc-connect-tracks.php';
			require_once __DIR__ . '/classes/class-wc-connect-help-view.php';
			require_once __DIR__ . '/classes/class-wc-connect-shipping-label.php';
			require_once __DIR__ . '/classes/class-wc-connect-nux.php';
			require_once __DIR__ . '/classes/class-wc-connect-paypal-ec.php';
			require_once __DIR__ . '/classes/class-wc-connect-label-reports.php';
			require_once __DIR__ . '/classes/class-wc-connect-privacy.php';
			require_once __DIR__ . '/classes/class-wc-connect-account-settings.php';
			require_once __DIR__ . '/classes/class-wc-connect-package-settings.php';
			require_once __DIR__ . '/classes/class-wc-connect-continents.php';
			require_once __DIR__ . '/classes/class-wc-connect-order-presenter.php';
			require_once __DIR__ . '/classes/class-wc-connect-cart-validation.php';

			$core_logger     = new WC_Logger();
			$logger          = new WC_Connect_Logger( $core_logger );
			$taxes_logger    = new WC_Connect_Logger( $core_logger, 'taxes' );
			$shipping_logger = new WC_Connect_Logger( $core_logger, 'shipping' );

			WC_Connect_Compatibility_WCShipping_Packages::maybe_enable();

			$validator = new WC_Connect_Service_Schemas_Validator();

			if ( defined( 'WOOCOMMERCE_SERVICES_LOCAL_TEST_MODE' ) ) {
				require_once __DIR__ . '/tests/php/class-wc-connect-api-client-local-test-mock.php';
				$api_client = new WC_Connect_API_Client_Local_Test_Mock( $validator, $this );
			} else {
				require_once __DIR__ . '/classes/class-wc-connect-api-client-live.php';
				$api_client = new WC_Connect_API_Client_Live( $validator, $this );
			}
			$schemas_store          = new WC_Connect_Service_Schemas_Store( $api_client, $logger );
			$settings_store         = new WC_Connect_Service_Settings_Store( $schemas_store, $api_client, $logger );
			$payment_methods_store  = new WC_Connect_Payment_Methods_Store( $settings_store, $api_client, $logger );
			$tracks                 = new WC_Connect_Tracks( $logger, __FILE__ );
			$shipping_label         = new WC_Connect_Shipping_Label( $api_client, $settings_store, $schemas_store, $payment_methods_store );
			$nux                    = new WC_Connect_Nux( $tracks, $shipping_label );
			$store_notices_notifier = new StoreNoticesNotifier( $taxes_logger->is_debug_enabled() );
			$taxjar                 = new WC_Connect_TaxJar_Integration( $api_client, $taxes_logger, $this->wc_connect_base_url, $tracks, $store_notices_notifier );
			$this->set_store_notices_notifier( $store_notices_notifier );
			$paypal_ec     = new WC_Connect_PayPal_EC( $api_client, $nux );
			$label_reports = new WC_Connect_Label_Reports( $settings_store );

			new WC_Connect_Privacy( $settings_store, $api_client );

			$this->set_logger( $logger );
			$this->set_shipping_logger( $shipping_logger );
			$this->set_api_client( $api_client );
			$this->set_service_schemas_validator( $validator );
			$this->set_service_schemas_store( $schemas_store );
			$this->set_service_settings_store( $settings_store );
			$this->set_payment_methods_store( $payment_methods_store );
			$this->set_tracks( $tracks );
			$this->set_shipping_label( $shipping_label );
			$this->set_nux( $nux );
			$this->set_taxjar( $taxjar );
			$this->set_paypal_ec( $paypal_ec );
			$this->set_label_reports( $label_reports );

			$cart_validation = new WC_Connect_Cart_Validation();
			$cart_validation->register_filters();
			$cart_validation->register_actions();
		}

		/**
		 * Load admin-only plugin dependencies.
		 */
		public function load_admin_dependencies() {
			require_once __DIR__ . '/classes/class-wc-connect-debug-tools.php';
			new WC_Connect_Debug_Tools( $this->api_client );

			$schema   = $this->get_service_schemas_store();
			$settings = $this->get_service_settings_store();
			$logger   = $this->get_logger();
			$this->set_help_view( new WC_Connect_Help_View( $schema, $this->taxjar, $settings, $logger ) );
			add_action( 'admin_notices', array( WC_Connect_Error_Notice::instance(), 'render_notice' ) );
			add_action( 'admin_notices', array( $this, 'render_schema_notices' ) );

			// Don't register settings if only_tax mode.
			if ( ! self::should_load_shipping_features() ) {
				return;
			}

			// We only use the settings page for shipping since tax settings are part of
			// the core "WooCommerce > Settings > Tax" tab.
			require_once __DIR__ . '/classes/class-wc-connect-settings-pages.php';
			$settings_pages = new WC_Connect_Settings_Pages( $this->api_client, $this->get_service_schemas_store() );
			$this->set_settings_pages( $settings_pages );

			/*
			 * Add WC Admin Notices.
			 *
			 * Skipped while serving admin-ajax.php: `is_admin()` is also true there, so without
			 * this check every admin AJAX request pays for a service-schema read and an Inbox
			 * note lookup that nothing in an AJAX response can display. Ordinary wp-admin page
			 * loads are unaffected, so eligible legacy stores still get the note the first time
			 * they open the admin.
			 */
			if ( ! wp_doing_ajax() && ! self::is_wc_shipping_activated() && self::can_add_wc_admin_notice() ) {
				require_once __DIR__ . '/classes/class-wc-connect-note-dhl-live-rates-available.php';
				WC_Connect_Note_DHL_Live_Rates_Available::init( $schema );
			}
		}

		/**
		 * Hook plugin classes into WP/WC core.
		 */
		public function attach_hooks() {
			add_action( 'rest_api_init', array( $this, 'rest_api_init' ) );

			add_action( 'admin_enqueue_scripts', array( $this->nux, 'show_pointers' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_plugin_action_links' ) );

			add_action( 'enqueue_wc_connect_script', array( $this, 'enqueue_wc_connect_script' ), 10, 2 );

			add_action( 'wc_connect_fetch_sift_config', array( $this, 'background_fetch_sift_config' ) );

			$tracks = $this->get_tracks();
			$tracks->init();

			$this->taxjar->init();
			$this->paypal_ec->init();

			// Only register shipping label-related logic if WC Shipping is not active.
			if ( self::should_load_shipping_features() ) {
				add_action( 'rest_api_init', array( $this, 'wc_api_dev_init' ), 9999 );

				$this->init_shipping_labels();
			}

			/*
			 * Regardless of disabling shipping labels if WC Shipping is active,
			 * keep live rates enabled if the store supports them.
			 */
			$this->init_live_rates();

			if ( is_admin() ) {
				$this->load_admin_dependencies();
			}
		}

		/**
		 * Init WC Store Notices.
		 */
		public function init_store_notices() {
			new StoreNoticesController( $this->get_store_notices_notifier() );
		}

		/**
		 * Extend the Store API when it is available.
		 *
		 * Registered on `woocommerce_blocks_loaded` - the same hook the block
		 * integration uses - because the Store API only exists once Blocks load and
		 * our extension only surfaces notices in the block cart/checkout. On a
		 * WooCommerce too old to ship Blocks the hook never fires, so nothing runs.
		 *
		 * The `class_exists()` guard covers the in-between case: WooCommerce versions
		 * that ship Blocks (firing this hook) but predate the top-level
		 * `Automattic\WooCommerce\StoreApi\StoreApi` class this plugin depends on.
		 * Without the guard those versions would still fatal with `Class not found`.
		 */
		public function extend_store_api() {
			if ( ! $this->is_store_api_available() ) {
				$this->log_store_api_unavailable();
				return;
			}

			$this->register_store_api_extensions();
		}

		/**
		 * Whether the WooCommerce Store API is available on this installation.
		 *
		 * @return bool
		 */
		protected function is_store_api_available() {
			return class_exists( '\Automattic\WooCommerce\StoreApi\StoreApi' );
		}

		/**
		 * Log, at most once per day, that the Store API is unavailable.
		 *
		 * `extend_store_api()` runs on `woocommerce_blocks_loaded`, which fires on
		 * nearly every request. On installs missing the StoreApi class the notice
		 * would otherwise be written on every page load, so it is throttled to once
		 * per day via a transient.
		 */
		protected function log_store_api_unavailable() {
			$transient_key = 'wcservices_store_api_unavailable_logged';

			if ( get_transient( $transient_key ) ) {
				return;
			}

			wc_get_logger()->notice(
				'StoreApi class not found. Store API extensions will not be registered.',
				array( 'source' => 'woocommerce-services' )
			);

			set_transient( $transient_key, 1, DAY_IN_SECONDS );
		}

		/**
		 * Register the plugin's Store API extensions.
		 */
		protected function register_store_api_extensions() {
			$store_api_extend_schema = $this->get_store_api_extend_schema();

			// The container can fail to resolve ExtendSchema on a partial or broken
			// WooCommerce install even when the top-level StoreApi class exists. Skip
			// registration quietly rather than passing null into typed constructors.
			if ( ! $store_api_extend_schema instanceof ExtendSchema ) {
				return;
			}

			$store_api_extension_controller = new StoreApiExtensionController( $store_api_extend_schema );

			// Register Store API extensions.
			$store_api_extension_controller->register_extension( new StoreNoticesExtension( $store_api_extend_schema ) );

			// Extend the Store API.
			$store_api_extension_controller->extend_store();
		}

		/**
		 * Resolve the plugin's ExtendSchema wrapper.
		 *
		 * Extracted as a seam so tests can substitute an unavailable schema
		 * (returning null) without exercising the WooCommerce container.
		 *
		 * @return ExtendSchema|null
		 */
		protected function get_store_api_extend_schema(): ?ExtendSchema {
			return StoreApiExtendSchema::instance();
		}

		/**
		 * Register shipping labels-related hooks.
		 *
		 * @return void
		 */
		public function init_shipping_labels() {
			add_filter( 'woocommerce_admin_reports', array( $this, 'reports_tabs' ) );

			// Initialize migration survey.
			require_once __DIR__ . '/classes/class-wc-connect-migration-survey.php';
			new WC_Connect_Migration_Survey();

			// Changing the postcode, currency, weight or dimension units affect the returned schema from the server.
			// Make sure to update the service schemas when these options change.
			// TODO: Add other options that change the schema here, or figure out a way to do it automatically.
			add_action( 'update_option_woocommerce_store_postcode', array( $this, 'queue_service_schema_refresh' ) );
			add_action( 'update_option_woocommerce_currency', array( $this, 'queue_service_schema_refresh' ) );
			add_action( 'update_option_woocommerce_weight_unit', array( $this, 'queue_service_schema_refresh' ) );
			add_action( 'update_option_woocommerce_dimension_unit', array( $this, 'queue_service_schema_refresh' ) );
			add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ), 5, 2 );
			add_action( 'woocommerce_admin_shipping_fields', array( $this, 'add_shipping_phone_to_order_fields' ) );
			add_filter( 'woocommerce_shipping_fields', array( $this, 'add_shipping_phone_to_checkout' ) );
			add_filter( 'woocommerce_get_order_address', array( $this, 'get_shipping_or_billing_phone_from_order' ), 10, 3 );
			add_action( 'woocommerce_email_after_order_table', array( $this, 'add_tracking_info_to_emails' ), 10, 3 );
			add_action( 'admin_print_footer_scripts', array( $this, 'add_sift_js_tracker' ) );
			add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_wc_connect_package_meta_data' ) );
			add_filter( 'is_protected_meta', array( $this, 'hide_wc_connect_order_meta_data' ), 10, 3 );
			add_action( 'current_screen', array( $this, 'maybe_render_upgrade_banner' ) );
		}

		/**
		 * Register live rates-related hooks.
		 *
		 * @return void
		 */
		public function init_live_rates() {
			$schemas_store = $this->get_service_schemas_store();

			if ( $schemas_store->has_service_schemas() ) {
				add_filter( 'woocommerce_shipping_methods', array( $this, 'woocommerce_shipping_methods' ) );
				add_action( 'woocommerce_load_shipping_methods', array( $this, 'woocommerce_load_shipping_methods' ) );
				add_filter( 'woocommerce_payment_gateways', array( $this, 'woocommerce_payment_gateways' ) );
				add_action( 'wc_connect_service_init', array( $this, 'init_service' ), 10, 2 );
				add_action( 'wc_connect_service_admin_options', array( $this, 'localize_and_enqueue_service_script' ), 10, 2 );
				add_action( 'woocommerce_shipping_zone_method_added', array( $this, 'shipping_zone_method_added' ), 10, 3 );
				add_action( 'wc_connect_shipping_zone_method_added', array( $this, 'save_defaults_to_shipping_method' ), 10, 3 );
				add_action( 'woocommerce_shipping_zone_method_deleted', array( $this, 'shipping_zone_method_deleted' ), 10, 3 );
				add_action( 'woocommerce_shipping_zone_method_status_toggled', array( $this, 'shipping_zone_method_status_toggled' ), 10, 4 );
			}

			add_action( 'wc_connect_fetch_service_schemas', array( $schemas_store, 'fetch_service_schemas_from_connect_server' ) );
			add_filter( 'wc_connect_shipping_service_settings', array( $this, 'shipping_service_settings' ), 10, 3 );
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'track_completed_order' ), 10, 3 );
		}

		/**
		 * Queue up a service schema refresh (on shutdown) if there isn't one already.
		 */
		public function queue_service_schema_refresh() {
			$schemas_store = $this->get_service_schemas_store();

			if ( has_action( 'shutdown', array( $schemas_store, 'fetch_service_schemas_from_connect_server' ) ) ) {
				return;
			}

			add_action( 'shutdown', array( $schemas_store, 'fetch_service_schemas_from_connect_server' ) );
		}

		/**
		 * Registers the Terms of Service REST controller.
		 *
		 * @return void
		 */
		public function tos_rest_init() {
			$settings_store = $this->get_service_settings_store();
			$logger         = $this->get_logger();

			require_once __DIR__ . '/classes/class-wc-rest-connect-base-controller.php';

			require_once __DIR__ . '/classes/class-wc-rest-connect-tos-controller.php';
			$rest_tos_controller = new WC_REST_Connect_Tos_Controller( $this->api_client, $settings_store, $logger );
			$this->set_rest_tos_controller( $rest_tos_controller );
			$rest_tos_controller->register_routes();
		}

		/**
		 * Hook the REST API
		 * Note that we cannot load our controller until this time, because prior to
		 * rest_api_init firing, WP_REST_Controller is not yet defined
		 */
		public function rest_api_init() {
			$schemas_store         = $this->get_service_schemas_store();
			$settings_store        = $this->get_service_settings_store();
			$payment_methods_store = $this->get_payment_methods_store();
			$logger                = $this->get_logger();

			if ( ! class_exists( 'WP_REST_Controller' ) ) {
				$this->logger->debug( 'Error. WP_REST_Controller could not be found', __FUNCTION__ );

				return;
			}

			// Read once: on a disconnected store this runs an uncached query on every REST request.
			$has_only_tax_functionality = self::has_only_tax_functionality();

			require_once __DIR__ . '/classes/class-wc-rest-connect-base-controller.php';

			require_once __DIR__ . '/classes/class-wc-rest-connect-account-settings-controller.php';
			$rest_account_settings_controller = new WC_REST_Connect_Account_Settings_Controller( $this->api_client, $settings_store, $logger, $this->payment_methods_store );
			$this->set_rest_account_settings_controller( $rest_account_settings_controller );
			$rest_account_settings_controller->register_routes();

			require_once __DIR__ . '/classes/class-wc-rest-connect-services-controller.php';
			$rest_services_controller = new WC_REST_Connect_Services_Controller( $this->api_client, $settings_store, $logger, $schemas_store );
			$this->set_rest_services_controller( $rest_services_controller );
			$rest_services_controller->register_routes();

			require_once __DIR__ . '/classes/class-wc-rest-connect-self-help-controller.php';
			$rest_self_help_controller = new WC_REST_Connect_Self_Help_Controller( $this->api_client, $settings_store, $logger );
			$this->set_rest_self_help_controller( $rest_self_help_controller );
			$rest_self_help_controller->register_routes();

			require_once __DIR__ . '/classes/class-wc-rest-connect-service-data-refresh-controller.php';
			$rest_service_data_refresh_controller = new WC_REST_Connect_Service_Data_Refresh_Controller( $this->api_client, $settings_store, $logger );
			$rest_service_data_refresh_controller->set_service_schemas_store( $this->get_service_schemas_store() );
			$rest_service_data_refresh_controller->register_routes();

			// Same as should_load_shipping_features(), reusing the value read above.
			if ( ! self::is_wc_shipping_activated() && ! $has_only_tax_functionality ) {

				require_once __DIR__ . '/classes/class-wc-rest-connect-packages-controller.php';
				$rest_packages_controller = new WC_REST_Connect_Packages_Controller( $this->api_client, $settings_store, $logger, $this->service_schemas_store );
				$this->set_rest_packages_controller( $rest_packages_controller );
				$rest_packages_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-controller.php';
				$rest_shipping_label_controller = new WC_REST_Connect_Shipping_Label_Controller( $this->api_client, $settings_store, $logger, $this->shipping_label, $this->payment_methods_store );
				$this->set_rest_shipping_label_controller( $rest_shipping_label_controller );
				$rest_shipping_label_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-status-controller.php';
				$rest_shipping_label_status_controller = new WC_REST_Connect_Shipping_Label_Status_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_shipping_label_status_controller( $rest_shipping_label_status_controller );
				$rest_shipping_label_status_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-refund-controller.php';
				$rest_shipping_label_refund_controller = new WC_REST_Connect_Shipping_Label_Refund_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_shipping_label_refund_controller( $rest_shipping_label_refund_controller );
				$rest_shipping_label_refund_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-preview-controller.php';
				$rest_shipping_label_preview_controller = new WC_REST_Connect_Shipping_Label_Preview_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_shipping_label_preview_controller( $rest_shipping_label_preview_controller );
				$rest_shipping_label_preview_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-print-controller.php';
				$rest_shipping_label_print_controller = new WC_REST_Connect_Shipping_Label_Print_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_shipping_label_print_controller( $rest_shipping_label_print_controller );
				$rest_shipping_label_print_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-rates-controller.php';
				$rest_shipping_rates_controller = new WC_REST_Connect_Shipping_Rates_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_shipping_rates_controller( $rest_shipping_rates_controller );
				$rest_shipping_rates_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-address-normalization-controller.php';
				$rest_address_normalization_controller = new WC_REST_Connect_Address_Normalization_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_address_normalization_controller( $rest_address_normalization_controller );
				$rest_address_normalization_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-assets-controller.php';
				$rest_assets_controller = new WC_REST_Connect_Assets_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_assets_controller( $rest_assets_controller );
				$rest_assets_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-carrier-controller.php';
				$rest_carrier_controller = new WC_REST_Connect_Shipping_Carrier_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_carrier_controller( $rest_carrier_controller );
				$rest_carrier_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-subscription-activate-controller.php';
				$rest_subscription_activate_controller = new WC_REST_Connect_Subscription_activate_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_subscription_activate_controller( $rest_subscription_activate_controller );
				$rest_subscription_activate_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-carrier-delete-controller.php';
				$rest_carrier_delete_controller = new WC_REST_Connect_Shipping_Carrier_Delete_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_carrier_delete_controller( $rest_carrier_delete_controller );
				$rest_carrier_delete_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-carrier-types-controller.php';
				$rest_carrier_types_controller = new WC_REST_Connect_Shipping_Carrier_Types_Controller( $this->api_client, $settings_store, $logger );
				$this->set_carrier_types_controller( $rest_carrier_types_controller );
				$rest_carrier_types_controller->register_routes();
			}//end if

			// Kept outside the WC Shipping check: the migration posts its flag after it activates WC Shipping.
			if ( ! $has_only_tax_functionality ) {
				require_once __DIR__ . '/classes/class-wc-rest-connect-migration-flag-controller.php';
				$rest_migration_flag_controller = new WC_REST_Connect_Migration_Flag_Controller( $this->api_client, $settings_store, $logger, $this->tracks );
				$this->set_rest_migration_flag_controller( $rest_migration_flag_controller );
				$rest_migration_flag_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-carriers-controller.php';
				$rest_carriers_controller = new WC_REST_Connect_Shipping_Carriers_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_carriers_controller( $rest_carriers_controller );
				$rest_carriers_controller->register_routes();

				require_once __DIR__ . '/classes/class-wc-rest-connect-subscriptions-controller.php';
				$rest_subscriptions_controller = new WC_REST_Connect_Subscriptions_Controller( $this->api_client, $settings_store, $logger );
				$this->set_rest_subscriptions_controller( $rest_subscriptions_controller );
				$rest_subscriptions_controller->register_routes();
			}

			require_once __DIR__ . '/classes/class-wc-rest-connect-shipping-label-eligibility-controller.php';
			$rest_shipping_label_eligibility_controller = new WC_REST_Connect_Shipping_Label_Eligibility_Controller(
				$this->api_client,
				$settings_store,
				$logger,
				$this->shipping_label,
				$this->payment_methods_store,
				$has_only_tax_functionality
			);

			$rest_shipping_label_eligibility_controller->register_routes();

			/**
			 * We need 4 objects instantiated in `WC_Connect_Loader` to construct WC_REST_Connect_WCShipping_Compatibility_Packages_Controller.
			 *
			 * Since these objects are created here but the call to
			 * WC_Connect_Compatibility_WCShipping_Packages::maybe_enable() happens earlier,
			 * to keep the REST controller instantiation within that class this hook is introduced,
			 * passing the `WC_Connect_Loader` as an argument.
			 *
			 * @see WC_Connect_Compatibility_WCShipping_Packages::register_rest_controller_hooks
			 *
			 * @since 2.8.2
			 *
			 * @param WC_Connect_Loader $this The plugin loader instance.
			 */
			do_action( 'wcservices_rest_api_init', $this );

			add_filter( 'rest_request_before_callbacks', array( $this, 'log_rest_api_errors' ), 10, 3 );
		}

		/**
		 * If the required v3 REST API endpoints haven't been loaded at this point, load the local copies of said endpoints.
		 * Delete this when the "v3" REST API is included in all the WC versions we support.
		 */
		public function wc_api_dev_init() {
			/*
			 * Ask whether WooCommerce *provides* the endpoint, not whether it happens to be in the
			 * route table for this request.
			 *
			 * Since WooCommerce 9.2 the wc/v3 namespace is registered lazily: Server::get_rest_namespaces()
			 * consults wc_rest_should_load_namespace(), which returns false whenever the current request
			 * targets a different known namespace (wc/store, wc-analytics, wc-admin, ...). On all of those
			 * requests /wc/v3/data/continents is legitimately absent even though core supplies it, so
			 * registering our bundled copy there is dead work: the request cannot dispatch to the route,
			 * and route registrations do not outlive the request that made them.
			 */
			if ( $this->core_provides_continents_controller() ) {
				return;
			}

			$rest_server     = rest_get_server();
			$existing_routes = $rest_server->get_routes();
			if ( ! isset( $existing_routes['/wc/v3/data/continents'] ) ) {
				// The controller below constructs WC_Connect_Continents; keep the fallback self-contained
				// rather than relying on load_dependencies() having already required it.
				require_once __DIR__ . '/classes/class-wc-connect-continents.php';
				require_once __DIR__ . '/classes/wc-api-dev/class-wc-rest-dev-data-controller.php';
				require_once __DIR__ . '/classes/wc-api-dev/class-wc-rest-dev-data-continents-controller.php';
				$continents = new WC_REST_Dev_Data_Continents_Controller();
				$continents->register_routes();
			}
		}

		/**
		 * Whether WooCommerce core supplies the /wc/v3/data/continents controller.
		 *
		 * Answered with class_exists(), which resolves through WooCommerce's autoloader — its
		 * wc_rest_ branch searches includes/rest-api/Controllers/Version{1,2,3}/ — so the answer
		 * does not depend on what the current request has loaded so far. Core has shipped this
		 * controller since WC 3.5.
		 *
		 * Kept as its own method so the fallback branch of wc_api_dev_init() is reachable from a
		 * test: on any supported WooCommerce the class does exist, and class_exists() cannot be
		 * made to answer otherwise within a process.
		 *
		 * @return bool
		 */
		protected function core_provides_continents_controller() {
			return class_exists( 'WC_REST_Data_Continents_Controller' );
		}

		/**
		 * Log any WP_Errors encountered before our REST API callbacks
		 *
		 * Note: intended to be hooked into 'rest_request_before_callbacks'
		 *
		 * WordPress applies that filter before the route's permission check, and skips the
		 * check when the request already failed (invalid JSON, missing or invalid params).
		 * So only requests the route itself allows are logged. The error line is always
		 * written; the request body only when debug logging is on, shortened and escaped.
		 * The admin error notice is not touched.
		 *
		 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send to the client. Usually a WP_REST_Response.
		 * @param array                                            $handler  Route handler used for the request.
		 * @param WP_REST_Request                                  $request  Request used to generate the response.
		 *
		 * @return mixed - pass through value of $response.
		 */
		public function log_rest_api_errors( $response, $handler, $request ) {
			if ( ! is_wp_error( $response ) || ! $request instanceof WP_REST_Request ) {
				return $response;
			}

			if ( 0 !== strpos( $request->get_route(), '/wc/v1/connect/' ) || ! $this->rest_route_allows_request( $handler, $request ) ) {
				return $response;
			}

			$logger     = $this->get_logger();
			$route_info = $request->get_method() . ' ' . $this->encode_for_log( $request->get_route() );

			// log() rather than error(): a REST error must not replace the admin error notice.
			$logger->log( $response, $route_info, true );

			// A request with no body has nothing to add.
			if ( $logger->is_logging_enabled() && '' !== (string) $request->get_body() ) {
				$logger->log( $route_info, $this->format_rest_body_for_log( $request->get_body() ) );
			}

			return $response;
		}

		/**
		 * Whether the route's own permission check allows a request.
		 *
		 * WordPress skips its own check for a request that failed validation. It still
		 * calls the callback afterwards to build the Allow header, which does not decide
		 * access. A missing or non-callable check counts as denied.
		 *
		 * @param array|mixed     $handler Route handler used for the request.
		 * @param WP_REST_Request $request Request used to generate the response.
		 *
		 * @return bool
		 */
		private function rest_route_allows_request( $handler, $request ) {
			if ( ! is_array( $handler ) || empty( $handler['permission_callback'] ) || ! is_callable( $handler['permission_callback'] ) ) {
				return false;
			}

			$permission = call_user_func( $handler['permission_callback'], $request );

			return ! is_wp_error( $permission ) && false !== $permission && null !== $permission;
		}

		/**
		 * JSON-encode request text for the log.
		 *
		 * ASCII line breaks and control characters are escaped, so the text cannot add lines
		 * of its own to the log. Invalid UTF-8 is replaced rather than dropping the text.
		 *
		 * @param string $text Text taken from the request.
		 *
		 * @return string The quoted, escaped text.
		 */
		private function encode_for_log( $text ) {
			$encoded = wp_json_encode( (string) $text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

			return false === $encoded ? '""' : $encoded;
		}

		/**
		 * Describe a request body for the log: its length and an encoded excerpt.
		 *
		 * @param string $body Raw request body.
		 *
		 * @return string
		 */
		private function format_rest_body_for_log( $body ) {
			$body    = (string) $body;
			$length  = strlen( $body );
			$is_long = $length > self::REST_ERROR_LOG_BODY_LIMIT;
			$excerpt = $body;

			if ( $is_long ) {
				$excerpt = function_exists( 'mb_strcut' )
					? mb_strcut( $body, 0, self::REST_ERROR_LOG_BODY_LIMIT, 'UTF-8' )
					: substr( $body, 0, self::REST_ERROR_LOG_BODY_LIMIT );
			}

			return sprintf( 'body, %d bytes: %s%s', $length, $this->encode_for_log( $excerpt ), $is_long ? '...' : '' );
		}

		/**
		 * Added to the wc_connect_shipping_service_settings filter, returns service settings
		 *
		 * @param array     $settings    Existing service settings.
		 * @param string    $method_id   Shipping method ID.
		 * @param int|false $instance_id Shipping method instance ID, or false.
		 *
		 * @return array Augmented service settings.
		 */
		public function shipping_service_settings( $settings, $method_id, $instance_id ) {
			$settings_store = $this->get_service_settings_store();
			$schemas_store  = $this->get_service_schemas_store();
			$service_schema = $schemas_store->get_service_schema_by_id_or_instance_id( $instance_id ? $instance_id : $method_id );
			if ( ! $service_schema ) {
				return array_merge(
					$settings,
					array(
						'formType'   => 'services',
						'methodId'   => $method_id,
						'instanceId' => $instance_id,
					)
				);
			}

			return array_merge(
				$settings,
				array(
					'storeOptions' => $settings_store->get_store_options(),
					'formSchema'   => $service_schema->service_settings,
					'formLayout'   => $service_schema->form_layout,
					'formData'     => $settings_store->get_service_settings( $method_id, $instance_id ),
					'formType'     => 'services',
					'methodId'     => $method_id,
					'instanceId'   => $instance_id,
				)
			);
		}

		/**
		 * Load shipping method settings.
		 *
		 * This function is added to the wc_connect_service_admin_options action by this class
		 * (see attach_hooks) and then that action is fired by WC_Connect_Shipping_Method::admin_options
		 * to get the service instance form layout and settings bundled inside wcConnectData
		 * as the form container is emitted into the body's HTML
		 *
		 * @param string    $method_id   Shipping method ID.
		 * @param int|false $instance_id Shipping method instance ID, or false.
		 *
		 * @return void
		 */
		public function localize_and_enqueue_service_script( $method_id, $instance_id = false ) {
			if ( ! function_exists( 'get_rest_url' ) ) {
				return;
			}

			/**
			 * Enqueues the WC Connect admin script with the given root view and arguments.
			 *
			 * @since 1.5.0
			 *
			 * @param string $root_view  The root view identifier to render.
			 * @param array  $extra_args Extra arguments passed to the script.
			 */
			do_action(
				'enqueue_wc_connect_script',
				'wc-connect-service-settings',
				array(
					'methodId'   => $method_id,
					'instanceId' => $instance_id,
				)
			);
		}

		/**
		 * Filter function for adding the report tabs
		 *
		 * @param array $reports - report tabs meta.
		 * @return array report tabs with WCS tabs added.
		 */
		public function reports_tabs( $reports ) {
			$reports['wcs_labels'] = array(
				'title'   => __( 'Shipping Labels', 'woocommerce-services' ),
				'reports' => array(
					'connect_labels' => array(
						'title'       => __( 'Shipping Labels', 'woocommerce-services' ),
						'description' => '',
						'hide_title'  => true,
						'callback'    => array( $this->label_reports, 'output_report' ),
					),
				),
			);

			return $reports;
		}

		/**
		 * Send completed order details to Connect Server to check live rates usage.
		 * Attached to the woocommerce_order_details_after_order_table hook
		 *
		 * @param int   $order_id int for completed order ID.
		 * @param array $data Post data for order.
		 * @param array $order WC_Order object containing completed order details.
		 */
		public function track_completed_order( $order_id, $data, $order ) {
			$logger   = $this->get_logger();
			$services = array();
			$packages = WC()->cart->get_shipping_packages();

			foreach ( $packages as $package ) {
				$shipping_methods  = WC()->shipping()->load_shipping_methods( $package );
				$shipping_packages = WC()->shipping()->calculate_shipping_for_package( $package );

				// Only process the valid shipping package.
				if ( empty( $shipping_packages['rates'] ) || ! is_array( $shipping_packages['rates'] ) ) {
					continue;
				}

				$shipping_rates = $shipping_packages['rates'];

				$shipping_method_ids = array();
				foreach ( $shipping_rates as $rate ) {
					if ( ! in_array( $rate->method_id, $shipping_method_ids, true ) ) {
						$shipping_method_ids[] = $rate->method_id;
					}
				}

				foreach ( $shipping_methods as $method ) {
					if ( $method instanceof WC_Connect_Shipping_Method ) {
						$service_settings = $method->get_service_settings();
						$service_schema   = $method->get_service_schema();
						$instance_id      = $method->get_instance_id();
						$service_id       = $service_schema->id;

						if ( is_null( $instance_id ) || ! in_array( "wc_services_$service_id", $shipping_method_ids, true ) ) {
							continue;
						}

						$services[] = array(
							'id'               => $service_id,
							'instance'         => $instance_id,
							'service_settings' => $service_settings,
						);
					}
				}
			}//end foreach

			if ( empty( $services ) ) {
				return;
			}

			$api_client = $this->get_api_client();
			$response   = $api_client->track_subscription_event( $services );
			if ( is_wp_error( $response ) ) {
				if ( is_a( $logger, 'WC_Connect_Logger' ) ) {
					$logger->error(
						sprintf(
							'Unable to send subscription event: %s',
							$response->get_error_message()
						),
						__FUNCTION__
					);
				}
			}
		}

		/**
		 * Add tracking info (if available) to completed emails using the woocommerce_email_after_order_table hook.
		 *
		 * @param bool|\WC_Order|\WC_Order_Refund $order         Order object the email is for.
		 * @param bool                            $sent_to_admin Whether the email is sent to the admin.
		 * @param bool                            $plain_text    Whether the email is plain text.
		 *
		 * @return void
		 */
		public function add_tracking_info_to_emails( $order, $sent_to_admin, $plain_text ) {

			// Abort if no $order was passed, if the order is not marked as 'completed' or if another extension is handling the emailing.
			if ( ! $order
				|| ! $order->has_status( 'completed' )
				|| ! WC_Connect_Extension_Compatibility::should_email_tracking_details( $order->get_id() ) ) {
				return;
			}

			$labels = $this->service_settings_store->get_label_order_meta_data( $order->get_id() );

			// Abort if there are no labels.
			if ( empty( $labels ) ) {
				return;
			}

			$markup     = '';
			$link_color = get_option( 'woocommerce_email_text_color' );

			// Generate a table row for each label.
			foreach ( $labels as $label ) {
				$carrier         = $label['carrier_id'];
				$carrier_service = $this->get_service_schemas_store()->get_service_schema_by_id( $carrier );
				$carrier_label   = ( ! $carrier_service || empty( $carrier_service->carrier_name ) ) ? strtoupper( $carrier ) : $carrier_service->carrier_name;
				$tracking        = $label['tracking'];
				$error           = array_key_exists( 'error', $label );
				$refunded        = array_key_exists( 'refund', $label );

				// If the label has an error or is refunded, move to the next label.
				if ( $error || $refunded ) {
					continue;
				}

				if ( $plain_text ) {
					// Should look like '- USPS: 9405536897846173912345' in plain text mode.
					$markup .= '- ' . $carrier_label . ': ' . $tracking . "\n";
					continue;
				}

				$markup .= '<tr>';
				$markup .= '<td class="td" scope="col">' . esc_html( $carrier_label ) . '</td>';

				switch ( $carrier ) {
					case 'fedex':
						$tracking_url = 'https://www.fedex.com/apps/fedextrack/?action=track&tracknumbers=' . $tracking;
						break;
					case 'usps':
						$tracking_url = 'https://tools.usps.com/go/TrackConfirmAction.action?tLabels=' . $tracking;
						break;
					case 'ups':
						$tracking_url = 'https://www.ups.com/track?tracknum=' . $tracking;
						break;
					case 'dhlexpress':
						$tracking_url = 'https://www.dhl.com/en/express/tracking.html?AWB=' . $tracking . '&brand=DHL';
						break;
				}

				$markup .= '<td class="td" scope="col">';
				$markup .= '<a href="' . esc_url( $tracking_url ) . '" style="color: ' . esc_attr( $link_color ) . '">' . esc_html( $tracking ) . '</a>';
				$markup .= '</td>';
				$markup .= '</tr>';
			}//end foreach

			// Abort if all labels are refunded.
			if ( empty( $markup ) ) {
				return;
			}

			if ( $plain_text ) {
				echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";
				echo esc_html( mb_strtoupper( __( 'Tracking', 'woocommerce-services' ), 'UTF-8' ) ) . "\n\n";
				echo wp_kses( $markup, array() );
				return;
			}

			?>
				<div style="font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; margin-bottom: 40px;">
					<h2><?php esc_html_e( 'Tracking', 'woocommerce-services' ); ?></h2>
					<table class="td" cellspacing="0" cellpadding="6" style="margin-top: 10px; width: 100%;">
						<thead>
							<tr>
								<th class="td" scope="col"><?php esc_html_e( 'Provider', 'woocommerce-services' ); ?></th>
								<th class="td" scope="col"><?php esc_html_e( 'Tracking number', 'woocommerce-services' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php echo wp_kses_post( $markup ); ?>
						</tbody>
					</table>
				</div>
			<?php
		}

		/**
		 * Hook fetching the available services from the connect server
		 */
		public function schedule_service_schemas_fetch() {
			$schemas_store     = $this->get_service_schemas_store();
			$has_schemas       = $schemas_store->has_service_schemas();
			$last_fetch_result = $schemas_store->get_last_fetch_result_code();

			if ( ! $has_schemas && '401' !== $last_fetch_result ) {
				// Don't retry auth failures wait for next scheduled time.
				$schemas_store->fetch_service_schemas_from_connect_server();
			} elseif ( defined( 'WOOCOMMERCE_CONNECT_FREQUENT_FETCH' ) && WOOCOMMERCE_CONNECT_FREQUENT_FETCH ) {
				$schemas_store->fetch_service_schemas_from_connect_server();
			} elseif ( ! wp_next_scheduled( 'wc_connect_fetch_service_schemas' ) ) {
				wp_schedule_event( time(), 'daily', 'wc_connect_fetch_service_schemas' );
			}
		}

		/**
		 * Inject API Client and Logger into WC Connect shipping method instances.
		 *
		 * @param WC_Connect_Shipping_Method $method            Shipping method instance to initialize.
		 * @param int|string                 $id_or_instance_id Service ID or shipping method instance ID.
		 *
		 * @return void
		 */
		public function init_service( WC_Connect_Shipping_Method $method, $id_or_instance_id ) {

			// TODO - make more generic - allow things other than WC_Connect_Shipping_Method to work here.

			$method->set_api_client( $this->get_api_client() );
			$method->set_logger( $this->get_shipping_logger() );
			$method->set_service_settings_store( $this->get_service_settings_store() );

			$service_schema = $this->get_service_schemas_store()->get_service_schema_by_id_or_instance_id( $id_or_instance_id );

			if ( $service_schema ) {
				$method->set_service_schema( $service_schema );
			}
		}

		/**
		 * Returns a reference to a service (e.g. WC_Connect_Shipping_Method) of
		 * a particular id so we can avoid instantiating them multiple times
		 *
		 * @param string $class_name Class name of service to create (e.g. WC_Connect_Shipping_Method).
		 * @param string $service_id Service id of service to create (e.g. usps).
		 * @return mixed
		 */
		protected function get_service_object_by_id( $class_name, $service_id ) {
			if ( ! array_key_exists( $service_id, $this->service_object_cache ) ) {
				$this->service_object_cache[ $service_id ] = new $class_name( $service_id );
			}

			return $this->service_object_cache[ $service_id ];
		}

		/**
		 * Filters in shipping methods for things like WC_Shipping::get_shipping_method_class_names
		 *
		 * @param array $shipping_methods Registered shipping methods keyed by ID.
		 * @return mixed Shipping methods including WC Connect services.
		 */
		public function woocommerce_shipping_methods( $shipping_methods ) {
			$shipping_service_ids = $this->get_service_schemas_store()->get_all_shipping_method_ids();

			foreach ( $shipping_service_ids as $shipping_service_id ) {
				$shipping_methods[ $shipping_service_id ] = $this->get_service_object_by_id( 'WC_Connect_Shipping_Method', $shipping_service_id );
			}

			return $shipping_methods;
		}

		/**
		 * Registers shipping methods for use in things like the Add Shipping Method dialog
		 * on the Shipping Zones view
		 */
		public function woocommerce_load_shipping_methods() {
			$shipping_service_ids = $this->get_service_schemas_store()->get_all_shipping_method_ids();

			foreach ( $shipping_service_ids as $shipping_service_id ) {
				$shipping_method = $this->get_service_object_by_id( 'WC_Connect_Shipping_Method', $shipping_service_id );
				WC_Shipping::instance()->register_shipping_method( $shipping_method );
			}
		}

		/**
		 * Filters the registered WooCommerce payment gateways.
		 *
		 * @param array $payment_gateways Registered payment gateways.
		 *
		 * @return array Payment gateways.
		 */
		public function woocommerce_payment_gateways( $payment_gateways ) {
			return $payment_gateways;
		}

		/**
		 * Reads the localized i18n JSON file for the current locale.
		 *
		 * @return string Locale JSON data, or '{}' when unavailable.
		 */
		private function get_i18n_json() {
			$i18n_json = plugin_dir_path( __FILE__ ) . 'i18n/languages/woocommerce-services-' . get_locale() . '.json';
			if ( is_file( $i18n_json ) && is_readable( $i18n_json ) ) {
				$locale_data = @file_get_contents( $i18n_json );
				if ( $locale_data ) {
					return $locale_data;
				}
			}
			// Return empty if we have nothing to return so it doesn't fail when parsed in JS.
			return '{}';
		}

		/**
		 * Return true if we are on the order list page wp-admin/edit.php?post_type=shop_order.
		 *
		 * @return boolean
		 */
		public function should_render_upgrade_banner() {
			if ( ! is_admin() ) {
				return false;
			}

			$screen = get_current_screen();
			if ( ! $screen || ! isset( $screen->id ) ) {
				return false;
			}

			if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
				return false;
			}

			$wc_order_screen_id = wc_get_page_screen_id( 'shop_order' );
			if ( ! $wc_order_screen_id ) {
				return false;
			}

			// Order list page doesn't have the action parameter in the querystring.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: distinguishes WooCommerce's order list screen from the single order screen, which is the only one that carries the action arg. It only gates which assets are enqueued.
			if ( isset( $_GET['action'] ) ) {
				return false;
			}

			// All WC settings pages.
			if ( 'woocommerce_page_wc-settings' === $screen->id ) {
				return true;
			}

			/*
			* Non-HPOS:
			*   $screen->id = "edit-shop_order"
			*   $wc_order_screen_id = "shop_order"
			*
			* HPOS:
			*   $screen->id = "woocommerce_page_wc-orders"
			*   $$wc_order_screen_id = "woocommerce_page_wc-orders"
			*/
			if ( 'edit-shop_order' !== $screen->id && 'woocommerce_page_wc-orders' !== $screen->id ) {
				return false;
			}

			return true;
		}

		/**
		 * Conditionally registers the WCShipping migration upgrade banner.
		 *
		 * @return void
		 */
		public function maybe_render_upgrade_banner() {
			if ( ! $this->should_render_upgrade_banner() ) {
				// If this is not on the order list page, then don't add any action.
				return;
			}

			// Add the WCS&T to WCShipping migration notice, creating a button to update.
			$settings_store = $this->get_service_settings_store();
			if ( $settings_store->is_eligible_for_migration() && $this->shipping_label->is_store_eligible_for_shipping_label_creation() ) {
				add_action( 'admin_notices', array( $this, 'display_wcst_to_wcshipping_migration_notice' ) );
				add_action( 'admin_notices', array( $this, 'register_wcshipping_migration_modal' ) );
			}
		}

		/**
		 * Registers the React UI bundle
		 */
		public function admin_enqueue_scripts() {
			$plugin_version = self::get_wcs_version();

			wp_register_script( 'wc_connect_admin', self::get_wcs_admin_script_url(), array( 'lodash', 'moment', 'react', 'react-dom' ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			// Dev mode will handle loading the css itself to support HMR.
			$stylesheet_url = self::get_wcs_admin_style_url();
			if ( ! empty( $stylesheet_url ) ) {
				// Load CSS async to prevent blocking rendering since this css is non-essential.
				wp_add_inline_script(
					'wc_connect_admin',
					"var link = document.createElement('link');link.rel = 'stylesheet';link.type = 'text/css';link.href = '" . esc_js( $stylesheet_url ) . "';document.getElementsByTagName('HEAD')[0].appendChild(link);"
				);
			}

			wp_register_script( 'wc_services_admin_pointers', $this->wc_connect_base_url . 'woocommerce-services-admin-pointers-' . $plugin_version . '.js', array( 'wp-pointer', 'jquery' ), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, WordPress.WP.EnqueuedResourceParameters.NotInFooter -- Served from the Connect Server and the version is already in the file name, so no ?ver= is wanted. Registered in the head because the wp-pointer it drives runs before the footer.
			wp_register_style( 'wc_connect_banner', $this->wc_connect_base_url . 'woocommerce-services-banner-' . $plugin_version . '.css', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Served from the Connect Server and the version is already in the file name, so no ?ver= is wanted.
			wp_register_script( 'wc_connect_banner', $this->wc_connect_base_url . 'woocommerce-services-banner-' . $plugin_version . '.js', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, WordPress.WP.EnqueuedResourceParameters.NotInFooter -- Served from the Connect Server and the version is already in the file name, so no ?ver= is wanted. Registered in the head so the banner is styled and wired before first paint.

			$i18n_json = $this->get_i18n_json();
			// JS translations loaded from i18n/languages/woocommerce-services-{LOCALE}.json via get_i18n_json().
			wp_localize_script(
				'wc_connect_admin',
				'i18nLocale',
				array(
					'json'       => $i18n_json,
					'localeSlug' => join( '-', explode( '_', get_locale() ) ),
				)
			);
			wp_localize_script(
				'wc_connect_admin',
				'wcsPluginData',
				array(
					'assetPath'       => self::get_wc_connect_base_url(),
					'adminPluginPath' => admin_url( 'plugins.php' ),
				)
			);
		}

		/**
		 * Returns the IDs of shipping services that are active in any zone.
		 *
		 * @return array List of active shipping service IDs.
		 */
		public function get_active_shipping_services() {
			global $wpdb;
			$active_shipping_services = array();
			$shipping_service_ids     = $this->get_service_schemas_store()->get_all_shipping_method_ids();

			foreach ( $shipping_service_ids as $shipping_service_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Asks only whether an enabled zone method row exists for this method id; WC_Shipping_Zones has no such reader and would instantiate every shipping method to answer it. Not cached because zone methods are enabled and disabled from WooCommerce's own screens with no hook this plugin could invalidate on, and a stale answer would misreport the store's active services to the Connect server.
				$is_active = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT instance_id FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE is_enabled = 1 AND method_id = %s LIMIT 1;",
						$shipping_service_id
					)
				);

				if ( $is_active ) {
					$active_shipping_services[] = $shipping_service_id;
				}
			}

			return $active_shipping_services;
		}

		/**
		 * Returns the IDs of active shipping services.
		 *
		 * @return array List of active shipping service IDs.
		 */
		public function get_active_services() {
			return $this->get_active_shipping_services();
		}

		/**
		 * Determines whether a service ID belongs to a WC Connect shipping service.
		 *
		 * @param string $service_id Service ID to check.
		 *
		 * @return bool True when the service is a WC Connect shipping service.
		 */
		public function is_wc_connect_shipping_service( $service_id ) {
			$shipping_service_ids = $this->get_service_schemas_store()->get_all_shipping_method_ids();
			return in_array( $service_id, $shipping_service_ids );
		}

		/**
		 * Fires when a WC Connect shipping method is added to a zone.
		 *
		 * @param int    $instance_id Shipping method instance ID.
		 * @param string $service_id  Service/method ID.
		 * @param int    $zone_id     Shipping zone ID.
		 *
		 * @return void
		 */
		public function shipping_zone_method_added( $instance_id, $service_id, $zone_id ) {
			if ( $this->is_wc_connect_shipping_service( $service_id ) ) {
				/**
				 * Fires after a WC Connect shipping method is added to a zone.
				 *
				 * @since 0.3
				 *
				 * @param int    $instance_id Shipping method instance ID.
				 * @param string $service_id  Service/method ID.
				 * @param int    $zone_id     Shipping zone ID.
				 */
				do_action( 'wc_connect_shipping_zone_method_added', $instance_id, $service_id, $zone_id );
			}
		}

		/**
		 * Fires when a WC Connect shipping method is deleted from a zone.
		 *
		 * @param int    $instance_id Shipping method instance ID.
		 * @param string $service_id  Service/method ID.
		 * @param int    $zone_id     Shipping zone ID.
		 *
		 * @return void
		 */
		public function shipping_zone_method_deleted( $instance_id, $service_id, $zone_id ) {
			if ( $this->is_wc_connect_shipping_service( $service_id ) ) {
				WC_Connect_Options::delete_shipping_method_options( $service_id, $instance_id );
				/**
				 * Fires after a WC Connect shipping method is deleted from a zone.
				 *
				 * @since 0.3
				 *
				 * @param int    $instance_id Shipping method instance ID.
				 * @param string $service_id  Service/method ID.
				 * @param int    $zone_id     Shipping zone ID.
				 */
				do_action( 'wc_connect_shipping_zone_method_deleted', $instance_id, $service_id, $zone_id );
			}
		}

		/**
		 * Fires when a WC Connect shipping method's enabled status is toggled.
		 *
		 * @param int    $instance_id Shipping method instance ID.
		 * @param string $service_id  Service/method ID.
		 * @param int    $zone_id     Shipping zone ID.
		 * @param bool   $enabled     Whether the method is now enabled.
		 *
		 * @return void
		 */
		public function shipping_zone_method_status_toggled( $instance_id, $service_id, $zone_id, $enabled ) {
			if ( $this->is_wc_connect_shipping_service( $service_id ) ) {
				/**
				 * Fires after a WC Connect shipping method's status is toggled.
				 *
				 * @since 0.3
				 *
				 * @param int    $instance_id Shipping method instance ID.
				 * @param string $service_id  Service/method ID.
				 * @param int    $zone_id     Shipping zone ID.
				 * @param bool   $enabled     Whether the method is now enabled.
				 */
				do_action( 'wc_connect_shipping_zone_method_status_toggled', $instance_id, $service_id, $zone_id, $enabled );
			}
		}

		/**
		 * Determines whether the shipping debug meta box should be shown for a post.
		 *
		 * @param int|WP_Post $post Post ID or post object for the order.
		 *
		 * @return bool True when packing log data is present.
		 */
		public function should_show_shipping_debug_meta_box( $post ) {
			$order = WC_Connect_Compatibility::instance()->init_theorder_object( $post );

			if ( false === $order ) {
				return false;
			}

			$shipping_methods = $order->get_shipping_methods();

			foreach ( $shipping_methods as $method ) {
				if ( ! empty( $method['wc_connect_packing_log'] ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Registers WC Connect order meta boxes.
		 *
		 * @param string      $screen_id Current admin screen ID.
		 * @param int|WP_Post $post      Post ID or post object for the order.
		 *
		 * @return void
		 */
		public function add_meta_boxes( $screen_id, $post ) {

			if ( $this->shipping_label->should_show_meta_box( $post ) ) {
				add_meta_box( 'woocommerce-order-shipment-tracking', __( 'Shipment Tracking', 'woocommerce-services' ), array( $this->shipping_label, 'meta_box' ), null, 'side', 'default', array( 'context' => 'shipment_tracking' ) );

				add_meta_box( 'woocommerce-order-label', __( 'Shipping Label', 'woocommerce-services' ), array( $this->shipping_label, 'meta_box' ), null, 'normal', 'high', array( 'context' => 'shipping_label' ) );
			}

			if ( $this->should_show_shipping_debug_meta_box( $post ) ) {
				$screen = WC_Connect_Compatibility::instance()->get_order_admin_screen();
				add_meta_box( 'woocommerce-services-shipping-debug', __( 'Shipping Debug', 'woocommerce-services' ), array( $this, 'shipping_rate_packaging_debug_log_meta_box' ), $screen, 'normal', 'default' );
			}
		}

		/**
		 * Renders the shipping rate packaging debug log meta box.
		 *
		 * @param int|WP_Post $post Post ID or post object for the order.
		 *
		 * @return void
		 */
		public function shipping_rate_packaging_debug_log_meta_box( $post ) {
			$order            = wc_get_order( $post );
			$shipping_methods = $order->get_shipping_methods();

			foreach ( $shipping_methods as $method ) {
				if ( empty( $method['wc_connect_packing_log'] ) ) {
					continue;
				}

				$method_instance = new WC_Connect_Shipping_Method( $method->get_instance_id() );
				?>
				<p>
					<strong><?php esc_html_e( 'Shipping Method Name:', 'woocommerce-services' ); ?></strong>
					<?php echo esc_html( $method_instance->get_method_title() ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Shipping Method ID:', 'woocommerce-services' ); ?> </strong>
					<?php echo esc_html( $method->get_method_id() . ':' . $method->get_instance_id() ); ?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Chosen Rate:', 'woocommerce-services' ); ?> </strong>
					<?php
					echo esc_html(
						printf(
							'%s (%s%s)',
							$method->get_name(),
							get_woocommerce_currency_symbol(),
							$method->get_total()
						)
					);
					?>
				</p>
				<p>
					<strong><?php esc_html_e( 'Packing Log:', 'woocommerce-services' ); ?> </strong>
				</p>
				<pre class="packing-log"><?php echo esc_html( implode( "\n", $method['wc_connect_packing_log'] ) ); ?></pre>
				<?php
			}//end foreach
		}

		/**
		 * Hides WC Connect package meta data keys from the order item meta display.
		 *
		 * @param array $hidden_keys Existing hidden meta keys.
		 *
		 * @return array Hidden meta keys including WC Connect keys.
		 */
		public function hide_wc_connect_package_meta_data( $hidden_keys ) {
			$hidden_keys[] = 'wc_connect_packages';
			$hidden_keys[] = 'wc_connect_packing_log';
			return $hidden_keys;
		}

		/**
		 * Marks WC Connect order meta data as protected.
		 *
		 * @param bool   $protected Whether the meta key is protected.
		 * @param string $meta_key  Meta key being checked.
		 * @param string $meta_type Type of object meta is for.
		 *
		 * @return bool Whether the meta key is protected.
		 */
		public function hide_wc_connect_order_meta_data( $protected, $meta_key, $meta_type ) {
			if ( in_array( $meta_key, array( 'wc_connect_labels', 'wc_connect_destination_normalized' ), true ) ) {
				$protected = true;
			}

			return $protected;
		}

		/**
		 * Adds a shipping phone field to the checkout shipping fields.
		 *
		 * @param array $fields Existing checkout shipping fields.
		 *
		 * @return array Shipping fields including the phone field.
		 */
		public function add_shipping_phone_to_checkout( $fields ) {
			$defaults = array(
				'label'        => __( 'Phone', 'woocommerce-services' ),
				'type'         => 'tel',
				'required'     => false,
				'class'        => array( 'form-row-wide' ),
				'clear'        => true,
				'validate'     => array( 'phone' ),
				'autocomplete' => 'tel',
				'priority'     => 80,
			);

			// Use existing settings if the field exists.
			$field = isset( $fields['shipping_phone'] )
				? array_merge( $defaults, $fields['shipping_phone'] )
				: $defaults;

			// Enforce phone type, autocomplete, and validation.
			$field['type']         = 'tel';
			$field['autocomplete'] = 'tel';
			if ( ! in_array( 'tel', $field['validate'], true ) ) {
				$field['validate'][] = 'tel';
			}

			// Add to the list.
			$fields['shipping_phone'] = $field;
			return $fields;
		}

		/**
		 * Adds a phone field to the order shipping address fields.
		 *
		 * @param array $fields Existing order address fields.
		 *
		 * @return array Address fields including the phone field.
		 */
		public function add_shipping_phone_to_order_fields( $fields ) {
			$fields['phone'] = array(
				'label' => __( 'Phone', 'woocommerce-services' ),
			);
			return $fields;
		}

		/**
		 * Returns the shipping phone, falling back to the billing phone, for an order.
		 *
		 * @param array    $fields       Existing formatted address fields.
		 * @param string   $address_type Address type being formatted (e.g. 'shipping').
		 * @param WC_Order $order        Order the address belongs to.
		 *
		 * @return array Address fields, including the phone for shipping addresses.
		 */
		public function get_shipping_or_billing_phone_from_order( $fields, $address_type, WC_Order $order ) {
			if ( 'shipping' !== $address_type ) {
				return $fields;
			}

			$fields['phone'] = $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();

			return $fields;
		}

		/**
		 * Adds plugin action links shown on the Plugins screen.
		 *
		 * @param array $links Existing plugin action links.
		 *
		 * @return array Action links including the Support link.
		 */
		public function add_plugin_action_links( $links ) {
			$links[] = sprintf(
				wp_kses(
					/* translators: %s Support url */
					__( '<a href="%s">Support</a>', 'woocommerce-services' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( 'https://woocommerce.com/my-account/create-a-ticket/' )
			);
			return $links;
		}

		/**
		 * Performs a direct database check to see if any order has shipping labels.
		 * Static method to be callable from early hooks like 'all_plugins'.
		 *
		 * @return bool True if any labels exist, false otherwise.
		 */
		private static function _has_any_labels_db_check() {
			global $wpdb;

			// If $wpdb is not available yet, assume no labels (safer default).
			if ( ! is_object( $wpdb ) ) {
				return false;
			}

			$meta_table_to_check = OrderUtil::get_table_for_order_meta();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed EXISTS probe on the order meta table; core offers no "does any order carry this meta key" API, and wc_get_orders() cannot run this early (the check is reachable from the all_plugins filter). Left uncached deliberately: the answer decides whether the plugin's shipping features load at all, and the meta is also written by the WooCommerce Shipping migration, so there is no write this plugin could hang invalidation on, and serving a stale "no labels" would hide shipping from a store that has it.
			return (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT EXISTS (
						SELECT 1
						FROM %i
						WHERE meta_key = %s
						LIMIT 1
					)',
					$meta_table_to_check,
					'wc_connect_labels'
				)
			);
		}

		/**
		 * Determines if the store is configured for tax-only functionality.
		 *
		 * This method checks two conditions:
		 * 1. If Jetpack is connected and the 'only_tax' option is set to '1', it returns true.
		 * 2. If Jetpack is not connected and there are no legacy shipping labels in the database, it returns true.
		 *
		 * @return bool True if the store is configured for tax-only functionality, false otherwise.
		 */
		public static function has_only_tax_functionality() {
			$result = ( WC_Connect_Jetpack::is_connected() && '1' === WC_Connect_Options::get_option( 'only_tax' ) ) ||
						( ! WC_Connect_Jetpack::is_connected() && ! self::_has_any_labels_db_check() );

			/**
			 * Filters whether the store is configured for tax-only functionality.
			 *
			 * Allows tests to override this functionality.
			 *
			 * @since 3.0.8
			 *
			 * @param bool $result Whether the store is tax-only.
			 */
			return apply_filters( 'wc_connect_has_only_tax_functionality', $result );
		}

		/**
		 * Checks whether shipping-related functionality and views should be loaded.
		 *
		 * Shipping features should only be loaded when the WooCommerce Shipping plugin
		 * is not active and the site is not restricted to tax-only functionality.
		 *
		 * @return bool True if shipping features should be loaded, false otherwise.
		 */
		public static function should_load_shipping_features(): bool {
			return ! self::is_wc_shipping_activated() && ! self::has_only_tax_functionality();
		}

		/**
		 * Renames the plugin entry shown on the Plugins screen based on functionality.
		 *
		 * @param array $plugins Installed plugins data keyed by basename.
		 *
		 * @return array Plugins data with updated name and description.
		 */
		public function maybe_rename_plugin( $plugins ) {
			$plugin_basename = 'woocommerce-services/woocommerce-services.php';

			if ( isset( $plugins[ $plugin_basename ] ) ) {
				if ( self::has_only_tax_functionality() ) {
					$plugins[ $plugin_basename ]['Name']        = $this->get_plugin_name_for_new_sites();
					$plugins[ $plugin_basename ]['Description'] = $this->get_plugin_description_for_new_sites();
				} else {
					$plugins[ $plugin_basename ]['Name']        = $this->get_plugin_name_for_legacy_sites();
					$plugins[ $plugin_basename ]['Description'] = $this->get_plugin_description_for_legacy_sites();
				}
			}
			return $plugins;
		}

		/**
		 * Returns the plugin name used on legacy (shipping-enabled) sites.
		 *
		 * @return string Translated plugin name.
		 */
		private function get_plugin_name_for_legacy_sites() {
			return __( 'WooCommerce Tax (previously WooCommerce Shipping & Tax)', 'woocommerce-services' );
		}

		/**
		 * Returns the plugin description used on legacy (shipping-enabled) sites.
		 *
		 * @return string Translated plugin description.
		 */
		private function get_plugin_description_for_legacy_sites() {
			return __( 'Hosted services for WooCommerce: automated sales tax calculation for US stores, shipping label printing, and smoother payment setup.', 'woocommerce-services' );
		}

		/**
		 * Returns the plugin name used on new (tax-only) sites.
		 *
		 * @return string Translated plugin name.
		 */
		private function get_plugin_name_for_new_sites() {
			return __( 'WooCommerce Tax', 'woocommerce-services' );
		}

		/**
		 * Returns the plugin description used on new (tax-only) sites.
		 *
		 * @return string Translated plugin description.
		 */
		private function get_plugin_description_for_new_sites() {
			return __( 'Automated sales tax calculation for WooCommerce stores in the United States.', 'woocommerce-services' );
		}

		/**
		 * Adds the Sift JS page tracker if needed.
		 *
		 * @return void
		 */
		public function add_sift_js_tracker() {
			$sift_configurations = $this->api_client->get_sift_configuration();

			if ( is_wp_error( $sift_configurations ) ) {
				$this->schedule_background_sift_fetch();
				return;
			}

			$connected_data = WC_Connect_Jetpack::get_connection_owner_wpcom_data();

			if ( empty( $sift_configurations->beacon_key ) || empty( $connected_data['ID'] ) ) {
				return;
			}

			wp_register_script(
				'sift-science',
				'https://cdn.sift.com/s.js',
				array(),
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party script served from Sift's CDN, which versions it server side; a ?ver= we invent would be wrong.
				array(
					'strategy'  => 'defer',
					'in_footer' => true,
				)
			);

			$inline_script = sprintf(
				'var _sift = window._sift = window._sift || [];' .
				'_sift.push(["_setAccount", %s]);' .
				'_sift.push(["_setUserId", %s]);' .
				'_sift.push(["_trackPageview"]);',
				wp_json_encode( $sift_configurations->beacon_key ),
				wp_json_encode( $connected_data['ID'] )
			);

			wp_add_inline_script( 'sift-science', $inline_script, 'after' );

			wp_enqueue_script( 'sift-science' );
		}

		/**
		 * Schedule a background fetch for Sift configuration.
		 *
		 * @return void
		 */
		private function schedule_background_sift_fetch() {
			if ( get_transient( self::SIFT_FETCH_IN_PROGRESS_TRANSIENT_KEY ) ) {
				return;
			}

			set_transient( self::SIFT_FETCH_IN_PROGRESS_TRANSIENT_KEY, true, 5 * MINUTE_IN_SECONDS );

			if ( ! wp_next_scheduled( 'wc_connect_fetch_sift_config' ) ) {
				wp_schedule_single_event( time() + 1, 'wc_connect_fetch_sift_config' );
			}
		}

		/**
		 * Fetch Sift configuration in the background.
		 *
		 * @return void
		 */
		public function background_fetch_sift_config() {
			$config = $this->api_client->get_sift_configuration( true );

			if ( ! is_wp_error( $config ) ) {
				delete_transient( self::SIFT_FETCH_IN_PROGRESS_TRANSIENT_KEY );
			}
		}

		/**
		 * Enqueues the WC Connect admin React bundle and bootstrap data.
		 *
		 * @param string $root_view  Root view identifier to render in the bundle.
		 * @param array  $extra_args Extra arguments merged into the bootstrap data.
		 *
		 * @return void
		 */
		public function enqueue_wc_connect_script( $root_view, $extra_args = array() ) {
			$is_alive = $this->api_client->is_alive_cached();

			$account_settings  = new WC_Connect_Account_Settings(
				$this->service_settings_store,
				$this->payment_methods_store
			);
			$packages_settings = new WC_Connect_Package_Settings(
				$this->service_settings_store,
				$this->service_schemas_store
			);
			$payload           = array(
				'nonce'                 => wp_create_nonce( 'wp_rest' ),
				'baseURL'               => get_rest_url(),
				'wcs_server_connection' => $is_alive,
				'accountSettings'       => $account_settings->get(),
				'packagesSettings'      => $packages_settings->get(),
				'is_wcshipping_active'  => self::is_wc_shipping_activated(),
			);

			wp_localize_script( 'wc_connect_admin', 'wcConnectData', $payload );
			wp_enqueue_script( 'wc_connect_admin' );

			$debug_page_uri = add_query_arg(
				array(
					'page' => 'wc-status',
					'tab'  => 'connect',
				),
				admin_url( 'admin.php' )
			);

			$encoded_arguments = wp_json_encode( $extra_args );
			?>
				<div class="wcc-root woocommerce <?php echo esc_attr( $root_view ); ?>" data-args="<?php echo wc_esc_json( $encoded_arguments ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_esc_json() escapes JSON for use in an HTML attribute. ?>">
					<span class="form-troubles" style="opacity: 0">
						<?php
						/* translators: %s: URL of the status page */
						printf( esc_html__( 'Section not loading? Visit the <a href="%s">status page</a> for troubleshooting steps.', 'woocommerce-services' ), esc_url( $debug_page_uri ) );
						?>
					</span>
				</div>
			<?php
		}

		/**
		 * Renders admin notices supplied by the service schemas.
		 *
		 * @return void
		 */
		public function render_schema_notices() {
			$schemas = $this->get_service_schemas_store()->get_service_schemas();
			if ( empty( $schemas ) || ! property_exists( $schemas, 'notices' ) || empty( $schemas->notices ) ) {
				return;
			}
			$allowed_html = array(
				'a'      => array( 'href' => array() ),
				'strong' => array(),
				'br'     => array(),
			);
			foreach ( $schemas->notices as $notice ) {
				$dismissible = false;
				// check if the notice is dismissible.
				if ( property_exists( $notice, 'id' ) && ! empty( $notice->id ) && property_exists( $notice, 'dismissible' ) && $notice->dismissible ) {
					$dismiss_nonce_action = self::DISMISS_SERVER_NOTICE_NONCE_ACTION . '_' . $notice->id;
					$dismiss_requested    = isset( $_GET['wc-connect-dismiss-server-notice'] )
						? sanitize_text_field( wp_unslash( $_GET['wc-connect-dismiss-server-notice'] ) )
						: '';
					$dismiss_nonce        = isset( $_GET[ self::DISMISS_SERVER_NOTICE_NONCE_NAME ] )
						? sanitize_text_field( wp_unslash( $_GET[ self::DISMISS_SERVER_NOTICE_NONCE_NAME ] ) )
						: '';

					// Check if the notice is being dismissed right now. A dismissal without a valid
					// nonce, or from a user who cannot manage the store, is ignored so the notice stays.
					if (
						$dismiss_requested === $notice->id
						&& current_user_can( 'manage_woocommerce' )
						&& wp_verify_nonce( $dismiss_nonce, $dismiss_nonce_action )
					) {
						set_transient( 'wcc_notice_dismissed_' . $notice->id, true, MONTH_IN_SECONDS );
						continue;
					}
					// check if the notice has already been dismissed.
					if ( false !== get_transient( 'wcc_notice_dismissed_' . $notice->id ) ) {
						continue;
					}

					$dismissible  = true;
					$link_dismiss = wp_nonce_url(
						add_query_arg( array( 'wc-connect-dismiss-server-notice' => $notice->id ) ),
						$dismiss_nonce_action,
						self::DISMISS_SERVER_NOTICE_NONCE_NAME
					);
				}//end if
				?>
				<div class='<?php echo esc_attr( 'notice notice-' . $notice->type ); ?>' style="position: relative;">
					<?php if ( $dismissible ) : ?>
					<a href="<?php echo esc_url( $link_dismiss ); ?>" style="text-decoration: none;" class="notice-dismiss" title="<?php esc_attr_e( 'Dismiss this notice', 'woocommerce-services' ); ?>"></a>
					<?php endif; ?>
					<p><?php echo wp_kses( $notice->message, $allowed_html ); ?></p>
				</div>
				<?php
			}//end foreach
		}

		/**
		 * Check if WooCommerce Shipping has been activated.
		 *
		 * @return bool
		 */
		public static function is_wc_shipping_activated() {
			return in_array( 'woocommerce-shipping/woocommerce-shipping.php', get_option( 'active_plugins' ) );
		}

		/**
		 * Returns if both Woo Shipping and Woo Tax are active.
		 *
		 * @return bool
		 */
		public function are_woo_shipping_and_woo_tax_active() {
			$is_woo_tax_active = in_array( 'woocommerce-tax/woocommerce-tax.php', get_option( 'active_plugins' ) );

			return self::is_wc_shipping_activated() && $is_woo_tax_active;
		}

		/**
		 * Echoes an admin notice informing of Woo Shipping and Woo Tax being active.
		 *
		 * To be used in the `admin_notices` hook.
		 *
		 * @return void
		 */
		public function display_woo_shipping_and_woo_tax_are_active_notice() {
			echo '<div class="error"><p><strong>' . esc_html__( 'WC Shipping and WC Tax plugins are already active. Please deactivate WooCommerce Tax.', 'woocommerce-services' ) . '</strong></p></div>';
		}

		/**
		 * Returns the notice for migrating from WCST to WC Shipping.
		 *
		 * @return bool
		 */
		public function display_wcst_to_wcshipping_migration_notice() {
			if ( isset( $_COOKIE[ self::MIGRATION_DISMISSAL_COOKIE_KEY ] ) && 1 === (int) $_COOKIE[ self::MIGRATION_DISMISSAL_COOKIE_KEY ] ) {
				return;
			}
			$schema = $this->get_service_schemas_store();
			$banner = $schema->get_wcship_wctax_upgrade_banner();
			if ( empty( $banner ) ) {
				return;
			}

			$account_settings  = new WC_Connect_Account_Settings(
				$this->service_settings_store,
				$this->payment_methods_store
			);
			$packages_settings = new WC_Connect_Package_Settings(
				$this->service_settings_store,
				$this->service_schemas_store
			);
			$encoded_arguments = wp_json_encode(
				array(
					'nonce'            => wp_create_nonce( 'wp_rest' ),
					'baseURL'          => get_rest_url(),
					'accountSettings'  => $account_settings->get(),
					'packagesSettings' => $packages_settings->get(),
				)
			);

			echo wp_kses_post(
				sprintf(
					'<div class="notice notice-%s wcst-wcshipping-migration-notice">
					<div class="wcst-wcshipping-migration-notice__content">
					<div id="wcst_wcshipping_migration_admin_notice_feature_announcement" data-args="%s"></div>
					<p>',
					$banner->type,
					wc_esc_json( $encoded_arguments )
				) .
				sprintf(
					/* translators: %s: documentation URL */
					__( $banner->message, 'woocommerce-services' ), // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- The message is supplied by the WooCommerce Tax server.
					'https://woocommerce.com/document/woocommerce-shipping-and-tax/woocommerce-shipping/#how-do-i-migrate-from-wcst'
				) .
				sprintf(
					'</p>
					<button type="button" class="notice-dismiss %s"><span class="screen-reader-text">Dismiss this notice.</span></button>
					</div>
					<div class="notice-action"><button id="wcst-wcshipping-migration-notice__click" type="button" class="action-button">%s</button></div>
					</div>',
					$banner->dismissible ? '' : 'hide-dismissible',
					$banner->action
				)
			);
		}

		/**
		 * Registers assets and data for the WCShipping migration modal.
		 *
		 * @return void
		 */
		public function register_wcshipping_migration_modal() {
			$plugin_version = self::get_wcs_version();
			wp_register_style( 'wcst_wcshipping_migration_admin_notice', $this->wc_connect_base_url . 'woocommerce-services-wcshipping-migration-admin-notice-' . $plugin_version . '.css', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			wp_register_script( 'wcst_wcshipping_migration_admin_notice', $this->wc_connect_base_url . 'woocommerce-services-wcshipping-migration-admin-notice-' . $plugin_version . '.js', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, WordPress.WP.EnqueuedResourceParameters.NotInFooter -- Served from the Connect Server and the version is already in the file name, so no ?ver= is wanted. Registered in the head alongside the stylesheet above, which carries the same note.
			wp_localize_script(
				'wcst_wcshipping_migration_admin_notice',
				'wcsPluginData',
				array(
					'assetPath'       => self::get_wc_connect_base_url(),
					'adminPluginPath' => admin_url( 'plugins.php' ),
				)
			);
			wp_enqueue_script( 'wc_connect_admin' );
			wp_enqueue_script( 'wcst_wcshipping_migration_admin_notice' );
			wp_enqueue_style( 'wcst_wcshipping_migration_admin_notice' );
		}
	}
}//end if

register_deactivation_hook( __FILE__, array( 'WC_Connect_Loader', 'plugin_deactivation' ) );
register_uninstall_hook( __FILE__, array( 'WC_Connect_Loader', 'plugin_uninstall' ) );

// Jetpack's Rest_Authentication needs to be initialized even before plugins_loaded.
Automattic\Jetpack\Connection\Rest_Authentication::init();

if ( ! defined( 'WC_UNIT_TESTING' ) ) {
	new WC_Connect_Loader();
}
