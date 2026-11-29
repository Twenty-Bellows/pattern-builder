import { __ } from '@wordpress/i18n';
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';

import { describeOrigin } from '../utils/origin';
import { usePatternConversion } from './usePatternConversion';
import {
	usePatternCloudState,
	PatternCloudControls,
} from './PatternCloudPanel';

/**
 * Shows where a pattern is stored and converts it to the other storage.
 *
 * @param {Object} root0             Component props.
 * @param {Object} root0.patternPost The pattern's entity record.
 * @param {string} root0.postType    The pattern's post type.
 */
export const PatternSourcePanel = ( { patternPost, postType } ) => {
	const { isConverting, startConverting, label, help, dialog } =
		usePatternConversion( { patternPost, postType } );

	const isThemePattern = postType === 'pb_pattern';
	const patternType = isThemePattern ? 'theme' : 'user';
	const { state: cloudState, refresh: refreshCloud } = usePatternCloudState(
		patternType,
		patternPost?.id,
		patternPost?.modified
	);

	if ( ! patternPost ) {
		return null;
	}
	const content =
		typeof patternPost.content === 'string'
			? patternPost.content
			: patternPost.content?.raw || '';

	return (
		<VStack spacing={ 3 }>
			<Text variant="muted">
				{ isThemePattern
					? __(
							'This is a Theme Pattern, stored as a file in your current theme directory.',
							'pattern-builder'
					  )
					: __(
							'This is a User Pattern, stored in the database, and works across themes.',
							'pattern-builder'
					  ) }
			</Text>
			<Button
				variant="secondary"
				isBusy={ isConverting }
				disabled={ isConverting }
				onClick={ startConverting }
				hovertip={ help }
			>
				{ label }
			</Button>

			{ dialog }

			{ !! patternPost.origin && (
				<Text variant="muted" size="12px">
					{ describeOrigin( patternPost.origin ) }
				</Text>
			) }

			{ cloudState?.connected && (
				<div className="pattern-builder-source__cloud">
					<PatternCloudControls
						state={ cloudState }
						onRefresh={ refreshCloud }
						patternType={ patternType }
						patternId={ patternPost?.id }
						content={ content }
					/>
				</div>
			) }
		</VStack>
	);
};
