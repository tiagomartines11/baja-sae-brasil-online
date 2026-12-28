/**
 * The report: one page, in plain words, to read on a phone.
 *
 *     node relatorio.ts < tudo.json > relatorio.md
 *
 * It names robots by their account and nothing else: no name, address or CPF,
 * not even an invented one, because an invented one looks real to whoever
 * receives the page.
 */
import { text } from 'node:stream/consumers'
import { pathToFileURL } from 'node:url'
import type { Caso, Resultado, Tempo } from './diario.ts'
import type { Medidas } from './medidas.ts'

export interface RegraConferida {
  frase: string
  vezes: number
  falhas: Caso[]
  /** About places and who works where: only the mode "temporada" gets there. */
  da_temporada?: boolean
}
export interface Tudo {
  semente: number
  modo: string
  lugar: string
  comecou: string
  minutos: number
  robos: Resultado
  /** From bastidores/Regras.php and robos.sh. */
  banco: RegraConferida[]
  /** Only on opening day: from medir.sh and Medidor.php. */
  medidas: Medidas | null
}

const NO_MAXIMO = 5
/** From here on a person wonders if it is stuck. The report points at it, but it is not a broken rule. */
const LENTO_MS = 2000

export function relatorio(t: Tudo): string {
  const regras = [...t.robos.regras, ...t.banco]
  const quebradas = regras.filter((r) => r.falhas.length > 0)
  // Without a season there is no selection, and saying it once is enough.
  const naoChega = (r: RegraConferida): boolean => t.modo !== 'temporada' && r.da_temporada === true
  const semTeste = regras.filter((r) => r.vezes === 0 && !naoChega(r)).map((r) => r.frase)
  const deFora = regras.filter((r) => r.vezes === 0 && naoChega(r)).length
  if (deFora > 0) semTeste.push(`As ${deFora} sobre a seleção e a alocação, a que o modo "${t.modo}" não chega`)
  const valeram = regras.filter((r) => r.vezes > 0 && r.falhas.length === 0)
  return [
    `# Robôs voluntários: ${t.lugar}`,
    `${resumo(quebradas.length, t.robos.surpresas.length)}`,
    `- ${t.robos.robos} robôs, modo "${t.modo}", semente ${t.semente}\n- começou em ${t.comecou} e levou ${t.minutos} min`,
    ...(t.modo === 'abertura' ? abertura(t.robos, t.medidas) : []),
    '## O que foi feito',
    lista(Object.entries(t.robos.feitos).map(([oQue, n]) => `${oQue}: ${n}`)),
    ...(quebradas.length === 0 ? [] : ['## Regras que NÃO valeram', quebradas.map((r) => `**${r.frase}**\n${casos(r.falhas)}`).join('\n\n')]),
    ...(t.robos.surpresas.length === 0 ? [] : ['## Surpresas', 'Coisas que os robôs não esperavam. Podem ser defeito do sistema ou dos robôs.', casos(t.robos.surpresas)]),
    '## Regras que valeram',
    lista(valeram.map((r) => `${r.frase} (${r.vezes})`)),
    ...(semTeste.length === 0 ? [] : ['## Regras que ninguém chegou a testar', lista(semTeste)]),
    '## Tempos',
    `${t.modo === 'abertura' ? 'Cada passo, do mais lento ao mais rápido.' : 'Os passos mais lentos.'} "Típico" é o do meio: metade foi mais rápida.`,
    lista(t.robos.tempos.slice(0, t.modo === 'abertura' ? undefined : 8).map((p) => `${p.passo}: ${tempos(p)} (${p.vezes} vezes)`)),
  ].join('\n\n') + '\n'
}

const tempos = (t: Tempo): string => `típico ${segundos(t.tipico_ms)}, 19 de cada 20 até ${segundos(t.quase_todos_ms)}, pior ${segundos(t.pior_ms)}`

/** Did the site keep up? */
function abertura(r: Resultado, m: Medidas | null): string[] {
  const lentos = r.tempos.filter((p) => p.quase_todos_ms >= LENTO_MS)
  return [
    '## Como o site aguentou',
    lentos.length === 0
      ? `🟢 Nenhum passo ficou lento: 19 de cada 20 pedidos levaram menos de ${segundos(LENTO_MS)}.`
      : `🟡 Ficou lento (${segundos(LENTO_MS)} ou mais para 1 de cada 20):\n${lista(lentos.map((p) => `${p.passo}: ${tempos(p)}`))}`,
    lista([
      `no máximo ${r.ao_mesmo_tempo} pessoas ao mesmo tempo`,
      ...(r.jornada === null ? [] : [`do começo à inscrição enviada, só esperando o site: ${tempos(r.jornada)}`]),
      `fotos recebidas: ${r.fotos.quantas}, ${r.fotos.mb} MB ao todo`,
      ...(m === null ? ['o servidor não foi medido'] : servidor(m)),
    ]),
    '**Minuto a minuto**, sem contar os arquivos das páginas',
    lista(r.minutos.map((x) => `${x.minuto}º: ${x.chegaram} chegaram, ${x.vezes} pedidos, ${tempos(x)}${x.surpresas === 0 ? '' : `, ❌ ${x.surpresas} surpresa(s)`}`)),
    ...(m === null || m.partes.length === 0 ? [] : [
      '**Cada parte do site** (1 processador = um deles ocupado o tempo todo)',
      lista([...m.partes.map((p) => `${p.nome}: típico ${numero(p.cpu_tipica)}, pior ${numero(p.cpu_pior)} processador(es); até ${Math.round(p.memoria_pior_mb)} MB`),
        `os próprios robôs, que também pesam no servidor: típico ${numero(m.robos_cpu.tipica)}, pior ${numero(m.robos_cpu.pior)}`]),
    ]),
  ]
}

function servidor(m: Medidas): string[] {
  return [
    `processadores do servidor (${m.nucleos}): ${Math.round(m.cpu.antes)}% antes, típico ${Math.round(m.cpu.tipica)}%, pior ${Math.round(m.cpu.pior)}%`,
    `esperando o disco: ${Math.round(m.disco.antes)}% do tempo antes, típico ${Math.round(m.disco.tipica)}%, pior ${Math.round(m.disco.pior)}%`,
    `memória livre: ${Math.round(m.memoria_mb.livre_antes)} MB antes, ${Math.round(m.memoria_mb.livre_pior)} MB no pior momento, de ${Math.round(m.memoria_mb.total)}`,
    m.banco === null ? 'banco: não foi medido' : `banco: até ${m.banco.conexoes_pior} de ${m.banco.limite} conexões, ${m.banco.trabalhando_pior} trabalhando ao mesmo tempo; ${m.banco.esperas} vezes um pedido esperou outro; ${m.banco.lentas} consultas lentas`,
    m.php === null ? 'PHP do site: não foi medido' : `PHP do site: até ${m.php.ocupados_pior} pedidos ao mesmo tempo, até ${m.php.fila_pior} na fila; bateu no limite ${m.php.bateu_no_limite} vez(es)`,
  ]
}

function resumo(quebradas: number, surpresas: number): string {
  if (quebradas === 0 && surpresas === 0) return '✅ Todas as regras testadas valeram.'
  return `❌ ${quebradas} regra(s) não valeram, e houve ${surpresas} surpresa(s).`
}

/** Grouped: two hundred robots with the same trouble are one line. */
function casos(todos: Caso[]): string {
  const grupos = new Map<string, string[]>()
  for (const c of todos) {
    const chave = `${c.passo}: ${c.detalhe}`
    grupos.set(chave, [...(grupos.get(chave) ?? []), c.robo])
  }
  return lista([...grupos].map(([chave, robos]) => {
    const quais = [...new Set(robos)].sort()
    return `${chave} — ${quais.slice(0, NO_MAXIMO).join(', ')}${quais.length > NO_MAXIMO ? ` e mais ${quais.length - NO_MAXIMO}` : ''}`
  }))
}

const lista = (linhas: string[]): string => (linhas.length === 0 ? '(nada)' : linhas.map((l) => `- ${l}`).join('\n'))
const numero = (n: number): string => n.toFixed(1).replace('.', ',')
const segundos = (ms: number): string => `${(ms / 1000).toFixed(1).replace('.', ',')} s`

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  process.stdout.write(relatorio(JSON.parse(await text(process.stdin)) as Tudo))
}
