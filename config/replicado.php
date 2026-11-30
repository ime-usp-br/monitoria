<?php

/*
|--------------------------------------------------------------------------
| Replicado (base acadêmica USP)
|--------------------------------------------------------------------------
|
| Centraliza host/porta/timeout/cache. Nenhum código em app/ deve chamar
| env(): o adaptador lê apenas este arquivo (compatível com config:cache).
|
*/
return [
    'host' => env('REPLICADO_HOST'),
    // Normaliza porta vazia (Compose repassa a variável vazia) para o default
    // 5000, evitando DSN `host:` sem porta.
    'port' => env('REPLICADO_PORT') ?: '5000',
    'database' => env('REPLICADO_DATABASE'),
    'username' => env('REPLICADO_USERNAME'),
    'password' => env('REPLICADO_PASSWORD'),
    'sybase' => filter_var(env('REPLICADO_SYBASE', false), FILTER_VALIDATE_BOOLEAN),

    // Segundos por tentativa e número de tentativas curtas.
    'timeout' => (int) env('REPLICADO_TIMEOUT', 5),
    'retry' => max(0, (int) env('REPLICADO_RETRY', 1)),

    // Cache curto de listagens/consultas (5–15 min).
    'cache_ttl' => (int) env('REPLICADO_CACHE_TTL', 600),

    // Cache negativo e circuit breaker: janela curta em que uma falha recente
    // continua sendo respondida como `unavailable` sem tocar no Replicado.
    'negative_ttl' => max(0, (int) env('REPLICADO_NEGATIVE_TTL', 30)),
];
