// Review screen: what is drawn when. Decides which parts of the page need
// redrawing after each answer from the server, and hands each part to the
// module that draws it.

import {
  avisosDosResultados, desenharAvisoDosResultados, desenharBarra, desenharFila, desenharFilaParada, desenharLinhaParada,
} from './revisao-barra.js';
import { avisoDeConexao, chaveAoVivo, chaveDoDetalhe as chaveDoPainel } from './revisao-conexao.js';
import { alternarConta } from './revisao-conta.js';
import { podeDecidirSobreAlerta } from './revisao-decisoes.js';
import { desenharDetalheDeAlerta, desenharDetalheDeCarro, desenharDetalheDeEntrada, textoDoRodape } from './revisao-detalhe.js';
import { el, estaDigitandoEm, substituir } from './revisao-dom.js';
import { avisoDeDiferencas, avisoDeReconciliacao } from './revisao-frases.js';
import { encontrarAlerta } from './revisao-fila.js';
import { chaveDoHistorico as chaveDasLinhasDoHistorico } from './revisao-historico.js';
import { criarLegenda } from './revisao-legenda.js';
import { acompanharFila, conteudoDoDetalhe, detalheMudou, fraseDaFila } from './revisao-parada.js';
import { desenharAvisoDaPista, recadoDaPista } from './revisao-pista.js';
import { encontrarEntrada } from './revisao-raias-logica.js';
import { desenharFontes, desenharHistorico, desenharTabelaDeCarros } from './revisao-tabela.js';
import {
  agoraServidorMs, armazenamentoLocal, ehCelular, escolherOrdemDosCarros, horarioOficialMs, pagina, semDecisoes, tela,
} from './revisao-tela.js';
import { desenharRecado, desenharTira, escolherRecado, recadoDeDiferencas, recadoDeEventoTerminado, resumoDaTira } from './revisao-tira.js';

export const alertaSelecionado = () => (tela.selecao?.tipo === 'alerta' ? encontrarAlerta(tela.estado, tela.selecao.id) : null);

// True when the loaded timeline no longer matches the state.
//
// For a flag that means its entries changed (its signature is different):
// the timeline is then reloaded on its own. For a car's whole race it means
// anything at all changed; during a race that is every few seconds, and
// reloading a whole race that often would be wasteful, so the timeline
// offers a button. Pieces of time follow the state on their own
// (revisao-linha.js) and are never behind.
export function janelaDesatualizada() {
  if (tela.janela === null || !tela.selecao || !tela.estado) {
    return false;
  }
  if (tela.selecao.tipo === 'carro') {
    return tela.janelaVersao !== null && tela.janelaVersao !== tela.estado.versao;
  }
  const alerta = alertaSelecionado();
  return alerta !== null && alerta.assinatura !== tela.janelaAssinatura;
}

// The <datalist> behind every "número do carro" field.
export function atualizarListaDeCarros() {
  let lista = document.getElementById('carros-validos');
  if (!lista) {
    lista = el('datalist', { id: 'carros-validos' });
    document.body.appendChild(lista);
  }
  substituir(lista, (tela.estado.carros_validos ?? []).map((carro) => el('option', { value: carro.numero }, carro.equipe ?? '')));
}

// `ganchos` is what a click on the drawn page calls back into revisao.js:
//   acoes                      the decision actions (see revisao-acoes.js)
//   acoesDoDetalhe             the actions of the detail panel
//   escolherAlerta(id), escolherCarro(numero, momento)
//   abrirDoHistorico(alvo)     a line of the history: its flag, or its car at its moment
//   desenharLinha()            the timeline at the top (revisao-linha.js)
//   abrirSituacao()            phone: what the strip and the notice leave out
// Returns {desenharTudo, desenharDetalhe, desenharTopo, soltarListas,
// recomecar, dedo}.
export function criarDesenho(ganchos) {
  // The poll calls desenharTudo() every two seconds. Redrawing parts that did
  // not change would reset scroll positions and could swallow a click that
  // lands while a button is being replaced, so each part is redrawn only when
  // the things it shows are different. These two functions list those things.
  function chaveDasListas() {
    // chaveAoVivo: an answer with the same version can still bring a source
    // that went offline or a car that is now "parado".
    return JSON.stringify([
      tela.estado.versao, chaveAoVivo(tela.estado), tela.selecao, tela.ocupado, semDecisoes(),
      tela.ordemDosCarros, tela.contaAberta,
    ]);
  }

  function chaveDoDetalhe() {
    const carro = tela.selecao?.tipo === 'carro'
      ? (tela.estado.carros ?? []).find((linha) => linha.carro === tela.selecao.numero) ?? null
      : null;
    // Not the state's version: see chaveDoDetalhe() in revisao-conexao.js.
    // The chip the reviewer clicked is drawn from the timeline, which
    // refreshes on its own: its box follows what the chip says.
    const entrada = tela.entradaSelecionadaId === null ? null : encontrarEntrada(tela.janela, tela.entradaSelecionadaId);
    return JSON.stringify(entrada) + chaveDoPainel({
      selecao: tela.selecao,
      alerta: alertaSelecionado(),
      carro,
      janelaCarregada: tela.janela !== null,
      janelaAssinatura: tela.janelaAssinatura,
      desatualizada: janelaDesatualizada(),
      erroDaJanela: tela.erroDaJanela,
      entradaSelecionadaId: tela.entradaSelecionadaId,
      modoManual: tela.modoManual,
      trocandoId: tela.trocandoAtribuicao,
      ocupado: tela.ocupado,
      semConexao: semDecisoes(),
      largadaMs: tela.estado.corrida?.largada_ms ?? null,
    });
  }

  const desenhado = { listas: null, fontes: null, historico: null, detalhe: null };

  // Phone only: what keeps its place until the reviewer asks for the new
  // version (see revisao-parada.js). Null: nothing is held, the next
  // drawing shows what there is now.
  const parado = {
    fila: null,       // the queue on screen (acompanharFila)
    carros: null,     // the car numbers of the table, top to bottom
    historico: null,  // the state the history was drawn from
    detalhe: null,    // {escolha, conteudo} the detail panel was drawn from
  };

  // A tab was opened: nothing on it is under a finger yet, so it shows what
  // there is now.
  function soltarListas() {
    parado.fila = null;
    parado.carros = null;
    parado.historico = null;
    desenhado.listas = null;
    desenhado.historico = null;
  }

  // Everything is drawn again: the window went from the phone's page to the
  // computer's, or back.
  function recomecar() {
    soltarListas();
    parado.detalhe = null;
    tela.detalheParado = false;
    desenhado.fontes = null;
    desenhado.detalhe = null;
    substituir(pagina.celular.barraDecisao);
    desenharTudo();
  }

  // While the finger is down nothing is drawn: a button replaced between the
  // touch and the release loses the tap. A release that never comes (the
  // browser took the gesture over) must not stop the screen, hence the limit.
  const LIMITE_DO_TOQUE_MS = 1500;
  let toqueDesde = null;
  let desenhoPendente = false;
  const dedo = {
    tocou() { toqueDesde = performance.now(); },
    soltou() {
      toqueDesde = null;
      if (desenhoPendente) {
        desenhoPendente = false;
        desenharTudo();
      }
    },
  };
  const dedoNaTela = () => toqueDesde !== null && performance.now() - toqueDesde < LIMITE_DO_TOQUE_MS;
  // Keeps its own key: redrawn only when the prova gets a "??", a sensor or an observer.
  const desenharLegenda = criarLegenda(pagina.legenda, armazenamentoLocal());

  function desenharDetalhe() {
    if (!tela.estado) {
      return;
    }
    const contexto = {
      estado: tela.estado,
      janela: tela.janela,
      erroDaJanela: tela.erroDaJanela,
      desatualizado: janelaDesatualizada(),
      podeDecidir: podeDecidirSobreAlerta({ janelaCarregada: tela.janela !== null, desatualizada: janelaDesatualizada() }),
      entradaSelecionadaId: tela.entradaSelecionadaId,
      modoManual: tela.modoManual,
      trocandoId: tela.trocandoAtribuicao,
      motivo: tela.motivo,
      ocupado: tela.ocupado || semDecisoes(),
      acoes: ganchos.acoesDoDetalhe,
      barraDecisao: ehCelular() ? pagina.celular.barraDecisao : null,
    };
    const alerta = alertaSelecionado();
    if (!alerta || alerta.auto_resolvido) {
      // Only an open flag has decision buttons.
      substituir(pagina.celular.barraDecisao);
    }
    const carro = tela.selecao?.tipo === 'carro'
      ? (tela.estado.carros ?? []).find((linha) => linha.carro === tela.selecao.numero) ?? null
      : null;

    if (alerta) {
      desenharDetalheDeAlerta(pagina.detalhe, { ...contexto, alerta });
    } else if (carro) {
      // Opened from a line of the history, the timeline above goes to that
      // line's moment (revisao-linha.js); the panel itself is the same.
      desenharDetalheDeCarro(pagina.detalhe, { ...contexto, carro });
    } else if (tela.selecao?.tipo === 'alerta') {
      // Somebody (or a late upload) made the flag go away while it was open.
      // Remembered: this is drawn again as soon as the live timeline loads,
      // and the reviewer must still find out what happened to their flag.
      tela.selecao = null;
      tela.janela = null;
      tela.entradaSelecionadaId = null;
      tela.alertaSumiu = true;
      desenharNadaAberto();
    } else if (encontrarEntrada(tela.janela, tela.entradaSelecionadaId)) {
      // A chip clicked on the live timeline, with nothing else open.
      desenharDetalheDeEntrada(pagina.detalhe, contexto);
    } else {
      desenharNadaAberto();
    }
    desenhado.detalhe = chaveDoDetalhe();
    parado.detalhe = { escolha: escolhaAberta(), conteudo: conteudoAberto() };
    tela.decidiu = false;
    desenharRodape();
  }

  function desenharNadaAberto() {
    substituir(pagina.detalhe, el('p', { class: 'vazio' }, tela.alertaSumiu
      ? 'Este alerta não existe mais: foi resolvido. Escolha outro na fila.'
      : 'Escolha um alerta na fila, um carro na tabela ou um registro na linha do tempo.'));
  }

  // What the reviewer opened, by their own taps.
  const escolhaAberta = () => JSON.stringify([tela.selecao, tela.entradaSelecionadaId, tela.modoManual, tela.trocandoAtribuicao]);

  function conteudoAberto() {
    const carro = tela.selecao?.tipo === 'carro'
      ? (tela.estado.carros ?? []).find((linha) => linha.carro === tela.selecao.numero) ?? null
      : null;
    const escolhida = tela.entradaSelecionadaId !== null;
    return conteudoDoDetalhe({
      alerta: alertaSelecionado(),
      carro,
      entrada: escolhida ? encontrarEntrada(tela.janela, tela.entradaSelecionadaId) : null,
      entradaConhecida: !escolhida || tela.janela !== null,
    });
  }

  // On a phone the open flag does not change by itself: other buttons could
  // come under the finger. Its buttons go off, and the line above them
  // offers the new version. What the reviewer did themselves is shown at
  // once: something else opened, or their own decision (tela.decidiu).
  function deveEsperar() {
    return ehCelular() && !tela.decidiu && parado.detalhe !== null
      && parado.detalhe.escolha === escolhaAberta() && detalheMudou(parado.detalhe.conteudo, conteudoAberto());
  }

  // Phone: the line above the decision buttons, and whether they may be used.
  function desenharRodape() {
    if (!ehCelular()) {
      pagina.detalhe.inert = false;
      return;
    }
    const alerta = alertaSelecionado();
    // `inert`: neither a tap nor a key reaches what is inside.
    pagina.detalhe.inert = tela.detalheParado;
    pagina.celular.barraDecisao.inert = tela.detalheParado;
    let linha = { texto: 'Escolha um alerta, um carro ou um registro.', botao: null };
    if (tela.detalheParado) {
      linha = { texto: tela.selecao?.tipo === 'alerta' && !alerta ? 'Este alerta já foi resolvido.' : 'Isto mudou: confira de novo.', botao: 'Atualizar' };
    } else if (alerta) {
      linha = { texto: textoDoRodape({ alerta, estado: tela.estado, janela: tela.janela, erroDaJanela: tela.erroDaJanela }), botao: null };
    } else if (tela.selecao?.tipo === 'carro') {
      linha = { texto: `Carro ${tela.selecao.numero}`, botao: null };
    }
    desenharLinhaParada(pagina.celular.rodapeLinha, linha, () => {
      tela.detalheParado = false;
      desenharDetalhe();
      desenharTudo();
    });
  }

  // Phone: the strip and the notice under it. Also called every second, and
  // when a message is shown.
  function desenharTopo() {
    if (!ehCelular()) {
      return;
    }
    const { estado } = tela;
    if (estado) {
      desenharTira(pagina.celular.tira, resumoDaTira(estado, agoraServidorMs(), horarioOficialMs()), {
        simulacao: estado.simulacao, predefinicao: estado.predefinicao_de_teste,
      });
    }
    const pista = recadoDaPista(estado?.corrida);
    desenharRecado(pagina.celular.recado, escolherRecado([
      { texto: avisoDeConexao(tela.falhas, tela.sessaoExpirada), classe: 'erro' },
      { texto: tela.mensagem?.texto, classe: tela.mensagem?.classe },
      { texto: recadoDeDiferencas(estado?.diferencas_nao_corrigidas), classe: 'erro' },
      { texto: recadoDeEventoTerminado(estado), classe: 'informacao' },
      // Before the notices that can stay all day: this question waits ten minutes only.
      pista.pergunta,
      ...avisosDosResultados(estado).map((texto) => ({ texto, classe: 'erro' })),
      { texto: estado ? avisoDeReconciliacao(estado.correcoes_da_reconciliacao, agoraServidorMs()) : null, classe: 'erro' },
      pista.aprendendo,
    ]), ganchos.abrirSituacao);
  }

  // Phone: the queue, every flag in its place.
  function desenharFilaNoLugar(selecionadoId) {
    const fila = acompanharFila(parado.fila, tela.estado);
    parado.fila = fila.mostrada;
    desenharFilaParada(pagina.fila, tela.estado, fila, selecionadoId, ganchos.escolherAlerta);
    desenharLinhaParada(pagina.celular.filaParada, fraseDaFila(fila), () => {
      parado.fila = null;
      desenhado.listas = null;
      desenharTudo();
    });
  }

  function desenharListas() {
    const alertaId = tela.selecao?.tipo === 'alerta' ? tela.selecao.id : null;
    if (ehCelular()) {
      desenharFilaNoLugar(alertaId);
    } else {
      desenharFila(pagina.fila, tela.estado, alertaId, ganchos.escolherAlerta);
    }
    pagina.contagemAba.textContent = `(${(tela.estado.alertas_abertos ?? []).length})`;
    const { numeros, mudaram } = desenharTabelaDeCarros(pagina.carros, tela.estado,
      tela.selecao?.tipo === 'carro' ? tela.selecao.numero : null, ganchos.escolherCarro, tela.ordemDosCarros,
      (coluna) => { escolherOrdemDosCarros(coluna); parado.carros = null; desenharTudo(); },
      ehCelular() ? parado.carros : null,
      {
        aberta: tela.contaAberta,
        aoAlternar: (carro, fonteId) => { tela.contaAberta = alternarConta(tela.contaAberta, carro, fonteId); desenharTudo(); },
      });
    parado.carros = numeros;
    desenharLinhaParada(pagina.celular.carrosParados,
      mudaram ? { texto: 'A ordem mudou', botao: 'Reordenar' } : { texto: 'A ordem está em dia.', botao: null },
      () => { parado.carros = null; desenhado.listas = null; desenharTudo(); });
  }

  // The history. On a phone its newest lines wait for a tap: they come in at
  // the top and would push an "Desfazer" from under the finger.
  function desenharHistoricoSeMudou() {
    if (!ehCelular() || tela.decidiu || parado.historico === null) {
      parado.historico = tela.estado;
    }
    const chaveDasLinhas = chaveDasLinhasDoHistorico(parado.historico);
    const chave = JSON.stringify([chaveDasLinhas, tela.filtrosDoHistorico, tela.ocupado, semDecisoes()]);
    if (chave !== desenhado.historico) {
      desenharHistorico(pagina.historico, parado.historico, tela.filtrosDoHistorico, tela.ocupado || semDecisoes(), {
        desfazer: ganchos.acoes.desfazer, abrir: ganchos.abrirDoHistorico,
      });
      desenhado.historico = chave;
    }
    const haNovas = JSON.stringify(chaveDasLinhasDoHistorico(tela.estado)) !== JSON.stringify(chaveDasLinhas);
    desenharLinhaParada(pagina.celular.historicoParado,
      haNovas ? { texto: 'Há linhas novas', botao: 'Mostrar' } : { texto: 'O histórico está em dia.', botao: null },
      () => { parado.historico = null; desenharTudo(); });
  }

  function desenharTudo() {
    if (!tela.estado) {
      desenharTopo();
      return;
    }
    if (dedoNaTela()) {
      desenhoPendente = true;
      return;
    }
    desenharTopo();
    // First: what the timeline loaded decides whether the flag's buttons are on.
    ganchos.desenharLinha();
    desenharLegenda(tela.estado);
    desenharBarra(pagina.barra, tela.estado, agoraServidorMs(), horarioOficialMs());
    pagina.faixaEventoTerminado?.classList.toggle('oculto', !tela.estado.evento_finalizado);
    // Permanent while the prova accepts simulated entries.
    pagina.faixaSimulacao?.classList.toggle('oculto', !tela.estado.simulacao);
    // Permanent while the test preset is applied: the time settings are a rehearsal's.
    pagina.faixaPredefinicao?.classList.toggle('oculto', !tela.estado.predefinicao_de_teste);
    // The fast count and the full count disagreed, and the full one won.
    const reconciliacao = avisoDeReconciliacao(tela.estado.correcoes_da_reconciliacao, agoraServidorMs());
    if (pagina.avisoReconciliacao) {
      pagina.avisoReconciliacao.textContent = reconciliacao ?? '';
      pagina.avisoReconciliacao.className = reconciliacao ? 'revisao-aviso erro' : 'revisao-aviso oculto';
    }
    // An ended event keeps its results: what differs from the count is only shown.
    const diferencas = avisoDeDiferencas(tela.estado.diferencas_nao_corrigidas);
    if (pagina.avisoDiferencas) {
      pagina.avisoDiferencas.textContent = diferencas ?? '';
      pagina.avisoDiferencas.className = diferencas ? 'revisao-aviso erro' : 'revisao-aviso oculto';
    }
    // Nearly all the cars late together, or a track change being learned.
    desenharAvisoDaPista(pagina, tela.estado.corrida);
    // Publishing off, points that look wrong: the bar has a short pill, this says it all.
    desenharAvisoDosResultados(pagina.avisoPontuacao, tela.estado);

    const chave = chaveDasListas();
    if (chave !== desenhado.listas) {
      desenharListas();
      desenhado.listas = chave;
    }
    // The history has its own key, of what it shows only (see
    // chaveDoHistorico): changing a filter redraws it and nothing else, and
    // a recalculation that changed no decision leaves it alone.
    desenharHistoricoSeMudou();
    // The source blocks have their own key: redrawing a form somebody is
    // typing in would erase what they typed, so that redraw waits, and it
    // must then happen as soon as the cursor leaves, not at the next change.
    if (chave !== desenhado.fontes && !estaDigitandoEm(pagina.fontes)) {
      desenharFontes(pagina.fontes, tela.estado, tela.ocupado || semDecisoes(), {
        excluirFonte: ganchos.acoes.excluirFonte, encerrarExclusao: ganchos.acoes.encerrarExclusao, desfazer: ganchos.acoes.desfazer,
      });
      desenhado.fontes = chave;
    }
    tela.detalheParado = deveEsperar();
    if (!tela.detalheParado && !estaDigitandoEm(pagina.detalhe) && chaveDoDetalhe() !== desenhado.detalhe) {
      desenharDetalhe();
    }
    tela.decidiu = false;
    desenharRodape();
  }

  return { desenharTudo, desenharDetalhe, desenharTopo, soltarListas, recomecar, dedo };
}
