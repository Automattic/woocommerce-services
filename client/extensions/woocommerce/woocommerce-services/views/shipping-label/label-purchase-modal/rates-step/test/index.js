/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { expect } from 'chai';
import { configure, shallow } from 'enzyme';
import Adapter from 'enzyme-adapter-react-16';
import { translate } from 'i18n-calypso';

/**
 * Internal dependencies
 */
import { RatesStep } from '../index';
import LocalizedShippingRates, { ShippingRates } from '../list';
import ShippingRate from '../shipping-rate';

configure( { adapter: new Adapter() } );

describe( 'RatesStep', () => {
	it( 'selects and prices only the matching carrier when two offer the same service ID', () => {
		const usps = { service_id: 'Express', carrier_id: 'usps', title: 'USPS - Express', rate_id: 'a', rate: 10 };
		const ups = { service_id: 'Express', carrier_id: 'ups', title: 'UPS - Express', rate_id: 'b', rate: 20 };
		const wrapper = shallow( <RatesStep
			siteId={ 10 }
			orderId={ 1000 }
			form={ { packages: { selected: { box: {} }, saved: true } } }
			allPackages={ {} }
			values={ { box: { serviceId: 'Express', carrierId: 'ups', signatureRequired: 'signature_required' } } }
			available={ { box: {
				default: { rates: [ usps, ups ] },
				signature_required: { rates: [ { ...usps, rate: 11 }, { ...ups, rate: 23 } ] },
				adult_signature_required: { rates: [ { ...usps, rate: 15 } ] },
			} } }
			errors={ {} }
			ratesTotal={ 23 }
			translate={ translate }
			toggleStep={ jest.fn() }
			updateRate={ jest.fn() }
			shippingMethod=""
		/> );
		const list = shallow( <ShippingRates { ...wrapper.find( LocalizedShippingRates ).props() } /> );
		const rows = list.find( ShippingRate );
		expect( rows.map( row => row.prop( 'isSelected' ) ) ).to.eql( [ false, true ] );
		const options = rows.at( 1 ).prop( 'signatureRates' );
		expect( options.signature_required.optionNetCost ).to.equal( 3 );
		expect( options ).not.to.have.property( 'adult_signature_required' );
		expect( wrapper.prop( 'summary' ) ).to.equal( 'UPS - Express: $23.00' );
	} );

	it( 'preselects a single rate with its carrier', () => {
		const updateRate = jest.fn();
		const rate = {
			service_id: 'Ground',
			carrier_id: 'ups',
			rate: 10,
		};

		shallow( <RatesStep
			siteId={ 10 }
			orderId={ 1000 }
			form={ { packages: { selected: { box_1: {} }, saved: true } } }
			allPackages={ {} }
			values={ { box_1: '' } }
			available={ { box_1: { default: { rates: [ rate ] } } } }
			errors={ {} }
			ratesTotal={ 0 }
			translate={ text => text }
			toggleStep={ jest.fn() }
			updateRate={ updateRate }
			shippingMethod=""
			shippingCost={ 0 }
		/> );

		expect( updateRate.mock.calls ).to.deep.equal( [
			[ 1000, 10, 'box_1', 'Ground', 'ups', false ],
		] );
	} );
} );
