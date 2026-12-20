// =============================================================================
// A programme's own episodes: add, reorder, open. And a run of them at once.
// =============================================================================
//
// Two things this panel has to be honest about, both from
// docs/admin-editing-design.md.
//
// SECTION 1 - THE PARENT IS WHERE YOU STAND. There is no parent field here,
// and there is deliberately no picker for one either: "an episode does not
// have a parent field. It belongs to a programme because somebody added it to
// that programme." The parent is the programme whose page is open. The panel
// says whose page that is, in words, because that is the only confirmation
// anybody needs and it is the thing that would otherwise be a dropdown.
//
// SECTION 8 - THE LIST IS DERIVED. "A programme's episode list comes from its
// children; it is not a layout the author arranges. 'Add an episode' does not
// add a row to a list - it creates an episode that then appears there. Say
// so, or reordering feels arbitrary." So the panel says so, and it names
// `position` as the stored field that dragging changes rather than letting
// the order look free.
//
// SECTION 9 - RAPID ENTRY. "A series of twelve episodes must not be twelve
// full form journeys." The box stays open and focused after each one, the
// position is never typed, and the panel counts what has been added so the
// author can see they are getting somewhere.

import { useEffect, useRef, useState } from 'react';
import Ordered from './Ordered.jsx';

// `items` and not `children`: in a React component `children` is the prop JSX
// nesting writes to, so a component that takes a list under that name is one
// stray nested element away from a confusing bug.
export default function Children({
    api,
    programme,
    items,
    onStatus,
    onChanged,
    onClose,
}) {
    const [title, setTitle] = useState('');
    const [type, setType] = useState('');
    const [busy, setBusy] = useState(false);
    const [added, setAdded] = useState([]);
    const [picture, setPicture] = useState(null);
    const inputRef = useRef(null);
    const pictureRef = useRef(null);

    const accepts = (programme && programme.accepts) || {};
    const types = Object.keys(accepts);

    useEffect(() => {
        if (types.length && !type) {
            // Episode if it is on offer, because it almost always is what is
            // wanted; otherwise whatever this parent can hold.
            setType(accepts.episode ? 'episode' : types[0]);
        }
    }, [programme && programme.id]);

    if (types.length === 0) {
        return (
            <div className="wy-inspector">
                <div className="wy-inspector__head">
                    <h2>Episodes</h2>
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
                    {/* An episode, a clip and a gallery contain nothing, and
                        saying which thing you are standing on is more use
                        than a disabled button. */}
                    {'A ' + ((programme && programme.typeLabel) || 'programme').toLowerCase()
                        + ' does not contain episodes. Open the brand or the series it belongs '
                        + 'to and add one there.'}
                </p>
            </div>
        );
    }

    const create = (keepGoing) => {
        const clean = title.trim();
        if (!clean) {
            onStatus('Give it a title first.', true);

            return;
        }

        setBusy(true);
        // The picture first, if there is one: the new item is created with
        // it, so it is never briefly without.
        const uploaded = picture
            ? api.addPicture(picture, clean)
            : Promise.resolve(null);
        uploaded
            .then((upload) => api.child({
                action: 'create',
                parent: programme.id,
                type,
                title: clean,
                picture: upload && upload.picture && upload.picture.pid ? upload.picture.pid : '',
            }))
            .then((answer) => {
                setBusy(false);
                setTitle('');
                setPicture(null);
                if (pictureRef.current) {
                    pictureRef.current.value = '';
                }
                setAdded((current) => current.concat([answer.child]));
                onStatus(
                    answer.child.title + ' added at position ' + answer.child.position + '.',
                );
                if (keepGoing) {
                    // Stay exactly here, focused, ready for the next one.
                    // That is the whole of "rapid entry".
                    if (inputRef.current) {
                        inputRef.current.focus();
                    }
                    if (onChanged) {
                        onChanged(answer, false);
                    }
                } else if (onChanged) {
                    onChanged(answer, true);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const reorder = (order) => {
        api.child({ action: 'reorder', parent: programme.id, order })
            .then((answer) => {
                onStatus('Reordered. Position is a stored field, so this is what a visitor sees.');
                if (onChanged) {
                    onChanged(answer, true);
                }
            })
            .catch((error) => onStatus(error.message, true));
    };

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Episodes</h2>
                <span className="wy-bar__spacer" />
                <button
                    type="button"
                    className="wy-button wy-button--small wy-button--quiet"
                    onClick={onClose}
                >
                    Close
                </button>
            </div>

            {/* The parent, stated. This is what replaces the dropdown of
                every container in the catalogue that started this wave. */}
            <p className="wy-inspector__hint">
                Adding to
                {' '}
                <strong>{programme.title}</strong>
                {'. '}
                This list is that programme&rsquo;s own episodes rather than an arrangement of
                them &mdash; adding one creates an episode, which then appears here.
            </p>

            {types.length > 1 ? (
                <label className="wy-field">
                    <span className="wy-field__label">What to add</span>
                    <select
                        className="wy-field__select"
                        value={type}
                        onChange={(event) => setType(event.target.value)}
                    >
                        {types.map((one) => (
                            <option key={one} value={one}>{accepts[one]}</option>
                        ))}
                    </select>
                </label>
            ) : null}

            <label className="wy-field">
                <span className="wy-field__label">Title</span>
                <input
                    ref={inputRef}
                    type="text"
                    className="wy-field__input"
                    value={title}
                    disabled={busy}
                    onChange={(event) => setTitle(event.target.value)}
                    onKeyDown={(event) => {
                        // Enter adds it and stays. That is the keystroke a
                        // run of twelve episodes is typed with.
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            create(true);
                        }
                    }}
                />
                <span className="wy-field__note">
                    Its position is the next one along, and its channel is inherited. Nothing
                    else is asked for &mdash; open it afterwards to add a version, a broadcast
                    or a file.
                </span>
            </label>

            <label className="wy-field">
                <span className="wy-field__label">Picture (optional)</span>
                <input
                    ref={pictureRef}
                    type="file"
                    accept="image/*"
                    className="wy-field__input"
                    disabled={busy}
                    onChange={(event) => setPicture(
                        event.target.files && event.target.files[0] ? event.target.files[0] : null,
                    )}
                />
                <span className="wy-field__note">
                    Added to the picture library too. Leave it out and a clip gets a still from its
                    file when one is attached.
                </span>
            </label>

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    disabled={busy}
                    onClick={() => create(true)}
                >
                    Add and keep going
                </button>
                <button
                    type="button"
                    className="wy-button wy-button--small"
                    disabled={busy}
                    onClick={() => create(false)}
                >
                    Add and show me
                </button>
            </div>

            {added.length ? (
                <div className="wy-list">
                    <p className="wy-field__label">
                        {'Added in this sitting: ' + added.length}
                    </p>
                    <ul className="wy-list__items">
                        {added.map((child) => (
                            <li key={child.pid} className="wy-list__item">
                                <a href={child.editUrl}>{child.title}</a>
                                <span className="wy-list__meta">
                                    {'position ' + child.position}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}

            {items && items.length ? (
                <div className="wy-list">
                    <p className="wy-field__label">What is in it now</p>
                    <Ordered
                        items={items}
                        keyOf={(child) => child.pid}
                        label={(child) => child.title}
                        busy={false}
                        onOrder={reorder}
                    >
                        {(child) => (
                            <>
                                <span className="wy-rows__grow">
                                    <a href={child.editUrl}>{child.title}</a>
                                </span>
                                <span className="wy-list__meta">
                                    {child.typeLabel}
                                    {child.position === null ? '' : ' - position ' + child.position}
                                </span>
                            </>
                        )}
                    </Ordered>
                    <p className="wy-field__note">
                        Drag one, or use the arrows. Either rewrites its position &mdash; the
                        stored field, not an arrangement of a list. A gallery or a collection
                        among these has no position to write in this version and is skipped,
                        and the answer says how many actually moved.
                    </p>
                </div>
            ) : null}
        </div>
    );
}
