<div class="card mb-3">
    <div class="card-body">


        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>Unidade:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $turma->department->nomund }}
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Departamento:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $turma->department->nomset }}
                </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label>Disciplina:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $turma->nomdis }}
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Sigla:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $turma->coddis }}
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Turma:</label>
                </div>
                <div class="col-lg-auto">
                    {{ $turma->codtur }}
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
                    <label for="requested_number" style="margin-top:5px;">Número de monitores solicitados:*</label>
                </div>
                <div class="col-lg-auto">
                    <input class="custom-form-control" style="max-width:70px;"  type="number" min="1" step="1" required
                        name="requested_number" id="requested_number"
                        value="{{ old('requested_number', $turma->requisition->requested_number ?? '1') }}"
                        {!! \App\Support\FormFeedback::attributes($errors, 'requested_number') !!}
                    />
                    <div class="small text-muted mt-1">
                        Meta informativa: a Comissão pode eleger acima deste número mediante justificativa registrada.
                    </div>
                    @include('partials.fieldError', ['field' => 'requested_number'])
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <span class="font-weight-bold">Atividade(s) que pretende atribuir ao(s) monitor(es):*</span>
                </div>
                <div class="col-lg-auto" aria-required="true">
                    @foreach(['Atendimento a alunos',
                            'Correção de listas de exercícios',
                            'Fiscalização de provas'] as $activity)
                        <div>
                            <input class="checkbox" type="checkbox" name="activities[]" id="activity-{{ Str::slug($activity) }}"
                            value="{{ $activity }}" {{ $turma->requisition ? ($turma->requisition->hasActivity($activity) ? 'checked':'') : ''}}/>
                            <label for="activity-{{ Str::slug($activity) }}">{{ $activity }}</label>
                        </div>
                    @endforeach
                    @include('partials.fieldError', ['field' => 'activities'])
                </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="row col-lg lg-pb-3">
                <div class="col-lg-auto pr-0">
                    <label for="priority" style="margin-top:5px;">De acordo com a sua avaliação, o<br> trabalho do monitor nesta disciplina é:*</label>
                </div>
                <div class="col-lg-auto">
                    <select id="priority" name="priority" class="custom-form-control" required
                        {!! \App\Support\FormFeedback::attributes($errors, 'priority') !!}
                    >
                        <option value=""></option>
                        @foreach([3=>'Imprescindivel',
                                2=>'Extremamente necessário, mas não imprescindivel',
                                1=>'Importante, porém posso abrir mão do auxilio de um monitor'] as $n=>$description)
                            <option value="{{ $n }}" {{ $turma->requisition ? ($turma->requisition->priority == $n ? "selected":'') :'' }}>{{ $description }}</option>
                        @endforeach
                    </select>
                    @include('partials.fieldError', ['field' => 'priority'])
                </div>
            </div>
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <span class="font-weight-bold">Realizou outros pedidos de bolsa para monitoria além deste?<br> Em caso afirmativo, informe quais:*</span>
                </div>
                <div class="col-lg-auto">
                    @foreach(App\Models\Scholarship::all() as $scholarship)
                        <div>
                            <input class="checkbox" type="checkbox" name="scholarships[]" id="scholarship-{{ $scholarship->id }}"
                            value="{{ $scholarship->id }}" {{ $turma->requisition ? ($turma->requisition->others_scholarships()->where("id",$scholarship->id)->exists() ? 'checked' : '') : '' }}/>
                            <label for="scholarship-{{ $scholarship->id }}">{{ $scholarship->name }}</label>
                        </div>
                    @endforeach
                    @include('partials.fieldError', ['field' => 'scholarships'])
                </div>
            </div>
        </div>

        @include('requisitions.modals.addRecommendation')

        <div class="row custom-form-group">
            <div class="row col-lg">
                <div class="col-lg-auto pr-0">
                    <label>Indicar aluno(s):</label>
                </div>
                <div class="col-lg-auto">
                    @if($turma->requisition)
                        @foreach($turma->requisition->recommendations as $indicacao)
                            <div id="indicacao-{{ $indicacao->id }}">
                                <input id="recommendations[{{$indicacao->id}}][codpes]" name="recommendations[{{$indicacao->id}}][codpes]" type="hidden" value="{{ $indicacao->student->codpes }}">
                                <label id="label-indicacao-{{ $indicacao->id }}" class="font-weight-normal">{{ $indicacao->student->nome_exibicao }}</label>

                                <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"
                                    style="padding-left:0px"
                                    id="btn-remove-indicacao-{{ $indicacao->id }}"
                                    data-remove-recommendation="{{ $indicacao->id }}"
                                    title="Remover" aria-label="Remover"
                                >
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                                <br/>
                            </div>
                        @endforeach
                    @endif

                    <div id="novas-indicacoes"></div>
                    <label class="font-weight-normal">Adicionar aluno</label>
                    <input id="count-new-recommendation" value=0 type="hidden" disabled>
                    <button type="button" class="btn btn-link btn-sm text-dark text-decoration-none" id="btn-addRecommendation"
                        data-toggle="modal" data-target="#addRecommendationModal"
                        title="Adicionar aluno" aria-label="Adicionar aluno">
                        <i class="fas fa-plus-circle"></i>
                    </button>

                    @include('partials.fieldError', ['field' => 'recommendations'])
                    </div>
            </div>
        </div>

        <div class="row custom-form-group">
            <div class="col-lg">
                    @include('partials.privacy-notice')
                    <label class="pb-1" >Comentários:</label>
                    <input class="custom-form-control" type="text" name="comments"
                        value="{{ old('comments') ?? $turma->requisition->comments ?? ''}}"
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
            href="{{ route('requisitions.index') }}"
        >
            Cancelar
        </a>
    </div>
</div>
