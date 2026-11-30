import { Notice } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { store as editorStore } from '@wordpress/editor';
import { store as noticesStore } from '@wordpress/notices';

import {
	templateSavesNote,
	themeWriteNote,
	themeWriteProblem,
} from '../utils/themeWrite';

/**
 * Says that the theme's files cannot be changed on this site, and why, before anyone does
 * work that would have to be written to one.
 *
 * @param {Object} props           Component props.
 * @param {string} props.className Optional class for the notice.
 */
export const ThemeWriteNotice = ( { className } ) => {
	const reason = themeWriteProblem() || themeWriteNote();

	if ( ! reason ) {
		return null;
	}

	const problem = [ reason, templateSavesNote() ]
		.filter( Boolean )
		.join( ' ' );

	return (
		<Notice
			className={ className }
			status="warning"
			isDismissible={ false }
		>
			{ problem }
		</Notice>
	);
};

const LOCK = 'pattern-builder/theme-not-writable';

/**
 * Takes the Save button away from a theme pattern for as long as its file cannot be
 * written, and says why across the top of the editor. The server refuses the write either
 * way; this keeps the refusal from costing whatever was typed first.
 *
 * @param {boolean} isThemePattern Whether the pattern being edited is stored in a file.
 */
export const useThemeWriteSaveLock = ( isThemePattern ) => {
	const { lockPostSaving, unlockPostSaving } = useDispatch( editorStore );
	const { createWarningNotice, removeNotice } = useDispatch( noticesStore );
	const problem = isThemePattern ? themeWriteProblem() : '';

	useEffect( () => {
		if ( ! problem ) {
			return undefined;
		}

		lockPostSaving( LOCK );
		createWarningNotice( problem, { id: LOCK, isDismissible: false } );

		return () => {
			unlockPostSaving( LOCK );
			removeNotice( LOCK );
		};
	}, [
		problem,
		lockPostSaving,
		unlockPostSaving,
		createWarningNotice,
		removeNotice,
	] );
};
