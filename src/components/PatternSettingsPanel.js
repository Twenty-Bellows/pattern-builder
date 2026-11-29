import { __ } from '@wordpress/i18n';
import {
	Button,
	FormTokenField,
	TextControl,
	TextareaControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useId, useMemo, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as blocksStore } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { chevronDown, chevronUp } from '@wordpress/icons';

import { PatternCategoriesControl } from './PatternCategoriesControl';
import { TEMPLATE_TYPES } from './patternKinds';
import { describeOrigin } from '../utils/origin';
import {
	THEME_PATTERN,
	editForSetting,
	hasSetting,
	postTypeLabel,
	postTypesFromTokens,
	readSetting,
} from '../utils/patternSettings';
import './PatternSettingsPanel.scss';

const ALL_TEMPLATE_TYPES = TEMPLATE_TYPES.map( ( type ) => type.slug );

/**
 * The post types a pattern can be a starter pattern for: the ones a person writes in.
 *
 * @return {Array<{slug: string, label: string}>} The post types.
 */
function useStarterPostTypes() {
	const types = useSelect(
		( select ) => select( coreStore ).getPostTypes( { per_page: -1 } ),
		[]
	);

	return useMemo(
		() =>
			( types || [] )
				.filter( ( type ) => type.viewable )
				.map( ( type ) => ( {
					slug: type.slug,
					label: type.labels?.singular_name || type.name || type.slug,
				} ) ),
		[ types ]
	);
}

/**
 * The settings folded away under the main ones.
 *
 * @param {Object}  props          Component props.
 * @param {Element} props.children The settings.
 */
function Advanced( { children } ) {
	const [ isOpen, setIsOpen ] = useState( false );
	const id = useId();

	return (
		<div className="pattern-builder-settings__advanced">
			<Button
				__next40pxDefaultSize
				className="pattern-builder-settings__advanced-toggle"
				variant="tertiary"
				aria-expanded={ isOpen }
				aria-controls={ id }
				icon={ isOpen ? chevronUp : chevronDown }
				iconPosition="right"
				onClick={ () => setIsOpen( ! isOpen ) }
			>
				{ __( 'Advanced', 'pattern-builder' ) }
			</Button>
			<div id={ id } hidden={ ! isOpen }>
				{ isOpen && <VStack spacing={ 4 }>{ children }</VStack> }
			</div>
		</div>
	);
}

/**
 * A pattern's settings, in one panel: the ones its kind of pattern has, the less used of
 * them folded away under Advanced.
 *
 * @param {Object}   props          Component props.
 * @param {Object}   props.record   The pattern's record, as edited.
 * @param {string}   props.postType 'pb_pattern' or 'wp_block'.
 * @param {string[]} props.omit     Settings shown somewhere else, to leave out.
 */
export const PatternSettingsPanel = ( { record, postType, omit = [] } ) => {
	const { editEntityRecord } = useDispatch( coreStore );
	const isThemePattern = postType === THEME_PATTERN;
	const has = ( key ) =>
		hasSetting( postType, key ) && ! omit.includes( key );
	const read = ( key ) => readSetting( record, postType, key );
	const change = ( key ) => ( value ) =>
		editEntityRecord(
			'postType',
			postType,
			record.id,
			editForSetting( record, postType, key, value )
		);

	const starterPostTypes = useStarterPostTypes();
	const allBlockTypes = useSelect(
		( select ) =>
			isThemePattern
				? select( blocksStore )
						.getBlockTypes()
						.map( ( blockType ) => blockType.name )
				: [],
		[ isThemePattern ]
	);

	return (
		<VStack spacing={ 4 } className="pattern-builder-settings">
			{ has( 'title' ) && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'pattern-builder' ) }
					value={ read( 'title' ) }
					onChange={ change( 'title' ) }
				/>
			) }
			{ has( 'description' ) && (
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __( 'Description', 'pattern-builder' ) }
					value={ read( 'description' ) }
					rows={ 3 }
					onChange={ change( 'description' ) }
				/>
			) }
			{ has( 'categories' ) && (
				<VStack spacing={ 1 }>
					<PatternCategoriesControl
						value={ read( 'categories' ) }
						onChange={ change( 'categories' ) }
					/>
					<Text variant="muted">
						{ __(
							'Type a new name to add a category to the theme.',
							'pattern-builder'
						) }
					</Text>
				</VStack>
			) }
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Synced', 'pattern-builder' ) }
				help={ __(
					'A synced pattern stays the same everywhere it is used, and changes everywhere when it is edited.',
					'pattern-builder'
				) }
				checked={ read( 'synced' ) }
				onChange={ change( 'synced' ) }
			/>
			{ has( 'inserter' ) && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Show in inserter', 'pattern-builder' ) }
					checked={ read( 'inserter' ) }
					onChange={ change( 'inserter' ) }
				/>
			) }
			{ has( 'postTypes' ) && (
				<FormTokenField
					__experimentalShowHowTo={ false }
					__experimentalExpandOnFocus
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Starter pattern for', 'pattern-builder' ) }
					placeholder={
						read( 'postTypes' ).length
							? undefined
							: __( 'Nothing', 'pattern-builder' )
					}
					value={ read( 'postTypes' ) }
					suggestions={ starterPostTypes
						.filter(
							( type ) =>
								! read( 'postTypes' ).includes( type.slug )
						)
						.map( ( type ) => type.label ) }
					displayTransform={ ( token ) =>
						postTypeLabel( token, starterPostTypes )
					}
					onChange={ ( tokens ) =>
						change( 'postTypes' )(
							postTypesFromTokens( tokens, starterPostTypes )
						)
					}
				/>
			) }

			<Advanced>
				{ has( 'keywords' ) && (
					<FormTokenField
						__experimentalShowHowTo={ false }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Keywords', 'pattern-builder' ) }
						value={ read( 'keywords' ) }
						tokenizeOnBlur
						onChange={ change( 'keywords' ) }
					/>
				) }
				{ has( 'viewportWidth' ) && (
					<NumberControl
						__next40pxDefaultSize
						label={ __( 'Viewport Width', 'pattern-builder' ) }
						help={ __(
							'The width, in pixels, the pattern is previewed at in the inserter.',
							'pattern-builder'
						) }
						value={ read( 'viewportWidth' ) }
						min={ 0 }
						onChange={ change( 'viewportWidth' ) }
					/>
				) }
				{ has( 'blockTypes' ) && (
					<FormTokenField
						__experimentalShowHowTo={ false }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Block Types', 'pattern-builder' ) }
						value={ read( 'blockTypes' ) }
						suggestions={ allBlockTypes }
						tokenizeOnBlur
						onChange={ change( 'blockTypes' ) }
					/>
				) }
				{ has( 'templateTypes' ) && (
					<FormTokenField
						__experimentalShowHowTo={ false }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Template Types', 'pattern-builder' ) }
						value={ read( 'templateTypes' ) }
						suggestions={ ALL_TEMPLATE_TYPES }
						tokenizeOnBlur
						onChange={ change( 'templateTypes' ) }
					/>
				) }
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Slug', 'pattern-builder' ) }
					help={
						isThemePattern
							? __(
									'Changing the slug moves the pattern’s file. Pages, templates and patterns that use this pattern are not updated, and show nothing in its place until they are.',
									'pattern-builder'
							  )
							: undefined
					}
					value={ read( 'slug' ) }
					onChange={ change( 'slug' ) }
				/>
				{ has( 'additionalMetadata' ) && (
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Additional Metadata', 'pattern-builder' ) }
						help={ __(
							'Anything else the pattern file’s header comment carries, such as the theme’s @package tags. Kept as written.',
							'pattern-builder'
						) }
						value={ read( 'additionalMetadata' ) }
						rows={ 4 }
						onChange={ change( 'additionalMetadata' ) }
					/>
				) }
				{ !! record.origin && (
					<Text variant="muted">
						{ describeOrigin( record.origin ) }
					</Text>
				) }
			</Advanced>
		</VStack>
	);
};
