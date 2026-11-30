@extends('parent')

@section('title', 'Turmas com inscrições abertas')

@section('content')
@parent
<div id="layout_conteudo">
    <div class="justify-content-center">
        <div class="col-md-12">
            <h1 class='text-center mb-5'>Disciplinas com inscrições abertas</h1>

            <p class="text-muted">
                Seus dados são tratados para a seleção de monitoria. Consulte o
                <a href="{{ route('privacy') }}">Aviso de Privacidade</a>.
            </p>

            @if (count($turmas) > 0)

                <form method='post' action="{{ route('schoolRecords.update', $estudante->getSchoolRecordFromOpenSchoolTerm()) }}" enctype='multipart/form-data' >
                    @csrf
                    @method('patch')
                    <div class="text-right" style="height: 50px;">
                        <label for="enrollment-schoolrecord-file" class="sr-only">Arquivo do histórico escolar em PDF</label>
                        <input id="enrollment-schoolrecord-file" class="custom-form-input" type='file' name='file'
                            accept="application/pdf" required
                            {!! \App\Support\FormFeedback::attributes($errors, 'file') !!}
                        >
                        <button class="btn btn-outline-primary" type='submit' name='submit' >
                            <i class="fas fa-file-upload"></i>
                            Reenviar histórico escolar
                        </button>
                    </div>
                    <p class="text-right text-muted small mb-2">Arquivo PDF de até 1 MB.</p>
                    <div class="text-right">
                        @include('partials.fieldError', ['field' => 'file'])
                    </div>
                </form>

                <table class="table table-bordered table-striped table-hover" style="font-size:12px;">
                    <caption class="sr-only">Turmas com inscrições abertas</caption>
                    <thead>
                    <tr>
                        <th scope="col">Sigla da Disciplina</th>
                        <th scope="col">Nome da Disciplina</th>
                        <th scope="col">Departamento</th>
                        <th scope="col">Inscrito</th>
                        <th scope="col"><span class="sr-only">Ações</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($turmas->pluck("coddis")->unique()->toArray() as $coddis)
                        @php
                            $turma = $turmas->where("coddis", $coddis)->first();
                        @endphp
                        <tr style="font-size:12px;">
                            <td style="text-align: center">{{ $turma->coddis }}</td>
                            <td>{{ $turma->nomdis }}</td>
                            <td style="text-align: center">{{ $turma->department->nomabvset == "450" ? "Interdepartamental" : $turma->department->nomabvset }}</td>
                            @if($turma->isStudentEnrolled($estudante))
                                <td style="text-align: center">Sim</td>
                                <td >
                                    <div class="row justify-content-center">
                                        <a class="btn btn-outline-dark"
                                            data-toggle="tooltip" data-placement="top"
                                            title="Editar inscrição"
                                            href="{{ route('enrollments.edit', $turma->getEnrollmentByStudent($estudante)) }}"
                                        >
                                            Editar
                                        </a>
                                        <form method="POST" action="{{ route('enrollments.destroy', $turma->getEnrollmentByStudent($estudante)) }}"
                                            data-confirm="Remover esta inscrição? A ação não pode ser desfeita.">
                                            @method('delete')
                                            @csrf
                                            <button class="btn btn-outline-dark"
                                                data-toggle="tooltip" data-placement="top"
                                                title="Remover Inscrição" aria-label="Remover Inscrição"
                                            >
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            @else
                                <td style="text-align: center">Não</td>
                                <td class="text-center" style="white-space: nowrap;">
                                    <form method="GET" action="{{ route('enrollments.create') }}">
                                        <input type="hidden" name="school_class_id" value="{{ $turma->id }}">
                                        <button class="btn btn-outline-dark" type="submit">
                                            Inscrição
                                        </button>
                                    </form> 
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @else
                <p class="text-center">Não há turmas cadastradas</p>
            @endif
        </div>
    </div>
</div>
@endsection