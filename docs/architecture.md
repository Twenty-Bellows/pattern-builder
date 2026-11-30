# Architecture

How Pattern Builder is built. The agent interface is [`abilities.md`](abilities.md),
the patternbuilderwp.com integration is [`cloud.md`](cloud.md).

## The idea

Theme pattern files are the single source of truth. Nothing is mirrored into the
database, a synced pattern is referenced by its slug rather than by a post ID,
and no core REST route is intercepted but the Site Editor's saves: a template,
a template part and styles, which [write the theme's files](#save-goes-to-the-theme)
while a switch is on.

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
plugins is a submenu called Panels. On 7.2 a theme pattern's actions are in the
editor's own menu instead ([below](#on-wordpress-72-the-editors-own-fields)).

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
  PHP cannot. The Categories control is `PatternCategoriesControl` itself, so
  the offer to add a category to the theme is the same one. Starter pattern
  for, Block Types and Template Types are the controls of
  `src/components/PatternTokenFields.js`, which the plugin's panel renders
  too: each suggests what this site has and takes anything typed, because a
  pattern file may name a post type, a block or a template this site lacks.
  No field carries a list of `elements`, which would have the form refuse
  whatever is not on it. And a field that has been emptied is written as
  something a save takes away — empty text, or `null` for the viewport width,
  which the controller reads as "none" where it reads an absent one as "leave
  it".
- **The edit reaches the file.** The sidebar's form calls `editEntityRecord`
  for `postType` / `pb_pattern` with the id of the pattern being edited, which
  is the edit the plugin's own panel staged; Save writes it through the same
  controller.

Three things had to give way for it.

The summary that holds the form is the one `removeEditorPanel( 'post-status' )`
took away, and the editor hides every field it does not know by name when that
panel is removed, so the edit-mode screen leaves it in place on 7.2
(`settingsInSidebar`, which `Pattern_Builder_Site_Editor::shows_pattern_settings()`
answers for both the screen and the editor bundle).

With the summary comes WordPress's *Delete permanently* button, which would
delete a pattern's file without saying where the pattern is used. It has no
filter, so a style hides it while a theme pattern is being edited. The class
the style reads is printed by the server on the edit-mode screen
(`Pattern_Builder_Admin::mark_edit_mode()`) as well as set by
`PatternEditingMarker`, so the button stays away if the editor bundle does not
run. And because WordPress's editor leaves for `edit.php?post_type=pb_pattern`
after it deletes a post of any type — a list table the rowless type does not
have — `redirect_theme_pattern_list()` sends whoever lands there to the
plugin's screen.

WordPress also gives every post type a set of actions for the menu beside the
post's name: Trash, which for a theme pattern would delete the file, and
others that act on a row; with the Gutenberg plugin there are more, and any
plugin may add its own. `register_theme_pattern_actions()` runs last on
`wp_entity_actions_api_init` and unregisters every action of `pb_pattern`,
whoever registered it — nothing but this plugin knows what a pattern kept as a
file is — and then registers `theme_pattern_actions()`: Duplicate, the two
exports, Move to site and Delete, with the script module
`@pattern-builder/theme-pattern-actions`. They are registered for the theme
pattern's own entity, which no list shows, so they are the editor's without
being marked for it; and their ids are their own, because the Patterns list
has actions under the names they would otherwise share. Each works on the
pattern it is handed, with the requests and the questions of
`src/site-editor/operations.js` and `dialogs.js`, and then takes the editor
where the pattern now is: to the copy, to the site pattern it became, or back
to the plugin's screen. Someone who cannot manage the theme is offered none,
and where the theme cannot be written only the exports.

What is left of the plugin's in the document tab is the notice for a pattern
whose file is a program and the line saying where a copied pattern came from,
both in the summary's `PluginPostStatusInfo` slot, and the Cloud panel.

A site pattern on 7.2 keeps WordPress's own sidebar — its name in the card,
its Description field, its sync status — and the plugin's *Pattern* panel
leaves Name and Description out there, keeping Synced, which WordPress shows
but does not let anyone change, and the Slug. WordPress's menu beside the name
duplicates, exports and deletes a site pattern, so the panel has no menu of its
own there: only the conversion to a theme pattern, which that menu cannot
offer, as a button.

### Before 7.2, a theme pattern inside another editor

The plugin's own screen removes the summary of a post from the document tab.
A theme pattern can also be reached from a page — *Edit original* swaps it into
the page editor's canvas — and there nothing had removed it: the status, the
dates, and a Trash that is a `DELETE` of the pattern's file. The editor has no
way to put a removed panel back when the page returns, so
`PatternEditingMarker` marks the page while a theme pattern is the document on
a WordPress older than 7.2, and a style hides the summary and its card. The
same goes for a site pattern's Description in WordPress's own editor before
7.2: the card there edits it, so the plugin's panel leaves it out everywhere
but on its own screen, where the card is put away.

### A block's panel

`registerPatternBlockSettings()` adds an `editor.BlockEdit` filter that gives
the selected block one panel in the block inspector, titled with the block,
when the document is a pattern of either kind, the block can be edited freely,
and WordPress can connect at least one of its attributes. On 7.2 the inspector
has a Content tab, which is where it opens, so the panel is in that group
there; before, it is in the default one.

- **Allow overrides**, for a synced pattern. Turning it on names the block and
  binds every attribute nothing else is connected to (`withOverrides()`);
  turning it off takes only the overrides away (`withoutOverrides()`), and
  leaves the name. A block whose every attribute is connected to something
  else has nothing left to allow, and is not offered it.
- **Name**, shown while overrides are on, in the panel rather than in a
  dialog. `suggestName()` fills it with what the block says — its text cut at
  a word, or the block's title when it says nothing — and never with a name
  another block of the pattern has. A name is kept without the spaces around
  it. The field can hold a name the block cannot take — nothing, or the name
  under which another block allows overrides, with which it would share one
  place in every instance — and says so; the block keeps the last name it had
  until there is another, so a pattern is never saved with overrides stored
  under nothing or under another block's name.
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
to the pattern's own content with nothing to say so.

**The server is the gate for a theme pattern**, as it is for a delete. The
route that saves one refuses a change that takes a name away from places that
fill it — `pattern_builder_overrides_in_use`, 409, carrying the names that go,
the names that are new and the places — unless the request says
`confirmedOverrides`. Nothing is written first. That holds for every way a
save is made: the top bar, the keyboard, the panel that saves several changed
things at once, any other client. `Pattern_Builder_Usage::overrides_lost()` is
the detection, and the `update-pattern` ability refuses with it too, in its own
words and with its own way through (`dropSlots`); an ability writes through the
store and not through this route, so nothing is asked twice.

**The editor asks, on either side of the save.**
`registerOverrideChangeGuard()` hooks `editor.preSavePost`, the filter
WordPress awaits before it saves from the top bar. `overrideChanges()` compares
the names in the pattern as last saved with the names about to be saved, and
when some are gone asks `GET /pattern-builder/v1/filled-overrides` — `type`,
`id` and the `names` — which answers the places that fill any of them; it reads
and changes nothing, and is for whoever may save the pattern. Nothing fills
them: the save goes ahead unasked. Otherwise `PatternOverridesDialog` lists the
names and the places and Save waits. A yes is carried to the server by
`src/utils/overrideConfirmation.js`: good for one request, taken by the
middleware that sends it, and gone after two seconds if no request came.
Cancel rejects the filter, which is how a save is called off, and takes down
the notice the editor raises for a rejection — the one that says this save
failed, not an earlier save's that says it worked.

A save that did not wait for that filter reaches the server unconfirmed and is
refused. The dialog reads the refusal out of the entity's last save error
(`useRefusedSave()`), asks with the places the refusal carries, and on a yes
saves again with the word. So the question is the same wherever the save came
from, and the file is never written before it is answered.

Some ways of saving run the filter and send the save without waiting for it,
so one save can be asked about from both sides. `askAboutOverrides()` keeps it
to one question: a question about the same names that is still open is joined,
and the refusal of a save takes the answer the person gave a moment before
rather than asking again.

**A site pattern is asked about by the editor only.** It is saved through
WordPress's own route, which this plugin does not intercept, so the filter is
all there is: a save that does not wait for it is not asked about. WordPress's
own question for a site pattern is asked by the control the plugin hides, at
the moment overrides are turned off and whether or not anything uses the
pattern, and it has none for a rename.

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
A definition points at its module by id,
`Pattern_Builder_Site_Editor::ACTIONS_MODULE`, and is skipped by the editor if
that module gives it no `callback` or `RenderModal`.

**What decides the order of a row's menu, and what is done about it.** A menu
lists the actions marked `isPrimary` first and the rest after them, each group
in registration order, and core registers its own at priority 0. Being primary
is not enough to lead: core's Delete, Restore and Move to trash are primary
too. So `register_actions()` is hooked at priority -1, which puts the plugin's
actions, from `action_definitions()`, ahead of everything without anything
being unregistered or put back. Nobody else's action is touched — with one
exception, made in a second callback at the default priority.

**Core's Duplicate.** Core offers `duplicate-pattern` on every pattern, and
what it makes is always a site pattern. On a theme pattern that is not a
duplicate, and on a plugin's it is not the copy the list offers. An action's
eligibility is JavaScript and the registry cannot change a registered action,
so `narrow_core_duplicate()` takes that one action out and puts it back as it
was but for its module: `Pattern_Builder_Site_Editor::CORE_ACTIONS_MODULE`,
which imports core's own, hands back everything core's action has, and adds
one condition to `isEligible` — not on a theme pattern, not on a plugin's.
Being registered again moves it to the end of core's actions, which is where a
site pattern's menu now has it. It is a module of its own, with nothing in it
but that, because if it fails to load WordPress has no Duplicate for patterns
at all — so the only thing it can fail for is core's module going away.

**Who is offered what, and where.** Every definition carries
`context: list`. Without it WordPress also offers an action in the menu of a
pattern that is open in an editor, where Move to theme would delete the post
under the editor. The registry is built for each request, for the user making
it: someone without `edit_theme_options` is offered none of the plugin's
actions, since every one would be refused, and where
`Pattern_Builder_Security::theme_write_status()` says the theme cannot be
written, only the ones that do not write it — Edit, and Save to my collection.
DataViews has no disabled state with a reason for an action, so there they are
absent rather than greyed. The modules are told the same status, as
`themeWrite` in their settings.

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

**Where a row's pattern comes from.** The list shows every registered pattern
as an item of type `pattern`, whoever registered it, and the item carries no
source. So `mark_pattern_sources()` adds two properties to the entries of
`/wp/v2/block-patterns/patterns`: `pattern_builder_source`, and for a theme
pattern `pattern_builder_synced`, straight from `Synced_Patterns::is_synced()`.
The source is `theme` for a file in the theme; `theme-directory` for a pattern
the theme's `theme.json` asked the pattern directory for, which core lists with
the rest although nothing on the site holds it; and `plugin` for anything else
that is not WordPress's own. That last one is a guess the registry forces: a
pattern the theme registers in PHP, with `register_block_pattern()` in its
`functions.php`, looks exactly like a plugin's once it is registered, and is
labelled Plugin. The theme's slugs come from
`Pattern_File_Store::get_theme_pattern_slugs()`, which reads headers and runs
no pattern file, since this happens on every load of an editor. Core copies
every property of an entry onto its row, camel-cased, and `getPatternKind()`,
`isSyncedPattern()` and `isThemePatternItem()` read them there. The marks
travel with the row, so a row that appears after the page loaded is judged like
any other. A pattern made on the site needs none: it is a `wp_block` record,
with core's own sync status on it.

**The `--synced-instance` mapping.** A synced theme pattern is not listed under
its own slug: `Editor_Support` hides it from the inserter and adds a companion
entry, named with `Synced_Patterns::INSERTER_SUFFIX`, whose content is a
reference to it — and that companion is the row. `getPatternSlug()` in
`src/site-editor/pattern-item.js` takes the suffix back off, and
`getThemePattern()` returns the pattern in the shape the rest of the plugin
passes around. Every action and field goes through those two rather than
reading `item.name`.

**The title and the label.** `update_fields()` runs on
`wp_entity_fields_api_init` and calls `wp_update_entity_fields()` for two of
core's fields of `postType` / `wp_block`, `title` and `sync-status`, naming
`Pattern_Builder_Site_Editor::FIELDS_MODULE` and changing no property of
either. An update keeps everything core registered and lists the plugin's
module after core's, and the editor merges the modules of a field in that
order, so the `render` in `src/site-editor/pattern-fields.js` is the one used.
That module's first import is core's own, `@wordpress/core-fields/wp_block`:
an `import` of a script module by its id, which the browser resolves through
the page's import map to the one copy the editor already loaded. It hands back
to core's `render` every row it has nothing to say about — which is how a site
pattern's title stays exactly what WordPress draws — and takes the words of a
title, "(no title)" included, from core's `getValue`.

| Row | Title | Label |
|---|---|---|
| Theme pattern | A link to the editor, the address Edit uses. No lock. | `Theme`, or `Theme · Synced` |
| Site pattern | Core's, which the row itself makes clickable. | `Site`, or `Site · Synced` |
| A pattern the theme asked the directory for | Core's, lock included. | `Theme` |
| A plugin's pattern | Core's, lock included. | `Plugin` |
| Anything else | Core's. | Core's. |

A plugin's pattern and one from the directory keep core's lock and its "This
pattern cannot be edited", because for those rows it is true: there is no file
to write and nothing here opens them. Only a theme pattern's title opens it;
the preview above it does not, because core decides which rows are clickable
and a registered pattern is not one of them. A click on the title with Ctrl,
Cmd or Shift held does nothing at all: the list takes those clicks for
selecting rows before a link sees them. The label is text, in the element and
with the class core's own status has, so a grid shows it as the same badge and
nothing about it depends on colour. A long title is cut short on one line, as
core's are; the rule that does it for core's lives in a stylesheet whose class
names are generated, so the link carries the same four declarations itself.

**Nothing the list needs comes only from the module.** The PHP half changes no
property of either field, so if the module fails to load — blocked, or core
renamed the module it imports — the editor falls back to core's parts and the
list is WordPress's own again, locks and all. That is why the label cannot be
sorted by: sorting needs a value for each row, core's field has none, and one
supplied by the module would leave a saved sort with nothing to compare the
moment the module was missing. Core's **Sync status** filter is left as it is,
with its two choices, and still finds the synced and unsynced site patterns. It
does not agree with the label about theme patterns: the Patterns list applies
that filter itself, before any field is consulted, and counts every registered
pattern as not synced, so *Synced* leaves out the rows labelled
`Theme · Synced`. Nothing a field can do changes that. The field's own name is
left as *Sync status* too, since it is the filter's name as well as the
column's.

The same field is shown in the editor's inspector for a site pattern, which
therefore reads `Site · Synced` there as well: a field's `render` is not told
where it is being drawn.

The Patterns list has two layouts on 7.2, grid and table, and both show the
link and the label. In the table a theme pattern's row also shows Edit as a
button, which is what a primary action is.

**The menu of each kind of row.**

| Row | Its menu |
|---|---|
| Theme pattern | **Edit**, **Rename**, **Duplicate**, **Move to site**, **Save to my collection**, **Delete** — all the plugin's. None of core's is offered. |
| Site pattern | **Move to theme**, then core's own: Delete, Edit, Rename, Export as JSON, Duplicate. |
| A plugin's pattern | **Copy to theme**, and nothing else. |
| A pattern the theme asked the directory for | Core's Duplicate. |

Edit, Move to theme and Copy to theme are primary, which puts each at the top
of its row's menu and on the row itself in the table. The words are
WordPress's wherever WordPress has them: Rename is a modal titled *Rename*
with a *Name* field and *Save*, and answers "Name updated"; Duplicate is
*Duplicate pattern*, starts from "… (Copy)" and answers "“…” duplicated.".

Nothing here does the work. Every action calls a route the plugin's own screen
already calls, through `src/site-editor/operations.js`, and each is described
where that route is:

- **Rename** sends the title alone, which rewrites the `Title:` line and
  nothing else; **Duplicate** sends `duplicateOf`, so the copy is another
  theme pattern; **Delete** asks `/instances` first and shows
  `PatternDeleteDialog` only when something places the pattern — one nothing
  uses is deleted at the click, and the snackbar says which. See
  [Deleting, duplicating and renaming](#deleting-duplicating-and-renaming).
- **Move to site** and **Move to theme** are the two conversions, with the
  `/conversion` preview and `PatternConversionDialog`, blockers included, and
  the editor's unsaved places and the other tabs followed as the editor's own
  conversion follows them. See
  [Converting between theme and user](#converting-between-theme-and-user).
- **Copy to theme** is the plugin copy, `fromPlugin`. See
  [Patterns a plugin registered](#patterns-a-plugin-registered-plugin).
- **Save to my collection** is `PatternCloudControls`, the collection picker
  and upload the editor's sidebar has, in the action's modal. It is registered
  only for someone connected to the cloud, so a disconnected site's menu simply
  does not have it. See [`cloud.md`](cloud.md).

An action that always has something to ask has a `RenderModal`, which
WordPress puts in a modal it opens itself. One that asks only sometimes —
Delete, the two moves, Copy to theme — has a `callback`, finds out whether
there is anything to ask, and only then opens the dialog, with `openDialog()`,
outside the list's own tree. Being outside it, the dialog closes itself when
the person leaves the screen — Back, or a link to another of the Site Editor's
screens — and a second click on the same action while the first is still
asking the server starts nothing. After any of them the list is told to read
its patterns again, the registered ones and the lists of `wp_block` and
`pb_pattern` it has asked for and no other, so rows, labels and counts follow
without a reload; what a write into the theme could not take with it — site
data the server removed from the blocks, categories that stayed the plugin's —
is a warning, in the words the plugin's own screen uses; a failure is an error notice in the server's words, which is
how the refusal of a parent theme's file, a read-only theme or a pattern file
that is a program reaches the person.

**The one question about what the theme lacks.** A pattern coming into the
theme may use colors and sizes the theme does not define. Before Move to theme
or Copy to theme, `GET /pattern-builder/v1/theme-tokens` reads the pattern's
own markup with `Pattern_Builder_Cloud_Tokens::missing_from_theme()` and
answers with the presets the site's Global Styles define and the theme does
not, each with its value, and the ones nothing on the site defines, which have
none. If there is anything to say the conversion dialog is shown even for a
pattern nothing uses, with one checkbox, on by default — "This pattern uses 2
colors and 1 font size your theme doesn't have. Add them to the theme?" — and
beneath it the ones that cannot be added, by slug, since there is no value to
add and inventing one would be worse than the default they fall back to. On
yes the `POST` of the same route writes the first list into `theme.json`
before the pattern arrives, through `Pattern_Builder_Theme_Json::edit()` and
so through the guard on theme writes; the values are read again on the server,
never taken from the request.

A theme with no `theme.json` of its own, as a child theme often has none, or
one whose file cannot be written, is not offered the checkbox: the answer
moves those presets to `notAddable` with the reason in words, the dialog says
so in a sentence, and the pattern moves all the same. Offered and then
refused, a color would have stopped the pattern coming in at all.

What counts as a preset is read from the blocks, not from the look of the
markup. `Pattern_Builder_Cloud_Tokens::referenced()` parses them and takes a
slug from the attributes that hold one (`textColor`, `backgroundColor`,
`fontSize` and the rest of `Pattern_Builder_Cloud_Tokens::PRESET_ATTRIBUTES`),
from `var:preset|…` and `var(--wp--preset--…)` values, and from the class of a
highlight in a run of text. The classes blocks print are not evidence:
`has-text-color`, `has-icon-background-color` and `has-inline-color` have the
shape of a preset's class and name none, a font size written as `20px` is not
a slug, and neither is a class someone wrote about in a paragraph. The cloud's
package of a pattern is built from the same reading. Two limits: only the
pattern's own markup is read, not the patterns it places, and a preset
WordPress itself defines counts as one the theme has.

Still closed: bulk actions. None of the plugin's actions takes more than one
row, so the checkbox of a theme pattern's or a plugin's row stays disabled.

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

Appearance → Pattern Builder is a Site-Editor-style library: a header with the
screen's tabs, each collection with its own search and category rail, over a
grid of fixed-size square tiles, plus an always-present details sidebar: an Edit
action that opens the pattern's own editor, over the Source and Actions panels.
Those two act on the pattern as they are used rather than staging an edit, so
the sidebar has nothing to save — everything that is edited rather than acted on
is edited in the editor. Plugin is the exception to the Edit action, and has its
own sidebar: those patterns belong to a plugin and can only be copied.

**Which tabs there are depends on the WordPress**, and `browseTabs()` in
`src/admin/tabs.js` is the one place that says so.

| | Tabs, in order |
|---|---|
| WordPress 6.8 to 7.1 | Theme, User, Plugin, My collections, Directory, Agent |
| WordPress 7.2 | My collections, Directory, Agent, Theme, Plugin |

Before 7.2 the Site Editor cannot be extended, so this screen is where every
kind of pattern is browsed: five collections (My collections and Directory
served by the cloud browser) and the Agent tab ([below](#the-agent-tab)). On
7.2 the Site Editor's Patterns list is that place
([above](#the-site-editors-patterns-list)), and this screen leads with what the
Site Editor has no room for: the account's collections, the directory, the
agent connection, and Add Theme Pattern in the header. 7.2 gives a plugin no
way to add a screen inside the Site Editor, which is why it stays under
Appearance.

A tab has one name and one key on every WordPress. The keys are older than two
of the names: My collections is `uploaded`, and Agent is `agents`.

**The page says which it is.** `Pattern_Builder_Admin::browse_state()` adds two
things to the settings the browse screen is printed with:
`siteEditorPatternsUrl`, the address of the Site Editor's Patterns list where
`Pattern_Builder_Site_Editor::is_available()` is true and an empty string
anywhere else, and `connected`, whether the current user has a cloud token.
The first is both the answer and the link, so nothing can show the link on a
WordPress where the list is not Pattern Builder's to point at.

**User is not on the 7.2 screen**, because everything it offered is on a site
pattern's row in the Site Editor's list or one click behind it: the row has
Move to theme and core's Edit, Rename, Duplicate, Export as JSON and Delete,
and core's Edit opens the pattern in the Site Editor, where the plugin's
document panels still carry Pattern Source (the conversion and the cloud
upload) and Pattern Actions (Export markup among them).

**Theme and Plugin stay on 7.2, and each shows every pattern of its kind.** The
Site Editor's list drops every registered pattern whose `inserter` is false
before it lists anything, so a theme pattern whose header says `Inserter: no`,
or one a plugin registered with `inserter` false as shop plugins do by the
dozen, is not in it at all: no row, no title to click, no menu. These two tabs
are the only lists that have them, and a browser test holds both halves of that
on 7.2 for each kind. They show all of their patterns rather than only the
hidden ones, since a list of some of them would have to explain which. The
Plugin tab is also where a plugin's pattern is exported, on every WordPress:
its row in the Site Editor offers Copy to theme and nothing else. The category
rail of a local tab ends with **Not shown in the inserter**, with a count,
whenever the tab holds such a pattern. On 7.2 one line above the grid of each
of the two says what the tab is and links to the Site Editor's list, *Manage
all patterns*; no other tab carries it, and there is no notice to dismiss.

**The tab the screen opens on** is `initialTab()`, beside `browseTabs()`. A
`tab` in the address always wins. Without one it is Theme — except on 7.2 for
someone connected to patternbuilderwp.com, who lands on My collections. Both
cloud tabs are a sign-in form until there is a token, and the plugin is whole
without an account, so a disconnected site opens on its own theme's patterns
rather than on a form. An address naming a tab this WordPress does not show —
`tab=user` on 7.2, or anything else — opens Theme, where on 7.2 the line above
the grid is the way to the Site Editor.

**Selecting a tab puts it in the address**, with `history.replaceState`, so
nothing is added to the browser's history. The editor's Back button returns to
the address the pattern was opened from, and the page reloads itself after the
MCP Adapter is installed: both come back to the tab the person was on rather
than to the one the screen opens on.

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

## The Agent tab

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
  `tab=agents` so it comes back to the tab rather than to the one the screen
  opens on.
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

**Create theme pattern** is one command wherever the blocks are, and it asks two
things: a name, and whether the pattern is synced. `CreateThemePatternModal` is
that dialog, in the shape of WordPress's own "Create pattern" without the
categories: Name, a Synced toggle that starts on, Cancel and Add. A refusal from
the server (the guard's, a site pattern among the blocks) is shown in the dialog,
which stays open with the name still typed. When the theme can't be written the
dialog opens saying why, with Add disabled, so the reason is read where there is
room for it.

It is reached two ways.

- **A block's Options menu, in every block editor.** `CreateThemePatternMenu`
  fills `BlockSettingsMenuControls`, the slot WordPress fills with its own
  "Create pattern", so the two sit together; core's item can't be removed. Ours
  is offered for what core's is (valid blocks that support being reusable),
  where a `core/pattern` may be inserted, and only to someone who manages the
  theme, only for blocks that may be removed, and never for a lone block that
  is already a pattern or for blocks inside a pattern's instance
  (`canCreateThemePatternFrom()`).
- **Add Theme Pattern on Appearance → Pattern Builder**, which opens the same
  dialog with no blocks and then opens the editor on the empty pattern. It is
  the only way to create a pattern from that screen: a site pattern, or one of
  the starter kinds below, is created from the editor's sidebar.

Both send `POST /pattern-builder/v1/patterns` with the title, `synced`, and the
selected blocks serialized as `content`; no `name`. The server makes the name
from the title ([below](#names)) and writes the file as every theme pattern is
written, so images move into the theme, links to this site's pages become
calls, and what names a row of this site's database is removed
([below](#what-a-theme-write-removes)). The answer is the pattern with `removed`
beside it: `attributes`, each one taken out, and `messages`, a sentence for each
kind of block that can show something else without what it lost.
`Pattern_File_Store::create_theme_pattern()` is the same thing as one call for
code on the server: a title, blocks and `synced` in, the pattern and what was
removed out. It takes categories the way a create through an ability does:
the slugs to file the pattern under, and the new ones with their labels, which
are planned before the pattern is written and declared in the theme after
([below](#pattern-categories)). It also takes a `description` and `keywords`
for the file's headers, which the dialog doesn't ask for.

An agent does the same through the `create-pattern-from-page` ability
([`abilities.md`](abilities.md#a-theme-pattern-from-blocks-on-a-page)), which
calls that method, after reading the page with `get-page-blocks`. It has no
selection, so it names the blocks by their own markup, and `Pattern_Builder_Page_Blocks` is what an editor would otherwise
answer: where blocks start and end in a post's markup, whether a fragment is
whole blocks side by side, whether a pattern may take their place there, and
whether the post is open in someone's editor. The synced instance it writes
into the post is the one `placeThemePattern()` places.

**What happens to the selected blocks follows WordPress** (`placeThemePattern()`).

- *Synced:* the blocks are replaced by one `core/pattern` naming the new slug,
  with no `content`. The blocks are the pattern's own content now, so an
  instance with nothing overridden shows exactly what they showed, and the page
  reads the same. Nothing is made overridable and no block is given a name: an
  override is stored against a name a person chose, and choosing which parts of
  a pattern differ from place to place is a decision made in the pattern's
  editor, not a side effect of creating it. This is what core's "Create pattern"
  does with `core/block`. Before the instance is placed the slug is added to the
  list of synced slugs the runtime was loaded with (`rememberSyncedSlug()`),
  because the runtime flattens a `core/pattern` whose slug isn't on it, and the
  editor's pattern list is re-read, because the instance and the inserter both
  read the pattern from it.
- *Unsynced:* the blocks stay as they are, and the pattern is a starting point
  for the next place. Since WordPress 6.9 core marks a lone block made into an
  unsynced pattern with `metadata.patternName` and the pattern's title; so does
  this, with the slug, from 6.9 on. On 6.8 the blocks are untouched, as core
  leaves them there.

One undo step puts the blocks back. The file stays: it is the theme's now, and
is deleted like any other pattern.

When `removed.messages` isn't empty the pattern can show something else than the
blocks did (a Query Loop without its category, a Navigation block without its
menu), or still points at this site, so a synced instance may not look the same
after all. The editor says so in a notice, with the server's sentences, after
the snackbar that says the pattern was created. An attachment's ID going is not worth a sentence, since the
image is the same image.

**The editor sidebar still starts from a kind**, on two screens: the kinds, then
the chosen kind's form. `PatternKindList` and `PatternCreateForm` list six
kinds under two headings, Design (Design Pattern,
Synced Design Pattern) and Starter (Page, Block Starter, Template, Template
Part); `src/components/patternKinds.js` holds the kinds and the request each
turns into. A kind is a starting point, not a stored property: it fixes the
metadata its job implies, following the theme handbook's pattern pages, and asks
only for what it leaves open. A design pattern asks where it is stored and is
the only kind that does; the four starter kinds are always theme patterns,
because everything that places them is a pattern-file header a `wp_block` has
nowhere to put. Nothing a kind decides is locked in; it all stays editable in
the pattern's own metadata panels afterwards.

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
- *Reprocess All Theme Patterns* re-writes the active theme's own pattern
  files and leaves the parent's alone: writing each of those would leave a copy
  of every one of them in the active theme, nobody having asked for any. Its
  message counts the active theme's own, and says how many of the parent's it
  left as they are and names the parent, since the Theme tab lists both.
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
conversion before it writes the file or creates the post, a reprocess of the
theme's patterns before the first of them, a plugin copy before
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

### JSON files keep their formatting

A write to `theme.json` or to a file in `styles/` changes the bytes that say
what changed and no others. Every such write goes through
`Pattern_Builder_Theme_Json::write_file()`: the abilities' design-system
writers, tokens and variations from the cloud, fonts, the title and area a
template is recorded with, a block style variation's partial, and a save of
styles in the Site Editor.

Decoding a file and encoding it again can't do this. Written back in the file's
own indentation, 43 of the 77 theme.json and variation files in WordPress's
bundled themes and this repository's came back byte for byte; the rest write a
short list on one line, end without a newline, or space a colon another way.
So `Pattern_Builder_Json_Text::update()` works on the text. It reads the
document into values that each know where they start and end, lays the new data
over them, and makes only these changes:

- a scalar that changed is replaced where it stands;
- a member or an item that is new is put in after its last sibling, set out as
  that sibling is: on its own line at the same indentation, or on the same line
  after a comma and whatever space the file uses there. Anything nested in it
  is indented with the file's own unit and newline;
- a member or an item that is gone is removed with one comma;
- a list whose items each have a `slug` of their own, as every preset has, is
  matched by slug, so a preset that changed is rewritten where it stands
  whatever was removed or put in around it;
- in any other list, the items both ends still share stay, the items between
  are laid over one another in order, and the rest is removed or put in.

A value that didn't change is never rewritten, so its number form (`1.0`,
`1e3`), its escapes (`\/`, `\u00e9`), an empty `{}` or `[]`, the order of
keys, a byte order mark and the last newline or the lack of one all stay. New
text follows the file: escaped slashes and escaped characters when the file
escapes them, a space before a comma or a colon where the file puts one, inside
a new value as well as before it. A new empty value
is `{}`, except under a key where theme.json keeps a list (`LIST_KEYS`).

Text that isn't JSON is refused with `pattern_builder_json_invalid` and never
repaired: a trailing comma, a comment, an empty file. WordPress ignores such a
file whole, and writing it out again from nothing would replace what someone
left half-edited. Data JSON can't say (a number that isn't finite) is refused
too. The result is decoded and compared with the data before it is used. If it
doesn't compare, the data is written out whole in the file's style,
`$reformatted` says so and `write_file()` raises a notice; a test runs random
changes over random documents to hold that it doesn't happen. A file that
doesn't exist yet is written with tabs. The write is `safe_file_replace()`, and WordPress is made to read
the file again (`forget()`): `wp_clean_theme_json_cache()` leaves each decoded
file cached for the rest of the request, which
`Pattern_Builder_Theme_Json_Files` clears.

`tests/php/test-json-text.php` holds the four properties on real files and on
ones written every other way: writing back what was read changes nothing,
changing a value changes its bytes, adding a key only inserts, and removing one
removes the member and its comma.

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
- **An agent**, through `newCategories` on `create-pattern`,
  `update-pattern` and `create-pattern-from-page`
  ([`abilities.md`](abilities.md)).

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
shouldn't cost a page the rest of its markup. `unfiltered()` is what lifts it,
and it puts the filters back as it found them rather than as WordPress would
set them for the current user: those differ when something has turned the
filters on for a user who may save unfiltered HTML, and a rewrite must not be
what turns them off for the rest of the request.

**User to theme rewrites everything it can reach**, the active theme's files
included. A theme file that named a database ID ends up naming a slug, which is
the state it should have been in. `convert_user_pattern_to_theme()` writes the
file, then repoints, then deletes the post, so at every point each reference
names something that exists. What it can't reach stops it: a parent theme's
file or a plugin's pattern that places the post would be left naming a post
that is gone, so `blockers()` names them and the conversion answers
`pattern_builder_unreachable_place` before anything changes. So does a site
pattern placed *by* the one being moved, which the file could not carry
([below](#what-a-theme-write-removes)).
The pattern's categories come with it: the terms nothing registers are declared
in the theme ([above](#what-adds-a-category)), after everything that could
refuse the conversion without reading the markup has been asked and before the
file is written.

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
what a conversion would touch, but it can only find what's stored; it answers
with the guard's refusal instead when the theme can't be written. A pattern
placed in a page and not yet saved is on none of its lists, and saved after the
conversion it would name a post that's gone. So the editor is asked as well, by
`usePatternConversion` and, for the Site Editor's Move to site and Move to
theme, by `getConversionPreview()`: `findUnsavedReferences()` looks at every
record with unsaved changes and works out what each would save, and
`withUnsavedPlaces()` adds what it finds to the server's answer. A pattern
nothing uses, saved or not, converts straight away. Anything else gets
`PatternConversionDialog`, which lists the places or the blockers. An unsaved
theme pattern that places a theme pattern on its way to the database is a
blocker like a saved one, since saving it afterwards would write a database ID
into a theme file.

Afterwards `syncEditorAfterConversion()` brings the editor's own copies into
line. The slug joins or leaves the list of synced slugs the runtime was loaded
with first, because the runtime flattens a `core/pattern` whose slug isn't on
it. The pattern lists are re-read. Every record with unsaved changes that names
the old address is repointed where it holds them, because unsaved edits win over
whatever is fetched: `repointBlocks()` on its blocks, or `repointMarkup()` on
the markup the code editor keeps instead. The rows the server rewrote are
re-read. `discardUnsavedEdits()` drops the edits to the pattern as it was, which
weren't converted (the last saved version is) and would otherwise sit in the
save panel, where saving them fails. The count in the notice is
`countMovedPlaces()`: the files and rows the server rewrote and the records
repointed here, a row that is both counted once. And `usePatternConversion`
takes the pattern off the editor's history, so Back goes to wherever it was
opened from.

**Other tabs hear about it.** Each tab holds its own copies, so a conversion in
one leaves the others with references to an address that's gone.
`announceConversion()` posts the conversion on a `BroadcastChannel` named after
the site (`siteUrl` in the editor's settings, since sites in a subdirectory
multisite share an origin), and `ConversionListener`, in every block editor,
hands it to `applyConversionFromElsewhere()`, which runs the same
`syncEditorAfterConversion()`. The channel is one per tab, kept on the window:
every bundle and script module carries its own copy of `conversionBroadcast`,
and a channel never hears its own messages, so a conversion made in the Site
Editor's actions is not applied a second time by the listener beside them. A
tab editing the converted pattern itself keeps its edits and gets a warning that
they can't be saved, with a way to open the converted pattern. A tab can't block
anything after the fact, so an unsaved theme pattern there is repointed like any
other record: a database ID in a theme file still renders on this site, and the
theme checks warn about it, where a slug nobody registers renders nothing
anywhere.

What isn't followed: revisions and autosaves, which are history; block widgets
and markup kept in options or post meta; themes that aren't active; and editors
open in another browser or for another user, which the channel doesn't reach.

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
pattern is refused: there is nothing of this site's to delete. Whether a
pattern could be deleted at all (not a plugin's, the user may, the file can go)
is `deletable()`, which `delete_pattern()` asks first and which the
`delete-pattern` ability asks before it counts instances, since that ability
answers with them rather than deleting on its first call
([`abilities.md`](abilities.md#deleting-duplicating-and-renaming)).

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
was, because that route is not intercepted. So for a user pattern the question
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
are not imported, links to the theme's own files go back to the calls they
were, and database IDs are removed as in every write
([below](#what-a-theme-write-removes)). A reference to a site pattern that the
original's file holds is carried into the copy. Localization is all or nothing: the copy of a file that holds any
localized string is written with every string localized, including ones the
original had left plain, and the copy of a file that holds none has none. A
file that holds any other PHP is not duplicated
(`pattern_file_has_custom_php`), for the reason it is not saved: the pattern
in hand is the output of one run, and a copy of that is not a copy of the file.
A plugin's pattern is refused and pointed at `fromPlugin`, which already copies
one into the theme; the `duplicate-pattern` ability refuses one itself, in
words that name `copy-plugin-pattern`.

**Rename changes the title only**, as WordPress's own Rename does. A theme
pattern's slug is its address and a user pattern's post ID is, and neither
moves, so nothing needs repointing. An update whose only difference from the
pattern on disk is its title goes through `update_theme_pattern()` with
`title_only`, which rewrites the `Title:` line as text and leaves every other
byte of the file alone. A whole write would do more than rename: it re-renders
the file, so it would flatten localized strings unless asked to localize, and
import the images the pattern points at. It is also why a file that is a
program can be renamed though it can't be saved. `title_only` set to `strict`
refuses where the line can't be changed alone rather than fall back to the
whole write; an agent's rename, an `update-pattern` that sends a title and
nothing else, asks for that.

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

A `Cloud:` reference is written the same way (`rewrite_header_line()`):
`set_cloud_reference()` changes that one line, adds it before the header
comment's closing when the file has none, or takes it out, under the same
comparison. Both go to disk through `safe_file_replace()`, so a request reading
the pattern meanwhile runs the old file or the new one, never part of either. Recording where a pattern was uploaded to is no occasion to rewrite
its markup, which a whole write would do, removing what it removes on the way.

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

A pattern created from a title gets its name from it
(`Pattern_File_Store::available_theme_name()`): the title as a slug, without
accents, in the active theme's namespace, and `pattern` when the title has no
Latin form to make a slug of. A name the theme already uses, or whose file is in
the way, is numbered by `unused_theme_name()`, so a second "Hero" is `hero-2`
and nothing is refused or written over. Only a name made from a title is
numbered. A request that names its pattern is asking for that name, and is told
when it is taken (`pattern_builder_pattern_exists`).

A bare name is namespaced at the one door every theme-pattern write goes
through (`Pattern_File_Store::update_theme_pattern()`, via `namespaced_name()`)
rather than at each caller. WordPress registers a pattern under whatever its
`Slug:` header says, so a bare name registers something no `core/pattern`
reference can reach — and an unresolved reference renders as nothing rather
than as an error.

The same door refuses a name that ends at its namespace
(`pattern_builder_invalid_name`): with no slug the file would be named after
the theme, and a rename to it would delete the pattern it was.

## What a pattern file carries

Writing a theme pattern rebuilds its file. `build_pattern_file_metadata()`
composes the header out of the pattern's own fields, and
`Abstract_Pattern::FILE_HEADERS` is the one list naming them, so the read and
the write cannot drift apart. That is lossless for a file the plugin wrote, and
lossy for every other one: `get_file_data()` can only extract headers it is
asked for by name, so the `@package` block a theme conventionally carries is
invisible to it and used to disappear on the first save.

The rebuilt file is renamed over the old one
(`Pattern_Builder_Security::safe_file_replace()`), never written into it.
WordPress reads every pattern file of the theme on every request, and a
request that arrived during a save in place found half a file: no `Slug:` yet,
so the pattern was not registered for that request and WordPress logged that
it could not be.

`additionalMetadata` holds the rest of that comment verbatim — every line
`is_recognised_header()` says is not a header, stripped of its leading `*`, in
the order it was written. Preserved rather than parsed, because a docblock tail
is freeform: tags, a note to the next reader, a license paragraph. A user
pattern has no file and so always has an empty one, and nothing carries it to
the cloud, where a tag naming this theme would be wrong in anybody else's. One
line of it is not kept: `Template Media:`, which marks a pattern a template save
made of its media, goes on every write of one pattern but that save's, so a
pattern someone wrote again through Pattern Builder is no longer one a template
save may write over ([below](#nothing-of-this-sites-is-written)). Re-writing
every pattern of the theme at once keeps it where the file had it.

The value is free text from the editor written into a PHP comment, so the
writer breaks apart the one sequence that escapes one rather than refusing the
save. Every other header is free text too — a title, a description, a keyword
arriving from an agent — so `header_value()` breaks the same sequence in each,
and also puts each on one line, since a newline would start a header of its own.
`tests/php/test-pattern-metadata.php` asserts that what lands on disk
tokenizes to an opening tag, a doc comment, a closing tag and literal markup,
and nothing else.

## What a theme write removes

A theme goes to other sites, and a database ID does not. Attachment 57, menu 40
and category 4 name rows of this site's database: on another site each is
nothing, or somebody else's row. So `update_theme_pattern()` removes them from
the markup of every pattern it writes, before anything else touches it.
`Pattern_Builder_Site_Data::strip()` is where, and it answers with the markup
and a list of what it took out.

| Removed | From |
|---|---|
| The attachment: `id`, `mediaId`, `ids`, and the `wp-image-N` class of that attachment on the block's own image, or on the `div` a fixed or repeated Cover shows its picture on | Image, Cover, Media & Text, Video, Audio, File, Playlist Track, Gallery |
| `mediaLink`, and the image's `size-…` class | Media & Text |
| `data-id` and `wp-image-N` on the images of a gallery saved before galleries nested Image blocks | Gallery with `ids` |
| `style.background.backgroundImage.id` | Any block with a background image |
| `id`, and a `metadata.bindings.url` that read the address from that row | Navigation Link, Navigation Submenu |
| `metadata.patternName`, when it names a site pattern by its post ID | Any block core marked as made into an unsynced site pattern |
| The `data-id` beside `data-type` on a link made with the link picker, and `wp-image-N` on an image placed in text | The text of any core block but Custom HTML, Code and Shortcode |
| `ref` | Navigation |
| `query.taxQuery`, `query.author`, `query.exclude`, `query.parents`, and the older `query.categoryIds` and `query.tagIds` | Query Loop |
| `termQuery.include` | Terms Query |
| `categories`, `selectedAuthor` | Latest Posts |
| `parentPageID` | Page List |
| `userId` | Avatar |

The rows down to the link picker's change nothing a visitor sees: the image, the
link and the menu item are the same. The last six decide what the block shows,
so each is reported with `changesDisplay`, and `messages()` turns those into
sentences for a person. An empty list, an empty string and a zero are a block's
own defaults and are left.

An image or Media & Text block that links to its attachment's page
(`linkDestination` of `attachment`) is pointed at the file instead, which is
what "Link to media file" writes, and the file then moves into the theme with
the image. The page is a row; the file is not.

What survives is everything that isn't a row: a `core/pattern`'s slug and the
`content` its place fills the slots with, `metadata.bindings`, a template part's
slug, a query's post type and order.

**Only a block that lost something is edited, and only where its attribute
wrote.** `wp-image-12` in a paragraph's words, in a Code block, in Custom HTML,
in a class someone gave a group, or in another plugin's block is not an
attachment's class, and a pattern over the whole document cannot tell. So
`strip()` follows the blocks: it reads each block comment, keeps a stack of the
blocks that are open, and edits the markup between two comments as the markup of
the block on top. A media block's own image, the first `img` in its own markup,
loses exactly `wp-image-` and the ID the block named. A block inside it is its
own block. Another plugin's block keeps its markup and its own attributes, since
an `id` there is that plugin's to mean something by; only what core writes on
any block, a background image's ID and the site pattern a block was made into,
is taken from it. A block comment is never
edited as text; its attributes are read as JSON and written back as JSON, only
when something was removed from them, and as objects, so an empty `{}` is not
written back as `[]`.

**The markup stays what the block would have saved.** Block validity is decided
in the browser, by comparing the stored markup with what the block's `save()`
writes for the stored attributes, so taking an attribute away means taking away
what `save()` wrote because of it. Three blocks write the attachment into their
markup: Image and Cover as `wp-image-N` on the `img`, a fixed or repeated Cover
as the same class on the `div` whose background is the picture, and Media &
Text as that class and a `size-…` class it writes only while it has a
`mediaId`. Every other
attribute in the table is read by PHP at render or by the editor, and leaves no
mark. `tests/php/fixtures/site-data-cases.json` holds each case as exact markup
before and after; the PHP suite holds `strip()` to it, and
`tests/unit/site-data-validity.test.js` parses both sides with the block
library's own `save()` implementations and fails on any block the editor would
call invalid, or would accept only as something the block used to save.

**No pattern has to hold a whole comment, and a step that loses markup stops
the save.** A block's attributes can run to megabytes, and PCRE gives up on a
match that long: `preg_replace_callback()` answers `null`, which written to a
file is an empty file. `strip()` finds comments by position (`strpos()`), reads
only the first few bytes of each with a pattern, and takes the JSON by offset;
the patterns left run over one tag at a time and are possessive. If one still
fails the answer is `pattern_builder_markup_not_read`, and nothing is written.
The steps after it (the theme's own links, the import, the links to pages,
localizing) each rewrite the whole markup with a pattern too, so
`update_theme_pattern()` counts the blocks before and after them and refuses
with `pattern_builder_markup_not_kept` when the count moved or the markup came
back empty: no step of a save removes a block. The import leaves the markup as
it was when its own match fails, and formatting, which is only for the reader of
the file, is skipped for markup it could not get through.

The calls a save writes into attributes (`get_theme_file_uri()`, `home_url()`)
are set aside before any of this and put back after, because JSON would escape
the tag's `<` and leave no call. An agent can send markup that already carries
them. The token each is set aside as is random for each call and checked
against the markup first.

**A reference to a site pattern is refused, not removed.** A `core/block` is
nothing but its `ref`, so there is nothing to leave behind, and a theme file
naming post 31 shows nothing anywhere else. A write whose markup places a site
pattern the file doesn't already place answers
`pattern_builder_site_pattern_in_theme` (400) naming the pattern by its title,
before anything is written. `site_pattern_references()` reads the comments the
way `strip()` does, so the reference is found at any depth, written with or
without its namespace, and behind any amount of markup. This is the rule that
already refuses a theme-to-user conversion while a theme file places the pattern
([above](#converting-between-theme-and-user)), met from the other side. The way
through is to move that pattern to the theme first, which repoints every
reference to it, or to detach it. Moving a site pattern that places another is
therefore done inner pattern first.

A reference a file already holds is let through, so a pattern written by hand
or before this check can still be saved for other reasons; it cannot be given a
second one. "Already holds" follows the pattern rather than the file: a
duplicate is allowed what its original's file holds, and a pattern saved under a
new name what its file held under the old one (`carried_site_patterns`), since
in both the file being written is new and holds nothing yet.

A cloud install is refused earlier and in other words
(`pb_cloud_pattern_did_not_travel`). The post a package's `core/block` names was
its author's, and whatever post has that number on this site is not it, so
naming the local post as the thing to move would be wrong.

**What still points at this site is said.** After the import and the links, any
address left on this site's host is something the save could not move or turn
into a call: a file that could not be fetched, a type the media library would
not accept, a link with a query string. `site_urls()` finds them and each is
reported beside the removals, as an entry carrying `siteUrl`; `messages()` adds
one sentence naming them. The save still goes through, since refusing it would
cost the work and change nothing about the address.

**Every answer carries the report.** `Pattern_Builder_Site_Data::report()` is
its shape, `attributes` and `messages`, and it is on the answer of a create, an
editor save, a duplicate, a plugin copy (for all the patterns it brought), a
cloud install into the theme, and of `create-pattern` and `update-pattern` when
there is anything in it; the bulk re-save lists the patterns that have messages.
The pattern editor shows the messages of a save as a notice
(`PatternSaveMonitor`), once, and again only when they change: the editor's own
blocks keep what they had until the page is reloaded, so every later save
removes the same things. The browse screen shows them as a snackbar after a
duplicate, a copy or an install.

**Every door is covered because there is one door.** An editor save, a create,
"Create theme pattern", a user pattern moved to the theme, a duplicate, a copy
of a plugin's pattern, a cloud install into the theme, the bulk re-save and an
agent's `create-pattern` and `update-pattern` all end in
`update_theme_pattern()`. So a pattern file that already holds IDs loses them
the next time its markup is saved for any reason. Three writes don't strip,
because none writes markup: a rename, which changes the `Title:` line as text; a
`Cloud:` reference, recorded or cleared the same way, since an upload is no
occasion to change what a pattern shows
([below](#deleting-duplicating-and-renaming)); and a conversion's repointing of
a reference in another file.

**The cloud export keeps the broad form.** `strip_attachment_identity()` is what
the porter always did: the attachment's attribute on six blocks, then
`wp-image-N`, an emptied `class`, and `data-id` wherever they occur in the
document. It is kept byte for byte because packages written that way are on the
service already and the `pbp/1` output is not this release's to change, and it
edits a copy that leaves the site, never a file. A theme write does not use it.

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
what importing a pattern's files writes, what `find-media` and `add-asset` hand
out, and what every theme save writes back through `restore_theme_file_links()`.
That step runs before the import and turns each URL of a file in the active
theme or its parent back into the call, so the theme's own files are never
fetched or copied on a save. Both read the same places: a `src`, an `href`, a
`poster` or an `object`'s `data` in the markup, a `url(…)` in a style written
into the markup, which is how a fixed or repeated cover names its picture, and a
block's `url`, `src`, `href`, `poster` or `image` attribute.

The import moves what a pattern shows into the theme. An image from anywhere on
this site goes to `assets/images`, as it always did. A video, an audio file, a
download or anything else the media library holds goes to `assets/media`
(`Pattern_Builder_Assets::THEME_MEDIA_DIR`), when it comes out of the uploads
folder and is a type WordPress accepts; a poster is an image and goes with the
images. Each file is brought in once however often the markup names it, through
the guard like every theme write. A file of the media library that is on this
server's disk is copied from there; only one that is not, as with media kept on
another host, is fetched over HTTP, since a site cannot always reach itself. It keeps its name, unless a different file is
already in the theme under that name: then it takes the name with a number
(`hero-2.jpg`), so the theme's own picture, or another pattern's, is never
written over; a file that is byte for byte the one already there is not copied
again. Every theme pattern write goes through this: a save in Pattern Builder,
Create theme pattern, a move to the theme, a duplicate, a copy of a plugin's
pattern, a pattern installed from the cloud, the abilities that write a
pattern, and a template's save. One that can't be fetched stays where it is
and is reported as still pointing at this site
([above](#what-a-theme-write-removes)). `get_theme_file_uri()` falls back to the parent theme's file, so one call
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
anywhere else. An agent reaches them through the abilities
([`abilities.md`](abilities.md#templates-and-template-parts)), and a person
through the Site Editor's own Save ([below](#save-goes-to-the-theme)); there is
no editing surface for them here, because the Site Editor already is one.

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

## Save goes to the theme

While the switch is on, saving a template, a template part or styles in the Site
Editor writes the theme's files, and a font the styles use from the Font Library
is copied into the theme with them. There is no export step, and nothing is left in
the database to render in place of a file afterwards. The person uses
WordPress's own Save. What follows is a template's save; a save of styles
differs where [Styles](#styles) says.

**These are the only core routes the plugin intercepts**, and
`Pattern_Builder_Save_To_Theme` is the one place it happens. It filters
`rest_dispatch_request`, which WordPress asks after it has validated the request
and run the route's permission check, and before `rest_request_after_callbacks`.
So core still decides who may save and what a valid request is, `Editor_Support`
still recomposes the response for the editor, and only the controller's callback
is replaced. The filter answers when the handler is the `create_item` or
`update_item` of core's `WP_REST_Templates_Controller` on the `wp_template` or
`wp_template_part` route, the template is the active theme's, and the switch is
on. Everything else is left to core:

- a request that carries `source: theme`, which is how WordPress's Reset removes
  a customization;
- deleting, autosaves and revisions, which have other callbacks or controllers.
  Core refuses to delete a template that is a theme file, so one saved this way
  is removed as any theme file is, or with the `delete-template` ability;
- a template filed under a theme that isn't active;
- every other entity. Pages and navigation menus in the same Save are saved as
  they always were;
- anything that isn't a REST save: `wp_update_post()` on a `wp_template` from
  WP-CLI or another plugin writes a row, as before. Only the editor's route is
  intercepted, because that is the one whose answer the plugin can see through.

The actions core fires after it has inserted a template's post don't fire for an
intercepted save, since there is no post to hand them.

**What a save does.** The markup is given its references back and cleared of
this site's data (both below), then written through
`Pattern_Builder_Template_Store`, which asks the guard, writes into the active
theme's folder and removes a customization of the same slug. A parent theme's
template saved from a child theme is written into the child, and a template a
plugin registered becomes the theme's own file of that slug, as a customization
of it would have been the site's. A request with no
content, which is what Save to theme sends for a customization nobody is
editing, writes the markup stored on the site. A title and a part's area go to
`theme.json` as the store records them; a description has nowhere to go in a
theme and is dropped. A new template or part is created as a file, under a
numbered slug when the one asked for is taken, as core numbers a second row of
a name. A template made in the Site Editor is offered to every post type, where
one that `theme.json` lists is offered to pages unless the entry says otherwise,
so its entry names `page` and `post`, the two types every WordPress has. The
site's own post types are this site's, and listing them would carry them to
sites that have none of them. WordPress's own hierarchy templates (`single`,
`page-about`) get no entry, and a title sent for one is answered with a note
that WordPress names it.

**Whose markup it is.** Someone without `unfiltered_html`, as a site
administrator on a network is, cannot put a script into a post, and a template
file is served to every visitor of every site that uses the theme. So their
markup passes the filter core saves a post through, `wp_filter_post_kses()`,
before anything else reads it.

**The order of a save**, which is the order the rest of this section follows:
ask whether the file can be written at all; filter the markup; read what the
editor sent beside it; decide each Navigation block and take out what names a
row; restore references; turn links into paths and find the blocks that hold a
file of this site; make patterns of those; write the file; record its title and
area. Everything that can refuse without writing comes before the first write.

**If the write fails, the save fails**, with the reason, and nothing falls back
to the database: a row would hide the file again. That includes the guard's
refusals when someone has set the switch on, and the refusal names the switch.
A save that fails leaves the theme as it found it. `store_file()` puts the
template file back when its title or area could not be recorded in
`theme.json`. `undo_writes()` puts back three kinds of file and no others: a
pattern file the save made is removed, a pattern file it wrote over gets its
earlier content back, and a file a pattern write brought into the theme's
`assets` folder is removed. No file in `assets` is ever written over, so there
is none to restore. When something throws while the template itself is stored,
what was thrown goes on, and what is undone depends on the template's file. The
store writes the file before it records the title and folds the customization
in, and a plugin's hook on removing that row can throw after the file is
written. So the bytes of the file are compared with what they were before the
save (`undo_unless_written()`): while they are the same, the patterns are
undone as above; once the file was written it references them, and they stay,
so the theme is consistent either way and the file never references a pattern
that is gone. The agent's `create-template` and `update-template` do the same.

**A save over a file that changed is refused.** With each template it reads for
editing the editor is given the mark of the file as it then was, in
`pattern_builder_theme.file`, and sends it back with the save as
`pattern_builder_file`. When the file is no longer that file, because someone
else saved the template or the file was edited or checked out, the save is
refused with 409 and `pattern_builder_theme_file_changed`, and the file stays
as it is. A save that would write exactly what is there, which is what a request
sent twice comes to, is not a conflict. The mark is the content's, not a time, so
two saves in a row never trip it: each answer carries the new mark. A request
that sends no mark is not checked, which is every client but the editor, and an
editor that was opened while the switch was off: it was sent no mark, and its
saves are unchecked until its page is loaded again.

**One refusal names every file.** Before it refuses, the save collects each file
of its own whose mark no longer matches and that it would change: the template's
file and the media patterns below. The refusal names them all, and carries the
mark of each as it is now (`files`, `marks`). When the person, shown it, chooses
**Save anyway**, the editor sends those marks back as
`pattern_builder_overwrite`, and the save overrides the refusal for exactly
those files as they were when they were named. Save anyway makes the refused
save again as it was made: a save of the edits on screen, or the call of the
plugin's own save, Save to theme on a customized template's notice among them,
which has no edits to save when nothing was changed on screen and would send
nothing as a save of the edits. A file named that changed again
since, or one that changed and was not named, is refused again, with every file
that differs from what the editor read named once more, so a second Save anyway
covers them all. When one Save holds several templates whose files changed,
each template has its own notice and its own Save anyway.

**So is a save that would undo a change to one of the template's media
patterns.** The editor is also given, in `pattern_builder_theme.patterns`, the
mark of each pattern made of the template's media
([below](#nothing-of-this-sites-is-written)) that the template references, by
name, and sends them back as `pattern_builder_patterns`. A mark is checked for
every pattern the editor sent one for, whether or not it is still the
template's own (`changed_patterns()`). When the pattern's file is no longer the
one marked, because it was edited by hand, checked out or saved in Pattern
Builder while the page was open, the save may keep the reference to it as it
is, and nothing else: one that would write over it, make a new pattern of the
page's copy of it, or drop or replace its reference is refused in the same
way, naming the pattern's file. That is a pattern whose reference the file
lost, or one such a pattern places. **Save anyway** then keeps what the page
shows: it writes over a pattern that is still the template's own, and puts the
page's copy of one that is the person's into a pattern of its own, leaving
theirs as it is. The refusal says which is which: that saving would write over
the change to the template's file and to its own patterns, and that Save anyway
leaves as it is each pattern that is no longer the template's own
(`file_changed()`). Each answer carries the marks as that save left them, so the
page's own saves, and a save after an undo, go on. A pattern the template did
not reference when the editor read it has no mark: it is a pattern left behind,
and is reused only while its file is no newer than the `read` time the save
carries (`may_write_over()`); one changed after that is someone's newer work,
and the picture gets a pattern of its own. Both times are whole seconds, so a
pattern changed in the second the editor read the template counts as no newer.
A save that sends no marks, which is every client but the editor, is not
checked.

**The answer is core's own.** Once the file is written the template is read
back with `get_block_template()` and prepared by the same controller, so the
editor receives what WordPress answers for a theme file: `source: theme`,
`wp_id: 0`, `has_theme_file: true`, no author, no modified date, the same
`id`. Two things are added: a `pattern_builder_theme_save` field carrying the
path written, any notes and the names of the patterns the save wrote, and an
`X-Pattern-Builder-Theme-File` header.
Nothing loads the template before the file is written, because `Editor_Support`
recomposes a response from the first load of a template in the request. Core
keeps each `theme.json` it has decoded for the rest of a request, so the title,
area and post types just recorded are put on the template from the store's own
reading before it is prepared.

### References are restored

WordPress hands the editor a template with its patterns inlined, and saves what
comes back. Written as it arrives, a theme file would lose every
`<!-- wp:pattern -->` and gain a copy of each pattern as this site renders it:
this site's language, this site's address in every image. What arrives differs
by version and by place:

| | WordPress 7.2 | WordPress 6.8 |
|---|---|---|
| An unsynced pattern of one block | inlined, its root marked `metadata.patternName` with the pattern's title, description and categories | inlined, with no mark |
| An unsynced pattern of several blocks | inlined, with no mark | inlined, with no mark |
| A pattern nested in a pattern | inlined with it | inlined with it |
| A synced theme pattern | kept as a reference, or inlined: both were captured (kept in a template, inlined and marked in a template part) | kept as a reference, or inlined: both were captured (inlined in a template, kept in a template part) |
| A pattern placed from the inserter | marked `metadata.patternName` | marked `metadata.patternName` |
| `core/template-part` | kept, with `theme` added | kept, with `theme` added |

So the mark can't be relied on, and `restore_references()` goes by content.

- **Which patterns are looked for, and where.** The ones the file referenced
  before the save, and the customization's when there is one, each as often as
  it was referenced and in that order; and a pattern *of the theme's* at a block
  the editor marked with it. Blocks that merely equal a pattern, with no
  reference left to account for them and no mark, stay blocks: the file placed
  the pattern once, and a second run like it is something someone made. A mark
  naming a pattern of a plugin's or of core's is not followed, since a reference
  to it would make the theme need whatever registered it.
- **What counts as the pattern.** A run of sibling blocks that equals the
  pattern's blocks with every reference in both followed down to plain blocks,
  so it doesn't matter which nested reference the editor kept and which it
  inlined. The longest pattern that fits is taken. Where two patterns have the
  same blocks, the run goes to the one that still stands there, then the one
  marked, then the one the file reaches first, so no reference changes what it
  points at.
- **A pattern placed from the inserter** and left unchanged is written as a
  reference too. In a post that would be a copy; a theme file that held a copy
  would hold this site's rendering of it. The response notes it, since the
  blocks follow the pattern from then on.
- **A run that was changed is blocks.** Someone edited the copy, so the copy is
  the truth: it is written inline, without the mark and without the title,
  description and categories WordPress copied onto it. The response notes each
  reference the file had and no longer has, and the editor shows the note.
- **A reference the editor kept** is written as it is, whatever it names.

**What the blocks are compared with** is the editor's own writing of the
pattern, where the editor sent one. The editor does not keep a pattern as its
file has it. Parsing runs every block's migrations, showing a block lets it
rewrite itself, and writing it back spells attributes and HTML the editor's
way: a paragraph's `align` moves into `style`, a button's `width` becomes a
`style.dimensions.width`, a Post Date gains a binding, and the next WordPress
will do something else again. A table of such rewritings kept on the server
never keeps up, and each one it misses costs a reference.

So the editor bears witness. With every template it reads for editing, the
server sends a `pattern_builder_theme` field: `references`, every pattern the
file references and every pattern those place; `read`, when it was read; and
`file`, the mark of the file as it then was.
When the template is saved, the monitor's middleware adds
`pattern_builder_witnesses` to the request: for each of those patterns and for
each the editor marked a block with, `serialize( parse( content ) )` of the
pattern as the editor was given it (`witnessesOf()`). `restore_blocks()` then
looks for each pattern twice, first as its witness and then as its file, so a
pattern the editor sent no witness for is still found the old way.

A witness is trusted for one thing. It can make saved blocks equal to a pattern
the file already referenced, or a pattern of the theme's the editor marked, and
so put that reference back. It is never written anywhere, it cannot add a
reference the file did not have, and it cannot name a pattern that isn't
registered; at most 400 are read, and 1 MB in all, which costs a save some tens
of megabytes of memory at the most. Past the cap the rest go unread and those
patterns are compared with their files. The worst a false witness does is turn
blocks of the file's own into the reference the file had; sending one takes the
person's own nonce.

**A witness is never read for a pattern a save may write.** The editor bears
witness to a pattern as its page was given it, and keeps that for as long as
the page is open. The only patterns a save writes are the template's own media
patterns ([below](#nothing-of-this-sites-is-written)), and after a save wrote a
new picture into one, the editor's witness of it is the old picture. Undo
brings the old picture back, and blocks that equal a stale witness would be put
back as the reference, which now shows the new picture: the save would answer
200, write nothing, and lose what the editor showed. So
`forget_witnesses_of_own_patterns()` drops the witness of each of this
template's own media patterns before anything is compared, and such a pattern is
compared with its file as it is now. Blocks that differ from it are a copy
holding a picture and go through the media move, which writes them back into
the pattern: a reload shows what the editor showed.

Compared with its file, the page's copy of such a pattern is a difference too
when the pattern was changed elsewhere while the page was open, and the move
would write the old copy over the newer file. That is what the pattern's mark is
for ([above](#save-goes-to-the-theme)): the save is refused, and only **Save
anyway** writes over it. A pattern rewritten in Pattern Builder's editor is no
longer the template's own ([below](#nothing-of-this-sites-is-written)), so its
witness is read like any other's. Every theme pattern but the template's own is
written by no save, and one rewritten elsewhere, after the page was given it,
has an old witness: blocks that equal it are put back as the reference. They are
the copy the editor was given of a pattern the file referenced and nobody
changed here, which is what the reference stands for, so nothing of the
template's is lost and the newer pattern stays. The editor stops sending a
witness for a pattern a save reported writing, and reads the theme's patterns
again ([below](#what-the-editor-shows)). So a pattern the page's own save made,
and a person then changed in Pattern Builder while the page stayed open, has no
witness: the page's copy is compared with the newer file and differs, and it is
the pattern's mark that refuses the save, rather than the copy going into a new
pattern beside the person's. The server relies on neither the witness nor its
absence.

**What "equals" means** is decided by one rule: when in doubt, the blocks
differ. Taking a pattern for a change costs a reference and says so. Taking a
change for the pattern would replace someone's work with the reference, with no
row and no revision to get it back from. So `signature()` compares a block's
name, its attributes *under their keys*, its HTML, and its inner blocks. Against
a witness almost nothing needs evening out, because both sides are the editor's
writing. What is left is what the editor does only once a block is *shown*,
which no parse reproduces, and the few differences between a file written by
hand and one the editor wrote, for the patterns compared with their files:

| Evened out | Why |
|---|---|
| An attribute absent, and the same attribute at the default its block type declares | The editor drops a default; a file written by hand may spell it. It is the whole attribute or nothing: a key left out of an object is read by each block in its own way, so `{"query":{"perPage":3}}` is not the same as that with the rest of the default spelled. A `false` that is not the default is a value. |
| `metadata.patternName`, and the description, categories and name beside it when they are that pattern's own | WordPress copies them onto the root of a pattern it inlines. A name someone gave the block is kept. So is the name of a block bound to `core/pattern-overrides`, which is what its content is filed under; a block bound to any other source is named like any block. Where the pattern's own block has a name, one WordPress keeps it and another writes the title over it, and either reads as that name; no name at all is someone having cleared it, and is a change. |
| The `metadata.name` of a block bound to a source, when it is the source's label | The editor names such a block once it shows it. |
| A template part's `theme`, when it is the active theme | The editor adds it. |
| A paragraph's `align` against `style.typography.textAlign` | WordPress 7.2 moves one to the other on load. Captured in `tests/php/fixtures/save-to-theme/editor-7.2.json`. |
| A Query Loop's `queryId` | A counter the editor numbers the queries on a page with. |
| A Query Loop's `perPage`, when the query takes the request's own | The editor writes the site's posts-per-page setting over it. |
| A Spacer's size (`canonical_spacer()`) | Shown inside a row or a stack, a Spacer's `height` becomes `0px` and its size moves to `style.layout.flexSize`, a preset resolved to its value on the way; and a Spacer that says no size is as tall as its block type says. So the size is read from the attributes, and the `height` and `width` declarations of the HTML's `style` are left out of the comparison. Everything else in a Spacer's HTML is compared like any block's: an anchor or a class someone added is a change. |
| What names a row of the database, and a Navigation block's `ref` | Taken out of both sides first, by the same code that takes it out of the file. See [below](#nothing-of-this-sites-is-written) for when a block keeps no menu. |
| Whitespace with no words in it, beside the tag of a block-level element or at the edge of a block's HTML | The indentation of a file written by hand. A space at the start or end of someone's words is theirs, as is whitespace inside text, beside an inline tag, and anywhere in `pre` or `code`. |
| The order of a tag's attributes and of its classes; the order of style declarations that set different properties; an attribute with no value against the same one empty; `&amp;` against `&` | The editor writes them its own way. Two declarations of one property keep their order, since the last is the one that counts. |
| `wp-block-heading` on a heading | Added to headings written before WordPress gave them one. |

Everything else is a difference, including an empty object against none
(`"layout":{}` is not a missing `layout` to the block that reads it), a value
moved from one attribute to another, text outside any block, a comment, the body
of a `script` or a `style`, the order of `rel`, a doubled class, and a number
written as a string. `Test_Save_To_Theme_Equality` holds some eighty changes to
being changes, read in both directions, and the rows above to being the
pattern.

**How this is held.** Twelve patterns shaped like the ones a theme ships, each
holding something the editor rewrites, are in
`tests/e2e/fixtures/save-to-theme-patterns`. A browser test puts each in a
template part by itself, opens the part in the Site Editor, adds a paragraph
and saves, on both versions, and every reference has to be there afterwards.
Run with `PATTERN_BUILDER_CAPTURE` naming a file, the same test writes down
what the editor sent, and those captures
(`tests/php/fixtures/save-to-theme/survivors-7.2.json` and its 6.8 twin) are
what the server's own tests save.

A pattern with no witness whose markup the editor rewrites in a way that is not
in the table reads as changed, and is treated as any changed copy is: written
inline with the note, or, where it holds media, as a pattern of the template's
own (see [below](#nothing-of-this-sites-is-written)). The pattern it came from
is never changed either way. The editor always sends its witnesses, so this is
a client that is not the editor.

### Nothing of this site's is written

There is one implementation of what names a row of this site's database, and a
template save uses it as every theme pattern write does:
`Pattern_Builder_Site_Data::strip()`, whose table is
[above](#what-a-theme-write-removes). An attachment's ID goes with the class
that repeats it, a navigation link's page ID goes, a Query Loop's filters by
category, author or post go, and `messages()` gives the sentences for whatever
changes what a block shows, which the response carries as notes and the editor
shows.

What is a template's own is in `Pattern_Builder_Save_To_Theme`, because a
template file is plain HTML: it has no PHP to call, which is how a pattern file
reaches the site's address and the theme's folder.

**A menu is written into its block.** A Navigation block names its menu by the
ID of a `wp_navigation` post, and the editor gives a block that names none the
site's own menu as soon as it shows one. A theme carries a menu as the blocks
inside its Navigation block, so that is what `with_menus_written()` writes: the
menu's links as inner blocks, through the same rules as everything else, and no
`ref`. The site shows the menu it showed, and the file names no row.

One kind of block is left bare instead, and **each block is decided by itself**,
against the Navigation block in its own place in the file with every reference
followed. A block stays bare when all of this holds: the block in its place in
the file held no links; it comes back naming the menu that block would show
anyway; and nobody has built or changed that menu since the editor read the
template. `menu_is_untouched()` says no for a menu the editor saved a change to
since its page loaded (`pattern_builder_menus`): the editor reads a template
again after every save, so the times alone would call such a menu old. It says
yes for a menu that was not modified after the `read` time the editor sends
back; for a menu nobody built, which the editor lists in
`pattern_builder_fallback`: the one WordPress answered with for blocks that name
none, which on a site with a classic menu or no menu at all it makes there and
then, after the template was read, as long as the editor has not saved it
since; and for a menu that is only the list of the site's pages. A menu the
editor itself made or changed is someone's work. So a theme that means "the site's menu" keeps meaning it,
and a menu someone built for that block in this session goes into the theme.
When the file's Navigation blocks and the saved ones don't line up one to one,
or the editor did not say when it read the template, nothing is known and every
menu is written out. A block that carried its links in the file is never written
bare, whatever another block in the same file was.

What happened is always said: a note for a block left bare, naming the menu it
shows here; a note for a menu written into its block; and a note for a menu
that can't be read, which leaves the block naming none. A note is said only of
a block that is still in the file, not of one inside a pattern that went back as
a reference.

**A menu's link to a file.** A menu may link to a PDF in the media library,
which no theme file can reach. `menu_without_files()` leaves that one link out,
with a note naming it and the menu, and writes the rest. The menu's content also
passes `wp_filter_post_kses()` for someone without `unfiltered_html`: whoever
saved the menu, it is this person writing it into a file.

For comparison, a Navigation block with no links is one thing and a block with
links another, so a menu someone built for a pattern's bare block is a change to
that copy of the pattern, and the copy is written as blocks.

What the editor then does is core's own, and is worth knowing. A Navigation
block that holds its links is edited in place until someone works on the menu;
then WordPress makes a new `wp_navigation` post of the links and names it. The
next save writes that menu into the file again. So the file always holds the
menu, and each session spent editing the menu in the Site Editor leaves one
more `wp_navigation` post on the site. A save that only touches something else
makes none.

Two things about saving are the monitor's to arrange, in its `apiFetch`
middleware. One Save sends the template and the menu at the same moment, and a
template that arrived first would be written with the menu as it was before, so
a template's request waits until every menu of the Save has been answered. It
*fails*, saying so, as soon as a menu it shows has failed, whatever else of the
Save is still saving: a template is never sent beside a menu it shows that
failed. After twenty seconds it stops waiting, and fails only if it shows a menu
still unanswered; otherwise it is sent.
A menu's save does not always start with the template's: WordPress takes a lock
on each record it saves, and the lock waits for any read of that menu or of a
list of menus to end. So a menu with changes to save that WordPress is reading
(`menusUnanswered()`) is waited for too; once the read ends, its save has
started if the Save holds it. Which menus the Save panel was left to save is
the panel's own state and no store's, so the wait goes by what holds a menu's
save back rather than by the panel's list. That also means a template that
shows a menu still being read at twenty seconds is refused even when the menu
was left out of the Save: whether it was is not known, and refusing leaves no
file written and the template still unsaved, which is what the screen then
says. The words differ with what is known. A menu whose save started, or one
this Save already saved, "had not finished saving"; a menu only being read "was
still loading".

And a menu built from a Navigation block changes the menu and nothing of the
template, so the editor saves the menu alone and the file would never hear of
it. After a change to a menu is saved, `followMenus()` saves each template or
part that shows it and was not part of the same Save, as it is on screen.
Nobody pressed Save for that, so it is held to less than a save is:

- **Only a template's own blocks.** The blocks on screen belong to a template
  part when they are inside a `core/template-part` block, and to the document
  being edited when that document is a template or a part
  (`templatesShowingMenu()`). A page's blocks are the page's, in the post editor
  and in the Site Editor alike, whichever template shows it, and so are the
  blocks inside a synced pattern. So a menu edited from a Navigation block in a
  page's content writes no template, and one that sits in a template outside
  any part is followed only while the template itself is being edited.
- **Not one with edits of its own** that were left out of the Save; its own
  next save writes the menu.
- **It says what it is,** with `pattern_builder_follows_menu`, and the server
  holds it to three things before it writes anything. The file has to be the
  one this editor read: the save carries the file's mark like any other, and
  where the mark is missing or is not the file's, it is refused, with no Save
  anyway to offer. It may not have a picture to move into a pattern, which is
  more than a menu. And what it would write has to be the template as the
  editor read it, every reference followed, but for the menus its Navigation
  blocks name or hold; a Navigation block's own settings are the template's and
  have to be the same (`shape_without_menus()`). "As the editor read it" is the
  file, or the editor's own writing of the file, which the save carries as
  `pattern_builder_document`: WordPress 7.2 rewrites a part written by hand as
  it parses it, a button's `width`, a text alignment, a Post Date, so an
  untouched part does not come back as its file. The editor sends that writing,
  and the server reads it, only while the template is the theme's file
  (`source: theme`). For a customized one what the editor read is the row, not
  the file, so the save is compared with the file alone and refused: a newer
  file from git is never written over with an old customization by a save
  nobody pressed. Each refusal is the same 409
  and says which of the three it was; the file is left alone, and the monitor
  says in a notice that the menu was saved and the part was not updated.

**A link becomes a path.** An address on this site that isn't a file becomes a
path from the site's root, so the file reads the same wherever the theme goes.
The site is its host under either of `http` and `https`, and only what is under
its own address: where WordPress is in a folder of its host
(`https://example.com/blog`), `https://example.com/blog/about/` becomes
`/about/`, with a note that the folder was taken off, and
`https://example.com/other/` is somewhere else and is left as written. On the
site in the folder itself such a path no longer resolves; a theme file has no
way to say "this site's root". A link that names a page by its number
(`/?page_id=4`, which is every link while a site has no permalink structure) is
written as a path too, with a note that the number is another page, or none, on
another site.

Only an address that is an address is rewritten: the whole of a block attribute
that holds one, or one of the HTML attributes that do (`href`, `src`, `poster`,
`data`, `action`, `cite`). Words someone wrote are theirs, whatever they spell:
text is never read, and neither are the attributes that hold words
(`TEXT_ATTRIBUTES`: a `label`, a `title`, an `alt`, a `caption` and the like).

**A template that shows a picture shows it by way of a pattern.** A template
file is plain HTML and cannot say where the theme is; a pattern file is PHP and
can. So a block that shows a file of this site's media library is never written
into a template with the site's address, and the save is not refused for it:
`media_as_patterns()` gives the block to `update_theme_pattern()` as a pattern
of its own, which copies the file into the theme's `assets` and writes the call
that loads it from there, as it does for any theme pattern, and the template
gets the reference. Attachment IDs and `wp-image-N` go, as in every pattern.

What counts is where the picture is named, not which block names it: an Image, a
Cover, a Media & Text, a Video or its `poster`, an Audio, a File; a background
image on a Group, a Column or any other block
(`style.background.backgroundImage.url`); and a `url(…)` in a style in the
block's own HTML, with or without an attribute that names the same file. The
unit that moves is the block that shows the picture, with everything inside it:
a Cover goes with its inner blocks, a Group with a background goes with what it
holds. A block that only *contains* such a block stays in the template, around
the reference. A file already in the theme's own folder is handled the same
way without being copied again, since the pattern write turns its address back
into the call. An untouched pattern that holds pictures is not part of this at
all: it stays the reference it was ([above](#references-are-restored)). The
response says what was moved: a block of the media library's that the save made
a pattern of, or whose file it brought into the theme. A block whose picture was
the theme's already is said to be written as a pattern, and a pattern of the
template's own written again with what was changed in it, its file in the theme
already, is said to be that. A pattern written again exactly as it was is not
mentioned. That is what a page that placed a picture sends with every later
save until it is loaded again, since it still holds the block as it placed it.

Three things are done to an address on the way. Media is found however it is
addressed (the site's host, the other scheme, no scheme, a path from the root)
and is written in full before the move, because the pattern write moves a file
it is given with this site's own scheme and host (`with_media_absolute()`). A
query after a file's name is dropped: `hero.jpg?v=2` is `hero.jpg`. And the
other sizes of a picture, listed from this site in a `srcset`, are left out
with a note, along with `sizes` when none is left: a theme carries the one file
its block shows and has no generated sizes to list.

**Such a pattern is marked as made here, and only one still as it was made, and
as the editor read it, is ever written over or reused.** It is unsynced, kept out of the inserter and
titled after the template and the block ("Header image"), numbered like its name
when the name is taken ("Header image 2"), so two pictures of one template are
told apart in a list too. Its file's header is `Title`, `Slug`,
`Inserter: no` and the mark, and nothing that explains it: no `Description`
line is written for one that has no description, where every other pattern
file carries the line empty (`build_pattern_file_metadata()`). Its name begins
`template-media-` (`MEDIA_PATTERN_PREFIX`) followed by the template's slug, and
the mark is `Template Media: parts/header`: the template it was made for, as
that template's path in the theme. On the next save the editor sends the pattern
back inlined and unchanged, and it is restored to the same reference like any
other, so there is still one pattern.

When someone changes the image, `is_own_media_pattern()` decides whether the
pattern is the template's own to write over. It has the name; its file's header
is exactly the one written for it (`header_as_made()`): the title as made, which
is the template's title and the word for the block, numbered when the name is,
the slug, `Inserter: no` and the mark naming *this* template, and not one line
more; and nothing else places it — no other file of the theme, no pattern a
plugin registered, no post but this template's own customization
(`Pattern_Builder_References::places()`). The title is compared letter for
letter: its word has to be one of the words for a block, or the title of a
registered pattern a copy was named after (`is_made_word()`), so a title changed
by hand in a letter's case or its punctuation alone is a title changed.

**Every write of one pattern but the one that makes such a pattern takes the
mark out.** `update_theme_pattern()` drops the `Template Media:` line unless the
caller asks it to keep the line (`template_media`). The save of a template's
media asks; so does **Reprocess All Theme Patterns** on the Configuration
screen, for each file that had the line, since it re-writes every one of the
active theme's own pattern files and is nobody editing one of them
(`has_template_media_line()`). So a
pattern a person saved in Pattern Builder's editor, through an agent, by
duplicating it or by any other write of that one pattern is theirs from then on,
even when only its blocks changed, and the template's next picture gets a
pattern of its own; the one they edited stays as it is, a pattern the template
no longer uses. A rename in the editor changes the `Title:` line alone and
leaves the mark, and the new title is enough.
By hand, the header is what a file can show: one a person put in the inserter,
retitled, described, filed under a category, gave keywords or made synced, or
wrote a line of their own into, is theirs. So is one whose template has since
been given another title. Only a person who changes the blocks of such a pattern
by hand, and leaves its header as it was, leaves no trace a file can show.

A pattern that passes, and whose reference the file lost, is written over with
the block that is its copy, unless its file changed after the editor read the
template, which refuses the save ([above](#save-goes-to-the-theme)). Each such
pattern is paired with its copy before any block is given a pattern
(`own_copies_paired()`): the block the editor marked with it, and otherwise the
block of its own kind most like it, by the longest run of block names the two
share (`likeness()`), then by showing the same file, then by having more
attributes the same, then by coming first. Where the block stands is not asked:
someone who moves the template's pictures about and changes them has not
swapped what each pattern is. A block of another kind never takes the pattern,
nor does a block marked with, or standing in the place of, the copy of a pattern
that is not the template's own. A block left unpaired gets a pattern of its own,
or one the template left behind. A block that would get a new pattern first
takes one of the template's own that nothing references any more, by its name
(`orphaned_media_patterns()`): a picture placed and saved, then taken out and
saved, leaves its pattern behind, and the next picture that would be named the
same is written into it rather than into `…-image-2`. Such a pattern passes the
same test, with the template's own file not placing it either, and its file is
no newer than the editor's reading of the template. It is reused rather than
removed: nothing is deleted from the theme, and a pattern stays put until the
template has a picture for it. The picture it held before stays in the theme's
`assets` folder, and once the pattern holds the new one nothing in the theme
uses it: a save never removes or writes over a file in `assets`, since the
editor's undo may still show it and a file there may be something else's. In
every other case the block gets a new pattern, numbered when the name is taken.
So a hidden pattern someone wrote and titled "Header …" is never touched, nor
one a person has made their own, a pattern another template has come to place
is left for it, and two parts with one title each get their own.

**A copy of a pattern that holds a picture moves whole.** Blocks that came from
a pattern and were changed in the template are saved, never refused. With no
picture in them they are written as blocks. With one, they are written as a
pattern of the template's own, named after the pattern they were ("Header
Hero"), and the note says so and that the pattern itself was not changed. The
copy moves as one piece, so a picture is never split from the group it came in.

A pattern of the template's own whose file was deleted while the page was open
has no file to write over, and the page's copy of it is made a new pattern,
which takes the same name where that is free. Nothing registers the deleted
pattern any more to say what it was titled, so when the copy goes into a
pattern of that name, a name on it that is the new pattern's title is the one
WordPress 7.2 copied onto it, and is left out
(`without_name_of_a_deleted_pattern()`).

WordPress 7.2 marks the one block of a one-block pattern, and 6.8 marks
nothing; no WordPress marks a pattern of several blocks. A mark is the editor's
word: `media_by_copy()` moves a marked block as that pattern's copy wherever it
stands, and each block marked with a pattern the file lost accounts for one of
the references lost, so nothing else is looked for in its place. What no mark
accounts for, `media_by_lost_pattern()` finds by place and by shape, the same
way on every version.

A copy is known by where it stands and by its shape, never by its settings. The
file's blocks and the saved ones are laid side by side, list by list, every
reference on both sides followed to the blocks it stands for, so a pattern of
several blocks takes as many places on either side and a reference the save put
back stands beside the reference it was (`placed_side_by_side()`). Two blocks
can stand in each other's place when they have the same name and are the same
block, or are alike enough (`likeness()`): the longest run of block names the
two share in order, depth first, their own names included, has to be more than
the name alone when the file's block holds blocks, while a block that holds
none is stood in for by any block of its name. Of the ways to lay the two lists
side by side in their order, `side_by_side()` takes the one that pairs the most
blocks, a block the same on both sides counting twice, and of those the one
whose pairs are most alike, by that run first and then by the nearer size. So a
block someone added, moved or took out moves nothing else from its place, and of
two blocks of one name the one more like what stood there is taken for it: a
group someone placed in front of the copy, holding a picture alone, is not the
copy of a group of a heading and a picture, and a block of the file moved past
the copy stays that block. Being alike enough only decides between blocks that
compete: between each two pairs found that way, what is left on both sides is
laid side by side again by name alone, the more alike first. So the one block of
the pattern's root name in its place is its copy however little else it kept: a
Cover whose paragraph became a heading, was taken out or was replaced by
buttons, its picture changed too, is still the copy, as it is on 7.2 by its
mark. Then:

- a saved block laid beside one of the lost reference's top-level blocks is its
  copy, whatever it gained or lost inside: a group of a heading and a picture
  that gained a paragraph is still the copy, and moves whole. For a pattern of
  several blocks each top-level block is a unit of its own, the one that holds
  a picture moves and the others are written as blocks;
- a saved block laid beside a block the file had around the reference is that
  block, whatever its settings, and is never taken for the copy. So when a
  header group held the pattern, and the pattern was taken out and a picture
  placed in the group instead, the group stays in the template, with a
  background colour given to it or not, and the picture alone becomes a
  pattern;
- a place nothing is laid beside decides nothing: a block of another name
  there, or a saved list in which the block around the reference is gone, finds
  no copy, and each picture there moves by itself.

A copy laid beside no place, because it was moved past another block of the
file, is looked for among the saved blocks nothing was laid beside
(`moved_copy()`): a block with the name of the pattern's block that holds a
picture and is alike enough, and of those the most alike, in no copy already
found. With no place to go by, alike enough is asked of every block: it shares a
block besides its own name with the pattern's block, or it shows a file the
pattern's block shows (`same_media()`), so a moved Cover whose paragraph became a
heading is the copy while it keeps the pattern's picture. That
is done only for a block 7.2 would have marked, the one block of a one-block
pattern or a one-block pattern placed among the blocks of another, so a moved
copy moves whole on 6.8 as its mark moves it on 7.2. A copy that is a one-block
pattern placed in another is named after that one-block pattern, by its mark on
7.2 and by its place on 6.8.

So an edit gives the same files on 7.2 and 6.8, except where the mark says
more than the shape can. 7.2 follows the mark; 6.8 decides by shape, and can
choose otherwise in three cases:

- in the copy's place, another block of the same name is more like the
  pattern's block than the copy is, or is as like and comes first;
- the copy was moved, and another block of its name holding a picture that
  nothing was laid beside is more like the pattern's block, or is as like and
  comes first; or the copy is not alike enough at all (the pattern's block
  holds blocks, and the copy keeps none of them and none of its pictures), and
  then 6.8 finds no copy;
- for one of the template's own patterns, another block of its kind is more
  like the pattern than the copy is (by its blocks, then its picture, then its
  attributes), or is as like and comes first.

Either way every block is written and no pattern a person made or changed is
written over; only which blocks go into which pattern, and what a new one is
called, differ.

One pattern placed twice is two places, each looked at by itself, as many as
the save lost: when the copy inside a group is untouched and goes back as the
reference, and the copy at the top had its picture changed, the one at the top
is the copy, though it has the shape and the depth of the group around the
other. Each reference the file lost gets one note: that its copy became a
pattern of the template's own, or that the file no longer references it, never
both. The second is said only when the file as written references the pattern
nowhere: a pattern placed twice and edited in one place is still referenced.
It says that what is there is written as blocks only when the save made no
pattern; otherwise the notes about the patterns it made say where the pictures
went.

**The pattern is read back, and one thing still refuses.** After the write the
pattern file is read, and if any of the files' paths is still in it the file
did not move: the save is refused and everything written for it is undone, so
nothing that stayed on the site is ever written out silently. With the store
moving a picture wherever a block can name one, what is left is a file that is
not on this site's disk, and the refusal says exactly that
(`unmoved_file_problem()`); a file of another theme, or of a kind the media
library does not accept, is refused in the same way with its own words.

*Refused, naming it, because it can't be said without the site and can't be
moved:*

- a `core/block`, which references a synced pattern stored on the site by its
  post ID (`site_pattern_references()` finds them). The refusal names the
  pattern and says to move it to the theme first;
- a file under the content, includes or admin folders that is in neither the
  media library nor a theme, such as a plugin's asset;
- media that is not on this site's disk to move, or that the theme could not
  take. The pattern begun for it is removed, with whatever it brought into the
  theme.

And two refusals that are about the file rather than the site, both
[above](#save-goes-to-the-theme): a save over a file that changed since the
editor read it, and a save sent after a menu that would change more than the
menu.

`queryId` is left alone: it numbers a query on the page and names no row. The
active theme's own `theme` attribute on a template part reference is dropped by
the store. Blocks other plugins hooked into the template arrive as blocks and
are written as blocks, as core's own theme export writes them.

The file is written with `safe_file_replace()`, beside the old one and renamed
over it, so a request that reads the template during a save reads one or the
other.

### Styles

Saving styles in the Site Editor is the third save that goes to the theme.
WordPress keeps what a person changes in Styles as one `wp_global_styles` post
per theme, laid over the theme's own `theme.json` on every request. The same
filter answers the update of that post (`update_item` of core's
`WP_REST_Global_Styles_Controller`, for the active theme's post) and hands it to
`Pattern_Builder_Styles_To_Theme`, which writes what the save changed into the
theme's file and takes it out of the post. What the post held before the save
and still holds stays in it, and so does what no file can take; a post that
held nothing else is left empty. Revisions, the theme's own styles and the
variations list are other routes, and core's.

**Core checks the save first.** The controller's callback is what validates a
styles save, and replacing it would skip that. So the fold starts by asking core
what it would have stored: `Pattern_Builder_Global_Styles_Checks` runs the
controller's own preparation, which validates the site's CSS and fills in the
half of `settings` and `styles` the request left out, and then the
`content_save_pre` filters every post's content passes on its way into the
database. That is where WordPress takes out what the person saving may not
write: for someone without `unfiltered_html`, as a site administrator on a
multisite network is, `wp_filter_global_styles_post()` drops every property it
doesn't know to be safe, and every `css`, which needs `edit_css`. What is folded
is what comes out. Core validates the site's CSS and no block's, so each block's
`css` is put through the same check before it goes into a file. A person's CSS
does not go through `Safe_Css`, which exists for CSS that arrives from somewhere
else ([`cloud.md`](cloud.md)).

**Made over what.** The editor lays what it sends over the theme's styles as it
read them. Laid over files that have changed since (another tab, another
person, `git pull`, an agent's `set-global-styles`), a save would take back
whatever changed. So the server names what the theme's styles are read from:
`base_token()` is one value over the version, settings and styles of the
theme's and the parent's `theme.json` and every file in their `styles` folders,
each taken as data with its keys in order, so a file set out another way, keys
moved about by hand, a list of templates that changed, and the language the
editor is in make no difference. The editor gets it with the page
(`saveToTheme.stylesBase`), with the theme's styles whenever it reads them here
(the `X-Pattern-Builder-Styles-Base` header) and with the answer to each save,
and sends it back with a save of styles. A save whose value isn't the current
one is refused, `pattern_builder_theme_changed`, 409, and nothing is written.
The message says that reloading is the way forward and that it costs what is
unsaved, and the editor puts a Reload button beside it. Anything in the page
that writes those files itself (adding a pattern's colors to the theme) says so
with `announceThemeStylesChanged()`, and the monitor reads the theme's styles
and the value again, so the same tab's next save is made over them.

A save that sends no value, from a client that isn't the editor, can only add:
a new path or a new preset is written, nothing is removed, and nothing is
written over a value the theme has. What it would have written over or removed
is kept in the site's styles, as core would have stored it, and named in a note.

**A save writes what it changes.** What the request holds is compared with what
the site's styles held before it, laid over what the editor was handed. A value
that stood there before and stands unchanged is not this save's: it stays in
the site's styles, where it was. So a site that chose a variation and changed
it before the switch came on keeps all of that on the site, untouched, and the
person's next change is the one value written. Nothing a variation carries
reaches `theme.json` unless that very value is what the save changed.

**Which file** is decided by what something says, never by a likeness and never
by a proportion (`variation_of()`):

- **The editor says so.** What it says is the variation the styles equalled
  after the last save or pick in this page (`nextStyleClaim()`).
  `SaveToThemeMonitor` follows the styles: when the ones being edited equal one
  of the theme's variations exactly, CSS apart since the editor joins the
  site's CSS to a variation's as it is chosen, that variation was picked, and
  when they hold nothing the theme's own styles were. An edit after a pick
  leaves them equal to nothing, and the pick stands. A save leaves the site's
  styles equal to the variation it wrote, or empty, and that is what the next
  save is said to be of; where it left something on the site beside them, what
  that save itself was said to be of stands. So the second save of a session
  on the theme's own styles says so, and every save after a variation was
  picked names it, until another pick. Before any save or edit in the page
  nothing is said. It goes with the save in the
  `X-Pattern-Builder-Style-Variation` header, by the title core gives the
  variation, which is its file's name when it has none. A name the theme has no
  variation of is no word at all. The save is then that variation with changes:
  what differs from the variation goes into its file.
- **The site's styles held the variation whole** before this save, with no word
  from the editor: every value the variation sets was there with the same
  value, whatever else was there with it (a font from the library, something a
  save had to leave, something the person added), and the save still holds one
  of them. That is how a save of a variation leaves the site's styles, so later
  sessions need no word. Of two variations held whole the one that sets more is
  taken, and neither when they set as much.
- **The styles are a variation exactly**, with no word: it was chosen and
  nothing changed. Nothing is written, and the choice stays the site's.

Otherwise the file is `theme.json`. With a variation, the changes go into
`styles/<name>.json` and the site's styles are left holding the variation as the
file now reads, with whatever else they held, which is what makes the editor
show it as chosen. A parent theme's variation saved from a child theme is
written into the child under the same file name, which WordPress reads in place
of the parent's.

**A variation's list of presets stands in place of `theme.json`'s**, so a
variation that has no palette, no font sizes or no fonts of its own shows the
theme's, and a list written into its file must hold them. Where the variation
has no list at a path, the list a save changes is `theme.json`'s (the parent's
and the child's together), which is also what the editor was handed: a color
the person adds is written after the theme's colors, one they change is written
with the rest as `theme.json` has them, a list that came back unchanged is
not written at all, and a list that came back empty empties the variation's.
The one empty list that says nothing is one core made of the variation itself,
as it makes of a spacing scale with no steps: it comes back as it went out.

A save that may take nothing out of a file (Save to theme of everything, or a
client that names no base) keeps a variation's presets as it keeps the theme's,
and the list as it was sent stays in the site's styles, where the note says it
does.

**What is removed** is what the save shows removed: there before, absent from
the request. A preset the list no longer has goes from the file's list, and a
value a variation set and the styles no longer hold goes from the variation's
file. Only for someone whose saves WordPress doesn't filter, and only for a
save that says what it was made over; otherwise it is kept, the site's styles
keep the list as the person has it, and a note names what was kept. A list is
never shortened for any other reason.

**A preset of colours or of typography** (the editor's own rule: a variation
that is unchanged when only those properties are kept) is never the file. It is
something added to a set of styles, and choosing one is a change like any
other: its values are written into the file by path, its presets by slug. But a
list it brings is meant to stand in place of the theme's, and a merge by slug
can't say that without taking the theme's own presets out of the file, which
choosing a preset is no reason to do. So when the list a save sends is a
variation's own list and the file has presets it lacks, the rest of the preset
is written and that one list stays in the site's styles, where it shows as
chosen, with a note that names the preset and the presets the file keeps.
Twenty Twenty-Five's presets of colours are written whole; its presets of
typography keep their list of font families on the site. The next change to
anything else is written like any other.

Chosen over a variation the save is of, a preset is a change to that variation
like any other, so it is the variation's file that takes it: pick Evening, then
the colours of Noon, and `styles/01-evening.json` is rewritten with Noon's
palette. The save says so in a note, "The colors of “Noon” were saved into
“Evening” · styles/01-evening.json.", whenever a list it writes into a
variation's file is another variation's own.

**Save to theme** is the person's word to write everything the site's styles
hold (the `X-Pattern-Builder-Save-To-Theme` header): the comparison with what
stood before is set aside, so all of it is this save's. It adds and writes over
by path and by slug and takes nothing out of the theme; a list that would need
presets taken out stays on the site, as above, with a note. It names no
variation, whatever was picked in the page, so it writes the file the notice
that offers it named.

**What Save to theme would write** is asked of the same plan without writing
(`unsaved()`): the site's styles as stored, planned as that save would be, with
no image copied into the theme. It answers with the file, and with the
variation the styles build on, or with nothing when no file would change. A
variation is built on when the styles hold every list of presets it carries,
each whole and as the variation has it; of two the one with more lists, and
neither when they have as many. That goes to the editor with the site's styles
(`pattern_builder_styles` on the Global Styles response, through
`rest_request_after_callbacks`, which the copy printed with the page passes
too) and with the page (`saveToTheme.stylesToSave`).

**What folding does to `theme.json`.** The saved styles are an overlay, and they
are laid over the file the way core lays them over the theme, so the site looks
the same before and after:

- A value the theme already has is not written. Under a child theme that is the
  parent's and the child's together, so only what differs lands in the child's
  `theme.json`, which is created when there is none. The parent's is never
  changed.
- Presets (the palette, gradients, duotone, font sizes, font families, spacing
  sizes, shadows and the rest of core's `PRESETS_METADATA`, for the site and for
  each block) are kept by origin in the saved styles and as one list in a file.
  A preset the person added joins the file's list, in place of the theme's
  preset of the same slug when there is one and after the file's own entries
  otherwise. Presets of the person's that stayed on the site are declared after
  the theme's, so a new one written beside older ones that stayed comes before
  them in the stylesheet where core would have put it after: the same
  declarations, in another order.
- **The list the editor sends back is not the file's list, changed.** It is the
  list as it stood before the save, changed, and that is less than the file
  has. A theme preset whose slug one of WordPress's own has (`black`, `small`)
  is left out by core while the theme keeps WordPress's presets of that kind;
  names are filled in and translated; and for someone whose saves WordPress
  filters, a preset it finds fault with (a name with `&` in it) is dropped on
  the way in. So `merged_presets()` works from the list as it stood: a preset is
  removed only when it stood there and the list that came back lacks it, and a
  field of a preset is written only when it differs from how it stood, so a
  translated name stays the file's own. A preset without a slug can't be told
  from another: one the file has stays, and one that is new is added.
- Something turned off, a preset removed, a list of units cut down: the file
  says so, because the saved styles say so. `appearanceTools` set to false is
  the exception, as it is in core, which reads a theme's `true` into the
  settings it stands for before anything is laid over it.
- Block style variations are folded where `theme.json` keeps them,
  `styles.blocks.<block>.variations.<name>`, which WordPress lays over a
  variation's own partial in `styles/`. The partial is not rewritten: it styles
  every block type it names, and the edit was to one.
- The file's `version` is never changed, and a version 1 file, where settings
  have other names, is refused. A version 2 file means something a version 3
  file doesn't: core reads one that has `fontSizes` as turning WordPress's own
  font sizes off, and one that has `spacingSizes` or a `spacingScale` as turning
  its spacing sizes off, whatever `defaultFontSizes` or `defaultSpacingSizes`
  say. So the first font size or spacing size written into a version 2 file
  that had none would hide presets the site showed until then. Those values,
  and those two settings where the file overrules them, stay on the site with a
  note that says to bring the file up to version 3.

**What stays on the site**, in the post, with a note in the response, beside
what stood there before the save and a list a preset brought:

- a font family from the Font Library that no style uses, a face of a font
  family whose file is anywhere but the site's fonts folder, and a theme's font
  turned off in the Font Library, all of which [Fonts](#fonts) says more about.
  Styles that use a family are folded all the same, and go on working because
  the face is still in the site's styles;
- a change to WordPress's own default presets, which a theme's file has nowhere
  to say;
- a preset the person added under the slug of one of WordPress's own, while the
  theme keeps WordPress's presets of that kind. As the site's it wins; in the
  theme's list core would leave it out;
- what this WordPress's theme.json schema has no name for. Core stores such a
  key as it arrives and drops it when it reads the styles back, so it does
  nothing, and it is not the theme's to take;
- CSS, for someone who may post unfiltered HTML and may not edit CSS, which is
  where core leaves it too;
- what would change the meaning of a version 2 `theme.json`, above;
- any value that holds an address on this site: with its scheme, without it, or
  as a path from the root into the uploads folder. That includes CSS with such a
  `url()`. The value stays whole; nothing is rewritten.

Two things that point at this site are brought into the theme instead. A
background image from the media library is copied into `assets/images/` through
`Pattern_Builder_Assets`, and the file gets `file:./assets/images/…`, which
WordPress resolves against the theme. No background image is written with an
attachment's ID, wherever its file is. A font from the Font Library is copied
into `assets/fonts/`, as [Fonts](#fonts) describes.

**If the write fails, the save fails**, as for a template, and the post is not
touched. If the post can't be updated after the file was written, the file is
put back as it was and an image or a font brought in is taken out, so a failed
save leaves the theme as it found it.

**The answer is core's own**: the post as it now stands, prepared by the same
controller, which for an emptied post is empty `settings` and `styles`. A save
that wrote a file adds the `pattern_builder_theme_save` field and the header a
template's save carries, naming `theme.json` or the variation's file, and in
`files` the font files it brought into the theme. A save that wrote no file and
left something on the site has the field with an empty path and the notes that
say what and why. Either way the field carries `base`, the value the next save
of styles is to send back.

**Styles that were already saved on the site** when the switch came on stay
there, as above: a later save writes what it changes and leaves them. The editor
says so and offers the two ways out ([below](#what-the-editor-shows)).

### Fonts

A font a person installs in the Font Library is a `wp_font_family` post with a
`wp_font_face` post for each face, and files in the site's fonts folder
(`wp_get_font_dir()`, `wp-content/uploads/fonts` unless a filter moves it).
None of that makes it render. What does is activating it, which puts the family
into the site's styles, under `settings.typography.fontFamilies.custom`, with
each face's `src` an address in that folder. Moving a font into the theme is
part of a save of styles: `Pattern_Builder_Fonts_To_Theme` is handed each
family the saved styles add that names font files, under the same switch and
the same guard.

**A font moves when the styles use it.** The Font Library saves the site's
styles itself, with the same request the editor's Save makes, when a font is
uploaded or installed (it activates what it installs), when **Update** is
pressed and when a font is deleted. Installing a font to try it is not choosing
it for the theme, so a family is moved only once a style gives it to something:
`is_used()` looks for `var(--wp--preset--font-family--<slug>)` or
`var:preset|font-family|<slug>` anywhere in the saved styles or the theme's own,
which covers the site's typography, an element, a block, a block style
variation and CSS. A family nothing uses stays in the site's styles, where
WordPress put it, and nothing is said about it. Every save looks at every such
family again, so a font installed last week moves on the save that first uses
it, and so does one activated before the switch came on.

One use is not seen: a font chosen only in a block's own typography, in a
post's content or in a template's markup. That names the font in a block
attribute, not in styles, so the family stays on the site, and goes on working
there. Giving it to something in Styles moves it.

**What a save does with a family the styles use.** For each face the styles
hold, which are the faces the person activated and no others:

- every file the face names in the fonts folder is copied into the active
  theme's `assets/fonts/`, under the name every font the plugin installs takes
  (`Pattern_Builder_Fonts::filename_for()`: `<slug>-<weight>-<style>.<type>`,
  a variable font's range written `100-900`, each part cut to 60 characters).
  A face that names several formats has each copied. A file already there with
  the same bytes is the copy, and nothing is written; one of that name with
  other bytes is never overwritten, and the copy is numbered (`-2`). Under a
  child theme a file of that name in the parent's `assets/fonts/` with other
  bytes counts as taken too, since WordPress looks for a `file:./` path in the
  child first and the copy would hide the parent's font;
- the face is written with `file:./assets/fonts/…` in place of each address,
  as a string or a list as it was saved, and with every other descriptor as it
  is: `fontWeight` ranges, `fontStretch`, `fontDisplay`, `unicodeRange`, the
  metric overrides. The `preview` the library keeps on a family and on a face
  is an image for its own list and is dropped;
- the family joins the list in `theme.json`, or in the style variation's file
  when the save is a variation's. When the theme already has a family of that
  slug the faces are joined: the theme's stay, and a face of the same weight,
  style, stretch and range is replaced by the site's. Core prints the faces of
  both origins on the front end, so this is what the site showed before;
- the family is left out of what stays in the post. With nothing of it left on
  the site the theme's declaration is the only one: one `@font-face` per face,
  its `src` in the theme, and `var(--wp--preset--font-family--<slug>)` resolves
  as it did.

**The files are copied first**, then the JSON file is written, then the post.
The guard is asked about `assets/fonts` before the first copy. A copy that
fails refuses the save and removes the ones made before it; a save that fails
later removes every file it brought in and no file that was there before, and
the `assets` and `assets/fonts` folders too when the save made them and they
are empty again.

**What is copied is decided by where the file really is**, since the address
is something a person saved and the copy lands where anyone can read it.
`library_file()` answers a file only when the address is on this site's host
as the site names itself (or has no host), its path is inside the fonts
folder's address, the path resolves, links followed, to a file inside the
fonts folder, the file has one of the extensions core accepts for a font
(`otf`, `ttf`, `woff`, `woff2`) and its contents pass the check core makes of
an uploaded font (`wp_check_filetype_and_ext()` with
`WP_Font_Utils::get_allowed_font_mime_types()`), and it is no larger than
20 MB. The file does not have to belong to a `wp_font_face` post: everything
in that folder is already public, so the rule keeps a save from publishing a
file from anywhere else, or anything that is not a font, and a post would add
nothing to that. The name it is copied under is made from the family's slug
and the face's weight and style, never from the address.

**A face that is anywhere else is never written to the theme.** Whatever does
not resolve to such a file stays in the site's styles, under a family of the
same slug holding only those faces, and the response's note says which face
and why; the family's other faces move. That is a face on another server,
which a save never fetches (the note names the host and says to download the
file and install it in the Font Library); an address that spells this site
another way, with `www.`, a port, or the address of the site this one was
copied from, which reads as another server and must not reach a theme file;
another plugin's folder; a file that is gone or too large. A family wholly
elsewhere stays whole.

**The Font Library keeps its entry.** The posts and the files in the fonts
folder are not touched: they are the person's uploads, and another theme's
styles may use them. Once a font has moved the library lists the family twice,
under Theme with its faces active and under its installed fonts with none
active. Ticking the installed copy's variants and pressing Update saves styles
again, which finds the same bytes in the theme, writes nothing and leaves the
theme's the active one. Deleting the installed copy in the library removes the
site's posts and files and leaves the theme's.

**A theme's font is never removed by the editor.** Unticking a theme font, or
one of its faces, in the Font Library and pressing Update is a press that is
not Save, and the library has no way to bring a theme's own font back once its
declaration is gone. So whatever the fold makes of the theme's list as the
editor sent it back, `never_removed()` puts back every family and every face
the file has (`themes_list()`). When the list as sent leaves something out, it
is kept in the site's styles, as core stores it and whole, and the file keeps
the font. A family moved by the same save joins that kept list, or the site's
list would hide it. To remove a font from the theme, edit `theme.json` and
delete the files from `assets/fonts/`.

The same holds when a style variation is the site's styles. A variation with a
list of fonts of its own keeps that list as its file has it. A variation with
none shows the fonts of `theme.json`, and the list a save works on is that one,
as it is for every list of presets ([above](#styles)): a list that only leaves
families or faces out puts nothing into the variation's file, and a font moved
into the theme is written after `theme.json`'s fonts, so the variation's new
list still has them. What a variation save keeps on the site is laid over the
variation as the file now reads, and each list among it, a list of presets
under its origin or any other, is put there whole: laid item by item, a shorter
list would take its missing items from the file's.

When the list that comes back is the theme's own again, with nothing left out
and as the editor was handed it, nothing of it is kept on the site, so a font
the theme gains later is the site's too.

**Asking is not saving.** The notice that says the site's styles hold
customizations that aren't in the theme is decided by planning a save without
making it (`unsaved()`), and a font is planned the same way: nothing is copied
and no folder is made. Each file is given the name the save would give it,
counting the names given earlier in the same plan as taken, and a font file
is read only when a file of its size already stands under the name it would
take. So the notice shows for a font from the library that a style uses, and
not for one that nothing uses.

**Licences.** A font file moved into a theme is distributed with it, and
whether its licence allows that is for whoever builds the theme to check; the
plugin does not know a font's licence and does not ask.

### The switch

One site option, `pattern_builder_save_to_theme`, holding `yes` or `no` once
someone has set it. Until then `is_enabled()` answers for the site:

- by `wp_get_environment_type()`, on for `local`, `development` and `staging`
  and off for `production`, so the plugin left active on a live site doesn't
  turn a client's save into a theme write;
- off on a multisite network whatever the environment, because one site's save
  would change a file every site on the network serves;
- off while the theme's template folders can't be written (`is_held_back()`),
  because every save would fail. Saves stay on the site as they do without the
  plugin, and the theme-write notice gains a sentence saying so.

Someone who sets the switch on gets it on in all three cases, and then a save
that can't be written fails and says why. The `pattern_builder_save_to_theme`
filter has the last word. The option is removed on uninstall.

A person sets it with one toggle, **Save to the theme**, under
Configuration in the editor's Pattern Builder sidebar, through
`POST /pattern-builder/v1/save-to-theme`. The sentence beside it is the one
place the costs are said: WordPress keeps no revisions of what is saved this
way, because the theme's history is git; and on a multisite network the option
is each site's own but the theme is shared, so one site's save changes the file
for every site that uses the theme.

Nothing is written when the plugin is updated. A customization that was there
stays until someone edits and saves it, chooses Save to theme, or resets it.

### What the editor shows

`SaveToThemeMonitor`, in the editor bundle, runs in every block editor, the
post editor included, and does nothing there or anywhere while the switch is
off. It shows what the paragraphs in bold below name: where a save went, why one
was refused, what a save of styles left on the site, and a notice on a template
or on styles that Save to theme would write. Two notices go with a template's
save: the refusal of a save over a file that changed, which carries **Save
anyway**, and the warning that a part was not updated after a menu was saved,
which the next Save the person starts takes down.

Its `apiFetch` middleware does the rest, none of which shows:

- with each template save it sends what the server compares against: the
  editor's witnesses, when the template was read, the marks of the file and of
  the template's media patterns as read, the menus changed in this session and
  the menus that were only made
  ([above](#references-are-restored)); and with the save that follows **Save
  anyway**, the marks of the files the refusal named;
- it holds a template's save until the menus of the Save are answered
  (`menusSaved()`), and fails it at once when a menu it shows has failed, even
  while other menus are still saving; after twenty seconds it fails it only when
  a menu it shows is still unanswered. A template shows a menu by its own blocks
  on screen, as `templatesShowingMenu()` finds them, or by the markup being saved
  for a template that is not on screen. Only a menu saved in the Save counts as
  failed, and a failed one stays failed for the rest of it, so the editor's
  second save of its own entity is refused too, and so is a save that follows a
  menu, when that template shows it; a template refused for a menu is refused
  again for the rest of the Save. A menu that failed beside them refuses nothing
  of the templates that do not show it;
- it notes each menu WordPress hands over for blocks that name none, and each
  menu the editor saves;
- when a save's answer names patterns it wrote, it has core read the theme's
  patterns again (`patternsReadAgain()`) before the editor takes in the answer,
  which references them: the editor shows a reference with a pattern as it last
  read it, and the page read them once, when it loaded. It sends no witness for
  those patterns for the rest of the page's life;
- after a change to a menu is saved by itself, it saves the templates and parts
  whose own blocks show that menu, marked as such
  ([above](#nothing-of-this-sites-is-written)). This is the only save it sends
  that nobody asked for, and it sends none for a page.

**"Saved to theme · parts/header.html."** An `apiFetch` middleware reads
`pattern_builder_theme_save` from the response of each save of a template or of
styles, so a save of styles says `theme.json` or the variation's file. When
WordPress's own snackbar for the save appears (`editor-save` for one entity,
`site-editor-save-success` for the Save panel), it is replaced under the same id
by one naming the files, up to three by name and more by count. If the same
save also held things that didn't go to the theme, WordPress's words stay and
the files follow them; styles count as gone to the theme when their save wrote a
file. A header and styles saved together end in one message naming both files,
and the font files a save of styles brought in are named after its
`theme.json`. A snackbar already on screen when a save begins is the last
save's, and is left as it is however long it stays: the one replaced is the one
WordPress raises for this save. WordPress raises no findable snackbar when a
template is created, so that one is said beside it. Nor does it for the saves
that follow a menu, which are nobody's Save: the templates and parts they wrote
are named together in a snackbar of the plugin's own, beside the Save's, which
goes on naming what the Save wrote. Nor for **Save anyway**, whose file is
named the same way. It raises none either for the save the Font
Library makes. That save writes the theme only when it carries something
besides a font nobody uses yet (a font whose slug the styles already use, or
edits to styles made before the library was opened). A snackbar raised
while the library is open sits under its window and is gone before anyone sees
it, so a styles save that went to the theme while it is open
(`isFontLibraryOpen()`) is named once the window is closed, in one message for
everything the library saved. Files are named only by a save that went through:
what a Save that partly failed wrote, and what a save of the Font Library's
answered after its window closed wrote, is named by no snackbar, its own or a
later save's.

The notes a save's answer carries are shown beside the snackbar that names its
file, in one warning. They gather for the Save: each snackbar that names files
adds the notes of its saves to those of every save named since the Save began,
each once and in the order raised, and the warning says them all
(`showNotes()`). Nothing but the next Save's beginning clears them, so neither a
panel Save's snackbar nor an own save's beside it, answered in either order,
takes down or replaces the other's notes; a styles save's notes are said apart,
and add none.

**Why a save was refused.** WordPress says "Saving failed." and nothing more.
The monitor shows the server's message for a refusal in plain words. A refusal
of a save over files that changed has an error notice of its template's own,
with **Save anyway**. Any other has a notice of its words, which every refusal
of the Save in the same words shares: two reasons each show, and one reason
given for several templates shows once. Styles refused in words a template
shares are said once, as the styles' refusal, which also reaches Design →
Styles. A notice of words is keyed by the words themselves, so two reasons
never share one. A notice is taken down only when no refusal still says it, so
a template that goes through on its second save takes down only what it alone
said.

WordPress's notices of the same failure are taken down
(`isRefusedFailure()`). One Save can raise two, in either order and before or
after the refusals come back: the Save panel's, which on 7.2 is a snackbar
carrying the first failure's words ("Saving failed." when none has any) and on
6.8 a plain "Saving failed.", and "Updating failed." for the entity the editor
has open. The editor's goes when that entity was refused. The panel's stands for
the whole Save, so it goes only when the Save had a refusal and every entity of
it whose last save error still stands in the store was refused: a refusal that
was since forgotten, because its entity went through on a second save, leaves
the panel nothing to say. When a page or a menu failed beside a refused
template, the panel's stays beside the refusal, and on 7.2, where its words can
be the refusal's said a second time, it is raised again under the same id with
the words of the first other failure that has any, else "Saving failed."
(`panelWordsInstead()`). WordPress 7.2 decodes the HTML entities of the words
it puts in that notice, so a notice's words and a refusal's are compared, and
the words raised again are said, decoded. The monitor's own notices say a
refusal's words decoded too, with WordPress's `decodeEntities()`: the server
builds some of them from a title, whose entities stay encoded. Every notice the
monitor raises shows its words as text and none as markup, so a decoded `<`
is a character on the screen.

The editor saves its own entity twice in one Save: `savePost()` is started, as
the publish button's callback, by the panel's `close()` before the panel's own
saves, and only the lock on each entity puts it second. That second save is
part of the same Save: its refusal stays on screen until it is answered, and is
then replaced, taken down if the save went through, or left to WordPress's
notice if it failed for another reason. A Save ends with WordPress's notice of
it, whether it went through or failed. One the plugin makes outside the Save
panel, which WordPress raises no notice for, ends when it is answered only if
the Save is its own (`endSaveIfOwn()`, below): Save to theme on a template, on
styles or on a list's row, Reset, and Save anyway. A save of the Font
Library's that wrote nothing to the theme or failed ends when it is answered.
One of the Font Library's that went to the theme ends when the library's window
closes, where what it wrote is named. One of the Font Library's answered after
its window has already closed is the library's no longer, so nothing names what
it wrote and nothing ends its Save there: that Save ends when the next begins,
which finds through `lastSaveGoesOn()` that nothing of it goes on.

Whatever begins saving while nothing was saving begins a Save the person
started: the editor's Save or the Save panel's, the Font Library, Save to theme
and Reset, WordPress's own Reset and Rename on a list's row, and also a save the
editor makes of a menu alone, the Navigation block's "Create new menu" or a
rename in Design → Navigation. Three kinds of save go on with the Save before
them instead. Save anyway and a save that follows a menu do (`goOnWithSave()`),
so what it was refused for, and a menu that failed in it, still stand. So does
the save of a menu that Save waited for (`menusWaitedFor`), when it starts
while nothing else is saving: a read held it back, past a template's twenty
seconds or past the end of everything else the Save sent, and the Save panel's
notice of that Save comes only after it. A menu is one waited for when a
template of the Save waited for it, or when it had changes to save and was being
read while the Save was saving, which is when the editor's save of it waits for
the read. It stays one until it is seen neither saving nor being read, which is
looked at a turn after each change of the stores, since the save a read held
back starts in the turn the read ends.

WordPress raises no notice for a save of a menu alone, nor for its own Reset
and Rename, so the Save each began is never seen to end; nor for the saves the
plugin makes outside the Save panel, whose Save is seen to end only when it is
their own. When the person starts a Save and the last one was not seen to end,
the monitor asks whether that Save goes on (`lastSaveGoesOn()`): whether a menu
it waited for is still saving or being read, or the Font Library, whose saves
are named together once its window closes, is still open after a save of it
went to the theme. WordPress's own store has nothing of it saving by then, on
7.2 and on 6.8 alike, since a Save begins only when something starts saving
while nothing was, the editor's save of its own entity included; what can still
be to come is what that store does not list, a menu's save held back by a read,
and what the plugin itself waits for. When nothing goes on, the last Save is
over: it ends quietly, taking down nothing and saying nothing, and the new one
begins as if the last had been seen to end. Its entities, the words and notes
said in it, the saves to the theme it left unnamed and the notices it left on
screen are all its own, so a menu that failed in it is not said again beside a
refusal of the new one, and a file it wrote is not named by the new one's
snackbar. When something goes on, the new Save joins it, as it always has. The
menus that failed, the templates refused for one, the menus waited for and the
warning that a part was not updated after a menu are forgotten whenever the
person starts a Save, whether or not the last one goes on.

The saves the plugin makes outside the Save panel say what came of them
themselves, as WordPress would have: Save to theme on the notice of a
customized template and on styles, Save anyway, and Save to theme on a list's
row, in a snackbar that names the files they wrote, with the row's refusal in a
snackbar of its own; Reset in its own words, which name the template and no
file. Each save to the
theme not yet named carries the entity that wrote it, as `name/key`, and each of
these saves names, or leaves for no other save to name, only what its own
entities wrote (`announceSaves()`, `ownSave()`). While one the monitor makes
itself is under way, a snackbar of the panel's that is up takes nothing its
entities wrote, so a Save from the panel that runs beside it, answered before it
or after it, names every file it wrote of its other templates, and the own save
names its own. When the own save is of a template that Save also saved,
and the panel's answer lands while it is under way, the file is the own save's
to name, and for Reset that is no file at all. The row's action is a script
module apart from the monitor, which knows of it only once it is done, so a
file it wrote while a snackbar of the panel's was up is named by that snackbar
as well as by its own.

The own saves that name files share one snackbar, "Saved to theme", and each
Save is numbered as it begins. An own save that names files while that
snackbar is up for the same Save adds them after the ones it names, so Save to
theme on a part's notice and on the styles' at once end in "Saved to theme ·
parts/header.html, theme.json" (`nameOwnFiles()`). Save anyway counts as the
refused Save's, which it goes on with; a snackbar of a later Save, or one gone
from the screen, is replaced instead. Reset says what it did under an id of
its own, so its words stand beside a snackbar that names files.

Each of them ends its Save when it is answered only if the Save is its own:
when nothing else was saved in it and nothing else is saving, the editor's own
Save included (`endSaveIfOwn()`). A Save from the panel that runs beside it,
begun before it or after it, holds the panel's entities, so it is left to end
with WordPress's notice of it; one it went on with, still waiting for a menu or
for the Font Library's window to close, ends with that. A template created in
the Site Editor is tagged with the id its answer names (`templateMadeBy()`),
since its request names none, and its Save is its own when it held nothing but
that template, which it saved before it had an id.

The row's action says it is done with an event (`OWN_SAVE_ENDED`), naming the
templates it sent, those that went through and the one refused, and the files
they wrote. Its refusal its own snackbar says under an id of the plugin's, so
that it is not taken for WordPress's word of the same failure. The monitor
leaves the files of those templates for no other save to name and forgets a
refusal of each, which for the one refused is said already and for the others
no longer stands. It names the files the event hands over as any own save's,
in the snackbar an own save of the same Save may already have up, and marks the
event as handled; the row's action names them itself only when nothing did. A Save to theme
on several rows stops at the first refusal and never sends the rows after it, so
a refusal of one of those, from an earlier Save, stays on screen.

When a Save begins and the last one is over, whatever began it, a refusal of
the last one comes down at once if its entity holds no edits any more; when
the last one goes on, nothing comes down as the Save begins. One whose entity
is saved again stands until that save is answered, which then decides,
whatever started the save. One whose entity the Save leaves out, unticked in
the Save panel, comes down when the Save ends (`endSave()`), but only when
WordPress's own notice ended it, which only the Save panel's Save and the
editor's own Save raise, and only when the Save held more than menus: the
panel still lists that entity as unsaved, and its reason is said again when it
is saved, so a refusal of styles, or a part's "Nothing was saved", does not
stand beside a Save that saved something else. The editor's own Save of a menu
it has open, in Design → Navigation, is a Save of menus alone. Every other Save
leaves what it did not save as it was: the Font Library's, Save to theme on a
template or on styles, Reset, Save anyway, a save that follows a menu, and a
save of menus alone. WordPress's notice is the sign, on 7.2 and on 6.8 alike, because nothing
else marks a Save the person chose from the panel's list: the editor's
`savePost()` runs only when that list includes the entity the editor has open,
so whether the editor is saving says nothing of whether the panel did.

**One notice on a customized template.** When the template or part open in the
editor has `source: custom`, the switch is on and the theme can be written:
"This template has customizations that aren't in the theme.", with **Save to
theme** and, when there is a file to go back to, **Reset**. Save to theme saves
the entity, with the edits on screen if there are any, which is the intercepted
save. Reset removes what is stored on the site with its revisions, so it asks
first, in WordPress's own words ("Reset to default and clear all
customizations?"), and then does what WordPress's Reset does with the same
public calls: it reads the file's version, makes its blocks the template's with
`source: theme`, and saves, which core answers by deleting the row. WordPress's
action itself is private to its editor, which is why it is repeated rather than
called.

On WordPress 7.2 a customized template's or part's row in the Site Editor's
lists gets **Save to theme** too, from
`Pattern_Builder_Site_Editor::template_action_definitions()` with the module
`@pattern-builder/template-actions`. It is registered with the `list` context,
so it is not in the editor's own Actions menu, where it would save the stored
row rather than the edits on screen; and only for someone who can edit the
theme, while the switch is on and the theme can be written. WordPress's own
Reset is already on those rows.

**With the switch off the monitor does nothing.** The middleware passes every
request through and the subscription returns at once, so a failed save is
WordPress's own notice and nothing is added to any screen.

**The lists the page was printed with.** The Site Editor prints its lists of
templates and parts into the page, and `apiFetch` answers the first request for
each from there, however long after. The editor reads both lists again after
every save, so the first save of a session used to be followed by the template
as it was before: stored on the site, customized. The monitor asks for both
lists itself when the first template save comes back, which uses the printed
copies up and leaves the editor's request to reach the server. The two paths
are spelled out in `PRELOADED_LISTS`. If WordPress prints them under another
address, nothing breaks, and that one symptom returns: after the first save of
a session the notice on a customized template stays until the page is loaded
again.

**The theme's styles are read again.** The editor reads the theme's own styles
and its variations once and lays the site's over them. A save of styles moves
values from one to the other, so before the editor is handed the answer the
monitor fetches both again (`refreshThemeStyles()`) and gives them to the store,
with the value that says what they were read from. The canvas, the Styles screen
and the Style Book then show the theme as the file has it.

**Once, where the screen shows it.** The Site Editor's canvas shows notices
and snackbars; its other screens, Design → Styles among them, show snackbars
alone. So everything said of styles is said once: as a notice in the canvas
(`canvas=edit` in the address) and as a snackbar that stays until dismissed
anywhere else, moved from one to the other when the person moves. A snackbar
has room for one button, the first.

**What a save of styles left on the site**, or put into a variation's file
from another's, is said that way as a warning. The next Save clears it before
it says its own.

**A refused save of styles** is said that way too, with Reload when the
theme's files changed under the page, and WordPress's own notice of the same
failure is taken down by the same rule as a template's, on Design → Styles as
in the canvas.

**One notice on styles Save to theme would write.** In the Site Editor, when
the server says Save to theme would change a file (above) and the styles have
no unsaved edits: "These styles have customizations that aren't in the theme.
Save to theme writes them to theme.json.", with **Save to theme** and
**Reset**. When the styles build on a variation the sentence says so and gives
both ways in words: "These styles build on “Evening”. Save them as the theme's
default styles (theme.json), or choose “Evening” again to save changes to that
variation." Save to theme does what the notice says. Reset does what
WordPress's own Reset styles does: it empties the styles in the editor, and the
person's Save, which lists the change, is what removes them from the site.
Styles whose customizations no file can take (a font from the library, a list
a preset left, a preset deleted before saves went to the theme) raise nothing:
the save that left them said why, once.

**After a save** the entity is clean, undo and redo work as after any save, and
a reload shows the file. The first paragraph of this section is what a browser
test holds on both versions: it edits the header in the Site Editor, saves, and
finds the change in the file, each reference still a reference, no address of
the site and no ID in it, and no row in the database.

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
| `Pattern_Builder_REST_Patterns_Controller` | String-ID CRUD for theme patterns; the collection also lists `wp_block` so one request paints the library, and answers `?source=plugin` with the registered ones. A create answers with what the write removed, a create with `duplicateOf` duplicates a pattern, and a delete of a pattern in use waits for `confirmed`. |
| `Pattern_File_Store` | The file pipeline: theme scanning, the registry read behind the Plugin tab, header round-trip, creating from a title, image import/export, conversions, delete and duplicate, cache flushing. |
| `Pattern_Builder_API` | `POST /pattern-builder/v1/process-theme` (bulk localize / import images), `GET /pattern-builder/v1/conversion`, what converting a pattern would touch, `GET /pattern-builder/v1/instances`, where a pattern is placed, `/pattern-builder/v1/theme-tokens`, the colors and sizes a pattern uses that the theme lacks, and `POST /pattern-builder/v1/categories`, which adds a pattern category to the theme. |
| `Pattern_Builder_Theme_Categories` | The theme's generated `inc/pattern-categories.php`: generating it, reading it back, adding to it. See [above](#pattern-categories). |
| `Pattern_Builder_Functions_File` | The one line in the theme's `functions.php` that loads that file, and where it may go. |
| `Pattern_Builder_Admin` | Appearance → Pattern Builder: the browse grid and the edit-mode boot, and the address a pattern opens at there (`edit_url()`). |
| `Pattern_Builder_Editor` | Enqueues the management bundle on block-editor screens. |
| `Pattern_Builder_Site_Editor` | WordPress 7.2's entity actions and fields for the Site Editor's Patterns list, Save to theme on its template and part rows, and the script modules behind them. See [above](#the-site-editors-patterns-list). |
| `Pattern_Builder_Preview` | Whole-page renders, the lab-theme swap, and the grid's tiles. |
| `Pattern_Builder_Assets` / `Pattern_Builder_Fonts` | The images and typefaces a pattern can point at. |
| `Pattern_Builder_Theme_Json` | One load/save/edit door over the two places a theme.json-shaped config lives, and `write_file()`, the one writer of a JSON file in the theme. |
| `Pattern_Builder_Json_Text` | A JSON document as text: new data laid over it with every unchanged byte kept. See [above](#json-files-keep-their-formatting). |
| `Pattern_Builder_Theme_Styles` | The `styles` half: deep merge, the `css` refusal, the report of what core's schema dropped. |
| `Pattern_Builder_Block_Style_Variations` | The theme's `styles/*.json` partials. |
| `Safe_Css` | The safe subset of literal CSS a variation may carry. See [`cloud.md`](cloud.md). |
| `Pattern_Builder_Site_Data` | What block markup holds that names a row of this site's database, and its removal. See [above](#what-a-theme-write-removes). |
| `Pattern_Builder_Markup_Checks` | The failures PHP can see and every one of them silent at render. |
| `Pattern_Builder_Template_Store` | The theme's templates and template parts: resolved as core resolves them, written only into the active theme. See [below](#templates-and-template-parts). |
| `Pattern_Builder_Save_To_Theme` | The Site Editor's Save for a template, a template part or styles, answered from the theme's files: the only intercepted core routes, reference restoration, site data, and the switch. See [above](#save-goes-to-the-theme). |
| `Pattern_Builder_Styles_To_Theme` | A save of Global Styles folded into `theme.json` or the style variation the site uses. `Pattern_Builder_Global_Styles_Checks` reaches core's own validation of that save. See [above](#styles). |
| `Pattern_Builder_Fonts_To_Theme` | A font family the saved styles use from the site's fonts folder, copied into `assets/fonts/` and declared with `file:./` sources. See [above](#fonts). |
| `Pattern_Builder_Template_Checks` | The markup checks, plus what a theme file may not carry and what will not travel with it. |
| `Pattern_Builder_Usage` | Where a pattern is used: the patterns, templates, template parts and posts that place it, directly or through another pattern. See [`abilities.md`](abilities.md). |
| `Pattern_Builder_Page_Blocks` | A post's blocks for a caller with no editor: which whole blocks a fragment of its markup names, whether they could become a pattern where they are, who has the post open, and the revision that keeps what it held. See [`abilities.md`](abilities.md#a-theme-pattern-from-blocks-on-a-page). |
| `Pattern_Builder_References` | Every place that names a pattern, the rewrite that points them at its new address when it's converted, and the instances a delete asks about. See [above](#converting-between-theme-and-user). |
| `Pattern_Builder_Migration` | The one-time 1.x upgrade, and the step per version after it. |
| `Pattern_Builder_Security` / `Pattern_Builder_Localization` | The guard on every theme write and the path-validated filesystem helpers behind it; pattern localization. |
| Vendored runtime | `Pattern_Block`, `Pattern_Resolver`, `Block_Markup`, `Inner_HTML_Processor`, `Synced_Patterns`, `Editor_Support`. |

Cloud classes and abilities have their own documents.

### JavaScript (`src/`)

Three classic webpack bundles:

- **`PatternBuilder_EditorTools`** — every block-editor screen: the sidebar,
  "Create theme pattern" in the Options menu, the one panel of settings for
  `pb_pattern` and `wp_block`, the panel a block of a pattern gets, the
  question a save may ask, the save monitor, and `SaveToThemeMonitor` for
  templates and styles.
- **`PatternBuilder_Runtime`** — the vendored content runtime, enqueued only
  when this plugin owns it.
- **`PatternBuilder_Admin`** — the browse grid, and the edit-mode boot of
  core's edit-post editor: `wp.editPost.initializeEditor` pointed at the
  entity, a `history.replaceState` guard (the editor believes it lives at
  post.php and rewrites the address bar; a string id would 404 there), and a
  `MainDashboardButton` fill whose Back button returns to the `back` URL.

Six script modules, built by the second of the two configurations
`webpack.config.js` exports (`--experimental-modules` is what makes there be
two):

- **`site-editor/pattern-actions`** — registered as
  `@pattern-builder/pattern-actions`: the JavaScript half of the actions on the
  Site Editor's Patterns list. See [above](#the-site-editors-patterns-list).
- **`site-editor/pattern-fields`** — registered as
  `@pattern-builder/pattern-fields`: the title and the label of each row of
  that list.
- **`site-editor/core-pattern-actions`** — registered as
  `@pattern-builder/core-pattern-actions`: core's Duplicate, kept off the rows
  where it would make the wrong thing.
- **`site-editor/pattern-settings-fields`** — registered as
  `@pattern-builder/pattern-settings-fields`: the JavaScript half of a theme
  pattern's settings. See [above](#on-wordpress-72-the-editors-own-fields).
- **`site-editor/theme-pattern-actions`** — registered as
  `@pattern-builder/theme-pattern-actions`: a theme pattern's own actions, in
  the menu its editor keeps beside its name.
- **`site-editor/template-actions`** — registered as
  `@pattern-builder/template-actions`: Save to theme on a customized template's
  or part's row. See [above](#what-the-editor-shows).

A module entry is a line in that configuration's `entry` and a line in
`Pattern_Builder_Site_Editor::MODULES`. The module configuration waits for the
classic one, because the classic build empties the build directory before it emits and
would otherwise take the modules with it. It swaps the stock dependency
extraction for `scripts/script-module-externals-plugin.js`, since
`@wordpress/scripts` has no way to give a module a classic WordPress package;
the asset file it writes has the shape of core's own module asset
files — classic handles under `dependencies`, script modules under
`module_dependencies`, and a `version`. Core's own field modules,
`@wordpress/core-fields/*` and `@wordpress/core-actions/*`, are script modules the stock list does not know;
the configuration names them, so the import of one stays an `import` in the
built file rather than becoming a read of a global that does not exist.

Supporting modules: `src/site-editor/` (`pattern-item`, `settings`, `edit-url`, `operations`, `dialogs`), `src/admin/` (App, PatternBrowser, tabs, editor-boot),
`src/cloud/` (see [`cloud.md`](cloud.md)), `src/components/`, `src/objects/`,
`src/utils/` (`tileKey`, `patternTree`, `blockValidity`, `patternExport`,
`telemetry`, `bindings`, `patternConversion`, `repointBlocks`,
`conversionBroadcast`, `patternDeletion`, `createThemePattern`,
`themeCategories`, `patternSettings`, `overrides`, `overrideChangeGuard`,
`saveToTheme`, which reads no page so a bundle and a module get the same
answers from it, and `patternEditorUrl`, which is apart from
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
