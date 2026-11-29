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
