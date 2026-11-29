@component('partials.modal', ['modalId' => 'importSchoolClassModal', 'title' => 'Importar turmas'])
    <form id="importSchoolClassesForm" action="{{ route('schoolclasses.import') }}" method="POST"
        enctype="multipart/form-data"
    >
        @method('patch')
        @csrf
        <div class="modal-body">
            <div class="row custom-form-group align-items-center">
                <div class="col-12 col-lg-6 text-lg-right">
                    <label for="periodoId-import">Período letivo</label>
                </div>
                <div class="col-12 col-md-5">

                    <select id="periodoId-import" name="periodoId" class="custom-form-control">
                            <option value="" selected></option>
                        @foreach(App\Models\SchoolTerm::all()->sortBy(["year","period"])->reverse() as $st)
                            <option value={{ $st->id }}>{{ $st->year . " " . $st->period }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button id="btn-importSchoolClasses" class="btn btn-default" type="submit">Importar</button>
            <button class="btn btn-default" type="button" data-dismiss="modal">Fechar</button>
        </div>
    </form>
@endcomponent
