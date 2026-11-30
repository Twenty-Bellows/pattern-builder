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
  fixtures/simple-theme/   the theme the sites run, before a test touches it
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
6.9. Both pin PHP 8.3, which is what the suite has been run on.

**With Docker**, which is what the pull request workflow uses:

```
npx wp-env start --config tests/e2e/wp-env/7.2.json
npm run test:e2e

npx wp-env start --config tests/e2e/wp-env/6.8.json
WP_BASE_URL=http://localhost:8680 npm run test:e2e
```

Run wp-env from the repository root: the paths in those files are relative to
the directory it is started in, not to the file. It keeps an environment per
configuration file, so both run side by side and neither touches the
development site `.wp-env.json` describes. `stop` and `destroy` take the same
`--config`.

**Without Docker**, `bin/sqlite-site.sh` builds the site on SQLite and serves
it with PHP's own server. It reads `core`, `plugins` and the `config` constants
from the same file, and a reset sets the permalinks on both, so what the two
kinds of site share is written once. They still differ where they must: SQLite
and PHP's server on one side, MySQL and Apache on the other, and the PHP that
happens to be on the machine rather than the pinned one.

```
bin/sqlite-site.sh 7.2 8720            # prints where the site went
<site>/serve.sh &                      # http://localhost:8720, admin / password
WP_BASE_URL=http://localhost:8720 npm run test:e2e
```

A third argument puts the site somewhere other than the temporary directory.

**The directory is rebuilt from scratch: everything in it is deleted first.**
So the script takes only a directory that does not exist yet, an empty one, or
one it built before — which it knows by the `.pattern-builder-site` file it
leaves there. It refuses anything else, and any directory that holds this
checkout or the home directory. A site built some other way has to be removed
by hand before its directory can be reused.

The script keeps its downloads in `~/.cache/pattern-builder-sites`, and also
writes a `run-phpunit.sh` that runs the PHP suite against that WordPress.
`npm run build` first, either way: the site runs the plugin from this checkout.

On a machine whose Chromium was not installed by this Playwright, set
`PB_E2E_CHROMIUM` to the executable.

## What a test site is

A test site carries `tests/e2e/mu-plugins/pattern-builder-e2e.php` as a must-use
plugin, and the suite will not start against a site without it. The helper does
nothing at all unless the site is `local` and its configuration defines
`PATTERN_BUILDER_E2E` true, which both kinds of site get from the `config` of
their wp-env file. There it adds a REST namespace, `pattern-builder-e2e/v1`,
open to administrators only, that lets the tests:

- ask which WordPress the site runs;
- read a file of the active theme, or list them all;
- write a pattern, a template, a template part, `theme.json` or a file of
  `styles/` into the site's copy of the theme, as someone editing the theme's
  files would;
- list the posts of a type, which is how a test finds that no template was left
  in the database;
- read the PHP debug log;
- have a pattern registered that is not the theme's, as a plugin would;
- have the site refuse to change the theme's files, in either of the two ways a
  host does: allowing no file changes, as `DISALLOW_FILE_MODS` does, or taking
  write permission away from the theme's copy, which a site whose PHP runs as
  root writes regardless, so a test of it skips there;
- connect the test user to a stand-in for patternbuilderwp.com, which the site
  answers for itself: an account with an empty Personal collection and an empty
  directory. The plugin's requests to the service are answered before they
  leave, so nothing does;
- **reset** the site.

It also registers one custom field for posts, `pattern_builder_e2e_subtitle`,
labelled Subtitle: a stock site has none the editor offers, and a test of
connecting a block's attribute needs one to choose.

**The theme is a copy.** The fixture, `tests/e2e/fixtures/simple-theme`, is
mounted (wp-env) or linked (SQLite) at `wp-content/e2e-fixtures/`, outside the
themes directory. A reset deletes `wp-content/themes/simple-theme` and copies
the fixture over it. So a test that saves a theme pattern writes into the site,
never into the working tree, and the next test starts from the fixture again.

The fixture has an index and a page template and a header and a footer part.
The page template places an unsynced pattern, a synced one and one that nests
others; the header places a pattern that holds the theme's images, and a
Navigation block.

**Add fixture files there** — a pattern, a template, a template part a spec
needs to find in the theme. The directory is tracked, and it is not
`dev-assets/themes`, which is gitignored and is where the development site
writes. A file added to the fixture changes what every spec sees, so a spec
that counts the theme's patterns has to be moved with it.

**A file only one spec needs** stays out of the fixture theme and is written
into the site by the spec, with the `site` fixture's `writeThemeFile()`; the
next reset removes it. `tests/e2e/fixtures/save-to-theme-patterns` holds twelve patterns that way,
each shaped like one a theme ships and holding something the editor rewrites as
it shows it. "A pattern nobody touched", in
`tests/e2e/specs/save-to-theme.spec.js`, saves a template part around each and
finds every reference still there. With `PATTERN_BUILDER_CAPTURE` naming a
file, that test also writes down what the editor sent for each pattern, which
is how `tests/php/fixtures/save-to-theme/survivors-7.2.json` and
`survivors-6.8.json` are made again after a WordPress release changes what the
editor does:

```
PATTERN_BUILDER_CAPTURE=$(pwd)/tests/php/fixtures/save-to-theme/survivors-7.2.json \
  npm run test:e2e -- specs/save-to-theme -g "nobody touched"
```

**A reset** leaves:

- the theme a fresh copy of the fixture, active, with no theme mods;
- no posts of any type, which takes pages, user patterns, global styles,
  template and template part customizations, font families and navigation
  menus with it;
- no terms, no uploaded files, and no user but the first;
- `/%postname%/` permalinks;
- none of the plugin's options, transients or user meta, except that the
  telemetry question is answered with no;
- the editor's welcome guides off, and an empty debug log.

It does not touch any other option. A test that changes one — the site title,
the front page setting — puts it back itself.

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
		await patternBuilder.select( 'Theme Synced Pattern' );
		await patternBuilder.action( 'Duplicate' );
		// …
		expect( await site.themeFiles() ).toContain( 'patterns/copy.php' );
		expect( await site.debugLog() ).toBe( '' );
	} );
} );
```

**Every test starts from a reset site**, without asking for it. The fixtures:

| Fixture | Gives |
|---|---|
| `patternBuilder` | `visit()` opens Appearance → Pattern Builder. `tile( title )` is a pattern's tile, by its whole title. `select( title )` selects it, `details` is the sidebar that fills, and `action( name )` presses Duplicate, Delete or another of its actions. `editFromBrowser( title )` opens a theme pattern the way a person does; `edit( id )` opens one directly, and `edit( postId, { user: true } )` a user pattern. `canvas` is the editor's canvas, `save()` saves and waits for the notice, and `pressSave()` presses Save without waiting, for a save that asks something first, with `waitForSaved()` for when it has been answered. `settings` is the editor's settings sidebar and `settingsPanels` the panels in it; `openSettingsPanel( title )` shows the pattern's tab and opens one, and `selectBlock( name )` selects a block and shows its tab. `visitSiteEditorPatterns()` opens the Site Editor's Patterns list on either version; `siteEditorPatterns` is that list and `siteEditorPatternActions` the Actions button of each pattern in it. On 7.2, `siteEditorPattern( title )` is one pattern's cell, `openSiteEditorPatternActions( title )` opens its Actions menu and returns it, and `siteEditorPatternAction( title, name )` chooses an action from it; `setSiteEditorPatternsLayout( 'Table' )` lays the list out as a table, where `siteEditorPatternRow( title )` is a pattern's row. `snackbar( text )` is the notice a person sees with that text. |
| `site` | `wpVersion`, `isWordPress( range )`, `reset()`, `themeFile( path )`, `writeThemeFile( path, content )`, which puts a pattern, a part, a template, `theme.json` or a file of `styles/` into the site's copy of the theme until the next reset, `themeFiles()`, `posts( type )`, `setSaveToTheme( enabled )`, `debugLog()`. `registerPluginPattern()` has the site carry a pattern that is not the theme's, `e2e-plugin/banner`, titled Plugin Banner, until the next reset; `registerPluginPattern( { inserter: false } )` has the plugin keep it out of the inserter. `blockThemeWrites( 'file-mods' )` has the site allow no file changes, and `blockThemeWrites( 'read-only' )` makes the theme's copy read-only, until the next reset; `runsAsRoot` says whether the second can stop anything. `connectCloudAccount()` connects the test user to the stand-in service, until the next reset. |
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
  `requestUtils` in the test itself. Nothing a reset covers carries over, and
  the list above is what it covers.
- The Site Editor is not the same screen on 6.8 and 7.2. Its Patterns list is
  a grid of cells on 7.2 and plain items on 6.8, in regions with different
  names; the helpers find what both have, and a test that needs the grid says
  `skipUnlessWordPress( '>= 7.2' )`.

**The suite runs with one worker, and has to.** There is one site, with one
theme directory and one database, and every test resets them. `--workers=2`
would have one test's reset delete the file another is reading.

### Known noise

- The fixture's Localization Test Pattern holds one block the editor reports as
  invalid.
- Recording a trace makes Chromium log an error for every tile on the browse
  screen: "Blocked script execution in '…pattern_builder_tile=…' because the
  document's frame is sandboxed". A trace with snapshots evaluates a script in
  each frame at every action, and a tile is a sandboxed frame that runs none.
  The tile's own document holds no script. The pull request workflow records a
  trace on every run and a local run does not, so `--trace on` is how to see
  locally what the workflow sees. `browserErrors` leaves these out
  (`tests/e2e/support/browser-errors.js`), and because a script in a tile would be
  reported in the same words, the documents are checked directly instead: "a
  tile carries nothing a browser would run", in `tests/e2e/specs/browse-screen.spec.js`.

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
PHP suite, on a site `bin/sqlite-site.sh` builds; and the browser tests on each
of the two wp-env sites. The PHP suite runs on WordPress 7.2 and on 6.8, as
the browser tests do.
