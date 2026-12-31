/**
 * A run, from the first robot to the last: node rodar.ts < pedido.json > resultado.json
 *
 * robos.sh makes the request (see Pedido) and turns the result into the
 * report. What happens meanwhile is told on the screen (stderr).
 */
import { text } from 'node:stream/consumers'
import { abrir, horarios } from './abertura.ts'
import { emFila, type Cena } from './cena.ts'
import { aVista, compararPaginas, type Vista } from './comparar.ts'
import { Correio } from './correio.ts'
import { Diario, Parou } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import { Regional } from './regional.ts'
import { Rh } from './rh.ts'
import { temporada } from './temporada.ts'
import { Voluntario } from './voluntario.ts'

interface Pedido {
  modo: 'temporada' | 'popular' | 'abertura'
  /** How many volunteers use the site at the same time. */
  juntos: number
  /** Opening day: in how many minutes they all arrive. */
  minutos: number
  mailpit: string
  cena: Omit<Cena, 'diario' | 'correio' | 'fotos' | 'comida'>
}

const pedido = JSON.parse(await text(process.stdin)) as Pedido
const diario = new Diario()
const cena: Cena = { ...pedido.cena, diario, correio: new Correio(pedido.mailpit), fotos: new Map(), comida: new Map() }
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
  terminar()
  process.exit(0)
}

contar(`${pessoas.length} voluntários se inscrevendo, até ${pedido.juntos} ao mesmo tempo...`)
await Promise.all([
  emFila(pessoas.filter((p) => !espera(p)), Math.max(2, Math.ceil(pedido.juntos * 0.7)), inscrever),
  emFila(pessoas.filter(espera), Math.max(2, Math.ceil(pedido.juntos * 0.3)), inscrever),
])

const rh = new Rh(cena)
const confirmar = (p: Pessoa): Promise<boolean> => semParar(p.conta, () => new Voluntario(cena, p, enviou).dizerSouEu())
await semParar('RH', async () => {
  await rh.entrar()
  if (pedido.modo === 'popular') {
    // Leaves work for the real HR to try: half the people, and every duplicate, stay as they are.
    contar('O RH olhando metade dos cadastros...')
    const metade = pessoas.filter((p) => p.numero % 2 === 0 && p.chegada !== 'repetida')
    await rh.trabalhar(metade, confirmar)
    await rh.tentarLerComida(metade)
    return
  }
  const { regional } = cena.plano
  if (regional !== null) {
    contar('O RH de um regional olhando só os seus...')
    await semParar(regional.conta, () => new Regional(cena, regional.conta, regional.programa).trabalhar())
  }
  contar('O RH olhando os cadastros...')
  await rh.trabalhar(pessoas, confirmar)
  contar('Quem teve o cadastro devolvido voltando para corrigir...')
  const voltam = pessoas.filter((p) => p.rh.decisao === 'perguntar' || p.rh.decisao === 'recusar')
  await emFila(voltam, pedido.juntos, (p) => semParar(p.conta, () => new Voluntario(cena, p, enviou).voltar()))
  await rh.aprovarQuemVoltou(pessoas.filter((p) => p.rh.decisao === 'perguntar'))
  contar('O RH retirando algumas fotos, e tentando ler as respostas sobre comida...')
  const semFoto = await rh.tirarFotos(pessoas.filter((p) => p.rh.tira_foto))
  await emFila([...semFoto], pedido.juntos, ([p, velha]) => semParar(p.conta, () => new Voluntario(cena, p, enviou).mandarOutraFoto(velha)))
  await rh.tentarLerComida(pessoas)
  await temporada(cena, rh, { juntos: pedido.juntos, voluntario: (p) => new Voluntario(cena, p, enviou), semParar, contar })
})
rh.sair()

contar('Todos olhando a própria página...')
const vistas: Vista[] = []
await emFila(pessoas, pedido.juntos, (p) => semParar(p.conta, async () => {
  vistas.push(aVista(p, await new Voluntario(cena, p, enviou).oQueVe()))
}))
compararPaginas(vistas, diario)
terminar()

/** The result is the last line, for robos.sh. */
function terminar(): void {
  console.log(JSON.stringify(diario.resultado(pessoas.length)))
}
