/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render } from 'enzyme';

describe( 'Enzyme render()', () => {
	test( 'supports Cheerio selectors with the overridden domutils', () => {
		const wrapper = render(
			<section>
				<p className="first">a</p>
				<p>b</p>
			</section>
		);

		expect( wrapper.find( 'p' ) ).toHaveLength( 2 );
		expect( wrapper.find( 'p' ).filter( '.first' ).text() ).toBe( 'a' );
		expect( wrapper.children( 'p:not(.first)' ).text() ).toBe( 'b' );
	} );
} );
