Running OpenProgrammes locally
==============================

This directory holds the local runtime: the application image, the nginx and
php-fpm configuration it is built from, and a few helper scripts. The stack is
driven by `docker-compose.yml` in the project root.

It is shaped like a deployment rather than like a dev box - nginx in front of
php-fpm, `APP_ENV=prod`, revved static assets, logs on stderr - so that what
you see locally is what the application actually does. `APP_ENV=dev` is still
one environment variable away when you need the profiler.

Compatibility with the upstream BBC deployment is explicitly **not** a goal any
more. Where the two differ, this file says why.

What the stack is
-----------------

| container   | what it is                                          | port |
|-------------|-----------------------------------------------------|------|
| `progs-web` | nginx 1.27, serves `web/`, front controller only    | 8000 |
| `progs-php` | php-fpm 7.4 + the CLI tooling, built from this dir  | -    |
| `progs-db`  | MariaDB 10.5, volume `progs-dbdata`                 | 3306 |

PHP 7.4 is the newest runtime this Symfony 3.4 app supports (it predates PHP 8)
and is not available from Homebrew on macOS, which is why everything runs in a
container. The php image carries intl, redis, apcu, pdo_mysql and zip, plus
Composer 2.2 - the same image serves web requests, `bin/console`, composer and
phpunit, so the CLI and the web can never disagree about extensions.

There is no Redis and no object store. See "Caching" below.

### `docker-compose`, not `docker compose`

Compose is installed as the standalone binary at
`/opt/homebrew/bin/docker-compose`. The `docker compose` *subcommand* form does
not work on this machine: the Homebrew docker CLI ships no `cli-plugins`
directory. To get the subcommand form, add to `~/.docker/config.json`:

    { "cliPluginsExtraDirs": ["/opt/homebrew/lib/docker/cli-plugins"] }

Every command below uses the standalone form, which works either way.

One-time setup
--------------

    brew install colima docker docker-compose
    colima start --cpu 4 --memory 6 --disk 30

    cp config/parameters.yaml.dist config/parameters.yaml

    # GEL icons, normally supplied by a private composer package.
    # Sourced from https://www.bbc.co.uk/gel/features/iconography-legacy,
    # which licenses them for free use and modification.
    python3 local/make-gelicons.py

    # Static assets. Prod resolves every asset through
    # web/assets/rev-manifest.json, which only the *dist* build writes - so
    # `gulp-ci`, not `gulp`. Needs Node + yarn on the host.
    yarn install && yarn run gulp-ci

    docker-compose up -d --build

    # Dependencies, schema, data
    docker-compose exec php composer install --no-plugins --no-scripts --no-interaction
    docker-compose exec -u www-data php bin/console doctrine:migrations:migrate

    # The example catalogue: channels, programmes, schedules, a podcast, a
    # feature, four profiles and playable sample media. PURGES FIRST, and
    # rebuilds the denormalised columns itself - there is no second step. See
    # "Seed data" below.
    docker-compose exec -u www-data php bin/console app:seed:catalogue --force

    # The admin account. There is deliberately no default password, so /admin
    # answers 503 until this is set. See "Admin" below.
    docker-compose exec -u www-data php bin/console admin:password
    #   ...then paste the line it prints into config/parameters.yaml

Then http://localhost:8000/programmes, and http://localhost:8000/admin to
publish.

Running the stack
-----------------

    docker-compose up -d              # start (add --build after a Dockerfile change)
    docker-compose ps                 # state
    docker-compose logs -f php        # the application log (see "Logging")
    docker-compose down               # stop; keeps the database volume

`docker-compose down` leaves `progs-dbdata` alone, so the data survives. Only
`docker-compose down -v` destroys it.

To run with the profiler and recompilation on every request:

    APP_ENV=dev docker-compose up -d

Nothing else changes: the same containers, the same database. `APP_ENV` is
passed to php-fpm and substituted into the nginx config at container start, so
it has to be set when the containers are *created* - `docker-compose up -d`
after changing it, not `restart`. The static assets have to be rebuilt for the
environment you are switching to; see "Assets".

### Console, composer and tests

`./dev-local/php`, the old one-off-container wrapper, is gone. Use the running
stack:

    # Console: as www-data, which is the user php-fpm runs as. Running console
    # commands as root leaves root-owned files in var/cache that php-fpm then
    # cannot write, which surfaces as 500s on every request. (If that happens,
    # `docker-compose restart php` - the entrypoint fixes the ownership.)
    docker-compose exec -u www-data php bin/console cache:clear --env=prod

    # Composer: as root, because it writes to vendor/ and composer.lock.
    # Always --no-plugins --no-scripts; see "Composer, always" below.
    docker-compose exec php composer <cmd> --no-plugins --no-scripts --no-interaction

    # Tests: as root. They run against SQLite and need no database.
    docker-compose exec php vendor/bin/phpunit --no-coverage

Configuration per environment
-----------------------------

Symfony loads `config/services_<env>.yaml` only for the environment it is
running, which used to be a trap here: the no-op external API clients lived in
`config/services_dev.yaml`, so switching to `APP_ENV=prod` made the application
instantiate the real BBC clients and die.

They now live in `config/services.yaml`, which is loaded in every environment.
Every `app.*.class` parameter in the "External Apis" block there names a
`...StubService` or `...FakeService`, and those are the permanent wiring, not a
dev convenience - the services they replace sit behind BBC-internal or
certificate-protected endpoints that this application has no route to. Each one
answers like a service with nothing to say, so the pages that would render them
come out without those panels rather than 500ing.

The same reasoning retired the Guzzle client certificate. `config/packages/
csa_guzzle.yaml` no longer points `cert`/`ssl_key` at a BBC PEM, and the image
no longer generates a self-signed stand-in to satisfy it.

`config/services_dev.yaml` keeps only what is genuinely dev-only: metrics go to
the log instead of being discarded, and the cosmos dials file is read from the
repository root.

Two things in the default config are still *deployment* config with no local
equivalent, and both degrade silently rather than failing:

* `app.cosmos.dials.path` points at `/etc/cosmos-dials/dials.json`, which does
  not exist. `App\Cosmos\Dials` treats a missing file as "no dials set".
* `app.metric_backend.class` defaults to `NullMetricBackend`. The upstream
  default, `CloudWatchMetricBackend`, calls PutMetricData from
  `kernel.terminate` on every request; with no AWS credentials each request
  would pay the SDK's credential-provider timeouts and then throw out of
  `terminate()`.

Assets
------

Prod reads `web/assets/rev-manifest.json` and will not resolve an asset that is
not in it. `yarn run gulp-ci` (gulp `distribution`) fingerprints every built
file, **deletes the unrevved original** and writes the manifest;
`yarn run gulp` does neither. So:

* prod needs `yarn run gulp-ci`;
* `yarn run gulp` / `yarn run watch` are for `APP_ENV=dev` only.

**The two builds are mutually exclusive, and switching environments means
rebuilding.** Dev asks for `css/dsAmen.css`, which the dist build deleted; prod
asks for the manifest, which the dev build never writes. Worse, the dev build's
cleanup does not remove `rev-manifest.json`, so going dev -> prod without
rebuilding leaves prod resolving names whose files are gone - every stylesheet
404s while the pages themselves still return 200. So:

    yarn run gulp     && APP_ENV=dev docker-compose up -d    # dev
    yarn run gulp-ci  && docker-compose up -d                # back to prod

nginx serves `/assets/` directly with `Cache-Control: public,
max-age=31536000, immutable`, which is safe precisely because the filename
changes whenever the content does. Source maps are not served.

Third-party libraries the page used to pull off a CDN are vendored into the
build from `node_modules` by `gulp js` - currently RequireJS and jQuery. They
go into `web/assets/js/` and through the manifest like everything else, so they
are referenced by their revved names. See "Branding and theme" for what else
used to be fetched from elsewhere.

Branding and theme
------------------

The site's visual identity is served locally, from two places: a single Sass
partial that defines every colour, and a PHP provider that emits the CSS and
the page chrome.

**The palette.** `src/Branding/Css/_palette.scss` is the single source of
truth. Fork the theme by editing that file and nothing else. It is reached two
ways: at runtime through CSS custom properties (`var(--theme-accent)`), which
is what component CSS should use, and at build time through `$theme-*` Sass
variables, which is only needed where a colour has to be *computed* (`rgba()`
tints, `mix()`) because custom properties cannot be fed to Sass colour
functions. `App\Branding\Theme\PaletteReader` parses the `$theme-<name>:`
declarations back out of the partial so `Branding::getColours()` and the
`<meta name="theme-color">` report the same colours without a second copy of
them existing. Keep those declarations one per line with literal values.

The design language is flat dark surfaces, one bright accent, hairline
keylines, the system font stack and normal-weight accent-coloured headings.
Separation is 1px rules and surface swaps - never elevation. No shadows, no
gradients, no border radius beyond code blocks (0.3rem) and avatars (100%), no
webfonts. `src/Branding/Css/_theme-base.scss` carries a blanket
`box-shadow: none` guard inside the page scopes for exactly that reason.

GEL typography is Reith Sans/Serif, which is BBC-proprietary and cannot ship.
The GEL *scale and vertical rhythm* in `src/Ds2013/Css/Core/Gel/` and the GEL
breakpoints in `src/DsAmen/Css/Core/_breakpoints.scss` are used as they are;
only the family is swapped for the system stack. The `b-reith-sans-font` class
the templates set on `<html>` is bound to the system stack so it cannot pull a
font, and the two component rules that named `ReithSans` explicitly now point
at `var(--theme-font-stack)`.

**The `br-*` classes.** 52 of them are referenced across `templates/` and
`src/` and none were defined anywhere in the repo: upstream they arrived as a
CSS payload from an external branding web service, and the vendor stub that
replaced it returned literal `<branding-head/>` placeholders. That is why the
site rendered unstyled. They are generated now, by a Sass loop over the four
palettes in `src/Branding/Css/_branding-classes.scss`, which also documents the
grammar:

    br-{palette}-{role}-on{context}{opacity}{--state}

    palette   page | secondary | subtle | highlight
    role      bg | text | link | linkhover      -> WHICH colour
    context   bg | text | border                -> WHICH css property
    opacity   (none) | 015 | 080                -> alpha on that colour
    state     (none) | --hover | --childhover
              | --beforeafter | --hover-beforeafter

The loop does not emit the full cartesian product - a tint only means something
as a background, `::before`/`::after` only ever carry a border colour - which
keeps it at ~270 rules rather than ~960, while still covering every combination
the templates compose.

The output is `assets/sass/branding.scss` -> `web/assets/css/branding.css`,
revved like any other stylesheet, and `App\Branding\SiteChrome` links it from
`Branding::getHead()`. A `<link>` rather than an inline `<style>`: inlining
~36KB of utility classes into every response is the worse trade.

**The chrome.** `App\Branding\SiteChrome` also builds the masthead
(`getBodyFirst()`) and the footer (`getBodyLast()`), from the brand parameters.
The masthead's lower strip (`.br-masthead__context`) carries the
`BRANDING_PLACEHOLDER_TITLE` and `_NAV` comments that
`App\Branding\BrandingPlaceholderResolver` substitutes per-request when the
page has a programme context; with no context they stay as comments, both
elements are then genuinely empty (`:empty` ignores comment nodes) and the
strip collapses.

A section that names itself takes that slot directly instead, so the
placeholders are not emitted at all - otherwise the resolver would have nothing
to replace and we would print a section title next to an empty nav. The map is
`SiteChrome::SECTION_TITLES`, keyed by route-name prefix; `schedules` is in it,
which is how every `/schedules*` page gets a "Schedules" title. Schedules pages
have a Service or Network context rather than a programme one, and the resolver
only resolves `CoreEntity` contexts.

The per-programme nav is one item per section of the programme that has
something in it: Home, Episodes, Clips, Galleries, Downloads. Availability
comes from the denormalised counters on the entity (and `isPodcastable()`) -
the chrome renders on every page and must not add queries to do it. When all
three counters read zero, which is what *unpopulated* data looks like rather
than what an empty programme looks like, it falls back to counting for real
through the pages service (cached); the fallback stops costing anything once
whatever writes the content maintains the counters. The example catalogue
writes none of them - `bin/console app:seed:catalogue` rebuilds them as its
last step, deliberately, so that the rebuild is tested on every seed - so the
fallback is no longer load-bearing on a seeded database. It stays for the case
it was written for: a catalogue imported by something that is neither Admin nor
the seed.

**Articles and Profiles are deliberately not in that nav.** The only way to ask
whether a programme has either is `IsiteService::getByProgramme()`, and the
services wired for both are fakes that do not override it - so asking would
fire an outbound request per page at an endpoint that no longer exists. The
editorial rebuild should add a cheap availability signal and then slot the two
items in alongside Galleries in
`BrandingPlaceholderResolver::availableSections()`.

**Orbit emits nothing.** There were two page-furniture services upstream:
orbit (the shared global masthead and footer) and branding (per-network colours
and the programme strip). `App\Branding\LocalOrbitClient` returns empty
strings for all three slots and *all* chrome lives in branding. Splitting a
masthead across two local providers buys nothing, and branding is already the
half the templates consult for colours, language and the placeholders. One
consequence matters: anything orbit used to smuggle in alongside its markup is
now branding's job - most importantly **RequireJS**, which every base template
configures immediately after the branding head and which was simply undefined
while orbit returned placeholder markup.

**The page container.** `b-g-p` came from the same external stylesheet and had
no definition here, which is why content ran edge to edge. `.br-page`, wrapped
around the main region by the base templates, is the single containment:
`var(--theme-measure)` (64rem) wide with gutters that step on the GEL
breakpoints, matching the masthead and footer so the chrome and the content
line up. `src/Branding/Css/_page-layout.scss` also gives the legacy
`b-g-p` / `b-g-m` / `g-f-l` / `g-o-l` classes the measure (but not the gutters,
since they nest inside `.br-page`).

**Icons.** `src/Branding/Css/_gel-icon.scss` aliases `.gelicon` onto
`.gel-icon` and defines `--small` (16px), `--medium` (32px), `--large` (64px),
`--text` (1em, on the baseline) and `.gel-icon-loading`, so all 447 icons in
`assets/gelicons` answer to that API. Pass the modifiers through the third
argument of the `gelicon()` Twig helper.

Uploaded media
--------------

Audio, video and images are **files this application stores and serves**. There
is no media player bundle, no playlist endpoint and no media selector: a
programme plays in a plain `<audio>` / `<video controls>` element on its own
page, and a podcast enclosure is a URL from this host.

### Where the files live

    config/services.yaml   app.media.storage_path      var/media (default)
                           app.media.x_accel_prefix    /_media
                           app.media.max_upload_bytes  2 GiB

The store is **outside `web/`** on purpose. Nothing serves it statically, so
every byte leaves through a controller that can authorise the request first.
Files are content-addressed - the stored name is the SHA-256 of the bytes - so
whoever uploads never chooses a byte of the path, an identical upload costs one
copy, and a URL's content can never change.

`var/media` is the default because the container entrypoint already makes
`var/` writable by the php-fpm user and `cache:clear` only touches
`var/cache`. Point `app.media.storage_path` at a mounted volume for a real
deployment.

### How a file is sent

`App\Media\MediaResponder` hands the file to nginx: the response carries
`X-Accel-Redirect: /_media/<stored path>` and an empty body, and the
`internal;` location in `local/nginx/default.conf.template` re-serves it.
`internal` means that location cannot be requested directly, so the controller
stays the only door - while nginx does ranged delivery, which is what makes
`<video>` seeking work (`206` + `Content-Range`) instead of streaming a 2 GB
file through php-fpm.

    curl -s -D- -o /dev/null -H 'Range: bytes=0-1023' http://localhost:8000/media/p4000010.mp4
    # HTTP/1.1 206 Partial Content ... Content-Range: bytes 0-1023/189846

With no web server in front - the test suite, `bin/console` - the handoff would
produce an empty body, so the responder falls back to a `BinaryFileResponse`,
which honours `Range` too. The choice is made per request from
`SERVER_SOFTWARE`, so neither environment has to be told which it is. Setting
`app.media.x_accel_prefix` to `''` forces the PHP path everywhere.

Three limits have to agree, and the smallest wins: `app.media.max_upload_bytes`
(the application's own, and the only one with a legible error message),
`client_max_body_size` in `local/nginx/default.conf.template`, and
`upload_max_filesize` / `post_max_size` in `local/php/app.ini`.

### The data model

One app-owned table, `media`, added by `migrations/Version20261109120000.php` -
every other table this app maps comes from the pinned vendor package and cannot
be extended. See `App\Media\Entity\Media`:

    kind              audio | video | image
    path              storage-relative, the content hash
    mime_type         the Content-Type served AND the <enclosure type>
    byte_size         the mandatory <enclosure length>
    duration          seconds, supplied by the uploader (there is no probe here)
    version_id        audio/video: the Version it plays for
    image_filename    images: the `{pid}.{ext}` the image is addressed by
    is_downloadable   offered as a podcast enclosure as well as streamed

Rows here are only half of it. Every pages-service read query selects on the
**denormalised flags** on `core_entity` and `version`
(`streamable`, `streamable_from/until`, `streamable_version_id`,
`downloadable_version_id`, `media_type`, `duration`,
`downloadable_media_sets`), and `App\Media\MediaUploader` maintains those in
the same call that stores the file. That is why `PodcastsService`,
`VersionsService` and `ProgrammesAggregationService` needed no changes at all.

### Seeding media

`bin/console app:seed:catalogue` does this for the whole example catalogue
already, from the synthesised files in `seeds/media` - see "Seed data" below.
To attach something of your own, use the same service the admin UI calls:

    docker-compose exec -u www-data php bin/console app:media:add \
        /tmp/video.mp4 --for-version=p4000010 --duration=12
    docker-compose exec -u www-data php bin/console app:media:add \
        /tmp/audio.mp3 --for-version=p4000020 --duration=30
    docker-compose exec -u www-data php bin/console app:media:add \
        /tmp/holding.jpg --for-image=p9000001

The seed names every version `p4` + the last six characters of its programme's
pid, so `p3000010`'s version is `p4000010` - which is what makes the lines
above typeable from an episode pid without looking anything up. `--help` lists
the availability and download options. Attaching audio makes the programme
streamable *and* downloadable, which is what puts it in the downloads page and
the podcast feed.

### Podcasts

`/programmes/{pid}/episodes/downloads` is the HTML page and
`/programmes/{pid}/episodes/downloads.rss` the feed, which **this application
generates** (`App\Controller\Podcast\PodcastRssController`) - the URL used to
301 to an external feed host. A programme with `is_podcastable` set gets the
**Downloads** item in the per-programme nav in the chrome
(`App\Branding\BrandingPlaceholderResolver`), and that same flag gates the
subscribe panel on the page, so the three never disagree. Both belong to the top-level programme and
redirect up to it from anywhere below. An episode whose downloadable version
has no uploaded file is left out of the feed: an item with no `<enclosure>` is
not a podcast episode. Channel title, author, link and copyright come from the
`brand_*` parameters.

### "Add a podcast episode": the whole journey as one action

The primary button on `/admin` and on `/admin/programmes`. Three fields - a
title, an audio file, a description - and everything else is worked out.
`App\Admin\Catalogue\PodcastQuickAdd` is the service;
`App\Admin\Controller\PodcastController` is the form and the two pages
around it.

It exists because the admin could not serve the simplest real user at all.
Creating an episode through the catalogue screens makes a row with **no
version**, and therefore no file, and an episode with no file is correctly
absent from the downloads page and from the feed. That is not five missing
features; it is one missing action. The parts were all there.

What one press does, in this order:

1. **the show**, if there is none: a `Brand` (not a Series - the feed belongs
   to the top-level programme and anything below one redirects up to it), with
   `is_podcastable` set AND a `podcast` row. Both: the flag puts Downloads in
   the programme nav and switches the feed route on, the row is where the
   feed's channel metadata comes from. **Flush 1**, because the episode's
   `position` is a query against a row that has to have an id.
2. **the channel**, from `App\Admin\Catalogue\DefaultChannel`. The
   podcaster is never asked. An existing show keeps its own master brand but
   it is still put through the resolver's `streamable_in_playspace` check -
   `masterBrandFor()` - because without that flag an *audio* episode silently
   refuses to play with nothing anywhere saying why.
3. **the episode**, at the next position under the show, with the description
   written into all three synopsis columns. **Flush 2**, on its own.
4. **the version**. **Flush 3**: `version.programme_item_id` is NOT NULL and
   Doctrine orders INSERTs within a flush as it pleases, so a Version can
   never share one with its ProgrammeItem.
5. **the file**, through `App\Media\MediaUploader::attachToVersion()` with
   `flush: true`. The uploader sets the streamable *and* downloadable flags
   for audio itself, on the Version and on the Episode, plus the media sets,
   the media type and the availability dates. **None of them is set by hand
   here**, and that is the whole reason the page and the feed agree.
6. **the counters**, `Denormaliser::refresh()`. The uploader cannot know about
   ancestors, and the show's `available_episodes_count` is what puts the
   Downloads section in its navigation.
7. **the read cache**, `ProgrammeCacheReset`. Without it the episode is in the
   feed and not on the page, or the reverse, for up to 120 seconds.

Then it lands on a page whose subject is **the feed address**, absolute, in a
selectable field: `/programmes/{pid}/episodes/downloads.rss`, on the show.
That is the one thing a podcaster needs out of a publishing system and cannot
work out, and handing it over is most of what makes this a podcast host rather
than a database with a form on it. Beside it are the three things worth
checking - the episode's page, the downloads page, the feed - and "Add another
episode".

**What it asks about the show:** nothing when there is exactly one podcastable
show (it says which one, rather than saying nothing); one text field for its
name when there is none, defaulted to `brand_name` and renameable in place
afterwards; and the ordinary picker when there is more than one, on a new
`podcast-show` job whose scope - podcastable brands and series - is decided in
`CatalogueApiController::search()` like every other. That select is
deliberately **not** pre-selected: defaulting to whichever show sorts first
would let somebody publish into the wrong feed by not reading the field.

**Video is refused by name**, before the uploader sees it. The uploader would
accept it and then correctly not mark it downloadable, and the result would be
an episode that is published, plays, and is silently missing from the feed -
which is the exact failure this screen exists to remove.

**Known gap:** nothing probes the audio for its duration (there is no media
probe in this application - `app:media:add` has the same `--duration` option
for the same reason), so a quick-added episode carries no duration and the
feed item has no `<itunes:duration>`. Everything else in the item is complete.
Set it on the version's own screen if it matters.

### Image recipes are not applied

`/images/ic/{recipe}/{filename}` parses the recipe and then serves the
**original** bytes for every recipe of a file. There is nothing to resample
with: this PHP has neither gd nor imagick. Every presenter emits
`srcset`/`sizes`, so a browser at least picks one size rather than several, but
a 3000px original is still sent to a 320px slot.

To add real resizing: install gd in `local/Dockerfile`, then derive a variant
per recipe into the media store next to the original and serve that, falling
back to the original when it cannot be produced. Nothing outside
`App\Controller\ImageController` and `App\Media\MediaStorage` changes, and
no URL changes.

Admin
-----

The publishing system, at **http://localhost:8000/admin**. One Symfony
application, not a second front controller: nginx exposes exactly one entry
point (`location = /index.php` is `internal`, anything else matching `\.php$`
returns 404), so Admin is routes in the same app. See `config/routes/0-admin.yaml`.

    src/Admin/            all of it
    templates/admin/      its templates
    src/Admin/Css/        its stylesheet partial (assets/sass/admin.scss is the entry point)

### Signing in

There is **one administrator**, and the password is a hash in
`config/parameters.yaml`:

    docker-compose exec -u www-data php bin/console admin:password

asks for a password without echo and prints the line to paste under
`parameters:`, next to `admin_username`.

There is **no default password**. An empty `admin_password_hash` means no
administrator has been configured, and then every `/admin` request answers 503
with an explanation - it does *not* mean Admin is open. A repository intended
for publication cannot ship working credentials.

Either a session (the form at `/admin/login`) or HTTP Basic against the same
credential works, the latter for scripting:

    curl -u admin:<password> http://localhost:8000/admin/programmes

### How the access control works, and why it is hand-written

There is **no Symfony security stack in this application**, and it cannot be
installed from here. `symfony/security-bundle`, `symfony/form` and
`symfony/validator` are all absent from `composer.json` and `vendor/` - this is
a component-based Symfony 3.4 install, not the monolith - and
`composer require` fails:

    [Composer\Downloader\TransportException]
      Could not authenticate against github.com

because `require` re-resolves the whole dependency set and two packages are
pinned to git commit refs on github.com (`bbc/programmes-pages-service`,
`bbc/doctrine-extensions`) that composer cannot reach without credentials it
does not have. Composer reverts `composer.json` and `composer.lock` itself;
hand-editing the lock file is not an option, because its `content-hash` is
correct and was computed by Composer.

So three things are hand-written, each about two hundred lines, each
deliberately small enough to delete when the bundle can be installed:

| what | where | replaces |
|------|-------|----------|
| the credential | `App\Admin\Security\AdminAuthenticator` | a UserProvider + encoder config |
| the firewall | `App\Admin\Security\AdminFirewallSubscriber` | `security.yaml` `access_control` |
| forms | `App\Admin\Form\{Form,Field}` | symfony/form + symfony/validator |

The firewall is **deny by default on the path prefix**, not a list of protected
pages: a new admin route is protected by existing. It runs on `kernel.request`
at priority 64, i.e. *before* the router, so a made-up path under `/admin` is
refused rather than 404ing - otherwise the status code is a directory listing
of the admin. A refusal is 403 with the login form for a browser, or 401 with
`WWW-Authenticate: Basic` for a request that sent credentials and got them
wrong. Every `/admin` response is also marked `private, no-store` and
`X-Robots-Tag: noindex`.

`config/packages/admin.yaml` enables the one piece of framework configuration
Admin needs - a session, for "you are signed in", the CSRF tokens and the
flash messages. The cookie is scoped to `/admin`, and nothing on a public page
touches the session, so the public site stays anonymous and cacheable.

### Pids are generated, never typed

A pid is at least eight lower-case alphanumerics **with no vowels** -
`[0-9b-df-hj-np-tv-z]{8,15}`, which is the requirement on every route in
`config/routes.yaml`. A pid with a vowel in it inserts perfectly happily and
then **cannot have a URL generated for it at all**, so the failure turns up on
every page about the thing rather than at the insert.

`App\Admin\Pid\PidGenerator` therefore makes every pid, and nobody is asked
to invent vowel-free strings. The admin lists tolerate a pid that does not
match - an imported catalogue may contain one, and Admin is what you would use
to find it - by marking the row "unroutable pid" and omitting the link rather
than throwing while generating it.

`sid`, `nid` and `mid` (service, network and master brand keys) are **not**
pids: no vowel rule, typed by hand, because they are meaningful and appear in
URLs and configuration. Those entities carry a generated pid as well.

### What Admin covers

Fully: Brand, Series, Episode, Clip, Gallery, Collection (one controller - they
are one table), Version, Broadcast, Image (with upload), Promotion,
Contributor, Contribution, Network, Service, MasterBrand, and the Podcast feed
metadata on a brand or series.

Not covered, on purpose: Season and Franchise (nothing in this application's
routes or templates renders either); Segment and SegmentEvent; Category,
Genre and Format; RelatedLink; Membership (collection membership); VersionType;
and articles and profiles, which are the next wave. The denormalisation
service maintains the counters for the ones that are missing anyway, so adding
a screen later needs no schema work.

### The part that matters: writes maintain the denormalised schema

This database carries a layer of denormalisation that the read queries depend
on, and that an ingest pipeline used to maintain. **The public pages do not
count rows - they read counters**, filter on `ancestry LIKE` and sort by
`first_broadcast_date`; and no schedule page reads `broadcast`, they read
`collapsed_broadcast`, which is wholly derived.

So a programme written without that layer is *present and invisible*: it sorts
last on `/programmes`, its navigation offers no sections because the nav asks
for counts, and its broadcasts never reach a schedule.

`App\Admin\Denormalisation\Denormaliser` is the write side. Every Admin save
goes through `AdminController::save()`, which flushes and then calls
`refresh()` with the ids it touched; `refresh()` walks up to the ancestors
(the aggregates are counts over descendants) and down to the descendants (a
re-parent rewrites a subtree).

It maintains `ancestry` and `tleo_id`; `aggregated_broadcasts_count`,
`aggregated_episodes_count`, `aggregated_galleries_count`,
`available_clips_count`, `available_episodes_count`; `contributions_count`,
`promotions_count`, `related_links_count`, `segment_event_count` (and the same
two counts on `version`); `first_broadcast_date`; and `collapsed_broadcast`.

It deliberately does **not** touch `streamable`, `streamable_from/until`,
`streamable_version_id`, `downloadable_media_sets` or
`downloadable_version_id`, which belong to `App\Media\MediaUploader` and
describe the presence of a file; nor `is_podcastable`, `expected_child_count`
or `streamable_alternate`, which are editorial decisions. A rebuild that
recomputed those would silently un-publish programmes or overwrite a human.

### bin/console admin:rebuild-denormalised

    docker-compose exec -u www-data php bin/console admin:rebuild-denormalised
    docker-compose exec -u www-data php bin/console admin:rebuild-denormalised --check

Recomputes the lot. Three jobs: fix a catalogue something else wrote (the
development fixture ships with **every counter at 0**, which is why it looks
emptier than it is); recover from a half-finished import; and **prove the
incremental path**.

That last one is the design: `refresh()` and `rebuild()` are the same code
path with a different write scope, and the report counts rows whose stored
value *actually differed*. So after a session of editing, a rebuild printing

     28 core entities in scope, 0 rows changed
     [OK] Nothing to do: every denormalised value already matched the primary data.

is the proof that Admin maintained everything. A non-zero total on a catalogue
nothing has touched means Admin has a hole in it, and the step names say where.
`--check` does the whole computation inside a transaction and rolls it back,
exiting non-zero if anything is out of date - usable as a cron assertion.
The same button is on `/admin/maintenance`, for people without a shell.

### The flush-ordering trap

`version.programme_item_id` is `NOT NULL`, and Doctrine orders INSERTs within
one flush however its commit-order calculator likes - so creating a programme
item and a version in the same flush can put the version first and fail hard.
Admin cannot hit it, because the *shape of the UI* prevents it: creating an
episode saves the episode and then redirects to its versions screen. Keep that
discipline in anything new. `collapsed_broadcast` has the same requirement for
a different reason - it stores broadcast *ids*, so broadcasts must be flushed
before they can be collapsed, which is exactly what `save()` does.

### The one rule nobody can guess

`BBC\...\Domain\Entity\Episode::hasPlayableDestination()` - vendor code,
pinned - refuses to play an **audio** episode whose MasterBrand does not have
`streamable_in_playspace` set:

    if ($isAudio && !$isPlayspaceMasterbrand) {
        return false;
    }

"Playspace" was an external audio player that no longer exists, and the file is
now one this site serves, so the gate is vestigial - but it is still the gate.
The symptom is an episode that is marked streamable, has a file, appears in
every availability listing, and shows a holding image instead of a player, with
nothing on the page saying why.

Admin says why: the checkbox defaults to ticked on a new master brand, the
episode form's master-brand help text says so, and attaching audio to an
episode whose master brand is missing or not ticked produces a flash message
naming the fix.

### Live links

A service's **Live stream URL** (`/admin/services/services/{id}`) is where
"watch live" and "listen live" point, and it can be any address at all - a
YouTube or Twitch stream, an HLS manifest, a page on another site. Set it and a
programme that is on air now carries a live link; leave it blank and there is
no live link anywhere, which is the right default for a catalogue with no
simulcast.

`App\DsShared\Helpers\LiveBroadcastHelper` used to decide this from
`LIVE_SERVICE_URLS`, a map of one broadcaster's channels to that broadcaster's
own player routes. Nothing on this site is in it, so no live link had ever been
rendered. The map is still consulted, after the service's own address, for a
deployment that really is that broadcaster.

Seen at `/schedules/network/{url_key}/on-now?partial=2013`, which is the
lazyloaded panel the schedule pages fetch.

### Media uploads

Admin calls `App\Media\MediaUploader` and never touches storage. Audio and
video attach to a Version (`/admin/versions/{id}` or the versions screen);
images attach to an Image row on the same screen that creates it, because an
editor made to visit two screens leaves half of them empty. The uploader also
maintains the availability flags, so attaching a file is what makes a
programme appear as playable - see "Uploaded media" above.

An upload that is refused (wrong type, too big, contents that disagree with the
extension) reports the uploader's own message, which is written to be shown to
the person uploading. An image record is kept even when its file is refused: a
correctly described placeholder is better than losing the alt text.

### Design

Admin uses the **same design language as the public site**, from the same
single palette: `src/Branding/Css/_palette.scss`, consumed as
`var(--theme-*)` custom properties. There is not one literal hex in
`src/Admin/Css/_admin.scss`. Flat - no gradients, no box-shadows, radius 0
except 0.3rem where the language already allows it, system fonts, headings
accent-coloured and **normal weight**, separation by 1px keylines and flat
surface swaps rather than elevation. Where Admin needs a state colour the
palette does not have (a problem, a warning) it uses *form* - the 0.3rem left
bar the language uses for blockquotes, plus a `.gel-icon` - rather than
inventing a colour, because the palette has one accent and no red and is not
Admin's to edit.

`assets/sass/admin.scss` is a normal stylesheet and goes through the normal
pipeline, which means **`yarn run gulp-ci`**: like every other asset it only
exists at a revved filename.

### Tests

    docker-compose exec php vendor/bin/phpunit --no-coverage tests/Admin

`tests/Admin/Denormalisation/DenormaliserTest` is the important one. It runs
against a real database with a purpose-built fixture whose tree is drawn in its
docblock, asserts the counts as literals, and includes the no-op property:
after an incremental `refresh()`, a full `rebuild()` must change nothing.
`tests/Admin/Security/AdminFirewallTest` walks every static admin path and
asserts each is refused unauthenticated, so a new route is covered without
anyone remembering. The test credential is pinned in
`config/packages/test/admin.yaml`, not taken from your own gitignored
`parameters.yaml`.


Pages: articles and profiles
----------------------------

The editorial side of the site: `/programmes/{pid}/articles`,
`/programmes/articles/{key}/{slug}` and the same two for profiles. In Admin it
is **Pages**, at `/admin/pages`.

These four routes used to 404 whatever was in the catalogue. They were served
by an external content system (iSite) over HTTP as XML, there is no such
service here, and the two classes behind `app.isite.article_service.class` and
`app.isite.profile_service.class` were fakes that answered every query with an
empty result.

### What replaced it, and what did not change

    REPLACED   the HTTP+XML backend, by database queries
    KEPT       the domain model, the presenters and every template

`App\ExternalApi\Isite\Service\{Article,Profile}DbService` satisfy the
promise/`IsiteResult` contract `IsiteService` declares, so **not one
controller, presenter or template changed**. The two `*.class` parameters in
`config/services.yaml` are the whole of the seam; the Db services also declare
the HTTP constructor arguments and ignore them, so pointing a parameter back
at `ArticleService` (HTTP) or `ArticleFakeService` (empty) still resolves.

The XML mappers under `src/ExternalApi/Isite/Mapper/` are **still there**, and
so are their ~600 tests. They are what the HTTP service still uses if anyone
points the parameter back at it. Delete them when that option is given up.

`config/services_test.yaml` still pins the FAKES, so the existing article and
profile controller tests are unchanged - and the Db services have no unit
tests of their own. They were verified by use; see "What was checked" below.

### The storage

Four app-owned tables, from `migrations/Version20261109190000.php`:

    admin_document            one article or profile
    admin_document_row_group  an article's rows (two columns each)
    admin_document_block      a typed block, fields as JSON
    admin_key_fact            a profile's key facts

An ARTICLE is ordered rows, each with a `primary` (wide) and `secondary`
(narrow) column of blocks. A PROFILE has no rows: its blocks are a flat list,
so `row_group_id` is null, and its single onward-journey block is one more
block distinguished by `slot = 'onward'` rather than a column of its own.

`payload` is JSON because thirteen block types have thirteen field sets and
nothing queries inside a block.

**A block that refers to a programme stores its PID**, and the entity is
fetched at read time through the pages service - never a serialised entity and
never a database id. `Prose` takes a real `Clip` and `Version`, `Galleries`
takes `Gallery` entities, `ClipStandAlone` takes a Clip and the streamable
Version that makes it playable. `App\Admin\Editorial\BlockFactory::buildAll()`
sweeps every block of the document first and fetches the clips, the galleries
and the streamable versions in one query each; call `buildAll()`, never
`build()` in a loop.

`content_id` is a GUID and is the document's public identity: the `{key}` in a
public URL is that GUID in another base
(`App\Controller\Helpers\IsiteKeyHelper`). The key is **derived, never
stored** - a stored copy could disagree with the URL that reaches the
controller, and the failure mode of that is a page redirecting to itself.

### Draft and published

`state` is `draft` or `published`, and that is the whole workflow, because the
read contract already had the flag for it:
`IsiteService::getByContentId($guid, $preview)`. A public request passes false
and sees published documents only; `?preview=true` passes true and sees drafts
as well - so what is reviewed is the real page rendered by the real templates.

There is ONE stored version of a page. Saving a published page publishes the
change immediately. Two versions needs a revision table, a diff and a "what is
live" marker on every screen, and none of that is worth half-building.

### Nine block types, not thirteen

Offered: **Text** (prose), **Pull quote**, **Picture**, **Links**,
**Questions** (FAQ), **Table**, **Promotions**, **Galleries**, **Clips**.
Those render from this application's own data.

Not offered: Quiz, Telescope, Touchcast, ThirdParty and InteractiveActivity.
Each is an embed of an external service that no longer exists here and has
nothing to point at (`IdtQuizStubService` returns nothing;
`app.vote.accountwrapperurl` is empty; the interactive activity loaded a game
from an external CDN). The domain classes and presenters stay - they are not
ours to delete - but `BlockTypes` does not list them, `BlockFactory` does not
build them, and a stored block of one of those types is logged and left off
the page rather than rendered half-made.

**Pull quote is nine when the vendor model has eight.** There is no standalone
quote in `App\ExternalApi\Isite\Domain\ContentBlock`: a quote is two fields
of `Prose`, beside a picture, a caption, a clip and a side to float them on.
That is the vendor model and it is not ours to change - but
`admin_document_block.block_type` is this application's own column, so
`pullQuote` lives there and `BlockFactory::pullQuote()` builds the vendor
`Prose` object with nothing in it but the quote. The existing presenter renders
it unchanged: a `blockquote.full-quote`, no paragraphs around it.

A text block is text. The editor does not offer the picture, caption, quote,
attribution or clip fields on a Text block any more, because each of those is
a block of its own now - something you add, select, reorder and delete like
anything else.

### Server-side HTML sanitising is mandatory, and hand-written

A prose body and an FAQ answer are the only two fields the public templates
render with `|raw`. There is no sanitiser library installed and none can be
(the composer problem, above), so `App\Admin\Editorial\HtmlSanitiser` is
about two hundred lines standing in for one: a **DOM walk over an explicit
allow-list**, not a pile of regular expressions.

It allows exactly the tags `ProsePresenter::cleanupText()` will render -
`a br em h2 h3 h4 h5 h6 li ol p strong ul` - and ONE attribute, `href` on
`a`, limited to `http:`, `https:`, `mailto:` or a same-site reference
beginning `/`, `#`, `./` or `../`. What `strip_tags` in the presenter does
*not* do is remove attributes, which is the hole this closes.

  * an unknown but harmless element is **unwrapped**, keeping its words
    (`<div><b>x</b></div>` becomes `<strong>x</strong>`), because losing an
    editor's text to a paste from a word processor is not acceptable
  * `script style iframe object embed form input svg math` and the rest go
    **with their contents**, because their contents are code
  * `b` and `i` are **renamed** to `strong` and `em`:
    `execCommand('bold')` emits `<b>` in Chromium and `<strong>` in Firefox,
    and unwrapping `<b>` would lose emphasis depending on the browser used

It runs on the way IN (every save, through
`App\Admin\Editorial\BlockPayload`) **and** on the way out
(`BlockFactory`), so a row written by an import or a hand-run UPDATE cannot
reach a page unsanitised either.

Nothing about extending editing to programme pages, promotions and the
navigation widened its job by one tag. Everything those surfaces write is
PLAIN text, rendered escaped by the public templates, so there is no HTML to
store; rich HTML is still confined to the two block fields that always had it.

### Three editors over one payload

    /admin/edit/<the public path>  the page, with editing turned on
    /admin/pages/{id}             the form screens, no JavaScript needed
    /admin/pages/{id}/editor      redirects to the first of these

All write through `BlockPayload`, so none can store something another cannot
read, and the form screens are not a fallback to be deleted - they are the
reference for what a block's fields are and the right tool for the irreducible
cases.

In the FORM screens a repeating field (links, questions, table rows,
promotions, clips) is **one textarea, one record per line, columns separated
by a pipe**:

    Radio Times review      | https://example.org/review
    The original broadcast  | /programmes/b006q2x0

because `App\Admin\Form` has no collection field - `symfony/form` is not
installed and a hand-written `CollectionType` is a bigger job than that whole
file.

### THE EDITING SURFACE IS THE PAGE

`/admin/edit/<the public path>`. `/programmes/b006q2x0` is edited at
`/admin/edit/programmes/b006q2x0`, and the injected shell keeps that prefix on
in-site links, so the whole site is browsable with editing on and there is no
separate navigation tree to learn.

**There is no second renderer.** `App\Admin\Wysiwyg\PageRenderer` re-runs the
REAL public route as a sub-request through the real HTTP kernel, so the real
controller and the real Twig templates produce the page. Two things are then
done to it, both tiny and both mechanical:

  1. nothing, to the markup. The `data-edit-*` attributes are already in it,
     because `App\Admin\Wysiwyg\EditingContext` was switched on before the
     sub-request and the `edit_field()` / `edit_region()` calls in the
     templates emitted them. With the flag off those same calls return `''`.
  2. ONE block of HTML before `</body>`, between `<!--ADMIN-EDIT-SHELL-->`
     and its closing mark: a stylesheet, a JSON config block, a mount point
     and the bundle.

That is why the editing surface cannot disagree with the published page, and
it is **checked rather than claimed**:

    local/bin/wysiwyg-structural-identity.sh <public path> [...]

fetches both, removes the delimited block and every `data-edit-*` attribute,
and diffs. It also fetches the public page TWICE first and requires the two to
match under the same normalisation - that control is what proves the
normalisation removes only what already varies between renders (three
templates put a random number in an element id) rather than hiding a real
difference. The control earned its keep immediately: it caught a third nonce
source the first version of the script did not know about, and it caught a
one-character indentation difference in the `</body>` line.

Which surfaces are editable is `App\Admin\Wysiwyg\SurfaceRegistry` - a list,
not a prefix, because being in it is the claim "this page has editable regions
marked up". A path that is not in it is refused with a sentence rather than
rendered with a toolbar over nothing. Adding a surface is: mark the regions in
the template, add the route name. No new controller and no new screen.

Two routes that look like pages and are not are deliberately absent:
`programme_episodes`, `programme_credits` and `programme_player` are
redirects, so there is no markup to mark up.

`/programmes/{pid}` needed one extra piece. Its `_controller` is the sentinel
`!find_by_pid`, resolved by `App\EventSubscriber\FindByPidRouterSubscriber`,
which begins `if (!$event->isMasterRequest()) return;` - so every programme
page answered 500 under a sub-request.
`App\Admin\Wysiwyg\EditingDispatchSubscriber` CALLS that subscriber with an
event that says master request, only for a sub-request, only while editing.
No copy of the six-way dispatch, no public request behaving differently, and
no test to rewrite.

### ONE editor containing the blocks

`assets/js-admin/editor/schema.js` is a single ProseMirror document whose
schema node types ARE the block types.

    doc        ->  (row_group | block)*
    row_group  ->  column column        an article's row: TWO CONTENT HOLES
    column     ->  block*               primary (main) or secondary (side)
    prose      ->  prose_content+       text-bearing: typing and selection
                                        flow through it
    pullQuote, image, links, faq, table, promotions, galleries, clips
               ->  atoms with node views

One selection, one undo history, one clipboard. "Reorder a block" is a move
within one tree. A profile has no rows, so its blocks sit directly in `doc`
and carry their slot (`primary` or `onward`) as an attribute - the same schema
serves both shapes.

`doc` is `*` and not `+` on purpose: a page with nothing on it has to
round-trip as a page with nothing on it, or opening and closing an empty page
would add a text block nobody asked for.

**And since the seed stopped shipping pages, the empty document is not an
edge case - it is the only way in.** Every article and every profile anybody
makes starts with nothing in it. Two things have to hold for that state, and
only one of them did:

* **the model**: an insert with nothing to insert after goes to position 0.
  `rowInsertPosition()` and `blockInsertTarget()` in
  `assets/js-admin/editor/editor.js` are separate pure functions so that this
  can be asserted in node with no DOM - see THE EMPTY DOCUMENT in
  `tests/js/document-model.test.js`. An article needs a row before it can
  hold a block (`needsRow`); a profile does not, and its block goes straight
  into `doc` at 0 with its slot on it.
* **the page**: `templates/articles/show.html.twig` only wrote the
  `data-edit-region="body"` element when the article HAD rows, and that
  element is what the editor mounts on. No element, no editor; no editor, and
  both "Add a row" and "Add a block" were disabled. So an article you had just
  created was an article you could not put anything into - reported as "can't
  add a row to a blank article". The wrapper is unconditional now, empty when
  there are no rows, in the published markup as well as the editing one -
  `templates/profiles/individual.html.twig` already said exactly this about
  its own region. `local/bin/wysiwyg-blank-page.sh` is the check, and it fails
  on the old template.

**The node views contain no block markup.** A block's appearance is
`node.attrs.html` - the markup its PUBLIC template emits - rendered by the
server and sent with the document, or fetched from `POST
/admin/api/blocks/render` when a setting changes. A React component per block
type would be a second renderer, and a second renderer is the bug. The one
clever part is the prose node view: it takes the block's rendered wrapper, uses
the `.text--prose` element inside it as ProseMirror's `contentDOM`, and lifts
the floated media div out and re-attaches it after, not editable. Real classes,
one contiguous editable region.

The only thing duplicated is the row/column grid classes, and they are
duplicated **in the template that defines them**:
`templates/articles/show.html.twig` writes `rowClass`, `rowClassWide`,
`primaryClass` and `secondaryClass` onto the body region as `data-edit-*`
attributes, two lines above the markup they describe, and the editor reads
them off the page. `.wy-row { display: contents }` is what lets a row be one
node view while its two columns stay siblings inside `.grid-wrapper`, which is
what the negative-margin grid requires.

#### Two mounting mistakes, both of which broke the page's own layout

Worth writing down, because both looked like CSS problems and neither was.

**`new EditorView(element, props)` APPENDS its own editable div inside the
element.** That put an extra element between `.grid-wrapper` and the `.grid`
cells, and the ds2013 grid is a negative-margin system that needs the cells to
be direct children - so the page silently lost its gutters and the content
stopped lining up with the masthead. `new EditorView({ mount: element },
props)` makes the element itself the editable node and keeps the published DOM
shape exactly.

**prosemirror-view's stylesheet sets `white-space: pre-wrap` on the whole
editor.** Right for an editor whose content is text; badly wrong for one whose
content is server-rendered Twig output, which is full of newlines and
indentation. Every blank line in a block's markup became visible vertical
space: a table shoved to the bottom of a 600px box, a "Related Links" header
rendering as an empty coloured rectangle with its list in a separate box
below, side-column blocks three times their height. The rule is now scoped to
the paragraphs, headings and list items inside `.text--prose` - the only
places anybody types - and prosemirror-view's stylesheet is deliberately not
imported, because it also puts padding and a border on the editor, which here
would be padding and a border on the page.

#### The round trip is the contract, and it is proved twice

    node tests/js/document-model.test.js      17 assertions-worth, no DOM
    local/bin/document-round-trip.sh          over the real HTTP API

The node tests cover the model: an article with a TWO-COLUMN ROW survives
`documentFromApi -> documentToApi` with every id, key, row, slot, position,
type and payload field intact; a profile survives with its onward-journey
slot; prose HTML survives twelve shapes byte-for-byte; a block type the editor
cannot place is left out rather than mangled; and splitting a carried picture
and quote out is deterministic.

The shell script does the whole loop with nothing stubbed - GET, through the
same modules the browser bundle is built from, POST save, GET again, compare -
for all four documents. Only `html` is excluded, because it is rebuilt per
read and contains those nonces.

The typing behaviour is tested as COMMANDS over a real `EditorState`, which is
the part of "the keyboard works" that is honestly checkable without a browser:
Enter splits a paragraph; Enter again on an empty trailing paragraph starts the
next block in the same column; Backspace at the start of a block merges it into
the one above; Backspace against a picture SELECTS it rather than deleting it;
a column emptied of its only block keeps somewhere to type; a selection spans
two blocks and can be replaced across the boundary in one step; one undo
history covers the lot. What is NOT tested is what a browser does with the
resulting DOM. That needs a browser.

#### CARRIED MEDIA - a known gap, deliberately left open

The vendor domain object `App\ExternalApi\Isite\Domain\ContentBlock\Prose`
takes a picture, a caption, a quote, an attribution and a clip as **fields of
the text block**, and `prose.html.twig` renders them in one floated div among
the paragraphs. That is where a pull quote and a picture used to live, and it
is why editing one used to mean opening a paragraph's settings.

**No document in this application carries any now.** The one that did - the
development article - was converted: its kingfisher picture became a
standalone `image` block and its "Four miles took most of an afternoon" quote
became a standalone `pullQuote` block, both keeping their caption and
attribution, both placed immediately after the Text block they came out of.
The Text block is now just text. The editor does not offer those fields on a
Text block any more, so nothing it creates will carry media either.

**The storage still permits it, and that is the gap.** The vendor object has
the fields, `BlockPayload` still normalises them, and the form screens at
`/admin/pages/{id}` still edit them - so an import, a hand-run UPDATE or
somebody using the form screens can produce a Text block that carries a
picture or a quote. When that happens, the prose node view lifts it out of
`.text--prose` and re-attaches it **not editable**: it will be visible on the
page, it will look exactly like a standalone picture or pull quote block, and
it will not respond to a click.

That affordance is not built, because it would be UI for a state that does
not currently occur. If it is ever needed, the mapping is exact rather than a
guess: the payload says which of the fields are set, and `prose.html.twig`
renders them in the order clip, picture, quote, so each lifted piece can be
matched to the field it came from, marked selectable, and shown in the
inspector with the split action worded for it.

`DocumentEditor.splitSelected()` and `splitCarriedFields()` are still there
and still tested - they are what performed the conversion above, through the
same code path the button runs - and `BlockTypes::SPLIT_WARNING` is still the
sentence that goes with it.

#### What the conversion changed about the page

It is not nothing. The public templates render a carried picture FLOATED
beside the paragraphs (`1/2@bpw pull--{left|right}-spaced@bpw`) and a
standalone picture block full width, so a converted picture moves from beside
the text to underneath it. Same for a quote. Every word, caption and
attribution is kept - verified on the rendered page - but the layout of those
two pieces changed, and that is the trade for having everything on the page be
one kind of thing.

This is also why the conversion is never automatic. Decomposing somebody's
published page because they opened the editor would change what readers see
without anybody asking.

Offering "beside the text" as an option on the picture block would need
`image.html.twig` to grow a floated variant - a change to a public template
that would alter the rendering of every existing picture block on the site -
so it is not done.

### Inline editing beyond documents

Plain-text fields, everywhere they are marked up, written one at a time by
`POST /admin/api/edit/field` with a `kind:id` subject. `contenteditable`
(`plaintext-only` where the browser has it), Enter means done on a one-line
field, Escape puts it back, and the server answers with what it STORED so a
value it trimmed corrects itself on screen.

| surface | what is editable in place |
|---|---|
| feature / profile | headline, description, the whole block document |
| programme (brand, series, episode, clip, collection) | the programme's name, in the masthead where it is actually shown |
| brand without a map | the description |
| gallery | its name and short description |
| promotion | title and description, wherever the card appears |
| navigation | the whole strip, per programme or site-wide |

The masthead name is the interesting one: on a brand page the `<h1>` in the
map is `class="invisible"`, so the masthead IS the title, and it is built as a
string by `BrandingPlaceholderResolver::buildTitle()` rather than in a
template. The editing attributes go on the `<a>` itself - adding a `<span>`
would make the editing render structurally different - and the subject is the
TLEO's own id, not the page's, because an episode page's masthead carries the
brand's name.

Every write through that endpoint ends with `AdminController::save()` (flush
then denormalise) and then `App\Admin\Wysiwyg\ProgrammeCacheReset`. That
second one matters: `cache.programmes` keeps mapped domain objects for 120
seconds, so without it an author renames a programme, looks at the public
page and sees the old name for up to two minutes - and "what you see is what a
reader gets" is the entire claim this surface makes. The editing render also
reads round that cache, through the same `setFlushCacheItems(true)` switch
`?__flush_cache` throws.

### Pictures are chosen, and added, inside the editor

The chooser shows thumbnails, because nobody recognises a picture by
`The towpath at dawn (p9000029)`, and it uploads in the same panel - an author
who has to go to another screen, make the picture, come back and find their
place is an author who leaves the page half finished. `POST
/admin/api/edit/picture` is multipart, CSRF-checked, and calls
`App\Media\MediaUploader::attachToImage()`; storage is not reimplemented.

It is still the ONE library. An `image` row is shared and referenced by pid
from programmes, galleries, promotions and blocks, so this browses and adds to
the same set of rows the picture library screen does. Only where you are
standing has changed.

### The navigation is stored configuration over an automatic default

`migrations/Version20261201120000.php` adds one table, `admin_nav_item`, and
`App\Admin\Wysiwyg\NavConfiguration` is all of the logic. Three verbs and no
more: RENAME a built-in item, HIDE one that has content but should not be
offered, REORDER the strip and ADD items of your own.

What it cannot do is turn a section ON. Whether a programme has episodes is a
fact about the catalogue, already answered by the denormalised counters
`BrandingPlaceholderResolver` reads; a nav item pointing at an empty section
would 404. The automatic navigation stays the default, and a programme with
nothing configured gets exactly the strip it got before this table existed -
`forProgramme()` returning empty makes the whole override path a no-op.

`scope_pid` NULL means every programme; a pid means that one. **The panel
defaults to the programme the page belongs to**, and it has to: a panel that
silently wrote the site-wide scope is how a link belonging to one brand ended
up in the navigation of all of them. "Every programme" is a choice, with a
sentence saying what it means.

**Home is not configurable.** It is the programme's own page and the root of
the strip, so it is always first, cannot be renamed and cannot be hidden.
Making it configurable produced the bug that caused this rule: an override
with position 0 on `episodes` sorted ahead of a Home with no override, and the
strip read "All episodes - Home - Galleries". The rest follow the automatic
reading order - episodes, clips, pictures, features, profiles, podcast -
unless something has been given a position.

A missing `admin_nav_item` table is caught and answered "nothing configured",
exactly as `DocumentStore::publishedCountsForProgramme()` does for
`admin_document` and for the same reason: this query runs on every public page
from the chrome, and the test database is built by `schema:create` from the
vendor entities and has neither table.

### How the client is built

One gulp task, `jsAdmin`, runs esbuild over
`assets/js-admin/editor/index.jsx` and emits a single minified IIFE at
`web/assets/js/admin-editor.js`; the existing `revAssets` step revs it like
everything else. **`yarn run gulp-ci`**, never `yarn run gulp` - the dev build
leaves a stale manifest, so prod resolves names that are no longer there and
the stylesheets 404 while the pages still answer 200. The manifest has 29
entries. Nothing comes from a CDN: this application is deliberately
offline-capable, and React and ProseMirror are compiled into the bundle (397KB
minified).

A SECOND entry point was added later - `web/assets/js/admin-forms.js`, the
picker over a form screen's choice fields - so the manifest has 29 entries and
`jsAdmin`/`jsAdminForms` are two esbuild builds over one `esbuildCommon`. Both
import the same `Picker.jsx`. See "Finishing the admin" below.

Pinned, exactly:

    esbuild 0.21.5
    react 18.3.1, react-dom 18.3.1
    prosemirror-model 1.25.13      prosemirror-state 1.4.4
    prosemirror-transform 1.12.7   prosemirror-view 1.44.0
    prosemirror-commands 1.5.2     prosemirror-keymap 1.2.2
    prosemirror-history 1.4.1      prosemirror-schema-list 1.4.1

The four core packages are pinned to the versions the others' own ranges
resolve to, and that is not cosmetic. Pinning them LOWER made yarn nest a
second copy of `prosemirror-model` under five packages, and ProseMirror
`instanceof`-checks across module instances - so the first keystroke threw
`Can not convert <> to a Fragment (looks like multiple versions of
prosemirror-model were loaded)`. Check with

    find node_modules -mindepth 2 -maxdepth 4 -type d -name 'prosemirror-*'

which must print nothing.

Three of these modules - `schema.js`, `prosehtml.js` and `serialise.js` -
touch no DOM at all. That is what lets the document model be tested in node
with no browser and no jsdom, and `prosehtml.js` is hand-written for the same
reason `HtmlSanitiser` is: the stored tag set is closed (twelve tags, one
attribute, guaranteed by the sanitiser on the way in AND out), and two hundred
lines of recursive descent over a closed grammar is smaller than a DOM
implementation and a second idea of what HTML is. The BROWSER's clipboard
still goes through ProseMirror's own DOM parser, which is the right tool for
whatever a paste from a word processor contains.

### Admin's navigation got shorter

Pictures, Promotions and People came off the top-level strip. The screens are
all still there, linked from "Everything else" in the admin footer and from
"All settings" on every editing surface, but they are not destinations any
more - nobody sets out to visit the picture library, they set out to put a
picture on a page.

The rule for whatever is added next: **if somebody would only ever reach for
it while working on a page, it belongs inside the page editor and not in that
list.**


### The JSON API

    GET  /admin/api/palette            block types, and the SETTINGS of each
    GET  /admin/api/pages/{id}         one document, each block with its
                                       public markup in `html`
    POST /admin/api/pages/{id}/save    the whole document, one transaction
    POST /admin/api/pages/{id}/state   draft <-> published

    POST /admin/api/blocks/render      one block, rendered by its PUBLIC
                                       template - this is why the editor has
                                       no block markup in it
    POST /admin/api/edit/field         one plain-text value, by `kind:id`
    GET  /admin/api/edit/choices       the pictures, with thumbnails
    POST /admin/api/edit/picture       add one (multipart; MediaUploader)
    GET  /admin/api/nav                the navigation configuration
    POST /admin/api/nav                replace one scope of it

The palette endpoint carries each block type's settings
(`BlockTypes::fields()`), and the editor's inspector is GENERATED from them.
That is the same declaration the form screens are built from and the payload
normaliser validates against; a third copy in JavaScript would be a third
thing to keep in agreement, and the failure mode of disagreement is a field
the inspector offers and the server silently discards.

Protected **by being under `/admin`** and by nothing else:
`AdminFirewallSubscriber` is a deny-by-default prefix rule running before the
router, so a new endpoint is protected by existing.

**CSRF is not automatic here.** `Form::handle()` checks the token for a posted
form; a JSON endpoint has no Form, so every mutation calls
`AdminAuthenticator::isCsrfTokenValid()` itself against `X-CSRF-Token` or a
`_token` member of the body. The shell hands the token to the page.

A save is ONE post of the whole document in ONE transaction, not a REST
resource per block: reordering blocks across two columns, adding a row and
editing a paragraph is one editorial action. New rows and blocks carry a
client-invented `key`; the response is the **stored** document plus the
key-to-id mapping, and the editor replaces its state with that - so whatever
the sanitiser removed is gone on screen immediately rather than appearing to
have been kept until a reload. Ids arrive as strings as often as ints and are
coerced explicitly (`intOrNull()`); this is the exact shape of the one real
bug Admin core found.

### project_space, and why Admin writes it onto programmes

Both Show controllers 404 a page whose `project_space` differs from its parent
programme's `project_space` **option**. That guard stopped one tenant's pages
appearing under another's. With one site there is one tenant, but the guard is
in a controller this wave was not to change - so Admin maintains the
invariant: saving a page whose programme has no `project_space` option sets it
to `programmes` (the option cascades to descendants) and stores the same value
on the page. Without it, a page would 404 with nothing on the page saying why.
It also stops `ProfileController::setChildrenOn($groups, $project)` being
handed a null where a `string` is declared.

### Denormalisation: nothing to maintain

Editorial content touches **none** of the twenty denormalised columns
`App\Admin\Denormalisation\Denormaliser` keeps. Pages are not core
entities, no aggregate counts them, and no read query filters or sorts on
them. The Denormaliser was NOT extended. The one place these screens call
`AdminController::save()` is the `project_space` option write, which is a real
core-entity write.

The programme navigation does need to know whether a programme has pages, and
`BrandingPlaceholderResolver` now offers **Features** and **Profiles** beside
Galleries. The signal is `DocumentStore::publishedCountsForProgramme()` - one
indexed `COUNT` over `(parent_pid, state)` - deliberately a query and not a
twenty-first denormalised column maintained by a different service for
something that costs nothing to ask. "Features" rather than "Articles"
because that is what `templates/articles/index.html.twig` calls them on the
page the link goes to.

### The five things to run

    node tests/js/document-model.test.js          the document model
    node tests/js/form-picker.test.js             the form screens' picker
                                                  degrades, and where a
                                                  dragged thing lands
    local/bin/document-round-trip.sh              the lossless round trip
    local/bin/wysiwyg-structural-identity.sh      every surface, one each,
                                                  not two
    local/bin/wysiwyg-css-scope.sh                the editing CSS cannot
                                                  reach into the page
    local/bin/wysiwyg-blank-page.sh               a page with nothing on it
                                                  can still be edited
    local/bin/admin-api.sh …                      talk to the JSON API the
                                                  way the editor does

**`document-round-trip.sh` finds the documents rather than being told them.**
With no arguments it asks the API for ids 1..20 and keeps the ones that answer
200, stepping over gaps. It used to carry the literal list `1 2 3 4` while
`--demo` seeded five, so the fifth was never checked - a hand-written list is
a thing to remember when the seed changes, and nobody did.

**`wysiwyg-blank-page.sh` is the check for the empty case**, which since the
seed stopped shipping pages is not an edge case but the only starting point.
It creates a blank article and a blank profile through the real admin, opens
each one's real editing surface, requires `data-edit-region="body"` - the
element the editor mounts on - to be there, and deletes both again. The
article template used to write that element only when the article had rows, so
a page you had just made was a page you could not put anything into. The
model's half of the same question ("where does an insert go when there is
nothing to insert after": position 0) is in
`tests/js/document-model.test.js`, under THE EMPTY DOCUMENT.

Each has a long header saying what it proves and what it deliberately does
not. The structural-identity one takes public paths as arguments and, given
NONE, checks every surface it knows about - the list is in the script;
`document-round-trip.sh` and `wysiwyg-css-scope.sh` take none; `admin-api.sh`
is a tool rather than a check.

**`admin-api.sh` exists because `curl -u admin:password` cannot test a
mutation.** Every JSON mutation is CSRF-checked by hand against the session
(`AdminJsonController::refuseWithoutCsrf`), so a Basic-auth POST is always
refused 403 - correctly, and that is a test of the refusal and not of the
endpoint. The script does what the browser does: starts a session, posts the
login form, reads `csrfToken` out of the editing shell's `wy-config` block,
and sends it as `X-CSRF-Token`.

    local/bin/admin-api.sh get  /admin/api/catalogue/search?for=parent
    local/bin/admin-api.sh post /admin/api/catalogue/promotion '{"context":45}'
    local/bin/admin-api.sh nocsrf post /admin/api/catalogue/promotion '{}'
    local/bin/admin-api.sh anon post /admin/api/catalogue/promotion

The last two are the refusal proofs: `nocsrf` is signed in with a wrong token
and must be 403, which is the half an unauthenticated request cannot
demonstrate; `anon` has no session at all and is refused by the firewall
before the router.

### The surfaces the identity check is run over

The script takes paths, so the list has to live somewhere. These seventeen were
what 17/17 meant at the time of this wave. **The list now lives in the script
itself** and running it with no arguments checks all of them: a later wave
added the two series pages and moved the list where the check is, because a
list in a README means a surface added without being pasted in is a surface
nobody checks.

    /programmes
    /programmes/b006q2x0                       brand
    /programmes/p3000010                       episode
    /programmes/p0170bpd                       clip
    /programmes/b006q2x0/episodes/guide
    /programmes/b006q2x0/clips
    /programmes/b006q2x0/galleries
    /programmes/p019kj0y                       one gallery
    /programmes/b006q2x0/episodes/downloads
    /programmes/b006q2x0/articles
    /programmes/b006q2x0/profiles
    /schedules/p00fzl6p
    /schedules/p00fzl6p/2026/w01
    /programmes/articles/2ZtF9CM50RKWNR2YfzMwcYM/a-year-on-the-hill
    /programmes/profiles/CypfNhPFNXPDYcP7vtT14J/whos-who-on-the-hill
    /programmes/profiles/XSm678B2PT5g2mt2p3Y22j/nora-culpepper
    /programmes/profiles/1nMdnchcZ0X5Zgck4rkHVD6/davy-brandrith


Programme pages: featured items, episodes and the catalogue
------------------------------------------------------------

The wave after the editorial one. Its decisions are
`docs/admin-editing-design.md`, agreed with the user; this section is what was
built and what was not.

The problem it started from: adding an episode meant choosing a parent from an
unsearchable `<select>` of every container in the catalogue, and adding a
featured item meant leaving the page for a form screen. The dropdown was a
symptom. The bug was asking a person to find one row in a list the computer
could have searched, and asking them to leave the page to do it.

### Programme pages are REGIONS, not a block document

An article is a document the author arranges. A programme page's layout is the
**site's**: an availability panel, an episode list, a promotions panel, a
gallery strip. Making it behave like an article would fight the templates and
rebuild the second renderer the WYSIWYG wave existed to remove.

So a programme page is edited as defined regions, each declaring what it
accepts, marked with `edit_region()` in the real public template:

| region | marked on | what the author can do |
|---|---|---|
| masthead title | the `<a>` itself | edit (was already done) |
| availability synopsis | the map, or the no-map island | edit |
| `promotions` | the supporting-content wrapper (`tlec`), the side column (`episode`) | **add**, edit, reorder, remove |
| `promotion` | each card's own `<li>` | select, reorder, remove |
| `children` | the episode-guide box | **add**, reorder, open |

**The palette is region-aware**, which is the thing that makes it feel like an
editor: standing in the promotions area offers a featured item, standing in
the episode list offers an episode, and neither offers the other. The region
says what it accepts (`data-edit-accepts`) and `assets/js-admin/editor/
regions.js` holds only the wording.

### The affordances are injected CLIENT-SIDE, and that is load-bearing

`local/bin/wysiwyg-structural-identity.sh` strips every `data-edit-*`
attribute and the one delimited shell block and then requires the editing and
published markup to be **identical**. A server-rendered "add one here"
placeholder is an element the published page does not have: it would survive
attribute-stripping, the diff would stop coming out empty, and the proof that
the editing surface cannot drift from the real page - which is the entire
reason this editor exists, after a reported bug that was exactly that drift -
would be gone.

So every button, bar, handle and invitation this wave adds to a page is
created by `regions.js` after mount. The served markup stays byte-identical.
This is the same reasoning as the in-site link rewriting.

### Empty regions are invisible, so the region is marked higher up

A programme with no featured items renders **no panel at all** - the template
wraps the whole thing in `{% if promotions or clips or galleries %}` - so
there is nothing to click and nothing to hover, and an author would conclude
the feature does not exist.

The regions are therefore marked on an element that renders
**unconditionally** - the supporting-content wrapper, the side column, the
episode-list box - rather than on the list inside it. A region holding nothing
gets a visible invitation with a sentence saying what the thing is; a region
holding something gets a quieter button. Same for the episode list.

### A featured item is "just a block", and stays a separate code path

The author's experience, which was the requirement:

> "to the user, adding a promotion should just look like placing any other
> block, a special kind of block with a link and an image, that's it, though
> the same internally."

And the architecture, decided explicitly:

> "the promotion entity on programme pages will be separate but edited in the
> wysiwyg programme root editor."

So **there is no shared persistence adapter** between the `Promotion` entity
and the `Promotions` content block, and no common interface forced between
them. In an article, a promotions block is still an `admin_document_block` row
going through the document save. On a programme page, placing a featured item
creates a real `promotion` row through
`App\Admin\Controller\Api\CatalogueApiController`. Two code paths.

**The consistency job is in the inspector, not the architecture** - same
fields, same order, same wording, same card - so the author cannot tell, and
does not need to be able to tell, which of the two they are looking at. A
shared adapter would have to generalise over a JSON payload in one table and a
row with nineteen columns and two nullable foreign keys in another, and the
generalisation would be bigger and leakier than either.

### Weighting is ASCENDING, and the form screen said otherwise

`PromotionRepository::findActivePromotionsByContext()` orders by
`promotion.weighting ASC`, so a **lower** weighting sorts **first**. The
promotion form's help text said "Higher sorts first where several promotions
compete for one slot", which was simply wrong, and is corrected - it matters
now that dragging a card is how the order is set. Reordering rewrites the
whole context's weightings ascending in steps of ten, so there is room to put
one between two others from the form screen without renumbering.

### Creation is contextual: there is no parent field

> "An episode does not have a parent field. It belongs to a programme because
> somebody added it to that programme."

`POST /admin/api/catalogue/child` takes the parent from the subject the PAGE
declared, not from something a person chose, and checks it against what that
parent can actually contain rather than trusting it. The panel states whose
page you are adding to, in words, because that is the only confirmation needed
and it is the thing that would otherwise be a dropdown of the whole catalogue.

`position` defaults to one past the highest among the parent's children and is
never typed. Enter adds and stays, so a run of twelve episodes is twelve
titles - which is the rapid entry section 9 asked for.

**No Version is created in that flush.** `version.programme_item_id` is NOT
NULL and Doctrine orders INSERTs within one flush however its commit-order
calculator likes, so a version can be ordered before its programme item and
fail hard. Admin has always avoided this because the *shape* of the UI
prevented it; this keeps that discipline exactly, and names the versions screen
in its answer instead.

### The episode list is DERIVED, and the UI says so

A programme's episode list comes from its children. "Add an episode" does not
add a row to a list, it creates an episode that then appears there. Both the
injected region note and the panel say this out loud, because otherwise
reordering feels arbitrary - and `position` is named as the stored field that
dragging changes.

One real limit: **`setPosition()` is on `Programme`, not on `CoreEntity`**,
even though `position` is a column on `core_entity`. A `Group` - a gallery or
a collection - has no setter for it in the pinned vendor package. So a gallery
sitting among a brand's children is skipped by a reorder rather than written
to, and the answer's `reordered` count reports what actually moved so the UI
cannot claim otherwise.

### Where a picker is unavoidable, it searches; it never lists

Four things, all four needed for it to be usable, and the first three are
server-side:

  * **Type-ahead over title AND pid**, capped, debounced, with each answer
    carrying the sequence number of the request that asked for it - so a slow
    answer to "bra" cannot overwrite a fast answer to "bramble".
  * **A hierarchy path**, not a bare title. "Series 2" is not an answer when
    the catalogue has twelve of them; "Bramble Hill > Series 2" is.
    `CatalogueQueries::decorate()` resolves the whole result set's ancestry in
    **one** query, because a recursive walk per row is N queries for a list
    that exists to be typed at.
  * **Scoped by the SERVER, from the job name.** `for=parent`,
    `for=promotion-target`, `for=clip`, `for=person`. The client cannot choose
    its own scope, so it cannot offer an invalid one: `for=parent` excludes
    the thing itself and its whole subtree and no amount of typing gets around
    it. Cycle safety is not something the UI is trusted with, and it is the
    same `ancestry NOT LIKE` exclusion `containerChoices()` always used.
  * **Recently-used first**, kept per browser in `localStorage` and sent as
    `recent`. A convenience that nothing depends on, which is why
    `localStorage` is right for it and a database column is not. Every read
    and write is wrapped, because it throws in a private window.

It says when it capped its answer, in a sentence the server writes - without
that, somebody concludes the thing they want is not in the catalogue.

### What was audited

Every choice field, not just the episode parent. `coreEntities(?type, search,
page)` already had the search plumbing; the UI simply was not using it.

| field | was | now |
|---|---|---|
| episode/series parent | `<select>` of every container | `for=parent`, cycle-safe |
| a featured item's target | `<select>` of every entity | `for=promotion-target` |
| a featured item's picture | `<select>` reading `title (pid)` | `for=picture`, thumbnails |
| a clip on a block | `<select>` of every clip | `for=clip` |
| gallery membership | `<select>` | `for=gallery` / `for=member` |
| a collection's members | `<select>` | `for=member` |
| contributors | `<select>` of every person | `for=person` |
| services | `<select>` of every channel | `for=service` |
| versions on a broadcast | `<select>` | `for=version` |

**The form screens still use their `<select>`s.** The search endpoints exist
and are proven for all nine jobs, and the editing surface uses three of them
(target, picture, parent). Replacing the `<select>` inside
`App\Admin\Form\Field` would change every form screen at once and is the
obvious next step, not this wave's.

### The catalogue tree

`GET /admin/api/catalogue/tree` answers one level at a time, because the whole
tree is the catalogue and nobody wants it. `child_count` is one grouped
subquery, not a query per row, and is what decides whether a node has a twisty
- asking first and finding nothing is how a tree gets a row that expands into
emptiness.

It is **not** a second navigation for the admin. The editing surface keeps its
`/admin/edit` prefix on every in-site link, so the normal way to reach a
programme is to browse the site to it. The tree is for the question the site's
own navigation cannot answer: what is the shape of this part of the catalogue,
and is this episode under the series I think it is? Every node's label is a
link to that programme's own editing surface, so clicking one leaves the panel
rather than loading into it. A map, not a frame.

### Why a create answers `reload: true`

A featured item's card is rendered by the real public template with the option
set **that template chooses** - `h_tag`, image sizes, branding, whether the
synopsis shows at all (`programme.isRadio()`). Re-rendering one from the API
would mean copying those options into a second place, and that copy is the
second-renderer bug.

So the server decides, per write, whether what changed is something the public
template renders, and says so. A headline typed on a card does not need the
page back. A new card, a different target, a new picture or a new order does -
and the card the author ends up looking at is then literally the visitor's
card.

### `/images/ic/{recipe}/{pid}.jpg` - the extension is now advisory

A real bug, latent in the catalogue only because the sample media is all JPEG.

Three callers have only a **pid** and had to assume an extension - a content
block stores a pid, a featured item's picture is a pid, and
`App\DsShared\Utilities\Image\ImagePresenter` is constructed with a pid string
and no services - and all three appended `.jpg`. A PNG therefore rendered
correctly on a programme page, where `ImageEntityPresenter` asks the `Image`
entity for its own URL and so knows the extension, and as a flat **placeholder**
everywhere a pid is all there is.

`ImagePresenter` cannot be fixed in place: a presenter that queried the
database to resolve a filename would be a presenter doing I/O, and it is
unit-tested as a value object. So the fix is in two parts:

  * `App\Media\MediaRepository::findImageByPid()`, used by
    `App\Controller\ImageController` as a **fallback** when the exact filename
    is not stored. An exact match still wins, so nothing that was already
    right changes. This is honest rather than lenient: the pid is the
    picture's identity, the extension is not, and nothing resamples or
    converts anything - the original bytes are served for every recipe, with
    the stored mime type.
  * `App\Admin\Media\PictureThumbnail`, so that Admin's own thumbnails are
    built with the extension the row actually has instead of three copies of
    `'/images/ic/160x90/' . $pid . '.jpg'`.

Proved with a real PNG: `/images/ic/160x90/<pid>.png` and
`/images/ic/160x90/<pid>.jpg` both answer 200 `image/png` with the same bytes,
a pid with no file still gets the placeholder SVG, and an exact JPEG match is
unaffected.

### Two traps worth writing down

**`edit_region()` silently dropped a `Pid`.** The option loop skipped anything
not `is_scalar()`, and `Promotion::getPid()` returns a `Pid` **value object**.
So `edit_region('promotion', {item: promotion.getPid()})` emitted
`data-edit-region` and `data-edit-position` and no `data-edit-item` at all:
the card rendered, looked marked up, and could not be selected. Nothing failed
and nothing said why. `App\Admin\Twig\EditingExtension` now casts any
`__toString`-able object, once, rather than every template remembering `~ ''`.

**`PidGenerator::generate()` takes a TABLE, not a type.** A brand, a series, an
episode and a clip are one table with a discriminator, so it is
`generate('core_entity')`. Passing `'episode'` is refused by its allow-list,
which is the allow-list doing its job.

### The JSON API gained five endpoints

    GET  /admin/api/catalogue/search        ?for=<job>&q=&exclude=&recent=
    GET  /admin/api/catalogue/tree          ?parent=   one level
    GET  /admin/api/catalogue/programme/{id} the facts BEHIND the page
    POST /admin/api/catalogue/promotion     create | update | delete | reorder
    POST /admin/api/catalogue/child         create | reorder

Same protection as every other `/admin` path - the deny-by-default prefix rule
runs before the router - and the same hand-written CSRF check on every
mutation. `App\Admin\Controller\Api\AdminJsonController` now holds that check,
and `body()`, `plain()`, `subject()` and `intOrNull()`, **once**: three copies
of a CSRF check is three places for one of them to be forgotten, and the one
that is forgotten is the hole.

`InlineApiController::choices()` kept its docblock saying it is "deliberately
the only choices call", on the argument that a chooser offering programmes,
services and master brands from one endpoint is a database browser. That
argument was right about the shape and wrong about the conclusion: a **list**
is a database browser; a **search** that returns five answers with their
hierarchy is answering a question, and there is no way to re-parent an
episode, point a featured item at a programme or credit a person without
naming something that is not on the page in front of you.

### What still needs a form screen

Honestly, and by design - the rule is still "if somebody would only ever reach
for it while working on a page, it belongs in the page editor":

  * a featured item's **dates**, `promoted_for`, and its medium and long
    synopses. Five of nineteen columns are offered in the panel; a start date
    eleven months out is not something you reach for while looking at a page.
  * **versions, broadcasts and media**. An episode created in context has no
    version, deliberately (the flush-ordering trap), and the answer names the
    versions screen.
  * **credits**, gallery membership and collection membership. The search
    endpoints for all three exist and are proven; the panels are not built.
  * **re-parenting** an existing programme. `for=parent` is cycle-safe and
    proven; nothing in the editing surface calls it yet.
  * everything a **series page** would want, because at the time
    `templates/find_by_pid/example_entity.html.twig` was still the upstream
    placeholder that renders "It Lives!". In-context episode creation for a
    series was reached from its **episode guide** and from the bar on any
    programme page, not from the series page itself. (The series page was
    built by the next wave; the collection and season pages later still.)

**Four of these five were built by the next wave** - the searchable selects on
every form screen, the credits panel, the two membership panels,
re-parenting, and the series page. See "Finishing the admin" below for what it
did and what is still a form screen after it.

### What was checked

Observed, on the running application:

  * **the structural-identity proof, 17 surfaces, all identical** -
    `local/bin/wysiwyg-structural-identity.sh` over the front page, three
    programme pages (brand, episode, clip), the episode guide, clips,
    galleries, podcast, feature and profile listings, two schedule pages, one
    feature and three profiles. The public-against-itself control passed on
    every one.
  * **the lossless round trip, all four documents** -
    `local/bin/document-round-trip.sh`: GET, through the editor's own
    serialiser in node, POST save, GET again, every stored field equal. The
    article has a two-column row with a table, a Text block, a pull quote, a
    picture and clips in the main column and links, questions and galleries in
    the side column.
  * **the document model in node** - `node tests/js/document-model.test.js`,
    19 tests, 0 failures: the round trip, prose HTML in twelve shapes, the
    Enter/Backspace/selection/undo commands over a real `EditorState`, the
    carried-field split, and **that every standalone picture and pull quote
    admits a `NodeSelection` at its own position while media carried inside a
    Text block has no position at all** - which is the mechanical half of
    "you can click it", and the reason the fix was to convert rather than to
    make the carried state clickable.
  * one block rendered by the server for both columns, and the class strings
    differing between them exactly as `content_block.html.twig` says they
    should
  * a `pullQuote` block saved through the API, stored as its own row, and
    rendering on the PUBLIC page as a `blockquote.full-quote` with its
    citation and no empty paragraphs around it
  * **the development article's carried media converted**, through the
    editor's own `splitCarriedFields()`: the Text block's picture and quote
    are now a standalone `image` block and a standalone `pullQuote` block
    immediately after it. Afterwards the page has exactly two `blockquote`
    elements and two picture blocks, all four of them standalone and
    therefore atom nodes in the editor; the Text block's component contains no
    `img` and no `blockquote` at all; and every word, caption and attribution
    is still on the page (checked string by string). No document carries any
    media now - checked on all four.
  * the sanitiser, through the render endpoint: `onclick` and a `<script>` in
    one prose body came back as `<p>Kept <strong>bold</strong></p>`
  * a programme renamed in place: the row changed, the editing page showed it
    immediately, and the public page showed it immediately too once
    `ProgrammeCacheReset` was wired (before that it lagged by up to the
    120-second `cache.programmes` lifetime, which is how the lag was found)
  * `<b>Doctor</b> &amp; Who<script>x</script>` posted to a title field stored
    as `Doctor & Whox`; an unknown field and an empty title both refused 422
  * the navigation: per-programme scope proved by writing a link scoped to
    `b006q2x0` and seeing it on Doctor Who and NOT on The Archers; Home first
    on both; Features/Profiles on Doctor Who only, where the documents hang
  * `/admin/api/*` refused **403 unauthenticated** (palette, document, choices,
    nav, field, blocks/render, picture) and **403 with a bad CSRF token** while
    authenticated (field, blocks/render, nav, picture, pages/{id}/save)
  * `/admin/edit/<path>` refused 403 unauthenticated; 404 with a sentence for a
    path that matches no route, and for one that matches a redirect
  * `yarn run gulp-ci`: 28 manifest entries, the revved bundle fetches 200 as
    `application/javascript` (397KB, React and ProseMirror compiled in), the
    revved stylesheet 200 as `text/css`, the shell references both revved
    names, and the bundle parses under `node --check`
  * `local/bin/wysiwyg-css-scope.sh`: zero hex literals outside the one
    `:root` block in both `admin.css` (237 selectors) and `wysiwyg.css` (75),
    no shadows, no gradients, radii only `0`/`.3rem`, and **every one of
    `wysiwyg.css`'s selectors scoped to a `.wy-` class or `:root`** - it is
    loaded into a real page and must not be able to restyle it, and that is a
    difference the structural-identity check could not catch because it is a
    difference in style and not in markup
  * `/programmes`, `/programmes/b006q2x0`, `/articles`, `/profiles`,
    `/schedules/p00fzl6p`, the feature, a profile and an episode page all 200
  * every admin screen still 200s, including the three taken off the
    navigation; `/admin/pages/{id}/editor` 302s to the new surface
  * `admin:rebuild-denormalised --check`: nothing to do, after all of it
  * `docker-compose logs php`: zero exception lines across the session
  * `phpstan --level 2 src/Admin`: no errors
  * `phpunit`: `Tests: 2741, Assertions: 8383, Errors: 1, Failures: 1` -
    the baseline exactly, the same two known private-package consequences

**Not** checked, because this wave had no browser: that the editor mounts and
renders, that the inspector controls and the reorder buttons behave, that the
picture upload works from a file input, and how any of it looks. Two layout
faults WERE found and fixed from the user's own screenshots - the
`EditorView(element, …)` wrapper div breaking the grid, and
`white-space: pre-wrap` making Twig indentation visible - and both are
described above; whether the result looks right is still something only a
browser can say.

Not built: editing a broadcast from the schedule, a version's media from the
episode's player area, gallery membership on the gallery, credits on the
episode page, and creating a programme or a page in context. Those are the
surfaces still reached through the form screens.

Finishing the admin: pickers on the form screens, the series page, and the
rest of the panels
---------------------------------------------------------------------------

The wave after the programme-pages one. It is that wave's own list of what it
did not build, in the order the user put it in.

### The original complaint, finally fixed where it was made

> "to add an episode I shouldn't have to scroll a massive list of parent
> programmes unsearchable"

In-context creation had removed the need for a parent field *on the editing
surface*. The complaint was about a **form screen**, and every form screen
still rendered the whole catalogue into a `<select>`: the previous wave built
and proved ten picker jobs and then said so, in these words - "the form
screens still use their `<select>`s... replacing the `<select>` inside
`App\Admin\Form\Field` would change every form screen at once and is the
obvious next step, not this wave's."

That is what this is. `Field::searchable('parent', $excludeSubtreeOf)` marks a
select as a picker job, `templates/admin/_field.html.twig` puts
`data-admin-picker` on the wrapper, and
`assets/js-admin/forms/index.jsx` mounts the **same**
`assets/js-admin/editor/Picker.jsx` the editing surface uses, against the
**same** `/admin/api/catalogue/search`. There is one picker in this
application. Fifteen fields across eight screens now search:

| screen | field | job |
|---|---|---|
| a programme | parent | `parent`, excluding its own subtree |
| a programme | image | `picture`, with thumbnails |
| a featured item | appears on | `programme` |
| a featured item | promotes a programme | `promotion-target` |
| a featured item | or an image | `picture` |
| a broadcast | version | `version` |
| a broadcast | service | `service` |
| a credit | contributor | `person` |
| a gallery's contents | picture | `picture` |
| a collection's contents | programme | `member`, excluding the group |
| a page | belongs to | `programme` |
| a network | default service | `service` |
| a network | image | `picture` |
| a master brand | image | `picture` |

`network` and `master_brand` are deliberately **not** in that list: there is
no search job for either, they are a handful of rows each, and inventing two
server-side jobs for a list that fits on one screen would be scope for its own
sake. The clip field on a content block is not either - it stores a **pid**
and every picker job answers with row **ids**, so it needs a pid-valued job
rather than a wrapper.

### How it degrades, which was the hard constraint

The form screens are the fallback path for everything the editing surface
cannot do - versions, broadcasts, media, a featured item's dates - so they
must not become the fragile path. Three things make that true rather than
intended:

**The control is hidden, never replaced.** `assets/js-admin/forms/takeover.js`
has the contract written out: after a takeover exactly ONE element submits
under the field's name (a hidden input), the select keeps its options and its
value and loses its name, the wrapper is `hidden`, `id="f-<name>"` moves to the
mount so the error summary's `#f-<name>` link still lands on a control, and
the server's help text is hidden because the picker shows it again. `revert()`
undoes every one of those, and is used BOTH by the "Show the full list
instead" button and by the recovery path when a mount throws. One way back.

**The options are the allow-list.** `Form::handle()` refuses a select value
that is not one of the field's own options, so a picker result from outside
them would be refused on submit - and because the options are already in the
page, the picker says so immediately instead. This is what lets the
server-decided search scope (`for=parent` offers every container) and the
field's own narrower scope (an episode's parent select offers brands and
series) differ without the field being unsafe.

**Nothing on the page depends on the bundle having run.** It is loaded
`defer`, only by a form whose `form.hasPickers` is true, and the configuration
is an inert `<script type="application/json">`. There is no inline script on
an admin screen at all.

`tests/js/form-picker.test.js` drives `takeover.js` in node over a
sixty-line hand-written DOM stub - the same argument `prosehtml.js` is written
on: over a closed, known-small surface a stub is smaller than a DOM
implementation and says more about what is actually relied on. What the stub
implements IS the list of what takeover.js depends on.

### The series page was an upstream placeholder

`/programmes/<a series pid>` rendered
`templates/find_by_pid/example_entity.html.twig` - the upstream placeholder
whose heading is literally "It Lives!" and whose own comment says it exists
"for find by pid pages that we have not yet started working on". A
non-top-level `ProgrammeContainer` is the only thing that reaches
`SeriesController` (`FindByPidRouterSubscriber` sends a parentless one to
`TlecController`), and a series is a normal thing to click to: from an episode
guide, from a breadcrumb, from the catalogue tree.

It is now a real page: `templates/find_by_pid/series.html.twig`, built out of
the pieces the episode guide and the episode page are built out of -
`ds_shared('entityContext', …)` for where it sits, `ds2013('episodeGuideList',
…)` for the episodes with their next-on badges and the guide's own pagination,
`ds2013('programme', clip, …)`, `ds2013('group', gallery, …)`,
`ds2013('promotion', …)`. There is **no second renderer** for an episode row.

**Not the brand page**, and that was a decision: reusing `TlecController`
would mean the DsAmen map, fifteen injected services and five external APIs
for a page whose content is a list of its own children. `entityContext` is
asked for with `include_self: false`, because the series' own name is the
heading right after it and "Bramble Hill, Series 1 / Series 1" reads as a
fault.

`find_by_pid` was **already** in `SurfaceRegistry`, so `/admin/edit/programmes/
<series pid>` was already being rendered - at the placeholder, with nothing
marked up on it. The template marks the title, the description, the
featured-items panel and the episode list, so in-context episode creation for
a series is reachable from the series itself rather than only from its episode
guide. Both series pages are in the structural-identity list and pass.

### The surface list now lives in the check

`local/bin/wysiwyg-structural-identity.sh` run with **no arguments** checks
every surface the fork claims - nineteen when this was written, twenty since
the collection and the season got pages, and the script prints the count
rather than this file asserting it. The list used to live only in this file,
which meant "17/17" depended on somebody pasting the right seventeen paths -
and a surface added without being pasted in was a surface nobody checked.
Adding a surface is: mark the regions in the template, add the route to
`SurfaceRegistry`, add the path to the array at the top of the script.

### The three panels that were missing

**Credits** (`assets/js-admin/editor/Credits.jsx`). A contribution is a
contributor, a credit role, a position, and a character name for a drama
credit. **The person is a picker and the role is a select**, and that
difference is the whole argument: a catalogue has as many people in it as
programmes, so the person is searched; the roles are a closed shared
vocabulary of a few dozen words in `credit_role`, so a catalogue with
"Presenter", "presenter" and "Pres." in it is a catalogue whose credits cannot
be grouped. Somebody not in the catalogue is added on the People screen and
the panel says so - two spellings of one name is two people.

The credits region is marked on the episode page's credits component, which
renders only when there ARE credits. That is deliberate rather than a breach
of the empty-region rule: the only always-rendering element available is the
episode's whole side column, which already carries the featured-items region
and would then say "Credits" above the featured items. An episode with no
credits is reached from the **Credits** button in the editing bar, which opens
the same panel.

**Membership** (`assets/js-admin/editor/Members.jsx`). MEMBERSHIP IS NOT
PARENTAGE, and this is the panel that distinction exists for: a gallery's
pictures and a collection's programmes are `membership` rows
(`member_image_id` / `member_core_entity_id`, one nullable column each), read
by `ImageRepository::findByGroup()` and
`CoreEntityRepository::findByCoreEntityMembership()`. A gallery whose pictures
were added as *children* appears in the navigation, has a page, and the page
is empty. A gallery takes pictures and a collection takes programmes, and the
**server** decides which from the group it is handed - so the client cannot
offer a programme to a gallery, the same reasoning as every other scope here.
The region is marked on the gallery page's own wrapper, which renders
unconditionally.

Unlike a core entity's, `Membership::setPosition()` exists for every member,
so a membership reorder moves the whole list rather than skipping rows the
pinned vendor package has no setter for. That asymmetry with
`reorderChildren()` is worth knowing about.

**Re-parenting** (`assets/js-admin/editor/Move.jsx`), reached from "Where it
belongs" in the bar. This is the ONE place a parent is a field: section 1 of
`docs/admin-editing-design.md` is about creation, which `/catalogue/child`
keeps, and moving something is the other case the same document names, because
the thing being chosen is by definition not the page in front of you. The
panel says what the write does before it does it - ancestry and `tleo_id` for
the whole subtree, every aggregate on both parents' ancestors, the branding,
the navigation strip and the list it appears in - and the server refuses a
cycle and a wrong type **whatever the panel offered**: `for=parent` deciding
what to show is a convenience, and the write is where safety has to be. The
cycle check is a prefix test on the materialised path, not a walk.

### A dead click that is now a sentence

An episode or a series shows its ancestors' **cascading** featured items in
the same list as its own, and the domain `Promotion` exposes neither its
context nor its cascade flag, so no template can tell them apart. Selecting a
cascaded card used to hand the panel a card it did not have, and the panel
rendered `null` - a click with no result and no explanation. The surface now
checks the card against what the catalogue API said belongs to THIS programme
and says whose it is instead.

### Drag-and-drop, beside the arrows and not instead of them

`assets/js-admin/editor/dragorder.js` is native HTML5 drag-and-drop with no
library, and `Ordered.jsx` is the one ordered list the three panels share -
each had its own twenty-five lines of up/down buttons computing the same
reorder.

**The arrows stay.** The task said "real drag-and-drop instead of the up/down
arrows", and taking them away would have been a regression in the one
dimension nobody notices until somebody cannot work: native drag-and-drop has
no touch support, and a list that can only be dragged cannot be reordered with
a keyboard or a screen reader at all. So dragging is what a person reaches for
and the arrows are what always works, and the drop target is the same row.

The handle is what is draggable, never the card: a featured item's headline
and description are `contenteditable`, and a draggable element containing an
editable one means selecting a word starts a drag.

`reordered(keys, moving, target, after)` is one function, used by the page's
own cards and by every panel list, and tested in node - because the
off-by-one when the row being moved started ABOVE the row it was dropped on is
the bug that makes dragging down by one appear to do nothing.

### The JSON API gained three more endpoints

    POST /admin/api/catalogue/credit    create | delete | reorder
    POST /admin/api/catalogue/member    create | delete | reorder
    POST /admin/api/catalogue/parent    move it, cycle-safe

Same protection as every other `/admin` path, same hand-written CSRF check,
same `AdminJsonController` base. `GET /admin/api/catalogue/programme/{id}` now
also carries `credits`, `members`, `roles`, `contributionsCount`, `hasMembers`,
`membersAre` and `parent`, because the panels need the stored facts behind the
page and the public templates have no business rendering them into the markup.

Each of the three is a different table on purpose and they are **not** one
"relationship" endpoint: a credit is a contribution, a member is a membership
row, and a parent is a column on the entity itself. Generalising over the
three would be bigger than any of them - the same argument as the featured
item and the promotions block staying separate.

### The stray `</ul>` on a brand page

`templates/find_by_pid/tlec.html.twig` opened `<ul class="grid">` inside
`{% if promotions or clips or galleries or recipes_enabled %}` and closed it
**outside** that `if`. Pre-existing upstream and invisible on the flagship
brand, which has all four. Observed on Coast Road (`b0100060`), which has
none: 4 `<ul>` and 5 `</ul>` before the fix, 4 and 4 after, with Bramble Hill
unchanged at 5 and 5.

### What was checked

Observed, on the running application:

  * **structural identity, 19 surfaces, all identical** -
    `local/bin/wysiwyg-structural-identity.sh` with no arguments. The two new
    series pages remove 24 editing attributes each and the remainder is
    byte-identical to the published page; the public-against-itself control
    passed on all nineteen.
  * **the ten picker jobs, against the real catalogue** - `parent`,
    `promotion-target`, `picture`, `clip`, `gallery`, `member`, `person`,
    `service`, `version`, `programme`, each answering with a hierarchy path
    and the server's own capping sentence where it capped ("Showing 25 of 56.
    Type more to narrow it down."). Search by **title** ("bramble" ->
    Bramble Hill, and the collection under it with its path) and by **pid**
    ("b0000sr2" -> Series 2, path "Bramble Hill").
  * **cycle safety from the endpoint** - `for=parent&exclude=45` offers
    neither 45 nor 43, which is inside it.
  * **a form screen saving with no JavaScript involved at all** - the
    programme form read back from the server and posted as
    `application/x-www-form-urlencoded`, with no bundle executed: the served
    HTML has exactly ONE control named `parent` (a `<select>` with 14 real
    options, its `id="f-parent"` and its `aria-describedby`), and posting it
    with `parent` and `image` changed wrote both and redirected 302. Changing
    them back restored the row.
  * **the server refusing an invalid parent** - posting `parent=9` (itself)
    and `parent=10` (an episode, not a container) both answered **422** with
    "Parent is not one of the options." and left the row alone.
  * **the takeover contract in node** - `node tests/js/form-picker.test.js`,
    22 tests, 0 failures: which element submits and under what name, the id
    moving, the help text, the allow-list, revert restoring the page the
    server sent, revert being idempotent, a disabled or nameless select being
    left alone, and the eight drag-order cases.
  * **the forms bundle booting with no picker on the page** - run under a stub
    `document` in node: it asks for `.ad-picker-config`, finds nothing, and
    returns without throwing.
  * **the credits endpoint** - a credit created on an episode
    (`contributions_count` refreshed to 1 by the Denormaliser, the person and
    the character name both on the PUBLIC page), reordered (six credits
    reversed and restored), and deleted (the name gone from the public page
    again). A contributor id that does not exist and a missing role are both
    refused 422 with a sentence.
  * **the membership endpoint** - a programme added to the collection and a
    picture to the gallery, both reordered (six reversed and restored) and
    both removed; a duplicate refused; a brand refused as a group with
    "a brand's episodes are its children, which is a different thing".
  * **re-parenting** - an episode moved to Series 2 and back through
    `/admin/api/catalogue/parent`, with the denormalisation report naming the
    aggregate counts and `first_broadcast_date` it recomputed. A cycle
    (brand under its own series), a thing under itself, and an episode under
    an episode all refused 422; a no-op move answered `moved: false` and did
    not reload.
  * **in-context creation from the series page** - an episode created with
    parent 43 at position 4, appearing on the public series page, then deleted
    from the form screen. 56 core entities before and after.
  * `/admin/api/catalogue/{credit,member,parent}` refused **403
    unauthenticated** (the firewall, before the router) and **403 with a bad
    CSRF token** while signed in - the two halves, through
    `local/bin/admin-api.sh anon` and `nocsrf`.
  * **the round trip** - `local/bin/document-round-trip.sh`, all four
    documents; `node tests/js/document-model.test.js`, 19 of 19.
  * **the CSS scope** - `local/bin/wysiwyg-css-scope.sh`: `wysiwyg.css` 121
    selectors, every one `.wy-` or `:root`; `admin.css` 277; no hex outside
    `:root`, no shadow, no gradient, radii 0 and `.3rem`.
  * `phpstan --level 2 src/Admin`: no errors. The new `SeriesController` is
    clean too; the three errors in `src/Controller/FindByPid` are pre-existing
    `DateTimeImmutable::wasWithinLast()` calls in `TlecController` and
    `EpisodeController`.
  * `phpunit`: `Tests: 2741, Assertions: 8385, Errors: 1, Failures: 1` - the
    baseline exactly.
  * `admin:rebuild-denormalised --check`: clean, and the catalogue back in its
    documented state - 56 core entities, 12 brands, 34 episodes, 414
    broadcasts, 2 promotions, 14 contributions, 15 memberships.
  * `docker-compose logs php`: zero exception lines across the session.
  * every public page and admin screen touched answering 200, and the revved
    `admin-forms.js` served as `application/javascript`.

### THE SHARED PICKER STYLESHEET

`src/Admin/Css/_picker.scss` is imported by **both** `assets/sass/wysiwyg.scss`
and `assets/sass/admin.scss`, and its selectors stay `.wy-` on a form screen
too. That is not a slip: one React component is mounted in both places, and a
`.ad-`-prefixed copy of its rules would be a second thing to keep in agreement
with the component - the failure mode being a control that works on one screen
and looks broken on another. `wysiwyg-css-scope.sh` requires every selector in
`wysiwyg.css` to begin with `.wy-` or `:root`, so keeping the component's own
names is what lets the partial satisfy that rule wherever it is loaded. The
host stylesheet only says where the component SITS (`.ad-picker` in
`_admin.scss`).

### Two bundles, not one

`gulp-ci` now builds `web/assets/js/admin-forms.js` (150KB: React, `api.js`,
`Picker.jsx`) beside `admin-editor.js` (420KB: the whole editing surface,
ProseMirror and all). The manifest has **29** entries. Serving the whole
editor to a screen that wants one combobox would be paying 420KB for a text
input, and `admin-editor.js` is loaded only by the editing shell.

### Not built, and honestly named

  * **A browser has still never run any of this.** Everything above is the
    server's answers, the markup it served, and the no-DOM logic in node. That
    the picker panel opens, that a drag shows its drop indicator in the right
    place, that the credits panel looks right - all of it needs a browser.
  * ~~**Collection and season pages are still the "It Lives!"
    placeholder.**~~ Built: see "A collection's page, and a season's" below.
    Both render `templates/find_by_pid/group.html.twig`, both are editing
    surfaces, and a collection's membership is editable on its own page
    rather than only from `/admin/programmes/{id}/members`.
  * **A featured item's dates, `promoted_for` and its medium and long
    synopses** are still form-screen only, deliberately: a start date eleven
    months out is not something you reach for while looking at a page.
  * **Versions, broadcasts and media** are still form screens, and an episode
    created in context still has no version (the flush-ordering trap).
  * **The clip field on a content block** is a pid, and every picker job
    answers with row ids, so it did not get a picker.
  * **`network` and `master_brand`** have no search job, by choice.
  * **Segments** have no panel and no page of their own.

Finding a programme, and opening it
-----------------------------------

`/admin/programmes` used to be a flat list of every row in `core_entity`,
newest first, fifty at a time. That is a report, not a way to find anything:
the catalogue is a tree and the list flattened it, so the only way to work out
where an episode sat was to read its parent column and search again.

### The drill-down

It is now **one level at a time**, with two modes decided by the query string
and nothing else:

| query string | what you get |
|---|---|
| nothing | the top-level programmes (`parent_id IS NULL`) |
| `?inside=<id>` | what is inside that programme, with a breadcrumb back up |
| `?q=` or `?type=` | the old flat list, across the **whole** catalogue |

Search is deliberately **not** scoped to the level you are standing on. A
search that can only find things in the folder you already opened is a search
that cannot find the thing you were looking for, and knowing the title is the
case where drilling is the wrong tool - three levels of clicking to reach
something you could name. The two modes are the two ways people actually
arrive, and the screen does not pretend one of them is enough.

`inside` rather than `parent`, because principle 5: the author is standing
inside a brand looking at its series, and the word for that is not a foreign
key.

### "Inside it" and "Contents" are different columns on purpose

Drilling follows `core_entity.parent_id`. What a **gallery** or a
**collection** shows on its page is the `membership` table (see
`CatalogueQueries::membersFor()`), which is a different list entirely - a
collection holding twelve programmes has twelve members and, usually, no
children at all.

So the list offers one affordance or the other, on the strength of two
subqueries in `CatalogueQueries::level()`:

  * `child_count > 0` -> "n inside", which drills in;
  * a group type -> "n in it", which opens `/admin/programmes/{id}/members`.

Standing inside a collection says so in as many words, and offers the Contents
button, rather than showing an empty level and letting somebody conclude their
collection had been emptied.

### `CatalogueQueries::level()` is not `childrenOf()`, and the docblock says why

They return the same level and they answer different questions.
`childrenOf()` feeds the editing surface's tree panel and a programme's
episode list: a whole level, never paged, carrying what a *node* needs.
`level()` feeds this screen: **paged**, because a brand may have six hundred
episodes and a screen holds fifty, and carrying the **denormalised counters**
the list shows - which are the same numbers the public pages read, and the
only reason the list is worth looking at. The ordering is `childrenOf()`'s to
the character, because a level has one order and seeing it differently in the
tree and in the list would be a bug nobody could name.

### `/admin/programmes/{id}` opens the page

This is the one address anything in Admin links to when it means "go to this
programme", and what it does is **send you to the programme's own editing
surface** - the real public page with editing turned on. Principle 1 as a
route.

It is a redirect and not a render, because **admin screens are keyed by id and
editing surfaces by pid**, and only one of the two can be in a URL.
`ProgrammeController::open()` resolves the id to the pid and generates the
address through the router (`admin_wysiwyg` + `find_by_pid`), never by string
concatenation. Nothing else in Admin has to know a pid exists, which is why
every "go to this programme" link in Admin can be the same link.

A podcastable brand resolves in two hops and that is correct:
`/admin/programmes/9` -> `/admin/edit/programmes/<pid>` ->
`/admin/edit/programmes/<pid>/episodes/downloads`, because
`App\Controller\FindByPid\TlecController` redirects the brand page to the
downloads page and `WysiwygController` follows in-site redirects to editable
routes.

### It falls back to the form rather than 404ing

Three cases land on `/admin/programmes/{id}/settings` instead:

  * the **kind** of programme has no editing surface yet - a clip, a
    collection, a season;
  * the **pid** is one the public routes cannot match, which an imported
    catalogue can contain and Admin is exactly the tool for;
  * the row has gone, which is the only case that goes back to the list.

The editing surface would refuse such a page itself, with a sentence. But
being sent somewhere that refuses is a worse answer than being sent to the
screen that works, when Admin already knows which is which before it generates
the link.

**Which kinds have a page** is
`App\Admin\Wysiwyg\SurfaceRegistry::hasProgrammeSurface()`. It has to be a
second list beside `SURFACES`, because `find_by_pid` is **one route that
dispatches on the row's type** (`App\EventSubscriber\FindByPidRouterSubscriber`
turns it into one of the `App\Controller\FindByPid\*` controllers), so being
in `SURFACES` says "a programme page is editable" without saying which
*shapes* of programme page have had their regions marked up. Today:

    brand  series  episode  gallery  collection  season    a marked-up template
    clip  franchise    not yet

A collection and a season share **one** marked-up template, because they are
one page; the map in the test says so, which the registry itself cannot.
`franchise` is not work waiting to be done - `FindByPidRouterSubscriber` 404s
a franchise pid on purpose - so the only kind left is the clip.

`tests/Admin/Wysiwyg/SurfaceRegistryTest.php` **proves the claim** rather than
trusting it: it holds its own type -> template map and reads whether that
template contains `edit_field(` or `edit_region(`, so the registry cannot
claim a surface that has not been marked up, and cannot forget one that has.
It fails on both halves - verified when `collection` and `season` were both
false, by flipping `collection` to `true` before the template existed, which
is the exact mistake it exists to catch. It caught the same thing again in the
wave that built the page: the flag was flipped in one edit and the template
map in the test still named `example_entity.html.twig`, and the test failed
until both agreed.

### The form screen moved behind "All settings"

`/admin/programmes/{id}/settings`, route name `admin_programme_settings`. It
is **demoted, not deleted**: it is still the only route to versions,
broadcasts, media, the embargo flag, position and weighting, and the podcast
feed's metadata. Two things point at it, and both of them did before:

  * "All settings" on every editing surface
    (`App\Admin\Wysiwyg\SubjectResolver` supplies the address, and had to be
    repointed - `admin_programme_edit` now opens the surface, so the button on
    it would have been a loop);
  * the row's own "Settings" button in the list.

Its own header gained an **"Open the page"** button, shown only where there is
a page - a clip's would have reloaded the settings screen, which is the
fallback keeping a link safe rather than a button that does nothing. Its
breadcrumb now goes back to the **level** the programme is on, not to the top
of the catalogue, or the drilling you did to get there would be undone by the
way back.

Everything in Admin that cross-references a programme ("the programme this
broadcast is for", "where this picture is used") opens the page. The
breadcrumbs of the screens that hang off the settings form - versions,
contents, credits - go back to the settings form, because that is the chain
they are part of.

### Creating from the list is still contextual

The "Series", "Episode", "Clip" buttons in the header are the kinds that can
be created **where you are standing**, with the parent travelling in the link,
so creation from the list is contextual too (design doc section 1). The set is
computed by inverting `ProgrammeController::PARENTS`, so a button cannot offer
something the form then refuses. At the top level every creatable kind is
offered, which is what this screen has always done.

Creating a brand or a series now lands on **its page**, not on the form: a
brand just created is somewhere you can add an episode to. An episode or a
clip still goes to its versions screen, because it is not playable or
schedulable without one.

The programme's description and its picture
------------------------------------------

Two of the three things the root programme page still could not change about
itself. They are one panel, because they are the same part of the page
(section 4 of `docs/admin-editing-design.md`: "availability panel - synopsis,
image picker").

### Why the description is a panel and not an inline field

Everything else that is plain text on a programme page is edited where it is,
and on a brand page **with no map** the description still is - `tlec.html.twig`
renders `getLongestSynopsis()` verbatim there, so `contenteditable` over it is
honest.

Where there **is** a map, it is not.
`App\DsShared\Utilities\Synopsis` is given a length limit (250 on a brand
page, 300 on a podcast page), and over that limit it renders **the short
synopsis and the long one together** behind a "Show more" toggle, labels and
all. The text on the page is then two texts and some furniture, and making it
editable in place would save the furniture as the description.

So the panel reads the stored value from
`GET /admin/api/catalogue/programme/{id}` - which exists for exactly this, the
values *behind* the page - and writes it back whole through the same
`/admin/api/edit/field` endpoint every other field uses. That endpoint already
accepted `longSynopsis` and `image` on a programme; the gap was entirely in
the UI.

**A latent version of the same bug is still in `podcast.html.twig`**, whose
inline description field wraps `ds_shared('synopsis', entity.synopses, 300)`.
A podcast description over 300 characters would be editable in place and would
save the toggle's text with it. It is not reached by this wave's change and is
worth fixing the same way.

### The picture is the picker that already existed

`for="picture"` - the one the featured-item inspector and the block editor
use, which browses the shared `image` library and uploads into it in the same
panel. An `image` row is referenced by programmes, galleries, promotions and
blocks alike, so choosing one here is not a private copy for this page.

Changing it **reloads**, because the server answers `reload: true` and is
right: the picture appears several times on a programme page at several sizes,
chosen by the real templates, and patching one of them in place would leave
the others showing the old one.

**No picture of its own is not the same as no picture.** A blank `image_id`
inherits the parent's, and that inherited one is what a reader sees, so the
panel says which of the two situations it is - `inheritsPicture` in the API
answer. Saying "none" without that reads as a fault.

### The region is on the outer box, and that is the whole trick

`edit_region('facts', ...)` goes on:

  * `src/DsAmen/Presenters/Section/Map/SubPresenter/programme_info.html.twig` -
    the `div.br-box-secondary[data-map-column="programme-info"]`, the outer
    box of the availability panel;
  * `templates/find_by_pid/tlec.html.twig` - the `div.p-g-p.leading-gap` that
    wraps the no-map description, with the inline field left on the inner div.

Both of those render **unconditionally**. Everything inside them does not: the
image is skipped on a mini map, the synopsis is only rendered when there is
one. A brand with no description and no picture of its own would otherwise
have nothing on the page to click - the first of the three catches in section
7, and the same shape as the blank-article bug that cost a previous wave.

**Both branches are needed, and the second one is the first-run case.**
`MapPresenter::showMap()` is `getAggregatedEpisodesCount() or hasComingSoon()`,
so a brand that has just been created has no map at all. Without the region in
the no-map branch, a brand could not be given a picture until it had an
episode.

Verified on a brand created with nothing on it: the editing render carries
`data-edit-region="facts"`, the `longSynopsis` field, the programme name and
the promotions region with `data-edit-count="0"`. Both writes round-trip
through the API, and clearing the picture puts `image_id` back to NULL.

### `facts` is a region that OPENS, not one that adds

`regions.js` gained `opener()` beside `container()`. The difference is real:
a promotions region holds n cards and invites you to add one more, so it has a
count and an empty state. The availability panel holds **one** description and
**one** picture, always, sometimes blank - so there is nothing to count, and
`wy-region--empty`'s "nothing here yet" would be the wrong sentence about a
field that exists and happens to be empty.

### The navigation strip: already editable, and why it is not clickable

The **Navigation** button is in the editing toolbar on every surface, and the
panel is scoped to the right programme: `SubjectResolver::navProgramme()`
resolves the page to its `tleo_id`, so a brand, its series and its episodes
all edit the one strip they share. Verified: `programmePid` is `b006q2x0` on
all three.

What the strip does **not** have is an affordance on itself, and it cannot
have a server-rendered one. The `<ul class="br-nav br-nav--programme">` that
holds it is built by `App\Branding\SiteChrome`, whose markup is **cached** -
that is the entire reason `App\Branding\BrandingPlaceholderResolver` exists
and substitutes the title and the nav items per request. An editing attribute
written into the chrome would be cached and served to readers. The resolver
can only replace the items *inside* the `<ul>`, and wrapping them in an extra
element would add an element the published page does not have, which
`local/bin/wysiwyg-structural-identity.sh` would catch.

So making the strip itself clickable has to be done **client-side**, from the
editor, which is the same constraint as the floating admin button on public
pages.

### Which is what `markNavStrip()` does

`assets/js-admin/editor/regions.js` exports it and `Surface.jsx` calls it on
**every** surface, not only a programme page: the strip is chrome, an article
under a programme shows it too, and the "Navigation" button in the bar has
always been available there. It appends one `<li class="br-nav__item">` to
`ul.br-nav--programme` holding a button that opens the same `Nav.jsx` panel.

An `<li>` and not something floating, because the strip **is** a list and a
list item is the thing that lays out correctly in it at every width; the
alternative is positioning an element over a cached one whose height this code
does not know. Only `br-nav--programme`, not the bare `br-nav` above it - that
one is the site's own strip, and the programme's is what the panel edits by
default. It is idempotent, because `attach()` runs again after a create and two
buttons in the strip would read as a rendering fault.

It cannot use the editor's ordinary outline-on-transparent button: the strip is
**branded** markup, coloured from the programme's own palette rather than from
the theme, so accent-coloured text on a strip the branding may have painted the
accent colour is invisible. `.wy-nav-item .wy-button` takes the accent as a
**background** with `--theme-accent-fg` ink and a keyline - a keyline rather
than elevation, because this design language has no shadows.

**Checked**: the string is in the built bundle, the served editing markup for
`/admin/edit/programmes/b006q2x0` contains neither `wy-nav-item` nor the
button's label, and all 20 surfaces still pass structural identity. Nobody has
clicked it.

### The floating admin button on a public page was NOT done

Deliberately left for a decision rather than landed. The constraint is
understood and is the same one: the admin cookie is scoped to `/admin` and
public pages are cacheable, so a server-rendered button would be cached and
served to everyone, and the button has to be injected client-side after a
`fetch` to an `/admin/…` URL that answers the minimum and leaks nothing to an
anonymous caller.

What stopped it is the other end of that: the script has to be in
`base_ds2013.html.twig` and `base_ds_amen.html.twig`, which means **every
page this site serves gains a request to `/admin/…`, for every visitor,
signed in or not**. That is a traffic and privacy decision about the public
site, not an editor decision, and it should be taken deliberately. The
alternatives - only loading it behind a cookie the public pages cannot see,
or accepting the request - are both choices somebody should make rather than
inherit.

A collection's page, and a season's
-----------------------------------

The last two upstream placeholder pages. Both rendered
`templates/find_by_pid/example_entity.html.twig`, whose heading is literally
"It Lives!", and for a collection that was **user-visible from everywhere**:
the "Featured in..." box on every episode page and every clip page is
`GroupsService::findByCoreEntityMembership($x, 'Collection')`, and every card
in it pointed at the placeholder. It was the box advertising a dead end.

### One template, because it is one page

`templates/find_by_pid/group.html.twig` serves both. A collection and a season
are both `Group`s whose content is their `membership` rows, and the page that
answers "what is in this, and where does it sit" is the same page; the only
difference a reader can see is the sentence above the list, which arrives as
`contentsLabel` from the controller ("In this collection" / "In this season").
Two templates would be two renderers of one thing, which is the defect the
editor exists to remove.

Built out of pieces that already existed, so there is no second idea anywhere
of what any of it looks like: `ds_shared('entityContext', group)` for where it
sits, `ds_shared('imageEntity', ...)` for the picture exactly as the series
page does it, and `ds2013('programme', member, ...)` for each member with the
default `tleo::ancestry:item` title format - which is what says which
programme a member came from, and matters because a season's members come from
several.

### Membership is not parentage, and the pinned package only knows it one way

`bbc/programmes-pages-service` can answer this question in one direction and
not the other. `GroupsService::findByCoreEntityMembership()` takes a programme
and returns the collections it is in - that is the "Featured in" box - and
`ImagesService::findByGroup()` takes a gallery and returns its pictures.
**Nothing takes a group and returns the programmes in it**, because upstream
never built the page that would need it.

The package is pinned, so `App\Catalogue\GroupMembers` is one SQL statement in
application code - the same choice `App\Catalogue\ServiceProgrammes` already
makes for "what is on a channel". It answers in **pids**, and the controller
hands them to `CoreEntitiesService::findByPids($pids, 'Programme')`, which is
a real service method that hydrates real domain entities with their images,
master brands, networks and resolved ancestry, and which preserves the order
of the pids it was given. So the page gets proper `Programme` objects for the
ordinary presenters, and no half-built object is ever passed to a template.

`'Programme'` rather than `'CoreEntity'` is a filter with a reason: a
membership row can in principle point at another group, and a gallery is not
something `ds2013('programme', ...)` can render. The picker that adds members
is already scoped to episode, clip, series and brand server-side, so this only
matters for data that arrived some other way - and leaving such a row out of
the list is a better page than a 500.

The ordering is `position IS NULL, position ASC, id ASC`, character for
character what `CatalogueQueries::membersFor()` uses. The editing panel and the
public page read the same table and must agree about which member is third, or
dragging one moves a different card than the one that was dragged.

### What is editable, and where the trap is

Three regions, all on elements that render **unconditionally**:

    edit_field('title')                       the name, in the masthead
    edit_region('facts', accepts: 'facts')    description and picture, as one
                                              panel - the same region and the
                                              same reasoning as the brand page
    edit_region('members', accepts: 'member') what is in it

The unconditional part is the whole of the lesson. A region marked on the list
*inside* `{% if members %}` would not exist for a group with nothing in it,
which is the state every group is created in and the one where somewhere to
add the first thing matters most. `local/bin/wysiwyg-blank-page.sh` now checks
exactly this: it creates a blank collection and a blank season through the
real admin form - title only, no parent, no master brand, no description, no
picture, nothing in it - follows `/admin/programmes/{id}` to wherever it
leads, and requires `data-edit-field="title"`,
`data-edit-region="facts"`, `data-edit-region="members"` and a members count
of 0 to be on the page it lands on.

The inline description field is safe here where it is not on a brand page with
a map: this is `getLongestSynopsis()`, one string, not
`ds_shared('synopsis', ...)`, which over its length limit renders the short
synopsis *and* the long one behind a "Show more" toggle. The `facts` panel
reads and writes the stored value whole, so both routes agree about what the
description is.

### Admin can create a season now

`season` was deliberately absent from `ProgrammeController::CLASSES` on the
rule "Admin does not create a row nobody can look at" - and the reason it
could not be looked at was the placeholder. It can be looked at now, so it is
creatable, with `GroupProgrammeContainer`'s capability set (the same as a
collection) **minus the podcast fields**: a podcastable thing is one whose
page is a feed of downloadable episodes, nothing in this application builds a
feed from a season, and offering a setting with no effect is worse than not
offering it. `franchise` is still absent and is not work waiting to be done -
`FindByPidRouterSubscriber` 404s a franchise pid on purpose.

`app:seed:catalogue --demo` gained a season, `p02wzb51`, for one reason:
`wysiwyg-structural-identity.sh` compares the editing render of each surface
against its published render, and it cannot do that for a kind of page no row
produces. It is one row and two membership rows, and its members are the
series of one programme and an episode of the *other* one, because spanning
programmes is what a season is for.

### What was checked

Observed, on the running application:

  * `/programmes/p03f6313` and `/programmes/p02wzb51` both 200 and neither
    contains "It Lives".
  * `wysiwyg-structural-identity.sh` passes on both, control included: 22
    editing attributes and 2 shell marks removed, and the remainder identical
    to the published page.
  * `wysiwyg-blank-page.sh` passes on a blank collection and a blank season.
  * The description round-trips through `/admin/api/edit/field` on a season
    and appears on the public page; putting the old value back restores it.
  * A clip added to the collection through `/admin/api/catalogue/member`
    appears on the public page immediately, and taking it out removes it -
    which is also the proof that `GroupMembers` querying live is not fighting
    the `cache.programmes` pool.
  * `admin:rebuild-denormalised --check` clean before and after.

**Nobody has looked at either page in a browser.**

The podcast page's description, and two facts it could not state
----------------------------------------------------------------

### The description was editable in place, and should never have been

`templates/podcast/podcast.html.twig` carried
`edit_field('longSynopsis')` on the element whose content is
`ds_shared('synopsis', entity.synopses, 300)`. Over 300 characters
`App\DsShared\Utilities\Synopsis\SynopsisPresenter` stops rendering one
string: `needsShorterSynopsis()` turns true and it renders the **short**
synopsis and the long one **together**, behind a "Show more"/"Show less"
toggle, with a checkbox and two labels. So `contenteditable` over that element
would have saved the furniture - the words "Show more" included - as the
show's description.

**Observed**, with a 560-character description written through the API: the
element contained the short synopsis, a `synopsis-toggle__button` reading
"Show more", the long synopsis, and a second one reading "Show less".

It is `edit_region('facts')` now - the same region, the same panel
(`assets/js-admin/editor/Facts.jsx`) and the same reasoning as the brand page,
which reads the stored value from `/admin/api/catalogue/programme/{id}` and
writes it back whole through `/admin/api/edit/field`. The panel also carries
the picture, which on a podcast is not decoration: it is the artwork a podcast
client shows and the image every episode on the page inherits.

The region is inside `{% if entity.isPodcastable %}` with the title field, and
that is **not** the invisible-empty-region trap. This page is a programme's
root page only when it is podcastable - that is the condition `TlecController`
redirects on - and a programme that is not podcastable keeps its brand page,
which carries its own `facts` region. The trap is a region that vanishes when
a *list* is empty; this condition is a property of the programme and is true
for every programme whose description is edited here.

### "Updated: updated_"

Found while in the file. `PodcastsService::findByCoreEntity()` returns
**null** when there is no `podcast` row, and `is_podcastable` is a separate
flag on the programme - so a podcastable brand with no row is a legal state,
and it is the state `--demo` seeded. With `strict_variables: false`,
`podcast.FREQUENCY` on a null resolves to null, `'updated_' ~ null` is the
msgid `updated_`, and **a msgid with no translation renders as itself**. The
page said, to a reader:

    Updated: updated_

It did the same for any frequency with no string of its own, and that was not
a corner case. The admin offered `occasional` and `fortnightly`; the keys that
exist are `updated_occasionally` and `updated_oneoff`. `occasional` was
`PodcastQuickAdd::DEFAULT_FREQUENCY`, so **every podcast created with the
primary "Add a podcast episode" button showed "Updated: updated_occasional" on
its own page.**

Three changes, because the fault had three halves:

  * the form's choices are the values that have strings - daily, weekly,
    monthly, occasionally, one-off - and `DEFAULT_FREQUENCY` is
    `occasionally`. "Fortnightly" is **gone rather than translated**:
    inventing a string for thirty locales is not something this change can
    verify.
  * `updated_oneoff` shipped from upstream with an empty English msgstr and
    the comment "NO ENGLISH TRANSLATION AVAILABLE YET". It says `one-off`
    now, lower case like its five siblings, because the template puts them
    after "Updated:".
  * the template resolves both facts into a variable first and renders
    **neither label without its value**. A fact nobody can state is better
    left unsaid than labelled and blank.

### "Episodes available:" followed by nothing

The same shape of fault without the raw key. `podcast.availability` has
exactly **one** reader in this application - one line of the podcast template,
which turns it into a period - and the RSS feed does not consult it at all.
The field was `Field::number('podcast_availability', 'Episodes kept')`,
`range(0, 9999)`, helped "how many recent episodes the feed carries". That was
wrong three times over: it is not a count, nothing enforces it, and 9994 of
the values it accepted rendered the label with nothing after it. `-1`, the
value for "indefinitely", was below the minimum and could not be chosen at
all.

It is a select over the five periods the page can state, and
`DEFAULT_AVAILABILITY` is `-1`: nothing here ever removes an episode from a
feed, so a number of days would be a promise to expire something that is never
expired. `--demo` seeds the row, so the demo podcast page now reads "Updated:
occasionally" and "Episodes available: indefinitely".


A profile's key facts
---------------------

The short table at the top of a profile - "Born | 1948 | /somewhere" - and
until now the only way to change it was a **textarea** on the form screen
where each line was `label | value | address` and the separator was a pipe.
That is a data format, not an editor, and it is on a screen the author has to
leave the page to reach.

`assets/js-admin/editor/KeyFacts.jsx` is the panel.

### Built on the shared ordered list, not a fourth implementation

`Ordered.jsx` is drag **and** arrows over one callback that takes a whole new
order, and three panels already use it. The arrows are the point: HTML5
drag-and-drop does not work on a touch screen and is unreachable by keyboard,
so a list that could only be dragged would be a list some people cannot
reorder. A fourth copy would have been a fourth place for that regression to
come back.

### Reached from the bar, and why not from a region

`templates/profiles/individual.html.twig` renders the table inside
`{% if profile.getKeyFacts() %}`, so a profile with none has **nothing on the
page** to mark, to hover or to click - and that is the profile that most needs
the panel. Marking the surrounding column instead would put a "Key facts" bar
above the person's name, which is not where they are. So it is a bar button,
the same decision as the credits, contents and "where it belongs" panels, and
for the same stated reason.

### They are saved with the page

Every other panel writes immediately, because each is a row in a table of its
own with an endpoint of its own. Key facts are not: they belong to the
**document**, `admin_key_fact` is replaced wholesale by
`DocumentStore::replaceKeyFacts()`, and the document save endpoint already
accepted them (`keyFacts` in the body). So they travel with the blocks, in the
same transaction, under the same Save button, and the panel says so rather
than letting somebody close it believing it is done. Their order is
`position`, renumbered from the array on save, so there is nothing to
reconcile.

The row id is deliberately **not** sent to the client - the rows are deleted
and reinserted on every save, so an id the client held would be stale the
moment it was used - and `Ordered` needs a stable identity per row while the
panel is open. `Surface.jsx` stamps a local key on each fact on the way in and
on the way back out of a save. It never leaves the browser.

### And a stored script injection, closed

A key fact's answer is rendered as a link when it has an address:

    <a href="{{ fact.getUrl() }}">{{ fact.getAnswer() }}</a>

Twig escapes the attribute, which stops the quoting being broken out of and
does **nothing** about the scheme: `javascript:` survives escaping intact and
runs on click. The address arrived from a textarea on the form screen and from
a JSON endpoint and **neither checked it**, so this was a stored
script-injection on a public page, reachable by anybody who could edit a
profile.

`DocumentStore::assertKeyFactUrl()` refuses anything that is not empty, a path
beginning `/`, or `http`/`https`. `//example.org` is refused too: it is
protocol-relative, which is a third-party address written to look like a path.
It is validated in the **store**, because that is the one method both
`DocumentController` and `EditorApiController` write through. The form path
validates before the insert and puts the message on the field, so a refused
address does not leave a document behind nobody was told about; the API path
answers 422 and the transaction rolls back.

### What was checked

Observed, through `local/bin/admin-api.sh` against the running application:

  * `/admin/api/pages/5` reports `keyFacts: []` for the seeded profile with
    none - `--demo` seeds three, one and none across the three individual
    profiles, so the empty case is covered by the seed.
  * saving three facts onto it stores all three and the public page renders
    the table, with the one that has an address as a link.
  * `javascript:alert(1)` and `//evil.example` are both refused with the
    sentence quoted above, and a re-read afterwards shows the stored facts
    **untouched** - the transaction rolled back.
  * putting it back to none leaves the document's two blocks intact.

**Nobody has opened the panel in a browser.**


The broadcaster's product names, in what a visitor reads
-------------------------------------------------------

"On iPlayer" was still on the screen. 122 `msgstr` values across **nine**
locales named the removed broadcaster or its player - not only the obvious
`available_on_iplayer_short`, but the availability sentences, the "see all
available" links, the homepage title and the radio help link.

The **key names** were left alone. They are internal and invisible; renaming
them is the riskier half of the job and is not what changes what a reader
sees.

### English, properly

Mostly by **not inventing anything**. This fork already had brand-free English
siblings for most of these keys, so each brand-naming key was made to match
one:

    programme_availability_none        <- the same as ..._none_radio already said
    programme_availability_past        <- the same as ..._past_radio already said
    all_episodes_iplayer               <- "All available episodes" (all_available_episodes)
    all_episodes_iplayer_title         <- "All %1 episodes available"
    see_all_available_from             <- the same as ..._from_radio already said
    available_on_iplayer_short         <- "On demand" (on_demand)

The rest are plain: "Available on demand", "About radio", "Back to radio",
"Radio help", "Search radio", "Programmes homepage", "%1 in all programmes",
"More results for %1 from across the site", and the three plural forms of
`episode_on_iplayer`.

### The other eight: neutralised, not translated

Each brand-naming value is now **empty**, with a comment on it saying so. That
is not a loss of function: `RMP\Translate::translate()` falls back explicitly
to `fallback_locale`, which `config/services.yaml` sets to `en_GB`, so an
empty value renders the English above - and 24 of the 30 locales already rely
on that for most of the file. A locale still naming a brand this fork has
removed everywhere else is worse than the English sentence.

Nothing was guessed. Removing just the brand token from, say, "Pob pennod sydd
ar gael **ar BBC iPlayer**" leaves a dangling Welsh preposition, and deciding
what to do about that is exactly the judgement this change cannot make.

### The one exception, which is a real translation

`available_on_iplayer_short` is the short availability badge and the most
visible of the lot, and every one of these locales already holds a translated
`on_demand` - the very same phrase. So it takes that locale's own value, where
it is short enough for a badge (the English is 9 characters; the limit used was
16):

| locale | `available_on_iplayer_short` is now | from |
|--------|------------------------------------|------|
| `cy`   | Ar gais                            | its own `on_demand` |
| `fr`   | Sur demande                        | its own `on_demand` |
| `ga`   | Ar Éileamh                         | its own `on_demand` |
| `ha`   | Idan ana bukata                    | its own `on_demand` |
| `ar`   | On demand                          | its own `on_demand` (untranslated upstream) |
| `ky`   | *(empty, falls back)*              | its own is a 22-character sentence |
| `sw`   | *(empty, falls back)*              | its own is a 21-character sentence |
| `gd`   | *(empty, falls back)*              | has no `on_demand` value |

### What was checked

  * No `msgstr` in any of the 30 `.po` files, nor any continuation line of
    one, contains "bbc" or "iplayer" in any case. (Three values were
    multi-line and would have been missed by a line grep; they were found and
    handled.)
  * Every file has the same number of `msgid` and `msgstr` lines as before,
    per file - the rewrite did not lose or merge an entry.
  * The stale `#. English: "..."` comments that quoted the old English were
    updated in **all 30 files and the `.pot`**, because that comment is the
    documentation of the English string.
  * Ten public pages render with no "iplayer" as readable text.

### What is left, and why

Brand text no reader sees, listed so nobody thinks it was missed:

  * `data-linktrack` values - `map_iplayer_all`, `map_iplayer_epblock` - which
    are analytics labels in attributes, going to a null metric backend;
  * one CSS class, `iplayer-text`, in `programme_body.html.twig`;
  * one **gel icon name**, `audio-visual/iplayer`. A missing gel icon name is
    a hard 500, not a blank space, so renaming it means renaming the asset in
    the same breath;
  * `LiveBroadcastHelper::LIVE_SERVICE_URLS`, the hardcoded map of 50-odd BBC
    channels to iPlayer URLs, which is its own backlog item.


Brand identity
--------------

The broadcaster's name is **configuration, never code**. Four parameters in
`config/parameters.yaml.dist` are the only place it appears:

    brand_name        brand_short_name        brand_tagline        brand_url

They are bound in `config/services.yaml` under `_defaults: bind:`, so any
service declaring `$brandName`, `$brandShortName`, `$brandTagline` or
`$brandUrl` is given them, and exposed to Twig as globals in
`config/packages/twig.yaml` (`{{ brand_name }}`). Nothing in `src/`,
`templates/`, the stylesheets, a class name, a service id, a table name or a
migration may contain the name itself - grep for the configured value and the
only hits should be the dist config.

Browser-side external dependencies
----------------------------------

No server-side request reaches a third party, and almost nothing the browser
fetches does either. What was removed, and how:

* **jQuery** - was a pinned `static.bbci.co.uk` URL in both base templates.
  Vendored from `node_modules/jquery` by `gulp js`; the requirejs module id
  stays `jquery-1.9` because every r.js bundle was built against it as an
  `empty:` external.
* **RequireJS** - arrived inside the orbit payload. Vendored the same way and
  linked from the branding head.
* **The orbit loader** (`nav.files.bbci.co.uk/.../require.min.js`) in
  `templates/ancillary_pages/player.html.twig` - replaced with the local
  RequireJS.
* **Image resizing** (`ichef.bbci.co.uk`) - every image URL now points at
  `/images/ic/{recipe}/{filename}` via `App\Branding\ImageUrlBuilder`, and
  `App\Controller\ImageController` serves the uploaded file for that
  filename (see "Uploaded media"). The path *shape* is deliberately unchanged,
  so no presenter had to move. An image with no uploaded file still answers
  with a flat placeholder at the requested aspect ratio, so imported metadata
  that has image pids but no files lays out instead of showing broken images.
  `ImageUrlBuilder::localise()` exists because
  `ProgrammesPagesService\Domain\Entity\Image::getUrl()` builds the URL
  inside a pinned vendor package.
* **The favicon** - was `www.bbc.co.uk/favicon.ico` plus five per-page touch
  icons on the external image host. Now one local `assets/images/favicon.svg`,
  a mark rather than a wordmark since the name is configuration.
* **`fig.bbc.co.uk`** - a `dns_prefetch` and a blocking-fig script for an ad
  stack that does not exist here. Removed.
* **`istats-1`** - the analytics module orbit supplied. Four of our modules
  `define()` against it, so with orbit silent the id resolved to
  `/istats-1.js`, 404'd and took `rv-bootstrap` down with it: no lazy-loading
  and no link tracking on any Ds2013 page. `assets/js/istats-stub.js` answers
  with the API they call and does nothing. It is the seam to implement against
  if this deployment ever wants analytics.
* **`app.vote.accountwrapperurl`** - an external vote widget bundle. Empty by
  default; `templates/shared/telescope/initialisation.html.twig` renders
  nothing at all when it is blank, rather than a `<script src="">`.

One reference remains, a requirejs *path mapping* in
`templates/base_ds2013.html.twig`, and it is not fetched on any page that
currently renders - no module on those pages requires it:

| id | host | owner |
| --- | --- | --- |
| `kite` | `downloads.bbc.co.uk` | editorial wave (interactive-activity embeds) |

It is left in place because there is no local equivalent of an
interactive-embed host to point it at.

The other three are gone with the player. `uasclient` and `relay-1` belonged
to `smp/uasService`, which was deleted; `bump-3` is now mapped to
`assets/js/bump-null.js`, a module that resolves to `null`. The music snippet
player still declares a `bump-3` dependency and has a documented fallback for
BUMP's absence (it uses its native HTML5 audio driver), so resolving the id to
nothing is both truthful and the behaviour that page wants.

The podcast subscribe links are local too: they are built from this
application's own `programme_episode_downloads_rss` route now that the feed is
generated here, not from an external feed host.

Two cosmetic leftovers are *not* fetched from anywhere but are still
BBC-identifying, and belong to the content wave rather than this one: the
network logo PNGs in `assets/images/logos/` (served locally, keyed by network
id in `App\Twig\NetworkLogoExtension`) and the network names in the fixture
data, which is why page titles still read "BBC One".

Logging
-------

Prod logs to **stderr**, not to `var/log`. The application runs in a container,
so its output is the log:

    docker-compose logs -f php

`local/php-fpm/zz-app.conf` sets `catch_workers_output = yes`, without which
monolog's `php://stderr` handler would write into a void, and sends the fpm
access log to stderr too - so request lines, response times and application
records interleave in one stream.

`var/log/dev.log` still exists for `APP_ENV=dev`, unchanged.

Caching
-------

Three distinct caches, none of which needs a server:

* **cache.programmes** (`config/packages/framework.yaml`) - the application
  cache: mapped domain objects, schedules, page furniture. Upstream this is a
  Redis *cluster*, reached through `App\Redis\RedisClusterFactory`. It is
  backed by a filesystem pool here (`cache.default_filesystem_provider` in
  `config/services.yaml`).

  Running a single non-cluster-mode Redis would not have worked:
  `RedisCluster` cannot talk to one, and the factory catches the resulting
  `RedisClusterException` and falls back to a `NullAdapter` - so every request
  would get no caching at all *plus* a logged error. Making it work would mean
  running a cluster-enabled single node and doing the slot assignment at
  bootstrap, for a cache that a filesystem pool serves correctly. The pool is
  shared by every php-fpm worker and shows up as roughly a third off the
  response time on a warm page.

  One line changes it back: `provider: 'cache.default_redis_provider'`. The
  test environment already swaps that same line for `cache.null_provider`,
  which is why the pool keeps the `cache.adapter.psr6` proxy rather than naming
  a concrete adapter.

* **Doctrine metadata / query / result caches**
  (`config/packages/prod/doctrine.yaml`) - local by design, not shared: both
  are derived from code and read on nearly every request, so a network hop
  would cost more than it saves. Metadata and DQL go to APCu (php-files if the
  extension is missing); result sets to the filesystem.

* **The Symfony container and Twig cache** - `var/cache/<env>`, warmed by the
  container entrypoint on first start so the first request does not have to
  compile everything. After changing config or templates in prod:

      docker-compose exec -u www-data php bin/console cache:clear --env=prod
      docker-compose exec -u www-data php bin/console cache:warmup --env=prod

All three live under `var/`, which the entrypoint makes writable by `www-data`
on every start.

Database and schema
-------------------

The schema is managed with `doctrine/doctrine-migrations-bundle`. The baseline
migration in `/migrations` is the full ProgrammesDB schema — 38 tables and 52
foreign keys — and its `up()` is byte-for-byte what `doctrine:schema:create`
emits for the `programmes-pages-service` entity annotations. Prefer migrations
over `schema:create`: they are the only place project-specific schema can live,
because the entities are in a vendor package and cannot be edited.

The bundle is registered for all environments, so every command below works
with `--env=prod` as well.

To rebuild from nothing:

    docker-compose exec -u www-data php bin/console doctrine:database:drop --force
    docker-compose exec -u www-data php bin/console doctrine:database:create
    docker-compose exec -u www-data php bin/console doctrine:migrations:migrate
    docker-compose exec -u www-data php bin/console app:seed:catalogue --force

### The migrations

    Version20261109020830   the baseline
    Version20261109120000   uploaded media (App\Media)
    Version20261109190000   editorial documents, rows, blocks, key facts
    Version20261201120000   admin_nav_item - the stored navigation

### Schema changes

To add a table or column, write a migration — do not edit the baseline, and do
not expect to edit the entities, which are vendor code.

For schema that mirrors mapped entities, let doctrine generate the diff:

    docker-compose exec -u www-data php bin/console doctrine:migrations:diff

For schema that has no entity behind it (anything the vendor package does not
map), write the migration by hand:

    docker-compose exec -u www-data php bin/console doctrine:migrations:generate

Then fill in `up()` and `down()` and run `doctrine:migrations:migrate`.

Two cautions:

* `doctrine:migrations:diff` compares the live database against the entity
  metadata, so it will try to *remove* any table or column that no entity maps.
  Always read the generated file before running it, and delete the statements
  that would drop hand-written schema.
* `doctrine:schema:update --dump-sql` always reports a page of no-op `ALTER
  TABLE ... CHANGE` statements, even immediately after a clean build. That is
  the DBAL comparator failing to match the custom `datetime` / `datetimetz`
  types (`UtcDateTimeType`) and nullable-column defaults back to the
  annotations. It is not schema drift, and it is not a reason to generate a
  migration.

MariaDB is not interchangeable with PostgreSQL here. `config/packages/
doctrine.yaml` registers MySQL-only DQL functions (`MATCH_AGAINST`,
`GROUP_CONCAT`), and `core_entity` carries three FULLTEXT indexes that
`MATCH_AGAINST` queries. The baseline migration aborts on a non-MySQL platform.

Seed data
---------

**`bin/console app:seed:catalogue`** is the one command, and there are two
things it can produce. **The default is three channels and no programmes.**

    # What a fresh installation comes up with: TV, Radio and Podcast,
    # and nothing else at all.
    docker-compose exec -u www-data php bin/console app:seed:catalogue --force

    # The same, PLUS a small example programme - for the component styleguide
    # and the verification scripts, which need a page with something on it.
    docker-compose exec -u www-data php bin/console app:seed:catalogue --demo --force

### Why the default is empty

Somebody installs this to publish *their* catalogue. An invented broadcaster
with a market-town drama, six radio stations, thirty-nine programmes and four
character profiles in it is not a head start - it is something they have to
delete before they can see their own work, and until they do, every page of
their site is about somebody else's programmes.

So the default seed is the smallest thing that is still a working site:

| what                | why it cannot be left out                               |
|---------------------|---------------------------------------------------------|
| 3 networks          | `/programmes` and `/schedules` list channels            |
| 3 services, one each| a broadcast needs one; a schedule page is about one     |
| 3 master brands     | a programme cannot be created without one to attribute it to, and `Episode::hasPlayableDestination()` refuses to play AUDIO whose master brand lacks `streamable_in_playspace` |

Nothing else. No programmes, no series, no episodes, no clips, no galleries,
no collections, no promotions, no broadcasts, no credits, no editorial pages
and **no media**.

The three channels are **TV**, **Radio** and **Podcast**. Any of them can be
taken off the front of the site in Admin (Channels -> a master brand -> "Show
on the front of the site"), so an installation that only publishes a podcast
ends up with one channel listed. That control is `master_brand.position`: NULL
means "not listed", and the admin presents it as a question rather than as a
sort column.

### Podcast is the default channel

A podcaster is not running a station, and the schema's insistence that a
programme belongs to a channel is not their problem. So there is a channel
called **Podcast**, and `App\Admin\Catalogue\DefaultChannel` resolves to it:
anywhere a master brand or a service is required and none was given, that is
the answer, and nobody is asked the question.

It is changeable. `default_channel` in `config/parameters.yaml` names a
`mid`/`sid`; empty means "work it out", in which case the resolver looks for
`podcasts`, then for any channel that can play audio, then for any channel at
all. The only way to get nothing out of it is to have no channels, and it says
so in a sentence when that happens.

### `--demo`: what it adds, and who it is for

`--demo` seeds one TV programme (a brand, a series, three episodes and a
clip), one radio programme (a brand, an episode and a clip), a gallery, a
collection, one featured item, four credits, six days of schedules on both
channels, one example feature, four example profiles and two generated media
files.

It exists for **two consumers and no others**:

* the component styleguide at `/programmes/styleguide/ds2013`, which renders
  real components from real rows - the only honest way to show a component -
  and therefore hardcodes pids;
* `local/bin/wysiwyg-structural-identity.sh` and
  `local/bin/document-round-trip.sh`, which compare the editing render of a
  page against its published render and so need a page with something on it.

Neither is a user's problem, which is why neither is in the default. **The
styleguide no longer 500s without it**: every page says, in a sentence, that it
needs `--demo` and renders the rest of itself. See
`src/Controller/Styleguide/DemoData.php`.

Every name in the demo is what the thing *is* - "A Programme", "Series 1",
"Episode 1", "A gallery" - rather than invented flavour. It is not meant to be
read as content.

### The steps

Five, in this order, because none of them is optional:

    1. PURGE      every mapped table plus the four editorial tables, the
                  stored navigation and `media` - whose FILES go too, through
                  App\Media\MediaUploader, since the stored name is the hash
                  of the bytes and nothing else knows it
    2. CATALOGUE  src/Seed/CatalogueSeeder.php - the channels, and with
                  --demo the programmes, versions, schedules and credits too
    3. PAGES      --demo only. src/Seed/EditorialSeeder.php - one feature and
                  four profiles, written through
                  App\Admin\Editorial\BlockPayload, i.e. the same normaliser
                  Admin's editor saves through
    4. MEDIA      --demo only. src/Seed/MediaSeeder.php - the two sample files
                  from `seeds/media`, through App\Media\MediaUploader
    5. REBUILD    App\Admin\Denormalisation\Denormaliser::rebuild()

`--no-media` skips step 4 (nothing will play), `--no-pages` skips step 3. Both
are only meaningful with `--demo`.

### The cache pool is cleared for you now (step 6)

`cache.programmes` holds mapped domain objects for 120 seconds, keyed by
query, and it is a SEPARATE POOL that `cache:clear` does not empty. A re-seed
goes in behind it, so for two minutes afterwards the site answers for rows
that no longer exist - which has already cost one wave a false diagnosis ("the
episode is in the feed but not on the page") and is half of why a freshly
seeded install can look broken.

So `app:seed:catalogue` now ends by emptying it, through
`App\Admin\Wysiwyg\ProgrammeCacheReset` - the same one-line service every
write from the editing surface calls, for the same reason. There is nothing to
remember and nothing to run afterwards.

By hand, if you have changed the database some other way:

    docker-compose exec -u www-data php bin/console cache:pool:clear cache.programmes --env=prod

### No pictures are attached, in either mode

There used to be four generated JPEGs in `seeds/media`, attached to four
`image` rows. They are gone. An `image` row with **no file** is served as a
holding image at whatever recipe is asked for by
`App\Controller\ImageController` - a flat surface with a keyline and a picture
glyph - which is a better answer than a generated colour swatch and means this
repository ships no sample pictures for anybody to mistake for content.

It also sidesteps a known fault: `App\DsShared\Utilities\Image\ImagePresenter`
builds `{pid}.jpg` whenever it is handed an image *pid* rather than an Image
entity, so a picture uploaded as a `.png` is requested as `.jpg` from an
editorial block. Nothing in the seed takes that path any more.

### Where it lives, and why not in tests/

`src/Seed`, not `tests/DataFixtures`. It is the example a fresh installation
comes up with - product data - and it used to be a Doctrine fixture, which was
misleading twice over: nothing in the test suite ever loaded it, and
`doctrine/data-fixtures` is a DEV dependency, so the example catalogue could
not be loaded on a `composer install --no-dev` deployment. Being services also
lets the seed go through MediaUploader and DocumentStore rather than writing
their rows by hand, which is what keeps a seeded row identical to one Admin
wrote.

The test fixtures under `tests/DataFixtures/ORM` are unchanged and are still
isolated per-test scenarios that cannot be combined (four of them define the
pid `p3000001`). `local/load-fixtures.php` still loads one for a look:

    docker-compose exec -u www-data php php local/load-fixtures.php HomeFixture

### Nothing denormalised is written by the seed

Not one counter, no `ancestry`, no `tleo_id`, no `first_broadcast_date` and not
a single `collapsed_broadcast` row. Step 5 computes the lot from the primary
data, which makes a fresh seed a **test of the write side** - it is exactly the
"something other than Admin wrote this" case the Denormaliser exists for. So:

    docker-compose exec -u www-data php bin/console admin:rebuild-denormalised --check
    #  56 core entities in scope, 0 rows changed
    #  [OK] Nothing to do: every denormalised value already matched the primary data.

is the assertion to run straight after seeding. A non-zero total means the
rebuild and the seed disagree, which is a bug in one of them and not something
to correct by writing a counter into the seed.

Availability is not written either. `streamable`, `streamable_from/until`,
`streamable_version_id`, `downloadable_version_id` and `media_type` mean
"there is a file", they belong to `App\Media\MediaUploader`, and step 4 is
where they become true. A programme with no file is honestly unavailable.

### What `--demo` seeds, by pid

Three channels (the default seed's), plus:

| pid        | what                                                          |
|------------|---------------------------------------------------------------|
| `b006q2x0` | **A Programme** - the TV brand everything else hangs off      |
| `b0000sr1` | **Series 1**, its series                                      |
| `p3000010` | **Episode 1**, video, in the series, with three credits       |
| `p3000011` | **Episode 2**, video, in the series                           |
| `b0bfz5k0` | **Episode 3** - AUDIO on a TELEVISION channel, which is the one deliberate mismatch, for the CTA styleguide |
| `p0170bpd` | **A video clip**                                              |
| `b006qpgr` | **A Radio Programme** - `is_podcastable`, so `/programmes/b006qpgr/episodes/downloads.rss` is a feed |
| `p3000020` | **Episode 1** of it, audio                                    |
| `p017w3h4` | **An audio clip**                                             |
| `p019kj0y` | **A gallery**, with three member pictures                     |
| `p03f6313` | **A collection**, with the two episodes in it                 |
| `p02wzb51` | **A season**, with the series and an episode of the OTHER programme in it - membership spans programmes, parentage does not |
| `p8000001` | **A featured item**, with the TV brand as its context         |

The radio brand also gets a `podcast` row (`occasionally`, kept indefinitely).
`is_podcastable` on the programme and a `podcast` row are two different
things - the flag turns the downloads page and the feed on, the row holds what
the page says about the feed - and the demo used to set the flag and not the
row, which is a state `PodcastQuickAdd` never produces and which made the page
render an untranslated msgid.

Thirteen rows, one feature, four profiles. The channels are `p0000001` (TV),
`p0000002` (Radio) and `p0000003` (Podcast), with sids `tv`, `radio` and
`podcasts`.

Nothing in it is a real programme, a real broadcaster or a real person, and
nothing in it is invented flavour either: every name says what the thing is.

### The schedule is a contiguous day, not a handful of slots

`--demo` writes 120 broadcasts: a full 06:00-to-06:00 day on each of the two
broadcasting services, repeated over six days around today. With four
programmes to fill twenty slots a day, the same programme appears several
times - which is what a repeat is. That shape is deliberate:

* a TV broadcast DAY runs 06:00 to 06:00, so an undated schedule page asks for
  the day that *started* at 06:00 - which, before 06:00, is yesterday. Hence
  days either side of today rather than just today;
* because the day is contiguous and sums to 1440 minutes, something is **on
  air now** whatever the clock says. A single "on air now" row expires an hour
  after the seed runs, and then
  `/programmes/styleguide/ds2013/domain/broadcastobject` has nothing to show.

The **Podcast** channel gets no broadcasts at all, which is the point of it: a
podcast is not transmitted. That is also what makes the front page link it to
its A-Z rather than to a schedule - see `App\Catalogue\ServiceProgrammes`.

### The sample media is two generated files

`seeds/media` holds exactly two things, and `--demo` is the only thing that
attaches them:

    sample-audio-tone.mp3    a 30-second 440 Hz sine tone
    sample-video-slate.mp4   a 12-second blank slate with a moving marker

Neither is meant to be listened to or watched, and neither is anybody's work -
a repository intended for publication cannot ship borrowed audio or video.
They exist only because the styleguide has pages about the PLAY button, and a
play button is only honest about something actually playable: `streamable`
means "there is a file".

They were made with:

    ffmpeg -f lavfi -i "sine=frequency=440:duration=30:sample_rate=32000" \
        -ac 1 -af "volume=-12dB" -b:a 48k seeds/media/sample-audio-tone.mp3

    ffmpeg -f lavfi -i "color=c=0x212121:s=640x360:r=25:d=12" \
        -vf "drawbox=x='(iw/12)*mod(floor(t*2)\,12)':y=ih-80:w=iw/12:h=24:color=0x15e2ce:t=fill" \
        -pix_fmt yuv420p -movflags +faststart -c:v libx264 -crf 32 \
        seeds/media/sample-video-slate.mp4

Two files serve six versions, because the store is **content-addressed**: the
stored name is the SHA-256 of the bytes, so attaching the same tone to three
versions costs one copy on disk.

There are **no sample pictures**. See "No pictures are attached" above.

### The styleguide hardcodes pids, and that makes them a contract

The controllers under `src/Controller/Styleguide/Ds2013` name specific pids and
sids, and several of their pages 500 rather than degrade when the entity is
absent. The full list is in the class docblock of
`src/Seed/CatalogueSeeder.php`, which is the one place it is written down.

The **pids were kept** through the content replacement - `b006q2x0` names
nothing to a reader and carries no branding - and the **sids were renamed**,
because unlike a pid a sid is human-readable and reaches the page. The four
controllers that hardcoded the old sids were changed in the same breath
(`BroadcastObjectController`, `CtaController`, `CtaInSituController` and the
branding switcher in `templates/styleguide/ds2013/base.html.twig`).

Known, and not fixable in the data:
`/programmes/styleguide/ds2013/utilities/cta/insitu` 500s, because it wants
`b08xhhn4` to be a ProgrammeItem while `CreditsController` wants the same pid
to be a container. Only one can hold; the seed favours credits.

### Gotchas when adding to it

* A pid is 8-15 lower-case alphanumerics **with no vowels** (the route
  requirement is `[0-9b-df-hj-np-tv-z]{8,15}`). `p0img1234` inserts perfectly
  happily and then cannot have a URL generated for it at all, so the failure
  shows up on every page about the thing. `CatalogueSeeder::pid()` checks what
  it generates rather than trusting it.
* `nid`, `sid` and `mid` must match `^[0-9a-z_]+$` - **underscores, never
  hyphens**. A hyphen saves fine and then 500s `/schedules`, which lists every
  network.
* **Flush programmes before the rows that reference them.**
  `version.programme_item_id` is NOT NULL and Doctrine orders INSERTs within
  one flush however it likes, so a programme item and its version in the same
  flush can go in the wrong order. `CatalogueSeeder::seed()` is phased for it.
* `credit_role.credit_role_id` is UNIQUE: create each role once and share it.
* Both Show controllers 404 a page whose `project_space` differs from its
  parent programme's `project_space` **option**, so `EditorialSeeder` sets
  both - see the note on its `PROJECT_SPACE` constant. This is the one that
  cost an afternoon: the listing pages worked and every document 404'd.

`local/debug-fixture-sql.php` runs the seed with SQL logging and prints the
last statements on failure, which is the quickest way to diagnose an insert
error.

What works
----------

Verified in `APP_ENV=prod` on this stack, against the example catalogue, with
`docker-compose logs php` free of exceptions and the rendered HTML of every one
of them checked for the string "bbc" (case-insensitively) - zero hits:

    /programmes                              /schedules
    /programmes/b006q2x0                     /schedules/p00fzl6p
    /programmes/b0000sr1                     /schedules/p00fzl6p/{Y}/{m}/{d}
    /programmes/b0000sr2                     /schedules/p00fzl6p/{Y}/{m}
    /programmes/p3000010                     /schedules/p00fzl6p/{Y}
    /programmes/p3000020                     /schedules/p00fzl7j
    /programmes/p0170bpd                     /schedules/p00fzl8v
    /programmes/p017w3h4                     /schedules/p00fzl67
    /programmes/p019kj0y                     /schedules/p00fzl7b
    /programmes/p0100080                     /schedules/p00fzl74
    /programmes/p03f6313                     /schedules/network/lanterntv/on-now
    /programmes/b006q2x0/episodes/guide      /status
    /programmes/b006q2x0/episodes/player
    /programmes/b006q2x0/clips               /programmes/b006qpgr/episodes/downloads
    /programmes/b006q2x0/galleries           /programmes/b006qpgr/episodes/downloads.rss
    /programmes/b006q2x0/credits             /programmes/b006q2x0/articles
    /programmes/b08xhhn4/credits             /programmes/b006q2x0/profiles
    /programmes/articles/{key}/{slug}        /programmes/profiles/{key}/{slug}
    /programmes/b006m86d  /programmes/p002vsmz  /programmes/b00pk64v  /programmes/b016kd9s
    /programmes/p0170bpd/player  /media/p4000010.mp4  /media/p4000020.mp3
    /images/ic/320x180/p9000001.jpg

Every styleguide page, each also with `?branding_context=b006q2x0`,
`?branding_context=b006qpgr`, `?service=p00fzl6p`, `?service=p00fzl6n` and
`?service=p00fzl7j`:

    /programmes/styleguide/ds2013                  .../layout/columns
    .../layout/gel        .../layout/layout        .../layout/prose
    .../domain/broadcastevent    .../domain/broadcastobject
    .../domain/gallery           .../domain/programmeobject
    .../domain/promotion         .../segments/music
    .../utilities/credits        .../utilities/cta
    .../utilities/foldinglist    .../utilities/moreless   .../utilities/pagination
    /programmes/styleguide/amen  .../amen/domain/programme  .../amen/domain/promotion

And, authenticated:

    /admin  /admin/programmes  /admin/pages  /admin/services  /admin/maintenance
    /admin/edit/programmes/b006q2x0
    /admin/edit/programmes/articles/{key}/{slug}

`/_error/404` returns 404, not 200: `/_error/*` is TwigBundle's error-page
*preview* route and is registered only under `config/routes/dev/`. The 404 it
returns is the application's own `error404.html.twig`, revved assets and all,
which is the thing worth checking.

The other 404s are not faults. Most are routes in `config/routes/3rd_party.yaml`,
which exist only so the app can generate links to pages it has not migrated and
which deliberately 404: `/lanterntv` and the other network url keys,
`/programmes/a-z/all`,
`/programmes/{pid}/broadcasts`, `/programmes/topics`, `/music/tracks/my`. The
rest are correct for the pid used: `/programmes/{pid}/episodes` and `/player`
need a container and a clip respectively, and `/profiles`, `/recipes`,
`/articles` and `/recommendations` return nothing because those services are
no-ops.

One known 500, `/programmes/styleguide/ds2013/utilities/cta/insitu`, cannot be
fixed with data. It needs `b08xhhn4` to be a ProgrammeItem to build a
CollapsedBroadcast from, while `utilities/credits` needs the same pid to be a
container it can call findStreamableOnDemandEpisodes() on. Only one can hold;
the seed keeps the credits page working. It is the ONLY exception in the whole
list above and the only exception in the log.

One pre-existing wart: `bin/console list` dies with `An option named
"connection" already exists.` That is doctrine-bundle 1.8's `doctrine:query:sql`
proxy re-declaring an option DBAL's own `RunSqlCommand` already defines. It
only affects commands that enumerate every command (`list`, and tab
completion); named commands all run fine.

PHP 7.4 compatibility
---------------------

The app targets PHP 7.1 upstream, and two dependencies broke on 7.4. Both are
fixed by **version pins in `composer.json` / `composer.lock`**, so a fresh
`composer install` reproduces them and there is nothing to re-run. No patch
scripts, no post-install hooks.

### bbc/doctrine-extensions

Persisting any entity with a parent failed with `Trying to access array offset
on value of type int` in `Gedmo/Tree/Strategy/AbstractMaterializedPath.php`.
`CoreEntity` and `Category` use `@Gedmo\TreePathSource` on their integer `id`,
so the materialized path starts life as an int, and `$path[strlen($path) - 1]`
is an int offset read. PHP 7.1 silently returned null; 7.4 raises a notice,
which Symfony's error handler turns into a 500 and PHPUnit escalates into an
error.

The BBC fork carries its own fix on an unmerged branch, so composer.json pins
the commit instead of the `v2.4.137` tag:

    "bbc/doctrine-extensions":
        "dev-fix-add-cast-to-string#b814c1d4875eb947ac219c337b933535e1af3002 as 2.4.137"

That one commit casts the path source to string, which is exactly what 7.1 did
implicitly — tree columns (`ancestry`, `tleo_id`, `parent_id`, `depth`) come out
byte-identical to a 7.1 load. The `as 2.4.137` inline alias is needed because
`programmes-pages-service` requires `^2.4.137`, and the root require is what
overrides it.

Do not switch to upstream `gedmo/doctrine-extensions`. The BBC fork is not just
an old copy: it adds `@Gedmo\TreeRoot` support for materialized-path trees
(which `CoreEntity::$tleoId` depends on) and the `cascadeDeletes` option on
`@Gedmo\Tree`. Neither exists upstream in any 2.x release.

### twig/twig

Twig is pinned to `^2.11` (locked at 2.16.1, up from 2.4.8). Below 2.11 every
template silently loses the whitespace immediately before every `{{`, `{%` and
`{#` on PHP 7.4 — `{{ x }} - {{ y }}` compiles to `echo " -"`, class attributes
lose the spaces between class names, and page titles come out as
`Doctor Who -Clips`.

The cause is in `Twig_Lexer::lexData()`, which decides whether to `rtrim()` the
preceding text with `isset($this->positions[2][$this->position][0])`. Group 2 is
the optional `-` whitespace-trim modifier. With `PREG_OFFSET_CAPTURE`, PHP 7.1
reported an unmatched *trailing* group as the bare string `''`, so that `isset`
was false; PHP 7.4 reports it properly as `['', -1]`, so it is always true and
Twig trims unconditionally. Twig 2.11 fixed it by comparing the captured value
against `-` and `~` rather than testing it with `isset`.

This one is easy to misread as a front-end or data bug, because it only shows
up as missing spaces in rendered output.

Test suite status
-----------------

Tests run against SQLite and need no database container:

    docker-compose exec php vendor/bin/phpunit --no-coverage

    Tests: 2750, Assertions: 8400, Errors: 1, Failures: 1.

`phpunit.xml.dist` forces `APP_ENV=test` (`force="true"` on the `<env>`
elements). Without that, PHPUnit leaves an already-set variable alone, and the
application container exports `APP_ENV=prod` - which booted a prod kernel for
every functional test and lost the `test.client` service, 160 errors' worth.

Both remaining issues are consequences of the two private packages, not
regressions. Do not "fix" them by changing src/:

* `HttpApiClientFactoryTest` - `CacheInterface::INDEFINITE` only exists in
  `bbc/programmes-caching-library` v1.0.2, which composer.lock originally
  pinned. It cannot be installed here: composer reads the requirements from
  `programmes-pages-service`'s *branch tip* (which wants caching-library ^1.1),
  not from the commit we pin, so v1.0.2 is reported as a conflict. The constant
  is referenced only by that test - nothing in src/ or vendor/ uses it - so
  v1.1.6 is safe at runtime.
* `ComscoreAnalyticsLabelsTest` - the stub passes labels through unchanged,
  while the real private library maps them onto comscore's scheme
  (`c2`, `ns_site`, `b_prog_*`, ...). The mapping is only inferable from that
  one test's expectations, so the stub deliberately does not fake it.

If you see errors in the hundreds, or `file_get_contents(...srcTestDebug
ProjectContainer.php.meta)` failures, something cleared `var/cache` while the
suite was running. Re-run it on its own.

Browser journeys
----------------

Everything else in `local/bin/` stops at the served markup. These drive
headless Chrome:

    local/bin/browser.sh                 all four, in order
    local/bin/browser.sh podcast         one of them
    BASE=http://localhost:8000 USER_NAME=admin PASS=... local/bin/browser.sh

    wysiwyg   the editor, put through a day's work: a row, blocks from the
              palette, a heading typed in the inspector, a block moved up, a
              pull quote, a block sent to the side column, one taken out,
              saved, reloaded, published, read by a reader in the order it was
              left in, taken down; then a programme's title edited where it is
              printed, its description in the panel, a featured item, the
              navigation strip; then a collection's contents. Fifty checks.
    flows     what each flow COSTS, in steps, against a written budget. A step
              is one thing a person does: a click, a field, a choice. Over
              budget is a failure, and the budgets are in the file so they can
              be argued with.
    tour      the public site: the front page, a schedule, an A-Z, a programme
              and everything its navigation offers, at 1280px and again at
              390px. It DISCOVERS where to go - the default seed has no
              programmes and `--demo` has twelve - and says "skipped" rather
              than failing when there is nothing of a kind to look at.
    article   author a page that starts with nothing on it: mount, "Add a
              row", a text block from the palette, type, save, reload.
    admin     crawl every Admin screen from the dashboard (two per shape, so
              120 broadcast pages do not eat the budget), requiring each to be
              a 200 that throws nothing; then make a brand, find it in the
              drill-down, open its page, rename it, delete it.
    podcast   the headline journey: the dashboard button, one form with a real
              file upload, then the episode page (including whether the
              browser can read the audio's metadata), the downloads page and
              the feed, down to asking the `<enclosure>` for a byte range.

Puppeteer brings its own Chrome, into `~/.cache/puppeteer` - about 600MB, and
not in the repository. `yarn install` fetches it.

Screenshots go to `local/browser/screenshots`, numbered in the order they were
taken. The directory is gitignored and **emptied at the start of each
journey**, so run one journey at a time if you want to keep its pictures.

What is a failure, and what is not:

* a check that fails, obviously;
* anything thrown on the page, or any `console.error` - attributed to the step
  that caused it, which is why `reportProblems()` is called after each one
  rather than at the end;
* any subresource that does not load. **Assets here are revved-only**, so a
  stale `rev-manifest.json` 404s every stylesheet while every page still
  returns 200; the message says that in those words, because in a browser it
  looks like a design catastrophe rather than a build problem.
* a **failed image is a note, not a failure**: the seed ships programmes with
  no picture, and `/images/ic/...` answers a placeholder for one. That is a
  legitimate state of the catalogue.

Every journey that creates things deletes them again in a `finally`, through
the admin - and each one calls `removeLeftovers()` on the way in, which
deletes anything a PREVIOUS run left behind whose title begins "Browser
check". A journey killed by a timeout never reaches its own cleanup, and the
debris then turns up in pickers, in counts, and in the public tour, which
walks whatever the catalogue actually offers rather than a fixed list.

Fixtures are titled "Browser check — …" for that reason. One that ends up with
some other title - a journey that types into the wrong field, say - is not
swept up, and has to be deleted by hand or the catalogue reseeded.

Two traps, both of which cost time here:

* **Hidden ProseMirror furniture breaks typing.** `.ProseMirror-trailingBreak`
  is the `<br>` that gives an empty textblock a line box. It was
  `display: none` in `src/Admin/Css/_wysiwyg.scss`, so a new block had no
  height and no caret position, and the first character typed into it went to
  the end of the editable - which on an article is the side column. Keep it,
  and `img.ProseMirror-separator`, visible.
* **The first submit button on an Admin screen is Sign out.** The masthead
  carries a sign-out form, so `page.click('button[type="submit"]')` ends the
  session and the journey then reports that the page it wanted has become the
  login screen. `submitFormOf(page, 'input[name="title"]')` submits the form
  the FIELD belongs to, which is what every journey uses.
* **Do not run these while `wysiwyg-structural-identity.sh` is running.** That
  script fetches each page twice and compares; an episode appearing or
  disappearing between the two reads as a difference. It happened, once,
  exactly as the warning in `docs/browser-testing.md` says it would.

Composer, always
----------------

    docker-compose exec php composer <cmd> --no-plugins --no-scripts --no-interaction

`--no-plugins` because `symfony/flex` v1.1.1 is a Composer-1-only plugin, and
`--no-scripts` because the composer scripts reference a package that was
removed here. Composer 1 is not an option: packagist.org dropped support for it.

Patches to tracked files
------------------------

`composer.json`
  * Repository URLs rewritten from `git@github.com:` to HTTPS (no SSH key here).
  * Added a repository for `bbc/programmes-caching-library`; it is a transitive
    requirement that upstream resolves from an internal mirror.
  * Dropped `bbc/gel-iconography-assets` (private). It only fed
    `script/update-gelicons.php`; `make-gelicons.py` replaces that.
  * `bbc-rmp/comscore` (private) now resolves to the path repository
    `local/rmp-comscore-stub`. That stub carries a no-op
    `js-modules/comscorews.js` as well as the PHP class, because `gulpfile.js`
    resolves the requirejs module `comscorews` out of the vendor directory and
    `templates/base_ds_common_js_partial.html.twig` loads it; without the file
    the module is dropped from the build and the asset 404s. Nothing is
    measured or reported either side.
  * `bbc/programmes-pages-service` pinned to the commit `composer.lock` shipped
    with this release. Upstream `master` has moved on and renamed methods this
    frontend calls.
  * `bbc/doctrine-extensions` and `twig/twig` pinned for PHP 7.4; see
    "PHP 7.4 compatibility".
  * Added `doctrine/doctrine-migrations-bundle` (^1.3, the last line compatible
    with Symfony 3.4 and doctrine-bundle ^1.8).
  * Removed `script/update-gelicons.php` and the dead `security-checker` call
    from the composer scripts.

`composer.lock`
  * `doctrine/orm` 2.6.1 -> 2.6.6, which fixes a PHP 7.3+ fatal
    ("continue" targeting switch) in `UnitOfWork`.
  * `symfony/flex`, `ocramius/package-versions`, `phpstan` moved to releases
    that work with the Composer 2 plugin API.

`config/services.yaml`
  * The no-op external API clients, promoted out of `services_dev.yaml` so they
    apply in prod. `app.metric_backend.class` defaults to `NullMetricBackend`.
  * `app.branding_client.class` -> `App\Branding\LocalBrandingClient` and
    `app.orbit_client.class` -> `App\Branding\LocalOrbitClient`. See
    "Branding and theme".
  * `_defaults: bind:` for the four `brand_*` parameters. See
    "Brand identity".
  * `app.vote.accountwrapperurl` emptied; it named an external bundle.
  * `cache.default_filesystem_provider`, the backing store for
    `cache.programmes`.
  * Fixed `app.recipe.service.class` -> `app.recipes.service.class`. The typo
    overrode nothing, which left the recipes client as the one service still
    making outbound calls. `config/services_test.yaml` now asks for the real
    class explicitly, because `RecipesControllerTest` exercises it against a
    mocked Guzzle handler.

`config/packages/csa_guzzle.yaml`, `config/packages/prod/csa_guzzle.yaml`
  * Client certificate removed; nothing needs one. Prod only sets timeouts.

`config/packages/framework.yaml`
  * `cache.programmes` backed by the filesystem instead of a Redis cluster.

`config/packages/prod/framework.yaml`
  * Assets served from this origin instead of a CDN base URL. Manifest kept.

`config/packages/prod/doctrine.yaml`
  * Unchanged in effect; the cache choices are now explicit and explained.

`config/packages/prod/monolog.yaml`
  * Logs to stderr instead of `var/log/prod.log`.

`config/parameters.yaml.dist`
  * `database_host: db`, the compose service name.
  * The four `brand_*` parameters. `config/parameters_prod.yaml.dist` carries
    the same defaults rather than deploy-time placeholders: the name is
    configuration *with a default*, not a required variable.

`config/bundles.php`
  * Registered `DoctrineMigrationsBundle` for all environments.

`config/packages/doctrine_migrations.yaml`, `migrations/`
  * New. See "Database and schema".

`phpunit.xml.dist`
  * `force="true"` on the `<env>` elements; see "Test suite status".

`config/packages/twig.yaml`
  * The four `brand_*` globals.

`config/routes.yaml`
  * `local_image`, the `/images/ic/{recipe}/{filename}` route. See
    "Browser-side external dependencies".

`package.json`, `gulpfile.js`
  * Ported from gulp 3 + node-sass (which cannot run on modern Node) to
    gulp 5 + dart-sass. Unrelated to the PHP side.
  * `jquery` added as a dependency, and a `jsVendor` step that copies it and
    RequireJS out of `node_modules` into the build; `assets/js/istats-stub.js`
    added to the r.js module list. See "Browser-side external dependencies".

`config/parameters.yaml` is generated and gitignored.
