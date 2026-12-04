'use strict';

const fs = require('fs');
const gulp = require('gulp');
const sass = require('gulp-sass')(require('sass'));
const { gulpSassError } = require('gulp-sass-error');
const sourcemaps = require('gulp-sourcemaps');
const rev = require('gulp-rev');
const revdelOriginal = require('gulp-rev-delete-original');
const del = require('del');
const requirejsOptimize = require('gulp-requirejs-optimize');
const esbuild = require('esbuild');
const autoprefixer = require('gulp-autoprefixer');
const override = require('gulp-rev-css-url');
const gulpif = require('gulp-if');

const staticPathSrc = 'assets';
const staticPathDist = 'web/assets';
const sassMatch = '/sass/**/*.scss';
const jsMatch = '/js/**/*.js';
const imageMatch = '/images/*';

// Modules that live in composer-installed packages. They are only present
// once `composer install` has run, so they are skipped when missing.
const comscoreJs = 'vendor/bbc-rmp/comscore/js-modules/comscorews.js';

// Third-party libraries that the page used to pull straight off a CDN, copied
// verbatim into the build so the app serves them itself and works offline.
//   - require.js used to arrive inside the orbit payload; the branding head
//     links this copy instead (App\Branding\SiteChrome).
//   - jquery replaces the hardcoded jquery-1.9.1 CDN URL in the base
//     templates. It is excluded from the r.js bundles ('jquery-1.9': 'empty:')
//     exactly as the CDN copy was, so it stays a single shared file.
const vendorJs = [
    'node_modules/requirejs/require.js',
    'node_modules/jquery/dist/jquery.min.js',
];

var throwError = true;
var isSandbox = false;

function jsClean() {
    return del([staticPathDist + '/js']);
}

function jsBuild() {

    const modulesToOptimize = [
        staticPathSrc + '/js/**/rv-bootstrap.js',
        staticPathSrc + '/js/**/stream.js',
        staticPathSrc + '/js/**/dsamen-bootstrap.js',
        staticPathSrc + '/js/**/timezone-notification.js',
        staticPathSrc + '/js/**/episode-guide.js',
        staticPathSrc + '/js/**/popup.js',
        staticPathSrc + '/js/**/gallery.js',
        staticPathSrc + '/js/snippet-player/**/snippets.js',
        staticPathSrc + '/js/third-party.js',
        staticPathSrc + '/js/bump-null.js',
        staticPathSrc + '/js/istats-stub.js',
        comscoreJs,
        'node_modules/picturefill/dist/picturefill.js'
    ].filter(function(module) {
        return module !== comscoreJs || fs.existsSync(comscoreJs);
    });

    const baseConfig = {
        "baseUrl": "assets/js",
        "paths": {
            "jquery-1.9": "empty:",
            "picturefill": "../../node_modules/picturefill/dist/picturefill",
            "lazysizes": "../../node_modules/lazysizes/lazysizes-umd",
            "eqjs": "../../node_modules/eq.js/dist/eq.polyfilled.min",
            "comscorews" : "../../vendor/bbc-rmp/comscore/js-modules/comscorews",
            "rmpcomscore/base" : "../../vendor/bbc-rmp/comscore/js-modules/base",
            "orb/cookies": "empty:",
            // The snippet player declares a `bump-3` dependency; `empty:`
            // leaves it as a runtime dependency for the page's requirejs
            // config to resolve, which it does with js/bump-null.js.
            'bump-3': 'empty:',
            'snippets': 'snippet-player/snippets', // map snippet.js because is not in the "baseUrl"
            'playlister': 'snippet-player/', // map all the snippets folders
            'istats-1': 'empty:',
            'idcta/idcta-1': 'empty:'
        },
        "optimize": 'uglify',
        "map": {
            "*": {
                "jquery": "jquery-1.9"
            }
        }
    };

    // Some files have specific config, such as they depend upon rv-bootstrap,
    // but don't want to include that file in the compiled output
    // Key is the filename relative to the js folder
    const perFileOptions = {
        'timezone-notification.js': { exclude: ['rv-bootstrap'] },
    };

    const config = function(file) {
        const fileOptions = perFileOptions[file.relative] || {};
        return Object.assign({}, baseConfig, fileOptions);
    };

    return gulp.src(modulesToOptimize, {encoding: false})
        .pipe(gulpif(isSandbox, sourcemaps.init()))
        .pipe(requirejsOptimize(config))
        .pipe(gulpif(isSandbox, sourcemaps.write('.')))
        .pipe(gulp.dest(staticPathDist + '/js'));
}

function jsVendor() {
    return gulp.src(vendorJs, {encoding: false})
        .pipe(gulp.dest(staticPathDist + '/js'));
}

// ---------------------------------------------------------------------------
// The Admin page editor: React, bundled by esbuild.
//
// WHY NOT requirejs. Everything else here is AMD, optimised by r.js. JSX
// needs a transform and r.js has none, and React is not AMD. The two honest
// options were (a) vendor the react/react-dom UMD builds through jsVendor and
// write the editor in plain createElement calls, or (b) add one bundler. (b)
// won: an editor is the one place in this application with enough interactive
// state that reading it as nested createElement calls would be the main
// obstacle to changing it, and esbuild is a single binary with JSX built in
// and no configuration file.
//
// It is ONE output file with React compiled into it, deliberately: a shared
// React through jsVendor would need a second <script> and a global, and
// nothing else in this application uses React. Nothing is fetched from a CDN
// - see "Browser-side external dependencies" in local/README.md.
//
// The output lands in web/assets/js like every other script, so the existing
// revAssets step revs it and the template resolves it through the manifest.
// There is no separate watch or dev server.
// ---------------------------------------------------------------------------
//
// TWO ENTRY POINTS, not one bundle used twice. `admin-editor.js` is the
// editing surface - ProseMirror, the document model, the regions, the
// inspector - and is loaded only by the editing shell. `admin-forms.js` is
// the picker over a form screen's choice fields, loaded only by a form that
// has one, and is a fraction of the size because it pulls in React, the api
// module and Picker.jsx and nothing else. Serving the whole editor to a
// screen that wants one combobox would be paying 397KB for a text input.
// Both import the SAME Picker.jsx: there is one picker in this application.
// ---------------------------------------------------------------------------
const esbuildCommon = {
    bundle: true,
    format: 'iife',
    target: ['es2018'],
    jsx: 'automatic',
    minify: true,
    legalComments: 'none',
    logLevel: 'warning',
    define: {'process.env.NODE_ENV': '"production"'}
};

function jsAdmin() {
    return esbuild.build(Object.assign({}, esbuildCommon, {
        entryPoints: [staticPathSrc + '/js-admin/editor/index.jsx'],
        outfile: staticPathDist + '/js/admin-editor.js'
    }));
}

function jsAdminForms() {
    return esbuild.build(Object.assign({}, esbuildCommon, {
        entryPoints: [staticPathSrc + '/js-admin/forms/index.jsx'],
        outfile: staticPathDist + '/js/admin-forms.js'
    }));
}

const js = gulp.series(jsClean, gulp.parallel(jsBuild, jsVendor, jsAdmin, jsAdminForms));

// ------

function sassClean() {
    return del([staticPathDist + '/css']);
}

function sassBuild() {
    return gulp.src(staticPathSrc + sassMatch)
        .pipe(gulpif(isSandbox, sourcemaps.init()))
        .pipe(sass({
            style: 'compressed',
            loadPaths: ['src', 'node_modules']
        }).on('error', gulpSassError(throwError)))
        .pipe(autoprefixer({
            cascade: false, remove: false
        }))
        .pipe(gulpif(isSandbox, sourcemaps.write('.')))
        .pipe(gulp.dest(staticPathDist + '/css/'));
}

const sassTask = gulp.series(sassClean, sassBuild);

// ------

function imagesClean() {
    return del([staticPathDist + '/images']);
}

function imagesBuild() {
    return gulp.src(staticPathSrc + '/images/**/*', {encoding: false})
        .pipe(gulp.dest(staticPathDist + '/images/'));
}

const images = gulp.series(imagesClean, imagesBuild);

// ------

function revAssets() {
    return gulp.src([staticPathDist + '/**/*', '!' + staticPathDist + '/**/rev-manifest.json'], {encoding: false})
        .pipe(rev())
        .pipe(override())
        .pipe(gulp.dest(staticPathDist))
        .pipe(revdelOriginal()) // delete no-revised file
        .pipe(rev.manifest('rev-manifest.json'))
        .pipe(gulp.dest(staticPathDist));
}

const build = gulp.parallel(sassTask, images, js);

/*
 * Entry tasks
 */
function watch() {
    // When watching we don't want to throw an error, because then we have to
    // go and restart the watch task if we ever write invalid sass, which would
    // be really annoying.
    throwError = false;

    gulp.watch(
        [staticPathSrc + sassMatch, 'src/**/*.scss'],
        sassTask
    );

    gulp.watch([staticPathSrc + imageMatch], images);
    gulp.watch([staticPathSrc + jsMatch], js);
    gulp.watch([staticPathSrc + '/js-admin/**/*.jsx', staticPathSrc + '/js-admin/**/*.js'],
        gulp.parallel(jsAdmin, jsAdminForms));
}

function enableSandbox(cb) {
    isSandbox = true;
    cb();
}

exports.js = js;
exports.jsVendor = jsVendor;
exports.jsAdmin = jsAdmin;
exports.jsAdminForms = jsAdminForms;
exports.sass = sassTask;
exports.images = images;
exports.rev = gulp.series(build, revAssets);
exports.watch = watch;
exports.default = gulp.series(enableSandbox, build);
exports.distribution = gulp.series(build, revAssets);
