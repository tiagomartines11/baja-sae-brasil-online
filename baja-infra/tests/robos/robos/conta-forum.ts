/**
 * Creates a forum account as a person does: the forum's own page, the e-mail
 * and the link in it. Only on the test stack. On staging the page asks for a
 * picture to be read, which is there exactly to keep robots out, so there the
 * accounts come from forum/contas.php.
 */
import { esperar, type Cena } from './cena.ts'
import { Navegador } from './navegador.ts'
import type { Pessoa } from './pessoas.ts'
import { enderecoDe } from './sessao.ts'

/** @returns what went wrong, or null when the account is ready to use */
export async function criarConta(cena: Cena, { conta, email, numero }: Pessoa): Promise<string | null> {
  const navegador = new Navegador(cena.lugar, enderecoDe(numero))
  const pagina = `${navegador.site('forum')}/ucp.php?mode=register`
  const mandar = async (html: string, meus: Record<string, string>): Promise<string> => {
    await esperar(1100) // phpBB refuses a form sent in the second it was opened: no person is that fast.
    const corpo = new URLSearchParams({ ...camposProntos(html), ...meus }).toString()
    return (await navegador.pedir('POST', pagina, corpo, { 'Content-Type': 'application/x-www-form-urlencoded', Origin: navegador.site('forum') })).corpo
  }
  try {
    const termos = (await navegador.pedir('GET', pagina)).corpo
    const formulario = await mandar(termos, { agreed: 'Aceito' })
    if (!formulario.includes('name="new_password"')) return 'depois dos termos, não veio o formulário'
    const depois = await mandar(formulario, { username: conta, email, new_password: cena.senha, password_confirm: cena.senha, submit: 'Enviar' })
    if (depois.includes('name="new_password"')) return 'o fórum não aceitou o formulário'
    const link = await cena.correio.link(email, 'mode=activate')
    if (link === null) return 'o e-mail de confirmação não chegou em 2 minutos'
    const { status } = await navegador.pedir('GET', link)
    return status < 400 ? null : `o link de confirmação respondeu ${status}`
  } finally {
    navegador.fechar()
  }
}

/** The fields that come filled in: the hidden ones and the lists (language, time zone). */
export function camposProntos(html: string): Record<string, string> {
  const form = /<form[^>]*ucp\.php\?mode=register[\s\S]*?<\/form>/.exec(html)?.[0] ?? ''
  const atributo = (tag: string, nome: string): string => (new RegExp(`\\b${nome}="([^"]*)"`).exec(tag)?.[1] ?? '').replaceAll('&amp;', '&')
  const campos: Record<string, string> = {}
  for (const [tag] of form.matchAll(/<input[^>]*type="hidden"[^>]*>/g)) campos[atributo(tag, 'name')] = atributo(tag, 'value')
  for (const [lista] of form.matchAll(/<select[\s\S]*?<\/select>/g)) {
    const opcao = /<option[^>]*\bselected\b[^>]*>/.exec(lista)?.[0] ?? /<option[^>]*>/.exec(lista)?.[0]
    if (opcao !== undefined) campos[atributo(lista, 'name')] = atributo(opcao, 'value')
  }
  return campos
}
