// =============================================================================
// The inspector: a block's settings, beside the block.
// =============================================================================
//
// Every control in here is GENERATED from what GET /admin/api/palette says a
// block's settings are (App\Admin\Editorial\BlockTypes::fields). Nothing in
// this file knows that a picture block has a caption or that a promotions
// block can be a grid - if it did, that would be a third copy of a list the
// form screens and the payload normaliser already hold, and the failure mode
// of the three disagreeing is a field the inspector offers and the server
// silently throws away.
//
// It does not contain a block's WORDS. A prose block's text is edited in the
// page, in the one editor. Putting it here as well would be the old
// per-block editor again, in a smaller box.

import { useEffect, useRef, useState } from 'react';

function Label({ children }) {
    return <span className="wy-field__label">{children}</span>;
}

function TextControl({ field, value, onCommit }) {
    const [draft, setDraft] = useState(value || '');

    // NOT WHILE SOMEBODY IS TYPING IN IT.
    //
    // The block's settings arrive from the server - inserting one asks for
    // its rendered html, and every commit asks again - so `value` changes
    // underneath this control at moments that have nothing to do with the
    // author. The effect used to overwrite the draft whenever that happened,
    // which meant a round trip landing mid-sentence SILENTLY DELETED what had
    // been typed since it started. On a block just added, which is when a
    // round trip is most likely to be in flight, that was most of the
    // sentence. It showed up as a pull quote that was typed, accepted, and
    // then was not there - intermittently, which is the worst way for a thing
    // like this to show up.
    //
    // So the field accepts a new value from outside only when it is not
    // focused. While it is focused the author owns it, and the blur commits.
    const focused = useRef(false);
    useEffect(() => {
        if (!focused.current) {
            setDraft(value || '');
        }
    }, [value]);

    const commit = () => {
        focused.current = false;
        if (draft !== (value || '')) {
            onCommit(draft);
        }
    };
    const take = () => {
        focused.current = true;
    };

    return (
        <label className="wy-field">
            <Label>{field.label}</Label>
            {field.kind === 'multiline' ? (
                <textarea
                    className="wy-field__area"
                    value={draft}
                    onFocus={take}
                    onChange={(event) => setDraft(event.target.value)}
                    onBlur={commit}
                />
            ) : (
                <input
                    type="text"
                    className="wy-field__input"
                    value={draft}
                    onFocus={take}
                    onChange={(event) => setDraft(event.target.value)}
                    onBlur={commit}
                />
            )}
            {field.help ? <span className="wy-field__note">{field.help}</span> : null}
        </label>
    );
}

function ChoiceControl({ field, value, onCommit }) {
    return (
        <label className="wy-field">
            <Label>{field.label}</Label>
            <select
                className="wy-field__select"
                value={value || (field.options[0] && field.options[0].value) || ''}
                onChange={(event) => onCommit(event.target.value)}
            >
                {field.options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

/**
 * A picture, chosen BY LOOKING AT IT - or added here and then chosen.
 *
 * The form screens offer a select whose options read "The towpath at dawn
 * (p9000029)". That is a reference, and nobody recognises a picture by one.
 *
 * Adding one is in the same panel for the reason the panel is in the page at
 * all: an author who finds the picture is not in the library and has to go to
 * another screen, make it, come back and find their place again is an author
 * who leaves the page half finished.
 *
 * What it does NOT do is make a private copy of a picture for this page. An
 * `image` row is shared and is referenced by pid from programmes, galleries,
 * promotions and blocks; this browses the one library and adds to the one
 * library. Only the place you are standing has changed.
 */
function PictureControl({ field, value, pictures, onCommit, onUpload }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const chosen = pictures.find((picture) => picture.pid === value);

    const upload = (event) => {
        const file = event.target.files && event.target.files[0];
        event.target.value = '';
        if (!file || !onUpload) {
            return;
        }
        setBusy(true);
        setProblem('');
        onUpload(file)
            .then((picture) => {
                setBusy(false);
                if (picture && picture.pid) {
                    onCommit(picture.pid);
                    setOpen(false);
                }
            })
            .catch((error) => {
                setBusy(false);
                setProblem(error.message);
            });
    };

    return (
        <div className="wy-field">
            <Label>{field.label}</Label>
            {chosen ? (
                <img
                    className="wy-field__picture"
                    src={chosen.thumbnail}
                    alt={chosen.title}
                    width="160"
                    height="90"
                />
            ) : null}
            <p className="wy-rows__grow">
                <button type="button" className="wy-button wy-button--small" onClick={() => setOpen(!open)}>
                    {value ? 'Change' : 'Choose a picture'}
                </button>
                {value ? (
                    <button
                        type="button"
                        className="wy-button wy-button--small wy-button--quiet"
                        onClick={() => onCommit('')}
                    >Take it off</button>
                ) : null}
            </p>
            {open ? (
                <>
                    {pictures.length ? (
                        <ul className="wy-pictures">
                            {pictures.map((picture) => (
                                <li key={picture.pid}>
                                    <button
                                        type="button"
                                        title={picture.title}
                                        onClick={() => { onCommit(picture.pid); setOpen(false); }}
                                    >
                                        <img src={picture.thumbnail} alt={picture.title} />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="wy-pictures__none">
                            There are no pictures here yet. Add the first one below.
                        </p>
                    )}
                    {onUpload ? (
                        <label className="wy-field">
                            <Label>{busy ? 'Adding it\u2026' : 'Or add a new one'}</Label>
                            <input type="file" className="wy-field__input" onChange={upload}
                                disabled={busy} />
                            <span className="wy-field__note">
                                It goes into the library, so other pages can use it too. The file
                                name becomes its description; change that in All settings.
                            </span>
                        </label>
                    ) : null}
                    {problem ? <span className="wy-field__note">{problem}</span> : null}
                </>
            ) : null}
        </div>
    );
}

/**
 * A reference to something in the catalogue - a clip, a gallery.
 *
 * It is typed, and it is called what it is ("Clip"), not what the column is.
 * A chooser over every clip on the site is a database browser, and the point
 * of this surface is that there is not one; the reference is the thing an
 * editor copies out of the clip's own address.
 */
function ReferenceControl({ field, value, onCommit }) {
    const [draft, setDraft] = useState(value || '');
    useEffect(() => setDraft(value || ''), [value]);

    return (
        <label className="wy-field">
            <Label>{field.label}</Label>
            <input
                type="text"
                className="wy-field__input"
                value={draft}
                placeholder="e.g. p0170bpd"
                onChange={(event) => setDraft(event.target.value)}
                onBlur={() => draft !== (value || '') && onCommit(draft)}
            />
            <span className="wy-field__note">
                The reference from the end of its address on this site.
            </span>
        </label>
    );
}

/** A repeating list of records: links, questions, featured items, clips. */
function ListControl({ field, value, pictures, onCommit, onUpload }) {
    const rows = Array.isArray(value) ? value : [];

    const change = (index, column, next) => {
        const copy = rows.map((row) => Object.assign({}, row));
        copy[index] = Object.assign({}, copy[index], { [column]: next });
        onCommit(copy);
    };

    const add = () => {
        const blank = {};
        field.columns.forEach((column) => { blank[column.name] = ''; });
        onCommit(rows.concat([blank]));
    };

    const remove = (index) => onCommit(rows.filter((row, i) => i !== index));

    const move = (index, by) => {
        const target = index + by;
        if (target < 0 || target >= rows.length) {
            return;
        }
        const copy = rows.slice();
        const [moved] = copy.splice(index, 1);
        copy.splice(target, 0, moved);
        onCommit(copy);
    };

    return (
        <div className="wy-field">
            <Label>{field.label}</Label>
            {rows.map((row, index) => (
                <div key={index} className="wy-listrow">
                    {field.columns.map((column) => (
                        column.kind === 'picture' ? (
                            <PictureControl
                                key={column.name}
                                field={column}
                                value={row[column.name] || ''}
                                pictures={pictures}
                                onUpload={onUpload}
                                onCommit={(next) => change(index, column.name, next)}
                            />
                        ) : (
                            <TextControl
                                key={column.name}
                                field={column}
                                value={row[column.name] || ''}
                                onCommit={(next) => change(index, column.name, next)}
                            />
                        )
                    ))}
                    <p>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => move(index, -1)} disabled={index === 0}>Up</button>
                        <button type="button" className="wy-button wy-button--small wy-button--quiet"
                            onClick={() => move(index, 1)} disabled={index === rows.length - 1}>Down</button>
                        <button type="button" className="wy-button wy-button--small"
                            onClick={() => remove(index)}>Take it out</button>
                    </p>
                </div>
            ))}
            <button type="button" className="wy-button wy-button--small" onClick={add}>
                Add one
            </button>
            {field.help ? <span className="wy-field__note">{field.help}</span> : null}
        </div>
    );
}

/** A plain list of single values, one per line - table headings, galleries. */
function StringsControl({ field, value, onCommit }) {
    const asText = (Array.isArray(value) ? value : []).join('\n');
    const [draft, setDraft] = useState(asText);
    useEffect(() => setDraft(asText), [asText]);

    return (
        <label className="wy-field">
            <Label>{field.label}</Label>
            <textarea
                className="wy-field__area"
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onBlur={() => onCommit(draft.split('\n').map((line) => line.trim()).filter(Boolean))}
            />
            <span className="wy-field__note">{field.help || 'One per line.'}</span>
        </label>
    );
}

/** A table's rows: a grid of cells, one row per line, cells split by a pipe. */
function GridControl({ field, value, onCommit }) {
    const asText = (Array.isArray(value) ? value : [])
        .map((row) => (Array.isArray(row) ? row.join(' | ') : ''))
        .join('\n');
    const [draft, setDraft] = useState(asText);
    useEffect(() => setDraft(asText), [asText]);

    return (
        <label className="wy-field">
            <Label>{field.label}</Label>
            <textarea
                className="wy-field__area"
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onBlur={() => onCommit(
                    draft.split('\n')
                        .map((line) => line.split('|').map((cell) => cell.trim()))
                        .filter((row) => row.join('') !== '')
                )}
            />
            <span className="wy-field__note">
                One row per line, cells separated by a pipe. It pastes straight out of a
                spreadsheet.
            </span>
        </label>
    );
}

function Control(props) {
    switch (props.field.kind) {
        case 'choice':
            return <ChoiceControl {...props} />;
        case 'picture':
            return <PictureControl {...props} />;
        case 'clip':
            return <ReferenceControl {...props} />;
        case 'list':
            return <ListControl {...props} />;
        case 'strings':
            return <StringsControl {...props} />;
        case 'grid':
            return <GridControl {...props} />;
        default:
            return <TextControl {...props} />;
    }
}

export default function Inspector({ selected, palette, pictures, isArticle, onSet, onMove, onColumn, onDelete, onUpload, carriesFields, splitWarning, onSplit }) {
    if (selected === null) {
        return (
            <div className="wy-inspector">
                <div className="wy-inspector__head"><h2>Nothing chosen</h2></div>
                <p className="wy-inspector__hint">
                    Click a paragraph to type in it, or a picture, table or list to change its
                    settings. Everything on this page is the page: what you see is what a reader
                    will get.
                </p>
            </div>
        );
    }

    const described = palette.find((entry) => entry.type === selected.blockType);
    const payload = selected.node.attrs.payload || {};

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>{described ? described.label : selected.blockType}</h2>
                <span className="wy-bar__spacer" />
                <button type="button" className="wy-button wy-button--small" onClick={onDelete}>
                    Take it out
                </button>
            </div>

            {described && described.blurb ? (
                <p className="wy-palette__blurb">{described.blurb}</p>
            ) : null}

            <p>
                <button type="button" className="wy-button wy-button--small wy-button--quiet"
                    onClick={() => onMove(-1)}>Move up</button>
                <button type="button" className="wy-button wy-button--small wy-button--quiet"
                    onClick={() => onMove(1)}>Move down</button>
            </p>

            {isArticle ? (
                <p>
                    <button type="button" className="wy-button wy-button--small wy-button--quiet"
                        onClick={() => onColumn('primary')}>Main column</button>
                    <button type="button" className="wy-button wy-button--small wy-button--quiet"
                        onClick={() => onColumn('secondary')}>Side column</button>
                </p>
            ) : null}

            {selected.blockType === 'prose' ? (
                <p className="wy-inspector__hint">
                    The words are edited in the page. Enter makes a paragraph; Enter again on an
                    empty one starts a new block; Backspace at the start of a block merges it into
                    the one above. A picture or a pull quote is a block of its own - add one from
                    the bar.
                </p>
            ) : null}

            {/*
                A Text block from before a picture and a quote were blocks of
                their own. It is offered as a thing to DO rather than done on
                loading, because it changes what the page looks like and the
                sentence below says how.
            */}
            {selected.blockType === 'prose' && carriesFields ? (
                <div className="wy-field">
                    <Label>This text block is carrying a picture or a quote</Label>
                    <span className="wy-field__note">{splitWarning}</span>
                    <p>
                        <button type="button" className="wy-button wy-button--small" onClick={onSplit}>
                            Make them blocks of their own
                        </button>
                    </p>
                </div>
            ) : null}

            {(described ? described.fields || [] : []).map((field) => (
                <Control
                    key={field.name}
                    field={field}
                    value={payload[field.name]}
                    pictures={pictures}
                    onUpload={onUpload}
                    onCommit={(next) => onSet({ [field.name]: next })}
                />
            ))}
        </div>
    );
}
