# Changing a pattern that already exists

The factor step in `SKILL.md` cuts a new design into parts. On a site that
already has patterns, the more common ask is different: something close to
what is wanted is already there. Two things then go wrong without looking
wrong. Edit the pattern, and every page that places it changes with it. Write a
near-copy, and the site has two designs to keep in step, which drift the first
time one of them changes.

Read this before writing a pattern on a site that has any, and before changing
one that pages use.

## Look before you write

Most sections an agent is asked for already exist on a site that has been
built for a while.

- `list-patterns` with `search` and `keywords`. Its `keywordsInUse` is the
  site's own vocabulary, so filter by those words rather than guessing at one.
- The patterns a plugin registered (`source: "plugin"`). One that fits is
  copied with `copy-plugin-pattern`, which brings what it places and records
  where it came from. It is never rebuilt by reading its markup.
- The cloud, when the site is connected: `search-cloud-patterns`.

Read the descriptions first, then the markup of the few that are left with
`get-pattern`.

## Then decide, in this order

- **Reuse it as it is**, when nothing needs to change. Place it and stop.
- **Add what it is missing**, when it is the same design with one difference
  of a kind a pattern can carry:
  - *words, an image or a link that differ per placement* become a slot,
    which needs the leaf to be one of the blocks Pattern Overrides binds
    (`design-content-split.md`);
  - *a look* becomes a block style variation, applied with a class, so the
    original keeps its own (`design-system.md`).
- **Copy it into a new pattern**, when the two need to diverge and the original
  has to keep looking as it does. Start from its markup with `get-pattern`
  rather than from nothing. Keep the slot names that mean the same thing, so
  content moves between the two without renaming, and share the look through
  tokens and variations rather than restating it.
- **Write a new one**, only when nothing is close.

The line between adding and copying is sharper here than it looks, because a
block pattern has no conditionals. A block that is present in one placement and
absent in another, or an arrangement that changes, cannot be an option of one
pattern: Pattern Overrides fills leaves and cannot add or remove a block. "The
same card without the photo" is therefore a copy, not a setting. A rough test
for the rest: most of the structure is shared and one leaf or one look differs.
Two signs it is really two designs are an option that only makes sense when
another is set a particular way, and a difference that swaps the arrangement
rather than one leaf.

## Know what a change costs

`list-pattern-usage` lists every place a pattern reaches, directly or through
another pattern, and which slots each direct place fills. That list is the
cost of the change. Read it before touching a synced pattern.

- **A change made for one new placement leaves every existing one as it is.**
  Add a slot, and its placeholder copy is what every reference that does not
  fill it will show, so the placeholder has to be the text the pattern shows
  today. Restyle through a new variation rather than the pattern's own
  attributes.
- **Slot names are a contract.** Renaming or removing a slot sends every page
  that filled it back to placeholder copy, with no error anywhere.
  `update-pattern` refuses that unless `dropSlots` names the slot, and the
  refusal names the places. Keep the names, or change the keys where they are
  filled first.
- **A change meant for every placement**, because the person asked for the
  pattern itself to change, is made the same way, and the answer says which
  places now show it.

## Change it minimally

Read the pattern with `get-pattern` and keep its `hash`. Change only what was
asked, and send the change as `edits` (fragments of the markup you read, each
replaced in place) rather than the whole pattern, with the hash as
`expectedHash`. A pattern that changed after you read it is refused rather than
overwritten; read it again and redo the change on what is there. Validate the
result as you would any markup. `changed: false` in the answer means the write
left the pattern exactly as it was, which is rarely what was meant. A
`description_unchanged` warning means the markup moved and the description did
not: check it still says what the pattern is for and roughly what is in it.

## A section that is already on a page

Sometimes the pattern already exists as loose blocks: a person built a section
on a page and now wants it everywhere, or wants it kept in the theme. Don't
retype it into `create-pattern`. `create-pattern-from-page` lifts the blocks
out of the page as they are and, for a synced pattern, leaves one instance of
the new pattern where they were, so the page reads the same.

1. Read the page with `get-page-blocks`. Nothing changes; you get the page's
   `content` as it is stored, a `hash`, and an outline of its top-level blocks.
   Read it there even if another tool has already shown you the page: only this
   one answers with the bytes the next call has to match.
2. Copy the blocks to take out of `content`: from a block's opening comment to
   the closing comment of that block, or of a later block beside it. Whole
   blocks, next to each other, in one container. Don't reformat them and don't
   fix anything on the way; the fragment has to match what the page holds.
3. Call `create-pattern-from-page` with `postId`, `title`, `blocks`, the
   `hash` as `expectedHash`, and a `description` as for any pattern.

It edits the page, which may be published, so say what you are about to do
before that call when the person did not ask for exactly that. It is
refused, with nothing changed, when the page is open in an editor (ask for it
to be saved and closed), when you may not edit that page, and when the fragment
no longer matches or the answer is `pb_page_changed`, either of which means
the page changed after you read it: read it again with `get-page-blocks`.

One refusal needs a person. A theme pattern can't carry what blocks take from
this site's database: a Navigation block's menu, a Query Loop's category. When
taking them out would change what the section shows, the call is refused with
`pb_page_would_change` and names what would go. Pass that on. `allowChanges`
goes ahead; `synced: false` makes the pattern and leaves the page as it is.

The answer names the revision holding the page as it was, and carries links to
the pattern and the page. Put both links in your reply. Validity is still
yours to check: run the validator over the new pattern's `content`.

## Rename, duplicate, delete

**Rename** is `update-pattern` with `id` and `title` and nothing else. Only the
title changes. The name (`my-theme/hero`) is the pattern's address, every
reference points at it, and it stays; so a rename reaches no page.

**Duplicate** with `duplicate-pattern` when the decision above came out at
"copy it into a new pattern". The copy is the same kind, carries the original's
markup and settings, and comes back with its `hash`, so the next call can be
the `update-pattern` that makes it different. Give it a `title` and then a
description of its own: two patterns with one description are the pair nobody
can choose between.

**Delete** with `delete-pattern`, which takes two calls on purpose. The first
deletes nothing and lists every place that places the pattern. Deleting
rewrites none of them: each shows nothing where the pattern was, with no error
anywhere, and a deleted theme file is not in any Trash. So show the person the
list, and only then send `confirmed` with the count as `expectedInstances`.
Never send `confirmed` on the first call, and never on your own judgement for a
pattern that is placed somewhere: replace or remove the places first, or ask.
A pattern you made a moment ago by mistake, placed nowhere, is the one case to
confirm without asking.

## When to ask

Decide and say what you decided, as everywhere else. The exception is a genuine
toss-up between changing a pattern in use and writing a new one, where either
answer is reasonable and the wrong one is expensive: a near-duplicate nobody
wanted, or a live page restyled by surprise. Ask then, and name the places
`list-pattern-usage` returned, because "this would also change these four
pages" is a question a person can answer at a glance. Deleting a pattern that
is placed anywhere is always that kind of question.
