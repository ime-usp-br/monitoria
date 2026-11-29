<div class="modal fade" id="addSchoolClassModal" role="dialog" aria-modal="true" aria-labelledby="addSchoolClassModalLabel">
   <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="addSchoolClassModalLabel">Cadastrar turma</h4>
            </div>
            <form id="addSchoolClassesForm" action="{{ route('schoolclasses.create') }}" method="GET"
            enctype="multipart/form-data"
            >
            @csrf
            <div class="modal-body">
                <div class="row custom-form-group align-items-center">
                    <div class="col-12 col-lg-6 text-lg-right">
                        <label for="periodoId-add">Período letivo</label>   
                    </div> 
                    <div class="col-12 col-md-5">

                        <select id="periodoId-add" name="periodoId" class="custom-form-control">
                                <option value="" selected></option>
                            @foreach(App\Models\SchoolTerm::all()->sortBy(["year","period"])->reverse() as $st)
                                <option value={{ $st->id }}>{{ $st->year . " " . $st->period }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button id="btn-addSchoolClass" class="btn btn-default" type="submit">Cadastrar</button>
                <button class="btn btn-default" type="button" data-dismiss="modal">Fechar</button>
            </div>
            </form>
        </div>
    </div>
</div>