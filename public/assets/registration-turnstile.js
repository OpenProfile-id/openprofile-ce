(() => {
    'use strict';

    const root = document.querySelector('[data-registration-turnstile]');
    if (!root) return;

    const form = root.closest('form');
    const widget = root.querySelector('[data-turnstile-widget]');
    const status = root.querySelector('[data-turnstile-status]');
    const retry = root.querySelector('[data-turnstile-retry]');
    const submit = form && form.querySelector('button[type="submit"]');
    let apiScript = document.getElementById('registration-turnstile-api');
    if (!form || !widget || !status || !retry || !submit || !apiScript) return;

    const scriptUrl = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=OpenProfileTurnstileReady';
    const nonce = apiScript.nonce;
    const tokenLifetime = 285000; // Leave time for the server to check a five-minute token.
    let widgetId = null;
    let generation = 0;
    let solvedUntil = 0;
    let expiryTimer;
    let loadTimer;
    let widgetTimer;
    let pending = false;
    let currentSize;

    function clearTimers() {
        clearTimeout(expiryTimer);
        clearTimeout(loadTimer);
        clearTimeout(widgetTimer);
    }

    function show(state, message, canRetry = false) {
        root.dataset.state = state;
        status.textContent = message;
        retry.hidden = !canRetry;
        submit.disabled = state !== 'verified';
    }

    function invalidate(state, message) {
        clearTimers();
        solvedUntil = 0;
        pending = false;
        // A stale token must not remain in a form submitted with Enter or another script.
        const response = form.querySelector('input[name="cf-turnstile-response"]');
        if (response) response.value = '';
        show(state, message, true);
    }

    function apiAvailable() {
        return window.turnstile && typeof window.turnstile.render === 'function';
    }

    function sizeForWidth() {
        const width = widget.getBoundingClientRect().width;
        return width > 0 && width < 300 ? 'compact' : 'flexible';
    }

    function waitForWidget() {
        clearTimeout(widgetTimer);
        widgetTimer = setTimeout(() => {
            invalidate('error', 'The security check could not connect. Check your connection, allow challenges.cloudflare.com if it is blocked, then try again.');
        }, 45000);
    }

    function renderWidget() {
        if (!apiAvailable() || widgetId !== null || pending) return;
        clearTimeout(loadTimer);
        pending = true;
        solvedUntil = 0;
        currentSize = sizeForWidth();
        widget.dataset.size = currentSize;
        show('checking', 'Complete the security check to create your account.');
        waitForWidget();
        const thisGeneration = ++generation;
        const current = callback => (...args) => {
            if (thisGeneration === generation) return callback(...args);
        };

        try {
            widgetId = window.turnstile.render(widget, {
                sitekey: root.dataset.siteKey,
                action: root.dataset.action,
                theme: 'light',
                size: currentSize,
                appearance: 'always',
                retry: 'never',
                'refresh-expired': 'manual',
                'refresh-timeout': 'manual',
                'response-field': true,
                'response-field-name': 'cf-turnstile-response',
                callback: current(token => {
                    if (typeof token !== 'string' || token.length === 0) {
                        invalidate('error', 'The security check did not finish. Please try again.');
                        return;
                    }
                    clearTimers();
                    solvedUntil = Date.now() + tokenLifetime;
                    show('verified', 'Security check complete. You can create your account.');
                    expiryTimer = setTimeout(() => {
                        invalidate('expired', 'The security check expired. Please try again before creating your account.');
                    }, tokenLifetime);
                }),
                'expired-callback': current(() => invalidate('expired', 'The security check expired. Please try again before creating your account.')),
                'timeout-callback': current(() => invalidate('error', 'The security check timed out. Please try again.')),
                'error-callback': current(() => {
                    invalidate('error', 'The security check could not finish. Check your connection, allow challenges.cloudflare.com if it is blocked, then try again.');
                    return true;
                }),
                'unsupported-callback': current(() => invalidate('error', 'This browser could not run the security check. Update your browser or try another browser, then reload this page.')),
                'before-interactive-callback': current(() => {
                    clearTimeout(widgetTimer);
                    show('checking', 'Please complete the security check to continue.');
                }),
                'after-interactive-callback': current(() => {
                    if (!solvedUntil) {
                        show('checking', 'Checking your response…');
                        waitForWidget();
                    }
                }),
            });
            pending = false;
            if (widgetId === undefined || widgetId === null) {
                widgetId = null;
                invalidate('error', 'The security check could not start. Please try again, or reload this page.');
            }
        } catch (_error) {
            widgetId = null;
            invalidate('error', 'The security check could not start. Please try again, or reload this page.');
        }
    }

    function watchScript(script) {
        script.addEventListener('load', renderWidget);
        script.addEventListener('error', () => {
            if (script !== apiScript || apiAvailable()) return;
            invalidate('error', 'The security check could not load. Check your connection, allow challenges.cloudflare.com if it is blocked, then try again or reload this page.');
        });
    }

    function waitForScript() {
        clearTimeout(loadTimer);
        show('loading', 'Loading the security check…');
        loadTimer = setTimeout(() => {
            invalidate('error', 'The security check could not load. Check your connection, allow challenges.cloudflare.com if it is blocked, then try again or reload this page.');
        }, 20000);
    }

    function restartWidget() {
        clearTimers();
        solvedUntil = 0;
        if (apiAvailable() && widgetId !== null && currentSize === sizeForWidth()) {
            show('checking', 'Complete the security check to create your account.');
            waitForWidget();
            try {
                window.turnstile.reset(widgetId);
                return;
            } catch (_error) {
                // A failed reset can still recover by replacing this widget.
            }
        }
        generation++;
        if (apiAvailable() && widgetId !== null && typeof window.turnstile.remove === 'function') {
            try { window.turnstile.remove(widgetId); } catch (_error) { /* Re-render below. */ }
        }
        widgetId = null;
        pending = false;
        widget.replaceChildren();
        if (apiAvailable()) {
            renderWidget();
            return;
        }
        apiScript.remove();
        apiScript = document.createElement('script');
        apiScript.id = 'registration-turnstile-api';
        apiScript.src = scriptUrl;
        apiScript.async = true;
        if (nonce) apiScript.nonce = nonce;
        watchScript(apiScript);
        waitForScript();
        document.head.appendChild(apiScript);
    }

    form.addEventListener('submit', event => {
        // The username check runs first and keeps its own focus and error message.
        if (event.defaultPrevented) return;
        if (root.dataset.state === 'verified' && solvedUntil > Date.now()) return;
        event.preventDefault();
        if (solvedUntil) invalidate('expired', 'The security check expired. Please try again before creating your account.');
        status.focus();
    });
    retry.addEventListener('click', restartWidget);
    window.addEventListener('pageshow', event => {
        if (event.persisted) restartWidget();
    });
    window.OpenProfileTurnstileReady = renderWidget;
    watchScript(apiScript);
    waitForScript();
    renderWidget();

    if (typeof ResizeObserver === 'function') {
        const observer = new ResizeObserver(() => {
            if (widgetId !== null && currentSize !== sizeForWidth()) restartWidget();
        });
        observer.observe(widget);
    }
})();
