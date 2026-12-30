// Tests for the sums of the car table: every number a car shows, for each
// counter, adds up to the car's official passes.
//
// Vocabulary: "passagens" are the official passes, the pass zero included
// (the first crossing, which completes no lap). A stretch is
// [first number, last number, time of the first, time of the last].
//
// Run with:  node --test baja-php/tests/js/

import test from 'node:test';
import assert from 'node:assert/strict';

import {
  alternarConta, avisoSemContador, contaDaFonte, frasePassagensEVoltas, linhasDaConta, textoDaConta,
} from '../../default/js/contagem/revisao-conta.js';

const LARGADA = 1_792_238_000_000;
const em = (horas, minutos, segundos) => LARGADA + ((horas * 60 + minutos) * 60 + segundos) * 1000;
const uma = (numero, ts) => [numero, numero, ts, ts];

// The example the page was designed with: 57 official passes, and every way
// a counter may have nothing for one of them.
const COMPLETA = {
  vistas: 52,
  perdidas: [uma(31, em(2, 14, 5)), uma(40, em(2, 51, 10))],
  fora_do_periodo: [uma(0, em(0, 0, 20))],
  so_revisor: [uma(35, em(2, 30, 0))],
  aguardando: [uma(56, em(3, 59, 0))],
};

test('the sum says every kind and gives the official passes', () => {
  assert.equal(textoDaConta(COMPLETA), '52 + 2 perdidas + 1 fora do período + 1 só do revisor + 1 aguardando envio = 57');
});

test('a counter who has them all reads just the number', () => {
  assert.equal(textoDaConta({ vistas: 57 }), '57');
});

test('only what is not zero is said, and one is said in the singular', () => {
  assert.equal(textoDaConta({ vistas: 56, perdidas: [uma(3, em(0, 9, 0))] }), '56 + 1 perdida = 57');
});

test('passes in a row are counted one by one', () => {
  // A phone offline for laps 10 to 29: one stretch, twenty passes.
  assert.equal(textoDaConta({ vistas: 10, aguardando: [[10, 29, em(1, 0, 0), em(2, 0, 0)]] }), '10 + 20 aguardando envio = 30');
});

test('entries in no official pass are said apart, outside the sum', () => {
  assert.equal(textoDaConta({ vistas: 57, nao_oficiais: [em(1, 0, 0)] }), '57 · 1 não oficial');
  assert.equal(textoDaConta({ vistas: 56, perdidas: [uma(3, 1)], nao_oficiais: [1, 2] }), '56 + 1 perdida = 57 · 2 não oficiais');
});

test('passes and laps are always both said', () => {
  assert.equal(frasePassagensEVoltas({ voltas: 56, passagens: 57 }), '57 passagens = 56 voltas + a passagem zero');
  assert.equal(frasePassagensEVoltas({ voltas: 1, passagens: 2 }), '2 passagens = 1 volta + a passagem zero');
  assert.equal(frasePassagensEVoltas({ voltas: 0, passagens: 1 }), '1 passagem = 0 voltas + a passagem zero');
  // Where the start itself is the pass zero, every pass is a lap.
  assert.equal(frasePassagensEVoltas({ voltas: 56, passagens: 56 }), '56 passagens = 56 voltas');
  assert.equal(frasePassagensEVoltas({ voltas: 0, passagens: 0 }), '0 passagens = 0 voltas');
});

test('the detail says which laps, and when', () => {
  const linhas = linhasDaConta({ ...COMPLETA, nao_oficiais: [em(1, 2, 5)] }, LARGADA);
  assert.deepEqual(linhas.map((linha) => `${linha.rotulo}: ${linha.texto}`), [
    '2 perdidas: volta 31 (2:14:05), volta 40 (2:51:10)',
    '1 fora do período: passagem zero (0:00:20)',
    '1 só do revisor: volta 35 (2:30:00)',
    '1 aguardando envio: volta 56 (3:59:00)',
    '1 não oficial: 1:02:05',
  ]);
  assert.ok(linhas.every((linha) => linha.explica.length > 0));
  assert.deepEqual(linhasDaConta({ vistas: 57 }, LARGADA), [], 'nothing is missing');
});

test('a stretch is said by its first and last lap', () => {
  const trecho = (de, ate) => linhasDaConta({ vistas: 0, fora_do_periodo: [[de, ate, em(0, 10, 0), em(0, 25, 0)]] }, LARGADA)[0];
  assert.equal(trecho(3, 8).rotulo, '6 fora do período');
  assert.equal(trecho(3, 8).texto, 'voltas 3 a 8 (0:10:00 a 0:25:00)');
  assert.equal(trecho(0, 4).texto, 'passagem zero à volta 4 (0:10:00 a 0:25:00)');
});

test('a pass no counter saw is a warning with its lap and time', () => {
  assert.equal(avisoSemContador({}, LARGADA), null);
  assert.equal(avisoSemContador({ passagens_sem_contador: [] }, LARGADA), null);
  assert.equal(avisoSemContador({ passagens_sem_contador: [{ numero_volta: 31, ts_ms: em(2, 14, 5) }] }, LARGADA),
    'Passagem que nenhum contador viu: adicionada pelo revisor (volta 31, 2:14:05)');
  assert.equal(avisoSemContador({
    passagens_sem_contador: [{ numero_volta: 0, ts_ms: em(0, 0, 20) }, { numero_volta: 2, ts_ms: em(0, 9, 0) }],
  }, LARGADA), '2 passagens que nenhum contador viu: adicionadas pelo revisor (passagem zero, 0:00:20; volta 2, 0:09:00)');
});

test('a click opens a cell, another moves to it, the same one closes it', () => {
  const aberta = alternarConta(null, 12, 2);
  assert.deepEqual(aberta, { carro: 12, fonteId: 2 });
  assert.deepEqual(alternarConta(aberta, 12, 3), { carro: 12, fonteId: 3 });
  assert.equal(alternarConta(aberta, 12, 2), null);
});

test('a source with no account for the car has none', () => {
  assert.equal(contaDaFonte({}, 1), null);
  assert.deepEqual(contaDaFonte({ conta_por_fonte: { 1: { vistas: 3 } } }, 1), { vistas: 3 });
});
