<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | Credenciais de serviços externos efetivamente usados pela aplicação.
    | Drivers de e-mail não utilizados (Mailgun/Postmark/SES) e storage S3
    | foram removidos (DEC-17/DEC-25): dados ficam na infraestrutura USP.
    |
    */

    'external_report' => [
        // Credencial primária do consumidor externo (>= 32 bytes aleatórios).
        'token' => env('EXTERNAL_REPORT_TOKEN'),
        // Credencial secundária para rotação sem downtime (dupla credencial).
        // Enquanto configurada, ambas são aceitas; remova a antiga após a
        // janela de rotação.
        'next_token' => env('EXTERNAL_REPORT_TOKEN_NEXT'),
    ],

    'report' => [
        'python_cmd' => env('PYTHON_CMD', '/usr/bin/python3'),
    ],

];
