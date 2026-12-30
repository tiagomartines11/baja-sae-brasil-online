// The two lines at the top of the review screen on a phone: the strip (the
// race's clock, and whether all is well) and the line under it (the most
// important notice). Both have a fixed height and are always there. A tap on
// either opens everything they leave out: the status bar and the notices of
// the computer's page.

import { descreverCalculo, descreverChip } from './revisao-barra.js';
import { exclusoesAbertas } from './revisao-decisoes.js';
import { el, substituir } from './revisao-dom.js';
import { relogio, relogioDaCorrida } from './revisao-formato.js';

// ---- what they say (pure, tested) ---------------------------------------------------

// Shorter than NOMES_DE_ESTADO: they share the line with the clock.
const ESTADOS_CURTOS = {
  aguardando: 'Aguardando',
  correndo: 'Em andamento',
  bandeira_vermelha: 'Bandeira vermelha',
  encerrada: 'Encerrada',
};

// The looks of a source's chip (see estadoDaFonte) that ask for a person.
// Without an open device a source is only missed while the race runs.
function fonteComProblema(classe, corridaAberta) {
  const classes = classe.split(' ');
  return ['offline', 'silenciosa', 'atrasada', 'excluida'].some((ruim) => classes.includes(ruim))
    || (corridaAberta && classes.includes('sem-dispositivo'));
}

// {relogio, estado, detalhe, problema}: `detalhe` is the small second line,
// `problema` whether it is something wrong.
export function resumoDaTira(estado, agoraServidorMs, oficialMs = agoraServidorMs) {
  const { corrida } = estado;
  const resumo = {
    relogio: oficialMs === null || oficialMs === undefined ? '-:--:--' : relogio(relogioDaCorrida(corrida, agoraServidorMs)),
    estado: ESTADOS_CURTOS[corrida.estado] ?? corrida.estado,
  };
  const calculo = descreverCalculo(estado, agoraServidorMs);
  if (calculo?.classe.includes('atrasado')) {
    return { ...resumo, detalhe: `${calculo.rotulo} ${calculo.idade}`, problema: true };
  }
  const excluidas = new Set(exclusoesAbertas(estado).map((decisao) => decisao.fonte_id));
  const corridaAberta = ['correndo', 'bandeira_vermelha'].includes(corrida.estado);
  const ruins = (estado.fontes ?? []).map((fonte) => descreverChip(fonte, estado, agoraServidorMs, excluidas))
    .filter((chip) => fonteComProblema(chip.classe, corridaAberta));
  if (ruins.length === 0) {
    return { ...resumo, detalhe: 'fontes em ordem', problema: false };
  }
  const [chip] = ruins;
  // A late source reads "ao vivo" on its chip; what matters is that it is late.
  const oQue = chip.classe.includes('atrasada') ? 'atrasada' : chip.texto;
  return { ...resumo, detalhe: ruins.length === 1 ? `${chip.nome}: ${oQue}` : `${ruins.length} fontes com problema`, problema: true };
}

// avisoDeDiferencas() in the two lines a phone has. Null when there is none.
export function recadoDeDiferencas(diferencas) {
  const quantas = (diferencas ?? []).length;
  if (quantas === 0) {
    return null;
  }
  return quantas === 1
    ? 'Evento terminado, com 1 valor publicado diferente da contagem. Ele não foi corrigido.'
    : `Evento terminado, com ${quantas} valores publicados diferentes da contagem. Eles não foram corrigidos.`;
}

// Why the decision buttons are off. Null while the event is on.
export function recadoDeEventoTerminado(estado) {
  return estado?.evento_finalizado ? 'Este evento terminou: a contagem só pode ser consultada.' : null;
}

// The one notice to show, and how many more there are.
//   avisos: [{texto, classe}], the most important first; empty texts are skipped
export function escolherRecado(avisos) {
  const presentes = avisos.filter((aviso) => aviso.texto);
  return presentes.length === 0 ? null : { ...presentes[0], outros: presentes.length - 1 };
}

// ---- drawing ------------------------------------------------------------------------

// Every second. Only what changed is touched: the strip is a button, and one
// whose content is replaced under a finger may lose the tap.
export function desenharTira(tira, resumo, { simulacao, predefinicao }) {
  const chave = JSON.stringify([resumo.estado, resumo.detalhe, resumo.problema, simulacao, predefinicao]);
  if (tira.dataset.chave !== chave) {
    tira.dataset.chave = chave;
    // As loud as the banners of the computer's page, which are behind the ⓘ here.
    tira.classList.toggle('simulacao', Boolean(simulacao));
    tira.classList.toggle('predefinicao', Boolean(predefinicao) && !simulacao);
    const ensaio = simulacao ? 'SIMULAÇÃO' : predefinicao ? 'TESTE' : null;
    substituir(tira.querySelector('#tira-texto'),
      el('span', { class: 'tira-corrida' }, el('strong', { class: 'tira-relogio' }), ` ${resumo.estado}`),
      ensaio === null ? null : el('strong', { class: 'tira-ensaio' }, ensaio),
      el('span', { class: resumo.problema ? 'tira-detalhe com-problema' : 'tira-detalhe' }, resumo.detalhe));
  }
  tira.querySelector('.tira-relogio').textContent = resumo.relogio;
}

export function desenharRecado(container, recado, aoAbrir) {
  const chave = JSON.stringify(recado);
  if (container.dataset.chave === chave) {
    return;
  }
  container.dataset.chave = chave;
  container.className = `revisao-recado ${recado?.classe ?? 'sem-recado'}`;
  substituir(container, recado === null
    ? 'Nenhum aviso.'
    : el('button', { type: 'button', onclick: aoAbrir },
      el('span', { class: 'recado-texto' }, recado.texto),
      recado.outros > 0 ? el('span', { class: 'recado-outros' }, `+${recado.outros}`) : null));
}
