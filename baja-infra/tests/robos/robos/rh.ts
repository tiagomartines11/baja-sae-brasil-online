/**
 * The two HR robots: read the answers about teams, solve duplicates,
 * approve, ask or refuse, and look at photos. What they do about the whole
 * event is in selecao.ts and alocacao.ts. On the test stack there is a
 * third, who may also read sensitive answers, and must find none to read.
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
import { MOTIVO } from './minha-foto.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao, type Resposta } from './sessao.ts'

interface Linha {
  id: number
  name: string
  state: string
  sent_at: string | null
  /** 'de_novo': HR checked this number with somebody else, and the person was asked for theirs. */
  cpf: string
  suggested_rank: { id: number } | null
  relation: { id: number; is_waiting: boolean; result: string | null } | null
  to_check: string[]
}
interface Ficha extends Linha {
  emails: string[]
  rank: unknown
  cpf_typed_by_others: boolean
  photo: { photo: string | null } | null
  signups: { id: number; has_sensitive_answers: boolean }[]
  duplicates: { pairs: { id: number }[]; hidden: number }
}
interface Par {
  /** Not null while the person has not confirmed yet. */
  waiting: { state: string } | null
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
  readonly #leitor: Sessao | null
  #cargo: number | null = null

  constructor(cena: Cena) {
    this.#cena = cena
    this.#duas = cena.plano.rh.map((conta) => new Sessao(cena, conta, false))
    this.#leitor = cena.plano.leitor === null ? null : new Sessao(cena, cena.plano.leitor, false)
  }

  async entrar(): Promise<void> {
    await Promise.all(this.#todas.map((s) => s.entrar()))
    this.#cargo = (await this.#programa(this.#duas[0]!))?.ranks[0]?.id ?? null
    // Without the permission it would also be refused, and that would prove nothing about places.
    if (this.#leitor !== null && !(await this.#programa(this.#leitor))?.may_read_sensitive) this.#leitor.parar('RH: abrir', 'quem devia poder ler as respostas sigilosas não pode')
  }

  sair(): void {
    this.#todas.forEach((s) => s.sair())
  }

  /** Who may read sensitive answers. Null on staging. */
  get leitor(): Sessao | null {
    return this.#leitor
  }

  /** For what is about the whole round: selecao.ts and alocacao.ts. */
  get duas(): readonly Sessao[] {
    return this.#duas
  }

  get #todas(): Sessao[] {
    return this.#leitor === null ? this.#duas : [...this.#duas, this.#leitor]
  }

  async #programa(s: Sessao): Promise<{ id: string; may_read_sensitive: boolean; ranks: { id: number }[] } | undefined> {
    const { dados } = await s.pedir<{ programs: { id: string; may_read_sensitive: boolean; ranks: { id: number }[] }[] }>('RH: abrir', 'GET', 'manage/volunteers/programs')
    return dados.programs.find((p) => p.id === this.#cena.programa)
  }

  /**
   * Goes through everybody of `quem` who waits for HR, the two robots sharing the work.
   *
   * @param confirmar what a person does who is asked, by e-mail, whether an old record is theirs
   */
  async trabalhar(quem: readonly Pessoa[], confirmar: (p: Pessoa) => Promise<unknown>): Promise<void> {
    // Everybody's answer, also of who was approved years ago: without it they cannot have a place.
    const esperam = await this.#listar(quem, { relation: 'aguarda' })
    this.#quemEspera(quem, esperam)
    await this.#avaliarEquipes(esperam)
    await this.#resolverDuplicatas(await this.#esperando(quem), confirmar)
    await this.#conferirCpfs(quem)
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

  /**
   * The photos of a few are not good: they are removed, with a reason that the person reads.
   *
   * @returns the people, each with the code the photo had
   */
  async tirarFotos(quem: readonly Pessoa[]): Promise<Map<Pessoa, string>> {
    const tiradas = new Map<Pessoa, string>()
    for (const caso of await this.#listar(quem, {})) {
      const s = this.#duas[0]!
      const ficha = await this.#abrir(s, caso)
      const photo = ficha?.photo?.photo
      if (ficha === null || typeof photo !== 'string') continue
      const tirar = (qual: string, aceitos: number[]): Promise<Resposta<unknown>> => s.pedir('RH: retirar uma foto', 'POST', this.#url('registration/remove-photo'), { id: ficha.id, photo: qual, reason: MOTIVO }, aceitos)
      // The page was open since before the person changed the photo: the new one, which nobody of HR saw, must stay.
      const r = await tirar('0'.repeat(32), [200, 409])
      this.#cena.diario.conferir('foto_retirada', caso.pessoa.conta, 'RH: retirar uma foto que já mudou', r.status === 409, 'tirou uma foto que ninguém do RH viu')
      await tirar(photo, [200])
      this.#cena.diario.feito('fotos retiradas pelo RH')
      tiradas.set(caso.pessoa, photo)
    }
    return tiradas
  }

  /**
   * Before the selection. Nobody has a place yet, so there is no answer about food for HR to read:
   * not for these two, and not for who may read those of the people who have one.
   */
  async tentarLerComida(quem: readonly Pessoa[]): Promise<void> {
    if (!this.#cena.pede.comida) return
    // Twenty-five are enough, and far from the limit of reads per minute.
    await emFila((await this.#listar(quem, {})).slice(0, 25), 1, async (caso) => {
      // Only who may read the answers would be told that there are some.
      const ficha = await this.#abrir(this.#leitor ?? this.#duas[1]!, caso)
      for (const inscricao of ficha?.signups ?? []) {
        this.#cena.diario.conferir('comida_fechada', caso.pessoa.conta, 'RH: abrir uma ficha', !inscricao.has_sensitive_answers, 'a ficha oferece ler a resposta')
        for (const s of this.#todas.slice(1)) {
          const { status } = await s.pedir('RH: tentar ler a resposta sobre comida', 'POST', this.#url('registration/read-answers'), { id: ficha!.id, signup: inscricao.id, purpose: 'teste com robôs' }, [200, 403])
          this.#cena.diario.conferir('comida_fechada', caso.pessoa.conta, 'RH: tentar ler a resposta sobre comida', status === 403, `resposta ${status}, e devia ser 403`)
        }
      }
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
  async #abrir(s: Sessao, { pessoa, linha }: Caso): Promise<Ficha | null> {
    const { dados } = await s.pedir<Ficha>('RH: abrir uma ficha', 'GET', `${this.#url('registration')}&id=${linha.id}`)
    if (dados.emails.length > 0 && dados.emails.every(ehRobo) && dados.duplicates.hidden === 0) {
      await this.#verFoto(s, pessoa, dados.photo?.photo ?? null)
      return dados
    }
    this.#cena.diario.surpresa(s.conta, 'RH: abrir uma ficha', 'uma ficha não era só de robô, e ninguém mexeu nela')
    return null
  }

  /** HR's page shows the photo. It must be the one that this person sent. */
  async #verFoto(s: Sessao, { conta }: Pessoa, codigo: string | null): Promise<void> {
    if (codigo === null) return
    const { diario, fotos } = this.#cena
    const { status, veio } = await s.abrirFoto('RH: ver a foto', codigo, 'large')
    diario.conferir('foto_certa', conta, 'RH: ver a foto', veio === 'image/jpeg' && fotos.get(codigo) === conta, veio === 'image/jpeg' ? 'a foto não é a que ela mandou' : `resposta ${status}, e não veio uma foto`)
  }

  // ---- Answers about teams ---------------------------------------------------

  /** "Não" needs nobody to read it. Unless it came after a "sim": then HR has to know. */
  #quemEspera(quem: readonly Pessoa[], esperam: Caso[]): void {
    const { diario } = this.#cena
    const naLista = new Set(esperam.map((c) => c.pessoa))
    for (const p of quem) {
      if (p.equipe.trocou) diario.conferir('sim_vira_nao', p.conta, 'RH: ver quem espera', naLista.has(p), 'não está na lista de quem espera')
      else if (p.equipe.texto === null) diario.conferir('nao_sem_espera', p.conta, 'RH: ver quem espera', !naLista.has(p), 'está na lista de quem espera')
    }
  }

  async #avaliarEquipes(casos: Caso[]): Promise<void> {
    const faltam = casos.filter((c) => c.pessoa.rh.equipe !== null && c.linha.relation?.is_waiting === true)
    // The simple ones together, as the page offers; the others one by one.
    await emFila(lotes(faltam.filter((c) => c.pessoa.rh.equipe === 'sem_impedimento'), 50), 1, async (lote) => {
      const items = lote.map(({ linha }) => ({ id: linha.id, relation: linha.relation!.id }))
      const { dados } = await this.#duas[0]!.pedir<{ results: { marked: boolean }[] }>('RH: marcar "sem impedimento" em lote', 'POST', this.#url('relations/clear'), { items })
      dados.results.forEach((r) => this.#cena.diario.feito(r.marked ? 'equipes: sem impedimento' : 'equipes: não marcadas no lote'))
    })
    const atividades = (await this.#duas[0]!.pedir<{ activities: { id: number; name: string }[] }>('RH: ver as atividades', 'GET', this.#url('relations/activities'))).dados.activities
    await this.#dividir(faltam.filter((c) => c.pessoa.rh.equipe !== 'sem_impedimento'), async (s, { pessoa, linha }) => {
      const result = pessoa.rh.equipe!
      const fora = atividades.filter((_, i) => i % 2 === pessoa.numero % 2)
      const restricoes = result === 'restrito' ? { teams: ['Equipe Inventada'], activities: fora.map((a) => a.id) } : {}
      if (result === 'restrito') pessoa.rh.longe_de = fora.map((a) => a.name)
      await s.pedir('RH: avaliar a resposta sobre equipes', 'POST', this.#url('registration/evaluate-relation'), { id: linha.id, relation: linha.relation!.id, seen: null, result, reason: `${NOTA_INTERNA}: motivo inventado (${result})`, ...restricoes })
      this.#cena.diario.feito(`equipes: ${result}`)
    })
  }

  // ---- Duplicates ------------------------------------------------------------

  /**
   * "É a mesma pessoa". The old record has an address of its own, so the system
   * asks there first: the two are still two until the person opens that link.
   */
  async #resolverDuplicatas(casos: Caso[], confirmar: (p: Pessoa) => Promise<unknown>): Promise<void> {
    await emFila(casos.filter((c) => c.pessoa.chegada === 'repetida'), 1, async (caso) => {
      const s = this.#duas[0]!
      const { conta } = caso.pessoa
      for (const { id } of (await this.#abrir(s, caso))?.duplicates.pairs ?? []) {
        const { dados } = await s.pedir<Par>('RH: comparar duas fichas', 'GET', `${this.#url('duplicate')}&pair=${id}`)
        const [uma, outra] = dados.records
        const saoRobos = dados.records.every((r) => r.names.every((nome) => nome === caso.pessoa.nome) && r.says.emails.length > 0)
        if (!saoRobos) {
          this.#cena.diario.surpresa(s.conta, 'RH: comparar duas fichas', 'uma das duas não era de robô, e ninguém mexeu nelas')
          continue
        }
        // The one with the account stays: it is the one the person is using.
        const { dados: resposta } = await s.pedir<{ waits_for_person: boolean }>('RH: juntar duas fichas', 'POST', this.#url('duplicate/decide'), { pair: id, decision: 'same', stays: (uma!.has_account ? uma : outra)!.code })
        const espera = (await s.pedir<Par>('RH: comparar duas fichas', 'GET', `${this.#url('duplicate')}&pair=${id}`, undefined, [200, 403])).dados.waiting
        this.#cena.diario.conferir('uniao_confirmada', conta, 'RH: juntar duas fichas', resposta.waits_for_person && Boolean(espera), 'foram juntadas sem perguntar à pessoa')
        await confirmar(caso.pessoa)
        const sobraram = (await this.#abrir(s, caso))?.duplicates.pairs.some((par) => par.id === id)
        this.#cena.diario.conferir('uniao_confirmada', conta, 'RH: ver a ficha depois do "Sou eu"', sobraram === false, 'a pessoa confirmou, e as fichas continuam separadas')
        this.#cena.diario.feito('duplicatas juntadas')
      }
    })
  }

  /**
   * Two people typed the same CPF, and HR sees that in both records. HR checks
   * the document of the one it belongs to. The other loses the number, and is
   * asked for their own.
   */
  async #conferirCpfs(quem: readonly Pessoa[]): Promise<void> {
    const s = this.#duas[0]!
    for (const errada of quem.filter((p) => p.faz.usa_cpf_de !== null)) {
      const dona = quem.find((p) => p.conta === errada.faz.usa_cpf_de)
      if (dona === undefined) continue
      const casos = await this.#listar([dona, errada], {})
      const [daDona, daErrada] = [dona, errada].map((p) => casos.find((c) => c.pessoa === p))
      if (daDona === undefined || daErrada === undefined) continue
      const conferir = (caso: Caso, valeu: boolean, como: string): boolean => this.#cena.diario.conferir('cpf_da_dona', caso.pessoa.conta, 'RH: conferir um CPF que duas pessoas digitaram', valeu, como)
      for (const caso of [daDona, daErrada]) conferir(caso, (await this.#abrir(s, caso))?.cpf_typed_by_others === true, 'a ficha não disse que mais alguém digitou este CPF')

      const { dados } = await s.pedir<{ others_asked_again: number }>('RH: conferir a identidade', 'POST', this.#url('registration/check-identity'), { id: daDona.linha.id, means: 'presencial', cpf: dona.cpf })
      conferir(daErrada, dados.others_asked_again === 1 && (await this.#abrir(s, daErrada))?.cpf === 'de_novo', 'continuou com o CPF da outra')
      errada.rh.pede_cpf = true
      // Now it cannot be checked with the other one too.
      const { status } = await s.pedir('RH: conferir a identidade', 'POST', this.#url('registration/check-identity'), { id: daErrada.linha.id, means: 'presencial', cpf: dona.cpf }, [200, 409, 422])
      conferir(daErrada, status !== 200, 'o mesmo CPF foi conferido com duas pessoas')
      this.#cena.diario.feito('CPFs digitados por duas pessoas, e conferidos com uma')
    }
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
