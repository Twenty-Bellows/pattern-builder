/**
 * A pattern's settings: which there are, where each is kept, and how one is read from a
 * pattern's record and staged as an edit to it.
 *
 * A theme pattern keeps its settings in the header of its file, and its record names each
 * after the header. A site pattern is a post, and keeps the few that apply to one in the
 * post's own fields.
 */

/**
 * The post type of a pattern kept as a file in the theme.
 */
export const THEME_PATTERN = 'pb_pattern';

/**
 * The post type of a pattern kept in the database.
 */
export const SITE_PATTERN = 'wp_block';

/**
 * The post types whose editor is a pattern's editor.
 */
export const PATTERN_POST_TYPES = [ THEME_PATTERN, SITE_PATTERN ];

/**
 * The value of a site pattern's sync status when it is not synced; a synced one has none.
 */
const UNSYNCED = 'unsynced';

/**
 * Every setting, in the order the panel shows them.
 *
 * `header` is the line of a theme pattern's file the setting is written to. `fold` marks
 * the ones kept under Advanced. A setting a kind of pattern has no `read` for does not
 * apply to it.
 *
 * @type {Array<Object>}
 */
export const PATTERN_SETTINGS = [
	{
		key: 'title',
		header: 'Title',
		[ THEME_PATTERN ]: {
			read: ( record ) => rawText( record.title ),
			edit: ( value ) => ( { title: value } ),
		},
		[ SITE_PATTERN ]: {
			read: ( record ) => rawText( record.title ),
			edit: ( value ) => ( { title: value } ),
		},
	},
	{
		key: 'description',
		header: 'Description',
		[ THEME_PATTERN ]: {
			read: ( record ) => record.description || '',
			edit: ( value ) => ( { description: value } ),
		},
		// WordPress keeps a site pattern's description in the post's excerpt.
		[ SITE_PATTERN ]: {
			read: ( record ) => rawText( record.excerpt ),
			edit: ( value ) => ( { excerpt: value } ),
		},
	},
	{
		key: 'categories',
		header: 'Categories',
		[ THEME_PATTERN ]: {
			read: ( record ) => record.categories || [],
			edit: ( value ) => ( { categories: value } ),
		},
	},
	{
		key: 'synced',
		header: 'Synced',
		[ THEME_PATTERN ]: {
			read: ( record ) => !! record.synced,
			edit: ( value ) => ( { synced: !! value } ),
		},
		[ SITE_PATTERN ]: {
			read: ( record ) =>
				record.wp_pattern_sync_status !== UNSYNCED &&
				record.meta?.wp_pattern_sync_status !== UNSYNCED,
			edit: ( value, record ) => ( {
				meta: {
					...( record.meta || {} ),
					wp_pattern_sync_status: value ? null : UNSYNCED,
				},
			} ),
		},
	},
	{
		key: 'inserter',
		header: 'Inserter',
		[ THEME_PATTERN ]: {
			read: ( record ) => record.inserter !== false,
			edit: ( value ) => ( { inserter: !! value } ),
		},
	},
	{
		key: 'postTypes',
		header: 'Post Types',
		[ THEME_PATTERN ]: {
			read: ( record ) => record.postTypes || [],
			edit: ( value ) => ( { postTypes: value } ),
		},
	},
	{
		key: 'keywords',
		header: 'Keywords',
		fold: true,
		[ THEME_PATTERN ]: {
			read: ( record ) => record.keywords || [],
			edit: ( value ) => ( { keywords: value } ),
		},
	},
	{
		key: 'viewportWidth',
		header: 'Viewport Width',
		fold: true,
		[ THEME_PATTERN ]: {
			read: ( record ) => record.viewportWidth || '',
			edit: ( value ) => ( {
				viewportWidth:
					parseInt( value, 10 ) > 0 ? parseInt( value, 10 ) : null,
			} ),
		},
	},
	{
		key: 'blockTypes',
		header: 'Block Types',
		fold: true,
		[ THEME_PATTERN ]: {
			read: ( record ) => record.blockTypes || [],
			edit: ( value ) => ( { blockTypes: value } ),
		},
	},
	{
		key: 'templateTypes',
		header: 'Template Types',
		fold: true,
		[ THEME_PATTERN ]: {
			read: ( record ) => record.templateTypes || [],
			edit: ( value ) => ( { templateTypes: value } ),
		},
	},
	{
		key: 'slug',
		header: 'Slug',
		fold: true,
		// A theme pattern's slug is the part of its name after the theme's namespace.
		[ THEME_PATTERN ]: {
			read: ( record ) =>
				String( record.name || '' )
					.split( '/' )
					.slice( 1 )
					.join( '/' ),
			edit: ( value, record ) => ( {
				name: `${
					String( record.name || '' ).split( '/' )[ 0 ]
				}/${ cleanSlug( value ) }`,
			} ),
		},
		[ SITE_PATTERN ]: {
			read: ( record ) => record.slug || '',
			edit: ( value ) => ( { slug: cleanSlug( value ) } ),
		},
	},
	{
		key: 'additionalMetadata',
		fold: true,
		[ THEME_PATTERN ]: {
			read: ( record ) => record.additionalMetadata || '',
			edit: ( value ) => ( { additionalMetadata: value } ),
		},
	},
];

/**
 * The text of a field the REST API answers as `{ raw, rendered }` and the editor holds as
 * a string once it is edited.
 *
 * @param {Object|string|undefined} value The field.
 * @return {string} Its text.
 */
function rawText( value ) {
	if ( value && typeof value === 'object' ) {
		return value.raw || '';
	}

	return value || '';
}

/**
 * What a slug may hold: lower-case letters, digits and hyphens.
 *
 * @param {string} value What was typed.
 * @return {string} The slug.
 */
export function cleanSlug( value ) {
	return String( value )
		.toLowerCase()
		.replace( /[^a-z0-9-]+/g, '-' );
}

/**
 * The settings a kind of pattern has, in order.
 *
 * @param {string} postType `pb_pattern` or `wp_block`.
 * @return {string[]} Their keys.
 */
export function settingsFor( postType ) {
	return PATTERN_SETTINGS.filter( ( setting ) => !! setting[ postType ] ).map(
		( setting ) => setting.key
	);
}

/**
 * Whether a kind of pattern has a setting.
 *
 * @param {string} postType `pb_pattern` or `wp_block`.
 * @param {string} key      The setting.
 * @return {boolean} Whether it applies.
 */
export function hasSetting( postType, key ) {
	return settingsFor( postType ).includes( key );
}

/**
 * One setting's access for a kind of pattern.
 *
 * @param {string} postType `pb_pattern` or `wp_block`.
 * @param {string} key      The setting.
 * @return {Object|undefined} `{ read, edit }`.
 */
function accessTo( postType, key ) {
	return PATTERN_SETTINGS.find( ( setting ) => setting.key === key )?.[
		postType
	];
}

/**
 * A setting's value, from a pattern's record.
 *
 * @param {Object} record   The pattern's record, as edited.
 * @param {string} postType `pb_pattern` or `wp_block`.
 * @param {string} key      The setting.
 * @return {*} The value; undefined for a setting the kind of pattern does not have.
 */
export function readSetting( record, postType, key ) {
	return accessTo( postType, key )?.read( record || {} );
}

/**
 * The edit that sets a setting on a pattern's record.
 *
 * @param {Object} record   The pattern's record, as edited.
 * @param {string} postType `pb_pattern` or `wp_block`.
 * @param {string} key      The setting.
 * @param {*}      value    The new value.
 * @return {Object|undefined} What to pass to `editEntityRecord`.
 */
export function editForSetting( record, postType, key, value ) {
	return accessTo( postType, key )?.edit( value, record || {} );
}

/**
 * The post type a token of the Starter pattern for field names, by its label or its slug.
 *
 * @param {string} token     What was typed or chosen.
 * @param {Array}  postTypes The post types on offer, each `{ slug, label }`.
 * @return {string} The post type's slug, or the token when it names none on offer.
 */
function postTypeOf( token, postTypes ) {
	const wanted = String( token ).trim().toLowerCase();
	const found = ( postTypes || [] ).find(
		( type ) =>
			type.slug === wanted ||
			String( type.label ).toLowerCase() === wanted
	);

	return found ? found.slug : String( token ).trim();
}

/**
 * The post types the tokens of the Starter pattern for field name.
 *
 * @param {string[]} tokens    The field's tokens: labels, or slugs already.
 * @param {Array}    postTypes The post types on offer, each `{ slug, label }`.
 * @return {string[]} Slugs, each once.
 */
export function postTypesFromTokens( tokens, postTypes ) {
	return [
		...new Set(
			( tokens || [] )
				.map( ( token ) => postTypeOf( token, postTypes ) )
				.filter( Boolean )
		),
	];
}

/**
 * What a post type's token reads: its label, or its slug when it is not on offer.
 *
 * @param {string} slug      The post type.
 * @param {Array}  postTypes The post types on offer, each `{ slug, label }`.
 * @return {string} The words to show.
 */
export function postTypeLabel( slug, postTypes ) {
	return (
		( postTypes || [] ).find( ( type ) => type.slug === slug )?.label ||
		slug
	);
}

/**
 * Whether the editor shows a theme pattern's settings as fields of its own settings
 * sidebar, which WordPress 7.2 is the first to do.
 *
 * @return {boolean} Whether this WordPress does, as the server said when it printed the page.
 */
export function settingsAreInSidebar() {
	return !! window.patternBuilderSettings?.settingsInSidebar;
}

/**
 * Whether this is the plugin's own editing screen, rather than a pattern opened in one of
 * WordPress's editors.
 *
 * @return {boolean} Whether the page is Appearance → Pattern Builder in its edit mode.
 */
export function isOwnEditorScreen() {
	return !! window.patternBuilderAdmin?.pattern;
}
