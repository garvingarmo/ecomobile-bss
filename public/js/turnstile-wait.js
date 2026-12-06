/*
 * EcoMobile BSS sign-in: Turnstile runs in the background for a moment after the page opens. A press of Continue
 * before it has answered would send no token and be refused ("security check did not pass"). This waits for the
 * token (up to 20 seconds), then sends the form. In a file: no inline scripts (security standard).
 */
(function () {
    'use strict';
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.querySelector || !form.querySelector('.cf-turnstile') || form.getAttribute('data-sending')) { return; }
        var token = function () {
            var t = form.querySelector('[name="cf-turnstile-response"]');
            return t ? t.value : '';
        };
        if (token()) { form.setAttribute('data-sending', '1'); return; }
        e.preventDefault();
        var button = form.querySelector('button[type=submit]');
        var label = button ? button.textContent : '';
        if (button) { button.disabled = true; button.textContent = 'Checking\u2026'; }
        var waited = 0;
        var timer = setInterval(function () {
            waited += 200;
            if (token() || waited >= 20000) {
                clearInterval(timer);
                if (button) { button.disabled = false; button.textContent = label; }
                form.setAttribute('data-sending', '1');
                form.submit();
            }
        }, 200);
    }, false);
})();
