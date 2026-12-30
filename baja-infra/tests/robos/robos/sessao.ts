/**
 * One robot in front of its browser: enters through the forum, as everybody
 * does, and then sends the same requests the app's pages send.
 */
import { NOTA_INTERNA, esperar, type Cena } from './cena.ts'
import { ARQUIVO, Parou } from './diario.ts'
import { COMIDA } from './formulario.ts'
import { Navegador } from './navegador.ts'
import { robosCitados } from './nome.ts'

export interface Resposta<T> {
  status: number
  /** The code of the refusal ("out_of_date"); null when it worked. */
  codigo: string | null
  dados: T
}
type Entrada = { logged_in: boolean; user: { username: string } | null; csrf_token: string | null; login: { action: string; csrf_token: string } }

/** The limits count each minute by itself. One second more, to be sure. */
const UM_MINUTO = 61_000

export class Sessao {
  readonly conta: string
  readonly #cena: Cena
  readonly #navegador: Navegador
  readonly #voluntario: boolean
  #digitou = ''
  #lendoComida = false
  #token = ''

  /** @param voluntario whether what comes back is looked at for other people's data (HR is meant to see it) */
  constructor(cena: Cena, conta: string, voluntario: boolean) {
    this.conta = conta
    this.#cena = cena
    this.#voluntario = voluntario
    this.#navegador = new Navegador(cena.lugar, enderecoDe(Number(conta.slice(-3))))
  }

  async entrar(): Promise<void> {
    const { login } = (await this.pedir<Entrada>('entrar', 'GET', 'session', undefined, [200])).dados
    const r = await this.#navegador.pedir('POST', login.action, new URLSearchParams({ username: this.conta, password: this.#cena.senha, csrf: login.csrf_token }).toString(), {
      'Content-Type': 'application/x-www-form-urlencoded',
      Origin: this.#navegador.site('app'),
    })
    this.#cena.diario.tempo('entrar pelo fórum', r.ms)
    const { dados } = await this.pedir<Entrada>('entrar', 'GET', 'session', undefined, [200])
    if (!dados.logged_in || dados.user?.username !== this.conta) {
      this.parar('entrar', `o fórum não deixou entrar (${r.status}${r.cabecalhos.location?.includes('error=') ? `, ${r.cabecalhos.location.split('error=')[1]}` : ''})`)
    }
    this.#token = dados.csrf_token!
  }

  /**
   * Opens a page of the app as a browser does, which the other requests do
   * not need. The files (programs, styles, letters) only come on the first
   * visit: after it the browser has them.
   */
  async abrirPagina(caminho: string, primeiraVez: boolean): Promise<void> {
    const { diario } = this.#cena
    const buscar = async (passo: string, endereco: string): Promise<string> => {
      const r = await this.#navegador.pedir('GET', new URL(endereco, `${this.#navegador.site('app')}${caminho}`).href).catch((erro: Error) => this.parar(passo, `sem resposta: ${erro.message}`))
      diario.conferir('sem_erro_500', this.conta, passo, r.status < 500, `resposta ${r.status}`)
      if (r.status !== 200) this.parar(passo, `resposta ${r.status}`)
      diario.tempo(passo, r.ms)
      return r.corpo
    }
    const pagina = await buscar('baixar a página', caminho)
    if (!primeiraVez) return
    const arquivos = new Set([...pagina.matchAll(/(?:href|src)="(\.?\/(?:_app|fonts)\/[^"]+)"/g)].map((m) => m[1]!))
    if (arquivos.size === 0) this.parar('baixar a página', 'veio sem os arquivos dela')
    await Promise.all([...arquivos].map((arquivo) => buscar(ARQUIVO, arquivo)))
  }

  /** The browser was closed, or the session ran out. */
  perder(): void {
    this.#navegador.esquecerTudo()
  }

  sair(): void {
    this.#navegador.fechar()
  }

  /**
   * A request to /api/app/. An answer with a status that is not in
   * `aceitos` is a surprise, and the robot stops there.
   *
   * One HR robot does in a minute what a person does in a morning, and meets
   * the limit of requests. It does what the page says: waits, and goes on.
   *
   * @param passo what the person is doing, in the words of the report
   */
  async pedir<T = Record<string, unknown>>(passo: string, metodo: 'GET' | 'POST' | 'PUT' | 'DELETE', caminho: string, corpo?: unknown, aceitos: number[] = [200]): Promise<Resposta<T>> {
    if (this.#voluntario) return this.#pedirUmaVez(passo, metodo, caminho, corpo, aceitos)
    const r = await this.#pedirUmaVez<T>(passo, metodo, caminho, corpo, [...aceitos, 429])
    if (r.status !== 429) return r
    this.#cena.diario.feito('vezes em que o RH teve de esperar, por fazer pedidos demais em um minuto')
    await esperar(UM_MINUTO)
    return this.#pedirUmaVez(passo, metodo, caminho, corpo, aceitos)
  }

  async #pedirUmaVez<T>(passo: string, metodo: 'GET' | 'POST' | 'PUT' | 'DELETE', caminho: string, corpo: unknown, aceitos: number[]): Promise<Resposta<T>> {
    const { diario } = this.#cena
    const cabecalhos: Record<string, string> = { 'Sec-Fetch-Site': 'same-origin' }
    if (metodo !== 'GET') Object.assign(cabecalhos, { Origin: this.#navegador.site('app'), 'X-CSRF-Token': this.#token, 'Content-Type': 'application/json' })
    let r
    try {
      r = await this.#navegador.pedir(metodo, `${this.#navegador.site('app')}/api/app/${caminho}`, corpo === undefined ? null : JSON.stringify(corpo), cabecalhos)
    } catch (erro) {
      return this.parar(passo, `sem resposta: ${(erro as Error).message}`)
    }
    diario.tempo(passo, r.ms)
    diario.conferir('sem_erro_500', this.conta, passo, r.status < 500, `resposta ${r.status}`)
    let dados: T & { code?: string; fields?: Record<string, string> }
    try {
      dados = JSON.parse(r.corpo)
    } catch {
      return this.parar(passo, `resposta ${r.status} que não é JSON`)
    }
    const texto = JSON.stringify(dados)
    if (this.#voluntario) this.#procurarDadosAlheios(passo, texto)
    // The answers about food are only read on purpose (lendoComida). No other page of HR's may have one.
    else if (!this.#lendoComida) diario.conferir('comida_fechada', this.conta, passo, !texto.includes(COMIDA), 'veio a resposta de alguém sobre comida')
    const codigo = r.status === 200 ? null : (dados.code ?? 'sem código')
    // Which fields, and not what the system says about them: a text could quote somebody.
    const campos = Object.keys(dados.fields ?? {})
    if (!aceitos.includes(r.status)) this.parar(passo, `resposta ${r.status} (${codigo}${campos.length === 0 ? '' : `: ${campos.join(', ')}`})`)
    return { status: r.status, codigo, dados }
  }

  /**
   * Asks for a photo, as the page does to show it.
   *
   * @returns "image/jpeg", or the refusal, letter by letter
   */
  async abrirFoto(passo: string, codigo: string, tamanho: 'small' | 'large' = 'small'): Promise<{ status: number; veio: string }> {
    const { diario } = this.#cena
    const r = await this.#navegador.pedir('GET', `${this.#navegador.site('app')}/api/app/photo?code=${codigo}&size=${tamanho}`, null, { 'Sec-Fetch-Site': 'same-origin' }).catch((erro: Error) => this.parar(passo, `sem resposta: ${erro.message}`))
    diario.tempo(passo, r.ms)
    diario.conferir('sem_erro_500', this.conta, passo, r.status < 500, `resposta ${r.status}`)
    const ehFoto = r.cabecalhos['content-type'] === 'image/jpeg' && r.bytes > 1000
    return { status: r.status, veio: ehFoto ? 'image/jpeg' : r.corpo }
  }

  parar(passo: string, detalhe: string): never {
    this.#cena.diario.surpresa(this.conta, passo, detalhe)
    throw new Parou(`${this.conta}: ${passo}: ${detalhe}`)
  }

  /** Meanwhile, `texto` in an answer is only what the person has just typed, and not somebody else's data that got out. */
  async digitando(texto: string, fazer: () => Promise<void>): Promise<void> {
    this.#digitou = texto
    try {
      await fazer()
    } finally {
      this.#digitou = ''
    }
  }

  /** Meanwhile, what people wrote about food is what was asked for. Only for who may read it. */
  async lendoComida<T>(fazer: () => Promise<T>): Promise<T> {
    this.#lendoComida = true
    try {
      return await fazer()
    } finally {
      this.#lendoComida = false
    }
  }

  /** Every robot's name, address and answer about food has its number, so anybody else's is easy to see. Of a photo, the code. */
  #procurarDadosAlheios(passo: string, texto: string): void {
    const donosDasFotos = [...texto.matchAll(/[0-9a-f]{32}/g)].map(([codigo]) => this.#cena.fotos.get(codigo)?.slice(-3) ?? this.conta.slice(-3))
    const alheio = [...robosCitados(this.#digitou === '' ? texto : texto.replaceAll(this.#digitou, '')), ...donosDasFotos].find((n) => n !== this.conta.slice(-3))
    this.#cena.diario.conferir('dados_alheios', this.conta, passo, alheio === undefined, `apareceu algo de robo-${alheio}`)
    this.#cena.diario.conferir('nota_interna', this.conta, passo, !texto.includes(NOTA_INTERNA), 'a nota do RH apareceu')
  }
}

/**
 * Addresses kept by the Internet for examples, one for each robot. They only
 * count where nginx stands behind Caddy (listen-proxied).
 */
export function enderecoDe(numero: number): string {
  if (numero <= 254) return `198.51.100.${numero}`
  if (numero <= 508) return `192.0.2.${numero - 254}`
  return `2001:db8::${numero.toString(16)}`
}
