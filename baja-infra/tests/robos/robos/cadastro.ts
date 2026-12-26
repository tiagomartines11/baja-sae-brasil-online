/**
 * The registration: how a robot tells the system who it is.
 *
 * EVERYTHING A VOLUNTEER DOES WITH THE REGISTRATION IS HERE, and nowhere
 * else, because it is about to change: BAJAAPP-135 turns this form into a
 * profile ("Meu perfil"), with one card for each subject. Whoever adapts the
 * robots rewrites the inside of this class. voluntario.ts only calls
 *
 *     chegar()    is this somebody we know?
 *     fazer()     from nothing to "sent to HR"
 *     corrigir()  HR sent it back
 *     oQueVe()    what the person can read about themselves
 *
 * What else knows about the registration, on the other side of the counter:
 * rh.ts (HR's lists) and, in bastidores/, Preparo.php and Regras.php.
 */
import type { Cena } from './cena.ts'
import { cpfInventado } from './cpf.ts'
import { CPF_ERRADO, EMAIL_ERRADO, TELEFONE_ERRADO } from './errados.ts'
import { perguntaSobre, type Respostas } from './formulario.ts'
import type { Pessoa } from './pessoas.ts'
import type { Sessao } from './sessao.ts'
import type { Sorte } from './sorte.ts'
import { Tela, type Aberta } from './tela.ts'

type Estado = { state: string; label: string; sent_at: string | null; message: string | null } | null
export interface Inscricao {
  state: string
  parts: { code: string; state: string; label: string }[]
}
interface Visao {
  me: { first_name: string; registration: Estado; signups: Inscricao[] } | null
}

/**
 * Does the system already refuse a wrong phone? Today it takes any text, and
 * that is what was agreed, so it is counted in the report and is not a broken
 * rule. When BAJAAPP-135 is in, change this to true.
 */
const TELEFONE_E_CONFERIDO = false

export class Cadastro {
  readonly #cena: Cena
  readonly #pessoa: Pessoa
  readonly #sessao: Sessao
  readonly #sorte: Sorte

  constructor(cena: Cena, pessoa: Pessoa, sessao: Sessao, sorte: Sorte) {
    this.#cena = cena
    this.#pessoa = pessoa
    this.#sessao = sessao
    this.#sorte = sorte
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

  async fazer(): Promise<void> {
    const tela = this.#tela(this.#pessoa)
    await tela.preencherEEnviar((aberta, respostas) => this.#errarPrimeiro(tela, aberta, respostas))
    this.#cena.diario.feito('cadastros enviados')
    if (this.#pessoa.telefone_no_cadastro !== null) this.#cena.diario.feito('telefones errados do cadastro antigo, corrigidos pela pessoa')
  }

  /** After HR has decided: reads the answer, and corrects what HR asked for. */
  async corrigir(): Promise<void> {
    const { diario } = this.#cena
    const estado = (await this.visao()).me?.registration ?? null
    if (estado?.state !== 'falta_informacao' && estado?.state !== 'recusado') return
    diario.conferir('recado_do_rh', this.#pessoa.conta, 'ler o recado do RH', Boolean(estado.message), 'sem recado')
    if (estado.state === 'recusado') {
      const { dados } = await this.#sessao.pedir<Aberta>('abrir cadastro', 'GET', 'volunteer/registration')
      if (dados.form !== null) diario.surpresa(this.#pessoa.conta, 'abrir cadastro', 'recusado, mas ainda recebe o formulário')
      return
    }
    // Whoever used another's CPF has one of their own, and gives it now.
    const cpf = this.#pessoa.faz.usa_cpf_de === null ? this.#pessoa.cpf : cpfInventado(this.#cena.plano.semente, this.#pessoa.numero)
    const tela = this.#tela({ ...this.#pessoa, cpf })
    const aberta = await tela.abrir()
    await tela.enviar(aberta, tela.responder(aberta))
    diario.feito('cadastros corrigidos a pedido do RH')
  }

  /**
   * Everything the person can read about where they stand, without what is
   * only theirs (names, dates), to compare with others in the same place.
   */
  async oQueVe(): Promise<[{ state: string; sent_at: boolean } | null, Inscricao[], string[]]> {
    const { me } = await this.visao()
    const { dados } = await this.#sessao.pedir('abrir meus dados', 'GET', 'my-data')
    return [
      me?.registration ? { ...me.registration, sent_at: me.registration.sent_at !== null } : null,
      (me?.signups ?? []).map((i) => ({ ...i, sent_at: null })),
      Object.keys(dados).sort(),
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
      await this.#sessao.pedir('pedir o link', 'POST', 'volunteer/ask-link', { email: email_no_cadastro })
    }
    const secret = await this.#cena.correio.segredo(email_no_cadastro!, '/voluntarios/entrar')
    if (secret === null) this.#sessao.parar('esperar o e-mail com o link', 'o e-mail não chegou em 2 minutos')
    await this.#sessao.pedir('abrir o link', 'POST', 'volunteer/read-link', { secret })
    await this.#sessao.pedir('usar o link', 'POST', 'volunteer/use-link', { secret })
    const { me } = await this.visao()
    this.#cena.diario.conferir('ligacao_certa', conta, 'usar o link', me !== null, 'usou o link e não foi reconhecida')
  }

  // ---- Filling in ------------------------------------------------------------

  #tela(pessoa: Pessoa): Tela {
    return new Tela(this.#cena, pessoa, this.#sessao, this.#sorte, { nome: 'cadastro', caminho: 'volunteer/registration', consulta: '', fatos: this.#cena.fatos.cadastro })
  }

  /** Mistakes a person makes before getting it right, one at a time. */
  async #errarPrimeiro(tela: Tela, aberta: Aberta, respostas: Respostas): Promise<void> {
    const { erra, cpf, telefone, equipe } = this.#pessoa
    const { fatos, diario } = { fatos: this.#cena.fatos.cadastro, diario: this.#cena.diario }
    const tentar = async (fato: string, oQue: string, errada: string, jaConferido = true): Promise<void> => {
      const codigo = perguntaSobre(fatos, fato)
      if (codigo === undefined || !(codigo in respostas)) return // HR's form does not ask it.
      const r = await tela.mandar(aberta, { ...respostas, [codigo]: errada }, [200, 422])
      if (r.status === 200 && !jaConferido) diario.feito('telefones errados que o sistema aceitou (só serão conferidos com o BAJAAPP-135)')
      else this.#foiRecusado(oQue, r, codigo)
    }
    if (erra.cpf !== null) await tentar('pessoa.cpf', `CPF: ${erra.cpf}`, CPF_ERRADO[erra.cpf](cpf!))
    if (erra.telefone !== null) await tentar('pessoa.telefone', `telefone: ${erra.telefone}`, TELEFONE_ERRADO[erra.telefone](telefone), TELEFONE_E_CONFERIDO)
    if (equipe.tipo === 'em_branco') await tentar('relacao_equipes', 'só espaços na pergunta sobre equipes', '   ')
  }

  /** It must say no, and say about which field. */
  #foiRecusado(oQue: string, r: { codigo: string | null; dados: { fields?: Record<string, string> } }, campo: string): void {
    const certo = r.codigo === 'invalid_fields' && Boolean(r.dados.fields?.[campo])
    this.#cena.diario.conferir('recusa_explicada', this.#pessoa.conta, oQue, certo, r.codigo === null ? 'foi aceito' : 'foi recusado sem dizer qual campo')
  }
}
