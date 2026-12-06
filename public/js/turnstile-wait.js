/*
 * EcoMobile BSS sign-in: Turnstile runs in the background for a moment after the page opens. A press of Continue
 * before it has answered would send no token and be refused ("security check did not pass"). If the token is there,
 * the form goes at once; if not, it goes the instant Turnstile answers (its callback), at most 20 seconds later.
 * In a file: no inline scripts (security standard).
 */
(function () {
    'use strict';
    var pending = null;
    var send = function (form) {
        if (form.getAttribute('data-sending')) { return; }
        form.setAttribute('data-sending', '1');
        form.submit();
    };
    var token = function (form) {
        var t = form.querySelector('[name="cf-turnstile-response"]');
        return t ? t.value : '';
    };
    window.bssTurnstileReady = function () {
        if (pending) { send(pending); }
    };
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.querySelector || !form.querySelector('.cf-turnstile') || form.getAttribute('data-sending')) { return; }
        if (token(form)) { form.setAttribute('data-sending', '1'); return; }
        e.preventDefault();
        pending = form;
        var button = form.querySelector('button[type=submit]');
        if (button) { button.disabled = true; button.textContent = 'Checking\u2026'; }
        var waited = 0;
        var timer = setInterval(function () {   // fallback if the callback is missed
            waited += 100;
            if (token(form) || waited >= 20000) { clearInterval(timer); send(form); }
        }, 100);
    }, false);
})();
