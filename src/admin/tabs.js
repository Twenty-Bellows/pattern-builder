/**
 * The tabs of Appearance → Pattern Builder: which there are, in what order, and which one the
 * screen opens on.
 */

import { __ } from '@wordpress/i18n';

export const THEME = 'theme';
export const USER = 'user';
export const PLUGIN = 'plugin';
export const UPLOADED = 'uploaded';
export const COMMUNITY = 'community';
export const AGENTS = 'agents';

/**
 * The tabs, in order. Where the Site Editor's Patterns list is where patterns are browsed and
 * managed, the screen leads with what that list has no place for and keeps Theme, the one
 * list that shows the patterns the Site Editor leaves out.
 *
 * @param {boolean} hasSiteEditorPatterns Whether Pattern Builder is in the Site Editor's
 *                                        Patterns list on this WordPress.
 * @return {Array<{key: string, label: string}>} The tabs.
 */
export function browseTabs( hasSiteEditorPatterns ) {
	if ( hasSiteEditorPatterns ) {
		return [
			{ key: UPLOADED, label: __( 'My collections', 'pattern-builder' ) },
			{ key: COMMUNITY, label: __( 'Directory', 'pattern-builder' ) },
			{ key: AGENTS, label: __( 'Agent', 'pattern-builder' ) },
			{ key: THEME, label: __( 'Theme', 'pattern-builder' ) },
		];
	}

	return [
		{ key: THEME, label: __( 'Theme', 'pattern-builder' ) },
		{ key: USER, label: __( 'User', 'pattern-builder' ) },
		{ key: PLUGIN, label: __( 'Plugin', 'pattern-builder' ) },
		{ key: UPLOADED, label: __( 'Uploaded', 'pattern-builder' ) },
		{ key: COMMUNITY, label: __( 'Directory', 'pattern-builder' ) },
		{ key: AGENTS, label: __( 'Agents', 'pattern-builder' ) },
	];
}

/**
 * The tab the screen opens on. A tab the address names always wins. Otherwise it is Theme,
 * except for someone connected to patternbuilderwp.com where the collections lead: both
 * cloud tabs are a sign-in form until then, and the plugin is whole without an account.
 *
 * An address naming a tab this WordPress does not show, or none there is, opens Theme.
 *
 * @param {Object}                 options           Options.
 * @param {Array<{key: string}>}   options.tabs      The tabs, from `browseTabs()`.
 * @param {string|null|undefined}  options.requested The address's `tab`, if it has one.
 * @param {boolean}                options.connected Whether this user is connected to the
 *                                                   cloud.
 * @return {string} A tab key.
 */
export function initialTab( { tabs, requested, connected } ) {
	if ( requested ) {
		return tabs.some( ( tab ) => tab.key === requested )
			? requested
			: THEME;
	}

	return connected && tabs[ 0 ]?.key === UPLOADED ? UPLOADED : THEME;
}
