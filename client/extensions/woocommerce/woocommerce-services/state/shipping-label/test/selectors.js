/** @format */

/**
 * External dependencies
 */
import { expect } from 'chai';

/**
 * Internal dependencies
 */
import {
	getRatesErrors,
	getRawAddressErrors,
	getSelectedRate,
	getTotalPriceBreakdown,
	hasSelectedRates,
	isAddressUsable,
} from '../selectors';

describe( '#getRatesErrors', () => {
	// when there are selected rates
	// the values match `service_id` in the rate object
	const firstBoxSelectedValues = {
		serviceId: 'Priority', carrierId: 'usps', signatureRequired: false,
	};
	const secondBoxSelectedValues = {
		serviceId: 'Express', carrierId: 'usps', signatureRequired: false,
	};

	// rates when there are no server errors, for each box
	const firstBoxRatesWithNoServerErrors = {
		box_1: {
			default: {
				shipment_id: 'shp_1',
				rates: [
					{
						rate_id: 'rate_box_1_a',
						service_id: 'Priority',
						carrier_id: 'usps',
						title: 'USPS - Priority Mail',
						rate: 10,
						is_selected: true,
					},
					{
						rate_id: 'rate_box_1_b',
						service_id: 'Express',
						carrier_id: 'usps',
						title: 'USPS - Express Mail',
						rate: 11,
						is_selected: false,
					},
				],
				errors: [],
			}
		},
	};
	const secondBoxRatesWithNoServerErrors = {
		box_2: {
			default: {
				shipment_id: 'shp_2',
				rates: [
					{
						rate_id: 'rate_box_2_a',
						service_id: 'Priority',
						carrier_id: 'usps',
						title: 'USPS - Priority Mail',
						rate: 20,
						is_selected: false,
					},
					{
						rate_id: 'rate_box_2_b',
						service_id: 'Express',
						carrier_id: 'usps',
						title: 'USPS - Express Mail',
						rate: 21,
						is_selected: true,
					},
				],
				errors: [],
			}
		},
	};

	// rates when there are server errors
	const firstBoxRatesWithError = {
		box_1: {
			default: {
				rates: [],
				errors: [
					{
						code: 'ERROR 1',
						message: 'There was an error!',
					},
				],
			}
		},
	};
	const firstBoxRatesWithUserMessageError = {
		box_1: {
			default: {
				rates: [],
				errors: [
					{
						code: 'ERROR 1',
						userMessage: 'This is a friendly error message!',
					},
				],
			}
		},
	};
	const firstBoxRatesWithErrorButNoErrorMessage = {
		box_1: {
			default: {
				rates: [],
				errors: [
					{
						code: 'ERROR 1',
					},
				],
			}
		},
	};
	const firstBoxRatesWithMultipleErrors = {
		box_1: {
			default: {
				rates: [],
				errors: [
					{
						code: 'ERROR A',
						message: 'Error 1',
					},
					{
						code: 'ERROR B',
						message: 'Error 2',
					},
				],
			}
		},
	};

	describe( 'a box with server errors', () => {
		// i.e. it has an errors array, and an empty rates array

		// `rates` is form.rates in the state
		// `values` is the currently-selected rate in the form
		// an empty string means none is selected
		// `available` is all the available rates for the package/box

		// rates with a message prop in the error object
		const rates = {
			values: {
				box_1: { serviceId: '', signatureRequired: false }
			},
			available: firstBoxRatesWithError,
		};
		const result = getRatesErrors( rates );

		it( 'should return the server error', () => {
			expect( result ).to.eql( {
				box_1: [ 'There was an error!' ],
			} );
		} );

		// rates with a userMessage prop in the error object
		const ratesWithUserMessage = {
			...rates,
			available: firstBoxRatesWithUserMessageError,
		};
		const resultWithUserMessage = getRatesErrors( ratesWithUserMessage );

		it( 'should return the `userMessage` if it exists', () => {
			expect( resultWithUserMessage ).to.eql( {
				box_1: [ 'This is a friendly error message!' ],
			} );
		} );

		// rates with no message or userMessage prop in the error object
		const ratesWithNoMessage = {
			...rates,
			available: firstBoxRatesWithErrorButNoErrorMessage,
		};
		const resultWithErrorAndNoMessage = getRatesErrors( ratesWithNoMessage );

		it( 'should return the the default error message if no error message sent', () => {
			expect( resultWithErrorAndNoMessage ).to.eql( {
				box_1: [ "We couldn't get a rate for this package, please try again." ],
			} );
		} );

		describe( 'multiple errors', () => {
			const ratesWithMultipleErrors = {
				values: {
					box_1: { serviceId: '', signatureRequired: false }
				},
				available: firstBoxRatesWithMultipleErrors,
			};
			const resultWithMultipleErrors = getRatesErrors( ratesWithMultipleErrors );

			it( 'should return all the errors', () => {
				expect( resultWithMultipleErrors ).to.eql( {
					box_1: [ 'Error 1', 'Error 2' ],
				} );
			} );
		} );
	} );

	describe( 'a box with no server errors', () => {
		// i.e. it has a rates array, and an empty errors array

		describe( 'rate is selected', () => {
			const rates = {
				values: {
					box_1: Object.assign( {}, firstBoxSelectedValues ),
				},
				available: firstBoxRatesWithNoServerErrors,
			};
			const result = getRatesErrors( rates );

			it( 'should return no error', () => {
				expect( result ).to.eql( {
					box_1: [],
				} );
			} );
		} );

		describe( 'rate is not selected', () => {
			const rates = {
				values: {
					box_1: { serviceId: '', signatureRequired: false }
				},
				available: firstBoxRatesWithNoServerErrors,
			};
			const result = getRatesErrors( rates );

			it( 'should return an error', () => {
				expect( result ).to.eql( {
					box_1: [ 'Please choose a rate' ],
				} );
			} );
		} );

		describe( 'selected rate is no longer among the available rates', () => {
			// The rates were replaced after the selection was made - an international
			// shipment is not offered the domestic service that is still selected.
			const rates = {
				values: {
					box_1: { serviceId: 'PriorityMailInternational', carrierId: 'usps', signatureRequired: false }
				},
				available: firstBoxRatesWithNoServerErrors,
			};
			const result = getRatesErrors( rates );

			it( 'should return an error', () => {
				expect( result ).to.eql( {
					box_1: [ 'Please choose a rate' ],
				} );
			} );
		} );

		describe( 'selected carrier no longer offers the service', () => {
			const rates = {
				values: {
					box_1: { serviceId: 'Priority', carrierId: 'ups', signatureRequired: false }
				},
				available: firstBoxRatesWithNoServerErrors,
			};

			it( 'should return an error even when another carrier has the same service ID', () => {
				expect( getRatesErrors( rates ) ).to.eql( {
					box_1: [ 'Please choose a rate' ],
				} );
				expect( hasSelectedRates( rates ) ).to.equal( false );
			} );

			it( 'does not guess the carrier when a selection has none', () => {
				expect( getRatesErrors( {
					...rates,
					values: { box_1: { serviceId: 'Priority' } },
				} ) ).to.eql( { box_1: [ 'Please choose a rate' ] } );
			} );
		} );

		describe( 'selected signature rate is no longer available', () => {
			const rates = {
				values: {
					box_1: {
						serviceId: 'Priority',
						carrierId: 'usps',
						signatureRequired: 'signature_required',
					},
				},
				available: {
					box_1: {
						...firstBoxRatesWithNoServerErrors.box_1,
						signature_required: {
							rates: [ firstBoxRatesWithNoServerErrors.box_1.default.rates[ 1 ] ],
							errors: [],
						},
					},
				},
			};

			it( 'should return an error when only the default variant remains', () => {
				expect( getRatesErrors( rates ) ).to.eql( {
					box_1: [ 'Please choose a rate' ],
				} );
			} );

			it( 'should return an error when the signature bucket is gone', () => {
				const ratesWithoutSignatureOptions = {
					...rates,
					available: firstBoxRatesWithNoServerErrors,
				};

				expect( getRatesErrors( ratesWithoutSignatureOptions ) ).to.eql( {
					box_1: [ 'Please choose a rate' ],
				} );
			} );

			it( 'rejects a signature option without its base service', () => {
				const { rates: [ priority, express ] } = firstBoxRatesWithNoServerErrors.box_1.default;
				expect( getRatesErrors( {
					...rates,
					available: {
						box_1: {
							default: { rates: [ express ] },
							signature_required: { rates: [ priority ] },
						},
					},
				} ) ).to.eql( { box_1: [ 'Please choose a rate' ] } );
			} );
		} );
	} );

	describe( 'two boxes: box 1 with server errors, box 2 without', () => {
		describe( 'rate is selected for box 2', () => {
			const rates = {
				values: {
					box_1: { serviceId: '', signatureRequired: false },
					box_2: Object.assign( {}, secondBoxSelectedValues ),
				},
				available: Object.assign( {}, firstBoxRatesWithError, secondBoxRatesWithNoServerErrors ),
			};
			const result = getRatesErrors( rates );

			it( 'should return an error only for the first box', () => {
				expect( result ).to.eql( {
					box_1: [ 'There was an error!' ],
					box_2: [],
				} );
			} );
		} );

		describe( 'rate not selected for box 2', () => {
			const rates = {
				values: {
					box_1: { serviceId: '', signatureRequired: false },
					box_2: { serviceId: '', signatureRequired: false }
				},
				available: Object.assign( {}, firstBoxRatesWithError, secondBoxRatesWithNoServerErrors ),
			};
			const result = getRatesErrors( rates );

			it( 'should return the server error for the first box and the form error for the second', () => {
				expect( result ).to.eql( {
					box_1: [ 'There was an error!' ],
					box_2: [ 'Please choose a rate' ],
				} );
			} );
		} );
	} );
} );

describe( '#getSelectedRate', () => {
	it( 'returns undefined when a package or selection is missing', () => {
		expect( getSelectedRate( {}, 'box_1' ) ).to.equal( undefined );
	} );
} );

describe( 'Shipping label selectors', () => {
	const siteId = 1;
	const orderId = 1;
	const getFullState = labelsState => {
		const countries = [
			{
				code: 'US',
				name: 'United States',
				states: [
					{
						code: 'CA',
						name: 'California',
					},
				],
			},
		];

		return {
			extensions: {
				woocommerce: {
					woocommerceServices: {
						[ siteId ]: {
							shippingLabel: {
								[ orderId ]: labelsState,
							},
						},
					},
					sites: {
						[ siteId ]: {
							data: {
								locations: [
									{
										code: 'NA',
										name: 'North America',
										countries,
									},
								],
							},
						},
					},
				},
			},
		};
	};

	it( 'getTotalPriceBreakdown - returns null if the form is not loaded', () => {
		const state = getFullState( { loaded: false } );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result ).to.eql( null );
	} );

	it( 'getTotalPriceBreakdown - returns null when there are no packages and no rates available', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {},
					available: {},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result ).to.eql( null );
	} );

	it( 'getTotalPriceBreakdown - returns null when there are no rates available', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {
						default_box: { serviceId: '', signatureRequired: false },
					},
					available: {},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result ).to.eql( null );
	} );

	it( 'getTotalPriceBreakdown - returns null when there are no rates selected', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {
						default_box: { serviceId: '', signatureRequired: false },
					},
					available: {
						default_box: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 6.61,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfa',
										retail_rate: 7.8,
										service_id: 'Priority',
										title: 'USPS - Priority Mail',
									},
								],
							}
						},
					},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result ).to.eql( null );
	} );

	it( 'prices the selected carrier and its signature option when service IDs overlap', () => {
		const usps = { service_id: 'Express', carrier_id: 'usps', title: 'USPS - Express', rate: 10, retail_rate: 12 };
		const ups = { service_id: 'Express', carrier_id: 'ups', title: 'UPS - Express', rate: 20, retail_rate: 25 };
		const rates = {
			values: { box: { serviceId: 'Express', carrierId: 'ups', signatureRequired: 'signature_required' } },
			available: {
				box: {
					default: { rates: [ usps, ups ] },
					signature_required: { rates: [ { ...usps, rate: 11 }, { ...ups, rate: 23 } ] },
				},
			},
		};
		const breakdown = getTotalPriceBreakdown( getFullState( { form: { rates } } ), orderId, siteId );
		expect( breakdown.total ).to.equal( 23 );
		expect( breakdown.discount ).to.equal( 5 );
		expect( breakdown.prices[ 0 ].carrierId ).to.equal( 'ups' );
		expect( breakdown.prices[ 0 ].addons[ 0 ].rate ).to.equal( 3 );

		delete rates.available.box.signature_required;
		expect( getTotalPriceBreakdown( getFullState( { form: { rates } } ), orderId, siteId ) ).to.equal( null );
	} );

	it( 'getTotalPriceBreakdown - returns a breakdown when a rate is selected', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {
						default_box: { serviceId: 'Priority', carrierId: 'usps', signatureRequired: false }
					},
					available: {
						default_box: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 6.61,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfa',
										retail_rate: 7.8,
										service_id: 'Priority',
										title: 'USPS - Priority Mail',
									},
								],
							}
						},
					},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result.prices ).to.eql( [ { packageNumber: 1, title: 'USPS - Priority Mail', carrierId: 'usps', carrierTitle: 'USPS', retailRate: 7.8, rateWithDiscount: 6.61, addons: [] } ] );
		expect( result.discount ).to.eql( 1.19 );
		expect( result.total ).to.eql( 6.61 );
	} );

	it( 'getTotalPriceBreakdown - returns a breakdown when one out of many rates is selected', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {
						box1: { serviceId: 'Priority', carrierId: 'usps', signatureRequired: false },
						box2: { serviceId: '', signatureRequired: false },
					},
					available: {
						box1: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 6.61,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfa',
										retail_rate: 7.8,
										service_id: 'Priority',
										title: 'USPS - Priority Mail',
									},
								],
							}
						},
						box2: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 21.18,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfb',
										retail_rate: 23.85,
										service_id: 'Express',
										title: 'USPS - Express Mail',
									},
								],
							}
						},
					},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result.prices ).to.eql( [ { packageNumber: 1, title: 'USPS - Priority Mail', carrierId: 'usps', carrierTitle: 'USPS', retailRate: 7.8, rateWithDiscount: 6.61, addons: [] } ] );
		expect( result.discount ).to.eql( 1.19 );
		expect( result.total ).to.eql( 6.61 );
	} );

	it( 'getTotalPriceBreakdown - returns a breakdown when many rates are selected', () => {
		const state = getFullState( {
			form: {
				rates: {
					values: {
						box1: { serviceId: 'Priority', carrierId: 'usps', signatureRequired: false },
						box2: { serviceId: 'Express', carrierId: 'usps', signatureRequired: false }
					},
					available: {
						box1: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 6.61,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfa',
										retail_rate: 7.8,
										service_id: 'Priority',
										title: 'USPS - Priority Mail',
									},
								],
							}
						},
						box2: {
							default: {
								rates: [
									{
										carrier_id: 'usps',
										is_selected: false,
										rate: 21.18,
										rate_id: 'rate_f2afdd2045d84b8394a47730cf264bfb',
										retail_rate: 23.85,
										service_id: 'Express',
										title: 'USPS - Express Mail',
									},
								],
							}
						},
					},
				},
			},
		} );
		const result = getTotalPriceBreakdown( state, orderId, siteId );
		expect( result.prices ).to.eql( [

			{ packageNumber: 1, title: 'USPS - Priority Mail', carrierId: 'usps', carrierTitle: 'USPS', retailRate: 7.8, rateWithDiscount: 6.61, addons: [] },
			{ packageNumber: 2, title: 'USPS - Express Mail', carrierId: 'usps', carrierTitle: 'USPS', retailRate: 23.85, rateWithDiscount: 21.18, addons: [] },
		] );
		expect( result.discount ).to.eql( 3.86 );
		expect( result.total ).to.eql( 27.79 );
	} );

	const getAddressState = ( group, values = {} ) => {
		return getFullState( {
			form: {
				[ group ]: {
					values: {
						company: 'Automaggic',
						address_2: '',
						city: 'Cupertino',
						state: 'CA',
						postcode: '95014-0642',
						country: 'US',
						phone: '',
						name: 'Peter Anderson',
						address: 'Apple Park Way1',
						...values,
					},
				},
			},
		} );
	};

	it( 'isAddressUsable - returns no errors with correct data', () => {
		const group = 'destination';
		const state = getAddressState( group );

		const result = isAddressUsable( state, orderId, group, siteId );
		expect( result ).to.equal( true );
	} );

	const incorrectAddressValues = [
		// name        value         shouldFail
		[ 'company', '', false ],
		[ 'address', '', true ],
		[ 'address_2', '', false ],
		[ 'city', '', true ],
		[ 'postcode', '95014-064', true ],
		[ 'postcode', '', true ],
		[ 'country', '', true ],
		[ 'country', 'Wonderland', false ],
		[ 'phone', '', false ],
		[ 'name', '', false ],
		[ 'state', '', true ],

		// States are selected in a dropdown and individual values are not validated
		[ 'state', 'QQ', false ],
	];

	incorrectAddressValues.forEach( row => {
		const [ name, value, shouldFail ] = row;

		const verb = shouldFail ? 'triggers' : 'does not trigger';
		const description = `isAddressUsable - ${ verb } an error with incorrect ${ name }`;
		it( description, () => {
			const group = 'destination';
			const state = getAddressState( group, {
				[ name ]: value,
			} );

			const result = isAddressUsable( state, orderId, group, siteId );
			expect( result ).to.equal( ! shouldFail );
		} );
	} );
} );

describe( 'Shipping label form validation', () => {
	const siteId = 1;
	const addressData = {
		values: {
			company: 'Automaggic',
			address_2: '',
			city: 'Cupertino',
			state: 'CA',
			postcode: '95014-0642',
			country: 'US',
			phone: '',
			name: 'Peter Anderson',
			address: 'Apple Park Way1',
		}
	};
	const appState = {};

	it ( 'with no name entered and no company entered, return error', () => {
		const fieldsToValidate = { destinationPhone: false };
		const addressDataWithEmptyNameAndCompany = Object.assign( {}, addressData);
		addressDataWithEmptyNameAndCompany.values.name = '';
		addressDataWithEmptyNameAndCompany.values.company = '';
		const errors = getRawAddressErrors( appState, addressDataWithEmptyNameAndCompany, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.have.property( 'name' );
	} );

	it ( 'with no company entered and no name entered, return error', () => {
		const fieldsToValidate = { destinationPhone: false };
		const addressDataWithEmptyNameAndCompany = Object.assign( {}, addressData);
		addressDataWithEmptyNameAndCompany.values.name = '';
		addressDataWithEmptyNameAndCompany.values.company = '';
		const errors = getRawAddressErrors( appState, addressDataWithEmptyNameAndCompany, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.have.property( 'company' );
	} );

	it ( 'with no destination phone entered and destination phone required, return error', () => {
		const fieldsToValidate = { destinationPhone: true };
		const errors = getRawAddressErrors( appState, addressData, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.have.property( 'phone' );
	} );

	it ( 'with no destination phone entered and destination phone not required, do not return error', () => {
		const fieldsToValidate = {};
		const errors = getRawAddressErrors( appState, addressData, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.not.have.property( 'phone' );
	} );

	it ( 'with no origin phone entered and origin phone required, return error', () => {
		const fieldsToValidate = { originPhone: true };
		const errors = getRawAddressErrors( appState, addressData, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.have.property( 'phone' );
	} );

	it ( 'with no origin phone entered and origin phone not required, do not return error', () => {
		const fieldsToValidate = { };
		const errors = getRawAddressErrors( appState, addressData, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.not.have.property( 'phone' );
	} );

	it ( 'with origin phone entered and origin phone required, do not return error', () => {
		const fieldsToValidate = { originPhone: true };
		const addressDataWithPhone = Object.assign( {}, addressData);
		addressDataWithPhone.values.phone = '5551235667';
		const errors = getRawAddressErrors( appState, addressDataWithPhone, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.not.have.property( 'phone' );
	} );

	it ( 'with destination phone entered and destination phone required, do not return error', () => {
		const fieldsToValidate = { destinationPhone: true };
		const addressDataWithPhone = Object.assign( {}, addressData );
		addressDataWithPhone.values.phone = '5551235667';
		const errors = getRawAddressErrors( appState, addressDataWithPhone, siteId, fieldsToValidate );
		expect( errors ).to.be.an( 'Object' ).and.to.not.have.property( 'phone' );
	} );

} );
