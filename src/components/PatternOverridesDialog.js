import { __, sprintf } from '@wordpress/i18n';
import { Button, Flex, FlexItem, Modal } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';

import { describePost } from './PatternConversionDialog';
import {
	answerOverrideQuestion,
	onOverrideQuestion,
} from '../utils/overrideChangeGuard';

/**
 * One line for a place that fills a pattern's overrides.
 *
 * @param {Object} place `{ kind, id, title, names }`, with `postType` for a post.
 * @return {string} What to show.
 */
export function describePlace( place ) {
	const where =
		place.kind === 'post'
			? describePost( place )
			: sprintf(
					/* translators: 1: a pattern's or template's title, 2: what it is, e.g. template. */
					__( '%1$s (%2$s)', 'pattern-builder' ),
					place.title || place.id,
					place.kind
			  );

	return sprintf(
		/* translators: 1: a place, e.g. "About (page)", 2: the names of the blocks it fills. */
		__( '%1$s — %2$s', 'pattern-builder' ),
		where,
		place.names.join( ', ' )
	);
}

/**
 * Asks before a save that turns off or renames overrides some place already fills.
 */
export function PatternOverridesDialog() {
	const [ question, setQuestion ] = useState( null );

	useEffect( () => onOverrideQuestion( setQuestion ), [] );

	if ( ! question ) {
		return null;
	}

	return (
		<Modal
			title={ __( 'Save this pattern?', 'pattern-builder' ) }
			onRequestClose={ () => answerOverrideQuestion( false ) }
			className="pattern-builder-conversion"
			size="medium"
		>
			<p>
				{ sprintf(
					/* translators: %s: the names of blocks, e.g. "Title, Price". */
					__(
						'These blocks no longer allow overrides under the name instances fill: %s. Each of these places will show the pattern’s own content there instead.',
						'pattern-builder'
					),
					question.removed.join( ', ' )
				) }
			</p>
			<ul>
				{ question.places.map( ( place ) => (
					<li key={ `${ place.kind }:${ place.id }` }>
						{ describePlace( place ) }
					</li>
				) ) }
			</ul>
			{ question.added.length > 0 && (
				<p>
					{ __(
						'A block that was renamed keeps nothing from these places: what they hold is stored under the old name.',
						'pattern-builder'
					) }
				</p>
			) }
			<Flex justify="flex-end">
				<FlexItem>
					<Button
						variant="tertiary"
						onClick={ () => answerOverrideQuestion( false ) }
					>
						{ __( 'Cancel', 'pattern-builder' ) }
					</Button>
				</FlexItem>
				<FlexItem>
					<Button
						variant="primary"
						onClick={ () => answerOverrideQuestion( true ) }
					>
						{ __( 'Save', 'pattern-builder' ) }
					</Button>
				</FlexItem>
			</Flex>
		</Modal>
	);
}
