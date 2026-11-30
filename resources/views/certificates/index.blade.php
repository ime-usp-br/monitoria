@extends('parent')

@section('title', 'Atestado de Monitoria')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Atestado de Monitoria</h1>

            <div id="certificate-generation-status" class="mt-3" role="status" aria-live="polite"></div>

            @if(Auth::user()->hasRole(["Secretaria", "Administrador"]))
                <h4 class='text-center mb-5'>{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h4>

                @include('certificates.modals.chooseSchoolTerm')

                <p class="text-right">
                    <button type="button"  id="btn-chooseSchoolTermModal"
                        class="btn btn-outline-primary"
                        data-toggle="modal"
                        data-target="#chooseSchoolTermModal"
                        title="Escolher Semestre" aria-label="Escolher Semestre" 
                    >
                        Escolher Semestre
                    </button>
                </p>
            @endif

            <form method="GET" action="{{ route('certificates.index') }}" class="form-inline justify-content-center mb-3">
                @if(Auth::user()->hasRole(["Secretaria", "Administrador"]))
                    <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                @endif
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Monitor, disciplina ou turma">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($selections) > 0)
                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Atestados de monitoria</caption>
                    <thead>
                    <tr>
                        @if(Auth::user()->hasRole(["Secretaria", "Administrador"]))
                            <th scope="col" class="text-center" style="vertical-align: middle;">Monitor(a)</th>
                            <th scope="col" class="text-center" style="vertical-align: middle;">N° USP do<br>Monitor(a)</th>
                        @endif
                        <th scope="col" class="text-center" style="vertical-align: middle;">Sigla da Disciplina</th>
                        <th scope="col" class="text-center" style="vertical-align: middle;">Nome da Disciplina</th>
                        <th scope="col" class="text-center" style="vertical-align: middle;">Professor(a)</th>
                        @if(!Auth::user()->hasRole(["Secretaria", "Administrador"]))
                            <th scope="col" class="text-center" style="vertical-align: middle;">Semestre</th>
                        @endif
                        <th scope="col" class="text-center" style="vertical-align: middle;">Observações</th>
                        <th scope="col" class="text-center" style="vertical-align: middle;">Protocolo</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                        </thead>
                    @foreach($selections as $selection)
                        <tr class="text-center">
                            @if(Auth::user()->hasRole(["Secretaria", "Administrador"]))
                                <td class="text-left">{{ $selection->student->nome_exibicao }}</td>
                                <td>{{ $selection->student->codpes }}</td>
                            @endif
                            <td>{{ $selection->schoolclass->coddis }}</td>
                            <td class="text-left">{{ $selection->schoolclass->nomdis }}</td>
                            <td class="text-left">{{ $selection->requisition->instructor->nome_exibicao }}</td>   
                            @if(!Auth::user()->hasRole(["Secretaria", "Administrador"]))
                                <td>{{ $selection->schoolclass->schoolterm->period." de ".$selection->schoolclass->schoolterm->year }}</td>  
                            @endif 
                            @php
                                $instructor = $selection->requisition->instructor;
                                $st = $selection->schoolclass->schoolterm;
                                $label = "";
                                if(!in_array($selection->schoolclass->coddis, App\Models\SchoolClass::getDisciplinesFromReplicadoBySchoolTermAndInstructor($st, $instructor))){
                                    $label = "Foi constatado que o(a) docente ";
                                    $label .= explode(" ", $instructor->nome_exibicao)[0]." não ministrou a disciplina ".$selection->schoolclass->coddis." no ".$st->period." de ".$st->year.".";
                                    $label .= " Isto se deve provavelmente a algum erro na solicitação da vaga de monitoria. Caso você precise que o atestado seja corrigido entre em contato com a secretaria de monitoria.";
                                }
                            @endphp
                            <td class="text-left" style="max-width:600px;">{{ $label }}</td>
                            @php
                                $lastRequest = $selection->certificateRequests->sortByDesc('id')->first();
                            @endphp
                            <td class="text-center">
                                @if($lastRequest)
                                    {{ $lastRequest->protocol }}<br>
                                    <small class="text-muted">{{ $lastRequest->status }}</small>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-center">
                                @if(Auth::user()->hasRole(["Secretaria", "Administrador"]))
                                    <form method="POST" action="{{ route('certificates.generate', ['selection' => $selection->id]) }}"
                                        data-async-generation="certificate"
                                        data-generation-target="#certificate-generation-status">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-dark btn-sm">Gerar Atestado</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('certificates.request', ['selection' => $selection->id]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-dark btn-sm">Solicitar Atestado</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
                <div class="d-flex justify-content-center">
                    {{ $selections->links() }}
                </div>
            @else
                <p class="text-center">Você não concluiu nenhuma monitoria.</p>
            @endif
        </div>
    </div>
</div>
@endsection 