/**
 * LOCAL STUB for the private bbc-rmp/comscore package's browser module.
 *
 * gulpfile.js resolves the requirejs module `comscorews` to this path and
 * includes it in the optimised build when it exists. Without it the module is
 * silently dropped from the build, the `asset('js/comscorews.js')` reference in
 * templates/base_ds_common_js_partial.html.twig has nothing to resolve to, and
 * any page that renders the comscore block 404s on it - which breaks the
 * requirejs callback the rest of that block sits inside.
 *
 * Analytics are not reported anywhere: this measures nothing and sends nothing.
 * It implements only the surface the template uses - construction with
 * { labels, scorecardUrl, sscUrl } and sendPageViewBeacon(). Replace it with a
 * real implementation if and when there is an analytics endpoint to talk to.
 */
define([], function () {
    'use strict';

    function Comscore(options) {
        this.options = options || {};
    }

    Comscore.prototype.sendPageViewBeacon = function () {};

    return Comscore;
});
