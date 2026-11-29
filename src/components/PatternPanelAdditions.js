import {
	PluginDocumentSettingPanel,
	store as editorStore,
} from '@wordpress/editor';
import { DropdownMenu, MenuGroup, MenuItem } from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { __, _x } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { store as preferencesStore } from '@wordpress/preferences';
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
 * What can be done with the whole pattern, as one menu.
 *
 * @param {Object} props             Component props.
 * @param {Object} props.patternPost The pattern's record, as last saved.
 * @param {string} props.postType    'pb_pattern' or 'wp_block'.
 */
export function PatternActionsMenu( { patternPost, postType } ) {
	const actions = usePatternActions( { patternPost, postType } );
	const conversion = usePatternConversion( { patternPost, postType } );
	const isBusy = !! actions.busy || conversion.isConverting;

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
				{ ( { onClose } ) => {
					const run = ( action ) => () => {
						onClose();
						action();
					};

					return (
						<>
							<MenuGroup>
								<MenuItem
									disabled={ isBusy }
									onClick={ run( actions.duplicate ) }
								>
									{ __( 'Duplicate', 'pattern-builder' ) }
								</MenuItem>
								<MenuItem onClick={ run( actions.exportJson ) }>
									{ __( 'Export JSON', 'pattern-builder' ) }
								</MenuItem>
								<MenuItem
									onClick={ run( actions.exportMarkup ) }
								>
									{ __( 'Export markup', 'pattern-builder' ) }
								</MenuItem>
								<MenuItem
									disabled={ isBusy }
									onClick={ run(
										conversion.startConverting
									) }
								>
									{ conversion.label }
								</MenuItem>
							</MenuGroup>
							<MenuGroup>
								<MenuItem
									isDestructive
									disabled={ isBusy }
									onClick={ run( actions.startRemoving ) }
								>
									{ __( 'Delete', 'pattern-builder' ) }
								</MenuItem>
							</MenuGroup>
						</>
					);
				} }
			</DropdownMenu>
			{ actions.dialog }
			{ conversion.dialog }
		</>
	);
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
 * The name the editor knows the pattern's panel by: the plugin that registers it, then the
 * panel's own.
 */
const SETTINGS_PANEL = 'pattern-builder-pattern-panel-additions/pattern-settings';

/**
 * Opens the pattern's panel the first time a person meets it. The editor starts a plugin's
 * panel closed and remembers what is done with it after that, so it is opened once and
 * then left to whoever uses it.
 */
function useSettingsPanelOpenedOnce() {
	const { isOpened, wasOpened } = useSelect(
		( select ) => ( {
			isOpened: select( editorStore ).isEditorPanelOpened( SETTINGS_PANEL ),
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
				<PatternSettingsPanel record={ record } postType={ postType } />
				<PatternActionsMenu
					patternPost={ patternPost }
					postType={ postType }
				/>
			</PluginDocumentSettingPanel>

			<PatternCloud patternPost={ patternPost } postType={ postType } />
		</>
	);
};
