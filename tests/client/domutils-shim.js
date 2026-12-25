/** @format */

// domutils 4 no longer re-exports the domhandler helpers that Cheerio's selectors call.
module.exports = {
	...jest.requireActual( '../../node_modules/domutils' ),
	...require( 'domhandler' ), // eslint-disable-line import/no-extraneous-dependencies -- must be the copy Cheerio installs.
};
