/**
 * Somebody who never signed up has to work, and HR gives them a place in the
 * last days. Only one of the two of HR may do it: it needs a role of its own.
 *
 * The robot that is included has a forum account and is in no list until
 * then (Plano.incluida). HR types who they are, with a wrong address, and
 * corrects it (endereco.ts). They get a link by e-mail, enter with their
 * account, and complete the registration.
 *
 * HR looks people up by CPF, and on staging that could find a real person. So
 * only numbers that the robots invented are typed, and when the answer has a
 * name that is not a robot's, the robots stop, without saying it.
 */
import { recadoPara, type Fora } from './alocacao.ts'
import { NOTA_INTERNA } from './cena.ts'
import { corrigirEndereco, enderecosErrados } from './endereco.ts'
import type { Pessoa } from './pessoas.ts'
import { emDoisLugares, mudaram, type Quadro } from './quadro.ts'
import { PODE_RECUSAR, type Rodada } from './rodada.ts'
import type { Resposta } from './sessao.ts'

interface Achada {
  record: number
  name: string
  state: 'can_include' | 'has_place' | 'signed_up' | 'cannot'
  asks_teams: boolean
}
interface Feito {
  saved: boolean
  mark: string
  is_new: boolean
  sends_link: boolean
  people: { person: number; told: boolean }[]
  board: Quadro | null
}
type Pedido = { who: Record<string, unknown>; teams: { has_ties: boolean; ties: string | null } | null }

export class Inclusao {
  readonly #r: Rodada
  readonly #fora: Fora
  /** The place HR gives: any activity, on the last day. */
  #para: Record<string, unknown> = {}

  constructor(rodada: Rodada, fora: Fora) {
    this.#r = rodada
    this.#fora = fora
  }

  async incluir(): Promise<void> {
    const r = this.#r
    const { incluida } = r.cena.plano
    const q = await this.#quadro()
    if (incluida === null) return
    this.#para = { kind: 'activity', activity: q.activities[0]!.id, day: q.days.at(-1)!, hours: null }
    const semPapel = await r.recusa('procurar alguém sem ter o papel de incluir', 'round/allocation/include/find', { by: 'cpf', typed: incluida.cpf! }, r.outra)
    r.conferir('inclusao_com_papel', 'procurar alguém sem ter o papel de incluir', semPapel, 'conseguiu')
    await this.#quemNaoPode()
    await this.#quemNuncaVeio(incluida)
    await this.#quemSoFoiAoOutroEvento()
  }

  // ---- Who may not be included ---------------------------------------------------

  /** Who is already here, who waits, and whom HR refused: each is found, and none can be included. */
  async #quemNaoPode(): Promise<void> {
    const r = this.#r
    const estados = await r.estados()
    for (const [estado, certo] of [['confirmado', 'has_place'], ['lista_de_espera', 'signed_up'], ['recusado', 'cannot']] as const) {
      // Of those who wait, only who can be called: when HR refused the registration, or what they said about teams, the right answer is another.
      const alguem = this.#dePlano((p) => estados.get(p.conta) === estado && (estado !== 'lista_de_espera' || (p.rh.decisao === 'aprovar' && p.rh.equipe !== 'nao_elegivel')))
      if (alguem === undefined) continue
      const achada = await this.#procurar(alguem)
      r.conferir('inclusao_recusada', 'procurar quem já está no evento', achada?.state === certo, `está "${estado}", e a busca disse "${achada?.state ?? 'não encontrada'}"`, alguem.conta)
      if (achada === null) continue
      const { status } = await this.#pedir({ who: { record: achada.record }, teams: null }, { rehearsal: true })
      r.conferir('inclusao_recusada', 'incluir quem já está no evento', status !== 200, 'foi aceito', alguem.conta)
    }
  }

  // ---- Who may ---------------------------------------------------------------------

  async #quemNuncaVeio(quem: Pessoa): Promise<void> {
    const r = this.#r
    const passo = 'incluir quem nunca se inscreveu'
    const pedido: Pedido = { who: { name: quem.nome, phone: quem.telefone, email: enderecosErrados(quem)[0], cpf: quem.cpf }, teams: { has_ties: false, ties: null } }
    const nada = await this.#procurar(quem)
    const ensaio = (await this.#pedir(pedido, { rehearsal: true }, [200])).dados
    r.conferir('ensaio_nao_salva', `ver o que muda: ${passo}`, nada === null && !ensaio.saved && (await this.#procurar(quem)) === null, 'já existe um cadastro, e ninguém salvou', quem.conta)

    const resposta = await this.#salvar(passo, quem, pedido, ensaio, true)
    // Again, from a page that did not reload: it must not make a second one.
    const { status } = await this.#pedir(pedido, { rehearsal: false, mark: ensaio.mark, reason: NOTA_INTERNA, confirmed: true, tell: true, message: '' })
    r.conferir('inclusao_certa', 'incluir a mesma pessoa outra vez', status !== 200, 'foi aceito', quem.conta)

    // The person's part. Without the link, their account is nobody here.
    const velho = await corrigirEndereco(r, quem)
    await this.#fora.completar(quem, velho)
    const segredo = await r.cena.correio.segredo(quem.email_no_cadastro!, '/voluntarios/entrar')
    r.conferir('link_so_da_pessoa', 'ler a resposta depois de incluir', segredo !== null && ![segredo, velho].some((s) => JSON.stringify(resposta).includes(s)), 'o link estava na página do RH', quem.conta)
    r.conferir('link_so_da_pessoa', 'ver quem falta completar o cadastro', this.#marca(await this.#quadro(), quem)?.must_complete === false, 'completou, e o RH ainda lê que falta', quem.conta)
    const pagina = await this.#fora.atividades(quem, (a) => a.ler())
    const dia = pagina?.days.find((d) => d.day === this.#para.day)
    r.conferir('inclusao_certa', 'ler "Minhas atividades" depois de incluída', (dia?.activities.length ?? 0) > 0 && pagina?.message === recadoPara(quem.conta), 'o lugar ou o recado não está lá', quem.conta)
    r.feito('incluídos que nunca se inscreveram')
  }

  /** Has a registration, and signed up only for the robots' other event, which is on other days. */
  async #quemSoFoiAoOutroEvento(): Promise<void> {
    const alguem = this.#dePlano((p) => p.eventos.length === 1 && p.eventos[0] === 'segundo' && p.rh.decisao === 'aprovar' && (p.equipe.tipo === 'nao' || p.rh.equipe === 'sem_impedimento'))
    if (alguem === undefined) return
    const passo = 'incluir quem já tem cadastro'
    const achada = await this.#procurar(alguem)
    if (!this.#r.conferir('inclusao_certa', passo, achada?.state === 'can_include', `a busca disse "${achada?.state ?? 'não encontrada'}"`, alguem.conta)) return
    const pedido: Pedido = { who: { record: achada!.record }, teams: achada!.asks_teams ? { has_ties: false, ties: null } : null }
    await this.#salvar(passo, alguem, pedido, (await this.#pedir(pedido, { rehearsal: true }, [200])).dados, false)
    this.#r.feito('incluídos que já tinham cadastro')
  }

  async #salvar(passo: string, quem: Pessoa, pedido: Pedido, ensaio: Feito, nova: boolean): Promise<Feito> {
    const r = this.#r
    r.conferir('inclusao_certa', passo, ensaio.is_new === nova && ensaio.sends_link === nova, nova ? 'não ia fazer um cadastro, ou não ia mandar o link' : 'ia fazer outro cadastro, ou mandar um link', quem.conta)
    const antes = await this.#quadro()
    const { dados } = await this.#pedir(pedido, { rehearsal: false, mark: ensaio.mark, reason: `${NOTA_INTERNA}: faltou gente`, confirmed: true, tell: true, message: recadoPara(quem.conta) }, [200])
    const depois = await this.#quadro()
    const eles = depois.people.filter((p) => p.name === quem.nome)
    const lugares = depois.lines.filter((l) => l.placed.some((p) => p.person === eles[0]?.id))
    const certo = dados.saved && dados.people[0]?.told === true && eles.length === 1 && lugares.length === 1 && this.#marca(depois, quem)?.must_complete === nova
    r.conferir('inclusao_certa', passo, certo, 'não ficou com um lugar só, não foi avisada, ou a marca de quem falta completar está errada', quem.conta)
    r.conferir('so_quem_foi_tocado', passo, mudaram(antes, depois).every((id) => id === eles[0]?.id), 'outra pessoa mudou de lugar')
    r.conferir('um_lugar', passo, emDoisLugares(depois).length === 0, 'alguém está em dois lugares no mesmo dia')
    return dados
  }

  // ---- Shared ------------------------------------------------------------------------

  /** Of those who signed up, one with a CPF that is only theirs. */
  #dePlano(serve: (p: Pessoa) => boolean): Pessoa | undefined {
    const { pessoas } = this.#r.cena.plano
    const usados = new Set(pessoas.map((p) => p.faz.usa_cpf_de))
    return pessoas.find((p) => p.cpf !== null && p.faz.usa_cpf_de === null && !usados.has(p.conta) && !p.faz.desiste_no_meio && p.chegada !== 'repetida' && serve(p))
  }

  async #procurar({ cpf }: Pessoa): Promise<Achada | null> {
    const passo = 'procurar alguém pelo CPF'
    const { dados } = await this.#r.mandar<{ people: Achada[] }>(passo, 'round/allocation/include/find', { by: 'cpf', typed: cpf! })
    if (dados.people.some((p) => this.#r.robo(p.name) === undefined)) this.#r.uma.parar(`RH: ${passo}`, 'achou alguém que não é robô')
    return dados.people[0] ?? null
  }

  #pedir(pedido: Pedido, como: Record<string, unknown>, aceitos = PODE_RECUSAR): Promise<Resposta<Feito>> {
    return this.#r.mandar<Feito>(como.rehearsal === true ? 'ver o que uma inclusão faria' : 'incluir alguém sem inscrição', 'round/allocation/include', { ...pedido, to: this.#para, ...como }, this.#r.uma, aceitos)
  }

  #marca(q: Quadro, { nome }: Pessoa): { must_complete: boolean } | null {
    return q.people.find((p) => p.name === nome)?.included ?? null
  }

  #quadro(): Promise<Quadro> {
    return this.#r.ler('abrir a alocação', 'round/allocation')
  }
}
