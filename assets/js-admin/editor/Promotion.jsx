// =============================================================================
// A featured item's settings - the inspector half of "it is just a block".
// =============================================================================
//
// The user's framing, which is the whole point of this panel:
//
//     "to the user, adding a promotion should just look like placing any
//      other block, a special kind of block with a link and an image, that's
//      it, though the same internally."
//
// and then, settling the architecture:
//
//     "the promotion entity on programme pages will be separate but edited in
//      the wysiwyg programme root editor."
//
// So there is NO shared persistence adapter between the `Promotion` entity
// and the `Promotions` content block, and no common interface forced between
// them. In an article, a promotions block is still an `admin_document_block`
// row going through the document save. On a programme page, this writes a
// real `promotion` row through its own endpoint. Two code paths.
//
// THE CONSISTENCY JOB IS IN HERE, not in the architecture. Same fields, same
// order, same wording, same card - so that the author cannot tell, and does
// not need to be able to tell, which of the two they are looking at. That is
// why this file is wordy about labels and says "featured item" everywhere
// rather than "promotion": "promotion" is the table's name.
//
// A NOTE ON WHAT IS NOT HERE: the headline and the description. Those are
// edited IN THE CARD, where they are shown, by fields.js - they are already
// `contenteditable` because `promotion.html.twig` marks them with
// `edit_field()`. Putting them here as well would be the old per-block
// editor again, in a smaller box, and the editor would then have two places
// to change one value.

import { useEffect, useState } from 'react';
import Picker from './Picker.jsx';

/**
 * The fields a featured item has, in the order they are asked about.
 *
 * Deliberately short. A `promotion` row has nineteen columns; this offers
 * five, and the rest - the dates, `promoted_for`, the medium and long
 * synopses - stay on the form screen at /admin/promotions/{id}, which is
 * reached by "All settings". The rule the WYSIWYG wave recorded is that a
 * thing belongs in the page editor if somebody would only ever reach for it
 * while working on a page; a start date eleven months out is not that.
 */
export default function Promotion({
    api,
    card,
    programme,
    onStatus,
    onChanged,
    onClose,
}) {
    const [draft, setDraft] = useState(card);
    const [busy, setBusy] = useState(false);

    useEffect(() => setDraft(card), [card && card.pid]);

    if (!draft) {
        return null;
    }

    const write = (patch, say) => {
        setBusy(true);
        api.promotion(Object.assign({ action: 'update', promotion: draft.pid }, patch))
            .then((answer) => {
                setBusy(false);
                setDraft(answer.promotion || draft);
                onStatus(say || 'Saved.');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const remove = () => {
        // No confirm dialog: a featured item is one row, the author is
        // looking at it, and the action is named. A dialog for every
        // destructive action trains people to dismiss dialogs.
        setBusy(true);
        api.promotion({ action: 'delete', promotion: draft.pid })
            .then((answer) => {
                setBusy(false);
                onStatus('Removed. It is off the page now.');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const target = draft.target
        ? { title: draft.targetTitle, path: draft.targetType, id: draft.target }
        : null;
    const picture = draft.picture
        ? { title: draft.pictureTitle, path: '', id: draft.picture, thumbnail: draft.pictureThumbnail }
        : null;

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Featured item</h2>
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
                Its headline and description are edited on the card itself, where they are
                shown. This is everything else.
            </p>

            {/* WHERE IT GOES. Search-first, never a list: this is the
                `promotionOf` target and there are as many valid answers as
                there are programmes. */}
            <Picker
                api={api}
                for="promotion-target"
                label="Where it goes"
                help="A programme on this site. Its own picture is used for the card unless you choose one below."
                value={target}
                onChoose={(result) => write(
                    { target: result.id, picture: null },
                    'It points at ' + result.title + ' now.',
                )}
            />

            {/* THE PICTURE. The same embedded chooser the block editor uses,
                browsing the same one `image` library - an image row is shared
                and referenced by pid from programmes, galleries, promotions
                and blocks, so this is not a private copy for this card. */}
            <Picker
                api={api}
                for="picture"
                label="Picture"
                help="Leave it unset to use the picture belonging to whatever it points at."
                value={picture}
                thumbnails
                onChoose={(result) => write(
                    { picture: result.id, target: null },
                    'Picture set.',
                )}
                onClear={draft.picture ? () => write({ picture: null, target: draft.target }) : null}
            />

            {draft.picture ? (
                <label className="wy-field">
                    <span className="wy-field__label">Link</span>
                    <input
                        type="text"
                        className="wy-field__input"
                        defaultValue={draft.uri}
                        onBlur={(event) => {
                            if (event.target.value !== draft.uri) {
                                write({ uri: event.target.value }, 'Link saved.');
                            }
                        }}
                    />
                    <span className="wy-field__note">
                        A card showing a picture rather than a programme needs somewhere to go.
                    </span>
                </label>
            ) : null}

            <label className="wy-field wy-field--check">
                <input
                    type="checkbox"
                    checked={draft.cascades}
                    onChange={(event) => write(
                        { cascades: event.target.checked },
                        event.target.checked
                            ? 'It will show on everything beneath this programme too.'
                            : 'It will show on this page only.',
                    )}
                />
                <span className="wy-field__label">Also show on everything beneath this</span>
                <span className="wy-field__note">
                    Set on a brand, this appears on every series, episode and clip under it -
                    which is how a &ldquo;listen to the whole series&rdquo; card is done once
                    rather than per episode.
                </span>
            </label>

            <label className="wy-field wy-field--check">
                <input
                    type="checkbox"
                    checked={draft.isActive}
                    onChange={(event) => write(
                        { isActive: event.target.checked },
                        event.target.checked ? 'Showing.' : 'Hidden, but not deleted.',
                    )}
                />
                <span className="wy-field__label">Showing</span>
                <span className="wy-field__note">
                    Off takes it off the page without deleting it or losing its dates.
                </span>
            </label>

            {/* The weighting is SHOWN rather than typed, because the arrows on
                the card are how it is changed and two ways to set one number
                is one way too many. It is shown at all because it is a real
                stored field and an author who has used the form screen will
                look for it. */}
            <p className="wy-field__note">
                Order on the page is its weighting, which is {draft.weighting}. Lower comes
                first. Use the arrows on the card to change it.
            </p>

            <div className="wy-inspector__foot">
                <a
                    className="wy-button wy-button--small wy-button--quiet"
                    href={'/admin/promotions'}
                >
                    All settings
                </a>
                <button
                    type="button"
                    className="wy-button wy-button--small"
                    disabled={busy}
                    onClick={remove}
                >
                    Remove from this page
                </button>
            </div>
        </div>
    );
}

/**
 * Adding one: the same panel, before the row exists.
 *
 * Deliberately only TWO questions - where it goes, and optionally a headline -
 * because the point of "it is just placing a block" is that placing it is one
 * action. Everything else is edited afterwards, on the card, which is where
 * the author is already looking.
 *
 * A headline left blank borrows the target's own title, so the common case is
 * one search and a click.
 */
export function AddPromotion({ api, programme, onStatus, onCreated, onClose }) {
    const [target, setTarget] = useState(null);
    const [picture, setPicture] = useState(null);
    const [title, setTitle] = useState('');
    const [uri, setUri] = useState('');
    const [busy, setBusy] = useState(false);

    const create = () => {
        if (!target && !picture) {
            onStatus('Choose where it goes first.', true);

            return;
        }
        setBusy(true);
        api.promotion({
            action: 'create',
            context: programme.id,
            target: target ? target.id : null,
            picture: picture ? picture.id : null,
            title,
            uri: target ? '' : uri,
        })
            .then((answer) => {
                setBusy(false);
                onStatus('Added. This is the card a visitor sees.');
                onCreated(answer);
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Add a featured item</h2>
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
                A card with a headline, a picture and somewhere it goes. It appears on
                {' '}
                <strong>{programme.title}</strong>
                {' '}
                and you can edit its words on the card afterwards.
            </p>

            <Picker
                api={api}
                for="promotion-target"
                label="Where it goes"
                help="A programme on this site. Its own picture is used for the card."
                value={target}
                onChoose={(result) => {
                    setTarget(result);
                    setPicture(null);
                }}
                onClear={target ? () => setTarget(null) : null}
            />

            <Picker
                api={api}
                for="picture"
                label="Or a picture"
                help="For featuring something that is not in the catalogue. You will be asked for a link."
                value={picture}
                thumbnails
                onChoose={(result) => {
                    setPicture(result);
                    setTarget(null);
                }}
                onClear={picture ? () => setPicture(null) : null}
            />

            <label className="wy-field">
                <span className="wy-field__label">Headline</span>
                <input
                    type="text"
                    className="wy-field__input"
                    value={title}
                    placeholder={target ? target.title : ''}
                    onChange={(event) => setTitle(event.target.value)}
                />
                <span className="wy-field__note">
                    {target
                        ? 'Leave it blank to use the programme’s own title.'
                        : 'A picture has no title of its own, so a card showing one needs a headline.'}
                </span>
            </label>

            {/* ASKED HERE, because the panel's own help says it will be - and
                a card made from a picture goes nowhere until somebody sets
                it. It used to be a field on the card afterwards only, so
                placing one that links somewhere was three actions in two
                places. A programme target brings its own address, which is
                why this appears only for a picture. */}
            {!target ? (
                <label className="wy-field">
                    <span className="wy-field__label">Where it goes</span>
                    <input
                        type="text"
                        className="wy-field__input"
                        value={uri}
                        placeholder="https://"
                        onChange={(event) => setUri(event.target.value)}
                    />
                    <span className="wy-field__note">
                        Anywhere: a page on this site, or an address somewhere else. It can be
                        changed on the card afterwards.
                    </span>
                </label>
            ) : null}

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    disabled={busy || (!target && !picture)}
                    onClick={create}
                >
                    Add it
                </button>
            </div>
        </div>
    );
}
