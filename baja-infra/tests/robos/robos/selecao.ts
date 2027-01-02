/**
 * HR chooses who comes: the demand, the rules, the selection approved by two
 * people, the result, and the waitlist. All of it on HR's pages.
 *
 * At each step the robots also try what must be refused. temporada.ts looks,
 * between the steps, at what each volunteer can read.
 */
import { NOTA_INTERNA } from './cena.ts'
import type { Lider } from './lideranca.ts'
import { HORAS, PEDIDOS, diferentes, limite, linha, regras, umDia, type Linha, type Opcoes } from './necessidade.ts'
import { PODE_RECUSAR, type Inscrito, type Rodada } from './rodada.ts'
import { Sessao } from './sessao.ts'

/** Somebody in a run of the selection. The mark says what was on the screen. */
interface Candidato {
  id: number
  name: string
  result: string
  blocks: string[]
  mark: string
}
/** The newest run, as its page has it. */
interface Resultado {
  id: number
  state: string
  mark: string
}
interface Vaga {
  line: number
  day: string
  missing: number
  fit: number
}
interface QuemCabe {
  id: number
  name: string
  warnings: string[]
  needs_confirmation: boolean
}
type Decisao = 'selecionar' | 'concorrer' | 'espera' | 'nao_elegivel'

/** Enough to see that calling works, without filling every place. */
const CHAMADAS = 10

export class Selecao {
  readonly #r: Rodada
  #opcoes!: Opcoes
  /** Who leads the first activity; null: nobody could. */
  lider: Lider | null = null

  constructor(rodada: Rodada) {
    this.#r = rodada
  }

  // ---- Step 1: from the demand to an approved selection. Nobody may notice ----

  async escolher(): Promise<void> {
    const r = this.#r
    const inscritos = (await r.pessoas()).filter((p) => p.estado === 'inscrito')
    await this.#ajustes(limite(inscritos.length))
    await this.#demanda(limite(inscritos.length))
    await this.#lider(inscritos)
    await this.#regras()
    await this.#pedidosDeChefes(inscritos)

    let selecao = await this.#rodar()
    await this.#discordar(selecao)
    await this.#aprovarADois()

    // The demand changes after the approval: what was approved is not what the event needs any more.
    await this.#escrever(linha([this.#opcoes.activities[0]!.id], this.#opcoes.days[0]!))
    const recusou = await r.recusa('publicar com a aprovação velha', 'round/publish', { name: r.nome, seen: await this.#numeros() }, r.outra)
    r.conferir('aprovacao_cai', 'publicar com a aprovação velha', recusou, 'foi publicado')
    selecao = await this.#rodar(selecao.id)
    await this.#aprovarADois()

    // HR does not want this one. Until the result is out, they must not notice either.
    const recusado = (await r.pessoas()).find((p) => p.estado === 'selecionado' && p.pessoa.rh.equipe !== 'restrito')
    if (recusado === undefined) return r.uma.parar('RH: aprovar a seleção', 'ninguém foi selecionado')
    await r.mandar('recusar uma pessoa', 'round/people/decide', { person: recusado.id, to: 'recusado', seen: recusado.estado, reason: `${NOTA_INTERNA}: recusa inventada` })
    r.feito('recusados na seleção')
  }

  async #ajustes(limite: number): Promise<void> {
    const r = this.#r
    const { linked_event } = await r.ler<{ linked_event: string | null }>('abrir a rodada', 'round')
    await r.mandar('escolher a competição', 'round/event', { seen: linked_event, event: r.cena.competicao })
    const antes = await r.ler<{ hours: unknown; limit: number | null; approvals: number }>('abrir os ajustes', 'round/settings')
    await r.mandar('mudar as horas de um dia normal', 'round/hours', { seen: antes.hours, hours: HORAS })
    await r.mandar('mudar o limite de pessoas', 'round/limit', { seen: antes.limit, limit: limite })
    await r.mandar('mudar as aprovações', 'round/approvals', { seen: antes.approvals, approvals: 2 })
  }

  /** One day written by hand and copied to the others, as the page offers, and then what is different. */
  async #demanda(limite: number): Promise<void> {
    const r = this.#r
    this.#opcoes = await r.ler<Opcoes>('abrir a demanda', 'round/demand')
    const { days } = this.#opcoes
    const doDia: number[] = []
    for (const l of umDia(this.#opcoes, limite)) doDia.push(await this.#escrever(l))
    if (days.length > 1) {
      const { dados } = await r.mandar<{ lines: unknown[] }>('copiar a demanda para os outros dias', 'round/demand/copy', { lines: doDia, days: days.slice(1) })
      r.feito('linhas da demanda', dados.lines.length)
    }
    for (const l of diferentes(this.#opcoes)) await this.#escrever(l)
  }

  /** @returns the number of the line */
  async #escrever(data: Linha): Promise<number> {
    const { dados } = await this.#r.mandar<{ lines: { id: number }[] }>('escrever a demanda', 'round/demand/save', { line: null, data })
    this.#r.feito('linhas da demanda')
    return dados.lines[0]!.id
  }

  /** A volunteer leads the first activity: they write its demand, on their own account, and nobody else's. */
  async #lider(inscritos: Inscrito[]): Promise<void> {
    const r = this.#r
    const [sua, alheia] = this.#opcoes.activities.filter((a) => a.parent === null)
    const quem = inscritos.map((i) => i.pessoa).find((p) => p.rh.decisao === 'aprovar' && !p.faz.usa_cpf_de)
    if (sua === undefined || quem === undefined) return
    const { dados } = await r.mandar<{ people: { person: number; name: string }[] }>('procurar quem vai liderar', 'round/leaders/find', { text: quem.nome }, r.uma)
    const achada = dados.people.find((p) => p.name === quem.nome)
    if (achada === undefined) return // Their registration waits: HR cannot choose them.
    await r.mandar('nomear quem lidera uma atividade', 'round/leaders/appoint', { activity: sua.id, person: achada.person })
    r.feito('líderes de atividade')
    this.lider = { pessoa: quem, id: achada.person, atividade: sua.id }

    const lider = new Sessao(r.cena, quem.conta, true)
    try {
      await lider.entrar()
      const tentar = async (atividade: number): Promise<number> =>
        (await lider.pedir('líder: escrever a demanda', 'POST', `manage/volunteers/round/demand/save?prog=${r.cena.programa}&activity=${sua.id}`, { round: r.id, line: null, data: linha([atividade], this.#opcoes.days[0]!) }, PODE_RECUSAR)).status
      const naSua = await tentar(sua.id)
      r.conferir('lider_no_seu', 'líder: escrever a demanda da sua atividade', naSua === 200, `resposta ${naSua}`, quem.conta)
      if (alheia === undefined) return
      const naAlheia = await tentar(alheia.id)
      r.conferir('lider_no_seu', 'líder: escrever a demanda de outra atividade', naAlheia !== 200, 'foi aceita', quem.conta)
    } finally {
      lider.sair()
    }
  }

  /** One writes them, the other reads and publishes. */
  async #regras(): Promise<void> {
    const r = this.#r
    const { draft, published } = await r.ler<{ draft: { mark: string } | null; published: { mark: string } | null }>('abrir as regras', 'round/rules')
    const salvas = await r.mandar<{ draft: { mark: string } }>('escrever as regras', 'round/rules', { seen: (draft ?? published)?.mark ?? null, rules: regras(this.#opcoes.days) })
    await r.mandar('publicar as regras', 'round/rules/publish', { seen: salvas.dados.draft.mark }, r.outra)
  }

  /** One request more than the rules accept. */
  async #pedidosDeChefes(inscritos: Inscrito[]): Promise<void> {
    const r = this.#r
    for (const [i, { pessoa }] of inscritos.slice(0, PEDIDOS + 1).entries()) {
      const { dados } = await r.mandar<{ people: { signup: number; name: string }[] }>('procurar quem um chefe pediu', 'round/requests/find', { text: pessoa.nome })
      const signup = dados.people.find((p) => p.name === pessoa.nome)?.signup
      if (signup === undefined) r.uma.parar('RH: procurar quem um chefe pediu', 'está inscrita, e não apareceu')
      const recusou = await r.recusa('anotar o pedido de um chefe', 'round/requests/add', { signup, asked_by: 'Chefe inventado', reason: `${NOTA_INTERNA}: pedido inventado` })
      r.conferir('limite_de_pedidos', 'anotar o pedido de um chefe', recusou === (i >= PEDIDOS), recusou ? 'foi recusado, e cabia' : 'foi aceito, e passava do limite', pessoa.conta)
    }
  }

  /** Runs it, and decides about everybody the system would not decide about alone. */
  async #rodar(anterior: number | null = null): Promise<Resultado> {
    const r = this.#r
    await r.pessoas() // A real person may have signed up meanwhile.
    const { dados } = await r.mandar<{ selection: Resultado }>('rodar a seleção', 'round/selection/run', { seen: anterior })
    const { selection } = dados
    r.feito('seleções rodadas')
    const duvidas = await this.#com(selection.id, 'decidir')
    if (duvidas.length === 0) return selection
    r.conferir('decidir_antes', 'aprovar com alguém por decidir', await r.recusa('aprovar a seleção', 'round/selection/approve', { selection: selection.id, mark: selection.mark }), 'foi aprovada')

    // Without an approved registration, or an evaluated answer about teams, nobody can give them a place: only the waitlist.
    const presos = duvidas.filter(estaPreso)
    for (const c of presos) {
      for (const decisao of ['selecionar', 'concorrer'] as const) {
        const recusou = await r.recusa(`decidir "${decisao}"`, 'round/selection/decide', this.#decisao(selection.id, [c], decisao))
        r.conferir('sem_atalho', `decidir "${decisao}"`, recusou, 'foi aceito', r.robo(c.name)!.conta)
      }
    }
    await this.#decidir(selection.id, presos, 'espera')
    await this.#decidir(selection.id, duvidas.filter((c) => !estaPreso(c)), 'concorrer')
    return selection
  }

  /** HR does not agree with everything: somebody comes in, somebody goes out, and a rule is set aside for a third. */
  async #discordar({ id }: Resultado): Promise<void> {
    const livres = (await this.#com(id, 'lista_de_espera')).filter((c) => c.blocks.length === 0)
    // Somebody kept away from some activities, when there is one: with few robots, maybe none of them would get a place.
    const restrita = (c: Candidato): boolean => this.#r.robo(c.name)?.rh.equipe === 'restrito'
    const entra = livres.find(restrita) ?? livres.at(-1)
    await this.#decidir(id, entra === undefined ? [] : [entra], 'selecionar')
    await this.#decidir(id, (await this.#com(id, 'selecionado')).filter((c) => !restrita(c)).slice(0, 1), 'nao_elegivel', 1)
    const pelaRegra = (await this.#com(id, 'nao_elegivel')).filter((c) => c.blocks.length === 1 && c.blocks[0] === 'regra')
    await this.#decidir(id, pelaRegra.slice(0, 1), 'concorrer')
  }

  async #aprovarADois(): Promise<void> {
    const r = this.#r
    const { id, mark } = await this.#agora()
    const aprovar = async (quem: Sessao): Promise<string | null> => {
      const { status, dados } = await r.mandar<{ selection: Resultado }>('aprovar a seleção', 'round/selection/approve', { selection: id, mark }, quem, PODE_RECUSAR)
      return status === 200 ? dados.selection.state : null
    }
    r.conferir('aprovacao_a_dois', 'primeira aprovação', (await aprovar(r.uma)) === 'proposta', 'foi recusada, ou valeu com uma pessoa só')
    r.conferir('aprovacao_a_dois', 'a mesma pessoa aprovar outra vez', (await aprovar(r.uma)) !== 'aprovada', 'valeu com uma pessoa só')
    r.conferir('aprovacao_a_dois', 'segunda aprovação', (await aprovar(r.outra)) === 'aprovada', 'não valeu com duas pessoas')
  }

  // ---- Step 2: everybody can read it --------------------------------------------

  async publicar(): Promise<void> {
    const r = this.#r
    const seen = await this.#numeros()
    await r.pessoas()
    r.conferir('publica_uma_vez', 'publicar com o nome errado', await r.recusa('publicar o resultado', 'round/publish', { name: `${r.nome} errado`, seen }, r.outra), 'foi publicado')
    await r.mandar('publicar o resultado', 'round/publish', { name: r.nome, seen }, r.outra)
    r.conferir('publica_uma_vez', 'publicar de novo', await r.recusa('publicar o resultado', 'round/publish', { name: r.nome, seen }), 'foi aceito')

    const estados = [...(await r.estados()).values()]
    const quantos = (estado: string): number => estados.filter((e) => e === estado).length
    // Who had no result yet goes to the waitlist when it is published.
    const certa = seen.selected === quantos('selecionado') && seen.waitlist + seen.no_result === quantos('lista_de_espera') && seen.not_eligible === quantos('nao_elegivel') && seen.refused === quantos('recusado')
    r.conferir('previa_certa', 'ler a prévia e publicar', certa, 'a prévia dizia outros números')
    r.feito('selecionados', quantos('selecionado'))
    r.feito('na lista de espera', quantos('lista_de_espera'))
    r.feito('não elegíveis', quantos('nao_elegivel'))
  }

  #numeros(): Promise<Record<'selected' | 'waitlist' | 'not_eligible' | 'refused' | 'no_result', number>> {
    return this.#r.ler<{ counts: Record<'selected' | 'waitlist' | 'not_eligible' | 'refused' | 'no_result', number> }>('ver o que vai ser publicado', 'round/publication').then((p) => p.counts)
  }

  // ---- Step 3: somebody left, and the waitlist fills the places --------------------

  async chamar(): Promise<void> {
    const r = this.#r
    await this.#oUltimoLugar() // First: with few robots, afterwards there may not be two who can do the same work.
    for (let n = 0; n < CHAMADAS; n++) {
      const { limit, with_place, open } = await this.#espera()
      if (limit !== null && with_place >= limit) break
      const vaga = await this.#vagaQueAlguemPreenche(open)
      if (vaga === null) break
      await this.#chamar(vaga.quem, vaga.line, r.uma, [200])
      r.feito('chamados da lista de espera')
    }
  }

  #espera(): Promise<{ limit: number | null; with_place: number; open: Vaga[] }> {
    return this.#r.ler('ver a lista de espera', 'round/waitlist')
  }

  /** An open line, and the first on the waitlist who may have it. */
  async #vagaQueAlguemPreenche(abertas: Vaga[]): Promise<{ line: number; quem: QuemCabe } | null> {
    for (const { line, fit } of abertas) {
      const quem = fit > 0 ? (await this.#livresPara(line))[0] : undefined
      if (quem !== undefined) return { line, quem }
    }
    return null
  }

  /** Who on the waitlist fits this line, without whom nobody may call yet. */
  async #livresPara(line: number): Promise<QuemCabe[]> {
    const livres = await this.#livres()
    return (await this.#r.lista<QuemCabe>('ver quem cabe em um lugar', 'round/waitlist/people', { line })).filter((c) => livres.includes(c.id))
  }

  /** Who still waits, by candidacy. */
  async #livres(): Promise<number[]> {
    const esperam = new Set([...(await this.#r.estados())].filter(([, estado]) => estado === 'lista_de_espera').map(([conta]) => conta))
    return (await this.#com((await this.#agora()).id, 'lista_de_espera')).filter((c) => !estaPreso(c) && esperam.has(this.#r.robo(c.name)?.conta ?? '')).map((c) => c.id)
  }

  /** With the warnings that were on the screen, when there is something to confirm. @returns whether it worked */
  async #chamar(quem: QuemCabe, line: number, sessao: Sessao, aceitos: number[]): Promise<boolean> {
    const corpo = { person: quem.id, lines: [line], reason: `${NOTA_INTERNA}: chamada inventada`, warnings: quem.needs_confirmation ? quem.warnings : null }
    return (await this.#r.mandar('chamar da lista de espera', 'round/waitlist/call', corpo, sessao, aceitos)).status === 200
  }

  /** One place left, and the two of HR call somebody else at the same instant. Then the round is full, until HR lets two more come. */
  async #oUltimoLugar(): Promise<void> {
    const r = this.#r
    const { activities, days } = this.#opcoes
    // Not every two of those who wait can do the same work on the same day. A few tries are enough.
    for (const [atividade, dia] of [activities.at(-1)!.id, activities[0]!.id].flatMap((a) => days.map((d) => [a, d] as const))) {
      const line = await this.#escrever(linha([atividade], dia))
      const { limit, with_place, open } = await this.#espera()
      if (!open.some((l) => l.line === line)) continue // In the evening, today's work is over, and nobody is called for it.
      const [um, outro] = await this.#livresPara(line)
      if (um === undefined || outro === undefined) continue
      const mudarLimite = (seen: number | null, novo: number | null): Promise<unknown> => r.mandar('mudar o limite de pessoas', 'round/limit', { seen, limit: novo })
      await mudarLimite(limit, with_place + 1)
      const valeram = (await Promise.all([this.#chamar(um, line, r.uma, PODE_RECUSAR), this.#chamar(outro, line, r.outra, PODE_RECUSAR)])).filter(Boolean).length
      r.conferir('ultimo_lugar', 'chamar duas pessoas ao mesmo tempo', valeram === 1, `valeram ${valeram} chamadas`)
      const mais = await this.#escrever(linha([atividade], dia))
      const sobrou = (await this.#livresPara(mais))[0]
      if (sobrou !== undefined) r.conferir('rodada_cheia', 'chamar alguém com a rodada cheia', !(await this.#chamar(sobrou, mais, r.uma, PODE_RECUSAR)), 'foi aceito')
      await mudarLimite(with_place + 1, Math.max(limit ?? 0, with_place + 1) + 2)
      return
    }
  }

  // ---- Help -----------------------------------------------------------------------

  /** The newest run: deciding about somebody changes its mark. */
  async #agora(): Promise<Resultado> {
    const { selection } = await this.#r.ler<{ selection: Resultado | null }>('abrir a seleção', 'round/selection')
    return selection ?? this.#r.uma.parar('RH: abrir a seleção', 'não há nenhuma')
  }

  #com(selection: number, result: string): Promise<Candidato[]> {
    return this.#r.lista<Candidato>('ver quem está na seleção', 'round/selection/people', { selection, filters: { result } })
  }

  async #decidir(selection: number, quem: Candidato[], decisao: Decisao, regra: number | null = null): Promise<void> {
    if (quem.length === 0) return
    await this.#r.mandar('decidir na seleção', 'round/selection/decide', this.#decisao(selection, quem, decisao, regra))
    this.#r.feito(`decisões do RH na seleção: ${decisao}`, quem.length)
  }

  #decisao(selection: number, quem: Candidato[], decision: Decisao, rule: number | null = null): Record<string, unknown> {
    return { selection, people: quem.map(({ id, mark }) => ({ id, mark })), decision, rule, reason: `${NOTA_INTERNA}: decisão inventada` }
  }
}

const estaPreso = (c: Candidato): boolean => c.blocks.includes('cadastro') || c.blocks.includes('relacao')
