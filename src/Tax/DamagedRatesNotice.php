<?php
/**
 * Warns store managers about tax rate rows that an earlier tax lookup may have damaged.
 *
 * Until 3.7.1 (WOOTAX-342), a lookup could reuse a merchant's rate that covers a whole
 * state for one town: it renamed the row after the town's taxes ("WAYNE DETROIT : City
 * Tax") and gave it the town's rate, often 0%, but left it covering the whole state. Such
 * a row still taxes every order from that state the rate table decides: every order the
 * tax service does not answer for, and every order once automated taxes are turned off.
 * That fix stopped new damage. It did not repair
 * rows already damaged, and the merchant's old rate cannot be read from them.
 *
 * So this only tells the merchant, on the Tax settings screen, and sends them to support.
 * It changes no rate. A row is flagged only when all of these hold: it has no ZIP code or
 * city, it is named the way a lookup names a US tax (county and city, " : ", the tax; or,
 * before 3.2.0, "US-CO-DENVER-DENVER Tax"), and it is at a priority a lookup writes (1 to
 * 4). Its rate does not matter: a lookup's own rows always have a ZIP code or city, and
 * the reused row took the town's rate, 0% only where the town has no such tax. The one
 * exception is a 0% row in the Zero rate class. A row named after the tax alone ("City
 * Tax"), as lookups named them before 3.3.0, is flagged only at 0%. A merchant's own row
 * fails the name test.
 *
 * The result is stored, and checked again when a rate row changes, when the rate table is
 * emptied, or after a day. The check reads the rate table only: it makes no tax lookups.
 *
 * Dismissing hides the notice for the rows it showed, each known by its ID, name, place,
 * class and priority, so a new row that takes a deleted row's ID is listed.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notice for tax rate rows that look damaged by an earlier tax lookup.
 */
final class DamagedRatesNotice {

	/**
	 * Option that holds the stored result and the dismissed rows, site-scoped.
	 */
	const OPTION_NAME = 'wc_connect_taxes_damaged_rates';

	/**
	 * Admin-post action that dismisses the notice for the rows it lists.
	 */
	const DISMISS_ACTION = 'wc_connect_dismiss_damaged_rates';

	/**
	 * The dismiss link's argument that names the rows the notice showed, see rows_key().
	 */
	const SHOWN_ARG = 'shown';

	/**
	 * How long a stored result is used before the rows are checked again, in seconds.
	 *
	 * Rate row changes check again at once. This catches changes made without WooCommerce's
	 * functions, such as an import straight into the database.
	 */
	const RECHECK_AFTER = DAY_IN_SECONDS;

	/**
	 * How many rows the notice lists.
	 */
	const LISTED_ROWS = 10;

	/**
	 * The priorities a lookup writes a US tax at: City 1, County 2, Special 3, State 4.
	 */
	const LOOKUP_PRIORITIES = array( 1, 2, 3, 4 );

	/**
	 * WooCommerce's Zero rate class. Lookups send it as exempt, so its rows stay at 0%.
	 */
	const ZERO_RATE_CLASS = 'zero-rate';

	/**
	 * Where support is contacted.
	 */
	const SUPPORT_URL = 'https://woocommerce.com/my-account/contact-support/';

	/**
	 * Whether automated taxes are on, which decides what the notice says the rows do.
	 *
	 * @var bool
	 */
	private $automated_taxes_on;

	/**
	 * Constructor.
	 *
	 * @param bool $automated_taxes_on Whether automated taxes are on.
	 */
	public function __construct( $automated_taxes_on = true ) {
		$this->automated_taxes_on = (bool) $automated_taxes_on;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );

		add_action( 'woocommerce_tax_rate_added', array( $this, 'forget' ) );
		add_action( 'woocommerce_tax_rate_updated', array( $this, 'forget' ) );
		add_action( 'woocommerce_tax_rate_deleted', array( $this, 'forget' ) );
		// The rate table on the Tax settings screen saves a ZIP code or city change with no
		// tax rate hook. This runs before WooCommerce's handler, which ends the request.
		add_action( 'wp_ajax_woocommerce_tax_rates_save_changes', array( $this, 'forget' ), 1 );
		// So does a REST API edit that changes only the ZIP codes or cities.
		add_action( 'woocommerce_rest_insert_tax', array( $this, 'forget' ) );
		// Deleting a tax class deletes its rates with no tax rate hook: in Tax options, and over
		// the REST API, which fires this for a deleted rate or class.
		add_action( 'woocommerce_update_options_tax', array( $this, 'forget' ) );
		add_action( 'woocommerce_rest_delete_tax', array( $this, 'forget' ) );
	}

	/**
	 * The rows that look damaged, oldest first, from the stored result when it is current.
	 *
	 * @return array[] Each with id, name, country, state, class and priority.
	 */
	public function get_damaged_rows() {
		$stored = $this->get_stored();

		if ( null !== $stored['rows'] && $stored['checked_at'] > time() - self::RECHECK_AFTER ) {
			return $stored['rows'];
		}

		$stored['rows']       = self::find_damaged_rows();
		$stored['checked_at'] = time();

		update_option( self::OPTION_NAME, $stored, false );

		return $stored['rows'];
	}

	/**
	 * Read the rate table for rows that look damaged. Not stored.
	 *
	 * @return array[] Each with id, name, country, state, class and priority.
	 */
	public static function find_damaged_rows() {
		global $wpdb;

		// WooCommerce has no API that finds rows without locations. Run only when the stored
		// result is out of date, see get_damaged_rows().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only; the result is stored in an option.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT rates.tax_rate_id, rates.tax_rate_name, rates.tax_rate_country, rates.tax_rate_state, rates.tax_rate_class, rates.tax_rate_priority, rates.tax_rate
				FROM {$wpdb->prefix}woocommerce_tax_rates AS rates
				WHERE rates.tax_rate_country IN ( 'US', '' )
				AND rates.tax_rate_priority BETWEEN %d AND %d
				AND ( rates.tax_rate_name LIKE %s OR rates.tax_rate_name LIKE %s OR rates.tax_rate_name LIKE %s OR rates.tax_rate_name LIKE %s OR rates.tax_rate_name LIKE %s )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS locations WHERE locations.tax_rate_id = rates.tax_rate_id )
				ORDER BY rates.tax_rate_id",
				min( self::LOOKUP_PRIORITIES ),
				max( self::LOOKUP_PRIORITIES ),
				'%' . $wpdb->esc_like( ' : ' ) . '%',
				'City %',
				'County %',
				'Special %',
				'US-%'
			),
			ARRAY_A
		);

		$rows = array();
		$tax  = self::tax_word_pattern();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$name = (string) $result['tax_rate_name'];
			$zero = 0.0 === (float) $result['tax_rate'];

			if ( ! self::is_lookup_name( $name, $tax ) && ! self::is_combined_lookup_name( $name ) && ! ( $zero && self::is_plain_lookup_name( $name, $tax ) ) ) {
				continue;
			}

			// 0% was the merchant's own rate in the Zero rate class, so only the name changed.
			if ( self::ZERO_RATE_CLASS === (string) $result['tax_rate_class'] && $zero ) {
				continue;
			}

			$rows[] = array(
				'id'       => (int) $result['tax_rate_id'],
				'name'     => $name,
				'country'  => (string) $result['tax_rate_country'],
				'state'    => (string) $result['tax_rate_state'],
				'class'    => (string) $result['tax_rate_class'],
				'priority' => (int) $result['tax_rate_priority'],
			);
		}

		return $rows;
	}

	/**
	 * Is this the name a lookup gives a US tax's row?
	 *
	 * "<COUNTY> <CITY> : <Tax> Tax", where Tax is City, County, Special or State Sales
	 * (never translated), and the last word "Tax" may be in the site's language. Before
	 * WOOTAX-274 County Tax had only the county before " : ", which this also matches. Rows
	 * named before 3.3.0 have no county or city: see is_plain_lookup_name().
	 *
	 * @param string $name Row name.
	 * @param string $tax  The last word's pattern, from tax_word_pattern().
	 * @return bool
	 */
	private static function is_lookup_name( $name, $tax ) {
		return 1 === preg_match( '/^\S.* : (City|County|Special|State Sales) ' . $tax . '$/u', $name );
	}

	/**
	 * Is this the name a lookup gave a local tax's row before 3.3.0, the tax alone?
	 *
	 * "City Tax", "County Tax" or "Special Tax". Lookups still name a row that way where
	 * TaxJar returns no county or city. "State Sales Tax" is not matched: merchants name
	 * their own state rate that way.
	 *
	 * @param string $name Row name.
	 * @param string $tax  The last word's pattern, from tax_word_pattern().
	 * @return bool
	 */
	private static function is_plain_lookup_name( $name, $tax ) {
		return 1 === preg_match( '/^(City|County|Special) ' . $tax . '$/u', $name );
	}

	/**
	 * Is this the name a lookup gave its one combined rate's row before 3.2.0?
	 *
	 * "US-CO-DENVER-DENVER Tax": country, state, county and city joined by "-", then " Tax",
	 * never translated. The name must have a county or city part. Lookups wrote the state
	 * alone ("US-MI Tax") only when TaxJar returned no county or city, so the row took no
	 * town's rate, and merchants name their own state rates that way ("US-NY Tax").
	 *
	 * @param string $name Row name.
	 * @return bool
	 */
	private static function is_combined_lookup_name( $name ) {
		return 1 === preg_match( '/^US-[A-Z]{2}-.+ Tax$/u', $name );
	}

	/**
	 * The last word of a lookup row's name, "Tax", in English or in the site's or the
	 * request's language, as a regular expression group.
	 *
	 * @return string
	 */
	private static function tax_word_pattern() {
		$words = array( 'Tax', __( 'Tax', 'woocommerce-services' ) );

		// Lookups name rows in the site's language, which an admin's request may not be in.
		if ( function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() ) ) {
			$words[] = __( 'Tax', 'woocommerce-services' );
			restore_previous_locale();
		}

		$words = array_map(
			function ( $word ) {
				return preg_quote( $word, '/' );
			},
			array_unique( $words )
		);

		return '(' . implode( '|', $words ) . ')';
	}

	/**
	 * Drop the stored result, so the rows are checked again when next needed.
	 *
	 * Dismissed rows stay dismissed. Writes only when there is a result to drop: lookups
	 * change rate rows on many orders.
	 */
	public function forget() {
		$stored = $this->get_stored();

		if ( null === $stored['rows'] ) {
			return;
		}

		$stored['rows'] = null;
		update_option( self::OPTION_NAME, $stored, false );
	}

	/**
	 * Drop the stored result and the dismissed rows, after the rate table was emptied.
	 *
	 * Turning automated taxes on empties the table with TRUNCATE, which fires no tax rate
	 * hook and starts the row IDs again from 1. Call it only when the TRUNCATE succeeded:
	 * when it failed the rows are still there, so call forget() and keep the dismissed rows.
	 */
	public function reset() {
		delete_option( self::OPTION_NAME );
	}

	/**
	 * Hide the notice for the rows it lists now. A row flagged later shows it again.
	 *
	 * @param string|null $shown The rows the notice showed, from rows_key(). When the rows
	 *                           changed since, nothing is dismissed: the notice then shows
	 *                           them as they are now. Null dismisses the rows there are now.
	 * @return bool Whether the rows were dismissed.
	 */
	public function dismiss( $shown = null ) {
		$rows = $this->get_damaged_rows();

		if ( null !== $shown && ! hash_equals( self::rows_key( $rows ), (string) $shown ) ) {
			return false;
		}

		$stored              = $this->get_stored(); // After the check, which can store a new result.
		$stored['dismissed'] = array_values( array_unique( array_merge( $stored['dismissed'], array_map( array( self::class, 'row_key' ), $rows ) ) ) );

		update_option( self::OPTION_NAME, $stored, false );

		return true;
	}

	/**
	 * What a dismissed row is known by: its ID, name, place, class and priority. A new row
	 * that takes a deleted row's ID differs in at least one of these, unless it is the same
	 * row again. The rate is left out: the notice does not show it.
	 *
	 * @param array $row A row from get_damaged_rows().
	 * @return string
	 */
	private static function row_key( array $row ) {
		return md5( (string) wp_json_encode( array( (int) $row['id'], $row['name'], $row['country'], $row['state'], $row['class'], (int) $row['priority'] ) ) );
	}

	/**
	 * One key for all the rows the notice lists or counts, for its dismiss link.
	 *
	 * @param array[] $rows Rows from get_damaged_rows().
	 * @return string
	 */
	private static function rows_key( array $rows ) {
		return md5( implode( ',', array_map( array( self::class, 'row_key' ), $rows ) ) );
	}

	/**
	 * Print the notice on the Tax settings screen, if a row that is not dismissed looks damaged.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_tax_settings_screen() ) {
			return;
		}

		$rows      = $this->get_damaged_rows();
		$dismissed = $this->get_stored()['dismissed'];
		$new_rows  = array_filter(
			$rows,
			function ( $row ) use ( $dismissed ) {
				return ! in_array( self::row_key( $row ), $dismissed, true );
			}
		);

		if ( array() === $new_rows ) {
			return;
		}

		// Rows not dismissed first, so a row flagged after a dismiss is always listed.
		$listed = array_slice( $new_rows + $rows, 0, self::LISTED_ROWS );
		$more   = count( $rows ) - count( $listed );

		// The link names every row, also those past the ones listed: the notice counts them.
		$dismiss_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'        => self::DISMISS_ACTION,
					self::SHOWN_ARG => self::rows_key( $rows ),
				),
				admin_url( 'admin-post.php' )
			),
			self::DISMISS_ACTION
		);
		?>
		<div class="notice notice-warning wc-connect-damaged-rates-notice" style="position: relative; padding-right: 48px;">
			<a href="<?php echo esc_url( $dismiss_url ); ?>" style="text-decoration: none;" class="notice-dismiss" title="<?php esc_attr_e( 'Dismiss this notice', 'woocommerce-services' ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'woocommerce-services' ); ?></span></a>
			<p>
				<strong><?php esc_html_e( 'Some of your tax rates may have been changed by an earlier tax lookup.', 'woocommerce-services' ); ?></strong>
				<?php esc_html_e( 'Each of these covers a whole state but carries the name of a local tax, so it may hold one town\'s or county\'s rate instead of yours:', 'woocommerce-services' ); ?>
			</p>
			<ul style="list-style: disc; padding-left: 2em;">
				<?php foreach ( $listed as $row ) : ?>
					<li><?php echo esc_html( $this->describe( $row ) ); ?></li>
				<?php endforeach; ?>
				<?php if ( $more > 0 ) : ?>
					<li>
						<?php
						/* translators: %d: number of tax rates not listed. */
						echo esc_html( sprintf( _n( 'And %d more.', 'And %d more.', $more, 'woocommerce-services' ), $more ) );
						?>
					</li>
				<?php endif; ?>
			</ul>
			<?php if ( $this->automated_taxes_on ) : ?>
				<p><?php esc_html_e( 'When the sales tax service does not answer, these rates can charge orders from the places they cover the wrong tax, or no tax.', 'woocommerce-services' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Automated taxes are off, so these rates can charge orders from the places they cover the wrong tax, or no tax.', 'woocommerce-services' ); ?></p>
			<?php endif; ?>
			<p>
				<?php esc_html_e( 'Contact WooCommerce support before you delete or change them.', 'woocommerce-services' ); ?>
				<?php esc_html_e( 'The rate you had before cannot be read from them, and support can help you put the right rate back.', 'woocommerce-services' ); ?>
				<a href="<?php echo esc_url( self::SUPPORT_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Contact WooCommerce support', 'woocommerce-services' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Dismiss the notice for the rows it showed, then return to the page the store manager came from.
	 */
	public function handle_dismiss() {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$shown = isset( $_GET[ self::SHOWN_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::SHOWN_ARG ] ) ) : '';

		if ( wp_verify_nonce( $nonce, self::DISMISS_ACTION ) && current_user_can( 'manage_woocommerce' ) ) {
			$this->dismiss( $shown );
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-settings&tab=tax' ) );
		exit;
	}

	/**
	 * One row, as the notice lists it: "Rate ID 718: WAYNE DETROIT : City Tax (MI, Standard rates)".
	 *
	 * @param array $row A row from get_damaged_rows().
	 * @return string Not escaped.
	 */
	private function describe( array $row ) {
		if ( '' !== $row['state'] ) {
			$place = $row['state'];
		} elseif ( '' !== $row['country'] ) {
			/* translators: %s: country code, for example "US". */
			$place = sprintf( __( 'every %s state', 'woocommerce-services' ), $row['country'] );
		} else {
			$place = __( 'every country', 'woocommerce-services' );
		}

		return sprintf(
			/* translators: 1: tax rate ID, 2: tax rate name, 3: state, 4: tax class, for example "Standard rates". */
			__( 'Rate ID %1$d: %2$s (%3$s, %4$s)', 'woocommerce-services' ),
			$row['id'],
			$row['name'],
			$place,
			$this->class_label( $row['class'] )
		);
	}

	/**
	 * The tax class's section name on the Tax settings screen, such as "Standard rates".
	 *
	 * @param string $slug Tax class slug; empty for Standard.
	 * @return string
	 */
	private function class_label( $slug ) {
		if ( '' === $slug ) {
			return __( 'Standard rates', 'woocommerce-services' );
		}

		$name = $slug;
		if ( method_exists( WC_Tax::class, 'get_tax_class_by' ) ) {
			$class = WC_Tax::get_tax_class_by( 'slug', $slug );
			if ( is_array( $class ) && ! empty( $class['name'] ) ) {
				$name = (string) $class['name'];
			}
		}

		/* translators: %s: tax class name, for example "Reduced rate". */
		return sprintf( __( '%s rates', 'woocommerce-services' ), $name );
	}

	/**
	 * The stored result and dismissed rows.
	 *
	 * @return array{rows: array[]|null, checked_at: int, dismissed: string[]} Rows null when there is no result; dismissed rows by row_key().
	 */
	private function get_stored() {
		$stored = get_option( self::OPTION_NAME, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'rows'       => isset( $stored['rows'] ) && is_array( $stored['rows'] ) ? $stored['rows'] : null,
			'checked_at' => isset( $stored['checked_at'] ) ? (int) $stored['checked_at'] : 0,
			'dismissed'  => isset( $stored['dismissed'] ) && is_array( $stored['dismissed'] ) ? array_values( array_filter( $stored['dismissed'], 'is_string' ) ) : array(),
		);
	}

	/**
	 * Is the current admin screen WooCommerce > Settings > Tax?
	 *
	 * @return bool
	 */
	private function is_tax_settings_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads which settings tab is shown.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return null !== $screen && 'woocommerce_page_wc-settings' === $screen->id && 'tax' === $tab;
	}
}
