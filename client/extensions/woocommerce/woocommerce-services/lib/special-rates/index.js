/** @format */

/**
 * External dependencies
 */
import { mapValues, find, pickBy } from 'lodash';
import i18n from 'i18n-calypso';

// Mapping of signature service key to human-readable description.
const signatureLabels = {
	'signature_required': i18n.translate( 'Signature required' ),
	'adult_signature_required': i18n.translate( 'Adult signature required' ),
}

// Business logic check.
const getValidSignatureRate = ( baseRate, signatureRateKey, optionRates ) => {
	if ( ! ( signatureRateKey in signatureLabels ) ) {
		return null;
	}

	const { service_id, carrier_id } = baseRate;
	const serviceRate = find( optionRates, { service_id, carrier_id } );
	if ( ! serviceRate ) {
		return null;
	}

	/**
	 * USPS returns signature rates that are not valid. These can be identified
	 * by the fact that the price with signature required is the same as the
	 * base cost. Priority Express service is the exception because signature
	 * can be required free-of-charge.
	 */
	if ( serviceRate.rate === baseRate.rate && 'Express' !== service_id ) {
		return null;
	}
	return serviceRate;
}

// Get valid signature-related rates for the given package and service.
export const getSignatureServiceRates = ( packageRates, baseRate ) => {
	return pickBy( mapValues( packageRates, ( p, k ) => {
		const optionRate = getValidSignatureRate( baseRate, k, p.rates );
		return ( optionRate !== null ) ? {
			rate: optionRate,
			'label': signatureLabels[ k ],
			optionNetCost: optionRate.rate - baseRate.rate,
		} : null;
	} ), ( o ) => o !== null );
};
