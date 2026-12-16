/**
 * Shopify Storefront API Configuration (Public Client-Side Config)
 *
 * PENTING:
 * - Gunakan Storefront API Access Token (token publik khusus storefront).
 * - JANGAN PERNAH menaruh Admin API Access Token (shpat_...) di file ini.
 *
 * Cara mendapatkan Storefront API Access Token di Shopify Admin:
 * 1. Buka Settings -> Apps and sales channels -> Develop apps -> Create an app.
 * 2. Masuk ke Configuration -> Storefront API integration -> Configure.
 * 3. Centang scopes: unauthenticated_read_product_listings,
 *    unauthenticated_write_checkouts, unauthenticated_read_checkouts.
 * 4. Install app lalu salin "Storefront API access token" ke bawah ini.
 */
window.ShopifyConfig = {
    storeDomain: 'n29a61-ri.myshopify.com',
    storefrontAccessToken: '3fc4e5363560aa04989e29e332b7bda0',
    apiVersion: '2025-01',
    whatsappNumber: '6285121090713',

    isConfigured: function () {
        var domain = (this.storeDomain || '').trim();
        var token = (this.storefrontAccessToken || '').trim();
        return (
            domain.length > 0 &&
            token.length > 0 &&
            domain.indexOf('YOUR_STORE') === -1 &&
            token.indexOf('YOUR_STOREFRONT_ACCESS_TOKEN') === -1
        );
    }
};
