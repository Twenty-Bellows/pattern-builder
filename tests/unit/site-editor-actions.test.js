/**
 * Which row each action of the Site Editor's Patterns list is offered on, and
 * what a click starts: straight away when there is nothing to ask, a question
 * when there is.
 */

import actions, {
	exportPluginPattern,
	startCopyToTheme,
	startDelete,
	startMoveToSite,
	startMoveToTheme,
} from '../../src/site-editor/pattern-actions';
import coreActions from '../../src/site-editor/core-pattern-actions';
import * as operations from '../../src/site-editor/operations';
import { openDialog } from '../../src/site-editor/dialogs';
import { downloadPatternJson } from '../../src/utils/patternExport';

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '../../src/utils/patternConversion', () => ( {} ) );
jest.mock( '../../src/utils/patternExport', () => ( {
	downloadPatternJson: jest.fn(),
} ) );
jest.mock( '../../src/site-editor/operations', () => ( {
	...jest.requireActual( '../../src/site-editor/operations' ),
	copyPatternToTheme: jest.fn(),
	deletePattern: jest.fn(),
	getConversionPreview: jest.fn(),
	getInstances: jest.fn(),
	getThemeTokens: jest.fn(),
	movePatternToSite: jest.fn(),
	movePatternToTheme: jest.fn(),
	notifyError: jest.fn(),
} ) );
jest.mock( '../../src/site-editor/dialogs', () => ( {
	DeleteQuestion: () => null,
	MoveQuestion: () => null,
	NameForm: () => null,
	SaveToCollection: () => null,
	openDialog: jest.fn(),
} ) );
jest.mock(
	'@wordpress/core-actions/wp_block',
	() => ( {
		__esModule: true,
		default: {
			'duplicate-pattern': {
				isEligible: ( item ) => item.type !== 'wp_template_part',
				RenderModal: () => null,
			},
		},
	} ),
	{ virtual: true }
);

const rows = {
	theme: {
		type: 'pattern',
		name: 'acme/hero--synced-instance',
		title: 'Hero',
		patternBuilderSource: 'theme',
		patternBuilderSynced: true,
	},
	site: { type: 'wp_block', id: 12, title: { raw: 'Mine' } },
	plugin: {
		type: 'pattern',
		name: 'shop/banner',
		title: 'Banner',
		patternBuilderSource: 'plugin',
	},
	themeDirectory: {
		type: 'pattern',
		name: 'directory/hero',
		patternBuilderSource: 'theme-directory',
	},
	templatePart: { type: 'wp_template_part', id: 'acme//header' },
};
const pattern = expect.objectContaining( { id: 'acme/hero', title: 'Hero' } );
const nothing = { blockers: [], files: [], posts: [], postTotal: 0 };
const none = { files: [], plugins: [], posts: [], postTotal: 0 };
const noTokens = { addable: [], unknown: [] };

/**
 * The element the last dialog was opened with.
 *
 * @return {Object} A React element.
 */
const lastDialog = () => openDialog.mock.calls.at( -1 )[ 0 ]( () => {} );

beforeEach( () => jest.clearAllMocks() );

describe( 'which rows an action is offered on', () => {
	const offeredOn = ( id ) =>
		Object.keys( rows ).filter( ( row ) =>
			actions[ id ].isEligible( rows[ row ] )
		);

	it.each( [
		[ 'pattern-builder-edit', [ 'theme' ] ],
		[ 'pattern-builder-rename', [ 'theme' ] ],
		[ 'pattern-builder-duplicate', [ 'theme' ] ],
		[ 'pattern-builder-move-to-site', [ 'theme' ] ],
		[ 'pattern-builder-save-to-collection', [ 'theme' ] ],
		[ 'pattern-builder-delete', [ 'theme' ] ],
		[ 'pattern-builder-move-to-theme', [ 'site' ] ],
		[ 'pattern-builder-copy-to-theme', [ 'plugin' ] ],
		[ 'pattern-builder-export', [ 'plugin' ] ],
	] )( '%s', ( id, expected ) => {
		expect( offeredOn( id ) ).toEqual( expected );
	} );

	it( 'gives every action a way to run, which WordPress requires', () => {
		Object.values( actions ).forEach( ( action ) => {
			expect( typeof ( action.callback ?? action.RenderModal ) ).toBe(
				'function'
			);
		} );
	} );
} );

describe( 'Export as JSON, on a plugin’s row', () => {
	it( 'hands over the pattern as the row carries it, under its bare slug', () => {
		exportPluginPattern( {
			...rows.plugin,
			description: 'A banner.',
			categories: [ 'banner' ],
			keywords: [ 'sale' ],
			viewportWidth: 1200,
			content: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
		} );

		expect( downloadPatternJson ).toHaveBeenCalledWith( {
			title: 'Banner',
			slug: 'banner',
			description: 'A banner.',
			categories: [ 'banner' ],
			keywords: [ 'sale' ],
			viewportWidth: 1200,
			content: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
		} );
	} );

	it( 'is what the menu item runs', () => {
		actions[ 'pattern-builder-export' ].callback( [ rows.plugin ] );

		expect( downloadPatternJson ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'WordPress’s own Duplicate', () => {
	const duplicate = coreActions[ 'duplicate-pattern' ];

	it( 'steps aside on theme and plugin rows, where it would make a site pattern', () => {
		expect( duplicate.isEligible( rows.theme ) ).toBe( false );
		expect( duplicate.isEligible( rows.plugin ) ).toBe( false );
	} );

	it( 'is still offered wherever else core offers it, and is still core’s', () => {
		expect( duplicate.isEligible( rows.site ) ).toBe( true );
		expect( duplicate.isEligible( rows.themeDirectory ) ).toBe( true );
		expect( duplicate.isEligible( rows.templatePart ) ).toBe( false );
		expect( typeof duplicate.RenderModal ).toBe( 'function' );
	} );
} );

describe( 'Delete', () => {
	it( 'deletes a pattern nothing uses without asking', async () => {
		operations.getInstances.mockResolvedValue( none );

		await startDelete( rows.theme );

		expect( operations.deletePattern ).toHaveBeenCalledWith(
			pattern,
			false
		);
		expect( openDialog ).not.toHaveBeenCalled();
	} );

	it( 'asks first about one that is in use, and deletes it as confirmed', async () => {
		const instances = { ...none, postTotal: 1, posts: [ { id: 5 } ] };
		operations.getInstances.mockResolvedValue( instances );

		await startDelete( rows.theme );

		expect( operations.deletePattern ).not.toHaveBeenCalled();
		expect( lastDialog().props.instances ).toBe( instances );

		lastDialog().props.onDelete();
		expect( operations.deletePattern ).toHaveBeenCalledWith(
			pattern,
			true
		);
	} );

	it( 'asks after all when the pattern came into use in between', async () => {
		const instances = { ...none, files: [ { file: 'templates/a.html' } ] };
		operations.getInstances.mockResolvedValue( none );
		operations.deletePattern.mockRejectedValueOnce( {
			code: 'pattern_builder_pattern_in_use',
			data: { instances },
		} );

		await startDelete( rows.theme );

		expect( lastDialog().props.instances ).toBe( instances );
		expect( operations.notifyError ).not.toHaveBeenCalled();
	} );

	it( 'shows why a pattern cannot be deleted at all', async () => {
		const refusal = {
			message: 'This pattern belongs to the parent theme.',
		};
		operations.getInstances.mockRejectedValue( refusal );

		await startDelete( rows.theme );

		expect( operations.deletePattern ).not.toHaveBeenCalled();
		expect( operations.notifyError ).toHaveBeenCalledWith(
			refusal,
			'The pattern could not be deleted.'
		);
	} );
} );

describe( 'Move to site', () => {
	it( 'moves a pattern nothing uses straight away', async () => {
		operations.getConversionPreview.mockResolvedValue( nothing );

		await startMoveToSite( rows.theme );

		expect( operations.getConversionPreview ).toHaveBeenCalledWith(
			'theme',
			'acme/hero'
		);
		expect( operations.movePatternToSite ).toHaveBeenCalledWith( pattern );
		expect( openDialog ).not.toHaveBeenCalled();
	} );

	it( 'shows what it would touch, or what stops it, first', async () => {
		const preview = { ...nothing, blockers: [ { file: 'parts/a.html' } ] };
		operations.getConversionPreview.mockResolvedValue( preview );

		await startMoveToSite( rows.theme );

		expect( operations.movePatternToSite ).not.toHaveBeenCalled();
		expect( lastDialog().props ).toMatchObject( {
			preview,
			toTheme: false,
			title: 'Move to site?',
			confirmLabel: 'Move to site',
		} );
	} );
} );

describe( 'Move to theme', () => {
	it( 'moves a pattern that is not in use and lacks nothing straight away', async () => {
		operations.getConversionPreview.mockResolvedValue( nothing );
		operations.getThemeTokens.mockResolvedValue( noTokens );

		await startMoveToTheme( rows.site );

		expect( operations.getThemeTokens ).toHaveBeenCalledWith( 'user', 12 );
		expect( operations.movePatternToTheme ).toHaveBeenCalledWith( {
			id: 12,
			title: 'Mine',
		} );
		expect( openDialog ).not.toHaveBeenCalled();
	} );

	it.each( [
		[
			'colors the site defines',
			{ addable: [ { type: 'color', slug: 'brand' } ], unknown: [] },
		],
		[
			'colors nothing defines',
			{ addable: [], unknown: [ { type: 'color', slug: 'gone' } ] },
		],
		[
			'colors a theme without a theme.json cannot take',
			{
				addable: [],
				notAddable: [ { type: 'color', slug: 'brand' } ],
				reason: 'Your theme has no theme.json, so they can’t be added.',
				unknown: [],
			},
		],
	] )( 'asks once when it uses %s', async ( _, tokens ) => {
		operations.getConversionPreview.mockResolvedValue( nothing );
		operations.getThemeTokens.mockResolvedValue( tokens );

		await startMoveToTheme( rows.site );

		expect( operations.movePatternToTheme ).not.toHaveBeenCalled();
		expect( openDialog ).toHaveBeenCalledTimes( 1 );
		expect( lastDialog().props ).toMatchObject( {
			tokens,
			toTheme: true,
			title: 'Move to theme?',
		} );

		lastDialog().props.onMove( { addTokens: true } );
		expect( operations.movePatternToTheme ).toHaveBeenCalledWith(
			{ id: 12, title: 'Mine' },
			{ addTokens: true }
		);
	} );

	it( 'puts where it is used and what the theme lacks in the same question', async () => {
		const preview = { ...nothing, postTotal: 2, posts: [] };
		const tokens = { addable: [ { type: 'color' } ], unknown: [] };
		operations.getConversionPreview.mockResolvedValue( preview );
		operations.getThemeTokens.mockResolvedValue( tokens );

		await startMoveToTheme( rows.site );

		expect( openDialog ).toHaveBeenCalledTimes( 1 );
		expect( lastDialog().props ).toMatchObject( { preview, tokens } );
	} );
} );

describe( 'a second click while the first is still asking the server', () => {
	it( 'starts nothing twice', async () => {
		let answer;
		operations.getInstances.mockReturnValue(
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
		);
		const { callback } = actions[ 'pattern-builder-delete' ];

		const first = callback( [ rows.theme ] );
		const second = callback( [ rows.theme ] );
		answer( none );
		await Promise.all( [ first, second ] );

		expect( operations.getInstances ).toHaveBeenCalledTimes( 1 );
		expect( operations.deletePattern ).toHaveBeenCalledTimes( 1 );

		// And the row can be acted on again once the first has finished.
		operations.getInstances.mockResolvedValue( none );
		await callback( [ rows.theme ] );
		expect( operations.getInstances ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'Copy to theme', () => {
	it( 'copies a pattern that lacks nothing straight away', async () => {
		operations.getThemeTokens.mockResolvedValue( noTokens );

		await startCopyToTheme( rows.plugin );

		expect( operations.getThemeTokens ).toHaveBeenCalledWith(
			'plugin',
			'shop/banner'
		);
		expect( operations.copyPatternToTheme ).toHaveBeenCalledWith( {
			name: 'shop/banner',
			title: 'Banner',
		} );
		expect( openDialog ).not.toHaveBeenCalled();
	} );

	it( 'asks once about what the theme lacks', async () => {
		const tokens = { addable: [ { type: 'fontSize' } ], unknown: [] };
		operations.getThemeTokens.mockResolvedValue( tokens );

		await startCopyToTheme( rows.plugin );

		expect( operations.copyPatternToTheme ).not.toHaveBeenCalled();
		expect( lastDialog().props ).toMatchObject( {
			tokens,
			title: 'Copy to theme?',
			confirmLabel: 'Copy to theme',
		} );
	} );

	it( 'reports a failure in the server’s words', async () => {
		const refusal = { message: 'The theme cannot be written to.' };
		operations.getThemeTokens.mockResolvedValue( noTokens );
		operations.copyPatternToTheme.mockRejectedValue( refusal );

		await startCopyToTheme( rows.plugin );

		expect( operations.notifyError ).toHaveBeenCalledWith(
			refusal,
			'The pattern could not be copied.'
		);
	} );
} );
