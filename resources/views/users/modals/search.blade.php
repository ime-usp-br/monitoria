<div tabindex="-1" class="modal fade" id="usersSearchModal" role="dialog" aria-modal="true" aria-labelledby="usersSearchModalLabel">
   <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="usersSearchModalLabel">Buscar Usuário</h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="Fechar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
        <form id="usersSearchForm" action="{{ route('users.search') }}" method="get">

            <div class="modal-body">
                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="name">Nome</label>
                        </div>

                        <div class="col-12 col-md-8">
                            <input class="custom-form-control" type="text" name="name" id="name"
                                value=''
                            />
                        </div>
                    </div>

                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <label for="codpes">Número USP</label>
                        </div>

                        <div class="col-12 col-md-8">
                            <input class="custom-form-control" type="text"
                                name="codpes" id="codpes"
                                inputmode="numeric" pattern="[0-9]*"
                            />
                        </div>
                    </div>

                    <div class="row custom-form-group align-items-center">
                        <div class="col-12 col-lg-4 text-lg-right">
                            <span class="font-weight-bold">Perfis</span>
                        </div>

                        <div class="col-12 col-md-8">
                            <fieldset>
                                <legend class="sr-only">Filtrar por perfil</legend>
                                @foreach ($roles as $role)
                                    <div>
                                        <input class="checkbox" type="checkbox" name="roles[]" id="role-search-{{ $role->id }}"
                                        value="{{ $role->name }}" />
                                        <label for="role-search-{{ $role->id }}">{{ $role->name }}</label>
                                    </div>
                                @endforeach
                            </fieldset>
                        </div>
                    </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-default" type="submit">Buscar</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">Fechar</button>
            </div>
        </form>

        </div>
    </div>
</div>
