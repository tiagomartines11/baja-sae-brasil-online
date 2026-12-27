/** What a volunteer does, in order: arrives, asks to be one, signs up, comes back after HR has looked. */
import { Cadastro, type Inscricao } from './cadastro.ts'
import type { Cena } from './cena.ts'
import { criarConta } from './conta-forum.ts'
import type { Respostas } from './formulario.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao } from './sessao.ts'
import { Sorte } from './sorte.ts'
import { Tela, type Aberta } from './tela.ts'

export class Voluntario {
  readonly pessoa: Pessoa
  readonly #cena: Cena
  readonly #sessao: Sessao
  readonly #cadastro: Cadastro
  readonly #inscricao: Tela
  /** Kept when the registration was sent: whoever will use this one's CPF waits for it. */
  readonly #enviou: Map<string, Promise<void>>

  constructor(cena: Cena, pessoa: Pessoa, enviou: Map<string, Promise<void>>) {
    this.pessoa = pessoa
    this.#cena = cena
    this.#enviou = enviou
    this.#sessao = new Sessao(cena, pessoa.conta, true)
    const sorte = new Sorte(cena.plano.semente, `escolhas de ${pessoa.conta}`)
    this.#cadastro = new Cadastro(cena, pessoa, this.#sessao)
    this.#inscricao = new Tela(cena, pessoa, this.#sessao, sorte, { nome: 'inscrição', caminho: 'volunteer/signup', consulta: `?event=${cena.evento}`, fatos: cena.fatos, mais: (aberta) => this.#cadastro.naInscricao(aberta) })
  }

  /** From the first visit to the sign-up. */
  async inscreverSe(avisarQueEnviou: () => void): Promise<void> {
    const { faz } = this.pessoa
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
        await this.#sohRascunho()
        return
      }
      await this.#cadastro.antesDeInscrever()
      await this.#inscricao.preencherEEnviar((aberta, respostas) => this.#equipesEmBranco(aberta, respostas))
      this.#cena.diario.feito('inscrições enviadas')
      // Who waited for an e-mail, or for another robot, would not say how quick the site is.
      if (faz.usa_cpf_de === null && ['nova', 'repetida', 'mesmo_email'].includes(this.pessoa.chegada)) this.#cena.diario.jornada(performance.now() - inicio)
      await this.#cadastro.mexerNoPerfil()
      if (faz.cancela) await this.#cancelar()
    } finally {
      avisarQueEnviou() // Also when it stopped: nobody must wait for ever.
      this.#sessao.sair()
    }
  }

  /** Who is on file answers about teams here, and some first send only spaces. */
  async #equipesEmBranco(aberta: Aberta, respostas: Respostas): Promise<void> {
    if (aberta.teams.text !== null || this.pessoa.equipe.tipo !== 'em_branco') return
    const r = await this.#inscricao.mandar(aberta, respostas, [200, 422], { teams: '   ' })
    this.#cena.diario.conferir('recusa_explicada', this.pessoa.conta, 'só espaços na pergunta sobre equipes', Boolean(r.dados.fields?.teams), r.codigo === null ? 'foi aceito' : 'foi recusado sem dizer qual campo')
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

  oQueVe(): ReturnType<Cadastro['oQueVe']> {
    return this.#entrarE(() => this.#cadastro.oQueVe())
  }

  /** Leaves one part of the event, after the result. */
  desistirDe(parte: string): Promise<void> {
    return this.#entrarE(async () => {
      const { dados } = await this.#sessao.pedir<{ signup: Inscricao }>('desistir da vaga', 'POST', `volunteer/signup/withdraw?event=${this.#cena.evento}`, { part: parte })
      const agora = dados.signup.parts.find((p) => p.code === parte)?.state
      if (agora !== 'desistiu') this.#sessao.parar('desistir da vaga', `ficou "${agora}"`)
      this.#cena.diario.feito('selecionados que desistiram')
    })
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

  async #sohRascunho(): Promise<void> {
    const aberta = await this.#inscricao.abrir()
    await this.#inscricao.salvarRascunho(this.#inscricao.responder(aberta), aberta.saved?.revision ?? null)
    this.#cena.diario.feito('desistiram no meio da inscrição')
  }

  async #cancelar(): Promise<void> {
    const { dados } = await this.#sessao.pedir<{ signup: Inscricao }>('cancelar a inscrição', 'POST', `volunteer/signup/withdraw?event=${this.#cena.evento}`, { part: null })
    if (dados.signup.state !== 'withdrawn') this.#cena.diario.surpresa(this.pessoa.conta, 'cancelar a inscrição', `ficou "${dados.signup.state}"`)
    this.#cena.diario.feito('inscrições canceladas')
  }
}
