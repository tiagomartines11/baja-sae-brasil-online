/**
 * "Meu perfil" as the pages see it: cards, each with a version, its fields
 * and what is wrong or missing. And what a robot writes in each of them.
 * Nothing here talks to the server: cadastro.ts does.
 */
import { cpfDoSeuJeito, telefoneDoSeuJeito } from './errados.ts'
import type { Pessoa } from './pessoas.ts'

export interface Cartao {
  code: string
  version: string
  fields: Record<string, unknown>
  problems: Record<string, string>
  data: Record<string, unknown>
}
export interface Falta {
  card: string
  field: string
  reason: 'missing' | 'wrong' | 'confirm'
}
/** Card => field => what the person writes. */
export type Escrito = Record<string, Record<string, unknown>>

/** What this robot answers, in each card that a volunteer must fill in. */
export function oQueEscreve(p: Pessoa): Escrito {
  return {
    contact: { phone: telefoneDoSeuJeito(p.telefone, p.numero) },
    identity: p.cpf === null ? { has_no_cpf: true } : { cpf: cpfDoSeuJeito(p.cpf, p.numero) },
    education: { items: p.formacoes },
    teams: { text: p.equipe.texto },
  }
}

/** The cards that go in one request, each with the version that was on the screen. */
export function comVersao(cartoes: Cartao[], escrito: Escrito): Record<string, { version: string; data: Record<string, unknown> }> {
  return Object.fromEntries(Object.entries(escrito).map(([codigo, data]) => [codigo, { version: cartoes.find((c) => c.code === codigo)?.version ?? '', data }]))
}

/**
 * What the profile should ask of this person: no more, no less.
 *
 * @param paraInscricao signing up also asks, once, what they did at Baja
 */
export function oQueFalta(p: Pessoa, paraInscricao: boolean): string[] {
  const jaTemos = p.chegada !== 'nova' && p.chegada !== 'repetida' // A "repetida" is a new record until HR joins the two.
  return [
    ...(jaTemos && p.telefone_no_cadastro === null ? [] : [`contact.phone: ${jaTemos ? 'wrong' : 'missing'}`]),
    'identity.cpf: missing',
    `education.items: ${jaTemos && p.formacao_no_cadastro ? 'confirm' : 'missing'}`,
    'teams.text: missing',
    ...(paraInscricao && p.historico !== 'registrado' ? ['history.facts: missing'] : []),
  ].sort()
}

/** The fields whose value is not the one written. */
export function diferentesNoPerfil(p: Pessoa, cartoes: Cartao[]): string[] {
  const dados = Object.fromEntries(cartoes.map((c) => [c.code, c.data]))
  const certo: [string, unknown, unknown][] = [
    // Kept in one format, however it was typed.
    ['contact.phone', dados.contact?.phone, `+55${p.telefone.replace(/\D/g, '')}`],
    ['identity.name', dados.identity?.name, p.nome],
    ['identity.has_no_cpf', dados.identity?.has_no_cpf, p.cpf === null],
    ['education.items', emOrdem(dados.education?.items), emOrdem(p.formacoes)],
    ['teams.text', dados.teams?.text, p.equipe.texto.trim()],
  ]
  return certo.filter(([, veio, era]) => JSON.stringify(veio) !== JSON.stringify(era)).map(([campo]) => campo)
}
const emOrdem = (lista: unknown): unknown => (Array.isArray(lista) ? lista.map((i) => Object.fromEntries(Object.entries(i as object).sort())) : lista)

/** Only the last three digits, and in the same way for everybody: a CPF that is on another record must not look different. */
export function cpfEstaEscondido(mostrado: unknown, cpf: string | null): boolean {
  return cpf === null ? mostrado === null : mostrado === `•••.•••.••${cpf.slice(8, 9)}-${cpf.slice(9)}`
}
