/**
 * Typing the course and the school. When a person stops for an instant, the
 * page asks for names that match (SuggestField.svelte), so each of them is two
 * or three requests more, also on opening day. Called by cadastro.ts.
 */
import type { Pessoa } from './pessoas.ts'
import type { Sessao } from './sessao.ts'

/** What somebody who studies at a school of the list starts to type. */
const COMECO = { course: 'engenh', school: 'univers' } as const
type Campo = keyof typeof COMECO

/**
 * Whoever uses the suggestions ends with a name of the list, which from then
 * on is what they "wrote" (pessoa.formacoes). The others go on to the end.
 *
 * @returns the name as the list has it, for each field where one was taken
 */
export async function digitarEstudos(pessoa: Pessoa, sessao: Sessao): Promise<Partial<Record<Campo, string>>> {
  const estudo = pessoa.formacoes[0]!
  const nomes: Partial<Record<Campo, string>> = {}
  for (const campo of ['course', 'school'] as const) {
    if (!pessoa.faz.usa_sugestao || estudo.level !== 'graduacao') {
      const inteiro = estudo[campo] ?? ''
      for (const ate of [Math.ceil(inteiro.length / 2), inteiro.length]) await sugerir(sessao, campo, inteiro.slice(0, ate))
      continue
    }
    const sugeridos = await sugerir(sessao, campo, COMECO[campo])
    if (sugeridos.length > 0) estudo[campo] = nomes[campo] = sugeridos[pessoa.numero % sugeridos.length]!
  }
  return nomes
}

/** "Engenharia Mecânica" as many type it: "engenharia mecanica". */
export const semAcento = (nome: string): string => nome.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()

async function sugerir(sessao: Sessao, field: Campo, text: string): Promise<string[]> {
  return (await sessao.pedir<{ names: string[] }>('ver sugestões de curso e escola', 'POST', 'profile/suggestions', { field, text })).dados.names
}
