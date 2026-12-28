import type { Page } from '@playwright/test';

// The pickup location is in another town than the store (Austin 78701) and the
// customer (Houston 77002), so a request for the wrong one of the three shows.
export const PICKUP_CITY = 'Round Rock';
export const PICKUP_ZIP = '78664';
export const SHIPPING_COST = 10;

const PRODUCT_SKU = 'e2e-pickup-product';

interface ApiFetchWindow {
	wp?: {
		apiFetch?: < T >( options: {
			path: string;
			method?: string;
			data?: unknown;
		} ) => Promise< T >;
	};
}

export interface PickupStore {
	productId: number;
	checkoutPageId: number;
}

/**
 * Turn on local pickup with one location, add a flat rate for delivery, and create a
 * product that needs shipping.
 * Run after ensureStoreProvisioned(), which refuses to change a real store.
 *
 * @param page Playwright page to drive.
 */
export const ensurePickupLocation = async (
	page: Page
): Promise< PickupStore > => {
	await page.goto( 'wp-admin/admin.php?page=wc-settings&tab=tax' );
	await page.waitForFunction(
		() => Boolean( ( window as ApiFetchWindow ).wp?.apiFetch ),
		undefined,
		{ timeout: 30_000 }
	);

	return page.evaluate(
		async ( args ) => {
			const call = async < T >( path: string, method = 'GET', data?: unknown ) => {
				try {
					return await ( window as ApiFetchWindow ).wp!.apiFetch!< T >( {
						path,
						method,
						data,
					} );
				} catch ( err ) {
					throw new Error( `apiFetch ${ method } ${ path } failed: ${ JSON.stringify( err ) }` );
				}
			};

			await call( '/wc/v3/pickup-locations', 'POST', {
				pickup_location_settings: {
					enabled: 'yes',
					title: 'Pickup',
					tax_status: 'taxable',
					cost: String( args.cost ),
				},
				pickup_locations: [
					{
						name: 'E2E pickup shop',
						enabled: true,
						details: '',
						address: {
							address_1: '1 Pickup Rd',
							city: args.city,
							state: 'TX',
							postcode: args.zip,
							country: 'US',
						},
					},
				],
			} );

			// Zone 0 is "Locations not covered by your other zones".
			const methods = await call< Array< { method_id: string } > >(
				'/wc/v3/shipping/zones/0/methods'
			);
			if ( ! methods.some( ( { method_id } ) => method_id === 'flat_rate' ) ) {
				await call( '/wc/v3/shipping/zones/0/methods', 'POST', {
					method_id: 'flat_rate',
					settings: { cost: String( args.cost ) },
				} );
			}

			const productData = {
				name: 'E2E Pickup Product',
				type: 'simple',
				regular_price: '100',
				sku: args.sku,
				virtual: false,
				tax_status: 'taxable',
				status: 'publish',
				sold_individually: true,
			};
			const found = await call< Array< { id: number } > >( `/wc/v3/products?sku=${ args.sku }` );
			const product = found[ 0 ]
				? await call< { id: number } >( `/wc/v3/products/${ found[ 0 ].id }`, 'PUT', productData )
				: await call< { id: number } >( '/wc/v3/products', 'POST', productData );

			// Pickup locations work only while the store's own checkout page has the block.
			const setting = await call< { value: string } >(
				'/wc/v3/settings/advanced/woocommerce_checkout_page_id'
			);
			const checkout = await call< { content: { raw: string } } >(
				`/wp/v2/pages/${ setting.value }?context=edit`
			);
			if ( ! checkout.content.raw.includes( 'wp:woocommerce/checkout' ) ) {
				throw new Error( 'The store checkout page does not have the Checkout block.' );
			}

			return { productId: product.id, checkoutPageId: Number( setting.value ) };
		},
		{ city: PICKUP_CITY, zip: PICKUP_ZIP, cost: SHIPPING_COST, sku: PRODUCT_SKU }
	);
};

/**
 * Turn local pickup off again, so other specs see the store without it.
 *
 * @param page Playwright page to drive.
 */
export const disablePickup = async ( page: Page ): Promise< void > => {
	await page.goto( 'wp-admin/admin.php?page=wc-settings&tab=tax' );
	await page.waitForFunction( () =>
		Boolean( ( window as ApiFetchWindow ).wp?.apiFetch )
	);
	await page.evaluate( async () => {
		await ( window as ApiFetchWindow ).wp!.apiFetch!( {
			path: '/wc/v3/pickup-locations',
			method: 'POST',
			data: { pickup_location_settings: { enabled: 'no' }, pickup_locations: [] },
		} );
	} );
};
