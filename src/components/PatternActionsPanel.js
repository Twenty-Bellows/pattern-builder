import { __ } from '@wordpress/i18n';
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';

import { usePatternActions } from './usePatternActions';

/**
 * Whole-pattern actions: duplicate, delete, and the two exports.
 *
 * @param {Object}   props             Component props.
 * @param {Object}   props.patternPost The pattern's entity record.
 * @param {string}   props.postType    'pb_pattern' or 'wp_block'.
 * @param {Function} props.onChanged   Called after the pattern list changes.
 */
export const PatternActionsPanel = ( { patternPost, postType, onChanged } ) => {
	const { busy, duplicate, startRemoving, exportJson, exportMarkup, dialog } =
		usePatternActions( { patternPost, postType, onChanged } );

	return (
		<VStack spacing={ 2 }>
			<Button
				variant="secondary"
				isBusy={ busy === 'duplicate' }
				disabled={ !! busy }
				onClick={ duplicate }
			>
				{ __( 'Duplicate', 'pattern-builder' ) }
			</Button>
			<Button variant="secondary" onClick={ exportJson }>
				{ __( 'Export JSON', 'pattern-builder' ) }
			</Button>
			<Button variant="secondary" onClick={ exportMarkup }>
				{ __( 'Export markup', 'pattern-builder' ) }
			</Button>
			<Button
				variant="tertiary"
				isDestructive
				isBusy={ busy === 'delete' }
				disabled={ !! busy }
				onClick={ startRemoving }
			>
				{ __( 'Delete', 'pattern-builder' ) }
			</Button>
			{ dialog }
		</VStack>
	);
};
