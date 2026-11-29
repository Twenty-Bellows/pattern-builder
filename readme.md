# Pattern Builder

A WordPress plugin for creating, editing and organising block patterns in the
admin. Theme patterns (PHP files in `patterns/`) and user patterns (`wp_block`
posts) are managed in one interface — the Site Editor's own Patterns list on
WordPress 7.2, the plugin's screen under Appearance before it — edited in the
WordPress editor, and optionally shared through
[patternbuilderwp.com](https://patternbuilderwp.com).
Patterns a plugin registers are browsable beside them; copying one into the
theme, with the patterns it places, makes it yours to edit. On a development or
staging site, saving a template, a template part or styles in the Site Editor
writes the theme's files.

Agents can drive the same operations, and read and write the theme's templates
and template parts, through WordPress core's Abilities API, and as MCP tools
where the [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin is
active.

## Requirements

WordPress 6.8+ · PHP 7.4+

## Install

Download a release and install it as a plugin, or from source:

```bash
git clone https://github.com/Twenty-Bellows/pattern-builder.git
cd pattern-builder
npm install && composer install
npm run build
```

`npm run start` boots a local WordPress with the plugin active (requires
Docker). `npm run watch` rebuilds on change.

## Documentation

| | |
|---|---|
| [`docs/architecture.md`](docs/architecture.md) | How the plugin is built. |
| [`docs/abilities.md`](docs/abilities.md) | The agent interface. |
| [`docs/cloud.md`](docs/cloud.md) | The patternbuilderwp.com integration. |
| [`docs/collections.md`](docs/collections.md) | Collections. |
| [`docs/dependencies.md`](docs/dependencies.md) | Dependency trees and attribution. |
| [`docs/browser-tests.md`](docs/browser-tests.md) | The browser tests and the sites they run on. |
| [`CLAUDE.md`](CLAUDE.md) | Commands, invariants and coding standards. |

## Related

- [Synced Patterns for Themes](https://github.com/Twenty-Bellows/synced-patterns-for-themes)
  — the runtime half, for shipping a theme built with Pattern Builder.
- [patternbuilderwp.com](https://github.com/Twenty-Bellows/patternbuilderwp.com)
  — the service.

## License

GPL-2.0-or-later. Built by [Twenty Bellows](https://twentybellows.com).
Issues: [GitHub](https://github.com/Twenty-Bellows/pattern-builder/issues).
