// =============================================================================
// WHAT IS INSIDE A GALLERY, A COLLECTION OR A SEASON - which is NOT what is
// under it.
// =============================================================================
//
// MEMBERSHIP IS NOT PARENTAGE, and this is the panel that distinction exists
// for. A gallery's pictures and a collection's programmes are `membership`
// rows - `member_image_id` or `member_core_entity_id`, one nullable column
// each - and that is what ImageRepository::findByGroup() and
// CoreEntityRepository::findByCoreEntityMembership() read. A gallery whose
// pictures were added as CHILDREN appears in the programme navigation, has a
// page, and the page is empty: the worst of the available outcomes, and the
// reason the form screen for this existed before the panel did.
//
// A GALLERY TAKES PICTURES AND A COLLECTION TAKES PROGRAMMES, and this
// component is told which by the server (`membersAre`) rather than deciding:
// the picker job is `picture` or `member`, both scoped server-side, so the
// client cannot offer a programme to a gallery. Same reasoning as everywhere
// else a scope is chosen - the client can ask the wrong question and still
// not get a wrong answer.
//
// POSITION is a real column here too, and unlike a core entity's it has a
// setter for every member - `Membership::setPosition()` exists whatever is
// inside, so a reorder moves the whole list rather than skipping the rows the
// vendor package has no setter for. That asymmetry is worth knowing about:
// see `reorderChildren` in CatalogueApiController for the other case.

import { useState } from 'react';
import Ordered from './Ordered.jsx';
import Picker from './Picker.jsx';

export default function Members({
    api,
    programme,
    members,
    onStatus,
    onChanged,
    onClose,
}) {
    const [chosen, setChosen] = useState(null);
    const [busy, setBusy] = useState(false);

    const items = members || [];
    const takesPictures = programme.membersAre === 'picture';
    const noun = takesPictures ? 'picture' : 'programme';
    // WHAT THIS GROUP IS CALLED, from the server rather than guessed. A
    // collection and a season both take programmes by membership and both
    // render templates/find_by_pid/group.html.twig, so the panel is one panel
    // - but "the page shows an empty collection" is the wrong sentence on a
    // season. `typeLabel` is the catalogue's own word for the row's type
    // (CatalogueQueries::ENTITY_TYPES), lower-cased here because it is used
    // mid-sentence.
    const groupNoun = (programme.typeLabel || 'collection').toLowerCase();

    /**
     * CHOOSING IS PUTTING IT IN. There used to be a "Put it in" button after
     * the picker, and it asked nothing: the panel's only question is which
     * one, and the answer to "are you sure" is on the row that appears -
     * every member has a "take it out" beside it, and taking something out of
     * a group moves and deletes nothing. So the confirmation was a step that
     * bought an author nothing and cost them one on every single member.
     */
    const add = (result) => {
        const target = result || chosen;
        if (!target) {
            onStatus('Choose a ' + noun + ' first.', true);

            return;
        }

        setBusy(true);
        api.member({ action: 'create', group: programme.id, member: target.id })
            .then((answer) => {
                setBusy(false);
                setChosen(null);
                onStatus('Added. Reloading to show you the page as it is now…');
                if (onChanged) {
                    onChanged(answer);
                }
            })
            .catch((error) => {
                setBusy(false);
                onStatus(error.message, true);
            });
    };

    const remove = (member) => {
        setBusy(true);
        api.member({ action: 'delete', membership: member.id })
            .then((answer) => {
                setBusy(false);
                onStatus('Taken out. Nothing was deleted - only its place in here.');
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
        api.member({ action: 'reorder', group: programme.id, order })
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
                <h2>{takesPictures ? 'Pictures in here' : 'What is in here'}</h2>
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
                {'Adding to '}
                <strong>{programme.title}</strong>
                {'. '}
                {takesPictures
                    ? 'A gallery holds pictures, and this is the list the gallery page shows. '
                    : 'A ' + groupNoun + ' is an editorial grouping, so anything in the '
                      + 'catalogue can go in it - a whole brand as happily as one episode. '}
                This is membership rather than where a thing lives: taking something out of here
                does not move or delete it.
            </p>

            <Picker
                api={api}
                for={takesPictures ? 'picture' : 'member'}
                label={takesPictures ? 'Picture' : 'Programme'}
                help="Searched by title or by reference."
                value={chosen}
                extra={takesPictures ? {} : { exclude: programme.id }}
                onChoose={(result) => {
                    setChosen(result);
                    add(result);
                }}
                onClear={() => setChosen(null)}
                thumbnails={takesPictures}
            />

            {items.length ? (
                <div className="wy-list">
                    <p className="wy-field__label">{'In here now: ' + items.length}</p>
                    <Ordered
                        items={items}
                        keyOf={(member) => member.id}
                        label={(member) => member.title}
                        busy={busy}
                        onOrder={reorder}
                    >
                        {(member) => (
                            <>
                                {member.thumbnail ? (
                                    <img className="wy-picker__thumb" src={member.thumbnail} alt="" />
                                ) : null}
                                <span className="wy-rows__grow">
                                    {member.editUrl
                                        ? <a href={member.editUrl}>{member.title}</a>
                                        : member.title}
                                </span>
                                <span className="wy-list__meta">{member.typeLabel}</span>
                                <button
                                    type="button"
                                    className="wy-button wy-button--tiny wy-button--quiet"
                                    aria-label={'Take ' + member.title + ' out of here'}
                                    disabled={busy}
                                    onClick={() => remove(member)}
                                >
                                    Take out
                                </button>
                            </>
                        )}
                    </Ordered>
                    <p className="wy-field__note">
                        Drag one, or use the arrows. Either rewrites its position, which is the
                        stored field the page orders these by.
                    </p>
                </div>
            ) : (
                <p className="wy-field__note">
                    {'There is nothing in here yet, so the page shows an empty '
                        + (takesPictures ? 'gallery' : groupNoun) + '.'}
                </p>
            )}
        </div>
    );
}
