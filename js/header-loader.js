/**
 * Header Loader for Taqi Garden
 * Dynamically injects includes/header.html and binds desktop, mobile, cart, and search interactions.
 */

document.addEventListener('DOMContentLoaded', function () {
    var headerPlaceholder = document.getElementById('header-placeholder');
    if (!headerPlaceholder) {
        headerPlaceholder = document.createElement('div');
        headerPlaceholder.id = 'header-placeholder';
        document.body.insertBefore(headerPlaceholder, document.body.firstChild);
    }

    fetch('includes/header.html?v=20261222a')
        .then(function (response) {
            if (!response.ok) throw new Error('Failed to load header');
            return response.text();
        })
        .then(function (html) {
            headerPlaceholder.innerHTML = html;
            initHeaderScripts(headerPlaceholder);
        })
        .catch(function (error) {
            console.error('Error loading header:', error);
            headerPlaceholder.innerHTML = [
                '<header id="taqi-main-header" class="bg-white/95 backdrop-blur-md border-b border-gray-100 shadow-sm">',
                '  <div class="container mx-auto px-6 h-[68px] flex justify-between items-center">',
                '    <a href="index.html" class="text-xl font-bold text-[#2d4a3e] brand-font">TAQI GARDEN</a>',
                '    <nav class="hidden md:flex space-x-6 text-sm font-medium text-gray-700">',
                '      <a href="koleksi.html" class="hover:text-[#2d4a3e]">Shop</a>',
                '      <a href="wholesale.html" class="hover:text-[#2d4a3e]">Wholesale</a>',
                '      <a href="cargo.html" class="hover:text-[#2d4a3e]">Cargo</a>',
                '    </nav>',
                '  </div>',
                '</header>'
            ].join('\n');
            initHeaderScripts(headerPlaceholder);
        });

    function initHeaderScripts(placeholderEl) {
        var waInHeader = document.getElementById('taqi-header-whatsapp');
        if (waInHeader && document.querySelectorAll('.whatsapp-btn').length > 1) {
            waInHeader.remove();
        }
        var announcementBar = document.getElementById('taqi-announcement-bar');
        if (announcementBar && placeholderEl && placeholderEl.parentNode) {
            placeholderEl.parentNode.insertBefore(announcementBar, placeholderEl);
        }
        var useTransparentAtTop = Boolean(document.body && document.body.getAttribute('data-transparent-header') === 'true');
        var mainHeader = document.getElementById('taqi-main-header');
        var isHeaderHovered = false;
        var openDropdownCount = 0;
        var isSearchOpen = false;

        if (placeholderEl) {
            placeholderEl.className = useTransparentAtTop ? 'fixed left-0 right-0 z-50' : 'sticky top-0 z-50';
        }

        function syncHeaderVisualState() {
            if (!mainHeader) return;
            var scrollY = window.scrollY || window.pageYOffset || 0;
            if (useTransparentAtTop && placeholderEl) {
                var barHeight = announcementBar ? announcementBar.offsetHeight : 0;
                placeholderEl.style.top = Math.max(0, barHeight - scrollY) + 'px';
                var shouldBeSolid = scrollY > 24 || isHeaderHovered || openDropdownCount > 0 || isSearchOpen;
                mainHeader.classList.toggle('taqi-header-transparent', !shouldBeSolid);
                mainHeader.classList.toggle('border-b', shouldBeSolid);
            } else {
                mainHeader.classList.remove('taqi-header-transparent');
                mainHeader.classList.add('border-b');
            }
            mainHeader.classList.toggle('shadow-md', scrollY > 24);
        }

        if (mainHeader && useTransparentAtTop) {
            mainHeader.addEventListener('mouseenter', function () {
                isHeaderHovered = true;
                syncHeaderVisualState();
            });
            mainHeader.addEventListener('mouseleave', function () {
                isHeaderHovered = false;
                syncHeaderVisualState();
            });
        }

        syncHeaderVisualState();
        window.addEventListener('scroll', syncHeaderVisualState, { passive: true });
        window.addEventListener('resize', syncHeaderVisualState, { passive: true });

        // Active link highlight
        var currentFile = (window.location.pathname.split('/').pop() || 'index.html').toLowerCase();
        var shopPages = ['koleksi.html', 'plant-detail.html'];
        var explorePages = ['artikel.html', 'article-detail.html', 'cargo.html', 'contact.html', 'story.html', 'service.html', 'term.html'];

        document.querySelectorAll('[data-nav-page]').forEach(function (el) {
            if (el.getAttribute('data-nav-page') === currentFile) {
                el.classList.add('is-active');
            }
        });
        if (shopPages.indexOf(currentFile) !== -1) {
            var shopNav = document.querySelector('[data-nav-section="shop"]');
            if (shopNav) shopNav.classList.add('is-active');
        } else if (explorePages.indexOf(currentFile) !== -1) {
            var exploreNav = document.querySelector('[data-nav-section="explore"]');
            if (exploreNav) exploreNav.classList.add('is-active');
        }

        // Desktop Dropdowns (Shop & Explore) with clean hover + click support
        function setupDesktopDropdown(wrapperId, triggerId, panelId, allowDirectNavOnSecondClick) {
            var wrapper = document.getElementById(wrapperId);
            var trigger = document.getElementById(triggerId);
            var panel = document.getElementById(panelId);
            if (!wrapper || !trigger || !panel) return;

            var closeTimer = null;
            var isOpen = false;
            var chevron = trigger.querySelector('svg');

            function setOpen(open) {
                if (open !== isOpen) {
                    openDropdownCount = Math.max(0, openDropdownCount + (open ? 1 : -1));
                    syncHeaderVisualState();
                }
                isOpen = open;
                if (open) {
                    panel.classList.remove('hidden');
                    window.requestAnimationFrame(function () {
                        panel.classList.add('is-open');
                    });
                    if (chevron) chevron.classList.add('rotate-180');
                } else {
                    panel.classList.remove('is-open');
                    if (chevron) chevron.classList.remove('rotate-180');
                    setTimeout(function () {
                        if (!isOpen) panel.classList.add('hidden');
                    }, 180);
                }
            }

            wrapper.addEventListener('mouseenter', function () {
                clearTimeout(closeTimer);
                setOpen(true);
            });

            wrapper.addEventListener('mouseleave', function () {
                closeTimer = setTimeout(function () {
                    setOpen(false);
                }, 140);
            });

            trigger.addEventListener('click', function (e) {
                if (allowDirectNavOnSecondClick && isOpen) {
                    return;
                }
                e.preventDefault();
                setOpen(!isOpen);
            });

            document.addEventListener('click', function (e) {
                if (isOpen && !wrapper.contains(e.target)) {
                    setOpen(false);
                }
            });
        }

        setupDesktopDropdown('shopDropdown', 'shopLink', 'shopMenu', true);
        setupDesktopDropdown('exploreDropdown', 'exploreLink', 'exploreMenu', false);

        // Mobile drawer open/close & accordion toggles
        var mobileMenu = document.getElementById('taqi-mobile-menu');
        var openMenuBtn = document.getElementById('openMobileMenuBtn') || document.querySelector('[aria-label="Open menu"]');
        var closeMenuBtn = document.getElementById('taqi-mobile-close');

        function setMobileMenu(open) {
            if (!mobileMenu) return;
            if (open) {
                mobileMenu.classList.remove('translate-x-full');
                document.body.style.overflow = 'hidden';
            } else {
                mobileMenu.classList.add('translate-x-full');
                document.body.style.overflow = '';
            }
        }

        if (openMenuBtn) {
            openMenuBtn.addEventListener('click', function () {
                setMobileMenu(true);
            });
        }
        if (closeMenuBtn) {
            closeMenuBtn.addEventListener('click', function () {
                setMobileMenu(false);
            });
        }

        function setupMobileAccordion(toggleSelector, listSelector) {
            var btn = document.querySelector(toggleSelector);
            var list = document.querySelector(listSelector);
            if (!btn || !list) return;
            var icon = btn.querySelector('svg');
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var willOpen = list.classList.contains('hidden');
                list.classList.toggle('hidden', !willOpen);
                if (icon) {
                    icon.classList.toggle('rotate-180', willOpen);
                }
            });
        }

        setupMobileAccordion('.shop-dropdown-toggle', '.shop-dropdown');
        setupMobileAccordion('.explore-dropdown-toggle', '.explore-dropdown');

        // Shopify Cart Drawer toggle
        var cartToggleBtn = document.getElementById('cartToggleBtn');
        if (cartToggleBtn) {
            cartToggleBtn.addEventListener('click', function (e) {
                e.preventDefault();
                if (window.ShopifyCart) {
                    window.ShopifyCart.openDrawer();
                } else {
                    window.location.href = 'koleksi.html?cart=open';
                }
            });
        }
        if (window.ShopifyCart) {
            window.ShopifyCart.refreshBadge();
        }

        // Quick Search bar
        var searchToggle = document.getElementById('search-toggle');
        var searchContainer = document.getElementById('search-container');
        var searchClose = document.getElementById('search-close');
        var searchSubmitBtn = document.getElementById('search-submit-btn');
        var searchInput = document.getElementById('search-input');

        function submitQuickSearch() {
            if (!searchInput) return;
            var term = searchInput.value.trim();
            if (term) {
                window.location.href = 'koleksi.html?search=' + encodeURIComponent(term);
            } else {
                window.location.href = 'koleksi.html';
            }
        }

        if (searchToggle && searchContainer) {
            searchToggle.addEventListener('click', function (e) {
                e.preventDefault();
                var willShow = searchContainer.classList.contains('hidden');
                searchContainer.classList.toggle('hidden', !willShow);
                isSearchOpen = willShow;
                syncHeaderVisualState();
                if (willShow && searchInput) {
                    searchInput.focus();
                }
            });
        }

        if (searchClose && searchContainer) {
            searchClose.addEventListener('click', function () {
                searchContainer.classList.add('hidden');
                isSearchOpen = false;
                syncHeaderVisualState();
            });
        }

        if (searchSubmitBtn) {
            searchSubmitBtn.addEventListener('click', submitQuickSearch);
        }

        if (searchInput) {
            searchInput.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    submitQuickSearch();
                }
            });
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                if (searchContainer && !searchContainer.classList.contains('hidden')) {
                    searchContainer.classList.add('hidden');
                    isSearchOpen = false;
                    syncHeaderVisualState();
                }
                if (mobileMenu && !mobileMenu.classList.contains('translate-x-full')) {
                    setMobileMenu(false);
                }
            }
        });

        function escHtml(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function loadScriptSequential(src) {
            return new Promise(function (resolve, reject) {
                var s = document.createElement('script');
                s.src = src;
                s.onload = resolve;
                s.onerror = reject;
                document.head.appendChild(s);
            });
        }

        async function ensureShopifyClientForNav() {
            if (window.ShopifyClient && typeof window.ShopifyClient.getCollections === 'function') {
                return window.ShopifyClient;
            }
            if (!window.ShopifyConfig) {
                await loadScriptSequential('js/shopify-config.js?v=20261221f');
            }
            if (!window.ShopifyClient) {
                await loadScriptSequential('js/shopify-client.js?v=20261221f');
            }
            return window.ShopifyClient || null;
        }

        function renderNavCollections(collections) {
            if (!Array.isArray(collections) || collections.length === 0) return;

            var shopMenuGrid = document.getElementById('shopMenuGrid');
            if (shopMenuGrid) {
                var desktopLinks = [
                    '<a href="koleksi.html?category=all" class="px-3 py-1.5 rounded-lg font-semibold text-[#2d4a3e] hover:bg-[#f2f6f3] transition-colors">All Plants</a>'
                ];
                collections.forEach(function (col) {
                    if (!col || !col.handle || !col.title) return;
                    var href = 'koleksi.html?category=' + encodeURIComponent(col.handle);
                    desktopLinks.push('<a href="' + href + '" class="px-3 py-1.5 rounded-lg text-gray-700 hover:bg-[#f2f6f3] hover:text-[#2d4a3e] transition-colors truncate">' + escHtml(col.title) + '</a>');
                });
                shopMenuGrid.innerHTML = desktopLinks.join('\n');
            }

            var mobileList = document.getElementById('mobileShopDropdownList');
            if (mobileList) {
                var mobileItems = [
                    '<li><a href="koleksi.html?category=all" class="block py-1.5 text-sm font-semibold text-[#2d4a3e]">All Plants</a></li>'
                ];
                collections.forEach(function (col) {
                    if (!col || !col.handle || !col.title) return;
                    var href = 'koleksi.html?category=' + encodeURIComponent(col.handle);
                    mobileItems.push('<li><a href="' + href + '" class="block py-1.5 text-sm text-gray-600 hover:text-[#2d4a3e] truncate">' + escHtml(col.title) + '</a></li>');
                });
                mobileList.innerHTML = mobileItems.join('\n');
            }
        }

        async function syncShopCollectionsMenu() {
            var cacheKey = 'taqi_nav_collections_v1';
            try {
                var cachedRaw = window.sessionStorage ? window.sessionStorage.getItem(cacheKey) : null;
                if (cachedRaw) {
                    var parsed = JSON.parse(cachedRaw);
                    if (parsed && Array.isArray(parsed.items) && (Date.now() - Number(parsed.ts || 0)) < 60000) {
                        renderNavCollections(parsed.items);
                        return;
                    }
                }
            } catch (_e) {}

            try {
                var client = await ensureShopifyClientForNav();
                if (!client || typeof client.getCollections !== 'function') return;
                var cols = await client.getCollections(50);
                if (Array.isArray(cols) && cols.length > 0) {
                    renderNavCollections(cols);
                    try {
                        if (window.sessionStorage) {
                            window.sessionStorage.setItem(cacheKey, JSON.stringify({ ts: Date.now(), items: cols }));
                        }
                    } catch (_e2) {}
                }
            } catch (err) {
                if (!err || err.code !== 'NOT_CONFIGURED') {
                    console.warn('Nav collections sync skipped:', err);
                }
            }
        }

        syncShopCollectionsMenu();
    }
});
