import { __ } from '@wordpress/i18n';

/**
 * Why Pattern Builder cannot change the active theme's files on this site, as the server
 * worked it out when the page was printed: the host does not allow file changes, or the web
 * server cannot write to the theme.
 *
 * @return {string} The reason, in words to show; empty when the theme can be written.
 */
export function themeWriteProblem() {
	const status = window.patternBuilderSettings?.themeWrite;

	return status && status.allowed === false ? status.message || '' : '';
}

/**
 * What else in the theme cannot be written on a site where patterns can be saved: a theme
 * whose own folder is read-only, say, with a patterns folder that is not.
 *
 * @return {string} The note, in words to show; empty when there is none.
 */
export function themeWriteNote() {
	const status = window.patternBuilderSettings?.themeWrite;

	return status && status.allowed !== false ? status.note || '' : '';
}

/**
 * What becomes of a template, a template part or styles saved in the Site Editor on a site
 * where they would have gone to the theme, had the theme been writable: nobody chose the
 * switch, so it stays off rather than failing every save.
 *
 * @return {string} The sentence to add to the reason; empty when it does not apply.
 */
export function templateSavesNote() {
	return window.patternBuilderSettings?.saveToTheme?.heldBack === true
		? __(
				'Templates, template parts and styles saved in the Site Editor stay on the site, as they do without Pattern Builder.',
				'pattern-builder'
		  )
		: '';
}
