/**
 * Opens the TLY Pay Checkout Widget on the PrestaShop checkout page after the order is placed.
 *
 * The Widget script is preloaded when the checkout page is entered. Placing the order with the
 * TLY Pay option submits the module form; this script intercepts that submission, creates the
 * Payment through the module's payment controller (JSON) and opens `open({ paymentId, onClose })`.
 * A close with a paid status continues to the return URL; any other close keeps the checkout page
 * with a notice, and placing the order again reuses the same Payment. When the Widget cannot load
 * or open in time, or the JSON request fails, the buyer continues on the Hosted Checkout page of the
 * same Payment (or the form submits natively, which redirects there).
 *
 * Loader invariants: the UMD Widget assigns a new window.CryptoPay on every execution. Only a
 * v1 API produced by the current attempt is adopted; a failed or stale execution restores the
 * owned API or removes the global, so a later attempt can always load again in this document.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory;
    } else {
        factory(root, root.document, root.tlypayCheckout);
    }
})(typeof window !== 'undefined' ? window : this, function (window, document, config) {
    if (!config || typeof config.scriptUrl !== 'string') {
        return null;
    }
    var timeoutMs = Number(config.timeoutMs);
    var paidStatuses = Array.isArray(config.paidStatuses) ? config.paidStatuses : [];
    var text = config.text || {};
    var widget = null;
    var pending = null;
    var openSeq = 0;

    function valid(candidate) {
        return !!candidate && candidate.contractVersion === 1
            && typeof candidate.open === 'function' && typeof candidate.close === 'function';
    }

    function settleGlobal() {
        if (widget) {
            window.CryptoPay = widget;
        } else {
            delete window.CryptoPay;
        }
    }

    function load() {
        if (widget) {
            return Promise.resolve(widget);
        }
        if (pending) {
            return pending.promise;
        }
        if (window.CryptoPay !== undefined) {
            return Promise.reject(new Error('Widget namespace is in use'));
        }
        var script = document.createElement('script');
        var attempt = { script: script, timer: 0, promise: null };
        attempt.promise = new Promise(function (resolve, reject) {
            var fail = function (error) {
                window.clearTimeout(attempt.timer);
                script.remove();
                pending = null;
                settleGlobal();
                reject(error);
            };
            attempt.timer = window.setTimeout(function () {
                if (pending === attempt) {
                    fail(new Error('Widget timeout'));
                }
            }, timeoutMs);
            script.src = config.scriptUrl;
            script.async = true;
            script.referrerPolicy = 'no-referrer';
            script.onload = function () {
                if (pending !== attempt) {
                    settleGlobal();
                    return;
                }
                window.clearTimeout(attempt.timer);
                var candidate = window.CryptoPay;
                if (!valid(candidate)) {
                    delete window.CryptoPay;
                    script.remove();
                    pending = null;
                    reject(new Error('Widget contract is unavailable'));
                    return;
                }
                widget = candidate;
                pending = null;
                resolve(candidate);
            };
            script.onerror = function () {
                if (pending === attempt) {
                    fail(new Error('Widget load failed'));
                }
            };
        });
        pending = attempt;
        document.head.appendChild(script);
        return attempt.promise;
    }

    /**
     * Opens one Payment and resolves with the close outcome `{ paymentStatus }`. Rejects when the
     * Widget cannot load, open or mount within the deadline; a stale open that resolves after its
     * deadline closes only the overlay it produced.
     */
    function open(paymentId, onMounted) {
        var seq = ++openSeq;
        return new Promise(function (resolve, reject) {
            var expired = false;
            var closed = false;
            var timer = window.setTimeout(function () {
                expired = true;
                if (seq === openSeq && widget) {
                    widget.close();
                }
                reject(new Error('Widget open timeout'));
            }, timeoutMs);
            var onClose = function (outcome) {
                if (closed || expired) {
                    return;
                }
                closed = true;
                window.clearTimeout(timer);
                resolve({
                    paymentStatus: outcome && typeof outcome.paymentStatus === 'string' ? outcome.paymentStatus : null
                });
            };
            load()
                .then(function (api) { return api.open({ paymentId: paymentId, onClose: onClose }); })
                .then(function () {
                    if (expired) {
                        if (seq === openSeq && widget) {
                            widget.close();
                        }
                        return;
                    }
                    window.clearTimeout(timer);
                    if (typeof onMounted === 'function') {
                        onMounted();
                    }
                }, function (error) {
                    window.clearTimeout(timer);
                    if (!expired) {
                        reject(error);
                    }
                });
        });
    }

    function paid(paymentStatus) {
        return paidStatuses.indexOf(paymentStatus) !== -1;
    }

    function notice(form, message) {
        var existing = document.getElementById('tlypay-checkout-notice');
        if (existing) {
            existing.remove();
        }
        var alert = document.createElement('div');
        alert.id = 'tlypay-checkout-notice';
        alert.className = 'alert alert-warning tlypay-checkout-notice';
        alert.setAttribute('role', 'alert');
        alert.textContent = message;
        form.parentNode.insertBefore(alert, form);
    }

    /** PrestaShop adds the disabled class before submitting. Keep the theme's original label and icons. */
    function showOpening() {
        var buttons = document.querySelectorAll('#payment-confirmation button');
        var resets = Array.from(buttons, function (button) {
            var contents = Array.from(button.childNodes);
            var disabled = button.disabled;
            var previousBusy = button.getAttribute('aria-busy');
            button.disabled = true;
            button.classList.add('disabled');
            button.setAttribute('aria-busy', 'true');
            button.textContent = text.opening;
            return function () {
                button.replaceChildren(...contents);
                button.disabled = disabled;
                button.classList.remove('disabled');
                if (previousBusy === null) {
                    button.removeAttribute('aria-busy');
                } else {
                    button.setAttribute('aria-busy', previousBusy);
                }
            };
        });
        return function () {
            resets.splice(0).forEach(function (reset) { reset(); });
        };
    }

    function nativeSubmit(form) {
        form.setAttribute('data-tlypay-native', '1');
        HTMLFormElement.prototype.submit.call(form);
    }

    /** Creates the Payment for the placed order and returns the JSON result of the module. */
    function place(form) {
        var body = new FormData(form);
        body.append('tlypay_json', '1');
        return window.fetch(form.action, {
            method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' }
        }).then(function (response) {
            // Payment may already have finished in another tab. Follow the native confirmation once.
            if (response.redirected && response.ok && new URL(response.url).origin === window.location.origin) {
                window.location.assign(response.url);
                return null;
            }
            if (!response.ok) {
                throw new Error('Payment could not be started');
            }
            return response.json().then(function (result) {
                if (!result || typeof result.payment_id !== 'string' || typeof result.hosted_url !== 'string') {
                    throw new Error('Payment result is invalid');
                }
                return result;
            });
        });
    }

    var busy = false;

    /** Handles one order placement; returns a Promise for tests. */
    function handle(form) {
        if (busy) {
            return Promise.resolve('busy');
        }
        busy = true;
        var restore = showOpening();
        return place(form).then(function (result) {
            if (result === null) {
                return 'paid';
            }
            if (result.mode !== 'embedded' || typeof result.return_url !== 'string') {
                window.location.assign(result.hosted_url);
                return 'hosted';
            }
            return open(result.payment_id, restore).then(function (outcome) {
                // A close can arrive before the mount promise resolves.
                restore();
                if (paid(outcome.paymentStatus)) {
                    window.location.assign(result.return_url);
                    return 'paid';
                }
                var status = outcome.paymentStatus;
                var stopped = ['partially_paid', 'expired', 'cancelled', 'review_required'].indexOf(status) !== -1;
                notice(form, (stopped ? text[status] : text.closed) || '');
                if (stopped) {
                    document.querySelectorAll('#payment-confirmation button').forEach(function (button) {
                        button.classList.add('disabled');
                    });
                }
                return 'closed';
            }, function () {
                window.location.assign(result.hosted_url);
                return 'fallback';
            });
        }, function () {
            nativeSubmit(form);
            return 'native';
        }).finally(function () {
            restore();
            busy = false;
        });
    }

    function intercept(event) {
        var form = event.target;
        if (!form || form.id !== config.formId || form.getAttribute('data-tlypay-native') === '1') {
            return;
        }
        event.preventDefault();
        handle(form);
    }

    var api = { load: load, open: open, paid: paid, handle: handle, intercept: intercept };
    config.api = api;
    if (document && typeof document.addEventListener === 'function') {
        // Native submissions and the theme's jQuery-triggered submit both reach these listeners.
        document.addEventListener('submit', intercept, true);
        if (window.jQuery) {
            window.jQuery(document).on('submit', '#' + config.formId, function (event) {
                if (!event.isDefaultPrevented() && this.getAttribute('data-tlypay-native') !== '1') {
                    event.preventDefault();
                    handle(this);
                }
            });
        }
        load().catch(function () {
            // Preload only; placing the order retries and falls back to Hosted Checkout.
        });
    }
    return api;
});
