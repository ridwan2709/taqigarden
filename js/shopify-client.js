/**
 * Shopify Storefront GraphQL API Client for Taqi Garden
 * Handles products, collections, search, cursor pagination, caching, and Cart API mutations.
 */
(function (global) {
    'use strict';

    var queryCache = new Map();

    var PRODUCT_CARD_FRAGMENT = [
        'fragment ProductCardFields on Product {',
        '  id',
        '  handle',
        '  title',
        '  productType',
        '  availableForSale',
        '  tags',
        '  priceRange {',
        '    minVariantPrice { amount currencyCode }',
        '  }',
        '  compareAtPriceRange {',
        '    minVariantPrice { amount currencyCode }',
        '  }',
        '  featuredImage {',
        '    url(transform: { maxWidth: 800 })',
        '    altText',
        '  }',
        '  variants(first: 1) {',
        '    edges {',
        '      node {',
        '        id',
        '        availableForSale',
        '        price { amount currencyCode }',
        '      }',
        '    }',
        '  }',
        '}'
    ].join('\n');

    var CART_FRAGMENT = [
        'fragment CartFields on Cart {',
        '  id',
        '  checkoutUrl',
        '  totalQuantity',
        '  cost {',
        '    subtotalAmount { amount currencyCode }',
        '    totalAmount { amount currencyCode }',
        '  }',
        '  lines(first: 50) {',
        '    edges {',
        '      node {',
        '        id',
        '        quantity',
        '        cost {',
        '          totalAmount { amount currencyCode }',
        '        }',
        '        merchandise {',
        '          ... on ProductVariant {',
        '            id',
        '            title',
        '            availableForSale',
        '            price { amount currencyCode }',
        '            image { url(transform: { maxWidth: 300 }) altText }',
        '            product { id handle title }',
        '          }',
        '        }',
        '      }',
        '    }',
        '  }',
        '}'
    ].join('\n');

    function getConfig() {
        return global.ShopifyConfig || {};
    }

    function normalizeDomain(domain) {
        return String(domain || '')
            .trim()
            .replace(/^https?:\/\//i, '')
            .replace(/\/+$/, '');
    }

    function createNotConfiguredError() {
        var err = new Error('Konfigurasi Shopify Storefront API belum diisi di js/shopify-config.js.');
        err.code = 'NOT_CONFIGURED';
        return err;
    }

    async function request(query, variables, useCache) {
        var cfg = getConfig();
        if (typeof cfg.isConfigured !== 'function' || !cfg.isConfigured()) {
            throw createNotConfiguredError();
        }

        var cacheKey = null;
        if (useCache) {
            cacheKey = query + '::' + JSON.stringify(variables || {});
            if (queryCache.has(cacheKey)) {
                return queryCache.get(cacheKey);
            }
        }

        var domain = normalizeDomain(cfg.storeDomain);
        var version = cfg.apiVersion || '2025-01';
        var endpoint = 'https://' + domain + '/api/' + version + '/graphql.json';

        var response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-Shopify-Storefront-Access-Token': cfg.storefrontAccessToken.trim()
            },
            body: JSON.stringify({
                query: query,
                variables: variables || {}
            })
        });

        if (!response.ok) {
            throw new Error('Shopify API HTTP ' + response.status + ': ' + response.statusText);
        }

        var payload = await response.json();
        if (payload.errors && payload.errors.length > 0) {
            throw new Error(payload.errors.map(function (e) { return e.message; }).join('; '));
        }

        if (useCache && cacheKey) {
            queryCache.set(cacheKey, payload.data);
        }
        return payload.data;
    }

    function normalizeProductCard(node) {
        if (!node) return null;
        var firstVariantEdge = node.variants && node.variants.edges && node.variants.edges[0];
        var firstVariant = firstVariantEdge ? firstVariantEdge.node : null;
        var minPrice = node.priceRange && node.priceRange.minVariantPrice;
        var comparePrice = node.compareAtPriceRange && node.compareAtPriceRange.minVariantPrice;

        return {
            id: node.id,
            handle: node.handle,
            title: node.title,
            productType: node.productType || '',
            tags: Array.isArray(node.tags) ? node.tags : [],
            availableForSale: Boolean(node.availableForSale),
            price: minPrice ? Number(minPrice.amount) : 0,
            currencyCode: minPrice ? minPrice.currencyCode : 'USD',
            compareAtPrice: comparePrice && Number(comparePrice.amount) > 0 ? Number(comparePrice.amount) : null,
            imageUrl: node.featuredImage ? node.featuredImage.url : '',
            imageAlt: node.featuredImage && node.featuredImage.altText ? node.featuredImage.altText : node.title,
            defaultVariantId: firstVariant ? firstVariant.id : null,
            defaultVariantAvailable: firstVariant ? Boolean(firstVariant.availableForSale) : false
        };
    }

    function formatMoney(amount, currencyCode) {
        var num = Number(amount);
        if (!isFinite(num)) return 'Contact Us';
        var code = currencyCode || 'USD';
        try {
            return new Intl.NumberFormat(code === 'IDR' ? 'id-ID' : 'en-US', {
                style: 'currency',
                currency: code,
                minimumFractionDigits: code === 'IDR' ? 0 : 2,
                maximumFractionDigits: code === 'IDR' ? 0 : 2
            }).format(num);
        } catch (_e) {
            return code + ' ' + num;
        }
    }

    function escapeSearchTerm(term) {
        return String(term || '').replace(/["\\:()]/g, ' ').trim();
    }

    async function getFeaturedProducts(count) {
        var limit = count || 4;
        var query = [
            PRODUCT_CARD_FRAGMENT,
            'query FeaturedProducts($first: Int!) {',
            '  products(first: $first, sortKey: CREATED_AT, reverse: true) {',
            '    edges {',
            '      node { ...ProductCardFields }',
            '    }',
            '  }',
            '}'
        ].join('\n');

        var data = await request(query, { first: limit }, true);
        var edges = (data && data.products && data.products.edges) || [];
        return edges.map(function (edge) { return normalizeProductCard(edge.node); });
    }

    async function getCollections(count) {
        var limit = count || 50;
        var query = [
            'query StoreCollections($first: Int!) {',
            '  collections(first: $first, sortKey: TITLE) {',
            '    edges {',
            '      node {',
            '        id',
            '        handle',
            '        title',
            '      }',
            '    }',
            '  }',
            '}'
        ].join('\n');

        var data = await request(query, { first: limit }, true);
        var edges = (data && data.collections && data.collections.edges) || [];
        return edges.map(function (edge) { return edge.node; });
    }

    async function queryProductsByFilter(options) {
        var first = options.first || 12;
        var after = options.after || null;
        var last = options.last || null;
        var before = options.before || null;
        var queryString = options.queryString || '';

        var useBackward = Boolean(last && before);
        var query = [
            PRODUCT_CARD_FRAGMENT,
            'query StoreProducts($first: Int, $after: String, $last: Int, $before: String, $query: String) {',
            '  products(first: $first, after: $after, last: $last, before: $before, query: $query, sortKey: TITLE) {',
            '    pageInfo { hasNextPage hasPreviousPage startCursor endCursor }',
            '    edges {',
            '      cursor',
            '      node { ...ProductCardFields }',
            '    }',
            '  }',
            '}'
        ].join('\n');

        var vars = useBackward
            ? { last: last, before: before, query: queryString || null }
            : { first: first, after: after, query: queryString || null };

        var data = await request(query, vars, true);
        var conn = data && data.products;
        var edges = (conn && conn.edges) || [];
        return {
            items: edges.map(function (e) { return normalizeProductCard(e.node); }),
            pageInfo: (conn && conn.pageInfo) || { hasNextPage: false, hasPreviousPage: false, startCursor: null, endCursor: null }
        };
    }

    async function queryCollectionProducts(options) {
        var handle = options.collectionHandle;
        var first = options.first || 12;
        var after = options.after || null;
        var last = options.last || null;
        var before = options.before || null;
        var useBackward = Boolean(last && before);

        var query = [
            PRODUCT_CARD_FRAGMENT,
            'query CollectionProducts($handle: String!, $first: Int, $after: String, $last: Int, $before: String) {',
            '  collection(handle: $handle) {',
            '    id',
            '    title',
            '    handle',
            '    products(first: $first, after: $after, last: $last, before: $before, sortKey: TITLE) {',
            '      pageInfo { hasNextPage hasPreviousPage startCursor endCursor }',
            '      edges {',
            '        cursor',
            '        node { ...ProductCardFields }',
            '      }',
            '    }',
            '  }',
            '}'
        ].join('\n');

        var vars = useBackward
            ? { handle: handle, last: last, before: before }
            : { handle: handle, first: first, after: after };

        var data = await request(query, vars, true);
        if (!data || !data.collection) {
            return null;
        }
        var conn = data.collection.products;
        var edges = (conn && conn.edges) || [];
        return {
            items: edges.map(function (e) { return normalizeProductCard(e.node); }),
            pageInfo: (conn && conn.pageInfo) || { hasNextPage: false, hasPreviousPage: false, startCursor: null, endCursor: null }
        };
    }

    /**
     * Fetch paginated/filtered products from Shopify.
     * Supports Shopify collection handle, productType/tag fallback, and search term.
     */
    async function getProducts(options) {
        var opts = options || {};
        var category = (opts.category || 'all').trim();
        var search = escapeSearchTerm(opts.search || '');

        if (category !== 'all' && !search) {
            var collectionResult = await queryCollectionProducts({
                collectionHandle: category,
                first: opts.first,
                after: opts.after,
                last: opts.last,
                before: opts.before
            });
            if (collectionResult) {
                return collectionResult;
            }
            // Fallback: match product_type or tag if category is not a Shopify Collection handle
            var readableCat = escapeSearchTerm(category.replace(/-/g, ' '));
            return queryProductsByFilter({
                first: opts.first,
                after: opts.after,
                last: opts.last,
                before: opts.before,
                queryString: '(product_type:' + readableCat + ' OR tag:' + category + ')'
            });
        }

        var parts = [];
        if (category !== 'all') {
            var cleanCat = escapeSearchTerm(category.replace(/-/g, ' '));
            parts.push('(product_type:' + cleanCat + ' OR tag:' + category + ')');
        }
        if (search) {
            parts.push('(title:*' + search + '* OR product_type:*' + search + '* OR tag:*' + search + '*)');
        }

        return queryProductsByFilter({
            first: opts.first,
            after: opts.after,
            last: opts.last,
            before: opts.before,
            queryString: parts.join(' AND ')
        });
    }

    async function getProductByHandle(handle) {
        var query = [
            'query ProductDetail($handle: String!) {',
            '  product(handle: $handle) {',
            '    id',
            '    handle',
            '    title',
            '    description',
            '    descriptionHtml',
            '    productType',
            '    vendor',
            '    tags',
            '    availableForSale',
            '    images(first: 10) {',
            '      edges {',
            '        node { url(transform: { maxWidth: 1200 }) altText }',
            '      }',
            '    }',
            '    options { name values }',
            '    variants(first: 30) {',
            '      edges {',
            '        node {',
            '          id',
            '          title',
            '          availableForSale',
            '          price { amount currencyCode }',
            '          compareAtPrice { amount currencyCode }',
            '          selectedOptions { name value }',
            '          image { url(transform: { maxWidth: 1200 }) altText }',
            '        }',
            '      }',
            '    }',
            '  }',
            '}'
        ].join('\n');

        var data = await request(query, { handle: handle }, true);
        return data ? data.product : null;
    }

    async function getRelatedProducts(productType, excludeId, limit) {
        var cleanType = escapeSearchTerm(productType || '');
        var res = await queryProductsByFilter({
            first: (limit || 4) + 2,
            queryString: cleanType ? 'product_type:' + cleanType : ''
        });
        var filtered = res.items.filter(function (item) {
            return item.id !== excludeId;
        });
        if (filtered.length === 0 && cleanType) {
            var fallback = await getFeaturedProducts((limit || 4) + 2);
            filtered = fallback.filter(function (item) { return item.id !== excludeId; });
        }
        return filtered.slice(0, limit || 4);
    }

    async function createCart(lines) {
        var query = [
            CART_FRAGMENT,
            'mutation CartCreate($input: CartInput) {',
            '  cartCreate(input: $input) {',
            '    cart { ...CartFields }',
            '    userErrors { field message }',
            '  }',
            '}'
        ].join('\n');
        var data = await request(query, { input: { lines: lines || [] } }, false);
        var result = data && data.cartCreate;
        if (result && result.userErrors && result.userErrors.length > 0) {
            throw new Error(result.userErrors.map(function (e) { return e.message; }).join('; '));
        }
        return result ? result.cart : null;
    }

    async function getCart(cartId) {
        var query = [
            CART_FRAGMENT,
            'query GetCart($cartId: ID!) {',
            '  cart(id: $cartId) { ...CartFields }',
            '}'
        ].join('\n');
        var data = await request(query, { cartId: cartId }, false);
        return data ? data.cart : null;
    }

    async function addCartLines(cartId, lines) {
        var query = [
            CART_FRAGMENT,
            'mutation CartLinesAdd($cartId: ID!, $lines: [CartLineInput!]!) {',
            '  cartLinesAdd(cartId: $cartId, lines: $lines) {',
            '    cart { ...CartFields }',
            '    userErrors { field message }',
            '  }',
            '}'
        ].join('\n');
        var data = await request(query, { cartId: cartId, lines: lines }, false);
        var result = data && data.cartLinesAdd;
        if (result && result.userErrors && result.userErrors.length > 0) {
            throw new Error(result.userErrors.map(function (e) { return e.message; }).join('; '));
        }
        return result ? result.cart : null;
    }

    async function updateCartLines(cartId, lines) {
        var query = [
            CART_FRAGMENT,
            'mutation CartLinesUpdate($cartId: ID!, $lines: [CartLineUpdateInput!]!) {',
            '  cartLinesUpdate(cartId: $cartId, lines: $lines) {',
            '    cart { ...CartFields }',
            '    userErrors { field message }',
            '  }',
            '}'
        ].join('\n');
        var data = await request(query, { cartId: cartId, lines: lines }, false);
        var result = data && data.cartLinesUpdate;
        if (result && result.userErrors && result.userErrors.length > 0) {
            throw new Error(result.userErrors.map(function (e) { return e.message; }).join('; '));
        }
        return result ? result.cart : null;
    }

    async function removeCartLines(cartId, lineIds) {
        var query = [
            CART_FRAGMENT,
            'mutation CartLinesRemove($cartId: ID!, $lineIds: [ID!]!) {',
            '  cartLinesRemove(cartId: $cartId, lineIds: $lineIds) {',
            '    cart { ...CartFields }',
            '    userErrors { field message }',
            '  }',
            '}'
        ].join('\n');
        var data = await request(query, { cartId: cartId, lineIds: lineIds }, false);
        var result = data && data.cartLinesRemove;
        if (result && result.userErrors && result.userErrors.length > 0) {
            throw new Error(result.userErrors.map(function (e) { return e.message; }).join('; '));
        }
        return result ? result.cart : null;
    }

    function clearCache() {
        queryCache.clear();
    }

    global.ShopifyClient = {
        request: request,
        formatMoney: formatMoney,
        getFeaturedProducts: getFeaturedProducts,
        getCollections: getCollections,
        getProducts: getProducts,
        getProductByHandle: getProductByHandle,
        getRelatedProducts: getRelatedProducts,
        createCart: createCart,
        getCart: getCart,
        addCartLines: addCartLines,
        updateCartLines: updateCartLines,
        removeCartLines: removeCartLines,
        clearCache: clearCache
    };
})(window);
