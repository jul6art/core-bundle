import { Controller } from '@hotwired/stimulus';

/**
 * Puts the cursor in the first field in error, after a refused submission (3.18, born in admin-bundle 1.53).
 *
 * Here and not in a bundle of screens: every web project holds this bundle, with or without a back office, and it is the
 * only copy. An AssetMapper project re-exports it by its path in `vendor/`, an Encore one by the alias (see the README).
 *
 * ```twig
 * {{ form_start(form, { attr: { 'data-controller': 'form--first-error' } }) }}
 * ```
 *
 * A keyboard or a screen-reader user landed on <body> after a 422 and had to look for what to correct. Mounted on every
 * form by the application's form theme (its `form_start`), it does nothing on a form without error — so it never takes
 * the focus from a page that just opened.
 *
 * ⚠️ **Deferred by one microtask**, like `autofocus`: Select2 mounts its focus proxy during the same tick, and the
 * original <select> is then hidden — a Select2 in error receives the focus through its `.select2-selection`.
 */
export default class extends Controller {
    connect() {
        queueMicrotask(() => this._focusFirstError());
    }

    _focusFirstError() {
        const field = this.element.querySelector('[aria-invalid="true"]');
        if (!(field instanceof HTMLElement)) {
            return;
        }

        const select2 = field.classList.contains('select2-hidden-accessible')
            ? field.nextElementSibling?.querySelector('.select2-selection')
            : null;
        const target = select2 instanceof HTMLElement ? select2 : field;

        try {
            target.focus({ preventScroll: false });
        } catch (_) {
            // A widget that refuses the focus: silent, a cosmetic convenience must not break the form.
        }
    }
}
