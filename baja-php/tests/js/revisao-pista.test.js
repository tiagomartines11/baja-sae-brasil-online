// Tests for what the review screen says about the track (revisao-pista.js).
//
// BACKGROUND: every answer of the server carries `corrida.pista`, with two
// moments that are nearly always null:
//
//   atraso_em_massa_desde_ms   nearly all the cars became late together, and
//                              nobody has said yet whether the track changed
//   aprendendo_desde_ms        race control recorded a track change, and the
//                              new pace is not known yet
//
// Run with:  node --test baja-php/tests/js/

import test from 'node:test';
import assert from 'node:assert/strict';

import { avisoDaPista, desenharAvisoDaPista, recadoDaPista } from '../../default/js/contagem/revisao-pista.js';
import { aplicarResposta } from '../../default/js/contagem/revisao-conexao.js';

const LARGADA = 1760000000000;
const corridaCom = (pista) => ({ largada_ms: LARGADA, estado: 'correndo', pista });

// SITUATION: a normal moment; a race before its start; an older server that
// does not send `pista`; no race at all.
//
// EXPECTED: nothing to say.
test('a normal moment says nothing', () => {
  assert.equal(avisoDaPista(corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: null })), null);
  assert.equal(avisoDaPista({ largada_ms: null }), null);
  assert.equal(avisoDaPista(undefined), null);
});

// SITUATION: everybody became late together, since 20:00 of the race.
//
// EXPECTED: the question, and the moment its "yes" proposes.
test('nearly all the cars late together: the question', () => {
  const aviso = avisoDaPista(corridaCom({ atraso_em_massa_desde_ms: LARGADA + 1200000, aprendendo_desde_ms: null }));
  assert.deepEqual(aviso, {
    texto: 'Quase todos os carros atrasaram juntos. A pista mudou?', perguntar: true, desdeMs: LARGADA + 1200000,
  });
});

// SITUATION: the change was recorded at 20:00 of the race.
//
// EXPECTED: a line that says so and why nobody shows as late; no question.
test('a recorded change being learned: a line, no question', () => {
  const aviso = avisoDaPista(corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: LARGADA + 1200000 }));
  assert.match(aviso.texto, /^Pista mudou em 0?:?20:00: aprendendo o ritmo novo\./);
  assert.equal(aviso.perguntar, false);
});

// SITUATION: nothing new was typed, so the server answers "inalterado", but
// the question appeared (or went away) meanwhile.
//
// EXPECTED: the screen's state follows it.
test('the question arrives with an "inalterado" answer too', () => {
  const antes = { versao: 'a', corrida: corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: null }) };
  const depois = aplicarResposta(antes, { inalterado: true, versao: 'a', corrida: corridaCom({ atraso_em_massa_desde_ms: LARGADA, aprendendo_desde_ms: null }) });
  assert.equal(avisoDaPista(depois.corrida).perguntar, true);
});

// The few things the drawing needs of an element.
function elemento() {
  const classes = new Set(['oculto']);
  return {
    textContent: '',
    classList: { toggle: (nome, ligar) => { if (ligar) { classes.add(nome); } else { classes.delete(nome); } } },
    escondido: () => classes.has('oculto'),
  };
}

// SITUATION: the question appears, then the change is recorded, then the new
// pace is known.
//
// EXPECTED: shown with the buttons and the moment in the form; shown without
// the buttons; hidden.
test('the notice shows, changes and goes away', () => {
  const campo = { value: '' };
  const pagina = {
    avisoPista: elemento(),
    avisoPistaTexto: elemento(),
    avisoPistaRespostas: { ...elemento(), querySelector: () => campo },
  };
  desenharAvisoDaPista(pagina, corridaCom({ atraso_em_massa_desde_ms: LARGADA + 5000, aprendendo_desde_ms: null }));
  assert.equal(pagina.avisoPista.escondido(), false);
  assert.equal(pagina.avisoPistaRespostas.escondido(), false);
  assert.equal(campo.value, String(LARGADA + 5000));

  desenharAvisoDaPista(pagina, corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: LARGADA + 5000 }));
  assert.equal(pagina.avisoPista.escondido(), false);
  assert.equal(pagina.avisoPistaRespostas.escondido(), true);

  desenharAvisoDaPista(pagina, corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: null }));
  assert.equal(pagina.avisoPista.escondido(), true);
});

// SITUATION: the phone has one line for all the notices. The question must
// come before the ones that can stay there all day; the other notice, after
// them.
//
// EXPECTED: they come apart, only one of them with a text, and the question
// says that a tap answers it.
test('the phone gets the question and the other notice apart', () => {
  const perguntando = recadoDaPista(corridaCom({ atraso_em_massa_desde_ms: LARGADA + 1200000, aprendendo_desde_ms: null }));
  assert.equal(perguntando.pergunta.texto, 'Quase todos os carros atrasaram juntos. A pista mudou? Toque para responder.');
  assert.equal(perguntando.aprendendo.texto, null);

  const aprendendo = recadoDaPista(corridaCom({ atraso_em_massa_desde_ms: null, aprendendo_desde_ms: LARGADA + 1200000 }));
  assert.equal(aprendendo.pergunta.texto, null);
  assert.match(aprendendo.aprendendo.texto, /aprendendo o ritmo novo/);

  for (const nada of [recadoDaPista(undefined), recadoDaPista(corridaCom({}))]) {
    assert.deepEqual([nada.pergunta.texto, nada.aprendendo.texto], [null, null]);
  }
});
