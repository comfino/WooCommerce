/*
 * ComfinoPay emergency mode.
 *
 * The ComfinoPay checkout and widget scripts, their stylesheet and the payment window come from the ComfinoPay CDN.
 * When the CDN cannot be reached by the shopper's browser (expired certificate, DNS, outage), this local script keeps
 * ComfinoPay selectable as a plain payment method: the tile is shown without the payment window, a short note says
 * that the offer is chosen on the ComfinoPay pages, and the order is sent with a flag that makes the shop use the
 * default financing offer. On the product page it only reports a widget script that cannot be loaded.
 *
 * Settings: #comfino-emergency-config (classic checkout, order-pay and product pages) or the `emergency` key of the
 * Blocks payment method data. comfino-blocks-emergency.js signals a missing Blocks payment method with the
 * `comfino:emergency` event.
 *
 * It never throws into the page: every handler is wrapped, so a failure here cannot stop other payment methods.
 */
(() => {
    'use strict';

    const ASSET_CHECKOUT_SCRIPT = 1;
    const ASSET_WIDGET_SCRIPT = 2;
    const ASSET_SDK_CORE = 3;
    const ASSET_STYLESHEET = 4;

    const REASONS = ['load', 'stall', 'init', 'config'];

    const READY_CLASS = 'comfino-payment-method-item--ready';
    const FAILED_CLASS = 'comfino-payment-method-item--failed';
    const EMERGENCY_CLASS = 'comfino-sdk-emergency';
    const STALL_TIMEOUT_MS = 10000;

    const CHECKOUT_SCRIPT_IDS = ['comfino-checkout-js', 'comfino-blocks-js'];
    const WIDGET_SCRIPT_ID = 'comfino-product-widget-js';
    const GATE_STYLESHEET_ID = 'comfino-item-gate-css';

    /* Classic checkout and order-pay: the <li> of the gateway. Blocks: the radio input of the payment method. */
    const TILE_SELECTOR = 'li.wc_payment_method.payment_method_comfino, ' + '.wc-block-components-radio-control input[value="comfino"]';

    let config = null;
    let emergency = false;
    let ready = false;
    let observer = null;

    const safe = (callback) => (...args) => {
        try {
            return callback(...args);
        } catch (error) {
            return undefined;
        }
    };

    /* Not cached while empty: the Blocks settings and the classic payment fields may appear after this script ran. */
    const getConfig = () => {
        if (config !== null) {
            return config;
        }

        const element = document.getElementById('comfino-emergency-config');
        let parsed = null;

        if (element) {
            try {
                parsed = JSON.parse(element.textContent || '{}');
            } catch (error) {
                parsed = null;
            }
        } else if (window.wc && window.wc.wcSettings && typeof window.wc.wcSettings.getSetting === 'function') {
            const data = window.wc.wcSettings.getSetting('comfino_data', {});

            parsed = data && typeof data === 'object' ? data.emergency : null;
        }

        if (parsed && typeof parsed === 'object') {
            config = parsed;

            return config;
        }

        return {};
    };

    const isCheckout = () => getConfig().checkout === true;

    const sessionFlag = (name, set) => {
        try {
            if (set) {
                window.sessionStorage.setItem(name, '1');

                return true;
            }

            return window.sessionStorage.getItem(name) === '1';
        } catch (error) {
            return false;
        }
    };

    const sendStatus = (state, asset, reason) => {
        const settings = getConfig();

        if (typeof settings.statusUrl !== 'string' || settings.statusUrl === '') {
            return;
        }

        const flag = 'comfino_sdk_status_' + state + (state === 'failed' ? '_' + asset : '');

        if (sessionFlag(flag, false)) {
            return;
        }

        sessionFlag(flag, true);

        const report = {
            v: 1,
            state: state,
            asset: asset,
            online: typeof navigator.onLine === 'boolean' ? navigator.onLine : null,
            emergency: emergency
        };

        if (state === 'failed' && REASONS.indexOf(reason) !== -1) {
            report.reason = reason;
        }

        const body = JSON.stringify(report);

        if (typeof window.fetch === 'function') {
            window.fetch(settings.statusUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/json' },
                body: body
            }).catch(() => {});
        } else {
            const request = new XMLHttpRequest();

            request.open('POST', settings.statusUrl, true);
            request.setRequestHeader('Content-Type', 'application/json');
            request.send(body);
        }
    };

    const reportFailure = (asset, reason) => {
        // The shop already knows: later sessions stay quiet until the flag expires or the CDN works again.
        if (getConfig().sdkUnavailable === true) {
            return;
        }

        sendStatus('failed', asset, reason);
    };

    const setInputs = (name, value) => {
        document.querySelectorAll('input[name="' + name + '"]').forEach((input) => {
            input.value = value;
        });
    };

    const swapLogos = (toLocal) => {
        const logoUrl = getConfig().logoUrl;

        if (typeof logoUrl !== 'string' || logoUrl === '') {
            return;
        }

        document.querySelectorAll('img[data-comfino-logo]').forEach((image) => {
            if (toLocal) {
                if (image.getAttribute('src') !== logoUrl) {
                    image.setAttribute('data-comfino-original-src', image.getAttribute('src') || '');
                    image.setAttribute('src', logoUrl);
                }
            } else if (image.getAttribute('src') === logoUrl && image.hasAttribute('data-comfino-original-src')) {
                image.setAttribute('src', image.getAttribute('data-comfino-original-src'));
                image.removeAttribute('data-comfino-original-src');
            }
        });
    };

    /* Applied on entry and again after WooCommerce re-renders the payment methods (updated_checkout, Blocks). */
    const applyEmergency = () => {
        if (!emergency) {
            return;
        }

        if (document.body && !document.body.classList.contains(EMERGENCY_CLASS)) {
            document.body.classList.add(EMERGENCY_CLASS);
        }

        // A selection the shopper cannot see is not sent.
        document.querySelectorAll('input[name="comfino_loan_type"], input[name="comfino_loan_term"]')
            .forEach((input) => {
                if (input.value !== '') {
                    input.value = '';
                }
            });

        document.querySelectorAll('input[name="comfino_sdk_unavailable"]').forEach((input) => {
            if (input.value !== '1') {
                input.value = '1';
            }
        });

        swapLogos(true);
    };

    const enterEmergency = (asset, reason) => {
        if (ready || !isCheckout()) {
            if (asset !== undefined) {
                reportFailure(asset, reason);
            }

            return;
        }

        if (!emergency) {
            emergency = true;

            applyEmergency();

            if (typeof MutationObserver === 'function' && document.body) {
                let scheduled = false;

                observer = new MutationObserver(safe(() => {
                    if (scheduled) {
                        return;
                    }

                    scheduled = true;

                    window.setTimeout(safe(() => {
                        scheduled = false;
                        applyEmergency();
                    }), 50);
                }));

                observer.observe(document.body, { childList: true, subtree: true });
            }
        }

        if (asset !== undefined) {
            reportFailure(asset, reason);
        }
    };

    const leaveEmergency = () => {
        if (ready) {
            return;
        }

        ready = true;

        const wasKnownUnavailable = getConfig().sdkUnavailable === true;

        if (emergency) {
            emergency = false;

            if (observer) {
                observer.disconnect();
                observer = null;
            }

            if (document.body) {
                document.body.classList.remove(EMERGENCY_CLASS);
            }

            setInputs('comfino_sdk_unavailable', '');
            swapLogos(false);
        }

        if (wasKnownUnavailable) {
            sendStatus('recovered', ASSET_SDK_CORE);
        }
    };

    /* True once the CDN checkout script has run (newer bundles set the marker, older ones leave the SDK promise slot). */
    const checkoutScriptRan = () => window.__comfinoRegistrarLoaded === true ||
        Object.prototype.hasOwnProperty.call(window, '__comfinoSdkPromise') ||
        window.__comfinoPaywallBootstrapped === true;

    /* Why the payment window did not become ready, read from the SDK promise slot of the CDN script (the SDK loader
       clears it to null when the import fails or times out, and keeps the promise once it is in flight):
       - resolved promise: the SDK was delivered and could not start ('init', not a CDN outage);
       - rejected or cleared slot: the SDK core was not delivered ('load');
       - still pending: the SDK core is still loading (the given fallback, 'stall').
       Without a slot the checkout script refused the SDK URL ('config') or never ran (the fallback). */
    const classifySdkFailure = (fallback, callback) => {
        const hasSlot = Object.prototype.hasOwnProperty.call(window, '__comfinoSdkPromise');
        const slot = hasSlot ? window.__comfinoSdkPromise : undefined;

        if (!hasSlot) {
            callback(window.__comfinoRegistrarLoaded === true ? 'config' : fallback);

            return;
        }

        if (!slot || typeof slot.then !== 'function') {
            callback('load');

            return;
        }

        let settled = false;

        const finish = (reason) => {
            if (!settled) {
                settled = true;
                callback(reason);
            }
        };

        slot.then(safe(() => finish('init')), safe(() => finish('load')));
        window.setTimeout(safe(() => finish(fallback)), 0);
    };

    const tileExists = () => document.querySelector(TILE_SELECTOR) !== null;
    const readyTileExists = () => document.querySelector('.' + READY_CLASS) !== null;
    const getReason = (event) => {
        const detail = event && event.detail;

        return detail && typeof detail.reason === 'string' ? detail.reason : undefined;
    };

    /* Load failures of the CDN files: error events of script and link elements do not bubble, but reach a capture listener. */
    document.addEventListener('error', safe((event) => {
        const target = event.target;

        if (!target || !target.tagName) {
            return;
        }

        const tag = target.tagName.toLowerCase();

        if (tag === 'script') {
            if (CHECKOUT_SCRIPT_IDS.indexOf(target.id) !== -1) {
                enterEmergency(ASSET_CHECKOUT_SCRIPT, 'load');
            } else if (target.id === WIDGET_SCRIPT_ID) {
                reportFailure(ASSET_WIDGET_SCRIPT, 'load');
            }
        } else if (tag === 'link' && target.id === GATE_STYLESHEET_ID) {
            reportFailure(ASSET_STYLESHEET, 'load');
        }
    }), true);

    document.addEventListener('comfino:sdk-failed', safe((event) => {
        enterEmergency(ASSET_SDK_CORE, getReason(event));
    }));

    document.addEventListener('comfino:sdk-ready', safe(() => {
        leaveEmergency();
    }));

    // comfino-blocks-emergency.js: the CDN script did not register the ComfinoPay payment method.
    document.addEventListener('comfino:emergency', safe((event) => {
        const detail = event && event.detail;
        const asset = detail && typeof detail.asset === 'number' ? detail.asset : ASSET_CHECKOUT_SCRIPT;

        enterEmergency(asset, getReason(event) || 'load');
    }));

    const watchTileClasses = () => {
        if (typeof MutationObserver !== 'function' || !document.body) {
            return;
        }

        const classObserver = new MutationObserver(safe((mutations) => {
            for (let i = 0; i < mutations.length; i++) {
                const element = mutations[i].target;

                if (!element.classList) {
                    continue;
                }

                if (element.classList.contains(READY_CLASS)) {
                    leaveEmergency();
                    classObserver.disconnect();

                    return;
                }

                if (element.classList.contains(FAILED_CLASS)) {
                    if (checkoutScriptRan()) {
                        classifySdkFailure('stall', (reason) => enterEmergency(ASSET_SDK_CORE, reason));
                    } else {
                        enterEmergency(ASSET_CHECKOUT_SCRIPT, 'load');
                    }
                }
            }
        }));

        classObserver.observe(document.body, { attributes: true, attributeFilter: ['class'], subtree: true });
    };

    const start = () => {
        if (!isCheckout()) {
            return;
        }

        if (readyTileExists()) {
            ready = true;

            return;
        }

        if (getConfig().sdkUnavailable === true) {
            enterEmergency();
        }

        watchTileClasses();

        // The CDN file hangs, or the payment window never became ready.
        window.setTimeout(safe(() => {
            if (!ready && tileExists() && !readyTileExists()) {
                if (checkoutScriptRan()) {
                    classifySdkFailure('stall', (reason) => enterEmergency(ASSET_SDK_CORE, reason));
                } else {
                    enterEmergency(ASSET_CHECKOUT_SCRIPT, 'stall');
                }
            }
        }), STALL_TIMEOUT_MS);
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', safe(start));
    } else {
        safe(start)();
    }
})();
