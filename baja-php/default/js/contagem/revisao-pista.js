// Review screen: what it says about the track. Two notices, from what the
// server sends in `corrida.pista` with every answer:
//
//   - nearly all the cars became late together and nobody said why yet:
//     "A pista mudou?", with the two answers beside it;
//   - race control recorded a track change and the new pace is still being
//     learned: a line that says why nobody shows as late.
//
// On a phone both are also in the one line of notices, and the answers are
// behind it (recadoDaPista).
//
// The first two functions are pure and tested with `node --test`.

import { relogio } from './revisao-formato.js';

// {texto, perguntar, desdeMs} or null when there is nothing to say.
export function avisoDaPista(corrida) {
  const pista = corrida?.pista ?? {};
  const atrasoDesdeMs = pista.atraso_em_massa_desde_ms ?? null;
  if (atrasoDesdeMs !== null) {
    return { texto: 'Quase todos os carros atrasaram juntos. A pista mudou?', perguntar: true, desdeMs: atrasoDesdeMs };
  }
  const aprendendoDesdeMs = pista.aprendendo_desde_ms ?? null;
  if (aprendendoDesdeMs !== null) {
    const quando = relogio(aprendendoDesdeMs - (corrida.largada_ms ?? aprendendoDesdeMs));
    return {
      texto: `Pista mudou em ${quando}: aprendendo o ritmo novo. Só aparece como atrasado quem já estava.`,
      perguntar: false,
      desdeMs: aprendendoDesdeMs,
    };
  }
  return null;
}

// The same for the phone's line of notices (escolherRecado): the question
// and the other notice apart, because the question is urgent and the other
// is not. The one that does not apply has no text.
export function recadoDaPista(corrida) {
  const aviso = avisoDaPista(corrida);
  const classe = 'informacao';
  return {
    pergunta: { texto: aviso?.perguntar ? `${aviso.texto} Toque para responder.` : null, classe },
    aprendendo: { texto: aviso && !aviso.perguntar ? aviso.texto : null, classe },
  };
}

// Shows the notice. The answers are forms already in the page
// (contagem_revisao.php); only the moment proposed for the track change is
// filled in here. Nothing is replaced, so a poll that arrives while a finger
// is on a button cannot swallow the tap.
export function desenharAvisoDaPista(pagina, corrida) {
  if (!pagina.avisoPista) {
    return;
  }
  const aviso = avisoDaPista(corrida);
  pagina.avisoPista.classList.toggle('oculto', aviso === null);
  if (aviso === null) {
    return;
  }
  if (pagina.avisoPistaTexto.textContent !== aviso.texto) {
    pagina.avisoPistaTexto.textContent = aviso.texto;
  }
  pagina.avisoPistaRespostas.classList.toggle('oculto', !aviso.perguntar);
  const instante = pagina.avisoPistaRespostas.querySelector('input[name="pista_instante_ms"]');
  if (instante && aviso.perguntar) {
    instante.value = String(aviso.desdeMs);
  }
}
