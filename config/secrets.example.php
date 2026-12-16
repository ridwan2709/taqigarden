<?php
/**
 * Template Konfigurasi Rahasia Server (Aman untuk Git)
 * Salin file ini menjadi config/secrets.php lalu isi nilai aslinya.
 */
return [
    'firebase_web_api_key' => 'YOUR_FIREBASE_WEB_API_KEY',
    'firebase_project_id' => 'YOUR_FIREBASE_PROJECT_ID',
    'shopify_store_domain' => 'YOUR_STORE.myshopify.com',
    // Direkomendasikan untuk Shopify Dev Dashboard (token otomatis di-refresh tiap 24 jam):
    'shopify_client_id' => 'YOUR_SHOPIFY_CLIENT_ID',
    'shopify_client_secret' => 'YOUR_SHOPIFY_CLIENT_SECRET',
    // Opsional fallback jika menggunakan token manual (shpat_...):
    'shopify_admin_token' => '',
    'shopify_api_version' => '2025-01',
    // Kosongkan [] untuk mengizinkan semua akun Firebase Auth yang terdaftar,
    // atau isi daftar email admin yang diizinkan, contoh: ['admin@taqigarden.com']
    'allowed_admin_emails' => [],
];
