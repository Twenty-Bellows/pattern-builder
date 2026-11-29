/**
 * Reading a row of the Site Editor's Patterns list.
 *
 * Every registered pattern is listed there as an item of type `pattern` whose
 * `name` is its slug, whoever registered it. The server marks the ones that are
 * files in the theme, and lists a synced one under the name of the companion
 * entry that inserts a reference to it.
 */

/**
 * What `Synced_Patterns::INSERTER_SUFFIX` appends to a synced pattern's slug.
 */
export const SYNCED_INSTANCE_SUFFIX = '--synced-instance';

/**
 * The `type` the Patterns list gives a registered pattern.
 */
const REGISTERED_PATTERN_TYPE = 'pattern';

/**
 * The slug of the pattern a row stands for.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} The pattern's slug, or an empty string for a row that has none.
 */
export function getPatternSlug( item ) {
	const name = typeof item?.name === 'string' ? item.name : '';

	return name.endsWith( SYNCED_INSTANCE_SUFFIX )
		? name.slice( 0, -SYNCED_INSTANCE_SUFFIX.length )
		: name;
}

/**
 * Whether a row is a pattern file in the theme.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {boolean} Whether Pattern Builder can open and write it.
 */
export function isThemePatternItem( item ) {
	return (
		item?.type === REGISTERED_PATTERN_TYPE &&
		item.patternBuilderSource === 'theme' &&
		getPatternSlug( item ) !== ''
	);
}

/**
 * The theme pattern a row stands for, in the shape the rest of the plugin
 * passes around: its slug as `id` and `name`, and `theme` as its `source`.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {?Object} The pattern, or null for any other row.
 */
export function getThemePattern( item ) {
	if ( ! isThemePatternItem( item ) ) {
		return null;
	}

	const slug = getPatternSlug( item );

	return { id: slug, name: slug, title: item.title ?? '', source: 'theme' };
}
