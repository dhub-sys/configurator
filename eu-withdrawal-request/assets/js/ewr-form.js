/* EU Withdrawal Request – front-end steps. No dependencies. */
(function () {
    'use strict';

    var cfg = window.EWR || {};
    var i18n = cfg.i18n || {};
    var classes = cfg.classes || {};

    function init(root) {
        var modal = root.querySelector('.ewr-modal');
        var modalContent = modal && modal.querySelector('.ewr-modal-content');
        var steps = {};
        root.querySelectorAll('.ewr-step').forEach(function (el) { steps[el.getAttribute('data-step')] = el; });
        var token = '';
        var busy = false;

        /**
         * Messages open in a modal, so they are seen wherever the visitor has scrolled to.
         * YOOtheme / UIkit: the theme's own UIkit.modal. Otherwise: native <dialog>.
         * (UIkit moves its modal to <body>, so all references are kept from here.)
         * html=true only for server-rendered fragments.
         */
        var ukModal = !!(modal && modal.hasAttribute('uk-modal'));
        var okButton = modal && modal.querySelector('.ewr-modal-ok');

        function message(text, type, html) {
            if (!text) return;
            var cls = (type === 'success' ? classes.success : classes.error) || ('ewr-notice ewr-notice-' + (type || 'error'));
            var box = document.createElement('div');
            box.className = cls;
            if (html) box.innerHTML = text; else box.textContent = text;

            if (ukModal && window.UIkit && window.UIkit.modal) {
                fill(box, type);
                window.UIkit.modal(modal).show();
                return;
            }
            if (!ukModal && modal && typeof modal.showModal === 'function') {
                fill(box, type);
                if (!modal.open) modal.showModal();
                if (okButton) okButton.focus();
                return;
            }
            if (!html) window.alert(text);
        }

        /** The whole modal takes the message's own (theme) colours; the inner box goes flat. */
        function fill(box, type) {
            var dialog = modal.querySelector('.uk-modal-dialog, .ewr-modal-dialog');
            modalContent.innerHTML = '';
            modalContent.appendChild(box);
            var cs = window.getComputedStyle(box);
            var bg = cs.backgroundColor;
            if (dialog) {
                dialog.style.backgroundColor = (bg && bg !== 'transparent' && bg !== 'rgba(0, 0, 0, 0)') ? bg : '';
                dialog.style.color = cs.color;
                dialog.classList.toggle('ewr-modal-error', type !== 'success');
            }
            box.classList.add('ewr-flat');
        }

        function closeModal() {
            if (ukModal) { if (window.UIkit) window.UIkit.modal(modal).hide(); return; }
            if (modal && modal.open) modal.close();
        }

        if (modal && ukModal) {
            modal.addEventListener('shown', function () { if (okButton) okButton.focus(); });
        } else if (modal) {
            // Click on the backdrop (the dialog element itself, outside the box) closes it.
            modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
        }

        function resetTurnstile() {
            var w = root.querySelector('.ewr-turnstile');
            if (w && window.turnstile) { try { window.turnstile.reset(w); } catch (e) { /* not rendered yet */ } }
        }

        function show(name) {
            Object.keys(steps).forEach(function (k) { steps[k].hidden = (k !== name); });
            var target = steps[name];
            var focusEl = name === 'done' ? target : target.querySelector('input:not([type=hidden]):not([tabindex="-1"]), select, textarea, button');
            if (focusEl) { try { focusEl.focus({ preventScroll: true }); } catch (e) { focusEl.focus(); } }
            var top = root.getBoundingClientRect().top + window.pageYOffset - 120;
            if (root.getBoundingClientRect().top < 0) window.scrollTo({ top: top, behavior: 'smooth' });
        }

        function restart() {
            token = '';
            steps.otp.reset();
            steps.confirm.reset();
            resetTurnstile();
            show('lookup');
        }

        function send(action, body, button, done) {
            if (busy) return;
            busy = true;
            body.append('action', action);
            body.append('nonce', cfg.nonce || '');
            if (token) body.append('token', token);
            if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
            root.classList.add('is-busy');

            fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function (r) { return r.json(); })
                .catch(function () { return { success: false, data: { message: i18n.error } }; })
                .then(function (res) {
                    busy = false;
                    root.classList.remove('is-busy');
                    if (button) { button.disabled = false; button.removeAttribute('aria-busy'); }
                    res = res || {};
                    var data = res.data || {};
                    if (!res.success) {
                        message(data.message || i18n.error, 'error');
                        if (data.restart) restart();
                        else if (action === 'ewr_lookup') resetTurnstile();
                        return;
                    }
                    done(data);
                });
        }

        steps.lookup.addEventListener('submit', function (e) {
            e.preventDefault();
            var form = steps.lookup;
            if (!form.checkValidity()) { form.reportValidity(); return; }
            send('ewr_lookup', new FormData(form), form.querySelector('button[type=submit]'), function (data) {
                token = data.token || '';
                if (data.step === 'otp') {
                    steps.otp.querySelector('.ewr-otp-text').textContent = data.text || '';
                    show('otp');
                } else {
                    steps.confirm.querySelector('.ewr-confirm-body').innerHTML = data.html || '';
                    show('confirm');
                }
            });
        });

        steps.otp.addEventListener('submit', function (e) {
            e.preventDefault();
            var input = steps.otp.querySelector('input[name=code]');
            input.value = input.value.replace(/\D/g, '');
            if (!steps.otp.checkValidity()) { steps.otp.reportValidity(); return; }
            var body = new FormData();
            body.append('code', input.value);
            send('ewr_verify', body, steps.otp.querySelector('button[type=submit]'), function (data) {
                steps.confirm.querySelector('.ewr-confirm-body').innerHTML = data.html || '';
                show('confirm');
            });
        });

        steps.confirm.addEventListener('submit', function (e) {
            e.preventDefault();
            var form = steps.confirm;
            if (!form.querySelector('input[name="items[]"]:checked')) { message(i18n.noItems, 'error'); return; }
            send('ewr_confirm', new FormData(form), form.querySelector('button[type=submit]'), function (data) {
                steps.done.innerHTML = data.html || '';
                show('done');
                message(data.html || '', 'success', true);
            });
        });

        // Quantity selects follow their checkbox.
        steps.confirm.addEventListener('change', function (e) {
            if (e.target.name !== 'items[]') return;
            var li = e.target.closest('.ewr-item');
            var sel = li && li.querySelector('select');
            if (sel) sel.disabled = !e.target.checked;
        });

        root.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-ewr]');
            if (!btn || !root.contains(btn)) return;
            e.preventDefault();
            var what = btn.getAttribute('data-ewr');
            if (what === 'close') { closeModal(); return; }
            if (what === 'restart') { restart(); }
            if (what === 'resend') {
                send('ewr_resend', new FormData(), btn, function (data) { message(data.message || i18n.sent, 'success'); });
            }
        });
    }

    function boot() { document.querySelectorAll('.ewr').forEach(init); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
