// =============================================================================
// A PROFILE'S KEY FACTS.
// =============================================================================
//
// The little table at the top of a profile page - "Born | 1948 | /somewhere" -
// and until now the only way to change it was a TEXTAREA on the form screen
// where each line was `label | value | address` and the separator was a pipe.
// That is a data format, not an editor, and it is on a screen the author has
// to leave the page to reach.
//
// ---------------------------------------------------------------------------
// WHY THE SHARED ORDERED LIST AND NOT A FOURTH IMPLEMENTATION
// ---------------------------------------------------------------------------
//
// `Ordered.jsx` is drag AND arrows over one callback that takes a whole new
// order, and it is what a programme's episodes, its credits and a group's
// contents already use. The arrows matter: HTML5 drag-and-drop does not work
// on a touch screen and is unreachable by keyboard, so a list that could only
// be dragged would be a list some people cannot reorder. Writing a fourth
// copy of that would be writing the fourth place for that regression to come
// back.
//
// ---------------------------------------------------------------------------
// WHY THESE ARE SAVED WITH THE PAGE AND NOT ON THEIR OWN
// ---------------------------------------------------------------------------
//
// Every other panel in this editor writes immediately, because each is a row
// in a table of its own with an endpoint of its own. Key facts are not: they
// are part of the DOCUMENT, `admin_key_fact` is replaced wholesale by
// `DocumentStore::replaceKeyFacts()`, and the document save endpoint already
// accepts them (`keyFacts` in the body - see
// App\Admin\Controller\Api\EditorApiController::save). So they travel with
// the blocks, in the same transaction, under the same Save button, and the
// panel says so rather than letting somebody close it believing it is done.
//
// Their ORDER is `position`, renumbered from the array on save, so there is
// nothing to reconcile: the order on screen is the order that is stored.
//
// ---------------------------------------------------------------------------
// THE KEY IS LOCAL, AND HAS TO BE
// ---------------------------------------------------------------------------
//
// A stored key fact has an `admin_key_fact.id`, and the API deliberately does
// not send it: the rows are deleted and reinserted on every save, so an id
// the client held would be stale the moment it was used. `Ordered` needs a
// stable identity per row for the duration of the panel being open, so
// Surface.jsx stamps each fact with a local `key` when it loads or adds one.
// It never leaves the browser.

import Ordered from './Ordered.jsx';

export default function KeyFacts({ facts, onChange, onStatus, onClose }) {
    const items = facts || [];

    const update = (key, field, value) => {
        onChange(items.map((fact) => (
            fact.key === key ? Object.assign({}, fact, { [field]: value }) : fact
        )));
    };

    const remove = (key) => {
        onChange(items.filter((fact) => fact.key !== key));
        onStatus('Taken off the list. It goes when you save the page.');
    };

    const add = () => {
        onChange(items.concat([{
            // Date.now() is enough: these are only ever compared with each
            // other, within one open panel, and two adds cannot land in the
            // same millisecond from one click each. Math.random() guards the
            // case where they do.
            key: 'new-' + Date.now() + '-' + Math.floor(Math.random() * 1000),
            title: '',
            answer: '',
            url: '',
        }]));
    };

    const reorder = (order) => {
        const by = new Map(items.map((fact) => [fact.key, fact]));
        onChange(order.map((key) => by.get(key)).filter(Boolean));
        onStatus('Moved. The order is stored when you save the page.');
    };

    // Said out loud, before the save is attempted, because the rule lives in
    // the server (DocumentStore::assertKeyFactUrl) and an author who types a
    // bad one and then loses a save would have no idea which field did it.
    // The same three cases, in the same order: protocol-relative is refused,
    // a path is fine, otherwise it has to be http or https.
    const badAddress = items.find((fact) => {
        const url = (fact.url || '').trim();
        if (url === '') {
            return false;
        }
        if (url.indexOf('//') === 0) {
            return true;
        }
        if (url.charAt(0) === '/') {
            return false;
        }

        return !/^https?:\/\//i.test(url);
    });

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Key facts</h2>
                <span className="wy-bar__spacer" />
                <button
                    type="button"
                    className="wy-button wy-button--small wy-button--quiet"
                    onClick={onClose}
                >
                    Close
                </button>
            </div>

            <p className="wy-inspector__hint">
                The short table at the top of this profile: a label, what it says, and
                optionally somewhere it goes. They are part of the page, so they are stored
                when you <strong>Save</strong> it - along with their order.
            </p>

            {items.length ? (
                <div className="wy-list">
                    <Ordered
                        items={items}
                        keyOf={(fact) => fact.key}
                        label={(fact) => fact.title || 'this key fact'}
                        onOrder={reorder}
                    >
                        {(fact) => (
                            <div className="wy-rows__grow">
                                <label className="wy-field">
                                    <span className="wy-field__label">Label</span>
                                    <input
                                        type="text"
                                        className="wy-field__input"
                                        value={fact.title}
                                        placeholder="Born"
                                        onChange={(event) => update(fact.key, 'title', event.target.value)}
                                    />
                                </label>
                                <label className="wy-field">
                                    <span className="wy-field__label">What it says</span>
                                    <input
                                        type="text"
                                        className="wy-field__input"
                                        value={fact.answer}
                                        placeholder="1948, in Shropshire"
                                        onChange={(event) => update(fact.key, 'answer', event.target.value)}
                                    />
                                </label>
                                <label className="wy-field">
                                    <span className="wy-field__label">Somewhere it goes (optional)</span>
                                    <input
                                        type="text"
                                        className="wy-field__input"
                                        value={fact.url || ''}
                                        placeholder="/programmes/… or https://…"
                                        onChange={(event) => update(fact.key, 'url', event.target.value)}
                                    />
                                    <span className="wy-field__note">
                                        Leave it empty and the value is plain text. A path beginning
                                        with / is somewhere on this site.
                                    </span>
                                </label>
                                <button
                                    type="button"
                                    className="wy-button wy-button--tiny wy-button--quiet"
                                    aria-label={'Remove ' + (fact.title || 'this key fact')}
                                    onClick={() => remove(fact.key)}
                                >
                                    Remove
                                </button>
                            </div>
                        )}
                    </Ordered>
                    <p className="wy-field__note">
                        Drag one, or use the arrows. A fact with no label and no value at all is
                        dropped when the page is saved, which is how you get rid of one you
                        changed your mind about.
                    </p>
                </div>
            ) : (
                /* NOT "nothing here yet" alone. A profile with no key facts
                   renders no table at all, so there is nothing on the page to
                   have hinted that this exists - which is exactly why this
                   panel is reached from the bar and not only from a region.
                   The sentence has to carry the whole idea. */
                <p className="wy-field__note">
                    This profile has no key facts, so no table is shown on it. A key fact is one
                    short label and one short answer - a date, a place, a programme - and they sit
                    together above the page&rsquo;s body.
                </p>
            )}

            {badAddress ? (
                <p className="wy-field__problem">
                    {'“' + badAddress.url + '” is not an address a link can point at, so saving '
                        + 'will be refused. Use a path beginning with / for somewhere on this '
                        + 'site, or a full address beginning http:// or https://.'}
                </p>
            ) : null}

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    onClick={add}
                >
                    Add a key fact
                </button>
            </div>
        </div>
    );
}
