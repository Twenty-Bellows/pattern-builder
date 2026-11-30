# CLAUDE.md

Guidance for Claude Code and other AI coding agents working in this repository.

## What this is

**Pattern Builder** is a WordPress plugin by [Twenty Bellows](https://twentybellows.com)
for creating, editing and organizing block patterns in the admin. It unifies
theme patterns (PHP files) and user patterns (`wp_block` posts) in one UI,
browses the read-only ones a plugin registers beside them — copying one into the
theme with the patterns it places — and connects to
[patternbuilderwp.com](https://patternbuilderwp.com) for sharing them. Through
its abilities, an agent can also read and write the theme's templates and
template parts, and while its switch is on the Site Editor's own Save writes
them to the theme's files.

- **Requires:** WordPress 6.8+, PHP 7.4+ · **License:** GPL-2.0-or-later
- **Issues:** https://github.com/twenty-bellows/pattern-builder/issues

## Where the detail lives

Read these before changing the areas they cover. They describe how the system
works **now**; a change that makes one wrong is not finished until that document
is right.

| Document | Covers |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | The shape of the plugin: the rowless `pb_pattern` entity, the file store, creating a theme pattern, what a theme write removes, editing surfaces, the browse grid and its tiles, the Site Editor's Patterns list on WordPress 7.2, previews and lab themes, the vendored runtime, the webpack bundles and script modules, the 1.x migration. |
| [`docs/abilities.md`](docs/abilities.md) | The agent interface: the 37 abilities, how annotations pick the HTTP method, the markup checks, templates and template parts, the validator, the authoring guides, media and fonts. |
| [`docs/cloud.md`](docs/cloud.md) | patternbuilderwp.com: connecting, the proxy, the `pbp/1` porter, what travels with a pattern, `Safe_Css`, accounts and telemetry. |
| [`docs/collections.md`](docs/collections.md) | Collections as the plugin sees them. |
| [`docs/dependencies.md`](docs/dependencies.md) | Dependency trees and attribution. |
| [`docs/browser-tests.md`](docs/browser-tests.md) | The browser tests: the two sites, the helper that resets them, the fixtures a spec starts from, the pull request workflow. |

The service side lives in the
[patternbuilderwp.com repository](https://github.com/Twenty-Bellows/patternbuilderwp.com),
whose `docs/decisions.md` is the decision log both repositories reference.

## Development

Node 18+, PHP 7.4+ with Composer, Docker for `wp-env` and the PHP tests.

| Command | Does |
|---|---|
| `npm run build` / `npm run watch` | Production build / dev build with hot reload. |
| `npm run format` / `npm run lint:js` / `npm run lint:css` | JavaScript and style formatting and linting. |
| `composer format` / `composer lint` | PHP formatting and linting (PHPCS, WordPress Coding Standards). |
| `npm run test:unit` | JavaScript unit tests (no Docker). |
| `npm run test:php` | PHP tests in wp-env (**Docker**). |
| `npm run test:e2e` | Browser tests, against the site `WP_BASE_URL` names (Node 20+). |
| `bin/sqlite-site.sh 7.2 8720` | Build a WordPress on SQLite for the browser tests and the PHP suite (no Docker). Deletes and rebuilds its directory. |
| `npm run start` / `npm run stop` / `npm run clean` | wp-env lifecycle. |
| `npm run plugin-test` | Build, zip and open in WP Playground. |
| `npm run version-bump` | Bump the patch version everywhere it is tracked; `npm run version-bump -- 2.2.0` sets one outright. |

**A pre-push check** runs `lint:js`, `lint:css`, `check:docs` and PHPCS —
together about eleven seconds, and all four are clean. It lives in `.githooks/`,
and `npm install` points git at it through `prepare`
(`scripts/install-hooks.mjs`), so a clone picks it up without anyone being told
it exists. `git push --no-verify` skips it on the occasions when that is the
right trade. Each toolchain is looked for separately, so a checkout that
installed only one of the two still gets that half rather than being waved past
both.

**A PHP test that writes a theme pattern must point the theme somewhere it owns
first** — `use_a_writable_theme()` in the abilities tests, or the filtered temp
directory the others set up. Left alone, `update_theme_pattern()` writes into
the PHPUnit suite's own `default` fixture theme, which is the `template` for
every test: the files survive `npm run clean`, and from then on every test that
counts theme patterns sees two it did not create. It fails somewhere else, in a
directory nobody thinks to look in, and stashing the test that wrote them does
not undo it.

**No Docker?** `bin/sqlite-site.sh <7.2|6.8> <port> [directory]` builds a
WordPress on SQLite with this checkout as its plugin, and prints where it put
it. That directory's `run-phpunit.sh` runs the PHP suite host-native, and
`serve.sh` serves the site for the browser tests. The directory is deleted and
rebuilt each time, so the script takes only a new one, an empty one, or one it
built before. Run one WordPress's suite at a time from a checkout: two runs
share the fixture themes of the WordPress test library and, in the same
temporary directory, the themes the tests build, and each fails on what the
other wrote.

Everything passes there except, on a host without a media pipeline,
`test_convert_theme_image_pattern_exports_assets`. `Test_Mcp` skips unless the
MCP Adapter plugin is in that WordPress's plugins directory; wp-env installs a
pinned release, and so must a `.wp-env.override.json` that lists its own
`plugins`, since that list replaces the base one.

**The PHP suite passes on every WordPress from 6.8**, and a test of something
an older core lacks skips there with the reason: the Abilities API and
everything registered with it before 6.9, block states in theme.json before
7.0. A `wp-tests-config.php` has to define `WP_DEVELOPMENT_MODE` as `all` and
`WP_ENVIRONMENT_TYPE` as `local` for that, as the script's does. Before 7.0
core caches, for the whole process, whether the theme has a theme.json unless
the development mode covers themes, and the tests that write one into a theme
they built depend on being asked again; and core offers Application Passwords
only over HTTPS or on a `local` site. The MCP Adapter needs 6.9 and stops a 6.8
from loading at all, which is why `tests/e2e/wp-env/6.8.json` leaves it out.

**The browser tests** run on WordPress 7.2 and 6.8, each described by a file in
`tests/e2e/wp-env/` whose `core` line is the one place its version is named:
`npx wp-env start --config tests/e2e/wp-env/7.2.json`, then `npm run test:e2e`
— or, with no Docker, the site above and `WP_BASE_URL=http://localhost:<port>
npm run test:e2e`. A test site's theme is a copy of
`tests/e2e/fixtures/simple-theme` that the tests reset, never the working
tree; a fixture a spec needs is added there. A change a person clicks through
gets a spec. ([browser tests](docs/browser-tests.md))

**Pull requests** run the pre-push checks, `npm run test:unit`, the PHP suite
and the browser tests on both versions, from `.github/workflows/tests.yml`.

**The cloud round trip** is manual, because it needs a second WordPress:
`wp eval-file tests/e2e/cloud-roundtrip.php <token> [pattern-id] [tree-pattern]`
against a live patternbuilderwp.com, then `… <token> install <owner>/<slug>` on
a second site. Every automated test of this path mocks `pre_http_request`, so
nothing else exercises the real multipart upload, the service's sanitization
and asset rehosting, or the download that fetches those assets back. Run it
after touching the porter, the cloud controller, or the service's store.

**Releasing to wp.org:** `npm run plugin-ship:dry-run` stages everything and
stops before the commit; `npm run plugin-ship` ships it; `npm run
plugin-ship:reset` restores the `svn/` working copy. The ship set is
`.distignore`; wp.org assets live in `.wordpress-org/`. Preflight requires the
version to agree in all four places it is read from: `package.json`, readme.txt's
`Stable tag`, and both the `Version:` header and `PATTERN_BUILDER_VERSION` in
`pattern-builder.php`.

## Invariants

The things that bite. Each is expanded in the document beside it.

- **Theme pattern files are the single source of truth.** Nothing is mirrored
  into the database, and no core REST route is intercepted but the Site
  Editor's saves: a template, a template part, and Global Styles, which
  `Pattern_Builder_Save_To_Theme` answers by writing the theme's files while
  its switch is on. That class is the only place a core route is answered; it
  hands a styles save to `Pattern_Builder_Styles_To_Theme`.
  ([architecture](docs/architecture.md#save-goes-to-the-theme))
- **A write to a JSON file of the theme's changes only the bytes that say what
  changed.** `theme.json` and style variation files are written through
  `Pattern_Builder_Theme_Json::write_file()`, which lays the new data over the
  file's own text; nothing re-encodes a file whole.
  ([architecture](docs/architecture.md#json-files-keep-their-formatting))
- **A save that goes to the theme never falls back to the database**, never
  writes this site's addresses or database IDs into the file, and leaves the
  theme as it found it when it fails. The switch is the
  `pattern_builder_save_to_theme` option: until someone sets it, on only in
  `local`, `development` and `staging` environments, never on a network, and
  not while the theme can't be written.
  ([architecture](docs/architecture.md#save-goes-to-the-theme))
- **A change is never taken for the pattern.** A pattern the editor was sent as
  a copy goes back as a reference only while its blocks equal the pattern's, by
  name, by attributes under their keys, by HTML and by inner blocks. They are
  compared with the editor's own writing of the pattern, which the editor sends
  with the save, and with the pattern's file where it sent none. What may be
  evened out is a short table of what the editor does only once it shows a
  block, each row with a capture or a test behind it; anything else is a
  difference, which costs a reference and says so. The other mistake replaces
  someone's work with the reference, and nothing keeps a copy. A witness can
  only put back a reference the file had.
  ([architecture](docs/architecture.md#references-are-restored))
- **A save nobody asked for changes nothing but a menu, and no save writes over
  a file its editor never saw.** The editor's script saves a template by itself
  in one case, after a menu shown in that template's own blocks was changed,
  and the server writes it only if the file is the one that editor read and
  nothing but the menus its Navigation blocks name would differ. Every editor
  save says which file it read, and which file of each of the template's media
  patterns, and is refused when the file has changed, or one of those patterns
  has and the save would do anything but keep its reference to it. One refusal
  names every such file; a person can then choose to save anyway, which
  overrides the refusal for exactly those files as they are, and the script's
  own save cannot.
  A file moved into `assets` never replaces a different file of the same name.
  ([architecture](docs/architecture.md#save-goes-to-the-theme))
- **A save to the theme writes over a pattern only if it made it.** A pattern
  made of a template's media is named `template-media-…` and its header names
  the template; it is written over or reused for that template alone, while its
  header is still exactly the one written for it, nothing else places it, and
  its file is the one the editor read. Every write Pattern Builder makes of one
  pattern takes the header's `Template Media:` line out, so a pattern a person
  edited there, if only its blocks, is theirs; re-writing every pattern of the
  theme at once keeps the line where it was. Anything else gets a new pattern; a
  pattern someone wrote or made their own is never written over, and an
  untouched one stays the reference it was.
  ([architecture](docs/architecture.md#nothing-of-this-sites-is-written))
- **A template shows a picture by way of a pattern.** A template file cannot
  load a file from the theme, so a save never writes this site's address for a
  picture and never refuses one that can be moved: the block that shows it
  becomes a pattern made for the template, written through
  `update_theme_pattern()`, and the template references it. The Site Editor's
  Save and the agent's `create-template` and `update-template` do this by the
  same code. A picture refuses a save only when it cannot be moved: its file is
  not on this site's disk, belongs to another theme, is of a kind the media
  library does not accept, or the theme's `assets` folder would not take it; or
  it is under `wp-content`, `wp-includes` or `wp-admin` and in neither the media
  library nor a theme, as a plugin's file is.
  ([architecture](docs/architecture.md#nothing-of-this-sites-is-written))
- **The vendored runtime must stay logic-identical** to
  [synced-patterns-for-themes](https://github.com/Twenty-Bellows/synced-patterns-for-themes):
  `Pattern_Block`, `Pattern_Resolver`, `Block_Markup`,
  `Inner_HTML_Processor`, `Synced_Patterns`, `Editor_Support`, and
  `src/runtime/`. ([architecture](docs/architecture.md))
- **`Safe_Css` is vendored byte-for-byte** into the service but for its
  namespace, and `tests/php/fixtures/safe-css-cases.json` is the same file in
  both repositories. Change one, change both. ([cloud](docs/cloud.md))
- **Every theme-pattern write goes through
  `Pattern_File_Store::update_theme_pattern()`**, which is where a bare name is
  namespaced. A pattern registered under a bare name is one no `core/pattern`
  reference can reach, and an unresolved reference renders as nothing rather
  than as an error. ([architecture](docs/architecture.md))
- **A conversion between theme and user moves every reference with it**, through
  `Pattern_Builder_References`: `core/pattern` and a slug one way, `core/block`
  and a post ID the other. A reference left behind renders as nothing. Theme to
  user is refused while a theme file places the pattern, because a theme file
  can't carry a database ID to another site, and either way is refused while a
  place no rewrite reaches holds the reference: a parent theme's file, a
  plugin's pattern. That rewrite changes one comment in a file as text, and is
  the only write to a theme file that goes around the two doors named here.
  ([architecture](docs/architecture.md#converting-between-theme-and-user))
- **Everything written, deleted or rewritten is in the active theme.** A parent
  theme's files are read, never changed: editing a parent's pattern writes a
  copy of the same slug into the child, which WordPress uses in its place, and
  deleting one, converting one or giving one a new slug is refused.
  ([architecture](docs/architecture.md#writing-to-the-theme))
- **Every change to a theme file passes
  `Pattern_Builder_Security::guard_theme_write()`**, which is where the child
  theme rule, the host's say on file changes (`wp_is_file_mod_allowed()`),
  whether the place can be written and whether WordPress can write files at
  all are decided. The three `safe_file_*`
  helpers ask it themselves and are the only functions that touch a theme
  file; an operation of several steps asks it before its first, so it can't
  stop half-way for a reason knowable at the start.
  ([architecture](docs/architecture.md#writing-to-the-theme))
- **Every template and template part write goes through
  `Pattern_Builder_Template_Store`**, into the active theme's own folders, and
  folds a Site Editor customization of the same slug into the file. A
  customization renders in place of the file with nothing on disk to say so, so
  a write that left one behind would look like it never happened.
  ([architecture](docs/architecture.md#templates-and-template-parts))
- **No write puts PHP into a theme pattern file** beyond the calls a save writes
  back itself, for localized text, the theme's own files and links to the site's
  own pages. Markup goes
  into the file whole, so anything else would make `edit_theme_options` the
  power to run code. The check is on the finished bytes, and no capability
  lifts it. A rename, which changes one header line of a file as text, is held
  to the same end by comparing the file's tokens before and after.
  ([architecture](docs/architecture.md))
- **A write of a theme pattern's markup removes what names a row of this
  site's database, and says what still points at this site.** An attachment, a
  menu, a term, an author or a post named by its ID means nothing in the theme
  anywhere else, so `update_theme_pattern()` removes each core block's through
  `Pattern_Builder_Site_Data`, and takes with it the class that block's `save()`
  wrote because of it, since markup `save()` would not write opens as an invalid
  block. Only the block that named the row is edited: the same characters in
  someone's words, code or another plugin's block are theirs. A `core/block`
  can't be removed without leaving nothing, so a write that adds one is refused.
  Media moves into the theme; an address that could not is left and reported,
  never dropped. `tests/php/fixtures/site-data-cases.json` is read by both
  suites: change what is removed and the JavaScript one says whether the editor
  still accepts it.
  ([architecture](docs/architecture.md#what-a-theme-write-removes))
- **A save never writes less than it was given.** Every step of one rewrites
  the whole markup, and a pattern match that gives up on a long document
  answers with nothing. No pattern in the stripper holds a whole block comment,
  and `update_theme_pattern()` refuses markup a step has lost.
  ([architecture](docs/architecture.md#what-a-theme-write-removes))
- **Outside pattern files, the only PHP Pattern Builder writes into a theme is
  `inc/pattern-categories.php` and the one line in `functions.php` that loads
  it.** WordPress has no way to declare a pattern category without PHP. The
  file is generated from names and labels alone, every value an escaped
  string, and a copy changed by hand is reported and left alone. The line is
  fixed text; nothing from a request reaches `functions.php`, and a
  `functions.php` the line can't be placed in with certainty isn't touched.
  ([architecture](docs/architecture.md#pattern-categories))
- **A plugin pattern is read-only, and nothing is written back to one.** It
  lives in the block pattern registry and nowhere else, so the Plugin tab
  — and, on WordPress 7.2, its row in the Site Editor — offers a copy rather
  than an edit — which is also the only way one reaches the cloud,
  since an upload needs somewhere to keep its `Cloud:` reference. The copy goes
  into the theme and takes the patterns it places with it, because a section has
  to stay reachable by `core/pattern`. ([architecture](docs/architecture.md))
- **An `Origin:` carrying a scheme never leaves this site.** A bare origin is a
  cloud name, which the service resolves to a page and links; `plugin:` names a
  registered pattern and is kept out of the package.
  ([dependencies](docs/dependencies.md))
- **Everything that uses WordPress 7.2's entity actions and fields lives in
  `Pattern_Builder_Site_Editor`**, behind `is_available()`. Below 7.2 it hooks
  nothing. In a script module, a package WordPress ships as a classic script
  is reached through `window.wp`, never bundled: a bundled copy would be a
  second set of data stores. The build fails on one.
  ([architecture](docs/architecture.md#the-site-editors-patterns-list))
- **Block validity is decided in the browser and nowhere else.** `save()` is
  JavaScript; no server can re-run it. ([architecture](docs/architecture.md))
- **Ability annotations select the HTTP method** — `readonly` is GET,
  `destructive` + `idempotent` is DELETE, everything else POST — and
  `meta.show_in_rest` must be true or the ability is unreachable.
  ([abilities](docs/abilities.md))
- **The browser never talks to the service.** All cloud traffic goes through
  the nonce- and capability-gated proxy. ([cloud](docs/cloud.md))
- **The plugin is fully functional disconnected.** ([cloud](docs/cloud.md))

## Keeping the documentation true

**A change is not finished until the documents describing it are right.** That
is a step in the work, not a follow-up: correct them in place, in the same
commit, and never annotate a stale passage with a note saying it is stale.

Before you open a pull request:

1. **Find what your change touched** in the table above, and read that
   document. Ask whether any sentence in it is now wrong — a renamed class, a
   moved file, a behavior that changed, a count that shifted, a mechanism
   replaced by another.
2. **Update `readme.md`** if you changed what the plugin *is*, what it
   requires, or how it is run. It is deliberately minimal; keep it that way and
   put the detail in `docs/`.
3. **Update this file** if you changed a command, an invariant, or a standard.
   It is an index, not a manual — if a paragraph starts explaining a mechanism,
   that paragraph belongs in `docs/`.
4. **Run `npm run check:docs`.**

```
npm run check:docs          # every identifier the docs name must exist
npm run check:docs -- --list
```

The check reads every backticked token in `CLAUDE.md`, `readme.md` and `docs/`
and verifies it against the source: a path has to exist, a symbol has to appear
somewhere in the tree. It catches the way these documents actually rot — a
class that was renamed, a file that moved, a method that was never built.

**It cannot check prose.** A sentence can be wrong with every identifier in it
spelled correctly, so a green run means the names are real, not that the
document is true. The reading in step 1 is the part that matters; the check is
the backstop.

Two notes on using it. A name this repository only talks about — WordPress
core, another repository, an illustrative path — belongs in `ALLOW` in
`scripts/check-docs.mjs`, and a line carrying `check-docs:ignore` is skipped.
And do not write a removed symbol in backticks in order to say it was removed;
describe it in words, or the check has to be told to ignore a name that is
correctly absent.

## Coding standards

- **`docs/` is living.** Every document there describes how the system works
  now, corrected in place rather than annotated.
- **Comments carry what the code cannot.** A docblock is its summary plus
  `@param`/`@return`; an inline comment earns its place by preventing a bug.
  Reasoning and history belong in `docs/`.
- **PHP:** WordPress Coding Standards (WPCS 3.x) via PHPCS, config
  `phpcs.xml.dist`, namespace `TwentyBellows\PatternBuilder`.
- **JavaScript:** ESLint via `@wordpress/scripts`, extended by
  `eslint.config.cjs` for two things — `src/runtime/` is vendored, so two rules
  that disagree with how that upstream is written are turned off *there* and
  nowhere else; and `svn/`, `dev-assets/`, `.claude/` and `artifacts/` are
  ignored, being directories in the working folder that hold core's code, this
  plugin's own shipped history and what the browser tests leave behind rather
  than anything written here. `.stylelintignore`
  and `phpcs.xml.dist` carry that same list for the other two linters.
- **Jest:** `jest-unit.config.js` extends the `@wordpress/scripts` config to
  compile `node_modules` and `.mjs`. Much of the WordPress dependency tree now
  ships ESM only and Jest cannot `require()` an ES module before Node 24.9;
  without this the suite fails to *load* rather than failing a test.
- **CSS/SCSS:** Stylelint via `@wordpress/scripts`. **Formatting:** Prettier
  (wp-prettier).
- **PHPCS, ESLint and Stylelint all report nothing**, and the pre-push check
  keeps it that way. A violation on a branch is that branch's, not the tree's.

## Versioning

The version is tracked in four places: `package.json`, readme.txt's `Stable
tag`, and both the `Version:` header and `PATTERN_BUILDER_VERSION` in
`pattern-builder.php`. `npm run version-bump` changes all four — the patch
number by default, or the version given as its argument — and stops rather than
writing a partial bump if any of them has moved out from under it.

The constant is the one that bites. The header is what WordPress and wp.org
read; the constant is what the plugin reads, and the tile cache key
(`design_version()`) and the per-version upgrade step in
`Pattern_Builder_Migration` are both keyed on it. It fell a release behind once,
so neither took effect on update.
