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

        // Element to focus once the visitor closes the message (e.g. the first OTP box).
        var focusAfterModal = null;
        function afterClose() {
            if (focusAfterModal && !focusAfterModal.closest('[hidden]')) { try { focusAfterModal.focus(); } catch (e) { /* gone */ } }
            focusAfterModal = null;
        }

        if (modal && ukModal) {
            modal.addEventListener('shown', function () { if (okButton) okButton.focus(); });
            modal.addEventListener('hidden', afterClose);
        } else if (modal) {
            // Click on the backdrop (the dialog element itself, outside the box) closes it.
            modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
            modal.addEventListener('close', afterClose);
        }

        /* ---------------------------------------------------------------- OTP card */
        var digits = Array.prototype.slice.call(steps.otp.querySelectorAll('.ewr-otp-digit'));
        var codeField = steps.otp.querySelector('input[name=code]');
        var progress = steps.otp.querySelector('.ewr-otp-progress');
        var leftEl = steps.otp.querySelector('.ewr-otp-left');
        var timerLabel = steps.otp.querySelector('.ewr-otp-timer-label');
        var resendBtn = steps.otp.querySelector('.ewr-otp-resend');
        var waitEl = steps.otp.querySelector('.ewr-otp-wait');
        var expTimer = null, resendTimer = null;
        var timerLabelText = timerLabel ? timerLabel.textContent : '';

        function otpText(data) {
            var p = steps.otp.querySelector('.ewr-otp-text');
            var parts = String(i18n.otpSent || '%1$s').split('%1$s');
            var minutes = Math.round((data.ttl || 0) / 60);
            p.textContent = '';
            p.appendChild(document.createTextNode(parts[0] || ''));
            var b = document.createElement('strong');
            b.textContent = data.email || '';
            p.appendChild(b);
            p.appendChild(document.createTextNode(String(parts[1] || '').replace('%2$s', minutes)));
        }

        function sync() {
            codeField.value = digits.map(function (d) { return d.value; }).join('');
            digits.forEach(function (d) { d.classList.toggle('is-filled', d.value !== ''); });
        }

        function setCode(str, from) {
            str = String(str || '').replace(/\D/g, '');
            from = from || 0;
            if (!str) { if (!from) digits.forEach(function (d) { d.value = ''; }); sync(); return; }
            for (var i = 0; i < str.length && from + i < digits.length; i++) digits[from + i].value = str[i];
            sync();
            var next = Math.min(from + str.length, digits.length - 1);
            digits[next].focus();
            submitIfComplete();
        }

        function submitIfComplete() {
            if (codeField.value.length !== 6 || busy) return;
            if (typeof steps.otp.requestSubmit === 'function') steps.otp.requestSubmit();
            else steps.otp.dispatchEvent(new Event('submit', { cancelable: true }));
        }

        digits.forEach(function (d, i) {
            d.addEventListener('input', function () {
                var v = d.value.replace(/\D/g, '');
                if (v.length > 1) { d.value = ''; setCode(v, i); return; } // autofill / fast typing
                d.value = v;
                sync();
                if (v && i < digits.length - 1) digits[i + 1].focus();
                submitIfComplete();
            });
            d.addEventListener('keydown', function (e) {
                if (e.key === 'Backspace' && !d.value && i > 0) { e.preventDefault(); digits[i - 1].value = ''; digits[i - 1].focus(); sync(); }
                else if (e.key === 'ArrowLeft' && i > 0) { e.preventDefault(); digits[i - 1].focus(); }
                else if (e.key === 'ArrowRight' && i < digits.length - 1) { e.preventDefault(); digits[i + 1].focus(); }
            });
            d.addEventListener('paste', function (e) {
                var text = (e.clipboardData || window.clipboardData).getData('text');
                if (!text) return;
                e.preventDefault();
                setCode(text, i);
            });
            d.addEventListener('focus', function () { d.select(); });
        });

        function mmss(sec) {
            var m = Math.floor(sec / 60), s = sec % 60;
            return m + ':' + (s < 10 ? '0' : '') + s;
        }

        function stopTimers() {
            clearInterval(expTimer); clearInterval(resendTimer);
            expTimer = resendTimer = null;
        }

        function startTimers(data) {
            var ttl = Math.max(1, data.ttl || data.expires_in || 1);
            var end = Date.now() + (data.expires_in || 0) * 1000;
            clearInterval(expTimer);
            if (progress) progress.max = ttl;
            steps.otp.classList.remove('is-expired');
            if (timerLabel) timerLabel.textContent = timerLabelText;
            var tick = function () {
                var left = Math.max(0, Math.round((end - Date.now()) / 1000));
                if (progress) progress.value = left;
                leftEl.textContent = mmss(left);
                if (!left) {
                    clearInterval(expTimer);
                    steps.otp.classList.add('is-expired');
                    if (timerLabel) timerLabel.textContent = i18n.expired || '';
                    leftEl.textContent = '';
                }
            };
            tick();
            expTimer = setInterval(tick, 1000);
            startResend(data.resend_in || 0);
        }

        function startResend(sec) {
            var end = Date.now() + sec * 1000;
            clearInterval(resendTimer);
            var tick = function () {
                var left = Math.max(0, Math.round((end - Date.now()) / 1000));
                resendBtn.disabled = left > 0;
                waitEl.textContent = left > 0 ? ' (' + left + '″)' : '';
                if (!left) clearInterval(resendTimer);
            };
            tick();
            resendTimer = setInterval(tick, 1000);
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
            stopTimers();
            steps.otp.reset();
            setCode('');
            steps.confirm.reset();
            resetTurnstile();
            show('lookup');
        }

        function send(action, body, button, done, failed) {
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
                        if (failed && !data.restart) failed(data);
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
                    otpText(data);
                    setCode('');
                    startTimers(data);
                    show('otp');
                } else {
                    steps.confirm.querySelector('.ewr-confirm-body').innerHTML = data.html || '';
                    show('confirm');
                }
            });
        });

        steps.otp.addEventListener('submit', function (e) {
            e.preventDefault();
            if (codeField.value.length !== 6) { message(i18n.otpCode, 'error'); return; }
            var body = new FormData();
            body.append('code', codeField.value);
            send('ewr_verify', body, steps.otp.querySelector('button[type=submit]'), function (data) {
                stopTimers();
                steps.confirm.querySelector('.ewr-confirm-body').innerHTML = data.html || '';
                show('confirm');
            }, function () {
                setCode('');
                focusAfterModal = digits[0];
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
                send('ewr_resend', new FormData(), btn, function (data) {
                    setCode('');
                    startTimers(data);
                    message(data.message || i18n.sent, 'success');
                    focusAfterModal = digits[0];
                }, function (data) {
                    if (data.resend_in) startResend(data.resend_in);
                });
            }
        });
    }

    function boot() { document.querySelectorAll('.ewr').forEach(init); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
