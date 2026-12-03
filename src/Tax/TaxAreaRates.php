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
 * "MONTEZUMA DOLORES 2" for the second, and so on.
 *
 * A variant is told apart by WHICH taxes apply (City, County, Special, State answered
 * above 0%), never by their rates, so a rate change updates a variant's rows in place.
 * The rows themselves say which taxes a variant has, so nothing else is stored for it.
 *
 * @internal
 */
final class TaxAreaRates {

	/**
	 * The US taxes a variant is told apart by, in the order their rows are saved.
	 */
	public const TAXES = array( 'city_tax_rate', 'county_tax_rate', 'special_tax_rate', 'state_sales_tax_rate' );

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
	 * Constructor.
	 *
	 * @param callable      $rate_name      fn( string $taxjar_key, string $area ): string, the name a lookup gives a tax's row.
	 * @param callable      $nullified_name fn( string $area ): string, the name of a 0% row beside a state-wide rate.
	 * @param TaxAreaLookup $lookup         Where typed addresses are matched to their tax area.
	 * @param callable      $backup         fn(): bool, writes a CSV backup of the rate table.
	 * @param callable      $origin         fn(): ?string, the store address and nexus lookups are made from now.
	 */
	public function __construct( callable $rate_name, callable $nullified_name, TaxAreaLookup $lookup, callable $backup, callable $origin ) {
		$this->rate_name      = $rate_name;
		$this->nullified_name = $nullified_name;
		$this->lookup         = $lookup;
		$this->backup         = $backup;
		$this->origin         = $origin;
	}

	/**
	 * The City location label of a tax area's variant.
	 *
	 * @param string $area   Tax area, as in the rows' names.
	 * @param int    $number Variant number, from 1.
	 * @return string
	 */
	public static function label( string $area, int $number ): string {
		return $number <= 1 ? $area : $area . ' ' . $number;
	}

	/**
	 * Which variant of a tax area a City location label is.
	 *
	 * @param string $area  Tax area, as in the rows' names.
	 * @param string $label City location, as stored (upper-cased).
	 * @return int|null The variant number, null when the label is not one of the area's.
	 */
	public static function variant_number( string $area, string $label ): ?int {
		$area = self::location( $area );

		if ( $label === $area ) {
			return 1;
		}

		if ( 0 === strpos( $label, $area . ' ' ) ) {
			$number = substr( $label, strlen( $area ) + 1 );

			if ( ctype_digit( $number ) && '0' !== $number[0] && (int) $number >= 2 ) {
				return (int) $number;
			}
		}

		return null;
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
	 * - An address matched to a variant before stays on it when this answer has fewer
	 *   taxes than the variant, as when a product in the cart is exempt from one of them.
	 *   A tax answered at 0% saves nothing (WOOTAX-416), so the variant's rows stay as
	 *   they are.
	 * - Otherwise the variant with exactly these taxes.
	 * - Otherwise a new variant, with the next free number.
	 *
	 * An answer with no tax above 0% goes to the variant the address was on, or the first.
	 *
	 * @param array<string, string[]> $variants  The area's variants, label => taxes, see variants().
	 * @param string                  $area      Tax area, as in the rows' names.
	 * @param string[]                $taxes     The taxes the answer has above 0%, see TAXES.
	 * @param string|null             $current   The label the address was matched to, if any.
	 * @return string The variant's label.
	 */
	public static function choose( array $variants, string $area, array $taxes, ?string $current = null ): string {
		$taxes = self::normalize_taxes( $taxes );

		if ( null !== $current && isset( $variants[ $current ] ) && array() === array_diff( $taxes, $variants[ $current ] ) ) {
			return $current;
		}

		if ( array() === $taxes ) {
			return $current ?? self::location( $area );
		}

		foreach ( $variants as $label => $variant_taxes ) {
			if ( self::normalize_taxes( $variant_taxes ) === $taxes ) {
				return (string) $label;
			}
		}

		$number = 1;
		while ( isset( $variants[ self::location( self::label( $area, $number ) ) ] ) ) {
			++$number;
		}

		return self::location( self::label( $area, $number ) );
	}

	/**
	 * The variants of a tax area saved in a state, with the taxes each one has.
	 *
	 * Read from the rows: a lookup's rows limited to only one of the area's labels, with no
	 * postcode, named after one of the taxes. A row a merchant renamed or limited to other
	 * places is not one of them.
	 *
	 * @param string $country Country code.
	 * @param string $state   State code, as stored.
	 * @param string $area    Tax area, as in the rows' names.
	 * @return array<string, string[]> Label => taxes, by variant number.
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
				"SELECT rates.tax_rate_id, rates.tax_rate_name, locations.location_code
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

		$variants = array();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$number = self::variant_number( $area, (string) $result['location_code'] );
			if ( null === $number ) {
				continue;
			}

			$label = (string) $result['location_code'];
			if ( ! isset( $variants[ $number ] ) ) {
				$variants[ $number ] = array(
					'label' => $label,
					'taxes' => array(),
				);
			}

			$tax = array_search( (string) $result['tax_rate_name'], $names, true );
			if ( false !== $tax ) {
				$variants[ $number ]['taxes'][] = $tax;
			}
		}

		ksort( $variants );

		$by_label = array();
		foreach ( $variants as $variant ) {
			$by_label[ $variant['label'] ] = self::normalize_taxes( $variant['taxes'] );
		}

		return $by_label;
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
	 *   still taxes it when TaxJar does not answer.
	 *
	 * Rows are left as they are when they may be a merchant's edit: a name a lookup does not
	 * give, more than one postcode or city (and with it every row of the addresses it
	 * covers), a compound rate, or rows for one tax in one variant that disagree on Shipping. A row with a rate a merchant changed cannot be told
	 * apart from a lookup's, as today.
	 *
	 * A run that changes anything first writes a CSV backup of the rate table, and changes
	 * nothing when the backup fails.
	 *
	 * @param bool $dry_run Only report what a run would do.
	 * @return array{
	 *     dry_run: bool,
	 *     backed_up: bool|null,
	 *     kept: int,
	 *     deleted: int,
	 *     addresses: int,
	 *     actions: string[],
	 *     skipped: string[]
	 * }
	 */
	public function merge( bool $dry_run ): array {
		$plan = $this->plan();

		$report = array(
			'dry_run'   => $dry_run,
			'backed_up' => null,
			'kept'      => count( $plan['groups'] ),
			'deleted'   => 0,
			'addresses' => count( $plan['addresses'] ),
			'actions'   => array(),
			'skipped'   => $plan['skipped'],
		);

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

		if ( $dry_run || ( empty( $plan['groups'] ) && empty( $plan['addresses'] ) ) ) {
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

		foreach ( $plan['groups'] as $group ) {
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
				$address['label']
			);
		}

		return $report;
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
			$lines[] = __( 'A CSV backup of the tax rates was saved in wp-content/uploads/woocommerce_uploads/taxes.', 'woocommerce-services' );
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
	 * @return array{groups: array[], skipped: string[], addresses: array[]}
	 */
	private function plan(): array {
		$rows = $this->load_us_rows();

		$skipped   = array();
		$tainted   = array();
		$typed     = array();
		$area_rows = array();
		$variants  = array();

		foreach ( $rows as $row ) {
			$parsed = $this->parse_name( $row['name'], (float) $row['rate'] );
			if ( null === $parsed ) {
				// Not a name a lookup gives: a merchant's row, or one a merchant renamed.
				continue;
			}

			$row += $parsed;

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

			if ( array() === $postcodes && 1 === count( $cities ) && null !== self::variant_number( $row['area'], $cities[0] ) ) {
				// Already saved for its tax area.
				$row['label'] = $cities[0];
				$area_rows[]  = $row;

				$variant_key = $row['state'] . '|' . $row['area'];
				if ( null !== $row['tax'] ) {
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
		}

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

		// Each typed address goes to the variant with its taxes.
		$addresses = array();
		$targets   = array();
		foreach ( $typed as $address ) {
			$taxes = array();
			foreach ( $address['rows'] as $row ) {
				if ( null !== $row['tax'] ) {
					$taxes[] = $row['tax'];
				}
			}

			$variant_key = $address['place']['state'] . '|' . $address['place']['area'];
			$known       = $variants[ $variant_key ] ?? array();
			$label       = self::choose( $known, $address['place']['area'], $taxes );

			if ( ! isset( $known[ $label ] ) ) {
				$variants[ $variant_key ][ $label ] = self::normalize_taxes( $taxes );
			}

			$addresses[] = $address['place'] + array( 'label' => $label );

			foreach ( $address['rows'] as $row ) {
				$row['label'] = $label;
				$targets[]    = $row;
			}
		}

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
		foreach ( $groups as $group ) {
			$rows = $group['rows'];

			$has_old = false;
			foreach ( $rows as $row ) {
				$has_old = $has_old || array() !== $row['postcodes'];
			}
			if ( ! $has_old && 1 === count( $rows ) && $rows[0]['priority'] === $group['priority'] ) {
				// Already one row for its tax area at its priority.
				$taken[ $rows[0]['state'] . '|' . $rows[0]['label'] . '|' . $rows[0]['class'] ][ $group['priority'] ] = true;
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
		}

		// Two kept rows at one priority: WooCommerce would use only one. Keep the first.
		$result = array();
		foreach ( $planned as $group ) {
			$slot = $group['state'] . '|' . $group['label'] . '|' . $group['class'];
			if ( isset( $taken[ $slot ][ $group['priority'] ] ) ) {
				foreach ( $group['rows'] as $row ) {
					$skipped[] = self::describe( $row, 'priority' );
				}
				continue;
			}
			$taken[ $slot ][ $group['priority'] ] = true;

			unset( $group['rows'] );
			$result[] = $group;
		}

		return array(
			'groups'    => $result,
			'skipped'   => $skipped,
			'addresses' => $addresses,
		);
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
	 * One line about a row the tool leaves as it is.
	 *
	 * @param array  $row    The row.
	 * @param string $reason Why: compound, locations, address, shipping or priority.
	 * @return string
	 */
	private static function describe( array $row, string $reason ): string {
		$reasons = array(
			'compound'  => __( 'compound rate', 'woocommerce-services' ),
			'locations' => __( 'limited to more or other places', 'woocommerce-services' ),
			'shipping'  => __( 'Shipping differs from the other rows for this tax', 'woocommerce-services' ),
			'priority'  => __( 'another row would take its priority', 'woocommerce-services' ),
			'address'   => __( 'another rate for this address was edited', 'woocommerce-services' ),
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
