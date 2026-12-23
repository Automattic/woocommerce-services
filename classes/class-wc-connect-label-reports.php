<?php

use Automattic\WooCommerce\Utilities\OrderUtil;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Connect_Label_Reports' ) ) {
	include_once WC()->plugin_path() . '/includes/admin/reports/class-wc-admin-report.php';

	/**
	 * Renders the shipping label admin report.
	 */
	class WC_Connect_Label_Reports extends WC_Admin_Report {
		const LABELS_TRANSIENT_KEY = 'wcs_label_reports';

		/**
		 * The service settings store.
		 *
		 * @var WC_Connect_Service_Settings_Store
		 */
		protected $settings_store;

		/**
		 * WC_Connect_Label_Reports constructor.
		 *
		 * @param WC_Connect_Service_Settings_Store $settings_store The service settings store.
		 */
		public function __construct( WC_Connect_Service_Settings_Store $settings_store ) {
			$this->settings_store = $settings_store;
		}

		/**
		 * Output the CSV export button for the report.
		 *
		 * @return void
		 */
		public function get_export_button() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the range only lands in the suggested CSV filename of the export link. WooCommerce core supplies this query arg on its own report screens, so there is no submission of ours to nonce.
			$current_range = ! empty( $_GET['range'] ) ? sanitize_text_field( wp_unslash( $_GET['range'] ) ) : '7day';
			?>
			<a
				href="#"
				download="report-shipping-labels-<?php echo esc_attr( $current_range ); ?>-<?php echo esc_html( date_i18n( 'Y-m-d', current_time( 'timestamp' ) ) ); ?>.csv"
				class="export_csv"
				data-export="table"
			>
				<?php esc_html_e( 'Export CSV', 'woocommerce-services' ); ?>
			</a>
			<?php
		}

		/**
		 * Compare two labels by creation date, descending.
		 *
		 * @param array $label_a The first label to compare.
		 * @param array $label_b The second label to compare.
		 * @return int The comparison result.
		 */
		private function compare_label_dates_desc( $label_a, $label_b ) {
			return $label_b['created'] - $label_a['created'];
		}

		/**
		 * Retrieve all labels across orders, sorted by creation date descending.
		 *
		 * @return array The list of labels.
		 */
		private function get_all_labels() {
			global $wpdb;

			$table_name = OrderUtil::get_table_for_order_meta();
			$id_column  = OrderUtil::custom_orders_table_usage_is_enabled() ? 'order_id' : 'post_id';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk read of one meta key across every order; core offers no API for that, and wc_get_orders() would hydrate every order object. The result is cached by the only caller, query_labels(), in the wcs_label_reports transient for 30 minutes.
			$db_results = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT %i, meta_value FROM %i WHERE meta_key = %s',
					$id_column,
					$table_name,
					'wc_connect_labels'
				)
			);

			$results = array();

			foreach ( $db_results as $meta ) {
				$labels = maybe_unserialize( $meta->meta_value );

				if ( ! is_array( $labels ) ) {
					$labels = $this->settings_store->try_deserialize_labels_json( $meta->meta_value );
				}

				if ( empty( $labels ) ) {
					continue;
				}

				foreach ( $labels as $label ) {
					$results[] = array_merge( $label, array( 'order_id' => $meta->{$id_column} ) );
				}
			}

			usort( $results, array( $this, 'compare_label_dates_desc' ) );
			return $results;
		}

		/**
		 * Query the labels that fall within the report's date range.
		 *
		 * @return array The filtered list of labels.
		 */
		private function query_labels() {
			$all_labels = get_transient( self::LABELS_TRANSIENT_KEY );
			if ( false === $all_labels ) {
				$all_labels = $this->get_all_labels();
				// Set transient with ttl of 30 minutes.
				set_transient( self::LABELS_TRANSIENT_KEY, $all_labels, 1800 );
			}

			/**
			 * Translate timestamps to JS timestamps.
			 *
			 * The start_date is set to the beginning of the day (midnight) of the start_date property, converted to milliseconds.
			 * The end_date is set to the end of the day (one millisecond before midnight) of the end_date property, converted to milliseconds.
			 * This ensures that the date range includes the entire days specified by start_date and end_date.
			 */
			$start_date = strtotime( 'midnight', $this->start_date ) * 1000;
			$end_date   = strtotime( 'tomorrow', $this->end_date ) * 1000 - 1;

			$results = array();
			foreach ( $all_labels as $label ) {
				$created = $label['created'];
				if ( $created > $end_date ) {
					continue;
				}

				// Labels are sorted in descending order, so if we reached the end, break the loop.
				if ( $created < $start_date ) {
					break;
				}

				// Ignore the error labels.
				if ( isset( $label['error'] ) ||
					! isset( $label['rate'] ) ) {
					// Labels where purchase hasn't completed for any reason.
					continue;
				}

				// Ignore labels with complete refunds.
				if ( isset( $label['refund'] ) ) {
					$refund = (array) $label['refund'];
					if ( isset( $refund['status'] ) && 'completed' === $refund['status'] ) {
						continue;
					}
				}

				$results[] = $label;
			}//end foreach

			return $results;
		}

		/**
		 * Output the labels report.
		 *
		 * @return void
		 */
		public function output_report() {
			$ranges = array(
				'year'       => __( 'Year', 'woocommerce-services' ),
				'last_month' => __( 'Last month', 'woocommerce-services' ),
				'month'      => __( 'This month', 'woocommerce-services' ),
				'7day'       => __( 'Last 7 days', 'woocommerce-services' ),
			);

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only date-range selection for the report; the value is allow-listed below and WC_Admin_Report::check_current_range_nonce() on the next lines verifies core's nonce for the one range ('custom') that carries user input.
			$current_range = ! empty( $_GET['range'] ) ? sanitize_text_field( wp_unslash( $_GET['range'] ) ) : '7day';

			if ( ! in_array( $current_range, array( 'custom', 'year', 'last_month', 'month', '7day' ) ) ) {
				$current_range = '7day';
			}

			$this->check_current_range_nonce( $current_range );
			$this->calculate_current_range( $current_range );

			$hide_sidebar = true;

			include WC()->plugin_path() . '/includes/admin/views/html-report-by-date.php';
		}

		/**
		 * Build an edit-order link for the given order.
		 *
		 * @param int $post_id The order ID.
		 * @return string|null The HTML link, or null if the order is invalid.
		 */
		private function get_edit_order_link( $post_id ) {
			$order = wc_get_order( $post_id );
			if ( ! is_a( $order, 'WC_Order' ) ) {
				return null;
			}
			return '<a href="' . $order->get_edit_order_url() . '">' . $order->get_order_number() . '</a>';
		}

		/**
		 * Determine the refund status text for a label.
		 *
		 * @param array $label The label data.
		 * @return string The refund status text.
		 */
		private function get_label_refund_status( $label ) {
			if ( ! isset( $label['refund'] ) ) {
				return '';
			}

			$refund = (array) $label['refund'];

			if ( isset( $refund['status'] ) &&
				( 'rejected' === $refund['status'] || 'complete' === $refund['status'] ) ) {
				return '';
			}

			return __( 'Requested', 'woocommerce-services' );
		}

		/**
		 * Get the main chart.
		 */
		public function get_main_chart() {
			$labels = $this->query_labels();

			?>
			<table class="widefat">
				<thead>
					<tr>
						<th>
							<?php esc_html_e( 'Time', 'woocommerce-services' ); ?>
						</th>
						<th>
							<?php esc_html_e( 'Order', 'woocommerce-services' ); ?>
						</th>
						<th>
							<?php esc_html_e( 'Price', 'woocommerce-services' ); ?>
						</th>
						<th>
							<?php esc_html_e( 'Service', 'woocommerce-services' ); ?>
						</th>
						<th>
							<?php esc_html_e( 'Refund', 'woocommerce-services' ); ?>
						</th>
					</tr>
				</thead>
				<?php if ( ! empty( $labels ) ) : ?>
					<tbody>
						<?php foreach ( $labels as $label ) : ?>
							<tr>
								<th scope="row">
									<?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', intval( $label['created'] / 1000 ) ) ) ); ?>
								</th>
								<td>
									<?php
									echo wp_kses(
										$this->get_edit_order_link( $label['order_id'] ),
										array(
											'a' => array(
												'href' => array(),
											),
										)
									);
									?>
								</td>
								<td>
									<?php echo wp_kses_post( wc_price( $label['rate'] ) ); ?>
								</td>
								<td>
									<?php echo esc_html( $label['service_name'] ); ?>
								</td>
								<td>
									<?php echo esc_html( $this->get_label_refund_status( $label ) ); ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<?php
							$total = array_sum( wp_list_pluck( $labels, 'rate' ) );
						?>
						<tr>
							<th scope="row">
								<?php esc_html_e( 'Total', 'woocommerce-services' ); ?>
							</th>
							<th>
								<?php echo count( $labels ); ?>
							</th>
							<th>
								<?php echo wp_kses_post( wc_price( $total ) ); ?>
							</th>
							<th></th>
							<th></th>
						</tr>
				<?php else : ?>
					<tbody>
						<tr>
							<td><?php esc_html_e( 'No labels found for this period', 'woocommerce-services' ); ?></td>
						</tr>
					</tbody>
				<?php endif; ?>
			</table>
			<?php
		}
	}
}//end if
