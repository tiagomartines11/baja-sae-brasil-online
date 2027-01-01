/** What a volunteer does, in order: arrives, asks to be one, signs up, comes back after HR has looked. */
import { Atividades } from './atividades.ts'
import { Cadastro, type Inscricao, type Parte } from './cadastro.ts'
import type { Cena } from './cena.ts'
import { lerComida } from './comida.ts'
import { criarConta } from './conta-forum.ts'
import { outrosDias, preencher, type Formulario, type Respostas } from './formulario.ts'
import type { Evento, Pessoa } from './pessoas.ts'
import { Sessao } from './sessao.ts'
import { Sorte } from './sorte.ts'
import { Tela, diferentes } from './tela.ts'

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
      await tela.preencherEEnviar((aberta, respostas) => {
        // What they say to one event is not for the caterer of the other.
        if (primeiro === 'primeiro') this.#cena.comida.set(this.pessoa.conta, { inscricao: lerComida(aberta.form!, respostas), item: {} })
        return this.#cadastro.errarNaInscricao(aberta, (outros) => tela.mandar(aberta, respostas, [200, 422], outros))
      })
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

  /** HR found an old record that may be this person's, and the system asked at the address of that record. */
  dizerSouEu(): Promise<void> {
    return this.#entrarE(() => this.#cadastro.dizerSouEu())
  }

  /** @param velho the secret of a link that must no longer work */
  completar(velho: string): Promise<void> {
    return this.#entrarE(() => this.#cadastro.completar(velho))
  }

  mandarOutraFoto(velha: string): Promise<void> {
    return this.#entrarE(() => this.#cadastro.mandarOutraFoto(velha))
  }

  oQueVe(): ReturnType<Cadastro['oQueVe']> {
    return this.#entrarE(() => this.#cadastro.oQueVe())
  }

  // ---- After the result ---------------------------------------------------------

  /**
   * "Confirmar que vou", and then what HR still asks of who has a place.
   *
   * @param soDela the one with the restriction that nobody else has: see preencher()
   */
  confirmarVaga(parte: string, temVaga: boolean, soDela = false): Promise<void> {
    return this.#entrarE(async () => {
      const { diario } = this.#cena
      const { status, dados } = await this.#sessao.pedir<{ signup: Inscricao }>('confirmar que vai', 'POST', `volunteer/signup/confirm?${this.#noEvento}`, { part: parte }, [200, 404, 409])
      const minha = status === 200 ? dados.signup.parts.find((p) => p.code === parte) : undefined
      const certo = temVaga ? minha?.state === 'confirmado' && minha.confirm === null : status !== 200
      diario.conferir('confirma_vaga', this.pessoa.conta, 'confirmar que vai', certo, temVaga ? `resposta ${status}, e está "${minha?.state}"` : 'não tem vaga, e conseguiu')
      if (!temVaga || minha === undefined) return
      diario.feito('confirmaram que vão')
      for (const item of minha.to_do.filter((i) => i.kind === 'questions')) await this.#responderItem(minha, item.code, soDela)
    })
  }

  async #responderItem({ code }: Parte, item: string, soDela: boolean): Promise<void> {
    const { diario } = this.#cena
    const endereco = `volunteer/signup/item?${this.#noEvento}&part=${code}&item=${item}`
    type Item = { form: Formulario; answers: Respostas; may_keep: boolean; item: { is_done: boolean } }
    const { form, may_keep } = (await this.#sessao.pedir<Item>('abrir o que falta responder', 'GET', endereco)).dados
    const respostas = preencher(form, {}, this.pessoa, this.#sorte, soDela)
    await this.#sessao.pedir('responder o que falta', 'POST', endereco, { version_id: form.version_id, answers: respostas, keep: may_keep })
    const prato = this.#cena.comida.get(this.pessoa.conta) ?? { inscricao: {}, item: {} }
    this.#cena.comida.set(this.pessoa.conta, { ...prato, item: { ...prato.item, ...lerComida(form, respostas) } })
    const depois = (await this.#sessao.pedir<Item>('abrir o que falta responder', 'GET', endereco)).dados
    const mudou = diferentes(form, respostas, depois.answers)
    diario.conferir('guardou_certo', this.pessoa.conta, 'reler o que respondeu depois do resultado', depois.item.is_done && mudou.length === 0, `diferente do que mandou, ou ainda falta: ${mudou.join(', ')}`)
    diario.feito('respostas ao que o RH pede de quem tem vaga')
  }

  /** An address that is not for volunteers. @returns the status of the answer */
  tentar(caminho: string): Promise<number> {
    return this.#entrarE(async () => (await this.#sessao.pedir('tentar abrir a lista da cozinha', 'GET', caminho, undefined, [200, 403, 404])).status)
  }

  /** Leaves one part of the event; the others stay. */
  desistirDe(parte: string): Promise<void> {
    return this.#entrarE(async () => {
      const { dados } = await this.#sessao.pedir<{ signup: Inscricao }>('desistir da vaga', 'POST', `volunteer/signup/withdraw?${this.#noEvento}`, { part: parte })
      const estado = dados.signup.parts.find((p) => p.code === parte)?.state
      if (estado !== 'desistiu') this.#cena.diario.surpresa(this.pessoa.conta, 'desistir da vaga', `ficou "${estado}"`)
      this.#cena.diario.feito('desistiram depois do resultado')
    })
  }

  /** Something on "Minhas atividades", about one part of the event. */
  emAtividades<T>(parte: string, fazer: (a: Atividades) => Promise<T>): Promise<T> {
    return this.#entrarE(() => fazer(new Atividades(this.#cena, this.pessoa, this.#sessao, parte)))
  }

  get #noEvento(): string {
    return `event=${this.#cena.eventos.primeiro}`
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
