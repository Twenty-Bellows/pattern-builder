<?php

namespace TwentyBellows\PatternBuilder;

/**
 * Abilities: what an agent can ask this site about its patterns, and what it can ask this
 * site to store.
 */
class Pattern_Builder_Abilities {
	const CATEGORY = 'pattern-builder';

	/**
	 * The file a skill is entered through, and the only one of its files that
	 * carries front matter.
	 */
	const SKILL_ENTRY = 'SKILL.md';

	/**
	 * The guide each ability's rules live in. Every one of these descriptions ends with the
	 * same line naming them, because an agent that goes straight to a write reads no index:
	 * the description is the one text every client shows a model when it picks a tool.
	 */
	const GUIDES = array(
		'pattern-builder/create-pattern'            => array( 'authoring', 'block-markup' ),
		'pattern-builder/update-pattern'            => array( 'changing-patterns', 'block-markup' ),
		'pattern-builder/list-pattern-usage'        => array( 'changing-patterns' ),
		'pattern-builder/copy-plugin-pattern'       => array( 'composition' ),
		'pattern-builder/duplicate-pattern'         => array( 'changing-patterns' ),
		'pattern-builder/delete-pattern'            => array( 'changing-patterns' ),
		'pattern-builder/create-pattern-from-page'  => array( 'changing-patterns' ),
		'pattern-builder/add-design-tokens'         => array( 'design-system' ),
		'pattern-builder/set-global-styles'         => array( 'design-system' ),
		'pattern-builder/add-block-style-variation' => array( 'design-system' ),
		'pattern-builder/set-layout'                => array( 'design-system' ),
		'pattern-builder/find-media'                => array( 'assets' ),
		'pattern-builder/add-asset'                 => array( 'assets' ),
		'pattern-builder/add-placeholder-image'     => array( 'assets' ),
		'pattern-builder/add-font'                  => array( 'assets' ),
		'pattern-builder/render-pattern'            => array( 'verifying' ),
		'pattern-builder/create-template'           => array( 'templates', 'block-markup' ),
		'pattern-builder/update-template'           => array( 'templates', 'block-markup' ),
		'pattern-builder/delete-template'           => array( 'templates' ),
	);

	/**
	 * The abilities that reach past this site: add-asset can fetch a URL, and add-font
	 * downloads from the font collection's host.
	 */
	const OPEN_WORLD = array( 'pattern-builder/add-asset', 'pattern-builder/add-font' );

	/**
	 * Words that are true of every pattern, and so tell nobody which one this is.
	 */
	const EMPTY_WORDS = array( 'modern', 'clean', 'beautiful', 'responsive', 'stunning', 'sleek', 'elegant', 'engaging', 'seamless', 'versatile' );

	/**
	 * Fewer words than this rarely tell two patterns apart.
	 */
	const DESCRIPTION_MIN_WORDS = 12;

	/**
	 * More words than this are no longer one sentence someone choosing from a list can take in.
	 */
	const DESCRIPTION_MAX_WORDS = 30;

	/**
	 * The font sizes a design system defines here, smallest first, and no others.
	 */
	const FONT_SIZE_LADDER = array( 'x-small', 'small', 'medium', 'large', 'x-large' );

	/**
	 * The role a familiar color slug most likely meant.
	 */
	const COLOR_ROLE_SUGGESTIONS = array(
		'background'      => 'base',
		'page'            => 'base',
		'white'           => 'base',
		'foreground'      => 'contrast',
		'text'            => 'contrast',
		'ink'             => 'contrast',
		'body'            => 'contrast',
		'black'           => 'contrast',
		'muted'           => 'text-muted',
		'meta'            => 'text-muted',
		'on-dark'         => 'text-inverse',
		'inverse'         => 'text-inverse',
		'surface-variant' => 'surface-muted',
		'card'            => 'surface',
		'panel'           => 'surface',
		'link'            => 'primary',
		'brand'           => 'primary',
		'action'          => 'primary',
		'button'          => 'primary',
		'accent-deep'     => 'accent-strong',
		'accent-dark'     => 'accent-strong',
		'accent-light'    => 'accent-muted',
		'border'          => 'hairline',
		'rule'            => 'hairline',
		'divider'         => 'hairline',
		'danger'          => 'error',
		'alert'           => 'warning',
		'scrim'           => 'overlay',
		'mark'            => 'highlight',
	);

	/**
	 * How long a skill's download links open for, in seconds.
	 */
	const SKILL_LINK_TTL = 3600;

	/**
	 * Hook the component into WordPress.
	 */
	public function __construct() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_skill_download' ), 10, 3 );
	}

	/**
	 * The two routes the scripts an agent runs reach without credentials. An agent connected
	 * over MCP keeps its password in its client's settings, out of its own reach, so what a
	 * command beside it fetches has to open without one.
	 *
	 * A skill's files download by signed link, and are fetched by a command rather than
	 * through the agent, so they never pass through its context. The editor script list is
	 * open to anyone: the validator asks for it on every run, so it always checks against
	 * the WordPress the site runs now, and it names only core's own block editor scripts,
	 * which says no more than the WordPress version the front end's `?ver=` usually shows.
	 */
	public function register_routes() {
		register_rest_route(
			Pattern_Builder_Preview::REST_NAMESPACE,
			'/editor-scripts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'execute_editor_scripts' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			Pattern_Builder_Preview::REST_NAMESPACE,
			'/skills/(?P<skill>[a-z0-9-]+)/(?P<file>[A-Za-z0-9._/-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'download_skill_file' ),
				'permission_callback' => array( $this, 'skill_link_holds' ),
				'args'                => array(
					'expires' => array(
						'type'        => 'integer',
						'required'    => true,
						'description' => __( 'When the link stops opening, as a Unix timestamp. Part of what the token signs.', 'pattern-builder' ),
					),
					'token'   => array(
						'type'        => 'string',
						'required'    => true,
						'description' => __( 'The signature that lets this link open without signing in, for this skill only, until it expires.', 'pattern-builder' ),
					),
				),
			)
		);
	}

	/**
	 * Whether a download carries a signature, unexpired, for the skill it asks for.
	 *
	 * @param \WP_REST_Request $request The download request.
	 * @return bool
	 */
	public function skill_link_holds( $request ) {
		$token   = (string) $request->get_param( 'token' );
		$expires = (int) $request->get_param( 'expires' );

		if ( '' === $token || $expires < time() ) {
			return false;
		}

		return hash_equals( self::sign_skill_link( (string) $request->get_param( 'skill' ), $expires ), $token );
	}

	/**
	 * The signature over one skill's links. Keyed with the site's own salts, as preview links
	 * are, so changing them revokes every link handed out.
	 *
	 * @param string $skill   Skill name.
	 * @param int    $expires Unix timestamp.
	 * @return string
	 */
	private static function sign_skill_link( $skill, $expires ) {
		return hash_hmac( 'sha256', $skill . "\n" . $expires, wp_salt( 'auth' ) . 'pattern-builder-skill' );
	}

	/**
	 * A signed link to one file of a skill.
	 *
	 * @param string $skill   Skill name.
	 * @param string $path    The file's path in the skill.
	 * @param int    $expires Unix timestamp.
	 * @return string
	 */
	private static function skill_file_url( $skill, $path, $expires ) {
		$route = Pattern_Builder_Preview::REST_NAMESPACE . '/skills/' . $skill . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );

		return add_query_arg(
			array(
				'expires' => $expires,
				'token'   => self::sign_skill_link( $skill, $expires ),
			),
			rest_url( $route )
		);
	}

	/**
	 * One file of a skill, exactly as it lands on disk.
	 *
	 * @param \WP_REST_Request $request The download request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function download_skill_file( $request ) {
		$served = $this->serve_skill(
			sanitize_key( (string) $request->get_param( 'skill' ) ),
			(string) $request->get_param( 'file' ),
			$this->guides()
		);

		if ( is_wp_error( $served ) ) {
			return $served;
		}

		$response = new \WP_REST_Response( self::bytes_on_disk( $served ), 200 );
		$response->header( 'Content-Type', 'text/plain; charset=utf-8' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Send a skill download as the file itself rather than as JSON, so a plain `curl -o`
	 * writes exactly what the checksum covers.
	 *
	 * @param bool              $served  Whether the request has already been served.
	 * @param \WP_HTTP_Response $result  The response.
	 * @param \WP_REST_Request  $request The request.
	 * @return bool
	 */
	public function serve_skill_download( $served, $result, $request ) {
		$route = '/' . Pattern_Builder_Preview::REST_NAMESPACE . '/skills/';

		if ( $served || ! $request instanceof \WP_REST_Request || 0 !== strpos( $request->get_route(), $route ) ) {
			return $served;
		}

		if ( ! $result instanceof \WP_HTTP_Response || 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return $served;
		}

		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A text file, sent as text/plain.

		return true;
	}

	/**
	 * What one file of a skill is on disk: its text, under the front matter the entry carries.
	 *
	 * @param array $served A file as serve_skill_file() hands it over.
	 * @return string
	 */
	private static function bytes_on_disk( $served ) {
		return ( isset( $served['frontmatter'] ) ? $served['frontmatter'] : '' ) . $served['content'];
	}

	/**
	 * Register the category these abilities group under.
	 */
	public function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Pattern Builder', 'pattern-builder' ),
				'description' => __( 'Read this site’s design system and blocks, and store patterns in its theme or database.', 'pattern-builder' ),
			)
		);
	}

	/**
	 * Register every ability.
	 */
	public function register_abilities() {
		$this->register_design_system();
		$this->register_block_types();
		$this->register_list_patterns();
		$this->register_get_pattern();
		$this->register_list_pattern_usage();
		$this->register_render_pattern();
		$this->register_authoring_guide();
		$this->register_validator();
		$this->register_editor_scripts();
		$this->register_create_pattern();
		$this->register_update_pattern();
		$this->register_copy_plugin_pattern();
		$this->register_duplicate_pattern();
		$this->register_delete_pattern();
		$this->register_get_page_blocks();
		$this->register_create_pattern_from_page();
		$this->register_add_design_tokens();
		$this->register_set_global_styles();
		$this->register_set_layout();
		$this->register_add_block_style_variation();
		$this->register_find_media();
		$this->register_add_asset();
		$this->register_add_placeholder_image();
		$this->register_list_fonts();
		$this->register_add_font();
	}

	/**
	 * Register one ability, its description ending with the guide to read before the first
	 * call when it has one.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Ability arguments.
	 */
	private function register( $name, $args ) {
		if ( isset( self::GUIDES[ $name ] ) ) {
			$args['description'] .= ' ' . self::guide_line( self::GUIDES[ $name ] );
		}

		// Public is what puts an ability on the MCP Adapter's default server; this plugin's
		// own server lists them all regardless.
		$args['meta']['mcp']['public']                = true;
		$args['meta']['annotations']['openWorldHint'] = in_array( $name, self::OPEN_WORLD, true );

		wp_register_ability( $name, $args );
	}

	/**
	 * The line naming an ability's guides, worded the same everywhere so an agent learns it
	 * once.
	 *
	 * @param string[] $guides Guide names, as get-authoring-guide takes them.
	 * @return string
	 */
	public static function guide_line( $guides ) {
		$asks = array();
		foreach ( (array) $guides as $guide ) {
			$asks[] = '{"guide":"' . $guide . '"}';
		}

		return sprintf(
			/* translators: %s: get-authoring-guide inputs, e.g. {"guide":"authoring"}. */
			_n( 'Guide: get-authoring-guide %s. Read it before the first call.', 'Guide: get-authoring-guide %s. Read them before the first call.', count( $asks ), 'pattern-builder' ),
			implode( ', then ', $asks )
		);
	}

	/**
	 * Anyone who may look at patterns in the editor may read these.
	 *
	 * @return bool
	 */
	public function can_read() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Writing a theme pattern writes a file into the theme, which is the same authority the
	 * REST controller asks for.
	 *
	 * @return bool
	 */
	public function can_write() {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * The annotations shared by every read: no state changes, same answer twice.
	 *
	 * @return array
	 */
	private function read_annotations() {
		return array(
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	}

	/**
	 * The design system as this site actually resolves it.
	 */
	private function register_design_system() {
		$this->register(
			'pattern-builder/get-design-system',
			array(
				'label'               => __( 'Get the design system', 'pattern-builder' ),
				'description'         => __( 'Returns this site’s resolved design system — the color palette and gradients, the spacing scale, typography, layout widths, the global styles already applied to the root, elements and blocks, and the block style variations registered here — as WordPress merges them from core, the parent theme, the child theme and the active style variation. Read this before writing markup: a pattern should reference these values rather than invent them, and should leave alone anything the site already styles.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'palette'      => array(
							'type'        => 'array',
							'description' => 'Color presets. Use the slug in a block\'s backgroundColor/textColor attribute, or var(--wp--preset--color--{slug}) in CSS.',
							'items'       => array( 'type' => 'object' ),
						),
						'gradients'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'spacing'      => array(
							'type'        => 'array',
							'description' => 'Spacing presets. Reference as var(--wp--preset--spacing--{slug}).',
							'items'       => array( 'type' => 'object' ),
						),
						'fontSizes'    => array(
							'type'        => 'array',
							'description' => 'Font size presets. Use the slug in a block\'s fontSize attribute.',
							'items'       => array( 'type' => 'object' ),
						),
						'fontFamilies' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'layout'       => array(
							'type'        => 'object',
							'description' => 'contentSize and wideSize — the widths a constrained layout caps its children at, and the only two a pattern places content with: Regular (a child with no align) and Wide (alignwide). A pattern never pads its own sides; the space at the window\'s edges is the root padding, under styles.spacing.padding. Plus useRootPaddingAwareAlignments, which decides whether a full-width band escapes the root padding. Change them with set-layout; a pattern whose bands do not match these has to restate the width on every band.',
						),
						'variations'   => array(
							'type'        => 'array',
							'description' => 'Whole-site style variations the theme offers, by title.',
							'items'       => array( 'type' => 'string' ),
						),
						'styles'       => array(
							'type'        => 'object',
							'description' => 'The global styles in effect: the root, per-element (heading, link, button) and per-block styling this site already applies. A pattern inherits all of it, so anything set here is something the pattern should not restate.',
						),
						'blockStyles'  => array(
							'type'        => 'object',
							'description' => 'Block style variations registered on this site, keyed by block name. Apply one with the given class. `portable` is true for one declared in a block\'s own block.json, which ships with WordPress; false for one this site registered, whose definition is this site\'s — an upload to patternbuilderwp.com carries it with the pattern, a copy made by hand arrives with the class and nothing styling it. A variation this theme defines as a styles/*.json partial also carries its `styles`, so you can tell whether an existing look already does what you want before adding another — including the `css` string where it has one, which is where a look\'s pseudo-elements, descendant rules and hover states live.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_design_system' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Resolve the merged theme.json settings.
	 *
	 * @return array
	 */
	public function execute_design_system() {
		$settings = \WP_Theme_JSON_Resolver::get_merged_data()->get_settings();

		$variations = array();
		foreach ( \WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
			if ( isset( $variation['title'] ) ) {
				$variations[] = (string) $variation['title'];
			}
		}

		$merged = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();

		return array(
			'palette'      => $this->preset( $settings, array( 'color', 'palette' ) ),
			'gradients'    => $this->preset( $settings, array( 'color', 'gradients' ) ),
			'spacing'      => $this->preset( $settings, array( 'spacing', 'spacingSizes' ) ),
			'fontSizes'    => $this->preset( $settings, array( 'typography', 'fontSizes' ) ),
			'fontFamilies' => $this->preset( $settings, array( 'typography', 'fontFamilies' ) ),
			'layout'       => array_merge(
				isset( $settings['layout'] ) && is_array( $settings['layout'] ) ? $settings['layout'] : array(),
				array( 'useRootPaddingAwareAlignments' => ! empty( $settings['useRootPaddingAwareAlignments'] ) )
			),
			'variations'   => $variations,
			'styles'       => isset( $merged['styles'] ) && is_array( $merged['styles'] ) ? $merged['styles'] : array(),
			'blockStyles'  => $this->block_styles(),
		);
	}

	/**
	 * The block style variations available here, and which of them travel.
	 *
	 * @return array Block name => list of variations.
	 */
	private function block_styles() {
		$found = array();

		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_name => $type ) {
			if ( empty( $type->styles ) || ! is_array( $type->styles ) ) {
				continue;
			}
			foreach ( $type->styles as $style ) {
				if ( empty( $style['name'] ) ) {
					continue;
				}
				$found[ $block_name ][ (string) $style['name'] ] = array(
					'label'  => isset( $style['label'] ) ? (string) $style['label'] : (string) $style['name'],
					'source' => 'block',
				);
			}
		}

		foreach ( \WP_Block_Styles_Registry::get_instance()->get_all_registered() as $block_name => $styles ) {
			foreach ( $styles as $name => $style ) {
				if ( isset( $found[ $block_name ][ (string) $name ] ) ) {
					continue;
				}
				$found[ $block_name ][ (string) $name ] = array(
					'label'  => isset( $style['label'] ) ? (string) $style['label'] : (string) $name,
					'source' => 'site',
				);
			}
		}
		$partials = Pattern_Builder_Block_Style_Variations::all();

		$answer = array();
		foreach ( $found as $block_name => $styles ) {
			foreach ( $styles as $name => $style ) {
				$entry = array(
					'name'     => (string) $name,
					'label'    => $style['label'],
					'class'    => 'is-style-' . $name,
					'source'   => $style['source'],
					'portable' => 'block' === $style['source'],
				);

				if ( 'site' === $style['source'] && isset( $partials[ $name ]['styles'] ) && is_array( $partials[ $name ]['styles'] ) ) {
					$entry['styles'] = $partials[ $name ]['styles'];
				}

				$answer[ $block_name ][] = $entry;
			}
		}

		return $answer;
	}

	/**
	 * Read a preset list out of merged settings.
	 *
	 * @param array $settings Merged settings.
	 * @param array $path Path to the preset group.
	 * @return array
	 */
	private function preset( $settings, $path ) {
		$node = $settings;
		foreach ( $path as $key ) {
			if ( ! isset( $node[ $key ] ) ) {
				return array();
			}
			$node = $node[ $key ];
		}

		if ( ! is_array( $node ) ) {
			return array();
		}
		if ( isset( $node[0] ) ) {
			return array_values( $node );
		}

		$by_slug = array();
		foreach ( array( 'default', 'theme', 'custom' ) as $origin ) {
			if ( empty( $node[ $origin ] ) || ! is_array( $node[ $origin ] ) ) {
				continue;
			}
			foreach ( $node[ $origin ] as $item ) {
				if ( isset( $item['slug'] ) ) {
					$by_slug[ $item['slug'] ] = $item;
				}
			}
		}

		return array_values( $by_slug );
	}

	/**
	 * The block types this site actually has.
	 */
	private function register_block_types() {
		$this->register(
			'pattern-builder/list-block-types',
			array(
				'label'               => __( 'List available block types', 'pattern-builder' ),
				'description'         => __( 'Returns every block type registered on this site with its attribute schema and whether it supports inner blocks. Markup referencing a block that is not in this list will render as an unrecognised block, so check here before using a block that is not core.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'namespace' => array(
							'type'        => 'string',
							'description' => 'Optional: only return blocks in this namespace, e.g. "core".',
						),
						'blocks'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Optional: return only these blocks, by name. Naming blocks also returns their supports, since that is usually why you are asking about particular ones. A name this site does not have comes back under "unknown" rather than silently missing.',
						),
						'supports'  => array(
							'type'        => 'boolean',
							'description' => 'Include each block\'s supports: the contract that decides which classes its saved markup must carry, which no validator can check for you. Defaults to true when "blocks" names any and false otherwise, because supports is around two and a half times the size of everything else in a listing and a browse rarely needs it.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'blocks' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_block_types' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * List registered block types.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute_block_types( $input = array() ) {
		$namespace     = isset( $input['namespace'] ) ? (string) $input['namespace'] : '';
		$wanted        = isset( $input['blocks'] ) ? array_map( 'strval', (array) $input['blocks'] ) : array();
		$with_supports = isset( $input['supports'] ) ? rest_sanitize_boolean( $input['supports'] ) : ! empty( $wanted );

		$registry = \WP_Block_Type_Registry::get_instance();
		$blocks   = array();

		foreach ( $registry->get_all_registered() as $name => $type ) {
			if ( $wanted && ! in_array( $name, $wanted, true ) ) {
				continue;
			}

			if ( '' !== $namespace && 0 !== strpos( $name, $namespace . '/' ) ) {
				continue;
			}

			$entry = array(
				'name'        => $name,
				'title'       => isset( $type->title ) ? $type->title : '',
				'category'    => isset( $type->category ) ? $type->category : '',
				'attributes'  => is_array( $type->attributes ) ? $type->attributes : array(),
				'usesContext' => is_array( $type->uses_context ) ? $type->uses_context : array(),
				'dynamic'     => $type->is_dynamic(),
			);

			if ( $with_supports ) {
				$entry['supports'] = is_array( $type->supports ) ? $type->supports : array();
			}

			$blocks[] = $entry;
		}

		$answer  = array( 'blocks' => $blocks );
		$unknown = array_values(
			array_filter(
				$wanted,
				function ( $name ) use ( $registry ) {
					return null === $registry->get_registered( $name );
				}
			)
		);

		if ( $unknown ) {
			$answer['unknown'] = $unknown;
		}

		return $answer;
	}

	/**
	 * Every pattern on this site, both kinds.
	 */
	private function register_list_patterns() {
		$this->register(
			'pattern-builder/list-patterns',
			array(
				'label'               => __( 'List patterns', 'pattern-builder' ),
				'description'         => __( 'Returns the patterns on this site: theme patterns (PHP files in the theme), user patterns (reusable blocks in the database), and the ones a plugin registers, with their names, titles, categories, placement headers and synced status. A plugin pattern is read-only — it lives in the block pattern registry and there is no file or row behind it, so update-pattern refuses one; read it to compose in its style, or copy it to get one of your own: copy-plugin-pattern, or Copy to theme on the Plugin tab in Appearance → Pattern Builder. A site with a pattern plugin can have hundreds of them, so narrow with `source` when you only want what you can edit, and with search, categories and keywords when you are looking for one: search before writing a pattern, since one nobody can find gets written again. Content is omitted; use get-pattern for one pattern\'s markup. Also returns the pattern categories registered here, which are the only ones the inserter files a pattern under (a category slug nothing registered lands the pattern in Uncategorized; when none of them fits, create-pattern and update-pattern add one to the theme through newCategories), and keywordsInUse, every keyword the listed source carries with how many patterns carry it: filter by those words, and reuse them when you tag a pattern of your own.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'source'     => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'user', 'plugin', 'all' ),
							'description' => 'Which patterns to return: the theme\'s files, the database\'s user patterns, the read-only ones a plugin registered, or all three. Defaults to all.',
						),
						'search'     => array(
							'type'        => 'string',
							'description' => 'Words to find in a pattern\'s title, name, description or keywords, ignoring case.',
						),
						'categories' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Category slugs a pattern must carry, every one of them.',
						),
						'keywords'   => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Keywords a pattern must carry, every one of them, ignoring case. keywordsInUse lists the ones that exist.',
						),
						'page'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Which page of results, from 1. Giving page or perPage turns paging on; without either, every match comes back.',
						),
						'perPage'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 100,
							'description' => 'Patterns per page, 20 when paging and not given.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'patterns'      => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'total'         => array(
							'type'        => 'integer',
							'description' => 'How many patterns match, across every page.',
						),
						'categories'    => array(
							'type'        => 'array',
							'description' => 'The pattern categories registered on this site: name (the slug a Categories header or a categories input uses) and label. Use one of these, or add one to the theme with newCategories on create-pattern or update-pattern; a pattern under a category nothing registers is filed under Uncategorized.',
							'items'       => array( 'type' => 'object' ),
						),
						'keywordsInUse' => array(
							'type'        => 'array',
							'description' => 'Every keyword the patterns in this source carry, lowercased, with how many carry it, most used first. Counted before search and the filters, so it is the whole vocabulary.',
							'items'       => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_list_patterns' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * List patterns without their markup.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute_list_patterns( $input = array() ) {
		$source = isset( $input['source'] ) ? (string) $input['source'] : 'all';
		$store  = new Pattern_File_Store();
		$found  = array();

		$wants = static function ( $which ) use ( $source ) {
			return 'all' === $source || $which === $source;
		};

		if ( $wants( 'theme' ) ) {
			$found = array_merge( $found, $store->get_theme_patterns() );
		}
		if ( $wants( 'user' ) ) {
			$found = array_merge( $found, $store->get_user_patterns() );
		}
		if ( $wants( 'plugin' ) ) {
			$found = array_merge( $found, $store->get_plugin_patterns() );
		}

		$vocabulary = $this->keywords_in_use( $found );

		$found = array_values(
			array_filter(
				$found,
				function ( $pattern ) use ( $input ) {
					return $this->listing_matches( $pattern, $input );
				}
			)
		);
		$total = count( $found );

		$answer = array();
		if ( isset( $input['page'] ) || isset( $input['perPage'] ) ) {
			$per_page          = isset( $input['perPage'] ) ? max( 1, min( 100, (int) $input['perPage'] ) ) : 20;
			$page              = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
			$found             = array_slice( $found, ( $page - 1 ) * $per_page, $per_page );
			$answer['page']    = $page;
			$answer['perPage'] = $per_page;
		}

		$patterns = array();
		foreach ( $found as $pattern ) {
			$patterns[] = $this->summarize( $pattern );
		}

		return array(
			'patterns'      => $patterns,
			'total'         => $total,
			'categories'    => $this->registered_categories(),
			'keywordsInUse' => $vocabulary,
		) + $answer;
	}

	/**
	 * Whether a pattern answers a listing's search and filters.
	 *
	 * @param Abstract_Pattern $pattern The pattern.
	 * @param array            $input Ability input.
	 * @return bool
	 */
	private function listing_matches( $pattern, $input ) {
		$keywords = array_map( 'strtolower', array_map( 'trim', is_array( $pattern->keywords ) ? $pattern->keywords : array() ) );

		if ( isset( $input['search'] ) && '' !== trim( (string) $input['search'] ) ) {
			$haystack = implode( ' ', array( $pattern->title, $pattern->name, $pattern->description, implode( ' ', $keywords ) ) );
			if ( false === stripos( $haystack, trim( (string) $input['search'] ) ) ) {
				return false;
			}
		}

		if ( ! empty( $input['categories'] ) ) {
			$categories = is_array( $pattern->categories ) ? $pattern->categories : array();
			if ( array_diff( array_map( 'strval', (array) $input['categories'] ), $categories ) ) {
				return false;
			}
		}

		if ( ! empty( $input['keywords'] ) ) {
			$wanted = array_map( 'strtolower', array_map( 'trim', array_map( 'strval', (array) $input['keywords'] ) ) );
			if ( array_diff( $wanted, $keywords ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Every keyword these patterns carry, with how many carry it, most used first.
	 *
	 * @param Abstract_Pattern[] $patterns The patterns.
	 * @return array List of { keyword, count }.
	 */
	private function keywords_in_use( $patterns ) {
		$counts = array();
		foreach ( $patterns as $pattern ) {
			$keywords = is_array( $pattern->keywords ) ? $pattern->keywords : array();
			foreach ( array_unique( array_filter( array_map( 'strtolower', array_map( 'trim', array_map( 'strval', $keywords ) ) ) ) ) as $keyword ) {
				$counts[ $keyword ] = isset( $counts[ $keyword ] ) ? $counts[ $keyword ] + 1 : 1;
			}
		}

		uksort(
			$counts,
			static function ( $a, $b ) use ( $counts ) {
				$by_count = $counts[ $b ] <=> $counts[ $a ];
				return 0 !== $by_count ? $by_count : strcmp( $a, $b );
			}
		);

		$vocabulary = array();
		foreach ( $counts as $keyword => $count ) {
			$vocabulary[] = array(
				'keyword' => (string) $keyword,
				'count'   => $count,
			);
		}

		return $vocabulary;
	}

	/**
	 * The pattern categories this site has registered.
	 *
	 * @return array Each with name and label.
	 */
	private function registered_categories() {
		$categories = array();

		foreach ( \WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered() as $category ) {
			if ( empty( $category['name'] ) ) {
				continue;
			}
			$categories[] = array(
				'name'  => (string) $category['name'],
				'label' => isset( $category['label'] ) ? (string) $category['label'] : (string) $category['name'],
			);
		}

		return $categories;
	}

	/**
	 * The category slugs among these that nothing on this site registered.
	 *
	 * @param array $slugs Category slugs.
	 * @return string[]
	 */
	private function unregistered_categories( $slugs ) {
		$registry = \WP_Block_Pattern_Categories_Registry::get_instance();

		return array_values(
			array_filter(
				array_map( 'strval', (array) $slugs ),
				function ( $slug ) use ( $registry ) {
					return '' !== $slug && ! $registry->is_registered( $slug );
				}
			)
		);
	}

	/**
	 * Say when a stored pattern's categories will not show in the inserter.
	 *
	 * @param array $answer The write's answer.
	 * @param array $pattern The stored pattern's summary.
	 * @return array
	 */
	private function with_category_note( $answer, $pattern ) {
		$unregistered = $this->unregistered_categories( isset( $pattern['categories'] ) ? $pattern['categories'] : array() );
		if ( ! $unregistered ) {
			return $answer;
		}

		$is_theme = isset( $pattern['source'] ) && 'theme' === $pattern['source'];
		$note     = sprintf(
			$is_theme
				/* translators: %s: category slugs, comma separated. */
				? __( 'Stored, but no pattern category named %s is registered on this site, so the inserter files this pattern under Uncategorized. Use a category list-patterns reports, or add this one to the theme: send it again in newCategories, as a name and a label.', 'pattern-builder' )
				/* translators: %s: category slugs, comma separated. */
				: __( 'Stored, but no pattern category named %s is registered on this site, so the inserter files this pattern under Uncategorized. Use a category list-patterns reports.', 'pattern-builder' ),
			implode( ', ', $unregistered )
		);

		$answer['unregisteredCategories'] = $unregistered;
		$answer['note']                   = isset( $answer['note'] ) ? $answer['note'] . ' ' . $note : $note;

		return $answer;
	}

	/**
	 * The shape of a write's unregisteredCategories.
	 *
	 * @return array
	 */
	private function unregistered_categories_schema() {
		return array(
			'type'        => 'array',
			'description' => 'The categories the pattern is filed under that nothing on this site registers, so the inserter files it under Uncategorized; note says what to do. Absent when there are none.',
			'items'       => array( 'type' => 'string' ),
		);
	}

	/**
	 * The shape of a write's addedCategories.
	 *
	 * @return array
	 */
	private function added_categories_schema() {
		return array(
			'type'        => 'array',
			'description' => 'The categories newCategories added to the theme: each a name and a label. Absent when the write named none; a name already registered is not listed.',
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'name'  => array( 'type' => 'string' ),
					'label' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Work out which of the categories a write names as new the theme has to gain, check
	 * that it can, and file the pattern under all of them. Nothing is written yet.
	 *
	 * @param array                 $input Ability input; its categories gain the new ones.
	 * @param string                $source Where the pattern is stored: "theme" or "user".
	 * @param Abstract_Pattern|null $existing The pattern being replaced, on an update.
	 * @return array|\WP_Error Slug => label, the categories to add once the pattern is stored.
	 */
	private function plan_new_categories( &$input, $source, $existing = null ) {
		if ( empty( $input['newCategories'] ) || ! is_array( $input['newCategories'] ) ) {
			return array();
		}

		if ( 'theme' !== $source ) {
			return new \WP_Error(
				'pb_categories_are_terms',
				__( 'newCategories adds pattern categories to the active theme, for theme patterns. A user pattern\'s categories are terms, created as they are named: name this one in categories and leave newCategories out.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$wanted = Pattern_Builder_Theme_Categories::clean( $input['newCategories'] );
		if ( count( $wanted ) !== count( $input['newCategories'] ) ) {
			return new \WP_Error(
				'pb_category_unusable',
				__( 'Each of newCategories needs a name that is a slug of its own (lowercase letters, digits and hyphens, and not 0) and a label. Nothing was stored.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$new = array_intersect_key( $wanted, array_flip( Pattern_Builder_Theme_Categories::lacking( array_keys( $wanted ) ) ) );

		if ( $new ) {
			$planned = Pattern_Builder_Theme_Categories::plan( $new );
			if ( is_wp_error( $planned ) ) {
				return $planned;
			}
		}

		if ( isset( $input['categories'] ) ) {
			$filed = array_map( 'sanitize_title', (array) $input['categories'] );
		} else {
			$filed = $existing && is_array( $existing->categories ) ? $existing->categories : array();
		}
		$input['categories'] = array_values( array_unique( array_merge( $filed, array_map( 'strval', array_keys( $wanted ) ) ) ) );

		return $new;
	}

	/**
	 * Add to the theme the categories a stored pattern was planned to bring.
	 *
	 * @param array $categories Slug => label, from plan_new_categories().
	 * @return array What to add to the write's answer: addedCategories, and a note when the
	 * theme was left for a person to change.
	 */
	private function add_new_categories( $categories ) {
		if ( ! $categories ) {
			return array();
		}

		$added = Pattern_Builder_Theme_Categories::add( $categories );
		if ( is_wp_error( $added ) ) {
			return array( 'note' => $added->get_error_message() );
		}

		$answer = array( 'addedCategories' => array() );
		foreach ( $added['added'] as $name => $label ) {
			$answer['addedCategories'][] = array(
				'name'  => (string) $name,
				'label' => $label,
			);
		}
		if ( '' !== $added['notice'] ) {
			$answer['note'] = $added['notice'];
		}

		return $answer;
	}

	/**
	 * One pattern, with its markup.
	 */
	private function register_get_pattern() {
		$this->register(
			'pattern-builder/get-pattern',
			array(
				'label'               => __( 'Get a pattern', 'pattern-builder' ),
				'description'         => __( 'Returns one pattern including its raw block markup. Identify a theme pattern by its namespaced name (e.g. "my-theme/hero") and a user pattern by its numeric post ID. Useful for reading an existing pattern before composing something in the same style. The pattern carries a hash of everything update-pattern replaces: send it back as update-pattern\'s expectedHash, and the update is refused if the pattern changed after you read it.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'Namespaced pattern name, or a user pattern\'s post ID.',
							'minLength'   => 1,
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'pattern' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_get_pattern' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Fetch one pattern with content.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_get_pattern( $input ) {
		$pattern = $this->find( isset( $input['id'] ) ? (string) $input['id'] : '' );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}

		$summary            = $this->summarize( $pattern );
		$summary['content'] = $pattern->content;
		$summary['hash']    = $this->pattern_hash( $pattern );

		return array( 'pattern' => $summary );
	}

	/**
	 * Where a pattern is used, which is the cost of changing it.
	 */
	private function register_list_pattern_usage() {
		$this->register(
			'pattern-builder/list-pattern-usage',
			array(
				'label'               => __( 'List where a pattern is used', 'pattern-builder' ),
				'description'         => __( 'Returns every place that places a pattern: other patterns, the theme\'s templates and template parts, and posts and pages, drafts included. A place that uses it through another pattern (a page placing a section that places this card) is marked indirect, with the pattern it goes through as via. Read this before changing a synced pattern: a change reaches every place listed, so the list is the cost of the change, and worth telling a person about when it is long. Templates and patterns are listed in full; posts are named up to ten and counted beyond that.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'Namespaced pattern name, or a user pattern\'s post ID.',
							'minLength'   => 1,
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'usedBy'  => array(
							'type'        => 'array',
							'description' => 'Each place: kind (pattern, template, template-part or post), id, title, direct, and via when it is not direct. A direct place that fills slots through content names them in fills. Patterns also carry source; posts carry postType and status.',
							'items'       => array( 'type' => 'object' ),
						),
						'total'   => array(
							'type'        => 'integer',
							'description' => 'Every place found, including posts beyond the ones named.',
						),
						'hasMore' => array(
							'type'        => 'boolean',
							'description' => 'True when more posts use it than usedBy names.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_list_pattern_usage' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Every place that uses one pattern.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_list_pattern_usage( $input ) {
		$pattern = $this->find( isset( $input['id'] ) ? (string) $input['id'] : '' );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}

		$usage = Pattern_Builder_Usage::of( $pattern );

		return array(
			'usedBy'  => $usage['places'],
			'total'   => $usage['total'],
			'hasMore' => $usage['hasMore'],
		);
	}

	/**
	 * What a stored pattern renders as on the front end.
	 */
	private function register_render_pattern() {
		$this->register(
			'pattern-builder/render-pattern',
			array(
				'label'               => __( 'Render a pattern', 'pattern-builder' ),
				'description'         => __( 'Returns the front-end HTML a stored pattern produces, with blocks resolved; which design tokens it references and whether this site defines them, since a preset missing here ships no value and arrives missing everywhere; and two URLs that render it as a whole page with this site\'s stylesheets — one standalone, one inside the page template, each also signed so a browser with no credentials can open it for an hour. Open those in a browser to see what the pattern looks like; the HTML alone only shows which classes landed where, not what the CSS then does with them. Note that rendering correctly says nothing about whether the block markup is valid in the editor, which only a JavaScript block validator can decide.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'Namespaced pattern name, or a user pattern\'s post ID.',
							'minLength'   => 1,
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'html'    => array( 'type' => 'string' ),
						'tokens'  => array(
							'type'        => 'object',
							'description' => 'The presets this pattern references: "defined" are the ones this site has, with the values an upload would ship; "undefined" are the ones it does not, which render as nothing here and would arrive as nothing anywhere else.',
						),
						'preview' => array(
							'type'        => 'object',
							'description' => 'URLs that render the pattern as a page: "standalone" for the pattern by itself with this site\'s styles, "page" for it inside this site\'s page template, and under "themes" the same page render against each theme this plugin carries for the purpose — "blank-theme", which defines nothing so the pattern shows only what it brings, and "opinionated-theme", a design system of somebody else\'s that the pattern has to survive. A pattern that looks right in both travels.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_render_pattern' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Render a stored pattern.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_render_pattern( $input ) {
		$pattern = $this->find( isset( $input['id'] ) ? (string) $input['id'] : '' );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}
		$referenced = Pattern_Builder_Cloud_Tokens::referenced( $pattern->content );
		$defined    = Pattern_Builder_Cloud_Tokens::collect_tree( $pattern->content );
		$has        = array();

		foreach ( $defined as $token ) {
			$has[ $token['type'] . '|' . $token['slug'] ] = true;
		}

		$undefined = array();

		foreach ( $referenced as $type => $slugs ) {
			foreach ( (array) $slugs as $slug ) {
				if ( ! isset( $has[ $type . '|' . $slug ] ) ) {
					$undefined[] = array(
						'type' => $type,
						'slug' => $slug,
					);
				}
			}
		}

		$tokens = array(
			'defined'   => $defined,
			'undefined' => $undefined,
		);

		if ( $undefined ) {
			$tokens['note'] = __( 'This pattern references presets this site does not define. They render as no styling at all here, and an upload carries no value for them, so they will render as nothing wherever the pattern is installed too. Add them with add-design-tokens, or reference presets that exist.', 'pattern-builder' );
		}

		$expires = time() + Pattern_Builder_Preview::SIGNED_TTL;
		$themes  = array();
		$signed  = array();
		foreach ( array_keys( Pattern_Builder_Preview::bundled_themes() ) as $slug ) {
			$themes[ $slug ] = Pattern_Builder_Preview::url_for( $pattern->id, 'page', $slug );
			$signed[ $slug ] = Pattern_Builder_Preview::signed_url_for( $pattern->id, 'page', $slug, $expires );
		}

		return array(
			'html'    => do_blocks( $pattern->content ),
			'tokens'  => $tokens,
			'preview' => array(
				'standalone' => Pattern_Builder_Preview::url_for( $pattern->id, 'standalone' ),
				'page'       => Pattern_Builder_Preview::url_for( $pattern->id, 'page' ),
				'themes'     => $themes,
				'signed'     => array(
					'standalone' => Pattern_Builder_Preview::signed_url_for( $pattern->id, 'standalone', '', $expires ),
					'page'       => Pattern_Builder_Preview::signed_url_for( $pattern->id, 'page', '', $expires ),
					'themes'     => $signed,
					'expiresIn'  => Pattern_Builder_Preview::SIGNED_TTL,
				),
				'note'       => __( 'Open the URLs under signed in any browser, with no credentials: each opens this pattern, in that context, for whoever holds it, until expiresIn seconds from now, and nothing else. The others need you to be authenticated as you are here. "page" renders the pattern inside this site\'s page template, which is where an alignfull band either escapes the content width or does not. "themes" renders it the same way against a theme that defines nothing (what the pattern itself brings) and against one with a design system of its own (whether the pattern adapts); nothing on this site is changed by either.', 'pattern-builder' ),
			),
		);
	}

	/**
	 * Hand an agent the knowledge, not just the mechanism.
	 */
	private function register_authoring_guide() {
		$this->register(
			'pattern-builder/get-authoring-guide',
			array(
				'label'               => __( 'Get the pattern authoring guide', 'pattern-builder' ),
				'description'         => __( 'Returns documentation on how to write good block patterns — what makes one good, the kinds of pattern and the headers each needs, which blocks are allowed where, the attribute-to-markup contract, and the design/content split with Pattern Overrides. Call it with no input for the index, then request one guide by name with input[guide]. The index also lists the two skills these guides make up, each with a checksum: ask for one with input[skill] and the answer is its manifest and a recipe that writes every file where your own harness looks for instructions, which is worth doing when pattern work here will recur. Compare that checksum against the one an installed copy recorded to know whether to install it again. Read this before writing pattern markup by hand.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'guide' => array(
							'type'        => 'string',
							'description' => 'Which guide to return. Omit for the index; "all" for every guide concatenated.',
						),
						'skill' => array(
							'type'        => 'string',
							'description' => 'A skill to install: its manifest, every file it is made of, and how to write them where a harness will find them.',
						),
						'file'  => array(
							'type'        => 'string',
							'description' => 'One file of that skill, by the path its manifest gives. Needs input[skill].',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'guides'      => array(
							'type'        => 'array',
							'description' => 'The index: each guide\'s name, title, size, the skill it belongs to and its path within it, and a checksum of the text this site serves.',
							'items'       => array( 'type' => 'object' ),
						),
						'skills'      => array(
							'type'        => 'array',
							'description' => 'On the index only: the skills these guides make up, each with its own description and version, and a checksum over all of its files. Compare the checksum against the one a copy recorded to tell whether that copy is still current.',
							'items'       => array( 'type' => 'object' ),
						),
						'name'        => array( 'type' => 'string' ),
						'format'      => array( 'type' => 'string' ),
						'path'        => array(
							'type'        => 'string',
							'description' => 'Where this guide sits inside its skill.',
						),
						'checksum'    => array(
							'type'        => 'string',
							'description' => 'sha256 of the text served, the theme\'s amendments included. On a skill, over all of its files at once.',
						),
						'files'       => array(
							'type'        => 'array',
							'description' => 'On a skill: every file it is made of, each with the path to write it at, its size, its checksum and a signed url to download it from, which opens for an hour without credentials.',
							'items'       => array( 'type' => 'object' ),
						),
						'install'     => array(
							'type'        => 'string',
							'description' => 'On a skill: where a copy belongs, the commands that download it by signed link and check it, needing no credentials, and how to tell later that it has gone stale.',
						),
						'frontmatter' => array(
							'type'        => 'string',
							'description' => 'On a skill\'s entry file: the YAML to write above the prose. Carries the name and description that make the skill trigger, and records this site and the checksum so the copy can be checked later.',
						),
						'content'     => array(
							'type'        => 'string',
							'description' => 'Markdown. Agent-facing instructions, not user documentation.',
						),
						'validate'    => array(
							'type'        => 'object',
							'description' => 'On the index only: the check to run before storing anything, and which abilities hand you the means to run it.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_authoring_guide' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Where the guides live.
	 *
	 * @return string
	 */
	private function guide_dir() {
		return plugin_dir_path( PATTERN_BUILDER_FILE ) . 'guides/';
	}

	/**
	 * When each shipped guide is worth reading, one line apiece, so an agent choosing over
	 * HTTP can read what its task needs rather than everything. A guide a theme adds through
	 * the filter has none.
	 *
	 * @return array name => sentence.
	 */
	private function guide_when() {
		return array(
			'authoring'            => __( 'Writing any pattern. Read it either way: it owns the steps, and says which of the others each step needs.', 'pattern-builder' ),
			'pattern-kinds'        => __( 'Choosing a kind other than a plain design pattern, or writing the headers, the Description and the Keywords.', 'pattern-builder' ),
			'block-vocabulary'     => __( 'Using a block beyond paragraph, heading, image, button, group and columns, or writing for somewhere other than this site.', 'pattern-builder' ),
			'block-markup'         => __( 'Writing markup by hand because Node is not available, or working out what the validator reported.', 'pattern-builder' ),
			'design-system'        => __( 'Setting colour, type, spacing or layout beyond the presets every theme shares, or installing a design system.', 'pattern-builder' ),
			'composition'          => __( 'Building anything bigger than one section, or rebuilding a page that already exists.', 'pattern-builder' ),
			'design-content-split' => __( 'Writing a synced pattern with slots, or the page that fills them.', 'pattern-builder' ),
			'changing-patterns'    => __( 'The site already has patterns, or you are changing, renaming, duplicating or deleting one, or making one from blocks on a page.', 'pattern-builder' ),
			'assets'               => __( 'The pattern needs an image or a typeface.', 'pattern-builder' ),
			'templates'            => __( 'Writing the theme\'s templates or template parts, or deciding what goes in them when building a whole site.', 'pattern-builder' ),
			'keeping-current'      => __( 'Bringing these guides to a new WordPress release, or checking an installed copy against the site.', 'pattern-builder' ),
			'abilities'            => __( 'Reaching the site over HTTP rather than through tools already loaded.', 'pattern-builder' ),
			'reproduction'         => __( 'The design already exists somewhere else: a site, a Figma file, a screenshot, a PDF.', 'pattern-builder' ),
			'reading-a-source'     => __( 'Taking the values and the structure out of a design that already exists.', 'pattern-builder' ),
			'verifying'            => __( 'Checking what you built before calling it done, and comparing a rebuild against its source.', 'pattern-builder' ),
		);
	}

	/**
	 * The guides this plugin ships, by name.
	 *
	 * @return array name => relative path.
	 */
	private function guide_files() {
		return array(
			'authoring'            => 'pattern-author/SKILL.md',
			'pattern-kinds'        => 'pattern-author/references/pattern-kinds.md',
			'block-vocabulary'     => 'pattern-author/references/block-vocabulary.md',
			'block-markup'         => 'pattern-author/references/block-markup.md',
			'design-system'        => 'pattern-author/references/design-system.md',
			'composition'          => 'pattern-author/references/composition.md',
			'design-content-split' => 'pattern-author/references/design-content-split.md',
			'changing-patterns'    => 'pattern-author/references/changing-patterns.md',
			'assets'               => 'pattern-author/references/assets.md',
			'templates'            => 'pattern-author/references/templates.md',
			'keeping-current'      => 'pattern-author/references/keeping-current.md',
			'abilities'            => 'pattern-author/references/abilities.md',
			'reproduction'         => 'design-reproduction/SKILL.md',
			'reading-a-source'     => 'design-reproduction/references/reading-a-source.md',
			'verifying'            => 'design-reproduction/references/verifying.md',
		);
	}

	/**
	 * Every guide this site offers, loaded and filtered.
	 *
	 * @return array name => array( title, content ).
	 */
	private function guides() {
		$guides = array();

		foreach ( $this->guide_files() as $name => $relative ) {
			$guide = $this->read_guide( $relative );
			if ( null === $guide ) {
				continue;
			}

			$front = $guide['front'];
			$meta  = isset( $front['metadata'] ) && is_array( $front['metadata'] ) ? $front['metadata'] : array();
			$skill = (string) strstr( $relative, '/', true );

			$guides[ $name ] = array(
				'title'       => $this->guide_title( $guide['content'], $name ),
				'content'     => $guide['content'],
				'skill'       => $skill,

				/*
				 * Where the file sits inside its skill. A guide names the
				 * others by relative path — `references/block-markup.md` —
				 * so a copy installed anywhere else has to reproduce the
				 * layout or every one of those links dangles.
				 */
				'path'        => (string) substr( $relative, strlen( $skill ) + 1 ),

				/*
				 * Only an entry document carries either: the description is
				 * what a harness matches a task against, and the version is
				 * the maintainer's own signal about how much moved.
				 */
				'description' => isset( $front['description'] ) ? (string) $front['description'] : '',
				'version'     => isset( $meta['version'] ) ? (string) $meta['version'] : '',
			);
		}

		/**
		 * Filters the authoring guides an agent is given.
		 *
		 * @param array $guides Guides, keyed by name, each with `title` and `content`
		 * (Markdown).
		 */
		$guides = apply_filters( 'pattern_builder_authoring_guides', $guides );
		if ( ! is_array( $guides ) ) {
			return array();
		}

		$clean = array();
		foreach ( $guides as $name => $guide ) {
			if ( ! is_array( $guide ) || empty( $guide['content'] ) || ! is_string( $guide['content'] ) ) {
				continue;
			}
			$key = sanitize_key( (string) $name );
			if ( '' === $key ) {
				continue;
			}
			$clean[ $key ] = array(
				'title'       => isset( $guide['title'] ) && is_string( $guide['title'] )
					? $guide['title']
					: $this->guide_title( $guide['content'], $key ),
				'content'     => $guide['content'],
				'skill'       => isset( $guide['skill'] ) && is_string( $guide['skill'] ) ? $guide['skill'] : '',
				'path'        => isset( $guide['path'] ) && is_string( $guide['path'] ) ? $this->safe_relative_path( $guide['path'] ) : '',
				'description' => isset( $guide['description'] ) && is_string( $guide['description'] ) ? $guide['description'] : '',
				'version'     => isset( $guide['version'] ) && is_string( $guide['version'] ) ? $guide['version'] : '',

				/*
				 * Taken after the filter, over the text this site actually
				 * serves. A version read off the plugin could not see a theme's
				 * amendments, and would report a copy made before them current.
				 */
				'checksum'    => hash( 'sha256', $guide['content'] ),
			);
		}

		return $clean;
	}

	/**
	 * Serve the index, one guide, or all of them.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_authoring_guide( $input = array() ) {
		$guides = $this->guides();
		$wanted = isset( $input['guide'] ) ? sanitize_key( (string) $input['guide'] ) : '';
		$skill  = isset( $input['skill'] ) ? sanitize_key( (string) $input['skill'] ) : '';
		$file   = isset( $input['file'] ) ? (string) $input['file'] : '';

		if ( '' !== $skill ) {
			return $this->serve_skill( $skill, $file, $guides );
		}

		if ( '' !== $file ) {
			return new \WP_Error(
				'pb_skill_missing',
				__( 'Name the skill the file belongs to with input[skill].', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $wanted ) {
			$index = array();
			$when  = $this->guide_when();
			foreach ( $guides as $name => $guide ) {
				$entry = array(
					'name'     => $name,
					'title'    => $guide['title'],
					'words'    => str_word_count( wp_strip_all_tags( $guide['content'] ) ),
					'skill'    => $guide['skill'],
					'path'     => $guide['path'],
					'checksum' => $guide['checksum'],
				);
				if ( isset( $when[ $name ] ) ) {
					$entry['when'] = $when[ $name ];
				}
				$index[] = $entry;
			}

			return array(
				'guides'   => $index,
				'skills'   => $this->skills( $guides ),
				'format'   => 'markdown',
				'name'     => 'index',
				'content'  => __( 'Agent-facing instructions for writing WordPress block patterns. Request one by name with input[guide], or "all" for everything. To keep a copy rather than read one, ask for a skill with input[skill]: the answer says which files it is made of and how to write them where your harness will find them.', 'pattern-builder' ),
				'start'    => array(
					array(
						'guide' => 'authoring',
						'skill' => 'pattern-author',
						'when'  => __( 'Writing a pattern. Read this one either way: it owns the block vocabulary, the markup contract, the factor step and the validation this site cannot do for you.', 'pattern-builder' ),
					),
					array(
						'guide' => 'reproduction',
						'skill' => 'design-reproduction',
						'when'  => __( 'The design already exists somewhere else and the job is to copy it — a live site, a Figma file, a screenshot, a PDF, a mockup. Read it alongside the one above, not instead of it.', 'pattern-builder' ),
					),
				),
				'validate' => array(
					'why'      => __( 'Validate markup before storing it. A block is valid only if re-running its save() reproduces the markup, and save() is JavaScript — no server can run it, so nothing here checks this for you. Invalid markup renders correctly on the front end and fails the moment an editor opens the pattern.', 'pattern-builder' ),
					'before'   => array( 'pattern-builder/create-pattern', 'pattern-builder/update-pattern', 'pattern-builder/upload-pattern' ),
					'tool'     => 'pattern-builder/get-validator',
					'scripts'  => 'pattern-builder/get-editor-scripts',
					'requires' => 'node, jsdom',
					'guide'    => 'block-markup',
				),
			);
		}

		if ( 'all' === $wanted ) {
			$parts = array();
			foreach ( $guides as $name => $guide ) {
				$parts[] = "<!-- guide: {$name} -->\n\n" . $guide['content'];
			}

			return array(
				'name'    => 'all',
				'format'  => 'markdown',
				'content' => implode( "\n\n---\n\n", $parts ),
			);
		}

		if ( ! isset( $guides[ $wanted ] ) ) {
			return new \WP_Error(
				'pb_guide_not_found',
				/* translators: %s: comma separated guide names. */
				sprintf( __( 'No guide by that name. Available: %s.', 'pattern-builder' ), implode( ', ', array_keys( $guides ) ) ),
				array( 'status' => 404 )
			);
		}

		return array(
			'name'     => $wanted,
			'format'   => 'markdown',
			'skill'    => $guides[ $wanted ]['skill'],
			'path'     => $guides[ $wanted ]['path'],
			'checksum' => $guides[ $wanted ]['checksum'],
			'content'  => $guides[ $wanted ]['content'],
		);
	}

	/**
	 * A whole skill: its manifest, or one of its files.
	 *
	 * Addressed by path rather than by guide name, so that what comes back can
	 * be written straight to disk in the layout the prose's own relative links
	 * expect. Reading is still by name — that is what an agent that only wants
	 * to *know* something asks for — and the two do not overlap.
	 *
	 * @param string $skill  Skill name.
	 * @param string $file   One of its files, by path; empty for the manifest.
	 * @param array  $guides The filtered guide set.
	 * @return array|\WP_Error
	 */
	private function serve_skill( $skill, $file, $guides ) {
		$entry = $this->skill_entry( $skill, $guides );
		$files = $this->skill_files( $skill, $guides );

		if ( ! $entry || ! $files ) {
			return new \WP_Error(
				'pb_skill_not_found',
				sprintf(
					/* translators: %s: comma separated skill names. */
					__( 'No skill by that name. Available: %s.', 'pattern-builder' ),
					implode( ', ', wp_list_pluck( $this->skills( $guides ), 'name' ) )
				),
				array( 'status' => 404 )
			);
		}

		if ( '' !== $file ) {
			return $this->serve_skill_file( $skill, $file, $entry, $files, $guides );
		}

		$checksum = $this->skill_checksum( $files );
		$expires  = time() + self::SKILL_LINK_TTL;
		$on_disk  = array();

		foreach ( $files as $index => $row ) {
			$files[ $index ]['url'] = self::skill_file_url( $skill, $row['path'], $expires );

			$served = $this->serve_skill_file( $skill, $row['path'], $entry, $files, $guides );
			if ( ! is_wp_error( $served ) ) {
				$on_disk[ $row['path'] ] = hash( 'sha256', self::bytes_on_disk( $served ) );
			}
		}

		return array(
			'name'        => $skill,
			'title'       => $entry['title'],
			'description' => $entry['description'],
			'version'     => $entry['version'],
			'entry'       => self::SKILL_ENTRY,
			'checksum'    => $checksum,
			'files'       => $files,
			'install'     => $this->install_recipe( $skill, $files, $on_disk ),
		);
	}

	/**
	 * One file of a skill, as it should land on disk.
	 *
	 * The path is never used to reach the filesystem: it is looked up in the
	 * skill's own inventory and the entry found there decides what is read, so
	 * a caller can name nothing this site was not already offering.
	 *
	 * @param string $skill  Skill name.
	 * @param string $file   The path, as the manifest gives it.
	 * @param array  $entry  The skill's entry document.
	 * @param array  $files  The skill's inventory.
	 * @param array  $guides The filtered guide set.
	 * @return array|\WP_Error
	 */
	private function serve_skill_file( $skill, $file, $entry, $files, $guides ) {
		$row = null;

		foreach ( $files as $candidate ) {
			if ( $candidate['path'] === $file ) {
				$row = $candidate;
				break;
			}
		}

		if ( null === $row ) {
			return new \WP_Error(
				'pb_skill_file_not_found',
				sprintf(
					/* translators: 1: skill name, 2: file path. */
					__( 'The %1$s skill has no file at %2$s.', 'pattern-builder' ),
					$skill,
					$file
				),
				array( 'status' => 404 )
			);
		}

		$contents = isset( $row['guide'] )
			? $guides[ $row['guide'] ]['content']
			: $this->read_script( $skill, basename( $row['path'] ) );

		if ( null === $contents ) {
			return new \WP_Error(
				'pb_skill_file_unreadable',
				sprintf(
					/* translators: %s: file path. */
					__( 'This site cannot read %s.', 'pattern-builder' ),
					$file
				),
				array( 'status' => 500 )
			);
		}

		$served = array(
			'skill'    => $skill,
			'path'     => $row['path'],
			'format'   => '.md' === substr( $row['path'], -3 ) ? 'markdown' : 'text',
			'checksum' => $row['checksum'],
			'content'  => $contents,
		);

		if ( isset( $row['guide'] ) ) {
			$served['name'] = $row['guide'];
		}

		/*
		 * The entry is the one file that needs more than its prose: written
		 * without front matter it has no name and no description, and a
		 * harness that matches a task against the description would never
		 * reach for it. Handed over separately rather than glued on, so a
		 * caller whose format is not SKILL.md can ignore it.
		 */
		if ( self::SKILL_ENTRY === $row['path'] ) {
			$served['frontmatter'] = $this->skill_front_matter( $skill, $entry, $files );
		}

		return $served;
	}

	/**
	 * The front matter an installed copy carries.
	 *
	 * Beyond the name and description, which are what make the skill trigger,
	 * it records where the copy came from and what the skill hashed to when it
	 * was taken. That is all the checking described in `install` needs, and it
	 * lives in the file itself so a copy that is moved, vendored or committed
	 * still knows what it is.
	 *
	 * @param string $skill Skill name.
	 * @param array  $entry The skill's entry document.
	 * @param array  $files The skill's inventory.
	 * @return string
	 */
	private function skill_front_matter( $skill, $entry, $files ) {
		return implode(
			"\n",
			array(
				'---',
				'name: ' . $skill,
				'description: ' . $this->yaml_quote( $entry['description'] ),
				'metadata:',
				'  version: ' . $this->yaml_quote( $entry['version'] ),
				'  source: ' . $this->yaml_quote( home_url() ),
				'  checksum: ' . $this->yaml_quote( $this->skill_checksum( $files ) ),
				'---',
				'',
				'',
			)
		);
	}

	/**
	 * A scalar as one double-quoted YAML line.
	 *
	 * Quoted rather than bare because a description is a sentence, and a bare
	 * scalar carrying a colon and a space is a mapping rather than a string.
	 *
	 * @param string $text Value.
	 * @return string
	 */
	private function yaml_quote( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );

		return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $text ) . '"';
	}

	/**
	 * How to put a skill where a harness will find it: the commands themselves, links and
	 * checksums already in them, to run as they stand.
	 *
	 * Not translated, deliberately, as the validator's usage is not: this is a
	 * command line recipe rather than interface copy. It downloads each file
	 * straight to disk, so the bytes never pass through the agent's context —
	 * the same reason an image is uploaded as a request body rather than as
	 * base64 inside JSON. The links are signed, because an agent connected over
	 * MCP holds no password to send, and the one it could find is in its
	 * client's settings, which is not its to read.
	 *
	 * @param string $skill   Skill name.
	 * @param array  $files   The skill's inventory, each with its signed `url`.
	 * @param array  $on_disk sha256 of each file as written, by path.
	 * @return string
	 */
	private function install_recipe( $skill, $files, $on_disk ) {
		$dest        = '.claude/skills/' . $skill;
		$directories = array( '"$DEST"' );
		$downloads   = array();
		$sums        = array();

		foreach ( $files as $file ) {
			$directory = dirname( $file['path'] );
			if ( '.' !== $directory ) {
				$directories[] = '"$DEST/' . $directory . '"';
			}
			$downloads[] = 'curl -fsS -o "$DEST/' . $file['path'] . '" "' . $file['url'] . '"';

			if ( isset( $on_disk[ $file['path'] ] ) ) {
				$sums[] = $on_disk[ $file['path'] ] . '  ' . $file['path'];
			}
		}

		return implode(
			"\n",
			array_merge(
				array(
					'Install this where your harness reads instructions from: ' . $dest . '/',
					'for Claude Code, otherwise an AGENTS.md, a rules file or a system prompt. Worth',
					'doing when pattern work on this project will recur. For a one-off, read the',
					'guides and install nothing.',
					'',
					'Run the commands below as they stand, from the project\'s root. They need no',
					'credentials: every link is signed for this skill and opens for an hour, and',
					'each file goes from this site straight to disk without passing through your',
					'context. Do not fetch the files one at a time through this ability instead,',
					'and never read a password or token out of your client\'s configuration to',
					'fetch them; nothing here needs one. If the links have expired, ask for the',
					'skill again for fresh ones. The last command checks every file against the',
					'checksum of what this site served.',
					'',
					'```sh',
					'DEST=' . $dest,
					'mkdir -p ' . implode( ' ', array_unique( $directories ) ),
				),
				$downloads,
				array(
					// `-c -` reads the list from stdin in GNU and BSD sha256sum and in shasum alike;
					// BSD's refuses a bare `-c`.
					'( cd "$DEST" && if command -v sha256sum >/dev/null; then sha256sum -c -; else shasum -a 256 -c -; fi ) <<\'SUMS\'',
				),
				$sums,
				array(
					'SUMS',
					'```',
					'',
					'Staying current: SKILL.md records this site and the skill\'s checksum under',
					'metadata. Ask this ability for the index, compare skills[].checksum against the',
					'recorded one, and when they differ ask for the skill again and run what it',
					'answers with. It overwrites, which is the whole contract — there is no merge',
					'and no local edit to preserve. A change worth keeping belongs in the theme,',
					'through the pattern_builder_authoring_guides filter, where it reaches every',
					'agent that asks this site rather than one checkout; the checksum covers what',
					'that filter returns, so a house rule added there is itself a reason this reads',
					'as out of date.',
				)
			)
		);
	}

	/**
	 * Read one guide: the prose, and the front matter that sat over it.
	 *
	 * The prose is what gets served. The front matter is not — it is Agent
	 * Skills metadata, which means nothing to a harness with no notion of a
	 * skill — but its `description` is the sentence that decides whether a
	 * harness reaches for the skill at all, so it is far too load-bearing to
	 * drop on the floor. Returned beside the prose, it can be handed over as
	 * fields and written back in whatever shape the caller's own format wants.
	 *
	 * @param string $relative Path under the guide directory.
	 * @return array|null `content` and `front`, or null when the file is absent
	 *                    or unreadable.
	 */
	private function read_guide( $relative ) {
		$path = $this->guide_dir() . $relative;
		$real = realpath( $path );
		$root = realpath( $this->guide_dir() );
		if ( ! $real || ! $root || 0 !== strpos( $real, $root ) || ! is_readable( $real ) ) {
			return null;
		}

		$text = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a file this plugin ships.
		if ( false === $text ) {
			return null;
		}

		$front = array();
		if ( preg_match( '/\A---\r?\n(.*?)\r?\n---\r?\n/s', $text, $matched ) ) {
			$front = $this->parse_front_matter( $matched[1] );
			$text  = substr( $text, strlen( $matched[0] ) );
		}

		return array(
			'content' => trim( $text ),
			'front'   => $front,
		);
	}

	/**
	 * The front matter of a file this plugin ships, as a map.
	 *
	 * Deliberately not a YAML parser. It reads `key: value` at the margin and
	 * one level of indented keys under a key with no value of its own, which is
	 * the whole of the shape these files use. Anything else it does not see —
	 * which is the right failure for a reader of files the plugin ships: it
	 * cannot misread a construct, only miss one, and a missed one shows up as
	 * an empty field rather than as a wrong value.
	 *
	 * @param string $yaml The text between the `---` markers.
	 * @return array
	 */
	private function parse_front_matter( $yaml ) {
		$front  = array();
		$parent = '';

		foreach ( preg_split( '/\r?\n/', $yaml ) as $line ) {
			if ( '' === trim( $line ) || 0 === strpos( ltrim( $line ), '#' ) ) {
				continue;
			}

			if ( preg_match( '/^([A-Za-z][A-Za-z0-9_-]*):\s*(.*)$/', $line, $matched ) ) {
				$key   = $matched[1];
				$value = $this->unquote( $matched[2] );

				if ( '' === $value ) {
					// A key with nothing after it opens a block: `metadata:`.
					$parent           = $key;
					$front[ $parent ] = array();
					continue;
				}

				$parent        = '';
				$front[ $key ] = $value;
				continue;
			}

			if ( '' !== $parent && preg_match( '/^\s+([A-Za-z][A-Za-z0-9_-]*):\s*(.*)$/', $line, $matched ) ) {
				$front[ $parent ][ $matched[1] ] = $this->unquote( $matched[2] );
			}
		}

		return $front;
	}

	/**
	 * Strip one pair of matching quotes from a scalar.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function unquote( $value ) {
		$value = trim( $value );

		if ( strlen( $value ) < 2 ) {
			return $value;
		}

		$quote = $value[0];

		if ( in_array( $quote, array( '"', "'" ), true ) && substr( $value, -1 ) === $quote ) {
			return substr( $value, 1, -1 );
		}

		return $value;
	}

	/**
	 * A guide's title, from its first heading.
	 *
	 * @param string $text Guide text.
	 * @param string $fallback Name to use when there is no heading.
	 * @return string
	 */
	private function guide_title( $text, $fallback ) {
		if ( preg_match( '/^#\s+(.+)$/m', $text, $m ) ) {
			return trim( $m[1] );
		}
		return $fallback;
	}

	/**
	 * A path is only a path if it stays inside the skill.
	 *
	 * The shipped paths come from guide_files() and are safe by construction.
	 * A theme's guide arrives through the filter and can carry anything. The
	 * value never reaches the filesystem — a filtered guide is text, and the
	 * filter supplied it — but it is handed to whatever is installing as the
	 * place to write, so a `..` in it would put a file outside the directory
	 * the installer chose. A path that will not stay put is dropped rather than
	 * corrected, which leaves that guide where a guide with no place in a
	 * layout belongs: in the flat index, readable, and part of no skill.
	 *
	 * @param string $path Candidate path.
	 * @return string The path, or '' when it is not one.
	 */
	private function safe_relative_path( $path ) {
		if ( '' === $path || '/' === $path[0] || false !== strpos( $path, '\\' ) ) {
			return '';
		}

		if ( preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			return '';
		}

		return $path;
	}

	/**
	 * The scripts each skill ships, by skill.
	 *
	 * Kept apart from guide_files() because these are not documentation: they
	 * carry no title, no word count, and the guides filter has no business
	 * rewriting a tool's source. What they share with the guides is that a
	 * skill's prose names them by relative path, so a copy installed without
	 * them dangles exactly as one missing a reference document would.
	 *
	 * @return array skill => file names under that skill's scripts directory.
	 */
	private function skill_scripts() {
		return array(
			'pattern-author' => array(
				'validate-pattern.mjs',
				'wp-core.mjs',
			),
		);
	}

	/**
	 * A skill's entry document.
	 *
	 * @param string $skill  Skill name.
	 * @param array  $guides The filtered guide set.
	 * @return array|null The guide row with its name, or null when there is none.
	 */
	private function skill_entry( $skill, $guides ) {
		foreach ( $guides as $name => $guide ) {
			if ( $skill === $guide['skill'] && self::SKILL_ENTRY === $guide['path'] ) {
				return array( 'name' => $name ) + $guide;
			}
		}

		return null;
	}

	/**
	 * Every file one skill is made of.
	 *
	 * @param string $skill  Skill name.
	 * @param array  $guides The filtered guide set, so a theme's amendments are
	 *                       what gets checksummed and what gets installed.
	 * @return array Rows of path, bytes and checksum; prose also names the
	 *               guide that serves it.
	 */
	private function skill_files( $skill, $guides ) {
		$files = array();

		foreach ( $guides as $name => $guide ) {
			if ( $skill !== $guide['skill'] || '' === $guide['path'] ) {
				continue;
			}
			$files[] = array(
				'path'     => $guide['path'],
				'guide'    => $name,
				'bytes'    => strlen( $guide['content'] ),
				'checksum' => $guide['checksum'],
			);
		}

		$scripts = $this->skill_scripts();
		$scripts = isset( $scripts[ $skill ] ) ? $scripts[ $skill ] : array();

		foreach ( $scripts as $name ) {
			$contents = $this->read_script( $skill, $name );
			if ( null === $contents ) {
				continue;
			}
			$files[] = array(
				'path'     => 'scripts/' . $name,
				'bytes'    => strlen( $contents ),
				'checksum' => hash( 'sha256', $contents ),
			);
		}

		return $files;
	}

	/**
	 * One fingerprint for a whole skill.
	 *
	 * Over the files' paths and checksums rather than their bytes, so it moves
	 * when a file is added or removed as well as when one is edited. Sorted, so
	 * reordering guide_files() for readability does not read as a change to
	 * every copy installed from it.
	 *
	 * @param array $files Rows from skill_files().
	 * @return string
	 */
	private function skill_checksum( $files ) {
		$lines = array();

		foreach ( $files as $file ) {
			$lines[] = $file['path'] . "\0" . $file['checksum'];
		}
		sort( $lines );

		return hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * The skills this site offers, each as one unit an agent can check.
	 *
	 * A guide a theme supplied belongs to no skill and appears only in the
	 * flat index: it has no place in a layout on disk, and nothing to install.
	 *
	 * @param array $guides The filtered guide set.
	 * @return array
	 */
	private function skills( $guides ) {
		$skills = array();

		foreach ( $guides as $guide ) {
			$name = $guide['skill'];
			if ( '' === $name || isset( $skills[ $name ] ) ) {
				continue;
			}

			$entry = $this->skill_entry( $name, $guides );
			$files = $this->skill_files( $name, $guides );
			if ( ! $entry || ! $files ) {
				continue;
			}

			$skills[ $name ] = array(
				'name'        => $name,
				'title'       => $entry['title'],
				'description' => $entry['description'],
				'version'     => $entry['version'],
				'entry'       => self::SKILL_ENTRY,
				'files'       => count( $files ),
				'bytes'       => array_sum( wp_list_pluck( $files, 'bytes' ) ),
				'checksum'    => $this->skill_checksum( $files ),
			);
		}

		return array_values( $skills );
	}

	/**
	 * Hand over the validator itself.
	 */
	private function register_validator() {
		$this->register(
			'pattern-builder/get-validator',
			array(
				'label'               => __( 'Get the pattern validator', 'pattern-builder' ),
				'description'         => __( 'Returns the source of the block markup validator, as files to write next to each other and run with Node. Block validity is decided by re-running a block\'s save(), which is JavaScript, so no server can answer it and this site cannot validate on your behalf — but it can hand you the tool. It asks this site for its own block code on every run, so the check runs against the exact WordPress your pattern is destined for. Requires Node, and jsdom installed once per machine (npm i --prefix ~/.cache/pattern-builder jsdom).', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'files' => array(
							'type'        => 'array',
							'description' => 'Each with a name and its contents. Write them into one directory.',
							'items'       => array( 'type' => 'object' ),
						),
						'entry' => array(
							'type'        => 'string',
							'description' => 'The file to run.',
						),
						'usage' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_validator' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * The files the validator is made of.
	 *
	 * @return array|\WP_Error
	 */
	public function execute_validator() {
		$files = array();

		foreach ( array( 'validate-pattern.mjs', 'wp-core.mjs' ) as $name ) {
			$contents = $this->read_script( 'pattern-author', $name );
			if ( null === $contents ) {
				return new \WP_Error(
					'pb_validator_missing',
					/* translators: %s: file name. */
					sprintf( __( 'The validator is not installed on this site: %s is missing.', 'pattern-builder' ), $name ),
					array( 'status' => 500 )
				);
			}
			$files[] = array(
				'name'     => $name,
				'contents' => $contents,
			);
		}

		return array(
			'files' => $files,
			'entry' => 'validate-pattern.mjs',
			'usage' => implode(
				"\n",
				array(
					'Write both files into one directory, then:',
					'',
					'  npm i --prefix ~/.cache/pattern-builder jsdom    # once per machine',
					'  node validate-pattern.mjs --site ' . home_url( '/' ) . ' pattern.html',
					'',
					'It asks this site for its editor scripts on every run, so it always checks against',
					'the WordPress the site runs now, and there is nothing to save between runs. The',
					"scripts themselves (about 4MB the first time) are cached by URL in the system's temp",
					'folder, and a cache unused for a week is removed. Inside a WordPress install it uses',
					'that install instead; --wp <path> points at another.',
					'Exit status is non-zero when anything is invalid, in an old form, or has lost an attribute.',
					'',
					'This answers a question about one block. Whether blocks lay out together, such as',
					'a flex or grid container whose children cannot size, is checked by this site when',
					'a pattern is stored, and reported under warnings.',
				)
			),
		);
	}

	/**
	 * Where this site's own editor scripts are, in the order they load.
	 */
	private function register_editor_scripts() {
		$this->register(
			'pattern-builder/get-editor-scripts',
			array(
				'label'               => __( 'Get this site\'s editor script URLs', 'pattern-builder' ),
				'description'         => __( 'Returns the URLs of this site\'s own block editor JavaScript, in dependency order, for a validator to load. This is the block library this site actually runs, which is the only version whose opinion counts: whether markup is what a block writes today is a question different WordPress versions answer differently. The validator asks the site for this list itself on every run, so there is nothing to save from here.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'scripts'   => array(
							'type'        => 'array',
							'description' => 'Absolute URLs, dependencies first. Load them in this order.',
							'items'       => array( 'type' => 'string' ),
						),
						'wordpress' => array( 'type' => 'string' ),
						'site'      => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_editor_scripts' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Resolve the block editor's scripts to URLs, in load order.
	 *
	 * @return array
	 */
	public function execute_editor_scripts() {
		global $wp_version;
		$scripts = new \WP_Scripts();
		$scripts->all_deps( array( 'wp-blocks', 'wp-block-editor', 'wp-block-library' ) );

		$urls = array();
		foreach ( $scripts->to_do as $handle ) {
			if ( empty( $scripts->registered[ $handle ]->src ) ) {
				continue;
			}

			$item = $scripts->registered[ $handle ];
			$src  = $item->src;
			if ( ! preg_match( '|^(https?:)?//|', $src ) ) {
				$src = site_url( $src );
			}
			$ver = isset( $item->ver ) ? $item->ver : $wp_version;
			if ( $ver ) {
				$src = add_query_arg( 'ver', $ver, $src );
			}

			$urls[] = $src;
		}

		return array(
			'scripts'   => $urls,
			'wordpress' => $wp_version,
			'site'      => home_url(),
		);
	}

	/**
	 * Where a skill's scripts live.
	 *
	 * @param string $skill Skill name.
	 * @return string
	 */
	private function script_dir( $skill ) {
		return $this->guide_dir() . $skill . '/scripts/';
	}

	/**
	 * Read one of the shipped scripts.
	 *
	 * @param string $skill Skill the script belongs to.
	 * @param string $name  File name under that skill's scripts directory.
	 * @return string|null Null when it is not there.
	 */
	private function read_script( $skill, $name ) {
		$root = realpath( rtrim( $this->script_dir( $skill ), '/' ) );
		$path = realpath( $this->script_dir( $skill ) . $name );
		if ( ! $root || ! $path || 0 !== strpos( $path, $root ) || ! is_readable( $path ) ) {
			return null;
		}

		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a file this plugin ships.

		return false === $contents ? null : $contents;
	}

	/**
	 * Store a new pattern.
	 */
	private function register_create_pattern() {
		$this->register(
			'pattern-builder/create-pattern',
			array(
				'label'               => __( 'Create a pattern', 'pattern-builder' ),
				'description'         => __( 'Stores finished block markup as a new pattern — either a PHP file in the active theme, or a reusable block in the database. This does not generate anything: supply markup you have already written and validated with a JavaScript block validator, because invalid markup renders correctly on the front end and only fails once an editor opens it, and no server can run a block\'s save(). What the site does refuse, by name, is what PHP can see: attribute JSON that does not parse, a heading or list contradicting its attributes, a block this site has not registered, a core/pattern reference that resolves to nothing or to the pattern itself, and a Pattern Overrides slot nothing can fill — a content key naming no slot, a binding with no metadata.name, or a binding on a block core cannot bind. Store the patterns a pattern references before it. Give it a description someone can choose it by: what it is and where it is used, what is in it and how it is arranged, any behaviour, and what it depends on. The answer carries warnings when the description is missing, too short to tell two patterns apart, or made of words that describe every pattern.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->write_schema( true ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'pattern'                => array( 'type' => 'object' ),
						'editUrl'                => $this->edit_url_schema(),
						'addedCategories'        => $this->added_categories_schema(),
						'unregisteredCategories' => $this->unregistered_categories_schema(),
						'warnings'               => $this->warnings_schema(),
						'removed'                => $this->removed_schema(),
						'note'                   => array(
							'type'        => 'string',
							'description' => 'What a person should be told about this write that the rest of the answer does not say.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_create_pattern' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						// These annotations select the HTTP method: readonly is GET,
						// destructive and idempotent together are DELETE, anything else POST.
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Update an existing pattern.
	 */
	private function register_update_pattern() {
		$this->register(
			'pattern-builder/update-pattern',
			array(
				'label'               => __( 'Update a pattern', 'pattern-builder' ),
				'description'         => __( 'Replaces an existing pattern’s markup and metadata. Overwrites whatever is there, so read the pattern first if you mean to preserve part of it, and send the hash get-pattern gave you as expectedHash: if the pattern changed after you read it, because someone saved it in the editor or another agent updated it, nothing is written and the answer carries the current hash to read again from. To change part of a pattern, send edits instead of content: fragments of the markup get-pattern returned, each replaced in place, all or none. As with create-pattern, validate the markup before sending it, and with edits validate the result; the same checks as create-pattern refuse what PHP can see (malformed attribute JSON, contradictions, unregistered blocks, unresolved references, unfillable slots). Removing or renaming a slot that another pattern or a page still fills is refused, since each of them would go back to placeholder copy, unless dropSlots names it. The answer says whether the write changed anything. To rename a pattern, send its id and a title and nothing else: only the title changes, a theme pattern\'s file has that one line rewritten and is otherwise left byte for byte, and the pattern keeps its name, which is its address.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->write_schema( false ),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'pattern'                => array( 'type' => 'object' ),
						'changed'                => array(
							'type'        => 'boolean',
							'description' => 'False when the stored pattern is exactly what it was before this write, which usually means the change you meant did not happen.',
						),
						'editUrl'                => $this->edit_url_schema(),
						'addedCategories'        => $this->added_categories_schema(),
						'unregisteredCategories' => $this->unregistered_categories_schema(),
						'warnings'               => $this->warnings_schema(),
						'removed'                => $this->removed_schema(),
						'note'                   => array(
							'type'        => 'string',
							'description' => 'What a person should be told about this write that the rest of the answer does not say.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_update_pattern' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Copy a pattern a plugin registered into the theme.
	 */
	private function register_copy_plugin_pattern() {
		$this->register(
			'pattern-builder/copy-plugin-pattern',
			array(
				'label'               => __( 'Copy a plugin pattern', 'pattern-builder' ),
				'description'         => __( 'Copies a pattern a plugin registered into the active theme, together with every pattern it places, and points the copy\'s references at the copies. The plugin keeps its own; the copy is yours to edit with update-pattern and to upload. Use this rather than reading a plugin pattern and storing its markup with create-pattern: that would leave a page pattern pointing at the plugin\'s sections, which cannot be uploaded, and would record nothing about where it came from. Copying the same pattern twice answers with the copy already in the theme rather than making a second, so two pages that place the same section end up sharing one copy of it. The markup is the plugin\'s and is copied as it stands, so the checks create-pattern runs over markup you wrote are not run here.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'name'  => array(
							'type'        => 'string',
							'description' => 'The registered name of the pattern to copy, as list-patterns reports it for a plugin pattern (e.g. "twentig/hero").',
							'minLength'   => 1,
						),
						'title' => array(
							'type'        => 'string',
							'description' => 'A title for the copy. Defaults to the one the plugin registered. The patterns it places keep theirs.',
						),
					),
					'required'             => array( 'name' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'pattern'                => array( 'type' => 'object' ),
						'editUrl'                => $this->edit_url_schema(),
						'created'                => array(
							'type'        => 'boolean',
							'description' => 'False when the theme already carried a copy, which is the one returned.',
						),
						'copied'                 => array(
							'type'        => 'array',
							'description' => 'The patterns written, leaves first: the copy and any it places that were not already here.',
							'items'       => array( 'type' => 'string' ),
						),
						'categoriesLeft'         => array(
							'type'        => 'array',
							'description' => 'Categories of the copied pattern that are still only the plugin\'s, because their names are not ones a theme file can carry.',
							'items'       => array( 'type' => 'string' ),
						),
						'unresolved'             => array(
							'type'        => 'array',
							'description' => 'References nothing on this site answers to, left as they are. The plugin\'s own pattern renders them no better.',
							'items'       => array( 'type' => 'string' ),
						),
						'unregisteredCategories' => $this->unregistered_categories_schema(),
					),
				),
				'execute_callback'    => array( $this, 'execute_copy_plugin_pattern' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						// Copying the same pattern again answers with the copy already there.
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Copy a plugin pattern, and everything it places, into the theme.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_copy_plugin_pattern( $input ) {
		$name  = isset( $input['name'] ) ? (string) $input['name'] : '';
		$store = new Pattern_File_Store();

		$plugin_pattern = $store->find_plugin_pattern( $name );

		if ( null === $plugin_pattern ) {
			return new \WP_Error(
				'pb_plugin_pattern_not_found',
				sprintf(
					/* translators: %s: pattern identifier. */
					__( 'No plugin on this site registers a pattern named %s. list-patterns with source "plugin" reports the ones it does.', 'pattern-builder' ),
					$name
				),
				array( 'status' => 404 )
			);
		}

		$overrides = array();
		if ( isset( $input['title'] ) && '' !== trim( (string) $input['title'] ) ) {
			$overrides['title'] = (string) $input['title'];
		}

		$copied = $store->copy_plugin_pattern( $plugin_pattern, $overrides );

		if ( is_wp_error( $copied ) ) {
			return $copied;
		}

		$summary = $this->summarize( $copied['pattern'] );

		return $this->with_category_note(
			array(
				'pattern'        => $summary,
				'editUrl'        => Pattern_Builder_Admin::edit_url( $copied['pattern'] ),
				'created'        => $copied['created'],
				'copied'         => $copied['copied'],
				'unresolved'     => $copied['unresolved'],
				'categoriesLeft' => $copied['categoriesLeft'],
			),
			$summary
		);
	}

	/**
	 * The input that names one pattern.
	 *
	 * @return array
	 */
	private function pattern_id_schema() {
		return array(
			'type'        => array( 'string', 'integer' ),
			'description' => 'Namespaced pattern name, or a user pattern\'s post ID.',
			'minLength'   => 1,
		);
	}

	/**
	 * The schema of the link an answer carries to a pattern in the editor.
	 *
	 * @return array
	 */
	private function edit_url_schema() {
		return array(
			'type'        => 'string',
			'description' => 'Where the pattern opens in the editor, for someone signed in to this site. Give it to the person you are working for.',
		);
	}

	/**
	 * Delete a pattern.
	 */
	private function register_delete_pattern() {
		$this->register(
			'pattern-builder/delete-pattern',
			array(
				'label'               => __( 'Delete a pattern', 'pattern-builder' ),
				'description'         => __( 'Deletes a theme pattern\'s file from the active theme, or a user pattern from the database. It cannot be undone: a theme file is removed from disk and a user pattern is deleted, not moved to the Trash. Nothing that placed the pattern is rewritten, so every page, template and pattern that placed it shows nothing where it was. Two calls. The first, without confirmed, deletes nothing and answers with the pattern, its file, and every place that places it (instances, and their count as total): show that to the person you are working for. The second sends confirmed true, and, when total was not 0, expectedInstances with that total; if the pattern has come into use in more or fewer places since, nothing is deleted and the answer lists them again. Refused for a pattern a plugin registered, for a parent theme\'s pattern under a child theme, and where the host allows no file changes. Deleting a pattern that is already gone answers that no such pattern exists, and changes nothing. To change what a pattern is called, send update-pattern its id and a title instead.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                => $this->pattern_id_schema(),
						'confirmed'         => array(
							'type'        => 'boolean',
							'description' => 'True to delete. Without it nothing is deleted and the answer says what would be.',
						),
						'expectedInstances' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'The total the unconfirmed call answered with. Needed with confirmed when the pattern is placed anywhere: a pattern placed in a different number of places than this is not deleted.',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'deleted'   => array(
							'type'        => 'boolean',
							'description' => 'Whether this call deleted the pattern. False for a call without confirmed, which only reports.',
						),
						'pattern'   => array(
							'type'        => 'object',
							'description' => 'The pattern that was deleted, or that would be.',
						),
						'file'      => array(
							'type'        => 'string',
							'description' => 'A theme pattern\'s file, relative to the active theme. Absent for a user pattern.',
						),
						'instances' => array(
							'type'        => 'object',
							'description' => 'The places that place the pattern directly, each of which shows nothing once it is deleted.',
							'properties'  => array(
								'files'     => array(
									'type'        => 'array',
									'description' => 'Theme files: kind (pattern, template or template-part) and file, and theme for a parent theme\'s.',
									'items'       => array( 'type' => 'object' ),
								),
								'plugins'   => array(
									'type'        => 'array',
									'description' => 'Patterns a plugin registered: name and title.',
									'items'       => array( 'type' => 'object' ),
								),
								'posts'     => array(
									'type'        => 'array',
									'description' => 'The first ten posts and pages, drafts and trashed ones included: id, title, postType and status.',
									'items'       => array( 'type' => 'object' ),
								),
								'postTotal' => array(
									'type'        => 'integer',
									'description' => 'How many posts place it in all, named or not.',
								),
							),
						),
						'total'     => array(
							'type'        => 'integer',
							'description' => 'How many places place the pattern: the number to send back as expectedInstances.',
						),
						'note'      => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_delete_pattern' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						// Destructive and idempotent together make this a DELETE. A second
						// call finds no pattern and changes nothing more.
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Delete a pattern, once the caller has been told where it is placed and says to.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_delete_pattern( $input ) {
		$pattern = $this->find( isset( $input['id'] ) ? (string) $input['id'] : '' );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}

		$store     = new Pattern_File_Store();
		$deletable = $store->deletable( $pattern );
		if ( is_wp_error( $deletable ) ) {
			return $deletable;
		}

		$places = Pattern_Builder_References::places( Pattern_Builder_References::token_of( $pattern ) );
		$total  = Pattern_Builder_References::count_of( $places );
		$answer = array(
			'deleted'   => false,
			'pattern'   => $this->summarize( $pattern ),
			'instances' => Pattern_Builder_References::instances( $places ),
			'total'     => $total,
		);

		if ( 'theme' === $pattern->source ) {
			$path = $store->get_pattern_filepath( $pattern );
			if ( ! is_wp_error( $path ) ) {
				$answer['file'] = ltrim( str_replace( wp_normalize_path( get_stylesheet_directory() ), '', wp_normalize_path( $path ) ), '/' );
			}
		}

		$what = 'theme' === $pattern->source
			? __( 'its file is removed from the theme', 'pattern-builder' )
			: __( 'it is deleted from the database, not moved to the Trash', 'pattern-builder' );

		if ( ! isset( $input['confirmed'] ) || ! rest_sanitize_boolean( $input['confirmed'] ) ) {
			$answer['note'] = 0 === $total
				? sprintf(
					/* translators: %s: what deleting does to the pattern. */
					__( 'Nothing was deleted. Nothing places this pattern. Deleting it cannot be undone: %s. To delete it, call again with confirmed true.', 'pattern-builder' ),
					$what
				)
				: sprintf(
					/* translators: 1: how many places, 2: what deleting does to the pattern, 3: the same number. */
					_n(
						'Nothing was deleted. This pattern is placed in %1$d place, listed under instances, which will show nothing where it was. Deleting it cannot be undone: %2$s. Tell the person you are working for; to delete it anyway, call again with confirmed true and expectedInstances %3$d.',
						'Nothing was deleted. This pattern is placed in %1$d places, listed under instances, which will show nothing where it was. Deleting it cannot be undone: %2$s. Tell the person you are working for; to delete it anyway, call again with confirmed true and expectedInstances %3$d.',
						$total,
						'pattern-builder'
					),
					$total,
					$what,
					$total
				);

			return $answer;
		}

		if ( $total > 0 && ( ! isset( $input['expectedInstances'] ) || (int) $input['expectedInstances'] !== $total ) ) {
			return new \WP_Error(
				'pattern_builder_pattern_in_use',
				sprintf(
					/* translators: 1: how many places, 2: the same number. */
					_n(
						'This pattern is placed in %1$d place, which will show nothing once it is deleted, and this call did not say it knew. Nothing was deleted. The places are in this answer: tell the person you are working for, and to delete it anyway call again with confirmed true and expectedInstances %2$d.',
						'This pattern is placed in %1$d places, which will show nothing once it is deleted, and this call did not say it knew. Nothing was deleted. The places are in this answer: tell the person you are working for, and to delete it anyway call again with confirmed true and expectedInstances %2$d.',
						$total,
						'pattern-builder'
					),
					$total,
					$total
				),
				array(
					'status'    => 409,
					'instances' => $answer['instances'],
					'total'     => $total,
				)
			);
		}

		$deleted = $store->delete_pattern( $pattern, true );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		$answer['deleted'] = true;
		$answer['note']    = 0 === $total
			? __( 'Deleted. Nothing placed it.', 'pattern-builder' )
			: sprintf(
				/* translators: %d: how many places. */
				_n(
					'Deleted. The %d place listed under instances still names it and shows nothing there now; nothing in it was rewritten.',
					'Deleted. The %d places listed under instances still name it and show nothing there now; nothing in them was rewritten.',
					$total,
					'pattern-builder'
				),
				$total
			);

		return $answer;
	}

	/**
	 * Duplicate a pattern.
	 */
	private function register_duplicate_pattern() {
		$this->register(
			'pattern-builder/duplicate-pattern',
			array(
				'label'               => __( 'Duplicate a pattern', 'pattern-builder' ),
				'description'         => __( 'Makes a second pattern from one that exists: a theme pattern from a theme pattern, a user pattern from a user pattern. The copy carries the original\'s markup and settings under a name of its own (the original\'s with -copy, numbered when that is taken) and is titled "… (Copy)" unless you send a title. It is not tied to the original: nothing that places the original changes, and the copy is yours to change with update-pattern. Use it when two designs have to diverge; a pattern that only needs different words in one place wants a slot instead. A theme copy is written as every theme pattern is, so the answer\'s removed lists anything taken out for naming a row of this site\'s database. Refused for a pattern a plugin registered, which copy-plugin-pattern brings into the theme instead, and for a theme pattern whose file is a program of its own PHP. Each call makes another copy.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'    => $this->pattern_id_schema(),
						'title' => array(
							'type'        => 'string',
							'description' => 'A title for the copy. Defaults to the original\'s followed by "(Copy)".',
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'pattern'     => array(
							'type'        => 'object',
							'description' => 'The new pattern, with the hash update-pattern takes as expectedHash.',
						),
						'duplicateOf' => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'The id of the pattern it was made from.',
						),
						'editUrl'     => $this->edit_url_schema(),
						'removed'     => $this->removed_schema(),
					),
				),
				'execute_callback'    => array( $this, 'execute_duplicate_pattern' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Duplicate a pattern, keeping its kind.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_duplicate_pattern( $input ) {
		$pattern = $this->find( isset( $input['id'] ) ? (string) $input['id'] : '' );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}

		if ( 'plugin' === $pattern->source ) {
			return new \WP_Error(
				'pattern_builder_plugin_pattern_is_copied',
				sprintf(
					/* translators: 1: pattern name. */
					__( '%1$s is registered by a plugin, and a plugin\'s pattern is copied into the theme rather than duplicated. Call copy-plugin-pattern with name "%1$s": it brings the pattern and the patterns it places into the theme, as patterns of your own.', 'pattern-builder' ),
					(string) $pattern->name
				),
				array( 'status' => 400 )
			);
		}

		$removed = array();
		$copy    = ( new Pattern_File_Store() )->duplicate_pattern( $pattern, isset( $input['title'] ) ? (string) $input['title'] : '', $removed );

		if ( is_wp_error( $copy ) ) {
			return $copy;
		}

		$summary         = $this->summarize( $copy );
		$summary['hash'] = $this->pattern_hash( $copy );

		return $this->with_removed(
			array(
				'pattern'     => $summary,
				'duplicateOf' => $pattern->id,
				'editUrl'     => Pattern_Builder_Admin::edit_url( $copy ),
			),
			$removed
		);
	}

	/**
	 * Read a page's blocks.
	 */
	private function register_get_page_blocks() {
		$this->register(
			'pattern-builder/get-page-blocks',
			array(
				'label'               => __( 'Get a page\'s blocks', 'pattern-builder' ),
				'description'         => __( 'Returns the block markup of one post or page exactly as it is stored, a hash of it, and an outline of its top-level blocks. It changes nothing. This is the read create-pattern-from-page needs: copy the blocks to make a pattern from out of content, from a block\'s opening comment to a closing comment, and send the hash back as expectedHash. Read the markup here rather than from another tool: WordPress\'s own REST route writes block attributes out again as it answers, and a fragment copied from there may not match what the page holds. For any post type edited in the block editor that you may edit; a template or template part is read with get-template, and a pattern with get-pattern.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'postId' => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'The post or page: its ID, or its address on this site.',
							'minLength'   => 1,
						),
					),
					'required'             => array( 'postId' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post'    => array(
							'type'        => 'object',
							'description' => 'The page.',
							'properties'  => array(
								'id'      => array( 'type' => 'integer' ),
								'title'   => array( 'type' => 'string' ),
								'type'    => array( 'type' => 'string' ),
								'status'  => array(
									'type'        => 'string',
									'description' => 'The post\'s status. "publish" means this content is what visitors see.',
								),
								'editUrl' => array( 'type' => 'string' ),
								'viewUrl' => array( 'type' => 'string' ),
							),
						),
						'content' => array(
							'type'        => 'string',
							'description' => 'The page\'s block markup as stored.',
						),
						'hash'    => array(
							'type'        => 'string',
							'description' => 'A hash of that markup, to send to create-pattern-from-page as expectedHash.',
						),
						'blocks'  => array(
							'type'        => 'array',
							'description' => 'The page\'s top-level blocks in order, each with index, name, the start of its text as preview, and its length in bytes. Empty when the page has none, or when its block comments do not pair up, which note then says.',
							'items'       => array( 'type' => 'object' ),
						),
						'note'    => array(
							'type'        => 'string',
							'description' => 'Present when the blocks could not be listed.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_get_page_blocks' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Read a page's markup and outline its blocks.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_get_page_blocks( $input ) {
		$post = Pattern_Builder_Page_Blocks::post_for( isset( $input['postId'] ) ? $input['postId'] : '' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$content = (string) $post->post_content;
		$answer  = array(
			'post'    => $this->describe_post( $post ),
			'content' => $content,
			'hash'    => hash( 'sha256', $content ),
			'blocks'  => array(),
		);

		$outline = Pattern_Builder_Page_Blocks::outline( $content );
		if ( is_wp_error( $outline ) ) {
			$answer['note'] = __( 'The blocks could not be listed: a block comment in this markup is opened and never closed, or closed without being opened. The content is as stored. create-pattern-from-page will refuse this page until that is put right in the editor.', 'pattern-builder' );
		} else {
			$answer['blocks'] = $outline;
		}

		return $answer;
	}

	/**
	 * Make a theme pattern from blocks a page already has.
	 */
	private function register_create_pattern_from_page() {
		$write = $this->write_schema( true )['properties'];

		$this->register(
			'pattern-builder/create-pattern-from-page',
			array(
				'label'               => __( 'Create a theme pattern from blocks on a page', 'pattern-builder' ),
				'description'         => __( 'Makes a theme pattern out of blocks that are already on a post or page, as Create theme pattern does in the editor, and edits that page: for a synced pattern, which is the default, the blocks are replaced by one instance of the new pattern, so the page reads the same and the blocks now live in the theme. Read the page first with get-page-blocks, then send title and blocks: the exact markup of the blocks to take, copied from the content that read returned. It has to occur once in the page, and has to be whole blocks next to each other in one container, from a block\'s opening comment to a closing comment; a fragment that matches nothing (the page changed since you read it), matches twice, or cuts through a block is refused and nothing is changed. Everything is checked before anything is written: you must be allowed to edit that post; a post open in the editor, by anyone, is refused, since a save from that editor would undo the change; a block that is already a pattern, that cannot be reused, or that sits where a pattern cannot be placed is refused; and so is a site pattern (core/block) among the blocks, which a theme file cannot carry. The pattern is written as every theme pattern is, so images move into the theme and what names a row of this site\'s database is removed: an image\'s attachment ID, a navigation\'s menu, a query\'s category filter. When something removed decides what a block shows, the instance would not show what the blocks did, so a synced call is refused, naming what would go, unless allowChanges is true. This replaces live content when the page is published, so say what you are about to do first. The page\'s content from before is kept as a revision, named in the answer, which is how to undo it; the pattern stays in the theme until delete-pattern removes it. With synced false the page is left exactly as it is and the pattern is a starting point for other pages. Templates and template parts are not pages: use get-template and update-template. Whether the blocks are valid in the editor is not checked here, since only a browser can. The answer carries links to the pattern and the page in the editor: pass them on.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'postId'        => array(
							'type'        => array( 'string', 'integer' ),
							'description' => 'The post or page: its ID, or its address on this site. Any post type edited in the block editor.',
							'minLength'   => 1,
						),
						'blocks'        => array(
							'type'        => 'string',
							'description' => 'The block markup to make the pattern from, exactly as the page holds it: whole blocks next to each other, copied from the content get-page-blocks returned. Differences in whitespace are forgiven; nothing else is.',
							'minLength'   => 1,
						),
						'title'         => array(
							'type'        => 'string',
							'description' => 'The pattern\'s title. Its name is made from it, in the active theme\'s namespace, numbered when the theme already has that name.',
							'minLength'   => 1,
						),
						'synced'        => array(
							'type'        => 'boolean',
							'description' => 'Whether the pattern is synced. Defaults to true, which replaces the blocks on the page with one instance of the pattern. False leaves the page as it is.',
						),
						'allowChanges'  => array(
							'type'        => 'boolean',
							'description' => 'True to go ahead with a synced pattern although writing it into the theme removes something that decides what a block shows, so the page will not show what it did. Send it only after the refusal that names what would go, and after the person you are working for has agreed.',
						),
						'expectedHash'  => array(
							'type'        => 'string',
							'description' => 'The hash get-page-blocks returned. When the page\'s content no longer matches it, nothing is changed. Optional: blocks already has to match the page as it is now.',
						),
						'description'   => $write['description'],
						'categories'    => $write['categories'],
						'newCategories' => $write['newCategories'],
						'keywords'      => $write['keywords'],
					),
					'required'             => array( 'postId', 'title', 'blocks' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post'                   => array(
							'type'        => 'object',
							'description' => 'The page.',
							'properties'  => array(
								'id'               => array( 'type' => 'integer' ),
								'title'            => array( 'type' => 'string' ),
								'type'             => array( 'type' => 'string' ),
								'status'           => array(
									'type'        => 'string',
									'description' => 'The post\'s status. "publish" means the content visitors see is what was read, or changed.',
								),
								'editUrl'          => array( 'type' => 'string' ),
								'viewUrl'          => array( 'type' => 'string' ),
								'updated'          => array(
									'type'        => 'boolean',
									'description' => 'Whether this call changed the page\'s content.',
								),
								'previousRevision' => array(
									'type'        => array( 'integer', 'null' ),
									'description' => 'The revision that holds the page\'s content from before this call, to restore from the page\'s revisions. Null when the page was not changed, or when no revision holds that content; note says which.',
								),
							),
						),
						'pattern'                => array(
							'type'        => 'object',
							'description' => 'The new pattern, with the hash update-pattern takes as expectedHash.',
						),
						'editUrl'                => $this->edit_url_schema(),
						'replaced'               => array(
							'type'        => 'integer',
							'description' => 'How many blocks on the page, counted at the level they were selected, one instance of the pattern replaced. 0 for an unsynced pattern.',
						),
						'addedCategories'        => $this->added_categories_schema(),
						'unregisteredCategories' => $this->unregistered_categories_schema(),
						'warnings'               => $this->warnings_schema(),
						'removed'                => $this->removed_schema(),
						'note'                   => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_create_pattern_from_page' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						// It replaces content a visitor may be reading, which is what a client
						// should stop and ask a person about. Without idempotent it stays a POST.
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * A post as an answer names it.
	 *
	 * @param \WP_Post $post The post.
	 * @return array
	 */
	private function describe_post( $post ) {
		return array(
			'id'      => (int) $post->ID,
			'title'   => (string) $post->post_title,
			'type'    => (string) $post->post_type,
			'status'  => (string) $post->post_status,
			'editUrl' => (string) get_edit_post_link( $post->ID, 'raw' ),
			'viewUrl' => (string) get_permalink( $post ),
		);
	}

	/**
	 * Make a theme pattern from some of a page's blocks and put an instance of it where they
	 * were.
	 *
	 * Every refusal comes before the pattern's file is written, and the page is written
	 * last: a page that could not be updated leaves no pattern behind.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_create_pattern_from_page( $input ) {
		$post = Pattern_Builder_Page_Blocks::post_for( isset( $input['postId'] ) ? $input['postId'] : '' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$content = (string) $post->post_content;
		$hash    = hash( 'sha256', $content );
		$page    = $this->describe_post( $post ) + array(
			'updated'          => false,
			'previousRevision' => null,
		);

		if ( ! isset( $input['title'] ) || '' === trim( (string) $input['title'] ) ) {
			return new \WP_Error(
				'pattern_builder_missing_title',
				__( 'A pattern needs a title. Nothing was changed.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( isset( $input['expectedHash'] ) && '' !== (string) $input['expectedHash'] && ! hash_equals( $hash, (string) $input['expectedHash'] ) ) {
			return self::page_changed( $hash );
		}

		$selection = Pattern_Builder_Page_Blocks::select( $content, (string) $input['blocks'] );
		if ( is_wp_error( $selection ) ) {
			return $selection;
		}

		$placeable = Pattern_Builder_Page_Blocks::placeable( $selection, (string) $post->post_type );
		if ( is_wp_error( $placeable ) ) {
			return $placeable;
		}

		$synced = ! isset( $input['synced'] ) || rest_sanitize_boolean( $input['synced'] );

		if ( $synced ) {
			$editing = Pattern_Builder_Page_Blocks::open_in_editor_by( $post->ID );
			if ( $editing ) {
				return Pattern_Builder_Page_Blocks::open_in_editor_error( $editing );
			}

			// What the write into the theme will take out, asked before it does.
			$stripped = Pattern_Builder_Site_Data::strip( $selection['content'] );
			if ( is_wp_error( $stripped ) ) {
				return $stripped;
			}

			$lost = array_values( array_filter( $stripped['removed'], static fn( $entry ) => ! empty( $entry['changesDisplay'] ) ) );
			if ( $lost && ( ! isset( $input['allowChanges'] ) || ! rest_sanitize_boolean( $input['allowChanges'] ) ) ) {
				$report = Pattern_Builder_Site_Data::report( $lost );

				return new \WP_Error(
					'pb_page_would_change',
					trim(
						__( 'Nothing was changed. A theme pattern cannot carry what these blocks take from this site\'s database, so the instance that replaces them would not show what they show now.', 'pattern-builder' )
						. ' ' . implode( ' ', $report['messages'] ) . ' '
						. __( 'Tell the person you are working for. To go ahead anyway, call again with allowChanges true; to leave the page as it is and still make the pattern, call with synced false.', 'pattern-builder' )
					),
					array(
						'status'  => 409,
						'removed' => $report,
					)
				);
			}
		}

		$new_categories = $this->plan_new_categories( $input, 'theme' );
		if ( is_wp_error( $new_categories ) ) {
			return $new_categories;
		}

		$store   = new Pattern_File_Store();
		$created = $store->create_theme_pattern(
			(string) $input['title'],
			$selection['content'],
			$synced,
			array(
				'categories'  => isset( $input['categories'] ) ? array_map( 'sanitize_title', (array) $input['categories'] ) : array(),
				'description' => isset( $input['description'] ) ? (string) $input['description'] : '',
				'keywords'    => isset( $input['keywords'] ) ? array_map( 'sanitize_text_field', (array) $input['keywords'] ) : array(),
			)
		);

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$pattern = $created['pattern'];

		if ( $synced ) {
			$updated = $this->place_instance( $post, $content, $selection, $pattern );

			if ( is_wp_error( $updated ) ) {
				$deleted = $store->delete_theme_pattern( $pattern );
				$changed = 'pb_page_changed' === $updated->get_error_code();

				if ( $changed && ! is_wp_error( $deleted ) ) {
					return $updated;
				}

				if ( is_wp_error( $deleted ) ) {
					/* translators: 1: why the page could not be updated, 2: the pattern's name. */
					$message = __( 'The page could not be updated: %1$s The page was not changed by this call. The pattern %2$s had already been written and could not be removed again; delete it with delete-pattern.', 'pattern-builder' );
				} else {
					/* translators: 1: why the page could not be updated, 2: the pattern's name. */
					$message = __( 'The page could not be updated: %1$s The page is as it was, and the pattern %2$s, which had been written for it, has been removed again.', 'pattern-builder' );
				}

				return new \WP_Error(
					$changed ? 'pb_page_changed' : 'pb_page_not_updated',
					sprintf( $message, $updated->get_error_message(), (string) $pattern->name ),
					$changed ? $updated->get_error_data() : array( 'status' => 500 )
				);
			}

			$page['updated']          = true;
			$page['previousRevision'] = $updated;
		}

		$summary         = $this->summarize( $pattern );
		$summary['hash'] = $this->pattern_hash( $pattern );
		$count           = count( $selection['blocks'] );

		if ( ! $synced ) {
			$note = __( 'The pattern was created and the page was left exactly as it is, as WordPress leaves the blocks an unsynced pattern is made from.', 'pattern-builder' );
		} elseif ( null !== $page['previousRevision'] ) {
			$note = sprintf(
				/* translators: 1: how many blocks, 2: a revision's ID. */
				_n(
					'The pattern was created and %1$d block on the page was replaced by an instance of it. The page\'s content from before is revision %2$d: restoring it in the page\'s revisions undoes the change to the page, and delete-pattern removes the pattern.',
					'The pattern was created and %1$d blocks on the page were replaced by one instance of it. The page\'s content from before is revision %2$d: restoring it in the page\'s revisions undoes the change to the page, and delete-pattern removes the pattern.',
					$count,
					'pattern-builder'
				),
				$count,
				$page['previousRevision']
			);
		} else {
			$note = sprintf(
				/* translators: 1: how many blocks, 2: why no revision holds the content from before. */
				_n(
					'The pattern was created and %1$d block on the page was replaced by an instance of it. %2$s The pattern\'s own content is what the blocks were.',
					'The pattern was created and %1$d blocks on the page were replaced by one instance of it. %2$s The pattern\'s own content is what the blocks were.',
					$count,
					'pattern-builder'
				),
				$count,
				wp_revisions_enabled( $post )
					? __( 'This site keeps too few revisions of a post for the one holding the page\'s content from before to have been kept, so that content is gone.', 'pattern-builder' )
					: __( 'This post keeps no revisions, so the page\'s content from before is not kept.', 'pattern-builder' )
			);
		}

		if ( $synced && 'publish' === $post->post_status ) {
			$note .= ' ' . __( 'The page is published, so this changed live content.', 'pattern-builder' );
		}

		$categorized = $this->add_new_categories( $new_categories );
		if ( isset( $categorized['note'] ) ) {
			$note .= ' ' . $categorized['note'];
			unset( $categorized['note'] );
		}

		$answer = array(
			'pattern'  => $summary,
			'editUrl'  => Pattern_Builder_Admin::edit_url( $pattern ),
			'post'     => $page,
			'replaced' => $synced ? $count : 0,
			'note'     => $note,
		) + $categorized;

		return $this->with_removed(
			$this->with_category_note( $this->with_warnings( $answer, $this->description_warnings( $pattern->description ) ), $summary ),
			$created['removed']
		);
	}

	/**
	 * The refusal for a page that is not what was read.
	 *
	 * @param string $current The hash of the page's content as it is now.
	 * @return \WP_Error
	 */
	private static function page_changed( $current ) {
		return new \WP_Error(
			'pb_page_changed',
			__( 'The page has changed since it was read, so nothing was changed. Read it again with get-page-blocks, and copy the blocks from what is there now.', 'pattern-builder' ),
			array(
				'status'      => 409,
				'currentHash' => $current,
			)
		);
	}

	/**
	 * Replace the selected blocks of a post with an instance of a pattern, keeping the
	 * content from before as a revision.
	 *
	 * The post is read again just before it is written. The theme write that comes between
	 * the match and this takes time, and a save made meanwhile would otherwise be written
	 * over with markup built from what the post held before it.
	 *
	 * @param \WP_Post         $post The post, as read.
	 * @param string           $content Its markup, as read.
	 * @param array            $selection What Pattern_Builder_Page_Blocks::select() answered.
	 * @param Abstract_Pattern $pattern The pattern taking the blocks' place.
	 * @return int|null|\WP_Error The revision holding the content from before, or null when
	 * none does; `pb_page_changed` when the post is no longer what was read; or why the
	 * save failed, an exception thrown during it included.
	 */
	private function place_instance( $post, $content, $selection, $pattern ) {
		$markup = Pattern_Builder_Page_Blocks::with_instance( $content, $selection, (string) $pattern->name );

		try {
			$revision = Pattern_Builder_Page_Blocks::keep_revision( $post );

			clean_post_cache( $post->ID );
			$now = (string) get_post_field( 'post_content', $post->ID, 'raw' );
			if ( $now !== $content ) {
				return self::page_changed( hash( 'sha256', $now ) );
			}

			// Every byte but the instance's comment is what the post already stored: a caller
			// without unfiltered_html must not have the whole page filtered as the price of it.
			$updated = Pattern_Builder_References::unfiltered(
				static function () use ( $post, $markup ) {
					return wp_update_post(
						// wp_update_post() takes slashed data, and block attributes are full of backslashes.
						wp_slash(
							array(
								'ID'           => $post->ID,
								'post_content' => $markup,
							)
						),
						true
					);
				}
			);
		} catch ( \Throwable $thrown ) {
			return new \WP_Error( 'pb_page_not_updated', __( 'Saving the post stopped with an error.', 'pattern-builder' ) );
		}

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		if ( ! $updated ) {
			return new \WP_Error( 'pb_page_not_updated', __( 'WordPress did not save the post.', 'pattern-builder' ) );
		}

		// A limit on how many revisions are kept can have dropped it again.
		return $revision && get_post( $revision ) ? $revision : null;
	}

	/**
	 * The input both writes accept.
	 *
	 * @param bool $creating Whether this is the create schema.
	 * @return array
	 */
	private function write_schema( $creating ) {
		$properties = array(
			'title'              => array(
				'type'        => 'string',
				'description' => $creating ? 'Human-readable pattern title.' : 'Human-readable pattern title. Sent with id and nothing else to write, it renames the pattern and changes nothing else.',
				'minLength'   => 1,
			),
			'content'            => array(
				'type'        => 'string',
				'description' => 'The pattern\'s block markup, complete and already validated.',
				'minLength'   => 1,
			),
			'source'             => array(
				'type'        => 'string',
				'enum'        => array( 'theme', 'user' ),
				'description' => 'Where to store it: "theme" writes a PHP file into the active theme, "user" creates a reusable block. Defaults to theme.',
			),
			'name'               => array(
				'type'        => 'string',
				'description' => 'Namespaced slug for a theme pattern, e.g. "my-theme/hero". Derived from the title when omitted.',
			),
			'description'        => array(
				'type'        => 'string',
				'description' => 'One sentence, about 12 to 30 words: what the pattern is for, then roughly what is in it, e.g. "Home page hero with the site header over a full-width photograph, a headline, a short sentence and two buttons." Name its parts in a word or two each. Shown in the inserter and searched by list-patterns. Leave out what opening the pattern shows: slot names, slugs, a list of what it depends on, how it stacks on a narrow screen, what each section of a page holds. Leave out colours and fonts, which belong to the site, and words that describe every pattern.',
			),
			'categories'         => array(
				'type'        => 'array',
				'description' => 'Pattern category slugs, from the categories list-patterns reports. A slug nothing registers files the pattern under Uncategorized; add a category with newCategories instead.',
				'items'       => array( 'type' => 'string' ),
			),
			'newCategories'      => array(
				'type'        => 'array',
				'description' => 'Pattern categories to add to the active theme before the pattern is stored, for when none that list-patterns reports fits. Each is a name (the slug) and a label (the words the inserter shows). They are declared in inc/pattern-categories.php in the theme, which its functions.php loads, so they stay registered with this plugin gone. The pattern is filed under them as well as under categories. Theme patterns only; a name already registered is left as it is.',
				'items'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'name'  => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'label' => array(
							'type'      => 'string',
							'minLength' => 1,
						),
					),
					'required'             => array( 'name', 'label' ),
					'additionalProperties' => false,
				),
			),
			'keywords'           => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'synced'             => array(
				'type'        => 'boolean',
				'description' => 'Whether the pattern is synced. Defaults to false for either source: a theme pattern gets no Synced header, a user pattern is marked unsynced. A synced pattern is the one a core/pattern reference keeps pointing at, so a design pattern whose slots pages fill should be synced.',
			),
			'blockTypes'         => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Blocks this pattern is offered for. ["core/post-content"] makes it a starting layout for new content; a block\'s own name offers it when that block is inserted still empty.',
			),
			'postTypes'          => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Post types this pattern is offered for when new content is created, e.g. ["page"]. Takes effect alongside blockTypes ["core/post-content"].',
			),
			'templateTypes'      => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Template types this pattern is offered for, e.g. ["front-page"]. A whole-template pattern usually pairs this with inserter false.',
			),
			'inserter'           => array(
				'type'        => 'boolean',
				'description' => 'Whether the pattern appears in the block inserter. Defaults to true; a whole template is noise there, so template patterns set it false.',
			),
			'viewportWidth'      => array(
				'type'        => 'integer',
				'description' => 'Preview width in pixels.',
			),
			'additionalMetadata' => array(
				'type'        => 'string',
				'description' => 'Lines to keep in the pattern file\'s header comment that are not headers, such as the @package/@subpackage/@since block a theme carries. Theme patterns only; omit it and an existing pattern keeps what its file already has.',
			),
		);

		if ( $creating ) {
			return array(
				'type'                 => 'object',
				'properties'           => $properties,
				'required'             => array( 'title', 'content' ),
				'additionalProperties' => false,
				'default'              => array(),
			);
		}

		$properties['id']           = array(
			'type'        => array( 'string', 'integer' ),
			'description' => 'Namespaced pattern name, or a user pattern\'s post ID.',
			'minLength'   => 1,
		);
		$properties['expectedHash'] = array(
			'type'        => 'string',
			'description' => 'The hash get-pattern returned for the version you read. When the pattern no longer matches it, nothing is written. Optional with content, required with edits; without it a change made after your read is overwritten without a word.',
		);
		$properties['edits']        = array(
			'type'        => 'array',
			'description' => 'Change part of the stored markup instead of sending all of it as content: each edit replaces old with new, in order, on one copy of the markup get-pattern returned. Each old must match exactly once unless replaceAll is set; a fragment that matches nothing, or more than once, refuses the whole write and nothing is stored. Send content or edits, never both, and send expectedHash with edits, since a fragment only means something against the version it was cut from.',
			'items'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'old'        => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'new'        => array( 'type' => 'string' ),
					'replaceAll' => array( 'type' => 'boolean' ),
				),
				'required'             => array( 'old', 'new' ),
				'additionalProperties' => false,
			),
		);

		$properties['dropSlots'] = array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => 'Slots this update removes even though other places fill them. Without this, removing or renaming a slot a page fills is refused, since every such page would go back to the placeholder copy; list-pattern-usage shows who fills what. The answer reports the places that revert.',
		);

		// Content or edits, never both: the ability checks which, since the schema cannot say it.
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array( 'id' ),
			'additionalProperties' => false,
			'default'              => array(),
		);
	}

	/**
	 * Create a pattern from finished markup.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_create_pattern( $input ) {
		$source = isset( $input['source'] ) ? (string) $input['source'] : 'theme';
		$self   = '';
		if ( 'theme' === $source ) {
			$self = Pattern_File_Store::namespaced_name(
				isset( $input['name'] ) && '' !== $input['name'] ? (string) $input['name'] : sanitize_title( (string) $input['title'] )
			);
		}

		$checked = Pattern_Builder_Markup_Checks::check( (string) $input['content'], $self );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$new_categories = $this->plan_new_categories( $input, $source );
		if ( is_wp_error( $new_categories ) ) {
			return $new_categories;
		}

		if ( 'user' === $source ) {
			// wp_insert_post() takes slashed data, and block attributes are full of backslashes.
			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'wp_block',
						'post_status'  => 'publish',
						'post_title'   => (string) $input['title'],
						'post_content' => (string) $input['content'],
						'post_excerpt' => isset( $input['description'] ) ? (string) $input['description'] : '',
					)
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}

			$this->write_user_pattern_meta( $post_id, $input );

			$stored          = Abstract_Pattern::from_post( get_post( $post_id ) );
			$summary         = $this->summarize( $stored );
			$summary['hash'] = $this->pattern_hash( $stored );

			$answer = array(
				'pattern' => $summary,
				'editUrl' => Pattern_Builder_Admin::edit_url( $stored ),
			);

			return $this->with_category_note( $this->with_warnings( $answer, array_merge( $this->description_warnings( $stored->description ), Pattern_Builder_Composition_Checks::warnings( $stored->content ) ) ), $summary );
		}

		$pattern = new Abstract_Pattern( $this->pattern_args( $input ) );
		$store   = new Pattern_File_Store();
		$removed = array();
		$result  = $store->update_theme_pattern( $pattern, array(), $removed );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$categorized     = $this->add_new_categories( $new_categories );
		$summary         = $this->summarize( $result );
		$summary['hash'] = $this->pattern_hash( $result );

		$answer = array(
			'pattern' => $summary,
			'editUrl' => Pattern_Builder_Admin::edit_url( $result ),
		) + $categorized;

		return $this->with_removed( $this->with_category_note( $this->with_warnings( $answer, array_merge( $this->description_warnings( $result->description ), Pattern_Builder_Composition_Checks::warnings( $result->content ) ) ), $summary ), $removed );
	}

	/**
	 * Replace an existing pattern.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_update_pattern( $input ) {
		$existing = $this->find( (string) $input['id'] );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		if ( 'plugin' === $existing->source ) {
			return new \WP_Error(
				'pb_pattern_is_read_only',
				sprintf(
					/* translators: %s: pattern identifier. */
					__( '%s is registered by a plugin, which owns it: it lives in the block pattern registry, with no file or row here to write. Use Copy to theme on it, on the Plugin tab in Appearance → Pattern Builder or, on WordPress 7.2 and later, on its row in the Site Editor’s Patterns list — that brings it, and the patterns it places, into the theme as patterns of your own — and update that copy instead.', 'pattern-builder' ),
					(string) $existing->name
				),
				array( 'status' => 409 )
			);
		}

		// A user pattern is a post, and may be someone else's.
		if ( 'user' === $existing->source && ! current_user_can( 'edit_post', (int) $existing->id ) ) {
			return new \WP_Error(
				'insufficient_permissions',
				__( 'You do not have permission to edit this pattern. Nothing was changed.', 'pattern-builder' ),
				array( 'status' => 403 )
			);
		}

		$before = $this->pattern_hash( $existing );
		if ( isset( $input['expectedHash'] ) && '' !== (string) $input['expectedHash'] && ! hash_equals( $before, (string) $input['expectedHash'] ) ) {
			return new \WP_Error(
				'pb_pattern_changed',
				__( 'This pattern has changed since the version you read, so nothing was written. Read it again with get-pattern, make your change on what is there now, and send that hash as expectedHash.', 'pattern-builder' ),
				array(
					'status'      => 409,
					'currentHash' => $before,
				)
			);
		}

		if ( $this->is_rename( $input ) ) {
			return $this->rename( $existing, $input, $before );
		}

		$content = $this->content_to_write( $input, $existing );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$input['content'] = $content;

		$checked = Pattern_Builder_Markup_Checks::check(
			(string) $input['content'],
			'theme' === $existing->source ? (string) $existing->name : ''
		);
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$reverted = $this->slots_still_filled( $existing, (string) $input['content'], $input );
		if ( is_wp_error( $reverted ) ) {
			return $reverted;
		}

		$new_categories = $this->plan_new_categories( $input, (string) $existing->source, $existing );
		if ( is_wp_error( $new_categories ) ) {
			return $new_categories;
		}

		if ( 'user' === $existing->source ) {
			// wp_update_post() takes slashed data, as wp_insert_post() does.
			$post_id = wp_update_post(
				wp_slash(
					array(
						'ID'           => (int) $existing->id,
						'post_title'   => isset( $input['title'] ) ? (string) $input['title'] : $existing->title,
						'post_content' => (string) $input['content'],
						'post_excerpt' => isset( $input['description'] ) ? (string) $input['description'] : $existing->description,
					)
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}

			$this->write_user_pattern_meta( $post_id, $input, $existing );

			return $this->updated( Abstract_Pattern::from_post( get_post( $post_id ) ), $existing, $input, $before, $reverted );
		}

		$args         = $this->pattern_args( $input, $existing );
		$args['name'] = $existing->name;

		$pattern = new Abstract_Pattern( $args );
		$store   = new Pattern_File_Store();
		$removed = array();
		$result  = $store->update_theme_pattern( $pattern, array(), $removed );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->with_removed( $this->updated( $result, $existing, $input, $before, $reverted, $this->add_new_categories( $new_categories ) ), $removed );
	}

	/**
	 * Whether an update is a rename: a title, and nothing else to write.
	 *
	 * @param array $input Ability input.
	 * @return bool
	 */
	private function is_rename( $input ) {
		$sent = array_diff( array_keys( $input ), array( 'id', 'expectedHash' ) );

		if ( isset( $input['edits'] ) && ! $input['edits'] ) {
			$sent = array_diff( $sent, array( 'edits' ) );
		}

		return array( 'title' ) === array_values( $sent ) && '' !== trim( (string) $input['title'] );
	}

	/**
	 * Rename a pattern: its title changes and nothing else does. A theme pattern's file has
	 * its `Title:` line rewritten where it is, so its markup is not rendered and written
	 * again, which is what lets a file with localized strings, or one that is a program,
	 * be renamed. A user pattern's row is saved with a new title and the markup it had. A
	 * pattern's name and a user pattern's post ID are its address, and stay.
	 *
	 * @param Abstract_Pattern $existing The pattern as it is.
	 * @param array            $input Ability input.
	 * @param string           $before The hash it has now.
	 * @return array|\WP_Error
	 */
	private function rename( $existing, $input, $before ) {
		if ( 'user' === $existing->source ) {
			// The title is this caller's and is filtered as theirs. The markup is not theirs
			// to have filtered: the save writes the whole row, and would otherwise put the
			// content it found there through the filters again.
			$title   = Pattern_Builder_References::filters_saves() ? wp_kses( (string) $input['title'], 'title_save_pre' ) : (string) $input['title'];
			$post_id = Pattern_Builder_References::unfiltered(
				static function () use ( $existing, $title ) {
					return wp_update_post(
						wp_slash(
							array(
								'ID'         => (int) $existing->id,
								'post_title' => $title,
							)
						),
						true
					);
				}
			);

			if ( is_wp_error( $post_id ) ) {
				return $post_id;
			}

			return $this->updated( Abstract_Pattern::from_post( get_post( $post_id ) ), $existing, $input, $before );
		}

		$pattern        = clone $existing;
		$pattern->title = (string) $input['title'];
		$result         = ( new Pattern_File_Store() )->update_theme_pattern( $pattern, array( 'title_only' => 'strict' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->updated( $result, $existing, $input, $before );
	}

	/**
	 * The places that fill a slot this update removes.
	 *
	 * A page fills a pattern's slots by name, so a slot removed or renamed here sends every
	 * reference that filled it back to the pattern's own words, with no error anywhere. The
	 * check on a reference's content keys only runs when the referencing markup is written, so
	 * this is the same check from the other side. A caller that means it lists the slots in
	 * dropSlots, and the answer reports what reverts.
	 *
	 * @param Abstract_Pattern $existing The pattern being updated.
	 * @param string           $content The markup about to be stored.
	 * @param array            $input Ability input.
	 * @return array|\WP_Error The places that will revert, or the refusal.
	 */
	private function slots_still_filled( $existing, $content, $input ) {
		$before  = Pattern_Builder_Markup_Checks::slot_names( (string) $existing->content );
		$after   = Pattern_Builder_Markup_Checks::slot_names( $content );
		$removed = array_values( array_diff( $before, $after ) );
		if ( ! $removed ) {
			return array();
		}

		$usage  = Pattern_Builder_Usage::of( $existing, PHP_INT_MAX );
		$filled = array();
		foreach ( $usage['places'] as $place ) {
			$keys = empty( $place['fills'] ) ? array() : array_values( array_intersect( $place['fills'], $removed ) );
			if ( $keys ) {
				$filled[] = array(
					'kind'  => $place['kind'],
					'id'    => $place['id'],
					'title' => $place['title'],
					'keys'  => $keys,
				);
			}
		}
		if ( ! $filled ) {
			return array();
		}

		$allowed    = isset( $input['dropSlots'] ) ? array_map( 'strval', (array) $input['dropSlots'] ) : array();
		$keys       = array_values( array_unique( array_merge( ...array_column( $filled, 'keys' ) ) ) );
		$unapproved = array_values( array_diff( $keys, $allowed ) );
		if ( ! $unapproved ) {
			return $filled;
		}

		$where = array();
		foreach ( array_slice( $filled, 0, 5 ) as $place ) {
			$where[] = sprintf( '%s (%s %s: %s)', $place['title'], $place['kind'], $place['id'], implode( ', ', $place['keys'] ) );
		}
		if ( count( $filled ) > 5 ) {
			/* translators: %d: how many more places. */
			$where[] = sprintf( __( 'and %d more', 'pattern-builder' ), count( $filled ) - 5 );
		}

		$added   = array_values( array_diff( $after, $before ) );
		$message = sprintf(
			/* translators: 1: slot names, 2: the places that fill them. */
			__( 'This change removes slots that other places still fill: %1$s. Each of these would go back to this pattern\'s own words, with no error anywhere: %2$s. Nothing was written. Keep the slot names, or change the keys where they are filled first, or list the slots in dropSlots to go ahead anyway.', 'pattern-builder' ),
			implode( ', ', $unapproved ),
			implode( '; ', $where )
		);
		if ( $added ) {
			$message .= ' ' . sprintf(
				/* translators: %s: slot names. */
				__( 'This change also adds %s: if a slot was renamed, that is a removal plus an addition, and the places that fill the old name will not fill the new one.', 'pattern-builder' ),
				implode( ', ', $added )
			);
		}

		return new \WP_Error(
			'pb_slots_still_filled',
			$message,
			array(
				'status'  => 409,
				'removed' => $unapproved,
				'added'   => $added,
				'places'  => $filled,
			)
		);
	}

	/**
	 * The markup an update stores: the content it was sent, or the stored markup with its edits
	 * applied.
	 *
	 * @param array            $input Ability input.
	 * @param Abstract_Pattern $existing The pattern being updated.
	 * @return string|\WP_Error
	 */
	private function content_to_write( $input, $existing ) {
		$has_content = isset( $input['content'] ) && '' !== (string) $input['content'];
		$has_edits   = ! empty( $input['edits'] );

		if ( $has_content && $has_edits ) {
			return new \WP_Error(
				'pb_content_and_edits',
				__( 'Send the whole markup as content or change part of it with edits, not both: nothing was written.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $has_content && ! $has_edits ) {
			return new \WP_Error(
				'pb_nothing_to_write',
				__( 'An update needs the markup to store: the whole of it as content, or edits to the markup get-pattern returned. The one update that needs neither is a rename, which sends id and title and nothing else to write.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( $has_content ) {
			return (string) $input['content'];
		}

		if ( ! isset( $input['expectedHash'] ) || '' === (string) $input['expectedHash'] ) {
			return new \WP_Error(
				'pb_edits_need_a_hash',
				__( 'Edits need expectedHash, the hash get-pattern returned with the markup they were cut from: a fragment only means something against that version. Nothing was written.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		return self::apply_edits( (string) $existing->content, (array) $input['edits'] );
	}

	/**
	 * Apply fragment edits to markup, in order and all or none.
	 *
	 * Each `old` must match exactly once unless `replaceAll` is set. An exact match is tried
	 * first; failing that, one that ignores differences in whitespace, since an agent copying a
	 * fragment out of formatted markup rarely keeps its indentation. A fragment that matches
	 * nothing, or more than once, refuses every edit, and the error says which one and where.
	 *
	 * @param string $markup The stored markup.
	 * @param array  $edits List of { old, new, replaceAll }.
	 * @return string|\WP_Error The edited markup.
	 */
	public static function apply_edits( $markup, $edits ) {
		foreach ( array_values( $edits ) as $index => $edit ) {
			$old = isset( $edit['old'] ) ? (string) $edit['old'] : '';
			$new = isset( $edit['new'] ) ? (string) $edit['new'] : '';
			$all = isset( $edit['replaceAll'] ) && rest_sanitize_boolean( $edit['replaceAll'] );

			if ( '' === $old ) {
				return self::edit_error(
					$index,
					/* translators: %d: the edit's position in the list, counting from 0. */
					sprintf( __( 'Edit %d has no old fragment to find, so nothing was written.', 'pattern-builder' ), $index )
				);
			}

			$matches = self::fragment_matches( $markup, $old );

			if ( is_wp_error( $matches ) ) {
				return $matches;
			}

			if ( ! $matches ) {
				return self::edit_error(
					$index,
					/* translators: %d: the edit's position in the list, counting from 0. */
					sprintf( __( 'Edit %d matches nothing in the stored markup, even ignoring whitespace, so nothing was written. Copy the fragment from what get-pattern returns now.', 'pattern-builder' ), $index )
				);
			}

			if ( count( $matches ) > 1 && ! $all ) {
				$lines = array();
				foreach ( $matches as $match ) {
					$lines[] = substr_count( substr( $markup, 0, $match[0] ), "\n" ) + 1;
				}

				return self::edit_error(
					$index,
					/* translators: 1: the edit's position, counting from 0, 2: line numbers. */
					sprintf( __( 'Edit %1$d matches more than once (lines %2$s), so nothing was written. Make the fragment long enough to match one place, or set replaceAll.', 'pattern-builder' ), $index, implode( ', ', array_unique( $lines ) ) ),
					array_values( array_unique( $lines ) )
				);
			}

			// Replace from the end, so the earlier offsets stay true.
			foreach ( array_reverse( $matches ) as $match ) {
				$markup = substr_replace( $markup, $new, $match[0], $match[1] );
			}
		}

		return $markup;
	}

	/**
	 * Where a fragment occurs: exactly, or failing that with any run of whitespace standing for
	 * any other.
	 *
	 * The second search is made on copies of both texts with each run of whitespace written
	 * as one space, and its matches carried back to where they are in the markup. A pattern
	 * built from the fragment would stop compiling at a few tens of kilobytes.
	 *
	 * @param string $markup Markup to search.
	 * @param string $fragment What to find.
	 * @param bool   $overlapping Whether a match may begin inside the one before it, which
	 * is what tells a caller that must find one place that there are two.
	 * @return array|\WP_Error List of [ offset, length ]; or `pb_fragment_not_searched` when
	 * the markup could not be searched, which is not the same as finding nothing.
	 */
	public static function fragment_matches( $markup, $fragment, $overlapping = false ) {
		$markup   = (string) $markup;
		$fragment = (string) $fragment;

		if ( '' === $fragment ) {
			return array();
		}

		$matches = array();
		$length  = strlen( $fragment );
		$offset  = strpos( $markup, $fragment );
		while ( false !== $offset ) {
			$matches[] = array( $offset, $length );
			$offset    = strpos( $markup, $fragment, $offset + ( $overlapping ? 1 : $length ) );
		}
		if ( $matches ) {
			return $matches;
		}

		$wanted = preg_split( '/\s+/', $fragment, -1, PREG_SPLIT_NO_EMPTY );
		$words  = preg_split( '/\s+/', $markup, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );

		if ( ! is_array( $wanted ) || ! is_array( $words ) ) {
			return new \WP_Error(
				'pb_fragment_not_searched',
				__( 'The markup could not be searched for that fragment, so nothing was changed. This says nothing about whether the fragment is there: send it exactly as it was read, whitespace included.', 'pattern-builder' ),
				array( 'status' => 500 )
			);
		}

		if ( ! $wanted || ! $words ) {
			return array();
		}

		// Where each word starts in the copy, beside where it starts in the markup.
		$starts = array();
		$flat   = '';
		foreach ( $words as $word ) {
			$starts[] = strlen( $flat );
			$flat    .= $word[0] . ' ';
		}

		$needle = implode( ' ', $wanted );
		$length = strlen( $needle );
		$last   = count( $starts ) - 1;
		$place  = static function ( $position ) use ( $starts, $words, $last ) {
			$low  = 0;
			$high = $last;
			while ( $low < $high ) {
				$middle = intdiv( $low + $high + 1, 2 );
				if ( $starts[ $middle ] <= $position ) {
					$low = $middle;
				} else {
					$high = $middle - 1;
				}
			}

			return $words[ $low ][1] + ( $position - $starts[ $low ] );
		};

		$offset = strpos( $flat, $needle );
		while ( false !== $offset ) {
			$from      = $place( $offset );
			$matches[] = array( $from, $place( $offset + $length - 1 ) + 1 - $from );
			$offset    = strpos( $flat, $needle, $offset + ( $overlapping ? 1 : $length ) );
		}

		return $matches;
	}

	/**
	 * A refused edit, naming which one.
	 *
	 * @param int    $index The edit's position in the list.
	 * @param string $message What went wrong, already naming the edit.
	 * @param int[]  $lines Line numbers the fragment matched, when it matched more than once.
	 * @return \WP_Error
	 */
	private static function edit_error( $index, $message, $lines = array() ) {
		$data = array(
			'status' => 400,
			'edit'   => $index,
		);
		if ( $lines ) {
			$data['lines'] = $lines;
		}

		return new \WP_Error( 'pb_edit_refused', $message, $data );
	}

	/**
	 * The answer to an update: the pattern as it is now stored, its new hash, whether the write
	 * changed anything at all, and the places whose slots it sent back to placeholder copy.
	 *
	 * @param Abstract_Pattern $stored The pattern as re-read after the write.
	 * @param Abstract_Pattern $existing The pattern as it was before the write.
	 * @param array            $input Ability input.
	 * @param string           $before The hash it had before the write.
	 * @param array            $reverted Places that filled a slot dropSlots let go.
	 * @param array            $categorized What add_new_categories() answered.
	 * @return array
	 */
	private function updated( $stored, $existing, $input, $before, $reverted = array(), $categorized = array() ) {
		$summary         = $this->summarize( $stored );
		$summary['hash'] = $this->pattern_hash( $stored );

		$answer = array(
			'pattern' => $summary,
			'changed' => $before !== $summary['hash'],
			'editUrl' => Pattern_Builder_Admin::edit_url( $stored ),
		) + $categorized;
		if ( $reverted ) {
			$answer['reverted'] = $reverted;
		}

		// Only a description this write set is judged: an edit is no occasion to re-judge
		// prose its author never wrote. Markup that moved under an unchanged description is
		// worth a look either way.
		$warnings = isset( $input['description'] ) ? $this->description_warnings( $stored->description ) : array();
		if ( (string) $stored->content !== (string) $existing->content && '' !== trim( (string) $stored->description ) && (string) $stored->description === (string) $existing->description ) {
			$warnings[] = array(
				'code'    => 'description_unchanged',
				'message' => __( 'The markup changed and the description did not. Check it still says what the pattern is for and roughly what is in it.', 'pattern-builder' ),
			);
		}

		// Markup this write left alone is not this write's to judge.
		if ( (string) $stored->content !== (string) $existing->content ) {
			$warnings = array_merge( $warnings, Pattern_Builder_Composition_Checks::warnings( $stored->content ) );
		}

		return $this->with_category_note( $this->with_warnings( $answer, $warnings ), $summary );
	}

	/**
	 * What is wrong with a description as something to choose a pattern by. Warnings, never
	 * refusals: a quick pattern still saves.
	 *
	 * @param string $description The stored description.
	 * @return array List of { code, message }.
	 */
	private function description_warnings( $description ) {
		$description = trim( (string) $description );
		$shape       = __( 'Write one sentence: what the pattern is for, then roughly what is in it, such as "Site header with the logo and main menu, in light text for placing over a photograph."', 'pattern-builder' );

		if ( '' === $description ) {
			return array(
				array(
					'code'    => 'description_missing',
					'message' => __( 'No description: an agent reading a list, or a person searching the inserter, has only the title to go on.', 'pattern-builder' ) . ' ' . $shape,
				),
			);
		}

		$warnings = array();
		$words    = count( preg_split( '/\s+/u', $description, -1, PREG_SPLIT_NO_EMPTY ) );
		if ( $words < self::DESCRIPTION_MIN_WORDS ) {
			$warnings[] = array(
				'code'    => 'description_short',
				'message' => sprintf(
					/* translators: %d: word count. */
					__( 'The description is %d words, which is rarely enough to tell two patterns apart.', 'pattern-builder' ),
					$words
				) . ' ' . $shape,
			);
		}

		// A full stop, question or exclamation mark with more text after it ends a sentence.
		$sentences = 1 + preg_match_all( '/[.!?]["\x{201D}\x{2019})]*\s+\S/u', $description );
		if ( $words > self::DESCRIPTION_MAX_WORDS || $sentences > 1 ) {
			$warnings[] = array(
				'code'    => 'description_long',
				'message' => sprintf(
					/* translators: 1: word count, 2: sentence count. */
					_n( 'The description is %1$d words in %2$d sentence.', 'The description is %1$d words in %2$d sentences.', $sentences, 'pattern-builder' ),
					$words,
					$sentences
				) . ' ' . __( 'Someone choosing from a list needs to know which pattern this is, not how it is built: leave slot names, slugs, dependencies and how it stacks to the pattern itself.', 'pattern-builder' ) . ' ' . $shape,
			);
		}

		$empty = array();
		foreach ( self::EMPTY_WORDS as $word ) {
			if ( preg_match( '/\b' . preg_quote( $word, '/' ) . '\b/i', $description ) ) {
				$empty[] = $word;
			}
		}
		if ( $empty ) {
			$warnings[] = array(
				'code'    => 'description_says_nothing',
				'message' => sprintf(
					/* translators: %s: the words, comma separated. */
					__( 'The description uses words that describe every pattern (%s), so they help nobody choose this one. Say what is actually in it instead.', 'pattern-builder' ),
					implode( ', ', $empty )
				),
			);
		}

		return $warnings;
	}

	/**
	 * Add what a write into the theme removed to its answer, when it removed anything.
	 *
	 * @param array   $answer The answer.
	 * @param array[] $removed What Pattern_File_Store::update_theme_pattern() reported.
	 * @return array
	 */
	private function with_removed( $answer, $removed ) {
		if ( is_array( $answer ) && $removed ) {
			$answer['removed'] = Pattern_Builder_Site_Data::report( $removed );
		}

		return $answer;
	}

	/**
	 * The schema of what a write into the theme took out of the markup.
	 *
	 * @return array
	 */
	private function removed_schema() {
		return array(
			'type'        => 'object',
			'description' => 'Present when the write into the theme took something out of the markup because it named a row of this site’s database, which a theme file cannot carry to another site. The pattern in this answer is the pattern as stored, without them.',
			'properties'  => array(
				'attributes' => array(
					'type'        => 'array',
					'description' => 'Each attribute removed, or each address left pointing at this site.',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'block'          => array( 'type' => 'string' ),
							'attribute'      => array( 'type' => 'string' ),
							'changesDisplay' => array(
								'type'        => 'boolean',
								'description' => 'True when the block can show something else without it: a menu, a filter on a list, a chosen user.',
							),
							'siteUrl'        => array(
								'type'        => 'string',
								'description' => 'An address on this site that is still in the markup, because it could not be moved into the theme or turned into a call.',
							),
						),
					),
				),
				'messages'   => array(
					'type'        => 'array',
					'description' => 'A sentence for each thing worth telling the person: what can show something else now, and what still points at this site.',
					'items'       => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Add warnings to a write's answer, when there are any.
	 *
	 * @param array $answer The answer.
	 * @param array $warnings List of { code, message }.
	 * @return array
	 */
	private function with_warnings( $answer, $warnings ) {
		if ( $warnings ) {
			$answer['warnings'] = $warnings;
		}

		return $answer;
	}

	/**
	 * The output schema both writes share for warnings.
	 *
	 * @return array
	 */
	private function warnings_schema() {
		return array(
			'type'        => 'array',
			'description' => 'Things worth fixing that did not stop the write, each with a code and a message: a description missing, too short, made of words that describe every pattern, or left unchanged while the markup moved; and markup that will not lay out as written, such as a flex or grid container whose children cannot size and so render as a vertical stack.',
			'items'       => array( 'type' => 'object' ),
		);
	}

	/**
	 * A fingerprint of everything update-pattern replaces: the markup and every header or
	 * field it writes. A caller pins an update to the version it read with this, so a change
	 * someone else made in between is refused rather than silently overwritten.
	 *
	 * @param Abstract_Pattern $pattern The pattern as stored.
	 * @return string
	 */
	private function pattern_hash( $pattern ) {
		$fields            = $this->summarize( $pattern );
		$fields['content'] = (string) $pattern->content;

		return hash( 'sha256', (string) wp_json_encode( $fields ) );
	}

	/**
	 * Adding a token is how a pattern's design ends up in the design system rather than
	 * hard-coded into its markup.
	 */
	private function register_add_design_tokens() {
		$this->register(
			'pattern-builder/add-design-tokens',
			array(
				'label'               => __( 'Add design tokens', 'pattern-builder' ),
				'description'         => sprintf(
					/* translators: 1: the color roles, comma separated, 2: the font sizes, comma separated. */
					__( 'Adds colors, gradients, spacing sizes, font sizes and font families to this site\'s design system, so a pattern can reference them by slug instead of hard-coding values. Writes to the active theme\'s theme.json, or to the site\'s Global Styles. A slug this site already defines is left alone and reported as skipped — this never overwrites an existing token. A color\'s slug names the job it does, never its hue, and must be one of these roles: %1$s. A font size is one of %2$s, and no others. Anything else is refused. A heading\'s size is not a font size: set it on styles.elements.h1 to h6 with set-global-styles. Call get-design-system first to see what exists.', 'pattern-builder' ),
					implode( ', ', self::color_roles() ),
					implode( ', ', self::FONT_SIZE_LADDER )
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'tokens'      => array(
							'type'        => 'array',
							'description' => 'The tokens to add.',
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'type'  => array(
										'type'        => 'string',
										'enum'        => array( 'color', 'gradient', 'spacing', 'fontSize', 'fontFamily' ),
										'description' => 'Which part of the design system this belongs to.',
									),
									'slug'  => array(
										'type'        => 'string',
										'description' => 'The slug a pattern references it by, e.g. "accent" for var:preset|color|accent. A color slug is a role and a font size slug one of x-small, small, medium, large, x-large.',
									),
									'name'  => array(
										'type'        => 'string',
										'description' => 'The human-readable label shown in the editor. For a color, name the role ("Surface Muted"), not the hue, since a style variation can repaint it.',
									),
									'value' => array(
										'type'        => 'string',
										'description' => 'The value: a CSS color, a gradient, a length, or a font-family stack. Font files are never carried — a fontFamily is a stack of names only.',
									),
								),
								'required'             => array( 'type', 'slug', 'value' ),
								'additionalProperties' => false,
							),
						),
						'destination' => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'user' ),
							'description' => '"theme" writes the active theme\'s theme.json, so the tokens travel with the theme and are versioned with it; "user" writes Global Styles, which stays in this site\'s database and is revertable in the editor. Defaults to "theme".',
						),
					),
					'required'             => array( 'tokens' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'written'     => array(
							'type'        => 'object',
							'description' => 'The slugs added, by token type.',
						),
						'skipped'     => array(
							'type'        => 'array',
							'description' => 'Tokens this site already defines, which were left as they are.',
							'items'       => array( 'type' => 'object' ),
						),
						'destination' => array( 'type' => 'string' ),
						'warnings'    => array(
							'type'        => 'array',
							'description' => 'Tokens written that are worth a second look, each with a code and a message: a font size out of order with the sizes either side of it.',
							'items'       => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_add_design_tokens' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Write the tokens this site does not already define.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_add_design_tokens( $input ) {
		$tokens      = isset( $input['tokens'] ) ? (array) $input['tokens'] : array();
		$destination = ( isset( $input['destination'] ) && 'user' === $input['destination'] ) ? 'user' : 'theme';
		$known       = array_keys( Pattern_Builder_Cloud_Tokens::types() );

		if ( ! $tokens ) {
			return new \WP_Error(
				'pb_no_tokens',
				__( 'No tokens to add.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		$normalized = array();
		foreach ( $tokens as $token ) {
			$token = (array) $token;
			$type  = isset( $token['type'] ) ? (string) $token['type'] : '';
			$slug  = isset( $token['slug'] ) ? sanitize_title( (string) $token['slug'] ) : '';

			if ( ! in_array( $type, $known, true ) ) {
				return new \WP_Error(
					'pb_bad_token_type',
					sprintf(
						/* translators: 1: the type given, 2: the accepted types. */
						__( '"%1$s" is not a design token type. Use one of: %2$s.', 'pattern-builder' ),
						$type,
						implode( ', ', $known )
					),
					array( 'status' => 400 )
				);
			}

			if ( '' === $slug ) {
				return new \WP_Error(
					'pb_bad_token_slug',
					__( 'Every token needs a slug of lower-case letters, digits and hyphens — it is the name a pattern references it by.', 'pattern-builder' ),
					array( 'status' => 400 )
				);
			}

			$off_vocabulary = $this->off_vocabulary( $type, $slug );
			if ( $off_vocabulary ) {
				return $off_vocabulary;
			}

			$normalized[] = array(
				'type'  => $type,
				'slug'  => $slug,
				'name'  => isset( $token['name'] ) && '' !== trim( (string) $token['name'] )
					? sanitize_text_field( (string) $token['name'] )
					: ucwords( str_replace( '-', ' ', $slug ) ),
				'value' => isset( $token['value'] ) ? (string) $token['value'] : '',
			);
		}
		$missing_keys = array();
		foreach ( Pattern_Builder_Cloud_Tokens::missing( $normalized ) as $token ) {
			$missing_keys[] = $token['type'] . '|' . $token['slug'];
		}

		$skipped = array();
		foreach ( $normalized as $token ) {
			if ( ! in_array( $token['type'] . '|' . $token['slug'], $missing_keys, true ) ) {
				$skipped[] = array(
					'type' => $token['type'],
					'slug' => $token['slug'],
				);
			}
		}

		$adding = array();
		foreach ( $normalized as $token ) {
			if ( in_array( $token['type'] . '|' . $token['slug'], $missing_keys, true ) ) {
				$adding[] = $token;
			}
		}
		$warnings = $this->font_size_order_warnings( $adding );

		$written = Pattern_Builder_Cloud_Tokens::apply( $normalized, $destination );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return $this->with_warnings(
			array(
				// Nothing written is an empty map, which would encode as a list and break the
				// object the output schema promises a client.
				'written'     => $written ? $written : new \stdClass(),
				'skipped'     => $skipped,
				'destination' => $destination,
			),
			$warnings
		);
	}

	/**
	 * The jobs a color can do, grouped by what they are for.
	 *
	 * @return array Group label => role slugs.
	 */
	private static function color_role_groups() {
		return array(
			__( 'Page and panels', 'pattern-builder' )   => array( 'base', 'surface', 'surface-muted', 'surface-strong', 'surface-inverse' ),
			__( 'Text', 'pattern-builder' )              => array( 'contrast', 'text-muted', 'text-subtle', 'text-inverse' ),
			__( 'On a filled color', 'pattern-builder' ) => array( 'on-primary', 'on-secondary', 'on-accent' ),
			__( 'Action', 'pattern-builder' )            => array( 'primary', 'primary-hover', 'secondary', 'secondary-hover', 'tertiary' ),
			__( 'Emphasis', 'pattern-builder' )          => array( 'accent', 'accent-strong', 'accent-muted' ),
			__( 'Lines', 'pattern-builder' )             => array( 'hairline', 'hairline-strong' ),
			__( 'Feedback', 'pattern-builder' )          => array( 'success', 'warning', 'error', 'info' ),
			__( 'Effects', 'pattern-builder' )           => array( 'overlay', 'highlight' ),
		);
	}

	/**
	 * Every slug a color added here may have.
	 *
	 * @return string[]
	 */
	public static function color_roles() {
		return array_merge( ...array_values( self::color_role_groups() ) );
	}

	/**
	 * Why a color or font size slug is not one this design system uses, or null when it is.
	 *
	 * @param string $type Token type.
	 * @param string $slug Normalized slug.
	 * @return \WP_Error|null
	 */
	private function off_vocabulary( $type, $slug ) {
		if ( 'fontSize' === $type && ! in_array( $slug, self::FONT_SIZE_LADDER, true ) ) {
			$message = sprintf(
				/* translators: 1: the slug given, 2: the font sizes, comma separated. */
				__( '"%1$s" is not a font size this design system uses. There are five, and no others: %2$s. Use the one nearest the size you measured; if one of the five is missing and your size falls between its neighbors, add that one.', 'pattern-builder' ),
				$slug,
				implode( ', ', self::FONT_SIZE_LADDER )
			);
			if ( preg_match( '/(^|-)(h[1-6]|heading|headline|display|title)(-|$)/', $slug ) ) {
				$message .= ' ' . __( 'A heading\'s size is not a font size: set it on styles.elements.h1 to h6 with set-global-styles, and leave the heading blocks without a fontSize so they take it from there.', 'pattern-builder' );
			}

			return new \WP_Error( 'pb_font_size_off_ladder', $message, array( 'status' => 400 ) );
		}

		if ( 'color' === $type && ! in_array( $slug, self::color_roles(), true ) ) {
			$groups = array();
			foreach ( self::color_role_groups() as $label => $roles ) {
				$groups[] = $label . ': ' . implode( ', ', $roles );
			}
			$message = sprintf(
				/* translators: 1: the slug given, 2: the roles, by group. */
				__( '"%1$s" does not name a role. A color slug says what the color does on the page, never what hue it is, so a style variation can repaint it and a pattern means the same thing on every site. Map the color to the job it does and use that role: %2$s.', 'pattern-builder' ),
				$slug,
				implode( '; ', $groups )
			);
			if ( isset( self::COLOR_ROLE_SUGGESTIONS[ $slug ] ) ) {
				$message .= ' ' . sprintf(
					/* translators: 1: the slug given, 2: the role it most likely meant. */
					__( '"%1$s" is most likely %2$s.', 'pattern-builder' ),
					$slug,
					self::COLOR_ROLE_SUGGESTIONS[ $slug ]
				);
			}

			return new \WP_Error( 'pb_color_not_a_role', $message, array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Font sizes being added that are not larger than every smaller step and smaller than
	 * every larger one.
	 *
	 * @param array $tokens The tokens being written.
	 * @return array List of { code, message }.
	 */
	private function font_size_order_warnings( $tokens ) {
		$sizes = array();
		foreach ( self::FONT_SIZE_LADDER as $step ) {
			$preset         = Pattern_Builder_Cloud_Tokens::find_preset( 'fontSize', $step );
			$sizes[ $step ] = isset( $preset['size'] ) && is_string( $preset['size'] ) ? $preset['size'] : '';
		}
		$added = array();
		foreach ( $tokens as $token ) {
			if ( 'fontSize' === $token['type'] ) {
				$sizes[ $token['slug'] ] = $token['value'];
				$added[]                 = $token['slug'];
			}
		}

		$warnings = array();
		foreach ( $added as $step ) {
			$rank = array_search( $step, self::FONT_SIZE_LADDER, true );
			$px   = self::length_in_px( $sizes[ $step ] );

			foreach ( self::FONT_SIZE_LADDER as $other_rank => $other ) {
				$other_px = $other === $step ? null : self::length_in_px( $sizes[ $other ] );
				if ( null === $px || null === $other_px ) {
					continue;
				}

				if ( $other_rank < $rank && $other_px >= $px ) {
					/* translators: 1: a font size, 2: its value, 3: another font size, 4: its value. */
					$message = __( 'The %1$s font size is %2$s, which is not larger than %3$s (%4$s). The sizes run smallest to largest, so a pattern asking for the larger one gets the smaller. Check the value, or which size it belongs on.', 'pattern-builder' );
				} elseif ( $other_rank > $rank && $other_px <= $px ) {
					/* translators: 1: a font size, 2: its value, 3: another font size, 4: its value. */
					$message = __( 'The %1$s font size is %2$s, which is not smaller than %3$s (%4$s). The sizes run smallest to largest, so a pattern asking for the smaller one gets the larger. Check the value, or which size it belongs on.', 'pattern-builder' );
				} else {
					continue;
				}

				$warnings[] = array(
					'code'    => 'font_size_out_of_order',
					'message' => sprintf( $message, $step, $sizes[ $step ], $other, $sizes[ $other ] ),
				);
				break;
			}
		}

		return $warnings;
	}

	/**
	 * A plain length in pixels, at the browser's default 16px root, or null for anything a
	 * comparison cannot read, such as a clamp().
	 *
	 * @param string $value A CSS length.
	 * @return float|null
	 */
	private static function length_in_px( $value ) {
		if ( ! preg_match( '/^\s*(\d*\.?\d+)(px|rem|em)\s*$/', (string) $value, $match ) ) {
			return null;
		}

		return 'px' === $match[2] ? (float) $match[1] : (float) $match[1] * 16;
	}

	/**
	 * How to send bytes, in a shape an agent can act on without being told twice.
	 *
	 * @return array
	 */
	private function upload_instructions() {
		return array(
			'note'      => __( 'To add a JPEG, PNG, WebP, AVIF or GIF, POST the file to this route. Abilities cannot carry binary, and this route takes the bytes as the request body — so the file goes straight from disk to the site and never has to be read into your context or base64-encoded.', 'pattern-builder' ),
			'route'     => rest_url( Pattern_Builder_Assets::REST_NAMESPACE . '/assets' ),
			'method'    => 'POST',
			'headers'   => array(
				'Content-Disposition' => 'attachment; filename="hero.webp"',
				'Content-Type'        => __( 'the file\'s own mime type, e.g. image/webp', 'pattern-builder' ),
			),
			'query'     => array(
				'destination' => __( '"theme" (default) writes the active theme\'s assets/images; "media" adds a media library attachment.', 'pattern-builder' ),
				'alt'         => __( 'Alternative text. Recorded on a media library attachment.', 'pattern-builder' ),
			),
			'example'   => 'curl -u "$WP_USER:$WP_APP_PASSWORD" '
				. '-H \'Content-Disposition: attachment; filename="hero.webp"\' '
				. '-H \'Content-Type: image/webp\' '
				. '--data-binary @hero.webp '
				. '"' . rest_url( Pattern_Builder_Assets::REST_NAMESPACE . '/assets' ) . '?destination=theme"',
			'returns'   => __( 'The stored file, with a "reference" holding exactly what to put in the pattern markup — a PHP template tag for a theme asset, a URL for a media library one.', 'pattern-builder' ),
			'limits'    => sprintf(
				/* translators: 1: the longest edge kept, 2: the server's upload limit. */
				__( 'Images over %1$dpx on the longest edge are resized down to it. The server accepts uploads up to %2$s.', 'pattern-builder' ),
				(int) apply_filters( 'pattern_builder_max_asset_dimension', Pattern_Builder_Assets::MAX_DIMENSION ),
				size_format( wp_max_upload_size() )
			),
			'multipart' => __( 'A multipart form works too — the first file field is taken, whatever it is named.', 'pattern-builder' ),
		);
	}

	/**
	 * Set the styles a pattern inherits.
	 */
	private function register_set_global_styles() {
		$this->register(
			'pattern-builder/set-global-styles',
			array(
				'label'               => __( 'Set global styles', 'pattern-builder' ),
				'description'         => __( 'Sets this site\'s global styles — the root typography, colors and spacing, the styling of elements such as headings, links and buttons, and per-block styles. This is what every block looks like before any pattern says otherwise, so it changes the whole site at once, including pages you have not seen: unlike add-design-tokens, which only ever adds, this replaces whatever is already set at each property it names. Properties it does not name are left alone. Writes the active theme\'s theme.json by default, or Global Styles. Call get-design-system first and set only what is not already covered. Raw CSS (a "css" property) is refused.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'styles'      => array(
							'type'        => 'object',
							'description' => 'A theme.json "styles" subtree — for example { "typography": { "fontSize": "var:preset|font-size|medium" }, "elements": { "heading": { "typography": { "fontFamily": "var:preset|font-family|fraunces" } }, "link": { "color": { "text": "var:preset|color|primary" } } } }. Merged property by property, so naming one thing does not clear the rest. Reference presets as var:preset|{type}|{slug} rather than hard-coding a value.',
						),
						'destination' => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'user' ),
							'description' => '"theme" (default) writes the active theme\'s theme.json, so the styles travel with the theme and are versioned with it; "user" writes Global Styles, which stays in this site\'s database and can be reverted in the editor.',
						),
					),
					'required'             => array( 'styles' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'written'     => array(
							'type'        => 'array',
							'description' => 'The style paths that were set.',
							'items'       => array( 'type' => 'string' ),
						),
						'skipped'     => array(
							'type'        => 'array',
							'description' => 'Paths WordPress does not recognise as styles, which were dropped rather than written.',
							'items'       => array( 'type' => 'string' ),
						),
						'destination' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_set_global_styles' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Set the widths a constrained layout measures against.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_set_layout( $input ) {
		$destination = ( isset( $input['destination'] ) && 'user' === $input['destination'] ) ? 'user' : 'theme';
		$layout      = array();
		$written     = array();

		foreach ( array( 'contentSize', 'wideSize' ) as $key ) {
			if ( ! isset( $input[ $key ] ) || '' === $input[ $key ] ) {
				continue;
			}

			$value = Pattern_Builder_Cloud_Tokens::sanitize_value( 'spacing', $input[ $key ] );
			if ( false === $value ) {
				return new \WP_Error(
					'pb_layout_value',
					sprintf(
						/* translators: 1: setting name, 2: the value given. */
						__( '%1$s must be a plain CSS length such as "46rem" or a clamp() of them; "%2$s" is not one.', 'pattern-builder' ),
						$key,
						(string) $input[ $key ]
					),
					array( 'status' => 400 )
				);
			}

			$layout[ $key ] = $value;
			$written[]      = 'layout.' . $key;
		}

		$root_padding = null;
		if ( isset( $input['useRootPaddingAwareAlignments'] ) ) {
			$root_padding = rest_sanitize_boolean( $input['useRootPaddingAwareAlignments'] );
			$written[]    = 'useRootPaddingAwareAlignments';
		}

		if ( ! $written ) {
			return new \WP_Error(
				'pb_layout_empty',
				__( 'Nothing to set: give contentSize, wideSize or useRootPaddingAwareAlignments.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}
		$applied = array();

		$result = Pattern_Builder_Theme_Json::edit(
			$destination,
			function ( $config ) use ( $layout, $root_padding, &$applied ) {
				if ( ! isset( $config['settings'] ) || ! is_array( $config['settings'] ) ) {
					$config['settings'] = array();
				}

				if ( $layout ) {
					$existing                     = isset( $config['settings']['layout'] ) && is_array( $config['settings']['layout'] ) ? $config['settings']['layout'] : array();
					$config['settings']['layout'] = array_merge( $existing, $layout );
				}

				if ( null !== $root_padding ) {
					$config['settings']['useRootPaddingAwareAlignments'] = $root_padding;
				}

				$applied = array_merge(
					isset( $config['settings']['layout'] ) ? $config['settings']['layout'] : array(),
					array( 'useRootPaddingAwareAlignments' => ! empty( $config['settings']['useRootPaddingAwareAlignments'] ) )
				);

				return $config;
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'written'     => $written,
			'layout'      => $applied,
			'destination' => $destination,
		);
	}

	/**
	 * Merge the given styles into the destination.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_set_global_styles( $input ) {
		$styles      = isset( $input['styles'] ) && is_array( $input['styles'] ) ? $input['styles'] : array();
		$destination = ( isset( $input['destination'] ) && 'user' === $input['destination'] ) ? 'user' : 'theme';

		return Pattern_Builder_Theme_Styles::apply( $styles, $destination );
	}

	/**
	 * Register the ability that sets the widths a constrained layout measures against.
	 */
	private function register_set_layout() {
		$this->register(
			'pattern-builder/set-layout',
			array(
				'label'               => __( 'Set the layout widths', 'pattern-builder' ),
				'description'         => __( 'Sets settings.layout — the content width a constrained block caps its children at, and the wider width an "alignwide" block gets — plus whether the root padding is applied in a way that lets a full-width block still escape it. These are settings rather than styles or presets, so neither add-design-tokens nor set-global-styles can reach them, and a pattern whose bands do not match the site\'s measure has to restate the width on every band instead. Replaces the values it names and leaves the rest; call get-design-system first to see what they are now. Writes the active theme\'s theme.json by default.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'contentSize'                   => array(
							'type'        => 'string',
							'description' => 'The width a constrained layout caps ordinary children at, as a CSS length — for example "46rem" or "clamp(20rem, 60vw, 50rem)". This is the measure body copy is set to.',
						),
						'wideSize'                      => array(
							'type'        => 'string',
							'description' => 'The width an "alignwide" child gets, as a CSS length — for example "80rem". Usually wider than contentSize.',
						),
						'useRootPaddingAwareAlignments' => array(
							'type'        => 'boolean',
							'description' => 'When true, the root padding moves off the body and onto the blocks that honour it, so a full-width band still reaches the edges of the window instead of being inset by it. Turn this on before setting a root padding in set-global-styles, or every alignfull band will be inset.',
						),
						'destination'                   => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'user' ),
							'description' => '"theme" (default) writes the active theme\'s theme.json, so the layout travels with the theme; "user" writes Global Styles, which stays in this site\'s database.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'written'     => array(
							'type'        => 'array',
							'description' => 'The settings that were set.',
							'items'       => array( 'type' => 'string' ),
						),
						'layout'      => array(
							'type'        => 'object',
							'description' => 'The layout as it now stands.',
						),
						'destination' => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_set_layout' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Add a named look a pattern applies with a class.
	 */
	private function register_add_block_style_variation() {
		$this->register(
			'pattern-builder/add-block-style-variation',
			array(
				'label'               => __( 'Add a block style variation', 'pattern-builder' ),
				'description'         => __( 'Registers a named block style — a second kind of button, a card treatment, an inset quote — that a pattern applies by putting the returned class on a block. Use this instead of setting the same attributes on every block: the styling lives in one place, the editor offers it by name, and it applies only where the class is, so it changes nothing else on the site. Writes a theme.json partial into the active theme\'s styles directory, which is what registers a variation without PHP. Call get-design-system first: its blockStyles lists what is already here, and reusing one of WordPress\'s own (is-style-outline and the like) beats defining a new one. This is the one writer that accepts literal CSS, in styles.css and in styles.blocks.{block}.css and nowhere else, because a variation\'s selector is a class the pattern\'s own markup carries: a sequence of declarations and then nested rules anchored on "&", as in: position: relative; isolation: isolate; &::before { content: ""; position: absolute; inset: 0; z-index: -1; } — which is what expresses a pseudo-element, a hover state or a rule for markup the block renders itself, such as an image\'s img. Each css styles one block, with "&" standing for it: styles.css the block the class is on, styles.blocks.{block}.css that kind of block inside it. Neither reaches into another block; the blocks inside a variation are styled through styles.blocks, not by a selector. It goes through a safe-subset check that names what it refuses: no url() or any function outside a fixed list, no @media or other at-rule, no comments, no "<" anywhere, no comma, "+" or "~" in a selector, no backslash outside a quoted string, and a declaration must come before the first nested rule. A partial can carry style properties, elements and inner blocks but not a block state: WordPress reads it as a whole-theme styles tree, so from WordPress 7.0 a button variation\'s :hover goes in theme.json under styles.blocks.core/button.variations.{slug} through set-global-styles once the variation exists, and before 7.0, where theme.json has no block states, it goes in this variation\'s css as "&:hover { … }". The answer says which when a state was given.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'slug'        => array(
							'type'        => 'string',
							'description' => 'The name, which the class is built from: "button-secondary" gives class "is-style-button-secondary".',
						),
						'blockTypes'  => array(
							'type'        => 'array',
							'description' => 'The blocks this applies to, e.g. ["core/button"]. At least one — WordPress skips a variation that names none.',
							'items'       => array( 'type' => 'string' ),
						),
						'styles'      => array(
							'type'        => 'object',
							'description' => 'A theme.json "styles" subtree for this variation — for example { "color": { "background": "var:preset|color|accent" }, "border": { "radius": "999px" } }. Reference presets rather than hard-coding values. May also carry a "css" string of literal CSS — declarations, then nested rules anchored on "&" — at its top level, for the block the variation is applied to, and in each styles.blocks.{block} entry, for that kind of block inside it: the pseudo-elements, states and markup the block renders itself (an image\'s img) that the style properties cannot express. Neither styles a block nested in its own; a "css" anywhere else is refused, and so is anything outside the safe subset, with the rule and the offending fragment named.',
						),
						'title'       => array(
							'type'        => 'string',
							'description' => 'The label shown in the editor\'s style picker. Derived from the slug when omitted.',
						),
						'description' => array(
							'type'        => 'string',
							'description' => 'What the variation is for.',
						),
					),
					'required'             => array( 'slug', 'blockTypes', 'styles' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'slug'       => array( 'type' => 'string' ),
						'title'      => array( 'type' => 'string' ),
						'class'      => array(
							'type'        => 'string',
							'description' => 'The class to put on the block. This is what a pattern carries.',
						),
						'blockTypes' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'path'       => array(
							'type'        => 'string',
							'description' => 'The partial written, relative to the theme.',
						),
						'written'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'skipped'    => array(
							'type'        => 'array',
							'description' => 'Style paths WordPress does not recognise in a partial, which were dropped. A block state such as ":hover" lands here, with the note saying where it belongs.',
							'items'       => array( 'type' => 'string' ),
						),
						'note'       => array(
							'type'        => 'string',
							'description' => 'Present when a block state was given: where it goes instead, since a partial cannot hold one. From WordPress 7.0 that is the set-global-styles call that sets it; before that, this variation\'s own css.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_add_block_style_variation' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Write the variation into the theme.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_add_block_style_variation( $input ) {
		return Pattern_Builder_Block_Style_Variations::add(
			array(
				'slug'        => isset( $input['slug'] ) ? $input['slug'] : '',
				'blockTypes'  => isset( $input['blockTypes'] ) ? $input['blockTypes'] : array(),
				'styles'      => isset( $input['styles'] ) ? $input['styles'] : array(),
				'title'       => isset( $input['title'] ) ? $input['title'] : '',
				'description' => isset( $input['description'] ) ? $input['description'] : '',
			)
		);
	}

	/**
	 * What this site already has to illustrate a pattern with.
	 */
	private function register_find_media() {
		$this->register(
			'pattern-builder/find-media',
			array(
				'label'               => __( 'Find media', 'pattern-builder' ),
				'description'         => __( 'Lists the images this site can already illustrate a pattern with: media library attachments, and the files in the active theme\'s assets/images directory. Each result carries the exact reference to put in pattern markup. Call this before adding an image — the site usually already has one — and read the "upload" block in the answer for how to add a file that it does not.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'search'   => array(
							'type'        => 'string',
							'description' => 'Match against title, filename and alt text.',
						),
						'type'     => array(
							'type'        => 'string',
							'description' => 'A mime type or prefix, e.g. "image" (default) or "image/webp". "any" for everything in the media library.',
						),
						'source'   => array(
							'type'        => 'string',
							'enum'        => array( 'all', 'media', 'theme' ),
							'description' => 'Where to look. Defaults to both.',
						),
						'per_page' => array(
							'type'        => 'integer',
							'description' => 'How many media library items to return. Defaults to 20.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'media'  => array(
							'type'        => 'array',
							'description' => 'Media library attachments.',
							'items'       => array( 'type' => 'object' ),
						),
						'theme'  => array(
							'type'        => 'array',
							'description' => 'Files in the theme\'s assets/images directory.',
							'items'       => array( 'type' => 'object' ),
						),
						'upload' => array(
							'type'        => 'object',
							'description' => 'How to add a file this site does not have.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_find_media' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * List the site's images.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public function execute_find_media( $input = array() ) {
		$found = Pattern_Builder_Assets::find(
			array(
				'search'   => isset( $input['search'] ) ? (string) $input['search'] : '',
				'type'     => isset( $input['type'] ) ? (string) $input['type'] : 'image',
				'source'   => isset( $input['source'] ) ? (string) $input['source'] : 'all',
				'per_page' => isset( $input['per_page'] ) ? (int) $input['per_page'] : 20,
			)
		);

		$found['upload'] = $this->upload_instructions();

		return $found;
	}

	/**
	 * Add an image a pattern needs, in the two forms that fit in JSON.
	 */
	private function register_add_asset() {
		$this->register(
			'pattern-builder/add-asset',
			array(
				'label'               => __( 'Add an asset', 'pattern-builder' ),
				'description'         => __( 'Stores an image for a pattern to reference, either as SVG markup you supply or by fetching a URL, and answers with the exact reference to put in the pattern. Writes to the active theme\'s assets/images, or to the media library. A JPEG, PNG, WebP or AVIF you hold as a file cannot travel through an ability — POST it to /pattern-builder/v1/assets instead, with the bytes as the request body and a Content-Disposition header naming the file; call find-media for the full instructions and an example.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'svg'         => array(
							'type'        => 'string',
							'description' => 'SVG markup. Scripts, external references and event handlers are stripped.',
						),
						'url'         => array(
							'type'        => 'string',
							'description' => 'A URL for this site to fetch. Use for an image already published somewhere.',
						),
						'filename'    => array(
							'type'        => 'string',
							'description' => 'The filename to store under. Required with "svg"; taken from the URL otherwise.',
						),
						'destination' => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'media' ),
							'description' => '"theme" (default) writes the active theme\'s assets/images, so the file travels with the theme — which is what a theme pattern needs. "media" adds a media library attachment. SVG can only go to the theme, because WordPress does not accept SVG uploads.',
						),
						'alt'         => array(
							'type'        => 'string',
							'description' => 'Alternative text, recorded on a media library attachment.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'destination' => array( 'type' => 'string' ),
						'filename'    => array( 'type' => 'string' ),
						'url'         => array( 'type' => 'string' ),
						'reference'   => array(
							'type'        => 'string',
							'description' => 'What to put in the pattern markup.',
						),
						'width'       => array( 'type' => 'integer' ),
						'height'      => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'execute_add_asset' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Store an SVG or a fetched URL.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_add_asset( $input ) {
		$svg         = isset( $input['svg'] ) ? (string) $input['svg'] : '';
		$url         = isset( $input['url'] ) ? (string) $input['url'] : '';
		$filename    = isset( $input['filename'] ) ? (string) $input['filename'] : '';
		$destination = ( isset( $input['destination'] ) && 'media' === $input['destination'] ) ? 'media' : 'theme';
		$alt         = isset( $input['alt'] ) ? (string) $input['alt'] : '';

		if ( '' === $svg && '' === $url ) {
			return new \WP_Error(
				'pb_asset_nothing_given',
				sprintf(
					/* translators: %s: the upload route. */
					__( 'Give either "svg" markup or a "url" to fetch. To send a file you hold, POST its bytes to %s instead.', 'pattern-builder' ),
					rest_url( Pattern_Builder_Assets::REST_NAMESPACE . '/assets' )
				),
				array( 'status' => 400 )
			);
		}

		if ( '' !== $svg && '' !== $url ) {
			return new \WP_Error(
				'pb_asset_ambiguous',
				__( 'Give "svg" or "url", not both.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		if ( '' !== $url ) {
			return Pattern_Builder_Assets::apply_alt(
				Pattern_Builder_Assets::store_from_url( $url, $destination, $filename ),
				$alt
			);
		}

		if ( '' === $filename ) {
			return new \WP_Error(
				'pb_asset_no_filename',
				__( 'An SVG needs a "filename" to store it under.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}
		if ( 'svg' !== strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			$filename .= '.svg';
		}

		return Pattern_Builder_Assets::apply_alt(
			Pattern_Builder_Assets::store( $filename, $svg, $destination ),
			$alt
		);
	}

	/**
	 * Draw a placeholder rather than shipping a pattern with no image.
	 */
	private function register_add_placeholder_image() {
		$this->register(
			'pattern-builder/add-placeholder-image',
			array(
				'label'               => __( 'Add a placeholder image', 'pattern-builder' ),
				'description'         => __( 'Draws a plain placeholder image at the size you ask for and stores it in the active theme\'s assets/images, answering with the reference to put in the pattern. Use it to fill a pattern\'s image slots without pointing at a remote placeholder service, which would make every page view fetch from somebody else\'s server. The file is an SVG, so it costs nothing to transfer and scales to any layout.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'width'    => array(
							'type'        => 'integer',
							'description' => 'Width in pixels. Defaults to 1200.',
						),
						'height'   => array(
							'type'        => 'integer',
							'description' => 'Height in pixels. Defaults to 800.',
						),
						'label'    => array(
							'type'        => 'string',
							'description' => 'Text drawn in the middle. Defaults to the dimensions.',
						),
						'filename' => array(
							'type'        => 'string',
							'description' => 'Filename to store under. Defaults to placeholder-{width}x{height}.svg.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'filename'  => array( 'type' => 'string' ),
						'url'       => array( 'type' => 'string' ),
						'reference' => array(
							'type'        => 'string',
							'description' => 'What to put in the pattern markup.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_add_placeholder_image' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Draw and store a placeholder.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_add_placeholder_image( $input = array() ) {
		$width  = isset( $input['width'] ) ? (int) $input['width'] : 1200;
		$height = isset( $input['height'] ) ? (int) $input['height'] : 800;

		$svg = Pattern_Builder_Assets::placeholder_svg(
			array(
				'width'  => $width,
				'height' => $height,
				'label'  => isset( $input['label'] ) ? (string) $input['label'] : '',
			)
		);

		$filename = isset( $input['filename'] ) && '' !== (string) $input['filename']
			? (string) $input['filename']
			: 'placeholder-' . $width . 'x' . $height . '.svg';

		if ( 'svg' !== strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			$filename .= '.svg';
		}
		return Pattern_Builder_Assets::store( $filename, $svg, 'theme' );
	}

	/**
	 * What typefaces can be installed, so `add-font` is not a guess.
	 */
	private function register_list_fonts() {
		$this->register(
			'pattern-builder/list-fonts',
			array(
				'label'               => __( 'List installable fonts', 'pattern-builder' ),
				'description'         => __( 'Lists the font families available to install from the Google Fonts collection WordPress ships, filtered by name or category. Call this to confirm a family exists and how its name is spelled before calling add-font. Naming one family instead reports what that family actually offers — its weights, its styles, and whether it has a variable face, which is what decides whether an axis such as optical sizing is available or whether the design has to live with fixed instances.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'family'   => array(
							'type'        => 'string',
							'description' => 'One family by name or slug. Answers with that family alone, described in full: the weights and styles it offers and whether it has a variable face. The other filters are ignored when this is given.',
						),
						'search'   => array(
							'type'        => 'string',
							'description' => 'Substring of the family name.',
						),
						'category' => array(
							'type'        => 'string',
							'description' => 'A category slug: sans-serif, serif, display, handwriting, monospace.',
						),
						'limit'    => array(
							'type'        => 'integer',
							'description' => 'How many to return. Defaults to 20.',
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'families' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_list_fonts' ),
				'permission_callback' => array( $this, 'can_read' ),
				'meta'                => $this->read_annotations(),
			)
		);
	}

	/**
	 * Search the font collection.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_list_fonts( $input = array() ) {
		if ( isset( $input['family'] ) && '' !== $input['family'] ) {
			$family = Pattern_Builder_Fonts::describe( (string) $input['family'] );

			if ( is_wp_error( $family ) ) {
				return $family;
			}

			return array( 'families' => array( $family ) );
		}

		$families = Pattern_Builder_Fonts::search(
			isset( $input['search'] ) ? (string) $input['search'] : '',
			isset( $input['category'] ) ? (string) $input['category'] : '',
			isset( $input['limit'] ) ? (int) $input['limit'] : 20
		);

		if ( is_wp_error( $families ) ) {
			return $families;
		}

		return array( 'families' => $families );
	}

	/**
	 * Install a typeface and register it as a preset.
	 */
	private function register_add_font() {
		$this->register(
			'pattern-builder/add-font',
			array(
				'label'               => __( 'Add a font', 'pattern-builder' ),
				'description'         => __( 'Installs a font family from the Google Fonts collection WordPress ships — the files are copied to this site and served from it, never fetched from Google at render time — and registers it as a fontFamily preset so a pattern can reference it by slug. Writes to the active theme (theme.json plus assets/fonts, so the font travels with the theme) or to this site (Global Styles plus the font library). Call list-fonts first to confirm the family name. Font files can only be installed from the collection this way; to self-host a licensed font you hold, add the files to the theme and register the preset with add-design-tokens.', 'pattern-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'family'      => array(
							'type'        => 'string',
							'description' => 'The family name as the collection lists it, e.g. "Fraunces".',
						),
						'weights'     => array(
							'type'        => 'array',
							'description' => 'Weights to install, e.g. ["400","700"]. Defaults to 400 and 700. A variable font covering the weight is installed once and serves the range.',
							'items'       => array( 'type' => array( 'string', 'integer' ) ),
						),
						'styles'      => array(
							'type'        => 'array',
							'description' => 'Styles to install. Defaults to ["normal"].',
							'items'       => array(
								'type' => 'string',
								'enum' => array( 'normal', 'italic' ),
							),
						),
						'destination' => array(
							'type'        => 'string',
							'enum'        => array( 'theme', 'user' ),
							'description' => '"theme" (default) writes theme.json and assets/fonts, so the font is part of the theme; "user" writes Global Styles and the site\'s font library, which stays in the database and is manageable in the editor.',
						),
					),
					'required'             => array( 'family' ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'family'      => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'fontFamily'  => array( 'type' => 'string' ),
						'destination' => array( 'type' => 'string' ),
						'faces'       => array(
							'type'        => 'array',
							'description' => 'The files installed.',
							'items'       => array( 'type' => 'object' ),
						),
						'reference'   => array(
							'type'        => 'object',
							'description' => 'How to reference the font: the block attribute, the class, and the CSS custom property.',
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_add_font' ),
				'permission_callback' => array( $this, 'can_write' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Install a font family.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function execute_add_font( $input ) {
		$family = isset( $input['family'] ) ? trim( (string) $input['family'] ) : '';

		if ( '' === $family ) {
			return new \WP_Error(
				'pb_font_no_family',
				__( 'Name the font family to install.', 'pattern-builder' ),
				array( 'status' => 400 )
			);
		}

		return Pattern_Builder_Fonts::install(
			$family,
			isset( $input['weights'] ) ? (array) $input['weights'] : array(),
			isset( $input['styles'] ) ? (array) $input['styles'] : array(),
			( isset( $input['destination'] ) && 'user' === $input['destination'] ) ? 'user' : 'theme'
		);
	}

	/**
	 * The part of a user pattern that is not a post field.
	 *
	 * @param int                   $post_id The wp_block post.
	 * @param array                 $input Ability input.
	 * @param Abstract_Pattern|null $existing The pattern being replaced, on an update.
	 */
	private function write_user_pattern_meta( $post_id, $input, $existing = null ) {
		if ( isset( $input['synced'] ) ) {
			$synced = rest_sanitize_boolean( $input['synced'] );
		} elseif ( $existing ) {
			$synced = (bool) $existing->synced;
		} else {
			$synced = false;
		}

		if ( $synced ) {
			delete_post_meta( $post_id, 'wp_pattern_sync_status' );
		} else {
			update_post_meta( $post_id, 'wp_pattern_sync_status', 'unsynced' );
		}

		if ( isset( $input['categories'] ) ) {
			wp_set_object_terms( $post_id, array_map( 'sanitize_title', (array) $input['categories'] ), 'wp_pattern_category', false );
		}

		if ( isset( $input['keywords'] ) ) {
			$keywords = array_filter( array_map( 'sanitize_text_field', (array) $input['keywords'] ) );
			if ( $keywords ) {
				update_post_meta( $post_id, 'wp_pattern_keywords', wp_slash( implode( ', ', $keywords ) ) );
			} else {
				delete_post_meta( $post_id, 'wp_pattern_keywords' );
			}
		}
	}

	/**
	 * Build constructor args, falling back to an existing pattern's values.
	 *
	 * @param array                 $input Ability input.
	 * @param Abstract_Pattern|null $existing Pattern being replaced, if any.
	 * @return array
	 */
	private function pattern_args( $input, $existing = null ) {
		$fallback = function ( $key, $fallback_value ) use ( $existing ) {
			if ( $existing && isset( $existing->$key ) ) {
				return $existing->$key;
			}
			return $fallback_value;
		};

		$args = array(
			'title'       => isset( $input['title'] ) ? (string) $input['title'] : $fallback( 'title', '' ),
			'content'     => (string) $input['content'],
			'description' => isset( $input['description'] ) ? (string) $input['description'] : $fallback( 'description', '' ),
			'categories'  => isset( $input['categories'] ) ? array_map( 'sanitize_title', (array) $input['categories'] ) : $fallback( 'categories', array() ),
			'keywords'    => isset( $input['keywords'] ) ? array_map( 'sanitize_text_field', (array) $input['keywords'] ) : $fallback( 'keywords', array() ),
			'synced'      => isset( $input['synced'] ) ? rest_sanitize_boolean( $input['synced'] ) : $fallback( 'synced', false ),
			'source'      => 'theme',
		);

		if ( isset( $input['name'] ) && '' !== $input['name'] ) {
			$args['name'] = (string) $input['name'];
		}
		foreach ( array( 'blockTypes', 'postTypes', 'templateTypes' ) as $list ) {
			if ( isset( $input[ $list ] ) ) {
				$args[ $list ] = array_values( array_filter( array_map( 'sanitize_text_field', (array) $input[ $list ] ) ) );
			} else {
				$args[ $list ] = $fallback( $list, array() );
			}
		}

		if ( isset( $input['inserter'] ) ) {
			$args['inserter'] = rest_sanitize_boolean( $input['inserter'] );
		} else {
			$args['inserter'] = (bool) $fallback( 'inserter', true );
		}

		if ( isset( $input['viewportWidth'] ) ) {
			$args['viewportWidth'] = (int) $input['viewportWidth'];
		} else {
			$args['viewportWidth'] = $fallback( 'viewportWidth', null );
		}
		$args['additionalMetadata'] = isset( $input['additionalMetadata'] )
			? (string) $input['additionalMetadata']
			: (string) $fallback( 'additionalMetadata', '' );

		$args['origin'] = (string) $fallback( 'origin', '' );
		$args['cloud']  = (string) $fallback( 'cloud', '' );

		return $args;
	}

	/**
	 * Find a pattern of either kind by the id an agent supplied.
	 *
	 * @param string $id Namespaced name or post ID.
	 * @return Abstract_Pattern|\WP_Error
	 */
	private function find( $id ) {
		if ( '' === $id ) {
			return new \WP_Error( 'pb_pattern_not_found', __( 'No pattern identifier was given.', 'pattern-builder' ), array( 'status' => 404 ) );
		}

		if ( ctype_digit( $id ) ) {
			$post = get_post( (int) $id );
			if ( $post && 'wp_block' === $post->post_type ) {
				return Abstract_Pattern::from_post( $post );
			}
		}

		$store   = new Pattern_File_Store();
		$pattern = $store->find_theme_pattern( $id );
		if ( ! $pattern ) {
			$namespaced = Pattern_File_Store::namespaced_name( $id );
			if ( $namespaced !== $id ) {
				$pattern = $store->find_theme_pattern( $namespaced );
			}
		}

		// A pattern a plugin registered is found last and is read-only: every caller that
		// writes checks the source it gets back.
		if ( ! $pattern ) {
			$pattern = $store->find_plugin_pattern( $id );
		}

		if ( ! $pattern ) {
			return new \WP_Error(
				'pb_pattern_not_found',
				/* translators: %s: pattern identifier. */
				sprintf( __( 'No pattern named %s on this site.', 'pattern-builder' ), $id ),
				array( 'status' => 404 )
			);
		}

		return $pattern;
	}

	/**
	 * A pattern as an agent should see it, without its markup.
	 *
	 * @param Abstract_Pattern $pattern Pattern.
	 * @return array
	 */
	private function summarize( $pattern ) {
		$summary = array(
			'id'            => $pattern->id,
			'name'          => $pattern->name,
			'title'         => $pattern->title,
			'description'   => $pattern->description,
			'categories'    => is_array( $pattern->categories ) ? $pattern->categories : array(),
			'keywords'      => is_array( $pattern->keywords ) ? $pattern->keywords : array(),
			'source'        => $pattern->source,
			'synced'        => (bool) $pattern->synced,
			'blockTypes'    => is_array( $pattern->blockTypes ) ? array_values( $pattern->blockTypes ) : array(), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'postTypes'     => is_array( $pattern->postTypes ) ? array_values( $pattern->postTypes ) : array(), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'templateTypes' => is_array( $pattern->templateTypes ) ? array_values( $pattern->templateTypes ) : array(), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'inserter'      => (bool) $pattern->inserter,
			'viewportWidth' => $pattern->viewportWidth ? (int) $pattern->viewportWidth : null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		);

		if ( ! empty( $pattern->additionalMetadata ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$summary['additionalMetadata'] = (string) $pattern->additionalMetadata; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! empty( $pattern->hasCustomPhp ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$summary['hasCustomPhp'] = true;
		}

		if ( ! empty( $pattern->origin ) ) {
			$summary['origin'] = (string) $pattern->origin;
		}

		if ( ! empty( $pattern->cloud ) ) {
			$summary['cloud'] = (string) $pattern->cloud;
		}

		return $summary;
	}
}
