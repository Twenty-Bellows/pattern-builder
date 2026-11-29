/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useCallback, useState } from '@wordpress/element';
import { MenuItem } from '@wordpress/components';
import { symbol } from '@wordpress/icons';
import { resolveSelect, useDispatch, useSelect } from '@wordpress/data';
import {
	createBlock,
	getBlockType,
	hasBlockSupport,
	serialize,
} from '@wordpress/blocks';
import {
	BlockSettingsMenuControls,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { store as noticesStore } from '@wordpress/notices';

/**
 * Internal dependencies
 */
import { CreateThemePatternModal } from './CreateThemePatternModal';
import {
	canCreateThemePatternFrom,
	createdMessage,
	placeThemePattern,
	removedMessage,
} from '../utils/createThemePattern';

const NOTICE = 'pattern-builder-create-theme-pattern';

/**
 * Whether a block type may be made into a pattern, as WordPress decides it for its own
 * "Create pattern": a block that only lives inside another does not unless it says so.
 *
 * @param {string} name A block name.
 * @return {boolean} Whether the block supports it.
 */
function supportsReusable( name ) {
	const blockType = getBlockType( name );

	return hasBlockSupport(
		name,
		'reusable',
		! ( blockType && 'parent' in blockType )
	);
}

/**
 * "Create theme pattern" for the selected blocks: the menu item, and the dialog it opens.
 *
 * @param {Object}   props           Component props.
 * @param {string[]} props.clientIds The selected blocks.
 * @param {Function} props.onClose   Closes the Options menu.
 */
function CreateThemePatternMenuItem( { clientIds, onClose } ) {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const blockEditor = useDispatch( blockEditorStore );
	const { getBlocksByClientId, getBlockAttributes } =
		useSelect( blockEditorStore );
	const { invalidateResolutionForStoreSelector } = useDispatch( coreStore );
	const { createSuccessNotice, createWarningNotice } =
		useDispatch( noticesStore );

	const canCreate = useSelect(
		( select ) => {
			const {
				canInsertBlockType,
				canRemoveBlocks,
				getBlockParentsByBlockName,
				getBlockRootClientId,
				getBlocksByClientId: getBlocks,
			} = select( blockEditorStore );
			const first = clientIds[ 0 ];

			if ( ! first ) {
				return false;
			}

			return canCreateThemePatternFrom( getBlocks( clientIds ) ?? [], {
				editTheme: !! window.patternBuilderSettings?.canEditTheme,
				// Asked of the block WordPress asks its own "Create pattern" about.
				insertPattern: canInsertBlockType(
					'core/block',
					getBlockRootClientId( first )
				),
				remove: canRemoveBlocks( clientIds ),
				isInsidePattern:
					getBlockParentsByBlockName( first, [
						'core/pattern',
						'core/block',
					] ).length > 0,
				supportsReusable,
			} );
		},
		[ clientIds ]
	);

	const getContent = useCallback(
		() => serialize( getBlocksByClientId( clientIds ) ),
		[ getBlocksByClientId, clientIds ]
	);

	if ( ! canCreate ) {
		return null;
	}

	const place = async ( pattern ) => {
		// The inserter, and the instance about to be placed, read the pattern from this list.
		invalidateResolutionForStoreSelector( 'getBlockPatterns' );
		invalidateResolutionForStoreSelector( 'getEntityRecords' );
		await resolveSelect( coreStore )
			.getBlockPatterns()
			.catch( () => {} );

		placeThemePattern( {
			pattern,
			clientIds,
			createBlock,
			blockEditor: { ...blockEditor, getBlockAttributes },
			marksUnsynced: !! window.patternBuilderSettings?.marksUnsynced,
		} );

		createSuccessNotice( createdMessage( pattern ), {
			type: 'snackbar',
			id: NOTICE,
		} );

		const removed = removedMessage( pattern );
		if ( removed ) {
			createWarningNotice( removed, { id: NOTICE + '-removed' } );
		}

		setIsModalOpen( false );
		onClose();
	};

	return (
		<>
			<MenuItem
				icon={ symbol }
				onClick={ () => setIsModalOpen( true ) }
				aria-expanded={ isModalOpen }
				aria-haspopup="dialog"
			>
				{ __( 'Create theme pattern', 'pattern-builder' ) }
			</MenuItem>
			{ isModalOpen && (
				<CreateThemePatternModal
					content={ getContent }
					onCreated={ place }
					onClose={ () => setIsModalOpen( false ) }
				/>
			) }
		</>
	);
}

/**
 * Puts "Create theme pattern" in the Options menu of every block editor, in the slot
 * WordPress fills with its own "Create pattern".
 */
export function CreateThemePatternMenu() {
	return (
		<BlockSettingsMenuControls>
			{ ( { selectedClientIds, onClose } ) => (
				<CreateThemePatternMenuItem
					clientIds={ selectedClientIds }
					onClose={ onClose }
				/>
			) }
		</BlockSettingsMenuControls>
	);
}
