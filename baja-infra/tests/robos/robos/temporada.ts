/**
 * What comes after the sign-ups, in the order of a real season: HR selects,
 * the result comes out, people confirm or give up, the waitlist is called,
 * and HR says who works where.
 *
 * Between the steps the volunteers open their own pages, because what must
 * NOT be there is as important as what must.
 */
import { Alocacao, recadoPara, type Fora } from './alocacao.ts'
import { NOTA_INTERNA, emFila, type Cena } from './cena.ts'
import { aVista, type Vista } from './comparar.ts'
import { Cozinha } from './cozinha.ts'
import { enderecosErrados } from './endereco.ts'
import { Inclusao } from './inclusao.ts'
import { Lideranca } from './lideranca.ts'
import { aParte, lemOResultado, nadaMudou, type Estados, type Onde } from './leitura.ts'
import { robosCitados } from './nome.ts'
import type { Pessoa } from './pessoas.ts'
import type { Rh } from './rh.ts'
import { Rodada } from './rodada.ts'
import { Selecao } from './selecao.ts'
import { Sorte } from './sorte.ts'
import type { Voluntario } from './voluntario.ts'

/** What rodar.ts lends: how to make a robot, and to go on when one of them stops. */
export interface Execucao {
  juntos: number
  voluntario: (p: Pessoa) => Voluntario
  semParar: (conta: string, fazer: () => Promise<unknown>) => Promise<boolean>
  contar: (texto: string) => void
}

/** How many of each hundred selected confirm at once, and how many give up. */
const [CONFIRMAM, DESISTEM] = [70, 20]

export async function temporada(cena: Cena, rh: Rh, { juntos, voluntario, semParar, contar }: Execucao): Promise<void> {
  const { diario } = cena
  const { pessoas } = cena.plano
  const rodada = await Rodada.achar(cena, rh.duas)
  const onde: Onde = { evento: cena.eventos.primeiro, parte: rodada.nome }
  const cada = (quem: readonly Pessoa[], fazer: (p: Pessoa) => Promise<unknown>): Promise<void> => emFila(quem, juntos, (p) => semParar(p.conta, () => fazer(p)))
  const olhar = async (quem: readonly Pessoa[]): Promise<Vista[]> => {
    const vistas: Vista[] = []
    await cada(quem, async (p) => vistas.push(aVista(p, await voluntario(p).oQueVe())))
    return vistas
  }
  const com = (dentro: Estados, estado: string): Pessoa[] => pessoas.filter((p) => dentro.get(p.conta) === estado)

  contar('O RH escolhendo quem vem...')
  const selecao = new Selecao(rodada)
  await selecao.escolher()
  contar('Todos olhando a própria página, sem o resultado...')
  nadaMudou(await olhar(pessoas), await rodada.estados(), onde, diario)

  contar('O RH publicando o resultado, e todos lendo o seu...')
  await selecao.publicar()
  let dentro = await rodada.estados()
  const vistas = await olhar(pessoas)
  lemOResultado(vistas, dentro, onde, diario)

  contar('Quem tem vaga confirmando, respondendo o que falta, ou desistindo...')
  const codigo = vistas.map((v) => aParte(v, onde)?.code).find((c) => c !== undefined)!
  // Who is kept away from some activities stays: alocacao.ts needs one of them.
  const sorteadas = new Sorte(cena.plano.semente, 'quem confirma').embaralhar(com(dentro, 'selecionado')).sort((a, b) => Number(a.rh.equipe === 'restrito') - Number(b.rh.equipe === 'restrito'))
  const quantas = (parte: number): number => Math.max(1, Math.round((sorteadas.length * parte) / 100))
  const desistem = sorteadas.slice(0, quantas(DESISTEM))
  // Some of who gives up had already said that they would come.
  const soDela = desistem.includes(sorteadas.at(-1)!) ? undefined : sorteadas.at(-1)
  await cada(sorteadas.slice(-quantas(CONFIRMAM)), (p) => voluntario(p).confirmarVaga(codigo, true, p === soDela))
  await cada(com(dentro, 'lista_de_espera').slice(0, 3), (p) => voluntario(p).confirmarVaga(codigo, false))
  await cada(desistem, (p) => voluntario(p).desistirDe(codigo))

  contar('O RH chamando a lista de espera...')
  await selecao.chamar()
  const antes = dentro
  dentro = await rodada.estados()
  lemOResultado(await olhar(pessoas.filter((p) => antes.get(p.conta) !== dentro.get(p.conta))), dentro, onde, diario)

  contar('O RH dizendo quem trabalha onde, em cada dia...')
  const fora: Fora = {
    ver: async (quem) => {
      const paginas = new Map((await olhar(quem)).map((v) => [v.conta, v.pagina]))
      const lidas = new Map<string, unknown>()
      for (const p of quem) lidas.set(p.conta, { inscricao: paginas.get(p.conta), atividades: await voluntario(p).emAtividades(codigo, (a) => a.ler()) })
      return lidas
    },
    atividades: (p, fazer) => voluntario(p).emAtividades(codigo, fazer),
    completar: (p, velho) => voluntario(p).completar(velho),
    desistir: (quem) => cada(quem, (p) => voluntario(p).desistirDe(codigo)),
  }
  const alocacao = new Alocacao(rodada, fora)
  const cozinha = new Cozinha(rodada, rh.leitor)
  await cozinha.entrar()
  await cozinha.conferir('antes do primeiro envio')
  const lideranca = selecao.lider === null ? null : new Lideranca(rodada, fora, selecao.lider)
  await lideranca?.antesDoPrimeiroEnvio()
  await alocacao.primeiroEnvio()
  await alocacao.respostas()
  await alocacao.mudancas()
  contar('Quem lidera mudando as pessoas das suas atividades...')
  await lideranca?.mudancas()
  await alocacao.avisarQuemFalta()
  await lideranca?.comTodosAvisados()
  contar('O RH incluindo quem não se inscreveu...')
  await new Inclusao(rodada, fora).incluir()
  contar('A cozinha lendo quantas pessoas não podem comer o quê, em cada dia...')
  await cozinha.portas((p, caminho) => voluntario(p).tentar(caminho), com(dentro, 'recusado')[0] ?? com(dentro, 'lista_de_espera')[0])
  await cozinha.conferir('com todos nos seus lugares')
  await cozinha.darNomes()
  await cozinha.conferir('depois de o RH dar nome ao que escreveram')
  contar('Mudanças no meio do evento...')
  await alocacao.durante()
  await alocacao.ultimoEnvio()
  await cozinha.conferir('no fim')
  cozinha.sair()

  contar('Todos lendo os próprios e-mails...')
  await cada(pessoas, (p) => lerEmails(cena, p, alocacao.comRecado.has(p.conta)))
  const { incluida } = cena.plano
  if (incluida === null) return
  // What HR wrote to them went out with the inclusion, when the address on file was still the wrong one.
  await lerEmails(cena, { ...incluida, email: enderecosErrados(incluida)[0] }, true)
  await lerEmails(cena, { ...incluida, email: incluida.email_no_cadastro! }, false)
}

/** The whole mailbox of one robot: nothing of HR's or of somebody else's, and what HR wrote to them. */
async function lerEmails({ correio, diario }: Cena, { conta, email }: Pessoa, temRecado: boolean): Promise<void> {
  const passo = 'ler os próprios e-mails'
  if (temRecado) diario.conferir('recado_certo', conta, passo, await correio.esperarTexto(email, recadoPara(conta)), 'não chegou')
  for (const texto of await correio.textos(email)) {
    const alheio = robosCitados(texto).find((n) => n !== conta.slice(-3))
    diario.conferir('dados_alheios', conta, passo, alheio === undefined, `apareceu algo de robo-${alheio}`)
    diario.conferir('nota_interna', conta, passo, !texto.includes(NOTA_INTERNA), 'a nota do RH apareceu')
  }
}
