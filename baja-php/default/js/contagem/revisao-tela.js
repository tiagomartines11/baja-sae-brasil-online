// The review screen's own state and the elements it draws into. Shared by
// revisao.js (polling and drawing) and revisao-acoes.js (decisions).

import { guardarOrdem, lerOrdem, proximaOrdem } from './revisao-carros.js';
import { FILTROS_VAZIOS } from './revisao-historico.js';
import { criarRelogioOficial } from './revisao-relogio.js';

// Some privacy settings make the mere mention of localStorage throw. Null
// then: what is remembered (the car table's order, the history's filters)
// lasts until the page is reloaded.
export function armazenamentoLocal() {
  try {
    return window.localStorage;
  } catch (bloqueado) {
    return null;
  }
}

export const pagina = {
  prova: document.body.dataset.prova,
  csrf: document.body.dataset.csrf,
  usuario: document.body.dataset.usuario,
  barra: document.getElementById('barra-estado'),
  faixaSimulacao: document.getElementById('faixa-simulacao'),
  faixaEventoTerminado: document.getElementById('faixa-evento-terminado'),
  faixaPredefinicao: document.getElementById('faixa-predefinicao'),
  avisoReconciliacao: document.getElementById('aviso-reconciliacao'),
  avisoDiferencas: document.getElementById('aviso-diferencas'),
  avisoPista: document.getElementById('aviso-pista'),
  avisoPistaTexto: document.getElementById('aviso-pista-texto'),
  avisoPistaRespostas: document.getElementById('aviso-pista-respostas'),
  avisoPontuacao: document.getElementById('aviso-pontuacao'),
  avisoConexao: document.getElementById('aviso-conexao'),
  avisoMensagem: document.getElementById('aviso-mensagem'),
  detalhe: document.getElementById('painel-detalhe'),
  zonas: document.querySelector('.revisao-zonas'),
  abas: document.getElementById('abas'),
  contagemAba: document.getElementById('contagem-aba'),
  // Only a phone shows these; see ehCelular() below.
  celular: {
    tira: document.getElementById('tira'),
    recado: document.getElementById('recado'),
    situacao: document.getElementById('situacao'),
    filaParada: document.getElementById('fila-parada'),
    carrosParados: document.getElementById('carros-parados'),
    historicoParado: document.getElementById('historico-parado'),
    rodapeLinha: document.getElementById('rodape-linha'),
    barraDecisao: document.getElementById('barra-decisao'),
    dica: document.getElementById('dica'),
  },
  fila: {
    abertos: document.getElementById('fila-abertos'),
    resolvidos: document.getElementById('fila-resolvidos'),
    contagemAbertos: document.getElementById('contagem-alertas'),
    contagemResolvidos: document.getElementById('contagem-resolvidos'),
  },
  legenda: {
    detalhes: document.getElementById('linha-legenda'),
    itens: document.getElementById('legenda-itens'),
    explicacao: document.getElementById('legenda-explicacao'),
  },
  carros: document.getElementById('tabela-carros'),
  fontes: document.getElementById('estatisticas-fontes'),
  historico: {
    formulario: document.getElementById('historico-filtros'),
    resumo: document.getElementById('historico-resumo'),
    tabela: document.getElementById('tabela-historico'),
    aviso: document.getElementById('historico-aviso'),
  },
};

export const tela = {
  estado: null,            // last full state from the server, with later "inalterado" answers folded in
  falhas: 0,               // polls failed in a row
  sessaoExpirada: false,
  contaAberta: null,       // {carro, fonteId}: the counter's cell of the car table that is open
  selecao: null,           // {tipo: 'alerta', id} or {tipo: 'carro', numero}
  janela: null,            // timeline loaded for the selection
  janelaVersao: null,      // state version the timeline was loaded at
  janelaAssinatura: null,  // signature the selected flag had when it was loaded
  erroDaJanela: false,
  entradaSelecionadaId: null,
  modoManual: false,
  trocandoAtribuicao: null, // the "??" whose engine-given car is being changed ("Não é o carro 7…")
  alertaSumiu: false,      // the flag that was open was resolved by somebody else; said until something else is opened
  detalheParado: false,    // phone: the open flag changed; its buttons wait for "Atualizar"
  decidiu: false,          // this reviewer's own decision was just stored: show what it changed
  mensagem: null,          // {texto, classe} of mostrarMensagem()
  motivo: '',              // optional reason typed for the next decision in the detail panel
  // The history's filters (see revisao-historico.js); revisao.js fills them
  // with the ones this browser remembers for the prova.
  filtrosDoHistorico: { ...FILTROS_VAZIOS },
  ocupado: false,          // a decision is on its way; buttons are disabled
  // order of the car table, {coluna, direcao} or null for the standings;
  // remembered on this computer (revisao-carros.js)
  ordemDosCarros: lerOrdem(armazenamentoLocal(), pagina.prova),
};

// A click on a header of the car table: the next order, remembered.
export function escolherOrdemDosCarros(coluna) {
  tela.ordemDosCarros = proximaOrdem(tela.ordemDosCarros, coluna);
  guardarOrdem(armazenamentoLocal(), pagina.prova, tela.ordemDosCarros);
}

// The official clock: the server's time, carried by this computer's
// monotonic clock. The system clock (Date.now()) is never used to tell the
// time here; see revisao-relogio.js.
export const relogioOficial = criarRelogioOficial();

// Null while the clock has no anchor (before the first answer, or after
// the monotonic clock stalled).
export const horarioOficialMs = () => relogioOficial.agora(performance.now());

// "Now" for everything that needs a number: the official clock, or, in the
// moments it has no anchor, the time the server stated in its last answer.
export const agoraServidorMs = () => horarioOficialMs() ?? tela.estado?.servidor_agora_ms ?? null;

// Decisions are online-only: while this is true every decision button is off.
export const semConexao = () => tela.falhas > 0 || tela.sessaoExpirada;

// In an ended event the server stores no decision. (An older server does not say.)
export const eventoTerminou = () => tela.estado?.evento_finalizado === true;

// While this is true every decision button is off, for either reason.
export const semDecisoes = () => semConexao() || eventoTerminou();

// A narrow window gets the phone's page: the same width as in the style sheet.
const largura = window.matchMedia('(max-width: 900px)');
export const ehCelular = () => largura.matches;
export const aoMudarDeLargura = (funcao) => largura.addEventListener('change', funcao);

let aoMudarMensagem = () => {};
export function avisarDeMensagem(funcao) {
  aoMudarMensagem = funcao;
}

// The one-line message under the status bar. `classe`: informacao | sucesso | erro.
export function mostrarMensagem(texto, classe = 'informacao') {
  tela.mensagem = texto ? { texto, classe } : null;
  aoMudarMensagem();
  pagina.avisoMensagem.textContent = texto ?? '';
  pagina.avisoMensagem.className = texto ? `revisao-aviso ${classe}` : 'revisao-aviso oculto';
}

// How far down each tab was scrolled: they share one scrolling box.
const rolagens = {};

// On a phone the three zones are tabs; on a PC all three are visible and
// this only moves the highlight. `doTopo`: show the tab from its beginning.
export function mostrarAba(nome, { doTopo = false } = {}) {
  rolagens[pagina.zonas.dataset.abaAtiva] = pagina.zonas.scrollTop;
  pagina.zonas.dataset.abaAtiva = nome;
  document.body.dataset.aba = nome;
  pagina.zonas.scrollTop = doTopo ? 0 : rolagens[nome] ?? 0;
  for (const botao of pagina.abas.querySelectorAll('button')) {
    botao.classList.toggle('ativa', botao.dataset.aba === nome);
  }
}
