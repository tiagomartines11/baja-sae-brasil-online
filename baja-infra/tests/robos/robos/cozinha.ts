/**
 * The caterer, who has to know how many people cannot eat what, on each day,
 * and must not know who.
 *
 * They are one more robot, with one role, on the robots' event only: next to
 * real events, they could not read about anybody else. The list is
 * compared with what the robots themselves answered (comida.ts).
 *
 * Some people answer in their own words, and HR says what the kitchen calls
 * it. For that one has to read what they wrote, so only the robot who may read
 * sensitive answers does it, and it only exists on the test stack. On staging
 * these people stay under "ainda sem nome", and must be counted there.
 */
import { errosDaLista, listaCerta, type Lista, type Prato } from './comida.ts'
import { COMIDA } from './formulario.ts'
import { robosCitados } from './nome.ts'
import type { Pessoa } from './pessoas.ts'
import type { Aviso, Quadro } from './quadro.ts'
import type { Rodada } from './rodada.ts'
import { Sessao } from './sessao.ts'

const CAMINHO = 'manage/volunteers/kitchen'
/** What the person who reads the texts calls them. The second one is written differently, and is the same thing. */
const NOMES = [['Amendoim', 'Camarão'], ['amendoim']]

interface Gente {
  people: { name: string; texts: { form: number; question: number; text: string; names: string[] }[] }[]
}
/** "Ver totais" of one item. Without the kitchen's role, "questions" is null when it is about food. */
interface Totais {
  answered: number
  silent: number
  unconfirmed: number | null
  is_for_kitchen: boolean
  questions: unknown[] | null
}
/** A volunteer who tries the address of the list. @returns the status of the answer */
export type Curiosa = (p: Pessoa, caminho: string) => Promise<number>

export class Cozinha {
  readonly #r: Rodada
  readonly #cozinheiro: Sessao
  readonly #leitor: Sessao | null
  /** See Nomes in comida.ts. */
  readonly #nomes = new Map<string, string[]>()

  constructor(rodada: Rodada, leitor: Sessao | null) {
    this.#r = rodada
    this.#cozinheiro = new Sessao(rodada.cena, rodada.cena.plano.cozinha!, false)
    this.#leitor = leitor
  }

  async entrar(): Promise<void> {
    await this.#cozinheiro.entrar()
  }

  sair(): void {
    this.#cozinheiro.sair()
  }

  /** Every number of the list, as things are now. */
  async conferir(quando: string): Promise<void> {
    const r = this.#r
    const passo = `abrir a lista da cozinha, ${quando}`
    const q = await r.ler<Quadro>('abrir a alocação', 'round/allocation')
    const { people: avisos } = await r.ler<{ people: Aviso[] }>('abrir os avisos', 'round/allocation/messages')
    const { dados } = await this.#cozinheiro.pedir<Lista>(`Cozinha: ${passo}`, 'GET', `${CAMINHO}/list?round=${r.id}`)

    const certa = listaCerta(q.days, q.people.map(({ id, name }) => ({ conta: this.#conta(name), dias: diasDe(id, q, avisos) })), r.cena.comida, this.#nomes)
    const erros = errosDaLista(dados, certa)
    this.#dizer('cozinha_certa', passo, erros.length === 0, erros.join('; '))
    const texto = JSON.stringify(dados)
    this.#dizer('cozinha_sem_nomes', passo, robosCitados(texto).length === 0 && !texto.includes(COMIDA), 'aparece o nome de alguém, ou o que a pessoa escreveu')

    r.feito('vezes em que a lista da cozinha foi conferida')
    if (certa.restrictions.some((l) => l.count.people === 1)) r.feito('listas da cozinha com uma restrição de uma pessoa só')
  }

  /** Who may not see it, and what the caterer may not. */
  async portas(curiosa: Curiosa, pessoa: Pessoa | undefined): Promise<void> {
    const r = this.#r
    const [lista, gente, nome] = [
      ['GET', `${CAMINHO}/list?round=${r.id}`, undefined],
      ['POST', `${CAMINHO}/people`, { round: r.id, purpose: 'teste com robôs', only_unnamed: false }],
      // Nobody's answer: what must be refused is who asks.
      ['POST', `${CAMINHO}/name`, { round: r.id, form: 999999999, question: 999999999, names: ['Amendoim'] }],
    ] as const
    const fechada = async (quem: Sessao, dequem: string, [metodo, caminho, corpo]: typeof lista | typeof gente | typeof nome): Promise<void> => {
      const { status } = await quem.pedir(`${dequem}: tentar abrir o que não pode`, metodo, caminho, corpo, [200, 403, 404, 409, 422])
      this.#dizer('cozinha_fechada', `${dequem}: ${caminho.split('?')[0]}`, status === 403, `resposta ${status}, e devia ser 403`)
    }
    for (const doRh of [r.uma, r.outra]) {
      for (const porta of [lista, gente, nome]) await fechada(doRh, 'RH sem o papel da cozinha', porta)
      this.#dizer('cozinha_fechada', 'RH sem o papel da cozinha: ver de que eventos há lista', (await this.#rodadas(doRh)).length === 0, 'mostra pelo menos um')
    }
    await this.#totais()
    // The other way round: the numbers, and nothing with a name in it.
    for (const porta of [gente, nome]) await fechada(this.#cozinheiro, 'Cozinha', porta)
    const { status } = await this.#cozinheiro.pedir('Cozinha: tentar abrir o que não pode', 'GET', `manage/volunteers/round/allocation?prog=${r.cena.programa}&round=${r.id}`, undefined, [200, 403, 404])
    this.#dizer('cozinha_fechada', 'Cozinha: abrir quem trabalha onde', status === 403, `resposta ${status}, e devia ser 403`)
    const dela = await this.#rodadas(this.#cozinheiro)
    this.#dizer('cozinha_fechada', 'Cozinha: ver de que eventos há lista', dela.length === 1 && dela[0]!.id === r.id && !dela[0]!.may_name, 'não é só a do evento dela, ou diz que pode ler os textos')
    if (pessoa !== undefined) {
      const veio = await curiosa(pessoa, lista[1])
      this.#dizer('cozinha_fechada', 'voluntário: abrir a lista da cozinha', veio === 403, `resposta ${veio}, e devia ser 403`, pessoa.conta)
    }
  }

  /** What HR reads in "Pendências" about each item with questions. The shirts are the control: there the answers must be there. */
  async #totais(): Promise<void> {
    const r = this.#r
    const { items } = await r.ler<{ items: { id: number; kind: string }[] }>('abrir as pendências', 'round/items')
    for (const { id } of items.filter((i) => i.kind === 'perguntas')) {
      const t = await r.ler<Totais>('ver os totais de um item', 'round/items/totals', `&item=${id}`)
      const certo = t.is_for_kitchen ? t.questions === null && t.unconfirmed === null && t.answered + t.silent > 0 : t.questions !== null
      this.#dizer('totais_sem_comida', 'ver os totais de um item', certo, t.is_for_kitchen ? 'veio o que as pessoas responderam sobre comida, ou não veio quantas são' : 'não vieram as respostas de um item que não é de comida')
    }
  }

  /** Gives names to some of the texts, on the test stack. The others go on waiting for one. */
  async darNomes(): Promise<void> {
    const leitor = this.#leitor
    if (leitor === null) return
    const r = this.#r
    const corpo = { round: r.id, purpose: 'teste com robôs', only_unnamed: true }
    const { dados } = await leitor.lendoComida(() => leitor.pedir<Gente>('Cozinha: ler o que as pessoas escreveram', 'POST', `${CAMINHO}/people`, corpo))
    const textos = dados.people.flatMap((p) => p.texts.map((t) => ({ ...t, conta: this.#conta(p.name) })))
    for (const [i, names] of NOMES.entries()) {
      const t = textos[i]
      if (t === undefined) return
      this.#dizer('cozinha_certa', 'ler o que as pessoas escreveram', t.text === `${COMIDA}${t.conta}`, 'o texto não é o que a pessoa escreveu', t.conta)
      await leitor.pedir('Cozinha: dar nome ao que a pessoa escreveu', 'POST', `${CAMINHO}/name`, { round: r.id, form: t.form, question: t.question, names })
      const codigo = Object.entries(this.#prato(t.conta)).find(([, d]) => d.texto !== null)?.[0]
      this.#nomes.set(`${t.conta} ${codigo}`, names)
      r.feito('restrições escritas que ganharam um nome para a cozinha')
    }
  }

  // ---- Shared ------------------------------------------------------------------------

  async #rodadas(quem: Sessao): Promise<{ id: number; may_name: boolean }[]> {
    return (await quem.pedir<{ rounds: { id: number; may_name: boolean }[] }>('Cozinha: ver de que eventos há lista', 'GET', CAMINHO)).dados.rounds
  }

  #prato(conta: string): Prato['item'] {
    const p = this.#r.cena.comida.get(conta)
    return { ...p?.inscricao, ...p?.item }
  }

  #conta(nome: string): string {
    return this.#r.robo(nome)?.conta ?? this.#r.uma.parar('RH: abrir a alocação', 'há alguém que não é robô')
  }

  #dizer(regra: 'cozinha_certa' | 'cozinha_sem_nomes' | 'cozinha_fechada' | 'totais_sem_comida', passo: string, certo: boolean, detalhe: string, quem = '(cozinha)'): void {
    this.#r.cena.diario.conferir(regra, quem, passo, certo, detalhe)
  }
}

/** The days on which somebody eats: where they work, and also where they worked until they left. */
function diasDe(id: number, q: Quadro, avisos: readonly Aviso[]): Set<string> {
  const feitos = (avisos.find((a) => a.id === id)?.days ?? []).filter((d) => d.done.length > 0).map((d) => d.day)
  return new Set([...q.lines.filter((l) => l.placed.some((p) => p.person === id)).map((l) => l.day), ...feitos])
}
