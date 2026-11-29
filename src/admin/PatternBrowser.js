import { __, _x } from '@wordpress/i18n';
import {
	useState,
	useEffect,
	useMemo,
	useCallback,
	createInterpolateElement,
} from '@wordpress/element';
import {
	Button,
	Notice,
	SearchControl,
	SnackbarList,
	Spinner,
} from '@wordpress/components';
import { addTemplate } from '@wordpress/icons';
import { BlockEditorProvider } from '@wordpress/block-editor';
import { useSelect, useDispatch } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as noticesStore } from '@wordpress/notices';
import { addQueryArgs, getQueryArg } from '@wordpress/url';

import { fetchAllPatterns, fetchPluginPatterns } from '../utils/resolvers';
import { tileUrls } from '../utils/tileKey';
import { PatternCard } from '../components/PatternCard';
import { PatternDetailsPanel } from '../components/PatternDetailsPanel';
import { PluginPatternDetailsPanel } from '../components/PluginPatternDetailsPanel';
import { CreateThemePatternModal } from '../components/CreateThemePatternModal';
import { DESIGN, SYNCED_DESIGN } from '../components/patternKinds';
import { PatternBuilderLogo } from '../assets/icons';
import { TelemetryPrompt } from '../components/TelemetryPrompt';
import { ThemeWriteNotice } from '../components/ThemeWriteNotice';
import { unloadedCategoriesNotice } from '../utils/themeCategories';
import { shouldAskForTelemetry, track } from '../utils/telemetry';
import {
	CloudBrowser,
	CLOUD_LIBRARY,
	CLOUD_DIRECTORY,
} from '../cloud/CloudBrowser';
import { AgentsTab } from './AgentsTab';
import {
	browseTabs,
	initialTab,
	THEME,
	USER,
	PLUGIN,
	UPLOADED,
	COMMUNITY,
	AGENTS,
} from './tabs';

const ALL = 'all';
const UNCATEGORIZED = 'uncategorized';
const NOT_IN_INSERTER = 'pattern-builder-not-in-inserter';

const CLOUD_COLLECTIONS = [ UPLOADED, COMMUNITY ];

/**
 * The tabs: which library the grid is showing, or the tab that connects an agent.
 *
 * @param {Object}   props          Component props.
 * @param {Array}    props.tabs     The tabs, from `browseTabs()`.
 * @param {string}   props.active   Active tab key.
 * @param {Function} props.onSelect Called with a tab key.
 */
function CollectionTabs( { tabs, active, onSelect } ) {
	return (
		<div
			className="pattern-builder-browser__tabs"
			role="tablist"
			aria-label={ __( 'Pattern Builder sections', 'pattern-builder' ) }
		>
			{ tabs.map( ( item ) => (
				<button
					key={ item.key }
					type="button"
					role="tab"
					aria-selected={ item.key === active }
					className={
						'pattern-builder-browser__tab' +
						( item.key === active ? ' is-active' : '' )
					}
					onClick={ () => onSelect( item.key ) }
				>
					{ item.label }
				</button>
			) ) }
		</div>
	);
}

/**
 * The category rail: filters within the active tab — pattern categories for the local tabs,
 * the account's cloud collections for My collections.
 *
 * @param {Object}   props            Component props.
 * @param {Array}    props.categories The category descriptors.
 * @param {string}   props.active     The active category slug.
 * @param {Function} props.onSelect   Called with a category slug.
 */
function CategoryRail( { categories, active, onSelect } ) {
	return (
		<ul
			className="pattern-builder-browser__categories"
			aria-label={ __( 'Pattern categories', 'pattern-builder' ) }
		>
			{ categories.map( ( category ) => (
				<li key={ category.slug }>
					<button
						type="button"
						className={
							'pattern-builder-browser__category' +
							( category.slug === active ? ' is-active' : '' )
						}
						onClick={ () => onSelect( category.slug ) }
					>
						<span className="pattern-builder-browser__category-label">
							{ category.label }
						</span>
						<span className="pattern-builder-browser__category-count">
							{ category.count }
						</span>
					</button>
				</li>
			) ) }
		</ul>
	);
}

/**
 * The browse screen: a header with the tabs `browseTabs()` gives this WordPress, a category
 * rail scoped to the active tab (none on Directory, whose landing is its collections, or on
 * the agent tab), a grid, and a details sidebar that is always present — read-only on Plugin,
 * whose patterns belong to a plugin.
 *
 * @param {Object}   props                       Component props.
 * @param {Function} props.onEdit                Called with the pattern to open its editor.
 * @param {Object}   props.editorSettings        Block editor settings, for the details panels.
 * @param {string}   props.tileBase              Where the site draws the grid's tiles.
 * @param {string}   props.designVersion         What every tile's render depends on.
 * @param {Object}   props.agents                What connecting an agent to this site needs.
 * @param {string}   props.siteEditorPatternsUrl The Site Editor's Patterns list, where Pattern
 *                                               Builder is in it; empty anywhere else.
 * @param {boolean}  props.connected             Whether this user is connected to the cloud.
 */
export function PatternBrowser( {
	onEdit,
	editorSettings,
	tileBase,
	designVersion,
	agents,
	siteEditorPatternsUrl = '',
	connected = false,
} ) {
	const tabs = useMemo(
		() => browseTabs( !! siteEditorPatternsUrl ),
		[ siteEditorPatternsUrl ]
	);
	const [ patterns, setPatterns ] = useState( null );
	// Null until the Plugin tab is first opened: a pattern plugin can register hundreds, and
	// the other tabs never want them.
	const [ pluginPatterns, setPluginPatterns ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const [ collection, setCollection ] = useState( () =>
		initialTab( {
			tabs,
			requested: getQueryArg( window.location.href, 'tab' ),
			connected,
		} )
	);
	const [ category, setCategory ] = useState( ALL );
	const [ cloudCollections, setCloudCollections ] = useState( [] );
	const [ selectedId, setSelectedId ] = useState( null );
	const [ isCreateOpen, setIsCreateOpen ] = useState( false );
	const [ askTelemetry, setAskTelemetry ] = useState(
		shouldAskForTelemetry()
	);

	useEffect( () => {
		track( 'browser_opened' );
	}, [] );

	const isCloud = CLOUD_COLLECTIONS.includes( collection );
	const isPlugin = collection === PLUGIN;
	const isAgents = collection === AGENTS;

	const refresh = useCallback( () => {
		fetchAllPatterns()
			.then( setPatterns )
			.catch( () => setPatterns( [] ) );
	}, [] );

	useEffect( refresh, [ refresh ] );

	useEffect( () => {
		if ( ! isPlugin || null !== pluginPatterns ) {
			return;
		}

		fetchPluginPatterns()
			.then( setPluginPatterns )
			.catch( () => setPluginPatterns( [] ) );
	}, [ isPlugin, pluginPatterns ] );
	const registeredCategories = useSelect(
		( select ) => select( coreStore ).getBlockPatternCategories(),
		[]
	);
	const userCategories = useSelect(
		( select ) => select( coreStore ).getUserPatternCategories(),
		[]
	);
	// Over both lists at once: a pattern in either can place one from the other, and its tile
	// has to be redrawn when what it places changes.
	const tiles = useMemo(
		() =>
			tileUrls(
				[ ...( patterns || [] ), ...( pluginPatterns || [] ) ],
				tileBase,
				designVersion
			),
		[ patterns, pluginPatterns, tileBase, designVersion ]
	);

	const snackbarNotices = useSelect(
		( select ) =>
			select( noticesStore )
				.getNotices()
				.filter( ( notice ) => notice.type === 'snackbar' ),
		[]
	);
	const { removeNotice } = useDispatch( noticesStore );

	const selectCollection = ( key ) => {
		// The address names the tab, so Back from an editor, a reload and the return from a
		// new pattern all come to the tab the person was on.
		window.history.replaceState(
			window.history.state,
			'',
			addQueryArgs( window.location.href, { tab: key } )
		);
		setCollection( key );
		setCategory( ALL );
		setSearch( '' );
		setSelectedId( null );
		setCloudCollections( [] );
	};
	const collectionPatterns = useMemo( () => {
		if ( isPlugin ) {
			return pluginPatterns || [];
		}

		return ( patterns || [] ).filter( ( pattern ) =>
			collection === USER
				? pattern.source === 'user'
				: pattern.source === 'theme'
		);
	}, [ patterns, pluginPatterns, collection, isPlugin ] );

	const categories = useMemo( () => {
		if ( isCloud ) {
			return [
				{
					slug: ALL,
					label: __( 'All patterns', 'pattern-builder' ),
					count: '',
				},
				...cloudCollections,
			];
		}

		// A user pattern's category is a term, which carries its own name.
		const labelFor = ( slug ) =>
			[
				...( registeredCategories || [] ),
				...( userCategories || [] ),
			].find( ( c ) => c.name === slug )?.label || slug;

		const counts = {};
		let uncategorized = 0;
		const notInInserter = collectionPatterns.filter(
			( pattern ) => pattern.inserter === false
		).length;

		collectionPatterns.forEach( ( pattern ) => {
			const slugs = pattern.categories || [];
			if ( slugs.length === 0 ) {
				uncategorized++;
			}
			slugs.forEach( ( slug ) => {
				counts[ slug ] = ( counts[ slug ] || 0 ) + 1;
			} );
		} );

		const rail = [
			{
				slug: ALL,
				label: __( 'All patterns', 'pattern-builder' ),
				count: collectionPatterns.length,
			},
			...Object.keys( counts )
				.sort( ( a, b ) =>
					labelFor( a ).localeCompare( labelFor( b ) )
				)
				.map( ( slug ) => ( {
					slug,
					label: labelFor( slug ),
					count: counts[ slug ],
				} ) ),
		];

		if ( uncategorized > 0 ) {
			rail.push( {
				slug: UNCATEGORIZED,
				label: __( 'Uncategorized', 'pattern-builder' ),
				count: uncategorized,
			} );
		}

		if ( notInInserter > 0 ) {
			rail.push( {
				slug: NOT_IN_INSERTER,
				label: __( 'Not shown in the inserter', 'pattern-builder' ),
				count: notInInserter,
			} );
		}

		return rail;
	}, [
		isCloud,
		cloudCollections,
		collectionPatterns,
		registeredCategories,
		userCategories,
	] );

	const filteredPatterns = useMemo( () => {
		const term = search.trim().toLowerCase();

		return collectionPatterns.filter( ( pattern ) => {
			const slugs = pattern.categories || [];

			if ( category === NOT_IN_INSERTER && pattern.inserter !== false ) {
				return false;
			}

			if ( category === UNCATEGORIZED && slugs.length > 0 ) {
				return false;
			}

			if (
				! [ ALL, UNCATEGORIZED, NOT_IN_INSERTER ].includes(
					category
				) &&
				! slugs.includes( category )
			) {
				return false;
			}

			if ( ! term ) {
				return true;
			}

			return [
				pattern.title,
				pattern.name,
				pattern.description,
				...( pattern.keywords || [] ),
				...slugs,
			]
				.join( ' ' )
				.toLowerCase()
				.includes( term );
		} );
	}, [ collectionPatterns, search, category ] );

	const selectedPattern = useMemo(
		() =>
			collectionPatterns.find(
				( pattern ) => pattern.id === selectedId
			) || null,
		[ collectionPatterns, selectedId ]
	);

	const isLoadingPlugins = isPlugin && null === pluginPatterns;
	const emptyMessage =
		isPlugin && collectionPatterns.length === 0
			? __(
					'No plugin on this site registers any patterns.',
					'pattern-builder'
			  )
			: __( 'No patterns found.', 'pattern-builder' );

	if ( null === patterns ) {
		return (
			<div className="pattern-builder-browser__loading">
				<Spinner />
			</div>
		);
	}

	return (
		<BlockEditorProvider settings={ editorSettings }>
			<div className="pattern-builder-browser">
				<header className="pattern-builder-browser__header">
					<div className="pattern-builder-browser__brand">
						<PatternBuilderLogo size={ 28 } />
						<span className="pattern-builder-browser__brand-name">
							{ _x(
								'Pattern Builder',
								'UI String',
								'pattern-builder'
							) }
						</span>
					</div>

					<CollectionTabs
						tabs={ tabs }
						active={ collection }
						onSelect={ selectCollection }
					/>

					<div className="pattern-builder-browser__header-actions">
						{ ! isAgents && (
							<SearchControl
								__nextHasNoMarginBottom
								className="pattern-builder-browser__search"
								value={ search }
								onChange={ setSearch }
								label={ __(
									'Search patterns',
									'pattern-builder'
								) }
							/>
						) }
						<Button
							variant="primary"
							icon={ addTemplate }
							onClick={ () => setIsCreateOpen( true ) }
						>
							{ __( 'Add Theme Pattern', 'pattern-builder' ) }
						</Button>
					</div>
				</header>

				<ThemeWriteNotice className="pattern-builder-browser__notice" />
				{ unloadedCategoriesNotice() && (
					<Notice
						className="pattern-builder-browser__notice"
						status="warning"
						isDismissible={ false }
					>
						{ unloadedCategoriesNotice() }
					</Notice>
				) }

				<div className="pattern-builder-browser__body">
					{ collection !== COMMUNITY && ! isAgents && (
						<aside className="pattern-builder-browser__sidebar">
							<CategoryRail
								categories={ categories }
								active={ category }
								onSelect={ ( slug ) => {
									setCategory( slug );
									setSelectedId( null );
								} }
							/>
						</aside>
					) }

					{ isCloud && (
						<CloudBrowser
							view={
								collection === UPLOADED
									? CLOUD_LIBRARY
									: CLOUD_DIRECTORY
							}
							search={ search }
							collection={ category === ALL ? '' : category }
							onCollections={ setCloudCollections }
							onDownloaded={ refresh }
							onEditLocal={ onEdit }
						/>
					) }

					{ isAgents && (
						<main className="pattern-builder-browser__main">
							<AgentsTab agents={ agents } />
						</main>
					) }

					{ ! isCloud && ! isAgents && (
						<>
							<main className="pattern-builder-browser__main">
								{ isLoadingPlugins && <Spinner /> }

								{ siteEditorPatternsUrl && (
									<p className="pattern-builder-browser__pointer">
										{ createInterpolateElement(
											isPlugin
												? __(
														'Every pattern a plugin registers is here, including those not shown in the inserter. <a>Manage all patterns</a> in the Site Editor.',
														'pattern-builder'
												  )
												: __(
														'Every theme pattern is here, including those not shown in the inserter. <a>Manage all patterns</a> in the Site Editor.',
														'pattern-builder'
												  ),
											{
												a: (
													// eslint-disable-next-line jsx-a11y/anchor-has-content
													<a
														href={
															siteEditorPatternsUrl
														}
													/>
												),
											}
										) }
									</p>
								) }

								{ ! isLoadingPlugins &&
									filteredPatterns.length === 0 && (
										<p>{ emptyMessage }</p>
									) }

								<div className="pattern-builder-browser__grid">
									{ filteredPatterns.map( ( pattern ) => (
										<PatternCard
											key={ pattern.id || pattern.name }
											pattern={ pattern }
											tileUrl={ tiles.get( pattern.id ) }
											isSelected={
												pattern.id === selectedId
											}
											onSelect={ ( selected ) =>
												setSelectedId(
													selected.id === selectedId
														? null
														: selected.id
												)
											}
										/>
									) ) }
								</div>
							</main>

							<aside className="pattern-builder-browser__details">
								{ isPlugin ? (
									<PluginPatternDetailsPanel
										key={ selectedPattern?.id || 'none' }
										pattern={ selectedPattern }
										onEdit={ onEdit }
										onCopied={ refresh }
									/>
								) : (
									<PatternDetailsPanel
										key={ selectedPattern?.id || 'none' }
										pattern={ selectedPattern }
										onEdit={ onEdit }
										onSaved={ refresh }
									/>
								) }
							</aside>
						</>
					) }
				</div>

				{ isCreateOpen && (
					<CreateThemePatternModal
						onClose={ () => setIsCreateOpen( false ) }
						onCreated={ ( created ) => {
							track( 'pattern_created', {
								kind: created.synced ? SYNCED_DESIGN : DESIGN,
								source: 'theme',
							} );
							// The dialog stays, busy, until the editor has replaced the page.
							onEdit( { id: created.id, source: 'theme' } );
						} }
					/>
				) }

				{ askTelemetry && (
					<TelemetryPrompt
						onAnswer={ () => setAskTelemetry( false ) }
						onDismiss={ () => setAskTelemetry( false ) }
					/>
				) }

				<SnackbarList
					className="pattern-builder-browser__snackbars"
					notices={ snackbarNotices }
					onRemove={ removeNotice }
				/>
			</div>
		</BlockEditorProvider>
	);
}
