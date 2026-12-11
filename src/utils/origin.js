import { __, sprintf } from '@wordpress/i18n';

/**
 * What a pattern's `Origin:` can name.
 */

/**
 * The scheme an origin carries when it names something that is not a pattern on the cloud.
 * An origin with a scheme is local to this site and never travels with an upload; a cloud
 * name has none, and is the only kind the service can resolve to a page. A colon cannot
 * occur in a cloud name, whose every segment is a slug, so the two can never be mistaken for
 * one another.
 *
 * Mirrors `Pattern_File_Store::ORIGIN_PLUGIN_SCHEME`.
 */
export const PLUGIN_ORIGIN_SCHEME = 'plugin:';

/**
 * The one line a pattern's `Origin:` is shown as.
 *
 * A bare origin is a cloud name and says so plainly. One carrying a scheme names something
 * that is not on the cloud — today only a pattern a plugin registered — and is said
 * differently, because "originally from twentig/hero" would read as a cloud pattern anyone
 * could go and look at.
 *
 * @param {string} origin The pattern's origin.
 * @return {string} The line to show.
 */
export function describeOrigin( origin ) {
	if ( origin.startsWith( PLUGIN_ORIGIN_SCHEME ) ) {
		return sprintf(
			/* translators: %s: the registered pattern this one was copied from, e.g. twentig/hero. */
			__( 'Copied from the plugin pattern %s', 'pattern-builder' ),
			origin.slice( PLUGIN_ORIGIN_SCHEME.length )
		);
	}

	return sprintf(
		/* translators: %s: the pattern this one was copied from, e.g. studio-a/heroes/hero. */
		__( 'Originally from %s', 'pattern-builder' ),
		origin
	);
}
