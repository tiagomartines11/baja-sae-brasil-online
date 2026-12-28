/**
 * What medir.sh and bastidores/Medidor.php wrote down, second by second, as
 * the few numbers that go in the report:
 *
 *     node medidas.ts <processors> <robots' container> < both files, one after the other > resumo.json
 */
import { text } from 'node:stream/consumers'
import { pathToFileURL } from 'node:url'

interface DoBanco {
  banco: Record<string, number>
  php: Record<string, number> | null
}
export interface Medidas {
  nucleos: number
  /** Of the whole server, in per cent. */
  cpu: { antes: number; tipica: number; pior: number }
  /** Of the time, in per cent: processors with nothing to do but wait for the disk. The database waits for it at every write. */
  disco: { antes: number; tipica: number; pior: number }
  memoria_mb: { total: number; livre_antes: number; livre_pior: number }
  /** In processors: 1 is one of them, busy all the time. */
  partes: { nome: string; cpu_tipica: number; cpu_pior: number; memoria_pior_mb: number }[]
  /** The robots run on the same server, and weigh on it too. */
  robos_cpu: { tipica: number; pior: number }
  banco: { conexoes_pior: number; limite: number; trabalhando_pior: number; esperas: number; lentas: number } | null
  php: { ocupados_pior: number; fila_pior: number; bateu_no_limite: number } | null
}

export function resumir(linhas: readonly string[], nucleos: number, robos: string): Medidas {
  const cpus: number[] = []
  const discos: number[] = []
  const livres: number[] = []
  const partes = new Map<string, { cpu: number[]; mb: number[] }>()
  const doBanco: DoBanco[] = []
  let total = 0
  let antes: { ocupado: number; disco: number; tudo: number } | null = null
  for (const linha of linhas) {
    const [tipo, resto] = [linha[0], linha.slice(2)]
    if (tipo === '{') doBanco.push(JSON.parse(linha) as DoBanco)
    else if (tipo === 'S') {
      // Counted since the server was turned on, so each pair of lines says what happened between them.
      const t = resto.split(/\s+/).slice(1, 9).map(Number)
      const tudo = t.reduce((a, b) => a + b, 0)
      const agora = { tudo, ocupado: tudo - t[3]! - t[4]!, disco: t[4]! } // Without "idle" and "waiting for the disk".
      if (antes !== null && agora.tudo > antes.tudo) {
        cpus.push((100 * (agora.ocupado - antes.ocupado)) / (agora.tudo - antes.tudo))
        discos.push((100 * (agora.disco - antes.disco)) / (agora.tudo - antes.tudo))
      }
      antes = agora
    } else if (tipo === 'M') {
      const [nome, kb] = resto.split(': ')
      if (nome === 'MemTotal') total = Number(kb) / 1024
      else livres.push(Number(kb) / 1024)
    } else if (tipo === 'D') {
      const [nome, cpu, memoria] = resto.split('|')
      const p = partes.get(nome!) ?? { cpu: [], mb: [] }
      p.cpu.push(parseFloat(cpu!) / 100)
      p.mb.push(emMb(memoria!.split('/')[0]!))
      partes.set(nome!, p)
    }
  }
  const dosRobos = partes.get(robos)?.cpu ?? []
  partes.delete(robos)
  const php = doBanco.flatMap((b) => (b.php === null ? [] : [b.php]))
  const [primeiro, ultimo] = [doBanco[0]?.banco, doBanco.at(-1)?.banco]
  const maior = (lista: (number | undefined)[]): number => lista.reduce<number>((m, n) => Math.max(m, n ?? 0), 0)
  return {
    nucleos,
    cpu: { antes: cpus[0] ?? 0, tipica: doMeio(cpus), pior: maior(cpus) },
    disco: { antes: discos[0] ?? 0, tipica: doMeio(discos), pior: maior(discos) },
    memoria_mb: { total, livre_antes: livres[0] ?? 0, livre_pior: livres.length === 0 ? 0 : Math.min(...livres) },
    partes: [...partes].map(([nome, p]) => ({ nome, cpu_tipica: doMeio(p.cpu), cpu_pior: maior(p.cpu), memoria_pior_mb: maior(p.mb) })).sort((a, b) => b.cpu_tipica - a.cpu_tipica),
    robos_cpu: { tipica: doMeio(dosRobos), pior: maior(dosRobos) },
    banco: primeiro === undefined || ultimo === undefined ? null : {
      conexoes_pior: maior(doBanco.map((b) => b.banco.Threads_connected)),
      limite: ultimo.max_connections ?? 0,
      trabalhando_pior: maior(doBanco.map((b) => b.banco.Threads_running)),
      esperas: (ultimo.Innodb_row_lock_waits ?? 0) - (primeiro.Innodb_row_lock_waits ?? 0),
      lentas: (ultimo.Slow_queries ?? 0) - (primeiro.Slow_queries ?? 0),
    },
    php: php.length === 0 ? null : {
      ocupados_pior: maior(php.map((p) => p['active processes'])),
      fila_pior: maior(php.map((p) => p['listen queue'])),
      // Since PHP started, so only what was added counts. It is zero again when PHP starts again.
      bateu_no_limite: Math.max(0, (php.at(-1)!['max children reached'] ?? 0) - (php[0]!['max children reached'] ?? 0)),
    },
  }
}

const doMeio = (n: number[]): number => [...n].sort((a, b) => a - b)[Math.floor(n.length / 2)] ?? 0

/** "512MiB", "1.2GiB", "900KiB" */
function emMb(texto: string): number {
  const [, numero, unidade] = /^([\d.]+)\s*([KMG]?)i?B$/.exec(texto.trim()) ?? []
  return Number(numero ?? 0) * ({ G: 1024, M: 1, K: 1 / 1024 }[unidade ?? ''] ?? 1 / 1024 ** 2)
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  console.log(JSON.stringify(resumir((await text(process.stdin)).split('\n').filter((l) => l !== ''), Number(process.argv[2]), process.argv[3] ?? '')))
}
