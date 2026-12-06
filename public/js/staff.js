/*
 * EcoMobile BSS staff site: the small page scripts, in a file (security standard: no inline scripts, so the CSP
 * needs no 'unsafe-inline' for scripts).
 * - data-confirm="Question?" on a form asks before it is sent.
 * - bssPlaces: the address search on the customer form (Google Places through eco-places.js, as in the dealer
 *   portal): picking a suggestion fills street, city, state and ZIP.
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
})();
