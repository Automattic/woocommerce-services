<?php
/**
 * Warns on the Tax settings screen about tax class names whose TaxJar code is likely wrong.
 *
 * Merchants link a tax class to a TaxJar product category by ending the class name with
 * the category's product tax code, for example "Digital Goods 31000". Two mistakes are
 * silent at checkout: TaxJar answers a code that isn't on its list with the general rate
 * and no error, and a code that isn't the last word of the name is not sent at all. This
 * notice names the classes with either mistake. It only warns: nothing blocks saving, and
 * unlisted codes are still sent, because TaxJar accepts some codes that aren't on its list.
 *
 * Codes are read with the same reader checkout and Recalculate use, so the notice agrees
 * with what is sent.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notice for tax class names with a likely wrong TaxJar product tax code.
 */
final class TaxClassCodeNotice {

	/**
	 * Codes TaxJar accepts though they aren't on its list: 99999 (exempt) and 11111. They get
	 * no notice at the end of a name, and the same notice as a listed code elsewhere in it.
	 * TaxJar also accepts 0, which is never read as a code from a class name.
	 */
	const ACCEPTED_UNLISTED = array( '99999', '11111' );

	/**
	 * TaxJar's list of product tax codes.
	 *
	 * @var ProductTaxCodeList
	 */
	private $list;

	/**
	 * Reads the code a tax class slug sends to TaxJar ('' when none), as checkout does.
	 *
	 * @var callable
	 */
	private $read_code;

	/**
	 * Constructor.
	 *
	 * @param ProductTaxCodeList $code_list TaxJar's list of product tax codes.
	 * @param callable           $read_code Reads the code a tax class slug sends: string slug in, string code (or '') out.
	 */
	public function __construct( ProductTaxCodeList $code_list, callable $read_code ) {
		$this->list      = $code_list;
		$this->read_code = $read_code;
	}

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Print the notice on the Tax settings screen, if a tax class name needs a look.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->is_tax_settings_screen() ) {
			return;
		}

		$warnings = $this->get_warnings();

		if ( array() === $warnings ) {
			return;
		}
		?>
		<div class="notice notice-warning wc-connect-tax-class-code-notice">
			<p>
				<strong><?php esc_html_e( 'Check the TaxJar product tax codes in your tax class names.', 'woocommerce-services' ); ?></strong>
				<?php esc_html_e( 'Automated taxes send TaxJar the code at the end of a tax class name, such as "Digital Goods 31000".', 'woocommerce-services' ); ?>
			</p>
			<ul style="list-style: disc; padding-left: 2em;">
				<?php foreach ( $warnings as $warning ) : ?>
					<li><?php echo esc_html( $warning ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * One warning per tax class whose code is not on TaxJar's list or not at the end of its name.
	 *
	 * TaxJar's list is read only when a class name holds something shaped like a code, so
	 * stores that don't use codes never fetch it.
	 *
	 * @return string[] Not escaped.
	 */
	public function get_warnings() {
		$classes    = $this->get_tax_classes();
		$candidates = array();
		foreach ( $classes as $class ) {
			$segments = explode( '-', $class['slug'] );
			$end_code = (string) call_user_func( $this->read_code, $class['slug'] );

			$other_codes = array();
			foreach ( array_slice( $segments, 0, -1 ) as $segment ) {
				$code = (string) call_user_func( $this->read_code, $segment );
				if ( '' !== $code ) {
					$other_codes[] = $code;
				}
			}

			if ( '' !== $end_code || array() !== $other_codes ) {
				$candidates[] = array( $class['name'], $end_code, $other_codes );
			}
		}

		if ( array() === $candidates ) {
			return array();
		}

		$listed = array_flip( $this->list->get_codes() );
		if ( array() === $listed ) {
			return array();
		}

		$warnings = array();
		foreach ( $candidates as list( $name, $end_code, $other_codes ) ) {
			if ( '' !== $end_code ) {
				if ( ! $this->is_accepted( $end_code, $listed ) ) {
					$warnings[] = sprintf(
						/* translators: 1: tax class name, 2: TaxJar product tax code, for example "31000". */
						__( '%1$s ends in %2$s, which isn\'t in TaxJar\'s list of product tax codes. TaxJar will probably tax these products at the general rate.', 'woocommerce-services' ),
						$name,
						$end_code
					);
				}
				continue;
			}

			foreach ( $other_codes as $code ) {
				if ( ! $this->is_accepted( $code, $listed ) ) {
					continue;
				}

				$new_name = $this->suggest_name( $name, $code );
				$existing = null === $new_name ? null : $this->find_class( $classes, $new_name );

				if ( null === $new_name ) {
					$warnings[] = sprintf(
						/* translators: 1: tax class name, 2: TaxJar product tax code, for example "31000". */
						__( '%1$s contains TaxJar code %2$s, but codes are only read from the end of the name. Add a tax class whose name ends in %2$s, move the products from %1$s to it, then remove %1$s.', 'woocommerce-services' ),
						$name,
						$code
					);
				} elseif ( null !== $existing ) {
					// WooCommerce refuses a new class whose name or slug is taken, so point at the class that holds it.
					$warnings[] = sprintf(
						/* translators: 1: tax class name, 2: TaxJar product tax code, for example "31000", 3: name of an existing tax class. */
						__( '%1$s contains TaxJar code %2$s, but codes are only read from the end of the name. Move the products from %1$s to the tax class %3$s, then remove %1$s.', 'woocommerce-services' ),
						$name,
						$code,
						$existing
					);
				} else {
					$warnings[] = sprintf(
						/* translators: 1: tax class name, 2: TaxJar product tax code, for example "31000", 3: suggested tax class name. */
						__( '%1$s contains TaxJar code %2$s, but codes are only read from the end of the name. Add a tax class named %3$s, move the products from %1$s to it, then remove %1$s.', 'woocommerce-services' ),
						$name,
						$code,
						$new_name
					);
				}//end if
				break;
			}//end foreach
		}//end foreach

		return $warnings;
	}

	/**
	 * Does TaxJar accept this code: is it on TaxJar's list, or one of the unlisted codes it accepts?
	 *
	 * @param string $code   Product tax code, in upper case.
	 * @param array  $listed TaxJar's list, codes as keys.
	 * @return bool
	 */
	private function is_accepted( $code, array $listed ) {
		return isset( $listed[ $code ] ) || in_array( $code, self::ACCEPTED_UNLISTED, true );
	}

	/**
	 * The existing class WooCommerce would not let a new class named $name be added next to:
	 * one with that name, or with the slug WooCommerce makes from it.
	 *
	 * @param array[] $classes The store's additional tax classes, each with 'name' and 'slug'.
	 * @param string  $name    Name of the class to add.
	 * @return string|null The existing class's name, or null when there is none.
	 */
	private function find_class( array $classes, $name ) {
		$slug = sanitize_title( $name );
		foreach ( $classes as $class ) {
			if ( $class['name'] === $name || $class['slug'] === $slug ) {
				return $class['name'];
			}
		}

		return null;
	}

	/**
	 * The class name with the code moved to its end: "31000 Digital Goods" becomes "Digital Goods 31000".
	 *
	 * @param string $name Tax class name.
	 * @param string $code Code found in its slug, in upper case.
	 * @return string|null Null when the name doesn't hold the code as it appears in the slug.
	 */
	private function suggest_name( $name, $code ) {
		$token = '(?<![A-Za-z0-9])' . preg_quote( $code, '/' ) . '(?![A-Za-z0-9])';

		// A code in brackets or quotes, such as "(31000)" or "'31000'", goes with them; otherwise the code and the separators before it.
		// Brackets may have spaces inside. A closing and an opening quote look the same, so '"Kids" 20010 "Boys"'
		// must not lose the quotes of the words around it: quotes go when they sit right next to the code, or,
		// with spaces inside, when no letter or digit touches them from outside, as in 'Kids " 20010 " & co'.
		$pairs   = array(
			array( '(', ')', '\s*' ),
			array( '[', ']', '\s*' ),
			array( '"', '"', '' ),
			array( "'", "'", '' ),
			array( "\u{201C}", "\u{201D}", '' ),
			array( "\u{2018}", "\u{2019}", '' ),
		);
		$wrapped = array();
		foreach ( $pairs as list( $open, $close, $space ) ) {
			$wrapped[] = preg_quote( $open, '/' ) . $space . $token . $space . preg_quote( $close, '/' );
			if ( '' === $space ) {
				$wrapped[] = '(?<![A-Za-z0-9])' . preg_quote( $open, '/' ) . '\s*' . $token . '\s*' . preg_quote( $close, '/' ) . '(?![A-Za-z0-9])';
			}
		}

		$rest = preg_replace( '/' . implode( '|', $wrapped ) . '/i', '', $name, 1, $count );
		if ( ! $count ) {
			$rest = preg_replace( '/[\s\-:,\/|]*' . $token . '/i', '', $name, 1, $count );
		}

		if ( ! $count || ! is_string( $rest ) ) {
			return null;
		}

		$rest = trim( (string) preg_replace( '/\s{2,}/', ' ', $rest ), " \t-:,/|" );

		return '' === $rest ? null : $rest . ' ' . $code;
	}

	/**
	 * The store's additional tax classes (Standard has no code).
	 *
	 * @return array[] Each with 'name' and 'slug'.
	 */
	private function get_tax_classes() {
		$classes = array();
		foreach ( WC_Tax::get_tax_rate_classes() as $class ) {
			if ( isset( $class->name, $class->slug ) && '' !== (string) $class->slug ) {
				$classes[] = array(
					'name' => (string) $class->name,
					'slug' => (string) $class->slug,
				);
			}
		}

		return $classes;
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
