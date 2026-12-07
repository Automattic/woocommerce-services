<?php
/**
 * Which tax area a typed address belongs to, remembered from TaxJar's answers (WOOTAX-314).
 *
 * @package Automattic\WCServices\Tax
 */

namespace Automattic\WCServices\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers, for each address a customer typed, the tax area TaxJar answered it with and
 * the set of saved rates (the variant) it was matched to.
 *
 * With rates saved per tax area (see `WC_Connect_TaxJar_Integration::is_saving_rates_by_tax_area()`),
 * the rate table no longer holds the typed postcode and city. When the table decides the
 * tax (TaxJar does not answer, a REST or POS order, price display), the typed address is
 * turned into its tax area here, and the area's rows are used.
 *
 * Entries are transients with their own prefix, kept for a year. A miss is safe: the
 * address gets the rows it would get without this, which for an address never looked up
 * is no automated rate. On a site with a persistent object cache an entry can be evicted
 * at any time, with the same result until the address is looked up again.
 *
 * The key is salted with a version that changes when the store's address or nexus does
 * (see sync_origin()). In states taxed at the store's location TaxJar answers with the
 * store's tax area, so a store move has to forget every entry, which a new salt does
 * without deleting anything: the old entries expire.
 *
 * @internal Not part of the plugin's public API.
 */
class TaxAreaLookup {

	/**
	 * Prefix of the transients, so they never mix with the TaxJar response cache (`tj_tax_`).
	 */
	public const TRANSIENT_PREFIX = 'wc_connect_tax_area_';

	/**
	 * Option holding the version the keys are salted with. Not autoloaded.
	 */
	public const VERSION_OPTION = 'wc_connect_tax_area_lookup_version';

	/**
	 * How long an entry is kept, in seconds.
	 *
	 * @return int
	 */
	public static function expiry(): int {
		return YEAR_IN_SECONDS;
	}

	/**
	 * The tax area and variant remembered for a typed address.
	 *
	 * @param Address $address The address as typed (country, state, postcode, city).
	 * @return array{area: string, label: string}|null Null when nothing valid is remembered.
	 */
	public function get( Address $address ): ?array {
		$key = $this->transient_name( $address );
		if ( null === $key ) {
			return null;
		}

		$entry = get_transient( $key );

		if ( ! is_array( $entry ) || ! isset( $entry['area'], $entry['label'] ) || ! is_string( $entry['area'] ) || ! is_string( $entry['label'] ) || '' === $entry['area'] || '' === $entry['label'] ) {
			return null;
		}

		return array(
			'area'  => $entry['area'],
			'label' => $entry['label'],
		);
	}

	/**
	 * Remember the tax area and variant of a typed address.
	 *
	 * @param Address $address The address as typed.
	 * @param string  $area    The tax area, as in the rows' names (`MONTEZUMA DOLORES`).
	 * @param string  $label   The variant's label in the rows' City location (`MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + SPECIAL TAX)`).
	 */
	public function set( Address $address, string $area, string $label ): void {
		$key = $this->transient_name( $address );
		if ( null === $key || '' === $area || '' === $label ) {
			return;
		}

		set_transient(
			$key,
			array(
				'area'  => $area,
				'label' => $label,
			),
			self::expiry()
		);
	}

	/**
	 * Record the store address and nexus a lookup was made from.
	 *
	 * When they differ from the last ones recorded, the version changes and every entry
	 * written before is no longer read.
	 *
	 * @param string $origin What identifies the origin of a lookup: the store address and nexus sent.
	 */
	public function sync_origin( string $origin ): void {
		$version = md5( $origin );

		if ( get_option( self::VERSION_OPTION, '' ) !== $version ) {
			update_option( self::VERSION_OPTION, $version, false );
		}
	}

	/**
	 * The transient an address is remembered in.
	 *
	 * The address is keyed as the rate table stores it (postcode without its hyphen and
	 * with its +4 digits, city upper-cased and trimmed), so every spelling that today
	 * shares a set of rows shares one entry.
	 *
	 * @param Address $address The address as typed.
	 * @return string|null Null for an address with no country, or no postcode and no city.
	 */
	private function transient_name( Address $address ): ?string {
		$args = $address->to_find_rates_args();

		if ( '' === $args['country'] || ( '' === $args['postcode'] && '' === $args['city'] ) ) {
			return null;
		}

		$version = (string) get_option( self::VERSION_OPTION, '' );

		return self::TRANSIENT_PREFIX . md5( $version . '|' . implode( '|', array( $args['country'], $args['state'], $args['postcode'], $args['city'] ) ) );
	}
}
