<?php

/*
|--------------------------------------------------------------------------
| Matriz única de papéis e permissões
|--------------------------------------------------------------------------
|
| Fonte única de verdade para o seeder, policies, gates e testes. Cada papel
| declara as permissões que possui e o escopo em que elas valem:
|
|   global       -> qualquer registro (Secretaria/Admin/Presidência)
|   departamento -> apenas registros do próprio departamento (Membro/Docente)
|   proprio      -> apenas registros dos quais o usuário é responsável
|
| O papel "Monitor" era morto e foi removido (DEC-11).
|
*/

return [

    'scopes' => ['global', 'departamento', 'proprio'],

    'permissions' => [
        'visualizar menu de configuração',
        'editar usuario',
        'visualizar periodo letivo',
        'criar periodo letivo',
        'editar periodo letivo',
        'deletar periodo letivo',
        'visualizar turma',
        'criar turma',
        'editar turma',
        'deletar turma',
        'importar turmas do replicado',
        'buscar turmas',
        'visualizar solicitação de monitor',
        'criar solicitação de monitor',
        'editar solicitação de monitor',
        'deletar solicitação de monitor',
        'gerenciar solicitação de monitor',
        'visualizar docente',
        'criar docente',
        'editar docente',
        'deletar docente',
        'visualizar inscrição',
        'fazer inscrição',
        'editar inscrição',
        'deletar inscrição',
        'baixar histórico escolar',
        'dispensar histórico escolar',
        'Selecionar monitor',
        'Preterir monitor',
        'Disparar emails',
        'registrar frequencia',
        'gerar relatorio',
        'visualizar monitores',
        'visualizar todos inscritos',
        'Emitir Atestado',
        'Editar E-mails',
        'Visualizar auto avaliações',
        'Visualizar avaliações dos docentes',
        'visualizar monitor de fila',
    ],

    'roles' => [

        'Secretaria' => [
            'permissions' => [
                'visualizar todos inscritos',
                'visualizar menu de configuração',
                'editar usuario',
                'visualizar periodo letivo',
                'criar periodo letivo',
                'editar periodo letivo',
                'visualizar turma',
                'criar turma',
                'editar turma',
                'importar turmas do replicado',
                'visualizar docente',
                'buscar turmas',
                'visualizar solicitação de monitor',
                'editar solicitação de monitor',
                'deletar solicitação de monitor',
                'gerenciar solicitação de monitor',
                'visualizar inscrição',
                'editar inscrição',
                'deletar inscrição',
                'Selecionar monitor',
                'Preterir monitor',
                'Disparar emails',
                'registrar frequencia',
                'gerar relatorio',
                'visualizar monitores',
                'Visualizar auto avaliações',
                'Visualizar avaliações dos docentes',
                'Emitir Atestado',
                'baixar histórico escolar',
                'dispensar histórico escolar',
                'visualizar monitor de fila',
            ],
            'scopes' => [
                'Selecionar monitor' => 'global',
                'Preterir monitor' => 'global',
                'registrar frequencia' => 'global',
            ],
        ],

        'Docente' => [
            'permissions' => [
                'visualizar menu de configuração',
                'visualizar periodo letivo',
                'visualizar turma',
                'criar turma',
                'editar turma',
                'visualizar solicitação de monitor',
                'criar solicitação de monitor',
                'registrar frequencia',
                'editar solicitação de monitor',
            ],
            'scopes' => [
                'visualizar turma' => 'proprio',
                'criar turma' => 'departamento',
                'editar turma' => 'proprio',
                'registrar frequencia' => 'proprio',
                'criar solicitação de monitor' => 'proprio',
                'editar solicitação de monitor' => 'proprio',
            ],
        ],

        'Aluno' => [
            'permissions' => [
                'visualizar periodo letivo',
                'visualizar turma',
                'fazer inscrição',
                'editar inscrição',
                'Emitir Atestado',
                'deletar inscrição',
            ],
            'scopes' => [
                'visualizar turma' => 'global',
                'editar inscrição' => 'proprio',
                'deletar inscrição' => 'proprio',
            ],
        ],

        'Presidente de Comissão' => [
            'permissions' => [
                'visualizar menu de configuração',
                'visualizar periodo letivo',
                'visualizar turma',
                'visualizar docente',
                'visualizar todos inscritos',
                'visualizar solicitação de monitor',
                'Selecionar monitor',
                'Preterir monitor',
                'gerar relatorio',
                'visualizar monitores',
                'Visualizar auto avaliações',
                'Visualizar avaliações dos docentes',
                'baixar histórico escolar',
                'Emitir Atestado',
            ],
            'scopes' => [
                'Selecionar monitor' => 'global',
                'Preterir monitor' => 'global',
            ],
        ],

        'Vice Presidente de Comissão' => [
            'permissions' => [
                'visualizar menu de configuração',
                'visualizar periodo letivo',
                'visualizar turma',
                'visualizar docente',
                'visualizar todos inscritos',
                'gerar relatorio',
                'visualizar monitores',
                'Visualizar auto avaliações',
                'Visualizar avaliações dos docentes',
                'baixar histórico escolar',
                'Emitir Atestado',
            ],
            'scopes' => [],
        ],

        'Membro Comissão' => [
            'permissions' => [
                'visualizar menu de configuração',
                'visualizar periodo letivo',
                'visualizar turma',
                'visualizar docente',
                'visualizar todos inscritos',
                'Selecionar monitor',
                'Preterir monitor',
                'gerar relatorio',
                'visualizar monitores',
                'Visualizar auto avaliações',
                'Visualizar avaliações dos docentes',
                'baixar histórico escolar',
            ],
            'scopes' => [
                'visualizar turma' => 'departamento',
                'Selecionar monitor' => 'departamento',
                'Preterir monitor' => 'departamento',
            ],
        ],

        'Administrador' => [
            'all' => true,
        ],

    ],

];
