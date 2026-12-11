<?php
/**
 * Save goes to the theme: the Site Editor's own Save, for a template, a template part or
 * styles, writes the theme's files.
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
 * template part, answered from the theme's file instead of a row in the database, and
 * updating Global Styles, which `Pattern_Builder_Styles_To_Theme` folds into the theme.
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
	 * Elements whose edges take no part in the text around them, so whitespace beside one
	 * of their tags is layout.
	 */
	const BLOCK_ELEMENTS = array( 'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'DD', 'DETAILS', 'DIALOG', 'DIV', 'DL', 'DT', 'FIELDSET', 'FIGCAPTION', 'FIGURE', 'FOOTER', 'FORM', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER', 'HGROUP', 'HR', 'LI', 'MAIN', 'NAV', 'OL', 'P', 'PRE', 'SECTION', 'SUMMARY', 'TABLE', 'TBODY', 'TD', 'TFOOT', 'TH', 'THEAD', 'TR', 'UL' );

	/**
	 * The HTML attributes that hold one address.
	 */
	const URL_ATTRIBUTES = array( 'href', 'src', 'poster', 'data', 'action', 'cite' );

	/**
	 * The request parameter the editor sends its witnesses in: each pattern the template
	 * may hold a copy of, as the editor itself writes that pattern untouched.
	 */
	const WITNESSES = 'pattern_builder_witnesses';

	/**
	 * The request parameter that says when the editor read the template, in the server's
	 * own time, as `EDITOR_FIELD` told it.
	 */
	const READ_AT = 'pattern_builder_read';

	/**
	 * The request parameter that lists the menus saved in the editor since its page was
	 * loaded, by ID. The editor reads a template again after every save, so by the time
	 * alone a menu changed before the last reading would look untouched.
	 */
	const CHANGED_MENUS = 'pattern_builder_menus';

	/**
	 * The field of a template's REST response that tells the editor what it needs for a
	 * save: the patterns the file references, and when it was read.
	 */
	const EDITOR_FIELD = 'pattern_builder_theme';

	/**
	 * The most witnesses one save is read for, and the most markup they may hold together.
	 */
	const MOST_WITNESSES     = 400;
	const MOST_WITNESS_BYTES = 1048576;

	/**
	 * The request parameter that carries the mark of the file as the editor read it, which
	 * the editor was given in `EDITOR_FIELD`. A save over a file that is no longer that
	 * file is refused, unless `OVERWRITE` says the person has been told and chose to.
	 */
	const FILE_READ = 'pattern_builder_file';
	const OVERWRITE = 'pattern_builder_overwrite';

	/**
	 * The request parameter that carries the mark of each of the template's media patterns
	 * as the editor read them, by name, which the editor was given in `EDITOR_FIELD`. A
	 * save that would do anything with one that is no longer that file but keep its
	 * reference to it, which is to write over it, make a new pattern of its copy, or drop
	 * or replace its reference, is refused as a save over the template's file is.
	 */
	const PATTERNS_READ = 'pattern_builder_patterns';

	/**
	 * The request parameter the editor's script sets on a save nobody pressed Save for:
	 * the one it sends after a menu was saved by itself, so that the template showing the
	 * menu carries it. Such a save may change the file's Navigation blocks and nothing else.
	 */
	const FOLLOWS_MENU = 'pattern_builder_follows_menu';

	/**
	 * The request parameter that carries, with a save sent after a menu, the editor's own
	 * writing of the template as it read it: what the save may differ from in its menus
	 * and in nothing else. An editor rewrites blocks as it parses them, wherever they came
	 * from, so the file as written by hand is not what an unchanged template comes back as.
	 */
	const DOCUMENT = 'pattern_builder_document';

	/**
	 * The request parameter that lists the menus nobody built: the ones WordPress gave the
	 * editor for Navigation blocks that name none, which it makes of a classic menu or of
	 * the site's pages the moment it is asked, and that the editor has not saved since.
	 */
	const FALLBACK_MENU = 'pattern_builder_fallback';

	/**
	 * The code of the refusal for a file that changed under the editor.
	 */
	const FILE_CHANGED = 'pattern_builder_theme_file_changed';

	/**
	 * What the name of a pattern made of a template's media begins with, after the theme's
	 * namespace. With the header below it is the mark of a pattern this class may write over.
	 */
	const MEDIA_PATTERN_PREFIX = 'template-media-';

	/**
	 * The header of such a pattern's file that names the template it was made for, as that
	 * template's path in the theme without its extension: `Template Media: parts/header`.
	 */
	const MEDIA_PATTERN_HEADER = 'Template Media';

	/**
	 * Block attributes that hold words, whatever the words spell: an address in one of them
	 * is something a person typed to be read, and is left as typed.
	 */
	const TEXT_ATTRIBUTES = array( 'label', 'title', 'content', 'text', 'alt', 'caption', 'placeholder', 'description', 'citation', 'value', 'summary', 'name', 'buttonText', 'ariaLabel', 'anchor', 'className', 'metadata' );

	/**
	 * Query arguments that name a row of this site by its number, as a link does while the
	 * site has no permalink structure.
	 */
	const NUMBERED_LINK = '/[?&](?:p|page_id|attachment_id|cat|tag_id|author)=\d+/';

	/**
	 * The witnesses of the save being answered, by pattern slug.
	 *
	 * @var string[]
	 */
	private static $witnesses = array();

	/**
	 * Whether patterns are read as their witnesses while blocks are compared, where there
	 * is one, or as their files.
	 *
	 * @var bool
	 */
	private static $by_witness = false;

	/**
	 * When the editor read the template of the save being answered, or 0 when it did not say.
	 *
	 * @var int
	 */
	private static $read_at = 0;

	/**
	 * The menus the editor said were saved in its session, by ID.
	 *
	 * @var int[]
	 */
	private static $changed_menus = array();

	/**
	 * The menus the editor said were made for it and are nobody's work, by ID.
	 *
	 * @var int[]
	 */
	private static $fallback_menus = array();

	/**
	 * The mark of the file as the editor read it, or null when it did not say.
	 *
	 * @var string|null
	 */
	private static $file_read = null;

	/**
	 * The mark of each of the template's media patterns as the editor read them, by name,
	 * or null when it did not say.
	 *
	 * @var string[]|null
	 */
	private static $patterns_read = null;

	/**
	 * The files the person chose to write over, though they changed under the editor: the
	 * mark of each as the refusal named it, by its path inside the theme.
	 *
	 * @var string[]
	 */
	private static $overwrite = array();

	/**
	 * Whether the save being answered is one the editor's script sent after a menu.
	 *
	 * @var bool
	 */
	private static $follows_menu = false;

	/**
	 * The editor's own writing of the template as it read it, sent with a save that
	 * follows a menu; null when it sent none.
	 *
	 * @var string|null
	 */
	private static $document = null;

	/**
	 * Hooks the interception and the switch's route.
	 */
	public function __construct() {
		add_filter( 'rest_dispatch_request', array( $this, 'dispatch' ), 10, 4 );
		add_filter( 'rest_post_dispatch', array( Pattern_Builder_Styles_To_Theme::class, 'name_the_base' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( Pattern_Builder_Styles_To_Theme::class, 'name_what_is_unsaved' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'rest_api_init', array( $this, 'register_editor_field' ) );
	}

	/**
	 * Tells the editor, with each template and template part it reads for editing, which
	 * patterns the file references, the ones those place included, when it was read, and
	 * the marks of the file and of each media pattern of the template's it references.
	 *
	 * @return void
	 */
	public function register_editor_field() {
		foreach ( Pattern_Builder_Template_Store::POST_TYPES as $type => $post_type ) {
			register_rest_field(
				$post_type,
				self::EDITOR_FIELD,
				array(
					'get_callback' => static function ( $template, $field, $request ) use ( $type ) {
						if ( 'edit' !== $request['context'] || ! self::is_enabled() || empty( $template['id'] ) ) {
							return null;
						}

						$parts  = explode( '//', (string) $template['id'], 2 );
						$record = 2 === count( $parts ) && get_stylesheet() === $parts[0] ? ( new Pattern_Builder_Template_Store() )->find( $type, $parts[1] ) : null;
						if ( null === $record ) {
							return null;
						}

						$markups = array( self::file_content( $record ), (string) $record['content'] );

						return array(
							'references' => self::every_reference( $markups ),
							'read'       => time(),
							'file'       => self::file_mark( $markups[0] ),
							'patterns'   => self::media_pattern_marks( $markups ),
						);
					},
					'schema'       => array(
						'description' => __( 'What Pattern Builder’s editor script needs to save this template to the theme.', 'pattern-builder' ),
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'edit' ),
						'readonly'    => true,
					),
				)
			);
		}
	}

	/**
	 * Every pattern some markup references, and every pattern those reference, each once.
	 *
	 * @param string[] $markups Block markup.
	 * @return string[] Pattern slugs.
	 */
	private static function every_reference( $markups ) {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$found    = array();
		$pending  = array_values( array_unique( self::references_in( array( implode( "\n", $markups ) ) ) ) );

		while ( $pending ) {
			$slug = array_shift( $pending );
			if ( isset( $found[ $slug ] ) || ! $registry->is_registered( $slug ) ) {
				continue;
			}

			$found[ $slug ] = true;
			$pattern        = $registry->get_registered( $slug );
			$pending        = array_merge( $pending, self::references_in( array( (string) $pattern['content'] ) ) );
		}

		return array_keys( $found );
	}

	/**
	 * Reads what the editor sent beside the template: its witnesses and when it read it.
	 *
	 * A witness is the editor's own writing of a pattern nobody touched. It can only ever
	 * make blocks equal to a pattern the file already referenced or the editor marked: it
	 * restores a reference, and is never written anywhere.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return void
	 */
	private static function read_editor_evidence( $request ) {
		self::$witnesses  = array();
		self::$by_witness = false;
		self::$read_at    = is_numeric( $request[ self::READ_AT ] ) ? (int) $request[ self::READ_AT ] : 0;

		$menus                = $request[ self::CHANGED_MENUS ];
		self::$changed_menus  = is_array( $menus ) ? array_slice( array_map( 'intval', array_filter( $menus, 'is_numeric' ) ), 0, self::MOST_WITNESSES ) : array();
		$made                 = $request[ self::FALLBACK_MENU ];
		self::$fallback_menus = array_slice( array_map( 'intval', array_filter( is_array( $made ) ? $made : array( $made ), 'is_numeric' ) ), 0, self::MOST_WITNESSES );
		self::$file_read      = is_string( $request[ self::FILE_READ ] ) ? $request[ self::FILE_READ ] : null;
		self::$patterns_read  = is_array( $request[ self::PATTERNS_READ ] ) ? array_slice( array_filter( $request[ self::PATTERNS_READ ], 'is_string' ), 0, self::MOST_WITNESSES, true ) : null;
		self::$overwrite      = is_array( $request[ self::OVERWRITE ] ) ? array_slice( array_filter( $request[ self::OVERWRITE ], 'is_string' ), 0, self::MOST_WITNESSES, true ) : array();
		self::$follows_menu   = true === rest_sanitize_boolean( $request[ self::FOLLOWS_MENU ] );
		self::$document       = is_string( $request[ self::DOCUMENT ] ) && strlen( $request[ self::DOCUMENT ] ) <= self::MOST_WITNESS_BYTES ? $request[ self::DOCUMENT ] : null;

		$sent = $request[ self::WITNESSES ];
		if ( ! is_array( $sent ) ) {
			return;
		}

		$registry = WP_Block_Patterns_Registry::get_instance();
		$bytes    = 0;
		foreach ( $sent as $slug => $markup ) {
			if ( ! is_string( $slug ) || ! is_string( $markup ) || ! $registry->is_registered( $slug ) ) {
				continue;
			}

			$bytes += strlen( $markup );
			if ( count( self::$witnesses ) >= self::MOST_WITNESSES || $bytes > self::MOST_WITNESS_BYTES ) {
				break;
			}
			self::$witnesses[ $slug ] = $markup;
		}
	}

	/**
	 * Forgets the witnesses of this template's own media patterns, which a save may write
	 * over or reuse.
	 *
	 * The editor bears witness to a pattern as its page was given it, and keeps that for as
	 * long as the page is open. A save that wrote a new picture into one of these patterns
	 * leaves the editor with its old one, and an undo brings that old picture back: blocks
	 * that equal the witness and that the reference would no longer show. So such a pattern
	 * is compared with its file as it is now, and blocks that differ from it are a copy
	 * holding a picture, which goes back into the pattern.
	 *
	 * @param array $owner The template being saved: path, post_type, slug, title.
	 * @return void
	 */
	private static function forget_witnesses_of_own_patterns( $owner ) {
		$store = new Pattern_File_Store();
		foreach ( array_keys( self::$witnesses ) as $slug ) {
			if ( self::is_own_media_pattern( $store, $slug, $owner ) ) {
				unset( self::$witnesses[ $slug ] );
			}
		}
	}

	/**
	 * What stands for a file's content, to tell whether it is still the file someone read.
	 *
	 * @param string $content The file's content; empty when there is no file.
	 * @return string Empty for no file.
	 */
	private static function file_mark( $content ) {
		return '' === (string) $content ? '' : md5( (string) $content );
	}

	/**
	 * The mark of each pattern made of a template's media that some markup references,
	 * by name: what the editor sends back so a save never writes over one changed since.
	 *
	 * @param string[] $markups Block markup.
	 * @return string[]
	 */
	private static function media_pattern_marks( $markups ) {
		$marks = array();
		$store = null;
		foreach ( array_unique( array_merge( self::references_in( $markups ), self::every_reference( $markups ) ) ) as $slug ) {
			if ( ! self::has_media_pattern_name( $slug ) ) {
				continue;
			}
			$store = $store ? $store : new Pattern_File_Store();
			$file  = self::pattern_file( $store, $slug );
			if ( null !== $file ) {
				$marks[ $slug ] = self::file_mark( $file['content'] );
			}
		}

		return $marks;
	}

	/**
	 * A theme pattern's file.
	 *
	 * @param Pattern_File_Store $store The pattern store.
	 * @param string             $slug  The pattern's name.
	 * @return array|null `path` (inside the theme), `content` and `modified`; null when
	 *                    there is no readable file.
	 */
	private static function pattern_file( $store, $slug ) {
		$pattern = $store->find_theme_pattern( $slug );
		$path    = $pattern ? $store->get_pattern_filepath( $pattern ) : null;
		if ( ! is_string( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		clearstatcache( true, $path );

		return array(
			'path'     => ltrim( str_replace( wp_normalize_path( get_stylesheet_directory() ), '', wp_normalize_path( $path ) ), '/' ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own pattern file.
			'content'  => (string) file_get_contents( $path ),
			'modified' => (int) filemtime( $path ),
		);
	}

	/**
	 * Whether a save may write over one of the template's own media patterns, as far as the
	 * editor that sent it can tell: the pattern is the file that editor read, or the one the
	 * person chose to write over; or, where it read none, is no newer than its reading. A
	 * save that says nothing of what it read, which is every client but the editor, may.
	 *
	 * @param Pattern_File_Store $store       The pattern store.
	 * @param string             $slug        The pattern's name.
	 * @param bool               $left_behind Whether the template no longer references the
	 *                                        pattern, which is then judged by its time
	 *                                        whatever marks the save carries.
	 * @return true|false|WP_Error True when it may; false when the pattern is newer than
	 *                             what the editor read and the save has to make its own;
	 *                             the refusal when the editor read the pattern and it has
	 *                             changed since.
	 */
	private static function may_write_over( $store, $slug, $left_behind = false ) {
		if ( null === self::$patterns_read && ! $left_behind ) {
			return true;
		}

		$file = self::pattern_file( $store, $slug );
		if ( null === $file ) {
			return true;
		}
		if ( null !== self::$patterns_read && isset( self::$patterns_read[ $slug ] ) ) {
			$now = self::file_mark( $file['content'] );

			return $now === self::$patterns_read[ $slug ] || self::is_overwritten( $file['path'], $now ) ? true : self::file_changed( array( $file['path'] => $now ) );
		}

		return self::$read_at <= 0 || $file['modified'] <= self::$read_at;
	}

	/**
	 * Whether the person chose to write over a file as it is now.
	 *
	 * @param string $path The file's path inside the theme.
	 * @param string $mark The file's mark now.
	 * @return bool
	 */
	private static function is_overwritten( $path, $mark ) {
		return isset( self::$overwrite[ $path ] ) && self::$overwrite[ $path ] === $mark;
	}

	/**
	 * The refusal of a save over files that changed after its editor read them, naming each
	 * of them, and carrying the mark of each as it is now: what Save anyway sends back to
	 * override the refusal for these files as they are, and no others.
	 *
	 * Save anyway writes over the template's file and its own patterns. A pattern that is no
	 * longer the template's own it leaves as it is, so the refusal says so of that one.
	 *
	 * @param string[] $changed The mark of each file now, by its path inside the theme.
	 * @param string[] $theirs  The paths of those that are patterns no longer the template's
	 *                          own.
	 * @return WP_Error
	 */
	private static function file_changed( $changed, $theirs = array() ) {
		$paths  = array_keys( $changed );
		$theirs = array_values( array_intersect( $paths, $theirs ) );
		$ours   = array_values( array_diff( $paths, $theirs ) );

		$said = array(
			1 === count( $paths )
				? sprintf(
					/* translators: %s: the theme file's path. */
					__( 'Nothing was saved, because %s changed after this editor read it: someone else saved it, or the file was edited.', 'pattern-builder' ),
					$paths[0]
				)
				: sprintf(
					/* translators: %s: the theme files' paths, as a list. */
					__( 'Nothing was saved, because %s changed after this editor read them: someone else saved them, or the files were edited.', 'pattern-builder' ),
					wp_sprintf( '%l', $paths )
				),
		);
		if ( ! $theirs ) {
			$said[] = 1 === count( $ours )
				? __( 'Saving now would write over that change.', 'pattern-builder' )
				: __( 'Saving now would write over those changes.', 'pattern-builder' );
		} elseif ( $ours ) {
			$said[] = 1 === count( $ours )
				? sprintf(
					/* translators: %s: the theme file's path. */
					__( 'Saving now would write over the change to %s.', 'pattern-builder' ),
					$ours[0]
				)
				: sprintf(
					/* translators: %s: the theme files' paths, as a list. */
					__( 'Saving now would write over the changes to %s.', 'pattern-builder' ),
					wp_sprintf( '%l', $ours )
				);
		}
		if ( $theirs && ! $ours ) {
			$said[] = 1 === count( $theirs )
				? __( 'It is no longer this template’s own pattern, so Save anyway leaves it as it is.', 'pattern-builder' )
				: __( 'They are no longer this template’s own patterns, so Save anyway leaves them as they are.', 'pattern-builder' );
		} elseif ( $theirs ) {
			$said[] = 1 === count( $theirs )
				? sprintf(
					/* translators: %s: the pattern file's path. */
					__( '%s is no longer this template’s own pattern, so Save anyway leaves it as it is.', 'pattern-builder' ),
					$theirs[0]
				)
				: sprintf(
					/* translators: %s: the pattern files' paths, as a list. */
					__( '%s are no longer this template’s own patterns, so Save anyway leaves them as they are.', 'pattern-builder' ),
					wp_sprintf( '%l', $theirs )
				);
		}
		$said[] = 1 === count( $paths )
			? __( 'Reload the editor to see the file as it is, or choose Save anyway to keep what is here instead.', 'pattern-builder' )
			: __( 'Reload the editor to see the files as they are, or choose Save anyway to keep what is here instead.', 'pattern-builder' );

		return new WP_Error(
			self::FILE_CHANGED,
			implode( ' ', $said ),
			array(
				'status' => 409,
				'files'  => $paths,
				'marks'  => $changed,
			)
		);
	}

	/**
	 * The template's media patterns the editor read that changed since, and that the save
	 * would do anything with but keep its reference to: write over, make a new pattern of
	 * its copy, or drop or replace its reference. That is each one the file lost, and each
	 * one a pattern the file lost places.
	 *
	 * @param string[] $lost   The file's references nothing was found for.
	 * @param array    $owner  The template being saved: path, post_type, slug, title.
	 * @param string[] $theirs Set to the paths of those no longer the template's own.
	 * @return string[] The mark of each such pattern's file now, by its path inside the theme.
	 */
	private static function changed_patterns( $lost, $owner, &$theirs = array() ) {
		if ( null === self::$patterns_read || ! $lost ) {
			return array();
		}

		$touched = array_merge( $lost, self::every_reference( array( serialize_blocks( array_map( array( __CLASS__, 'reference' ), array_unique( $lost ) ) ) ) ) );
		$store   = new Pattern_File_Store();
		$changed = array();
		foreach ( self::$patterns_read as $slug => $mark ) {
			if ( ! in_array( (string) $slug, $touched, true ) ) {
				continue;
			}
			$file = self::pattern_file( $store, (string) $slug );
			if ( null !== $file && self::file_mark( $file['content'] ) !== $mark ) {
				$changed[ $file['path'] ] = self::file_mark( $file['content'] );
				if ( ! self::is_own_media_pattern( $store, (string) $slug, $owner ) ) {
					$theirs[] = $file['path'];
				}
			}
		}

		return $changed;
	}

	/**
	 * Forgets what the editor sent, once the save it came with is answered: it speaks for
	 * that save and no other.
	 *
	 * @return void
	 */
	private static function forget_editor_evidence() {
		self::$witnesses      = array();
		self::$by_witness     = false;
		self::$read_at        = 0;
		self::$changed_menus  = array();
		self::$fallback_menus = array();
		self::$file_read      = null;
		self::$patterns_read  = null;
		self::$overwrite      = array();
		self::$follows_menu   = false;
		self::$document       = null;
	}

	/**
	 * Whether Save goes to the theme on this site.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$stored = get_option( self::OPTION, '' );
		if ( in_array( $stored, array( 'yes', 'no' ), true ) ) {
			$enabled = 'yes' === $stored;
		} else {
			$enabled = self::default_for( wp_get_environment_type() ) && ! self::is_held_back();
		}

		/**
		 * Filters whether saving a template, a template part or styles in the Site Editor
		 * writes the theme's files.
		 *
		 * @since 2.4.0
		 * @param bool $enabled Whether Save goes to the theme: the stored setting, or the
		 *                      default for this site when nobody has set it.
		 */
		return (bool) apply_filters( 'pattern_builder_save_to_theme', $enabled );
	}

	/**
	 * Whether the default is held off on a site where it would otherwise be on: a network,
	 * whose themes its sites share, and a theme whose template folders cannot be written,
	 * where every save would fail. Someone who sets the switch on gets it on regardless.
	 *
	 * @return bool
	 */
	public static function is_held_back() {
		if ( in_array( get_option( self::OPTION, '' ), array( 'yes', 'no' ), true ) || ! self::default_for( wp_get_environment_type() ) ) {
			return false;
		}
		if ( is_multisite() ) {
			return true;
		}

		$folders = get_block_theme_folders( get_stylesheet() );
		foreach ( array( 'wp_template', 'wp_template_part' ) as $post_type ) {
			if ( is_wp_error( Pattern_Builder_Security::guard_theme_write( get_stylesheet_directory() . '/' . $folders[ $post_type ] ) ) ) {
				return true;
			}
		}

		return false;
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
	 * @return array { enabled: bool, heldBack: bool, stylesBase: string, stylesToSave: array|null }
	 */
	public static function client_state() {
		return array(
			'enabled'      => self::is_enabled() && wp_is_block_theme(),
			// The default would be on here, and is not, because the theme cannot be written.
			'heldBack'     => ! is_multisite() && self::is_held_back() && ! self::is_enabled(),
			// What the theme's styles are read from as this is printed, for a save of styles to send back.
			'stylesBase'   => Pattern_Builder_Styles_To_Theme::base_token(),
			// What Save to theme would write of the site's styles as this is printed, or null for nothing.
			'stylesToSave' => self::is_enabled() && wp_is_block_theme() ? Pattern_Builder_Styles_To_Theme::unsaved() : null,
		);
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
						: new WP_Error( 'pb_forbidden', __( 'You cannot change how the Site Editor saves on this site.', 'pattern-builder' ), array( 'status' => rest_authorization_required_code() ) );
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

		$styles = self::is_enabled() && wp_is_block_theme() ? Pattern_Builder_Styles_To_Theme::intercepted( $request, $handler ) : null;
		if ( null !== $styles ) {
			return ( new Pattern_Builder_Styles_To_Theme() )->save( $styles, $request );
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
		self::read_editor_evidence( $request );

		$saved = $this->write( $store, $type, $record['slug'], null === $content ? $record['content'] : $content, $meta, $record );
		self::forget_editor_evidence();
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
		self::read_editor_evidence( $request );

		$saved = $this->write( $store, $type, $unique, (string) $content, $meta, null );
		self::forget_editor_evidence();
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
	 * The post types a template made in the Site Editor is recorded as offered to: the two
	 * every WordPress has. The site's own types are this site's, and a theme.json that
	 * listed them would carry them to sites that have none of them.
	 *
	 * @return string[]
	 */
	private static function offered_post_types() {
		return array( 'page', 'post' );
	}

	/**
	 * Writes markup into the theme: references restored, nothing of this site's left in it.
	 *
	 * Everything that can refuse does so before anything is written, and what was written
	 * before a later step failed is put back as it was.
	 *
	 * @param Pattern_Builder_Template_Store $store   The store.
	 * @param string                         $type    "template" or "template-part".
	 * @param string                         $slug    Template slug.
	 * @param string                         $content The markup the editor saved.
	 * @param array                          $meta    Metadata for the store.
	 * @param array|null                     $record  The template as it stands, or null.
	 * @return array|WP_Error { path, notes, patterns (the names of the patterns written), template }.
	 * @throws \Throwable What the store threw, once the patterns made for the save are
	 *                    taken back.
	 */
	private function write( $store, $type, $slug, $content, $meta, $record ) {
		$writable = $store->can_write( $type, $slug );
		if ( is_wp_error( $writable ) ) {
			return self::naming_the_switch( $writable );
		}

		// Someone who may not write unfiltered HTML to a post may not write it to a file
		// every visitor is served, so the markup passes the filter core saves a post through.
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$content = wp_unslash( wp_filter_post_kses( wp_slash( (string) $content ) ) );
		}

		$file      = null === $record ? '' : self::file_content( $record );
		$baselines = array_filter( array( $file, null === $record ? '' : (string) $record['content'] ) );

		$prepared = self::prepared( (string) $content, (string) $file );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$title   = isset( $meta['title'] ) ? $meta['title'] : ( null !== $record && '' !== (string) $record['title'] ? $record['title'] : $slug );
		$folders = get_block_theme_folders( get_stylesheet() );
		$owner   = array(
			'path'      => $folders[ Pattern_Builder_Template_Store::post_type( $type ) ] . '/' . $slug,
			'post_type' => Pattern_Builder_Template_Store::post_type( $type ),
			'slug'      => $slug,
			'title'     => (string) $title,
		);
		self::forget_witnesses_of_own_patterns( $owner );

		$changed   = false;
		$restored  = array();
		$unclaimed = array();
		$blocks    = self::restore_blocks( $prepared['blocks'], $baselines, $changed, $restored, $unclaimed );

		$notes    = $prepared['notes'];
		$problems = array();
		$blocks   = self::without_site_addresses( $blocks, $problems, $changed, true, $notes );
		if ( $problems ) {
			return self::site_data_refusal( $problems );
		}

		// What the template was to the editor that sent a save after a menu, read as the
		// save itself is read, so the two can differ only where someone made them differ.
		// The editor's writing of what it read stands for the file only while what the site
		// stores is the file: a customization is what the editor read otherwise.
		$read_as = array( parse_blocks( '' === (string) $file && null !== $record ? (string) $record['content'] : (string) $file ) );
		if ( self::$follows_menu && null !== self::$document && null !== $record && 'theme' === $record['source'] ) {
			$document = self::prepared( self::$document, (string) $file );
			if ( ! is_wp_error( $document ) ) {
				$ignored   = false;
				$read_as[] = self::restore_blocks( $document['blocks'], $baselines, $ignored );
			}
		}

		$stale = self::refusal_of_a_stale_save( $blocks, $changed ? null : $prepared['content'], (string) $file, $read_as, $owner, $unclaimed );
		if ( is_wp_error( $stale ) ) {
			return $stale;
		}

		$notes   = array_merge( $notes, self::block_notes( $blocks ) );
		$work    = array(
			'title'     => (string) $title,
			'owner'     => $owner,
			'store'     => new Pattern_File_Store(),
			'restored'  => array_column( $restored, 'slug' ),
			'baselines' => $baselines,
			'notes'     => $notes,
			'undo'      => array(),
			'kept'      => array(),
			'changed'   => $changed,
		);
		$moved   = self::media_as_patterns( $blocks, $unclaimed, $work );
		$notes   = $work['notes'];
		$undo    = $work['undo'];
		$kept    = array_merge( $work['kept'], isset( $work['copied'] ) ? $work['copied'] : array() );
		$changed = $work['changed'];
		$written = is_wp_error( $moved ) ? $moved : null;

		$template = self::template_file( $type, $slug );
		$markup   = '';
		if ( null === $written ) {
			$blocks = self::without_pattern_marks( $moved, $changed );
			$markup = $changed ? serialize_blocks( $blocks ) : $prepared['content'];
			try {
				$written = $this->store_file( $store, $type, $slug, $markup, $meta );
			} catch ( \Throwable $thrown ) {
				self::undo_unless_written( $undo, $template );

				throw $thrown;
			}
		}
		if ( is_wp_error( $written ) ) {
			self::undo_unless_written( $undo, $template );

			return self::naming_the_switch( $written );
		}

		foreach ( $written['warnings'] as $warning ) {
			$notes[] = $warning['message'];
		}
		foreach ( $restored as $reference ) {
			if ( ! $reference['baseline'] ) {
				$notes[] = sprintf(
					/* translators: %s: pattern slug. */
					__( 'The pattern %s was placed here unchanged, so it is written as a reference to the pattern and follows it from now on.', 'pattern-builder' ),
					$reference['slug']
				);
			}
		}
		// Said only of a pattern the file referenced and now does not reference anywhere.
		$lost_now = array_diff( self::references_in( array( $file ) ), self::references_in( array( $markup ) ) );
		foreach ( array_diff( array_unique( $unclaimed ), $kept ) as $lost ) {
			if ( ! in_array( $lost, $lost_now, true ) ) {
				continue;
			}
			// Where the save made patterns, the notes about them say what became of the
			// pictures, and what is here is not blocks alone.
			$notes[] = $work['written']
				? sprintf(
					/* translators: %s: pattern slug. */
					__( 'The file no longer references %s: the blocks saved here are not the pattern’s, or the pattern is not here any more.', 'pattern-builder' ),
					$lost
				)
				: sprintf(
					/* translators: %s: pattern slug. */
					__( 'The file no longer references %s: the blocks saved here are not the pattern’s, or the pattern is not here any more. What is here is written as blocks.', 'pattern-builder' ),
					$lost
				);
		}

		return array(
			'path'     => $written['template']['path'],
			'notes'    => $notes,
			'patterns' => $work['written'],
			'template' => $written['template'],
		);
	}

	/**
	 * Refuses a save that would write over work its sender never saw.
	 *
	 * Two kinds. A save the editor's script sent by itself, after a menu, may change the
	 * file's menus and nothing else. So it has to say which file its editor read, and that
	 * has to be the file there is; and what it would write has to be the template as that
	 * editor read it but for the menus inside its Navigation blocks. Anything else is
	 * someone else's newer save, or blocks that are not this template's, or a change this
	 * save was never asked to make, and none of those is the script's to write. And a
	 * person's save that says which file its editor read is refused when the file is no
	 * longer that one, unless what it would write is what is there already; and so is one
	 * that would do anything but keep its reference to one of the template's media patterns
	 * that changed since the editor read it (`changed_patterns()`). One refusal names every
	 * such file, and is not given when the person, told so, chose Save anyway for each of
	 * them as it is now.
	 *
	 * A person's request that says nothing of the file it read is not checked: that is
	 * every client but the editor, which writes what it means to.
	 *
	 * @param array[]     $blocks  The blocks about to be written, references restored.
	 * @param string|null $markup  The markup when it is what was sent; null when the
	 *                             blocks have to be written out to know.
	 * @param string      $file    The file as it is now; empty when there is none.
	 * @param array[]     $read_as The template as its editor may have read it, each a
	 *                             list of blocks: the file's own, and the editor's own
	 *                             writing of it where it sent that.
	 * @param array       $owner   The template being saved: path, post_type, slug, title.
	 * @param string[]    $lost    The file's references nothing was found for.
	 * @return WP_Error|null
	 */
	private static function refusal_of_a_stale_save( $blocks, $markup, $file, $read_as, $owner, $lost = array() ) {
		$path  = $owner['path'] . '.html';
		$moves = false;
		foreach ( self::every_block( $blocks ) as $block ) {
			$moves = $moves || ! empty( $block['pbMedia'] );
		}

		if ( self::$follows_menu ) {
			$why = '';
			if ( null === self::$file_read || self::file_mark( $file ) !== self::$file_read ) {
				$why = __( 'the file is not the one this editor read. Reload the editor to see the file as it is; the menu is written into it the next time the template is changed and saved.', 'pattern-builder' );
			} elseif ( $moves ) {
				$why = __( 'the template shows a picture that a save has to move into a pattern, which is more than writing the menu. Change the template and save it, and both are done.', 'pattern-builder' );
			} else {
				$same = false;
				foreach ( array( true, false ) as $by_witness ) {
					self::$by_witness = $by_witness;
					$shape            = self::shape_without_menus( $blocks );
					foreach ( $read_as as $read ) {
						$same = $same || self::shape_without_menus( $read ) === $shape;
					}
				}
				self::$by_witness = false;

				if ( ! $same ) {
					$why = __( 'what this editor holds differs from the file in more than its menu, and nobody asked for that to be saved. Change the template and save it to write the menu into it.', 'pattern-builder' );
				}
			}

			return '' === $why ? null : new WP_Error(
				self::FILE_CHANGED,
				sprintf(
					/* translators: 1: the theme file's path, 2: why, a sentence or two. */
					__( 'The menu was saved, but %1$s was not updated with it: %2$s', 'pattern-builder' ),
					$path,
					$why
				),
				array( 'status' => 409 )
			);
		}

		$changed = array();
		if ( null !== self::$file_read && self::file_mark( $file ) !== self::$file_read ) {
			if ( ! $moves && null === $markup ) {
				$unmarked = false;
				$markup   = serialize_blocks( self::without_pattern_marks( $blocks, $unmarked ) );
			}
			if ( $moves || trim( $markup ) !== trim( $file ) ) {
				$changed[ $path ] = self::file_mark( $file );
			}
		}
		$theirs  = array();
		$changed = array_merge( $changed, self::changed_patterns( $lost, $owner, $theirs ) );

		foreach ( $changed as $changed_path => $mark ) {
			if ( ! self::is_overwritten( $changed_path, $mark ) ) {
				return self::file_changed( $changed, $theirs );
			}
		}

		return null;
	}

	/**
	 * What some blocks are apart from their menus: each block's signature, every reference
	 * followed, every Navigation block read without the menu it names or holds. The block's
	 * own settings stay: they are the template's, not the menu's.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function shape_without_menus( $blocks ) {
		$bare = static function ( $block ) use ( &$bare ) {
			if ( 'core/navigation' === $block['blockName'] ) {
				$settings = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
				unset( $settings['ref'] );

				return array(
					'blockName'    => 'core/navigation',
					'attrs'        => $settings,
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				);
			}

			$block['innerBlocks'] = array_map( $bare, isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array() );
			unset( $block['pbNotes'] );

			return $block;
		};

		return array_map(
			static function ( $block ) use ( $bare ) {
				return self::signature( $bare( $block ) );
			},
			self::expanded( $blocks )
		);
	}

	/**
	 * Writes the file through the store, and puts it back as it was when the title or area
	 * that belongs with it could not be recorded: the row still renders in its place then,
	 * and a file that changed under a save that failed would be a save nobody was told of.
	 *
	 * @param Pattern_Builder_Template_Store $store  The store.
	 * @param string                         $type   "template" or "template-part".
	 * @param string                         $slug   Template slug.
	 * @param string                         $markup The markup to write.
	 * @param array                          $meta   Metadata for the store.
	 * @return array|WP_Error What the store answered.
	 */
	private function store_file( $store, $type, $slug, $markup, $meta ) {
		$folders = get_block_theme_folders( get_stylesheet() );
		$path    = get_stylesheet_directory() . '/' . $folders[ Pattern_Builder_Template_Store::post_type( $type ) ] . '/' . $slug . '.html';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own template file.
		$before = is_file( $path ) ? file_get_contents( $path ) : null;

		$saved = $store->save( $type, $slug, $markup, $meta );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		foreach ( $saved['warnings'] as $index => $warning ) {
			if ( 'template_metadata_not_recorded' !== $warning['code'] ) {
				continue;
			}

			self::undo_writes(
				array(
					array(
						'path'   => $path,
						'before' => $before,
					),
				)
			);

			return new WP_Error( 'pattern_builder_template_metadata', $warning['message'], array( 'status' => 500 ) );
		}

		return $saved;
	}

	/**
	 * A template's file in the active theme, and what it holds now.
	 *
	 * @param string $type "template" or "template-part".
	 * @param string $slug Template slug.
	 * @return array `path`, and `before`: its content, or null when there is no file.
	 */
	private static function template_file( $type, $slug ) {
		$folders = get_block_theme_folders( get_stylesheet() );
		$path    = get_stylesheet_directory() . '/' . $folders[ Pattern_Builder_Template_Store::post_type( $type ) ] . '/' . $slug . '.html';
		clearstatcache( true, $path );

		return array(
			'path'   => $path,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own template file.
			'before' => is_file( $path ) ? file_get_contents( $path ) : null,
		);
	}

	/**
	 * Puts back what a save wrote for its media, once the template's own write failed, but
	 * only while the template's file is as it was before: a file the store wrote before it
	 * failed references those patterns, and taking them away would leave it showing
	 * nothing where they were. The theme is consistent either way.
	 *
	 * @param array[] $writes   What `undo_writes()` takes.
	 * @param array   $template The template's file before the write, as `template_file()`
	 *                          read it.
	 * @return void
	 */
	private static function undo_unless_written( $writes, $template ) {
		$path = $template['path'];
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own template file.
		$now = is_file( $path ) ? file_get_contents( $path ) : null;
		if ( $now === $template['before'] ) {
			self::undo_writes( $writes );
		}
	}

	/**
	 * Puts files back as they were before a save that then failed.
	 *
	 * @param array[] $writes Each a `path` and what it held `before`, null for a file that
	 *                        was not there.
	 * @return void
	 */
	private static function undo_writes( $writes ) {
		foreach ( array_reverse( $writes ) as $write ) {
			if ( null === $write['before'] || false === $write['before'] ) {
				if ( is_file( $write['path'] ) ) {
					Pattern_Builder_Security::safe_file_delete( $write['path'], array( get_stylesheet_directory() ) );
				}
			} else {
				Pattern_Builder_Security::safe_file_replace( $write['path'], $write['before'], array( get_stylesheet_directory() ) );
			}
		}

		if ( $writes ) {
			( new Pattern_File_Store() )->flush_pattern_caches();
		}
	}

	/**
	 * A refusal of the guard's, saying that it is the switch that sent the save to the theme.
	 *
	 * @param WP_Error $error An error.
	 * @return WP_Error
	 */
	private static function naming_the_switch( $error ) {
		if ( ! Pattern_Builder_Security::is_guard_error( $error ) ) {
			return $error;
		}

		return new WP_Error(
			$error->get_error_code(),
			sprintf(
				/* translators: %s: why the theme's file could not be written. */
				__( '%s Nothing was saved: Save writes to the theme while “Save to the theme” is on in Pattern Builder’s configuration.', 'pattern-builder' ),
				$error->get_error_message()
			),
			array_merge( (array) $error->get_error_data(), array( 'status' => 403 ) )
		);
	}

	/**
	 * What a block that holds media is called in the title of the pattern made of it.
	 *
	 * @param array $block A parsed block.
	 * @return string
	 */
	private static function media_word( $block ) {
		$words = self::media_words();

		if ( isset( $words[ $block['blockName'] ] ) ) {
			return $words[ $block['blockName'] ];
		}

		return isset( $block['attrs']['style']['background']['backgroundImage'] ) ? $words['background'] : $words['media'];
	}

	/**
	 * The words the title of a pattern made of a template's media ends in, by the block
	 * that holds the media; `background` and `media` for any other block.
	 *
	 * @return string[]
	 */
	private static function media_words() {
		return array(
			'core/image'      => _x( 'image', 'in a pattern title', 'pattern-builder' ),
			'core/cover'      => _x( 'cover', 'in a pattern title', 'pattern-builder' ),
			'core/video'      => _x( 'video', 'in a pattern title', 'pattern-builder' ),
			'core/audio'      => _x( 'audio', 'in a pattern title', 'pattern-builder' ),
			'core/file'       => _x( 'file', 'in a pattern title', 'pattern-builder' ),
			'core/gallery'    => _x( 'gallery', 'in a pattern title', 'pattern-builder' ),
			'core/media-text' => _x( 'media', 'in a pattern title', 'pattern-builder' ),
			'background'      => _x( 'background', 'in a pattern title', 'pattern-builder' ),
			'media'           => _x( 'media', 'in a pattern title', 'pattern-builder' ),
		);
	}

	/**
	 * Blocks in which a changed copy of a pattern that holds media is marked as one thing
	 * to move, rather than each of its media blocks apart: the copy becomes one pattern of
	 * the template's own, named after the pattern it was.
	 *
	 * @param array[] $blocks Parsed blocks, the ones that hold media marked `pbMedia`.
	 * @return array[]
	 */
	private static function media_by_copy( $blocks ) {
		$registry = WP_Block_Patterns_Registry::get_instance();

		foreach ( $blocks as $index => $block ) {
			$slug = isset( $block['attrs']['metadata']['patternName'] ) && is_string( $block['attrs']['metadata']['patternName'] ) ? $block['attrs']['metadata']['patternName'] : '';

			if ( '' !== $slug && $registry->is_registered( $slug ) ) {
				$inside = empty( $block['pbMedia'] ) ? array() : $block['pbMedia'];
				foreach ( self::every_block( (array) $block['innerBlocks'] ) as $inner ) {
					if ( ! empty( $inner['pbMedia'] ) ) {
						$inside = array_merge( $inside, $inner['pbMedia'] );
					}
				}
				if ( $inside ) {
					if ( ! self::has_media_pattern_name( $slug ) ) {
						$block['pbWord'] = (string) $registry->get_registered( $slug )['title'];
					}
					$block['pbMedia'] = $inside;
					$block['pbCopy']  = $slug;
					$blocks[ $index ] = $block;
					continue;
				}
			}

			if ( empty( $block['pbMedia'] ) && ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::media_by_copy( $block['innerBlocks'] );
			}
		}

		return $blocks;
	}

	/**
	 * Blocks in which what is left of a pattern's copy moves as the pattern's own block,
	 * where the editor left no mark to say so.
	 *
	 * WordPress 7.2 marks the one block of a one-block pattern and nothing else; WordPress
	 * 6.8 marks nothing. A mark is the editor's word, so each block marked with a lost
	 * pattern accounts for one of its lost occurrences, and nothing else is looked for in
	 * its place. What is left is known by its place. The file's blocks and the saved ones
	 * are laid side by side, list by list, every reference on both sides followed to the
	 * blocks it stands for (`placed_side_by_side()`). A saved block at the place of one of a
	 * lost reference's top-level blocks, with that block's name, and the most like it
	 * (`likeness()`) where several compete for the place, is its copy, whatever it gained
	 * or lost inside; one that holds a picture moves whole,
	 * as one pattern. A saved block at the place of a block the file had around the
	 * reference is that block, whatever its settings, and is never taken for the copy. A
	 * block 7.2 would have marked, the one block of a one-block pattern or a one-block
	 * pattern placed among another's blocks, that stands at no place is looked for among
	 * the saved blocks nothing was laid beside (`moved_copy()`), so it moves whole on 6.8
	 * too.
	 *
	 * @param array[]  $blocks    Parsed blocks, the ones that hold media marked `pbMedia`.
	 * @param string[] $lost      The file's references nothing was found for, each as often
	 *                            as it was lost.
	 * @param string[] $baselines The markup the references were lost from: the file, and
	 *                            the customization when there is one.
	 * @return array[]
	 */
	private static function media_by_lost_pattern( $blocks, $lost, $baselines = array() ) {
		$registry = WP_Block_Patterns_Registry::get_instance();
		$wanted   = array();
		foreach ( $lost as $slug ) {
			if ( $registry->is_registered( $slug ) ) {
				$wanted[ $slug ] = isset( $wanted[ $slug ] ) ? $wanted[ $slug ] + 1 : 1;
			}
		}
		foreach ( self::every_block( $blocks ) as $block ) {
			$mark = isset( $block['attrs']['metadata']['patternName'] ) ? $block['attrs']['metadata']['patternName'] : '';
			if ( is_string( $mark ) && isset( $wanted[ $mark ] ) && 0 === --$wanted[ $mark ] ) {
				unset( $wanted[ $mark ] );
			}
		}
		if ( ! $wanted ) {
			return $blocks;
		}

		// What the editor read is the customization where there is one, and its places count.
		$found   = array();
		$claimed = array();
		foreach ( array_reverse( array_values( $baselines ) ) as $at => $baseline ) {
			self::placed_side_by_side( parse_blocks( (string) $baseline ), $blocks, array(), $wanted, $at, $found, $claimed );
		}

		$taken = array();
		foreach ( $found as $copy ) {
			$slug = $copy['slug'];
			if ( ! isset( $taken[ $slug ][ $copy['occurrence'] ] ) && count( isset( $taken[ $slug ] ) ? $taken[ $slug ] : array() ) >= $wanted[ $slug ] ) {
				continue;
			}
			$taken[ $slug ][ $copy['occurrence'] ] = true;
			$blocks                                = self::with_copy_marked( $blocks, $copy['path'], $copy['as'], (string) $registry->get_registered( $copy['as'] )['title'] );
		}

		foreach ( $wanted as $slug => $count ) {
			$slots  = self::expanded( array( self::reference( $slug ) ) );
			$single = 1 === count( $slots );
			for ( $left = $count - count( isset( $taken[ $slug ] ) ? $taken[ $slug ] : array() ); $left > 0; $left-- ) {
				$moved = false;
				foreach ( $slots as $slot ) {
					$as = self::named_copy( $slot, $slug, $single );
					if ( '' === $as ) {
						continue;
					}
					$path = self::moved_copy( $blocks, $slot, $claimed );
					if ( null !== $path ) {
						$claimed[ implode( '/', $path ) ] = true;
						$blocks                           = self::with_copy_marked( $blocks, $path, $as, (string) $registry->get_registered( $as )['title'] );
						$moved                            = true;
					}
				}
				if ( ! $moved ) {
					break;
				}
			}
		}

		return $blocks;
	}

	/**
	 * Which pattern a block of a pattern is the copy of when it stands nowhere near its
	 * place: the one a WordPress that marks would have marked it with. That is the pattern
	 * itself when it is one block, or a one-block pattern it places as one of its blocks.
	 *
	 * @param array  $slot   One of the pattern's top-level blocks, references followed.
	 * @param string $slug   The pattern.
	 * @param bool   $single Whether the pattern is that one block.
	 * @return string The pattern the copy is named after; empty when it is not looked for.
	 */
	private static function named_copy( $slot, $slug, $single ) {
		$mark = isset( $slot['attrs']['metadata']['patternName'] ) && is_string( $slot['attrs']['metadata']['patternName'] ) ? $slot['attrs']['metadata']['patternName'] : '';
		if ( '' !== $mark && WP_Block_Patterns_Registry::get_instance()->is_registered( $mark ) ) {
			return $mark;
		}

		return $single ? $slug : '';
	}

	/**
	 * Where, among the saved blocks nothing was laid beside, the copy of one of a pattern's
	 * blocks went: the block with its name that holds a picture and is most like it, and
	 * like it enough: it shares a block besides its own name with the pattern's block
	 * (`likeness()`), or shows the same file (`same_media()`). A block inside or around a
	 * copy already found, or inside a block that moves with its picture, is none.
	 *
	 * @param array[] $blocks  Parsed blocks, the ones that hold media marked `pbMedia`.
	 * @param array   $slot    The pattern's block, references followed.
	 * @param bool[]  $claimed The paths of the saved blocks laid beside one of the file's.
	 * @param int[]   $path    Where the blocks are.
	 * @return int[]|null The path of the copy, or null.
	 */
	private static function moved_copy( $blocks, $slot, $claimed, $path = array() ) {
		$names = self::names_of( $slot );
		$best  = null;
		$walk  = static function ( $siblings, $at ) use ( &$walk, &$best, $slot, $names, $claimed ) {
			foreach ( $siblings as $index => $block ) {
				if ( empty( $block['blockName'] ) || ! empty( $block['pbCopy'] ) ) {
					continue;
				}
				$here = array_merge( $at, array( $index ) );
				if ( $block['blockName'] === $slot['blockName'] && ! isset( $claimed[ implode( '/', $here ) ] ) && self::media_paths( $block ) && ! self::holds_a_copy( $block ) ) {
					$expanded = self::expanded( array( $block ) );
					$like     = null;
					if ( $expanded && ( null !== self::likeness( $names, self::names_of( $expanded[0] ) ) || self::same_media( $slot, $block ) ) ) {
						$like = (int) self::likeness( $names, self::names_of( $expanded[0] ), false );
					}
					if ( null !== $like && ( null === $best || $like > $best['like'] ) ) {
						$best = array(
							'like' => $like,
							'path' => $here,
						);
					}
				}
				if ( empty( $block['pbMedia'] ) && ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $here );
				}
			}
		};
		$walk( $blocks, $path );

		return null === $best ? null : $best['path'];
	}

	/**
	 * Whether a saved block shows a file a pattern's block shows.
	 *
	 * @param array $theirs The pattern's block, references followed.
	 * @param array $ours   A saved block, its media marked `pbMedia`.
	 * @return bool
	 */
	private static function same_media( $theirs, $ours ) {
		$found = self::nothing_found();
		foreach ( self::every_block( array( $theirs ) ) as $block ) {
			self::block_as_paths( $block, $found );
		}

		$shown = array();
		foreach ( self::media_paths( $ours ) as $held ) {
			$shown = array_merge( $shown, array_keys( $held['media'] ) );
		}

		return (bool) array_intersect( array_keys( $found['media'] ), $shown );
	}

	/**
	 * Whether a block holds a block already marked as a pattern's copy.
	 *
	 * @param array $block A parsed block.
	 * @return bool
	 */
	private static function holds_a_copy( $block ) {
		foreach ( self::every_block( isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array() ) as $inner ) {
			if ( ! empty( $inner['pbCopy'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Lays one list of the file's blocks beside the list of saved blocks in its place, and
	 * notes each saved block that stands where one of a lost reference's top-level blocks
	 * stood. A block the file had around such a reference is followed into, beside the
	 * saved block in its place.
	 *
	 * Each list is read with every reference followed, so a pattern of several blocks takes
	 * as many places on either side, and a restored reference stands beside the reference
	 * it was. The lists are matched by `side_by_side()`, so a block someone added, moved or
	 * took out moves nothing else from its place.
	 *
	 * @param array[] $file    Sibling blocks of the file.
	 * @param array[] $saved   The saved sibling blocks in their place.
	 * @param int[]   $path    Where the saved list is: the index of each block on the way.
	 * @param int[]   $wanted  The lost patterns, by slug.
	 * @param int     $source  Which baseline the file's blocks are of.
	 * @param array[] $found   Each place found: `path`, `slug`, `as` (the pattern the copy
	 *                         is named after), `occurrence`.
	 * @param bool[]  $claimed The path of each saved block laid beside one of the file's.
	 * @return void
	 */
	private static function placed_side_by_side( $file, $saved, $path, $wanted, $source, &$found, &$claimed ) {
		$theirs = array();
		foreach ( $file as $index => $block ) {
			if ( ! self::is_named( $block ) ) {
				continue;
			}
			if ( self::is_plain_reference( $block ) ) {
				$slots = self::expanded( array( $block ) );
				foreach ( $slots as $slot => $top ) {
					$theirs[] = array(
						'name'       => (string) $top['blockName'],
						'signature'  => self::signature( $top ),
						'names'      => self::names_of( $top ),
						'slug'       => $block['attrs']['slug'],
						'as'         => self::named_copy( $top, $block['attrs']['slug'], true ),
						'occurrence' => $source . ':' . implode( '/', $path ) . '/' . $index . ':' . $slot,
					);
				}
				continue;
			}
			$expanded = self::expanded( array( $block ) );
			$theirs[] = array(
				'name'      => (string) $block['blockName'],
				'signature' => $expanded ? self::signature( $expanded[0] ) : '',
				'names'     => $expanded ? self::names_of( $expanded[0] ) : array( (string) $block['blockName'] ),
				'around'    => self::references_any( array( $block ), $wanted ) ? $block : null,
			);
		}

		$ours = array();
		foreach ( $saved as $index => $block ) {
			if ( ! self::is_named( $block ) ) {
				continue;
			}
			// A reference that stands is the pattern, not a copy of it.
			$reference = 'core/pattern' === $block['blockName'];
			foreach ( $reference ? self::expanded( array( $block ) ) : array( $block ) as $top ) {
				$expanded = $reference ? array( $top ) : self::expanded( array( $top ) );
				$ours[]   = array(
					'name'      => (string) $top['blockName'],
					'signature' => $expanded ? self::signature( $expanded[0] ) : '',
					'names'     => $expanded ? self::names_of( $expanded[0] ) : array( (string) $top['blockName'] ),
					'index'     => $reference ? null : $index,
				);
			}
		}

		foreach ( self::side_by_side( $theirs, $ours ) as $pair ) {
			list( $their, $our ) = $pair;
			$index               = $ours[ $our ]['index'];
			if ( null === $index ) {
				continue;
			}
			$claimed[ implode( '/', array_merge( $path, array( $index ) ) ) ] = true;

			if ( isset( $theirs[ $their ]['slug'] ) ) {
				if ( isset( $wanted[ $theirs[ $their ]['slug'] ] ) ) {
					$found[] = array(
						'path'       => array_merge( $path, array( $index ) ),
						'slug'       => $theirs[ $their ]['slug'],
						'as'         => $theirs[ $their ]['as'],
						'occurrence' => preg_replace( '/:\d+$/', '', $theirs[ $their ]['occurrence'] ),
					);
				}
			} elseif ( null !== $theirs[ $their ]['around'] && empty( $saved[ $index ]['pbMedia'] ) && ! empty( $saved[ $index ]['innerBlocks'] ) ) {
				// A block that moves with its picture takes whatever it holds along.
				self::placed_side_by_side( (array) $theirs[ $their ]['around']['innerBlocks'], $saved[ $index ]['innerBlocks'], array_merge( $path, array( $index ) ), $wanted, $source, $found, $claimed );
			}
		}
	}

	/**
	 * Which of two lists of blocks stand in each other's places.
	 *
	 * Two blocks can stand in each other's place when they have the same name and are the
	 * same block, or are like each other enough (`likeness()`). Of the ways to lay the lists
	 * side by side in their order, the one taken pairs the most such blocks, a block the
	 * same on both sides counting twice; between ways that pair as many, the one whose
	 * pairs are most alike. So a block of the same name that shares less with the one in a
	 * place than another block does is not taken for it.
	 *
	 * Then, between each two pairs, what is left on both sides is laid side by side by name
	 * alone, the more alike first: a block that is the one of its name in a place stands in
	 * it, however little else it shares, and likeness only chooses between blocks that
	 * compete for one place.
	 *
	 * @param array[] $theirs Each a `name`, a `signature` and its `names` (`names_of()`).
	 * @param array[] $ours   Each a `name`, a `signature` and its `names`.
	 * @return int[][] Pairs of indexes, in order.
	 */
	private static function side_by_side( $theirs, $ours ) {
		$pairs  = array();
		$before = array( -1, -1 );
		foreach ( array_merge( self::laid_side_by_side( $theirs, $ours, true ), array( array( count( $theirs ), count( $ours ) ) ) ) as $pair ) {
			$rows = range( $before[0] + 1, $pair[0] - 1 );
			$cols = range( $before[1] + 1, $pair[1] - 1 );
			if ( $pair[0] - $before[0] > 1 && $pair[1] - $before[1] > 1 ) {
				$gap = self::laid_side_by_side(
					array_values( array_intersect_key( $theirs, array_flip( $rows ) ) ),
					array_values( array_intersect_key( $ours, array_flip( $cols ) ) ),
					false
				);
				foreach ( $gap as $inner ) {
					$pairs[] = array( $rows[ $inner[0] ], $cols[ $inner[1] ] );
				}
			}
			if ( $pair[0] < count( $theirs ) ) {
				$pairs[] = $pair;
			}
			$before = $pair;
		}

		return $pairs;
	}

	/**
	 * One way of laying two lists of blocks side by side in their order: the one that pairs
	 * the most blocks of the same name, a block the same on both sides counting twice, and
	 * of those the one whose pairs are most alike.
	 *
	 * @param array[] $theirs Each a `name`, a `signature` and its `names` (`names_of()`).
	 * @param array[] $ours   Each a `name`, a `signature` and its `names`.
	 * @param bool    $enough Whether only blocks like each other enough can be paired.
	 * @return int[][] Pairs of indexes, in order.
	 */
	private static function laid_side_by_side( $theirs, $ours, $enough ) {
		$rows = count( $theirs );
		$cols = count( $ours );

		// A pair's worth: how much it counts first, how alike its blocks are after that.
		$unit = 1;
		foreach ( $theirs as $their ) {
			$unit += 1024 * count( $their['names'] );
		}
		$worth = array();
		for ( $row = 0; $row < $rows; $row++ ) {
			for ( $col = 0; $col < $cols; $col++ ) {
				if ( $theirs[ $row ]['name'] !== $ours[ $col ]['name'] ) {
					continue;
				}
				$same = $theirs[ $row ]['signature'] === $ours[ $col ]['signature'];
				if ( $same || ! $enough || null !== self::likeness( $theirs[ $row ]['names'], $ours[ $col ]['names'] ) ) {
					$worth[ $row ][ $col ] = ( $same ? 2 : 1 ) * $unit + (int) self::likeness( $theirs[ $row ]['names'], $ours[ $col ]['names'], false );
				}
			}
		}

		$score = array_fill( 0, $rows + 1, array_fill( 0, $cols + 1, 0 ) );
		for ( $row = $rows - 1; $row >= 0; $row-- ) {
			for ( $col = $cols - 1; $col >= 0; $col-- ) {
				$best = max( $score[ $row + 1 ][ $col ], $score[ $row ][ $col + 1 ] );
				if ( isset( $worth[ $row ][ $col ] ) ) {
					$best = max( $best, $score[ $row + 1 ][ $col + 1 ] + $worth[ $row ][ $col ] );
				}
				$score[ $row ][ $col ] = $best;
			}
		}

		$pairs = array();
		$row   = 0;
		$col   = 0;
		while ( $row < $rows && $col < $cols ) {
			if ( isset( $worth[ $row ][ $col ] ) && $score[ $row ][ $col ] === $score[ $row + 1 ][ $col + 1 ] + $worth[ $row ][ $col ] ) {
				$pairs[] = array( $row, $col );
				++$row;
				++$col;
			} elseif ( $score[ $row + 1 ][ $col ] >= $score[ $row ][ $col + 1 ] ) {
				++$row;
			} else {
				++$col;
			}
		}

		return $pairs;
	}

	/**
	 * The names of a block and of every block inside it, depth first: what `likeness()`
	 * compares. At most the first 256, which is more than any copy worth telling apart
	 * holds.
	 *
	 * @param array $block A parsed block whose references were followed.
	 * @return string[]
	 */
	private static function names_of( $block ) {
		$names = array();
		$walk  = static function ( $one ) use ( &$walk, &$names ) {
			if ( count( $names ) >= 256 || empty( $one['blockName'] ) ) {
				return;
			}
			$names[] = (string) $one['blockName'];
			foreach ( isset( $one['innerBlocks'] ) ? (array) $one['innerBlocks'] : array() as $inner ) {
				$walk( $inner );
			}
		};
		$walk( $block );

		return $names;
	}

	/**
	 * How like a block is to the block of the file or of a pattern it may stand in for, by
	 * their shapes: the longest run of block names the two share in the same order, depth
	 * first, the block's own name included, and after that the nearer their sizes the
	 * better. Settings and words are not compared: the copy is someone's to change.
	 *
	 * A block is like enough only when it shares more than its own name with one that holds
	 * blocks: a group of a heading and a picture is not stood in for by a group of a cover.
	 * One that holds nothing is stood in for by any block of its name. Asked only how alike,
	 * any two blocks with a name in common are.
	 *
	 * @param string[] $theirs The names of the file's or the pattern's block (`names_of()`).
	 * @param string[] $ours   The names of the saved block.
	 * @param bool     $enough Whether a block that is not like enough is none.
	 * @return int|null How alike, more being more; null when not like enough.
	 */
	private static function likeness( $theirs, $ours, $enough = true ) {
		$rows = count( $theirs );
		$cols = count( $ours );
		if ( ! $rows || ! $cols ) {
			return null;
		}

		$previous = array_fill( 0, $cols + 1, 0 );
		for ( $row = 1; $row <= $rows; $row++ ) {
			$current = array( 0 );
			for ( $col = 1; $col <= $cols; $col++ ) {
				$current[ $col ] = $theirs[ $row - 1 ] === $ours[ $col - 1 ] ? $previous[ $col - 1 ] + 1 : max( $previous[ $col ], $current[ $col - 1 ] );
			}
			$previous = $current;
		}
		$shared = $previous[ $cols ];

		if ( $shared < ( $enough ? min( 2, $rows ) : 1 ) ) {
			return null;
		}

		return $shared * 1024 - min( 1023, abs( $rows - $cols ) );
	}

	/**
	 * Whether blocks, or the blocks inside them, reference one of some patterns.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param int[]   $slugs  The patterns, by slug.
	 * @return bool
	 */
	private static function references_any( $blocks, $slugs ) {
		foreach ( self::every_block( $blocks ) as $block ) {
			if ( self::is_plain_reference( $block ) && isset( $slugs[ $block['attrs']['slug'] ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Blocks in which the one at a path, when it holds media and is no copy already, is
	 * marked as a pattern's copy to move whole.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param int[]   $path   The index of each block on the way down.
	 * @param string  $slug   The pattern.
	 * @param string  $title  Its title.
	 * @return array[]
	 */
	private static function with_copy_marked( $blocks, $path, $slug, $title ) {
		$index = array_shift( $path );
		if ( ! isset( $blocks[ $index ] ) ) {
			return $blocks;
		}

		$block = $blocks[ $index ];
		if ( $path ) {
			if ( empty( $block['pbMedia'] ) && empty( $block['pbCopy'] ) && ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::with_copy_marked( $block['innerBlocks'], $path, $slug, $title );
			}

			return $blocks;
		}

		$inside = array();
		foreach ( self::media_paths( $block ) as $held ) {
			$inside = array_merge( $inside, $held['media'] );
		}
		if ( ! empty( $block['pbCopy'] ) || ! $inside ) {
			return $blocks;
		}

		$block['pbMedia'] = $inside;
		$block['pbCopy']  = $slug;
		if ( ! self::has_media_pattern_name( $slug ) ) {
			$block['pbWord'] = $title;
		}
		$blocks[ $index ] = $block;

		return $blocks;
	}

	/**
	 * Whether a parsed block is a block rather than text between blocks.
	 *
	 * @param array $block A parsed block.
	 * @return bool
	 */
	private static function is_named( $block ) {
		return ! empty( $block['blockName'] );
	}

	/**
	 * How each block that holds media is reached from a block: the names on the way down,
	 * the block's own first, and the files at the end.
	 *
	 * @param array $block A parsed block, its media blocks marked `pbMedia`.
	 * @return array[] Each `names` and `media`.
	 */
	private static function media_paths( $block ) {
		if ( empty( $block['blockName'] ) ) {
			return array();
		}
		if ( ! empty( $block['pbMedia'] ) ) {
			return array(
				array(
					'names' => array( $block['blockName'] ),
					'media' => $block['pbMedia'],
				),
			);
		}

		$paths = array();
		foreach ( isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array() as $inner ) {
			foreach ( self::media_paths( $inner ) as $reached ) {
				array_unshift( $reached['names'], $block['blockName'] );
				$paths[] = $reached;
			}
		}

		return $paths;
	}

	/**
	 * Whether a pattern's name is one this class gives the patterns it makes.
	 *
	 * @param string $slug A namespaced pattern name.
	 * @return bool
	 */
	private static function has_media_pattern_name( $slug ) {
		$parts = explode( '/', (string) $slug, 2 );

		return 0 === strpos( (string) end( $parts ), self::MEDIA_PATTERN_PREFIX );
	}

	/**
	 * Whether a pattern is one this class made of a template's media, for this template,
	 * as it made it, and nothing else places it: the only kind it may write over or reuse.
	 *
	 * The name says the pattern was made here, and its file's header has to be exactly the
	 * one written for it (`header_as_made()`). A pattern someone wrote, renamed, retitled,
	 * described, filed, put in the inserter or made synced, or placed anywhere else, is
	 * theirs.
	 *
	 * @param Pattern_File_Store $store The pattern store.
	 * @param string             $slug  A pattern's name.
	 * @param array              $owner The template being saved: path, post_type, slug,
	 *                                  title.
	 * @return bool
	 */
	private static function is_own_media_pattern( $store, $slug, $owner ) {
		if ( ! self::has_media_pattern_name( $slug ) ) {
			return false;
		}

		$pattern = $store->find_theme_pattern( $slug );
		$path    = $pattern ? $store->get_pattern_filepath( $pattern ) : null;
		if ( ! is_string( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own pattern file.
		if ( ! self::header_as_made( (string) file_get_contents( $path ), $slug, $owner ) ) {
			return false;
		}

		$places = Pattern_Builder_References::places( Pattern_Builder_References::token_of( $pattern ) );
		if ( $places['plugins'] ) {
			return false;
		}
		foreach ( $places['files'] as $file ) {
			if ( isset( $file['theme'] ) || $owner['path'] . '.html' !== $file['file'] ) {
				return false;
			}
		}
		foreach ( $places['posts'] as $place ) {
			$post = get_post( $place['id'] );
			// The template's own customization is folded into the file by this save.
			if ( ! $post || $owner['post_type'] !== $post->post_type || $owner['slug'] !== $post->post_name ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a pattern file's header is exactly what `media_as_patterns_in()` writes for a
	 * pattern of a template's media: its title as made, its slug, `Inserter: no` and the
	 * mark naming this template, and not one line more.
	 *
	 * The title as made is the template's title and the word for the block, numbered when
	 * the name is: "Header image", "Header image 2". Whatever a person changes in Pattern
	 * Builder's editor or by hand shows here, so a pattern whose header is anything else
	 * is someone's.
	 *
	 * @param string $file  The pattern file's content.
	 * @param string $slug  The pattern's name.
	 * @param array  $owner The template being saved: path, slug, title.
	 * @return bool
	 */
	private static function header_as_made( $file, $slug, $owner ) {
		if ( ! preg_match( '#^<\?php\s*/\*\*(.*?)\*/#s', $file, $comment ) ) {
			return false;
		}

		$lines = array();
		foreach ( explode( "\n", $comment[1] ) as $line ) {
			$line = trim( (string) preg_replace( '/^\s*\*/', '', $line ) );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( '/^([^:]+):\s*(.*)$/', $line, $header ) ) {
				return false;
			}
			$key = strtolower( trim( $header[1] ) );
			if ( isset( $lines[ $key ] ) ) {
				return false;
			}
			$lines[ $key ] = trim( $header[2] );
		}

		$made_for = strtolower( self::MEDIA_PATTERN_HEADER );
		if ( 4 !== count( $lines ) || ! isset( $lines['title'], $lines['slug'], $lines['inserter'], $lines[ $made_for ] )
			|| $slug !== $lines['slug'] || 'no' !== $lines['inserter'] || $owner['path'] !== $lines[ $made_for ] ) {
			return false;
		}

		$lead = (string) $owner['title'] . ' ';
		if ( 0 !== strpos( $lines['title'], $lead ) ) {
			return false;
		}

		// The title is the template's and the word, exactly, and the number the name has.
		$store = new Pattern_File_Store();
		$base  = self::MEDIA_PATTERN_PREFIX . $owner['slug'] . '-';
		$word  = substr( $lines['title'], strlen( $lead ) );
		$reads = array( array( $word, '' ) );
		if ( preg_match( '/^(.+) (\d+)$/', $word, $numbered ) ) {
			$reads[] = array( $numbered[1], '-' . $numbered[2] );
		}
		foreach ( $reads as $read ) {
			if ( self::is_made_word( $read[0] ) && $store->theme_name_for( $base . $read[0] ) . $read[1] === $slug ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a word is one a pattern made of a template's media is titled with: the word
	 * for the block that holds the media, or the title of the pattern a copy was placed
	 * from, as it is written, letter for letter.
	 *
	 * @param string $word The title's end.
	 * @return bool
	 */
	private static function is_made_word( $word ) {
		if ( in_array( $word, self::media_words(), true ) ) {
			return true;
		}
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			if ( isset( $pattern['title'] ) && $word === (string) $pattern['title'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Make a theme pattern of each block that holds a file of the media library or the
	 * theme, and put a reference in its place.
	 *
	 * A template file is plain HTML, and only a pattern file can say where the theme is. So
	 * the block goes into a pattern, written as every theme pattern is, which moves the file
	 * into the theme and writes the call that finds it there. The pattern is kept out of the
	 * inserter, titled after the template ("Header image"), and marked as made for it: its
	 * name begins `MEDIA_PATTERN_PREFIX` and its header says which template.
	 *
	 * Only a pattern with that mark, for this template, that nothing else places, is ever
	 * written over, when its blocks came back changed. Anything else gets a pattern of its
	 * own, numbered when the name is taken.
	 *
	 * @param array[]  $blocks    Parsed blocks, the ones to move marked `pbMedia`.
	 * @param string[] $unclaimed The file's references nothing was found for.
	 * @param array    $work      The save: `title`, `owner`, `store`, `restored`,
	 *                            `baselines`, and what it collects: `notes`, `undo`,
	 *                            `kept` (the references written over), `copied` (the
	 *                            patterns whose copy became a pattern), `written` (every
	 *                            pattern written) and `changed`.
	 * @return array[]|WP_Error The blocks, or why a pattern could not be written.
	 */
	private static function media_as_patterns( $blocks, $unclaimed, &$work ) {
		$work['own']     = array();
		$work['copied']  = array();
		$work['written'] = array();
		$blocks          = self::media_by_lost_pattern( self::media_by_copy( $blocks ), $unclaimed, $work['baselines'] );

		foreach ( array_unique( $unclaimed ) as $slug ) {
			if ( in_array( $slug, $work['restored'], true ) ) {
				continue;
			}
			if ( self::is_own_media_pattern( $work['store'], $slug, $work['owner'] ) ) {
				$work['own'][] = $slug;
			}
		}
		$blocks = self::own_copies_paired( $blocks, $work['own'], $work['store'] );

		$moves = false;
		foreach ( self::every_block( $blocks ) as $block ) {
			$moves = $moves || ! empty( $block['pbMedia'] );
		}
		$work['orphans'] = $moves ? self::orphaned_media_patterns( $blocks, $work ) : array();

		return self::media_as_patterns_in( $blocks, $work );
	}

	/**
	 * Blocks in which each of the template's own media patterns the file lost is paired with
	 * the block that is its copy, which is then marked with it, and no other block is.
	 *
	 * The editor's mark says it first, where there is one. Every other pattern is paired with
	 * the block of its own kind that is most like it (`likeness()`), and of blocks alike in
	 * that, the one that shows the same file, then the one with more attributes the same,
	 * then the first. Where the block stands is not asked: a person who moves the template's
	 * pictures about and changes them has not swapped what each pattern is. A block of
	 * another kind never takes the pattern, nor does a block marked with, or standing in the
	 * place of, another pattern's copy. A block left unpaired gets a pattern of its own.
	 *
	 * @param array[]            $blocks Parsed blocks, the ones to move marked `pbMedia`.
	 * @param string[]           $own    The template's own media patterns the file lost.
	 * @param Pattern_File_Store $store  The pattern store.
	 * @return array[]
	 */
	private static function own_copies_paired( $blocks, $own, $store ) {
		$units = array();
		self::each_moving_block(
			$blocks,
			static function ( $block ) use ( &$units ) {
				$units[] = $block;

				return $block;
			}
		);

		$paired = array();
		$taken  = array();
		foreach ( $units as $at => $block ) {
			$mark = isset( $block['attrs']['metadata']['patternName'] ) ? $block['attrs']['metadata']['patternName'] : '';
			if ( is_string( $mark ) && in_array( $mark, $own, true ) && ! isset( $taken[ $mark ] ) ) {
				$paired[ $at ]  = $mark;
				$taken[ $mark ] = true;
			}
		}

		$candidates = array();
		foreach ( $own as $slug ) {
			$pattern = isset( $taken[ $slug ] ) ? null : $store->find_theme_pattern( $slug );
			$root    = $pattern ? self::expanded( parse_blocks( (string) $pattern->content ) ) : array();
			if ( ! $root || empty( $root[0]['blockName'] ) ) {
				continue;
			}
			$root = $root[0];
			foreach ( $units as $at => $block ) {
				$mark = isset( $block['attrs']['metadata']['patternName'] ) ? $block['attrs']['metadata']['patternName'] : '';
				$copy = isset( $block['pbCopy'] ) ? $block['pbCopy'] : '';
				if ( isset( $paired[ $at ] ) || $root['blockName'] !== $block['blockName'] || ( is_string( $mark ) && '' !== $mark ) || ( '' !== $copy && ! in_array( $copy, $own, true ) ) ) {
					continue;
				}
				$theirs = isset( $root['attrs'] ) && is_array( $root['attrs'] ) ? $root['attrs'] : array();
				$ours   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
				$equal  = 0;
				foreach ( $theirs as $key => $value ) {
					$equal += 'metadata' !== $key && array_key_exists( $key, $ours ) && $ours[ $key ] === $value ? 1 : 0;
				}
				$candidates[] = array(
					'slug'  => $slug,
					'at'    => $at,
					'worth' => array(
						(int) self::likeness( self::names_of( $root ), self::names_of( $block ), false ),
						self::same_media( $root, $block ) ? 1 : 0,
						$equal,
						-$at,
					),
				);
			}
		}
		usort(
			$candidates,
			static function ( $one, $other ) {
				return $other['worth'] <=> $one['worth'];
			}
		);
		foreach ( $candidates as $candidate ) {
			if ( ! isset( $paired[ $candidate['at'] ] ) && ! isset( $taken[ $candidate['slug'] ] ) ) {
				$paired[ $candidate['at'] ]  = $candidate['slug'];
				$taken[ $candidate['slug'] ] = true;
			}
		}

		$at = 0;
		return self::each_moving_block(
			$blocks,
			static function ( $block ) use ( &$at, $paired, $own ) {
				if ( isset( $paired[ $at ] ) ) {
					$block['pbCopy'] = $paired[ $at ];
					unset( $block['pbWord'] );
				} elseif ( isset( $block['pbCopy'] ) && in_array( $block['pbCopy'], $own, true ) ) {
					unset( $block['pbCopy'], $block['pbWord'] );
				}
				++$at;

				return $block;
			}
		);
	}

	/**
	 * Blocks with each block that moves into a pattern, in document order, given to a
	 * function that answers it as it is to be. A block inside one that moves is not given.
	 *
	 * @param array[]  $blocks Parsed blocks, the ones to move marked `pbMedia`.
	 * @param callable $change Takes a block and answers it.
	 * @return array[]
	 */
	private static function each_moving_block( $blocks, $change ) {
		foreach ( $blocks as $index => $block ) {
			if ( ! empty( $block['pbMedia'] ) ) {
				$blocks[ $index ] = $change( $block );
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::each_moving_block( $block['innerBlocks'], $change );
			}
		}

		return $blocks;
	}

	/**
	 * This template's own media patterns that nothing references any more: an earlier save
	 * made them, and a later one took the picture out. The next picture of the template
	 * that would take the same name is written into one of them instead of a new pattern.
	 *
	 * Each has both marks, the name and the header naming this template, and nothing
	 * places it: no file of the theme, this template's own included, no pattern a plugin
	 * registered, no post, and not the save being written.
	 *
	 * @param array[] $blocks The blocks being saved.
	 * @param array   $work   The save, as `media_as_patterns()` describes it.
	 * @return string[] Pattern names.
	 */
	private static function orphaned_media_patterns( $blocks, $work ) {
		$held = self::references_in( $work['baselines'] );
		foreach ( self::every_block( $blocks ) as $block ) {
			if ( self::is_plain_reference( $block ) ) {
				$held[] = $block['attrs']['slug'];
			}
		}

		$prefix  = get_stylesheet() . '/' . self::MEDIA_PATTERN_PREFIX . $work['owner']['slug'] . '-';
		$orphans = array();
		foreach ( $work['store']->get_theme_pattern_slugs() as $slug ) {
			if ( 0 !== strpos( $slug, $prefix ) || in_array( $slug, $held, true ) || in_array( $slug, $work['own'], true ) ) {
				continue;
			}
			// One changed after the editor read the template is someone's newer work.
			if ( self::is_own_media_pattern( $work['store'], $slug, $work['owner'] ) && true === self::may_write_over( $work['store'], $slug, true ) ) {
				$orphans[] = $slug;
			}
		}
		sort( $orphans );

		return $orphans;
	}

	/**
	 * Whether a block's media came from the media library, rather than being the theme's
	 * own files already: only then was anything moved into the theme.
	 *
	 * @param array $media The block's files, as `with_media_absolute()` collects them.
	 * @return bool
	 */
	private static function from_the_library( $media ) {
		$uploads = trailingslashit( (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH ) );
		foreach ( $media as $address => $written ) {
			foreach ( array( $address, $written ) as $url ) {
				if ( 0 === strpos( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), $uploads ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * One list of blocks, and every list below it, with each block marked `pbMedia` made a
	 * pattern.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param array   $work   The save, as `media_as_patterns()` describes it, with `own`,
	 *                        its patterns that may be written over.
	 * @return array[]|WP_Error
	 */
	private static function media_as_patterns_in( $blocks, &$work ) {
		$store = $work['store'];

		foreach ( $blocks as $index => $block ) {
			if ( empty( $block['pbMedia'] ) ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$inner = self::media_as_patterns_in( $block['innerBlocks'], $work );
					if ( is_wp_error( $inner ) ) {
						return $inner;
					}
					$blocks[ $index ]['innerBlocks'] = $inner;
				}
				continue;
			}

			$media = $block['pbMedia'];
			$copy  = isset( $block['pbCopy'] ) ? $block['pbCopy'] : '';
			$word  = isset( $block['pbWord'] ) ? $block['pbWord'] : self::media_word( $block );
			unset( $block['pbMedia'], $block['pbWord'], $block['pbCopy'], $block['pbNotes'] );

			// The pattern to write over: the template's own the block was paired with.
			$over        = '' !== $copy && in_array( $copy, $work['own'], true ) ? $copy : '';
			$work['own'] = array_values( array_diff( $work['own'], array( $over ) ) );
			$allowed     = '' === $over ? true : self::may_write_over( $store, $over );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			$over = true === $allowed ? $over : '';

			// A new pattern's name, numbered when it is taken, unless one of this template's
			// own that nothing references any more already has it.
			$name   = '';
			$base   = self::MEDIA_PATTERN_PREFIX . $work['owner']['slug'] . '-' . $word;
			$wanted = $store->theme_name_for( $base );
			if ( '' === $over ) {
				foreach ( $work['orphans'] as $orphan ) {
					if ( $orphan === $wanted || 1 === preg_match( '/^' . preg_quote( $wanted, '/' ) . '-\d+$/', $orphan ) ) {
						$over = $orphan;
						break;
					}
				}
				$work['orphans'] = array_values( array_diff( $work['orphans'], array( $over ) ) );
				$name            = '' === $over ? $store->available_theme_name( $base ) : '';
			}

			$existing = '' === $over ? null : $store->find_theme_pattern( $over );

			if ( $existing ) {
				$pattern = $existing;
			} else {
				$name = '' === $name ? $store->available_theme_name( $base ) : $name;
				// Two of one template's pictures are told apart by title as by name.
				$number  = substr( $name, strlen( $wanted ) + 1 );
				$pattern = new Abstract_Pattern(
					array(
						'title'              => $work['title'] . ' ' . $word . ( $name !== $wanted && ctype_digit( $number ) ? ' ' . $number : '' ),
						'name'               => $name,
						'synced'             => false,
						'inserter'           => false,
						'source'             => 'theme',
						'additionalMetadata' => self::MEDIA_PATTERN_HEADER . ': ' . $work['owner']['path'],
					)
				);
			}
			$unmarked         = false;
			$pattern->content = serialize_blocks( self::without_pattern_marks( array( self::without_name_of_a_deleted_pattern( $block, $pattern ) ), $unmarked ) );

			$path = $existing ? $store->get_pattern_filepath( $existing ) : null;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a theme's own pattern file.
			$before  = is_string( $path ) && is_file( $path ) ? file_get_contents( $path ) : null;
			$assets  = self::asset_files();
			$removed = array();
			$saved   = $store->update_theme_pattern( $pattern, array( 'template_media' => true ), $removed );

			// Whatever the write brought into the theme goes back out with it.
			$brought = array_diff( self::asset_files(), $assets );
			foreach ( $brought as $asset ) {
				$work['undo'][] = array(
					'path'   => $asset,
					'before' => null,
				);
			}
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$path           = $store->get_pattern_filepath( $saved );
			$work['undo'][] = array(
				'path'   => is_string( $path ) ? $path : '',
				'before' => $before,
			);

			$left = array_filter( array_column( $removed, 'siteUrl' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the pattern file just written.
			$file = is_string( $path ) && is_file( $path ) ? (string) file_get_contents( $path ) : '';
			foreach ( $media as $address => $written ) {
				// The file is read back: an address still in it is a file that did not move.
				if ( false !== strpos( $file, (string) $address ) ) {
					$left[] = $written;
				}
			}
			if ( $left ) {
				// One file, however many ways the block named it; in full where it was.
				$files = array();
				foreach ( $left as $url ) {
					$at  = self::located( $url );
					$key = null === $at ? $url : $at['path'];
					if ( ! isset( $files[ $key ] ) || 0 !== strpos( $files[ $key ], 'http' ) ) {
						$files[ $key ] = $url;
					}
				}

				return self::site_data_refusal( array_map( array( __CLASS__, 'unmoved_file_problem' ), array_fill( 0, count( $files ), $block['blockName'] ), array_values( $files ) ) );
			}

			$work['written'][] = $saved->name;
			if ( $existing ) {
				$work['kept'][] = $saved->name;
			}
			if ( '' !== $copy ) {
				$work['copied'][] = $copy;
			}
			$blocks[ $index ] = self::reference( $saved->name );
			$work['changed']  = true;

			// A pattern written again as it was, which is what a page still holding the
			// picture it placed sends on every later save, is nothing this save did.
			if ( null !== $before && $before === $file && ! $brought ) {
				continue;
			}
			if ( '' === $copy || $copy === $saved->name ) {
				if ( self::from_the_library( $media ) && ( ! $existing || $brought ) ) {
					$work['notes'][] = sprintf(
						/* translators: 1: block name, 2: the pattern's title, in quotes. */
						__( 'A %1$s block held a file of this site, which a template file cannot reach. The block was moved into the theme as the pattern %2$s, with its file, and the template references the pattern.', 'pattern-builder' ),
						$block['blockName'],
						'“' . $saved->title . '”'
					);
				} elseif ( $existing ) {
					$work['notes'][] = sprintf(
						/* translators: %s: the pattern's title, in quotes. */
						__( 'What was changed here is written into the pattern %s, which is this template’s own and holds its picture.', 'pattern-builder' ),
						'“' . $saved->title . '”'
					);
				} else {
					$work['notes'][] = sprintf(
						/* translators: 1: block name, 2: the pattern's title, in quotes. */
						__( 'A %1$s block shows a file of the theme, which a template file cannot load. The block was written as the pattern %2$s, and the template references the pattern.', 'pattern-builder' ),
						$block['blockName'],
						'“' . $saved->title . '”'
					);
				}
			} else {
				$work['notes'][] = sprintf(
					/* translators: 1: pattern slug, 2: the new pattern's title, in quotes. */
					__( 'The blocks placed from the pattern %1$s are not that pattern as they are here, and they hold a file of this site, which a template file cannot reach. They were written as the pattern %2$s, which is this template’s own, and the template references it. %1$s itself was not changed.', 'pattern-builder' ),
					$copy,
					'“' . $saved->title . '”'
				);
			}
			$work['notes'] = array_merge( $work['notes'], Pattern_Builder_Site_Data::messages( $removed ) );
		}

		return $blocks;
	}

	/**
	 * A block without the name WordPress copied onto it from the pattern it is a copy of,
	 * when that pattern's file was deleted while the editor was open and the block is
	 * written back under the pattern's own name: nothing registered says what the pattern
	 * was titled then, and the title it is written under is that name.
	 *
	 * @param array            $block   A parsed block.
	 * @param Abstract_Pattern $pattern The pattern it is written into.
	 * @return array The block.
	 */
	private static function without_name_of_a_deleted_pattern( $block, $pattern ) {
		$metadata = isset( $block['attrs']['metadata'] ) && is_array( $block['attrs']['metadata'] ) ? $block['attrs']['metadata'] : array();
		if ( isset( $metadata['patternName'], $metadata['name'] ) && $pattern->name === $metadata['patternName'] && $pattern->title === $metadata['name'] && ! WP_Block_Patterns_Registry::get_instance()->is_registered( $pattern->name ) ) {
			unset( $block['attrs']['metadata']['name'] );
		}

		return $block;
	}

	/**
	 * What is said of a file that was to move into the theme and did not, by why.
	 *
	 * @param string $name A block's name.
	 * @param string $url  The file's address.
	 * @return string
	 */
	private static function unmoved_file_problem( $name, $url ) {
		$at      = self::located( $url );
		$path    = null === $at ? '' : rawurldecode( $at['path'] );
		$missing = false;
		foreach ( array(
			wp_get_upload_dir()['baseurl'] => wp_get_upload_dir()['basedir'],
			get_stylesheet_directory_uri() => get_stylesheet_directory(),
			get_template_directory_uri()   => get_template_directory(),
		) as $base => $folder ) {
			$prefix = trailingslashit( (string) wp_parse_url( $base, PHP_URL_PATH ) );
			if ( '' !== $path && 0 === strpos( $path, $prefix ) ) {
				$missing = ! is_file( trailingslashit( $folder ) . substr( $path, strlen( $prefix ) ) );
				break;
			}
		}

		return $missing
			? sprintf(
				/* translators: 1: block name, 2: a URL on this site. */
				__( 'A %1$s block shows %2$s, and there is no such file on this site’s disk to move into the theme. Choose the picture again, or take the block out.', 'pattern-builder' ),
				$name,
				$url
			)
			: sprintf(
				/* translators: 1: block name, 2: a URL on this site. */
				__( 'A %1$s block shows %2$s, which could not be moved into the theme: it is not a kind of file the media library accepts, it belongs to another theme, or the theme’s assets folder would not take it. Put the file in the theme’s own folder and name it from a pattern.', 'pattern-builder' ),
				$name,
				$url
			);
	}

	/**
	 * Move the media a template places directly into patterns of the theme, for a write
	 * that does nothing else to the markup: an agent's.
	 *
	 * This is the step a Save in the Site Editor takes for the same blocks, by the same
	 * code: each block that shows a file of this site's media library, or of the theme,
	 * becomes a pattern made for the template, written as every theme pattern is, and the
	 * markup references it. Markup that holds no such block comes back as it was given.
	 *
	 * @param string $content Block markup.
	 * @param string $type    "template" or "template-part".
	 * @param string $slug    Template slug.
	 * @param string $title   The template's title.
	 * @param string $file    The template's file as it is now; empty when there is none.
	 * @return array|WP_Error { content, notes, undo }: the markup to write, what a person
	 *                        should know, and what `undo_media_patterns()` takes when the
	 *                        template's own write then fails.
	 */
	public static function with_media_in_patterns( $content, $type, $slug, $title, $file = '' ) {
		$content = (string) $content;
		$marked  = false;
		$blocks  = self::with_media_marked( parse_blocks( $content ), $marked );
		if ( ! $marked ) {
			return array(
				'content' => $content,
				'notes'   => array(),
				'undo'    => array(),
			);
		}

		// The file's references the new markup no longer holds, each as often as it lost it.
		$unclaimed = self::references_in( array( (string) $file ) );
		foreach ( self::references_in( array( $content ) ) as $held ) {
			$at = array_search( $held, $unclaimed, true );
			if ( false !== $at ) {
				array_splice( $unclaimed, $at, 1 );
			}
		}

		$folders  = get_block_theme_folders( get_stylesheet() );
		$work     = array(
			'title'     => (string) $title,
			'owner'     => array(
				'path'      => $folders[ Pattern_Builder_Template_Store::post_type( $type ) ] . '/' . $slug,
				'post_type' => Pattern_Builder_Template_Store::post_type( $type ),
				'slug'      => (string) $slug,
				'title'     => (string) $title,
			),
			'store'     => new Pattern_File_Store(),
			'restored'  => array(),
			'baselines' => array( (string) $file ),
			'notes'     => array(),
			'undo'      => array(),
			'kept'      => array(),
			'changed'   => false,
		);
		$template = self::template_file( $type, $slug );
		$moved    = self::media_as_patterns( $blocks, $unclaimed, $work );
		if ( is_wp_error( $moved ) ) {
			self::undo_writes( $work['undo'] );

			return $moved;
		}

		return array(
			'content' => serialize_blocks( $moved ),
			'notes'   => array_values( array_unique( $work['notes'] ) ),
			'undo'    => array(
				'writes'   => $work['undo'],
				'template' => $template,
			),
		);
	}

	/**
	 * Takes back the patterns and files `with_media_in_patterns()` wrote, for a template
	 * whose own write then failed, unless the template's file was written before it failed:
	 * the file references them then.
	 *
	 * @param array $undo What `with_media_in_patterns()` answered under `undo`.
	 * @return void
	 */
	public static function undo_media_patterns( $undo ) {
		if ( ! empty( $undo['writes'] ) ) {
			self::undo_unless_written( $undo['writes'], $undo['template'] );
		}
	}

	/**
	 * Blocks in which each one that shows a file of the media library or the theme is
	 * marked `pbMedia`, its files addressed in full, and nothing else is touched.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @param bool    $marked Set true when a block was marked.
	 * @return array[]
	 */
	private static function with_media_marked( $blocks, &$marked ) {
		foreach ( $blocks as $index => $block ) {
			if ( empty( $block['blockName'] ) || 'core/pattern' === $block['blockName'] ) {
				continue;
			}

			$found = self::nothing_found();
			self::block_as_paths( $block, $found );

			if ( $found['media'] ) {
				$media            = array();
				$ignored          = array();
				$block            = self::with_media_absolute( $block, $media, $ignored );
				$block['pbMedia'] = $media;
				$blocks[ $index ] = $block;
				$marked           = true;
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::with_media_marked( $block['innerBlocks'], $marked );
			}
		}

		return $blocks;
	}

	/**
	 * Every file under the theme's `assets` folder, where a pattern write puts the media it
	 * moves.
	 *
	 * @return string[] Paths.
	 */
	private static function asset_files() {
		$folder = get_stylesheet_directory() . '/assets';
		if ( ! is_dir( $folder ) ) {
			return array();
		}

		$files = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) as $entry ) {
			if ( $entry->isFile() ) {
				$files[] = $entry->getPathname();
			}
		}

		return $files;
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
				'path'     => $saved['path'],
				'notes'    => array_values( array_unique( $saved['notes'] ) ),
				'patterns' => isset( $saved['patterns'] ) ? array_values( array_unique( $saved['patterns'] ) ) : array(),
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
	 * editor marked with the theme pattern it was placed from, is that pattern, and is
	 * written as the reference. A run that was changed is blocks, and stays blocks.
	 *
	 * What names a row of this site's database is taken out first, from what was saved and
	 * from each pattern alike, and each Navigation block is given its menu or left bare as
	 * `with_menus_written()` decides, so that what the editor adds on its own never reads
	 * as a change. During a save the blocks are compared with the editor's own writing of
	 * each pattern where it sent one; called by itself, with each pattern's file.
	 *
	 * @param string   $content   The markup the editor saved.
	 * @param string[] $baselines Markup whose references are looked for: the file as it was,
	 *                            and the customization when there is one.
	 * @param bool     $unmark    Whether the blocks left as blocks lose the mark of the
	 *                            pattern they were inlined from.
	 * @param array    $restored  Set to the slugs put back, one entry for each reference.
	 * @param array    $unclaimed Set to the baselines' references nothing was found for, in
	 *                            the order the baselines hold them.
	 * @return string The markup to write.
	 */
	public static function restore_references( $content, $baselines = array(), $unmark = true, &$restored = array(), &$unclaimed = array() ) {
		$baselines = array_values( (array) $baselines );
		$prepared  = self::prepared( (string) $content, isset( $baselines[0] ) ? (string) $baselines[0] : '' );
		$content   = is_wp_error( $prepared ) ? (string) $content : $prepared['content'];
		$changed   = false;
		$blocks    = self::restore_blocks( parse_blocks( $content ), $baselines, $changed, $restored, $unclaimed );

		if ( $unmark ) {
			$blocks = self::without_pattern_marks( $blocks, $changed );
		}

		return $changed ? serialize_blocks( $blocks ) : $content;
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
	 * Restore references in parsed blocks whose site data is already out.
	 *
	 * @param array[]  $blocks    The saved blocks.
	 * @param string[] $baselines Markup whose references are looked for.
	 * @param bool     $changed   Set true when a reference was put back.
	 * @param array    $restored  Set to the slugs put back.
	 * @param array    $unclaimed Set to the baselines' references nothing was found for.
	 * @return array[] The blocks.
	 */
	private static function restore_blocks( $blocks, $baselines, &$changed, &$restored = array(), &$unclaimed = array() ) {
		$restored = array();
		$search   = array(
			'candidates' => array(),
			'queue'      => self::references_in( $baselines ),
			'restored'   => array(),
		);

		$registry = WP_Block_Patterns_Registry::get_instance();
		$slugs    = array_fill_keys( $search['queue'], true );
		$marked   = array();
		foreach ( self::every_block( $blocks ) as $block ) {
			if ( isset( $block['attrs']['metadata']['patternName'] ) && is_string( $block['attrs']['metadata']['patternName'] ) ) {
				$marked[ $block['attrs']['metadata']['patternName'] ] = false;
			}
		}
		if ( $marked ) {
			// A mark is trusted only for a pattern of the theme's: a reference to anything
			// else would make the theme need whatever registered it.
			$theme = array_flip( ( new Pattern_File_Store() )->get_theme_pattern_slugs() );
			$slugs = $slugs + array_intersect_key( $marked, $theme );
		}

		// Against the editor's own writing of each pattern first, which knows everything the
		// editor rewrites on load; then against the files, for whatever sent no witness.
		foreach ( self::$witnesses ? array( true, false ) : array( false ) as $by_witness ) {
			self::$by_witness     = $by_witness;
			$search['candidates'] = array();

			foreach ( $slugs as $slug => $in_baseline ) {
				$slug = (string) $slug;
				if ( ! $registry->is_registered( $slug ) ) {
					continue;
				}

				$expanded = self::expanded( array( self::reference( $slug ) ) );
				if ( ! $expanded ) {
					continue;
				}

				$single     = 1 === count( $expanded );
				$signatures = array();
				foreach ( $expanded as $block ) {
					$signatures[] = self::signature( $block, $single ? $slug : '' );
				}

				$search['candidates'][ $slug ] = array(
					'signatures' => $signatures,
					'single'     => $single,
					'baseline'   => (bool) $in_baseline,
				);
			}

			if ( $search['candidates'] ) {
				$blocks = self::restore_in( $blocks, $search, $changed );
			}
		}
		self::$by_witness = false;

		$restored  = $search['restored'];
		$unclaimed = $search['queue'];

		return $blocks;
	}

	/**
	 * The plain references some markup holds, in document order, each as often as it is
	 * there.
	 *
	 * @param string[] $markups Block markup.
	 * @return string[] Pattern slugs.
	 */
	private static function references_in( $markups ) {
		$found = array();
		foreach ( (array) $markups as $position => $markup ) {
			if ( ! Pattern_Resolver::contains_pattern_block( $markup ) ) {
				continue;
			}

			$slugs = array();
			foreach ( self::every_block( parse_blocks( $markup ) ) as $block ) {
				if ( self::is_plain_reference( $block ) ) {
					$slugs[] = $block['attrs']['slug'];
				}
			}

			// A later baseline adds only what the earlier ones did not hold.
			foreach ( $slugs as $slug ) {
				if ( 0 === $position || ! in_array( $slug, $found, true ) ) {
					$found[] = $slug;
				}
			}
		}

		return $found;
	}

	/**
	 * Replace, in one list of sibling blocks and every list below it, each run that equals
	 * a candidate pattern with a reference to it.
	 *
	 * A run is looked for where the baselines placed the pattern, or where the editor marked
	 * a block with it; blocks that only happen to equal a pattern someone placed elsewhere
	 * stay blocks. Where two patterns have the same blocks, the one the baselines reach
	 * first is the one put back, so no reference changes what it points at.
	 *
	 * @param array[] $blocks  Sibling blocks, as parsed.
	 * @param array   $search  The candidates, the baselines' references still to be found,
	 *                         and the references put back so far.
	 * @param bool    $changed Set true when a reference was put back.
	 * @param array   $spans   Set to the first and last of the given blocks each returned
	 *                         block stands for.
	 * @return array[] The blocks.
	 */
	private static function restore_in( $blocks, &$search, &$changed, &$spans = array() ) {
		// Each named block as the blocks it stands for once every reference is followed, so
		// a pattern that nests another matches whichever of the two forms the editor kept.
		$sequence = array();
		foreach ( $blocks as $index => $block ) {
			$expanded = self::expanded( array( $block ) );
			$last     = count( $expanded ) - 1;
			foreach ( $expanded as $position => $one ) {
				$sequence[] = array(
					'block' => $one,
					'index' => $index,
					'first' => 0 === $position,
					'last'  => $last === $position,
				);
			}
		}

		$replace = array();
		$claimed = array();
		$length  = count( $sequence );
		$known   = array();
		$sign    = static function ( $position, $assume ) use ( &$known, $sequence ) {
			if ( ! isset( $known[ $position ][ $assume ] ) ) {
				$known[ $position ][ $assume ] = self::signature( $sequence[ $position ]['block'], $assume );
			}

			return $known[ $position ][ $assume ];
		};

		for ( $start = 0; $start < $length; $start++ ) {
			if ( ! $sequence[ $start ]['first'] ) {
				continue;
			}

			$source = $blocks[ $sequence[ $start ]['index'] ];
			$mark   = isset( $source['attrs']['metadata']['patternName'] ) ? $source['attrs']['metadata']['patternName'] : '';
			$kept   = self::is_plain_reference( $source ) ? $source['attrs']['slug'] : '';
			$best   = null;

			foreach ( $search['candidates'] as $slug => $candidate ) {
				$size = count( $candidate['signatures'] );
				if ( $start + $size > $length || ! $sequence[ $start + $size - 1 ]['last'] ) {
					continue;
				}

				$queued = array_search( $slug, $search['queue'], true );
				// Only where the baselines placed it, the editor marked it, or it still stands.
				if ( false === $queued && $mark !== $slug && $kept !== $slug ) {
					continue;
				}

				$matches = true;
				for ( $offset = 0; $offset < $size; $offset++ ) {
					$assume = ( 0 === $offset && $candidate['single'] ) ? $slug : '';
					if ( $sign( $start + $offset, $assume ) !== $candidate['signatures'][ $offset ] ) {
						$matches = false;
						break;
					}
				}
				if ( ! $matches ) {
					continue;
				}

				// Longest first; then the reference that still stands, the one marked, the
				// one the baselines reach first.
				$rank = array( -$size, $kept === $slug ? 0 : 1, $mark === $slug ? 0 : 1, false === $queued ? PHP_INT_MAX : $queued );
				if ( null === $best || $rank < $best['rank'] ) {
					$best = array(
						'rank'   => $rank,
						'slug'   => (string) $slug,
						'size'   => $size,
						'queued' => $queued,
					);
				}
			}

			if ( null === $best ) {
				continue;
			}

			$first = $sequence[ $start ]['index'];
			$final = $sequence[ $start + $best['size'] - 1 ]['index'];
			for ( $index = $first; $index <= $final; $index++ ) {
				$claimed[ $index ] = true;
			}
			if ( false !== $best['queued'] ) {
				array_splice( $search['queue'], $best['queued'], 1 );
			}

			// One block that is already a reference stays the reference it is.
			if ( $first !== $final || 'core/pattern' !== $blocks[ $first ]['blockName'] ) {
				$replace[ $first ]    = array( $final, $best['slug'] );
				$search['restored'][] = array(
					'slug'     => $best['slug'],
					'baseline' => false !== $best['queued'],
				);
			}
			$start += $best['size'] - 1;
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
			if ( ! isset( $claimed[ $index ] ) && ! empty( $block['innerBlocks'] ) ) {
				$inner_spans = array();
				$inner       = self::restore_in( $block['innerBlocks'], $search, $changed, $inner_spans );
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
	 * blocks the patterns are made of, each pattern's site data taken out as it is from
	 * what was saved. The one block of a pattern that is one block is marked with the
	 * pattern, as WordPress marks it when it inlines one.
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
				// Text outside any block is content too; the blank lines between blocks are not.
				if ( '' !== trim( (string) $block['innerHTML'] ) ) {
					$result[] = $block;
				}
				continue;
			}

			if ( self::is_plain_reference( $block ) ) {
				$slug = $block['attrs']['slug'];
				if ( isset( $expanding[ $slug ] ) ) {
					continue;
				}
				if ( $registry->is_registered( $slug ) ) {
					$pattern  = $registry->get_registered( $slug );
					$markup   = self::$by_witness && isset( self::$witnesses[ $slug ] ) ? self::$witnesses[ $slug ] : (string) $pattern['content'];
					$markup   = trim( $markup );
					$stripped = Pattern_Builder_Site_Data::strip( $markup );
					$inner    = self::expanded( parse_blocks( is_wp_error( $stripped ) ? $markup : $stripped['content'] ), $expanding + array( $slug => true ) );
					if ( 1 === count( $inner ) && ! empty( $inner[0]['blockName'] ) && ! isset( $inner[0]['attrs']['metadata']['patternName'] ) ) {
						$inner[0]['attrs']['metadata']['patternName'] = $slug;
					}
					$result = array_merge( $result, $inner );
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
	 * Two blocks are the same when they have the same name, the same attributes under the
	 * same keys, the same HTML, and the same inner blocks. Only what the editor is known to
	 * rewrite without anyone asking is evened out, and each of those is named in
	 * `canonical_attributes()` and `html_tokens()`. Anything else is a difference: taking a
	 * change for the pattern would replace someone's work with the reference.
	 *
	 * @param array  $block  A parsed block whose references were followed.
	 * @param string $assume A pattern to read the block as marked with, when it is not.
	 * @return string
	 */
	private static function signature( $block, $assume = '' ) {
		if ( empty( $block['blockName'] ) ) {
			return 'freeform:' . md5( trim( (string) $block['innerHTML'] ) );
		}

		$name  = (string) $block['blockName'];
		$inner = isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array();
		$html  = array();

		foreach ( array_values( array_filter( (array) $block['innerContent'], 'is_string' ) ) as $chunk ) {
			$html = array_merge( $html, self::html_tokens( $chunk, $name ) );
		}

		$signatures = array();
		foreach ( $inner as $inner_block ) {
			$signatures[] = self::signature( $inner_block );
		}

		return md5( (string) wp_json_encode( array( $name, self::canonical_attributes( $block, $assume ), $html, $signatures ) ) );
	}

	/**
	 * A block's attributes as a keyed structure two writings of the same block share.
	 *
	 * Evened out, and nothing else:
	 * - an attribute absent and the same attribute at the default its block type declares,
	 *   the whole attribute and never a key inside one, since the editor drops a default
	 *   and a hand-written file may spell it;
	 * - the mark of the pattern a block was inlined from, with the title, description and
	 *   categories WordPress copies onto it from that pattern;
	 * - a template part's `theme` when it is the active theme, which the editor adds;
	 * - a paragraph's `align`, which WordPress 7.2 moves to `style.typography.textAlign`;
	 * - a Query Loop's `queryId`, a counter the editor numbers queries with;
	 * - a Query Loop's `perPage` when it takes the request's own query, a Spacer's size in
	 *   a row or stack, and the name of a block bound to a source, each said where it is done;
	 * - a Navigation block's `ref`, which is gone or written out before anything is compared.
	 *
	 * @param array  $block  A parsed block.
	 * @param string $assume A pattern to read the block as marked with, when it is not.
	 * @return array
	 */
	private static function canonical_attributes( $block, $assume = '' ) {
		$name  = (string) $block['blockName'];
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$type  = WP_Block_Type_Registry::get_instance()->get_registered( $name );

		if ( 'core/paragraph' === $name && isset( $attrs['align'] ) && ! isset( $attrs['style']['typography']['textAlign'] ) ) {
			$attrs['style']['typography']['textAlign'] = $attrs['align'];
			unset( $attrs['align'] );
		}
		if ( 'core/query' === $name ) {
			unset( $attrs['queryId'] );
			// A query that takes the request's own shows as many posts as the site's
			// setting says, and the editor writes that number over the block's.
			if ( ! empty( $attrs['query']['inherit'] ) ) {
				unset( $attrs['query']['perPage'] );
			}
		}
		if ( 'core/spacer' === $name ) {
			$attrs = self::canonical_spacer( $attrs, $type && isset( $type->attributes['height']['default'] ) ? $type->attributes['height']['default'] : null );
		}
		if ( 'core/navigation' === $name ) {
			unset( $attrs['ref'] );
		}
		if ( 'core/template-part' === $name && isset( $attrs['theme'] ) && get_stylesheet() === $attrs['theme'] ) {
			unset( $attrs['theme'] );
		}

		if ( isset( $attrs['metadata'] ) && is_array( $attrs['metadata'] ) ) {
			$metadata = $attrs['metadata'];
			$pattern  = isset( $metadata['patternName'] ) && is_string( $metadata['patternName'] ) ? $metadata['patternName'] : $assume;
			unset( $metadata['patternName'] );
			$attrs['metadata'] = self::without_copied_metadata( $metadata, $pattern, true );

			// The editor names a block bound to a source after the source, unasked.
			if ( isset( $attrs['metadata']['name'], $attrs['metadata']['bindings'] ) && is_array( $attrs['metadata']['bindings'] ) ) {
				foreach ( $attrs['metadata']['bindings'] as $binding ) {
					$source = is_array( $binding ) && isset( $binding['source'] ) && is_string( $binding['source'] ) ? get_block_bindings_source( $binding['source'] ) : null;
					if ( $source && $source->label === $attrs['metadata']['name'] ) {
						unset( $attrs['metadata']['name'] );
						break;
					}
				}
			}
			if ( ! $attrs['metadata'] ) {
				unset( $attrs['metadata'] );
			}
		}

		if ( $type && is_array( $type->attributes ) ) {
			foreach ( $type->attributes as $attribute => $schema ) {
				if ( is_array( $schema ) && array_key_exists( 'default', $schema ) ) {
					// The whole attribute or nothing: a key left out of an object is read by each
					// block in its own way, and no rule here can know which.
					if ( ! array_key_exists( $attribute, $attrs ) ) {
						$attrs[ $attribute ] = $schema['default'];
					}
				}
			}
		}

		return self::ordered( $attrs );
	}

	/**
	 * A Spacer's attributes with its size said one way.
	 *
	 * Inside a row or a stack the editor rewrites a Spacer as soon as it shows it: the
	 * height or width becomes `0px` and the size moves to `style.layout.flexSize`, a preset
	 * resolved to its value on the way. Neither writing can be told from the other once that
	 * has happened, so both are read as the size they come to.
	 *
	 * @param array       $attrs   The block's attributes.
	 * @param string|null $unsaid  The height its block type declares for a Spacer that says none.
	 * @return array
	 */
	private static function canonical_spacer( $attrs, $unsaid = null ) {
		$layout = isset( $attrs['style']['layout'] ) && is_array( $attrs['style']['layout'] ) ? $attrs['style']['layout'] : array();
		$size   = null;

		if ( isset( $layout['flexSize'], $layout['selfStretch'] ) && 'fixed' === $layout['selfStretch'] ) {
			$size = $layout['flexSize'];
			unset( $attrs['style']['layout']['flexSize'], $attrs['style']['layout']['selfStretch'] );
			foreach ( array( 'height', 'width' ) as $side ) {
				if ( isset( $attrs[ $side ] ) && '0px' === $attrs[ $side ] ) {
					unset( $attrs[ $side ] );
				}
			}
		} elseif ( ! isset( $layout['selfStretch'] ) ) {
			foreach ( array( 'height', 'width' ) as $side ) {
				if ( isset( $attrs[ $side ] ) && null === $size ) {
					$size = $attrs[ $side ];
					unset( $attrs[ $side ] );
				}
			}
			// With no size said, a Spacer is as tall as its block type says.
			if ( null === $size ) {
				$size = $unsaid;
			}
		}

		if ( null === $size ) {
			return $attrs;
		}

		if ( is_string( $size ) && preg_match( '/^var:preset\|spacing\|(.+)$/', $size, $preset ) ) {
			foreach ( (array) wp_get_global_settings( array( 'spacing', 'spacingSizes' ) ) as $sizes ) {
				foreach ( (array) $sizes as $spacing ) {
					if ( is_array( $spacing ) && isset( $spacing['slug'], $spacing['size'] ) && (string) $spacing['slug'] === $preset[1] ) {
						$size = $spacing['size'];
					}
				}
			}
		}

		foreach ( array( 'layout', 'style' ) as $emptied ) {
			if ( 'layout' === $emptied && isset( $attrs['style']['layout'] ) && array() === $attrs['style']['layout'] ) {
				unset( $attrs['style']['layout'] );
			}
			if ( 'style' === $emptied && isset( $attrs['style'] ) && array() === $attrs['style'] ) {
				unset( $attrs['style'] );
			}
		}
		$attrs['size'] = $size;

		return $attrs;
	}

	/**
	 * A block's `metadata` without what WordPress copied onto it from the pattern it was
	 * inlined from: the description and the categories when they are that pattern's, and
	 * the name when it is the pattern's title.
	 *
	 * @param array  $metadata  The block's metadata, without the mark itself.
	 * @param string $slug      The pattern the block is marked with, or ''.
	 * @param bool   $root_name Whether the name the pattern's own block carries counts as
	 *                          copied too: WordPress 7.2 writes the title over it, so the
	 *                          two cannot be told apart when blocks are compared.
	 * @return array
	 */
	private static function without_copied_metadata( $metadata, $slug, $root_name = false ) {
		$registry = WP_Block_Patterns_Registry::get_instance();
		if ( '' === (string) $slug || ! $registry->is_registered( $slug ) ) {
			return $metadata;
		}

		$pattern = $registry->get_registered( $slug );
		$clean   = static function ( $value ) {
			return is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : sanitize_text_field( (string) $value );
		};

		$names    = array();
		$own_name = null;
		if ( ! empty( $pattern['title'] ) ) {
			$names[] = $clean( $pattern['title'] );
		}
		if ( $root_name ) {
			$own = parse_blocks( trim( (string) $pattern['content'] ) );
			$own = array_values(
				array_filter(
					$own,
					static function ( $block ) {
						return ! empty( $block['blockName'] );
					}
				)
			);
			if ( 1 === count( $own ) && isset( $own[0]['attrs']['metadata']['name'] ) && is_string( $own[0]['attrs']['metadata']['name'] ) ) {
				$own_name = $own[0]['attrs']['metadata']['name'];
				$names[]  = $own_name;
			}
		}

		// A slot's name is what its content is filed under, and is never a copy. A block
		// bound to any other source is named like any block.
		$is_slot = false;
		foreach ( isset( $metadata['bindings'] ) && is_array( $metadata['bindings'] ) ? $metadata['bindings'] : array() as $binding ) {
			$is_slot = $is_slot || ( is_array( $binding ) && isset( $binding['source'] ) && 'core/pattern-overrides' === $binding['source'] );
		}

		if ( isset( $metadata['name'] ) && ! $is_slot && in_array( $metadata['name'], $names, true ) ) {
			if ( null === $own_name ) {
				unset( $metadata['name'] );
			} else {
				// The pattern's own block has a name, which one WordPress keeps and another
				// writes the title over. Either is that name; no name at all is someone
				// having cleared it.
				$metadata['name'] = array( 'the pattern’s own' );
			}
		}
		foreach ( array( 'description', 'categories' ) as $key ) {
			if ( isset( $metadata[ $key ], $pattern[ $key ] ) && $pattern[ $key ] && $clean( $pattern[ $key ] ) === $metadata[ $key ] ) {
				unset( $metadata[ $key ] );
			}
		}

		return $metadata;
	}

	/**
	 * A value with its keys in order at every depth, lists left in theirs. Nothing is left
	 * out: an empty object is not the same as no object to the block that reads it.
	 *
	 * @param mixed $value A value.
	 * @return mixed
	 */
	private static function ordered( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$result = array_map( array( __CLASS__, 'ordered' ), $value );
		if ( ! $value || ! wp_is_numeric_array( $value ) ) {
			ksort( $result );
		}

		return $result;
	}

	/**
	 * A piece of a block's HTML as its tags, text and comments.
	 *
	 * Evened out, and nothing else: whitespace with no words in it beside the tag of a
	 * block-level element or the edge of the piece, which is the indentation of a file
	 * written by hand; the order of a tag's attributes, of its classes, and of its styles
	 * where they set different properties; an attribute with no value and the same one
	 * empty; how a character is written (`&amp;` and `&`); and the `wp-block-heading` class
	 * WordPress adds to a heading written before it had one. Inside `pre` and `code`
	 * whitespace is kept as it is.
	 *
	 * @param string $html  HTML.
	 * @param string $block The name of the block the HTML is of.
	 * @return array
	 */
	private static function html_tokens( $html, $block = '' ) {
		if ( '' === trim( $html ) ) {
			return array();
		}

		$raw       = array();
		$verbatim  = 0;
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();

			if ( '#text' === $type ) {
				$raw[] = array( 'text', $processor->get_modifiable_text(), $verbatim > 0 );
				continue;
			}
			if ( '#tag' !== $type ) {
				$raw[] = array( 'other', $type, (string) $processor->get_modifiable_text() );
				continue;
			}

			$tag = (string) $processor->get_tag();
			if ( in_array( $tag, array( 'PRE', 'CODE' ), true ) ) {
				$verbatim = max( 0, $verbatim + ( $processor->is_tag_closer() ? -1 : 1 ) );
			}
			if ( $processor->is_tag_closer() ) {
				$raw[] = array( 'tag', '/' . $tag );
				continue;
			}

			$attributes = array();
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
				$value = $processor->get_attribute( $name );
				if ( is_string( $value ) && 'class' === $name ) {
					$classes = preg_split( '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY );
					if ( 'core/heading' === $block && preg_match( '/^H[1-6]$/', $tag ) ) {
						$classes = array_values( array_diff( $classes, array( 'wp-block-heading' ) ) );
					}
					sort( $classes );
					if ( ! $classes ) {
						continue;
					}
					$value = implode( ' ', $classes );
				} elseif ( is_string( $value ) && 'style' === $name ) {
					$rules = array();
					foreach ( explode( ';', $value ) as $rule ) {
						$rule = trim( $rule );
						if ( '' !== $rule ) {
							$rules[] = (string) preg_replace( '/^([^:\s]+)\s*:\s*/', '$1:', $rule );
						}
					}
					// By property, each property's declarations in the order written: the
					// last of two for one property is the one that counts.
					$sorted = array();
					foreach ( $rules as $rule ) {
						$sorted[ strtolower( (string) strtok( $rule, ':' ) ) ][] = $rule;
					}
					// A Spacer's size is in its attributes, where it is read however the editor
					// wrote it; the rest of its HTML is compared like any block's.
					if ( 'core/spacer' === $block ) {
						unset( $sorted['height'], $sorted['width'] );
					}
					ksort( $sorted );
					$value = implode( ';', $sorted ? array_merge( ...array_values( $sorted ) ) : array() );
					if ( '' === $value ) {
						continue;
					}
				} elseif ( true === $value ) {
					// An attribute with no value and the same attribute empty are one thing.
					$value = '';
				}
				$attributes[ $name ] = $value;
			}
			ksort( $attributes );

			// The text of a script, a style, a textarea or a title is the tag's own.
			$raw[] = array( 'tag', $tag, $attributes, (string) $processor->get_modifiable_text() );
		}

		$tokens = array();
		$count  = count( $raw );
		foreach ( $raw as $position => $token ) {
			if ( 'text' !== $token[0] || $token[2] ) {
				$tokens[] = $token;
				continue;
			}

			// Whitespace with nothing else in it, beside a block-level tag or the edge. A space
			// at the start or end of words someone wrote is theirs.
			$beside = 0 === $position || $count - 1 === $position || self::is_block_tag( $raw[ $position - 1 ] ) || self::is_block_tag( $raw[ $position + 1 ] );
			if ( ! $beside || '' !== trim( $token[1], " \t\n\r\f" ) ) {
				$tokens[] = array( 'text', $token[1] );
			}
		}

		return $tokens;
	}

	/**
	 * Whether a token is the tag of a block-level element, opening or closing.
	 *
	 * @param array $token A token of `html_tokens()`.
	 * @return bool
	 */
	private static function is_block_tag( $token ) {
		return 'tag' === $token[0] && in_array( ltrim( $token[1], '/' ), self::BLOCK_ELEMENTS, true );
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
		foreach ( $blocks as $index => $block ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::without_pattern_marks( $block['innerBlocks'], $changed );
				$blocks[ $index ]     = $block;
			}

			$metadata = isset( $block['attrs']['metadata'] ) && is_array( $block['attrs']['metadata'] ) ? $block['attrs']['metadata'] : null;
			if ( null === $metadata || ! isset( $metadata['patternName'] ) || 'core/pattern' === $block['blockName'] ) {
				continue;
			}

			$slug = is_string( $metadata['patternName'] ) ? $metadata['patternName'] : '';
			unset( $metadata['patternName'] );
			$metadata = self::without_copied_metadata( $metadata, $slug );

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
	 * Markup with nothing in it that belongs to this site, or the refusal that names what
	 * could not be taken out.
	 *
	 * What names a row of the database is `Pattern_Builder_Site_Data`'s to remove, as it is
	 * for every theme pattern write. What is a template's own is here, because a template
	 * file is plain HTML with no PHP to reach the site or the theme's folder: a menu named
	 * by its ID is written into its Navigation block, a link to this site becomes a path,
	 * and a synced pattern stored on the site, or a file on this site, is refused.
	 *
	 * A save through the route does one thing more, which needs the template it is saving:
	 * a block that holds a file of the media library or the theme becomes a theme pattern.
	 *
	 * @param string $content  Block markup.
	 * @param string $baseline The file as it was, which says for each Navigation block
	 *                         whether the one in its place named a menu.
	 * @return array|WP_Error { content, notes }, or `pattern_builder_site_data`.
	 */
	public static function without_site_data( $content, $baseline = '' ) {
		$prepared = self::prepared( (string) $content, (string) $baseline );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$problems = array();
		$changed  = false;
		$notes    = $prepared['notes'];
		$blocks   = self::without_site_addresses( $prepared['blocks'], $problems, $changed, false, $notes );
		if ( $problems ) {
			return self::site_data_refusal( $problems );
		}

		return array(
			'content' => $changed ? serialize_blocks( $blocks ) : $prepared['content'],
			'notes'   => array_merge( $notes, self::block_notes( $blocks ) ),
		);
	}

	/**
	 * Markup without the rows of this site's database it named: the ones the shared class
	 * removes, and the menu of each Navigation block, written into the block.
	 *
	 * @param string $content  Block markup.
	 * @param string $baseline The file as it was.
	 * @return array|WP_Error { content, blocks, notes }.
	 */
	private static function prepared( $content, $baseline ) {
		$problems = array();
		foreach ( Pattern_Builder_Site_Data::site_pattern_references( $content ) as $id ) {
			$post       = get_post( $id );
			$problems[] = sprintf(
				/* translators: %s: the synced pattern's title, in quotes. */
				__( 'It places the synced pattern %s, which is stored on this site. Move that pattern to the theme in Pattern Builder first, and the template will reference it by name.', 'pattern-builder' ),
				'“' . ( $post && '' !== $post->post_title ? $post->post_title : '#' . $id ) . '”'
			);
		}
		if ( $problems ) {
			return self::site_data_refusal( $problems );
		}

		$said = array();
		if ( false !== strpos( $content, 'wp:navigation' ) ) {
			// Each Navigation block against the one in its place in the file, every
			// reference followed; when the two do not line up, against none.
			$blocks = parse_blocks( $content );
			$before = self::navigation_blocks( self::expanded( parse_blocks( $baseline ) ) );
			$before = count( $before ) === count( self::navigation_blocks( self::expanded( $blocks ) ) ) ? $before : array();

			$changed  = false;
			$position = 0;
			$blocks   = self::with_menus_written( $blocks, $before, $position, $changed );
			$content  = $changed ? serialize_blocks( $blocks ) : $content;
			foreach ( self::navigation_blocks( $blocks ) as $block ) {
				$said[] = isset( $block['pbNotes'] ) ? $block['pbNotes'] : array();
			}
		}

		$stripped = Pattern_Builder_Site_Data::strip( $content );
		if ( is_wp_error( $stripped ) ) {
			return $stripped;
		}

		$position = 0;

		return array(
			'content' => $stripped['content'],
			'blocks'  => array_filter( $said ) ? self::with_block_notes( parse_blocks( $stripped['content'] ), $said, $position ) : parse_blocks( $stripped['content'] ),
			'notes'   => Pattern_Builder_Site_Data::messages( $stripped['removed'] ),
		);
	}

	/**
	 * The Navigation blocks among some blocks, in the order the document has them. A
	 * reference is not followed.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[]
	 */
	private static function navigation_blocks( $blocks ) {
		return array_values(
			array_filter(
				self::every_block( $blocks ),
				static function ( $block ) {
					return 'core/navigation' === $block['blockName'];
				}
			)
		);
	}

	/**
	 * Blocks whose Navigation blocks each carry what is to be said of them, as `pbNotes`,
	 * so that it is said only of a block that is still there when the file is written.
	 *
	 * @param array[] $blocks   Parsed blocks.
	 * @param array[] $said     The notes of each Navigation block, in document order.
	 * @param int     $position How many Navigation blocks have been passed.
	 * @return array[]
	 */
	private static function with_block_notes( $blocks, $said, &$position ) {
		foreach ( $blocks as $index => $block ) {
			if ( 'core/navigation' === $block['blockName'] ) {
				if ( ! empty( $said[ $position ] ) ) {
					$blocks[ $index ]['pbNotes'] = $said[ $position ];
				}
				++$position;
			} elseif ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::with_block_notes( $block['innerBlocks'], $said, $position );
			}
		}

		return $blocks;
	}

	/**
	 * What the blocks still here carry to be said.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return string[]
	 */
	private static function block_notes( $blocks ) {
		$notes = array();
		foreach ( self::every_block( $blocks ) as $block ) {
			if ( ! empty( $block['pbNotes'] ) ) {
				$notes = array_merge( $notes, $block['pbNotes'] );
			}
		}

		return array_values( array_unique( $notes ) );
	}

	/**
	 * The refusal for markup that cannot be written without this site.
	 *
	 * @param string[] $problems What it holds, each a sentence.
	 * @return WP_Error
	 */
	private static function site_data_refusal( $problems ) {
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

	/**
	 * Blocks in which no Navigation block names a menu by its ID.
	 *
	 * A theme carries a menu as the blocks inside its Navigation block, so that is how one
	 * is written: the links of the menu the block named, and no ID. One case is left bare:
	 * the block that, in its own place in the file, named no menu and held no links, and
	 * was only shown the site's menu by the editor, which nobody has changed since the
	 * editor read the template. Each block is decided by itself, against the block in its
	 * place in the file; a block whose menu someone built or changed carries that menu.
	 *
	 * @param array[] $blocks   Parsed blocks.
	 * @param array[] $before   The file's Navigation blocks, in order; none when the file's
	 *                          and these do not line up.
	 * @param int     $position How many Navigation blocks have been passed.
	 * @param bool    $changed  Set true when a block was changed.
	 * @return array[] The blocks, each changed Navigation block with what to say as `pbNotes`.
	 */
	private static function with_menus_written( $blocks, $before, &$position, &$changed ) {
		foreach ( $blocks as $index => $block ) {
			if ( self::is_plain_reference( $block ) ) {
				$position += count( self::navigation_blocks( self::expanded( array( $block ) ) ) );
				continue;
			}

			if ( 'core/navigation' !== $block['blockName'] ) {
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $index ]['innerBlocks'] = self::with_menus_written( $block['innerBlocks'], $before, $position, $changed );
				}
				continue;
			}

			$was = isset( $before[ $position ] ) ? $before[ $position ] : null;
			++$position;
			if ( empty( $block['attrs']['ref'] ) ) {
				continue;
			}

			$ref = (int) $block['attrs']['ref'];
			unset( $block['attrs']['ref'] );
			$changed          = true;
			$blocks[ $index ] = $block;
			if ( ! empty( $block['innerBlocks'] ) ) {
				continue;
			}

			$post = get_post( $ref );
			$name = '“' . ( $post && '' !== (string) $post->post_title ? $post->post_title : '#' . $ref ) . '”';
			$bare = null !== $was && empty( $was['innerBlocks'] )
				&& ( empty( $was['attrs']['ref'] ) ? self::default_navigation() : (int) $was['attrs']['ref'] ) === $ref
				&& self::menu_is_untouched( $ref );

			if ( $bare ) {
				$block['pbNotes'] = array(
					sprintf(
						/* translators: %s: a menu's title, in quotes. */
						__( 'A Navigation block names no menu in the theme and was left that way. It shows %s on this site, and on another site that site’s own menu.', 'pattern-builder' ),
						$name
					),
				);
				$blocks[ $index ] = $block;
				continue;
			}

			$notes = array();
			$menu  = self::menu_blocks( $ref, $notes );
			if ( null === $menu ) {
				$notes = array_merge(
					$notes,
					Pattern_Builder_Site_Data::messages(
						array(
							array(
								'block'          => 'core/navigation',
								'attribute'      => 'ref',
								'changesDisplay' => true,
							),
						)
					)
				);
			} else {
				array_unshift(
					$notes,
					sprintf(
						/* translators: %s: a menu's title, in quotes. */
						__( 'The menu %s was written into its Navigation block, so the theme carries its links.', 'pattern-builder' ),
						$name
					)
				);
				$block['innerBlocks']  = $menu;
				$block['innerContent'] = array( "\n" );
				foreach ( array_keys( $menu ) as $at ) {
					$block['innerContent'][] = null;
					$block['innerContent'][] = count( $menu ) - 1 === $at ? "\n" : "\n\n";
				}
				$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
			}

			$block['pbNotes'] = $notes;
			$blocks[ $index ] = $block;
		}

		return $blocks;
	}

	/**
	 * Whether a menu is as it was when the editor read the template: nobody built it or
	 * changed it in the session that is saving. The menu WordPress makes for a site that
	 * has none, a list of its pages, is nobody's work whenever it was made.
	 *
	 * A menu the editor says it saved in this session was changed, whatever the times say,
	 * and the menu it says WordPress handed it for blocks that name none is not, whenever
	 * WordPress made it.
	 * When the editor did not say when it read the template, nothing is known, and the
	 * answer is no.
	 *
	 * @param int $id A `wp_navigation` post's ID.
	 * @return bool
	 */
	private static function menu_is_untouched( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || 'wp_navigation' !== $post->post_type ) {
			return false;
		}
		if ( preg_match( '#^\s*<!--\s+wp:page-list\s+/-->\s*$#', (string) $post->post_content ) ) {
			return true;
		}

		$modified = strtotime( $post->post_modified_gmt . ' UTC' );

		// Times are whole seconds, and nobody changes a menu in the second the editor
		// read the template in; a menu made just before it opened is in that second.
		if ( self::$read_at <= 0 || in_array( (int) $id, self::$changed_menus, true ) ) {
			return false;
		}

		// The menu WordPress made for the editor, of a classic menu or of the site's pages,
		// is made after the template was read and is still nobody's work.
		return in_array( (int) $id, self::$fallback_menus, true ) || ( false !== $modified && $modified <= self::$read_at );
	}

	/**
	 * A menu as the blocks a theme file can hold: without the rows its links named, with
	 * its links to this site as paths, and without the links that lead to a file of this
	 * site, which no theme file can reach.
	 *
	 * @param int      $id    A `wp_navigation` post's ID.
	 * @param string[] $notes Collects what a person should know.
	 * @return array[]|null The blocks, or null for a menu that is not there or is empty.
	 */
	private static function menu_blocks( $id, &$notes = array() ) {
		$id   = (int) $id;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post || 'wp_navigation' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'draft' ), true ) ) {
			return null;
		}

		// Whoever saved the menu, it is this person who is writing it into a theme file.
		$content = (string) $post->post_content;
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$content = wp_unslash( wp_filter_post_kses( wp_slash( $content ) ) );
		}

		$stripped = Pattern_Builder_Site_Data::strip( $content );
		if ( is_wp_error( $stripped ) ) {
			return null;
		}

		$blocks = array_values(
			array_filter(
				parse_blocks( $stripped['content'] ),
				static function ( $block ) {
					return ! empty( $block['blockName'] );
				}
			)
		);

		$title  = '“' . ( '' !== (string) $post->post_title ? $post->post_title : '#' . $id ) . '”';
		$blocks = self::menu_without_files( $blocks, $title, $notes );

		return $blocks ? $blocks : null;
	}

	/**
	 * A menu's blocks with each link to this site as a path, and without each block that
	 * names a file of this site. The rest of the menu stays.
	 *
	 * @param array[]  $blocks Parsed blocks.
	 * @param string   $title  The menu's title, in quotes.
	 * @param string[] $notes  Collects what a person should know.
	 * @param int[]    $left   Set to the positions of the blocks left out.
	 * @return array[]
	 */
	private static function menu_without_files( $blocks, $title, &$notes, &$left = array() ) {
		$kept = array();
		$left = array();

		foreach ( $blocks as $index => $block ) {
			if ( empty( $block['blockName'] ) ) {
				$kept[] = $block;
				continue;
			}

			$found     = self::nothing_found();
			$rewritten = self::block_as_paths( $block, $found );
			$files     = array_merge( array_values( $found['media'] ), $found['file'] );
			if ( $files ) {
				$left[]  = $index;
				$notes[] = sprintf(
					/* translators: 1: a link's label, in quotes, 2: a menu's title, in quotes, 3: a URL on this site. */
					__( 'The link %1$s of the menu %2$s leads to a file of this site, %3$s, which a theme file cannot reach. It was left out of the menu written into the theme, and the rest of the menu is there; to keep it, put the file in the theme’s own folder and link to it there.', 'pattern-builder' ),
					'“' . ( isset( $block['attrs']['label'] ) && is_string( $block['attrs']['label'] ) && '' !== $block['attrs']['label'] ? wp_strip_all_tags( $block['attrs']['label'] ) : $block['blockName'] ) . '”',
					$title,
					$files[0]
				);
				continue;
			}

			$notes = array_merge( $notes, $found['notes'] );
			if ( ! empty( $rewritten['innerBlocks'] ) ) {
				$gone                     = array();
				$rewritten['innerBlocks'] = self::menu_without_files( $rewritten['innerBlocks'], $title, $notes, $gone );
				if ( $gone ) {
					// Each inner block has a place in the HTML around it; a block left out
					// gives up its place and the whitespace that followed it.
					$content = array();
					$at      = 0;
					$skip    = false;
					foreach ( $rewritten['innerContent'] as $chunk ) {
						if ( null === $chunk ) {
							$skip = in_array( $at, $gone, true );
							++$at;
							if ( $skip ) {
								continue;
							}
						} elseif ( $skip && '' === trim( (string) $chunk ) ) {
							$skip = false;
							continue;
						}
						$skip      = false;
						$content[] = $chunk;
					}
					$rewritten['innerContent'] = $content;
					$rewritten['innerHTML']    = implode( '', array_filter( $content, 'is_string' ) );
				}
			}
			$kept[] = $rewritten;
		}

		return $kept;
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
	 * One list of blocks, and every list below it, with each link to this site made a path.
	 *
	 * Only an address that is an address is touched: the whole of a block attribute that
	 * holds one, or an HTML attribute that does. Words someone wrote are theirs, whatever
	 * they spell. A block that holds a file of the media library or the theme's folder is
	 * either marked `pbMedia`, for the caller to make a pattern of, or reported; a file
	 * anywhere else on the site is reported.
	 *
	 * @param array[]  $blocks   Parsed blocks.
	 * @param string[] $problems Collects what cannot be written.
	 * @param bool     $changed  Set true when anything was rewritten.
	 * @param bool     $mark     Whether a block holding media is marked rather than reported.
	 * @param string[] $notes    Collects what a person should know.
	 * @param string   $pattern  The pattern these blocks were inlined from, when a block
	 *                           above them is marked with one.
	 * @return array[] The blocks.
	 */
	private static function without_site_addresses( $blocks, &$problems, &$changed, $mark, &$notes, $pattern = '' ) {
		foreach ( $blocks as $index => $block ) {
			if ( 'core/pattern' === $block['blockName'] ) {
				continue;
			}

			$name      = empty( $block['blockName'] ) ? 'core/freeform' : (string) $block['blockName'];
			$from      = isset( $block['attrs']['metadata']['patternName'] ) && is_string( $block['attrs']['metadata']['patternName'] ) ? $block['attrs']['metadata']['patternName'] : $pattern;
			$found     = self::nothing_found();
			$rewritten = self::block_as_paths( $block, $found );

			foreach ( $found['file'] as $url ) {
				$problems[] = self::file_problem( $name, $url );
			}

			if ( $found['media'] ) {
				if ( $mark ) {
					// The pattern write moves a file it is given whole, with this site's
					// own scheme and host, so that is how every file in the block is put.
					$media            = array();
					$block            = self::with_media_absolute( $block, $media, $problems );
					$block['pbMedia'] = $media;
					$blocks[ $index ] = $block;
					continue;
				}

				$problems[] = '' === $from
					? sprintf(
						/* translators: 1: block name, 2: a URL on this site. */
						__( 'A %1$s block points at a file on this site, %2$s. A template file is plain HTML and has no way to reach the media library or the theme’s own folder; put it in a pattern, which Pattern Builder saves with its images, and place the pattern here.', 'pattern-builder' ),
						$name,
						reset( $found['media'] )
					)
					: sprintf(
						/* translators: 1: pattern slug, 2: block name, 3: a URL on this site. */
						__( 'The blocks placed from the pattern %1$s no longer match it, so they would be written as a copy, and a %2$s block in the copy points at a file on this site, %3$s, which plain HTML has no way to reach. Undo the change to those blocks, or make it to the pattern itself in Pattern Builder.', 'pattern-builder' ),
						$from,
						$name,
						reset( $found['media'] )
					);
				continue;
			}

			$notes = array_merge( $notes, $found['notes'] );
			if ( $rewritten['attrs'] !== $block['attrs'] || $rewritten['innerContent'] !== $block['innerContent'] ) {
				$block   = $rewritten;
				$changed = true;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::without_site_addresses( $block['innerBlocks'], $problems, $changed, $mark, $notes, $from );
			}

			$blocks[ $index ] = $block;
		}

		return $blocks;
	}

	/**
	 * What `address_as_path()` collects, with nothing in it yet.
	 *
	 * @param bool $absolute Whether files are to be written with this site's scheme and
	 *                       host and nothing else changed.
	 * @return array
	 */
	private static function nothing_found( $absolute = false ) {
		return array(
			'media'    => array(),
			'file'     => array(),
			'notes'    => array(),
			'absolute' => $absolute,
		);
	}

	/**
	 * What is said of a file that is neither media nor the theme's.
	 *
	 * @param string $name A block's name.
	 * @param string $url  The address.
	 * @return string
	 */
	private static function file_problem( $name, $url ) {
		return sprintf(
			/* translators: 1: block name, 2: a URL on this site. */
			__( 'A %1$s block points at a file on this site, %2$s, which is in neither the media library nor the theme, so it cannot be moved into the theme.', 'pattern-builder' ),
			$name,
			$url
		);
	}

	/**
	 * A block and everything inside it with each file of the media library or the theme
	 * addressed in full, however it was written: without a scheme, from the root, or under
	 * the other of http and https.
	 *
	 * @param array    $block    A parsed block.
	 * @param array    $media    Collects the files: path from the host's root => as written.
	 * @param string[] $problems Collects the files that are neither.
	 * @return array The block.
	 */
	private static function with_media_absolute( $block, &$media, &$problems ) {
		if ( empty( $block['blockName'] ) || 'core/pattern' === $block['blockName'] ) {
			return $block;
		}

		$found = self::nothing_found( true );
		$block = self::block_as_paths( $block, $found );
		$media = array_merge( $media, $found['media'] );
		foreach ( $found['file'] as $url ) {
			$problems[] = self::file_problem( (string) $block['blockName'], $url );
		}

		foreach ( (array) $block['innerBlocks'] as $index => $inner ) {
			$block['innerBlocks'][ $index ] = self::with_media_absolute( $inner, $media, $problems );
		}

		return $block;
	}

	/**
	 * One block, not the blocks inside it, with each link to this site made a path.
	 *
	 * @param array $block A parsed block.
	 * @param array $found Collects, as `address_as_path()` describes.
	 * @return array The block.
	 */
	private static function block_as_paths( $block, &$found ) {
		$block['attrs'] = self::attributes_as_paths( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array(), $found );

		foreach ( $block['innerContent'] as $position => $chunk ) {
			if ( is_string( $chunk ) ) {
				$block['innerContent'][ $position ] = self::html_as_paths( $chunk, $found );
			}
		}
		$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );

		return $block;
	}

	/**
	 * A block's attributes with each one that is a link to this site made a path. An
	 * attribute that holds words is not read.
	 *
	 * @param mixed  $value An attribute value.
	 * @param array  $found Collects, as `address_as_path()` describes.
	 * @param string $key   The attribute the value is, or is a part of a list in.
	 * @return mixed
	 */
	private static function attributes_as_paths( $value, &$found, $key = '' ) {
		if ( in_array( $key, self::TEXT_ATTRIBUTES, true ) ) {
			return $value;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $inner => $item ) {
				$value[ $inner ] = self::attributes_as_paths( $item, $found, is_string( $inner ) ? $inner : $key );
			}

			return $value;
		}

		return is_string( $value ) ? self::address_as_path( $value, $found ) : $value;
	}

	/**
	 * A piece of a block's HTML with each attribute that is a link to this site made a path.
	 * Text is never read: only the attributes that hold an address are.
	 *
	 * @param string $html  HTML.
	 * @param array  $found Collects, as `address_as_path()` describes.
	 * @return string
	 */
	private static function html_as_paths( $html, &$found ) {
		if ( false === strpos( $html, '<' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		$changed   = false;

		while ( $processor->next_tag() ) {
			foreach ( self::URL_ATTRIBUTES as $name ) {
				$value = $processor->get_attribute( $name );
				if ( ! is_string( $value ) ) {
					continue;
				}

				$path = self::address_as_path( $value, $found );
				if ( $path !== $value ) {
					$processor->set_attribute( $name, $path );
					$changed = true;
				}
			}

			// The other sizes of a picture, listed from this site, are left out: a theme
			// carries the one file its block shows, and has no sizes to list.
			$sizes = $processor->get_attribute( 'srcset' );
			if ( is_string( $sizes ) ) {
				$kept = array();
				foreach ( preg_split( '/,(?=\s)|,$/', $sizes ) as $candidate ) {
					$candidate = trim( $candidate );
					$address   = (string) strtok( $candidate, " \t\n\r" );
					if ( '' !== $candidate && null === self::located( $address ) ) {
						$kept[] = $candidate;
					}
				}
				if ( implode( ', ', $kept ) !== trim( $sizes ) ) {
					if ( $kept ) {
						$processor->set_attribute( 'srcset', implode( ', ', $kept ) );
					} else {
						$processor->remove_attribute( 'srcset' );
						$processor->remove_attribute( 'sizes' );
					}
					$changed          = true;
					$found['notes'][] = __( 'The other sizes of a picture that were listed from this site (its srcset) were left out: the theme has the one file the block shows.', 'pattern-builder' );
				}
			}

			// A style that names a file is read for it, and written in full when asked.
			$style = $processor->get_attribute( 'style' );
			if ( is_string( $style ) && preg_match_all( '#(?:https?:)?//[^\s,"\')]+|(?<![\w.:/-])/[^\s,"\')]+#', $style, $addresses ) ) {
				$full = $style;
				foreach ( $addresses[0] as $address ) {
					$as = self::address_as_path( $address, $found );
					if ( $found['absolute'] && $as !== $address ) {
						$full = str_replace( $address, $as, $full );
					}
				}
				if ( $full !== $style ) {
					$processor->set_attribute( 'style', $full );
					$changed = true;
				}
			}
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * Where on this site an address leads, if it is an address on this site at all.
	 *
	 * The site is its host, under either of http and https: a link written under the other
	 * one still leads here.
	 *
	 * @param string $address A string that may be an address.
	 * @return array|null `kind`: "media" for a file of the media library or a theme's
	 *                    folder, "file" for any other file of the site, "link" for the
	 *                    rest. `path`, from the host's root. `full`, whether it named the
	 *                    host. For media, `address`: the file under the scheme and host
	 *                    WordPress serves it from.
	 */
	private static function located( $address ) {
		$trimmed = trim( $address );
		if ( '' === $trimmed || preg_match( '/\s/', $trimmed ) ) {
			return null;
		}

		if ( preg_match( '#^(?:https?:)?//([^/?\#]+)(.*)$#i', $trimmed, $parts ) ) {
			$hosts = array();
			foreach ( array( home_url(), site_url(), content_url(), wp_get_upload_dir()['baseurl'] ) as $base ) {
				$host = wp_parse_url( $base, PHP_URL_HOST );
				$port = wp_parse_url( $base, PHP_URL_PORT );
				if ( $host ) {
					$hosts[] = strtolower( $host . ( $port ? ':' . $port : '' ) );
				}
			}
			if ( ! in_array( strtolower( $parts[1] ), $hosts, true ) ) {
				return null;
			}
			$path = '' === $parts[2] ? '/' : $parts[2];
			$full = true;
		} elseif ( '/' === $trimmed[0] && ( ! isset( $trimmed[1] ) || '/' !== $trimmed[1] ) ) {
			$path = $trimmed;
			$full = false;
		} else {
			return null;
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		$under = static function ( $base ) use ( $path ) {
			$prefix = trailingslashit( (string) wp_parse_url( $base, PHP_URL_PATH ) );

			return '/' !== $prefix && 0 === strpos( $path, $prefix );
		};

		foreach ( array( wp_get_upload_dir()['baseurl'], get_stylesheet_directory_uri(), get_template_directory_uri(), get_theme_root_uri() ) as $base ) {
			if ( $under( $base ) ) {
				$port = wp_parse_url( $base, PHP_URL_PORT );

				// A file is the same file whatever is asked of it after a question mark.
				$file = (string) preg_replace( '/[?#].*$/', '', $path );

				return array(
					'kind'    => 'media',
					'path'    => $file,
					'full'    => $full,
					'address' => wp_parse_url( $base, PHP_URL_SCHEME ) . '://' . wp_parse_url( $base, PHP_URL_HOST ) . ( $port ? ':' . $port : '' ) . $file,
				);
			}
		}

		return array(
			'kind' => $under( content_url() ) || $under( includes_url() ) || $under( admin_url() ) ? 'file' : 'link',
			'path' => $path,
			'full' => $full,
		);
	}

	/**
	 * What an address on this site is written as: a path from the site's root for a link,
	 * and itself, reported, for a file.
	 *
	 * Only a link under the site's own address is the site's: where WordPress is in a
	 * folder of its host, the rest of the host is somewhere else and is left as written.
	 *
	 * @param string $address A string that may be an address.
	 * @param array  $found   Collects files: `media` for the media library and the themes'
	 *                        folders, path from the host's root => the address as written,
	 *                        and `file` for anything else that is a file here; and `notes`,
	 *                        what a person should know of a link. With `absolute` set, a
	 *                        media file is written in full and nothing else is changed.
	 * @return string
	 */
	private static function address_as_path( $address, &$found ) {
		$at = self::located( $address );
		if ( null === $at ) {
			return $address;
		}

		if ( 'media' === $at['kind'] ) {
			$found['media'][ $at['path'] ] = trim( $address );

			return $found['absolute'] ? $at['address'] : $address;
		}
		if ( 'file' === $at['kind'] ) {
			$found['file'][] = trim( $address );

			return $address;
		}
		if ( $found['absolute'] || ! $at['full'] ) {
			return $address;
		}

		// From the root of the site, wherever on its host the site is installed.
		$path = $at['path'];
		$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $home ) {
			if ( 0 !== strpos( $path, $home ) || ( strlen( $path ) > strlen( $home ) && ! in_array( $path[ strlen( $home ) ], array( '/', '?', '#' ), true ) ) ) {
				return $address;
			}

			$path = substr( $path, strlen( $home ) );
			$path = '' === $path || '/' !== $path[0] ? '/' . $path : $path;

			$found['notes'][] = sprintf(
				/* translators: 1: a URL on this site, 2: a path, 3: the folder the site is in. */
				__( 'The link %1$s was written as %2$s, without the folder this site is in (%3$s), so that it leads to the same page wherever the theme goes.', 'pattern-builder' ),
				trim( $address ),
				$path,
				$home
			);
		}

		if ( preg_match( self::NUMBERED_LINK, $path ) ) {
			$found['notes'][] = sprintf(
				/* translators: 1: a URL on this site, 2: a path. */
				__( 'The link %1$s names a page by its number on this site. It was written as %2$s, and on another site that number is another page, or none: give the site a permalink structure and link to the page’s address.', 'pattern-builder' ),
				trim( $address ),
				$path
			);
		}

		return $path;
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
