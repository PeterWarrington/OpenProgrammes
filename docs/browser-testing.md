Browser testing
===============

**Built.** `local/bin/browser.sh`, six journeys, ~175 checks, and it found six
faults in its first day - including one that had broken every author's first
keystroke - including one that had broken the JavaScript on
every public page and one that made the site render desktop-width on a phone.
What the journeys are and how to run them is in `local/README.md`; this file is
why they exist and what they are for.

It closes the largest gap in how this project has been verified: **no agent
had ever had a browser.** Every wave ended with "observed versus inferred",
and every visual fault up to this one — the
container bleed, the dark-on-dark pull quote, the tall empty block boxes, the
unselectable picture, the misaligned admin nav — was caught by the user, by
eye, after the fact.

The mechanical checks in `local/bin/` are good and have caught real bugs the
eye would not (four separate per-request nonce sources, a stylesheet that could
reach page layout, an editing surface drifting from the published page). But
they all stop at the served markup. They cannot see whether React mounts,
whether a click handler fires, or whether a thing is where it looks like it is.

What it answers
---------------

The questions that keep ending up in the "inferred" column:

* Does the editor **mount**, and does clicking "Add a row" on a blank article
  actually add one? The last wave proved the mount point exists, the model
  inserts at 0, and the payload round-trips — the click is the one link only a
  browser can close.
* Does anything throw in the **console** on page load? (Answered, on every
  page the journeys reach, and the answer was yes.)
* Does the layout hold at **phone width**, where nobody had ever looked?
  (Answered, and the answer was no.)
* Does an **action** - create, rename, delete - do what the next screen says it
  did? (Answered for a brand and for a podcast episode.)
* And simply: **what does it look like?** A screenshot the user can glance at
  is worth more than a paragraph describing markup.

Still inferred, and worth a journey next:

* **Drag-and-drop**: the arrows are driven, the drag is not. `dragorder.js` is
  asserted at the model level in `tests/js/` and nothing has ever dragged.
* **A picture**: no journey uploads one into a block or sets a programme's
  image, so the picture library is exercised only by the podcast upload.
* **Two people at once**: nothing here opens the same page twice.

Shape, as built
---------------

* **Puppeteer, host-side**, driving `http://localhost:8000`. The stack is in
  Docker but the port is published, so the harness does not live in the
  container. It brings its own Chrome (~600MB in `~/.cache/puppeteer`, not in
  the repository).
* **One journey per file in `local/browser/`**, over a shared `harness.mjs`,
  run through `local/bin/browser.sh` so an agent runs them the way it runs the
  other checks: OK/FAIL lines, a closing sentence, and a non-zero exit.
* **Screenshots into `local/browser/screenshots`**, gitignored, numbered in the
  order they were taken.
* **Console errors and page exceptions are failures**, attributed to the step
  that caused them rather than collected at the end.
* **A failed subresource is a failure; a failed image is a note.** The seed
  ships programmes with no picture, which is a legitimate state of the
  catalogue. A missing stylesheet is not, and the message says what it usually
  means: a stale `rev-manifest.json`.
* **Each journey puts the catalogue back.** The two that create things delete
  them again, through the admin, in a `finally`.

The journeys
------------

1. **`podcast`** — the headline one. The dashboard button, the one form with a
   real file upload, then every link the confirmation screen promises: the
   episode's page (and whether the browser can actually read the audio's
   metadata), the downloads page, and the feed, down to asking its
   `<enclosure>` for a byte range the way a podcast client does.
2. **`article`** — author a page that starts with nothing on it: mount, "Add a
   row", a text block from the palette, type, save, reload, and the words are
   still there.
3. **`admin`** — crawl every Admin screen from the dashboard, two per shape, and
   require each to be a 200 that throws nothing; then make a brand, find it in
   the drill-down, open its page, rename it on the settings form, delete it,
   and check it is gone.
4. **`tour`** — the public site, discovering where to go rather than holding a
   list of pids, with screenshots at desktop and phone width.

What a browser found that nothing else had
------------------------------------------

In the first hour, which is the argument for having done it:

* **Every public page's JavaScript was dead.** jQuery registers itself with a
  named `define("jquery", ...)`, so pointing the id `jquery-1.9` at the file
  left that id undefined, every r.js bundle got `undefined` as its first
  dependency, and `rv-bootstrap` threw on the first `$(...)`: no lazy-loading
  and no link tracking anywhere. `istats-1` and `bump-3` had the same fault.
  Every page was a 200 with the right script tags throughout.
* **No `<meta name="viewport">` on the public site.** Phones laid every page
  out in an imaginary 980px window and zoomed out, so no GEL media query ever
  answered "phone". It arrived inside the external page-furniture bundle
  upstream and went with it; Admin had always had one.
* **Deleting an episode was a 500.** `version.programme_item_id` is the one
  foreign key into `core_entity` that is `ON DELETE RESTRICT`, and every
  podcast episode has a version - so the one entity a podcaster creates was
  the one they could not remove.
* **The inspector panel covered the editor's own Save button** whenever the bar
  wrapped to two rows, because the panel's `bottom` was the one-row constant.
* **The first submit button on an Admin screen is Sign out**, which is a trap
  for anything driving the page by selector rather than by field.
* **The editor put your first keystroke in the side column.** The `<br>` that
  gives an empty ProseMirror block a line box was hidden by this project's own
  CSS, so a new block had no height and no caret position and the browser put
  the character at the end of the editable. The document model was right the
  whole time, which is why nothing else could see it.

Caveats designed around
-----------------------

* The **first request after a cache clear** can be slow or fail while the
  container compiles; warm before asserting.
* **Assets are revved-only.** A stale `rev-manifest.json` makes stylesheets
  404 while pages still return 200, which in a browser looks like a design
  catastrophe rather than a build problem. Have the harness say so plainly.
* Do not create or delete catalogue rows while
  `wysiwyg-structural-identity.sh` is running — it compares two control
  fetches and a change between them reads as a difference.
