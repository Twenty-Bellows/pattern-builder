import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Dropdown,
	MenuGroup,
	MenuItem,
	SelectControl,
} from '@wordpress/components';

import {
	OVERRIDES_SOURCE,
	isOverride,
	isSameBinding,
} from '../../utils/bindings';

/**
 * The published field a binding points at, if any.
 *
 * @param {?Object} binding The attribute's binding.
 * @param {?Object} source  The source it names.
 * @return {?Object} The matching field.
 */
function matchField( binding, source ) {
	return ( source?.fields || [] ).find( ( field ) =>
		isSameBinding( { source: source.name, args: field.args }, binding )
	);
}

/**
 * What the row says the attribute is connected to.
 *
 * A binding the panel cannot match to a field — written by hand, or pointing at
 * a source the current post type does not reach — is named rather than hidden,
 * so it can be seen and changed.
 *
 * @param {?Object} binding        The attribute's binding.
 * @param {Array}   sources        The registered sources.
 * @param {string}  overridesLabel What WordPress calls the pattern overrides source.
 * @return {{text: string, tone: string}} The label, and `muted` or `connected`.
 */
export function describeBinding( binding, sources, overridesLabel ) {
	if ( ! binding ) {
		return {
			text: __( 'Not connected', 'pattern-builder' ),
			tone: 'muted',
		};
	}

	if ( isOverride( binding ) ) {
		return { text: overridesLabel, tone: 'connected' };
	}

	const source = sources.find(
		( candidate ) => candidate.name === binding.source
	);
	const field = matchField( binding, source );

	if ( field ) {
		return { text: field.label, tone: 'connected' };
	}

	const value = Object.values( binding.args || {} )[ 0 ];
	const label = source?.label || binding.source;

	return {
		text: value ? `${ label } · ${ value }` : label,
		tone: 'connected',
	};
}

/**
 * One bindable attribute of one block: what it is connected to, and a menu to change that.
 *
 * @param {Object}   props                Component props.
 * @param {string}   props.attribute      The attribute name.
 * @param {string}   props.type           The type its connections must match.
 * @param {?Object}  props.binding        The attribute's current binding.
 * @param {Array}    props.sources        The sources, with the fields of the chosen post type.
 * @param {boolean}  props.canOverride    Whether the block allows overrides.
 * @param {string}   props.overridesLabel What WordPress calls the pattern overrides source.
 * @param {string}   props.postType       The post type whose fields are listed, or ''.
 * @param {Array}    props.postTypes      The post types to choose from: `{ label, value }`.
 * @param {Function} props.onPostType     Called with the post type chosen.
 * @param {Function} props.onChange       Called with the new binding, or `undefined`.
 */
export const AttributeBindingRow = ( {
	attribute,
	type,
	binding,
	sources,
	canOverride,
	overridesLabel,
	postType,
	postTypes,
	onPostType,
	onChange,
} ) => {
	const { text, tone } = describeBinding( binding, sources, overridesLabel );
	const offered = sources
		.map( ( source ) => ( {
			...source,
			fields: source.fields.filter( ( field ) => field.type === type ),
		} ) )
		.filter( ( source ) => source.fields.length > 0 );

	return (
		<div className="pattern-builder-bindings__row">
			<Dropdown
				className="pattern-builder-bindings__dropdown"
				popoverProps={ { placement: 'left-start', offset: 36 } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						className="pattern-builder-bindings__toggle"
						onClick={ onToggle }
						aria-expanded={ isOpen }
						aria-haspopup="true"
						label={ sprintf(
							/* translators: 1: attribute name. 2: what it is connected to. */
							__( '%1$s: %2$s', 'pattern-builder' ),
							attribute,
							text
						) }
						showTooltip={ false }
					>
						<span className="pattern-builder-bindings__attribute">
							{ attribute }
						</span>
						<span
							className={ `pattern-builder-bindings__value is-${ tone }` }
						>
							{ text }
						</span>
					</Button>
				) }
				renderContent={ ( { onClose } ) => {
					const pick = ( value ) => {
						onChange( value );
						onClose();
					};

					return (
						<div className="pattern-builder-bindings__menu">
							<MenuGroup>
								<MenuItem
									role="menuitemradio"
									isSelected={ ! binding }
									onClick={ () => pick( undefined ) }
								>
									{ __( 'Not connected', 'pattern-builder' ) }
								</MenuItem>
								{ canOverride && (
									<MenuItem
										role="menuitemradio"
										isSelected={ isOverride( binding ) }
										onClick={ () =>
											pick( { source: OVERRIDES_SOURCE } )
										}
									>
										{ overridesLabel }
									</MenuItem>
								) }
							</MenuGroup>

							<MenuGroup>
								<SelectControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									className="pattern-builder-bindings__post-type"
									label={ __(
										'Post type',
										'pattern-builder'
									) }
									value={ postType }
									options={ [
										{
											label: __(
												'— Select —',
												'pattern-builder'
											),
											value: '',
										},
										...postTypes,
									] }
									onChange={ onPostType }
								/>
								{ !! postType && offered.length === 0 && (
									<p className="pattern-builder-bindings__empty">
										{ __(
											'This post type has no fields this attribute can connect to.',
											'pattern-builder'
										) }
									</p>
								) }
							</MenuGroup>

							{ offered.map( ( source ) => (
								<MenuGroup
									key={ source.name }
									label={ source.label }
								>
									{ source.fields.map( ( field ) => {
										const value = {
											source: source.name,
											args: field.args,
										};

										return (
											<MenuItem
												key={ JSON.stringify(
													field.args
												) }
												role="menuitemradio"
												isSelected={ isSameBinding(
													binding,
													value
												) }
												onClick={ () => pick( value ) }
											>
												{ field.label }
											</MenuItem>
										);
									} ) }
								</MenuGroup>
							) ) }
						</div>
					);
				} }
			/>
		</div>
	);
};

export default AttributeBindingRow;
