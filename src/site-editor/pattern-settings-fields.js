/**
 * The JavaScript half of a theme pattern's settings, which WordPress 7.2 shows as fields
 * of the editor's own settings sidebar. `Pattern_Builder_Site_Editor` registers the
 * serializable half and points it here; the default export is keyed by field id.
 */

import { __ } from '@wordpress/i18n';
import { BaseControl } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { select, useSelect } from '@wordpress/data';
import { store as blocksStore } from '@wordpress/blocks';

import { PatternCategoriesControl } from '../components/PatternCategoriesControl';
import { TEMPLATE_TYPES } from '../components/patternKinds';
import { categoryLabel } from '../utils/themeCategories';
import {
	THEME_PATTERN,
	editForSetting,
	readSetting,
} from '../utils/patternSettings';

/**
 * A theme pattern's categories, to choose from and to add to: the control the plugin's own
 * panel uses on a WordPress without these fields.
 *
 * @param {Object}   props          What a form gives a field's control.
 * @param {Object}   props.data     The pattern's record, as edited.
 * @param {Function} props.onChange Called with the edit to make.
 */
function CategoriesEdit( { data, onChange } ) {
	return (
		<BaseControl
			__nextHasNoMarginBottom
			help={ __(
				'Type a new name to add a category to the theme.',
				'pattern-builder'
			) }
		>
			<PatternCategoriesControl
				value={ data.categories || [] }
				onChange={ ( categories ) => onChange( { categories } ) }
			/>
		</BaseControl>
	);
}

/**
 * A theme pattern's categories, by their labels.
 *
 * @param {Object} props      What a form gives a field to show.
 * @param {Object} props.item The pattern's record, as edited.
 */
function CategoriesView( { item } ) {
	const registered = useSelect(
		( registry ) => registry( coreStore ).getBlockPatternCategories(),
		[]
	);

	return ( item.categories || [] )
		.map( ( slug ) => categoryLabel( slug, registered ) )
		.join( ', ' );
}

/**
 * Whether a setting is on, in the words the control beside it uses.
 *
 * @param {string} id The field.
 * @return {Function} What a form calls to show the field.
 */
const yesOrNo =
	( id ) =>
	( { item } ) =>
		readSetting( item, THEME_PATTERN, id )
			? __( 'Yes', 'pattern-builder' )
			: __( 'No', 'pattern-builder' );

const fields = {
	categories: {
		Edit: CategoriesEdit,
		render: CategoriesView,
	},
	synced: {
		getValue: ( { item } ) => readSetting( item, THEME_PATTERN, 'synced' ),
		render: yesOrNo( 'synced' ),
	},
	inserter: {
		getValue: ( { item } ) =>
			readSetting( item, THEME_PATTERN, 'inserter' ),
		render: yesOrNo( 'inserter' ),
	},
	postTypes: {
		render: ( { item, field } ) =>
			( item.postTypes || [] )
				.map(
					( slug ) =>
						( field?.elements || [] ).find(
							( element ) => element.value === slug
						)?.label || slug
				)
				.join( ', ' ),
	},
	blockTypes: {
		getElements: async () =>
			select( blocksStore )
				.getBlockTypes()
				.map( ( { name } ) => ( { value: name, label: name } ) ),
	},
	templateTypes: {
		elements: TEMPLATE_TYPES.map( ( { slug } ) => ( {
			value: slug,
			label: slug,
		} ) ),
	},
	'pattern-slug': {
		getValue: ( { item } ) => readSetting( item, THEME_PATTERN, 'slug' ),
		setValue: ( { item, value } ) =>
			editForSetting( item, THEME_PATTERN, 'slug', value ),
	},
};

export default fields;
