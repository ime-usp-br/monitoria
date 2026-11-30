<?php

/*
|--------------------------------------------------------------------------
| Ciclo de vida de dados pessoais (DOS-012 / INV-009 / RGN-013)
|--------------------------------------------------------------------------
|
| Fonte única dos prazos de retenção, base legal e ação de expurgo por
| entidade. A matriz abaixo é persistida em `retention_policies` pelo job
| `PurgeExpiredPersonalData` (sync) e executada na ordem `order` declarada.
|
| A ordem não é cosmética: `mail_outbox` precisa ser tratada antes de
| `certificate_requests` porque `mail_outbox.certificate_request_id` é
| `RESTRICT`; `certificate_requests` antes de `users` porque
| `requested_by_user_id` é `RESTRICT`; `audit_logs` antes de `users` porque
| `actor_id` é `RESTRICT`. Identidades nunca sofrem hard delete: são
| anonimizadas in-place para preservar agregados e as FKs `restrictOnDelete`.
|
| `days` conta a partir da coluna `timestamp`. `action` é `delete` (linha
| folha/outbox) ou `anonymize` (linha agregada que deve permanecer).
|
*/

return [
    'anonymized_name' => 'Titular anonimizado',
    'anonymized_email_format' => 'anonimizado-%s@anonimizado.invalid',
    'anonymized_codpes_prefix' => 'anon-',
    'anonymized_file_prefix' => 'anonimizado/',
    'mask' => '***',

    'retention' => [
        'mail_outbox' => [
            'order' => 1,
            'action' => 'delete',
            'timestamp' => 'created_at',
            'days' => 365,
            'pii' => ['recipient', 'subject', 'payload'],
            'legal_basis' => 'LGPD art. 7º, II e IX — execução de comunicações institucionais e legítimo interesse operacional; TTL do payload com PII.',
            'notes' => 'Tratada antes de certificate_requests por causa da FK RESTRICT em certificate_request_id.',
        ],

        'certificate_requests' => [
            'order' => 2,
            'action' => 'anonymize',
            'timestamp' => 'requested_at',
            'days' => 1825,
            'pii' => ['requested_by_user_id', 'requested_codpes', 'protocol', 'instructor_name_snapshot'],
            'legal_basis' => 'LGPD art. 7º, II e VI — comprovação de monitoria e exercício regular de direitos; o protocolo permanece como evidência documental.',
            'notes' => 'Anonimiza o solicitante e o snapshot de nome; a linha é mantida porque pode ser referenciada pela outbox e pelo histórico.',
        ],

        'audit_logs' => [
            'order' => 3,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 3650,
            'pii' => ['actor_id', 'before', 'after', 'recommendations'],
            'legal_basis' => 'LGPD art. 7º, II e IX e art. 16, II — segurança, prevenção à fraude e exercício regular de direitos; a trilha não pode ser apagada.',
            'notes' => 'Anonimiza o ator e mascara PII no payload; o evento de auditoria é preservado.',
        ],

        'school_records' => [
            'order' => 4,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 1825,
            'pii' => ['file_path', 'observacoes'],
            'legal_basis' => 'LGPD art. 7º, II e VI — registro acadêmico e exercício regular de direitos.',
            'notes' => 'O arquivo pessoal é eliminado do storage e o caminho é substituído; a linha agregada é preservada.',
        ],

        'users' => [
            'order' => 5,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 3650,
            'pii' => ['codpes', 'name', 'nome_social', 'email'],
            'legal_basis' => 'LGPD art. 7º, II, III e IX — identidade institucional, obrigação legal e legítimo interesse acadêmico.',
            'notes' => 'Nunca sofre hard delete: é referenciada por audit_logs.actor_id e certificate_requests.requested_by_user_id.',
        ],

        'students' => [
            'order' => 6,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 3650,
            'pii' => ['codpes', 'nompes', 'nome_social', 'codema'],
            'legal_basis' => 'LGPD art. 7º, II, III e IX — identidade discente e registro acadêmico.',
            'notes' => 'Nunca sofre hard delete: é referenciada por enrollments, selections, school_records, frequencies e courses.',
        ],

        'instructors' => [
            'order' => 7,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 3650,
            'pii' => ['codpes', 'nompes', 'nome_social', 'codema'],
            'legal_basis' => 'LGPD art. 7º, II, III e IX — identidade docente e registro funcional.',
            'notes' => 'Nunca sofre hard delete: é referenciada por requisitions, instructor_school_class e snapshots documentais.',
        ],

        'frequencies' => [
            'order' => 8,
            'action' => 'delete',
            'timestamp' => 'created_at',
            'days' => 1825,
            'pii' => ['student_id', 'registered', 'selection_id'],
            'legal_basis' => 'LGPD art. 7º, II e VI — comprovação de exercício da monitoria.',
            'notes' => 'Linha folha: o vínculo pessoal é eliminado, mas a contagem por seleção/turma e por período letivo é retida em retention_aggregates antes do delete.',
        ],

        'courses' => [
            'order' => 9,
            'action' => 'delete',
            'timestamp' => 'created_at',
            'days' => 1825,
            'pii' => ['student_id', 'nomcur'],
            'legal_basis' => 'LGPD art. 7º, II e VI — registro acadêmico.',
            'notes' => 'Linha folha: o vínculo pessoal é eliminado, mas a contagem por período letivo é retida em retention_aggregates antes do delete.',
        ],

        'selections' => [
            'order' => 10,
            'action' => 'anonymize',
            'timestamp' => 'created_at',
            'days' => 3650,
            'pii' => ['student_id', 'codpescad', 'motdes', 'motivo_sem_inscricao'],
            'legal_basis' => 'LGPD art. 7º, II e VI — registro de eleição, prestação de contas e exercício regular de direitos.',
            'notes' => 'Preserva o agregado de eleição (aluno já anonimizado) e remove autoria/motivo pessoal e vínculos de bolsa.',
        ],
    ],
];
