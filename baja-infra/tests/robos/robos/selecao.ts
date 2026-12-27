/**
 * The season after HR has looked at everybody: the selection, its result and
 * the waitlist, and what each person can read at each moment.
 *
 * HR'S SIDE DOES NOT GO THROUGH THE SITE YET: the API has no addresses for it
 * (BAJAAPP-131). So #rh() asks bastidores/Selecao.php for each step. When the
 * API has them, #rh() is what changes. What a volunteer does here already
 * goes through the site.
 */
import { compararPaginas, type Vista } from './comparar.ts'
import { Parou, type Diario, type Regra } from './diario.ts'
import type { Pessoa } from './pessoas.ts'
import { Sorte } from './sorte.ts'

/** Account => the state inside the system, which the person may not always know. */
type Estados = Record<string, string>
export interface Passo {
  checagens: { regra: Regra; robo: string; passo: string; certo: boolean; detalhe: string }[]
  feitos: Record<string, number>
  tempos: [string, number][]
  /** Which part of the event it is about. */
  parte: string
  estados: Estados
}
/** What the selection needs from the rest of the program. */
export interface Ajuda {
  diario: Diario
  semente: number
  pessoas: readonly Pessoa[]
  /** One step of HR's work. */
  rh: (passo: 'escolher' | 'publicar' | 'chamar') => Promise<Passo | { erro: string }>
  /** Each of them enters and reads their own page. */
  olhar: (quem: readonly Pessoa[]) => Promise<Vista[]>
  /** Each of them leaves this part of the event, on their own page. */
  desistir: (quem: readonly Pessoa[], parte: string) => Promise<void>
  contar: (texto: string) => void
}

export async function selecionar(a: Ajuda): Promise<void> {
  a.contar('O RH escrevendo a demanda e as regras, e selecionando...')
  const { estados: dentro, parte } = await rh(a, 'escolher')
  a.contar('Todos olhando a própria página: ninguém pode notar nada...')
  const antes = await a.olhar(a.pessoas)
  compararPaginas(antes, a.diario)
  nadaMudou(antes, dentro, parte, a.diario)

  a.contar('O RH publicando, e todos olhando de novo...')
  const publicados = (await rh(a, 'publicar')).estados
  lemOResultado(await a.olhar(a.pessoas), publicados, parte, a.diario)

  // One in five of the selected cannot come after all. At least one, or nobody would be called.
  const comVaga = a.pessoas.filter((p) => publicados[p.conta] === 'selecionado')
  const saem = [...new Sorte(a.semente, 'desistem depois').alguns(comVaga.length, 0.2)].map((i) => comVaga[i]).filter((p) => p !== undefined)
  a.contar(`${saem.length} selecionados desistindo, e o RH chamando da lista de espera...`)
  await a.desistir(saem, parte)
  const depois = (await rh(a, 'chamar')).estados
  const mudaram = a.pessoas.filter((p) => depois[p.conta] !== publicados[p.conta])
  lemOResultado(await a.olhar(mudaram), depois, parte, a.diario)
}

/** Asks for a step, and writes in the log what was seen there. */
async function rh({ rh, diario }: Ajuda, passo: Parameters<Ajuda['rh']>[0]): Promise<Passo> {
  const r = await rh(passo)
  if ('erro' in r) {
    diario.surpresa('(RH)', `seleção: ${passo}`, r.erro)
    throw new Parou()
  }
  for (const c of r.checagens) diario.conferir(c.regra, c.robo, c.passo, c.certo, c.detalhe)
  for (const [oQue, vezes] of Object.entries(r.feitos)) diario.feito(oQue, vezes)
  for (const [qual, ms] of r.tempos) diario.tempo(qual, ms)
  return r
}

/** Before publishing: everybody reads "Inscrito", and the selected read the same page as the others. */
export function nadaMudou(vistas: readonly Vista[], dentro: Estados, parte: string, diario: Diario): void {
  for (const v of vistas) {
    const [le, estado] = [oQueLe(v, parte), dentro[v.conta]]
    if (estado !== undefined && estado !== 'desistiu') diario.conferir('selecao_escondida', v.conta, 'ler a página antes da publicação', le === 'inscrito', `leu "${le}", e o resultado não saiu`)
  }
  compararPaginas(vistas.map((v) => ({ ...v, resultado: dentro[v.conta] ?? 'não se inscreveu' })), diario, 'selecao_escondida')
}

/** After it: each one reads their own result. The words inside and outside are the same here. */
export function lemOResultado(vistas: readonly Vista[], dentro: Estados, parte: string, diario: Diario): void {
  for (const v of vistas) {
    const [le, estado] = [oQueLe(v, parte), dentro[v.conta]]
    if (estado !== undefined) diario.conferir('resultado_certo', v.conta, 'ler o resultado', le === estado, `leu "${le}", e o certo era "${estado}"`)
  }
}

function oQueLe(v: Vista, parte: string): string | undefined {
  return v.inscricoes.flatMap((i) => i.parts).find((p) => p.code === parte)?.state
}
