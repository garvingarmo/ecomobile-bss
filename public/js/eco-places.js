/*
 * EcoMobile address search (release 3.8c).
 *
 * Loads Google Maps the recommended way (loading=async, importLibrary) and puts a
 * drop-in replacement for the retired google.maps.places.Autocomplete in its place,
 * built on the Places API (New): AutocompleteSuggestion + Place.fetchFields.
 * Pages keep their own code unchanged: new google.maps.places.Autocomplete(input,
 * {types: [...]}), .addListener('place_changed', fn), .getPlace().address_components
 * with long_name / short_name / types, exactly as before.
 *
 * Use on a page (replaces the old maps.googleapis.com script tag):
 *   <script src="/assets/js/eco-places.js" data-key="KEY" data-callback="initAutocomplete" async defer></script>
 *
 * If the new API cannot load, the original Google class is kept, so address search
 * never stops working because of this file.
 */
(function () {
    'use strict';

    var script = document.currentScript || (function () {
        var all = document.querySelectorAll('script[src*="eco-places.js"]');
        return all[all.length - 1];
    })();
    var KEY = script && script.getAttribute('data-key');
    var CALLBACK = (script && script.getAttribute('data-callback')) || 'initAutocomplete';
    if (!KEY) { return; }

    function runPageCallback() {
        var fn = window[CALLBACK];
        if (typeof fn === 'function') {
            try { fn(); } catch (e) { if (window.console) { console.error('Address search setup failed:', e); } }
        }
    }

    // ---- styles for the suggestion list (looks like Google's own) ----
    function addStyles() {
        if (document.getElementById('eco-places-css')) { return; }
        var css = document.createElement('style');
        css.id = 'eco-places-css';
        css.textContent =
            '.eco-pac{position:absolute;z-index:100000;background:#fff;border:1px solid #d9d9d9;border-top:0;' +
            'box-shadow:0 2px 6px rgba(0,0,0,.25);font-family:inherit;font-size:13px;box-sizing:border-box;display:none}' +
            '.eco-pac-item{padding:6px 10px;cursor:pointer;line-height:1.4;color:#333;border-top:1px solid #e6e6e6;' +
            'white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
            '.eco-pac-item:first-child{border-top:0}' +
            '.eco-pac-item.on,.eco-pac-item:hover{background:#ebf2fe}' +
            '.eco-pac-main{font-weight:600;color:#000}' +
            '.eco-pac-foot{padding:3px 8px;text-align:right;font-size:11px;color:#70757a;border-top:1px solid #e6e6e6}';
        document.head.appendChild(css);
    }

    // ---- the replacement class ----
    function install(lib) {
        var AutocompleteSuggestion = lib.AutocompleteSuggestion;
        var AutocompleteSessionToken = lib.AutocompleteSessionToken;
        if (!AutocompleteSuggestion || !AutocompleteSessionToken) { return false; }

        function EcoAutocomplete(input, opts) {
            this.input = input;
            this.opts = opts || {};
            this.place = {};
            this.listeners = {};
            this.items = [];
            this.active = -1;
            this.seq = 0;
            this.token = new AutocompleteSessionToken();
            this.regions = ['us'];
            var cr = this.opts.componentRestrictions;
            if (cr && cr.country) { this.regions = [].concat(cr.country); }
            this.build();
        }

        EcoAutocomplete.prototype.build = function () {
            var self = this, input = this.input;
            addStyles();
            input.setAttribute('autocomplete', 'off');
            this.box = document.createElement('div');
            this.box.className = 'eco-pac';
            document.body.appendChild(this.box);

            var timer = null;
            input.addEventListener('input', function () {
                clearTimeout(timer);
                timer = setTimeout(function () { self.search(input.value); }, 200);
            });
            input.addEventListener('keydown', function (e) {
                if (self.box.style.display !== 'block') { return; }
                if (e.key === 'ArrowDown') { e.preventDefault(); self.highlight(self.active + 1); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); self.highlight(self.active - 1); }
                else if (e.key === 'Enter') {
                    // like Google's version: Enter picks a suggestion and does not submit the form
                    e.preventDefault();
                    self.choose(self.active >= 0 ? self.active : 0);
                } else if (e.key === 'Escape') { self.hide(); }
            });
            input.addEventListener('blur', function () { setTimeout(function () { self.hide(); }, 200); });
            window.addEventListener('resize', function () { self.position(); });
            window.addEventListener('scroll', function () { self.position(); }, true);
        };

        EcoAutocomplete.prototype.position = function () {
            if (this.box.style.display !== 'block') { return; }
            var r = this.input.getBoundingClientRect();
            this.box.style.left = (r.left + window.pageXOffset) + 'px';
            this.box.style.top = (r.bottom + window.pageYOffset) + 'px';
            this.box.style.width = r.width + 'px';
        };

        EcoAutocomplete.prototype.hide = function () { this.box.style.display = 'none'; this.active = -1; };

        EcoAutocomplete.prototype.highlight = function (i) {
            var nodes = this.box.querySelectorAll('.eco-pac-item');
            if (!nodes.length) { return; }
            i = (i + nodes.length) % nodes.length;
            for (var n = 0; n < nodes.length; n++) { nodes[n].classList.toggle('on', n === i); }
            this.active = i;
        };

        EcoAutocomplete.prototype.search = function (text) {
            var self = this, mine = ++this.seq;
            text = (text || '').trim();
            if (text.length < 3) { this.hide(); return; }
            AutocompleteSuggestion.fetchAutocompleteSuggestions({
                input: text,
                sessionToken: this.token,
                includedRegionCodes: this.regions
            }).then(function (res) {
                if (mine !== self.seq) { return; } // an older search finished late
                self.items = (res.suggestions || []).filter(function (s) { return s.placePrediction; });
                self.render();
            }).catch(function (e) {
                if (window.console) { console.warn('Address suggestions failed:', e && e.message ? e.message : e); }
                self.hide();
            });
        };

        EcoAutocomplete.prototype.render = function () {
            var self = this;
            this.box.innerHTML = '';
            if (!this.items.length) { this.hide(); return; }
            this.items.forEach(function (s, i) {
                var p = s.placePrediction;
                var row = document.createElement('div');
                row.className = 'eco-pac-item';
                var main = document.createElement('span');
                main.className = 'eco-pac-main';
                main.textContent = p.mainText ? p.mainText.text : p.text.text;
                row.appendChild(main);
                if (p.secondaryText && p.secondaryText.text) {
                    row.appendChild(document.createTextNode(' ' + p.secondaryText.text));
                }
                row.addEventListener('mousedown', function (e) { e.preventDefault(); self.choose(i); });
                self.box.appendChild(row);
            });
            var foot = document.createElement('div');
            foot.className = 'eco-pac-foot';
            foot.textContent = 'powered by Google';
            this.box.appendChild(foot);
            this.box.style.display = 'block';
            this.active = -1;
            this.position();
        };

        EcoAutocomplete.prototype.choose = function (i) {
            var self = this, s = this.items[i];
            if (!s) { return; }
            var p = s.placePrediction;
            this.input.value = p.text.text;
            this.hide();
            var place = p.toPlace();
            place.fetchFields({ fields: ['addressComponents', 'formattedAddress', 'location', 'displayName', 'types'] })
                .then(function () {
                    self.place = {
                        address_components: (place.addressComponents || []).map(function (c) {
                            return { long_name: c.longText, short_name: c.shortText, types: c.types };
                        }),
                        formatted_address: place.formattedAddress,
                        name: place.displayName,
                        place_id: place.id,
                        types: place.types,
                        geometry: { location: place.location }
                    };
                    self.token = new AutocompleteSessionToken(); // a session ends with the chosen place
                    self.fire('place_changed');
                })
                .catch(function (e) {
                    if (window.console) { console.warn('Address details failed:', e && e.message ? e.message : e); }
                });
        };

        EcoAutocomplete.prototype.fire = function (name) {
            (this.listeners[name] || []).slice().forEach(function (fn) {
                try { fn(); } catch (e) { if (window.console) { console.error(e); } }
            });
        };

        // the parts of Google's class that pages use
        EcoAutocomplete.prototype.addListener = function (name, fn) {
            var list = (this.listeners[name] = this.listeners[name] || []);
            list.push(fn);
            return { remove: function () { var k = list.indexOf(fn); if (k >= 0) { list.splice(k, 1); } } };
        };
        EcoAutocomplete.prototype.getPlace = function () { return this.place; };
        EcoAutocomplete.prototype.setFields = function () {};
        EcoAutocomplete.prototype.setTypes = function () {};
        EcoAutocomplete.prototype.setBounds = function () {};
        EcoAutocomplete.prototype.bindTo = function () {};
        EcoAutocomplete.prototype.setOptions = function (o) {
            if (o && o.componentRestrictions && o.componentRestrictions.country) { this.regions = [].concat(o.componentRestrictions.country); }
        };
        EcoAutocomplete.prototype.setComponentRestrictions = function (cr) {
            if (cr && cr.country) { this.regions = [].concat(cr.country); }
        };

        window.google.maps.places = window.google.maps.places || {};
        window.google.maps.places.Autocomplete = EcoAutocomplete;
        return true;
    }

    // ---- load Google Maps the recommended way ----
    window.__ecoPlacesReady = function () {
        var done = function () { runPageCallback(); };
        if (!window.google || !google.maps || typeof google.maps.importLibrary !== 'function') { done(); return; }
        google.maps.importLibrary('places').then(function (lib) {
            try { install(lib); } catch (e) { if (window.console) { console.warn('Address search fallback:', e); } }
            done();
        }).catch(function (e) {
            if (window.console) { console.warn('Places library failed to load:', e); }
            done();
        });
    };

    var s = document.createElement('script');
    s.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(KEY) +
        '&loading=async&libraries=places&callback=__ecoPlacesReady';
    s.async = true;
    document.head.appendChild(s);
})();
