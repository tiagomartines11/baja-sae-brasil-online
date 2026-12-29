/**
 * One part of the robots' event ("presencial"), as HR's pages show it to the
 * two HR robots: everything that is about the whole round, and not about one
 * registration, goes through here (selecao.ts and alocacao.ts).
 *
 * ONLY ROBOTS. A selection is about everybody who signed up, and publishing it
 * sends each of them an e-mail. So pessoas() reads who is there, and when one
 * name is not, letter by letter, of our own list, the robots stop, without
 * saying who it is. It is asked again before every step that reaches people.
 */
import type { Cena } from './cena.ts'
import type { Regra } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import type { Resposta, Sessao } from './sessao.ts'

/** Somebody in this round. `id` is of their sign-up here, and is what HR's pages use. */
export interface Inscrito {
  id: number
  pessoa: Pessoa
  estado: string
}
/** A refusal, whatever its words. Anything else (500, no answer) is a surprise, and stops the robots. */
export const PODE_RECUSAR = [200, 403, 409, 422]

export class Rodada {
  readonly cena: Cena
  readonly id: number
  readonly nome: string
  readonly #duas: readonly Sessao[]

  private constructor(cena: Cena, duas: readonly Sessao[], id: number, nome: string) {
    this.cena = cena
    this.#duas = duas
    this.id = id
    this.nome = nome
  }

  /** The two of HR. What needs two people needs both. */
  get uma(): Sessao {
    return this.#duas[0]!
  }

  get outra(): Sessao {
    return this.#duas[1]!
  }

  /** Finds the part people come to, in the list of HR's page, by the name of our own event. */
  static async achar(cena: Cena, duas: readonly Sessao[]): Promise<Rodada> {
    const passo = 'RH: achar o evento dos robôs'
    const { dados } = await duas[0]!.pedir<{ rounds: { id: number; name: string; event_name: string; kind: string }[] }>(passo, 'GET', `manage/volunteers/rounds?prog=${cena.programa}`)
    const nossa = dados.rounds.filter((r) => r.event_name === cena.nome_do_evento && r.kind === 'presenca')
    if (nossa.length === 0) duas[0]!.parar(passo, 'não está na lista, ou não tem uma parte presencial')
    return new Rodada(cena, duas, nossa[0]!.id, nossa[0]!.name)
  }

  async ler<T>(passo: string, caminho: string, consulta = ''): Promise<T> {
    return (await this.uma.pedir<T>(`RH: ${passo}`, 'GET', `${this.#url(caminho)}&round=${this.id}${consulta}`)).dados
  }

  mandar<T = unknown>(passo: string, caminho: string, corpo: Record<string, unknown>, quem = this.uma, aceitos = [200]): Promise<Resposta<T>> {
    return quem.pedir<T>(`RH: ${passo}`, 'POST', this.#url(caminho), { round: this.id, ...corpo }, aceitos)
  }

  /** Something the system must not do. @returns whether it refused */
  async recusa(passo: string, caminho: string, corpo: Record<string, unknown>, quem = this.uma): Promise<boolean> {
    return (await this.mandar(passo, caminho, corpo, quem, PODE_RECUSAR)).status !== 200
  }

  /** Every page of one of HR's lists. */
  async lista<T>(passo: string, caminho: string, corpo: Record<string, unknown>): Promise<T[]> {
    const todos: T[] = []
    for (let page = 1, pages = 1; page <= pages; page++) {
      const { dados } = await this.mandar<{ items: T[]; pages: number }>(passo, caminho, { ...corpo, page })
      pages = dados.pages
      todos.push(...dados.items)
    }
    return todos
  }

  /** Everybody in the round, or nobody: see the top of this file. */
  async pessoas(): Promise<Inscrito[]> {
    const passo = 'ver quem está na rodada'
    const todos = await this.lista<{ id: number; name: string; state: string }>(passo, 'round/people', { filters: {} })
    return todos.map(({ id, name, state }) => ({ id, estado: state, pessoa: this.robo(name) ?? this.uma.parar(`RH: ${passo}`, 'há alguém que não é robô, e ninguém mexeu em mais nada') }))
  }

  /** Account => state inside the system, which the person may not know yet. */
  async estados(): Promise<Map<string, string>> {
    return new Map((await this.pessoas()).map((p) => [p.pessoa.conta, p.estado]))
  }

  robo(nome: string): Pessoa | undefined {
    const { pessoas, incluida } = this.cena.plano
    return incluida?.nome === nome ? incluida : pessoas.find((p) => p.nome === nome)
  }

  conferir(regra: Regra, passo: string, certo: boolean, detalhe: string, quem = '(RH)'): boolean {
    return this.cena.diario.conferir(regra, quem, `RH: ${passo}`, certo, detalhe)
  }

  feito(oQue: string, vezes = 1): void {
    if (vezes > 0) this.cena.diario.feito(oQue, vezes)
  }

  #url(caminho: string): string {
    return `manage/volunteers/${caminho}?prog=${this.cena.programa}`
  }
}
