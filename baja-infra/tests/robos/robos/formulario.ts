/**
 * Fills in a form as a person does: reads each question from what the page
 * received and answers it by its type. The forms are HR's and change, so
 * nothing here knows a form by heart.
 */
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

export function preencher(formulario: Formulario, fatos: Fatos, pessoa: Pessoa, sorte: Sorte): Respostas {
  const respostas: Respostas = {}
  for (const secao of formulario.sections) {
    for (const p of secao.questions) {
      if (vale(secao.show_if, respostas) && vale(p.show_if, respostas)) {
        const r = p.code in fatos ? sabida(p, fatos[p.code]!, pessoa, sorte) : qualquerUma(p, pessoa.dias, sorte)
        if (r !== null) respostas[p.code] = p.sensitive ? { valor: r, consentimento: true } : r
      }
    }
  }
  return respostas
}

/** The code of the question with this purpose, or undefined when the form does not ask it. */
export function perguntaSobre(fatos: Fatos, fato: string): string | undefined {
  return Object.keys(fatos).find((codigo) => fatos[codigo] === fato)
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
      return pessoa.equipe.texto.slice(0, Number(p.max ?? 2000))
    case 'rodadas':
      return rodadas(p, pessoa, sorte)
    default:
      return qualquerUma(p, pessoa.dias, sorte)
  }
}

/** Who has no day free cannot go to the event, but may read reports at home. */
function rodadas(p: Pergunta, pessoa: Pessoa, sorte: Sorte): string[] {
  const codigos = (p.options ?? []).map((o) => o.code)
  if (pessoa.dias === 'nenhum' && codigos.length > 1) return codigos.filter((c) => c !== 'presencial')
  return sorte.numero() < 0.4 ? [sorte.um(codigos)] : codigos
}

/** An acceptable answer to a question we know nothing about. */
function qualquerUma(p: Pergunta, dias: Dias, sorte: Sorte): Resposta {
  // Not everybody answers what they do not have to.
  if (!p.required && sorte.numero() < 0.3) return null
  const opcoes = (p.options ?? []).map((o) => o.code)
  switch (p.type) {
    case 'texto_curto':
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
