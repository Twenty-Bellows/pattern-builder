/**
 * Boots the WordPress editor — core's `@wordpress/edit-post` package, the same editor that
 * powers post.php — bound to the pattern's entity, so every pattern (file-backed
 * `pb_pattern` or `wp_block` post) is edited in one place with the full core editing
 * experience.
 */

import domReady from '@wordpress/dom-ready';
import { dispatch } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { registerPlugin } from '@wordpress/plugins';
import { Button } from '@wordpress/components';
import { __, isRTL } from '@wordpress/i18n';
import { chevronLeft, chevronRight } from '@wordpress/icons';
import {
	initializeEditor,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalMainDashboardButton as MainDashboardButton,
} from '@wordpress/edit-post';

/**
 * The editor assumes it lives at post.php and rewrites the address bar to
 * `post.php?post={id}` as it settles (its BrowserURL component).
 */
function keepPageUrl() {
	const original = window.history.replaceState.bind( window.history );

	window.history.replaceState = ( state, title, url ) => {
		if ( typeof url === 'string' && url.startsWith( 'post.php' ) ) {
			return;
		}

		return original( state, title, url );
	};
}

/**
 * The fullscreen-mode close button.
 *
 * @param {Object} props     Component props.
 * @param {string} props.url The URL to go back to.
 */
function BackButton( { url } ) {
	return (
		<MainDashboardButton>
			<Button
				size="compact"
				href={ url }
				label={ __( 'Back', 'pattern-builder' ) }
				showTooltip
				tooltipPosition="bottom"
				icon={ isRTL() ? chevronRight : chevronLeft }
			/>
		</MainDashboardButton>
	);
}

/**
 * Boots the editor for the pattern named by the page settings.
 *
 * @param {Object} settings The settings the PHP side printed.
 */
export function bootPatternEditor( settings ) {
	keepPageUrl();

	registerPlugin( 'pattern-builder-back-button', {
		render: () => (
			<BackButton url={ settings.backUrl || settings.adminUrl } />
		),
	} );

	const isUserPattern = settings.patternType === 'user';

	domReady( () => {
		initializeEditor(
			'pattern-builder-admin',
			isUserPattern ? 'wp_block' : 'pb_pattern',
			isUserPattern ? Number( settings.pattern ) : settings.pattern,
			settings.editorSettings || {},
			null
		);
		// Where the editor shows a pattern's settings as its own fields, they are part of
		// the summary this would take away.
		if ( ! settings.settingsInSidebar ) {
			dispatch( editorStore ).removeEditorPanel( 'post-status' );
		}
	} );
}
