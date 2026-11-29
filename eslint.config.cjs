/**
 * ESLint configuration.
 *
 * Everything comes from @wordpress/scripts; this file carves out what that
 * configuration has no way to know about.
 *
 * It also carves out four directories that sit in the working folder without
 * being this repository's code. Three are gitignored: `svn/`, the wp.org
 * working copy the ship scripts check out; `dev-assets/themes/`, the WordPress
 * themes wp-env is pointed at; and `artifacts/`, where the browser tests leave
 * their report and traces. The fourth, `.claude/worktrees/`, is where an
 * agent's worktree lands. Linting them reports core's code and this plugin's
 * own shipped history back at it, and fails the pre-push check for anyone who
 * has run wp-env or shipped a release. PHPCS excludes the same four; this is
 * that list for JavaScript.
 *
 * `src/runtime/` is copied from synced-patterns-for-themes and has to stay
 * logic-identical to it, so that deactivating this plugin hands rendering back
 * to the companion with no change in behaviour. Two rules that arrived with
 * ESLint 9 disagree with how that upstream is written — it documents React
 * return types as `{JSX.Element}` and names the error it does not use in a
 * couple of catch blocks. Neither is a defect worth introducing drift over, so
 * they are turned off there and nowhere else. Anything that is genuinely ours
 * is held to the full set.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	{ ignores: [ 'svn/**', 'dev-assets/**', '.claude/**', 'artifacts/**' ] },
	...defaultConfig,
	{
		/*
		 * The author-facing validators are command line tools whose entire
		 * output is what they print, so the console is the interface rather
		 * than a debugging leftover.
		 */
		files: [ 'guides/pattern-author/scripts/**/*.mjs' ],
		rules: { 'no-console': 'off' },
	},
	{
		files: [ 'src/runtime/**/*.js' ],
		rules: {
			'jsdoc/no-undefined-types': 'off',
			/*
			 * ESLint 9 changed the default of `caughtErrors` from `none` to
			 * `all`, which is what flags the unused bindings upstream has.
			 * WordPress's own options are kept alongside it, so the rule stays
			 * as strict as everywhere else in every other respect.
			 */
			'no-unused-vars': [
				'error',
				{ ignoreRestSiblings: true, caughtErrors: 'none' },
			],
		},
	},
];
