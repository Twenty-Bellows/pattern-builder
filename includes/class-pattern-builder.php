<?php

namespace TwentyBellows\PatternBuilder;

require_once __DIR__ . '/class-pattern-builder-security.php';
require_once __DIR__ . '/class-pattern-builder-abstract-pattern.php';
require_once __DIR__ . '/class-pattern-builder-localization.php';
require_once __DIR__ . '/class-pattern-file-store.php';
require_once __DIR__ . '/class-pattern-builder-references.php';
require_once __DIR__ . '/class-inner-html-processor.php';
require_once __DIR__ . '/class-block-markup.php';
require_once __DIR__ . '/class-pattern-resolver.php';
require_once __DIR__ . '/class-pattern-block.php';
require_once __DIR__ . '/class-synced-patterns.php';
require_once __DIR__ . '/class-editor-support.php';
require_once __DIR__ . '/class-pattern-builder-rest-patterns-controller.php';
require_once __DIR__ . '/class-pattern-builder-entity.php';
require_once __DIR__ . '/class-pattern-builder-api.php';
require_once __DIR__ . '/class-pattern-builder-acf.php';
require_once __DIR__ . '/class-pattern-builder-admin.php';
require_once __DIR__ . '/class-pattern-builder-editor.php';
require_once __DIR__ . '/class-pattern-builder-site-editor.php';
require_once __DIR__ . '/class-pattern-builder-migration.php';
require_once __DIR__ . '/class-pattern-builder-cloud.php';
require_once __DIR__ . '/class-pattern-builder-functions-file.php';
require_once __DIR__ . '/class-pattern-builder-theme-categories.php';
require_once __DIR__ . '/class-pattern-builder-json-text.php';
require_once __DIR__ . '/class-pattern-builder-theme-json-files.php';
require_once __DIR__ . '/class-pattern-builder-theme-json.php';
require_once __DIR__ . '/class-pattern-builder-template-store.php';
require_once __DIR__ . '/class-pattern-builder-save-to-theme.php';
require_once __DIR__ . '/class-pattern-builder-global-styles-checks.php';
require_once __DIR__ . '/class-pattern-builder-styles-to-theme.php';
require_once __DIR__ . '/class-pattern-builder-fonts-to-theme.php';
require_once __DIR__ . '/class-safe-css.php';
require_once __DIR__ . '/class-pattern-builder-theme-styles.php';
require_once __DIR__ . '/class-pattern-builder-block-style-variations.php';
require_once __DIR__ . '/class-pattern-builder-markup-checks.php';
require_once __DIR__ . '/class-pattern-builder-composition-checks.php';
require_once __DIR__ . '/class-pattern-builder-template-checks.php';
require_once __DIR__ . '/class-pattern-builder-site-data.php';
require_once __DIR__ . '/class-pattern-builder-cloud-tokens.php';
require_once __DIR__ . '/class-pattern-builder-cloud-porter.php';
require_once __DIR__ . '/class-pattern-builder-cloud-controller.php';
require_once __DIR__ . '/class-pattern-builder-cloud-abilities.php';
require_once __DIR__ . '/class-pattern-builder-assets.php';
require_once __DIR__ . '/class-pattern-builder-preview.php';
require_once __DIR__ . '/class-pattern-builder-fonts.php';
require_once __DIR__ . '/class-pattern-builder-telemetry.php';
require_once __DIR__ . '/class-pattern-builder-usage.php';
require_once __DIR__ . '/class-pattern-builder-page-blocks.php';
require_once __DIR__ . '/class-pattern-builder-abilities.php';
require_once __DIR__ . '/class-pattern-builder-template-abilities.php';
require_once __DIR__ . '/class-pattern-builder-mcp.php';

/**
 * Main class for managing the Pattern Builder plugin.
 */
class Pattern_Builder {
	/**
	 * Singleton instance.
	 *
	 * @var Pattern_Builder|null
	 */
	private static ?Pattern_Builder $instance = null;

	/**
	 * Constructor to initialize the Pattern Builder components.
	 */
	private function __construct() {
		( new Pattern_Block() )->register();
		( new Editor_Support( PATTERN_BUILDER_FILE ) )->register();
		add_action( 'switch_theme', array( Synced_Patterns::class, 'flush' ) );

		new Pattern_Builder_Entity();
		new Pattern_Builder_API();
		new Pattern_Builder_ACF();
		new Pattern_Builder_Admin();
		new Pattern_Builder_Editor();
		new Pattern_Builder_Site_Editor();
		new Pattern_Builder_Migration();
		Pattern_Builder_Cloud::register();
		new Pattern_Builder_Cloud_Controller();
		new Pattern_Builder_Assets();
		new Pattern_Builder_Preview();
		new Pattern_Builder_Telemetry();
		new Pattern_Builder_Abilities();
		new Pattern_Builder_Cloud_Abilities();
		new Pattern_Builder_Template_Abilities();
		new Pattern_Builder_Save_To_Theme();
		new Pattern_Builder_Mcp();
	}

	/**
	 * Retrieves the single instance of the class.
	 *
	 * @return Pattern_Builder
	 */
	public static function get_instance(): Pattern_Builder {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}
}
