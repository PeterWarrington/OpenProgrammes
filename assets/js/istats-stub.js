/**
 * Local stand-in for the `istats-1` analytics module.
 *
 * `istats-1` was supplied at runtime by the external page-furniture bundle,
 * and four of our modules `define()` against it - istats-tracking, stream,
 * smp/recommendationsBump and smp/uasService. With that bundle gone the module
 * id resolved to /istats-1.js, 404'd, and took rv-bootstrap down with it: no
 * lazy-loading and no link tracking on any Ds2013 page.
 *
 * This answers with the API those modules call and does nothing. It is the
 * seam to implement against if this deployment ever wants analytics; it is
 * deliberately not wired to anything today.
 *
 * Registered in the base templates as the `istats-1` path. The r.js build
 * keeps `istats-1` as an `empty:` external exactly as before, so this stays a
 * single shared file rather than being inlined into every bundle.
 */
define(function () {
    'use strict';

    function noop() {}

    return {
        track: noop,
        log: noop,
        addCollection: noop,
        addLabels: noop,
        setCountername: noop,
        getCountername: function () {
            return '';
        },
        invalidate: noop
    };
});
