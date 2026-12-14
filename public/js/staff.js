/*
 * EcoMobile BSS staff site: the small page scripts, in a file (security standard: no inline scripts, so the CSP
 * needs no 'unsafe-inline' for scripts).
 * - data-confirm="Question?" on a form asks before it is sent.
 * - a posting form's button shows "Working…" with a spinner once sent (data-busy sets the words, data-no-busy opts out).
 * - the message that comes back ([data-flash]) moves into the box the form was in, and the page scrolls there.
 * - bssPlaces: the address search on every address form (Google Places through eco-places.js, as in the dealer
 *   portal): any …address1 / …street1 field; picking a suggestion fills the form's apt, city, state and ZIP.
 * - form[data-maps-test]: the Google Maps Test button (Settings > Integrations). The key only works from these pages,
 *   so the browser runs one address search and the form sends the result (never the key) back.
 */
(function () {
    'use strict';

    // data-confirm: the portal's own confirmation box (not the browser's). Its main button says what the form does and is
    // red when the form's button is (e.g. Cancel line). OK sends the form; Cancel, Esc or a click outside keeps it.
    var dialog = null;
    var askBox = function (question, button, onYes) {
        if (!window.HTMLDialogElement) { if (window.confirm(question)) { onYes(); } return; }
        if (!dialog) {
            dialog = document.createElement('dialog');
            dialog.className = 'confirm-box';
            dialog.innerHTML = '<p class="confirm-text"></p><div class="confirm-foot"><button type="button" class="btn ghost" data-no>Go back</button>'
                + '<button type="button" class="btn" data-yes></button></div>';
            document.body.appendChild(dialog);
            dialog.addEventListener('click', function (e) { if (e.target === dialog) { dialog.close(); } });
            dialog.querySelector('[data-no]').addEventListener('click', function () { dialog.close(); });
        }
        dialog.querySelector('.confirm-text').textContent = question;
        var yes = dialog.querySelector('[data-yes]');
        var label = button ? (button.textContent || '').trim() : '';
        yes.textContent = label && label.length <= 40 ? label : 'Yes, send';
        yes.classList.toggle('danger', !!(button && button.classList.contains('danger')));
        yes.onclick = function () { dialog.close(); onYes(); };
        dialog.showModal();
        yes.focus();
    };
    document.addEventListener('submit', function (e) {
        var form = e.target;
        var question = form && form.getAttribute && form.getAttribute('data-confirm');
        if (!question) { return; }
        if (form.getAttribute('data-confirmed') === '1') { form.removeAttribute('data-confirmed'); return; }
        e.preventDefault();
        var button = e.submitter || form.querySelector('button[type=submit], button:not([type])');
        askBox(question, button, function () {
            form.setAttribute('data-confirmed', '1');
            if (form.requestSubmit) { form.requestSubmit(button || undefined); } else { form.submit(); }
        });
    }, true);

    // Every form that posts: once it is really sent, its button shows it is working (spinner, "Working…") and cannot be
    // pressed twice. Carrier calls can take several seconds. data-busy="Label" sets the words; data-no-busy opts out.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !form || !form.getAttribute || (form.getAttribute('method') || '').toLowerCase() !== 'post'
            || form.hasAttribute('data-no-busy') || form.hasAttribute('data-maps-test')) { return; }
        var button = e.submitter || form.querySelector('button[type=submit], button:not([type])');
        if (!button || button.disabled) { return; }
        if (button.name) {   // a disabled button is not sent: keep its value
            var keep = document.createElement('input');
            keep.type = 'hidden'; keep.name = button.name; keep.value = button.value;
            form.appendChild(keep);
        }
        setTimeout(function () {
            button.setAttribute('data-label', button.innerHTML);
            button.classList.add('busy');
            button.disabled = true;
            button.textContent = button.getAttribute('data-busy') || form.getAttribute('data-busy') || 'Working…';
            button.setAttribute('aria-busy', 'true');
        }, 0);
    });
    // The answer to a form shows in the box the form is in (owner, Dec 14 2026: "all the responses near or under the
    // function"). When a form is sent, its box is remembered; when the page comes back with a message ([data-flash]:
    // done, a warning, an error), the message moves into that box and the page scrolls to it.
    var boxOf = function (form) { return form.closest('section, details.section'); };
    var boxTitle = function (box) {
        var h = box && box.querySelector('h2, summary, .edit-summary, .ln-num');
        return h ? h.textContent.replace(/\s+/g, ' ').trim() : '';
    };
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || !form || !form.getAttribute || (form.getAttribute('method') || '').toLowerCase() !== 'post') { return; }
        var box = boxOf(form);
        if (!box) { return; }
        var all = Array.prototype.slice.call(document.querySelectorAll('section, details.section'));
        try {
            sessionStorage.setItem('bss-last-box', JSON.stringify({path: location.pathname, title: boxTitle(box), index: all.indexOf(box)}));
        } catch (err) { /* storage off: the message stays at the top */ }
    });
    var messagesInPlace = function () {
        var last = null;
        try { last = JSON.parse(sessionStorage.getItem('bss-last-box') || 'null'); sessionStorage.removeItem('bss-last-box'); } catch (err) { return; }
        var flashes = document.querySelectorAll('[data-flash]');
        if (!last || last.path !== location.pathname || !flashes.length) { return; }
        var all = Array.prototype.slice.call(document.querySelectorAll('section, details.section'));
        var box = (last.title && all.filter(function (b) { return boxTitle(b) === last.title; })[0]) || all[last.index];
        if (!box || box.contains(flashes[0])) { return; }
        if (box.tagName === 'DETAILS') { box.open = true; }
        var into = box.querySelector('.section-body') || box;
        var at = into.firstChild;
        Array.prototype.forEach.call(flashes, function (m) {
            m.classList.add('in-box');
            into.insertBefore(m, at);
        });
        // after the browser's own scroll restore on load
        var go = function () {
            // room for whatever stays stuck at the top (e.g. the profile's tabs)
            var stuck = 0;
            Array.prototype.forEach.call(document.querySelectorAll('.pf-tabs, [data-pf-tabs], .mobilebar, .top'), function (el) {
                var st = getComputedStyle(el);
                if (st.position === 'sticky' || st.position === 'fixed') { stuck = Math.max(stuck, el.getBoundingClientRect().bottom); }
            });
            window.scrollTo(0, Math.max(0, box.getBoundingClientRect().top + window.scrollY - stuck - 16));
        };
        if (document.readyState === 'complete') { setTimeout(go, 0); } else { window.addEventListener('load', function () { setTimeout(go, 0); }); }
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', messagesInPlace); } else { messagesInPlace(); }

    // Back to a page from the browser's cache: buttons are usable again.
    window.addEventListener('pageshow', function () {
        Array.prototype.forEach.call(document.querySelectorAll('button.busy'), function (b) {
            b.classList.remove('busy'); b.disabled = false; b.removeAttribute('aria-busy');
            if (b.getAttribute('data-label') !== null) { b.innerHTML = b.getAttribute('data-label'); }
        });
    });

    // [data-pf-tabs]: tabs that show one .pf-panel at a time, without reloading (the link's #hash is kept)
    var pfTabs = function () {
        var nav = document.querySelector('[data-pf-tabs]');
        if (!nav) { return; }
        document.body.classList.add('pf-tabbed');
        var show = function (id) {
            var tab = nav.querySelector('[data-pf-tab="' + id + '"]') || nav.querySelector('[data-pf-tab]');
            if (!tab) { return; }
            id = tab.getAttribute('data-pf-tab');
            Array.prototype.forEach.call(nav.querySelectorAll('[data-pf-tab]'), function (t) {
                var on = t === tab;
                t.classList.toggle('on', on);
                if (on) { t.setAttribute('aria-current', 'page'); } else { t.removeAttribute('aria-current'); }
            });
            Array.prototype.forEach.call(document.querySelectorAll('.pf-panel'), function (p) { p.classList.toggle('on', p.id === id); });
        };
        nav.addEventListener('click', function (e) {
            var t = e.target.closest('[data-pf-tab]');
            if (!t) { return; }
            e.preventDefault();
            show(t.getAttribute('data-pf-tab'));
            if (history.replaceState) { history.replaceState(null, '', '#' + t.getAttribute('data-pf-tab')); }
        });
        show((location.hash || '').replace('#', ''));
    };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', pfTabs); } else { pfTabs(); }

    // Address search on every address form (owner, Dec 14 2026: any address field has Google's suggestions). A street
    // field is any input named …address1 or …street1 (address1, billing_address1, port_street1, lines[0][port][street1]);
    // picking a suggestion fills the same form's …address2/…street2, …city, …state and …zip. Bound on first focus, so
    // forms added later (order lines) work too. eco-places.js loads Google once per page and calls bssPlaces.
    var STREET = /(address1|street1)(\]?)$/;
    var placesReady = false;
    var bindPlaces = function (input) {
        if (!placesReady || input.getAttribute('data-places-bound') || !window.google || !google.maps || !google.maps.places) { return; }
        input.setAttribute('data-places-bound', '1');
        var form = input.form || document;
        var name = input.getAttribute('name');
        var field = function (part) {
            var other = name.replace(STREET, function (m, word, close) {
                return (part === '2' ? word.replace('1', '2') : part) + close;
            });
            return form.querySelector('[name="' + other.replace(/"/g, '\\"') + '"]');
        };
        var ac = new google.maps.places.Autocomplete(input, {types: ['address'], componentRestrictions: {country: ['us', 'pr']}});
        // Chrome ignores autocomplete="off" on addresses: an unknown value keeps its own fill away from this field.
        var noFill = function () { if (input.getAttribute('autocomplete') !== 'bss-nofill') { input.setAttribute('autocomplete', 'bss-nofill'); } };
        noFill();
        if (window.MutationObserver) { new MutationObserver(noFill).observe(input, {attributes: true, attributeFilter: ['autocomplete']}); }
        ac.addListener('place_changed', function () {
            var part = {}, place = ac.getPlace() || {};
            (place.address_components || []).forEach(function (c) { c.types.forEach(function (t) { part[t] = c; }); });
            var g = function (t, short) { return part[t] ? (short ? part[t].short_name : part[t].long_name) : ''; };
            var put = function (el, v) { if (el && v) { el.value = v; el.dispatchEvent(new Event('change', {bubbles: true})); } };
            input.value = [g('street_number'), g('route')].filter(Boolean).join(' ') || input.value;
            var apt = field('2');
            if (g('subpremise') && apt && !apt.value) { apt.value = g('subpremise'); }
            put(field('city'), g('locality') || g('sublocality') || g('neighborhood') || g('postal_town'));
            put(field('state'), g('administrative_area_level_1', true) || (g('country', true) === 'PR' ? 'PR' : ''));
            put(field('zip'), g('postal_code'));
        });
    };
    window.bssPlaces = function () {
        placesReady = true;
        var active = document.activeElement;
        if (active && active.name && STREET.test(active.name)) { bindPlaces(active); }
    };
    document.addEventListener('focusin', function (e) {
        var el = e.target;
        if (el && el.tagName === 'INPUT' && el.name && STREET.test(el.name)) { bindPlaces(el); }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-maps-test') || form.getAttribute('data-done')) { return; }
        e.preventDefault();
        var button = form.querySelector('button');
        if (button) { button.disabled = true; button.textContent = 'Testing…'; }
        var finished = false;
        var finish = function (tone, detail) {
            if (finished) { return; }
            finished = true;
            form.querySelector('[name=tone]').value = tone;
            form.querySelector('[name=detail]').value = String(detail).slice(0, 300);
            form.setAttribute('data-done', '1');
            form.submit();
        };
        var key = form.getAttribute('data-key');
        if (!key) { finish('bad', 'No API key is set.'); return; }
        setTimeout(function () { finish('bad', 'No answer from Google within 15 seconds.'); }, 15000);
        window.gm_authFailure = function () { finish('bad', 'Google refused the key (not valid, or bss.ecomobile.com is not allowed for it).'); };
        var run = function () {
            google.maps.importLibrary('places').then(function (places) {
                return places.AutocompleteSuggestion.fetchAutocompleteSuggestions({input: '1600 Pennsylvania Ave', includedRegionCodes: ['us']});
            }).then(function (r) {
                var n = (r && r.suggestions) ? r.suggestions.length : 0;
                finish(n ? 'ok' : 'bad', n ? 'Google answered with ' + n + ' address suggestions.' : 'Google answered with no suggestions.');
            }).catch(function (err) { finish('bad', 'Google refused the search: ' + (err && err.message ? err.message : err)); });
        };
        if (window.google && google.maps && google.maps.importLibrary) { run(); return; }
        window.bssMapsTestReady = run;
        var s = document.createElement('script');
        s.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key) + '&loading=async&libraries=places&callback=bssMapsTestReady';
        s.async = true;
        s.onerror = function () { finish('bad', 'The Google Maps script could not load.'); };
        document.head.appendChild(s);
    }, false);

    // Activation orders: add / remove lines, port fields, SIM type, Check buttons, total (docs/portal-activation-spec.md).
    var order = document.querySelector('form[data-order]');
    if (order) {
        var box = order.querySelector('[data-lines]');
        var tpl = order.querySelector('template[data-line-template]');
        var addBtn = order.querySelector('[data-add-line]');
        var money = function (c) { return '$' + (c / 100).toFixed(2); };
        var renumber = function () {
            var lines = box.querySelectorAll('[data-line]');
            lines.forEach(function (l, n) { var t = l.querySelector('[data-line-title]'); if (t) { t.textContent = 'Line ' + (n + 1); } });
            if (addBtn) { addBtn.hidden = lines.length >= 10; }
            var total = 0;
            box.querySelectorAll('select[data-plan]').forEach(function (s) { var o = s.options[s.selectedIndex]; total += o ? parseInt(o.getAttribute('data-price') || '0', 10) : 0; });
            var t = order.querySelector('[data-total]');
            if (t) { t.textContent = lines.length + ' line' + (lines.length === 1 ? '' : 's') + ' · Retail ' + money(total); }
        };
        var sync = function (l) {
            var type = l.querySelector('[data-type]'), port = l.querySelector('[data-port]');
            if (type && port) { port.hidden = type.value !== 'port'; }
            var same = l.querySelector('[data-same]'), owner = l.querySelector('[data-port-owner]');
            if (same && owner) { owner.hidden = same.checked; }
            var esim = l.querySelector('[data-esim]'), sim = l.querySelector('[data-sim-field]'), opt = l.querySelector('[data-imei-optional]');
            if (esim && sim) { sim.hidden = esim.value === '1'; }
            if (esim && opt) { opt.textContent = esim.value === '1' ? '' : '(optional)'; }
        };
        var next = box.querySelectorAll('[data-line]').length;
        if (addBtn && tpl) {
            addBtn.addEventListener('click', function () {
                if (box.querySelectorAll('[data-line]').length >= 10) { return; }
                var html = tpl.innerHTML.replace(/__I__/g, String(next++));
                var wrap = document.createElement('div');
                wrap.innerHTML = html;
                var l = wrap.firstElementChild;
                box.appendChild(l);
                sync(l);
                renumber();
            });
        }
        box.addEventListener('click', function (e) {
            var rm = e.target.closest('[data-remove-line]');
            if (rm && box.querySelectorAll('[data-line]').length > 1) { rm.closest('[data-line]').remove(); renumber(); return; }
            var chk = e.target.closest('[data-check]');
            if (!chk) { return; }
            var l = chk.closest('[data-line]'), what = chk.getAttribute('data-check');
            var out = l.querySelector('[data-check-result="' + what + '"]');
            var fd = new FormData();
            fd.append('_token', order.querySelector('input[name=_token]').value);
            fd.append('what', what);
            fd.append('carrier', l.querySelector('[data-carrier]').value);
            fd.append('iccid', (l.querySelector('[data-iccid]') || {}).value || '');
            if (what === 'port') { fd.append('number', l.querySelector('[data-port-number]').value); }
            out.className = 'hint'; out.textContent = 'Checking…';
            fetch(order.getAttribute('data-check-url'), {method: 'POST', body: fd, headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
                .then(function (r) { return r.json(); })
                .then(function (j) { out.className = 'hint ' + (j.ok ? 'check-ok' : 'check-bad'); out.textContent = j.message || (j.ok ? 'OK.' : 'Not OK.'); })
                .catch(function () { out.className = 'hint check-bad'; out.textContent = 'Check not sent: try again.'; });
        });
        box.addEventListener('change', function (e) { var l = e.target.closest('[data-line]'); if (l) { sync(l); } renumber(); });
        box.querySelectorAll('[data-line]').forEach(sync);
        renumber();
        order.addEventListener('submit', function () {
            var b = order.querySelector('button[type=submit]');
            if (b && b.getAttribute('data-submit-label')) { setTimeout(function () { b.disabled = true; b.textContent = b.getAttribute('data-submit-label'); }, 0); }
        });
    }

    // Order queue: auto refresh (remembered in this browser).
    var auto = document.querySelector('input[data-auto-refresh]');
    if (auto) {
        var key = 'bss-auto-refresh:' + location.pathname;
        try { auto.checked = localStorage.getItem(key) === '1'; } catch (e) { /* storage off */ }
        var timer = null;
        var arm = function () {
            if (timer) { clearTimeout(timer); timer = null; }
            if (auto.checked) { timer = setTimeout(function () { location.reload(); }, parseInt(auto.getAttribute('data-auto-refresh'), 10) * 1000); }
        };
        auto.addEventListener('change', function () { try { localStorage.setItem(key, auto.checked ? '1' : '0'); } catch (e) { /* storage off */ } arm(); });
        arm();
    }

    // Print buttons (eSIM QR).
    document.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-print]')) { window.print(); }
    });
})();

// Plans list: "Tick all" ticks every checkbox of the same name in its form (bulk edit, compare).
document.addEventListener('change', function (e) {
    var t = e.target;
    if (!t || !t.getAttribute || !t.hasAttribute('data-tick-all')) { return; }
    var form = t.closest('form');
    if (!form) { return; }
    form.querySelectorAll('input[type="checkbox"][name="' + t.getAttribute('data-tick-all') + '"]').forEach(function (c) { c.checked = t.checked; });
});

// Plans grid: mark changed cells, count them, ask before saving (and do not send a grid with nothing changed).
(function () {
    var form = document.querySelector('form[data-grid]');
    if (!form) { return; }
    var count = form.querySelector('[data-grid-count]');
    var value = function (el) { return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value.trim(); };
    var changed = function () { return Array.prototype.filter.call(form.querySelectorAll('[data-original]'), function (el) { return value(el) !== el.getAttribute('data-original'); }); };
    var refresh = function () {
        var list = changed();
        form.querySelectorAll('[data-original]').forEach(function (el) { el.classList.toggle('changed', list.indexOf(el) !== -1); });
        if (count) { count.textContent = list.length ? list.length + ' change(s) not saved' : 'No changes yet'; }
    };
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    form.addEventListener('submit', function (e) {
        var n = changed().length;
        if (!n) { e.preventDefault(); window.alert('Nothing changed yet.'); return; }
        if (!window.confirm('Save ' + n + ' change(s)?')) { e.preventDefault(); return; }
        // rows with nothing changed are not sent (keeps a large grid under the server's form size limit)
        var list = changed();
        form.querySelectorAll('tbody tr').forEach(function (tr) {
            var touched = list.some(function (el) { return tr.contains(el); });
            if (!touched) { tr.querySelectorAll('input, select').forEach(function (el) { el.disabled = true; }); }
        });
        form.dataset.sending = '1';
    });
    window.addEventListener('beforeunload', function (e) { if (changed().length && !form.dataset.sending) { e.preventDefault(); e.returnValue = ''; } });
}());
