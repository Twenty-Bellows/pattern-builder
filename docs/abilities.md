# Abilities — the agent interface

Pattern Builder registers **37 abilities** with WordPress core's Abilities API:
twenty-five in `Pattern_Builder_Abilities`, five for the theme's templates and
template parts in `Pattern_Builder_Template_Abilities`
([below](#templates-and-template-parts)), and seven for the cloud in
`Pattern_Builder_Cloud_Abilities` (see [`cloud.md`](cloud.md)). Core exposes the
registry over REST at `wp-abilities/v1`, and `Pattern_Builder_Mcp` serves the
same abilities as MCP tools through the WordPress MCP Adapter plugin
([below](#over-mcp)) — which is why there is no bespoke agent API here. An MCP
bridge reaches them only if it really bridges the Abilities API; a plugin that
ships its own fixed tool set does not.

Registration is conditional on `function_exists( 'wp_register_ability' )`: the
API postdates the plugin's 6.8 floor and nothing depends on it, so the REST
controller remains the baseline. On 6.8 there are therefore no abilities, no
MCP server, and neither of the two routes registered with them, the skill
downloads and `/pattern-builder/v1/editor-scripts`: only an ability's answer
hands out a link to the first, and a validator pointed at a 6.8 site with
`--site` is answered 404, says that listing the scripts takes WordPress 6.9,
and offers the one thing that still works there: a WordPress install, with
`--wp`.

## Six behaviors of core's that are load-bearing

- `meta.show_in_rest` must be true, or the ability registers but is
  unreachable over REST.
- `meta.annotations` **select the HTTP method**: `readonly` is GET,
  `destructive` **and** `idempotent` together are DELETE, everything else is
  POST. So `update-pattern` is deliberately not marked destructive — that word
  means delete-like here, not "changes data". `delete-template` and
  `delete-pattern` are the two abilities marked both, and core accepts them
  over DELETE and nothing else. `create-pattern-from-page` is marked
  destructive and not idempotent, which is true of it and leaves it a POST.
- Input arrives under an `input` key, not at the top level: `input[key]=value`
  query args on a GET or a DELETE, `{"input":{…}}` in the body on a POST. A
  call with no input at all is given the schema's top-level `default`, and is
  refused as not an object where there is none, so every ability declares an
  empty one — the ones that take nothing included, or a client that sends an
  empty input is refused for the ability having no schema to check it against.
- What a callback receives depends on the WordPress it runs on. Input is
  validated against the schema everywhere, and validation is lenient about a
  query string: `"false"` passes for a boolean and `"2"` for an integer. On 6.9
  and 7.0 the callback then gets those strings as they came. 7.1 casts them to
  the schema's types, but only on the REST route; 7.2 casts for every caller,
  MCP included, and refuses input that does not survive the cast. So a callback
  reads a boolean with `rest_sanitize_boolean()` and casts an integer itself,
  and no schema here names a string `format`, which is what would let that cast
  rewrite markup on its way in.
- Validation comes before any cast, so a type the schema does not name is
  refused outright: a pattern's `id` is typed as a string or an integer,
  because a user pattern's id is its post ID and every answer carries it as a
  number, and `add-font` takes its weights as either.
- From 7.2 the REST route answers `{}` for an empty array the output schema
  types as an object. Earlier versions do not and MCP never does, so a callback
  whose object can be empty still casts it.

Agents authenticate with an Application Password, which core only offers over
HTTPS or when `WP_ENVIRONMENT_TYPE` is `local` (which is why `.wp-env.json`
sets it).

## Over MCP

The WordPress MCP Adapter plugin is the transport; this plugin only says what it
serves. `Pattern_Builder_Mcp` hooks `mcp_adapter_init`, which fires only where
the adapter is active, so without it nothing here runs and nothing else changes.
The adapter is never bundled: 0.7.0 deprecated that in favor of the plugin.

- **Its own server, `pattern-builder`**, at `/wp-json/pattern-builder/v1/mcp`
  and under WP-CLI as `wp mcp-adapter serve --server=pattern-builder`. It lists
  every ability in the `pattern-builder` category, read from the registry, and
  each becomes a tool named after it with `/` written `-`
  (`pattern-builder-create-pattern`). The adapter's default server serves them
  too, since every ability sets `meta.mcp.public`, but behind three generic
  tools — discover, get info, execute — which fold every annotation into one
  tool that is never read-only. A client can then neither allow the reads nor
  ask before a write. Here each ability's annotations arrive as that tool's
  hints, so it can.
- **`openWorldHint` marks what reaches past the site**: the seven cloud
  abilities, through their meta helpers, and the two in
  `Pattern_Builder_Abilities::OPEN_WORLD` — `add-asset`, which can fetch a URL,
  and `add-font`.
- **A refusal keeps its data.** The adapter hands a client an error's message
  and nothing else, and the data is half of what most refusals here say: the
  `currentHash` to read again from, the places a slot still fills, the
  problems. `keep_error_data()` filters `mcp_adapter_tool_call_result` for this
  server alone and appends the error's code and data, as JSON after a blank
  line.
- **The calling convention above stops mattering.** The adapter picks the
  method and supplies the `input` wrapper.

The Agent tab on the browse page is how a person connects one: it checks the
adapter and Application Passwords, creates the password, and hands over a
message for Claude to set the connection up from
([architecture](architecture.md#the-agent-tab)).

What MCP does not carry is what no ability carries: a file, which goes to the
assets route as a request body, and the validator, which runs where the agent
runs. An agent with a shell reaches both with curl and an Application Password,
as before.

`tests/php/test-abilities-rest.php` calls the abilities through core's run
route, as a REST client does, which is where the method, the query-string
types and core's handling of input and output are. `tests/php/test-mcp.php`
talks to the server over its REST route, as a client does, so it runs where
the adapter plugin is installed — wp-env installs a pinned release — and skips
elsewhere. Every tool call it makes checks the
answer against the `outputSchema` its tool declares, because a client may
check `structuredContent` that way and an empty PHP array encodes as a list —
which is how `add-design-tokens` came to answer an all-skipped call with a
`written` list where its schema promised an object. The calls cover every read
that needs no input, everything an agent does to one pattern (on a user
pattern, so nothing lands in a theme), a duplicate, a delete in its two calls,
a page read through `get-page-blocks`, and the design-system writers
to Global Styles. The writers of theme files and the abilities that reach the
network are not called there; `tests/php/test-agent-tools.php` calls the four
newest through the run route and through `execute()` against a theme of its
own, and holds each answer to its declared schema.

## The reads

| Ability | Answers |
|---|---|
| `get-authoring-guide` | The pattern-authoring documentation as Markdown, and the two skills it makes up, as files to install. |
| `get-design-system` | The merged presets, the `styles` a pattern inherits, and the `blockStyles` registered here — each marked `portable`. |
| `list-block-types` | What is registered *on this site*; naming blocks also returns each one's `supports`. |
| `list-patterns` | Every pattern's summary with its placement headers, any `origin` or `cloud` reference, and the registered pattern categories. `source` narrows it to the theme's files, the database's user patterns, or the read-only ones a plugin registered; `search`, `categories` and `keywords` narrow it further, and `page` with `perPage` pages it. |
| `get-pattern` | One pattern, whichever of the three sources it comes from. |
| `list-pattern-usage` | Every place that places a pattern, directly or through another pattern. |
| `render-pattern` | The rendered HTML plus preview URLs (`standalone`, `page`, and `themes` against each lab theme), each also `signed` so a browser with no credentials can open it for an hour. |
| `find-media` | The images a pattern can point at, plus how to upload one. |
| `list-fonts` | The font collection; naming a `family` describes that one, including whether it has a variable face. |
| `get-validator` | The validator script itself. |
| `get-editor-scripts` | The site's own editor script URLs, in load order. |
| `list-templates` | Every template and template part that resolves here, and where each comes from; listing parts also returns the areas a part can fill. |
| `get-template` | One template or template part with its markup and a `hash`. |
| `get-page-blocks` | One post or page's block markup exactly as stored, a `hash` of it, and an outline of its top-level blocks: the read `create-pattern-from-page` needs ([below](#a-theme-pattern-from-blocks-on-a-page)). |

Two of these need their shape explained.

**`get-design-system` returns the whole system, not half of it.** Presets alone
left an agent able to see that a site defines a color called `ink` and not
that the theme paints every heading with it — and the safe move under that
blindness is to over-specify, restating the font on each heading and the whole
button on each button, none of which then follows the destination. Each block
style is marked `portable`: true for one declared in a block's own `block.json`,
which ships with WordPress, false for one this site registered, whose
definition has to be carried.

**`list-patterns` is how an agent finds a pattern before writing one**, and a
pattern nobody can find gets written again. `search` matches title, name,
description and keywords, ignoring case; `categories` and `keywords` keep only
patterns carrying every one asked for. Paging is opt-in: with neither `page`
nor `perPage` every match comes back, as it always did, and `total` counts the
matches either way. `keywordsInUse` is every keyword the source carries,
lowercased and counted before search and the filters, so an agent filters by
words that exist and tags its own pattern with them rather than a synonym.

**`list-pattern-usage` walks references upward.** `references_of()` in
`Pattern_File_Store` answers what a pattern places; this answers what places
it, which is the cost of changing a synced pattern. `Pattern_Builder_Usage`
first finds the patterns that carry it at any depth (theme, user and plugin
patterns alike), then the templates and template parts that place any of
them, then the posts. A place reached through another pattern is marked
indirect, with that pattern as `via`. Posts are found with a LIKE on each
carrier's name and confirmed by parsing, so a name mentioned in prose is not a
use, and only posts the caller may read are counted. Templates and patterns
come back in full; posts are named up to ten and counted beyond that.

**`list-block-types` reports supports because no validator can.** The classes a
block's saved markup must carry come from filters that only run inside an
editor. Supports is about two and a half times the size of everything else in a
listing, so naming blocks is what turns it on and a browse stays a catalog; a
name this site does not have comes back under `unknown`.

## The writes

| Ability | Does |
|---|---|
| `create-pattern`, `update-pattern` | Take **finished markup** and persist it. `update-pattern` refuses a pattern a plugin registered, which has no file or row here to write. |
| `copy-plugin-pattern` | Copies a plugin's pattern into the theme with everything it places, repointing its references at the copies, and declares in the theme the categories that plugin registered ([architecture](architecture.md#what-adds-a-category)); `categoriesLeft` names any whose name a theme file can't carry. The one way one of those becomes a pattern an agent can write. |
| `duplicate-pattern` | Makes a second pattern from one: a theme pattern from a theme pattern, a user pattern from a user pattern ([below](#deleting-duplicating-and-renaming)). |
| `delete-pattern` | Deletes a theme pattern's file or a user pattern, in two calls ([below](#deleting-duplicating-and-renaming)). |
| `create-pattern-from-page` | Makes a theme pattern from blocks a post or page already has and, for a synced one, puts an instance where they were. The one ability that edits a post, and annotated `destructive` for it ([below](#a-theme-pattern-from-blocks-on-a-page)). |
| `add-design-tokens` | Writes presets into the theme's `theme.json` or Global Styles. |
| `set-global-styles` | Sets the `styles` a pattern inherits. |
| `add-block-style-variation` | Registers a named look as a `styles/{slug}.json` partial. |
| `set-layout` | `settings.layout.contentSize`, `wideSize`, `useRootPaddingAwareAlignments`. |
| `add-asset`, `add-placeholder-image`, `add-font` | Put a file where a pattern can reach it. |
| `create-template`, `update-template`, `delete-template` | Write, change and remove the active theme's templates and template parts. |

A user pattern is a post, and WordPress writes a post and its meta from slashed
data, so everything that stores one slashes it first — these two writes, an
install from the cloud, a conversion from a theme pattern, and the 1.x
migration's rewrite of post content. Block attributes are JSON, where `&`, `<`
and `"` are written as backslash escapes, and an unslashed write stores them
with the backslash gone.

Every write that makes or changes a pattern answers with **`editUrl`**, where
the pattern opens in the editor (Appearance → Pattern Builder's edit mode), and
`create-pattern-from-page` with the page's `editUrl` and `viewUrl` as well, so
an agent's reply can link to what it made. It sits beside `pattern` rather than
in it, because `pattern` is what the hash is taken over.

Every asset answer carries a **`reference`** — the string to put in the markup —
because the right string is not guessable: a theme pattern is a PHP file whose
assets are composed at render, and a hard-coded URL breaks the moment the theme
moves.

Each of these takes a `destination`: the theme's `theme.json`, or Global
Styles. A write to `theme.json`, or to a variation's file, changes only the
bytes that say what changed and leaves the file's formatting as it was
([architecture](architecture.md#json-files-keep-their-formatting)). `set-global-styles`
still refuses a `css` property wherever it finds one: a person's own save in
the Site Editor writes CSS into the theme
([architecture](architecture.md#styles)), and nothing an agent or a cloud
install sends does. A theme with no theme.json is refused for the first and sent to the
second — from WordPress 7.0. Before it such a theme has no Global Styles
storage either (`site_styles_need_a_theme_json()`), so both refusals say that
there is nowhere to write and that the way out is a theme.json or a newer
WordPress, rather than each recommending the other.

### Why the design-system writers are separate

They behave differently and folding them together would have meant an ability
documented as never overwriting that always does.

- A **preset** is additive and inert, so a collision is skipped.
- There is one `styles.elements.link.color.text` and setting it repaints every
  page at once, so `set-` replaces where `add-` never does.
- A **variation** is a third thing: a named look applied with a class and
  scoped to the blocks carrying it, which is what lets it describe a second
  kind of button without fossilizing one into the markup.

**A preset's slug is checked against a vocabulary, for two of the five types.**
A color's slug must be one of the roles `color_roles()` lists — the job the
color does (`surface`, `text-muted`, `primary`, `hairline`…), never its hue —
and a font size's one of `FONT_SIZE_LADDER`: `x-small`, `small`, `medium`,
`large`, `x-large`. Anything else is refused before a byte is written, and the
refusal lists what is allowed; a color slug in `COLOR_ROLE_SUGGESTIONS` also
names the role it most likely meant, and a font size that looks like a heading
is sent to `styles.elements`. A hue-named palette and font sizes named for
headings are what an agent reproducing a site produced without this, copying the
source's own names: a style variation leaves a hue name lying, and a heading
size belongs on `styles.elements.h1` … `h6`. A font size that lands out of order
with the sizes either side of it is written, with a `font_size_out_of_order`
warning, when both values are plain lengths. The check is
`execute_add_design_tokens()`'s alone: the cloud install writes through the same
`Pattern_Builder_Cloud_Tokens::apply()` and installs whatever a pattern carries.

**Registering a variation is a file rather than a theme.json key.**
`styles.blocks.variations` only *styles* a variation something else registered:
core builds its valid list from the block style registry and `sanitize()` drops
a node not in it. What registers one without PHP is a `styles/{slug}.json`
partial carrying a `blockTypes` key.

**A partial cannot carry a block state.**
`WP_Theme_JSON_Resolver::get_style_variations()` runs a partial through the
whole-theme schema before filing the styles under the variation's node, and a
whole-theme tree has no `:hover`. So the ability checks the file exactly as
core reads it, reports a state under `skipped`, and answers with the
`set-global-styles` call that sets it —
`styles.blocks.core/button.variations.{slug}.:hover`, the one place core
accepts one. A state set that way does not travel; the cloud carries the
partial. Core accepts it there from WordPress 7.0, which is where block states
arrive (`core_has_block_states()`); before that there is nowhere in theme.json
for one, so the answer sends the state to the variation's own `css` instead, as
a rule anchored on `&`.

What core's schema drops comes back as `skipped` rather than vanishing, since
an agent that believes it set a property builds the rest of the design on one
that is not there.

## What the writes refuse

`Pattern_Builder_Markup_Checks` refuses the set of failures PHP can see, every
one of them silent at render — attribute JSON that does not parse, a heading or
list contradicting its attributes, a block this site has not registered, a
`core/pattern` reference resolving to nothing or to the pattern itself, and a
Pattern Overrides slot nothing can fill. Each is named under the error's
`problems`.

A theme pattern meets one more refusal, in the file store rather than here
because it applies to every caller: markup carrying PHP beyond the calls a save
writes back itself, for localized text, the theme's own files and links to the
site's own pages, is refused as
`pattern_has_custom_php`, quoting what was found (see
[`architecture.md`](architecture.md#pattern-files-that-are-programs)). The
`reference` that `find-media` and `add-asset` hand out is one of those calls, so
it passes.

Every write that lands in the theme can be refused by the guard on theme files
([`architecture.md`](architecture.md#writing-to-the-theme)), with one of four
codes, each a 403 whose message says what is in the way. Nothing has been
changed when one comes back, and trying again does not help:

- `pattern_builder_file_mods_disallowed`: the host allows no file changes
  (`DISALLOW_FILE_MODS`, or the `file_mod_allowed` filter). No theme pattern,
  template, part, `theme.json`, style variation, theme image or theme font can
  be written on this site. What lives in the database still can: a user
  pattern, Site styles (`destination: "user"`), the media library.
- `pattern_builder_theme_not_writable`: the web server can't write to the file
  or folder the message names.
- `pattern_builder_filesystem_unavailable`: WordPress can't write files on this
  host without connection details it hasn't been given, so the same holds as
  for the first.
- `pattern_builder_parent_theme_read_only`: the target is the parent theme's.
  Under a child theme the parent's files are read and never changed.
  `update-pattern` on a parent's pattern does not meet this: it writes the
  pattern into the active theme under the same slug, where it is used in place
  of the parent's.

A write into the theme also removes what names a row of this site's database
(an attachment's `id` and its `wp-image-N` class, a navigation's `ref`, a query's
term and author filters, and the rest of the table in
[`architecture.md`](architecture.md#what-a-theme-write-removes)), because
`create-pattern` and `update-pattern` end in the same
`Pattern_File_Store::update_theme_pattern()` as every other theme write. The `pattern`
they answer with is the pattern as stored, so it and its `hash` already describe
the markup without them, and an agent that sent an `id` reads back markup with
none. When anything was removed the answer also carries `removed`: `attributes`,
each one taken out with whether the block can show something else without it,
and each address left pointing at this site; and `messages`, the sentences worth
passing on to a person. The same save moves a video, an audio file or a download
from the media library into the theme's `assets/media`, as it moves images into
`assets/images`. A
`core/block` is the one thing refused rather than removed,
`pattern_builder_site_pattern_in_theme` (400), naming the site pattern: store it
as a theme pattern and reference it with `core/pattern`. A user pattern
(`source: "user"`) is written as sent. The same write takes out a
`Template Media:` line, the mark of a pattern a template save made of its media,
so a pattern an agent updated is the agent's work from then on: a template save
never writes over it or reuses it
([`architecture.md`](architecture.md#nothing-of-this-sites-is-written)). A
rename, which changes the `Title:` line alone, leaves the line, and the new
title already makes the pattern no longer the one that save made.

A reference resolves through the registry *or* the theme's files, because a
pattern written a request ago is registered only on the next `init` — which is
what lets a page be stored in the same session as its sections, and what
enforces the bottom-up order the guides prescribe.

Both writes report a category nothing on the site registered under
`unregisteredCategories`, and the `note` beside it says what to do: use one
`list-patterns` reports, or add this one. Neither write invents a category from
a slug it was handed, because a typing mistake would become a category and the
label would be a guess.

Adding one is the optional `newCategories` input of the same two writes: a list
of `{ name, label }`. Each that nothing registers is declared in the theme's
generated `inc/pattern-categories.php`
([architecture](architecture.md#pattern-categories)) before the pattern is
stored, the pattern is filed under all of them as well as under `categories`,
and the answer lists what was added under `addedCategories`. A name already
registered is left as it is. It is for theme patterns: sent with a user
pattern, whose categories are terms that exist as soon as they are named, the
write is refused with `pb_categories_are_terms`. A name that isn't a slug of its own is refused
with `pb_category_unusable`. A refusal from the theme (the host forbids file
changes, the file was changed by hand) stops the write before the pattern is
stored, and the category is declared only after it is, so a pattern that
couldn't be stored leaves none behind. When the theme's `functions.php` could not be given the
line that loads the file, the pattern is stored and `note` carries the line for
a person to add. It is an input and not an ability of its own because a
category exists for the pattern that needs it.

Both also return `warnings`, never refusals, about the description: missing,
too short to tell two patterns apart (`DESCRIPTION_MIN_WORDS`), longer than one
sentence or `DESCRIPTION_MAX_WORDS` (`description_long`), or using words that
describe every pattern (`EMPTY_WORDS`). The description is what an agent
choosing from `list-patterns`, or a person searching the inserter, has to go
on, and a pattern nobody can find gets written again. It is one sentence saying
what the pattern is for and roughly what is in it; slot names, dependencies and
how it stacks are left to the pattern, which says them for itself. Only a description the
write sets is judged, since an edit is no occasion to re-judge prose its author
never wrote; an update that moves the markup under an unchanged description
gets `description_unchanged` instead, as something worth a look. The guidance
on writing one is in `pattern-kinds.md`.

**And about whether the markup lays out.** `Pattern_Builder_Composition_Checks`
looks at every flex or grid container and asks whether its children can size in
their tracks, following a `core/pattern` reference to the root block of the
pattern it places: a child whose root is a constrained group fills the whole
track (`composition_children_fill_track`), three or more children of a flex row
with no width will not hold a grid (`composition_flex_unsized`), and a
reference with more than one root block leaves its sizing unknown
(`composition_reference_unknown`). A grid that sets a column count or a minimum
column width sizes its own tracks and is left alone. These are warnings because
the markup is valid and renders; it just renders as a vertical stack, and
nothing else reports that. The same class reports a group that sets its own
left or right padding to place its content (`composition_side_padding`): on a
full-width group, or on one with nothing painted behind it — no background,
gradient, image, border or block style variation. Content gets its width from
the layout's two sizes, Regular and Wide, and its distance from the window's
edges from the theme's root padding, so that padding is a pattern doing the
theme's job; WordPress's default themes do it on most sections, which is why
agents reach for it. Padding inside something painted keeps text off its own
edges and is left alone. It runs on the site rather than beside the agent
because it needs only the parser and the patterns a reference points at, both
of which are here — an agent connected over MCP has neither. Like the
description, only markup the write changed is judged.

The reference check above runs when the *referencing* markup is written. The
same failure can arrive from the other side: an update that removes or renames
a slot sends every reference that filled it back to the pattern's own words.
So `update-pattern` compares the slot names before and after
(`Pattern_Builder_Markup_Checks::slot_names()`), asks `Pattern_Builder_Usage`
which places fill a removed one (every post, not just the ten a listing
names), and refuses with `pb_slots_still_filled`, naming each place and key. A
rename is reported as what it is, a removal plus an addition. A caller that
means it lists the slots in `dropSlots`; the write goes through and the answer
carries `reverted`, the places that now show placeholder copy. Saves from the
editor are not checked.

## Pinning an update to what was read

`update-pattern` replaces a pattern whole, and the pattern can change between an
agent's read and its write: a person saves it in the editor, another agent
updates it, or the read is simply old. So `get-pattern`, and the answer to
either write, carry a `hash` taken over everything an update replaces (the
summary `summarize()` builds plus the markup), and `update-pattern` takes it
back as `expectedHash`. When the stored pattern no longer matches, nothing is
written and the error, `pb_pattern_changed` with a 409, carries `currentHash`
so the caller can read again and redo its change on what is there now.

The hash is taken from the pattern as re-read after the write, because the
file store formats markup on the way to disk: hashing what was sent would hand
back a value the next read never matches. `expectedHash` is optional, so an
older caller keeps working, and the guides tell agents to send it.

An update also answers `changed`, false when the stored pattern is exactly
what it was. That stays a success, since the ability is annotated idempotent,
but it is usually the sign of an edit that did not say what it meant.

## Changing part of a pattern

Sending a long page pattern back whole to change one class costs tokens and
invites changes nobody asked for: an attribute reserialised differently, a
slot name retyped wrong. So `update-pattern` takes `edits` as an alternative
to `content`, a list of `{ old, new, replaceAll }` applied in order to one copy
of the stored markup by `Pattern_Builder_Abilities::apply_edits()`.

- Each `old` must match exactly once unless `replaceAll` is set. An exact
  match is tried first, then one that lets any run of whitespace stand for any
  other, since an agent copying a fragment out of formatted markup rarely
  keeps its indentation.
- A fragment that matches nothing or more than once refuses every edit, with
  `pb_edit_refused` naming the edit and, for an ambiguous one, the lines it
  matched. One failure writes nothing.
- `edits` requires `expectedHash`: a fragment only means something against the
  version it was cut from.
- The edited result goes through the same markup checks as content sent
  whole. Block validity is still the caller's to check, on the result.

Content and edits together are refused, and so is an update with neither,
unless it is a rename ([below](#deleting-duplicating-and-renaming)). The input
schema cannot say "one of", so the ability does.

## Deleting, duplicating and renaming

What a person does from a pattern's menu, an agent does with two abilities and
one shape of update. Each is a thin door onto the method the menu uses
([`architecture.md`](architecture.md#deleting-duplicating-and-renaming)), and
`delete-pattern` is stricter than the menu, not looser.

**`delete-pattern` takes two calls, always.** A person is asked only when the
pattern is placed somewhere; an agent is never taken at its first word, because
a theme file that is deleted is gone and a user pattern is deleted outright
rather than moved to the Trash.

- Without `confirmed` nothing is deleted. The answer is success-shaped,
  `deleted: false`, and says what would go: the `pattern`, a theme pattern's
  `file` relative to the theme, the `instances` that place it directly (`files`,
  `plugins`, the first ten `posts` and `postTotal`, as
  `Pattern_Builder_References::instances()` reports them, without filesystem
  paths), their count as `total`, and a `note` to pass on. It is an answer and
  not an error because it is the read the second call depends on, and an answer
  declares its shape in the output schema where an error's data cannot.
- With `confirmed: true` a pattern nothing places is deleted. One that is placed
  is deleted only when `expectedInstances` equals the count of places now.
  Otherwise the answer is `pattern_builder_pattern_in_use` (409) with
  `data.instances` and `data.total`, which is what stops a first call that sends
  `confirmed` unasked, and what catches a pattern that came into use between the
  two calls.
- The deleted answer is `deleted: true` with the same `instances`: the places
  that still name the pattern and now show nothing. None of them is rewritten.

The refusals are the store's, asked before the count is taken so nobody is told
to confirm a delete that would then fail (`Pattern_File_Store::deletable()`): a
plugin's pattern (`pattern_builder_plugin_pattern_is_read_only`), a user
pattern the caller may not delete (`insufficient_permissions`), a parent
theme's file or a theme that can't be written (the guard's codes,
[above](#what-the-writes-refuse)). A pattern that isn't there is
`pb_pattern_not_found` (404).

It is annotated `destructive` and `idempotent`, which is true and is also what
makes it a DELETE: input arrives in the query, so `confirmed` is the string
`"true"` before WordPress 7.1 and read with `rest_sanitize_boolean()`. A second
confirmed call finds no pattern and changes nothing more, which is what
idempotent means; it answers 404 rather than success, as `delete-template`
does. Over MCP the `destructiveHint` is what lets a client stop and ask a person
before either call.

**`duplicate-pattern` keeps the kind**, as the menu's Duplicate does: `id` and
an optional `title` in, the new pattern out with its `hash`, the `duplicateOf`
it was made from, `editUrl`, and `removed` when the write into the theme took
something out. The copy's name, its title, which headers it carries and which
two it drops are the store's ([architecture](architecture.md#deleting-duplicating-and-renaming)).
A plugin's pattern is refused with
`pattern_builder_plugin_pattern_is_copied`, in words that name
`copy-plugin-pattern`; a theme pattern whose file is a program with
`pattern_file_has_custom_php`. It is not idempotent: each call makes another
copy, so its name is numbered.

**Rename is `update-pattern` with a title and nothing else to write.** No
ability was added for it. An update whose input is `id`, `title` and at most
`expectedHash` goes to `Pattern_File_Store::update_theme_pattern()` with
`title_only` set to `strict`, which rewrites the `Title:` line where it is and
leaves every other byte of the file: no markup is rendered and written again,
nothing is imported, nothing is removed, and a file that is a program can be
renamed though it can't be saved. `strict` is the difference from the editor's
Rename, which falls back to writing the whole file when the line can't be
changed alone (a file with no `Title:` line, or one whose title sits on a `//`
line): an agent is refused instead, with
`pattern_builder_title_not_changed_alone` (409), because it asked for a rename
and a whole write is more than that. A user pattern's title is updated on its
post, and its markup, sync status and terms are left as they are. That takes
care, because a save writes the whole row: for a caller whose saves WordPress
filters (anyone without `unfiltered_html`, which is every administrator on
multisite) the markup already there would go through the filters again, and
`{"x":"a & b"}` would come back `a &amp; b` from a call that sent a title. So
the title is filtered as that caller's and the row is then saved through
`Pattern_Builder_References::unfiltered()`, which lifts those filters for one
write and puts them back as it found them. The pattern's
name, or its post ID, is its address and doesn't move, so nothing needs
repointing. Any other input without `content` or `edits` is still
`pb_nothing_to_write`.

## A theme pattern from blocks on a page

`create-pattern-from-page` is "Create theme pattern" for a caller with no
editor and no selection
([`architecture.md`](architecture.md#creating-a-pattern)). It is the one
ability that edits a post, so everything that could stop it is asked before
anything is written, and the page is written last.

**The read is an ability of its own, `get-page-blocks`.** No ability returned a
post's raw markup, and the write can't be used safely without one. It takes
`postId`, the post's ID or its address on this site, and answers with the post
(`id`, `title`, `type`, `status`, `editUrl`, `viewUrl`), its `content` as
stored, a `hash` of it, and `blocks`, an outline of the top-level blocks (index,
name, the start of each one's text, its length). It is a GET, annotated
`readonly`, and asks for `edit_posts` and then `edit_post` on that post, since
the raw markup is what that capability guards; it does not ask for the theme.
The two are apart so that a client can allow one without the other. Folded into
the write, as it first was, a client that lets reads through had to stop and
ask about a harmless read, and one that had been told to allow that read had
been told to allow the page edit. The cost is a count of 37 where the plan gave
36.

It answers from the row, which is not what WordPress's own REST route does: that
route puts `content.raw` through the block hooks on its way out, which writes
every block's attributes out again, so a `\\` in an attribute is read back as
`\u005c`. A fragment copied from there may not match the page, which is why
the tool's description says to read here.

A page whose block comments don't pair up is still read: `content` and `hash`
as stored, `blocks` empty, and a `note` saying why they can't be listed. Core
parses such markup after its fashion and an agent may be the one asked to look
at it. The write refuses it.

**`create-pattern-from-page` always writes, and says so.** `postId`, `title`
and `blocks` are required. It is annotated `destructive`, because for a synced
pattern it replaces content a visitor may be reading and an MCP client should
ask a person first; and not `idempotent`, which both is true (a second call
makes a second pattern) and keeps it a POST.

**The blocks are named by their own markup.** `blocks` is the exact text to
take, and `Pattern_Builder_Page_Blocks::select()` holds it to the contract
`edits` has: it must occur once in the post's content, as it is or failing that
with any run of whitespace standing for any other. An index or a path would be
shorter and would silently name other blocks on a page that changed after it
was read; a fragment that no longer matches is refused. On top of that the match
has to be whole blocks next to each other in one container: it starts at a
block's opening comment, ends at the closing comment of that block or a later
sibling, and has nothing but whitespace between them. What is taken is what the
post holds there, not what was sent. `expectedHash` is optional on top, for a
caller that wants the whole page to be as it read it. Two of three identical
blocks are found in both places they could be, and refused as ambiguous.

The search is `fragment_matches()`, which `edits` uses too. Its second pass, the
one that forgives whitespace, is made on copies of both texts with each run of
whitespace written as one space, and the matches are carried back to where they
are in the markup. It was one regular expression built from the whole fragment,
which stops compiling at a few tens of kilobytes; the failure read as "no
match", so an agent that read the page again and sent the same fragment was
refused the same way for ever. A search that can't be made at all now answers
`pb_fragment_not_searched` (500), which is not `pb_blocks_not_found`.

| Refusal | When |
|---|---|
| `pb_post_not_found` (404), `pb_cannot_edit_post` (403) | No such post; or the caller may not edit it, whatever it may do to the theme. `get-page-blocks` answers both too, and the next two. |
| `pb_not_a_page` (400) | A template or part, a pattern, a menu, an attachment, or any post type not edited in the block editor. Templates are pointed at `get-template` and `update-template`. |
| `pb_post_not_editable` (409) | The post is in the Trash or was never saved. |
| `pb_page_changed` (409) | `expectedHash` no longer matches, or the post was saved by someone else while the pattern was being written (below); `currentHash` in the data. |
| `pb_blocks_not_found`, `pb_blocks_ambiguous`, `pb_blocks_cut` (400) | The fragment matches nothing, which is what a stale read looks like; more than once, with the `lines`; or is not whole sibling blocks. |
| `pb_page_not_read` (409) | The post's block comments don't pair up, so no boundary in it can be trusted. |
| `pb_already_a_pattern`, `pb_block_not_reusable`, `pb_pattern_not_allowed_here` (400), `pb_block_locked` (409) | The editor's own rules for offering the command (`placeable()`): not a lone `core/pattern`, `core/block` or block marked with a pattern's name; only registered blocks that support being reused and need no particular parent; not blocks locked against removal; and only where the container takes a `core/pattern`, and the post type does not lock its posts to their template (`template_lock`), unless a container around the blocks lifts the lock. |
| `pb_post_locked` (409) | Synced only: the post is open in an editor. |
| `pb_page_would_change` (409) | Synced only: see below. |
| `pattern_builder_site_pattern_in_theme` (400) and the guard's codes | The store's, before it writes: a `core/block` among the blocks, or a theme that can't be written. |
| `pb_category_unusable` | `newCategories`, as for `create-pattern`. |
| `pb_page_not_updated` (500) | The pattern was written and the post then could not be saved, because WordPress refused the save or something hooked to it threw. The pattern's file is deleted again through the store, and the message says so, or names the pattern when even that failed. Media already moved into the theme stays there. |

**A post open in an editor is refused whoever has it open.** WordPress's own
`wp_check_post_lock()` lets the lock's holder through, which is right for a
person returning to their editor. An agent usually calls as the person who
asked, whose editor may be the one open, and a save from that editor would put
the blocks back over the change. So `open_in_editor_by()` reads the same lock
with the same window and makes no exception, and the refusal says to save and
close the editor first.

**A published page is edited as a person's Create theme pattern edits it**, and
the answer says so (`post.status`, and a sentence in `note`). The undo is the
page's revisions: before the update the content as it is is made sure of a
revision (`keep_revision()`; WordPress saves one after an update, of what the
update wrote, so a post with none would lose what it held), and the answer
names it as `post.previousRevision`. It is null when no revision holds that
content, and the note says which of two things is true: the post keeps no
revisions, or the site keeps so few that saving the new content dropped the one
that held the old. The post is
written with `wp_update_post()` from slashed data, with the content filters for
callers without `unfiltered_html` lifted for that one write, as a conversion's
rewrite lifts them: every byte but the instance's comment is what the post
already stored. `Pattern_Builder_References::unfiltered()` does the lifting for
both, and puts the filters back as it found them, on or off, rather than as
WordPress would set them for the current user; the two differ when something
has turned them on for a user who may save unfiltered HTML.

**The post is read again just before it is written.** The match is made on the
content read at the start of the call, and the write into the theme comes
between that and the save: files are written, media is fetched and moved. A
save of the post made meanwhile, by a person or another agent, would be written
over with markup built from what the post held before it, and nothing would
say so. So `place_instance()` clears the post's cache, reads the row, and
compares it with what was matched; when they differ the pattern's file is
deleted again and the answer is `pb_page_changed`. An exception thrown during
the save is caught for the same rollback, and answered as `pb_page_not_updated`
without passing on what was thrown.

**What it does to the page follows the editor.** For a synced pattern, the
default, the selected blocks are replaced by one
`<!-- wp:pattern {"slug":"…"} /-->` with no `content`, and `replaced` counts
them. For `synced: false` the page is left exactly as it is, so the lock and the
removals are not asked about. The editor also marks a lone block with
the unsynced pattern's name from WordPress 6.9; this does not, because that
would mean serializing a block's attributes again on the server to change
nothing a visitor sees.

**The page must read the same, so a removal that would change it is asked
about before, not reported after.** The pattern is written as every theme
pattern is, so what names a row of this site's database is removed
([above](#what-the-writes-refuse)). A person sees a notice once the pattern
exists and has an undo step. An agent is asked first: the blocks are put
through `Pattern_Builder_Site_Data::strip()` before anything is written, and
when anything it would remove decides what a block shows (a navigation's menu, a
query's filter), a synced call is refused with `pb_page_would_change`, its
message carrying the sentences a person would have been shown and its data the
`removed` report. `allowChanges: true` goes ahead, and the answer carries
`removed` as every theme write does. An attachment's ID going changes nothing
shown, so it is reported and not asked about. An unsynced call is never
refused for this, since the page does not change.

**The order is what keeps a failure whole.** Permissions, the post's type and
status, the match, the editor's rules, the lock, the removals and the category
plan are all asked first. The store then runs its own refusals before its first
write, and writes the file. The post is updated after that, and the categories
`newCategories` named are declared last, so a page that could not be updated
leaves neither a pattern nor a category. The answer is the
`pattern` and its `hash`, `editUrl`, the `post` (with `updated` and
`previousRevision`), `replaced`, `note`, and where they apply `removed`,
`addedCategories`, `unregisteredCategories` and `warnings` about the
description.

The markup checks `create-pattern` runs are not run here, for the reason
`copy-plugin-pattern` gives [below](#the-guides): the markup is the page's own,
which renders there whether or not it is taken. Block validity is not checked
either, where the editor's command asks for valid blocks, because only a browser
can ([below](#two-things-deliberately-absent)).

## Templates and template parts

`Pattern_Builder_Template_Abilities` reads and writes the active theme's
`templates/*.html` and `parts/*.html` (or the older `block-templates/` and
`block-template-parts/`, where a theme still uses them) through
`Pattern_Builder_Template_Store`, which [`architecture.md`](architecture.md#templates-and-template-parts)
describes. Every one takes a `type`, `"template"` or `"template-part"`, and a
`slug`, the filename without `.html`.

A person reaches the same store without an ability: while its switch is on, the
Site Editor's Save writes a template or a part to its file
([`architecture.md`](architecture.md#save-goes-to-the-theme)). The abilities
don't depend on the switch.

**What a read returns is what renders**, resolved in core's order: a Site Editor
customization, then the active theme's file, then the parent's, then a template
a plugin registered. Each says which in `source` (`custom`, `theme` or `plugin`),
names the theme a file is in and its path there, and says whether a file and a
customization exist. A theme file's markup is its bytes on disk, not core's
reading of it, which inserts hooked blocks: those bytes are what an update
replaces.

**Reading needs `edit_theme_options`, not `edit_posts`** as the pattern reads
do, because core's own templates endpoint asks for it to read as well as to
write. A template is the theme's structure rather than content an author
places.

**A write lands in a file in the active theme, and nowhere else.**
`create-template` refuses a slug the active theme already has as a file or a
customization; one that only the parent theme or a plugin provides is allowed,
and the answer's `replaces` says what the new file now renders in place of.
`update-template` on a customization folds it into the file and removes the row,
as the Site Editor's reset removes it, and answers `folded`; on a parent's
template it writes the active theme's own copy. A template only a plugin
provides is refused, as a plugin pattern is: nothing is written back to a
plugin. A title, a part's `area` or a custom template's `postTypes` go into the
active theme's `theme.json` (`templateParts`, `customTemplates`), the only place
a file's metadata lives; WordPress's own template types keep the titles WordPress
gives them. `postTypes` reads as core reads it: a custom template with no entry
is offered for every post type, one with an entry that names none for pages
alone, so an empty list sent here goes back to pages.

**Pinning and partial edits work as they do for patterns.** `get-template`
answers a `hash` over everything that renders and everything an update
replaces, the theme the file is in included, so a customization saved, folded or
reset in between changes it. `update-template` and `delete-template` take it as
`expectedHash` and refuse a stale one with `pb_template_changed`.
`update-template` takes `edits`, applied by the same `apply_edits()`, and an
update with metadata but neither `content` nor `edits` rewrites the markup that
is there.

**The checks are the pattern checks and then the theme file's.**
`Pattern_Builder_Template_Checks` runs everything `Pattern_Builder_Markup_Checks`
refuses, then refuses a `core/template-part` with no slug, one that resolves to
nothing in this theme, one that places the part being stored (directly or
through other parts), or one whose `theme` names another theme. A `theme`
naming the active theme is dropped on the way to disk, as core's own export
drops it. The store refuses any `<?` on the bytes it writes, for every caller,
as `pb_template_has_php`: a template is read as text and never run. Warnings, never refusals, cover what will not travel with the
theme: a `core/navigation` or `core/block` pointing at a row by its database ID,
or a `core/query` that doesn't inherit the request's query and filters by
`taxQuery`, `author`, `exclude` or `parents` (`template_database_id`), and
media still named as this site's, by a media library ID or by an address on
this site that is no file to move (`template_media`). The composition warnings
carry over.

**A picture placed in a template is moved into a pattern, as the Site Editor's
Save moves it.** `create-template` and `update-template` hand the checked markup
to `Pattern_Builder_Save_To_Theme::with_media_in_patterns()` before the store
writes it: each block that shows a file of this site's media library, or of the
theme, becomes a pattern made for the template, with its file in the theme's
`assets`, and the template is written referencing it
([`architecture.md`](architecture.md#nothing-of-this-sites-is-written)). The
answer carries a `template_media_moved` warning for each, `get-template` then
returns the reference, and writing that back makes nothing more. A file that is
not on this site's disk refuses the write, as `pattern_builder_site_data`, and
when the store then refuses the template or throws, what was made for it is
taken back (`undo_media_patterns()`), unless the template's file was written
before the store failed: the file references those patterns then, and they
stay. Nothing else of the Site Editor's save is applied to
an agent's markup: references are not restored, menus are not written in and
links are not rewritten, since an agent writes the markup it means.

**`delete-template` removes everything of the active theme's own**: its file,
any customization, and its `theme.json` entry, and answers `now`, what renders
for the slug afterwards. It refuses the index template when no parent theme has
one, since a theme without `templates/index.html` is no longer a block theme; a
template only the parent or a plugin provides, since the active theme has
nothing of its own to remove; and a part that templates, other parts, theme or
user patterns, or posts still place, unless something of the same slug would be
left to resolve, naming each place under `usedBy`. While something of the slug
is left, the `theme.json` entry stays with it.

## Two things deliberately absent

**Nothing takes a prompt.** An `execute_callback` that turned a description
into a pattern would need a model behind it, which is the inference business
this plugin is out of. The judgment lives in whatever agent is calling.

**Block validity cannot be offered and is not.** `save()` is JavaScript, so the
one check most worth having is the one no server can perform. The agent runs it
before calling `create-pattern` or `create-template`.

## The validator

`guides/pattern-author/scripts/validate-pattern.mjs` loads **the site's own
WordPress** (`wp-core.mjs`), so the answer comes from the block library that
site actually runs — the only version whose opinion counts. Nothing to install
but `jsdom`; `--npm` falls back to `node_modules` where there is no install to
find.

**`jsdom` is installed once per machine, not per project.** `loadJsdom()` takes
it from wherever Node finds it beside the scripts — a project that already has
it — and otherwise from `MACHINE_DIR`, the user's cache directory
(`~/.cache/pattern-builder`, or `%LOCALAPPDATA%` on Windows). When it is in
neither, the error gives the one command that fills that folder. The skill's
install stays a copy of its files: it runs no npm, and nothing lands in a skill
folder or in a theme repository with no JavaScript of its own.

The script order comes from core's generated `script-loader-packages.php`, and
the files go in as real `<script>` elements because these bundles are
strict-mode and a strict `eval` keeps its `var` declarations to itself, which
loses `ReactJSXRuntime` and every JSX call with it. Bundling the npm packages
instead would ship 21MB, because every block's `save()` imports
`@wordpress/block-editor` and core keeps each support's `addSaveProps` in the
same module as that support's editor UI.

An agent with no WordPress beside it gets the same check from the site. The
list of editor scripts has to come from there, because WordPress serves those
files to anyone but not the graph, and the order is not forgiving: the JSX
runtime reads `globalThis.React` as it loads, so React arriving late costs every
JSX call in the bundles, silently.

**The validator asks for that list itself, on every run.** Where it gets its
block code is, in order: a list given with `--scripts`, a WordPress install
(`--wp`, `WP_PATH`, or one it finds around it), a site named with `--site` or
else the one an installed skill records in its front matter as
`metadata.source`, and last `node_modules`. A site answers at
`/pattern-builder/v1/editor-scripts`, which opens without credentials, because
the validator runs in a shell beside an agent that holds none. It returns what
`get-editor-scripts` does, the dependency closure of core's block editor
packages and nothing a plugin registered, so it says no more than the WordPress
version the front end's `?ver=` usually shows. Asking every run is what keeps
the check current. A saved list goes stale silently: every script URL carries
its version and the scripts are cached by URL, so a list kept from before an
update checks against the old code, and an agent left to save one puts it
wherever it likes. Asking leaves nothing to save.

The scripts are cached in the system's temp folder, one folder per list. Each
run touches its own folder and removes any other unused for a week, so a site
that updated WordPress, or one no longer worked on, does not leave its old code
behind for good, while several sites in use at once keep theirs.

**It also reports SIDE PADDING**, which is not about validity: a group that
pads its own sides to place its content, the shape `composition_side_padding`
warns about on a write. `sidePadding()` and the class's `side_padding()` apply
the same rule and have to be kept in step. It is here as well as on the site
because theme pattern files are usually written straight to disk, where no
write ability ever sees them, and the validator is the one thing the guide has
an agent run on every file. It fails the run like the other reports.

## The guides

The authoring documentation lives under `guides/` rather than `.claude/`,
because `.claude/` does not ship to wp.org; each directory in `.claude/skills/`
is a symlink to its counterpart there, so there is one copy. The same prose
ships as a Claude skill and over the wire.

They are **two skills, split by posture rather than by subject**:

- **`pattern-author`** — how a pattern gets written: the block vocabulary, the
  markup contract, validation, and the **factor** step. A pattern's worth is
  its reusability, so before any markup is written the guide asks for an
  inventory of what repeats, and the three levels (element, section, page) name
  what references what. Prose is made mechanical by producing an artifact — a
  table the writing step consumes — since a step with no output is a step
  nobody can see was skipped.
- **`design-reproduction`** — what to build when the design already exists
  somewhere else. A reproduction has two failure modes authoring does not, and
  both look like a finished page: values approximated where they could have
  been read, and a source's structure transcribed rather than factored. So it
  opens by **classifying the source** — readable or inferred — because the
  answer decides how exact it may claim to be, then installs the design system
  before any markup in the one order that works (layout, tokens, styles,
  variations), and verifies it numerically before comparing a rendered page. It
  loads `pattern-author` alongside rather than restating it.

The references are long and one pattern needs few of them, so each `SKILL.md`
opens its workflow with a table of what to read before each step and what only
in a named case, pointing rather than restating so every fact keeps one home.
The index gives the same choice to an agent reading over HTTP: each shipped
guide's entry carries a one-line `when` beside its word count, and a guide a
theme adds through the filter carries none.

The set is filtered before it is served (`pattern_builder_authoring_guides`), so
a theme can amend a shipped guide or add house rules. The filter deals in text
rather than file paths, so a supplied guide needs no filesystem access and no
caller can steer a read out of the plugin.

The guide index carries a `validate` block naming both validator abilities and
the three writes to run the check before (`create-pattern`, `update-pattern`,
`upload-pattern`): an agent that goes straight to a write reads no guide, so
the one step it cannot afford to skip sits where anyone asking what to read
sees it first. A test asserts the abilities it names are registered.

That block only reaches an agent that opened the index, though, and the one
text every MCP client puts in front of a model when it picks a tool is that
tool's description. So every ability with rules ends its description with the
same line naming the guide to read first, built in one place:
`Pattern_Builder_Abilities::GUIDES` maps each ability to its guides, and the
private `register()` every registration goes through appends
`guide_line()`. Reads that need no rules carry no line, and a test asserts
that every guide the map names is one the index can serve.

`copy-plugin-pattern` is a write and is deliberately not among them. The markup
it stores is the plugin's, copied as it stands, and the checks exist to stop an
agent persisting markup *it* composed — refusing a faithful copy over a fault in
somebody else's pattern would close the only route by which that pattern becomes
one this site can edit, while leaving the plugin's own copy rendering on the page
regardless.

### Keeping a copy

Reading a guide and keeping one are different jobs, and the ability answers
both. Reading is by name (`input[guide]`). Keeping is by skill
(`input[skill]`), which answers with a manifest — every file the skill is made
of, each with the path to write it at, its size, its checksum and a signed
`url` — and an `install` recipe. Files are addressed by path, because an
installer needs the layout: every one of these documents names the others by
relative path, so a copy that flattened them would have a dangling link on
every page. A path from a caller never reaches the filesystem; it is looked up
in the skill's own inventory, so nothing can be named that the site was not
already offering. One file can also be read through the ability
(`input[file]`), but that is for looking, not installing.

A theme's filtered guide may carry a `path` too, which puts it in a shipped
skill's layout and makes it install alongside the rest — a house reference
beside the plugin's own. It may not carry a path that leaves the directory the
installer chose: one that climbs out is dropped rather than corrected, leaving
that guide where a guide with no place in a layout belongs, in the flat index
and part of no skill.

**The recipe is the commands themselves, and they need no credentials.** It
downloads each file straight to disk, so the bytes never pass through the
agent's context — the same reason an image is uploaded as a request body
rather than base64 inside JSON — and ends by checking every file against the
sha256 of what was served, with `sha256sum -c -` or `shasum -a 256 -c -`, the
one form GNU, BSD and Perl's tools all read from stdin. The downloads are
signed links to `/pattern-builder/v1/skills/{skill}/{path}`, signed as preview
links are (an HMAC over the skill and an expiry an hour out, keyed from the
site's salts) and good for that skill only. They have to be: an agent connected
over MCP holds no password, because the Agent tab leaves it in the client's
own settings, and an agent that went to read it from there would be stopped by
its permissions, rightly. Before this, that left fetching every file through
the ability, about 190 KB per skill passing through the model twice; the
manifest an agent reads now is a few thousand tokens. The route answers with
the file itself rather than JSON (`serve_skill_download()`), so `curl -o`
writes exactly what the checksum covers.

The entry file is served with `frontmatter` above its prose: the name and
description that make the skill trigger, which the prose alone does not carry,
plus the site it came from and the skill's checksum. That is why the recipe's
check is against what was served, not against the manifest's per-file
checksums, which cover the prose alone.

A skill's **scripts travel with it**, and they are only the check no server can
make: block validity, the validator and its loader, run with Node where the
agent is. A check the site can make on every write does not travel. Slot errors
are refused by `create-pattern` and `update-pattern`, and whether blocks lay out
together is reported by them as warnings (below), so the skill carries no
script for either, and the guides tell an agent writing theme files directly
to compare slot names by hand and look at the rendered page. That also keeps
every skill free of PHP, which would need WordPress and WP-CLI beside the
agent, and of any link ending in `.php`, which some hosts answer themselves
instead of handing to WordPress. A test holds it there.

**Staleness is a checksum, not a version.** Each guide's checksum is taken over
the text the site serves, *after* `pattern_builder_authoring_guides` runs, and
rolled up per skill over paths and checksums so that adding or removing a file
moves it too. Taking it after the filter is the point: a version read off the
plugin cannot see a theme's house rules, and would call a copy made before them
current. `metadata.version` in each SKILL.md is the other half and is
hand-moved — the checksum says that something changed, the version says whether
it was a typo or the workflow — and it is versioned apart from the plugin, so a
patch release that does not touch the prose does not read as a change to it.

**A copy is replaced, never merged.** There is no conflict state and nothing
local to preserve, which is why the installed SKILL.md says that a change worth
keeping belongs in the theme behind that filter, where it reaches every agent
that asks the site rather than one checkout. `references/keeping-current.md`
carries the maintainer's half: bump the version in the same commit that changes
the guidance.

## Media and fonts

A pattern is markup plus the files it points at, and the markup half was the
only half an agent could supply. Four things fix that, and one is deliberately
**not an ability**: abilities are JSON in and JSON out, so a JPEG would have to
be base64 inside that JSON, which means the agent reading the file into its own
context and paying for it there.

`POST /pattern-builder/v1/assets` takes the bytes as the **request body** with
the filename in `Content-Disposition`, exactly as core's attachments controller
does (multipart works too, first file field wins) — so `curl --data-binary
@hero.webp` moves a file from disk to the site without it passing through the
agent at all. Discovery is the part that had to be designed: `find-media`
returns the route, its parameters, the limits and a runnable `curl` line in an
`upload` key of its own answer, and `add-asset` names it in its description.

The other three are ordinary abilities: `add-asset` for the forms that do fit
in JSON (SVG markup, or a `url` for the site to fetch), `add-placeholder-image`,
which draws a plain SVG locally because a pattern pointing at `placehold.co`
makes every page view fetch from somebody else's server, and `add-font`.

**What makes a font render is a `fontFamily` preset carrying `fontFace`**, not
the font library's posts: `wp_print_font_faces()` builds its `@font-face` rules
from `WP_Font_Face_Resolver::get_fonts_from_theme_json()`. A font installed
without a preset is a font nothing can use. So `add-font` writes the preset in
both destinations and additionally creates the `wp_font_family`/`wp_font_face`
posts for `user`, so the font is visible and removable where a person would
look. Files are self-hosted either way. A font installed for `user` is in the
site's styles and the fonts folder, so while Save goes to the theme a save of
styles in the Site Editor moves it into the theme once a style uses it
([architecture](architecture.md#fonts)).

The source is core's own registered `google-fonts` collection and nothing else,
because every family in it is open-licensed and fetching a font from an
arbitrary URL is a licensing decision that is not an agent's to make.

SVG is accepted for the theme and refused for the media library — core does not
allow SVG uploads, and enabling it site-wide to satisfy one pattern is a poor
trade — and scrubbed of scripts, handlers, external references and doctypes on
the way in.
