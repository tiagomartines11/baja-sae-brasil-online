/**
 * A volunteer who leads activities changes who works where in them, on their
 * own account, as the page "Atividades que lidero" does.
 *
 * It leads two activities and what is below them. It moves somebody and swaps
 * two people, before and after HR tells everybody what HR itself had changed. It
 * tries what is not its own, and changes the same person as HR at the same
 * moment. The board it compares is HR's, which has everybody on it.
 *
 * A leader is meant to read names, so Sessao does not look for them here. HR's
 * internal notes are looked for in every answer.
 */
import { avisoCerto, compromisso, mesmosDias, type Pagina } from './atividades.ts'
import type { Fora } from './alocacao.ts'
import { NOTA_INTERNA } from './cena.ts'
import type { Opcoes } from './necessidade.ts'
import type { Pessoa } from './pessoas.ts'
import { alguemDoLider, emDoisLugares, lugarDe, mudaram, parDoLider, type Aviso, type DoLider, type Quadro } from './quadro.ts'
import { PODE_RECUSAR, type Rodada } from './rodada.ts'
import { Sessao, type Resposta } from './sessao.ts'

/** Who selecao.ts appointed. `id` is what HR's page calls them when it appoints somebody. */
export interface Lider {
  pessoa: Pessoa
  id: number
  atividade: number
}
type Mudanca = Record<string, unknown> & { kind: string }
interface Feito {
  saved: boolean
  mark: string
  confirm: string[]
  people: { person: number; confirm: string[]; worked_until: string | null; would_be_told: boolean; told: boolean; cannot_tell: string | null }[]
}
/** One line of the list of changes. */
interface NaLista {
  by: string | null
  made_by: 'hr' | 'leader' | 'waitlist' | 'person'
  person: number
  reasons: string[]
}

export class Lideranca {
  readonly #r: Rodada
  readonly #fora: Fora
  readonly #lider: Lider
  readonly #sessao: Sessao
  /** Who it moved, once for each time. */
  readonly #movidos: number[] = []

  constructor(rodada: Rodada, fora: Fora, lider: Lider) {
    this.#r = rodada
    this.#fora = fora
    this.#lider = lider
    this.#sessao = new Sessao(rodada.cena, lider.pessoa.conta, false)
  }

  /** HR told nobody yet: nobody who leads may change anything. */
  async antesDoPrimeiroEnvio(): Promise<void> {
    await this.#maisUma()
    await this.#sessao.entrar()
    const q = await this.#quadro()
    const seu = await this.#doLider()
    const quem = alguemDoLider({ ...seu, days: seu.days.map((d) => ({ ...d, activities: d.activities.map((a) => ({ ...a, people: a.people.map((p) => ({ ...p, why_not: null })) })) })) }, q, new Set())
    this.#conferir('lider_na_hora', 'abrir as suas atividades antes do primeiro envio', seu.why_not !== null, 'a página não diz que ainda não pode')
    if (quem !== null) this.#conferir('lider_na_hora', 'mover alguém antes do primeiro envio', !(await this.#consegue(quem)), 'foi aceito')
    this.#ninguem('mover alguém antes do primeiro envio', q, await this.#quadro())
  }

  /** From the first sending on. HR changed some people and did not tell them yet, and who leads moves them too. */
  async mudancas(): Promise<void> {
    await this.#soVeAsSuas()
    await this.#mover()
    await this.#trocar()
  }

  /** HR told everybody. Now whoever they move is told at once. */
  async comTodosAvisados(): Promise<void> {
    await this.#moverQuemConfirmou()
    await this.#trocar()
    await this.#oQueNaoESeu()
    await this.#longeDaEquipe()
    await this.#juntoComORh()
    await this.#listas()
    this.#sessao.sair()
  }

  // ---- What they do ------------------------------------------------------------

  /** A second activity, when there is a third that stays somebody else's. */
  async #maisUma(): Promise<void> {
    const { activities } = await this.#r.ler<Opcoes>('abrir a demanda', 'round/demand')
    const outras = activities.filter((a) => a.parent === null && a.may_use && a.id !== this.#lider.atividade)
    if (outras.length > 1) await this.#r.mandar('nomear quem lidera uma atividade', 'round/leaders/appoint', { activity: outras[0]!.id, person: this.#lider.id })
  }

  async #soVeAsSuas(): Promise<void> {
    const { activities } = await this.#r.ler<Opcoes>('abrir a demanda', 'round/demand')
    const seu = await this.#doLider()
    const suas = new Set(seu.activities.filter((a) => a.is_led).map((a) => a.id))
    // HR's list has each activity before the ones below it.
    for (const a of activities) if (a.parent !== null && suas.has(a.parent)) suas.add(a.id)
    const mostra = [...seu.activities.map((a) => a.id), ...seu.days.flatMap((d) => d.activities.map((a) => a.id))]
    this.#conferir('lider_no_seu', 'abrir as suas atividades', seu.why_not === null && suas.size > 0 && mostra.every((id) => suas.has(id)), 'não pode mudar nada, ou vê uma atividade que não é dele')
  }

  async #mover(): Promise<void> {
    const quem = alguemDoLider(await this.#doLider(), await this.#quadro(), await this.#presas())
    if (quem === null) return
    await this.#mudar('mover alguém', quem, [quem.person])
    this.#r.feito('movidos por quem lidera a atividade')
  }

  /**
   * Somebody confirms what they do, and then is moved. Once to an activity below the same main one, which keeps the
   * answer, and once to another main one, which asks again. In a small season there may be nobody for one of the two.
   */
  async #moverQuemConfirmou(): Promise<void> {
    const { activities } = await this.#r.ler<Opcoes>('abrir a demanda', 'round/demand')
    const acima = new Map(activities.map((a) => [a.id, a.parent]))
    const principal = (id: number): number => (acima.get(id) == null ? id : principal(acima.get(id)!))
    for (const mesma of [true, false]) {
      const naoSabem = (await this.#avisos()).filter((a) => a.situation === 'never_told' || a.situation === 'changed').map((a) => a.id)
      const q = await this.#quadro()
      const quem = alguemDoLider(await this.#doLider(), q, new Set([...(await this.#presas()), ...naoSabem]), (de, para) => de.every((a) => principal(a) === principal(para)) === mesma)
      if (quem === null) continue
      await this.#fora.atividades(this.#robo(q, quem.person), (a) => a.responder('confirm'))
      await this.#mudar('mover quem já confirmou', quem, [quem.person])
      this.#r.feito('movidos por quem lidera a atividade')
    }
  }

  async #trocar(): Promise<void> {
    const par = parDoLider(await this.#doLider(), await this.#quadro(), await this.#presas())
    if (par === null) return
    await this.#mudar('trocar duas pessoas', par, [par.person, par.other])
    this.#r.feito('trocas feitas por quem lidera a atividade')
  }

  /** What the page does not offer, asked all the same. */
  async #oQueNaoESeu(): Promise<void> {
    const q = await this.#quadro()
    const seu = await this.#doLider()
    const suas = new Set(seu.activities.map((a) => a.id))
    const alheia = q.activities.find((a) => !suas.has(a.id))
    const deOutros = q.lines.find((l) => l.placed.length > 0 && l.activities.length > 0 && !l.activities.every((a) => suas.has(a.id)))
    const quem = alguemDoLider(seu, q, new Set())
    const tentativas: [string, Mudanca][] = []
    if (quem !== null && alheia !== undefined) tentativas.push(['levar alguém para a atividade de outra pessoa', { ...quem, to: { kind: 'same_hours', activity: alheia.id } }])
    if (deOutros !== undefined) tentativas.push(['tirar alguém da atividade de outra pessoa', { kind: 'move', person: deOutros.placed[0]!.person, line: deOutros.id, to: { kind: 'same_hours', activity: this.#lider.atividade } }])
    for (const [passo, mudanca] of tentativas) this.#conferir('lider_no_seu', passo, !(await this.#consegue(mudanca)), 'foi aceito')
    const { status } = await this.#sessao.pedir('líder: abrir a alocação do RH', 'GET', `manage/volunteers/round/allocation?prog=${this.#r.cena.programa}&round=${this.#r.id}`, undefined, PODE_RECUSAR)
    this.#conferir('lider_no_seu', 'abrir a alocação do RH', status !== 200, 'abriu')
    this.#ninguem('tentar o que não é seu', q, await this.#quadro())
  }

  /** Somebody HR keeps away from an activity the leader has. It is refused, and the answer does not say why. */
  async #longeDaEquipe(): Promise<void> {
    const q = await this.#quadro()
    const seu = await this.#doLider()
    for (const { name, id } of q.people) {
      const pessoa = this.#r.robo(name)!
      const proibida = seu.activities.find((a) => pessoa.rh.longe_de.includes(a.name))
      const aqui = seu.days.flatMap((d) => d.activities).flatMap((a) => a.people).find((p) => p.person === id && p.why_not === null)
      if (pessoa.rh.equipe !== 'restrito' || proibida === undefined || aqui === undefined) continue
      const { status, dados } = await this.#pedir({ kind: 'move', person: id, line: aqui.line, to: { kind: 'same_hours', activity: proibida.id } }, { rehearsal: true, worked_until: {} }, PODE_RECUSAR)
      this.#conferir('longe_da_equipe', 'pôr alguém na atividade de que o RH a afastou', status !== 200, 'foi aceito', pessoa.conta)
      this.#conferir('lider_sem_porque', 'pôr alguém na atividade de que o RH a afastou', !/equipe|restri|afast/i.test(JSON.stringify(dados)), 'a resposta diz por quê')
    }
  }

  /** Both saw the same page, and press at the same moment: HR takes the person out, and the leader moves them. */
  async #juntoComORh(): Promise<void> {
    const r = this.#r
    const q = await this.#quadro()
    const quem = alguemDoLider(await this.#doLider(), q, await this.#presas())
    if (quem === null) return
    const doRh: Mudanca = { kind: 'remove', person: quem.person, line: quem.line, to: { kind: 'nowhere' } }
    const visto = (await r.mandar<Feito>('ver o que uma mudança faria', 'round/allocation/change', { change: doRh, rehearsal: true, worked_until: {} })).dados
    const meu = (await this.#pedir(quem, { rehearsal: true, worked_until: {} })).dados
    const [rh, lider] = await Promise.all([
      r.mandar('mudar quem trabalha onde', 'round/allocation/change', { change: doRh, ...salvar(visto), reason: `${NOTA_INTERNA}: mudança inventada`, tell: false, messages: {} }, r.uma, PODE_RECUSAR),
      this.#pedir(quem, salvar(meu), PODE_RECUSAR),
    ])
    const valeram = [rh, lider].filter((x) => x.status === 200).length
    this.#conferir('tela_velha', 'mudar a mesma pessoa ao mesmo tempo que o RH', valeram === 1, `valeram ${valeram} mudanças`)
    if (lider.status === 200) this.#movidos.push(quem.person)
    this.#soEstes('mudar a mesma pessoa ao mesmo tempo que o RH', q, await this.#quadro(), [quem.person])
  }

  /** What was done is on both lists, with who did it. What HR changed there reaches the leader by e-mail. */
  async #listas(): Promise<void> {
    const r = this.#r
    const { conta, email } = this.#lider.pessoa
    const doRh = (await r.lista<NaLista>('abrir a lista de mudanças', 'round/allocation/changes', { filters: { made_by: 'leader' }, sort: '' })).filter((m) => m.by === conta)
    const { dados } = await this.#sessao.pedir<{ items: NaLista[] }>('líder: abrir a lista de mudanças', 'POST', this.#url('led/changes'), { round: r.id })
    this.#semNota('abrir a lista de mudanças', dados)
    const ordem = (ids: number[]): string => [...ids].sort((a, b) => a - b).join(' ')
    const certa = (lista: NaLista[]): boolean => ordem(lista.filter((m) => m.by === conta).map((m) => m.person)) === ordem(this.#movidos)
    this.#conferir('lista_de_mudancas', 'abrir a lista de mudanças', certa(doRh), 'a do RH não tem o que ele mudou, ou tem outra coisa')
    this.#conferir('lista_de_mudancas', 'abrir a lista de mudanças', certa(dados.items) && dados.items.every((m) => m.reasons.length === 0), 'a dele não tem o que ele mudou, ou tem um motivo')
    if (dados.items.some((m) => m.made_by === 'hr')) this.#conferir('lider_soube', 'ler os próprios e-mails', (await r.cena.correio.link(email, 'ver=mudancas')) !== null, 'não chegou')
  }

  // ---- One change, and what must be true of every one ----------------------------

  async #mudar(passo: string, change: Mudanca, tocados: number[]): Promise<void> {
    const [antes, liam] = [await this.#quadro(), await this.#avisos()]
    const paginas = await this.#paginas(antes, tocados)
    const ensaio = (await this.#pedir(change, { rehearsal: true, worked_until: {} })).dados
    this.#conferir('ensaio_nao_salva', `ver o que muda: ${passo}`, !ensaio.saved && mudaram(antes, await this.#quadro()).length === 0, 'alguém mudou de lugar')
    const feito = (await this.#pedir(change, salvar(ensaio))).dados
    this.#movidos.push(...tocados)
    this.#soEstes(passo, antes, await this.#quadro(), tocados)
    const [leem, agora] = [await this.#paginas(antes, tocados), await this.#avisos()]
    for (const p of feito.people) {
      const certo = avisoCerto(p, paginas.get(p.person)!, leem.get(p.person)!, agora.find((a) => a.id === p.person)!.days)
      const dito = p.told ? 'foi avisada' : p.cannot_tell === null ? 'não tem nada de novo para ler' : 'não foi avisada'
      this.#conferir('lider_avisa', passo, certo, `quem lidera leu que a pessoa ${dito}, e a página dela diz outra coisa`, this.#robo(antes, p.person).conta)
    }
    await this.#leram(passo, feito.people.filter((p) => p.told).map((p) => p.person), liam)
  }

  /**
   * Who was told reads on their own page what HR's list says that they do, each activity by its own name. What they
   * had answered is still there when the day, the hours and the main activity are the same, and only then.
   *
   * @param antes HR's list before the change
   */
  async #leram(passo: string, ids: number[], antes: Aviso[]): Promise<void> {
    const quadro = await this.#quadro()
    for (const { id, name, days, answer } of (await this.#avisos()).filter((a) => ids.includes(a.id))) {
      const { conta } = this.#r.robo(name)!
      const pagina = await this.#fora.atividades(this.#r.robo(name)!, (a) => a.ler())
      this.#conferir('atividades_certas', passo, pagina !== null && mesmosDias(pagina.days, days), 'foi avisada, e a página mostra outra coisa', conta)
      const errado = (pagina?.days ?? []).find((d) => String(d.activities) !== String(lugarDe(quadro, id, d.day!)?.activities.map((a) => a.name) ?? ''))
      this.#conferir('nome_certo', passo, errado === undefined, `lê "${errado?.activities.join(', ')}", e não é o nome do lugar em que está`, conta)
      const lia = antes.find((a) => a.id === id)!
      const fica = lia.answer !== null && compromisso(lia.days) === compromisso(days)
      this.#conferir('resposta_fica', passo, (answer !== null) === fica, fica ? 'perdeu a resposta que já tinha dado' : 'ficou com uma resposta que era sobre outra coisa', conta)
      if (lia.answer !== null) this.#r.feito(`mudados por quem lidera, depois de responder: ${fica ? 'a resposta ficou' : 'respondem de novo'}`)
    }
  }

  /** Tries to the end, with a yes to everything the page would ask. */
  async #consegue(change: Mudanca): Promise<boolean> {
    const ensaio = await this.#pedir(change, { rehearsal: true, worked_until: {} }, PODE_RECUSAR)
    return ensaio.status === 200 && (await this.#pedir(change, salvar(ensaio.dados), PODE_RECUSAR)).status === 200
  }

  #ninguem(passo: string, antes: Quadro, depois: Quadro): void {
    this.#soEstes(passo, antes, depois, [])
  }

  #soEstes(passo: string, antes: Quadro, depois: Quadro, tocados: number[]): void {
    this.#conferir('so_quem_foi_tocado', passo, mudaram(antes, depois).every((id) => tocados.includes(id)), 'alguém mais mudou de lugar')
    this.#conferir('um_lugar', passo, emDoisLugares(depois).length === 0, 'alguém está em dois lugares no mesmo dia')
    this.#conferir('lugar_vazio', passo, !depois.lines.some((l) => l.kind === 'extra' && l.placed.length === 0), 'continua lá, vazio')
  }

  // ---- Help ----------------------------------------------------------------------

  async #pedir(change: Mudanca, como: Record<string, unknown>, aceitos = [200]): Promise<Resposta<Feito>> {
    const passo = como.rehearsal === true ? 'ver o que uma mudança faria' : 'mudar quem trabalha onde'
    const r = await this.#sessao.pedir<Feito>(`líder: ${passo}`, 'POST', this.#url('led/change'), { round: this.#r.id, change, ...como }, aceitos)
    this.#semNota(passo, r.dados)
    return r
  }

  async #doLider(): Promise<DoLider> {
    const { dados } = await this.#sessao.pedir<DoLider>('líder: abrir as suas atividades', 'GET', `${this.#url('led')}&round=${this.#r.id}`)
    this.#semNota('abrir as suas atividades', dados)
    return dados
  }

  #semNota(passo: string, dados: unknown): void {
    this.#conferir('nota_interna', passo, !JSON.stringify(dados).includes(NOTA_INTERNA), 'a nota do RH apareceu')
  }

  #conferir(regra: Parameters<Rodada['conferir']>[0], passo: string, certo: boolean, detalhe: string, quem = this.#lider.pessoa.conta): void {
    this.#r.cena.diario.conferir(regra, quem, `líder: ${passo}`, certo, detalhe)
  }

  /** Whom HR keeps away from some activities: #longeDaEquipe is about them. */
  async #presas(): Promise<Set<number>> {
    return new Set((await this.#quadro()).people.filter((p) => this.#r.robo(p.name)?.rh.equipe === 'restrito').map((p) => p.id))
  }

  async #avisos(): Promise<Aviso[]> {
    return (await this.#r.ler<{ people: Aviso[] }>('abrir os avisos', 'round/allocation/messages')).people
  }

  /** What each of them reads on their own page; null: nothing yet. */
  async #paginas(q: Quadro, ids: number[]): Promise<Map<number, Pagina | null>> {
    const paginas = new Map<number, Pagina | null>()
    for (const id of ids) paginas.set(id, await this.#fora.atividades(this.#robo(q, id), (a) => a.ler()))
    return paginas
  }

  #robo(q: Quadro, id: number): Pessoa {
    return this.#r.robo(q.people.find((p) => p.id === id)!.name)!
  }

  #quadro(): Promise<Quadro> {
    return this.#r.ler('abrir a alocação', 'round/allocation')
  }

  #url(caminho: string): string {
    return `manage/volunteers/round/${caminho}?prog=${this.#r.cena.programa}&activity=${this.#lider.atividade}`
  }
}

/** What the page sends the second time: what was on the screen, and the hours it had filled in. */
function salvar(ensaio: Feito): Record<string, unknown> {
  return {
    rehearsal: false, mark: ensaio.mark, confirmed: ensaio.confirm.length > 0 || ensaio.people.some((p) => p.confirm.length > 0),
    worked_until: Object.fromEntries(ensaio.people.filter((p) => p.worked_until !== null).map((p) => [String(p.person), p.worked_until!])),
  }
}
