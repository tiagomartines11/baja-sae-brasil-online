// Tests for the script that saves a judge's form without leaving the page
// (default/js/salvar-nota.js, BAJAAPP-136).
//
// For someone new to this: a judge types a car's values and presses Salvar.
// If their login had expired meanwhile, or the phone lost its connection, the
// browser used to replace the form with a login or an error page, and what
// they had typed was gone. The script sends the form itself, and the page
// only changes when the server really answered. These tests play the server,
// with a made-up "fetch", and look at what happens to the page.
//
// Run with:  node --test baja-php/tests/js/

import test from 'node:test';
import assert from 'node:assert/strict';

import {
  codigoEm, comScriptsNovos, destino, lerResposta, ligar, mensagem,
} from '../../default/js/salvar-nota.js';

const ENTRADA = 'http://juiz.exemplo/04SE/entry.php?p=NOR&t=3';
const RECUSA = '<form data-salvar-nota="carro"></form><td role="alert">Nada foi salvo.</td>';

/** The answers a server can give, as fetch() hands them over. */
const respostas = {
  salvo: (location) => ({ type: 'basic', status: 200, headers: new Headers({ 'content-type': 'application/json; charset=utf-8' }), text: async () => JSON.stringify({ location }) }),
  html: (status, texto) => ({ type: 'basic', status, headers: new Headers({ 'content-type': 'text/html' }), text: async () => texto }),
  // What a script sees of a redirect: nothing but the fact.
  login: () => ({ type: 'opaqueredirect', status: 0, headers: new Headers(), text: async () => '' }),
};

/**
 * A stand-in for the page: a form with a time, the version it was opened
 * with and its security code. `servidor` answers each request in turn.
 */
function paginaCom(tipo, servidor) {
  const pedidos = [];
  const valores = { _csrf: 'aa11', _versao: '2', T: '10.25' };
  const ouvintes = {};
  let barra = null;
  const escrito = [];
  const formulario = {
    action: 'http://juiz.exemplo/04SE/save_entry.php?p=NOR&t=3',
    dataset: { salvarNota: tipo },
    elements: { namedItem: (nome) => ({ set value(v) { valores[nome] = v; } }) },
    addEventListener: (nome, funcao) => { ouvintes[nome] = funcao; },
  };
  const elemento = () => {
    const el = { style: {}, atributos: {}, filhos: [], textContent: '', setAttribute(n, v) { this.atributos[n] = v; }, append(f) { this.filhos.push(f); }, remove() { barra = null; } };
    return el;
  };
  const pagina = {
    querySelector: () => formulario,
    getElementById: () => barra,
    createElement: elemento,
    body: { append: (el) => { barra = el; } },
    open: () => {}, close: () => {}, write: (html) => escrito.push(html),
  };
  const foi = [];
  const janela = {
    AbortController,
    setTimeout, clearTimeout,
    FormData: class { entries() { return Object.entries(valores); } },
    location: { href: ENTRADA, assign: (url) => foi.push(url) },
    addEventListener: () => {},
    fetch: async (url, opcoes) => {
      pedidos.push({ url, metodo: opcoes.method ?? 'GET', corpo: opcoes.body ? Object.fromEntries(opcoes.body) : null, cabecalhos: opcoes.headers });
      return servidor(pedidos.length);
    },
  };
  ligar(pagina, janela);
  /** Presses a button; `submitter` is how the browser says which one. */
  const apertar = async (botao = { name: 'submit', value: 'Salvar' }) => {
    const evento = { submitter: botao, impedido: false, preventDefault() { this.impedido = true; } };
    await ouvintes.submit(evento);
    return evento;
  };
  return { apertar, pedidos, valores, foi, escrito, aviso: () => barra };
}

test('saved: the same fields are sent as before, and the page goes where the server says', async () => {
  const p = paginaCom('carro', () => respostas.salvo('dashboard.php?p=NOR'));
  const evento = await p.apertar({ name: 'submit', value: 'Salvar e Avançar' });

  assert.equal(evento.impedido, true, 'the browser does not send it as well');
  assert.deepEqual(p.pedidos[0].corpo, { _csrf: 'aa11', _versao: '2', T: '10.25', submit: 'Salvar e Avançar' });
  assert.deepEqual(p.pedidos[0].cabecalhos, { 'X-Salvar-Nota': '1' });
  assert.deepEqual(p.foi, ['http://juiz.exemplo/04SE/dashboard.php?p=NOR']);
});

test('the session ended: the form stays, with a message and a link to log in', async () => {
  const p = paginaCom('carro', () => respostas.login());
  await p.apertar();

  assert.deepEqual([p.foi, p.escrito], [[], []], 'the page did not change');
  assert.equal(p.valores.T, '10.25');
  assert.match(p.aviso().textContent, /^Nada foi salvo: sua sessão terminou/);
  assert.equal(p.aviso().atributos.role, 'alert');
  assert.equal(p.aviso().filhos[0].href, 'login.php');
  assert.equal(p.aviso().filhos[0].target, '_blank');
});

test('after logging in again, Salvar works: new security code, but the version of when the form was opened', async () => {
  // 1: refused, the code is of the old session. 2: a fresh copy of the page,
  // where the car now has version 5. 3: the form again.
  const servidor = (n) => [
    respostas.html(403, 'Nada foi alterado'),
    respostas.html(200, '<input type="hidden" name="_csrf" value="bb22"><input name="_versao" value="5">'),
    respostas.salvo('dashboard.php?p=NOR'),
  ][n - 1];
  const p = paginaCom('carro', servidor);
  await p.apertar();

  assert.deepEqual(p.pedidos.map((x) => x.metodo), ['POST', 'GET', 'POST']);
  assert.equal(p.pedidos[2].corpo._csrf, 'bb22');
  assert.equal(p.pedidos[2].corpo._versao, '2', 'or a colleague\'s save would be overwritten unseen');
  assert.equal(p.foi.length, 1);
});

test('no connection: the form stays, and Salvar can be pressed again', async () => {
  const p = paginaCom('carro', (n) => {
    if (n === 1) throw new TypeError('Failed to fetch');
    return respostas.salvo('dashboard.php?p=NOR');
  });
  await p.apertar();
  assert.match(p.aviso().textContent, /^Sem resposta do servidor.*Aperte Salvar de novo: se já estiver salva, nada muda\.$/);
  assert.equal(p.foi.length, 0);

  await p.apertar();
  assert.equal(p.foi.length, 1);
});

test('refused by the server: its page is shown, with the reason and what was typed', async () => {
  const p = paginaCom('carro', () => respostas.html(409, RECUSA));
  await p.apertar();

  assert.deepEqual(p.escrito, [RECUSA]);
  assert.equal(p.foi.length, 0);
});

test('two quick taps send one save', async () => {
  let responder;
  const p = paginaCom('lista', () => new Promise((pronto) => { responder = pronto; }));
  const primeiro = p.apertar();
  const segundo = await p.apertar();

  assert.equal(segundo.impedido, true);
  assert.equal(p.pedidos.length, 1);
  responder(respostas.salvo('dashboard.php?p=ROL'));
  await primeiro;
});

test('a browser that does not say which button was pressed sends the form itself', async () => {
  const p = paginaCom('carro', () => assert.fail('nothing should be sent by the script'));
  const evento = await p.apertar(null);
  assert.equal(evento.impedido, false);
});

test('what each answer means', () => {
  const html = (status, texto) => lerResposta({ tipo: 'basic', status, conteudo: 'text/html', texto });
  assert.equal(html(422, RECUSA), 'recusado');
  assert.equal(html(503, RECUSA), 'recusado');
  assert.equal(html(500, RECUSA), 'recusado');
  // The web server's own error pages do not have the form: they must not replace it.
  assert.equal(html(503, '<h1>503 Service Temporarily Unavailable</h1>'), 'erro');
  assert.equal(html(502, '<h1>502 Bad Gateway</h1>'), 'erro');
  assert.equal(html(200, 'Você não tem acesso a essa página'), 'acesso');
  assert.equal(html(403, 'Nada foi alterado'), 'codigo');
});

test('when the answer is lost, a list of entries needs a look first: saving twice makes two', () => {
  for (const motivo of ['conexao', 'erro']) {
    assert.match(mensagem(motivo, true), /confira na lista/);
    assert.doesNotMatch(mensagem(motivo, false), /confira na lista/);
  }
  assert.match(mensagem('erro', false, 502), /\(502\)/);
});

test('coming back to the same form after saving a block really loads it again', () => {
  const agora = 1700000000000;
  assert.equal(destino('entry.php?p=NOR&t=3#repeticao-1-2', ENTRADA, agora), `${ENTRADA}&n=${agora}#repeticao-1-2`);
  assert.equal(destino('entry.php?p=NOR&t=4', ENTRADA, agora), 'http://juiz.exemplo/04SE/entry.php?p=NOR&t=4');
});

test('the modules of the page sent back get a new address, or the browser would not run them', () => {
  assert.equal(
    comScriptsNovos('<script src="js/jquery.js"></script><script type="module" src="/js/repeticoes.js?v=12"></script>', 7),
    '<script src="js/jquery.js"></script><script type="module" src="/js/repeticoes.js?v=12&n=7"></script>',
  );
});

test('the security code of a page', () => {
  assert.equal(codigoEm('<input type="hidden" name="_csrf" value="0f3a">'), '0f3a');
  assert.equal(codigoEm('<h1>Login</h1>'), null);
});
