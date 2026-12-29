/**
 * Opening day: sign-up opens, and people arrive in a few minutes.
 *
 * NOBODY WAITS FOR ANYBODY. In the other modes a queue lets a few in at a
 * time, so a slow site only makes the run longer. Real people don't queue:
 * they arrive while the others are still there, and a site that cannot keep up
 * gets fuller and fuller. That is what has to be seen here.
 */
import { esperar } from './cena.ts'
import type { Diario } from './diario.ts'
import { Sorte } from './sorte.ts'

/**
 * When each one arrives, in milliseconds after the opening. Most come at
 * once, when the news goes out: half of them in the first quarter of the time.
 */
export function horarios(semente: number, quantos: number, minutos: number): number[] {
  const s = new Sorte(semente, 'abertura')
  return Array.from({ length: quantos }, () => Math.round(s.numero() ** 2 * minutos * 60_000)).sort((a, b) => a - b)
}

/**
 * The brake. When more than half of the last twenty who finished had to give
 * up, the site is already down, and sending more people would only hurt the
 * server, which has other things to do.
 */
export class Freio {
  static readonly OLHA = 20
  #ultimos: boolean[] = []

  terminou(conseguiu: boolean): void {
    this.#ultimos = [...this.#ultimos, conseguiu].slice(-Freio.OLHA)
  }

  get puxado(): boolean {
    return this.#ultimos.length === Freio.OLHA && this.#ultimos.filter((conseguiu) => !conseguiu).length > Freio.OLHA / 2
  }
}

/**
 * @param entrar what one person does, from arriving to signed up; says whether they managed
 * @returns how many never arrived, because of the brake
 */
export async function abrir<T>(pessoas: readonly T[], quando: readonly number[], entrar: (pessoa: T) => Promise<boolean>, diario: Diario, contar: (texto: string) => void): Promise<number> {
  const freio = new Freio()
  const dentro: Promise<void>[] = []
  diario.abriu()
  const inicio = Date.now()
  const aviso = setInterval(() => contar(`${diario.andamento()}`), 30_000)
  try {
    for (const [i, pessoa] of pessoas.entries()) {
      await esperar(inicio + quando[i]! - Date.now())
      if (freio.puxado) {
        contar('MUITA GENTE NÃO CONSEGUIU. Ninguém mais vai chegar.')
        return pessoas.length - i
      }
      diario.chegou()
      dentro.push(entrar(pessoa).then((conseguiu) => {
        diario.saiu()
        freio.terminou(conseguiu)
      }))
    }
    return 0
  } finally {
    await Promise.all(dentro)
    clearInterval(aviso)
  }
}
