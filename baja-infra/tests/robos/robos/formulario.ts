/**
 * Fills in a form as a person does: reads each question from what the page
 * received and answers it by its type. The forms are HR's and change, so
 * nothing here knows a form by heart.
 */
import { raraDe } from './comida.ts'
import { cpfDoSeuJeito, telefoneDoSeuJeito } from './errados.ts'
import type { Dias, Pessoa } from './pessoas.ts'
import { Sorte } from './sorte.ts'

export type Resposta = unknown
export type Respostas = Record<string, Resposta>
export interface Condicao {
  pergunta?: string
  todas?: Condicao[]
  qualquer?: Condicao[]
  igual?: unknown
  um_de?: string[]
  respondida?: boolean
  maior_que?: number
  menor_que?: number
}
export interface Pergunta {
  code: string
  type: string
  /** The question itself. */
  text: string
  required: boolean
  show_if: Condicao | null
  min: number | string | null
  max: number | string | null
  options: { code: string; label: string }[] | null
  first_day: string | null
  last_day: string | null
  sensitive: boolean
  is_cpf: boolean
}
export interface Formulario {
  version_id: number
  sections: { show_if: Condicao | null; questions: Pergunta[] }[]
}
/** Question code => what it is for ("pessoa.telefone"). The pages do not say it; bastidores/Preparo.php does. */
export type Fatos = Record<string, string>

/** How every sensitive text of a robot starts. After it comes whose it is. */
export const COMIDA = 'comida do '

/** @param soDela whether this is the one person with the restriction that nobody else has (raraDe, in comida.ts) */
export function preencher(formulario: Formulario, fatos: Fatos, pessoa: Pessoa, sorte: Sorte, soDela = false): Respostas {
  const respostas: Respostas = {}
  /** The same, without the consent around a sensitive one: what the conditions look at. */
  const ditas: Respostas = {}
  for (const secao of formulario.sections) {
    for (const p of secao.questions) {
      if (vale(secao.show_if, ditas) && vale(p.show_if, ditas)) {
        const r = p.code in fatos ? sabida(p, fatos[p.code]!, pessoa, sorte) : comida(formulario, p, soDela) ?? qualquerUma(p, pessoa, sorte, raraDe(formulario, p))
        if (r === null) continue
        ditas[p.code] = r
        respostas[p.code] = p.sensitive ? { valor: r, consentimento: true } : r
      }
    }
  }
  return respostas
}

/** The answer of the one with the rare restriction; null for everybody else, and for any other question. */
function comida(formulario: Formulario, p: Pergunta, soDela: boolean): Resposta {
  const rara = soDela ? raraDe(formulario, p) : null
  return rara === null ? null : [rara]
}

/** What this robot knows about itself. */
function sabida(p: Pergunta, fato: string, pessoa: Pessoa, sorte: Sorte): Resposta {
  switch (fato) {
    case 'pessoa.nome':
      return pessoa.nome
    case 'pessoa.apelido':
      return `R${pessoa.numero}`
    case 'pessoa.telefone':
      return telefoneDoSeuJeito(pessoa.telefone, pessoa.numero)
    case 'pessoa.tem_cpf':
      return pessoa.cpf !== null
    case 'pessoa.cpf':
      return pessoa.cpf === null ? null : cpfDoSeuJeito(pessoa.cpf, pessoa.numero)
    case 'formacao.concluida':
      return pessoa.formada
    case 'formacao.ano':
      return 2010 + (pessoa.numero % 15)
    case 'relacao_equipes':
      return (pessoa.equipe.texto ?? 'Não').slice(0, Number(p.max ?? 2000))
    case 'rodadas':
      return rodadas(p, pessoa, sorte)
    default:
      return qualquerUma(p, pessoa, sorte)
  }
}

/** Who has no day free cannot go to the event, but may read reports at home. */
function rodadas(p: Pergunta, pessoa: Pessoa, sorte: Sorte): string[] {
  const codigos = (p.options ?? []).map((o) => o.code)
  if (pessoa.dias === 'nenhum' && codigos.length > 1) return codigos.filter((c) => c !== 'presencial')
  return sorte.numero() < 0.4 ? [sorte.um(codigos)] : codigos
}

/** An acceptable answer to a question we know nothing about. */
function qualquerUma(p: Pergunta, { dias, conta }: Pessoa, sorte: Sorte, menos: string | null = null): Resposta {
  // Not everybody answers what they do not have to.
  if (!p.required && sorte.numero() < 0.3) return null
  const opcoes = (p.options ?? []).map((o) => o.code).filter((codigo) => codigo !== menos)
  switch (p.type) {
    case 'texto_curto':
      // What they cannot eat, for example. With a mark, to be found wherever it should not be.
      if (p.sensitive) return `${COMIDA}${conta}`
      return 'Resposta de robô'.slice(0, Number(p.max ?? 100))
    case 'texto_longo':
      return 'Resposta de robô.\nCom duas linhas, acentos (ação) e "aspas".'.slice(0, Number(p.max ?? 1000))
    case 'sim_nao':
      return sorte.numero() < 0.5
    case 'aceite':
      return true
    case 'numero':
      return sorte.inteiro(Number(p.min ?? 0), Math.min(Number(p.max ?? 10), Number(p.min ?? 0) + 10))
    case 'data':
      return String(p.min ?? p.max ?? new Date().toISOString().slice(0, 10))
    case 'escolha':
      return sorte.um(opcoes)
    case 'varias':
    case 'ordem': {
      const [min, max] = [Math.max(1, Number(p.min ?? 1)), Math.min(opcoes.length, Number(p.max ?? opcoes.length))]
      return sorte.embaralhar(opcoes).slice(0, sorte.inteiro(min, max))
    }
    case 'dias':
      return diasEntre(p.first_day!, p.last_day!).filter((_, i) => i === 0 || sorte.numero() < 0.5)
    case 'disponibilidade':
      return { periodos: periodos(diasEntre(p.first_day!, p.last_day!), dias, sorte) }
  }
  throw new Error(`O formulário tem um tipo de pergunta que os robôs não conhecem: ${p.type}`)
}

function periodos(todos: string[], dias: Dias, sorte: Sorte): { inicio: string; fim: string; nota?: string }[] {
  if (dias === 'poucas_horas') {
    const dia = sorte.um(todos)
    return [{ inicio: `${dia} 13:00`, fim: `${dia} 17:30`, nota: 'só à tarde' }]
  }
  const escolhidos = dias === 'todos' || todos.length === 1 ? todos : sorte.embaralhar(todos).slice(0, sorte.inteiro(1, todos.length - 1)).sort()
  return escolhidos.map((dia) => ({ inicio: `${dia} 08:00`, fim: `${dia} 18:00` }))
}

/** The same answers for an event that starts `quantos` days later. */
export function outrosDias(formulario: Formulario, respostas: Respostas, quantos: number): Respostas {
  const comDias = new Set(formulario.sections.flatMap((s) => s.questions).filter((p) => p.type === 'dias' || p.type === 'disponibilidade').map((p) => p.code))
  const depois = (dia: string): string => new Date(Date.parse(`${dia}T00:00:00Z`) + quantos * 86_400_000).toISOString().slice(0, 10)
  return Object.fromEntries(Object.entries(respostas).map(([codigo, r]) => [codigo, comDias.has(codigo) ? JSON.parse(JSON.stringify(r).replace(/\d{4}-\d{2}-\d{2}/g, depois)) : r]))
}

/** Both included. In UTC, so that no summer time can skip a day. */
export function diasEntre(primeiro: string, ultimo: string): string[] {
  const dias: string[] = []
  for (let t = Date.parse(`${primeiro}T00:00:00Z`); t <= Date.parse(`${ultimo}T00:00:00Z`); t += 86_400_000) {
    dias.push(new Date(t).toISOString().slice(0, 10))
  }
  return dias
}

/** Is this question on the screen? The same rules as the page's ("so_se" in docs/voluntarios.md). */
export function vale(c: Condicao | null, respostas: Respostas): boolean {
  if (c === null) return true
  if (c.todas) return c.todas.every((parte) => vale(parte, respostas))
  if (c.qualquer) return c.qualquer.some((parte) => vale(parte, respostas))
  const r = respostas[c.pergunta!]
  if (c.respondida !== undefined) return (r !== undefined) === c.respondida
  if (r === undefined) return false
  if (c.um_de) return (Array.isArray(r) ? r : [r]).some((codigo) => c.um_de!.includes(codigo as string))
  if (c.maior_que !== undefined) return (r as number) > c.maior_que
  if (c.menor_que !== undefined) return (r as number) < c.menor_que
  return r === c.igual
}
