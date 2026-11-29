# Architecture

How Pattern Builder is built. The agent interface is [`abilities.md`](abilities.md),
the patternbuilderwp.com integration is [`cloud.md`](cloud.md).

## The idea

Theme pattern files are the single source of truth. Nothing is mirrored into the
database, no core REST route is intercepted, and a synced pattern is referenced
by its slug rather than by a post ID.

Two constraints shaped the design, and each is answered with a mechanism core
already uses elsewhere.

**"The editor can only edit things with a post ID."** Not since templates:
`wp_template` is a registered post type with zero rows whose REST controller
serves file-backed entities with string IDs. Pattern Builder does the same — a
rowless `pb_pattern` type whose controller serves theme patterns at
`/pattern-builder/v1/patterns/{theme}/{name}`, reading and writing the pattern
files. The type is `show_in_rest`, so the block editor auto-creates a matching
client-side entity from `/wp/v2/types`; undo, dirty tracking and the save flow
come from core's entity layer. It gives up `autosave`, which supporting the
editor would otherwise imply: there is no row to autosave into, and the editor
asks a type that supports it for its autosaves, at a route that cannot exist
for a file.

**"A synced pattern needs a post to reference."** Not since the companion
plugin: `core/pattern` gets a `content` attribute and `pattern/overrides`
context — the shape `core/block` already has — plus a render callback that
attaches the pattern's blocks as inner blocks, so core's own
`core/pattern-overrides` binding source resolves the overrides. An inserted
synced pattern is `<!-- wp:pattern {"slug":"…","content":{…}} /-->`, with no
post ID anywhere.

## Editing surfaces

One editor for every pattern, and it is always the WordPress editor — the
plugin ships no editor UI of its own.

- A post editor already on screen swaps either entity into its canvas through
  `onNavigateToEntityRecord`.
- Everywhere else, including the Site Editor, a pattern opens Appearance →
  Pattern Builder's edit mode (`&pattern={id}`, plus `&type=user` for a
  `wp_block`), which boots core's edit-post editor against the entity with a
  validated `back` URL.

The Site Editor's canvas is never used, even for the user patterns it could
host: theme patterns cannot enter it, because core hard-codes the entity types
its canvas binds and keeps route registration private. Editing both kinds in
the same editor is worth more than the nicer canvas for half of them.

In that editor a pattern is only its blocks. The canvas title field is hidden
by an editor style, because it lives inside the canvas iframe where page styles
never reach. Before WordPress 7.2 the document tab's post card is hidden too,
by a rule anchored on `.editor-post-card-panel__title`, and the summary under
it is taken away with `removeEditorPanel( 'post-status' )`: a pattern's name
and description are edited in the pattern's own panel
([below](#a-patterns-settings)). On 7.2 both stay, because that summary is
where the editor lists a pattern's settings.

A pattern is not a post, and one block has to be told so. The editor gives a
document's blocks a `postId` and `postType` context unless its post type is one
of core's `NON_CONTEXTUAL_POST_TYPES` — `wp_block`, `wp_navigation`,
`wp_template_part`. A user pattern is on that list; `pb_pattern` cannot be,
because the list is a constant inside core's editor bundle with no filter over
it. So `core/post-content` in a theme pattern used to be handed the pattern's
own id, find it already on the recursion stack, and render "Block cannot be
rendered inside itself" in place of anything editable — while the same pattern
saved as a user pattern behaved perfectly.

`registerPatternPostContent()` takes the two values back out, on an
`editor.BlockEdit` filter narrowed to that one block and that one post type,
which puts it on the path core's own pattern editor uses: the placeholder
describing what the block will show. The narrowing is not optional —
`enqueue_block_editor_assets` fires on every editor screen, so a filter that
did not check would break `core/post-content` in the page editor. `withoutPost()`
removes only what is there, so this stops mattering by itself if core ever adds
the post type to that list.

## A pattern's settings

Opening a pattern adds two things to the WordPress editor and nothing else: one
place for the pattern's settings, and one panel on a block.

**One panel.** `PatternBuilderPanel` renders a single
`PluginDocumentSettingPanel`, titled *Theme Pattern* or *Pattern* after the
kind being edited, holding `PatternSettingsPanel`: Name, Description,
Categories, Synced, Show in inserter and Starter pattern for, then an
*Advanced* fold — the word the block inspector uses for its own — over
Keywords, Viewport Width, Block Types, Template Types, the Slug, the header
comment's other lines, and the line saying where a copied pattern came from.
The editor starts a plugin's panel closed, so the panel opens itself the first
time a person meets it and is left to them after that, remembered in the
`core/preferences` store.

`src/utils/patternSettings.js` is the one list of settings: for each, the
header of the pattern file it is written to, which kinds of pattern have it,
and how it is read from a record and staged as an edit. The controls hold no
state of their own; they show the edited record and call `editEntityRecord`,
so undo, the dirty state and the save are the editor's.

| Setting | Theme pattern (`pb_pattern`) | Site pattern (`wp_block`) |
|---|---|---|
| Name | `title` → `Title:` | `title` |
| Description | `description` → `Description:` | `excerpt`, where WordPress keeps it |
| Categories | `categories` → `Categories:` | WordPress's own Pattern Categories panel |
| Synced | `synced` → `Synced:` | `meta.wp_pattern_sync_status` |
| Show in inserter | `inserter` → `Inserter:` | — |
| Starter pattern for | `postTypes` → `Post Types:` | — |
| Keywords, Viewport Width, Block Types, Template Types | the header each is named after | — |
| Slug | `name`, which moves the file | `slug` |
| Additional Metadata | `additionalMetadata`, the rest of the header comment | — |

A site pattern is a post, so it has only the settings a post can hold, and the
same component leaves the others out. Changing a theme pattern's slug still
moves its file and repoints nothing
([below](#deleting-duplicating-and-renaming)), which is why it is under the
fold with that said beside it.

**What can be done with the pattern is one menu.** Duplicate, the two exports,
the conversion to the other storage and Delete are an *Actions* menu at the
foot of the panel (`PatternActionsMenu`). `usePatternActions` and
`usePatternConversion` hold what each does and the question it may have to ask
first; the browse screen's Source and Actions panels are buttons over the same
two hooks. The editor's own Options menu is not used: on 7.2 its slot for
plugins is a submenu called Panels.

**The cloud keeps one small panel.** A connected site gets a *Cloud* panel
under the pattern's, holding `PatternCloudControls`. It is a panel because it
is a working surface with state of its own — a collection to choose, a tree to
check, an upload to run — and it is not there at all on a site that is not
connected.

### On WordPress 7.2, the editor's own fields

WordPress 7.2 lets a post type declare the fields the editor's settings
sidebar lists for it and the form they are laid out in, and that works for the
rowless `pb_pattern` type: `Pattern_Builder_Site_Editor` declares a theme
pattern's settings that way, and the plugin's panel is not rendered for one.

- **The fields.** On `wp_entity_fields_api_init`,
  `register_pattern_settings()` unregisters every field WordPress gave
  `pb_pattern` from its supports — status, dates, password, template: they
  describe a row — and registers `pattern_settings_fields()` with the script
  module `@pattern-builder/pattern-settings-fields`. Each field is named after
  the property of the pattern's record it edits, so the default
  `getValue`/`setValue` already read and write the right thing; `pattern-slug`
  is the exception, and the module gives it both.
- **The form.** `pattern_settings_form()` answers
  `get_entity_view_config_posttype_pb_pattern` with
  `pattern_settings_layout()`: the main six in the sidebar's own `panel`
  layout, the two toggles inline, and the rest as the children of an
  *Advanced* group in the `details` layout.
- **The module.** `src/site-editor/pattern-settings-fields.js` supplies what
  PHP cannot: the Categories control, which is `PatternCategoriesControl`
  itself, so the offer to add a category to the theme is the same one; what the
  collapsed Categories and Starter pattern for rows show; and the suggestions
  for Block Types and Template Types.
- **The edit reaches the file.** The sidebar's form calls `editEntityRecord`
  for `postType` / `pb_pattern` with the id of the pattern being edited, which
  is the edit the plugin's own panel staged; Save writes it through the same
  controller.

Four things had to give way for it.

The summary that holds the form is the one `removeEditorPanel( 'post-status' )`
took away, and the editor hides every field it does not know by name when that
panel is removed, so the edit-mode screen leaves it in place on 7.2
(`settingsInSidebar`, which `Pattern_Builder_Site_Editor::shows_pattern_settings()`
answers for both the screen and the editor bundle).

With the summary comes WordPress's *Delete permanently* button, which would
delete a pattern's file without saying where the pattern is used. It has no
filter, so a style hides it while a theme pattern is being edited, and Delete
stays the plugin's.

WordPress also gives every post type a set of actions for the menu beside the
post's name. `register_actions()` unregisters them for `pb_pattern` — Trash
there would delete the file, the others act on a row, and Rename is the Name
field — and registers the plugin's five in their place, so on 7.2 that menu is
the Actions menu. An entry's callback does nothing but
`doAction( 'patternBuilder.patternAction', … )`; `PatternActionsListener`, in
the editor bundle, hears it and runs the same `usePatternMenu()` item the
panel's menu would have, with the dialogs it may need. That is the one place a
module leans on the classic bundle, and it can: the entries exist only for a
theme pattern, which is only ever shown by an editor, and the bundle is
enqueued on every editor screen.

What is left of the plugin's in the document tab is the notice for a pattern
whose file is a program and the line saying where a copied pattern came from,
both in the summary's `PluginPostStatusInfo` slot, and the Cloud panel.

A site pattern on 7.2 keeps WordPress's own sidebar — its name in the card,
its Description field, its sync status — and the plugin's *Pattern* panel
leaves Name and Description out there, keeping Synced, which WordPress shows
but does not let anyone change, the Slug and the Actions menu.

### A block's panel

`registerPatternBlockSettings()` adds an `editor.BlockEdit` filter that gives
the selected block one panel in the block inspector, titled with the block,
when the document is a pattern of either kind, the block can be edited freely,
and WordPress can connect at least one of its attributes.

- **Allow overrides**, for a synced pattern. Turning it on names the block and
  binds every attribute nothing else is connected to (`withOverrides()`);
  turning it off takes only the overrides away (`withoutOverrides()`), and
  leaves the name.
- **Name**, shown while overrides are on, in the panel rather than in a
  dialog. `suggestName()` fills it with what the block says — its text cut at
  a word, or the block's title when it says nothing — and never with a name
  another block of the pattern has. The field can be emptied to type a new
  name, but the block keeps the last one until there is another: a pattern is
  never saved with overrides stored under nothing.
- **Attributes**, one row for each attribute WordPress can connect, reading
  *Not connected*, the name WordPress gives the pattern overrides source, or
  the field it is connected to. See [below](#pattern-bindings).

WordPress has two controls of its own that do part of this, and neither has a
filter to leave it out by: the Overrides control in a site pattern's Advanced
panel, which asks for the name in a dialog, and the Attributes panel, which
inside a pattern has no post to list fields from and so shows rows nobody can
use. `PatternEditingMarker` puts a class on the page while a pattern is the
document, and the editor bundle's styles hide both under it. If WordPress
renames either, the cost is a second control beside the plugin's, and
`tests/e2e/specs/pattern-settings.spec.js` fails.

### The one warning

An instance stores what was changed in it under the block's name, so turning a
block's overrides off, or renaming it, sends every place that filled it back
to the pattern's own content with nothing to say so. The agent interface
refuses such a write ([`abilities.md`](abilities.md)); the editor asks.

`registerOverrideChangeGuard()` hooks `editor.preSavePost`, the filter
WordPress awaits before it saves. `overrideChanges()` compares the names in the
pattern as last saved with the names in the content about to be saved. When
some are gone it asks `GET /pattern-builder/v1/filled-overrides` — `type`,
`id` and the `names` — which answers the places that fill any of them, each
with the names it fills, from the same `Pattern_Builder_Usage` walk the
abilities use; it reads and changes nothing, and is for whoever may save the
pattern. Nothing fills them: the save goes ahead unasked. Otherwise
`PatternOverridesDialog` lists the names and the places, and Save waits on the
answer. Cancel rejects the filter, which is how a save is called off, and takes
down the *Updating failed* notice the editor raises for any rejection, in the
same turn it goes up.

It covers both kinds of pattern. WordPress's own question for a site pattern
is asked by the control the plugin hides, at the moment overrides are turned
off and whether or not anything uses the pattern, and it has none for a
rename.

The filter is the editor's, for the document it is saving. A record saved some
other way — by an agent, or by code that calls the entity's save itself — is not
asked about here; the abilities have their own refusal.

## The Site Editor's Patterns list

On WordPress 7.2 the plugin adds to the Site Editor's own Patterns list rather
than only standing beside it. 7.2 lets a plugin register *entity actions* and
*entity fields* for the list: a PHP definition holding what can be serialized
(`id`, `label`, …), and a script module whose default export maps each id to
the parts that are JavaScript (`callback`, `isEligible`, `icon`, `render`, …).
The editor script imports that module on demand through the page's import map.

**One class, one check.** `Pattern_Builder_Site_Editor` owns everything that
touches those APIs. `Pattern_Builder_Site_Editor::is_available()` is true when
`wp_register_entity_actions()` and `wp_update_entity_fields()` both exist, and
when it is false the constructor hooks nothing: no module is registered, no
action, and no response is changed.

**Where things register.** Script modules on `init`, from the constants in
`Pattern_Builder_Site_Editor::MODULES` and each module's built `.asset.php`,
with `wp_set_script_module_translations()` pointing them at the plugin's text
domain. Actions on `wp_entity_actions_api_init`, the only time
`wp_register_entity_actions()` accepts them, for `postType` / `wp_block` — the
entity the Patterns list reads for user patterns and registered patterns alike.
The hook runs at the default priority, as core's documentation asks, which is
after core has registered its own actions at priority 0 — so the same callback
can unregister or replace one of core's. A definition points at its module by
id, `Pattern_Builder_Site_Editor::ACTIONS_MODULE`, and is skipped by the editor
if that module gives it no `callback`.

**What decides the order of a row's menu.** Not the priority of the hook alone:
the menu lists the actions marked `isPrimary` first and the rest after them,
each group in registration order. Edit is primary, which is what puts it at
the top of a theme pattern's menu ahead of core's Duplicate, and what makes it
the action a table or list layout shows on the row itself. Core's own primary
actions are not offered on a registered pattern, so nothing comes before it.
An action that has to lead without being primary would need a callback at a
negative priority, where core's actions do not exist yet to be unregistered.

**How a module reaches the data stores.** Through `window.wp`, exactly as
core's own `@wordpress/core-actions/*` modules do. WordPress ships
`@wordpress/data`, `core-data`, `notices`, `i18n`, `components` and the rest
only as classic scripts; a module that bundled its own copy would get a second
registry with nothing in it. `scripts/script-module-externals-plugin.js` turns
each such import into a read of its global at build time, so `select( coreStore )`
in a module is the editor's own store and a notice it dispatches appears in the
editor's own snackbar list. It asks the stock plugin for a script module first
and for the classic global whenever that yields nothing, and it fails the build
if a file of a classic package is bundled all the same. Nothing loads those classic scripts on the module's
behalf — `wp_register_script_module()` has no way to say so — which is safe
because the module is only ever imported by `wp-editor`: a module may use any
package that script depends on, and a test holds every module's asset file to
that. Translations arrive the same way, as locale data WordPress prints for
each module and hands to that global, so `__()` from `@wordpress/i18n` works in a module with no further
wiring.

**What a module is told.** `script_module_data_{id}` is answered with the same
settings for every module — the editor's admin URL, the REST namespace, the
stylesheet — and `getSettings()` in `src/site-editor/settings.js` reads them.
WordPress asks that filter only for a module in the page's import map, so the
settings are printed where the editor script is and nowhere else. A module
reads nothing a classic bundle leaves on `window`: whether one is enqueued
beside it is not something it can count on.

**Which rows are theme patterns.** The list shows every registered pattern as
an item of type `pattern`, whoever registered it, and the item carries no
source. So `mark_theme_patterns()` adds `pattern_builder_source: theme` to the
entries of `/wp/v2/block-patterns/patterns` that are files in the theme — found
by `Pattern_File_Store::get_theme_pattern_slugs()`, which reads headers and
runs no pattern file, since this happens on every load of an editor; core
copies every property of an entry onto its row, camel-cased, and
`isThemePatternItem()` reads it there. The mark travels with the row, so a row
that appears after the page loaded is judged like any other.

**The `--synced-instance` mapping.** A synced theme pattern is not listed under
its own slug: `Editor_Support` hides it from the inserter and adds a companion
entry, named with `Synced_Patterns::INSERTER_SUFFIX`, whose content is a
reference to it — and that companion is the row. `getPatternSlug()` in
`src/site-editor/pattern-item.js` takes the suffix back off, and
`getThemePattern()` returns the pattern in the shape the rest of the plugin
passes around. Every action and field goes through those two rather than
reading `item.name`.

The one action so far is **Edit**, offered on theme pattern rows only, which
opens the pattern at the address `getAdminEditorUrl()` builds — the same edit
mode every other surface uses. Core's own Edit is not offered on those rows, so a row has
exactly one.

## Pattern bindings

A block's value can come from three places: the pattern file, whoever places
the pattern, or the post the pattern lands in. The block's panel
([above](#a-blocks-panel)) is where that is decided, and it writes nothing but
core's own `metadata.bindings`.

**A row's menu asks for a post type.** A pattern connects to a post it has not
met, so there is no record to read a field list from — which is why core's own
Attributes panel has nothing to offer inside a pattern and says nothing about
why. Choosing a *Post type* in the menu of any row supplies the one piece of
context the sources need; `core/post-meta` builds its list from `postType`
alone. The choice is not saved to the pattern: the connection still resolves
against whichever post the pattern is placed in. It is kept for as long as the
editor is open (`useChosenPostType()`), so it is made once and not once a
block.

**The menu lists only post types worth naming.** Most of a site's post types are
machinery a pattern is never placed in — templates, navigation, font faces, the
plugin's own `pb_pattern` — and offering them promises fields that do not apply.
`Pattern_Builder_API::get_bindable_post_types()` decides, in three steps: a
viewable post type is listed, because those are the ones a pattern lands in and
the fields every post has apply to them even when they register no meta, which
on a stock site `post` and `page` do not; any other post type is listed if the
filter declared a field for it, a deliberate act honored whatever the post
type; failing that, a post type a plugin registered is listed if it has meta
worth binding to. That last courtesy stops short of core's own internals, or
`wp_block` would appear on the strength of the sync flag core registers against
it.

The question is asked of the server because it has to be asked about every post
type at once, and `core/post-meta` enumerates one with a request apiece — so
deciding it in the editor would cost a round trip per post type to populate a
dropdown. The same route answers it: `post_type` is optional, and omitting it
returns the slugs rather than the fields. The cost is that a source publishing
its fields only from JavaScript is invisible to the decision, so a post type
nothing else offers will not be listed; answering the filter is how such a
source puts one there.

**A row offers what the block can be.** *Not connected* always; the pattern
overrides source, under WordPress's name for it, while the block allows
overrides, so that some attributes of a block can be left out of them; and,
once a post type is chosen, the fields of that post type whose type matches the
attribute's. A connection the menu cannot match to a field — written by hand,
or to a source the chosen post type does not reach — is named by its source
and key rather than hidden.

**A source is offered only where it has fields to offer.** Every choice in a
row is a field some source published for the chosen post type; a source that
published none for it is left out rather than shown empty, and there is no
typed escape hatch. The `args` a binding is written with come from the field
descriptor, which is what lets sources disagree about the argument name — most
read `key`, while `core/post-data` and `core/term-data` read `field`.

Fields reach the panel two ways. A source registered in JavaScript publishes
them itself through `getFieldsList`; on WordPress 6.8 the store kept that
callback for `core/post-meta` and discarded it for every other source unless
the Gutenberg plugin was running, a restriction `@wordpress/blocks` 15.7
lifted. A source registered in PHP cannot publish one at all — core's registry
rejects any property beyond `label`, `get_value_callback` and `uses_context`,
and fails the whole registration rather than ignoring the extra — so the
`pattern_builder_binding_fields` filter is how a PHP source declares its
fields, and how a site adds a field to a source it does not own. The panel
fetches them per post type, once one is chosen rather than for every type up
front, and merges them with whatever the source published itself. A source
whose declaration is malformed contributes nothing: a field with no `args` has
nothing to bind to, so `Pattern_Builder_API::get_binding_fields()` drops it.

`Pattern_Builder_API::add_post_data_fields()` answers that filter for
`core/post-data`, whose `date`, `modified` and `link` resolve against any block
while its own field list appears only when a Post Date block is selected.
`core/term-data` is deliberately not given the same treatment: it resolves from
a `termId` and `taxonomy` that a pattern placed in a post does not carry.
`Pattern_Builder_ACF` answers it for `acf/field`. ACF registers that source
with a value callback and nothing else, and ships no field list in JavaScript
either, so without this the source appears in the panel with nothing under it.
Only enumeration is supplied: resolving stays ACF's own callback, so the two
gates it applies before returning a value are applied before offering one — a
field type that supports bindings, and a field whose *Allow Access to Value in
Editor UI* setting is on. ACF defaults that setting off for any field created
since its 6.3.6, so a field added today is offered nowhere until somebody turns
it on, and offering it regardless would be offering a choice that renders
nothing.

`core/post-meta` needs no help — it enumerates the registered meta itself, and
it is the one source whose field list and render-time gate are the same, so a
key missing from the list is a key that would render nothing.

No core source exposes a post's title or content, and declaring one would not
change that. Declaring and resolving are separate powers: the filter decides
what the panel offers, while the source's own `get_value_callback` decides what
a rendered block gets, and `core/post-data` answers the three fields above and
null for everything else — a block bound to a title would render its fallback
forever. Reaching a title through a binding means registering a source whose
callback returns it, which is now a PHP-only job: the same filter gives that
source its field list.

**None of this is needed to render a binding.** The panel writes core's
`metadata.bindings` and the plugin registers no binding source of its own, so a
pattern's bindings resolve wherever the pattern is rendered — including on a
site running only synced-patterns-for-themes, or neither plugin.
`Pattern_Resolver::fill_slots()` removes only the `core/pattern-overrides`
bindings it answered and leaves every other one in the markup for core, and
`Pattern_Block` attaches the pattern's blocks as inner blocks so they inherit
the post context a binding needs. Both are vendored, so both plugins behave
identically; core's own `render_block_core_pattern()` reaches the same place by
calling `do_blocks()`. The `pattern_builder_binding_fields` filter is an
authoring convenience with no render-time role — it names fields for the panel
and never resolves one.

**Which attributes are bindable is core's decision**, read from the editor
setting `__experimentalBlockBindingsSupportedAttributes` and falling back to
the 6.8 table in `src/utils/bindings.js`, which mirrors
`Pattern_Resolver::get_supported_attributes()`. A theme filtering
`block_bindings_supported_attributes` widens the panel with it.

**Writes stay in core's shape.** `__default` means every supported attribute is
a pattern override; the panel expands it for display and collapses back to it
whenever every attribute ends up overridable, so a pattern file does not change
shape just because it was opened. Bindings on attributes the panel does not
manage are carried through untouched.

Editing any of this needs `canUpdateBlockBindings`, which core derives from
`edit_block_binding` and denies outright for an editor context carrying no
post. `Pattern_Builder_Admin::allow_block_bindings_editing()` grants it back on
this screen to users who can already edit the pattern.

## The browse page

Appearance → Pattern Builder is a Site-Editor-style library: a header with five
collection tabs (Theme, User, Plugin, Uploaded, Directory — the last two served
by the cloud browser) and an Agents tab ([below](#the-agents-tab)), each
collection with its own search and category rail, over a grid
of fixed-size square tiles, plus an always-present details sidebar: an Edit
action that opens the pattern's own editor, over the Source and Actions panels.
Those two act on the pattern as they are used rather than staging an edit, so
the sidebar has nothing to save — everything that is edited rather than acted on
is edited in the editor. Plugin is the exception to the Edit action, and has its
own sidebar: those patterns belong to a plugin and can only be copied.

**Every tile is a document drawn by a server.** A cloud tile is the service's
preview document; a local tile is this site's own front-end render
(`Pattern_Builder_Preview::serve_tile()`, `?pattern_builder_tile={id}&v={key}`
on the home URL). Both are framed at one design width (1400px) and scaled into
the tile by a constant the stylesheet computes from the two sizes
(`src/_pattern-tiles.scss`). The tile document centers its own content, so a
short pattern is centered and a tall one cropped at the same point in both
grids, with nothing measuring anything in JavaScript.

Drawing local tiles on the server is what makes them show what the site shows.
The in-browser `BlockPreview` the grid used before could not apply block style
variations at all — core styles each block carrying one individually, from
global-styles data only an editor boot supplies — and needed its own
workarounds for bindings and pattern references.

The tile is a front-end GET rather than a REST call because an iframe can send
the login cookie but not the REST nonce, and a nonce in the URL would change
every twelve hours and take the browser's cache with it. It is safe without
one: it changes nothing, answers only a user who can `edit_posts`, and may be
framed only by this site (`Content-Security-Policy: frame-ancestors`). It
carries no scripts and no admin bar.

**The cache key** (`src/utils/tileKey.js`) hashes the pattern's markup, the
markup of every pattern it places at any depth, and the `designVersion` the
page prints (`Pattern_Builder_Preview::design_version()`: theme.json, the style
partials, `style.css` and `functions.php` of the theme and its parent, Global
Styles, WordPress, this plugin and the active plugins). A versioned tile is
`Cache-Control: private, max-age=31536000, immutable`, so the browser redraws
only the tiles whose render could have changed.

The page prints the server-registered block bindings sources, as
`edit-form-blocks.php` does: without those label-bearing stubs core's
`registerBlockBindingsSource()` refuses every source silently, and a pattern
filling another's slots renders the other pattern's placeholder copy.

### Patterns a plugin registered (`Plugin`)

A pattern plugin puts its patterns in the block pattern registry and nowhere
else. There is no file this plugin may write and no row to update, so the
Plugin tab is the one read-only collection of local patterns:
`PluginPatternDetailsPanel` shows what the plugin declared and offers a copy
rather than an edit, and the only way to change one — or to put one on the
cloud, which needs somewhere to keep the `Cloud:` reference — is to copy it
first.

**What counts as one** is decided by `Pattern_File_Store::get_plugin_patterns()`:
everything in the registry except what WordPress itself put there (`source` of
`core` or `pattern-directory/*`, which core sets and nothing else does) and
every slug the theme's own pattern files claim. The registry cannot be asked
which of its entries came from the theme — `get_all_registered()` unsets a
pattern's `filePath` as a side effect of resolving its content, so by the
second call it is gone — which is why `theme_pattern_slugs()` reads the `Slug:`
header of the files in `get_pattern_directories()`. Those are the same
directories the rest of the store reads, so the answer stays right while a lab
theme is worn, and a header read is not the render a full scan would be.

A pattern registered by a *theme*, from its `functions.php` rather than a file
in `patterns/`, lands here too. It is rare, and it is read-only for the same
reason, so the tab is right about it even though its label is not.

**Which plugin** is a label, not a fact the registry keeps: `plugin_label()`
matches the pattern's namespace against the installed plugins by directory slug
and text domain, and falls back to the namespace itself.

**The listing is asked for.** `GET /pattern-builder/v1/patterns` still answers
with the patterns this site owns; `?source=plugin` answers with these instead,
and the tab fetches them the first time it is opened. A pattern plugin can
register hundreds, and the editor's own sidebar — which lists everything the
unqualified route returns — wants none of them.

**A copy takes the tree, and only into the theme.** `POST /patterns` takes
`fromPlugin` beside `fromWpBlock`, and `Pattern_File_Store::copy_plugin_pattern()`
writes the pattern and every pattern it places, leaves first, repointing each
`core/pattern` reference at the copy through `repoint_references()`. The
destination is not offered: a section has to stay reachable by `core/pattern`,
which resolves against the block pattern registry, and a `wp_block` is never in
it — the same reason a cloud install lands a dependency as a theme pattern.
`update_theme_pattern()` pulls the images each one points at into the theme's
`assets/images` on the way.

Four things can be at the end of a reference, and each is answered differently:
a pattern of the theme's own is left alone, because the reference already
reaches it; one the theme already has a copy of is pointed at rather than
copied again; a plugin pattern is copied; and a name nothing on this site
answers to is left as it is and reported, since the plugin's own pattern
renders it no better and refusing the copy would help nobody. A loop is
refused, naming it.

**Copying is idempotent**, which is what makes the second of two pages that
share a section find the section already there rather than write `hero-2`. It
rests on `Origin:` being machine-readable: `find_copy_of_plugin_pattern()`
matches on the exact value, which a note in the header comment could not
support. A name the theme uses for something *else* is still numbered — the
user picked a pattern, not a slug.

**`Origin:` records which registered pattern a copy came from**, under a
scheme: `plugin:twentig/hero`. The scheme is the whole point. An origin is
otherwise a cloud name, `{handle}/{collection}/{slug}`, which the service
resolves to a pattern page and renders as a link — so a plugin's name reaching
the service would publish a link to nothing. Counting segments would not have
told the two apart, because nothing stops a plugin registering `acme/blocks/hero`
and Pattern Builder writes three-segment names itself for cloud installs. A
colon cannot occur in a cloud name, every segment of which is a slug, so the
rule is exact and states itself: **an origin carrying a scheme never leaves
this site**. `Pattern_File_Store::is_cloud_origin()` is that rule, and the
porter asks it before putting an origin in a package.

## The Agents tab

The last tab connects Claude to the site over MCP (see
[`abilities.md`](abilities.md#over-mcp)) for someone who has never configured an
MCP client and may never open a terminal. It adds no REST routes: everything it
does goes through core's.

- **Readiness** comes from `Pattern_Builder_Mcp::client_state()`, printed with
  the page's settings: whether the Abilities API exists, whether the MCP
  Adapter runs (its version, and the plugin bundling it when that is not the
  adapter's own), and whether Application Passwords are offered — `insecure`
  when the site is not on https and not local, `disabled` when filtered off. A
  missing or inactive adapter is installed or activated through core's
  `/wp/v2/plugins` route by someone who may, after which the page reloads with
  `tab=agents` so it comes back to the tab rather than to Theme.
- **A connection is an Application Password** created for the current user
  through core's `/wp/v2/users/me/application-passwords`, carrying
  `Pattern_Builder_Mcp::APP_ID`. That `app_id` is how the tab lists only its own
  connections, with the created and last-used times core records, and revokes
  them through the same route.
- **The person never handles the key.** `src/admin/agentConnect.js` turns login
  and password into the `Authorization` header and wraps it in a message to
  paste into Claude, which sets the connection up itself with `claude mcp add`.
  The server is named after the site's address
  (`Pattern_Builder_Mcp::server_name()`), since one person connects many sites.
  The password is shown once, as core only returns it once.
- **It is saved for the folder only, outside it.** The message prescribes
  Claude Code's local scope, which files the server under the folder's path in
  Claude Code's own settings, and tells Claude to ask before putting the
  password in any file in the folder. The key is an administrator's password
  for the site, and a project folder is what gets committed, synced and shared,
  while a user-wide server would put every site's tools in every session.
  Because the person will not find it in the folder, Claude is asked to say
  where it went and how to disconnect: the tab's own revoke, or removing the
  server. The price is that renaming or moving the folder disconnects it.
- **The key is tried before the person leaves.** Right after creating it, the
  tab calls the endpoint with the new header and no cookies, because some hosts
  strip `Authorization` before WordPress sees it, and that failure would
  otherwise surface only in Claude. The call counts as a use, so the
  connection's last-used time starts at its creation.

## Creating a pattern

Creation starts from a **kind**, listed down the left of one modal under two
headings — Design (Design Pattern, Synced Design Pattern) and Starter (Page,
Block Starter, Template, Template Part). `src/components/patternKinds.js` holds
the kinds and the request each turns into; `PatternCreatePanel` is the UI.

A kind is a starting point, not a stored property: it fixes the metadata its
job implies, following the theme handbook's pattern pages, so the modal asks
only for what the kind leaves open beyond the name and description every kind
takes. A design pattern asks where it is stored and is the only kind that does;
the four starter kinds are always theme patterns, because everything that
places them is a pattern-file header a `wp_block` has nowhere to put. Nothing a
kind decides is locked in — it all stays editable in the pattern's own metadata
panels afterwards.

## Synced patterns and the companion plugin

The runtime classes (`Pattern_Block`, `Pattern_Resolver`, `Block_Markup`,
`Inner_HTML_Processor`, `Synced_Patterns`, `Editor_Support`, and `src/runtime/`)
are vendored from [synced-patterns-for-themes](https://github.com/Twenty-Bellows/synced-patterns-for-themes)
and must stay logic-identical to it.

**What the editor is sent.** Since 6.6 core flattens every `core/pattern` block
on the server before the editor sees it, which would turn a synced instance into
a copy and replace the content it was given with the pattern's placeholder
copy. `Editor_Support` composes around that. The pattern list is recomposed from
the registry after core has flattened it, and templates are composed on the
`get_block_template` filters as they load. The templates controller flattens
again after every filter has run, so a template or part that places a synced
pattern is recomposed once more on `rest_request_after_callbacks`, for its
routes, its revisions and its autosaves. A theme file or a plugin's template is
recomposed from what the filters left, remembered on its first load in the
request, because the controller writes the flattened markup back into a
registered template's shared object and a second load hands that back. A
template stored as a post is built again from the post with
`_build_block_template_result_from_post()`, because `get_block_template()`
returns those without running its filter at all. Everything else is left as core
prepared it, so an unsynced pattern still reaches the Site Editor as a copy.

Pattern Builder always registers the full stack. When both plugins are
installed the companion sees `PATTERN_BUILDER_VERSION` at `plugins_loaded` and
stays entirely unloaded — one check in one place. Deactivate Pattern Builder
and the companion takes over with identical rendering, since both read the same
`Synced: yes` header. Pattern Builder clears the companion's transient after
file writes so it never wakes to a stale cache.

The product story: build with Pattern Builder, ship the theme with Synced
Patterns for Themes. Swapping one for the other changes nothing about how the
site renders.

## Writing to the theme

Four things are true of every file Pattern Builder writes, deletes or rewrites,
and one guard holds all four: `Pattern_Builder_Security::guard_theme_write()`.

**The file is the active theme's.** Under a child theme the parent's files are
read (a child lists, renders and references the parent's patterns, templates
and parts) and never changed. A path in the parent theme is refused with
`pattern_builder_parent_theme_read_only`. Whose a path is, is decided on where
it really is: a folder of the active theme's that is a link into the parent is
the parent's, and one that links outside both themes is still the active
theme's, so the two checks below still apply to it. What each operation does with
something of the parent's follows from that:

- *Editing a parent's pattern* writes it into the active theme, under the same
  slug. WordPress registers the active theme's pattern files before the
  parent's and keeps the first of a slug, and `get_theme_patterns()` reads them
  in the same order, so the active theme's copy is the pattern from then on. The
  copy takes the file name the slug implies, or a numbered one when the active
  theme already keeps another pattern there: the file a name implies is a
  pattern's own only when its `Slug:` says so, which `get_pattern_filepath()`
  checks for every caller that names a pattern without carrying its file.
- *Renaming a parent's pattern* (a new title) writes the parent's file into the
  active theme with the one line changed, unless that file is a program, which
  is refused as any other edit of one is: copying it would put its PHP into the
  active theme unchecked, and move the folder its `__DIR__` and relative
  includes are read from. *Duplicating* one writes the copy into the active
  theme, as it does for any pattern.
- *Recording a `Cloud:` reference* on a parent's pattern, which an upload does,
  is an edit like any other, so uploading a parent's pattern leaves a copy of it
  in the active theme carrying the reference.
- *Deleting a parent's pattern* is refused: a file is the only thing that
  registers it, and that file isn't Pattern Builder's to remove. It is refused
  before anyone is asked about the places that use it, by `delete_pattern()`
  and by the instances route alike (`guard_deletion()`). Deleting the active
  theme's copy of one gives the parent's back. The REST controller gives a
  pattern a new slug by writing the new name and deleting the old, so a new
  slug for a parent's pattern is refused too, before anything is written
  (`guard_slug_change()`), rather than leaving both behind a success.
- *Converting a parent's pattern to a user pattern* is refused for the same
  reason, since a conversion ends by deleting the file.
- *A reference in a parent's file* can't be rewritten, so it stops a conversion
  ([below](#converting-between-theme-and-user)).
- Templates, template parts, `theme.json`, style variations, fonts and images
  were always written into the active theme, and the guard now holds them to it.

**The host allows file changes.** The guard asks `wp_is_file_mod_allowed()`
with the context `pattern_builder_theme_write`, which honours
`DISALLOW_FILE_MODS` and the `file_mod_allowed` filter, and answers
`pattern_builder_file_mods_disallowed`.

**The web server can write there.** The file when it exists, otherwise the
nearest folder that does, and the folder as well when the file is to be
removed. The refusal, `pattern_builder_theme_not_writable`, names the place.

**WordPress can write files at all.** Every write goes through
`WP_Filesystem()`, and on a host where WordPress picks a method other than the
direct one and has no connection details for it, that fails however the
folders are owned. The guard sets the filesystem up and answers
`pattern_builder_filesystem_unavailable` when it can't.

`safe_file_write()`, `safe_file_replace()`, `safe_file_delete()` and
`safe_file_move()` are the only functions that touch a theme file or make a theme folder, and each asks the
guard itself, so no caller can go around it. A path in neither theme (a
temporary file, the uploads folder) isn't the guard's business and passes. An operation of several steps
also asks before its first, so it can't stop half-way for a reason that was
knowable at the start: a save before it imports the pattern's images, a
conversion before it writes the file or creates the post, a plugin copy before
the first of its files, a new category before either of its two files, a font before it fetches a face, a template before a
customization is folded, a cloud install into the theme before anything is
downloaded. A cloud install as a *user* pattern still lands where the theme
can't be written; a style variation it carries is reported as refused. An
image a save could not bring into the theme because the guard refused it
refuses the save, where one that could not be fetched is left pointing where it
was.

The same answer reaches a person before they do the work.
`theme_write_status()` is printed into `patternBuilderSettings` as
`themeWrite`. It asks about the `patterns` folder, or the nearest folder above
it when the theme has none yet, since that is all a pattern save needs: a
theme whose own folder belongs to the deploy can still keep a `patterns` folder
that is written to. When patterns can be saved and something else can't, its
`note` names what: `theme.json`, or the folder a template, part, style, font or
image would go into. The browse page shows the refusal or the note as a notice,
and the editor shows the refusal across the top of a theme pattern and locks
Save (`ThemeWriteNotice`), as it does for a pattern file that is a program. When a save is refused anyway,
`PatternSaveMonitor` puts the server's message in place of the editor's own
notice, which since WordPress 7.2 says only that updating failed and to try
again. It does that for a refusal only: this plugin's own, or another 4xx that
comes in plain words. A server error, an answer that isn't JSON and a lost
connection keep the editor's notice and its details.

## Pattern categories

WordPress has no way to declare a pattern category without PHP: a `Categories:`
header names slugs, and a slug nothing registered files the pattern under
Uncategorized. So the theme carries its own. `Pattern_Builder_Theme_Categories`
keeps one file in the active theme, `inc/pattern-categories.php`, and
`Pattern_Builder_Functions_File` makes sure the theme's `functions.php` loads
it. These two are the only PHP Pattern Builder writes into a theme outside
pattern files, and both run with the plugin gone.

### The generated file

The file is generated, whole, every time, from a list of slugs and labels:

```php
add_action(
	'init',
	static function () {
		$categories = array(
			'pricing' => __( 'Pricing', 'my-theme' ),
		);

		$registry = WP_Block_Pattern_Categories_Registry::get_instance();

		foreach ( $categories as $name => $label ) {
			if ( ! $registry->is_registered( (string) $name ) ) {
				register_block_pattern_category( (string) $name, array( 'label' => $label ) );
			}
		}
	}
);
```

Above that sits a comment saying Pattern Builder generates the file, that a
copy changed by hand is left alone, and to register a category of your own
from `functions.php` instead; and the usual `ABSPATH` check.

- **It is made from data, never from anyone's code.** A slug goes through
  `sanitize_title()`, and a name that isn't a slug of its own after that (an
  empty one, `0`, one a filter keeps changing) is dropped. A label has its line
  breaks and control characters turned into spaces and is kept to 200
  characters, since one can come from another site as a collection's title. A
  category with no label gets its slug in words. Cleaning a value that was
  already cleaned changes nothing, which is what lets the file be read back.
  Each value then lands inside a single-quoted PHP string, where
  a backslash and a quote are the only characters PHP reads, and both are
  escaped. Nothing is written into a comment. A label of `?>`, `*/`, `<?php`,
  `$var` or `' ); evil(); //` comes out as those characters in a string.
- **Labels are translatable with the theme's text domain**, read from the
  `Text Domain` header of its `style.css`. A theme that names none gets its
  labels as plain strings: a domain it never declared would be a guess. When it
  gains one, the next category added rewrites the file with it.
- **It registers on `init` from a closure**, so there is no function name for
  two themes to collide over, and loading the file twice hooks two closures of
  which the second finds everything registered.
- **It never overrides a registration.** A category something registered
  earlier keeps its label. A child theme's `functions.php` runs before its
  parent's, so when both declare a slug the child's label is the one used, and
  nothing warns.
- **It needs only WordPress.** The plugin never includes the file itself. The
  theme does.

### Reading it back

The list has to be read to add to it, and the file is the only place it is
kept: nothing is mirrored into the database. `declared()` reads the file as
text and never runs it. The lines between the fixed opening and the fixed
ending are matched one by one against the one shape the generator writes, the
file is generated again from what was matched, and the result has to equal the
file byte for byte. Anything else, down to a changed space, was changed by
hand, and `plan()` and `add()` answer `pattern_builder_categories_file_edited`
without writing: the file is never half-rewritten, and a person who has taken
it over keeps it. The refusal says to register the category there or in
`functions.php`. A file that couldn't be read, or a line the matcher failed on
rather than didn't match, is a different answer,
`pattern_builder_categories_file_unreadable`: it says nothing about whether
anyone changed the file, and the next attempt may succeed. Parsing arbitrary PHP was the alternative, and it can't be
done reliably; a second copy of the list in an option was the other, and it
would have been a mirror.

A file written without a text domain is recognised as generated when the theme
has one by now, and the other way round, since the domain is read from the file
itself for that comparison.

**Nothing is ever taken out.** A category no pattern uses is harmless, and one
a person added on purpose isn't Pattern Builder's to prune. Adding a slug the
file already declares keeps the label it has.

### The line in `functions.php`

```php
require_once __DIR__ . '/inc/pattern-categories.php';
```

`__DIR__` makes it the file beside this `functions.php`, so in a child theme it
is the child's, it works inside a namespace, and it calls no function. It is
not wrapped in `file_exists()`: the file is written before the line is, nothing
here deletes it, and a deploy that lost it should fail where someone will see
it rather than quietly lose the categories.

`with_require()` takes the file's source and answers the source to write. It
reads the file with PHP's tokenizer (`token_get_all()` with `TOKEN_PARSE`,
which also runs PHP's parser over it, so no process is spawned to lint) and
does one of four things:

| The file | What happens |
|---|---|
| Missing, empty, or only white space | A minimal one is written: the opening tag and the line. |
| Already has a statement that loads the file | Nothing. See below for what counts. |
| Larger than 256 KB (`MAX_BYTES`) | Nothing is changed, and the person is given the line to add: tokenizing costs many times a file's size in memory. |
| Anything else that parses | The line is added, on a line of its own, and nothing else changes. |
| A file the line can't be placed in with certainty | Nothing is changed, and the person is given the line to add. |

**What counts as already loading it** is deliberately narrow, because the two
mistakes aren't alike. A line wrongly taken for one that loads the file costs
the category on the next request, with nothing said. A line wrongly not taken
for one costs a second load of a file that is harmless to load twice. So it has
to be a `require`, `require_once`, `include` or `include_once` that is a
statement of its own at the top level of the file (not inside a function or a
condition, which may never run, and not after a top-level `return` or `exit`),
whose path is this theme's own folder followed by exactly
`/inc/pattern-categories.php`: `__DIR__`, `dirname( __FILE__ )`,
`get_stylesheet_directory()`, `STYLESHEETPATH`, or `get_theme_file_path()` with
the path as its argument. `get_template_directory()`, `TEMPLATEPATH` and
`get_parent_theme_file_path()` count too, except in a child theme, where they
name the parent's folder. A comment isn't a statement. A path in pieces, in a
variable or in another folder doesn't count.

One case reading can't settle is settled by what happened: when the file has
such a line, `functions.php` ran in this request, the generated file was there
before this request wrote anything, and it still wasn't loaded, the line isn't
one that runs. `add()` then answers `manual` with the instruction, as for a
file it left alone. On the very first add there is nothing yet to have been
loaded, so that case falls to the standing notice on the next page.

**Where the line goes.** At the top: after the opening tag, the file's header
comment, and any `declare`, `namespace` and `use` lines, which PHP requires
come first. The end of the file is where a person might put it, but the end is
where a closing `?>`, markup after it, or an early `return` can leave a line
that never runs, silently. The top has no such case, and what the file does
afterwards can't affect a line that only hooks `init`. A comment that opens the
file counts as its header when a blank line follows it; one that sits directly
on a function is that function's, and the line goes above it. The line takes
the file's own line endings, and a byte order mark stays where it was. It is
never indented, being a statement at the top level, so tabs and spaces don't
come into it.

**The check before writing.** The changed source has to parse; it has to now
contain a statement that loads the file; and its tokens, white space aside,
have to be the original's with the line's five tokens added at the one place
and nothing else different.

The parser is not the compiler, and one thing parses that doesn't compile: a
statement above `declare( strict_types=1 )`. So the line is never placed above
a `declare`, whatever else is true of the file.

**What is left alone**, with `pattern_builder_functions_php_left_alone` as the
reason: a file with a syntax error, one that doesn't begin with `<?php`, one
whose code is inside `namespace { }` brackets (where a statement outside them
is a fatal error, and which block it belongs in isn't Pattern Builder's to
choose), one whose `declare`, `namespace` or `use` line ends in `?>` or a block
rather than a semicolon, one whose opening lines share a line with other code,
and one over the size limit. The
generated file is still written, so the category is there the moment the line
is. `add()` answers with `functions` set to `manual` and the message as
`notice`, which the Categories control shows; and until something loads the
file, `unloaded_notice()` puts the same instruction on the browse page, through
`categoriesNote` in `patternBuilderSettings`.

**A theme that loads `inc/*.php` in a loop** can't be recognised by reading it.
Two things cover it. When the generated file already exists and ran in this
request (`is_loaded()` asks `get_included_files()`), `functions.php` isn't read
at all, whatever loaded it. And on the first add, when there is nothing yet to
have been loaded, the line is added anyway: `require_once` skips a file the
loop already loaded, and if the loop comes second the file runs twice, which is
harmless by construction.

Both writes go through `safe_file_replace()` and so through
`guard_theme_write()`, and `plan()` asks the guard about both files before
either is written. `functions.php` runs on every request, so half of one is a
site that is down: the new contents are written to a file beside it and renamed
over it, which a reader sees as the old file or the new and never part of
either, and the file keeps the permissions it had. Where the rename can't be
done (the folder can't be written, the file belongs to another user, the host
writes over FTP) the file is written in place, read back, and put back as it
was if what is there isn't what was written. Either way the bytes are read
back and compared. `add()` holds a lock for the length of an add, so two at
once don't each read the list before the other has written it. They go into the active theme only: under a child theme, the
child's `inc/pattern-categories.php` and the child's `functions.php`. The
parent's are never read for this, and WordPress loads both `functions.php`
files, so a parent's own generated file keeps working.

### What adds a category

- **The Categories control** of a theme pattern (`PatternCategoriesControl`)
  suggests the registered categories, and a name that matches none is offered
  as `Add "Pricing" to the theme`. Choosing it calls
  `POST /pattern-builder/v1/categories` (`edit_theme_options` and the REST
  nonce), which adds the category and answers with every registered category,
  so the token shows its label at once; core's own list is fetched again
  behind it. A user pattern's control is unchanged: its categories are terms,
  which the taxonomy creates as they are named.
- **Move to theme.** A user pattern's categories are `wp_pattern_category`
  terms, and a theme file can only name a slug. `convert_user_pattern_to_theme()`
  declares each one nothing registers, under the term's name, and asks `plan()`
  first so a category that can't be declared stops the conversion before the
  file is written.
- **Copy to theme.** A plugin pattern's categories are registered by that
  plugin and would go when it does, so `copy_plugin_pattern()` declares them in
  the theme with the labels the registry has, for the pattern and for each one
  it places. Three kinds are not brought: WordPress's own; one the active theme
  or its parent registers in its own files, which `registered_by_the_theme()`
  finds by reading them for literal `register_block_pattern_category()` calls;
  and one nothing registered, which has no label to bring. A category
  registered under a name that isn't a slug can't be carried by the file, and
  the copy answers with those under `categoriesLeft`.

Each of these asks `plan()` before its first write and calls `add()` only once
the pattern is written, so a pattern that couldn't be stored leaves no category
behind.
- **A collection installed into the theme**
  ([`collections.md`](collections.md)).
- **An agent**, through `newCategories` on `create-pattern` and
  `update-pattern` ([`abilities.md`](abilities.md)).

`lacking()` is what the first two ask: the slugs nothing registers, plus those
only this plugin registers on a collection's behalf, which a theme has to
declare to keep.

**On multisite** a theme's files are shared by every site that uses the theme.
A category one site's administrator adds is declared in that shared file and so
registered on every one of those sites, and the line in `functions.php` is
theirs too. That is what a theme file is, and the same is true of a pattern
saved into it, but a category shows in each site's inserter once a pattern uses
it. `edit_theme_options` is a site-level capability, so this reach doesn't need
a network administrator.

## Converting between theme and user

A pattern has an address, and the address depends on where it's stored. A theme
pattern is placed with `core/pattern` and its slug. A user pattern is placed
with `core/block` and its post ID. Converting one into the other changes which
of the two can reach it, so everything that placed it has to follow. A slug
nobody registers and an ID whose post is gone both render as nothing, with no
error, which is why a conversion that only moved the pattern looked fine until
someone opened the page.

`Pattern_Builder_References` does the following. `places()` finds every direct
reference to an address: rows of any post type and status except revisions
(pages, user patterns, Site Editor customizations), the pattern, template and
template part files of the active theme and its parent, and the patterns a
plugin registered. `repoint_everywhere()` rewrites the rows and the active
theme's files, and refuses, before touching either, when a parent theme's file
holds the reference.

**The rewrite is on text, not on parsed blocks.** `repoint()` matches the
reference comment and replaces that comment alone, so the PHP in a pattern file
and markup the block parser wouldn't round-trip are both still there, byte for
byte, afterwards. The `content` attribute has the same shape on both blocks, so
the slots a place fills move across untouched, along with every other
attribute. This is the one write to a theme file that doesn't go through
`update_theme_pattern()` or `Pattern_Builder_Template_Store`, for the same
reason the 1.x migration's doesn't: those doors read a pattern by running it and
write back what it rendered, and all that's wanted here is one comment changed.
It can't put PHP into a file, since the attributes are written by
`serialize_block_attributes()`, which escapes `<`.

Rows are written with `wp_update_post()`, so each gets a revision and
the save hooks fire for whatever caches the page. Two details matter there. The
content is slashed first, because `wp_update_post()` unslashes an array and
block attributes are full of `\u003c`. And kses is off for the duration: an
administrator on multisite has no `unfiltered_html`, and moving one comment
shouldn't cost a page the rest of its markup.

**User to theme rewrites everything it can reach**, the active theme's files
included. A theme file that named a database ID ends up naming a slug, which is
the state it should have been in. `convert_user_pattern_to_theme()` writes the
file, then repoints, then deletes the post, so at every point each reference
names something that exists. What it can't reach stops it: a parent theme's
file or a plugin's pattern that places the post would be left naming a post
that is gone, so `blockers()` names them and the conversion answers
`pattern_builder_unreachable_place` before anything changes. The pattern's
categories come with it: the terms nothing registers are declared in the theme
([above](#what-adds-a-category)), after everything that could refuse the
conversion has been asked and before the file is written.

**Theme to user is refused while the theme places the pattern.** A theme file
rewritten to `core/block` would name a database ID no other site has, so the
theme would stop travelling. `blockers()` names the pattern, template and
template part files that reference the slug, the parent theme's among them, and
any plugin pattern that does (nothing here can rewrite one of those), and
`convert_theme_pattern_to_user()` answers `pattern_builder_theme_places_pattern`
before anything changes. Rows are repointed once the post exists, and the file
is deleted last.

**Sync status belongs to the pattern, not to the reference.** A `core/block`
follows its post whatever `wp_pattern_sync_status` says; the status decides
what the inserter inserts, and neither core's render callback nor its edit
component reads it. So the status carries over with the pattern as it always
did, and references are repointed whatever it is.

**The editor has to catch up too.** `GET /pattern-builder/v1/conversion` answers
what a conversion would touch, and `usePatternConversion` asks it first: a pattern
nothing uses converts straight away, and anything else gets
`PatternConversionDialog`, which lists the places or the blockers. The route
answers with the guard's refusal instead when the theme can't be written.
Afterwards
`syncEditorAfterConversion()` brings the editor's own copies into line with the
`repointed` list in the response. A post open in the same editor with unsaved
edits holds its blocks as an edit, which would save the old reference back, so
`repointBlocks()` makes the same move on those blocks. The pattern lists are
re-read. The slug joins or leaves the list of synced slugs the runtime was
loaded with, because the runtime flattens a `core/pattern` whose slug isn't on
it. And the pattern as it was comes off the editor's history, so Back goes to
wherever it was opened from.

What isn't followed: revisions and autosaves, which are history; block widgets
and markup kept in options or post meta; and themes that aren't active.

## Deleting, duplicating and renaming

These three stand on the same finding of instances a conversion does, and none
of them rewrites a place that uses the pattern.

**Delete asks first only when the pattern has instances.** A deleted pattern's
slug or post ID resolves to nothing, so every place that used it shows nothing
where it was, and that is what the person is asked about; the places themselves
are left as they were written. `Pattern_File_Store::delete_pattern()` is the
one method behind it, for a theme pattern's file and a user pattern's post. It
deletes a pattern nothing places. One that is placed it deletes only when told
the caller has confirmed, and otherwise answers
`pattern_builder_pattern_in_use` (409) carrying the instances. A plugin's
pattern is refused: there is nothing of this site's to delete.

Nothing blocks a delete the way the theme's files block a theme-to-user
conversion. That refusal exists because the conversion would write a database
ID into a theme file; a delete writes nothing, so a template or another pattern
file that places the pattern is an instance like a page is, reported and
confirmed. Instances are counted as `places()` counts them, so a draft or a
trashed page that places the pattern is one.

Two routes carry it. `GET /pattern-builder/v1/instances` takes the same `type`
and `id` as the conversion route and answers `files`, `plugins`, `posts` (the
first ten) and `postTotal`, in the shapes that route uses and with no
filesystem paths; it reads and changes nothing. A file of the parent theme's
carries `theme`, its slug, since the active theme can hold a file at the same
path. For a theme pattern that could not be deleted at all, because its file is
the parent theme's or the theme can't be written
([above](#writing-to-the-theme)), it answers that refusal instead, so nobody is
asked to confirm a delete that would then fail. It is for whoever may delete
the pattern: `edit_theme_options` for a theme pattern, and for a user pattern
whoever may delete that post, so an Editor is asked about the user patterns an
Editor can delete. A post the asker may not read is counted in `postTotal` and
not named, so the count stays true and no title is shown to someone who could
not have opened the post. The conversion route's answer is built from the same
`instances()`. `DELETE` on the theme pattern
route takes `confirmed`, and without it answers the same instances in the
error's data, so a pattern that came into use between the question and the
delete is still asked about. The parameter is not core's `force`, which on a
`wp_block` chooses between the Trash and deleting and is sent as a matter of
course by clients that mean nothing more than that.

A user pattern is deleted through core's own `wp/v2/blocks` route, as it always
was, because no core route is intercepted. So for a user pattern the question
is the client's to ask, with the instances route; `delete_pattern()` enforces
it for callers on the server. `usePatternActions` asks the instances route
for either kind, deletes straight away when the answer is empty, and otherwise
shows `PatternDeleteDialog` before deleting with `confirmed`.

**Duplicate keeps the kind.** `POST` to the collection with `duplicateOf` makes
a theme pattern from a theme pattern, through `update_theme_pattern()`, and a
user pattern from a user pattern, through `create_user_pattern()`;
`Pattern_File_Store::duplicate_pattern()` does both. The answer is the new
pattern as the collection lists it. Duplicating a theme pattern takes
`edit_theme_options`; duplicating a user pattern takes what creating a
`wp_block` and reading that one take, and only a user pattern the library
lists is duplicated, so a draft or a trashed one is not found. The copy is
titled `%s (Copy)`, the words core's editor gives a duplicate, unless the
request sends a `title`. The string is this plugin's own to translate, because
core ships its copy only to JavaScript. A theme copy is named after its
original with `-copy`, and `unused_theme_name()` numbers it until neither a
pattern nor a file has the name, since a file in the way would otherwise be
written over. It is always named in the active theme's namespace: a copy of
`studio/heroes/hero` is `{theme}/hero-copy`, because a three-segment name is a
cloud name and the copy is not on the cloud.

Every header is carried, the preserved comment lines among them, but two, and
the same two are left off a user pattern's copy. The
`Cloud:` reference is dropped: it names the original's copy on the cloud, and
two local patterns answering to one cloud pattern would each update it over the
other. An `Origin:` naming a cloud pattern is kept, because whose work a
pattern started as is as true of the copy. An `Origin:` with a scheme is
dropped, because `plugin:` is how `find_copy_of_plugin_pattern()` recognises
the site's one copy of a registered pattern, and a second pattern carrying it
would make that ambiguous.

The content is the pattern as it was last saved. Images it points at elsewhere
are not imported, and links to the theme's own files go back to the calls they
were. Localization is all or nothing: the copy of a file that holds any
localized string is written with every string localized, including ones the
original had left plain, and the copy of a file that holds none has none. A
file that holds any other PHP is not duplicated
(`pattern_file_has_custom_php`), for the reason it is not saved: the pattern
in hand is the output of one run, and a copy of that is not a copy of the file.
A plugin's pattern is refused and pointed at `fromPlugin`, which already copies
one into the theme.

**Rename changes the title only**, as WordPress's own Rename does. A theme
pattern's slug is its address and a user pattern's post ID is, and neither
moves, so nothing needs repointing. An update whose only difference from the
pattern on disk is its title goes through `update_theme_pattern()` with
`title_only`, which rewrites the `Title:` line as text and leaves every other
byte of the file alone. A whole write would do more than rename: it re-renders
the file, so it would flatten localized strings unless asked to localize, and
import the images the pattern points at. It is also why a file that is a
program can be renamed though it can't be saved.

What keeps the title inside the header is a comparison of the file before and
after, token by token (`token_get_all()`): the two must be the same program
but for the text of one block comment, which must still be a closed block
comment. `header_value()` alone would not do. `get_file_data()`, and so the
rename, reads `Title:` from a `//` or `#` line as readily as from a docblock,
and on such a line `?>` ends the PHP and whatever follows it is the file's
output or its code; and a title sharing a line with the comment's closing would
take the closing with it. Either way the comparison fails, the rename falls to
the whole write, and that writes the header afresh or refuses the file as a
program.

A user pattern is renamed through core's route, which leaves its slug alone. An
update that changes anything else is a whole write as before. One that sends a
different `name` still moves the file, as the Slug field offers, and
repoints nothing; it is asked for first (`guard_slug_change()`), because the
old file has to be one that can be deleted and must not be a program, of which
the new file would hold one run's output while the code was deleted.

## Names

A pattern installed from the cloud keeps its cloud name,
`{handle}/{collection}/{pattern}`, and `Pattern_File_Store` writes it to
`patterns/{handle}/{collection}/{slug}.php`. The theme scan is therefore
recursive: core reads `patterns/` to unlimited depth, so a nested file is a
pattern WordPress registers with no help from us, and two accounts' `hero`
patterns stop overwriting each other. `Synced_Patterns` finds the `Synced:`
header in the same files the same way — any depth, through core's
`theme_block_pattern_files` filter — because a registered pattern it misses is
inserted as a copy whatever its header says. The theme's own patterns keep the
flat layout every theme uses; `path_for_name()` is the one place that decides.

A bare name is namespaced at the one door every theme-pattern write goes
through (`Pattern_File_Store::update_theme_pattern()`, via `namespaced_name()`)
rather than at each caller. WordPress registers a pattern under whatever its
`Slug:` header says, so a bare name registers something no `core/pattern`
reference can reach — and an unresolved reference renders as nothing rather
than as an error.

## What a pattern file carries

Writing a theme pattern rebuilds its file. `build_pattern_file_metadata()`
composes the header out of the pattern's own fields, and
`Abstract_Pattern::FILE_HEADERS` is the one list naming them, so the read and
the write cannot drift apart. That is lossless for a file the plugin wrote, and
lossy for every other one: `get_file_data()` can only extract headers it is
asked for by name, so the `@package` block a theme conventionally carries is
invisible to it and used to disappear on the first save.

`additionalMetadata` holds the rest of that comment verbatim — every line
`is_recognised_header()` says is not a header, stripped of its leading `*`, in
the order it was written. Preserved rather than parsed, because a docblock tail
is freeform: tags, a note to the next reader, a license paragraph. A user
pattern has no file and so always has an empty one, and nothing carries it to
the cloud, where a tag naming this theme would be wrong in anybody else's.

The value is free text from the editor written into a PHP comment, so the
writer breaks apart the one sequence that escapes one rather than refusing the
save. Every other header is free text too — a title, a description, a keyword
arriving from an agent — so `header_value()` breaks the same sequence in each,
and also puts each on one line, since a newline would start a header of its own.
`tests/php/test-pattern-metadata.php` asserts that what lands on disk
tokenizes to an opening tag, a doc comment, a closing tag and literal markup,
and nothing else.

## Pattern files that are programs

A pattern file may be a program. Core reads one by running it and keeping the
output — `WP_Block_Patterns_Registry` includes the `filePath` it registered when
a pattern's content is first asked for — and `Abstract_Pattern::from_file()`
does the same. That is how a theme writes a pattern that changes with the post
it is placed in.

It is also why such a file cannot be written back. What the read produced is a
snapshot of one run, in whatever context that run had: one side of every branch,
every `do_blocks()` call frozen as rendered HTML, every translated string frozen
in one language, every generated URL resolved for this site. Rebuilding the file
from that would put the snapshot where the program was.

`Abstract_Pattern::find_custom_php()` decides, with the tokenizer rather
than a search for an opening tag, and `file_has_custom_php()` asks it about a
file on disk. A file that is an opening tag, a doc comment,
a closing tag and literal markup is one this plugin wrote and can rewrite;
anything else is not. An ordinary comment counts as well — it runs nothing, but
it sits outside the header comment and would be dropped just the same, so the
conservative answer is the safe one. The cost is about the same as the `include`
that already happens for every pattern read.

The exceptions are calls a save writes back itself, so a file carrying them is
still one the plugin can rebuild. A localized write turns a pattern's text into
`<?php echo wp_kses_post( 'text', 'domain' ); ?>`.

A file the theme carries is `Pattern_Builder_Assets::theme_reference()`,
`<?php echo esc_url( get_theme_file_uri( 'assets/images/x.svg' ) ); ?>`. It's
what importing a pattern's images writes, what `find-media` and `add-asset` hand
out, and what every theme save writes back through `restore_theme_file_links()`.
That step runs before the image import and turns each URL of a file in the
active theme or its parent, in a `src`, an `href` or a block's `url` attribute,
back into the call, so the theme's own files are never fetched or copied on a
save. `get_theme_file_uri()` falls back to the parent theme's file, so one call
covers a child theme and its parent. The one exception is a parent's file that
the child also has, which becomes `get_parent_theme_file_uri()` so it keeps
pointing at the copy the pattern showed. Because the save writes these back, the
other ways a theme reaches its own files are accepted too:
`get_parent_theme_file_uri()` with a literal path, and
`get_stylesheet_directory_uri()` or `get_template_directory_uri()` on their own
or joined to a literal path. Theme authors and other tools write those, and a
pattern carrying one opens for editing; its first save respells it as
`get_theme_file_uri()`.

And every theme save runs `restore_home_links()`, which turns each link to a page
of this site, in an `href` or a block's `url` attribute (a navigation link keeps
its address there), into `<?php echo esc_url( home_url( '/about/' ) ); ?>`, or
`home_url()` for the bare home. It leaves a link into WordPress's own
directories (wherever this site keeps wp-content, wp-admin and wp-includes, and
WordPress itself when it is installed below the home), a link with a query
string, and a link to any other site as written: the query string because
`esc_url()` writes its entities differently, so the call would not give back the
same link. A link typed in another case, or with `http://` on a site that has
since moved to HTTPS, is still a link to this site and is restored like any
other. The home link is the one theme authors write by
hand, the commonest PHP in a theme's patterns, and without the save turning the
rendered URL back into the call, opening such a pattern and saving it would
hard-code this site's address into the theme. The match itself is
`Pattern_File_Store::replace_home_links()`, which the cloud export and install
use too, so the links a save restores are the ones that travel as `pbp-home:`
(see [`cloud.md`](cloud.md)).

All of them round-trip: reading the file runs the call, and writing it puts back
a call that renders the same URL or text.

`written_call_shapes()` names those shapes in tokens and `shape_ends_at()`
matches one exactly, down to the identifier in each position. The escape
function is one of `LOCALIZED_STRING_FUNCTIONS`. A theme file call is `esc_url`
around `get_theme_file_uri` or `get_parent_theme_file_uri` with one literal
path, or around `get_stylesheet_directory_uri` or `get_template_directory_uri`
with a literal joined on or nothing. The link call is `esc_url` around
`home_url` with one literal path or none. A variable where a literal belongs, a
different concatenation, a second argument, or any other function fails. A hand-written
`esc_html_e()` is therefore custom PHP, correctly, and so is the same `esc_url`
reaching for a directory that is not the theme's: the string would survive the
round trip but the call around it would not.

Getting this list wrong is not a quiet failure. A pattern the plugin wrote
itself, read back and misjudged, becomes a pattern the plugin refuses to save,
and since the same shapes check every write (below), a writer whose output
drifts from them has its writes refused at once. So the shapes here and the
strings the writers produce have to be changed together, and
`test_the_plugins_own_php_still_writes()` holds them to each other.

**A write is followed by a read, so the file has to be forgotten first.** A save
answers with the pattern as it now is, which means running the file that was
just written — and PHP will hand back the file as it *was*, from the stat cache
and from opcache, which under the usual `validate_timestamps` does not look at
an mtime again for a second or two. `forget_compiled()` drops both after every
write. Without it a save appears not to have taken: the response, and anything
read in the moment after it, describe the markup that was replaced.

`hasCustomPhp` carries the answer through the REST response and an agent's pattern
summary, and `refuse_if_file_has_custom_php()` turns it into a 409 at both
`update_theme_pattern()`, before anything has been imported or localized, and
`update_theme_pattern_file()`, so no later caller can route around it. A pattern
with no file yet is a creation and passes. In the editor the pattern still opens
and still previews; `usePatternCustomPhpSaveLock()` takes the Save button away and
`PatternPhpNotice` says why, in the sidebar and on the browse screen, because a
save that fails at the server costs whatever was typed first.

What this does not do is let anyone edit such a pattern. The file is the place
to edit it, and a source editor inside the plugin would have to be gated on
`edit_themes` rather than the `edit_theme_options` every other write here uses —
a different capability, which a multisite site administrator does not have.

**No write makes one, either.** The guard above keeps the plugin from
overwriting a program; this keeps it from writing one. Markup goes into the file
whole, after the header closes, so PHP in it would run on every render, and
`edit_theme_options` would become the power to run code, which WordPress keeps
behind `edit_themes` and a site can switch off entirely with
`DISALLOW_FILE_EDIT`. So `update_theme_pattern_file()` runs `find_custom_php()`
over the bytes it is about to write and refuses with `pattern_has_custom_php`,
a 400 quoting what it found.

It checks the finished file rather than any one field, so every input and every
caller is covered at once, and so are the plugin's own writers.
`create_localized_string()` and `theme_reference()` put text inside
single-quoted PHP strings and escape the backslash as well as the quote; a
string that ended early would leave code behind it that fails the shapes like
any other. The tokenizer is the same one the later `include` uses, so short
tags and the echo tag are judged as PHP will judge them.

Raw PHP in markup is refused, not rewritten. Legitimate block markup never
carries an opening tag — a code block stores PHP HTML-escaped — so one is either
the plugin's own call or someone writing PHP, and a refusal tells them which.
No capability lifts it: on a single site every administrator holds
`edit_themes`, so an exception there would reopen the hole for any agent working
as one. A pattern that needs a value computed at render belongs in a block or a
binding, or in a new shape added to `written_call_shapes()` in code.

## Templates and template parts

Templates and template parts are files too, and the same rule holds for them:
the theme's file is what Pattern Builder writes, and nothing it writes lands
anywhere else. They are reached only through the abilities
([`abilities.md`](abilities.md#templates-and-template-parts)); there is no
editing surface for them here, because the Site Editor already is one.

`Pattern_Builder_Template_Store` is the one door, the way
`update_theme_pattern()` is for patterns. It asks the guard
([above](#writing-to-the-theme)) before anything changes, a customization
included, and writes only into the active theme's template folders
(`get_block_theme_folders()`, so a theme still on `block-templates/` keeps
them), refuses a slug that is not a flat lowercase
filename, and refuses `<?` on the bytes about to be written: a template file is
read as text and never run.

**Core keeps a second copy of a template, and the store has to decide what to do
with it.** A Site Editor save is a `wp_template` or `wp_template_part` row filed
under the theme, and it renders in place of the file with nothing on disk to
say so. So the store reads in core's order (customization, then the active
theme's file, then the parent's, then a template a plugin registered) and a
write that lands in the file removes a customization of the same slug, as the
Site Editor's own reset does. The caller read the customization and edited it,
which the update's `expectedHash` proves, so the row goes and its content is
the file. Its title, and a part's area, go into `theme.json` unless the caller
set them, since a part made in the Site Editor keeps its area nowhere else; they
are recorded before the row goes, and the row stays, with a warning, when they
could not be. A theme with no `theme.json` is given one for them. Only the row's
revision history is lost. A slug the template hierarchy reaches on its own, one
of WordPress's own types or one narrowed to a post type, a term or a page
(`single-product`, `page-about`), is never recorded as a custom template: it
keeps the title WordPress gives it. A part's entry always names an area, since
core reports an entry without one as unsupported on every listing.

**The store reads for itself rather than through core**, for two reasons that
look alike. Core lists a theme's template files once per process
(`_get_block_templates_paths()` keeps a static list per folder) that nothing a
plugin can call clears, so a template written during a request would not show to
a read later in the same request. Core's `theme.json` reader is cleared by
`wp_clean_theme_json_cache()`, which the plugin's own writes call, but it hands
back the merged whole rather than each theme's own list, and the store needs the
parent's and the child's apart to lay one over the other (below). And core's
reader inserts hooked blocks into a file's markup, which a write would then
store. So the store scans the folders and reads `theme.json` itself, child over
parent, and returns a file's bytes as they are.

A template's title and post types, and a part's title and area, live only in
`theme.json` (`customTemplates`, `templateParts`), so that is where the store
records them, rewriting the file only when an entry changes. Core lays a child
theme's list over its parent's by position (`WP_Theme_JSON::merge()` is an
`array_replace_recursive()`), so an entry appended to a child's shorter list
would land on one of the parent's. The store reads the lists that way and
writes the whole effective list into the active theme's file, which reads back
as itself. Deleting removes
the active theme's file, any customization and, when nothing of the slug is left
to render, that entry. It refuses the last `index.html`, without which WordPress
stops treating the theme as a block theme. A template a plugin registered is read-only, as a plugin pattern is.

## Previews

`Pattern_Builder_Preview` renders a pattern as a whole page with the site's
styles: `standalone` on its own, `page` inside the resolved page template, and
either one against a bundled lab theme through the route's `theme` parameter.

The route asks for `edit_posts`, which the agent calling `render-pattern` has
and the browser it opens the URL in usually does not. So `render-pattern` also
hands back signed URLs from `signed_url_for()`: an `expires` timestamp an hour
out and a `token` that signs the pattern id, context, theme and expiry with a
key derived from the site's salts. `can_preview()` accepts that token in place
of the capability for exactly those parameters; carried to another pattern or
context, altered or expired, it grants nothing, and changing the salts revokes
every link handed out. The `noindex` and frame-ancestors headers apply the same
either way.

`find()` resolves what to render in the order the site owns them — a numeric id
as a `wp_block` post, then the theme's own files, then the registry — which is
what lets the browse grid draw a tile for a plugin pattern the same way it
draws one for a theme pattern.

Every render needs a post to exist, so a stand-in is primed into the object
cache for one request and never written. Two things make it work:
`core/post-content` checks `$block->context['postId']` and refuses without it,
then calls `get_the_content()` with no arguments, which reads the *global* post
and the `$pages` globals `setup_postdata()` fills. `supply_the_page()` satisfies
the first and `pose_as_a_page()` the second.

The page context poses as a page whose content *is* the pattern, so the
template's `core/post-content` renders it; the pattern's own, if it has one,
meets core's `$seen_ids` guard and renders nothing.

`render_blocks()` is why the other contexts pose as well, and it is not a
nicety. A tile is drawn on a front-end request to `tile_base()` —
`home_url( '/' )` — and `serve_tile()` runs on `template_redirect`, by which
point WordPress has queried the front page and set the global post. Core's
`render_block()` seeds `postId` and `postType` context from that global, so a
pattern carrying `core/post-content` passed the block's guard and then drew the
site's home page inside itself, in every tile of every such pattern. Posing puts
`stand_in_content()` there instead: filler that says it is filler, because a
pattern is a layout and an empty column shows less of one than filler does.

### Lab themes (`themes/`)

Two block themes ship with the plugin and nothing registers or activates them:

- **`blank-theme`** — no presets, no styles, templates that constrain nothing,
  so a pattern rendered against it shows what the pattern itself does. It needs
  a `functions.php` because `theme.json` cannot make a theme blank on its own:
  `settings.color.defaultPalette: false` hides core's colors from the picker
  but does not stop `--wp--preset--color--vivid-red` being emitted, so core's
  presets are emptied through `wp_theme_json_data_default` instead.
- **`opinionated-theme`** — the worked example of `references/design-system.md`,
  with the safe slugs at values that are nobody's defaults, so a pattern
  referencing them correctly looks *different but right* and one hard-coding a
  hex looks wrong. Opinionated and deliberately not broken.

A pattern that renders correctly in both travels. The swap filters
`stylesheet`/`template` and their directories for one request and registers the
plugin's themes directory as a theme root. A bundled theme exposes
`{slug}_boot()`/`_unboot()` because `require_once` runs a file once per process.

## Migration from 1.x

`Pattern_Builder_Migration` runs once on upgrade: it rewrites `wp:block` refs
pointing at the old `tbell_pattern_block` mirror posts to `wp:pattern` slugs, in
post content and the active theme's pattern files, *while the mirror rows still
exist as the ID→slug map*, then deletes the rows and the old capabilities.

The mirror rows are the only record of what each reference should become, so
they go last, and only once every file of the active theme's that holds one has
been written. The upgrade asks the guard ([above](#writing-to-the-theme)) about
each such file, writes them, and holds itself back if the guard refuses one or
a write fails after all: the report carries `blocked`, the reason, and
`blocked_files`, each file with its references and the slug each becomes; the
mirror rows and the stored version stay; and a notice says so on every admin
screen, with those changes spelled out so the theme can be corrected where it
is edited and deployed. Post content is rewritten either way, since a row needs
no file and rewriting one twice changes nothing. A held upgrade tries again
when an administrator opens an admin screen, no more often than every five
minutes and never on an AJAX, cron or REST request, and stores its report again
only when it differs.

A parent theme's file is never rewritten. Each is recorded in the report's
`left_files` with the references it holds and the slug each becomes, and named
that way in a notice that stays until someone follows its dismiss link, so the
parent can be corrected at its source. One whose pattern the active theme has
its own file for is left out, since that file is the one in use.

On multisite the theme's files are shared and the mirror rows are not: each
site has its own, with its own IDs. Each site's upgrade applies its own map to
the shared files, so a reference one site's 1.x wrote into a file is rewritten
correctly by that site's upgrade, and wrongly if another site upgrades first
and happens to have a mirror row of the same ID. Nothing in a file says which
site wrote a reference, so the upgrade can't tell. A network where more than
one site edited the same theme under 1.x should upgrade from the site that
edited it first, or check the theme's pattern files afterwards.

A site already on 2.x runs one step per version instead, keyed on
`PATTERN_BUILDER_VERSION`. The step for 2.4 declares in the theme the collection
categories earlier versions registered themselves
([`collections.md`](collections.md)). It writes to the theme, so it runs under
the same terms as the upgrade above: when someone who may edit the theme opens
an admin screen, never on an AJAX, cron or REST request, and no more often than
every five minutes. Where the theme can't take it the stored version stays, the
plugin goes on registering those categories as it did before, and a notice on
every admin screen names them, says they would go with the plugin, and gives
the reason, until a later attempt succeeds or the theme registers them itself.

## Code map

### PHP (`includes/`)

| Class | Job |
|---|---|
| `Pattern_Builder` | Singleton bootstrap; requires and wires every component. |
| `Pattern_Builder_Entity` | The rowless `pb_pattern` post type. |
| `Pattern_Builder_REST_Patterns_Controller` | String-ID CRUD for theme patterns; the collection also lists `wp_block` so one request paints the library, and answers `?source=plugin` with the registered ones. A create with `duplicateOf` duplicates a pattern, and a delete of a pattern in use waits for `confirmed`. |
| `Pattern_File_Store` | The file pipeline: theme scanning, the registry read behind the Plugin tab, header round-trip, image import/export, conversions, delete and duplicate, cache flushing. |
| `Pattern_Builder_API` | `POST /pattern-builder/v1/process-theme` (bulk localize / import images), `GET /pattern-builder/v1/conversion`, what converting a pattern would touch, `GET /pattern-builder/v1/instances`, where a pattern is placed, and `POST /pattern-builder/v1/categories`, which adds a pattern category to the theme. |
| `Pattern_Builder_Theme_Categories` | The theme's generated `inc/pattern-categories.php`: generating it, reading it back, adding to it. See [above](#pattern-categories). |
| `Pattern_Builder_Functions_File` | The one line in the theme's `functions.php` that loads that file, and where it may go. |
| `Pattern_Builder_Admin` | Appearance → Pattern Builder: the browse grid and the edit-mode boot. |
| `Pattern_Builder_Editor` | Enqueues the management bundle on block-editor screens. |
| `Pattern_Builder_Site_Editor` | WordPress 7.2's entity actions and fields for the Site Editor's Patterns list, and the script modules behind them. See [above](#the-site-editors-patterns-list). |
| `Pattern_Builder_Preview` | Whole-page renders, the lab-theme swap, and the grid's tiles. |
| `Pattern_Builder_Assets` / `Pattern_Builder_Fonts` | The images and typefaces a pattern can point at. |
| `Pattern_Builder_Theme_Json` | One load/save/edit door over the two places a theme.json-shaped config lives. |
| `Pattern_Builder_Theme_Styles` | The `styles` half: deep merge, the `css` refusal, the report of what core's schema dropped. |
| `Pattern_Builder_Block_Style_Variations` | The theme's `styles/*.json` partials. |
| `Safe_Css` | The safe subset of literal CSS a variation may carry. See [`cloud.md`](cloud.md). |
| `Pattern_Builder_Markup_Checks` | The failures PHP can see and every one of them silent at render. |
| `Pattern_Builder_Template_Store` | The theme's templates and template parts: resolved as core resolves them, written only into the active theme. See [below](#templates-and-template-parts). |
| `Pattern_Builder_Template_Checks` | The markup checks, plus what a theme file may not carry and what will not travel with it. |
| `Pattern_Builder_Usage` | Where a pattern is used: the patterns, templates, template parts and posts that place it, directly or through another pattern. See [`abilities.md`](abilities.md). |
| `Pattern_Builder_References` | Every place that names a pattern, the rewrite that points them at its new address when it's converted, and the instances a delete asks about. See [above](#converting-between-theme-and-user). |
| `Pattern_Builder_Migration` | The one-time 1.x upgrade, and the step per version after it. |
| `Pattern_Builder_Security` / `Pattern_Builder_Localization` | The guard on every theme write and the path-validated filesystem helpers behind it; pattern localization. |
| Vendored runtime | `Pattern_Block`, `Pattern_Resolver`, `Block_Markup`, `Inner_HTML_Processor`, `Synced_Patterns`, `Editor_Support`. |

Cloud classes and abilities have their own documents.

### JavaScript (`src/`)

Three classic webpack bundles:

- **`PatternBuilder_EditorTools`** — every block-editor screen: the sidebar,
  the one panel of settings for `pb_pattern` and `wp_block`, the panel a block
  of a pattern gets, the question a save may ask, and the save monitor.
- **`PatternBuilder_Runtime`** — the vendored content runtime, enqueued only
  when this plugin owns it.
- **`PatternBuilder_Admin`** — the browse grid, and the edit-mode boot of
  core's edit-post editor: `wp.editPost.initializeEditor` pointed at the
  entity, a `history.replaceState` guard (the editor believes it lives at
  post.php and rewrites the address bar; a string id would 404 there), and a
  `MainDashboardButton` fill whose Back button returns to the `back` URL.

Two script modules, built by the second of the two configurations
`webpack.config.js` exports (`--experimental-modules` is what makes there be
two):

- **`site-editor/pattern-actions`** — registered as
  `@pattern-builder/pattern-actions`: the JavaScript half of the actions on the
  Site Editor's Patterns list, and of a theme pattern's own in its editor. See
  [above](#the-site-editors-patterns-list).
- **`site-editor/pattern-settings-fields`** — registered as
  `@pattern-builder/pattern-settings-fields`: the JavaScript half of a theme
  pattern's settings. See [above](#on-wordpress-72-the-editors-own-fields).

A module entry is a line in that configuration's `entry` and a line in
`Pattern_Builder_Site_Editor::MODULES`. The module configuration waits for the
classic one, because the classic build empties the build directory before it emits and
would otherwise take the modules with it. It swaps the stock dependency
extraction for `scripts/script-module-externals-plugin.js`, since
`@wordpress/scripts` has no way to give a module a classic WordPress package;
the asset file it writes has the shape of core's own module asset
files — classic handles under `dependencies`, script modules under
`module_dependencies`, and a `version`.

Supporting modules: `src/site-editor/` (`pattern-item`, `settings`), `src/admin/` (App, PatternBrowser, editor-boot),
`src/cloud/` (see [`cloud.md`](cloud.md)), `src/components/`, `src/objects/`,
`src/utils/` (`tileKey`, `patternTree`, `blockValidity`, `patternExport`,
`telemetry`, `bindings`, `patternConversion`, `repointBlocks`,
`patternDeletion`, `themeCategories`, `patternSettings`, `overrides`,
`overrideChangeGuard`, and `patternEditorUrl`, which is apart from
`patternNavigation` so a script module can build an address without the data
stores), and
`src/runtime/` (vendored; keep identical to the companion's `src/`).

State comes from the core data stores (`core`, `core/editor`,
`core/block-editor`) — there is no custom store.

## Uploading is gated on block validation

Markup a block type would not have written itself renders correctly but reads
as "unexpected or invalid content" the moment any editor opens it, and only a
browser can tell: a block's `save()` is JavaScript and no server can re-run it.
`src/utils/blockValidity.js` parses the saved markup with `@wordpress/blocks`,
disables the upload button and names the offending blocks.

Core answers two questions and the panel asks both. `parse()` is tolerant —
every block keeps its old `save()` implementations and markup matching any of
them is accepted and migrated — so it decides what is *invalid* and blocks the
upload. `validateBlock()` asks whether this is what the block writes today, and
only warns. Two cases are exempt: an attribute core relocated rather than
dropped, and any block carrying Pattern Overrides bindings, whose content comes
from the binding source at render.
