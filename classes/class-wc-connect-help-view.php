<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Help_View' ) ) {

	/**
	 * Renders the WooCommerce Tax help/status admin view.
	 */
	class WC_Connect_Help_View {

		/**
		 * Service schemas store instance.
		 *
		 * @var WC_Connect_Service_Schemas_Store
		 */
		protected $service_schemas_store;

		/**
		 * Service settings store instance.
		 *
		 * @var WC_Connect_Service_Settings_Store
		 */
		protected $service_settings_store;

		/**
		 * Logger instance.
		 *
		 * @var WC_Connect_Logger
		 */
		protected $logger;

		/**
		 * TaxJar integration instance.
		 *
		 * @var WC_Connect_TaxJar_Integration
		 */
		protected $taxjar_integration;

		/**
		 * Form fieldsets.
		 *
		 * @var array
		 */
		protected $fieldsets;

		/**
		 * WC_Connect_Help_View constructor.
		 *
		 * @param WC_Connect_Service_Schemas_Store  $service_schemas_store  Service schemas store instance.
		 * @param WC_Connect_TaxJar_Integration     $taxjar_integration     TaxJar integration instance.
		 * @param WC_Connect_Service_Settings_Store $service_settings_store Service settings store instance.
		 * @param WC_Connect_Logger                 $logger                 Logger instance.
		 */
		public function __construct(
			WC_Connect_Service_Schemas_Store $service_schemas_store,
			WC_Connect_TaxJar_Integration $taxjar_integration,
			WC_Connect_Service_Settings_Store $service_settings_store,
			WC_Connect_Logger $logger
		) {

			$this->service_schemas_store  = $service_schemas_store;
			$this->service_settings_store = $service_settings_store;
			$this->logger                 = $logger;
			$this->taxjar_integration     = $taxjar_integration;

			add_filter( 'woocommerce_admin_status_tabs', array( $this, 'status_tabs' ) );
			add_action( 'woocommerce_admin_status_content_connect', array( $this, 'page' ) );
			add_action( 'wp_ajax_wcs_download_tax_backup', array( $this, 'handle_tax_backup_download' ) );
		}

		/**
		 * Builds the list of system health items shown on the help page.
		 *
		 * @return array
		 */
		protected function get_health_items() {
			$health_items = array();

			// WooCommerce.
			// Only one of the following should present.
			// Check that WooCommerce is at least 2.6 or higher (feature-plugin only).
			// Check that WooCommerce base_country is set.
			$base_country = WC()->countries->get_base_country();
			if ( version_compare( WC()->version, WOOCOMMERCE_CONNECT_MINIMUM_WOOCOMMERCE_VERSION, '<' ) ) {
				$health_item = array(
					'state'   => 'error',
					'message' => sprintf(
						/* translators: %1$s: minimum required WooCommerce version, %2$s: installed WooCommerce version */
						__( 'WooCommerce %1$s or higher is required (You are running %2$s)', 'woocommerce-services' ),
						WOOCOMMERCE_CONNECT_MINIMUM_WOOCOMMERCE_VERSION,
						WC()->version
					),
				);
			} elseif ( empty( $base_country ) ) {
				$health_item = array(
					'state'   => 'error',
					'message' => __( 'Please set Base Location in WooCommerce Settings > General', 'woocommerce-services' ),
				);
			} else {
				$health_item = array(
					'state'   => 'success',
					'message' => sprintf(
						/* translators: %s: installed WooCommerce version */
						__( 'WooCommerce %s is configured correctly', 'woocommerce-services' ),
						WC()->version
					),
				);
			}//end if
			$health_items['woocommerce'] = $health_item;

			if ( WC_Connect_Jetpack::is_offline_mode() ) {
				$health_item = array(
					'state'   => 'warning',
					'message' => __( 'This site is working in offline mode. This mode is activated when running the site on a local machine or if developer mode is enabled', 'woocommerce-services' ),
				);
			} elseif ( ! WC_Connect_Jetpack::is_connected() ) {
				$health_item = array(
					'state'   => 'error',
					'message' => __( 'Not connected to WordPress.com', 'woocommerce-services' ),
				);
			} elseif ( WC_Connect_Jetpack::is_staging_site() ) {
				$health_item = array(
					'state'   => 'warning',
					'message' => __( 'This site was identified as a staging site', 'woocommerce-services' ),
				);
			} else {
				$health_item = array(
					'state'   => 'success',
					'message' => __( 'Connected to WordPress.com', 'woocommerce-services' ),
				);
			}//end if
			$health_items['wpcom_connection'] = $health_item;

			// Automated taxes status.
			$health_items['automated_taxes'] = $this->get_tax_health_item();

			// Lastly, do the WooCommerce Tax health check.
			// Check that we have schema.
			// Check that we are able to talk to the WooCommerce Tax server.
			$schemas                              = $this->service_schemas_store->get_service_schemas();
			$last_fetch_timestamp                 = $this->service_schemas_store->get_last_fetch_timestamp();
			$health_items['woocommerce_services'] = array(
				'timestamp'           => $last_fetch_timestamp,
				'has_service_schemas' => ! is_null( $schemas ),
				'error_threshold'     => 3 * DAY_IN_SECONDS,
				'warning_threshold'   => DAY_IN_SECONDS,
			);

			return $health_items;
		}

		/**
		 * Determines whether the WooCommerce Shipping plugin is not active.
		 *
		 * @return bool
		 */
		protected function is_shipping_loaded() {
			return ! in_array( 'woocommerce-shipping/woocommerce-shipping.php', get_option( 'active_plugins' ) );
		}

		/**
		 * Builds the list of enabled shipping service status items.
		 *
		 * @return array|false
		 */
		protected function get_services_items() {
			$available_service_method_ids = $this->service_schemas_store->get_all_shipping_method_ids();
			if ( empty( $available_service_method_ids ) ) {
				return false;
			}

			$service_items = array();

			$enabled_services = $this->service_settings_store->get_enabled_services();

			foreach ( (array) $enabled_services as $enabled_service ) {
				$last_failed_request_timestamp = intval( WC_Connect_Options::get_shipping_method_option( 'failure_timestamp', -1, $enabled_service->method_id, $enabled_service->instance_id ) );

				$service_settings_url = esc_url(
					add_query_arg(
						array(
							'page'        => 'wc-settings',
							'tab'         => 'shipping',
							'instance_id' => $enabled_service->instance_id,
						),
						admin_url( 'admin.php' )
					)
				);

				// Figure out if the service has any settings saved at all.
				$service_settings = $this->service_settings_store->get_service_settings( $enabled_service->method_id, $enabled_service->instance_id );
				if ( empty( $service_settings ) ) {
					$state   = 'error';
					$message = __( 'Setup for this service has not yet been completed', 'woocommerce-services' );
				} elseif ( -1 === $last_failed_request_timestamp ) {
					$state   = 'warning';
					$message = __( 'No rate requests have yet been made for this service', 'woocommerce-services' );
				} elseif ( 0 === $last_failed_request_timestamp ) {
					$state   = 'success';
					$message = __( 'The most recent rate request was successful', 'woocommerce-services' );
				} else {
					$state   = 'error';
					$message = __( 'The most recent rate request failed', 'woocommerce-services' );
				}

				$subtitle = sprintf(
					/* translators: %s: shipping zone name */
					__( '%s Shipping Zone', 'woocommerce-services' ),
					$enabled_service->zone_name
				);

				$service_items[] = (object) array(
					'title'     => $enabled_service->title,
					'subtitle'  => $subtitle,
					'state'     => $state,
					'message'   => $message,
					'timestamp' => $last_failed_request_timestamp,
					'url'       => $service_settings_url,
				);
			}//end foreach

			return $service_items;
		}

		/**
		 * Gets the last 10 lines from the WooCommerce Tax log by feature, if it exists.
		 *
		 * @param string $feature Optional. Feature slug used to scope the log file lookup.
		 * @return array
		 */
		protected function get_debug_log_data( $feature = '' ) {
			$data       = new stdClass();
			$data->key  = '';
			$data->file = null;
			$data->tail = array();

			if ( ! method_exists( 'WC_Admin_Status', 'scan_log_files' ) ) {
				return $data;
			}

			$log_prefix = 'wc\-services';

			if ( ! empty( $feature ) ) {
				$log_prefix .= '\-' . $feature;
			}

			$logs             = WC_Admin_Status::scan_log_files();
			$latest_file_date = 0;

			foreach ( $logs as $log_key => $log_file ) {
				if ( ! preg_match( '/' . $log_prefix . '\-(?:\d{4}\-\d{2}\-\d{2}\-)?[0-9a-f]{32}\-log/', $log_key ) ) {
					continue;
				}

				$log_file_path = WC_LOG_DIR . $log_file;
				$file_date     = filemtime( $log_file_path );

				if ( $latest_file_date < $file_date ) {
					$latest_file_date = $file_date;
					$data->file       = $log_file_path;
					$data->key        = $log_key;
				}
			}

			if ( null !== $data->file ) {
				$complete_log = file( $data->file );
				$data->tail   = array_slice( $complete_log, -10 );
			}

			$line_count = count( $data->tail );
			if ( $line_count < 1 ) {
				$log_tail = array( __( 'Log is empty', 'woocommerce-services' ) );
			} else {
				$log_tail = $data->tail;
			}

			return array(
				'tail'  => implode( $log_tail ),
				'url'   => $url = add_query_arg(
					array(
						'page'     => 'wc-status',
						'tab'      => 'logs',
						'log_file' => $data->key,
					),
					admin_url( 'admin.php' )
				),
				'count' => $line_count,
			);
		}

		/**
		 * Filters the WooCommerce System Status Tabs to add connect.
		 *
		 * @param array $tabs Existing system status tabs.
		 * @return array
		 */
		public function status_tabs( $tabs ) {
			if ( ! is_array( $tabs ) ) {
				$tabs = array();
			}
			$tabs['connect'] = _x( 'WooCommerce Tax', 'The WooCommerce Tax brandname', 'woocommerce-services' );
			return $tabs;
		}

		/**
		 * Returns the data bootstrap for the help page
		 *
		 * @return array
		 */
		protected function get_form_data() {
			return array(
				'health_items'            => $this->get_health_items(),
				'services'                => $this->get_services_items(),
				'logging_enabled'         => $this->logger->is_logging_enabled(),
				'debug_enabled'           => $this->logger->is_debug_enabled(),
				'logs'                    => array(
					'shipping' => $this->get_debug_log_data( 'shipping' ),
					'taxes'    => $this->get_debug_log_data( 'taxes' ),
					'other'    => $this->get_debug_log_data(),
				),
				'tax_rate_backups'        => WC_Connect_Functions::get_backed_up_tax_rate_files(),
				'tax_backup_download_url' => add_query_arg(
					array(
						'action'   => 'wcs_download_tax_backup',
						'_wpnonce' => wp_create_nonce( 'wcs_tax_backup_download' ),
					),
					admin_url( 'admin-ajax.php' )
				),
				'is_shipping_loaded'      => $this->is_shipping_loaded(),
			);
		}

		/**
		 * Localizes the bootstrap, enqueues the script and styles for the help page
		 */
		public function page() {
			?>
				<h2>
					<?php esc_html_e( 'WooCommerce Tax Status', 'woocommerce-services' ); ?>
				</h2>
			<?php

			/**
			 * Enqueues a WooCommerce Connect admin script with localized data.
			 *
			 * @since 1.5.0
			 *
			 * @param string $script_handle The handle of the script to enqueue.
			 * @param array  $data          Data to localize for the script.
			 */
			do_action(
				'enqueue_wc_connect_script',
				'wc-connect-admin-status',
				array(
					'formData' => $this->get_form_data(),
				)
			);

			// Shipping related.
			if ( WC_Connect_Loader::should_load_shipping_features() ) {
				/**
				 * Enqueues a WooCommerce Connect admin script with localized data.
				 *
				 * @since 1.5.0
				 *
				 * @param string $script_handle The handle of the script to enqueue.
				 * @param array  $data          Data to localize for the script.
				 */
				do_action(
					'enqueue_wc_connect_script',
					'wc-connect-admin-test-print',
					array(
						'isShippingLoaded' => $this->is_shipping_loaded(),
						'storeOptions'     => $this->service_settings_store->get_store_options(),
						'paperSize'        => $this->service_settings_store->get_preferred_paper_size(),
					)
				);
			}
		}

		/**
		 * Builds the automated taxes health status item.
		 *
		 * @return array
		 */
		protected function get_tax_health_item() {
			$store_country = WC()->countries->get_base_country();
			if ( ! $this->taxjar_integration->is_supported_country( $store_country ) ) {
				return array(
					'state'              => 'error',
					'settings_link_type' => '',
					/* translators: %s: store country code */
					'message'            => sprintf( __( 'Automated taxes are not available for your store\'s country (%s). WooCommerce Tax is designed for stores based in the United States.', 'woocommerce-services' ), $store_country ),
				);
			}

			if ( class_exists( 'WC_Taxjar' ) ) {
				return array(
					'state'              => 'error',
					'settings_link_type' => '',
					'message'            => __( 'TaxJar extension detected. Automated taxes functionality is disabled', 'woocommerce-services' ),
				);
			}

			if ( ! wc_tax_enabled() ) {
				return array(
					'state'              => 'error',
					'settings_link_type' => 'general',
					'message'            => __( 'The core WooCommerce taxes functionality is disabled. Please ensure the "Enable tax rates and calculations" setting is turned "on" in the WooCommerce settings page', 'woocommerce-services' ),
				);
			}

			if ( ! $this->taxjar_integration->is_enabled() ) {
				return array(
					'state'              => 'error',
					'settings_link_type' => 'tax',
					'message'            => __( 'The automated taxes functionality is disabled. Enable the "Automated taxes" setting on the WooCommerce settings page', 'woocommerce-services' ),
				);
			}

			// Read the country the Automated taxes setting reads (after the taxjar_store_settings
			// filter), so the note shows on both screens or on neither.
			$store_settings  = $this->taxjar_integration->get_store_settings();
			$outside_us_note = $this->taxjar_integration->get_outside_us_note( $store_settings['country'] );
			if ( '' !== $outside_us_note ) {
				return array(
					'state'              => 'warning',
					'settings_link_type' => 'tax',
					'message'            => sprintf(
						/* translators: %s: note that WooCommerce Tax is designed for stores based in the United States */
						__( 'Automated taxes are enabled. %s', 'woocommerce-services' ),
						$outside_us_note
					),
				);
			}

			return array(
				'state'              => 'success',
				'settings_link_type' => 'tax',
				'message'            => __( 'Automated taxes are enabled', 'woocommerce-services' ),
			);
		}

		/**
		 * AJAX handler for secure tax backup file downloads.
		 *
		 * Verifies nonce and capability before streaming the file.
		 */
		public function handle_tax_backup_download() {
			check_ajax_referer( 'wcs_tax_backup_download', '_wpnonce' );

			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to download this file.', 'woocommerce-services' ), '', array( 'response' => 403 ) );
			}

			$filename = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';

			// Validate filename matches expected pattern: YYYY-MM-DD or legacy MM-DD-YYYY, with the -2, -3, ...
			// of a later backup in the same second and an optional hash suffix.
			if ( ! preg_match( '/^taxjar-wc_tax_rates-(\d{4}-\d{2}-\d{2}|\d{2}-\d{2}-\d{4})-\d{1,10}(-\d{1,4})?(-[0-9a-f]{32})?\.csv$/', $filename ) ) {
				wp_die( esc_html__( 'Invalid file name.', 'woocommerce-services' ), '', array( 'response' => 400 ) );
			}

			$upload_dir = wp_upload_dir();
			$file_path  = $upload_dir['basedir'] . '/woocommerce_uploads/taxes/' . $filename;

			// Fall back to the uploads root for sites where the protected directory could not be created.
			if ( ! file_exists( $file_path ) ) {
				$file_path = $upload_dir['basedir'] . '/' . $filename;
			}

			if ( ! file_exists( $file_path ) ) {
				wp_die( esc_html__( 'File not found.', 'woocommerce-services' ), '', array( 'response' => 404 ) );
			}

			nocache_headers();
			header( 'Content-Type: text/csv' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . filesize( $file_path ) );

			// Clean any output buffers to prevent corrupted downloads.
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}

			readfile( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
			exit;
		}
	}

}//end if
