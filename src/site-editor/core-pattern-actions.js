/**
 * WordPress's own Duplicate for patterns, offered only where what it makes is
 * what the person asked for.
 *
 * Core's action copies any pattern into a site pattern. On a theme pattern
 * that is not a duplicate, and on a plugin's it is not the copy the list
 * offers, so on those two rows it steps aside for the plugin's own actions.
 * Everything else about it is core's: this module imports core's and hands it
 * back.
 */

// A script module WordPress registers, not a package: resolved by the page's import map.
// eslint-disable-next-line import/no-unresolved
import coreActions from '@wordpress/core-actions/wp_block';

import { getPatternKind } from './pattern-item';

const duplicate = coreActions?.[ 'duplicate-pattern' ] ?? {};

const actions = {
	'duplicate-pattern': {
		...duplicate,
		isEligible: ( item ) =>
			! [ 'theme', 'plugin' ].includes( getPatternKind( item ) ) &&
			( duplicate.isEligible?.( item ) ?? true ),
	},
};

export default actions;
