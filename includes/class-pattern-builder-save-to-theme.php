<?php
/**
 * Save goes to the theme: the Site Editor's own Save, for a template or a template part,
 * writes the theme's file.
 *
 * @package PatternBuilder
 */

namespace TwentyBellows\PatternBuilder;

use WP_Block_Patterns_Registry;
use WP_Block_Type_Registry;
use WP_Error;
use WP_HTML_Tag_Processor;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Templates_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place a core REST route is intercepted: creating or updating a template or a
 * template part, answered from the theme's file instead of a row in the database.
 */
class Pattern_Builder_Save_To_Theme {
	/**
	 * The site option that holds the switch, once someone has set it: "yes" or "no".
	 */
	const OPTION = 'pattern_builder_save_to_theme';

	/**
	 * The environment types the switch is on in until someone sets it.
	 */
	const DEVELOPMENT_ENVIRONMENTS = array( 'local', 'development', 'staging' );

	/**
	 * The field of a template's REST response that says its save went to the theme.
	 */
	const RESPONSE_FIELD = 'pattern_builder_theme_save';

	/**
	 * The response header that names the file a save wrote.
	 */
	const RESPONSE_HEADER = 'X-Pattern-Builder-Theme-File';

	/**
	 * The route the switch is set through, below the plugin's namespace.
	 */
	const SETTING_ROUTE = '/save-to-theme';

	/**
	 * The `metadata` keys WordPress adds to the root of a pattern it inlines.
	 */
	const PATTERN_METADATA = array( 'patternName', 'name', 'description', 'categories' );

	/**
	 * Attributes that name a row of this site's database and change nothing a visitor sees,
	 * by block.
	 */
	const IDENTITY_ATTRIBUTES = array(
		'core/image'              => array( 'id' ),
		'core/cover'              => array( 'id' ),
		'core/media-text'         => array( 'mediaId' ),
		'core/video'              => array( 'id' ),
		'core/audio'              => array( 'id' ),
		'core/file'               => array( 'id' ),
		'core/gallery'            => array( 'ids' ),
		'core/navigation-link'    => array( 'id' ),
		'core/navigation-submenu' => array( 'id' ),
	);

	/**
	 * Attributes that choose what a block shows by a database ID, by block. Taking one out
	 * would change the page, so a template that holds one is refused.
	 */
	const SELECTING_ATTRIBUTES = array(
		'core/latest-posts' => array( 'categories', 'selectedAuthor' ),
		'core/avatar'       => array( 'userId' ),
		'core/page-list'    => array( 'parentPageID' ),
	);

	/**
	 * Hooks the interception and the switch's route.
	 */
	public function __construct() {
		add_filter( 'rest_dispatch_request', array( $this, 'dispatch' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Whether Save goes to the theme on this site.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$stored  = get_option( self::OPTION, '' );
		$enabled = in_array( $stored, array( 'yes', 'no' ), true )
			? 'yes' === $stored
			: self::default_for( wp_get_environment_type() );

		/**
		 * Filters whether saving a template or a template part in the Site Editor writes the
		 * theme's file.
		 *
		 * @since 2.4.0
		 * @param bool $enabled Whether Save goes to the theme: the stored setting, or the
		 *                      default for this environment type when nobody has set it.
		 */
		return (bool) apply_filters( 'pattern_builder_save_to_theme', $enabled );
	}

	/**
	 * Whether the switch is on in an environment where nobody has set it.
	 *
	 * @param string $environment An environment type, as `wp_get_environment_type()` names it.
	 * @return bool
	 */
	public static function default_for( $environment ) {
		return in_array( $environment, self::DEVELOPMENT_ENVIRONMENTS, true );
	}

	/**
	 * Store the switch.
	 *
	 * @param bool $enabled Whether Save goes to the theme.
	 * @return void
	 */
	public static function set_enabled( $enabled ) {
		update_option( self::OPTION, $enabled ? 'yes' : 'no' );
	}

	/**
	 * What the editor is told about the switch.
	 *
	 * @return array { enabled: bool }
	 */
	public static function client_state() {
		return array( 'enabled' => self::is_enabled() && wp_is_block_theme() );
	}

	/**
	 * Registers the route the switch is set through.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'pattern-builder/v1',
			self::SETTING_ROUTE,
			array(
				'methods'             => 'POST',
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' )
						? true
						: new WP_Error( 'pb_forbidden', __( 'You cannot change how templates are saved on this site.', 'pattern-builder' ), array( 'status' => rest_authorization_required_code() ) );
				},
				'args'                => array(
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
				'callback'            => static function ( WP_REST_Request $request ) {
					self::set_enabled( (bool) $request['enabled'] );

					return rest_ensure_response( self::client_state() );
				},
			)
		);
	}

	/**
	 * Answers a template or template part save from the theme's file, in place of the
	 * controller's own callback.
	 *
	 * Runs after the request was validated and core's permission check passed, and before
	 * `rest_request_after_callbacks`, so everything that filters a template's response still
	 * sees this one.
	 *
	 * @param mixed                 $result  A result an earlier filter decided on, or null.
	 * @param WP_REST_Request|mixed $request The request.
	 * @param string|mixed          $route   The route matched.
	 * @param array|mixed           $handler The route's handler.
	 * @return mixed Null to let the controller run, or the response or error to send.
	 */
	public function dispatch( $result, $request, $route, $handler ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$save = self::intercepted_save( $request, $handler );
		if ( null === $save ) {
			return $result;
		}

		return 'create_item' === $save['method']
			? $this->create( $save['controller'], $save['type'], $request )
			: $this->update( $save['controller'], $save['type'], $request );
	}

	/**
	 * Which save a request is, when it is one this class answers: a create or an update
	 * handled by core's templates controller, while the switch is on.
	 *
	 * @param WP_REST_Request $request The request.
	 * @param array|mixed     $handler The route's handler.
	 * @return array|null { controller, method, type }, or null for any other request.
	 */
	private static function intercepted_save( $request, $handler ) {
		$callback = is_array( $handler ) && isset( $handler['callback'] ) ? $handler['callback'] : null;
		if ( ! is_array( $callback ) || 2 !== count( $callback ) || ! $callback[0] instanceof WP_REST_Templates_Controller ) {
			return null;
		}
		if ( ! in_array( $callback[1], array( 'create_item', 'update_item' ), true ) ) {
			return null;
		}

		$type = null;
		foreach ( Pattern_Builder_Template_Store::POST_TYPES as $name => $post_type ) {
			$object = get_post_type_object( $post_type );
			$base   = $object ? '/' . trim( $object->rest_namespace, '/' ) . '/' . ( $object->rest_base ? $object->rest_base : $post_type ) : '';
			if ( '' !== $base && ( $request->get_route() === $base || 0 === strpos( $request->get_route(), $base . '/' ) ) ) {
				$type = $name;
			}
		}

		// A revert carries `source: theme`, and is core's own to do: it only removes a row.
		if ( null === $type || 'theme' === $request['source'] || ! self::is_enabled() || ! wp_is_block_theme() ) {
			return null;
		}

		return array(
			'controller' => $callback[0],
			'method'     => $callback[1],
			'type'       => $type,
		);
	}

	/**
	 * Saves an existing template or part into the theme.
	 *
	 * @param WP_REST_Templates_Controller $controller Core's controller for the type.
	 * @param string                       $type       "template" or "template-part".
	 * @param WP_REST_Request              $request    The request.
	 * @return WP_REST_Response|WP_Error|null Null when the template is not the active theme's
	 * to save, which leaves the request to core.
	 */
	private function update( $controller, $type, $request ) {
		$parts = explode( '//', (string) $request['id'], 2 );
		if ( 2 !== count( $parts ) || get_stylesheet() !== $parts[0] ) {
			return null;
		}

		$store  = new Pattern_Builder_Template_Store();
		$record = $store->find( $type, $parts[1] );
		if ( null === $record ) {
			return null;
		}

		$content = self::requested_content( $request );
		$meta    = self::requested_metadata( $type, $request, $record );

		$saved = $this->write( $store, $type, $record['slug'], null === $content ? $record['content'] : $content, $meta, $record );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $this->respond( $controller, $type, $record['slug'], $request, $saved );
	}

	/**
	 * Creates a template or part as a file in the theme.
	 *
	 * @param WP_REST_Templates_Controller $controller Core's controller for the type.
	 * @param string                       $type       "template" or "template-part".
	 * @param WP_REST_Request              $request    The request.
	 * @return WP_REST_Response|WP_Error|null Null for a request core should answer itself.
	 */
	private function create( $controller, $type, $request ) {
		if ( isset( $request['theme'] ) && get_stylesheet() !== $request['theme'] ) {
			return null;
		}

		$slug = sanitize_title( (string) $request['slug'] );
		if ( '' === $slug ) {
			return null;
		}

		// As core numbers a second row of one name, so a new template never lands on a file.
		$store  = new Pattern_Builder_Template_Store();
		$unique = $slug;
		$suffix = 2;
		while ( null !== $store->find( $type, $unique ) ) {
			$unique = $slug . '-' . $suffix;
			++$suffix;
		}

		$content = self::requested_content( $request );
		$meta    = self::requested_metadata( $type, $request, null );

		$saved = $this->write( $store, $type, $unique, (string) $content, $meta, null );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$response = $this->respond( $controller, $type, $unique, $request, $saved );
		if ( $response instanceof WP_REST_Response ) {
			$data = $response->get_data();
			$response->set_status( 201 );
			if ( isset( $data['id'] ) ) {
				$object = get_post_type_object( Pattern_Builder_Template_Store::post_type( $type ) );
				$response->header( 'Location', rest_url( sprintf( '%s/%s/%s', $object->rest_namespace, $object->rest_base, $data['id'] ) ) );
			}
		}

		return $response;
	}

	/**
	 * The markup a request carries, if it carries any.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string|null
	 */
	private static function requested_content( $request ) {
		$content = $request['content'];

		if ( is_string( $content ) ) {
			return $content;
		}

		return is_array( $content ) && isset( $content['raw'] ) && is_string( $content['raw'] ) ? $content['raw'] : null;
	}

	/**
	 * What a request says about a template beside its markup, as the store records it.
	 *
	 * @param string          $type    "template" or "template-part".
	 * @param WP_REST_Request $request The request.
	 * @param array|null      $record  The template as it stands, or null for a new one.
	 * @return array title; area (parts); postTypes (templates).
	 */
	private static function requested_metadata( $type, $request, $record ) {
		$meta  = array();
		$title = $request['title'];
		if ( is_array( $title ) ) {
			$title = isset( $title['raw'] ) ? $title['raw'] : '';
		}
		if ( is_string( $title ) && '' !== trim( $title ) ) {
			$meta['title'] = trim( $title );
		}

		if ( 'template-part' === $type ) {
			if ( isset( $request['area'] ) ) {
				$meta['area'] = _filter_block_template_part_area( (string) $request['area'] );
			}

			return $meta;
		}

		// A template made in the Site Editor is offered to every post type; one a theme.json
		// lists is offered to pages alone unless the entry says otherwise.
		$has_entry = null !== $record && isset( $record['postTypes'] );
		$from_site = null === $record || ( 'custom' === $record['source'] && ! $record['hasThemeFile'] );
		if ( $from_site && ! $has_entry ) {
			$meta['postTypes'] = self::offered_post_types();
		}

		return $meta;
	}

	/**
	 * The post types a template made in the Site Editor can be chosen for.
	 *
	 * @return string[]
	 */
	private static function offered_post_types() {
		$types = get_post_types(
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		unset( $types['attachment'] );

		return array_values( $types );
	}

	/**
	 * Writes markup into the theme: references restored, nothing of this site's left in it.
	 *
	 * @param Pattern_Builder_Template_Store $store   The store.
	 * @param string                         $type    "template" or "template-part".
	 * @param string                         $slug    Template slug.
	 * @param string                         $content The markup the editor saved.
	 * @param array                          $meta    Metadata for the store.
	 * @param array|null                     $record  The template as it stands, or null.
	 * @return array|WP_Error { path, notes, template }.
	 */
	private function write( $store, $type, $slug, $content, $meta, $record ) {
		$file      = null === $record ? '' : self::file_content( $record );
		$baselines = array_filter( array( $file, null === $record ? '' : (string) $record['content'] ) );

		// The marks stay until the check has read them: they say which pattern a copy was.
		$restored = self::restore_references( (string) $content, $baselines, false );
		$portable = self::without_site_data( $restored );
		if ( is_wp_error( $portable ) ) {
			return $portable;
		}
		$portable['content'] = self::unmarked( $portable['content'] );

		$saved = $store->save( $type, $slug, $portable['content'], $meta );
		if ( is_wp_error( $saved ) ) {
			if ( Pattern_Builder_Security::is_guard_error( $saved ) ) {
				return new WP_Error(
					$saved->get_error_code(),
					sprintf(
						/* translators: %s: why the theme's file could not be written. */
						__( '%s Nothing was saved: Save writes to the theme while “Save templates to the theme” is on in Pattern Builder’s configuration.', 'pattern-builder' ),
						$saved->get_error_message()
					),
					array_merge( (array) $saved->get_error_data(), array( 'status' => 403 ) )
				);
			}

			return $saved;
		}

		foreach ( $saved['warnings'] as $warning ) {
			// The file is written but the row still renders in its place: that is not a save.
			if ( 'template_metadata_not_recorded' === $warning['code'] ) {
				return new WP_Error( 'pattern_builder_template_metadata', $warning['message'], array( 'status' => 500 ) );
			}
		}

		$notes = $portable['notes'];
		foreach ( self::lost_references( (string) $file, $portable['content'] ) as $lost ) {
			$notes[] = sprintf(
				/* translators: %s: pattern slug. */
				__( 'The reference to %s is gone from the file: its blocks were changed or removed here, so what is left of them is written as blocks.', 'pattern-builder' ),
				$lost
			);
		}

		return array(
			'path'     => $saved['template']['path'],
			'notes'    => $notes,
			'template' => $saved['template'],
		);
	}

	/**
	 * The theme file behind a template, as it is on disk.
	 *
	 * @param array $record A template as the store describes it.
	 * @return string The file's markup; empty when there is no file.
	 */
	private static function file_content( $record ) {
		if ( empty( $record['hasThemeFile'] ) || '' === (string) $record['path'] ) {
			return '';
		}

		$directory = get_stylesheet() === $record['theme'] ? get_stylesheet_directory() : get_template_directory();
		$path      = $directory . '/' . $record['path'];

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own template file.
		return is_readable( $path ) ? (string) file_get_contents( $path ) : '';
	}

	/**
	 * The response core would have given for the template as a file, with where it went.
	 *
	 * @param WP_REST_Templates_Controller $controller Core's controller for the type.
	 * @param string                       $type       "template" or "template-part".
	 * @param string                       $slug       Template slug.
	 * @param WP_REST_Request              $request    The request.
	 * @param array                        $saved      What `write()` returned.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( $controller, $type, $slug, $request, $saved ) {
		$request->set_param( 'context', 'edit' );

		// The first load of a template in a request is the one Editor_Support recomposes the
		// response from, so nothing above may load it before the file is written.
		$template = get_block_template( get_stylesheet() . '//' . $slug, Pattern_Builder_Template_Store::post_type( $type ) );
		$template = self::with_recorded_metadata( $template, $saved['template'] );
		$response = $controller->prepare_item_for_response( $template, $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$response = rest_ensure_response( $response );
		$data     = $response->get_data();
		if ( is_array( $data ) ) {
			$data[ self::RESPONSE_FIELD ] = array(
				'path'  => $saved['path'],
				'notes' => array_values( array_unique( $saved['notes'] ) ),
			);
			$response->set_data( $data );
		}
		$response->header( self::RESPONSE_HEADER, $saved['path'] );

		return $response;
	}

	/**
	 * A template with the title, area and post types theme.json holds for it now.
	 *
	 * Core keeps each theme.json it has decoded for the rest of the request, so a template
	 * it builds after one was written still carries what the file said before.
	 *
	 * @param \WP_Block_Template|null $template The template as core built it.
	 * @param array|null              $record   The template as the store reads it.
	 * @return \WP_Block_Template|null
	 */
	private static function with_recorded_metadata( $template, $record ) {
		if ( ! $template || ! is_array( $record ) ) {
			return $template;
		}

		if ( isset( $record['title'] ) && '' !== (string) $record['title'] ) {
			$template->title = (string) $record['title'];
		}
		if ( 'wp_template_part' === $template->type && isset( $record['area'] ) ) {
			$template->area = (string) $record['area'];
		}
		if ( 'wp_template' === $template->type && isset( $record['postTypes'] ) ) {
			$template->is_custom  = true;
			$template->post_types = $record['postTypes'];
		}

		return $template;
	}

	/**
	 * Put back the pattern references the editor was sent as copies.
	 *
	 * WordPress hands the editor a template with its patterns inlined, and saves what comes
	 * back. A run of blocks that still equals a pattern the file referenced, or one the
	 * editor marked with the theme pattern it was inserted from, is that pattern, and is
	 * written as the reference. A run that was changed is blocks, and stays blocks, without
	 * the mark that said it was the pattern.
	 *
	 * @param string   $content   The markup the editor saved.
	 * @param string[] $baselines Markup whose references are looked for: the file as it was,
	 *                            and the customization when there is one.
	 * @param bool     $unmark    Whether the blocks left as blocks lose the mark of the
	 *                            pattern they were inlined from.
	 * @return string The markup to write.
	 */
	public static function restore_references( $content, $baselines = array(), $unmark = true ) {
		$blocks     = parse_blocks( (string) $content );
		$candidates = self::candidates( $blocks, (array) $baselines );
		$changed    = false;

		if ( $candidates ) {
			$blocks = self::restore_in( $blocks, $candidates, $changed );
		}
		if ( $unmark ) {
			$blocks = self::without_pattern_marks( $blocks, $changed );
		}

		return $changed ? serialize_blocks( $blocks ) : (string) $content;
	}

	/**
	 * Markup whose blocks no longer say which pattern they were inlined from.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	public static function unmarked( $content ) {
		if ( false === strpos( (string) $content, 'patternName' ) ) {
			return (string) $content;
		}

		$changed = false;
		$blocks  = self::without_pattern_marks( parse_blocks( (string) $content ), $changed );

		return $changed ? serialize_blocks( $blocks ) : (string) $content;
	}

	/**
	 * The patterns whose blocks are looked for in what was saved, longest first.
	 *
	 * @param array[]  $blocks    The saved blocks.
	 * @param string[] $baselines Markup whose references are candidates.
	 * @return array[] slug => signatures of the pattern's blocks, every reference followed.
	 */
	private static function candidates( $blocks, $baselines ) {
		$slugs = array();
		foreach ( $baselines as $baseline ) {
			if ( ! Pattern_Resolver::contains_pattern_block( $baseline ) ) {
				continue;
			}
			foreach ( self::every_block( parse_blocks( $baseline ) ) as $block ) {
				if ( self::is_plain_reference( $block ) ) {
					$slugs[ $block['attrs']['slug'] ] = true;
				}
			}
		}

		$marked = array();
		foreach ( self::every_block( $blocks ) as $block ) {
			if ( isset( $block['attrs']['metadata']['patternName'] ) && is_string( $block['attrs']['metadata']['patternName'] ) ) {
				$marked[ $block['attrs']['metadata']['patternName'] ] = true;
			}
		}
		if ( $marked ) {
			// A mark is trusted only for a pattern of the theme's: a reference to anything
			// else would make the theme need whatever registered it.
			$theme = array_flip( ( new Pattern_File_Store() )->get_theme_pattern_slugs() );
			$slugs = $slugs + array_intersect_key( $marked, $theme );
		}

		$registry   = WP_Block_Patterns_Registry::get_instance();
		$candidates = array();
		foreach ( array_keys( $slugs ) as $slug ) {
			$slug = (string) $slug;
			if ( ! $registry->is_registered( $slug ) ) {
				continue;
			}

			$signatures = array();
			foreach ( self::expanded( array( self::reference( $slug ) ) ) as $block ) {
				$signatures[] = self::signature( $block );
			}
			if ( $signatures ) {
				$candidates[ $slug ] = $signatures;
			}
		}

		uasort(
			$candidates,
			static function ( $a, $b ) {
				return count( $b ) - count( $a );
			}
		);

		return $candidates;
	}

	/**
	 * Replace, in one list of sibling blocks and every list below it, each run that equals
	 * a candidate pattern with a reference to it.
	 *
	 * @param array[] $blocks     Sibling blocks, as parsed.
	 * @param array[] $candidates What `candidates()` returned.
	 * @param bool    $changed    Set true when a reference was put back.
	 * @param array   $spans      Set to the first and last of the given blocks each returned
	 *                            block stands for.
	 * @return array[] The blocks.
	 */
	private static function restore_in( $blocks, $candidates, &$changed, &$spans = array() ) {
		// Each named block as the blocks it stands for once every reference is followed, so
		// a pattern that nests another matches whichever of the two forms the editor kept.
		$sequence = array();
		foreach ( $blocks as $index => $block ) {
			if ( empty( $block['blockName'] ) ) {
				if ( '' !== trim( (string) $block['innerHTML'] ) ) {
					$sequence[] = array( 'freeform:' . md5( $block['innerHTML'] ), $index, true, true );
				}
				continue;
			}

			$expanded = self::expanded( array( $block ) );
			$last     = count( $expanded ) - 1;
			foreach ( $expanded as $position => $one ) {
				$sequence[] = array( self::signature( $one ), $index, 0 === $position, $last === $position );
			}
		}

		$claimed = array();
		$replace = array();
		$length  = count( $sequence );

		foreach ( $candidates as $slug => $signatures ) {
			$size = count( $signatures );
			for ( $start = 0; $start + $size <= $length; $start++ ) {
				if ( ! $sequence[ $start ][2] || ! $sequence[ $start + $size - 1 ][3] ) {
					continue;
				}

				$matches = true;
				for ( $offset = 0; $offset < $size; $offset++ ) {
					if ( isset( $claimed[ $start + $offset ] ) || $sequence[ $start + $offset ][0] !== $signatures[ $offset ] ) {
						$matches = false;
						break;
					}
				}
				if ( ! $matches ) {
					continue;
				}

				for ( $offset = 0; $offset < $size; $offset++ ) {
					$claimed[ $start + $offset ] = true;
				}

				$first = $sequence[ $start ][1];
				$final = $sequence[ $start + $size - 1 ][1];
				// One block that is already a reference stays the reference it is.
				if ( $first !== $final || 'core/pattern' !== $blocks[ $first ]['blockName'] ) {
					$replace[ $first ] = array( $final, (string) $slug );
				}
				$start += $size - 1;
			}
		}

		$claimed_blocks = array();
		foreach ( array_keys( $claimed ) as $position ) {
			$claimed_blocks[ $sequence[ $position ][1] ] = true;
		}

		$result = array();
		$spans  = array();
		$count  = count( $blocks );
		for ( $index = 0; $index < $count; $index++ ) {
			if ( isset( $replace[ $index ] ) ) {
				$result[] = self::reference( $replace[ $index ][1] );
				$spans[]  = array( $index, $replace[ $index ][0] );
				$index    = $replace[ $index ][0];
				$changed  = true;
				continue;
			}

			$block = $blocks[ $index ];
			if ( ! isset( $claimed_blocks[ $index ] ) && ! empty( $block['innerBlocks'] ) ) {
				$inner_spans = array();
				$inner       = self::restore_in( $block['innerBlocks'], $candidates, $changed, $inner_spans );
				if ( count( $inner ) !== count( $block['innerBlocks'] ) ) {
					$block['innerContent'] = self::inner_content_for( $block['innerContent'], $inner_spans );
				}
				$block['innerBlocks'] = $inner;
			}
			$result[] = $block;
			$spans[]  = array( $index, $index );
		}

		return $result;
	}

	/**
	 * A block's `innerContent` once runs of its inner blocks became one block each: the
	 * place of a run's first block is the reference's, and the rest of the run goes with the
	 * whitespace that led up to each of its blocks.
	 *
	 * @param array $inner_content The `innerContent` as parsed.
	 * @param array $spans         The first and last original inner block of each block kept.
	 * @return array The new `innerContent`.
	 */
	private static function inner_content_for( $inner_content, $spans ) {
		$folded = array();
		foreach ( $spans as $span ) {
			for ( $index = $span[0] + 1; $index <= $span[1]; $index++ ) {
				$folded[ $index ] = true;
			}
		}

		$content = array();
		$pending = array();
		$index   = 0;
		foreach ( $inner_content as $chunk ) {
			if ( is_string( $chunk ) ) {
				$pending[] = $chunk;
				continue;
			}

			if ( ! isset( $folded[ $index ] ) ) {
				$content   = array_merge( $content, $pending );
				$content[] = null;
			}
			$pending = array();
			++$index;
		}

		return array_merge( $content, $pending );
	}

	/**
	 * A reference to a pattern, as a parsed block.
	 *
	 * @param string $slug Pattern slug.
	 * @return array
	 */
	private static function reference( $slug ) {
		return array(
			'blockName'    => 'core/pattern',
			'attrs'        => array( 'slug' => $slug ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * Whether a block is a reference to a pattern that carries no content of its own.
	 *
	 * @param array $block A parsed block.
	 * @return bool
	 */
	private static function is_plain_reference( $block ) {
		return 'core/pattern' === $block['blockName']
			&& isset( $block['attrs']['slug'] )
			&& is_string( $block['attrs']['slug'] )
			&& empty( $block['attrs'][ Pattern_Block::CONTENT_ATTRIBUTE ] );
	}

	/**
	 * Blocks with every plain reference among them followed, at every depth, down to the
	 * blocks the patterns are made of.
	 *
	 * @param array[] $blocks    Parsed blocks.
	 * @param array   $expanding Slugs being followed, which stops a pattern inside itself.
	 * @return array[] Named blocks only.
	 */
	private static function expanded( $blocks, $expanding = array() ) {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$result   = array();

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			if ( self::is_plain_reference( $block ) ) {
				$slug = $block['attrs']['slug'];
				if ( isset( $expanding[ $slug ] ) ) {
					continue;
				}
				if ( $registry->is_registered( $slug ) ) {
					$pattern = $registry->get_registered( $slug );
					$inner   = parse_blocks( trim( (string) $pattern['content'] ) );
					$result  = array_merge( $result, self::expanded( $inner, $expanding + array( $slug => true ) ) );
					continue;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::expanded( $block['innerBlocks'], $expanding );
			}
			$result[] = $block;
		}

		return $result;
	}

	/**
	 * What a block is, in a form the pattern's file and the editor's writing of it share.
	 *
	 * The editor rewrites what it loads: it drops an attribute at its default, moves a value
	 * to the attribute that replaced an older one, orders a tag's attributes its own way,
	 * and marks an inlined pattern with its name. None of that is a change someone made. So
	 * a block is its name, the values its attributes hold wherever they are held, its HTML
	 * tag by tag, and the same of its inner blocks.
	 *
	 * @param array $block A parsed block whose references were followed.
	 * @return string
	 */
	private static function signature( $block ) {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$type  = WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] );

		if ( $type && is_array( $type->attributes ) ) {
			foreach ( $attrs as $name => $value ) {
				if ( isset( $type->attributes[ $name ] ) && array_key_exists( 'default', $type->attributes[ $name ] ) && $type->attributes[ $name ]['default'] === $value ) {
					unset( $attrs[ $name ] );
				}
			}
		}

		if ( isset( $attrs['metadata'] ) && is_array( $attrs['metadata'] ) ) {
			// A slot's name is what its content is filed under; any other name is a label.
			$keep_name = ! empty( $attrs['metadata']['bindings'] );
			foreach ( self::PATTERN_METADATA as $key ) {
				if ( 'name' !== $key || ! $keep_name ) {
					unset( $attrs['metadata'][ $key ] );
				}
			}
		}
		if ( 'core/template-part' === $block['blockName'] && isset( $attrs['theme'] ) && get_stylesheet() === $attrs['theme'] ) {
			unset( $attrs['theme'] );
		}

		$values = array();
		array_walk_recursive(
			$attrs,
			static function ( $value ) use ( &$values ) {
				if ( null !== $value && false !== $value && '' !== $value ) {
					$values[] = is_numeric( $value ) ? (string) ( $value + 0 ) : wp_json_encode( $value );
				}
			}
		);
		sort( $values );

		$html = array();
		foreach ( (array) $block['innerContent'] as $chunk ) {
			if ( is_string( $chunk ) ) {
				$html = array_merge( $html, self::html_tokens( $chunk ) );
			}
		}

		$inner = array();
		foreach ( (array) $block['innerBlocks'] as $inner_block ) {
			$inner[] = self::signature( $inner_block );
		}

		return md5( (string) wp_json_encode( array( $block['blockName'], $values, $html, $inner ) ) );
	}

	/**
	 * A piece of HTML as its tags and text, with what does not change its meaning evened
	 * out: whitespace, the order of a tag's attributes, of its classes and of its styles.
	 *
	 * @param string $html HTML.
	 * @return array
	 */
	private static function html_tokens( $html ) {
		if ( '' === trim( $html ) ) {
			return array();
		}

		$tokens    = array();
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_token() ) {
			if ( '#text' === $processor->get_token_type() ) {
				$text = trim( (string) preg_replace( '/\s+/', ' ', $processor->get_modifiable_text() ) );
				if ( '' !== $text ) {
					$tokens[] = $text;
				}
				continue;
			}
			if ( '#tag' !== $processor->get_token_type() ) {
				continue;
			}
			if ( $processor->is_tag_closer() ) {
				$tokens[] = '/' . $processor->get_tag();
				continue;
			}

			$attributes = array();
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$value = $processor->get_attribute( $name );
				if ( is_string( $value ) && in_array( $name, array( 'class', 'style' ), true ) ) {
					$parts = 'class' === $name ? preg_split( '/\s+/', $value ) : explode( ';', $value );
					$parts = array_filter( array_map( 'trim', (array) $parts ), 'strlen' );
					$parts = preg_replace( '/\s*:\s*/', ':', $parts );
					sort( $parts );
					$value = implode( ';', $parts );
				}
				$attributes[ $name ] = $value;
			}
			ksort( $attributes );
			$tokens[] = array( $processor->get_tag(), $attributes );
		}

		return $tokens;
	}

	/**
	 * Take the mark of the pattern a block was inlined from off every block that is still
	 * here as blocks, with the title, description and categories WordPress copied onto it.
	 *
	 * @param array[] $blocks  Parsed blocks.
	 * @param bool    $changed Set true when a mark was removed.
	 * @return array[] The blocks.
	 */
	private static function without_pattern_marks( $blocks, &$changed ) {
		$registry = WP_Block_Patterns_Registry::get_instance();

		foreach ( $blocks as $index => $block ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::without_pattern_marks( $block['innerBlocks'], $changed );
				$blocks[ $index ]     = $block;
			}

			$metadata = isset( $block['attrs']['metadata'] ) && is_array( $block['attrs']['metadata'] ) ? $block['attrs']['metadata'] : null;
			if ( null === $metadata || ! isset( $metadata['patternName'] ) || 'core/pattern' === $block['blockName'] ) {
				continue;
			}

			$pattern = is_string( $metadata['patternName'] ) && $registry->is_registered( $metadata['patternName'] )
				? $registry->get_registered( $metadata['patternName'] )
				: array();
			$copied  = array(
				'name'        => isset( $pattern['title'] ) ? $pattern['title'] : null,
				'description' => isset( $pattern['description'] ) ? $pattern['description'] : null,
				'categories'  => isset( $pattern['categories'] ) ? $pattern['categories'] : null,
			);
			foreach ( $copied as $key => $value ) {
				if ( ! isset( $metadata[ $key ] ) || ! $value ) {
					continue;
				}
				$value = is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : sanitize_text_field( $value );
				if ( $metadata[ $key ] === $value ) {
					unset( $metadata[ $key ] );
				}
			}
			unset( $metadata['patternName'] );

			if ( $metadata ) {
				$block['attrs']['metadata'] = $metadata;
			} else {
				unset( $block['attrs']['metadata'] );
			}
			$blocks[ $index ] = $block;
			$changed          = true;
		}

		return $blocks;
	}

	/**
	 * The patterns a file referenced more often than what was written does.
	 *
	 * @param string $before The file as it was.
	 * @param string $after  The markup written.
	 * @return string[] Pattern slugs.
	 */
	private static function lost_references( $before, $after ) {
		$counts = array();
		$signs  = array(
			1  => $before,
			-1 => $after,
		);
		foreach ( $signs as $sign => $markup ) {
			if ( ! Pattern_Resolver::contains_pattern_block( $markup ) ) {
				continue;
			}
			foreach ( self::every_block( parse_blocks( $markup ) ) as $block ) {
				if ( self::is_plain_reference( $block ) ) {
					$slug            = $block['attrs']['slug'];
					$counts[ $slug ] = ( isset( $counts[ $slug ] ) ? $counts[ $slug ] : 0 ) + $sign;
				}
			}
		}

		return array_keys(
			array_filter(
				$counts,
				static function ( $count ) {
					return $count > 0;
				}
			)
		);
	}

	/**
	 * Markup with nothing in it that belongs to this site, or the refusal that names what
	 * could not be taken out.
	 *
	 * Stands in for the one implementation shared with every theme pattern write, and is to
	 * be replaced by it: nothing else in this class knows what is site-specific.
	 *
	 * What only names a row is dropped: an attachment's ID, a menu's, a linked page's. A link
	 * to this site becomes a path. What cannot be said without the site is refused, since a
	 * template file is plain HTML: a synced pattern stored on the site, a file in the media
	 * library or the theme's folder, a list filtered by this site's categories or authors.
	 *
	 * @param string $content Block markup.
	 * @return array|WP_Error { content, notes }, or `pattern_builder_site_data`.
	 */
	public static function without_site_data( $content ) {
		$problems = array();
		$notes    = array();
		$changed  = false;
		$blocks   = self::portable_blocks( parse_blocks( (string) $content ), $problems, $notes, $changed );

		if ( $problems ) {
			$problems = array_values( array_unique( $problems ) );

			return new WP_Error(
				'pattern_builder_site_data',
				sprintf(
					/* translators: %s: the problems, each a sentence. */
					__( 'Nothing was saved, because a theme file cannot carry what belongs to this site. %s', 'pattern-builder' ),
					implode( ' ', $problems )
				),
				array(
					'status'   => 400,
					'problems' => $problems,
				)
			);
		}

		return array(
			'content' => $changed ? serialize_blocks( $blocks ) : (string) $content,
			'notes'   => $notes,
		);
	}

	/**
	 * One list of blocks, and every list below it, with this site's data taken out.
	 *
	 * @param array[]  $blocks   Parsed blocks.
	 * @param string[] $problems Collects what could not be taken out.
	 * @param string[] $notes    Collects what a person should know was taken out.
	 * @param bool     $changed  Set true when anything was.
	 * @param string   $pattern  The pattern these blocks were inlined from, when a block
	 *                           above them is marked with one.
	 * @return array[] The blocks.
	 */
	private static function portable_blocks( $blocks, &$problems, &$notes, &$changed, $pattern = '' ) {
		foreach ( $blocks as $index => $block ) {
			$name  = empty( $block['blockName'] ) ? 'core/freeform' : (string) $block['blockName'];
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$from  = isset( $attrs['metadata']['patternName'] ) && is_string( $attrs['metadata']['patternName'] ) ? $attrs['metadata']['patternName'] : $pattern;
			$where = array( $name, $from );

			if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) {
				$post       = get_post( (int) $attrs['ref'] );
				$problems[] = sprintf(
					/* translators: %s: the synced pattern's title, in quotes. */
					__( 'It places the synced pattern %s, which is stored on this site. Move that pattern to the theme in Pattern Builder first, and the template will reference it by name.', 'pattern-builder' ),
					'“' . ( $post && '' !== $post->post_title ? $post->post_title : '#' . (int) $attrs['ref'] ) . '”'
				);
				continue;
			}

			if ( 'core/navigation' === $name && ! empty( $attrs['ref'] ) ) {
				if ( self::default_navigation() !== (int) $attrs['ref'] ) {
					$menu    = get_post( (int) $attrs['ref'] );
					$notes[] = sprintf(
						/* translators: %s: the menu's title, in quotes. */
						__( 'The Navigation block showed the menu %s, which is stored on this site. The file names no menu, so the block shows the site’s most recent one.', 'pattern-builder' ),
						'“' . ( $menu && '' !== $menu->post_title ? $menu->post_title : '#' . (int) $attrs['ref'] ) . '”'
					);
				}
				unset( $attrs['ref'] );
				$changed = true;
			}

			if ( isset( self::IDENTITY_ATTRIBUTES[ $name ] ) ) {
				foreach ( self::IDENTITY_ATTRIBUTES[ $name ] as $key ) {
					if ( array_key_exists( $key, $attrs ) ) {
						unset( $attrs[ $key ] );
						$changed = true;
					}
				}
			}

			if ( isset( self::SELECTING_ATTRIBUTES[ $name ] ) ) {
				foreach ( self::SELECTING_ATTRIBUTES[ $name ] as $key ) {
					if ( ! empty( $attrs[ $key ] ) ) {
						$problems[] = sprintf(
							/* translators: 1: block name, 2: attribute name. */
							__( 'A %1$s block chooses what it shows by %2$s, which names rows of this site’s database. Clear that setting and save again.', 'pattern-builder' ),
							$name,
							$key
						);
					}
				}
			}

			if ( 'core/query' === $name ) {
				$query = isset( $attrs['query'] ) && is_array( $attrs['query'] ) ? $attrs['query'] : array();
				foreach ( Pattern_Builder_Template_Checks::QUERY_ID_FILTERS as $filter ) {
					if ( empty( $query['inherit'] ) && ! empty( $query[ $filter ] ) ) {
						$problems[] = sprintf(
							/* translators: %s: the filter's name. */
							__( 'A Query Loop filters by %s, which names this site’s categories, authors or posts. Clear the filter and save again.', 'pattern-builder' ),
							$filter
						);
					}
				}
			}

			$attrs = self::portable_value( $attrs, $where, $problems, $changed );
			foreach ( $block['innerContent'] as $position => $chunk ) {
				if ( is_string( $chunk ) ) {
					$block['innerContent'][ $position ] = self::portable_html( $chunk, $where, $problems, $changed );
				}
			}
			$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
			$block['attrs']     = $attrs;

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::portable_blocks( $block['innerBlocks'], $problems, $notes, $changed, $from );
			}

			$blocks[ $index ] = $block;
		}

		return $blocks;
	}

	/**
	 * The menu a Navigation block with no menu named shows: the most recent one published.
	 *
	 * @return int Its ID, or 0 when the site has none.
	 */
	private static function default_navigation() {
		$menus = get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return $menus ? (int) $menus[0] : 0;
	}

	/**
	 * A block's attributes with this site's address taken out of every string in them.
	 *
	 * @param mixed    $value    An attribute value.
	 * @param array    $where    The block's name and the pattern it was inlined from, for a
	 *                           refusal.
	 * @param string[] $problems Collects what could not be taken out.
	 * @param bool     $changed  Set true when anything was.
	 * @return mixed
	 */
	private static function portable_value( $value, $where, &$problems, &$changed ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::portable_value( $item, $where, $problems, $changed );
			}

			return $value;
		}

		return is_string( $value ) ? self::portable_text( $value, $where, $problems, $changed ) : $value;
	}

	/**
	 * A block's HTML with this site's address taken out, and the classes and attributes that
	 * name an attachment by its ID.
	 *
	 * @param string   $html     A piece of a block's HTML.
	 * @param array    $where    The block's name and the pattern it was inlined from, for a
	 *                           refusal.
	 * @param string[] $problems Collects what could not be taken out.
	 * @param bool     $changed  Set true when anything was.
	 * @return string
	 */
	private static function portable_html( $html, $where, &$problems, &$changed ) {
		$clean = (string) preg_replace( array( '/\s*\bwp-image-\d+\b/', '/\s+class="\s*"/', '/\s+data-id="\d+"/' ), '', $html );
		if ( $clean !== $html ) {
			$changed = true;
		}

		return self::portable_text( $clean, $where, $problems, $changed );
	}

	/**
	 * Text with each address on this site made a path, or reported when it is a file here.
	 *
	 * @param string   $text     A string from a block.
	 * @param array    $where    The block's name and the pattern it was inlined from, for a
	 *                           refusal.
	 * @param string[] $problems Collects what could not be taken out.
	 * @param bool     $changed  Set true when anything was.
	 * @return string
	 */
	private static function portable_text( $text, $where, &$problems, &$changed ) {
		if ( false === strpos( $text, '://' ) ) {
			return $text;
		}

		$hosts = array();
		foreach ( array( home_url(), site_url() ) as $address ) {
			$parts = wp_parse_url( $address );
			if ( ! empty( $parts['host'] ) ) {
				$hosts[ $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) ] = true;
			}
		}
		if ( ! $hosts ) {
			return $text;
		}

		$files = array();
		foreach ( array( content_url(), includes_url(), admin_url() ) as $address ) {
			$files[] = trailingslashit( (string) wp_parse_url( $address, PHP_URL_PATH ) );
		}

		$pattern = '#https?://(?:' . implode( '|', array_map( 'preg_quote', array_keys( $hosts ) ) ) . ')(?![\w.:-])([^\s"\'<>\\\\)]*)#i';

		return (string) preg_replace_callback(
			$pattern,
			static function ( $found ) use ( $files, $where, &$problems, &$changed ) {
				$path = '' === $found[1] ? '/' : $found[1];

				foreach ( $files as $prefix ) {
					if ( 0 !== strpos( $path, $prefix ) ) {
						continue;
					}

					$problems[] = '' === $where[1]
						? sprintf(
							/* translators: 1: block name, 2: a URL on this site. */
							__( 'A %1$s block points at a file on this site, %2$s. A template file is plain HTML and has no way to reach the media library or the theme’s own folder; put it in a pattern, which Pattern Builder saves with its images, and place the pattern here.', 'pattern-builder' ),
							$where[0],
							$found[0]
						)
						: sprintf(
							/* translators: 1: pattern slug, 2: block name, 3: a URL on this site. */
							__( 'The blocks placed from the pattern %1$s no longer match it, so they would be written as a copy, and a %2$s block in the copy points at a file on this site, %3$s, which plain HTML has no way to reach. Undo the change to those blocks, or make it to the pattern itself in Pattern Builder.', 'pattern-builder' ),
							$where[1],
							$where[0],
							$found[0]
						);

					return $found[0];
				}

				$changed = true;

				return $path;
			},
			$text
		);
	}

	/**
	 * Every named block in a tree, depth first.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	private static function every_block( $blocks ) {
		$found = array();

		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}

			$found[] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::every_block( $block['innerBlocks'] ) );
			}
		}

		return $found;
	}
}
