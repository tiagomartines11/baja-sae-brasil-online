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
import type { Caso, Resultado } from './diario.ts'

export interface RegraConferida {
  frase: string
  vezes: number
  falhas: Caso[]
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
}

const NO_MAXIMO = 5

export function relatorio(t: Tudo): string {
  const regras = [...t.robos.regras, ...t.banco]
  const quebradas = regras.filter((r) => r.falhas.length > 0)
  const semTeste = regras.filter((r) => r.vezes === 0)
  const valeram = regras.filter((r) => r.vezes > 0 && r.falhas.length === 0)
  return [
    `# Robôs voluntários: ${t.lugar}`,
    `${resumo(quebradas.length, t.robos.surpresas.length)}`,
    `- ${t.robos.robos} robôs, modo "${t.modo}", semente ${t.semente}\n- começou em ${t.comecou} e levou ${t.minutos} min`,
    '## O que foi feito',
    lista(Object.entries(t.robos.feitos).map(([oQue, n]) => `${oQue}: ${n}`)),
    ...(quebradas.length === 0 ? [] : ['## Regras que NÃO valeram', quebradas.map((r) => `**${r.frase}**\n${casos(r.falhas)}`).join('\n\n')]),
    ...(t.robos.surpresas.length === 0 ? [] : ['## Surpresas', 'Coisas que os robôs não esperavam. Podem ser defeito do sistema ou dos robôs.', casos(t.robos.surpresas)]),
    '## Regras que valeram',
    lista(valeram.map((r) => `${r.frase} (${r.vezes})`)),
    ...(semTeste.length === 0 ? [] : ['## Regras que ninguém chegou a testar', lista(semTeste.map((r) => r.frase))]),
    '## Tempos',
    'Os passos mais lentos. "Típico" é o do meio: metade foi mais rápida.',
    lista(t.robos.tempos.slice(0, 8).map((p) => `${p.passo}: típico ${segundos(p.tipico_ms)}, pior ${segundos(p.pior_ms)} (${p.vezes} vezes)`)),
  ].join('\n\n') + '\n'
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
const segundos = (ms: number): string => `${(ms / 1000).toFixed(1).replace('.', ',')} s`

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  process.stdout.write(relatorio(JSON.parse(await text(process.stdin)) as Tudo))
}
