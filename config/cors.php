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

    // Sem rotas de API e sem Sanctum (DOS-034 / DTC-015): nenhum caminho
    // cross-origin é servido. Se uma API surgir, declare-a explicitamente aqui.
    'paths' => [],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter([
        rtrim((string) env('APP_URL', ''), '/'),
    ])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
