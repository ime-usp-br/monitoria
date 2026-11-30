@extends('parent')

@section('title', 'Turmas')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Turmas</h1>
            @if($schoolterm)
                <h2 class="h4 text-center mb-5">{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h2>
            @endif

            @if(Auth::user()->hasRole('Membro Comissão') && !Auth::user()->hasRole('Secretaria'))
                <h2 class="h4 text-center mb-5">Departamento de {{ App\Models\Instructor::where(['codpes'=>Auth::user()->codpes])->first()->department->nomset }}</h2>
            @endif

            <div id="progressbar-div">
            </div>
            <br>
            @include('schoolclasses.modals.chooseSchoolTerm')
            @include('schoolclasses.modals.import')
            @include('schoolclasses.modals.addSchoolClass')
            <p class="text-right">
                @if(Auth::user()->hasPermissionTo('criar turma'))
                    <button type="button"  id="btn-addModal"
                        class="btn btn-outline-primary"
                        data-toggle="modal"
                        data-target="#addSchoolClassModal"
                        title="Cadastrar" aria-label="Cadastrar"
                    >
                        <i class="fas fa-plus-circle"></i>
                        Cadastrar
                    </button>
                @endif

                <button type="button"  id="btn-chooseSchoolTermModal"
                    class="btn btn-outline-primary"
                    data-toggle="modal"
                    data-target="#chooseSchoolTermModal"
                    title="Escolher Semestre" aria-label="Escolher Semestre"
                >
                    Escolher Semestre
                </button>

                @if(Auth::user()->hasPermissionTo('importar turmas do replicado'))
                    <button type="button"  id="btn-importModal"
                        class="btn btn-outline-primary"
                        data-toggle="modal"
                        data-target="#importSchoolClassModal"
                        title="Importar" aria-label="Importar"
                    >
                        <i class="fas fa-file-upload"></i>
                        Importar do Jupiter
                    </button>
                @endif
                @if(Auth::user()->hasPermissionTo('buscar turmas'))
                    <button type="button"  id="btn-searchModal"
                        class="btn btn-outline-primary"
                        data-toggle="modal"
                        data-target="#schoolclassesSearchModal"
                    >
                        <i class="fas fa-search"></i>
                        Buscar
                    </button>
                @endif
            </p>
            @include('schoolclasses.modals.search')

            <form method="GET" action="{{ route('schoolclasses.index') }}" class="form-inline justify-content-center mb-3">
                @if($schoolterm)
                    <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                @endif
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Código ou nome da disciplina/turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($turmas) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Turmas cadastradas</caption>
                    <thead>
                    <tr>
                        <th scope="col">Código da Turma</th>
                        <th scope="col">Código da Disciplina</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Departamento</th>
                        <th scope="col">Horários</th>
                        <th scope="col">Professor(es)</th>
                        <th scope="col">Monitores</th>
                        @if(Auth::user()->hasPermissionTo('editar turma') || Auth::user()->hasPermissionTo('deletar turma'))
                            <th scope="col"><span class="sr-only">Ações</span></th>
                        @endif
                    </tr>

                        </thead>
                    @foreach($turmas as $turma)
                        <tr style="font-size:12px;">
                            <td class="text-center">{{ $turma->codtur }}</td>
                            <td class="text-center">{{ $turma->coddis }}</td>
                            <td>{{ $turma->nomdis }}</td>
                            <td style="text-align: center">{{ $turma->department->nomabvset }}</td>
                            <td style="white-space: nowrap;">
                                @foreach($turma->classschedules as $horario)
                                    {{ $horario->diasmnocp . ' ' . $horario->horent . ' ' . $horario->horsai }} <br/>
                                @endforeach
                            </td>
                            <td style="white-space: nowrap;">
                                @foreach($turma->instructors as $instructor)
                                    {{ $instructor->getNomAbrev() }} <br/>
                                @endforeach
                            </td>
                            <td class="text-center">
                                @if($turma->selections_count > 0)
                                    <a href="/schoolclasses/{{$turma->id}}/electedTutors" class="btn btn-outline-dark btn-sm">Monitores</a>
                                @else
                                    Nenhum Monitor
                                @endif
                            </td>
                            @if(Auth::user()->hasPermissionTo('editar turma') || Auth::user()->hasPermissionTo('deletar turma'))
                            <td class="text-center" style="white-space: nowrap;">
                                @if(Auth::user()->hasPermissionTo('editar turma'))
                                    <a class="text-dark text-decoration-none"
                                        data-toggle="tooltip" data-placement="top"
                                        title="Editar" aria-label="Editar"
                                        href="{{ route('schoolclasses.edit', $turma) }}"
                                    >
                                        <i class="fas fa-edit"></i>
                                    </a>
                                @endif
                                @if(Auth::user()->hasPermissionTo('deletar turma'))
                                    @php $decision = $deleteDecisions[$turma->id] ?? ['allowed' => false, 'reason' => 'Sem permissão para excluir.', 'dependencies' => []]; @endphp
                                    @if($decision['allowed'])
                                        <button type="button" class="btn btn-link text-danger text-decoration-none p-0"
                                            data-toggle="modal"
                                            data-target="#deleteSchoolClassModal{{ $turma->id }}"
                                            title="Excluir cadastro vazio" aria-label="Excluir cadastro vazio"
                                        >
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                        @include('partials.deleteConfirm', [
                                            'modalId' => 'deleteSchoolClassModal'.$turma->id,
                                            'action' => route('schoolclasses.destroy', $turma),
                                            'entityLabel' => 'a turma '.$turma->codtur.' ('.$turma->coddis.')',
                                            'dependencies' => $decision['dependencies'],
                                        ])
                                    @else
                                        <span class="text-muted" title="{{ $decision['reason'] }}" aria-label="{{ $decision['reason'] }}">
                                            <i class="fas fa-trash-alt"></i>
                                        </span>
                                    @endif
                                @endif
                            </td>
                            @endif
                        </tr>
                    @endforeach
                </table>
                <div class="d-flex justify-content-center">
                    {{ $turmas->links() }}
                </div>
            @else
                <p class="text-center">Não há turmas cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection


@section('javascripts_bottom')
@parent
@endsection
