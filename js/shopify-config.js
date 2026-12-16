/**
 * Shopify Storefront API Configuration (Public Client-Side Config)
 *
 * PENTING:
 * - Gunakan Storefront API Public Access Token dari menu:
 *   Shopify Admin -> Sales channels -> Headless -> Storefront -> Manage -> Public access token.
 * - JANGAN PERNAH menaruh Admin API Access Token (shpat_...) di file ini.
 *   Token Admin (shpat_...) disimpan aman di server pada config/secrets.php.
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
            token.indexOf('YOUR_STOREFRONT') === -1 &&
            token.indexOf('shpat_') !== 0
        );
    }
};
