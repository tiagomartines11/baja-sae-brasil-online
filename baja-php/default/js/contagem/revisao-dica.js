// Tooltips by touch. The computer's page explains much in tooltips (the
// `title` of an element), which a finger cannot open. On a phone a tap on
// such an element shows the same text at the bottom of the screen.

import { el, substituir } from './revisao-dom.js';

// What a tap on `alvo` explains, or null when the tap is for something else:
//   {texto, carro}: `carro` is set in the car table, where a tap otherwise
//   opens the car of the row
export function dicaDoToque(alvo) {
  const comDica = alvo.closest('[title]:not([title=""])');
  if (!comDica) {
    return null;
  }
  // A button does what it says. The headers of the table sort AND explain.
  const controle = alvo.closest('button, a, input, select, summary, label');
  if (controle && !controle.matches('.ordenar')) {
    return null;
  }
  const linha = alvo.closest('.carros tbody tr');
  // The team's name is the widest part of the row, and the obvious one to press.
  if (linha && comDica.matches('.equipe')) {
    return null;
  }
  return { texto: comDica.title, carro: linha ? Number(linha.dataset.carro) : null };
}

// `ehCelular()` says whether to act at all; `abrirCarro(numero)` opens a car.
export function ligarDicas(caixa, { ehCelular, abrirCarro }) {
  const fechar = () => { caixa.hidden = true; };

  // Before the page's own handlers: an explanation takes the place of
  // opening the row's car.
  document.addEventListener('click', (evento) => {
    if (!ehCelular() || caixa.contains(evento.target) || !(evento.target instanceof Element)) {
      return;
    }
    const dica = dicaDoToque(evento.target);
    if (dica === null) {
      fechar();
      return;
    }
    if (dica.carro !== null) {
      evento.stopPropagation();
    }
    substituir(caixa,
      el('p', {}, dica.texto),
      el('div', { class: 'botoes' },
        dica.carro === null ? null : el('button', { type: 'button', onclick: () => { fechar(); abrirCarro(dica.carro); } }, `Abrir o carro ${dica.carro}`),
        el('button', { type: 'button', onclick: fechar }, 'Fechar')));
    caixa.hidden = false;
  }, true);
}
