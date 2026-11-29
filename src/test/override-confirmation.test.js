/**
 * Tests for the word a confirmed save carries to the server.
 */

import {
	confirmOverridesOnce,
	takeOverrideConfirmation,
} from '../utils/overrideConfirmation';

describe( 'the confirmation of a save that changes what instances fill', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => jest.useRealTimers() );

	it( 'is not there until it is given', () => {
		expect( takeOverrideConfirmation() ).toBe( false );
	} );

	it( 'is good for one request', () => {
		confirmOverridesOnce();

		expect( takeOverrideConfirmation() ).toBe( true );
		expect( takeOverrideConfirmation() ).toBe( false );
	} );

	it( 'does not wait for a save that never came', () => {
		confirmOverridesOnce();
		jest.advanceTimersByTime( 2001 );

		expect( takeOverrideConfirmation() ).toBe( false );
	} );
} );
