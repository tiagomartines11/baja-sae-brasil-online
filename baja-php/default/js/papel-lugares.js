// The place picker of the role page, juiz/admin_usuario.php (BAJAAPP-116),
// without reloading the page.
//
// Without this script the form works step by step: each select has a
// "continuar" button that sends the form back to the page, which shows the
// next step. With it, every change asks the page for the form as it should
// now look (admin_usuario.php?lugares=1 with the form's fields, answered
// as JSON by the same code that prints the page) and fills it in.
//
// The page prints every element this script fills, with room kept for it
// (a select's height, the provas box, two lines for the end note and the
// summary). This script fills those elements and shows or hides levels
// when the person changes something; it never adds anything above the
// button while a request is out, so nothing on the screen jumps by itself.
//
// The server decides what is offered and judges what is sent: this only
// shows what it answered.
(function () {
    'use strict';

    var form = document.getElementById('form-dar');
    if (!form || !window.fetch || !window.URLSearchParams || !window.FormData) {
        return; // the form keeps working without the script
    }
    var lugares = document.getElementById('lugares');
    var linhas = document.getElementById('linhas');
    var modelo = document.getElementById('linha-modelo');
    var papel = document.getElementById('role');
    var fimNota = document.getElementById('fim-nota');
    var resumo = document.getElementById('resumo');

    // Each answer is numbered; an answer to an older question is dropped.
    var perguntas = 0;

    // --- Without JavaScript, these send the form back; with it, not needed.
    form.querySelectorAll('button.continuar').forEach(function (botao) { botao.remove(); });
    form.querySelectorAll('button[formaction]').forEach(function (botao) { botao.type = 'button'; });

    // --- Asking the page -------------------------------------------------

    function perguntar() {
        var numero = ++perguntas;
        var campos = new URLSearchParams();
        new FormData(form).forEach(function (valor, nome) {
            if (nome !== '_csrf') campos.append(nome, valor);
        });
        fetch(form.dataset.lugares + '&' + campos.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (resposta) {
                if (!resposta.ok) throw new Error('HTTP ' + resposta.status);
                return resposta.json();
            })
            .then(function (modeloDaPagina) {
                if (numero === perguntas) aplicar(modeloDaPagina);
            })
            .catch(function () {
                // The form still works: "Dar papel" sends what is on screen and the server judges it.
                if (numero === perguntas) fimNota.textContent = 'Não foi possível atualizar a escolha. Recarregue a página.';
            });
    }

    // --- Filling the form with the page's answer ---------------------------

    function aplicar(resposta) {
        lugares.dataset.profundidade = resposta.profundidade;
        form.querySelector('input[name="papel_visto"]').value = resposta.papel;
        var numeros = Object.keys(resposta.linhas);
        numeros.forEach(function (numero) {
            preencherLinha(linhaNumero(numero), resposta.linhas[numero]);
        });
        var removivel = linhas.children.length > 1;
        linhas.querySelectorAll('.remover').forEach(function (botao) {
            botao.hidden = !removivel;
        });
        fimNota.textContent = resposta.fim.texto;
        fimNota.classList.toggle('fim-erro', resposta.fim.erro);
        resumo.textContent = resposta.resumo;
    }

    function linhaNumero(numero) {
        return linhas.querySelector('.linha[data-linha="' + numero + '"]');
    }

    function preencherLinha(linha, vista) {
        if (!linha) return;
        campo(linha, 'visto').value = vista.visto;
        campo(linha, 'anteriores').value = vista.evento.mostrandoAnteriores ? '1' : '';
        var aviso = campo(linha, 'aviso');
        aviso.textContent = vista.aviso || '';
        aviso.hidden = !vista.aviso;

        nivel(linha, 'programa').hidden = !vista.programa.mostrar;
        preencherEscolha(nivel(linha, 'programa'), 'Programa', vista.programa.opcoes, vista.programa.escolhido);

        var evento = nivel(linha, 'evento');
        evento.hidden = !vista.evento.mostrar;
        preencherEscolha(evento, 'Evento', vista.evento.opcoes, vista.evento.escolhido);
        campo(linha, 'anteriores-botao').hidden = !(vista.evento.anteriores && !vista.evento.mostrandoAnteriores);
        campo(linha, 'evento-aviso').textContent = vista.evento.aviso || '';

        nivel(linha, 'itens').hidden = !vista.itens.mostrar;
        preencherItens(campo(linha, 'itens'), vista.itens);
    }

    // A select, or its only option as text (as LugaresHtml::escolha prints it).
    function preencherEscolha(nivelEl, rotulo, opcoes, escolhido) {
        var select = nivelEl.querySelector('select');
        var unico = nivelEl.querySelector('.unico');
        select.textContent = '';
        if (opcoes.length !== 1) {
            select.appendChild(new Option('— escolher ' + rotulo.toLowerCase() + ' —', ''));
        }
        opcoes.forEach(function (opcao) {
            select.appendChild(new Option(opcao.rotulo, opcao.valor, false, opcao.valor === escolhido));
        });
        select.value = escolhido === null ? '' : escolhido;
        select.hidden = opcoes.length === 1;
        unico.hidden = opcoes.length !== 1;
        unico.textContent = opcoes.length === 1 ? opcoes[0].rotulo.replace(/^[\s ]+/, '') : '';
    }

    // The provas box (as LugaresHtml::itens prints it).
    function preencherItens(caixa, itens) {
        caixa.textContent = '';
        if (itens.inteiro) {
            var inteiro = document.createElement('div');
            inteiro.className = 'inteiro';
            inteiro.appendChild(caixinha(itens.inteiro, true));
            caixa.appendChild(inteiro);
        }
        [['provas', 'Provas'], ['filas', 'Filas']].forEach(function (par) {
            if (itens[par[0]].length === 0) return;
            var grupo = document.createElement('div');
            grupo.className = 'grupo';
            grupo.dataset.grupo = par[0];
            var titulo = document.createElement('div');
            titulo.className = 'grupo-titulo';
            titulo.textContent = par[1] + ' ';
            var todas = document.createElement('button');
            todas.type = 'button';
            todas.className = 'link';
            todas.dataset.marcarTodas = '';
            todas.textContent = 'marcar todas';
            titulo.appendChild(todas);
            grupo.appendChild(titulo);
            itens[par[0]].forEach(function (item) { grupo.appendChild(caixinha(item, false)); });
            caixa.appendChild(grupo);
        });
        var aviso = itens.aviso || (caixa.children.length === 0 ? 'Escolha o evento.' : null);
        if (aviso) {
            var span = document.createElement('span');
            span.className = 'aviso';
            span.textContent = aviso;
            caixa.appendChild(span);
        }
        mostrarSoOInteiro(caixa);
    }

    function caixinha(item, ehInteiro) {
        var label = document.createElement('label');
        var input = document.createElement('input');
        input.type = 'checkbox';
        input.name = 'nodes[]';
        input.value = item.valor;
        input.checked = item.marcado;
        if (ehInteiro) input.dataset.inteiro = '';
        label.appendChild(input);
        label.appendChild(document.createTextNode(' ' + item.rotulo));
        return label;
    }

    // "o evento inteiro" ticked: the provas and queues are unticked and hidden
    // (the event reaches them all, those created later too).
    function mostrarSoOInteiro(caixa) {
        var inteiro = caixa.querySelector('input[data-inteiro]');
        var marcado = !!(inteiro && inteiro.checked);
        caixa.querySelectorAll('.grupo').forEach(function (grupo) {
            grupo.hidden = marcado;
            if (marcado) grupo.querySelectorAll('input').forEach(function (input) { input.checked = false; });
        });
    }

    function campo(linha, nome) { return linha.querySelector('[data-campo="' + nome + '"]'); }
    function nivel(linha, nome) { return linha.querySelector('.nivel[data-nivel="' + nome + '"]'); }

    // --- What the person does ----------------------------------------------

    // Room for what is coming, kept at once: the levels the role reaches are
    // shown (with "carregando…") before the answer arrives.
    function carregando(nivelEl) {
        var select = nivelEl.querySelector('select');
        if (select) {
            select.textContent = '';
            select.appendChild(new Option('carregando…', ''));
            select.hidden = false;
            nivelEl.querySelector('.unico').hidden = true;
        }
        var caixa = nivelEl.querySelector('.itens-caixa');
        if (caixa) caixa.textContent = 'carregando…';
    }

    // How deep the chosen role goes (PlacePicker::depth, printed on each option).
    function profundidadeDoPapel() {
        var opcao = papel.options[papel.selectedIndex];
        return (opcao && opcao.dataset.profundidade) || 'nenhum';
    }

    // The levels a row shows for that depth, at once, each "carregando…"
    // until the answer fills it.
    function prepararNiveis(linha, profundidade) {
        var niveis = { programa: ['programa', 'evento', 'provas'], evento: ['evento', 'provas'], itens: ['provas'] };
        Object.keys(niveis).forEach(function (nome) {
            var el = nivel(linha, nome);
            el.hidden = niveis[nome].indexOf(profundidade) === -1;
            carregando(el);
        });
    }

    papel.addEventListener('change', function () {
        var profundidade = profundidadeDoPapel();
        lugares.dataset.profundidade = profundidade;
        linhas.querySelectorAll('.linha').forEach(function (linha) { prepararNiveis(linha, profundidade); });
        perguntar();
    });

    linhas.addEventListener('change', function (evento) {
        var alvo = evento.target;
        var linha = alvo.closest('.linha');
        if (alvo.tagName === 'SELECT') {
            // The levels below the one changed are now someone else's.
            var abaixo = alvo.closest('.nivel').dataset.nivel === 'programa' ? ['evento', 'itens'] : ['itens'];
            if (alvo.closest('.nivel').dataset.nivel === 'programa') campo(linha, 'anteriores').value = '';
            abaixo.forEach(function (nome) { if (!nivel(linha, nome).hidden) carregando(nivel(linha, nome)); });
        }
        if (alvo.matches('input[data-inteiro]')) mostrarSoOInteiro(alvo.closest('.itens-caixa'));
        perguntar();
    });

    linhas.addEventListener('click', function (evento) {
        var alvo = evento.target;
        var linha = alvo.closest('.linha');
        if (alvo.matches('[data-marcar-todas]')) {
            alvo.closest('.grupo').querySelectorAll('input[type="checkbox"]').forEach(function (input) { input.checked = true; });
            perguntar();
        } else if (alvo.matches('[data-campo="anteriores-botao"]')) {
            campo(linha, 'anteriores').value = '1';
            alvo.hidden = true;
            perguntar();
        } else if (alvo.matches('.remover')) {
            linha.remove();
            perguntar();
        }
    });

    // "+ outro lugar": a copy of the page's model row, numbered after the last.
    form.querySelector('button[name="mais_linha"]').addEventListener('click', function () {
        var maior = -1;
        linhas.querySelectorAll('.linha').forEach(function (linha) { maior = Math.max(maior, parseInt(linha.dataset.linha, 10)); });
        var html = modelo.innerHTML.replace(/__N__/g, String(maior + 1));
        var molde = document.createElement('div');
        molde.innerHTML = html;
        var nova = molde.firstElementChild;
        nova.querySelectorAll('button.continuar').forEach(function (botao) { botao.remove(); });
        nova.querySelectorAll('button[formaction]').forEach(function (botao) { botao.type = 'button'; });
        linhas.appendChild(nova);
        prepararNiveis(nova, profundidadeDoPapel());
        perguntar();
    });

    var outros = document.getElementById('outros-marcados');
    if (outros) outros.addEventListener('change', perguntar);
    document.getElementById('valid_until').addEventListener('change', perguntar);

    // The page was printed by the server, so it is up to date; only the
    // provas of a ticked "o evento inteiro" are hidden now.
    linhas.querySelectorAll('.itens-caixa').forEach(mostrarSoOInteiro);
}());
