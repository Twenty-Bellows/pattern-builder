/**
 * Playwright configuration for the browser tests.
 *
 * The site under test is whatever `WP_BASE_URL` names: a wp-env started from
 * one of `tests/e2e/wp-env/*.json`, or a site built by `bin/sqlite-site.sh`.
 * Which WordPress it runs is asked of the site, never configured here.
 */
const path = require( 'path' );
const { defineConfig, devices } = require( '@playwright/test' );

const artifacts = path.resolve( __dirname, '../../artifacts' );

// Read by @wordpress/e2e-test-utils-playwright, which keeps the login here.
process.env.STORAGE_STATE_PATH ??= path.join(
	artifacts,
	'storage-states/admin.json'
);
process.env.WP_BASE_URL ??= 'http://localhost:8720';

const inCI = !! process.env.CI;

module.exports = defineConfig( {
	testDir: './specs',
	outputDir: path.join( artifacts, 'test-results' ),
	globalSetup: require.resolve( './support/global-setup.js' ),
	// One site, one theme directory and one database: the tests take turns.
	workers: 1,
	fullyParallel: false,
	forbidOnly: inCI,
	retries: inCI ? 1 : 0,
	timeout: 60_000,
	reportSlowTests: null,
	reporter: inCI
		? [
				[ 'github' ],
				[ 'list' ],
				[
					'html',
					{
						open: 'never',
						outputFolder: path.join(
							artifacts,
							'playwright-report'
						),
					},
				],
		  ]
		: [ [ 'list' ] ],
	use: {
		baseURL: process.env.WP_BASE_URL,
		storageState: process.env.STORAGE_STATE_PATH,
		viewport: { width: 1280, height: 900 },
		locale: 'en-US',
		contextOptions: { reducedMotion: 'reduce' },
		actionTimeout: 10_000,
		trace: inCI ? 'retain-on-failure' : 'off',
		screenshot: 'only-on-failure',
		video: 'off',
	},
	projects: [
		{
			name: 'chromium',
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 1280, height: 900 },
				// For a machine whose installed Chromium is not the one this
				// Playwright would download.
				launchOptions: process.env.PB_E2E_CHROMIUM
					? { executablePath: process.env.PB_E2E_CHROMIUM }
					: {},
			},
		},
	],
} );
