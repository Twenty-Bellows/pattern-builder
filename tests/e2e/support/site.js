/**
 * The site under test, as the helper plugin in `../mu-plugins` reports it.
 */

const HELPER = '/pattern-builder-e2e/v1';

/**
 * Compares two WordPress versions by their major and minor numbers, so that
 * `7.2-RC3`, `7.2` and `7.2.1` are all 7.2.
 *
 * @param {string} a A version.
 * @param {string} b A version.
 * @return {number} Negative, zero or positive, as `a` is older, the same or newer.
 */
function compareBranches( a, b ) {
	const [ majorA, minorA ] = branchOf( a );
	const [ majorB, minorB ] = branchOf( b );

	return majorA - majorB || minorA - minorB;
}

/**
 * The major and minor numbers of a WordPress version.
 *
 * @param {string} version A version, such as `7.2-RC3`.
 * @return {number[]} The two numbers.
 */
function branchOf( version ) {
	const match = /^(\d+)\.(\d+)/.exec( version );

	if ( ! match ) {
		throw new Error( `"${ version }" is not a WordPress version.` );
	}

	return [ Number( match[ 1 ] ), Number( match[ 2 ] ) ];
}

/**
 * Whether a WordPress version is inside a range.
 *
 * @param {string} version The version the site runs.
 * @param {string} range   A branch (`7.2`), or one behind a comparison
 *                         (`>= 7.2`, `< 7.2`, `> 6.8`, `<= 6.9`).
 * @return {boolean} Whether it is.
 */
function satisfies( version, range ) {
	const match = /^\s*(>=|<=|>|<|=)?\s*(\d+\.\d+)\s*$/.exec( range );

	if ( ! match ) {
		throw new Error(
			`"${ range }" is not a WordPress version range: write "7.2", ">= 7.2" or "< 7.2".`
		);
	}

	const difference = compareBranches( version, match[ 2 ] );

	switch ( match[ 1 ] ) {
		case '>=':
			return difference >= 0;
		case '<=':
			return difference <= 0;
		case '>':
			return difference > 0;
		case '<':
			return difference < 0;
		default:
			return difference === 0;
	}
}

class Site {
	/**
	 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Authenticated REST client.
	 * @param {string}                                                      wpVersion    The version the site reported.
	 * @param {boolean}                                                     runsAsRoot   Whether its PHP runs as root, which writes a read-only file.
	 */
	constructor( requestUtils, wpVersion, runsAsRoot = false ) {
		this.requestUtils = requestUtils;
		this.wpVersion = wpVersion;
		this.runsAsRoot = runsAsRoot;
	}

	/**
	 * Asks the site which WordPress it runs and wraps the answer.
	 *
	 * @param {import('@wordpress/e2e-test-utils-playwright').RequestUtils} requestUtils Authenticated REST client.
	 * @return {Promise<Site>} The site.
	 */
	static async connect( requestUtils ) {
		let info;

		try {
			info = await requestUtils.rest( { path: `${ HELPER }/site` } );
		} catch ( error ) {
			throw new Error(
				`${ requestUtils.baseURL } is not a browser-test site: it does not carry the helper in tests/e2e/mu-plugins. ` +
					`Start one from tests/e2e/wp-env/, or build one with bin/sqlite-site.sh. (${ error.message })`
			);
		}

		return new Site( requestUtils, info.wp_version, info.root === true );
	}

	/**
	 * Whether the site's WordPress is inside a range.
	 *
	 * @param {string} range `7.2`, `>= 7.2`, `< 7.2` and so on.
	 * @return {boolean} Whether it is.
	 */
	isWordPress( range ) {
		return satisfies( this.wpVersion, range );
	}

	/**
	 * Puts the theme copy and the database back to where every test starts.
	 */
	async reset() {
		await this.requestUtils.rest( {
			method: 'POST',
			path: `${ HELPER }/reset`,
		} );
	}

	/**
	 * Has the site carry a pattern a plugin registered, `e2e-plugin/banner`,
	 * titled Plugin Banner, from the next request until the next reset.
	 *
	 * @param {Object}  [options]
	 * @param {boolean} [options.inserter=true] Whether the plugin has it shown
	 *                                          in the inserter.
	 */
	async registerPluginPattern( { inserter = true } = {} ) {
		await this.requestUtils.rest( {
			method: 'POST',
			path: `${ HELPER }/plugin-pattern`,
			data: { inserter },
		} );
	}

	/**
	 * Has the site refuse to change the theme's files until the next reset, in
	 * one of the two ways a host does: `file-mods` allows no file changes, as
	 * `DISALLOW_FILE_MODS` does; `read-only` takes write permission away from
	 * every folder and file of the theme, which only stops a site whose PHP
	 * does not run as root (`runsAsRoot`).
	 *
	 * @param {'file-mods'|'read-only'} how Which.
	 */
	async blockThemeWrites( how ) {
		await this.requestUtils.rest( {
			method: 'POST',
			path: `${ HELPER }/theme-writes`,
			data: { blocked: how },
		} );
	}

	/**
	 * Connects the test user to a stand-in for patternbuilderwp.com that the
	 * site answers for itself: an account with an empty Personal collection.
	 * It lasts until the next reset, and nothing leaves the site.
	 */
	async connectCloudAccount() {
		await this.requestUtils.rest( {
			method: 'POST',
			path: `${ HELPER }/cloud-account`,
		} );
	}

	/**
	 * Reads a file of the active theme, as it is on the site's disk now.
	 *
	 * @param {string} path Path inside the theme, such as `patterns/hero.php`.
	 * @return {Promise<string|null>} Its contents, or null when there is no such file.
	 */
	async themeFile( path ) {
		const file = await this.requestUtils.rest( {
			path: `${ HELPER }/theme-file`,
			params: { path },
		} );

		return file.exists ? file.content : null;
	}

	/**
	 * Writes a pattern, a template, a template part, theme.json or a file of
	 * `styles/` into the site's copy of the theme, as someone editing the
	 * theme's files would. It lasts until the next reset.
	 *
	 * @param {string} path    Path inside the theme, such as `patterns/hero.php`.
	 * @param {string} content What the file holds.
	 */
	async writeThemeFile( path, content ) {
		await this.requestUtils.rest( {
			method: 'POST',
			path: `${ HELPER }/theme-file`,
			data: { path, content },
		} );
	}

	/**
	 * Lists every file of the active theme.
	 *
	 * @return {Promise<string[]>} Paths inside the theme, sorted.
	 */
	async themeFiles() {
		return this.requestUtils.rest( { path: `${ HELPER }/theme-files` } );
	}

	/**
	 * Lists the posts of one type the database holds, whatever their status: the rows a
	 * template or a template part saved on the site is kept as, for one.
	 *
	 * @param {string} type A post type, such as `wp_template_part`.
	 * @return {Promise<{id: number, name: string, status: string}[]>} The posts.
	 */
	async posts( type ) {
		return this.requestUtils.rest( {
			path: `${ HELPER }/posts`,
			params: { type },
		} );
	}

	/**
	 * Turns Save goes to the theme on or off, as its toggle does.
	 *
	 * @param {boolean} enabled Whether saving a template writes the theme's file.
	 */
	async setSaveToTheme( enabled ) {
		await this.requestUtils.rest( {
			method: 'POST',
			path: '/pattern-builder/v1/save-to-theme',
			data: { enabled },
		} );
	}

	/**
	 * Reads what PHP has logged since the test began.
	 *
	 * @return {Promise<string>} The debug log; empty when nothing was logged.
	 */
	async debugLog() {
		const log = await this.requestUtils.rest( {
			path: `${ HELPER }/debug-log`,
		} );

		return log.content;
	}
}

module.exports = { Site, satisfies };
