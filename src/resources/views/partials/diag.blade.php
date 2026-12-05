{{-- TEMPORARY (issue #77, removed in step 3): the white-screen reporter. A classic inline script, first in the head, so it
     runs before the stylesheet and the entry module and still reports when neither loads. It sends what it sees to
     GET /__diag, which nginx answers with 204 and logs (nginx/default.conf); nothing else reads it. Plain ES5 so any
     Safari parses it; every step is in try/catch and it never throws into the page. It reads no cookie value and no
     storage value except its own last report (footy-diag-last), and not the csrf meta; every URL it reports is cut to
     origin plus path. --}}
@verbatim
<script>
(function () {
    try {
        var W = window, D = document, N = navigator, P = W.performance, STORE = 'footy-diag-last';
        var T0 = Date.now();
        var keep = [];
        var seen = {};
        var errors = [];
        var marks = { dcl: null, load: null };
        var previous = null;
        var previousSent = false;
        var lastStored = null;
        var rtFull = false;
        var probed = null;
        var probesFor = null;
        var probesAt = null;
        var probeUrls = {};
        var ID = '';
        var i;
        for (i = 0; i < 10; i++) ID += Math.floor(Math.random() * 36).toString(36);

        function ms() {
            try { return Math.round(P.now()); } catch (e) { return Date.now() - T0; }
        }
        function cut(u) {
            try {
                var a = new URL(String(u), W.location.href);
                return a.origin + a.pathname;
            } catch (e) {
                return String(u).split(/[?#]/)[0];
            }
        }
        // A lone surrogate makes encodeURIComponent throw on some engines: it becomes U+FFFD, a valid pair stays.
        function wellFormed(text) {
            return String(text).replace(/[\uD800-\uDBFF][\uDC00-\uDFFF]|[\uD800-\uDFFF]/g, function (m) { return m.length === 2 ? m : '\uFFFD'; });
        }
        function clip(s, n) {
            s = wellFormed(s)
                .replace(/([a-z][a-z0-9+.\-]*:\/\/[^\s?#]*)[?#]\S*/gi, '$1')
                .replace(/(^|[\s(\[{"'])(\/[^\s?#]*)[?#]\S*/g, '$1$2');
            if (s.length <= n) return s;
            s = s.slice(0, n);
            var last = s.charCodeAt(n - 1);
            return last >= 0xD800 && last <= 0xDBFF ? s.slice(0, n - 1) : s;
        }
        function num(v) {
            return typeof v === 'number' && isFinite(v) ? Math.round(v) : null;
        }
        function guard(fn, fallback) {
            try { return fn(); } catch (e) { return fallback; }
        }
        function within(promise, limit, fallback) {
            return new Promise(function (resolve) {
                var done = false;
                var timer = setTimeout(function () { if (!done) { done = true; resolve(fallback); } }, limit);
                try {
                    promise.then(function (v) { if (!done) { done = true; clearTimeout(timer); resolve(v); } },
                        function (e) { if (!done) { done = true; clearTimeout(timer); resolve('error:' + (e && e.name)); } });
                } catch (e) {
                    if (!done) { done = true; clearTimeout(timer); resolve('error:' + (e && e.name)); }
                }
            });
        }

        // Resource events: load on the document and error on the window, both in the capture phase (neither bubbles).
        function onResource(kind) {
            return function (e) {
                try {
                    var t = e.target;
                    if (!t || t === W || t === D || t.nodeType !== 1) return;
                    var u = t.src || t.href;
                    if (!u) return;
                    var k = cut(u);
                    var r = seen[k] || (seen[k] = {});
                    if (kind === 'load') { if (r.loadedAt == null) r.loadedAt = ms(); } else if (r.failedAt == null) r.failedAt = ms();
                } catch (x) {}
            };
        }
        D.addEventListener('load', onResource('load'), true);
        W.addEventListener('error', function (e) {
            try {
                var t = e.target;
                if (t && t !== W && t.nodeType === 1) { onResource('error')(e); return; }
                if (errors.length < 20) errors.push(clip((e.message || 'error') + ' ' + (e.filename ? cut(e.filename) : '') + ':' + (e.lineno || 0), 200));
            } catch (x) {}
        }, true);
        W.addEventListener('unhandledrejection', function (e) {
            try {
                var r = e.reason;
                if (errors.length < 20) errors.push(clip('rejection: ' + ((r && r.message) || r), 200));
            } catch (x) {}
        });
        D.addEventListener('DOMContentLoaded', function () { marks.dcl = ms(); });
        W.addEventListener('load', function () { marks.load = ms(); });

        // The buffer holds 250 entries by default; the reporter's own requests and the page's would fill it. A full buffer
        // drops entries, so the report says it (rtFull).
        guard(function () { if (P.setResourceTimingBufferSize) P.setResourceTimingBufferSize(1000); }, null);
        guard(function () { P.addEventListener('resourcetimingbufferfull', function () { rtFull = true; }); }, null);

        // The last report: one that already got its 204 (sent) is not sent again, but the unsent report it may carry is.
        previous = guard(function () {
            var last = JSON.parse(W.localStorage.getItem(STORE));
            if (last && typeof last === 'object' && last.sent === true) return last.previous || null;
            return last;
        }, null);

        function entryUrls() {
            var list = [];
            var q = 'link[rel=modulepreload],link[rel=preload][as=style],link[rel=stylesheet],script[type=module][src],script[src*="cloudflareinsights"]';
            var nodes = D.querySelectorAll(q);
            for (var n = 0; n < nodes.length; n++) {
                var el = nodes[n];
                var u = el.src || el.href;
                if (!u || !ownOrigin(cut(u))) continue;
                list.push({ url: cut(u), tag: el.tagName.toLowerCase(), rel: el.getAttribute('rel') || null });
            }
            return list;
        }
        function timing() {
            var out = {};
            var all = guard(function () { return P.getEntriesByType('resource'); }, []);
            for (var n = 0; n < all.length; n++) {
                // The probes' own fetches are in the list too: they say nothing about how the page loaded the asset.
                // Only those exact URLs go; the page's own later requests stay.
                if (probesAt !== null && probeUrls[all[n].name] && all[n].initiatorType === 'fetch' && all[n].startTime >= probesAt) continue;
                var k = cut(all[n].name);
                if (!out[k]) out[k] = all[n];
            }
            return out;
        }
        function isDiag(url) { return /\/__diag$/.test(url); }
        function sameOrigin(url) {
            return url.indexOf(W.location.origin + '/') === 0;
        }
        // The site's own requests and its analytics beacon; every other origin stays out of the report.
        function ownOrigin(url) {
            return sameOrigin(url) || url.indexOf('https://static.cloudflareinsights.com/') === 0;
        }

        function assetRecord(a, t) {
            var s = seen[a.url] || {};
            var e = t[a.url] || null;
            var done = s.loadedAt != null || s.failedAt != null || !!(e && e.responseEnd > 0);
            return {
                url: a.url, tag: a.tag, rel: a.rel,
                loadedAt: s.loadedAt == null ? null : s.loadedAt,
                failedAt: s.failedAt == null ? null : s.failedAt,
                pending: !done,
                nextHopProtocol: e ? e.nextHopProtocol || null : null,
                responseStatus: e ? num(e.responseStatus) : null,
                transferSize: e ? num(e.transferSize) : null,
                encodedBodySize: e ? num(e.encodedBodySize) : null,
                decodedBodySize: e ? num(e.decodedBodySize) : null,
                startTime: e ? num(e.startTime) : null,
                responseEnd: e ? num(e.responseEnd) : null,
                initiatorType: e ? e.initiatorType || null : null
            };
        }

        function navRecord() {
            var e = guard(function () { return P.getEntriesByType('navigation')[0]; }, null);
            if (!e) return null;
            return {
                type: e.type || null, nextHopProtocol: e.nextHopProtocol || null, responseStatus: num(e.responseStatus),
                transferSize: num(e.transferSize), encodedBodySize: num(e.encodedBodySize), responseEnd: num(e.responseEnd),
                domContentLoadedEventEnd: num(e.domContentLoadedEventEnd), loadEventEnd: num(e.loadEventEnd)
            };
        }

        function displayMode() {
            var modes = ['standalone', 'fullscreen', 'minimal-ui', 'browser'];
            for (var n = 0; n < modes.length; n++) {
                if (guard(function () { return W.matchMedia('(display-mode: ' + modes[n] + ')').matches; }, false)) return modes[n];
            }
            return null;
        }

        function isIos() {
            var ua = N.userAgent || '';
            return /iPad|iPhone|iPod/.test(ua) || (N.platform === 'MacIntel' && N.maxTouchPoints > 1);
        }

        // The page's own stylesheets (inline ones have no address); a sheet of another origin, such as an extension's, is
        // only counted.
        function sheets() {
            var out = [];
            var foreign = 0;
            var all = D.styleSheets || [];
            for (var n = 0; n < all.length; n++) {
                var href = all[n].href ? cut(all[n].href) : null;
                if (href !== null && !sameOrigin(href)) { foreign++; continue; }
                if (out.length >= 20) continue;
                var rules = guard(function () { return all[n].cssRules.length; }, 'blocked');
                out.push({ href: href, rules: rules });
            }
            return { list: out, foreign: foreign };
        }

        function names(text) {
            var out = [];
            var parts = String(text).split(';');
            for (var n = 0; n < parts.length && out.length < 50; n++) {
                var name = parts[n].split('=')[0].replace(/^\s+|\s+$/g, '');
                if (name) out.push(name);
            }
            return out;
        }

        function storageKeys() {
            return guard(function () {
                var out = [];
                for (var n = 0; n < W.localStorage.length && n < 50; n++) out.push(W.localStorage.key(n));
                return out;
            }, null);
        }

        function workers() {
            if (!N.serviceWorker) return Promise.resolve(null);
            var controller = guard(function () { return N.serviceWorker.controller ? cut(N.serviceWorker.controller.scriptURL) : null; }, null);
            return within(N.serviceWorker.getRegistrations().then(function (regs) {
                return {
                    controller: controller,
                    registrations: regs.map(function (r) {
                        return {
                            scope: cut(r.scope),
                            installing: r.installing ? r.installing.state : null,
                            waiting: r.waiting ? r.waiting.state : null,
                            active: r.active ? r.active.state : null
                        };
                    })
                };
            }), 1500, { controller: controller, registrations: 'timeout' });
        }

        function cacheList() {
            if (!W.caches) return Promise.resolve(null);
            return within(W.caches.keys().then(function (keys) {
                return Promise.all(keys.slice(0, 10).map(function (key) {
                    return W.caches.open(key).then(function (c) { return c.keys(); }).then(function (reqs) {
                        return { name: key, urls: reqs.slice(0, 50).map(function (r) { return new URL(r.url).pathname; }) };
                    });
                }));
            }), 1500, 'timeout');
        }

        function probeTarget(url, mode, id) {
            return mode === 'no-store-q' ? url + '?r=' + id : url;
        }

        // One fetch of an asset, as the probe sees it: the answer's headers, size, hash and time, or the error name.
        function probeOne(url, mode, id) {
            var started = ms();
            // Right before this fetch: the only resource timing entry that is this probe's is one of its URL that starts
            // after this moment (the page's own request for the file and the other modes' probes started earlier).
            var before = guard(function () { return P.now(); }, 0);
            var rec = { url: url, mode: mode };
            var target = probeTarget(url, mode, id);
            var opts = { cache: mode === 'force-cache' ? 'force-cache' : 'no-store', credentials: 'same-origin', referrerPolicy: 'no-referrer' };
            var ctl = guard(function () { return new AbortController(); }, null);
            if (ctl) opts.signal = ctl.signal;
            var timer = setTimeout(function () { if (ctl) ctl.abort(); }, 4000);
            return fetch(target, opts).then(function (r) {
                var h = r.headers;
                rec.status = r.status;
                rec.type = h.get('content-type');
                rec.encoding = h.get('content-encoding');
                rec.cf = h.get('cf-cache-status');
                rec.ray = h.get('cf-ray');
                rec.age = h.get('age');
                rec.length = h.get('content-length');
                return r.arrayBuffer();
            }).then(function (buf) {
                rec.bytes = buf.byteLength;
                var subtle = guard(function () { return W.crypto.subtle; }, null);
                if (!subtle) return null;
                return subtle.digest('SHA-256', buf).then(function (d) {
                    var bytes = new Uint8Array(d), hex = '';
                    for (var n = 0; n < 6; n++) hex += (bytes[n] < 16 ? '0' : '') + bytes[n].toString(16);
                    rec.sha = hex;
                }, function () {});
            }).then(function () {
                clearTimeout(timer);
                rec.ms = ms() - started;
                var entry = guard(function () {
                    var all = P.getEntriesByName(new URL(target, W.location.href).href);
                    for (var n = 0; n < all.length; n++) {
                        if (all[n].initiatorType === 'fetch' && all[n].startTime >= before) return all[n];
                    }
                    return null;
                }, null);
                rec.hop = entry ? entry.nextHopProtocol || null : null;
                rec.xfer = entry ? num(entry.transferSize) : null;
                return rec;
            }, function (e) {
                clearTimeout(timer);
                rec.ms = ms() - started;
                rec.error = e && e.name ? e.name : 'error';
                return rec;
            });
        }

        // Starts the probes of every entry asset in the given modes; their results go in snapshot `forSnap`. Per asset the
        // first mode (force-cache) runs alone; when it settled or was aborted, the others start together. Their URLs differ
        // (the last has ?r=<id>), but the first two fetch the same one, so each probe reads the resource timing entry of its
        // own fetch (the exact URL, a fetch, started after the probe). Different assets run in parallel. `planned` lists the
        // probes not settled yet, so a snapshot built before they are says which are pending. A probe whose fetch throws on
        // the spot is dropped from the plan; a throw leaves the snapshot alone.
        function startProbes(modes, forSnap) {
            try {
                var once = {};
                var list = entryUrls().filter(function (a) {
                    if (a.url.indexOf('cloudflareinsights') >= 0 || once[a.url]) return false;
                    once[a.url] = true;
                    return true;
                });
                var run = { items: [], expected: 0, planned: [] };
                var at = guard(function () { return P.now(); }, ms());
                var settle = function (url, mode, rec) {
                    for (var n = 0; n < run.planned.length; n++) {
                        if (run.planned[n].url === url && run.planned[n].mode === mode) { run.planned.splice(n, 1); break; }
                    }
                    if (rec) run.items.push(rec); else run.expected--;
                };
                var launch = function (url, mode, after) {
                    try {
                        probeUrls[new URL(probeTarget(url, mode, ID), W.location.href).href] = true;
                        probeOne(url, mode, ID).then(function (rec) { settle(url, mode, rec); after(); }, function () { settle(url, mode, null); after(); });
                    } catch (e) {
                        settle(url, mode, null);
                        after();
                    }
                };
                var none = function () {};
                list.forEach(function (a) {
                    modes.forEach(function (mode) { run.planned.push({ url: a.url, mode: mode }); run.expected++; });
                });
                list.forEach(function (a) {
                    launch(a.url, modes[0], function () {
                        modes.slice(1).forEach(function (mode) { launch(a.url, mode, none); });
                    });
                });
                if (run.expected > 0) {
                    if (probesAt === null) probesAt = at;
                    probesFor = forSnap;
                    probed = run;
                }
            } catch (e) {}
        }

        function base(snap) {
            return {
                v: 1, id: ID, snap: snap, at: new Date().toISOString(), t: ms(),
                path: W.location.pathname,
                ua: N.userAgent || null,
                standalone: N.standalone === true || guard(function () { return W.matchMedia('(display-mode: standalone)').matches; }, false),
                displayMode: displayMode(),
                visibility: D.visibilityState || null,
                online: N.onLine === undefined ? null : N.onLine,
                readyState: D.readyState,
                marks: { dcl: marks.dcl, load: marks.load },
                mounted: !!D.querySelector('#app[data-v-app], #app > [data-public]'),
                rtFull: rtFull,
                appChildren: guard(function () { return D.getElementById('app').childElementCount; }, null),
                nav: navRecord()
            };
        }

        function build(snap, sw, cacheInfo, run) {
            var out = base(snap);
            var t = timing();
            var list = entryUrls();
            var inAssets = {};
            out.assets = list.map(function (a) { inAssets[a.url] = true; return assetRecord(a, t); });
            var rest = [];
            Object.keys(t).forEach(function (k) {
                if (inAssets[k] || isDiag(k) || !ownOrigin(k) || rest.length >= 60) return;
                var e = t[k];
                rest.push({
                    url: k, initiatorType: e.initiatorType || null, startTime: num(e.startTime), responseEnd: num(e.responseEnd),
                    transferSize: num(e.transferSize), nextHopProtocol: e.nextHopProtocol || null, responseStatus: num(e.responseStatus)
                });
            });
            out.resources = rest;
            var sh = sheets();
            out.sheets = sh.list;
            out.sheetsForeign = sh.foreign;
            var beacon = null;
            out.assets.forEach(function (a) { if (a.url.indexOf('cloudflareinsights') >= 0) beacon = a; });
            out.beacon = { present: !!beacon, loadedAt: beacon ? beacon.loadedAt : null, failedAt: beacon ? beacon.failedAt : null };
            out.errors = errors.slice(0, 20);
            out.sw = sw;
            out.caches = cacheInfo;
            out.cookies = guard(function () { return names(D.cookie); }, null);
            out.storage = storageKeys();
            // A copy: the shrink in send() cuts parts out of it, and the stored report must keep the whole previous one.
            out.previous = snap === 1 ? guard(function () { return JSON.parse(JSON.stringify(previous)); }, null) : null;
            out.probes = run ? { expected: run.expected, done: run.items.slice(0), pending: run.planned.slice(0) } : null;
            return out;
        }

        function b64url(text) {
            return btoa(unescape(encodeURIComponent(wellFormed(text)))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        }

        function send(payload, snap) {
            var size = 6000;
            var limit = size * 10;
            var data = b64url(JSON.stringify(payload));
            var ok = true;
            var acks = [];
            // Safari before 14 ignores img.referrerPolicy: its image request would carry the page's URL as Referer.
            var imgOk = guard(function () { return 'referrerPolicy' in HTMLImageElement.prototype; }, false);
            // Over the limit: the bulky parts go first, the current snapshot's before the previous report's, which is
            // the only copy left until this send gets through; the report older than the previous one goes before the
            // previous one's own parts, the previous report itself and the probes last.
            var shrink = [
                ['resources'], ['caches'], ['sheets'],
                ['previous', 'previous'], ['previous', 'resources'], ['previous', 'caches'], ['previous', 'sheets'], ['previous', 'probes'],
                ['previous'], ['probes']
            ];
            for (var n = 0; data.length > limit && n < shrink.length; n++) {
                var path = shrink[n];
                if (path.length === 1) payload[path[0]] = null;
                else if (payload[path[0]] && typeof payload[path[0]] === 'object') payload[path[0]][path[1]] = null;
                else continue;
                data = b64url(JSON.stringify(payload));
            }
            // Still more than 10 parts: only what says whether the page mounted, in how much time, on which browser.
            var carried = !!payload.previous;
            if (data.length > limit) {
                carried = false;
                data = b64url(JSON.stringify({
                    v: 1, id: payload.id, snap: payload.snap, truncated: true, mounted: payload.mounted, marks: payload.marks, rtFull: payload.rtFull,
                    ua: String(payload.ua || '').slice(0, 300),
                    errors: (payload.errors || []).slice(0, 5),
                    assetCount: payload.assets ? payload.assets.length : 0
                }));
            }
            var parts = Math.max(1, Math.ceil(data.length / size));
            for (var p = 0; p < parts; p++) {
                ['img', 'fetch'].forEach(function (via, k) {
                    var url = '/__diag?r=' + ID + '&s=' + snap + '&v=' + via + '&i=' + (p + 1) + '&n=' + parts + '&d=' + data.slice(p * size, (p + 1) * size);
                    try {
                        if (via === 'img') {
                            if (!imgOk) return;
                            var img = new Image();
                            keep.push(img);
                            img.referrerPolicy = 'no-referrer';
                            img.src = url;
                        } else {
                            acks.push(fetch(url, { cache: 'no-store', credentials: 'omit', keepalive: true, referrerPolicy: 'no-referrer' }).then(function (r) { return r.status === 204; }, function () { return false; }));
                        }
                    } catch (e) { if (via === 'fetch') ok = false; }
                });
            }
            // Whether this report went out: every fetch got a 204, nginx's answer (a rejection, or a 502 or 52x from a proxy,
            // is not a delivery); and whether the previous report was in it.
            return Promise.all(acks).then(function (r) {
                var delivered = ok && r.length > 0;
                for (var q = 0; q < r.length; q++) if (!r[q]) delivered = false;
                return { delivered: delivered, carried: delivered && carried };
            });
        }

        // The last snapshot stays in storage. While the previous report is unsent it rides in it, one level only.
        function store(payload) {
            try {
                var stored = JSON.parse(JSON.stringify(payload));
                stored.previous = null;
                if (previous && typeof previous === 'object' && !previousSent) {
                    stored.previous = JSON.parse(JSON.stringify(previous));
                    stored.previous.previous = null;
                }
                lastStored = stored;
                W.localStorage.setItem(STORE, JSON.stringify(stored));
            } catch (e) {}
        }
        // This snapshot's stored copy got its 204: the next load does not send it again.
        function markSent(stored) {
            try {
                stored.sent = true;
                if (lastStored === stored) W.localStorage.setItem(STORE, JSON.stringify(stored));
            } catch (e) {}
        }
        function previousGotThrough() {
            try {
                previousSent = true;
                if (lastStored) {
                    lastStored.previous = null;
                    W.localStorage.setItem(STORE, JSON.stringify(lastStored));
                }
            } catch (e) {}
        }

        function snapshot(snap) {
            try {
                var mounted = !!D.querySelector('#app[data-v-app], #app > [data-public]');
                // The probes this snapshot reports are the ones started for it, before this call starts others.
                var run = probed && probesFor === snap ? probed : null;
                Promise.all([guard(workers, Promise.resolve(null)), guard(cacheList, Promise.resolve(null))]).then(function (r) {
                    try {
                        var payload = build(snap, r[0], r[1], run);
                        store(payload);
                        var mine = lastStored;
                        send(payload, snap).then(function (res) {
                            if (snap === 1 && previous && res.carried) previousGotThrough();
                            if (res.delivered && mine) markSent(mine);
                        }, function () {});
                    } catch (e) {}
                }, function () {});
                // Probes download a file when it is not in the HTTP cache. A mounted iOS page gets the force-cache probe at 3 s
                // (reported in snapshot 2): it downloads only what the cache lacks. A page not mounted at 8 s, whatever it
                // was at 3 s, gets all three modes unless they ran already, and its no-store probes always download
                // (reported in snapshot 3).
                if (snap === 1 && mounted && isIos()) startProbes(['force-cache'], 2);
                else if (snap === 2 && !mounted && probesFor !== 3) startProbes(['force-cache', 'no-store', 'no-store-q'], 3);
            } catch (e) {}
        }

        setTimeout(function () { snapshot(1); }, 3000);
        setTimeout(function () { snapshot(2); }, 8000);
        setTimeout(function () { if (probed && probesFor === 3) snapshot(3); }, 17000);
    } catch (e) {}
})();
</script>
@endverbatim
