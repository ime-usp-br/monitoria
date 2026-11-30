
<div class="card mb-3">
    <div class="card-body">

        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>Monitor:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->student->nome_exibicao }}
                </div>
            </div>
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>E-mail do Monitor:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->student->codema }}
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Docente Responsável:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->requisition->instructor->nome_exibicao }}
                </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>Disciplina:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->schoolclass->nomdis }}
                </div>
            </div>
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>Código da Disciplina:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->schoolclass->coddis }}
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Departamento:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $selection->schoolclass->department->nomset }}
                </div>
            </div>
        </div>

        <hr/>


        <p class="alert alert-info rounded-0">
                <b>Atenção:</b>
                Os campos assinalados com * são de preenchimento obrigatório.
        </p>


        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label for="student_amount" style="margin-top:5px;">Quantos alunos, em média, você atendeu por plantão?*</label>
                </div>
                <div class="col-lg-auto">
                    <input class="custom-form-control" style="max-width:100px;" type="number" min="0" step="1" required
                        name="student_amount" id="student_amount"
                        value="{{ old('student_amount') ?? $selection->selfevaluation->student_amount ?? ''}}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'student_amount') !!}
                    />
                    @include('partials.fieldError', ['field' => 'student_amount'])
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label for="homework_amount" style="margin-top:5px;">Quantas listas de exercício, em média, você corrigiu por mês?*</label>
                </div>
                <div class="col-lg-auto">
                    <input class="custom-form-control" style="max-width:100px;" type="number" min="0" step="1" required
                        name="homework_amount" id="homework_amount"
                        value="{{ old('homework_amount') ?? $selection->selfevaluation->homework_amount ?? ''}}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'homework_amount') !!}
                    />
                    @include('partials.fieldError', ['field' => 'homework_amount'])
                </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="col-lg">
                    @include('partials.privacy-notice')
                    <label class="pb-1" for="secondary_activity">Quais atividades você desempenhou além do atendimento aos alunos e correção das listas de exercícios?</label>
                    <input class="custom-form-control" type="text" name="secondary_activity" id="secondary_activity"
                        value="{{ old('secondary_activity') ?? $selection->selfevaluation->secondary_activity ?? ''}}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'secondary_activity') !!}
                    />
                    @include('partials.fieldError', ['field' => 'secondary_activity'])
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="row col-lg">
                <div class="col-lg-auto lg-pb-3">
                    <label for="workload" style="margin-top:5px;">Como você classificaria a carga de trabalho?*</label>
                </div>
                <div class="col-lg-auto lg-pb-3">
                    <select class="custom-form-control" style="width:150px" name="workload" id="workload" required
                        {!! \App\Support\FormFeedback::attributes($errors, 'workload') !!}
                    >
                            <option value="" {{ old('workload') ? '' : ($selection->selfevaluation ? '' : 'selected') }}></option>
                            <option value="0" {{ old('workload') ? old('workload') == 0 ? 'selected' : '' : (($selection->selfevaluation) ? $selection->selfevaluation->workload == 0 ? 'selected' : '' : '') }}>Pesado</option>
                            <option value="1" {{ old('workload') ? old('workload') == 1 ? 'selected' : '' : (($selection->selfevaluation) ? $selection->selfevaluation->workload == 1 ? 'selected' : '' : '') }}>Razoável</option>
                            <option value="2" {{ old('workload') ? old('workload') == 2 ? 'selected' : '' : (($selection->selfevaluation) ? $selection->selfevaluation->workload == 2 ? 'selected' : '' : '') }}>Leve</option>
                    </select>
                    @include('partials.fieldError', ['field' => 'workload'])
                </div>
                <div class="col-lg-auto">
                    <label for="workload_reason" style="margin-top:5px;">Justifique!</label>
                </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="col-lg">
                    <input class="custom-form-control" type="text" name="workload_reason" id="workload_reason" maxlength="1000"
                        value="{{ old('workload_reason') ?? $selection->selfevaluation->workload_reason ?? ''}}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'workload_reason') !!}
                    />
                    @include('partials.fieldError', ['field' => 'workload_reason'])
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="col-lg">
                    @include('partials.privacy-notice')
                    <label class="pb-1" for="comments">Comentários, reclamações ou sugestões (máx. 1000 caracteres):</label>
                    <input class="custom-form-control" type="text" name="comments" id="comments" maxlength="1000"
                        value="{{ old('comments') ?? $selection->selfevaluation->comments ?? ''}}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'comments') !!}
                    />
                    @include('partials.fieldError', ['field' => 'comments'])
            </div>
        </div>
    </div>
</div>

<div class="row custom-form-group justify-content-center">
    <div class="col-sm-6 text-center text-sm-right my-1">
        <button type="submit" class="btn btn-outline-dark">
            {{ $buttonText }}
        </button>
    </div>
    <div class="col-sm-6 text-center text-sm-left my-1">
        <a class="btn btn-outline-dark"
            href="{{ route('selfevaluations.studentIndex') }}"
        >
            Cancelar
        </a>
    </div>
</div>
