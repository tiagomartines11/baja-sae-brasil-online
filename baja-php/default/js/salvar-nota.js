// Saves a judge's form (juiz/entry.php and juiz/rolling_entry.php) without
// leaving the page, so that what was typed is never lost (BAJAAPP-136).
//
// A form sent by the browser replaces the page with whatever comes back. When
// the session had ended that was the login page, and without a connection the
// browser's error page: the values were gone. Here the script sends the same
// form, and the page only changes when the server says what comes next:
//
//   saved      go where the server says (Baja\Juiz\SaveAnswer)
//   refused    show the server's page: the same form, with the reason and
//              what was typed (Baja\Juiz\RefusedSave)
//   otherwise  stay, keep the form, and say what happened and what to do
//
// Without this script the form is sent by the browser, as always.
//
// The form names its kind in data-salvar-nota: "carro" (one form per car:
// saving the same values twice changes nothing) or "lista" (every save adds
// an entry, so one whose answer was lost must be looked up before trying
// again).

/** A save normally takes a fraction of a second; the longest wait inside the server is 10 s. */
const ESPERA_MS = 20000;

/** What the server answered, in one word. @returns {'salvo'|'recusado'|'sessao'|'codigo'|'acesso'|'erro'} */
export function lerResposta({ tipo, status, conteudo, texto }) {
  // The only redirect left is the one to the login page.
  if (tipo === 'opaqueredirect') return 'sessao';
  if (status === 200 && conteudo.includes('application/json')) return 'salvo';
  // Our own form, sent back with the reason. An error page of the web server has neither.
  if (status >= 400 && texto.includes('data-salvar-nota') && texto.includes('role="alert"')) return 'recusado';
  if (status === 403) return 'codigo';
  if (status === 200) return 'acesso';
  return 'erro';
}

/** What the judge reads. */
export function mensagem(motivo, lista, status = 0) {
  const aqui = 'O que você digitou continua nesta tela.';
  const outraVez = lista
    ? ' Não dá para saber se a entrada foi salva. Antes de salvar de novo, confira na lista de equipes (em outra aba) se ela já está lá: salvar duas vezes cria duas entradas.'
    : ' Não dá para saber se a nota foi salva. Aperte Salvar de novo: se já estiver salva, nada muda.';
  switch (motivo) {
    case 'sessao':
      return `Nada foi salvo: sua sessão terminou. ${aqui} Entre de novo em outra aba, volte para esta e aperte Salvar.`;
    case 'acesso':
      return `Nada foi salvo: seu usuário não tem acesso a esta prova. ${aqui} Fale com quem organiza a prova.`;
    case 'conexao':
      return `Sem resposta do servidor. ${aqui} Verifique a conexão.${outraVez}`;
    default:
      return `O servidor respondeu com um erro${status ? ` (${status})` : ''}. ${aqui}${outraVez}`;
  }
}

/** The security code in a page's form, or null. */
export function codigoEm(html) {
  return /name="_csrf" value="([0-9a-f]+)"/.exec(html)?.[1] ?? null;
}

/**
 * The page the server sent back, ready to replace this one. The browser runs
 * a module only once per address, and the page stays "the same" for it: each
 * module gets a new address, or it would not run on the new form.
 */
export function comScriptsNovos(html, agora) {
  return html.replace(/(<script type="module" src="[^"?]+\?v=\d+)"/g, `$1&n=${agora}"`);
}

/**
 * Where to go after saving. The Salvar of a repeated group's block comes
 * back to this same address with a #block, and the browser would only scroll,
 * showing the form as it was opened: something in the address must change.
 */
export function destino(location, atual, agora) {
  const novo = new URL(location, atual);
  const antes = new URL(atual);
  if (novo.pathname === antes.pathname && novo.search === antes.search) {
    novo.searchParams.set('n', String(agora));
  }
  return novo.href;
}

/** Sends the form once. Throws when there was no answer. */
async function enviar(janela, formulario, campos) {
  const controle = new janela.AbortController();
  const limite = janela.setTimeout(() => controle.abort(), ESPERA_MS);
  try {
    const resposta = await janela.fetch(formulario.action, {
      method: 'POST',
      body: new URLSearchParams(campos),
      headers: { 'X-Salvar-Nota': '1' },
      credentials: 'same-origin',
      redirect: 'manual',
      signal: controle.signal,
    });
    const lida = {
      tipo: resposta.type,
      status: resposta.status,
      conteudo: resposta.headers.get('content-type') ?? '',
      texto: await resposta.text(),
    };
    return { ...lida, motivo: lerResposta(lida) };
  } finally {
    janela.clearTimeout(limite);
  }
}

/**
 * After logging in again the form's security code belongs to the old session.
 * The new one is on a freshly loaded copy of the page. The form's version is
 * NOT refreshed: it says what the judge saw when opening it.
 */
async function codigoNovo(janela) {
  const resposta = await janela.fetch(janela.location.href, { credentials: 'same-origin', redirect: 'manual' });
  return resposta.type === 'opaqueredirect' ? null : codigoEm(await resposta.text());
}

/** Sends the form, and a second time when only its security code was old. */
export async function salvar(janela, formulario, campos) {
  try {
    let resposta = await enviar(janela, formulario, campos);
    if (resposta.motivo === 'codigo') {
      const codigo = await codigoNovo(janela);
      if (codigo === null) return { motivo: 'sessao' };
      formulario.elements.namedItem('_csrf').value = codigo;
      resposta = await enviar(janela, formulario, campos.map(([nome, valor]) => [nome, nome === '_csrf' ? codigo : valor]));
    }
    return resposta.motivo === 'codigo' ? { ...resposta, motivo: 'erro' } : resposta;
  } catch {
    return { motivo: 'conexao' };
  }
}

/** A bar on top of the window, seen wherever the judge has scrolled to. */
function aviso(pagina, texto, { erro = false, entrar = false } = {}) {
  let barra = pagina.getElementById('aviso-salvar');
  if (!barra) {
    barra = pagina.createElement('div');
    barra.id = 'aviso-salvar';
    pagina.body.append(barra);
  }
  barra.setAttribute('role', erro ? 'alert' : 'status');
  barra.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:1000;padding:10px 12px;color:#fff;'
    + `font:bold 15px/20px sans-serif;text-align:center;background:${erro ? '#b00020' : '#333'}`;
  barra.textContent = texto;
  if (entrar) {
    const link = pagina.createElement('a');
    link.href = 'login.php';
    link.target = '_blank';
    link.rel = 'noopener';
    link.textContent = 'Entrar em outra aba';
    link.style.cssText = 'display:block;margin-top:6px;color:#fff;text-decoration:underline';
    barra.append(link);
  }
}

/** Connects the script to the page's form. */
export function ligar(pagina, janela) {
  const formulario = pagina.querySelector('form[data-salvar-nota]');
  if (!formulario) return;
  const lista = formulario.dataset.salvarNota === 'lista';
  let salvando = false;

  formulario.addEventListener('submit', async (evento) => {
    const botao = evento.submitter;
    if (salvando) {
      evento.preventDefault();  // a second tap while the first is on its way
      return;
    }
    if (!botao) return;  // an old browser: it sends the form itself, with the button's name
    evento.preventDefault();
    salvando = true;
    aviso(pagina, botao.name === 'delete' ? 'Apagando…' : 'Salvando…');

    const campos = [...new janela.FormData(formulario).entries(), [botao.name, botao.value]];
    const resposta = await salvar(janela, formulario, campos);
    if (resposta.motivo === 'salvo') {
      janela.location.assign(destino(JSON.parse(resposta.texto).location, janela.location.href, Date.now()));
      return;  // still "salvando": the page is about to change
    }
    if (resposta.motivo === 'recusado') {
      pagina.open();
      pagina.write(comScriptsNovos(resposta.texto, Date.now()));
      pagina.close();
      return;
    }
    salvando = false;
    aviso(pagina, mensagem(resposta.motivo, lista, resposta.status), { erro: true, entrar: resposta.motivo === 'sessao' });
  });

  // Coming back with the browser's Back button may show this same page as it was left.
  janela.addEventListener('pageshow', (evento) => {
    if (evento.persisted) {
      salvando = false;
      pagina.getElementById('aviso-salvar')?.remove();
    }
  });
}

if (typeof document !== 'undefined') ligar(document, window);
