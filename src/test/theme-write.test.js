/**
 * Tests for reading whether the theme's files can be changed on this site.
 */

import {
	templateSavesNote,
	themeWriteNote,
	themeWriteProblem,
} from '../utils/themeWrite';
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

describe( 'themeWriteNote', () => {
	afterEach( () => {
		delete window.patternBuilderSettings;
	} );

	it( 'is what else cannot be written where patterns can be saved', () => {
		window.patternBuilderSettings = {
			themeWrite: { allowed: true, note: 'Not the theme’s folder.' },
		};

		expect( themeWriteNote() ).toBe( 'Not the theme’s folder.' );
		expect( themeWriteProblem() ).toBe( '' );
	} );

	it( 'is empty when nothing can be written, which the problem says', () => {
		window.patternBuilderSettings = {
			themeWrite: { allowed: false, message: 'No.', note: 'Ignored.' },
		};

		expect( themeWriteNote() ).toBe( '' );
		expect( themeWriteNote.length ).toBe( 0 );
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

	it( 'shows this plugin’s own failure to write a file, though it is a 500', () => {
		[
			'filesystem_init_failed',
			'file_write_failed',
			'directory_creation_failed',
		].forEach( ( code ) =>
			expect(
				saveFailureMessage( notice, {
					code,
					message: 'Failed to write file.',
					data: { status: 500 },
				} )
			).toBe( 'Failed to write file.' )
		);
	} );

	it( 'shows another refusal of the request that comes in plain words', () => {
		expect(
			saveFailureMessage( notice, {
				code: 'rest_forbidden',
				message: 'Sorry, you are not allowed to do that.',
				data: { status: 403 },
			} )
		).toBe( 'Sorry, you are not allowed to do that.' );
	} );

	it( 'leaves what is not a refusal to the editor and its details', () => {
		const left = [
			{ code: 'fetch_error', message: 'You are probably offline.' },
			{ code: 'offline_error', message: 'Offline.' },
			{
				code: 'internal_server_error',
				message: 'There has been a critical error.',
				data: { status: 500 },
			},
			{ code: 'invalid_json', message: 'Not valid JSON.' },
			{ code: 'unknown_error', message: 'An unknown error occurred.' },
			{
				code: 'rest_forbidden',
				message: 'See <a href="#">this</a>.',
				data: { status: 403 },
			},
		];

		left.forEach( ( failed ) =>
			expect( saveFailureMessage( notice, failed ) ).toBe( '' )
		);
	} );
} );

describe( 'templateSavesNote', () => {
	afterEach( () => {
		delete window.patternBuilderSettings;
	} );

	it( 'is empty unless the default was held back for a theme that cannot be written', () => {
		expect( templateSavesNote() ).toBe( '' );

		window.patternBuilderSettings = {
			saveToTheme: { enabled: true, heldBack: false },
		};
		expect( templateSavesNote() ).toBe( '' );
	} );

	it( 'says that template and styles saves stay on the site when it was', () => {
		window.patternBuilderSettings = {
			saveToTheme: { enabled: false, heldBack: true },
		};

		expect( templateSavesNote() ).toContain(
			'Templates, template parts and styles saved in the Site Editor stay on the site'
		);
	} );
} );
