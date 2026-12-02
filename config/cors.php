<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => [
        'http://localhost:12000',
        'http://127.0.0.1:12000',
        'http://localhost:12005',
        'http://127.0.0.1:12005',
        'http://localhost:5173',
        'http://127.0.0.1:5173',
        'http://localhost:5174',
        'http://127.0.0.1:5174',
        // Frontend de production (Vercel), autorisé même si FRONTEND_URL
        // n'est pas défini sur Render.
        'https://gestdepense.vercel.app',
        // Comparaison exacte avec l'en-tête Origin : sans `/` final.
        rtrim((string) env('FRONTEND_URL', ''), '/'),
        // Application Android (Capacitor) : la WebView sert l'appli depuis cette origine.
        'https://localhost',
        // Application macOS (Electron) : protocole interne de l'appli.
        'app://fintrack',
    ],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
