<?php
/**
 * The pattern categories a theme declares for itself: the generated file, the one line in
 * functions.php that loads it, and everything that adds a category.
 *
 * @package PatternBuilder
 */

use TwentyBellows\PatternBuilder\Abstract_Pattern;
use TwentyBellows\PatternBuilder\Pattern_Builder_Abilities;
use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud;
use TwentyBellows\PatternBuilder\Pattern_Builder_Cloud_Porter;
use TwentyBellows\PatternBuilder\Pattern_Builder_Functions_File as Functions_File;
use TwentyBellows\PatternBuilder\Pattern_Builder_Migration;
use TwentyBellows\PatternBuilder\Pattern_Builder_Theme_Categories as Categories;
use TwentyBellows\PatternBuilder\Pattern_File_Store;

class Test_Theme_Categories extends Pattern_Test_Case {

	const LINE = "require_once __DIR__ . '/inc/pattern-categories.php';";

	/**
	 * The active theme's directory.
	 *
	 * @var string
	 */
	private $theme = '';

	/**
	 * The category names registered before the test ran.
	 *
	 * @var string[]
	 */
	private $categories_before = array();

	/**
	 * Files outside the theme that the running test made.
	 *
	 * @var string[]
	 */
	private $scratch = array();

	/**
	 * Filters pointing the theme somewhere else, by hook.
	 *
	 * @var callable[]
	 */
	private $pointed = array();

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->categories_before = array_column( WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered(), 'name' );
		$this->theme             = $this->use_a_template_theme();
		$this->text_domain( 'pb-template-test' );
	}

	public function tear_down() {
		remove_all_filters( 'file_mod_allowed' );
		remove_all_filters( 'pre_http_request' );

		$registry = WP_Block_Pattern_Categories_Registry::get_instance();
		foreach ( array_column( $registry->get_all_registered(), 'name' ) as $name ) {
			if ( ! in_array( $name, $this->categories_before, true ) ) {
				$registry->unregister( $name );
			}
		}

		foreach ( $this->scratch as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->scratch = array();

		foreach ( array( array( Pattern_Builder_Cloud::class, 'registered_here' ), array( Categories::class, 'written' ) ) as $static ) {
			$forget = new ReflectionProperty( $static[0], $static[1] );
			$forget->setAccessible( true );
			$forget->setValue( null, array() );
		}

		foreach ( $this->pointed as $hook => $callback ) {
			remove_filter( $hook, $callback );
		}
		$this->pointed = array();
		remove_all_filters( 'wp_doing_ajax' );
		delete_transient( Pattern_Builder_Migration::RETRY_TRANSIENT );

		parent::tear_down();
	}

	/**
	 * Give a theme's style.css a text domain, or none.
	 *
	 * @param string $domain The text domain, or '' for no header.
	 * @param string $theme Theme directory; the active theme's by default.
	 */
	private function text_domain( $domain, $theme = '' ) {
		$theme  = '' === $theme ? $this->theme : $theme;
		$header = preg_replace( '/^Text Domain:.*\n/m', '', file_get_contents( $theme . '/style.css' ) );

		file_put_contents( $theme . '/style.css', str_replace( "*/\n", ( '' === $domain ? '' : "Text Domain: $domain\n" ) . "*/\n", $header ) );
	}

	/**
	 * The active theme's functions.php, or null when it has none.
	 */
	private function functions_php() {
		return file_exists( $this->theme . '/functions.php' ) ? file_get_contents( $this->theme . '/functions.php' ) : null;
	}

	/**
	 * The active theme's generated file, or null.
	 */
	private function generated() {
		return file_exists( Categories::path() ) ? file_get_contents( Categories::path() ) : null;
	}

	/**
	 * Run some PHP source the way a theme's file runs, from a path of its own so nothing in
	 * the theme counts as loaded afterwards, and call what it hooked to init.
	 *
	 * @param string $source PHP source.
	 * @param int    $times How many times to load it.
	 */
	private function run_as_a_theme_would( $source, $times = 1 ) {
		global $wp_filter;

		$file            = sys_get_temp_dir() . '/pb-categories-' . uniqid( '', true ) . '.php';
		$this->scratch[] = $file;
		file_put_contents( $file, $source );

		$before = isset( $wp_filter['init']->callbacks[10] ) ? array_keys( $wp_filter['init']->callbacks[10] ) : array();

		for ( $i = 0; $i < $times; $i++ ) {
			include $file;
		}

		$hooked = array_diff( array_keys( $wp_filter['init']->callbacks[10] ), $before );
		$this->assertCount( $times, $hooked, 'Each load hooks init once.' );

		foreach ( $hooked as $key ) {
			$callback = $wp_filter['init']->callbacks[10][ $key ]['function'];
			remove_action( 'init', $callback );
			$callback();
		}
	}

	/**
	 * The label a category is registered with, or null.
	 */
	private function label_of( $name ) {
		$registered = WP_Block_Pattern_Categories_Registry::get_instance()->get_registered( $name );

		return is_array( $registered ) ? $registered['label'] : null;
	}

	// The generated file.

	public function test_the_file_is_generated_in_one_fixed_shape() {
		$expected = <<<'PHP'
<?php
/**
 * Pattern categories for this theme.
 *
 * Generated by Pattern Builder. Do not edit this file: it is written again
 * whenever a category is added, and a copy that was changed by hand is left
 * alone from then on. To register a category yourself, call
 * register_block_pattern_category() on the init action in functions.php.
 *
 * This file needs WordPress and nothing else. Pattern Builder does not have to
 * be installed for these categories to be registered.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function () {
		$categories = array(
			'pricing' => __( 'Pricing', 'my-theme' ),
			'case-studies' => __( 'Case Studies', 'my-theme' ),
		);

		$registry = WP_Block_Pattern_Categories_Registry::get_instance();

		foreach ( $categories as $name => $label ) {
			if ( ! $registry->is_registered( (string) $name ) ) {
				register_block_pattern_category( (string) $name, array( 'label' => $label ) );
			}
		}
	}
);

PHP;

		$this->assertSame(
			$expected,
			Categories::generate(
				array(
					'pricing'      => 'Pricing',
					'case-studies' => 'Case Studies',
				),
				'my-theme'
			)
		);
	}

	public function test_a_theme_with_no_text_domain_gets_plain_labels() {
		$source = Categories::generate( array( 'pricing' => 'Pricing' ) );

		$this->assertStringContainsString( "\t\t\t'pricing' => 'Pricing',\n", $source );
		$this->assertStringNotContainsString( '__(', $source );
	}

	public function hostile_values() {
		return array(
			'a quote'                   => array( "O'Brien" ),
			'a backslash'               => array( 'back\\slash' ),
			'a trailing backslash'      => array( 'ends in \\' ),
			'an escaped quote'          => array( "\\' . phpinfo() . '" ),
			'two backslashes and quote' => array( "\\\\' ); phpinfo(); //" ),
			'closing the string'        => array( "', 'x' ) ); phpinfo(); /*" ),
			'closing a comment'         => array( '*/ phpinfo(); /*' ),
			'a closing tag'             => array( '?> <b>html</b> <?php phpinfo();' ),
			'an opening tag'            => array( "<?php system( 'id' );" ),
			'a short echo tag'          => array( '<?= 1 ?>' ),
			'line breaks'               => array( "one\ntwo\r\nthree\rfour\ttab" ),
			'a line comment'            => array( "x\n// ?> out" ),
			'variables'                 => array( '$var {$x} ${y} $this->z' ),
			'double quotes'             => array( '"; phpinfo(); "' ),
			'a heredoc'                 => array( "<<<EOT\nphpinfo()\nEOT;" ),
			'a null byte'               => array( "a\0b" ),
			'a backtick'                => array( '`id`' ),
			'placeholders'              => array( '%s %1$s %d' ),
			'unicode'                   => array( "Café ☕ \u{2028} line" ),
			'invalid utf-8'             => array( "bad \xC3\x28 bytes" ),
		);
	}

	/**
	 * @dataProvider hostile_values
	 */
	public function test_a_hostile_value_comes_out_as_an_inert_string( $value ) {
		$source = Categories::generate( array( 'hostile' => $value ), $value );
		$benign = Categories::generate( array( 'hostile' => 'Label' ), 'domain' );

		// The same code as a file made from plain words: only the strings differ.
		$shape = static function ( $php ) {
			$shape = array();
			foreach ( token_get_all( $php, TOKEN_PARSE ) as $token ) {
				if ( is_array( $token ) && T_WHITESPACE === $token[0] ) {
					continue;
				}
				$shape[] = is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ? 'a string' : ( is_array( $token ) ? $token[1] : $token );
			}
			return $shape;
		};
		$this->assertSame( $shape( $benign ), $shape( $source ) );

		$read = Categories::read( $source );
		$this->assertIsArray( $read, 'What was generated is read back.' );

		$label = $read['categories']['hostile'];
		$this->assertStringNotContainsString( "\n", $label );
		$this->assertStringNotContainsString( "\r", $label );
		$this->assertSame( $label, $read['text_domain'] );

		// The words survive whole unless they held a line break or bytes that are not text.
		if ( ! preg_match( '/[\x00-\x1F]|\xC3\x28/', $value ) ) {
			$this->assertSame( $value, $label );
		}

		$this->run_as_a_theme_would( $source );
		$this->assertSame( $label, $this->label_of( 'hostile' ) );
	}

	public function test_a_hostile_name_is_made_a_slug() {
		$source = Categories::generate( array( "it's \\ */ ?> <?php \$x\n" => 'Label' ), 'domain' );

		$this->assertSame( array( 'its' => 'Label' ), Categories::read( $source )['categories'] );
	}

	public function test_the_file_uses_wordpress_and_nothing_else() {
		$source = Categories::generate(
			array(
				'pricing' => 'Pricing',
				'2024'    => 'A numeric name',
			),
			'my-theme'
		);
		$names  = array();

		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && T_STRING === $token[0] ) {
				$names[ $token[1] ] = true;
			}
		}

		$this->assertEqualsCanonicalizing(
			array( 'defined', 'add_action', '__', 'WP_Block_Pattern_Categories_Registry', 'get_instance', 'is_registered', 'register_block_pattern_category' ),
			array_keys( $names )
		);

		$this->run_as_a_theme_would( $source );

		$this->assertSame( 'Pricing', $this->label_of( 'pricing' ) );
		$this->assertSame( 'A numeric name', $this->label_of( '2024' ) );
	}

	public function test_loading_the_file_twice_registers_each_category_once() {
		$source = Categories::generate( array( 'pricing' => 'Pricing' ), 'my-theme' );

		$this->run_as_a_theme_would( $source, 2 );

		$this->assertSame( 'Pricing', $this->label_of( 'pricing' ) );
		$this->assertCount( 1, wp_list_filter( WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered(), array( 'name' => 'pricing' ) ) );
	}

	public function test_a_category_registered_by_hand_keeps_its_label() {
		register_block_pattern_category( 'pricing', array( 'label' => 'By hand' ) );

		$this->run_as_a_theme_would( Categories::generate( array( 'pricing' => 'Generated' ), 'my-theme' ) );

		$this->assertSame( 'By hand', $this->label_of( 'pricing' ) );
	}

	public function test_a_child_and_its_parent_can_declare_the_same_category() {
		// WordPress loads the child's functions.php first, so the child's file is the first to register.
		$this->run_as_a_theme_would( Categories::generate( array( 'pricing' => 'The child’s' ), 'child' ) );
		$this->run_as_a_theme_would( Categories::generate( array( 'pricing' => 'The parent’s' ), 'parent' ) );

		$this->assertSame( 'The child’s', $this->label_of( 'pricing' ) );
	}

	// The store.

	public function test_adding_a_category_writes_the_file_and_the_line_and_registers_it() {
		$this->assertNull( $this->functions_php() );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertNotWPError( $added );
		$this->assertSame( array( 'pricing' => 'Pricing' ), $added['added'] );
		$this->assertSame( 'created', $added['functions'] );
		$this->assertSame( Categories::generate( array( 'pricing' => 'Pricing' ), 'pb-template-test' ), $this->generated() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
		$this->assertSame( 'Pricing', $this->label_of( 'pricing' ) );
		$this->assertSame( array( 'pricing' => 'Pricing' ), Categories::declared() );
	}

	public function test_a_second_category_is_added_after_the_first_and_the_line_is_not_added_twice() {
		Categories::add( array( 'pricing' => 'Pricing' ) );
		$functions = $this->functions_php();

		$added = Categories::add(
			array(
				array(
					'name'  => 'Case Studies',
					'label' => 'Case Studies',
				),
				// One the file has keeps the label it has.
				'pricing' => 'Renamed',
			)
		);

		$this->assertSame( array( 'case-studies' => 'Case Studies' ), $added['added'] );
		$this->assertSame( 'present', $added['functions'] );
		$this->assertSame( $functions, $this->functions_php() );
		$this->assertSame(
			array(
				'pricing'      => 'Pricing',
				'case-studies' => 'Case Studies',
			),
			Categories::declared()
		);
	}

	public function test_a_category_with_no_label_is_labelled_from_its_slug() {
		Categories::add( array( 'case-studies' => '' ) );

		$this->assertSame( array( 'case-studies' => 'Case Studies' ), Categories::declared() );
	}

	public function test_the_labels_follow_the_themes_text_domain() {
		$this->text_domain( '' );
		Categories::add( array( 'pricing' => 'Pricing' ) );
		$this->assertSame( Categories::generate( array( 'pricing' => 'Pricing' ) ), $this->generated() );

		// The theme gains a text domain: the file written without one is still the plugin's own.
		$this->text_domain( 'now-translated' );
		$this->assertNotWPError( Categories::add( array( 'teams' => 'Teams' ) ) );
		$this->assertSame(
			Categories::generate(
				array(
					'pricing' => 'Pricing',
					'teams'   => 'Teams',
				),
				'now-translated'
			),
			$this->generated()
		);
	}

	public function edits_by_hand() {
		return array(
			'a line added to the list'   => array( "\t\t);\n", "\t\t\t'mine' => get_option( 'mine' ),\n\t\t);\n" ),
			'a label that is code'       => array( "__( 'Pricing', 'pb-template-test' )", "__( 'Pricing', 'pb-template-test' ) . phpversion()" ),
			'a changed header'           => array( 'Generated by Pattern Builder.', 'Maintained by hand.' ),
			'code after the end'         => array( ");\n\n", ");\n\nadd_filter( 'x', '__return_true' );\n" ),
			'different spacing'          => array( "'pricing' => ", "'pricing'  =>  " ),
			'a mixed pair of spellings'  => array( "\t\t);\n", "\t\t\t'plain' => 'Plain',\n\t\t);\n" ),
			'a name that is not a slug'  => array( "'pricing' =>", "'Pricing!' =>" ),
			'a different registration'   => array( "array( 'label' => \$label )", "array( 'label' => \$label, 'description' => 'x' )" ),
			'windows line endings'       => array( "\n", "\r\n" ),
		);
	}

	/**
	 * @dataProvider edits_by_hand
	 */
	public function test_a_file_changed_by_hand_is_reported_and_left_alone( $find, $replace ) {
		Categories::add( array( 'pricing' => 'Pricing' ) );
		$functions = $this->functions_php();

		$generated = $this->generated();
		$edited    = str_replace( $find, $replace, $generated );
		$this->assertNotSame( $generated, $edited );
		file_put_contents( Categories::path(), $edited );

		$this->assertWPError( Categories::declared() );

		$added = Categories::add( array( 'teams' => 'Teams' ) );

		$this->assertWPError( $added );
		$this->assertSame( 'pattern_builder_categories_file_edited', $added->get_error_code() );
		$this->assertStringContainsString( 'inc/pattern-categories.php', $added->get_error_message() );
		$this->assertSame( $edited, $this->generated() );
		$this->assertSame( $functions, $this->functions_php() );
		$this->assertNull( $this->label_of( 'teams' ) );
	}

	public function test_nothing_is_written_where_file_changes_are_not_allowed() {
		add_filter( 'file_mod_allowed', '__return_false' );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertWPError( $added );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $added->get_error_code() );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
		$this->assertNull( $this->label_of( 'pricing' ) );
	}

	public function test_only_someone_who_may_edit_the_theme_adds_a_category() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertWPError( $added );
		$this->assertSame( 'insufficient_permissions', $added->get_error_code() );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
	}

	public function test_a_functions_php_that_cannot_be_written_stops_the_add_before_the_file_is_written() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'The superuser can write to a read-only file, so there is nothing to refuse.' );
		}

		file_put_contents( $this->theme . '/functions.php', "<?php\n" );
		chmod( $this->theme . '/functions.php', 0444 );

		try {
			$added = Categories::add( array( 'pricing' => 'Pricing' ) );

			$this->assertWPError( $added );
			$this->assertSame( 'pattern_builder_theme_not_writable', $added->get_error_code() );
			$this->assertStringContainsString( 'functions.php', $added->get_error_message() );
			$this->assertNull( $this->generated() );
		} finally {
			chmod( $this->theme . '/functions.php', 0644 );
		}
	}

	public function test_a_child_theme_gets_the_file_and_the_line_and_its_parent_is_left_alone() {
		$child  = $this->use_a_template_theme( true );
		$parent = get_template_directory();
		$this->assertNotSame( $child, $parent );

		$this->theme = $child;
		$this->text_domain( 'the-child', $child );

		// The parent keeps a generated file of its own, loaded the way a parent would.
		mkdir( $parent . '/inc' );
		$parents_file      = Categories::generate( array( 'pricing' => 'The parent’s' ), 'the-parent' );
		$parents_functions = "<?php\nrequire get_template_directory() . '/inc/pattern-categories.php';\n";
		file_put_contents( $parent . '/inc/pattern-categories.php', $parents_file );
		file_put_contents( $parent . '/functions.php', $parents_functions );

		$added = Categories::add( array( 'pricing' => 'The child’s' ) );

		$this->assertNotWPError( $added );
		$this->assertSame( $child . '/inc/pattern-categories.php', Categories::path() );
		$this->assertSame( Categories::generate( array( 'pricing' => 'The child’s' ), 'the-child' ), $this->generated() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
		$this->assertSame( $parents_file, file_get_contents( $parent . '/inc/pattern-categories.php' ) );
		$this->assertSame( $parents_functions, file_get_contents( $parent . '/functions.php' ) );
	}

	public function test_a_childs_line_that_loads_the_parents_file_does_not_count() {
		$source = "<?php\nrequire get_template_directory() . '/inc/pattern-categories.php';\n";

		$this->assertSame( 'present', Functions_File::with_require( $source, false )['status'] );

		$in_a_child = Functions_File::with_require( $source, true );
		$this->assertSame( 'added', $in_a_child['status'] );
		$this->assertSame( "<?php\n" . self::LINE . "\nrequire get_template_directory() . '/inc/pattern-categories.php';\n", $in_a_child['content'] );
	}

	// The line in functions.php.

	public function functions_files() {
		$line = self::LINE;

		return array(
			'an empty file'                           => array( '', "<?php\n$line\n" ),
			'only white space'                        => array( "\n\n", "<?php\n$line\n" ),
			'only the opening tag'                    => array( '<?php', "<?php\n$line\n" ),
			'only the opening tag and a line break'   => array( "<?php\n", "<?php\n$line\n" ),
			'code straight after the tag'             => array(
				"<?php\nadd_action( 'init', 'x' );\n",
				"<?php\n$line\nadd_action( 'init', 'x' );\n",
			),
			'a file header comment'                   => array(
				"<?php\n/**\n * My theme's functions.\n *\n * @package My_Theme\n */\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n",
				"<?php\n/**\n * My theme's functions.\n *\n * @package My_Theme\n */\n$line\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n",
			),
			'a comment that belongs to a function'    => array(
				"<?php\n\n/**\n * Sets the theme up.\n */\nfunction my_setup() {}\n",
				"<?php\n$line\n\n/**\n * Sets the theme up.\n */\nfunction my_setup() {}\n",
			),
			'a closing tag at the end'                => array(
				"<?php\nfunction my_setup() {}\n?>",
				"<?php\n$line\nfunction my_setup() {}\n?>",
			),
			'a closing tag and white space'           => array(
				"<?php\nfunction my_setup() {}\n?>\n\n  \n",
				"<?php\n$line\nfunction my_setup() {}\n?>\n\n  \n",
			),
			'a closing tag and markup after it'       => array(
				"<?php\nfunction my_setup() {}\n?>\n<!-- end -->\n<p>Oops</p>\n",
				"<?php\n$line\nfunction my_setup() {}\n?>\n<!-- end -->\n<p>Oops</p>\n",
			),
			'strict types'                            => array(
				"<?php\ndeclare( strict_types=1 );\n\nfunction my_setup(): void {}\n",
				"<?php\ndeclare( strict_types=1 );\n$line\n\nfunction my_setup(): void {}\n",
			),
			'strict types on the tag’s line'          => array(
				"<?php declare(strict_types=1);\n\nfunction my_setup(): void {}\n",
				"<?php declare(strict_types=1);\n$line\n\nfunction my_setup(): void {}\n",
			),
			'a namespace'                             => array(
				"<?php\n/**\n * Functions.\n */\n\nnamespace My\\Theme;\n\nfunction setup() {}\n",
				"<?php\n/**\n * Functions.\n */\n\nnamespace My\\Theme;\n$line\n\nfunction setup() {}\n",
			),
			'strict types, a namespace and imports'   => array(
				"<?php\ndeclare( strict_types=1 );\n\nnamespace My\\Theme;\n\nuse WP_Query;\nuse function My\\Theme\\Inc\\{ a, b };\n\nfunction setup() {}\n",
				"<?php\ndeclare( strict_types=1 );\n\nnamespace My\\Theme;\n\nuse WP_Query;\nuse function My\\Theme\\Inc\\{ a, b };\n$line\n\nfunction setup() {}\n",
			),
			'a namespace and nothing after it'        => array(
				"<?php\nnamespace My\\Theme;",
				"<?php\nnamespace My\\Theme;\n$line\n",
			),
			'windows line endings'                    => array(
				"<?php\r\n/**\r\n * Functions.\r\n */\r\n\r\nfunction my_setup() {\r\n\treturn 1;\r\n}\r\n",
				"<?php\r\n/**\r\n * Functions.\r\n */\r\n$line\r\n\r\nfunction my_setup() {\r\n\treturn 1;\r\n}\r\n",
			),
			'a byte order mark'                       => array(
				"\xEF\xBB\xBF<?php\nfunction my_setup() {}\n",
				"\xEF\xBB\xBF<?php\n$line\nfunction my_setup() {}\n",
			),
			'indented with spaces'                    => array(
				"<?php\n\nif ( true ) {\n    add_action( 'init', 'x' );\n}\n",
				"<?php\n$line\n\nif ( true ) {\n    add_action( 'init', 'x' );\n}\n",
			),
			'a line that was commented out'           => array(
				"<?php\n// require_once __DIR__ . '/inc/pattern-categories.php';\n/* include 'inc/pattern-categories.php'; */\n# require 'inc/pattern-categories.php';\n",
				"<?php\n$line\n// require_once __DIR__ . '/inc/pattern-categories.php';\n/* include 'inc/pattern-categories.php'; */\n# require 'inc/pattern-categories.php';\n",
			),
			'the path in a string that loads nothing' => array(
				"<?php\n\$note = 'see inc/pattern-categories.php';\n",
				"<?php\n$line\n\$note = 'see inc/pattern-categories.php';\n",
			),
			'a loop that loads every file in inc'     => array(
				"<?php\nforeach ( glob( __DIR__ . '/inc/*.php' ) as \$file ) {\n\trequire_once \$file;\n}\n",
				"<?php\n$line\nforeach ( glob( __DIR__ . '/inc/*.php' ) as \$file ) {\n\trequire_once \$file;\n}\n",
			),
			'another file of inc required'            => array(
				"<?php\nrequire_once __DIR__ . '/inc/other-pattern-categories.php';\n",
				"<?php\n$line\nrequire_once __DIR__ . '/inc/other-pattern-categories.php';\n",
			),
			'an early return'                         => array(
				"<?php\nif ( ! function_exists( 'register_block_pattern' ) ) {\n\treturn;\n}\n",
				"<?php\n$line\nif ( ! function_exists( 'register_block_pattern' ) ) {\n\treturn;\n}\n",
			),
		);
	}

	/**
	 * @dataProvider functions_files
	 */
	public function test_the_line_is_added_and_nothing_else_changes( $before, $after ) {
		file_put_contents( $this->theme . '/functions.php', $before );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertNotWPError( $added );
		$this->assertSame( '' === trim( $before ) ? 'created' : 'added', $added['functions'] );
		$this->assertSame( $after, $this->functions_php() );
		$this->assertSame( '', $added['notice'] );

		// The line is the whole difference: taking it back out leaves the file as it was.
		if ( 'added' === $added['functions'] ) {
			$eol = false !== strpos( $before, "\r\n" ) ? "\r\n" : "\n";
			$once = static function ( $line ) use ( $after ) {
				return false === strpos( $after, $line ) ? null : substr_replace( $after, '', strpos( $after, $line ), strlen( $line ) );
			};
			$this->assertContains( $before, array( $once( self::LINE . $eol ), $once( $eol . self::LINE . $eol ) ) );
		}

		// And a second add finds it.
		$again = Categories::add( array( 'teams' => 'Teams' ) );
		$this->assertSame( 'present', $again['functions'] );
		$this->assertSame( $after, $this->functions_php() );
	}

	public function test_a_theme_with_no_functions_php_gets_a_minimal_one() {
		$this->assertFileDoesNotExist( $this->theme . '/functions.php' );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertSame( 'created', $added['functions'] );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
	}

	public function lines_that_already_load_the_file() {
		$spellings = array(
			"require __DIR__ . '/inc/pattern-categories.php';",
			"require_once __DIR__ . '/inc/pattern-categories.php';",
			"include __DIR__ . '/inc/pattern-categories.php';",
			"include_once __DIR__ . '/inc/pattern-categories.php';",
			"require get_template_directory() . '/inc/pattern-categories.php';",
			"require_once get_stylesheet_directory() . '/inc/pattern-categories.php';",
			"require get_theme_file_path( 'inc/pattern-categories.php' );",
			"require_once get_theme_file_path( '/inc/pattern-categories.php' );",
			"require_once( dirname( __FILE__ ) . '/inc/pattern-categories.php' );",
			'require_once dirname( __FILE__ ) . "/inc/pattern-categories.php";',
			"REQUIRE_ONCE trailingslashit( get_template_directory() ) . 'inc/pattern-categories.php';",
			"require_once __DIR__ . '\\\\inc\\\\pattern-categories.php';",
			"require_once STYLESHEETPATH . '/inc/pattern-categories.php';",
			"require_once \\get_theme_file_path( 'inc/pattern-categories.php' );",
		);

		$cases = array();
		foreach ( $spellings as $spelling ) {
			$cases[ $spelling ] = array( "<?php\n/**\n * Functions.\n */\n\n$spelling\n\nfunction my_setup() {}\n" );
		}

		return $cases;
	}

	/**
	 * @dataProvider lines_that_already_load_the_file
	 */
	public function test_a_file_that_already_loads_it_is_not_changed( $source ) {
		file_put_contents( $this->theme . '/functions.php', $source );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertSame( 'present', $added['functions'] );
		$this->assertSame( $source, $this->functions_php() );
	}

	public function functions_files_left_alone() {
		return array(
			'a syntax error'               => array( "<?php\nfunction my_setup() {\n", 'syntax error' ),
			'markup before the tag'        => array( "<!DOCTYPE html>\n<?php\nfunction my_setup() {}\n", 'does not begin with <?php' ),
			'white space before the tag'   => array( " <?php\nfunction my_setup() {}\n", 'does not begin with <?php' ),
			'a short echo tag'             => array( "<?= 'x' ?>\n", 'does not begin with <?php' ),
			'a bracketed namespace'        => array( "<?php\nnamespace My\\Theme {\n\tfunction setup() {}\n}\n", 'namespace { } brackets' ),
			'a bracketed global namespace' => array( "<?php\ndeclare( strict_types=1 );\nnamespace {\n\tfunction setup() {}\n}\n", 'namespace { } brackets' ),
			'code on the tag’s line'       => array( "<?php function my_setup() {}\n", 'share a line' ),
			'code on the namespace’s line' => array( "<?php\nnamespace My\\Theme; function setup() {}\n", 'share a line' ),
		);
	}

	/**
	 * @dataProvider functions_files_left_alone
	 */
	public function test_a_file_the_line_cannot_safely_go_into_is_left_alone_and_the_person_is_told( $source, $why ) {
		file_put_contents( $this->theme . '/functions.php', $source );

		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		// The category is declared, ready for the line a person adds.
		$this->assertNotWPError( $added );
		$this->assertSame( 'manual', $added['functions'] );
		$this->assertSame( $source, $this->functions_php() );
		$this->assertSame( array( 'pricing' => 'Pricing' ), Categories::declared() );
		$this->assertStringContainsString( $why, $added['notice'] );
		$this->assertStringContainsString( self::LINE, $added['notice'] );

		// And every screen says so until the file is loaded.
		$this->assertStringContainsString( self::LINE, Categories::unloaded_notice() );
	}

	public function test_the_line_works_inside_a_namespace_under_strict_types() {
		file_put_contents( $this->theme . '/functions.php', "<?php\ndeclare( strict_types=1 );\n\nnamespace PB_Categories_Test\\Theme;\n\nfunction setup(): string {\n\treturn 'set up';\n}\n" );

		Categories::add( array( 'namespaced' => 'From a namespace' ) );
		WP_Block_Pattern_Categories_Registry::get_instance()->unregister( 'namespaced' );

		// A copy, run from somewhere else, so the theme's own file is not counted as loaded.
		$copy = sys_get_temp_dir() . '/pb-categories-theme-' . uniqid();
		mkdir( $copy . '/inc', 0777, true );
		copy( $this->theme . '/functions.php', $copy . '/functions.php' );
		copy( Categories::path(), $copy . '/inc/pattern-categories.php' );

		global $wp_filter;
		$before = array_keys( $wp_filter['init']->callbacks[10] );

		require $copy . '/functions.php';

		$this->assertSame( 'set up', \PB_Categories_Test\Theme\setup() );

		foreach ( array_diff( array_keys( $wp_filter['init']->callbacks[10] ), $before ) as $key ) {
			$callback = $wp_filter['init']->callbacks[10][ $key ]['function'];
			remove_action( 'init', $callback );
			$callback();
		}
		unlink( $copy . '/functions.php' );
		unlink( $copy . '/inc/pattern-categories.php' );
		rmdir( $copy . '/inc' );
		rmdir( $copy );

		$this->assertSame( 'From a namespace', $this->label_of( 'namespaced' ) );
	}

	// Where a category is added from.

	private function add_over_rest( $params, $nonce = true ) {
		$request = new WP_REST_Request( 'POST', '/pattern-builder/v1/categories' );
		$request->set_body_params( $params );
		if ( $nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}

		return rest_do_request( $request );
	}

	public function test_the_route_adds_a_category_and_answers_with_the_registered_list() {
		$response = $this->add_over_rest( array( 'label' => 'Pricing <b>Tables</b>' ) );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();

		$this->assertSame(
			array(
				'name'  => 'pricing-tables',
				'label' => 'Pricing Tables',
			),
			$data['category']
		);
		$this->assertContains( $data['category'], $data['categories'] );
		$this->assertContains( 'featured', array_column( $data['categories'], 'name' ) );
		$this->assertSame( '', $data['notice'] );
		$this->assertSame( array( 'pricing-tables' => 'Pricing Tables' ), Categories::declared() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
	}

	public function test_the_route_writes_nothing_for_a_category_already_registered() {
		$response = $this->add_over_rest( array( 'label' => 'Featured' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'featured', $response->get_data()['category']['name'] );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
	}

	public function test_the_route_is_for_whoever_may_edit_the_theme_and_wants_a_nonce() {
		$this->assertSame( 403, $this->add_over_rest( array( 'label' => 'Pricing' ), false )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->add_over_rest( array( 'label' => 'Pricing' ) )->get_status() );

		$this->assertNull( $this->generated() );
	}

	public function test_the_route_relays_a_refusal_and_wants_a_name() {
		$this->assertSame( 400, $this->add_over_rest( array( 'label' => ' ' ) )->get_status() );

		add_filter( 'file_mod_allowed', '__return_false' );
		$refused = $this->add_over_rest( array( 'label' => 'Pricing' ) );

		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $refused->get_data()['code'] );
	}

	/**
	 * A user pattern filed under some categories.
	 *
	 * @param array $categories Term name => slug.
	 * @return WP_Post
	 */
	private function user_pattern( $categories ) {
		$post_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_title'   => 'Price List',
				'post_name'    => 'price-list',
				'post_content' => '<!-- wp:paragraph --><p>Prices</p><!-- /wp:paragraph -->',
			)
		);

		$terms = array();
		foreach ( $categories as $name => $slug ) {
			$term    = wp_insert_term( $name, 'wp_pattern_category', array( 'slug' => $slug ) );
			$terms[] = (int) $term['term_id'];
		}
		wp_set_object_terms( $post_id, $terms, 'wp_pattern_category' );

		return get_post( $post_id );
	}

	public function test_move_to_theme_brings_the_categories_the_theme_lacks() {
		mkdir( $this->theme . '/patterns' );
		$post = $this->user_pattern(
			array(
				'Pricing & Plans' => 'pricing-plans',
				'Featured'        => 'featured',
			)
		);

		$store = new Pattern_File_Store();
		$saved = $store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );

		$this->assertNotWPError( $saved );
		$this->assertEqualsCanonicalizing( array( 'pricing-plans', 'featured' ), $saved->categories );
		// The one WordPress registers is not the theme's to declare.
		$this->assertSame( array( 'pricing-plans' => 'Pricing & Plans' ), Categories::declared() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
		$this->assertNull( get_post( $post->ID ) );
	}

	public function test_move_to_theme_stops_before_anything_changes_when_the_category_cannot_be_declared() {
		mkdir( $this->theme . '/patterns' );
		Categories::add( array( 'pricing' => 'Pricing' ) );
		file_put_contents( Categories::path(), $this->generated() . "\n// Mine now.\n" );

		$post  = $this->user_pattern( array( 'Teams' => 'teams' ) );
		$store = new Pattern_File_Store();
		$saved = $store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );

		$this->assertWPError( $saved );
		$this->assertSame( 'pattern_builder_categories_file_edited', $saved->get_error_code() );
		$this->assertInstanceOf( WP_Post::class, get_post( $post->ID ) );
		$this->assertSame( array(), glob( $this->theme . '/patterns/*.php' ) );

		// Registered by hand, as the refusal says to, it is no longer something to bring.
		register_block_pattern_category( 'teams', array( 'label' => 'Teams' ) );
		$this->assertNotWPError( $store->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) ) );
	}

	public function test_copy_to_theme_brings_the_categories_a_plugin_registered() {
		mkdir( $this->theme . '/patterns' );
		register_block_pattern_category( 'acme-heroes', array( 'label' => 'Acme Heroes' ) );
		register_block_pattern_category( 'acme-sections', array( 'label' => 'Acme Sections' ) );

		$this->register_pattern(
			'acme/section',
			'<!-- wp:paragraph --><p>Section</p><!-- /wp:paragraph -->',
			array( 'categories' => array( 'acme-sections' ) )
		);
		$this->register_pattern(
			'acme/hero',
			'<!-- wp:pattern {"slug":"acme/section"} /-->',
			array( 'categories' => array( 'acme-heroes', 'featured', 'nobody-registered-this' ) )
		);

		$store  = new Pattern_File_Store();
		$copied = $store->copy_plugin_pattern( $store->find_plugin_pattern( 'acme/hero' ) );

		$this->assertNotWPError( $copied );
		$this->assertCount( 2, $copied['copied'] );
		$this->assertSame(
			// What a pattern places is copied before it, and its category declared before it.
			array(
				'acme-sections' => 'Acme Sections',
				'acme-heroes'   => 'Acme Heroes',
			),
			Categories::declared()
		);
	}

	public function test_an_agent_adds_a_category_with_the_pattern_that_needs_it() {
		mkdir( $this->theme . '/patterns' );
		$abilities = new Pattern_Builder_Abilities();

		$created = $abilities->execute_create_pattern(
			array(
				'title'         => 'Agent Price List',
				'content'       => '<!-- wp:paragraph --><p>Prices.</p><!-- /wp:paragraph -->',
				'categories'    => array( 'featured' ),
				'newCategories' => array(
					array(
						'name'  => 'pricing',
						'label' => 'Pricing',
					),
					// Registered already: nothing to add, and still filed under it.
					array(
						'name'  => 'banner',
						'label' => 'Banners of mine',
					),
				),
			)
		);

		$this->assertNotWPError( $created );
		$this->assertSame(
			array(
				array(
					'name'  => 'pricing',
					'label' => 'Pricing',
				),
			),
			$created['addedCategories']
		);
		$this->assertSame( array( 'featured', 'pricing', 'banner' ), $created['pattern']['categories'] );
		$this->assertArrayNotHasKey( 'unregisteredCategories', $created );
		$this->assertArrayNotHasKey( 'note', $created );
		$this->assertSame( array( 'pricing' => 'Pricing' ), Categories::declared() );

		$listed = $abilities->execute_list_patterns( array( 'source' => 'theme' ) );
		$this->assertContains(
			array(
				'name'  => 'pricing',
				'label' => 'Pricing',
			),
			$listed['categories']
		);

		$updated = $abilities->execute_update_pattern(
			array(
				'id'            => $created['pattern']['name'],
				'content'       => '<!-- wp:paragraph --><p>New prices.</p><!-- /wp:paragraph -->',
				'newCategories' => array(
					array(
						'name'  => 'plans',
						'label' => 'Plans',
					),
				),
			)
		);

		$this->assertNotWPError( $updated );
		$this->assertSame( array( 'featured', 'pricing', 'banner', 'plans' ), $updated['pattern']['categories'] );
		$this->assertSame(
			array(
				'pricing' => 'Pricing',
				'plans'   => 'Plans',
			),
			Categories::declared()
		);
	}

	public function test_an_agent_is_told_how_to_add_a_category_nothing_registers() {
		mkdir( $this->theme . '/patterns' );
		$abilities = new Pattern_Builder_Abilities();

		$created = $abilities->execute_create_pattern(
			array(
				'title'      => 'Agent Unfiled',
				'content'    => '<!-- wp:paragraph --><p>Unfiled.</p><!-- /wp:paragraph -->',
				'categories' => array( 'agent-invented' ),
			)
		);

		$this->assertSame( array( 'agent-invented' ), $created['unregisteredCategories'] );
		$this->assertStringContainsString( 'newCategories', $created['note'] );
		$this->assertNull( $this->generated() );
	}

	public function test_an_agent_cannot_add_a_theme_category_for_a_user_pattern() {
		$abilities = new Pattern_Builder_Abilities();

		$refused = $abilities->execute_create_pattern(
			array(
				'title'         => 'Agent User Pattern',
				'content'       => '<!-- wp:paragraph --><p>Mine.</p><!-- /wp:paragraph -->',
				'source'        => 'user',
				'newCategories' => array(
					array(
						'name'  => 'pricing',
						'label' => 'Pricing',
					),
				),
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'pb_categories_are_terms', $refused->get_error_code() );
		$this->assertNull( $this->generated() );
		$this->assertSame( array(), get_posts( array( 'post_type' => 'wp_block' ) ) );
	}

	public function test_an_agents_category_is_refused_before_the_pattern_is_stored() {
		mkdir( $this->theme . '/patterns' );
		add_filter( 'file_mod_allowed', '__return_false' );

		$refused = ( new Pattern_Builder_Abilities() )->execute_create_pattern(
			array(
				'title'         => 'Agent Refused',
				'content'       => '<!-- wp:paragraph --><p>No.</p><!-- /wp:paragraph -->',
				'newCategories' => array(
					array(
						'name'  => 'pricing',
						'label' => 'Pricing',
					),
				),
			)
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $refused->get_error_code() );
		$this->assertSame( array(), glob( $this->theme . '/patterns/*.php' ) );
	}

	// Collections.

	/**
	 * A theme pattern file filed under some categories.
	 */
	private function theme_pattern( $slug, $categories ) {
		if ( ! is_dir( $this->theme . '/patterns' ) ) {
			mkdir( $this->theme . '/patterns' );
		}
		file_put_contents(
			$this->theme . '/patterns/' . $slug . '.php',
			"<?php\n/**\n * Title: $slug\n * Slug: pb-template-test/$slug\n * Categories: " . implode( ', ', $categories ) . "\n */\n?>\n<!-- wp:paragraph --><p>$slug</p><!-- /wp:paragraph -->\n"
		);
		( new Pattern_File_Store() )->flush_pattern_caches();
	}

	/**
	 * A downloaded package.
	 */
	private function package() {
		return array(
			'format'             => 'pbp/1',
			'title'              => 'Bold Hero',
			'slug'               => 'bold-hero',
			'namespace'          => 'studio/starter-sections/bold-hero',
			'description'        => '',
			'collection'         => 'starter-sections',
			'inserterCategories' => array( 'banner' ),
			'content'            => '<!-- wp:paragraph --><p>Bold</p><!-- /wp:paragraph -->',
			'assets'             => array(),
			'tokens'             => array(),
			'origin'             => array( 'cloudId' => 101 ),
		);
	}

	const COLLECTION = array(
		'owner' => 2,
		'slug'  => 'starter-sections',
		'title' => 'Starter Sections',
	);

	public function test_a_collection_installed_into_the_theme_has_its_category_declared_there() {
		mkdir( $this->theme . '/patterns' );

		$installed = ( new Pattern_Builder_Cloud_Porter() )->import_pbp( $this->package(), 'theme', self::COLLECTION );

		$this->assertNotWPError( $installed );
		$this->assertSame( 'theme', $installed['type'] );
		$this->assertSame( array( 'pbwp-2-starter-sections' => 'Starter Sections' ), Categories::declared() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );
		$this->assertSame( 'Starter Sections', $this->label_of( 'pbwp-2-starter-sections' ) );
		$this->assertContains( 'pbwp-2-starter-sections', ( new Pattern_File_Store() )->find_theme_pattern( $installed['id'] )->categories );
		$this->assertSame( array(), Pattern_Builder_Cloud::collection_categories(), 'Nothing is kept in the database for it.' );
	}

	public function test_a_collection_installed_as_user_patterns_leaves_the_theme_alone() {
		$installed = ( new Pattern_Builder_Cloud_Porter() )->import_pbp( $this->package(), 'user', self::COLLECTION );

		$this->assertSame( 'user', $installed['type'] );
		$this->assertSame( 'Starter Sections', get_term_by( 'slug', 'pbwp-2-starter-sections', 'wp_pattern_category' )->name );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
		$this->assertNull( $this->label_of( 'pbwp-2-starter-sections' ) );
	}

	public function test_an_install_into_the_theme_stops_before_its_first_write_when_the_category_cannot_be_declared() {
		mkdir( $this->theme . '/patterns' );
		Categories::add( array( 'pricing' => 'Pricing' ) );
		file_put_contents( Categories::path(), $this->generated() . "\n// Mine now.\n" );
		update_user_meta( get_current_user_id(), Pattern_Builder_Cloud::META_TOKEN, 'pbwp_test-token' );

		$package            = $this->package();
		$package['tokens']  = array(
			array(
				'type'  => 'color',
				'slug'  => 'never-written',
				'name'  => 'Never written',
				'value' => '#123456',
			),
		);
		add_filter(
			'pre_http_request',
			static function () use ( $package ) {
				return array(
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'headers'  => array(),
					'body'     => wp_json_encode( $package ),
				);
			}
		);

		$porter    = new Pattern_Builder_Cloud_Porter();
		$installed = $porter->install_cloud_pattern( 101, 'theme', true, self::COLLECTION );

		$this->assertWPError( $installed );
		$this->assertSame( 'pattern_builder_categories_file_edited', $installed->get_error_code() );
		$this->assertSame( array(), glob( $this->theme . '/patterns/*.php' ) );
		$this->assertStringNotContainsString( 'never-written', file_get_contents( $this->theme . '/theme.json' ) );

		// With the file as it was generated, the same install writes all of it.
		file_put_contents( Categories::path(), Categories::generate( array( 'pricing' => 'Pricing' ), 'pb-template-test' ) );

		$this->assertNotWPError( $porter->install_cloud_pattern( 101, 'theme', true, self::COLLECTION ) );
		$this->assertStringContainsString( 'never-written', file_get_contents( $this->theme . '/theme.json' ) );
		$this->assertArrayHasKey( 'pbwp-2-starter-sections', Categories::declared() );
	}

	public function test_an_upgrade_declares_the_collection_categories_the_themes_patterns_use() {
		update_option(
			Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES,
			array(
				'pbwp-2-starter-sections' => 'Starter Sections',
				'pbwp-9-only-user'        => 'Only on user patterns',
			)
		);
		$this->theme_pattern( 'installed-hero', array( 'banner', 'pbwp-2-starter-sections' ) );

		$moved = Pattern_Builder_Cloud::move_collection_categories_into_theme();

		$this->assertNotWPError( $moved );
		$this->assertSame( array( 'pbwp-2-starter-sections' => 'Starter Sections' ), Categories::declared() );
		$this->assertSame( "<?php\n" . self::LINE . "\n", $this->functions_php() );

		// Nothing is forgotten: another theme's patterns may use what this one's do not.
		$this->assertCount( 2, Pattern_Builder_Cloud::collection_categories() );
		$this->assertNull( Pattern_Builder_Cloud::move_collection_categories_into_theme(), 'A second run has nothing to do.' );
	}

	public function test_an_upgrade_that_cannot_write_keeps_registering_the_categories_itself() {
		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'Starter Sections' ) );
		$this->theme_pattern( 'installed-hero', array( 'pbwp-2-starter-sections' ) );
		add_filter( 'file_mod_allowed', '__return_false' );

		$moved = Pattern_Builder_Cloud::move_collection_categories_into_theme();

		$this->assertWPError( $moved );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );

		Pattern_Builder_Cloud::register_collection_categories();
		$this->assertSame( 'Starter Sections', $this->label_of( 'pbwp-2-starter-sections' ) );
		$this->assertTrue( Pattern_Builder_Cloud::registered_for_a_collection( 'pbwp-2-starter-sections' ) );

		// What only the plugin registers is still something the theme lacks.
		$this->assertSame( array( 'pbwp-2-starter-sections' ), Categories::lacking( array( 'pbwp-2-starter-sections', 'featured' ) ) );
	}

	public function test_the_plugin_registers_nothing_the_theme_already_declares() {
		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'The option’s' ) );
		register_block_pattern_category( 'pbwp-2-starter-sections', array( 'label' => 'The theme’s' ) );

		Pattern_Builder_Cloud::register_collection_categories();

		$this->assertSame( 'The theme’s', $this->label_of( 'pbwp-2-starter-sections' ) );
		$this->assertFalse( Pattern_Builder_Cloud::registered_for_a_collection( 'pbwp-2-starter-sections' ) );
		$this->assertSame( 20, has_action( 'init', array( Pattern_Builder_Cloud::class, 'register_collection_categories' ) ) );
	}

	public function test_the_upgrade_step_waits_for_someone_who_may_edit_the_theme() {
		if ( ! version_compare( '2.3.0', PATTERN_BUILDER_VERSION, '<' ) ) {
			$this->markTestSkipped( 'No earlier 2.x version to upgrade from.' );
		}

		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'Starter Sections' ) );
		$this->theme_pattern( 'installed-hero', array( 'pbwp-2-starter-sections' ) );
		$migration = new Pattern_Builder_Migration();

		update_option( Pattern_Builder_Migration::VERSION_OPTION, '2.3.0' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$migration->maybe_migrate();

		$this->assertNull( $this->generated() );
		$this->assertSame( '2.3.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$migration->maybe_migrate();

		$this->assertSame( array( 'pbwp-2-starter-sections' => 'Starter Sections' ), Categories::declared() );
		$this->assertSame( PATTERN_BUILDER_VERSION, get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
	}

	// What a review found.

	/**
	 * Whether PHP would compile some source, which is more than whether it parses.
	 */
	private function compiles( $source ) {
		$file            = sys_get_temp_dir() . '/pb-categories-lint-' . uniqid( '', true ) . '.php';
		$this->scratch[] = $file;
		file_put_contents( $file, $source );

		exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );

		return 0 === $status ? true : implode( "\n", $output );
	}

	public function declares_not_closed_by_a_semicolon() {
		return array(
			'strict types closed by a tag'              => array( "<?php\ndeclare(strict_types=1)\n?>\n<?php\nfunction r10_a() {}\n" ),
			'a header comment, then the same'           => array( "<?php\n/**\n * Theme.\n */\n\ndeclare( strict_types = 1 ) ?>\n<?php echo 'ok';\n" ),
			'on the tag’s line'                         => array( "<?php declare(strict_types=1) ?>\n<?php function a() {}\n" ),
			'a namespace closed by a tag'               => array( "<?php\nnamespace A ?>\n<?php function a() {}\n" ),
			'an import closed by a tag'                 => array( "<?php\nnamespace A;\nuse B\\C ?>\n<?php function a() {}\n" ),
			'a declare block'                           => array( "<?php\ndeclare(ticks=1) {\nfunction a() {}\n}\n" ),
			'a declare with the alternative syntax'     => array( "<?php\ndeclare(ticks=1):\necho 1;\nenddeclare;\n" ),
		);
	}

	/**
	 * A line above `declare( strict_types=1 )` parses and does not compile, which would
	 * take the site down.
	 *
	 * @dataProvider declares_not_closed_by_a_semicolon
	 */
	public function test_a_prologue_line_that_does_not_end_in_a_semicolon_is_left_alone( $source ) {
		$result = Functions_File::with_require( $source );

		$this->assertWPError( $result );
		$this->assertSame( 'pattern_builder_functions_php_left_alone', $result->get_error_code() );

		file_put_contents( $this->theme . '/functions.php', $source );
		$added = Categories::add( array( 'pricing' => 'Pricing' ) );

		$this->assertSame( 'manual', $added['functions'] );
		$this->assertSame( $source, $this->functions_php() );
	}

	public function test_every_file_the_line_is_added_to_still_compiles() {
		if ( ! function_exists( 'exec' ) || '' === (string) PHP_BINARY ) {
			$this->markTestSkipped( 'No PHP to compile with.' );
		}

		$sources = array_merge(
			array_column( $this->functions_files(), 0 ),
			array_column( $this->declares_not_closed_by_a_semicolon(), 0 ),
			array_column( $this->functions_files_left_alone(), 0 ),
			array(
				"<?php declare(strict_types=1); namespace A;\nfunction a() {}\n",
				"<?php\ndeclare(strict_types=1); // strict\nfunction a() {}\n",
				"<?php\nnamespace A;\nfunction a() {}\nnamespace B;\nfunction b() {}\n",
				"<?php\ndeclare(ticks=1);\nfunction a() {}\n",
				"<?php\n#[Attr]\nfunction a() {}\n",
				"<?php\nfunction a() {}\n__halt_compiler();\x00\x01 <?php require 'inc/pattern-categories.php'; garbage '",
				"<?php\nreturn;\nfunction a() {}\n",
				"<?php\n\$x = <<<EOT\nrequire_once __DIR__ . '/inc/pattern-categories.php';\n<?php\nEOT;\n",
				"<?php\n\$x = <<<'EOT'\nrequire_once __DIR__ . '/inc/pattern-categories.php';\n?>\nEOT;\n",
				"<?php /* header */\n\nfunction a() {}\n",
				"<?php\n/* c */ foo();\n",
				"<?php\n// Theme functions\n// more\n\nfunction a() {}\n",
				"<?php\nuse A\\B; a: echo 1;\n",
				"<?php\nconst X = 1;\n",
				"<?php\nfunction a() {}\n?>\n<p>x</p>\n<?php\nfunction b() {}\n",
				"<?php\nnamespace A;\nnamespace\\foo();\n",
				"<?php\nnamespace A;\r\nfunction a() {}\r",
				"<?php\n/**\n * Header.\n */\n\ndeclare( strict_types=1 );\n",
				"<?php\n/**\n * Header.\n */\n\n/**\n * Second.\n */\ndeclare( strict_types=1 );\nfunction a() {}\n",
			)
		);

		$added = 0;
		foreach ( $sources as $source ) {
			if ( true !== $this->compiles( $source ) ) {
				continue;
			}

			$result = Functions_File::with_require( $source );
			if ( is_wp_error( $result ) || 'added' !== $result['status'] ) {
				continue;
			}

			++$added;
			$this->assertTrue( $this->compiles( $result['content'] ), $source . "\nbecame\n" . $result['content'] );
			$this->assertSame( 'present', Functions_File::with_require( $result['content'] )['status'], $result['content'] );
		}

		$this->assertGreaterThan( 30, $added );
	}

	public function test_a_file_too_large_to_read_safely_is_left_alone() {
		$statement = "add_action( 'init', 'something' );\n";
		$source    = "<?php\n" . str_repeat( $statement, (int) ( Functions_File::MAX_BYTES / strlen( $statement ) ) + 1 );
		$this->assertGreaterThan( Functions_File::MAX_BYTES, strlen( $source ) );

		$result = Functions_File::with_require( $source );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'too large', $result->get_error_message() );

		// Just under the cap it is read, and reading it costs a small multiple of its size.
		$source = "<?php\n" . str_repeat( $statement, (int) ( Functions_File::MAX_BYTES / strlen( $statement ) ) - 1 );
		$this->assertLessThanOrEqual( Functions_File::MAX_BYTES, strlen( $source ) );
		gc_collect_cycles();
		$before = memory_get_usage();
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}

		$this->assertSame( 'added', Functions_File::with_require( $source )['status'] );

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			$this->assertLessThan( 64 * 1048576, memory_get_peak_usage() - $before );
		}
	}

	public function test_a_file_with_carriage_returns_alone_gets_one_too() {
		$result = Functions_File::with_require( "<?php\rfunction a() {}\r" );

		$this->assertSame( 'added', $result['status'] );
		$this->assertSame( "<?php\r" . self::LINE . "\rfunction a() {}\r", $result['content'] );
	}

	public function lines_that_only_look_like_they_load_the_file() {
		$own = array(
			'another folder with the same ending' => "require 'vendor/lib/inc/pattern-categories.php';",
			'a plugin’s folder'                   => "require_once WP_PLUGIN_DIR . '/x/inc/pattern-categories.php';",
			'inside a function never called'      => "function never() { require __DIR__ . '/inc/pattern-categories.php'; }",
			'inside a condition'                  => "if ( false ) { require __DIR__ . '/inc/pattern-categories.php'; }",
			'a condition without braces'          => "if ( false ) require __DIR__ . '/inc/pattern-categories.php';",
			'a condition with a colon'            => "if ( false ): require __DIR__ . '/inc/pattern-categories.php'; endif;",
			'after the file returns'              => "return;\nrequire __DIR__ . '/inc/pattern-categories.php';",
			'after the file exits'                => "exit;\nrequire __DIR__ . '/inc/pattern-categories.php';",
			'one side of a ternary'               => "require \$x ? 'a' : '/inc/pattern-categories.php';",
			'a backup of it'                      => "require __DIR__ . '/inc/pattern-categories.php.bak';",
			'a folder that only ends in inc'      => "require __DIR__ . '/xinc/pattern-categories.php';",
			'a path in pieces'                    => "require_once __DIR__ . '/inc/' . 'pattern-categories.php';",
			'an interpolated path'                => "require_once \"{\$dir}/inc/pattern-categories.php\";",
			'locate_template'                     => "locate_template( 'inc/pattern-categories.php', true );",
			'a variable for the folder'           => "\$d = get_stylesheet_directory();\nrequire_once \$d . '/inc/pattern-categories.php';",
			'another case'                        => "require_once __DIR__ . '/Inc/Pattern-Categories.php';",
			'the value of an assignment'          => "\$loaded = require __DIR__ . '/inc/pattern-categories.php';",
			'a bare relative path'                => "require 'inc/pattern-categories.php';",
		);
		$parents = array(
			'TEMPLATEPATH'                  => "require_once TEMPLATEPATH . '/inc/pattern-categories.php';",
			'get_template_directory()'      => "require_once get_template_directory() . '/inc/pattern-categories.php';",
			'get_parent_theme_file_path()'  => "require_once get_parent_theme_file_path( 'inc/pattern-categories.php' );",
			'the theme root and template'   => "require_once get_theme_root() . '/' . get_template() . '/inc/pattern-categories.php';",
			'a variable holding the parent' => "\$d = get_template_directory();\nrequire_once \$d . '/inc/pattern-categories.php';",
		);

		$cases = array();
		foreach ( $own as $name => $line ) {
			$cases[ $name ] = array( "<?php\n$line\n", false );
		}
		foreach ( $parents as $name => $line ) {
			$cases[ 'in a child theme, ' . $name ] = array( "<?php\n$line\n", true );
		}

		return $cases;
	}

	/**
	 * A line taken for one that loads the file, when it does not, costs the category on the
	 * next request with nothing said. A line not taken for one costs a second load of a file
	 * that is harmless to load twice.
	 *
	 * @dataProvider lines_that_only_look_like_they_load_the_file
	 */
	public function test_a_line_that_may_not_load_the_file_does_not_count( $source, $is_child ) {
		$result = Functions_File::with_require( $source, $is_child );

		$this->assertNotWPError( $result );
		$this->assertSame( 'added', $result['status'] );
		$this->assertSame( 1, substr_count( $result['content'], self::LINE ) );
	}

	public function test_a_line_that_is_there_and_did_not_load_the_file_is_reported_with_the_add() {
		// A theme of this test's own, since running its functions.php is remembered for the whole run.
		$theme = sys_get_temp_dir() . '/pb-categories-ran-' . uniqid();
		mkdir( $theme );
		file_put_contents( $theme . '/style.css', "/*\nTheme Name: Ran\n*/\n" );
		file_put_contents( $theme . '/functions.php', "<?php\nif ( true ) {\n\treturn;\n}\n" . self::LINE . "\n" );

		$this->pointed = array(
			'stylesheet_directory' => static function () use ( $theme ) {
				return $theme;
			},
		);
		$this->pointed['template_directory'] = $this->pointed['stylesheet_directory'];
		foreach ( $this->pointed as $hook => $callback ) {
			add_filter( $hook, $callback );
		}

		// The first add cannot know: the file it writes was not there to be loaded.
		$first = Categories::add( array( 'pricing' => 'Pricing' ) );
		$this->assertSame( 'present', $first['functions'] );

		// The next request: functions.php runs, and the file that is there is not loaded.
		$written = new ReflectionProperty( Categories::class, 'written' );
		$written->setAccessible( true );
		$written->setValue( null, array() );
		require $theme . '/functions.php';

		$this->assertStringContainsString( self::LINE, Categories::unloaded_notice() );

		$second = Categories::add( array( 'teams' => 'Teams' ) );

		$this->assertNotWPError( $second );
		$this->assertSame( 'manual', $second['functions'] );
		$this->assertStringContainsString( 'did not load it', $second['notice'] );
		$this->assertStringContainsString( self::LINE, $second['notice'] );
		$this->assertArrayHasKey( 'teams', Categories::declared() );

		foreach ( array( '/inc/pattern-categories.php', '/functions.php', '/style.css' ) as $file ) {
			unlink( $theme . $file );
		}
		rmdir( $theme . '/inc' );
		rmdir( $theme );
	}

	public function test_a_long_label_is_cut_short_and_the_file_stays_the_plugins_own() {
		$this->assertSame( 200, $this->add_over_rest( array( 'label' => 'Pricing' ) )->get_status() );

		$long = $this->add_over_rest(
			array(
				'label' => str_repeat( 'é', 9000 ),
				'name'  => 'long',
			)
		);
		$this->assertSame( 200, $long->get_status() );
		$this->assertSame( str_repeat( 'é', Categories::MAX_LENGTH ), $long->get_data()['category']['label'] );

		// The add after it is the one that used to be refused, for good.
		$this->assertSame( 200, $this->add_over_rest( array( 'label' => 'Team Photos' ) )->get_status() );
		$this->assertSame( array( 'pricing', 'long', 'team-photos' ), array_keys( Categories::declared() ) );
	}

	public function test_a_collection_with_a_very_long_title_does_not_lock_the_file() {
		mkdir( $this->theme . '/patterns' );
		$collection = array_merge( self::COLLECTION, array( 'title' => str_repeat( 'Starter Sections ', 2000 ) ) );

		$this->assertNotWPError( ( new Pattern_Builder_Cloud_Porter() )->import_pbp( $this->package(), 'theme', $collection ) );

		$declared = Categories::declared();
		$this->assertNotWPError( $declared );
		$this->assertLessThanOrEqual( Categories::MAX_LENGTH, mb_strlen( $declared['pbwp-2-starter-sections'] ) );
		$this->assertNotWPError( Categories::add( array( 'next' => 'Next' ) ) );
	}

	public function test_a_file_that_could_not_be_matched_is_not_called_edited() {
		Categories::add( array( 'pricing' => 'Pricing' ) );
		$source = $this->generated();

		$limits = array(
			'pcre.jit'             => ini_get( 'pcre.jit' ),
			'pcre.backtrack_limit' => ini_get( 'pcre.backtrack_limit' ),
		);
		ini_set( 'pcre.jit', '0' );
		ini_set( 'pcre.backtrack_limit', '1' );

		try {
			$read     = Categories::read( $source );
			$declared = Categories::declared();
			$added    = Categories::add( array( 'teams' => 'Teams' ) );
		} finally {
			foreach ( $limits as $setting => $value ) {
				ini_set( $setting, (string) $value );
			}
		}

		$this->assertWPError( $read );
		$this->assertSame( 'pattern_builder_categories_file_unreadable', $read->get_error_code() );
		$this->assertSame( 'pattern_builder_categories_file_unreadable', $declared->get_error_code() );
		$this->assertSame( 'pattern_builder_categories_file_unreadable', $added->get_error_code() );
		$this->assertSame( $source, $this->generated() );

		// With the matcher working again, so does the add.
		$this->assertNotWPError( Categories::add( array( 'teams' => 'Teams' ) ) );
	}

	public function values_that_were_not_their_own_fixed_point() {
		return array(
			'a slug with two separators and no label' => array( array( 'my__cat' => '' ), 'd' ),
			'a slug of separators and a blank label'  => array( array( 'a_-_b' => ' ' ), '' ),
			'a text domain that is a carriage return' => array( array( 'ok' => 'Fine' ), "\r" ),
			'a slug with nothing to say'              => array( array( '_' => '' ), 'd' ),
			'a text domain longer than a line'        => array( array( 'ok' => 'Fine' ), str_repeat( 'd', 9000 ) ),
			'a label that ends where it is cut'       => array( array( 'ok' => str_repeat( 'a', 199 ) . ' b' ), 'd' ),
		);
	}

	/**
	 * @dataProvider values_that_were_not_their_own_fixed_point
	 */
	public function test_what_is_generated_is_always_read_back( $categories, $domain ) {
		$source = Categories::generate( $categories, $domain );
		$read   = Categories::read( $source );

		$this->assertIsArray( $read, $source );
		$this->assertSame( Categories::clean( $categories ), $read['categories'] );
		$this->assertStringNotContainsString( "'  '", $source );
		$this->assertStringNotContainsString( ", '' )", $source );
	}

	public function test_a_label_from_a_slug_is_one_line_of_words() {
		$this->assertSame( array( 'my__cat' => 'My Cat' ), Categories::clean( array( 'my__cat' => '' ) ) );
		$this->assertSame( array( '_' => '_' ), Categories::clean( array( '_' => ' ' ) ) );
	}

	public function test_random_labels_slugs_and_text_domains_are_read_back_and_stay_strings() {
		mt_srand( 10 );
		$alphabet = array( "'", '\\', "\n", "\r", "\0", ' ', '  ', 'a', 'B', '_', '-', '?>', '<?php', '*/', "\xE3", "\x81", "\x5C", '"', '$', '{', ')', ',', '=>', '__(', "\t", "\xC2\x85", 'é', "\xE2\x80\xA8", '0', '%41' );
		$some     = static function ( $most ) use ( $alphabet ) {
			$text = '';
			for ( $length = mt_rand( 0, $most ); $length > 0; $length-- ) {
				$text .= $alphabet[ mt_rand( 0, count( $alphabet ) - 1 ) ];
			}
			return $text;
		};
		$benign   = static function ( $count, $translated ) {
			$categories = array();
			for ( $i = 0; $i < $count; $i++ ) {
				$categories[ 'slug-' . $i ] = 'Label';
			}
			return Categories::generate( $categories, $translated ? 'domain' : '' );
		};
		$shape    = static function ( $php ) {
			$shape = array();
			foreach ( token_get_all( $php, TOKEN_PARSE ) as $token ) {
				if ( ! is_array( $token ) || T_WHITESPACE !== $token[0] ) {
					$shape[] = is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ? 'a string' : ( is_array( $token ) ? $token[1] : $token );
				}
			}
			return $shape;
		};

		for ( $round = 0; $round < 1500; $round++ ) {
			$categories = array();
			for ( $count = mt_rand( 1, 4 ); $count > 0; $count-- ) {
				$categories[ 'x' . $some( 8 ) ] = $some( 12 );
			}
			$domain = mt_rand( 0, 4 ) ? 'd' . $some( 6 ) : $some( 2 );

			$source = Categories::generate( $categories, $domain );
			$read   = Categories::read( $source );
			$clean  = Categories::clean( $categories );

			$this->assertIsArray( $read, 'Refused its own output: ' . bin2hex( serialize( $categories ) ) . ' / ' . bin2hex( $domain ) );
			$this->assertSame( $clean, $read['categories'] );
			$this->assertSame( $clean, Categories::clean( $clean ), 'Cleaning twice changes nothing.' );
			$this->assertSame( $shape( $benign( count( $clean ), '' !== $read['text_domain'] ) ), $shape( $source ) );
		}
	}

	public function test_a_list_of_bare_names_declares_nothing() {
		$this->assertSame( array(), Categories::clean( array( 'Pricing', 'Teams' ) ) );
		$this->assertSame( array(), Categories::clean( array( '0' => 'Zero' ) ) );
		$this->assertSame( array(), Categories::clean( array( array( 'name' => '0', 'label' => 'Zero' ) ) ) );
		$this->assertSame( array(), Categories::clean( array( 'pricing' => array( 'not', 'a', 'label' ) ) ) );
		$this->assertSame( array( 2024 => 'A year' ), Categories::clean( array( '2024' => 'A year' ) ) );

		$added = Categories::add( array( 'Pricing', 'Teams' ) );
		$this->assertNotWPError( $added );
		$this->assertSame( array(), $added['added'] );
		$this->assertNull( $this->generated() );

		$this->assertSame( 400, $this->add_over_rest( array( 'label' => '0' ) )->get_status() );
	}

	public function test_names_the_file_cannot_carry_are_named() {
		$this->assertSame( array( 'Woo Commerce', 'acme/heroes', '0' ), Categories::not_carried( array( 'pricing', 'Woo Commerce', 'acme/heroes', 'woo_commerce', '0', '' ) ) );
		$this->assertSame( array( 'pricing', 'woo_commerce' ), Categories::lacking( array( 'pricing', 'Woo Commerce', 'acme/heroes', 'woo_commerce', '0', 'featured' ) ) );
	}

	public function test_replacing_a_file_leaves_the_old_one_or_the_new_one_and_its_permissions() {
		$file = $this->theme . '/functions.php';
		file_put_contents( $file, "<?php\n// Before.\n" );
		chmod( $file, 0640 );

		$replaced = \TwentyBellows\PatternBuilder\Pattern_Builder_Security::safe_file_replace( $file, "<?php\n// After.\n" );

		clearstatcache();
		$this->assertTrue( $replaced );
		$this->assertSame( "<?php\n// After.\n", file_get_contents( $file ) );
		$this->assertSame( 0640, fileperms( $file ) & 0777 );
		$this->assertSame( array(), glob( $this->theme . '/{,.}*.tmp', GLOB_BRACE ), 'Nothing is left beside it.' );

		// A new file, in a folder that is not there yet.
		$this->assertTrue( \TwentyBellows\PatternBuilder\Pattern_Builder_Security::safe_file_replace( $this->theme . '/inc/new.php', "<?php\n" ) );
		$this->assertSame( "<?php\n", file_get_contents( $this->theme . '/inc/new.php' ) );

		add_filter( 'file_mod_allowed', '__return_false' );
		$refused = \TwentyBellows\PatternBuilder\Pattern_Builder_Security::safe_file_replace( $file, 'never' );
		$this->assertSame( 'pattern_builder_file_mods_disallowed', $refused->get_error_code() );
		$this->assertSame( "<?php\n// After.\n", file_get_contents( $file ) );

		remove_all_filters( 'file_mod_allowed' );
		$outside = \TwentyBellows\PatternBuilder\Pattern_Builder_Security::safe_file_replace( get_template_directory() . '/../outside.php', 'never' );
		$this->assertWPError( $outside );
	}

	public function test_a_folder_that_cannot_take_a_new_file_gets_the_file_written_in_place() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'The superuser can write to a read-only folder, so the rename is never refused.' );
		}

		$file = $this->theme . '/functions.php';
		file_put_contents( $file, "<?php\n// Before.\n" );
		chmod( $this->theme, 0555 );

		try {
			$this->assertTrue( \TwentyBellows\PatternBuilder\Pattern_Builder_Security::safe_file_replace( $file, "<?php\n// After.\n" ) );
			$this->assertSame( "<?php\n// After.\n", file_get_contents( $file ) );
		} finally {
			chmod( $this->theme, 0755 );
		}
	}

	public function test_a_pattern_that_could_not_be_written_leaves_no_category_behind() {
		// A file where the patterns folder has to be: the category can be declared, the pattern cannot be written.
		file_put_contents( $this->theme . '/patterns', 'not a folder' );

		$refused = ( new Pattern_Builder_Abilities() )->execute_create_pattern(
			array(
				'title'         => 'Agent Nowhere',
				'content'       => '<!-- wp:paragraph --><p>No.</p><!-- /wp:paragraph -->',
				'newCategories' => array(
					array(
						'name'  => 'pricing',
						'label' => 'Pricing',
					),
				),
			)
		);

		$this->assertWPError( $refused );
		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
		$this->assertNull( $this->label_of( 'pricing' ) );

		$imported = ( new Pattern_Builder_Cloud_Porter() )->import_pbp( $this->package(), 'theme', self::COLLECTION );
		$this->assertWPError( $imported );
		$this->assertNull( $this->generated() );

		$post  = $this->user_pattern( array( 'Teams' => 'teams' ) );
		$moved = ( new Pattern_File_Store() )->convert_user_pattern_to_theme( $post, Abstract_Pattern::from_post( $post ) );
		$this->assertWPError( $moved );
		$this->assertNull( $this->generated() );
		$this->assertInstanceOf( WP_Post::class, get_post( $post->ID ) );
	}

	public function test_an_agent_is_refused_a_category_name_that_is_not_a_slug_of_its_own() {
		mkdir( $this->theme . '/patterns' );

		foreach ( array( '0', '!!!', '' ) as $name ) {
			$refused = ( new Pattern_Builder_Abilities() )->execute_create_pattern(
				array(
					'title'         => 'Agent Unnamed',
					'content'       => '<!-- wp:paragraph --><p>No.</p><!-- /wp:paragraph -->',
					'newCategories' => array(
						array(
							'name'  => $name,
							'label' => 'Label',
						),
					),
				)
			);

			$this->assertWPError( $refused );
			$this->assertSame( 'pb_category_unusable', $refused->get_error_code() );
		}

		$this->assertSame( array(), glob( $this->theme . '/patterns/*.php' ) );
	}

	public function test_the_write_abilities_declare_what_they_answer_with() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'No Abilities API on this WordPress.' );
		}

		foreach ( array( 'pattern-builder/create-pattern', 'pattern-builder/update-pattern' ) as $name ) {
			$schema = wp_get_ability( $name )->get_output_schema();
			$this->assertSame( 'array', $schema['properties']['addedCategories']['type'] );
		}
	}

	public function test_copy_to_theme_leaves_a_category_the_theme_registers_itself() {
		mkdir( $this->theme . '/patterns' );
		mkdir( $this->theme . '/inc' );
		file_put_contents( $this->theme . '/inc/setup.php', "<?php\nadd_action( 'init', function () {\n\tregister_block_pattern_category(\n\t\t'theme-heroes',\n\t\tarray( 'label' => 'By hand' )\n\t);\n} );\n" );
		register_block_pattern_category( 'theme-heroes', array( 'label' => 'By hand' ) );
		register_block_pattern_category( 'acme-heroes', array( 'label' => 'Acme Heroes' ) );
		register_block_pattern_category( 'Acme/Odd Name', array( 'label' => 'Odd' ) );

		$this->assertSame( array( 'theme-heroes' ), Categories::registered_by_the_theme() );

		$this->register_pattern(
			'acme/hero',
			'<!-- wp:paragraph --><p>Hero</p><!-- /wp:paragraph -->',
			array( 'categories' => array( 'theme-heroes', 'acme-heroes', 'Acme/Odd Name' ) )
		);

		$store  = new Pattern_File_Store();
		$copied = $store->copy_plugin_pattern( $store->find_plugin_pattern( 'acme/hero' ) );

		$this->assertNotWPError( $copied );
		$this->assertSame( array( 'acme-heroes' => 'Acme Heroes' ), Categories::declared() );
		$this->assertSame( array( 'Acme/Odd Name' ), $copied['categoriesLeft'] );
	}

	public function test_the_upgrade_step_does_not_run_on_a_background_request() {
		if ( ! version_compare( '2.3.0', PATTERN_BUILDER_VERSION, '<' ) ) {
			$this->markTestSkipped( 'No earlier 2.x version to upgrade from.' );
		}

		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'Starter Sections' ) );
		update_option( Pattern_Builder_Migration::VERSION_OPTION, '2.3.0' );
		$this->theme_pattern( 'installed-hero', array( 'pbwp-2-starter-sections' ) );

		// The heartbeat is an administrator's request too.
		add_filter( 'wp_doing_ajax', '__return_true' );
		( new Pattern_Builder_Migration() )->maybe_migrate();

		$this->assertNull( $this->generated() );
		$this->assertNull( $this->functions_php() );
		$this->assertSame( '2.3.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );

		remove_all_filters( 'wp_doing_ajax' );
		( new Pattern_Builder_Migration() )->maybe_migrate();

		$this->assertArrayHasKey( 'pbwp-2-starter-sections', Categories::declared() );
		$this->assertSame( PATTERN_BUILDER_VERSION, get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
	}

	public function test_an_upgrade_that_cannot_write_says_the_categories_still_depend_on_the_plugin() {
		if ( ! version_compare( '2.3.0', PATTERN_BUILDER_VERSION, '<' ) ) {
			$this->markTestSkipped( 'No earlier 2.x version to upgrade from.' );
		}

		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'Starter Sections' ) );
		update_option( Pattern_Builder_Migration::VERSION_OPTION, '2.3.0' );
		$this->theme_pattern( 'installed-hero', array( 'pbwp-2-starter-sections' ) );
		add_filter( 'file_mod_allowed', '__return_false' );

		$migration = new Pattern_Builder_Migration();
		$migration->maybe_migrate();

		// Held, like the 1.x upgrade: the version stays, and it is not tried again for a while.
		$this->assertSame( '2.3.0', get_option( Pattern_Builder_Migration::VERSION_OPTION ) );
		$this->assertNotFalse( get_transient( Pattern_Builder_Migration::RETRY_TRANSIENT ) );

		ob_start();
		$migration->render_report_notice();
		$notice = ob_get_clean();

		$this->assertStringContainsString( 'Starter Sections (pbwp-2-starter-sections)', $notice );
		$this->assertStringContainsString( 'would go if the plugin were deactivated', $notice );
		$this->assertStringContainsString( 'does not allow file changes', $notice );

		// Once the theme can be written, and the wait is over, it finishes and says no more.
		remove_all_filters( 'file_mod_allowed' );
		$migration->maybe_migrate();
		$this->assertNull( $this->generated(), 'Not within minutes of being refused.' );

		delete_transient( Pattern_Builder_Migration::RETRY_TRANSIENT );
		$migration->maybe_migrate();

		$this->assertArrayHasKey( 'pbwp-2-starter-sections', Categories::declared() );
		$this->assertSame( PATTERN_BUILDER_VERSION, get_option( Pattern_Builder_Migration::VERSION_OPTION ) );

		ob_start();
		$migration->render_report_notice();
		$this->assertStringNotContainsString( 'Starter Sections', ob_get_clean() );
	}

	public function test_an_upgrade_leaves_a_category_the_theme_registers_by_hand() {
		update_option( Pattern_Builder_Cloud::OPTION_COLLECTION_CATEGORIES, array( 'pbwp-2-starter-sections' => 'Starter Sections' ) );
		$this->theme_pattern( 'installed-hero', array( 'pbwp-2-starter-sections' ) );
		register_block_pattern_category( 'pbwp-2-starter-sections', array( 'label' => 'By hand' ) );

		$this->assertNull( Pattern_Builder_Cloud::move_collection_categories_into_theme() );
		$this->assertNull( $this->generated() );
	}
}
