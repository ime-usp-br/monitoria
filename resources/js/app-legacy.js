
    function _createForOfIteratorHelper(o, allowArrayLike) { var it; if (typeof Symbol === "undefined" || o[Symbol.iterator] == null) { if (Array.isArray(o) || (it = _unsupportedIterableToArray(o)) || allowArrayLike && o && typeof o.length === "number") { if (it) o = it; var i = 0; var F = function F() {}; return { s: F, n: function n() { if (i >= o.length) return { done: true }; return { done: false, value: o[i++] }; }, e: function e(_e) { throw _e; }, f: F }; } throw new TypeError("Invalid attempt to iterate non-iterable instance.\nIn order to be iterable, non-array objects must have a [Symbol.iterator]() method."); } var normalCompletion = true, didErr = false, err; return { s: function s() { it = o[Symbol.iterator](); }, n: function n() { var step = it.next(); normalCompletion = step.done; return step; }, e: function e(_e2) { didErr = true; err = _e2; }, f: function f() { try { if (!normalCompletion && it["return"] != null) it["return"](); } finally { if (didErr) throw err; } } }; }

    function _unsupportedIterableToArray(o, minLen) { if (!o) return; if (typeof o === "string") return _arrayLikeToArray(o, minLen); var n = Object.prototype.toString.call(o).slice(8, -1); if (n === "Object" && o.constructor) n = o.constructor.name; if (n === "Map" || n === "Set") return Array.from(o); if (n === "Arguments" || /^(?:Ui|I)nt(?:8|16|32)(?:Clamped)?Array$/.test(n)) return _arrayLikeToArray(o, minLen); }
    
    function _arrayLikeToArray(arr, len) { if (len == null || len > arr.length) len = arr.length; for (var i = 0, arr2 = new Array(len); i < len; i++) { arr2[i] = arr[i]; } return arr2; }
    
    $(function () {
      // Acessibilidade (RGN-006/WCAG 2.1/2.2 AA): ao abrir, leva o foco para
      // dentro do diálogo; ao fechar, devolve o foco ao controle acionador.
      $(document).on('show.bs.modal', '.modal', function (event) {
        var trigger = event.relatedTarget;
        if (trigger && typeof trigger.focus === 'function') {
          $(this).data('returnFocus', trigger);
        }
      });
      $(document).on('shown.bs.modal', '.modal', function () {
        if (!this.contains(document.activeElement)) {
          this.focus();
        }
      });
      $(document).on('keydown', function (event) {
        if (event.key !== 'Escape' && event.which !== 27) {
          return;
        }
        var $modal = $('.modal.show').last();
        if ($modal.length) {
          event.preventDefault();
          $modal.modal('hide');
        }
      });
      $(document).on('hidden.bs.modal', '.modal', function () {
        var trigger = $(this).data('returnFocus');
        $(this).removeData('returnFocus');
        if (trigger && document.body.contains(trigger) && typeof trigger.focus === 'function') {
          trigger.focus();
        }
      });
      document.documentElement.dataset.modalFocus = 'ready';

      $('#btn-addClassSchedule2').on('click', function(e) {
        var count = document.getElementById('count-new-classSchedule');
        var id = parseInt(count.value)+1;
        count.value = id;
        var diasmnocp = $('#diasmnocp-add').val();
        var diasDaSemana = ["seg","ter","qua","qui","sex","sab","dom"];
        var error = false;
        $('#diasmnocp-add-error-div').empty();
        if(!diasDaSemana.includes(diasmnocp)){
          error = true;
          var errorLabel = "<p class='alert alert-warning align-items-center'>Escolha um dia da semana</p>";
          $('#diasmnocp-add-error-div').append(errorLabel);
        }
        var horent = $('#horent-add').val();
        var horsai = $('#horsai-add').val();
        var validHour = /^([0-1][0-9]|2[0-3]):([0-5][0-9])$/;
        $('#horent-add-error-div').empty();
        if(!validHour.test(horent)){
          error = true;
          var errorLabel = "<p class='alert alert-warning align-items-center'>Informe a hora de entrada</p>";
          $('#horent-add-error-div').append(errorLabel);
        }
        $('#horsai-add-error-div').empty();
        if(!validHour.test(horsai)){
          error = true;
          var errorLabel = "<p class='alert alert-warning align-items-center'>Informe a hora de saida</p>";
          $('#horsai-add-error-div').append(errorLabel);
        }
        if(error){
          e.preventDefault();
          e.stopPropagation();
          return
        }
        var label = diasmnocp+" "+horent+" "+horsai;
        var html = ['<div id="horario-new'+id+'">',
            '<input id="horarios[new'+id+'][diasmnocp]" name="horarios[new'+id+'][diasmnocp]" type="hidden" value='+diasmnocp+'>',
            '<input id="horarios[new'+id+'][horent]" name="horarios[new'+id+'][horent]" type="hidden" value='+horent+'>',
            '<input id="horarios[new'+id+'][horsai]" name="horarios[new'+id+'][horsai]" type="hidden" value='+horsai+'>',
            '<label id="label-horario-new'+id+'" class="font-weight-normal">'+label+'</label>',
            '<button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"',
            '    style="padding-left:0px"',
            '    id="btn-remove-horario-new'+id+'"',
            '    data-remove-horario="new'+id+'"',
            '    title="Remover"',
            '    aria-label="Remover horário"',
            '>',
            '    <i class="fas fa-trash-alt"></i>',
            '</button>',
            '<br/>',
        '</div>'].join("\n");
        $('#novos-horarios').append(html);
      });
      $('#addClassScheduleModal').on('show.bs.modal', function(e){
        $('#diasmnocp-add-error-div').empty();
        $('#horent-add-error-div').empty();
        $('#horsai-add-error-div').empty();
        $('#diasmnocp-add').val("");
        $('#horent-add').val("");
        $('#horsai-add').val("");
      });
      $('#btn-addInstructor2').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var count = document.getElementById('count-new-instructor');
        var id = parseInt(count.value)+1;
        count.value = id;
        var codpes = $('#codpes-add').val();
        $('#codpes-div').empty();
        if($.isNumeric(codpes)){
          $.ajax({
            url: baseURL + '/instructors?codpes=' + codpes,
            dataType: 'json',
            timeout: 10000,
            error: function () {
              $('#codpes-div').append("<p class='alert alert-danger' role='alert'>Não foi possível consultar o Replicado. Verifique sua conexão e tente novamente.</p>");
            },
          success: function success(instructor){
            var nompes = instructor && typeof instructor === 'object' ? instructor.nompes : instructor;
            if(nompes != "" && nompes != null){
              var html = ['<div id="instrutor-new'+id+'">',
                  '<input id="instrutores[new'+id+'][codpes]" name="instrutores[new'+id+'][codpes]" type="hidden" value='+codpes+'>',
                  '<label id="label-instrutor-new'+id+'" class="font-weight-normal">'+nompes+'</label>',
                  '<button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"',
                  '    style="padding-left:0px"',
                  '    id="btn-remove-instrutor-new'+id+'"',
                  '    data-remove-instrutor="new'+id+'"',
                  '    title="Remover"',
                  '    aria-label="Remover professor(a)"',
                  '>',
                  '    <i class="fas fa-trash-alt"></i>',
                  '</button>',
                  '<br/>',
              '</div>'].join("\n");
              $('#novos-instrutores').append(html);
              $('#addInstructorModal').modal('hide');
            } else{
              var error = "<p class='alert alert-warning align-items-center'>Docente não encontrado</p>";
              $('#codpes-div').append(error);
            }
          }
          });
        }else{
          var error = "<p class='alert alert-warning align-items-center' role='alert'>Informe um número USP válido</p>";
          $('#codpes-div').append(error);

        }
      });
      $('#btn-chooseRecommendationModal').on('click', function(e) {
        var codpes = $('#chosen-student:checked').val();
        var nompes = $("label[for='"+codpes+"']").text();
        var count = document.getElementById('count-new-recommendation');
        var id = parseInt(count.value)+1;
        count.value = id;
        if(codpes != "" && nompes != ""){
          var html = ['<div id="indicacao-new'+id+'">',
              '<input id="recommendations[new'+id+'][codpes]" name="recommendations[new'+id+'][codpes]" type="hidden" value='+codpes+'>',
              '<label id="label-indicacao-new'+id+'" class="font-weight-normal">'+nompes+'</label>',
              '<button type="button" class="btn btn-link btn-sm text-dark text-decoration-none"',
              '    style="padding-left:0px"',
              '    id="btn-remove-indicacao-new'+id+'"',
              '    data-remove-recommendation="new'+id+'"',
              '>',
              '    <i class="fas fa-trash-alt"></i>',
              '</button>',
              '<br/>',
          '</div>'].join("\n");
          $('#novas-indicacoes').append(html);
          $('#addRecommendationModal').modal('hide');

        }
      });
      $('#btn-addRecommendationModal').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var codpes = $('#codpes-add').val();
        var nompes_modal = $('#nompes-add').val();
        $('#msn-div').empty();
        $('#select-student-div').empty();
        if($.isNumeric(codpes)){
          $.ajax({
            url: baseURL + '/students?codpes=' + codpes,
            dataType: 'json',
          success: function success(estudante){
            if(estudante != ""){
              var label_titulo = "<h4 class='modal-title text-center'>Escolha um aluno</h4>";
              $('#msn-div').append(label_titulo);
              $('#btn-addRecommendationModal')
              var html ="<input class='checkbox' type='radio' id='chosen-student' name='chosen-student' value='"+estudante['codpes']+"'/></input><label for='"+estudante['codpes']+"'> "+estudante['nompes']+"</label><br>"
              $('#select-student-div').append(html);
            } else{
              var error = "<p class='alert alert-warning align-items-center'>Aluno não encontrado</p>";
              $('#msn-div').append(error);
            }
          }
          });
        }else if(nompes_modal != ""){
          $.ajax({
            url: baseURL + '/students?nompes=' + nompes_modal,
            dataType: 'json',
          success: function success(estudantes){
            if(estudantes != ""){
              var label_titulo = "<h4 class='modal-title text-center'>Escolha um aluno</h4>";
              $('#msn-div').append(label_titulo);
              $('#btn-addRecommendationModal')
              estudantes.forEach(function (estudante, i){
                if(i<10){
                  var html ="<input class='checkbox' type='radio' id='chosen-student' name='chosen-student' value='"+estudante['codpes']+"'/></input><label for='"+estudante['codpes']+"'> "+estudante['nompes']+"</label><br>"
                  $('#select-student-div').append(html);
                }
              })
            } else{
              var error = "<p class='alert alert-warning align-items-center'>Aluno não encontrado</p>";
              $('#msn-div').append(error);
            }
          }
          });
        }else{
          var error = "<p class='alert alert-warning align-items-center'>Informe um número USP ou nome válidos</p>";
          $('#msn-div').append(error);
        }
      });$('#btn-searchSelectModal').on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var codpes = $('#codpes-select').val();
        var nompes_modal = $('#nompes-select').val();
        $('#msn-div').empty();
        $('#select-student-div').empty();
        if($.isNumeric(codpes)){
          $.ajax({
            url: baseURL + '/students?codpes=' + codpes,
            dataType: 'json',
          success: function success(estudante){
            if(estudante != ""){
              var label_titulo = "<h4 class='modal-title text-center'>Escolha um aluno</h4>";
              $('#msn-div').append(label_titulo);
              $('#btn-addRecommendationModal')
              var html ="<input class='checkbox' type='radio' id='codpes' name='codpes' value='"+estudante['codpes']+"'/></input><label> "+estudante['nompes']+" N.° USP "+estudante['codpes']+"</label><br>"
              $('#select-student-div').append(html);
            } else{
              var error = "<p class='alert alert-warning align-items-center'>Aluno não encontrado</p>";
              $('#msn-div').append(error);
            }
          }
          });
        }else if(nompes_modal != ""){
          $.ajax({
            url: baseURL + '/students?nompes=' + nompes_modal,
            dataType: 'json',
          success: function success(estudantes){
            if(estudantes != ""){
              var label_titulo = "<h4 class='modal-title text-center'>Escolha um aluno</h4>";
              $('#msn-div').append(label_titulo);
              $('#btn-addRecommendationModal')
              estudantes.forEach(function (estudante, i){
                if(i<10){
                  var html ="<input class='checkbox' type='radio' id='codpes' name='codpes' value='"+estudante['codpes']+"'/></input><label> "+estudante['nompes']+" N.° USP "+estudante['codpes']+"</label><br>"
                  $('#select-student-div').append(html);
                }
              })
            } else{
              var error = "<p class='alert alert-warning align-items-center'>Aluno não encontrado</p>";
              $('#msn-div').append(error);
            }
          }
          });
        }else{
          var error = "<p class='alert alert-warning align-items-center'>Informe um número USP ou nome válidos</p>";
          $('#msn-div').append(error);
        }
      });
      $('#addInstructorModal').on('show.bs.modal', function(e){
        $('#codpes-div').empty();
        $('#codpes-add').val("");
        $('#nompes-add').val("");
      });
      $('#addRecommendationModal').on('show.bs.modal', function(e){
        $('#codpes-add').val("");
        $('#nompes-add').val("");
        $('#msn-div').empty();
        $('#select-student-div').empty();
      });
      $('#selectUnenrolledStudentModal').on('show.bs.modal', function(e){
        $('#codpes-select').val("");
        $('#nompes-select').val("");
        $('#msn-div').empty();
        $('#select-student-div').empty();
      });
      $('#removalModal').on('show.bs.modal', function (event) {
        var button = $(event.relatedTarget);
        var routePath = button.attr('href');
        $(this).find('.modal-footer form').attr('action', routePath);
      });
      $('#revokeModal').on('show.bs.modal', function (event) {
        var button = $(event.relatedTarget);
        var routePath = button.attr('href') || button.data('href');
        $(this).find('.modal-content form').attr('action', routePath);
      });
      $('.custom-datepicker').datepicker({
        showOn: 'both',
        buttonText: '<i class="far fa-calendar"></i>',
      });
      $('.custom-datepicker').datepicker('option', $.datepicker.regional["pt-BR"]);
      $('#table_id').DataTable({
        dom: 'Bfrtip',
        buttons: [
            'copy', 'csv', 'excel', 'pdf'
        ]
      });

    });
