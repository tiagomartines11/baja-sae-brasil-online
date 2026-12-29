// What stays still on a phone while the race goes on.
//
// During a race the state changes every few seconds. On a computer the page
// simply shows the newest one. On a phone the finger covers what it is about
// to press: a list that reorders itself in that instant makes the reviewer
// open, or decide, something else. So on a phone a list keeps the order it
// had when it was opened, and says beside it, in a line that is always there,
// that there is something newer. The reviewer taps to see it.
//
// Pure functions, tested with `node --test`. What is being shown is kept by
// revisao-desenho.js.

import { ordenarFila } from './revisao-fila.js';

// ---- the flag queue ---------------------------------------------------------------

// The queue as it is now: what a phone shows from this moment on.
export function novaFila(estado) {
  return {
    abertos: ordenarFila(estado?.alertas_abertos ?? []),
    resolvidos: [...(estado?.alertas_resolvidos ?? [])],
  };
}

// The queue on screen, with what is new about each of its flags but every
// flag in its place.
//   mostrada: what novaFila() or this function gave before
// Returns {mostrada, itens, novos, mudou}:
//   itens   [{alerta, resolvido, podeAbrir}]; a flag that is no longer open
//           stays, marked, as it was last seen. It can still be opened when
//           the system resolved it by itself (it is in the other list)
//   novos   how many open flags are not on screen
//   mudou   whether a tap would change anything
export function acompanharFila(mostrada, estado) {
  // An empty list has nothing to hold in place.
  const base = mostrada && mostrada.abertos.length > 0 ? mostrada : novaFila(estado);
  const abertos = new Map((estado?.alertas_abertos ?? []).map((alerta) => [alerta.id, alerta]));
  const resolvidos = new Set((estado?.alertas_resolvidos ?? []).map((alerta) => alerta.id));

  const itens = base.abertos.map((antes) => {
    const agora = abertos.get(antes.id);
    return { alerta: agora ?? antes, resolvido: !agora, podeAbrir: Boolean(agora) || resolvidos.has(antes.id) };
  });
  const naTela = new Set(base.abertos.map((alerta) => alerta.id));
  const idsAgora = novaFila(estado).abertos.map((alerta) => alerta.id);
  return {
    mostrada: { abertos: itens.map((item) => item.alerta), resolvidos: base.resolvidos },
    itens,
    novos: idsAgora.filter((id) => !naTela.has(id)).length,
    mudou: idsAgora.join('\n') !== [...naTela].join('\n'),
  };
}

// What the line above the queue says, and what its button is called (null:
// nothing to press).
export function fraseDaFila({ novos, mudou }) {
  if (novos > 0) {
    return { texto: novos === 1 ? '1 alerta novo' : `${novos} alertas novos`, botao: 'Mostrar' };
  }
  return mudou ? { texto: 'A lista mudou', botao: 'Atualizar' } : { texto: 'A lista está em dia.', botao: null };
}

// ---- the car table ----------------------------------------------------------------

// The cars in the order the table already has. `emOrdem` is the order they
// would have now, `numeros` the car numbers on screen, top to bottom (null:
// nothing is on screen yet). A car that was not there goes to the end.
//   returns {carros, mudaram}: mudaram is whether the order would be another
export function manterOrdem(emOrdem, numeros) {
  if (numeros === null) {
    return { carros: emOrdem, mudaram: false };
  }
  const lugar = new Map(numeros.map((numero, indice) => [numero, indice]));
  const lugarDe = (carro) => lugar.get(carro.carro) ?? Infinity;
  // Two new cars are both at Infinity, whose difference is no number.
  const carros = [...emOrdem].sort((a, b) => (lugarDe(a) === lugarDe(b) ? 0 : lugarDe(a) - lugarDe(b)));
  return { carros, mudaram: carros.some((carro, indice) => carro !== emOrdem[indice]) };
}

// ---- the open flag, car or entry ----------------------------------------------------

// The part of the detail panel that decides which buttons it has and what
// they do. Left out on purpose: who else is looking, and the numbers of a
// car, which change with every pass and are drawn in a space of fixed size.
//   entrada:          the entry picked on the timeline, or null
//   entradaConhecida: false while the timeline that has it is loading
export function conteudoDoDetalhe({ alerta = null, carro = null, entrada = null, entradaConhecida = true }) {
  return {
    painel: JSON.stringify([
      alerta ? [alerta.id, alerta.assinatura ?? null, Boolean(alerta.auto_resolvido), alerta.motivo ?? null, alerta.sugestao ?? null,
        alerta.efeito_de_confirmar ?? null, alerta.volta_resultante_ms ?? null, alerta.contagem_em_duvida ?? null,
        alerta.voltas_ao_marcar_saida ?? null, alerta.candidatos ?? null] : null,
      carro ? [carro.carro, carro.classificado ?? null] : null,
    ]),
    entrada: entradaConhecida ? JSON.stringify(entrada) : null,
  };
}

// Is what the panel shows no longer true? Then its buttons are switched off
// until the reviewer asks for the new version.
export function detalheMudou(mostrado, agora) {
  return mostrado.painel !== agora.painel
    || (mostrado.entrada !== null && agora.entrada !== null && mostrado.entrada !== agora.entrada);
}
