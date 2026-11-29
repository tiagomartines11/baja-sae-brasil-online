// Runs the inline script of /requerimento against a pretend page, for
// requerimento_sem_certificados_test.php. Not a test on its own.
//
// A browser is not available to the PHP tests, and the script only needs a
// handful of things from the page: the radio buttons for the case, the event
// dropdown, the submit button, and the blocks it shows and hides. So this
// file builds exactly those as plain objects, runs the script with them,
// plays one scenario, and prints what the page would look like afterwards
// as JSON.
//
//   node script_requerimento.cjs <file with the script> '<scenario as JSON>'
//
// The scenario: {"caso": "ausente", "evento": "25BR", "mudarPara": "outro"}
//   caso       the case radio checked when the page loads ('' for none)
//   evento     the event selected when the page loads
//   mudarPara  optional: the event the person then picks (a "change")

'use strict';

const fs = require('node:fs');

const script   = fs.readFileSync(process.argv[2], 'utf8');
const cenario  = JSON.parse(process.argv[3]);

// The parts of the page the script touches.
const radios = ['incorreto', 'ausente', 'indevido'].map((valor) => ({
    name: 'caso', value: valor, checked: valor === cenario.caso,
}));
const evento = { id: 'evento', value: cenario.evento || '' };
const botao  = { type: 'submit', textContent: 'Enviar requerimento', disabled: false };
const blocos = {
    '[data-so-com-token]':            [{ hidden: false }],
    '[data-so-sem-token]':            [{ hidden: false }],
    '[data-so-evento-outro]':         [{ hidden: false }],
    '[data-aviso-sem-certificados]':  [{ hidden: true }],
};

const ouvintes = {};
const form = {
    parentNode: { querySelectorAll: (seletor) => blocos[seletor] || [] },
    querySelector(seletor) {
        if (seletor === 'input[name="caso"]:checked') { return radios.find((r) => r.checked) || null; }
        if (seletor === '#evento') { return evento; }
        if (seletor === 'button[type="submit"]') { return botao; }
        return null;
    },
    addEventListener(tipo, funcao) { ouvintes[tipo] = funcao; },
    checkValidity: () => true,
};
const document = { querySelector: (seletor) => (seletor === 'form[action="/requerimento"]' ? form : null) };
const window   = { addEventListener() {} };

// The script, as the page has it, with the pretend page in place of the real one.
new Function('document', 'window', script)(document, window);

if (cenario.mudarPara !== undefined) {
    evento.value = cenario.mudarPara;
    ouvintes.change({ target: evento });
}

process.stdout.write(JSON.stringify({
    eventoOutroVisivel:   !blocos['[data-so-evento-outro]'][0].hidden,
    avisoVisivel:         !blocos['[data-aviso-sem-certificados]'][0].hidden,
    botaoDesabilitado:    botao.disabled,
}));
