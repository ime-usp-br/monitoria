const $ = window.jQuery;

$(function () {
    $('#menulateral').menu();

    // Skip link: garante que o conteúdo principal seja focável e que o foco
    // realmente seja transferido ao acionar o atalho (DEC-22/RGN-022).
    const $mainContent = $('#main-content');
    if ($mainContent.length && !$mainContent.attr('tabindex')) {
        $mainContent.attr('tabindex', '-1');
    }
    $(document).on('click', 'a[href="#main-content"]', function () {
        const target = document.getElementById('main-content');
        if (target) {
            window.setTimeout(function () {
                target.focus();
            }, 0);
        }
    });

    // Trava de duplo envio (DEC-22): bloqueia o segundo submit do mesmo formulário.
    $(document).on('submit', 'form', function (event) {
        const $form = $(this);

        // RGN-007: confirmação negada (nativa ou via data-confirm) deve abortar
        // antes da trava, sem deixar botão desabilitado ou loading falso.
        if (event.isDefaultPrevented() || (event.originalEvent && event.originalEvent.defaultPrevented)) {
            resetSubmitState($form);
            return;
        }

        if ($form.data('submitting')) {
            event.preventDefault();
            return false;
        }

        if ($form.data('confirm') && !window.confirm($form.data('confirm'))) {
            event.preventDefault();
            resetSubmitState($form);
            return false;
        }

        $form.data('submitting', true).attr('aria-busy', 'true');

        const $button = $form.find('button[type="submit"]');
        $button.prop('disabled', true).attr('aria-disabled', 'true');

        // RGN-007: operação acima de 2 s exibe estado de carregamento anunciado.
        $form.data('loadingTimer', window.setTimeout(function () {
            if (!$form.data('submitting')) {
                return;
            }

            $button.attr('aria-busy', 'true');
            $('#global-loading').removeAttr('hidden').attr('aria-busy', 'true');
        }, 2000));
    });

    window.addEventListener('pageshow', function () {
        $('#global-loading').attr('hidden', 'hidden').removeAttr('aria-busy');
        $('form').each(function () {
            resetSubmitState($(this));
        });
    });

    // Aviso de saída de formulário modificado (DEC-22).
    $(document).on('input change', 'form textarea, form input[type="text"], form input[type="email"], form input[type="file"], form input[type="search"], form input[type="checkbox"], form input[type="radio"], form input[type="number"], form input[type="time"], form input[type="date"], form input[type="tel"], form input[type="url"], form select', function () {
        $(this).closest('form').data('dirty', true);
    });

    window.addEventListener('beforeunload', function (event) {
        const dirty = $('form').filter(function () {
            return $(this).data('dirty') && !$(this).data('submitting');
        });

        if (dirty.length > 0) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    $('#btn-dispatchEmails').on('click', function () {
        const $button = $(this);
        const $form = $button.closest('form');
        // "Marcar Todos" restrito ao formulário atual (DEC-22/TEC-11).
        const $checkboxes = $form.length ? $form.find('input[type="checkbox"]') : $('input[type="checkbox"]');

        if ($button.val() == 1) {
            $checkboxes.prop('checked', false);
            $button.val(0).text(' Marcar Todos');
            $button.prepend("<i class='icon-check'></i>");
        } else {
            $checkboxes.prop('checked', true);
            $button.val(1).text(' Desmarcar Todos');
            $button.prepend("<i class='icon-check-empty'></i>");
        }
    });

    $('#tabela-inscritos').DataTable({
        dom: 'B',
        buttons: {
            buttons: [{
                extend: 'excel',
                text: 'Exportar para Excel',
                className: 'btn-outline-primary',
                exportOptions: {
                    columns: [0, 1, 2, 4, 5, 6, 7, 8, 9],
                    format: {
                        body: function (data) {
                            let newData = data.replace(/<br\s*\/?>/gi, '; ');
                            while (newData.indexOf('  ') !== -1) {
                                newData = newData.replace(/ {2}/g, ' ');
                            }
                            return newData;
                        },
                    },
                },
            }],
            dom: { button: { className: 'btn' } },
        },
        paging: false,
        order: [],
        language: {
            search: 'Buscar:',
            searchPlaceholder: 'Buscar na tabela',
            emptyTable: 'Nenhum registro encontrado',
            zeroRecords: 'Nenhum registro encontrado',
            info: 'Mostrando _START_ a _END_ de _TOTAL_ registros',
            infoEmpty: 'Nenhum registro',
            infoFiltered: '(filtrado de _MAX_ registros no total)',
            lengthMenu: 'Exibir _MENU_ registros por página',
            loadingRecords: 'Carregando...',
            processing: 'Processando...',
            paginate: {
                first: 'Primeiro',
                last: 'Último',
                next: 'Próxima',
                previous: 'Anterior',
            },
            aria: {
                sortAscending: ': ative para ordenar a coluna de forma ascendente',
                sortDescending: ': ative para ordenar a coluna de forma descendente',
            },
        },
    });

    initMailTemplateFrequency();
    initOldDbProgress();
    initSchoolClassesProgress();

    $('#tabela-inscritos_filter input').attr('aria-label', 'Buscar na tabela de inscritos');

    $(document).on('click', '[data-remove-recommendation]', function (event) {
        event.preventDefault();
        $('#indicacao-' + $(this).data('remove-recommendation')).remove();
    });

    $(document).on('click', '[data-remove-horario]', function (event) {
        event.preventDefault();
        $('#horario-' + $(this).data('remove-horario')).remove();
    });

    $(document).on('click', '[data-remove-instrutor]', function (event) {
        event.preventDefault();
        $('#instrutor-' + $(this).data('remove-instrutor')).remove();
    });

    $(document).on('click', '[data-confirm]:not(form)', function (event) {
        if (!window.confirm($(this).data('confirm'))) {
            event.preventDefault();
        }
    });

    $('#logout-link').on('click', function (event) {
        event.preventDefault();
        document.getElementById('logout_form2').submit();
    });
});

function resetSubmitState($form) {
    const timer = $form.data('loadingTimer');

    if (timer) {
        window.clearTimeout(timer);
        $form.removeData('loadingTimer');
    }

    $form.removeData('submitting').removeAttr('aria-busy');
    $form.find('button[type="submit"]')
        .prop('disabled', false)
        .removeAttr('aria-disabled')
        .removeAttr('aria-busy');
    $('#global-loading').attr('hidden', 'hidden').removeAttr('aria-busy');
}

function initMailTemplateFrequency() {
    const $frequency = $('#sending_frequency');

    if (!$frequency.length) {
        return;
    }

    $frequency.on('change', function () {
        const value = $('#sending_frequency option:selected').val();
        const $dateDiv = $('#date-div');
        const $hourDiv = $('#hour-div');

        $dateDiv.empty();
        $hourDiv.empty();

        if (value == 'Única') {
            $dateDiv.append(
                '<div class="col-12 text-left"><label for="sending_date">Data*:</label></div>' +
                '<div class="col-12"><input class="custom-form-control custom-datepicker" style="max-width:130px" name="sending_date" id="sending_date" autocomplete="off" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" title="Informe a data no formato dd/mm/aaaa" required></div>'
            );
            $('.custom-datepicker').datepicker({ showOn: 'both', buttonText: '<i class="far fa-calendar"></i>' });
        } else if (value == 'Mensal') {
            $dateDiv.append(
                '<div class="col-12 text-left"><label for="sending_date">Dia*:</label></div>' +
                '<div class="col-12"><input class="custom-form-control" style="max-width:80px" type="number" min="1" max="31" step="1" name="sending_date" id="sending_date" required></div>'
            );
        } else if (value == 'Inicio do período de avaliação') {
            $dateDiv.append(
                '<div class="col-12 text-left"><label for="sending_date">Dias após o inicio do período*:</label></div>' +
                '<div class="col-12"><input class="custom-form-control" style="max-width:80px" type="number" min="0" step="1" name="sending_date" id="sending_date" value="0" required></div>'
            );
        } else if (value == 'Final do período de avaliação') {
            $dateDiv.append(
                '<div class="col-12 text-left"><label for="sending_date">Dias antes do final do período*:</label></div>' +
                '<div class="col-12"><input class="custom-form-control" style="max-width:80px" type="number" min="0" step="1" name="sending_date" id="sending_date" value="0" required></div>'
            );
        }

        if (value != 'Manual') {
            $hourDiv.append(
                '<div class="col-12 text-left"><label for="sending_hour">Hora*:</label></div>' +
                '<div class="col-12"><input class="custom-form-control" style="max-width:100px" name="sending_hour" id="sending_hour" type="time" required></div>'
            );
        }
    });
}

function initOldDbProgress() {
    if (!$('#btn-importfile').length) {
        return;
    }

    let delay = 1000;
    let stopped = false;

    const scheduleNext = function () {
        if (stopped) {
            return;
        }

        const nextDelay = delay;
        delay = Math.min(delay * 2, 15000);
        setTimeout(progress, nextDelay);
    };

    const isFinished = function (json) {
        return json.failed === true
            || json.status === 'succeeded'
            || json.status === 'failed'
            || (json.data !== null && json.data !== '')
            || (typeof json.progress === 'number' && json.progress >= 100);
    };

    const progress = function () {
        $.ajax({
            url: window.location.origin + '/monitor/getImportOldDBJob',
            dataType: 'json',
            timeout: 10000,
            error: function () {
                stopped = true;
                showPollingError();
            },
            success: function (json) {
                if ('progress' in json) {
                    if (!json.data && !json.failed) {
                        if (document.getElementById('progressbar')) {
                            $('#progressbar').progressbar('value', json.progress);
                        } else if (json.progress != 100) {
                            document.getElementById('btn-importfile').disabled = true;
                            $('#progressbar-div').append("<div id='progressbar'><div class='progress-label'></div></div>");
                            const progressbar = $('#progressbar');
                            const progressLabel = $('.progress-label');
                            progressbar.progressbar({
                                value: false,
                                change: function () {
                                    progressLabel.text(progressbar.progressbar('value') + '%');
                                },
                                complete: function () {
                                    document.getElementById('btn-importfile').disabled = false;
                                    $('#progressbar').remove();
                                    $('#msg-top').empty();
                                    $('#msg-top').append("<p id='success-message' class='alert alert-success'>Os dados foram importados com sucesso.</p>");
                                },
                            });
                        }
                    } else if (json.data && JSON.parse(json.data).status == 'failed' && !document.getElementById('error-message-bottom')) {
                        document.getElementById('btn-importfile').disabled = false;
                        $('#progressbar').remove();
                        const failedLines = JSON.parse(json.data).linhas_com_erros;
                        $('#msg-top').empty();
                        $('#msg-top').append("<p id='error-message' class='alert alert-danger'>Ocorreram alguns erros na importação iniciada em " + json.started_at_exact + '. Linhas do arquivo que não foram possíveis a importação: ' + failedLines + '</p>');
                    } else if (json.failed) {
                        document.getElementById('btn-importfile').disabled = false;
                        $('#progressbar').remove();
                        $('#msg-top').empty();
                        $('#msg-top').append("<p id='error-message' class='alert alert-danger'>Não foi possivel importar os dados iniciada em " + json.started_at_exact + '. Falha critica.</p>');
                    }
                }

                if (isFinished(json)) {
                    stopped = true;
                    return;
                }

                scheduleNext();
            },
        });
    };

    setTimeout(progress, 50);
}

function initSchoolClassesProgress() {
    if (!$('#btn-importModal').length) {
        return;
    }

    let delay = 1000;
    let stopped = false;

    const scheduleNext = function () {
        if (stopped) {
            return;
        }

        const nextDelay = delay;
        delay = Math.min(delay * 2, 15000);
        setTimeout(progress, nextDelay);
    };

    const isFinished = function (json) {
        return json.failed === true
            || json.status === 'succeeded'
            || json.status === 'failed'
            || (typeof json.progress === 'number' && json.progress >= 100);
    };

    const progress = function () {
        $.ajax({
            url: window.location.origin + '/monitor/getimportschoolclassesjob',
            dataType: 'json',
            timeout: 10000,
            error: function () {
                stopped = true;
                showPollingError();
            },
            success: function (json) {
                if ('progress' in json) {
                    if (document.getElementById('progressbar')) {
                        $('#progressbar').progressbar('value', json.progress);
                    } else if (json.progress != 100) {
                        document.getElementById('btn-searchModal').disabled = true;
                        document.getElementById('btn-addModal').disabled = true;
                        document.getElementById('btn-importModal').disabled = true;
                        $('#progressbar-div').append("<div id='progressbar'><div class='progress-label'></div></div>");
                        const progressbar = $('#progressbar');
                        const progressLabel = $('.progress-label');
                        progressbar.progressbar({
                            value: false,
                            change: function () {
                                progressLabel.text(progressbar.progressbar('value') + '%');
                            },
                            complete: function () {
                                location.replace(location);
                            },
                        });
                    }
                }

                if (isFinished(json)) {
                    stopped = true;
                    return;
                }

                scheduleNext();
            },
        });
    };

    setTimeout(progress, 50);
}

function showPollingError() {
    if (document.getElementById('ajax-error-message')) {
        return;
    }

    const $container = $('#progressbar-div');

    if (!$container.length) {
        return;
    }

    $container.append(
        "<p id='ajax-error-message' class='alert alert-danger' role='alert'>" +
        'Não foi possível consultar o andamento da importação. ' +
        'Verifique sua conexão e recarregue a página.</p>'
    );
}
