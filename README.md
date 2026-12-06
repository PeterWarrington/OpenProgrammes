OpenProgrammes
==============

### Publish a Podcast. Or manage a whole TV station. - A TV, Radio, Podcast programme manager, scheduler and hoster.

OpenProgrammes is a platform for organising and displaying video, audio, podcasts, broadcast schedules, and more.

Based on a BBC Open Source release of their /programmes/ site circa 2024.

<table>
<tr>
<td colspan="2"><img src="docs/screenshots/podcast-1.png" width="500px"/></td>
<td><img src="docs/screenshots/clip-1.png" width="250px"/></td>
</tr>
<tr>
<td><img src="docs/screenshots/schedule-1.png" width="250px"/> </td>
<td><img src="docs/screenshots/article-1.png" width="250px"/></td>
<td><img src="docs/screenshots/episode-1.png" width="250px"/></td>
</tr>
</table>

A self-hosted catalogue, schedules and publishing system for programmes: brands, series and episodes, broadcast schedules, editorial articles and profiles, and the media that goes with them.

The broadcaster's name, the palette and the chrome are configuration, not code
- see "Brand identity" in local/README.md. `OpenProgrammes` is only the
default value.

Provenance and licence
----------------------

This repo is released under the MIT License. OpenProgrammes is derived from the BBC's `programmes-frontend`
(<https://github.com/bbc/programmes-frontend> no longer available), used under the Apache License
2.0. It has since been made
self-contained: it talks to no BBC service, carries no BBC branding, and the
clients for BBC-internal APIs are inert local no-ops.

Running it
----------

The application runs locally as a production-shaped stack - nginx, php-fpm 7.4
and MariaDB under compose, with `APP_ENV=prod`:

    cp config/parameters.yaml.dist config/parameters.yaml
    python3 local/make-gelicons.py
    yarn install && yarn run gulp-ci
    docker-compose up -d --build
    docker-compose exec php composer install --no-plugins --no-scripts --no-interaction
    docker-compose exec -u www-data php bin/console doctrine:migrations:migrate
    docker-compose exec -u www-data php bin/console app:seed:catalogue --force

Then <http://localhost:8000/programmes>.

**To publish anything you also need an administrator**, and there is
deliberately no default password:

    docker-compose exec -u www-data php bin/console admin:password

Paste the line it prints into `config/parameters.yaml` under `parameters:`,
then `docker-compose exec -u www-data php bin/console cache:clear --env=prod`.
Until you do, every `/admin` request is refused with a page that says exactly
this. Then sign in at <http://localhost:8000/admin>.

What you get
------------

**Nothing of anybody else's.** `app:seed:catalogue` creates three channels -
"TV", "Radio" and "Podcast" - and no programmes, no schedules, no pages and no
media. A catalogue cannot have nothing at all in it, because a programme has
to belong to a channel; three is the smallest thing that is still a working
site, and "Podcast" is there so somebody publishing a podcast is never asked
which television station it is on. Turn off the ones you do not use under
*Admin → Channels*.

The site's name is the `brand_name` parameter, not anything in the data.

If you want something to look at before you make your own, add `--demo`:

    docker-compose exec -u www-data php bin/console app:seed:catalogue --demo --force

which adds one TV programme with a series, three episodes and a clip, one
radio programme with an episode and a clip, a gallery, a collection, a season,
a featured item, some credits, a week of schedules, an example feature, four
profiles and two generated media files. It is also what the component
styleguide and the verification scripts in `local/bin` need. Run the command
again without `--demo` to get back to an empty catalogue - it purges first
either way.

Publishing it as files
----------------------

The whole public site can be written out as static HTML - no PHP, no
database, no admin - for GitHub Pages or anything else that serves files:

    docker-compose exec -u www-data php bin/console app:export:static --out=var/export

Pages, stylesheets, pictures, audio and the podcast feed all come with it, and
every address keeps working because each page is written as a directory with
an `index.html` in it. A GitHub **project** site lives under a subpath, so add
`--base=/your-repo`; a user site at `you.github.io` does not need one.
`--no-media` leaves the audio and video behind.

Try it before you push it:

    cd var/export && python3 -m http.server 8001

An export is a snapshot: run it again after publishing. The admin stays at
home - a static copy has no editor, and nothing in it can be changed by a
visitor.

**[local/README.md](local/README.md) is the reference** for the stack: how to
run console commands, composer and the tests against it, how the service
wiring differs per environment, what is cached where, how the schema and the
seed data work, and the PHP 7.4 pins that must not be unpinned.

Static Assets
-------------

Using Yarn allows the dependencies to be properly locked, and can abstract away
the need to install other packages globally.
[Install Yarn](https://yarnpkg.com/en/docs/install) first.

Then perform `yarn install`

To perform the development tasks (`APP_ENV=dev` only - this build does **not**
write `web/assets/rev-manifest.json`)
`yarn run gulp`

To perform the dist tasks. This is what `APP_ENV=prod` needs: it fingerprints
every asset, deletes the unrevved original and writes the manifest that prod
resolves every asset through.
`yarn run gulp-ci`

To watch for file changes
`yarn run watch`

Composer
--------

Always run composer as:

    docker-compose exec php composer <cmd> --no-plugins --no-scripts --no-interaction

`--no-plugins` because `symfony/flex` v1.1.1 is a Composer-1-only plugin, and
`--no-scripts` because the `post-install-cmd` scripts run `cache:clear` and
reference a package that is not available here. See "Composer, always" in
[local/README.md](local/README.md).



Translations
------------

### Updating translation files with new placeholders

This is a two step process. You need to update both the programmes.pot template
and the English translation file. Sorry, but that's the way GetText expects you
to work.


#### To add an entry

Open `translations/programmes/programmes.pot` and add your new
entry.

```
#.The English translation
msgid "my_shiny_new_entry"
msgstr ""
```

The comment should contain the full english translation and is needed as
guidance for translators in other languages.

**msgid can only contain the characters [A-Za-z0-9_:-].** This is a limitation
of our translate-tool app and not the PO file format itself.

Entries in the template file **should be in alphabetical order**. This is so
that we can reduce the potential for merge noise, allowing us to focus on
specific changes rather than automatic re-ordering. You must either add your
entries in the correct order, or add them all at the bottom, then run
`script/translate-alphabetiseAll.sh programmes` to move them into the correct
ordering.

After saving the template file, run
`script/translate-updateFromTemplate.sh programmes` to add the new entries to
all translation files. Then edit the en.po file and add your english
translation.

```
#.The English translation
msgid "my_shiny_new_entry"
msgstr "The English translation"
```


#### To remove an entry

Remove the entry from the programmes.pot template and run
`script/translate-updateFromTemplate.sh programmes`


### Updating translation files with new translations (supplied by a translator in .po format)

There's a script that does most of this for you -
`translate-updateLanguageFromSuppliedPO.sh`. For example, to update the Welsh
translation file (language code "cy") from a new file supplied by a translator:

```sh
./script/translate-updateLanguageFromSuppliedPO.sh ~/Downloads/new-translations-cy_GB.po programmes cy
```

Once you've done that, you'll probably want to run a diff to check everything
is OK and remove any superfluous headers added by the .po editor by hand. But
the script should take care of any changes in ordering or new/wrong entries that
may have been added by the translator's .po editor. It uses msgmerge from the
command line internally.

Profiling
-----------
There is a long-lived (hopefully) profiling branch named profiling-build which brings
in tideways (basically xhprof updated for PHP7), a GUI and a few other things
which you can run on Cosmos INT. It uses https://github.com/bbc/programmes-xhprof to setup the profiling.
 Got to that repository to see the available configuration options.

How to do this:
Checkout the profiling-build branch, rebase it on master and deploy this branch to INT. This assumes that the 
code you want to profile is on master of course. 

Visit /whatever/your/route/is?__profile=1 (Note the double underscore).
Load that at least 5 times to make sure that everything that should be cached is cached.
Now visit /xhprof/xhprof_html/index.php .
You should see a list of your visits along with a load of metrics on execution. 

Fixtures and scenarios
-----------
The codebase has the ability to switch to a fixture database and a set of fixtured HTTP calls dynamically on the
INT and TEST environments. 

To load a scenario, simply visit the fixtured page with the query string __scenario=scenario-name in the URL

To view a page using the fixture database (but not fixtured HTTP calls) use the query string __scenario=browse

To create a scenario/fixtures there are a few steps. Firstly you will need to create a file named "fixture.ini" in
the script folder on your cloud sandbox. Populate it with the following
```bash
PASSWORD="the_password"
```  
you can obtain the password from the usual place.

Now cd to the checkout out programmes frontend code and run ```./script/fixture```. The script can do 3 things, 
documented in the help output. Generate a new scenario (the code will error if the scenario name already exits). 
Regenerate an existing scenario (this basically uses all the existing HTTP fixtures, but creates new ones for any
unfixtured URLs). Or delete a scenario. Have fun!


Developing on fixtures and scenarios
---------------------------------

If you're developing on the scenario and fixture mechanisms you should make sure all DB writes go to your local
database. Make sure all fixture_database_* parameters are pointing at your local database.

The following parameters are especially important: 
* scenario_database_name - This is where HTTP fixtures and scenario name/time/URLs are written. It must be writable by 
fixture_database_user.
* fixture_database_name - Your local copy of the /programmes database

In order to create and populate the scenario datbase, run the following command (will update scenario_database_name, be careful)  
```
php bin/console doctrine:schema:update --em fixture --env dev_fixture
```

Updating the fixture database on test
---------------------------------

The fixture database on test is not kept up to date by the standard faucet migrations. It has to be done 
manually once in a while. To do this, ssh into a FRONTEND server on test with the latest programmes pages service. 
Run the following command to check what needs to be updated  
```
php /var/www/programmes-frontend/bin/console --env=prod_test_fixture doctrine:schema:update  --dump-sql
```
If that looks reasonable, run
```
php /var/www/programmes-frontend/bin/console --env=prod_test_fixture doctrine:schema:update  --force
``` 

License
-------

This repository is available under the terms of the MIT license.
View the [LICENSE file](LICENSE) file for more information.

Copyright 2026 Peter Warrington
Copyright 2024 BBC