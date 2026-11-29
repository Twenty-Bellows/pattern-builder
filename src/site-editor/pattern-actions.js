/**
 * The JavaScript half of the actions Pattern Builder adds to the Site Editor's
 * Patterns list. `Pattern_Builder_Site_Editor` registers the serializable half
 * and points it here; the default export is keyed by action id.
 */

import { pencil } from '@wordpress/icons';

import { getEditUrl } from './edit-url';
import { isThemePatternItem } from './pattern-item';

const actions = {
	'pattern-builder-edit': {
		icon: pencil,
		isEligible: isThemePatternItem,
		callback: ( items ) => {
			const url = getEditUrl( items[ 0 ] );

			if ( url ) {
				window.location.href = url;
			}
		},
	},
};

export default actions;
