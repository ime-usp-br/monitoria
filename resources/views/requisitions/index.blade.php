@extends('parent')

@section('title', 'Solicitação de Monitores')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Solicitação de Monitores</h1>
            @include('requisitions.modals.addSchoolClass')

            @if(Auth::user()->hasAnyRole(['Secretaria', 'Administrador']))
                <form method="GET" action="{{ route('requisitions.index') }}" class="form-inline justify-content-center mb-3">
                    <label class="mr-2">Período letivo:</label>
                    <select name="periodoId" class="custom-form-control mr-2">
                        @foreach($schoolterms as $term)
                            <option value="{{ $term->id }}" @selected((int) $schoolterm->id === (int) $term->id)>{{ $term->period }} de {{ $term->year }}</option>
                        @endforeach
                    </select>
                    <button class="btn btn-outline-dark btn-sm" type="submit">Consultar</button>
                </form>
            @endif

                @if (count($turmas) > 0)
                    <p class="alert alert-info rounded-0 text-center">
                        Preencher um formulário para cada turma
                    </p>
                @else
                    @if(App\Models\SchoolTerm::isRequisitionPeriod())
                        <p class="alert alert-warning rounded-0 text-center">
                            Você não ministra turmas esse semestre
                        </p>
                    @else
                        <p class="alert alert-warning rounded-0 text-center">
                            Período de solicitação de monitores encerrado
                        </p>
                    @endif
                @endif
                @if(App\Models\SchoolTerm::isRequisitionPeriod())
                    <p class="text-right">
                        <a class="btn btn-outline-primary"
                            data-toggle="modal"
                            data-target="#addSchoolClassModal"
                            title="Cadastrar" 
                        >
                            <i class="fas fa-plus-circle"></i>
                            Cadastrar Nova Turma
                        </a>
                    </p>
                @endif

            @if (count($turmas) > 0)

                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <tr class="text-center">
                        <th>Sigla da Disciplina</th>
                        <th>Código da Turma</th>
                        <th>Nome da Disciplina</th>
                        <th>Horários</th>
                        <th>N.° da Solicitação</th>
                        <th>Data da Solicitação</th>
                        <th>N.° de Monitores</th>
                        <th>Alunos Indicados</th>
                        <th></th>
                    </tr>

                    @foreach($turmas as $turma)
                        <tr style="font-size:12px;" class="text-center">
                            <td>{{ $turma->coddis }}</td>
                            <td>{{ $turma->codtur }}</td>
                            <td>{{ $turma->nomdis }}</td>
                            <td style="white-space: nowrap;">
                                @foreach($turma->classschedules as $horario)
                                    {{ $horario->diasmnocp . ' ' . $horario->horent . ' ' . $horario->horsai }} <br/>
                                @endforeach
                            </td>
                            <td>
                                @if($turma->requisition)
                                    {{str_pad($turma->requisition->id,5,'0',STR_PAD_LEFT)}}
                                @endif
                            </td>
                            <td>
                                @if($turma->requisition)
                                    {{$turma->requisition->created_at}}
                                @endif
                            </td>
                            <td>
                                @if($turma->requisition)
                                    {{$turma->requisition->requested_number}}
                                @endif
                            </td>
                            <td class="text-left" style="white-space: nowrap;">
                                @if($turma->requisition)
                                    @if($turma->requisition->recommendations)
                                        @foreach($turma->requisition->recommendations as $indicacao)
                                            {{ $indicacao->student->nome_exibicao }} <br/>
                                        @endforeach
                                    @endif
                                @endif
                            </td>
                            @if($turma->requisition)
                                <td class="text-center" style="max-width:260px">
                                    @if(Auth::user()->hasAnyRole(['Secretaria', 'Administrador']))
                                        <a class="btn btn-outline-dark btn-sm"
                                            title="Editar Solicitação"
                                            href="{{ route('requisitions.edit', $turma->requisition) }}"
                                        >
                                            Editar
                                        </a>
                                        <button class="btn btn-outline-dark btn-sm" type="button"
                                            data-toggle="modal" data-target="#transferRequisitionModal{{ $turma->requisition->id }}">
                                            Transferir
                                        </button>
                                        <form method="POST" action="{{ route('requisitions.destroy', $turma->requisition) }}"
                                            class="d-inline" onsubmit="return confirm('Excluir esta solicitação? Só é permitido sem monitorias vinculadas.');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-outline-danger btn-sm" type="submit">Excluir</button>
                                        </form>
                                        <div class="small text-muted mt-1">
                                            Responsável: {{ $turma->requisition->instructor->nome_exibicao }}
                                        </div>
                                    @elseif($turma->requisition->instructor->codpes == Auth::user()->codpes)
                                        <a class="btn btn-outline-dark btn-sm"
                                            title="Editar Solicitação"
                                            href="{{ route('requisitions.edit', $turma->requisition) }}"
                                        >
                                            Editar
                                        </a>
                                    @else
                                        Já foi solicitado {{ $turma->requisition->instructor->getPronounTreatment() == 'Prof. Dr. ' ? 'pelo' : 'pela' }}
                                        {{ $turma->requisition->instructor->getPronounTreatment() }}
                                        {{ $turma->requisition->instructor->nome_exibicao }}
                                    @endif
                                </td>
                            @else
                                <td class="text-center" style="white-space: nowrap;">
                                    <form method="GET" action="{{ route('requisitions.create') }}">
                                        <input type="hidden" name="school_class_id" value="{{ $turma->id }}">
                                        <button class="btn btn-outline-dark btn-sm" type="submit" title="Solicitar Monitor">
                                            Solicitar
                                        </button>
                                    </form> 
                                </td>
                            @endif
                    @endforeach
                </table>
            @endif
            @if(Auth::user()->hasAnyRole(['Secretaria', 'Administrador']))
                @foreach($turmas as $turma)
                    @if($turma->requisition)
                        <div class="modal fade" id="transferRequisitionModal{{ $turma->requisition->id }}" tabindex="-1" role="dialog" aria-hidden="true">
                            <div class="modal-dialog" role="document">
                                <form method="POST" action="{{ route('requisitions.transfer', $turma->requisition) }}" class="modal-content">
                                    @csrf
                                    @method('PATCH')
                                    <div class="modal-header">
                                        <h5 class="modal-title">Transferir docente responsável</h5>
                                        <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                                            <span aria-hidden="true">&times;</span>
                                        </button>
                                    </div>
                                    <div class="modal-body">
                                        <p>
                                            Solicitação <strong>{{ str_pad($turma->requisition->id, 5, '0', STR_PAD_LEFT) }}</strong>
                                            da turma <strong>{{ $turma->coddis }} - {{ $turma->codtur }}</strong>.
                                        </p>
                                        <p class="text-muted small">O histórico (atividades, indicações e bolsas) é preservado; a turma continua vinculada.</p>
                                        <label for="instructor_id_{{ $turma->requisition->id }}">Novo docente do departamento:</label>
                                        <select name="instructor_id" id="instructor_id_{{ $turma->requisition->id }}" class="custom-form-control" required>
                                            @foreach(App\Models\Instructor::where('department_id', $turma->department_id)->orderBy('nompes')->get() as $docente)
                                                <option value="{{ $docente->id }}" @selected((int) $docente->id === (int) $turma->requisition->instructor_id)>
                                                    {{ $docente->nome_exibicao }} ({{ $docente->codpes }})
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-outline-dark" data-dismiss="modal">Cancelar</button>
                                        <button type="submit" class="btn btn-outline-primary">Transferir</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    @endif
                @endforeach
            @endif

        </div>
    </div>
</div>
@endsection
