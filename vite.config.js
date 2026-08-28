import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',

                'resources/js/admin-main.js',

                'resources/js/admin-brand-sync.js',
                'resources/js/admin-product-sync.js',
                'resources/js/admin-offer-sync.js',
                'resources/js/admin-order-sync.js',
                'resources/js/admin-g2g-services-sync.js',
                'resources/js/relograde-order-sync.js',
            ],
            refresh: true,
        }),
    ],
});