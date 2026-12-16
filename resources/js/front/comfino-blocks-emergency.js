/*
 * ComfinoPay emergency mode for the WooCommerce Blocks checkout.
 *
 * The ComfinoPay payment method of the Blocks checkout is registered by the CDN script
 * comfino-woocommerce-blocks.min.js. When the shopper's browser cannot load it, ComfinoPay would not be offered at
 * all. This local script runs after it (a failed <script src> does not stop the scripts that follow) and, if no
 * ComfinoPay payment method was registered, registers a plain one: the label with the local logo, a short note
 * instead of the payment window, and the comfino_sdk_unavailable flag in the payment data, so the shop sends the
 * order with the default financing offer. comfino-emergency.js is told through the `comfino:emergency` event
 * (emergency mode, report to the shop).
 *
 * It never throws into the page: a failure here cannot stop other payment methods.
 */
(() => {
    'use strict';

    const ASSET_CHECKOUT_SCRIPT = 1;
    const METHOD_NAME = 'comfino';

    const isRegistered = (registry) => {
        if (window.__comfinoRegistrarLoaded === true) {
            return true;
        }

        if (typeof registry.getPaymentMethods === 'function') {
            const methods = registry.getPaymentMethods();

            return !!methods && Object.prototype.hasOwnProperty.call(methods, METHOD_NAME);
        }

        // Older Blocks without getPaymentMethods(): the CDN script loads the SDK right after registering the method.
        return Object.prototype.hasOwnProperty.call(window, '__comfinoSdkPromise');
    };

    const signalEmergency = () => {
        try {
            document.dispatchEvent(new CustomEvent('comfino:emergency', {
                detail: { asset: ASSET_CHECKOUT_SCRIPT, reason: 'load' }
            }));
        } catch (error) {
            // Very old browsers without CustomEvent: the payment method still works.
        }
    };

    try {
        const wc = window.wc;
        const registry = wc && wc.wcBlocksRegistry;

        if (!registry || typeof registry.registerPaymentMethod !== 'function' || !window.wp || !window.wp.element) {
            return;
        }

        if (isRegistered(registry)) {
            return;
        }

        const data = wc.wcSettings && typeof wc.wcSettings.getSetting === 'function' ? wc.wcSettings.getSetting('comfino_data', {}) : {};
        const settings = data && typeof data.emergency === 'object' && data.emergency !== null ? data.emergency : {};
        const title = typeof settings.title === 'string' && settings.title !== '' ? settings.title : 'ComfinoPay';
        const note = typeof settings.note === 'string' ? settings.note : '';
        // PHP array_filter() keeps the keys, so the list may arrive as an object.
        const features = data && data.supports && typeof data.supports === 'object'
            ? Object.keys(data.supports).map((key) => data.supports[key])
            : ['products'];
        const { createElement, Fragment, useEffect } = window.wp.element;

        const Content = (props) => {
            const eventRegistration = props.eventRegistration;
            const emitResponse = props.emitResponse;

            useEffect(() => eventRegistration.onPaymentSetup(() => ({
                type: emitResponse.responseTypes.SUCCESS,
                meta: {
                    paymentMethodData: {
                        comfino_loan_type: '',
                        comfino_loan_term: '0',
                        comfino_sdk_unavailable: '1'
                    }
                }
            })), [eventRegistration.onPaymentSetup, emitResponse.responseTypes.SUCCESS]);

            return createElement('p', { className: 'comfino-emergency-note-blocks' }, note);
        };

        const label = typeof settings.logoUrl === 'string' && settings.logoUrl !== ''
            ? createElement(
                Fragment,
                null,
                createElement('span', null, title),
                createElement('img', {
                    src: settings.logoUrl,
                    alt: title,
                    style: { maxHeight: '24px', width: 'auto', verticalAlign: 'middle', marginLeft: '10px' }
                })
            )
            : title;

        registry.registerPaymentMethod({
            name: METHOD_NAME,
            label: label,
            content: createElement(Content),
            edit: createElement('div', null, title),
            canMakePayment: () => true,
            ariaLabel: title,
            supports: { features: features },
            paymentMethodId: METHOD_NAME,
            savedTokenComponent: null
        });

        signalEmergency();
    } catch (error) {
        // Nothing to do: the checkout keeps the other payment methods.
    }
})();
