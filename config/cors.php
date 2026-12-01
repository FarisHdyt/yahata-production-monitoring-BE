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

    // Isi lewat .env (pisahkan dengan koma), mis.
    // CORS_ALLOWED_ORIGINS=https://monitoring.perusahaan.co.id,https://superapps.perusahaan.co.id
    // Origin harus persis sama dengan alamat FE di browser (skema + host + port, tanpa garis miring di akhir).
    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://192.168.2.98:5173,http://localhost:5173'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 7200, // browser menyimpan hasil preflight 2 jam (mengurangi request OPTIONS)

    'supports_credentials' => false,

];