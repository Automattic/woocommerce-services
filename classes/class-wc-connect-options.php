<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Options' ) ) {
	/**
	 * Manages reading, writing, and deleting WooCommerce Tax plugin options,
	 * including grouped options and per-shipping-method options.
	 */
	class WC_Connect_Options {
		/**
		 * An array that maps a grouped option type to an option name.
		 *
		 * @var array
		 */
		private static $grouped_options = array(
			'compact' => 'wc_connect_options',
		);

		/**
		 * Non-compact options stored with autoload off.
		 *
		 * The service schemas are large and only the pages that use them read them,
		 * so loading them on every request costs memory for nothing.
		 *
		 * @var array
		 */
		private static $not_autoloaded = array(
			'services',
		);

		/**
		 * Non-compact options always stored with autoload on.
		 *
		 * WC_Connect_TaxJar_Integration looks for the backup note among the autoloaded options,
		 * so a store without it runs no query for it.
		 *
		 * @var array
		 */
		private static $autoloaded = array(
			'automated_taxes_backup_pending',
		);

		/**
		 * Returns an array of option names for a given type.
		 *
		 * @param string $type The type of option to return. Defaults to 'compact'.
		 *
		 * @return array
		 */
		public static function get_option_names( $type = 'compact' ) {
			switch ( $type ) {
				case 'non_compact':
					return array(
						'error_notice',
						'services',
						'services_last_update',
						'last_heartbeat',
						'origin_address',
						'last_rate_request',
						'services_last_result_code',
						'only_tax',
						'automated_taxes_backup_pending',
					);
				case 'shipping_method':
					return array(
						'form_settings',
						'failure_timestamp',
					);
			}

			return array(
				'tos_accepted',
				'store_guid',
				'debug_logging_enabled',
				'debug_display_enabled',
				'add_payment_method_url',
				'payment_methods',
				'account_settings',
				'paper_size',
				'packages',
				'predefined_packages',
				'shipping_methods_migrated',
				'should_display_nux_after_jp_cxn_banner',
				'needs_tax_environment_setup',
				'banner_ppec',
			);
		}

		/**
		 * Deletes all options created by WooCommerce Tax, including shipping method options
		 */
		public static function delete_all_options() {
			if ( defined( 'WOOCOMMERCE_CONNECT_DEV_SERVER_URL' ) ) {
				return;
			}

			foreach ( self::$grouped_options as $group_key => $group ) {
				// Delete legacy options.
				foreach ( self::get_option_names( $group_key ) as $group_option ) {
					delete_option( "wc_connect_$group_option" );
				}

				delete_option( $group );
			}

			$non_compacts = self::get_option_names( 'non_compact' );
			foreach ( $non_compacts as $non_compact ) {
				delete_option( "wc_connect_$non_compact" );
			}

			self::delete_all_shipping_methods_options();
		}

		/**
		 * Returns the requested option.  Looks in wc_connect_options or wc_connect_$name as appropriate.
		 *
		 * @param string $name    Option name.
		 * @param mixed  $default Default value to return if the option is not set (optional).
		 *
		 * @return mixed
		 */
		public static function get_option( $name, $default = false ) {
			if ( self::is_valid( $name, 'non_compact' ) ) {
				return get_option( "wc_connect_$name", $default );
			}

			foreach ( array_keys( self::$grouped_options ) as $group ) {
				if ( self::is_valid( $name, $group ) ) {
					return self::get_grouped_option( $group, $name, $default );
				}
			}

			wp_trigger_error( 'WC_Connect_Options::get_option', esc_html( sprintf( 'Invalid WooCommerce Tax option name: %s', $name ) ), E_USER_WARNING );
			return $default;
		}

		/**
		 * Updates the single given option.  Updates wc_connect_options or wc_connect_$name as appropriate.
		 *
		 * @param string $name  Option name.
		 * @param mixed  $value Option value.
		 *
		 * @return bool Was the option successfully updated?
		 */
		public static function update_option( $name, $value ) {
			if ( self::is_valid( $name, 'non_compact' ) ) {
				if ( in_array( $name, self::$not_autoloaded, true ) ) {
					return update_option( "wc_connect_$name", $value, false );
				}
				if ( in_array( $name, self::$autoloaded, true ) ) {
					return update_option( "wc_connect_$name", $value, true );
				}
				return update_option( "wc_connect_$name", $value );
			}
			foreach ( array_keys( self::$grouped_options ) as $group ) {
				if ( self::is_valid( $name, $group ) ) {
					return self::update_grouped_option( $group, $name, $value );
				}
			}
			wp_trigger_error( 'WC_Connect_Options::update_option', esc_html( sprintf( 'Invalid WooCommerce Tax option name: %s', $name ) ), E_USER_WARNING );
			return false;
		}

		/**
		 * Turns autoload off for options that older versions saved as autoloaded.
		 *
		 * An unchanged schema refresh does not save the option again, so its autoload
		 * value would never change by itself. The check is a lookup in the autoloaded
		 * options WordPress has already loaded, so it runs no query once the row is off.
		 *
		 * @since 3.7.8
		 */
		public static function maybe_disable_autoload() {
			if ( wp_installing() ) {
				return;
			}

			// The cached copy holds what the database autoloads. The filtered list from
			// wp_load_alloptions() can also hold keys a filter adds, which are not rows.
			$alloptions = wp_cache_get( 'alloptions', 'options' );
			if ( ! is_array( $alloptions ) ) {
				$alloptions = wp_load_alloptions();
			}

			foreach ( self::$not_autoloaded as $name ) {
				$option = "wc_connect_$name";
				if ( ! isset( $alloptions[ $option ] ) ) {
					continue;
				}

				if ( wp_set_option_autoload( $option, false ) ) {
					continue;
				}

				// False means no row needed a change (it is already off or gone, and a
				// persistent object cache still lists it) or the UPDATE failed. Remove just
				// this key from the cached copy, as WordPress does when it turns autoload off,
				// so this request (and, with a persistent object cache, the next ones) does
				// not try again.
				$cached = wp_cache_get( 'alloptions', 'options', true );
				if ( is_array( $cached ) && isset( $cached[ $option ] ) ) {
					unset( $cached[ $option ] );
					wp_cache_set( 'alloptions', $cached, 'options' );
				}
			}//end foreach
		}

		/**
		 * Deletes the given option.  May be passed multiple option names as an array.
		 * Updates wc_connect_options and/or deletes wc_connect_$name as appropriate.
		 *
		 * @param string|array $names Option name, or an array of option names, to delete.
		 *
		 * @return bool Was the option successfully deleted?
		 */
		public static function delete_option( $names ) {
			$result = true;
			$names  = (array) $names;
			if ( ! self::is_valid( $names ) ) {
				wp_trigger_error( 'WC_Connect_Options::delete_option', esc_html( sprintf( 'Invalid WooCommerce Tax option names: %s', wp_json_encode( $names ) ) ), E_USER_WARNING );
				return false;
			}
			foreach ( array_intersect( $names, self::get_option_names( 'non_compact' ) ) as $name ) {
				if ( ! delete_option( "wc_connect_$name" ) ) {
					$result = false;
				}
			}
			foreach ( array_keys( self::$grouped_options ) as $group ) {
				if ( ! self::delete_grouped_option( $group, $names ) ) {
					$result = false;
				}
			}
			return $result;
		}

		/**
		 * Gets a shipping method option
		 *
		 * @param string          $name             Shipping method option name.
		 * @param mixed           $default          Default value to return if the option is not set.
		 * @param int|string      $service_id       Shipping service identifier.
		 * @param int|string|bool $service_instance Shipping service instance identifier, or false when not instance-specific.
		 *
		 * @return mixed
		 */
		public static function get_shipping_method_option( $name, $default, $service_id, $service_instance = false ) {
			$option_name = self::get_shipping_method_option_name( $name, $service_id, $service_instance );

			if ( ! $option_name ) {
				wp_trigger_error( 'WC_Connect_Options::get_shipping_method_option', esc_html( sprintf( 'Invalid WooCommerce Tax shipping method option name: %s', $name ) ), E_USER_WARNING );
				return $default;
			}

			return get_option( $option_name, $default );
		}

		/**
		 * Updates a shipping method option
		 *
		 * @param string          $name             Shipping method option name.
		 * @param mixed           $value            Option value.
		 * @param int|string      $service_id       Shipping service identifier.
		 * @param int|string|bool $service_instance Shipping service instance identifier, or false when not instance-specific.
		 *
		 * @return bool
		 */
		public static function update_shipping_method_option( $name, $value, $service_id, $service_instance = false ) {
			$option_name = self::get_shipping_method_option_name( $name, $service_id, $service_instance );

			if ( ! $option_name ) {
				wp_trigger_error( 'WC_Connect_Options::update_shipping_method_option', esc_html( sprintf( 'Invalid WooCommerce Tax shipping method option name: %s', $name ) ), E_USER_WARNING );
				return false;
			}

			return update_option( $option_name, $value );
		}

		/**
		 * Deletes a shipping method option
		 *
		 * @param string          $name             Shipping method option name.
		 * @param int|string      $service_id       Shipping service identifier.
		 * @param int|string|bool $service_instance Shipping service instance identifier, or false when not instance-specific.
		 *
		 * @return bool
		 */
		public static function delete_shipping_method_option( $name, $service_id, $service_instance = false ) {
			$option_name = self::get_shipping_method_option_name( $name, $service_id, $service_instance );

			if ( ! $option_name ) {
				wp_trigger_error( 'WC_Connect_Options::delete_shipping_method_option', esc_html( sprintf( 'Invalid WooCommerce Tax shipping method option name: %s', $name ) ), E_USER_WARNING );
				return false;
			}

			return delete_option( $option_name );
		}

		/**
		 * Deletes all options related to a shipping method
		 *
		 * @param int|string      $service_id       Shipping service identifier.
		 * @param int|string|bool $service_instance Shipping service instance identifier, or false when not instance-specific.
		 *
		 * @return void
		 */
		public static function delete_shipping_method_options( $service_id, $service_instance = false ) {
			$option_names = self::get_option_names( 'shipping_method' );

			foreach ( $option_names as $name ) {
				delete_option( self::get_shipping_method_option_name( $name, $service_id, $service_instance ) );
			}
		}

		/**
		 * Returns a single option stored within a grouped option, migrating any legacy value if present.
		 *
		 * @param string $group   The grouped option key.
		 * @param string $name    The option name within the group.
		 * @param mixed  $default Default value to return if the option is not set.
		 *
		 * @return mixed
		 */
		private static function get_grouped_option( $group, $name, $default ) {
			$options = get_option( self::$grouped_options[ $group ] );
			if ( is_array( $options ) && isset( $options[ $name ] ) ) {
				return $options[ $name ];
			}

			// Make the grouped options backwards-compatible and migrate the old options.
			$legacy_name   = "wc_connect_$name";
			$legacy_option = get_option( $legacy_name, false );
			if ( ! $legacy_option ) {
				return $default;
			}
			if ( self::update_grouped_option( $group, $name, $legacy_option ) ) {
				delete_option( $legacy_name );
			}

			return $legacy_option;
		}

		/**
		 * Updates a single option stored within a grouped option.
		 *
		 * @param string $group The grouped option key.
		 * @param string $name  The option name within the group.
		 * @param mixed  $value Option value.
		 *
		 * @return bool Was the grouped option successfully updated?
		 */
		private static function update_grouped_option( $group, $name, $value ) {
			$options = get_option( self::$grouped_options[ $group ] );
			if ( ! is_array( $options ) ) {
				$options = array();
			}
			$options[ $name ] = $value;
			return update_option( self::$grouped_options[ $group ], $options );
		}

		/**
		 * Deletes one or more options stored within a grouped option.
		 *
		 * @param string $group The grouped option key.
		 * @param array  $names The option names within the group to delete.
		 *
		 * @return bool Was the grouped option successfully updated?
		 */
		private static function delete_grouped_option( $group, $names ) {
			$options   = get_option( self::$grouped_options[ $group ], array() );
			$to_delete = array_intersect( $names, self::get_option_names( $group ), array_keys( $options ) );
			if ( $to_delete ) {
				foreach ( $to_delete as $name ) {
					unset( $options[ $name ] );
				}
				return update_option( self::$grouped_options[ $group ], $options );
			}
			return true;
		}

		/**
		 * Based on the service id and optional instance, generates the option name
		 *
		 * @param string          $name             Shipping method option name.
		 * @param int|string      $service_id       Shipping service identifier.
		 * @param int|string|bool $service_instance Shipping service instance identifier, or false when not instance-specific.
		 *
		 * @return string|bool
		 */
		private static function get_shipping_method_option_name( $name, $service_id, $service_instance = false ) {
			if ( ! in_array( $name, self::get_option_names( 'shipping_method' ) ) ) {
				return false;
			}

			if ( ! $service_instance ) {
				return 'woocommerce_' . $service_id . '_' . $name;
			}

			return 'woocommerce_' . $service_id . '_' . $service_instance . '_' . $name;
		}

		/**
		 * Is the option name valid?
		 *
		 * @param string $name  The name of the option.
		 * @param string $group The name of the group that the option is in. Defaults to compact.
		 *
		 * @return bool Is the option name valid?
		 */
		private static function is_valid( $name, $group = 'non_compact' ) {
			$group_keys = array_keys( self::$grouped_options );

			if ( is_array( $name ) ) {
				$compact_names = array();
				foreach ( $group_keys as $_group ) {
					$compact_names = array_merge( $compact_names, self::get_option_names( $_group ) );
				}
				$result = array_diff( $name, self::get_option_names( 'non_compact' ), $compact_names );
				return empty( $result );
			}

			if ( is_null( $group ) || 'non_compact' === $group ) {
				if ( in_array( $name, self::get_option_names( $group ) ) ) {
					return true;
				}
			}

			foreach ( array_keys( self::$grouped_options ) as $_group ) {
				if ( is_null( $group ) || $group === $_group ) {
					if ( in_array( $name, self::get_option_names( $_group ) ) ) {
						return true;
					}
				}
			}
			return false;
		}

		/**
		 * Deletes all options of all shipping methods
		 */
		private static function delete_all_shipping_methods_options() {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Needs the raw method_id/instance_id rows of every shipping zone method; WC_Shipping_Zones would instantiate each method object, which is exactly what must not happen while the plugin's options are being torn down. Runs once, on uninstall (WC_Connect_Loader::plugin_uninstall()), so there is nothing to cache.
			$methods = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_shipping_zone_methods " );

			foreach ( (array) $methods as $method ) {
				self::delete_shipping_method_options( $method->method_id, $method->instance_id );
			}
		}
	}
}//end if
