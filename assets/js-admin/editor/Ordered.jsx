// =============================================================================
// A LIST IN A PANEL THAT CAN BE DRAGGED INTO ORDER - and arrowed into it too.
// =============================================================================
//
// The three panels that hold an ordered list - a programme's episodes, its
// credits, and what is inside a gallery or a collection - had the same
// twenty-five lines of up/down buttons each, computing the same reorder three
// times. This is that once, with dragging added.
//
// BOTH, not one. Dragging is what a person reaches for; the arrows are what
// works with a keyboard, with a screen reader, and on a touch screen that
// HTML5 drag-and-drop does not support at all. A list that can only be
// dragged is a list some people cannot reorder, and "real drag-and-drop
// instead of the up/down arrows" would have been a regression in exactly that
// dimension. So the arrows stay and the drop target is the same row.
//
// It does not know what it is listing. It is handed keys, a renderer for a
// row, and one callback that takes a whole new order - which is the shape
// every one of the three write endpoints already takes, because the server
// rewrites the positions of the whole list rather than being told "this one
// moved by one".
//
// The order it reports is computed by `reordered()` in dragorder.js, which is
// the same function the page's own cards use and is tested in node
// (tests/js/form-picker.test.js) - because the off-by-one when the row being
// moved started above the row it was dropped on is the bug that makes
// dragging down by one appear to do nothing.

import { useState } from 'react';
import { reordered } from './dragorder.js';

/**
 * @param {{
 *   items: Array, keyOf: Function, onOrder: Function, label: Function,
 *   busy: boolean, children: Function
 * }} props
 *   `children` is called with (item, index) and renders the row's content.
 */
export default function Ordered({ items, keyOf, onOrder, label, busy, children }) {
    const [dragging, setDragging] = useState(null);
    const [over, setOver] = useState(null);

    const keys = items.map(keyOf);

    const move = (item, by) => {
        const at = keys.indexOf(keyOf(item));
        const to = at + by;
        if (at < 0 || to < 0 || to >= keys.length) {
            return;
        }
        const next = keys.slice();
        next.splice(to, 0, next.splice(at, 1)[0]);
        onOrder(next);
    };

    const drop = (item, event) => {
        event.preventDefault();
        const target = keyOf(item);
        setOver(null);
        if (dragging === null || dragging === target) {
            setDragging(null);

            return;
        }

        const box = event.currentTarget.getBoundingClientRect();
        const after = (event.clientY - box.top) > (box.height / 2);
        const next = reordered(keys, dragging, target, after);
        setDragging(null);
        onOrder(next);
    };

    return (
        <ul className="wy-list__items">
            {items.map((item, index) => {
                const key = keyOf(item);
                const name = label ? label(item) : String(key);
                const classes = ['wy-list__item'];
                if (dragging === key) {
                    classes.push('wy-dragging');
                }
                if (over && over.key === key) {
                    classes.push(over.after ? 'wy-drop-after' : 'wy-drop-before');
                }

                return (
                    <li
                        key={key}
                        className={classes.join(' ')}
                        onDragOver={(event) => {
                            if (dragging === null || dragging === key) {
                                return;
                            }
                            event.preventDefault();
                            const box = event.currentTarget.getBoundingClientRect();
                            setOver({
                                key,
                                after: (event.clientY - box.top) > (box.height / 2),
                            });
                        }}
                        onDragLeave={() => setOver(
                            (current) => (current && current.key === key ? null : current),
                        )}
                        onDrop={(event) => drop(item, event)}
                    >
                        {/* The HANDLE is draggable, not the row: a row can
                            contain a link, and a draggable row makes dragging
                            a link ambiguous. `aria-hidden` because the arrows
                            below are the accessible way to do this and a
                            screen reader announcing a grip adds nothing. */}
                        <span
                            className="wy-grip"
                            draggable="true"
                            aria-hidden="true"
                            title={'Drag to move ' + name}
                            onDragStart={(event) => {
                                setDragging(key);
                                if (event.dataTransfer) {
                                    event.dataTransfer.effectAllowed = 'move';
                                    try {
                                        event.dataTransfer.setData('text/plain', String(key));
                                    } catch (error) {
                                        // Not every browser allows this; the
                                        // state above is what is used.
                                    }
                                }
                            }}
                            onDragEnd={() => {
                                setDragging(null);
                                setOver(null);
                            }}
                        >
                            &#8942;&#8942;
                        </span>

                        {children(item, index)}

                        <button
                            type="button"
                            className="wy-button wy-button--tiny wy-button--quiet"
                            aria-label={'Move ' + name + ' up'}
                            disabled={index === 0 || busy}
                            onClick={() => move(item, -1)}
                        >
                            &uarr;
                        </button>
                        <button
                            type="button"
                            className="wy-button wy-button--tiny wy-button--quiet"
                            aria-label={'Move ' + name + ' down'}
                            disabled={index === items.length - 1 || busy}
                            onClick={() => move(item, 1)}
                        >
                            &darr;
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}
