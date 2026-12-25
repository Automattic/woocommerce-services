<?php
/**
 * Takes the $0 tax lines that earlier tax lookups left on a WooCommerce Subscriptions
 * subscription off it, just before a renewal order is created from it.
 *
 * Before version 3.7.8, a tax that did not apply still got a tax line with $0, such as
 * "State Tax 4%" on clothing under $110 in New York. Subscriptions copies a
 * subscription's tax lines to each renewal order and does not recalculate them, so every
 * renewal of a subscription from before then got the same $0 lines. This removes them
 * from the subscription before the renewal is copied from it:
 *
 * - A $0 entry under a rate a lookup wrote is taken off each item, shipping line and fee.
 * - A tax line of such a rate that then has no tax on any of them is removed.
 * - The subscription gets a note that names what was removed.
 *
 * Every entry removed is $0, so no total changes. Nothing is recalculated and TaxJar is
 * not asked. A rate the merchant entered keeps its lines, even at $0, and so does a tax
 * line with tax on any item. Orders the subscription already created are not changed.
 * A subscription whose last lookup got no answer is left alone: its renewal asks TaxJar
 * for it, which drops the $0 lines when it is answered, and while it is not, the $0
 * lines keep the renewal at what the renewals before it charged.
 * The correction never stops the renewal: when it fails, the renewal is created as
 * before and the failure is logged.
 *
 * @internal Not part of the public API; may change without notice.
 *
 * @package Automattic/WCServices
 */

namespace Automattic\WCServices\Tax;

use Throwable;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Item_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the $0 tax lines a subscription got from earlier lookups before it renews.
 */
final class SubscriptionTaxLineCorrection {

	/**
	 * Says whether a tax line is of a rate a TaxJar lookup wrote: WC_Order_Item_Tax in, bool out.
	 *
	 * @var callable
	 */
	private $is_lookup_tax_line;

	/**
	 * Says whether a subscription waits for a lookup because its last one got no answer:
	 * WC_Order in, bool out.
	 *
	 * @var callable
	 */
	private $awaits_lookup;

	/**
	 * Records "no tax charged" on a subscription left with no tax lines and on its new
	 * renewal order: WC_Order subscription and WC_Order renewal in, nothing out.
	 *
	 * @var callable
	 */
	private $record_no_tax_charged;

	/**
	 * Logs a failure: string in, nothing out.
	 *
	 * @var callable
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param callable $is_lookup_tax_line    Whether a tax line is of a rate a lookup wrote.
	 * @param callable $awaits_lookup         Whether a subscription's last lookup got no answer.
	 * @param callable $record_no_tax_charged Records "no tax charged" on the subscription and the renewal.
	 * @param callable $log                   Logs a failure.
	 */
	public function __construct( callable $is_lookup_tax_line, callable $awaits_lookup, callable $record_no_tax_charged, callable $log ) {
		$this->is_lookup_tax_line    = $is_lookup_tax_line;
		$this->awaits_lookup         = $awaits_lookup;
		$this->record_no_tax_charged = $record_no_tax_charged;
		$this->log                   = $log;
	}

	/**
	 * Register hooks.
	 *
	 * Every path that creates a renewal order goes through
	 * wcs_create_order_from_subscription(), which filters the subscription's items
	 * through wcs_renewal_order_items before it copies them to the new order: a
	 * scheduled payment, "Create pending renewal order" on the subscription screen, the
	 * early renewal modal, and PayPal Standard.
	 */
	public function init() {
		add_filter( 'wcs_renewal_order_items', array( $this, 'correct_before_renewal' ), 10, 3 );
	}

	/**
	 * Remove the subscription's $0 tax lines from it and from the items the renewal order copies.
	 *
	 * @internal Hooked to wcs_renewal_order_items.
	 *
	 * @param WC_Order_Item[]|mixed $items        The subscription's items the renewal copies.
	 * @param WC_Order|mixed        $renewal      The renewal order being created.
	 * @param WC_Order|mixed        $subscription The subscription.
	 * @return WC_Order_Item[]|mixed The items, without the tax lines removed.
	 */
	public function correct_before_renewal( $items, $renewal = null, $subscription = null ) {
		if ( ! is_array( $items ) || ! $subscription instanceof WC_Order || ! $subscription->get_id() ) {
			return $items;
		}

		$progress = array(
			'taxes_before' => array(),
			'saved'        => false,
			'items'        => $items,
		);

		try {
			return $this->correct( $items, $subscription, $renewal instanceof WC_Order ? $renewal : null, $progress );
		} catch ( Throwable $e ) {
			if ( $progress['saved'] ) {
				// The subscription was corrected: the renewal copies it as it is now.
				( $this->log )( sprintf( 'Removed the $0 tax lines of subscription #%d before its renewal, but could not finish: %s', $subscription->get_id(), $e->getMessage() ) );

				return $progress['items'];
			}

			// Nothing was saved: the renewal copies the items as they were.
			foreach ( $progress['taxes_before'] as $before ) {
				$before['item']->set_taxes( $before['taxes'] );
			}

			( $this->log )( sprintf( 'Could not remove the $0 tax lines of subscription #%d before its renewal; the renewal copies them: %s', $subscription->get_id(), $e->getMessage() ) );

			return $items;
		}
	}

	/**
	 * Remove the subscription's $0 tax lines. See the class description.
	 *
	 * @param WC_Order_Item[] $items        The subscription's items the renewal copies.
	 * @param WC_Order        $subscription The subscription.
	 * @param WC_Order|null   $renewal      The renewal order being created.
	 * @param array           $progress     Kept up to date for a failure: each changed item and
	 *                                      its taxes before the change, whether the subscription
	 *                                      was saved, and the items the renewal is to copy.
	 * @return WC_Order_Item[] The items, without the tax lines removed.
	 */
	private function correct( array $items, WC_Order $subscription, $renewal, array &$progress ) {
		if ( ( $this->awaits_lookup )( $subscription ) ) {
			return $items;
		}

		$lookup_lines = array();
		foreach ( $subscription->get_taxes() as $tax_line ) {
			if ( ( $this->is_lookup_tax_line )( $tax_line ) ) {
				$lookup_lines[ (int) $tax_line->get_id() ] = $tax_line;
			}
		}

		if ( array() === $lookup_lines ) {
			return $items;
		}

		$lookup_rate_ids = array();
		foreach ( $lookup_lines as $tax_line ) {
			$lookup_rate_ids[ (int) $tax_line->get_rate_id() ] = $tax_line;
		}

		// Take each $0 entry under a lookup's rate off the items that have it.
		$taxed_items     = $this->get_taxed_items( $subscription );
		$item_taxes      = array();
		$changed_items   = array();
		$entries_removed = array();
		$blank_entries   = array();
		$rates_with_tax  = array();
		foreach ( $taxed_items as $item_id => $item ) {
			$taxes    = $item->get_taxes();
			$total    = is_array( $taxes['total'] ?? null ) ? $taxes['total'] : array();
			$subtotal = is_array( $taxes['subtotal'] ?? null ) ? $taxes['subtotal'] : array();

			foreach ( array_unique( array_merge( array_keys( $total ), array_keys( $subtotal ) ) ) as $rate_id ) {
				if ( ! isset( $lookup_rate_ids[ (int) $rate_id ] ) ) {
					continue;
				}

				// Update on the order screen writes '' under every tax line of the order for
				// an item with no tax there. That is no tax entry, not a lookup's $0: it is
				// left as it is, and goes only with its tax line (below).
				if ( '' === ( $total[ $rate_id ] ?? '' ) && '' === ( $subtotal[ $rate_id ] ?? '' ) ) {
					$blank_entries[ (int) $rate_id ][] = $item_id;
					continue;
				}

				if ( ! self::is_zero( $total[ $rate_id ] ?? 0 ) || ! self::is_zero( $subtotal[ $rate_id ] ?? 0 ) ) {
					$rates_with_tax[ (int) $rate_id ] = true;
					continue;
				}

				unset( $total[ $rate_id ], $subtotal[ $rate_id ] );
				$entries_removed[ (int) $rate_id ][] = $item;
				$changed_items[ $item_id ]           = true;
			}//end foreach

			$item_taxes[ $item_id ] = array(
				'total'    => $total,
				'subtotal' => $subtotal,
			);
		}//end foreach

		// A lookup's tax line with no tax on any item, shipping line or fee goes.
		$lines_removed = array();
		foreach ( $lookup_lines as $line_id => $tax_line ) {
			if ( isset( $rates_with_tax[ (int) $tax_line->get_rate_id() ] ) || ! self::is_zero( $tax_line->get_tax_total() ) || ! self::is_zero( $tax_line->get_shipping_tax_total() ) ) {
				continue;
			}

			$lines_removed[ $line_id ] = $tax_line;

			// The order screen's '' entries under it go with it.
			$rate_id = (int) $tax_line->get_rate_id();
			foreach ( $blank_entries[ $rate_id ] ?? array() as $item_id ) {
				unset( $item_taxes[ $item_id ]['total'][ $rate_id ], $item_taxes[ $item_id ]['subtotal'][ $rate_id ] );
				$changed_items[ $item_id ] = true;
			}
		}

		$changed_taxes = array();
		foreach ( array_keys( $changed_items ) as $item_id ) {
			$changed_taxes[ $item_id ] = $taxed_items[ $item_id ] instanceof WC_Order_Item_Product
				? $item_taxes[ $item_id ]
				: array( 'total' => $item_taxes[ $item_id ]['total'] );
		}

		if ( array() === $changed_taxes && array() === $lines_removed ) {
			return $items;
		}

		// Written before anything changes, so that a failure here changes nothing.
		$note = $this->describe( $lines_removed, $entries_removed, $lookup_rate_ids );

		foreach ( $changed_taxes as $item_id => $taxes ) {
			$item                       = $taxed_items[ $item_id ];
			$progress['taxes_before'][] = array(
				'item'  => $item,
				'taxes' => $item->get_taxes(),
			);
			$item->set_taxes( $taxes );

			// Another callback can hand the renewal a copy of the item rather than the
			// subscription's own.
			if ( isset( $items[ $item_id ] ) && $items[ $item_id ] !== $item && is_callable( array( $items[ $item_id ], 'set_taxes' ) ) ) {
				$progress['taxes_before'][] = array(
					'item'  => $items[ $item_id ],
					'taxes' => $items[ $item_id ]->get_taxes(),
				);
				$items[ $item_id ]->set_taxes( $taxes );
			}
		}

		// A deleted item loses its id, so the renewal's items are picked first.
		foreach ( $items as $key => $item ) {
			if ( $item instanceof WC_Order_Item_Tax && isset( $lines_removed[ (int) $item->get_id() ] ) ) {
				unset( $items[ $key ] );
			}
		}

		foreach ( array_keys( $lines_removed ) as $line_id ) {
			$subscription->remove_item( $line_id );
		}

		$subscription->save();
		$progress['saved'] = true;
		$progress['items'] = $items;

		if ( ! $subscription->get_taxes() ) {
			( $this->record_no_tax_charged )( $subscription, $renewal );
		}

		$subscription->add_order_note( $note );

		return $items;
	}

	/**
	 * The subscription's items, shipping lines and fees, by item id.
	 *
	 * @param WC_Order $subscription The subscription.
	 * @return array<int, WC_Order_Item_Product|WC_Order_Item_Shipping|WC_Order_Item_Fee>
	 */
	private function get_taxed_items( WC_Order $subscription ) {
		$taxed_items = array();
		foreach ( $subscription->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item_id => $item ) {
			if ( $item instanceof WC_Order_Item_Product || $item instanceof WC_Order_Item_Shipping || $item instanceof WC_Order_Item_Fee ) {
				$taxed_items[ (int) $item_id ] = $item;
			}
		}

		return $taxed_items;
	}

	/**
	 * The subscription's note: what was removed, and why.
	 *
	 * @param WC_Order_Item_Tax[]           $lines_removed   Tax lines removed.
	 * @param array<int, WC_Order_Item[]>   $entries_removed Items each rate's $0 entry was taken off, by rate id.
	 * @param array<int, WC_Order_Item_Tax> $lookup_rate_ids Tax line of each rate a lookup wrote, by rate id.
	 * @return string
	 */
	private function describe( array $lines_removed, array $entries_removed, array $lookup_rate_ids ) {
		$sentences = array();

		if ( array() !== $lines_removed ) {
			$sentences[] = sprintf(
				/* translators: %s: list of tax lines, such as "City Tax (4.875%), State Tax (4%)". */
				__( 'Removed tax lines that charged no tax from this subscription: %s.', 'woocommerce-services' ),
				// Rows of two tax classes can have the same label and rate: each is named once.
				implode( ', ', array_unique( array_map( array( __CLASS__, 'describe_tax_line' ), $lines_removed ) ) )
			);
		}

		$removed_rate_ids = array();
		foreach ( $lines_removed as $tax_line ) {
			$removed_rate_ids[ (int) $tax_line->get_rate_id() ] = true;
		}

		// One sentence for each tax line as the note names it: rows of two tax classes can
		// have the same label and rate.
		$entry_names = array();
		foreach ( $entries_removed as $rate_id => $entry_items ) {
			// The note already says the whole line went.
			if ( isset( $removed_rate_ids[ $rate_id ] ) ) {
				continue;
			}

			$tax_line = self::describe_tax_line( $lookup_rate_ids[ $rate_id ] );
			foreach ( $entry_items as $item ) {
				$entry_names[ $tax_line ][ spl_object_id( $item ) ] = $item->get_name();
			}
		}

		foreach ( $entry_names as $tax_line => $names ) {
			$sentences[] = sprintf(
				/* translators: 1: a tax line, such as "State Tax (4%)". 2: list of item names. */
				__( 'Removed %1$s from the items it charged no tax on: %2$s.', 'woocommerce-services' ),
				$tax_line,
				implode( ', ', $names )
			);
		}

		$sentences[] = __( 'Earlier tax lookups added these taxes with no amount, and each renewal order copied them. The subscription\'s total does not change, and the orders it already created keep their tax lines.', 'woocommerce-services' );

		return implode( ' ', $sentences );
	}

	/**
	 * A tax line as the note names it: its label, and its rate when it has one.
	 *
	 * @param WC_Order_Item_Tax $tax_line The tax line.
	 * @return string
	 */
	private static function describe_tax_line( WC_Order_Item_Tax $tax_line ) {
		$percent = $tax_line->get_rate_percent();
		if ( null === $percent || '' === $percent ) {
			return $tax_line->get_label();
		}

		return sprintf( '%s (%s%%)', $tax_line->get_label(), wc_format_decimal( $percent, false, true ) );
	}

	/**
	 * Whether a stored tax amount is $0.
	 *
	 * @param mixed $amount Amount, as stored.
	 * @return bool
	 */
	private static function is_zero( $amount ) {
		return is_scalar( $amount ) && 0.0 === (float) $amount;
	}
}
