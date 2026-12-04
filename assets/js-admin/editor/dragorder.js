// =============================================================================
// DRAGGING ONE THING PAST ANOTHER.
// =============================================================================
//
// The arrows came first because they are the smaller thing that works, and
// they are STILL HERE: a list you can only reorder by dragging cannot be
// reordered with a keyboard at all, and this application has an author sitting
// at it all afternoon. So dragging is added beside them, not instead of them -
// the task asked for "real drag-and-drop instead of the up/down arrows" and
// taking the arrows away would have been a regression in the one dimension
// nobody notices until somebody cannot work.
//
// HTML5 drag-and-drop, with no library: `draggable`, `dragstart`, `dragover`,
// `drop`. The alternative is pointer events plus a transform-based ghost,
// which is five hundred lines, needs touch handling of its own, and is what a
// library would be for. The native API's weaknesses - no touch support, an
// ugly drag image - are real, and the arrows are the answer to both.
//
// WHAT IT KNOWS AND DOES NOT KNOW. It computes an ORDER OF KEYS and hands it
// over. It does not move any DOM, does not animate, and does not know what a
// promotion or a credit is: the page's own cards are moved by the server
// re-rendering the page (because the card is the visitor's card, drawn by the
// real template), and a panel's list is moved by React re-rendering it. A
// helper that reordered the DOM itself would be a third place that has an
// opinion about the order, after the server and the component.
//
// The drop indicator is a CLASS, `wy-drop-before` / `wy-drop-after`, so what
// it looks like is in the stylesheet with everything else.

const BEFORE = 'wy-drop-before';
const AFTER = 'wy-drop-after';
const DRAGGING = 'wy-dragging';

/** Which half of an element the pointer is in. */
function isAfterMiddle(element, event) {
    const box = element.getBoundingClientRect();

    // Vertical lists everywhere here - a panel's rows, a column of cards - so
    // the midpoint that matters is the horizontal one.
    return (event.clientY - box.top) > (box.height / 2);
}

function clearMarks(elements) {
    elements.forEach((element) => element.classList.remove(BEFORE, AFTER));
}

/**
 * Make a set of sibling elements reorderable by dragging.
 *
 * @param {Element[]} elements   in their current order
 * @param {Function}  keyOf      element -> the key the server knows it by
 * @param {Function}  onOrder    (keys in the new order) -> void
 * @param {Element}   [handleOf] element -> what starts the drag, or the
 *                               element itself. A card whose title is
 *                               `contenteditable` must NOT be draggable
 *                               whole, or selecting a word drags the card.
 * @return {Function} detach
 */
export function orderable(elements, keyOf, onOrder, handleOf) {
    const listeners = [];
    let dragged = null;

    const on = (element, type, handler) => {
        element.addEventListener(type, handler);
        listeners.push([element, type, handler]);
    };

    elements.forEach((element) => {
        const handle = handleOf ? handleOf(element) : element;
        if (!handle) {
            return;
        }

        handle.setAttribute('draggable', 'true');

        on(handle, 'dragstart', (event) => {
            dragged = element;
            element.classList.add(DRAGGING);
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                // Firefox will not start a drag at all without some data on
                // the transfer. The key is what is carried, so a drop outside
                // this list cannot be mistaken for something meaningful.
                try {
                    event.dataTransfer.setData('text/plain', String(keyOf(element)));
                } catch (error) {
                    // Some browsers refuse this outside a user gesture; the
                    // drag still works from `dragged` above.
                }
            }
        });

        on(handle, 'dragend', () => {
            element.classList.remove(DRAGGING);
            clearMarks(elements);
            dragged = null;
        });

        on(element, 'dragover', (event) => {
            if (!dragged || dragged === element) {
                return;
            }
            event.preventDefault();
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
            clearMarks(elements);
            element.classList.add(isAfterMiddle(element, event) ? AFTER : BEFORE);
        });

        on(element, 'dragleave', () => element.classList.remove(BEFORE, AFTER));

        on(element, 'drop', (event) => {
            if (!dragged || dragged === element) {
                return;
            }
            event.preventDefault();
            const after = isAfterMiddle(element, event);
            clearMarks(elements);

            // ONE implementation of "where does it land", shared with the
            // React lists below and tested in node, because the off-by-one
            // when the thing being moved started above the thing it was
            // dropped on is the bug that makes dragging down by one do
            // nothing at all.
            const next = reordered(elements.map(keyOf), keyOf(dragged), keyOf(element), after);

            dragged.classList.remove(DRAGGING);
            dragged = null;
            onOrder(next);
        });
    });

    return () => {
        listeners.forEach(([element, type, handler]) =>
            element.removeEventListener(type, handler));
        clearMarks(elements);
    };
}

/**
 * The same computation, for a React list that re-renders rather than being
 * dragged around the DOM.
 *
 * Exported separately and tested in node, because this is the part that is
 * actually easy to get wrong and has nothing to do with the DOM.
 *
 * @param {Array} keys  the current order
 * @param {*} moving    the key being dragged
 * @param {*} target    the key it was dropped on
 * @param {boolean} after whether it was dropped on the target's lower half
 * @return {Array} the new order
 */
export function reordered(keys, moving, target, after) {
    const from = keys.indexOf(moving);
    const onto = keys.indexOf(target);
    if (from < 0 || onto < 0 || moving === target) {
        return keys.slice();
    }

    const next = keys.slice();
    next.splice(from, 1);
    const at = next.indexOf(target);

    next.splice(after ? at + 1 : at, 0, moving);

    return next;
}
