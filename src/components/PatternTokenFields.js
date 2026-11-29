/**
 * The three settings of a theme pattern that are lists to choose from and to add to: the
 * post types it is a starter pattern for, and the block types and template types it is
 * offered in. Each suggests what this site has and takes anything typed, because a pattern
 * file may name a post type, a block or a template this site does not have.
 *
 * The plugin's own panel renders them, and so do the fields of the editor's settings
 * sidebar on a WordPress that lists a pattern's settings itself.
 */

import { __ } from '@wordpress/i18n';
import { FormTokenField } from '@wordpress/components';
import { store as blocksStore } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';

import { TEMPLATE_TYPES } from './patternKinds';
import { postTypeLabel, postTypesFromTokens } from '../utils/patternSettings';

const ALL_TEMPLATE_TYPES = TEMPLATE_TYPES.map( ( type ) => type.slug );

/**
 * The post type of an uploaded file, which is viewable and which nobody writes from a
 * starter pattern.
 */
const ATTACHMENT = 'attachment';

/**
 * The post types a pattern is offered for: the ones a person writes in.
 *
 * @return {Array<{slug: string, label: string}>} The post types.
 */
export function useAuthoredPostTypes() {
	const types = useSelect(
		( select ) => select( coreStore ).getPostTypes( { per_page: -1 } ),
		[]
	);

	return useMemo(
		() =>
			( types || [] )
				.filter( ( type ) => type.viewable && type.slug !== ATTACHMENT )
				.map( ( type ) => ( {
					slug: type.slug,
					label: type.labels?.singular_name || type.name || type.slug,
				} ) ),
		[ types ]
	);
}

/**
 * The post types a pattern is a starter pattern for, by their labels.
 *
 * @param {Object}   props       Component props.
 * @param {string[]} props.value The post types.
 */
export function StarterPostTypes( { value } ) {
	const postTypes = useAuthoredPostTypes();

	return ( value || [] )
		.map( ( slug ) => postTypeLabel( slug, postTypes ) )
		.join( ', ' );
}

/**
 * Which post types offer the pattern as a starter pattern.
 *
 * @param {Object}   props          Component props.
 * @param {string[]} props.value    The post types.
 * @param {Function} props.onChange Called with the new post types.
 */
export function StarterPostTypesField( { value, onChange } ) {
	const postTypes = useAuthoredPostTypes();
	const chosen = value || [];

	return (
		<FormTokenField
			__experimentalShowHowTo={ false }
			__experimentalExpandOnFocus
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Starter pattern for', 'pattern-builder' ) }
			placeholder={
				chosen.length ? undefined : __( 'Nothing', 'pattern-builder' )
			}
			value={ chosen }
			suggestions={ postTypes
				.filter( ( type ) => ! chosen.includes( type.slug ) )
				.map( ( type ) => type.label ) }
			displayTransform={ ( token ) => postTypeLabel( token, postTypes ) }
			tokenizeOnBlur
			onChange={ ( tokens ) =>
				onChange( postTypesFromTokens( tokens, postTypes ) )
			}
		/>
	);
}

/**
 * The block types the pattern is offered in.
 *
 * @param {Object}   props          Component props.
 * @param {string[]} props.value    The block types.
 * @param {Function} props.onChange Called with the new block types.
 */
export function BlockTypesField( { value, onChange } ) {
	const blockTypes = useSelect(
		( select ) =>
			select( blocksStore )
				.getBlockTypes()
				.map( ( blockType ) => blockType.name ),
		[]
	);

	return (
		<FormTokenField
			__experimentalShowHowTo={ false }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Block Types', 'pattern-builder' ) }
			value={ value || [] }
			suggestions={ blockTypes }
			tokenizeOnBlur
			onChange={ onChange }
		/>
	);
}

/**
 * The template types the pattern is offered for.
 *
 * @param {Object}   props          Component props.
 * @param {string[]} props.value    The template types.
 * @param {Function} props.onChange Called with the new template types.
 */
export function TemplateTypesField( { value, onChange } ) {
	return (
		<FormTokenField
			__experimentalShowHowTo={ false }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Template Types', 'pattern-builder' ) }
			value={ value || [] }
			suggestions={ ALL_TEMPLATE_TYPES }
			tokenizeOnBlur
			onChange={ onChange }
		/>
	);
}
