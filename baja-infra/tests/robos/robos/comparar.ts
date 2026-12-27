/**
 * People in the same place must read the same thing, whatever HR decided
 * about their teams or, before the result is out, about the selection. They are compared inside each group of equal visible
 * states: if the internal result changed one word, its group has two
 * different pages.
 */
import type { Inscricao } from './cadastro.ts'
import type { Diario, Regra } from './diario.ts'

export interface Vista {
  conta: string
  /** What must not show: what HR decided about their teams ("sem decisão" when nothing), or the state inside the selection. */
  resultado: string
  /** What the person can read, from Cadastro.oQueVe(). */
  pagina: unknown
  /** The sign-ups on that page. */
  inscricoes: readonly Inscricao[]
  /** Those with the same one should read the same. */
  grupo: string
}

export function compararPaginas(vistas: readonly Vista[], diario: Diario, regra: Regra = 'resultado_escondido'): void {
  for (const grupo of new Set(vistas.map((v) => v.grupo))) {
    const doGrupo = vistas.filter((v) => v.grupo === grupo)
    // Only a group in which HR decided different things can show a difference.
    if (new Set(doGrupo.map((v) => v.resultado)).size < 2) continue
    const modelo = doGrupo[0]!.pagina
    for (const { conta, pagina } of doGrupo) {
      const onde = ondeDiferem(modelo, pagina)
      diario.conferir(regra, conta, 'comparar as páginas', onde.length === 0, `pessoas na mesma situação leem coisas diferentes em: ${onde.join(', ')}`)
    }
  }
}

/** The names of the fields that differ, never what is in them. */
export function ondeDiferem(a: unknown, b: unknown, caminho = 'página'): string[] {
  if (typeof a !== 'object' || typeof b !== 'object' || a === null || b === null) return a === b ? [] : [caminho]
  const chaves = new Set([...Object.keys(a), ...Object.keys(b)])
  return [...chaves].flatMap((c) => ondeDiferem((a as Record<string, unknown>)[c], (b as Record<string, unknown>)[c], `${caminho}.${c}`))
}
