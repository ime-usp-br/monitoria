@extends('parent')

@section('title', 'Alunos Inscritos')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Alunos Inscritos</h1>

            <h2 class="h4 text-center mb-5">{{ $schoolterm->period . ' de ' . $schoolterm->year }}</h2>


            @include('enrollments.modals.chooseSchoolTerm')

            <p style="position: absolute;right: 10px;">
                <button type="button"  id="btn-chooseSchoolTermModal"
                    class="btn btn-outline-primary"
                    data-toggle="modal"
                    data-target="#chooseSchoolTermModal"
                    title="Escolher Semestre" aria-label="Escolher Semestre" 
                >
                    Escolher Semestre
                </button>
            </p>

            <form method="GET" action="{{ route('enrollments.showAll') }}" class="form-inline justify-content-center mb-3">
                <input type="hidden" name="periodoId" value="{{ $schoolterm->id }}">
                <input class="form-control mr-2" type="search" name="search" aria-label="Buscar"
                    value="{{ request('search') }}" placeholder="Nome, N.º USP ou e-mail">
                <button class="btn btn-outline-dark" type="submit">Buscar</button>
            </form>

            @if (count($alunos) > 0)

                <table id="tabela-inscritos" class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Alunos inscritos no período</caption>
                    <thead>
                        <tr>
                            <th scope="col">N USP</th>
                            <th scope="col">Nome</th>
                            <th scope="col">E-mail</th>
                            <th scope="col">Histórico Escolar</th>
                            <th scope="col">Inscrito nas Disciplinas</th>
                            <th scope="col">Disponibilidade de dia</th>
                            <th scope="col">Disponibilidade de noite</th>
                            <th scope="col">Preferência pelo período</th>
                            <th scope="col">Outras<br>Bolsas</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($alunos as $aluno)
                            <tr style="font-size:12px;">
                                <td style="text-align: center">{{ $aluno->codpes }}</td>
                                <td style="white-space: nowrap;">{{ $aluno->nome_exibicao }}</td>
                                <td style="white-space: nowrap;">{{ $aluno->codema }}</td>
                                <td style="text-align: center">
                                    @php
                                        $schoolrecord = $aluno->schoolrecords->firstWhere('is_current', true) ?? $aluno->schoolrecords->first();
                                    @endphp
                                    @if($schoolrecord)
                                        <form method="POST" action="{{ route('schoolrecords.download') }}" target="_blank">
                                            @csrf
                                            <input type='hidden' name='schoolrecord_id' value="{{ $schoolrecord->id }}">
                                            <button class="btn btn-link"
                                                data-toggle="tooltip" data-placement="top"
                                                title="Baixar Histórico Escolar" aria-label="Baixar Histórico Escolar"
                                            >
                                                Download
                                            </button>
                                        </form> 
                                    @endif
                                </td>
                                <td style="white-space: nowrap;text-align: center">
                                    @foreach($aluno->enrollments->pluck('schoolclass.coddis')->unique() as $coddis)
                                        {{ $coddis }} <br/>
                                    @endforeach
                                </td>
                                @php
                                    $disp_dia_array = $aluno->enrollments->pluck('disponibilidade_diurno')->unique()->toArray();
                                @endphp
                                <td style="text-align: center">
                                    @if(count($disp_dia_array)>1)
                                        Depende<br>da Vaga
                                    @else
                                        {!! ($disp_dia_array[0] ?? false) ? "Sim" : "Não" !!}
                                    @endif
                                </td>
                                @php
                                    $disp_noite_array = $aluno->enrollments->pluck('disponibilidade_noturno')->unique()->toArray();
                                @endphp
                                <td style="text-align: center">
                                    @if(count($disp_noite_array)>1)
                                        Depende<br>da Vaga
                                    @else
                                        {!! ($disp_noite_array[0] ?? false) ? "Sim" : "Não" !!}
                                    @endif
                                </td>
                                @php
                                    $pref_hor_array = $aluno->enrollments->pluck('preferencia_horario')->unique()->toArray();
                                @endphp
                                <td style="text-align: center">
                                    @if(count($pref_hor_array)>1)
                                        Depende<br>da Vaga
                                    @else
                                        {{ $pref_hor_array[0] ?? '—' }}
                                    @endif
                                </td>
                                <td class="text-left" style="white-space: nowrap;">
                                    @php
                                        $visibleEnrollments = $aluno->enrollments->filter(
                                            fn ($enrollment) => \App\Services\DepartmentScope::canViewSensitive(Auth::user(), $enrollment->schoolclass)
                                        );
                                        $hiddenScholarships = $aluno->enrollments->diff($visibleEnrollments)
                                            ->flatMap->others_scholarships
                                            ->isNotEmpty();
                                    @endphp
                                    @foreach($visibleEnrollments->flatMap->others_scholarships->pluck('name')->unique() as $scholarship)
                                        {{ $scholarship }} <br/>
                                    @endforeach
                                    @if($hiddenScholarships)
                                        ***
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="d-flex justify-content-center">
                    {{ $alunos->links() }}
                </div>
            @else
                <p class="text-center">Não há alunos inscritos esse semestre</p>
            @endif
        </div>
    </div>
</div>
@endsection

@section('javascripts_bottom')
  @parent
  @endsection