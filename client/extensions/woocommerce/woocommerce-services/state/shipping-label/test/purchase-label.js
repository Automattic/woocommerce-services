/** @format */

/**
 * External dependencies
 */
import { expect } from 'chai';

/**
 * Internal dependencies
 */
import { errorNotice } from 'state/notices/actions';
import { items as noticeItems } from 'state/notices/reducer';
import * as api from 'woocommerce/woocommerce-services/api';
import initializeLabelsState from 'woocommerce/woocommerce-services/lib/initialize-labels-state';
import { confirmPackages, purchaseLabel, updatePackageWeight, updateRate } from '../actions';
import reducer from '../reducer';
import { canPurchase, getFormErrors, getForm, getSelectedRateCount, getTotalPriceBreakdown } from '../selectors';

const orderId = 1;
const siteId = 10;
const address = {
	name: 'Test', address: '1 Main St', city: 'Austin', state: 'TX',
	postcode: '78701', country: 'US', phone: '5125550100',
};
const box = id => ( {
	id, box_id: 'custom', length: 5, width: 5, height: 5, weight: 1,
	items: [ { product_id: 1, name: 'Shirt', quantity: 1, weight: 1, value: 10, hs_tariff_number: '610910' } ],
} );
const priority = { service_id: 'Priority', carrier_id: 'usps', title: 'Priority', shipment_id: 'shp_1', rate_id: 'a', rate: 10 };
const express = { ...priority, service_id: 'Express', title: 'Express', rate_id: 'b', rate: 15 };
const ground = { service_id: 'Ground', carrier_id: 'ups', title: 'Ground', shipment_id: 'shp_2', rate_id: 'c', rate: 12 };
const quotes = {
	first: {
		default: { rates: [ priority, express ] },
		signature_required: { rates: [ { ...priority, shipment_id: 'shp_sig', rate_id: 'sig', rate: 13 } ] },
		adult_signature_required: { rates: [ { ...priority, shipment_id: 'shp_adult', rate_id: 'adult', rate: 16 } ] },
	},
	second: { default: { rates: [ ground ] } },
};

describe( 'Shipping label purchase', () => {
	let post, dispatch, getState, notices, labelSettings;
	const noticeTexts = () => Object.values( notices ).map( notice => notice.text );

	beforeEach( () => {
		post = jest.spyOn( api, 'post' ).mockResolvedValue( { rates: quotes } );
		labelSettings = {
			data: { use_last_service: true },
			meta: { user: { last_service_id: 'Priority', last_carrier_id: 'usps' } },
		};
		let shippingLabel = {
			[ orderId ]: initializeLabelsState( {
				formData: {
					origin: address, destination: address, origin_normalized: true, destination_normalized: true,
					selected_packages: { first: box( 'first' ), second: box( 'second' ) },
					rates: { selected: {} },
				},
			} ),
		};
		getState = () => ( {
			extensions: { woocommerce: { woocommerceServices: { [ siteId ]: { shippingLabel, labelSettings } } } },
		} );
		notices = {};
		dispatch = action => {
			if ( 'function' === typeof action ) {
				return action( dispatch, getState );
			}
			notices = noticeItems( notices, action );
			shippingLabel = reducer( shippingLabel, action );
		};
	} );

	afterEach( () => post.mockRestore() );

	it( 'requires an offered international rate after the last domestic service disappears', async () => {
		const form = getForm( getState(), orderId, siteId );
		const destination = { ...address, country: 'CA', state: 'ON', city: 'Toronto', postcode: 'M5V 2T6' };
		form.destination = { ...form.destination, values: destination, normalized: destination };
		const international = { ...priority, service_id: 'PriorityMailInternational' };
		post.mockResolvedValueOnce( {
			rates: {
				first: { default: { rates: [ international, { ...express, service_id: 'PriorityMailExpressInternational' } ] } },
				second: { default: { rates: [ { ...international, shipment_id: 'shp_2', rate_id: 'c' } ] } },
			},
		} );
		await dispatch( confirmPackages( orderId, siteId ) );
		expect( getFormErrors( getState(), orderId, siteId ).rates ).to.eql( {
			first: [ 'Please choose a rate' ], second: [],
		} );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		dispatch( updateRate( orderId, siteId, 'first', international.service_id, 'usps', false ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );
	} );

	it( 'only preselects the sole UPS rate when Use the last service is off', async () => {
		labelSettings.data.use_last_service = false;
		await dispatch( confirmPackages( orderId, siteId ) );
		expect( getForm( getState(), orderId, siteId ).rates.values ).to.eql( {
			first: '',
			second: { serviceId: 'Ground', carrierId: 'ups', signatureRequired: false },
		} );
		expect( getSelectedRateCount( getForm( getState(), orderId, siteId ).rates ) ).to.equal( 1 );
		const { prices } = getTotalPriceBreakdown( getState(), orderId, siteId );
		expect( prices ).to.have.lengthOf( 1 );
		expect( prices[ 0 ] ).to.include( { packageNumber: 2, carrierId: 'ups', rateWithDiscount: 12 } );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		dispatch( updateRate( orderId, siteId, 'first', 'Express', 'usps', false ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );
		expect( getSelectedRateCount( getForm( getState(), orderId, siteId ).rates ) ).to.equal( 2 );
	} );

	it( 'blocks the entire purchase and refreshes the rates if one selection goes stale', async () => {
		await dispatch( confirmPackages( orderId, siteId ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );
		dispatch( updateRate( orderId, siteId, 'second', 'Priority', 'usps', false ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		expect( getFormErrors( getState(), orderId, siteId ).rates.second ).to.eql( [ 'Please choose a rate' ] );

		post.mockClear();
		await dispatch( purchaseLabel( orderId, siteId ) );
		expect( post.mock.calls.map( call => call[ 1 ] ) ).to.eql( [ api.url.getLabelRates( orderId ) ] );
		expect( noticeTexts() ).to.eql( [ 'The shipping rate that was selected is no longer available. Please choose a rate and try again.' ] );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );
	} );

	it( 'submits the selected signature and UPS rates, then revalidates after a failed purchase', async () => {
		await dispatch( confirmPackages( orderId, siteId ) );
		dispatch( updateRate( orderId, siteId, 'first', 'Priority', 'usps', 'signature_required' ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );

		post.mockClear().mockRejectedValueOnce( 'Purchase failed' ).mockResolvedValueOnce( {
			rates: { ...quotes, first: { default: { rates: [ express, ground ] } } },
		} );
		await dispatch( purchaseLabel( orderId, siteId ) );
		expect( post.mock.calls.map( call => call[ 1 ] ) ).to.eql( [
			api.url.orderLabels( orderId ), api.url.getLabelRates( orderId ),
		] );
		const [ first, second ] = post.mock.calls[ 0 ][ 2 ].packages;
		expect( first ).to.include( { carrier_id: 'usps', shipment_id: 'shp_sig', rate_id: 'sig' } );
		expect( second ).to.include( { carrier_id: 'ups', shipment_id: 'shp_2', rate_id: 'c' } );
		expect( noticeTexts() ).to.eql( [ 'Purchase failed' ] );
		expect( getForm( getState(), orderId, siteId ).isSubmitting ).to.equal( false );
		expect( getFormErrors( getState(), orderId, siteId ).rates.first ).to.eql( [ 'Please choose a rate' ] );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
	} );

	it( 'clears only the previous purchase error when retrying with fresh rates', async () => {
		await dispatch( confirmPackages( orderId, siteId ) );
		dispatch( errorNotice( 'Unrelated error' ) );
		post.mockRejectedValueOnce( 'Invalid customs description' );
		await dispatch( purchaseLabel( orderId, siteId ) );
		expect( noticeTexts() ).to.eql( [ 'Unrelated error', 'Invalid customs description' ] );

		let noticesAtRetry;
		post.mockImplementationOnce( () => {
			noticesAtRetry = noticeTexts();
			return Promise.reject( 'Carrier unavailable' );
		} );
		await dispatch( purchaseLabel( orderId, siteId ) );
		expect( noticesAtRetry ).to.eql( [ 'Unrelated error' ] );
		expect( noticeTexts() ).to.eql( [ 'Unrelated error', 'Carrier unavailable' ] );
	} );

	it( 'excludes unpurchasable rates without borrowing another carrier’s shipment ID', async () => {
		const incomplete = { ...priority, shipment_id: undefined };
		post.mockResolvedValueOnce( {
			rates: {
				first: {
					default: { shipment_id: ground.shipment_id, rates: [ incomplete, ground, express ] },
					signature_required: { rates: [ { ...express, shipment_id: '' } ] },
				},
				second: { default: { rates: [ { ...ground, rate_id: undefined } ] } },
			},
		} );
		await dispatch( confirmPackages( orderId, siteId ) );
		const { available, values } = getForm( getState(), orderId, siteId ).rates;
		expect( available.first.default.rates ).to.eql( [ ground, express ] );
		expect( available.first.signature_required.rates ).to.eql( [] );
		expect( values.first ).to.equal( '' );
		expect( values.second.carrierId ).to.equal( 'ups' );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		dispatch( updateRate( orderId, siteId, 'first', 'Express', 'usps', false ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( true );
	} );

	it( 'does not select a sole rate without a shipment ID or submit it for purchase', async () => {
		post.mockResolvedValueOnce( {
			rates: { ...quotes, second: { default: { rates: [ { ...ground, shipment_id: null } ] } } },
		} );
		await dispatch( confirmPackages( orderId, siteId ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		expect( getFormErrors( getState(), orderId, siteId ).rates.second[ 0 ] ).to.contain( 'No rates available' );
		post.mockClear();
		await dispatch( purchaseLabel( orderId, siteId ) );
		expect( post.mock.calls.map( call => call[ 1 ] ) ).to.eql( [ api.url.getLabelRates( orderId ) ] );
	} );

	it( 'requires a quote for every package, even when the response omits one', async () => {
		post.mockResolvedValueOnce( { rates: { first: quotes.first } } );
		await dispatch( confirmPackages( orderId, siteId ) );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
		expect( getFormErrors( getState(), orderId, siteId ).rates.second[ 0 ] ).to.contain( 'No rates available' );
	} );

	it( 'ignores quotes that arrive after a package weight changes', async () => {
		const pending = dispatch( confirmPackages( orderId, siteId ) );
		dispatch( updatePackageWeight( orderId, siteId, 'first', 2 ) );
		await pending;
		expect( getForm( getState(), orderId, siteId ).rates.available ).to.eql( {} );
		expect( canPurchase( getState(), orderId, siteId ) ).to.equal( false );
	} );

	it( 'uses the latest request even when two rate requests have identical inputs', async () => {
		post.mockResolvedValueOnce( { rates: { ...quotes, first: { default: { rates: [ express ] } } } } );
		const earlier = dispatch( confirmPackages( orderId, siteId ) );
		const latest = dispatch( confirmPackages( orderId, siteId ) );
		await Promise.all( [ earlier, latest ] );
		expect( getForm( getState(), orderId, siteId ).rates.values.first ).to.eql( {
			serviceId: 'Priority', carrierId: 'usps',
		} );
	} );
} );
