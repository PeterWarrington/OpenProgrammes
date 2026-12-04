/**
 * The `bump-3` module, with no BUMP in it.
 *
 * BUMP was the external embedded-media-player bundle (emp.bbci.co.uk) that
 * the Standard Media Player and the music snippet player were both built on.
 * The SMP is gone - media is an uploaded file in an <audio>/<video> element
 * now - but the snippet player still `require`s this module id, and it has a
 * documented fallback: see assets/js/snippet-player/snippets/main.js, which
 * uses its native HTML5 audio driver when BUMP is absent.
 *
 * So this resolves to null, which is what "absent" looks like to that code,
 * rather than being left unmapped (a 404 and a require callback that never
 * fires) or pointed at a host this application cannot reach.
 */
define([], function () {
    'use strict';

    return null;
});
