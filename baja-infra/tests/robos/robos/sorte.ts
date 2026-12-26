/**
 * Chance that repeats itself: the same seed always gives the same people and
 * the same decisions, so a run that found a problem can be run again.
 *
 * Each robot has a chance of its own, made from the seed and a name. If they
 * all drew from one, who answered first would change everybody's decisions.
 */
export class Sorte {
  #estado: number

  constructor(semente: number, nome: string) {
    // FNV-1a: turns the text into a number that looks random.
    let h = 2166136261
    for (const letra of `${semente}:${nome}`) h = Math.imul(h ^ letra.codePointAt(0)!, 16777619)
    this.#estado = h >>> 0
  }

  /** From 0 (included) to 1 (not included). The "mulberry32" recipe. */
  numero(): number {
    this.#estado = (this.#estado + 0x6d2b79f5) >>> 0
    let t = this.#estado
    t = Math.imul(t ^ (t >>> 15), t | 1)
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61)
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296
  }

  /** A whole number between the two, both included. */
  inteiro(de: number, ate: number): number {
    return de + Math.floor(this.numero() * (ate - de + 1))
  }

  um<T>(lista: readonly T[]): T {
    return lista[this.inteiro(0, lista.length - 1)]!
  }

  embaralhar<T>(lista: readonly T[]): T[] {
    const nova = [...lista]
    for (let i = nova.length - 1; i > 0; i--) {
      const j = this.inteiro(0, i)
      ;[nova[i], nova[j]] = [nova[j]!, nova[i]!]
    }
    return nova
  }

  /**
   * Divides `quantos` places by the weights and shuffles them. Not one draw
   * per robot: with 20 robots, luck alone could leave a rare case out, and
   * the small run of CI must have at least one of each.
   */
  repartir<T extends string>(quantos: number, pesos: Readonly<Record<T, number>>): T[] {
    const tipos = (Object.keys(pesos) as T[]).filter((t) => pesos[t] > 0).sort((a, b) => pesos[a] - pesos[b])
    const total = tipos.reduce((soma, t) => soma + pesos[t], 0)
    const lugares = tipos.flatMap((t) => Array<T>(Math.max(1, Math.round((quantos * pesos[t]) / total))).fill(t))
    // Rounding may miss by a few: the most common kind, the last, pays or receives the difference.
    while (lugares.length < quantos) lugares.push(tipos.at(-1)!)
    while (lugares.length > quantos) lugares.pop()
    return this.embaralhar(lugares)
  }

  /** Which of the 0..quantos-1 are chosen: that share of them, and at least one. */
  alguns(quantos: number, parte: number): Set<number> {
    const todos = Array.from({ length: quantos }, (_, i) => i)
    return new Set(this.embaralhar(todos).slice(0, Math.max(1, Math.round(quantos * parte))))
  }
}
