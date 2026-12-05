OpenProgrammes — plan and progress
==================================

Status board and working agreement for anyone (human or agent) picking this up.
Tick things off here. Keep it honest: an unticked item is better than a ticked
one nobody verified.

Companion documents:

* `local/README.md` — how to run it, and the reference manual. The longest and
  most detailed document; read it before changing anything.
* `docs/admin-editing-design.md` — the agreed design for programme/episode
  management and in-context editing.
* `docs/design-tokens.md` — the visual language, with observed values.


What this is
------------

A self-hosted programmes catalogue, schedules and publishing system: brands,
series and episodes, broadcast schedules, editorial pages, podcasts and the
media that goes with them. Forked from the BBC's `programmes-frontend`
(Apache-2.0) and since made entirely self-contained — it talks to no BBC
service, carries no BBC branding, and ships its own theme, media handling,
admin and catalogue.

The broadcaster's name, the palette and the chrome are **configuration**.
`OpenProgrammes` is only the default value of `brand_name`.


Principles
----------

These were settled in conversation and keep being reaffirmed. Changes that
violate them should be argued for explicitly, not slipped in.

1. **The admin is the site with editing turned on.** You browse to a thing and
   change it where it is. Entity-shaped list-and-form screens are a fallback,
   never the primary route.
2. **There is only ever one renderer.** The editing surface is the real public
   page, produced by the real controller and the real Twig templates through a
   sub-request. Anything that re-implements a page's appearance is a bug —
   that was the original defect this editor exists to remove.
3. **Affordances are injected client-side.** Nothing editing-only is
   server-rendered, so the published markup stays byte-identical. This is
   mechanically enforced (see Verification).
4. **To the author, everything is placing a block.** Whether something persists
   as a document block or as an entity is an implementation detail they must
   never perceive. (Internally they stay separate: no shared persistence
   adapter.)
5. **Speak the audience's language.** Programmes, episodes, pictures, people,
   channels, credits, featured items. Never Brand, CoreEntity, Version,
   MasterBrand, Membership, ancestry, project space, pid or `aggregated_*`.
6. **Hide the schema's consequences.** Pids are generated, never typed. The 20
   denormalised columns are maintained by the server and never shown. Where a
   constraint leaks into behaviour, express it in the author's terms.
7. **Placeholder data stays minimal.** Two example channels, no invented
   drama. A new install is for the user's content, not someone else's.
8. **Optimise for the podcaster.** The simplest real user has one show and an
   audio file. They should never meet a channel question.


Done
----

- [x] **Foundation** — PHP 7.4 entity writes fixed (a one-line `(string)` cast
      in the materialized-path tree code, pinned); PHP 7.1 removed entirely;
      `doctrine/migrations` with a baseline proven byte-identical to the
      entity schema. Also found and fixed a Twig 2.4 lexer bug that silently
      ate whitespace before every `{{` on PHP 7.4.
- [x] **Platform** — nginx + php-fpm + MariaDB under compose, `APP_ENV=prod`,
      revved-only assets, logs to stdout. Stub service wiring promoted into
      the default config (prod does not load `services_dev.yaml`). Proven by
      packet capture that no request reaches a BBC host.
- [x] **Branding** — brand identity as configuration; the 52 `br-*` classes
      generated from four palettes by a Sass loop; own masthead and footer;
      browser-side BBC dependencies removed (jQuery vendored, RequireJS
      shipped, ichef image URLs localised). Found that RequireJS and the
      analytics module had been arriving inside the BBC orb payload, so both
      had been throwing on every page.
- [x] **Media** — BBC SMP replaced with plain `<audio>`/`<video>`; uploads
      stored outside the web root and served by X-Accel-Redirect (real Range
      support); podcast pages kept and the RSS feed **built**, since upstream
      only redirected to BBC's feed host.
- [x] **Admin core** — deny-by-default auth (hand-written: `symfony/security`,
      `form`, `validator` are all absent and composer cannot reach GitHub);
      the denormalisation service and `admin:rebuild-denormalised`; CRUD over
      the catalogue; pid generation.
- [x] **Editorial** — block storage (documents, row groups, typed blocks);
      DB-backed services behind the existing `app.isite.*` seam, so no
      controller, presenter or template changed; draft/publish on the
      interface's existing preview flag; a hand-written allow-list HTML
      sanitiser applied on the way in *and* out.
- [x] **WYSIWYG rework** — one ProseMirror document whose node types are the
      block types; the editing surface became the real page; structural
      identity proved across every surface.
- [x] **Content** — the BBC-derived catalogue replaced; `MetaContext`'s
      `'BBC - '` title fallback and its 53 BBC Facebook page IDs removed;
      three hardcoded BBC channel lists deleted, one of which had been
      silently hiding the TV channel switcher on every schedule page.
- [x] **Programme editing** — promotions created and edited from the programme
      page; search-first picker backend for ten jobs; in-context episode
      creation; the tree browser; the `ImagePresenter` `.jpg` hardcode fixed.
- [x] **Finish the admin** — searchable pickers on 15 form fields (degrading
      to a working `<select>` with JS off, and tested that way); a real series
      page replacing the upstream "It Lives!" placeholder; credits, membership
      and re-parenting panels; native drag-and-drop *with the arrows kept*,
      because drag alone is unreachable by keyboard and touch.


Landed, not yet seen in a browser
---------------------------------

The seed-stripping wave. Verified mechanically; nobody has looked at it.

- [x] **Seed stripped** — `app:seed:catalogue` gives three channels (TV, Radio,
      Podcast) and **no programmes**. `--demo` adds the minimum the styleguide
      and the verification scripts need. Sample images gone; two generated
      media files remain (a tone and a blank slate).
- [x] **Styleguide degrades** — all 20 pages return 200 on an empty catalogue;
      7 used to 500. This also fixed the `cta/insitu` 500 that had been
      documented as permanent, and a latent 500 on an unknown
      `?branding_context`.
- [x] **Empty catalogue works** — every public and admin page, every picker,
      the tree with no nodes, the denormalisation check.
- [x] **First-run creation proven** — brand, then episode in context, both
      public, counters refreshed, test content removed afterwards.
- [x] **Podcast root redirects** to the downloads page (302, configurable).
      The editing surface *follows* in-site redirects, so editing still works.
- [x] **Episodes and Podcast views combined** — one nav entry, one URL.
- [x] **Recommender blocks removed.** Both programme footers now render
      nothing: every block in them pointed at a deliberately-404ing route.
      This was also the "nav rendering in boxes at the bottom right" — it was
      never a misplaced nav, it was a footer made of dead links.
- [x] **Select services** setup task, and the homepage lists only enabled
      channels — one flag, consulted by homepage and schedules alike.
- [x] **Per-service A-Z page**, defined by master brand not broadcasts, so it
      works for a podcast. "Has a schedule" decided in one method.
- [x] **Podcast schedule suppression** — no schedule affordance anywhere on a
      podcast-only install.
- [x] **Default channel resolver**, guaranteeing `streamable_in_playspace`.
- [x] **Homepage** rewritten as master-brand cards with the restored banner
      (accent background, centred, ink set in the same rule).
- [x] **Admin navbar alignment** — a *different* bug from the first report,
      plus `local/bin/admin-band-align.sh`, proven to catch it.
- [x] Maintenance page unlinked and simplified; footer nav removed;
      `brand_tagline` renders nothing when unset; duplicate podcast title,
      self-referential "belongs to" box and broken-image glyph all fixed.

Landed last wave, not yet seen in a browser
-------------------------------------------

- [x] **The podcast quick-add button.** "Add a podcast episode", the primary
      action on `/admin` and `/admin/programmes`. Title, audio file,
      description; it makes the show (brand + `is_podcastable` + `podcast`
      row) if there is none, takes the channel from `DefaultChannel`, creates
      the episode, then the Version in its own flush, attaches the file
      through `MediaUploader::attachToVersion()` (which sets every flag
      itself), refreshes the denormalisation, clears `cache.programmes`, and
      lands on a page whose subject is the feed URL.
      `App\Admin\Catalogue\PodcastQuickAdd` + `PodcastController`. Walked
      from an empty catalogue: the episode plays, is on the downloads page,
      and is in the feed with a valid `<enclosure url length type>`.
- [x] **A blank article could not be given a row or a block.**
      `templates/articles/show.html.twig` wrote the
      `data-edit-region="body"` element — the thing the editor mounts on —
      only when the article already had rows, so a page just created had no
      editor and both buttons were disabled. With no pages in the seed that
      is *every* page anybody makes. The wrapper is unconditional now, as the
      profile template's already was and says why.
      `local/bin/wysiwyg-blank-page.sh` is the check and it fails on the old
      template; six tests in `tests/js/document-model.test.js` cover the
      model's half (insert at position 0, article needs a row first, profile
      does not, and an article emptied by deletion).
- [x] **The seed command clears `cache.programmes`** (step 6), through the
      same `ProgrammeCacheReset` every editing write uses.
- [x] **`document-round-trip.sh` finds the documents** instead of carrying the
      literal list `1 2 3 4` while `--demo` seeds five.

Landed this wave, not yet seen in a browser
------------------------------------------

- [x] **`/admin/programmes` is a drill-down, and `/admin/programmes/{id}`
      opens the page.** One level at a time (`?inside=<id>`) with a breadcrumb
      back up, search kept as the other way in and deliberately NOT scoped to
      the level you are standing on. `CatalogueQueries::level()` is paged and
      carries the denormalised counters, which is what makes it a sibling of
      `childrenOf()` rather than a caller of it; `ancestorsOf()` reads the
      trail out of `ancestry` in one query.
      `/admin/programmes/{id}` -> `ProgrammeController::open()` resolves the
      **id** to the **pid** and redirects to the editing surface, which is
      where that knowledge belongs; a podcastable brand lands on its downloads
      surface in two hops because `WysiwygController` follows the redirect.
      A kind with no surface yet (clip, collection, season), an unroutable
      pid, or a row that has gone fall back to the form instead of 404ing.
      The form moved to `/admin/programmes/{id}/settings`
      (`admin_programme_settings`) behind "All settings", which had to be
      repointed or the button would have looped back onto its own page.
      A gallery's and a collection's contents are `membership`, not children,
      so the list offers "Contents" for those and "Inside" for everything
      else - drilling into a collection by `parent_id` would otherwise show
      nothing while its page lists twelve things.
      `tests/Admin/Wysiwyg/SurfaceRegistryTest.php` proves the "this kind has
      a page" claim against the templates themselves (9 tests), and fails if
      a type is claimed before its template is marked up **or** marked up and
      not claimed. PHPUnit is therefore **2750 / 8400** now, same 1 error and
      1 failure.

- [x] **The root programme page's description and picture.** One panel
      ("Description and picture"), because they are one part of the page.
      `edit_region('facts')` on the availability panel's OUTER box in
      `programme_info.html.twig` and on the no-map wrapper in
      `tlec.html.twig` - both render unconditionally, which matters because a
      brand with no episodes has no map at all
      (`MapPresenter::showMap()` is `getAggregatedEpisodesCount() or
      hasComingSoon()`), so without the second one a brand just created could
      not be given a picture.
      The description is a PANEL and not an inline field on purpose: over its
      length limit `DsShared\Utilities\Synopsis` renders the short synopsis
      AND the long one behind a "Show more" toggle, so the text on the page is
      two texts and some furniture and `contenteditable` over it would save
      the furniture. The stored value comes from
      `/admin/api/catalogue/programme/{id}`, which gained `description`,
      `picture` and `inheritsPicture`; both writes go through the existing
      `/admin/api/edit/field`, which already accepted `longSynopsis` and
      `image`. The picture reuses the existing `for=picture` picker.
      `regions.js` gained `opener()` beside `container()`: a region holding
      exactly one description and one picture has nothing to count and no
      "nothing here yet" state.
      Proved on a brand created with nothing on it - the facts region, the
      synopsis field, the name and a promotions region with count 0 are all
      there, and both writes round-trip.
- [x] **The navigation is already editable from the programme page** and
      correctly scoped (`programmePid` is the tleo's on a brand, its series
      and its episodes alike). What was NOT done is an affordance on the strip
      itself, and there is a reason to write down: the `<ul class="br-nav
      br-nav--programme">` comes from `App\Branding\SiteChrome`, whose markup
      is CACHED - which is why `BrandingPlaceholderResolver` substitutes into
      it per request. A server-rendered editing attribute there would be
      cached and served to readers, and wrapping the items in a new element
      would break structural identity. It has to be client-side, the same
      constraint as the floating admin button.

Next
----

- [ ] Make the nav strip itself clickable, client-side (see above).
- [ ] `podcast.html.twig`'s inline description field wraps
      `ds_shared('synopsis', entity.synopses, 300)`, so a podcast description
      over 300 characters is editable in place and would save the "Show more"
      toggle's text with it. Same bug the facts panel exists to avoid; not
      reached by this wave.
- [ ] Profile key facts panel.
- [ ] Collection and season pages (still "It Lives!").
- [ ] "On iPlayer" → "On Demand" across `translations/programmes/*.po`.
- [ ] Live channel URLs; featured items linking to external URLs; the floating
      admin edit button on public pages.
- [ ] A quick-added episode has no duration, so its feed item has no
      `<itunes:duration>`. There is no media probe in this application.

Unexplained, worth watching
---------------------------

- [ ] `seeds/media/sample-video-slate.mp4` vanished from the working tree
      mid-run and had to be regenerated. `seeds/` was untracked at the time;
      it is committed now.
- [x] **The `document-round-trip.sh` failure on document 1 was never flaky.**
      It is deterministic immediately after a re-seed and never again. The
      seed wrote `position` PER COLUMN (0,1,2,3 / 0,1 / 0,1 / 0,1) while the
      editor's `documentToApi()` numbers blocks ACROSS THE DOCUMENT (0–9), so
      the first round trip rewrote them and the check — which compares every
      stored field including `position` — saw before ≠ after. From the second
      run on, the stored data was already the editor's and agreed with itself.
      Nothing ever rendered differently: blocks are grouped by row and slot
      before being ordered. `EditorialSeeder` now uses one counter in the
      editor's traversal order, and the round trip passes straight after a
      re-seed.

Backlog
-------

- [ ] Segments have no panel and no page.
- [ ] Versions, broadcasts and media are still form-only.
- [ ] A featured item's dates, weighting and long synopses are form-only (by
      design — not things you reach for while looking at a page).
- [ ] The clip field on a content block has no picker: it stores a **pid**
      while every picker job answers with row **ids**.
- [ ] `/programmes/styleguide/ds2013/utilities/cta/insitu` returns 500 and
      always has: it needs one pid to be a ProgrammeItem while another
      controller needs the same pid to be a container. Only one can hold.
- [ ] **Nothing has been committed.** Eleven waves sit in the working tree.
- [ ] **No browser has ever rendered any of this.** Every visual fault so far
      was caught by the user, by eye.


Constraints and traps
---------------------

Learned expensively. Ignore at your own cost.

* **Assets are revved-only.** `yarn run gulp-ci`, never `yarn run gulp` — the
  dev build does not delete the manifest, so prod resolves names whose files
  are gone and every stylesheet 404s while pages still return 200. Eight
  agents have lost time to this.
* **Composer cannot authenticate to github.com** from the container, so assume
  no new PHP dependency. Never hand-edit `composer.lock`. `yarn` works.
* **Three pinned dependencies must not move**: `programmes-pages-service`
  (`dev-master#ab59921c`), `doctrine-extensions`
  (`dev-fix-add-cast-to-string#b814c1d4 as 2.4.137` — the PHP 7.4 tree fix),
  `twig/twig ^2.11`.
* **Pids** are ≥8 lower-case alphanumerics with **no vowels**, generated by
  `PidGenerator::generate('core_entity')` — which takes a *table*, not a type.
  `nid`/`sid`/`mid` match `^[0-9a-z_]+$`: underscores, never hyphens (a hyphen
  saves fine and then 500s `/schedules`).
* **Every identifier is a value object** — `Pid`, `Nid`, `Sid`, `Mid`,
  `PartialDate`. One wave lost time to a card that rendered, looked marked up
  and could not be selected, because a `Pid` was silently skipped as
  non-scalar.
* **Flush ordering**: a Version cannot be in the same flush as its
  ProgrammeItem (`version.programme_item_id` is NOT NULL and Doctrine orders
  inserts as it pleases). `collapsed_broadcast` stores broadcast *ids*, so
  broadcasts must be flushed before collapsing.
* **Denormalisation**: `AdminController::save()` is the only thing that
  flushes, and it refreshes after. Call `Denormaliser::refresh()` *after* the
  flush; on a delete, pass the **former parent's** id.
* **`setPosition()` is on `Programme`, not `CoreEntity`**, so a `Group`
  (gallery, collection) cannot be reordered among children.
* **The playspace gate**: `Episode::hasPlayableDestination()` refuses an
  *audio* episode whose master brand lacks `streamable_in_playspace`, with no
  visible explanation. Cost one wave an hour.
* **A missing gel icon name is a hard 500**, not a blank space. Validate
  against `assets/gelicons/`.
* **JSON sends ids as strings.** An int-only coercion once dropped *every*
  relationship on *every* form with no error anywhere.
* **CSRF on JSON endpoints must be checked by the controller** — the form
  layer cannot do it. `curl -u` cannot test a mutation (CSRF is
  session-based), so use `local/bin/admin-api.sh`.
* **Never clear `var/cache` while phpunit runs** — ~120 phantom errors.
* `bin/console list` and `vendor/bin/phpcs` are both broken, pre-existing.
  `phpstan --level 2 src/Admin` is clean and must stay clean.


Verification
------------

Run these; they are cheap and they have each caught real faults.

    local/bin/wysiwyg-structural-identity.sh    editing markup == published markup
    local/bin/document-round-trip.sh            documents survive edit and save
    local/bin/wysiwyg-css-scope.sh              editing CSS cannot touch the page
    local/bin/wysiwyg-blank-page.sh             a page with nothing on it can
                                                still be edited
    local/bin/admin-band-align.sh               the admin bands line up
    node tests/js/document-model.test.js        the editor's document model
    node tests/js/form-picker.test.js           the picker degrades without JS
    docker-compose exec php vendor/bin/phpunit --no-coverage

The structural-identity script fetches each public page **twice** first and
requires those to match under the same normalisation. That control is the
reason the result means anything, and it has now caught four separate sources
of per-request nonces that would otherwise have produced false passes.

PHPUnit baseline: **2750 tests, 8400 assertions, 1 error, 1 failure.** (It was
2741 / 8383 until `tests/Admin/Wysiwyg/SurfaceRegistryTest.php` added nine.) The
error and the failure are consequences of two unavailable private BBC packages
and are expected. If the count moves, say why. The node suites are
**25 of 25** (document model) and **22 of 22** (form picker).
