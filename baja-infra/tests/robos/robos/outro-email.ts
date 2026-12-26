/**
 * One more e-mail address in "Meu perfil", which only counts once the person
 * opens the link we send to it. Called by cadastro.ts.
 */
import type { Cena } from './cena.ts'
import { EMAIL_ERRADO, type ErroEmail } from './errados.ts'
import type { Cartao } from './perfil.ts'
import type { Pessoa } from './pessoas.ts'
import type { Resposta, Sessao } from './sessao.ts'

interface Endereco {
  email: string
  is_main: boolean
  is_confirmed: boolean
  is_waiting: boolean
}
type Resultado = Resposta<{ card: Cartao; fields?: Record<string, string> }>
// Spaces are not a mistake here: the system takes them out by itself.
const ERROS = (Object.keys(EMAIL_ERRADO) as ErroEmail[]).filter((erro) => erro !== 'espaço no meio')

/** One in five adds an address of their own, and one in five types somebody else's. */
export async function mexerNosEmails(cena: Cena, pessoa: Pessoa, sessao: Sessao): Promise<void> {
  if (pessoa.numero % 5 === 0) await adicionarOSeu(cena, pessoa, sessao)
  if (pessoa.numero % 5 === 1) await escreverODeOutro(cena, pessoa, sessao)
}

async function adicionarOSeu(cena: Cena, { conta, numero }: Pessoa, sessao: Sessao): Promise<void> {
  const email = `${conta}-outro@robos.invalid`
  const erro = ERROS[(numero / 5) % ERROS.length]!
  const errado = await pedir(sessao, 'POST', EMAIL_ERRADO[erro](email), [200, 422])
  cena.diario.conferir('recusa_explicada', conta, `outro e-mail: ${erro}`, errado.codigo === 'invalid_fields' && Boolean(errado.dados.fields?.email), errado.codigo === null ? 'foi aceito' : 'foi recusado sem dizer qual campo')

  const antes = achar(await pedir(sessao, 'POST', email, [200]), email)
  cena.diario.conferir('email_confirmado', conta, 'adicionar outro e-mail', antes?.is_waiting === true && !antes.is_confirmed, 'valeu antes de a pessoa abrir o link')
  const secret = await cena.correio.segredo(email, '/perfil/email')
  if (secret === null) sessao.parar('esperar o e-mail do outro endereço', 'o e-mail não chegou em 2 minutos')
  await sessao.pedir('confirmar outro e-mail', 'POST', 'profile/email/confirm', { secret })
  const { dados: card } = await sessao.pedir<Cartao>('abrir um cartão do perfil', 'GET', 'profile/card?card=contact')
  const depois = achar({ dados: { card } }, email)
  cena.diario.conferir('email_confirmado', conta, 'confirmar outro e-mail', depois?.is_confirmed === true && !depois.is_waiting && !depois.is_main, 'abriu o link e não valeu, ou virou o principal')
  cena.diario.feito('outros e-mails adicionados ao perfil')
}

/**
 * The answer must be the one that any address gets, or this would be a way to
 * find out who is on file. The link goes to its owner, who does not open it.
 */
async function escreverODeOutro(cena: Cena, { conta, numero }: Pessoa, sessao: Sessao): Promise<void> {
  const email = `${cena.plano.pessoas.find((p) => p.numero === numero + 1)?.conta ?? 'robo-001'}@robos.invalid`
  if (email.startsWith(conta)) return
  await sessao.digitando(email, async () => {
    const r = await pedir(sessao, 'POST', email, [200])
    const igual = achar(r, email)?.is_waiting === true && r.dados.card.problems.emails === undefined
    cena.diario.conferir('email_calado', conta, 'escrever o e-mail de outra pessoa', igual, 'a resposta foi diferente da de um e-mail qualquer')
  })
  const { dados } = await pedir(sessao, 'DELETE', email, [200])
  cena.diario.conferir('email_calado', conta, 'tirar o e-mail de outra pessoa', achar({ dados }, email) === undefined, 'continuou no perfil')
}

const pedir = (sessao: Sessao, metodo: 'POST' | 'DELETE', email: string, aceitos: number[]): Promise<Resultado> =>
  sessao.pedir(metodo === 'POST' ? 'adicionar outro e-mail' : 'tirar um e-mail do perfil', metodo, 'profile/email', { email }, aceitos)

const achar = (r: { dados: { card: Cartao } }, email: string): Endereco | undefined => (r.dados.card.data.emails as Endereco[]).find((e) => e.email === email)
