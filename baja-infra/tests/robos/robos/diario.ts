/**
 * Writes down what happened in a run: every answer's time, every rule that
 * was checked, everything unexpected.
 *
 * NOTHING PERSONAL GOES IN: robots are named by their account (robo-017), and
 * no text that came from the server is kept, because on staging it could be
 * about a real person.
 */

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
  continua_aprovado: 'Mudar o perfil não mudou a situação do cadastro',
  cpf_de_outro: 'O RH não conseguiu aprovar quem usou o CPF de outra pessoa',
  recado_do_rh: 'Quem teve o cadastro devolvido ou recusado viu o recado do RH',
} as const
export type Regra = keyof typeof REGRAS

export interface Caso {
  robo: string
  passo: string
  detalhe: string
}
export interface Resultado {
  regras: { codigo: string; frase: string; vezes: number; falhas: Caso[] }[]
  tempos: { passo: string; vezes: number; tipico_ms: number; pior_ms: number }[]
  feitos: Record<string, number>
  surpresas: Caso[]
  robos: number
}

/** A robot met something it did not expect and cannot go on. Already written down when thrown. */
export class Parou extends Error {}

export class Diario {
  #regras = new Map<Regra, { vezes: number; falhas: Caso[] }>()
  #tempos = new Map<string, number[]>()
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
  }

  feito(oQue: string): void {
    this.#feitos.set(oQue, (this.#feitos.get(oQue) ?? 0) + 1)
  }

  surpresa(robo: string, passo: string, detalhe: string): void {
    this.#surpresas.push({ robo, passo, detalhe })
  }

  resultado(robos: number): Resultado {
    return {
      robos,
      // Every rule, also the ones nobody checked: "0 times" must be seen, not hidden.
      regras: (Object.keys(REGRAS) as Regra[]).map((codigo) => ({ codigo, frase: REGRAS[codigo], ...(this.#regras.get(codigo) ?? { vezes: 0, falhas: [] }) })),
      tempos: [...this.#tempos]
        .map(([passo, ms]) => ({ passo, vezes: ms.length, tipico_ms: mediana(ms), pior_ms: Math.round(Math.max(...ms)) }))
        .sort((a, b) => b.pior_ms - a.pior_ms),
      feitos: Object.fromEntries([...this.#feitos].sort()),
      surpresas: this.#surpresas,
    }
  }
}

function mediana(numeros: number[]): number {
  const ordem = [...numeros].sort((a, b) => a - b)
  return Math.round(ordem[Math.floor(ordem.length / 2)]!)
}
