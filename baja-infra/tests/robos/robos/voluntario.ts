/** What a volunteer does: arrives, fills in the registration, signs up, comes back after HR has looked. */
import type { Cena } from './cena.ts'
import { cpfErrado, cpfInventado } from './cpf.ts'
import { perguntaSobre, preencher, type Fatos, type Formulario, type Respostas } from './formulario.ts'
import type { Pessoa } from './pessoas.ts'
import { Sessao } from './sessao.ts'
import { Sorte } from './sorte.ts'

type Estado = { state: string; label: string; sent_at: string | null; message: string | null } | null
interface Tela {
  form: Formulario | null
  privacy: { id: number } | null
  answers: Respostas
  saved: { revision: number; is_draft: boolean } | null
  status?: Estado
  signup?: Inscricao | null
}
interface Inscricao {
  state: string
  parts: { code: string; state: string; label: string }[]
}
interface Visao {
  me: { first_name: string; registration: Estado; signups: Inscricao[] } | null
}
/** The two forms work alike. */
interface Qual {
  nome: string
  caminho: string
  consulta: string
  fatos: Fatos
}

export class Voluntario {
  readonly pessoa: Pessoa
  readonly #cena: Cena
  readonly #sessao: Sessao
  readonly #sorte: Sorte
  /** Kept when the registration was sent: whoever will use this one's CPF waits for it. */
  readonly #enviou: Map<string, Promise<void>>

  constructor(cena: Cena, pessoa: Pessoa, enviou: Map<string, Promise<void>>) {
    this.pessoa = pessoa
    this.#cena = cena
    this.#enviou = enviou
    this.#sessao = new Sessao(cena, pessoa.conta, true)
    this.#sorte = new Sorte(cena.plano.semente, `escolhas de ${pessoa.conta}`)
  }

  get #cadastro(): Qual {
    return { nome: 'cadastro', caminho: 'volunteer/registration', consulta: '', fatos: this.#cena.fatos.cadastro }
  }

  get #inscricao(): Qual {
    return { nome: 'inscrição', caminho: 'volunteer/signup', consulta: `?event=${this.#cena.evento}`, fatos: this.#cena.fatos.inscricao }
  }

  /** From the first visit to the sign-up. */
  async inscreverSe(avisarQueEnviou: () => void): Promise<void> {
    try {
      await this.#sessao.entrar()
      await this.#chegar()
      if (this.pessoa.faz.bisbilhota) await this.#bisbilhotar()
      if (this.pessoa.faz.usa_cpf_de !== null) await this.#enviou.get(this.pessoa.faz.usa_cpf_de)
      await this.#preencherEEnviar(this.#cadastro)
      this.#cena.diario.feito('cadastros enviados')
      avisarQueEnviou()
      if (this.pessoa.faz.desiste_no_meio) {
        await this.#sohRascunho()
        return
      }
      await this.#preencherEEnviar(this.#inscricao)
      this.#cena.diario.feito('inscrições enviadas')
      if (this.pessoa.faz.cancela) await this.#cancelar()
    } finally {
      avisarQueEnviou() // Also when it stopped: nobody must wait for ever.
      this.#sessao.sair()
    }
  }

  /** After HR has decided: reads the answer, and corrects what HR asked for. */
  async voltar(): Promise<void> {
    const { diario } = this.#cena
    try {
      await this.#sessao.entrar()
      const cadastro = (await this.#visao()).me?.registration ?? null
      if (cadastro?.state === 'falta_informacao') {
        diario.conferir('recado_do_rh', this.pessoa.conta, 'ler o recado do RH', Boolean(cadastro.message), 'sem recado')
        const tela = await this.#abrir(this.#cadastro)
        await this.#enviar(this.#cadastro, tela, preencher(tela.form!, this.#cena.fatos.cadastro, { ...this.pessoa, cpf: this.#meuCpf() }, this.#sorte))
        diario.feito('cadastros corrigidos a pedido do RH')
      } else if (cadastro?.state === 'recusado') {
        diario.conferir('recado_do_rh', this.pessoa.conta, 'ler o recado do RH', Boolean(cadastro.message), 'sem recado')
        const { dados } = await this.#sessao.pedir<Tela>('abrir o cadastro', 'GET', 'volunteer/registration')
        if (dados.form !== null) diario.surpresa(this.pessoa.conta, 'abrir o cadastro', 'recusado, mas ainda recebe o formulário')
      }
    } finally {
      this.#sessao.sair()
    }
  }

  /**
   * Everything the person can read about where they stand, without what is
   * only theirs (names, dates), to compare with others in the same place.
   */
  async oQueVe(): Promise<string> {
    try {
      await this.#sessao.entrar()
      const { me } = await this.#visao()
      const { dados } = await this.#sessao.pedir<{ team_relation: string | null }>('abrir meus dados', 'GET', 'my-data')
      return JSON.stringify([
        me?.registration && { ...me.registration, sent_at: me.registration.sent_at !== null },
        (me?.signups ?? []).map((i) => ({ ...i, sent_at: null })),
        Object.keys(dados).sort(),
      ])
    } finally {
      this.#sessao.sair()
    }
  }

  // ---- Arriving --------------------------------------------------------------

  async #chegar(): Promise<void> {
    const { chegada, conta, nome } = this.pessoa
    await this.#visao()
    const { dados } = await this.#sessao.pedir<{ first_name: string | null; connected_now: boolean }>('chegar', 'POST', 'volunteer/arrive', {})
    const reconhecida = dados.first_name !== null
    this.#cena.diario.conferir('ligacao_certa', conta, 'chegar', reconhecida === (chegada === 'mesmo_email'), reconhecida ? 'foi reconhecida, e não devia' : 'não foi reconhecida, e devia')
    if (reconhecida) return
    if (chegada === 'pede_link' || chegada === 'convidada') {
      await this.#usarLink()
      return
    }
    // Also "mesmo_email" that was not recognised: the person would go on as new.
    const comecar = (): Promise<unknown> => this.#sessao.pedir('dizer que é a primeira vez', 'POST', 'volunteer/start', { name: nome })
    await (this.pessoa.faz.aperta_duas_vezes ? Promise.all([comecar(), comecar()]) : comecar())
  }

  async #usarLink(): Promise<void> {
    const { chegada, conta, email_no_cadastro } = this.pessoa
    if (chegada === 'pede_link') await this.#sessao.pedir('pedir o link', 'POST', 'volunteer/ask-link', { email: email_no_cadastro })
    const secret = await this.#cena.correio.segredo(email_no_cadastro!, '/voluntarios/entrar')
    if (secret === null) this.#sessao.parar('esperar o e-mail com o link', 'o e-mail não chegou em 2 minutos')
    await this.#sessao.pedir('abrir o link', 'POST', 'volunteer/read-link', { secret })
    await this.#sessao.pedir('usar o link', 'POST', 'volunteer/use-link', { secret })
    const { me } = await this.#visao()
    this.#cena.diario.conferir('ligacao_certa', conta, 'usar o link', me !== null, 'usou o link e não foi reconhecida')
  }

  async #visao(): Promise<Visao> {
    return (await this.#sessao.pedir<Visao>('abrir a página de voluntários', 'GET', 'volunteer')).dados
  }

  /** Tries the doors that are not for volunteers. All of them must be closed. */
  async #bisbilhotar(): Promise<void> {
    const prog = `prog=${this.#cena.programa}`
    const visto = { state: 'em_analise', sent_at: null }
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

  // ---- The forms -------------------------------------------------------------

  async #preencherEEnviar(qual: Qual): Promise<void> {
    const { faz, conta } = this.pessoa
    const { diario } = this.#cena
    let tela = await this.#abrir(qual)
    const respostas = preencher(tela.form!, qual.fatos, this.pessoa, this.#sorte)

    if (faz.rascunho_e_volta) {
      const metade = Object.fromEntries(Object.entries(respostas).slice(0, Math.ceil(Object.keys(respostas).length / 2)))
      await this.#salvarRascunho(qual, metade, tela.saved?.revision ?? null)
      this.#sessao.perder()
      await this.#sessao.entrar()
      tela = await this.#abrir(qual)
      const faltam = diferentes(metade, tela.answers)
      diario.conferir('rascunho_volta', conta, `voltar ao rascunho do ${qual.nome}`, faltam.length === 0, `mudou ou sumiu: ${faltam.join(', ')}`)
    }
    if (faz.duas_abas) await this.#duasAbas(qual, tela, respostas)
    if (qual.caminho === 'volunteer/registration') await this.#errarPrimeiro(qual, tela, respostas)
    if (faz.sessao_cai) {
      this.#sessao.perder()
      const { status } = await this.#mandar(qual, tela, respostas, [200, 401, 403])
      diario.conferir('sessao_caiu', conta, `enviar ${qual.nome}`, status === 401, `resposta ${status}, e devia ser 401`)
      await this.#sessao.entrar()
    }
    await this.#enviar(qual, tela, respostas)
    if (faz.corrige) await this.#enviar(qual, await this.#abrir(qual), respostas)
  }

  async #abrir(qual: Qual): Promise<Tela> {
    const { dados } = await this.#sessao.pedir<Tela>(`abrir ${qual.nome}`, 'GET', qual.caminho + qual.consulta)
    if (dados.form === null || dados.privacy === null) this.#sessao.parar(`abrir ${qual.nome}`, 'veio sem o formulário')
    return dados
  }

  #mandar(qual: Qual, tela: Tela, answers: Respostas, aceitos: number[]) {
    return this.#sessao.pedir<{ fields?: Record<string, string> }>(`enviar ${qual.nome}`, 'POST', qual.caminho + qual.consulta, { version_id: tela.form!.version_id, privacy_id: tela.privacy!.id, answers }, aceitos)
  }

  /** Sends it, once or with two taps, and looks at what the system kept. */
  async #enviar(qual: Qual, tela: Tela, respostas: Respostas): Promise<void> {
    if (this.pessoa.faz.aperta_duas_vezes) {
      const toques = await Promise.all([1, 2].map(() => this.#mandar(qual, tela, respostas, [200, 409, 429])))
      this.#cena.diario.conferir('dois_toques', this.pessoa.conta, `enviar ${qual.nome}`, toques.some((t) => t.status === 200), 'nenhum dos dois envios funcionou')
    } else {
      await this.#mandar(qual, tela, respostas, [200])
    }
    const mudou = diferentes(respostas, (await this.#abrir(qual)).answers)
    this.#cena.diario.conferir('guardou_certo', this.pessoa.conta, `reler ${qual.nome}`, mudou.length === 0, `diferente do que mandou: ${mudou.join(', ')}`)
  }

  async #salvarRascunho(qual: Qual, answers: Respostas, revision: number | null, aceitos = [200]) {
    return this.#sessao.pedir<{ revision: number }>(`salvar rascunho do ${qual.nome}`, 'PUT', `${qual.caminho}/draft${qual.consulta}`, { answers, revision }, aceitos)
  }

  /** The same form open twice. The second one saves; then the first, which does not know it. */
  async #duasAbas(qual: Qual, velha: Tela, respostas: Respostas): Promise<void> {
    const nova = await this.#salvarRascunho(qual, respostas, velha.saved?.revision ?? null)
    const r = await this.#salvarRascunho(qual, {}, velha.saved?.revision ?? null, [200, 409])
    this.#cena.diario.conferir('aba_velha', this.pessoa.conta, `salvar ${qual.nome} na aba velha`, r.codigo === 'out_of_date', 'a aba velha gravou por cima')
    await this.#salvarRascunho(qual, respostas, nova.dados.revision)
  }

  /** Mistakes a person makes before getting it right. */
  async #errarPrimeiro(qual: Qual, tela: Tela, respostas: Respostas): Promise<void> {
    const erros: [string | undefined, unknown][] = []
    if (this.pessoa.faz.erra_cpf) erros.push([perguntaSobre(qual.fatos, 'pessoa.cpf'), cpfErrado(this.pessoa.cpf!)])
    if (this.pessoa.equipe.tipo === 'em_branco') erros.push([perguntaSobre(qual.fatos, 'relacao_equipes'), '   '])
    for (const [codigo, errada] of erros) {
      if (codigo === undefined || !(codigo in respostas)) continue // HR's form does not ask it.
      const r = await this.#mandar(qual, tela, { ...respostas, [codigo]: errada }, [200, 422])
      this.#cena.diario.conferir('recusa_explicada', this.pessoa.conta, `errar "${codigo}"`, r.codigo === 'invalid_fields' && codigo in (r.dados.fields ?? {}), 'a resposta errada foi aceita, ou não disse qual era')
    }
  }

  async #sohRascunho(): Promise<void> {
    const tela = await this.#abrir(this.#inscricao)
    await this.#salvarRascunho(this.#inscricao, preencher(tela.form!, this.#cena.fatos.inscricao, this.pessoa, this.#sorte), tela.saved?.revision ?? null)
    this.#cena.diario.feito('desistiram no meio da inscrição')
  }

  async #cancelar(): Promise<void> {
    const { dados } = await this.#sessao.pedir<{ signup: Inscricao }>('cancelar a inscrição', 'POST', `volunteer/signup/withdraw?event=${this.#cena.evento}`, { part: null })
    if (dados.signup.state !== 'withdrawn') this.#cena.diario.surpresa(this.pessoa.conta, 'cancelar a inscrição', `ficou "${dados.signup.state}"`)
    this.#cena.diario.feito('inscrições canceladas')
  }

  /** Whoever used another's CPF has one of their own, and gives it when HR asks. */
  #meuCpf(): string | null {
    return this.pessoa.faz.usa_cpf_de === null ? this.pessoa.cpf : cpfInventado(this.#cena.plano.semente, this.pessoa.numero)
  }
}

/**
 * The questions whose answer is not the one given. A CPF and a sensitive
 * answer never come back whole, so they are not compared.
 */
export function diferentes(dadas: Respostas, recebidas: Respostas): string[] {
  const igual = (r: unknown): string => {
    const periodos = (r as { periodos?: { inicio: string; fim: string }[] } | null)?.periodos
    return JSON.stringify(periodos ? periodos.map((p) => [p.inicio.slice(0, 16), p.fim.slice(0, 16)]) : (r ?? null))
  }
  return Object.keys(dadas).filter((codigo) => {
    const dada = dadas[codigo]
    const naoVolta = (typeof dada === 'string' && /^\d{11}$/.test(dada)) || (typeof dada === 'object' && dada !== null && 'consentimento' in dada)
    return !naoVolta && igual(dada) !== igual(recebidas[codigo])
  })
}
