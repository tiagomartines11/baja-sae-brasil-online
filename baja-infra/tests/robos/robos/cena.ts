/** What every robot of a run shares. */
import type { Prato } from './comida.ts'
import type { Correio } from './correio.ts'
import type { Diario } from './diario.ts'
import type { Fatos } from './formulario.ts'
import type { Lugar } from './navegador.ts'
import type { Evento, Plano } from './pessoas.ts'

export interface Cena {
  lugar: Lugar
  plano: Plano
  /** Of every robot's account; made for this run. */
  senha: string
  /** From bastidores/Preparo.php: the codes of the robots' two events. */
  eventos: Record<Evento, string>
  /** The first one, as HR's lists show it, and its code in the list of competitions. */
  nome_do_evento: string
  competicao: string
  /** The second starts this many days after the first. */
  dias_entre_eventos: number
  programa: string
  /** What HR set up here. On the test stack, all of it. */
  pede: { foto: boolean; regras: boolean; comida: boolean }
  /** Of the sign-up form. */
  fatos: Fatos
  /** Opening day: also load the pages and their files, as a browser does before it asks for anything. */
  comPaginas: boolean
  diario: Diario
  correio: Correio
  /** The code of each robot's photo => their account. With it the curious ones try to see somebody else's. */
  fotos: Map<string, string>
  /** Account => what they said they cannot eat at the first event. For the caterer's numbers: see cozinha.ts. */
  comida: Map<string, Prato>
}

/** What HR writes for itself starts with this, so that it can be recognised if it ever reaches a volunteer. */
export const NOTA_INTERNA = 'NOTA-INTERNA-DO-RH'

/** Runs `fazer` for each one, never more than `juntos` at the same time. */
export async function emFila<T>(lista: readonly T[], juntos: number, fazer: (item: T) => Promise<unknown>): Promise<void> {
  const fila = [...lista]
  const caixas = Array.from({ length: Math.min(juntos, fila.length) }, async () => {
    for (let item = fila.shift(); item !== undefined; item = fila.shift()) await fazer(item)
  })
  await Promise.all(caixas)
}

export const esperar = (ms: number): Promise<void> => new Promise((pronto) => setTimeout(pronto, Math.max(0, ms)))
