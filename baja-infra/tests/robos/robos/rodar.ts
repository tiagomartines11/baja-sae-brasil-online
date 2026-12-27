/**
 * A run, from the first robot to the last: node rodar.ts < pedido.json > resultado.json
 *
 * robos.sh makes the request (see Pedido) and turns the result into the
 * report: it is the last line printed. What happens meanwhile is told on the
 * screen (stderr).
 */
import { abrir, horarios } from './abertura.ts'
import { lerLinha, pedirAosBastidores } from './bastidores.ts'
import { emFila, type Cena } from './cena.ts'
import { compararPaginas, type Vista } from './comparar.ts'
import { Correio } from './correio.ts'
import { Diario, Parou } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import { Rh } from './rh.ts'
import { selecionar, type Passo } from './selecao.ts'
import { Voluntario } from './voluntario.ts'

interface Pedido {
  modo: 'temporada' | 'popular' | 'abertura'
  /** How many volunteers use the site at the same time. */
  juntos: number
  /** Opening day: in how many minutes they all arrive. */
  minutos: number
  mailpit: string
  cena: Omit<Cena, 'diario' | 'correio'>
}

const pedido = await lerLinha<Pedido>()
const diario = new Diario()
const cena: Cena = { ...pedido.cena, diario, correio: new Correio(pedido.mailpit) }
const { pessoas } = cena.plano
const contar = (texto: string): void => console.error(`  ${texto}`)

/**
 * One robot's trouble must not stop the others. What stopped it is already in the log, unless the robot itself is broken.
 *
 * @returns whether it went to the end
 */
async function semParar(conta: string, fazer: () => Promise<unknown>): Promise<boolean> {
  try {
    await fazer()
    return true
  } catch (erro) {
    if (!(erro instanceof Parou)) diario.surpresa(conta, 'defeito do próprio robô', erro instanceof Error ? `${erro.name}: ${erro.message}` : 'erro desconhecido')
    return false
  }
}

const enviou = new Map<string, Promise<void>>()
const avisos = new Map<string, () => void>()
for (const { conta } of pessoas) enviou.set(conta, new Promise((pronto) => avisos.set(conta, pronto)))
// Who waits for an e-mail waits outside the queue, or a few of them would hold everybody back.
const espera = (p: Pessoa): boolean => p.chegada === 'pede_link' || p.chegada === 'convidada'
const inscrever = (p: Pessoa): Promise<boolean> => semParar(p.conta, () => new Voluntario(cena, p, enviou).inscreverSe(avisos.get(p.conta)!))

if (pedido.modo === 'abertura') {
  contar(`Abriram as inscrições: ${pessoas.length} pessoas chegando em ${pedido.minutos} minuto(s)...`)
  const ficaram = await abrir(pessoas, horarios(cena.plano.semente, pessoas.length, pedido.minutos), inscrever, diario, contar)
  if (ficaram > 0) diario.surpresa('(abertura)', 'parar de chegar gente', `mais da metade das últimas pessoas não conseguiu, e ${ficaram} nem chegaram`)
  console.log(JSON.stringify(diario.resultado(pessoas.length)))
  process.exit(0)
}

contar(`${pessoas.length} voluntários se inscrevendo, até ${pedido.juntos} ao mesmo tempo...`)
await Promise.all([
  emFila(pessoas.filter((p) => !espera(p)), Math.max(2, Math.ceil(pedido.juntos * 0.7)), inscrever),
  emFila(pessoas.filter(espera), Math.max(2, Math.ceil(pedido.juntos * 0.3)), inscrever),
])

const rh = new Rh(cena)
await semParar('RH', async () => {
  await rh.entrar()
  if (pedido.modo === 'popular') {
    // Leaves work for the real HR to try: half the people, and every duplicate, stay as they are.
    contar('O RH olhando metade dos cadastros...')
    await rh.trabalhar(pessoas.filter((p) => p.numero % 2 === 0 && p.chegada !== 'repetida'))
    return
  }
  contar('O RH olhando os cadastros...')
  await rh.trabalhar(pessoas)
  contar('Quem teve o cadastro devolvido voltando para corrigir...')
  const voltam = pessoas.filter((p) => p.rh.decisao === 'perguntar' || p.rh.decisao === 'recusar')
  await emFila(voltam, pedido.juntos, (p) => semParar(p.conta, () => new Voluntario(cena, p, enviou).voltar()))
  await rh.aprovarQuemVoltou(pessoas.filter((p) => p.rh.decisao === 'perguntar'))
})
rh.sair()

async function olhar(quem: readonly Pessoa[]): Promise<Vista[]> {
  const vistas: Vista[] = []
  await emFila(quem, pedido.juntos, (p) => semParar(p.conta, async () => {
    const pagina = await new Voluntario(cena, p, enviou).oQueVe()
    const [cadastro, inscricoes] = pagina
    // Joined with an old record, a person has that one's history; and who stopped
    // in the middle still has an old phone to correct. Compared only with others like them.
    const grupo = JSON.stringify([p.chegada === 'repetida', p.faz.desiste_no_meio && [p.telefone_no_cadastro !== null, p.formacao_no_cadastro], cadastro?.state, cadastro?.sent_at, inscricoes.map((i) => [i.state, i.parts.map((parte) => parte.code)])])
    vistas.push({ conta: p.conta, resultado: p.rh.equipe ?? 'sem decisão', grupo, pagina, inscricoes })
  }))
  return vistas
}

if (pedido.modo === 'popular') {
  contar('Todos olhando a própria página...')
  compararPaginas(await olhar(pessoas), diario)
} else {
  await semParar('(seleção)', () => selecionar({
    diario, semente: cena.plano.semente, pessoas, contar, olhar,
    rh: (passo) => pedirAosBastidores<Passo | { erro: string }>({ passo }),
    desistir: (quem, parte) => emFila(quem, pedido.juntos, (p) => semParar(p.conta, () => new Voluntario(cena, p, enviou).desistirDe(parte))),
  }))
}
console.log(JSON.stringify(diario.resultado(pessoas.length)))
process.exit(0) // The input is still open: in a season, the backstage program is at the other end.
