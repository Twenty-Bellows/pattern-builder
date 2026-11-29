<?php

namespace TwentyBellows\PatternBuilder;

use WP_Error;

/**
 * Design tokens: the preset references a pattern carries between sites.
 */
class Pattern_Builder_Cloud_Tokens {
	/**
	 * Token types, with the settings path their presets live under and the key holding the
	 * value in a preset entry.
	 *
	 * @return array type => { path: string[], valueKey: string }
	 */
	public static function types() {
		return array(
			'color'      => array(
				'path'      => array( 'color', 'palette' ),
				'value_key' => 'color',
			),
			'gradient'   => array(
				'path'      => array( 'color', 'gradients' ),
				'value_key' => 'gradient',
			),
			'spacing'    => array(
				'path'      => array( 'spacing', 'spacingSizes' ),
				'value_key' => 'size',
			),
			'fontSize'   => array(
				'path'      => array( 'typography', 'fontSizes' ),
				'value_key' => 'size',
			),
			'fontFamily' => array(
				'path'      => array( 'typography', 'fontFamilies' ),
				'value_key' => 'fontFamily',
			),
		);
	}

	/**
	 * Collect a pattern's tokens and everything its references need.
	 *
	 * @param string $content The pattern's markup.
	 * @param array  $seen Slugs already walked, against a reference loop.
	 * @return array Tokens, one entry per type and slug.
	 */
	public static function collect_tree( $content, $seen = array() ) {
		$tokens = self::collect( $content );
		foreach ( Pattern_Builder_Block_Style_Variations::used_in( $content ) as $variation_slug ) {
			$definition = Pattern_Builder_Block_Style_Variations::definition( $variation_slug );
			if ( null === $definition || empty( $definition['styles'] ) ) {
				continue;
			}
			$tokens = array_merge( $tokens, self::collect( (string) wp_json_encode( $definition['styles'] ) ) );
		}

		if ( preg_match_all( '/<!--\s*wp:pattern\s+(\{.*?\})\s*\/-->/s', (string) $content, $matches ) ) {
			foreach ( $matches[1] as $json ) {
				$attrs = json_decode( $json, true );

				if ( ! is_array( $attrs ) || empty( $attrs['slug'] ) ) {
					continue;
				}

				$slug = (string) $attrs['slug'];

				if ( isset( $seen[ $slug ] ) ) {
					continue;
				}

				$seen[ $slug ] = true;

				$registered = \WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );

				if ( ! $registered || empty( $registered['content'] ) ) {
					continue;
				}

				$tokens = array_merge( $tokens, self::collect_tree( $registered['content'], $seen ) );
			}
		}

		$unique = array();

		foreach ( $tokens as $token ) {
			$unique[ $token['type'] . '|' . $token['slug'] ] = $token;
		}

		return array_values( $unique );
	}

	/**
	 * Collect the tokens a pattern's markup references, resolved to this site's current
	 * values.
	 *
	 * @param string $content Serialized block markup.
	 * @return array PBP token list.
	 */
	public static function collect( $content ) {
		$tokens = array();

		foreach ( self::referenced( $content ) as $type => $slugs ) {
			foreach ( $slugs as $slug ) {
				$preset = self::find_preset( $type, $slug );
				if ( ! $preset ) {
					continue;
				}

				$value = self::preset_value( $type, $preset );
				if ( '' === $value ) {
					continue;
				}

				$tokens[] = array(
					'type'  => $type,
					'slug'  => $slug,
					'name'  => isset( $preset['name'] ) ? (string) $preset['name'] : ucwords( str_replace( '-', ' ', $slug ) ),
					'value' => $value,
				);
			}
		}

		return $tokens;
	}

	/**
	 * The block attributes that hold a preset's slug, with the kind of preset each holds.
	 */
	const PRESET_ATTRIBUTES = array(
		'textColor'              => 'color',
		'backgroundColor'        => 'color',
		'borderColor'            => 'color',
		'overlayColor'           => 'color',
		'iconColor'              => 'color',
		'iconBackgroundColor'    => 'color',
		'overlayTextColor'       => 'color',
		'overlayBackgroundColor' => 'color',
		'gradient'               => 'gradient',
		'fontSize'               => 'fontSize',
		'fontFamily'             => 'fontFamily',
	);

	/**
	 * Every preset reference in a pattern's markup, by token type.
	 *
	 * A preset is named in three places and nowhere else: a block attribute that holds a
	 * slug, a `var:preset|…` or `var(--wp--preset--…)` value, and the class of a color given
	 * to a run of text. The classes blocks print are not read: `has-text-color`,
	 * `has-icon-background-color` and `has-inline-color` have the shape of a preset's class
	 * and name none, and neither does a class written about in a paragraph.
	 *
	 * @param string $content Serialized block markup, or anything else that holds preset values.
	 * @return array type => slug[]
	 */
	public static function referenced( $content ) {
		$content = (string) $content;
		$found   = array();
		$note    = function ( $type, $slug ) use ( &$found ) {
			$slug = strtolower( (string) $slug );
			if ( 'custom' === $slug ) {
				return;
			}
			if ( preg_match( '/^[a-z0-9-]{1,64}$/', $slug ) ) {
				$found[ $type ][ $slug ] = true;
			}
		};

		$path_types = array(
			'color'       => 'color',
			'gradient'    => 'gradient',
			'spacing'     => 'spacing',
			'font-size'   => 'fontSize',
			'font-family' => 'fontFamily',
		);
		foreach ( array( '/var:preset\|([a-z-]+)\|([a-z0-9-]+)/i', '/var\(--wp--preset--([a-z-]+?)--([a-z0-9-]+)\)/i' ) as $pattern ) {
			if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					if ( isset( $path_types[ strtolower( $match[1] ) ] ) ) {
						$note( $path_types[ strtolower( $match[1] ) ], $match[2] );
					}
				}
			}
		}

		if ( false !== strpos( $content, '<!-- wp:' ) ) {
			self::note_block_presets( parse_blocks( $content ), $note );
		}

		return array_map( 'array_keys', $found );
	}

	/**
	 * Notes the presets a list of blocks names in its attributes and in the colors given to
	 * runs of its text, and those of the blocks inside them.
	 *
	 * @param array[]  $blocks Parsed blocks.
	 * @param callable $note   Takes a token type and a slug.
	 * @return void
	 */
	private static function note_block_presets( array $blocks, callable $note ) {
		foreach ( $blocks as $block ) {
			foreach ( self::PRESET_ATTRIBUTES as $attribute => $type ) {
				if ( isset( $block['attrs'][ $attribute ] ) && is_string( $block['attrs'][ $attribute ] ) ) {
					$note( $type, $block['attrs'][ $attribute ] );
				}
			}

			// The editor's Highlight: `has-inline-color` and then the preset's own class.
			if ( ! empty( $block['innerHTML'] ) && preg_match_all( '/<mark\b[^>]*\bclass="([^"]*\bhas-inline-color\b[^"]*)"/', $block['innerHTML'], $marks ) ) {
				foreach ( $marks[1] as $classes ) {
					if ( preg_match( '/\bhas-([a-z0-9-]+)-color\b/', str_replace( 'has-inline-color', '', $classes ), $class ) ) {
						$note( 'color', $class[1] );
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				self::note_block_presets( $block['innerBlocks'], $note );
			}
		}
	}

	/**
	 * The subset of a package's tokens this site does not define.
	 *
	 * @param array $tokens PBP token list.
	 * @return array
	 */
	public static function missing( $tokens ) {
		$missing = array();
		foreach ( (array) $tokens as $token ) {
			if ( ! is_array( $token ) || empty( $token['type'] ) || empty( $token['slug'] ) ) {
				continue;
			}
			if ( ! array_key_exists( $token['type'], self::types() ) ) {
				continue;
			}
			if ( ! self::find_preset( $token['type'], $token['slug'] ) ) {
				$missing[] = $token;
			}
		}
		return $missing;
	}

	/**
	 * The presets a pattern's markup uses that the theme does not define: the ones the site's
	 * Global Styles do, which have a value that could be written into the theme, and the ones
	 * nothing on the site defines, which have none.
	 *
	 * @param string $content Serialized block markup.
	 * @return array {
	 *     addable: array[] PBP tokens, each `{ type, slug, name, value }`.
	 *     unknown: array[] References with no value here, each `{ type, slug }`.
	 * }
	 */
	public static function missing_from_theme( $content ) {
		$addable = array();
		$unknown = array();

		foreach ( self::referenced( (string) $content ) as $type => $slugs ) {
			foreach ( $slugs as $slug ) {
				if ( self::find_preset( $type, $slug, array( 'theme', 'default' ) ) ) {
					continue;
				}

				$preset = self::find_preset( $type, $slug, array( 'custom' ) );
				$value  = $preset ? self::preset_value( $type, $preset ) : '';

				if ( '' === $value || false === self::sanitize_value( $type, $value ) ) {
					$unknown[] = array(
						'type' => $type,
						'slug' => $slug,
					);
					continue;
				}

				$addable[] = array(
					'type'  => $type,
					'slug'  => $slug,
					'name'  => isset( $preset['name'] ) ? (string) $preset['name'] : ucwords( str_replace( '-', ' ', $slug ) ),
					'value' => $value,
				);
			}
		}

		return array(
			'addable' => $addable,
			'unknown' => $unknown,
		);
	}

	/**
	 * Why presets cannot be written into the active theme: it has no `theme.json` of its own,
	 * as a child theme often has not, or the file cannot be written.
	 *
	 * @return string The reason, in words to show; empty when they can be.
	 */
	public static function why_theme_cannot_take_presets() {
		$path = Pattern_Builder_Theme_Json::theme_json_path();

		if ( ! file_exists( $path ) ) {
			return __( 'Your theme has no theme.json, so they can’t be added.', 'pattern-builder' );
		}

		$writable = Pattern_Builder_Security::guard_theme_write( $path );

		return is_wp_error( $writable ) ? $writable->get_error_message() : '';
	}

	/**
	 * Writes presets into the theme's `theme.json`, whatever else on the site defines them.
	 *
	 * @param array $tokens PBP token list, normally `missing_from_theme()`'s `addable`.
	 * @return array|WP_Error Slugs written, keyed by type.
	 */
	public static function add_to_theme( $tokens ) {
		$to_write = array();
		$written  = array();

		foreach ( (array) $tokens as $token ) {
			$value = self::sanitize_value( $token['type'], (string) $token['value'] );
			if ( false === $value ) {
				continue;
			}

			$token['value']               = $value;
			$to_write[ $token['type'] ][] = $token;
			$written[ $token['type'] ][]  = $token['slug'];
		}

		if ( ! $to_write ) {
			return array();
		}

		$result = Pattern_Builder_Theme_Json::edit(
			'theme',
			function ( $config ) use ( $to_write ) {
				return self::merge_settings( $config, $to_write );
			}
		);

		return is_wp_error( $result ) ? $result : $written;
	}

	/**
	 * Write tokens into the chosen home.
	 *
	 * @param array  $tokens PBP token list (normally missing() output).
	 * @param string $destination 'user' (Global Styles) or 'theme' (theme.json).
	 * @return array|WP_Error Slugs written, keyed by type.
	 */
	public static function apply( $tokens, $destination ) {
		$to_write = array();
		foreach ( self::missing( $tokens ) as $token ) {
			$value = self::sanitize_value( $token['type'], isset( $token['value'] ) ? (string) $token['value'] : '' );
			if ( false === $value ) {
				return new WP_Error(
					'pb_cloud_bad_token',
					sprintf(
						/* translators: 1: token slug, 2: token type such as color or spacing. */
						__( 'The value given for the "%1$s" %2$s token is not one this site will store.', 'pattern-builder' ),
						$token['slug'],
						$token['type']
					),
					array( 'status' => 400 )
				);
			}
			$token['value']               = $value;
			$to_write[ $token['type'] ][] = $token;
		}

		if ( ! $to_write ) {
			return array();
		}

		$result = Pattern_Builder_Theme_Json::edit(
			$destination,
			function ( $config ) use ( $to_write ) {
				return self::merge_settings( $config, $to_write );
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$written = array();
		foreach ( $to_write as $type => $list ) {
			$written[ $type ] = wp_list_pluck( $list, 'slug' );
		}
		return $written;
	}

	/**
	 * Append token presets under a config's settings paths (skipping slugs that already
	 * exist at that path).
	 *
	 * @param array $config theme.json-shaped config.
	 * @param array $to_write type => token[].
	 * @return array
	 */
	private static function merge_settings( $config, $to_write ) {
		$types = self::types();

		foreach ( $to_write as $type => $list ) {
			$path      = $types[ $type ]['path'];
			$value_key = $types[ $type ]['value_key'];

			$existing = isset( $config['settings'][ $path[0] ][ $path[1] ] ) && is_array( $config['settings'][ $path[0] ][ $path[1] ] )
				? $config['settings'][ $path[0] ][ $path[1] ]
				: array();
			$slugs    = array();
			foreach ( $existing as $entry ) {
				if ( is_array( $entry ) && isset( $entry['slug'] ) ) {
					$slugs[ strtolower( (string) $entry['slug'] ) ] = true;
				}
			}

			foreach ( $list as $token ) {
				if ( isset( $slugs[ $token['slug'] ] ) ) {
					continue;
				}
				$preset = array(
					'slug'     => $token['slug'],
					'name'     => $token['name'],
					$value_key => $token['value'],
				);
				if ( isset( $token['extra'] ) && is_array( $token['extra'] ) ) {
					$preset = array_merge( $preset, $token['extra'] );
				}

				$existing[] = $preset;
			}

			$config['settings'][ $path[0] ][ $path[1] ] = $existing;
		}

		return $config;
	}

	/**
	 * Find a preset by slug in this site's merged settings, preferring user customizations
	 * over the theme over core defaults.
	 *
	 * @param string   $type    Token type.
	 * @param string   $slug    Preset slug.
	 * @param string[] $origins Where to look, in order: `custom`, `theme`, `default`.
	 * @return array|null Preset entry.
	 */
	public static function find_preset( $type, $slug, $origins = array( 'custom', 'theme', 'default' ) ) {
		$types = self::types();
		if ( ! isset( $types[ $type ] ) ) {
			return null;
		}

		$presets = wp_get_global_settings( $types[ $type ]['path'] );
		if ( ! is_array( $presets ) ) {
			return null;
		}
		$lists = array();
		foreach ( $origins as $origin ) {
			if ( isset( $presets[ $origin ] ) && is_array( $presets[ $origin ] ) ) {
				$lists[] = $presets[ $origin ];
			}
		}
		if ( ! $lists && 3 === count( $origins ) && array_values( $presets ) === $presets ) {
			$lists[] = $presets;
		}

		foreach ( $lists as $list ) {
			foreach ( $list as $entry ) {
				if ( is_array( $entry ) && isset( $entry['slug'] ) && strtolower( (string) $entry['slug'] ) === strtolower( (string) $slug ) ) {
					return $entry;
				}
			}
		}
		return null;
	}

	/**
	 * The CSS value a preset entry resolves to.
	 *
	 * @param string $type Token type.
	 * @param array  $preset Preset entry.
	 * @return string
	 */
	private static function preset_value( $type, $preset ) {
		$value_key = self::types()[ $type ]['value_key'];

		if ( 'fontSize' === $type && function_exists( 'wp_get_typography_font_size_value' ) ) {
			$value = wp_get_typography_font_size_value( $preset );
			return is_string( $value ) ? $value : '';
		}

		return isset( $preset[ $value_key ] ) && is_string( $preset[ $value_key ] ) ? $preset[ $value_key ] : '';
	}

	/**
	 * The same strict per-type value grammar the service enforces — re-run locally before
	 * anything is written (never trust the wire).
	 *
	 * @param string $type Token type.
	 * @param string $value Raw value.
	 * @return string|false
	 */
	public static function sanitize_value( $type, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || strlen( $value ) > 400 ) {
			return false;
		}

		$lower = strtolower( $value );
		foreach ( array( 'url(', 'expression(', 'var(', 'image-set(', '@', ';', '{', '}', '<', '>', '\\' ) as $forbidden ) {
			if ( false !== strpos( $lower, $forbidden ) ) {
				return false;
			}
		}

		switch ( $type ) {
			case 'color':
				if ( preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value ) ) {
					return $lower;
				}
				if ( in_array( $lower, array( 'transparent', 'currentcolor' ), true ) ) {
					return $lower;
				}
				if ( preg_match( '/^(rgba?|hsla?)\(\s*[0-9\.\,\s%\/deg]+\)$/i', $value ) ) {
					return preg_replace( '/\s+/', ' ', $lower );
				}
				return false;

			case 'gradient':
				if ( ! preg_match( '/^(linear|radial|conic)-gradient\(/i', $value ) ) {
					return false;
				}
				if ( ! preg_match( '/^[a-z0-9#\s\.\,\%\(\)\/\-\+\*]+$/i', $value ) ) {
					return false;
				}
				if ( substr_count( $value, '(' ) !== substr_count( $value, ')' ) ) {
					return false;
				}
				return $value;

			case 'spacing':
			case 'fontSize':
				if ( ! preg_match( '/^[a-z0-9\s\.\,\%\(\)\/\-\+\*]+$/i', $value ) ) {
					return false;
				}
				if ( substr_count( $value, '(' ) !== substr_count( $value, ')' ) ) {
					return false;
				}
				$residue = preg_replace( '/\b(clamp|calc|min|max)\(/i', '(', $value );
				$residue = preg_replace( '/(?<=[0-9\s])(px|rem|em|%|vw|vh|svw|svh|dvw|dvh|ch|ex|pt)\b/i', '', $residue );
				if ( preg_match( '/[a-z]/i', $residue ) ) {
					return false;
				}
				return $value;

			case 'fontFamily':
				if ( ! preg_match( '/^[a-z0-9\s\,\'\"\-]+$/i', $value ) ) {
					return false;
				}
				return $value;
		}

		return false;
	}
}
