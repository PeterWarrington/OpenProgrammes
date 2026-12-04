// The editing surface's conversation with the server.
//
// Everything is under /admin, behind the same deny-by-default prefix rule as
// every other admin path (App\Admin\Security\AdminFirewallSubscriber), so
// there is no token exchange to do - the session cookie is enough to be let
// in. CSRF is a separate thing, is required on every mutation, and is sent as
// X-CSRF-Token; the Twig shell hands the token to the page.
//
// A document save posts the WHOLE document and the server answers with what it
// STORED. The editor replaces its state with that answer, which is what makes
// the round trip honest: whatever the sanitiser removed is gone on screen
// immediately rather than appearing to have been kept until a reload.

export function createApi(config) {
    const endpoints = config.endpoints || {};

    const headers = () => ({
        'Content-Type': 'application/json',
        'X-CSRF-Token': config.csrfToken,
        'X-Requested-With': 'XMLHttpRequest',
    });

    async function request(url, options) {
        const response = await fetch(url, Object.assign({ credentials: 'same-origin' }, options));

        let body = null;
        try {
            body = await response.json();
        } catch (e) {
            // The firewall answers a browser with the sign-in form, which is
            // HTML. Saying so is more use than "Unexpected token <".
            throw new Error(
                response.status === 403 || response.status === 401
                    ? 'You are no longer signed in. Open /admin in another tab, sign in, and try '
                      + 'again - nothing has been lost from this page.'
                    : 'The server answered with something that was not JSON (' + response.status + ').'
            );
        }

        if (!response.ok) {
            throw new Error(body && body.error ? body.error : 'That did not work (' + response.status + ').');
        }

        return body;
    }

    const post = (url, payload) => request(url, {
        method: 'POST',
        headers: headers(),
        body: JSON.stringify(payload || {}),
    });

    return {
        palette: () => request(endpoints.palette, { method: 'GET' }),
        pictures: () => request(endpoints.choices, { method: 'GET' }),

        saveField: (payload) => post(endpoints.field, payload),

        // Multipart, because it carries a file. The CSRF token still goes in
        // the header; what must NOT be set is Content-Type - the browser has
        // to write the multipart boundary itself.
        addPicture: async (file, title) => {
            const form = new FormData();
            form.append('file', file);
            form.append('title', title || '');

            const response = await fetch(endpoints.addPicture, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': config.csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: form,
            });

            let body = null;
            try {
                body = await response.json();
            } catch (e) {
                throw new Error('The server answered with something that was not JSON ('
                    + response.status + ').');
            }
            if (!response.ok) {
                throw new Error(body && body.error ? body.error : 'That picture was not accepted.');
            }

            return body;
        },
        renderBlock: (type, payload, column) =>
            post(endpoints.renderBlock, { type, payload, column }),

        navRead: (pid) => request(endpoints.nav + (pid ? '?pid=' + encodeURIComponent(pid) : ''), {
            method: 'GET',
        }),
        navWrite: (scope, items) => post(endpoints.nav, { scope, items }),

        // ---- the catalogue: search, browse, create in context -----------
        //
        // `for` names the JOB - 'promotion-target', 'parent', 'clip',
        // 'person' - and the server decides from it which types are offered
        // and whose subtree is excluded. The client deliberately does NOT
        // pass a type list: a picker that could choose its own scope could
        // choose a wrong one, and the one that matters is cycle safety on a
        // parent.
        search: (forWhat, query, extra) => {
            const params = new URLSearchParams({ for: forWhat, q: query || '' });
            Object.entries(extra || {}).forEach(([key, value]) => {
                if (value !== null && value !== undefined && value !== '') {
                    params.set(key, String(value));
                }
            });

            return request(endpoints.catalogueSearch + '?' + params.toString(), { method: 'GET' });
        },

        tree: (parent) => request(
            endpoints.catalogueTree + (parent ? '?parent=' + encodeURIComponent(parent) : ''),
            { method: 'GET' },
        ),

        // What is BEHIND this page: its featured items' weightings, whether
        // each cascades, which picture each points at, and its children. The
        // client has the page - it is looking at it - but not the stored
        // values, and the public template has no business rendering them
        // into the markup.
        //
        // The address is the concrete one for THIS programme, generated by
        // the router in the shell config. There is no id to pass.
        programme: () => (config.programme
            ? request(config.programme.loadUrl, { method: 'GET' })
            : Promise.resolve(null)),

        promotion: (payload) => post(endpoints.cataloguePromotion, payload),
        child: (payload) => post(endpoints.catalogueChild, payload),

        // The other three writes a programme page makes. Each is a different
        // table and they are deliberately not one "relationship" endpoint: a
        // credit is a contribution, a member is a membership row, and a
        // parent is a column on the entity itself, and generalising over the
        // three would be a bigger thing than any of them.
        credit: (payload) => post(endpoints.catalogueCredit, payload),
        member: (payload) => post(endpoints.catalogueMember, payload),
        reparent: (payload) => post(endpoints.catalogueParent, payload),

        loadDocument: () => request(config.document.loadUrl, { method: 'GET' }),
        saveDocument: (payload) => post(config.document.saveUrl, payload),
        setState: (state) => post(config.document.stateUrl, { state }),
    };
}
