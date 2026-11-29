# Asking a running site

Where a WordPress site is running and has Pattern Builder active, it can
answer the questions an agent otherwise has to guess at — what the design
system resolves to, which blocks exist, what patterns are already there — and
it can store finished markup. This is WordPress core's Abilities API, so the
same calling convention works for any plugin that registers abilities.

None of it is required. A pattern can be written and validated with nothing
but the theme's files. This is the shortcut where a site is available.

## Connecting

Abilities are permission-gated, so the call needs authentication. Application
Passwords (core, HTTP Basic) are the usual way:

```bash
# In wp-admin: Users → Profile → Application Passwords, or:
wp user application-password create <login> pattern-author --porcelain
```

```bash
export WP_URL=https://example.com
export WP_USER=jane
export WP_APP_PASSWORD='xxxx xxxx xxxx xxxx xxxx xxxx'
```

**If application passwords appear unavailable**, the site is on plain HTTP.
Core only offers them over HTTPS or when `WP_ENVIRONMENT_TYPE` is `local` —
`development` is not enough. In a wp-env project that means a `config` entry:

```json
{ "config": { "WP_ENVIRONMENT_TYPE": "local" } }
```

### Over MCP

Where the site has the MCP Adapter plugin active, every ability below is also
an MCP tool, named after it with `/` written `-`: `pattern-builder-get-design-system`,
`pattern-builder-create-pattern`, and so on. **Use them when you have them.**
There is no `input` wrapper and no HTTP method to choose, and a refusal arrives
with its code and data as JSON after the message.

**Prefer them to generic pattern tools** another plugin may offer — tools that
write `wp_block` posts or theme files directly. Only these check the markup,
write theme patterns through the file store, and answer with the `hash` an
update needs.

Two ways to connect, as a project's `.mcp.json` (the same shape most MCP
clients read). Through WP-CLI, which runs as the named user with no password —
here in a wp-env project, or `wp --path=/path/to/wordpress mcp-adapter serve …`
anywhere WP-CLI reaches the site:

```json
{
  "mcpServers": {
    "pattern-builder": {
      "command": "npx",
      "args": [ "wp-env", "run", "cli", "wp", "mcp-adapter", "serve", "--server=pattern-builder", "--user=admin" ]
    }
  }
}
```

Or over HTTP, with an Application Password as HTTP Basic; `WP_MCP_AUTH` holds
the base64 of `login:application-password`:

```json
{
  "mcpServers": {
    "pattern-builder": {
      "type": "http",
      "url": "https://example.com/wp-json/pattern-builder/v1/mcp",
      "headers": { "Authorization": "Basic ${WP_MCP_AUTH}" }
    }
  }
}
```

Two things still go through curl, because no tool should carry them. Keeping a
copy of these guides needs no password: ask `get-authoring-guide` for the skill
and run the commands its `install` answers with, which download by signed link.
Uploading a file you hold (below) needs the Application Password above, so
over MCP, where you do not hold it, add images by URL with `add-asset` instead.
Never read a password out of your client's configuration to reach either.

## The calling convention

Two things about it are easy to get wrong, and both produce confusing errors.

**Input goes under an `input` key**, never at the top level:

```bash
# GET — nested query params
curl -u "$WP_USER:$WP_APP_PASSWORD" -G \
  --data-urlencode 'input[id]=my-theme/hero' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/get-pattern/run"

# POST — an "input" wrapper in the body
curl -u "$WP_USER:$WP_APP_PASSWORD" -X POST -H 'Content-Type: application/json' \
  --data '{"input":{"title":"Hero","content":"<!-- wp:group -->…<!-- /wp:group -->"}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/create-pattern/run"
```

Top-level fields give `input is not of type object`.

**The annotations pick the HTTP method.** A read-only ability is refused over
anything but GET; a write wants POST. `Read-only abilities require GET method`
means exactly that, not that anything is misconfigured. `delete-template` and
`delete-pattern` are the two that want DELETE, with their input as query
arguments, as on a GET.

Discover what a site offers with `GET /wp-abilities/v1/abilities` — the list is
filtered to what the authenticated user may run, and each entry carries its
input and output schema.

## The abilities

| Name | Method | Purpose |
|---|---|---|
| `pattern-builder/get-design-system` | GET | the three layers a pattern leans on, resolved across core, parent theme, child theme and the active variation: the presets it may reference (palette, gradients, spacing, font sizes and families), the `styles` it inherits (root, elements, blocks), the `blockStyles` it may apply (each with its class, whether it ships with WordPress, and — for one this theme defines as a partial — its definition), plus the `layout` widths and the site's whole-site style `variations` |
| `pattern-builder/list-block-types` | GET | every block registered here, with attribute schemas. Optional `input[namespace]=core` |
| `pattern-builder/list-patterns` | GET | patterns on the site, without markup but with their placement headers (`blockTypes`, `postTypes`, `templateTypes`, `inserter`, `viewportWidth`) and any `origin`, plus the pattern `categories` registered here — the only ones the inserter files a pattern under. Optional `input[source]=theme\|user\|all`; `input[search]` matches title, name, description and keywords; `input[categories][]` and `input[keywords][]` keep patterns carrying every one given; `input[page]` and `input[perPage]` page it, with `total` counting every match. `keywordsInUse` lists every keyword in use with its count: search here before writing a pattern, and tag yours with words already in use |
| `pattern-builder/get-pattern` | GET | one pattern with its markup and a `hash` of everything an update replaces. `input[id]` is a namespaced name or a `wp_block` post ID |
| `pattern-builder/list-pattern-usage` | GET | every place that places a pattern: other patterns, templates and template parts, posts and pages, drafts included. A place reached through another pattern has `direct` false and that pattern as `via`; a direct one names the slots it fills in `fills`. Posts are named up to ten and counted in `total`, with `hasMore`. `input[id]` as above. Read it before changing a synced pattern: the list is what the change reaches |
| `pattern-builder/render-pattern` | GET | the front-end HTML a stored pattern produces, which presets it references and whether this site defines them, and preview URLs: `standalone`, `page`, and under `themes` the page render against `blank-theme` and `opinionated-theme`. The same set comes again under `signed`: those open in any browser with no credentials, for that pattern only, until `expiresIn` seconds from now, which is what to hand a browser tool or a screenshot script. `input[id]` as above |
| `pattern-builder/get-authoring-guide` | GET | these documents, as Markdown. No input for an index; `input[guide]` by name, or `all`. The index also carries a `validate` block naming what to run before storing anything |
| `pattern-builder/get-validator` | GET | the source of the markup validator, as files to write and run with Node |
| `pattern-builder/get-editor-scripts` | GET | this site's own block editor script URLs, in load order. The validator asks for these itself, from a route that needs no credentials |
| `pattern-builder/create-pattern` | POST | store finished markup. The answer's `editUrl`, here and on every write that makes or changes a pattern, is where it opens in the editor: put it in your reply. `title` and `content` required; `source` is `theme` (default) or `user`; also `name`, `description`, `categories`, `keywords`, `synced`, `blockTypes`, `postTypes`, `templateTypes`, `inserter`, `viewportWidth`. Refuses what PHP can see (below); `newCategories`, a list of `{ name, label }`, adds categories to the theme for a theme pattern when none `list-patterns` reports fits, and files the pattern under them; a category nothing registered comes back under `unregisteredCategories`, and `warnings` says when the description is missing, too short, longer than one sentence or made of words that describe every pattern (see `pattern-kinds.md`) |
| `pattern-builder/update-pattern` | POST | replace an existing pattern: `id`, plus `content` for the whole markup or `edits` to change part of it. Send the `hash` you read as `expectedHash` (required with `edits`): if the pattern changed since, nothing is written and the error carries `currentHash` to read again from. `edits` is a list of `{ old, new, replaceAll }`, fragments of what `get-pattern` returned, applied in order, all or none; each `old` must match exactly once unless `replaceAll`. Validate the result as you would markup sent whole. Removing or renaming a slot that a pattern or page still fills is refused, naming each place and key, unless `dropSlots` lists it; the answer's `reverted` then says which places went back to placeholder copy. The answer's `changed` is false when the write left the pattern as it was, and `warnings` judges a description the update sets and notes markup that moved under an unchanged one. `newCategories` works as it does for `create-pattern`. **To rename a pattern, send `id` and `title` and nothing else**: only the title changes, a theme pattern's file has that one line rewritten, and the name, which is the pattern's address, stays |
| `pattern-builder/duplicate-pattern` | POST | a second pattern from one that exists, of the same kind: `id`, optional `title` (default "… (Copy)"). Answers with the copy and its `hash`, ready for `update-pattern`. A plugin's pattern is refused: `copy-plugin-pattern` brings one into the theme. Each call makes another copy |
| `pattern-builder/delete-pattern` | DELETE | delete a theme pattern's file or a user pattern, for good, in two calls. `input[id]` alone deletes nothing and answers `deleted: false` with the pattern, its `file`, the `instances` that place it and their count as `total`. Then `input[confirmed]=true`, plus `input[expectedInstances]` with that `total` when it was not 0; a pattern placed in a different number of places by then is not deleted and the places come back in the error. Nothing that placed it is rewritten: each shows nothing where it was. See `changing-patterns.md` |
| `pattern-builder/get-page-blocks` | GET | one post or page's block markup exactly as stored: `content`, a `hash` of it, and an outline of its top-level `blocks`. `input[postId]` is the post's ID or its address on this site. Changes nothing. Read a page here before `create-pattern-from-page`, not from another tool: WordPress's own REST route writes block attributes out again as it answers, and a fragment copied from there may not match |
| `pattern-builder/create-pattern-from-page` | POST | make a theme pattern out of blocks a post or page already has, **and edit that page**. `postId`, `title` and `blocks` (the exact markup to take, copied from the `content` `get-page-blocks` returned: whole blocks next to each other). It writes the pattern and, for a synced one (the default), replaces those blocks on the page with one instance of it; `synced: false` leaves the page alone. Also `description`, `categories`, `newCategories`, `keywords`, `expectedHash`, `allowChanges`. Refuses a fragment that matches nothing, twice, or cuts through a block; a post you may not edit, that is open in an editor, or that was saved while the call ran (`pb_page_changed`: read again); and, unless `allowChanges`, a synced pattern whose blocks would show something else once the theme write removed what they take from this site. The answer names the revision that holds the page as it was. See `changing-patterns.md` |
| `pattern-builder/add-design-tokens` | POST | add presets to the design system. `input[tokens]` is a list of `{type, slug, name, value}`; `input[destination]` is `theme` (default) or `user`. Only ever **adds** — a slug already here is skipped. A color slug must be a role and a font size one of `x-small`…`x-large` |
| `pattern-builder/set-global-styles` | POST | set what a block looks like before any pattern speaks: `input[styles]` is a theme.json `styles` subtree, `input[destination]` is `theme` (default) or `user`. **Replaces** at each property it names and changes the whole site, so read `get-design-system`'s `styles` first |
| `pattern-builder/add-block-style-variation` | POST | register a named look a pattern applies with a class: `slug`, `blockTypes`, `styles`, optional `title` and `description`. Answers with the `class` to put on the block. A block state (`:hover`) cannot live in the partial it writes; the answer's `note` gives the `set-global-styles` call that sets one from WordPress 7.0, and before that says to put it in the variation's `css` |
| `pattern-builder/set-layout` | POST | set the widths every constrained band measures against: `contentSize`, `wideSize`, `useRootPaddingAwareAlignments`, `input[destination]` `theme` (default) or `user`. **Replaces** what it names |
| `pattern-builder/find-media` | GET | images the site already has, in the media library and in the theme's `assets/images`, each with the reference to write. Optional `input[search]`, `input[source]=all\|media\|theme`. The answer also carries how to upload a file |
| `pattern-builder/add-asset` | POST | store an image: `svg` markup you authored (with `filename`), or a `url` for the site to fetch. `destination` is `theme` (default) or `media`. **A file you hold goes to the route below instead** |
| `pattern-builder/add-placeholder-image` | POST | draw a plain placeholder into the theme: `width`, `height`, optional `label` |
| `pattern-builder/list-fonts` | GET | font families installable from the collection WordPress ships. Optional `input[search]`, `input[category]`; `input[family]` names one and answers with its weights, styles and whether it has a variable face |
| `pattern-builder/add-font` | POST | install a family and register its preset: `family`, optional `weights`, `styles`, `destination` (`theme` default, or `user`) |
| `pattern-builder/list-templates` | GET | the theme's templates and template parts as they resolve here, without markup: each with `source` (`theme` for a file, `custom` for a Site Editor customization, which renders in place of the file, `plugin` for one a plugin registered), the `theme` and `path` of its file, its `title`, and a part's `area` or a custom template's `postTypes`. Optional `input[type]=template\|template-part`; listing parts also returns the `areas` a part can fill. Needs `edit_theme_options`, as every template ability does |
| `pattern-builder/get-template` | GET | one template or part with its markup and a `hash`. `input[type]` and `input[slug]`, the filename without `.html` |
| `pattern-builder/create-template` | POST | write a new template (`templates/{slug}.html`) or part (`parts/{slug}.html`) into the active theme: `type`, `slug`, `content`, and optionally `title`, a part's `area`, a custom template's `postTypes`. Refused when the active theme already has the slug; one only the parent or a plugin provides is replaced, and `replaces` says which. Refuses what create-pattern refuses, PHP, and a `core/template-part` that resolves to nothing; `warnings` names database IDs (a menu, a synced pattern, a query filter) and images that will not travel with the theme. See `templates.md` |
| `pattern-builder/update-template` | POST | replace a template's markup with `content` or `edits`, and its metadata when given; `expectedHash` as for update-pattern. A Site Editor customization is folded into the file and removed (`folded`), and a parent's template becomes the active theme's own copy. A plugin's is refused |
| `pattern-builder/delete-template` | DELETE | remove the active theme's file, any customization and its `theme.json` entry: `input[type]`, `input[slug]`, optional `input[expectedHash]`. Answers with what renders now. Refuses the last `index`, a template only the parent or a plugin provides, and a part still placed somewhere, naming each place in `usedBy` |

### The one route that is not an ability

Abilities are JSON in and JSON out, so **no ability can accept a file**. A
JPEG, PNG, WebP or AVIF goes to a plain REST route instead, shaped exactly
like core's `POST /wp/v2/media` — the bytes are the request body and the
filename rides in a `Content-Disposition` header:

```bash
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Disposition: attachment; filename="hero.webp"' \
  -H 'Content-Type: image/webp' \
  --data-binary @hero.webp \
  "$WP_URL/?rest_route=/pattern-builder/v1/assets&destination=theme"
```

The file goes from disk to the site without passing through your context —
nothing is base64-encoded and nothing is read into a prompt. `destination` is
`theme` (default) or `media`; `alt` sets alternative text on a media library
attachment. An image over 2400px on its longest edge is resized down to it, so
use the `width` and `height` the answer reports rather than the ones you sent.

`find-media` returns these instructions in an `upload` key, so the route is
discoverable from inside the abilities rather than something to remember.
`references/assets.md` has the whole picture, fonts included.

### Adding to the design system

`add-design-tokens` is the answer to "this pattern needs a color the theme
doesn't have". Inlining the value in the markup is the wrong answer: it opts
the pattern out of the site's palette, its dark mode and every future
restyle. Add the preset, then reference it by slug.

```bash
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"destination":"theme","tokens":[
        {"type":"color","slug":"accent","name":"Accent","value":"#b3391f"},
        {"type":"spacing","slug":"70","name":"Band","value":"clamp(3rem, 8vw, 7rem)"}
      ]}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/add-design-tokens/run"
```

Five types, each landing where the editor looks for it:

| `type` | Referenced as | Value |
|---|---|---|
| `color` | `{"backgroundColor":"accent"}` + `has-accent-background-color has-background` | a hex, `rgb()`/`hsl()`, `transparent`, `currentColor` |
| `gradient` | `{"gradient":"dusk"}` + `has-dusk-gradient-background` | a `linear-`, `radial-` or `conic-gradient()` |
| `spacing` | `var:preset\|spacing\|70` in a style attribute | a length, or `clamp()`/`calc()`/`min()`/`max()` of lengths |
| `fontSize` | `{"fontSize":"x-small"}` + `has-x-small-font-size` | as above |
| `fontFamily` | `{"fontFamily":"display-face"}` + `has-display-face-font-family` | a stack of family names |

**Two destinations.** `theme` (the default) writes the active theme's
`theme.json`, so the token travels with the theme and is versioned with it;
`user` writes Global Styles, which stays in the site's database and a person
can revert in the editor. A classic theme with no `theme.json` refuses the
first and names the second.

**It never overwrites.** A slug the site already defines keeps its own value
and comes back under `skipped`. That is the site telling you it already has an
answer — reference that slug rather than inventing `accent-2` beside it, and
call `get-design-system` first so you know what is there. `written` lists what
actually landed, by type, with the slugs as they were stored: a slug is put
through WordPress's own slug rules, so `Text Muted!` becomes `text-muted`, and
that is the name your markup has to use.

**Two kinds of slug are checked.** A color's slug must be one of the roles in
`design-system.md` (`base`, `surface`, `contrast`, `primary`, `accent`,
`hairline` and the rest), never a hue; a font size's must be one of `x-small`,
`small`, `medium`, `large`, `x-large`. Anything else is refused, and the
refusal lists what is allowed. A heading's size is not a font size at all: it
goes on `styles.elements.h1` … `h6` through `set-global-styles`. A font size
written out of order with the sizes either side of it comes back under
`warnings`.

**No font files.** A `fontFamily` is a stack of names. Installing a webfont is
a different job, and this is not it — name families the site can already
serve, or say what needs installing.

### The other three design writes

`add-design-tokens` gives a pattern a vocabulary to *reference*. Three siblings
cover the rest of the design system, and `references/design-system.md` is the
long form.

`set-global-styles` decides what a block looks like when the pattern says
nothing — the root font size, the heading face, the link color,
`elements.button`. It is the opposite of the tokens in every way that matters:
there is one `elements.link.color.text`, so setting it **replaces** what was
there and repaints every page at once, including ones you have not seen. Right
when the design is yours to set — recreating a site, establishing a look on a
blank theme, filling a gap. Wrong when you are writing a pattern for somebody's
existing site: there, read `get-design-system`'s `styles` and conform to them.

```bash
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"styles":{
        "typography":{"fontSize":"var:preset|font-size|medium"},
        "elements":{"link":{"color":{"text":"var:preset|color|primary"}}}
      }}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/set-global-styles/run"
```

`add-block-style-variation` registers a **named look applied with a class** —
a second kind of button, a card treatment. It answers with the `class` to put
on the block, and that class is all the markup carries. Reach for it whenever
you catch yourself about to set the same five attributes on every button: the
styling lives in one place, the editor offers it by name, and it applies only
where the class is.

```bash
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"slug":"button-secondary","title":"Secondary",
        "blockTypes":["core/button"],
        "styles":{"border":{"radius":"999px"},
                  "color":{"background":"var:preset|color|accent"}}}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/add-block-style-variation/run"
```

Check `get-design-system`'s `blockStyles` first. A variation with
`portable: true` is one WordPress itself ships — `is-style-outline` and the
rest — and hand-rolling what one of those already does is the mistake.

`set-layout` sets the two widths every constrained band measures against —
`contentSize` for ordinary children, `wideSize` for an `alignwide` one. These
are *settings* rather than presets or styles, which is why neither of the
other two can reach them, and they are the quietest thing to get wrong: a
pattern built against a 46rem measure on a site set to 800px does not fail,
it just wraps somewhere else, and the only alternative is restating the width
on every band in the markup.

```bash
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Type: application/json' \
  -d '{"input":{"contentSize":"46rem","wideSize":"80rem"}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/set-layout/run"
```

It also carries `useRootPaddingAwareAlignments`. Turn that on **before** giving
the root a left/right padding in `set-global-styles`: without it the padding
sits on the body, and every `alignfull` band is inset by it instead of reaching
the edges of the window.

**`set-global-styles` does not accept raw CSS.** WordPress does not sanitize a
theme.json `css` property; it gates it on the `edit_css` capability instead,
because a string that closes its own selector writes rules for the whole
document — and a `css` at the root or on an element is scoped to nothing a
pattern brought with it.

**`add-block-style-variation` does**, at the top of its `styles` and in each
entry of its `blocks`, nowhere else, because there the selector is a class the
pattern's own markup carries. It is the only way to write a pseudo-element, a
hover state or a rule for markup the block renders itself (an image's `img`)
into a variation, and it travels with the pattern. Each `css` styles one block:
the top one the block the variation is applied to, a `blocks` entry's that kind
of block inside it, with `&` standing for that block. Neither reaches into
another block. What goes in is a sequence of declarations and then nested rules
anchored on `&`:

```json
{"styles": {"css": "position: relative; isolation: isolate; &::before { content: \"\"; position: absolute; inset: 0; z-index: -1; }", "blocks": {"core/heading": {"css": "rotate: -2deg;"}}}}
```

A safe-subset check decides what is accepted, and it refuses rather than
strips: no function outside a fixed allow list (so no `url()`, no
`image-set()`, no `attr()`), no at-rule so no `@media`, no comments, no `<`
anywhere at all, no `,`, `+` or `~` in a selector, no backslash outside a
quoted string, no rule nested inside a rule, and a declaration must come
before the first nested rule. A refusal names the rule and the offending
fragment, so read it rather than guessing. Full details, including the caps
and why each ban exists, are in
[`references/design-system.md`](design-system.md).

## The cloud, through the site's connection

Where the WordPress user you authenticate as has connected Pattern Builder to
a [patternbuilderwp.com](https://patternbuilderwp.com) account, seven more
abilities reach that cloud through the site. You never hold a cloud
credential: the site admin issued your application password, the account
holder made the connection, and every call runs as that user with that
connection. Without a connection each of these refuses with
`pattern_builder_not_connected` — "Connect Pattern Builder to your
patternbuilderwp.com account on this site first" — which is for a person to
do on the Pattern Builder screen, not for you.

A **collection** is the unit there: every cloud pattern is in exactly one,
every account has a locked private **Personal**, and a collection is private
unless Twenty Bellows or a partner publisher has made it public. Installing
puts each pattern under a local pattern
category named for its collection, which an install into the theme declares
in the theme.

| Name | Method | Purpose |
|---|---|---|
| `pattern-builder/list-collections` | GET | the directory's public and premium collections (`input[scope]=community`, the default; `input[search]`), or the account's own, Personal first (`input[scope]=mine`) |
| `pattern-builder/get-collection` | GET | one collection with its pattern summaries, each marked `installed` when this site already has it. `input[owner]` + `input[slug]` for a directory collection, `input[id]` for one of the account's own |
| `pattern-builder/search-cloud-patterns` | GET | search public patterns by `input[search]`; each names its collection; `input[collection]=owner/slug` narrows to one |
| `pattern-builder/install-collection` | POST | every pattern of a collection, in one action: `owner`, `slug`, `destination` (`theme`\|`user`, default user), `tokens` (`add`\|`skip`, default add). Already-installed patterns are skipped, a failure is reported and the rest carry on; per-pattern results come back |
| `pattern-builder/install-cloud-pattern` | POST | one pattern by `id`, with the same `destination` and `tokens`; `source` is `directory` (default) or `library` |
| `pattern-builder/upload-pattern` | POST | a local pattern (`id`) or finished markup (`title` + `content`, stored here as a user pattern first) into `collection` — an id, or `personal` (the default), read on a pattern's first upload only. A pattern that references others takes them with it, and `members` lists everything that went up; a reference to a pattern this site does not have refuses the upload by name. Validate first, as for create-pattern |
| `pattern-builder/create-collection` | POST | a **private** collection: `name`, `description`. On a free account the service refuses with an upgrade message, since collections of your own are a Pro feature; an agent never publishes. Upload into Personal instead |

No ability makes a collection public, changes a visibility, or deletes a
collection. Those are the account holder's, in Pattern Builder.

An install can also be refused with `pb_cloud_needs_newer_wordpress`, which
names both the version the pattern needs and the one this site runs. Nothing
is written when it is — not the design tokens, not the pattern's
dependencies — so there is nothing to undo. Update WordPress, or install a
pattern that does not need the newer blocks.

```bash
# What is there.
curl -u "$WP_USER:$WP_APP_PASSWORD" -G --data-urlencode 'input[search]=hero' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/list-collections/run"

# Install one, as theme patterns.
curl -u "$WP_USER:$WP_APP_PASSWORD" -X POST -H 'Content-Type: application/json' \
  --data '{"input":{"owner":2,"slug":"starter-sections","destination":"theme"}}' \
  "$WP_URL/?rest_route=/wp-abilities/v1/abilities/pattern-builder/install-collection/run"
```

## Guides the site itself carries

`get-authoring-guide` serves this documentation over the wire — the same
Markdown you are reading, so an agent whose harness has no notion of a "skill"
can install it wherever it does read instructions from.

It is worth calling **even when you already have these documents**, because a
site's set may not be this set. A theme can amend a shipped guide or add one of
its own through the `pattern_builder_authoring_guides` filter, and that is
where a project's house rules live: which blocks this build has settled on, the
copy voice, why a section is composed the way it is. Nothing here can know
those; the site can.

For a theme author, adding one is a filter:

```php
add_filter( 'pattern_builder_authoring_guides', function ( $guides ) {
	$guides['house-rules'] = array(
		'title'   => 'House rules for this theme',
		'content' => "# House rules\n\nSections are full width…",
	);

	// Or amend one that ships:
	$guides['block-vocabulary']['content'] .= "\n\nCore blocks only on this site.";

	return $guides;
} );
```

Guides are text rather than file paths on purpose: one added this way needs no
filesystem access, and no caller can steer a read outside the plugin. An entry
without `content` is dropped rather than served empty.

## What they will not do for you

**Nothing here generates a pattern.** No ability takes a prompt. The writes
take markup you have already composed — the judgment of what to build is
yours, and this is only somewhere to put the result.

**Nothing here decides whether a block is valid.** That is decided by
re-running the block's `save()`, which is JavaScript; no PHP endpoint can
answer it, and this one does not pretend to. What the site can do is hand you
the tool and its own block code, described under **Validating from here**
below. Run that before calling
`create-pattern`, or you will store markup that renders correctly and breaks
the moment anyone opens it in the editor.

**What the writes do refuse** is the set of failures PHP *can* see, every one
of them silent at render, each named in the error's `problems`:

| Refused | Because otherwise |
|---|---|
| attribute JSON that does not parse | WordPress reads it as *no* attributes; a slot that lost a brace is quietly no longer a slot |
| a heading whose tag disagrees with `level`, a list whose element disagrees with `ordered` | valid nowhere; every editor reports it |
| a block this site has not registered | it parses to `core/missing` and renders as a gray box |
| a `core/pattern` reference to nothing, or to the pattern itself | an unresolved reference renders as nothing at all; a self-reference is dropped as a loop |
| a `content` key naming no slot in the referenced pattern | an unknown key is ignored and the placeholder copy ships |
| a Pattern Overrides binding with no `metadata.name`, or on a block core cannot bind | the binding never fills |

So the order the guides prescribe is enforced: a page that references a
section cannot be stored before the section is. A pattern written earlier in
the same session counts, even before WordPress has registered it.

**What the writes warn about**, without refusing, is markup that will not lay
out as written: a flex or grid container whose children cannot size, most
often a card pattern with a constrained root, which renders as a vertical stack
(`composition_children_fill_track`); three or more children of a flex row with
no width (`composition_flex_unsized`); a reference whose sizing cannot be known
(`composition_reference_unknown`); a group that sets its own left or right
padding to place its content, full width or with nothing painted behind it
(`composition_side_padding`). The markup is valid, so nothing else says so.
Read `warnings` after every write.

`render-pattern` is the nearest thing to a check the site can offer, and it
answers a different question: what HTML comes out. That is genuinely useful for
catching a missing supports class — the styling that silently didn't apply —
which the validator cannot see. It says nothing about whether the block is
valid.

## Validating from here

You need a JavaScript runtime — Node, plus `jsdom` to play the browser
WordPress's editor code expects as it loads. That is the one requirement no
server can lift, because `save()` is JavaScript and PHP cannot run it.

Everything else the site provides. The installed skill already has the
validator under `scripts/` and knows which site it came from; without the
skill, write each file `get-validator` returns into one directory and name the
site:

```bash
npm i --prefix ~/.cache/pattern-builder jsdom              # once per machine
node <skill>/scripts/validate-pattern.mjs pattern.html     # the installed skill
node validate-pattern.mjs --site "$WP_URL" pattern.html     # get-validator's copy
```

Either way it asks the site for its editor scripts on every run, at
`/pattern-builder/v1/editor-scripts`, which opens without credentials: there is
nothing to save, and after the site updates WordPress the next run checks
against the new code. That list has to come from the site because WordPress
serves its editor scripts to anyone but not the order they load in: core's
dependency manifest is a PHP file, so a request for it executes and returns
nothing at all. Only the site can answer it — and getting it wrong is not loud. The JSX runtime reads `globalThis.React`
as it loads, so React arriving late costs every JSX call in the editor bundles,
with nothing but a missing function to show for it.

The scripts are cached after the first download (about 4MB) and their URLs
carry version strings, so an upgraded site fetches afresh.

## Without a site

Everything the reads provide is available from the files:

- design system → `theme.json`, `styles/*.json`, the parent theme's `theme.json`
- block types → assume core; check anything else against the plugins present
- existing patterns → the theme's `patterns/` directory

Which is the normal case when authoring in a theme repository, and works fine.
