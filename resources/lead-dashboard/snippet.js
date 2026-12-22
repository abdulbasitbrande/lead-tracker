/*
 * Lead Dashboard snippet (docs/lead-dashboards.md). Sends this page's lead forms to the client's lead
 * dashboard with the visitor's UTM tags, ad click IDs, landing page and referrer.
 *
 * With a field list saved in the CRM (dashboard → Connect landing pages): the page's own form is left alone.
 * When it is submitted, the listed fields are read and a copy is sent to the dashboard in the background.
 * Forms without any of the listed fields (search, newsletter) are ignored.
 * HubSpot embedded forms draw inside an iframe the page cannot listen to: their own "form submitted" message
 * (hsFormCallback / onFormSubmit, sent once HubSpot's checks pass) is read instead, with the same field list.
 *
 * Without a field list:
 *   <script src=".../snippet.js" async></script>              forms marked data-lead-dashboard
 *   <script src=".../snippet.js" data-forms="all" async></script>   every form on the page
 *   data-mode="passive" (on the script or a form): send a copy and let the form submit as before
 *   On a form: data-redirect="/thank-you", data-success-message="Thanks!"
 */
(function () {
    'use strict';
    var ENDPOINT = __ENDPOINT__, PARAMS = __PARAMS__, KEY = __STORAGE_KEY__, TTL = 7776000000; // 90 days
    // From the CRM: [{ field: "your-name", as: "name" }, …] and an optional CSS selector for the forms
    var FIELDS = __FIELDS__, FORM = __FORM__;
    var mapped = FIELDS.length > 0;
    var script = document.currentScript || {};
    var opts = script.dataset || {};
    var selector = opts.forms === 'all' ? 'form' : (opts.forms || FORM || (mapped ? 'form' : 'form[data-lead-dashboard]'));

    // Attribution: a visit with ad tags replaces the saved one; a visit without keeps it for 90 days
    var saved = null;
    try { saved = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { saved = null; }
    if (saved && (!saved.t || Date.now() - saved.t > TTL)) { saved = null; }
    // Tags in the link, matched loosely: ?leadsource=, ?LeadSource= and ?lead_source= are all "leadsource"
    var loose = function (k) { return String(k).toLowerCase().replace(/[^a-z0-9]/g, ''); };
    var query = {}, current = {}, tagged = false;
    new URLSearchParams(location.search).forEach(function (v, k) { if (v && !query[loose(k)]) { query[loose(k)] = v; } });
    PARAMS.forEach(function (k) { var v = query[loose(k)]; if (v) { current[k] = v.slice(0, 255); tagged = true; } });
    var ref = document.referrer || '', external = ref && ref.indexOf(location.host) === -1;
    if (tagged || !saved) {
        saved = { t: Date.now(), p: tagged ? current : {}, referrer: external ? ref.slice(0, 500) : '' };
        try { localStorage.setItem(KEY, JSON.stringify(saved)); } catch (e) { /* private mode */ }
    }

    // The visitor's journey on this site (pages with this script): first page and time, visits (a gap of 30 minutes
    // starts a new one), the last pages opened (address without its query, and title). Sent with the lead as _visit.
    var JKEY = KEY + '_j', loaded = Date.now(), journey = null;
    // The page's address without its query, and /index.html as / (the same page)
    var here = (location.origin + location.pathname.replace(/\/index\.(html?|php)$/i, '/')).slice(0, 300);
    try { journey = JSON.parse(localStorage.getItem(JKEY) || 'null'); } catch (e) { journey = null; }
    if (!journey || !journey.f || loaded - journey.f > TTL || !Array.isArray(journey.p)) {
        journey = { f: loaded, fp: here, v: 0, l: 0, p: [] };
    }
    if (loaded - (journey.l || 0) > 1800000) { journey.v = (journey.v || 0) + 1; }
    journey.l = loaded;
    var last = journey.p[journey.p.length - 1];
    if (last && last.u === here) { last.at = loaded; } // a reload: the same page, not another one
    else { journey.p.push({ u: here, t: String(document.title || '').slice(0, 120), at: loaded }); }
    journey.p = journey.p.slice(-15);
    try { localStorage.setItem(JKEY, JSON.stringify(journey)); } catch (e) { /* private mode */ }

    function visit() {
        var tz = '';
        try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { tz = ''; }
        return JSON.stringify({
            first_seen: journey.f, first_page: journey.fp, visits: journey.v,
            pages: journey.p.map(function (x) { return { url: x.u, title: x.t, at: x.at }; }),
            on_page: Math.round((Date.now() - loaded) / 1000),
            screen: window.screen ? screen.width + 'x' + screen.height : '',
            language: navigator.language || '', timezone: tz
        });
    }

    function payload(data) {
        var fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData) && data) { Object.keys(data).forEach(function (k) { fd.append(k, data[k]); }); }
        PARAMS.forEach(function (k) { if (!fd.get(k) && saved.p && saved.p[k]) { fd.set(k, saved.p[k]); } });
        if (!fd.get('landing_page_url')) { fd.set('landing_page_url', location.href.slice(0, 500)); }
        if (!fd.get('referrer') && (saved.referrer || external)) { fd.set('referrer', saved.referrer || ref.slice(0, 500)); }
        if (!fd.get('_visit')) { try { fd.set('_visit', visit()); } catch (e) { /* not sent */ } }
        fd.set('_format', 'json');
        return fd;
    }

    function send(data) {
        return fetch(ENDPOINT, { method: 'POST', body: payload(data), headers: { 'Accept': 'application/json' }, keepalive: true })
            .then(function (r) { return r.json().catch(function () { return { ok: false }; }).then(function (d) { d.ok = r.ok && d.ok; return d; }); });
    }

    // Hidden field people never fill; bots that fill it are dropped by the dashboard
    function prepare(form) {
        if (form.__leadDashboard || !isLeadForm(form)) { return; }
        form.__leadDashboard = true;
        if (!form.querySelector('[name="_hp"]')) {
            var hp = document.createElement('input');
            hp.type = 'text'; hp.name = '_hp'; hp.tabIndex = -1; hp.autocomplete = 'off';
            hp.setAttribute('aria-hidden', 'true');
            hp.style.cssText = 'position:absolute!important;left:-9999px!important;width:1px;height:1px;opacity:0';
            form.appendChild(hp);
        }
    }

    function message(form, cls, text) {
        var box = form.querySelector('.' + cls) || document.createElement('div');
        box.className = cls; box.setAttribute('role', cls === 'ld-error' ? 'alert' : 'status');
        box.style.cssText = 'margin-top:12px;font-size:14px;color:' + (cls === 'ld-error' ? '#b91c1c' : '#047857');
        box.textContent = text;
        if (!box.parentNode) { form.appendChild(box); }
        return box;
    }

    // Values of one field of the form, by its name (or id): checkbox / radio groups and multi-selects joined
    function valueOf(form, name) {
        var els = [];
        try { els = form.querySelectorAll('[name="' + (window.CSS && CSS.escape ? CSS.escape(name) : name) + '"]'); } catch (e) { els = []; }
        if (!els.length) { var byId = document.getElementById(name); els = byId && form.contains(byId) ? [byId] : []; }
        var out = [];
        Array.prototype.forEach.call(els, function (el) {
            if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) { return; }
            if (el.tagName === 'SELECT' && el.multiple) { Array.prototype.forEach.call(el.selectedOptions, function (o) { if (o.value) { out.push(o.value); } }); return; }
            if (el.value && String(el.value).trim()) { out.push(String(el.value).trim()); }
        });
        return { found: els.length > 0, value: out.join(', ') };
    }

    // "form_fields[budget]" → "budget", "beds[]" → "beds": readable on the lead, and safe inside extra[…]
    function label(name) {
        var n = String(name).replace(/\[\]$/, ''), m = n.match(/\[([^\[\]]+)\]$/);
        return (m ? m[1] : n).replace(/[\[\]]/g, ' ').trim() || 'field';
    }

    // With a field list, only forms that have one of the listed fields are lead forms
    function isLeadForm(form) {
        return !mapped || FIELDS.some(function (f) { return valueOf(form, f.field).found; });
    }

    // The number typed in the form's phone box, with its country code when a country picker (intl-tel-input) shows
    // it beside the box: for pages that fill their "full number" field only when the number passes their own check
    function telNumber(form) {
        var tels = form.querySelectorAll('input[type="tel"]');
        for (var i = 0; i < tels.length; i++) {
            var el = tels[i], v = String(el.value || '').trim();
            if (!v) { continue; }
            var lib = window.intlTelInputGlobals || window.intlTelInput, iti = null;
            try { iti = lib && lib.getInstance ? lib.getInstance(el) : null; } catch (e) { iti = null; }
            var full = '';
            try { full = iti && iti.getNumber ? String(iti.getNumber() || '') : ''; } catch (e) { full = ''; }
            if (full.replace(/\D/g, '').length >= 6) { return full; }
            if (!/^(\+|00)/.test(v)) {
                var wrap = el.closest ? el.closest('.iti') : null, dial = wrap ? wrap.querySelector('.iti__selected-dial-code') : null;
                if (dial && /^\+\d+$/.test(dial.textContent.trim())) { v = dial.textContent.trim() + ' ' + v; }
            }
            return v;
        }
        return '';
    }

    // The listed fields, as the dashboard names them; null when none of them is there. read(name) → { found, value }
    function pick(read) {
        var data = {}, found = false, filled = false;
        FIELDS.forEach(function (f) {
            var r = read(f.field);
            if (r.found) { found = true; }
            if (!r.value) { return; }
            filled = true;
            var key = f.as === 'extra' ? 'extra[' + label(f.field) + ']' : f.as;
            if (data[key] && (key === 'phone' || key === 'email')) { return; } // the first one listed wins
            data[key] = data[key] ? data[key] + ' ' + r.value : r.value;
        });
        return found && filled ? data : null;
    }

    // The listed fields of this form; null when the form has none of them
    function collect(form) {
        var data = pick(function (name) { return valueOf(form, name); });
        if (!data) { return null; }
        // The phone field on the list was empty: the number the visitor typed
        if (!data.phone) { var tel = telNumber(form); if (tel) { data.phone = tel; } }
        var hp = form.querySelector('[name="_hp"]');
        if (hp && hp.value) { data._hp = hp.value; }
        try { data._form = formLabel(form); } catch (e) { /* not sent */ }
        return data;
    }

    // Which form on the page sent the lead, shown on it ("Popup: Get a quote", "Footer", "Form 2"): where the form
    // sits (a popup, the footer, the header) and its own name (data-lead-form, Elementor's form name, aria-label, id)
    function baseLabel(form) {
        var clean = function (v) { return v ? String(v).replace(/\s+/g, ' ').trim() : ''; };
        var attr = function (n) { return clean(form.getAttribute && form.getAttribute(n)); };
        var inside = function (sel) {
            try { var el = form.closest ? form.closest(sel) : null; return !!el && el !== document.body && el !== document.documentElement; } catch (e) { return false; }
        };
        var place = inside('.elementor-popup-modal, .elementor-location-popup, dialog, [role="dialog"], [aria-modal="true"], .modal, .popup, .pum, [class*="popup"], [id*="popup"]') ? 'Popup'
            : inside('footer, [role="contentinfo"], [class*="footer"], [id*="footer"]') ? 'Footer'
            : inside('header, [role="banner"]') ? 'Header' : '';
        var hidden = form.querySelector && form.querySelector('input[type="hidden"][name="form_name"]');
        var own = attr('data-lead-form') || attr('name') || clean(hidden && hidden.value) || attr('aria-label') || attr('id');
        return own && place ? place + ': ' + own : (own || place);
    }
    function formLabel(form) {
        var forms = [];
        try { forms = Array.prototype.slice.call(document.querySelectorAll(selector)).filter(isLeadForm); } catch (e) { /* bad selector */ }
        if (forms.indexOf(form) < 0) { forms.push(form); }
        var base = baseLabel(form);
        if (!base) { return 'Form ' + (forms.indexOf(form) + 1); }
        // Two forms that would read the same (both "New Form"): numbered in page order
        var same = forms.filter(function (f) { return f === form || baseLabel(f) === base; });
        return (same.length > 1 ? base + ' ' + (same.indexOf(form) + 1) : base).slice(0, 120);
    }
    // The whole form as posted, plus which form it is (unless the form has its own _form field)
    function formData(form) {
        var fd = new FormData(form);
        if (!fd.get('_form')) { try { fd.set('_form', formLabel(form)); } catch (e) { /* not sent */ } }
        return fd;
    }

    function beacon(data) {
        var body = payload(data);
        if (!(navigator.sendBeacon && navigator.sendBeacon(ENDPOINT, body))) { send(data); }
    }

    function prepareAll() {
        try { Array.prototype.forEach.call(document.querySelectorAll(selector), prepare); } catch (e) { /* bad selector */ }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', prepareAll); } else { prepareAll(); }
    // Forms added later (popups, page builders)
    document.addEventListener('focusin', function (e) { var f = e.target && e.target.form; if (f && f.matches && f.matches(selector)) { prepare(f); } });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.matches || !form.matches(selector)) { return; }
        // A HubSpot form drawn straight into the page: its onFormSubmit message (below) sends it once it passes
        if (mapped && isHubSpot(form)) { return; }
        prepare(form);

        if (mapped) {
            // The page's own form carries on exactly as before; a copy of the listed fields goes to the dashboard.
            // Read now, and again once the page's own submit handlers have run: many fill fields on submit (a phone
            // number with its country code, a full name). The later read wins; the early one covers fields a
            // handler clears. Sent from the form's own listener (after the page's), or a moment later if a handler
            // stopped the event.
            var early = collect(form);
            if (!early) { return; }
            var done = false;
            var late = function () {
                if (done) { return; }
                done = true;
                form.removeEventListener('submit', late);
                var data = collect(form) || {};
                Object.keys(early).forEach(function (k) { if (!data[k]) { data[k] = early[k]; } });
                var sig = JSON.stringify(data);
                if (form.__leadSent === sig && Date.now() - form.__leadSentAt < 10000) { return; } // double click
                form.__leadSent = sig; form.__leadSentAt = Date.now();
                beacon(data);
                if (window.dataLayer && window.dataLayer.push) { window.dataLayer.push({ event: 'lead_dashboard_submit' }); }
            };
            form.addEventListener('submit', late);
            setTimeout(late, 0);
            return;
        }

        var mode = form.getAttribute('data-mode') || opts.mode || 'capture';

        if (mode === 'passive') {
            // The form carries on as before; a copy goes to the dashboard (survives the page changing)
            var copy = payload(formData(form));
            if (!(navigator.sendBeacon && navigator.sendBeacon(ENDPOINT, copy))) { send(formData(form)); }
            return;
        }

        e.preventDefault();
        if (form.__leadBusy) { return; }
        form.__leadBusy = true;
        var buttons = form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])');
        Array.prototype.forEach.call(buttons, function (b) { b.disabled = true; });
        var err = form.querySelector('.ld-error'); if (err) { err.remove(); }

        send(formData(form)).then(function (d) {
            if (!d.ok) { message(form, 'ld-error', d.message || 'Something went wrong. Please try again.'); return; }
            form.dispatchEvent(new CustomEvent('lead-dashboard:success', { bubbles: true, detail: d }));
            if (window.dataLayer && window.dataLayer.push) { window.dataLayer.push({ event: 'lead_dashboard_submit' }); }
            var redirect = form.getAttribute('data-redirect');
            if (redirect) { location.href = redirect; return; }
            var done = message(form, 'ld-success', form.getAttribute('data-success-message') || d.message || 'Thank you. We will be in touch shortly.');
            form.parentNode.insertBefore(done, form);
            form.reset(); form.style.display = 'none';
        }).catch(function () {
            message(form, 'ld-error', 'Could not send. Please check your connection and try again.');
        }).then(function () {
            form.__leadBusy = false;
            Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; });
        });
    }, true); // capture: runs before page builders' own submit handlers, which may stop the event

    // HubSpot forms (hbspt.forms.create) say on this window when one is submitted, with every field's value
    function isHubSpot(form) {
        return /(^|\s)hs-form(\s|$)/.test(form.className || '') || /^hsForm_/.test(form.id || '');
    }
    var hsLast = '', hsLastAt = 0;
    window.addEventListener('message', function (e) {
        var m = e.data;
        if (!mapped || !m || typeof m !== 'object' || m.type !== 'hsFormCallback' || m.eventName !== 'onFormSubmit' || !Array.isArray(m.data)) { return; }
        var values = {};
        m.data.forEach(function (f) {
            if (!f || typeof f.name !== 'string') { return; }
            var v = Array.isArray(f.value) ? f.value.join(', ') : String(f.value == null ? '' : f.value).replace(/;/g, ', ');
            if (v.trim()) { values[f.name] = (values[f.name] ? values[f.name] + ', ' : '') + v.trim(); }
        });
        var data = pick(function (name) {
            return { found: Object.prototype.hasOwnProperty.call(values, name) || m.data.some(function (f) { return f && f.name === name; }), value: values[name] || '' };
        });
        if (!data) { return; }
        var hsForm = null;
        try { hsForm = m.id ? document.querySelector('form[data-form-id="' + String(m.id).replace(/[^A-Za-z0-9\-]/g, '') + '"]') : null; } catch (e) { /* not found */ }
        data._form = hsForm ? formLabel(hsForm) : 'HubSpot form';
        var sig = JSON.stringify(data);
        if (sig === hsLast && Date.now() - hsLastAt < 10000) { return; } // the same form told twice
        hsLast = sig; hsLastAt = Date.now();
        beacon(data);
        if (window.dataLayer && window.dataLayer.push) { window.dataLayer.push({ event: 'lead_dashboard_submit' }); }
    });

    // For custom-built pages: LeadDashboard.submit({ name: '…', email: '…', phone: '…' }).then(…)
    window.LeadDashboard = { submit: send, attribution: function () { return saved; } };
})();
