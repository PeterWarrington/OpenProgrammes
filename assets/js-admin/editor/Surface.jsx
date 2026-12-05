// =============================================================================
// The editing surface: the page, with editing turned on.
// =============================================================================
//
// What this component is responsible for is deliberately small, because the
// page is already there. It
//
//   * makes the plain-text fields the templates marked editable, editable;
//   * mounts the ONE document editor on the `data-edit-region="body"` element,
//     when there is one;
//   * draws a bar along the bottom and an inspector down the side;
//   * rewrites in-site links so that clicking one keeps you in editing mode,
//     which is what makes "the admin is the site" literally true rather than
//     a slogan - there is no separate navigation tree, you browse the site.
//
// It renders NOTHING that belongs to the page. Every pixel of the content is
// the real templates' output.

import { useEffect, useRef, useState } from 'react';
import Children from './Children.jsx';
import Credits from './Credits.jsx';
import Inspector from './Inspector.jsx';
import KeyFacts from './KeyFacts.jsx';
import Members from './Members.jsx';
import Move from './Move.jsx';
import Facts from './Facts.jsx';
import Nav from './Nav.jsx';
import Promotion, { AddPromotion } from './Promotion.jsx';
import Tree from './Tree.jsx';
import { DocumentEditor } from './editor.js';
import { InlineFields } from './fields.js';
import { Regions, markNavStrip } from './regions.js';

/**
 * Keep the editing prefix on in-site links.
 *
 * Done in the browser and not on the server on purpose: rewriting hrefs
 * server-side would make the editing render differ from the published one in
 * the href values, and the structural-identity check would have to be told to
 * ignore that. Doing it here leaves the served markup identical and the proof
 * as strong as it can be.
 */
function keepEditingOnLinks(config) {
    const editable = new Set(config.editableRoutes || []);

    document.addEventListener('click', (event) => {
        const anchor = event.target && event.target.closest ? event.target.closest('a[href]') : null;
        if (!anchor || event.defaultPrevented || event.metaKey || event.ctrlKey || event.button !== 0) {
            return;
        }
        if (anchor.hasAttribute('data-edit-field')) {
            return;        // the masthead name: being edited, not followed
        }
        if (anchor.closest('.wy-root')) {
            return;        // the bar and the inspector are not the page
        }

        const href = anchor.getAttribute('href') || '';
        if (href[0] !== '/' || href.indexOf('//') === 0 || href.indexOf(config.editBase + '/') === 0) {
            return;
        }

        event.preventDefault();
        window.location.href = config.editBase + href;
    }, true);
}

/**
 * Give each key fact a local identity, for the panel's benefit only.
 *
 * `admin_key_fact` rows are deleted and reinserted on every save
 * (DocumentStore::replaceKeyFacts), so the API deliberately sends only the
 * title, the answer and the address - an id the client held would be stale
 * the moment it was used. `Ordered.jsx` needs a stable key per row while the
 * panel is open, so one is stamped on here and never leaves the browser.
 */
function stampKeyFacts(facts) {
    return (facts || []).map((fact, index) => ({
        key: 'stored-' + index,
        title: fact.title || '',
        answer: fact.answer || '',
        url: fact.url || '',
    }));
}

export default function Surface({ api, config }) {
    const [status, setStatus] = useState('');
    const [problem, setProblem] = useState(false);
    const [palette, setPalette] = useState([]);
    const [pictures, setPictures] = useState([]);
    const [selected, setSelected] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [state, setDocState] = useState(null);
    const [panel, setPanel] = useState('inspector');
    const [adding, setAdding] = useState(false);

    // ---- a profile's key facts ------------------------------------------
    //
    // Part of the DOCUMENT and not a table of their own with an endpoint of
    // their own, which is why they live in this component's state and travel
    // with the save rather than writing as they are typed like every other
    // panel. `admin_key_fact` is replaced wholesale by
    // DocumentStore::replaceKeyFacts() and the save endpoint already takes
    // them; see KeyFacts.jsx.
    //
    // The local `key` is stamped on here, on the way in and on the way back
    // out of a save, because the API deliberately does not send the row id -
    // the rows are deleted and reinserted every save, so an id the client
    // held would be stale the moment it was used - and `Ordered` needs a
    // stable identity per row while the panel is open.
    const [keyFacts, setKeyFacts] = useState([]);

    // ---- the programme a programme page is about -----------------------
    //
    // `programme` is the stored facts BEHIND the page: its featured items'
    // weightings and targets, its children, and which child types it can
    // hold. The page itself is already on screen; this is what the public
    // templates have no business rendering into the markup.
    const [programme, setProgramme] = useState(null);
    const [promotions, setPromotions] = useState([]);
    const [children, setChildren] = useState([]);
    const [credits, setCredits] = useState([]);
    const [members, setMembers] = useState([]);
    const [roles, setRoles] = useState({});
    const [selectedPromotion, setSelectedPromotion] = useState(null);

    const barRef = useRef(null);
    const editorRef = useRef(null);
    const fieldsRef = useRef(null);
    const regionsRef = useRef(null);
    // The regions are attached ONCE, so their handlers close over the state as
    // it was then. A ref is the current value: without it, clicking a card
    // would be judged against an empty list of featured items.
    const promotionsRef = useRef([]);
    const isDocument = Boolean(config.document);
    const isProgramme = Boolean(config.programme);
    // ONLY a profile has key facts: `admin_key_fact` is written for
    // DocumentStore::TYPE_PROFILE and the save endpoint ignores them for
    // anything else. Read off the loaded document rather than guessed from
    // the URL, so an article never shows the button.
    const isProfile = isDocument && state !== null && state.type === 'profile';

    const say = (message, isProblem) => {
        setStatus(message || '');
        setProblem(Boolean(isProblem));
    };

    /**
     * Write a new order of featured items.
     *
     * Then RELOAD, deliberately. The weighting is the server's, and each card
     * is drawn by the real public template with the option set that template
     * chooses - `h_tag`, image sizes, branding, whether the synopsis shows at
     * all. Re-rendering the cards here would mean a second copy of those
     * options, which is the second-renderer bug this editor exists to remove.
     * So the page comes back, and the card the author ends up looking at is
     * literally the visitor's card.
     */
    const reorderPromotions = (order) => {
        api.promotion({ action: 'reorder', context: config.programme.id, order })
            .then(() => {
                say('Reordered. Reloading to show you the page as it is now…');
                window.location.reload();
            })
            .catch((error) => say(error.message, true));
    };

    // ---- plain-text fields, everywhere on the page ---------------------
    useEffect(() => {
        const fields = new InlineFields({
            save: ({ subject, field, value, label }) =>
                api.saveField({ subject, field, value })
                    .then((answer) => {
                        say(label + ' saved.');
                        return answer;
                    })
                    .catch((error) => {
                        say(error.message, true);
                        throw error;
                    }),
            onStatus: (message) => say(message),
        });
        fields.attach(document);
        fieldsRef.current = fields;

        keepEditingOnLinks(config);
        document.body.classList.add('wy-body-pad');

        return () => fields.detach();
    }, []);

    // ---- the regions, and the affordances injected into them -----------
    //
    // CLIENT-SIDE, after mount. Nothing here is rendered by a public
    // template: an "add one here" placeholder in Twig would be an element the
    // published page does not have, and
    // local/bin/wysiwyg-structural-identity.sh would stop passing. That proof
    // is what guarantees the editing surface cannot drift from the real page,
    // which was the original reported bug. See regions.js.
    useEffect(() => {
        if (!isProgramme) {
            return undefined;
        }

        const regions = new Regions({
            onAdd: (accepts) => {
                if (accepts === 'promotion') {
                    setPanel('add-promotion');
                } else if (accepts === 'episode') {
                    setPanel('children');
                } else if (accepts === 'person') {
                    setPanel('credits');
                } else if (accepts === 'member' || accepts === 'picture') {
                    setPanel('members');
                }
            },
            // A region that OPENS what it already holds rather than adding
            // one more. The availability panel is the programme's own
            // description and picture: one of each, always there, sometimes
            // blank.
            onOpen: (accepts) => {
                if (accepts === 'facts') {
                    setPanel('facts');
                }
            },
            onSelect: (kind, id) => {
                if (kind !== 'promotion') {
                    return;
                }
                // Matched from what the server said, not from the card's
                // markup: the panel shows weighting, cascade and target, and
                // none of those is in the page.
                //
                // A card that is NOT among them is one cascading down from an
                // an ancestor - a brand's featured item shown on its series
                // and episodes - and it belongs to that ancestor. Saying so
                // is the fix for a dead click: the panel used to be asked for
                // a card it did not have and rendered nothing at all.
                if (!promotionsRef.current.some((one) => one.pid === id)) {
                    say(
                        'That featured item belongs to a programme above this one and cascades '
                        + 'down to here, so it is edited on that programme\u2019s page. The '
                        + 'catalogue panel will get you there.',
                        true,
                    );

                    return;
                }
                setPanel('promotion');
                setSelectedPromotion(id);
            },
            // The arrows. `by` is -1 or 1 and the order is read off the
            // page, because the page is what the server last rendered.
            onMove: (kind, id, by) => {
                if (kind !== 'promotion') {
                    return;
                }
                const order = regions.orderOf('promotion');
                const at = order.indexOf(id);
                const to = at + by;
                if (at < 0 || to < 0 || to >= order.length) {
                    return;
                }
                order.splice(to, 0, order.splice(at, 1)[0]);
                reorderPromotions(order);
            },

            // Dragging. The order arrives already computed by
            // dragorder.js - which is the SAME computation the panels' lists
            // use - so there is one place that knows where a dropped thing
            // lands and one place that writes it.
            onReorder: (kind, order) => {
                if (kind === 'promotion') {
                    reorderPromotions(order);
                }
            },
        });

        regions.attach(document);
        regionsRef.current = regions;

        return () => regions.detach();
    }, [isProgramme]);

    // ---- what is behind a programme page -------------------------------
    useEffect(() => {
        if (!isProgramme) {
            return;
        }

        api.programme()
            .then((answer) => {
                if (!answer) {
                    return;
                }
                absorb(answer);
            })
            .catch((error) => say(error.message, true));
    }, [isProgramme]);

    /**
     * Take in everything behind the page from one answer.
     *
     * One function, because the two callers - the first load and the refresh
     * after a write - have to agree about every list, and the way they stop
     * agreeing is one of them being given a new member and the other not.
     */
    function absorb(answer) {
        setProgramme(answer.programme);
        setPromotions(answer.promotions || []);
        promotionsRef.current = answer.promotions || [];
        setChildren(answer.children || []);
        setCredits(answer.credits || []);
        setMembers(answer.members || []);
        setRoles(answer.roles || {});
    }

    /**
     * Re-read the facts behind the page, and reload the page itself when the
     * server says the rendering changed.
     *
     * `reload` is the server's judgement, not the client's: it knows whether
     * what changed is something the public template renders. A headline
     * typed on a card does not need the page back; a new card, a different
     * target, a new picture or a new order does, because every one of those
     * is drawn by the real template from values this client does not have.
     */
    const refresh = (answer) => {
        if (answer && answer.reload) {
            window.location.reload();

            return;
        }

        api.programme()
            .then((next) => {
                if (!next) {
                    return;
                }
                absorb(next);
                if (regionsRef.current) {
                    regionsRef.current.attach(document);
                }
            })
            .catch((error) => say(error.message, true));
    };

    // ---- the one document editor ---------------------------------------
    useEffect(() => {
        if (!isDocument) {
            return undefined;
        }

        let editor = null;

        Promise.all([api.palette(), api.pictures(), api.loadDocument()])
            .then(([paletteAnswer, pictureAnswer, document_]) => {
                setPalette(paletteAnswer.palette || []);
                setPictures((pictureAnswer && pictureAnswer.pictures) || []);
                setDocState(document_.document);
                setKeyFacts(stampKeyFacts(document_.keyFacts));

                const region = document.querySelector('[data-edit-region="body"]');
                if (!region) {
                    say(
                        'This page has no content on it yet, so there is nothing to mount the '
                        + 'editor on. Add the first block from the bar below.',
                    );
                    return;
                }

                editor = new DocumentEditor(region, document_, {
                    onChange: () => setDirty(true),
                    onSelection: (next) => setSelected(next),
                    renderBlock: (type, payload, column) => api.renderBlock(type, payload, column),
                });
                editorRef.current = editor;
            })
            .catch((error) => say(error.message, true));

        return () => {
            if (editor) {
                editor.destroy();
            }
        };
    }, []);

    const save = () => {
        const editor = editorRef.current;
        if (!editor) {
            return;
        }
        say('Saving…');
        // KEY FACTS GO WITH THE DOCUMENT, in the same body and the same
        // transaction - `admin_key_fact` is replaced wholesale, and the
        // endpoint only touches it when `keyFacts` is PRESENT
        // (`isset($body['keyFacts'])` in EditorApiController::save). So this
        // is sent only for a profile: an article has none, and sending an
        // empty list from a page that cannot have them would be asking the
        // server to delete rows it is not looking at.
        const payload = editor.payload();
        if (isProfile) {
            payload.keyFacts = keyFacts.map((fact) => ({
                title: fact.title,
                answer: fact.answer,
                url: fact.url || '',
            }));
        }

        api.saveDocument(payload)
            .then((answer) => {
                editor.replaceWith(answer);
                setDocState(answer.document);
                // Re-stamped from the ANSWER and not left as it was: the
                // answer is what was stored, so a fact with no label and no
                // value at all has gone and the panel has to agree.
                setKeyFacts(stampKeyFacts(answer.keyFacts));
                setDirty(false);
                say('Saved. This is the page.');
            })
            .catch((error) => say(error.message, true));
    };

    const publish = () => {
        const next = state && state.state === 'published' ? 'draft' : 'published';
        api.setState(next)
            .then((answer) => {
                setDocState(answer.document);
                say(next === 'published'
                    ? 'Published. It is live at its own address now.'
                    : 'Taken down. Only this editing address shows it now.');
            })
            .catch((error) => say(error.message, true));
    };

    const addBlock = (type) => {
        setAdding(false);
        const editor = editorRef.current;
        if (!editor) {
            say('There is nowhere on this page to put a block yet.', true);
            return;
        }
        editor.insertBlock(type).then(() => setDirty(true));
    };

    // ---- how tall the bar actually is -----------------------------------
    //
    // The bar wraps - a document page has four more buttons than a programme
    // page, and any page's bar takes two rows at a narrow window - and two
    // things have to stay clear of it: the inspector panel, which is fixed to
    // the bottom of the window, and the end of the page itself. Both were
    // written against one row's worth, so a wrapped bar covered the top edge
    // of its own Save button and the last line of the page. CSS cannot measure
    // this; the measurement is published as a custom property and _wysiwyg.scss
    // reads it, with the old constant as its fallback.
    useEffect(() => {
        const bar = barRef.current;
        if (!bar || typeof ResizeObserver === 'undefined') {
            return undefined;
        }
        const publish = () => {
            document.documentElement.style.setProperty(
                '--wy-bar-height', Math.ceil(bar.getBoundingClientRect().height) + 'px',
            );
        };
        publish();
        const observer = new ResizeObserver(publish);
        observer.observe(bar);
        return () => {
            observer.disconnect();
            document.documentElement.style.removeProperty('--wy-bar-height');
        };
    }, []);

    // ---- the programme navigation strip --------------------------------
    //
    // On EVERY surface and not only a programme page, because the strip is
    // chrome: an article under a programme shows it too, and the "Navigation"
    // button in the bar has always been available there. Outside the
    // `isProgramme` effect for that reason, and because the strip is not a
    // `data-edit-region` - it cannot be one, see markNavStrip().
    useEffect(() => {
        const remove = markNavStrip(() => setPanel('nav'));

        return remove;
    }, []);

    // Save on Ctrl/Cmd-S, because an editor you have to reach for the mouse
    // to save is an editor people lose work in.
    useEffect(() => {
        const onKey = (event) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's' && isDocument) {
                event.preventDefault();
                save();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [state]);

    // Leaving with unsaved changes.
    useEffect(() => {
        const onLeave = (event) => {
            if (!dirty) {
                return undefined;
            }
            event.preventDefault();
            event.returnValue = '';

            return '';
        };
        window.addEventListener('beforeunload', onLeave);

        return () => window.removeEventListener('beforeunload', onLeave);
    }, [dirty]);

    // The page is NARROWED while a panel is open rather than covered by it:
    // the thing behind the panel is the thing being edited. The page's own
    // container, max-width and stepped gutters then do the re-layout, which
    // is why this is one class on <body> and not a width calculation here.
    const panelOpen = adding
        || panel === 'nav'
        || panel === 'tree'
        || panel === 'children'
        || panel === 'credits'
        || panel === 'members'
        || panel === 'move'
        || panel === 'facts'
        || panel === 'keyfacts'
        || panel === 'add-promotion'
        || (panel === 'promotion' && selectedPromotion !== null)
        || (panel === 'inspector' && isDocument && selected !== null);

    useEffect(() => {
        document.body.classList.toggle('wy-has-panel', panelOpen);
    }, [panelOpen]);

    const editor = editorRef.current;

    return (
        <>
            {panel === 'nav' ? (
                <Nav
                    api={api}
                    programmePid={config.programmePid || ''}
                    programmeTitle={config.programmeTitle || ''}
                    onStatus={say}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'tree' ? (
                <Tree api={api} onStatus={say} onClose={() => setPanel('inspector')} />
            ) : null}

            {panel === 'children' && programme ? (
                <Children
                    api={api}
                    programme={programme}
                    items={children}
                    onStatus={say}
                    onChanged={(answer, show) => refresh(show ? answer : null)}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'credits' && programme ? (
                <Credits
                    api={api}
                    programme={programme}
                    credits={credits}
                    roles={roles}
                    onStatus={say}
                    onChanged={(answer) => refresh(answer)}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'members' && programme ? (
                <Members
                    api={api}
                    programme={programme}
                    members={members}
                    onStatus={say}
                    onChanged={(answer) => refresh(answer)}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'facts' && programme ? (
                <Facts
                    api={api}
                    programme={programme}
                    onStatus={say}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'keyfacts' && isProfile ? (
                <KeyFacts
                    facts={keyFacts}
                    onChange={(next) => {
                        setKeyFacts(next);
                        setDirty(true);
                    }}
                    onStatus={say}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'move' && programme ? (
                <Move
                    api={api}
                    programme={programme}
                    onStatus={say}
                    onChanged={(answer) => refresh(answer)}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'add-promotion' && programme ? (
                <AddPromotion
                    api={api}
                    programme={programme}
                    onStatus={say}
                    onCreated={(answer) => refresh(answer)}
                    onClose={() => setPanel('inspector')}
                />
            ) : null}

            {panel === 'promotion' && selectedPromotion ? (
                <Promotion
                    api={api}
                    card={promotions.find((one) => one.pid === selectedPromotion) || null}
                    programme={programme}
                    onStatus={say}
                    onChanged={(answer) => refresh(answer)}
                    onClose={() => {
                        setPanel('inspector');
                        setSelectedPromotion(null);
                    }}
                />
            ) : null}

            {panel === 'inspector' && isDocument ? (
                <Inspector
                    selected={selected}
                    palette={palette}
                    pictures={pictures}
                    isArticle={Boolean(editor && editor.isArticle)}
                    onSet={(attrs) => editor && editor.setAttrs(attrs).then(() => setDirty(true))}
                    onMove={(by) => { if (editor) { editor.move(by); setDirty(true); } }}
                    onColumn={(slot) => { if (editor) { editor.moveToColumn(slot); setDirty(true); } }}
                    onDelete={() => { if (editor) { editor.deleteSelected(); setDirty(true); } }}
                    carriesFields={Boolean(editor && editor.selectedCarriesFields())}
                    splitWarning={config.splitWarning || ''}
                    onSplit={() => editor && editor.splitSelected().then(() => setDirty(true))}
                    onUpload={(file) => api.addPicture(file).then((answer) => {
                        setPictures(answer.pictures || []);
                        say('Added to the picture library.');

                        return answer.picture;
                    })}
                />
            ) : null}

            <div className="wy-bar" ref={barRef}>
                <span className="wy-bar__label">Editing</span>
                <span className="wy-bar__title">{config.subjectTitle}</span>
                {state ? <span className="wy-bar__state">{state.state}</span> : null}

                {isDocument ? (
                    <>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={() => setAdding(!adding)}>Add a block</button>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => editor && editor.addRow()}
                            disabled={!editor || !editor.isArticle}>Add a row</button>
                        {/* KEY FACTS. In the bar and not on a region, for the
                            same reason the credits and contents panels are:
                            templates/profiles/individual.html.twig renders
                            the table inside `{% if profile.getKeyFacts() %}`,
                            so a profile with none has NOTHING on the page to
                            mark, to hover or to click - and that is the
                            profile that most needs the panel. A region on the
                            surrounding column would put a "Key facts" bar
                            above the person's name, which is not where they
                            are. */}
                        {isProfile ? (
                            <button type="button" className="wy-button wy-button--small wy-button--quiet"
                                onClick={() => setPanel(panel === 'keyfacts' ? 'inspector' : 'keyfacts')}>
                                {keyFacts.length ? 'Key facts (' + keyFacts.length + ')' : 'Key facts'}
                            </button>
                        ) : null}
                    </>
                ) : null}

                {/* A programme page's own actions. Both of them create
                    something whose parent or context is THIS programme -
                    there is no picker for "where", because where is here. */}
                {isProgramme ? (
                    <>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={() => setPanel(panel === 'add-promotion' ? 'inspector' : 'add-promotion')}>
                            Add a featured item
                        </button>
                        {programme && Object.keys(programme.accepts || {}).length ? (
                            <button type="button" className="wy-button wy-button--small"
                                onClick={() => setPanel(panel === 'children' ? 'inspector' : 'children')}>
                                {programme.accepts.episode ? 'Add an episode' : 'Add something'}
                            </button>
                        ) : null}

                        {/* Credits, membership and moving. In the bar and not
                            only on a region, because all three have to be
                            reachable when the thing they are about renders
                            NOTHING: a programme with no credits shows no
                            credits panel, and an empty gallery shows an empty
                            page. Where there IS something on the page, the
                            region's own affordance opens the same panel. */}
                        {programme ? (
                            <button type="button" className="wy-button wy-button--small wy-button--quiet"
                                onClick={() => setPanel(panel === 'credits' ? 'inspector' : 'credits')}>
                                {credits.length ? 'Credits (' + credits.length + ')' : 'Credits'}
                            </button>
                        ) : null}

                        {programme && programme.hasMembers ? (
                            <button type="button" className="wy-button wy-button--small wy-button--quiet"
                                onClick={() => setPanel(panel === 'members' ? 'inspector' : 'members')}>
                                {members.length ? 'Contents (' + members.length + ')' : 'Contents'}
                            </button>
                        ) : null}

                        {programme ? (
                            <button type="button" className="wy-button wy-button--small wy-button--quiet"
                                onClick={() => setPanel(panel === 'move' ? 'inspector' : 'move')}>
                                Where it belongs
                            </button>
                        ) : null}
                    </>
                ) : null}

                <button type="button" className="wy-button wy-button--small wy-button--quiet"
                    onClick={() => setPanel(panel === 'tree' ? 'inspector' : 'tree')}>Catalogue</button>

                <button type="button" className="wy-button wy-button--small wy-button--quiet"
                    onClick={() => setPanel(panel === 'nav' ? 'inspector' : 'nav')}>Navigation</button>

                <span className="wy-bar__spacer" />

                <span className={problem ? 'wy-bar__status wy-bar__status--problem' : 'wy-bar__status'}>
                    {status || (dirty ? 'Unsaved changes' : '')}
                </span>

                {isDocument ? (
                    <>
                        <button type="button" className="wy-button wy-button--primary wy-button--small"
                            onClick={save} disabled={!editor}>Save</button>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={publish} disabled={!state}>
                            {state && state.state === 'published' ? 'Take it down' : 'Publish'}
                        </button>
                    </>
                ) : null}

                {config.advancedUrl ? (
                    <a className="wy-button wy-button--small wy-button--quiet" href={config.advancedUrl}>
                        All settings
                    </a>
                ) : null}
                <a className="wy-button wy-button--small wy-button--quiet" href={config.exitUrl}>
                    Stop editing
                </a>
            </div>

            {adding ? (
                <div className="wy-inspector">
                    <div className="wy-inspector__head">
                        <h2>Add a block</h2>
                        <span className="wy-bar__spacer" />
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => setAdding(false)}>Close</button>
                    </div>
                    <p className="wy-inspector__hint">
                        It goes in after whatever is chosen, in the same column.
                    </p>
                    {palette.map((entry) => (
                        <div key={entry.type}>
                            <button type="button" className="wy-button wy-button--small"
                                onClick={() => addBlock(entry.type)}>{entry.label}</button>
                            <p className="wy-palette__blurb">{entry.blurb}</p>
                        </div>
                    ))}
                </div>
            ) : null}
        </>
    );
}
