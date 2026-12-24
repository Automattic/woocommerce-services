<?php
/**
 * Saved tax rates by tax area (WOOTAX-314): the sets of rates in a tax area, and the tool
 * that merges the rows saved per typed address into them.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * The sets of rates saved for a tax area, and merging the rows saved per typed address.
 *
 * With rates saved by tax area, a lookup saves its rates in rows limited to the tax area
 * TaxJar answered with: no postcode, and the area as the City location ("MONTEZUMA
 * DOLORES"). One tax area can have more than one set of taxes: in Dolores, CO, an address
 * in town pays the town's tax (7.3% in all) and one outside town does not (3.3%), both in
 * ZIP 81323 and both answered as MONTEZUMA / DOLORES. Each set of taxes gets its own set
 * of rows, a variant, labelled in the City location: "MONTEZUMA DOLORES" for the first,
 * and for each other one an alternate label that lists the taxes it was saved with, by
 * the names of its rows, always in the same order: "MONTEZUMA DOLORES (ALTERNATE: STATE
 * SALES TAX + SPECIAL TAX)". A label never changes after it is saved.
 *
 * A variant is told apart by WHICH of the City and Special taxes apply (answered above
 * 0%), never by their rates, so a rate change updates a variant's rows in place. The
 * State and County taxes apply to the whole tax area (a county and a city), so they do
 * not tell its variants apart: a county that starts a sales tax adds a row to each
 * variant, and adds no variant. The rows themselves say which taxes a variant has, so
 * nothing else is stored for it.
 *
 * @internal
 */
final class TaxAreaRates {

	/**
	 * Option holding the merge run that has not finished yet, see merge(). Not autoloaded.
	 */
	public const MERGE_RUN_OPTION = 'wc_connect_tax_area_merge_run';

	/**
	 * How long a merge waits, in seconds, for another merge to finish, see merge(). 0: it
	 * does not wait, and changes nothing.
	 */
	private const MERGE_LOCK_WAIT = 0;

	/**
	 * The US taxes a variant is told apart by, in the order their rows are saved.
	 */
	public const TAXES = array( 'city_tax_rate', 'county_tax_rate', 'special_tax_rate', 'state_sales_tax_rate' );

	/**
	 * The taxes that apply to every address in a tax area, so they do not tell its variants apart.
	 */
	private const AREA_TAXES = array( 'county_tax_rate', 'state_sales_tax_rate' );

	/**
	 * The order of the taxes in an alternate label: the widest first, as a return lists them.
	 */
	private const LABEL_ORDER = array( 'state_sales_tax_rate', 'county_tax_rate', 'city_tax_rate', 'special_tax_rate' );

	/**
	 * Name of a lookup's row for a tax in a tax area: fn( string $taxjar_key, string $area ): string.
	 *
	 * @var callable
	 */
	private $rate_name;

	/**
	 * Name of the 0% row a lookup adds beside a state-wide rate in a tax area: fn( string $area ): string.
	 *
	 * @var callable
	 */
	private $nullified_name;

	/**
	 * Where typed addresses are matched to their tax area.
	 *
	 * @var TaxAreaLookup
	 */
	private $lookup;

	/**
	 * Writes a CSV backup of the rate table: fn(): bool.
	 *
	 * @var callable
	 */
	private $backup;

	/**
	 * The store address and nexus lookups are made from now: fn(): ?string.
	 *
	 * @var callable
	 */
	private $origin;

	/**
	 * Keeps a merchant's state-wide rates off a merged set:
	 * fn( string $state, string $area, string $label, string $tax_class, int[] $priorities, bool $dry_run ): int[].
	 *
	 * @var callable|null
	 */
	private $nullify;

	/**
	 * The word that marks an alternate label: fn(): string.
	 *
	 * @var callable|null
	 */
	private $alternate;

	/**
	 * Starts, commits or rolls back a transaction: fn( string $type ): void, $type one of
	 * start, commit and rollback. See atomically().
	 *
	 * @var callable
	 */
	private $transaction;

	/**
	 * Constructor.
	 *
	 * @param callable      $rate_name      fn( string $taxjar_key, string $area ): string, the name a lookup gives a tax's row.
	 * @param callable      $nullified_name fn( string $area ): string, the name of a 0% row beside a state-wide rate.
	 * @param TaxAreaLookup $lookup         Where typed addresses are matched to their tax area.
	 * @param callable      $backup         fn(): bool, writes a CSV backup of the rate table.
	 * @param callable      $origin         fn(): ?string, the store address and nexus lookups are made from now.
	 * @param callable|null $nullify        fn( string $state, string $area, string $label, string $tax_class, int[] $priorities, bool $dry_run ): int[],
	 *                                      adds (or, in a dry run, finds) a 0% row in a merged set at each priority where a
	 *                                      state-wide rate would add to the set's taxes, and gives those priorities.
	 * @param callable|null $alternate      fn(): string, the word that marks an alternate label, in the language of the
	 *                                      rows' names. Default "Alternate".
	 */
	public function __construct( callable $rate_name, callable $nullified_name, TaxAreaLookup $lookup, callable $backup, callable $origin, ?callable $nullify = null, ?callable $alternate = null ) {
		$this->rate_name      = $rate_name;
		$this->nullified_name = $nullified_name;
		$this->lookup         = $lookup;
		$this->backup         = $backup;
		$this->origin         = $origin;
		$this->nullify        = $nullify;
		$this->alternate      = $alternate;
		$this->transaction    = static function ( string $type ) {
			wc_transaction_query( $type );
		};
	}

	/**
	 * Whether a City location label is one of a tax area's variants.
	 *
	 * The first variant's label is the area. Every other one is the area followed by a part
	 * in parentheses, see alternate_label(). Only the shape is read, so a label keeps
	 * working when the site's language changes.
	 *
	 * @param string $area  Tax area, as in the rows' names.
	 * @param string $label City location, as stored (upper-cased).
	 * @return bool
	 */
	public static function is_label( string $area, string $label ): bool {
		$area = self::location( $area );
		if ( '' === $area ) {
			return false;
		}

		if ( $label === $area ) {
			return true;
		}

		$prefix = $area . ' (';

		return strlen( $label ) > strlen( $prefix ) + 1 && 0 === strpos( $label, $prefix ) && ')' === substr( $label, -1 );
	}

	/**
	 * The label of a tax area's alternate variant: "MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + SPECIAL TAX)".
	 *
	 * It lists the taxes by the names of their rows, in the order of LABEL_ORDER whatever
	 * order TaxJar answers them in. A label is given once, when the variant's first rows
	 * are saved, and is not changed after: a merchant files by it.
	 *
	 * @param string   $area   Tax area, as in the rows' names.
	 * @param string[] $taxes  The variant's taxes, see TAXES.
	 * @param int      $number 1, or a higher number when another variant already has the label.
	 * @return string The label as stored.
	 */
	public function alternate_label( string $area, array $taxes, int $number = 1 ): string {
		$names = array();
		foreach ( self::LABEL_ORDER as $tax ) {
			if ( in_array( $tax, $taxes, true ) ) {
				// With no area, a row's name is the tax's own: "State Sales Tax".
				$names[] = (string) call_user_func( $this->rate_name, $tax, '' );
			}
		}

		$word = null === $this->alternate ? 'Alternate' : (string) call_user_func( $this->alternate );
		if ( $number > 1 ) {
			$word .= ' ' . $number;
		}

		return self::location( sprintf( '%1$s (%2$s: %3$s)', $area, $word, implode( ' + ', $names ) ) );
	}

	/**
	 * A label as WooCommerce stores it in a City location.
	 *
	 * @param string $label Label.
	 * @return string
	 */
	public static function location( string $label ): string {
		return Address::from_options(
			array(
				'to_country' => 'US',
				'to_city'    => $label,
			)
		)->to_rate_table_locations()['city'];
	}

	/**
	 * Which variant of a tax area an answer's set of taxes goes to.
	 *
	 * Variants are compared by their City and Special taxes only, see local_taxes().
	 *
	 * - An address matched to a variant before stays on it when this answer has no City or
	 *   Special tax the variant lacks, as when a product in the cart is exempt from one of
	 *   them, or when the county starts a sales tax. A tax answered at 0% saves nothing
	 *   (WOOTAX-416), so the variant's rows stay as they are; a new tax gets a new row.
	 * - Otherwise the variant with the same City and Special taxes.
	 * - Otherwise a new variant: the area itself when it has none yet, else an alternate
	 *   label, see alternate_label().
	 *
	 * An answer with no tax above 0% goes to the variant the address was on, or the first.
	 *
	 * @param array<string, string[]> $variants  The area's variants, label => taxes, see variants().
	 * @param string                  $area      Tax area, as in the rows' names.
	 * @param string[]                $taxes     The taxes the answer has above 0%, see TAXES.
	 * @param string|null             $current   The label the address was matched to, if any.
	 * @return string The variant's label.
	 */
	public function choose( array $variants, string $area, array $taxes, ?string $current = null ): string {
		$taxes = self::normalize_taxes( $taxes );
		$local = self::local_taxes( $taxes );

		if ( null !== $current && isset( $variants[ $current ] ) && array() === array_diff( $local, self::local_taxes( $variants[ $current ] ) ) ) {
			return $current;
		}

		if ( array() === $taxes ) {
			return $current ?? self::location( $area );
		}

		foreach ( $variants as $label => $variant_taxes ) {
			if ( self::local_taxes( $variant_taxes ) === $local ) {
				return (string) $label;
			}
		}

		if ( ! isset( $variants[ self::location( $area ) ] ) ) {
			return self::location( $area );
		}

		$number = 1;
		do {
			$label = $this->alternate_label( $area, $taxes, $number++ );
		} while ( isset( $variants[ $label ] ) );

		return $label;
	}

	/**
	 * The variants of a tax area saved in a state, with the taxes each one has.
	 *
	 * Read from the rows: a lookup's rows limited to only one of the area's labels, with no
	 * postcode, named after one of the taxes, above 0%. A row a merchant renamed or limited
	 * to other places is not one of them.
	 *
	 * @param string $country Country code.
	 * @param string $state   State code, as stored.
	 * @param string $area    Tax area, as in the rows' names.
	 * @return array<string, string[]> Label => taxes, the area itself first, then in the order they were saved.
	 */
	public function variants( string $country, string $state, string $area ): array {
		global $wpdb;

		$location = self::location( $area );
		if ( '' === $location ) {
			return array();
		}

		// WooCommerce has no API that finds rows by location. Not cached: the rows change
		// within the request that asks.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT rates.tax_rate_id, rates.tax_rate_name, rates.tax_rate, locations.location_code
				FROM {$wpdb->prefix}woocommerce_tax_rates AS rates
				INNER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations ON locations.tax_rate_id = rates.tax_rate_id AND locations.location_type = 'city'
				WHERE rates.tax_rate_country = %s AND rates.tax_rate_state = %s
				AND ( locations.location_code = %s OR locations.location_code LIKE %s )
				AND 1 = ( SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS cities WHERE cities.tax_rate_id = rates.tax_rate_id AND cities.location_type = 'city' )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS postcodes WHERE postcodes.tax_rate_id = rates.tax_rate_id AND postcodes.location_type = 'postcode' )
				ORDER BY rates.tax_rate_id",
				$country,
				$state,
				$location,
				$wpdb->esc_like( $location . ' ' ) . '%'
			),
			ARRAY_A
		);

		$names = $this->tax_names( $area );

		// The area itself first, then the alternates by their oldest row.
		$variants = array( $location => null );
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$label = (string) $result['location_code'];
			if ( ! self::is_label( $area, $label ) ) {
				continue;
			}

			if ( ! isset( $variants[ $label ] ) ) {
				$variants[ $label ] = array();
			}

			// A row at 0% charges no tax: a lookup saves none (WOOTAX-416).
			$tax = array_search( (string) $result['tax_rate_name'], $names, true );
			if ( false !== $tax && 0.0 < (float) $result['tax_rate'] ) {
				$variants[ $label ][] = $tax;
			}
		}

		return array_map(
			static function ( array $taxes ) {
				return self::normalize_taxes( $taxes );
			},
			array_filter( $variants, 'is_array' )
		);
	}

	/**
	 * The set a row belongs to, when it is a lookup's row saved by tax area.
	 *
	 * Such a row has a name a lookup gives (`MONTEZUMA : Special Tax`), no postcode, and
	 * one City location that is one of its area's labels. WooCommerce matches it for any
	 * customer who types that label as their city (MONTEZUMA is also a town), so the table
	 * uses it only for the addresses matched to the set (see
	 * WC_Connect_TaxJar_Integration::add_tax_area_rates()).
	 *
	 * @param string   $name      Row name.
	 * @param float    $rate      Row rate.
	 * @param string[] $postcodes The row's postcode locations.
	 * @param string[] $cities    The row's City locations, as stored.
	 * @return string|null The set's label, null when the row is not one.
	 */
	public function set_of_row( string $name, float $rate, array $postcodes, array $cities ): ?string {
		if ( array() !== $postcodes || 1 !== count( $cities ) ) {
			return null;
		}

		$parsed = $this->parse_name( $name, $rate );
		$label  = (string) reset( $cities );

		return null !== $parsed && self::is_label( $parsed['area'], $label ) ? $label : null;
	}

	/**
	 * Merge the rows saved per typed address into the sets of their tax area.
	 *
	 * Before rates were saved by tax area, each typed address (postcode with its +4 digits,
	 * city as typed) got its own rows, named after the tax area TaxJar answered with. This
	 * moves them to their tax area:
	 *
	 * - The rows of one typed address go to the variant with the same taxes, see choose().
	 * - Of the rows for one tax in one variant and tax class, the oldest is kept, so new
	 *   orders continue one of the lines Analytics already shows. It gets the area as its
	 *   City location, no postcode, and its tax's own priority. When a lookup already saved
	 *   a row for the area, the kept row takes its rate, the latest answer. The others are
	 *   deleted. Orders keep the tax lines (rate id, name, amounts) they were charged.
	 * - Each typed address is matched to its variant (see TaxAreaLookup), so the rate table
	 *   still taxes it when TaxJar does not answer. The addresses are matched before any
	 *   row is changed, so a run stopped part way leaves no address with its rows deleted
	 *   and no match. An address a lookup matched keeps that match.
	 * - A run stopped part way (a timeout, a killed request) is finished by the next run.
	 *   The run is recorded (MERGE_RUN_OPTION) with the row it keeps for each set before a
	 *   row changes, and its matches are marked with it. The next run puts each address
	 *   on the set the stopped run matched it to, not on a set chosen from the rows moved
	 *   so far, which can hold only some of the set's taxes yet, and does not read those
	 *   matches as a lookup's answer. It finishes a kept row stopped between its postcode
	 *   and its City, deletes a row stopped after its places were deleted (with none it
	 *   would apply to the whole state), and adds the 0% rows of every set (see below),
	 *   which adds none twice.
	 * - Rows saved before a 0% answer stopped changing a row (WOOTAX-416) get the old rule
	 *   once, as a lookup gives them (see WC_Connect_TaxJar_Integration::get_old_rule_rows()):
	 *   a row named after a tax at 0% is deleted and does not count as one of the address's
	 *   taxes, as every lookup before WOOTAX-416 saved one for each tax it answered at 0%.
	 *   An address a lookup has matched to a set since rates are saved by tax area stays on
	 *   that set: the lookup's answer is newer than the address's rows, so its rows for a
	 *   tax the set does not have are deleted, as that lookup answered the tax at 0%. This
	 *   heals a table 3.7.7 saved with a row holding another tax's rate (Albany, NY: a row
	 *   named City Tax holding County's 4%). An address with every tax at 0% and no match
	 *   is left as it is, for its next lookup.
	 * - Each merged set gets a 0% row at each priority where a merchant's state-wide rate
	 *   above its taxes would match its addresses, as a lookup adds one. A set does not
	 *   always get one from its addresses' rows: from WooCommerce 11.3.1, which matches a
	 *   ZIP+4 to rows limited to its 5-digit ZIP, a ZIP+4 looked up after its plain ZIP
	 *   relies on the plain ZIP's 0% row, and the two can go to different sets.
	 *
	 * Rows are left as they are when they may be a merchant's edit: a name a lookup does not
	 * give, more than one postcode or city (and with it every row of the addresses it
	 * covers), a compound rate, or rows for one tax in one variant that disagree on Shipping. A row with a rate a merchant changed cannot be told
	 * apart from a lookup's, as today.
	 *
	 * A run that changes anything first writes a CSV backup of the rate table, and changes
	 * nothing when the backup fails. Deleting all rates and importing the backup with
	 * WooCommerce's Import CSV (WooCommerce > Settings > Tax) undoes the merge.
	 *
	 * Each step that takes more than one query (moving a set's kept row and deleting the
	 * others, deleting a row, adding a set's 0% row) is one transaction, so a run stopped
	 * part way leaves each row as it was or as the step left it, never a row with no
	 * postcode and no city, which would tax every address in its state until the rerun.
	 *
	 * One run at a time: a run holds a MySQL named lock (see merge_lock_name()), and a run
	 * started while another holds it (a second WP-CLI run, or a Tools click repeated after
	 * the first timed out) changes nothing and reports `running`. Two runs at once moved
	 * the same rows, and a kept row got its City twice. A run stopped part way releases
	 * the lock with its database connection. A database that refuses named locks merges
	 * without one. A dry run takes no lock.
	 *
	 * @param bool $dry_run Only report what a run would do.
	 * @return array{
	 *     dry_run: bool,
	 *     running: bool,
	 *     backed_up: bool|null,
	 *     kept: int,
	 *     deleted: int,
	 *     addresses: int,
	 *     actions: string[],
	 *     skipped: string[],
	 *     nullified: string[]
	 * }
	 */
	public function merge( bool $dry_run ): array {
		if ( $dry_run ) {
			return $this->run_merge( true );
		}

		global $wpdb;

		$lock     = self::merge_lock_name();
		$suppress = $wpdb->suppress_errors( true );
		// A lock this connection holds is a run in this request: GET_LOCK() would take it again.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT IF( IS_USED_LOCK( %s ) = CONNECTION_ID(), 0, GET_LOCK( %s, %d ) )', $lock, $lock, self::MERGE_LOCK_WAIT ) );
		$wpdb->suppress_errors( $suppress );

		if ( '0' === (string) $taken ) {
			return array(
				'dry_run'   => false,
				'running'   => true,
				'backed_up' => null,
				'kept'      => 0,
				'deleted'   => 0,
				'addresses' => 0,
				'actions'   => array(),
				'skipped'   => array(),
				'nullified' => array(),
			);
		}

		try {
			return $this->run_merge( false );
		} finally {
			if ( '1' === (string) $taken ) {
				$suppress = $wpdb->suppress_errors( true );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
				$wpdb->suppress_errors( $suppress );
			}
		}
	}

	/**
	 * The name of the merge's lock, see merge().
	 *
	 * Named locks are shared by every database on the server, so the name carries the
	 * site's database and table prefix. At most 64 characters, as MySQL allows.
	 *
	 * @return string
	 */
	public static function merge_lock_name(): string {
		global $wpdb;

		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		return 'wc_connect_tax_area_merge_' . md5( $database . '|' . $wpdb->prefix );
	}

	/**
	 * Run the merge, see merge().
	 *
	 * @param bool $dry_run Only report what a run would do.
	 * @return array See merge().
	 */
	private function run_merge( bool $dry_run ): array {
		$plan = $this->plan();

		$report = array(
			'dry_run'   => $dry_run,
			'running'   => false,
			'backed_up' => null,
			'kept'      => count( $plan['groups'] ),
			'deleted'   => 0,
			'addresses' => count( $plan['addresses'] ),
			'actions'   => array(),
			'skipped'   => $plan['skipped'],
			'nullified' => array(),
		);

		foreach ( $plan['zero'] as $row ) {
			++$report['deleted'];
			$report['actions'][] = sprintf(
				'%1$s %2$s %3$s, %4$s, class "%5$s", priority %6$d: delete rate %7$d at %8$s, %9$s',
				$row['state'],
				implode( ';', $row['postcodes'] ),
				implode( ';', $row['cities'] ),
				$row['name'],
				$row['class'],
				$row['priority'],
				$row['id'],
				self::format_rate( (float) $row['rate'] ),
				! empty( $row['stopped'] ) ? __( 'a rate the merge stopped part way was deleting', 'woocommerce-services' ) : ( 0.0 === (float) $row['rate'] ? __( 'a 0% rate a lookup no longer saves', 'woocommerce-services' ) : __( 'a tax the last lookup for this address did not answer above 0%', 'woocommerce-services' ) )
			);
		}

		foreach ( $plan['groups'] as $group ) {
			$report['deleted']  += count( $group['delete'] );
			$report['actions'][] = sprintf(
				'%1$s %2$s, %3$s, class "%4$s", priority %5$d: keep rate %6$d at %7$s%8$s, delete %9$s',
				$group['state'],
				$group['label'],
				$group['name'],
				$group['class'],
				$group['priority'],
				$group['keep'],
				self::format_rate( $group['rate'] ),
				$group['rates_differ'] ? ' (the merged rows had other rates)' : '',
				$group['delete'] ? implode( ', ', $group['delete'] ) : 'none'
			);
		}

		if ( empty( $plan['groups'] ) && empty( $plan['addresses'] ) && empty( $plan['zero'] ) && null === $plan['resume'] ) {
			return $report;
		}

		if ( $dry_run ) {
			$report['nullified'] = $this->nullify_sets( $plan['sets'], true );

			return $report;
		}

		$report['backed_up'] = (bool) call_user_func( $this->backup );
		if ( ! $report['backed_up'] ) {
			$report['kept']      = 0;
			$report['deleted']   = 0;
			$report['addresses'] = 0;
			$report['actions']   = array();

			return $report;
		}

		// The run is recorded before a row changes, so the next run finishes it if it stops.
		$run     = $plan['resume']['run'] ?? wp_generate_password( 12, false );
		$moves   = $plan['resume']['moves'] ?? array();
		$deletes = $plan['resume']['deletes'] ?? array();
		foreach ( $plan['groups'] as $group ) {
			$moves[ $group['keep'] ] = $group['label'];
			foreach ( $group['delete'] as $rate_id ) {
				$deletes[ (int) $rate_id ] = true;
			}
		}
		foreach ( $plan['zero'] as $row ) {
			$deletes[ (int) $row['id'] ] = true;
		}
		update_option(
			self::MERGE_RUN_OPTION,
			array(
				'run'     => $run,
				'moves'   => $moves,
				'deletes' => $deletes,
			),
			false
		);

		// The addresses are matched first, so a run stopped part way leaves none with its
		// rows deleted and no match. A match to a set with no rows yet changes nothing:
		// the table keeps the rows WooCommerce matched for the address. A match a lookup
		// wrote stays a lookup's: it is the lookup's answer.
		$origin = call_user_func( $this->origin );
		if ( is_string( $origin ) && '' !== $origin ) {
			$this->lookup->sync_origin( $origin );
		}

		foreach ( $plan['addresses'] as $address ) {
			$this->lookup->set(
				Address::from_options(
					array(
						'to_country' => $address['country'],
						'to_state'   => $address['state'],
						'to_zip'     => $address['postcode'],
						'to_city'    => $address['city'],
					)
				),
				$address['area'],
				$address['label'],
				$address['answered'] ? null : $run
			);
		}

		foreach ( $plan['groups'] as $group ) {
			$this->atomically(
				static function () use ( $group ) {
					$update = array();
					if ( $group['priority'] !== $group['keep_priority'] ) {
						$update['tax_rate_priority'] = $group['priority'];
					}
					if ( (float) $group['rate'] !== (float) $group['keep_rate'] ) {
						$update['tax_rate'] = $group['rate'];
					}
					if ( $update ) {
						WC_Tax::_update_tax_rate( $group['keep'], $update );
					}

					WC_Tax::_update_tax_rate_postcodes( $group['keep'], '' );
					WC_Tax::_update_tax_rate_cities( $group['keep'], $group['label'] );

					foreach ( $group['delete'] as $rate_id ) {
						WC_Tax::_delete_tax_rate( $rate_id );
					}
				}
			);
		}//end foreach

		foreach ( $plan['zero'] as $row ) {
			$this->atomically(
				static function () use ( $row ) {
					WC_Tax::_delete_tax_rate( $row['id'] );
				}
			);
		}

		$report['nullified'] = $this->nullify_sets( $plan['sets'], false );

		delete_option( self::MERGE_RUN_OPTION );

		return $report;
	}

	/**
	 * The merge run that was stopped part way, see merge().
	 *
	 * @return array{run: string, moves: array<int, string>, deletes: array<int, true>}|null The run, the set each row it
	 *                                                                                       keeps goes to, and the rows it
	 *                                                                                       deletes. Null when none.
	 */
	private function unfinished_run(): ?array {
		$value = get_option( self::MERGE_RUN_OPTION, null );
		if ( ! is_array( $value ) || ! isset( $value['run'] ) || ! is_string( $value['run'] ) || '' === $value['run'] ) {
			return null;
		}

		$moves = array();
		foreach ( is_array( $value['moves'] ?? null ) ? $value['moves'] : array() as $rate_id => $label ) {
			if ( is_string( $label ) && '' !== $label ) {
				$moves[ (int) $rate_id ] = $label;
			}
		}

		$deletes = array();
		foreach ( is_array( $value['deletes'] ?? null ) ? $value['deletes'] : array() as $rate_id => $delete ) {
			$deletes[ (int) $rate_id ] = true;
		}

		return array(
			'run'     => $value['run'],
			'moves'   => $moves,
			'deletes' => $deletes,
		);
	}

	/**
	 * Run one step of a merge in a transaction, so a run stopped part way leaves none of
	 * its queries done: MySQL rolls an open transaction back when the stopped request's
	 * database connection closes, and an error rolls it back here. On a site with
	 * WC_USE_TRANSACTIONS set to false the queries run one by one, as before.
	 *
	 * @param callable $step The step's writes.
	 * @return mixed What the step returns.
	 * @throws \Throwable What the step throws, after rolling it back.
	 */
	private function atomically( callable $step ) {
		call_user_func( $this->transaction, 'start' );
		try {
			$result = $step();
		} catch ( \Throwable $e ) {
			call_user_func( $this->transaction, 'rollback' );
			\WC_Cache_Helper::invalidate_cache_group( 'taxes' );

			throw $e;
		}
		call_user_func( $this->transaction, 'commit' );

		return $result;
	}

	/**
	 * Keep a merchant's state-wide rates off the merged sets, see merge().
	 *
	 * @param array[] $sets    The merged sets, see plan().
	 * @param bool    $dry_run Only find the priorities.
	 * @return string[] One line per 0% row added, or that a run would add.
	 */
	private function nullify_sets( array $sets, bool $dry_run ): array {
		if ( null === $this->nullify ) {
			return array();
		}

		$lines = array();
		foreach ( $sets as $set ) {
			$nullify    = function () use ( $set, $dry_run ) {
				return call_user_func( $this->nullify, $set['state'], $set['area'], $set['label'], $set['class'], $set['priorities'], $dry_run );
			};
			$priorities = $dry_run ? $nullify() : $this->atomically( $nullify );

			foreach ( is_array( $priorities ) ? $priorities : array() as $priority ) {
				$lines[] = sprintf(
					/* translators: 1: state, 2: tax area set, 3: tax class, 4: priority */
					__( '%1$s %2$s, class "%3$s", priority %4$d: add a 0%% rate so a state-wide rate does not add to the set\'s taxes', 'woocommerce-services' ),
					$set['state'],
					$set['label'],
					$set['class'],
					(int) $priority
				);
			}
		}

		return $lines;
	}

	/**
	 * A merge report as text.
	 *
	 * @param array  $report See merge().
	 * @param int    $limit  How many rows merged and left alone to list, each; 0 for all.
	 * @param string $glue   What goes between lines.
	 * @return string
	 */
	public static function format_report( array $report, int $limit = 0, string $glue = "\n" ): string {
		$lines = array();

		if ( ! empty( $report['running'] ) ) {
			$lines[] = __( 'Nothing was changed: another merge of the automated tax rates is running. Run the merge again once it is done.', 'woocommerce-services' );

			return implode( $glue, $lines );
		}

		if ( false === $report['backed_up'] ) {
			$lines[] = __( 'Nothing was changed: the tax rates could not be backed up to a CSV file.', 'woocommerce-services' );

			return implode( $glue, $lines );
		}

		if ( $report['dry_run'] ) {
			/* translators: 1: number of rows kept, 2: number of rows deleted, 3: number of addresses */
			$lines[] = sprintf( __( 'Dry run, nothing was changed. Merging would keep %1$d automated tax rates, moved to their tax area, delete %2$d, and match %3$d addresses to their tax area.', 'woocommerce-services' ), $report['kept'], $report['deleted'], $report['addresses'] );
		} else {
			/* translators: 1: number of rows kept, 2: number of rows deleted, 3: number of addresses */
			$lines[] = sprintf( __( 'Merged: kept %1$d automated tax rates, moved to their tax area, deleted %2$d, and matched %3$d addresses to their tax area. Orders keep the taxes they were charged.', 'woocommerce-services' ), $report['kept'], $report['deleted'], $report['addresses'] );
		}

		if ( true === $report['backed_up'] ) {
			$lines[] = __( 'A CSV backup of the tax rates was saved in wp-content/uploads/woocommerce_uploads/taxes. To undo the merge, delete all tax rates and import the backup with Import CSV in WooCommerce > Settings > Tax.', 'woocommerce-services' );
		}

		$list = static function ( array $items ) use ( $limit ) {
			return $limit > 0 ? array_slice( $items, 0, $limit ) : $items;
		};

		foreach ( $list( $report['actions'] ) as $action ) {
			$lines[] = $action;
		}
		if ( $limit > 0 && count( $report['actions'] ) > $limit ) {
			/* translators: %d: number of merges not listed */
			$lines[] = sprintf( __( 'And %d more. wp wc-services merge-tax-area-rates --dry-run lists them all.', 'woocommerce-services' ), count( $report['actions'] ) - $limit );
		}

		foreach ( $report['nullified'] ?? array() as $nullified ) {
			$lines[] = $nullified;
		}

		if ( $report['skipped'] ) {
			/* translators: %d: number of rows left as they are */
			$lines[] = sprintf( __( 'Left as they are, as they may have been edited (%d):', 'woocommerce-services' ), count( $report['skipped'] ) );
			foreach ( $list( $report['skipped'] ) as $skipped ) {
				$lines[] = $skipped;
			}
		}

		return implode( $glue, $lines );
	}

	/**
	 * What merge() does: the groups of rows to merge, the rows left alone and the addresses to match.
	 *
	 * @return array{groups: array[], skipped: string[], addresses: array[], sets: array[], zero: array[], resume: array|null}
	 */
	private function plan(): array {
		$rows   = $this->load_us_rows();
		$resume = $this->unfinished_run();

		$skipped   = array();
		$tainted   = array();
		$typed     = array();
		$area_rows = array();
		$variants  = array();
		$stopped   = array();

		foreach ( $rows as $row ) {
			$parsed = $this->parse_name( $row['name'], (float) $row['rate'] );
			if ( null === $parsed ) {
				// Not a name a lookup gives: a merchant's row, or one a merchant renamed.
				continue;
			}

			$row += $parsed;

			// A row the stopped run was deleting, stopped after its places were deleted and
			// before the row: with no place it would apply to the whole state.
			if ( isset( $resume['deletes'][ $row['id'] ] ) && array() === $row['postcodes'] && array() === $row['cities'] ) {
				$stopped[] = $row + array( 'stopped' => true );
				continue;
			}

			// A row the stopped run kept, stopped after its postcode was taken off and
			// before its City was set (with its typed City, or none): it goes to its set.
			$move = $resume['moves'][ $row['id'] ] ?? null;
			if ( null !== $move && self::is_label( $row['area'], $move ) && array() === $row['postcodes'] && ( array() === $row['cities'] || ( 1 === count( $row['cities'] ) && ! self::is_label( $row['area'], $row['cities'][0] ) ) ) ) {
				$row['cities'] = array( $move );
				$row['stray']  = true;
			}

			if ( $row['compound'] ) {
				$skipped[] = self::describe( $row, 'compound' );
				continue;
			}

			$postcodes = $row['postcodes'];
			$cities    = $row['cities'];

			if ( 1 === count( $postcodes ) && 1 === count( $cities ) ) {
				$key = implode( '|', array( $row['state'], $postcodes[0], $cities[0], $row['area'] ) );

				$typed[ $key ]['rows'][] = $row;
				$typed[ $key ]['place']  = array(
					'country'  => 'US',
					'state'    => $row['state'],
					'postcode' => $postcodes[0],
					'city'     => $cities[0],
					'area'     => $row['area'],
				);
				continue;
			}

			if ( array() === $postcodes && 1 === count( $cities ) && self::is_label( $row['area'], $cities[0] ) ) {
				// Already saved for its tax area.
				$row['label'] = $cities[0];
				$area_rows[]  = $row;

				$variant_key = $row['state'] . '|' . $row['area'];
				if ( null !== $row['tax'] && 0.0 < (float) $row['rate'] ) {
					$variants[ $variant_key ][ $cities[0] ][] = $row['tax'];
				} elseif ( ! isset( $variants[ $variant_key ][ $cities[0] ] ) ) {
					$variants[ $variant_key ][ $cities[0] ] = array();
				}
				continue;
			}

			$skipped[] = self::describe( $row, 'locations' );

			// The other rows of each address it covers are left too: merged without it, the
			// address would go to a set with fewer taxes.
			foreach ( $postcodes as $postcode ) {
				foreach ( $cities as $city ) {
					$tainted[ implode( '|', array( $row['state'], $postcode, $city, $row['area'] ) ) ] = true;
				}
			}
		}//end foreach

		foreach ( array_keys( $tainted ) as $key ) {
			foreach ( $typed[ $key ]['rows'] ?? array() as $row ) {
				$skipped[] = self::describe( $row, 'address' );
			}
			unset( $typed[ $key ] );
		}

		foreach ( $variants as $variant_key => $labels ) {
			uksort(
				$labels,
				static function ( $first, $second ) {
					return strnatcmp( (string) $first, (string) $second );
				}
			);
			$variants[ $variant_key ] = array_map(
				static function ( array $taxes ) {
					return self::normalize_taxes( $taxes );
				},
				$labels
			);
		}

		// Each typed address goes to the set a lookup matched it to, or else to the variant
		// with its taxes above 0%.
		$addresses = array();
		$targets   = array();
		$zero      = $stopped;
		foreach ( $typed as $address ) {
			$taxes = array();
			foreach ( $address['rows'] as $row ) {
				if ( null !== $row['tax'] && 0.0 < (float) $row['rate'] ) {
					$taxes[] = $row['tax'];
				}
			}

			$variant_key = $address['place']['state'] . '|' . $address['place']['area'];
			$known       = $variants[ $variant_key ] ?? array();
			$match       = $this->match_of( $address['place'] );

			// The set a stopped run matched the address to: the sets may have only some of
			// their rows yet, so choosing again could start another set.
			$resumed  = null !== $resume && null !== $match && $resume['run'] === $match['merge'] ? $match['label'] : null;
			$answered = null === $resumed ? $this->answered_label( $match, $known ) : null;

			if ( null === $answered && null === $resumed && array() === $taxes ) {
				foreach ( $address['rows'] as $row ) {
					$skipped[] = self::describe( $row, 'untaxed' );
				}
				continue;
			}

			$label = $answered ?? $resumed ?? $this->choose( $known, $address['place']['area'], $taxes );

			if ( ! isset( $known[ $label ] ) ) {
				$variants[ $variant_key ][ $label ] = self::normalize_taxes( $taxes );
			}

			$addresses[] = $address['place'] + array(
				'label'    => $label,
				'answered' => null !== $answered,
			);

			foreach ( $address['rows'] as $row ) {
				$row['label'] = $label;

				if ( null !== $row['tax'] && ( 0.0 === (float) $row['rate'] || ( null !== $answered && ! in_array( $row['tax'], $known[ $label ], true ) ) ) ) {
					$zero[] = $row;
					continue;
				}

				$targets[] = $row;
			}
		}//end foreach

		foreach ( $area_rows as $row ) {
			$targets[] = $row;
		}

		// One row per tax in each variant and tax class.
		$groups = array();
		foreach ( $targets as $row ) {
			// A tax's row goes to its own priority. A 0% row stays at the priority of the
			// state-wide rate it stands beside.
			$priority = null === $row['tax'] ? $row['priority'] : 1 + (int) array_search( $row['tax'], self::TAXES, true );
			$key      = implode( '|', array( $row['state'], $row['label'], $row['class'], $row['name'], null === $row['tax'] ? $row['priority'] : '' ) );

			$groups[ $key ]['priority'] = $priority;
			$groups[ $key ]['rows'][]   = $row;
		}

		$planned = array();
		$taken   = array();
		$slots   = array();
		foreach ( $groups as $group ) {
			$rows = $group['rows'];

			$has_old = false;
			foreach ( $rows as $row ) {
				$has_old = $has_old || array() !== $row['postcodes'] || ! empty( $row['stray'] );
			}
			if ( ! $has_old && 1 === count( $rows ) && $rows[0]['priority'] === $group['priority'] ) {
				// Already one row for its tax area at its priority.
				$slot = $rows[0]['state'] . '|' . $rows[0]['label'] . '|' . $rows[0]['class'];

				$taken[ $slot ][ $group['priority'] ] = true;
				$slots[ $slot ]                       = array(
					'state' => $rows[0]['state'],
					'area'  => $rows[0]['area'],
					'label' => $rows[0]['label'],
					'class' => $rows[0]['class'],
				);
				continue;
			}

			if ( 1 < count( array_unique( wp_list_pluck( $rows, 'shipping' ) ) ) ) {
				foreach ( $rows as $row ) {
					$skipped[] = self::describe( $row, 'shipping' );
				}
				continue;
			}

			usort(
				$rows,
				static function ( $first, $second ) {
					return $first['id'] <=> $second['id'];
				}
			);

			$keep = $rows[0];
			$rate = (float) $keep['rate'];
			foreach ( $rows as $row ) {
				if ( array() === $row['postcodes'] ) {
					// A lookup saved this for the area since rates are saved by tax area: the latest answer.
					$rate = (float) $row['rate'];
				}
			}

			$planned[] = array(
				'state'         => $keep['state'],
				'area'          => $keep['area'],
				'label'         => $keep['label'],
				'class'         => $keep['class'],
				'name'          => $keep['name'],
				'priority'      => $group['priority'],
				'keep'          => $keep['id'],
				'keep_priority' => $keep['priority'],
				'keep_rate'     => (float) $keep['rate'],
				'rate'          => $rate,
				'rates_differ'  => 1 < count( array_unique( array_map( 'floatval', wp_list_pluck( $rows, 'rate' ) ) ) ),
				'delete'        => array_values( array_slice( wp_list_pluck( $rows, 'id' ), 1 ) ),
				'rows'          => $rows,
			);
		}//end foreach

		// Two kept rows at one priority: WooCommerce would use only one. Keep the first.
		$result = array();
		$sets   = array();
		foreach ( $planned as $group ) {
			$slot = $group['state'] . '|' . $group['label'] . '|' . $group['class'];
			if ( isset( $taken[ $slot ][ $group['priority'] ] ) ) {
				foreach ( $group['rows'] as $row ) {
					$skipped[] = self::describe( $row, 'priority' );
				}
				continue;
			}
			$taken[ $slot ][ $group['priority'] ] = true;

			$sets[ $slot ] = array(
				'state' => $group['state'],
				'area'  => $group['area'],
				'label' => $group['label'],
				'class' => $group['class'],
			);

			unset( $group['rows'] );
			$result[] = $group;
		}

		// A stopped run may have merged a set and stopped before its 0% rows: every set gets
		// them, and a set that has them gets none again.
		if ( null !== $resume ) {
			$sets += $slots;
		}

		// The priorities each merged set has rows at after the merge.
		foreach ( $sets as $slot => $set ) {
			$sets[ $slot ]['priorities'] = array_map( 'intval', array_keys( $taken[ $slot ] ) );
		}

		return array(
			'groups'    => $result,
			'skipped'   => $skipped,
			'addresses' => $addresses,
			'sets'      => array_values( $sets ),
			'zero'      => $zero,
			'resume'    => $resume,
		);
	}

	/**
	 * The set a typed address is matched to in its tax area, and the merge run that matched it.
	 *
	 * @param array $place The typed address: country, state, postcode, city and area.
	 * @return array{label: string, merge: string|null}|null Null when it is matched to no set of its area.
	 */
	private function match_of( array $place ): ?array {
		$address = Address::from_options(
			array(
				'to_country' => $place['country'],
				'to_state'   => $place['state'],
				'to_zip'     => $place['postcode'],
				'to_city'    => $place['city'],
			)
		);

		$entry = $this->lookup->get( $address );
		if ( null === $entry || $entry['area'] !== $place['area'] ) {
			return null;
		}

		return array(
			'label' => $entry['label'],
			'merge' => $this->lookup->get_merge_run( $address ),
		);
	}

	/**
	 * The set a lookup matched a typed address to since rates are saved by tax area, if it still has rows.
	 *
	 * A match the merge tool wrote is not a lookup's answer.
	 *
	 * @param array|null              $entry The address's match, see match_of().
	 * @param array<string, string[]> $known The area's sets, label => taxes, see variants().
	 * @return string|null
	 */
	private function answered_label( ?array $entry, array $known ): ?string {
		if ( null === $entry || null !== $entry['merge'] || ! isset( $known[ $entry['label'] ] ) ) {
			return null;
		}

		return $entry['label'];
	}

	/**
	 * The US rate rows, oldest first, with their locations.
	 *
	 * @return array[]
	 */
	private function load_us_rows(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The merge tool reads the whole US rate table once, on an explicit run; WooCommerce has no reader for it.
		$rates = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tax_rate_id, tax_rate_state, tax_rate_name, tax_rate_priority, tax_rate, tax_rate_shipping, tax_rate_compound, tax_rate_class
				FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_country = %s ORDER BY tax_rate_id",
				'US'
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same one-off read, for the rows' locations.
		$locations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT locations.tax_rate_id, locations.location_type, locations.location_code
				FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS locations
				INNER JOIN {$wpdb->prefix}woocommerce_tax_rates AS rates ON rates.tax_rate_id = locations.tax_rate_id
				WHERE rates.tax_rate_country = %s ORDER BY locations.location_id",
				'US'
			),
			ARRAY_A
		);

		$rows = array();
		foreach ( is_array( $rates ) ? $rates : array() as $rate ) {
			$id          = (int) $rate['tax_rate_id'];
			$rows[ $id ] = array(
				'id'        => $id,
				'state'     => (string) $rate['tax_rate_state'],
				'name'      => (string) $rate['tax_rate_name'],
				'priority'  => (int) $rate['tax_rate_priority'],
				'rate'      => (float) $rate['tax_rate'],
				'shipping'  => (int) $rate['tax_rate_shipping'],
				'compound'  => (bool) (int) $rate['tax_rate_compound'],
				'class'     => (string) $rate['tax_rate_class'],
				'postcodes' => array(),
				'cities'    => array(),
			);
		}

		foreach ( is_array( $locations ) ? $locations : array() as $location ) {
			$id = (int) $location['tax_rate_id'];
			if ( isset( $rows[ $id ] ) ) {
				$rows[ $id ][ 'postcode' === $location['location_type'] ? 'postcodes' : 'cities' ][] = (string) $location['location_code'];
			}
		}

		return array_values( $rows );
	}

	/**
	 * Which tax a lookup's row name is for, and its tax area.
	 *
	 * @param string $name Row name.
	 * @param float  $rate Row rate.
	 * @return array{area: string, tax: string|null}|null Null when a lookup does not give the name; `tax`
	 *                                                    is null for a 0% row beside a state-wide rate.
	 */
	private function parse_name( string $name, float $rate ): ?array {
		$separator = strpos( $name, ' : ' );
		if ( false === $separator || 0 === $separator ) {
			return null;
		}

		$area = substr( $name, 0, $separator );

		$tax = array_search( $name, $this->tax_names( $area ), true );
		if ( false !== $tax ) {
			return array(
				'area' => $area,
				'tax'  => $tax,
			);
		}

		if ( 0.0 === $rate && call_user_func( $this->nullified_name, $area ) === $name ) {
			return array(
				'area' => $area,
				'tax'  => null,
			);
		}

		return null;
	}

	/**
	 * The names a lookup gives the rows of each tax in a tax area.
	 *
	 * @param string $area Tax area.
	 * @return array<string, string> TaxJar key => row name.
	 */
	private function tax_names( string $area ): array {
		$names = array();
		foreach ( self::TAXES as $tax ) {
			$names[ $tax ] = (string) call_user_func( $this->rate_name, $tax, $area );
		}

		return $names;
	}

	/**
	 * Taxes in a stable form for comparing.
	 *
	 * @param string[] $taxes TaxJar keys.
	 * @return string[]
	 */
	private static function normalize_taxes( array $taxes ): array {
		$taxes = array_values( array_unique( array_intersect( self::TAXES, $taxes ) ) );

		return $taxes;
	}

	/**
	 * The taxes that tell a tax area's variants apart: City and Special, not the area-wide State and County.
	 *
	 * @param string[] $taxes TaxJar keys.
	 * @return string[]
	 */
	private static function local_taxes( array $taxes ): array {
		return array_values( array_diff( self::normalize_taxes( $taxes ), self::AREA_TAXES ) );
	}

	/**
	 * One line about a row the tool leaves as it is.
	 *
	 * @param array  $row    The row.
	 * @param string $reason Why: compound, locations, address, shipping, priority or untaxed.
	 * @return string
	 */
	private static function describe( array $row, string $reason ): string {
		$reasons = array(
			'compound'  => __( 'compound rate', 'woocommerce-services' ),
			'locations' => __( 'limited to more or other places', 'woocommerce-services' ),
			'shipping'  => __( 'Shipping differs from the other rows for this tax', 'woocommerce-services' ),
			'priority'  => __( 'another row would take its priority', 'woocommerce-services' ),
			'address'   => __( 'another rate for this address was edited', 'woocommerce-services' ),
			'untaxed'   => __( 'every tax of this address is at 0%, left for its next lookup', 'woocommerce-services' ),
		);

		return sprintf(
			'%1$d %2$s (%3$s %4$s, class "%5$s", priority %6$d): %7$s',
			$row['id'],
			$row['name'],
			implode( ';', $row['postcodes'] ),
			implode( ';', $row['cities'] ),
			$row['class'],
			$row['priority'],
			$reasons[ $reason ]
		);
	}

	/**
	 * A rate as a percentage.
	 *
	 * @param float $rate Rate.
	 * @return string
	 */
	private static function format_rate( float $rate ): string {
		return rtrim( rtrim( number_format( $rate, 4, '.', '' ), '0' ), '.' ) . '%';
	}
}
