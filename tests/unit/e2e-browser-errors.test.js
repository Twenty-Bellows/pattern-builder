/**
 * Which console errors the browser tests take for the test runner's own.
 */

import { isTraceSnapshotNoise } from '../e2e/support/browser-errors';

const blocked = ( url ) =>
	`Blocked script execution in '${ url }' because the document's frame is sandboxed and the 'allow-scripts' permission is not set.`;

describe( 'what recording a trace raises', () => {
	it.each( [
		'http://localhost:8680/?pattern_builder_tile=e2e-plugin%2Fbanner&v=4egx1716mwdaq',
		'http://localhost:8720/?pattern_builder_tile=48',
		'https://example.test/blog/?lang=en&pattern_builder_tile=acme%2Fhero&v=1',
	] )( 'is a script blocked in the tile %s', ( url ) => {
		expect( isTraceSnapshotNoise( blocked( url ) ) ).toBe( true );
	} );
} );

describe( 'what stays an error of the page', () => {
	it.each( [
		[ 'a script blocked in any other frame', blocked( 'about:srcdoc' ) ],
		[
			'a script blocked in a preview that is not a tile',
			blocked(
				'http://localhost:8680/wp-json/pattern-builder/v1/preview'
			),
		],
		[
			'another error naming a tile',
			'Failed to load resource: the server responded with a status of 404 (Not Found) (http://localhost:8680/?pattern_builder_tile=x)',
		],
		[
			'an uncaught exception',
			"Uncaught: Cannot read properties of undefined (reading 'x')",
		],
		[ 'nothing at all', '' ],
	] )( '%s', ( name, text ) => {
		expect( isTraceSnapshotNoise( text ) ).toBe( false );
	} );
} );
