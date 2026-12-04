// =============================================================================
// WHERE THIS BELONGS: the one place a parent IS a field.
// =============================================================================
//
// Section 1 of docs/admin-editing-design.md says an episode does not have a
// parent field - "it belongs to a programme because somebody added it to that
// programme" - and that is about CREATION, which the Children panel keeps:
// the parent there is the page you are standing on, and there is no picker.
//
// MOVING something is the other case the same document names, under "where a
// picker is unavoidable, it searches; it never lists". The thing being chosen
// is by definition not the page in front of you, so there is nothing for
// context to imply. This panel is that picker and nothing else.
//
// WHAT IT SAYS BEFORE IT DOES ANYTHING. Re-parenting is the most consequential
// single write in this application: it rewrites ancestry and tleo_id for the
// whole subtree, recounts every aggregate on both the old and the new
// parent's ancestors, and changes the branding, the navigation strip and the
// episode list the thing appears in. So the panel says so, in words, and
// shows where it sits now - and the server refuses a cycle and a wrong type
// whatever the panel offered, because a search deciding what to offer is a
// convenience and the write is where safety has to be.

import { useState } from 'react';
import Picker from './Picker.jsx';

export default function Move({
    api,
    programme,
    onStatus,
    onChanged,
    onClose,
}) {
    const [chosen, setChosen] = useState(null);
    const [busy, setBusy] = useState(false);

    const where = (programme.crumbs || []).map((one) => one.title).join(' › ');

    const commit = (parent) => {
        setBusy(true);
        api.reparent({ programme: programme.id, parent: parent })
            .then((answer) => {
                setBusy(false);
                if (!answer.moved) {
                    onStatus('It is already there, so nothing was changed.');

                    return;
                }
                onStatus('Moved. Reloading - the branding, the navigation and the list it is '
                    + 'in all come from where it sits.');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Where this belongs</h2>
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
                <strong>{programme.title}</strong>
                {' sits in '}
                {where || 'nothing - it is top level'}
                {'. '}
                Moving it moves everything underneath it with it, and recounts every total on
                both the old and the new parent. Its own address does not change.
            </p>

            <Picker
                api={api}
                for="parent"
                label="Move it into"
                help="Searched by title or by reference. Nothing inside this one is offered, because that would be a loop."
                value={chosen}
                // The SERVER excludes this programme and its whole subtree
                // from the answers - the same `ancestry NOT LIKE` exclusion
                // the form screen's options have always used. Cycle safety is
                // not a thing this component is trusted with; it only says
                // which thing is being moved.
                extra={{ exclude: programme.id }}
                onChoose={setChosen}
                onClear={() => setChosen(null)}
                thumbnails={false}
            />

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    disabled={busy || !chosen}
                    onClick={() => chosen && commit(chosen.id)}
                >
                    {chosen ? 'Move it into ' + chosen.title : 'Choose somewhere first'}
                </button>
                {programme.parent ? (
                    <button
                        type="button"
                        className="wy-button wy-button--small wy-button--quiet"
                        disabled={busy}
                        onClick={() => commit(null)}
                    >
                        Take it out of the tree
                    </button>
                ) : null}
            </div>

            {programme.parent ? (
                <p className="wy-field__note">
                    Taking it out makes it top level, which for a brand is normal and for an
                    episode means it has its own page and appears in no programme&rsquo;s list.
                </p>
            ) : null}
        </div>
    );
}
