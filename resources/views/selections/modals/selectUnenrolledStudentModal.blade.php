<div class="modal fade" id="selectUnenrolledStudentModal" role="dialog" aria-modal="true" aria-labelledby="selectUnenrolledStudentModalLabel">
   <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header justify-content-center">
                <h4 class="modal-title" id="selectUnenrolledStudentModalLabel">Eleger como monitor aluno não inscrito</h4>
            </div>
            <form action="{{ route('selections.selectunenrolled') }}" method="POST">
                @csrf
                <input name="school_class_id" value="{{$turma->id}}" type="hidden">
                <div class="modal-body">
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="codpes-select">Número USP</label>   
                        </div> 
                        <div class="col-12 col-md-4">
                            <input class="custom-form-control" type="text" name="codpes-select"
                                id="codpes-select" value=''
                            />
                        </div>
                    </div>
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="nompes-select">Nome </label>   
                        </div> 
                        <div class="col-12 col-md-8">
                            <input class="custom-form-control" type="text" name="nompes-select"
                                id="nompes-select" value=''
                            />
                        </div>
                    </div>
                    @can('dispensar histórico escolar')
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="dispensar_historico">Dispensa de histórico</label>
                        </div>
                        <div class="col-12 col-md-8">
                            <input type="checkbox" name="dispensar_historico" id="dispensar_historico" value="1">
                            <span class="small text-muted">Excepcional, apenas pela Secretaria</span>
                        </div>
                    </div>
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="motivo_dispensa">Justificativa da dispensa</label>
                        </div>
                        <div class="col-12 col-md-8">
                            <textarea class="custom-form-control" name="motivo_dispensa" id="motivo_dispensa" maxlength="512"></textarea>
                        </div>
                    </div>
                    @endcan
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12" id="msn-div">
                        </div>
                    </div>

                    <div class="row custom-form-group align-items-center">
                        <div class="col-md-11" id="select-student-div">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button id="btn-chooseSelectModal" class="btn btn-default" type="sunmit">Eleger Monitor</button>
                    <button id="btn-searchSelectModal" class="btn btn-default" type="button">Buscar</button>
                    <button class="btn btn-default" type="button" data-dismiss="modal">Fechar</button>
                </div>
            </form>
        </div>
    </div>
</div>