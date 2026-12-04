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


In flight
---------

One wave, currently running. Nothing here is verified until it reports.

- [ ] **Strip the seed** to one TV channel called "TV" and one radio channel
      called "Radio", with **no programmes** and no sample media. A `--demo`
      flag seeds the minimum the styleguide's hardcoded pid contract and the
      verification scripts need.
- [ ] **Everything works with an empty catalogue** — public pages, admin, the
      tree, pickers with no results, the denormalisation check.
- [ ] **Podcast-first first run** — a prominent "Add a podcast episode" on
      `/admin` and `/admin/programmes` that creates show, master brand,
      episode, version and audio in the right order, then shows the feed URL.
      A shortcut *through* the existing services, never a parallel path.
- [ ] **A default channel** so a podcaster is never asked one. Must carry
      `streamable_in_playspace` or audio silently will not play.
- [ ] **Admin navbar alignment** — the band is full-bleed but its contents
      must share the same container as the masthead and the page. Reported
      twice; add a cheap mechanical check that the admin's bands agree.
- [ ] **"On iPlayer" → "On Demand"** — the strings are ours, in
      `translations/programmes/*.po` across 11 locales. English done properly;
      other locales neutralised rather than mistranslated.
- [ ] **Remove the recommender blocks** — dead UI; RecEng is already inert.
- [ ] **`/admin/programmes` becomes a drill-down** — root programmes, click
      into series, click into episodes, with breadcrumbs. Search stays as a
      way in. The list finds things; it does not edit them.
- [ ] **`/admin/programmes/{id}` opens the WYSIWYG** for that programme's page
      (note: admin screens are keyed by id, editing surfaces by pid). The form
      moves behind "All settings".
- [ ] **Edit description, image, title, navbar and featured** from the root
      programme page. Title and featured already work; description only works
      on a brand with no map; image does not work at all.
- [ ] **Profile key facts** editable in the editor.
- [ ] **Collection and season pages** — still the "It Lives!" placeholder.
      Designated droppable.
- [ ] **Live channel links point at any URL** — replace the hardcoded BBC
      service map with a per-channel URL so "Watch Live" can go to YouTube.
      Droppable.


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
    node tests/js/document-model.test.js        the editor's document model
    node tests/js/form-picker.test.js           the picker degrades without JS
    docker-compose exec php vendor/bin/phpunit --no-coverage

The structural-identity script fetches each public page **twice** first and
requires those to match under the same normalisation. That control is the
reason the result means anything, and it has now caught four separate sources
of per-request nonces that would otherwise have produced false passes.

PHPUnit baseline: **2741 tests, 8385 assertions, 1 error, 1 failure.** The
error and the failure are consequences of two unavailable private BBC packages
and are expected. If the count moves, say why.
