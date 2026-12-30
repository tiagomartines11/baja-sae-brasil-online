// Tests for the review page on a phone: what it says in little room, and
// what keeps its place while the race goes on.
//
// The page is redrawn every few seconds during a race. A reviewer who is
// about to press a flag must not press the one that just took its place, so
// on a phone the lists keep their order until the reviewer asks for the new
// one. Where things are on the screen is tested in a real browser
// (baja-web/tests/browser/revisao.spec.ts); here, the rules behind it.
//
// Run with:  node --test baja-php/tests/js/

import test from 'node:test';
import assert from 'node:assert/strict';

import {
  acompanharFila, conteudoDoDetalhe, detalheMudou, fraseDaFila, manterOrdem, novaFila,
} from '../../default/js/contagem/revisao-parada.js';
import { escolherRecado, recadoDeDiferencas, recadoDeEventoTerminado, resumoDaTira } from '../../default/js/contagem/revisao-tira.js';

const AGORA = 1_792_250_000_000;

// ---- the flag queue ------------------------------------------------------------

// `prioridade` is the best standings position among the flag's cars: the queue shows 1 first.
const alerta = (id, prioridade, outros = {}) => ({ id, prioridade, ts_ms: AGORA, carros: [prioridade], assinatura: `a-${id}`, ...outros });
const estadoCom = (abertos, resolvidos = []) => ({ alertas_abertos: abertos, alertas_resolvidos: resolvidos });
const ids = (fila) => fila.itens.map((item) => item.alerta.id);

test('a new flag about the leader waits: the flags on screen keep their places', () => {
  const antes = acompanharFila(null, estadoCom([alerta('b', 2), alerta('c', 3)]));
  assert.deepEqual(ids(antes), ['b', 'c']);
  assert.equal(antes.mudou, false);

  const depois = acompanharFila(antes.mostrada, estadoCom([alerta('b', 2), alerta('c', 3), alerta('a', 1)]));
  assert.deepEqual(ids(depois), ['b', 'c'], 'on a computer "a" would now be first');
  assert.equal(depois.novos, 1);
  assert.deepEqual(fraseDaFila(depois), { texto: '1 alerta novo', botao: 'Mostrar' });
});

test('a flag that goes away stays in its place, marked, as it was last seen', () => {
  const antes = acompanharFila(null, estadoCom([alerta('a', 1), alerta('b', 2), alerta('c', 3)]));
  const depois = acompanharFila(antes.mostrada, estadoCom([alerta('a', 1), alerta('c', 3)]));
  assert.deepEqual(ids(depois), ['a', 'b', 'c']);
  assert.deepEqual(depois.itens.map((item) => item.resolvido), [false, true, false]);
  assert.equal(depois.itens[1].podeAbrir, false, 'nothing is left to open');
  assert.equal(depois.novos, 0);
  assert.deepEqual(fraseDaFila(depois), { texto: 'A lista mudou', botao: 'Atualizar' });

  // Three polls later it is still there.
  const maisTarde = acompanharFila(depois.mostrada, estadoCom([alerta('a', 1), alerta('c', 3)]));
  assert.deepEqual(ids(maisTarde), ['a', 'b', 'c']);
});

test('a flag the system resolved by itself can still be opened from its place', () => {
  const antes = acompanharFila(null, estadoCom([alerta('a', 1), alerta('b', 2)]));
  const depois = acompanharFila(antes.mostrada, estadoCom([alerta('b', 2)], [alerta('a', 1, { auto_resolvido: true })]));
  assert.deepEqual(depois.itens.map(({ resolvido, podeAbrir }) => [resolvido, podeAbrir]), [[true, true], [false, true]]);
});

test('in its place, a flag shows what is known about it now', () => {
  const antes = acompanharFila(null, estadoCom([alerta('a', 1), alerta('b', 2)]));
  // Car 2 took the lead: "b" would now be first.
  const depois = acompanharFila(antes.mostrada, estadoCom([alerta('a', 2), alerta('b', 1, { olhando: ['Ana'] })]));
  assert.deepEqual(ids(depois), ['a', 'b']);
  assert.deepEqual(depois.itens[1].alerta.olhando, ['Ana']);
  assert.equal(depois.mudou, true, 'the order alone is a reason to offer the new list');
});

test('asked for, the list is the one a computer shows; with nothing on it, new flags just appear', () => {
  const estado = estadoCom([alerta('c', 3), alerta('a', 1)]);
  assert.deepEqual(novaFila(estado).abertos.map((um) => um.id), ['a', 'c']);

  const vazia = acompanharFila(null, estadoCom([]));
  assert.deepEqual(fraseDaFila(vazia), { texto: 'A lista está em dia.', botao: null });
  assert.deepEqual(ids(acompanharFila(vazia.mostrada, estado)), ['a', 'c'], 'no finger was on an empty list');
});

// ---- the car table -------------------------------------------------------------

test('the rows keep their order, with the new numbers, and a new car goes last', () => {
  const linhas = [{ carro: 9, voltas: 1 }, { carro: 5, voltas: 12 }, { carro: 7, voltas: 11 }, { carro: 8, voltas: 1 }];
  const { carros, mudaram } = manterOrdem(linhas, [7, 5]);
  assert.deepEqual(carros.map((carro) => carro.carro), [7, 5, 9, 8]);
  assert.equal(carros[1].voltas, 12);
  assert.equal(mudaram, true);
});

test('when nobody changed places there is nothing to offer', () => {
  const linhas = [{ carro: 5 }, { carro: 7 }];
  assert.equal(manterOrdem(linhas, [5, 7]).mudaram, false);
  assert.deepEqual(manterOrdem(linhas, null), { carros: linhas, mudaram: false });
  assert.deepEqual(manterOrdem(linhas, [5, 6, 7]).carros, linhas, 'a car that left the table leaves no hole');
});

// ---- the open flag -------------------------------------------------------------

test('the buttons of the open flag wait when the flag changes, and only then', () => {
  const aberto = conteudoDoDetalhe({ alerta: alerta('a', 1) });
  const mudou = (outro) => detalheMudou(aberto, conteudoDoDetalhe({ alerta: outro }));

  assert.equal(mudou(alerta('a', 1)), false);
  assert.equal(mudou(alerta('a', 1, { olhando: ['Ana'] })), false, 'somebody else looking changes no button');
  assert.equal(mudou(alerta('a', 4)), false, 'nor does the car losing places');
  assert.equal(mudou(alerta('a', 1, { assinatura: 'another entry' })), true);
  assert.equal(mudou(alerta('a', 1, { efeito_de_confirmar: 'mais_uma_passagem' })), true, 'the button would now add a lap');
  assert.equal(mudou(alerta('a', 1, { auto_resolvido: true })), true);
  assert.equal(mudou(null), true, 'the flag is gone');
});

test('an open car goes on with its race; it only waits when it leaves the classification', () => {
  const aberto = conteudoDoDetalhe({ carro: { carro: 7, voltas: 10, classificado: true } });
  assert.equal(detalheMudou(aberto, conteudoDoDetalhe({ carro: { carro: 7, voltas: 11, classificado: true } })), false);
  assert.equal(detalheMudou(aberto, conteudoDoDetalhe({ carro: { carro: 7, voltas: 11, classificado: false } })), true);
});

test('a picked entry whose timeline is loading again has not changed: nothing is known yet', () => {
  const aberta = conteudoDoDetalhe({ entrada: { id: 1, anulada: false } });
  assert.equal(detalheMudou(aberta, conteudoDoDetalhe({ entrada: null, entradaConhecida: false })), false);
  assert.equal(detalheMudou(aberta, conteudoDoDetalhe({ entrada: { id: 1, anulada: true } })), true);
});

// ---- the strip and the notice ----------------------------------------------------

const fonte = (nome, stats = {}) => ({
  id: nome, nome, ativa: true, tipo: 'manual', papel: 'votante',
  stats: { visto_em_ms: AGORA - 1000, sincronizado_ate_ms: AGORA - 1000, offline: false, nada_a_esperar: false, entradas: 50, ...stats },
});
const corrida = { estado: 'correndo', largada_ms: AGORA - 3_600_000 };
const resumo = (outros) => resumoDaTira({ corrida, fontes: [fonte('Contagem 1')], calculado_em_ms: AGORA - 1000, ...outros }, AGORA);

test('the strip says that all is well, or which source is not', () => {
  assert.deepEqual(resumo(), { relogio: '1:00:00', estado: 'Em andamento', detalhe: 'fontes em ordem', problema: false });

  const offline = fonte('Contagem 2', { offline: true, visto_em_ms: AGORA - 90_000 });
  assert.equal(resumo({ fontes: [fonte('Contagem 1'), offline] }).detalhe, 'Contagem 2: offline');
  assert.equal(resumo({ fontes: [fonte('Contagem 1'), offline] }).problema, true);

  const atrasada = fonte('Contagem 3', { sincronizado_ate_ms: AGORA - 40_000 });
  assert.equal(resumo({ fontes: [atrasada] }).detalhe, 'Contagem 3: atrasada', 'its chip reads "ao vivo", which would sound fine here');
  assert.equal(resumo({ fontes: [offline, atrasada] }).detalhe, '2 fontes com problema');
});

test('a source whose shift ended is only missed while the race runs', () => {
  const encerrada = fonte('Contagem 1', { nada_a_esperar: true });
  assert.equal(resumo({ fontes: [encerrada] }).problema, true);
  assert.equal(resumo({ fontes: [encerrada], corrida: { ...corrida, estado: 'encerrada', encerramento_ms: AGORA } }).problema, false);
});

test('without the official time the strip shows dashes, not this phone\'s clock', () => {
  assert.equal(resumoDaTira({ corrida, fontes: [] }, AGORA, null).relogio, '-:--:--');
});

test('of several notices the first is shown, with how many more there are', () => {
  assert.equal(escolherRecado([{ texto: null }, { texto: undefined }, { texto: '' }]), null);
  assert.deepEqual(escolherRecado([{ texto: '', classe: 'erro' }, { texto: 'Sem conexão', classe: 'erro' }, { texto: 'x' }, { texto: 'y' }]),
    { texto: 'Sem conexão', classe: 'erro', outros: 2 });
});

test('in an ended event the notice says what was not corrected and why nothing can be decided, in two lines', () => {
  const diferenca = { carro: 7, campo: 'BEST', publicado: 99, calculado: 170 };
  assert.match(recadoDeDiferencas([diferenca]), /^Evento terminado, com 1 valor publicado diferente da contagem\. Ele não foi corrigido\.$/);
  assert.match(recadoDeDiferencas([diferenca, diferenca]), /2 valores publicados diferentes da contagem\. Eles não foram corrigidos/);
  assert.equal(recadoDeDiferencas([]), null);
  assert.equal(recadoDeDiferencas(undefined), null, 'an older server does not send it');
  assert.match(recadoDeEventoTerminado({ evento_finalizado: true }), /só pode ser consultada/);
  assert.equal(recadoDeEventoTerminado({ evento_finalizado: false }), null);
  assert.equal(recadoDeEventoTerminado({}), null, 'an older server does not send it');
  assert.equal(recadoDeEventoTerminado(null), null, 'before the first answer');
});
