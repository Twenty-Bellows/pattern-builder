import { __, _x } from '@wordpress/i18n';
import { useState, useEffect, useMemo, useCallback } from '@wordpress/element';
import {
	Button,
	Modal,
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
import { getQueryArg } from '@wordpress/url';

import { fetchAllPatterns, fetchPluginPatterns } from '../utils/resolvers';
import { tileUrls } from '../utils/tileKey';
import { PatternCard } from '../components/PatternCard';
import { PatternDetailsPanel } from '../components/PatternDetailsPanel';
import { PluginPatternDetailsPanel } from '../components/PluginPatternDetailsPanel';
import { PatternCreatePanel } from '../components/PatternCreatePanel';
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

const ALL = 'all';
const UNCATEGORIZED = 'uncategorized';

/**
 * The five collections a pattern can come from.
 */
const THEME = 'theme';
const USER = 'user';
const PLUGIN = 'plugin';
const UPLOADED = 'uploaded';
const COMMUNITY = 'community';

const COLLECTIONS = [
	{ key: THEME, label: __( 'Theme', 'pattern-builder' ) },
	{ key: USER, label: __( 'User', 'pattern-builder' ) },
	{ key: PLUGIN, label: __( 'Plugin', 'pattern-builder' ) },
	{ key: UPLOADED, label: __( 'Uploaded', 'pattern-builder' ) },
	{ key: COMMUNITY, label: __( 'Directory', 'pattern-builder' ) },
];

const CLOUD_COLLECTIONS = [ UPLOADED, COMMUNITY ];

/**
 * The tab after the collections, which is about connecting an agent rather than a library.
 */
const AGENTS = 'agents';

const TABS = [
	...COLLECTIONS,
	{ key: AGENTS, label: __( 'Agents', 'pattern-builder' ) },
];

/**
 * The tab to open on: the one the URL's `tab` names, so a page that reloads itself (the
 * Agents tab, after installing the adapter) comes back to it, or Theme.
 *
 * @return {string} A tab key.
 */
function initialTab() {
	const requested = getQueryArg( window.location.href, 'tab' );

	return TABS.some( ( item ) => item.key === requested ) ? requested : THEME;
}

/**
 * The tabs: which library the grid is showing, or the Agents tab.
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.active   Active tab key.
 * @param {Function} props.onSelect Called with a tab key.
 */
function CollectionTabs( { active, onSelect } ) {
	return (
		<div
			className="pattern-builder-browser__tabs"
			role="tablist"
			aria-label={ __( 'Pattern Builder sections', 'pattern-builder' ) }
		>
			{ TABS.map( ( item ) => (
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
 * the account's cloud collections for Uploaded.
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
 * The browse screen: a header with the five collection tabs and the Agents tab, a category
 * rail scoped to the active tab (none on Directory, whose landing is its collections, or on
 * Agents), a grid, and a details sidebar that is always present — read-only on Plugin, whose
 * patterns belong to a plugin.
 *
 * @param {Object}   props                Component props.
 * @param {Function} props.onEdit         Called with the pattern to open its editor.
 * @param {Object}   props.editorSettings Block editor settings, for the details panels.
 * @param {string}   props.tileBase       Where the site draws the grid's tiles.
 * @param {string}   props.designVersion  What every tile's render depends on.
 * @param {Object}   props.agents         What connecting an agent to this site needs.
 */
export function PatternBrowser( {
	onEdit,
	editorSettings,
	tileBase,
	designVersion,
	agents,
} ) {
	const [ patterns, setPatterns ] = useState( null );
	// Null until the Plugin tab is first opened: a pattern plugin can register hundreds, and
	// the other tabs never want them.
	const [ pluginPatterns, setPluginPatterns ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const [ collection, setCollection ] = useState( initialTab );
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

			if ( category === UNCATEGORIZED && slugs.length > 0 ) {
				return false;
			}

			if (
				category !== ALL &&
				category !== UNCATEGORIZED &&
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
							{ __( 'Create Pattern', 'pattern-builder' ) }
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
					<Modal
						title={ __( 'Create Pattern', 'pattern-builder' ) }
						onRequestClose={ () => setIsCreateOpen( false ) }
						className="pattern-builder-browser__create-modal"
					>
						<PatternCreatePanel
							onCreated={ ( created ) => {
								track( 'pattern_created', {
									kind: created?.kind || '',
									source: created?.source || '',
								} );
								setIsCreateOpen( false );
								refresh();
							} }
						/>
					</Modal>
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
