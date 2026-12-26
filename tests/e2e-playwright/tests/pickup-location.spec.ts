import { test, expect, type Page } from '@playwright/test';
import { ADMIN_STORAGE_STATE_PATH } from '../utils/paths';
import { expectNoPhpErrors } from '../utils/php-errors';
import { enableAutomatedTaxes } from '../utils/automated-taxes';
import { getOrder } from '../utils/orders';
import {
	CUSTOMER_CITY,
	CUSTOMER_ZIP,
	ensureStoreProvisioned,
} from '../utils/provisioning';
import { armStub, getStubStatus, resetStub } from '../utils/stub-api';
import {
	PICKUP_CITY,
	PICKUP_ZIP,
	disablePickup,
	ensurePickupLocation,
	type PickupStore,
} from '../utils/pickup-location';

// The Checkout block with a pickup location in another town than the store. The stub
// answers 7.25% at the location's ZIP and 8.25% anywhere else, so an order taxed at the
// store shows 8.25. Product 100, shipping or pickup 10, shipping not taxed.

let store: PickupStore;

const openCheckout = async ( page: Page, delivery: RegExp ) => {
	await page.goto( `?add-to-cart=${ store.productId }` );
	await page.goto( `?page_id=${ store.checkoutPageId }` );
	await expectNoPhpErrors( page );
	await page
		.locator( '.wc-block-checkout__shipping-method-option', { hasText: delivery } )
		.click();
};

const placeOrder = async ( page: Page, total: string ) => {
	await page.locator( 'input[type="radio"][value="cheque"]' ).check();
	await expect(
		page
			.locator( '.wc-block-components-totals-footer-item-tax-value:visible' )
			.first()
	).toContainText( total );
	await page.locator( '.wc-block-components-checkout-place-order-button' ).click();
	await page.waitForURL( /order-received[=/]\d+/, {
		timeout: 60_000,
		waitUntil: 'commit',
	} );
	return Number( /order-received[=/](\d+)/.exec( page.url() )?.[ 1 ] );
};

// Where TaxJar was last asked about.
const lastLookup = async ( page: Page ) => {
	const { requests } = await getStubStatus( page );
	const body = requests.filter( ( { path } ) => path === 'taxjar/v2/taxes' ).pop()?.body;
	return { zip: body?.to_zip, city: String( body?.to_city ).toUpperCase() };
};

// Check payments puts the order on hold, so it can still be recalculated.
const recalculate = async ( page: Page, orderId: number ) => {
	await page.goto( `wp-admin/post.php?post=${ orderId }&action=edit` );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	const saved = page.waitForResponse( ( response ) =>
		( response.request().postData() ?? '' ).includes( 'woocommerce_calc_line_taxes' )
	);
	await page.locator( 'button.calculate-action' ).click();
	expect( ( await saved ).ok() ).toBe( true );
};

test.describe( 'Checkout block pickup location', () => {
	test.beforeAll( async ( { browser }, testInfo ) => {
		await ensureStoreProvisioned( browser, testInfo.project.use.baseURL! );
	} );

	test.beforeEach( async ( { page } ) => {
		await armStub( page );
		await resetStub( page );
		await enableAutomatedTaxes( page );
		store = await ensurePickupLocation( page );
	} );

	test.afterAll( async ( { browser }, testInfo ) => {
		const context = await browser.newContext( {
			baseURL: testInfo.project.use.baseURL,
			storageState: ADMIN_STORAGE_STATE_PATH,
		} );
		await disablePickup( await context.newPage() );
		await context.close();
	} );

	test( 'taxes a pickup at the location, and Recalculate keeps the tax', async ( { page } ) => {
		await openCheckout( page, /pickup/i );
		await page.locator( 'input[type="radio"][value="pickup_location:0"]' ).check();

		const orderId = await placeOrder( page, '117.25' );
		expect( await getOrder( page, orderId ) ).toMatchObject( {
			total: '117.25',
			total_tax: '7.25',
		} );
		expect( await lastLookup( page ) ).toEqual( {
			zip: PICKUP_ZIP,
			city: PICKUP_CITY.toUpperCase(),
		} );

		await recalculate( page, orderId );
		expect( await getOrder( page, orderId ) ).toMatchObject( {
			total: '117.25',
			total_tax: '7.25',
		} );
	} );

	test( 'taxes a delivery at the customer, and Recalculate keeps the tax', async ( { page } ) => {
		await openCheckout( page, /ship/i );

		const orderId = await placeOrder( page, '118.25' );
		expect( await getOrder( page, orderId ) ).toMatchObject( {
			total: '118.25',
			total_tax: '8.25',
		} );
		expect( await lastLookup( page ) ).toEqual( {
			zip: CUSTOMER_ZIP,
			city: CUSTOMER_CITY.toUpperCase(),
		} );

		await recalculate( page, orderId );
		expect( await getOrder( page, orderId ) ).toMatchObject( {
			total: '118.25',
			total_tax: '8.25',
		} );
	} );
} );
