// =============================================================================
// A picker mounted OVER a form screen's <select>, which stays where it is.
// =============================================================================
//
// The complaint the whole of this work came from was about a FORM SCREEN:
// "to add an episode I shouldn't have to scroll a massive list of parent
// programmes unsearchable". In-context creation removed the need for a parent
// field on the editing surface, but every form screen still rendered the
// whole catalogue into a dropdown.
//
// This is the same assets/js-admin/editor/Picker.jsx the editing surface
// uses, against the same `/admin/api/catalogue/search` endpoints, with the
// same debounce, the same per-request sequence numbers, the same
// server-written "Showing 25 of 56. Type more to narrow it down." and the
// same server-decided scope. There is ONE picker in this application. What is
// different here is only what it is mounted on and what happens to the value.
//
// ---------------------------------------------------------------------------
// THREE THINGS THE <select> STILL DOES WITH THE PICKER ON TOP OF IT
// ---------------------------------------------------------------------------
//
// IT IS THE FALLBACK. The form screens are the fallback path for everything
// the editing surface cannot do - versions, broadcasts, media, a promotion's
// dates - so they must not become the fragile path. The control is hidden,
// never removed, and nothing on the page depends on this file having run: no
// JavaScript, a 404 on the bundle, or a mount that throws all leave the
// select the server rendered, with its label, its name, its options and its
// `aria-describedby` intact.
//
// IT IS THE ALLOW-LIST. `App\Admin\Form\Form::handle()` refuses a select
// value that is not one of the field's own options, so a result from outside
// them would be refused on submit. The options are already in the page, so
// that refusal is said HERE, immediately, in the field's own words - and the
// scope the picker searched (server-side, from the job name) and the scope
// this particular field accepts (the controller that built it) do not have to
// be made identical for the field to be safe. `for=parent` offers every
// container in the catalogue; an episode's parent select offers brands and
// series; the difference is caught before submit and explained.
//
// IT IS THE WAY OUT. "Show the full list instead" gives the real control back
// and takes this one away. A picker searches what the server decided to offer
// for the job, which can be NARROWER than the field accepts - a collection
// can hold a gallery, `for=member` does not offer one - and somebody who
// cannot find a thing they know is there must not be stuck. Nothing in this
// application is reachable only through this component.

import { useState } from 'react';
import Picker from '../editor/Picker.jsx';

/**
 * @param {{field: Object, api: Object, onFullList: Function}} props
 *        `field` is a takeover.js takeover.
 */
export default function FormPicker({ api, field, onFullList }) {
    const [value, setValue] = useState(() => {
        const current = field.select.value;

        return current
            ? { id: current, title: field.labelOf(current) || current, path: '' }
            : null;
    });
    const [problem, setProblem] = useState('');

    const choose = (result) => {
        if (!field.labelOf(result.id)) {
            setProblem(
                '“' + result.title + '” is not one of the things '
                + (field.label || 'this field').toLowerCase()
                + ' can be set to on this screen, so nothing has been changed. '
                + 'Show the full list to see what it accepts.',
            );

            return;
        }

        setProblem('');
        field.set(result.id);
        setValue({
            id: result.id,
            title: result.title,
            path: result.path || '',
            thumbnail: result.thumbnail || '',
        });
    };

    const clear = () => {
        setProblem('');
        field.set('');
        setValue(null);
    };

    return (
        <div className="ad-picker">
            <Picker
                api={api}
                for={field.job}
                label={field.label}
                help={field.help}
                value={value}
                extra={field.exclude ? { exclude: field.exclude } : {}}
                onChoose={choose}
                // A required field has no "none", exactly as the select the
                // server rendered has no "- none -" option when it is
                // required.
                onClear={field.required ? null : clear}
                thumbnails={field.job === 'picture'}
                // The select's own blank option, when it says what blank
                // MEANS (the homepage's "Automatic: ..."), rather than a dash.
                // An uploaded picture is new, so it is not yet one of the
                // select's options - which are what the server accepts. It is
                // added as one before it is chosen.
                onUploaded={(picture) => field.addOption(
                    picture.id,
                    picture.title + (picture.pid ? ' (' + picture.pid + ')' : ''),
                )}
                // Never a placeholder like "- none -": the field's own
                // label and the Choose button already say that.
                emptyLabel={/^[\s\-\u2013\u2014(]/.test(field.labelOf('') || '-') ? '' : field.labelOf('')}
            />

            {problem ? <p className="wy-field__problem">{problem}</p> : null}

            <button
                type="button"
                className="wy-button wy-button--tiny wy-button--quiet"
                onClick={onFullList}
            >
                Show the full list instead
            </button>
        </div>
    );
}
