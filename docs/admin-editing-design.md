Managing programmes and episodes: the design
============================================

Decisions taken with the user, December 2026, for the wave after the content
wave. Written down because they were agreed in conversation and would
otherwise be lost. Read this with `local/README.md` (the Admin and WYSIWYG
sections) and `docs/design-tokens.md`.

The problem that started it
---------------------------

Adding an episode meant choosing a parent from an unsearchable `<select>` of
every container in the catalogue. That does not scale past a toy catalogue -
but the dropdown is a symptom, not the bug.


1. Creation is contextual; the parent is where you are
------------------------------------------------------

An episode does not "have a parent field". It belongs to a programme because
somebody added it to that programme. So: browse to the brand or series with
editing on, and click "Add an episode" there. No picker, no list, nothing to
scroll - the parent is implied by where you stand.

This is the "in-context creation" gap the WYSIWYG wave named as not done.


2. Where a picker is unavoidable, it searches; it never lists
--------------------------------------------------------------

Re-parenting, creating away from the parent, linking a clip, choosing an
episode for a broadcast.

  * Type-ahead over title AND pid, server-side and paged. The plumbing already
    exists: `App\Admin\Catalogue\CatalogueQueries::coreEntities(?type, search,
    page)`, `PER_PAGE = 50`. The UI simply was not using it.
  * Results show hierarchy, not a bare title: "The Lock Keeper - Series 2 -
    Canal Journeys". Two identically-named series are otherwise
    indistinguishable.
  * Scoped to valid targets for the thing being placed, keeping the existing
    `containerChoices($types, $excludeSubtreeOf)` cycle-safety.
  * Recently-used first: authors work inside one programme for an afternoon.

**Audit every choice field, not just this one.** Services, contributors,
gallery membership and the clip reference on a block all have the same flaw
latent.


3. Browsing is a tree
----------------------

Expand a brand to its series and its episodes. That mirrors the catalogue as
it actually is, and makes "where does this belong" visible rather than
something you assert in a field.

A programme's own page lists its episodes with add, reorder and open in place.


4. Programme pages are REGIONS, not a free-form block document
---------------------------------------------------------------

A programme page's layout is the site's, not the author's: availability panel,
episode list, promotions, galleries, podcast. Editing it means direct
manipulation of defined regions. Making it behave like an article would fight
the templates and reproduce the "second renderer" bug the WYSIWYG wave existed
to remove.

  regions on a brand page        what the author can do in place
  ----------------------------   --------------------------------------------
  masthead title                 edit (already done)
  availability panel             synopsis, image picker
  promotions                     ADD, edit, reorder, remove
  episodes / clips               ADD, reorder, open
  galleries, podcast             add, edit

**Regions declare which block kinds they accept, and the palette is
region-aware.** Standing in the promotions area offers a featured item;
standing in the availability panel does not. The author experiences this as
"this goes here, that does not", which is normal in any editor.


5. To the author, everything is placing a block
------------------------------------------------

Whether a thing persists as a document block or as an entity is an
implementation detail the author must never perceive. A promotion is "a
special kind of block with a link and an image. That's it."

**But the two stay separate internally - this was decided explicitly.** No
shared persistence adapter, no common interface forced between them:

  * in an ARTICLE, the existing `Promotions` content block is unchanged and
    persists as an `admin_document_block` row;
  * on a PROGRAMME ROOT PAGE, placing a featured item creates a real
    `Promotion` entity - context is the programme you are standing on,
    `promotionOf` is the target you pick, order is its weighting.

They are separate code paths that look and feel identical to the author. The
consistency job is in the inspector - same fields, same card, same wording -
not in the architecture.


6. The worked example: add a promotion on the programme root page
-------------------------------------------------------------------

Build this one first. It exercises every piece.

  1. On `/admin/edit/programmes/<pid>` with editing on, looking at the real page.
  2. The promotions panel shows its cards plus an "Add one" affordance.
  3. Clicking it puts a new card in place, immediately editable: headline,
     description, picture via the embedded picker, and where it links to.
  4. "Where it goes" is the `promotionOf` target - another programme or a URL -
     search-first, never a list.
  5. Saving creates the `Promotion`: context already known, pid generated
     (`App\Admin\Pid\PidGenerator`), flush, then denormalisation refresh.
  6. The card you end up looking at IS the visitor's card: same template.


7. Three technical catches that will otherwise bite late
----------------------------------------------------------

**Empty regions are invisible.** A programme with no promotions renders no
panel at all, so there is nothing to click. The editing surface must reveal
somewhere to add one where the public page shows nothing. Same for galleries
and every other conditional panel.

**Affordances must be injected CLIENT-SIDE, not server-rendered.**
`local/bin/wysiwyg-structural-identity.sh` strips `data-edit-*` attributes and
the one delimited shell block, then requires the editing and public markup to
be identical - 17/17 surfaces pass today. A server-rendered "add" placeholder
is an element the public page does not have and would break that proof.
Injecting after mount keeps the served markup byte-identical. This is the same
reasoning behind doing the in-site link rewriting client-side.

**`promotions_count` is denormalised.** Creating a promotion must go through
`App\Admin\Denormalisation\Denormaliser::refresh()` after the flush, or the
panel renders stale. Same discipline as every other write:
`AdminController::save()` is the only thing that flushes, and it refreshes
after.


8. Be honest about what is derived
------------------------------------

A programme's episode list comes from its children; it is not a layout the
author arranges. "Add an episode" does not add a row to a list - it creates an
episode that then appears there. Say so, or reordering feels arbitrary.
Position and promotion weighting are the real fields behind drag-to-reorder.


9. Rapid entry
---------------

A series of twelve episodes must not be twelve full form journeys. An inline
"add another" that keeps the author in place, with position defaulting to the
next one rather than typed.


The point of all this
----------------------

Done properly, the entity screens become vestigial rather than merely demoted.
The rule recorded by the WYSIWYG wave still applies: *if somebody would only
ever reach for it while working on a page, it belongs in the page editor and
not in the navigation.*
