/**
 * HR of a regional. BAJA keeps one registration for each person, and HR of
 * BAJA_SU works only on those of the people with a tie to BAJA_SU: here, a
 * line of an old event of that regional in their history (Preparo.php).
 *
 * This robot comes before the two of HR. It looks at whom it can see, tries
 * what it may not do, and evaluates one answer about teams, which counts for
 * all of BAJA. Only on the test stack: on staging nobody gives a robot a role
 * in a regional, where the people are real.
 */
import { NOTA_INTERNA, type Cena } from './cena.ts'
import type { Regra } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao } from './sessao.ts'

/** What a list of HR shows of each person. Here only the robots are looked at. */
interface Linha {
  id: number
  name: string
  state: string
  sent_at: string | null
  relation: { id: number; is_waiting: boolean; result: string | null } | null
}

/** "Not yours" and "does not exist" are the same answer. */
const NAO_E_SEU = 403

export class Regional {
  readonly #cena: Cena
  readonly #programa: string
  /** Of the regional, and one of the two who see everybody. */
  readonly #ela: Sessao
  readonly #rh: Sessao

  constructor(cena: Cena, conta: string, programa: string) {
    this.#cena = cena
    this.#programa = programa
    this.#ela = new Sessao(cena, conta, false)
    this.#rh = new Sessao(cena, cena.plano.rh[0]!, false)
  }

  async trabalhar(): Promise<void> {
    await Promise.all([this.#ela.entrar(), this.#rh.entrar()])
    try {
      const minhas = await this.#listar(this.#ela, this.#programa)
      const todas = await this.#listar(this.#rh, this.#cena.programa)
      const de = (quem: readonly Pessoa[]): Linha[] => todas.filter((l) => quem.some((p) => p.nome === l.name))
      const [dentro, fora] = [true, false].map((da) => de(this.#cena.plano.pessoas.filter((p) => p.na_regional === da)))
      this.#viuOsSeus(minhas, dentro!)
      await this.#portas(minhas[0]!, fora![0]!)
      await this.#avaliar(minhas)
    } finally {
      this.#ela.sair()
      this.#rh.sair()
    }
  }

  #viuOsSeus(minhas: Linha[], certas: Linha[]): void {
    const ids = (linhas: Linha[]): string => linhas.map((l) => l.id).sort((a, b) => a - b).join()
    this.#conferir('regional_ve_os_seus', 'ver a lista', certas.length > 0 && ids(minhas) === ids(certas), `viu ${minhas.length} pessoas, e as ligadas ao regional são ${certas.length}`)
    this.#cena.diario.feito('pessoas ligadas ao regional', certas.length)
  }

  /** The pages of BAJA, and everything about somebody with no tie to the regional. */
  async #portas(minha: Linha, alheia: Linha): Promise<void> {
    const fechada = async (passo: string, metodo: 'GET' | 'POST', caminho: string, corpo?: Record<string, unknown>): Promise<void> => {
      const { status } = await this.#ela.pedir(`RH do regional: ${passo}`, metodo, caminho, corpo, [200, 403, 404, 409, 422])
      this.#conferir('regional_fechado', passo, status === NAO_E_SEU, `resposta ${status}, e devia ser ${NAO_E_SEU}`)
    }
    const { programa } = this.#cena
    await fechada('ver a lista de todos', 'POST', url('registrations', programa), { filters: {} })
    await fechada('ver os eventos de todos', 'GET', url('rounds', programa))
    await fechada('abrir pela página de todos a ficha de alguém seu', 'GET', `${url('registration', programa)}&id=${minha.id}`)

    const daqui = (caminho: string): string => url(caminho, this.#programa)
    const seen = { state: alheia.state, sent_at: alheia.sent_at }
    const [message, note] = ['Recado de teste.', `${NOTA_INTERNA}: não devia valer`]
    await fechada('abrir a ficha de quem não é do regional', 'GET', `${daqui('registration')}&id=${alheia.id}`)
    await fechada('pedir informação a quem não é do regional', 'POST', daqui('registration/ask'), { id: alheia.id, seen, message, note })
    await fechada('aprovar quem não é do regional', 'POST', daqui('registration/approve'), { id: alheia.id, seen, rank_id: null, without_cpf: true })
    await fechada('recusar quem não é do regional', 'POST', daqui('registration/refuse'), { id: alheia.id, seen, message, note })
    await fechada('corrigir o e-mail de quem não é do regional', 'POST', daqui('registration/correct-email'), { id: alheia.id, email: `${this.#ela.conta}@robos.invalid`, reason: note })
    // Also about somebody of theirs, what only HR of BAJA decides.
    await fechada('reabrir um cadastro já decidido', 'POST', daqui('registration/reopen'), { id: minha.id, seen: { state: minha.state, sent_at: minha.sent_at }, note })
  }

  /** What HR of a regional decides about somebody of theirs is decided for all of BAJA. */
  async #avaliar(minhas: Linha[]): Promise<void> {
    const passo = 'avaliar a resposta sobre equipes'
    for (const linha of minhas) {
      const pessoa = this.#cena.plano.pessoas.find((p) => p.nome === linha.name)!
      const result = pessoa.rh.equipe
      // "Restrito" also needs activities, and rh.ts chooses them. Who changed their answer is left for the two of HR to find waiting.
      if (linha.relation?.is_waiting !== true || result === null || result === 'restrito' || pessoa.equipe.trocou) continue
      await this.#ela.pedir(`RH do regional: ${passo}`, 'POST', url('registration/evaluate-relation', this.#programa), { id: linha.id, relation: linha.relation.id, seen: null, result, reason: `${NOTA_INTERNA}: motivo inventado (${result})` })
      const depois = (await this.#listar(this.#rh, this.#cena.programa)).find((l) => l.id === linha.id)?.relation
      this.#conferir('regional_decide_por_todos', passo, depois?.is_waiting === false && depois.result === result, 'o RH de todos não viu a mesma avaliação', pessoa.conta)
      this.#cena.diario.feito('equipes: avaliadas pelo RH do regional')
      return
    }
  }

  /** Only the robots: any other line is dropped without being looked at. */
  async #listar(s: Sessao, programa: string): Promise<Linha[]> {
    const nossos = new Set(this.#cena.plano.pessoas.map((p) => p.nome))
    const linhas: Linha[] = []
    for (let page = 1, pages = 1; page <= pages; page++) {
      const { dados } = await s.pedir<{ items: Linha[]; pages: number }>('RH: ver a lista', 'POST', url('registrations', programa), { filters: { text: '@robos.invalid' }, page })
      pages = dados.pages
      linhas.push(...dados.items.filter((l) => nossos.has(l.name)))
    }
    return linhas
  }

  #conferir(regra: Regra, passo: string, certo: boolean, detalhe: string, quem = this.#ela.conta): void {
    this.#cena.diario.conferir(regra, quem, `RH do regional: ${passo}`, certo, detalhe)
  }
}

const url = (caminho: string, programa: string): string => `manage/volunteers/${caminho}?prog=${programa}`
