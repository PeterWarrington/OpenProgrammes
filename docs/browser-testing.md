Browser testing
===============

Planned, not built. Written down because it closes the largest gap in how this
project has been verified: **no agent has ever had a browser.** Every wave has
ended with "observed versus inferred", and every visual fault so far — the
container bleed, the dark-on-dark pull quote, the tall empty block boxes, the
unselectable picture, the misaligned admin nav — was caught by the user, by
eye, after the fact.

The mechanical checks in `local/bin/` are good and have caught real bugs the
eye would not (four separate per-request nonce sources, a stylesheet that could
reach page layout, an editing surface drifting from the published page). But
they all stop at the served markup. They cannot see whether React mounts,
whether a click handler fires, or whether a thing is where it looks like it is.

What it needs to answer
-----------------------

The questions that keep ending up in the "inferred" column:

* Does the editor **mount**, and does clicking "Add a row" on a blank article
  actually add one? The last wave proved the mount point exists, the model
  inserts at 0, and the payload round-trips — the click is the one link only a
  browser can close.
* Do the **inspector panels** open, and do the pickers search from real typing?
* Does **drag-and-drop** reorder, and does the drop indicator land where it
  should?
* Does anything throw in the **console** on page load?
* Does the layout hold at phone width, where nobody has ever looked?
* And simply: **what does it look like?** A screenshot the user can glance at
  is worth more than a paragraph describing markup.

Shape
-----

* **Playwright or Puppeteer, host-side**, driving `http://localhost:8000`. The
  stack is in Docker but the port is published, so the harness does not need to
  live in the container. `yarn add -D` plus a browser download; note Playwright
  fetches its own Chromium (~100MB+), so check disk before committing to it.
* **A script per journey in `local/bin/`**, consistent with the existing
  checks, each printing OK/FAIL and exiting non-zero — so an agent can run them
  the same way it runs the others, and so they can gate a wave.
* **Screenshots into a gitignored directory**, named per journey and step, for
  a human to flick through. This is the part that makes it worth doing: it
  turns "nobody has seen it" into "look at these eight images".
* **Console errors are failures.** Collect them per page; a 200 with a thrown
  exception in the console is exactly the class of bug the server-side checks
  cannot see.

Journeys worth covering first
-----------------------------

In the order they would have caught real bugs in this project:

1. **Publish a podcast episode** — the headline journey, from the button to a
   feed URL.
2. **Author a blank article** — add a row, type, add a block to each column,
   save, reload.
3. **Edit a programme in place** — title, description, picture, a featured
   item.
4. **Browse the public site** — home, a programme, a schedule, an A-Z, a
   podcast, with screenshots at desktop and phone width.
5. **The admin navigation** — drill in, open a page, come back.

Caveats to design around
------------------------

* The **first request after a cache clear** can be slow or fail while the
  container compiles; warm before asserting.
* **Assets are revved-only.** A stale `rev-manifest.json` makes stylesheets
  404 while pages still return 200, which in a browser looks like a design
  catastrophe rather than a build problem. Have the harness say so plainly.
* Do not create or delete catalogue rows while
  `wysiwyg-structural-identity.sh` is running — it compares two control
  fetches and a change between them reads as a difference.
