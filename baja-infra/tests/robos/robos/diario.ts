/**
 * Writes down what happened in a run: every answer's time, every rule that
 * was checked, everything unexpected.
 *
 * NOTHING PERSONAL GOES IN: robots are named by their account (robo-017), and
 * no text that came from the server is kept, because on staging it could be
 * about a real person.
 */

/** Only a whole season gets as far as the selection. */
const DA_SELECAO = {
  selecao_escondida: 'Antes de sair o resultado, todos leram "Inscrito", e nada na página mudou por causa da seleção',
  resultado_certo: 'Depois de sair o resultado, cada pessoa leu o seu, na hora',
  lider_no_seu: 'Quem lidera uma atividade escreveu a demanda dela, e não conseguiu escrever a de outra',
  limite_de_pedidos: 'Pedidos de chefes foram aceitos só até o limite das regras',
  decidir_antes: 'Com alguém por decidir, não deu para aprovar a seleção',
  sem_atalho: 'Nem o RH conseguiu dar vaga a quem não tem cadastro aprovado ou resposta sobre equipes avaliada',
  aprovacao_a_dois: 'A seleção só valeu depois que duas pessoas do RH aprovaram',
  aprovacao_cai: 'A demanda mudou depois da aprovação, e não deu para publicar sem selecionar de novo',
  sorteio_repete: 'Refazer uma seleção com os mesmos dados deu o mesmo resultado',
  publica_uma_vez: 'O resultado não pôde ser publicado duas vezes',
  previa_certa: 'A prévia da publicação dizia os números certos',
  ultimo_lugar: 'Quando dois do RH chamaram pessoas para a última vaga ao mesmo tempo, só uma entrou',
  rodada_cheia: 'Com o evento cheio, ninguém mais pôde ser chamado',
} as const

/** The rules seen from outside, by the robots. The others are in bastidores/Regras.php, which looks at the database. */
export const REGRAS = {
  sem_erro_500: 'Nenhuma resposta foi um erro do sistema (500)',
  dados_alheios: 'Ninguém recebeu dados de outra pessoa',
  nota_interna: 'O que o RH escreve só para si não chegou à pessoa',
  resultado_escondido: 'O que a pessoa vê não mudou por causa do que o RH decidiu sobre equipes',
  porta_fechada: 'Quem não é do RH não conseguiu abrir nem mudar nada nas páginas do RH',
  conta_criada: 'Quem criou a conta na página do fórum recebeu o e-mail de confirmação e conseguiu usá-la',
  ligacao_certa: 'Cada pessoa foi reconhecida (ou não) como devia ao chegar',
  guardou_certo: 'O que a pessoa mandou é o que o sistema mostra depois',
  rascunho_volta: 'O rascunho estava lá quando a pessoa voltou',
  aba_velha: 'Uma aba antiga não apagou o que foi salvo em outra mais nova',
  recusa_explicada: 'Resposta errada ou em branco foi recusada, dizendo em qual pergunta',
  dois_toques: 'Apertar "enviar" duas vezes funcionou como apertar uma',
  sessao_caiu: 'Com a sessão vencida, o sistema pediu para entrar de novo, sem gravar nada',
  um_decide: 'Quando dois do RH decidiram ao mesmo tempo, só uma decisão valeu',
  perfil_pede: 'O sistema pediu o que faltava no perfil de cada pessoa, e só isso',
  cpf_escondido: 'Do CPF a pessoa só vê o final, e nada diz se ele já é de outra pessoa',
  email_confirmado: 'Um e-mail novo no perfil só valeu depois que a pessoa abriu o link',
  email_calado: 'Nada diz à pessoa que um e-mail já é de outra',
  continua_aprovado: 'Mudar o perfil não mudou a situação do cadastro',
  cpf_de_outro: 'O RH não conseguiu aprovar quem usou o CPF de outra pessoa',
  recado_do_rh: 'Quem teve o cadastro devolvido ou recusado viu o recado do RH',
  ...DA_SELECAO,
} as const
export type Regra = keyof typeof REGRAS

export interface Caso {
  robo: string
  passo: string
  detalhe: string
}
export interface Tempo {
  vezes: number
  tipico_ms: number
  /** 19 of every 20 were at least this quick. */
  quase_todos_ms: number
  pior_ms: number
}
export interface Resultado {
  regras: { codigo: string; frase: string; vezes: number; falhas: Caso[]; da_selecao: boolean }[]
  tempos: (Tempo & { passo: string })[]
  /** Opening day: from arriving to signed up, for who does not have to wait for an e-mail. */
  jornada: Tempo | null
  /** Opening day: the most people who were there at once, and what happened in each minute. */
  ao_mesmo_tempo: number
  minutos: (Tempo & { minuto: number; chegaram: number; surpresas: number })[]
  feitos: Record<string, number>
  surpresas: Caso[]
  robos: number
}

/** The step of loading one of a page's files. */
export const ARQUIVO = 'baixar um arquivo da página'

/** A robot met something it did not expect and cannot go on. Already written down when thrown. */
export class Parou extends Error {}

export class Diario {
  #regras = new Map<Regra, { vezes: number; falhas: Caso[] }>()
  #tempos = new Map<string, number[]>()
  #jornadas: number[] = []
  /** Milliseconds after the opening. Empty in the other modes. */
  #abertura: { inicio: number; pedidos: { em: number; ms: number }[]; chegadas: number[]; surpresas: number[] } | null = null
  #dentro = 0
  #maximo = 0
  #feitos = new Map<string, number>()
  #surpresas: Caso[] = []

  /** Checks a rule once. @returns whether it held */
  conferir(regra: Regra, robo: string, passo: string, certo: boolean, detalhe: string): boolean {
    const r = this.#regras.get(regra) ?? { vezes: 0, falhas: [] }
    r.vezes++
    if (!certo) r.falhas.push({ robo, passo, detalhe })
    this.#regras.set(regra, r)
    return certo
  }

  tempo(passo: string, ms: number): void {
    const lista = this.#tempos.get(passo) ?? []
    lista.push(ms)
    this.#tempos.set(passo, lista)
    // A page's files are many and quick, and would hide how the rest was.
    if (passo !== ARQUIVO) this.#abertura?.pedidos.push({ em: Date.now() - this.#abertura.inicio, ms })
  }

  // ---- Opening day (abertura.ts) ---------------------------------------------

  abriu(): void {
    this.#abertura = { inicio: Date.now(), pedidos: [], chegadas: [], surpresas: [] }
  }

  chegou(): void {
    this.#abertura?.chegadas.push(Date.now() - this.#abertura.inicio)
    this.#maximo = Math.max(this.#maximo, ++this.#dentro)
  }

  saiu(): void {
    this.#dentro--
  }

  jornada(ms: number): void {
    this.#jornadas.push(ms)
  }

  /** For the screen, while it runs. */
  andamento(): string {
    return `${this.#abertura?.chegadas.length ?? 0} chegaram, ${this.#dentro} ainda no site, ${this.#surpresas.length} surpresa(s)`
  }

  #porMinuto(): Resultado['minutos'] {
    const a = this.#abertura
    if (a === null || a.pedidos.length === 0) return []
    const doMinuto = (em: number): number => Math.floor(em / 60_000)
    return Array.from({ length: Math.max(...a.pedidos.map((p) => doMinuto(p.em))) + 1 }, (_, m) => ({
      minuto: m + 1,
      chegaram: a.chegadas.filter((em) => doMinuto(em) === m).length,
      surpresas: a.surpresas.filter((em) => doMinuto(em) === m).length,
      ...medir(a.pedidos.filter((p) => doMinuto(p.em) === m).map((p) => p.ms)),
    }))
  }

  feito(oQue: string, vezes = 1): void {
    this.#feitos.set(oQue, (this.#feitos.get(oQue) ?? 0) + vezes)
  }

  surpresa(robo: string, passo: string, detalhe: string): void {
    this.#surpresas.push({ robo, passo, detalhe })
    this.#abertura?.surpresas.push(Date.now() - this.#abertura.inicio)
  }

  resultado(robos: number): Resultado {
    return {
      robos,
      // Every rule, also the ones nobody checked: "0 times" must be seen, not hidden.
      regras: (Object.keys(REGRAS) as Regra[]).map((codigo) => ({ codigo, frase: REGRAS[codigo], da_selecao: codigo in DA_SELECAO, ...(this.#regras.get(codigo) ?? { vezes: 0, falhas: [] }) })),
      tempos: [...this.#tempos]
        .map(([passo, ms]) => ({ passo, ...medir(ms) }))
        .sort((a, b) => b.pior_ms - a.pior_ms),
      jornada: this.#jornadas.length === 0 ? null : medir(this.#jornadas),
      ao_mesmo_tempo: this.#maximo,
      minutos: this.#porMinuto(),
      feitos: Object.fromEntries([...this.#feitos].sort()),
      surpresas: this.#surpresas,
    }
  }
}

function medir(numeros: number[]): Tempo {
  const ordem = [...numeros].sort((a, b) => a - b)
  const em = (parte: number): number => Math.round(ordem[Math.min(ordem.length - 1, Math.floor(ordem.length * parte))] ?? 0)
  return { vezes: ordem.length, tipico_ms: em(0.5), quase_todos_ms: em(0.95), pior_ms: em(1) }
}
