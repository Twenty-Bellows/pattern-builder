/**
 * The version comparison behind the browser tests' `skipUnlessWordPress()`.
 */
import { satisfies } from '../e2e/support/site';

describe( 'satisfies', () => {
	it( 'reads a release candidate and a point release as their branch', () => {
		expect( satisfies( '7.2-RC3', '7.2' ) ).toBe( true );
		expect( satisfies( '7.2.1', '7.2' ) ).toBe( true );
		expect( satisfies( '6.8.3', '6.8' ) ).toBe( true );
		expect( satisfies( '6.8.3', '7.2' ) ).toBe( false );
	} );

	it( 'compares branches as numbers, not as text', () => {
		expect( satisfies( '6.10', '> 6.9' ) ).toBe( true );
		expect( satisfies( '10.0', '>= 7.2' ) ).toBe( true );
	} );

	it( 'answers each comparison', () => {
		expect( satisfies( '7.2-RC3', '>= 7.2' ) ).toBe( true );
		expect( satisfies( '6.8.3', '>= 7.2' ) ).toBe( false );
		expect( satisfies( '6.8.3', '< 7.2' ) ).toBe( true );
		expect( satisfies( '7.2-RC3', '< 7.2' ) ).toBe( false );
		expect( satisfies( '7.2', '<= 7.2' ) ).toBe( true );
		expect( satisfies( '7.2', '> 7.2' ) ).toBe( false );
		expect( satisfies( '7.3-alpha', '> 7.2' ) ).toBe( true );
	} );

	it( 'refuses a range it cannot read rather than guessing', () => {
		expect( () => satisfies( '7.2', 'latest' ) ).toThrow();
		expect( () => satisfies( '7.2', '>= 7' ) ).toThrow();
		expect( () => satisfies( 'trunk', '7.2' ) ).toThrow();
	} );
} );
