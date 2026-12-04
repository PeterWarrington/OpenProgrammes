// =============================================================================
// CREDITS: who was in it, what they were credited as, and in what order.
// =============================================================================
//
// A contribution is three fields and one option: a CONTRIBUTOR, a CREDIT ROLE,
// a POSITION, and a character name for a dramatis-personae credit. The panel
// is those, and nothing else, because that is the whole of the row.
//
// THE PERSON IS A PICKER AND THE ROLE IS A SELECT, and the difference is the
// whole argument of this wave. A catalogue has as many people in it as
// programmes, so the person is searched - the same Picker.jsx, the same
// `for=person` endpoint, the same hierarchy line showing the real name under
// a presentation name. The roles are a CLOSED SHARED VOCABULARY of a few
// dozen words in `credit_role`, so they are a list: a catalogue with
// "Presenter", "presenter" and "Pres." in it is a catalogue whose credits
// cannot be grouped, which is why the role is not editable here and not
// free text anywhere.
//
// Somebody who is not in the catalogue is added on the People screen, and the
// panel says so rather than offering to create them - two spellings of one
// name is two people, and the editor is the wrong place to find that out.
//
// POSITION is the stored field behind moving a credit, exactly as it is for
// an episode, and the panel says so for the same reason: a list whose order
// looks free but is a column reads as arbitrary.

import { useState } from 'react';
import Ordered from './Ordered.jsx';
import Picker from './Picker.jsx';

export default function Credits({
    api,
    programme,
    credits,
    roles,
    onStatus,
    onChanged,
    onClose,
}) {
    const [person, setPerson] = useState(null);
    const [role, setRole] = useState('');
    const [character, setCharacter] = useState('');
    const [busy, setBusy] = useState(false);

    const roleEntries = Object.entries(roles || {});
    const items = credits || [];

    const add = () => {
        if (!person) {
            onStatus('Choose who is being credited first.', true);

            return;
        }
        if (!role && roleEntries.length) {
            onStatus('Choose what they are credited as.', true);

            return;
        }

        setBusy(true);
        api.credit({
            action: 'create',
            programme: programme.id,
            contributor: person.id,
            role: role || (roleEntries[0] && roleEntries[0][0]),
            character: character.trim(),
        })
            .then((answer) => {
                setBusy(false);
                setPerson(null);
                setCharacter('');
                onStatus('Credited. Reloading to show you the page as it is now…');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const remove = (credit) => {
        setBusy(true);
        api.credit({ action: 'delete', credit: credit.id })
            .then((answer) => {
                setBusy(false);
                onStatus('Credit removed.');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const reorder = (order) => {
        api.credit({ action: 'reorder', programme: programme.id, order })
            .then((answer) => {
                onStatus('Reordered. Position is a stored field, so this is what a visitor sees.');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => onStatus(error.message, true));
    };

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Credits</h2>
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
                Crediting on
                {' '}
                <strong>{programme.title}</strong>
                {'. '}
                Somebody who is not in the catalogue is added under People first &mdash; a credit
                cannot invent a person, because two spellings of one name is two people.
            </p>

            <Picker
                api={api}
                for="person"
                label="Who"
                help="Searched by name or by reference."
                value={person}
                extra={{}}
                onChoose={setPerson}
                onClear={() => setPerson(null)}
                thumbnails={false}
            />

            <label className="wy-field">
                <span className="wy-field__label">Credited as</span>
                <select
                    className="wy-field__select"
                    value={role}
                    onChange={(event) => setRole(event.target.value)}
                >
                    <option value="">- choose -</option>
                    {roleEntries.map(([id, name]) => (
                        <option key={id} value={id}>{name}</option>
                    ))}
                </select>
                <span className="wy-field__note">
                    From the shared vocabulary in the catalogue, and not editable here &mdash;
                    otherwise &ldquo;Presenter&rdquo; and &ldquo;presenter&rdquo; become two
                    different jobs.
                </span>
            </label>

            <label className="wy-field">
                <span className="wy-field__label">Character</span>
                <input
                    type="text"
                    className="wy-field__input"
                    value={character}
                    disabled={busy}
                    onChange={(event) => setCharacter(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            add();
                        }
                    }}
                />
                <span className="wy-field__note">
                    For a drama credit. Leave it blank for a presenter or a producer.
                </span>
            </label>

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    disabled={busy}
                    onClick={add}
                >
                    Add this credit
                </button>
            </div>

            {items.length ? (
                <div className="wy-list">
                    <p className="wy-field__label">
                        {'Credited now: ' + items.length}
                    </p>
                    <Ordered
                        items={items}
                        keyOf={(credit) => credit.id}
                        label={(credit) => credit.person}
                        busy={busy}
                        onOrder={reorder}
                    >
                        {(credit) => (
                            <>
                                <span className="wy-rows__grow">{credit.person}</span>
                                <span className="wy-list__meta">
                                    {credit.role}
                                    {credit.character ? ' as ' + credit.character : ''}
                                </span>
                                <button
                                    type="button"
                                    className="wy-button wy-button--tiny wy-button--quiet"
                                    aria-label={'Remove the credit for ' + credit.person}
                                    disabled={busy}
                                    onClick={() => remove(credit)}
                                >
                                    Remove
                                </button>
                            </>
                        )}
                    </Ordered>
                    <p className="wy-field__note">
                        Drag one, or use the arrows. Either rewrites its position, which is
                        the stored field the page orders credits by.
                    </p>
                </div>
            ) : (
                <p className="wy-field__note">Nobody is credited on this yet.</p>
            )}
        </div>
    );
}
