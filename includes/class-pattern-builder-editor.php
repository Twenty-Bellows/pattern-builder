<?php

namespace TwentyBellows\PatternBuilder;

class Pattern_Builder_Editor {
	/**
	 * Constructor to initialize editor hooks.
	 */
	public function __construct() {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
	}

	/**
	 * Enqueues assets for the block editor.
	 */
	public function enqueue_block_editor_assets(): void {
		$asset_path = plugin_dir_path( __FILE__ ) . '../build/PatternBuilder_EditorTools.asset.php';

		if ( ! file_exists( $asset_path ) ) {
			return;
		}

		$asset_file = include $asset_path;

		wp_enqueue_script(
			'pattern-builder',
			plugins_url( '../build/PatternBuilder_EditorTools.js', __FILE__ ),
			$asset_file['dependencies'],
			$asset_file['version'],
			true
		);

		wp_set_script_translations( 'pattern-builder', 'pattern-builder' );

		wp_add_inline_script(
			'pattern-builder',
			sprintf(
				'window.patternBuilderSettings = %s;',
				wp_json_encode(
					array(
						'adminEditorUrl'    => admin_url( 'themes.php?page=pattern-builder' ),
						'themeWrite'        => Pattern_Builder_Security::theme_write_status(),
						'saveToTheme'       => Pattern_Builder_Save_To_Theme::client_state(),
						'canEditTheme'      => current_user_can( 'edit_theme_options' ),
						// Since 6.9 core marks a lone block made into an unsynced pattern as that pattern's.
						'marksUnsynced'     => version_compare( Pattern_Builder_Cloud_Porter::wordpress_version(), '6.9', '>=' ),
						'categoriesNote'    => Pattern_Builder_Theme_Categories::unloaded_notice(),
						'settingsInSidebar' => Pattern_Builder_Site_Editor::shows_pattern_settings(),
						'siteUrl'           => home_url( '/' ),
					)
				)
			),
			'before'
		);

		$css_path = plugin_dir_path( __FILE__ ) . '../build/PatternBuilder_EditorTools.css';

		if ( file_exists( $css_path ) ) {
			wp_enqueue_style(
				'pattern-builder-editor-style',
				plugins_url( '../build/PatternBuilder_EditorTools.css', __FILE__ ),
				array(),
				$asset_file['version']
			);
		}
	}
}
