import { __, sprintf } from '@wordpress/i18n';
import { Button, Flex, FlexItem, Modal } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useEffect, useRef, useState } from '@wordpress/element';

import { describePost } from './PatternConversionDialog';
import {
	OVERRIDES_IN_USE,
	answerOverrideQuestion,
	askAboutOverrides,
	onOverrideQuestion,
	withoutFailureNotice,
} from '../utils/overrideChangeGuard';
import { confirmOverridesOnce } from '../utils/overrideConfirmation';
import { THEME_PATTERN } from '../utils/patternSettings';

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
 * Turns the server's refusal of a theme pattern's save into the question it stands for.
 *
 * The server will not store a change that takes a name away from places that fill it
 * unless it is told the person was shown them, and that holds for every way a save is
 * made. So the editor does not guess beforehand: it saves, and when the answer is that
 * refusal it asks, with the places the refusal carries, and saves again with the person's
 * word if they give it.
 */
function useRefusedSave() {
	const refusal = useSelect( ( select ) => {
		const { getCurrentPostType, getCurrentPostId } = select( editorStore );

		if ( getCurrentPostType() !== THEME_PATTERN ) {
			return null;
		}

		const error = select( coreStore ).getLastEntitySaveError(
			'postType',
			THEME_PATTERN,
			getCurrentPostId()
		);

		return error?.code === OVERRIDES_IN_USE ? error : null;
	}, [] );
	const { savePost } = useDispatch( editorStore );
	const asked = useRef( null );

	useEffect( () => {
		if ( ! refusal || asked.current === refusal ) {
			return;
		}

		asked.current = refusal;
		// The question says what the editor's notice of a failed save would.
		withoutFailureNotice();
		askAboutOverrides(
			{
				removed: refusal.data?.removed || [],
				added: refusal.data?.added || [],
				places: refusal.data?.places || [],
			},
			{ refused: true }
		).then( ( goAhead ) => {
			if ( goAhead ) {
				confirmOverridesOnce();
				savePost();
			}
		} );
	}, [ refusal, savePost ] );
}

/**
 * Asks before a save that turns off or renames overrides some place already fills.
 */
export function PatternOverridesDialog() {
	const [ question, setQuestion ] = useState( null );

	useEffect( () => onOverrideQuestion( setQuestion ), [] );
	useRefusedSave();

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
