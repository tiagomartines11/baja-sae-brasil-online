/**
 * Small conversions for robos.sh, so that the shell never takes JSON apart:
 *
 *     node juntar.ts <what> [name=value ...] < files, one JSON per line
 */
import { text } from 'node:stream/consumers'
import type { Plano } from './pessoas.ts'

type Contagem = { total: number; robos: number; depois?: number }
type Tabelas = Record<string, Contagem>

const [oQue, ...opcoes] = process.argv.slice(2)
const opcao = Object.fromEntries(opcoes.map((o) => [o.slice(0, o.indexOf('=')), o.slice(o.indexOf('=') + 1)])) as Record<string, string>
const linhas = (await text(process.stdin)).split('\n').filter((l) => l !== '').map((l) => JSON.parse(l))

switch (oQue) {
  /** plan, password => what forum/contas.php needs: everybody but who creates their own account */
  case 'contas': {
    const [plano, senha] = linhas as [Plano, string]
    const outros = [plano.leitor, plano.cozinha, plano.regional?.conta ?? null, plano.incluida?.conta ?? null].filter((conta) => conta !== null)
    const nomes = [...plano.pessoas.filter((p) => !p.cria_conta).map((p) => p.conta), ...plano.rh, ...outros]
    console.log(JSON.stringify({ senha, contas: nomes.map((nome) => ({ nome, email: `${nome}@robos.invalid` })) }))
    break
  }
  /** plan, password, what Preparo.php said => what rodar.ts needs */
  case 'pedido': {
    const [plano, senha, contexto] = linhas
    const lugar = { alvo: opcao.alvo, dominio: opcao.dominio, esquema: opcao.esquema }
    console.log(JSON.stringify({ modo: opcao.modo, juntos: Number(opcao.juntos), minutos: Number(opcao.minutos), mailpit: 'http://mailpit:8025', cena: { comPaginas: opcao.modo === 'abertura', lugar, plano, senha, eventos: contexto.eventos, nome_do_evento: contexto.nome_do_evento, competicao: contexto.competicao, dias_entre_eventos: contexto.dias_entre_eventos, programa: contexto.programa, fatos: contexto.fatos, pede: contexto.pede } }))
    break
  }
  /** what rodar.ts found, what Regras.php found, what the logs had, and on opening day what medidas.ts made => what relatorio.ts needs */
  case 'tudo': {
    const [robos, banco, logs, medidas] = linhas
    console.log(JSON.stringify({ semente: Number(opcao.semente), modo: opcao.modo, lugar: opcao.lugar, comecou: opcao.comecou, minutos: Number(opcao.minutos), robos, banco: [...banco, logs], medidas: medidas ?? null }))
    break
  }
  /** the system's tables, the forum's => a list to read */
  case 'limpeza': {
    const [sistema, forum] = linhas as [{ tabelas: Tabelas; arquivos: Contagem & { sem_dono: number }; misturas?: string[] }, { contas: number; tabelas: Tabelas }]
    mostrar('No sistema', sistema.tabelas)
    mostrarFotos(sistema.arquivos)
    mostrar('No fórum', forum.tabelas)
    if ((sistema.misturas ?? []).length > 0) {
      console.log(`\nATENÇÃO: há coisas de robôs misturadas com as de outras pessoas. Assim, nada será apagado:\n- ${sistema.misturas!.join('\n- ')}`)
      process.exitCode = 1
    }
    break
  }
  default:
    console.error('juntar.ts: contas, pedido, tudo ou limpeza')
    process.exitCode = 2
}

/** The photos are files, outside the database, two for each: a large and a small one. */
function mostrarFotos({ total, robos, depois, sem_dono }: Contagem & { sem_dono: number }): void {
  const ficaram = depois === undefined ? '' : `; ficaram ${depois}`
  console.log(`\nArquivos de fotos: ${robos} dos robôs, ${total - robos} dos outros${ficaram}`)
  if (sem_dono > 0) console.log(`  Desses outros, ${sem_dono} não são de ninguém: sobraram de fotos apagadas, e a limpeza diária do sistema os leva.`)
}

/** Only the tables with something of ours are listed; of the others, that they were counted too. */
function mostrar(titulo: string, tabelas: Tabelas): void {
  const nossas = Object.entries(tabelas).filter(([, n]) => n.robos > 0)
  const apagou = Object.values(tabelas).some((n) => n.depois !== undefined)
  const coluna = (texto: string | number): string => String(texto).padStart(12)
  console.log(`\n${titulo.padEnd(34)}${coluna('dos robôs')}${coluna('dos outros')}${apagou ? coluna('ficaram') : ''}`)
  for (const [tabela, n] of nossas) console.log(`  ${tabela.padEnd(32)}${coluna(n.robos)}${coluna(n.total - n.robos)}${apagou ? coluna(n.depois!) : ''}`)
  const soma = nossas.reduce((s, [, n]) => s + n.robos, 0)
  console.log(`  ${soma} linha(s) de robôs em ${nossas.length} tabela(s). Contei também as outras ${Object.keys(tabelas).length - nossas.length}, que não têm nada deles.`)
}
