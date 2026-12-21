/**
 * Shopify Slide-Over Cart Drawer & Toast Manager for Taqi Garden
 * Persists cart ID in localStorage and syncs via Shopify Storefront Cart API.
 */
(function (global) {
    'use strict';

    var CART_STORAGE_KEY = 'taqi_shopify_cart_id';
    var currentCart = null;
    var isDrawerMounted = false;

    function getClient() {
        return global.ShopifyClient;
    }

    function escapeHtml(text) {
        return String(text || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showToast(message, type) {
        var existing = document.getElementById('taqiStoreToastContainer');
        if (!existing) {
            existing = document.createElement('div');
            existing.id = 'taqiStoreToastContainer';
            existing.className = 'fixed top-5 right-5 z-[120] flex flex-col gap-2 max-w-sm w-full pointer-events-none px-4 sm:px-0';
            document.body.appendChild(existing);
        }

        var toneClasses = {
            success: 'bg-[#2d4a3e] text-white border-[#4f7962]',
            warning: 'bg-amber-600 text-white border-amber-500',
            error: 'bg-red-600 text-white border-red-500'
        };
        var tone = toneClasses[type] || toneClasses.success;

        var toast = document.createElement('div');
        toast.setAttribute('role', 'status');
        toast.className = 'pointer-events-auto flex items-center gap-3 px-4 py-3 rounded-xl shadow-lg border text-sm font-medium transition-all duration-200 opacity-0 translate-y-2 ' + tone;

        var iconEl = document.createElement('span');
        iconEl.innerHTML = type === 'error'
            ? '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m0 3.75h.008v.008H12v-.008zM21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
            : '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>';

        var textEl = document.createElement('span');
        textEl.className = 'flex-1 leading-snug';
        textEl.textContent = message;

        toast.appendChild(iconEl);
        toast.appendChild(textEl);
        existing.appendChild(toast);

        requestAnimationFrame(function () {
            toast.classList.remove('opacity-0', 'translate-y-2');
        });

        setTimeout(function () {
            toast.classList.add('opacity-0', '-translate-y-2');
            setTimeout(function () {
                if (toast.parentNode) toast.parentNode.removeChild(toast);
            }, 220);
        }, 3200);
    }

    function mountDrawer() {
        if (isDrawerMounted || document.getElementById('shopifyCartBackdrop')) {
            isDrawerMounted = true;
            return;
        }
        isDrawerMounted = true;

        var wrapper = document.createElement('div');
        wrapper.innerHTML = [
            '<div id="shopifyCartBackdrop" class="fixed inset-0 bg-black/50 backdrop-blur-[1px] z-[90] hidden opacity-0 transition-opacity duration-200"></div>',
            '<aside id="shopifyCartDrawer" aria-label="Shopping Cart" class="fixed inset-y-0 right-0 w-full max-w-md bg-white shadow-2xl z-[100] transform translate-x-full transition-transform duration-300 flex flex-col">',
            '  <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">',
            '    <div class="flex items-center gap-2.5">',
            '      <svg class="w-5 h-5 text-[#2d4a3e]" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z"/></svg>',
            '      <h2 class="text-lg font-bold text-gray-900 brand-font">Your Cart</h2>',
            '      <span id="shopifyCartDrawerCount" class="text-xs px-2 py-0.5 rounded-full bg-emerald-50 text-[#2d4a3e] font-semibold">0</span>',
            '    </div>',
            '    <button type="button" id="shopifyCartCloseBtn" aria-label="Close cart" class="p-2 text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-lg transition-colors">',
            '      <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>',
            '    </button>',
            '  </div>',
            '  <div id="shopifyCartBody" class="flex-1 overflow-y-auto px-6 py-4 space-y-4"></div>',
            '  <div id="shopifyCartFooter" class="border-t border-gray-100 px-6 py-5 bg-[#f9f7f2] space-y-3.5 hidden">',
            '    <form id="shopifyPromoForm" class="space-y-2">',
            '      <div class="flex gap-2">',
            '        <input type="text" id="shopifyPromoInput" placeholder="Promo / Voucher code" class="flex-1 px-3 py-2 bg-white border border-gray-200 rounded-lg text-xs uppercase font-mono focus:ring-2 focus:ring-[#2d4a3e] focus:border-transparent outline-none">',
            '        <button type="submit" id="shopifyPromoApplyBtn" class="px-3.5 py-2 rounded-lg bg-[#2d4a3e] text-white text-xs font-semibold hover:bg-[#4f7962] transition disabled:opacity-60">Apply</button>',
            '      </div>',
            '      <div id="shopifyPromoAppliedWrap" class="hidden flex flex-wrap gap-1.5"></div>',
            '    </form>',
            '    <div class="space-y-1.5 pt-1 border-t border-gray-200/70">',
            '      <div class="flex items-center justify-between text-xs text-gray-600">',
            '        <span>Subtotal</span>',
            '        <span id="shopifyCartSubtotal" class="font-semibold text-gray-800">$0.00</span>',
            '      </div>',
            '      <div id="shopifyCartDiscountRow" class="hidden flex items-center justify-between text-xs text-emerald-700 font-medium">',
            '        <span>Discount</span>',
            '        <span id="shopifyCartDiscountAmount">-$0.00</span>',
            '      </div>',
            '      <div class="flex items-center justify-between text-sm pt-1">',
            '        <span class="font-semibold text-gray-800">Estimated Total</span>',
            '        <span id="shopifyCartTotal" class="text-lg font-bold text-[#2d4a3e]">$0.00</span>',
            '      </div>',
            '    </div>',
            '    <p class="text-xs text-gray-500">Shipping &amp; taxes calculated at Shopify checkout.</p>',
            '    <a id="shopifyCheckoutBtn" href="#" class="w-full inline-flex items-center justify-center gap-2 bg-[#2d4a3e] text-white py-3.5 px-5 rounded-xl font-semibold text-sm hover:bg-[#4f7962] transition-all duration-200 shadow-sm hover:shadow">',
            '      <span>Checkout via Shopify</span>',
            '      <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3"/></svg>',
            '    </a>',
            '  </div>',
            '</aside>'
        ].join('\n');

        while (wrapper.firstChild) {
            document.body.appendChild(wrapper.firstChild);
        }

        document.getElementById('shopifyCartBackdrop').addEventListener('click', closeDrawer);
        document.getElementById('shopifyCartCloseBtn').addEventListener('click', closeDrawer);
        var promoForm = document.getElementById('shopifyPromoForm');
        if (promoForm) {
            promoForm.addEventListener('submit', function (e) {
                e.preventDefault();
                var input = document.getElementById('shopifyPromoInput');
                var btn = document.getElementById('shopifyPromoApplyBtn');
                var code = input ? input.value.trim().toUpperCase() : '';
                if (!code) return;
                applyDiscountCode(code, btn, input);
            });
        }
        var appliedWrap = document.getElementById('shopifyPromoAppliedWrap');
        if (appliedWrap) {
            appliedWrap.addEventListener('click', function (e) {
                var remBtn = e.target.closest('[data-remove-promo]');
                if (!remBtn) return;
                var code = remBtn.getAttribute('data-remove-promo');
                removeDiscountCode(code, remBtn);
            });
        }
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeDrawer();
        });
    }

    function updateBadges(totalQty) {
        var count = Number(totalQty) || 0;
        var badges = document.querySelectorAll('#cartBadge, #shopifyCartDrawerCount');
        for (var i = 0; i < badges.length; i++) {
            badges[i].textContent = String(count);
        }
    }

    function renderDrawerContent() {
        mountDrawer();
        var body = document.getElementById('shopifyCartBody');
        var footer = document.getElementById('shopifyCartFooter');
        var subtotalEl = document.getElementById('shopifyCartSubtotal');
        var discountRowEl = document.getElementById('shopifyCartDiscountRow');
        var discountAmountEl = document.getElementById('shopifyCartDiscountAmount');
        var totalEl = document.getElementById('shopifyCartTotal');
        var promoWrap = document.getElementById('shopifyPromoAppliedWrap');
        var checkoutBtn = document.getElementById('shopifyCheckoutBtn');
        var client = getClient();

        if (!body || !footer) return;

        var cfg = global.ShopifyConfig || {};
        if (typeof cfg.isConfigured !== 'function' || !cfg.isConfigured()) {
            footer.classList.add('hidden');
            body.innerHTML = [
                '<div class="text-center py-12 px-4">',
                '  <p class="text-sm font-semibold text-gray-800 mb-2">Shopify Belum Dikonfigurasi</p>',
                '  <p class="text-xs text-gray-500 leading-relaxed">Lengkapi <code class="bg-gray-100 px-1.5 py-0.5 rounded">storeDomain</code> dan <code class="bg-gray-100 px-1.5 py-0.5 rounded">storefrontAccessToken</code> pada file <code class="bg-gray-100 px-1.5 py-0.5 rounded">js/shopify-config.js</code> untuk mengaktifkan keranjang belanja.</p>',
                '</div>'
            ].join('\n');
            updateBadges(0);
            return;
        }

        var edges = (currentCart && currentCart.lines && currentCart.lines.edges) || [];
        var totalQuantity = currentCart ? currentCart.totalQuantity : 0;
        updateBadges(totalQuantity);

        if (edges.length === 0) {
            footer.classList.add('hidden');
            body.innerHTML = [
                '<div class="text-center py-16 px-4">',
                '  <svg class="w-12 h-12 mx-auto text-gray-300 mb-3" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007z"/></svg>',
                '  <p class="text-gray-700 font-medium mb-1">Your cart is empty</p>',
                '  <p class="text-xs text-gray-500 mb-6">Explore our plant collection and add your favorites.</p>',
                '  <a href="koleksi.html" class="inline-block px-5 py-2.5 rounded-full bg-[#2d4a3e] text-white text-xs font-semibold uppercase tracking-wider hover:bg-[#4f7962] transition-colors">Browse Plants</a>',
                '</div>'
            ].join('\n');
            return;
        }

        var htmlParts = [];
        for (var i = 0; i < edges.length; i++) {
            var line = edges[i].node;
            var merch = line.merchandise || {};
            var product = merch.product || {};
            var imgUrl = (merch.image && merch.image.url) || 'https://via.placeholder.com/120x120?text=Plant';
            var variantLabel = merch.title && merch.title !== 'Default Title' ? merch.title : '';
            var lineCost = line.cost && line.cost.totalAmount ? line.cost.totalAmount : merch.price;
            var formattedPrice = client ? client.formatMoney(lineCost.amount, lineCost.currencyCode) : lineCost.amount;

            htmlParts.push([
                '<div class="flex gap-3.5 p-3 rounded-xl border border-gray-100 bg-white shadow-sm">',
                '  <a href="plant-detail.html?handle=' + encodeURIComponent(product.handle || '') + '" class="w-20 h-20 rounded-lg overflow-hidden bg-gray-100 flex-shrink-0">',
                '    <img src="' + escapeHtml(imgUrl) + '" alt="' + escapeHtml(product.title || 'Plant') + '" class="w-full h-full object-cover">',
                '  </a>',
                '  <div class="flex-1 min-w-0">',
                '    <div class="flex items-start justify-between gap-2">',
                '      <a href="plant-detail.html?handle=' + encodeURIComponent(product.handle || '') + '" class="text-sm font-semibold text-gray-900 hover:text-[#2d4a3e] leading-snug">' + escapeHtml(product.title || 'Plant') + '</a>',
                '      <button type="button" data-cart-remove="' + escapeHtml(line.id) + '" aria-label="Remove item" class="text-gray-400 hover:text-red-600 p-1 transition-colors">',
                '        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/></svg>',
                '      </button>',
                '    </div>',
                variantLabel ? '    <p class="text-xs text-gray-500 mt-0.5">' + escapeHtml(variantLabel) + '</p>' : '',
                '    <div class="flex items-center justify-between mt-3">',
                '      <div class="inline-flex items-center border border-gray-200 rounded-lg">',
                '        <button type="button" data-cart-qty="' + escapeHtml(line.id) + '" data-next-qty="' + (line.quantity - 1) + '" class="px-2.5 py-1 text-xs font-semibold text-gray-600 hover:bg-gray-100 rounded-l-lg transition-colors">-</button>',
                '        <span class="px-2.5 py-1 text-xs font-semibold text-gray-800">' + line.quantity + '</span>',
                '        <button type="button" data-cart-qty="' + escapeHtml(line.id) + '" data-next-qty="' + (line.quantity + 1) + '" class="px-2.5 py-1 text-xs font-semibold text-gray-600 hover:bg-gray-100 rounded-r-lg transition-colors">+</button>',
                '      </div>',
                '      <span class="text-sm font-bold text-[#2d4a3e]">' + escapeHtml(formattedPrice) + '</span>',
                '    </div>',
                '  </div>',
                '</div>'
            ].join('\n'));
        }

        body.innerHTML = htmlParts.join('\n');
        bindLineActions(body);

        var subtotal = currentCart.cost && currentCart.cost.subtotalAmount;
        var totalCost = (currentCart.cost && currentCart.cost.totalAmount) || subtotal;
        if (subtotalEl && subtotal) {
            subtotalEl.textContent = client ? client.formatMoney(subtotal.amount, subtotal.currencyCode) : subtotal.amount;
        }

        // Discount allocations & codes breakdown
        var allocations = Array.isArray(currentCart.discountAllocations) ? currentCart.discountAllocations : [];
        var totalDiscount = 0;
        var discountCurrency = (subtotal && subtotal.currencyCode) || 'USD';
        for (var a = 0; a < allocations.length; a++) {
            var allocAmt = allocations[a] && allocations[a].discountedAmount;
            if (allocAmt && allocAmt.amount) {
                totalDiscount += parseFloat(allocAmt.amount) || 0;
                if (allocAmt.currencyCode) discountCurrency = allocAmt.currencyCode;
            }
        }
        if (discountRowEl && discountAmountEl) {
            if (totalDiscount > 0) {
                var formattedDisc = client ? client.formatMoney(totalDiscount, discountCurrency) : String(totalDiscount);
                discountAmountEl.textContent = '-' + formattedDisc;
                discountRowEl.classList.remove('hidden');
            } else {
                discountRowEl.classList.add('hidden');
            }
        }
        if (totalEl && totalCost) {
            totalEl.textContent = client ? client.formatMoney(totalCost.amount, totalCost.currencyCode) : totalCost.amount;
        }

        if (promoWrap) {
            var activeCodes = Array.isArray(currentCart.discountCodes) ? currentCart.discountCodes : [];
            if (activeCodes.length > 0) {
                promoWrap.innerHTML = activeCodes.map(function (dc) {
                    var ok = Boolean(dc.applicable);
                    var badgeCls = ok
                        ? 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium bg-emerald-50 text-[#2d4a3e] border border-emerald-200'
                        : 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium bg-amber-50 text-amber-800 border border-amber-200';
                    var statusTxt = ok ? 'Applied' : 'Not eligible';
                    return [
                        '<span class="' + badgeCls + '">',
                        '  <span class="font-mono font-bold">' + escapeHtml(dc.code) + '</span>',
                        '  <span class="text-[11px] opacity-80">(' + statusTxt + ')</span>',
                        '  <button type="button" data-remove-promo="' + escapeHtml(dc.code) + '" class="ml-0.5 text-gray-500 hover:text-red-600 font-bold leading-none" aria-label="Remove promo">&times;</button>',
                        '</span>'
                    ].join('\n');
                }).join('\n');
                promoWrap.classList.remove('hidden');
            } else {
                promoWrap.innerHTML = '';
                promoWrap.classList.add('hidden');
            }
        }

        if (checkoutBtn) {
            checkoutBtn.href = currentCart.checkoutUrl || '#';
        }
        footer.classList.remove('hidden');
    }

    function bindLineActions(container) {
        var removeBtns = container.querySelectorAll('[data-cart-remove]');
        for (var i = 0; i < removeBtns.length; i++) {
            removeBtns[i].addEventListener('click', function () {
                var lineId = this.getAttribute('data-cart-remove');
                removeLine(lineId, this);
            });
        }
        var qtyBtns = container.querySelectorAll('[data-cart-qty]');
        for (var j = 0; j < qtyBtns.length; j++) {
            qtyBtns[j].addEventListener('click', function () {
                var lineId = this.getAttribute('data-cart-qty');
                var nextQty = parseInt(this.getAttribute('data-next-qty'), 10);
                if (nextQty <= 0) {
                    removeLine(lineId, this);
                } else {
                    updateLine(lineId, nextQty, this);
                }
            });
        }
    }

    async function refreshCart() {
        var client = getClient();
        var cfg = global.ShopifyConfig || {};
        if (!client || typeof cfg.isConfigured !== 'function' || !cfg.isConfigured()) {
            updateBadges(0);
            return null;
        }

        var cartId = localStorage.getItem(CART_STORAGE_KEY);
        if (!cartId) {
            currentCart = null;
            updateBadges(0);
            return null;
        }

        try {
            var cart = await client.getCart(cartId);
            if (!cart) {
                localStorage.removeItem(CART_STORAGE_KEY);
                currentCart = null;
                updateBadges(0);
                return null;
            }
            currentCart = cart;
            updateBadges(cart.totalQuantity);
            if (isDrawerMounted) {
                renderDrawerContent();
            }
            return cart;
        } catch (err) {
            console.error('Failed to refresh Shopify cart:', err);
            return null;
        }
    }

    async function addItem(variantId, quantity, triggerBtn) {
        var client = getClient();
        var cfg = global.ShopifyConfig || {};
        if (!client || typeof cfg.isConfigured !== 'function' || !cfg.isConfigured()) {
            showToast('Lengkapi konfigurasi Shopify di js/shopify-config.js terlebih dahulu.', 'warning');
            return;
        }
        if (!variantId) {
            showToast('Varian produk tidak tersedia.', 'warning');
            return;
        }

        var originalHtml = triggerBtn ? triggerBtn.innerHTML : '';
        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.innerHTML = 'Adding...';
        }

        try {
            var cartId = localStorage.getItem(CART_STORAGE_KEY);
            var lines = [{ merchandiseId: variantId, quantity: quantity || 1 }];
            var cart = null;

            if (cartId) {
                try {
                    cart = await client.addCartLines(cartId, lines);
                } catch (_expiredErr) {
                    localStorage.removeItem(CART_STORAGE_KEY);
                    cart = null;
                }
            }

            if (!cart) {
                cart = await client.createCart(lines);
                if (cart && cart.id) {
                    localStorage.setItem(CART_STORAGE_KEY, cart.id);
                }
            }

            currentCart = cart;
            renderDrawerContent();
            openDrawer();
            showToast('Added to cart!', 'success');
        } catch (err) {
            console.error('Add to cart failed:', err);
            showToast(err.message || 'Gagal menambahkan produk ke keranjang.', 'error');
        } finally {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.innerHTML = originalHtml;
            }
        }
    }

    async function updateLine(lineId, quantity, triggerBtn) {
        var client = getClient();
        var cartId = localStorage.getItem(CART_STORAGE_KEY);
        if (!client || !cartId || !lineId) return;

        if (triggerBtn) triggerBtn.disabled = true;
        try {
            var cart = await client.updateCartLines(cartId, [{ id: lineId, quantity: quantity }]);
            currentCart = cart;
            renderDrawerContent();
        } catch (err) {
            console.error('Update cart line failed:', err);
            showToast(err.message || 'Gagal memperbarui jumlah item.', 'error');
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    }

    async function removeLine(lineId, triggerBtn) {
        var client = getClient();
        var cartId = localStorage.getItem(CART_STORAGE_KEY);
        if (!client || !cartId || !lineId) return;

        if (triggerBtn) triggerBtn.disabled = true;
        try {
            var cart = await client.removeCartLines(cartId, [lineId]);
            currentCart = cart;
            renderDrawerContent();
        } catch (err) {
            console.error('Remove cart line failed:', err);
            showToast(err.message || 'Gagal menghapus item dari keranjang.', 'error');
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    }

    function openDrawer() {
        mountDrawer();
        renderDrawerContent();
        var backdrop = document.getElementById('shopifyCartBackdrop');
        var drawer = document.getElementById('shopifyCartDrawer');
        if (backdrop && drawer) {
            backdrop.classList.remove('hidden');
            requestAnimationFrame(function () {
                backdrop.classList.remove('opacity-0');
                drawer.classList.remove('translate-x-full');
            });
            document.body.style.overflow = 'hidden';
        }
    }

    function closeDrawer() {
        var backdrop = document.getElementById('shopifyCartBackdrop');
        var drawer = document.getElementById('shopifyCartDrawer');
        if (backdrop && drawer) {
            backdrop.classList.add('opacity-0');
            drawer.classList.add('translate-x-full');
            setTimeout(function () {
                backdrop.classList.add('hidden');
            }, 220);
            document.body.style.overflow = '';
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        mountDrawer();
        refreshCart().then(function () {
            var params = new URLSearchParams(global.location.search);
            if (params.get('cart') === 'open') {
                openDrawer();
            }
        });
    });

    async function applyDiscountCode(code, buttonEl, inputEl) {
        var client = getClient();
        if (!client || typeof client.updateCartDiscountCodes !== 'function') return;
        var cartId = currentCart && currentCart.id ? currentCart.id : localStorage.getItem(CART_STORAGE_KEY);
        if (!cartId) {
            showToast('Tambahkan produk ke keranjang terlebih dahulu.', 'error');
            return;
        }

        var origText = buttonEl ? buttonEl.textContent : '';
        if (buttonEl) {
            buttonEl.disabled = true;
            buttonEl.textContent = '...';
        }
        try {
            var existing = Array.isArray(currentCart && currentCart.discountCodes)
                ? currentCart.discountCodes.map(function (c) { return c.code; })
                : [];
            var nextCodes = existing.indexOf(code) !== -1 ? existing : existing.concat([code]);
            var updated = await client.updateCartDiscountCodes(cartId, nextCodes);
            currentCart = updated;
            renderDrawerContent();

            var matched = Array.isArray(updated && updated.discountCodes)
                ? updated.discountCodes.find(function (c) { return String(c.code).toUpperCase() === code; })
                : null;
            if (matched && matched.applicable) {
                showToast('Promo code ' + code + ' applied!', 'success');
                if (inputEl) inputEl.value = '';
            } else {
                showToast('Code "' + code + '" is not valid or requirements not met.', 'error');
            }
        } catch (err) {
            showToast(err && err.message ? err.message : 'Failed to apply promo code.', 'error');
        } finally {
            if (buttonEl) {
                buttonEl.disabled = false;
                buttonEl.textContent = origText;
            }
        }
    }

    async function removeDiscountCode(code, buttonEl) {
        var client = getClient();
        if (!client || typeof client.updateCartDiscountCodes !== 'function') return;
        var cartId = currentCart && currentCart.id ? currentCart.id : localStorage.getItem(CART_STORAGE_KEY);
        if (!cartId) return;

        if (buttonEl) buttonEl.disabled = true;
        try {
            var existing = Array.isArray(currentCart && currentCart.discountCodes)
                ? currentCart.discountCodes.map(function (c) { return c.code; })
                : [];
            var nextCodes = existing.filter(function (c) { return c !== code; });
            currentCart = await client.updateCartDiscountCodes(cartId, nextCodes);
            renderDrawerContent();
            showToast('Promo code removed.', 'success');
        } catch (err) {
            showToast(err && err.message ? err.message : 'Failed to remove promo code.', 'error');
        } finally {
            if (buttonEl) buttonEl.disabled = false;
        }
    }

    global.ShopifyCart = {
        openDrawer: openDrawer,
        closeDrawer: closeDrawer,
        addItem: addItem,
        updateLine: updateLine,
        removeLine: removeLine,
        applyDiscountCode: applyDiscountCode,
        refreshCart: refreshCart,
        refreshBadge: function () {
            updateBadges(currentCart ? currentCart.totalQuantity : 0);
        },
        showToast: showToast
    };
})(window);
