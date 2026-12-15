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
 * without deleting anything: the old entries expire. Emptying the rate table forgets
 * them the same way (see forget_all()).
 *
 * A lookup also holds a lock for its tax area while it picks the area's set and saves its
 * rows (see lock()), so two lookups in one area at the same moment do not both read the
 * area as having no set yet.
 *
 * The merge tool matches addresses here too, marking each match with its run (see
 * TaxAreaRates::merge()): a match the merge wrote is not a lookup's answer.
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
	 * Option holding a second salt, changed when every entry is forgotten (see forget_all()). Not autoloaded.
	 */
	public const GENERATION_OPTION = 'wc_connect_tax_area_lookup_generation';

	/**
	 * How long lock() waits for another lookup's lock, in seconds.
	 *
	 * @var int
	 */
	private $lock_timeout;

	/**
	 * The lock this object holds, see lock().
	 *
	 * @var string|null
	 */
	private $held_lock = null;

	/**
	 * The locks a wait ran out for in this request, by name: lock() does not wait for them again.
	 *
	 * @var array<string, true>
	 */
	private $timed_out_locks = array();

	/**
	 * The version sync_origin() recorded in this request, see transient_name().
	 *
	 * @var string|null
	 */
	private $synced_version = null;

	/**
	 * Constructor.
	 *
	 * @param int $lock_timeout How long lock() waits for another lookup's lock, in seconds.
	 */
	public function __construct( int $lock_timeout = 5 ) {
		$this->lock_timeout = max( 0, $lock_timeout );
	}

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
		$entry = $this->read( $address );

		return null === $entry ? null : array(
			'area'  => $entry['area'],
			'label' => $entry['label'],
		);
	}

	/**
	 * The merge run that matched a typed address, when the merge tool wrote its match and
	 * no lookup has answered the address since.
	 *
	 * @param Address $address The address as typed.
	 * @return string|null The run, see TaxAreaRates::merge(). Null for a lookup's match, or no match.
	 */
	public function get_merge_run( Address $address ): ?string {
		$entry = $this->read( $address );

		return null !== $entry && isset( $entry['merge'] ) && is_string( $entry['merge'] ) && '' !== $entry['merge'] ? $entry['merge'] : null;
	}

	/**
	 * Remember the tax area and variant of a typed address.
	 *
	 * @param Address     $address   The address as typed.
	 * @param string      $area      The tax area, as in the rows' names (`MONTEZUMA DOLORES`).
	 * @param string      $label     The variant's label in the rows' City location (`MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + SPECIAL TAX)`).
	 * @param string|null $merge_run The merge run that matched the address, see TaxAreaRates::merge(). Null for a lookup.
	 */
	public function set( Address $address, string $area, string $label, ?string $merge_run = null ): void {
		$key = $this->transient_name( $address );
		if ( null === $key || '' === $area || '' === $label ) {
			return;
		}

		$entry = array(
			'area'  => $area,
			'label' => $label,
		);
		if ( null !== $merge_run && '' !== $merge_run ) {
			$entry['merge'] = $merge_run;
		}

		set_transient( $key, $entry, self::expiry() );
	}

	/**
	 * The entry remembered for a typed address.
	 *
	 * @param Address $address The address as typed.
	 * @return array|null Null when nothing valid is remembered.
	 */
	private function read( Address $address ): ?array {
		$key = $this->transient_name( $address );
		if ( null === $key ) {
			return null;
		}

		$entry = get_transient( $key );

		if ( ! is_array( $entry ) || ! isset( $entry['area'], $entry['label'] ) || ! is_string( $entry['area'] ) || ! is_string( $entry['label'] ) || '' === $entry['area'] || '' === $entry['label'] ) {
			return null;
		}

		return $entry;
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

		// Kept here, not read back from the option: when another request has just written
		// the same value, update_option() changes nothing and this request's cache keeps
		// the old one, so its matches would go under a key no later request reads.
		$this->synced_version = $version;
	}

	/**
	 * Forget every entry, as when the rate table is emptied: a set saved again under the
	 * same label can hold other taxes.
	 *
	 * Nothing is deleted: a new salt makes the old entries unread, and they expire.
	 */
	public function forget_all(): void {
		update_option( self::GENERATION_OPTION, wp_generate_password( 12, false ), false );
	}

	/**
	 * Take the lock for a tax area, so no other lookup picks the area's set and saves its
	 * rows until unlock().
	 *
	 * Waits up to the lock timeout for another lookup that holds it, once per request and
	 * lock: after a wait ran out, a later lookup in the request only tries it. A MySQL
	 * named lock: it is released when the database connection closes, also when a request
	 * ends before unlock(). Holds one lock at a time: taking another releases the one held.
	 * A database that refuses named locks logs no error for it.
	 *
	 * @param string $country Country code.
	 * @param string $state   State code, as stored.
	 * @param string $area    Tax area, as in the rows' names.
	 * @return bool Whether the lock was taken. False when another lookup held it for the
	 *              whole timeout, or the database does not support named locks.
	 */
	public function lock( string $country, string $state, string $area ): bool {
		global $wpdb;

		$this->unlock();

		$name    = self::lock_name( $country, $state, $area );
		$timeout = isset( $this->timed_out_locks[ $name ] ) ? 0 : $this->lock_timeout;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $timeout ) );
		$wpdb->suppress_errors( $suppress );

		if ( '1' !== (string) $taken ) {
			$this->timed_out_locks[ $name ] = true;

			return false;
		}

		$this->held_lock = $name;

		return true;
	}

	/**
	 * Release the lock lock() took, if any.
	 */
	public function unlock(): void {
		global $wpdb;

		if ( null === $this->held_lock ) {
			return;
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->held_lock ) );
		$wpdb->suppress_errors( $suppress );

		$this->held_lock = null;
	}

	/**
	 * The name of a tax area's lock, see lock().
	 *
	 * Named locks are shared by every database on the server, so the name carries the
	 * site's database and table prefix. At most 64 characters, as MySQL allows.
	 *
	 * @param string $country Country code.
	 * @param string $state   State code, as stored.
	 * @param string $area    Tax area, as in the rows' names.
	 * @return string
	 */
	public static function lock_name( string $country, string $state, string $area ): string {
		global $wpdb;

		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'wc_connect_tax_area_' . md5( implode( '|', array( $database, $wpdb->prefix, $country, $state, TaxAreaRates::location( $area ) ) ) );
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

		$version = ( $this->synced_version ?? (string) get_option( self::VERSION_OPTION, '' ) ) . (string) get_option( self::GENERATION_OPTION, '' );

		return self::TRANSIENT_PREFIX . md5( $version . '|' . implode( '|', array( $args['country'], $args['state'], $args['postcode'], $args['city'] ) ) );
	}
}
