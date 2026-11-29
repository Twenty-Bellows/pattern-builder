/**
 * What the server tells the plugin's script modules.
 *
 * `Pattern_Builder_Site_Editor` answers WordPress's `script_module_data_*`
 * filter with the same facts for each of them, and WordPress prints those as
 * JSON beside the import map.
 */

const DATA_SELECTOR =
	'script[type="application/json"][id^="wp-script-module-data-@pattern-builder/"]';

let settings;

/**
 * The settings printed for the plugin's script modules.
 *
 * @return {Object} The settings, empty when none were printed.
 */
export function getSettings() {
	if ( settings === undefined ) {
		settings = {};
		try {
			settings =
				JSON.parse(
					document.querySelector( DATA_SELECTOR )?.textContent ?? ''
				) ?? {};
		} catch {}
	}

	return settings;
}

/**
 * Forgets what was read, so the next call reads the page again.
 *
 * @return {void}
 */
export function resetSettings() {
	settings = undefined;
}
