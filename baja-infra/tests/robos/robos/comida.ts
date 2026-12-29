/**
 * What the robots cannot eat, and so what the caterer's list must say. Only
 * sums: nothing here talks to the site.
 *
 * The robots know what each of them answered, and HR's board says on which
 * days each one works. From the two they count again, by themselves, and
 * cozinha.ts compares the result with the list, number by number.
 */
import type { Formulario, Pergunta, Respostas } from './formulario.ts'

/** What somebody said to one sensitive question. All empty: they left it blank. */
export interface Dito {
  /** The options that say by themselves what it is: "Vegana". */
  marcou: string[]
  /** The questions they still had to answer: "Outra" opens "Qual?". */
  pede: string[]
  /** In their own words. */
  texto: string | null
}
type Ditos = Record<string, Dito>
/** What one robot said when signing up, and after the result, when it is asked again. */
export interface Prato {
  inscricao: Ditos
  item: Ditos
}
/** How many people: in all, on each day, and with a place but no work yet. */
export interface Conta {
  people: number
  days: number[]
  no_day: number
}
export interface Lista {
  days: string[]
  everybody: Conta
  restrictions: { name: string; count: Conta }[]
  unnamed: Conta
  untold: Conta
  silent: Conta
  unconfirmed: number
}
/** Somebody with a place, and the days on which they work. */
export interface Presente {
  conta: string
  dias: ReadonlySet<string>
}
/** "robo-007 qual" => what HR called that text. */
export type Nomes = ReadonlyMap<string, string[]>

const perguntasDe = (f: Formulario): Pergunta[] => f.sections.flatMap((s) => s.questions)
const ehTexto = (p: Pergunta): boolean => p.type === 'texto_curto' || p.type === 'texto_longo'

/** The question where they write what it is, for an option such as "Outra"; null for the others. */
function abre(f: Formulario, pergunta: Pergunta, opcao: string): string | null {
  return perguntasDe(f).find((p) => p.sensitive && ehTexto(p) && p.show_if?.pergunta === pergunta.code && (p.show_if.um_de ?? []).includes(opcao))?.code ?? null
}

/**
 * The option that no robot ticks by chance, so that it can be of one person
 * only: "gluten: 1" is the number that is easiest to lose, or to hide.
 */
export function raraDe(f: Formulario, pergunta: Pergunta): string | null {
  const comuns = (pergunta.options ?? []).filter((o) => abre(f, pergunta, o.code) === null)
  return pergunta.sensitive && pergunta.type === 'varias' && comuns.length >= 3 ? comuns.at(-1)!.code : null
}

/** Reads the answers as the kitchen will. */
export function lerComida(f: Formulario, respostas: Respostas): Ditos {
  return Object.fromEntries(perguntasDe(f).filter((p) => p.sensitive).map((p) => {
    const r = (respostas[p.code] as { valor: unknown } | undefined)?.valor ?? null
    if (ehTexto(p)) return [p.code, { marcou: [], pede: [], texto: r as string | null }]
    if (p.type === 'sim_nao') return [p.code, { marcou: r === true ? [p.text] : [], pede: [], texto: null }]
    const marcadas = (p.options ?? []).filter((o) => (Array.isArray(r) ? r : [r]).includes(o.code))
    return [p.code, { marcou: marcadas.filter((o) => abre(f, p, o.code) === null).map((o) => o.label), pede: marcadas.flatMap((o) => abre(f, p, o.code) ?? []), texto: null }]
  }))
}

/** Capitals make no difference: "amendoim" is "Amendoim". */
const chave = (nome: string): string => nome.toLowerCase()
const vazio = (d: Dito): boolean => d.marcou.length === 0 && d.pede.length === 0 && d.texto === null

/** @param dias of the event, in order */
export function listaCerta(dias: string[], presentes: readonly Presente[], pratos: ReadonlyMap<string, Prato>, nomes: Nomes): Lista {
  const todos = presentes.map(({ conta, dias: trabalha }) => {
    const { inscricao, item } = pratos.get(conta) ?? { inscricao: {}, item: {} }
    // What they said last is what counts.
    const ditos = Object.entries({ ...inscricao, ...item })
    const chamados = ditos.filter(([, d]) => d.texto !== null).map(([codigo]) => nomes.get(`${conta} ${codigo}`) ?? [])
    return {
      trabalha,
      tem: new Set([...ditos.flatMap(([, d]) => d.marcou), ...chamados.flat()].map(chave)),
      semNome: chamados.some((n) => n.length === 0),
      semTexto: ditos.some(([, d]) => d.pede.some((codigo) => ({ ...inscricao, ...item })[codigo]?.texto == null)),
      // When signing up nobody has to answer, so a blank says nothing. After the result, a blank is "nothing".
      respondeu: ditos.some(([codigo, d]) => codigo in item || !vazio(d)),
      confirmou: ditos.every(([codigo]) => codigo in item),
    }
  })
  type Um = (typeof todos)[number]
  const contar = (serve: (p: Um) => boolean): Conta => {
    const quem = todos.filter(serve)
    return { people: quem.length, days: dias.map((dia) => quem.filter((p) => p.trabalha.has(dia)).length), no_day: quem.filter((p) => p.trabalha.size === 0).length }
  }
  return {
    days: dias,
    everybody: contar(() => true),
    restrictions: [...new Set(todos.flatMap((p) => [...p.tem]))].map((name) => ({ name, count: contar((p) => p.tem.has(name)) })),
    unnamed: contar((p) => p.semNome),
    untold: contar((p) => p.semTexto),
    silent: contar((p) => !p.respondeu),
    unconfirmed: todos.filter((p) => p.respondeu && !p.confirmou).length,
  }
}

/** Where the list is wrong, in words for the report. Empty: every number is right. */
export function errosDaLista(veio: Lista, certa: Lista): string[] {
  const mostrar = (c: Conta | undefined): string => (c === undefined ? 'não está lá' : `${c.people} (por dia: ${c.days.join(', ')}; sem dia: ${c.no_day})`)
  const linhas = (l: Lista): Map<string, Conta> => new Map([
    ['todos', l.everybody], ['ainda sem nome', l.unnamed], ['sem escrever qual', l.untold], ['sem resposta', l.silent],
    ...l.restrictions.map((r) => [`"${chave(r.name)}"`, r.count] as const),
  ])
  const [a, b] = [linhas(veio), linhas(certa)]
  const erros = [...new Set([...a.keys(), ...b.keys()])].filter((nome) => mostrar(a.get(nome)) !== mostrar(b.get(nome))).map((nome) => `${nome}: ${mostrar(a.get(nome))}, e devia ser ${mostrar(b.get(nome))}`)
  if (veio.restrictions.length !== linhas(veio).size - 4) erros.push('a mesma restrição está em duas linhas')
  if (veio.days.join() !== certa.days.join()) erros.push('os dias são outros')
  if (veio.unconfirmed !== certa.unconfirmed) erros.push(`sem confirmar: ${veio.unconfirmed}, e devia ser ${certa.unconfirmed}`)
  return erros
}
