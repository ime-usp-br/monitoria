<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Atestado de Monitoria
    |--------------------------------------------------------------------------
    |
    | Endereço da Secretaria que recebe a solicitação do aluno para encaminhar
    | o documento ao USP ASSINA. Também define os dados configuráveis da
    | coordenação, exibidos no PDF, e a frequência mínima para o atestado de
    | conclusão.
    |
    */

    'secretaria_email' => env('CERTIFICATE_SECRETARIA_EMAIL', ''),

    'coordination_name' => env('CERTIFICATE_COORDINATION_NAME', 'Profa. Dra. Elisabeti Kira'),

    'coordination_role' => env('CERTIFICATE_COORDINATION_ROLE', 'Presidente da Comissão de Monitoria'),

    'min_frequencies' => (int) env('CERTIFICATE_MIN_FREQUENCIES', 1),
];
