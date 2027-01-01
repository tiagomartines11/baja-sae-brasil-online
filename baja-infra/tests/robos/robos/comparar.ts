/**
 * People in the same place must read the same thing, whatever HR decided
 * about their teams or, before the result is out, about the selection. They
 * are compared inside each group of equal visible states: if the internal
 * result changed one word, its group has two different pages.
 */
import type { Cadastro, Inscricao } from './cadastro.ts'
import type { Diario, Regra } from './diario.ts'
import type { Pessoa } from './pessoas.ts'

export interface Vista {
  conta: string
  /** What must not show: what HR decided about their teams ("sem decisão" when nothing), or their state inside the selection. */
  resultado: string
  /** What the person can read, from Cadastro.oQueVe(). */
  pagina: unknown
  /** The sign-ups on that page. */
  inscricoes: readonly Inscricao[]
  /** Those with the same one should read the same. */
  grupo: string
}

/** What one of them read, with who must read the same. */
export function aVista(p: Pessoa, pagina: Awaited<ReturnType<Cadastro['oQueVe']>>): Vista {
  const [cadastro, inscricoes] = pagina
  // Joined with an old record, a person has that one's history; and who stopped
  // in the middle still has things to correct. Compared only with others like them.
  const parou = p.faz.desiste_no_meio && [p.telefone_no_cadastro !== null, p.formacoes_no_cadastro]
  // Whoever is asked for their CPF again reads that on their page, and is meant to.
  // Why somebody is not eligible is different for each reason, and is meant to be read. Until the result is out there is none: see leitura.ts.
  const partes = inscricoes.map((i) => [i.event.code, i.state, i.parts.map(({ code, state, explanation, confirm, to_do, activities }) => [code, state, explanation, confirm, to_do, activities])])
  const grupo = JSON.stringify([p.chegada === 'repetida', parou, p.rh.pede_cpf, cadastro?.state, cadastro?.sent_at, partes])
  return { conta: p.conta, resultado: p.rh.equipe ?? 'sem decisão', grupo, pagina, inscricoes }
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
