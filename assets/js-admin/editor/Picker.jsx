// =============================================================================
// The picker: where a relationship is chosen, it SEARCHES; it never lists.
// =============================================================================
//
// Section 2 of docs/admin-editing-design.md, and the problem that started the
// whole wave: adding an episode meant choosing a parent from an unsearchable
// <select> of every container in the catalogue. That does not scale past a toy
// catalogue - but the dropdown was a symptom, not the bug. The bug was asking
// a person to find one row in a list the computer could have searched.
//
// Four things, all four of which are needed for it to be usable:
//
//   TYPE-AHEAD over title AND pid, server-side and capped. An author with a
//   pid in a spreadsheet and an author who remembers half a name are the same
//   person on different days.
//
//   HIERARCHY, not a bare title. "Series 2" is not an answer when the
//   catalogue has twelve of them. Every result shows its path - "Bramble
//   Hill > Series 2" - which is why `path` is computed server-side in one
//   query rather than assembled here.
//
//   SCOPED to valid targets, decided by the SERVER from the job name. This
//   component cannot choose its own scope, so it cannot offer an invalid one:
//   `for="parent"` excludes the thing itself and its whole subtree and no
//   amount of typing here gets around it. Cycle safety is not a thing the UI
//   is trusted with.
//
//   RECENTLY USED FIRST, because authors work inside one programme for an
//   afternoon. Kept per browser in localStorage and sent as `recent`; the
//   server floats those to the top of whatever matched. It is a convenience
//   and nothing depends on it, which is why localStorage is the right place
//   for it and a database column is not.
//
// It is a LISTBOX, with the keyboard: up, down, Enter, Escape. A picker you
// have to reach for the mouse to use is slower than the dropdown it replaced.

import { useEffect, useMemo, useRef, useState } from 'react';

const RECENT_KEY = 'wy-recent-';
const RECENT_MAX = 8;

/**
 * What has recently been chosen for this job, newest first.
 *
 * Every read and write is wrapped: localStorage throws in a private window
 * and comes back empty with site data cleared, and a picker that cannot
 * remember is a picker that works slightly less well - not a broken one.
 */
function readRecent(forWhat) {
    try {
        const raw = window.localStorage.getItem(RECENT_KEY + forWhat);
        const parsed = raw ? JSON.parse(raw) : [];

        return Array.isArray(parsed) ? parsed.filter((id) => Number.isFinite(Number(id))) : [];
    } catch (error) {
        return [];
    }
}

function rememberRecent(forWhat, id) {
    try {
        const kept = [Number(id)].concat(readRecent(forWhat).filter((one) => Number(one) !== Number(id)));
        window.localStorage.setItem(RECENT_KEY + forWhat, JSON.stringify(kept.slice(0, RECENT_MAX)));
    } catch (error) {
        // Nothing depends on it.
    }
}

/**
 * @param {{
 *   api: Object, for: string, label: string, help: string,
 *   value: Object|null, extra: Object,
 *   onChoose: Function, onClear: Function|null,
 *   thumbnails: boolean, emptyLabel: string, onUploaded: Function
 * }} props
 *   A PICTURE picker can also upload one: a file chosen here goes into the
 *   picture library (titled from its filename, by the server) and is chosen,
 *   in one step. `onUploaded(picture)` runs first, for a caller that has to
 *   learn about a new choice before it can accept it (an admin form's
 *   select, whose options are the server's allow-list).
 *   `emptyLabel` says what NO choice means, where it means something
 *   ("Automatic: the newest published article") rather than nothing.
 */
export default function Picker({
    api,
    for: forWhat,
    label,
    help,
    value,
    extra,
    onChoose,
    onClear,
    thumbnails,
    emptyLabel,
    onUploaded,
}) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [note, setNote] = useState('');
    const [problem, setProblem] = useState('');
    const [busy, setBusy] = useState(false);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);

    const inputRef = useRef(null);
    const sequence = useRef(0);
    const timer = useRef(null);

    const recent = useMemo(() => readRecent(forWhat), [forWhat]);

    // Debounced, and every answer carries the sequence number of the request
    // that asked for it - so a slow answer to "bra" cannot overwrite a fast
    // answer to "bramble" and leave the list disagreeing with the box.
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const mine = ++sequence.current;
        setBusy(true);
        if (timer.current) {
            window.clearTimeout(timer.current);
        }

        timer.current = window.setTimeout(() => {
            api.search(forWhat, query, Object.assign({ recent: recent.join(',') }, extra || {}))
                .then((answer) => {
                    if (mine !== sequence.current) {
                        return;
                    }
                    setResults(answer.results || []);
                    setNote(answer.note || '');
                    setProblem('');
                    setBusy(false);
                    setActive(0);
                })
                .catch((error) => {
                    if (mine !== sequence.current) {
                        return;
                    }
                    setResults([]);
                    setProblem(error.message);
                    setBusy(false);
                });
        }, 160);

        return () => {
            if (timer.current) {
                window.clearTimeout(timer.current);
            }
        };
    }, [query, open, forWhat]);

    const canUpload = forWhat === 'picture' && api && typeof api.addPicture === 'function';
    const [uploading, setUploading] = useState(false);
    const upload = (event) => {
        const file = event.target.files && event.target.files[0];
        event.target.value = '';
        if (!file) {
            return;
        }
        setUploading(true);
        setProblem('');
        // No title: the server names the picture after its file.
        api.addPicture(file, '')
            .then((answer) => {
                setUploading(false);
                const picture = answer && answer.picture;
                if (!picture) {
                    return;
                }
                if (onUploaded) {
                    onUploaded(picture);
                }
                choose(picture);
            })
            .catch((error) => {
                setUploading(false);
                setProblem(error.message);
            });
    };
    const uploadButton = canUpload ? (
        <label className={'wy-button wy-button--small wy-button--quiet' + (uploading ? ' wy-is-busy' : '')}>
            {uploading ? 'Uploading\u2026' : 'Upload\u2026'}
            <input type="file" accept="image/*" hidden disabled={uploading} onChange={upload} />
        </label>
    ) : null;

    const choose = (result) => {
        rememberRecent(forWhat, result.id);
        setOpen(false);
        setQuery('');
        onChoose(result);
    };

    const onKeyDown = (event) => {
        if (event.key === 'Escape') {
            setOpen(false);
            event.preventDefault();

            return;
        }
        if (event.key === 'ArrowDown') {
            setActive((current) => Math.min(current + 1, Math.max(results.length - 1, 0)));
            event.preventDefault();

            return;
        }
        if (event.key === 'ArrowUp') {
            setActive((current) => Math.max(current - 1, 0));
            event.preventDefault();

            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            if (results[active]) {
                choose(results[active]);
            }
        }
    };

    return (
        <div className="wy-field wy-picker">
            <span className="wy-field__label">{label}</span>

            {value ? (
                <div className="wy-picker__chosen">
                    {thumbnails && value.thumbnail ? (
                        <img className="wy-picker__thumb" src={value.thumbnail} alt="" />
                    ) : null}
                    <span className="wy-picker__chosen-text">
                        <strong>{value.title}</strong>
                        {value.path ? <span className="wy-picker__path">{value.path}</span> : null}
                    </span>
                    <button
                        type="button"
                        className="wy-button wy-button--tiny wy-button--quiet"
                        onClick={() => {
                            setOpen(true);
                            window.setTimeout(() => inputRef.current && inputRef.current.focus(), 0);
                        }}
                    >
                        Change
                    </button>
                    {uploadButton}
                    {onClear ? (
                        <button
                            type="button"
                            className="wy-button wy-button--tiny wy-button--quiet"
                            onClick={() => onClear()}
                        >
                            Clear
                        </button>
                    ) : null}
                </div>
            ) : (
                <div className="wy-picker__chosen">
                    {emptyLabel ? (
                        <span className="wy-picker__chosen-text wy-picker__empty">{emptyLabel}</span>
                    ) : null}
                    <button
                        type="button"
                        className="wy-button wy-button--small"
                        onClick={() => {
                            setOpen(true);
                            window.setTimeout(() => inputRef.current && inputRef.current.focus(), 0);
                        }}
                    >
                        Choose&hellip;
                    </button>
                    {uploadButton}
                </div>
            )}

            {open ? (
                <div className="wy-picker__panel">
                    <input
                        ref={inputRef}
                        type="search"
                        className="wy-field__input"
                        value={query}
                        placeholder="Type a name or a reference"
                        aria-label={label + ' - search'}
                        role="combobox"
                        aria-expanded="true"
                        aria-autocomplete="list"
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={onKeyDown}
                    />

                    {problem ? <p className="wy-field__problem">{problem}</p> : null}

                    <ul className="wy-picker__results" role="listbox">
                        {results.map((result, index) => (
                            <li
                                key={String(result.id) + ':' + result.pid}
                                role="option"
                                aria-selected={index === active}
                                className={index === active
                                    ? 'wy-picker__result wy-picker__result--active'
                                    : 'wy-picker__result'}
                            >
                                <button
                                    type="button"
                                    className="wy-picker__choose"
                                    onMouseEnter={() => setActive(index)}
                                    onClick={() => choose(result)}
                                >
                                    {thumbnails && result.thumbnail ? (
                                        <img className="wy-picker__thumb" src={result.thumbnail} alt="" />
                                    ) : null}
                                    <span className="wy-picker__result-text">
                                        <span className="wy-picker__title">
                                            {result.title}
                                            {result.embargoed ? (
                                                <span className="wy-picker__flag">not published</span>
                                            ) : null}
                                        </span>
                                        {/* The hierarchy, and then the
                                            reference. Two series called
                                            "Series 2" are otherwise
                                            indistinguishable, which is the
                                            whole reason this is not a list of
                                            titles. */}
                                        {result.path ? (
                                            <span className="wy-picker__path">{result.path}</span>
                                        ) : null}
                                        <span className="wy-picker__meta">
                                            {result.typeLabel ? result.typeLabel + ' ' : ''}
                                            {result.pid}
                                        </span>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>

                    {!busy && results.length === 0 && !problem ? (
                        <p className="wy-field__note">
                            {query
                                ? 'Nothing matches that. Try fewer letters, or the reference.'
                                : 'Start typing.'}
                        </p>
                    ) : null}

                    {/* Said when the answer was capped, so nobody concludes
                        the thing they want is not in the catalogue. */}
                    {note ? <p className="wy-field__note">{note}</p> : null}

                    <button
                        type="button"
                        className="wy-button wy-button--tiny wy-button--quiet"
                        onClick={() => setOpen(false)}
                    >
                        Cancel
                    </button>
                </div>
            ) : null}

            {help ? <span className="wy-field__note">{help}</span> : null}
        </div>
    );
}
