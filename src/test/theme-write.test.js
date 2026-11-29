/**
 * Tests for reading whether the theme's files can be changed on this site.
 */

import { themeWriteProblem } from '../utils/themeWrite';
import { saveFailureMessage } from '../utils/patternSaveMonitor';

describe( 'themeWriteProblem', () => {
	afterEach( () => {
		delete window.patternBuilderSettings;
	} );

	it( 'is empty when the page was printed without the fact', () => {
		expect( themeWriteProblem() ).toBe( '' );
	} );

	it( 'is empty when the theme can be written', () => {
		window.patternBuilderSettings = {
			themeWrite: { allowed: true, code: '', message: '' },
		};

		expect( themeWriteProblem() ).toBe( '' );
	} );

	it( 'is the server’s reason when it cannot', () => {
		window.patternBuilderSettings = {
			themeWrite: {
				allowed: false,
				code: 'pattern_builder_file_mods_disallowed',
				message: 'This site does not allow file changes.',
			},
		};

		expect( themeWriteProblem() ).toBe(
			'This site does not allow file changes.'
		);
	} );
} );

describe( 'saveFailureMessage', () => {
	const notice = {
		id: 'editor-save',
		status: 'error',
		content: 'Updating failed. Keep this page open and try updating again.',
	};
	const error = {
		code: 'pattern_builder_file_mods_disallowed',
		message: 'This site does not allow file changes.',
	};

	it( 'puts the server’s reason in place of the editor’s notice', () => {
		expect( saveFailureMessage( notice, error ) ).toBe( error.message );
	} );

	it( 'leaves the notice alone once it says the reason', () => {
		expect(
			saveFailureMessage( { ...notice, content: error.message }, error )
		).toBe( '' );
	} );

	it( 'says nothing with no failed save on screen', () => {
		expect( saveFailureMessage( undefined, error ) ).toBe( '' );
		expect(
			saveFailureMessage( { ...notice, status: 'success' }, error )
		).toBe( '' );
		expect( saveFailureMessage( notice, undefined ) ).toBe( '' );
	} );

	it( 'leaves a lost connection to the editor, which says to try again', () => {
		expect(
			saveFailureMessage( notice, {
				code: 'fetch_error',
				message: 'You are probably offline.',
			} )
		).toBe( '' );
	} );
} );
