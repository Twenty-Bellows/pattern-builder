/**
 * Reading a row of the Site Editor's Patterns list.
 *
 * Every registered pattern is listed there as an item of type `pattern` whose
 * `name` is its slug, whoever registered it. The server says which are files in
 * the theme and which something else registered, and lists a synced theme
 * pattern under the name of the companion entry that inserts a reference to
 * it. A pattern made on the site is a `wp_block` record.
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
 * The `type` of a pattern made on the site.
 */
const SITE_PATTERN_TYPE = 'wp_block';

/**
 * Where a row's pattern comes from.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {?string} `theme`, `theme-directory`, `plugin` or `site`, or null for
 *                   a row that is none of them: a template part, or a pattern
 *                   the server did not describe.
 */
export function getPatternKind( item ) {
	if ( item?.type === SITE_PATTERN_TYPE ) {
		return 'site';
	}
	if ( item?.type !== REGISTERED_PATTERN_TYPE ) {
		return null;
	}

	return [ 'theme', 'theme-directory', 'plugin' ].includes(
		item.patternBuilderSource
	)
		? item.patternBuilderSource
		: null;
}

/**
 * Whether a row's pattern is synced: a theme pattern whose file says so, or a
 * site pattern WordPress keeps in sync, which is every one not marked
 * otherwise.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {boolean} Whether the pattern is synced.
 */
export function isSyncedPattern( item ) {
	switch ( getPatternKind( item ) ) {
		case 'theme':
			return item.patternBuilderSynced === true;
		case 'site':
			return (
				item.meta?.wp_pattern_sync_status !== 'unsynced' &&
				( item.wp_pattern_sync_status || 'fully' ) === 'fully'
			);
		default:
			return false;
	}
}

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

/**
 * The title of a row's pattern, as text.
 *
 * @param {Object} item A row of the Patterns list.
 * @return {string} The title, empty when the pattern has none.
 */
export function getPatternTitle( item ) {
	const title = item?.title;

	return typeof title === 'string'
		? title
		: title?.raw ?? title?.rendered ?? '';
}
