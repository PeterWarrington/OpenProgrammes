// =============================================================================
// AN ORDERED LIST IN AN ADMIN FORM - shelves, navigation, footer links.
// =============================================================================
//
// Mounted on a `[data-admin-list]` element that App\Admin\Form\Field::
// orderedList() renders next to a hidden input. The hidden input is what the
// form posts: every change here rewrites it as JSON, and the server validates
// that JSON (App\Admin\Controller\SettingsController), so nothing here is the
// rule - it is how the rule is made pleasant to follow.
//
// Rows are dragged or arrowed into order by the same Ordered component the
// page editor's panels use.
//
// Three kinds, told apart by `config.kind`:
//
//   shelves     {mode, pids}: "automatic" (every top-level collection, in
//               their own order - shown as a preview) or "chosen" (exactly
//               the collections added here, in this order).
//   navigation  [{builtin, label, visible} | {label, url, visible}]: the
//               built-in pages, which can be renamed and hidden but not
//               removed, and an editor's own links.
//   links       [{label, url}]: the footer's links.
//   sections    [{key, visible}]: the front page's sections, a fixed set
//               (config.names) that can be reordered and hidden.

import { useEffect, useRef, useState } from 'react';
import Ordered from '../editor/Ordered.jsx';

let nextKey = 1;
const keyed = (item) => Object.assign({ key: 'k' + (nextKey++) }, item);
const unkeyed = (item) => {
    const copy = Object.assign({}, item);
    delete copy.key;

    return copy;
};

function useHiddenInput(input, value) {
    useEffect(() => {
        input.value = JSON.stringify(value);
    }, [input, value]);
}

function reorder(items, keys) {
    const byKey = {};
    items.forEach((item) => { byKey[item.key] = item; });

    return keys.map((key) => byKey[key]).filter(Boolean);
}

// -----------------------------------------------------------------------------

function Shelves({ input, config, initial }) {
    const collections = config.collections || [];
    const byPid = {};
    collections.forEach((c) => { byPid[c.pid] = c; });

    const [mode, setMode] = useState(initial.mode === 'chosen' ? 'chosen' : 'automatic');
    const [items, setItems] = useState(() => (initial.pids || [])
        .filter((pid) => byPid[pid])
        .map((pid) => keyed({ pid })));
    const [adding, setAdding] = useState('');

    useHiddenInput(input, { mode, pids: items.map((item) => item.pid) });

    const chosen = new Set(items.map((item) => item.pid));
    const available = collections.filter((c) => !chosen.has(c.pid));
    const automatic = (config.automaticPids || []).map((pid) => byPid[pid]).filter(Boolean);

    const startChoosing = () => {
        // Start from what is showing now, so switching changes nothing until
        // something is moved, added or taken away.
        if (items.length === 0) {
            setItems(automatic.map((c) => keyed({ pid: c.pid })));
        }
        setMode('chosen');
    };

    return (
        <div>
            <div className="ad-list__modes" role="radiogroup">
                <label className="ad-check">
                    <input type="radio" checked={mode === 'automatic'} onChange={() => setMode('automatic')} />
                    <span>Automatic: a shelf for every top-level collection, in their own order, including new ones</span>
                </label>
                <label className="ad-check">
                    <input type="radio" checked={mode === 'chosen'} onChange={startChoosing} />
                    <span>Choose the shelves and their order</span>
                </label>
            </div>

            {mode === 'automatic' ? (
                <p className="ad-list__preview">
                    {automatic.length
                        ? 'Showing now: ' + automatic.map((c) => c.title).join(', ') + '.'
                        : 'There are no top-level collections with anything in them yet.'}
                </p>
            ) : (
                <>
                    {items.length ? (
                        <Ordered
                            items={items}
                            keyOf={(item) => item.key}
                            label={(item) => (byPid[item.pid] || {}).title || item.pid}
                            onOrder={(keys) => setItems(reorder(items, keys))}
                        >
                            {(item) => (
                                <>
                                    <span className="ad-list__name">
                                        {(byPid[item.pid] || {}).title}
                                        <span className="ad-list__detail">{(byPid[item.pid] || {}).detail}</span>
                                    </span>
                                    <button
                                        type="button"
                                        className="wy-button wy-button--tiny wy-button--quiet"
                                        onClick={() => setItems(items.filter((one) => one.key !== item.key))}
                                    >
                                        Remove
                                    </button>
                                </>
                            )}
                        </Ordered>
                    ) : (
                        <p className="ad-list__empty">No shelves: the front page will show none.</p>
                    )}
                    {available.length ? (
                        <div className="ad-list__add">
                            <select className="ad-select" value={adding} onChange={(e) => setAdding(e.target.value)}>
                                <option value="">Add a collection&hellip;</option>
                                {available.map((c) => (
                                    <option key={c.pid} value={c.pid}>
                                        {c.title}{c.detail ? ' (' + c.detail + ')' : ''}
                                    </option>
                                ))}
                            </select>
                            <button
                                type="button"
                                className="ad-button"
                                disabled={!adding}
                                onClick={() => {
                                    setItems(items.concat([keyed({ pid: adding })]));
                                    setAdding('');
                                }}
                            >
                                Add
                            </button>
                        </div>
                    ) : null}
                </>
            )}
        </div>
    );
}

// -----------------------------------------------------------------------------

function Links({ input, config, initial, withBuiltins }) {
    const builtins = config.builtins || {};
    const [items, setItems] = useState(() => (Array.isArray(initial) ? initial : []).map(keyed));
    const focusKey = useRef(null);

    useHiddenInput(input, items.map(unkeyed).map((item) => (withBuiltins
        ? item
        : { label: item.label || '', url: item.url || '' })));

    const update = (key, change) => setItems(items.map(
        (item) => (item.key === key ? Object.assign({}, item, change) : item),
    ));

    const add = () => {
        const item = keyed(withBuiltins ? { label: '', url: '', visible: true } : { label: '', url: '' });
        focusKey.current = item.key;
        setItems(items.concat([item]));
    };

    return (
        <div>
            {items.length ? (
                <Ordered
                    items={items}
                    keyOf={(item) => item.key}
                    label={(item) => item.label || builtins[item.builtin] || 'link'}
                    onOrder={(keys) => setItems(reorder(items, keys))}
                >
                    {(item) => {
                        const isBuiltin = Boolean(item.builtin);

                        return (
                            <>
                                {isBuiltin ? (
                                    <span className="ad-list__name">
                                        {builtins[item.builtin] || item.builtin}
                                        <span className="ad-list__detail">Built-in page</span>
                                    </span>
                                ) : null}
                                <input
                                    className="ad-input ad-list__input"
                                    aria-label="Label"
                                    placeholder={isBuiltin ? 'Label: ' + (builtins[item.builtin] || '') : 'Label'}
                                    maxLength={64}
                                    value={item.label || ''}
                                    ref={(el) => {
                                        if (el && focusKey.current === item.key) {
                                            focusKey.current = null;
                                            el.focus();
                                        }
                                    }}
                                    onChange={(e) => update(item.key, { label: e.target.value })}
                                />
                                {isBuiltin ? null : (
                                    <input
                                        className="ad-input ad-list__input"
                                        aria-label="Address"
                                        placeholder="/programmes/… or https://…"
                                        maxLength={255}
                                        value={item.url || ''}
                                        onChange={(e) => update(item.key, { url: e.target.value })}
                                    />
                                )}
                                {withBuiltins ? (
                                    <label className="ad-list__check">
                                        <input
                                            type="checkbox"
                                            checked={item.visible !== false}
                                            onChange={(e) => update(item.key, { visible: e.target.checked })}
                                        />
                                        Show
                                    </label>
                                ) : null}
                                {isBuiltin ? null : (
                                    <button
                                        type="button"
                                        className="wy-button wy-button--tiny wy-button--quiet"
                                        onClick={() => setItems(items.filter((one) => one.key !== item.key))}
                                    >
                                        Remove
                                    </button>
                                )}
                            </>
                        );
                    }}
                </Ordered>
            ) : (
                <p className="ad-list__empty">None yet.</p>
            )}
            <div className="ad-list__add">
                <button type="button" className="ad-button" onClick={add}>Add a link</button>
            </div>
        </div>
    );
}

// -----------------------------------------------------------------------------

function Sections({ input, config, initial }) {
    const names = config.names || {};
    const [items, setItems] = useState(() => (Array.isArray(initial) ? initial : [])
        .filter((item) => names[item.key])
        .map((item) => ({ key: item.key, visible: item.visible !== false })));

    useHiddenInput(input, items);

    return (
        <Ordered
            items={items}
            keyOf={(item) => item.key}
            label={(item) => names[item.key]}
            onOrder={(keys) => setItems(reorder(items, keys))}
        >
            {(item) => (
                <>
                    <span className="ad-list__name">{names[item.key]}</span>
                    <label className="ad-list__check">
                        <input
                            type="checkbox"
                            checked={item.visible}
                            onChange={(e) => setItems(items.map((one) => (one.key === item.key
                                ? { key: one.key, visible: e.target.checked }
                                : one)))}
                        />
                        Show
                    </label>
                </>
            )}
        </Ordered>
    );
}

// -----------------------------------------------------------------------------

export default function ListField({ input, config }) {
    let initial;
    try {
        initial = JSON.parse(input.value || 'null');
    } catch (error) {
        initial = null;
    }

    switch (config.kind) {
        case 'shelves':
            return <Shelves input={input} config={config} initial={initial || {}} />;
        case 'sections':
            return <Sections input={input} config={config} initial={initial || []} />;
        case 'navigation':
            return <Links input={input} config={config} initial={initial || []} withBuiltins />;
        case 'links':
        default:
            return <Links input={input} config={config} initial={initial || []} withBuiltins={false} />;
    }
}
