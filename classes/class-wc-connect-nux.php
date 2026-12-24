<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Nux' ) ) {

	/**
	 * Handles the new user experience (NUX) notices, banners, and admin pointers.
	 */
	class WC_Connect_Nux {
		/**
		 * Jetpack status constants.
		 */
		const JETPACK_NOT_CONNECTED = 'not-connected';
		const JETPACK_OFFLINE_MODE  = 'offline-mode';
		const JETPACK_CONNECTED     = 'connected';

		const IS_NEW_LABEL_USER = 'wcc_is_new_label_user';

		/**
		 * Option name for dismissing success banner
		 * after the JP connection flow
		 */
		const SHOULD_SHOW_AFTER_CXN_BANNER = 'should_display_nux_after_jp_cxn_banner';

		/**
		 * Nonce action guarding the "accept the Terms of Service" link on the connection banner.
		 */
		const ACCEPT_TOS_NONCE_ACTION = 'wcs-nux-tos-accept';

		/**
		 * Nonce action guarding the "dismiss" link on the post-connection banner.
		 */
		const DISMISS_AFTER_CXN_BANNER_NONCE_ACTION = 'wcs-nux-notice-dismiss';

		/**
		 * Tracks instance used to record NUX events.
		 *
		 * @var WC_Connect_Tracks
		 */
		protected $tracks;

		/**
		 * Shipping label instance.
		 *
		 * @var WC_Connect_Shipping_Label
		 */
		private $shipping_label;

		/**
		 * Constructor.
		 *
		 * @param WC_Connect_Tracks         $tracks         Tracks instance.
		 * @param WC_Connect_Shipping_Label $shipping_label Shipping label instance.
		 */
		public function __construct( WC_Connect_Tracks $tracks, WC_Connect_Shipping_Label $shipping_label ) {
			$this->tracks         = $tracks;
			$this->shipping_label = $shipping_label;

			$this->init_pointers();
		}

		/**
		 * Get the current user's NUX notice dismissal states.
		 *
		 * @return array Array of notice states keyed by notice ID.
		 */
		private function get_notice_states() {
			$states = get_user_meta( get_current_user_id(), 'wc_connect_nux_notices', true );

			if ( ! is_array( $states ) ) {
				return array();
			}

			return $states;
		}

		/**
		 * Determine whether a given notice has been dismissed by the current user.
		 *
		 * @param string $notice Notice ID.
		 * @return bool True if the notice has been dismissed.
		 */
		public function is_notice_dismissed( $notice ) {
			$notices = $this->get_notice_states();

			return isset( $notices[ $notice ] ) && $notices[ $notice ];
		}

		/**
		 * Mark a notice as dismissed for the current user.
		 *
		 * @param string $notice Notice ID.
		 * @return void
		 */
		public function dismiss_notice( $notice ) {
			$notices            = $this->get_notice_states();
			$notices[ $notice ] = true;
			update_user_meta( get_current_user_id(), 'wc_connect_nux_notices', $notices );
		}

		/**
		 * AJAX handler to dismiss a notice for the current user.
		 *
		 * @return void
		 */
		public function ajax_dismiss_notice() {
			if ( empty( $_POST['dismissible_id'] ) ) {
				return;
			}

			check_ajax_referer( 'wc_connect_dismiss_notice', 'nonce' );
			$this->dismiss_notice( sanitize_key( $_POST['dismissible_id'] ) );
			wp_die();
		}

		/**
		 * Register the admin pointer filters.
		 *
		 * @return void
		 */
		private function init_pointers() {
			add_filter( 'wc_services_pointer_post.php', array( $this, 'register_order_page_labels_pointer' ) );
			add_filter( 'wc_services_pointer_post.php', array( $this, 'register_new_carrier_dhl_pointer' ) );
		}

		/**
		 * Enqueue the admin pointers for the current admin page.
		 *
		 * @param string $hook Current admin page hook suffix.
		 * @return void
		 */
		public function show_pointers( $hook ) {
			/**
			 * Get admin pointers for the current admin page.
			 *
			 * @since 0.9.6
			 *
			 * @param array $pointers Array of pointers.
			 */
			$pointers = apply_filters( 'wc_services_pointer_' . $hook, array() );

			if ( ! $pointers || ! is_array( $pointers ) ) {
				return;
			}

			$dismissed_pointers = $this->get_dismissed_pointers();
			$valid_pointers     = array();

			foreach ( $pointers as $pointer ) {
				if ( ! in_array( $pointer['id'], $dismissed_pointers, true ) ) {
					$valid_pointers[] = $pointer;
				}
			}

			if ( empty( $valid_pointers ) ) {
				return;
			}

			wp_enqueue_style( 'wp-pointer' );
			wp_localize_script( 'wc_services_admin_pointers', 'wcServicesAdminPointers', $valid_pointers );
			wp_enqueue_script( 'wc_services_admin_pointers' );
		}

		/**
		 * Get the list of WP pointers the current user has dismissed.
		 *
		 * @return array Array of dismissed pointer IDs.
		 */
		public function get_dismissed_pointers() {
			$data = get_user_meta( get_current_user_id(), 'dismissed_wp_pointers', true );
			if ( is_string( $data ) && 0 < strlen( $data ) ) {
				return explode( ',', $data );
			}

			return array();
		}

		/**
		 * Dismiss a WP pointer for the current user.
		 *
		 * @param string $pointer_to_dismiss Pointer ID to dismiss for the current user.
		 */
		public function dismiss_pointer( $pointer_to_dismiss ) {
			$dismissed_pointers = $this->get_dismissed_pointers();

			if ( in_array( $pointer_to_dismiss, $dismissed_pointers, true ) ) {
				return;
			}

			$dismissed_pointers[] = $pointer_to_dismiss;
			$dismissed_data       = implode( ',', $dismissed_pointers );
			update_user_meta( get_current_user_id(), 'dismissed_wp_pointers', $dismissed_data );
		}

		/**
		 * Determine whether the current site is new to shipping labels.
		 *
		 * @return bool True if no labels have been purchased on the site.
		 */
		public function is_new_labels_user() {
			$is_new_user = get_transient( self::IS_NEW_LABEL_USER );
			if ( false === $is_new_user ) {
				global $wpdb;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence probe for one meta key across all posts; core has no API for "does any post carry this meta". The answer is memoised in the IS_NEW_LABEL_USER transient a few lines below, so this runs once per transient lifetime.
				$results     = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT meta_key FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",
						'wc_connect_labels'
					)
				);
				$is_new_user = 0 === count( $results ) ? 'yes' : 'no';
				set_transient( self::IS_NEW_LABEL_USER, $is_new_user );
			}

			return 'yes' === $is_new_user;
		}

		/**
		 * Register the order page shipping labels pointer.
		 *
		 * @param array $pointers Array of pointers.
		 * @return array Filtered array of pointers.
		 */
		public function register_order_page_labels_pointer( $pointers ) {
			// If the user is not new to labels, we should just dismiss this pointer.
			if ( ! $this->is_new_labels_user() ) {
				$this->dismiss_pointer( 'wc_services_labels_metabox' );

				return $pointers;
			}

			global $post;

			if ( ! $this->shipping_label->should_show_meta_box( $post ) ) {
				return $pointers;
			}

			$supported_carriers = array( 'USPS' );
			if ( $this->shipping_label->is_dhl_express_available() ) {
				$supported_carriers[] = 'DHL';
			}

			$pointers[] = array(
				'id'      => 'wc_services_labels_metabox',
				'target'  => '#woocommerce-order-label .button',
				'options' => array(
					'content'  => sprintf(
						'<h3>%s</h3><p>%s</p>',
						__( 'Discounted Shipping Labels', 'woocommerce-services' ),
						/* translators: %s: list of supported carriers */
						sprintf( __( "When you're ready, purchase and print discounted labels from %s right here.", 'woocommerce-services' ), implode( ' or ', $supported_carriers ) )
					),
					'position' => array(
						'edge'  => 'top',
						'align' => 'left',
					),
				),
				'dim'     => true,
			);

			return $pointers;
		}

		/**
		 * Register the new DHL carrier pointer for existing label users.
		 *
		 * @param array $pointers Array of pointers.
		 * @return array Filtered array of pointers.
		 */
		public function register_new_carrier_dhl_pointer( $pointers ) {
			// New user? No need to show this alert, `wc_services_labels_metabox` will take care of communicating about DHL.
			if ( $this->is_new_labels_user() ) {
				$this->dismiss_pointer( 'wc_services_new_carrier_dhl_express' );

				return $pointers;
			}

			// Existing user? Figure out if the order supports DHL, then let them know DHL is a new carrier!
			if ( ! $this->shipping_label->is_order_dhl_express_eligible() ) {
				return $pointers;
			}

			$pointers[] = array(
				'id'      => 'wc_services_new_carrier_dhl_express',
				'target'  => '#woocommerce-order-label .button',
				'options' => array(
					'content'  => sprintf(
						'<h3>%s</h3><p>%s</p>',
						__( 'Discounted DHL Shipping Labels', 'woocommerce-services' ),
						__( 'WooCommerce Shipping now supports DHL labels for international shipments. Purchase and print discounted labels from DHL and USPS right here.', 'woocommerce-services' )
					),
					'position' => array(
						'edge'  => 'top',
						'align' => 'left',
					),
				),
				'dim'     => true,
			);

			return $pointers;
		}

		/**
		 * Determine which NUX banner, if any, should be displayed for the given status.
		 *
		 * @param array $status Connection and TOS status flags.
		 * @return string|false Banner type identifier, or false when no banner should display.
		 */
		public static function get_banner_type_to_display( $status = array() ) {
			if ( ! isset( $status['jetpack_connection_status'] ) ) {
				return false;
			}

			/*
			The NUX Flow:
			- Case 1: Jetpack not connected (with TOS or no TOS accepted):
				1. show_banner_before_connection()
				2. connect to JP
				3. show_banner_after_connection(), which sets the TOS acceptance in options
			- Case 1b: the site registered but nobody finished signing in, so there is a blog
				token and no connection owner. Jetpack reports this as "not connected", which is
				what gates the plugin, but the merchant needs to be told something different:
				there is nothing left to connect, only a sign-in to finish.
				1. show_banner_site_only_connection()
				2. finish the WordPress.com sign-in, which lands on the same flow as Case 1
			- Case 2: Jetpack connected, no TOS
				1. show_tos_only_banner(), which accepts TOS on button click
			- Case 3: Jetpack connected, and TOS accepted
				This is an existing user. Do nothing.
			*/
			switch ( $status['jetpack_connection_status'] ) {
				case self::JETPACK_NOT_CONNECTED:
					// Only callers that pass the key can get this banner, so older callers
					// keep the behaviour they have always had.
					if ( ! empty( $status['is_site_only_connection'] ) ) {
						return 'site_only_connection';
					}

					return 'before_jetpack_connection';
				case self::JETPACK_CONNECTED:
				case self::JETPACK_OFFLINE_MODE:
					// Has the user just gone through our NUX connection flow?
					if ( isset( $status['should_display_after_cxn_banner'] ) && $status['should_display_after_cxn_banner'] ) {
						return 'after_jetpack_connection';
					}

					// Has the user already accepted our TOS? Then do nothing.
					// Note: TOS is accepted during the after_connection banner.
					if (
						isset( $status['tos_accepted'] )
						&& ! $status['tos_accepted']
						&& isset( $status['can_accept_tos'] )
						&& $status['can_accept_tos']
					) {
						return 'tos_only_banner';
					}

					// TOS not accepted, but current user is not the connection owner.
					// Show an informational banner directing them to the connection owner.
					if (
						isset( $status['tos_accepted'] )
						&& ! $status['tos_accepted']
					) {
						return 'tos_informational_banner';
					}

					return false;
				default:
					return false;
			}//end switch
		}

		/**
		 * Get the current Jetpack installation/connection status.
		 *
		 * @return string One of the JETPACK_* status constants.
		 */
		public function get_jetpack_install_status() {
			if ( WC_Connect_Jetpack::is_offline_mode() ) {
				// Activated, and dev mode on.
				return self::JETPACK_OFFLINE_MODE;
			}

			// Dev mode off, check if connected.
			if ( ! WC_Connect_Jetpack::is_connected() ) {
				return self::JETPACK_NOT_CONNECTED;
			}

			return self::JETPACK_CONNECTED;
		}

		/**
		 * Whether the current user may accept the Terms of Service.
		 *
		 * Only the Jetpack connection owner may, or any user while Jetpack is in offline mode.
		 * This checks no capability, so in offline mode it is true for every user: callers must
		 * check capabilities themselves.
		 *
		 * @since 3.7.1
		 *
		 * @return bool
		 */
		public static function current_user_can_accept_tos() {
			return WC_Connect_Jetpack::is_current_user_connection_owner() || WC_Connect_Jetpack::is_offline_mode();
		}

		/**
		 * Refuse a WooCommerce core options update that could lead to an accepted Terms of
		 * Service when the current user may not accept the terms.
		 *
		 * The core wc-admin/options route lets any shop manager write wc_connect_options,
		 * which holds the acceptance and the flag that makes the owner's next admin page
		 * accept it, and woocommerce_setup_jetpack_opted_in, which pre_wc_init() turns into
		 * an accepted ToS on the next request by a user who can manage WooCommerce and may
		 * accept the terms. A user who may not accept them may not change wc_connect_options
		 * there at all; writing back its stored value is allowed. Other names must be in
		 * WooCommerce's default allow-list or its two legacy setup dismissals. Legacy grouped
		 * options can migrate into the ToS, and Jetpack options can change the owner or enable
		 * offline mode. Unknown names
		 * are refused even for unchanged values or alternative spellings. Without an owner (not
		 * connected, or a site-only connection) the opt-in stays writable, as WooCommerce
		 * sets it in its tax task and when Jetpack registers the site, before the store has
		 * an owner. The handler is matched rather than the route, so every way of reaching
		 * it is covered, and the whole request is refused.
		 *
		 * Hooked to rest_dispatch_request, which runs after the route's permission check, so
		 * a user without access to the route gets WooCommerce's own error.
		 *
		 * @internal
		 *
		 * @since 3.7.7
		 *
		 * @param mixed           $dispatch_result Result from an earlier filter, or null to dispatch.
		 * @param WP_REST_Request $request         Request used to generate the response.
		 * @param string          $route           Route matched for the request.
		 * @param array           $handler         Route handler used for the request.
		 * @return mixed The incoming result, null to let the request run, or a WP_Error to refuse it.
		 */
		public static function restrict_tos_change_through_core_options( $dispatch_result, $request, $route, $handler ) {
			if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request || ! self::is_core_options_update_handler( $handler ) ) {
				return $dispatch_result;
			}

			// The core handler writes only the JSON params.
			$params = $request->get_json_params();
			if ( ! is_array( $params ) ) {
				return null;
			}

			$changes_tos        = false;
			$has_unknown_option = false;

			// Without the list, only the two known setup dismissals below remain allowed.
			$default_permissions = array( 'Automattic\WooCommerce\Admin\API\Options', 'get_default_option_permissions' );
			$permitted_options   = is_callable( $default_permissions ) ? call_user_func( $default_permissions ) : array();
			if ( ! is_array( $permitted_options ) ) {
				$permitted_options = array();
			}

			// WooCommerce 11.1.0 writes these setup dismissals but omits them from its list.
			$permitted_options['woocommerce_admin_dismissed_mobile_app_modal']        = true;
			$permitted_options['woocommerce_admin_dismissed_in_app_marketplace_tour'] = true;

			foreach ( $params as $name => $value ) {
				// Use exact names from the unfiltered list. The legacy route can write the
				// Jetpack options our authorization check trusts, including via collation aliases.
				if ( ! array_key_exists( $name, $permitted_options ) ) {
					$has_unknown_option = true;
					continue;
				}

				switch ( $name ) {
					case 'wc_connect_options':
						// Any change counts: other keys, such as the one that arms the
						// after-connection banner, lead to an accepted ToS too.
						if ( self::differs_from_stored_option( $name, $value ) ) {
							$changes_tos = true;
						}
						break;
					case 'woocommerce_setup_jetpack_opted_in':
						if ( ! empty( $value ) && WC_Connect_Jetpack::is_connected() ) {
							$changes_tos = true;
						}
						break;
				}
			}//end foreach

			if ( ( ! $changes_tos && ! $has_unknown_option ) || self::current_user_can_accept_tos() ) {
				return null;
			}

			return new WP_Error(
				'wc_connect_tos_owner_only',
				$has_unknown_option
					? __( 'This option cannot be changed through this endpoint.', 'woocommerce-services' )
					: __( 'Only the Jetpack connection owner can change the WooCommerce Tax settings or Terms of Service acceptance.', 'woocommerce-services' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		/**
		 * Whether a value written through the core options route differs from the stored option.
		 *
		 * The stored value goes through JSON like the request did, so objects in it (such as
		 * cached payment methods) compare as arrays, and key order is ignored.
		 *
		 * @param string $option_name Option name.
		 * @param mixed  $value       Value from the request.
		 * @return bool
		 */
		private static function differs_from_stored_option( $option_name, $value ) {
			$stored = json_decode( (string) wp_json_encode( get_option( $option_name ) ), true );

			return self::sort_keys_recursively( $value ) !== self::sort_keys_recursively( $stored );
		}

		/**
		 * Sort array keys at every level, so values that differ only in key order compare equal.
		 *
		 * @param mixed $value Value to normalize.
		 * @return mixed
		 */
		private static function sort_keys_recursively( $value ) {
			if ( ! is_array( $value ) ) {
				return $value;
			}

			ksort( $value );

			return array_map( array( __CLASS__, 'sort_keys_recursively' ), $value );
		}

		/**
		 * Whether a REST handler is the WooCommerce core options update.
		 *
		 * @param array|mixed $handler Route handler used for the request.
		 * @return bool
		 */
		private static function is_core_options_update_handler( $handler ) {
			$options_class = 'Automattic\WooCommerce\Admin\API\Options';

			// No autoload: on a request the handler cannot match, the class need not load.
			return class_exists( $options_class, false )
				&& is_array( $handler )
				&& isset( $handler['callback'] )
				&& is_array( $handler['callback'] )
				&& isset( $handler['callback'][0], $handler['callback'][1] )
				&& $handler['callback'][0] instanceof $options_class
				&& 'update_options' === $handler['callback'][1];
		}

		/**
		 * Whether the WooCommerce Tax connection banner may render on the given screen.
		 *
		 * The banner only offers WooCommerce Tax, so it is confined to where WooCommerce
		 * Tax is configured: WooCommerce » Settings » Tax, including that tab's rate-table
		 * sections. The Plugins page is kept as well, since that is where a store lands
		 * right after activating the plugin and has not connected yet.
		 *
		 * @param WP_Screen|null $screen Current admin screen.
		 * @return bool
		 */
		public function should_display_nux_notice_on_screen( $screen ) {
			if ( ! $screen || ! isset( $screen->base ) ) {
				return false;
			}

			if ( 'plugins' === $screen->base ) {
				return true;
			}

			return 'woocommerce_page_wc-settings' === $screen->base
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check: WooCommerce puts the settings tab in the URL, and this only decides whether the banner is rendered on it. No state is touched here.
				&& isset( $_GET['tab'] ) && 'tax' === $_GET['tab'];
		}

		/**
		 * Determine whether TaxJar supports the given country.
		 *
		 * @see https://developers.taxjar.com/api/reference/#countries
		 *
		 * @param string $country_code Two-letter country code.
		 * @return bool True if the country is supported by TaxJar.
		 */
		public function is_taxjar_supported_country( $country_code ) {
			$taxjar_supported_countries = array_merge(
				array(
					'US',
					'CA',
					'AU',
				),
				WC()->countries->get_european_union_countries()
			);

			return in_array( $country_code, $taxjar_supported_countries );
		}

		/**
		 * Determine whether a NUX notice should display for the current store locale.
		 *
		 * @return bool True if the store's base country supports shipping or taxes.
		 */
		public function should_display_nux_notice_for_current_store_locale() {
			$store_country = WC()->countries->get_base_country();

			$supports_taxes    = $this->is_taxjar_supported_country( $store_country );
			$supports_shipping = in_array( $store_country, array( 'US', 'CA' ) );

			return $supports_shipping || $supports_taxes;
		}

		/**
		 * The features the connect banners promise a store in the given country.
		 *
		 * US stores get "automated sales tax calculation for US stores"; other stores that can turn on
		 * automated taxes get "automated tax calculation".
		 *
		 * @param string $country Store country code.
		 * @return string|false The feature list, or false when the store gets none of the features.
		 */
		public function get_feature_list_for_country( $country ) {
			$feature_list   = false;
			$supports_taxes = $this->is_taxjar_supported_country( $country );
			$is_us_store    = 'US' === $country;

			$is_ppec_active    = is_plugin_active( 'woocommerce-gateway-paypal-express-checkout/woocommerce-gateway-paypal-express-checkout.php' );
			$ppec_settings     = get_option( 'woocommerce_ppec_paypal_settings', array() );
			$supports_payments = $is_ppec_active && ( ! isset( $ppec_settings['enabled'] ) || 'yes' === $ppec_settings['enabled'] );

			if ( $supports_payments && $supports_taxes ) {
				$feature_list = $is_us_store
					? __( 'automated sales tax calculation for US stores and smoother payment setup', 'woocommerce-services' )
					: __( 'automated tax calculation and smoother payment setup', 'woocommerce-services' );
			} elseif ( $supports_payments ) {
				$feature_list = __( 'smoother payment setup', 'woocommerce-services' );
			} elseif ( $supports_taxes ) {
				$feature_list = $is_us_store
					? __( 'automated sales tax calculation for US stores', 'woocommerce-services' )
					: __( 'automated tax calculation', 'woocommerce-services' );
			}

			return $feature_list;
		}

		/**
		 * Fill a connect banner description with the features the store gets.
		 *
		 * For a store outside the US that can turn on automated taxes, the description is
		 * followed by a sentence saying that WooCommerce Tax is designed for stores based in
		 * the United States.
		 *
		 * @param string $description_base Description with a %s placeholder for the feature list.
		 * @param string $country          Store country code.
		 * @return string
		 */
		public function get_banner_description( $description_base, $country ) {
			$description = sprintf( $description_base, $this->get_feature_list_for_country( $country ) );

			if ( 'US' !== $country && $this->is_taxjar_supported_country( $country ) ) {
				$description .= ' ' . __( 'WooCommerce Tax is designed for stores based in the United States.', 'woocommerce-services' );
			}

			return $description;
		}

		/**
		 * Get the current admin page URL, for Jetpack to redirect back to.
		 *
		 * @return string
		 */
		public function get_jetpack_redirect_url() {
			$full_path = add_query_arg( array() );
			// Remove [...]/wp-admin so we can use admin_url().
			$new_index = strpos( $full_path, '/wp-admin' ) + strlen( '/wp-admin' );
			$path      = substr( $full_path, $new_index );

			return esc_url( admin_url( $path ) );
		}

		/**
		 * Set up the appropriate NUX notices and banners for the current request.
		 *
		 * @return void
		 */
		public function set_up_nux_notices() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			// Check for plugin install and activate permissions to handle Jetpack on multisites:
			// Admins might not be able to install or activate plugins, but Jetpack might already have been installed by a superadmin.
			// If this is the case, the admin can connect the site on their own, and should be able to use WCS as ususal.
			$jetpack_install_status = $this->get_jetpack_install_status();
			$can_accept_tos         = self::current_user_can_accept_tos();

			$banner_to_display = self::get_banner_type_to_display(
				array(
					'jetpack_connection_status'       => $jetpack_install_status,
					'tos_accepted'                    => WC_Connect_Options::get_option( 'tos_accepted' ),
					'can_accept_tos'                  => $can_accept_tos,
					// The after-connection banner accepts the terms on render, so only a user who may accept gets it.
					'should_display_after_cxn_banner' => $can_accept_tos && WC_Connect_Options::get_option( self::SHOULD_SHOW_AFTER_CXN_BANNER ),
					'is_site_only_connection'         => WC_Connect_Jetpack::is_site_only_connection(),
				)
			);

			switch ( $banner_to_display ) {
				case 'before_jetpack_connection':
					wp_enqueue_script( 'wc_connect_banner' );
					add_action(
						'admin_post_register_woocommerce_services_jetpack',
						array( $this, 'register_woocommerce_services_jetpack' )
					);
					wp_enqueue_style( 'wc_connect_banner' );
					add_action( 'admin_notices', array( $this, 'show_banner_before_connection' ), 9 );
					break;
				case 'site_only_connection':
					wp_enqueue_script( 'wc_connect_banner' );
					add_action(
						'admin_post_register_woocommerce_services_jetpack',
						array( $this, 'register_woocommerce_services_jetpack' )
					);
					wp_enqueue_style( 'wc_connect_banner' );
					add_action( 'admin_notices', array( $this, 'show_banner_site_only_connection' ), 9 );
					break;
				case 'tos_only_banner':
					wp_enqueue_style( 'wc_connect_banner' );
					add_action( 'admin_notices', array( $this, 'show_tos_banner' ) );
					break;
				case 'after_jetpack_connection':
					wp_enqueue_style( 'wc_connect_banner' );
					add_action( 'admin_notices', array( $this, 'show_banner_after_connection' ) );
					break;
				case 'tos_informational_banner':
					wp_enqueue_style( 'wc_connect_banner' );
					add_action( 'admin_notices', array( $this, 'show_tos_informational_banner' ) );
					break;
			}//end switch

			add_action( 'wp_ajax_wc_connect_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
		}

		/**
		 * Render the NUX banner shown before the Jetpack connection.
		 *
		 * @return void
		 */
		public function show_banner_before_connection() {
			if ( ! $this->should_display_nux_notice_for_current_store_locale() ) {
				return;
			}

			if ( ! $this->should_display_nux_notice_on_screen( get_current_screen() ) ) {
				return;
			}

			// Remove Jetpack's connect banners since we're showing our own.
			if ( class_exists( 'Jetpack_Connection_Banner' ) ) {
				$jetpack_banner = Jetpack_Connection_Banner::init();

				remove_action( 'admin_notices', array( $jetpack_banner, 'render_banner' ) );
				remove_action( 'admin_notices', array( $jetpack_banner, 'render_connect_prompt_full_screen' ) );
			}

			// Make sure that we wait until the button is clicked before displaying
			// the after_connection banner
			// so that we don't accept the TOS pre-maturely.
			WC_Connect_Options::delete_option( self::SHOULD_SHOW_AFTER_CXN_BANNER );

			$country = WC()->countries->get_base_country();
			/* translators: %s: list of features, potentially comma separated */
			$description_base = __( "WooCommerce Tax is almost ready to go! Once you connect your site to WordPress.com you'll have access to %s.", 'woocommerce-services' );
			$banner_content   = array(
				'title'             => __( 'Connect your site to activate WooCommerce Tax', 'woocommerce-services' ),
				'description'       => $this->get_banner_description( $description_base, $country ),
				'button_text'       => __( 'Connect', 'woocommerce-services' ),
				'should_show_terms' => true,
			);

			$this->show_nux_banner( $banner_content );
		}

		/**
		 * Banner for a site that is registered with WordPress.com but has no connected owner.
		 *
		 * Without it this store sees the same "connect your site" banner as a store that never
		 * connected, and the Automated taxes setting is simply absent from WooCommerce >
		 * Settings > Tax with nothing naming the reason. Both symptoms come from the same
		 * place: WC_Connect_Jetpack::is_connected() requires a connected owner, so the plugin
		 * never boots its tax integration. The sign-in is the only missing step, and the
		 * existing connect handler already takes the merchant straight to it - a site that is
		 * already registered skips registration and goes to the authorization flow.
		 */
		public function show_banner_site_only_connection() {
			if ( ! $this->should_display_nux_notice_for_current_store_locale() ) {
				return;
			}

			if ( ! $this->should_display_nux_notice_on_screen( get_current_screen() ) ) {
				return;
			}

			// Remove Jetpack's connect banners since we're showing our own.
			if ( class_exists( 'Jetpack_Connection_Banner' ) ) {
				$jetpack_banner = Jetpack_Connection_Banner::init();

				remove_action( 'admin_notices', array( $jetpack_banner, 'render_banner' ) );
				remove_action( 'admin_notices', array( $jetpack_banner, 'render_connect_prompt_full_screen' ) );
			}

			// The after-connection banner is owed to whoever finishes the sign-in from here,
			// exactly as it is for a store connecting from scratch.
			WC_Connect_Options::delete_option( self::SHOULD_SHOW_AFTER_CXN_BANNER );

			$country = WC()->countries->get_base_country();

			/* translators: %s: list of features, potentially comma separated */
			$description_base = __( 'Your site is connected to WordPress.com, but no WordPress.com account is linked to it yet. Sign in to finish connecting and unlock %s.', 'woocommerce-services' );

			$this->show_nux_banner(
				array(
					'title'             => __( 'Finish connecting your WordPress.com account', 'woocommerce-services' ),
					'description'       => $this->get_banner_description( $description_base, $country ),
					'button_text'       => __( 'Finish connecting', 'woocommerce-services' ),
					'should_show_terms' => true,
				)
			);
		}

		/**
		 * Verifies the nonce carried by a banner link before it is allowed to change any state.
		 *
		 * The banner links are plain GET links rendered into an admin notice, so without this
		 * an attacker could make a logged-in admin accept the Terms of Service or dismiss the
		 * banner just by getting them to load a URL.
		 *
		 * @param string $action Nonce action the link was created with.
		 * @return bool True when the request carries a valid nonce for $action.
		 */
		private static function is_nux_action_verified( $action ) {
			if ( empty( $_GET['_wpnonce'] ) ) {
				return false;
			}

			return (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), $action );
		}

		/**
		 * Show the banner displayed after the store connects to WordPress.com.
		 *
		 * @return void
		 */
		public function show_banner_after_connection() {
			if ( ! $this->should_display_nux_notice_for_current_store_locale() ) {
				return;
			}

			if ( ! $this->should_display_nux_notice_on_screen( get_current_screen() ) ) {
				return;
			}

			// Did the user just dismiss?
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified by self::is_nux_action_verified() on the next line before anything is written.
			if ( isset( $_GET['wcs-nux-notice'] ) && 'dismiss' === $_GET['wcs-nux-notice']
				&& self::is_nux_action_verified( self::DISMISS_AFTER_CXN_BANNER_NONCE_ACTION ) ) {
				// No longer need to keep track of whether the before connection banner was displayed.
				WC_Connect_Options::delete_option( self::SHOULD_SHOW_AFTER_CXN_BANNER );
				wp_safe_redirect( remove_query_arg( array( 'wcs-nux-notice', '_wpnonce' ) ) );
				exit;
			}

			// Only a user who may accept the terms accepts them by seeing this banner.
			if ( ! self::current_user_can_accept_tos() ) {
				if ( ! WC_Connect_Options::get_option( 'tos_accepted' ) ) {
					$this->show_tos_informational_banner();
				}
				return;
			}

			// By going through the connection process, the user has accepted our TOS.
			WC_Connect_Options::update_option( 'tos_accepted', true );

			$this->tracks->opted_in( 'connection_banner' );

			$country = WC()->countries->get_base_country();
			/* translators: %s: list of features, potentially comma separated */
			$description_base = __( 'You can now enjoy %s.', 'woocommerce-services' );

			$this->show_nux_banner(
				array(
					'status'            => 'success',
					'title'             => __( 'Setup complete.', 'woocommerce-services' ),
					'description'       => esc_html( $this->get_banner_description( $description_base, $country ) ),
					'button_text'       => __( 'Got it, thanks!', 'woocommerce-services' ),
					'button_link'       => wp_nonce_url(
						add_query_arg(
							array(
								'wcs-nux-notice' => 'dismiss',
							)
						),
						self::DISMISS_AFTER_CXN_BANNER_NONCE_ACTION
					),
					'should_show_terms' => false,
				)
			);
		}

		/**
		 * Render the Terms of Service acceptance banner.
		 *
		 * @return void
		 */
		public function show_tos_banner() {
			if ( ! $this->should_display_nux_notice_for_current_store_locale() ) {
				return;
			}

			if ( ! $this->should_display_nux_notice_on_screen( get_current_screen() ) ) {
				return;
			}

			// Only a user who may accept the terms gets the link that accepts them.
			if ( ! self::current_user_can_accept_tos() ) {
				if ( ! WC_Connect_Options::get_option( 'tos_accepted' ) ) {
					$this->show_tos_informational_banner();
				}
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is verified by self::is_nux_action_verified() on the next line before the Terms of Service acceptance is stored.
			if ( isset( $_GET['wcs-nux-tos'] ) && 'accept' === $_GET['wcs-nux-tos']
				&& self::is_nux_action_verified( self::ACCEPT_TOS_NONCE_ACTION ) ) {
				WC_Connect_Options::update_option( 'tos_accepted', true );

				$this->tracks->opted_in( 'tos_banner' );

				wp_safe_redirect( remove_query_arg( array( 'wcs-nux-tos', '_wpnonce' ) ) );
				exit;
			}

			$country = WC()->countries->get_base_country();
			/* translators: %s: list of features, potentially comma separated */
			$description_base = __( "WooCommerce Tax is almost ready to go! Once you connect your site to WordPress.com you'll have access to %s.", 'woocommerce-services' );

			$this->show_nux_banner(
				array(
					'title'             => __( 'Connect your site to activate WooCommerce Tax', 'woocommerce-services' ),
					'description'       => esc_html( $this->get_banner_description( $description_base, $country ) ),
					'button_text'       => __( 'Connect', 'woocommerce-services' ),
					'button_link'       => wp_nonce_url(
						add_query_arg(
							array(
								'wcs-nux-tos' => 'accept',
							)
						),
						self::ACCEPT_TOS_NONCE_ACTION
					),
					'should_show_terms' => true,
				)
			);
		}

		/**
		 * Render the informational banner directing users to the Jetpack connection owner.
		 *
		 * @return void
		 */
		public function show_tos_informational_banner() {
			if ( ! $this->should_display_nux_notice_for_current_store_locale() ) {
				return;
			}

			if ( ! $this->should_display_nux_notice_on_screen( get_current_screen() ) ) {
				return;
			}

			$connection_owner = WC_Connect_Jetpack::get_connection_owner();
			if ( $connection_owner ) {
				/* translators: %s: display name of the Jetpack connection owner */
				$description = sprintf( __( 'The Jetpack connection owner (%s) needs to accept the Terms of Service to activate WooCommerce Tax features.', 'woocommerce-services' ), $connection_owner->display_name );
			} else {
				$description = __( 'The Jetpack connection owner needs to accept the Terms of Service to activate WooCommerce Tax features.', 'woocommerce-services' );
			}

			$this->show_nux_banner(
				array(
					'title'             => __( 'WooCommerce Tax requires Terms of Service acceptance', 'woocommerce-services' ),
					'description'       => $description,
					'should_show_terms' => false,
				)
			);
		}

		/**
		 * Render an admin notice with its text on one side and its button on the other.
		 *
		 * @param array $content {
		 *     What the notice shows.
		 *
		 *     @type string $description       Plain text of the notice.
		 *     @type string $title             Optional. Shown in bold before the description.
		 *     @type string $status            Optional. 'warning', 'success' or 'info'. Default 'warning'.
		 *     @type string $button_text       Optional. Without it the notice has no button.
		 *     @type string $button_link       Optional. Without it the button starts the WordPress.com connection.
		 *     @type bool   $should_show_terms Optional. Whether to show the Terms of Service line.
		 *     @type string $dismissible_id    Optional. Makes the notice dismissible, and remembers it under this ID.
		 * }
		 */
		public function show_nux_banner( $content ) {
			if ( isset( $content['dismissible_id'] ) && $this->is_notice_dismissed( sanitize_key( $content['dismissible_id'] ) ) ) {
				return;
			}

			$description_id = wp_unique_id( 'wcs-nux-description-' );
			$status         = isset( $content['status'] ) && in_array( $content['status'], array( 'success', 'info' ), true )
				? $content['status']
				: 'warning';

			?>
			<div class="notice wcs-nux__notice notice-<?php echo esc_attr( $status ); ?> <?php echo isset( $content['dismissible_id'] ) ? 'is-dismissible' : ''; ?>">
				<div class="wcs-nux__notice-content">
					<p class="wcs-nux__notice-content-text" id="<?php echo esc_attr( $description_id ); ?>"<?php echo 'success' === $status ? ' role="status"' : ''; ?>>
						<?php if ( ! empty( $content['title'] ) ) : ?>
							<strong class="wcs-nux__notice-content-title"><?php echo esc_html( $content['title'] ); ?></strong>
						<?php endif; ?>
						<?php echo esc_html( $content['description'] ); ?>
					</p>
					<?php if ( isset( $content['button_text'] ) && ! empty( $content['should_show_terms'] ) ) : ?>
						<p class="wcs-nux__notice-content-tos">
							<?php
							$terms = sprintf(
								/* translators: %1$s: button text, e.g. "Connect" or "Finish connecting", %2$s: Terms of Service URL, %3$s: Privacy Policy URL */
								__( 'By clicking "%1$s", you agree to our <a href="%2$s">Terms of Service</a> and have read our <a href="%3$s">Privacy Policy</a>.', 'woocommerce-services' ),
								esc_html( $content['button_text'] ),
								'https://wordpress.com/tos/',
								'https://automattic.com/privacy/'
							);

							// Apply the new-tab attributes after translation so existing language packs keep working.
							$links = new WP_HTML_Tag_Processor( $terms );
							while ( $links->next_tag( 'a' ) ) {
								$links->set_attribute( 'target', '_blank' );
								$links->set_attribute( 'rel', 'noopener noreferrer' );
							}
							echo wp_kses(
								$links->get_updated_html(),
								array(
									'a' => array(
										'href'   => true,
										'target' => true,
										'rel'    => true,
									),
								)
							);
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php if ( isset( $content['button_text'] ) ) : ?>
					<div class="wcs-nux__notice-action">
						<?php if ( isset( $content['button_link'] ) ) : ?>
						<a
							class="wcs-nux__notice-content-button button button-primary"
							href="<?php echo esc_url( $content['button_link'] ); ?>"
							aria-describedby="<?php echo esc_attr( $description_id ); ?>"
						>
							<?php echo esc_html( $content['button_text'] ); ?>
						</a>
						<?php else : ?>
						<form action="<?php echo esc_attr( admin_url( 'admin-post.php' ) ); ?>" method="post">
							<input type="hidden" name="action" value="register_woocommerce_services_jetpack"/>
							<input type="hidden" name="redirect_url"
									value="<?php echo esc_url( $this->get_jetpack_redirect_url() ); ?>"/>
							<?php wp_nonce_field( 'wcs_nux_notice' ); ?>
							<button
								type="submit"
								class="woocommerce-services__connect-jetpack wcs-nux__notice-content-button button button-primary"
								aria-describedby="<?php echo esc_attr( $description_id ); ?>"
							>
								<?php echo esc_html( $content['button_text'] ); ?>
							</button>
						</form>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php
			if ( isset( $content['dismissible_id'] ) ) :
				// Add handler for dismissing banner. Only supports a single banner at a time.
				wp_enqueue_script( 'wp-util' );
				?>
				<script>
					(
						function ($) {
							$('.wcs-nux__notice').on('click', '.notice-dismiss', function () {
								wp.ajax.post({
									action: 'wc_connect_dismiss_notice',
									dismissible_id: "<?php echo esc_js( $content['dismissible_id'] ); ?>",
									nonce: "<?php echo esc_js( wp_create_nonce( 'wc_connect_dismiss_notice' ) ); ?>"
								})
							})
						}
					)(jQuery)
				</script>
				<?php
			endif;
		}

		/**
		 * Connects the site to Jetpack.
		 */
		public function register_woocommerce_services_jetpack() {
			check_admin_referer( 'wcs_nux_notice' );

			$redirect_url = '';
			if ( isset( $_POST['redirect_url'] ) ) {
				$redirect_url = esc_url_raw( wp_unslash( $_POST['redirect_url'] ) );
			}

			// Make sure we always display the after-connection banner
			// after the before_connection button is clicked.
			WC_Connect_Options::update_option( self::SHOULD_SHOW_AFTER_CXN_BANNER, true );

			WC_Connect_Jetpack::connect_site( $redirect_url );
		}
	}
}//end if
