// How the review screen keeps talking to the server: how long to wait
// between polls, which answer is the newest, and how to fold an answer into
// what the screen already has.
// Pure functions, tested with `node --test`.

import { juntarHistorico } from './revisao-historico.js';

export const INTERVALO_NORMAL_MS = 2000;
export const INTERVALO_MAXIMO_MS = 30000;

// Wait before the next poll. Every failure in a row doubles the wait, up to
// a ceiling: a server that is struggling must not be hit every 2 seconds by
// every open review screen, and a reviewer must not wait minutes to
// reconnect either.
//   0 failures -> 2 s, 1 -> 4 s, 2 -> 8 s, 3 -> 16 s, 4 or more -> 30 s
export function proximoAtrasoMs(falhasSeguidas) {
  const falhas = Math.max(0, Math.floor(falhasSeguidas));
  // Past a handful of failures the doubling is far over the ceiling anyway.
  const dobras = Math.min(falhas, 10);
  return Math.min(INTERVALO_MAXIMO_MS, INTERVALO_NORMAL_MS * 2 ** dobras);
}

// The "sem conexão" banner. Null while everything is fine.
export function avisoDeConexao(falhasSeguidas, sessaoExpirada = false) {
  if (sessaoExpirada) {
    return 'Sua sessão expirou. Recarregue a página e entre de novo.';
  }
  if (falhasSeguidas <= 0) {
    return null;
  }
  const segundos = Math.round(proximoAtrasoMs(falhasSeguidas) / 1000);
  return `Sem conexão. Os dados na tela podem estar desatualizados e não é possível decidir. Nova tentativa em ${segundos} s.`;
}

// Which version to send with the next poll. Null means "send me everything".
//
// The version is an opaque token: the server only ever checks whether it is
// the one it has. It carries no order. (It used to be a number, the screen
// dropped any state with a lower one, and when the server's counter started
// again from zero every open screen froze without a word.)
export function versaoParaPedir(estado) {
  return estado?.versao ?? null;
}

// What history to ask for with the next poll: {desde, epoca}, the newest
// decision the screen holds and the epoch it came with, so that a changed
// state brings only the decisions after it (merged by juntarHistorico in
// revisao-historico.js). Null asks for the whole history: there is none to
// continue, or it came from a server that does not send differences.
export function historicoParaPedir(estado) {
  const epoca = estado?.historico_epoca;
  const historico = estado?.historico ?? [];
  if (typeof epoca !== 'string' || epoca === '' || historico.length === 0) {
    return null;
  }
  return { desde: Math.max(...historico.map((decisao) => decisao.id)), epoca };
}

// What the next poll sends: {versao, historico} (versaoParaPedir,
// historicoParaPedir). `pedirTudo` sends neither, so that the answer is the
// whole state, history included, even when the version is the one the
// screen has.
export function pedidoDeEstado(estado, pedirTudo = false) {
  if (pedirTudo) {
    return { versao: null, historico: null };
  }
  return { versao: versaoParaPedir(estado), historico: historicoParaPedir(estado) };
}

// What to do with a poll answer that is not "inalterado": {estado, pedirTudo}.
// `estado` is the state to show, its history merged (juntarHistorico in
// revisao-historico.js). When the history difference does not fit the
// screen's copy (the prova was reset, rows are missing...), `estado` is
// null: the answer is dropped and `pedirTudo` says to ask at once for the
// whole state (see proximaConsultaEm).
export function estadoDaResposta(estadoAtual, resposta) {
  const estado = juntarHistorico(estadoAtual, resposta);
  return estado ? { estado, pedirTudo: false } : { estado: null, pedirTudo: true };
}

// When to poll next, and whether for the whole state: {atrasoMs, pedirTudo}.
// Right away and for everything after an answer that did not fit
// (estadoDaResposta); otherwise after proximoAtrasoMs. A whole answer always
// fits, so this cannot go round in circles.
export function proximaConsultaEm(pedirTudo, falhasSeguidas) {
  return pedirTudo ? { atrasoMs: 0, pedirTudo: true } : { atrasoMs: proximoAtrasoMs(falhasSeguidas), pedirTudo: false };
}

// Puts the answers in order, since the versions cannot.
//
// A poll gets a number when it is SENT. The answer to a decision gets its
// number when it ARRIVES, because the server worked that state out after
// the decision: it is newer than the answer to any poll still on its way.
// An answer is applied only if its number is higher than the highest one
// already applied, so a slow poll that left before a decision was answered
// cannot put the screen back to before it.
//
//   const ordem = criarOrdemDePedidos();
//   const numero = ordem.novo();
//   if (ordem.aceitar(numero)) { ... apply the answer ... }
export function criarOrdemDePedidos() {
  let ultimoEnviado = 0;
  let ultimoAplicado = 0;
  return {
    novo() {
      ultimoEnviado += 1;
      return ultimoEnviado;
    },
    aceitar(numero) {
      if (numero <= ultimoAplicado) {
        return false;
      }
      ultimoAplicado = numero;
      return true;
    },
  };
}

// What an "inalterado" answer carries under the same name as the full state.
const CHAVES_AO_VIVO = [
  'servidor_agora_ms', 'calculado_em_ms', 'mudancas_pendentes', 'corrida', 'dispositivos', 'revisores', 'publicado_em_ms', 'pontuacao',
  'publicacao_desligada', 'simulacao', 'predefinicao_de_teste', 'correcoes_da_reconciliacao',
  'diferencas_nao_corrigidas', 'evento_finalizado',
];

function comQuemEstaOlhando(alertas, olhando) {
  return alertas.map((alerta) => ({ ...alerta, olhando: olhando[alerta.id] ?? [] }));
}

// Folds a poll answer into the state the screen has.
//
// A full answer simply replaces the state. An "inalterado" answer means the
// last calculation is still the one on screen, but it carries what changes
// without a new calculation: the race clock, which car is late now, which
// phone went quiet, who is looking at which flag. Those parts are replaced
// and everything else is kept.
//
// `meuUsuario` is removed from the "olhando" lists.
export function aplicarResposta(estadoAtual, resposta, meuUsuario = null) {
  if (!resposta.inalterado) {
    return resposta;
  }
  if (!estadoAtual) {
    return estadoAtual;
  }
  const olhando = {};
  for (const [alertaId, usuarios] of Object.entries(resposta.olhando ?? {})) {
    const outros = usuarios.filter((usuario) => usuario !== meuUsuario);
    if (outros.length > 0) {
      olhando[alertaId] = outros;
    }
  }
  const status = resposta.status_dos_carros ?? null;
  const contato = resposta.contato_das_fontes ?? null;

  const novo = {
    ...estadoAtual,
    alertas_abertos: comQuemEstaOlhando(estadoAtual.alertas_abertos ?? [], olhando),
    alertas_resolvidos: comQuemEstaOlhando(estadoAtual.alertas_resolvidos ?? [], olhando),
  };
  if (status) {
    novo.carros = (estadoAtual.carros ?? []).map((carro) => ({
      ...carro,
      status: status[carro.carro]?.status ?? carro.status,
      status_desde_ms: status[carro.carro] ? status[carro.carro].status_desde_ms : carro.status_desde_ms,
    }));
  }
  if (contato) {
    novo.fontes = (estadoAtual.fontes ?? []).map((fonte) => (
      contato[fonte.id] && fonte.stats ? { ...fonte, stats: { ...fonte.stats, ...contato[fonte.id] } } : fonte
    ));
  }
  // The same keys the full state has; taken over only when the answer brings them.
  for (const chave of CHAVES_AO_VIVO) {
    if (resposta[chave] !== undefined) {
      novo[chave] = resposta[chave];
    }
  }
  return novo;
}

// Everything in a state that can change without a new version, as one
// string. The screen redraws its lists when this changes, and only then.
export function chaveAoVivo(estado) {
  if (!estado) {
    return '';
  }
  return JSON.stringify([
    (estado.carros ?? []).map((carro) => [carro.status, carro.status_desde_ms]),
    (estado.fontes ?? []).map((fonte) => fonte.stats?.offline ?? null),
    (estado.dispositivos ?? []).map((dispositivo) => [dispositivo.id, dispositivo.situacao]),
    [...(estado.alertas_abertos ?? []), ...(estado.alertas_resolvidos ?? [])].map((alerta) => alerta.olhando ?? []),
    estado.corrida?.estado ?? null,
    estado.publicacao_desligada ?? false,
    estado.simulacao ?? false,
    estado.predefinicao_de_teste ?? false,
    (estado.correcoes_da_reconciliacao ?? []).map((correcao) => [correcao.carro, correcao.campo, correcao.quando_ms]),
    estado.diferencas_nao_corrigidas ?? [],
    estado.evento_finalizado ?? false,
  ]);
}

// Everything the detail panel shows, as one string. The panel is rebuilt
// when this changes, and only then: rebuilding it resets the timeline's
// scroll position and can swallow a click that lands meanwhile.
//
// The state's version is deliberately NOT part of it. A new version arrives
// every few seconds during a race, nearly always about other cars. What the
// panel shows of a flag changes exactly when the flag's signature does (its
// entries, their groups, the decisions about them), and what it shows of a
// car is the car's own row.
//
//   visao: {selecao, alerta, carro, janelaCarregada, janelaAssinatura,
//           desatualizada, erroDaJanela, entradaSelecionadaId, modoManual,
//           ocupado, semConexao, largadaMs}
export function chaveDoDetalhe(visao) {
  const alerta = visao.alerta ?? null;
  const carro = visao.carro ?? null;
  return JSON.stringify([
    visao.selecao ?? null,
    alerta ? [alerta.assinatura, alerta.olhando ?? [], alerta.motivo, alerta.sugestao ?? null,
      alerta.efeito_de_confirmar ?? null, alerta.volta_resultante_ms ?? null, alerta.contagem_em_duvida ?? null,
      alerta.voltas_ao_marcar_saida ?? null, alerta.candidatos ?? null] : null,
    carro ? [carro.voltas, carro.passagens ?? null, carro.status ?? null, carro.ultima_volta_ms ?? null,
      carro.melhor_volta_ms ?? null, carro.classificado ?? null] : null,
    visao.janelaCarregada, visao.janelaAssinatura ?? null, visao.desatualizada, visao.erroDaJanela,
    visao.entradaSelecionadaId ?? null, visao.modoManual, visao.ocupado, visao.semConexao, visao.largadaMs ?? null,
    visao.trocandoId ?? null,
  ]);
}
