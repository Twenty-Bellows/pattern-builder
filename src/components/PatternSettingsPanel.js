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
import { useId, useState } from '@wordpress/element';
import { useDispatch } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { chevronDown, chevronUp } from '@wordpress/icons';

import { PatternCategoriesControl } from './PatternCategoriesControl';
import {
	BlockTypesField,
	StarterPostTypesField,
	TemplateTypesField,
} from './PatternTokenFields';
import { describeOrigin } from '../utils/origin';
import {
	THEME_PATTERN,
	editForSetting,
	hasSetting,
	readSetting,
} from '../utils/patternSettings';
import './PatternSettingsPanel.scss';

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
				<StarterPostTypesField
					value={ read( 'postTypes' ) }
					onChange={ change( 'postTypes' ) }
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
					<BlockTypesField
						value={ read( 'blockTypes' ) }
						onChange={ change( 'blockTypes' ) }
					/>
				) }
				{ has( 'templateTypes' ) && (
					<TemplateTypesField
						value={ read( 'templateTypes' ) }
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
