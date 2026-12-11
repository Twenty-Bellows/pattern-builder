=== Pattern Builder ===
Contributors:      twentybellows, pbking
Tags:              block-patterns, patterns, block-editor, gutenberg, mcp
Requires at least: 6.8
Tested up to:      7.2
Stable tag:        2.4.0
Requires PHP:      7.4
License:           GPL-2.0-or-later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

Edit your theme's block patterns in the WordPress editor, yourself or with Claude connected to the site. Theme patterns stay files in the theme.

== Description ==

Pattern Builder lists a theme's pattern files beside the patterns saved in the editor, opens either kind in the WordPress editor, and writes theme patterns back to the theme's files. On WordPress 7.2 that list is the Site Editor's own Patterns list; before 7.2 it is a screen under Appearance. Nothing is mirrored into the database, so the theme in your repository is the theme on the site. The Site Editor's templates, template parts, styles and fonts can be saved into the theme's files the same way, on by default on a local, development or staging site.

It also gives an AI agent a proper set of tools for the same work. Connect Claude from Appearance > Pattern Builder and it can read the site's design system, write patterns that use it, check them before they're saved, and read and write the theme's templates and template parts. Every operation is a tool of its own, so you can let it read freely and approve each change it makes.

= Working with an agent =

**Connecting is one paste.** The Agent tab checks what a connection needs, installs the MCP Adapter plugin for you when it's missing, creates a password only the agent uses, and hands you a message for Claude Code. Paste it in and Claude sets the connection up itself. Each connection is listed with when it was last used, and any of them can be revoked in one click.

**What the agent can do.** List, read, render, create, update, rename, duplicate and delete patterns, and make a theme pattern from blocks already on a page. Read the design system and add to it: color, spacing and type presets, global styles, block style variations and the layout widths. Find the images the site already has, and add images and fonts. Read, create, change and delete the theme's templates and template parts. With an account connected, upload patterns to patternbuilderwp.com and install from it through your account, without ever holding a cloud credential.

**What the writes refuse.** A write that fails Pattern Builder's checks is refused with the problem named, and the authoring guide has the agent run the block validator, against the WordPress your site runs, before it saves anything. A theme pattern file can't be made to carry PHP, so permission to edit patterns is never permission to run code on the site.

**The skills that travel with it.** pattern-author is how a pattern gets written: the theme's own design tokens, markup that checks as valid, and sections factored out so a layout is built once and placed many times. design-reproduction is for rebuilding a design that already exists, whether a live site, a screenshot or a Figma file. Claude installs either one from your site with a single command.

**No model inside.** Pattern Builder has no AI in it and sends nothing to any AI service. The tools are WordPress core's Abilities API, served over REST and, through the MCP Adapter plugin, as MCP tools, so any MCP client can connect; the Agent tab writes the message for Claude Code. The agent tools need WordPress 6.9 or later. Everything else works on 6.8.

= Editing patterns yourself =

**Theme and user patterns in one list.** Theme patterns (the PHP files in your theme's patterns folder, parent theme included) and user patterns (the ones saved in the editor) are browsed together, and each opens in the WordPress editor. On WordPress 7.2 they are in the Site Editor's Patterns list, each labelled Theme, Site or Plugin, with its actions in the row's menu; Appearance > Pattern Builder keeps a Theme tab and a Plugin tab, which also show the patterns that are not shown in the inserter. Before 7.2, Appearance > Pattern Builder is the list, with a tab for each kind. A theme pattern is written back to its file with everything in its header: title, description, categories, keywords, block types, post types, template types, viewport width, inserter visibility and synced status.

**Make a theme pattern from blocks on the page.** Select the blocks, choose Create theme pattern from the block's Options menu, give it a name and say whether it's synced. Add Theme Pattern on Appearance > Pattern Builder opens the same dialog. Whatever belongs to this site's database, such as the ids of media, linked posts and menus, is taken out, and the images the pattern shows are copied into the theme.

**Synced theme patterns.** A synced pattern kept in a file is placed through the core pattern block, so inserted copies stay linked to the file and each copy can override the content you've opened up for editing. Design stays locked to the theme. Content stays editable.

**Pattern Bindings.** Bind a block's value to a post type's custom fields, to Advanced Custom Fields, or to any registered binding source, picked per attribute from the fields that post type really offers. Or leave a slot for whoever places the pattern to fill in.

**The patterns your plugins register.** The Plugin tab browses them beside your own, and on WordPress 7.2 they are in the Site Editor's Patterns list as well. A plugin owns those, so they're read-only until you copy one into the theme, which brings its images and every pattern it's built from, and from then on it's yours to edit.

**Templates, styles and fonts go to the theme too.** With Save to the theme on, a Site Editor save writes templates and template parts into the theme's files, and Global Styles into theme.json or the style variation in use, rather than keeping a copy in the database. The patterns a template places stay references to their files, a picture placed straight into a template moves into the theme as a pattern of its own, and a Font Library font the styles use moves into the theme with its files. If a template's file changed since the editor opened it, the save says which file and offers Save anyway. A template customized before stays as it is until you save it or choose Save to theme. It's on by default on a local, development or staging site, and off on a live site, on a multisite network, and where the web server can't write the theme's template folders; Save to the theme, under Configuration in the editor's Pattern Builder sidebar, turns it on or off.

**Shipping the theme.** A production site that only needs to render synced theme patterns can run Synced Patterns for Themes, the free runtime, instead of this plugin. When the theme is updated, only the theme's changes arrive, and the site uses the patterns without being able to change them.

= Your patterns on other sites =

Everything above works without an account. If you want a pattern somewhere other than the theme it was built in, sign in to patternbuilderwp.com from Appearance > Pattern Builder. A free account keeps up to 25 patterns in a private Personal collection and installs them on any number of connected sites. Your collections are on the My collections tab. The Directory tab browses the collections Twenty Bellows and partner studios publish; save one pattern or a whole collection to a site, with the design tokens it needs, as theme patterns or user patterns, images included. A page pattern travels with the patterns it references.

Pro is a subscription on your account, $9 a month or $89 a year, not a license for the plugin. It removes the cap, adds private collections of your own, and opens the premium collections. Cancel, and what you've uploaded stays readable and installable.

== Installation ==

Install it from Plugins > Add New by searching for "Pattern Builder", activate it, and open Appearance > Pattern Builder. Your theme's patterns are already there.

To connect Claude, open the Agent tab on that screen. It tells you what the site still needs, if anything, and gives you the message to paste.

The source is on GitHub, with build instructions in its readme: https://github.com/Twenty-Bellows/pattern-builder

== External services ==

Everything local works without an account and without sending anything anywhere. The services below are involved only when you choose to use them.

**patternbuilderwp.com:** the cloud library and its directory of curated collections, and the account behind them. When you sign in or create an account from Appearance > Pattern Builder, your email and password are relayed once, server-side, to patternbuilderwp.com; only the returned access token is stored, on this site, for your WordPress user. Browsing the My collections and Directory tabs, managing your collections, uploading patterns and installing patterns or whole collections, starting a password reset, and confirming a purchase all talk to patternbuilderwp.com through this site. Pattern Builder is the only way to install anything from patternbuilderwp.com: the website shows collections and sends people here. Anonymous usage reporting, if you allow it, goes there too (see below). Terms: https://patternbuilderwp.com/terms/ and privacy: https://patternbuilderwp.com/privacy/

**Freemius:** the checkout for Pattern Builder Pro. Choosing Go Pro loads Freemius's checkout script (https://checkout.freemius.com/js/v1/) on the Pattern Builder screen and opens their checkout; nothing from Freemius loads anywhere else or before that click. Terms: https://freemius.com/terms/ and privacy: https://freemius.com/privacy/

**Google Fonts, through WordPress.org:** installing a font. Adding a font family (from the pattern authoring tools, or by an agent using the add-font ability) fetches the list of available families from WordPress.org (https://s.w.org/), which is the same list WordPress core's own Manage Fonts screen uses, and then downloads the font files you chose from Google's font server (https://fonts.gstatic.com/). The files are saved to your site and served from it, so your visitors' browsers never request anything from Google. No request is made until you install a font. Google Fonts terms: https://developers.google.com/fonts/terms and privacy: https://policies.google.com/privacy

= Usage reporting (opt-in) =

The first time the pattern browser opens on a site, it asks once whether Pattern Builder may report anonymous usage, with Allow and No thanks buttons. Nothing is sent unless an administrator chooses Allow, and the choice can be changed on the same screen at any time. What is sent when allowed: which features are used (the browser opened, a pattern created, the community browsed, an upload or download) and the environment (WordPress, PHP and plugin versions, locale, active theme, multisite, and environment type), under a random install id. What is never sent: the site's address or name, pattern content, or anything about the site's visitors.

== Frequently Asked Questions ==

= Do I need an account? =

No. Everything that happens on your site works without one. The account on patternbuilderwp.com is for keeping patterns somewhere other than one theme and installing them on other sites, and the free tier covers 25 patterns.

= Which agents can connect? =

The Agent tab writes a message for Claude Code, which sets the connection up itself. Any MCP client that can send an Authorization header connects the same way: the server is at /wp-json/pattern-builder/v1/mcp and the credential is a WordPress Application Password. The same abilities are reachable over plain REST, under wp-abilities/v1, with no MCP involved.

= Does the plugin send my patterns to an AI service? =

No. Pattern Builder doesn't call a model, and the only services it ever talks to are the ones listed under External services. What an agent you connect reads from the site goes to that agent's provider under your agreement with them, the same as anything else you show it.

= Can I use this with any theme? =

Yes, with any theme that supports the block editor. It does the most for block themes, where the templates, template parts and design system are all there to be read and written.

= Can I manage existing theme patterns? =

Yes. Theme patterns (the PHP files in your theme's patterns directory) and user patterns (stored in the database) are managed in one interface. The patterns your plugins register are browsable alongside them; a plugin owns those, so they're read-only until you copy one.

= Will Save change my theme's files on a live site? =

Saving a theme pattern writes its file, and the images and categories it brings into the theme, wherever Pattern Builder runs, and so do an agent's writes to templates and template parts. Saving templates, template parts, styles and fonts in the Site Editor goes to the theme by default only where WordPress's environment type is local, development or staging, and not on a multisite network or a theme the web server can't write; elsewhere the Site Editor keeps those changes in the database, as WordPress does, until you turn Save to the theme on. Where the host doesn't allow file changes, or the web server can't write the theme, every save to the theme is refused with that reason before anything is written.

= Does it work with Advanced Custom Fields? =

Yes, and with no code to write. Select the block, open one of its Attributes and choose a post type: the ACF fields attached to it are offered alongside that post type's own custom fields. One ACF setting has to be on first: open the field, and under Presentation switch on "Allow Access to Value in Editor UI". ACF leaves that off for any field created since its 6.3.6, and a field without it renders nothing wherever it is bound, so Pattern Builder doesn't offer one until it's on.

= Can I bind a block to my own data? =

Yes. Anything registered as post meta with show_in_rest is offered automatically. For data of your own, register a block binding source: WordPress resolves the value from your PHP callback, and registering the same source in the editor with a getFieldsList puts your fields in the panel.

== Screenshots ==

1. The Site Editor's Patterns list on WordPress 7.2. Each pattern is labeled Theme, Site or Plugin, and a theme pattern's Actions menu offers Edit, Rename, Duplicate, Move to site and Delete.
2. A theme pattern open in the editor, with its settings as fields of the editor's own sidebar.
3. Create theme pattern, from a block's Options menu. A name and whether it's synced, and the selected blocks become a pattern file in the theme.
4. A Site Editor save with Save to the theme on: the template and template part go to the theme's files, and the snackbar names them.
5. A save over a file that changed since the editor opened it. The notice names the file and offers Save anyway.
6. Global Styles saved into the theme's theme.json.
7. Appearance > Pattern Builder. Theme patterns as tiles the site draws itself, with the details sidebar for the one selected.
8. The Directory tab: a curated collection from patternbuilderwp.com, ready to install whole or one pattern at a time.

== Changelog ==

= 2.4.0 =
* Works with WordPress 7.2, and still with 6.8 and later
* On WordPress 7.2 your theme's patterns are in the Site Editor's own Patterns list, each labelled Theme, Site or Plugin. A theme pattern's title opens it in the editor, and its Actions menu has Rename, Duplicate, Move to site, Save to my collection (with an account connected) and Delete; a site pattern has Move to theme and a plugin's pattern Copy to theme
* On WordPress 7.2 Appearance > Pattern Builder puts My collections, Directory and Agent first, and keeps a Theme and a Plugin tab for the patterns the Site Editor's list leaves out
* A pattern's settings are in one place: on WordPress 7.2 a theme pattern's are fields of the editor's own sidebar, and before 7.2 a pattern has one panel and a block has one of its own. A save that would lose what the pattern's placed copies hold asks first
* On a local, development or staging site (not a multisite network), Save in the Site Editor writes a template or template part to the theme's file instead of keeping a copy in the database. The patterns it places stay references to their files, a picture placed straight into a template moves into the theme as a pattern of its own, and a save over a file that changed since the editor opened it says which file and offers Save anyway. A template customized before stays as it was until you save it or choose Save to theme. Save to the theme, under Configuration in the editor's Pattern Builder sidebar, turns it on or off
* Global Styles saved in the Site Editor go into theme.json or the style variation in use the same way, and a font from the Font Library that the styles use moves into the theme with its files
* Create theme pattern, in a block's Options menu, turns the selected blocks into a theme pattern, and Add Theme Pattern uses the same short dialog
* Nothing that belongs to this site's database is written into a theme pattern: the ids of media, of linked posts and of menus, and query filters by category or author, are taken out, and the images and media a pattern shows are copied into the theme
* A category you add to a theme pattern is declared by the theme itself, so it stays when Pattern Builder is gone, and the categories of installed collections move there too
* Delete names the pages and theme files that use a pattern before it removes it, Duplicate of a theme pattern makes another theme pattern, and Rename changes the title and nothing else
* On a host that does not allow file changes, or a theme the web server cannot write, Pattern Builder says so before you start, and every save to the theme is refused with that reason rather than half done, and templates, template parts and styles saved in the Site Editor stay on the site unless you turn Save to the theme on. Under a child theme the parent's files are never changed: editing one of its patterns writes a copy into the child
* Four new agent tools, 37 in all: read the blocks of a page, make a theme pattern from some of them, duplicate a pattern and delete one. Agent tools need WordPress 6.9 or later, whose Abilities API they register with
* Fixed: a user pattern created or updated by an agent, or uploaded with its markup, lost every backslash in its block settings, which garbled characters such as & and quotes stored there. The same loss is fixed in the 1.x migration's rewrite of post content, in the title and description of a cloud pattern installed as a user pattern, and in an image's alt text
* Fixed: opening a theme pattern in the editor no longer asks for an autosave a file can't have, which logged an error in the browser console

= 2.3.4 =
* Converting a pattern between theme and user updates everything that uses it: pages, posts, other patterns, Site Editor customizations and the theme's own files point at the converted pattern and keep the content they fill in
* Converting a pattern that's in use asks first and lists the places it'll update, including anything open in the editor with unsaved changes
* A theme pattern that the theme's own files place can't be converted to a user pattern, since a theme file can't take a database ID with it to another site; the dialog names the files to change first
* Pages open in the editor, in the same tab or another tab in the same browser, follow a conversion without a reload
* Fixed: after a pattern was converted, the pages that used it showed nothing where it had been

= 2.3.3 =
* The WordPress.org listing says what the plugin does and what a connected agent can do with it, in that order, and has screenshots

= 2.3.2 =
* Agents can read, create, change and delete the active theme's templates and template parts through five new abilities, with the same checks and warnings a pattern gets, a guide to what belongs in a template, a part or a pattern, and a Site Editor customization folded into the theme's file when one is updated
* Theme patterns may link to the site's own pages with home_url() and reach the theme's own files with get_theme_file_uri(), the calls theme authors already write; saving a pattern writes them back, so such patterns open for editing instead of read-only, and a link typed as this site's address follows the theme to any site
* Links to the site's own pages travel through patternbuilderwp.com as pages of whichever site installs the pattern, rather than as links back to the site that uploaded it
* A theme's own images are no longer downloaded and copied into the theme on every save
* A block style variation can carry CSS for a kind of block placed inside it, scoped to that block, and the guides now say where a look belongs: theme.json, the block's settings, a variation, and a stylesheet last
* The block validator notes a class that nothing in WordPress styles, and reports a group that pads its own sides to place its content, which saving a pattern now warns about as well
* The authoring guides place sections at the theme's Wide and Regular widths rather than as padded full-width bands, and cover per-viewport block styles on WordPress 7.1
* Fixed: a synced pattern placed in a template reached the Site Editor as an unlinked copy with its slot content replaced by placeholder text, and saving the template stored that copy

= 2.3.1 =
* Agents give each color they add to your design system a name for the job it does (base, surface, primary, accent, hairline and so on) rather than its hue, so a restyle never leaves a color misnamed, and a name outside that list is refused
* Font sizes added by agents are limited to x-small, small, medium, large and x-large; heading sizes are set on the headings themselves, and other text takes the nearest of the five
* Reproducing an existing site maps its colors and type onto those names instead of copying the source's own
* Agents describe a pattern in one sentence saying what it is for and roughly what is in it, and saving a pattern warns when a description runs longer
* Fixed: synced patterns kept in folders inside the theme's patterns folder, as every pattern installed from the cloud is, were inserted into the editor as copies instead of staying linked

= 2.3.0 =
* Connect Claude to your site from the new Agents tab in Appearance → Pattern Builder: it checks what a connection needs, installs the MCP Adapter plugin for you when it is missing, and gives you a message to paste into Claude, which sets the connection up itself
* Your connections are listed with when each was last used, and any of them can be revoked in one click
* With the MCP Adapter plugin active, every Pattern Builder ability is an MCP tool of its own, so you can let an agent read freely and still approve each change it makes
* Agents install the pattern-author and design-reproduction skills from your site with one command and no password, instead of fetching every file through the conversation
* Saving a pattern warns when a row or grid will not lay out as written, such as cards that stack one above another instead of sitting side by side
* The block validator checks against the WordPress your site runs now, with nothing to save between runs, and its one dependency is installed once per computer rather than in every project
* Security: theme pattern files can no longer be made to carry PHP beyond the code Pattern Builder generates itself, so permission to edit patterns cannot be used to run code on the site
* Fixed: localizing text containing a backslash before a quote could write a pattern file that ran that text as code

= 2.2.0 =
* A Plugin tab in Appearance → Pattern Builder browses the patterns your plugins register, with the same previews, search and categories as your own
* Copy any of them into your theme (images and all, and with every pattern it is built from) and it is yours to edit, to build on, and to upload to a cloud collection
* Copying is repeatable: a pattern you have already copied is the one you get back, so two pages built from the same section share one copy of it
* A pattern whose blocks are stored in an older form can be rewritten in place from its details, instead of being opened in the editor and saved
* Fixed: a pattern carrying images imported into the theme was read as a file containing PHP, which showed a notice saying it could not be saved and then refused to save it
* Fixed: saving a theme pattern answered with the markup it had just replaced, so the editor and the details sidebar could show a save as having not taken
* Agents can list, read and render the patterns a plugin registers, and copy one into the theme with everything it places

= 2.1.1 =
* Editing a theme pattern no longer discards the rest of its file header: the @package block a theme carries, or a note written beside it, is kept exactly as it was and can be edited in the Pattern Metadata panel
* A pattern file that runs PHP is now recognized and never written over. Reading one runs it, so saving would have replaced the code with the output of a single run; the pattern still lists, opens and previews, and the editor says why it cannot be saved
* Patterns built around the Content block now preview as themselves instead of drawing the site's home page inside the pattern, and open in the editor instead of reporting that the block cannot be rendered inside itself
* The plugin's version constant is reported correctly again. It had fallen a release behind, which left the 2.1.0 upgrade step unrun and pattern previews serving what they had drawn before the update

= 2.1.0 =
* Pattern Bindings: bind a block's value to any registered source, not pattern overrides alone: a post type's custom fields, Advanced Custom Fields, or a source a plugin registers, picked per attribute from the fields that post type really offers
* Cloud collections: sign in to a free patternbuilderwp.com account from Appearance → Pattern Builder and keep your patterns in a private Personal collection, on every site you connect; Pro adds private collections of your own
* The Directory tab browses curated collections; save one pattern or a whole collection to this site, with the design tokens it needs, and the Uploaded tab manages your own collections
* A page pattern travels with the patterns it references, uploading and installing them alongside it, and a copy records the pattern it came from
* Images and fonts for patterns: find what the site has, add a file, draw a placeholder, or install a self-hosted font family, and get back the exact reference to use
* Agents: seven cloud abilities, an ability that extends the theme's design tokens, create and update checks that refuse invalid markup by name, and authoring guides checked against WordPress 7.1
* Accounts: stronger passwords, email confirmation, a password reset from the connect panel, and Go Pro through Freemius's checkout on the Pattern Builder screen
* Opt-in anonymous usage reporting, asked once, never on by default

= 2.0.0 =
* Complete architectural overhaul: theme pattern files are now the single source of truth: no more database mirror posts, no more custom post type rows, and no more interception of the /wp/v2/blocks REST API
* New pattern browser under Appearance → Pattern Builder; every pattern opens in the WordPress editor itself: user patterns in the Site Editor, theme patterns in the core editor bound straight to the pattern file
* Theme patterns are now real REST entities (string IDs, like core templates) at /pattern-builder/v1/patterns, editable in the post editor in place
* Synced theme patterns now work through the core/pattern block's content attribute (the same mechanism as the Synced Patterns for Themes plugin 2.0). Inserted copies stay linked to the pattern file with per-instance overrides, and no post ID is involved anywhere
* Full pattern metadata management: title, description, categories, keywords, block types, post types, template types, viewport width, inserter visibility, and synced status all round-trip through the pattern file header
* Viewport Width is now preserved when editing patterns (previously lost on save)
* Parent theme patterns are now included (previously only the child theme was scanned)
* The block inserter now respects each theme pattern's own Inserter header (previously all theme patterns were hidden)
* Pattern Bindings panel for naming override slots directly in the editor
* Works alongside Synced Patterns for Themes 2.0: when both are active the companion provides the pattern runtime and Pattern Builder adds the editing tools
* Automatic one-time migration: wp:block references to the old mirror posts are rewritten to wp:pattern references, mirror posts are removed, and the old capabilities are cleaned up
* Fixed unauthenticated pattern deletion and unauthenticated edit-context reads (the old REST interception layer is gone entirely)
* Performance: no database writes on page load (the old per-request pattern mirroring is gone)
* Requires WordPress 6.8 and PHP 7.4

= 1.0.4 =
* Fixed issue where it prevented Post Types with custom metadata from saving

= 1.0.3 =
* Fixed saving media for theme patterns
* Fixed broken unit tests
* Simplified code and removed unnecssary logic

= 1.0.2 =
* Documentation changes
* API Hardening and security improvements
* Namespace and prefix changes to prevent potential conflicts with other tools

= 1.0.1 =
* Fixed compatibility issues with WordPress 6.8
* Improved pattern export functionality
* Enhanced error handling

= 1.0.0 =
* Initial release
* Pattern creation and editing
* Theme pattern management
* Export to theme functionality
* Categories and tags support
* Visual and code editor modes
* Pattern preview
* Asset management

== Development ==

Pattern Builder is developed in the open by [Twenty Bellows](https://twentybellows.com). Report a bug or send a change at the [GitHub repository](https://github.com/Twenty-Bellows/pattern-builder).
