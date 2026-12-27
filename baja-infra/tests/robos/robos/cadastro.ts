/**
 * The registration: how a robot tells the system who it is, in "Meu perfil"
 * (BAJAAPP-135), and asks to be a volunteer.
 *
 * EVERYTHING A VOLUNTEER DOES WITH IT IS HERE, with what they write in
 * perfil.ts (another e-mail address: outro-email.ts), and nowhere else. voluntario.ts only calls
 *
 *     chegar()             is this somebody we know?
 *     fazer()              from nothing to "sent to HR"; nothing for who is on file
 *     antesDeInscrever()   what the sign-up page asks first
 *     naInscricao()        what the sign-up says besides the form's answers
 *     mexerNoPerfil()      on any day, after all is sent
 *     corrigir()           HR sent it back
 *     oQueVe()             what the person can read about themselves
 *
 * What else knows about it, on the other side of the counter: rh.ts (HR's
 * lists) and, in bastidores/, Preparo.php and Regras.php.
 */
import type { Cena } from './cena.ts'
import { cpfInventado } from './cpf.ts'
import { CPF_ERRADO, EMAIL_ERRADO, TELEFONE_ERRADO, emailDoSeuJeito } from './errados.ts'
import { mexerNosEmails } from './outro-email.ts'
import { comVersao, cpfEstaEscondido, diferentesNoPerfil, oQueEscreve, oQueFalta, type Cartao, type Escrito, type Falta } from './perfil.ts'
import type { Pessoa } from './pessoas.ts'
import type { Resposta, Sessao } from './sessao.ts'
import type { Aberta } from './tela.ts'

type Estado = { state: string; label: string; sent_at: string | null; message: string | null } | null
export interface Inscricao {
  state: string
  parts: { code: string; state: string; label: string }[]
}
interface Visao {
  me: { first_name: string; registration: Estado; signups: Inscricao[] } | null
}
interface Pedido {
  status: Estado
  asks_motivation: boolean
  missing: Falta[]
  privacy: { id: number }
  cards: Cartao[]
}
type Recusa = Resposta<{ fields?: Record<string, string> }>

export class Cadastro {
  readonly #cena: Cena
  readonly #pessoa: Pessoa
  readonly #sessao: Sessao

  constructor(cena: Cena, pessoa: Pessoa, sessao: Sessao) {
    this.#cena = cena
    this.#pessoa = pessoa
    this.#sessao = sessao
  }

  // ---- What voluntario.ts calls ----------------------------------------------

  async chegar(): Promise<void> {
    const { chegada, conta, nome } = this.#pessoa
    await this.visao()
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
    await (this.#pessoa.faz.aperta_duas_vezes ? Promise.all([comecar(), comecar()]) : comecar())
  }

  /** "Quero ser voluntário". Whoever is on file was approved years ago, and goes straight to the sign-up. */
  async fazer(): Promise<void> {
    const { diario } = this.#cena
    const { conta, faz } = this.#pessoa
    const tela = await this.#abrir()
    if (tela.status !== null) return
    this.#pediuSoOQueFalta('abrir "Quero ser voluntário"', tela.missing, false)
    const escrito = oQueEscreve(this.#pessoa)
    await this.#errarNoPedido(tela, escrito)
    if (faz.sessao_cai) {
      this.#sessao.perder()
      const { status } = await this.#pedir(tela, escrito, [200, 401, 403])
      diario.conferir('sessao_caiu', conta, 'pedir para ser voluntário', status === 401, `resposta ${status}, e devia ser 401`)
      await this.#sessao.entrar()
    }
    const toques = await Promise.all((faz.aperta_duas_vezes ? [1, 2] : [1]).map(() => this.#pedir(tela, escrito, faz.aperta_duas_vezes ? [200, 409, 429] : [200])))
    if (faz.aperta_duas_vezes) diario.conferir('dois_toques', conta, 'pedir para ser voluntário', toques.some((t) => t.status === 200), 'nenhum dos dois envios funcionou')
    const aceito = toques.find((t) => t.status === 200)
    diario.feito('cadastros enviados')
    await this.#reler((aceito?.dados.warnings ?? []).length > 0)
  }

  /**
   * The sign-up page first asks for what is missing, and saves each card by
   * itself. The answer about teams goes with the sign-up: naInscricao().
   */
  async antesDeInscrever(): Promise<void> {
    const { diario } = this.#cena
    const { chegada, erra, telefone_no_cadastro } = this.#pessoa
    const { dados: tela } = await this.#abrirInscricao()
    const novo = chegada === 'nova' || chegada === 'repetida'
    // Who just filled in the profile is only asked what they did at Baja.
    if (novo) diario.conferir('perfil_pede', this.#pessoa.conta, 'abrir a inscrição', tela.missing.every((f) => f.card === 'history'), `pediu de novo: ${tela.missing.map((f) => f.field).join(', ')}`)
    else this.#pediuSoOQueFalta('abrir a inscrição', tela.missing, true)

    const escrito = oQueEscreve(this.#pessoa)
    for (const falta of tela.missing) {
      const cartao = tela.cards.find((c) => c.code === falta.card)
      if (cartao === undefined) this.#sessao.parar('completar o perfil', `faltava o cartão "${falta.card}"`)
      if (falta.card === 'history') await this.#contarHistorico()
      if (falta.card === 'history' || falta.card === 'teams') continue
      if (falta.card === 'identity' && erra.cpf !== null) await this.#errarNoCartao(cartao, tela.profile_privacy.id, `CPF: ${erra.cpf}`, 'cpf', CPF_ERRADO[erra.cpf](this.#pessoa.cpf!))
      if (falta.card === 'contact' && erra.telefone !== null) await this.#errarNoCartao(cartao, tela.profile_privacy.id, `telefone: ${erra.telefone}`, 'phone', TELEFONE_ERRADO[erra.telefone](this.#pessoa.telefone))
      // "Continua igual" is the same list again.
      const dados = falta.reason === 'confirm' ? { items: cartao.data.items } : escrito[falta.card]!
      await this.#salvar(cartao, tela.profile_privacy.id, dados)
      if (falta.reason === 'confirm') diario.feito('formações antigas: "Continua igual"')
    }
    if (telefone_no_cadastro !== null) diario.feito('telefones errados do cadastro antigo, corrigidos pela pessoa')
  }

  /** Written when it was never answered; after that, "Continua igual". */
  naInscricao(aberta: Aberta): { teams: string | null } {
    return { teams: aberta.teams.text === null ? this.#pessoa.equipe.texto : null }
  }

  /** The same page in two tabs; a detail changed, which must not need HR again; and another e-mail address. */
  async mexerNoPerfil(): Promise<void> {
    const { diario } = this.#cena
    const { conta, faz, numero } = this.#pessoa
    await this.#reler(false)
    if (faz.duas_abas) {
      const { cards, privacy } = await this.#perfil()
      const velha = cards.find((c) => c.code === 'identity')!
      await this.#salvar(velha, privacy.id, { nickname: `Aba nova ${numero}` })
      const r = await this.#mandarCartao(velha, privacy.id, { nickname: 'Aba velha' }, [200, 409])
      const agora = (await this.#perfil()).cards.find((c) => c.code === 'identity')!
      diario.conferir('aba_velha', conta, 'salvar o perfil na aba velha', r.codigo === 'out_of_date' && agora.data.nickname === `Aba nova ${numero}`, 'a aba velha gravou por cima')
    }
    if (faz.corrige) {
      const antes = (await this.visao()).me?.registration?.state
      const { cards, privacy } = await this.#perfil()
      await this.#salvar(cards.find((c) => c.code === 'work')!, privacy.id, { company: 'Oficina Inventada', city: 'Cidade Inventada' })
      const depois = (await this.visao()).me?.registration?.state
      diario.conferir('continua_aprovado', conta, 'mudar o perfil', antes === depois, `o cadastro foi de "${antes}" para "${depois}"`)
    }
    await mexerNosEmails(this.#cena, this.#pessoa, this.#sessao)
  }

  /** After HR has decided: reads the answer, and corrects what HR asked for. */
  async corrigir(): Promise<void> {
    const { diario } = this.#cena
    const estado = (await this.visao()).me?.registration ?? null
    if (estado?.state !== 'falta_informacao' && estado?.state !== 'recusado') return
    diario.conferir('recado_do_rh', this.#pessoa.conta, 'ler o recado do RH', Boolean(estado.message), 'sem recado')
    const tela = await this.#abrir()
    if (estado.state === 'recusado') {
      const r = await this.#pedir(tela, {}, [200, 409])
      if (r.status === 200) diario.surpresa(this.#pessoa.conta, 'pedir de novo', 'foi recusado pelo RH, e o sistema aceitou outro pedido')
      return
    }
    // The page asks for everything again. Whoever used another's CPF has one of their own, and gives it now.
    const cpf = this.#pessoa.faz.usa_cpf_de === null ? this.#pessoa.cpf : cpfInventado(this.#cena.plano.semente, this.#pessoa.numero)
    this.#pessoa.cpf = cpf
    await this.#pedir(tela, { education: { items: this.#pessoa.formacoes }, ...(cpf === null ? {} : { identity: { cpf } }) }, [200])
    await this.#reler(false)
    diario.feito('cadastros corrigidos a pedido do RH')
  }

  /**
   * Everything the person can read about where they stand, without what is
   * only theirs (names, dates), to compare with others in the same place.
   */
  async oQueVe(): Promise<[{ state: string; sent_at: boolean } | null, Inscricao[], unknown[]]> {
    const { me } = await this.visao()
    const { cards } = await this.#perfil()
    return [
      me?.registration ? { ...me.registration, sent_at: me.registration.sent_at !== null } : null,
      (me?.signups ?? []).map((i) => ({ ...i, sent_at: null })),
      cards.map((c) => ({ code: c.code, fields: c.fields, asks: Object.keys(c.data).sort(), problems: c.problems })),
    ]
  }

  async visao(): Promise<Visao> {
    return (await this.#sessao.pedir<Visao>('abrir a página de voluntários', 'GET', 'volunteer')).dados
  }

  // ---- Arriving --------------------------------------------------------------

  async #usarLink(): Promise<void> {
    const { chegada, conta, email_no_cadastro, erra } = this.#pessoa
    if (chegada === 'pede_link') {
      if (erra.email !== null) {
        const r = await this.#sessao.pedir<{ fields?: Record<string, string> }>('pedir o link', 'POST', 'volunteer/ask-link', { email: EMAIL_ERRADO[erra.email](email_no_cadastro!) }, [200, 422])
        this.#foiRecusado(`e-mail: ${erra.email}`, r, 'email')
      }
      await this.#sessao.pedir('pedir o link', 'POST', 'volunteer/ask-link', { email: emailDoSeuJeito(email_no_cadastro!, this.#pessoa.numero) })
    }
    const secret = await this.#cena.correio.segredo(email_no_cadastro!, '/voluntarios/entrar')
    if (secret === null) this.#sessao.parar('esperar o e-mail com o link', 'o e-mail não chegou em 2 minutos')
    await this.#sessao.pedir('abrir o link', 'POST', 'volunteer/read-link', { secret })
    await this.#sessao.pedir('usar o link', 'POST', 'volunteer/use-link', { secret })
    const { me } = await this.visao()
    this.#cena.diario.conferir('ligacao_certa', conta, 'usar o link', me !== null, 'usou o link e não foi reconhecida')
  }

  // ---- What they did at Baja -------------------------------------------------

  async #contarHistorico(): Promise<void> {
    if (this.#pessoa.historico === 'nunca') {
      await this.#sessao.pedir('marcar "Nunca participei"', 'PUT', 'profile/history/never', { never: true })
      return
    }
    const { dados } = await this.#sessao.pedir<{ events: { code: string }[]; activities: { id: number }[] }>('abrir a lista de eventos', 'GET', 'profile/history/options')
    const evento = this.#pessoa.historico === 'da_lista' ? dados.events[0] : undefined
    const fato = evento !== undefined ? { event: evento.code, event_text: null, year: null } : { event: null, event_text: 'Evento Inventado', year: 2019 }
    await this.#sessao.pedir('adicionar ao histórico', 'POST', 'profile/history', { ...fato, activities: dados.activities.slice(0, 2).map((atividade) => atividade.id) })
    this.#cena.diario.feito('eventos adicionados ao próprio histórico')
  }

  // ---- Mistakes a person makes before getting it right -------------------------

  async #errarNoPedido(tela: Pedido, certo: Escrito): Promise<void> {
    const { erra, cpf, telefone, equipe } = this.#pessoa
    const tentar = async (oQue: string, cartao: string, campo: string, valor: string): Promise<void> =>
      this.#foiRecusado(oQue, await this.#pedir(tela, { ...certo, [cartao]: { [campo]: valor } }, [200, 422]), `${cartao}.${campo}`)
    if (erra.cpf !== null) await tentar(`CPF: ${erra.cpf}`, 'identity', 'cpf', CPF_ERRADO[erra.cpf](cpf!))
    if (erra.telefone !== null) await tentar(`telefone: ${erra.telefone}`, 'contact', 'phone', TELEFONE_ERRADO[erra.telefone](telefone))
    if (equipe.tipo === 'em_branco') await tentar('só espaços na pergunta sobre equipes', 'teams', 'text', '   ')
  }

  async #errarNoCartao(cartao: Cartao, privacidade: number, oQue: string, campo: string, valor: string): Promise<void> {
    this.#foiRecusado(oQue, await this.#mandarCartao(cartao, privacidade, { [campo]: valor }, [200, 422]), campo)
  }

  /** It must say no, and say about which field. */
  #foiRecusado(oQue: string, r: Recusa, campo: string): void {
    const certo = r.codigo === 'invalid_fields' && Boolean(r.dados.fields?.[campo])
    this.#cena.diario.conferir('recusa_explicada', this.#pessoa.conta, oQue, certo, r.codigo === null ? 'foi aceito' : 'foi recusado sem dizer qual campo')
  }

  // ---- Checks ----------------------------------------------------------------

  #pediuSoOQueFalta(passo: string, faltas: Falta[], paraInscricao: boolean): void {
    const [devia, pediu] = [oQueFalta(this.#pessoa, paraInscricao), faltas.map((f) => `${f.card}.${f.field}: ${f.reason}`).sort()]
    this.#cena.diario.conferir('perfil_pede', this.#pessoa.conta, passo, JSON.stringify(devia) === JSON.stringify(pediu), `pediu [${pediu.join(', ')}], e devia ser [${devia.join(', ')}]`)
  }

  /** Is what the profile shows what the person wrote? And does it keep quiet about the CPF? */
  async #reler(avisou: boolean): Promise<void> {
    const { diario } = this.#cena
    const { conta, cpf } = this.#pessoa
    const { cards } = await this.#perfil()
    const mudou = diferentesNoPerfil(this.#pessoa, cards)
    diario.conferir('guardou_certo', conta, 'reler o perfil', mudou.length === 0, `diferente do que escreveu: ${mudou.join(', ')}`)
    const identidade = cards.find((c) => c.code === 'identity')
    const calado = !avisou && identidade?.problems.cpf === undefined && cpfEstaEscondido(identidade?.data.cpf, cpf)
    diario.conferir('cpf_escondido', conta, 'reler o perfil', calado, 'o CPF apareceu de outro jeito, ou com um aviso')
  }

  // ---- Requests --------------------------------------------------------------

  async #abrir(): Promise<Pedido> {
    return (await this.#sessao.pedir<Pedido>('abrir "Quero ser voluntário"', 'GET', 'volunteer/registration')).dados
  }

  async #perfil(): Promise<{ privacy: { id: number }; cards: Cartao[] }> {
    return (await this.#sessao.pedir<{ privacy: { id: number }; cards: Cartao[] }>('abrir "Meu perfil"', 'GET', 'profile')).dados
  }

  #abrirInscricao(): Promise<Resposta<{ missing: Falta[]; cards: Cartao[]; profile_privacy: { id: number } }>> {
    return this.#sessao.pedir('abrir inscrição', 'GET', `volunteer/signup?event=${this.#cena.evento}`)
  }

  #pedir(tela: Pedido, escrito: Escrito, aceitos: number[]): Promise<Resposta<{ warnings?: string[]; fields?: Record<string, string> }>> {
    const motivation = tela.asks_motivation && this.#pessoa.numero % 3 === 0 ? 'Quero ajudar no evento. Motivo inventado, de robô.' : null
    return this.#sessao.pedir('pedir para ser voluntário', 'POST', 'volunteer/registration', { privacy_id: tela.privacy.id, cards: comVersao(tela.cards, escrito), motivation }, aceitos)
  }

  #mandarCartao(cartao: Cartao, privacidade: number, data: Record<string, unknown>, aceitos: number[]): Promise<Recusa> {
    return this.#sessao.pedir('salvar um cartão do perfil', 'PUT', `profile/card?card=${cartao.code}`, { version: cartao.version, privacy_id: privacidade, data }, aceitos)
  }

  async #salvar(cartao: Cartao, privacidade: number, data: Record<string, unknown>): Promise<void> {
    await this.#mandarCartao(cartao, privacidade, data, [200])
  }
}
