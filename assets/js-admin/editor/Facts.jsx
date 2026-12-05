// =============================================================================
// THE PROGRAMME'S DESCRIPTION AND ITS PICTURE.
// =============================================================================
//
// Section 4 of docs/admin-editing-design.md: "availability panel - synopsis,
// image picker". The two things a programme page shows about itself that are
// neither a list nor a card, and until now neither of them could be changed
// from the page.
//
// ---------------------------------------------------------------------------
// WHY THIS IS A PANEL AND NOT AN INLINE FIELD
// ---------------------------------------------------------------------------
//
// Everything else that is plain text on a programme page is edited where it
// is (fields.js), and the description on a brand page with no map is too. But
// where there IS a map, the synopsis is rendered by
// App\DsShared\Utilities\Synopsis with a length limit, and over that limit it
// renders the SHORT synopsis and the long one TOGETHER behind a "Show more"
// toggle, labels and all. The text on the page is then two texts and some
// furniture, and making it `contenteditable` would save the furniture as the
// description.
//
// So the stored value is read from the server
// (/admin/api/catalogue/programme/{id}, which exists for exactly this - the
// values BEHIND the page) and written back whole.
//
// ---------------------------------------------------------------------------
// THE PICTURE IS THE SAME PICKER AS EVERYWHERE ELSE
// ---------------------------------------------------------------------------
//
// `for="picture"` - the one the featured-item inspector and the block editor
// use, which browses the shared `image` library and uploads into it in the
// same panel. An `image` row is referenced by programmes, galleries,
// promotions and blocks alike, so choosing one here is not a private copy for
// this page.
//
// Changing it RELOADS, because the server says `reload: true` and it is
// right: the picture appears several times on a programme page at several
// sizes, chosen by the real templates, and patching one of them in place
// would leave the others showing the old one. The second-renderer rule again.

import { useState } from 'react';
import Picker from './Picker.jsx';

export default function Facts({ api, programme, onStatus, onClose }) {
    const [description, setDescription] = useState(programme.description || '');
    const [busy, setBusy] = useState(false);

    const subject = 'programme:' + programme.id;
    const saved = programme.description || '';
    const dirty = description !== saved;

    // The shape Picker wants for a value it is already holding: see the same
    // mapping in Promotion.jsx. `path` is the hierarchy line a catalogue
    // result carries and a picture has none.
    const picture = programme.picture
        ? {
            id: programme.picture.id,
            title: programme.picture.title,
            path: '',
            thumbnail: programme.picture.thumbnail,
        }
        : null;

    const write = (field, value, said) => {
        setBusy(true);

        return api.saveField({ subject, field, value })
            .then((answer) => {
                setBusy(false);
                if (answer && answer.reload) {
                    onStatus(said + ' Reloading - the picture is drawn at several sizes by the '
                        + 'page itself.');
                    window.location.reload();

                    return answer;
                }
                onStatus(said);

                return answer;
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    return (
        <div className="wy-inspector">
            <div className="wy-inspector__head">
                <h2>Description and picture</h2>
                <span className="wy-bar__spacer" />
                <button
                    type="button"
                    className="wy-button wy-button--small wy-button--quiet"
                    onClick={onClose}
                >
                    Close
                </button>
            </div>

            <label className="wy-field">
                <span className="wy-field__label">Description</span>
                <textarea
                    className="wy-field__input"
                    rows={8}
                    value={description}
                    onChange={(event) => setDescription(event.target.value)}
                />
                <span className="wy-field__note">
                    The full description, shown on this programme&rsquo;s own page. Long ones are
                    shown shortened with a &ldquo;Show more&rdquo; link, which is why this is
                    edited here rather than on the page itself.
                </span>
            </label>

            <div className="wy-inspector__foot">
                <button
                    type="button"
                    className="wy-button wy-button--primary wy-button--small"
                    disabled={busy || !dirty}
                    onClick={() => write('longSynopsis', description, 'Description saved.')}
                >
                    {dirty ? 'Save the description' : 'Saved'}
                </button>
                {dirty ? (
                    <button
                        type="button"
                        className="wy-button wy-button--small wy-button--quiet"
                        disabled={busy}
                        onClick={() => setDescription(saved)}
                    >
                        Put it back
                    </button>
                ) : null}
            </div>

            <Picker
                api={api}
                for="picture"
                label="Picture"
                help="Browsed and uploaded in the same panel. It is the shared picture library, so choosing one here does not take it away from anything else using it."
                value={picture}
                thumbnails
                onChoose={(result) => write('image', String(result.id), 'Picture set.')}
                onClear={programme.picture
                    ? () => write('image', '', 'Picture removed.')
                    : null}
            />

            {/* NO PICTURE OF ITS OWN IS NOT THE SAME AS NO PICTURE. A blank
                image inherits the parent's, and that is what a reader sees -
                so saying "none" without saying this reads as a fault. */}
            {!programme.picture ? (
                <p className="wy-field__note">
                    {programme.inheritsPicture
                        ? 'This has no picture of its own, so the one on the page is the one it '
                          + 'inherits from the programme above it. Choosing one here overrides that.'
                        : 'This has no picture, so the page shows the site default. '
                          + 'Choosing one here is what a listing, a card and a podcast app show.'}
                </p>
            ) : null}
        </div>
    );
}
