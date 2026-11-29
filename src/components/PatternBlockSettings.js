import { __ } from '@wordpress/i18n';
import {
	InspectorControls,
	store as blockEditorStore,
	useBlockEditingMode,
} from '@wordpress/block-editor';
import {
	getBlockBindingsSource,
	getBlockType,
	store as blocksStore,
} from '@wordpress/blocks';
import {
	BaseControl,
	PanelBody,
	TextControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';

import {
	FALLBACK_SUPPORTED_ATTRIBUTES,
	OVERRIDES_SOURCE,
	applyRows,
	expandBindings,
	getAttributeType,
	withBindings,
} from '../utils/bindings';
import {
	allowsOverrides,
	namesOfOtherBlocks,
	overrideNamesOfOtherBlocks,
	suggestName,
	withOverrides,
	withoutOverrides,
} from '../utils/overrides';
import {
	PATTERN_POST_TYPES,
	THEME_PATTERN,
	readSetting,
	settingsAreInSidebar,
} from '../utils/patternSettings';
import { AttributeBindingRow } from './bindings/AttributeBindingRow';
import {
	useBindablePostTypes,
	useBindingSources,
	useChosenPostType,
} from './bindings/use-binding-sources';
import './bindings/bindings.scss';

/**
 * The class the page carries while the document being edited is a pattern.
 */
const EDITING_PATTERN_CLASS = 'pattern-builder-is-editing-pattern';

/**
 * The class the page carries while that pattern is a file in the theme.
 */
const EDITING_THEME_PATTERN_CLASS = 'pattern-builder-is-editing-theme-pattern';

/**
 * The class the page carries while a theme pattern is edited on a WordPress whose summary
 * of a post — its status, its dates, its Trash — is all about a row a file does not have.
 */
const WITHOUT_SUMMARY_CLASS = 'pattern-builder-is-without-summary';

/**
 * The pattern being edited, as far as a block's settings need to know it.
 *
 * @return {{isPattern: boolean, isSynced: boolean}} Whether the document is a pattern, and
 *                                                   whether that pattern is synced.
 */
function useEditedPattern() {
	return useSelect( ( select ) => {
		const { getCurrentPostType, getCurrentPostId } = select( editorStore );
		const postType = getCurrentPostType();

		if ( ! PATTERN_POST_TYPES.includes( postType ) ) {
			return { isPattern: false, isSynced: false };
		}

		return {
			isPattern: true,
			isSynced: !! readSetting(
				select( coreStore ).getEditedEntityRecord(
					'postType',
					postType,
					getCurrentPostId()
				),
				postType,
				'synced'
			),
		};
	}, [] );
}

/**
 * The post types whose fields an attribute can be connected to, as options.
 *
 * @return {Array<{label: string, value: string}>} The options.
 */
function usePostTypeOptions() {
	const bindable = useBindablePostTypes();
	const types = useSelect(
		( select ) => select( coreStore ).getPostTypes( { per_page: -1 } ),
		[]
	);

	return useMemo(
		() =>
			( types || [] )
				.filter(
					( type ) =>
						type.slug !== 'attachment' &&
						( bindable || [] ).includes( type.slug )
				)
				.map( ( type ) => ( {
					label: type.labels?.singular_name || type.name || type.slug,
					value: type.slug,
				} ) ),
		[ types, bindable ]
	);
}

/**
 * The name of a block that allows overrides. The block keeps the last name it was given
 * while the field holds one it cannot take — nothing, or the name of another block that
 * allows overrides, with which it would share one place in every instance — so a pattern
 * is never saved with overrides stored under nothing or under another block's name.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.name     The block's name.
 * @param {string[]} props.taken    The names of the pattern's other blocks that allow overrides.
 * @param {Function} props.onChange Called with a new name the block can take.
 */
function OverrideName( { name, taken, onChange } ) {
	const [ draft, setDraft ] = useState( name );

	useEffect( () => {
		setDraft( ( current ) => {
			const typed = current.trim();

			if ( typed === name || ! typed || taken.includes( typed ) ) {
				return current;
			}

			return name;
		} );
		// Only a name given from elsewhere — undo, or the suggestion — replaces what is typed.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ name ] );

	const wanted = draft.trim();
	let problem = '';

	if ( ! wanted ) {
		problem = __(
			'A block that allows overrides needs a name.',
			'pattern-builder'
		);
	} else if ( taken.includes( wanted ) ) {
		problem = __(
			'Another block of this pattern has this name. Two blocks can’t share one.',
			'pattern-builder'
		);
	}

	return (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			className={
				problem
					? 'pattern-builder-bindings__name is-invalid'
					: 'pattern-builder-bindings__name'
			}
			label={ __( 'Name', 'pattern-builder' ) }
			help={
				problem ||
				__(
					'Says what the block is for. Editors see it, and each instance’s content is stored under it.',
					'pattern-builder'
				)
			}
			value={ draft }
			onChange={ ( value ) => {
				setDraft( value );

				if ( value.trim() && ! taken.includes( value.trim() ) ) {
					onChange( value.trim() );
				}
			} }
			onBlur={ () => setDraft( name ) }
		/>
	);
}

/**
 * A block's settings as part of a pattern: whether instances may change it, under what
 * name, and what each of its attributes is connected to.
 *
 * @param {Object}   props            Component props.
 * @param {string}   props.clientId   The block's client ID.
 * @param {string}   props.name       The block's type.
 * @param {Object}   props.attributes The block's attributes.
 * @param {string[]} props.supported  The attributes of the block that can be connected.
 * @param {boolean}  props.isSynced   Whether the pattern is synced.
 */
function PatternBlockPanel( {
	clientId,
	name: blockName,
	attributes,
	supported,
	isSynced,
} ) {
	const { updateBlockAttributes } = useDispatch( blockEditorStore );
	const { getBlocks } = useSelect( blockEditorStore );
	const [ postType, setPostType ] = useChosenPostType();
	const postTypes = usePostTypeOptions();
	const sources = useBindingSources( postType );

	const blockType = getBlockType( blockName );
	const metadata = attributes?.metadata;
	const bindings = metadata?.bindings;
	const rows = expandBindings( bindings, supported );
	const isOn = allowsOverrides( bindings );
	const overridesLabel =
		getBlockBindingsSource( OVERRIDES_SOURCE )?.label ||
		__( 'Pattern Overrides', 'pattern-builder' );

	// WordPress does not carry an image's link into an instance.
	const cannotOverride =
		! isOn && blockName === 'core/image' && !! attributes?.href?.length;

	// Overrides take the attributes nothing else is connected to, so a block with none
	// left has nothing to allow.
	const hasRoom = supported.some( ( attribute ) => ! rows[ attribute ] );
	const taken = overrideNamesOfOtherBlocks( getBlocks(), clientId );

	const write = ( next ) =>
		updateBlockAttributes( clientId, {
			metadata: Object.keys( next ).length > 0 ? next : undefined,
		} );

	const toggle = ( on ) => {
		if ( ! on ) {
			write(
				withBindings(
					metadata,
					withoutOverrides( bindings, supported )
				) || {}
			);
			return;
		}

		write( {
			...withBindings( metadata, withOverrides( bindings, supported ) ),
			name:
				metadata?.name ||
				suggestName(
					{ attributes },
					blockType?.title || blockName,
					namesOfOtherBlocks( getBlocks(), clientId )
				),
		} );
	};

	const changeRow = ( attribute, binding ) => {
		const next = { ...rows };

		if ( binding ) {
			next[ attribute ] = binding;
		} else {
			delete next[ attribute ];
		}

		write(
			withBindings( metadata, applyRows( bindings, next, supported ) ) ||
				{}
		);
	};

	const panel = (
		<PanelBody
			title={ blockType?.title || blockName }
			className="pattern-builder-bindings"
		>
			<VStack spacing={ 4 }>
				{ ( ( isSynced && hasRoom ) || isOn ) && (
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Allow overrides', 'pattern-builder' ) }
						help={
							cannotOverride
								? __(
										'Overrides currently don’t support image links. Remove the link first before enabling overrides.',
										'pattern-builder'
								  )
								: __(
										'Allow changes to this block throughout instances of this pattern.',
										'pattern-builder'
								  )
						}
						checked={ isOn }
						disabled={ cannotOverride }
						onChange={ toggle }
					/>
				) }
				{ isOn && (
					<OverrideName
						name={ metadata?.name || '' }
						taken={ taken }
						onChange={ ( value ) =>
							write( { ...metadata, name: value } )
						}
					/>
				) }
				<BaseControl
					__nextHasNoMarginBottom
					help={ __(
						'Attributes connected to custom fields or other dynamic data.',
						'pattern-builder'
					) }
				>
					<BaseControl.VisualLabel>
						{ __( 'Attributes', 'pattern-builder' ) }
					</BaseControl.VisualLabel>
					<div className="pattern-builder-bindings__rows">
						{ supported.map( ( attribute ) => (
							<AttributeBindingRow
								key={ attribute }
								attribute={ attribute }
								type={ getAttributeType(
									blockType,
									attribute
								) }
								binding={ rows[ attribute ] }
								sources={ sources }
								canOverride={ isOn }
								overridesLabel={ overridesLabel }
								postType={ postType }
								postTypes={ postTypes }
								onPostType={ setPostType }
								onChange={ ( binding ) =>
									changeRow( attribute, binding )
								}
							/>
						) ) }
					</div>
				</BaseControl>
			</VStack>
		</PanelBody>
	);

	// WordPress 7.2 gives the inspector a Content tab, which is where it opens for a block
	// that has anything on it, and the panels of the default group are on another. The
	// panel goes where the person lands.
	return settingsAreInSidebar() ? (
		<InspectorControls group="content">{ panel }</InspectorControls>
	) : (
		<InspectorControls>{ panel }</InspectorControls>
	);
}

/**
 * Decides whether the selected block gets the panel: only in a pattern's editor, only where
 * the block can be edited freely, and only for a block WordPress can connect.
 *
 * @param {Object} props The block's edit props.
 */
function PatternBlockSettings( props ) {
	const { isPattern, isSynced } = useEditedPattern();
	const mode = useBlockEditingMode();
	const supported = useSelect(
		( select ) =>
			( select( blockEditorStore ).getSettings()
				.__experimentalBlockBindingsSupportedAttributes ||
				FALLBACK_SUPPORTED_ATTRIBUTES )[ props.name ],
		[ props.name ]
	);
	const isRegistered = useSelect(
		( select ) => !! select( blocksStore ).getBlockType( props.name ),
		[ props.name ]
	);

	if (
		! isPattern ||
		mode !== 'default' ||
		! isRegistered ||
		! supported?.length
	) {
		return null;
	}

	return (
		<PatternBlockPanel
			{ ...props }
			supported={ supported }
			isSynced={ isSynced }
		/>
	);
}

const withPatternBlockSettings = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => (
		<>
			<BlockEdit key="edit" { ...props } />
			{ props.isSelected && <PatternBlockSettings { ...props } /> }
		</>
	),
	'withPatternBlockSettings'
);

/**
 * Adds a pattern's block settings to the block inspector.
 */
export function registerPatternBlockSettings() {
	addFilter(
		'editor.BlockEdit',
		'pattern-builder/pattern-block-settings',
		withPatternBlockSettings
	);
}

/**
 * Marks the page while the document being edited is a pattern, which is what the plugin's
 * styles read to put WordPress's own two controls for the same job away.
 */
export function PatternEditingMarker() {
	const postType = useSelect(
		( select ) => select( editorStore ).getCurrentPostType(),
		[]
	);

	useEffect( () => {
		const { classList } = document.body;

		classList.toggle(
			EDITING_PATTERN_CLASS,
			PATTERN_POST_TYPES.includes( postType )
		);
		classList.toggle(
			EDITING_THEME_PATTERN_CLASS,
			postType === THEME_PATTERN
		);
		classList.toggle(
			WITHOUT_SUMMARY_CLASS,
			postType === THEME_PATTERN && ! settingsAreInSidebar()
		);

		return () =>
			classList.remove(
				EDITING_PATTERN_CLASS,
				EDITING_THEME_PATTERN_CLASS,
				WITHOUT_SUMMARY_CLASS
			);
	}, [ postType ] );

	return null;
}
