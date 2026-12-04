// =============================================================================
// The navigation, edited as the strip it is.
// =============================================================================
//
// The automatic navigation stays the default: App\Branding
// \BrandingPlaceholderResolver asks the catalogue which sections a programme
// has and offers one item for each. This panel is the layer over it - rename,
// hide, reorder, add - and it says so, because a configuration screen that
// looks like the whole truth about a navigation when it is an override of it
// is the kind of thing that gets somebody's nav items deleted.
//
// It cannot turn a section ON. Whether a programme has episodes is a fact
// about the catalogue, not a decision, and a navigation item pointing at an
// empty section would 404.

import { useEffect, useState } from 'react';

export default function Nav({ api, programmePid, programmeTitle, onStatus, onClose }) {
    const [sections, setSections] = useState([]);
    const [items, setItems] = useState([]);
    const [loaded, setLoaded] = useState(false);

    // WHICH PROGRAMME'S STRIP IS BEING EDITED.
    //
    // It defaults to the programme the page belongs to, and it has to: a
    // panel that silently wrote to every programme is how a link belonging to
    // one programme ended up in the navigation of all of them. "Every
    // programme" is still available and is now a thing somebody chooses,
    // with a sentence saying what it means.
    const [scope, setScope] = useState(programmePid || 'everywhere');

    useEffect(() => {
        api.navRead(scope === 'everywhere' ? '' : scope)
            .then((answer) => {
                setSections(answer.sections || []);
                setItems((answer.items || []).filter(
                    (item) => scope === 'everywhere' || item.scope === scope
                ));
                setLoaded(true);
            })
            .catch((error) => onStatus(error.message, true));
    }, [scope]);

    const change = (index, patch) => {
        const copy = items.map((item, i) => (i === index ? Object.assign({}, item, patch) : item));
        setItems(copy);
    };

    const move = (index, by) => {
        const target = index + by;
        if (target < 0 || target >= items.length) {
            return;
        }
        const copy = items.slice();
        const [moved] = copy.splice(index, 1);
        copy.splice(target, 0, moved);
        setItems(copy);
    };

    const addOverride = (section) => setItems(items.concat([{
        section, label: '', url: '', visible: true, scope,
    }]));

    const addCustom = () => setItems(items.concat([{
        section: null, label: '', url: '', visible: true, scope,
    }]));

    const save = () => {
        api.navWrite(scope === 'everywhere' ? 'everywhere' : scope, items.map((item, index) => ({
            section: item.section,
            label: item.label,
            url: item.url,
            visible: item.visible,
            position: index,
        })))
            .then((answer) => {
                setItems((answer.items || []).filter(
                    (item) => scope === 'everywhere' || item.scope === scope
                ));
                onStatus(scope === 'everywhere'
                    ? 'Saved for every programme. Reload the page to see the strip change.'
                    : 'Saved for this programme. Reload the page to see the strip change.');
            })
            .catch((error) => onStatus(error.message, true));
    };

    const sectionLabel = (key) => {
        const found = sections.find((entry) => entry.section === key);

        return found ? found.label : key;
    };

    const used = items.filter((item) => item.section).map((item) => item.section);

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Navigation</h2>
                <span className="wy-bar__spacer" />
                <button type="button" className="wy-button wy-button--small wy-button--quiet"
                    onClick={onClose}>Close</button>
            </div>

            <p className="wy-inspector__hint">
                The strip under the programme's name builds itself from what the programme
                actually has, with Home always first. Anything added here changes that: it
                renames, hides, reorders, or adds a link of your own. Nothing listed here is
                needed for the navigation to work.
            </p>

            <label className="wy-field">
                <span className="wy-field__label">These changes apply to</span>
                <select
                    className="wy-field__select"
                    value={scope}
                    onChange={(event) => { setLoaded(false); setScope(event.target.value); }}
                >
                    {programmePid ? (
                        <option value={programmePid}>{programmeTitle || 'This programme'} only</option>
                    ) : null}
                    <option value="everywhere">Every programme on the site</option>
                </select>
                <span className="wy-field__note">
                    {scope === 'everywhere'
                        ? 'A link added here will appear on every programme. Choose the programme '
                          + 'instead unless that is what you want.'
                        : 'Only this programme. Every other one keeps the navigation it builds '
                          + 'for itself.'}
                </span>
            </label>

            {!loaded ? <p className="wy-inspector__hint">Reading it&hellip;</p> : null}

            <ul className="wy-rows">
                {items.map((item, index) => (
                    <li key={index}>
                        <span className="wy-rows__grow">
                            <input
                                type="text"
                                className="wy-field__input"
                                value={item.label}
                                placeholder={item.section ? sectionLabel(item.section) : 'What it is called'}
                                onChange={(event) => change(index, { label: event.target.value })}
                            />
                            {item.section === null ? (
                                <input
                                    type="text"
                                    className="wy-field__input"
                                    value={item.url}
                                    placeholder="/programmes/… or https://…"
                                    onChange={(event) => change(index, { url: event.target.value })}
                                />
                            ) : (
                                <span className="wy-field__note">
                                    {sectionLabel(item.section)} - shown only when there is
                                    something in it
                                </span>
                            )}
                        </span>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => move(index, -1)} disabled={index === 0}>Up</button>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => move(index, 1)}
                            disabled={index === items.length - 1}>Down</button>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => change(index, { visible: !item.visible })}>
                            {item.visible ? 'Hide' : 'Show'}
                        </button>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={() => setItems(items.filter((row, i) => i !== index))}>
                            Forget
                        </button>
                    </li>
                ))}
            </ul>

            <p className="wy-field__label">Take over one of the automatic items</p>
            <ul className="wy-palette">
                {sections.filter((entry) => used.indexOf(entry.section) === -1).map((entry) => (
                    <li key={entry.section}>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={() => addOverride(entry.section)}>{entry.label}</button>
                    </li>
                ))}
            </ul>

            <p>
                <button type="button" className="wy-button wy-button--small" onClick={addCustom}>
                    Add a link of your own
                </button>
            </p>

            <p>
                <button type="button" className="wy-button wy-button--primary" onClick={save}>
                    Save the navigation
                </button>
            </p>
        </div>
    );
}
