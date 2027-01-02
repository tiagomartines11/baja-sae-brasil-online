/**
 * Who works where, on each day: HR changes it until the last hour of the
 * event, and tells people. All of it on HR's pages.
 *
 * EACH CHANGE GOES THROUGH #mudar(), which does what the page does (asks what
 * would happen, and then sends it with what was on the screen) and checks,
 * every time: seeing changed nothing, nobody is in two places, only who the
 * change said was touched, and only they were told.
 *
 * What a volunteer reads meanwhile is asked through `ver`, on their own page.
 */
import { mesmosDias, type Atividades, type Botao, type Pagina } from './atividades.ts'
import { ondeDiferem } from './comparar.ts'
import { NOTA_INTERNA, emFila } from './cena.ts'
import type { Opcoes } from './necessidade.ts'
import type { Pessoa } from './pessoas.ts'
import { alguemComLugar, dupla, emDoisDias, emDoisLugares, emVoltaDeAgora, lugarDe, lugares, mudaram, souberam, type Aviso, type Quadro } from './quadro.ts'
import { PODE_RECUSAR, type Rodada } from './rodada.ts'
import type { Resposta, Sessao } from './sessao.ts'

type Mudanca = Record<string, unknown> & { kind: string }
/** What a change does, or would do. */
interface Feito {
  saved: boolean
  mark: string
  confirm: string[]
  is_extra: boolean
  people: { person: number; name: string; confirm: string[]; worked_until: string | null; would_be_told: boolean; told: boolean }[]
}
interface Como {
  /** HR tells the people in the same step. */
  avisar?: boolean
  /** What they did until now: an hour, or false when they were not there. Without it, what the page suggests. */
  trabalhou?: string | false
  quem?: Sessao
}
/** What the rest of the season gives. */
export interface Fora {
  /** What each of them reads now, on their own page. */
  ver: (quem: readonly Pessoa[]) => Promise<Map<string, unknown>>
  /** Each of them leaves this part of the event, on their own page. */
  desistir: (quem: readonly Pessoa[]) => Promise<void>
  /** Somebody enters, and does something on "Minhas atividades". */
  atividades: <T>(quem: Pessoa, fazer: (a: Atividades) => Promise<T>) => Promise<T>
  /** Somebody HR included opens the link in their e-mail, and completes their registration. `velho` is one that must no longer work. */
  completar: (quem: Pessoa, velho: string) => Promise<void>
}

const MOTIVO = `${NOTA_INTERNA}: mudança inventada`
/** Whose it is, in the text itself: if it reached somebody else, the robots would notice. */
export const recadoPara = (conta: string): string => `Recado de teste para ${conta}: leve sapato fechado.`
const RECADO_A_TODOS = 'Recado de teste a todos: a entrada é pelo portão inventado.'
const GRUPO = 'https://chat.whatsapp.com/GrupoInventadoDeRobos'
/** Of each kind of person. Enough to notice, also with 300. */
const ALGUNS = 10
const JUNTOS = 5

export class Alocacao {
  readonly #r: Rodada
  readonly #fora: Fora
  /** Who was sent a message of their own: their e-mail must have it. */
  readonly comRecado = new Set<string>()
  /** Activity, by what people read (see chave()) => the link of its group. */
  readonly #links = new Map<string, string>()

  constructor(rodada: Rodada, fora: Fora) {
    this.#r = rodada
    this.#fora = fora
  }

  // ---- Before the event -------------------------------------------------------

  /** Everybody gets something to do, and then, only then, is told. */
  async primeiroEnvio(): Promise<void> {
    const r = this.#r
    await this.#atividadePadrao()
    await this.#grupos()
    await this.#sugestoes()
    await this.#quemSobrou()

    const avisos = (await this.#avisos()).filter((a) => a.situation === 'never_told' && a.cannot_tell === null)
    // One is left for later: they must go on seeing nothing.
    const [esquecida, ...agora] = avisos
    if (esquecida === undefined || agora.length === 0) return r.uma.parar('RH: avisar das atividades', 'ninguém tem o que fazer')
    await this.#nadaParaLer()
    await this.#semNinguemVer([esquecida.id], () => this.#avisar(agora, RECADO_A_TODOS))
    r.feito('avisados das atividades no primeiro envio', agora.length)
  }

  /** The default of the last day. It is for who will be put there: choosing it moves nobody. */
  async #atividadePadrao(): Promise<void> {
    const r = this.#r
    const antes = await this.#quadro()
    const day = antes.days.at(-1)!
    const { default_days } = await r.ler<{ default_days: { day: string; current: unknown }[] }>('abrir os ajustes', 'round/settings')
    await r.mandar('escolher a atividade padrão de um dia', 'round/default-activity', { day, activity: antes.activities.at(-1)!.id, limit: null, seen: default_days.find((d) => d.day === day)?.current ?? null })
    this.#ninguemMais('escolher a atividade padrão de um dia', antes, await this.#quadro(), [])
  }

  /**
   * An invented WhatsApp group for each main activity but one. The ones inside it have no
   * group of their own, so their people read this one. Whoever has the link can enter, so
   * nobody else may read it.
   */
  async #grupos(): Promise<void> {
    const { activities } = await this.#r.ler<Opcoes>('abrir a demanda', 'round/demand')
    const dentro = (id: number): Opcoes['activities'] => activities.filter((a) => a.parent === id).flatMap((a) => [a, ...dentro(a.id)])
    for (const { id, name } of (await this.#principais()).slice(1)) {
      const whatsapp = `${GRUPO}${id}`
      await this.#r.mandar('escrever o grupo de uma atividade', 'round/guidance/save', { activity: id, whatsapp, note: 'Encontro no portão inventado.', seen: { whatsapp: null, note: null } })
      for (const chaveDela of [chave(name, null), ...dentro(id).map((a) => chave(a.name, name))]) this.#links.set(chaveDela, whatsapp)
    }
  }

  async #sugestoes(): Promise<void> {
    const r = this.#r
    const { suggestions } = await r.ler<{ suggestions: { person: number; line: number }[] }>('ver as sugestões', 'round/allocation/suggestions')
    if (suggestions.length === 0) return
    const antes = await this.#quadro()
    const chosen = suggestions.slice(0, 20).map(({ person, line }) => ({ person, line }))
    const { dados } = await r.mandar<{ placed: number }>('aceitar as sugestões', 'round/allocation/accept', { chosen })
    this.#ninguemMais('aceitar as sugestões', antes, await this.#quadro(), chosen.map((c) => c.person))
    r.feito('colocados por sugestão do sistema', dados.placed)
  }

  async #quemSobrou(): Promise<void> {
    const r = this.#r
    const day = (await this.#quadro()).days.at(-1)!
    const { fit } = await r.ler<{ fit: { person: number }[] }>('ver quem sobrou', 'round/allocation/left', `&day=${day}`)
    if (fit.length === 0) return
    await this.#mudar('colocar quem sobrou', { kind: 'left', day, people: fit.map((p) => p.person) })
    r.feito('colocados na atividade padrão', fit.length)
  }

  /**
   * On their own page, and by phone, as HR writes it down. Everybody answers
   * twice, because people change their minds: the last answer counts.
   */
  async respostas(): Promise<void> {
    const quem = (await this.#avisos()).filter((a) => a.situation === 'no_answer').slice(0, 3)
    if (quem.length === 0) return
    const respostas: ['página' | 'telefone', Botao][] = [['página', 'confirm'], ['página', 'cannot'], ['telefone', 'cannot'], ['telefone', 'cannot'], ['telefone', 'confirm'], ['página', 'confirm']]
    for (const [i, [onde, botao]] of respostas.entries()) await this.#responder(quem[i % quem.length]!.id, onde, botao)
  }

  async #responder(id: number, onde: 'página' | 'telefone', botao: Botao): Promise<void> {
    const r = this.#r
    const passo = onde === 'página' ? 'ver a resposta que a pessoa deu na página' : 'anotar uma resposta por telefone'
    const eles = async (): Promise<Aviso> => (await this.#avisos()).find((a) => a.id === id)!
    const lugar = async (): Promise<string> => lugares(await this.#quadro()).get(id) ?? ''
    const [quem, antes, answer] = [await eles(), await lugar(), botao === 'confirm' ? 'confirmed' : 'cannot']
    const pessoa = r.robo(quem.name)!
    let days: string[]
    if (onde === 'página') {
      days = await this.#fora.atividades(pessoa, (a) => a.responder(botao))
    } else {
      days = botao === 'cannot' ? quem.days.slice(0, 1).map((d) => d.day) : []
      await r.mandar(passo, 'round/allocation/answer', { person: id, answer, days, comment: `${NOTA_INTERNA}: disse por telefone`, seen: quem.told_at })
      const le = (await this.#fora.atividades(pessoa, (a) => a.ler()))?.answer
      r.conferir('resposta_certa', passo, le?.kind === answer && le.comment === null, `a página da pessoa mostra "${le?.kind}", ou o que o RH anotou`, pessoa.conta)
    }
    const depois = await eles()
    const certa = depois.situation === answer && depois.answer?.answer === answer && String(depois.answer.days) === String(days)
    r.conferir('resposta_certa', passo, certa, `respondeu "${answer}", e está "${depois.situation}"`, pessoa.conta)
    r.conferir('resposta_certa', passo, antes === (await lugar()), 'perdeu o lugar, ou mudou', pessoa.conta)
    r.feito(`respostas ${onde === 'página' ? 'na própria página' : 'por telefone'}: ${botao === 'confirm' ? 'vai' : 'não pode'}`)
  }

  /** One of each change HR can make. */
  async mudancas(): Promise<void> {
    await this.#trocar()
    await this.#moverSemAvisar()
    await this.#substituir()
    await this.#tirar()
    await this.#oQueNaoPode()
    await this.#telaVelha()
    await this.#aoMesmoTempo()
    await this.#quemDesiste()
  }

  /** One of the two has their page open meanwhile, and presses "Confirmar" on what it said before. */
  async #trocar(): Promise<void> {
    const q = await this.#quadro()
    // Two who read different names, and were told.
    const avisos = new Map((await this.#avisos()).map((a) => [a.id, a]))
    const le = (id: number, dia: string): string => String(avisos.get(id)?.days.find((d) => d.day === dia)?.activities ?? '')
    const par = dupla(q, this.#presas(q), ({ dia, um, outro }) => le(um, dia) !== le(outro, dia) && [um, outro].every((id) => avisos.get(id)?.told_at != null))
    if (par === null) return
    const { um, outro, linhas } = par
    const abertas = new Map<number, Pagina | null>()
    for (const id of [um, outro]) abertas.set(id, await this.#fora.atividades(this.#pessoa(q, id), (a) => a.ler()))
    const { people } = await this.#mudar('trocar duas pessoas', { kind: 'swap', person: um, line: linhas[0], other: outro, other_line: linhas[1] }, { avisar: true })
    // Who had read nothing before has no old page.
    const quem = people.find((p) => p.told && abertas.get(p.person) != null)?.person
    if (quem !== undefined) await this.#fora.atividades(this.#pessoa(q, quem), (a) => a.responderComPaginaVelha(abertas.get(quem)!))
    this.#r.feito('trocas de duas pessoas')
  }

  /** To an activity that asked for nobody more. First nobody is told, and then they are. */
  async #moverSemAvisar(): Promise<void> {
    const r = this.#r
    const q = await this.#quadro()
    // Somebody who was told: on the page of the others there is nothing yet, so nothing could be seen too early.
    const avisos = await this.#avisos()
    const quem = alguemComLugar(q, this.#presas(q), new Set(avisos.filter((a) => a.told_at !== null).map((a) => a.id)))
    if (quem === null) return
    const outra = (await this.#principais()).find((a) => !quem.lugar.activities.some((x) => x.id === a.id))
    if (outra === undefined) return
    await this.#semNinguemVer([quem.pessoa], () => this.#mudar('mover para um lugar a mais', { kind: 'move', person: quem.pessoa, line: quem.lugar.id, to: { kind: 'activity', activity: outra.id, day: quem.lugar.day, hours: null } }))
    r.feito('lugares a mais, feitos à mão')
    const agora = (await this.#avisos()).find((a) => a.id === quem.pessoa)
    if (agora?.situation === 'changed' && agora.cannot_tell === null) await this.#avisar([agora], '')
  }

  /** Somebody does not come, and another takes their place. */
  async #substituir(): Promise<void> {
    const q = await this.#quadro()
    for (const l of q.lines.filter((l) => l.kind === 'asked' && l.placed.length > 0)) {
      const sai = l.placed[0]!.person
      const { dados } = await this.#r.mandar<{ people: { person: number; warnings: string[] }[] }>('ver quem poderia ir', 'round/allocation/who', { line: l.id })
      const entra = dados.people.find((p) => p.warnings.length === 0 && p.person !== sai)
      if (entra === undefined) continue
      await this.#mudar('pôr alguém no lugar de outra pessoa', { kind: 'replace', person: sai, line: l.id, enters: entra.person, to: { kind: 'nowhere' } }, { avisar: true })
      this.#r.feito('substituições')
      return
    }
  }

  /** Off a place, to the default activity of the day; and off that one, to nothing. */
  async #tirar(): Promise<void> {
    const q = await this.#quadro()
    const day = q.days.at(-1)!
    const presas = this.#presas(q)
    const l = q.lines.find((l) => l.day === day && l.kind !== 'default' && l.placed.some((p) => !presas.has(p.person)))
    if (l === undefined) return
    const person = l.placed.find((p) => !presas.has(p.person))!.person
    await this.#mudar('tirar alguém para a atividade padrão', { kind: 'remove', person, line: l.id, to: { kind: 'default', day } }, { avisar: true })
    const padrao = lugarDe(await this.#quadro(), person, day)
    if (padrao !== undefined) await this.#mudar('tirar alguém de vez', { kind: 'remove', person, line: padrao.id, to: { kind: 'nowhere' } }, { avisar: true })
    this.#r.feito('tirados de um lugar', 2)
  }

  // ---- What must be refused -----------------------------------------------------

  /** Also when HR says "mesmo assim". */
  async #oQueNaoPode(): Promise<void> {
    const r = this.#r
    const q = await this.#quadro()
    const par = dupla(q, this.#presas(q))
    if (par !== null) {
      const recusou = await this.#recusa({ kind: 'place', person: par.um, to: { kind: 'activity', activity: q.activities.at(-1)!.id, day: par.dia, hours: null } })
      r.conferir('um_lugar', 'dar um segundo lugar no mesmo dia', recusou, 'foi aceito')
    }
    for (const { id, name, free } of q.people) {
      const pessoa = r.robo(name)!
      if (pessoa.rh.equipe !== 'restrito') continue
      const proibida = q.activities.find((a) => pessoa.rh.longe_de.includes(a.name))
      const dia = free[0]?.day ?? q.lines.find((l) => l.placed.some((p) => p.person === id))?.day
      if (proibida === undefined || dia === undefined) continue
      const to = { kind: 'activity', activity: proibida.id, day: dia, hours: null }
      const atual = lugarDe(q, id, dia)
      const recusou = await this.#recusa(atual === undefined ? { kind: 'place', person: id, to } : { kind: 'move', person: id, line: atual.id, to })
      r.conferir('longe_da_equipe', 'pôr na atividade de que o RH a afastou', recusou, 'foi aceito', pessoa.conta)
    }
    this.#ninguemMais('tentar o que não pode', q, await this.#quadro(), [])
  }

  async #recusa(change: Mudanca): Promise<boolean> {
    const ensaio = await this.#pedir(change, { rehearsal: true, worked_until: {} }, this.#r.uma, PODE_RECUSAR)
    if (ensaio.status !== 200) return true
    return (await this.#pedir(change, { rehearsal: false, mark: ensaio.dados.mark, reason: MOTIVO, confirmed: true, tell: false, worked_until: horas(ensaio.dados), messages: {} }, this.#r.uma, PODE_RECUSAR)).status !== 200
  }

  /**
   * The page was open while a colleague changed the same person, on ANOTHER
   * day. So this change is still possible, and what stops it is only that the
   * person is not as they were on the screen.
   */
  async #telaVelha(): Promise<void> {
    const r = this.#r
    const alguem = emDoisDias(await this.#quadro())
    if (alguem === null) return
    const tirar = (line: number): Mudanca => ({ kind: 'remove', person: alguem.pessoa, line, to: { kind: 'nowhere' } })
    const velha = (await this.#pedir(tirar(alguem.linhas[0]), { rehearsal: true, worked_until: {} })).dados
    await this.#mudar('tirar alguém de vez', tirar(alguem.linhas[1]), { quem: r.outra })
    const antes = await this.#quadro()
    const { status } = await this.#pedir(tirar(alguem.linhas[0]), this.#salvar(velha), r.uma, PODE_RECUSAR)
    r.conferir('tela_velha', 'salvar com a tela desatualizada', status !== 200 && mudaram(antes, await this.#quadro()).length === 0, 'foi aceito')
    if (await this.#recusa({ kind: 'place', person: alguem.pessoa, to: { kind: 'line', line: alguem.linhas[1] } })) r.cena.diario.surpresa('(RH)', 'RH: devolver alguém ao lugar', 'foi recusado, e o lugar estava livre')
  }

  /** Both saw the same page, and press at the same moment. */
  async #aoMesmoTempo(): Promise<void> {
    const r = this.#r
    const q = await this.#quadro()
    const par = dupla(q, this.#presas(q))
    if (par === null) return
    const mudancas: Mudanca[] = [
      { kind: 'swap', person: par.um, line: par.linhas[0], other: par.outro, other_line: par.linhas[1] },
      { kind: 'remove', person: par.um, line: par.linhas[0], to: { kind: 'nowhere' } },
    ]
    const vistas = await Promise.all(mudancas.map((m, i) => this.#pedir(m, { rehearsal: true, worked_until: {} }, [r.uma, r.outra][i])))
    const valeram = (await Promise.all(mudancas.map((m, i) => this.#pedir(m, this.#salvar(vistas[i]!.dados), [r.uma, r.outra][i], PODE_RECUSAR)))).filter((x) => x.status === 200).length
    r.conferir('tela_velha', 'mudar a mesma pessoa ao mesmo tempo', valeram === 1, `valeram ${valeram} mudanças`)
    this.#ninguemMais('mudar a mesma pessoa ao mesmo tempo', q, await this.#quadro(), [par.um, par.outro])
  }

  /** Somebody who was told gives the event up, on their own page. */
  async #quemDesiste(): Promise<void> {
    const r = this.#r
    const avisadas = (await this.#avisos()).filter((a) => a.told_at !== null)
    const quem = avisadas.find((a) => r.robo(a.name)?.rh.equipe !== 'restrito') ?? avisadas[0]
    if (quem === undefined) return
    const antes = await this.#quadro()
    await this.#fora.desistir([r.robo(quem.name)!])
    const depois = await this.#quadro()
    r.conferir('so_quem_foi_tocado', 'ver o quadro depois de uma desistência', !depois.people.some((p) => p.id === quem.id) && !depois.lines.some((l) => l.placed.some((p) => p.person === quem.id)), 'desistiu, e continua no quadro', this.#conta(quem.name))
    this.#ninguemMais('ver o quadro depois de uma desistência', antes, depois, [quem.id])
    r.conferir('nada_a_ler', 'abrir "Minhas atividades" depois de desistir', (await this.#fora.atividades(r.robo(quem.name)!, (a) => a.ler())) === null, 'ainda mostra atividades', this.#conta(quem.name))
    r.feito('desistiram depois de avisados')
  }

  // ---- During the event ----------------------------------------------------------

  /**
   * Today is a day of the event. Two people are where the work has already
   * begun, and move: one had worked there until now, and the other never came.
   */
  async durante(): Promise<void> {
    const r = this.#r
    const q = await this.#quadro()
    const hours = emVoltaDeAgora(q.now.time)
    const [primeira, segunda] = await this.#principais()
    if (hours === null || !q.days.includes(q.now.day) || primeira === undefined || segunda === undefined) return
    // Who already changed places today is there only since then, and has not worked there yet.
    const jaMudaram = new Set((await this.#avisos()).filter((a) => a.days.some((d) => d.day === q.now.day && d.done.length > 0)).map((a) => a.id))
    let feitas = 0
    for (const { id, name } of q.people.filter((p) => !jaMudaram.has(p.id))) {
      if (feitas === 2) return
      if (r.robo(name)!.rh.equipe === 'restrito') continue // They may not go everywhere.
      const [esteve, hoje] = [feitas === 0, { day: q.now.day, hours }]
      const atual = lugarDe(await this.#quadro(), id, hoje.day)
      const para = (activity: number): Record<string, unknown> => ({ kind: 'activity', activity, ...hoje })
      await this.#mudar('dar um lugar que já começou', atual === undefined ? { kind: 'place', person: id, to: para(primeira.id) } : { kind: 'move', person: id, line: atual.id, to: para(primeira.id) }, { avisar: true, trabalhou: false })
      const comecou = lugarDe(await this.#quadro(), id, hoje.day)
      if (comecou === undefined) return
      const feito = await this.#mudar('mudar de lugar no meio do dia', { kind: 'move', person: id, line: comecou.id, to: para(segunda.id) }, { avisar: true, ...(esteve ? {} : { trabalhou: false }) })
      r.conferir('meio_do_dia', 'mudar de lugar no meio do dia', feito.people.some((p) => p.worked_until !== null), 'não perguntou até quando a pessoa trabalhou', this.#conta(name))
      const dia = (await this.#avisos()).find((a) => a.id === id)?.days.find((d) => d.day === hoje.day)
      const fez = (dia?.done ?? []).some((d) => d.activities.includes(primeira.name))
      r.conferir('meio_do_dia', 'mudar de lugar no meio do dia', fez === esteve && dia?.activities.includes(segunda.name) === true, esteve ? 'o que já tinha feito sumiu, ou o lugar novo não está lá' : 'aparece um trabalho que não houve, ou o lugar novo não está lá', this.#conta(name))
      feitas++
      r.feito(esteve ? 'mudaram de lugar no meio do dia' : 'não vieram, e foram para outro lugar')
    }
  }

  /** Nothing is left untold, and everybody reads it. */
  async ultimoEnvio(): Promise<void> {
    const r = this.#r
    const avisados = await this.avisarQuemFalta()
    const ainda = (await this.#avisos()).filter((a) => a.situation === 'never_told' || a.situation === 'changed')
    r.conferir('so_tocados_avisados', 'avisar quem falta', ainda.length === 0, `${ainda.length} pessoa(s) continuam sem saber`)
    r.feito('avisados no último envio', avisados)
    await this.#leram('abrir "Minhas atividades" no fim', ainda.length > 0 ? [] : (await this.#avisos()).filter((a) => a.told_at !== null).map((a) => a.id))
    await this.#nadaParaLer()
  }

  /** Everybody who does not know yet what they do now. @returns how many */
  async avisarQuemFalta(): Promise<number> {
    const faltam = (await this.#avisos()).filter((a) => (a.situation === 'never_told' || a.situation === 'changed') && a.cannot_tell === null)
    if (faltam.length > 0) await this.#avisar(faltam, '')
    return faltam.length
  }

  // ---- One change, and what must be true of every one --------------------------------

  async #mudar(passo: string, change: Mudanca, { avisar = false, trabalhou, quem = this.#r.uma }: Como = {}): Promise<Feito> {
    const [antes, sabiam] = [await this.#quadro(), await this.#avisos()]
    // Checked each time: if the first one saved, the second would be refused, and the robots would stop without saying why.
    const ensaiar = async (worked_until: Record<string, string | false>): Promise<Feito> => {
      const { dados } = await this.#pedir(change, { rehearsal: true, worked_until }, quem)
      this.#r.conferir('ensaio_nao_salva', `ver o que muda: ${passo}`, !dados.saved && mudaram(antes, await this.#quadro()).length === 0, 'alguém mudou de lugar')
      return dados
    }
    let ensaio = await ensaiar({})
    const [pergunta, worked_until] = [ensaio.people, horas(ensaio, trabalhou)]
    if (Object.keys(worked_until).length > 0) ensaio = await ensaiar(worked_until)

    const messages: Record<string, string> = {}
    for (const p of avisar ? ensaio.people.filter((p) => p.would_be_told) : []) {
      messages[p.person] = recadoPara(this.#conta(p.name))
      this.comRecado.add(this.#conta(p.name))
    }
    const feito = (await this.#pedir(change, { ...this.#salvar(ensaio), tell: avisar, worked_until, messages }, quem)).dados
    if (!feito.saved) return quem.parar(`RH: ${passo}`, 'não foi salvo, porque alguém não pode ser avisado')

    const tocados = feito.people.map((p) => p.person)
    this.#ninguemMais(passo, antes, await this.#quadro(), tocados)
    this.#soEstesSouberam(passo, sabiam, await this.#avisos(), feito.people.filter((p) => p.told).map((p) => p.person), avisar ? tocados : [])
    await this.#leram(passo, feito.people.filter((p) => p.told).map((p) => p.person), recadoPara)
    // The answer does not repeat what the page had asked.
    return { ...feito, people: feito.people.map((p) => ({ ...p, worked_until: pergunta.find((x) => x.person === p.person)?.worked_until ?? null })) }
  }

  /** Tells the ones HR chose, from the list. */
  async #avisar(quem: Aviso[], message: string): Promise<void> {
    const r = this.#r
    await r.pessoas() // The e-mails go out: nobody else may be here.
    const antes = await this.#avisos()
    const { dados } = await r.mandar<{ sent: number }>('avisar das atividades', 'round/allocation/tell', { people: quem.map(({ id, mark }) => ({ id, mark })), message })
    r.conferir('so_tocados_avisados', 'avisar das atividades', dados.sent === quem.length, `escolheu ${quem.length}, e avisou ${dados.sent}`)
    this.#soEstesSouberam('avisar das atividades', antes, await this.#avisos(), quem.map((a) => a.id), quem.map((a) => a.id))
    await this.#leram('avisar das atividades', quem.slice(0, ALGUNS).map((a) => a.id), () => (message === '' ? null : message))
  }

  /**
   * Who was told reads, on their own page, what HR's list says that they do, and HR's message. And each activity
   * by its own name, as it is on the board, whether or not the sign-up form offers it.
   */
  async #leram(passo: string, ids: number[], recado?: (conta: string) => string | null): Promise<void> {
    const lista = (await this.#avisos()).filter((a) => ids.includes(a.id))
    const quadro = await this.#quadro()
    await emFila(lista, JUNTOS, async ({ id, name, days }) => {
      const conta = this.#conta(name)
      const pagina = await this.#fora.atividades(this.#r.robo(name)!, (a) => a.ler())
      this.#r.conferir('atividades_certas', passo, pagina !== null && mesmosDias(pagina.days, days), pagina === null ? 'foi avisada, e a página não mostra nada' : 'a página mostra outra coisa', conta)
      const errados = (pagina?.days ?? []).filter((d) => String(d.activities) !== String(lugarDe(quadro, id, d.day!)?.activities.map((a) => a.name) ?? ''))
      this.#r.conferir('nome_certo', passo, errados.length === 0, `lê "${errados[0]?.activities.join(', ')}", e não é o nome do lugar em que está`, conta)
      const [leu, certos] = [linksDe(pagina?.days ?? []), days.flatMap((d) => d.activities.map((a, i) => this.#links.get(chave(a, d.tops[i] ?? null)) ?? ''))]
      this.#r.conferir('grupo_certo', passo, soOs(leu) === soOs(certos), 'falta o link de um grupo, ou está lá o de outra atividade', conta)
      if (recado !== undefined) this.#r.conferir('recado_certo', passo, pagina?.message === recado(conta), 'o recado não está na página', conta)
    })
  }

  /** Some who have a place and were not told, and some who have none. The page says the same to all of them, and takes no answer. */
  async #nadaParaLer(): Promise<void> {
    const avisadas = new Set((await this.#avisos()).filter((a) => a.told_at !== null).map((a) => a.name))
    const outras = (await this.#r.pessoas()).filter((p) => !avisadas.has(p.pessoa.nome))
    const temVaga = (p: { estado: string }): boolean => p.estado === 'selecionado' || p.estado === 'confirmado'
    let primeira: string | null = null
    await emFila([...outras.filter(temVaga).slice(0, ALGUNS), ...outras.filter((p) => !temVaga(p)).slice(0, ALGUNS)], JUNTOS, async ({ pessoa }) => {
      const { fechadas, texto } = await this.#fora.atividades(pessoa, (a) => a.tentarSemNada())
      primeira ??= texto
      this.#r.conferir('nada_a_ler', 'abrir "Minhas atividades" sem ter sido avisada', fechadas && texto === primeira, fechadas ? 'leu outra coisa do que as outras pessoas' : 'abriu, ou aceitou uma resposta', pessoa.conta)
    })
  }

  /** @param foram who the system says it told @param podiam who could be told in this step */
  #soEstesSouberam(passo: string, antes: Aviso[], depois: Aviso[], foram: number[], podiam: number[]): void {
    const souberamAgora = souberam(antes, depois)
    for (const { id, name } of depois) {
      if (souberamAgora.includes(id) || foram.includes(id)) this.#r.conferir('so_tocados_avisados', passo, foram.includes(id) && podiam.includes(id), 'foi avisada, e não era com ela', this.#conta(name))
    }
  }

  #ninguemMais(passo: string, antes: Quadro, depois: Quadro, tocados: number[]): void {
    const nomes = new Map([...antes.people, ...depois.people].map((p) => [p.id, p.name]))
    const deFora = mudaram(antes, depois).filter((id) => !tocados.includes(id))
    this.#r.conferir('so_quem_foi_tocado', passo, deFora.length === 0, 'mudou de lugar, e a mudança não era com ela', deFora.length === 0 ? '(RH)' : this.#conta(nomes.get(deFora[0]!)!))
    const dois = emDoisLugares(depois)
    this.#r.conferir('lugar_vazio', passo, !depois.lines.some((l) => l.kind === 'extra' && l.placed.length === 0), 'continua lá, vazio')
    this.#r.conferir('um_lugar', passo, dois.length === 0, 'está em dois lugares no mesmo dia', dois.length === 0 ? '(RH)' : this.#conta(nomes.get(dois[0]!)!))
  }

  /** What these people read must be the same after it, letter by letter. */
  async #semNinguemVer(ids: number[], fazer: () => Promise<unknown>): Promise<void> {
    const nomes = new Map((await this.#quadro()).people.map((p) => [p.id, p.name]))
    const quem = ids.map((id) => this.#r.robo(nomes.get(id)!)!)
    const antes = await this.#fora.ver(quem)
    await fazer()
    for (const [conta, pagina] of await this.#fora.ver(quem)) {
      const onde = ondeDiferem(antes.get(conta), pagina)
      this.#r.cena.diario.conferir('nada_antes_do_aviso', conta, 'ler a própria página antes do aviso', onde.length === 0, `mudou, sem ela ser avisada: ${onde.join(', ')}`)
    }
  }

  #pedir(change: Mudanca, como: Record<string, unknown>, quem?: Sessao, aceitos = [200]): Promise<Resposta<Feito>> {
    return this.#r.mandar<Feito>(como.rehearsal === true ? 'ver o que uma mudança faria' : 'mudar quem trabalha onde', 'round/allocation/change', { change, ...como }, quem, aceitos)
  }

  /** With the reason only when it is asked for, as the page does. */
  #salvar(ensaio: Feito): Record<string, unknown> {
    const confirmed = ensaio.confirm.length > 0 || ensaio.people.some((p) => p.confirm.length > 0)
    return { rehearsal: false, mark: ensaio.mark, reason: confirmed ? MOTIVO : '', confirmed, tell: false, worked_until: horas(ensaio), messages: {} }
  }

  /** The activities with none above them. */
  async #principais(): Promise<{ id: number; name: string }[]> {
    return (await this.#r.ler<Opcoes>('abrir a demanda', 'round/demand')).activities.filter((a) => a.parent === null && a.may_use)
  }

  /** Whom HR keeps away from some activities. They are not sent anywhere at random: #oQueNaoPode is about them. */
  #presas(q: Quadro): Set<number> {
    return new Set(q.people.filter((p) => this.#r.robo(p.name)?.rh.equipe === 'restrito').map((p) => p.id))
  }

  #quadro(): Promise<Quadro> {
    return this.#r.ler('abrir a alocação', 'round/allocation')
  }

  async #avisos(): Promise<Aviso[]> {
    return (await this.#r.ler<{ people: Aviso[] }>('abrir os avisos', 'round/allocation/messages')).people
  }

  #pessoa(q: Quadro, id: number): Pessoa {
    return this.#r.robo(q.people.find((p) => p.id === id)!.name)!
  }

  #conta(nome: string): string {
    return this.#r.robo(nome)?.conta ?? this.#r.uma.parar('RH: abrir a alocação', 'há alguém que não é robô')
  }
}

/** The same name may be in two places of the tree. */
const chave = (nome: string, topo: string | null): string => `${topo ?? nome} > ${nome}`
const linksDe = (dias: Pagina['days']): string[] => dias.flatMap((d) => d.guidance.map((g) => g.whatsapp ?? ''))
/** The same links, whatever their order. */
const soOs = (links: string[]): string => [...new Set(links.filter((l) => l !== ''))].sort().join(' ')

/** Until when each one worked on the place they leave, for who the page asks about. */
function horas(ensaio: Feito, trabalhou?: string | false): Record<string, string | false> {
  return Object.fromEntries(ensaio.people.filter((p) => p.worked_until !== null).map((p) => [String(p.person), trabalhou ?? p.worked_until!]))
}
