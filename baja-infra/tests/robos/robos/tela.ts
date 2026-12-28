/**
 * What people do with any form on the screen: save half and come back, open
 * it in two tabs, press twice, lose the session. It does not know what the
 * form is about.
 */
import type { Cena } from './cena.ts'
import { preencher, type Fatos, type Formulario, type Respostas } from './formulario.ts'
import type { Pessoa } from './pessoas.ts'
import type { Resposta, Sessao } from './sessao.ts'
import type { Sorte } from './sorte.ts'

/** The rules for volunteers, and whether this person agreed with them; null when HR has set none. */
export type Regras = { id: number; is_accepted: boolean } | null
export interface Aberta {
  form: Formulario | null
  privacy: { id: number } | null
  answers: Respostas
  saved: { revision: number; is_draft: boolean } | null
  /** What they answered about teams, in the profile. */
  teams: { has_tie: boolean | null; text: string | null }
  rules: Regras
  /** Why this event is not for them. Then there is no form. */
  not_for_them: string | null
}
/** Which form it is. */
export interface Qual {
  /** In the words of the report. */
  nome: string
  caminho: string
  consulta: string
  fatos: Fatos
  /** What goes with the answers when it is sent. */
  mais: (aberta: Aberta) => Record<string, unknown>
}

export class Tela {
  readonly #cena: Cena
  readonly #pessoa: Pessoa
  readonly #sessao: Sessao
  readonly #sorte: Sorte
  readonly #qual: Qual

  constructor(cena: Cena, pessoa: Pessoa, sessao: Sessao, sorte: Sorte, qual: Qual) {
    this.#cena = cena
    this.#pessoa = pessoa
    this.#sessao = sessao
    this.#sorte = sorte
    this.#qual = qual
  }

  /** The page as it comes, also without a form: when this event is not for them. */
  async olhar(): Promise<Aberta> {
    const { nome, caminho, consulta } = this.#qual
    return (await this.#sessao.pedir<Aberta>(`abrir ${nome}`, 'GET', caminho + consulta)).dados
  }

  async abrir(): Promise<Aberta> {
    const { nome } = this.#qual
    const dados = await this.olhar()
    if (dados.form === null || dados.privacy === null) this.#sessao.parar(`abrir ${nome}`, 'veio sem o formulário')
    return dados
  }

  responder(aberta: Aberta): Respostas {
    return preencher(aberta.form!, this.#qual.fatos, this.#pessoa, this.#sorte)
  }

  /**
   * From opening to sending, with everything this person does on the way.
   *
   * @param antes what happens just before the right answers are sent
   */
  async preencherEEnviar(antes?: (aberta: Aberta, respostas: Respostas) => Promise<void>): Promise<void> {
    const { faz, conta } = this.#pessoa
    let aberta = await this.abrir()
    const respostas = this.responder(aberta)
    if (faz.rascunho_e_volta) aberta = await this.#sairEVoltar(aberta, respostas)
    if (faz.duas_abas) await this.#duasAbas(aberta, respostas)
    await antes?.(aberta, respostas)
    if (faz.sessao_cai) {
      this.#sessao.perder()
      const { status } = await this.mandar(aberta, respostas, [200, 401, 403])
      this.#cena.diario.conferir('sessao_caiu', conta, `enviar ${this.#qual.nome}`, status === 401, `resposta ${status}, e devia ser 401`)
      await this.#sessao.entrar()
    }
    await this.enviar(aberta, respostas)
    if (faz.corrige) await this.enviar(await this.abrir(), respostas)
  }

  /** Sends it, once or with two taps, and looks at what the system kept. */
  async enviar(aberta: Aberta, respostas: Respostas): Promise<void> {
    const { nome } = this.#qual
    const { faz, conta } = this.#pessoa
    if (faz.aperta_duas_vezes) {
      const toques = await Promise.all([1, 2].map(() => this.mandar(aberta, respostas, [200, 409, 429])))
      this.#cena.diario.conferir('dois_toques', conta, `enviar ${nome}`, toques.some((t) => t.status === 200), 'nenhum dos dois envios funcionou')
    } else {
      await this.mandar(aberta, respostas, [200])
    }
    const mudou = diferentes(aberta.form!, respostas, (await this.abrir()).answers)
    this.#cena.diario.conferir('guardou_certo', conta, `reler ${nome}`, mudou.length === 0, `diferente do que mandou: ${mudou.join(', ')}`)
  }

  mandar(aberta: Aberta, answers: Respostas, aceitos: number[], outros: Record<string, unknown> = {}): Promise<Resposta<{ fields?: Record<string, string> }>> {
    const { nome, caminho, consulta } = this.#qual
    return this.#sessao.pedir(`enviar ${nome}`, 'POST', caminho + consulta, { version_id: aberta.form!.version_id, privacy_id: aberta.privacy!.id, answers, ...this.#qual.mais(aberta), ...outros }, aceitos)
  }

  salvarRascunho(answers: Respostas, revision: number | null, aceitos = [200]): Promise<Resposta<{ revision: number }>> {
    const { nome, caminho, consulta } = this.#qual
    return this.#sessao.pedir(`salvar rascunho: ${nome}`, 'PUT', `${caminho}/draft${consulta}`, { answers, revision }, aceitos)
  }

  /** Answers half, closes the browser, and comes back later. */
  async #sairEVoltar(aberta: Aberta, respostas: Respostas): Promise<Aberta> {
    const metade = Object.fromEntries(Object.entries(respostas).slice(0, Math.ceil(Object.keys(respostas).length / 2)))
    await this.salvarRascunho(metade, aberta.saved?.revision ?? null)
    this.#sessao.perder()
    await this.#sessao.entrar()
    const deNovo = await this.abrir()
    const faltam = diferentes(aberta.form!, metade, deNovo.answers)
    this.#cena.diario.conferir('rascunho_volta', this.#pessoa.conta, `voltar ao rascunho: ${this.#qual.nome}`, faltam.length === 0, `mudou ou sumiu: ${faltam.join(', ')}`)
    return deNovo
  }

  /** The same form open twice. The second one saves; then the first, which does not know it. */
  async #duasAbas(velha: Aberta, respostas: Respostas): Promise<void> {
    const antes = velha.saved?.revision ?? null
    const nova = await this.salvarRascunho(respostas, antes)
    const r = await this.salvarRascunho({}, antes, [200, 409])
    this.#cena.diario.conferir('aba_velha', this.#pessoa.conta, `salvar na aba velha: ${this.#qual.nome}`, r.codigo === 'out_of_date', 'a aba velha gravou por cima')
    await this.salvarRascunho(respostas, nova.dados.revision)
  }
}

/**
 * The questions whose answer is not the one given. Not compared, because the
 * system does not send them back on purpose: a CPF and a sensitive answer,
 * and "I read and accept", which has to be ticked again each time.
 */
export function diferentes(form: Formulario, dadas: Respostas, recebidas: Respostas): string[] {
  const perguntas = form.sections.flatMap((s) => s.questions)
  const naoVoltam = new Set(perguntas.filter((p) => p.is_cpf || p.sensitive || p.type === 'aceite').map((p) => p.code))
  const semOrdem = new Set(perguntas.filter((p) => p.type === 'varias').map((p) => p.code))
  const igual = (codigo: string, r: unknown): string => {
    if (semOrdem.has(codigo) && Array.isArray(r)) return JSON.stringify([...r].sort())
    const periodos = (r as { periodos?: { inicio: string; fim: string }[] } | null)?.periodos
    return JSON.stringify(periodos ? periodos.map((p) => [p.inicio.slice(0, 16), p.fim.slice(0, 16)]) : (r ?? null))
  }
  return Object.keys(dadas).filter((codigo) => !naoVoltam.has(codigo) && igual(codigo, dadas[codigo]) !== igual(codigo, recebidas[codigo]))
}
