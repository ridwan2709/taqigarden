/**
 * Public Site Settings Sync (WhatsApp, Contact Info & Accepted Payment Methods)
 * Reads data/site-settings.json and syncs dynamic contact links & payment details across public pages.
 */
(function (global) {
    'use strict';

    function esc(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function applyWhatsappNumber(waNumber) {
        var digits = String(waNumber || '').replace(/\D+/g, '');
        if (!digits) return;

        if (global.ShopifyConfig) {
            global.ShopifyConfig.whatsappNumber = digits;
        }

        document.querySelectorAll('a[href*="wa.me/"]').forEach(function (link) {
            var href = link.getAttribute('href') || '';
            var updated = href.replace(/https?:\/\/wa\.me\/\d+/i, 'https://wa.me/' + digits);
            if (updated !== href) {
                link.setAttribute('href', updated);
            }
        });
    }

    var cachedContactSettings = null;

    function applyWhatsappGroupCta(contact) {
        if (!contact) return;
        var rawUrl = String(contact.whatsappGroupUrl || '').trim();
        var isValid = Boolean(contact.whatsappGroupEnabled && /^https?:\/\//i.test(rawUrl));
        var label = String(contact.whatsappGroupLabel || 'Join WhatsApp Group').trim() || 'Join WhatsApp Group';

        var sectionEl = document.getElementById('waCommunitySection');
        if (sectionEl) {
            sectionEl.classList.toggle('hidden', !isValid);
        }

        document.querySelectorAll('[data-wa-group-cta]').forEach(function (cta) {
            if (isValid) {
                cta.setAttribute('href', rawUrl);
                cta.classList.remove('hidden');
                var labelSpan = cta.querySelector('.wa-group-cta-label');
                if (labelSpan) {
                    labelSpan.textContent = label;
                }
            } else {
                cta.classList.add('hidden');
                cta.removeAttribute('href');
            }
        });
    }

    function applyContactPageFields(contact) {
        if (!contact) return;
        var addrEl = document.getElementById('contactAddress');
        var phoneEl = document.getElementById('contactPhone');
        var hoursEl = document.getElementById('contactHours');
        var emailEl = document.getElementById('contactEmail');

        if (addrEl && contact.address) {
            addrEl.innerHTML = esc(contact.address).replace(/\r?\n/g, '<br>');
        }
        if (phoneEl && contact.phoneDisplay) {
            phoneEl.textContent = contact.phoneDisplay;
        }
        if (hoursEl && contact.businessHours) {
            hoursEl.textContent = contact.businessHours;
        }
        if (emailEl && contact.email) {
            emailEl.textContent = contact.email;
        }
    }

    function renderPaymentMethodsBox(payments) {
        var box = document.getElementById('paymentMethodsBox');
        if (!box || !payments) return;

        var cards = [];
        if (payments.shopifyCheckoutEnabled !== false) {
            cards.push([
                '<div class="p-4 rounded-xl bg-[#f9f7f2] border border-[#2d4a3e]/10">',
                '  <p class="text-xs font-bold uppercase tracking-wider text-[#2d4a3e] mb-1">Shopify Secure Checkout</p>',
                '  <p class="text-xs text-gray-600 leading-relaxed">Pay instantly online via enabled Shopify checkout methods (Cards / PayPal / Express).</p>',
                '</div>'
            ].join('\n'));
        }

        if (payments.wiseEnabled) {
            cards.push([
                '<div class="p-4 rounded-xl bg-[#f9f7f2] border border-[#2d4a3e]/10">',
                '  <p class="text-xs font-bold uppercase tracking-wider text-[#2d4a3e] mb-1">' + esc(payments.wiseTitle || 'Wise Transfer') + '</p>',
                payments.wiseAccountName ? '  <p class="text-xs font-semibold text-gray-800">' + esc(payments.wiseAccountName) + '</p>' : '',
                payments.wiseDetails ? '  <p class="text-xs text-gray-600 whitespace-pre-line mt-1">' + esc(payments.wiseDetails) + '</p>' : '',
                '</div>'
            ].join('\n'));
        }

        if (payments.bankEnabled) {
            cards.push([
                '<div class="p-4 rounded-xl bg-[#f9f7f2] border border-[#2d4a3e]/10">',
                '  <p class="text-xs font-bold uppercase tracking-wider text-[#2d4a3e] mb-1">' + esc(payments.bankTitle || 'Bank Wire Transfer') + '</p>',
                payments.bankName ? '  <p class="text-xs font-semibold text-gray-800">' + esc(payments.bankName) + '</p>' : '',
                payments.bankAccount ? '  <p class="text-xs font-mono text-gray-700 mt-0.5">' + esc(payments.bankAccount) + '</p>' : '',
                payments.bankDetails ? '  <p class="text-xs text-gray-600 mt-1">' + esc(payments.bankDetails) + '</p>' : '',
                '</div>'
            ].join('\n'));
        }

        if (payments.paypalEnabled) {
            var safeLink = (payments.paypalLink && /^https?:\/\//i.test(payments.paypalLink)) ? payments.paypalLink : '';
            cards.push([
                '<div class="p-4 rounded-xl bg-[#f9f7f2] border border-[#2d4a3e]/10">',
                '  <p class="text-xs font-bold uppercase tracking-wider text-[#2d4a3e] mb-1">PayPal</p>',
                payments.paypalEmail ? '  <p class="text-xs text-gray-700">' + esc(payments.paypalEmail) + '</p>' : '',
                safeLink ? '  <a href="' + esc(safeLink) + '" target="_blank" rel="noopener noreferrer" class="inline-block mt-1.5 text-xs font-semibold text-[#4f7962] hover:underline">Pay via PayPal Link &rarr;</a>' : '',
                '</div>'
            ].join('\n'));
        }

        if (cards.length === 0) {
            box.classList.add('hidden');
            return;
        }

        var noteHtml = payments.paymentNote
            ? '<p class="text-xs text-gray-500 mt-4 text-center">' + esc(payments.paymentNote) + '</p>'
            : '';

        box.innerHTML = [
            '<h3 class="text-sm font-bold uppercase tracking-[0.16em] text-[#2d4a3e] text-center mb-4">Accepted Payment Methods</h3>',
            '<div class="grid grid-cols-1 md:grid-cols-' + Math.min(cards.length, 3) + ' gap-4">',
            cards.join('\n'),
            '</div>',
            noteHtml
        ].join('\n');
        box.classList.remove('hidden');
    }

    function bindNewsletterForms() {
        document.querySelectorAll('.taqi-newsletter-form').forEach(function (form) {
            if (form.dataset.bound === '1') return;
            form.dataset.bound = '1';

            form.addEventListener('submit', async function (e) {
                e.preventDefault();
                var emailInput = form.querySelector('.taqi-newsletter-email') || form.querySelector('input[type="email"]');
                var submitBtn = form.querySelector('.taqi-newsletter-btn') || form.querySelector('button[type="submit"]');
                var statusEl = form.querySelector('.taqi-newsletter-status');
                var emailVal = emailInput ? emailInput.value.trim() : '';

                if (!emailVal) return;

                var origBtnText = submitBtn ? submitBtn.textContent : 'Subscribe';
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = '...';
                }
                if (statusEl) {
                    statusEl.className = 'taqi-newsletter-status text-xs text-gray-300 mt-1';
                    statusEl.textContent = 'Submitting...';
                }

                try {
                    var res = await fetch('api/public_forms.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ action: 'newsletter', email: emailVal })
                    });
                    var data = await res.json();
                    if (!res.ok || !data.success) {
                        throw new Error((data && data.message) || 'Subscription failed.');
                    }
                    if (statusEl) {
                        statusEl.className = 'taqi-newsletter-status text-xs text-emerald-200 mt-1';
                        statusEl.textContent = data.message || 'Thank you for subscribing!';
                    }
                    if (!data.alreadySubscribed) {
                        form.reset();
                    }
                } catch (err) {
                    if (statusEl) {
                        statusEl.className = 'taqi-newsletter-status text-xs text-amber-200 mt-1';
                        statusEl.textContent = err.message || 'Unable to subscribe right now.';
                    }
                } finally {
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.textContent = origBtnText;
                    }
                }
            });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        bindNewsletterForms();
        global.addEventListener('taqi:footerLoaded', function () {
            bindNewsletterForms();
            if (cachedContactSettings) {
                applyWhatsappNumber(cachedContactSettings.whatsappNumber);
                applyWhatsappGroupCta(cachedContactSettings);
            }
        });

        fetch('data/site-settings.json?v=' + Date.now())
            .then(function (res) {
                if (!res.ok) throw new Error('Site settings not found');
                return res.json();
            })
            .then(function (data) {
                if (!data || typeof data !== 'object') return;
                if (data.contact) {
                    cachedContactSettings = data.contact;
                    applyWhatsappNumber(data.contact.whatsappNumber);
                    setTimeout(function () { applyWhatsappNumber(data.contact.whatsappNumber); }, 900);
                    applyContactPageFields(data.contact);
                    applyWhatsappGroupCta(data.contact);
                }
                if (data.payments) {
                    renderPaymentMethodsBox(data.payments);
                }
            })
            .catch(function () {});
    });
})(window);
