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
        'token' => env('EXTERNAL_REPORT_TOKEN'),
    ],

    'report' => [
        'python_cmd' => env('PYTHON_CMD', '/usr/bin/python3'),
    ],

];
