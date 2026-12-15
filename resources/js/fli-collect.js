/*
 * FLI website snippet. FynnHub serves it per site with its configuration
 * (site key, collection endpoint, running experiments) filled in at the
 * end. It reports page views, call-to-action clicks
 * ([data-fli-cta]), form starts, submissions and abandonment (form keys and
 * field names only, never what was typed) and A/B experiment views.
 *
 * Visitors are counted per browser session unless the site records consent
 * (data-consent="granted" on the script tag, or FLI.consent(true)); then a
 * random visitor ID is kept in localStorage. Global Privacy Control turns
 * that off. No cookies are set.
 */
(function (config) {
    'use strict';

    if (!config || (window.FLI && window.FLI.loaded)) {
        return;
    }

    var script = document.currentScript;
    var sessionMinutes = 30;
    var queue = [];
    var timer = null;
    var lastPath = null;
    var privacyControl = navigator.globalPrivacyControl === true;

    function read(area, key) {
        try {
            return window[area].getItem(key);
        } catch (error) {
            return null;
        }
    }

    function write(area, key, value) {
        try {
            if (value === null) {
                window[area].removeItem(key);
            } else {
                window[area].setItem(key, value);
            }
        } catch (error) {
            // Storage may be unavailable (private mode, blocked); counting goes on per page.
        }
    }

    var consent = !privacyControl && ((script && script.getAttribute('data-consent') === 'granted') || read('localStorage', 'fli_consent') === 'granted');

    function randomId() {
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);

        return Array.prototype.map.call(bytes, function (byte) {
            return ('0' + byte.toString(16)).slice(-2);
        }).join('');
    }

    var pageVisitor = null;

    function visitorId() {
        var id = (consent ? read('localStorage', 'fli_vid') : null) || read('sessionStorage', 'fli_vid') || pageVisitor || randomId();

        pageVisitor = id;
        write('sessionStorage', 'fli_vid', id);

        if (consent) {
            write('localStorage', 'fli_vid', id);
        }

        return id;
    }

    var pageSession = null;

    function sessionId() {
        var now = Date.now();
        var last = parseInt(read('sessionStorage', 'fli_seen') || '0', 10);
        var id = read('sessionStorage', 'fli_sid') || pageSession;

        if (!id || (last > 0 && now - last > sessionMinutes * 60000)) {
            id = randomId();
        }

        pageSession = id;
        write('sessionStorage', 'fli_sid', id);
        write('sessionStorage', 'fli_seen', String(now));

        return id;
    }

    function flush() {
        clearTimeout(timer);
        timer = null;

        while (queue.length) {
            var body = JSON.stringify({ site: config.site, events: queue.splice(0, 20) });
            var sent = false;

            if (navigator.sendBeacon) {
                try {
                    sent = navigator.sendBeacon(config.endpoint, new Blob([body], { type: 'text/plain' }));
                } catch (error) {
                    sent = false;
                }
            }

            if (!sent && window.fetch) {
                window.fetch(config.endpoint, { method: 'POST', body: body, mode: 'no-cors', keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'text/plain' } })
                    .catch(function () {});
            }
        }
    }

    function send(type, fields) {
        var event = { type: type, visitor: visitorId(), session: sessionId(), path: window.location.pathname };

        Object.keys(fields || {}).forEach(function (key) {
            if (fields[key] !== null && fields[key] !== undefined && fields[key] !== '') {
                event[key] = fields[key];
            }
        });

        queue.push(event);

        if (queue.length >= 20) {
            flush();
        } else if (!timer) {
            timer = setTimeout(flush, 1000);
        }
    }

    function campaign() {
        var parameters = new URLSearchParams(window.location.search);
        var found = {};
        var any = false;

        ['source', 'medium', 'campaign', 'content', 'term'].forEach(function (name) {
            var value = parameters.get('utm_' + name);

            if (value) {
                found[name] = value.slice(0, 150);
                any = true;
            }
        });

        return any ? found : null;
    }

    function pageView() {
        if (window.location.pathname === lastPath) {
            return;
        }

        lastPath = window.location.pathname;
        send('page_view', { utm: campaign(), referrer: document.referrer || null });
    }

    /* Calls to action: any element with data-fli-cta="label". */
    document.addEventListener('click', function (event) {
        var element = event.target && event.target.closest ? event.target.closest('[data-fli-cta]') : null;

        if (element) {
            send('cta_click', { label: (element.getAttribute('data-fli-cta') || element.textContent || '').trim().slice(0, 150) });
        }
    }, true);

    /* Forms: keyed by data-fli-form, else id or name; data-fli-ignore leaves one out. */
    var forms = [];

    function formState(form, start) {
        if (!form || form.tagName !== 'FORM' || form.hasAttribute('data-fli-ignore')) {
            return null;
        }

        var key = form.getAttribute('data-fli-form') || form.getAttribute('id') || form.getAttribute('name');

        if (!key) {
            return null;
        }

        for (var index = 0; index < forms.length; index++) {
            if (forms[index].form === form) {
                return forms[index];
            }
        }

        if (!start) {
            return null;
        }

        var state = { form: form, key: key.slice(0, 100), field: null, submitted: false, abandoned: false };
        forms.push(state);
        send('form_start', { form: state.key });

        return state;
    }

    function fieldUsed(event) {
        var field = event.target;
        var state = field && field.form ? formState(field.form, event.type !== 'focusin') : null;

        if (state && field.name) {
            state.field = String(field.name).slice(0, 150);
        }
    }

    document.addEventListener('input', fieldUsed, true);
    document.addEventListener('change', fieldUsed, true);
    document.addEventListener('focusin', fieldUsed, true);

    document.addEventListener('submit', function (event) {
        var state = formState(event.target, true);

        if (state && !state.submitted) {
            state.submitted = true;
            send('form_submit', { form: state.key });
            flush();
        }
    }, true);

    window.addEventListener('pagehide', function () {
        forms.forEach(function (state) {
            if (!state.submitted && !state.abandoned) {
                state.abandoned = true;
                send('form_abandon', { form: state.key, label: state.field });
            }
        });
        flush();
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            flush();
        }
    });

    /*
     * Experiments: each visitor gets a stable variant, set as
     * data-fli-<experiment>="<variant>" on <html> for CSS to show the right
     * content. The visit counts once the page shows the experiment
     * ([data-fli-experiment="<experiment>"]) or the site calls FLI.variant().
     */
    var assigned = {};
    var seen = {};

    function bucket(text) {
        var hash = 0x811c9dc5;

        for (var index = 0; index < text.length; index++) {
            hash ^= text.charCodeAt(index);
            hash = Math.imul(hash, 0x01000193) >>> 0;
        }

        return hash % 100;
    }

    (config.experiments || []).forEach(function (experiment) {
        var point = bucket(visitorId() + ':' + experiment.key);
        var total = 0;
        var chosen = experiment.variants[0].key;

        for (var index = 0; index < experiment.variants.length; index++) {
            total += experiment.variants[index].weight;

            if (point < total) {
                chosen = experiment.variants[index].key;
                break;
            }
        }

        assigned[experiment.key] = chosen;
        document.documentElement.setAttribute('data-fli-' + experiment.key, chosen);
    });

    function variant(key) {
        if (assigned[key] && !seen[key]) {
            seen[key] = true;
            send('experiment_view', { experiment: key, variant: assigned[key] });
        }

        return assigned[key] || null;
    }

    function experimentsShown() {
        var nodes = document.querySelectorAll('[data-fli-experiment]');

        for (var index = 0; index < nodes.length; index++) {
            variant(nodes[index].getAttribute('data-fli-experiment'));
        }
    }

    window.FLI = {
        loaded: true,
        consent: function (granted) {
            consent = granted === true && !privacyControl;
            write('localStorage', 'fli_consent', consent ? 'granted' : null);

            if (consent) {
                visitorId();
            } else {
                write('localStorage', 'fli_vid', null);
            }
        },
        variant: variant,
        cta: function (label) {
            send('cta_click', { label: String(label).slice(0, 150) });
        },
        flush: flush,
    };

    pageView();

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', experimentsShown);
    } else {
        experimentsShown();
    }

    var pushState = window.history.pushState;

    window.history.pushState = function () {
        var result = pushState.apply(this, arguments);
        setTimeout(function () {
            pageView();
            experimentsShown();
        }, 0);

        return result;
    };

    window.addEventListener('popstate', pageView);
})(__FLI_CONFIG__);
