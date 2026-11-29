import { __ } from '@wordpress/i18n';
import { FormTokenField } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useMemo, useRef, useState } from '@wordpress/element';
import { store as noticesStore } from '@wordpress/notices';

import {
	addOffer,
	addThemeCategory,
	categoryLabel,
	categorySuggestions,
	findCategory,
	resolveTokens,
} from '../utils/themeCategories';

/**
 * A theme pattern's categories: the registered ones to choose from, and an entry that adds
 * what was typed to the theme when it names none of them.
 *
 * @param {Object}   props          Component props.
 * @param {string[]} props.value    The category slugs the pattern carries.
 * @param {Function} props.onChange Called with the new slugs.
 */
export const PatternCategoriesControl = ( { value, onChange } ) => {
	const fetched = useSelect(
		( select ) => select( coreStore ).getBlockPatternCategories(),
		[]
	);
	const { invalidateResolution } = useDispatch( coreStore );
	const { createErrorNotice, createWarningNotice } =
		useDispatch( noticesStore );

	// What the last add answered with, so its label shows before the list is fetched again.
	const [ answered, setAnswered ] = useState( [] );
	const [ input, setInput ] = useState( '' );
	const offers = useRef( {} );

	const registered = useMemo( () => {
		const known = fetched || [];

		return [
			...known,
			...answered.filter(
				( category ) =>
					! known.some( ( other ) => other.name === category.name )
			),
		];
	}, [ fetched, answered ] );

	const offer = addOffer( input, registered );

	if ( offer ) {
		offers.current[ offer ] = input.trim();
	}

	const add = async ( label, categories ) => {
		try {
			const result = await addThemeCategory( label );

			setAnswered( result.categories || [] );
			invalidateResolution( 'getBlockPatternCategories', [] );

			if ( result.notice ) {
				createWarningNotice( result.notice );
			}

			onChange( [
				...categories.filter(
					( slug ) => slug !== result.category.name
				),
				result.category.name,
			] );
		} catch ( error ) {
			createErrorNotice(
				error?.message ||
					__(
						'The category could not be added to the theme.',
						'pattern-builder'
					)
			);
		}
	};

	return (
		<FormTokenField
			__experimentalShowHowTo={ false }
			__experimentalAutoSelectFirstMatch
			__next40pxDefaultSize
			label={ __( 'Categories', 'pattern-builder' ) }
			value={ value }
			suggestions={ [
				...categorySuggestions( registered, value ),
				...( offer ? [ offer ] : [] ),
			] }
			displayTransform={ ( token ) => categoryLabel( token, registered ) }
			onInputChange={ setInput }
			__experimentalValidateInput={ ( token ) =>
				Boolean( findCategory( token, registered ) ) ||
				Object.prototype.hasOwnProperty.call( offers.current, token )
			}
			onChange={ ( tokens ) => {
				const resolved = resolveTokens(
					tokens,
					value,
					registered,
					offers.current
				);

				onChange( resolved.categories );

				if ( resolved.add ) {
					add( resolved.add, resolved.categories );
				}
			} }
		/>
	);
};
