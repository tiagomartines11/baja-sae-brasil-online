/**
 * "Minhas atividades": what somebody with a place does at the event, on their
 * own page, and the two answers they can give, "Confirmar" and "Não posso em
 * algum dia".
 *
 * They see what HR SENT, which is not always what HR's board says at that
 * moment. Who was not told yet, and who has no place, get the same "nothing
 * here": the page must not give the news before HR does.
 */
import type { Cena } from './cena.ts'
import type { Pessoa } from './pessoas.ts'
import type { Resposta, Sessao } from './sessao.ts'

export interface Dia {
  day: string | null
  from: string | null
  to: string | null
  activities: string[]
  /** In the order of activities: the name of the one at the top above each; null when it is at the top itself. */
  tops: (string | null)[]
  done: { from: string; to: string; activities: string[]; tops: (string | null)[] }[]
}
export interface Pagina {
  /** Which version is on the screen. An answer sends it back. */
  number: number
  sent_at: string
  message: string | null
  part: { state: string }
  /** guidance: the WhatsApp group of what they do that day. */
  days: (Dia & { guidance: { activity: string; whatsapp: string | null }[] })[]
  changes: { day: string | null }[]
  answer: { kind: 'confirmed' | 'cannot'; days: string[]; comment: string | null } | null
  may_answer: boolean
}
export type Botao = 'confirm' | 'cannot'

/** The person's own words. HR reads them. */
const COMENTARIO = { confirm: 'Combinado.', cannot: 'Nesse dia tenho uma prova inventada.' } as const

export class Atividades {
  readonly #cena: Cena
  readonly #conta: string
  readonly #sessao: Sessao
  readonly #parte: string

  constructor(cena: Cena, { conta }: Pessoa, sessao: Sessao, parte: string) {
    this.#cena = cena
    this.#conta = conta
    this.#sessao = sessao
    this.#parte = parte
  }

  /** @returns null when there is nothing for them yet */
  async ler(): Promise<Pagina | null> {
    const { status, dados } = await this.#pedir('abrir "Minhas atividades"', 'GET', '')
    return status === 200 ? dados : null
  }

  apertar(botao: Botao, numero: number, dias: string[] = []): Promise<Resposta<Pagina>> {
    const corpo = { number: numero, comment: COMENTARIO[botao], ...(botao === 'cannot' ? { days: dias } : {}) }
    return this.#pedir(botao === 'confirm' ? 'confirmar as atividades' : 'dizer "não posso em algum dia"', 'POST', `/${botao}`, corpo)
  }

  /** Reads, answers, and reads again. "Não posso" is about the first of their days. @returns the days they said */
  async responder(botao: Botao): Promise<string[]> {
    const passo = 'responder em "Minhas atividades"'
    const antes = await this.ler()
    if (antes === null) return this.#sessao.parar(passo, 'não há nada para responder')
    const dias = botao === 'cannot' ? antes.days.filter((d) => d.activities.length > 0).slice(0, 1).map((d) => d.day!) : []
    if (botao === 'cannot') this.#certa(passo, (await this.apertar(botao, antes.number, [])).status === 422, 'disse "não posso" sem marcar o dia, e foi aceito')
    const { status } = await this.apertar(botao, antes.number, dias)
    const depois = await this.ler()
    const { kind, days, comment } = depois?.answer ?? {}
    this.#certa(passo, status === 200 && kind === (botao === 'confirm' ? 'confirmed' : 'cannot') && String(days) === String(dias) && comment === COMENTARIO[botao], `resposta ${status}, e a página mostra "${kind}"`)
    this.#certa(passo, JSON.stringify(depois?.days) === JSON.stringify(antes.days), 'as atividades mudaram só porque respondeu')
    if (botao === 'confirm') this.#certa(passo, depois?.part.state === 'confirmado', `confirmou, e a vaga está "${depois?.part.state}"`)
    return dias
  }

  /** The page was open since before the last change. Nobody can agree with what they did not read: what they had answered, if anything, is still there as it was. */
  async responderComPaginaVelha(velha: Pagina): Promise<void> {
    const { status } = await this.apertar('confirm', velha.number)
    const agora = await this.ler()
    const certo = status === 409 && agora !== null && (agora.answer === null || JSON.stringify(agora.answer) === JSON.stringify(velha.answer)) && agora.changes.length > 0
    this.#cena.diario.conferir('pagina_velha', this.#conta, 'confirmar com a página antiga', certo, `resposta ${status}, e a página mostra "${agora?.answer?.kind ?? 'nada'}" e ${agora?.changes.length ?? 0} mudança(s)`)
  }

  /**
   * All three doors, one after the other, by who has nothing to read.
   *
   * @returns what they said, letter by letter: it must be the same for everybody, whatever the reason
   */
  async tentarSemNada(): Promise<{ fechadas: boolean; texto: string }> {
    const respostas = [await this.#pedir('abrir "Minhas atividades"', 'GET', ''), await this.apertar('confirm', 1), await this.apertar('cannot', 1, [])]
    return { fechadas: respostas.every((r) => r.status === 404), texto: JSON.stringify(respostas.map((r) => r.dados)) }
  }

  #certa(passo: string, certo: boolean, detalhe: string): void {
    this.#cena.diario.conferir('resposta_certa', this.#conta, passo, certo, detalhe)
  }

  #pedir(passo: string, metodo: 'GET' | 'POST', caminho: string, corpo?: unknown): Promise<Resposta<Pagina>> {
    return this.#sessao.pedir(passo, metodo, `volunteer/signup/activities${caminho}?event=${this.#cena.eventos.primeiro}&part=${this.#parte}`, corpo, [200, 404, 409, 422])
  }
}

/** What the person reads and what HR's list says about them, only in what both have. */
export function mesmosDias(a: readonly Dia[], b: readonly Dia[]): boolean {
  const so = (dias: readonly Dia[]): string => JSON.stringify(dias.map(({ day, from, to, activities, tops, done }) => [day, from, to, activities, tops, done.map((d) => [d.from, d.to, d.activities])]))
  return so(a) === so(b)
}

/**
 * Is what somebody who leads read about telling this person what happened? It is the person's own page that says so.
 *
 * Told: there is a new version on it. Not told, with the warning "fale com ela": it still says something else. Not
 * told, and no warning: it already said the right thing. That is so when HR moves somebody and does not tell them,
 * and who leads then puts them back: what they last read is true again, and there is nothing to send.
 *
 * @param agora what HR's list says that they do, after the change
 */
export function avisoCerto({ told, cannot_tell }: { told: boolean; cannot_tell: string | null }, antes: Pagina | null, depois: Pagina | null, agora: readonly Dia[]): boolean {
  const nova = (depois?.number ?? 0) > (antes?.number ?? 0)
  const leCerto = depois !== null && mesmosDias(depois.days, agora)
  return nova === told && leCerto === (cannot_tell === null)
}

/** What an answer is about: the days, the hours, and the activities at the top. From Tenda 1 to Tenda 2, both of Segurança, it is the same. */
export function compromisso(dias: readonly Dia[]): string {
  const principais = (d: { activities: string[]; tops: (string | null)[] }): string[] => [...new Set(d.activities.map((a, i) => d.tops[i] ?? a))]
  return JSON.stringify(dias.map((d) => [d.day, d.from, d.to, principais(d), d.done.map((f) => [f.from, f.to, principais(f)])]))
}
