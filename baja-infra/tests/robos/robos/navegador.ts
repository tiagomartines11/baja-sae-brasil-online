/**
 * The robot's browser: remembers cookies, follows the forum's login, and
 * sends the headers a real browser sends. Nothing else of a browser: no
 * page is drawn (the browser tests of baja-web do that).
 *
 * EVERY REQUEST GOES TO ONE ADDRESS, our own nginx, with the site's name in
 * "Host", as Caddy does on staging. An address of any other site is refused,
 * so no answer can send a robot out to the Internet.
 */
import http from 'node:http'

export interface Lugar {
  /** Where nginx is: "http://nginx" */
  alvo: string
  dominio: string
  /** "https" on staging, where Caddy ends the encryption before nginx */
  esquema: 'http' | 'https'
}
export interface Retorno {
  status: number
  cabecalhos: http.IncomingHttpHeaders
  corpo: string
  /** How many bytes came: an image is not text, and cannot be measured by `corpo`. */
  bytes: number
  ms: number
}
interface Biscoito {
  valor: string
  dominio: string
}

export class Navegador {
  readonly #lugar: Lugar
  readonly #agente: http.Agent
  readonly #endereco: string
  #biscoitos = new Map<string, Biscoito>()

  /** @param endereco the IP the robot pretends to have; only believed behind Caddy */
  constructor(lugar: Lugar, endereco: string) {
    this.#lugar = lugar
    this.#endereco = endereco
    this.#agente = new http.Agent({ keepAlive: true, maxSockets: 6 }) // As a browser: six at a time.
  }

  site(nome: 'app' | 'forum'): string {
    return `${this.#lugar.esquema}://${nome}.${this.#lugar.dominio}`
  }

  async pedir(metodo: string, url: string, corpo: string | null = null, cabecalhos: Record<string, string> = {}): Promise<Retorno> {
    const destino = new URL(url)
    if (!destino.hostname.endsWith(`.${this.#lugar.dominio}`)) {
      throw new Error('Um robô ia sair do nosso site, e parou.')
    }
    const alvo = new URL(this.#lugar.alvo)
    const inicio = performance.now()
    return new Promise((resolver, rejeitar) => {
      const pedido = http.request(
        {
          host: alvo.hostname,
          port: alvo.port || 80,
          method: metodo,
          path: destino.pathname + destino.search,
          agent: this.#agente,
          timeout: 60_000,
          headers: {
            Host: destino.hostname,
            // The forum ends a session whose browser changes, so it is always the same.
            'User-Agent': 'Mozilla/5.0 (robo de teste BAJAAPP-133)',
            Accept: '*/*',
            'CF-Connecting-IP': this.#endereco,
            'X-Forwarded-Proto': this.#lugar.esquema,
            ...this.#cookie(destino.hostname),
            ...(corpo === null ? {} : { 'Content-Length': String(Buffer.byteLength(corpo)) }),
            ...cabecalhos,
          },
        },
        (resposta) => {
          const partes: Buffer[] = []
          resposta.on('data', (parte: Buffer) => partes.push(parte))
          resposta.on('error', rejeitar)
          resposta.on('end', () => {
            this.guardarCookies(destino.hostname, resposta.headers['set-cookie'] ?? [])
            const tudo = Buffer.concat(partes)
            resolver({ status: resposta.statusCode ?? 0, cabecalhos: resposta.headers, corpo: tudo.toString('utf8'), bytes: tudo.length, ms: performance.now() - inicio })
          })
        },
      )
      pedido.on('timeout', () => pedido.destroy(new Error('sem resposta em 60 segundos')))
      pedido.on('error', rejeitar)
      pedido.end(corpo ?? undefined)
    })
  }

  /** The session ended: the browser was closed for hours, or the cookies were deleted. */
  esquecerTudo(): void {
    this.#biscoitos.clear()
  }

  fechar(): void {
    this.#agente.destroy()
  }

  /** Public only for the tests. */
  guardarCookies(host: string, linhas: string[]): void {
    for (const linha of linhas) {
      const [par, ...atributos] = linha.split(';').map((parte) => parte.trim())
      const igual = par!.indexOf('=')
      const nome = par!.slice(0, igual)
      const atributo = (qual: string): string | undefined => atributos.find((a) => a.toLowerCase().startsWith(`${qual}=`))?.slice(qual.length + 1)
      const dominio = (atributo('domain') ?? host).replace(/^\./, '').toLowerCase()
      if (host !== dominio && !host.endsWith(`.${dominio}`)) continue // A site cannot set another's cookie.
      const chave = `${dominio} ${nome}`
      const vencido = atributo('max-age') === '0' || (atributo('expires') !== undefined && Date.parse(atributo('expires')!) <= Date.now())
      if (vencido) this.#biscoitos.delete(chave)
      else this.#biscoitos.set(chave, { valor: par!.slice(igual + 1), dominio })
    }
  }

  /**
   * "Secure" is not looked at: Caddy already took the encryption off, and
   * here we stand where it stands.
   */
  #cookie(host: string): Record<string, string> {
    const meus = [...this.#biscoitos].filter(([, b]) => host === b.dominio || host.endsWith(`.${b.dominio}`)).map(([chave, b]) => `${chave.split(' ')[1]}=${b.valor}`)
    return meus.length === 0 ? {} : { Cookie: meus.join('; ') }
  }
}
