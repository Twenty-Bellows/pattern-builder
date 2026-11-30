import { __, sprintf } from '@wordpress/i18n';
import { Button, Flex, FlexItem, Modal } from '@wordpress/components';

import { describePost } from './PatternConversionDialog';
import { describeFile, fileKey } from '../utils/patternDeletion';

/**
 * Asks before deleting a pattern that is in use.
 *
 * @param {Object}   props           Component props.
 * @param {Object}   props.instances What `pattern-builder/v1/instances` answered.
 * @param {boolean}  props.isBusy    Whether the delete is running.
 * @param {Function} props.onConfirm Called to go ahead.
 * @param {Function} props.onCancel  Called to close without deleting.
 */
export function PatternDeleteDialog( {
	instances,
	isBusy,
	onConfirm,
	onCancel,
} ) {
	const unnamed = instances.postTotal - instances.posts.length;

	return (
		<Modal
			title={ __( 'Delete this pattern?', 'pattern-builder' ) }
			onRequestClose={ isBusy ? () => {} : onCancel }
			className="pattern-builder-conversion"
			size="medium"
		>
			<p>
				{ __(
					'This pattern is in use. Each of these places will show nothing where the pattern was. This cannot be undone.',
					'pattern-builder'
				) }
			</p>
			<ul>
				{ instances.files.map( ( place ) => (
					<li key={ fileKey( place ) }>
						<code>{ describeFile( place ) }</code>
					</li>
				) ) }
				{ instances.plugins.map( ( place ) => (
					<li key={ place.name }>
						<code>{ place.name }</code>
					</li>
				) ) }
				{ instances.posts.map( ( post ) => (
					<li key={ post.id }>{ describePost( post ) }</li>
				) ) }
				{ unnamed > 0 && (
					<li>
						{ sprintf(
							/* translators: %d: how many more posts. */
							__( 'and %d more', 'pattern-builder' ),
							unnamed
						) }
					</li>
				) }
			</ul>
			<Flex justify="flex-end">
				<FlexItem>
					<Button
						variant="tertiary"
						disabled={ isBusy }
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'pattern-builder' ) }
					</Button>
				</FlexItem>
				<FlexItem>
					<Button
						variant="primary"
						isDestructive
						isBusy={ isBusy }
						disabled={ isBusy }
						onClick={ onConfirm }
					>
						{ __( 'Delete', 'pattern-builder' ) }
					</Button>
				</FlexItem>
			</Flex>
		</Modal>
	);
}
