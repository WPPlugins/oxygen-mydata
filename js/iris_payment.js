/**
 * IRIS Direct payment handler
 * Plain JS module to attach click handler to the IRIS button inside the Oxygen modal.
 *
 * Notes:
 * - Replace '/your-iris-session-url' with your server endpoint that returns the IRIS session signature.
 * - The modal provides a button with id 'irisButton' and class 'iris-button'. We bind to both safely.
 */
jQuery( document ).ready(
    function ( $ ) {
        'use strict';

        // Read IRIS config from window and validate required fields. Stop early if invalid.
        var config = (window.OXY_IRIS_CONFIG && typeof window.OXY_IRIS_CONFIG === 'object') ? window.OXY_IRIS_CONFIG : null;

        // Minimal required keys for this script to operate
        var requiredKeys = ['ajaxUrl', 'nonce', 'orderId', 'orderKey', 'amount', 'publicKey', 'callbackUrl'];
        var missing = [];

        if (config) {
            for (var i = 0; i < requiredKeys.length; i++) {
                var k = requiredKeys[i];
                if (!(k in config) || config[k] === undefined || config[k] === null || config[k] === '') {
                    missing.push(k);
                }
            }
        }

        if (!config || missing.length) {
            console.error('OXY_IRIS_CONFIG is missing or invalid. Aborting IRIS payment script.', {
                hasConfig: !!config,
                missingKeys: missing
            });
            return;
        }

        function generateUUID() {
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                var r = Math.random() * 16 | 0;
                var v = c === 'x' ? r : (r & 0x3 | 0x8);
                return v.toString(16);
            });
        }

        const irisCallbackHandler = async (data) => {
            const payload = {
                action: 'oxygen_everypay_create_iris_session',
                _wpnonce: config.nonce,
                order_id: config.orderId,
                order_key: config.orderKey,
                amount: config.amount,
                currency: 'EUR',
                country: config.country || 'GR',
                merchantName: config.merchantName,
                uuid: data.uuid,
                payment_id: config.payment_id
            };

            $( '.overlay_loader' ).show();

            const res = await fetch(config.ajaxUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams(payload).toString()
            });

            if (!res.ok) {
                $( '.overlay_loader' ).hide();
                throw new Error('HTTP ' + res.status);
            }

            const json = await res.json();

            if (json && json.success && json.data && json.data.signature) {
               $( '.overlay_loader' ).hide();
                return json.data.signature;
            }

            throw new Error((json && json.message) ? json.message : 'Invalid response from IRIS session');
        };

        async function processIrisPayment(data, sessionSignature) {
            try {
                // Use server-provided public callback URL so EveryPay posts back to our plugin endpoint
                var callbackUrl = config.callbackUrl;

                var paymentData = {
                    flow: 'direct',
                    token: sessionSignature,
                    pk: config.publicKey,
                    amount: config.amount,
                    currency: 'EUR',
                    uuid: data.uuid,
                    callback_url: callbackUrl
                };

                // console.log('Sending payment request via form submission:', paymentData);

                var form = document.createElement('form');
                form.method = 'POST';
                form.action = 'https://payform-api.everypay.gr/api/payment-methods/iris';
                form.style.display = 'none';

                Object.keys(paymentData).forEach(function (key) {
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = key;
                    input.value = paymentData[key];
                    form.appendChild(input);
                });

                document.body.appendChild(form);
                form.submit();

                setTimeout(function () {
                    if (form.parentNode) {
                        document.body.removeChild(form);
                    }
                }, 100);
            } catch (error) {
                console.error('Payment processing failed:', error);
            }
        }

        async function handleIrisClick(e) {
            if (e.cancelable) e.preventDefault();
            try {
                var data = {
                    uuid: generateUUID(),
                    amount: config.amount,
                    currency: 'EUR',
                    merchantName: config.merchantName,
                    country: 'GR'
                };

                var sessionSignature = await irisCallbackHandler(data);
                if (sessionSignature) {
                    await processIrisPayment(data, sessionSignature);
                } else {
                    throw new Error('Failed to validate Iris sessionSignature');
                }
            } catch (error) {
                console.error('Iris click handler failed:', error);
            }
        }

        function bindIrisButtons() {
            var btnById = document.getElementById('irisButton');
            if (btnById) {
                btnById.addEventListener('click', handleIrisClick, { passive: false });
            }
            var classButtons = document.querySelectorAll('.iris-button');
            if (classButtons && classButtons.length) {
                classButtons.forEach(function (btn) {
                    // Avoid double-binding the same element if it is the same as btnById
                    if (!btn.__irisBound) {
                        btn.addEventListener('click', handleIrisClick, { passive: false });
                        btn.__irisBound = true;
                    }
                });
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                // console.log('Iris Direct page loaded with config:', config);
                bindIrisButtons();
            });
        } else {
            // console.log('Iris Direct page loaded with config:', config);
            bindIrisButtons();
        }
});
