// =============================================================================
// PROGRESSIVE ENHANCEMENT OVER THE FORM SCREENS' CHOICE FIELDS.
// =============================================================================
//
// The entry point for `web/assets/js/admin-forms.js`, loaded by
// templates/admin/_form.html.twig and only on a screen whose form has a field
// that called `App\Admin\Form\Field::searchable()`.
//
// It is NOT an application. There is no state here that the page does not
// already hold, no router and no store: it finds the controls the server
// marked, hangs a picker on each one, and stops. Each field is its own React
// ROOT - an island per field rather than one root over the form - because a
// form screen is a server-rendered Twig page and what sits between two
// pickers is Twig's output. One root over the whole form would mean React
// owning markup it did not render, and React's own documentation calls that
// what it is.
//
// The DOM surgery and the way back out of it are takeover.js, which has the
// contract written out and is tested in node with no browser
// (tests/js/form-picker.test.js). This file is the wiring: configuration,
// find, mount, and restore the control if the mount fails.
//
// There is no `noscript` branch to write and nothing to feature-detect. The
// page the server sent already works; this makes one part of it quicker.

import { createRoot } from 'react-dom/client';
import { createApi } from '../editor/api.js';
import FormPicker from './FormPicker.jsx';
import ListField from './ListField.jsx';
import { takeOver } from './takeover.js';

const BOOTED = '__adminFormPickersBooted';

function configuration() {
    const element = document.querySelector('.ad-picker-config');
    if (!element) {
        return null;
    }

    try {
        return JSON.parse(element.textContent);
    } catch (error) {
        return null;
    }
}

/**
 * Mount a picker over one marked `<select>`.
 */
function enhance(wrap, api) {
    const field = takeOver(wrap, document);
    if (!field) {
        return;
    }

    let root = null;
    const giveBack = () => {
        if (root) {
            root.unmount();
            root = null;
        }
        field.revert();
        field.select.focus();
    };

    // If the picker cannot be rendered, the field goes back to being the
    // control the server sent rather than being left half-replaced. ONE way
    // back, used by the failure and by the button.
    try {
        root = createRoot(field.mount);
        root.render(
            <FormPicker
                api={api}
                field={field}
                onFullList={giveBack}
            />,
        );
    } catch (error) {
        giveBack();
    }
}

function boot() {
    if (window[BOOTED]) {
        return;
    }
    window[BOOTED] = true;

    // Ordered list fields need no API, so they mount whatever the picker
    // configuration says. A list that fails to mount stays as its
    // "Loading" note and its hidden input, which posts the list unchanged.
    Array.prototype.forEach.call(document.querySelectorAll('[data-admin-list]'), (wrap) => {
        try {
            const input = document.getElementById('f-' + wrap.getAttribute('data-admin-list'));
            const configElement = wrap.querySelector('.ad-list__config');
            const listConfig = configElement ? JSON.parse(configElement.textContent) : {};
            const host = document.createElement('div');
            wrap.innerHTML = '';
            wrap.appendChild(host);
            createRoot(host).render(<ListField input={input} config={listConfig} />);
        } catch (error) {
            // Left as rendered.
        }
    });

    const config = configuration();
    if (!config) {
        return;
    }

    const api = createApi(config);

    // The whole document, not one form: a screen can carry two forms (People
    // > contributions has an add form beside a list), each with its own
    // configuration block, so whichever copy of this script runs first does
    // all of them and the second does nothing.
    Array.prototype.forEach.call(
        document.querySelectorAll('[data-admin-picker]'),
        (wrap) => {
            try {
                enhance(wrap, api);
            } catch (error) {
                // One field's problem is not the other fourteen's on a
                // programme form. `enhance` gives the control back itself if
                // it got as far as taking it, so there is nothing to undo
                // here beyond making sure the wrapper is visible.
                wrap.hidden = false;
            }
        },
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
} else {
    boot();
}
