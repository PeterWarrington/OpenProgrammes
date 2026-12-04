# Reference design language (extracted from the reference site, Nov 2026)

Source: the site's own CSS, two pages — a landing page and a long-form content
page. Values below are observed, not inferred. NO names, copy, logos or
identifying content are to be reused: this is the visual language only.

## Palette

    background        #212121    page background, everywhere
    surface           #393737    blockquotes, code, inset blocks ("nolink")
    foreground        #ffffff    body text
    accent            #15e2ce    ALL headings, ALL links (link = visited)
    keyline-strong    #ffffff    1px rules (page-header bottom, table row tops)
    quote-bar         #dce6f0    0.3rem left bar on blockquotes (pale blue)
    code-text         #b4d4e2    inline code foreground on surface

Dark theme only. There is no light variant.

## Typography

    stack     -apple-system, BlinkMacSystemFont, "Segoe UI", "Noto Sans",
              Helvetica, Arial, sans-serif
    mono      Consolas, "Liberation Mono", Menlo, Courier, monospace
    body      1.1rem desktop / 1rem small, line-height 1.5
    headings  font-weight: NORMAL (never bold), colour = accent, margin-top 0
    h1        2rem   (page header)
    h2        15pt   (page header subtitle/tagline)
    p         margin-bottom 1em

Headings being normal-weight and accent-coloured is the single most
characteristic rule. Do not bold them.

## Layout

    measure      max-width 64rem, margin 0 auto
    padding      2rem 6rem  ->  2rem 4rem (<=64em)  ->  2rem 1rem (small)
    page header  left-aligned (text-align: start), border-bottom 1px #ffffff,
                 NO background image/gradient
    media        img, video { max-width: min(90vw, 500px) } - deliberately
                 constrained, never full-bleed
    tables       td { border: none }  tr { border-top: 1px solid #ffffff }

## Hard rules (what makes it not look generated)

    border-radius   0 everywhere, EXCEPT: 0.3rem on code/pre, 100% on avatars
    box-shadow      none. Anywhere. (one inset on <kbd> only)
    gradients       none - the base theme had one and it was explicitly killed
                    with background-image: none
    webfonts        none - system stack only
    separation      achieved with 1px keylines and flat surface swaps, never
                    with elevation

Avoid, as the opposite of this language: layered shadows, 12-16px rounded
cards, indigo/violet gradients, glassmorphism, Inter/Poppins, emoji in
headings, gradient text, centred hero blocks.

## Icon convention (the reference site already uses GEL icons)

    .gel-icon            { fill: currentColor }
    .gel-icon--small     { 16px }
    .gel-icon--medium    { 32px }
    .gel-icon--large     { 64px }
    .gel-icon--text      { height/width 1em, vertical-align text-top,
                           margin-top 0.1em }
    .gel-icon-loading    { 1s linear infinite spin }

Adopt these class names and sizes for the 447 GEL icons already generated into
assets/gelicons, so the icon API matches the reference.

## Mapping onto this codebase

GEL foundations already present - use them, do not reinvent:
  - src/DsAmen/Css/Core/_breakpoints.scss: gel1b 320, gel2 400, gel2b 480,
    gel3 600, gel3b 768, gel4 1008, gel5 1280 + gel-unit() spacing switch
  - src/Ds2013/Css/Core/Gel/: type scale, grid, gelicon
  - src/DsAmen/Css/Core/Settings/_colors.scss has a COMMENTED-OUT dark palette
    from the original design ($body-grey #262525, $box-grey #3b3a3a,
    $keyline-grey, $body-text #fff) which is structurally this same theme.
    Revive that structure with the values above; the accent replaces the live
    $iplayer-pink #f54997.

GEL typography is Reith Sans/Serif, which is BBC-proprietary and cannot ship.
Keep GEL's scale and vertical rhythm, render it in the system stack. The
templates set class="b-reith-sans-font" - that class simply must not pull a
webfont.
