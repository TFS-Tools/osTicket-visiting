(function (window) {
    'use strict';

    var Visiting = window.OsticketVisiting = window.OsticketVisiting || {};
    if (Visiting._booted) {
        return;
    }
    Visiting._booted = true;
    Visiting.config = Visiting.config || {};
    Visiting._timer = null;
    Visiting._pageKey = '';
    Visiting._pageUrl = null;
    Visiting._tabId = null;
    Visiting._selfKey = '';
    Visiting._stopped = false;
    Visiting._busy = false;
    Visiting._bound = false;
    Visiting._closing = false;
    Visiting._fence = 0;
    Visiting._hbToken = 0;
    Visiting._hbAbort = null;
    Visiting._hbXhr = null;
    Visiting._leaveKey = '';
    Visiting._renderSig = null;
    Visiting._initSched = false;
    Visiting._pjaxBound = false;

    var PALETTE = [
        '#737373', '#E74856', '#0078D4', '#107C10',
        '#8764B8', '#CA5010', '#038387', '#C239B3'
    ];
    var MAX_BUBBLES = 12;
    var REQUEST_TIMEOUT_MS = 8000;

    function cfg() {
        return Visiting.config || {};
    }

    function intervalMs() {
        var seconds = parseInt(cfg().interval, 10);
        if (!seconds || seconds < 3) {
            seconds = 5;
        }
        if (seconds > 30) {
            seconds = 30;
        }
        return seconds * 1000;
    }

    function tabId() {
        if (Visiting._tabId) {
            return Visiting._tabId;
        }
        var out = '';
        var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        var i;
        if (window.crypto && crypto.getRandomValues) {
            var buf = new Uint8Array(20);
            crypto.getRandomValues(buf);
            for (i = 0; i < buf.length; i++) {
                out += chars.charAt(buf[i] % chars.length);
            }
        } else {
            for (i = 0; i < 20; i++) {
                out += chars.charAt(Math.floor(Math.random() * chars.length));
            }
        }
        Visiting._tabId = out;
        return out;
    }

    function bumpFence() {
        Visiting._fence = (parseInt(Visiting._fence, 10) || 0) + 1;
        return Visiting._fence;
    }

    function currentFence() {
        return parseInt(Visiting._fence, 10) || 0;
    }

    function param(name) {
        var search = document.location.search || '';
        var re = new RegExp('(?:[?&])' + name + '=([^&]*)');
        var m = re.exec(search);
        return m ? decodeURIComponent(m[1].replace(/\+/g, ' ')) : '';
    }

    function isTransientHash(hash) {
        return /\/(preview|merge)(?:\/|$)/i.test(hash || '');
    }

    function ticketIdFromDom() {
        var input = document.querySelector('#content form[action*="tickets.php"] input[name="id"]');
        if (input && /^\d+$/.test(String(input.value || ''))) {
            return parseInt(input.value, 10);
        }
        return 0;
    }

    function taskIdFromDom() {
        var input = document.querySelector('#content form[action*="tasks.php"] input[name="id"]');
        if (input && /^\d+$/.test(String(input.value || ''))) {
            return parseInt(input.value, 10);
        }
        return 0;
    }

    function isTicketView() {
        return !!(document.getElementById('ticketThread') || document.getElementById('ticket-thread-tab'));
    }

    function isTaskView() {
        var path = document.location.pathname || '';
        return /(?:^|\/)tasks\.php(?:$|[/?#])/i.test(path)
            || !!document.querySelector('#content form[action*="tasks.php"] input[name="id"]');
    }

    function rememberPageKey(key) {
        if (cfg()) {
            cfg().pageKey = key || '';
        }
    }

    function detectPageKey() {
        var action = (param('a') || '').toLowerCase();
        if (action === 'print' || action === 'zip' || action === 'export' || action === 'pdf' || action === 'download') {
            return '';
        }
        var n = parseInt(param('id'), 10) || 0;
        var path = document.location.pathname || '';
        var hash = document.location.hash || '';
        var ticketHash = !isTransientHash(hash) && /#tickets?\/(\d+)/.exec(hash);
        var taskHash = !isTransientHash(hash) && /#tasks\/(\d+)/.exec(hash);
        var onTickets = /(?:^|\/)tickets\.php(?:$|[/?#])/i.test(path);
        var onTasks = /(?:^|\/)tasks\.php(?:$|[/?#])/i.test(path);

        if (n && onTickets) {
            return 'ticket:' + n;
        }
        if (n && onTasks) {
            return 'task:' + n;
        }
        // Leftover #tickets/123 on a queue/list after Back must not keep presence.
        if (ticketHash && (isTicketView() || (n && String(n) === ticketHash[1]))) {
            return 'ticket:' + ticketHash[1];
        }
        if (taskHash && (isTaskView() || (n && String(n) === taskHash[1]))) {
            return 'task:' + taskHash[1];
        }
        if (isTicketView()) {
            if (n) {
                return 'ticket:' + n;
            }
            n = ticketIdFromDom();
            if (n) {
                return 'ticket:' + n;
            }
        }
        if (onTasks) {
            n = taskIdFromDom();
            if (n) {
                return 'task:' + n;
            }
        }
        return '';
    }

    function canDisplayBubbles() {
        if (cfg().agentsOnly && cfg().isStaff === false) {
            return false;
        }
        return true;
    }

    function pageUrl() {
        return document.location.pathname + document.location.search + document.location.hash;
    }

    function withQuery(url, fields) {
        var parts = [];
        var key;
        for (key in fields) {
            if (fields.hasOwnProperty(key) && fields[key] !== '' && fields[key] != null) {
                parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
            }
        }
        parts.push('_=' + Date.now());
        return url + (url.indexOf('?') >= 0 ? '&' : '?') + parts.join('&');
    }

    function uniqueUrls(list) {
        var out = [];
        var seen = {};
        var i;
        for (i = 0; i < list.length; i++) {
            if (!list[i] || seen[list[i]]) {
                continue;
            }
            seen[list[i]] = true;
            out.push(list[i]);
        }
        return out;
    }

    function listFromCfg() {
        var out = [];
        var i;
        var j;
        for (i = 0; i < arguments.length; i++) {
            var value = arguments[i];
            if (!value) {
                continue;
            }
            if (Object.prototype.toString.call(value) === '[object Array]') {
                for (j = 0; j < value.length; j++) {
                    out.push(value[j]);
                }
            } else {
                out.push(value);
            }
        }
        return uniqueUrls(out);
    }

    function heartbeatUrls() {
        return listFromCfg(cfg().heartbeatUrls, cfg().heartbeatUrl, cfg().heartbeatFallbackUrl);
    }

    function leaveUrls() {
        return listFromCfg(cfg().leaveUrls, cfg().leaveUrl, cfg().leaveFallbackUrl);
    }

    function canBeaconLeave(url) {
        if (!url) {
            return false;
        }
        if (url.indexOf('leave.php') !== -1) {
            return true;
        }
        if (url.indexOf('__visiting=leave') !== -1) {
            return true;
        }
        return /ajax\.php\/visiting\/leave(?:[/?#]|$)/i.test(url);
    }

    function csrfToken() {
        if (cfg().csrfToken) {
            return String(cfg().csrfToken);
        }
        var meta = document.querySelector('meta[name="csrf_token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function formBody(fields) {
        var parts = [];
        var key;
        for (key in fields) {
            if (fields.hasOwnProperty(key) && fields[key] !== '' && fields[key] != null) {
                parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
            }
        }
        var token = csrfToken();
        if (token) {
            parts.push('__CSRFToken__=' + encodeURIComponent(token));
        }
        return parts.join('&');
    }

    function looksLikeLogin(text) {
        if (!text || typeof text !== 'string') {
            return false;
        }
        if (/id=["']loginBox["']/i.test(text)) {
            return true;
        }
        return /name=["']userid["']/i.test(text) && /name=["']passwd["']/i.test(text);
    }

    function stopQuietly() {
        clearStack();
    }

    function clearStack() {
        Visiting._renderSig = null;
        render([]);
    }

    function colorFor(key) {
        var h = 0;
        var s = String(key || '');
        var i;
        for (i = 0; i < s.length; i++) {
            h = ((h << 5) - h) + s.charCodeAt(i);
            h |= 0;
        }
        return PALETTE[Math.abs(h) % PALETTE.length];
    }

    function safeAvatar(url) {
        if (!url || typeof url !== 'string') {
            return '';
        }
        var trim = url.replace(/^\s+|\s+$/g, '');
        if (!trim) {
            return '';
        }
        if (/(?:javascript|data):/i.test(trim)) {
            return '';
        }
        if (/^https?:\/\//i.test(trim) || trim.indexOf('//') === 0 || trim.charAt(0) === '/' || trim.indexOf('avatar.php') !== -1) {
            return trim;
        }
        return '';
    }

    function stackEl() {
        var el = document.getElementById('ost-visiting-stack');
        if (el) {
            return el;
        }
        el = document.createElement('div');
        el.id = 'ost-visiting-stack';
        el.className = 'ost-visiting-stack';
        (document.body || document.documentElement).appendChild(el);
        return el;
    }

    function roleLabel(type) {
        if (type === 'staff') {
            return 'Agent';
        }
        if (type === 'user') {
            return 'User';
        }
        return 'Visitor';
    }

    function viewerSig(viewer) {
        if (!viewer) {
            return '';
        }
        return [
            viewer.key || '',
            viewer.avatar || '',
            viewer.initial || '',
            viewer.name || '',
            viewer.self ? '1' : '0'
        ].join('|');
    }

    function render(viewers) {
        if (!document.body) {
            return;
        }
        var list = viewers || [];
        var sig = list.map(viewerSig).join(';');
        if (Visiting._renderSig === sig && document.getElementById('ost-visiting-stack')) {
            return;
        }
        Visiting._renderSig = sig;
        var el = stackEl();
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
        if (!viewers || !viewers.length) {
            el.style.display = 'none';
            return;
        }
        el.style.display = '';
        var shown = viewers.slice(0, MAX_BUBBLES);
        var extra = viewers.length - shown.length;
        var i;
        for (i = 0; i < shown.length; i++) {
            el.appendChild(makeBubble(shown[i]));
        }
        if (extra > 0) {
            var more = document.createElement('div');
            more.className = 'ost-visiting-more';
            more.textContent = '+' + extra;
            more.title = extra + ' more';
            el.appendChild(more);
        }
    }

    function makeBubble(viewer) {
        var bubble = document.createElement('div');
        bubble.className = 'ost-visiting-bubble';
        var name = viewer && viewer.name ? String(viewer.name) : '';
        var type = viewer && viewer.type ? String(viewer.type) : '';
        var title = name;
        if (type) {
            title = name ? (name + ' (' + roleLabel(type) + ')') : roleLabel(type);
        }
        bubble.title = title;
        if (viewer && (viewer.self || (Visiting._selfKey && viewer.key === Visiting._selfKey))) {
            bubble.className += ' ost-visiting-self';
        }
        bubble.style.backgroundColor = colorFor((viewer && (viewer.key || viewer.name)) || '');
        var avatar = safeAvatar(viewer && viewer.avatar);
        if (avatar) {
            var img = document.createElement('img');
            img.alt = '';
            img.referrerPolicy = 'no-referrer';
            img.src = avatar;
            img.addEventListener('error', function () {
                if (img.parentNode) {
                    img.parentNode.removeChild(img);
                }
                var span = document.createElement('span');
                span.textContent = (viewer && viewer.initial) ? String(viewer.initial) : '?';
                bubble.appendChild(span);
            });
            bubble.appendChild(img);
        } else {
            var span = document.createElement('span');
            span.textContent = (viewer && viewer.initial) ? String(viewer.initial) : '?';
            bubble.appendChild(span);
        }
        return bubble;
    }

    function abortHeartbeat() {
        if (Visiting._hbAbort) {
            try {
                Visiting._hbAbort.abort();
            } catch (e) {}
            Visiting._hbAbort = null;
        }
        if (Visiting._hbXhr) {
            try {
                Visiting._hbXhr.abort();
            } catch (e2) {}
            Visiting._hbXhr = null;
        }
        Visiting._busy = false;
    }

    function requestJson(urls, fields, index, token, done) {
        if (token !== Visiting._hbToken) {
            return;
        }
        if (index >= urls.length) {
            done(null, true);
            return;
        }
        var url = withQuery(urls[index], fields);
        if (!window.fetch) {
            requestJsonXhr(urls, fields, index, token, done);
            return;
        }
        var opts = {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        };
        var controller = null;
        if (window.AbortController) {
            controller = new AbortController();
            Visiting._hbAbort = controller;
            opts.signal = controller.signal;
        }
        var timer = window.setTimeout(function () {
            if (controller) {
                try {
                    controller.abort();
                } catch (e) {}
            }
        }, REQUEST_TIMEOUT_MS);
        fetch(url, opts).then(function (res) {
            return res.text().then(function (text) {
                return { okHttp: res.ok, status: res.status, text: text };
            });
        }).then(function (pack) {
            window.clearTimeout(timer);
            if (token !== Visiting._hbToken) {
                return;
            }
            handlePayload(urls, fields, index, token, done, pack);
        }).catch(function (err) {
            window.clearTimeout(timer);
            if (token !== Visiting._hbToken) {
                return;
            }
            if (err && err.name === 'AbortError' && Visiting._closing) {
                return;
            }
            requestJson(urls, fields, index + 1, token, done);
        });
    }

    function requestJsonXhr(urls, fields, index, token, done) {
        var xhr = new XMLHttpRequest();
        var finished = false;
        xhr.open('GET', withQuery(urls[index], fields), true);
        xhr.withCredentials = true;
        xhr.timeout = REQUEST_TIMEOUT_MS;
        xhr.setRequestHeader('Accept', 'application/json');
        Visiting._hbXhr = xhr;
        function failOver() {
            if (finished || token !== Visiting._hbToken) {
                return;
            }
            finished = true;
            requestJson(urls, fields, index + 1, token, done);
        }
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4 || finished) {
                return;
            }
            if (token !== Visiting._hbToken) {
                return;
            }
            if (!xhr.status) {
                failOver();
                return;
            }
            finished = true;
            handlePayload(urls, fields, index, token, done, {
                okHttp: xhr.status >= 200 && xhr.status < 300,
                status: xhr.status,
                text: xhr.responseText || ''
            });
        };
        xhr.onerror = xhr.ontimeout = failOver;
        xhr.send();
    }

    function handlePayload(urls, fields, index, token, done, pack) {
        if (token !== Visiting._hbToken) {
            return;
        }
        if (looksLikeLogin(pack.text)) {
            requestJson(urls, fields, index + 1, token, done);
            return;
        }
        var data = null;
        try {
            data = JSON.parse(pack.text);
        } catch (e) {
            data = null;
        }
        if (!data || !data.ok) {
            requestJson(urls, fields, index + 1, token, done);
            return;
        }
        done(data, false);
    }

    function heartbeat() {
        if (Visiting._stopped || Visiting._closing) {
            return;
        }
        var key = detectPageKey();
        if (!key) {
            if (Visiting._pageKey) {
                leaveNow(Visiting._pageKey);
                Visiting._pageKey = '';
            }
            rememberPageKey('');
            clearStack();
            return;
        }
        if (Visiting._pageKey && Visiting._pageKey !== key) {
            leaveNow(Visiting._pageKey);
        }
        Visiting._pageKey = key;
        rememberPageKey(key);
        var token = ++Visiting._hbToken;
        abortHeartbeat();
        Visiting._busy = true;
        requestJson(heartbeatUrls(), {
            page_key: key,
            tab_id: tabId(),
            fence: currentFence()
        }, 0, token, function (data, allFailed) {
            if (token !== Visiting._hbToken) {
                return;
            }
            Visiting._busy = false;
            Visiting._hbAbort = null;
            Visiting._hbXhr = null;
            if (allFailed) {
                stopQuietly();
                return;
            }
            Visiting._leaveKey = '';
            if (data.stale) {
                return;
            }
            if (data.self && data.self.key) {
                Visiting._selfKey = data.self.key;
                data.self.self = true;
            }
            if (data.display === false || !canDisplayBubbles()) {
                render([]);
                return;
            }
            var viewers = data.viewers || [];
            if (cfg().showSelf && data.self && data.self.key) {
                var hasSelf = false;
                var i;
                for (i = 0; i < viewers.length; i++) {
                    if (viewers[i].key === data.self.key) {
                        hasSelf = true;
                        break;
                    }
                }
                if (!hasSelf) {
                    viewers = [data.self].concat(viewers);
                }
            }
            render(viewers);
        });
    }

    function sendLeave(key, fence) {
        var fields = {
            page_key: key,
            tab_id: tabId(),
            fence: fence
        };
        var urls = leaveUrls();
        if (!urls.length) {
            return;
        }
        var body = formBody(fields);
        var payload = body;
        try {
            payload = new Blob([body], {
                type: 'application/x-www-form-urlencoded'
            });
        } catch (e0) {}
        var i;
        for (i = 0; i < urls.length; i++) {
            // Plugin intercepts ajax.php?__visiting=leave before staff CSRF.
            if (canBeaconLeave(urls[i])) {
                try {
                    if (navigator.sendBeacon) {
                        navigator.sendBeacon(urls[i], payload);
                    }
                } catch (e1) {}
            }
            try {
                if (window.fetch) {
                    fetch(withQuery(urls[i], fields), {
                        method: 'GET',
                        keepalive: true,
                        credentials: 'same-origin',
                        cache: 'no-store'
                    }).catch(function () {});
                }
            } catch (e2) {}
            try {
                var img = new Image();
                img.src = withQuery(urls[i], fields);
            } catch (e3) {}
        }
    }

    function leaveNow(key) {
        if (!key) {
            return;
        }
        if (Visiting._leaveKey === key) {
            sendLeave(key, currentFence());
            return;
        }
        Visiting._hbToken++;
        abortHeartbeat();
        Visiting._leaveKey = key;
        sendLeave(key, bumpFence());
    }

    function onPageHide(event) {
        if (event && event.persisted) {
            return;
        }
        Visiting._closing = true;
        if (Visiting._pageKey) {
            leaveNow(Visiting._pageKey);
        }
    }

    function bindEvents() {
        if (Visiting._bound) {
            return;
        }
        Visiting._bound = true;
        window.addEventListener('pagehide', onPageHide);
        window.addEventListener('beforeunload', function () {
            if (Visiting._pageKey) {
                leaveNow(Visiting._pageKey);
            }
        });
        window.addEventListener('unload', function () {
            Visiting._closing = true;
            if (Visiting._pageKey) {
                leaveNow(Visiting._pageKey);
            }
        });
        window.addEventListener('pageshow', function () {
            Visiting._closing = false;
            Visiting._stopped = false;
            Visiting._leaveKey = '';
            Visiting.init();
        });
        window.addEventListener('hashchange', function () {
            if (!Visiting._closing) {
                Visiting.init();
            }
        });
        window.addEventListener('popstate', function () {
            if (!Visiting._closing) {
                Visiting.init();
            }
        });
        document.addEventListener('visibilitychange', function () {
            if (Visiting._stopped || Visiting._closing) {
                return;
            }
            heartbeat();
        });
        bindPjax();
    }

    function bindPjax() {
        if (Visiting._pjaxBound || !window.jQuery) {
            return;
        }
        Visiting._pjaxBound = true;
        jQuery(document).on(
            'pjax:end.ostVisiting pjax:success.ostVisiting pjax:complete.ostVisiting pjax:popstate.ostVisiting',
            function () {
                try {
                    Visiting.init();
                } catch (e) {}
            }
        );
    }

    function ensureTimer() {
        if (Visiting._timer || Visiting._stopped) {
            return;
        }
        Visiting._timer = setInterval(function () {
            try {
                heartbeat();
            } catch (e) {}
        }, intervalMs());
    }

    function runInit() {
        bindEvents();
        bindPjax();
        var loc = pageUrl();
        if (Visiting._pageUrl !== loc) {
            Visiting._pageUrl = loc;
            Visiting._stopped = false;
        }
        var key = detectPageKey();
        if (Visiting._pageKey && Visiting._pageKey !== key) {
            leaveNow(Visiting._pageKey);
            Visiting._pageKey = key;
            rememberPageKey(key);
            clearStack();
        }
        if (!key) {
            Visiting._pageKey = '';
            rememberPageKey('');
            clearStack();
            ensureTimer();
            return;
        }
        ensureTimer();
        heartbeat();
    }

    Visiting.init = function () {
        if (Visiting._initSched) {
            return;
        }
        Visiting._initSched = true;
        window.setTimeout(function () {
            Visiting._initSched = false;
            try {
                runInit();
            } catch (e) {}
        }, 0);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            Visiting.init();
        });
    } else {
        Visiting.init();
    }

}(window));
