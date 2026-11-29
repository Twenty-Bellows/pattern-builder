# Browser tests

Playwright drives a real WordPress with the plugin active. The suite lives in
`tests/e2e/` and runs with `npm run test:e2e`, against whichever site
`WP_BASE_URL` names. It needs Node 20 or newer, which is what the installed
Playwright asks for.

```
tests/e2e/
  playwright.config.js     one Chromium project, one worker
  specs/                   the tests: one file per feature, *.spec.js
  support/index.js         what a spec imports
  support/site.js          the site under test: version, reset, theme files
  support/pattern-builder.js   the plugin's screens
  support/global-setup.js  logs in once, refuses a site that is not a test site
  mu-plugins/              the helper the test sites carry
  wp-env/7.2.json          the two sites, as wp-env configurations
  wp-env/6.8.json
  cloud-roundtrip.php      not part of this suite: the manual cloud check
```

## The two sites

The suite runs on WordPress 7.2 and on 6.8, the oldest release the plugin
supports. Each has a wp-env configuration in `tests/e2e/wp-env/`, and **the
`core` line of that file is the one place its WordPress is named**. 7.2 points
at a release candidate until the final release is out; moving to it is that one
line.

The two files differ in three things: `core`, `port` (8720 and 8680), and
`plugins` — MCP Adapter is on the 7.2 site only, because it requires WordPress
6.9 and a `wp plugin activate` on 6.8 is refused.

**With Docker**, which is what the pull request workflow uses:

```
npx wp-env start --config tests/e2e/wp-env/7.2.json
npm run test:e2e

npx wp-env start --config tests/e2e/wp-env/6.8.json
WP_BASE_URL=http://localhost:8680 npm run test:e2e
```

wp-env keeps an environment per configuration file, so both run side by side
and neither touches the development site `.wp-env.json` describes. `stop` and
`destroy` take the same `--config`.

**Without Docker**, `bin/sqlite-site.sh` builds the same site on SQLite and
serves it with PHP's own server. It reads `core` and `plugins` from the same
file, so the two kinds of site cannot drift apart:

```
bin/sqlite-site.sh 7.2 8720            # prints where the site went
<site>/serve.sh &                      # http://localhost:8720, admin / password
WP_BASE_URL=http://localhost:8720 npm run test:e2e
```

A third argument puts the site somewhere other than the temporary directory.
The script rebuilds from scratch each time, keeps its downloads in
`~/.cache/pattern-builder-sites`, and also writes a `run-phpunit.sh` that runs
the PHP suite against that WordPress. `npm run build` first, either way: the
site runs the plugin from this checkout.

On a machine whose Chromium was not installed by this Playwright, set
`PB_E2E_CHROMIUM` to the executable.

## What a test site is

A test site carries `tests/e2e/mu-plugins/pattern-builder-e2e.php` as a must-use
plugin, and the suite will not start against a site without it. The helper adds
a REST namespace, `pattern-builder-e2e/v1`, open to administrators only, that
lets the tests:

- ask which WordPress the site runs;
- read a file of the active theme, or list them all;
- read the PHP debug log;
- **reset** the site.

**The theme is a copy.** The fixture, `dev-assets/themes/simple-theme`, is
mounted (wp-env) or linked (SQLite) at `wp-content/e2e-fixtures/`, outside the
themes directory. A reset deletes `wp-content/themes/simple-theme` and copies
the fixture over it. So a test that saves a theme pattern writes into the site,
never into the working tree, and the next test starts from the fixture again.

A reset also deletes every post of every type, the pattern categories, the
plugin's options, transients and user meta, sets the editor's welcome guides
off, answers the telemetry question with no, and empties the debug log.

Reads go through the site rather than the file system because under wp-env the
theme copy is inside a container. The same test passes on both kinds of site
without knowing which it is on.

## Writing a spec

Add `tests/e2e/specs/<feature>.spec.js`:

```js
const { test, expect, skipUnlessWordPress } = require( '../support' );

test.describe( 'Duplicating a theme pattern', () => {
	skipUnlessWordPress( '>= 7.2' );

	test( 'writes a second file', async ( { patternBuilder, site } ) => {
		await patternBuilder.visit();
		await patternBuilder.tile( 'Theme Synced Pattern' ).click();
		// …
		expect( await site.themeFiles() ).toContain( 'patterns/copy.php' );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
```

**Every test starts from a reset site**, without asking for it. The fixtures:

| Fixture | Gives |
|---|---|
| `patternBuilder` | `visit()` opens Appearance → Pattern Builder. `tile( title )` is a pattern's tile. `editFromBrowser( title )` opens a theme pattern the way a person does; `edit( id )` opens one directly, and `edit( postId, { user: true } )` a user pattern. `canvas` is the editor's canvas, `save()` saves and waits for the notice. `visitSiteEditorPatterns()` opens the Site Editor's Patterns list, and `siteEditorPatterns` is that list. |
| `site` | `wpVersion`, `isWordPress( range )`, `reset()`, `themeFile( path )`, `themeFiles()`, `debugLog()`. |
| `browserErrors` | The console errors and uncaught exceptions the page has raised so far. Ask for it in a test that asserts there were none. |
| `page`, `admin`, `editor`, `pageUtils`, `requestUtils` | From `@wordpress/e2e-test-utils-playwright`, unchanged: visiting an admin page, inserting a block, an authenticated REST request and the rest. |

**`skipUnlessWordPress( range )`** skips the tests of its `describe` — or of the
whole file, called at the top — on a site outside the range: `'7.2'`,
`'>= 7.2'`, `'< 7.2'`. A release candidate and a point release count as their
branch. The site is asked for its version; there is no variable to forget, and
a skipped test is reported as skipped rather than passed.

Three habits keep the suite solid:

- Wait for what the person would see, never for a length of time or for the
  network to go quiet. The editor never goes quiet.
- Find things by role and name, as `patternBuilder` does. A class name is a
  last resort.
- State a test needs — a user pattern, a page — is created through
  `requestUtils` in the test itself. Nothing carries over.

`browserErrors` is not asserted empty everywhere, because the editor is not
clean today: opening a theme pattern logs a 404 for an `autosaves` route the
`pb_pattern` entity does not have.

## Running

```
npm run test:e2e                              # everything
npm run test:e2e -- specs/browse-screen       # one file
npm run test:e2e -- -g "saves the edit"       # by title
npm run test:e2e -- --headed --trace on       # watch it, and keep a trace
```

Traces are off locally. In the workflow a failed test is retried once and
keeps its trace and a screenshot, which the job uploads with the HTML report.
Everything the suite writes goes under `artifacts/`, which is gitignored and
outside every linter and the ship set.

## On pull requests

`.github/workflows/tests.yml` runs on every pull request, whatever branch it
targets, in three jobs: the four pre-push checks and `npm run test:unit`; the
PHP suite on WordPress 7.2, on a site `bin/sqlite-site.sh` builds; and the
browser tests on each of the two wp-env sites.
