<div tabindex="-1" class="modal fade" id="testTemplateModal" role="dialog" aria-modal="true" aria-labelledby="testTemplateModalLabel">
   <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="testTemplateModalLabel">Testar Modelo</h4>
            </div>
            <form id="testTemplateForm" action="{{ route('mailtemplates.test') }}" method="POST"
            enctype="multipart/form-data"
            >

            @csrf
            <div class="modal-body">
                <div class="row custom-form-group align-items-center">
                    <div class="col-md-5 text-lg-right">
                        <label for="mailtemplate_id">Modelo*:</label>   
                    </div> 
                    <div class="col-md-7">
                        <select class="custom-form-control" type="text" name="mailtemplate_id" id="mailtemplate_id">
                            <option value="" selected></option>
                            @foreach(App\Models\MailTemplate::all() as $mailtemplate)
                                <option value="{{ $mailtemplate->id }}">{{ $mailtemplate->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="row custom-form-group align-items-center">
                    <div class="col-md-5 text-lg-right">
                        <label for="email">Enviar para o e-mail do operador*:</label>   
                    </div> 
                    <div class="col-md-7">
                        <input type="email" value="{{ auth()->user()->email }}" id="email" class="custom-form-control" readonly disabled>
                        <small class="form-text text-muted">O e-mail de teste é enviado apenas para você; os links são inertes e não produzem efeito real.</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button id="btn-testTemplate" class="btn btn-default" type="submit">Enviar E-mail de Teste</button>
                <button class="btn btn-default" type="button" data-dismiss="modal">Fechar</button>
            </div>
            </form>
        </div>
    </div>
</div>