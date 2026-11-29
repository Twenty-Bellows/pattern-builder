<?php

namespace TwentyBellows\PatternBuilder;

use WP_Error;

/**
 * Converts between local patterns (theme files / wp_block posts) and the Portable Pattern
 * Package (PBP) wire format used by patternbuilderwp.com.
 */
class Pattern_Builder_Cloud_Porter {
	/**
	 * File store instance.
	 *
	 * @var Pattern_File_Store
	 */
	private $store;

	/**
	 * Set up the file store the porter reads and writes through.
	 */
	public function __construct() {
		$this->store = new Pattern_File_Store();
	}

	/**
	 * Export a local pattern to PBP form.
	 *
	 * @param string     $type 'theme' or 'user'.
	 * @param string|int $id Theme pattern name or wp_block post ID.
	 * @param string     $target_namespace Target `{handle}/{collection}` to point this
	 * pattern's references at, or '' to leave them.
	 * @return array|WP_Error { pbp: array, files: array (key => path) }
	 */
	public function export_local( $type, $id, $target_namespace = '' ) {
		$pattern = $this->load_local( $type, $id );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}

		$content = (string) $pattern->content;
		$files   = array();
		$assets  = array();

		$collected = $this->collect_local_assets( $content );
		if ( is_wp_error( $collected ) ) {
			return $collected;
		}

		foreach ( $collected as $url => $info ) {
			$content = str_replace( $url, 'pbp-asset://' . $info['key'], $content );

			$files[ $info['key'] ]  = $info['path'];
			$assets[ $info['key'] ] = array(
				'key'      => $info['key'],
				'mime'     => $info['mime'],
				'filename' => basename( $info['path'] ),
			);
		}

		$content = Pattern_File_Store::replace_home_links(
			$content,
			home_url(),
			static function ( $path ) {
				return 'pbp-home:' . $path;
			}
		);

		$content    = $this->strip_attachment_identity( $content );
		$variations = Pattern_Builder_Block_Style_Variations::carried_by( $content );
		if ( is_wp_error( $variations ) ) {
			return $variations;
		}
		if ( '' !== $target_namespace ) {
			$content                      = self::rewrite_references( $content, $target_namespace );
			list( $content, $variations ) = self::rewrite_variations( $content, $variations, $target_namespace );
		}

		$slug = $pattern->name ? basename( (string) $pattern->name ) : sanitize_title( $pattern->title );

		$pbp = array(
			'format'             => 'pbp/1',
			'title'              => $pattern->title,
			'slug'               => $slug,
			'description'        => (string) $pattern->description,
			'keywords'           => array_values( (array) $pattern->keywords ),
			'inserterCategories' => array_values( (array) $pattern->categories ),
			'viewportWidth'      => (int) $pattern->viewportWidth, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'synced'             => (bool) $pattern->synced,
			'blockTypes'         => array_values( (array) $pattern->blockTypes ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'postTypes'          => array_values( (array) $pattern->postTypes ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'templateTypes'      => array_values( (array) $pattern->templateTypes ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			'content'            => $content,
			'assets'             => array_values( $assets ),
			'tokens'             => Pattern_Builder_Cloud_Tokens::collect_tree( (string) $pattern->content ),
			'variations'         => $variations,
			'origin'             => array(
				'site'    => home_url(),
				'kind'    => $type,
				// Only a cloud name travels. The service resolves an origin to a pattern page
				// and links it, so a name it cannot hold — a plugin's, which carries a scheme —
				// would publish a link to nothing.
				'pattern' => Pattern_File_Store::is_cloud_origin( $pattern->origin ) ? (string) $pattern->origin : '',
			),
		);

		return array(
			'pbp'   => $pbp,
			'files' => $files,
		);
	}

	/**
	 * A local pattern, by type and identifier.
	 *
	 * @param string     $type 'theme' or 'user'.
	 * @param string|int $id Local identifier.
	 * @return Abstract_Pattern|WP_Error
	 */
	public function local_pattern( $type, $id ) {
		return $this->load_local( $type, $id );
	}

	/**
	 * The patterns a piece of markup references, at any depth.
	 *
	 * @param string $content Block markup.
	 * @return string[] Referenced pattern names, deduplicated, in document order.
	 */
	public static function references_of( $content ) {
		return Pattern_File_Store::references_of( $content );
	}

	/**
	 * A local pattern and everything it references, leaves first.
	 *
	 * @param string     $type 'theme' or 'user'.
	 * @param string|int $id Local identifier.
	 * @return array|WP_Error { order: array of { type, id, name }, missing: string[] }
	 */
	public function local_tree( $type, $id ) {
		$root = $this->load_local( $type, $id );
		if ( is_wp_error( $root ) ) {
			return $root;
		}

		$order   = array();
		$missing = array();
		$seen    = array();
		$walk    = function ( $pattern, $member_type, $member_id, $path ) use ( &$walk, &$order, &$missing, &$seen ) {
			foreach ( self::references_of( (string) $pattern->content ) as $reference ) {
				if ( in_array( $reference, $path, true ) ) {
					return new WP_Error(
						'pb_cloud_reference_cycle',
						sprintf(
							/* translators: %s: the chain of pattern names that loops. */
							__( 'These patterns reference each other in a loop, so there is no order to upload them in: %s', 'pattern-builder' ),
							implode( ' → ', array_merge( $path, array( $reference ) ) )
						),
						array( 'status' => 400 )
					);
				}

				if ( isset( $seen[ $reference ] ) ) {
					continue;
				}
				$seen[ $reference ] = true;

				$dependency = $this->store->find_theme_pattern( $reference );
				if ( ! $dependency ) {
					$missing[] = $reference;
					continue;
				}

				$deeper = $walk( $dependency, 'theme', $reference, array_merge( $path, array( $reference ) ) );
				if ( is_wp_error( $deeper ) ) {
					return $deeper;
				}
			}

			$order[] = array(
				'type' => $member_type,
				'id'   => $member_id,
				'name' => (string) $pattern->name,
			);

			return true;
		};

		$walked = $walk( $root, $type, $id, array( (string) $root->name ) );
		if ( is_wp_error( $walked ) ) {
			return $walked;
		}

		if ( $missing ) {
			// A reference a plugin answers to is not missing here — it is missing everywhere
			// else, which is what stops the upload. Saying so is the difference between an
			// error the user can act on and one that looks like a bug.
			$from_plugin = array_values(
				array_filter(
					$missing,
					function ( $name ) {
						return null !== $this->store->find_plugin_pattern( $name );
					}
				)
			);

			return new WP_Error(
				'pb_cloud_reference_missing',
				$from_plugin === $missing
					? sprintf(
						/* translators: %s: comma-separated list of pattern names. */
						__( 'This pattern uses patterns a plugin registers, which cannot travel with it: %s. Copy this pattern from the Plugin tab instead — that brings the patterns it uses into your theme, where they can be uploaded.', 'pattern-builder' ),
						implode( ', ', $missing )
					)
					: sprintf(
						/* translators: %s: comma-separated list of pattern names. */
						__( 'This pattern uses patterns that are not on this site: %s', 'pattern-builder' ),
						implode( ', ', $missing )
					),
				array(
					'status'     => 400,
					'missing'    => $missing,
					'fromPlugin' => $from_plugin,
				)
			);
		}

		return array(
			'order'   => $order,
			'missing' => $missing,
		);
	}

	/**
	 * Point a pattern's references at a namespace.
	 *
	 * @param string $content Block markup.
	 * @param string $target_namespace The target `{handle}/{collection}`.
	 * @return string
	 */
	public static function rewrite_references( $content, $target_namespace ) {
		foreach ( self::references_of( $content ) as $reference ) {
			$segments = explode( '/', $reference );
			$slug     = end( $segments );

			$content = preg_replace(
				'/("slug"\s*:\s*)"' . preg_quote( $reference, '/' ) . '"/',
				'$1"' . $target_namespace . '/' . $slug . '"',
				$content
			);
		}

		return $content;
	}

	/**
	 * Point a pattern's block style variations at the collection carrying it.
	 *
	 * @param string $content Block markup.
	 * @param array  $variations The definitions travelling with it.
	 * @param string $target_namespace The target `{handle}/{collection}`.
	 * @return array [ $content, $variations ]
	 */
	public static function rewrite_variations( $content, $variations, $target_namespace ) {
		$prefix = str_replace( '/', '-', trim( $target_namespace, '/' ) );
		if ( '' === $prefix || ! $variations ) {
			return array( $content, $variations );
		}

		$renamed = array();
		foreach ( $variations as $variation ) {
			$from    = (string) $variation['slug'];
			$to      = $prefix . '-' . $from;
			$content = preg_replace(
				'/\bis-style-' . preg_quote( $from, '/' ) . '(?![a-z0-9-])/',
				'is-style-' . $to,
				$content
			);

			$variation['slug'] = $to;
			$renamed[]         = $variation;
		}
		foreach ( $renamed as $index => $variation ) {
			if ( isset( $variation['styles']['css'] ) && is_string( $variation['styles']['css'] ) ) {
				$renamed[ $index ]['styles']['css'] = self::rename_variations_in_css( $variation['styles']['css'], $variations, $prefix );
			}

			// A block placed inside the variation can carry CSS of its own, which can name a variation too.
			if ( isset( $variation['styles']['blocks'] ) && is_array( $variation['styles']['blocks'] ) ) {
				foreach ( $variation['styles']['blocks'] as $name => $block ) {
					if ( is_array( $block ) && isset( $block['css'] ) && is_string( $block['css'] ) ) {
						$renamed[ $index ]['styles']['blocks'][ $name ]['css'] = self::rename_variations_in_css( $block['css'], $variations, $prefix );
					}
				}
			}
		}

		return array( $content, $renamed );
	}

	/**
	 * Stamp the collection onto every travelling variation's class a CSS string names.
	 *
	 * @param string $css A variation's CSS.
	 * @param array  $variations The definitions travelling with it, under their own slugs.
	 * @param string $prefix The collection, as a slug prefix.
	 * @return string
	 */
	private static function rename_variations_in_css( $css, $variations, $prefix ) {
		foreach ( $variations as $original ) {
			$from = (string) $original['slug'];
			$css  = preg_replace(
				'/\bis-style-' . preg_quote( $from, '/' ) . '(?![a-z0-9-])/',
				'is-style-' . $prefix . '-' . $from,
				$css
			);
		}

		return $css;
	}

	/**
	 * Record on a local pattern which cloud pattern is its copy, or forget it — the
	 * `Cloud:` header or its post meta.
	 *
	 * @param string     $type 'theme' or 'user'.
	 * @param string|int $id Local identifier.
	 * @param string     $name `{handle}/{collection}/{slug}`, or '' to forget.
	 * @return true|WP_Error
	 */
	public function remember_cloud_copy( $type, $id, $name ) {
		$pattern = $this->load_local( $type, $id );
		if ( is_wp_error( $pattern ) ) {
			return $pattern;
		}
		return $this->store->set_cloud_reference( $pattern, $name );
	}

	/**
	 * Import a PBP as a local pattern.
	 *
	 * @param array  $pbp Package from the service.
	 * @param string $destination 'user' or 'theme'.
	 * @param array  $collection The cloud collection it came from, as { owner, slug, title
	 * }, or empty.
	 * @return array|WP_Error { type: string, id: string|int, title: string }
	 */
	public function import_pbp( $pbp, $destination, $collection = array() ) {
		if ( ! is_array( $pbp ) || empty( $pbp['content'] ) || empty( $pbp['title'] ) ) {
			return new WP_Error( 'pb_cloud_bad_package', __( 'The downloaded pattern package is malformed.', 'pattern-builder' ), array( 'status' => 502 ) );
		}

		$content = (string) $pbp['content'];

		$attachments = array();

		if ( ! empty( $pbp['assets'] ) && is_array( $pbp['assets'] ) ) {
			foreach ( $pbp['assets'] as $asset ) {
				if ( empty( $asset['key'] ) || empty( $asset['url'] ) ) {
					continue;
				}
				$imported = $this->import_asset( $asset );
				if ( is_wp_error( $imported ) ) {
					return $imported;
				}
				$local_url                 = $imported['url'];
				$attachments[ $local_url ] = $imported['id'];
				$content                   = str_replace(
					array( 'pbp-asset://' . $asset['key'], 'pbp-asset:\/\/' . $asset['key'] ),
					array( $local_url, str_replace( '/', '\/', $local_url ) ),
					$content
				);
			}
		}

		if ( false !== strpos( $content, 'pbp-asset:' ) ) {
			return new WP_Error( 'pb_cloud_missing_asset', __( 'The downloaded pattern references an asset that was not delivered.', 'pattern-builder' ), array( 'status' => 502 ) );
		}

		// The service can hand a block's attributes back with their slashes escaped, as the
		// asset placeholders above allow for, so a home link is read in either spelling.
		$content = preg_replace_callback(
			'/pbp-home:(?:\\\\\/|[A-Za-z0-9\/._~%#-])*/',
			static function ( $matches ) {
				return str_replace( '\\/', '/', $matches[0] );
			},
			$content
		);

		// A theme pattern gets its home_url() call back from the save, which restores it.
		$content = Pattern_File_Store::replace_home_links( $content, 'pbp-home:', 'home_url' );

		if ( false !== strpos( $content, 'pbp-home:' ) ) {
			return new WP_Error( 'pb_cloud_bad_home_link', __( 'The downloaded pattern links to a page of this site in a form Pattern Builder cannot read.', 'pattern-builder' ), array( 'status' => 502 ) );
		}

		// Never trust the wire, even our own service.
		$content = $this->sanitize_content( $content );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$title       = sanitize_text_field( (string) $pbp['title'] );
		$slug        = sanitize_title( ! empty( $pbp['slug'] ) ? (string) $pbp['slug'] : $title );
		$description = sanitize_textarea_field( isset( $pbp['description'] ) ? (string) $pbp['description'] : '' );
		$categories  = array_map( 'sanitize_text_field', isset( $pbp['inserterCategories'] ) && is_array( $pbp['inserterCategories'] ) ? $pbp['inserterCategories'] : array() );
		$synced      = ! empty( $pbp['synced'] );
		$collection  = Pattern_Builder_Cloud::describe_collection( $collection );
		$labels      = array();
		if ( $collection ) {
			$collection_category = Pattern_Builder_Cloud::collection_category_slug( $collection['owner'], $collection['slug'] );
			$categories[]        = $collection_category;
			$categories          = array_values( array_unique( $categories ) );
			$labels              = array( $collection_category => $collection['title'] );
		}

		$origin = $this->origin_for( $pbp );
		$cloud  = self::cloud_name_of_package( $pbp );

		if ( 'theme' === $destination ) {
			// A theme pattern's category has to be one the theme declares, or it goes when this
			// plugin does. Asked before the pattern is written and declared after, so a pattern
			// that could not be written leaves no category behind.
			$declarable = $labels ? Pattern_Builder_Theme_Categories::plan( $labels ) : true;
			if ( is_wp_error( $declarable ) ) {
				return $declarable;
			}

			$imported = $this->import_as_theme_pattern( $pbp, $title, $this->install_name( $pbp, $slug ), $description, $categories, $synced, $content, $origin, $cloud );

			if ( $labels && ! is_wp_error( $imported ) ) {
				Pattern_Builder_Theme_Categories::add( $labels );
			}

			return $imported;
		}
		$content = $this->attach_media_library_ids( $content, $attachments );

		return $this->import_as_user_pattern( $title, $slug, $description, $categories, $synced, $content, $origin, $cloud, $labels );
	}

	/**
	 * A package's cloud name, when it carries a whole one.
	 *
	 * @param array $pbp Package.
	 * @return string `{handle}/{collection}/{slug}`, or ''.
	 */
	private static function cloud_name_of_package( $pbp ) {
		$segments = array_map(
			static function ( $segment ) {
				return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $segment ) );
			},
			explode( '/', isset( $pbp['namespace'] ) ? (string) $pbp['namespace'] : '' )
		);

		return 3 === count( $segments ) && 3 === count( array_filter( $segments, 'strlen' ) ) ? implode( '/', $segments ) : '';
	}

	/**
	 * Load a local pattern as an Abstract_Pattern.
	 *
	 * @param string     $type 'theme' or 'user'.
	 * @param string|int $id Local identifier.
	 * @return Abstract_Pattern|WP_Error
	 */
	private function load_local( $type, $id ) {
		if ( 'theme' === $type ) {
			$pattern = $this->store->find_theme_pattern( (string) $id );
			if ( ! $pattern ) {
				return new WP_Error( 'pb_cloud_not_found', __( 'Theme pattern not found.', 'pattern-builder' ), array( 'status' => 404 ) );
			}
			return $pattern;
		}

		$post = get_post( (int) $id );
		if ( ! $post || 'wp_block' !== $post->post_type ) {
			return new WP_Error( 'pb_cloud_not_found', __( 'User pattern not found.', 'pattern-builder' ), array( 'status' => 404 ) );
		}
		return Abstract_Pattern::from_post( $post );
	}

	/**
	 * The image types a package may carry — the service accepts these and nothing else
	 * (mirrors PBP::allowed_asset_mimes on the service).
	 *
	 * @return string[]
	 */
	private function bundleable_mimes() {
		return array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
	}

	/**
	 * Find every image the pattern points at and resolve it to a file on disk, so it can
	 * travel with the package as a `pbp-asset://` placeholder.
	 *
	 * @param string $content Block markup.
	 * @return array|WP_Error url => { key, path, mime }
	 */
	private function collect_local_assets( $content ) {
		$images = '(?:jpg|jpeg|png|gif|webp)';
		preg_match_all( '/(?:src="|url\(\s*[\'"]?)(https?:(?:\\?\/|\/)[^"\')]+)/i', $content, $required );
		preg_match_all( '/"url"\s*:\s*"(https?:(?:\\?\/|\/)[^"]+)"/i', $content, $attributes );
		foreach ( $attributes[1] as $attribute_url ) {
			if ( $this->is_media_url( str_replace( '\\/', '/', $attribute_url ) ) ) {
				$required[1][] = $attribute_url;
			}
		}
		preg_match_all( '/href="(https?:\/\/[^"]+\.' . $images . '(?:\?[^"]*)?)"/i', $content, $links );

		$assets = array();

		foreach ( array_unique( $required[1] ) as $raw ) {
			$url = str_replace( '\/', '/', $raw );

			$path = $this->url_to_path( $url );
			if ( is_wp_error( $path ) ) {
				return $path;
			}

			$mime = wp_check_filetype( basename( strtok( $path, '?' ) ) )['type'];
			if ( ! in_array( $mime, $this->bundleable_mimes(), true ) ) {
				return new WP_Error(
					'pb_cloud_unsupported_asset',
					sprintf(
						/* translators: %s: image URL. */
						__( 'Patterns can only carry JPEG, PNG, GIF, and WebP images, and this one references something else: %s', 'pattern-builder' ),
						$url
					),
					array( 'status' => 400 )
				);
			}

			$assets[ $url ] = $this->describe_asset( $url, $path, $mime );
		}

		foreach ( array_unique( $links[1] ) as $url ) {
			if ( isset( $assets[ $url ] ) ) {
				continue;
			}

			$path = $this->url_to_path( $url );
			if ( is_wp_error( $path ) ) {
				continue;
			}

			$mime = wp_check_filetype( basename( strtok( $path, '?' ) ) )['type'];
			if ( in_array( $mime, $this->bundleable_mimes(), true ) ) {
				$assets[ $url ] = $this->describe_asset( $url, $path, $mime );
			}
		}

		return $assets;
	}

	/**
	 * Media blocks and the attributes that name a local attachment.
	 *
	 * @return array Block name => attribute keys.
	 */
	private function attachment_attributes() {
		return array(
			'core/image'      => array( 'id' ),
			'core/cover'      => array( 'id' ),
			'core/media-text' => array( 'mediaId' ),
			'core/video'      => array( 'id' ),
			'core/audio'      => array( 'id' ),
			'core/gallery'    => array( 'ids' ),
		);
	}

	/**
	 * Forget which attachment an image was here.
	 *
	 * @param string $content Block markup.
	 * @return string
	 */
	private function strip_attachment_identity( $content ) {
		$blocks = implode( '|', array_map( 'preg_quote', array_keys( $this->attachment_attributes() ) ) );
		$blocks = str_replace( 'core/', '', $blocks );

		$content = preg_replace_callback(
			'/<!--\s+wp:(' . $blocks . ')\s+(\{.*?\})\s+(\/?)-->/s',
			function ( $matches ) {
				$attributes = json_decode( $matches[2], true );
				if ( ! is_array( $attributes ) ) {
					return $matches[0];
				}

				foreach ( $this->attachment_attributes()[ 'core/' . $matches[1] ] as $key ) {
					unset( $attributes[ $key ] );
				}
				return $attributes
					? '<!-- wp:' . $matches[1] . ' ' . serialize_block_attributes( $attributes ) . ' ' . $matches[3] . '-->'
					: '<!-- wp:' . $matches[1] . ' ' . $matches[3] . '-->';
			},
			$content
		);
		$content = preg_replace( '/\s*\bwp-image-\d+\b/', '', $content );
		$content = preg_replace( '/\s+class="\s*"/', '', $content );
		$content = preg_replace( '/\s+data-id="\d+"/', '', $content );

		return $content;
	}

	/**
	 * Name the attachments a downloaded pattern's images just became.
	 *
	 * @param string $content Block markup, placeholders already resolved.
	 * @param array  $attachments Local URL => attachment id.
	 * @return string
	 */
	private function attach_media_library_ids( $content, $attachments ) {
		if ( ! $attachments ) {
			return $content;
		}

		$blocks  = $this->name_attachments_in_blocks( parse_blocks( $content ), $attachments );
		$content = serialize_blocks( $blocks );
		$images  = new \WP_HTML_Tag_Processor( $content );
		while ( $images->next_tag( 'img' ) ) {
			$src = $images->get_attribute( 'src' );
			if ( is_string( $src ) && isset( $attachments[ $src ] ) ) {
				$images->add_class( 'wp-image-' . $attachments[ $src ] );
			}
		}

		return $images->get_updated_html();
	}

	/**
	 * Set the attachment attribute on every media block that shows one of these images,
	 * innermost blocks included.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $attachments Local URL => attachment id.
	 * @return array
	 */
	private function name_attachments_in_blocks( $blocks, $attachments ) {
		foreach ( $blocks as &$block ) {
			$keys = isset( $this->attachment_attributes()[ $block['blockName'] ] )
				? $this->attachment_attributes()[ $block['blockName'] ]
				: array();

			foreach ( $keys as $key ) {
				if ( 'ids' === $key ) {
					continue;
				}

				$id = $this->attachment_shown_by( $block, $attachments );
				if ( $id ) {
					$block['attrs'][ $key ] = $id;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->name_attachments_in_blocks( $block['innerBlocks'], $attachments );
			}
		}

		return $blocks;
	}

	/**
	 * The attachment a media block shows, by the URL in its own markup or in its `url`
	 * attribute — never one an inner block brought with it.
	 *
	 * @param array $block One parsed block.
	 * @param array $attachments Local URL => attachment id.
	 * @return int 0 when the block shows none of them.
	 */
	private function attachment_shown_by( $block, $attachments ) {
		if ( ! empty( $block['attrs']['url'] ) && isset( $attachments[ $block['attrs']['url'] ] ) ) {
			return $attachments[ $block['attrs']['url'] ];
		}

		$own_markup = implode(
			'',
			array_filter(
				$block['innerContent'],
				static function ( $chunk ) {
					return is_string( $chunk );
				}
			)
		);

		$images = new \WP_HTML_Tag_Processor( $own_markup );
		while ( $images->next_tag( 'img' ) ) {
			$src = $images->get_attribute( 'src' );
			if ( is_string( $src ) && isset( $attachments[ $src ] ) ) {
				return $attachments[ $src ];
			}
		}

		return 0;
	}

	/**
	 * Whether a URL names a media file, by its extension.
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	private function is_media_url( $url ) {
		$path = (string) wp_parse_url( strtok( $url, '?' ), PHP_URL_PATH );

		return (bool) preg_match( '/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?|mp4|m4v|webm|ogv|ogg|mp3|wav|m4a|mov)$/i', $path );
	}

	/**
	 * The package entry for one resolved asset.
	 *
	 * @param string $url The URL as it appears in the markup.
	 * @param string $path The file on disk.
	 * @param string $mime The file's MIME type.
	 * @return array
	 */
	private function describe_asset( $url, $path, $mime ) {
		$name = sanitize_key( preg_replace( '/\.[^.]+$/', '', basename( strtok( $path, '?' ) ) ) );
		$name = preg_replace( '/[^a-z0-9_\-]/', '', str_replace( '.', '-', $name ) );

		return array(
			'key'  => substr( $name, 0, 60 ) . '-' . substr( md5( $url ), 0, 6 ),
			'path' => $path,
			'mime' => $mime,
		);
	}

	/**
	 * Map a URL to the file it names on this site.
	 *
	 * @param string $url Image URL.
	 * @return string|WP_Error
	 */
	private function url_to_path( $url ) {
		$parts = wp_parse_url( strtok( $url, '?' ) );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path  = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '';

		if ( $host && ! in_array( $host, $this->local_hosts(), true ) ) {
			return new WP_Error(
				'pb_cloud_foreign_asset_source',
				sprintf(
					/* translators: %s: image URL. */
					__( 'The pattern points at an image hosted on another site, which cannot be uploaded with it: %s. Add the image to this site’s media library and use it in the pattern.', 'pattern-builder' ),
					$url
				),
				array( 'status' => 400 )
			);
		}

		$uploads = wp_get_upload_dir();
		$roots   = array(
			$uploads['baseurl']            => $uploads['basedir'],
			get_stylesheet_directory_uri() => get_stylesheet_directory(),
			get_template_directory_uri()   => get_template_directory(),
			content_url()                  => WP_CONTENT_DIR,
		);

		foreach ( $roots as $base_url => $dir ) {
			$base = untrailingslashit( (string) wp_parse_url( $base_url, PHP_URL_PATH ) );

			if ( '' === $base || 0 !== strpos( $path, $base . '/' ) ) {
				continue;
			}
			$candidate = realpath( untrailingslashit( $dir ) . substr( $path, strlen( $base ) ) );
			$root      = realpath( $dir );

			if ( $candidate && $root && 0 === strpos( $candidate, $root ) && is_file( $candidate ) ) {
				return $candidate;
			}
		}

		return new WP_Error(
			'pb_cloud_unresolvable_asset',
			sprintf(
				/* translators: %s: image URL. */
				__( 'The pattern references an image that could not be found on this site: %s', 'pattern-builder' ),
				$url
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * The hostnames that mean "this site".
	 *
	 * @return string[]
	 */
	private function local_hosts() {
		$hosts = array_map(
			static function ( $base ) {
				return strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
			},
			array(
				home_url(),
				site_url(),
				content_url(),
				get_stylesheet_directory_uri(),
				get_template_directory_uri(),
				wp_get_upload_dir()['baseurl'],
			)
		);

		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	/**
	 * Fetch one package asset from the service into the media library.
	 *
	 * @param array $asset Asset entry (key, url, filename, mime).
	 * @return string|WP_Error The local attachment URL.
	 */
	private function import_asset( $asset ) {
		$url = (string) $asset['url'];

		/**
		 * Pre-empt the remote fetch (tests, mirrors).
		 *
		 * @param string|null $path Local file path or null.
		 * @param array       $asset Asset entry.
		 */
		$pre = apply_filters( 'pattern_builder_cloud_pre_fetch_asset', null, $asset );

		if ( null === $pre ) {
			/*
			 * Always fetch from the configured service origin: packages name
			 * the origin the service self-identifies as, which can differ
			 * (dev setups, proxies). A foreign URL 404s at the service
			 * instead of being followed.
			 */
			$service = wp_parse_url( Pattern_Builder_Cloud::service_url() );
			$parts   = wp_parse_url( $url );
			if ( empty( $service['host'] ) || empty( $parts['path'] ) || 0 !== strpos( $parts['path'], '/' ) ) {
				return new WP_Error( 'pb_cloud_foreign_asset', __( 'The pattern package referenced an asset outside the pattern service.', 'pattern-builder' ), array( 'status' => 502 ) );
			}

			$fetch = ( isset( $service['scheme'] ) ? $service['scheme'] : 'http' ) . '://' . $service['host']
				. ( isset( $service['port'] ) ? ':' . $service['port'] : '' )
				. $parts['path']
				. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );

			require_once ABSPATH . 'wp-admin/includes/file.php';
			$temp = download_url( $fetch, 60 );
			if ( is_wp_error( $temp ) ) {
				return new WP_Error( 'pb_cloud_asset_failed', __( 'Could not download a pattern image from the service.', 'pattern-builder' ), array( 'status' => 502 ) );
			}
		} else {
			$temp_copy = wp_tempnam( basename( $pre ) );
			copy( $pre, $temp_copy );
			$temp = $temp_copy;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$filename = ! empty( $asset['filename'] ) ? sanitize_file_name( $asset['filename'] ) : sanitize_file_name( $asset['key'] . '.png' );

		$attachment_id = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => $temp,
				'error'    => 0,
				'size'     => filesize( $temp ),
			)
		);

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		return array(
			'id'  => (int) $attachment_id,
			'url' => wp_get_attachment_url( $attachment_id ),
		);
	}

	/**
	 * Defense-in-depth sanitization of downloaded markup.
	 *
	 * @param string $content Markup (local URLs already in place).
	 * @return string|WP_Error
	 */
	private function sanitize_content( $content ) {
		$decoded = html_entity_decode( $content, ENT_QUOTES );
		$folded  = strtolower( preg_replace( '/[\s\x00-\x1f]+/', '', $decoded ) );
		if ( false !== strpos( $folded, 'javascript:' ) || false !== strpos( $folded, 'vbscript:' ) ) {
			return new WP_Error( 'pb_cloud_unsafe_content', __( 'The downloaded pattern contained unsafe content and was rejected.', 'pattern-builder' ), array( 'status' => 502 ) );
		}

		return wp_kses_post( $content );
	}

	/**
	 * Land a package as a wp_block user pattern.
	 *
	 * @param string   $title Title.
	 * @param string   $slug Slug.
	 * @param string   $description Description.
	 * @param string[] $categories Category names.
	 * @param bool     $synced Synced flag.
	 * @param string   $content Sanitized markup with local URLs.
	 * @param string   $origin Attribution to record, or ''.
	 * @param string   $cloud The cloud pattern this is a copy of, or ''.
	 * @param array    $labels Category slug => the name its term is created with.
	 * @return array|WP_Error
	 */
	private function import_as_user_pattern( $title, $slug, $description, $categories, $synced, $content, $origin = '', $cloud = '', $labels = array() ) {
		// wp_insert_post() takes slashed data, and block attributes are full of backslashes.
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_content' => $content,
					'post_excerpt' => $description,
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( $synced ) {
			delete_post_meta( $post_id, 'wp_pattern_sync_status' );
		} else {
			update_post_meta( $post_id, 'wp_pattern_sync_status', 'unsynced' );
		}

		if ( '' !== $origin ) {
			update_post_meta( $post_id, Pattern_File_Store::META_ORIGIN, $origin );
		}

		if ( '' !== $cloud ) {
			update_post_meta( $post_id, Pattern_File_Store::META_CLOUD, $cloud );
		}

		if ( ! empty( $categories ) ) {
			$term_ids = array();
			foreach ( $categories as $category ) {
				$term_ids[] = $this->pattern_category_term( $category, isset( $labels[ $category ] ) ? $labels[ $category ] : $category );
			}
			wp_set_object_terms( $post_id, array_filter( $term_ids ), 'wp_pattern_category', false );
		}

		return array(
			'type'  => 'user',
			'id'    => $post_id,
			'title' => $title,
		);
	}

	/**
	 * The wp_pattern_category term for a category name or slug, created when missing.
	 *
	 * @param string $category A category name or slug.
	 * @param string $name The name to create it with.
	 * @return int Term ID, or 0.
	 */
	private function pattern_category_term( $category, $name ) {
		$existing = get_term_by( 'slug', sanitize_title( $category ), 'wp_pattern_category' );
		if ( ! $existing ) {
			$existing = get_term_by( 'name', $category, 'wp_pattern_category' );
		}
		if ( $existing instanceof \WP_Term ) {
			return (int) $existing->term_id;
		}

		$created = wp_insert_term( wp_slash( $name ), 'wp_pattern_category', array( 'slug' => sanitize_title( $category ) ) );
		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	/**
	 * Install a whole cloud collection onto this site.
	 *
	 * @param int    $owner The collection owner's account id.
	 * @param string $slug The collection's plain slug.
	 * @param string $destination 'user' or 'theme'.
	 * @param string $tokens 'add' to write the design tokens this site lacks into the
	 * destination, 'skip' to leave them.
	 * @return array|WP_Error { collection, results: array, installed, skipped, failed }
	 */
	public function install_collection( $owner, $slug, $destination, $tokens = 'add' ) {
		$destination = 'theme' === $destination ? 'theme' : 'user';
		$owner       = (int) $owner;
		$slug        = sanitize_title( (string) $slug );

		$writable = self::guard_destination( $destination );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$collection = Pattern_Builder_Cloud::request( 'GET', "/directory/collections/{$owner}/{$slug}" );
		if ( is_wp_error( $collection ) ) {
			return $collection;
		}
		if ( empty( $collection['patterns'] ) || ! is_array( $collection['patterns'] ) ) {
			$collection['patterns'] = array();
		}

		$described = Pattern_Builder_Cloud::describe_collection( $collection );
		$installed = $this->store->cloud_names();
		$results   = array();
		$counts    = array(
			'installed' => 0,
			'skipped'   => 0,
			'failed'    => 0,
		);

		foreach ( $collection['patterns'] as $summary ) {
			$cloud_id = isset( $summary['id'] ) ? (int) $summary['id'] : 0;
			$name     = Pattern_Builder_Cloud::name_of( $summary );
			$title    = isset( $summary['title'] ) ? (string) $summary['title'] : '';
			$result   = array(
				'cloudId' => $cloud_id,
				'title'   => $title,
			);

			if ( '' !== $name && isset( $installed[ $name ] ) ) {
				$result['status'] = 'skipped';
				$result['type']   = $installed[ $name ]['type'];
				$result['id']     = $installed[ $name ]['id'];
				++$counts['skipped'];
				$results[] = $result;
				continue;
			}

			$outcome = $this->install_cloud_pattern( $cloud_id, $destination, 'add' === $tokens, $described );
			if ( is_wp_error( $outcome ) ) {
				$result['status']  = 'failed';
				$result['message'] = $outcome->get_error_message();
				++$counts['failed'];
			} else {
				$result['status'] = 'installed';
				$result['type']   = $outcome['type'];
				$result['id']     = $outcome['id'];
				++$counts['installed'];
				if ( '' !== $name ) {
					$installed[ $name ] = array(
						'type'  => $outcome['type'],
						'id'    => $outcome['id'],
						'title' => $title,
					);
				}
				foreach ( (array) $outcome['dependencies'] as $dependency ) {
					if ( ! isset( $installed[ $dependency ] ) ) {
						$installed[ $dependency ] = array(
							'type'  => 'theme',
							'id'    => $dependency,
							'title' => $dependency,
						);
					}
				}
			}
			$results[] = $result;
		}

		unset( $collection['patterns'] );

		return array_merge(
			array(
				'collection' => $collection,
				'results'    => $results,
			),
			$counts
		);
	}

	/**
	 * This site's WordPress version, without a release suffix.
	 *
	 * @return string
	 */
	public static function wordpress_version() {
		return preg_replace( '/[-+].*$/', '', (string) get_bloginfo( 'version' ) );
	}

	/**
	 * Whether this WordPress is too old for what a package carries.
	 *
	 * @param array $pbp A Portable Pattern Package.
	 * @return WP_Error|null An error naming both versions, or null.
	 */
	public static function version_problem( $pbp ) {
		$needs = isset( $pbp['minWordPress'] ) ? trim( (string) $pbp['minWordPress'] ) : '';
		if ( '' === $needs ) {
			return null;
		}

		$have = self::wordpress_version();
		if ( version_compare( $have, $needs, '>=' ) ) {
			return null;
		}

		return new WP_Error(
			'pb_cloud_needs_newer_wordpress',
			sprintf(
				/* translators: 1: required WordPress version, 2: this site's WordPress version. */
				__( 'This pattern needs WordPress %1$s or newer, and this site runs %2$s. Update WordPress and install it again.', 'pattern-builder' ),
				$needs,
				$have
			),
			array(
				'status'       => 409,
				'minWordPress' => $needs,
				'wordPress'    => $have,
			)
		);
	}

	/**
	 * Download one directory pattern and land it here: the single-pattern path the REST
	 * route and install_collection() share.
	 *
	 * @param int    $cloud_id Cloud pattern ID.
	 * @param string $destination 'user' or 'theme'.
	 * @param bool   $add_tokens Whether to write the design tokens this site lacks.
	 * @param array  $collection { owner, slug, title } or empty.
	 * @param string $source 'directory' or 'library'.
	 * @param array  $seen Cloud ids already being installed, for the recursion.
	 * @return array|WP_Error { type, id, title, tokensWritten, dependencies }
	 */
	public function install_cloud_pattern( $cloud_id, $destination, $add_tokens, $collection = array(), $source = 'directory', $seen = array() ) {
		$cloud_id    = (int) $cloud_id;
		$destination = 'theme' === $destination ? 'theme' : 'user';
		$source      = 'library' === $source ? 'library' : 'directory';

		if ( ! $cloud_id ) {
			return new WP_Error( 'pb_cloud_bad_request', __( 'Which pattern?', 'pattern-builder' ), array( 'status' => 400 ) );
		}

		$writable = self::guard_destination( $destination );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}

		$pbp = Pattern_Builder_Cloud::request( 'POST', "/{$source}/patterns/{$cloud_id}/download" );
		if ( is_wp_error( $pbp ) ) {
			return $pbp;
		}
		$too_new = self::version_problem( $pbp );
		if ( $too_new ) {
			return $too_new;
		}
		$collection = Pattern_Builder_Cloud::describe_collection( $collection );
		if ( ! $collection && 'directory' === $source ) {
			$summary = Pattern_Builder_Cloud::request( 'GET', "/directory/patterns/{$cloud_id}" );
			if ( ! is_wp_error( $summary ) && ! empty( $summary['collection'] ) ) {
				$collection = Pattern_Builder_Cloud::describe_collection( $summary['collection'] );
			}
		}

		// Before the first write: the collection's category is declared in the theme.
		if ( 'theme' === $destination && $collection ) {
			$declarable = Pattern_Builder_Theme_Categories::plan(
				array( Pattern_Builder_Cloud::collection_category_slug( $collection['owner'], $collection['slug'] ) => $collection['title'] )
			);
			if ( is_wp_error( $declarable ) ) {
				return $declarable;
			}
		}

		$tokens_written = array();
		if ( $add_tokens && ! empty( $pbp['tokens'] ) ) {
			$tokens_written = Pattern_Builder_Cloud_Tokens::apply( $pbp['tokens'], $destination );
			if ( is_wp_error( $tokens_written ) ) {
				return $tokens_written;
			}
		}
		$variations_written = array();
		$variations_refused = array();
		if ( ! empty( $pbp['variations'] ) && is_array( $pbp['variations'] ) ) {
			foreach ( $pbp['variations'] as $variation ) {
				$installed = Pattern_Builder_Block_Style_Variations::install( $variation );
				if ( is_wp_error( $installed ) ) {
					// A user pattern lands in the database whether or not the theme can take the
					// style it wears, so a theme that cannot be written is reported, not fatal.
					if ( 'pb_variation_css_refused' !== $installed->get_error_code() && ! Pattern_Builder_Security::is_guard_error( $installed ) ) {
						return $installed;
					}

					$variations_refused[] = array(
						'slug'   => (string) $variation['slug'],
						'reason' => $installed->get_error_message(),
					);
					continue;
				}

				if ( 'written' === $installed ) {
					$variations_written[] = (string) $variation['slug'];
				}
			}
		}
		$dependencies = $this->install_dependencies( $pbp, $collection, $add_tokens, $source, $seen );
		if ( is_wp_error( $dependencies ) ) {
			return $dependencies;
		}

		$result = $this->import_pbp( $pbp, $destination, $collection );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['dependencies']      = $dependencies;
		$result['tokensWritten']     = $tokens_written;
		$result['variationsWritten'] = $variations_written;
		$result['variationsRefused'] = $variations_refused;
		return $result;
	}

	/**
	 * Whether an install into a destination can write what it has to, asked before anything
	 * is downloaded: an install into the theme is several files.
	 *
	 * @param string $destination 'user' or 'theme'.
	 * @return true|WP_Error
	 */
	private static function guard_destination( $destination ) {
		return 'theme' === $destination
			? Pattern_Builder_Security::guard_theme_write( get_stylesheet_directory() . '/patterns' )
			: true;
	}

	/**
	 * Install the patterns a downloaded package references, first.
	 *
	 * @param array  $pbp The package being installed.
	 * @param array  $collection { owner, slug, title } the pattern came from.
	 * @param bool   $add_tokens Whether to write missing design tokens.
	 * @param string $source 'directory' or 'library'.
	 * @param array  $seen Cloud ids already being installed.
	 * @return array|WP_Error Names installed, leaves first.
	 */
	private function install_dependencies( $pbp, $collection, $add_tokens, $source, $seen ) {
		$references = self::references_of( isset( $pbp['content'] ) ? (string) $pbp['content'] : '' );
		if ( ! $references ) {
			return array();
		}

		$members = $this->collection_members( $pbp, $collection, $source );
		if ( is_wp_error( $members ) ) {
			return $members;
		}

		$installed = array();

		foreach ( $references as $reference ) {
			if ( $this->store->find_theme_pattern( $reference ) ) {
				continue;
			}

			if ( empty( $members[ $reference ] ) ) {
				return new WP_Error(
					'pb_cloud_dependency_missing',
					sprintf(
						/* translators: %s: pattern name. */
						__( 'This pattern uses %s, which is not in the collection it came from.', 'pattern-builder' ),
						$reference
					),
					array( 'status' => 502 )
				);
			}

			$dependency_id = (int) $members[ $reference ];
			if ( isset( $seen[ $dependency_id ] ) ) {
				continue;
			}
			$seen[ $dependency_id ] = true;

			$outcome = $this->install_cloud_pattern( $dependency_id, 'theme', $add_tokens, $collection, $source, $seen );
			if ( is_wp_error( $outcome ) ) {
				return $outcome;
			}

			$installed   = array_merge( $installed, isset( $outcome['dependencies'] ) ? $outcome['dependencies'] : array() );
			$installed[] = $reference;
		}

		return $installed;
	}

	/**
	 * The patterns in the collection a package came from, as name => cloud id.
	 *
	 * @param array  $pbp The package whose references these answer.
	 * @param array  $collection { owner, slug } the pattern came from.
	 * @param string $source 'directory' or 'library'.
	 * @return array|WP_Error
	 */
	private function collection_members( $pbp, $collection, $source ) {
		if ( 'library' === $source ) {
			$id = $this->library_collection_id( $pbp );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$path = $id ? '/library/collections/' . $id : '';
		} else {
			$path = empty( $collection['slug'] ) ? '' : sprintf( '/directory/collections/%d/%s', (int) $collection['owner'], rawurlencode( (string) $collection['slug'] ) );
		}

		if ( '' === $path ) {
			return new WP_Error(
				'pb_cloud_dependencies_unknown',
				__( 'This pattern uses other patterns, but the service did not say which collection they are in.', 'pattern-builder' ),
				array( 'status' => 502 )
			);
		}

		$answer = Pattern_Builder_Cloud::request( 'GET', $path );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$members = array();
		foreach ( (array) ( $answer['patterns'] ?? array() ) as $pattern ) {
			if ( ! empty( $pattern['namespace'] ) && ! empty( $pattern['id'] ) ) {
				$members[ (string) $pattern['namespace'] ] = (int) $pattern['id'];
			}
		}

		return $members;
	}

	/**
	 * Which of the connected account's collections a library package is in.
	 *
	 * @param array $pbp Package.
	 * @return int|WP_Error The collection's id, or 0 when the package names none of the
	 * account's collections.
	 */
	private function library_collection_id( $pbp ) {
		$name = self::cloud_name_of_package( $pbp );
		if ( '' === $name ) {
			return 0;
		}

		$collections = Pattern_Builder_Cloud::request( 'GET', '/library/collections' );
		if ( is_wp_error( $collections ) ) {
			return $collections;
		}

		$namespace = substr( $name, 0, strrpos( $name, '/' ) );
		foreach ( (array) $collections as $collection ) {
			if ( isset( $collection['namespace'], $collection['id'] ) && $namespace === $collection['namespace'] ) {
				return (int) $collection['id'];
			}
		}

		return 0;
	}

	/**
	 * The name a downloaded pattern is installed under.
	 *
	 * @param array  $pbp Package.
	 * @param string $slug Sanitized slug.
	 * @return string
	 */
	private function install_name( $pbp, $slug ) {
		$target_namespace = isset( $pbp['namespace'] ) ? (string) $pbp['namespace'] : '';

		$segments = array_values( array_filter( explode( '/', $target_namespace ), 'strlen' ) );
		$segments = array_map(
			static function ( $segment ) {
				return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $segment ) );
			},
			$segments
		);
		$segments = array_values( array_filter( $segments, 'strlen' ) );
		if ( count( $segments ) < 2 ) {
			return get_stylesheet() . '/' . $slug;
		}

		return implode( '/', $segments );
	}

	/**
	 * The attribution to write into a pattern being installed (D38).
	 *
	 * @param array $pbp Package.
	 * @return string A pattern name, or '' for original work.
	 */
	private function origin_for( $pbp ) {
		$carried = isset( $pbp['origin']['pattern'] ) ? trim( (string) $pbp['origin']['pattern'] ) : '';
		if ( '' !== $carried ) {
			return $carried;
		}

		$target_namespace = isset( $pbp['namespace'] ) ? trim( (string) $pbp['namespace'] ) : '';
		if ( '' === $target_namespace || substr_count( $target_namespace, '/' ) !== 2 ) {
			return '';
		}

		$handle = Pattern_Builder_Cloud::account_handle();
		if ( '' === $handle || 0 === strpos( $target_namespace, $handle . '/' ) ) {
			return '';
		}

		return $target_namespace;
	}

	/**
	 * Land a package as a theme pattern file.
	 *
	 * @param array    $pbp Package (for viewport/keywords extras).
	 * @param string   $title Title.
	 * @param string   $name Namespaced pattern name to install under.
	 * @param string   $description Description.
	 * @param string[] $categories Category names.
	 * @param bool     $synced Synced flag.
	 * @param string   $content Sanitized markup with local URLs.
	 * @param string   $origin Attribution to record, or ''.
	 * @param string   $cloud The cloud pattern this is a copy of, or ''.
	 * @return array|WP_Error
	 */
	private function import_as_theme_pattern( $pbp, $title, $name, $description, $categories, $synced, $content, $origin = '', $cloud = '' ) {
		$pattern = new Abstract_Pattern(
			array(
				'id'            => $name,
				'name'          => $name,
				'title'         => $title,
				'description'   => $description,
				'content'       => $content,
				'categories'    => $categories,
				'keywords'      => isset( $pbp['keywords'] ) && is_array( $pbp['keywords'] ) ? array_map( 'sanitize_text_field', $pbp['keywords'] ) : array(),
				'viewportWidth' => isset( $pbp['viewportWidth'] ) ? absint( $pbp['viewportWidth'] ) : null,
				'synced'        => $synced,
				'inserter'      => true,
				'source'        => 'theme',
				'origin'        => $origin,
				'cloud'         => $cloud,
			)
		);

		$saved = $this->store->update_theme_pattern( $pattern );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'type'  => 'theme',
			'id'    => $saved->name,
			'title' => $saved->title,
		);
	}
}
