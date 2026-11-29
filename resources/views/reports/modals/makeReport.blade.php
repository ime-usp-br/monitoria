@component('partials.modal', ['modalId' => 'makeReportModal', 'title' => 'Gerar Relatório'])
    <form id="makeReportForm" action="{{ route('reports.make') }}" method="POST"
        enctype="multipart/form-data"
        data-async-generation="report"
        data-generation-target="#report-generation-status"
    >
        @csrf
        <div class="modal-body">
            <div class="row custom-form-group align-items-center">
                <div class="col-12 col-lg-6 text-lg-right">
                    <label for="periodoId">Período letivo</label>
                </div>
                <div class="col-12 col-md-5">

                    <select id="periodoId" name="periodoId" class="custom-form-control">
                        @foreach($schoolterms->sortBy(["year","period"])->reverse() as $schoolterm)
                            <option value={{ $schoolterm->id }}>{{ $schoolterm->year . " " . $schoolterm->period }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
        <div class="modal-footer">
            <button id="btn-makeReport" class="btn btn-default" type="submit">Gerar</button>
            <button class="btn btn-default" type="button" data-dismiss="modal">Fechar</button>
        </div>
    </form>
@endcomponent
