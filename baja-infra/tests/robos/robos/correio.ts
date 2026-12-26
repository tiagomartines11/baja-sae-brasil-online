/**
 * Reads the robots' mailbox, in Mailpit. A person would open the e-mail and
 * click; the robot reads the text and takes the link.
 *
 * It only ever asks for one robot's address. Mailpit on staging may also hold
 * messages of other tests, and those are not ours to read.
 */
import { esperar } from './cena.ts'

export class Correio {
  readonly #mailpit: string

  constructor(mailpit: string) {
    this.#mailpit = mailpit
  }

  /**
   * The secret of the link to `pagina`, in the newest message to this robot;
   * null when none came in time.
   */
  async segredo(para: string, pagina: string): Promise<string | null> {
    return (await this.link(para, `${pagina}#`))?.split('#')[1] ?? null
  }

  /** The link with `parte` in it, in the newest message to this robot that has one. */
  async link(para: string, parte: string, segundos = 120): Promise<string | null> {
    if (!para.endsWith('@robos.invalid')) throw new Error('Um robô ia abrir a caixa de outra pessoa, e parou.')
    for (const ate = Date.now() + segundos * 1000; Date.now() < ate; await esperar(1000)) {
      const busca = await this.#ler(`search?query=${encodeURIComponent(`to:"${para}"`)}`)
      for (const { ID } of (busca?.messages ?? []) as { ID: string }[]) {
        const texto = String((await this.#ler(`message/${ID}`))?.Text ?? '')
        const link = texto.split(/\s+/).find((palavra) => palavra.includes(parte))
        if (link !== undefined) return link
      }
    }
    return null
  }

  async #ler(caminho: string): Promise<Record<string, unknown> | null> {
    const r = await fetch(`${this.#mailpit}/api/v1/${caminho}`, { signal: AbortSignal.timeout(10_000) })
    return r.ok ? ((await r.json()) as Record<string, unknown>) : null
  }
}
