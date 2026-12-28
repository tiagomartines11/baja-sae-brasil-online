/** What a volunteer does, in order: arrives, asks to be one, signs up, comes back after HR has looked. */
import { Cadastro, type Inscricao } from './cadastro.ts'
import type { Cena } from './cena.ts'
import { criarConta } from './conta-forum.ts'
import { outrosDias } from './formulario.ts'
import type { Evento, Pessoa } from './pessoas.ts'
import { Sessao } from './sessao.ts'
import { Sorte } from './sorte.ts'
import { Tela } from './tela.ts'

export class Voluntario {
  readonly pessoa: Pessoa
  readonly #cena: Cena
  readonly #sessao: Sessao
  readonly #cadastro: Cadastro
  readonly #sorte: Sorte
  /** Kept when the registration was sent: whoever will use this one's CPF waits for it. */
  readonly #enviou: Map<string, Promise<void>>

  constructor(cena: Cena, pessoa: Pessoa, enviou: Map<string, Promise<void>>) {
    this.pessoa = pessoa
    this.#cena = cena
    this.#enviou = enviou
    this.#sessao = new Sessao(cena, pessoa.conta, true)
    this.#sorte = new Sorte(cena.plano.semente, `escolhas de ${pessoa.conta}`)
    this.#cadastro = new Cadastro(cena, pessoa, this.#sessao)
  }

  /** The sign-up form of one event. */
  #tela(evento: Evento): Tela {
    return new Tela(this.#cena, this.pessoa, this.#sessao, this.#sorte, { nome: 'inscrição', caminho: 'volunteer/signup', consulta: `?event=${this.#cena.eventos[evento]}`, fatos: this.#cena.fatos, mais: (aberta) => this.#cadastro.naInscricao(aberta) })
  }

  /** From the first visit to the sign-up. */
  async inscreverSe(avisarQueEnviou: () => void): Promise<void> {
    const { faz } = this.pessoa
    const [primeiro, outro] = this.pessoa.eventos as [Evento, Evento?]
    const inicio = performance.now()
    try {
      if (this.pessoa.cria_conta) await this.#criarConta()
      if (this.#cena.comPaginas) await this.#sessao.abrirPagina('/voluntarios', true)
      await this.#sessao.entrar()
      if (this.#cena.comPaginas) await this.#sessao.abrirPagina('/voluntarios', false) // Back from the forum.
      await this.#cadastro.chegar()
      if (faz.bisbilhota) await this.#bisbilhotar()
      if (faz.usa_cpf_de !== null) await this.#enviou.get(faz.usa_cpf_de)
      await this.#cadastro.fazer()
      avisarQueEnviou()
      if (faz.desiste_no_meio) {
        await this.#sohRascunho(primeiro)
        return
      }
      await this.#cadastro.antesDeInscrever(this.#cena.eventos[primeiro])
      const tela = this.#tela(primeiro)
      await tela.preencherEEnviar((aberta, respostas) => this.#cadastro.errarNaInscricao(aberta, (outros) => tela.mandar(aberta, respostas, [200, 422], outros)))
      this.#cena.diario.feito('inscrições enviadas')
      if (outro !== undefined) await this.#noOutroEvento(outro)
      // Who waited for an e-mail, or for another robot, would not say how quick the site is.
      if (faz.usa_cpf_de === null && ['nova', 'repetida', 'mesmo_email'].includes(this.pessoa.chegada)) this.#cena.diario.jornada(performance.now() - inicio)
      await this.#cadastro.conferirEventos()
      if (faz.tenta_o_outro_evento) await this.#entrarOndeNaoPode()
      await this.#cadastro.mexerNoPerfil()
      if (faz.cancela) await this.#cancelar(primeiro)
    } finally {
      avisarQueEnviou() // Also when it stopped: nobody must wait for ever.
      this.#sessao.sair()
    }
  }

  /** The second event asks for nothing that the first one already asked, except its own form. */
  async #noOutroEvento(evento: Evento): Promise<void> {
    await this.#cadastro.nadaMaisFalta(this.#cena.eventos[evento])
    const tela = this.#tela(evento)
    const aberta = await tela.abrir()
    await tela.enviar(aberta, tela.responder(aberta))
    this.#cena.diario.feito('inscrições no segundo evento de quem já estava em um')
  }

  /** The address of the other event, sent by a friend. The answers are right, and the event is not for this person. */
  async #entrarOndeNaoPode(): Promise<void> {
    const { diario } = this.#cena
    const { conta } = this.pessoa
    const proibida = this.#tela('segundo')
    const { form, not_for_them } = await proibida.olhar()
    diario.conferir('evento_certo', conta, 'abrir um evento que não é para ela', form === null && Boolean(not_for_them), 'abriu o formulário, ou não disse por que não')
    const permitida = this.#tela('primeiro')
    const aberta = await permitida.abrir()
    // Nothing else may be wrong, or the refusal would be about that.
    const respostas = outrosDias(aberta.form!, permitida.responder(aberta), this.#cena.dias_entre_eventos)
    const { status } = await proibida.mandar(aberta, respostas, [200, 409, 422])
    diario.conferir('evento_certo', conta, 'enviar inscrição em um evento que não é para ela', status === 409, `resposta ${status}, e devia ser 409`)
  }

  async #criarConta(): Promise<void> {
    const problema = await criarConta(this.#cena, this.pessoa)
    this.#cena.diario.conferir('conta_criada', this.pessoa.conta, 'criar a conta no fórum', problema === null, problema ?? '')
    if (problema !== null) this.#sessao.parar('criar a conta no fórum', problema)
    this.#cena.diario.feito('contas criadas na página do fórum')
  }

  voltar(): Promise<void> {
    return this.#entrarE(() => this.#cadastro.corrigir())
  }

  mandarOutraFoto(velha: string): Promise<void> {
    return this.#entrarE(() => this.#cadastro.mandarOutraFoto(velha))
  }

  oQueVe(): ReturnType<Cadastro['oQueVe']> {
    return this.#entrarE(() => this.#cadastro.oQueVe())
  }

  async #entrarE<T>(fazer: () => Promise<T>): Promise<T> {
    try {
      await this.#sessao.entrar()
      return await fazer()
    } finally {
      this.#sessao.sair()
    }
  }

  /** Tries the doors that are not for volunteers. All of them must be closed. */
  async #bisbilhotar(): Promise<void> {
    const prog = `prog=${this.#cena.programa}`
    const visto = { state: 'em_analise', sent_at: null }
    // A number that is nobody's: on staging, a small one could be a real person.
    const portas: ['GET' | 'POST', string, unknown?][] = [
      ['GET', `manage/volunteers/registration?${prog}&id=999999999`],
      ['POST', `manage/volunteers/registrations?${prog}`, { filters: { text: this.pessoa.email }, page: 1 }],
      ['POST', `manage/volunteers/registration/approve?${prog}`, { id: 999999999, seen: visto, rank_id: null, without_cpf: true }],
      ['GET', `manage/volunteers/duplicates?${prog}`],
    ]
    for (const [metodo, caminho, corpo] of portas) {
      const { status } = await this.#sessao.pedir('tentar abrir as páginas do RH', metodo, caminho, corpo, [200, 400, 403, 404, 409, 422])
      this.#cena.diario.conferir('porta_fechada', this.pessoa.conta, caminho.split('?')[0]!, status === 403, `resposta ${status}, e devia ser 403`)
    }
  }

  async #sohRascunho(evento: Evento): Promise<void> {
    const tela = this.#tela(evento)
    const aberta = await tela.abrir()
    await tela.salvarRascunho(tela.responder(aberta), aberta.saved?.revision ?? null)
    this.#cena.diario.feito('desistiram no meio da inscrição')
  }

  async #cancelar(evento: Evento): Promise<void> {
    const codigo = this.#cena.eventos[evento]
    const { dados } = await this.#sessao.pedir<{ signup: Inscricao }>('cancelar a inscrição', 'POST', `volunteer/signup/withdraw?event=${codigo}`, { part: null })
    if (dados.signup.state !== 'withdrawn') this.#cena.diario.surpresa(this.pessoa.conta, 'cancelar a inscrição', `ficou "${dados.signup.state}"`)
    this.#cena.diario.feito('inscrições canceladas')
    if (this.pessoa.eventos.length < 2) return
    const outras = ((await this.#cadastro.visao()).me?.signups ?? []).filter((i) => i.event.code !== codigo)
    this.#cena.diario.conferir('eventos_separados', this.pessoa.conta, 'cancelar a inscrição em um dos dois', outras.length === 1 && outras[0]!.state === 'sent', 'a outra inscrição mudou')
  }
}
