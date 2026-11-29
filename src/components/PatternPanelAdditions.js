import {
	PluginDocumentSettingPanel,
	PluginPostStatusInfo,
	store as editorStore,
} from '@wordpress/editor';
import {
	DropdownMenu,
	MenuGroup,
	MenuItem,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
} from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { __, _x } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { addAction, removeAction } from '@wordpress/hooks';
import { store as coreStore } from '@wordpress/core-data';

import { PatternSettingsPanel } from './PatternSettingsPanel';
import { PatternOverridesDialog } from './PatternOverridesDialog';
import { PatternEditingMarker } from './PatternBlockSettings';
import { usePatternActions } from './usePatternActions';
import { usePatternConversion } from './usePatternConversion';
import {
	usePatternCloudState,
	PatternCloudControls,
} from './PatternCloudPanel';
import {
	PatternPhpNotice,
	usePatternCustomPhpSaveLock,
} from './PatternPhpNotice';
import { useThemeWriteSaveLock } from './ThemeWriteNotice';
import { describeOrigin } from '../utils/origin';
import { PATTERN_POST_TYPES, THEME_PATTERN } from '../utils/patternSettings';

/**
 * What the editor of a pattern gets from the plugin, whichever kind of pattern it is: a
 * user pattern (`wp_block`) or one of Pattern Builder's file-backed theme patterns
 * (`pb_pattern`).
 */
export const PatternPanelAdditionsPlugin = () => {
	const { postType, saved, edited } = useSelect( ( select ) => {
		const type = select( editorStore ).getCurrentPostType();

		if ( ! PATTERN_POST_TYPES.includes( type ) ) {
			return { postType: type, saved: null, edited: null };
		}

		const id = select( editorStore ).getCurrentPostId();
		const { getEntityRecord, getEditedEntityRecord } = select( coreStore );
		const record = getEntityRecord( 'postType', type, id );

		return {
			postType: type,
			saved: record,
			edited: record
				? getEditedEntityRecord( 'postType', type, id )
				: null,
		};
	}, [] );

	return (
		<>
			<PatternEditingMarker />
			<PatternOverridesDialog />
			{ PATTERN_POST_TYPES.includes( postType ) && (
				<PatternBuilderPanel
					patternPost={ saved }
					record={ edited }
					postType={ postType }
				/>
			) }
		</>
	);
};

/**
 * The action a theme pattern's entries in the editor's own Actions menu send, on a
 * WordPress that has one. Mirrors `PATTERN_ACTION_HOOK` in the script module behind them.
 */
const PATTERN_ACTION_HOOK = 'patternBuilder.patternAction';

/**
 * What can be done with the whole pattern.
 *
 * @param {Object} props             The pattern.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 * @return {Object} `items`, each `{ id, label, run, isDestructive, waits }` — `waits` for
 *                  one that cannot start while another runs — with `isBusy`, and `dialogs`:
 *                  whatever question an action is waiting on, to render.
 */
function usePatternMenu( { patternPost, postType } ) {
	const actions = usePatternActions( { patternPost, postType } );
	const conversion = usePatternConversion( { patternPost, postType } );

	return {
		isBusy: !! actions.busy || conversion.isConverting,
		items: [
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'pattern-builder' ),
				run: actions.duplicate,
				waits: true,
			},
			{
				id: 'export-json',
				label: __( 'Export JSON', 'pattern-builder' ),
				run: actions.exportJson,
			},
			{
				id: 'export-markup',
				label: __( 'Export markup', 'pattern-builder' ),
				run: actions.exportMarkup,
			},
			{
				id: 'convert',
				label: conversion.label,
				run: conversion.startConverting,
				waits: true,
			},
			{
				id: 'delete',
				label: __( 'Delete', 'pattern-builder' ),
				run: actions.startRemoving,
				waits: true,
				isDestructive: true,
			},
		],
		dialogs: (
			<>
				{ actions.dialog }
				{ conversion.dialog }
			</>
		),
	};
}

/**
 * What can be done with the whole pattern, as one menu.
 *
 * @param {Object} props             Component props.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 */
export function PatternActionsMenu( { patternPost, postType } ) {
	const { items, isBusy, dialogs } = usePatternMenu( {
		patternPost,
		postType,
	} );
	const isLast = ( item ) => !! item.isDestructive;

	return (
		<>
			<DropdownMenu
				className="pattern-builder-settings__actions"
				icon={ moreVertical }
				label={ __( 'Actions', 'pattern-builder' ) }
				text={ __( 'Actions', 'pattern-builder' ) }
				toggleProps={ {
					__next40pxDefaultSize: true,
					variant: 'secondary',
					isBusy,
				} }
			>
				{ ( { onClose } ) =>
					[ false, true ].map( ( last ) => (
						<MenuGroup key={ String( last ) }>
							{ items
								.filter( ( item ) => isLast( item ) === last )
								.map( ( item ) => (
									<MenuItem
										key={ item.id }
										isDestructive={ item.isDestructive }
										disabled={ item.waits && isBusy }
										onClick={ () => {
											onClose();
											item.run();
										} }
									>
										{ item.label }
									</MenuItem>
								) ) }
						</MenuGroup>
					) )
				}
			</DropdownMenu>
			{ dialogs }
		</>
	);
}

/**
 * The same actions with no menu of their own, for a WordPress whose editor lists them in
 * the menu beside the pattern's name: this does what an entry there asks for.
 *
 * @param {Object} props             Component props.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 */
function PatternActionsListener( { patternPost, postType } ) {
	const { items, isBusy, dialogs } = usePatternMenu( {
		patternPost,
		postType,
	} );
	const latest = useRef();
	latest.current = { items, isBusy };

	useEffect( () => {
		const namespace = 'pattern-builder/pattern-actions';

		addAction( PATTERN_ACTION_HOOK, namespace, ( id ) => {
			const item = latest.current.items.find(
				( candidate ) => candidate.id === id
			);

			if ( item && ! ( item.waits && latest.current.isBusy ) ) {
				item.run();
			}
		} );

		return () => removeAction( PATTERN_ACTION_HOOK, namespace );
	}, [] );

	return dialogs;
}

/**
 * The pattern's copy on the cloud, for a site that is connected.
 *
 * @param {Object} props             Component props.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 */
function PatternCloud( { patternPost, postType } ) {
	const patternType = postType === THEME_PATTERN ? 'theme' : 'user';
	const { state, refresh } = usePatternCloudState(
		patternType,
		patternPost.id,
		patternPost.modified
	);

	if ( ! state?.connected ) {
		return null;
	}

	return (
		<PluginDocumentSettingPanel
			name="pattern-cloud"
			title={ _x( 'Cloud', 'UI String', 'pattern-builder' ) }
		>
			<PatternCloudControls
				state={ state }
				onRefresh={ refresh }
				patternType={ patternType }
				patternId={ patternPost.id }
				content={
					typeof patternPost.content === 'string'
						? patternPost.content
						: patternPost.content?.raw || ''
				}
			/>
		</PluginDocumentSettingPanel>
	);
}

/**
 * The store WordPress keeps a person's preferences in.
 */
const preferencesStore = 'core/preferences';

/**
 * The settings of a site pattern that WordPress 7.2 shows in the editor's own settings
 * sidebar, and the plugin's panel therefore leaves out there.
 */
const SHOWN_BY_THE_EDITOR = [ 'title', 'description' ];

/**
 * Whether the editor shows a pattern's settings as fields of its own settings sidebar.
 *
 * @return {boolean} Whether this WordPress does, as the server said when it printed the page.
 */
export function settingsAreInSidebar() {
	return !! window.patternBuilderSettings?.settingsInSidebar;
}

/**
 * The name the editor knows the pattern's panel by: the plugin that registers it, then the
 * panel's own.
 */
const SETTINGS_PANEL =
	'pattern-builder-pattern-panel-additions/pattern-settings';

/**
 * Opens the pattern's panel the first time a person meets it. The editor starts a plugin's
 * panel closed and remembers what is done with it after that, so it is opened once and
 * then left to whoever uses it.
 */
function useSettingsPanelOpenedOnce() {
	const { isOpened, wasOpened } = useSelect(
		( select ) => ( {
			isOpened:
				select( editorStore ).isEditorPanelOpened( SETTINGS_PANEL ),
			wasOpened: !! select( preferencesStore ).get(
				'pattern-builder',
				'settingsPanelOpened'
			),
		} ),
		[]
	);
	const { toggleEditorPanelOpened } = useDispatch( editorStore );
	const { set } = useDispatch( preferencesStore );

	useEffect( () => {
		if ( wasOpened ) {
			return;
		}

		set( 'pattern-builder', 'settingsPanelOpened', true );

		if ( ! isOpened ) {
			toggleEditorPanelOpened( SETTINGS_PANEL );
		}
	}, [ wasOpened, isOpened, set, toggleEditorPanelOpened ] );
}

/**
 * The pattern's one panel in the editor's settings sidebar: its settings, then one menu of
 * what can be done with it. On a connected site its cloud copy has a panel below.
 *
 * @param {Object} props             Component props.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {Object} props.record      The same record with the unsaved edits applied.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 */
export const PatternBuilderPanel = ( { patternPost, record, postType } ) => {
	// Hooks run before the early return below, so the lock is read from the pattern
	// rather than from whether one is loaded yet.
	const hasCustomPhp = !! patternPost?.hasCustomPhp;
	usePatternCustomPhpSaveLock( hasCustomPhp );
	useThemeWriteSaveLock( postType === THEME_PATTERN );
	useSettingsPanelOpenedOnce();

	if ( ! patternPost || ! record ) {
		return null;
	}

	const inSidebar = settingsAreInSidebar();

	// The editor shows a theme pattern's settings as its own fields and lists its actions
	// in its own menu, so what is left of the plugin's is what those two call on.
	if ( inSidebar && postType === THEME_PATTERN ) {
		return (
			<>
				{ ( hasCustomPhp || !! record.origin ) && (
					<PluginPostStatusInfo className="pattern-builder-settings__status">
						<PatternPhpNotice hasCustomPhp={ hasCustomPhp } />
						{ !! record.origin && (
							<Text variant="muted">
								{ describeOrigin( record.origin ) }
							</Text>
						) }
					</PluginPostStatusInfo>
				) }
				<PatternActionsListener
					patternPost={ patternPost }
					postType={ postType }
				/>
				<PatternCloud
					patternPost={ patternPost }
					postType={ postType }
				/>
			</>
		);
	}

	return (
		<>
			<PluginDocumentSettingPanel
				name="pattern-settings"
				className="pattern-builder-settings-panel"
				title={
					postType === THEME_PATTERN
						? _x( 'Theme Pattern', 'UI String', 'pattern-builder' )
						: _x( 'Pattern', 'UI String', 'pattern-builder' )
				}
			>
				<PatternPhpNotice hasCustomPhp={ hasCustomPhp } />
				<PatternSettingsPanel
					record={ record }
					postType={ postType }
					omit={ inSidebar ? SHOWN_BY_THE_EDITOR : [] }
				/>
				<PatternActionsMenu
					patternPost={ patternPost }
					postType={ postType }
				/>
			</PluginDocumentSettingPanel>

			<PatternCloud patternPost={ patternPost } postType={ postType } />
		</>
	);
};
