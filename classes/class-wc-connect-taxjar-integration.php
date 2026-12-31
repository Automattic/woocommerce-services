<?php

use Automattic\WCServices\StoreNotices\StoreNoticesNotifier;
use Automattic\WCServices\Tax\Address;
use Automattic\WCServices\Tax\CustomerAddressValidator;
use Automattic\WCServices\Tax\DamagedRatesNotice;
use Automattic\WCServices\Tax\OrderTaxAddress;
use Automattic\WCServices\Tax\StoreAddressNotice;
use Automattic\WCServices\Tax\StoreAddressVerifier;
use Automattic\WCServices\Tax\SubscriptionTaxLineCorrection;
use Automattic\WCServices\Tax\ProductTaxCodeList;
use Automattic\WCServices\Tax\TaxAreaLookup;
use Automattic\WCServices\Tax\TaxAreaRates;
use Automattic\WCServices\Tax\TaxClassCodeNotice;
use Automattic\WCServices\Tax\UntaxedOrdersNotice;
use Automattic\WooCommerce\Utilities\NumberUtil;

/**
 * Integrates WooCommerce with the TaxJar SmartCalcs API for automated tax calculation.
 */
class WC_Connect_TaxJar_Integration {

	/**
	 * TaxJar API client.
	 *
	 * @var WC_Connect_API_Client
	 */
	public $api_client;

	/**
	 * Logger instance.
	 *
	 * @var WC_Connect_Logger
	 */
	public $logger;

	/**
	 * Shows customer-input errors at checkout. Optional: null when none is passed to the constructor.
	 *
	 * @var StoreNoticesNotifier|null
	 */
	private $notifier;

	/**
	 * WC Connect base URL.
	 *
	 * @var string
	 */
	public $wc_connect_base_url;

	/**
	 * WooCommerce options that are forced to specific values when automated taxes are enabled.
	 *
	 * @var array
	 */
	private $expected_options = array(
		// Users can set either billing or shipping address for tax rates but not shop.
		'woocommerce_tax_based_on'       => 'shipping',
		// Rate calculations assume tax not included.
		'woocommerce_prices_include_tax' => 'no',
		// Use no special handling on shipping taxes, our API handles that.
		'woocommerce_shipping_tax_class' => '',
		// Rates are calculated in the cart assuming tax not included.
		'woocommerce_tax_display_shop'   => 'excl',
		// TaxJar returns one total amount, not line item amounts.
		'woocommerce_tax_display_cart'   => 'excl',
	);

	/**
	 * Cache time.
	 *
	 * @var int
	 */
	private $cache_time;

	/**
	 * Address Validation Cache time.
	 *
	 * @var int
	 */
	private $address_cache_time;

	/**
	 * Error cache time.
	 *
	 * @var int
	 */
	private $error_cache_time;

	/**
	 * How long a failed cart lookup is remembered, in seconds.
	 *
	 * @var int
	 */
	private $failed_lookup_cache_time;

	/**
	 * Tax rate IDs keyed by line item, from the last TaxJar response.
	 *
	 * @var array
	 */
	private $response_rate_ids;

	/**
	 * Line item tax data from the last TaxJar response.
	 *
	 * @var array
	 */
	private $response_line_items;

	/**
	 * The TaxJar line id each cart item was sent as, keyed by cart item key. Set with
	 * $response_rate_ids, so each cart and order line can find its own answer.
	 *
	 * @var array<string, string>
	 */
	private $response_cart_item_keys = array();

	/**
	 * How many totals of WC()->cart are running. Another cart totalled during one, like
	 * each recurring cart WooCommerce Subscriptions totals, gives the main cart's answers
	 * back once it is done.
	 *
	 * @var int
	 */
	private $main_cart_total_depth = 0;

	/**
	 * The cart item each order item was created from at checkout, keyed by
	 * spl_object_id() of the order item. Only set in the request that creates the
	 * items: an order item loaded from the database carries no cart item key.
	 *
	 * @var array<int, string>
	 */
	private $order_item_cart_item_keys = array();

	/**
	 * Rate ids TaxJar returned for an admin recalculation, keyed by order id, then by
	 * order item id. Kept apart from $response_rate_ids, which other code reads as
	 * "this request is the cart flow". Each entry is used once, see
	 * take_admin_recalculation_rate_ids().
	 *
	 * @var array<int, array<int, array{rate_ids: int[], line: object|null}>>
	 */
	private $admin_recalculation_rate_ids = array();

	/**
	 * What the cart's lookup said about shipping, see get_shipping_answer().
	 *
	 * @var array{address: string[], rates: array}|null
	 */
	private $response_shipping_answer = null;

	/**
	 * What an admin recalculation's lookup said about shipping, by order id and then
	 * shipping item id. Kept apart for the same reason as $admin_recalculation_rate_ids.
	 *
	 * @var array<int, array<int, array{address: string[], rates: array}>>
	 */
	private $admin_recalculation_shipping_answers = array();

	/**
	 * Tax snapshots captured before an out-of-cart recalculation, keyed by order id,
	 * so they can be restored after WC recalculates the order totals.
	 *
	 * @var array
	 */
	private $pre_recalculation_tax_snapshots = array();

	/**
	 * Orders WooCommerce is calculating the taxes of in calculate_taxes(), by order id
	 * (0 for a new order not saved yet), for split_negative_fees_by_charged_taxes(). The
	 * order object itself: its items hold the taxes just calculated, which the saved
	 * order does not have yet.
	 *
	 * @var array<int, WC_Order>
	 */
	private $orders_calculating_taxes = array();

	/**
	 * The cart whose fees WooCommerce is totalling, for
	 * split_cart_negative_fee_by_charged_taxes(). Its items and shipping are taxed by then.
	 *
	 * @var WC_Cart|null
	 */
	private $cart_calculating_fees = null;

	/**
	 * The fees WooCommerce has taxed so far in the cart total, as WC_Cart_Totals holds
	 * them, by spl_object_id(), for split_cart_negative_fee_by_charged_taxes().
	 *
	 * @var object[]
	 */
	private $cart_fees_taxed = array();

	/**
	 * The taxes split_cart_negative_fee_by_charged_taxes() last gave each discount fee in
	 * the cart total, in cents, by the key of $cart_fees_taxed. False for a discount whose
	 * taxes changed after a split: it is left alone for the rest of that total.
	 *
	 * @var array<int, array|false>
	 */
	private $cart_fees_split = array();

	/**
	 * The taxes split_negative_fees_by_charged_taxes() last gave each discount fee of an
	 * order WooCommerce is calculating the taxes of, as the fee's get_taxes( 'edit' ) returns
	 * them, by spl_object_id() of the fee, by order id (as $orders_calculating_taxes). False
	 * for a discount whose taxes changed after a split: it is left alone for the rest of that
	 * calculation.
	 *
	 * @var array<int, array<int, array|false>>
	 */
	private $order_fees_split = array();

	/**
	 * Taxes of orders whose tax is locked as they were before the admin saved their
	 * items, keyed by order id. Taken on every such save (Recalculate, Update and any
	 * other request that saves the items), because the save rebuilds the tax lines from
	 * the items' tax and the rate table, with their rounding. Used once the items are
	 * saved, see keep_charged_tax_after_saving_order_items().
	 *
	 * @var array
	 */
	private $pre_save_tax_snapshots = array();

	/**
	 * Edits of locked orders saved by the order screen's Update button whose note waits
	 * for the address to be saved too, keyed by order id: 'snapshot' and 'now', as
	 * keep_charged_order_tax() has them. See note_order_screen_tax_edit().
	 *
	 * @var array
	 */
	private $order_screen_tax_edits = array();

	/**
	 * Taxable amounts, tax class and tax status of order items as they were before an
	 * in-request save changed them, keyed by item id. The REST API saves an edited item
	 * before it recalculates the order, so this is the only place the old values are
	 * visible.
	 *
	 * @var array
	 */
	private $order_item_base_before_save = array();

	/**
	 * Billing and shipping addresses of orders as they were before an in-request save
	 * changed them, keyed by order id. Code that saves an order before recalculating it
	 * would otherwise leave no trace of the old address.
	 *
	 * @var array
	 */
	private $order_address_before_save = array();

	/**
	 * The location WooCommerce taxed each order item for in this recalculation, keyed by
	 * spl_object_id(), as it passed it to the item's after-calculate-taxes hook. Only kept
	 * for orders being preserved, so the hook can run again on the tax set here.
	 *
	 * @var array<int, array>
	 */
	private $order_item_tax_locations = array();

	/**
	 * Line items, fees and shipping lines taken off an order in this request, keyed by
	 * order id and item id, as they were saved. Code that removes an item and saves the
	 * order before recalculating it leaves no saved copy to compare with otherwise.
	 *
	 * @var array<int, array<int, WC_Order_Item>>
	 */
	private $order_items_removed_in_request = array();

	/**
	 * Shipping method ids of shipping lines as they were before an in-request save
	 * changed them, keyed by item id. Switching between local pickup and delivery moves
	 * the address the order is taxed on without touching an address field.
	 *
	 * @var array<int, string>
	 */
	private $order_shipping_method_before_save = array();

	/**
	 * Order items being created, like $orders_created_in_request. WC_Order::add_product()
	 * saves the item at once, so it is already saved when the order is recalculated.
	 *
	 * @var array{objects: array<int, bool>, ids: array<int, bool>}
	 */
	private $order_items_created_in_request = array(
		'objects' => array(),
		'ids'     => array(),
	);

	/**
	 * Orders being created: spl_object_id() of each order object saved without an id,
	 * then the id it was given. A new order had no earlier address its tax was based on.
	 *
	 * @var array{objects: array<int, bool>, ids: array<int, bool>}
	 */
	private $orders_created_in_request = array(
		'objects' => array(),
		'ids'     => array(),
	);

	/**
	 * Whether the store displays taxes itemized.
	 *
	 * @var bool
	 */
	private $is_itemized_tax_display;

	/**
	 * Backend tax classes.
	 *
	 * @var array
	 */
	private $backend_tax_classes;

	/**
	 * Line items WooCommerce will not apply item tax to.
	 *
	 * Recorded while the TaxJar request is built and read back when the response is
	 * turned into tax rate rows, so both halves share a single taxability decision
	 * instead of each re-deriving one. Keyed by TaxJar line item id, values unused.
	 *
	 * @var array<string, bool>
	 */
	private $non_taxable_line_items = array();

	/**
	 * Highest rate a line item answered for each rate row, by what identifies the row,
	 * since the current cart or order lookup began. See get_rate_to_store() and
	 * reset_rate_row_memory().
	 *
	 * @var float[]
	 */
	private $highest_rates_stored = array();

	/**
	 * Last rate shipping answered for each rate row, by what identifies the row, since
	 * the current cart or order lookup began. See get_rate_to_store() and
	 * reset_rate_row_memory().
	 *
	 * @var float[]
	 */
	private $shipping_rates_stored = array();

	/**
	 * Ids of the rate rows TaxJar's answers were stored under in this request, as keys.
	 * False for a row whose rate an overridden rate replaced in the last answer: the row
	 * stays for the address's other customers. See drop_untaxed_shipping_taxes().
	 *
	 * @var array<int, bool>
	 */
	private $rate_ids_written_in_request = array();

	/**
	 * Orders a TaxJar answer was applied to in this request, by order id. See
	 * record_no_tax_charged().
	 *
	 * @var array<int, true>
	 */
	private $orders_answered_in_request = array();

	/**
	 * Orders TaxJar is to be asked about in this request, by order id, also when it is
	 * not asked because the order has nothing to send. See override_order_item_taxes().
	 *
	 * @var array<int, true>
	 */
	private $orders_looked_up_in_request = array();

	/**
	 * Orders whose latest lookup in this request got no answer from the tax service, by
	 * order id. An answer earlier in the request then does not remove the order's mark.
	 * See mark_unanswered_lookup().
	 *
	 * @var array<int, true>
	 */
	private $orders_unanswered_in_request = array();

	/**
	 * Orders being looked up before their customer pays, by order id. A lookup that
	 * fails adds no note of its own then: the caller adds its own. See
	 * look_up_unanswered_order().
	 *
	 * @var array<int, true>
	 */
	private $quiet_order_lookups = array();

	/**
	 * Orders whose last lookup got no answer, being recalculated now to ask TaxJar again,
	 * by order id. See look_up_unanswered_order(). Their recalculation asks whatever
	 * request it runs in: an AJAX request, such as the Action Scheduler's async runner
	 * creating a renewal (see should_preserve_order_taxes()), or the Store API's route
	 * that pays for an order (see complete_order_tax_snapshot()).
	 *
	 * @var array<int, true>
	 */
	private $orders_asked_again = array();

	/**
	 * How the lookup of each order recalculated in this request went, by order id, for
	 * look_up_unanswered_order(): 'answered' (or nothing to ask), 'unanswered' (the tax
	 * service did not answer), 'not_looked_up' (the order is not looked up), or what
	 * lookup_order_taxes() returned when the address was refused (see
	 * restore_order_taxes_after_recalculation()).
	 *
	 * @var array<int, string|false>
	 */
	private $order_lookup_outcomes = array();

	/**
	 * The total of each order that waits for a lookup before its customer pays, as the
	 * order had it before its first recalculation in this request, by order id: what its
	 * payment page showed the customer. The Store API's route that pays for an order
	 * recalculates it before the lookup, which can already change the total. See
	 * remember_total_before_payment() and ask_again_before_payment().
	 *
	 * @var array<int, string>
	 */
	private $order_totals_before_payment = array();

	/**
	 * The tax of each order that waits for a lookup before its customer pays, items and
	 * shipping, as the order had it before its first recalculation in this request, by
	 * order id. Taken with $order_totals_before_payment. See
	 * remember_tax_before_saved_rates().
	 *
	 * @var array<int, float>
	 */
	private $order_taxes_before_payment = array();

	/**
	 * The route of the Store API request that last checked out or paid for each order, by
	 * order id. See remember_store_api_order_route() and is_store_api_order_payment().
	 *
	 * @var array<int, string>
	 */
	private $store_api_order_routes = array();

	/**
	 * The outermost REST request being handled now: a batch request, not the requests in
	 * it. See start_rest_request().
	 *
	 * @var WP_REST_Request|null
	 */
	private $outer_rest_request = null;

	/**
	 * Orders whose payment through the Store API was stopped in $outer_rest_request
	 * because their total changed, by order id. See look_up_order_before_store_api_payment().
	 *
	 * @var array<int, true>
	 */
	private $store_api_payments_stopped = array();

	/**
	 * How the last lookup of each WooCommerce Subscriptions recurring cart went in this
	 * request, by recurring cart key: 'answered', 'unanswered' (the tax service did not
	 * answer) or 'none' (not looked up, or an answer about the address). Subscriptions
	 * creates each subscription from a copy of its recurring cart, so the key is what
	 * ties them. See record_subscription_lookup_at_checkout().
	 *
	 * @var array<string, string>
	 */
	private $recurring_cart_lookups = array();

	/**
	 * Order items a cart's TaxJar answer was applied to in this request, by
	 * spl_object_id(). Checkout taxes a new order's items before the order is saved,
	 * so they have no order id yet. See order_was_answered().
	 *
	 * @var array<int, true>
	 */
	private $order_items_answered_in_request = array();

	/**
	 * Order meta set when TaxJar answered for an order and taxed none of it. Such an order
	 * has no tax lines, and a recalculation that changes nothing keeps it at no tax. When a
	 * lookup gets no answer, the lines TaxJar answered for keep no tax, and what was added
	 * or raised since is taxed at the store's saved rates: the record then stays beside
	 * that tax until TaxJar answers, the merchant changes the tax, or the order is locked.
	 * See record_no_tax_charged().
	 */
	private const NO_TAX_CHARGED_META_KEY = '_wc_connect_taxjar_no_tax_charged';

	/**
	 * Order meta set when the tax service did not answer a lookup of an order's tax: at
	 * checkout, on Recalculate, or when the order was edited. Also when a Recalculate it
	 * refused, or an order screen edit without a lookup, kept the tax or left a line with
	 * none for want of any rate (see note_recalculation()). The right tax
	 * is still unknown, so while the order is not locked (see order_tax_is_locked()) its
	 * next recalculation asks again (see order_needs_tax_lookup()), the order screen
	 * shows "Tax not calculated" (see show_tax_not_calculated()), and the order is looked
	 * up again before its customer pays through its payment link (see
	 * look_up_order_before_payment()). A locked order keeps the tax it was charged. Holds
	 * the order's id, so a copy on another order, as Subscriptions makes on a renewal,
	 * does not count. Removed once a lookup for the order is answered, or refuses the
	 * order's address (see restore_order_taxes_after_recalculation()). Also set when an
	 * order locked only by a refund kept its tax through an edit (see
	 * TAX_KEPT_FOR_REFUND_META_KEY).
	 */
	private const LOOKUP_UNANSWERED_META_KEY = '_wc_connect_taxjar_lookup_unanswered';

	/**
	 * Order meta set, with LOOKUP_UNANSWERED_META_KEY, when an order that is locked only
	 * because it has a refund (no payment date, no fulfilled shipment) kept the tax it
	 * was charged through an edit that changed something its tax is based on. Its tax
	 * may no longer match its items. While the refund stays, the order is locked and
	 * nothing is asked. If the merchant deletes the order's only refund, the order is not
	 * locked, and like an order whose lookup got no answer it is looked up again on its
	 * next recalculation and before its customer pays through its payment link. The
	 * order screen then shows "Tax not calculated" with a tip that says why (see
	 * show_tax_not_calculated()). Holds the order's id. Removed with
	 * LOOKUP_UNANSWERED_META_KEY, and when a lookup of the order gets no answer: the tip
	 * then says that (see mark_unanswered_lookup()). See mark_tax_kept_for_refund().
	 */
	private const TAX_KEPT_FOR_REFUND_META_KEY = '_wc_connect_taxjar_tax_kept_for_refund';

	/**
	 * Order meta that keeps the tax an order whose last lookup got no answer had before
	 * the store's saved rates changed it with no note: a payment page view, or a payment
	 * or Store API payment that was stopped, while the tax service still did not answer,
	 * or an edit of an order with no tax lines (through the REST API, for example) whose
	 * note says only that the tax could not be calculated.
	 * The "Tax recalculated" note of the lookup that is answered then starts from it (see
	 * apply_looked_up_order_taxes()). Holds the order's id and the tax, so a copy on
	 * another order does not count. Removed with LOOKUP_UNANSWERED_META_KEY, and when a
	 * note says what the order's recorded rates moved its tax to, or the tax a payment
	 * went ahead with (see restart_tax_before_saved_rates()).
	 */
	private const TAX_BEFORE_SAVED_RATES_META_KEY = '_wc_connect_taxjar_tax_before_saved_rates';

	/**
	 * Start of the name of the transient that remembers, for a minute, that the lookup of
	 * an order on its payment page, or when its customer paid, got no answer. The order id
	 * follows. While it is set, the order's payment page asks nothing (see
	 * look_up_order_on_pay_page()), as a cart step skips a cart lookup that failed (see
	 * is_failed_lookup_remembered()). Named like those, which start with failed_tj_tax_.
	 */
	private const PAY_PAGE_LOOKUP_FAILED_TRANSIENT = 'failed_tj_tax_order_';

	/**
	 * The US taxes in TaxJar's answers, in the order their rows are saved: City at
	 * priority 1, County at 2, Special at 3 and State at 4. See get_answered_rates().
	 */
	private const US_RATE_ORDER = array( 'city_tax_rate', 'county_tax_rate', 'special_tax_rate', 'state_sales_tax_rate' );

	/**
	 * The tax class each order line item was sent to TaxJar in.
	 *
	 * Recorded while the TaxJar request for an order is built and read back when the
	 * response is turned into tax rate rows, so the answer is written to the class it
	 * is about. An order line keeps the class it was added in, which is not always its
	 * product's class today. A cart line's class is its product's, so the cart records
	 * none. Keyed by TaxJar line item id.
	 *
	 * @var array<string, string>
	 */
	private $line_item_tax_classes = array();

	/**
	 * The user who sent the current admin request, recorded on admin_init.
	 *
	 * Phone order plugins can log in as the customer before they total the cart, so the
	 * admin AJAX opt-in checks this user instead of the current one. Null until recorded.
	 *
	 * @var int|null
	 */
	private $admin_ajax_user_id = null;

	/**
	 * Lookups that failed in this request without an answer that is cached.
	 *
	 * A server error, a rate limit or a timeout is not cached, so a cart totalled
	 * several times in one request would ask TaxJar again each time. Keyed by cache
	 * key, values are what smartcalcs_request() returned. Kept for this request only,
	 * so the next request asks again. The lookup before a payment clears it (see
	 * ask_again_before_payment()).
	 *
	 * @var array<string, mixed>
	 */
	private $failed_lookups_in_request = array();

	/**
	 * Whether the lookups running now are for a cart, so a shopper is waiting on them.
	 *
	 * @var bool
	 */
	private $is_cart_lookup = false;

	/**
	 * Checks the customer's address with TaxJar before a lookup. Null until first used,
	 * false when its class is not loaded.
	 *
	 * @var CustomerAddressValidator|false|null
	 */
	private $customer_address_validator = null;

	/**
	 * The order the lookups running now are for, so the checked address it keeps is used.
	 *
	 * @var WC_Order|null
	 */
	private $tax_address_order = null;

	/**
	 * The body calculate_tax() sent to TaxJar, while it runs maybe_override_taxjar_tax().
	 *
	 * The override filter's third argument holds the address as typed; this is its fourth.
	 * It is passed this way so calculate_tax() still calls the public method, which
	 * subclasses can override, with its two arguments. maybe_override_taxjar_tax() clears it
	 * only while the filter runs, so a direct call from a filter callback uses its own body,
	 * and a subclass that calls the parent more than once gets the sent body each time.
	 *
	 * @var array|null
	 */
	private $override_sent_body = null;

	/**
	 * Whether the lookups running now are for an order's payment page, so a customer is
	 * waiting on them as on a cart step. See look_up_order_on_pay_page().
	 *
	 * @var bool
	 */
	private $is_pay_page_lookup = false;

	/**
	 * How many lookups in this request got no answer from the tax service.
	 *
	 * Counted by calculate_tax(): a request that failed or timed out, an answer other
	 * than 200, 400 or 404, a failure remembered from earlier, or a 200 that could not
	 * be read. A 400 or 404 is an answer about the address, and is not counted. Callers
	 * compare it before and after their lookup.
	 *
	 * @var int
	 */
	private $unanswered_lookups = 0;

	/**
	 * How many lookups in this request the tax service refused with a 400 or 404, sent now
	 * or cached. Not a request our own validation stopped. Compared like
	 * $unanswered_lookups.
	 *
	 * @var int
	 */
	private $refused_lookups = 0;

	/**
	 * Whether the main cart's last lookup in this request got no answer.
	 *
	 * Reset before every total of the main cart. Read when an order is created from it.
	 *
	 * @var bool
	 */
	private $main_cart_lookup_unanswered = false;

	/**
	 * Orders whose Recalculate lookup got no answer, or was refused, by order id.
	 * 'looked_up' until WooCommerce starts calculating their taxes, then 'calculating'.
	 *
	 * @var array<int, string>
	 */
	private $unanswered_recalculations = array();

	/**
	 * The taxes of orders in $unanswered_recalculations as they were before Recalculate,
	 * by order id. See note_recalculation().
	 *
	 * Taken before WooCommerce saves the posted items. 'address_before' is added then
	 * (see find_recalculated_address_change()), and 'base_changes' once WooCommerce
	 * starts calculating the taxes (see start_unanswered_recalculation()). 'lookup' is
	 * 'unanswered', 'refused' (a 400 or 404) or 'not_asked'. With 'only_if_kept', for a
	 * refusal or an edit of ORDER_SCREEN_EDIT_ACTIONS, the order is changed only when its
	 * tax is kept or a line got none for want of any rate (see note_recalculation()).
	 *
	 * @var array<int, array>
	 */
	private $unanswered_recalculation_snapshots = array();

	/**
	 * Lines the order screen's Add item(s) added in an earlier request, since the order's
	 * tax was last calculated, by order id and item id, while a Recalculate whose lookup
	 * got no answer works out what changed (see TAX_BASE_EDITS_META_KEY).
	 *
	 * @var array<int, array<int, true>>
	 */
	private $order_items_added_since_tax = array();

	/**
	 * Tax classes Recalculate moves an order's lines to, by order id, then line id: each
	 * line's product's own current class. Found before the lookup, which asks about the lines
	 * in these classes, and applied once WooCommerce has saved the order screen's form.
	 * See find_recalculate_tax_class_moves().
	 *
	 * @var array<int, array<int, string>>
	 */
	private $recalculate_tax_class_moves = array();

	/**
	 * What Recalculate's note says about the lines it moved to their product's tax class,
	 * by order id, then line id. Written with the rest of the recalculation's note, see
	 * note_recalculation().
	 *
	 * @var array<int, array<int, string>>
	 */
	private $recalculate_tax_class_notes = array();

	/**
	 * The line Recalculate is moving to its product's tax class while it saves it. See
	 * move_recalculated_lines_to_product_tax_class().
	 *
	 * @var int|null
	 */
	private $recalculate_moving_item_id = null;

	/**
	 * Orders noted in this request as having no tax because the lookup got no answer, by order id.
	 *
	 * The order also gets UNTAXED_ORDER_NOTED_META, which a later request reads.
	 *
	 * @var array<int, true>
	 */
	private $untaxed_orders_noted = array();

	/**
	 * The admin notice that lists those orders. Null when its class could not be loaded.
	 *
	 * @var UntaxedOrdersNotice|null
	 */
	private $untaxed_orders_notice = null;

	/**
	 * Words in rate row names, translated into the site's language, by site locale.
	 *
	 * Filled only by a request that had to switch to the site's language to build them.
	 *
	 * @var array<string, array{tax: string, nullified: string}>
	 */
	private static $rate_name_words = array();

	/**
	 * Tracks instance.
	 *
	 * @var WC_Connect_Tracks
	 */
	protected $tracks;

	const PROXY_PATH               = 'taxjar/v2';
	const OPTION_NAME              = 'wc_connect_taxes_enabled';
	const SETUP_WIZARD_OPTION_NAME = 'woocommerce_setup_automated_taxes';

	/**
	 * WC_Connect_Options name of the note that automated taxes were turned on before the Terms
	 * of Service were accepted, so the rates still need their backup. It is an option of its own
	 * (wc_connect_automated_taxes_backup_pending), autoloaded while it exists. Its value is 0
	 * before the first try. After a backup that could not be written, it is an array: failed_at,
	 * the time of the last try, and max_rate_id, the highest tax rate ID at the first failed try.
	 */
	const BACKUP_PENDING_OPTION_NAME = 'automated_taxes_backup_pending';

	/**
	 * Whether this request leaves the backup of rates to a later request: rates turned on before
	 * the terms were accepted, and rates turned on during this request by the settings page, the
	 * REST settings API or the old setup wizard's choice. Set on the request that accepts the
	 * terms.
	 *
	 * @var bool
	 */
	private $defer_backup_turned_on_before_tos = false;

	/**
	 * Whether this request holds the database lock of the backup of rates.
	 *
	 * @var bool
	 */
	private $holds_backup_lock = false;

	/**
	 * Returned by lookup_order_taxes() when it failed because the order's address
	 * cannot be sent to TaxJar, as opposed to TaxJar failing to answer.
	 */
	private const ORDER_TAX_LOOKUP_BAD_ADDRESS = 'bad_address';

	/**
	 * Time limit in seconds for a cart lookup. A shopper is waiting on it, and each
	 * checkout step can wait this long. A view of an order's payment page uses it too.
	 * Placing the order, paying for an order and other order lookups keep the API
	 * client's limit.
	 *
	 * @var int
	 */
	private const CART_LOOKUP_TIMEOUT = 10;

	/**
	 * Returned by lookup_order_taxes() when it failed because the store's own address
	 * cannot be sent to TaxJar.
	 */
	private const ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS = 'bad_store_address';

	/**
	 * Order item props an item's tax depends on: the amounts it is taxed on, and the
	 * tax class and status that decide which rates apply.
	 */
	private const ORDER_ITEM_TAX_BASE_PROPS = array( 'total', 'subtotal', 'tax_class', 'tax_status' );

	/**
	 * Hidden order item meta: the line was added from the order screen to an order whose
	 * tax is locked, and no recalculation has noted it yet. See
	 * remember_items_added_after_tax_charged().
	 */
	private const ADDED_AFTER_TAX_CHARGED_META = '_wc_connect_added_after_tax_charged';

	/**
	 * Hidden order item meta: the tax class a line's tax belongs to, when a save changed
	 * the line's class and nothing taxed the line again. That is code that calls
	 * set_product() or set_tax_class() and saves without recalculating, or an edit of an
	 * order whose tax is locked, which keeps the tax it was charged. The line's tax and
	 * the rates it carries are then still those of this class, not of the line's own.
	 * See remember_order_item_taxed_tax_class(). Removed once the line is taxed again.
	 */
	private const TAXED_TAX_CLASS_META = '_wc_connect_taxed_tax_class';

	/**
	 * Hidden order item meta: where a line's tax class came from, written when the line
	 * is added and whenever a save changes its class or its product. An array with
	 * 'product_tax_class', its product's own class then (see get_product_own_tax_class()),
	 * and 'copied', whether the line's class was that class. A line whose class a
	 * per-customer woocommerce_product_get_tax_class filter gave at checkout, or that a
	 * REST request or code set on purpose, was not copied. Recalculate moves only a line
	 * that still has its copied class to its product's class, once that class changed
	 * (see find_recalculate_tax_class_moves()). A line saved before this was written has
	 * none, and keeps its class.
	 */
	private const TAX_CLASS_ORIGIN_META = '_wc_connect_tax_class_origin';

	/**
	 * Hidden order meta: the order has the note that it got no tax because the tax service
	 * did not answer, and has had no tax since. A checkout resumed or retried for the same
	 * order, or a Recalculate in the same outage, adds no second note. Taken off when the
	 * order gets tax (see forget_untaxed_order_noted()), so a later outage notes it again.
	 *
	 * Its value is the order's id. Code that copies an order's meta to another order, as
	 * WooCommerce Subscriptions does to a subscription and its renewals, copies the mark
	 * with it, and the copy must not count as noted.
	 */
	private const UNTAXED_ORDER_NOTED_META = '_wc_connect_untaxed_order_noted';

	/**
	 * Hidden order meta: what the order screen's Add item(s), Save and Update changed on an
	 * order that is not locked since its tax was last calculated. Each of them is its own
	 * request and recalculates nothing, so a later Recalculate cannot tell the change from
	 * what it posts. A Recalculate whose lookup gets no answer reads it (see
	 * keep_tax_after_unanswered_recalculation()). It is taken off once the order's tax
	 * follows what the order holds: after that Recalculate (see
	 * forget_order_tax_base_edits()), after any calculation the tax service answered (see
	 * forget_answered_order_tax_base_edits()), and once the order is paid or shipped (see
	 * forget_locked_order_tax_base_edits()).
	 * A calculation that keeps the tax as it was, such as a REST edit that changes nothing
	 * the tax is based on, or one whose lookup gets no answer, leaves it. Only kept for an
	 * order with tax lines or the "no tax charged" record: other orders have no tax to keep.
	 *
	 * On an order with that record, a REST or app edit whose lookup gets no answer writes
	 * 'answered': 'items', 'added' and 'address' as below, but since TaxJar answered (see
	 * update_answered_tax_base()), and 'taxes', the tax that edit left on each line and tax
	 * row. While the order still has that tax, the lines TaxJar answered for stay untaxed.
	 * Once the order screen changed the tax or a line, it is the merchant's: see
	 * get_answered_tax_base(). An order without 'answered' is read as before. A REST or app
	 * edit that leaves nothing to ask about, as one that takes off the only item, is stored
	 * as an order screen edit is, also while the tax service works.
	 *
	 * An array: 'order_id', so a copy on another order does not count; 'items', the tax
	 * base each changed line was taxed on (see get_order_item_tax_base()), by item id;
	 * 'added', the ids of lines added; 'address', the taxable address tuple the order was
	 * taxed at, once Update changed the address or Save or Update changed the shipping
	 * method to or from local pickup, which taxes the order at the store address.
	 */
	private const TAX_BASE_EDITS_META_KEY = '_wc_connect_taxjar_tax_base_edits';

	/**
	 * The order screen's AJAX actions, besides Recalculate, in which WooCommerce calculates
	 * an order's tax from the store's saved rates. No lookup is made for them, except when
	 * a line was being edited and is saved with them.
	 */
	private const ORDER_SCREEN_EDIT_ACTIONS = array( 'remove_order_item', 'add_order_item', 'add_order_fee', 'add_coupon_discount', 'remove_order_coupon' );

	/**
	 * Hidden order meta: a Recalculate whose lookup got no answer, or was refused, kept
	 * the order's tax and said so in a note. A later Recalculate in the same outage that
	 * changes nothing adds no second note. Holds the order's id, so a copy on another
	 * order does not count. Taken off with LOOKUP_UNANSWERED_META_KEY, by an answer, or
	 * by an order screen edit that kept the tax of a changed order without a lookup.
	 */
	private const KEPT_TAX_NOTED_META_KEY = '_wc_connect_taxjar_kept_tax_noted';

	/**
	 * Option that tells the rate rows saved before a 0% answer stopped changing a row
	 * (WOOTAX-416) from the rows saved since, see get_old_rule_rows().
	 *
	 * `max_id` is the highest rate id when the first lookup ran with this rule, `done`
	 * the ids of the older rows a lookup has rewritten since.
	 */
	private const OLD_RULE_ROWS_OPTION = 'wc_connect_taxes_rows_saved_before_zero_rate_rule';

	/**
	 * The rows saved before the WOOTAX-416 rule, see get_old_rule_rows(). Loaded on first use.
	 *
	 * @var array{max_id: int, done: array<int, true>}|null
	 */
	private $old_rule_rows = null;

	/**
	 * Rows saved before the WOOTAX-416 rule that the current lookup answered at 0%, by id.
	 *
	 * @var array<int, true>
	 */
	private $old_rows_answered_zero = array();

	/**
	 * Rows saved before the WOOTAX-416 rule that the current lookup wrote above 0%, by id.
	 *
	 * @var array<int, true>
	 */
	private $old_rows_rewritten = array();

	/**
	 * Whether the line (or shipping) whose rates are being stored is taxed by the state, see
	 * store_answered_rate(). Only such a line's 0% answers give rows saved before the
	 * WOOTAX-416 rule the old rule.
	 *
	 * @var bool
	 */
	private $old_rule_line_taxed_by_state = false;

	/**
	 * Location key that carries the tax area label a lookup saves its rates at. Set by
	 * with_tax_area() only, read by get_rate_table_address().
	 */
	private const TAX_AREA_LOCATION_KEY = 'tax_area';

	/**
	 * Option that records a tax area merge stopped part way: TaxAreaRates::MERGE_RUN_OPTION.
	 * Named here too, so clearing the rates drops it also on a request served mid-update that
	 * does not load TaxAreaRates (see has_tax_area_classes()). The run lists rate IDs, and the
	 * IDs start over after the table is emptied.
	 */
	private const TAX_AREA_MERGE_RUN_OPTION = 'wc_connect_tax_area_merge_run';

	/**
	 * Where typed addresses are matched to their tax area. Built on first use.
	 *
	 * @var TaxAreaLookup|null
	 */
	private $tax_area_lookup = null;

	/**
	 * The store address and nexus the current lookup is made from, see get_lookup_origin().
	 *
	 * @var string
	 */
	private $lookup_origin = '';

	/**
	 * Whether add_tax_area_rates() is reading the rate table, so it does not run again
	 * for its own reads.
	 *
	 * @var bool
	 */
	private $adding_tax_area_rates = false;

	/**
	 * The tax area set the current lookup saves its rows at, from with_tax_area() until
	 * they are saved. Its own reads of the set keep the set's rows, see add_tax_area_rates().
	 * Static: the instance hooked to woocommerce_find_rates need not be the one saving.
	 *
	 * @var string|null
	 */
	private static $saving_tax_area_set = null;

	/**
	 * WooCommerce's after-calculate-taxes hook for each order item type.
	 */
	private const ORDER_ITEM_TAX_HOOKS = array(
		'line_item' => 'woocommerce_order_item_after_calculate_taxes',
		'fee'       => 'woocommerce_order_item_fee_after_calculate_taxes',
		'shipping'  => 'woocommerce_order_item_shipping_after_calculate_taxes',
	);

	/**
	 * The taxes in TaxJar's answers a lookup writes a rate row for, as TaxJar names them
	 * without "_tax_rate". See generate_itemized_tax_rate_name().
	 */
	private const LOOKUP_RATE_COMPONENTS = array( 'city', 'county', 'special', 'state_sales', 'state', 'country', 'gst', 'pst', 'qst' );

	/**
	 * The last word a rate row's name can have: "Tax" and its translations.
	 *
	 * Up to 3.7.4 it was in the language of the request that saved the row. These are the
	 * translations on WordPress.org and in this plugin's own translation files.
	 * See get_old_row_names().
	 */
	private const OLD_TAX_WORDS = array( 'Tax', 'Impuesto', 'Belasting', 'Daň', 'Порез', 'Impostos', 'مالیات', 'Moms', 'Налоги' );

	/**
	 * What a 0% row's name can end with, in the languages it is translated to on WordPress.org.
	 *
	 * Up to 3.7.4 it was in the language of the request that saved the row, as with
	 * OLD_TAX_WORDS. See is_nullified_rate().
	 */
	private const OLD_NULLIFIED_LABELS = array(
		'Manual Rate Nullified (Automated Taxes)',
		'Ruční sazba zrušena (automatické daně)',
		'Tipo manual anulado (impuestos automatizados)',
		'Taxa manual anulada (impostos automatizados)',
		'Handmatige waardering ongeldig gemaakt (geautomatiseerde belastingen)',
		'Ручна стопа поништена (аутоматски порези)',
	);

	/**
	 * WCS TaxJar integration constructor.
	 *
	 * @param WC_Connect_API_Client     $api_client          TaxJar API client.
	 * @param WC_Connect_Logger         $logger              Logger.
	 * @param string                    $wc_connect_base_url WC Connect base URL.
	 * @param WC_Connect_Tracks         $tracks              Tracks.
	 * @param StoreNoticesNotifier|null $notifier            Notifier.
	 */
	public function __construct(
		WC_Connect_API_Client $api_client,
		WC_Connect_Logger $logger,
		$wc_connect_base_url,
		WC_Connect_Tracks $tracks,
		?StoreNoticesNotifier $notifier = null
	) {
		$this->api_client          = $api_client;
		$this->logger              = $logger;
		$this->wc_connect_base_url = $wc_connect_base_url;
		$this->notifier            = $notifier;
		$this->tracks              = $tracks;

		// Cache rates for 1 hour.
		$this->cache_time = HOUR_IN_SECONDS;

		// Cache address validation errors for 1 year.
		$this->address_cache_time = YEAR_IN_SECONDS;

		// Cache error response for 5 minutes.
		$this->error_cache_time = MINUTE_IN_SECONDS * 5;

		// Remember a failed cart lookup, or a failed lookup of an order on its payment page, for 1 minute.
		$this->failed_lookup_cache_time = MINUTE_IN_SECONDS;

		$this->is_itemized_tax_display = ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) );
	}

	/**
	 * Generates an itemized tax rate name based on the provided tax rate and country.
	 *
	 * @param string $taxjar_rate_name The tax rate name from TaxJar, typically including '_tax_rate'.
	 * @param string $to_country       The destination country for the tax calculation.
	 * @param array  $jurisdictions    Tax jurisdictions.
	 *
	 * @return string The formatted tax rate name, in the site's language.
	 */
	private static function generate_itemized_tax_rate_name( string $taxjar_rate_name, string $to_country, array $jurisdictions ) {
		// Normalize the base key by stripping the trailing "_tax_rate" and converting underscores to spaces.
		$base_key   = str_replace( '_tax_rate', '', $taxjar_rate_name );
		$label_core = ucwords( str_replace( '_', ' ', $base_key ) );
		$rate_name  = $label_core . ' ' . self::get_rate_name_words()['tax'];

		// Handle VAT countries where country-level tax should be labeled as VAT.
		$is_vat_country = false;
		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && method_exists( WC()->countries, 'get_vat_countries' ) ) {
			$is_vat_country = in_array( $to_country, WC()->countries->get_vat_countries(), true );
		}

		if ( 'country' === $base_key && $is_vat_country ) {
			return 'VAT';
		}

		// Default, country-agnostic formatting for non‑US destinations.
		if ( 'US' !== $to_country ) {
			// Preserve previous behavior of uppercasing for non‑US.
			return strtoupper( $rate_name );
		}

		// United States specific naming enhancements.
		$county       = isset( $jurisdictions['county'] ) ? trim( (string) $jurisdictions['county'] ) : '';
		$city         = isset( $jurisdictions['city'] ) ? trim( (string) $jurisdictions['city'] ) : '';
		$jurisdiction = trim( $county . ' ' . $city );

		return ( '' !== $jurisdiction ? $jurisdiction . ' : ' : '' ) . $rate_name;
	}

	/**
	 * Name of the 0% row that keeps a merchant's state-wide rate from applying to a looked-up town.
	 *
	 * The name is stored with the row and copied to any order it taxes, so it has to say
	 * why the merchant's own rate does not apply there. US rows carry the same county and
	 * city prefix as the rows TaxJar's rates are stored in.
	 *
	 * @param string $to_country    The destination country.
	 * @param array  $jurisdictions Tax jurisdictions.
	 *
	 * @return string
	 */
	private static function generate_nullified_rate_name( string $to_country, array $jurisdictions ) {
		$label = self::get_nullified_rate_label();

		if ( 'US' !== $to_country ) {
			return $label;
		}

		$county       = isset( $jurisdictions['county'] ) ? trim( (string) $jurisdictions['county'] ) : '';
		$city         = isset( $jurisdictions['city'] ) ? trim( (string) $jurisdictions['city'] ) : '';
		$jurisdiction = trim( $county . ' ' . $city );

		return ( '' !== $jurisdiction ? $jurisdiction . ' : ' : '' ) . $label;
	}

	/**
	 * The part of a 0% row's name that says it stands in for a merchant's state-wide rate.
	 *
	 * Every such row's name ends with it.
	 *
	 * @return string
	 */
	private static function get_nullified_rate_label() {
		return self::get_rate_name_words()['nullified'];
	}

	/**
	 * The translated words in the names of the rate rows a lookup writes, in the site's language.
	 *
	 * Later lookups find these rows again by name. Checkout runs in the site's language,
	 * but the admin (Recalculate, saving an order) runs in the user's, so names built in
	 * the request's language gave the same row a name in each. A lookup in one language
	 * then never found the rows written in the other to remove them, and renamed every
	 * row it reused.
	 *
	 * Switching the locale reloads every loaded text domain, so it happens only when the
	 * request is not in the site's language, and once per request.
	 *
	 * @return array{tax: string, nullified: string, alternate: string}
	 */
	private static function get_rate_name_words() {
		$site_locale = get_locale();

		if ( isset( self::$rate_name_words[ $site_locale ] ) ) {
			return self::$rate_name_words[ $site_locale ];
		}

		$switched = function_exists( 'switch_to_locale' ) && switch_to_locale( $site_locale );

		$words = array(
			/* translators: Last word of the name of a tax rate saved by automated taxes, as in "State Sales Tax". */
			'tax'       => __( 'Tax', 'woocommerce-services' ),
			/* translators: Name of a 0% tax rate added when automated taxes replace a store's manual rate for one town. */
			'nullified' => __( 'Manual Rate Nullified (Automated Taxes)', 'woocommerce-services' ),
			/* translators: Marks a second set of automated tax rates for one tax area, in the City column, as in "MONTEZUMA DOLORES (ALTERNATE: STATE SALES TAX + SPECIAL TAX)". */
			'alternate' => __( 'Alternate', 'woocommerce-services' ),
		);

		if ( $switched ) {
			restore_previous_locale();

			self::$rate_name_words[ $site_locale ] = $words;
		}

		return $words;
	}

	/**
	 * Initialize the integration by registering hooks and filters.
	 *
	 * @return void
	 */
	public function init() {
		// Only enable WCS TaxJar integration if the official TaxJar plugin isn't active.
		if ( class_exists( 'WC_Taxjar' ) ) {
			return;
		}

		$store_settings = $this->get_store_settings();
		$store_country  = $store_settings['country'];

		// Automated taxes can be turned on in the countries get_supported_countries() lists.
		// WooCommerce Tax is designed for US stores: stores elsewhere see a note under the setting.
		if ( ! $this->is_supported_country( $store_country ) ) {
			return;
		}

		// Add toggle for automated taxes to the core settings page.
		add_filter( 'woocommerce_tax_settings', array( $this, 'add_tax_settings' ) );

		// Fix tooltip with link on older WC.
		if ( version_compare( WOOCOMMERCE_VERSION, '4.4.0', '<' ) ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'fix_tooltip_keepalive' ), 11 );
		}

		// Settings values filter to handle the hardcoded settings.
		add_filter( 'woocommerce_admin_settings_sanitize_option', array( $this, 'sanitize_tax_option' ), 10, 2 );

		$this->back_up_rates_turned_on_before_tos();

		$automated_taxes_on = $this->is_enabled();

		// Tell the merchant on the Tax settings screen about rate rows an earlier lookup may
		// have damaged (WOOTAX-371). With automated taxes off, which support suggested for
		// WOOTAX-342, the rate table decides every order, so it shows then too, on a US store:
		// lookups damaged only US rows. Guarded like the store address check below.
		if ( ( $automated_taxes_on || 'US' === strtoupper( (string) $store_country ) ) && class_exists( DamagedRatesNotice::class ) ) {
			( new DamagedRatesNotice( $automated_taxes_on ) )->init();
		}

		// Bow out if we're not wanted.
		if ( ! $automated_taxes_on ) {
			return;
		}

		// Notify developers still using the removed filter.
		if ( has_filter( 'woocommerce_apply_taxjar_nexus_addresses_workaround' ) ) {
			_doing_it_wrong(
				'woocommerce_apply_taxjar_nexus_addresses_workaround',
				esc_html__( 'The woocommerce_apply_taxjar_nexus_addresses_workaround filter has been removed. Use the woocommerce_taxjar_nexus_address filter instead.', 'woocommerce-services' ),
				'3.5.2'
			);
		}

		// Scripts / Stylesheets.
		add_action( 'admin_enqueue_scripts', array( $this, 'load_taxjar_admin_new_order_assets' ) );

		$this->configure_tax_settings();

		// Check the store address with TaxJar when it changes, and tell the merchant when it looks wrong.
		// Guarded because plugin updates are not atomic: a request served mid-update can run this
		// file against the previous version's autoloader manifest, which does not know classes that
		// are new in this release. Skipping the check there beats fataling the whole request.
		if ( class_exists( StoreAddressVerifier::class ) && class_exists( StoreAddressNotice::class ) ) {
			$store_address_verifier = new StoreAddressVerifier( $this->api_client, $this );
			$store_address_verifier->init();
			( new StoreAddressNotice( $store_address_verifier ) )->init();
		}

		// Keep the customer address checked at checkout on the order, for its later lookups.
		// Guarded like the store address check above.
		if ( class_exists( OrderTaxAddress::class ) && class_exists( CustomerAddressValidator::class ) ) {
			OrderTaxAddress::init();
			add_action( 'woocommerce_checkout_order_created', array( $this, 'remember_checked_tax_address' ), 10, 1 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'remember_checked_tax_address' ), 10, 1 );
		}

		// Name tax classes whose TaxJar product tax code is not on TaxJar's list or not at the
		// end of the name, on the Tax settings screen. It reads codes with the same helper
		// checkout uses. Guarded like the store address check above.
		if ( class_exists( TaxClassCodeNotice::class ) && class_exists( ProductTaxCodeList::class ) && $this->api_client instanceof WC_Connect_API_Client ) {
			( new TaxClassCodeNotice(
				new ProductTaxCodeList( $this->api_client, $this->logger ),
				Closure::fromCallable( array( __CLASS__, 'get_product_tax_code_from_tax_class' ) )
			) )->init();
		}

		// Tell the merchant about orders that got no tax because the tax service did not
		// answer and no saved rate applied. Guarded like the store address check above.
		if ( class_exists( UntaxedOrdersNotice::class ) ) {
			$this->untaxed_orders_notice = new UntaxedOrdersNotice();
			$this->untaxed_orders_notice->init();
		}
		add_action( 'woocommerce_checkout_order_created', Closure::fromCallable( array( $this, 'note_untaxed_checkout_order' ) ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', Closure::fromCallable( array( $this, 'note_untaxed_checkout_order' ) ), 10, 1 );
		add_action( 'woocommerce_checkout_order_created', Closure::fromCallable( array( $this, 'mark_unanswered_checkout_order' ) ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', Closure::fromCallable( array( $this, 'mark_unanswered_checkout_order' ) ), 10, 1 );
		add_action( 'woocommerce_order_before_calculate_taxes', Closure::fromCallable( array( $this, 'start_unanswered_recalculation' ) ), 10, 2 );
		add_action( 'woocommerce_order_before_calculate_taxes', Closure::fromCallable( array( $this, 'remember_total_before_payment' ) ), 5, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', Closure::fromCallable( array( $this, 'note_recalculation' ) ), 30, 2 );
		add_action( 'woocommerce_order_before_calculate_taxes', Closure::fromCallable( array( $this, 'forget_order_tax_base_edits' ) ), 20, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', Closure::fromCallable( array( $this, 'forget_answered_order_tax_base_edits' ) ), 25, 2 );
		add_action( 'woocommerce_before_order_object_save', Closure::fromCallable( array( $this, 'forget_locked_order_tax_base_edits' ) ), 10, 1 );
		add_action( 'woocommerce_saved_order_items', Closure::fromCallable( array( $this, 'remember_order_tax_base_edits' ) ), 20, 1 );
		add_action( 'woocommerce_ajax_order_items_added', Closure::fromCallable( array( $this, 'remember_order_items_added' ) ), 20, 2 );
		add_action( 'woocommerce_process_shop_order_meta', Closure::fromCallable( array( $this, 'remember_order_screen_address_edit' ) ), 46, 1 );
		// An order whose last lookup got no answer: say so on the order screen, and ask
		// again before the customer pays through the order's payment link.
		add_action( 'woocommerce_admin_order_totals_after_tax', Closure::fromCallable( array( $this, 'show_tax_not_calculated' ) ), 10, 1 );
		add_action( 'before_woocommerce_pay_form', Closure::fromCallable( array( $this, 'look_up_order_on_pay_page' ) ), 10, 1 );
		add_action( 'woocommerce_before_pay_action', Closure::fromCallable( array( $this, 'look_up_order_before_payment' ) ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', Closure::fromCallable( array( $this, 'look_up_order_before_store_api_payment' ) ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', Closure::fromCallable( array( $this, 'remember_store_api_order_route' ) ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', Closure::fromCallable( array( $this, 'start_rest_request' ) ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', Closure::fromCallable( array( $this, 'finish_rest_request' ) ), PHP_INT_MAX, 3 );
		$forget_untaxed_order_noted = Closure::fromCallable( array( $this, 'forget_untaxed_order_noted' ) );
		add_action( 'woocommerce_before_order_object_save', $forget_untaxed_order_noted, 10, 1 );
		// A WooCommerce Subscriptions subscription is an order that fires its own save hook.
		add_action( 'woocommerce_before_subscription_object_save', $forget_untaxed_order_noted, 10, 1 );

		// Calculate Taxes at Cart / Checkout.
		if ( class_exists( 'WC_Cart_Totals' ) ) {
			// Woo 3.2+.
			add_action( 'woocommerce_before_calculate_totals', Closure::fromCallable( array( $this, 'forget_answers_before_main_cart_total' ) ), PHP_INT_MIN );
			add_action( 'woocommerce_after_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
		} else {
			add_action( 'woocommerce_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
		}

		// admin-ajax.php fires admin_init before any wp_ajax_ handler can switch the user.
		add_action( 'admin_init', array( $this, 'record_admin_ajax_user' ), PHP_INT_MIN );

		// Calculate Taxes for Backend Orders (Woo 2.6+).
		add_action( 'woocommerce_before_save_order_items', array( $this, 'calculate_backend_totals' ), 20 );
		add_action( 'woocommerce_saved_order_items', array( $this, 'keep_charged_tax_after_saving_order_items' ), 10, 1 );
		add_action( 'woocommerce_saved_order_items', Closure::fromCallable( array( $this, 'move_recalculated_lines_to_product_tax_class' ) ), 10, 1 );
		add_action( 'woocommerce_ajax_order_items_added', array( $this, 'remember_items_added_after_tax_charged' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_order_item_tax_meta' ) );
		// After WooCommerce's order data box (priority 40) has saved the address.
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'note_order_screen_tax_edit' ), 45, 1 );
		// Next to the order screen's Recalculate button.
		add_action( 'woocommerce_order_item_add_action_buttons', array( $this, 'show_locked_order_tax_hint' ), 10, 1 );

		// Preserve recorded taxes when an existing order is recalculated outside the
		// cart/checkout and admin flows (e.g. a REST API or programmatic order update),
		// so a changed address does not wipe the stored tax lines to zero. When the
		// order's amounts change, the rates recorded on the order are re-applied. When
		// its address changes, or a new order has no tax yet, TaxJar is asked for rates.
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'preserve_order_taxes_on_recalculation' ), 10, 2 );
		foreach ( self::ORDER_ITEM_TAX_HOOKS as $after_calculate_taxes ) {
			add_action( $after_calculate_taxes, array( $this, 'remember_order_item_tax_location' ), PHP_INT_MIN, 2 );
		}
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'remember_order_item_base_before_save' ), 10, 1 );
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'keep_details_of_removed_tax_rate' ), 10, 1 );
		add_action( 'woocommerce_before_order_item_object_save', Closure::fromCallable( array( $this, 'remember_order_item_taxed_tax_class' ) ), 10, 1 );
		add_action( 'woocommerce_before_order_item_object_save', Closure::fromCallable( array( $this, 'remember_order_item_tax_class_origin' ) ), 10, 1 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', Closure::fromCallable( array( $this, 'forget_taxed_tax_class_after_calculate_taxes' ) ), 10, 1 );
		add_action( 'woocommerce_rest_set_order_item', array( $this, 'keep_saved_tax_class_on_locked_order' ), 10, 2 );
		add_action( 'woocommerce_after_order_item_object_save', array( $this, 'remember_order_item_created' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'remember_order_item_before_delete' ), 10, 1 );
		add_action( 'woocommerce_remove_order_items', array( $this, 'remember_order_items_before_remove' ), 10, 2 );
		add_action( 'woocommerce_update_order_item', array( $this, 'remember_order_item_type_change' ), 10, 2 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'remember_order_before_save' ), 10, 1 );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'remember_order_created' ), 10, 1 );

		// Set customer taxable location for local pickup.
		add_filter( 'woocommerce_customer_taxable_address', array( $this, 'append_base_address_to_customer_taxable_address' ), 10, 1 );

		add_filter( 'woocommerce_matched_rates', array( $this, 'allow_street_address_for_matched_rates' ), 10, 2 );
		// Rates saved by tax area (off by default, see is_saving_rates_by_tax_area()): an
		// address the table taxes gets the rows of the tax area it was matched to, and no
		// other set's rows, also after the filter is turned off. Guarded like the store
		// address check above: the callback reads these classes for every US address.
		if ( self::has_tax_area_classes() ) {
			add_filter( 'woocommerce_find_rates', array( $this, 'add_tax_area_rates' ), 10, 2 );
			add_filter( 'woocommerce_debug_tools', array( $this, 'add_tax_area_tools' ) );
			if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
				WP_CLI::add_command( 'wc-services merge-tax-area-rates', array( $this, 'run_tax_area_merge_command' ) );
			}
		}
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this, 'override_cart_item_tax_rates' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'remember_order_item_cart_item_key' ), 10, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'override_order_item_taxes' ), 10, 2 );
		add_filter( 'woocommerce_calc_shipping_tax', array( $this, 'override_cart_shipping_taxes' ), 10, 2 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( $this, 'override_order_shipping_taxes' ), 10, 2 );

		// Rates TaxJar did not tax anything under get no tax line (see get_looked_up_rates()).
		add_filter( 'woocommerce_calc_shipping_tax', array( $this, 'drop_untaxed_shipping_taxes' ), 10, 1 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( $this, 'drop_untaxed_order_shipping_taxes' ), 10, 1 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this, 'drop_untaxed_fee_taxes' ), 10, 1 );
		// A fee that adds to the order fires the hook every item fires; one that takes off, its own.
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'drop_untaxed_order_fee_taxes' ), 10, 1 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( $this, 'drop_untaxed_order_fee_taxes' ), 10, 1 );

		// A discount fee takes off only the tax the order's items were charged, also when
		// WooCommerce splits it itself (Recalculate on the order screen).
		// WooCommerce taxes the lines, then the fees, then the shipping: the discounts are
		// split again each time a fee or the shipping has its tax, unless something changed
		// them since the last split.
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'remember_order_calculating_taxes' ), 5, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'split_negative_fees_by_charged_taxes' ), 20, 1 );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( $this, 'split_negative_fees_by_charged_taxes' ), 20, 1 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( $this, 'split_negative_fees_by_charged_taxes' ), 30, 1 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'forget_order_calculating_taxes' ), PHP_INT_MIN, 2 );
		// And in the cart, so checkout charges what Recalculate and the REST edit give.
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'remember_cart_calculating_fees' ), PHP_INT_MIN, 1 );
		add_filter( 'woocommerce_cart_totals_get_fees_from_cart_taxes', array( $this, 'split_cart_negative_fee_by_charged_taxes' ), 20, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'record_no_tax_charged' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record_no_tax_charged_at_checkout' ), 10, 1 );
		// A subscription records its own recurring cart's lookup, not the main cart's.
		add_action( 'woocommerce_checkout_create_subscription', Closure::fromCallable( array( $this, 'record_subscription_lookup_at_checkout' ) ), 10, 4 );
		add_filter( 'wcs_renewal_order_created', Closure::fromCallable( array( $this, 'look_up_renewal_of_unanswered_subscription' ) ), 10, 2 );
		// Take the $0 tax lines earlier lookups left on a subscription off it before it
		// renews, so its renewal orders don't copy them. Guarded like the store address
		// check above.
		if ( class_exists( SubscriptionTaxLineCorrection::class ) ) {
			( new SubscriptionTaxLineCorrection(
				Closure::fromCallable( array( $this, 'is_lookup_tax_line' ) ),
				Closure::fromCallable( array( $this, 'subscription_awaits_lookup' ) ),
				Closure::fromCallable( array( $this, 'record_no_tax_charged_on_corrected_subscription' ) ),
				Closure::fromCallable( array( $this, 'log_failure' ) )
			) )->init();
		}

		add_filter( 'woocommerce_rate_label', array( $this, 'cleanup_tax_label' ) );
		add_filter( 'woocommerce_cart_tax_totals', array( $this, 'aggregate_tax_totals' ), 10, 2 );
		add_filter( 'woocommerce_order_get_tax_totals', array( $this, 'aggregate_tax_totals' ), 10, 2 );

		WC_Connect_Custom_Surcharge::init();
	}

	/**
	 * Are automated taxes enabled?
	 *
	 * @return bool
	 */
	public function is_enabled() {
		// Migrate automated taxes selection from the setup wizard.
		if ( get_option( self::SETUP_WIZARD_OPTION_NAME ) ) {
			// This turns automated taxes on, so back up and clear the rates as the settings page does.
			// The request that accepts the terms leaves that to the next request.
			if ( ! ( wc_tax_enabled() && 'yes' === get_option( self::OPTION_NAME ) ) ) {
				$this->back_up_rates_on_turning_on();
			}
			update_option( self::OPTION_NAME, 'yes' );
			delete_option( self::SETUP_WIZARD_OPTION_NAME );

			return true;
		}

		return ( wc_tax_enabled() && 'yes' === get_option( self::OPTION_NAME ) );
	}

	/**
	 * Add our "automated taxes" setting to the core group.
	 *
	 * @param array $tax_settings WooCommerce Tax Settings.
	 *
	 * @return array
	 */
	public function add_tax_settings( $tax_settings ) {
		$enabled                = $this->is_enabled();
		$backedup_tax_rates_url = admin_url( '/admin.php?page=wc-status&tab=connect#tax-rate-backups' );

		/* translators: %1$s: opening link tag, %2$s: closing link tag */
		$powered_by_wct_notice = '<p>' . sprintf( __( 'Automated taxes take over from the WooCommerce core tax settings. This means that "Display prices" will be set to Excluding tax and tax will be Calculated using Customer shipping address. %1$sLearn more about Automated taxes here.%2$s', 'woocommerce-services' ), '<a href="https://woocommerce.com/document/woocommerce-shipping-and-tax/woocommerce-tax/#setup-and-configuration">', '</a>' ) . '</p>';

		/* translators: %1$s: opening link tag, %2$s: closing link tag */
		$backup_notice = ( ! empty( WC_Connect_Functions::get_backed_up_tax_rate_files() ) ) ? '<p>' . sprintf( __( 'Your previous tax rates were backed up and can be downloaded %1$shere%2$s.', 'woocommerce-services' ), '<a href="' . esc_url( $backedup_tax_rates_url ) . '">', '</a>' ) . '</p>' : '';

		$desctructive_action_notice = '<p>' . __( 'Enabling this option overrides any tax rates you have manually added.', 'woocommerce-services' ) . '</p>';
		/* translators: %1$s: opening link tag, %2$s: closing link tag */
		$desctructive_backup_notice = '<p>' . sprintf( __( 'Your existing tax rates will be backed-up to a CSV that you can download %1$shere%2$s.', 'woocommerce-services' ), '<a href="' . esc_url( $backedup_tax_rates_url ) . '">', '</a>' ) . '</p>';

		$tax_nexus_notice = '<p>' . $this->get_tax_tooltip() . '</p>';

		$store_settings    = $this->get_store_settings();
		$outside_us_note   = $this->get_outside_us_note( $store_settings['country'] );
		$outside_us_notice = '' !== $outside_us_note ? '<p>' . esc_html( $outside_us_note ) . '</p>' : '';

		$automated_taxes_description = $outside_us_notice . join(
			'',
			$enabled ? array(
				$powered_by_wct_notice,
				$backup_notice,
				$tax_nexus_notice,
			) : array( $desctructive_action_notice, $desctructive_backup_notice, $tax_nexus_notice )
		);
		$automated_taxes             = array(
			'title'    => __( 'Automated taxes', 'woocommerce-services' ),
			// TODO: save in `wc_connect_options`?
			'id'       => self::OPTION_NAME,
			'desc_tip' => $this->get_tax_tooltip(),
			'desc'     => $automated_taxes_description,
			'default'  => 'no',
			'type'     => 'select',
			'class'    => 'wc-enhanced-select',
			'options'  => array(
				'no'  => __( 'Disable automated taxes', 'woocommerce-services' ),
				'yes' => __( 'Enable automated taxes', 'woocommerce-services' ),
			),
		);

		// Insert the "automated taxes" setting at the top (under the section title).
		array_splice( $tax_settings, 1, 0, array( $automated_taxes ) );

		if ( $enabled ) {
			// If the automated taxes are enabled, disable the settings that would be reverted in the original plugin.
			foreach ( $tax_settings as $index => $tax_setting ) {
				if ( empty( $tax_setting['id'] ) || ! array_key_exists( $tax_setting['id'], $this->expected_options ) ) {
					continue;
				}
				$tax_settings[ $index ]['custom_attributes'] = array( 'disabled' => true );
			}
		}

		return $tax_settings;
	}

	/**
	 * The note for a store based outside the United States.
	 *
	 * WooCommerce Tax is designed for US stores. The tax service still answers for the
	 * other countries get_supported_countries() lists, but no longer officially supports
	 * them, so their rates can be wrong. Automated taxes keep working there.
	 *
	 * @param string $country Two character country code of the store.
	 *
	 * @return string The note, or an empty string for a US store.
	 */
	public function get_outside_us_note( $country ) {
		if ( 'US' === $country ) {
			return '';
		}

		return __( 'WooCommerce Tax is designed for stores based in the United States. Outside the US, some tax rates can be wrong, and the tax service may not fix them. Check your rates at checkout.', 'woocommerce-services' );
	}

	/**
	 * Get the text to show in the tooltip next to automated tax settings.
	 */
	private function get_tax_tooltip() {
		$store_settings = $this->get_store_settings();
		$all_states     = WC()->countries->get_states( $store_settings['country'] );
		$all_countries  = WC()->countries->get_countries();
		$full_country   = $all_countries[ $store_settings['country'] ];
		$full_state     = isset( $all_states[ $store_settings['state'] ] ) ? $all_states[ $store_settings['state'] ] : '';

		$country_state = ( $full_state ) ? $full_state . ', ' . $full_country : $full_country;

		if ( ! $this->is_enabled() ) {
			/* translators: 1: full state and country name, 2: anchor opening with tax rate link, 3: anchor closer, 4: anchor opening with tax nexus link, 5: anchor closer */
			return sprintf( __( 'Your tax rates and settings will be automatically configured for %1$s. Automated taxes uses your store address as your "tax nexus". If you want to charge tax for any other state, you can add a %2$stax rate%3$s for that state in addition to using automated taxes. %4$sLearn more about Tax Nexus here%5$s.', 'woocommerce-services' ), $country_state, '<a href="https://woocommerce.com/document/setting-up-taxes-in-woocommerce/#setting-up-tax-rates">', '</a>', '<a href="https://woocommerce.com/document/woocommerce-shipping-and-tax/woocommerce-tax/#section-14">', '</a>' );
		}

		/* translators: 1: full state and country name, 2: anchor opening with tax rate link, 3: anchor closer, 4: anchor opening with tax nexus link, 5: anchor closer */
		return sprintf( __( 'Your tax rates are now automatically calculated for %1$s. Automated taxes uses your store address as your "tax nexus". If you want to charge tax for any other state, you can add a %2$stax rate%3$s for that state in addition to using automated taxes. %4$sLearn more about Tax Nexus here%5$s.', 'woocommerce-services' ), $country_state, '<a href="https://woocommerce.com/document/setting-up-taxes-in-woocommerce/#setting-up-tax-rates">', '</a>', '<a href="https://woocommerce.com/document/woocommerce-shipping-and-tax/woocommerce-tax/#section-14">', '</a>' );
	}

	/**
	 * Hack to force keepAlive: true on tax setting tooltip.
	 */
	public function fix_tooltip_keepalive() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check on WooCommerce's own page/tab/section query args; it only decides whether the tooltip's inline script is added on WooCommerce » Settings » Tax. Nothing is written.
		if ( 'admin.php' !== $pagenow || ! isset( $_GET['page'] ) || 'wc-settings' !== $_GET['page'] || ! isset( $_GET['tab'] ) || 'tax' !== $_GET['tab'] || ! empty( $_GET['section'] ) ) {
			return;
		}

		$tooltip = $this->get_tax_tooltip();
		// Links in tooltips will not work unless keepAlive is true.
		wp_add_inline_script(
			'woocommerce_admin',
			"jQuery( function () {
					jQuery( 'label[for=wc_connect_taxes_enabled] .woocommerce-help-tip')
						.off( 'mouseenter mouseleave' )
						.tipTip( {
							'fadeIn': 50,
							'fadeOut': 50,
							'delay': 200,
							keepAlive: true,
							content: '" . $tooltip . "'
						} );
				} );"
		);
	}

	/**
	 * When automated taxes are enabled, overwrite core tax settings that might break the API integration
	 * This is similar to the original plugin functionality where these options were reverted on page load
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/82bf7c58/includes/class-wc-taxjar-integration.php#L66-L91
	 *
	 * @param mixed $value - option value.
	 * @param array $option - option metadata.
	 * @return string new option value, based on the automated taxes state or $value
	 */
	public function sanitize_tax_option( $value, $option ) {
		// Skip an unrecognized or unexpected option format.
		if ( ! is_array( $option ) || ! isset( $option['id'] ) ) {
			return $value;
		}

		// The option is being turned on: back up the rates and flush the rates table. This does not
		// read $_POST: the settings page posts the option, but the REST settings API (WooCommerce's
		// tax task) sends it as JSON, and both save it through here. The request that accepts the
		// terms leaves that to the next request.
		if ( self::OPTION_NAME === $option['id'] ) {
			if ( 'yes' === $value && ! $this->is_enabled() ) {
				$this->back_up_rates_on_turning_on();
			}
			return $value;
		}

    // phpcs:disable WordPress.Security.NonceVerification.Missing --- Security is taken care of by WooCommerce
		// Skip if not enabled or not being enabled in the current request.
		if ( ! $this->is_enabled() && ( ! isset( $_POST[ self::OPTION_NAME ] ) || 'yes' !== $_POST[ self::OPTION_NAME ] ) ) {
			return $value;
		}

		// skip if unexpected option.
		if ( ! array_key_exists( $option['id'], $this->expected_options ) ) {
			return $value;
		}
    // phpcs:enable WordPress.Security.NonceVerification.Missing

		return $this->expected_options[ $option['id'] ];
	}

	/**
	 * Overwrite WooCommerce core tax settings if they are different than expected
	 *
	 * Ported from TaxJar's plugin and modified to support $this->expected_options
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/82bf7c58/includes/class-wc-taxjar-integration.php#L66-L91
	 */
	public function configure_tax_settings() {
		foreach ( $this->expected_options as $option => $value ) {
			// first check the option value - with default memory caching this should help to avoid unnecessary DB operations.
			if ( get_option( $option ) !== $value ) {
				update_option( $option, $value );
			}
		}
	}

	/**
	 * Countries where a store can turn on automated taxes: the USA, Canada, Australia,
	 * the European Union and Great Britain. See: https://developers.taxjar.com/api/reference/#countries
	 *
	 * WooCommerce Tax is designed for US stores. TaxJar no longer officially supports the
	 * other countries, so get_outside_us_note() warns those stores. The list stays, so
	 * stores that use automated taxes today keep them.
	 *
	 * @return array Countries where automated taxes can be turned on.
	 */
	public function get_supported_countries() {
		// Hard code list instead of using `WC()->countries->get_european_union_countries()` just in case anyone else decides to leave the EU.
		return array( 'US', 'CA', 'AU', 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HU', 'HR', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );
	}

	/**
	 * Check if a given country is supported by TaxJar.
	 *
	 * @param string $country Two character country code.
	 *
	 * @return bool Whether or not the country is supported by TaxJar.
	 */
	public function is_supported_country( $country ) {
		return in_array( $country, $this->get_supported_countries() );
	}

	/**
	 * Gets the store's location settings.
	 *
	 * Modified version of TaxJar's plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/4b481f5/includes/class-wc-taxjar-integration.php#L910
	 *
	 * The `taxjar_store_settings` return value is guaranteed to be an array carrying
	 * all five address keys, matching this method's documented contract. The filter is
	 * public and unguarded, so a callback returning null / false / a string would
	 * otherwise flow into callers that index it — and, since the address value object
	 * declares `array $settings`, into an uncaught TypeError on every cart and checkout
	 * render that resolves a base address. A non-array return is treated as "no
	 * opinion" and the unfiltered settings are used; keys missing from an array return
	 * are backfilled from the unfiltered settings, so callers can keep indexing the
	 * result directly.
	 *
	 * @return array
	 */
	public function get_store_settings() {
		$store_settings = array(
			'street'   => WC()->countries->get_base_address(),
			'city'     => WC()->countries->get_base_city(),
			'state'    => WC()->countries->get_base_state(),
			'country'  => WC()->countries->get_base_country(),
			'postcode' => WC()->countries->get_base_postcode(),
		);

		/**
		 * Filter the store location settings used for tax calculation.
		 *
		 * @since 1.15.0
		 *
		 * @param array $store_settings Store address settings (street, city, state, country, postcode).
		 * @param array $args           Additional arguments (unused).
		 */
		$filtered = apply_filters( 'taxjar_store_settings', $store_settings, array() );

		if ( ! is_array( $filtered ) ) {
			$this->_log( 'Warning: the taxjar_store_settings filter returned a non-array value; ignoring it and using the store address.' );

			return $store_settings;
		}

		return array_merge( $store_settings, $filtered );
	}

	/**
	 * Log a message via the WCS Tax logger.
	 *
	 * @param mixed $message Message to log; non-scalar values are JSON-encoded.
	 *
	 * @return void
	 */
	public function _log( $message ) {
		if ( ! $this->logger->is_logging_enabled() ) {
			return;
		}

		$formatted_message = is_scalar( $message ) ? $message : json_encode( $message );

		$this->logger->log( $formatted_message, 'WCS Tax' );
	}

	/**
	 * Log an error, surfacing customer-facing notices for address input errors.
	 *
	 * @param mixed $message Error message; non-scalar values are JSON-encoded.
	 *
	 * @return void
	 */
	public function _error( $message ) {
		$formatted_message = is_scalar( $message ) ? $message : json_encode( $message );

		// Show errors caused by customer input to the customer through the notifier, when there is
		// one, instead of logging them. Only where there is a customer to show them to: REST, cron
		// and WP-CLI requests have no WC session, so those errors are logged.
		$state_zip_mismatch = false !== strpos( $formatted_message, 'to_zip' ) && false !== strpos( $formatted_message, 'is not used within to_state' );
		$invalid_postcode   = false !== strpos( $formatted_message, 'isn\'t a valid postal code for' );
		// Only the shopper's ZIP. A bad store ZIP is the merchant's to fix, so it is logged and checkout goes on.
		$malformed_postcode = false !== strpos( $formatted_message, 'Country destination is set to US but the zip code has incorrect format' );
		if ( ! is_admin() && StoreNoticesNotifier::wc_session_exists() && ( $state_zip_mismatch || $invalid_postcode || $malformed_postcode ) ) {
			if ( ! $this->notifier ) {
				// The notifier is optional. Without one, log the error, but through log() rather
				// than error(): customer input must not replace the admin error notice.
				$this->logger->log( $formatted_message, 'WCS Tax' );

				return;
			}

			$fields              = WC()->countries->get_address_fields();
			$postcode_field_name = __( 'ZIP/Postal code', 'woocommerce-services' );
			if ( isset( $fields['billing_postcode'] ) && isset( $fields['billing_postcode']['label'] ) ) {
				$postcode_field_name = $fields['billing_postcode']['label'];
			}

			if ( $state_zip_mismatch ) {
				/* translators: %s: ZIP/Postal code checkout field label */
				$message = sprintf( _x( '%s does not match the selected state.', '%s - ZIP/Postal code checkout field label', 'woocommerce-services' ), $postcode_field_name );
			} elseif ( $malformed_postcode ) {
				/* translators: %s: ZIP/Postal code checkout field label */
				$message = sprintf( _x( '%s is not formatted correctly.', '%s - ZIP/Postal code checkout field label', 'woocommerce-services' ), $postcode_field_name );
			} else {
				/* translators: %s: ZIP/Postal code checkout field label */
				$message = sprintf( _x( 'Invalid %s entered.', '%s - ZIP/Postal code checkout field label', 'woocommerce-services' ), $postcode_field_name );
			}

			$this->notifier->error( $message, array(), 'taxjar' );

			return;
		}//end if

		$this->logger->error( $formatted_message, 'WCS Tax' );
	}

	/**
	 * Wrapper to avoid calling calculate_totals() for admin carts.
	 *
	 * @param WC_Cart $wc_cart_object The cart object.
	 *
	 * @return void
	 */
	public function maybe_calculate_totals( $wc_cart_object ) {
		if ( ! WC_Connect_Functions::should_send_cart_api_request() && ! $this->is_opted_in_admin_ajax_cart( $wc_cart_object ) ) {
			return;
		}

		$this->calculate_totals( $wc_cart_object );
	}

	/**
	 * Record the user who sent the request, before a wp_ajax_ handler can switch it.
	 *
	 * Only for the admin AJAX opt-in. Customer-facing checks must use the current user.
	 */
	public function record_admin_ajax_user() {
		$this->admin_ajax_user_id = get_current_user_id();
	}

	/**
	 * Whether a cart totalled in an admin AJAX request is opted in to tax calculation.
	 *
	 * Checks the user who sent the request, recorded on admin_init, because a phone order
	 * plugin can log in as the customer before it totals the cart.
	 *
	 * @param WC_Cart $wc_cart_object The cart being totalled.
	 * @return bool
	 */
	private function is_opted_in_admin_ajax_cart( $wc_cart_object ) {
		$user_id = $this->admin_ajax_user_id ?? get_current_user_id();
		if ( ! is_admin() || ! wp_doing_ajax() || ! user_can( $user_id, 'edit_shop_orders' ) ) {
			return false;
		}

		/**
		 * Filters whether a cart totalled in an admin AJAX request is sent to TaxJar.
		 *
		 * Phone and manual order plugins build the customer's cart in admin-ajax.php.
		 * Return true for such a cart to tax it as checkout does. Only true opts in, and
		 * only for a request sent by a user with the edit_shop_orders capability.
		 *
		 * Check that the request is your plugin's own AJAX action before returning true,
		 * and return $calculate unchanged otherwise so another plugin's opt-in stands.
		 * Returning true every time also opts in any other cart totalled in admin-ajax.php
		 * by a user who can edit orders, such as a theme's mini-cart while a shop manager
		 * browses the store.
		 *
		 * The filter can run more than once per cart total. As at checkout, an opted-in
		 * total fires woocommerce_before_calculate_totals and woocommerce_after_calculate_totals
		 * again and clears the saved shipping rates, so their callbacks run twice.
		 *
		 * @since 3.7.4
		 *
		 * @param bool    $calculate      Whether to calculate tax for the cart. Default false.
		 * @param WC_Cart $wc_cart_object The cart being totalled.
		 */
		return true === apply_filters( 'woocommerce_services_calculate_admin_ajax_cart_tax', false, $wc_cart_object );
	}

	/**
	 * Calculate tax / totals using TaxJar at checkout
	 *
	 * Unchanged from the TaxJar plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/4b481f5/includes/class-wc-taxjar-integration.php#L471
	 *
	 * @param WC_Cart $wc_cart_object The cart object.
	 * @return void
	 */
	public function calculate_totals( $wc_cart_object ) {
		/*
		 * Don't calculate if we are outside cart and checkout page, or pages with WooCommerce Cart and Checkout blocks.
		 * Don't calculate if we are inside mini-cart.
		 * If this is an API call don't calculate unless this is store/cart request.
		 * Do calculate an admin AJAX cart a plugin opted in.
		 */
		if (
			! WC_Connect_Functions::has_cart_or_checkout_block() &&
			! WC_Connect_Functions::is_store_api_call() &&
			(
				( ! is_cart() && ! is_checkout() ) ||
				( is_cart() && is_ajax() )
			) &&
			! $this->is_opted_in_admin_ajax_cart( $wc_cart_object )
		) {
			return;
		}

		$cart_taxes     = array();
		$cart_tax_total = 0;

		/**
		 * WC Coupon object.
		 *
		 * @var WC_Coupon $coupon
		*/
		foreach ( $wc_cart_object->coupons as $coupon ) {
			if ( method_exists( $coupon, 'get_limit_usage_to_x_items' ) ) {
				// Woo 3.0+.
				$limit_usage_qty = $coupon->get_limit_usage_to_x_items();

				if ( $limit_usage_qty ) {
					$coupon->set_limit_usage_to_x_items( $limit_usage_qty );
				}
			}
		}

		$line_items      = $this->get_line_items( $wc_cart_object );
		$shipping_amount = method_exists( $wc_cart_object, 'get_shipping_total' )
			? $wc_cart_object->get_shipping_total()
			: WC()->shipping->shipping_total;

		// Group items by tax location and calculate taxes.
		$items_by_location = $this->group_items_by_location( $line_items, $this->is_local_pickup() );

		// Nobody waits at checkout on a phone order cart, and its order is created from it, so it keeps the long limit.
		$this->is_cart_lookup = ! $this->is_opted_in_admin_ajax_cart( $wc_cart_object );
		$unanswered_before    = $this->unanswered_lookups;
		try {
			$taxes = $this->calculate_taxes_by_location( $items_by_location, $shipping_amount );
		} finally {
			$this->is_cart_lookup = false;
		}
		if ( ! empty( $wc_cart_object->recurring_cart_key ) ) {
			$this->record_recurring_cart_lookup( (string) $wc_cart_object->recurring_cart_key, $taxes, $this->unanswered_lookups > $unanswered_before );
		}
		// Checkout creates the order from WC()->cart. Another cart totalled during its total,
		// like each recurring cart WooCommerce Subscriptions totals, uses its answers for its
		// own totals below and then gives the main cart's back. A cart totalled on its own,
		// like one a plugin builds in admin-ajax.php, keeps its answers for its order.
		$is_main_cart = WC()->cart instanceof WC_Cart && WC()->cart === $wc_cart_object;

		// Return if taxes could not be calculated: no tax applies, the lookup failed, or the
		// address is incomplete. The cart is then taxed from the rate table. WooCommerce has
		// totalled the main cart with no answer held, see forget_answers_before_main_cart_total().
		// A recurring cart Subscriptions totalled during that total can leave its own answer
		// behind. It is dropped, or the order made from the main cart would be taxed with it.
		if ( false === $taxes ) {
			$this->forget_shipping_answer( $wc_cart_object );
			if ( $is_main_cart && 0 === $this->main_cart_total_depth ) {
				$this->forget_answers();
				$this->main_cart_lookup_unanswered = $this->unanswered_lookups > $unanswered_before;
			}

			if ( $this->unanswered_lookups > $unanswered_before ) {
				/**
				 * Fires when a cart's tax lookup got no answer from the tax service.
				 *
				 * The tax service failed, timed out, answered with an error other than 400 or
				 * 404, sent a 200 that could not be read, or failed moments ago and was not
				 * asked again. The cart has been totalled with the store's saved tax rates for the
				 * address, if it has any, so check $cart->get_total_tax(): with none it has
				 * no tax. A phone or manual order plugin can use this to tell the shop
				 * manager in its own screen. An address the tax service refused does not
				 * fire it.
				 *
				 * It can fire more than once per request, as the cart is totalled again.
				 *
				 * @since 3.7.8
				 *
				 * @param WC_Cart $cart The cart that was totalled.
				 */
				do_action( 'woocommerce_services_cart_tax_lookup_failed', $wc_cart_object );
			}
			return;
		}//end if

		$main_cart_answers = null;
		if ( ! $is_main_cart && 0 < $this->main_cart_total_depth ) {
			$main_cart_answers = array( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys, $this->response_shipping_answer );
		}
		if ( $is_main_cart ) {
			++$this->main_cart_total_depth;
		}

		try {
			$this->response_rate_ids       = $taxes['rate_ids'];
			$this->response_line_items     = $taxes['line_items'];
			$this->response_cart_item_keys = wp_list_pluck( $line_items, 'id' );

			$this->response_shipping_answer = $taxes['shipping_answer'] ?? null;

			if ( isset( $this->response_line_items ) ) {
				foreach ( $this->response_line_items as $response_line_item_key => $response_line_item ) {
					$line_item = $this->get_line_item( $response_line_item_key, $line_items );
					if ( isset( $line_item ) ) {
						$this->response_line_items[ $response_line_item_key ]->line_total = ( $line_item['unit_price'] * $line_item['quantity'] ) - $line_item['discount'];
					}
				}
			}

			foreach ( $wc_cart_object->get_cart() as $cart_item_key => $cart_item ) {
				$product = $cart_item['data'];
				// get_line_items() keys by cart item key and stores the canonical TaxJar ID
				// under 'id'; the response is keyed by that canonical ID.
				$line_item_key = $line_items[ $cart_item_key ]['id'] ?? null;
				// A recurring cart shares its product objects with the main cart, and goes to
				// TaxJar at the renewal price. Marking an exempt renewal would send the sign-up
				// line as exempt too. Its own answer's 0% rates keep the renewal untaxed.
				if ( empty( $wc_cart_object->recurring_cart_key ) && null !== $line_item_key && isset( $taxes['line_items'][ $line_item_key ] ) && ! $taxes['line_items'][ $line_item_key ]->combined_tax_rate ) {
					if ( method_exists( $product, 'set_tax_status' ) ) {
						// Woo 3.0+.
						$product->set_tax_status( 'none' );
					} else {
						// Woo 2.6.
						$product->tax_status = 'none';
					}
				}
			}

			$this->calculate_cart_totals_again( $wc_cart_object );
		} finally {
			// Also when a callback throws, so the count and the answers stay right.
			if ( $is_main_cart ) {
				--$this->main_cart_total_depth;
			}
			if ( null !== $main_cart_answers ) {
				list( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys, $this->response_shipping_answer ) = $main_cart_answers;
			}
		}//end try
	}

	/**
	 * Total a cart again after its lookup, without looking it up again.
	 *
	 * The shipping packages are cleared, so shipping is priced again too.
	 *
	 * @param WC_Cart $wc_cart_object The cart.
	 */
	private function calculate_cart_totals_again( $wc_cart_object ) {
		// Recalculate shipping package rates.
		foreach ( $wc_cart_object->get_shipping_packages() as $package_key => $package ) {
			WC()->session->set( 'shipping_for_package_' . $package_key, null );
		}

		// The hook is put back only if it was there. A cart totalled again while another one
		// is, like a recurring cart Subscriptions totals from the main cart's
		// woocommerce_after_calculate_totals, would otherwise hook it back in the middle of
		// that action, and the main cart would be looked up again.
		if ( class_exists( 'WC_Cart_Totals' ) ) {
			// Woo 3.2+.
			/**
			 * This action is documented in WooCommerce core.
			 *
			 * @since 1.10.0
			 */
			do_action( 'woocommerce_cart_reset', $wc_cart_object, false );
			/**
			 * This action is documented in WooCommerce core.
			 *
			 * @since 1.10.0
			 */
			do_action( 'woocommerce_before_calculate_totals', $wc_cart_object );
			new WC_Cart_Totals( $wc_cart_object );
			$was_hooked = remove_action( 'woocommerce_after_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
			/**
			 * This action is documented in WooCommerce core.
			 *
			 * @since 1.16.0
			 */
			do_action( 'woocommerce_after_calculate_totals', $wc_cart_object );
			if ( $was_hooked ) {
				add_action( 'woocommerce_after_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
			}
		} else {
			$was_hooked = remove_action( 'woocommerce_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
			$wc_cart_object->calculate_totals();
			if ( $was_hooked ) {
				add_action( 'woocommerce_calculate_totals', array( $this, 'maybe_calculate_totals' ), 20 );
			}
		}//end if
	}

	/**
	 * Drop the shipping answer after a failed lookup, and price shipping again without it.
	 *
	 * WooCommerce prices shipping before the lookup runs, so a cart totalled again in the
	 * same request, such as after its contents changed, has just priced shipping from the
	 * earlier answer. With no answer, the saved rates decide, as they do when the first
	 * lookup fails.
	 *
	 * The cart is totalled again with no answer for its lines either, so only its shipping
	 * changes. The answers held can be another cart's: Subscriptions totals each recurring
	 * cart inside the main cart's total, after the main cart's lines were taxed, and the
	 * recurring cart shares its item keys. The line answers are put back afterwards.
	 *
	 * Another cart totalled during the main cart's total gives the main cart's answer back,
	 * as it does after a lookup that answered.
	 *
	 * @param WC_Cart $wc_cart_object The cart whose lookup failed.
	 */
	private function forget_shipping_answer( $wc_cart_object ) {
		if ( null === $this->response_shipping_answer ) {
			return;
		}

		$is_main_cart     = WC()->cart instanceof WC_Cart && WC()->cart === $wc_cart_object;
		$main_cart_answer = ! $is_main_cart && 0 < $this->main_cart_total_depth ? $this->response_shipping_answer : null;
		$line_answers     = array( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys );

		$this->response_shipping_answer = null;
		$this->response_rate_ids        = null;
		$this->response_line_items      = null;
		$this->response_cart_item_keys  = array();
		if ( $is_main_cart ) {
			++$this->main_cart_total_depth;
		}

		try {
			$this->calculate_cart_totals_again( $wc_cart_object );
		} finally {
			if ( $is_main_cart ) {
				--$this->main_cart_total_depth;
			}
			list( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys ) = $line_answers;
			if ( null !== $main_cart_answer ) {
				$this->response_shipping_answer = $main_cart_answer;
			}
		}
	}

	/**
	 * Drop the answers an earlier total got, before WooCommerce totals the main cart.
	 *
	 * The answers stay on this object for the rest of the request, and WooCommerce totals
	 * the cart before calculate_totals() runs. The Store API batch route totals the cart
	 * once per change, so without this a total for a new address or shipping method would
	 * be taxed with the previous one's answer. Recurring carts Subscriptions totals inside
	 * this total start with no answer too. When calculate_totals() totals the main cart
	 * again with its new answers, they are kept.
	 *
	 * Hooked to woocommerce_before_calculate_totals by init().
	 *
	 * @param WC_Cart $wc_cart_object The cart being totalled.
	 */
	private function forget_answers_before_main_cart_total( $wc_cart_object ) {
		if ( 0 === $this->main_cart_total_depth && WC()->cart instanceof WC_Cart && WC()->cart === $wc_cart_object ) {
			$this->forget_answers();
			$this->main_cart_lookup_unanswered = false;
			$this->recurring_cart_lookups      = array();
		}
	}

	/**
	 * Drop the answers held from the last cart lookup, for its lines and its shipping.
	 */
	private function forget_answers() {
		$this->response_rate_ids        = null;
		$this->response_line_items      = null;
		$this->response_cart_item_keys  = array();
		$this->response_shipping_answer = null;
	}

	/**
	 * Calculate tax / totals using TaxJar for backend orders.
	 *
	 * Runs before the admin saves an order's items, as Recalculate and Update do. For
	 * an order whose tax is locked (see order_tax_is_locked()), TaxJar isn't asked: the
	 * order's taxes are kept in $pre_save_tax_snapshots for
	 * keep_charged_tax_after_saving_order_items(), and nothing else is done. That includes
	 * a locked order with no tax at all: tax is never added to it in place (see
	 * keep_charged_order_tax()).
	 *
	 * Based on the TaxJar plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/96b5d57/includes/class-wc-taxjar-integration.php#L557
	 *
	 * @param int $order_id The order whose items are about to be saved.
	 * @return void
	 */
	public function calculate_backend_totals( $order_id ) {
		$order = wc_get_order( $order_id );

		// The admin shows Recalculate on a paid order that is on hold, and WooCommerce's
		// handler doesn't check whether the order can be edited. That order's tax is a
		// record of what was charged.
		if ( $this->order_tax_is_locked( $order ) ) {
			$this->pre_save_tax_snapshots[ (int) $order_id ] = $this->snapshot_order_taxes( $order );
			return;
		}

		$this->reset_rate_row_memory();
		$this->orders_looked_up_in_request[ (int) $order_id ] = true;

		// WooCommerce taxes an order at the store address, or at a Block checkout pickup
		// location, when it uses local pickup or taxes are based on the store, whatever
		// address the form posted, and taxes its fees there. Its products are asked about
		// there too, as the REST path does. That is decided on the order as core taxes it:
		// with the shipping methods the form posted, and without the lines being deleted.
		// Recalculate and a deletion post an address, even an empty one, and tax the order
		// after this hook. Save posts none: nothing is asked then.
		$address     = $this->get_backend_address();
		$taxed_order = isset( $_POST['country'] ) ? $this->get_backend_order_to_tax( $order ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Core verified the nonce and capability before woocommerce_before_save_order_items.
		if ( $taxed_order && 'base' === $this->get_order_tax_location_type( $taxed_order ) ) {
			$address = $this->get_backend_store_tax_address( $taxed_order );
		} else {
			$address = $this->fill_missing_backend_street( $address, $order );
		}

		// Recalculate taxes each line whose class was copied from its product in the
		// product's current class, and asks about it in that class. Update and Save don't:
		// they recalculate no tax.
		unset( $this->recalculate_tax_class_moves[ (int) $order_id ], $this->recalculate_tax_class_notes[ (int) $order_id ] );
		if ( doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) ) {
			$this->recalculate_tax_class_moves[ (int) $order_id ] = $this->find_recalculate_tax_class_moves( $order );
		}

		$line_items = $this->get_backend_line_items( $order );
		if ( method_exists( $order, 'get_shipping_total' ) ) {
			// Woo 3.0+.
			$shipping = $order->get_shipping_total();
		} else {
			// Woo 2.6.
			$shipping = $order->get_total_shipping();
		}
		$unanswered_before       = $this->unanswered_lookups;
		$refused_before          = $this->refused_lookups;
		$this->tax_address_order = $order instanceof WC_Order ? $order : null;
		try {
			$taxes = $this->calculate_tax(
				array(
					'to_country'      => $address['to_country'],
					'to_state'        => $address['to_state'],
					'to_zip'          => $address['to_zip'],
					'to_city'         => $address['to_city'],
					'to_street'       => $address['to_street'],
					'shipping_amount' => $shipping,
					'line_items'      => $line_items,
				)
			);
		} finally {
			$this->tax_address_order = null;
		}

		// WooCommerce then taxes the order from the rate table. If the lookup got no answer
		// and no saved rate applies, the order keeps the tax it had, or gets no tax and a
		// note when it had none (see note_recalculation()). A refused lookup (400 or 404) is
		// no answer of "no tax" either: a line that had tax keeps it. Its taxes are read now,
		// before WooCommerce saves the posted items. A locked order keeps its tax and is not
		// noted.
		unset( $this->unanswered_recalculations[ (int) $order_id ], $this->unanswered_recalculation_snapshots[ (int) $order_id ] );
		$is_edit = $this->is_order_screen_edit( $order );
		if ( ( $is_edit || doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) ) && ! $this->order_tax_is_locked( $order ) ) {
			if ( $this->unanswered_lookups > $unanswered_before && ( ! $is_edit || $order->get_taxes() ) ) {
				$this->prepare_to_keep_order_tax( $order, $address, 'unanswered' );
			} elseif ( $this->refused_lookups > $refused_before && $order->get_taxes() ) {
				$this->prepare_to_keep_order_tax( $order, $address, 'refused' );
			}
		}

		/*
		 * WooCommerce recalculates the order after this hook by reading the rate table
		 * for the address. That can return more than TaxJar did: a merchant's row at a
		 * priority none of the returned components uses stacks on top of them. Keep the
		 * rate ids TaxJar returned per order item so override_order_item_taxes() can
		 * apply exactly those, as checkout does. Without an answer, WooCommerce's
		 * result stands, as before.
		 */
		$this->admin_recalculation_rate_ids[ (int) $order_id ] = array();
		if ( is_array( $taxes ) ) {
			$this->orders_answered_in_request[ (int) $order_id ] = true;
			unset( $this->orders_unanswered_in_request[ (int) $order_id ] );
		}
		if ( is_array( $taxes ) && ! empty( $taxes['rate_ids'] ) ) {
			foreach ( $line_items as $item_key => $line_item ) {
				// An empty list when every rate of the line was answered at 0%: the line is not taxed.
				$rate_ids = $taxes['rate_ids'][ $line_item['id'] ?? '' ] ?? null;
				if ( is_array( $rate_ids ) ) {
					$this->admin_recalculation_rate_ids[ (int) $order_id ][ (int) $item_key ] = array(
						'rate_ids' => $rate_ids,
						'line'     => $taxes['line_items'][ $line_item['id'] ] ?? null,
					);
				}
			}
		}

		// WooCommerce taxes shipping from the rate table too; see get_shipping_answer().
		$this->admin_recalculation_shipping_answers[ (int) $order_id ] = array();
		if ( is_array( $taxes ) && is_array( $taxes['shipping_answer'] ?? null ) ) {
			foreach ( $order->get_shipping_methods() as $item_id => $item ) {
				$this->admin_recalculation_shipping_answers[ (int) $order_id ][ (int) $item_id ] = $taxes['shipping_answer'];
			}
		}

		/*
		 * No tax items are saved here. wc_save_order_items(), which fires this hook,
		 * rebuilds the order's tax items from its line items right after, and
		 * Recalculate then recalculates them, so WooCommerce adds one per rate the
		 * order is charged under that rate's own name.
		 */
	}

	/**
	 * The product lines Recalculate moves to their product's current tax class.
	 *
	 * A line keeps the class it was added in, and the order screen posts it back with
	 * every Recalculate. Until the order's tax is locked (see order_tax_is_locked()), a
	 * line whose class was copied from its product follows the product when the product's
	 * own class changes: the line is asked about and taxed in its product's class, and
	 * the answer is saved there.
	 *
	 * Only a line that still has the class it copied, and whose product's own class is no
	 * longer that class (see TAX_CLASS_ORIGIN_META). A class a per-customer filter gave
	 * the line at checkout, or that was set on the line on purpose, stays: the admin's
	 * Recalculate cannot tell what the customer's class would be. So does the class of
	 * a line with no record, saved before it was written, of a line whose product was
	 * deleted, and of one whose product is in a class the store no longer has. So does a
	 * line whose product a woocommerce_product_get_tax_class filter gives another class
	 * than its own in this request: a checkout would not use the product's own class.
	 *
	 * @param WC_Order $order The order, before the form is saved.
	 * @return array<int, string> The new class of each line that moves, by line id.
	 */
	private function find_recalculate_tax_class_moves( $order ) {
		$moves = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$origin = $this->get_order_item_tax_class_origin( $item );
			if ( null === $origin || ! $origin['copied'] || $origin['product_tax_class'] !== (string) $item->get_tax_class() ) {
				continue;
			}

			$product = $item->get_product();
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			// A filter that gives this request another class than the product's own means a
			// checkout would not use the product's own class either: the line stays.
			$tax_class = self::get_product_own_tax_class( $product );
			if ( $tax_class !== (string) $product->get_tax_class() ) {
				continue;
			}
			if ( $tax_class === $origin['product_tax_class'] || ( '' !== $tax_class && ! in_array( $tax_class, WC_Tax::get_tax_class_slugs(), true ) ) ) {
				continue;
			}

			$moves[ (int) $item_id ] = $tax_class;
		}//end foreach

		return $moves;
	}

	/**
	 * A product's own tax class: the one saved on it, which no woocommerce_product_get_tax_class
	 * filter changes. A variation "Same as parent" gives its parent's.
	 *
	 * @param WC_Product $product A product.
	 * @return string The class slug, '' for Standard.
	 */
	private static function get_product_own_tax_class( WC_Product $product ) {
		$tax_class = (string) $product->get_tax_class( 'edit' );
		if ( 'parent' === $tax_class && $product instanceof WC_Product_Variation ) {
			$parent_data = $product->get_parent_data();
			$tax_class   = (string) ( $parent_data['tax_class'] ?? '' );
		}

		return $tax_class;
	}

	/**
	 * Record where a line's tax class came from (see TAX_CLASS_ORIGIN_META) when the line
	 * is added, and when a save changes its class or its product.
	 *
	 * Other saves leave the record as it is, so a line added in Standard whose product
	 * moved to another class since still shows that it copied Standard. A new line that
	 * already carries a record, copied from another line with its class, keeps it, and so
	 * does a line saved empty and then filled that way, as Subscriptions creates a renewal
	 * order's lines. A line whose product was deleted gets none.
	 *
	 * Hooked to woocommerce_before_order_item_object_save by init().
	 *
	 * @param WC_Order_Item|mixed $item The item about to be saved.
	 */
	private function remember_order_item_tax_class_origin( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		if ( $item->get_id() ) {
			// get_data() still holds the saved values until the save applies the changes.
			$saved   = $item->get_data();
			$changes = $item->get_changes();
			$changed = false;
			foreach ( array( 'tax_class', 'product_id', 'variation_id' ) as $prop ) {
				if ( array_key_exists( $prop, $changes ) && (string) $saved[ $prop ] !== (string) $changes[ $prop ] ) {
					$changed = true;
				}
			}
			if ( ! $changed ) {
				return;
			}
			// A line saved empty, then filled from another line with its record, keeps it:
			// Subscriptions adds a renewal order's line first, then copies the subscription's.
			if ( ! (int) $saved['product_id'] && ! (int) $saved['variation_id'] && null !== $this->get_order_item_tax_class_origin( $item ) ) {
				return;
			}
		} elseif ( null !== $this->get_order_item_tax_class_origin( $item ) ) {
			return;
		}//end if

		$product = $item->get_product();
		if ( ! $product instanceof WC_Product ) {
			$item->delete_meta_data( self::TAX_CLASS_ORIGIN_META );
			return;
		}

		$product_tax_class = self::get_product_own_tax_class( $product );
		$item->update_meta_data(
			self::TAX_CLASS_ORIGIN_META,
			array(
				'product_tax_class' => $product_tax_class,
				'copied'            => $product_tax_class === (string) $item->get_tax_class(),
			)
		);
	}

	/**
	 * Where a line's tax class came from, as remember_order_item_tax_class_origin() recorded it.
	 *
	 * @param WC_Order_Item_Product $item A line item.
	 * @return array{product_tax_class: string, copied: bool}|null Null when the line has no record.
	 */
	private function get_order_item_tax_class_origin( WC_Order_Item_Product $item ) {
		$origin = $item->get_meta( self::TAX_CLASS_ORIGIN_META, true, 'edit' );
		if ( ! is_array( $origin ) || ! isset( $origin['product_tax_class'], $origin['copied'] ) || ! is_string( $origin['product_tax_class'] ) ) {
			return null;
		}

		return array(
			'product_tax_class' => $origin['product_tax_class'],
			'copied'            => true === $origin['copied'],
		);
	}

	/**
	 * Move the lines Recalculate found in find_recalculate_tax_class_moves() to their
	 * product's class, once WooCommerce has saved the order screen's form, which sets each
	 * line's saved class again. WooCommerce taxes the lines right after, in their new class.
	 *
	 * Hooked to woocommerce_saved_order_items by init().
	 *
	 * @param mixed $order_id The order whose items were saved.
	 */
	private function move_recalculated_lines_to_product_tax_class( $order_id ) {
		$order_id = absint( $order_id );
		$moves    = $this->recalculate_tax_class_moves[ $order_id ] ?? array();
		unset( $this->recalculate_tax_class_moves[ $order_id ] );

		if ( ! $moves || ! doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) ) {
			return;
		}

		$notes = array();
		foreach ( $moves as $item_id => $tax_class ) {
			$item = WC_Order_Factory::get_order_item( $item_id );
			if ( ! $item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== $order_id ) {
				continue;
			}

			$from = (string) $item->get_tax_class();
			if ( $from === $tax_class ) {
				continue;
			}

			try {
				$item->set_tax_class( $tax_class );
			} catch ( WC_Data_Exception $e ) {
				continue;
			}

			// WooCommerce taxes the line again right after, in its new class: the class it
			// was taxed in is not kept (see remember_order_item_taxed_tax_class()). On a
			// VAT exempt order WooCommerce takes its tax off without firing the hook that
			// would forget it.
			$this->recalculate_moving_item_id = (int) $item_id;
			try {
				$item->save();
			} finally {
				$this->recalculate_moving_item_id = null;
			}

			$notes[ (int) $item_id ] = sprintf(
				/* translators: 1: product name, 2: tax class before, 3: tax class after, such as "Clothing 20010". */
				__( 'Tax class of %1$s changed from %2$s to %3$s to match the product.', 'woocommerce-services' ),
				wp_strip_all_tags( $item->get_name() ),
				$this->get_tax_class_label( $from ),
				$this->get_tax_class_label( $tax_class )
			);
		}//end foreach

		if ( $notes ) {
			$this->recalculate_tax_class_notes[ $order_id ] = $notes;
		}
	}

	/**
	 * Get formatted address for tax calculation.
	 *
	 * Empty fields come back as `false` rather than `''`. That is the historic shape of
	 * this array and `Address::to_legacy_options()` is the single place the choice is
	 * made, so `get_backend_address()` cannot drift away from it.
	 *
	 * @param string|null $location_type Location type: 'base', 'shipping', or 'billing'.
	 *                                   If null, uses default behavior from get_taxable_address().
	 * @return array Address array with to_country, to_state, etc.
	 */
	protected function get_address( $location_type = null ) {
		$taxable_address = $this->get_taxable_address( $location_type );
		$taxable_address = is_array( $taxable_address ) ? $taxable_address : array();

		return Address::from_taxable_tuple( $taxable_address )->to_legacy_options();
	}

	/**
	 * Allow street address to be passed when finding rates
	 *
	 * Despite the name, no street ever reaches `WC_Tax::find_rates()` — it takes no
	 * street argument, and the value this method used to unpack from the tuple was
	 * never read. What the callback actually does is accept a location of *four or
	 * more* elements where `WC_Tax::get_rates_from_location()` accepts exactly four,
	 * so it supplies the rates core skips when this plugin's five-element taxable
	 * address is in play. It is public and hooked on `woocommerce_matched_rates`,
	 * which core fires from the price-display, shipping-tax and coupon paths.
	 *
	 * The lookup arguments now come from the same value object `create_or_update_tax_rate()`
	 * writes with. Before, this method normalised the city but not the state, so it
	 * could not see rows that method had just written: the rate rows existed and
	 * these paths returned nothing for them.
	 *
	 * @param array  $matched_tax_rates Rates core matched; replaced wholesale.
	 * @param string $tax_class         Tax class slug.
	 * @return array
	 */
	public function allow_street_address_for_matched_rates( $matched_tax_rates, $tax_class = '' ) {
		$tax_class = sanitize_title( $tax_class );
		$location  = WC_Tax::get_tax_location( $tax_class );

		if ( ! is_array( $location ) || count( $location ) < 4 ) {
			return array();
		}

		return WC_Tax::find_rates( Address::from_taxable_tuple( $location )->to_find_rates_args( $tax_class ) );
	}

	/**
	 * Strip the jurisdiction prefix from a tax rate label when taxes are displayed itemized.
	 *
	 * @param string $rate_name The tax rate label.
	 *
	 * @return string The cleaned-up tax rate label.
	 */
	public function cleanup_tax_label( $rate_name ) {

		if ( ! $this->is_itemized_tax_display ) {
			return $rate_name;
		}

		$label_parts = explode( ' : ', $rate_name );
		$clean_label = ! empty( $label_parts[1] ) ? $label_parts[1] : $label_parts[0];

		return $clean_label;
	}

	/**
	 * Aggregate tax totals by label.
	 *
	 * When items are taxed at different locations (e.g., services at store address,
	 * products at customer address), this combines taxes with the same label into
	 * a single line for cleaner display.
	 *
	 * Example: Two "County Tax" entries ($0.25 + $0.12) become one "County Tax" ($0.37).
	 *
	 * @param array   $tax_totals Array of tax total objects from WooCommerce.
	 * @param WC_Cart $cart       The cart object.
	 * @return array Aggregated tax totals.
	 */
	public function aggregate_tax_totals( $tax_totals, $cart ) {
		if ( ! is_array( $tax_totals ) || count( $tax_totals ) <= 1 ) {
			return $tax_totals;
		}

		$aggregated = array();

		foreach ( $tax_totals as $code => $tax ) {
			$label = $tax->label;

			if ( isset( $aggregated[ $label ] ) ) {
				// Add to existing entry with same label.
				$aggregated[ $label ]->amount          += $tax->amount;
				$aggregated[ $label ]->formatted_amount = wc_price( $aggregated[ $label ]->amount );
			} else {
				// First entry for this label - clone to avoid modifying original.
				$aggregated[ $label ] = clone $tax;
			}
		}

		return $aggregated;
	}

	/**
	 * Check if local pickup shipping method is selected.
	 *
	 * @return bool
	 */
	protected function is_local_pickup() {
		/**
		 * Filter whether the store base address should be used for tax on local pickup.
		 *
		 * @since 1.8.0
		 *
		 * @param bool $apply Whether to apply base address tax for local pickup.
		 */
		if ( ! apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) ) {
			return false;
		}

		/**
		 * Filter the list of shipping method IDs treated as local pickup.
		 *
		 * @since 1.8.0
		 *
		 * @param array $methods Local pickup shipping method IDs.
		 */
		$local_pickup_methods = apply_filters(
			'woocommerce_local_pickup_methods',
			array( 'legacy_local_pickup', 'local_pickup' )
		);

		if ( function_exists( 'wc_get_chosen_shipping_method_ids' ) ) {
			return count( array_intersect( wc_get_chosen_shipping_method_ids(), $local_pickup_methods ) ) > 0;
		}

		return count(
			array_intersect(
				WC()->session->get( 'chosen_shipping_methods', array() ),
				$local_pickup_methods
			)
		) > 0;
	}

	/**
	 * Group line items by their tax location.
	 *
	 * @param array $line_items      Line items with 'tax_location' key.
	 * @param bool  $is_local_pickup If true, all items grouped under 'base'.
	 * @return array Items grouped by location type.
	 */
	protected function group_items_by_location( $line_items, $is_local_pickup = false ) {
		$groups           = array();
		$default_location = get_option( 'woocommerce_tax_based_on', 'shipping' );

		foreach ( $line_items as $item ) {
			$location              = $is_local_pickup ? 'base' : ( $item['tax_location'] ?? $default_location );
			$groups[ $location ][] = $item;
		}

		return $groups;
	}

	/**
	 * Calculate taxes for items grouped by location.
	 *
	 * @param array $items_by_location Items grouped by location type.
	 * @param float $shipping_amount   Shipping amount.
	 * @return array|false Merged taxes or false if any calculation fails.
	 */
	protected function calculate_taxes_by_location( $items_by_location, $shipping_amount ) {
		$merged_taxes = array(
			'rate_ids'        => array(),
			'line_items'      => array(),
			'shipping_answer' => null,
		);

		// The items that travel with the shipping are the ones its tax depends on.
		$shipping_location = $this->is_local_pickup() ? 'base' : get_option( 'woocommerce_tax_based_on', 'shipping' );

		foreach ( $items_by_location as $location_type => $items ) {
			$address = $this->get_address( $location_type );

			// Shipping only applies to 'shipping' location group.
			// Note: Service fees could be added to 'base' group here in the future.
			$group_shipping = ( 'shipping' === $location_type ) ? $shipping_amount : 0;

			$taxes = $this->calculate_tax(
				array(
					'to_country'      => $address['to_country'],
					'to_state'        => $address['to_state'],
					'to_zip'          => $address['to_zip'],
					'to_city'         => $address['to_city'],
					'to_street'       => $address['to_street'],
					'shipping_amount' => $group_shipping,
					'line_items'      => $items,
				)
			);

			// If any group fails, fail entire calculation.
			if ( false === $taxes ) {
				return false;
			}

			// Using += (array union) is safe here because keys are line item IDs (e.g. "42-abc123")
			// and each item exists in exactly one location group, so keys can't collide across groups.
			// array_merge() would be incorrect as it re-indexes numeric keys.
			$merged_taxes['rate_ids']   += $taxes['rate_ids'];
			$merged_taxes['line_items'] += $taxes['line_items'];

			if ( $location_type === $shipping_location ) {
				$merged_taxes['shipping_answer'] = $taxes['shipping_answer'] ?? null;
			}
		}//end foreach

		// If no group produced any taxes (e.g. all groups were cross-state), return false
		// to preserve backward compatibility with callers that check for false.
		if ( empty( $merged_taxes['rate_ids'] ) && empty( $merged_taxes['line_items'] ) ) {
			return false;
		}

		$this->_log( $merged_taxes );
		return $merged_taxes;
	}

	/**
	 * Get taxable address.
	 *
	 * The address is built through {@see Address}, so country/state casing, the
	 * comma-list postcode split and the city semicolon rules are applied once here
	 * rather than re-derived by each consumer. The return value stays WooCommerce's
	 * positional 5-tuple — `Address` is internal and never crosses the filter.
	 *
	 * When the filter turns a shopper with no address into WooCommerce's estimate at the
	 * store, the store street is added after it runs. See
	 * add_store_street_to_base_location_estimate().
	 *
	 * @param string|null $location_type Location type: 'base', 'shipping', or 'billing'.
	 *                                   If null, uses woocommerce_tax_based_on option with
	 *                                   local pickup override. Null is kept for backward
	 *                                   compatibility - internal code always passes explicit type.
	 * @return array
	 */
	public function get_taxable_address( $location_type = null ) {
		if ( null === $location_type ) {
			// Backward compatibility: external plugins may call without parameter.
			// Internal code always passes explicit location type.
			$tax_based_on = get_option( 'woocommerce_tax_based_on' );
			if ( $this->is_local_pickup() ) {
				$tax_based_on = 'base';
			}
		} else {
			$tax_based_on = $location_type;
		}

		if ( 'base' === $tax_based_on ) {
			$address = Address::from_store_settings( $this->get_store_settings() );
		} elseif ( null === WC()->customer ) {
			$this->_log( 'Warning: WC()->customer is null when resolving ' . $tax_based_on . ' address.' );
			return array( '', '', '', '', '' );
		} elseif ( 'billing' === $tax_based_on ) {
			$address = Address::from_customer_billing( WC()->customer );
		} else {
			$address = Address::from_customer_shipping( WC()->customer );
		}

		// Core only fires this filter with a customer object, and callbacks may require it
		// (WooCommerce 11.4 registers one with two required parameters). With no customer
		// (admin, REST, cron) only the base address gets here: pass an empty guest customer.
		$customer = null === WC()->customer ? new WC_Customer() : WC()->customer;

		/**
		 * Filters the taxable address for a customer. WooCommerce core filter, fired here with
		 * the same arguments as WC_Customer::get_taxable_address(), plus the street at index 4.
		 *
		 * @param array       $taxable_address Country, state, postcode, city and street.
		 * @param WC_Customer $customer        The customer whose address is used.
		 *
		 * @since 3.0.0
		 */
		$taxable_address = apply_filters( 'woocommerce_customer_taxable_address', $address->to_taxable_tuple(), $customer ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.

		if ( 'base' === $tax_based_on ) {
			return $this->add_store_street_to_store_location( $address, $taxable_address );
		}

		return $this->add_store_street_to_base_location_estimate( $address, $taxable_address );
	}

	/**
	 * Add the store street when the filter returned the store's own location without one.
	 *
	 * WooCommerce's filter knows no street, so a pickup location at the store's country,
	 * state, postcode and city would be looked up without one, while the order is looked up
	 * at the store street. The comparison is as exact as in filter_order_tax_address(), so
	 * checkout and Recalculate ask about the same address. A pickup location without a ZIP
	 * is replaced by the store with its city in capitals, which is the store too (see
	 * append_base_address_to_customer_taxable_address()).
	 *
	 * @param Address $store           The store address, before the filter.
	 * @param mixed   $taxable_address The filtered taxable address.
	 * @return mixed The store address in that case, else the filtered address.
	 */
	private function add_store_street_to_store_location( Address $store, $taxable_address ) {
		if ( ! is_array( $taxable_address ) || 4 !== count( $taxable_address ) ) {
			return $taxable_address;
		}

		$tuple    = $store->to_taxable_tuple();
		$filtered = Address::from_taxable_tuple( array_values( $taxable_address ) )->to_taxable_tuple();

		if ( strtoupper( $tuple[3] ) === $filtered[3] && ! $this->is_chosen_pickup_location_address( $filtered ) ) {
			$filtered[3] = $tuple[3];
		}

		return array_slice( $tuple, 0, 4 ) === array_slice( $filtered, 0, 4 ) ? $tuple : $taxable_address;
	}

	/**
	 * Add the store street to WooCommerce's tax estimate at the store.
	 *
	 * Since WooCommerce 11.4, a shopper who has not entered a postcode or city yet, at the
	 * default customer location "Shop base address", is taxed at the store: a callback on
	 * `woocommerce_customer_taxable_address` fills in the store postcode and city. It leaves
	 * the street empty, so TaxJar would be asked about the store's postcode and city
	 * rather than the store itself.
	 *
	 * When the filtered address is the store's country, state, postcode and city, with
	 * no street, and the shopper entered none of the postcode, city and street, this adds
	 * the store street. TaxJar then gets the address local pickup sends, so it answers
	 * the store's exact rate. Any other address is returned as it is.
	 *
	 * @param Address $shopper         The shopper's address, before the filter.
	 * @param mixed   $taxable_address The filtered taxable address.
	 * @return mixed The filtered address, with the store street at index 4 in that case.
	 */
	private function add_store_street_to_base_location_estimate( Address $shopper, $taxable_address ) {
		if ( ! is_array( $taxable_address ) || count( $taxable_address ) < 4 ) {
			return $taxable_address;
		}

		if ( '' !== $shopper->postcode() || '' !== $shopper->city() || '' !== $shopper->street() ) {
			return $taxable_address;
		}

		$tuple    = array_values( $taxable_address );
		$filtered = Address::from_taxable_tuple( $tuple );
		$store    = Address::from_store_settings( $this->get_store_settings() );

		$postcode = wc_normalize_postcode( $filtered->postcode() );
		$city     = wc_strtoupper( $filtered->city() );

		if (
			'' === $store->street()
			|| '' !== $filtered->street()
			|| ( '' === $postcode && '' === $city )
			|| $filtered->country() !== $store->country()
			|| $filtered->state() !== $store->state()
			|| wc_normalize_postcode( $store->postcode() ) !== $postcode
			|| wc_strtoupper( $store->city() ) !== $city
		) {
			return $taxable_address;
		}

		$tuple[4] = $store->street();

		return $tuple;
	}

	/**
	 * Get address details of customer for backend orders
	 *
	 * Derived from the TaxJar plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/4b481f5/includes/class-wc-taxjar-integration.php#L607
	 *
	 * Sanitization (and the `wp_unslash()` that used to be missing here) now lives in
	 * `Address::from_post_request()`, and the empty-field representation comes from
	 * `Address::to_legacy_options()` — the same one `get_address()` uses, so the cart and
	 * admin-recalculate paths can no longer put different values on the wire for the
	 * same empty input.
	 *
	 * Security: WooCommerce has already verified the nonce and capability by the time
	 * `woocommerce_before_save_order_items` fires.
	 *
	 * This method used to `strtoupper()` postcode, city and street on top of that,
	 * which `get_address()` did not — the same order recalculated from the admin and
	 * from the cart put differently-cased values on the wire. The casing was kept only
	 * because the city feeds the `wp_woocommerce_tax_rates` city column; now that the
	 * rate-table seam upper-cases the city at both the write and the lookup, nothing
	 * downstream depends on it and the two paths agree.
	 *
	 * @return array
	 */
	protected function get_backend_address() {
		return Address::from_post_request()->to_legacy_options();
	}

	/**
	 * Fill in the street when an order-items request arrived without one.
	 *
	 * Core's Recalculate button and line-item delete both post country, state, postcode
	 * and city, and the order-screen script (`client/new-order-taxjar.js`) adds `street`
	 * to each. When that script did not run (not loaded, stopped by another script's
	 * error, or another handler replaced the request data), the key is missing and
	 * TaxJar would get no street.
	 *
	 * The order's saved street is used only when the posted address matches the saved
	 * address on the side core read it from. Otherwise the merchant edited the address
	 * without saving the order, and pairing the new ZIP with the old street would be
	 * worse than sending no street. A street posted empty is the merchant's input and is
	 * left alone.
	 *
	 * @param array|mixed   $address Backend address in the `to_*` shape from `get_backend_address()`.
	 * @param WC_Order|bool $order   Order being recalculated.
	 * @return array|mixed The address, with `to_street` filled when it was safe to.
	 */
	private function fill_missing_backend_street( $address, $order ) {
		// Core verified the nonce and capability before woocommerce_before_save_order_items.
		if ( isset( $_POST['street'] ) || ! is_array( $address ) || ! empty( $address['to_street'] ) || ! $order instanceof WC_Order ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return $address;
		}

		$posted = Address::from_options( $address );
		if ( '' === $posted->country() ) {
			return $address;
		}

		// Core picks the side from the shipping country field as it stands in the form;
		// we only have the saved one. They differ if the merchant blanks or fills in that
		// field without saving, and when billing and shipping share a town the four posted
		// fields can't tell us which side they came from, so we can pair a billing
		// address with the shipping street. We still guess rather than send no street,
		// since a missing street is the bug this fallback exists to avoid.
		$type  = ( 'shipping' === get_option( 'woocommerce_tax_based_on' ) && '' !== (string) $order->get_shipping_country() ) ? 'shipping' : 'billing';
		$saved = Address::from_order( $order, $type );

		if ( '' === $saved->street()
			|| $saved->country() !== $posted->country()
			|| $saved->state() !== $posted->state()
			|| $saved->postcode() !== $posted->postcode()
			|| $saved->city() !== $posted->city()
		) {
			$this->_log( 'Order items were saved without a street and the posted address does not match the saved ' . $type . ' address; calculating without a street.' );
			return $address;
		}

		$this->_log( 'Order items were saved without a street; using the saved ' . $type . ' street.' );
		$address['to_street'] = $saved->street();

		return $address;
	}

	/**
	 * The order as WooCommerce taxes it after the order screen saves its items.
	 *
	 * Recalculate and a deletion post the items form, and WooCommerce saves it before it
	 * taxes the order, so a shipping method changed in the form decides where the order
	 * is taxed: WC_Abstract_Order::get_tax_location() and woocommerce_order_get_tax_location
	 * read the saved methods. A deletion then deletes its lines before it taxes the
	 * order. This runs before that save, so it returns a copy of the order with the
	 * posted methods set on copies of their lines and the lines being deleted left out.
	 * The order and its lines are not changed. With nothing to change, the order itself
	 * is returned.
	 *
	 * As wc_save_order_items() does, only the shipping lines listed in shipping_method_id[]
	 * are saved: each gets its posted shipping_method, or no method when none is posted.
	 * Core unslashes each method again after parsing the form, so it is unslashed here too.
	 * A method posted for a line that is not listed is not saved, so it is ignored here.
	 *
	 * @param WC_Order $order The order.
	 * @return WC_Order
	 */
	private function get_backend_order_to_tax( $order ) {
		$posted = array();
		// Core verified the nonce and capability before woocommerce_before_save_order_items.
		if ( isset( $_POST['items'] ) && is_string( $_POST['items'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$items = array();
			parse_str( wp_unslash( $_POST['items'] ), $items ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed like core's wc_save_order_items() input; each value is cleaned below.
			$methods = isset( $items['shipping_method'] ) && is_array( $items['shipping_method'] ) ? $items['shipping_method'] : array();
			$listed  = isset( $items['shipping_method_id'] ) && is_array( $items['shipping_method_id'] ) ? $items['shipping_method_id'] : array();
			foreach ( $listed as $listed_id ) {
				if ( ! is_string( $listed_id ) && ! is_int( $listed_id ) ) {
					continue;
				}
				$method                         = isset( $methods[ $listed_id ] ) ? wc_clean( wp_unslash( $methods[ $listed_id ] ) ) : '';
				$posted[ absint( $listed_id ) ] = is_string( $method ) ? $method : '';
			}
		}

		$copy = null;
		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$method_id = $posted[ $item_id ] ?? $item->get_method_id();
			if ( $method_id === $item->get_method_id() ) {
				continue;
			}
			$copy = $copy ?? clone $order;
			$line = clone $item;
			$line->set_method_id( $method_id );
			$copy->add_item( $line );
		}

		foreach ( $this->get_backend_deleted_item_ids() as $item_id ) {
			$copy = $copy ?? clone $order;
			$copy->remove_item( $item_id );
		}

		return $copy ?? $order;
	}

	/**
	 * Ids of the order lines being deleted from the order screen in this request.
	 *
	 * WC_AJAX::remove_order_item() saves the posted form, deletes these lines, then
	 * taxes the order.
	 *
	 * @return int[]
	 */
	private function get_backend_deleted_item_ids() {
		// Core verified the nonce and capability before woocommerce_before_save_order_items.
		if ( ! doing_action( 'wp_ajax_woocommerce_remove_order_item' ) || ! isset( $_POST['order_item_ids'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return array();
		}

		return array_map( 'absint', array_filter( (array) wp_unslash( $_POST['order_item_ids'] ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each id is cast with absint().
	}

	/**
	 * The address WooCommerce taxes an order at on the order screen when it is taxed at the store.
	 *
	 * WC_Abstract_Order::get_tax_location() takes the store address, then applies
	 * woocommerce_order_get_tax_location. A Block checkout pickup order is moved there
	 * to its pickup location (the _pickup_location_address on its shipping line).
	 *
	 * @param WC_Order $order The order as core taxes it; see get_backend_order_to_tax().
	 * @return array Address in the `to_*` shape of get_backend_address().
	 */
	private function get_backend_store_tax_address( $order ) {
		return $this->filter_order_tax_address( Address::from_store_settings( $this->get_store_settings() ), $order )->to_legacy_options();
	}

	/**
	 * Read the TaxJar product tax code encoded in a tax class slug.
	 *
	 * Stores map a class to a TaxJar category by ending its name with the code, so
	 * "Digital Goods 31000" slugs to `digital-goods-31000` and "SaaS 81162000A0000"
	 * to `saas-81162000a0000`. The code is the last segment, whatever the class
	 * name's word count. Both line item builders go through here so checkout and an
	 * admin order recalculation price the same code.
	 *
	 * The segment counts as a code when it has the shape of one on TaxJar's list:
	 * 5 digits (`31000`, and `99999` for exempt), 8 digits (`10105001`), or 7 or 8
	 * digits, a letter and 4 digits (`81162000A0000`, `4914606A0001`). Any other
	 * word or number, such as the `2` in "Rate 2", is not sent. TaxJar's codes are
	 * case-sensitive and the slug is lower case, so the code is sent in upper case.
	 *
	 * @param string $tax_class Tax class slug ('' for Standard).
	 *
	 * @return string The code, or '' if the slug does not end in one.
	 */
	private static function get_product_tax_code_from_tax_class( $tax_class ) {
		$segments = explode( '-', (string) $tax_class );
		$code     = (string) end( $segments );

		if ( ! preg_match( '/^(?:[0-9]{5}|[0-9]{8}|[0-9]{7,8}[a-z][0-9]{4})$/i', $code ) ) {
			return '';
		}

		return strtoupper( $code );
	}

	/**
	 * Get line items at checkout
	 *
	 * Based on the TaxJar plugin, with canonical line item IDs added.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/96b5d57/includes/class-wc-taxjar-integration.php#L645
	 *
	 * @param WC_Cart $wc_cart_object Cart object.
	 *
	 * @return array Line items keyed by cart item key. Each item's 'id' is the
	 *               canonical TaxJar line item ID, not the cart item key.
	 */
	protected function get_line_items( $wc_cart_object ) {
		$line_items                   = array();
		$this->non_taxable_line_items = array();
		$this->line_item_tax_classes  = array();
		$default_location             = get_option( 'woocommerce_tax_based_on', 'shipping' );

		foreach ( $wc_cart_object->get_cart() as $cart_item_key => $cart_item ) {
			$product       = $cart_item['data'];
			$id            = $product->get_id();
			$quantity      = $cart_item['quantity'];
			$unit_price    = wc_format_decimal( $product->get_price() );
			$line_subtotal = wc_format_decimal( $cart_item['line_subtotal'] );
			$discount      = wc_format_decimal( $cart_item['line_subtotal'] - $cart_item['line_total'] );
			$tax_code      = self::get_product_tax_code_from_tax_class( $product->get_tax_class() );

			if ( 'shipping' !== $product->get_tax_status() && ( ! $product->is_taxable() || 'zero-rate' == sanitize_title( $product->get_tax_class() ) ) ) {
				$tax_code = '99999';
			}

			// WC_Cart_Totals gates item tax on is_taxable(), which is filterable, so a
			// product can be untaxed while still reporting Tax Status "taxable". Record
			// the decision here rather than re-deriving it from the response, where the
			// two can disagree and a 0% line ends up overwriting a shared rate row.
			//
			// The 'shipping' exclusion mirrors the exempt branch directly above, and has
			// to: a "Shipping only" product is excluded there, so this path sends it to
			// TaxJar as taxable and its breakdown line comes back with a real, non-zero
			// rate. Recording it would make get_itemized_tax_rates() skip that write --
			// the one case where skipping discards good data instead of preventing a 0%
			// clobber. WooCommerce applies no *item* tax to such a product, but the row
			// still matters: it carries `tax_rate_shipping`, and with the default
			// `woocommerce_shipping_tax_class = 'inherit'` WooCommerce resolves the
			// shipping tax class to this product's class and looks the rate up there.
			// TaxJar's own shipping write only ever covers the standard class.
			//
			// The backend order path records on `'taxable' !== $tax_status` instead, and
			// that is correct rather than inconsistent: there the same condition is what
			// sets the 99999 exempt code, so it too records exactly what it emitted.
			if ( 'shipping' !== $product->get_tax_status() && ! $product->is_taxable() ) {
				$this->non_taxable_line_items[ $id . '-' . $cart_item_key ] = true;
			}

			// Get WC Subscription sign-up fees for calculations. Only the initial cart is priced
			// this way. Subscriptions sets the calculation type back to 'none' before this hook
			// runs for a recurring cart, so check the cart's own key as well. Pricing a recurring
			// cart here would also unset the free trial Subscriptions gives a synced product while
			// it totals its recurring carts, and the initial order would then charge shipping.
			if ( class_exists( 'WC_Subscriptions_Cart' ) && empty( $wc_cart_object->recurring_cart_key ) ) {
				if ( 'none' == WC_Subscriptions_Cart::get_calculation_type() ) {
					if ( class_exists( 'WC_Subscriptions_Synchroniser' ) ) {
						WC_Subscriptions_Synchroniser::maybe_set_free_trial();
					}
					$unit_price = WC_Subscriptions_Cart::set_subscription_prices_for_calculation( $unit_price, $product );
					if ( class_exists( 'WC_Subscriptions_Synchroniser' ) ) {
						WC_Subscriptions_Synchroniser::maybe_unset_free_trial();
					}
				}
			}

			/**
			 * Filter the tax location type for a line item.
			 *
			 * Allows plugins to specify where a product should be taxed.
			 * For example, service products (bookings) can be taxed at the shop
			 * base address instead of the customer's shipping address.
			 *
			 * @since 3.4.0
			 *
			 * @param string     $location Tax location type: 'base', 'shipping', or 'billing'.
			 * @param WC_Product $product  The product being taxed.
			 */
			$tax_location = apply_filters( 'woocommerce_tax_line_item_location', $default_location, $product );

			if ( $tax_location !== $default_location ) {
				$this->_log( 'Tax location override for product ' . $id . ': ' . $default_location . ' -> ' . $tax_location );
			}

			// A malformed price reduces to '' or '-', which is fatal in the totals arithmetic. A 0 is legitimate.
			if ( is_numeric( $unit_price ) ) {
				$line_items[ $cart_item_key ] = array(
					'id'               => $id,
					'quantity'         => $quantity,
					'product_tax_code' => $tax_code,
					'unit_price'       => $unit_price,
					'discount'         => $discount,
					'tax_location'     => $tax_location,
				);
			} else {
				// A cart left with no numeric line sends no request, so this is its only trace.
				$this->_log( 'Skipping line item for product ' . $id . ': non-numeric price "' . $unit_price . '"' );
			}
		}//end foreach

		// Re-keys $non_taxable_line_items and $line_item_tax_classes onto the
		// canonical ids as it goes.
		$line_items = $this->assign_canonical_line_item_ids( $line_items );

		return $line_items;
	}

	/**
	 * Get line items for backend orders
	 *
	 * Based on the TaxJar plugin, with canonical line item IDs added.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/96b5d57/includes/class-wc-taxjar-integration.php#L695
	 *
	 * @param WC_Order $order Order object.
	 *
	 * @return array Line items keyed by order item ID. Each item's 'id' is the
	 *               canonical TaxJar line item ID, not the order item ID.
	 */
	protected function get_backend_line_items( $order ) {
		$line_items                   = array();
		$this->backend_tax_classes    = array();
		$this->non_taxable_line_items = array();
		$this->line_item_tax_classes  = array();
		$default_location             = get_option( 'woocommerce_tax_based_on', 'shipping' );

		foreach ( $order->get_items() as $item_key => $item ) {
			if ( is_object( $item ) ) {
				// Woo 3.0+
				// A variation is sent under its own id, as the cart sends it, and its order
				// item is matched back to its line by that id. The class its answer is
				// written to is the line's own, recorded below: a line keeps the class it
				// was added in, which can differ from its product's class today.
				$id         = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				$quantity   = $item->get_quantity();
				$unit_price = empty( $quantity ) ? $item->get_subtotal() : wc_format_decimal( $item->get_subtotal() / $quantity );
				$discount   = wc_format_decimal( $item->get_subtotal() - $item->get_total() );
				// Recalculate moves the line to its product's class first, see
				// find_recalculate_tax_class_moves().
				$tax_class_name = $this->recalculate_tax_class_moves[ (int) $order->get_id() ][ (int) $item_key ] ?? $item->get_tax_class();
				$tax_status     = $item->get_tax_status();
				$product        = $item->get_product();
			} else {
				// Woo 2.6.
				$id             = $item['product_id'];
				$quantity       = $item['qty'];
				$unit_price     = empty( $quantity ) ? $item['line_subtotal'] : wc_format_decimal( $item['line_subtotal'] / $quantity );
				$discount       = wc_format_decimal( $item['line_subtotal'] - $item['line_total'] );
				$tax_class_name = $item['tax_class'];
				$product        = $order->get_product_from_item( $item );
				$tax_status     = $product ? $product->get_tax_status() : 'taxable';
			}//end if
			$this->backend_tax_classes[ $id ]                     = $tax_class_name;
			$this->line_item_tax_classes[ $id . '-' . $item_key ] = $tax_class_name;
			$tax_code = self::get_product_tax_code_from_tax_class( $tax_class_name );
			if ( 'taxable' !== $tax_status ) {
				$tax_code = '99999';

				// WC_Order_Item::calculate_taxes() gates item tax on the raw tax status,
				// so the order path records exactly what it emitted as exempt. See the
				// matching note in get_line_items() for why this is recorded, not derived.
				$this->non_taxable_line_items[ $id . '-' . $item_key ] = true;
			} elseif ( 'zero-rate' === sanitize_title( $tax_class_name ) ) {
				// Checkout sends the built-in Zero rate class as exempt too, and does not
				// record it: the 0% TaxJar returns belongs in that class's rate row.
				$tax_code = '99999';
			}

			/**
			 * This filter is documented in get_line_items()
			 *
			 * @since 3.4.0
			 */
			$tax_location = apply_filters( 'woocommerce_tax_line_item_location', $default_location, $product );

			if ( $tax_location !== $default_location ) {
				$this->_log( 'Tax location override for product ' . $id . ': ' . $default_location . ' -> ' . $tax_location );
			}

			if ( $unit_price ) {
				$line_items[ $item_key ] = array(
					'id'               => $id,
					'quantity'         => $quantity,
					'product_tax_code' => $tax_code,
					'unit_price'       => $unit_price,
					'discount'         => $discount,
					'tax_location'     => $tax_location,
				);
			}
		}//end foreach

		// Re-keys $non_taxable_line_items and $line_item_tax_classes onto the
		// canonical ids as it goes.
		$line_items = $this->assign_canonical_line_item_ids( $line_items );

		return $line_items;
	}

	/**
	 * Find a line item by its ID.
	 *
	 * @param string $id         The line item ID to find.
	 * @param array  $line_items Line items to search.
	 *
	 * @return array|null The matching line item, or null if not found.
	 */
	protected function get_line_item( $id, $line_items ) {
		foreach ( $line_items as $line_item ) {
			if ( $line_item['id'] === $id ) {
				return $line_item;
			}
		}
		return null;
	}

	/**
	 * Replace each line item's product ID with a canonical TaxJar line item ID.
	 *
	 * The cart path used to key line items by WooCommerce's cart item key and the
	 * order path by the numeric order item ID, so the same basket produced two
	 * different request bodies — and therefore two different cache keys — depending
	 * on which path built it. TaxJar treats `id` as an opaque echo field, so the two
	 * paths can agree on one value derived purely from the tax-relevant inputs:
	 * product, tax code, quantity, unit price, discount and tax location.
	 *
	 * Format is `<product_id>-<fingerprint>-<occurrence>`. The product ID stays the
	 * first `-` segment because `get_itemized_tax_rates()` recovers the product from
	 * it, and `override_cart_item_tax_rates()` / `override_order_item_taxes()` match
	 * on the `<product_id>-` prefix. The occurrence counter keeps two otherwise
	 * identical lines — an order can legitimately hold the same product twice at the
	 * same price — distinct, so neither loses its rate.
	 *
	 * Rewriting the ids invalidates `$non_taxable_line_items`, which callers record
	 * while ids are still context-specific but `get_itemized_tax_rates()` reads back
	 * under the canonical id. So this method re-keys that map itself rather than
	 * leaving each caller to repair it afterwards: the map is never observable in the
	 * stale keying, and a future caller inherits the invariant instead of having to
	 * remember it. Callers reset the map before building, so replacing it wholesale
	 * here is safe — an entry whose line item did not survive into $line_items (the
	 * order path skips zero-priced lines) is dropped, exactly as before. The same goes
	 * for `$line_item_tax_classes`.
	 *
	 * @since 3.6.12
	 *
	 * @param array $line_items Line items whose 'id' is currently the bare product ID.
	 *
	 * @return array The same array with 'id' expanded to the canonical ID.
	 */
	private function assign_canonical_line_item_ids( array $line_items ): array {
		$occurrences = array();
		$non_taxable = array();
		$tax_classes = array();

		foreach ( $line_items as $key => $line_item ) {
			$product_id = $line_item['id'];

			$fingerprint = hash(
				'md5',
				(string) wp_json_encode(
					array(
						'product_id'       => (string) $product_id,
						'product_tax_code' => $this->normalize_cache_string( $line_item['product_tax_code'] ),
						'quantity'         => $this->normalize_cache_number( $line_item['quantity'] ),
						'unit_price'       => $this->normalize_cache_number( $line_item['unit_price'] ),
						'discount'         => $this->normalize_cache_number( $line_item['discount'] ),
						'tax_location'     => $this->normalize_cache_string( $line_item['tax_location'] ),
					)
				)
			);

			$occurrences[ $fingerprint ] = isset( $occurrences[ $fingerprint ] ) ? $occurrences[ $fingerprint ] + 1 : 0;

			$canonical_id = $product_id . '-' . substr( $fingerprint, 0, 12 ) . '-' . $occurrences[ $fingerprint ];

			if ( isset( $this->non_taxable_line_items[ $product_id . '-' . $key ] ) ) {
				$non_taxable[ $canonical_id ] = true;
			}
			if ( isset( $this->line_item_tax_classes[ $product_id . '-' . $key ] ) ) {
				$tax_classes[ $canonical_id ] = $this->line_item_tax_classes[ $product_id . '-' . $key ];
			}

			$line_items[ $key ]['id'] = $canonical_id;
		}//end foreach

		$this->non_taxable_line_items = $non_taxable;
		$this->line_item_tax_classes  = $tax_classes;

		return $line_items;
	}

	/**
	 * Normalize a string for cache-key purposes.
	 *
	 * Trims, collapses runs of whitespace and upper-cases, so that "beverly hills",
	 * "Beverly  Hills" and "Beverly Hills " all hash the same. Used only to derive
	 * cache keys and line item fingerprints — never to build the request sent to
	 * TaxJar, which keeps the merchant's values verbatim.
	 *
	 * @since 3.6.12
	 *
	 * @param mixed $value Value to normalize.
	 *
	 * @return string
	 */
	private function normalize_cache_string( $value ): string {
		if ( is_bool( $value ) ) {
			$value = $value ? '1' : '0';
		}

		if ( ! is_scalar( $value ) && null !== $value ) {
			return '';
		}

		$value = preg_replace( '/\s+/u', ' ', trim( (string) $value ) );

		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
	}

	/**
	 * Normalize a numeric value for cache-key purposes.
	 *
	 * Amounts reach the request body as `wc_format_decimal()` strings with varying
	 * precision, so 5, "5" and "5.00" are the same money but three different bytes.
	 * Collapses them to one representation. Non-numeric input is left to
	 * normalize_cache_string() so a value that is not really a number cannot be
	 * silently reinterpreted — notably ZIP codes, where "01234" must never become
	 * "1234".
	 *
	 * @since 3.6.12
	 *
	 * @param mixed $value Value to normalize.
	 *
	 * @return string
	 */
	private function normalize_cache_number( $value ): string {
		if ( ! is_numeric( $value ) ) {
			return $this->normalize_cache_string( $value );
		}

		$normalized = number_format( (float) $value, 6, '.', '' );

		if ( false !== strpos( $normalized, '.' ) ) {
			$normalized = rtrim( rtrim( $normalized, '0' ), '.' );
		}

		// rtrim() eats the whole string for 0.000000, and -0 is still 0.
		if ( '' === $normalized || '-' === $normalized || '-0' === $normalized ) {
			$normalized = '0';
		}

		return $normalized;
	}

	/**
	 * Build the cache signature for a TaxJar request body.
	 *
	 * Hashing the raw JSON makes the cache byte-sensitive: a differently-cased city,
	 * a stray double space in a street address or "5" versus "5.00" for the same
	 * price all miss a cache entry that would have answered correctly. This projects
	 * the body onto a canonical form first — whitespace and case folded, amounts
	 * given one representation, key order fixed, line items sorted — so equivalent
	 * requests share one entry.
	 *
	 * Only the cache key is derived from this. The body sent to TaxJar is untouched.
	 *
	 * @since 3.6.12
	 *
	 * @param string $json Encoded TaxJar request body.
	 *
	 * @return string Canonical signature, or the input unchanged if it will not decode.
	 */
	private function get_cache_signature( $json ): string {
		$body = json_decode( (string) $json, true );

		if ( ! is_array( $body ) ) {
			return (string) $json;
		}

		return (string) wp_json_encode( $this->canonicalize_cache_payload( $body ) );
	}

	/**
	 * Recursively canonicalize a request body for cache-key derivation.
	 *
	 * Numeric normalization is applied by field name rather than by looking at the
	 * value, because several address fields hold digit-only strings that must keep
	 * their exact form (a leading-zero ZIP above all).
	 *
	 * @since 3.6.12
	 *
	 * @param mixed  $value Value to canonicalize.
	 * @param string $key   Key the value was found under.
	 *
	 * @return mixed
	 */
	private function canonicalize_cache_payload( $value, $key = '' ) {
		$numeric_fields = array( 'amount', 'shipping', 'quantity', 'unit_price', 'discount' );

		if ( is_array( $value ) ) {
			$canonical = array();

			foreach ( $value as $child_key => $child_value ) {
				$canonical[ $child_key ] = $this->canonicalize_cache_payload( $child_value, (string) $child_key );
			}

			if ( wp_is_numeric_array( $canonical ) ) {
				// Lists (line items, nexus addresses) carry no meaning in their order,
				// so sort them to keep the signature independent of how they were built.
				usort(
					$canonical,
					function ( $first, $second ) {
						return strcmp( (string) wp_json_encode( $first ), (string) wp_json_encode( $second ) );
					}
				);
			} else {
				ksort( $canonical );
			}

			return $canonical;
		}//end if

		if ( in_array( $key, $numeric_fields, true ) ) {
			return $this->normalize_cache_number( $value );
		}

		return $this->normalize_cache_string( $value );
	}

	/**
	 * Override tax rates for individual cart items.
	 *
	 * This filter intercepts WooCommerce's tax rate lookup and returns
	 * the correct rates for each item based on its tax location (base vs shipping).
	 * This enables mixed carts where some items are taxed at the store address
	 * and others at the customer's shipping address.
	 *
	 * @param array  $item_tax_rates Tax rates found by WooCommerce's native lookup.
	 * @param object $item           Cart item object with product, quantity, etc.
	 * @param object $cart           The WC_Cart object.
	 * @return array Tax rates to use for this item.
	 */
	public function override_cart_item_tax_rates( $item_tax_rates, $item, $cart ) {
		// Only override if we have calculated rate IDs from TaxJar.
		if ( empty( $this->response_rate_ids ) || ! is_array( $this->response_rate_ids ) ) {
			return $item_tax_rates;
		}

		// Get the product ID and cart item key to build the line_item_key.
		$product = $item->product ?? null;
		if ( ! $product ) {
			return $item_tax_rates;
		}

		$product_id = $product->get_id();

		// The line this cart item was sent as. Without a record of it, fall back to the
		// first line for the product: format is "product_id-fingerprint-occurrence", and
		// the trailing "-" keeps product 1 from matching "10-xyz".
		$cart_item_key = isset( $item->key ) && is_scalar( $item->key ) ? (string) $item->key : '';
		$line_item_key = $this->response_cart_item_keys[ $cart_item_key ] ?? null;
		if ( null === $line_item_key ) {
			foreach ( array_keys( $this->response_rate_ids ) as $response_key ) {
				if ( strpos( (string) $response_key, $product_id . '-' ) === 0 ) {
					$line_item_key = (string) $response_key;
					break;
				}
			}
		}

		$matching_rate_ids = null === $line_item_key ? null : ( $this->response_rate_ids[ $line_item_key ] ?? null );

		// TaxJar answered every rate of the line at 0%. WooCommerce's rates would be the
		// rows', which hold another order's rate or a merchant's state-wide one.
		if ( array() === $matching_rate_ids ) {
			return array();
		}

		if ( empty( $matching_rate_ids ) || ! is_array( $matching_rate_ids ) ) {
			return $item_tax_rates;
		}

		// The line's own percentages, as the order uses: rows are shared by every product
		// in a tax class and hold the highest rate a line answered, or shipping's own
		// (see get_rate_to_store()).
		$response_line = $this->response_line_items[ $line_item_key ] ?? null;
		$tax_rates     = $this->get_looked_up_rates( $matching_rate_ids, $response_line );

		// TaxJar taxed none of the line: no rates, or WooCommerce's would tax it from the rows.
		if ( is_object( $response_line ) && ! self::answer_taxes_line( $response_line ) ) {
			return array();
		}

		// Return our rates if we found any, otherwise fall back to WooCommerce's.
		return ! empty( $tax_rates ) ? $tax_rates : $item_tax_rates;
	}

	/**
	 * Re-apply TaxJar-calculated taxes to order items after WooCommerce recalculates them.
	 *
	 * When the Store API creates an order from a cart, it calls $order->calculate_taxes()
	 * which looks up tax rates using the customer's address. For mixed-location carts
	 * (some items taxed at base, others at customer address), the customer-address lookup
	 * can zero out taxes for base-taxed items. This hook restores the correct TaxJar rates.
	 *
	 * @param WC_Order_Item $item             The order item.
	 * @param array         $calculate_tax_for Tax calculation arguments.
	 */
	public function override_order_item_taxes( $item, $calculate_tax_for ) {
		// An admin recalculation looked this item up in calculate_backend_totals().
		$admin_lookup = $this->take_admin_recalculation_rate_ids( $item );
		if ( null !== $admin_lookup ) {
			$this->set_order_item_taxes_from_rate_ids( $item, $admin_lookup['rate_ids'], $admin_lookup['line'] );
			return;
		}

		// A line with no price is not sent to TaxJar (see get_backend_line_items()), so the
		// order's lookup has no answer for it. Its tax is $0 at any rate: it gets none,
		// instead of a $0 tax under each rate row WooCommerce found. Also when no line has
		// a price and the order has no shipping, so TaxJar has nothing to be asked about.
		$order_id = (int) $item->get_order_id();
		if ( $item instanceof \WC_Order_Item_Product && ( isset( $this->orders_answered_in_request[ $order_id ] ) || isset( $this->orders_looked_up_in_request[ $order_id ] ) ) && 0.0 === (float) $item->get_subtotal() && 0.0 === (float) $item->get_total() ) {
			$item->set_taxes( false );
			return;
		}

		// Only act on TaxJar's answers from this request. A cart whose every line was answered
		// as exempt has answers but no rate ids, and must not be taxed from the rows below.
		if ( ! is_array( $this->response_rate_ids ) || ( empty( $this->response_rate_ids ) && empty( $this->response_line_items ) ) ) {
			return;
		}

		// Only override product line items.
		if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
			return;
		}

		$line_item_key = $this->find_order_item_line_key( $item );

		// No match means this item wasn't TaxJar-calculated (e.g. cross-state) — leave as-is.
		if ( null === $line_item_key ) {
			return;
		}

		$this->order_items_answered_in_request[ spl_object_id( $item ) ] = true;

		$matching_rate_ids = $this->response_rate_ids[ $line_item_key ] ?? null;
		$matching_line     = $this->response_line_items[ $line_item_key ] ?? null;

		if ( empty( $matching_rate_ids ) || ! is_array( $matching_rate_ids ) ) {
			// A line sent as exempt writes no rows, so WooCommerce taxed it from rows another
			// line wrote. That includes a line checkout sends as exempt on its second pass,
			// because TaxJar answered 0% for it on the first.
			// The item gets no tax and no tax line, also when no line on the order was taxed.
			if ( is_object( $matching_line ) && isset( $matching_line->combined_tax_rate ) && 0.0 === (float) $matching_line->combined_tax_rate ) {
				$item->set_taxes( false );
			}
			return;
		}

		$this->set_order_item_taxes_from_rate_ids( $item, $matching_rate_ids, $matching_line );
	}

	/**
	 * Tax a shipping rate from what the cart's lookup said about shipping.
	 *
	 * Runs for every method offered, at its own price, on the pass after the lookup:
	 * calculate_totals() clears the saved package rates so they are worked out again.
	 *
	 * @internal Hooked to woocommerce_calc_shipping_tax.
	 *
	 * @param mixed $taxes Taxes WooCommerce worked out from the rate table.
	 * @param mixed $price Price of the shipping rate.
	 * @return mixed
	 */
	public function override_cart_shipping_taxes( $taxes, $price ) {
		$answer = $this->response_shipping_answer;

		if ( ! is_array( $answer ) || ! is_numeric( $price ) || ! $this->is_shipping_answer_for_address( $answer, Address::from_taxable_tuple( WC_Tax::get_tax_location() ) ) ) {
			return $taxes;
		}

		/**
		 * Filters whether shipping prices include tax. A WooCommerce core filter, applied
		 * here as WC_Tax::calc_shipping_tax() applies it.
		 *
		 * @since 3.7.8 Applied by this plugin.
		 *
		 * @param bool $shipping_prices_include_tax Whether they do. Default false.
		 */
		if ( wc_string_to_bool( apply_filters( 'woocommerce_shipping_prices_include_tax', false ) ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
			return WC_Tax::calc_inclusive_tax( (float) $price, $answer['rates'] );
		}

		return WC_Tax::calc_exclusive_tax( (float) $price, $answer['rates'] );
	}

	/**
	 * Tax an order's shipping line from what a lookup said about shipping.
	 *
	 * @internal Hooked to woocommerce_order_item_shipping_after_calculate_taxes.
	 *
	 * @param WC_Order_Item_Shipping $item              The shipping line.
	 * @param array                  $calculate_tax_for Address and tax class WooCommerce taxed it for.
	 */
	public function override_order_shipping_taxes( $item, $calculate_tax_for = array() ) {
		if ( ! ( $item instanceof WC_Order_Item_Shipping ) || 'taxable' !== $item->get_tax_status() ) {
			return;
		}

		// WooCommerce before 11.5 taxes a Block checkout pickup cost that is set to "Not taxable".
		// Remove this when 11.5 is the minimum version. See https://github.com/woocommerce/woocommerce/pull/69727.
		if ( 'pickup_location' === $item->get_method_id() ) {
			$pickup_settings = get_option( 'woocommerce_pickup_location_settings', array() );
			if ( 'none' === ( $pickup_settings['tax_status'] ?? '' ) ) {
				$item->set_taxes( false );
				return;
			}
		}

		$order_id = (int) $item->get_order_id();
		$item_id  = (int) $item->get_id();
		$answer   = $this->admin_recalculation_shipping_answers[ $order_id ][ $item_id ] ?? null;

		if ( null !== $answer ) {
			// It applies to the recalculation it was looked up for, not to a later one.
			unset( $this->admin_recalculation_shipping_answers[ $order_id ][ $item_id ] );
		} else {
			$answer = $this->response_shipping_answer;

			// An order going elsewhere than the cart, created in the same request.
			$address = is_array( $calculate_tax_for ) ? Address::from_taxable_tuple( array( $calculate_tax_for['country'] ?? '', $calculate_tax_for['state'] ?? '', $calculate_tax_for['postcode'] ?? '', $calculate_tax_for['city'] ?? '' ) ) : Address::empty();
			if ( ! is_array( $answer ) || ! $this->is_shipping_answer_for_address( $answer, $address ) ) {
				return;
			}
		}

		$item->set_taxes( $answer['rates'] ? array( 'total' => WC_Tax::calc_tax( $item->get_total(), $answer['rates'], false ) ) : false );
	}

	/**
	 * Whether a shipping answer is about the address WooCommerce is taxing.
	 *
	 * It can be taxing another one: a plugin shipping a cart's packages to several
	 * addresses moves the customer for each of them.
	 *
	 * Case doesn't count, as in the rate table. For local pickup the cart is answered for
	 * the store with its city upper-cased, while the order is taxed at the store's city as
	 * entered in the settings.
	 *
	 * @param array   $answer  A shipping answer, see get_shipping_answer().
	 * @param Address $address The address being taxed.
	 * @return bool
	 */
	private function is_shipping_answer_for_address( array $answer, Address $address ) {
		return Address::from_taxable_tuple( $answer['address'] )->jurisdiction_key() === $address->jurisdiction_key();
	}

	/**
	 * Remember the cart item an order item was created from.
	 *
	 * @internal Hooked to woocommerce_checkout_create_order_line_item.
	 *
	 * @param WC_Order_Item_Product $item          The order item being created.
	 * @param string                $cart_item_key The key of the cart item it was copied from.
	 *
	 * @since 3.7.3
	 */
	public function remember_order_item_cart_item_key( $item, $cart_item_key ) {
		if ( ! $item instanceof WC_Order_Item_Product || ! is_string( $cart_item_key ) || '' === $cart_item_key ) {
			return;
		}

		$this->order_item_cart_item_keys[ spl_object_id( $item ) ] = $cart_item_key;
	}

	/**
	 * Find the TaxJar line an order item was sent as at checkout.
	 *
	 * Lines are matched on the product, the variation when there is one. When the cart
	 * holds that product on more than one line, the order item is matched to the cart
	 * line it was created from: the same product can be on two lines at different
	 * prices, and TaxJar can answer them differently. That is the cart item key
	 * WooCommerce passed when it created the item, or else the cart line with the same
	 * quantity and amounts. Without either, a line TaxJar taxed is used.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 * @return string|null The line id, or null when the product was not sent.
	 */
	private function find_order_item_line_key( $item ) {
		$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
		if ( ! $product_id ) {
			return null;
		}

		// An exempt line has a breakdown line but no rate ids, so look in both.
		$candidates = array();
		foreach ( array_merge( array_keys( (array) $this->response_line_items ), array_keys( $this->response_rate_ids ) ) as $line_item_key ) {
			$line_item_key = (string) $line_item_key;
			if ( strpos( $line_item_key, $product_id . '-' ) === 0 ) {
				$candidates[ $line_item_key ] = true;
			}
		}
		$candidates = array_keys( $candidates );

		if ( count( $candidates ) < 2 ) {
			return $candidates[0] ?? null;
		}

		$cart_item_key = $this->order_item_cart_item_keys[ spl_object_id( $item ) ] ?? null;
		$line_item_key = null === $cart_item_key ? null : ( $this->response_cart_item_keys[ $cart_item_key ] ?? null );
		if ( null !== $line_item_key && in_array( (string) $line_item_key, $candidates, true ) ) {
			return (string) $line_item_key;
		}

		if ( function_exists( 'WC' ) && WC()->cart instanceof WC_Cart ) {
			foreach ( $candidates as $line_item_key ) {
				$cart_item_key = array_search( $line_item_key, $this->response_cart_item_keys, true );
				$cart_item     = false === $cart_item_key ? array() : WC()->cart->get_cart_item( $cart_item_key );

				if (
					! empty( $cart_item )
					&& (float) $cart_item['quantity'] === (float) $item->get_quantity()
					&& abs( (float) $cart_item['line_subtotal'] - (float) $item->get_subtotal() ) < 0.01
					&& abs( (float) $cart_item['line_total'] - (float) $item->get_total() ) < 0.01
				) {
					return $line_item_key;
				}
			}
		}

		// Still no match: an exempt line would clear the tax of a taxed item, so prefer a
		// line TaxJar taxed. That charges what was charged before lines were told apart.
		foreach ( $candidates as $line_item_key ) {
			if ( ! empty( $this->response_rate_ids[ $line_item_key ] ) ) {
				return $line_item_key;
			}
		}

		return $candidates[0];
	}

	/**
	 * Take the rate ids an admin recalculation looked up for an order item.
	 *
	 * Each entry is removed as it is read, so it applies to the recalculation it was
	 * looked up for and not to a later one in the same request.
	 *
	 * @param WC_Order_Item $item The order item being taxed.
	 * @return array{rate_ids: int[], line: object|null}|null Rate ids and TaxJar's answer
	 *                                                       line, or null when the item
	 *                                                       was not looked up.
	 */
	private function take_admin_recalculation_rate_ids( $item ) {
		if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
			return null;
		}

		$order_id = (int) $item->get_order_id();
		$item_id  = (int) $item->get_id();

		if ( ! isset( $this->admin_recalculation_rate_ids[ $order_id ][ $item_id ] ) ) {
			return null;
		}

		$rate_ids = $this->admin_recalculation_rate_ids[ $order_id ][ $item_id ];
		unset( $this->admin_recalculation_rate_ids[ $order_id ][ $item_id ] );

		return $rate_ids;
	}

	/**
	 * Tax an order item at the given rate rows, replacing what WooCommerce found.
	 *
	 * The percentages come from TaxJar's answer for the item when it is given. Rows are
	 * shared by every product in a tax class, so they hold the highest rate a line
	 * answered (see get_rate_to_store()): an item TaxJar answered as exempt would
	 * otherwise pay the rate of a taxed item beside it.
	 *
	 * Only a taxable item pays item tax, as in WooCommerce. A "Shipping only" product is
	 * sent to TaxJar as taxable because its rate rows carry the shipping tax, so it has
	 * rate ids here, but they are not for the item itself.
	 *
	 * @param WC_Order_Item_Product $item          The order item.
	 * @param array                 $rate_ids      Tax rate ids.
	 * @param object|null           $response_line TaxJar's breakdown line for the item.
	 */
	private function set_order_item_taxes_from_rate_ids( $item, array $rate_ids, $response_line = null ) {
		if ( 'taxable' !== $item->get_tax_status() ) {
			return;
		}

		// TaxJar taxed none of the item: it answered every rate at 0%, so no rate was stored
		// for it (see store_answered_rate()), or it taxed none of the item's amount.
		// WooCommerce taxed it from the rows, which hold the highest rate a line answered.
		if ( array() === $rate_ids || ( is_object( $response_line ) && ! self::answer_taxes_line( $response_line ) ) ) {
			$item->set_taxes( false );
			return;
		}

		// Positions matter: the answer's components were stored in this order.
		$tax_rates = $this->get_looked_up_rates( $rate_ids, $response_line );

		if ( empty( $tax_rates ) ) {
			return;
		}

		// Recalculate taxes using TaxJar rates and apply to the item.
		$taxes          = \WC_Tax::calc_tax( $item->get_total(), $tax_rates, false );
		$subtotal_taxes = \WC_Tax::calc_tax( $item->get_subtotal(), $tax_rates, false );

		$item->set_taxes(
			array(
				'total'    => $taxes,
				'subtotal' => $subtotal_taxes,
			)
		);
	}

	/**
	 * Formerly set a line's tax to TaxJar's per-line answer through `woocommerce_calc_tax`.
	 *
	 * It matched a line by comparing one tax rate id per line with the rate WooCommerce
	 * was using. Since 3.2.0 each line stores a list of rate ids, so it never matched and
	 * returned `$taxes` unchanged. TaxJar's per-line answers are applied by
	 * override_cart_item_tax_rates() and override_order_item_taxes() instead.
	 *
	 * The plugin no longer hooks it. It is kept so that code calling it directly does not
	 * break, and will be removed in a later release.
	 *
	 * @deprecated 3.7.8 No longer hooked to `woocommerce_calc_tax`. Returns `$taxes` unchanged.
	 *
	 * @param array $taxes Taxes WooCommerce calculated, keyed by tax rate id.
	 * @param float $price Price the taxes were calculated on.
	 * @param array $rates Tax rates used.
	 * @return array The `$taxes` passed in.
	 */
	public function override_woocommerce_tax_rates( $taxes, $price, $rates ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature kept for callers.
		wc_deprecated_function( __METHOD__, '3.7.8' );

		return $taxes;
	}

	/**
	 * Set customer zip code and state to store if local shipping option set
	 *
	 * Derived from the TaxJar plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/82bf7c587/includes/class-wc-taxjar-integration.php#L653
	 *
	 * This is a callback on `woocommerce_customer_taxable_address`, and that filter is
	 * fired with two different tuple lengths depending on who fires it:
	 *
	 * - WooCommerce core (`WC_Customer::get_taxable_address()`) passes **four** elements —
	 *   country, state, postcode, city. `WC_Tax::get_rates_from_location()` then gates on
	 *   `count( $location ) === 4`, a strict comparison, so a five-element return makes
	 *   core skip `WC_Tax::find_rates()` and hand back an empty rate set.
	 * - This plugin (`get_taxable_address()`) passes **five**, the fifth being the street,
	 *   which `get_address()` reads off index `[4]`.
	 *
	 * The callback therefore returns a tuple of exactly the length it was handed. It used
	 * to key the length off whether the street was empty instead, which returned five
	 * elements into core's four-element pipeline on any local-pickup checkout where the
	 * store has a street address configured, and dropped the street slot from the
	 * plugin's own pipeline whenever the street was empty.
	 *
	 * The address of the chosen Checkout block pickup location is kept: WooCommerce puts it
	 * in the tuple before this runs. See is_chosen_pickup_location_address().
	 *
	 * @param array $address Positional taxable-address tuple, four or five elements.
	 * @return array The tuple with the base address substituted for local pickup,
	 *               its length clamped to four or five elements to match the input.
	 */
	public function append_base_address_to_customer_taxable_address( $address ) {
		$tax_based_on = '';
		$tuple_length = count( $address );

		list( $country, $state, $postcode, $city, $street ) = array_pad( $address, 5, '' );

		// See WC_Customer get_taxable_address().
		// wc_get_chosen_shipping_method_ids() available since Woo 2.6.2+.
		if ( function_exists( 'wc_get_chosen_shipping_method_ids' ) ) {
			/**
			 * This filter is documented in is_local_pickup()
			 *
			 * @since 1.8.0
			 */
			if ( true === apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) && count( array_intersect( wc_get_chosen_shipping_method_ids(), apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) ) ) ) > 0 ) {
				$tax_based_on = 'base';
			}
			/**
			 * This filter is documented in is_local_pickup()
			 *
			 * @since 1.8.0
			 */
		} elseif ( true === apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) && count( array_intersect( WC()->session->get( 'chosen_shipping_methods', array() ), apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) ) ) ) > 0 ) {
				$tax_based_on = 'base';
		}

		if ( 'base' == $tax_based_on && ! $this->is_chosen_pickup_location_address( $address ) ) {
			$store_settings = $this->get_store_settings();
			$postcode       = $store_settings['postcode'];
			$city           = strtoupper( $store_settings['city'] );
			$street         = $store_settings['street'];
		}

		$tuple = Address::from_taxable_tuple( array( $country, $state, $postcode, $city, $street ) )->to_taxable_tuple();

		/*
		 * Return the arity we were handed, clamped to the two shapes this filter is
		 * known to carry: four elements (core) or five (this plugin). `$tuple` is
		 * rebuilt with exactly five elements, so a longer input loses anything past
		 * the street slot, and a shorter one is padded up to the four fields every
		 * consumer of this filter reads.
		 */
		return array_slice( $tuple, 0, max( 4, $tuple_length ) );
	}

	/**
	 * Whether an address is the one of the Checkout block pickup location the shopper chose.
	 *
	 * WooCommerce taxes the cart there when `pickup_location:N` is chosen for the first
	 * package. The address itself is compared, so a location that was deleted or has no full
	 * address, and a store where WooCommerce's callback is removed, get false.
	 *
	 * @param array $address Positional taxable-address tuple, four or five elements.
	 * @return bool
	 */
	private function is_chosen_pickup_location_address( $address ) {
		// WooCommerce 11.2.2 and later leave out methods that are not listed for the cart.
		$method_ids = function_exists( 'wc_get_chosen_shipping_method_ids' ) ? wc_get_chosen_shipping_method_ids() : array();
		if ( 'pickup_location' !== reset( $method_ids ) ) {
			return false;
		}

		$chosen_methods = WC()->session->get( 'chosen_shipping_methods', array() );
		$chosen_method  = is_array( $chosen_methods ) ? reset( $chosen_methods ) : '';
		if ( ! is_string( $chosen_method ) || 0 !== strpos( $chosen_method, 'pickup_location:' ) ) {
			return false;
		}

		$index     = explode( ':', $chosen_method )[1];
		$locations = get_option( 'pickup_location_pickup_locations', array() );
		$location  = $locations[ $index ]['address'] ?? null;
		if ( ! is_array( $location ) || empty( $location['country'] ) || empty( $location['postcode'] ) || empty( $location['city'] ) ) {
			return false;
		}

		$pickup = Address::from_taxable_tuple( array( $location['country'], $location['state'] ?? '', $location['postcode'], $location['city'] ) );

		return Address::from_taxable_tuple( $address )->jurisdiction_key() === $pickup->jurisdiction_key();
	}

	/**
	 * This method is used to override the TaxJar result.
	 *
	 * The tax node is validated by calculate_tax() before this is called, so
	 * in-plugin callers always pass an object. The type check below is a net for
	 * third-party callers of this public method: overriding a rate is meaningless
	 * without a tax object, and a property write on a non-object is the very fatal
	 * this method exists to prevent. Malformed *inner* members (a missing/null
	 * breakdown or shipping, a non-object line item) are tolerated further down.
	 *
	 * The rate the woocommerce_services_override_tax_rate filter returns replaces the whole
	 * rate TaxJar answered. It becomes the country rate, and the others (city, county, special,
	 * state, GST, PST, ...) become 0%: the saved rate rows and the order's tax lines are made
	 * from those rates, not from the combined one. So a filter returns 0 for no tax, and `$rate`
	 * to keep TaxJar's rates. The filter gets the order's rate, not each line's, and the rate it
	 * returns is charged on every taxable line: `$rate + 0.01` adds 1% to lines taxed at the
	 * order's rate, and a line TaxJar taxes lower (groceries, clothing) gets the returned rate too.
	 * From 3.2.0 to 3.7.8 the returned rate was charged on top of TaxJar's. A negative rate is ignored.
	 *
	 * @param mixed $taxjar_resp_tax TaxJar response tax node. Expected to be an object.
	 * @param array $body            Body of TaxJar request, with the customer's address as
	 *                               typed. Called from outside calculate_tax(), the filter
	 *                               gets it as both its third and fourth argument.
	 *
	 * @return mixed The tax object with its rates overridden, or the input returned
	 *               unchanged when it is not an object.
	 */
	public function maybe_override_taxjar_tax( $taxjar_resp_tax, $body ) {
		if ( ! is_object( $taxjar_resp_tax ) ) {
			return $taxjar_resp_tax;
		}

		$original_rate    = isset( $taxjar_resp_tax->rate ) ? floatval( $taxjar_resp_tax->rate ) : 0.0;
		$lookup_sent_body = $this->override_sent_body;
		$sent_body        = is_array( $lookup_sent_body ) ? $lookup_sent_body : $body;

		// Clear the stashed body while the filter runs, so a callback that calls this method
		// again directly gets its own body as the fourth argument. Put it back afterwards: a
		// subclass can call this method more than once for the same lookup.
		$this->override_sent_body = null;
		try {
			/**
			 * Filter the tax rate TaxJar answered for a lookup.
			 *
			 * @since 3.7.9 The fourth argument, `$sent_body`.
			 *
			 * @param float|string $rate      Rate TaxJar answered.
			 * @param object       $tax       TaxJar response tax node.
			 * @param array        $body      Request body, with the customer's address as typed
			 *                                in its `to_*` fields.
			 * @param array        $sent_body Request body as sent to TaxJar. Its `to_zip`,
			 *                                `to_city` and `to_street` can hold the address
			 *                                TaxJar's address validation checked (a ZIP+4, a
			 *                                corrected city or street) instead of the typed one.
			 */
			$new_tax_rate = floatval( apply_filters( 'woocommerce_services_override_tax_rate', $taxjar_resp_tax->rate ?? 0, $taxjar_resp_tax, $body, $sent_body ) );
		} finally {
			$this->override_sent_body = $lookup_sent_body;
		}

		if ( $new_tax_rate === $original_rate ) {
			return $taxjar_resp_tax;
		}

		// It is the whole rate now, so a negative one would pay the customer tax.
		if ( 0.0 > $new_tax_rate ) {
			$this->_log( 'Ignoring a negative rate from the woocommerce_services_override_tax_rate filter: ' . $new_tax_rate );

			return $taxjar_resp_tax;
		}

		// Guard against malformed TaxJar responses: the breakdown and its nested
		// members are not always present or well-formed, and assigning properties
		// on a missing/null member (or a non-object line item) fatals.
		if ( isset( $taxjar_resp_tax->breakdown ) && is_object( $taxjar_resp_tax->breakdown ) ) {
			$breakdown = $taxjar_resp_tax->breakdown;

			if ( ! empty( $breakdown->line_items ) && is_array( $breakdown->line_items ) ) {
				$breakdown->line_items = array_map(
					function ( $line_item ) use ( $new_tax_rate ) {
						if ( ! is_object( $line_item ) ) {
							return $line_item;
						}

						$country_taxable_amount = isset( $line_item->country_taxable_amount ) ? $line_item->country_taxable_amount : 0;
						$taxable_amount         = isset( $line_item->taxable_amount ) ? $line_item->taxable_amount : 0;

						self::replace_answered_rates( $line_item, $new_tax_rate );
						$line_item->country_tax_collectable = $country_taxable_amount * $new_tax_rate;
						$line_item->tax_collectable         = $taxable_amount * $new_tax_rate;

						return $line_item;
					},
					$breakdown->line_items
				);
			}

			self::replace_answered_rates( $breakdown, $new_tax_rate );

			if ( isset( $breakdown->shipping ) && is_object( $breakdown->shipping ) ) {
				self::replace_answered_rates( $breakdown->shipping, $new_tax_rate );
			}
		}//end if

		$taxjar_resp_tax->rate = $new_tax_rate;

		return $taxjar_resp_tax;
	}

	/**
	 * Put one rate in place of every rate in a part of TaxJar's answer.
	 *
	 * The other rates are set to 0% rather than removed, so each tax keeps its place, and
	 * so the priority of its row (see get_answered_rates()).
	 *
	 * @param object $line A breakdown line, shipping, or the breakdown itself.
	 * @param float  $rate The rate.
	 */
	private static function replace_answered_rates( $line, $rate ) {
		foreach ( array_keys( self::get_answered_rates( $line ) ) as $name ) {
			$line->$name = 0.0;
		}

		$line->combined_tax_rate = $rate;
		$line->country_tax_rate  = $rate;
	}

	/**
	 * Validates a TaxJar nexus address against the shared address schema.
	 *
	 * Delegates to `Address::validate()`, and because `calculate_tax()` sends the
	 * normalised address, the address is checked in the shape it is sent.
	 *
	 * Country is always required. State is required for the US only; see the inline
	 * comment for the measurement behind that, and for why requiring it everywhere
	 * would reject the plugin's own nexus for stores without a base state.
	 *
	 * Validation is deliberately confined to the fields the value object reads. Extra
	 * keys supplied by a filter are neither validated nor rewritten; `calculate_tax()`
	 * passes them straight through to the request body.
	 *
	 * @param  mixed $address Nexus address, as returned by `woocommerce_taxjar_nexus_address`.
	 *
	 * @return bool
	 */
	private function is_nexus_address_valid( $address ): bool {
		/**
		 * Return without logging as empty array() or false
		 * might be return on purpose from filter to remove nexus address.
		 */
		if ( empty( $address ) ) {
			return false;
		}

		if ( ! is_array( $address ) ) {
			$this->logger->error( 'Nexus Address ERRORS: Nexus addresses has invalid format' . PHP_EOL . 'Nexus address removed from request body.' . PHP_EOL . wp_json_encode( $address, JSON_PARTIAL_OUTPUT_ON_ERROR ), 'WCS Tax' );

			return false;
		}

		// The value object casts these fields to string, so reject anything that cannot
		// survive that cast rather than triggering an array-to-string conversion.
		// Booleans survive the cast but silently change the sent value (false becomes
		// "" and true becomes "1"), so they are rejected too, as the old schema did.
		//
		// Only the fields the value object reads are checked. Any other key a filter
		// added is passed through untouched below and is never cast, so it carries no
		// conversion risk — rejecting the whole address over it would turn the
		// documented array-in / array-out contract into a whitelist.
		foreach ( array( 'id', 'country', 'state', 'zip', 'city', 'street' ) as $field ) {
			if ( ! array_key_exists( $field, $address ) ) {
				continue;
			}

			$value = $address[ $field ];

			if ( null !== $value && ( ! is_scalar( $value ) || is_bool( $value ) ) ) {
				// This branch catches payloads wp_json_encode() cannot fully encode, so ask
				// for partial output to keep the rest of the address in the log.
				$this->logger->error( 'Nexus Address ERRORS: [' . $field . '] field must be a string' . PHP_EOL . 'Nexus address removed from request body.' . PHP_EOL . wp_json_encode( $address, JSON_PARTIAL_OUTPUT_ON_ERROR ), 'WCS Tax' );

				return false;
			}
		}//end foreach

		$nexus = Address::from_nexus( $address );

		/*
		 * The origin state is required for the US, and only for the US.
		 *
		 * US nexus is determined from the ORIGIN state; VAT and GST countries rate from
		 * the destination and ignore a blank origin state. Measured against the live
		 * TaxJar API rather than assumed -- GB, FR, NL, DK, DE, ES, IT, IE, CA and AU
		 * all return an identical rate whether the nexus carries its state or an empty
		 * string, while a US nexus with a blank state returns HTTP 200 with
		 * `has_nexus: false` and zero tax. It fails silently, which is exactly why the
		 * check has to stay for the US.
		 *
		 * The carve-out keeps this migration from introducing a rejection that the old
		 * inline schema never made. That schema skipped fields that were present but
		 * blank, so the blank state a stateless store carries always passed.
		 * Address::validate() fails a blank required field, so requiring state
		 * everywhere would newly reject the store's own nexus on every calculation
		 * for those stores, and would drop a filter-supplied nexus back to the
		 * store's from_* address, changing which origin TaxJar rates against.
		 */
		$required = ( 'US' === $nexus->country() ) ? array( 'country', 'state' ) : array( 'country' );

		$errors = $nexus->validate( $required )->get_error_messages();

		if ( ! empty( $errors ) ) {
			// The schema names the field postcode; the nexus array key is zip. Report
			// the key the filter author actually used.
			$errors = str_replace( '[postcode]', '[zip]', $errors );

			$this->logger->error( 'Nexus Address ERRORS: ' . implode( ', ', $errors ) . PHP_EOL . 'Nexus address removed from request body.' . PHP_EOL . wp_json_encode( $address, JSON_PARTIAL_OUTPUT_ON_ERROR ), 'WCS Tax' );

			return false;
		}

		return true;
	}

	/**
	 * The validator of customer addresses, or null when its class is not loaded.
	 *
	 * @return CustomerAddressValidator|null
	 */
	private function get_customer_address_validator() {
		if ( null === $this->customer_address_validator ) {
			// Guarded like the store address check in init(): a request served mid-update can
			// run this file against the previous version's autoloader manifest. A subclass
			// that skips this constructor has no API client to check with.
			$this->customer_address_validator = class_exists( CustomerAddressValidator::class ) && class_exists( OrderTaxAddress::class ) && $this->api_client instanceof WC_Connect_API_Client
				? new CustomerAddressValidator( $this->api_client, $this )
				: false;
		}

		return $this->customer_address_validator ? $this->customer_address_validator : null;
	}

	/**
	 * The destination address to send TaxJar: the customer's address as TaxJar's address
	 * validation knows it, or the typed address when there is no such answer.
	 *
	 * A lookup for an order uses the checked address the order keeps, while the order is
	 * still taxed at the address it was checked for, without asking again. Otherwise the
	 * address is checked (a cached result, or one request), and an order keeps the result.
	 * Locked orders never get here: their tax is not looked up.
	 *
	 * @param Address $destination   Destination as typed.
	 * @param Address $store_address Store address, sent as the origin.
	 * @return Address The address to send. The same object when nothing changes.
	 */
	private function get_destination_for_tax( Address $destination, Address $store_address ) {
		$validator = $this->get_customer_address_validator();

		if ( null === $validator || ! $validator->should_check( $destination, $store_address ) ) {
			return $destination;
		}

		$order  = $this->tax_address_order;
		$result = $order instanceof WC_Order ? OrderTaxAddress::get( $order, $destination ) : null;

		if ( null === $result ) {
			$result = $validator->check( $destination );

			if ( null === $result ) {
				return $destination;
			}

			if ( $order instanceof WC_Order ) {
				OrderTaxAddress::save( $order, $result );
			}
		} else {
			$this->_log( 'Using the customer address checked for order ' . $order->get_id() . '.' );
		}

		return CustomerAddressValidator::address_for_tax( $result, $destination );
	}

	/**
	 * Keep the customer address checked during checkout on the new order.
	 *
	 * Only a result already made for the order's address is kept: this never asks
	 * TaxJar. An order with none checks its address on its first lookup.
	 *
	 * @param mixed $order The order checkout created.
	 */
	public function remember_checked_tax_address( $order ) {
		$validator = $this->get_customer_address_validator();

		if ( null === $validator || ! $order instanceof WC_Order ) {
			return;
		}

		$type = $this->get_order_tax_location_type( $order );
		if ( 'base' === $type ) {
			return;
		}

		$address = $this->with_state_code( $this->filter_order_tax_address( $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $type ), $order ) );

		if ( ! $validator->should_check( $address, Address::from_store_settings( $this->get_store_settings() ) ) ) {
			return;
		}

		$result = $validator->get_cached( $address );
		if ( null !== $result ) {
			OrderTaxAddress::save( $order, $result );
		}
	}

	/**
	 * Calculate sales tax using SmartCalcs
	 *
	 * Direct from the TaxJar plugin, without Nexus check.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/96b5d57/includes/class-wc-taxjar-integration.php#L247
	 *
	 * @param array $options Tax calculation options (to_country, to_state, to_zip, to_city, to_street, shipping_amount, line_items).
	 *
	 * @return array|boolean
	 */
	public function calculate_tax( $options = array() ) {
		$this->_log( ':::: TaxJar Plugin requested ::::' );

		// Normalize options to an array and safely map to local variables.
		$options = is_array( $options ) ? $options : array();

		// Both ends of the request go through the same normalisation, so the address
		// that is validated is the address that is sent.
		$destination     = Address::from_options( $options, 'to_' );
		$shipping_amount = $options['shipping_amount'] ?? 0;
		$line_items      = $options['line_items'] ?? null;

		$taxes = array(
			'freight_taxable' => 1,
			'has_nexus'       => 0,
			'line_items'      => array(),
			'rate_ids'        => array(),
			'tax_rate'        => 0,
		);

		// Strict conditions to be met before API call can be conducted. The postcode
		// check runs on the normalised value, so a postcode that collapses to an
		// empty string (for example a lone comma) aborts here; log the abort so the
		// stop is diagnosable.
		if (
			empty( $destination->country() ) ||
			( empty( $destination->postcode() ) && ! in_array( $destination->country(), WC()->countries->get_vat_countries(), true ) ) ||
			( empty( $line_items ) && ( empty( $shipping_amount ) ) ) ||
			// Orders recalculated from cron or WP-CLI run without a customer session.
			( WC()->customer instanceof WC_Customer && WC()->customer->is_vat_exempt() )
		) {
			$this->_log( 'Destination address or cart data is incomplete, or the customer is VAT exempt. Aborting.' );
			return false;
		}

		$store_address = Address::from_store_settings( $this->get_store_settings() );
		$from_state    = $store_address->state();

		$this->_log( ':::: TaxJar API called ::::' );

		$body = array_merge(
			$store_address->to_taxjar_body( 'from_' ),
			$destination->to_taxjar_body( 'to_' ),
			array(
				'shipping' => $shipping_amount,
				'plugin'   => 'woo',
			)
		);

		$body = $this->apply_nexus_address( $body, $store_address );

		// What the saved tax areas depend on, see with_tax_area().
		$this->lookup_origin = self::get_lookup_origin( $body );

		$address_parts = $this->get_address_parts( $body );

		// Require from_country.
		if ( empty( $address_parts['from_country'] ) ) {
			$this->_log( 'From country is missing. Aborting.' );
			return false;
		}

		// US cross-state: no nexus means no tax applies. Return empty taxes (not false)
		// so that calculate_taxes_by_location() can continue with other groups.
		if ( 'US' === $address_parts['from_country'] && 'US' === $address_parts['to_country'] && $address_parts['from_state'] !== $address_parts['to_state'] ) {
			$this->_log( 'US from_state and to_state are different. No tax applies.' );
			return $taxes;
		}

		// Send TaxJar the customer's address as TaxJar's address validation knows it, for
		// tax only. The checked address is in the same state, so the check above holds.
		// The rate rows below stay keyed on the typed address, which WooCommerce looks up.
		$destination_for_tax = $this->get_destination_for_tax( $destination, $store_address );
		if ( $destination_for_tax !== $destination ) {
			$body = array_merge( $body, $destination_for_tax->to_taxjar_body( 'to_' ) );
		}

		// Either `amount` or `line_items` parameters are required to perform tax calculations.
		if ( empty( $line_items ) ) {
			$body['amount'] = 0.01;
		} else {
			// Line items arrive keyed by cart item key / order item ID; TaxJar expects a
			// JSON array, and a string-keyed PHP array would encode as an object.
			$body['line_items'] = array_values( $line_items );
		}

		$response = $this->smartcalcs_cache_request( wp_json_encode( $body ), $from_state );

		// if no response, no need to keep going - bail early.
		if ( ! isset( $response ) || ! $response ) {
			$this->_log( 'Received: none.' );

			// False is an answer about the address (400, 404) or a request our own
			// validation stopped. Anything else means the tax service did not answer.
			if ( false !== $response ) {
				++$this->unanswered_lookups;
			}

			return false;
		}

		// Log the response.
		$this->_log( 'Received: ' . $response['body'] );

		// Decode Response.
		$taxjar_response = json_decode( $response['body'] );
		// Bail on a malformed response: maybe_override_taxjar_tax() and
		// get_itemized_tax_rates() both access `tax` as an object.
		if ( empty( $taxjar_response->tax ) || ! is_object( $taxjar_response->tax ) ) {
			++$this->unanswered_lookups;

			return false;
		}

		// The override filter's third argument has always held the address as typed, so
		// callbacks that match it keep working. The body sent to TaxJar is its fourth.
		$typed_body               = $destination_for_tax !== $destination ? array_merge( $body, $destination->to_taxjar_body( 'to_' ) ) : $body;
		$outer_sent_body          = $this->override_sent_body;
		$this->override_sent_body = $body;
		$answered_rate            = (float) ( $taxjar_response->tax->rate ?? 0 );
		try {
			$taxjar_taxes = $this->maybe_override_taxjar_tax( $taxjar_response->tax, $typed_body );
		} finally {
			$this->override_sent_body = $outer_sent_body;
		}
		$taxes = $this->get_itemized_tax_rates( $taxes, $taxjar_taxes, $options, (float) ( $taxjar_taxes->rate ?? 0 ) !== $answered_rate );

		return $taxes;
	} // End calculate_tax().


	/**
	 * Send the store's nexus address in a TaxJar request body, as the
	 * woocommerce_taxjar_nexus_address filter returns it.
	 *
	 * @param array   $body          Request body with the store address in its `from_*` fields.
	 * @param Address $store_address The store address.
	 * @return array The body, with `nexus_addresses` in place of the `from_*` fields when the
	 *               filter gives a valid nexus address.
	 */
	private function apply_nexus_address( array $body, Address $store_address ) {
		$nexus_address = $store_address->to_nexus_array();

		/**
		 * Filter to modify or disable the nexus address sent to TaxJar API.
		 *
		 * This filter allows modification of the nexus address that will be sent
		 * in the TaxJar API request. The nexus address replaces the standard from_*
		 * address fields when provided.
		 *
		 * Return false or an empty array to disable sending nexus addresses entirely,
		 * which will cause the request to use the standard from_* address fields instead.
		 *
		 * The nexus address array may contain the following keys:
		 * - country: Two-letter country code (required).
		 * - state: State/province code (required for US nexus addresses).
		 * - zip: Postal/ZIP code (optional).
		 * - city: City name (optional).
		 * - street: Street address (optional).
		 *
		 * The known keys are normalised before sending: case is folded, whitespace
		 * trimmed, and only the first segment of a comma-separated postcode is kept.
		 * Unknown keys pass through to the request body unchanged.
		 *
		 * @since 3.3.0
		 *
		 * @param array $nexus_address The nexus address array to be sent to TaxJar.
		 * @param array $body          The complete TaxJar API request body, already normalised.
		 *
		 * @return array|false Modified nexus address array, or false to disable nexus addresses.
		 *
		 * @example
		 * // Disable nexus addresses entirely.
		 * add_filter( 'woocommerce_taxjar_nexus_address', '__return_false' );
		 *
		 * @example
		 * // Modify the nexus address.
		 * add_filter( 'woocommerce_taxjar_nexus_address', function( $nexus_address, $body ) {
		 *     $nexus_address['street'] = '123 Custom Street';
		 *     return $nexus_address;
		 * }, 10, 2 );
		 */
		$nexus_address = apply_filters( 'woocommerce_taxjar_nexus_address', $nexus_address, $body );

		if ( is_array( $nexus_address ) && ! empty( $nexus_address ) && $this->is_nexus_address_valid( $nexus_address ) ) {
			$params_to_unset = array(
				'from_country',
				'from_state',
				'from_zip',
				'from_city',
				'from_street',
			);

			foreach ( $params_to_unset as $param ) {
				unset( $body[ $param ] );
			}

			// Send the address in the shape it was validated in. Only the fields the
			// value object knows about are rewritten; any other key a filter added is
			// passed through untouched, so the documented array-in / array-out contract
			// does not become a whitelist.
			$normalized    = Address::from_nexus( $nexus_address )->to_nexus_array();
			$nexus_address = array_merge( $nexus_address, array_intersect_key( $normalized, $nexus_address ) );

			$body['nexus_addresses'] = array( $nexus_address );
		}//end if

		return $body;
	}

	/**
	 * What identifies the origin of a lookup: the store address and nexus sent to TaxJar.
	 *
	 * In states taxed at the store's location TaxJar answers with the store's tax area, so
	 * a typed address's tax area holds only while this stays the same (see TaxAreaLookup).
	 *
	 * @param array $body Request body.
	 * @return string
	 */
	private static function get_lookup_origin( array $body ) {
		$origin = array();
		foreach ( array( 'from_country', 'from_state', 'from_zip', 'from_city', 'from_street', 'nexus_addresses' ) as $key ) {
			if ( isset( $body[ $key ] ) ) {
				$origin[ $key ] = $body[ $key ];
			}
		}

		return (string) wp_json_encode( $origin );
	}

	/**
	 * The origin of a lookup made now, see get_lookup_origin().
	 *
	 * @return string
	 */
	private function get_current_lookup_origin() {
		$store_address = Address::from_store_settings( $this->get_store_settings() );

		return self::get_lookup_origin( $this->apply_nexus_address( $store_address->to_taxjar_body( 'from_' ), $store_address ) );
	}

	/**
	 * Project the address out of a request body, for validation and the nexus gate.
	 *
	 * This must report what the body actually carries. Country and state are
	 * upper-cased because they are compared against the literal `'US'` and against
	 * each other, and this runs from the public `validate_taxjar_request()`, which
	 * any caller can hand a hand-built body. Postcodes are returned verbatim:
	 * normalising them here would make the value that is validated differ from the
	 * value that is sent. Postcode normalisation belongs where the body is
	 * assembled, in `calculate_tax()`.
	 *
	 * @param array $body Request body.
	 *
	 * @return array
	 */
	private function get_address_parts( $body ) {
		return array(
			'from_country' => strtoupper( (string) ( $body['nexus_addresses'][0]['country'] ?? $body['from_country'] ?? '' ) ),
			'from_state'   => strtoupper( (string) ( $body['nexus_addresses'][0]['state'] ?? $body['from_state'] ?? '' ) ),
			'from_zip'     => (string) ( $body['nexus_addresses'][0]['zip'] ?? $body['from_zip'] ?? '' ),
			'to_country'   => strtoupper( (string) ( $body['to_country'] ?? '' ) ),
			'to_state'     => strtoupper( (string) ( $body['to_state'] ?? '' ) ),
			'to_zip'       => (string) ( $body['to_zip'] ?? '' ),
		);
	}

	/**
	 * Get itemized tax rates from TaxJar response.
	 *
	 * @param array  $taxes           The tax data array that will be modified and returned.
	 * @param object $taxjar_taxes    TaxJar response object.
	 * @param array  $options         Cart data used for tax calculation.
	 * @param bool   $rate_overridden Whether the rate is not the one TaxJar answered, see maybe_override_taxjar_tax().
	 *
	 * @return array
	 */
	private function get_itemized_tax_rates( $taxes, $taxjar_taxes, $options, $rate_overridden = false ): array {

		// Normalize options and safely map to local variables.
		$options = is_array( $options ) ? $options : array();

		$to_country = isset( $options['to_country'] ) ? strtoupper( $options['to_country'] ) : null;
		$to_state   = isset( $options['to_state'] ) ? strtoupper( $options['to_state'] ) : null;
		$to_zip     = $options['to_zip'] ?? null;
		$to_city    = $options['to_city'] ?? null;

		$store_settings = $this->get_store_settings();
		$from_country   = strtoupper( $store_settings['country'] );
		$from_state     = strtoupper( $store_settings['state'] );

		// Update Properties based on Response.
		$taxes['freight_taxable'] = (int) $taxjar_taxes->freight_taxable;
		$taxes['has_nexus']       = (int) $taxjar_taxes->has_nexus;
		$taxes['tax_rate']        = $taxjar_taxes->rate;

		if ( ! empty( $taxjar_taxes->breakdown ) ) {
			if ( ! empty( $taxjar_taxes->breakdown->line_items ) ) {
				$line_items = array();
				foreach ( $taxjar_taxes->breakdown->line_items as $line_item ) {
					$line_items[ $line_item->id ] = $line_item;
				}
				$taxes['line_items'] = $line_items;
			}
		}

		if ( $taxes['has_nexus'] ) {

			// Use Woo core to find matching rates for taxable address.
			$jurisdictions = array(
				'county' => $taxjar_taxes->jurisdictions->county ?? null,
				'city'   => $taxjar_taxes->jurisdictions->city ?? null,
			);
			$location      = array(
				'from_country' => $from_country,
				'from_state'   => $from_state,
				'to_country'   => $to_country,
				'to_state'     => $to_state,
				'to_zip'       => $to_zip,
				'to_city'      => $to_city,
			);

			// Saved by tax area, when that is on: the rows are limited to the area's variant
			// instead of the typed postcode and city.
			$location = $this->with_tax_area( $location, (string) $to_country, $jurisdictions, $taxes, $taxjar_taxes );

			// Priorities written per tax class, for shadow_unscoped_rates_above_components().
			$written = array();

			// Recorded before this lookup writes a row, so the rows it adds are not taken for old ones.
			$this->get_old_rule_rows();
			$this->old_rows_answered_zero = array();
			$this->old_rows_rewritten     = array();

			// Add line item tax rates.
			foreach ( $taxes['line_items'] as $line_item_key => $line_item ) {
				// A line item WooCommerce will not tax was sent to TaxJar as exempt, so its
				// breakdown line comes back at 0% — yet it keeps its Tax Class. Since rate
				// rows are keyed by tax class, writing that 0% overwrites the shared row
				// used by genuinely taxable products in the same class, zeroing tax for the
				// whole cart. Skip the write; WooCommerce applies no item tax to it anyway.
				if ( isset( $this->non_taxable_line_items[ $line_item_key ] ) ) {
					continue;
				}

				$line_item_key_chunks = explode( '-', $line_item_key );
				$product_id           = $line_item_key_chunks[0];
				$product              = wc_get_product( $product_id );

				// The class the line was sent in. An order line keeps the class it was
				// added in when its product moves to another class later, and the answer
				// is about that class. A cart line, or an order line from a subclass's own
				// get_backend_line_items(), is in its product's class.
				$tax_class = '';
				if ( isset( $this->line_item_tax_classes[ $line_item_key ] ) ) {
					$tax_class = $this->line_item_tax_classes[ $line_item_key ];
				} elseif ( $product ) {
					$tax_class = $product->get_tax_class();
				} elseif ( isset( $this->backend_tax_classes[ $product_id ] ) ) {
					$tax_class = $this->backend_tax_classes[ $product_id ];
				}

				// Each tax goes to the row of its place in the answered rates, the same for every
				// answer whatever order TaxJar lists the taxes in (see get_answered_rates()).
				$answered_rates = self::get_answered_rates( $line_item );
				$this->seat_rows_by_tax( $location, $tax_class, $answered_rates, $to_country, $jurisdictions );

				$this->old_rule_line_taxed_by_state = self::is_taxed_by_state( $answered_rates );

				$priority = 1;
				$rate_ids = array();
				foreach ( $answered_rates as $tax_rate_name => $tax_rate ) {
					$rate_name = self::generate_itemized_tax_rate_name( $tax_rate_name, $to_country, $jurisdictions );

					$stored = $this->store_answered_rate(
						$location,
						$this->get_rate_to_store( $location, $tax_class, $priority, round( $tax_rate * 100, 4 ) ),
						$tax_class,
						$taxes['freight_taxable'],
						$priority,
						$rate_name
					);

					// Keyed by the rate's position in the answer, see get_looked_up_rates().
					if ( null !== $stored['rate_id'] ) {
						$rate_ids[ $priority - 1 ] = $stored['rate_id'];
					}
					// The row kept for a 0% rate too: its $0 shipping and fee taxes are left out
					// (see drop_untaxed_shipping_taxes()).
					if ( null !== $stored['row_id'] ) {
						$this->rate_ids_written_in_request[ $stored['row_id'] ] = ! $rate_overridden || null !== $stored['rate_id'];
						$this->record_written_priority( $written, $tax_class, $priority, $rate_name );
					}
					++$priority;
				}//end foreach

				// A line with no rate id had every rate answered at 0%. It is still TaxJar's
				// answer: an empty list says the line is not taxed.
				if ( 1 < $priority ) {
					$taxes['rate_ids'][ $line_item_key ] = $rate_ids;
				}
			}//end foreach

			// Add shipping tax rate.
			$_tax_rates = isset( $taxjar_taxes->breakdown->shipping ) ? self::get_answered_rates( $taxjar_taxes->breakdown->shipping ) : array();
			$this->seat_rows_by_tax( $location, '', $_tax_rates, $to_country, $jurisdictions );

			$this->old_rule_line_taxed_by_state = self::is_taxed_by_state( $_tax_rates );

			$priority = 1;
			$rate_ids = array();
			foreach ( $_tax_rates as $tax_rate_name => $tax_rate ) {
				$rate_name = self::generate_itemized_tax_rate_name( $tax_rate_name, $to_country, $jurisdictions );

				// Its own answer, not the highest: WooCommerce charges shipping what this row holds.
				$shipping_rate = round( $tax_rate * 100, 4 );
				$this->shipping_rates_stored[ self::get_rate_row_key( $location, '', $priority ) ] = $shipping_rate;

				$stored = $this->store_answered_rate(
					$location,
					$shipping_rate,
					'',
					$taxes['freight_taxable'],
					$priority,
					$rate_name
				);

				if ( null !== $stored['rate_id'] ) {
					$rate_ids[ $priority - 1 ] = $stored['rate_id'];
				}
				if ( null !== $stored['row_id'] ) {
					$this->rate_ids_written_in_request[ $stored['row_id'] ] = ! $rate_overridden || null !== $stored['rate_id'];
					$this->record_written_priority( $written, '', $priority, $rate_name );
				}
				++$priority;
			}//end foreach

			if ( 1 < $priority ) {
				$taxes['rate_ids']['shipping'] = $rate_ids;
			}

			$this->old_rule_line_taxed_by_state = false;
			$written                            = $this->without_deleted_priorities( $written, $location, $this->apply_old_rule_once() );

			foreach ( $written as $tax_class => $class_written ) {
				if ( ! $class_written['vat'] ) {
					$this->remove_stale_components( $location, (string) $tax_class, $class_written['priorities'], $jurisdictions );
					$this->remove_unneeded_nullified_rates( $location, (string) $tax_class );
					$this->shadow_unscoped_rates_above_components( $location, (string) $tax_class, $class_written['priorities'], $jurisdictions );
				}
			}

			$taxes['shipping_answer'] = $this->get_shipping_answer( $taxes, $location, $taxjar_taxes->breakdown->shipping ?? null );

			// The rows are saved: another lookup in the tax area can pick its set now.
			self::$saving_tax_area_set = null;
			if ( null !== $this->tax_area_lookup ) {
				$this->tax_area_lookup->unlock();
			}
		}//end if

		return $taxes;
	}

	/**
	 * Store a rate TaxJar answered in the address's rate row, unless the rate is 0%.
	 *
	 * The rows are what WooCommerce charges when a lookup fails, and every order the
	 * table taxes without one. A 0% answer is often about one order rather than the
	 * address: clothing under $110 in New York, say. Stored, it would lower the rate
	 * for every later order to the address, so a failed lookup would charge them no
	 * tax. So a 0% rate adds no row and leaves an existing row as it is, unless the row
	 * was saved before this rule and not rewritten since: the first lookup that answers
	 * such a row at 0% for a line (or shipping) the state taxes deletes it, once (see
	 * get_old_rule_rows()). A line the state exempts leaves it as it is. A failed lookup then
	 * charges the last rate above 0% stored for the address, or no tax when there
	 * never was one. When a rate drops to 0% for everyone, as in a tax holiday, the row
	 * keeps the old rate until a lookup answers above 0% again.
	 *
	 * A 0% rate gets no rate id, so the line is not taxed under it. A 0% row added
	 * beside a state-wide rate (see shadow_unscoped_rates_above_components()) stays as
	 * it is. A priority with no row is not reported, so that 0% row is still added where
	 * a merchant's state-wide rate would add to the rates TaxJar answered.
	 *
	 * @param array  $location        Location in the `to_*` shape.
	 * @param float  $rate            Rate to store, as a percentage.
	 * @param string $tax_class       Tax class of the row.
	 * @param int    $freight_taxable Whether shipping is taxed.
	 * @param int    $priority        Priority of the row.
	 * @param string $rate_name       Name of the row.
	 *
	 * @return array{rate_id: int|null, row_id: int|null} The id to tax the line under, null for a 0% rate,
	 *                                                     and the id of the address's row at the priority,
	 *                                                     written or kept, null when there is none.
	 */
	private function store_answered_rate( array $location, $rate, $tax_class, $freight_taxable, $priority, $rate_name ) {
		if ( 0.0 !== (float) $rate ) {
			$rate_id = (int) $this->create_or_update_tax_rate( $location, $rate, $tax_class, $freight_taxable, $priority, $rate_name );

			if ( $this->gets_old_rule( $location, $rate_id, $rate_name ) ) {
				$this->old_rows_rewritten[ $rate_id ] = true;
			}

			return array(
				'rate_id' => $rate_id,
				'row_id'  => $rate_id,
			);
		}

		$address = $this->get_rate_table_address( $location, 'VAT' === $rate_name );
		$row     = $this->find_rate_row_to_reuse( $address, $tax_class, absint( $priority ), $rate_name );

		if ( empty( $row ) ) {
			$this->_log( ':: Not Storing A 0% Rate At Priority ' . absint( $priority ) . ' ::' );

			return array(
				'rate_id' => null,
				'row_id'  => null,
			);
		}

		$row_id = (int) key( $row );

		// Saved before this rule and never rewritten since: the old rule, once. The row is
		// deleted at the end of the lookup, unless another line answers it above 0%. Only for
		// a line the state taxes: a product exemption (clothing under $110 in New York, a
		// non-taxable product) is set by the state, so a 0% answer for a line the state taxes
		// is the address's rate for that tax, and one for a line it exempts says nothing about it.
		if ( $this->old_rule_line_taxed_by_state && $row[ $row_id ]['label'] === $rate_name && $this->gets_old_rule( $location, $row_id, $rate_name ) ) {
			$this->old_rows_answered_zero[ $row_id ] = true;

			return array(
				'rate_id' => null,
				'row_id'  => null,
			);
		}

		$this->_log( ':: Keeping Tax Rate ' . $row_id . ' For A 0% Rate ::' );

		return array(
			'rate_id' => null,
			'row_id'  => $row_id,
		);
	}

	/**
	 * The rate rows saved before a 0% answer stopped changing a row (WOOTAX-416).
	 *
	 * Before that rule, every lookup wrote each rate it answered into the address's row,
	 * 0% too. That healed a row holding a wrong rate with the next lookup. Since the rule,
	 * a 0% answer leaves a row as it is, so a row a table already held with a wrong rate
	 * would never heal: 3.7.7 saved a coat and a shirt answered in one cart in two orders
	 * (Albany, NY) as a row named City Tax holding County's 4%, so the table charged 12%
	 * for an 8% address, and Albany's 0% City answer never touches it. Nothing in the
	 * table tells such a row from a real 4% City rate.
	 *
	 * So the rows saved before the rule get the old rule once (see apply_old_rule_once()):
	 * the first lookup that answers for one deletes it for a 0% answer to a line (or
	 * shipping) the state taxes, and rewrites it for an answer above 0%. A row it rewrote
	 * follows the new rule from then on.
	 *
	 * The highest rate id is recorded when the first lookup runs with this rule. Until
	 * then no lookup has changed a row under it, so every row up to that id was saved
	 * before it. The ids of the older rows rewritten since are kept with it, as a rewritten
	 * row keeps its id. Deleted rows need no record.
	 *
	 * @return array{max_id: int, done: array<int, true>}
	 */
	private function get_old_rule_rows() {
		if ( null !== $this->old_rule_rows ) {
			return $this->old_rule_rows;
		}

		$stored = $this->read_old_rule_rows_option();

		if ( null !== $stored ) {
			$this->old_rule_rows = $stored;

			return $this->old_rule_rows;
		}

		global $wpdb;

		// WooCommerce has no API for the highest rate id. Read once, when the rule starts.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$max_id = absint( $wpdb->get_var( "SELECT MAX(tax_rate_id) FROM {$wpdb->prefix}woocommerce_tax_rates" ) );

		$this->old_rule_rows = array(
			'max_id' => $max_id,
			'done'   => array(),
		);

		$added = add_option(
			self::OLD_RULE_ROWS_OPTION,
			array(
				'max_id' => $max_id,
				'done'   => array(),
			),
			'',
			false
		);

		// Another request recorded it first: use its id, so both requests take the same rows for old ones.
		if ( ! $added ) {
			$this->old_rule_rows = $this->read_old_rule_rows_option( true ) ?? $this->old_rule_rows;
		}

		return $this->old_rule_rows;
	}

	/**
	 * The stored record of the rows saved before the WOOTAX-416 rule, see get_old_rule_rows().
	 *
	 * A record that is not what this class writes takes no row for an old one, so the rule
	 * deletes nothing: taking every row for an old one again could delete rows saved since.
	 *
	 * @param bool $fresh Read it from the database rather than the object cache, for the
	 *                    rows another request has recorded since this one read it.
	 * @return array{max_id: int, done: array<int, true>}|null Null when there is none yet.
	 */
	private function read_old_rule_rows_option( $fresh = false ) {
		if ( $fresh ) {
			wp_cache_delete( self::OLD_RULE_ROWS_OPTION, 'options' );
		}

		$stored = get_option( self::OLD_RULE_ROWS_OPTION, null );

		if ( null === $stored ) {
			return null;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['max_id'] ) ) {
			return array(
				'max_id' => 0,
				'done'   => array(),
			);
		}

		$done = array();
		foreach ( (array) ( $stored['done'] ?? array() ) as $rate_id ) {
			$done[ absint( $rate_id ) ] = true;
		}

		return array(
			'max_id' => absint( $stored['max_id'] ),
			'done'   => $done,
		);
	}

	/**
	 * Whether a lookup gives a row the old rule, see get_old_rule_rows().
	 *
	 * Only a row saved before the rule and not rewritten since, written for a typed
	 * address. Rows saved by tax area are shared by every address in the set, and VAT
	 * rows by the whole country, so they are left to the new rule. The merge tool keeps
	 * the oldest row of each tax in a set, so a merged set's rows count as saved before
	 * the rule: without the tax area case, one order's 0% answer would delete a row the
	 * whole set is taxed from.
	 *
	 * @param array  $location  Location in the `to_*` shape, as written.
	 * @param int    $rate_id   Id of the row.
	 * @param string $rate_name Name of the tax written to the row.
	 * @return bool
	 */
	private function gets_old_rule( array $location, $rate_id, $rate_name ) {
		if ( 'VAT' === $rate_name || isset( $location[ self::TAX_AREA_LOCATION_KEY ] ) ) {
			return false;
		}

		$rate_id = absint( $rate_id );
		$rows    = $this->get_old_rule_rows();

		return 0 < $rate_id && $rate_id <= $rows['max_id'] && ! isset( $rows['done'][ $rate_id ] );
	}

	/**
	 * Whether TaxJar taxes a line (or shipping) at the state level, see store_answered_rate().
	 *
	 * @param array $answered_rates Rates of the line, by TaxJar key, see get_answered_rates().
	 * @return bool
	 */
	private static function is_taxed_by_state( array $answered_rates ) {
		return 0.0 < (float) ( $answered_rates['state_sales_tax_rate'] ?? 0 );
	}

	/**
	 * Give the rows saved before the WOOTAX-416 rule the old rule, once, at the end of a lookup.
	 *
	 * An old row answered at 0% for a line the state taxes is deleted, unless another line
	 * of the lookup answered it above 0%: as before the rule, a row keeps the highest rate a
	 * line answered. An old row written above 0% is recorded as done, so a later 0% answer
	 * leaves it as it is.
	 * Orders keep the name and rate they were charged.
	 *
	 * The record is read again from the database just before it is saved, and the ids are
	 * added to it, so a lookup running at the same time in another request does not lose
	 * the ids it recorded.
	 *
	 * @return array<int, array{tax_class: string, priority: int}> The rows it deleted, by id.
	 */
	private function apply_old_rule_once() {
		$rewritten = $this->old_rows_rewritten;
		$deleted   = array();

		foreach ( array_keys( $this->old_rows_answered_zero ) as $rate_id ) {
			if ( isset( $rewritten[ $rate_id ] ) ) {
				continue;
			}

			$row = WC_Tax::_get_tax_rate( $rate_id );
			if ( $row ) {
				$deleted[ (int) $rate_id ] = array(
					'tax_class' => (string) $row['tax_rate_class'],
					'priority'  => (int) $row['tax_rate_priority'],
				);
			}

			$this->_log( ':: Removing Tax Rate ' . $rate_id . ' Saved Before 0% Answers Kept Rows, For A 0% Rate ::' );
			WC_Tax::_delete_tax_rate( $rate_id );
		}

		$this->old_rows_answered_zero = array();
		$this->old_rows_rewritten     = array();

		if ( empty( $rewritten ) ) {
			return $deleted;
		}

		$rows                = $this->get_old_rule_rows();
		$stored              = $this->read_old_rule_rows_option( true );
		$rows['done']        = ( null === $stored ? array() : $stored['done'] ) + $rows['done'] + $rewritten;
		$this->old_rule_rows = $rows;

		update_option(
			self::OLD_RULE_ROWS_OPTION,
			array(
				'max_id' => $rows['max_id'],
				'done'   => array_keys( $rows['done'] ),
			),
			false
		);

		return $deleted;
	}

	/**
	 * The written priorities, without those of the rows apply_old_rule_once() deleted.
	 *
	 * A line the state exempts keeps an old row it answers at 0%, and its priority is
	 * noted as written. A line the state taxes in the same lookup can then delete that
	 * row. Left in the list, the priority would keep shadow_unscoped_rates_above_components()
	 * from adding the 0% row beside a merchant's state-wide rate there, which nothing
	 * outranks any more: an order taxed from the table would pay that rate on top of the
	 * rates TaxJar answered. So a priority goes when the address has no row left at it in
	 * the class, as when only the line the state taxes is looked up. A class left with
	 * none goes too.
	 *
	 * @param array $written  Written priorities per tax class, see record_written_priority().
	 * @param array $location Location in the `to_*` shape, as written.
	 * @param array $deleted  Rows apply_old_rule_once() deleted, by id.
	 * @return array
	 */
	private function without_deleted_priorities( array $written, array $location, array $deleted ) {
		if ( empty( $deleted ) ) {
			return $written;
		}

		$address = $this->get_rate_table_address( $location, false );

		foreach ( $deleted as $rate_id => $row ) {
			unset( $this->rate_ids_written_in_request[ $rate_id ] );
		}

		foreach ( array_keys( $written ) as $tax_class ) {
			$class_slug = sanitize_title( (string) $tax_class );
			$gone       = array();

			foreach ( $deleted as $row ) {
				if ( $row['tax_class'] === $class_slug ) {
					$gone[ $row['priority'] ] = true;
				}
			}

			if ( empty( $gone ) ) {
				continue;
			}

			foreach ( $this->get_rates_scoped_to_address( $address, (string) $tax_class ) as $kept ) {
				unset( $gone[ (int) $kept['tax_rate_priority'] ] );
			}

			$written[ $tax_class ]['priorities'] = array_values(
				array_filter(
					$written[ $tax_class ]['priorities'],
					function ( $priority ) use ( $gone ) {
						return ! isset( $gone[ $priority ] );
					}
				)
			);

			if ( empty( $written[ $tax_class ]['priorities'] ) ) {
				unset( $written[ $tax_class ] );
			}
		}//end foreach

		return $written;
	}

	/**
	 * Move the address's rows for the answered taxes to the priorities the answer stores them at.
	 *
	 * Each tax is stored at the priority of its place in get_answered_rates(). Before that,
	 * a tax went to the priority of its place in the answer, so a table saved by 3.7.7 or
	 * earlier from an answer that listed the taxes in another order holds them at other
	 * priorities: Albany as Special, City, County, State. The lookup writes each rate
	 * above 0% into the row at its priority, which can be another tax's row, and leaves
	 * a row as it is for a 0% rate (see store_answered_rate()). That row could then keep
	 * the rate of a tax that also gets a row of its own, and the table would charge it
	 * twice: 12% for Albany's 8%.
	 *
	 * So before the rates are stored, each answered tax's row moves to its priority, with
	 * its rate. A tax with two rows keeps one, the one at its priority or else the highest
	 * rate, and the other goes, as it charged the tax twice. Orders keep the name and rate
	 * they were charged.
	 *
	 * Only the address's own rows are moved: limited to exactly its postcode and city, in
	 * the tax class, with the name a lookup gives the tax. A row stays where it is when
	 * another row would stay at the priority it would move to: a merchant's own row, a 0%
	 * row beside a state-wide rate, or a row for a tax this answer does not list.
	 *
	 * @param array  $location      Location in the `to_*` shape, as written.
	 * @param string $tax_class     Tax class of the rows.
	 * @param array  $answered      The answered rates, by TaxJar key, from get_answered_rates().
	 * @param string $to_country    Destination country.
	 * @param array  $jurisdictions County and city names, as used in the rows' names.
	 */
	private function seat_rows_by_tax( array $location, $tax_class, array $answered, $to_country, array $jurisdictions ) {
		// The priority each answered tax is stored at, by the name of its row.
		$wanted   = array();
		$priority = 1;
		foreach ( array_keys( $answered ) as $tax_rate_name ) {
			$name = self::generate_itemized_tax_rate_name( (string) $tax_rate_name, (string) $to_country, $jurisdictions );

			// VAT rows are country-wide, never an address's own.
			if ( 'VAT' !== $name ) {
				$wanted[ $name ] = $priority;
			}
			++$priority;
		}

		if ( empty( $wanted ) ) {
			return;
		}

		$address = $this->get_rate_table_address( $location, false );

		$rows = $this->get_rates_scoped_to_address( $address, (string) $tax_class );
		$rows = $this->rename_rows_with_old_names( $rows, $location, $answered, (string) $to_country, $jurisdictions );

		$rows_by_name = array();
		$fixed        = array();
		foreach ( $rows as $row ) {
			if ( isset( $wanted[ $row['tax_rate_name'] ] ) ) {
				$rows_by_name[ $row['tax_rate_name'] ][] = $row;
			} else {
				$fixed[ $row['tax_rate_priority'] ] = true;
			}
		}

		$to_move = array();
		foreach ( $rows_by_name as $name => $rows ) {
			$keep = null;
			foreach ( $rows as $row ) {
				if ( $row['tax_rate_priority'] === $wanted[ $name ] ) {
					$keep = $row;
					break;
				}
				if ( null === $keep || (float) $row['tax_rate'] > (float) $keep['tax_rate'] ) {
					$keep = $row;
				}
			}

			foreach ( $rows as $row ) {
				if ( $row['tax_rate_id'] !== $keep['tax_rate_id'] ) {
					$this->_log( ':: Removing A Second Rate For One Tax At Priority ' . $row['tax_rate_priority'] . ' ::' );
					WC_Tax::_delete_tax_rate( $row['tax_rate_id'] );
				}
			}

			if ( $keep['tax_rate_priority'] === $wanted[ $name ] ) {
				$fixed[ $keep['tax_rate_priority'] ] = true;
			} else {
				$to_move[ $name ] = $keep;
			}
		}//end foreach

		// A row that cannot move holds its priority, which can stop another row from
		// moving there in turn.
		do {
			$stuck = false;
			foreach ( $to_move as $name => $row ) {
				if ( isset( $fixed[ $wanted[ $name ] ] ) ) {
					$fixed[ $row['tax_rate_priority'] ] = true;
					unset( $to_move[ $name ] );
					$stuck = true;
				}
			}
		} while ( $stuck );

		foreach ( $to_move as $name => $row ) {
			$this->_log( ':: Moving Tax Rate ' . $row['tax_rate_id'] . ' From Priority ' . $row['tax_rate_priority'] . ' To ' . $wanted[ $name ] . ' ::' );
			WC_Tax::_update_tax_rate( $row['tax_rate_id'], array( 'tax_rate_priority' => $wanted[ $name ] ) );
		}
	}

	/**
	 * Give the address's rows saved under an older version's name the name a lookup gives them now.
	 *
	 * The rest of the lookup finds a tax's row by that name. A row under an older name was
	 * taken for a merchant's own: a 0% answer left it as it is, beside the rows the lookup
	 * added, so an order taxed from the table was charged both. Up to 3.7.7 the 0% was
	 * written into it.
	 *
	 * Only a row saved before the WOOTAX-416 rule and not rewritten since, limited to
	 * exactly the address, not compound, at a priority a lookup saved it at, and with
	 * exactly a name from get_old_row_names(). Only US rows: elsewhere the names have no
	 * place in them, so they can't be told from a merchant's. The row keeps its id, rate
	 * and Shipping setting. Orders keep the name and rate they were charged.
	 *
	 * @param array[] $rows          The address's rows, from get_rates_scoped_to_address().
	 * @param array   $location      Location in the `to_*` shape, as written.
	 * @param array   $answered      The answered rates, by TaxJar key, from get_answered_rates().
	 * @param string  $to_country    Destination country.
	 * @param array   $jurisdictions County and city names, as used in the rows' names.
	 * @return array[] The rows, with their names now.
	 */
	private function rename_rows_with_old_names( array $rows, array $location, array $answered, $to_country, array $jurisdictions ) {
		if ( 'US' !== $to_country ) {
			return $rows;
		}

		$today = array();
		foreach ( self::US_RATE_ORDER as $key ) {
			$today[ self::generate_itemized_tax_rate_name( $key, $to_country, $jurisdictions ) ] = true;
		}

		$old       = array();
		$rewritten = array();
		$done      = $this->get_old_rule_rows()['done'];
		foreach ( $rows as $index => $row ) {
			if ( 0 !== $row['tax_rate_compound'] || ! in_array( $row['tax_rate_priority'], array( 1, 2, 3, 4 ), true ) ) {
				continue;
			}
			if ( $this->gets_old_rule( $location, $row['tax_rate_id'], $row['tax_rate_name'] ) ) {
				$old[ $index ] = $row;
			} elseif ( isset( $done[ $row['tax_rate_id'] ], $today[ $row['tax_rate_name'] ] ) && ! isset( $location[ self::TAX_AREA_LOCATION_KEY ] ) ) {
				// Saved before the WOOTAX-416 rule too, and since given today's name by a
				// lookup that answered it above 0%: 3.7.8 did so for a set's other rows.
				$rewritten[ $index ] = $row;
			}
		}

		if ( empty( $old ) ) {
			return $rows;
		}

		$names = self::get_old_row_names( $old, $rewritten, $jurisdictions );

		// Up to 3.1.1: one row at priority 1 with all the taxes. It becomes the City row, which
		// the answer then rewrites, or deletes for a 0% City. Only for a line the state taxes:
		// that line's rates replace it.
		$county   = trim( (string) ( $jurisdictions['county'] ?? '' ) );
		$city     = trim( (string) ( $jurisdictions['city'] ?? '' ) );
		$combined = null;
		if ( '' !== $county . $city && self::is_taxed_by_state( $answered ) ) {
			$state    = $this->get_rate_table_address( $location, false )->state_compact();
			$combined = implode( '-', array_filter( array( 'US', $state, $county, $city ) ) ) . ' Tax';
		}

		foreach ( $old as $index => $row ) {
			$key = $names[ $row['tax_rate_name'] ] ?? null;
			if ( 1 === $row['tax_rate_priority'] && $combined === $row['tax_rate_name'] ) {
				$key = 'city_tax_rate';
			}
			if ( null === $key ) {
				continue;
			}

			$name = self::generate_itemized_tax_rate_name( $key, $to_country, $jurisdictions );
			if ( $name === $row['tax_rate_name'] ) {
				continue;
			}

			$this->_log( ':: Renaming Tax Rate ' . $row['tax_rate_id'] . ' From ' . $row['tax_rate_name'] . ' To ' . $name . ' ::' );
			WC_Tax::_update_tax_rate( $row['tax_rate_id'], array( 'tax_rate_name' => $name ) );
			$rows[ $index ]['tax_rate_name'] = $name;
		}

		return $rows;
	}

	/**
	 * The names older versions gave the row of one US tax at an address, with the tax's TaxJar key.
	 *
	 * For Denver, CO, and the same in the other languages (see OLD_TAX_WORDS):
	 *
	 * - 3.5.1 to 3.7.4: "DENVER DENVER : City Tax" for every tax, as now.
	 * - 3.3.0 to 3.5.0: "DENVER : County Tax" and "State Sales Tax"; City and Special as now.
	 * - 3.0.6 to 3.2.3: "City Tax", "County Tax", "Special Tax" and "State Sales Tax".
	 *
	 * Without a county in the answer, "County Tax" has no place in it in 3.3.0 to 3.5.0 either.
	 *
	 * A name with no place in it could be a merchant's own. It counts only when the
	 * address's old rows are exactly the four rows one of those versions saved together,
	 * one at each priority from 1 to 4. A lookup on 3.7.8 gave some of the four today's
	 * name already; those count as part of the four.
	 *
	 * @param array[] $old           The address's old rows.
	 * @param array[] $rewritten     The address's rows saved before the WOOTAX-416 rule that a
	 *                               lookup has since rewritten under today's name.
	 * @param array   $jurisdictions County and city names, as used in the rows' names.
	 * @return array<string, string> TaxJar keys, by row name.
	 */
	private static function get_old_row_names( array $old, array $rewritten, array $jurisdictions ) {
		$county = trim( (string) ( $jurisdictions['county'] ?? '' ) );
		$place  = trim( $county . ' ' . trim( (string) ( $jurisdictions['city'] ?? '' ) ) );
		$saved  = array_column( $old, 'tax_rate_priority', 'tax_rate_name' );

		// Four rows, one at each priority: a set one lookup could have saved. The rows a later
		// lookup rewrote above 0% count with it, at their priorities. With those, the rows also
		// have to be saved in the order of their priorities, as one lookup did: a merchant's own
		// "Special Tax" can fill the place of the 0% row 3.7.8 removed, but it was saved before
		// or after the others.
		$priorities = array_column( $old + $rewritten, 'tax_rate_priority', 'tax_rate_id' );
		if ( empty( $rewritten ) ) {
			asort( $priorities );
		} else {
			ksort( $priorities );
		}
		$is_set = count( $old ) === count( $saved ) && array( 1, 2, 3, 4 ) === array_values( $priorities );

		$names = array();
		foreach ( '' === $place ? array() : self::OLD_TAX_WORDS as $word ) {
			$bare  = array();
			$now   = array();
			$mixed = array();
			foreach ( self::US_RATE_ORDER as $key ) {
				$label = ucwords( str_replace( '_', ' ', str_replace( '_tax_rate', '', $key ) ) ) . ' ' . $word;

				$bare[ $label ]               = $key;
				$now[ "{$place} : {$label}" ] = $key;

				if ( 'state_sales_tax_rate' === $key ) {
					$mixed[ $label ] = $key;
				} elseif ( 'county_tax_rate' === $key ) {
					$mixed[ '' !== $county ? "{$county} : {$label}" : $label ] = $key;
				} else {
					$mixed[ "{$place} : {$label}" ] = $key;
				}
			}

			$names += $now;
			if ( '' !== $county ) {
				$names[ "{$county} : County {$word}" ] = 'county_tax_rate';
			}

			foreach ( array( $bare, $mixed ) as $set ) {
				if ( $is_set && ! array_diff_key( $saved, $set ) ) {
					$names += $set;
				}
			}
		}//end foreach

		return $names;
	}

	/**
	 * The rates in a line of TaxJar's answer, by TaxJar key, in the order they are stored.
	 *
	 * Each rate is stored in the row of its place in this list: the first at priority 1,
	 * the second at 2, and so on. So a tax has to get the same place in every answer with
	 * the same taxes, whatever order TaxJar lists them in. TaxJar usually lists US taxes as
	 * City, County, Special and State, but not always: one answer for Albany, NY listed
	 * Special, County, City and State. Taken in that order, it renamed the City row to
	 * "Special Tax", so orders showed their city tax under that name, and two lines in one
	 * cart could put the same tax in two rows and charge it twice from the table.
	 *
	 * The US taxes come first, in their usual order, so the rows saved before keep their
	 * priorities. Any other rate follows, sorted by key, and the country rate is last: an
	 * overridden rate is added as one (see replace_answered_rates()), and before GST and PST
	 * it would take the place of their rows. The combined rate and anything that is not a
	 * rate are left out.
	 *
	 * @param object|array $line A breakdown line of the answer: an item or shipping.
	 * @return array<string, mixed> Rates by TaxJar key, such as `city_tax_rate`.
	 */
	private static function get_answered_rates( $line ) {
		$rates = array();
		foreach ( (array) $line as $name => $value ) {
			if ( 'combined_tax_rate' === $name || false === strpos( (string) $name, '_tax_rate' ) ) {
				continue;
			}
			$rates[ (string) $name ] = $value;
		}

		ksort( $rates, SORT_STRING );

		if ( array_key_exists( 'country_tax_rate', $rates ) ) {
			$country_rate = $rates['country_tax_rate'];
			unset( $rates['country_tax_rate'] );
			$rates['country_tax_rate'] = $country_rate;
		}

		// The usual US order first, with the answer's values; the other rates after them.
		return array_replace( array_intersect_key( array_flip( self::US_RATE_ORDER ), $rates ), $rates );
	}

	/**
	 * What a lookup says about the tax on shipping, for the order it was asked about.
	 *
	 * WooCommerce always taxes shipping from the rate table, which cannot say this. Whether
	 * shipping is taxed can depend on what is in the cart: TaxJar taxes shipping to Brooklyn
	 * with a standard item, and not with only exempt clothing. The table holds one row per
	 * town and tax class, kept from whichever order wrote it. And a merchant's row limited
	 * to a ZIP list, a wildcard or a city can outrank the row for the town, so its rate and
	 * Shipping setting would apply to an address TaxJar has answered for.
	 *
	 * The answer is the rates to tax shipping at, none when shipping is not taxed. Their
	 * percentages are TaxJar's for shipping, not what the shared row holds. The rate table
	 * is left as it is, so everything that reads it without a lookup still gets what it
	 * did. A lookup that decides nothing about shipping gives null. WooCommerce's result from
	 * the table then stands in the cart and on Recalculate. The shipping of an order looked up
	 * outside them is taxed at the shipping rows of the answer, or not at all when it has
	 * none (see apply_looked_up_order_taxes()):
	 *
	 * - A merchant's own shipping tax class, whose rows the merchant chose.
	 * - A taxable answer without a shipping breakdown, which has no rates to use.
	 * - Florida's rule, see is_florida_shipping_tax_required(): TaxJar says not taxable, and
	 *   the rows are what charges it.
	 *
	 * Shipping unticked keeps that rate off shipping, on a town's own row and on a merchant's
	 * row the table would use instead of one of ours at its priority (see
	 * get_priorities_unticked_for_shipping()). The other rates TaxJar answered for shipping
	 * are still charged. A tick where TaxJar does not tax shipping can't be honored, since
	 * it can't be told from the row a taxable order left behind. So a merchant can switch
	 * shipping tax off for a rate, but not on.
	 *
	 * @param array       $taxes         The lookup's result, with the rows it wrote.
	 * @param array       $location      Location in the `to_*` shape, as written.
	 * @param object|null $shipping_line The answer's breakdown line for shipping.
	 * @return array{address: string[], rates: array}|null
	 */
	private function get_shipping_answer( array $taxes, array $location, $shipping_line = null ) {
		if ( ! in_array( (string) get_option( 'woocommerce_shipping_tax_class' ), array( '', 'inherit' ), true ) ) {
			return null;
		}

		$rates = array();
		if ( $taxes['freight_taxable'] ) {
			// No shipping breakdown. An empty list, every rate answered at 0%, gives no rates
			// below: shipping is not taxed.
			if ( ! isset( $taxes['rate_ids']['shipping'] ) ) {
				return null;
			}

			$unticked = $this->get_priorities_unticked_for_shipping( $location );
			foreach ( $this->get_looked_up_rates( $taxes['rate_ids']['shipping'], $shipping_line ) as $rate_id => $rate ) {
				$row = WC_Tax::_get_tax_rate( $rate_id );
				if ( ! empty( $row['tax_rate_shipping'] ) && ! in_array( (int) $row['tax_rate_priority'], $unticked, true ) ) {
					$rates[ $rate_id ] = $rate;
				}
			}
		} elseif ( $this->is_florida_shipping_tax_required( $location ) ) {
			return null;
		}

		// The address the answer is about, as typed, also when its rows are the tax area's.
		$address = $this->get_rate_table_address( self::without_tax_area( $location ), false );

		return array(
			'address' => array( $address->country(), $address->state(), $address->postcode(), $address->city() ),
			'rates'   => $rates,
		);
	}

	/**
	 * Priorities at which the rate table, for the address looked up, uses a row with
	 * Shipping unticked.
	 *
	 * The table uses one row per priority. A merchant's row limited to a ZIP list, a
	 * wildcard or a city outranks the town's own row at its priority, so on its own the
	 * table charges no shipping tax at that priority when the merchant unticked it. No
	 * lookup writes or changes those rows, so the untick is the merchant's choice. Shipping
	 * then pays nothing at that priority, as the merchant's Shipping setting says, and
	 * TaxJar's rates at the other priorities, as when one of the town's own rows is
	 * unticked.
	 *
	 * A row at a priority the lookup did not write, such as a local tax the merchant adds
	 * on top, takes no rate of ours, so it doesn't change what TaxJar's answer charges. A
	 * state-wide row and the 0% rows a lookup adds never outrank the town's own row.
	 *
	 * @param array $location Location in the `to_*` shape, as written.
	 * @return int[]
	 */
	private function get_priorities_unticked_for_shipping( array $location ) {
		// What the table uses for the typed address: with rates saved by tax area, the
		// area's rows come in through add_tax_area_rates().
		$address = $this->get_rate_table_address( self::without_tax_area( $location ), false );
		$matched = WC_Tax::find_rates( $address->to_find_rates_args( '' ) );

		$unticked = array();
		foreach ( is_array( $matched ) ? $matched : array() as $rate_id => $rate ) {
			if ( 'yes' === ( $rate['shipping'] ?? 'yes' ) ) {
				continue;
			}

			$row = WC_Tax::_get_tax_rate( $rate_id );
			if ( $row ) {
				$unticked[] = (int) $row['tax_rate_priority'];
			}
		}

		return $unticked;
	}

	/**
	 * Whether shipping is taxed in Florida although TaxJar says it is not.
	 *
	 * @see https://github.com/Automattic/woocommerce-services/issues/2531
	 * @see https://floridarevenue.com/faq/Pages/FAQDetails.aspx?FAQID=1277&IsDlg=1
	 *
	 * According to the Florida Department of Revenue, sales tax must be charged on
	 * shipping costs if the customer does not have an option to avoid paying the
	 * merchant for shipping costs by either picking up the merchandise themselves
	 * or arranging for a third party to pick up the merchandise and deliver it to
	 * them.
	 *
	 * Normally TaxJar enables taxes on shipping by default for Florida to
	 * Florida shipping, but because WooCommerce uses a single account, a nexus
	 * cannot be added for Florida (or any state) which means the shipping tax
	 * is not enabled. So, we will enable it here by default and give merchants
	 * the option to disable it if needed via filter.
	 *
	 * @param array $location Location in the `to_*` shape, with `from_state`.
	 * @return bool
	 */
	private function is_florida_shipping_tax_required( $location ) {
		/**
		 * Filters whether shipping is taxed from Florida to Florida.
		 *
		 * @since 1.26.0
		 *
		 * @param bool $enabled Whether it is. Default true.
		 */
		return true === apply_filters( 'woocommerce_taxjar_enable_florida_shipping_tax', true ) && 'US' === $location['to_country'] && 'FL' === $location['from_state'] && 'FL' === $location['to_state'];
	}

	/**
	 * The rate to store in a rate row for a rate TaxJar answered.
	 *
	 * A row is shared by every line in its tax class at an address, but TaxJar answers per
	 * line, by price. Clothing under $110 in Albany, NY has no state tax, for example, so a
	 * subscription whose first payment is over $110 and whose renewal is under it gets two
	 * answers for one row, in one request.
	 *
	 * A line is charged its own answer whatever the row holds (get_looked_up_rates()). The
	 * row is read by the tax lines of the order and of the subscription, and by a later
	 * failed lookup. So within one cart or order lookup it keeps the highest rate a line
	 * answered, or a tax line would show 0% next to the tax it carries. The memory starts
	 * over with each order lookup (reset_rate_row_memory()), so one order's answers do
	 * not decide another order's rows in the same process.
	 *
	 * Only line items call this. Shipping writes its own answer to its Standard row, which
	 * can be lower than a line's, and WooCommerce charges shipping that row's rate. So once
	 * shipping has answered for a row in this request, this returns shipping's answer, or a
	 * later lookup with no shipping breakdown would charge shipping a line's higher rate.
	 * Not when shipping answered 0%, which is not stored (see store_answered_rate()): the
	 * row then holds the lines' rate, and a line taxed above 0% always has a row to carry it.
	 *
	 * @param array  $location  Address the row is for.
	 * @param string $tax_class Tax class of the row.
	 * @param int    $priority  Priority of the row.
	 * @param float  $rate      Rate TaxJar answered, as a percentage.
	 *
	 * @return float
	 */
	private function get_rate_to_store( array $location, $tax_class, $priority, $rate ) {
		$row = self::get_rate_row_key( $location, $tax_class, $priority );

		$this->highest_rates_stored[ $row ] = max( (float) $rate, $this->highest_rates_stored[ $row ] ?? 0.0 );

		if ( 0.0 !== (float) ( $this->shipping_rates_stored[ $row ] ?? 0.0 ) ) {
			return $this->shipping_rates_stored[ $row ];
		}

		return $this->highest_rates_stored[ $row ];
	}

	/**
	 * Forget the rates remembered for the rate rows.
	 *
	 * Called when a lookup starts for an order. A checkout's carts share one memory, as
	 * Subscriptions totals the recurring carts and the main cart in one request, but an
	 * order recalculated by the REST API, WP-CLI or a scheduled job is its own lookup, and
	 * one process can recalculate many orders.
	 */
	private function reset_rate_row_memory() {
		$this->highest_rates_stored  = array();
		$this->shipping_rates_stored = array();
	}

	/**
	 * What identifies a rate row for get_rate_to_store().
	 *
	 * @param array  $location  Address the row is for.
	 * @param string $tax_class Tax class of the row.
	 * @param int    $priority  Priority of the row.
	 *
	 * @return string
	 */
	private static function get_rate_row_key( array $location, $tax_class, $priority ) {
		return (string) wp_json_encode( array( $location, (string) $tax_class, (int) $priority ) );
	}

	/**
	 * Normalize a city value for safe round-trips through WooCommerce's tax rate tables.
	 *
	 * `WC_Tax::_update_tax_rate_cities()` treats `;` as a multi-city separator (it
	 * `explode(';', ...)`s the input), but `WC_Tax::find_rates()` queries the city
	 * column with a single `location_code = '<CITY>'` literal — so a checkout city
	 * containing `;` (e.g. typo'd `Casse;Berry`) gets stored as two separate location
	 * rows (`CASSE`, `BERRY`) yet looked up as the joined string `CASSE;BERRY`.
	 * That asymmetry causes `find_rates()` to miss on every subsequent calculation,
	 * which makes `create_or_update_tax_rate()` insert a fresh row each checkout —
	 * unbounded growth of `wp_woocommerce_tax_rates`. See WOOTAX-19.
	 *
	 * Stripping `;` (and collapsing the resulting whitespace runs) before any path
	 * touches the tax-rate tables or the TaxJar API restores the round-trip.
	 *
	 * @deprecated 3.6.12 Use {@see \Automattic\WCServices\Tax\Address::normalize_city()} instead.
	 *
	 * The canonical implementation now lives on the address value object, so the
	 * normalisation policy has one home rather than one copy per consumer. This
	 * method is retained as a delegate — it is `protected static`, so a subclass
	 * outside this repository may be calling it, and removing it would break that
	 * subclass on load.
	 *
	 * The `_deprecated_function()` notice can be raised as of this release because
	 * the last in-repo caller has moved to the value object. Until then the notice
	 * would have fired on every checkout.
	 *
	 * The non-string guard is preserved: this method has always returned its
	 * argument untouched when handed a non-string, and callers may rely on that.
	 *
	 * @param string $city Raw city value, possibly user-entered.
	 * @return string Normalized city, safe for `_update_tax_rate_cities` and `find_rates`.
	 */
	protected static function normalize_city( $city ) {
		wc_deprecated_function( __METHOD__, '3.6.12', '\Automattic\WCServices\Tax\Address::normalize_city()' );

		if ( ! is_string( $city ) ) {
			return $city;
		}

		return Address::normalize_city( $city );
	}

	/**
	 * Add or update WooCommerce tax rate.
	 *
	 * @param  array     $location        Location data (to_country, to_state, to_zip, to_city).
	 * @param  int|float $rate            Tax rate percentage.
	 * @param  string    $tax_class       Tax class slug.
	 * @param  int       $freight_taxable Whether shipping is taxable (1 or 0).
	 * @param  int       $rate_priority   Tax rate priority.
	 * @param  string    $tax_rate_name   Tax rate label.
	 *
	 * @return int
	 */
	public function create_or_update_tax_rate( $location, $rate, $tax_class = '', $freight_taxable = 1, $rate_priority = 1, $tax_rate_name = 'Tax' ) {
		$rate_priority = absint( $rate_priority );

		/*
		 * One address, two consumers: the `find_rates()` lookup below and the location
		 * rows written beside the rate. Deriving them separately is what let this
		 * method insert a fresh row on every calculation for some addresses — it
		 * looked up values it had never stored. The value object now owns both
		 * projections, so they cannot drift apart.
		 *
		 * Non-scalars collapse to an empty string rather than reaching `(string)` and
		 * becoming the literal "Array". This method is public and takes the location
		 * it is handed.
		 */
		$address = $this->get_rate_table_address( $location, 'VAT' === $tax_rate_name );

		if ( $this->is_florida_shipping_tax_required( $location ) ) {
			$freight_taxable = 1;
		}

		$tax_rate = array(
			'tax_rate_country'  => $address->country(),
			'tax_rate_state'    => $address->state_compact(),
			// For the US, we're going to modify the name of the tax rate to simplify the reporting and distinguish between the tax rates at the counties level.
			// I would love to do this for other locations, but it looks like that would create issues.
			// For example, for the UK it would continuously rename the rate name with an updated `state` "piece", each time a request is made.
			'tax_rate_name'     => $tax_rate_name,
			'tax_rate_priority' => $rate_priority,
			'tax_rate_compound' => false,
			'tax_rate_shipping' => $freight_taxable,
			'tax_rate'          => $rate,
			'tax_rate_class'    => $tax_class,
		);

		$wc_rate = $this->find_rate_row_to_reuse( $address, $tax_class, $rate_priority, $tax_rate_name );

		if ( ! empty( $wc_rate ) ) {
			$this->_log( ':: Tax Rate Found ::' );
			$this->_log( $wc_rate );

			// Get the existing ID.
			$rate_id = key( $wc_rate );

			// Update Tax Rates with TaxJar rates ( rates might be coming from a cached taxjar rate ).
			$this->_log( ':: Updating Tax Rate To ::' );
			$this->_log( $tax_rate );
			if ( $wc_rate[ $rate_id ]['label'] !== $tax_rate_name || (float) $wc_rate[ $rate_id ]['rate'] !== (float) $rate ) {
				// Allow to manually change is Shipping taxable, won't be overwritten automatically.
				// A 0% row added beside a state-wide rate is never marked for shipping, so a
				// component written in its place takes TaxJar's answer instead.
				if ( ! self::is_nullified_rate( $wc_rate[ $rate_id ]['rate'], $wc_rate[ $rate_id ]['label'] ) ) {
					$tax_rate['tax_rate_shipping'] = wc_string_to_bool( $wc_rate[ $rate_id ]['shipping'] );
				}
				WC_Tax::_update_tax_rate( $rate_id, $tax_rate );
			}
		} else {
			// Insert a rate if we did not find one.
			$this->_log( ':: Adding New Tax Rate ::' );
			$this->_log( $tax_rate );
			$rate_id = WC_Tax::_insert_tax_rate( $tax_rate );
			// VAT is always country wide, no need to create separate entires for each zip and city.
			if ( 'VAT' !== $tax_rate_name ) {
				$locations = $address->to_rate_table_locations();

				WC_Tax::_update_tax_rate_postcodes( $rate_id, $locations['postcode'] );
				WC_Tax::_update_tax_rate_cities( $rate_id, $locations['city'] );
			}
		}//end if

		$this->_log( 'Tax Rate ID Set for ' . $rate_id );

		return $rate_id;
	}

	/**
	 * The rate row create_or_update_tax_rate() writes a rate to for an address, if there is one.
	 *
	 * The row `WC_Tax::find_rates()` matched at the priority. `find_rates()` keeps one row
	 * per priority, so a priority with no row leaves a gap in its list: a 0% rate is not
	 * stored (see store_answered_rate()), and a merchant can number rows as they like.
	 * Taking the row at the priority's position in the list would take another
	 * priority's row.
	 *
	 * @param Address $address       Address, as written.
	 * @param string  $tax_class     Tax class.
	 * @param int     $rate_priority Priority of the row being written.
	 * @param string  $tax_rate_name Name of the row being written; 'VAT' for a country-wide row.
	 *
	 * @return array The row in the shape `WC_Tax::find_rates()` returns, keyed by its id. Empty when there is none.
	 */
	private function find_rate_row_to_reuse( Address $address, $tax_class, $rate_priority, $tax_rate_name ) {
		$wc_rates = WC_Tax::find_rates( $address->to_find_rates_args( $tax_class ) );

		$wc_rate = array();
		foreach ( is_array( $wc_rates ) ? $wc_rates : array() as $matched_id => $matched ) {
			$row = WC_Tax::_get_tax_rate( $matched_id );
			if ( ! $row ) {
				continue;
			}

			// find_rates() lists the rows by priority, lowest first.
			if ( (int) $row['tax_rate_priority'] > $rate_priority ) {
				break;
			}

			if ( (int) $row['tax_rate_priority'] === $rate_priority ) {
				$wc_rate = array( $matched_id => $matched );
				break;
			}
		}

		/*
		 * Only repurpose a row limited to exactly the postcode and city this method
		 * writes for the address. Any other match covers more than the address: a
		 * merchant's state-wide row, or one limited to a ZIP list, a ZIP wildcard or a
		 * whole city. Rewriting it in place would turn it into, say, a 0% City component
		 * that still matches every place it covered.
		 *
		 * The row for the address goes beside it instead. `WC_Tax::find_rates()` keeps
		 * one row per priority and ranks rows by how many postcodes and cities match, and
		 * then by age, so it can keep returning the merchant's row first for this address
		 * too. The next lookup therefore looks for the address's own row at this priority
		 * and reuses it, rather than adding one on every calculation.
		 *
		 * VAT rows are country-wide by design and addresses without a postcode or city
		 * write no scope, so both keep reusing the matched row. Otherwise they would
		 * insert a new row on every calculation.
		 */
		if ( ! empty( $wc_rate ) && 'VAT' !== $tax_rate_name ) {
			$wanted_locations = $address->to_rate_table_locations();
			$wants_scope      = '' !== $wanted_locations['postcode'] || '' !== $wanted_locations['city'];

			if ( $wants_scope ) {
				$wc_rate = $this->get_rate_for_address( $address, $tax_class, $rate_priority, (int) key( $wc_rate ) );
			}
		}

		return $wc_rate;
	}

	/**
	 * Whether a tax rate row is restricted to any postcode or city.
	 *
	 * @param int $rate_id Tax rate ID.
	 *
	 * @return bool
	 */
	private function tax_rate_has_locations( $rate_id ) {
		global $wpdb;

		// WooCommerce has no API for one rate's locations: get_rates_for_tax_class() loads every
		// row in the class. Not cached: the row's locations change within the request that asks.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id = %d LIMIT 1",
				$rate_id
			)
		);
	}

	/**
	 * Rate rows in a tax class limited to exactly the postcode and city written for an address.
	 *
	 * These are the rows create_or_update_tax_rate() writes for the address, though a
	 * merchant can add a row of the same shape. A row limited to more or other places
	 * (a ZIP list, a wildcard, a city alone) is not one of them. An address with no
	 * postcode and no city has none: a row limited to neither is a state-wide row.
	 *
	 * @param Address $address   Address, as written.
	 * @param string  $tax_class Tax class.
	 *
	 * @return array[] Rows, oldest first, with `tax_rate_id`, `tax_rate_name`, `tax_rate_priority`, `tax_rate`, `tax_rate_shipping` and `tax_rate_compound`.
	 */
	private function get_rates_scoped_to_address( Address $address, $tax_class ) {
		global $wpdb;

		$wanted = $address->to_rate_table_locations();
		if ( '' !== $wanted['postcode'] ) {
			$anchor_type = 'postcode';
		} elseif ( '' !== $wanted['city'] ) {
			$anchor_type = 'city';
		} else {
			return array();
		}

		// One row per location of each row limited to the address's postcode (or city).
		// WooCommerce has no API that finds rows by location. Not cached: the rows change
		// within the request that asks.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT rates.tax_rate_id, rates.tax_rate_name, rates.tax_rate_priority, rates.tax_rate, rates.tax_rate_shipping, rates.tax_rate_compound, locations.location_type, locations.location_code
				FROM {$wpdb->prefix}woocommerce_tax_rates AS rates
				INNER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS anchor ON anchor.tax_rate_id = rates.tax_rate_id
				INNER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations ON locations.tax_rate_id = rates.tax_rate_id
				WHERE anchor.location_type = %s AND anchor.location_code = %s
				AND rates.tax_rate_country = %s AND rates.tax_rate_state = %s AND rates.tax_rate_class = %s
				ORDER BY rates.tax_rate_id",
				$anchor_type,
				$wanted[ $anchor_type ],
				$address->country(),
				$address->state_compact(),
				sanitize_title( $tax_class )
			),
			ARRAY_A
		);

		$rows      = array();
		$locations = array();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			$rate_id = (int) $result['tax_rate_id'];

			$rows[ $rate_id ] = array(
				'tax_rate_id'       => $rate_id,
				'tax_rate_name'     => (string) $result['tax_rate_name'],
				'tax_rate_priority' => (int) $result['tax_rate_priority'],
				'tax_rate'          => (string) $result['tax_rate'],
				'tax_rate_shipping' => (int) $result['tax_rate_shipping'],
				'tax_rate_compound' => (int) $result['tax_rate_compound'],
			);

			$locations[ $rate_id ][ $result['location_type'] ][] = (string) $result['location_code'];
		}

		$scoped = array();
		foreach ( $rows as $rate_id => $row ) {
			if ( $this->is_rate_scoped_to_address( $locations[ $rate_id ], $address ) ) {
				$scoped[] = $row;
			}
		}

		return $scoped;
	}

	/**
	 * The row create_or_update_tax_rate() reuses for an address, in the shape `WC_Tax::find_rates()` returns.
	 *
	 * The row `WC_Tax::find_rates()` matched at the priority's position when it is
	 * limited to exactly the address's postcode and city. Otherwise a row limited to
	 * exactly them at the priority, if there is one: the one written beside a row that
	 * covers more than the address.
	 *
	 * @param Address $address    Address, as written.
	 * @param string  $tax_class  Tax class.
	 * @param int     $priority   Priority of the row being written.
	 * @param int     $matched_id Id of the row `WC_Tax::find_rates()` matched.
	 *
	 * @return array Empty when there is no row to reuse.
	 */
	private function get_rate_for_address( Address $address, $tax_class, $priority, $matched_id ) {
		$scoped = $this->get_rates_scoped_to_address( $address, $tax_class );

		$found = null;
		foreach ( $scoped as $row ) {
			if ( $row['tax_rate_id'] === $matched_id ) {
				$found = $row;
				break;
			}
		}

		if ( null === $found ) {
			$this->_log( ':: Matched Tax Rate Covers More Than This Address, Using The Address\'s Own Rate ::' );

			foreach ( $scoped as $row ) {
				if ( $row['tax_rate_priority'] === $priority ) {
					$found = $row;
					break;
				}
			}
		}

		if ( null === $found ) {
			return array();
		}

		return array(
			$found['tax_rate_id'] => array(
				'rate'     => (float) $found['tax_rate'],
				'label'    => $found['tax_rate_name'],
				'shipping' => $found['tax_rate_shipping'] ? 'yes' : 'no',
			),
		);
	}

	/**
	 * Whether a rate row is limited to exactly the postcode and city written for an address.
	 *
	 * This is what ties a row to the address a lookup wrote it for.
	 *
	 * @param array   $locations Location codes the row is limited to, by type (`postcode`, `city`).
	 * @param Address $address   Address, as written.
	 *
	 * @return bool
	 */
	private function is_rate_scoped_to_address( array $locations, Address $address ) {
		$wanted = $address->to_rate_table_locations();

		foreach ( array( 'postcode', 'city' ) as $type ) {
			$expected = '' === $wanted[ $type ] ? array() : array( $wanted[ $type ] );

			if ( array_values( $locations[ $type ] ?? array() ) !== $expected ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Remove the rows an earlier lookup wrote for an address above the ones just written.
	 *
	 * Components are written at priorities 1 to N by position. When TaxJar returns fewer
	 * of them for an address than it did before (a special district ends, say), the rows
	 * the earlier lookup wrote above N are not rewritten. They still match the address,
	 * so everything that reads the rate table (REST and POS orders, shipping) would
	 * charge them on top. Checkout and Recalculate apply only the rate ids TaxJar returned.
	 *
	 * A row goes only when it has the name a lookup gives a component for this address
	 * and is limited to exactly its postcode and city, in the same tax class. Merchant
	 * rows, the 0% rows added beside state-wide rates, other tax classes and other
	 * towns are left alone. So is everything for an address with no postcode or city,
	 * since its rows are limited to no place, as a merchant's state-wide rows are.
	 *
	 * The rows are deleted rather than set to 0%: a 0% row would add a $0 tax line to
	 * every order taxed from the table. Orders keep the name and rate they were charged.
	 *
	 * @param array  $location      Location in the `to_*` shape, as written.
	 * @param string $tax_class     Tax class the components were written in.
	 * @param int[]  $priorities    Priorities the components were written at.
	 * @param array  $jurisdictions County and city names, as used in the rows' names.
	 */
	private function remove_stale_components( $location, $tax_class, array $priorities, array $jurisdictions ) {
		if ( empty( $priorities ) ) {
			return;
		}

		$address = $this->get_rate_table_address( $location, false );
		$top     = max( $priorities );

		// The exact names a lookup gives the components TaxJar returns here. A component
		// missing from the list only leaves its row in place once it stops being returned.
		$names = array();
		foreach ( self::LOOKUP_RATE_COMPONENTS as $component ) {
			$name = self::generate_itemized_tax_rate_name( $component . '_tax_rate', $address->country(), $jurisdictions );

			// VAT rows are country-wide, never an address's own.
			if ( 'VAT' !== $name ) {
				$names[] = $name;
			}
		}

		foreach ( $this->get_rates_scoped_to_address( $address, $tax_class ) as $row ) {
			if ( $row['tax_rate_priority'] <= $top || ! in_array( $row['tax_rate_name'], $names, true ) ) {
				continue;
			}

			$this->_log( ':: Removing A Rate The Lookup No Longer Returns At Priority ' . $row['tax_rate_priority'] . ' ::' );

			WC_Tax::_delete_tax_rate( $row['tax_rate_id'] );
		}
	}

	/**
	 * Priorities of the state-wide rows (no postcode or city) that apply to an address.
	 *
	 * WC_Tax::find_rates() cannot answer this once a 0% row stands beside such a row,
	 * since the 0% row outranks it at that priority.
	 *
	 * @param Address $address   Address, as written.
	 * @param string  $tax_class Tax class.
	 *
	 * @return int[]
	 */
	private function get_unscoped_rate_priorities( Address $address, $tax_class ) {
		global $wpdb;

		// Matches country and state as WC_Tax::find_rates() does: a blank one matches all.
		// Not cached: the rows change within the request that asks.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$priorities = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT rates.tax_rate_priority
				FROM {$wpdb->prefix}woocommerce_tax_rates AS rates
				LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations ON locations.tax_rate_id = rates.tax_rate_id
				WHERE rates.tax_rate_country IN ( %s, '' ) AND rates.tax_rate_state IN ( %s, '' ) AND rates.tax_rate_class = %s
				AND locations.tax_rate_id IS NULL",
				$address->country(),
				$address->state_compact(),
				sanitize_title( $tax_class )
			)
		);

		return array_map( 'intval', is_array( $priorities ) ? $priorities : array() );
	}

	/**
	 * Remove an address's 0% rows that no longer stand beside a state-wide rate.
	 *
	 * For each state-wide row above the components, shadow_unscoped_rates_above_components()
	 * adds a 0% row for the address at that row's priority. When the merchant deletes
	 * that row, or moves it to another priority, the 0% row is left behind: an order
	 * taxed from the table gets a $0 tax line for it, and a second one once the moved
	 * row is shadowed at its new priority. This removes the address's 0% rows at any
	 * priority that no longer has a state-wide row. Run it before
	 * shadow_unscoped_rates_above_components(), which then adds what is missing.
	 *
	 * A 0% row is never left at a priority the components use: the lookup that writes
	 * a component there finds the 0% row in its place and reuses it.
	 *
	 * Doing this when a town is looked up again keeps it to the rows of that town. Every
	 * order whose tax is looked up passes through here, and it needs nothing from the
	 * merchant's edit of the state-wide row, which could also come from an import.
	 *
	 * Only 0% rows limited to exactly the address's postcode and city, in the same tax
	 * class, whose name ends with the label they are given, are removed, so a merchant's
	 * own 0% rows are never touched.
	 *
	 * @param array  $location  Location in the `to_*` shape, as written.
	 * @param string $tax_class Tax class the components were written in.
	 */
	private function remove_unneeded_nullified_rates( $location, $tax_class ) {
		$address = $this->get_rate_table_address( $location, false );
		$needed  = $this->get_unscoped_rate_priorities( $address, $tax_class );

		foreach ( $this->get_rates_scoped_to_address( $address, $tax_class ) as $row ) {
			if ( ! self::is_nullified_rate( $row['tax_rate'], $row['tax_rate_name'] ) || in_array( $row['tax_rate_priority'], $needed, true ) ) {
				continue;
			}

			$this->_log( ':: Removing A 0% Rate No State-Wide Rate Needs At Priority ' . $row['tax_rate_priority'] . ' ::' );

			WC_Tax::_delete_tax_rate( $row['tax_rate_id'] );
		}
	}

	/**
	 * Whether a rate row is one of the 0% rows added beside a state-wide rate.
	 *
	 * Such a row is 0% and its name ends with the label it is given. A merchant's own
	 * 0% row has another name, and a row of ours the merchant set to a rate is theirs.
	 * The label can be in another language, see OLD_NULLIFIED_LABELS.
	 *
	 * @param string|float $rate Rate percentage.
	 * @param string       $name Row name.
	 *
	 * @return bool
	 */
	private static function is_nullified_rate( $rate, $name ) {
		if ( 0.0 !== (float) $rate ) {
			return false;
		}

		foreach ( array_merge( array( self::get_nullified_rate_label() ), self::OLD_NULLIFIED_LABELS ) as $label ) {
			if ( substr( (string) $name, -strlen( $label ) ) === $label ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Note that a component was written at a priority in a tax class.
	 *
	 * @param array  $written   Written priorities per tax class, updated in place.
	 * @param string $tax_class Tax class.
	 * @param int    $priority  Priority.
	 * @param string $rate_name Row name; a VAT row marks the class as VAT.
	 */
	private function record_written_priority( array &$written, $tax_class, $priority, $rate_name ) {
		if ( ! isset( $written[ $tax_class ] ) ) {
			$written[ $tax_class ] = array(
				'priorities' => array(),
				'vat'        => false,
			);
		}

		$written[ $tax_class ]['priorities'][] = (int) $priority;
		$written[ $tax_class ]['vat']          = $written[ $tax_class ]['vat'] || 'VAT' === $rate_name;
	}

	/**
	 * The address a rate row is written and looked up for.
	 *
	 * Non-scalars collapse to an empty string rather than reaching `(string)` and
	 * becoming the literal "Array": create_or_update_tax_rate() is public and takes
	 * the location it is handed. VAT rows are country-wide, so they carry no state.
	 *
	 * A location a lookup saves by tax area (see with_tax_area()) gives the area's variant
	 * as the city and no postcode, so every helper that finds an address's own rows finds
	 * the area's.
	 *
	 * @param array $location Location in the `to_*` shape.
	 * @param bool  $is_vat   Whether the row is a VAT row.
	 *
	 * @return Address
	 */
	private function get_rate_table_address( $location, $is_vat ) {
		$field = static function ( $value ) {
			return is_scalar( $value ) ? (string) $value : '';
		};

		// Saved by tax area (see with_tax_area()): the area's variant is the only location.
		if ( ! $is_vat && isset( $location[ self::TAX_AREA_LOCATION_KEY ] ) && '' !== $field( $location[ self::TAX_AREA_LOCATION_KEY ] ) ) {
			return Address::from_options(
				array(
					'to_country' => $field( $location['to_country'] ?? '' ),
					'to_state'   => $field( $location['to_state'] ?? '' ),
					'to_city'    => $field( $location[ self::TAX_AREA_LOCATION_KEY ] ),
				)
			);
		}

		return Address::from_options(
			array(
				'to_country' => $field( $location['to_country'] ?? '' ),
				// Prevent filling "State code" column for countries with VAT tax.
				// VAT tax is country wide.
				'to_state'   => $is_vat ? '' : $field( $location['to_state'] ?? '' ),
				'to_zip'     => $field( $location['to_zip'] ?? '' ),
				'to_city'    => $field( $location['to_city'] ?? '' ),
			)
		);
	}

	/**
	 * Whether lookups save their rates by tax area (WOOTAX-314). Off by default.
	 *
	 * @return bool
	 */
	private function is_saving_rates_by_tax_area() {
		/**
		 * Filters whether automated taxes save the rates TaxJar answers by tax area.
		 *
		 * Off (the default): a lookup saves its rates in rows limited to the postcode (with
		 * its +4 digits) and the city the customer typed, so every ZIP+4 and spelling in a
		 * town gets its own set of rows, and WooCommerce Analytics shows the town once per
		 * set.
		 *
		 * On: a lookup in the US saves its rates in one set of rows per tax area TaxJar
		 * answers with (county and city, such as "MONTEZUMA DOLORES" in the rows' City
		 * column, no postcode), and a second set for the area ("MONTEZUMA DOLORES
		 * (ALTERNATE: STATE SALES TAX + SPECIAL TAX)", named after the taxes it was saved
		 * with) only where TaxJar answers different City or Special taxes for some of its
		 * addresses. Each
		 * address a lookup answered is matched to its set, and the rate table taxes it
		 * from that set when TaxJar does not answer. An address never looked up gets no
		 * saved rate, as before. Rows saved before stay until they are merged with the
		 * "Merge automated tax rates by tax area" tool in WooCommerce > Status > Tools or
		 * `wp wc-services merge-tax-area-rates`. Run it at the start of a filing period, so
		 * no report for the period shows a place on two lines. Its CSV backup restores the
		 * rates with WooCommerce > Settings > Tax > Import CSV.
		 *
		 * What a successful lookup charges does not change.
		 *
		 * @since 3.7.9
		 *
		 * @param bool $by_tax_area Whether rates are saved by tax area. Default false.
		 */
		$by_tax_area = true === apply_filters( 'wc_services_save_tax_rates_by_tax_area', false );

		// A request served mid-update may not load the classes that save by tax area: it
		// saves at the typed address, as with the filter off (see has_tax_area_classes()).
		return $by_tax_area && self::has_tax_area_classes();
	}

	/**
	 * Whether the classes that save and read rates by tax area can be loaded.
	 *
	 * Plugin updates are not atomic: a request served mid-update can run this file against
	 * the previous version's autoloader manifest, which does not know classes that are new
	 * in this release. Skipping the tax area steps there beats fataling every US lookup.
	 *
	 * @return bool
	 */
	private static function has_tax_area_classes() {
		return class_exists( TaxAreaRates::class ) && class_exists( TaxAreaLookup::class );
	}

	/**
	 * A location as typed, without the tax area with_tax_area() added.
	 *
	 * @param array $location Location in the `to_*` shape.
	 * @return array
	 */
	private static function without_tax_area( array $location ) {
		unset( $location[ self::TAX_AREA_LOCATION_KEY ] );

		return $location;
	}

	/**
	 * Save a lookup's rates at its tax area, when rates are saved by tax area.
	 *
	 * The area is the county and city TaxJar answered with, as in the rows' names. A tax
	 * area can hold more than one set of taxes (Dolores, CO: in town the town's tax
	 * applies, outside town it does not, both in ZIP 81323), so the rates go to the area's
	 * variant with the same taxes, see TaxAreaRates::choose(). The typed address is
	 * matched to that variant (see TaxAreaLookup), and the rate table taxes it from there
	 * when TaxJar does not answer (see add_tax_area_rates()).
	 *
	 * Nothing changes outside the US, when the answer names no tax area, or when saving by
	 * tax area is off: the rows stay limited to the typed postcode and city. The same when
	 * another lookup holds the area's lock for longer than the lock timeout (see
	 * TaxAreaLookup::lock()): the merge tool moves those rows to the area later.
	 *
	 * @param array  $location      Location in the `to_*` shape, as typed.
	 * @param string $to_country    Destination country.
	 * @param array  $jurisdictions County and city names from the answer.
	 * @param array  $taxes         The lookup's result so far, with the answer's line items.
	 * @param object $taxjar_taxes  TaxJar's answer.
	 * @return array The location, with the tax area's variant to save at when there is one.
	 */
	private function with_tax_area( array $location, $to_country, array $jurisdictions, array $taxes, $taxjar_taxes ) {
		self::$saving_tax_area_set = null;

		if ( 'US' !== $to_country || ! $this->is_saving_rates_by_tax_area() ) {
			return $location;
		}

		$area = trim( trim( (string) ( $jurisdictions['county'] ?? '' ) ) . ' ' . trim( (string) ( $jurisdictions['city'] ?? '' ) ) );
		if ( '' === $area || '' === TaxAreaRates::location( $area ) ) {
			return $location;
		}

		$typed  = $this->get_rate_table_address( $location, false );
		$lookup = $this->get_tax_area_lookup();

		// Held until this lookup's rows are saved (see calculate_tax()), so another lookup
		// in the area does not pick a set from the rows as they were before.
		if ( ! $lookup->lock( $typed->country(), $typed->state_compact(), $area ) ) {
			$this->_log( ':: Another lookup is saving rates at tax area ' . $area . '. Saving at the typed address ::' );

			return $location;
		}

		$lookup->sync_origin( $this->lookup_origin );

		$current = $lookup->get( $typed );
		$taxes   = $this->get_answered_taxes( $taxes, $taxjar_taxes );
		$rates   = $this->get_tax_area_rates();
		$label   = $rates->choose(
			$rates->variants( $typed->country(), $typed->state_compact(), $area ),
			$area,
			$taxes,
			null !== $current && $current['area'] === $area ? $current['label'] : null
		);

		// An answer with no tax above 0% saves nothing, so it does not move the address.
		if ( array() !== $taxes ) {
			$lookup->set( $typed, $area, $label );
		}

		$this->_log( ':: Saving Rates At Tax Area ' . $label . ' ::' );

		$location[ self::TAX_AREA_LOCATION_KEY ] = $label;
		self::$saving_tax_area_set               = $label;

		return $location;
	}

	/**
	 * The US taxes an answer has above 0%, on any line that is saved or on shipping.
	 *
	 * @param array  $taxes        The lookup's result so far, with the answer's line items.
	 * @param object $taxjar_taxes TaxJar's answer.
	 * @return string[] TaxJar keys, see TaxAreaRates::TAXES.
	 */
	private function get_answered_taxes( array $taxes, $taxjar_taxes ) {
		$lines = array();
		foreach ( $taxes['line_items'] ?? array() as $line_item_key => $line_item ) {
			// Not saved, see get_itemized_tax_rates().
			if ( ! isset( $this->non_taxable_line_items[ $line_item_key ] ) ) {
				$lines[] = $line_item;
			}
		}
		if ( isset( $taxjar_taxes->breakdown->shipping ) ) {
			$lines[] = $taxjar_taxes->breakdown->shipping;
		}

		$answered = array();
		foreach ( $lines as $line ) {
			foreach ( self::get_answered_rates( $line ) as $key => $rate ) {
				if ( in_array( $key, TaxAreaRates::TAXES, true ) && is_numeric( $rate ) && 0.0 < (float) $rate ) {
					$answered[ $key ] = true;
				}
			}
		}

		return array_keys( $answered );
	}

	/**
	 * Where typed addresses are matched to their tax area.
	 *
	 * @return TaxAreaLookup
	 */
	private function get_tax_area_lookup() {
		if ( null === $this->tax_area_lookup ) {
			$this->tax_area_lookup = new TaxAreaLookup();
		}

		return $this->tax_area_lookup;
	}

	/**
	 * The tax areas' rows, with the names a lookup gives them.
	 *
	 * @return TaxAreaRates
	 */
	private function get_tax_area_rates() {
		return new TaxAreaRates(
			static function ( $key, $area ) {
				return self::generate_itemized_tax_rate_name( (string) $key, 'US', array( 'county' => (string) $area ) );
			},
			static function ( $area ) {
				return self::generate_nullified_rate_name( 'US', array( 'county' => (string) $area ) );
			},
			$this->get_tax_area_lookup(),
			array( 'WC_Connect_Functions', 'backup_existing_tax_rates' ),
			function () {
				return $this->get_current_lookup_origin();
			},
			function ( $state, $area, $label, $tax_class, $priorities, $dry_run ) {
				// It reads the set's own rows, as a lookup saving the set does.
				$saving                    = self::$saving_tax_area_set;
				self::$saving_tax_area_set = TaxAreaRates::location( (string) $label );
				try {
					return $this->shadow_unscoped_rates_above_components(
						array(
							'to_country'                => 'US',
							'to_state'                  => (string) $state,
							self::TAX_AREA_LOCATION_KEY => (string) $label,
						),
						(string) $tax_class,
						array_map( 'intval', (array) $priorities ),
						array( 'county' => (string) $area ),
						(bool) $dry_run
					);
				} finally {
					self::$saving_tax_area_set = $saving;
				}
			},
			static function () {
				return self::get_rate_name_words()['alternate'];
			}
		);
	}

	/**
	 * Use the rows of an address's tax area where the rate table taxes it.
	 *
	 * With rates saved by tax area, the rows are limited to the area's variant, not to the
	 * address the customer typed. So wherever WooCommerce reads the rate table for a typed
	 * address (an order taxed when TaxJar does not answer, a REST or POS order, a fee,
	 * shipping, price display and coupons), an address a lookup matched to a variant (see
	 * TaxAreaLookup) gets that variant's rows. At each priority the variant has a row,
	 * its row is used, as the row limited to the typed postcode and city was. Every other
	 * row WooCommerce matched stays: a merchant's state-wide rate, or one limited to a ZIP
	 * list, a wildcard or a city, at the other priorities.
	 *
	 * A set is limited to its label as a City, which a customer can type (a county alone,
	 * MONTEZUMA, is also a town), so WooCommerce matches its rows for addresses it is not
	 * theirs. Those rows are taken out for every address, also with the filter turned off
	 * after it was on, and at their priorities the address gets the row WooCommerce
	 * matches without them (see without_other_sets()). Only a lookup reading the set it
	 * saves keeps them.
	 *
	 * The location is not changed: the address WooCommerce taxes, and the one sent to
	 * TaxJar, stay as typed. An address no lookup matched keeps what WooCommerce matched
	 * without the sets. From WooCommerce 11.3.1, which matches a ZIP+4 to rows limited to
	 * its 5-digit ZIP, a ZIP+4 no lookup matched gets the set of its plain ZIP in the same
	 * city, as the plain ZIP's rows taxed it before. With the filter off, no address gets
	 * a set's rows.
	 *
	 * @internal Hooked to woocommerce_find_rates.
	 *
	 * @param mixed $matched_tax_rates Rates WooCommerce matched, by rate id.
	 * @param mixed $args              The location and tax class they were matched for.
	 * @return mixed
	 */
	public function add_tax_area_rates( $matched_tax_rates, $args = array() ) {
		if ( $this->adding_tax_area_rates || ! is_array( $matched_tax_rates ) || ! is_array( $args ) ) {
			return $matched_tax_rates;
		}

		$field   = static function ( $key ) use ( $args ) {
			return isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ? (string) $args[ $key ] : '';
		};
		$address = Address::from_taxable_tuple( array( $field( 'country' ), $field( 'state' ), $field( 'postcode' ), $field( 'city' ) ) );

		if ( 'US' !== $address->country() ) {
			return $matched_tax_rates;
		}

		$by_tax_area = $this->is_saving_rates_by_tax_area();

		$this->adding_tax_area_rates = true;
		try {
			// A lookup reads the set it saves with no postcode and the set's label as the city.
			$own_set = $by_tax_area && null !== self::$saving_tax_area_set && '' === $address->postcode() && TaxAreaRates::location( $address->city() ) === self::$saving_tax_area_set ? self::$saving_tax_area_set : null;

			$matched_tax_rates = $this->without_other_sets( $matched_tax_rates, $args, $address, $own_set );

			if ( ! $by_tax_area ) {
				return $matched_tax_rates;
			}

			$entry = $this->get_tax_area_lookup()->get( $address ) ?? $this->get_tax_area_of_plain_zip( $address );
			if ( null === $entry ) {
				return $matched_tax_rates;
			}

			$area_rows = $this->get_tax_area_rows( $address, $entry['label'], $field( 'tax_class' ) );
			if ( empty( $area_rows ) ) {
				return $matched_tax_rates;
			}

			$by_priority = array();
			foreach ( $this->get_tax_rate_priorities( array_keys( $matched_tax_rates ) ) as $rate_id => $priority ) {
				if ( ! isset( $area_rows[ $priority ] ) ) {
					$by_priority[ $priority ] = array( $rate_id => $matched_tax_rates[ $rate_id ] );
				}
			}
			foreach ( $area_rows as $priority => $row ) {
				$by_priority[ $priority ] = $row;
			}
			ksort( $by_priority );

			$rates = array();
			foreach ( $by_priority as $row ) {
				$rates += $row;
			}

			return $rates;
		} finally {
			$this->adding_tax_area_rates = false;
		}//end try
	}

	/**
	 * The rates WooCommerce matched for an address, without the rows of tax area sets other than its own read.
	 *
	 * WooCommerce keeps one row per priority, the most specific, then the oldest. A set's
	 * row, limited to a City only, ties with a row limited to the typed postcode and city,
	 * so an older set row stands in front of the address's own row at its priority (State
	 * Sales Tax for Montezuma, CO 80435 behind the rural MONTEZUMA set). Taking the set's
	 * row out alone would leave the priority empty. So at each priority a set's row is
	 * taken out at, the row WooCommerce matches without the sets' rows goes in (see
	 * find_rates_without_sets()).
	 *
	 * Only a row named after a tax area that the typed city is one of the labels of can be
	 * a set's, so the rate table is read only when one was matched: never for an address
	 * whose city is not a set's label.
	 *
	 * @param array       $matched_tax_rates Rates WooCommerce matched, by rate id, lowest priority first.
	 * @param array       $args              The location and tax class they were matched for, as WooCommerce got them.
	 * @param Address     $address           The typed address.
	 * @param string|null $own_set           The set a lookup reads its own rows of, if any.
	 * @return array
	 */
	private function without_other_sets( array $matched_tax_rates, array $args, Address $address, $own_set ) {
		$city = TaxAreaRates::location( $address->city() );
		if ( '' === $city ) {
			return $matched_tax_rates;
		}

		$candidates = array();
		foreach ( $matched_tax_rates as $rate_id => $rate ) {
			$name      = is_array( $rate ) && isset( $rate['label'] ) && is_scalar( $rate['label'] ) ? (string) $rate['label'] : '';
			$separator = strpos( $name, ' : ' );
			if ( false !== $separator && 0 < $separator && TaxAreaRates::is_label( substr( $name, 0, $separator ), $city ) ) {
				$candidates[] = $rate_id;
			}
		}
		if ( empty( $candidates ) ) {
			return $matched_tax_rates;
		}

		$priorities = $this->get_tax_rate_priorities( array_keys( $matched_tax_rates ) );

		$freed = array();
		foreach ( $this->get_tax_area_sets_of_rows( $candidates ) as $rate_id => $label ) {
			if ( $label !== $own_set && isset( $priorities[ $rate_id ] ) ) {
				$freed[] = $priorities[ $rate_id ];
				unset( $matched_tax_rates[ $rate_id ], $priorities[ $rate_id ] );
			}
		}
		if ( empty( $freed ) ) {
			return $matched_tax_rates;
		}

		$by_priority = array();
		foreach ( $priorities as $rate_id => $priority ) {
			$by_priority[ $priority ] = array( $rate_id => $matched_tax_rates[ $rate_id ] );
		}
		foreach ( $this->find_rates_without_sets( $args, $freed, $own_set ) as $priority => $row ) {
			$by_priority[ $priority ] = $row;
		}
		ksort( $by_priority );

		$rates = array();
		foreach ( $by_priority as $row ) {
			$rates += $row;
		}

		return $rates;
	}

	/**
	 * The row WooCommerce matches for a location at each of some priorities when the rows
	 * of tax area sets are left out, as `WC_Tax::find_rates()` gives it.
	 *
	 * The same match as WooCommerce's (`WC_Tax::get_matched_tax_rates()`, unchanged from
	 * 9.x to 11.4): country and state, or blank; a postcode, ZIP wildcard or range with the
	 * city or no city; the city with no postcode; or no location. Rows are ranked as
	 * WooCommerce ranks them: country, then state, then the most postcodes, then the most
	 * cities, then the oldest.
	 *
	 * @param array       $args       The location and tax class, as WooCommerce got them.
	 * @param int[]       $priorities Priorities.
	 * @param string|null $own_set    A set whose rows are not left out, if any.
	 * @return array<int, array> Priority => array( rate id => rate ), for the priorities a row matches at.
	 */
	private function find_rates_without_sets( array $args, array $priorities, $own_set ) {
		global $wpdb;

		$field     = static function ( $key ) use ( $args ) {
			return isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) ? (string) $args[ $key ] : '';
		};
		$country   = strtoupper( $field( 'country' ) );
		$state     = strtoupper( $field( 'state' ) );
		$city      = strtoupper( $field( 'city' ) );
		$postcode  = wc_normalize_postcode( wc_clean( $field( 'postcode' ) ) );
		$tax_class = sanitize_title( $field( 'tax_class' ) );

		$priorities = array_values( array_unique( array_map( 'intval', $priorities ) ) );
		sort( $priorities );

		$cache_key = WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'wc_connect_rates_without_sets_' . md5( wp_json_encode( array( $country, $state, $city, $postcode, $tax_class, $priorities, $own_set ) ) );
		$found     = wp_cache_get( $cache_key, 'taxes' );
		if ( is_array( $found ) ) {
			return $found;
		}

		// The postcodes a row can be limited to and match, as WooCommerce finds them.
		$postcode_search = wc_get_wildcard_postcodes( $postcode, $country );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce's own range lookup; cached above.
		$postcode_ranges = $wpdb->get_results( "SELECT tax_rate_id, location_code FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE location_type = 'postcode' AND location_code LIKE '%...%'" );
		if ( $postcode_ranges ) {
			foreach ( wc_postcode_location_matcher( $postcode, $postcode_ranges, 'tax_rate_id', 'location_code', $country ) as $matched_postcodes ) {
				$postcode_search = array_merge( $postcode_search, $matched_postcodes );
			}
		}
		$postcode_search = array_values( array_unique( array_map( 'strval', $postcode_search ) ) );
		if ( empty( $postcode_search ) ) {
			$postcode_search = array( '' );
		}

		$postcode_placeholders = implode( ',', array_fill( 0, count( $postcode_search ), '%s' ) );
		$priority_placeholders = implode( ',', array_fill( 0, count( $priorities ), '%d' ) );

		// WooCommerce has no API for this. Cached above, by the taxes cache prefix. The
		// interpolated parts are lists of placeholders.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tax_rates.tax_rate_id, tax_rates.tax_rate_country, tax_rates.tax_rate_state, tax_rates.tax_rate_priority, tax_rates.tax_rate, tax_rates.tax_rate_name, tax_rates.tax_rate_shipping, tax_rates.tax_rate_compound,
				COUNT( locations.location_id ) AS postcode_count, COUNT( locations2.location_id ) AS city_count
				FROM {$wpdb->prefix}woocommerce_tax_rates AS tax_rates
				LEFT OUTER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations ON tax_rates.tax_rate_id = locations.tax_rate_id
				LEFT OUTER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations2 ON tax_rates.tax_rate_id = locations2.tax_rate_id
				WHERE tax_rates.tax_rate_country IN ( %s, '' ) AND tax_rates.tax_rate_state IN ( %s, '' ) AND tax_rates.tax_rate_class = %s
				AND tax_rates.tax_rate_priority IN ( {$priority_placeholders} )
				AND (
					( locations.location_type IS NULL )
					OR (
						locations.location_type = 'postcode' AND locations.location_code IN ( {$postcode_placeholders} )
						AND (
							( locations2.location_type = 'city' AND locations2.location_code = %s )
							OR NOT EXISTS ( SELECT sub.tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS sub WHERE sub.location_type = 'city' AND sub.tax_rate_id = tax_rates.tax_rate_id )
						)
					)
					OR (
						locations.location_type = 'city' AND locations.location_code = %s
						AND NOT EXISTS ( SELECT sub.tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS sub WHERE sub.location_type = 'postcode' AND sub.tax_rate_id = tax_rates.tax_rate_id )
					)
				)
				GROUP BY tax_rates.tax_rate_id",
				array_merge( array( $country, $state, $tax_class ), $priorities, $postcode_search, array( $city, $city ) )
			)
		);
		// phpcs:enable

		$results = is_array( $results ) ? $results : array();
		usort(
			$results,
			static function ( $first, $second ) {
				$rank = static function ( $row ) {
					return array(
						(int) $row->tax_rate_priority,
						'' === $row->tax_rate_country ? 1 : 0,
						(string) $row->tax_rate_country,
						'' === $row->tax_rate_state ? 1 : 0,
						(string) $row->tax_rate_state,
						0 - (int) $row->postcode_count,
						0 - (int) $row->city_count,
						(int) $row->tax_rate_id,
					);
				};

				return $rank( $first ) <=> $rank( $second );
			}
		);

		$sets  = $this->get_tax_area_sets_of_rows( wp_list_pluck( $results, 'tax_rate_id' ) );
		$found = array();
		foreach ( $results as $row ) {
			$rate_id  = (int) $row->tax_rate_id;
			$priority = (int) $row->tax_rate_priority;
			if ( isset( $found[ $priority ] ) || ( isset( $sets[ $rate_id ] ) && $sets[ $rate_id ] !== $own_set ) ) {
				continue;
			}

			$found[ $priority ] = array(
				$rate_id => array(
					'rate'     => (float) $row->tax_rate,
					'label'    => $row->tax_rate_name,
					'shipping' => $row->tax_rate_shipping ? 'yes' : 'no',
					'compound' => $row->tax_rate_compound ? 'yes' : 'no',
				),
			);
		}

		wp_cache_set( $cache_key, $found, 'taxes' );

		return $found;
	}

	/**
	 * The set a ZIP+4 no lookup matched gets from its plain ZIP, see add_tax_area_rates().
	 *
	 * Only where WooCommerce matches a ZIP+4 to rows limited to its 5-digit ZIP (11.3.1 and
	 * later), as the plain ZIP's rows tax it there when rates are saved per typed address.
	 *
	 * @param Address $address The typed address.
	 * @return array{area: string, label: string}|null
	 */
	private function get_tax_area_of_plain_zip( Address $address ) {
		$postcode = $address->to_find_rates_args()['postcode'];
		if ( 9 !== strlen( $postcode ) || ! ctype_digit( $postcode ) ) {
			return null;
		}

		$zip = substr( $postcode, 0, 5 );
		if ( ! in_array( $zip, wc_get_wildcard_postcodes( $postcode, 'US' ), true ) ) {
			return null;
		}

		return $this->get_tax_area_lookup()->get(
			Address::from_options(
				array(
					'to_country' => $address->country(),
					'to_state'   => $address->state(),
					'to_zip'     => $zip,
					'to_city'    => $address->city(),
				)
			)
		);
	}

	/**
	 * Which of the rows are a tax area's set, and its label (see TaxAreaRates::set_of_row()).
	 *
	 * @param int[] $rate_ids Rate ids.
	 * @return array<int, string> Rate id => label, for the rows that are a set's.
	 */
	private function get_tax_area_sets_of_rows( array $rate_ids ) {
		global $wpdb;

		$rate_ids = array_values( array_filter( array_map( 'absint', $rate_ids ) ) );
		if ( empty( $rate_ids ) ) {
			return array();
		}

		$cache_key = WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'wc_connect_tax_area_sets_of_rows_' . md5( implode( ',', $rate_ids ) );
		$sets      = wp_cache_get( $cache_key, 'taxes' );

		if ( ! is_array( $sets ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $rate_ids ), '%d' ) );

			// WooCommerce has no API for several rows' locations. Cached above, by the taxes cache prefix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$results = $wpdb->get_results( $wpdb->prepare( "SELECT rates.tax_rate_id, rates.tax_rate_name, rates.tax_rate, locations.location_type, locations.location_code FROM {$wpdb->prefix}woocommerce_tax_rates AS rates LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS locations ON locations.tax_rate_id = rates.tax_rate_id WHERE rates.tax_rate_id IN ( {$placeholders} ) ORDER BY locations.location_id", $rate_ids ), ARRAY_A );

			$rows = array();
			foreach ( is_array( $results ) ? $results : array() as $result ) {
				$rate_id = (int) $result['tax_rate_id'];
				if ( ! isset( $rows[ $rate_id ] ) ) {
					$rows[ $rate_id ] = array(
						'name'      => (string) $result['tax_rate_name'],
						'rate'      => (float) $result['tax_rate'],
						'postcodes' => array(),
						'cities'    => array(),
					);
				}
				if ( 'postcode' === $result['location_type'] ) {
					$rows[ $rate_id ]['postcodes'][] = (string) $result['location_code'];
				} elseif ( 'city' === $result['location_type'] ) {
					$rows[ $rate_id ]['cities'][] = (string) $result['location_code'];
				}
			}

			$rates = $this->get_tax_area_rates();
			$sets  = array();
			foreach ( $rows as $rate_id => $row ) {
				$label = $rates->set_of_row( $row['name'], $row['rate'], $row['postcodes'], $row['cities'] );
				if ( null !== $label ) {
					$sets[ $rate_id ] = $label;
				}
			}

			wp_cache_set( $cache_key, $sets, 'taxes' );
		}//end if

		return $sets;
	}

	/**
	 * A tax area variant's rows in a tax class, one per priority, as `WC_Tax::find_rates()` gives them.
	 *
	 * @param Address $address   The typed address, for its country and state.
	 * @param string  $label     The variant's label.
	 * @param string  $tax_class Tax class.
	 * @return array<int, array> Priority => array( rate id => rate ).
	 */
	private function get_tax_area_rows( Address $address, $label, $tax_class ) {
		$cache_key = WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'wc_connect_tax_area_rows_' . md5( implode( '|', array( $address->country(), $address->state_compact(), $label, sanitize_title( $tax_class ) ) ) );
		$rows      = wp_cache_get( $cache_key, 'taxes' );

		if ( is_array( $rows ) ) {
			return $rows;
		}

		$area = Address::from_options(
			array(
				'to_country' => $address->country(),
				'to_state'   => $address->state(),
				'to_city'    => $label,
			)
		);

		$rows = array();
		foreach ( $this->get_rates_scoped_to_address( $area, $tax_class ) as $row ) {
			// The oldest row at a priority, as WooCommerce picks between equal rows.
			if ( isset( $rows[ $row['tax_rate_priority'] ] ) ) {
				continue;
			}

			$rows[ $row['tax_rate_priority'] ] = array(
				$row['tax_rate_id'] => array(
					'rate'     => (float) $row['tax_rate'],
					'label'    => $row['tax_rate_name'],
					'shipping' => $row['tax_rate_shipping'] ? 'yes' : 'no',
					'compound' => ! empty( $row['tax_rate_compound'] ) ? 'yes' : 'no',
				),
			);
		}

		wp_cache_set( $cache_key, $rows, 'taxes' );

		return $rows;
	}

	/**
	 * The priorities of rate rows.
	 *
	 * @param int[] $rate_ids Rate ids.
	 * @return array<int, int> Rate id => priority, in the order given.
	 */
	private function get_tax_rate_priorities( array $rate_ids ) {
		global $wpdb;

		$rate_ids = array_values( array_filter( array_map( 'absint', $rate_ids ) ) );
		if ( empty( $rate_ids ) ) {
			return array();
		}

		$cache_key  = WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'wc_connect_tax_rate_priorities_' . md5( implode( ',', $rate_ids ) );
		$priorities = wp_cache_get( $cache_key, 'taxes' );

		if ( ! is_array( $priorities ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $rate_ids ), '%d' ) );

			// WooCommerce has no API for several rows' priorities. Cached above, by the taxes cache prefix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$results = $wpdb->get_results( $wpdb->prepare( "SELECT tax_rate_id, tax_rate_priority FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id IN ( {$placeholders} )", $rate_ids ), ARRAY_A );

			$priorities = array();
			foreach ( is_array( $results ) ? $results : array() as $result ) {
				$priorities[ (int) $result['tax_rate_id'] ] = (int) $result['tax_rate_priority'];
			}

			wp_cache_set( $cache_key, $priorities, 'taxes' );
		}

		$ordered = array();
		foreach ( $rate_ids as $rate_id ) {
			if ( isset( $priorities[ $rate_id ] ) ) {
				$ordered[ $rate_id ] = $priorities[ $rate_id ];
			}
		}

		return $ordered;
	}

	/**
	 * Add the tools that merge saved rates by tax area to WooCommerce > Status > Tools.
	 *
	 * Only while rates are saved by tax area: merged rows would otherwise be saved again
	 * per typed address by the next lookups.
	 *
	 * @internal Hooked to woocommerce_debug_tools.
	 *
	 * @param mixed $tools Tools.
	 * @return mixed
	 */
	public function add_tax_area_tools( $tools ) {
		if ( ! is_array( $tools ) || ! $this->is_saving_rates_by_tax_area() ) {
			return $tools;
		}

		$tools['wc_connect_preview_tax_area_merge'] = array(
			'name'     => __( 'Preview merging automated tax rates by tax area', 'woocommerce-services' ),
			'button'   => __( 'Preview merge', 'woocommerce-services' ),
			'desc'     => __( 'Lists how the automated tax rates saved for each postcode and city would be merged into one set per tax area. Nothing is changed.', 'woocommerce-services' ),
			'callback' => array( $this, 'preview_tax_area_merge' ),
		);

		$tools['wc_connect_merge_tax_area_rates'] = array(
			'name'     => __( 'Merge automated tax rates by tax area', 'woocommerce-services' ),
			'button'   => __( 'Merge tax rates', 'woocommerce-services' ),
			'desc'     => sprintf(
				'<strong class="red">%1$s</strong> %2$s',
				__( 'Note:', 'woocommerce-services' ),
				__( 'Merges the automated tax rates saved for each postcode and city into one set per tax area, and deletes the rest. Run it at the start of a filing period, so that no tax report for the period lists a place on two lines. A CSV backup of all tax rates is saved first. To undo the merge, delete all tax rates and import the backup with Import CSV in WooCommerce > Settings > Tax. Rates you renamed or limited to other places are left as they are. Orders keep the taxes they were charged. Run the preview first.', 'woocommerce-services' )
			),
			'callback' => array( $this, 'merge_tax_area_rates' ),
		);

		return $tools;
	}

	/**
	 * What merging saved rates by tax area would do. Changes nothing.
	 *
	 * @internal Callback of the WooCommerce > Status > Tools tool.
	 *
	 * @return string
	 */
	public function preview_tax_area_merge() {
		return TaxAreaRates::format_report( $this->get_tax_area_rates()->merge( true ), 20, ' | ' );
	}

	/**
	 * Merge saved rates by tax area.
	 *
	 * @internal Callback of the WooCommerce > Status > Tools tool.
	 *
	 * @return string
	 */
	public function merge_tax_area_rates() {
		if ( ! $this->is_saving_rates_by_tax_area() ) {
			return __( 'Nothing was changed: automated tax rates are not saved by tax area.', 'woocommerce-services' );
		}

		return TaxAreaRates::format_report( $this->get_tax_area_rates()->merge( false ), 20, ' | ' );
	}

	/**
	 * Merge the automated tax rates saved for each postcode and city into one set per tax area.
	 *
	 * Run it at the start of a filing period, so that no tax report for the period lists a
	 * place on two lines. Writes a CSV backup of all tax rates first, and changes nothing if
	 * that fails. To undo the merge, delete all tax rates and import the backup with Import
	 * CSV in WooCommerce > Settings > Tax. Rates renamed or limited to other places are left
	 * as they are. Orders keep the taxes they were charged. Works only while the
	 * wc_services_save_tax_rates_by_tax_area filter is on.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List what would be merged, and change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wc-services merge-tax-area-rates --dry-run
	 *     wp wc-services merge-tax-area-rates
	 *
	 * @internal WP-CLI command.
	 *
	 * @param array $args       Positional arguments, none.
	 * @param array $assoc_args Options.
	 */
	public function run_tax_area_merge_command( $args, $assoc_args ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI passes both.
		if ( ! $this->is_saving_rates_by_tax_area() ) {
			WP_CLI::error( 'Automated tax rates are not saved by tax area. Turn on the wc_services_save_tax_rates_by_tax_area filter first.' );
		}

		$report = $this->get_tax_area_rates()->merge( ! empty( $assoc_args['dry-run'] ) );

		WP_CLI::log( TaxAreaRates::format_report( $report ) );

		if ( false === $report['backed_up'] || ! empty( $report['running'] ) ) {
			WP_CLI::error( 'Nothing was changed.' );
		}

		WP_CLI::success( $report['dry_run'] ? 'Dry run done.' : 'Merged.' );
	}

	/**
	 * Stop a state-wide rate from adding to the rates just written for an address.
	 *
	 * `WC_Tax::find_rates()` keeps one row per priority. The components TaxJar
	 * returned sit at priorities 1 to N, so a merchant's state-wide row at a higher
	 * priority still matches the address and is added on top of them. Checkout and
	 * an admin Recalculate apply only the rate ids TaxJar returned, but everything
	 * else that reads the rate table (REST and POS orders, shipping) would charge both.
	 *
	 * For each such priority this adds a 0% row limited to the address's postcode and
	 * city. It outranks the state-wide row at that priority, so the table gives the
	 * address what TaxJar returned, and every other address still gets the merchant's
	 * row. The merchant's row is not changed.
	 *
	 * The row is not marked for shipping, and it still keeps the merchant's row off
	 * shipping: `WC_Tax::find_shipping_rates()` picks one row per priority first and
	 * only then drops the rows not marked for shipping. Marked for shipping, it would
	 * put a $0 tax line on every order that ships to the address and taxes shipping from
	 * the table: a REST or POS order, or checkout when TaxJar does not answer.
	 *
	 * Only rows with no postcode or city are covered; a merchant's own local rows are
	 * left as they are. Nothing is added for VAT rows, which are country-wide, or for
	 * an address with no postcode or city, since the new row could not outrank anything.
	 * The next lookup for the address finds the 0% row at that priority instead of the
	 * state-wide one, so nothing more is added.
	 *
	 * The rows are inserted directly rather than through create_or_update_tax_rate(),
	 * which would update a row at that priority limited to exactly the address, such as
	 * a merchant's own.
	 *
	 * The merge tool runs this for each set it merged (see TaxAreaRates::merge()), with the
	 * set's priorities as the components.
	 *
	 * @param array  $location      Location in the `to_*` shape, as written.
	 * @param string $tax_class     Tax class the components were written in.
	 * @param int[]  $priorities    Priorities the components were written at.
	 * @param array  $jurisdictions County and city names, for the row name.
	 * @param bool   $dry_run       Only find the priorities, add nothing.
	 * @return int[] The priorities a 0% row was added at, or would be in a dry run.
	 */
	private function shadow_unscoped_rates_above_components( $location, $tax_class, array $priorities, array $jurisdictions, $dry_run = false ) {
		$address   = $this->get_rate_table_address( $location, false );
		$locations = $address->to_rate_table_locations();
		$added     = array();

		if ( '' === $locations['postcode'] && '' === $locations['city'] ) {
			return $added;
		}

		$matched = WC_Tax::find_rates( $address->to_find_rates_args( $tax_class ) );

		foreach ( array_keys( is_array( $matched ) ? $matched : array() ) as $rate_id ) {
			$row = WC_Tax::_get_tax_rate( $rate_id );

			if ( ! $row || in_array( (int) $row['tax_rate_priority'], $priorities, true ) || $this->tax_rate_has_locations( $rate_id ) ) {
				continue;
			}

			$added[] = (int) $row['tax_rate_priority'];
			if ( $dry_run ) {
				continue;
			}

			$this->_log( ':: Adding A 0% Rate Beside A State-Wide Rate At Priority ' . (int) $row['tax_rate_priority'] . ' ::' );

			$shadow_id = WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $address->country(),
					'tax_rate_state'    => $address->state_compact(),
					'tax_rate_name'     => self::generate_nullified_rate_name( $address->country(), $jurisdictions ),
					'tax_rate_priority' => (int) $row['tax_rate_priority'],
					'tax_rate_compound' => false,
					'tax_rate_shipping' => 0,
					'tax_rate'          => 0,
					'tax_rate_class'    => $tax_class,
				)
			);

			WC_Tax::_update_tax_rate_postcodes( $shadow_id, $locations['postcode'] );
			WC_Tax::_update_tax_rate_cities( $shadow_id, $locations['city'] );
		}//end foreach

		return $added;
	}

	/**
	 * Validate TaxJar API request json value and add the error to log.
	 *
	 * @param string $json The JSON-encoded request body.
	 *
	 * @return bool
	 */
	public function validate_taxjar_request( $json ) {
		$this->_log( ':::: TaxJar API request validation ::::' );

		$body    = json_decode( $json, true );
		$address = $this->get_address_parts( $body );

		if ( empty( $address['from_country'] ) ) {
			$this->_error( 'API request is stopped. Empty origin country.' );

			return false;
		}

		if ( empty( $address['to_country'] ) ) {
			$this->_error( 'API request is stopped. Empty destination country.' );

			return false;
		}

		if ( ( 'US' === $address['to_country'] || 'CA' === $address['to_country'] ) && empty( $address['to_state'] ) ) {
			$this->_error( 'API request is stopped. Country destination is set to US or CA but the state is empty.' );

			return false;
		}

		if ( 'US' === $address['to_country'] && empty( $address['to_zip'] ) ) {
			$this->_error( 'API request is stopped. Country destination is set to US but the zip code is empty.' );

			return false;
		}

		if (
			'US' === $address['to_country'] && 'US' === $address['from_country']
			&& $address['from_state'] !== $address['to_state']
		) {
			$this->_error( 'API request is stopped. US from_state !== to_state, tax don\'t apply.' );

			return false;
		}

		// Apply this validation only if the destination country is the US and the zip code is 5 or 10 digits long.
		if ( 'US' === $address['to_country'] && in_array( strlen( $address['to_zip'] ), array( 5, 10 ) ) && ! WC_Validation::is_postcode( $address['to_zip'], $address['to_country'] ) ) {
			$this->_error( 'API request is stopped. Country destination is set to US but the zip code has incorrect format.' );

			return false;
		}

		if ( 'US' === $address['from_country'] && ! WC_Validation::is_postcode( $address['from_zip'], $address['from_country'] ) ) {
			$this->_error( 'API request is stopped. Country store is set to US but the zip code has incorrect format.' );

			return false;
		}

		$this->_log( 'API request is in good format.' );

		return true;
	}

	/**
	 * Wrap SmartCalcs API requests in a transient-based caching layer.
	 *
	 * Based on the TaxJar plugin. The cache key is derived from a canonical
	 * projection of the body rather than its raw bytes — see get_cache_signature().
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/4b481f5/includes/class-wc-taxjar-integration.php#L451
	 *
	 * @param string $json       The JSON-encoded request body.
	 * @param string $from_state The origin state code.
	 *
	 * @return mixed|WP_Error
	 */
	public function smartcalcs_cache_request( $json, $from_state ) {
		$cache_key           = 'tj_tax_' . hash( 'md5', $this->get_cache_signature( $json ) );
		$zip_state_cache_key = false;
		$request             = json_decode( $json );
		$to_zip              = isset( $request->to_zip ) ? (string) $request->to_zip : false;
		$to_state            = isset( $request->to_state ) ? strtoupper( (string) $request->to_state ) : false;
		if ( $to_zip && $to_state ) {
			$zip_state_cache_key = strtolower( 'tj_tax_' . $to_zip . '_' . $to_state );
			$response            = get_transient( $zip_state_cache_key );
		}
		$response = ! empty( $response ) ? $response : get_transient( $cache_key );
		if ( $response && 'CA' !== $from_state ) {
			// If $from_state is not California, we need to check for incorrect California tax nexus.
			try {
				$this->check_for_incorrect_california_tax_nexus( $response['body'], true, $from_state );
			} catch ( Exception $e ) {
				$this->_log( 'Error checking for incorrect California tax nexus: ' . $e->getMessage() );
			}
		}
		$response_code    = wp_remote_retrieve_response_code( $response );
		$save_error_codes = array( 404, 400 );

		// Clear the taxjar notices before calculating taxes or using cached response.
		if ( $this->notifier ) {
			$this->notifier->clear_notices( 'taxjar' );
		}

		if ( false === $response ) {
			if ( array_key_exists( $cache_key, $this->failed_lookups_in_request ) ) {
				$this->_log( 'Not requesting again: this lookup already failed in this request.' );

				return $this->failed_lookups_in_request[ $cache_key ];
			}

			if ( $this->is_failed_lookup_remembered( $cache_key ) ) {
				// Logged even without debug logging, so an outage shows one line per skipped step. Not
				// error(): that would replace the admin notice that shows why the lookup failed.
				$this->logger->log( 'Not requesting tax again: this lookup failed less than a minute ago (' . $cache_key . ').', 'WCS Tax', true );

				return null;
			}

			$response      = $this->send_lookup( $json );
			$response_code = wp_remote_retrieve_response_code( $response );
			$body          = json_decode( wp_remote_retrieve_body( $response ) );
			if ( 'CA' !== $from_state ) {
				// If $from_state is not California, we need to check for incorrect California tax nexus.
				try {
					$this->check_for_incorrect_california_tax_nexus( $body, false, $from_state );
				} catch ( Exception $e ) {
					$this->_log( 'Error checking for incorrect California tax nexus: ' . $e->getMessage() );
				}
			}
			$is_zip_to_state_mismatch = (
				isset( $body->detail )
				&& is_string( $body->detail )
				&& $to_zip
				&& $to_state
				&& false !== strpos( $body->detail, 'to_zip ' . $to_zip )
				&& false !== strpos( $body->detail, 'to_state ' . $to_state )
			);
			$transient_set            = false;

			if ( 200 == $response_code ) {
				set_transient( $cache_key, $response, $this->cache_time );
			} elseif ( in_array( $response_code, $save_error_codes ) ) {
				if ( 400 == $response_code
					&& $is_zip_to_state_mismatch
					&& $zip_state_cache_key
				) {
					$transient_set = set_transient( $zip_state_cache_key, $response, $this->address_cache_time );
				}

				if ( ! $transient_set ) {
					set_transient( $cache_key, $response, $this->error_cache_time );
				}
			} elseif ( false !== $response ) {
				// Only a lookup that actually went out is worth skipping. Our own validation
				// stopping a request costs no round trip, and re-running it is what re-adds
				// the shopper's notice after clear_notices() above.
				$this->failed_lookups_in_request[ $cache_key ] = $response;

				if ( $this->is_cart_lookup ) {
					set_transient( 'failed_' . $cache_key, true, $this->failed_lookup_cache_time );
				}
			}//end if
		}//end if

		if ( in_array( $response_code, $save_error_codes ) ) {
			$this->_log( 'Retrieved the error from the cache. Received (' . $response['response']['code'] . '): ' . $response['body'] );
			$this->_error( 'Error retrieving the tax rates. Received (' . $response['response']['code'] . '): ' . $response['body'] );
			++$this->refused_lookups;
			return false;
		}

		return $response;
	}

	/**
	 * Whether a cart lookup failed moments ago and should not be sent again yet.
	 *
	 * Each checkout step is its own request, so without this every step waits for the
	 * same failing server. Placing the order always asks: its total is what the shopper
	 * pays, and the server may be back. Order lookups do not use this. An order's payment
	 * page remembers a failure by order instead (see look_up_order_on_pay_page()), and the
	 * other order lookups always ask, because no shopper is waiting on them.
	 *
	 * @param string $cache_key Cache key of the lookup.
	 * @return bool
	 */
	private function is_failed_lookup_remembered( $cache_key ) {
		if ( ! $this->is_cart_lookup || $this->is_placing_order() ) {
			return false;
		}

		return false !== get_transient( 'failed_' . $cache_key );
	}

	/**
	 * Whether this request is placing an order.
	 *
	 * Classic checkout fires its action before it totals the cart. Block checkout totals
	 * the cart before its action on WooCommerce 11.0 and after it from 11.1, so the
	 * request is checked as well. The action still covers an order placed by a checkout
	 * request dispatched from code, which has no route of its own.
	 *
	 * @return bool
	 */
	private function is_placing_order() {
		if ( did_action( 'woocommerce_before_checkout_process' ) || did_action( 'woocommerce_store_api_checkout_update_customer_from_request' ) ) {
			return true;
		}

		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';

		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD']
			&& is_string( $route ) && 1 === preg_match( '#^/?wc/store/v[0-9]+/checkout/?$#', $route );
	}

	/**
	 * Time limit for a cart lookup, in seconds.
	 *
	 * @return int
	 */
	private function get_cart_lookup_timeout() {
		/**
		 * Filters how many seconds a cart or checkout step waits for a tax lookup.
		 *
		 * Raise it if the tax service often takes longer than this to answer your store. A
		 * lookup that takes longer counts as failed, so the cart shows no tax until the
		 * order is placed, and each step can make the shopper wait this long. From 3.7.8 it
		 * also limits the lookup when the payment page of an order whose last lookup got no
		 * answer is shown. Placing the order, paying for an order and other order lookups do
		 * not use this limit.
		 *
		 * @since 3.7.7
		 *
		 * @param int $timeout Time limit in whole seconds. Values that are not numbers or are below 1 fall back to 10.
		 */
		$timeout = apply_filters( 'wc_services_cart_tax_lookup_timeout', self::CART_LOOKUP_TIMEOUT );

		return is_numeric( $timeout ) && (int) $timeout >= 1 ? (int) $timeout : self::CART_LOOKUP_TIMEOUT;
	}

	/**
	 * Send a lookup, with a short time limit when a shopper is waiting on a cart total or
	 * on an order's payment page.
	 *
	 * Placing the order and paying for an order keep the long limit. A failure there
	 * charges the saved rates or $0 tax, which cannot be collected later, and the earlier
	 * steps and page views skip a failed lookup, so it costs one wait.
	 *
	 * @param string $json Request body.
	 * @return mixed What smartcalcs_request() returned.
	 */
	private function send_lookup( $json ) {
		$short_limit = $this->is_pay_page_lookup || ( $this->is_cart_lookup && ! $this->is_placing_order() );
		if ( ! $short_limit ) {
			return $this->smartcalcs_request( $json );
		}

		$timeout       = $this->get_cart_lookup_timeout();
		$lookup_path   = trailingslashit( self::PROXY_PATH ) . 'taxes';
		$limit_timeout = static function ( $args, $url ) use ( $lookup_path, $timeout ) {
			if ( is_array( $args ) && is_string( $url ) && false !== strpos( $url, $lookup_path ) ) {
				$args['timeout'] = $timeout;
			}

			return $args;
		};

		// proxy_request() always sets its own long time limit; shorten it for this one call only.
		add_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX, 2 );

		try {
			return $this->smartcalcs_request( $json );
		} finally {
			remove_filter( 'http_request_args', $limit_timeout, PHP_INT_MAX );
		}
	}

	/**
	 * Make a TaxJar SmartCalcs API request through the WCS proxy.
	 *
	 * Modified from TaxJar's plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/82bf7c58/includes/class-wc-taxjar-integration.php#L440
	 *
	 * @param string $json The JSON-encoded request body.
	 *
	 * @return array|WP_Error
	 */
	public function smartcalcs_request( $json ) {
		$path = trailingslashit( self::PROXY_PATH ) . 'taxes';

		// Validate the request before sending a request.
		if ( ! $this->validate_taxjar_request( $json ) ) {
			return false;
		}

		$this->_log( 'Requesting: ' . $path . ' - ' . $json );

		$response = $this->api_client->proxy_request(
			$path,
			array(
				'method'  => 'POST',
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => $json,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->_error( 'Error retrieving the tax rates. Received (' . $response->get_error_code() . '): ' . $response->get_error_message() );
		} elseif ( 200 == $response['response']['code'] ) {
			return $response;
		} elseif ( 404 == $response['response']['code'] || 400 == $response['response']['code'] ) {
			$this->_error( 'Error retrieving the tax rates. Received (' . $response['response']['code'] . '): ' . $response['body'] );

			return $response;
		} else {
			$this->_error( 'Error retrieving the tax rates. Received (' . $response['response']['code'] . '): ' . $response['body'] );
		}
	}

	/**
	 * Exports existing tax rates to a CSV and clears the table.
	 *
	 * Ported from TaxJar's plugin.
	 * See: https://github.com/taxjar/taxjar-woocommerce-plugin/blob/42cd4cd0/taxjar-woocommerce.php#L75
	 *
	 * When the CSV is written but the tables cannot be cleared, that is logged.
	 *
	 * @since 3.7.9 Returns whether the CSV was written.
	 *
	 * @return bool Whether the rates were written to a CSV: false when there were none or the
	 *              file could not be written, and then the rates are not cleared.
	 */
	public function backup_existing_tax_rates() {

		// Back up all tax rates to a csv file.
		$backed_up = WC_Connect_Functions::backup_existing_tax_rates();

		if ( ! $backed_up ) {
			return false;
		}

		global $wpdb;

		// Delete all tax rates.
		$rates_cleared     = $wpdb->query( 'TRUNCATE ' . $wpdb->prefix . 'woocommerce_tax_rates' );
		$locations_cleared = $wpdb->query( 'TRUNCATE ' . $wpdb->prefix . 'woocommerce_tax_rate_locations' );
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		// The addresses matched to the tax areas' sets go with the sets (WOOTAX-314), and
		// so does a merge stopped part way: its rows are gone. A request served mid-update
		// may not load the tax area classes (see has_tax_area_classes()): it still drops the
		// stopped merge, and keeps the matches. A match to a set with no rows changes nothing.
		if ( self::has_tax_area_classes() ) {
			$this->get_tax_area_lookup()->forget_all();
		}
		delete_option( self::TAX_AREA_MERGE_RUN_OPTION );

		// TRUNCATE fires no tax rate hook: drop the damaged rows notice's stored result, so it
		// lists no deleted row. Drop its dismissed rows too once the rate table was emptied, as
		// the row IDs start again from 1. When that TRUNCATE failed the rows are still there:
		// keep the dismissed rows, and only check again.
		if ( class_exists( DamagedRatesNotice::class ) ) {
			if ( false === $rates_cleared ) {
				( new DamagedRatesNotice() )->forget();
			} else {
				( new DamagedRatesNotice() )->reset();
			}
		}

		if ( false === $rates_cleared || false === $locations_cleared ) {
			$this->logger->log( 'Automated taxes are on and the store\'s tax rates were backed up to a CSV, but they could not be cleared from the tax rate table.', 'WCS Tax', true );
		}

		return true;
	}

	/**
	 * Remember that automated taxes were turned on before the Terms of Service were accepted.
	 *
	 * Until the terms are accepted the integration does not run, so the store keeps charging its
	 * own tax rates and they are not backed up yet. init() backs them up and clears them once the
	 * terms are accepted. Hooked to add_option_wc_connect_taxes_enabled on a request that starts
	 * with the terms not accepted, also when it accepts them.
	 *
	 * @internal
	 *
	 * @since 3.7.9
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  The value saved.
	 */
	public function remember_automated_taxes_added_before_tos( $option, $value ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature of the add_option_{$option} hook.
		$this->remember_automated_taxes_changed_before_tos( false, $value );
	}

	/**
	 * Remember that automated taxes were turned on before the Terms of Service were accepted,
	 * or forget it when they are turned off again. Hooked to update_option_wc_connect_taxes_enabled
	 * on a request that starts with the terms not accepted, also when it accepts them.
	 *
	 * @internal
	 *
	 * @since 3.7.9
	 *
	 * @param mixed $old_value The value before.
	 * @param mixed $value     The value saved.
	 */
	public function remember_automated_taxes_updated_before_tos( $old_value, $value ) {
		$this->remember_automated_taxes_changed_before_tos( $old_value, $value );
	}

	/**
	 * Keep the note that the rates still need a backup in step with the automated taxes option.
	 *
	 * @param mixed $old_value The value before.
	 * @param mixed $value     The value saved.
	 */
	private function remember_automated_taxes_changed_before_tos( $old_value, $value ) {
		if ( 'yes' !== $value ) {
			WC_Connect_Options::delete_option( self::BACKUP_PENDING_OPTION_NAME );
		} elseif ( 'yes' !== $old_value ) {
			WC_Connect_Options::update_option( self::BACKUP_PENDING_OPTION_NAME, 0 );
		}
	}

	/**
	 * Remember that automated taxes are already on while the setup opt-in waits for the Terms of
	 * Service, so the rates are backed up and cleared once the terms are accepted.
	 *
	 * 3.7.8 saved the tax task's "Yes please" before the terms were accepted without a note, and a
	 * store whose terms were reset while automated taxes were on has none either. Automated taxes
	 * do not run until the terms are accepted, so such a store still charges its own rates. Once
	 * they run, the rates are backed up and cleared, as turning automated taxes on does.
	 *
	 * @internal Called by WC_Connect_Loader::pre_wc_init() while the terms are not accepted and the
	 *           setup opt-in waits.
	 *
	 * @since 3.7.9
	 */
	public function remember_automated_taxes_on_while_opt_in_waits() {
		// Only autoloaded options are read, so this adds no query while the opt-in waits, also
		// when the option was never saved. The settings page and the REST settings API save it
		// with autoload on.
		$alloptions = wp_load_alloptions();
		if ( ! isset( $alloptions[ self::OPTION_NAME ] ) || 'yes' !== $alloptions[ self::OPTION_NAME ] ) {
			return;
		}

		$this->note_backup_pending();
	}

	/**
	 * Back up and clear the rates as automated taxes are turned on. The request that accepts the
	 * Terms of Service only leaves the note, so the next request, which starts with the terms
	 * accepted, backs them up and clears them: when two requests overlap as the terms get
	 * accepted, the acceptance can be lost again, and then automated taxes do not run and the
	 * rates must stay.
	 *
	 * When the backup cannot be written, the rates are kept, the failure is logged, and the
	 * backup is tried again an hour later, as for the note's backup. A backup that is written, or
	 * a table with nothing to back up, drops the note of an earlier failed try, see
	 * drop_failed_backup_note().
	 */
	private function back_up_rates_on_turning_on() {
		if ( $this->defer_backup_turned_on_before_tos ) {
			$this->note_backup_pending();
			return;
		}

		// Another request is backing up the rates right now. Reading them while it clears them
		// would write a broken CSV, so this request leaves the note instead: the next request
		// backs up what that one left, if anything, also when it could not write its CSV. A CSV
		// written in the same second as that one's gets a name of its own, so it never replaces it.
		if ( ! $this->lock_backup() ) {
			$this->note_backup_pending();
			return;
		}

		try {
			// Rates still there without a CSV mean the backup failed; an empty table had nothing
			// to back up.
			if ( ! $this->backup_existing_tax_rates() && $this->has_tax_rates() ) {
				$this->note_backup_failed( null );
			} else {
				$this->drop_failed_backup_note();
			}
		} finally {
			$this->unlock_backup();
		}
	}

	/**
	 * Drop the note of an earlier failed backup, once turning automated taxes on has backed up the
	 * rates or found none.
	 *
	 * Its retry would clear the rates up to the ID it holds. The TRUNCATE gives those IDs back, so
	 * it would delete rates added after this backup (WOOTAX-523). A note without that ID stays: a
	 * request that found this one backing up left it, so the next request backs up what is left.
	 */
	private function drop_failed_backup_note() {
		// This request's options may be older than a note another request wrote.
		wp_cache_delete( 'alloptions', 'options' );
		$alloptions = wp_load_alloptions();
		if ( ! isset( $alloptions[ 'wc_connect_' . self::BACKUP_PENDING_OPTION_NAME ] ) ) {
			return;
		}

		if ( is_array( WC_Connect_Options::get_option( self::BACKUP_PENDING_OPTION_NAME, 0 ) ) ) {
			WC_Connect_Options::delete_option( self::BACKUP_PENDING_OPTION_NAME );
		}
	}

	/**
	 * Note that the backup of rates failed, so it is tried again an hour later, and log it.
	 *
	 * @param int|null $max_rate_id Highest ID of the rates an earlier failed try found, or null
	 *                              to take the rates there now. The retry clears only those, so
	 *                              rates the merchant adds after the failed try are kept, as a
	 *                              save while automated taxes are already on keeps rates added since.
	 */
	private function note_backup_failed( $max_rate_id ) {
		WC_Connect_Options::update_option(
			self::BACKUP_PENDING_OPTION_NAME,
			array(
				'failed_at'   => time(),
				'max_rate_id' => null === $max_rate_id ? $this->get_max_tax_rate_id() : $max_rate_id,
			)
		);
		$this->logger->log( 'Automated taxes are on, but the store\'s tax rates could not be backed up, so they were kept. The backup is tried again in an hour.', 'WCS Tax', true );
	}

	/**
	 * Take the database lock of the backup of rates, without waiting for it.
	 *
	 * Requests that start together can all find the rates still to back up. A request that
	 * read the rates before another one cleared them, and their postcodes and cities after,
	 * would write a CSV that charges each rate across its whole state, so only the request that
	 * holds this lock backs up and clears the rates.
	 *
	 * @return bool False when another request holds the lock. True when this request holds it,
	 *              or when the database cannot take it: then the backup runs as before.
	 */
	private function lock_backup() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database lock, held across requests; nothing to cache.
		$locked = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $this->get_backup_lock_name() ) );
		if ( '0' === $locked ) {
			return false;
		}

		$this->holds_backup_lock = '1' === $locked;

		return true;
	}

	/**
	 * Release the database lock of the backup of rates, if this request holds it.
	 */
	private function unlock_backup() {
		global $wpdb;

		if ( ! $this->holds_backup_lock ) {
			return;
		}

		$this->holds_backup_lock = false;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the database lock taken in lock_backup().
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->get_backup_lock_name() ) );
	}

	/**
	 * Name of the database lock of the backup of rates. Database locks are shared by every
	 * database on the server, so the name holds this site's database and table prefix.
	 *
	 * @return string
	 */
	private function get_backup_lock_name() {
		global $wpdb;

		return 'wc_connect_tax_backup_' . md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $wpdb->prefix );
	}

	/**
	 * Note that the rates still need their backup, unless a note is already there. A note that
	 * holds the time of a failed backup stays as it is.
	 */
	private function note_backup_pending() {
		$alloptions = wp_load_alloptions();
		if ( isset( $alloptions[ 'wc_connect_' . self::BACKUP_PENDING_OPTION_NAME ] ) ) {
			return;
		}

		WC_Connect_Options::update_option( self::BACKUP_PENDING_OPTION_NAME, 0 );
	}

	/**
	 * Leave the backup of rates turned on before the Terms of Service were accepted to the next
	 * request, which starts with the terms accepted. Automated taxes turned on during this
	 * request wait for that request too: by the settings page or the REST settings API (for
	 * example the tax task's save from a tab opened before), or by the old setup wizard's choice,
	 * which is_enabled() turns into automated taxes.
	 *
	 * When two requests overlap as the terms get accepted, the acceptance can be lost again, and
	 * then automated taxes do not run. The rates must stay then, so the request that accepts the
	 * terms does not clear them.
	 *
	 * @internal Called by WC_Connect_Loader::pre_wc_init() on the request that accepts the terms.
	 *
	 * @since 3.7.9
	 */
	public function defer_backup_turned_on_before_tos() {
		$this->defer_backup_turned_on_before_tos = true;
	}

	/**
	 * Back up and clear the rates of a store that turned automated taxes on before the Terms of
	 * Service were accepted, once, now that the integration runs.
	 *
	 * The note is dropped once the rates are written to a CSV, or when there are none. When the
	 * backup cannot be written, the rates are kept, the failure is logged, and the backup is tried
	 * again an hour later. The retry writes the whole table to the CSV but clears only the rates
	 * that were there at the failed try.
	 *
	 * Only one request at a time backs up. A request that finds another one backing up leaves
	 * the note to the next request.
	 */
	private function back_up_rates_turned_on_before_tos() {
		// The note is autoloaded while it exists, so on a store without it this reads nothing
		// from the database. get_option() would query for the missing option on every request.
		$alloptions = wp_load_alloptions();
		if ( ! isset( $alloptions[ 'wc_connect_' . self::BACKUP_PENDING_OPTION_NAME ] ) || $this->defer_backup_turned_on_before_tos ) {
			return;
		}

		// Within the hour after a failed backup, take no lock and reload no options: both options
		// are autoloaded, so this reads nothing from the database. back_up_noted_rates() checks
		// the hour again once it holds the lock. A note of a store that turned automated taxes
		// off is still dropped there.
		$note = WC_Connect_Options::get_option( self::BACKUP_PENDING_OPTION_NAME, 0 );
		if ( is_array( $note ) && 'yes' === get_option( self::OPTION_NAME ) && time() - (int) ( $note['failed_at'] ?? 0 ) < HOUR_IN_SECONDS ) {
			return;
		}

		if ( ! $this->lock_backup() ) {
			return;
		}

		try {
			$this->back_up_noted_rates();
		} finally {
			$this->unlock_backup();
		}
	}

	/**
	 * Back up and clear the rates of the note, while this request holds the lock of the backup.
	 */
	private function back_up_noted_rates() {
		// Another request may have backed up and dropped the note since this one read its options.
		wp_cache_delete( 'alloptions', 'options' );
		$alloptions = wp_load_alloptions();
		if ( ! isset( $alloptions[ 'wc_connect_' . self::BACKUP_PENDING_OPTION_NAME ] ) ) {
			return;
		}

		if ( 'yes' !== get_option( self::OPTION_NAME ) ) {
			WC_Connect_Options::delete_option( self::BACKUP_PENDING_OPTION_NAME );
			return;
		}

		$note        = WC_Connect_Options::get_option( self::BACKUP_PENDING_OPTION_NAME, 0 );
		$failed_at   = is_array( $note ) ? (int) ( $note['failed_at'] ?? 0 ) : (int) $note;
		$max_rate_id = is_array( $note ) && isset( $note['max_rate_id'] ) ? (int) $note['max_rate_id'] : null;
		if ( time() - $failed_at < HOUR_IN_SECONDS ) {
			return;
		}

		// The CSV decides: once it is written, the note goes, also when the rates could not be
		// cleared (that is logged) or a tax lookup has already saved a rate again. Trying again
		// would only write the same CSV. When nothing was written, rates that are still there
		// mean the backup failed; an empty table had nothing to back up.
		if ( null === $max_rate_id ) {
			$backed_up = $this->backup_existing_tax_rates();
		} else {
			$backed_up = $this->back_up_and_clear_rates_up_to( $max_rate_id );
		}

		if ( ! $backed_up && $this->has_tax_rates() ) {
			$this->note_backup_failed( $max_rate_id );
			return;
		}

		WC_Connect_Options::delete_option( self::BACKUP_PENDING_OPTION_NAME );
	}

	/**
	 * Back up the whole tax rate table to a CSV and clear the rates up to the given ID, the rates
	 * that were there when an earlier backup failed. Rates added since are kept.
	 *
	 * @param int $max_rate_id Highest tax rate ID to clear.
	 * @return bool Whether the rates were written to a CSV.
	 */
	private function back_up_and_clear_rates_up_to( $max_rate_id ) {
		global $wpdb;

		if ( ! WC_Connect_Functions::backup_existing_tax_rates() ) {
			return false;
		}

		// A request served mid-update may not load the tax area classes (see
		// has_tax_area_classes()): it keeps the matches, as backup_existing_tax_rates() does.
		$clears_a_set = self::has_tax_area_classes() && $this->rates_up_to_hold_a_tax_area_set( $max_rate_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk clear of the rates backed up above, as backup_existing_tax_rates() does with TRUNCATE; the taxes cache group is invalidated below.
		$locations_cleared = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id <= %d", $max_rate_id ) );
		$rates_cleared     = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id <= %d", $max_rate_id ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		// The addresses matched to the tax areas' sets go with the sets (WOOTAX-314) when rows of
		// a set are cleared. Matches are forgotten all at once, so when the cleared rates are only
		// the store's own, the matches stay: the rows of sets a lookup saved after the failed try
		// are kept, and still tax their addresses when the tax service does not answer. A merge
		// stopped part way is dropped: rows it moved may be gone.
		if ( $clears_a_set ) {
			$this->get_tax_area_lookup()->forget_all();
		}
		delete_option( self::TAX_AREA_MERGE_RUN_OPTION );

		// DELETE fires no tax rate hook either: drop the damaged rows notice's stored result, so
		// it lists no deleted row. Dismissed rows can stay: DELETE does not start the row IDs
		// again, and the notice knows a dismissed row by its name and place too.
		if ( class_exists( DamagedRatesNotice::class ) ) {
			( new DamagedRatesNotice() )->forget();
		}

		if ( false === $rates_cleared || false === $locations_cleared ) {
			$this->logger->log( 'Automated taxes are on and the store\'s tax rates were backed up to a CSV, but they could not be cleared from the tax rate table.', 'WCS Tax', true );
		}

		return true;
	}

	/**
	 * Whether the rates up to the given ID hold a row of a tax area's set (see
	 * TaxAreaRates::set_of_row()).
	 *
	 * @param int $max_rate_id Highest tax rate ID to look at.
	 * @return bool
	 */
	private function rates_up_to_hold_a_tax_area_set( $max_rate_id ) {
		global $wpdb;

		// A set's row is a US row named "<area> : <tax>", with one City location and no postcode.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once, on the retry of a failed backup, right before those rows are cleared; a cached answer could be stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT rates.tax_rate_name, rates.tax_rate, cities.location_code
				FROM {$wpdb->prefix}woocommerce_tax_rates AS rates
				INNER JOIN {$wpdb->prefix}woocommerce_tax_rate_locations AS cities ON cities.tax_rate_id = rates.tax_rate_id AND cities.location_type = 'city'
				WHERE rates.tax_rate_id <= %d AND rates.tax_rate_country = %s AND rates.tax_rate_name LIKE %s
				AND 1 = ( SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS all_cities WHERE all_cities.tax_rate_id = rates.tax_rate_id AND all_cities.location_type = 'city' )
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}woocommerce_tax_rate_locations AS postcodes WHERE postcodes.tax_rate_id = rates.tax_rate_id AND postcodes.location_type = 'postcode' )",
				$max_rate_id,
				'US',
				'%' . $wpdb->esc_like( ' : ' ) . '%'
			),
			ARRAY_A
		);

		$sets = $this->get_tax_area_rates();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( null !== $sets->set_of_row( (string) $row['tax_rate_name'], (float) $row['tax_rate'], array(), array( (string) $row['location_code'] ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Highest ID in WooCommerce's tax rate table.
	 *
	 * @return int
	 */
	private function get_max_tax_rate_id() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once, when a backup fails, to keep the rates added after it.
		return (int) $wpdb->get_var( "SELECT MAX(tax_rate_id) FROM {$wpdb->prefix}woocommerce_tax_rates" );
	}

	/**
	 * Whether WooCommerce's tax rate table has a rate.
	 *
	 * @return bool
	 */
	private function has_tax_rates() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tells a backup that could not be written from a table with nothing to back up, right after backup_existing_tax_rates() read it; a cached answer could be stale.
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}woocommerce_tax_rates LIMIT 1" );
	}

	/**
	 * Checks if currently on the WooCommerce order page.
	 *
	 * @return boolean
	 */
	public function on_order_page() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! isset( $screen->id ) ) {
			return false;
		}

		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			return false;
		}

		$wc_order_screen_id = wc_get_page_screen_id( 'shop_order' );
		if ( ! $wc_order_screen_id ) {
			return false;
		}

		// If HPOS is enabled, and we're on the Orders list page, return false.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: under HPOS the Orders list and the single order screen share one screen id, and only the single order screen carries WooCommerce's action arg. This just tells the two apart before deciding whether to enqueue assets.
		if ( 'woocommerce_page_wc-orders' === $wc_order_screen_id && ! isset( $_GET['action'] ) ) {
			return false;
		}

		return $screen->id === $wc_order_screen_id;
	}

	/**
	 * Admin New Order Assets
	 */
	public function load_taxjar_admin_new_order_assets() {
		if ( ! $this->on_order_page() ) {
			return;
		}
		// Load Javascript for WooCommerce new order page.
		wp_enqueue_script( 'wc-taxjar-order', $this->wc_connect_base_url . 'woocommerce-services-new-order-taxjar-' . WC_Connect_Loader::get_wcs_version() . '.js', array( 'jquery' ), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Served from the Connect Server and the version is already in the file name, so no ?ver= is wanted.
	}

	/**
	 * Check for incorrect California tax nexus in the TaxJar API response or cached response.
	 *
	 * @param string|object $response_body The TaxJar response body (JSON string when cached, object otherwise).
	 * @param bool          $cached        Whether the response body comes from the cache.
	 * @param string        $from_state    The origin state code.
	 *
	 * @return void
	 *
	 * @throws Exception When the to_state, to_country, or has_nexus values are not set.
	 */
	private function check_for_incorrect_california_tax_nexus( $response_body, $cached, $from_state ): void {
		$log_suffix = 'in TaxJar API response.';

		if ( $cached ) {
			$response_body = json_decode( $response_body );
			$log_suffix    = 'in cached response.';
		}

		$to_state   = isset( $response_body->tax->jurisdictions->state ) ? strtoupper( $response_body->tax->jurisdictions->state ) : 'not set';
		$to_country = isset( $response_body->tax->jurisdictions->country ) ? strtoupper( $response_body->tax->jurisdictions->country ) : 'not set';
		$has_nexus  = isset( $response_body->tax->has_nexus ) ? $response_body->tax->has_nexus : null;

		if ( 'CA' === $to_state && 'US' === $to_country && true === $has_nexus ) {
			$this->_log(
				sprintf(
					'Incorrect California tax nexus detected %1$s (from_state: %2$s, to_state: %3$s, to_country: %4$s, has_nexus: %5$s).',
					$log_suffix,
					$from_state ? $from_state : 'unknown',
					$to_state,
					$to_country,
					json_encode( $has_nexus ),
				)
			);
		}

		if ( 'not set' === $to_state || 'not set' === $to_country || null === $has_nexus ) {
			throw new Exception( sprintf( 'One or more values are not set : to_state=>%1$s, to_country=>%2$s, has_nexus=>%3$s', esc_html( $to_state ), esc_html( $to_country ), esc_html( wp_json_encode( $has_nexus ) ) ) );
		}
	}

	/**
	 * Whether an out-of-cart recalculation of this order should have its taxes preserved.
	 *
	 * Both halves of the preserve/restore pair consult this, because they hang off hooks
	 * with different firing conditions: preserve_order_taxes_on_recalculation() runs from
	 * calculate_taxes(), while restore_order_taxes_after_recalculation() runs from
	 * calculate_totals() whether or not taxes were recalculated. A snapshot can therefore
	 * reach the restore half without this having been evaluated on the way in.
	 *
	 * The gates are exclusionary: preservation runs for ANY out-of-cart recalculation of
	 * an existing order — the REST/address-change path this fix targets, but also WP-CLI,
	 * cron, and Action Scheduler runs. That breadth is intentional: once an order is
	 * placed its tax is a record of what was charged, so we preserve it on every
	 * programmatic recalculation, not only the REST path that prompted this fix.
	 *
	 * @since 3.7.1
	 *
	 * @param WC_Abstract_Order $order The order being recalculated. A refund comes here too.
	 * @return bool
	 */
	private function should_preserve_order_taxes( $order ) {
		// A refund takes its tax from the order when it's created, and has no address or
		// order changes of its own to compare. Reading them would fail on a refund.
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		// The cart/checkout flow populates response_rate_ids and manages its own taxes.
		if ( ! empty( $this->response_rate_ids ) ) {
			return false;
		}

		// Admin order edits recalculate over AJAX and are handled by calculate_backend_totals().
		// That skips an order whose tax is locked, so its tax is preserved here instead. An
		// order asked about again after a lookup that got no answer is not such an edit: the
		// Action Scheduler's async runner, an AJAX request, creates renewals too.
		if ( wp_doing_ajax() && ! $this->order_tax_is_locked( $order ) && ! isset( $this->orders_asked_again[ (int) $order->get_id() ] ) ) {
			return false;
		}

		// A new order that does not exist yet has no recorded taxes to preserve.
		if ( ! $order->get_id() ) {
			return false;
		}

		// WC zeroes the taxes of an exempt order; restoring them would undo the exemption.
		/**
		 * Filters whether an order is VAT exempt. A WooCommerce core filter, applied here
		 * with the same arguments WC_Abstract_Order::calculate_taxes() passes.
		 *
		 * @since 3.7.1 Applied by this plugin.
		 *
		 * @param bool     $is_vat_exempt Whether the order is VAT exempt.
		 * @param WC_Order $order         The order being recalculated.
		 */
		if ( apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
			return false;
		}

		return true;
	}

	/**
	 * Whether an order's tax is locked: it is a record of what was charged, and edits keep it.
	 *
	 * The tax is fixed at the earliest of payment, invoice and shipment. WooCommerce
	 * records no invoice, so an order is locked once it has a payment date or a shipment
	 * marked fulfilled, whichever comes first. WooCommerce sets the payment date when an
	 * order first gets to processing or completed and never clears it, so an order moved
	 * back to on hold stays locked, and a cancelled or failed order that was never paid
	 * is not. Locking too early is safe; locking too late lets an edit change tax that is
	 * already due.
	 *
	 * An order that has a refund is locked too, with or without a payment date (WOOTAX-413).
	 * A refund corrects the tax that was charged, so that tax must not change after it:
	 * an edit would re-tax a line the refund already took the tax off. Any refund counts,
	 * also one with no tax (a line charged no tax, or an amount refunded with no lines,
	 * which records no refunded tax). If the merchant deletes the order's only refund, the
	 * order is not locked again.
	 *
	 * Only a WC_Order is locked here, never a refund: should_preserve_order_taxes()
	 * leaves refunds alone before it matters. A checkout draft is not locked: nothing has
	 * been charged on it, and the Store API recalculates it on every cart change.
	 *
	 * A subscription is not locked either. It is not a sale but what its renewals copy,
	 * so its tax follows its edits and the next renewal charges the tax for what it now
	 * holds. Its payment date is its last order's (WC_Subscription::get_date_paid()), so
	 * without this every active subscription would be locked. The orders it makes, the
	 * first one and each renewal, are sales, and are locked as any order is.
	 *
	 * @param mixed $order The order, a refund, or whatever a hook passed.
	 * @return bool
	 */
	private function order_tax_is_locked( $order ) {
		if ( ! $order instanceof WC_Order || 'checkout-draft' === $order->get_status() ) {
			return false;
		}

		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
			return false;
		}

		return null !== $order->get_date_paid( 'edit' ) || $this->order_has_fulfilled_shipment( $order ) || $this->order_has_refund( $order );
	}

	/**
	 * Whether an order has a refund, whatever it refunded. See order_tax_is_locked().
	 *
	 * WooCommerce caches the order's refund ids and clears them when a refund is created
	 * or deleted, so a deleted refund no longer counts.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_has_refund( WC_Order $order ) {
		return $order->get_id() && array() !== $order->get_refunds();
	}

	/**
	 * Whether any shipment of an order has been marked fulfilled.
	 *
	 * Reads WooCommerce's order fulfillments (10.2 and later), only when the store has
	 * turned them on. A fulfillment keeps the date it was first marked fulfilled, even if
	 * it is later moved back, so a shipment that was sent keeps the order locked. A draft
	 * shipment has no such date and does not lock the order. A partial shipment locks
	 * the whole order. Without the feature, or if the fulfillments can't be read, the
	 * payment date decides alone.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_has_fulfilled_shipment( WC_Order $order ) {
		if ( ! $order->get_id() || ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) || ! \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'fulfillments' ) ) {
			return false;
		}

		try {
			$fulfillments = WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( WC_Order::class, (string) $order->get_id() );
		} catch ( Throwable $e ) {
			return false;
		}

		foreach ( (array) $fulfillments as $fulfillment ) {
			if ( ! is_object( $fulfillment ) ) {
				continue;
			}

			if ( ( is_callable( array( $fulfillment, 'get_date_fulfilled' ) ) && $fulfillment->get_date_fulfilled() )
				|| ( is_callable( array( $fulfillment, 'get_is_fulfilled' ) ) && $fulfillment->get_is_fulfilled() )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a shipping line with no tax shows that the order's shipping is not taxed.
	 *
	 * A free line or one whose method is not taxable carries no tax on any order, so it
	 * says nothing about whether the address taxes shipping.
	 *
	 * @param WC_Order_Item_Shipping $item A shipping line.
	 * @return bool
	 */
	private function shipping_line_could_carry_tax( $item ) {
		return 'taxable' === $item->get_tax_status() && 0.0 !== (float) $item->get_total();
	}

	/**
	 * Preserve an order's recorded taxes when it is recalculated outside the cart.
	 *
	 * WC_Abstract_Order::calculate_taxes() recomputes item taxes against the order's
	 * current address using WC_Tax::find_rates(). TaxJar stores its rates scoped to
	 * the checkout address, so when a REST API or programmatic update changes the
	 * address the lookup returns nothing and update_taxes() wipes every tax line to
	 * zero. So the rate table is not consulted here: snapshot the existing taxes
	 * (before WC recalculates) and, once the totals have been recalculated, either
	 * restore them or re-apply the order's own rates. A negative fee takes off the tax
	 * the other items get (see split_discounts_by_charged_taxes()).
	 *
	 * If no item, fee or shipping amount changed, the recorded tax is restored exactly
	 * (so a plain re-save moves nothing, and a hand-typed figure survives it), and
	 * TaxJar is not asked.
	 *
	 * Until the order is locked its tax is not final, so an edit that changes what the
	 * tax is based on asks TaxJar once the totals are recalculated, as checkout does
	 * for every cart change: a stored rate can be wrong for the new amount (New York
	 * taxes clothing only over $110), and a new item or shipping may have none. See
	 * order_needs_tax_lookup() and lookup_order_taxes(). If TaxJar doesn't answer, the
	 * rates recorded on the order's tax lines are re-applied to the items that changed,
	 * the order gets a note, and its next recalculation asks again. See
	 * restore_order_taxes_after_recalculation().
	 *
	 * An order whose tax is locked (see order_tax_is_locked()) is different: the tax it
	 * was charged stays exactly as it is, whatever the edit, TaxJar is not asked, and the
	 * order gets a note that says what changed and what the merchant can do. An order
	 * created in this request is not locked: it gets its first tax calculation.
	 *
	 * The cart/checkout, Store API and admin-AJAX flows have their own handling and are
	 * left untouched, except an admin-AJAX recalculation of a locked order. An order with
	 * no existing tax lines and nothing to look up is left to WC, unless it is locked:
	 * then it stays at no tax. A VAT-exempt order keeps the zero tax WC gives it.
	 *
	 * Restoration happens on woocommerce_order_after_calculate_totals, the only post-
	 * recalculation hook WC fires on this path. A caller that invokes
	 * WC_Abstract_Order::calculate_taxes() directly (without a following
	 * calculate_totals()) is therefore not restored, because WC exposes no hook after
	 * calculate_taxes(); the REST API and programmatic order-update paths this targets
	 * all go through calculate_totals(). The snapshot is stashed by order id (not in a
	 * per-call closure) so a batch can recalculate many orders without stacking one-shot
	 * callbacks, and so a snapshot whose restore never fires cannot leak onto the hook.
	 *
	 * @internal Hooked to woocommerce_order_before_calculate_taxes.
	 *
	 * @param array             $args  Args passed to calculate_taxes(). Unused.
	 * @param WC_Abstract_Order $order The order being recalculated. A refund comes here too.
	 *
	 * @since 3.6.8
	 */
	public function preserve_order_taxes_on_recalculation( $args, $order ) {
		// A snapshot left by an earlier calculate_taxes() must not survive a rejected one.
		// Kept otherwise: when WC's own lookup has already wiped the tax lines, the next
		// snapshot is empty and the earlier one is the only record of what was charged.
		if ( ! $this->should_preserve_order_taxes( $order ) ) {
			unset( $this->pre_recalculation_tax_snapshots[ (int) $order->get_id() ], $this->pre_save_tax_snapshots[ (int) $order->get_id() ] );
			return;
		}

		$snapshot = $this->pre_save_tax_snapshots[ (int) $order->get_id() ] ?? $this->snapshot_order_taxes( $order );
		unset( $this->pre_save_tax_snapshots[ (int) $order->get_id() ] );

		// WC's own lookup in an earlier calculate_taxes() may have wiped the tax lines.
		// The earlier snapshot then still holds what was charged, and its own decision
		// about asking TaxJar; an empty one must not replace it.
		if ( empty( $snapshot['tax_lines'] ) && ! empty( $this->pre_recalculation_tax_snapshots[ (int) $order->get_id() ]['tax_lines'] ) ) {
			return;
		}

		$snapshot = $this->complete_order_tax_snapshot( $order, $snapshot );
		if ( null === $snapshot ) {
			return;
		}

		// Stash the snapshot keyed by order id and register a single restore handler.
		$this->pre_recalculation_tax_snapshots[ (int) $order->get_id() ] = $snapshot;

		// remove_action() first so repeated recalculations register the handler once.
		remove_action( 'woocommerce_order_after_calculate_totals', array( $this, 'restore_order_taxes_after_recalculation' ), 10 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'restore_order_taxes_after_recalculation' ), 10, 2 );
	}

	/**
	 * Add to a snapshot of an order's taxes what this edit changed and what to do about it.
	 *
	 * What changed has to be read before WC recalculates: it saves the order (and its
	 * items) while it recalculates, which clears the pending changes this relies on.
	 *
	 * @param WC_Order $order    The order about to be recalculated.
	 * @param array    $snapshot What snapshot_order_taxes() gave for it.
	 * @return array|null The snapshot with the flags restore_order_taxes_after_recalculation()
	 *                    reads, or null when there is nothing to preserve.
	 */
	private function complete_order_tax_snapshot( $order, array $snapshot ) {
		// An order whose tax is locked keeps the tax it was charged, whatever the edit. One
		// created in this request, as an import that creates an order already paid, has
		// charged nothing yet: it gets its first tax calculation.
		$snapshot['locked'] = $this->order_tax_is_locked( $order ) && ! isset( $this->orders_created_in_request['ids'][ (int) $order->get_id() ] );

		// What changed has to be read now: WC saves the order (and its items) while it
		// recalculates, which clears the pending changes this relies on.
		$snapshot['base_changes']   = $this->find_order_tax_base_changes( $order, $snapshot['locked'] );
		$snapshot['address_before'] = $this->find_order_tax_address_change( $order );
		$snapshot['no_tax_charged'] = empty( $snapshot['tax_lines'] ) && $this->order_records_no_tax_charged( $order );
		$snapshot['unrated_lines']  = $this->find_unrated_lines( $order, $snapshot );

		// What the order screen's Add item(s), Save and Update changed in earlier requests
		// and was not taken back since, which base_changes can't see here. See
		// keeps_answered_no_tax().
		$snapshot['answered_base'] = $this->get_answered_tax_base( $order, $snapshot );
		$snapshot['unseen_edits']  = null !== $snapshot['answered_base'] && $this->has_order_tax_base_edits( $order, $snapshot['answered_base'] );

		$snapshot['lookup_unanswered'] = $this->order_records_unanswered_lookup( $order );

		// A locked order is not looked up again: its tax stays at what was charged. An order
		// asked about again before its customer pays is looked up on the Store API's route
		// too (see look_up_unanswered_order()).
		$snapshot['lookup'] = ! $snapshot['locked'] && ( isset( $this->orders_asked_again[ (int) $order->get_id() ] ) || $this->order_needs_tax_lookup( $snapshot ) );

		if ( $snapshot['lookup'] ) {
			$this->orders_looked_up_in_request[ (int) $order->get_id() ] = true;
		}

		// An order charged no tax stays at no tax, unless a lookup gives it some: WC's rate
		// table would otherwise add tax it never charged. That is a locked order, and an
		// order TaxJar answered for and taxed none of.
		$snapshot['keeps_no_tax'] = empty( $snapshot['tax_lines'] ) && ( $snapshot['no_tax_charged'] || $snapshot['locked'] );

		// Without tax lines there is nothing to preserve; never turn a first-time tax
		// calculation into a zeroed one. Leave it to WC unless TaxJar is to be asked, or
		// the order keeps no tax (above).
		if ( empty( $snapshot['tax_lines'] ) && ! $snapshot['lookup'] && ! $snapshot['keeps_no_tax'] ) {
			return null;
		}

		// The note on a locked order says what the edit changed, which is read now too.
		if ( $snapshot['locked'] ) {
			$snapshot['edit'] = $this->describe_order_tax_edit( $order, $snapshot );
		}

		return $snapshot;
	}

	/**
	 * Put back the tax a locked order was charged once the admin has saved its items.
	 *
	 * WooCommerce's wc_save_order_items(), behind the order screen's Update and Save
	 * buttons, saves the items with the tax the form shows for each, then rebuilds the
	 * order's tax lines as the sum of the items' tax (update_taxes()). It recalculates no
	 * tax, so preserve_order_taxes_on_recalculation() doesn't run. On a locked order the
	 * items' tax need not add up to what was charged: a line removed after the sale took
	 * its tax off the items but not off the order. Without this, the next Update would
	 * quietly lower the tax to what the remaining items carry. The form also scales a
	 * line's tax when its quantity is changed, which would change the tax as well.
	 *
	 * So the tax is put back from the snapshot calculate_backend_totals() took before the
	 * items were saved, and an edit gets the same note as any edit of a locked order.
	 *
	 * Two buttons save the items and then recalculate in the same request: Recalculate,
	 * and a line's delete icon while lines are being edited. Their recalculation takes
	 * the snapshot over (see preserve_order_taxes_on_recalculation()), so one note covers
	 * the saved fields and the deleted line together. The Update button saves the
	 * address after the items; its note waits for that (see note_order_screen_tax_edit()).
	 *
	 * @internal Hooked to woocommerce_saved_order_items.
	 *
	 * @since 3.7.8
	 *
	 * @param mixed $order_id The order whose items were saved.
	 */
	public function keep_charged_tax_after_saving_order_items( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! isset( $this->pre_save_tax_snapshots[ $order_id ] ) ) {
			return;
		}

		if ( doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) || doing_action( 'wp_ajax_woocommerce_remove_order_item' ) ) {
			return;
		}

		$snapshot = $this->pre_save_tax_snapshots[ $order_id ];
		unset( $this->pre_save_tax_snapshots[ $order_id ] );

		$order = wc_get_order( $order_id );
		if ( ! $this->should_preserve_order_taxes( $order ) ) {
			return;
		}

		$snapshot = $this->complete_order_tax_snapshot( $order, $snapshot );
		if ( null === $snapshot || empty( $snapshot['locked'] ) ) {
			return;
		}

		$this->keep_charged_order_tax( $order, $snapshot, doing_action( 'woocommerce_process_shop_order_meta' ) );
		$this->forget_order_tax_edit( $order );
	}

	/**
	 * Say next to the order screen's Recalculate button why it keeps the tax of a paid order.
	 *
	 * A locked order (see order_tax_is_locked()) keeps the tax it was charged when it is
	 * edited or recalculated, and the only explanation is a private order note the
	 * merchant may not see. WooCommerce shows Recalculate only while the order can be
	 * edited, so the hint shows only then too: in practice, a paid order moved back to on
	 * hold, or an order that has a refund. It shows nothing for an order that isn't
	 * locked, such as a subscription. An order with a refund and no payment date gets a
	 * hint that does not say it was paid.
	 *
	 * The order items box is printed on the order screen and again by the AJAX requests
	 * that reload it, which both check the user can edit orders before printing it.
	 *
	 * @internal Hooked to woocommerce_order_item_add_action_buttons.
	 *
	 * @since 3.7.8
	 *
	 * @param mixed $order The order the box shows.
	 */
	public function show_locked_order_tax_hint( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->is_editable() || ! $this->is_enabled() || ! $this->order_tax_is_locked( $order ) ) {
			return;
		}

		$hint = null === $order->get_date_paid( 'edit' ) && $this->order_has_refund( $order )
			? __( 'The tax on an order that has a refund stays at the amount charged. If you change the order, the order notes say what changed and what to do next.', 'woocommerce-services' )
			: __( 'The tax on a paid order stays at the amount charged. If you change the order, the order notes say what changed and what to do next.', 'woocommerce-services' );

		printf(
			'<span class="description wc-connect-locked-order-tax-hint">%s</span>',
			esc_html( $hint )
		);
	}

	/**
	 * Write the note for an Update of a locked order on the order screen, once the
	 * address has been saved too.
	 *
	 * The Update button saves the items first (see
	 * keep_charged_tax_after_saving_order_items(), which keeps the tax and holds the note
	 * back), then WooCommerce's order data box saves what the address pencil changed. It
	 * recalculates nothing, so no other code of ours sees the new address. An address the
	 * order is taxed at that changed gets the address note, which also lists the item
	 * changes, as one edit over the REST API does. The tax is not looked up again.
	 *
	 * Only for an order that was locked before this Update: an order made Processing in
	 * the same save has charged nothing yet.
	 *
	 * @internal Hooked to woocommerce_process_shop_order_meta, after WooCommerce's order data box.
	 *
	 * @since 3.7.8
	 *
	 * @param mixed $order_id The saved order.
	 */
	public function note_order_screen_tax_edit( $order_id ) {
		$order_id = absint( $order_id );

		if ( ! isset( $this->order_screen_tax_edits[ $order_id ] ) ) {
			return;
		}

		$snapshot = $this->order_screen_tax_edits[ $order_id ]['snapshot'];
		$now      = $this->order_screen_tax_edits[ $order_id ]['now'];
		unset( $this->order_screen_tax_edits[ $order_id ] );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$address_before = $this->find_order_tax_address_change( $order );
		if ( null !== $address_before ) {
			$snapshot['address_before'] = $address_before;
			$snapshot['edit']           = array_merge( $snapshot['edit'], $this->describe_order_tax_address( $order ) );
			// The order's rates belong to the old address.
			$now = null;
		}

		if ( $this->locked_order_edit_needs_note( $snapshot ) ) {
			$this->mark_tax_kept_for_refund( $order );
			$this->add_order_tax_note( $order, $this->get_locked_order_tax_note( $order, $snapshot, $now ) );
		}

		$this->forget_order_tax_edit( $order );
	}

	/**
	 * Restore a preserved tax snapshot after WC has recalculated an order's totals.
	 *
	 * Looks up the snapshot captured in preserve_order_taxes_on_recalculation() for the
	 * recalculated order and, if one is present, applies it and drops it from the
	 * pending set. Keyed by order id so a batch that recalculates several orders
	 * restores each from its own snapshot.
	 *
	 * - Nothing taxable changed: the recorded tax is restored exactly.
	 * - Something taxable or the taxed address changed (see order_needs_tax_lookup()):
	 *   TaxJar is asked and its rates replace the order's tax. If that fails, the cases
	 *   below apply, and a note says the tax could not be updated.
	 * - Something changed and TaxJar was not asked or did not answer: the order's
	 *   recorded rates are re-applied to the changed items (see
	 *   reapply_order_tax_rates()).
	 * - Something changed but the order does not record its rates (orders from before
	 *   WC 3.7): the recorded tax is restored and a note says it was not updated.
	 * - The order's tax is locked (see order_tax_is_locked()): none of the above. The tax
	 *   charged stays exactly as it was, and an edit gets a note that says what changed
	 *   and what to do next (see keep_charged_order_tax()).
	 *
	 * Everything said about one recalculation goes in a single order note.
	 *
	 * @internal Hooked to woocommerce_order_after_calculate_totals.
	 *
	 * @param bool              $and_taxes Whether taxes were recalculated. Unused.
	 * @param WC_Abstract_Order $order     The order whose totals were recalculated. A refund comes here too.
	 */
	public function restore_order_taxes_after_recalculation( $and_taxes, $order ) {
		$order_id = (int) $order->get_id();

		if ( ! isset( $this->pre_recalculation_tax_snapshots[ $order_id ] ) ) {
			return;
		}

		$snapshot = $this->pre_recalculation_tax_snapshots[ $order_id ];
		unset( $this->pre_recalculation_tax_snapshots[ $order_id ] );

		// This hook fires from calculate_totals() whether or not taxes were recalculated,
		// so a snapshot can arrive here without the gates having run. Re-check them: an
		// order made VAT exempt since the snapshot was taken must not get its tax back.
		if ( ! $this->should_preserve_order_taxes( $order ) ) {
			return;
		}

		if ( ! empty( $snapshot['locked'] ) ) {
			$this->keep_charged_order_tax( $order, $snapshot );
			$this->forget_order_tax_edit( $order );
			return;
		}

		$unanswered_before = $this->unanswered_lookups;
		$lookup            = $snapshot['lookup'] ? $this->lookup_order_taxes( $order ) : null;
		$reapplied         = null;
		// Everything to say about this recalculation goes in one note.
		$notes = array();

		// The tax service did not answer: the next recalculation asks again.
		if ( $this->unanswered_lookups > $unanswered_before ) {
			$this->mark_unanswered_lookup( $order );
			$this->order_lookup_outcomes[ $order_id ] = 'unanswered';
		} elseif ( $snapshot['lookup'] && ! is_array( $lookup ) && null !== $lookup ) {
			// The address was refused (a 400 or 404, or an address that cannot be sent):
			// that is an answer, and asking again would get the same one. A checkout with
			// such an address is not marked either. The note below says what to check.
			$this->order_lookup_outcomes[ $order_id ] = $lookup;
			if ( $this->order_records_unanswered_lookup( $order ) ) {
				$this->unmark_unanswered_lookup( $order );
			}
		} elseif ( $snapshot['lookup'] ) {
			$this->order_lookup_outcomes[ $order_id ] = 'answered';
		} else {
			// Nothing was asked: that is not an answer.
			$this->order_lookup_outcomes[ $order_id ] = 'not_looked_up';
		}
		// A lookup before the customer pays that fails again says nothing here: the payment
		// page can be shown many times. See look_up_order_before_payment().
		$quiet = ! is_array( $lookup ) && isset( $this->quiet_order_lookups[ $order_id ] );
		// What TaxJar answered with no tax, on an order it gives no tax for now. A refused
		// address, or an order with nothing to ask about, counts only once an earlier edit got
		// no answer.
		$answered_base = null;
		if ( null !== $snapshot['answered_base'] && $snapshot['lookup'] && ! is_array( $lookup ) && ( isset( $snapshot['answered_base']['taxes'] ) || $this->unanswered_lookups > $unanswered_before ) ) {
			$answered_base = $this->update_answered_tax_base( $order, $snapshot );
			if ( $snapshot['tax_lines'] && ( $snapshot['base_changes']['has_changes'] || null !== $snapshot['address_before'] ) ) {
				$snapshot = $this->plan_answered_order_taxes( $order, $snapshot, $answered_base );
			}
		} elseif ( null !== $snapshot['answered_base'] && $snapshot['lookup'] && null === $lookup ) {
			// Nothing to ask about, as when the only item is taken off: the tax stays as it is.
			// The edit is stored as an order screen edit is, in case a later one takes it back.
			$edits = $this->update_answered_tax_base( $order, $snapshot );
			if ( array_filter( $edits ) ) {
				$this->save_order_tax_base_edits( $order, $edits );
			}
		}

		if ( is_array( $lookup ) ) {
			$this->orders_answered_in_request[ $order_id ] = true;
			unset( $this->orders_unanswered_in_request[ $order_id ] );

			// Every line is taxed again, in its own class.
			foreach ( $order->get_items() as $item ) {
				$this->forget_order_item_taxed_tax_class( $item );
			}
			$notes = $this->apply_looked_up_order_taxes( $order, $lookup, $snapshot );
		} elseif ( empty( $snapshot['tax_lines'] ) ) {
			// WooCommerce's tax stands, or none: either way in each line's own class.
			foreach ( $order->get_items() as $item ) {
				$this->forget_order_item_taxed_tax_class( $item );
			}
			// No tax lines to keep. An order TaxJar answered for and taxed none of stays at
			// no tax, unless it changed and TaxJar did not answer for the change: then only the
			// lines TaxJar answered for do (see untax_lines_answered_with_no_tax()). Otherwise
			// what WC calculated stands, as before the lookup existed.
			// Whether the tax service did not answer and no saved rate applied is read
			// first: restoring no tax would also take off a saved rate's tax.
			$unanswered = false === $lookup && $this->unanswered_lookups > $unanswered_before;
			// An order TaxJar answered with no tax, unchanged since, is not one: its $0 is
			// TaxJar's answer (decision D-6 on services#3083). The note below says the
			// lookup failed.
			$untaxed = $unanswered && ! $this->keeps_answered_no_tax( $order, $snapshot ) && $this->order_got_no_tax( $order );
			if ( ! empty( $snapshot['keeps_no_tax'] ) && ( null === $answered_base || $this->keeps_answered_no_tax( $order, $snapshot ) ) ) {
				$this->restore_order_taxes( $order, $snapshot );
			}

			if ( $untaxed ) {
				// The order has no tax because the tax service did not answer.
				if ( ! $quiet && ! $this->untaxed_order_is_noted( $order ) ) {
					$notes[] = $this->get_untaxed_order_note();
					$this->record_untaxed_order( $order );
				}
			} else {
				$notes[] = $this->get_failed_order_tax_lookup_note( $lookup );
				// The store's saved rates taxed the order, and the note does not say how
				// much: a later answer's "Tax recalculated" note starts from the tax before.
				// A lookup before the customer pays keeps it itself (see
				// look_up_order_on_pay_page()), and a new order had no tax before.
				if ( $unanswered && ! $quiet && $order_id && ! isset( $this->orders_created_in_request['ids'][ $order_id ] ) && 'checkout-draft' !== $order->get_status() ) {
					$this->remember_tax_before_saved_rates( $order, (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'] );
				}
			}
		} elseif ( $this->order_records_no_tax_charged( $order ) && isset( $this->orders_created_in_request['ids'][ $order_id ] ) ) {
			// A copy, such as a renewal, keeps the tax copied with it. A line added since is taxed.
			$this->restore_order_taxes( $order, $snapshot );
			$this->rebuild_order_tax_totals( $order, self::get_recorded_tax_rates( $snapshot ) );
		} elseif ( empty( $snapshot['base_changes']['has_changes'] ) ) {
			$this->restore_order_taxes( $order, $snapshot );
		} elseif ( ! $this->snapshot_records_tax_rates( $snapshot ) ) {
			$this->restore_order_taxes( $order, $snapshot );
			$notes[] = __( 'Tax was not updated after this order changed, because the order does not record the tax rates it was placed with. Check the tax on this order.', 'woocommerce-services' );
		} else {
			$reapplied = $this->reapply_order_tax_rates( $order, $snapshot );
		}//end if

		if ( null !== $answered_base ) {
			$this->untax_lines_answered_with_no_tax( $order, $answered_base );
			$this->save_answered_tax_base( $order, $answered_base );
		} elseif ( null === $snapshot['answered_base'] && $snapshot['tax_lines'] ) {
			// The merchant's tax now, also when a later edit happens to give the stored tax again.
			$order->delete_meta_data( self::NO_TAX_CHARGED_META_KEY );
		}

		// TaxJar was asked only about a line with no rates of its own (see
		// find_unrated_lines()). The edit is applied as it is without a lookup.
		if ( ! is_array( $lookup ) && null !== $lookup && ! empty( $snapshot['tax_lines'] ) && null === $snapshot['address_before'] ) {
			$notes[] = $this->get_failed_order_tax_lookup_note( $lookup );
		}

		// A note about the new address says what was done instead, with the tax change.
		if ( ! is_array( $lookup ) && null !== $lookup && ! empty( $snapshot['tax_lines'] ) && null !== $snapshot['address_before'] ) {
			$notes[] = $this->get_failed_order_tax_update_note( $order, $lookup, $reapplied );
		} elseif ( null !== $reapplied && $reapplied['moved'] ) {
			$notes[] = sprintf(
				/* translators: 1: tax before the order changed, 2: tax after. */
				__( 'Tax updated from %1$s to %2$s because the order changed. The tax rates already saved on the order were used.', 'woocommerce-services' ),
				wc_price( $reapplied['old_tax'], array( 'currency' => $order->get_currency() ) ),
				wc_price( $reapplied['new_tax'], array( 'currency' => $order->get_currency() ) )
			);
		}

		if ( ! empty( $reapplied['untaxed'] ) ) {
			$notes[] = $this->get_unrated_lines_note( $reapplied['untaxed'] );
		}

		// The notes above name only the rates saved on the order.
		if ( null !== $reapplied && ! empty( $snapshot['saved_rate_lines'] ) ) {
			$notes[] = sprintf(
				/* translators: %s: comma-separated names of order items. */
				__( 'The store\'s saved tax rates were used for %s.', 'woocommerce-services' ),
				implode( ', ', array_map( 'wp_strip_all_tags', $snapshot['saved_rate_lines'] ) )
			);
		}

		$notes = array_filter( $notes );
		if ( $notes && ! $quiet ) {
			$this->add_order_tax_note( $order, implode( ' ', $notes ) );
		}

		// The order's tax is told now: by the answer, or by a note that says what the
		// recorded rates moved it to. A later "Tax recalculated" note starts from it.
		if ( is_array( $lookup ) || ( null !== $reapplied && $reapplied['moved'] && ! $quiet && 'checkout-draft' !== $order->get_status() ) ) {
			$this->restart_tax_before_saved_rates( $order );
		}

		$this->forget_order_tax_edit( $order );
	}

	/**
	 * A note for a lookup of an order's tax that failed, when the order's address did
	 * not change.
	 *
	 * @param mixed $lookup What lookup_order_taxes() returned.
	 * @return string The note, or '' when the lookup did not fail.
	 */
	private function get_failed_order_tax_lookup_note( $lookup ) {
		if ( self::ORDER_TAX_LOOKUP_BAD_ADDRESS === $lookup ) {
			return __( 'Tax could not be calculated for this order, because its address is incomplete or has a state or ZIP code that is not valid. Check the order\'s address and its tax.', 'woocommerce-services' );
		}

		if ( self::ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS === $lookup ) {
			return __( 'Tax could not be calculated for this order, because the store address has no country or has a ZIP code that is not valid. Check the store address in WooCommerce > Settings > General, then the tax on this order.', 'woocommerce-services' );
		}

		if ( false === $lookup ) {
			return __( 'Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. Check the order\'s address and its tax.', 'woocommerce-services' );
		}

		return '';
	}

	/**
	 * Forget what was remembered about an order's edit once its recalculation is done.
	 *
	 * The old amounts and address have been used; a later recalculation of the same
	 * order in this request must compare against what is saved now.
	 *
	 * @param WC_Order $order The recalculated order.
	 */
	private function forget_order_tax_edit( $order ) {
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			unset( $this->order_item_base_before_save[ $item_id ], $this->order_items_created_in_request['ids'][ $item_id ], $this->order_item_tax_locations[ spl_object_id( $item ) ], $this->order_shipping_method_before_save[ $item_id ] );
		}
		unset( $this->order_address_before_save[ (int) $order->get_id() ], $this->orders_created_in_request['ids'][ (int) $order->get_id() ], $this->order_items_removed_in_request[ (int) $order->get_id() ] );
	}

	/**
	 * Remember an order item's taxable amount, tax class and tax status before a save
	 * changes them.
	 *
	 * The REST API saves an edited item before it recalculates the order, so by the
	 * time preserve_order_taxes_on_recalculation() runs, the item no longer shows what
	 * it was. Only the first save in a request is kept: that is what the order's
	 * recorded tax was based on.
	 *
	 * @internal Hooked to woocommerce_before_order_item_object_save.
	 *
	 * @param WC_Order_Item $item The item about to be saved.
	 *
	 * @since 3.7.1
	 */
	public function remember_order_item_base_before_save( $item ) {
		if ( ! $item instanceof WC_Order_Item || ! in_array( $item->get_type(), array( 'line_item', 'fee', 'shipping' ), true ) ) {
			return;
		}

		$item_id = (int) $item->get_id();

		if ( ! $item_id ) {
			$this->order_items_created_in_request['objects'][ spl_object_id( $item ) ] = true;
			return;
		}

		$changes = $item->get_changes();

		if ( 'shipping' === $item->get_type() && array_key_exists( 'method_id', $changes ) && ! isset( $this->order_shipping_method_before_save[ $item_id ] ) ) {
			$this->order_shipping_method_before_save[ $item_id ] = (string) $item->get_data()['method_id'];
		}

		if ( isset( $this->order_item_base_before_save[ $item_id ] ) ) {
			return;
		}

		// The quantity, name and product are kept too, for the note on a locked order.
		if ( ! array_intersect_key( $changes, array_flip( array_merge( self::ORDER_ITEM_TAX_BASE_PROPS, array( 'quantity', 'name', 'product_id', 'variation_id' ) ) ) ) ) {
			return;
		}

		// get_data() still holds the saved values until the save applies the changes.
		$this->order_item_base_before_save[ $item_id ] = self::get_order_item_tax_base( $item->get_data() );
	}

	/**
	 * Put back a line's saved tax class when a REST request resets it to its product's
	 * on an order whose tax is locked (see order_tax_is_locked()).
	 *
	 * WooCommerce's set_product() gives a line its product's current class, and the REST
	 * API calls it whenever a request sends product_id, as the apps do on every update.
	 * Without this, every app edit would rewrite the class of every line on a paid order.
	 * A class the request sent, or that isn't the one set_product() gives, stays.
	 *
	 * @internal Hooked to woocommerce_rest_set_order_item.
	 *
	 * @param WC_Order_Item $item   The item about to be saved.
	 * @param mixed         $posted The item's data in the request.
	 *
	 * @since 3.7.6
	 */
	public function keep_saved_tax_class_on_locked_order( $item, $posted = null ) {
		if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_id() || ( is_array( $posted ) && isset( $posted['tax_class'] ) ) ) {
			return;
		}

		// get_data() still holds the saved values until the save applies the changes.
		$saved = $item->get_data();

		if ( ! array_key_exists( 'tax_class', $item->get_changes() ) || (string) $saved['tax_class'] === (string) $item->get_tax_class()
			|| (int) $saved['product_id'] !== (int) $item->get_product_id() || (int) $saved['variation_id'] !== (int) $item->get_variation_id()
		) {
			return;
		}

		if ( ! $this->order_item_has_tax_class_set_product_gives( $item ) ) {
			return;
		}

		if ( ! $this->order_tax_is_locked( $item->get_order() ) ) {
			return;
		}

		try {
			$item->set_tax_class( $saved['tax_class'] );
		} catch ( WC_Data_Exception $e ) {
			// The saved class was deleted in this request (WooCommerce reads one deleted
			// earlier back as Standard). The line keeps the product's class and its tax.
			return;
		}
	}

	/**
	 * Remember the tax class a line was taxed in when a save changes its class.
	 *
	 * The line's tax, and the rates it carries, still belong to the class it had until a
	 * recalculation taxes it again. Within the request, find_order_tax_base_changes()
	 * sees the change; a later request would read those rates as its new class's, and
	 * give them to a new item in that class. So the old class is kept on the line (see
	 * TAXED_TAX_CLASS_META) until it is taxed again (see
	 * forget_order_item_taxed_tax_class()). Only for a line that carries tax, and not
	 * when the same save sets its tax too, nor when Recalculate moves the line to its
	 * product's class, which taxes it again in the same request. A line moved on again
	 * keeps the class it was taxed in.
	 *
	 * Hooked to woocommerce_before_order_item_object_save by init().
	 *
	 * @param WC_Order_Item|mixed $item The item about to be saved.
	 */
	private function remember_order_item_taxed_tax_class( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_id() || (int) $item->get_id() === $this->recalculate_moving_item_id ) {
			return;
		}

		// get_data() still holds the saved values until the save applies the changes.
		$saved   = $item->get_data();
		$changes = $item->get_changes();
		if ( ! array_key_exists( 'tax_class', $changes ) || (string) $saved['tax_class'] === (string) $item->get_tax_class() ) {
			return;
		}

		if ( array_key_exists( 'taxes', $changes ) ) {
			$item->delete_meta_data( self::TAXED_TAX_CLASS_META );
			return;
		}

		if ( ! $item->meta_exists( self::TAXED_TAX_CLASS_META ) && ! empty( $saved['taxes']['total'] ) ) {
			$item->update_meta_data( self::TAXED_TAX_CLASS_META, (string) $saved['tax_class'] );
		}
	}

	/**
	 * The tax class a line's tax belongs to, when a save changed the line's class without
	 * taxing it again (see remember_order_item_taxed_tax_class()).
	 *
	 * @param WC_Order_Item|mixed $item An order item.
	 * @return string|null The class, '' for Standard; null when the line was taxed in its own class.
	 */
	private function get_order_item_taxed_tax_class( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || ! $item->meta_exists( self::TAXED_TAX_CLASS_META ) ) {
			return null;
		}

		return (string) $item->get_meta( self::TAXED_TAX_CLASS_META, true, 'edit' );
	}

	/**
	 * Forget the tax class a line was taxed in once it is taxed again, in its own class.
	 *
	 * Saved at once: the recalculation may not save the line again.
	 *
	 * @param WC_Order_Item|mixed $item An order item.
	 */
	private function forget_order_item_taxed_tax_class( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || ! $item->meta_exists( self::TAXED_TAX_CLASS_META ) ) {
			return;
		}

		$item->delete_meta_data( self::TAXED_TAX_CLASS_META );
		if ( $item->get_id() ) {
			$item->save_meta_data();
		}
	}

	/**
	 * Forget the tax class a line was taxed in when WooCommerce has taxed it in its own
	 * class and that tax stands: not when restore_order_taxes_after_recalculation() then
	 * decides the line's tax, which forgets it itself when it taxes the line again.
	 *
	 * Hooked to woocommerce_order_item_after_calculate_taxes by init().
	 *
	 * @param WC_Order_Item|mixed $item The item WooCommerce just taxed.
	 */
	private function forget_taxed_tax_class_after_calculate_taxes( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || isset( $this->pre_recalculation_tax_snapshots[ (int) $item->get_order_id() ] ) ) {
			return;
		}

		$this->forget_order_item_taxed_tax_class( $item );
	}

	/**
	 * Remember the location WooCommerce taxed an order item for.
	 *
	 * @internal Hooked to woocommerce_order_item_after_calculate_taxes and its fee and
	 *           shipping counterparts, at the earliest priority.
	 *
	 * @param WC_Order_Item $item              The item WooCommerce just taxed.
	 * @param mixed         $calculate_tax_for The location it was taxed for.
	 *
	 * @since 3.7.1
	 */
	public function remember_order_item_tax_location( $item, $calculate_tax_for = null ) {
		if ( ! $item instanceof WC_Order_Item || ! is_array( $calculate_tax_for ) || ! isset( $this->pre_recalculation_tax_snapshots[ (int) $item->get_order_id() ] ) ) {
			return;
		}

		$this->order_item_tax_locations[ spl_object_id( $item ) ] = $calculate_tax_for;
	}

	/**
	 * Run an item's after-calculate-taxes hook again, on the tax set for it here.
	 *
	 * WooCommerce fires the hook once it has taxed an item, and other plugins adjust the
	 * tax there (an exemption plugin zeroes it). The tax set here replaces WooCommerce's,
	 * so the hook runs again with the same arguments, and those plugins adjust this tax
	 * as they adjusted WooCommerce's. Nothing runs for an item WooCommerce did not tax in
	 * this recalculation.
	 *
	 * @param WC_Order_Item $item An item whose tax was just set.
	 */
	private function run_order_item_tax_hook( $item ) {
		$key   = spl_object_id( $item );
		$hooks = self::ORDER_ITEM_TAX_HOOKS;
		if ( ! isset( $this->order_item_tax_locations[ $key ], $hooks[ $item->get_type() ] ) ) {
			return;
		}

		/**
		 * Fires after an order item's taxes are calculated. WooCommerce core's
		 * woocommerce_order_item_after_calculate_taxes, or its fee or shipping
		 * counterpart, run again on the tax this plugin set.
		 *
		 * @since 3.7.1 Run again by this plugin.
		 *
		 * @param WC_Order_Item $item              The order item.
		 * @param array         $calculate_tax_for The location the item was taxed for.
		 */
		do_action( $hooks[ $item->get_type() ], $item, $this->order_item_tax_locations[ $key ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WooCommerce core hooks, see ORDER_ITEM_TAX_HOOKS.
	}

	/**
	 * Record the id an order item was given when it was first saved.
	 *
	 * @internal Hooked to woocommerce_after_order_item_object_save.
	 *
	 * @param WC_Order_Item $item The saved item.
	 *
	 * @since 3.7.1
	 */
	public function remember_order_item_created( $item ) {
		if ( ! $item instanceof WC_Order_Item ) {
			return;
		}

		$object_id = spl_object_id( $item );

		if ( isset( $this->order_items_created_in_request['objects'][ $object_id ] ) ) {
			unset( $this->order_items_created_in_request['objects'][ $object_id ] );
			$this->order_items_created_in_request['ids'][ (int) $item->get_id() ] = true;
		}
	}

	/**
	 * Mark lines added from the order screen to an order whose tax is locked.
	 *
	 * The order screen's "Add item(s)" button saves the new lines and recalculates
	 * nothing; the merchant presses Recalculate (or Update) later, in another request. By
	 * then the lines were saved before that request, so find_order_tax_base_changes()
	 * would take them for lines the tax was charged on, and the note would not say they
	 * were added. The mark keeps them new until a recalculation has noted them (see
	 * forget_items_added_after_tax_charged()). Lines added any other way are added and
	 * recalculated in one request, which needs no mark.
	 *
	 * @internal Hooked to woocommerce_ajax_order_items_added.
	 *
	 * @since 3.7.8
	 *
	 * @param mixed $added_items The added items, keyed by item id.
	 * @param mixed $order       The order they were added to.
	 */
	public function remember_items_added_after_tax_charged( $added_items, $order = null ) {
		if ( ! is_array( $added_items ) || ! $this->order_tax_is_locked( $order ) ) {
			return;
		}

		foreach ( $added_items as $item ) {
			if ( $item instanceof WC_Order_Item && $item->get_id() && (int) $item->get_order_id() === (int) $order->get_id() ) {
				$item->update_meta_data( self::ADDED_AFTER_TAX_CHARGED_META, 'yes' );
				$item->save();
			}
		}
	}

	/**
	 * Take the mark of remember_items_added_after_tax_charged() off an order's lines once
	 * a recalculation has dealt with them.
	 *
	 * @param WC_Order $order The recalculated order.
	 */
	private function forget_items_added_after_tax_charged( $order ) {
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( $item->get_id() && $this->is_marked_added_after_tax_charged( $item ) ) {
				$item->delete_meta_data( self::ADDED_AFTER_TAX_CHARGED_META );
				$item->save();
			}
		}
	}

	/**
	 * Whether a line carries the mark of remember_items_added_after_tax_charged().
	 *
	 * @param WC_Order_Item $item An order item.
	 * @return bool
	 */
	private function is_marked_added_after_tax_charged( WC_Order_Item $item ) {
		return '' !== (string) $item->get_meta( self::ADDED_AFTER_TAX_CHARGED_META );
	}

	/**
	 * Whether a line was added with the order screen's Add item(s) in an earlier request
	 * and no recalculation has taxed it since: on a locked order (see
	 * remember_items_added_after_tax_charged()), or on one that is not, while a
	 * Recalculate whose lookup got no answer works out what changed (see
	 * remember_order_items_added()).
	 *
	 * @param WC_Order_Item $item An order item.
	 * @return bool
	 */
	private function is_added_from_order_screen_since_tax( WC_Order_Item $item ) {
		return $this->is_marked_added_after_tax_charged( $item ) || isset( $this->order_items_added_since_tax[ (int) $item->get_order_id() ][ (int) $item->get_id() ] );
	}

	/**
	 * Keep the mark of remember_items_added_after_tax_charged() off the order screen.
	 *
	 * The screen lists every meta key of a line that is not in this list, even one that
	 * starts with an underscore, and lets the merchant edit or delete it. Without the
	 * mark, the next recalculation would not say the line was added.
	 *
	 * @internal Hooked to woocommerce_hidden_order_itemmeta.
	 *
	 * @since 3.7.8
	 *
	 * @param mixed $hidden_keys Meta keys the order screen does not show.
	 * @return mixed The keys, with the mark's.
	 */
	public function hide_order_item_tax_meta( $hidden_keys ) {
		if ( ! is_array( $hidden_keys ) ) {
			return $hidden_keys;
		}

		$hidden_keys[] = self::ADDED_AFTER_TAX_CHARGED_META;
		$hidden_keys[] = self::TAXED_TAX_CLASS_META;
		$hidden_keys[] = self::TAX_CLASS_ORIGIN_META;

		return $hidden_keys;
	}

	/**
	 * Remember a line item, fee or shipping line that is about to be deleted.
	 *
	 * WC deletes an item taken off an order when the order is saved, so code that saves
	 * before recalculating (as the V4 REST orders route does) leaves no saved copy for
	 * find_order_tax_base_changes() to compare with.
	 *
	 * @internal Hooked to woocommerce_before_delete_order_item.
	 *
	 * @param int $item_id The item about to be deleted.
	 *
	 * @since 3.7.4
	 */
	public function remember_order_item_before_delete( $item_id ) {
		$item = WC_Order_Factory::get_order_item( absint( $item_id ) );

		if ( $item instanceof WC_Order_Item && in_array( $item->get_type(), array( 'line_item', 'fee', 'shipping' ), true ) ) {
			$this->remember_order_item_removed( $item );
		}
	}

	/**
	 * Remember the saved line items, fees and shipping lines an order is about to drop.
	 *
	 * WooCommerce's remove_order_items() deletes them with direct SQL (on save() since
	 * WC 11.1), so woocommerce_before_delete_order_item never fires for them.
	 *
	 * @internal Hooked to woocommerce_remove_order_items.
	 *
	 * @param WC_Abstract_Order $order The order losing the items.
	 * @param mixed             $type  The item type removed, or null for every type.
	 *
	 * @since 3.7.4
	 */
	public function remember_order_items_before_remove( $order, $type = null ) {
		if ( ! $order instanceof WC_Abstract_Order || ! $order->get_id() ) {
			return;
		}

		$types = array( 'line_item', 'fee', 'shipping' );
		if ( null !== $type ) {
			$types = array_intersect( $types, array( $type ) );
		}

		foreach ( $types as $item_type ) {
			foreach ( (array) $order->get_data_store()->read_items( $order, $item_type ) as $item ) {
				if ( $item instanceof WC_Order_Item ) {
					$this->remember_order_item_removed( $item );
				}
			}
		}
	}

	/**
	 * Follow an order item whose type was changed in place.
	 *
	 * WooCommerce Subscriptions takes an item off a subscription by changing its type
	 * (to line_item_removed), and its Undo changes it back. Leaving the taxed types
	 * counts as a removal; coming back counts as a new item, which keeps its own tax.
	 *
	 * @internal Hooked to woocommerce_update_order_item. Core fires that hook from
	 *           wc_update_order_item() with the changed columns, and from the item data
	 *           store with an item object; only the first form can change the type.
	 *
	 * @param int   $item_id The updated item.
	 * @param mixed $args    The changed columns.
	 *
	 * @since 3.7.4
	 */
	public function remember_order_item_type_change( $item_id, $args = null ) {
		if ( ! is_array( $args ) || empty( $args['order_item_type'] ) || ! is_string( $args['order_item_type'] ) ) {
			return;
		}

		$item_id = absint( $item_id );

		if ( in_array( $args['order_item_type'], array( 'line_item', 'fee', 'shipping' ), true ) ) {
			foreach ( array_keys( $this->order_items_removed_in_request ) as $order_id ) {
				unset( $this->order_items_removed_in_request[ $order_id ][ $item_id ] );
			}
			$this->order_items_created_in_request['ids'][ $item_id ] = true;
			return;
		}

		// The new type is saved already; the item loads as whatever class it now maps to.
		$item = WC_Order_Factory::get_order_item( $item_id );

		if ( $item instanceof WC_Order_Item ) {
			$this->remember_order_item_removed( $item );
		}
	}

	/**
	 * Keep a removed item that could have carried tax, for its order's next recalculation.
	 *
	 * @param WC_Order_Item $item The removed item, as it was saved.
	 */
	private function remember_order_item_removed( WC_Order_Item $item ) {
		if ( ! is_callable( array( $item, 'get_taxes' ) ) || ! is_callable( array( $item, 'get_tax_class' ) ) ) {
			return;
		}

		$this->order_items_removed_in_request[ (int) $item->get_order_id() ][ (int) $item->get_id() ] = $item;
	}

	/**
	 * Snapshot the current tax state of an order before recalculation.
	 *
	 * Captures the tax line items (with their full metadata), the per-item tax
	 * arrays, and the order-level tax totals so they can be restored verbatim after
	 * WC recalculates the order for a changed address.
	 *
	 * @since 3.6.8
	 * @param WC_Order $order The order to snapshot.
	 * @return array {
	 *   @type array  $tax_lines    Keyed by item_id; each holds the full WC_Order_Item_Tax field set.
	 *   @type array  $item_taxes   Keyed by item_id (prefix 'shipping_' for shipping items); each is a taxes array.
	 *   @type string $cart_tax     Order cart tax total.
	 *   @type string $shipping_tax Order shipping tax total.
	 *   @type string $discount_tax Order discount tax total.
	 *   @type string $total        Order total, for the note on a locked order.
	 * }
	 */
	private function snapshot_order_taxes( $order ) {
		$snapshot = array(
			'tax_lines'    => array(),
			'item_taxes'   => array(),
			'cart_tax'     => $order->get_cart_tax(),
			'shipping_tax' => $order->get_shipping_tax(),
			'discount_tax' => $order->get_discount_tax(),
			'total'        => $order->get_total(),
		);

		foreach ( $order->get_taxes() as $item_id => $tax_item ) {
			$snapshot['tax_lines'][ $item_id ] = array(
				'rate_id'            => $tax_item->get_rate_id(),
				'rate_code'          => $tax_item->get_rate_code(),
				'label'              => $tax_item->get_label(),
				'rate_percent'       => $tax_item->get_rate_percent(),
				'compound'           => $tax_item->get_compound(),
				'tax_total'          => $tax_item->get_tax_total(),
				'shipping_tax_total' => $tax_item->get_shipping_tax_total(),
			);
		}

		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			$snapshot['item_taxes'][ $item_id ] = $item->get_taxes();
		}

		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			$snapshot['item_taxes'][ 'shipping_' . $item_id ] = $item->get_taxes();
		}

		return $snapshot;
	}

	/**
	 * Restore an order's taxes from a snapshot after WC recalculated it.
	 *
	 * Puts back the per-item taxes and tax line items (with their metadata) that
	 * update_taxes() removed, and rebases the order total on the preserved tax
	 * instead of whatever WC computed for the new address, while keeping any updated
	 * non-tax amounts (such as a changed shipping total).
	 *
	 * @since 3.6.8
	 * @param WC_Order $order    The order to restore into.
	 * @param array    $snapshot Snapshot returned by snapshot_order_taxes().
	 */
	private function restore_order_taxes( $order, $snapshot ) {
		// Nothing was recorded, so there is nothing to put back. An order that keeps no tax
		// (see complete_order_tax_snapshot()) goes on: it stays at no tax.
		if ( empty( $snapshot['tax_lines'] ) && empty( $snapshot['keeps_no_tax'] ) ) {
			return;
		}

		// Restore the per-item tax arrays on line items and fees. An item added to a
		// locked order, or to one that keeps no tax, gets no tax.
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			if ( isset( $snapshot['item_taxes'][ $item_id ] ) ) {
				$item->set_taxes( $snapshot['item_taxes'][ $item_id ] );
			} elseif ( ! empty( $snapshot['locked'] ) || ! empty( $snapshot['keeps_no_tax'] ) ) {
				$item->set_taxes( false );
			}
		}

		// Restore the per-item tax arrays on shipping items.
		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			if ( isset( $snapshot['item_taxes'][ 'shipping_' . $item_id ] ) ) {
				$item->set_taxes( $snapshot['item_taxes'][ 'shipping_' . $item_id ] );
			} elseif ( ! empty( $snapshot['locked'] ) || ! empty( $snapshot['keeps_no_tax'] ) ) {
				$item->set_taxes( false );
			}
		}

		// Remove the tax lines WC rebuilt for the new address.
		foreach ( $order->get_taxes() as $tax_item ) {
			$order->remove_item( $tax_item->get_id() );
		}

		// Re-add the original tax lines, preserving their full metadata.
		foreach ( $snapshot['tax_lines'] as $tax_data ) {
			$tax_item = new WC_Order_Item_Tax();
			$tax_item->set_rate_id( $tax_data['rate_id'] );
			$tax_item->set_rate_code( $tax_data['rate_code'] );
			$tax_item->set_label( $tax_data['label'] );
			$tax_item->set_rate_percent( $tax_data['rate_percent'] );
			$tax_item->set_compound( $tax_data['compound'] );
			$tax_item->set_tax_total( $tax_data['tax_total'] );
			$tax_item->set_shipping_tax_total( $tax_data['shipping_tax_total'] );
			$order->add_item( $tax_item );
		}

		// Rebase the order total on the preserved tax. WC has already recomputed the
		// non-tax amounts (subtotal, discounts, shipping, fees), so strip whatever tax
		// it calculated for the new address and add the preserved tax back.
		$non_tax_total = (float) $order->get_total() - (float) $order->get_cart_tax() - (float) $order->get_shipping_tax();

		$order->set_cart_tax( $snapshot['cart_tax'] );
		$order->set_shipping_tax( $snapshot['shipping_tax'] );
		$order->set_discount_tax( $snapshot['discount_tax'] );
		$order->set_total( round( $non_tax_total + (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'], wc_get_price_decimals() ) );

		$order->save();
	}

	/**
	 * Work out which of an order's taxable amounts changed since it was last saved.
	 *
	 * Covers the three ways an edit reaches a recalculation: an existing item whose
	 * total, tax class or tax status changed (saved already, or still pending), an item
	 * added (no id yet, or first saved in this request), and an item removed (still
	 * saved, but no longer on the order; or deleted or retyped earlier in this request).
	 *
	 * @param WC_Order $order  The order about to be recalculated.
	 * @param bool     $locked Whether the order's tax is locked (see order_tax_is_locked()).
	 * @return array {
	 *   @type int[] $known_ids        Items saved before this request, still on the order.
	 *   @type int[] $changed_ids      Saved items whose taxable amount, tax class or tax status changed.
	 *   @type array $reclassed        Changed items whose tax class or tax status changed, keyed by item
	 *                                 id: the tax class they were taxed in.
	 *   @type array $taxed_in         Lines whose class changed in an earlier request without them being
	 *                                 taxed again, keyed by item id: the tax class they were taxed in (see
	 *                                 remember_order_item_taxed_tax_class()). On an order that is not
	 *                                 locked they are also changed and reclassed: this edit taxes them again.
	 *   @type array $new_item_taxes   Taxes of new items that arrived already taxed, keyed by spl_object_id().
	 *   @type array $removed_rate_ids What removed items were taxed at: 'classes' holds their taxes, listed by
	 *                                 tax class, and 'shipping' the rate ids of shipping;
	 *                                 'untaxed_shipping' is true when a removed shipping line carried no tax.
	 *   @type array $removed_items    The removed items as they were saved, keyed by item id.
	 *   @type bool  $has_changes      Whether anything taxable changed, including additions and removals.
	 * }
	 */
	private function find_order_tax_base_changes( $order, $locked = false ) {
		$types          = array( 'line_item', 'fee', 'shipping' );
		$known_ids      = array();
		$changed_ids    = array();
		$reclassed      = array();
		$taxed_in       = array();
		$new_item_taxes = array();
		$added          = false;
		$marked_ids     = array();

		foreach ( $order->get_items( $types ) as $item ) {
			$item_id = (int) $item->get_id();
			$is_new  = ! $item_id || isset( $this->order_items_created_in_request['ids'][ $item_id ] );

			// Added from the order screen in an earlier request, see remember_items_added_after_tax_charged()
			// and remember_order_items_added().
			$is_marked = ! $is_new && $this->is_added_from_order_screen_since_tax( $item );
			if ( $is_marked ) {
				$is_new       = true;
				$marked_ids[] = $item_id;
			}

			if ( $is_new ) {
				$added = true;

				// Its tax was set by whoever added it (the Store API copies the cart's),
				// so it was taxed at its own sale. Keyed by object: it may have no id yet.
				// Not a line added from the order screen: no tax was set for it, and the
				// screen's form posts an empty tax field for it under each of the order's
				// rates, which would read as tax of $0.
				$taxes = $item->get_taxes();
				if ( ! $is_marked && ! empty( $taxes['total'] ) ) {
					$new_item_taxes[ spl_object_id( $item ) ] = $taxes;
				}
				continue;
			}

			$known_ids[] = $item_id;

			$moved       = $this->order_item_tax_base_moved( $item );
			$taxed_class = $this->get_order_item_taxed_tax_class( $item );
			if ( array_key_exists( 'tax_class', $moved ) || array_key_exists( 'tax_status', $moved ) ) {
				$reclassed[ $item_id ] = $taxed_class ?? (string) ( $moved['tax_class'] ?? $item->get_tax_class() );
			} elseif ( null !== $taxed_class && $taxed_class !== (string) $item->get_tax_class() ) {
				// Its class changed in an earlier request and it was not taxed again. A
				// locked order keeps its tax; any other order taxes it again now.
				$taxed_in[ $item_id ] = $taxed_class;
				if ( ! $locked ) {
					$reclassed[ $item_id ] = $taxed_class;
					$moved['tax_class']    = $taxed_class;
				}
			}

			if ( $moved ) {
				$changed_ids[] = $item_id;
			}
		}//end foreach

		$saved_items = array();
		foreach ( $types as $type ) {
			$saved_items += (array) $order->get_data_store()->read_items( $order, $type );
		}
		// Items taken off and already deleted (or retyped) in this request were part of
		// what the order's tax was based on, though they are no longer saved as such.
		$saved_items += $this->order_items_removed_in_request[ (int) $order->get_id() ] ?? array();

		$removed = array_diff( array_map( 'intval', array_keys( $saved_items ) ), $known_ids, $marked_ids, array_keys( $this->order_items_created_in_request['ids'] ) );

		// A line added from the order screen and taken off again before any recalculation
		// noted it was never part of what the tax was charged on.
		$removed = array_filter(
			$removed,
			function ( $item_id ) use ( $saved_items ) {
				return ! ( $saved_items[ $item_id ] instanceof WC_Order_Item && $this->is_added_from_order_screen_since_tax( $saved_items[ $item_id ] ) );
			}
		);

		// The rates removed items were taxed at, for a new item that replaces the last
		// one of its tax class. They have to be read now: the recalculation deletes them.
		$removed_rate_ids = array(
			'classes'          => array(),
			'shipping'         => array(),
			'untaxed_shipping' => false,
		);
		foreach ( $removed as $item_id ) {
			// read_items() gives false for an item whose class cannot be loaded.
			if ( ! $saved_items[ $item_id ] instanceof WC_Order_Item ) {
				continue;
			}

			$taxes = $saved_items[ $item_id ]->get_taxes();

			if ( 'shipping' === $saved_items[ $item_id ]->get_type() ) {
				$rate_ids                             = array_keys( $this->drop_rates_added_by_save( $taxes )['total'] ?? array() );
				$removed_rate_ids['shipping']         = array_unique( array_merge( $removed_rate_ids['shipping'], $rate_ids ) );
				$removed_rate_ids['untaxed_shipping'] = $removed_rate_ids['untaxed_shipping'] || ( ! $rate_ids && $this->shipping_line_could_carry_tax( $saved_items[ $item_id ] ) );
			} elseif ( ! empty( $taxes['total'] ) && ! $this->is_negative_fee( $saved_items[ $item_id ] ) ) {
				$tax_class                                   = $this->get_order_item_taxed_tax_class( $saved_items[ $item_id ] ) ?? $saved_items[ $item_id ]->get_tax_class();
				$removed_rate_ids['classes'][ $tax_class ][] = $taxes;
			}
		}

		return array(
			'known_ids'        => $known_ids,
			'changed_ids'      => $changed_ids,
			'reclassed'        => $reclassed,
			'taxed_in'         => $taxed_in,
			'new_item_taxes'   => $new_item_taxes,
			'removed_rate_ids' => $removed_rate_ids,
			'removed_items'    => array_filter(
				array_intersect_key( $saved_items, array_flip( $removed ) ),
				static function ( $item ) {
					return $item instanceof WC_Order_Item;
				}
			),
			'has_changes'      => $added || ! empty( $removed ) || ! empty( $changed_ids ),
		);
	}

	/**
	 * Whether an order item is a fee that takes money off the order.
	 *
	 * WooCommerce taxes such a fee by splitting it across every tax class on the order,
	 * so it carries the rates of other classes too. Its rates cannot show which rates
	 * its own class uses.
	 *
	 * @param WC_Order_Item $item A line item, fee or shipping item.
	 * @return bool
	 */
	private function is_negative_fee( $item ) {
		return 'fee' === $item->get_type() && (float) $item->get_total() < 0;
	}

	/**
	 * Whether an order item is a fee that took money off the order when it was saved.
	 *
	 * @param WC_Order_Item $item A line item, fee or shipping item.
	 * @return bool
	 */
	private function fee_was_negative( $item ) {
		return 'fee' === $item->get_type() && $item->get_id() && (float) $this->get_order_item_saved_base( $item )['total'] < 0;
	}

	/**
	 * The taxes of an order's negative fees: they take off only the tax the order's items
	 * are charged.
	 *
	 * A negative fee that is not taxable is split too, as a taxable one is: WooCommerce
	 * takes tax off a negative fee whatever its tax status (WC_Order_Item_Fee::
	 * calculate_taxes(), WC_Cart_Totals::get_fees_from_cart()), so every path gives it the
	 * same tax (WOOTAX-444).
	 *
	 * Uses only the taxes on the order's items (or the ones given), never the rate table,
	 * so no TaxJar request is made (see split_discounts_by_charged_taxes()).
	 *
	 * @param WC_Order $order         The order.
	 * @param array    $taxes_by_item Optional: the taxes ('total', by rate id) each item gets,
	 *                                by spl_object_id() of the item, where they are not yet set
	 *                                on it. Default: the item's own.
	 * @return array Tax by rate id, by spl_object_id() of each negative fee. Empty for a
	 *               fee that takes no tax off.
	 */
	private function split_negative_fees_taxes( $order, array $taxes_by_item = array() ) {
		$lines = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$cost = (float) $item->get_total();
			if ( $cost < 0 ) {
				continue;
			}

			$item_taxes = array();
			if ( 'taxable' === $item->get_tax_status() ) {
				$key        = spl_object_id( $item );
				$item_taxes = array_key_exists( $key, $taxes_by_item ) ? $taxes_by_item[ $key ] : $item->get_taxes()['total'] ?? array();
			}
			$lines[] = array( $cost, (array) $item_taxes );
		}

		$discounts = array();
		foreach ( $order->get_fees() as $fee ) {
			if ( $this->is_negative_fee( $fee ) ) {
				$discounts[ spl_object_id( $fee ) ] = (float) $fee->get_total();
			}
		}

		return $this->split_discounts_by_charged_taxes( $lines, $discounts );
	}

	/**
	 * Split discounts across items by what the items cost, each share taking off the tax
	 * its item is charged.
	 *
	 * A discount is shared across the items by what they cost, as WooCommerce shares a
	 * negative fee (WC_Order_Item_Fee::get_tax_class_costs(), WC_Cart_Totals::
	 * get_fees_from_cart()): line items, shipping and fees that add to the order, taxed or
	 * not. Each item's share then takes off the tax that item is charged, in proportion:
	 * share / cost x the item's tax, per rate. For the whole discount, per rate:
	 *
	 *     discount x (the items' tax at that rate) / (the items' cost)
	 *
	 * So a share takes off no tax at a rate its item was not charged at (untaxed shipping,
	 * an exempt line, a row added to the table after the sale, a row with Shipping
	 * unticked), a line with several rates (state, county, city) has each taken off in
	 * proportion, and an order charged no tax takes none off. The discounts together are
	 * counted at no more than the items cost, so no item gives up more tax than it was
	 * charged. WooCommerce lowers such a discount itself before it taxes it on the order
	 * screen, the REST API and at checkout (calculate_totals(), get_fees_from_cart()); this
	 * also holds where taxes are calculated without that.
	 *
	 * WooCommerce instead takes each tax class's share off at every rate the rate table
	 * has for the class now, and puts the shipping in its tax class (WOOTAX-471).
	 *
	 * @param array $lines     The items that add to the order: [ cost, tax by rate id ].
	 * @param array $discounts Discount amounts, below 0, by a key, in the order they apply.
	 * @return array Tax by rate id, by the discount's key. Empty for one that takes no tax off.
	 */
	private function split_discounts_by_charged_taxes( array $lines, array $discounts ) {
		$total_cost = 0.0;
		$charged    = array();
		foreach ( $lines as list( $cost, $item_taxes ) ) {
			$total_cost += (float) $cost;
			foreach ( $item_taxes as $rate_id => $tax ) {
				$charged[ (int) $rate_id ] = ( $charged[ (int) $rate_id ] ?? 0.0 ) + (float) $tax;
			}
		}

		$split = array_fill_keys( array_keys( $discounts ), array() );
		if ( $total_cost <= 0 ) {
			return $split;
		}

		$left = $total_cost;
		foreach ( $discounts as $key => $amount ) {
			$amount = max( (float) $amount, -$left );
			if ( $amount >= 0 ) {
				continue;
			}
			$left += $amount;

			foreach ( $charged as $rate_id => $tax ) {
				if ( 0.0 === (float) $tax ) {
					continue;
				}

				$split[ $key ][ $rate_id ] = round( $amount * $tax / $total_cost, wc_get_rounding_precision() );
			}
		}

		return $split;
	}

	/**
	 * Remember the order WooCommerce is about to calculate the taxes of, so its negative
	 * fees can be split by the tax its items are charged (see
	 * split_negative_fees_by_charged_taxes()).
	 *
	 * Not a locked order: it keeps the tax it was charged. A checkout order counts: its
	 * items are taxed from the cart's answer before its fees, so its discount fee comes
	 * out as the cart's did (see split_cart_negative_fee_by_charged_taxes()). The block
	 * checkout totals a new order before it has an id; it is kept under id 0.
	 *
	 * @internal Hooked to woocommerce_order_before_calculate_taxes.
	 *
	 * @param array             $args  Args passed to calculate_taxes(). Unused.
	 * @param WC_Abstract_Order $order The order. A refund comes here too.
	 */
	public function remember_order_calculating_taxes( $args, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		unset( $this->orders_calculating_taxes[ (int) $order->get_id() ], $this->order_fees_split[ (int) $order->get_id() ] );
		if ( $this->order_tax_is_locked( $order ) ) {
			return;
		}

		$this->orders_calculating_taxes[ (int) $order->get_id() ] = $order;
	}

	/**
	 * Forget the order once its totals are calculated: from here on its taxes are this
	 * plugin's to set (see restore_order_taxes_after_recalculation()).
	 *
	 * @internal Hooked to woocommerce_order_after_calculate_totals, first.
	 *
	 * @param bool              $and_taxes Unused.
	 * @param WC_Abstract_Order $order     The order.
	 */
	public function forget_order_calculating_taxes( $and_taxes, $order ) {
		if ( $order instanceof WC_Abstract_Order ) {
			unset( $this->orders_calculating_taxes[ (int) $order->get_id() ], $this->order_fees_split[ (int) $order->get_id() ] );
		}
	}

	/**
	 * Split the negative fees of the order WooCommerce is taxing by the tax its items are
	 * charged, once a fee or the shipping has its tax.
	 *
	 * WooCommerce takes each tax class's share of a negative fee off at the rate table's
	 * rates for the class, also rates the class's items or the shipping were never charged
	 * at (see split_discounts_by_charged_taxes()). It taxes the line items first, then the
	 * fees, then the shipping, so the fees are split again after each fee and each shipping
	 * line: the last split has every item's tax from this calculation.
	 *
	 * The fee just taxed is always split. Another discount fee is split again only while
	 * it still has the taxes this split last gave it in this calculation. Any change to
	 * them after that split stands, and the fee is not split again for the rest of the
	 * calculation: a callback after this one on the same hook, one before this one on the
	 * next fee's or the shipping's hook, or any other code (see keeps_last_split()). So
	 * this plugin's own callbacks must not change a discount fee's taxes between these
	 * hooks. The next calculation splits every fee afresh.
	 *
	 * Any change counts, rounding too. WooCommerce taxes the fees before the shipping, so
	 * the split made when a discount fee is taxed still uses the shipping's old taxes. A
	 * later callback that only rounds that fee's taxes keeps this early split, and the
	 * shipping's hook then leaves the fee alone: on a Recalculate that changes the
	 * shipping's tax, for example one that first taxes it, the fee keeps the split from
	 * the shipping's old tax. That is intended: a later callback has the final say.
	 *
	 * Not on an order this plugin re-taxes once the totals are calculated (a REST or
	 * programmatic edit, see preserve_order_taxes_on_recalculation()): that splits the
	 * fee the same way, from the order's recorded rates.
	 *
	 * @internal Hooked to woocommerce_order_item_after_calculate_taxes (a fee that adds
	 *           to the order), woocommerce_order_item_fee_after_calculate_taxes (one that
	 *           takes off) and woocommerce_order_item_shipping_after_calculate_taxes (after
	 *           this plugin set the shipping's taxes).
	 *
	 * @param WC_Order_Item $item The fee or shipping line just taxed. Other items are ignored.
	 */
	public function split_negative_fees_by_charged_taxes( $item ) {
		if ( ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
			return;
		}

		$order = $this->get_order_calculating_taxes( (int) $item->get_order_id() );
		if ( null === $order ) {
			return;
		}

		$fees = $order->get_fees();
		// Only an item of this calculation: one taxed on its own later has another order object.
		if ( ! in_array( $item, $item instanceof WC_Order_Item_Fee ? $fees : $order->get_shipping_methods(), true ) ) {
			return;
		}

		$order_id = (int) $order->get_id();
		$written  = $this->order_fees_split[ $order_id ] ?? array();
		$split    = $this->split_negative_fees_taxes( $order );
		foreach ( $fees as $fee ) {
			$key = spl_object_id( $fee );
			if ( ! array_key_exists( $key, $split ) ) {
				continue;
			}

			// Changed since the last split in this calculation: the change stands.
			if ( $fee !== $item && ! self::keeps_last_split( $written, $key, $fee->get_taxes( 'edit' ) ) ) {
				$written[ $key ] = false;
				continue;
			}

			$taxes = $split[ $key ];
			$fee->set_taxes( $taxes ? array( 'total' => $taxes ) : false );
			$written[ $key ] = $fee->get_taxes( 'edit' );
		}
		$this->order_fees_split[ $order_id ] = $written;
	}

	/**
	 * Whether a discount fee taxed earlier in this calculation still has the taxes the
	 * split last gave it, so it can be split again.
	 *
	 * Anything may have changed them after the split: then the change stands. A fee left
	 * alone once (false) stays alone for the rest of the calculation, even when its taxes
	 * later match again. A fee the split has not given taxes yet in this calculation can
	 * be split. Only checks: the caller marks a changed fee false.
	 *
	 * Any difference is a change, also one that only rounds the taxes: such a fee keeps
	 * the split it was rounded from, even one made before the shipping or a later fee was
	 * taxed. That is intended: a later callback has the final say.
	 *
	 * @param array      $written The taxes the split last gave each fee, false for a fee
	 *                            left alone, by key.
	 * @param int|string $key     The fee's key.
	 * @param mixed      $taxes   The fee's taxes now, in the form they were written.
	 * @return bool
	 */
	private static function keeps_last_split( array $written, $key, $taxes ) {
		if ( ! array_key_exists( $key, $written ) ) {
			return true;
		}

		return false !== $written[ $key ] && $written[ $key ] === $taxes;
	}

	/**
	 * The order WooCommerce is calculating the taxes of, when its negative fees are split here.
	 *
	 * The caller checks the item is one of that order's own: several new orders share id 0.
	 *
	 * @param int $order_id Order id, 0 for an order not saved yet.
	 * @return WC_Order|null
	 */
	private function get_order_calculating_taxes( $order_id ) {
		if ( ! isset( $this->orders_calculating_taxes[ $order_id ] ) || ( $order_id && isset( $this->pre_recalculation_tax_snapshots[ $order_id ] ) ) ) {
			return null;
		}

		return $this->orders_calculating_taxes[ $order_id ];
	}

	/**
	 * Remember the cart whose fees WooCommerce is about to total.
	 *
	 * @internal Hooked to woocommerce_cart_calculate_fees, first. WC_Cart_Totals fires it
	 *           after taxing the cart's items and shipping, right before it taxes the fees.
	 *
	 * @param WC_Cart $cart The cart.
	 */
	public function remember_cart_calculating_fees( $cart ) {
		$this->cart_calculating_fees = $cart instanceof WC_Cart ? $cart : null;
		$this->cart_fees_taxed       = array();
		$this->cart_fees_split       = array();
	}

	/**
	 * A cart's discount fee takes off only the tax the cart's items are charged.
	 *
	 * WooCommerce splits a negative fee across tax classes and takes each class's share
	 * off at every rate the table has for the class, and puts shipping in the class the
	 * woocommerce_shipping_tax_class option names (WC_Cart_Totals::get_fees_from_cart()).
	 * So it takes tax off untaxed shipping's share, and at rates nothing in the cart paid.
	 * Here the fee is split as an order's is (see split_discounts_by_charged_taxes()): fee
	 * tax per rate = fee x (the items' tax at that rate) / (the items' cost), counting
	 * lines, shipping and fees that add to the cart. The classic checkout copies these
	 * taxes to the order; the block checkout and Recalculate split the order's fee the
	 * same way.
	 *
	 * Uses only the taxes WooCommerce gave the lines, shipping and fees in this total, never
	 * the rate table, so no TaxJar request is made. WooCommerce taxes the fees one by one,
	 * the ones that add first (WC_Cart_Fees::get_fees(); the woocommerce_sort_fees_callback
	 * filter can change that). A fee taxed after a discount is not taxed yet when the
	 * discount is: each time a fee is taxed, the discounts before it are split again, so
	 * the last split counts every fee, as the order's split does. A discount fee that is
	 * not taxable is split too, as WooCommerce splits it whatever its tax status
	 * (WOOTAX-444). A VAT-exempt customer keeps WooCommerce's result.
	 *
	 * The fee being taxed is always split. A discount before it is split again only while
	 * it still has the taxes this split last gave it in this total. Any change to them
	 * after that split stands, and the discount is not split again for the rest of the
	 * total: a callback after this one on the same filter, one before this one when the
	 * next fee is taxed, or any other code (see keeps_last_split()). So this plugin's own
	 * callbacks must not change a discount fee's taxes between these filters. The next
	 * cart total splits every fee afresh.
	 *
	 * Any change counts, rounding too: a later callback that only rounds a discount's
	 * taxes keeps the split made when that discount was taxed, before the fees taxed after
	 * it, and the filter leaves it alone when they are. That is intended: a later callback
	 * has the final say. The order can then differ from the cart by a few cents: the block
	 * checkout and Recalculate split the order's discount fees when the fees after them
	 * already have their taxes, so a callback that rounds on the order's fee hook too keeps
	 * a later split there than in the cart. The classic checkout copies the cart's taxes.
	 *
	 * @internal Hooked to woocommerce_cart_totals_get_fees_from_cart_taxes.
	 *
	 * @param mixed  $taxes The fee's taxes by rate id, in cents (WooCommerce's split, for a discount).
	 * @param object $fee   The fee as WC_Cart_Totals holds it: total and taxes in cents, object.
	 * @return mixed
	 */
	public function split_cart_negative_fee_by_charged_taxes( $taxes, $fee = null ) {
		$cart = $this->cart_calculating_fees;
		if ( ! is_array( $taxes ) || ! is_object( $fee ) || ! isset( $fee->total, $fee->object ) || ! is_object( $fee->object ) || ! $cart instanceof WC_Cart || ! wc_tax_enabled() ) {
			return $taxes;
		}

		$customer = $cart->get_customer();
		if ( ! in_array( $fee->object, $cart->get_fees(), true ) || ( $customer && $customer->get_is_vat_exempt() ) ) {
			return $taxes;
		}

		// The fees WooCommerce has taxed in this total, in order, this one last.
		$this->cart_fees_taxed[ spl_object_id( $fee ) ] = $fee;

		$lines = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			$lines[] = array( (float) ( $cart_item['line_total'] ?? 0 ), (array) ( $cart_item['line_tax_data']['total'] ?? array() ) );
		}
		foreach ( (array) $cart->get_shipping_methods() as $rate ) {
			if ( $rate instanceof WC_Shipping_Rate ) {
				$lines[] = array( (float) $rate->get_cost(), (array) $rate->get_taxes() );
			}
		}

		$discounts = array();
		foreach ( $this->cart_fees_taxed as $key => $row ) {
			$row_total = wc_remove_number_precision( (float) $row->total );
			if ( $row_total < 0 ) {
				$discounts[ $key ] = $row_total;
				continue;
			}

			$row_taxes = $row === $fee ? $taxes : ( is_array( $row->taxes ?? null ) ? $row->taxes : array() );
			$lines[]   = array( $row_total, wc_remove_number_precision_deep( $row_taxes ) );
		}

		if ( ! $discounts ) {
			return $taxes;
		}

		$round_at_subtotal = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		foreach ( $this->split_discounts_by_charged_taxes( $lines, $discounts ) as $key => $split ) {
			$split = array_map( 'wc_add_number_precision', $split );
			$row   = $this->cart_fees_taxed[ $key ];
			if ( $row === $fee ) {
				$taxes                         = $split;
				$this->cart_fees_split[ $key ] = $split;
				continue;
			}

			// Changed since the last split in this total: the change stands.
			if ( ! self::keeps_last_split( $this->cart_fees_split, $key, $row->taxes ?? null ) ) {
				$this->cart_fees_split[ $key ] = false;
				continue;
			}

			// A discount taxed before this fee: WooCommerce keeps the object and sums its taxes
			// once every fee is taxed, as it set them (WC_Cart_Totals::get_fees_from_cart()).
			$row->taxes            = $split;
			$row->total_tax        = array_sum(
				array_map(
					static function ( $tax ) use ( $round_at_subtotal ) {
						return $round_at_subtotal ? $tax : wc_round_tax_total( $tax, 0 );
					},
					$split
				)
			);
			$row->object->tax_data = wc_remove_number_precision_deep( $split );
			$row->object->tax      = wc_remove_number_precision_deep( $row->total_tax );

			$this->cart_fees_split[ $key ] = $split;
		}//end foreach

		return $taxes;
	}

	/**
	 * The rate ids a saved order item was charged at.
	 *
	 * A line charged $0 under a rate while it had an amount (TaxJar's answer for an
	 * exempt product) still carries that rate id, with no tax: it is left out. A line
	 * with no amount (discounted to $0, or $0 shipping) was charged $0 at every rate,
	 * which says nothing about them: all its rate ids are kept.
	 *
	 * @param WC_Order_Item $item       A saved line item, fee or shipping item.
	 * @param array         $item_taxes The taxes the order recorded for it ('total' and 'subtotal' by rate id).
	 * @return array Rate ids.
	 */
	private function get_rate_ids_order_item_paid_under( $item, array $item_taxes ) {
		if ( empty( $item_taxes['total'] ) ) {
			return array();
		}

		$saved_base = $this->get_order_item_saved_base( $item );
		$had_amount = 0.0 !== (float) $saved_base['total'] || 0.0 !== (float) $saved_base['subtotal'];

		return array_keys(
			array_filter(
				$item_taxes['total'],
				static function ( $tax, $rate_id ) use ( $item_taxes, $had_amount ) {
					return ! $had_amount || 0.0 !== (float) $tax || 0.0 !== (float) ( $item_taxes['subtotal'][ $rate_id ] ?? 0 );
				},
				ARRAY_FILTER_USE_BOTH
			)
		);
	}

	/**
	 * An item's taxes without the rates the order screen's Save added to it.
	 *
	 * Its form has a field for every rate on the order, empty for a rate the item was never
	 * charged at, such as another tax class's. A rate that charged it nothing says 0. A field
	 * the merchant emptied looks the same (see get_order_rate_ids_by_class()).
	 *
	 * @param array $taxes The item's taxes ('total' and 'subtotal' by rate id).
	 * @return array
	 */
	private function drop_rates_added_by_save( array $taxes ) {
		foreach ( $taxes as $type => $amounts ) {
			$taxes[ $type ] = array_filter( (array) $amounts, 'is_numeric' );
		}

		return $taxes;
	}

	/**
	 * What a saved order item was taxed on, before this request changed it.
	 *
	 * @param WC_Order_Item $item A saved line item, fee or shipping item.
	 * @return array What get_order_item_tax_base() gives for the item as it was saved.
	 */
	private function get_order_item_saved_base( $item ) {
		// get_data() still holds the saved values until a save applies the changes.
		return $this->order_item_base_before_save[ (int) $item->get_id() ] ?? self::get_order_item_tax_base( $item->get_data() );
	}

	/**
	 * Keep the details an order's tax line was saved with once its rate row is gone.
	 *
	 * WooCommerce's update_taxes() reads a tax line's code, name, percent and compound
	 * flag back from the rate table whenever the order's items are saved. A lookup that
	 * returns fewer rates for a town removes rows that placed orders were taxed at, and
	 * for those the table gives "Tax" at 0%, with the amount kept. A later edit that
	 * re-applies the rates recorded on the order would then charge 0%. Details other
	 * than the table's are left alone.
	 *
	 * @internal Hooked to woocommerce_before_order_item_object_save.
	 *
	 * @param mixed $item Order item about to be saved.
	 */
	public function keep_details_of_removed_tax_rate( $item ) {
		if ( ! $item instanceof WC_Order_Item_Tax || ! $item->get_id() ) {
			return;
		}

		// get_data() still holds the saved values until the save applies the changes.
		$saved   = $item->get_data();
		$details = array( 'rate_code', 'label', 'rate_percent', 'compound' );

		if ( ! array_intersect_key( $item->get_changes(), array_flip( $details ) ) || (int) $saved['rate_id'] !== (int) $item->get_rate_id() ) {
			return;
		}

		$rate_id = $item->get_rate_id();
		if ( WC_Tax::_get_tax_rate( $rate_id ) ) {
			return;
		}

		// Only undo what the rate table gives for a missing row. Anything else was set on
		// purpose, such as the plugin putting back the rates recorded on the order.
		if ( $item->get_rate_code() !== WC_Tax::get_rate_code( $rate_id )
			|| $item->get_label() !== WC_Tax::get_rate_label( $rate_id )
			|| (float) $item->get_rate_percent() !== WC_Tax::get_rate_percent_value( $rate_id )
			|| (bool) $item->get_compound() !== WC_Tax::is_compound( $rate_id )
		) {
			return;
		}

		$item->set_rate_code( $saved['rate_code'] );
		$item->set_label( $saved['label'] );
		$item->set_rate_percent( $saved['rate_percent'] );
		$item->set_compound( $saved['compound'] );
	}

	/**
	 * Which of a saved order item's tax inputs differ from what it was taxed on.
	 *
	 * Amounts are compared as numbers: a caller that re-sends "10.00" for a stored "10"
	 * has not changed anything. A shipping line never shows a tax class or status
	 * change: both come from the store's shipping settings, not from the item.
	 *
	 * @param WC_Order_Item $item A saved line item, fee or shipping item.
	 * @return array The props that moved (see ORDER_ITEM_TAX_BASE_PROPS), with the value each was taxed with.
	 */
	private function order_item_tax_base_moved( $item ) {
		if ( ! isset( $this->order_item_base_before_save[ (int) $item->get_id() ] ) ) {
			if ( ! array_intersect_key( $item->get_changes(), array_flip( self::ORDER_ITEM_TAX_BASE_PROPS ) ) ) {
				return array();
			}
		}

		return self::diff_order_item_tax_base( $this->get_order_item_saved_base( $item ), self::get_order_item_current_base( $item ) );
	}

	/**
	 * What an order item's tax is calculated from now, its unsaved changes included.
	 *
	 * @param WC_Order_Item $item A line item, fee or shipping item.
	 * @return array What get_order_item_tax_base() gives.
	 */
	private static function get_order_item_current_base( $item ) {
		return self::get_order_item_tax_base(
			array_merge(
				$item->get_data(),
				$item->get_changes(),
				array(
					'total'    => $item->get_total(),
					'subtotal' => is_callable( array( $item, 'get_subtotal' ) ) ? $item->get_subtotal() : null,
				)
			)
		);
	}

	/**
	 * Which tax inputs differ between what an order item was taxed on and what it holds
	 * now. Amounts are compared as numbers.
	 *
	 * @param array $before What get_order_item_tax_base() gave for the item it was taxed as.
	 * @param array $after  What get_order_item_tax_base() gives for the item now.
	 * @return array The props that moved (see ORDER_ITEM_TAX_BASE_PROPS), with the value each was taxed with.
	 */
	private static function diff_order_item_tax_base( array $before, array $after ) {
		$moved = array();

		foreach ( array( 'total', 'subtotal' ) as $key ) {
			if ( abs( (float) $before[ $key ] - (float) $after[ $key ] ) > 0.000001 ) {
				$moved[ $key ] = $before[ $key ];
			}
		}

		if ( $before['tax_status'] !== $after['tax_status'] ) {
			$moved['tax_status'] = $before['tax_status'];
		}

		if ( $before['tax_class'] !== $after['tax_class'] ) {
			$moved['tax_class'] = $before['tax_class'];
		}

		return $moved;
	}

	/**
	 * Whether a line item's tax class is the one set_product() gives it.
	 *
	 * That's its product's class, or the parent's when a request sends only the parent's
	 * product_id for a variation line: WooCommerce sets the parent's class, then puts the
	 * variation back. Any other class was set on purpose, not reset.
	 *
	 * @param WC_Order_Item_Product $item A line item.
	 * @return bool
	 */
	private function order_item_has_tax_class_set_product_gives( WC_Order_Item_Product $item ) {
		$product = $item->get_product();
		if ( ! $product instanceof WC_Product ) {
			return false;
		}

		if ( $product->get_tax_class() === $item->get_tax_class() ) {
			return true;
		}

		if ( ! $item->get_variation_id() ) {
			return false;
		}

		$parent = wc_get_product( $item->get_product_id() );

		return $parent instanceof WC_Product && $parent->get_tax_class() === $item->get_tax_class();
	}

	/**
	 * Whether a line item was switched to another product or variation since it was saved.
	 *
	 * @param WC_Order_Item $item A saved line item, fee or shipping item.
	 * @return bool False for a fee or shipping item.
	 */
	private function order_item_product_switched( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return false;
		}

		$before = $this->get_order_item_saved_base( $item );

		return (int) $before['product_id'] !== (int) $item->get_product_id() || (int) $before['variation_id'] !== (int) $item->get_variation_id();
	}

	/**
	 * The props an order item's tax is calculated from, the product it was for, and the
	 * quantity and name an order note shows.
	 *
	 * @param array $data Item data (WC_Order_Item::get_data() shape).
	 * @return array{total: float|null, subtotal: float|null, tax_class: string|null, tax_status: string|null, product_id: int|null, variation_id: int|null, quantity: float|null, name: string|null}
	 */
	private static function get_order_item_tax_base( $data ) {
		return array(
			'total'        => isset( $data['total'] ) ? (float) $data['total'] : null,
			'subtotal'     => isset( $data['subtotal'] ) ? (float) $data['subtotal'] : null,
			'tax_class'    => isset( $data['tax_class'] ) ? (string) $data['tax_class'] : null,
			'tax_status'   => isset( $data['tax_status'] ) ? (string) $data['tax_status'] : null,
			'product_id'   => isset( $data['product_id'] ) ? (int) $data['product_id'] : null,
			'variation_id' => isset( $data['variation_id'] ) ? (int) $data['variation_id'] : null,
			'quantity'     => isset( $data['quantity'] ) ? (float) $data['quantity'] : null,
			'name'         => isset( $data['name'] ) ? (string) $data['name'] : null,
		);
	}

	/**
	 * Whether every tax line in a snapshot records the rate it was charged at.
	 *
	 * Orders from before WC 3.7 have no rate_percent, and WC reads the missing value
	 * back as 0. A 0% line that carries tax therefore means "rate unknown", and
	 * re-applying 0% to it would wipe real tax.
	 *
	 * @param array $snapshot Snapshot returned by snapshot_order_taxes().
	 * @return bool
	 */
	private function snapshot_records_tax_rates( $snapshot ) {
		foreach ( $snapshot['tax_lines'] as $tax_line ) {
			if ( 0.0 === (float) $tax_line['rate_percent'] && ( 0.0 !== (float) $tax_line['tax_total'] || 0.0 !== (float) $tax_line['shipping_tax_total'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Re-apply an order's recorded rates to the items whose amounts changed.
	 *
	 * Items that did not change keep the tax they had. A changed item is taxed at the
	 * rates it was charged at (a rate it paid nothing under stays at $0); a new item or
	 * fee, or one whose tax class or status changed, at the rates of an existing item in
	 * the same tax class; a new shipping line at the rates of the existing shipping.
	 * A negative fee, taxable or not, takes off only the tax the other items get (see
	 * split_discounts_by_charged_taxes()), also when the edit left it as it was: its share
	 * of each item follows what the items cost and are charged now, as on Recalculate.
	 * If the edit removed the last item of that class (or all the shipping), the rates
	 * the removed items were taxed at are used. With no such rate on the order, such an
	 * item is left untaxed and the note says so, unless it is shipping on an order
	 * whose shipping was not taxed either, or a product whose class TaxJar taxes at 0%
	 * (see class_was_answered_with_no_tax()).
	 * A new item that arrives with its tax already set keeps it.
	 * Percentages, labels and codes come from the order's tax lines, never from the
	 * rate table, which may have changed since the order was placed. One exception: on
	 * Recalculate and the edits of ORDER_SCREEN_EDIT_ACTIONS, an item the order has no
	 * rate for keeps the tax WooCommerce just gave it from the store's saved rates, unless
	 * the address changed.
	 *
	 * Writes no note: the caller writes one note for the whole recalculation.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $snapshot Snapshot taken before the recalculation.
	 * @return array {
	 *   @type float    $old_tax Tax before the order changed.
	 *   @type float    $new_tax Tax after.
	 *   @type bool     $moved   Whether the tax changed.
	 *   @type string[] $untaxed Names of items left untaxed for want of a rate: new ones, and ones moved to another class or made taxable. Not a
	 *                           product whose class TaxJar taxes at 0%.
	 *   @type string[] $saved   Names of items that keep the tax of the store's saved rates.
	 * }
	 */
	private function reapply_order_tax_rates( $order, $snapshot ) {
		$plan = $this->plan_reapplied_order_taxes( $order, $snapshot );

		foreach ( $plan['items'] as $planned ) {
			$planned['item']->set_taxes( $planned['taxes'] );
			// Taxed again, in its own class. An item left as it was keeps its tax.
			if ( $planned['run_hook'] ) {
				$this->run_order_item_tax_hook( $planned['item'] );
				$this->forget_order_item_taxed_tax_class( $planned['item'] );
			}
		}

		$this->rebuild_order_tax_totals( $order, self::get_recorded_tax_rates( $snapshot ) );

		$old_tax = (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'];
		$new_tax = (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();

		return array(
			'old_tax' => $old_tax,
			'new_tax' => $new_tax,
			// As shown in a note.
			'moved'   => wc_format_decimal( $old_tax, wc_get_price_decimals() ) !== wc_format_decimal( $new_tax, wc_get_price_decimals() ),
			'untaxed' => $plan['untaxed'],
			'saved'   => $plan['saved'],
		);
	}

	/**
	 * The rate ids each tax class has on an order, for a line that has none of its own.
	 *
	 * They are the rates the order's saved lines and fees were taxed at, by the class
	 * they were taxed in, and those of items the edit removed when it removed the last
	 * one of a class. A negative fee is left out: it carries the rates of every class on
	 * the order. So is one that was negative before this edit: its recorded taxes are
	 * still split.
	 *
	 * The order screen's Save leaves a rate empty on an item when the item never had it, or
	 * when the merchant emptied its field. So a class takes its empty rates only when it has
	 * no other, and not those an item of another class was taxed at.
	 *
	 * @param WC_Order $order    The order.
	 * @param array    $snapshot Snapshot with item_taxes, as saved, and base_changes.
	 * @return array Rate ids, keyed by tax class.
	 */
	private function get_order_rate_ids_by_class( $order, array $snapshot ) {
		$taxes_by_class = array();
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item_id => $item ) {
			if ( ! in_array( (int) $item_id, $snapshot['base_changes']['known_ids'], true ) || empty( $snapshot['item_taxes'][ $item_id ]['total'] ) || $this->is_negative_fee( $item ) || $this->fee_was_negative( $item ) ) {
				continue;
			}

			// An item moved to another class was taxed in, and leaves its rates to, the old
			// one, also when it was moved in an earlier request and not taxed again.
			$tax_class                      = $snapshot['base_changes']['reclassed'][ (int) $item_id ] ?? $snapshot['base_changes']['taxed_in'][ (int) $item_id ] ?? $item->get_tax_class();
			$taxes_by_class[ $tax_class ][] = $snapshot['item_taxes'][ $item_id ];
		}

		$removed  = $snapshot['base_changes']['removed_rate_ids']['classes'];
		$rate_ids = $this->list_rate_ids_by_class( $taxes_by_class, 'is_numeric' ) + $this->list_rate_ids_by_class( $removed, 'is_numeric' );
		$charged  = array_merge( array(), ...array_values( $this->list_rate_ids_by_class( $taxes_by_class, 'floatval' ) ), ...array_values( $this->list_rate_ids_by_class( $removed, 'floatval' ) ) );
		$all      = $this->list_rate_ids_by_class( $taxes_by_class, '__return_true' ) + $this->list_rate_ids_by_class( $removed, '__return_true' );
		foreach ( array_diff_key( $all, $rate_ids ) as $tax_class => $empty_rate_ids ) {
			$rate_ids[ $tax_class ] = array_diff( $empty_rate_ids, $charged );
		}

		return array_filter( $rate_ids );
	}

	/**
	 * The rate ids items carry with an amount that passes a check, by tax class.
	 *
	 * @param array    $taxes_by_class Lists of item taxes ('total' and 'subtotal' by rate id), keyed by tax class.
	 * @param callable $check          Whether an amount counts.
	 * @return array Rate ids, keyed by tax class, without the classes that have none.
	 */
	private function list_rate_ids_by_class( array $taxes_by_class, $check ) {
		$rates = array();
		foreach ( $taxes_by_class as $tax_class => $items ) {
			foreach ( array_merge( ...array_map( 'array_values', $items ) ) as $amounts ) {
				$rates[ $tax_class ] = ( $rates[ $tax_class ] ?? array() ) + array_filter( (array) $amounts, $check );
			}
		}

		return array_filter( array_map( 'array_keys', $rates ) );
	}

	/**
	 * The rate ids shipping is taxed at on an order, for shipping that has none of its own.
	 *
	 * They are the rates the order's saved shipping was taxed at. When the edit removed all
	 * the shipping, they are the rates the removed shipping was taxed at.
	 *
	 * @param WC_Order $order    The order.
	 * @param array    $snapshot Snapshot with item_taxes and base_changes.
	 * @return array {
	 *   @type array $rate_ids Rate ids.
	 *   @type bool  $untaxed  Whether saved or removed shipping with an amount carried no tax,
	 *                         which shows the order's shipping is not taxed.
	 * }
	 */
	private function get_order_shipping_rate_ids( $order, array $snapshot ) {
		$rate_ids = array();
		$untaxed  = $snapshot['base_changes']['removed_rate_ids']['untaxed_shipping'];
		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			if ( ! in_array( (int) $item_id, $snapshot['base_changes']['known_ids'], true ) ) {
				continue;
			}

			if ( empty( $snapshot['item_taxes'][ 'shipping_' . $item_id ]['total'] ) ) {
				// Shipping the order did not tax: a new shipping line at no tax is expected.
				// Not when it was $0: free shipping carries no tax on any order.
				$untaxed = $untaxed || ( $this->shipping_line_could_carry_tax( $item ) && 0.0 !== (float) $this->get_order_item_saved_base( $item )['total'] );
				continue;
			}

			$rate_ids = array_unique( array_merge( $rate_ids, array_keys( $snapshot['item_taxes'][ 'shipping_' . $item_id ]['total'] ) ) );
		}

		return array(
			'rate_ids' => $rate_ids ? $rate_ids : $snapshot['base_changes']['removed_rate_ids']['shipping'],
			'untaxed'  => $untaxed,
		);
	}

	/**
	 * Find the lines that get an amount again and have no rates of their own, which
	 * TaxJar is asked about.
	 *
	 * A line that was $0 after its discounts was charged no tax at any rate, so it has no
	 * rates of its own. Given an amount, TaxJar is asked about the order, as for an order
	 * with no tax yet. The rates of the other lines in its tax class are not its rates:
	 * TaxJar can tax two lines of one class differently, by their amounts (New York taxes
	 * clothing under $110 at the local rates only). If TaxJar does not answer, the line
	 * takes those rates (see plan_reapplied_order_taxes()). A line that is still $0 is
	 * not asked about.
	 *
	 * Shipping that was $0 takes the rates of the order's other shipping, and TaxJar is
	 * asked when there are none and no other shipping shows that the order's shipping is
	 * not taxed.
	 *
	 * Not on a locked order: it keeps the tax it was charged.
	 *
	 * @param WC_Order $order    The order about to be recalculated.
	 * @param array    $snapshot Snapshot with tax_lines, item_taxes, locked and base_changes.
	 * @return string[] The lines' and shipping's names, keyed by item id.
	 */
	private function find_unrated_lines( $order, array $snapshot ) {
		if ( empty( $snapshot['tax_lines'] ) || ! empty( $snapshot['locked'] ) ) {
			return array();
		}

		$order_rate_ids = array_map( 'intval', wp_list_pluck( $snapshot['tax_lines'], 'rate_id' ) );
		$names          = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( 'taxable' !== $item->get_tax_status() || 0 >= (float) $item->get_total() || ! empty( $snapshot['item_taxes'][ $item_id ]['total'] ) ) {
				continue;
			}

			// A saved line, in the class it was taxed in, that was $0.
			if ( ! in_array( (int) $item_id, $snapshot['base_changes']['known_ids'], true ) || isset( $snapshot['base_changes']['reclassed'][ (int) $item_id ] ) || 0.0 !== (float) $this->get_order_item_saved_base( $item )['total'] ) {
				continue;
			}

			$names[ (int) $item_id ] = $item->get_name();
		}

		// The same for shipping, when the order has no shipping rates to take.
		$shipping = null;
		foreach ( $order->get_shipping_methods() as $item_id => $item ) {
			if ( 'taxable' !== $item->get_tax_status() || 0 >= (float) $item->get_total() || ! empty( $snapshot['item_taxes'][ 'shipping_' . $item_id ]['total'] ) ) {
				continue;
			}

			if ( ! in_array( (int) $item_id, $snapshot['base_changes']['known_ids'], true ) || 0.0 !== (float) $this->get_order_item_saved_base( $item )['total'] ) {
				continue;
			}

			$shipping = $shipping ?? $this->get_order_shipping_rate_ids( $order, $snapshot );
			if ( $shipping['untaxed'] || array_intersect( array_map( 'intval', $shipping['rate_ids'] ), $order_rate_ids ) ) {
				continue;
			}

			$names[ (int) $item_id ] = $item->get_name();
		}

		return $names;
	}

	/**
	 * Work out the tax each item gets when an order's recorded rates are re-applied.
	 *
	 * See reapply_order_tax_rates() for the rules. Changes nothing: the order and its
	 * items are left as they are, so the result can also show what the tax would be
	 * without applying it.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $snapshot Snapshot taken before the recalculation.
	 * @return array {
	 *   @type array    $items   One entry per item: 'item', the 'taxes' to set (an array, or false for
	 *                           none), and 'run_hook', whether its after-calculate-taxes hook runs again.
	 *   @type string[] $untaxed Names of items left untaxed for want of a rate, by spl_object_id(). Not a
	 *                           product whose class TaxJar taxes at 0% (see class_was_answered_with_no_tax()).
	 *   @type string[] $saved   Names of items that keep the tax of the store's saved rates.
	 * }
	 */
	private function plan_reapplied_order_taxes( $order, $snapshot ) {
		$rates = array();
		foreach ( $snapshot['tax_lines'] as $tax_line ) {
			$rates[ (int) $tax_line['rate_id'] ] = array(
				'rate'     => (float) $tax_line['rate_percent'],
				'label'    => $tax_line['label'],
				'shipping' => 'yes',
				'compound' => $tax_line['compound'] ? 'yes' : 'no',
			);
		}

		// Free shipping that Save gave every rate has none of its own.
		$saved_free_shipping = false;
		foreach ( $order->get_shipping_methods() + $snapshot['base_changes']['removed_items'] as $item_id => $item ) {
			$is_removed          = $item instanceof WC_Order_Item_Shipping && isset( $snapshot['base_changes']['removed_items'][ $item_id ] );
			$taxes               = $snapshot['item_taxes'][ 'shipping_' . $item_id ] ?? ( $is_removed ? $item->get_taxes() : array() );
			$saved_free_shipping = $saved_free_shipping || ( ! empty( $taxes['total'] ) && 0.0 === (float) $this->get_order_item_saved_base( $item )['total'] );
		}

		$known_ids   = $snapshot['base_changes']['known_ids'];
		$changed_ids = $snapshot['base_changes']['changed_ids'];
		$reclassed   = $snapshot['base_changes']['reclassed'];

		// Rates already on the order, per tax class and for shipping, for new items.
		$rate_ids_by_class      = $this->get_order_rate_ids_by_class( $order, $snapshot );
		$snapshot['item_taxes'] = array_map( array( $this, 'drop_rates_added_by_save' ), $snapshot['item_taxes'] );

		$shipping          = $this->get_order_shipping_rate_ids( $order, $snapshot );
		$shipping_rate_ids = $shipping['rate_ids'];
		$untaxed_shipping  = $shipping['untaxed'];
		if ( $saved_free_shipping && ! $shipping_rate_ids && ! $untaxed_shipping ) {
			// One class's rates: the shipping tax class's, else Standard, else the first.
			$shipping_rate_ids = $rate_ids_by_class[ get_option( 'woocommerce_shipping_tax_class' ) ] ?? $rate_ids_by_class[''] ?? (array) reset( $rate_ids_by_class );
		}

		// Only Recalculate and an order screen edit set 'only_if_kept'. A new address's saved
		// rates are not mixed with the tax kept from the old one.
		$keeps_saved_rates = isset( $snapshot['only_if_kept'] ) && null === $snapshot['address_before'];

		$untaxed       = array();
		$saved         = array();
		$planned       = array();
		$negative_fees = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			$is_shipping = 'shipping' === $item->get_type();
			$key         = $is_shipping ? 'shipping_' . $item_id : $item_id;
			$is_known    = in_array( (int) $item_id, $known_ids, true );
			// Whether the rates it was charged at still apply: not after its class or status changed.
			$is_rated = $is_known && ! isset( $reclassed[ (int) $item_id ] );

			// A line that was $0 after its discounts was charged no tax at any rate, which
			// says nothing about its rates. Given an amount, it is taxed as a new line is.
			// So are a fee and shipping that were $0.
			if ( $is_rated && empty( $snapshot['item_taxes'][ $key ]['total'] ) ) {
				$is_rated = 0.0 !== (float) $this->get_order_item_saved_base( $item )['total'] || 0.0 === (float) $item->get_total();
			}

			// Taxable or not: WooCommerce takes tax off a negative fee whatever its tax status.
			$is_discount_fee = $this->is_negative_fee( $item );

			// See plan_answered_order_taxes().
			if ( isset( $snapshot['answered_taxes'][ spl_object_id( $item ) ] ) ) {
				$planned[] = array(
					'item'     => $item,
					'taxes'    => $snapshot['answered_taxes'][ spl_object_id( $item ) ],
					'run_hook' => false,
				);
				continue;
			}

			// An item the edit left as it was keeps its tax. Not a discount fee: its tax
			// follows the other items', split below.
			if ( $is_known && ! in_array( (int) $item_id, $changed_ids, true ) && ! $is_discount_fee ) {
				if ( isset( $snapshot['item_taxes'][ $key ] ) ) {
					$planned[] = array(
						'item'     => $item,
						'taxes'    => $snapshot['item_taxes'][ $key ],
						'run_hook' => false,
					);
				}
				continue;
			}

			if ( ! $is_known && isset( $snapshot['base_changes']['new_item_taxes'][ spl_object_id( $item ) ] ) ) {
				$planned[] = array(
					'item'     => $item,
					'taxes'    => $snapshot['base_changes']['new_item_taxes'][ spl_object_id( $item ) ],
					'run_hook' => false,
				);
				continue;
			}

			// A negative fee takes off the tax the other items get, whether it is new,
			// changed, moved to another class, made taxable or not taxable, or left as it
			// was while the items it is shared over changed: split once they are planned.
			if ( $is_discount_fee ) {
				$negative_fees[ count( $planned ) ] = $item;
				$planned[]                          = array(
					'item'     => $item,
					'taxes'    => false,
					'run_hook' => true,
				);
				continue;
			}

			// A fee that was negative carries the rates of every class: once it adds to
			// the order, it is taxed in its own class, as a new fee is.
			if ( $is_rated && $this->fee_was_negative( $item ) ) {
				$is_rated = false;
			}

			$zero_rates = array();
			if ( 'taxable' !== $item->get_tax_status() ) {
				$item_rate_ids = array();
			} elseif ( $is_rated ) {
				// Only the rates it was charged at. A line charged $0 under a rate while it
				// had an amount (TaxJar's answer for an exempt product) still carries that
				// rate id, with no tax. A line with no amount (discounted to $0, or $0
				// shipping) was charged $0 at every rate, which says nothing about them.
				$item_taxes    = $snapshot['item_taxes'][ $key ] ?? array();
				$item_rate_ids = $this->get_rate_ids_order_item_paid_under( $item, $item_taxes );

				// The rates left out stay on it at $0. If every item paid $0, the order
				// would otherwise lose its tax lines, and its next edit would look the tax
				// up again as for a new order.
				if ( ! empty( $item_taxes['total'] ) ) {
					$zero_rates = array_intersect_key(
						array_fill_keys( array_diff( array_map( 'intval', array_keys( $item_taxes['total'] ) ), array_map( 'intval', $item_rate_ids ) ), 0.0 ),
						$rates
					);
				}
			} elseif ( $is_shipping ) {
				$item_rate_ids = $shipping_rate_ids;
			} else {
				$item_rate_ids = $rate_ids_by_class[ $item->get_tax_class() ] ?? array();
			}//end if

			$item_rates = array_intersect_key( $rates, array_flip( array_map( 'intval', $item_rate_ids ) ) );

			if ( empty( $item_rates ) && empty( $zero_rates ) ) {
				if ( ! $is_rated && 'taxable' === $item->get_tax_status() && ! ( $is_shipping && $untaxed_shipping ) ) {
					// WooCommerce has just taxed it from the saved rates of its class.
					if ( $keeps_saved_rates && ! empty( $item->get_taxes()['total'] ) ) {
						$saved[]   = $item->get_name();
						$planned[] = array(
							'item'     => $item,
							'taxes'    => $item->get_taxes(),
							'run_hook' => false,
						);
						continue;
					}
					if ( ! $this->class_was_answered_with_no_tax( $order, $snapshot, $item ) ) {
						$untaxed[ spl_object_id( $item ) ] = $item->get_name();
					}
				}
				$planned[] = array(
					'item'     => $item,
					'taxes'    => false,
					'run_hook' => true,
				);
				continue;
			}//end if

			$taxes = array( 'total' => ( $item_rates ? WC_Tax::calc_tax( $item->get_total(), $item_rates, false ) : array() ) + $zero_rates );
			if ( is_callable( array( $item, 'get_subtotal' ) ) ) {
				$taxes['subtotal'] = ( $item_rates ? WC_Tax::calc_tax( $item->get_subtotal(), $item_rates, false ) : array() ) + $zero_rates;
			}
			$planned[] = array(
				'item'     => $item,
				'taxes'    => $taxes,
				'run_hook' => true,
			);
		}//end foreach

		if ( $negative_fees ) {
			$taxes_by_item = array();
			foreach ( $planned as $entry ) {
				$taxes_by_item[ spl_object_id( $entry['item'] ) ] = is_array( $entry['taxes'] ) ? ( $entry['taxes']['total'] ?? array() ) : array();
			}
			$split = $this->split_negative_fees_taxes( $order, $taxes_by_item );
			foreach ( $negative_fees as $index => $fee ) {
				$fee_taxes                  = $split[ spl_object_id( $fee ) ] ?? array();
				$planned[ $index ]['taxes'] = $fee_taxes ? array( 'total' => $fee_taxes ) : false;
			}
		}

		return array(
			'items'   => $planned,
			'untaxed' => $untaxed,
			'saved'   => $saved,
		);
	}

	/**
	 * What an order recorded about each of its tax rates, for rebuild_order_tax_totals() to
	 * put back: update_taxes() reads it from the rate table, where it can be another now.
	 *
	 * @param array $snapshot What snapshot_order_taxes() gave.
	 * @return array Tax line fields by rate id.
	 */
	private static function get_recorded_tax_rates( array $snapshot ) {
		$recorded = array();
		foreach ( $snapshot['tax_lines'] as $tax_line ) {
			$recorded[ (int) $tax_line['rate_id'] ] = array_intersect_key( $tax_line, array_flip( array( 'rate_code', 'label', 'rate_percent', 'compound' ) ) );
		}

		return $recorded;
	}

	/**
	 * Rebuild an order's tax lines and totals from the taxes now set on its items.
	 *
	 * WC has already recomputed the non-tax amounts by the time this runs; they are
	 * kept and only the tax is swapped.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $recorded Tax line fields to set per rate id after update_taxes()
	 *                           (any of rate_code, label, rate_percent, compound).
	 */
	private function rebuild_order_tax_totals( $order, array $recorded ) {
		$non_tax_total = (float) $order->get_total() - (float) $order->get_cart_tax() - (float) $order->get_shipping_tax();

		// update_taxes() saves a tax line it adds before the loop below runs, and
		// WooCommerce writes a tax line's code only when the line is first saved.
		$set_recorded = static function ( $item ) use ( $recorded ) {
			if ( ! $item instanceof WC_Order_Item_Tax || $item->get_id() ) {
				return;
			}
			foreach ( $recorded[ (int) $item->get_rate_id() ] ?? array() as $field => $value ) {
				$item->{'set_' . $field}( $value );
			}
		};
		add_action( 'woocommerce_before_order_item_object_save', $set_recorded, 10, 1 );
		try {
			$order->update_taxes();
		} finally {
			remove_action( 'woocommerce_before_order_item_object_save', $set_recorded, 10 );
		}

		foreach ( $order->get_taxes() as $tax_item ) {
			$rate_id = (int) $tax_item->get_rate_id();
			foreach ( $recorded[ $rate_id ] ?? array() as $field => $value ) {
				$tax_item->{'set_' . $field}( $value );
			}
		}

		// Same sum WC_Abstract_Order::calculate_totals() uses for the discount tax.
		$subtotal_tax = 0.0;
		$total_tax    = 0.0;
		foreach ( $order->get_items() as $item ) {
			$taxes         = $item->get_taxes();
			$total_tax    += array_sum( array_map( 'floatval', $taxes['total'] ) );
			$subtotal_tax += array_sum( array_map( 'floatval', $taxes['subtotal'] ) );
		}
		$order->set_discount_tax( wc_round_tax_total( $subtotal_tax - $total_tax ) );
		$order->set_total( round( $non_tax_total + (float) $order->get_cart_tax() + (float) $order->get_shipping_tax(), wc_get_price_decimals() ) );
		$order->save();
	}

	/**
	 * Add a note about the order's tax.
	 *
	 * A checkout draft is still being built from the cart; a note there would outlive
	 * the checkout and describe changes the merchant never made.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $note  Note text.
	 */
	private function add_order_tax_note( $order, $note ) {
		if ( 'checkout-draft' !== $order->get_status() ) {
			$order->add_order_note( $note );
		}
	}

	/**
	 * The note for an address change whose lookup failed on an order that had tax.
	 *
	 * Says why the lookup failed, then what was done instead (see get_kept_order_tax_note()).
	 *
	 * @param WC_Order     $order     The order.
	 * @param string|false $lookup    Failed result of lookup_order_taxes().
	 * @param array|null   $reapplied What reapply_order_tax_rates() returned, or null when the order's tax was kept.
	 * @return string
	 */
	private function get_failed_order_tax_update_note( $order, $lookup, $reapplied ) {
		if ( self::ORDER_TAX_LOOKUP_BAD_ADDRESS === $lookup ) {
			return $this->get_kept_order_tax_note(
				$order,
				__( 'Tax could not be updated for the new address, because it is incomplete or has a state or ZIP code that is not valid.', 'woocommerce-services' ),
				__( 'Check the order\'s address and its tax.', 'woocommerce-services' ),
				$reapplied
			);
		}

		if ( self::ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS === $lookup ) {
			return $this->get_kept_order_tax_note(
				$order,
				__( 'Tax could not be updated for the new address, because the store address has no country or has a ZIP code that is not valid.', 'woocommerce-services' ),
				__( 'Check the store address in WooCommerce > Settings > General, then the tax on this order.', 'woocommerce-services' ),
				$reapplied
			);
		}

		return $this->get_kept_order_tax_note(
			$order,
			__( 'Tax could not be updated for the new address, because the tax service did not answer or did not accept the address.', 'woocommerce-services' ),
			__( 'Check the order\'s address and its tax.', 'woocommerce-services' ),
			$reapplied
		);
	}

	/**
	 * A note for an address change the order's tax was not updated for.
	 *
	 * Says why, what was done instead, and what to check. The order's tax was kept, or,
	 * when other changes were made in the same edit, the rates already saved on the order
	 * were applied to them. Those rates came from the last time the order was taxed for
	 * an address, which is not always when it was placed.
	 *
	 * @param WC_Order   $order     The order.
	 * @param string     $reason    Why the tax was not updated, as one sentence.
	 * @param string     $check     What to check, as one sentence.
	 * @param array|null $reapplied What reapply_order_tax_rates() returned, or null when the order's tax was kept.
	 * @return string
	 */
	private function get_kept_order_tax_note( $order, $reason, $check, $reapplied ) {
		if ( null === $reapplied ) {
			$done = __( 'The tax this order already had was kept.', 'woocommerce-services' );
		} elseif ( $reapplied['moved'] ) {
			$done = sprintf(
				/* translators: 1: tax before the order changed, 2: tax after. */
				__( 'The tax rates already saved on the order were used instead, and the tax went from %1$s to %2$s.', 'woocommerce-services' ),
				wc_price( $reapplied['old_tax'], array( 'currency' => $order->get_currency() ) ),
				wc_price( $reapplied['new_tax'], array( 'currency' => $order->get_currency() ) )
			);
		} else {
			$done = __( 'The tax rates already saved on the order were used instead.', 'woocommerce-services' );
		}

		return implode( ' ', array( $reason, $done, $check ) );
	}

	/**
	 * Keep the tax a locked order was charged, and write a note about the edit.
	 *
	 * The original sale stays as it was recorded: a change after it gets its own
	 * document, a refund or a new order, which the merchant makes. So the tax lines and
	 * every item's tax are put back exactly, whatever changed: amounts, quantities, lines
	 * added, removed or switched to another product, a tax class or tax status, or the
	 * address. An item added in the edit gets no tax. TaxJar is not asked.
	 *
	 * The items and the tax no longer match, so every edit that changes something gets
	 * a note that says what changed, the tax that was charged, and what to do next. A
	 * plain re-save writes no note. Recalculate on an order that was charged no tax (see
	 * snapshot_charged_no_tax()) gets a note even when nothing changed: the merchant
	 * pressed it to get tax, and the note says how to charge it instead (see
	 * get_untaxed_locked_order_recalculate_note()).
	 *
	 * @param WC_Order $order      The recalculated order.
	 * @param array    $snapshot   Snapshot taken before the recalculation.
	 * @param bool     $defer_note Hold the note for note_order_screen_tax_edit(), which writes it.
	 */
	private function keep_charged_order_tax( $order, array $snapshot, $defer_note = false ) {
		$address_changed = null !== $snapshot['address_before'];
		$changed         = ! empty( $snapshot['base_changes']['has_changes'] ) || ! empty( $snapshot['edit']['changes'] );

		// Worked out before the tax is put back, from the rates already on the order. Not
		// for a new address: the order's rates belong to the old one.
		$now = null;
		if ( $changed && ! $address_changed && ! empty( $snapshot['tax_lines'] ) && $this->snapshot_records_tax_rates( $snapshot ) ) {
			$now = $this->estimate_order_tax_with_recorded_rates( $order, $snapshot );
		}

		$this->restore_order_taxes( $order, $snapshot );
		$this->forget_items_added_after_tax_charged( $order );

		if ( $this->locked_order_edit_needs_note( $snapshot ) ) {
			$this->mark_tax_kept_for_refund( $order );
		}

		if ( $defer_note ) {
			$this->order_screen_tax_edits[ (int) $order->get_id() ] = array(
				'snapshot' => $snapshot,
				'now'      => $now,
			);
			return;
		}

		if ( $this->locked_order_edit_needs_note( $snapshot ) ) {
			$this->add_order_tax_note( $order, $this->get_locked_order_tax_note( $order, $snapshot, $now ) );
		} elseif ( $this->snapshot_charged_no_tax( $snapshot ) && doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) ) {
			$this->add_order_tax_note( $order, $this->get_untaxed_locked_order_recalculate_note( $order ) );
		}
	}

	/**
	 * Whether the order in a snapshot was charged no tax: its total tax, items and
	 * shipping, rounds to $0.00. That is an order with no tax lines, and also one whose
	 * tax lines are all $0.00, such as an exempt order with a 0% rate.
	 *
	 * @param array $snapshot Snapshot returned by snapshot_order_taxes().
	 * @return bool
	 */
	private function snapshot_charged_no_tax( array $snapshot ) {
		return 0.0 === (float) wc_round_tax_total( (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'] );
	}

	/**
	 * The note for Recalculate on a locked order that was charged no tax (see
	 * snapshot_charged_no_tax()), when the edit changed nothing else. The tax stays at
	 * $0: tax is never added to a paid order in place. The note says how to charge it
	 * with a new order.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function get_untaxed_locked_order_recalculate_note( $order ) {
		$lines = array(
			/* translators: %s: the order's tax, $0.00. */
			sprintf( __( 'No tax was charged on this order. The tax stays at %s.', 'woocommerce-services' ), wc_price( 0, array( 'currency' => $order->get_currency() ) ) ),
			$this->get_order_edit_author_line(),
			__( 'The tax for the order as it is now was not calculated.', 'woocommerce-services' ),
			__( 'No payment or refund was made for this change.', 'woocommerce-services' ),
			__( 'Next step: if tax must be charged, refund this order and create a new order with the same items. The new order gets its own tax. If you sent the customer an invoice for this order, also issue a corrective document that refers to that invoice.', 'woocommerce-services' ),
		);

		return implode( "\n", $lines );
	}

	/**
	 * Whether an edit of a locked order gets a note: it changed something the tax is
	 * based on, or the address the order is taxed at. A plain re-save does not.
	 *
	 * @param array $snapshot Snapshot with base_changes, edit and address_before.
	 * @return bool
	 */
	private function locked_order_edit_needs_note( array $snapshot ) {
		return ! empty( $snapshot['base_changes']['has_changes'] ) || ! empty( $snapshot['edit']['changes'] ) || null !== $snapshot['address_before'];
	}

	/**
	 * Note an order placed from a cart whose lookup got no answer, when it has no tax.
	 *
	 * The cart was taxed from the rate table instead. With no saved rate for the address,
	 * the order is placed with no tax, and the merchant is told: a note on the order and
	 * the admin notice. Orders made by WC_Checkout::create_order(), as classic checkout
	 * and phone order plugins make them, and by the Store API's checkout. Not an existing
	 * order paid through the Store API: it was not made from the cart (see
	 * is_store_api_order_payment()).
	 *
	 * Hooked to woocommerce_checkout_order_created and
	 * woocommerce_store_api_checkout_order_processed by init().
	 *
	 * @param WC_Order|mixed $order The order placed.
	 */
	private function note_untaxed_checkout_order( $order ) {
		if ( ! $this->main_cart_lookup_unanswered || ! $order instanceof WC_Order || $this->is_store_api_order_payment( $order ) || ! $this->order_got_no_tax( $order ) ) {
			return;
		}

		$this->note_untaxed_order( $order );
	}

	/**
	 * Mark an order placed from a cart whose lookup got no answer, so that its next
	 * recalculation asks the tax service again while it is not locked. See
	 * LOOKUP_UNANSWERED_META_KEY.
	 *
	 * Not an existing order paid through the Store API: it was not made from the cart,
	 * which WooCommerce can total while it loads the session of that request. Marking it
	 * as asked in this request would stop look_up_order_before_store_api_payment() from
	 * asking TaxJar for its tax before the payment.
	 *
	 * Hooked to woocommerce_checkout_order_created and
	 * woocommerce_store_api_checkout_order_processed by init().
	 *
	 * @param WC_Order|mixed $order The order placed.
	 */
	private function mark_unanswered_checkout_order( $order ) {
		if ( ! $this->main_cart_lookup_unanswered || ! $order instanceof WC_Order || ! $order->get_id() || $this->is_store_api_order_payment( $order ) ) {
			return;
		}

		$this->mark_unanswered_lookup( $order );
		// Saved now: a checkout does not save the order again after it is placed.
		$order->save_meta_data();
	}

	/**
	 * Record on an order that its tax is still to be looked up: the tax service did not
	 * answer or refused, or an order screen edit did not ask. Saved with the order. See
	 * LOOKUP_UNANSWERED_META_KEY.
	 *
	 * @param WC_Order $order The order.
	 */
	private function mark_unanswered_lookup( WC_Order $order ) {
		$this->orders_unanswered_in_request[ (int) $order->get_id() ] = true;
		$order->update_meta_data( self::LOOKUP_UNANSWERED_META_KEY, (string) $order->get_id() );
		// The order screen's tip says now that the tax was not looked up, not that a refund kept it.
		$order->delete_meta_data( self::TAX_KEPT_FOR_REFUND_META_KEY );
	}

	/**
	 * Mark an order that is locked only because it has a refund, and kept the tax it was
	 * charged through an edit that changed something, to be looked up again if it is
	 * unlocked. See TAX_KEPT_FOR_REFUND_META_KEY.
	 *
	 * Without this, deleting the order's only refund would leave the kept tax on the
	 * edited order, and its customer would pay that total through the payment link. The
	 * mark asks TaxJar nothing while the refund stays. Once the order is unlocked, it adds
	 * what a failed lookup adds: one TaxJar request on the order's next recalculation, and
	 * one before its customer pays (the payment page, at most once a minute while the tax
	 * service does not answer, and the payment itself), until a lookup is answered. Not
	 * an order with a payment date or a fulfilled shipment: it stays locked whatever
	 * happens to its refunds. An order already marked because its lookup got no answer
	 * keeps that mark and its tip.
	 *
	 * @param WC_Order $order The locked order, edited.
	 */
	private function mark_tax_kept_for_refund( WC_Order $order ) {
		if ( ! $order->get_id() || null !== $order->get_date_paid( 'edit' ) || $this->order_has_fulfilled_shipment( $order ) || ! $this->order_has_refund( $order ) || $this->order_records_unanswered_lookup( $order ) ) {
			return;
		}

		$order->update_meta_data( self::LOOKUP_UNANSWERED_META_KEY, (string) $order->get_id() );
		$order->update_meta_data( self::TAX_KEPT_FOR_REFUND_META_KEY, (string) $order->get_id() );
		$order->save_meta_data();
	}

	/**
	 * Recalculate an order whose last lookup got no answer, so that TaxJar is asked
	 * again (see order_needs_tax_lookup()), and save it.
	 *
	 * Answers a cart's lookup left in this request are set aside meanwhile: with them
	 * held, the order would not be looked up (see should_preserve_order_taxes()). The
	 * order is looked up whatever request this runs in (see $orders_asked_again).
	 *
	 * @param WC_Order $order The order.
	 * @param bool     $quiet Whether a lookup that fails again adds no note: the caller adds its own.
	 * @return string|false 'answered' when the tax service answered (or there was nothing to
	 *                      ask), 'unanswered' when it did not answer, 'not_looked_up' when the
	 *                      order is not looked up, or, when the
	 *                      address was refused, what lookup_order_taxes() returned: false (a
	 *                      400 or 404), ORDER_TAX_LOOKUP_BAD_ADDRESS or
	 *                      ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS.
	 */
	private function look_up_unanswered_order( WC_Order $order, $quiet = false ) {
		$order_id     = (int) $order->get_id();
		$cart_answers = array( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys, $this->response_shipping_answer );
		$this->forget_answers();
		if ( $quiet ) {
			$this->quiet_order_lookups[ $order_id ] = true;
		}
		$this->orders_asked_again[ $order_id ] = true;
		unset( $this->order_lookup_outcomes[ $order_id ] );

		try {
			$order->calculate_totals();
			$order->save();
		} finally {
			unset( $this->quiet_order_lookups[ $order_id ], $this->orders_asked_again[ $order_id ] );
			list( $this->response_rate_ids, $this->response_line_items, $this->response_cart_item_keys, $this->response_shipping_answer ) = $cart_answers;
		}

		// Not looked up at all (an order made VAT exempt): it is still marked when the tax
		// service has not answered for it.
		$outcome = $this->order_lookup_outcomes[ $order_id ] ?? ( $this->order_records_unanswered_lookup( $order ) ? 'unanswered' : 'answered' );
		unset( $this->order_lookup_outcomes[ $order_id ] );

		return $outcome;
	}

	/**
	 * Whether an order is to be looked up before its customer pays for it.
	 *
	 * An order that is not locked (see order_tax_is_locked()), still waits for payment,
	 * and whose last lookup got no answer in an earlier request, or that kept its tax
	 * through an edit while a refund locked it (see TAX_KEPT_FOR_REFUND_META_KEY). Not one
	 * already asked about in this request: WooCommerce shows the payment form again after
	 * a payment it did not take. An order that has a refund is locked, so it is not looked
	 * up either.
	 *
	 * @param mixed $order The order.
	 * @return bool
	 */
	private function order_awaits_lookup_before_payment( $order ) {
		return $order instanceof WC_Order
			&& ! isset( $this->orders_unanswered_in_request[ (int) $order->get_id() ] )
			&& $this->order_records_unanswered_lookup( $order )
			&& $order->needs_payment()
			&& ! $this->order_tax_is_locked( $order );
	}

	/**
	 * Ask TaxJar again for the tax of an order whose last lookup got no answer, before
	 * its payment page shows the total.
	 *
	 * The page shows the order passed here, so it shows the new tax. A lookup that gets
	 * no answer again leaves the order as it is, still marked, with no note: the page can
	 * be shown many times. An address the tax service refused takes the mark off and adds
	 * a note once (see get_refused_payment_lookup_note()). See
	 * look_up_order_before_payment() for the payment itself.
	 *
	 * The customer waits on this as on a cart step, so it is treated as one (decision D-5
	 * on WOOTAX-470): the lookup waits at most the cart's time limit (see
	 * get_cart_lookup_timeout()), and a lookup of the order that got no answer here or at
	 * payment is remembered for a minute (see remember_failed_pay_page_lookup()). Views in
	 * that minute ask nothing, and do not recalculate or save the order, so they send no
	 * order.updated webhook. While the tax service is down, views make at most one TaxJar
	 * request per order per minute. The payment still asks, with the full time limit, as
	 * placing an order does.
	 *
	 * Hooked to before_woocommerce_pay_form by init().
	 *
	 * @param WC_Order|mixed $order The order the customer is about to pay.
	 */
	private function look_up_order_on_pay_page( $order ) {
		if ( ! $this->order_awaits_lookup_before_payment( $order ) ) {
			return;
		}

		if ( false !== get_transient( self::PAY_PAGE_LOOKUP_FAILED_TRANSIENT . (int) $order->get_id() ) ) {
			// Logged even without debug logging, as a skipped cart step is (see smartcalcs_cache_request()).
			$this->logger->log( 'Not requesting tax again for order #' . (int) $order->get_id() . ' on its payment page: its lookup failed less than a minute ago.', 'WCS Tax', true );

			return;
		}

		$this->is_pay_page_lookup = true;
		try {
			$outcome = $this->look_up_unanswered_order( $order, true );
		} finally {
			$this->is_pay_page_lookup = false;
		}

		if ( 'unanswered' === $outcome ) {
			$this->remember_failed_pay_page_lookup( $order );
			$this->remember_tax_before_saved_rates( $order );
		} elseif ( 'answered' !== $outcome && 'not_looked_up' !== $outcome ) {
			$this->add_order_tax_note( $order, $this->get_refused_payment_lookup_note( $order, $outcome ) );
		}
	}

	/**
	 * Keep the tax an order had before the store's saved rates changed it, with no note
	 * that says the new tax, while the tax service did not answer: before this request,
	 * for a lookup before its customer pays, or before this recalculation, for an edit.
	 * See TAX_BEFORE_SAVED_RATES_META_KEY. The first such change is kept: it is the tax
	 * the order had when its lookup first got no answer, or since its last note.
	 *
	 * @param WC_Order   $order  The order, recalculated in this request.
	 * @param float|null $before The tax before the saved rates changed it. Null for the
	 *                           tax before this request (see $order_taxes_before_payment).
	 */
	private function remember_tax_before_saved_rates( WC_Order $order, $before = null ) {
		$before = $before ?? $this->order_taxes_before_payment[ (int) $order->get_id() ] ?? null;
		$now    = (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
		if ( null === $before || abs( $before - $now ) < 0.000001 || null !== $this->get_tax_before_saved_rates( $order ) ) {
			return;
		}

		$order->update_meta_data(
			self::TAX_BEFORE_SAVED_RATES_META_KEY,
			array(
				'order_id' => (int) $order->get_id(),
				'tax'      => wc_format_decimal( $before ),
			)
		);
		$order->save_meta_data();
	}

	/**
	 * The tax an order whose last lookup got no answer had before the store's saved rates
	 * changed it with no note, from this request or an earlier one. See
	 * TAX_BEFORE_SAVED_RATES_META_KEY and $order_taxes_before_payment.
	 *
	 * @param WC_Order $order The order.
	 * @return float|null Null when the saved rates changed nothing unnoted.
	 */
	private function get_tax_before_saved_rates( WC_Order $order ) {
		$kept = $order->get_meta( self::TAX_BEFORE_SAVED_RATES_META_KEY );
		if ( is_array( $kept ) && isset( $kept['order_id'], $kept['tax'] ) && (int) $kept['order_id'] === (int) $order->get_id() ) {
			return (float) $kept['tax'];
		}

		return null;
	}

	/**
	 * Start the tax an order whose last lookup got no answer had before the store's saved
	 * rates changed it from the tax it has now, once that tax is told: a lookup answered
	 * it, a note said what the recorded rates moved it to, or a note said the payment went
	 * ahead with it (see ask_again_before_payment()). Without this, the "Tax
	 * recalculated" note of a later answer would start from the tax before that note and
	 * contradict it. Clears TAX_BEFORE_SAVED_RATES_META_KEY, and sets the tax remembered
	 * for this request (see $order_taxes_before_payment) to the order's tax, which a
	 * long-running process that recalculates the order several times would otherwise
	 * keep from its first recalculation.
	 *
	 * @param WC_Order $order The recalculated order.
	 */
	private function restart_tax_before_saved_rates( WC_Order $order ) {
		$order_id = (int) $order->get_id();
		if ( isset( $this->order_taxes_before_payment[ $order_id ] ) ) {
			$this->order_taxes_before_payment[ $order_id ] = (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
		}

		if ( $order_id && $order->meta_exists( self::TAX_BEFORE_SAVED_RATES_META_KEY ) ) {
			$order->delete_meta_data( self::TAX_BEFORE_SAVED_RATES_META_KEY );
			$order->save_meta_data();
		}
	}

	/**
	 * Take an order's mark that its last lookup got no answer off, with the tax kept from
	 * before the saved rates changed it. See LOOKUP_UNANSWERED_META_KEY.
	 *
	 * @param WC_Order $order The order.
	 */
	private function unmark_unanswered_lookup( WC_Order $order ) {
		$order->delete_meta_data( self::LOOKUP_UNANSWERED_META_KEY );
		$order->delete_meta_data( self::TAX_KEPT_FOR_REFUND_META_KEY );
		$order->delete_meta_data( self::TAX_BEFORE_SAVED_RATES_META_KEY );
		$order->delete_meta_data( self::KEPT_TAX_NOTED_META_KEY );
	}

	/**
	 * Remember for a minute that a lookup of an order before its customer pays got no
	 * answer, so that its payment page does not ask again in that minute. See
	 * look_up_order_on_pay_page(). The payment itself does not read it: it always asks.
	 *
	 * @param WC_Order $order The order.
	 */
	private function remember_failed_pay_page_lookup( WC_Order $order ) {
		set_transient( self::PAY_PAGE_LOOKUP_FAILED_TRANSIENT . (int) $order->get_id(), 1, $this->failed_lookup_cache_time );
	}

	/**
	 * Ask TaxJar again for the tax of an order whose last lookup got no answer, when its
	 * customer pays through the order's payment link.
	 *
	 * Without this, the $0 tax or the saved rates a failed lookup left would be charged,
	 * and the order then locked. When the recalculation changes the total, the payment
	 * does not go ahead: an error notice asks the customer to check the new total and pay
	 * again, as WooCommerce does when the terms are not accepted, so nobody pays an amount
	 * they were not shown. That is so whether the tax service answered, or did not and the
	 * store's saved rates gave the order tax it did not have. When the tax service still
	 * does not answer and the total stays, the payment goes ahead with the order's tax as
	 * it is, the order stays marked "Tax not calculated", and a note says so (decision D-4
	 * on WOOTAX-470: an outage does not stop a payment, as it does not stop a checkout).
	 * When it refuses the order's address, the mark goes (the service answered), the note
	 * says the address was not accepted, and the payment goes ahead unless the total
	 * changed. An order that has a refund is locked (see order_tax_is_locked()): it is not
	 * looked up, and the payment goes ahead with the tax it was charged.
	 *
	 * Hooked to woocommerce_before_pay_action by init(), which WooCommerce fires before it
	 * takes the payment. See look_up_order_before_store_api_payment() for the Store API.
	 *
	 * @param WC_Order|mixed $order The order being paid.
	 */
	private function look_up_order_before_payment( $order ) {
		if ( $this->ask_again_before_payment( $order ) && function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $this->get_order_tax_updated_notice(), 'error' );
		}
	}

	/**
	 * Ask TaxJar again for the tax of an order whose last lookup got no answer, when its
	 * customer pays for it through the Store API (POST /wc/store/v1/checkout/<id>), as
	 * look_up_order_before_payment() does for the payment page's form.
	 *
	 * When the recalculation changes the total, the request fails with an error that asks
	 * the customer to check the new total and pay again, before WooCommerce takes the
	 * payment.
	 * The Store API turns the exception into an error response.
	 *
	 * A batch request can hold several payments for the same order. Its customer sees the
	 * new total only once the whole batch is answered, so the payments after the one that
	 * was stopped are stopped too.
	 *
	 * WooCommerce recalculates the order before this. When WordPress was asked for a route
	 * that is_store_api_call() does not know (WordPress's own /batch/v1, or
	 * /wc/store/checkout/<id>), that recalculation already asked TaxJar. Its new total
	 * stops the payment as well. On the routes it knows, the recalculation asks nothing: a
	 * total remembered there can be from before a recalculation that ran earlier in the
	 * same process, and does not stop the payment.
	 *
	 * Hooked to woocommerce_store_api_checkout_order_processed by init(). WooCommerce
	 * fires it on the checkout route too, for the order a cart places: only the route that
	 * pays for an existing order is handled here.
	 *
	 * @param WC_Order|mixed $order The order being paid.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the lookup changed the order's total.
	 */
	private function look_up_order_before_store_api_payment( $order ) {
		if ( ! $this->is_store_api_order_payment( $order ) ) {
			return;
		}

		$order_id      = (int) $order->get_id();
		$total_before  = $this->order_totals_before_payment[ $order_id ] ?? null;
		$total_changed = $this->ask_again_before_payment( $order );
		if ( ! $total_changed && null !== $total_before && ! WC_Connect_Functions::is_store_api_call() ) {
			$total_changed = wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) !== $total_before;
			unset( $this->order_totals_before_payment[ $order_id ] );
		}

		if ( $total_changed && null !== $this->outer_rest_request ) {
			$this->store_api_payments_stopped[ $order_id ] = true;
		} elseif ( isset( $this->store_api_payments_stopped[ $order_id ] ) ) {
			$total_changed = true;
		}

		if ( $total_changed && class_exists( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wc_services_order_tax_updated', esc_html( $this->get_order_tax_updated_notice() ), 409 );
		}
	}

	/**
	 * Whether an order is being paid for as an existing order through the Store API
	 * (POST /wc/store/v1/checkout/<id>). WooCommerce fires
	 * woocommerce_store_api_checkout_order_processed there too, for that order, as it does
	 * on the checkout route for the order a cart places.
	 *
	 * The payment can be one of the requests in a batch (POST /wc/store/v1/batch), or be
	 * sent by code. The route WordPress was asked for is another one then, so the route of
	 * the order's own request is checked. WooCommerce also registers its routes without a
	 * version, and WordPress matches routes in any case. The id in the route is not compared
	 * with the order's: an `id` in the request's body or query replaces it.
	 *
	 * @param WC_Order|mixed $order The order.
	 * @return bool
	 */
	private function is_store_api_order_payment( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		$route = $this->store_api_order_routes[ (int) $order->get_id() ] ?? $GLOBALS['wp']->query_vars['rest_route'] ?? '';

		return is_string( $route ) && 1 === preg_match( '#^/?wc/store/(?:v[0-9]+/)?checkout/[0-9]+/?$#i', $route );
	}

	/**
	 * Remember the route of the Store API request that checks out or pays for an order.
	 *
	 * Hooked to woocommerce_store_api_checkout_update_order_from_request by init(), which
	 * WooCommerce fires for the same request before
	 * woocommerce_store_api_checkout_order_processed.
	 *
	 * @param WC_Order|mixed        $order   The order.
	 * @param WP_REST_Request|mixed $request The request.
	 */
	private function remember_store_api_order_route( $order, $request = null ) {
		if ( $order instanceof WC_Order && $order->get_id() && $request instanceof WP_REST_Request ) {
			$this->store_api_order_routes[ (int) $order->get_id() ] = $request->get_route();
		}
	}

	/**
	 * Remember the outermost REST request while it is handled. See $outer_rest_request.
	 *
	 * Hooked to rest_request_before_callbacks by init().
	 *
	 * @param mixed                 $response The response so far. Returned as it is.
	 * @param array                 $handler  The route's handler. Unused.
	 * @param WP_REST_Request|mixed $request  The request.
	 * @return mixed
	 */
	private function start_rest_request( $response, $handler = null, $request = null ) {
		if ( null === $this->outer_rest_request && $request instanceof WP_REST_Request ) {
			$this->outer_rest_request = $request;
		}

		return $response;
	}

	/**
	 * Forget the outermost REST request once it was handled, and the payments stopped in
	 * it: its sender gets the answer now.
	 *
	 * Hooked to rest_request_after_callbacks by init().
	 *
	 * @param mixed                 $response The response. Returned as it is.
	 * @param array                 $handler  The route's handler. Unused.
	 * @param WP_REST_Request|mixed $request  The request.
	 * @return mixed
	 */
	private function finish_rest_request( $response, $handler = null, $request = null ) {
		if ( null !== $this->outer_rest_request && $request === $this->outer_rest_request ) {
			$this->outer_rest_request         = null;
			$this->store_api_payments_stopped = array();
		}

		return $response;
	}

	/**
	 * Look up an order whose last lookup got no answer before its customer pays for it,
	 * and add the note when it fails again. See look_up_order_before_payment().
	 *
	 * Each payment makes one TaxJar request, or none when the same request was answered
	 * within the hour (see smartcalcs_cache_request()). It waits the API client's full
	 * time limit, as placing an order does, and asks even when the payment page's lookup
	 * failed less than a minute ago, or the same lookup failed for the cart earlier in this
	 * request: the tax charged now is final. A lookup that gets no answer here is
	 * remembered for the payment page (see look_up_order_on_pay_page()).
	 *
	 * @param WC_Order|mixed $order The order being paid.
	 * @return bool Whether the recalculation changed the order's total, so the payment must not go ahead.
	 */
	private function ask_again_before_payment( $order ) {
		// A locked order is paid with the tax it was charged. Should it be unlocked later
		// (its only refund deleted), a later answer's "Tax recalculated" note starts from
		// that tax, not from the tax before the saved rates.
		if ( $order instanceof WC_Order && $order->meta_exists( self::TAX_BEFORE_SAVED_RATES_META_KEY ) && $this->order_tax_is_locked( $order ) ) {
			$this->restart_tax_before_saved_rates( $order );
			return false;
		}

		if ( ! $this->order_awaits_lookup_before_payment( $order ) ) {
			return false;
		}

		// The customer was shown the total the order had before this request recalculated
		// it. A new one, from an answer or from the saved rates a failed lookup fell back
		// on, is not paid unseen.
		$total_before = $this->order_totals_before_payment[ (int) $order->get_id() ] ?? wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		// A cart lookup with the same body may have failed earlier in this request, under the
		// cart's shorter time limit. The payment asks again, with the full one.
		$this->failed_lookups_in_request = array();
		$outcome                         = $this->look_up_unanswered_order( $order, true );
		if ( 'unanswered' === $outcome ) {
			$this->remember_tax_before_saved_rates( $order );
		}
		unset( $this->order_totals_before_payment[ (int) $order->get_id() ], $this->order_taxes_before_payment[ (int) $order->get_id() ] );
		$total_changed = wc_format_decimal( $order->get_total(), wc_get_price_decimals() ) !== $total_before;

		if ( 'unanswered' === $outcome ) {
			$this->remember_failed_pay_page_lookup( $order );
			if ( $total_changed ) {
				return true;
			}

			$this->add_order_tax_note(
				$order,
				sprintf(
					/* translators: %s: the order's tax. */
					__( 'Tax not calculated: the sales tax service did not answer when the customer paid through the order\'s payment link, so the payment went ahead with the order\'s current tax of %s. Check the tax on this order.', 'woocommerce-services' ),
					wc_price( $order->get_total_tax(), array( 'currency' => $order->get_currency() ) )
				)
			);
			// The note told the tax. An order paid by cheque or bank transfer is on hold
			// with no payment date, so it is not locked, and its next edit asks again: the
			// answer's "Tax recalculated" note starts from the tax this note told.
			$this->restart_tax_before_saved_rates( $order );
			return false;
		}

		if ( 'answered' !== $outcome && 'not_looked_up' !== $outcome ) {
			// The mark is off now, so the payment after a stop asks nothing: the note is added now.
			$this->add_order_tax_note( $order, $this->get_refused_payment_lookup_note( $order, $outcome ) );
		}

		return $total_changed;
	}

	/**
	 * Remember the total of an order that waits for a lookup before its customer pays, as
	 * it is before its first recalculation in this request. See
	 * $order_totals_before_payment.
	 *
	 * Hooked to woocommerce_order_before_calculate_taxes by init(), before the order's
	 * taxes or total change.
	 *
	 * @param array                   $args  Args passed to calculate_taxes(). Unused.
	 * @param WC_Abstract_Order|mixed $order The order being recalculated.
	 */
	private function remember_total_before_payment( $args, $order ) {
		if ( ! $order instanceof WC_Order || isset( $this->order_totals_before_payment[ (int) $order->get_id() ] ) || ! $this->order_awaits_lookup_before_payment( $order ) ) {
			return;
		}

		$this->order_totals_before_payment[ (int) $order->get_id() ] = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		$this->order_taxes_before_payment[ (int) $order->get_id() ]  = (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
	}

	/**
	 * What the customer is told when the lookup before their payment changed the total.
	 *
	 * @return string
	 */
	private function get_order_tax_updated_notice() {
		return __( 'The tax on this order was updated. Check the new total, then pay again.', 'woocommerce-services' );
	}

	/**
	 * The note for a lookup before the customer pays that was refused for the address.
	 *
	 * The tax service answered, so this is not "did not answer": it did not accept the
	 * order's address (a 400 or 404), or the order's or the store's address could not be
	 * sent. Asking again would get the same answer, so the order's mark is taken off (see
	 * restore_order_taxes_after_recalculation()) and the order keeps its tax.
	 *
	 * @param WC_Order     $order   The order.
	 * @param string|false $outcome What look_up_unanswered_order() returned.
	 * @return string
	 */
	private function get_refused_payment_lookup_note( WC_Order $order, $outcome ) {
		if ( self::ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS === $outcome ) {
			$reason = __( 'the store address has no country or has a ZIP code that is not valid', 'woocommerce-services' );
			$check  = __( 'Check the store address in WooCommerce > Settings > General, then the tax on this order.', 'woocommerce-services' );
		} elseif ( self::ORDER_TAX_LOOKUP_BAD_ADDRESS === $outcome ) {
			$reason = __( 'the order\'s address is incomplete or has a state or ZIP code that is not valid', 'woocommerce-services' );
			$check  = __( 'Check the order\'s address and its tax.', 'woocommerce-services' );
		} else {
			$reason = __( 'the sales tax service did not accept the order\'s address', 'woocommerce-services' );
			$check  = __( 'Check the order\'s address and its tax.', 'woocommerce-services' );
		}

		return sprintf(
			/* translators: 1: why the tax could not be looked up, 2: the order's tax, 3: what to check. */
			__( 'Tax not calculated: the tax could not be looked up before the customer paid through the order\'s payment link, because %1$s. The order kept its current tax of %2$s. %3$s', 'woocommerce-services' ),
			$reason,
			wc_price( $order->get_total_tax(), array( 'currency' => $order->get_currency() ) ),
			$check
		);
	}

	/**
	 * Show "Tax not calculated" in an order's totals while its last lookup got no answer.
	 *
	 * The tax the order has came from the store's saved rates, was kept, or is $0 when none
	 * applied, and may be wrong. Also shown after an order screen edit that kept the tax
	 * without a lookup (see ORDER_SCREEN_EDIT_ACTIONS). Shown only while the order is not
	 * locked (see order_tax_is_locked()): its next recalculation, and its payment page,
	 * ask TaxJar again. A locked order keeps the tax it was charged, and its notes say so.
	 * Also shown, with its own tip, for an order that kept its tax through an edit while a
	 * refund locked it, once that refund is deleted (see TAX_KEPT_FOR_REFUND_META_KEY).
	 *
	 * The order items box is printed on the order screen and again by the AJAX requests
	 * that reload it, which both check the user can edit orders before printing it.
	 *
	 * Hooked to woocommerce_admin_order_totals_after_tax by init().
	 *
	 * @param mixed $order_id The order the box shows.
	 */
	private function show_tax_not_calculated( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $this->order_records_unanswered_lookup( $order ) || $this->order_tax_is_locked( $order ) ) {
			return;
		}

		$explanation = __( 'The tax on this order may be wrong, because it was not looked up after the last change, or the lookup failed. It is looked up again when you press Recalculate, and before the customer pays through the order\'s payment link.', 'woocommerce-services' );
		if ( (string) $order->get_id() === (string) $order->get_meta( self::TAX_KEPT_FOR_REFUND_META_KEY ) ) {
			$explanation = __( 'This order was changed while it had a refund, so it kept the tax it was charged, which may not match the order as it is now. The tax is looked up again when you press Recalculate, when the order is edited through the REST API or the WooCommerce app, and before the customer pays through the order\'s payment link.', 'woocommerce-services' );
		}

		printf(
			'<tr class="wc-connect-tax-not-calculated"><td class="label">%1$s</td><td width="1%%"></td><td class="total">%2$s</td></tr>',
			esc_html__( 'Tax not calculated:', 'woocommerce-services' ),
			function_exists( 'wc_help_tip' ) ? wc_help_tip( $explanation ) : esc_html( $explanation ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes its text.
		);
	}

	/**
	 * Mark a Recalculate whose lookup got no answer as reaching WooCommerce's tax calculation.
	 *
	 * WooCommerce totals the order once while it saves its items, before it calculates
	 * the taxes, and once after. Only the second total shows the tax Recalculate gave.
	 *
	 * Hooked to woocommerce_order_before_calculate_taxes by init().
	 *
	 * @param array                   $args  Args passed to calculate_taxes(). Unused.
	 * @param WC_Abstract_Order|mixed $order The order being recalculated.
	 */
	private function start_unanswered_recalculation( $args, $order ) {
		if ( $this->is_order_screen_edit( $order ) ) {
			$this->start_order_screen_edit( $args, $order );
		}

		if ( $order instanceof WC_Order && isset( $this->unanswered_recalculations[ (int) $order->get_id() ] ) ) {
			$this->unanswered_recalculations[ (int) $order->get_id() ] = 'calculating';

			// WooCommerce has saved the posted items: what they changed is known now. So is
			// what Add item(s), Save and Update changed in earlier requests, since the tax
			// was last calculated: each line is compared with what it was taxed on.
			if ( isset( $this->unanswered_recalculation_snapshots[ (int) $order->get_id() ] ) ) {
				$edits = $this->unanswered_recalculation_snapshots[ (int) $order->get_id() ]['edits'] ?? array();
				foreach ( $edits['items'] ?? array() as $item_id => $base ) {
					$this->order_item_base_before_save[ (int) $item_id ] = self::get_order_item_tax_base( (array) $base );
				}
				$this->order_items_added_since_tax[ (int) $order->get_id() ] = array_fill_keys( $edits['added'] ?? array(), true );

				$this->unanswered_recalculation_snapshots[ (int) $order->get_id() ]['base_changes'] = $this->find_order_tax_base_changes( $order );
			}
		}
	}

	/**
	 * Whether this request is an order screen edit, other than Recalculate, of this order.
	 * See ORDER_SCREEN_EDIT_ACTIONS.
	 *
	 * @param mixed $order The order being calculated.
	 * @return bool
	 */
	private function is_order_screen_edit( $order ) {
		foreach ( self::ORDER_SCREEN_EDIT_ACTIONS as $action ) {
			if ( doing_action( 'wp_ajax_woocommerce_' . $action ) ) {
				return $order instanceof WC_Order && $order->get_id() && isset( $_POST['order_id'] ) && absint( $_POST['order_id'] ) === (int) $order->get_id(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's handler verified the nonce and capability.
			}
		}

		return false;
	}

	/**
	 * Remember an order's taxes before WooCommerce calculates them from the saved rates, so
	 * that they can be kept when no saved rate applies. See note_recalculation().
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $address The address it is taxed at now, in the `to_*` shape.
	 * @param string   $lookup  'unanswered', 'refused' or 'not_asked'.
	 */
	private function prepare_to_keep_order_tax( WC_Order $order, $address, $lookup ) {
		$snapshot                   = $this->snapshot_order_taxes( $order );
		$snapshot['lookup']         = $lookup;
		$snapshot['only_if_kept']   = 'unanswered' !== $lookup || $this->is_order_screen_edit( $order );
		$snapshot['edits']          = $this->get_order_tax_base_edits( $order );
		$snapshot['address_before'] = $this->find_recalculated_address_change( $order, $address, $snapshot['edits']['address'] );

		$this->unanswered_recalculations[ (int) $order->get_id() ]          = 'looked_up';
		$this->unanswered_recalculation_snapshots[ (int) $order->get_id() ] = $snapshot;
	}

	/**
	 * Get ready to keep the tax of an order that is not locked when an order screen edit
	 * makes WooCommerce calculate it. The tax service is not asked: without a saved rate the
	 * tax would drop to $0, also while the service works.
	 *
	 * Not after a lookup in this request that was answered, or that our own validation
	 * stopped. Nor when the order is now taxed at another address, as its recorded rates are
	 * the old address's, or when it does not record its rates, as a deleted line's tax would
	 * stay on it. WooCommerce's result then stands.
	 *
	 * @param array    $args  Args passed to calculate_taxes().
	 * @param WC_Order $order The order.
	 */
	private function start_order_screen_edit( $args, WC_Order $order ) {
		$order_id = (int) $order->get_id();
		$address  = Address::from_taxable_tuple( array_values( $order->get_taxable_location( $args ) ) )->to_legacy_options();

		if ( ! isset( $this->unanswered_recalculations[ $order_id ] ) && ! isset( $this->orders_looked_up_in_request[ $order_id ] ) && $order->get_taxes() && $this->remembers_order_tax_base_edits( $order ) ) {
			$this->prepare_to_keep_order_tax( $order, $address, 'not_asked' );
		}

		if ( ! isset( $this->unanswered_recalculation_snapshots[ $order_id ] ) ) {
			return;
		}

		// Read again: Add item(s) recorded the added lines after the lookup.
		$edits = $this->get_order_tax_base_edits( $order );

		$this->unanswered_recalculation_snapshots[ $order_id ]['edits'] = $edits;
		if ( $this->form_has_unsaved_address( $order ) || null !== $this->find_recalculated_address_change( $order, $address, $edits['address'] ) || null !== $this->find_order_tax_address_change( $order ) || ! $this->snapshot_records_tax_rates( $this->unanswered_recalculation_snapshots[ $order_id ] ) ) {
			unset( $this->unanswered_recalculations[ $order_id ], $this->unanswered_recalculation_snapshots[ $order_id ] );
		}
	}

	/**
	 * The order screen's edits of an order since its tax was last calculated. See
	 * TAX_BASE_EDITS_META_KEY.
	 *
	 * @param WC_Order $order The order.
	 * @return array{items: array<int, array>, added: int[], address: array|null, answered: array|null}
	 */
	private function get_order_tax_base_edits( WC_Order $order ) {
		$edits = $order->get_meta( self::TAX_BASE_EDITS_META_KEY );

		if ( ! is_array( $edits ) || ! $order->get_id() || (int) ( $edits['order_id'] ?? 0 ) !== (int) $order->get_id() ) {
			return array(
				'items'    => array(),
				'added'    => array(),
				'address'  => null,
				'answered' => null,
			);
		}

		return array(
			'items'    => array_filter( is_array( $edits['items'] ?? null ) ? $edits['items'] : array(), 'is_array' ),
			'added'    => array_values( array_map( 'intval', is_array( $edits['added'] ?? null ) ? $edits['added'] : array() ) ),
			'address'  => is_array( $edits['address'] ?? null ) ? array_values( array_map( 'strval', $edits['address'] ) ) : null,
			'answered' => is_array( $edits['answered'] ?? null ) ? $edits['answered'] : null,
		);
	}

	/**
	 * What an order TaxJar answered with no tax has changed since then. See
	 * TAX_BASE_EDITS_META_KEY.
	 *
	 * An order that still has the tax a REST or app edit without an answer left has what
	 * that edit stored. The merchant owns other tax, and tax beside a line, amount or
	 * address the order screen changed: that order is taxed as one without the record. With
	 * no tax left, it is one TaxJar taxed none of again, as it is now.
	 *
	 * @param WC_Order $order    The order.
	 * @param array    $snapshot Its snapshot, with base_changes.
	 * @return array|null 'items', 'added' and 'address', and 'taxes' when a REST or app edit
	 *                    stored them. Null for an order without the record, a copy of one, or
	 *                    tax the merchant owns.
	 */
	private function get_answered_tax_base( WC_Order $order, array $snapshot ) {
		if ( ! $this->order_records_no_tax_charged( $order ) || isset( $this->orders_created_in_request['ids'][ (int) $order->get_id() ] ) ) {
			return null;
		}

		$edits    = $this->get_order_tax_base_edits( $order );
		$answered = $edits['answered'];
		unset( $edits['answered'] );
		if ( null !== $answered && $this->get_order_tax_amounts( $snapshot ) !== $answered['taxes'] ) {
			$answered = null;
		}

		if ( $snapshot['tax_lines'] ) {
			return array_filter( $edits ) ? null : $answered;
		}
		if ( null === $answered ) {
			return $edits;
		}

		$answered['items']  += $edits['items'];
		$answered['added']   = array_merge( $answered['added'], $edits['added'] );
		$answered['address'] = $answered['address'] ?? $edits['address'];

		return $answered;
	}

	/**
	 * The tax of each line and tax row of an order, to see whether it changed.
	 *
	 * @param array $snapshot What snapshot_order_taxes() gave, with base_changes when a REST
	 *                        or app edit may have removed lines.
	 * @return array<string, string>
	 */
	private function get_order_tax_amounts( array $snapshot ) {
		$taxes = $snapshot['item_taxes'];
		foreach ( $snapshot['base_changes']['removed_items'] ?? array() as $item_id => $item ) {
			$taxes[ ( 'shipping' === $item->get_type() ? 'shipping_' : '' ) . $item_id ] = $item->get_taxes();
		}

		$amounts = array();
		foreach ( $taxes as $key => $item_taxes ) {
			$amounts[ "item_$key" ] = wc_format_decimal( array_sum( array_map( 'floatval', $item_taxes['total'] ?? array() ) ), 2 );
		}
		foreach ( $snapshot['tax_lines'] as $tax_line ) {
			$amounts[ 'rate_' . $tax_line['rate_id'] ] = wc_format_decimal( (float) $tax_line['tax_total'] + (float) $tax_line['shipping_tax_total'], 2 );
		}
		ksort( $amounts );

		return array_filter( $amounts, 'floatval' );
	}

	/**
	 * Add a REST or app edit without an answer to what changed since TaxJar answered the
	 * order with no tax.
	 *
	 * Kept: what each line, and the address, was before the first such edit, so an edit
	 * taken back later leaves nothing changed. An order never edited since the answer has
	 * nothing stored: its base is what is saved on it before this edit.
	 *
	 * Known limit: an address in a state the store has no nexus in gets no tax without a
	 * request, and that counts as an answer. An order moved there and back in two edits is
	 * then at a new address, so its lines are taxed until TaxJar answers.
	 *
	 * @param WC_Order $order    The edited order.
	 * @param array    $snapshot Its snapshot, with answered_base, base_changes and address_before.
	 * @return array What get_answered_tax_base() gives, with this edit.
	 */
	private function update_answered_tax_base( WC_Order $order, array $snapshot ) {
		$edits   = $snapshot['answered_base'];
		$changes = $snapshot['base_changes'];

		if ( null === $edits['address'] && null !== $snapshot['address_before'] ) {
			$edits['address'] = array_map( 'strval', array_values( $snapshot['address_before']->to_taxable_tuple() ) );
		}

		foreach ( array_diff_key( $changes['removed_items'], array_flip( $edits['added'] ) ) as $item_id => $item ) {
			$edits['items'] += array( $item_id => self::get_order_item_tax_base( $item->get_data() ) );
		}

		$items = $order->get_items( array( 'line_item', 'fee', 'shipping' ) );
		foreach ( $items as $item_id => $item ) {
			if ( in_array( (int) $item_id, $edits['added'], true ) ) {
				continue;
			}

			if ( in_array( (int) $item_id, $changes['known_ids'], true ) ) {
				if ( in_array( (int) $item_id, $changes['changed_ids'], true ) ) {
					$edits['items'] += array( $item_id => $this->get_order_item_saved_base( $item ) );
				}
				continue;
			}

			// A product taken off and added again is the line TaxJar answered for.
			$now = self::get_order_item_current_base( $item );
			foreach ( array_diff_key( $edits['items'], $items ) as $removed_id => $base ) {
				if ( $now['product_id'] && array( $now['product_id'], $now['variation_id'] ) === array( $base['product_id'] ?? null, $base['variation_id'] ?? null ) ) {
					$edits['items'][ $item_id ] = $base;
					unset( $edits['items'][ $removed_id ] );
					continue 2;
				}
			}
			$edits['added'][] = (int) $item_id;
		}//end foreach

		return $edits;
	}

	/**
	 * Store what changed since TaxJar answered an order with no tax, with the tax the order
	 * has now. It holds the order screen's edits before it too.
	 *
	 * @param WC_Order $order The order, taxed.
	 * @param array    $base  What update_answered_tax_base() gave.
	 */
	private function save_answered_tax_base( WC_Order $order, array $base ) {
		if ( $base['items'] || $base['added'] || null !== $base['address'] ) {
			$base['taxes'] = $this->get_order_tax_amounts( $this->snapshot_order_taxes( $order ) );
			$this->save_order_tax_base_edits( $order, array( 'answered' => $base ) );
		}
	}

	/**
	 * Set the tax plan_reapplied_order_taxes() gives the lines of an order TaxJar answered
	 * with no tax, once it has tax from the saved rates.
	 *
	 * None for a line TaxJar answered for. The saved rates' for one without tax that is to be
	 * taxed now, or in a new tax class. Any other line is taxed as on an order without the
	 * record, so it keeps its tax when its class has no saved rate.
	 *
	 * @param WC_Order $order    The order, taxed at the saved rates.
	 * @param array    $snapshot Its snapshot, with item_taxes and base_changes.
	 * @param array    $edits    What update_answered_tax_base() gave.
	 * @return array The snapshot, with 'answered_taxes', by spl_object_id(), and
	 *               'saved_rate_lines', the names of the lines that get the saved rates' tax.
	 */
	private function plan_answered_order_taxes( WC_Order $order, array $snapshot, array $edits ) {
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			$answered = $this->is_line_answered_with_no_tax( $order, $item, $edits );
			$had_tax  = array_filter( $snapshot['item_taxes'][ 'shipping' === $item->get_type() ? "shipping_$item_id" : $item_id ]['total'] ?? array(), 'floatval' );
			if ( $this->is_negative_fee( $item ) || ( ! $answered && ( ! array_filter( $item->get_taxes()['total'], 'floatval' ) || ( $had_tax && ! isset( $snapshot['base_changes']['reclassed'][ $item_id ] ) ) ) ) ) {
				continue;
			}

			$this->forget_order_item_taxed_tax_class( $item );
			$snapshot['answered_taxes'][ spl_object_id( $item ) ] = $answered ? false : $item->get_taxes();
			$snapshot['base_changes']['has_changes']              = $snapshot['base_changes']['has_changes'] || ! $answered || $had_tax;
			if ( ! $answered ) {
				$snapshot['saved_rate_lines'][] = $item->get_name();
			}
		}

		return $snapshot;
	}

	/**
	 * Take the saved rates' tax off the lines TaxJar answered with no tax, when it does not
	 * answer for the order as it is now. A discount fee takes off only the tax of the lines
	 * that keep theirs.
	 *
	 * @param WC_Order $order The order, taxed at the saved or its recorded rates.
	 * @param array    $edits What update_answered_tax_base() gave.
	 */
	private function untax_lines_answered_with_no_tax( WC_Order $order, array $edits ) {
		$fees = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( $this->is_negative_fee( $item ) ) {
				$fees[] = $item;
			} elseif ( $this->is_line_answered_with_no_tax( $order, $item, $edits ) ) {
				$item->set_taxes( false );
			}
		}

		$split = $fees ? $this->split_negative_fees_taxes( $order ) : array();
		foreach ( $fees as $fee ) {
			$fee_taxes = $split[ spl_object_id( $fee ) ] ?? array();
			$fee->set_taxes( $fee_taxes ? array( 'total' => $fee_taxes ) : false );
		}

		$this->rebuild_order_tax_totals( $order, self::get_recorded_tax_rates( $this->snapshot_order_taxes( $order ) ) );
	}

	/**
	 * Whether a line is one TaxJar answered with no tax.
	 *
	 * It is one the order had then, in the same tax class and with the same tax status, whose
	 * price for one item is no higher: some classes are exempt up to a price per item, as
	 * clothing is in New York. None is while the order is taxed in another country, state,
	 * ZIP code or city: another street alone changes nothing.
	 *
	 * @param WC_Order      $order The order, with the changes of this request.
	 * @param WC_Order_Item $item  The line.
	 * @param array         $edits What update_answered_tax_base() gave.
	 * @return bool
	 */
	private function is_line_answered_with_no_tax( WC_Order $order, $item, array $edits ) {
		$now   = self::get_order_item_current_base( $item );
		$base  = self::get_order_item_tax_base( $edits['items'][ $item->get_id() ] ?? $now );
		$moved = self::diff_order_item_tax_base( $base, $now );

		return ! self::costs_more_per_unit( $now, $base )
			&& ! isset( $moved['tax_class'] )
			&& ! isset( $moved['tax_status'] )
			&& ! in_array( (int) $item->get_id(), $edits['added'], true )
			&& ( null === $edits['address'] || $this->order_is_taxed_at( $order, $edits['address'] ) );
	}

	/**
	 * Whether an order is taxed at an address now. Another street, letter case or space
	 * around it is the same one, see is_same_tax_location().
	 *
	 * @param WC_Order $order   The order, with the changes of this request.
	 * @param string[] $address A taxable address tuple, see TAX_BASE_EDITS_META_KEY.
	 * @return bool
	 */
	private function order_is_taxed_at( WC_Order $order, array $address ) {
		$now = $this->filter_order_tax_address( $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $this->get_order_tax_location_type( $order ) ), $order );

		return self::is_same_tax_location( $now, Address::from_taxable_tuple( $address ) );
	}

	/**
	 * Save the order screen's edits of an order. See TAX_BASE_EDITS_META_KEY.
	 *
	 * @param WC_Order $order The order.
	 * @param array    $edits What get_order_tax_base_edits() gives, with the new edits.
	 */
	private function save_order_tax_base_edits( WC_Order $order, array $edits ) {
		$edits['order_id'] = (int) $order->get_id();
		$order->update_meta_data( self::TAX_BASE_EDITS_META_KEY, $edits );
		$order->save_meta_data();
	}

	/**
	 * Whether the order screen's edits of an order are remembered until its next
	 * recalculation: an order that is not locked and has tax to keep, or TaxJar's answer
	 * of no tax. See TAX_BASE_EDITS_META_KEY.
	 *
	 * @param mixed $order The order.
	 * @return bool
	 */
	private function remembers_order_tax_base_edits( $order ) {
		return $order instanceof WC_Order
			&& $order->get_id()
			&& $this->is_enabled()
			&& ! $this->order_tax_is_locked( $order )
			&& ( $order->get_taxes() || $this->order_records_no_tax_charged( $order ) );
	}

	/**
	 * Remember the lines whose amount, quantity, tax class or tax status the order
	 * screen's Save or Update changed, with what each was taxed on. Neither recalculates
	 * the tax. See TAX_BASE_EDITS_META_KEY.
	 *
	 * Also the address the order was taxed at, when a shipping method they changed moved
	 * it: a switch to or from local pickup taxes the order at the store address instead
	 * of the customer's (see get_order_tax_location_type()). Update's own address change
	 * is saved after the lines (see remember_order_screen_address_edit()).
	 *
	 * Not for Recalculate or a line's delete icon: they save the lines and recalculate
	 * the order in the same request.
	 *
	 * Hooked to woocommerce_saved_order_items by init().
	 *
	 * @param mixed $order_id The order whose items were saved.
	 */
	private function remember_order_tax_base_edits( $order_id ) {
		if ( doing_action( 'wp_ajax_woocommerce_calc_line_taxes' ) || doing_action( 'wp_ajax_woocommerce_remove_order_item' ) ) {
			return;
		}

		$order = wc_get_order( absint( $order_id ) );
		if ( ! $this->remembers_order_tax_base_edits( $order ) ) {
			return;
		}

		$edits   = $this->get_order_tax_base_edits( $order );
		$changed = false;
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			$item_id = (int) $item_id;
			// Kept: what the line was taxed on before the first edit.
			if ( isset( $edits['items'][ $item_id ] ) || in_array( $item_id, $edits['added'], true ) || ! isset( $this->order_item_base_before_save[ $item_id ] ) ) {
				continue;
			}

			if ( $this->order_item_tax_base_moved( $item ) ) {
				$edits['items'][ $item_id ] = $this->order_item_base_before_save[ $item_id ];
				$changed                    = true;
			}
		}

		// Kept: the address the tax was calculated at, before the first edit.
		if ( null === $edits['address'] ) {
			$address_before = $this->find_order_tax_address_change( $order );
			if ( null !== $address_before ) {
				$edits['address'] = $address_before->to_taxable_tuple();
				$changed          = true;
			}
		}

		if ( $changed ) {
			$this->save_order_tax_base_edits( $order, $edits );
		}
	}

	/**
	 * Remember the lines the order screen's Add item(s) added to an order that is not
	 * locked. It recalculates nothing. See TAX_BASE_EDITS_META_KEY.
	 *
	 * The order is read again: WooCommerce read the one it passes before it saved the
	 * line edits the form sent with Add item(s) (see remember_order_tax_base_edits()), so
	 * its record is out of date, and saving it would drop those edits.
	 *
	 * Hooked to woocommerce_ajax_order_items_added by init().
	 *
	 * @param mixed $added_items The added items, keyed by item id.
	 * @param mixed $order       The order they were added to.
	 */
	private function remember_order_items_added( $added_items, $order = null ) {
		$order = $order instanceof WC_Order && $order->get_id() ? wc_get_order( $order->get_id() ) : null;
		if ( ! is_array( $added_items ) || ! $this->remembers_order_tax_base_edits( $order ) ) {
			return;
		}

		$edits = $this->get_order_tax_base_edits( $order );
		foreach ( $added_items as $item ) {
			if ( $item instanceof WC_Order_Item && $item->get_id() && (int) $item->get_order_id() === (int) $order->get_id() ) {
				$edits['added'][] = (int) $item->get_id();
			}
		}

		$edits['added'] = array_values( array_unique( $edits['added'] ) );
		$this->save_order_tax_base_edits( $order, $edits );
	}

	/**
	 * Remember the address an order was taxed at when the order screen's Update saved
	 * another one. Update recalculates nothing. See TAX_BASE_EDITS_META_KEY.
	 *
	 * Hooked to woocommerce_process_shop_order_meta by init(), after WooCommerce's order
	 * data box has saved the address.
	 *
	 * @param mixed $order_id The saved order.
	 */
	private function remember_order_screen_address_edit( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $this->remembers_order_tax_base_edits( $order ) ) {
			return;
		}

		$edits = $this->get_order_tax_base_edits( $order );
		// Kept: the address the tax was calculated at, before the first edit.
		if ( null !== $edits['address'] ) {
			return;
		}

		$address_before = $this->find_order_tax_address_change( $order );
		if ( null === $address_before ) {
			return;
		}

		$edits['address'] = $address_before->to_taxable_tuple();
		$this->save_order_tax_base_edits( $order, $edits );
	}

	/**
	 * Forget the order screen's edits of an order once a Recalculate whose lookup got no
	 * answer has read them (see start_unanswered_recalculation()): it taxes what the order
	 * holds now. Saved with the order, which WooCommerce saves once it has totalled it.
	 * See TAX_BASE_EDITS_META_KEY.
	 *
	 * Other calculations keep them unless the tax service answered (see
	 * forget_answered_order_tax_base_edits()): one that asks nothing keeps the tax as it
	 * was, and one whose lookup gets no answer can't see edits made in earlier requests. A
	 * refused Recalculate, or an edit of ORDER_SCREEN_EDIT_ACTIONS, forgets them only when
	 * it keeps the order's tax or names a line with no saved and no recorded rate (see
	 * note_recalculation()).
	 *
	 * Hooked to woocommerce_order_before_calculate_taxes by init(), after
	 * start_unanswered_recalculation().
	 *
	 * @param array                   $args  Args passed to calculate_taxes(). Unused.
	 * @param WC_Abstract_Order|mixed $order The order whose taxes are calculated.
	 */
	private function forget_order_tax_base_edits( $args, $order ) {
		if ( $order instanceof WC_Order && $order->get_id() && isset( $this->unanswered_recalculations[ (int) $order->get_id() ] ) && empty( $this->unanswered_recalculation_snapshots[ (int) $order->get_id() ]['only_if_kept'] ) && $order->meta_exists( self::TAX_BASE_EDITS_META_KEY ) ) {
			$order->delete_meta_data( self::TAX_BASE_EDITS_META_KEY );
		}
	}

	/**
	 * Forget the order screen's edits of an order once the tax service answered for it:
	 * every line is taxed from the answer. Saved with the order, which WooCommerce saves
	 * once it has totalled it. See TAX_BASE_EDITS_META_KEY.
	 *
	 * Hooked to woocommerce_order_after_calculate_totals by init(), after
	 * restore_order_taxes_after_recalculation(), which looks up a REST or app edit.
	 *
	 * @param bool                    $and_taxes Whether taxes were recalculated. Unused.
	 * @param WC_Abstract_Order|mixed $order     The order whose totals were recalculated.
	 */
	private function forget_answered_order_tax_base_edits( $and_taxes, $order ) {
		if ( $order instanceof WC_Order && $order->get_id() && $order->meta_exists( self::TAX_BASE_EDITS_META_KEY ) && $this->order_was_answered( $order ) && ! isset( $this->orders_unanswered_in_request[ (int) $order->get_id() ] ) ) {
			$order->delete_meta_data( self::TAX_BASE_EDITS_META_KEY );
		}
	}

	/**
	 * Forget the order screen's edits of an order once it is paid or shipped: its tax is
	 * what was charged and is not calculated again (see order_tax_is_locked()).
	 *
	 * Hooked to woocommerce_before_order_object_save by init(), so the save that records
	 * the payment takes them off.
	 *
	 * @param WC_Order|mixed $order The order about to be saved.
	 */
	private function forget_locked_order_tax_base_edits( $order ) {
		if ( $order instanceof WC_Order && $order->get_id() && $order->meta_exists( self::TAX_BASE_EDITS_META_KEY ) && $this->order_tax_is_locked( $order ) ) {
			$order->delete_meta_data( self::TAX_BASE_EDITS_META_KEY );
			$this->update_no_tax_charged( $order, false );
		}
	}

	/**
	 * Finish a Recalculate, with one note: the lines it moved to their product's tax
	 * class (see move_recalculated_lines_to_product_tax_class()), then, when its lookup
	 * got no answer, what that did to the tax.
	 *
	 * After a lookup that got no answer the order is marked, so its next recalculation
	 * and its payment page ask again. When WooCommerce left it with no tax because no
	 * saved rate applied (see order_got_no_tax()):
	 *
	 * - An order that had tax keeps it, as a REST or app edit does (see
	 *   restore_order_taxes_after_recalculation()), and a note says the tax could not be
	 *   looked up (decision D-1 on WOOTAX-436). See keep_tax_after_unanswered_recalculation().
	 *   A moved line is taxed at the order's recorded rates of its new class, or else at the
	 *   store's saved rates of it, or gets none and the note names it: the rates of its old
	 *   class are not lent to it.
	 * - An order TaxJar answered with no tax, unchanged since (see keeps_answered_no_tax()),
	 *   stays at no tax with no note: the $0 is TaxJar's answer, not the outage's
	 *   (decision D-6 on services#3083).
	 * - Any other order gets no tax and a note that says why (see get_untaxed_order_note()).
	 *
	 * An order that had tax also keeps it when only some of its lines lost theirs, because
	 * only some tax classes have saved rates (see find_lines_without_saved_rate()). Not at
	 * a new address: the saved rates are right for it, and the order's are not.
	 *
	 * When WooCommerce's result stands and the order still has tax, the note names a product
	 * that got none because its new class, or the new address, has no saved rate, and any
	 * line with no saved rate and no rate recorded on the order, unless the order shows its
	 * class is taxed at 0%. Not a fee or shipping that lost its tax at a new address.
	 *
	 * After a refusal (400 or 404), or an order screen edit that asks nothing (see
	 * ORDER_SCREEN_EDIT_ACTIONS), the order is noted and marked in the same way, but only
	 * when a line lost its tax or has no rate at all. Otherwise WooCommerce's result stands,
	 * with an earlier mark, and its $0 can be right. A refusal at a new address does not
	 * name the products that got no tax.
	 *
	 * See calculate_backend_totals().
	 *
	 * Hooked to woocommerce_order_after_calculate_totals by init().
	 *
	 * @param bool                    $and_taxes Whether taxes were recalculated. Unused: Recalculate passes false.
	 * @param WC_Abstract_Order|mixed $order     The order whose totals were recalculated.
	 */
	private function note_recalculation( $and_taxes, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_id = (int) $order->get_id();
		$notes    = $this->recalculate_tax_class_notes[ $order_id ] ?? array();
		$untaxed  = false;
		unset( $this->recalculate_tax_class_notes[ $order_id ] );

		if ( 'calculating' === ( $this->unanswered_recalculations[ $order_id ] ?? null ) ) {
			$snapshot = $this->unanswered_recalculation_snapshots[ $order_id ] ?? null;
			unset( $this->unanswered_recalculations[ $order_id ], $this->unanswered_recalculation_snapshots[ $order_id ], $this->order_items_added_since_tax[ $order_id ] );

			// Read before the mark below: a kept tax is noted once per outage.
			$was_unanswered = $this->order_records_unanswered_lookup( $order );

			// Its tax came from the saved rates, was kept, or is none: the next recalculation
			// asks again.
			$only_if_kept = ! empty( $snapshot['only_if_kept'] );
			if ( ! $only_if_kept ) {
				$this->mark_unanswered_lookup( $order );
			}

			$has_tax    = ! $this->order_got_no_tax( $order );
			$can_keep   = ! empty( $snapshot['tax_lines'] ) && isset( $snapshot['base_changes'] );
			$lines      = $can_keep && ( $has_tax || $only_if_kept ) ? $this->find_lines_without_saved_rate( $order, $snapshot, $only_if_kept ? array() : $notes ) : array();
			$lost_lines = $lines['lost'] ?? array();

			// After a refusal or an edit, $0 can be the right tax: not when a recorded rate
			// taxes a line, or when the order does not record its rates.
			$lost_all = ! $has_tax && ( ! $only_if_kept || $lost_lines || ! $this->snapshot_records_tax_rates( $snapshot ) );

			if ( $can_keep && ( $lost_all || ( $has_tax && $lost_lines && null === $snapshot['address_before'] ) ) ) {
				// The order had tax and keeps it. Its note starts with the moved lines.
				$this->keep_tax_after_unanswered_recalculation( $order, $snapshot, $was_unanswered, $notes );
				return;
			}

			if ( $has_tax || $only_if_kept ) {
				// Not an order that lost its tax, so it gets no untaxed-order note: say which
				// line got none, because no saved rate applies.
				foreach ( $only_if_kept ? array() : array_keys( $notes + $lost_lines ) as $item_id ) {
					$item = $order->get_item( $item_id );
					if ( $item instanceof WC_Order_Item_Product && $this->item_got_no_saved_rate( $item ) ) {
						$notes[ $item_id ] = trim(
							( $notes[ $item_id ] ?? '' ) . ' ' . sprintf(
								/* translators: 1: product name, 2: tax class, such as "Clothing 20010". */
								__( '%1$s got no tax, because the sales tax service did not answer and the store has no saved %2$s tax rates for the order\'s address.', 'woocommerce-services' ),
								wp_strip_all_tags( $item->get_name() ),
								$this->get_tax_class_label( $item->get_tax_class() )
							)
						);
					}
				}
				if ( $only_if_kept && $lost_lines ) {
					$notes[] = $this->get_failed_order_tax_lookup_note( false );
					$this->mark_unanswered_lookup( $order );
				}
				if ( ! empty( $lines['untaxed'] ) ) {
					$notes[] = $this->get_unrated_lines_note( $lines['untaxed'] );
					$this->mark_unanswered_lookup( $order );
					// Named once: the other lines are taxed as the order is now.
					$order->delete_meta_data( self::TAX_BASE_EDITS_META_KEY );
					if ( $this->is_order_screen_edit( $order ) ) {
						$this->forget_order_tax_edit( $order );
					}
				}
			} elseif ( ! $this->keeps_answered_no_tax( $order, (array) $snapshot ) ) {
				$untaxed = ! $this->untaxed_order_is_noted( $order );
			}//end if
			if ( $untaxed ) {
				$notes[] = $this->get_untaxed_order_note();
			}
		}//end if

		if ( $notes ) {
			$this->add_order_tax_note( $order, implode( ' ', $notes ) );
		}

		if ( $untaxed ) {
			$this->record_untaxed_order( $order );
		}
	}

	/**
	 * The lines of an order that got no tax because no saved rate applied in their tax
	 * class, although the order's recorded rates tax them, also before a full discount.
	 *
	 * Not a line that had no tax before, which TaxJar answered with none, nor one an
	 * unanswered Recalculate moved to another class: its own note says so. Nor shipping
	 * when a saved rate that leaves shipping out applies to its class.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $snapshot Its taxes before, with base_changes.
	 * @param array    $moved    The lines an unanswered Recalculate moved to another class, keyed by item id.
	 * @return array {
	 *   @type string[] $lost    Names of the lines the order has recorded rates for, by item id.
	 *   @type string[] $untaxed Names of new or changed lines it has no recorded rate for. Not a
	 *                           product whose class TaxJar taxes at 0%.
	 * }
	 */
	private function find_lines_without_saved_rate( WC_Order $order, array $snapshot, array $moved ) {
		$lines = array(
			'lost'    => array(),
			'untaxed' => array(),
		);
		if ( $this->order_is_vat_exempt( $order ) ) {
			return $lines;
		}

		$plan = $this->plan_reapplied_order_taxes( $order, $snapshot );
		foreach ( $plan['items'] as $planned ) {
			$item = $planned['item'];
			if ( isset( $moved[ $item->get_id() ] ) || ! $this->item_got_no_saved_rate( $item, true ) ) {
				continue;
			}

			$shipping_class = 'shipping' === $item->get_type() ? get_option( 'woocommerce_shipping_tax_class' ) : null;
			if ( null !== $shipping_class && WC_Tax::find_rates( array_merge( $order->get_taxable_location(), array( 'tax_class' => 'inherit' === $shipping_class ? '' : $shipping_class ) ) ) ) {
				continue;
			}

			if ( is_array( $planned['taxes'] ) && ( array_filter( array_map( 'floatval', $planned['taxes']['total'] ?? array() ) ) || array_filter( array_map( 'floatval', $planned['taxes']['subtotal'] ?? array() ) ) ) ) {
				$lines['lost'][ $item->get_id() ] = $item->get_name();
			} elseif ( isset( $plan['untaxed'][ spl_object_id( $item ) ] ) && $this->item_got_no_saved_rate( $item ) ) {
				$lines['untaxed'][] = $item->get_name();
			}
		}

		return $lines;
	}

	/**
	 * Whether the order shows that TaxJar taxes a product's class at 0%, which saves no rate:
	 * another product in the class had an amount and no tax. Only for an order screen edit
	 * that asked nothing, on an order that is not marked: otherwise the $0 can be missing tax.
	 *
	 * Some classes are exempt up to a price, as clothing is in New York, so the other product
	 * must cost at least as much per unit (see costs_more_per_unit()).
	 *
	 * @param WC_Order      $order    The recalculated order.
	 * @param array         $snapshot Its taxes before, with base_changes and lookup.
	 * @param WC_Order_Item $item     The item that got no tax.
	 * @return bool
	 */
	private function class_was_answered_with_no_tax( WC_Order $order, array $snapshot, WC_Order_Item $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || 'not_asked' !== ( $snapshot['lookup'] ?? null ) || $this->order_records_unanswered_lookup( $order ) ) {
			return false;
		}

		$now = self::get_order_item_current_base( $item );
		foreach ( $order->get_items() as $item_id => $other ) {
			if ( ! in_array( (int) $item_id, $snapshot['base_changes']['known_ids'], true ) || isset( $snapshot['base_changes']['reclassed'][ (int) $item_id ] ) || 'taxable' !== $other->get_tax_status() || $other->get_tax_class() !== $item->get_tax_class() ) {
				continue;
			}

			$base = $this->get_order_item_saved_base( $other );
			if ( 0.0 >= $base['total'] || 0.0 >= $base['quantity'] || array_filter( array_map( 'floatval', $snapshot['item_taxes'][ $item_id ]['total'] ?? array() ) ) ) {
				continue;
			}

			if ( ! self::costs_more_per_unit( $now, $base ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one unit of a line costs more than one unit of another, or of the same line
	 * before.
	 *
	 * WooCommerce stores a line's total, which can be rounded by up to half of the smallest
	 * currency unit. A difference that such rounding of the two totals explains does not
	 * count. A line without a quantity, as a fee or shipping, counts as one unit.
	 *
	 * @param array $now  What get_order_item_tax_base() gives for the line.
	 * @param array $base What it gives for the line to compare with.
	 * @return bool
	 */
	private static function costs_more_per_unit( array $now, array $base ) {
		$quantity      = $now['quantity'] ? $now['quantity'] : 1.0;
		$base_quantity = $base['quantity'] ? $base['quantity'] : 1.0;
		$rounding      = 0.5 * 10 ** -wc_get_price_decimals();

		// The unit prices, each multiplied by both quantities, as the roundings are.
		$dearer_by = $now['total'] * $base_quantity - $base['total'] * $quantity;

		return 0.0 >= round( $rounding * ( $quantity + $base_quantity ) - $dearer_by, WC_ROUNDING_PRECISION );
	}

	/**
	 * The note for lines that got no tax because the order records no rate for them.
	 *
	 * @param string[] $names Line names.
	 * @return string
	 */
	private function get_unrated_lines_note( array $names ) {
		return sprintf(
			/* translators: %s: comma-separated names of order items. */
			__( 'No tax was added for %s, because the order has no recorded tax rate for it. Check the tax on this order.', 'woocommerce-services' ),
			implode( ', ', array_map( 'wp_strip_all_tags', $names ) )
		);
	}

	/**
	 * Whether an order's $0 tax after a lookup that got no answer is still TaxJar's own
	 * answer: TaxJar answered the order with no tax (see order_records_no_tax_charged()),
	 * and the edit changed nothing its tax is based on, not an item or amount (see
	 * find_order_tax_base_changes()) nor the address. Such an order is not one that got
	 * no tax because the tax service did not answer (decision D-6 on services#3083). An
	 * item added or changed since did get no tax because of it.
	 *
	 * A REST or app edit can't see what the order screen's Add item(s), Save and Update
	 * changed in earlier requests (Recalculate adds it to base_changes): an order with
	 * such changes still in place (the snapshot's unseen_edits, see
	 * has_order_tax_base_edits()) is not unchanged.
	 *
	 * @param WC_Order $order    The order.
	 * @param array    $snapshot Its snapshot, with base_changes and address_before.
	 * @return bool
	 */
	private function keeps_answered_no_tax( WC_Order $order, array $snapshot ) {
		return $this->order_records_no_tax_charged( $order )
			&& isset( $snapshot['base_changes'] )
			&& empty( $snapshot['base_changes']['has_changes'] )
			&& null === ( $snapshot['address_before'] ?? null )
			&& empty( $snapshot['unseen_edits'] );
	}

	/**
	 * Whether the order screen's Add item(s), Save or Update left an order different from
	 * what its tax was last calculated on. See TAX_BASE_EDITS_META_KEY.
	 *
	 * Counted as Recalculate counts them (see start_unanswered_recalculation()): a line
	 * Add item(s) added while it is still on the order, a line Save or Update changed
	 * while its amount, tax class or tax status differs from what it was taxed on, and
	 * the address while the order's differs from the one it was taxed at. An edit taken
	 * back since, such as a line saved at another amount and then back, a line added and
	 * deleted, or the address changed and changed back, changed nothing.
	 *
	 * @param WC_Order $order The order, with the changes of this request.
	 * @param array    $edits What get_answered_tax_base() gives for it.
	 * @return bool
	 */
	private function has_order_tax_base_edits( WC_Order $order, array $edits ) {
		if ( ! $edits['items'] && ! $edits['added'] && null === $edits['address'] ) {
			return false;
		}

		$items = $order->get_items( array( 'line_item', 'fee', 'shipping' ) );
		foreach ( $edits['added'] as $item_id ) {
			if ( isset( $items[ $item_id ] ) ) {
				return true;
			}
		}

		foreach ( $edits['items'] as $item_id => $base ) {
			if ( isset( $items[ (int) $item_id ] ) && self::diff_order_item_tax_base( self::get_order_item_tax_base( $base ), self::get_order_item_current_base( $items[ (int) $item_id ] ) ) ) {
				return true;
			}
		}

		return null !== $edits['address'] && ! $this->order_is_taxed_at( $order, $edits['address'] );
	}

	/**
	 * Keep the tax an unpaid order had when Recalculate's lookup got no answer and no
	 * saved rate applied, and write one note about it.
	 *
	 * The same as a REST or app edit whose lookup got no answer (see
	 * restore_order_taxes_after_recalculation()): with nothing taxable changed, the tax is
	 * put back exactly; with an amount, line or tax class changed, the order's recorded
	 * rates are applied to the changes (see reapply_order_tax_rates()); an order that does
	 * not record its rates gets its tax back and a note that it was not updated. The note
	 * says the tax could not be looked up, and that it was kept or what the recorded rates
	 * moved it to, or, for a new address, that it could not be updated for that address.
	 *
	 * Changes include those Add item(s), Save and Update made in earlier requests since
	 * the tax was last calculated (see TAX_BASE_EDITS_META_KEY), so the kept tax follows
	 * what the order holds now. A line Recalculate moved to its product's tax class is
	 * one of them: it is taxed at the order's recorded rates of its new class, or else at
	 * the store's saved rates of it, or gets none and the note names it (see
	 * plan_reapplied_order_taxes()). A Recalculate that
	 * changes nothing while the order is still marked from an earlier one that kept its
	 * tax adds no second note.
	 *
	 * An order screen edit that asked nothing does not say the lookup failed, and says
	 * nothing when the tax did not change.
	 *
	 * @param WC_Order $order          The recalculated order.
	 * @param array    $snapshot       Its taxes before Recalculate, with address_before and base_changes.
	 * @param bool     $was_unanswered Whether the order's last lookup before this Recalculate got no answer too.
	 * @param string[] $notes          What the note says first: the lines Recalculate moved to their
	 *                                 product's tax class (see note_recalculation()).
	 */
	private function keep_tax_after_unanswered_recalculation( WC_Order $order, array $snapshot, $was_unanswered = false, array $notes = array() ) {
		$asked     = 'not_asked' !== $snapshot['lookup'];
		$reapplied = null;
		$notes     = array_values( $notes );
		$moved     = (bool) $notes;
		$changed   = ! empty( $snapshot['base_changes']['has_changes'] ) || null !== $snapshot['address_before'];

		if ( empty( $snapshot['base_changes']['has_changes'] ) ) {
			$this->restore_order_taxes( $order, $snapshot );
		} elseif ( ! $this->snapshot_records_tax_rates( $snapshot ) ) {
			$this->restore_order_taxes( $order, $snapshot );
			$notes[] = __( 'Tax was not updated after this order changed, because the order does not record the tax rates it was placed with. Check the tax on this order.', 'woocommerce-services' );
		} else {
			$reapplied = $this->reapply_order_tax_rates( $order, $snapshot );
		}

		if ( null !== $snapshot['address_before'] ) {
			$notes[] = $this->get_failed_order_tax_update_note( $order, false, $reapplied );
		} elseif ( $asked && ( null === $reapplied ? ! $changed : ! $reapplied['moved'] ) ) {
			$notes[] = __( 'Tax could not be calculated for this order, because the tax service did not answer or did not accept the order\'s address. The tax this order already had was kept. Check the order\'s address and its tax.', 'woocommerce-services' );
		} else {
			$notes[] = $asked ? $this->get_failed_order_tax_lookup_note( false ) : '';
			if ( null !== $reapplied && $reapplied['moved'] ) {
				$notes[] = sprintf(
					/* translators: 1: tax before the order changed, 2: tax after. */
					__( 'Tax updated from %1$s to %2$s because the order changed. The tax rates already saved on the order were used.', 'woocommerce-services' ),
					wc_price( $reapplied['old_tax'], array( 'currency' => $order->get_currency() ) ),
					wc_price( $reapplied['new_tax'], array( 'currency' => $order->get_currency() ) )
				);
				if ( $reapplied['saved'] ) {
					$notes[] = sprintf(
						/* translators: %s: comma-separated names of order items. */
						__( 'The store\'s saved tax rates were used for %s, because the order has no recorded tax rate for it.', 'woocommerce-services' ),
						implode( ', ', array_map( 'wp_strip_all_tags', $reapplied['saved'] ) )
					);
				}
			}
		}//end if

		if ( ! empty( $reapplied['untaxed'] ) ) {
			$notes[] = $this->get_unrated_lines_note( $reapplied['untaxed'] );
		}

		// Nothing changed since an earlier Recalculate in this outage noted the kept tax.
		$noted = (string) $order->get_id() === (string) $order->get_meta( self::KEPT_TAX_NOTED_META_KEY );
		if ( $asked || $changed ) {
			$this->mark_unanswered_lookup( $order );
		}
		$order->delete_meta_data( self::TAX_BASE_EDITS_META_KEY );
		$this->update_no_tax_charged( $order, false );

		$notes = array_filter( $notes );
		if ( $notes && ( $moved || ! ( $was_unanswered && $noted && ! $changed ) ) ) {
			$this->add_order_tax_note( $order, implode( ' ', $notes ) );
		}
		if ( $asked ) {
			// Saved with the order, which WooCommerce saves once it has totalled it.
			$order->update_meta_data( self::KEPT_TAX_NOTED_META_KEY, (string) $order->get_id() );
		} elseif ( $changed ) {
			// The next lookup that fails is the first one for the order as it is now.
			$order->delete_meta_data( self::KEPT_TAX_NOTED_META_KEY );
		}

		if ( $this->is_order_screen_edit( $order ) ) {
			// Applying a coupon calculates twice. The next calculation in this request compares with the order as it is now.
			$this->forget_order_tax_edit( $order );
		}

		// The note says what the recorded rates moved the tax to: a later "Tax
		// recalculated" note starts from it.
		if ( null !== $reapplied && $reapplied['moved'] ) {
			$this->restart_tax_before_saved_rates( $order );
		}
	}

	/**
	 * The address an order was taxed at, when Recalculate taxes it at another one.
	 *
	 * Recalculate taxes the order at the address in the form, which the merchant may
	 * have changed without saving the order, or saved with Update after the order was
	 * taxed (see remember_order_screen_address_edit()). Save or Update can also have
	 * moved the order to or from the store address by switching it to or from local
	 * pickup (see remember_order_tax_base_edits()). Compared on country, state, ZIP code
	 * and city, as WooCommerce's rate table reads them; the street is not compared.
	 *
	 * @param WC_Order   $order    The order, as saved.
	 * @param array      $address  The address Recalculate asked TaxJar about, in the `to_*` shape.
	 * @param array|null $taxed_at The taxable address tuple the order was taxed at, when Save or
	 *                             Update moved it since. Default: the order's saved address.
	 * @return Address|null The address the order was taxed at, or null when Recalculate taxes the order there.
	 */
	private function find_recalculated_address_change( WC_Order $order, $address, $taxed_at = null ) {
		$saved  = is_array( $taxed_at )
			? Address::from_taxable_tuple( $taxed_at )
			: $this->filter_order_tax_address( $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $this->get_order_tax_location_type( $order ) ), $order );
		$posted = $this->filter_order_tax_address( Address::from_options( is_array( $address ) ? $address : array() ), $order );

		return self::is_same_tax_location( $saved, $posted ) ? null : $saved;
	}

	/**
	 * Whether WooCommerce's rate table reads two addresses as the same location.
	 *
	 * @param Address $first  An address.
	 * @param Address $second Another one.
	 * @return bool
	 */
	private static function is_same_tax_location( Address $first, Address $second ) {
		$fields = static function ( Address $taxed ) {
			return array(
				wc_strtoupper( $taxed->country() ),
				wc_strtoupper( $taxed->state() ),
				wc_normalize_postcode( $taxed->postcode() ),
				wc_strtoupper( trim( $taxed->city() ) ),
			);
		};

		return $fields( $first ) === $fields( $second );
	}

	/**
	 * Whether the order screen's form taxes an order at an address it is not saved with.
	 *
	 * Reads the posted fields, not the location WooCommerce taxes: a coupon is calculated
	 * at the saved address and at the posted one, and Add item(s) filters
	 * woocommerce_order_get_tax_location to the posted one.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function form_has_unsaved_address( WC_Order $order ) {
		if ( ! isset( $_POST['country'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's handler verified the nonce and capability.
			return false;
		}

		$type   = $this->get_order_tax_location_type( $order );
		$form   = Address::from_post_request();
		$posted = array(
			'country'  => $form->country(),
			'state'    => $form->state(),
			'postcode' => $form->postcode(),
			'city'     => $form->city(),
		);

		return ! self::is_same_tax_location( $this->get_order_tax_address( $posted, $posted, $type ), $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $type ) );
	}

	/**
	 * Whether WooCommerce takes an order's tax off because it is VAT exempt.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_is_vat_exempt( WC_Order $order ) {
		/**
		 * Filters whether an order is VAT exempt. A WooCommerce core filter, applied here
		 * with the same arguments WC_Abstract_Order::calculate_taxes() passes.
		 *
		 * @since 3.7.8 Applied by this plugin here.
		 *
		 * @param bool     $is_vat_exempt Whether the order is VAT exempt.
		 * @param WC_Order $order         The order.
		 */
		return (bool) apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
	}

	/**
	 * Whether an order has no tax although something on it could be taxed.
	 *
	 * After a lookup that got no answer, WooCommerce taxes the order from the store's
	 * saved rates. This is how it ended when none applied. An order with nothing taxable
	 * on it, or with only free lines, is not one, nor one whose only taxable lines are in
	 * the Zero rate class or got a saved 0% rate (see item_got_no_saved_rate()). Nor is a
	 * VAT exempt order: WooCommerce takes its tax off whatever the rates are.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_got_no_tax( WC_Order $order ) {
		if ( 0.0 !== (float) $order->get_total_tax() ) {
			return false;
		}

		if ( $this->order_is_vat_exempt( $order ) ) {
			return false;
		}

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( $this->item_got_no_saved_rate( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an order line could be taxed but no saved rate applied to it.
	 *
	 * Not a line in the built-in Zero rate class: the store charges it no tax whatever
	 * the address. Nor a line a saved rate applied to, even at 0%: WooCommerce keeps
	 * that rate on the line with no tax, and the store has a rate for the address.
	 *
	 * @param WC_Order_Item $item       The order line.
	 * @param bool          $discounted Whether a product line a coupon took down to $0 counts too.
	 * @return bool
	 */
	private function item_got_no_saved_rate( WC_Order_Item $item, $discounted = false ) {
		$amount = $discounted && $item instanceof WC_Order_Item_Product ? $item->get_subtotal() : $item->get_total();
		if ( 'taxable' !== $item->get_tax_status() || 0.0 >= (float) $amount || 'zero-rate' === sanitize_title( (string) $item->get_tax_class() ) ) {
			return false;
		}

		$taxes = is_callable( array( $item, 'get_taxes' ) ) ? $item->get_taxes() : array();

		return empty( $taxes['total'] );
	}

	/**
	 * The note for an order that got no tax because the tax service did not answer.
	 *
	 * @return string
	 */
	private function get_untaxed_order_note() {
		return __( 'Sales tax could not be calculated for this order, because the sales tax service did not answer and the store has no saved tax rates for the order\'s address.', 'woocommerce-services' );
	}

	/**
	 * Add the note to an order that got no tax because the tax service did not answer, and list it in the admin notice.
	 *
	 * Once per order, until the order gets tax (see untaxed_order_is_noted()). A checkout
	 * draft gets neither (see add_order_tax_note() and record_untaxed_order()): the order
	 * placed from it is noted.
	 *
	 * @param WC_Order $order The order.
	 */
	private function note_untaxed_order( WC_Order $order ) {
		if ( $this->untaxed_order_is_noted( $order ) ) {
			return;
		}

		$this->add_order_tax_note( $order, $this->get_untaxed_order_note() );
		$this->record_untaxed_order( $order );
	}

	/**
	 * Whether the order already has the note that it got no tax because the tax service did not answer.
	 *
	 * In this request, or in an earlier one: WooCommerce resumes a pending or failed order
	 * for the same cart at checkout, and the Store API retries one, so the same order
	 * is placed again.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function untaxed_order_is_noted( WC_Order $order ) {
		$order_id = (int) $order->get_id();

		return isset( $this->untaxed_orders_noted[ $order_id ] ) || ( 0 !== $order_id && (int) $order->get_meta( self::UNTAXED_ORDER_NOTED_META ) === $order_id );
	}

	/**
	 * Mark an order that got no tax because the tax service did not answer as noted, and list it in the admin notice.
	 *
	 * @param WC_Order $order The order.
	 */
	private function record_untaxed_order( WC_Order $order ) {
		if ( 'checkout-draft' === $order->get_status() ) {
			return;
		}

		$this->untaxed_orders_noted[ (int) $order->get_id() ] = true;
		// Saved now: a checkout does not save the order again after it is placed.
		$order->update_meta_data( self::UNTAXED_ORDER_NOTED_META, (string) $order->get_id() );
		$order->save_meta_data();

		if ( null !== $this->untaxed_orders_notice ) {
			$this->untaxed_orders_notice->record( $order );
		}
	}

	/**
	 * Take the mark of record_untaxed_order() off an order that now has tax, and the order off the admin notice.
	 *
	 * The note is then about the past, and a later outage that leaves the order with no
	 * tax again notes it again.
	 *
	 * Hooked to woocommerce_before_order_object_save and, for a subscription,
	 * woocommerce_before_subscription_object_save by init(), so the save that gives the
	 * order its tax also takes the mark off.
	 *
	 * @param WC_Order|mixed $order The order about to be saved.
	 */
	private function forget_untaxed_order_noted( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_id() || 0.0 === (float) $order->get_total_tax() ) {
			return;
		}

		$mark = (string) $order->get_meta( self::UNTAXED_ORDER_NOTED_META );
		if ( '' === $mark ) {
			return;
		}

		$order->delete_meta_data( self::UNTAXED_ORDER_NOTED_META );
		unset( $this->untaxed_orders_noted[ (int) $order->get_id() ] );

		// A mark copied from another order leaves that order on the notice.
		if ( (int) $mark === (int) $order->get_id() && null !== $this->untaxed_orders_notice ) {
			$this->untaxed_orders_notice->forget( (int) $order->get_id() );
		}
	}

	/**
	 * What an edit of a locked order changed, for its note.
	 *
	 * Read before WooCommerce recalculates the order: the recalculation saves the order
	 * and its items, which clears what this compares against.
	 *
	 * @param WC_Order $order    The order about to be recalculated.
	 * @param array    $snapshot Snapshot with base_changes and address_before.
	 * @return array {
	 *   @type string[]     $changes      One sentence per change to an item.
	 *   @type float        $items_before Line items' total before the edit.
	 *   @type float        $items_after  Line items' total after it.
	 *   @type array|null   $charged_rate What summarize_order_tax_rate() gives for the tax charged.
	 *   @type Address|null $address_new  The address the order is taxed at now, when it changed.
	 *   @type string       $address_type 'shipping' or 'billing' when the order is taxed on that address both
	 *                                    before and after the edit, '' otherwise (as for local pickup).
	 * }
	 */
	private function describe_order_tax_edit( $order, array $snapshot ) {
		$currency     = array( 'currency' => $order->get_currency() );
		$changes      = array();
		$items_before = 0.0;
		$items_after  = 0.0;
		$charged      = array();
		$known_ids    = $snapshot['base_changes']['known_ids'];

		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_id => $item ) {
			$type      = $item->get_type();
			$name      = wp_strip_all_tags( $item->get_name() );
			$is_known  = in_array( (int) $item_id, $known_ids, true );
			$total_now = (float) $item->get_total();

			if ( 'line_item' === $type ) {
				$items_after += $total_now;
			}

			if ( ! $is_known ) {
				/* translators: %s: name of an order item, such as a product, fee or shipping method. */
				$changes[] = sprintf( __( '%s added.', 'woocommerce-services' ), $name );
				continue;
			}

			$before        = $this->get_order_item_saved_base( $item );
			$name_before   = null === $before['name'] || '' === $before['name'] ? $name : wp_strip_all_tags( $before['name'] );
			$key           = 'shipping' === $type ? 'shipping_' . $item_id : $item_id;
			$changes_until = count( $changes );

			if ( 'line_item' === $type ) {
				$items_before += (float) $before['total'];
			}
			$charged[] = array(
				'total' => (float) $before['total'],
				'taxes' => $snapshot['item_taxes'][ $key ]['total'] ?? array(),
			);

			if ( $this->order_item_product_switched( $item ) ) {
				/* translators: 1: product the order line was for, 2: product it is for now. */
				$changes[] = sprintf( __( '%1$s changed to %2$s.', 'woocommerce-services' ), $name_before, $name );
				continue;
			}

			if ( 'line_item' === $type && null !== $before['quantity'] && abs( (float) $before['quantity'] - (float) $item->get_quantity() ) > 0.000001 ) {
				/* translators: 1: product name, 2: quantity before the change, 3: quantity after. */
				$changes[] = sprintf( __( '%1$s quantity changed from %2$s to %3$s.', 'woocommerce-services' ), $name, wc_format_decimal( $before['quantity'] ), wc_format_decimal( $item->get_quantity() ) );
			} elseif ( null !== $before['total'] && abs( (float) $before['total'] - $total_now ) > 0.000001 ) {
				$changes[] = 'line_item' === $type
					/* translators: 1: product name, 2: line total before the change, 3: line total after. */
					? sprintf( __( '%1$s price changed from %2$s to %3$s.', 'woocommerce-services' ), $name, wc_price( $before['total'], $currency ), wc_price( $total_now, $currency ) )
					/* translators: 1: fee or shipping method name, 2: amount before the change, 3: amount after. */
					: sprintf( __( '%1$s changed from %2$s to %3$s.', 'woocommerce-services' ), $name, wc_price( $before['total'], $currency ), wc_price( $total_now, $currency ) );
			}

			if ( 'shipping' !== $type && null !== $before['tax_class'] && (string) $before['tax_class'] !== (string) $item->get_tax_class() ) {
				/* translators: 1: order item name, 2: tax class before the change, 3: tax class after. */
				$changes[] = sprintf( __( '%1$s tax class changed from %2$s to %3$s.', 'woocommerce-services' ), $name, $this->get_tax_class_label( $before['tax_class'] ), $this->get_tax_class_label( $item->get_tax_class() ) );
			}

			if ( 'fee' === $type && null !== $before['tax_status'] && (string) $before['tax_status'] !== (string) $item->get_tax_status() ) {
				/* translators: 1: fee name, 2: tax status before the change, such as "taxable", 3: tax status after. */
				$changes[] = sprintf( __( '%1$s changed from %2$s to %3$s.', 'woocommerce-services' ), $name, $this->get_tax_status_label( $before['tax_status'] ), $this->get_tax_status_label( $item->get_tax_status() ) );
			}

			// Nothing the tax is based on changed, but the line's tax did: it was typed on the
			// order screen. The screen scales a line's tax with its quantity and price itself,
			// so a line whose amount changed is described by that change instead.
			$charged_taxes = (array) ( $snapshot['item_taxes'][ $key ] ?? array() );
			$taxes_now     = (array) $item->get_taxes();
			if ( count( $changes ) === $changes_until && $this->order_item_tax_typed( $charged_taxes, $taxes_now ) ) {
				$changes[] = sprintf(
					/* translators: 1: order item name, 2: the item's tax as charged, 3: the tax typed for it. */
					__( '%1$s tax changed from %2$s to %3$s.', 'woocommerce-services' ),
					$name,
					wc_price( array_sum( array_map( 'floatval', (array) ( $charged_taxes['total'] ?? array() ) ) ), $currency ),
					wc_price( array_sum( array_map( 'floatval', (array) ( $taxes_now['total'] ?? array() ) ) ), $currency )
				);
			}
		}//end foreach

		foreach ( $snapshot['base_changes']['removed_items'] as $item ) {
			if ( 'line_item' === $item->get_type() ) {
				$items_before += (float) $item->get_total();
			}
			$taxes     = $item->get_taxes();
			$charged[] = array(
				'total' => (float) $item->get_total(),
				'taxes' => $taxes['total'] ?? array(),
			);
			/* translators: %s: name of an order item, such as a product, fee or shipping method. */
			$changes[] = sprintf( __( '%s removed.', 'woocommerce-services' ), wp_strip_all_tags( $item->get_name() ) );
		}

		return array_merge(
			array(
				'changes'      => $changes,
				'items_before' => $items_before,
				'items_after'  => $items_after,
				'charged_rate' => $this->summarize_order_tax_rate( $charged, $snapshot['tax_lines'] ),
				'address_new'  => null,
				'address_type' => '',
			),
			null !== $snapshot['address_before'] ? $this->describe_order_tax_address( $order ) : array()
		);
	}

	/**
	 * The address part of describe_order_tax_edit(), for an order whose taxed address changed.
	 *
	 * @param WC_Order $order The order, with its new address.
	 * @return array 'address_new' and 'address_type', see describe_order_tax_edit().
	 */
	private function describe_order_tax_address( $order ) {
		$type_now    = $this->get_order_tax_location_type( $order );
		$type_before = $this->get_order_tax_location_type( $order, $this->get_order_shipping_method_ids_before( $order ) );

		return array(
			'address_new'  => $this->filter_order_tax_address( $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $type_now ), $order ),
			'address_type' => $type_now === $type_before && in_array( $type_now, array( 'shipping', 'billing' ), true ) ? $type_now : '',
		);
	}

	/**
	 * Whether a line's tax was changed by hand on the order screen.
	 *
	 * The screen's Update and Recalculate buttons save the tax in each line's tax fields
	 * before anything is recalculated. On a locked order the tax charged is put back, so a
	 * typed figure is undone, and the note has to say so. Compared by rate, to the cent.
	 *
	 * @param array $charged The line's taxes as charged, as get_taxes() gives them.
	 * @param array $now     The line's taxes as saved now.
	 * @return bool
	 */
	private function order_item_tax_typed( array $charged, array $now ) {
		$charged  = (array) ( $charged['total'] ?? array() );
		$now      = (array) ( $now['total'] ?? array() );
		$decimals = wc_get_price_decimals();

		foreach ( array_keys( $charged + $now ) as $rate_id ) {
			if ( round( (float) ( $charged[ $rate_id ] ?? 0 ), $decimals ) !== round( (float) ( $now[ $rate_id ] ?? 0 ), $decimals ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The note for an edit of a locked order.
	 *
	 * Says what changed, when and by whom, the old and new amounts, the tax charged and
	 * that it stays, the tax the order would have now (not for an address change: a
	 * locked order gets no lookup), that no money moved, and what to do next. Written in
	 * words that work in every region: tax, refund, new order. It never says the order
	 * was paid, because WooCommerce also gives a payment date to orders not paid yet,
	 * such as cash on delivery.
	 *
	 * @param WC_Order   $order    The order, its tax put back.
	 * @param array      $snapshot Snapshot taken before the recalculation, with 'edit'.
	 * @param array|null $now      What estimate_order_tax_with_recorded_rates() gave, or null.
	 * @return string
	 */
	private function get_locked_order_tax_note( $order, array $snapshot, $now ) {
		$currency = array( 'currency' => $order->get_currency() );
		$edit     = $snapshot['edit'];
		$address  = null !== $snapshot['address_before'] && $edit['address_new'] instanceof Address;
		$lines    = array();
		$changes  = $edit['changes'];

		if ( ! $address ) {
			$lines[] = __( 'This order changed after its tax was charged.', 'woocommerce-services' );
		} else {
			$from = $this->format_order_tax_address( $snapshot['address_before'] );
			$to   = $this->format_order_tax_address( $edit['address_new'] );

			if ( 'shipping' === $edit['address_type'] ) {
				$lines[] = __( 'This order\'s shipping address changed after its tax was charged.', 'woocommerce-services' );
				/* translators: 1: address before the change, 2: address after. */
				array_unshift( $changes, sprintf( __( 'Shipping address changed from %1$s to %2$s.', 'woocommerce-services' ), $from, $to ) );
			} elseif ( 'billing' === $edit['address_type'] ) {
				$lines[] = __( 'This order\'s billing address changed after its tax was charged.', 'woocommerce-services' );
				/* translators: 1: address before the change, 2: address after. */
				array_unshift( $changes, sprintf( __( 'Billing address changed from %1$s to %2$s.', 'woocommerce-services' ), $from, $to ) );
			} else {
				$lines[] = __( 'The address this order is taxed at changed after its tax was charged.', 'woocommerce-services' );
				/* translators: 1: address before the change, 2: address after. */
				array_unshift( $changes, sprintf( __( 'The address used for tax changed from %1$s to %2$s.', 'woocommerce-services' ), $from, $to ) );
			}
		}

		$lines[] = $this->get_order_edit_author_line();

		if ( $changes ) {
			/* translators: %s: one or more sentences, each describing a change to the order. */
			$lines[] = sprintf( __( 'Change: %s', 'woocommerce-services' ), implode( ' ', $changes ) );
		}

		$amounts      = array();
		$total_before = (float) $snapshot['total'];
		$total_after  = (float) $order->get_total();
		if ( abs( $edit['items_before'] - $edit['items_after'] ) > 0.000001 ) {
			/* translators: 1: line items' total before the change, 2: after. */
			$amounts[] = sprintf( __( 'Items: from %1$s to %2$s.', 'woocommerce-services' ), wc_price( $edit['items_before'], $currency ), wc_price( $edit['items_after'], $currency ) );
		}
		$amounts[] = abs( $total_before - $total_after ) > 0.000001
			/* translators: 1: order total before the change, 2: after. */
			? sprintf( __( 'Order total: from %1$s to %2$s.', 'woocommerce-services' ), wc_price( $total_before, $currency ), wc_price( $total_after, $currency ) )
			/* translators: %s: order total. */
			: sprintf( __( 'Order total: %s (no change).', 'woocommerce-services' ), wc_price( $total_after, $currency ) );
		$lines[] = implode( ' ', $amounts );

		// Rounded once, as WC_Abstract_Order::set_total_tax() rounds it, and used for both the
		// line and the difference. With tax rounded at subtotal the stored taxes are not in
		// cents, and 1.125 + 0.36 is 1.48499..., which wc_price() prints as 1.48 on PHP 8.4.
		$decimals = wc_get_price_decimals();
		$charged  = NumberUtil::round( (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'], $decimals );
		$lines[]  = null !== $edit['charged_rate']
			/* translators: 1: tax charged, 2: tax rate such as 6%, 3: amount the tax was charged on. */
			? sprintf( __( 'Tax charged: %1$s (%2$s on %3$s). The tax stays at %1$s.', 'woocommerce-services' ), wc_price( $charged, $currency ), $this->format_tax_percent( $edit['charged_rate']['percent'] ), wc_price( $edit['charged_rate']['base'], $currency ) )
			/* translators: %s: tax charged. */
			: sprintf( __( 'Tax charged: %1$s. The tax stays at %1$s.', 'woocommerce-services' ), wc_price( $charged, $currency ) );

		if ( $address ) {
			$lines[] = __( 'The tax for the new address was not calculated. It can be different, even in the same state.', 'woocommerce-services' );
		} elseif ( is_array( $now ) && empty( $now['untaxed'] ) ) {
			// The two amounts the note prints, so the difference adds up with them. Rounded
			// again: float sums can leave -0.0000000000000004, which prints as -$0.00.
			$difference = wc_price( round( $now['tax'] - $charged, $decimals ), $currency );
			$lines[]    = null !== $now['rate']
				/* translators: 1: tax for the order as it is now, 2: tax rate such as 6%, 3: amount it is on, 4: difference from the tax charged. */
				? sprintf( __( 'Tax for the order as it is now: %1$s (%2$s on %3$s). Difference: %4$s.', 'woocommerce-services' ), wc_price( $now['tax'], $currency ), $this->format_tax_percent( $now['rate']['percent'] ), wc_price( $now['rate']['base'], $currency ), $difference )
				/* translators: 1: tax for the order as it is now, 2: difference from the tax charged. */
				: sprintf( __( 'Tax for the order as it is now: %1$s. Difference: %2$s.', 'woocommerce-services' ), wc_price( $now['tax'], $currency ), $difference );
		} elseif ( is_array( $now ) ) {
			/* translators: %s: comma-separated names of order items. */
			$lines[] = sprintf( __( 'The tax for the order as it is now was not calculated, because the order has no tax rate for %s.', 'woocommerce-services' ), implode( ', ', array_map( 'wp_strip_all_tags', $now['untaxed'] ) ) );
		} else {
			$lines[] = __( 'The tax for the order as it is now was not calculated.', 'woocommerce-services' );
		}

		$lines[] = __( 'No payment or refund was made for this change.', 'woocommerce-services' );
		$lines[] = $address
			? __( 'Next step: if the new address has a different tax rate, refund this order and create a new order with the new address. If you sent the customer an invoice for this order, also issue a corrective document that refers to that invoice.', 'woocommerce-services' )
			: __( 'Next step: if the customer must pay more, create a new order for the difference. If the customer must get money back, issue a refund. If you sent the customer an invoice for this order, also issue a corrective document that refers to that invoice.', 'woocommerce-services' );

		return implode( "\n", $lines );
	}

	/**
	 * The "Changed:" line of a locked order's note: when, and who or what made the change.
	 *
	 * Names the user who made it, and where it came from when that is known: the
	 * WooCommerce mobile apps (by their user agent), the REST API, or WP-CLI. With no
	 * user, only where it came from.
	 *
	 * @return string
	 */
	private function get_order_edit_author_line() {
		/* translators: 1: date, 2: time. */
		$when   = sprintf( _x( '%1$s, %2$s', 'order note date and time', 'woocommerce-services' ), wp_date( wc_date_format() ), wp_date( wc_time_format() ) );
		$user   = wp_get_current_user();
		$name   = $user instanceof WP_User && $user->exists() ? wp_strip_all_tags( $user->display_name ) : '';
		$source = $this->get_order_edit_source();

		if ( '' !== $name && '' !== $source ) {
			/* translators: 1: date and time of the change, 2: name of the user who made it, 3: where it came from, such as "WooCommerce app". */
			return sprintf( __( 'Changed: %1$s, by %2$s (%3$s).', 'woocommerce-services' ), $when, $name, $source );
		}

		if ( '' !== $name || '' !== $source ) {
			/* translators: 1: date and time of the change, 2: name of the user who made it, or where it came from, such as "REST API". */
			return sprintf( __( 'Changed: %1$s, by %2$s.', 'woocommerce-services' ), $when, '' !== $name ? $name : $source );
		}

		/* translators: %s: date and time of the change. */
		return sprintf( __( 'Changed: %s.', 'woocommerce-services' ), $when );
	}

	/**
	 * Where the current request came from, for an order note: the apps, the REST API, WP-CLI, or ''.
	 *
	 * @return string
	 */
	private function get_order_edit_source() {
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		// The iOS app adds "wc-ios/<version>" to its user agent, the Android app "wc-android/<version>".
		if ( preg_match( '#(^|[[:space:]])wc-(ios|android)/#i', $user_agent ) ) {
			return __( 'WooCommerce app', 'woocommerce-services' );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'WP-CLI';
		}

		if ( ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return __( 'REST API', 'woocommerce-services' );
		}

		return '';
	}

	/**
	 * The tax an order would have now at the rates already on it, without changing it.
	 *
	 * Uses the same rules as an edit of an order that is not locked (see
	 * reapply_order_tax_rates()), and WooCommerce's rounding, so it is what that edit
	 * would charge. Without "round tax at subtotal", each line's tax is rounded per rate
	 * before the taxes are added, as WC_Abstract_Order::update_taxes() does. With it,
	 * the taxes are added unrounded and the order total rounds the sum once, so the
	 * rates are not rounded one by one here either.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $snapshot Snapshot taken before the recalculation.
	 * @return array {
	 *   @type float      $tax     The tax, rounded to the store's decimals.
	 *   @type array|null $rate    What summarize_order_tax_rate() gives for it.
	 *   @type string[]   $untaxed Names of items the order has no rate for. The tax leaves them out.
	 * }
	 */
	private function estimate_order_tax_with_recorded_rates( $order, array $snapshot ) {
		$plan              = $this->plan_reapplied_order_taxes( $order, $snapshot );
		$round_at_subtotal = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		$tax               = 0.0;
		$entries           = array();

		foreach ( $plan['items'] as $planned ) {
			$taxes = is_array( $planned['taxes'] ) ? (array) ( $planned['taxes']['total'] ?? array() ) : array();
			foreach ( $taxes as $line_tax ) {
				$tax += $round_at_subtotal ? (float) $line_tax : (float) wc_round_tax_total( (float) $line_tax );
			}
			$entries[] = array(
				'total' => (float) $planned['item']->get_total(),
				'taxes' => $taxes,
			);
		}

		return array(
			// Rounded as WC_Abstract_Order::set_total_tax() rounds it. NumberUtil::round() first
			// evens out float noise: 1.125 + 0.36 is 1.48499..., which round() gives as 1.48 on
			// PHP 8.4 and later.
			'tax'     => NumberUtil::round( $tax, wc_get_price_decimals() ),
			'rate'    => $this->summarize_order_tax_rate( $entries, $snapshot['tax_lines'] ),
			'untaxed' => $plan['untaxed'],
		);
	}

	/**
	 * One combined rate and the amount it was charged on, when an order's tax has one.
	 *
	 * Only when every item that carries tax was taxed under the same rates, none of them
	 * compound, and the tax matches the combined rate on those items' total. Otherwise
	 * (items in different tax classes, a partly exempt item, a hand-typed figure) a note
	 * shows the amount alone.
	 *
	 * @param array $entries   One per item: 'total', its taxable amount, and 'taxes', its taxes by rate id.
	 * @param array $tax_lines The order's tax lines, as snapshot_order_taxes() records them.
	 * @return array|null {
	 *   @type float $percent The combined rate.
	 *   @type float $base    The amount it was charged on.
	 * }
	 */
	private function summarize_order_tax_rate( array $entries, array $tax_lines ) {
		$percents = array();
		foreach ( $tax_lines as $tax_line ) {
			if ( $tax_line['compound'] ) {
				return null;
			}
			$percents[ (int) $tax_line['rate_id'] ] = (float) $tax_line['rate_percent'];
		}

		$rate_ids = null;
		$base     = 0.0;
		$tax      = 0.0;
		$count    = 0;
		foreach ( $entries as $entry ) {
			$charged = array_filter(
				array_map( 'floatval', (array) $entry['taxes'] ),
				static function ( $amount ) {
					return abs( $amount ) > 0.000001;
				}
			);
			if ( ! $charged ) {
				continue;
			}

			$ids = array_map( 'intval', array_keys( $charged ) );
			sort( $ids );
			if ( null === $rate_ids ) {
				$rate_ids = $ids;
			} elseif ( $rate_ids !== $ids ) {
				return null;
			}

			$base += (float) $entry['total'];
			$tax  += array_sum( $charged );
			++$count;
		}//end foreach

		if ( null === $rate_ids || array_diff( $rate_ids, array_keys( $percents ) ) ) {
			return null;
		}

		$percent = array_sum( array_intersect_key( $percents, array_flip( $rate_ids ) ) );

		// Each line's tax is rounded per rate, so allow half a cent per rate and line.
		if ( $percent <= 0 || abs( $tax - $base * $percent / 100 ) > 0.005 * $count * count( $rate_ids ) + 0.000001 ) {
			return null;
		}

		return array(
			'percent' => $percent,
			'base'    => $base,
		);
	}

	/**
	 * A tax rate as an order note shows it, such as 6% or 8.875%.
	 *
	 * @param float $percent The rate.
	 * @return string
	 */
	private function format_tax_percent( $percent ) {
		return wc_format_localized_decimal( wc_format_decimal( $percent, 4, true ) ) . '%';
	}

	/**
	 * A tax class's name, for an order note.
	 *
	 * @param string $slug The tax class slug; '' is the standard class.
	 * @return string
	 */
	private function get_tax_class_label( $slug ) {
		if ( '' === (string) $slug ) {
			return __( 'Standard', 'woocommerce-services' );
		}

		$tax_class = WC_Tax::get_tax_class_by( 'slug', (string) $slug );

		return is_array( $tax_class ) && ! empty( $tax_class['name'] ) ? wp_strip_all_tags( $tax_class['name'] ) : (string) $slug;
	}

	/**
	 * A tax status as an order note shows it.
	 *
	 * @param string $status 'taxable', 'shipping' or 'none'.
	 * @return string
	 */
	private function get_tax_status_label( $status ) {
		if ( 'taxable' === $status ) {
			return __( 'taxable', 'woocommerce-services' );
		}

		if ( 'shipping' === $status ) {
			return __( 'taxable for shipping only', 'woocommerce-services' );
		}

		return __( 'not taxable', 'woocommerce-services' );
	}

	/**
	 * Remember an order's address before a save changes it, and which orders are new.
	 *
	 * Only the first save in a request is kept: that is the address the order's
	 * recorded tax was calculated for.
	 *
	 * @internal Hooked to woocommerce_before_order_object_save.
	 *
	 * @param WC_Order $order The order about to be saved.
	 *
	 * @since 3.7.1
	 */
	public function remember_order_before_save( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_id = (int) $order->get_id();

		if ( ! $order_id ) {
			$this->orders_created_in_request['objects'][ spl_object_id( $order ) ] = true;
			return;
		}

		// An order created in this request had no address its tax was based on.
		if ( isset( $this->order_address_before_save[ $order_id ] ) || isset( $this->orders_created_in_request['ids'][ $order_id ] ) ) {
			return;
		}

		$changes = $order->get_changes();

		if ( empty( $changes['billing'] ) && empty( $changes['shipping'] ) ) {
			return;
		}

		// get_data() still holds the saved values until the save applies the changes.
		$data = $order->get_data();

		$this->order_address_before_save[ $order_id ] = array(
			'billing'  => $data['billing'],
			'shipping' => $data['shipping'],
		);
	}

	/**
	 * Record the id a new order was given when it was first saved.
	 *
	 * @internal Hooked to woocommerce_after_order_object_save.
	 *
	 * @param WC_Order $order The saved order.
	 *
	 * @since 3.7.1
	 */
	public function remember_order_created( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$object_id = spl_object_id( $order );

		if ( isset( $this->orders_created_in_request['objects'][ $object_id ] ) ) {
			unset( $this->orders_created_in_request['objects'][ $object_id ] );
			$this->orders_created_in_request['ids'][ (int) $order->get_id() ] = true;
		}
	}

	/**
	 * The address an order was taxed on before this request changed it.
	 *
	 * Compares the address WC would tax the order on (see get_order_tax_address())
	 * before and after, street included: two addresses in the same ZIP can have
	 * different rates.
	 *
	 * @param WC_Order $order The order about to be recalculated.
	 * @return Address|null The old address, or null if it did not change.
	 */
	private function find_order_tax_address_change( $order ) {
		$order_id = (int) $order->get_id();

		if ( isset( $this->order_address_before_save[ $order_id ] ) ) {
			$before = $this->order_address_before_save[ $order_id ];
			unset( $this->order_address_before_save[ $order_id ] );
		} else {
			$data   = $order->get_data();
			$before = array(
				'billing'  => $data['billing'],
				'shipping' => $data['shipping'],
			);
		}

		$location_type = $this->get_order_tax_location_type( $order );
		// A new order was not taxed anywhere before: only its address fields can move.
		$type_before = isset( $this->orders_created_in_request['ids'][ $order_id ] ) ? $location_type : $this->get_order_tax_location_type( $order, $this->get_order_shipping_method_ids_before( $order ) );
		$old_address = $this->filter_order_tax_address( $this->get_order_tax_address( $before['billing'], $before['shipping'], $type_before ), $order );
		$new_address = $this->filter_order_tax_address( $this->get_order_tax_address( $order->get_address( 'billing' ), $order->get_address( 'shipping' ), $location_type ), $order );

		return $old_address->to_taxable_tuple() === $new_address->to_taxable_tuple() ? null : $old_address;
	}

	/**
	 * Shipping method ids of the order's shipping lines as they were before this request.
	 *
	 * The REST API saves an edited shipping line before it recalculates the order, so
	 * a method changed in this request is read from what was remembered before the save.
	 * Lines removed in this request count; lines added in it do not.
	 *
	 * @param WC_Order $order The order about to be recalculated.
	 * @return string[]
	 */
	private function get_order_shipping_method_ids_before( $order ) {
		$saved  = (array) $order->get_data_store()->read_items( $order, 'shipping' );
		$saved += $this->order_items_removed_in_request[ (int) $order->get_id() ] ?? array();

		$method_ids = array();
		foreach ( $saved as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Shipping || isset( $this->order_items_created_in_request['ids'][ (int) $item_id ] ) ) {
				continue;
			}

			$method_ids[] = $this->order_shipping_method_before_save[ (int) $item_id ] ?? $item->get_method_id();
		}

		return $method_ids;
	}

	/**
	 * Apply WooCommerce's woocommerce_order_get_tax_location filter to an order's tax address.
	 *
	 * WC_Abstract_Order::get_tax_location() lets plugins move the location an order is
	 * taxed at. The filter knows no street, so a moved location is sent without one.
	 *
	 * @param Address  $address The address the order is taxed at, before the filter.
	 * @param WC_Order $order   The order.
	 * @return Address
	 */
	private function filter_order_tax_address( Address $address, $order ) {
		$location = array(
			'country'  => $address->country(),
			'state'    => $address->state(),
			'postcode' => $address->postcode(),
			'city'     => $address->city(),
		);

		/**
		 * Filters the location an order is taxed at. A WooCommerce core filter, applied
		 * here as WC_Abstract_Order::get_tax_location() applies it.
		 *
		 * @since 3.7.4 Applied by this plugin.
		 *
		 * @param array    $location Country, state, postcode and city.
		 * @param WC_Order $order    The order.
		 */
		$filtered = apply_filters( 'woocommerce_order_get_tax_location', $location, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.

		if ( ! is_array( $filtered ) ) {
			return $address;
		}

		foreach ( $location as $key => $value ) {
			if ( isset( $filtered[ $key ] ) && is_scalar( $filtered[ $key ] ) ) {
				$location[ $key ] = (string) $filtered[ $key ];
			}
		}

		if ( array( $address->country(), $address->state(), $address->postcode(), $address->city() ) === array_values( $location ) ) {
			return $address;
		}

		return Address::from_options(
			array(
				'to_country' => $location['country'],
				'to_state'   => $location['state'],
				'to_zip'     => $location['postcode'],
				'to_city'    => $location['city'],
			)
		);
	}

	/**
	 * Whether TaxJar should be asked for this order's rates once it is recalculated.
	 *
	 * Until an order is locked (see order_tax_is_locked()) its tax is not final, and a
	 * correct tax wins over saving a request, as at checkout. So TaxJar is asked whenever
	 * the recalculation changes what the tax is based on: a line's amount, quantity, tax
	 * class or tax status, a line, fee or shipping added or removed (see
	 * find_order_tax_base_changes()), or the address the order is taxed on. A stored rate
	 * can be wrong for a new amount (New York taxes clothing only over $110), and a new
	 * item or shipping may have none. A new order counts: its items are first saved in
	 * the same request. Also when the tax service did not answer the order's last
	 * lookup, at checkout or since: the tax that lookup was for is still unknown.
	 *
	 * A recalculation that changes none of these re-uses the order's recorded tax, with
	 * no request. The same request within the hour is answered from the cache (see
	 * smartcalcs_cache_request()). A locked order is never asked about (see
	 * complete_order_tax_snapshot()).
	 *
	 * @param array $snapshot Snapshot with base_changes, address_before, unrated_lines and lookup_unanswered.
	 * @return bool
	 */
	private function order_needs_tax_lookup( array $snapshot ) {
		// The Store API is the cart's own flow.
		if ( WC_Connect_Functions::is_store_api_call() ) {
			return false;
		}

		return null !== $snapshot['address_before']
			|| ! empty( $snapshot['unrated_lines'] )
			|| ! empty( $snapshot['lookup_unanswered'] )
			|| ! empty( $snapshot['base_changes']['has_changes'] );
	}

	/**
	 * Which address an order is taxed on: 'base', 'billing' or 'shipping'.
	 *
	 * Mirrors WC_Abstract_Order::get_tax_location(): the Tax "Calculate tax based on"
	 * setting, and the store address when the order uses local pickup.
	 *
	 * @param WC_Order      $order      The order.
	 * @param string[]|null $method_ids Shipping method ids to decide on instead of the order's current ones.
	 * @return string
	 */
	private function get_order_tax_location_type( $order, ?array $method_ids = null ) {
		/**
		 * Filters whether to apply base tax for local pickup. A WooCommerce core filter,
		 * applied here as WC_Abstract_Order::get_tax_location() applies it.
		 *
		 * @since 3.7.1 Applied by this plugin.
		 *
		 * @param bool $apply_base_tax Whether to apply base tax for local pickup.
		 */
		if ( true === apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
			/**
			 * Filters the local pickup shipping method ids. A WooCommerce core filter.
			 *
			 * @since 3.7.1 Applied by this plugin.
			 *
			 * @param string[] $local_pickup_methods Local pickup shipping method ids.
			 */
			$local_pickup_methods = (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.

			if ( null === $method_ids ) {
				$method_ids = array();
				foreach ( $order->get_shipping_methods() as $shipping ) {
					$method_ids[] = $shipping->get_method_id();
				}
			}

			if ( array_intersect( $method_ids, $local_pickup_methods ) ) {
				return 'base';
			}
		}//end if

		return (string) get_option( 'woocommerce_tax_based_on', 'shipping' );
	}

	/**
	 * The address an order is taxed on, built from its billing and shipping fields.
	 *
	 * Mirrors WC_Abstract_Order::get_tax_location(): shipping falls back to billing when
	 * the order has no shipping country, and the store address is used when the
	 * location type is 'base' or the chosen address has no country.
	 *
	 * @param array  $billing       Billing fields (WC_Order::get_address() shape).
	 * @param array  $shipping      Shipping fields (WC_Order::get_address() shape).
	 * @param string $location_type 'base', 'billing' or 'shipping'.
	 * @return Address
	 */
	private function get_order_tax_address( array $billing, array $shipping, $location_type ) {
		if ( 'shipping' === $location_type && empty( $shipping['country'] ) ) {
			$location_type = 'billing';
		}

		$fields = 'billing' === $location_type ? $billing : $shipping;

		if ( 'base' === $location_type || empty( $fields['country'] ) ) {
			return Address::from_store_settings( $this->get_store_settings() );
		}

		return Address::from_options(
			array(
				'to_country' => $fields['country'] ?? '',
				'to_state'   => $fields['state'] ?? '',
				'to_zip'     => $fields['postcode'] ?? '',
				'to_city'    => $fields['city'] ?? '',
				'to_street'  => $fields['address_1'] ?? '',
			)
		);
	}

	/**
	 * Ask TaxJar for the rates of an order at its current address.
	 *
	 * Built like the admin Recalculate request (same line items), with the address taken
	 * from the order instead of the form. Items whose tax location is filtered to a
	 * different address are asked for separately, as at checkout. Answers are cached
	 * for an hour (see smartcalcs_cache_request()).
	 *
	 * @param WC_Order $order The recalculated order.
	 * @return array|string|false|null Lookup result; ORDER_TAX_LOOKUP_BAD_ADDRESS when the
	 *                                 order address has a US state WooCommerce does not
	 *                                 list, or failed as one TaxJar cannot be asked
	 *                                 about; ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS when it
	 *                                 failed on the store address; false when any other
	 *                                 request failed; null when the order has nothing
	 *                                 to ask about.
	 */
	private function lookup_order_taxes( $order ) {
		$this->reset_rate_row_memory();

		$default_type = $this->get_order_tax_location_type( $order );
		$line_items   = $this->get_backend_line_items( $order );
		$shipping     = (float) $order->get_shipping_total();

		$groups = array();
		foreach ( $line_items as $item_key => $line_item ) {
			$type                         = 'base' === $default_type ? 'base' : ( $line_item['tax_location'] ?? $default_type );
			$groups[ $type ][ $item_key ] = $line_item;
		}
		if ( $shipping > 0 && ! isset( $groups[ $default_type ] ) ) {
			$groups[ $default_type ] = array();
		}

		if ( ! $groups ) {
			return null;
		}

		$billing = $order->get_address( 'billing' );
		$result  = array(
			'line_items'      => $line_items,
			'rate_ids'        => array(),
			'response_lines'  => array(),
			'shipping_answer' => null,
			'address'         => $this->with_state_code( $this->filter_order_tax_address( $this->get_order_tax_address( $billing, $order->get_address( 'shipping' ), $default_type ), $order ) ),
		);

		foreach ( $groups as $type => $items ) {
			$address = $type === $default_type ? $result['address'] : $this->with_state_code( $this->get_order_tax_address( $billing, $order->get_address( 'shipping' ), $type ) );

			// calculate_tax() would take it for another state's address and answer "no
			// tax" without asking. Keep the order's tax instead.
			if ( $this->has_unknown_us_state( $address ) ) {
				return self::ORDER_TAX_LOOKUP_BAD_ADDRESS;
			}

			$this->tax_address_order = $order;
			try {
				$taxes = $this->calculate_tax(
					array_merge(
						$address->to_legacy_options(),
						array(
							'shipping_amount' => $type === $default_type ? $shipping : 0,
							'line_items'      => $items,
						)
					)
				);
			} finally {
				$this->tax_address_order = null;
			}

			// calculate_tax() answers false for a failed request and for an address it
			// refused to send alike. Tell them apart here, after the fact, so what it
			// does with every other address stays exactly as at checkout.
			if ( false === $taxes ) {
				if ( ! $this->is_sendable_order_tax_address( $address ) ) {
					return self::ORDER_TAX_LOOKUP_BAD_ADDRESS;
				}

				return $this->is_sendable_store_tax_address() ? false : self::ORDER_TAX_LOOKUP_BAD_STORE_ADDRESS;
			}

			// TaxJar can answer rates for shipping to a group sent without any. They belong
			// to another address than the one shipping is taxed at.
			if ( $type !== $default_type ) {
				unset( $taxes['rate_ids']['shipping'] );
			}

			// Keys are canonical line item ids, unique across groups, plus 'shipping',
			// which only the default group keeps.
			$result['rate_ids']       += $taxes['rate_ids'];
			$result['response_lines'] += $taxes['line_items'];

			if ( $type === $default_type ) {
				$result['shipping_answer'] = $taxes['shipping_answer'] ?? null;
			}
		}//end foreach

		return $result;
	}

	/**
	 * The address with a state name replaced by the state's code.
	 *
	 * The REST API accepts "ISO code or name" for the state and saves it as sent, so an
	 * order can carry "Michigan" where checkout would send "MI". Matched case-insensitively
	 * against WooCommerce's state names, as the Store API's ValidationUtils::format_state()
	 * does. Only the address sent to TaxJar changes; the order keeps what it was given.
	 *
	 * @param Address $address The address the order is taxed at.
	 * @return Address
	 */
	private function with_state_code( Address $address ) {
		$states = WC()->countries->get_states( $address->country() );

		if ( ! is_array( $states ) || '' === $address->state() || isset( $states[ $address->state() ] ) ) {
			return $address;
		}

		$codes = array_flip( array_map( 'wc_strtoupper', $states ) );
		$state = wc_strtoupper( $address->state() );

		if ( ! isset( $codes[ $state ] ) ) {
			return $address;
		}

		return Address::from_options( array_merge( $address->to_legacy_options(), array( 'to_state' => (string) $codes[ $state ] ) ) );
	}

	/**
	 * Whether a US address has no state, or one WooCommerce does not list.
	 *
	 * Such an address would lose its tax without a request: calculate_tax() compares the
	 * order's state with the store's and answers "no tax" for any mismatch.
	 *
	 * @param Address $address The address the order is taxed at, after with_state_code().
	 * @return bool
	 */
	private function has_unknown_us_state( Address $address ) {
		if ( 'US' !== $address->country() ) {
			return false;
		}

		$states = WC()->countries->get_states( 'US' );

		return is_array( $states ) && $states && ! isset( $states[ $address->state() ] );
	}

	/**
	 * Whether an order's tax address has what TaxJar needs to be asked about it.
	 *
	 * Mirrors the destination checks that calculate_tax() and validate_taxjar_request()
	 * make before sending anything: a country, a postcode outside the VAT countries, a
	 * state in the US and Canada, and a well-formed US ZIP code when it is 5 or 10
	 * characters long. Kept no stricter than those, so an address that was sent is
	 * never blamed for a request that failed.
	 *
	 * @param Address $address The address the order is taxed at.
	 * @return bool
	 */
	private function is_sendable_order_tax_address( Address $address ) {
		$country  = $address->country();
		$postcode = $address->postcode();

		if ( '' === $country ) {
			return false;
		}

		if ( '' === $postcode && ! in_array( $country, WC()->countries->get_vat_countries(), true ) ) {
			return false;
		}

		if ( in_array( $country, array( 'US', 'CA' ), true ) && '' === $address->state() ) {
			return false;
		}

		return 'US' !== $country || ! in_array( strlen( $postcode ), array( 5, 10 ), true ) || WC_Validation::is_postcode( $postcode, 'US' );
	}

	/**
	 * Whether the store address has what TaxJar needs to be asked from it.
	 *
	 * Mirrors the origin checks that calculate_tax() and validate_taxjar_request() make
	 * before sending anything: a country, and a valid ZIP code for a US store. Reads the
	 * store settings, not a nexus address a filter may send in their place.
	 *
	 * @return bool
	 */
	private function is_sendable_store_tax_address() {
		$store = Address::from_store_settings( $this->get_store_settings() );

		if ( '' === $store->country() ) {
			return false;
		}

		return 'US' !== $store->country() || WC_Validation::is_postcode( $store->postcode(), 'US' );
	}

	/**
	 * Tax an order at the rates TaxJar just returned for it.
	 *
	 * Every line is re-taxed: the old rates belonged to the old address, or there were
	 * none. A fee is taxed at the rates of a product in its tax class, or keeps the tax
	 * WC gave it when no product in that class has rates from the lookup. A negative fee
	 * (a discount) takes off only the tax the other items now get (see
	 * split_negative_fees_taxes()), whatever its tax class and tax status. The address and the change
	 * are recorded in a note when the address changed or the tax moved.
	 *
	 * An answer without rates means the store has no nexus at the address. The tax WC
	 * calculated from the rate table is kept then, as checkout and the admin Recalculate
	 * keep it, so a rate the merchant added for that state is still charged.
	 *
	 * Writes no note: the caller writes one note for the whole recalculation.
	 *
	 * @param WC_Order $order    The recalculated order.
	 * @param array    $lookup   Result of lookup_order_taxes().
	 * @param array    $snapshot Snapshot taken before the recalculation.
	 * @return string[] Sentences for the order note.
	 */
	private function apply_looked_up_order_taxes( $order, array $lookup, array $snapshot ) {
		if ( empty( $lookup['rate_ids'] ) ) {
			if ( null === $snapshot['address_before'] ) {
				return array();
			}

			return array(
				sprintf(
					/* translators: 1: address the tax was calculated for, 2: tax before, 3: tax after. */
					__( 'Tax updated from %2$s to %3$s for %1$s, using the store\'s tax rates.', 'woocommerce-services' ),
					$this->format_order_tax_address( $lookup['address'] ),
					wc_price( (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'], array( 'currency' => $order->get_currency() ) ),
					wc_price( (float) $order->get_cart_tax() + (float) $order->get_shipping_tax(), array( 'currency' => $order->get_currency() ) )
				),
			);
		}

		$line_rates     = array();
		$rates_by_class = array();
		foreach ( $order->get_items() as $item_key => $item ) {
			$line_id = $lookup['line_items'][ $item_key ]['id'] ?? null;
			// An empty list is still an answer: TaxJar answered every rate of the line at 0%,
			// so no rate was stored for it (see store_answered_rate()). It gives a fee no tax.
			if ( null === $line_id || ! is_array( $lookup['rate_ids'][ $line_id ] ?? null ) ) {
				continue;
			}

			$response_line           = $lookup['response_lines'][ $line_id ] ?? null;
			$line_rates[ $item_key ] = $this->get_looked_up_rates( $lookup['rate_ids'][ $line_id ], $response_line );

			// A fee takes the first product's rates, at the percentages TaxJar answered for
			// it, also when TaxJar taxed none of the product's amount, as for a line
			// discounted to $0. A product TaxJar answered at 0% gives the fee no tax, as
			// it got 0% before.
			$fee_line = is_object( $response_line ) ? clone $response_line : null;
			if ( $fee_line ) {
				unset( $fee_line->taxable_amount );
			}
			$fee_rates = $this->get_looked_up_rates( $lookup['rate_ids'][ $line_id ], $fee_line );
			if ( ! array_key_exists( $item->get_tax_class(), $rates_by_class ) && ( $fee_rates || ( $fee_line && ! self::answer_taxes_line( $fee_line ) ) ) ) {
				$rates_by_class[ $item->get_tax_class() ] = $fee_rates;
			}
		}//end foreach

		// As at checkout and on Recalculate, an answer without rates leaves shipping untaxed.
		// An order with nothing else taxed does not get here when TaxJar does not tax shipping:
		// the lookup then has no rates at all, and the table's tax was kept above.
		if ( is_array( $lookup['shipping_answer'] ) ) {
			$shipping_rates = $lookup['shipping_answer']['rates'];
		} else {
			$shipping_rates = empty( $lookup['rate_ids']['shipping'] ) ? array() : $this->get_looked_up_rates( $lookup['rate_ids']['shipping'] );
		}

		$percents      = array();
		$untaxed       = array();
		$negative_fees = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item_key => $item ) {
			// A negative fee takes off the tax the other items get, whatever its tax status:
			// split once they are taxed.
			if ( $this->is_negative_fee( $item ) ) {
				$negative_fees[] = $item;
				continue;
			}

			if ( 'taxable' !== $item->get_tax_status() ) {
				$item->set_taxes( false );
				$this->run_order_item_tax_hook( $item );
				continue;
			}

			if ( 'shipping' === $item->get_type() ) {
				$rates = $shipping_rates;
			} elseif ( 'fee' === $item->get_type() ) {
				$rates = $rates_by_class[ $item->get_tax_class() ] ?? array();

				// No product in the fee's tax class has rates from the lookup (there is
				// none, or none of them is taxable): keep the tax WC gave it from the rate
				// table, as checkout and the admin Recalculate do for fees.
				if ( ! array_key_exists( $item->get_tax_class(), $rates_by_class ) ) {
					$fee_taxes = $item->get_taxes();
					if ( empty( $fee_taxes['total'] ) || ! array_filter( $fee_taxes['total'] ) ) {
						$untaxed[] = $item->get_name();
					}
					continue;
				}
			} else {
				$rates = $line_rates[ $item_key ] ?? array();
			}

			if ( ! $rates ) {
				$item->set_taxes( false );
				$this->run_order_item_tax_hook( $item );
				continue;
			}

			$taxes = array( 'total' => WC_Tax::calc_tax( $item->get_total(), $rates, false ) );
			if ( is_callable( array( $item, 'get_subtotal' ) ) ) {
				$taxes['subtotal'] = WC_Tax::calc_tax( $item->get_subtotal(), $rates, false );
			}
			$item->set_taxes( $taxes );
			$this->run_order_item_tax_hook( $item );

			foreach ( $rates as $rate_id => $rate ) {
				$percents[ $rate_id ] = array( 'rate_percent' => $rate['rate'] );
			}
		}//end foreach

		if ( $negative_fees ) {
			$split = $this->split_negative_fees_taxes( $order );
			foreach ( $negative_fees as $fee ) {
				$fee_taxes = $split[ spl_object_id( $fee ) ] ?? array();
				$fee->set_taxes( $fee_taxes ? array( 'total' => $fee_taxes ) : false );
				$this->run_order_item_tax_hook( $fee );
			}
		}

		// The rate table holds one row per rate and tax class, so two products taxed at
		// different rates share a row; the tax line shows the rate TaxJar returned.
		$this->rebuild_order_tax_totals( $order, $percents );

		$notes   = array();
		$old_tax = (float) $snapshot['cart_tax'] + (float) $snapshot['shipping_tax'];
		$new_tax = (float) $order->get_cart_tax() + (float) $order->get_shipping_tax();
		// An order whose last lookup got no answer can have been taxed from the store's saved
		// rates with no note that says the new tax: on an earlier payment page view, stopped
		// payment or edit (TAX_BEFORE_SAVED_RATES_META_KEY), or by the Store API's route that
		// pays for it, which recalculates it before the lookup ($order_taxes_before_payment).
		// The note starts from the tax it had before that.
		if ( ! empty( $snapshot['lookup_unanswered'] ) ) {
			$old_tax = $this->get_tax_before_saved_rates( $order ) ?? $this->order_taxes_before_payment[ (int) $order->get_id() ] ?? $old_tax;
		}

		// An order with no tax lines gets its first tax here, which says nothing new, unless
		// its last lookup got no answer: its $0 tax was not what it owed, so the merchant
		// sees the change, as for an order taxed from saved rates.
		$tax_was_set = ! empty( $snapshot['tax_lines'] ) || ! empty( $snapshot['lookup_unanswered'] );
		if ( null !== $snapshot['address_before'] || ( $tax_was_set && abs( $old_tax - $new_tax ) >= 0.000001 ) ) {
			$notes[] = sprintf(
				/* translators: 1: address the tax was calculated for, 2: tax before, 3: tax after. */
				__( 'Tax recalculated from %2$s to %3$s with today\'s rates for %1$s.', 'woocommerce-services' ),
				$this->format_order_tax_address( $lookup['address'] ),
				wc_price( $old_tax, array( 'currency' => $order->get_currency() ) ),
				wc_price( $new_tax, array( 'currency' => $order->get_currency() ) )
			);
		}

		if ( $untaxed ) {
			$notes[] = sprintf(
				/* translators: %s: comma-separated names of order items. */
				__( 'No tax was added for %s, because no product in its tax class has a tax rate from the tax service. Check the tax on this order.', 'woocommerce-services' ),
				implode( ', ', array_map( 'wp_strip_all_tags', $untaxed ) )
			);
		}

		return $notes;
	}

	/**
	 * An order's tax address on one line, for an order note.
	 *
	 * @param Address $address The address the order is taxed at.
	 * @return string
	 */
	private function format_order_tax_address( Address $address ) {
		return implode( ', ', array_filter( array( $address->street(), $address->city(), $address->state(), $address->postcode(), $address->country() ) ) );
	}

	/**
	 * Rates for WC_Tax::calc_tax() from rate ids TaxJar's answer was stored under.
	 *
	 * The percentage comes from the answer when it is given: it is what TaxJar charged
	 * this line, while the shared row may since hold another line's rate.
	 *
	 * A rate the answer did not tax the line under is left out, so the line gets no tax
	 * under it and no tax line says it applied. That is a rate TaxJar answered at 0% for
	 * the line, or every rate when TaxJar taxed none of the line's amount. TaxJar answers
	 * an item that is not taxed and an item at a 0% rate in the same way, so neither gets
	 * a tax line. See answer_taxes_line().
	 *
	 * @param array       $rate_ids      Rate ids, keyed by the position of the answer's rate they
	 *                                   were stored for. A 0% rate can have none, see store_answered_rate().
	 * @param object|null $response_line The answer's breakdown line for this item.
	 * @return array
	 */
	private function get_looked_up_rates( array $rate_ids, $response_line = null ) {
		$percents = array();
		if ( is_object( $response_line ) ) {
			if ( ! self::answer_taxes_line( $response_line ) ) {
				return array();
			}

			// In the order get_itemized_tax_rates() stores them, which is the order of the rate ids.
			foreach ( self::get_answered_rates( $response_line ) as $value ) {
				$percents[] = round( (float) $value * 100, 4 );
			}
		}

		$rates = array();
		// Keep the keys as they are: they can have gaps where a rate was answered at 0%,
		// and each one is the position of its rate in $percents. Renumbering them (with
		// array_values(), say) would pair a rate id with another rate's percentage: New
		// York City's City rate with County's 0%, and the City rate would be left out.
		foreach ( $rate_ids as $index => $rate_id ) {
			if ( isset( $percents[ $index ] ) && 0.0 === $percents[ $index ] ) {
				continue;
			}

			$row = WC_Tax::_get_tax_rate( absint( $rate_id ) );
			if ( ! $row ) {
				continue;
			}
			$rates[ absint( $rate_id ) ] = array(
				'rate'     => $percents[ $index ] ?? (float) $row['tax_rate'],
				'label'    => $row['tax_rate_name'],
				'shipping' => 'yes',
				'compound' => ! empty( $row['tax_rate_compound'] ) ? 'yes' : 'no',
			);
		}

		return $rates;
	}

	/**
	 * Whether TaxJar's answer taxes any of a line.
	 *
	 * Not when every rate is 0% (an item that is not taxed), and not when TaxJar taxed
	 * none of the line's amount: a $0 line, such as the sign-up of a free trial, comes
	 * back at the full rate with nothing taxable.
	 *
	 * @param object $response_line The answer's breakdown line for an item.
	 * @return bool
	 */
	private static function answer_taxes_line( $response_line ) {
		if ( isset( $response_line->taxable_amount ) && 0.0 === (float) $response_line->taxable_amount ) {
			return false;
		}

		$has_rates = false;
		foreach ( self::get_answered_rates( $response_line ) as $value ) {
			if ( 0.0 !== round( (float) $value * 100, 4 ) ) {
				return true;
			}
			$has_rates = true;
		}

		// An answer that names no rate says nothing about them: the rows' rates apply.
		return ! $has_rates;
	}

	/**
	 * Leave out the $0 shipping taxes under rates TaxJar answered in this request.
	 *
	 * WooCommerce taxes shipping from the rate rows, and TaxJar's answer writes a row for
	 * every rate it names, at 0% too. A $0 entry becomes a tax line saying the rate
	 * applied. A rate a merchant entered keeps its entry.
	 *
	 * A tax under a row whose rate an overridden rate replaced is left out at any amount.
	 *
	 * @internal Hooked to woocommerce_calc_shipping_tax.
	 *
	 * @param array $taxes Shipping taxes by rate id.
	 * @return array
	 *
	 * @since 3.7.8
	 */
	public function drop_untaxed_shipping_taxes( $taxes ) {
		if ( ! is_array( $taxes ) || ! $this->rate_ids_written_in_request ) {
			return $taxes;
		}

		foreach ( $taxes as $rate_id => $tax ) {
			$charged = $this->rate_ids_written_in_request[ absint( $rate_id ) ] ?? null;
			if ( false === $charged || ( $charged && is_numeric( $tax ) && 0.0 === (float) $tax ) ) {
				unset( $taxes[ $rate_id ] );
			}
		}

		return $taxes;
	}

	/**
	 * Leave out the $0 taxes of an order's shipping line under rates TaxJar answered for
	 * the order in this request. See drop_untaxed_shipping_taxes().
	 *
	 * @internal Hooked to woocommerce_order_item_shipping_after_calculate_taxes.
	 *
	 * @param WC_Order_Item_Shipping $item The shipping line.
	 *
	 * @since 3.7.8
	 */
	public function drop_untaxed_order_shipping_taxes( $item ) {
		if ( ! $item instanceof WC_Order_Item_Shipping ) {
			return;
		}

		$this->drop_untaxed_order_item_taxes( $item );
	}

	/**
	 * Leave out the $0 fee taxes under rates TaxJar answered in this request.
	 *
	 * WooCommerce taxes a fee from the rate rows, as it does shipping. See
	 * drop_untaxed_shipping_taxes().
	 *
	 * @internal Hooked to woocommerce_cart_totals_get_fees_from_cart_taxes.
	 *
	 * @param array $taxes Fee taxes by rate id.
	 * @return array
	 *
	 * @since 3.7.8
	 */
	public function drop_untaxed_fee_taxes( $taxes ) {
		return $this->drop_untaxed_shipping_taxes( $taxes );
	}

	/**
	 * Leave out the $0 taxes of an order's fee under rates TaxJar answered for the order
	 * in this request. See drop_untaxed_shipping_taxes().
	 *
	 * @internal Hooked to woocommerce_order_item_after_calculate_taxes and
	 *           woocommerce_order_item_fee_after_calculate_taxes.
	 *
	 * @param WC_Order_Item $item The item; only a fee is changed.
	 *
	 * @since 3.7.8
	 */
	public function drop_untaxed_order_fee_taxes( $item ) {
		if ( ! $item instanceof WC_Order_Item_Fee ) {
			return;
		}

		$this->drop_untaxed_order_item_taxes( $item );
	}

	/**
	 * Leave out the $0 taxes of an order's shipping line or fee under rates TaxJar
	 * answered for the order in this request.
	 *
	 * @param WC_Order_Item_Shipping|WC_Order_Item_Fee $item The shipping line or fee.
	 */
	private function drop_untaxed_order_item_taxes( $item ) {
		// A checkout order is taxed by the cart's answer, and may not have an id yet.
		if ( ! isset( $this->orders_answered_in_request[ (int) $item->get_order_id() ] ) && empty( $this->response_line_items ) ) {
			return;
		}

		$taxes = $item->get_taxes();
		$total = is_array( $taxes['total'] ?? null ) ? $taxes['total'] : array();
		$kept  = $this->drop_untaxed_shipping_taxes( $total );

		if ( count( $kept ) !== count( $total ) ) {
			$item->set_taxes( array( 'total' => $kept ) );
		}
	}

	/**
	 * Record on an order that TaxJar answered for it and taxed none of it.
	 *
	 * Such an order has no tax lines, so WooCommerce's rate table would tax it on its
	 * next recalculation. With this record, a recalculation that changes nothing keeps it
	 * at no tax, as its 0% tax lines did before items that are not taxed stopped getting
	 * them. An edit that changes what the tax is based on asks TaxJar, as on any order that
	 * is not locked. Without an answer, only what the edit added or raised is taxed, at the
	 * saved rates (see untax_lines_answered_with_no_tax()). The record goes once the order
	 * has other tax than that.
	 *
	 * @internal Hooked to woocommerce_order_after_calculate_totals, after
	 *           restore_order_taxes_after_recalculation().
	 *
	 * @param bool              $and_taxes Whether taxes were recalculated. Unused.
	 * @param WC_Abstract_Order $order     The order whose totals were recalculated. A refund comes here too.
	 *
	 * @since 3.7.8
	 */
	public function record_no_tax_charged( $and_taxes, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// Kept for the request: the admin Recalculate totals the order once while saving its
		// items and again after taxing them.
		$answered = $this->order_was_answered( $order );
		$this->update_no_tax_charged( $order, $answered );

		// The tax service answered, so no earlier lookup is left to ask again.
		if ( $answered && ! isset( $this->orders_unanswered_in_request[ (int) $order->get_id() ] ) && ( $order->meta_exists( self::LOOKUP_UNANSWERED_META_KEY ) || $order->meta_exists( self::TAX_BEFORE_SAVED_RATES_META_KEY ) || $order->meta_exists( self::KEPT_TAX_NOTED_META_KEY ) ) ) {
			$this->unmark_unanswered_lookup( $order );
		}
	}

	/**
	 * Whether a TaxJar answer was applied to an order, or to one of its items, in this
	 * request.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_was_answered( WC_Order $order ) {
		if ( isset( $this->orders_answered_in_request[ (int) $order->get_id() ] ) ) {
			return true;
		}

		foreach ( $order->get_items() as $item ) {
			if ( isset( $this->order_items_answered_in_request[ spl_object_id( $item ) ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Record on an order created at checkout whether TaxJar taxed none of it. See
	 * record_no_tax_charged(). A subscription records its own recurring cart's lookup
	 * instead (see record_subscription_lookup_at_checkout()).
	 *
	 * @internal Hooked to woocommerce_checkout_create_order, before the save.
	 *
	 * @param WC_Order $order The order being created.
	 *
	 * @since 3.7.8
	 */
	public function record_no_tax_charged_at_checkout( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->update_no_tax_charged( $order, ! empty( $this->response_line_items ) );
	}

	/**
	 * Remember how a WooCommerce Subscriptions recurring cart's lookup went. See
	 * record_subscription_lookup_at_checkout().
	 *
	 * @param string      $recurring_cart_key The recurring cart's key.
	 * @param array|false $taxes              What calculate_taxes_by_location() returned.
	 * @param bool        $unanswered         Whether the tax service did not answer.
	 */
	private function record_recurring_cart_lookup( $recurring_cart_key, $taxes, $unanswered ) {
		if ( is_array( $taxes ) && ! empty( $taxes['line_items'] ) ) {
			$lookup = 'answered';
		} else {
			$lookup = $unanswered ? 'unanswered' : 'none';
		}

		$this->recurring_cart_lookups[ $recurring_cart_key ] = $lookup;
	}

	/**
	 * Record on a subscription created at checkout what its own recurring cart's lookup
	 * gave.
	 *
	 * Subscriptions creates a subscription from its recurring cart, which is looked up on
	 * its own at the renewal price, after copying the order's meta to it. The order's "no
	 * tax charged" record, and the main cart's answers, say nothing about the
	 * subscription's lines: with a free trial the order is $0, and the renewals are not.
	 * So the subscription keeps the record only when its recurring cart was answered with
	 * no tax (see update_no_tax_charged()). When the tax service did not answer for the
	 * recurring cart, the subscription is marked so that its next recalculation asks
	 * again, and each renewal it makes until then is looked up (see
	 * look_up_renewal_of_unanswered_subscription()).
	 *
	 * Hooked to woocommerce_checkout_create_subscription by init(), before the save.
	 *
	 * @param WC_Order|mixed $subscription The subscription being created.
	 * @param mixed          $posted_data  The checkout's posted data. Unused.
	 * @param mixed          $order        The order placed. Unused.
	 * @param WC_Cart|mixed  $cart         The recurring cart the subscription is made from.
	 */
	private function record_subscription_lookup_at_checkout( $subscription, $posted_data = null, $order = null, $cart = null ) {
		if ( ! $subscription instanceof WC_Order ) {
			return;
		}

		$recurring_cart_key = is_object( $cart ) && ! empty( $cart->recurring_cart_key ) ? (string) $cart->recurring_cart_key : '';
		$lookup             = $this->recurring_cart_lookups[ $recurring_cart_key ] ?? 'none';

		// A record copied from the order is about the order's lines.
		if ( 'answered' !== $lookup && $subscription->meta_exists( self::NO_TAX_CHARGED_META_KEY ) ) {
			$subscription->delete_meta_data( self::NO_TAX_CHARGED_META_KEY );
		}
		$this->update_no_tax_charged( $subscription, 'answered' === $lookup );

		if ( 'unanswered' === $lookup ) {
			$this->mark_unanswered_lookup( $subscription );
		} elseif ( $subscription->meta_exists( self::LOOKUP_UNANSWERED_META_KEY ) || $subscription->meta_exists( self::TAX_BEFORE_SAVED_RATES_META_KEY ) ) {
			// A mark copied from the order holds the order's id.
			$this->unmark_unanswered_lookup( $subscription );
		}
	}

	/**
	 * Look up a renewal order, and its subscription, when the tax service did not answer
	 * the subscription's last lookup.
	 *
	 * Subscriptions copies a renewal's lines and their tax from the subscription and does
	 * not recalculate them, so every renewal would charge the tax the failed lookup left,
	 * $0 when no saved rate applied. The subscription is looked up first, so that later
	 * renewals copy the tax it gets, then the renewal, which is not locked yet. Each is one
	 * TaxJar request. If the tax service still does not answer, both stay marked: the
	 * renewal's next recalculation, and its payment page for a manual renewal, ask again.
	 *
	 * Hooked to wcs_renewal_order_created by init().
	 *
	 * @param WC_Order|mixed $renewal_order The renewal order Subscriptions created.
	 * @param WC_Order|mixed $subscription  Its subscription.
	 * @return WC_Order|mixed The renewal order, unchanged as a value.
	 */
	private function look_up_renewal_of_unanswered_subscription( $renewal_order, $subscription = null ) {
		if ( ! $renewal_order instanceof WC_Order || ! $subscription instanceof WC_Order || ! $renewal_order->get_id() || ! $this->order_records_unanswered_lookup( $subscription ) ) {
			return $renewal_order;
		}

		$this->look_up_unanswered_order( $subscription );

		$this->mark_unanswered_lookup( $renewal_order );
		if ( $this->order_tax_is_locked( $renewal_order ) ) {
			$renewal_order->save_meta_data();
		} else {
			$this->look_up_unanswered_order( $renewal_order );
		}

		return $renewal_order;
	}

	/**
	 * Whether a subscription's tax line is of a rate row a TaxJar lookup wrote. See
	 * SubscriptionTaxLineCorrection.
	 *
	 * Nothing stores which rows a lookup wrote, so a row is known by its name, as
	 * remove_stale_components() knows it: a lookup gives each tax TaxJar answers a name
	 * such as "NEW YORK NEW YORK : State Tax", and the 0% row beside a merchant's
	 * state-wide rate a name that ends with "Manual Rate Nullified (Automated Taxes)".
	 * When the row is still in the table it also has to be limited to a postcode or
	 * city, as the rows a lookup writes are: a merchant's state-wide row named
	 * "State Tax" is theirs. A lookup can delete a row its answers no longer name (see
	 * remove_stale_components()); the tax line's own label is read then.
	 *
	 * "VAT" is never taken as a lookup's: a merchant's own VAT rows have that name too,
	 * and a merchant's 0% rate can be a legal 0% rate, such as UK zero-rated food.
	 *
	 * @param mixed $tax_line A tax line of a subscription.
	 * @return bool
	 */
	private function is_lookup_tax_line( $tax_line ) {
		if ( ! $tax_line instanceof WC_Order_Item_Tax ) {
			return false;
		}

		$row = WC_Tax::_get_tax_rate( $tax_line->get_rate_id() );
		if ( is_array( $row ) ) {
			return self::is_lookup_rate_name( (string) $row['tax_rate_name'] ) && $this->rate_row_is_limited_to_places( (int) $row['tax_rate_id'] );
		}

		return self::is_lookup_rate_name( (string) $tax_line->get_label() );
	}

	/**
	 * Whether a rate row's name is one a lookup gives the rows it writes, in the site's
	 * language or in English. See is_lookup_tax_line().
	 *
	 * The name was saved in the language of the request that wrote the row before rows
	 * were named in the site's language (see get_rate_name_words()), so English, the
	 * language most of those requests ran in, is taken too. Case does not matter: rows
	 * outside the US are named in upper case.
	 *
	 * @param string $name Rate row name, or a tax line's label.
	 * @return bool
	 */
	private static function is_lookup_rate_name( $name ) {
		$words = self::get_rate_name_words();

		foreach ( array_unique( array( $words['nullified'], 'Manual Rate Nullified (Automated Taxes)' ) ) as $label ) {
			if ( '' !== $label && substr( $name, -strlen( $label ) ) === $label ) {
				return true;
			}
		}

		// A US row's name starts with its county and city: "NEW YORK NEW YORK : State Tax".
		$parts = explode( ' : ', $name );
		$tax   = trim( (string) end( $parts ) );

		foreach ( self::LOOKUP_RATE_COMPONENTS as $component ) {
			foreach ( array_unique( array( $words['tax'], 'Tax' ) ) as $word ) {
				if ( 0 === strcasecmp( $tax, ucwords( str_replace( '_', ' ', $component ) ) . ' ' . $word ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a rate row is limited to a postcode or a city, as the rows a lookup writes are.
	 *
	 * @param int $rate_id Rate row id.
	 * @return bool
	 */
	private function rate_row_is_limited_to_places( $rate_id ) {
		global $wpdb;

		// WooCommerce has no API that reads a row's locations. Not cached: a lookup in the
		// same request can change them.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$places = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id = %d AND location_type IN ( 'postcode', 'city' )",
				$rate_id
			)
		);

		return 0 < (int) $places;
	}

	/**
	 * Whether the tax service did not answer a subscription's last lookup, so that its
	 * renewal asks TaxJar for it (see look_up_renewal_of_unanswered_subscription()).
	 * SubscriptionTaxLineCorrection leaves such a subscription alone.
	 *
	 * @param mixed $subscription The subscription.
	 * @return bool
	 */
	private function subscription_awaits_lookup( $subscription ) {
		return $subscription instanceof WC_Order && $this->order_records_unanswered_lookup( $subscription );
	}

	/**
	 * Record "no tax charged" on a subscription SubscriptionTaxLineCorrection left with no
	 * tax lines, and on the renewal order being created from it.
	 *
	 * Its $0 tax lines said the same: on a recalculation that changes nothing, they kept
	 * it at no tax where the store's saved rates would tax it. The renewal order copied
	 * the subscription's meta before its items, so it gets the record here too. An edit
	 * that changes what the tax is based on still asks TaxJar, as on any order that is
	 * not locked (see order_needs_tax_lookup()).
	 *
	 * Not when the tax service did not answer the subscription's last lookup: its tax is
	 * not known (see subscription_awaits_lookup()).
	 *
	 * @param mixed $subscription The subscription.
	 * @param mixed $renewal      The renewal order being created, or null.
	 */
	private function record_no_tax_charged_on_corrected_subscription( $subscription, $renewal = null ) {
		if ( ! $subscription instanceof WC_Order || $subscription->get_taxes() || $this->order_records_unanswered_lookup( $subscription ) ) {
			return;
		}

		$subscription->update_meta_data( self::NO_TAX_CHARGED_META_KEY, 'yes' );
		$subscription->save_meta_data();

		if ( $renewal instanceof WC_Order && $renewal->get_id() && ! $renewal->get_taxes() ) {
			$renewal->update_meta_data( self::NO_TAX_CHARGED_META_KEY, 'yes' );
			$renewal->save_meta_data();
		}
	}

	/**
	 * Log a failure, whether or not logging is on.
	 *
	 * @param mixed $message Message.
	 */
	private function log_failure( $message ) {
		$this->logger->log( is_scalar( $message ) ? (string) $message : wp_json_encode( $message ), 'WCS Tax', true );
	}

	/**
	 * Set or remove the "no tax charged" record on an order. Saved with the order.
	 *
	 * An order with tax loses it, unless a REST or app edit without an answer stored what the
	 * tax service had answered for (see save_answered_tax_base()).
	 *
	 * @param WC_Order $order    The order.
	 * @param bool     $answered Whether a TaxJar answer was applied to it.
	 */
	private function update_no_tax_charged( WC_Order $order, $answered ) {
		if ( $order->get_taxes() ) {
			if ( $order->meta_exists( self::NO_TAX_CHARGED_META_KEY ) && ( $answered || null === $this->get_order_tax_base_edits( $order )['answered'] ) ) {
				$order->delete_meta_data( self::NO_TAX_CHARGED_META_KEY );
			}
			return;
		}

		if ( $answered ) {
			$order->update_meta_data( self::NO_TAX_CHARGED_META_KEY, 'yes' );
		}
	}

	/**
	 * Whether TaxJar answered for an order and taxed none of it. See record_no_tax_charged().
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_records_no_tax_charged( WC_Order $order ) {
		return 'yes' === $order->get_meta( self::NO_TAX_CHARGED_META_KEY );
	}

	/**
	 * Whether the tax service did not answer the last lookup of this order's tax. See
	 * LOOKUP_UNANSWERED_META_KEY.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function order_records_unanswered_lookup( WC_Order $order ) {
		return $order->get_id() && (string) $order->get_id() === (string) $order->get_meta( self::LOOKUP_UNANSWERED_META_KEY );
	}
}
