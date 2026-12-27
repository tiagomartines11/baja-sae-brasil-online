/**
 * The two HR robots: read the answers about teams, solve duplicates, and
 * approve, ask or refuse.
 *
 * HR'S LISTS ALSO SHOW REAL PEOPLE. So:
 *   - they only ever search for "@robos.invalid";
 *   - from each line they keep a number and nothing else, and only when the
 *     name is, letter by letter, one of our own list. Any other line is
 *     dropped without being looked at, counted or written down;
 *   - before deciding about somebody they open the record and look at its
 *     addresses again. One that is not a robot's, and they do nothing.
 */
import { NOTA_INTERNA, emFila, type Cena } from './cena.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao, type Resposta } from './sessao.ts'

interface Linha {
  id: number
  name: string
  state: string
  sent_at: string | null
  cpf: string
  suggested_rank: { id: number } | null
  relation: { id: number; result: string | null } | null
  to_check: string[]
}
interface Ficha extends Linha {
  emails: string[]
  rank: unknown
  duplicates: { pairs: { id: number }[]; hidden: number }
}
interface Par {
  records: { code: string; names: string[]; has_account: boolean; says: { emails: string[] } }[]
}
/** A registration that waits, and the robot it is about. */
interface Caso {
  pessoa: Pessoa
  linha: Linha
}

const ehRobo = (email: string): boolean => email.endsWith('@robos.invalid')

export class Rh {
  readonly #cena: Cena
  readonly #duas: Sessao[]
  #cargo: number | null = null

  constructor(cena: Cena) {
    this.#cena = cena
    this.#duas = cena.plano.rh.map((conta) => new Sessao(cena, conta, false))
  }

  async entrar(): Promise<void> {
    await Promise.all(this.#duas.map((s) => s.entrar()))
    const { dados } = await this.#duas[0]!.pedir<{ programs: { id: string; ranks: { id: number }[] }[] }>('RH: abrir', 'GET', 'manage/volunteers/programs')
    this.#cargo = dados.programs.find((p) => p.id === this.#cena.programa)?.ranks[0]?.id ?? null
  }

  sair(): void {
    this.#duas.forEach((s) => s.sair())
  }

  /** Goes through everybody of `quem` who waits for HR, the two robots sharing the work. */
  async trabalhar(quem: readonly Pessoa[]): Promise<void> {
    // Everybody's answer, also of who was approved years ago: without it they cannot have a place.
    await this.#avaliarEquipes(await this.#listar(quem, { relation: 'aguarda' }))
    await this.#resolverDuplicatas(await this.#esperando(quem))
    const casos = await this.#esperando(quem) // Read again: joining two records changes the lists.
    const juntos = casos.filter((c) => c.pessoa.rh.os_dois_juntos)
    await this.#aprovarEmLote(casos.filter((c) => c.pessoa.rh.decisao === 'aprovar' && !juntos.includes(c) && c.linha.to_check.length === 0))
    await this.#dividir(casos.filter((c) => !juntos.includes(c) && (c.pessoa.rh.decisao !== 'aprovar' || c.linha.to_check.length > 0)), (s, c) => this.#decidir(s, c))
    for (const caso of juntos) await this.#osDoisJuntos(caso)
  }

  /** After the person answered what was asked. */
  async aprovarQuemVoltou(quem: readonly Pessoa[]): Promise<void> {
    const voltaram = await this.#esperando(quem)
    await this.#avaliarEquipes(voltaram)
    await this.#dividir(voltaram, async (s, c) => {
      const ficha = await this.#abrir(s, c)
      if (ficha !== null) await this.#aprovar(s, ficha)
    })
  }

  // ---- The lists -------------------------------------------------------------

  #esperando(quem: readonly Pessoa[]): Promise<Caso[]> {
    return this.#listar(quem, { state: 'em_analise' })
  }

  async #listar(quem: readonly Pessoa[], filtro: Record<string, string>): Promise<Caso[]> {
    const nossas = new Map(quem.map((p) => [p.nome, p]))
    const casos: Caso[] = []
    for (let page = 1, pages = 1; page <= pages; page++) {
      const { dados } = await this.#duas[0]!.pedir<{ items: Linha[]; pages: number }>('RH: ver a lista', 'POST', this.#url('registrations'), { filters: { text: '@robos.invalid', ...filtro }, page })
      pages = dados.pages
      for (const linha of dados.items) {
        const pessoa = nossas.get(linha.name)
        if (pessoa !== undefined) casos.push({ pessoa, linha })
      }
    }
    return casos
  }

  /** The whole record; null when it is not only a robot's, and then nobody touches it. */
  async #abrir(s: Sessao, { linha }: Caso): Promise<Ficha | null> {
    const { dados } = await s.pedir<Ficha>('RH: abrir uma ficha', 'GET', `${this.#url('registration')}&id=${linha.id}`)
    if (dados.emails.length > 0 && dados.emails.every(ehRobo) && dados.duplicates.hidden === 0) return dados
    this.#cena.diario.surpresa(s.conta, 'RH: abrir uma ficha', 'uma ficha não era só de robô, e ninguém mexeu nela')
    return null
  }

  // ---- Answers about teams ---------------------------------------------------

  async #avaliarEquipes(casos: Caso[]): Promise<void> {
    const faltam = casos.filter((c) => c.pessoa.rh.equipe !== null && c.linha.relation !== null && c.linha.relation.result === null)
    // The simple ones together, as the page offers; the others one by one.
    await emFila(lotes(faltam.filter((c) => c.pessoa.rh.equipe === 'sem_impedimento'), 50), 1, async (lote) => {
      const items = lote.map(({ linha }) => ({ id: linha.id, relation: linha.relation!.id }))
      const { dados } = await this.#duas[0]!.pedir<{ results: { marked: boolean }[] }>('RH: marcar "sem impedimento" em lote', 'POST', this.#url('relations/clear'), { items })
      dados.results.forEach((r) => this.#cena.diario.feito(r.marked ? 'equipes: sem impedimento' : 'equipes: não marcadas no lote'))
    })
    const atividades = (await this.#duas[0]!.pedir<{ activities: { id: number }[] }>('RH: ver as atividades', 'GET', this.#url('relations/activities'))).dados.activities
    await this.#dividir(faltam.filter((c) => c.pessoa.rh.equipe !== 'sem_impedimento'), async (s, { pessoa, linha }) => {
      const result = pessoa.rh.equipe!
      // Half of the activities: barred from only one, the selection would hardly ever try to put them there, and the rule would prove nothing.
      const fora = atividades.filter((_, i) => i % 2 === pessoa.numero % 2).map((a) => a.id)
      const restricoes = result === 'restrito' ? { teams: ['Equipe Inventada'], activities: fora } : {}
      await s.pedir('RH: avaliar a resposta sobre equipes', 'POST', this.#url('registration/evaluate-relation'), { id: linha.id, relation: linha.relation!.id, seen: null, result, reason: `${NOTA_INTERNA}: motivo inventado (${result})`, ...restricoes })
      this.#cena.diario.feito(`equipes: ${result}`)
    })
  }

  // ---- Duplicates ------------------------------------------------------------

  async #resolverDuplicatas(casos: Caso[]): Promise<void> {
    await emFila(casos.filter((c) => c.pessoa.chegada === 'repetida'), 1, async (caso) => {
      const s = this.#duas[0]!
      for (const { id } of (await this.#abrir(s, caso))?.duplicates.pairs ?? []) {
        const { dados } = await s.pedir<Par>('RH: comparar duas fichas', 'GET', `${this.#url('duplicate')}&pair=${id}`)
        const [uma, outra] = dados.records
        const saoRobos = dados.records.every((r) => r.names.every((nome) => nome === caso.pessoa.nome) && r.says.emails.length > 0)
        if (!saoRobos) {
          this.#cena.diario.surpresa(s.conta, 'RH: comparar duas fichas', 'uma das duas não era de robô, e ninguém mexeu nelas')
          continue
        }
        // The one with the account stays: it is the one the person is using.
        await s.pedir('RH: juntar duas fichas', 'POST', this.#url('duplicate/decide'), { pair: id, decision: 'same', stays: (uma!.has_account ? uma : outra)!.code })
        this.#cena.diario.feito('duplicatas juntadas')
      }
    })
  }

  // ---- Decisions -------------------------------------------------------------

  async #aprovarEmLote(casos: Caso[]): Promise<void> {
    await emFila(lotes(casos, 50), 1, async (lote) => {
      const { dados } = await this.#duas[1]!.pedir<{ results: { approved: boolean }[] }>('RH: aprovar em lote', 'POST', this.#url('registrations/approve'), { items: lote.map(({ linha }) => ({ id: linha.id, sent_at: linha.sent_at })) })
      dados.results.forEach((r) => this.#cena.diario.feito(r.approved ? 'aprovados' : 'não aprovados no lote'))
    })
  }

  async #decidir(s: Sessao, caso: Caso): Promise<void> {
    const { decisao } = caso.pessoa.rh
    if (decisao === 'deixar') return
    const ficha = await this.#abrir(s, caso)
    if (ficha === null) return
    const { id } = ficha
    if (ficha.cpf === 'em_conflito') {
      const r = await this.#aprovar(s, ficha, [200, 409, 422])
      this.#cena.diario.conferir('cpf_de_outro', caso.pessoa.conta, 'RH: aprovar', r.status !== 200, 'foi aprovada')
      if (r.status === 200) return
    }
    if (decisao === 'recusar') {
      await s.pedir('RH: recusar', 'POST', this.#url('registration/refuse'), { id, seen: visto(ficha), message: 'Recado de teste: não foi possível aprovar.', note: `${NOTA_INTERNA}: recusa inventada` })
      this.#cena.diario.feito('recusados')
    } else if (decisao === 'perguntar') {
      await s.pedir('RH: pedir informação', 'POST', this.#url('registration/ask'), { id, seen: visto(ficha), message: 'Recado de teste: confira os seus dados.', note: `${NOTA_INTERNA}: pergunta inventada` })
      this.#cena.diario.feito('devolvidos para a pessoa corrigir')
    } else {
      await this.#aprovar(s, ficha)
    }
  }

  async #aprovar(s: Sessao, ficha: Ficha, aceitos = [200]): Promise<Resposta<unknown>> {
    const r = await s.pedir('RH: aprovar', 'POST', this.#url('registration/approve'), { id: ficha.id, seen: visto(ficha), rank_id: ficha.rank === null ? (ficha.suggested_rank?.id ?? this.#cargo) : null, without_cpf: ficha.cpf === 'nao_tem' }, aceitos)
    if (r.status === 200) this.#cena.diario.feito('aprovados')
    return r
  }

  /** Both have the same page open and press at the same moment. */
  async #osDoisJuntos(caso: Caso): Promise<void> {
    const ficha = await this.#abrir(this.#duas[0]!, caso)
    if (ficha === null) return
    const respostas = await Promise.all(this.#duas.map((s) => this.#aprovar(s, ficha, [200, 409])))
    const valeram = respostas.filter((r) => r.status === 200).length
    this.#cena.diario.conferir('um_decide', caso.pessoa.conta, 'RH: aprovar ao mesmo tempo', valeram === 1, `valeram ${valeram} decisões`)
  }

  // ---- Help ------------------------------------------------------------------

  #url(caminho: string): string {
    return `manage/volunteers/${caminho}?prog=${this.#cena.programa}`
  }

  /** Half for each robot, both working at once. */
  async #dividir(casos: Caso[], fazer: (s: Sessao, caso: Caso) => Promise<void>): Promise<void> {
    await Promise.all(this.#duas.map((s, i) => emFila(casos.filter((_, n) => n % 2 === i), 1, (caso) => fazer(s, caso))))
  }
}

/** What was on the screen. If it changed since, the system must do nothing. */
const visto = (f: Linha) => ({ state: f.state, sent_at: f.sent_at })

function lotes<T>(lista: T[], tamanho: number): T[][] {
  return Array.from({ length: Math.ceil(lista.length / tamanho) }, (_, i) => lista.slice(i * tamanho, (i + 1) * tamanho))
}
