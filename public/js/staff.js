/*
 * EcoMobile BSS staff site: the small page scripts, in a file (security standard: no inline scripts, so the CSP
 * needs no 'unsafe-inline' for scripts).
 * - data-confirm="Question?" on a form asks before it is sent.
 * - bssPlaces: the address search on the customer form (Google Places through eco-places.js, as in the dealer
 *   portal): picking a suggestion fills street, city, state and ZIP.
 * - form[data-maps-test]: the Google Maps Test button (Settings > Integrations). The key only works from these pages,
 *   so the browser runs one address search and the form sends the result (never the key) back.
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (e) {
        var form = e.target;
        var question = form && form.getAttribute && form.getAttribute('data-confirm');
        if (question && !window.confirm(question)) {
            e.preventDefault();
        }
    }, true);

    window.bssPlaces = function () {
        if (!window.google || !google.maps || !google.maps.places) { return; }
        var input = document.getElementById('address1');
        if (!input) { return; }
        var ac = new google.maps.places.Autocomplete(input, {types: ['address'], componentRestrictions: {country: ['us', 'pr']}});
        // Chrome ignores autocomplete="off" on addresses: an unknown value keeps its own fill away from this field.
        var noFill = function () { if (input.getAttribute('autocomplete') !== 'bss-nofill') { input.setAttribute('autocomplete', 'bss-nofill'); } };
        noFill();
        if (window.MutationObserver) { new MutationObserver(noFill).observe(input, {attributes: true, attributeFilter: ['autocomplete']}); }
        var el = function (id) { return document.getElementById(id); };
        ac.addListener('place_changed', function () {
            var part = {}, place = ac.getPlace() || {};
            (place.address_components || []).forEach(function (c) { c.types.forEach(function (t) { part[t] = c; }); });
            var g = function (t, short) { return part[t] ? (short ? part[t].short_name : part[t].long_name) : ''; };
            input.value = [g('street_number'), g('route')].filter(Boolean).join(' ') || input.value;
            if (g('subpremise') && el('address2') && !el('address2').value) { el('address2').value = g('subpremise'); }
            el('city').value = g('locality') || g('sublocality') || g('neighborhood') || g('postal_town') || el('city').value;
            var st = g('administrative_area_level_1', true) || (g('country', true) === 'PR' ? 'PR' : '');
            if (st) { el('state').value = st; }
            el('zip').value = g('postal_code') || el('zip').value;
        });
    };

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
})();
