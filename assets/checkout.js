(function () {
    'use strict';
    if (!window.MNBSCheckout || !MNBSCheckout.enabled) return;

    var timer = null;
    var observer = null;

    function norm(value) {
        return String(value || '').toLowerCase().replace(/[\s_\-]+/g, '');
    }

    function meta(el) {
        var bits = [
            el.name, el.id, el.getAttribute('autocomplete'),
            el.getAttribute('placeholder'), el.getAttribute('aria-label')
        ];
        if (el.id) {
            var labels = document.getElementsByTagName('label');
            for (var i = 0; i < labels.length; i++) {
                if (labels[i].htmlFor === el.id) {
                    bits.push(labels[i].textContent);
                    break;
                }
            }
        }
        var parentLabel = el.closest('label');
        if (parentLabel) bits.push(parentLabel.textContent);
        return norm(bits.join(' '));
    }

    function checkoutForm() {
        // Elementor / PRO Elements WooCommerce Checkout widget first, then
        // the standard WooCommerce checkout form used by the widget.
        var explicit = document.querySelector(
            '.elementor-widget-woocommerce-checkout-page form.checkout, ' +
            '.elementor-widget-woocommerce-checkout form.checkout, ' +
            '.mnbs-elementor-checkout form.checkout, ' +
            'form.checkout, form.woocommerce-checkout, ' +
            '.wc-block-checkout form, form[name*="checkout" i]'
        );
        if (explicit) return explicit;

        var forms = Array.prototype.slice.call(document.querySelectorAll('form'));
        var best = null;
        var bestScore = 0;
        forms.forEach(function (form) {
            var fields = form.querySelectorAll('input, select, textarea');
            var score = 0;
            Array.prototype.forEach.call(fields, function (el) {
                var key = meta(el);
                if (/phone|mobile|telephone/.test(key)) score += 3;
                if (/email/.test(key)) score += 2;
                if (/billing|shipping|address|customername|fullname/.test(key)) score += 2;
            });
            if (score > bestScore) {
                bestScore = score;
                best = form;
            }
        });
        return best;
    }

    function allFields() {
        var form = checkoutForm();
        var root = form || document;
        return Array.prototype.slice.call(root.querySelectorAll(
            'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="checkbox"]):not([type="radio"]), select, textarea'
        )).filter(function (el) {
            return !el.disabled && el.type !== 'password';
        });
    }

    function findField(patterns, excludePatterns) {
        var fields = allFields();
        for (var i = 0; i < fields.length; i++) {
            var key = meta(fields[i]);
            if (excludePatterns && excludePatterns.some(function (pattern) { return pattern.test(key); })) continue;
            for (var j = 0; j < patterns.length; j++) {
                if (patterns[j].test(key)) return fields[i];
            }
        }
        return null;
    }

    function valueOf(el) {
        return el && el.value ? String(el.value).trim() : '';
    }

    function getNotice() {
        return document.querySelector('.mnbs-privacy-notice');
    }

    function ensureAttemptField() {
        var form = checkoutForm();
        if (!form || !MNBSCheckout.attemptKey) return;
        var field = form.querySelector('input[name="mnbs_attempt_key"]');
        if (!field) {
            field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'mnbs_attempt_key';
            form.appendChild(field);
        }
        field.value = MNBSCheckout.attemptKey;
    }

    function isCheckoutContext() {
        var url = String(window.location.href).toLowerCase();
        var hasCheckoutUrl = /checkout|order.?form|place.?order/.test(url);
        var hasWooCheckout = !!document.querySelector(
            '.elementor-widget-woocommerce-checkout-page, .elementor-widget-woocommerce-checkout, ' +
            '.mnbs-elementor-checkout form.checkout, form.checkout, .woocommerce-checkout, ' +
            '[data-block-name*="checkout"], .wc-block-checkout'
        );
        var hasContactFields = !!findField([
            /billing(phone|email|first|last|address)/,
            /customer(phone|email|name|address)/,
            /shipping(phone|address)/
        ]);
        return hasCheckoutUrl || hasWooCheckout || hasContactFields;
    }

    function injectPrivacyNotice() {
        if (getNotice() || !isCheckoutContext()) return;
        var form = checkoutForm();
        if (!form) return;

        var wrap = document.createElement('div');
        wrap.className = 'mnbs-privacy-notice';
        wrap.setAttribute('role', 'note');
        wrap.style.cssText = 'margin:12px 0 16px;padding:10px 12px;border-left:3px solid #1687a7;background:#f3f8fa;color:#334155;font-size:13px;line-height:1.55;';
        var business = (MNBSCheckout.businessName || document.title || 'এই ওয়েবসাইট');
        wrap.textContent = business + ' আপনার Checkout-এ স্বেচ্ছায় দেওয়া যোগাযোগ ও কার্টের তথ্য অর্ডার অসম্পূর্ণ থাকলে তা শনাক্ত ও সহায়তার জন্য সংরক্ষণ করতে পারে। বিস্তারিত জানতে Privacy Policy দেখুন।';
        form.insertBefore(wrap, form.firstChild);
        ensureAttemptField();
    }

    function readData() {
        var first = valueOf(findField([/billingfirstname/, /shippingfirstname/, /customerfirstname/, /(^|[^a-z])firstname/]));
        var last = valueOf(findField([/billinglastname/, /shippinglastname/, /customerlastname/, /(^|[^a-z])lastname/]));
        var full = valueOf(findField([/fullname/, /customername/, /billingname/, /yourname/, /contactname/]));
        var phone = valueOf(findField([/billingphone/, /shippingphone/, /customerphone/, /phone/, /mobile/, /telephone/, /whatsapp/]));
        var email = valueOf(findField([/billingemail/, /customeremail/, /email/]));
        // Never mistake an 'Email Address' field for the physical delivery address.
        var address = valueOf(findField([
            /billingaddress1/, /shippingaddress1/, /billingstreet/, /shippingstreet/,
            /fulladdress/, /customeraddress/, /streetaddress/, /addressline1/, /address/
        ], [/email/, /phone/, /mobile/, /telephone/]));

        if (!full && (first || last)) full = (first + ' ' + last).trim();

        return { firstName: full || first, lastName: full ? '' : last, phone: phone, email: email, address: address };
    }

    function postCapture() {
        // Never collect until the privacy notice is visibly present and the visitor
        // has entered at least one contact detail in the checkout form.
        if (!getNotice()) return;
        ensureAttemptField();
        var data = readData();
        if (!data.firstName && !data.lastName && !data.phone && !data.email && !data.address) return;
        if (!data.firstName && !data.phone && !data.email) return;

        var body = new URLSearchParams();
        body.set('action', 'mnbs_capture_checkout');
        body.set('nonce', MNBSCheckout.nonce);
        body.set('sessionKey', MNBSCheckout.sessionKey);
        body.set('attemptKey', MNBSCheckout.attemptKey);
        body.set('noticeShown', '1');
        body.set('firstName', data.firstName);
        body.set('lastName', data.lastName);
        body.set('phone', data.phone);
        body.set('email', data.email);
        body.set('address', data.address);
        body.set('sourcePlatform', (MNBSCheckout.elementorCheckout === '1' ||
            document.querySelector('.elementor-widget-woocommerce-checkout-page, .elementor-widget-woocommerce-checkout, .mnbs-elementor-checkout'))
            ? 'elementor_pro_elements' : 'wordpress_woocommerce');

        window.fetch(MNBSCheckout.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (!result || !result.success) {
                // Keep failures visible in the browser console for troubleshooting.
                console.warn('MN Business checkout capture was not saved.', result && result.data ? result.data : result);
            }
        }).catch(function (error) {
            console.warn('MN Business checkout capture request failed.', error);
        });
    }

    function scheduleCapture() {
        window.clearTimeout(timer);
        timer = window.setTimeout(postCapture, 1200);
    }

    function bindEvents() {
        document.addEventListener('input', function (event) {
            if (event.target && event.target.matches('input, select, textarea')) scheduleCapture();
        }, true);
        document.addEventListener('change', function (event) {
            if (!event.target) return;
            scheduleCapture();
        }, true);
        document.addEventListener('blur', function (event) {
            if (event.target && event.target.matches('input, select, textarea')) scheduleCapture();
        }, true);
        // Elementor/WooCommerce may refresh the order summary asynchronously.
        if (window.jQuery) {
            window.jQuery(document.body).on('updated_checkout wc-blocks_checkout_update_order_processed', scheduleCapture);
        }
    }

    function init() {
        injectPrivacyNotice();
        bindEvents();
        if (window.MutationObserver && document.body) {
            observer = new MutationObserver(function () { injectPrivacyNotice(); });
            observer.observe(document.body, {childList: true, subtree: true});
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
