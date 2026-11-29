/**
 * The JavaScript half of a theme pattern's settings, which WordPress 7.2 shows as fields
 * of the editor's own settings sidebar. `Pattern_Builder_Site_Editor` registers the
 * serializable half and points it here; the default export is keyed by field id.
 */

import { __ } from '@wordpress/i18n';
import { BaseControl } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';

import { PatternCategoriesControl } from '../components/PatternCategoriesControl';
import {
	BlockTypesField,
	StarterPostTypes,
	StarterPostTypesField,
	TemplateTypesField,
} from '../components/PatternTokenFields';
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

/**
 * A field's control out of one of the plugin's own, which takes a value and gives one back.
 *
 * @param {string}   id      The field, and the property of the record it edits.
 * @param {Function} Control The control.
 * @return {Function} What a form renders to edit the field.
 */
const editWith = ( id, Control ) =>
	function Edit( { data, onChange } ) {
		return (
			<Control
				value={ data[ id ] || [] }
				onChange={ ( value ) => onChange( { [ id ]: value } ) }
			/>
		);
	};

/**
 * Writes a text field that has been emptied as empty text, which is saved, where a form
 * may hand back nothing at all, which is not.
 *
 * @param {string} id The field, and the property of the record it edits.
 * @return {Function} What a form calls with the field's new value.
 */
const textOrEmpty =
	( id ) =>
	( { value } ) => ( { [ id ]: value ?? '' } );

const fields = {
	description: { setValue: textOrEmpty( 'description' ) },
	additionalMetadata: { setValue: textOrEmpty( 'additionalMetadata' ) },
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
		Edit: editWith( 'postTypes', StarterPostTypesField ),
		render: ( { item } ) => <StarterPostTypes value={ item.postTypes } />,
	},
	// An emptied width is sent as null, which takes the header away.
	viewportWidth: {
		setValue: ( { value } ) =>
			editForSetting( {}, THEME_PATTERN, 'viewportWidth', value ),
	},
	blockTypes: { Edit: editWith( 'blockTypes', BlockTypesField ) },
	templateTypes: { Edit: editWith( 'templateTypes', TemplateTypesField ) },
	'pattern-slug': {
		getValue: ( { item } ) => readSetting( item, THEME_PATTERN, 'slug' ),
		setValue: ( { item, value } ) =>
			editForSetting( item, THEME_PATTERN, 'slug', value ),
	},
};

export default fields;
