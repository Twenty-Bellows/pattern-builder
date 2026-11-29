/**
 * The JavaScript half of the two fields Pattern Builder changes in the Site
 * Editor's Patterns list. `Pattern_Builder_Site_Editor` points core's `title`
 * and `sync-status` fields here; the default export is keyed by field id, and
 * what it holds replaces the same parts of core's own module.
 */

import { __, _x } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';
// A script module WordPress registers, not a package: resolved by the page's import map.
// eslint-disable-next-line import/no-unresolved
import coreFields from '@wordpress/core-fields/wp_block';

import { getEditUrl } from './edit-url';
import { getPatternKind, isSyncedPattern } from './pattern-item';

/**
 * The label of a row: where its pattern comes from and, for a synced one, that
 * it is.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} The label, or an empty string for a row that has none.
 */
export function getPatternLabel( item ) {
	const synced = isSyncedPattern( item );

	switch ( getPatternKind( item ) ) {
		case 'theme':
			return synced
				? _x(
						'Theme · Synced',
						'pattern source and sync status',
						'pattern-builder'
				  )
				: _x( 'Theme', 'pattern source', 'pattern-builder' );
		case 'site':
			return synced
				? _x(
						'Site · Synced',
						'pattern source and sync status',
						'pattern-builder'
				  )
				: _x( 'Site', 'pattern source', 'pattern-builder' );
		case 'plugin':
			return _x( 'Plugin', 'pattern source', 'pattern-builder' );
		default:
			return '';
	}
}

/**
 * What a row is sorted by under its label: theme patterns, then site patterns,
 * then a plugin's, and the synced first among each.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} A key that sorts as text.
 */
export function getPatternSortKey( item ) {
	const rank = { theme: 1, site: 2, plugin: 3 }[ getPatternKind( item ) ];

	return rank ? `${ rank }${ isSyncedPattern( item ) ? 'a' : 'b' }` : '9';
}

/**
 * One of core's own parts of a field, for the rows this module leaves alone.
 *
 * @param {string} field A field id.
 * @return {?Function} Core's `render` for it.
 */
const coreRender = ( field ) => coreFields?.[ field ]?.render ?? null;

/**
 * The title of a row. A theme pattern's is a link to the editor; every other
 * row keeps what WordPress renders for it.
 *
 * @param {Object} props      What DataViews passes a field's `render`.
 * @param {Object} props.item A row of the Patterns list.
 * @return {?Element} The title.
 */
function PatternTitle( props ) {
	const url = getEditUrl( props.item );
	const CoreTitle = coreRender( 'title' );

	if ( ! url ) {
		return CoreTitle ? <CoreTitle { ...props } /> : null;
	}

	return (
		<span className="fields-field__title fields-field__pattern-title">
			<a href={ url }>
				{ decodeEntities( props.item.title ) ||
					__( '(no title)', 'pattern-builder' ) }
			</a>
		</span>
	);
}

/**
 * The label of a row, in the place of core's sync status.
 *
 * @param {Object} props      What DataViews passes a field's `render`.
 * @param {Object} props.item A row of the Patterns list.
 * @return {?Element} The label.
 */
function PatternLabel( props ) {
	const label = getPatternLabel( props.item );
	const CoreStatus = coreRender( 'sync-status' );

	if ( ! label ) {
		return CoreStatus ? <CoreStatus { ...props } /> : null;
	}

	return (
		<span
			className={ `fields-field__pattern-sync-status fields-field__pattern-sync-status-${
				isSyncedPattern( props.item ) ? 'fully' : 'unsynced'
			}` }
		>
			{ label }
		</span>
	);
}

const fields = {
	title: { render: PatternTitle },
	'sync-status': {
		render: PatternLabel,
		getValue: ( { item } ) => getPatternSortKey( item ),
	},
};

export default fields;
