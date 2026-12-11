/**
 * WordPress dependencies
 */
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { EditorSidePanel } from './components/EditorSidePanel';
import { CreateThemePatternMenu } from './components/CreateThemePatternMenuItem';
import { PatternPanelAdditionsPlugin } from './components/PatternPanelAdditions';
import { PatternSaveMonitor } from './utils/patternSaveMonitor';
import { SaveToThemeMonitor } from './components/SaveToThemeMonitor';
import { ConversionListener } from './utils/conversionBroadcast';
import { registerEditPatternToolbarButton } from './components/EditPatternToolbarButton';
import { registerPatternPostContent } from './components/PatternPostContent';
import { registerPatternBlockSettings } from './components/PatternBlockSettings';
import { registerOverrideChangeGuard } from './utils/overrideChangeGuard';

registerEditPatternToolbarButton();
registerPatternPostContent();
registerPatternBlockSettings();
registerOverrideChangeGuard();

registerPlugin( 'pattern-builder-editor-side-panel', {
	render: EditorSidePanel,
} );

registerPlugin( 'pattern-builder-create-theme-pattern', {
	render: CreateThemePatternMenu,
} );

registerPlugin( 'pattern-builder-pattern-panel-additions', {
	render: PatternPanelAdditionsPlugin,
} );

registerPlugin( 'pattern-builder-save-monitor', {
	render: PatternSaveMonitor,
} );

registerPlugin( 'pattern-builder-save-to-theme', {
	render: SaveToThemeMonitor,
} );

registerPlugin( 'pattern-builder-conversion-listener', {
	render: ConversionListener,
} );
