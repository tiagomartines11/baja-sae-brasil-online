/**
 * A run, from the first robot to the last: node rodar.ts < pedido.json > resultado.json
 *
 * robos.sh makes the request (see Pedido) and turns the result into the
 * report. What happens meanwhile is told on the screen (stderr).
 */
import { text } from 'node:stream/consumers'
import { emFila, type Cena } from './cena.ts'
import { Correio } from './correio.ts'
import { Diario, Parou } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import { Rh } from './rh.ts'
import { Voluntario } from './voluntario.ts'

interface Pedido {
  modo: 'temporada' | 'popular'
  /** How many volunteers use the site at the same time. */
  juntos: number
  mailpit: string
  cena: Omit<Cena, 'diario' | 'correio'>
}

const pedido = JSON.parse(await text(process.stdin)) as Pedido
const diario = new Diario()
const cena: Cena = { ...pedido.cena, diario, correio: new Correio(pedido.mailpit) }
const { pessoas } = cena.plano
const contar = (texto: string): void => console.error(`  ${texto}`)

/** One robot's trouble must not stop the others. What stopped it is already in the log, unless the robot itself is broken. */
async function semParar(conta: string, fazer: () => Promise<void>): Promise<void> {
  try {
    await fazer()
  } catch (erro) {
    if (!(erro instanceof Parou)) diario.surpresa(conta, 'defeito do próprio robô', erro instanceof Error ? `${erro.name}: ${erro.message}` : 'erro desconhecido')
  }
}

contar(`${pessoas.length} voluntários se inscrevendo, até ${pedido.juntos} ao mesmo tempo...`)
const enviou = new Map<string, Promise<void>>()
const avisos = new Map<string, () => void>()
for (const { conta } of pessoas) enviou.set(conta, new Promise((pronto) => avisos.set(conta, pronto)))
// Who waits for an e-mail waits outside the queue, or a few of them would hold everybody back.
const espera = (p: Pessoa): boolean => p.chegada === 'pede_link' || p.chegada === 'convidada'
const inscrever = (p: Pessoa): Promise<void> => semParar(p.conta, () => new Voluntario(cena, p, enviou).inscreverSe(avisos.get(p.conta)!))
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

contar('Todos olhando a própria página...')
await compararOQueVeem(pessoas)
console.log(JSON.stringify(diario.resultado(pessoas.length)))

/**
 * People in the same place must read the same thing, whatever HR decided
 * about their teams. Compared inside each group of equal visible states: if
 * the internal result changed one word, its group has two different pages.
 */
async function compararOQueVeem(quem: Pessoa[]): Promise<void> {
  const paginas = new Map<string, Map<string, Set<string>>>()
  const vistas: { pessoa: Pessoa; grupo: string; pagina: string }[] = []
  await emFila(quem, pedido.juntos, (p) => semParar(p.conta, async () => {
    const pagina = await new Voluntario(cena, p, enviou).oQueVe()
    const [cadastro, inscricoes] = JSON.parse(pagina) as [{ state: string } | null, { state: string; parts: { code: string; state: string }[] }[]]
    const grupo = JSON.stringify([cadastro?.state, inscricoes.map((i) => [i.state, i.parts.map((parte) => parte.code)])])
    vistas.push({ pessoa: p, grupo, pagina })
  }))
  for (const { pessoa, grupo, pagina } of vistas) {
    const doGrupo = paginas.get(grupo) ?? new Map<string, Set<string>>()
    paginas.set(grupo, doGrupo.set(pagina, (doGrupo.get(pagina) ?? new Set()).add(pessoa.rh.equipe ?? 'sem decisão')))
  }
  for (const { pessoa, grupo } of vistas) {
    const doGrupo = paginas.get(grupo)!
    // Only a group in which HR decided different things can show a difference.
    if (new Set([...doGrupo.values()].flatMap((r) => [...r])).size > 1) {
      diario.conferir('resultado_escondido', pessoa.conta, 'comparar as páginas', doGrupo.size === 1, 'pessoas na mesma situação leem coisas diferentes')
    }
  }
}
