import axios from 'axios';
import { router } from '@inertiajs/vue3';
import { route } from '../../vendor/tightenco/ziggy';
import { dialogState, dismissToast, toast } from './Utils/dialog';
window.axios = axios;

// Ziggy's @routes writes `const Ziggy = {...}` in a classic script: a global
// binding that is NOT a property of window, so window.Ziggy is undefined. Read it
// the way Ziggy's own route() does.
const ziggyConfig = () => (typeof Ziggy !== 'undefined' ? Ziggy : window.Ziggy); // eslint-disable-line no-undef

// Provide an asset() helper similar to Laravel's, using the request-derived app URL
// so that URLs respect the actual mount point (e.g. https://uhph.uh.edu/hub).
window.asset = (path) => {
    const appUrl = document.querySelector('meta[name="app-url"]')?.content;
    const baseUrl = appUrl || ziggyConfig()?.url || window.location.origin;
    return `${baseUrl.replace(/\/$/, '')}/${(path || '').replace(/^\//, '')}`;
};

// Set default headers for all axios requests
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
window.axios.defaults.withCredentials = true;
// Ensure Axios uses Laravel's XSRF cookie/header names
window.axios.defaults.xsrfCookieName = 'XSRF-TOKEN';
window.axios.defaults.xsrfHeaderName = 'X-XSRF-TOKEN';

// Add a request interceptor for same-origin requests
// Do NOT inject X-CSRF-TOKEN from the meta tag. After logout, Laravel regenerates the token
// and the meta tag can become stale without a full page reload. Axios will automatically
// read the fresh XSRF-TOKEN cookie and send it as X-XSRF-TOKEN, which Laravel validates.
window.axios.interceptors.request.use(config => {
    let isSameOrigin = false;
    try {
        const reqUrl = new URL(config.url, window.location.origin);
        isSameOrigin = reqUrl.origin === window.location.origin;
        
        // Force HTTPS for same-origin requests if current page is HTTPS
        if (isSameOrigin && window.location.protocol === 'https:' && reqUrl.protocol === 'http:') {
            reqUrl.protocol = 'https:';
            config.url = reqUrl.toString();
        }
    } catch (e) {
        isSameOrigin = true;
    }

    if (isSameOrigin) {
        // Prefer JSON responses for XHR requests
        config.headers['Accept'] = 'application/json';
        // Ensure credentials are sent with the request
        config.withCredentials = true;
        // Some pages still send the csrf-token meta value as X-CSRF-TOKEN. Laravel
        // checks that header before X-XSRF-TOKEN, and the meta value is only as new
        // as the page load: after the session expires and the user logs in again
        // (e.g. from the session-expired notice, in another tab) it is stale and
        // every save would fail with 419. The XSRF-TOKEN cookie is refreshed on
        // every response, and axios sends it as X-XSRF-TOKEN, so drop the header.
        if (xsrfCookie()) {
            if (typeof config.headers.delete === 'function') config.headers.delete('X-CSRF-TOKEN');
            else delete config.headers['X-CSRF-TOKEN'];
        }
    }

    return config;
});

// Current XSRF-TOKEN cookie value (decoded, as axios sends it), or null
function xsrfCookie() {
    const c = document.cookie.split(';').map((s) => s.trim()).find((s) => s.startsWith('XSRF-TOKEN='));
    if (!c) return null;
    try {
        return decodeURIComponent(c.slice('XSRF-TOKEN='.length)) || null;
    } catch (e) {
        return null;
    }
}

// ---- Expired session (401 / 419) -------------------------------------------
// Production runs under a subpath (https://uhph.uh.edu/hub) and the domain root is
// a different site, so the login URL must keep the app's base. Ziggy's relative
// form (absolute=false) drops the whole base URL, /hub included, so use the
// absolute URL.
function appBaseUrl() {
    const base = document.querySelector('meta[name="app-url"]')?.content || ziggyConfig()?.url || window.location.origin;
    return base.replace(/\/+$/, '');
}

function loginUrl() {
    const ziggy = ziggyConfig();
    if (ziggy?.routes?.login) {
        try {
            return route('login', undefined, true, ziggy);
        } catch (e) { /* fall back to the app base below */ }
    }
    return `${appBaseUrl()}/login`;
}

const trimPath = (p) => p.replace(/\/+$/, '') || '/';
function onLoginPage(url) {
    try {
        return trimPath(window.location.pathname) === trimPath(new URL(url, window.location.origin).pathname);
    } catch (e) {
        return false;
    }
}

function headerOf(config, name) {
    const h = config?.headers;
    if (!h) return undefined;
    return typeof h.get === 'function' ? h.get(name) : (h[name] ?? h[name.toLowerCase()]);
}

// A full Inertia page visit (clicking a link): the user is leaving the page anyway,
// and the unsaved-changes guard has already asked about any unsaved work.
// Partial reloads (router.reload({ only })) are background refreshes, e.g. polling.
function isPageVisit(config) {
    return !!headerOf(config, 'X-Inertia')
        && !headerOf(config, 'X-Inertia-Partial-Data')
        && String(config?.method || 'get').toLowerCase() === 'get';
}

// The public annotation pages return 401 to external reviewers on purpose and
// show their own sign-in, so leave those requests to the page.
function isPublicApi(config) {
    try {
        return new URL(config?.url || '', window.location.origin).pathname.includes('/api/public/');
    } catch (e) {
        return false;
    }
}

let sessionNoticeId = null;
function showSessionExpiredNotice(url) {
    if (sessionNoticeId !== null && dialogState.toasts.some((t) => t.id === sessionNoticeId)) return;
    sessionNoticeId = toast(
        'Your session has expired, so your last change wasn\'t saved. Log in again in a new tab, then come back and try again. This page hasn\'t been reloaded.',
        { variant: 'warning', timeout: 0, action: { label: 'Log in', href: url, newTab: true } },
    );
}

function handleSessionExpired(status, isVisit) {
    const url = loginUrl();
    if (onLoginPage(url)) return;
    if (status === 401 && isVisit) {
        window.location.href = url;
    } else {
        showSessionExpiredNotice(url);
    }
}

// Session ran out. A request that isn't a page visit (save, upload, autosave,
// background refresh) doesn't navigate away, because that would throw away unsaved
// work on the page; it shows a notice with a login link that opens a new tab.
// Saves usually get 419 rather than 401: Laravel's CSRF check runs before auth.
// Note: bootstrap/app.php currently answers Inertia requests that fail auth with a
// redirect to the login page (not a 401), so for Inertia requests these branches
// only run once the server returns real 401/419 statuses to them.
window.axios.interceptors.response.use(
    response => response,
    error => {
        const status = error?.response?.status;
        const config = error?.config || {};
        if ((status === 401 || status === 419) && !isPublicApi(config)) {
            handleSessionExpired(status, isPageVisit(config));
        }
        return Promise.reject(error);
    }
);

// Same for fetch() callers (annotations, proof uploads). They read the page-load
// csrf-token meta value into X-CSRF-TOKEN, which goes stale once the session
// changes; for same-origin requests send the current XSRF-TOKEN cookie instead,
// so a save retried after logging in again works without reloading the page.
if (typeof window.fetch === 'function') {
    const nativeFetch = window.fetch.bind(window);
    window.fetch = (input, init) => {
        let sameOrigin = false;
        let publicApi = false;
        try {
            const raw = typeof input === 'string' || input instanceof URL ? String(input) : input?.url;
            const url = new URL(raw, window.location.origin);
            sameOrigin = url.origin === window.location.origin;
            publicApi = url.pathname.includes('/api/public/');
            const token = sameOrigin ? xsrfCookie() : null;
            if (token && init?.headers) {
                const headers = new Headers(init.headers);
                if (headers.has('X-CSRF-TOKEN')) {
                    headers.delete('X-CSRF-TOKEN');
                    headers.set('X-XSRF-TOKEN', token);
                    init = { ...init, headers };
                }
            }
        } catch (e) { /* leave the request as it was */ }
        const request = nativeFetch(input, init);
        if (sameOrigin && !publicApi) {
            request.then((res) => {
                if (res.status === 401 || res.status === 419) handleSessionExpired(res.status, false);
            }, () => {});
        }
        return request;
    };
}

// The notice is about the page it appeared on: once the app shows another page
// (including the login page, or any page after logging in) it no longer applies.
router.on('navigate', () => {
    if (sessionNoticeId !== null) {
        dismissToast(sessionNoticeId);
        sessionNoticeId = null;
    }
});

// Inertia would also show its error overlay for these responses (the raw
// "Unauthenticated." / "Page Expired" response) on top of the page; the handling
// above covers them.
router.on('invalid', (event) => {
    const status = event.detail?.response?.status;
    if (status === 401 || status === 419) event.preventDefault();
});
