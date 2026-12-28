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
    for (const ate = Date.now() + segundos * 1000; Date.now() < ate; await esperar(1000)) {
      for (const ID of await this.#mensagens(para)) {
        const texto = String((await this.#ler(`message/${ID}`))?.Text ?? '')
        const link = texto.split(/\s+/).find((palavra) => palavra.includes(parte))
        if (link !== undefined) return link
      }
    }
    return null
  }

  /** Every message this robot has now, as text, with its subject. */
  async textos(para: string): Promise<string[]> {
    const textos: string[] = []
    for (const ID of await this.#mensagens(para)) {
      const mensagem = await this.#ler(`message/${ID}`)
      textos.push(`${mensagem?.Subject ?? ''}\n${mensagem?.Text ?? ''}`)
    }
    return textos
  }

  /** @returns whether a message with `trecho` in it came in time */
  async esperarTexto(para: string, trecho: string, segundos = 120): Promise<boolean> {
    for (const ate = Date.now() + segundos * 1000; Date.now() < ate; await esperar(1000)) {
      if ((await this.textos(para)).some((texto) => texto.includes(trecho))) return true
    }
    return false
  }

  /** The newest first. */
  async #mensagens(para: string): Promise<string[]> {
    if (!para.endsWith('@robos.invalid')) throw new Error('Um robô ia abrir a caixa de outra pessoa, e parou.')
    const busca = await this.#ler(`search?query=${encodeURIComponent(`to:"${para}"`)}`)
    return ((busca?.messages ?? []) as { ID: string }[]).map((m) => m.ID)
  }

  async #ler(caminho: string): Promise<Record<string, unknown> | null> {
    const r = await fetch(`${this.#mailpit}/api/v1/${caminho}`, { signal: AbortSignal.timeout(10_000) })
    return r.ok ? ((await r.json()) as Record<string, unknown>) : null
  }
}
