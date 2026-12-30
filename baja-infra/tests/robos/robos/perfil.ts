/**
 * "Meu perfil" as the pages see it: cards, each with a version, its fields
 * and what is wrong or missing. And what a robot writes in each of them.
 * Nothing here talks to the server: cadastro.ts does.
 */
import { cpfDoSeuJeito, telefoneDoSeuJeito } from './errados.ts'
import type { ErroFormacao, Formacao, Pessoa } from './pessoas.ts'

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
    teams: sobreEquipes(p.equipe.texto),
  }
}

/** "Não" has no text; "sim" needs one. */
export const sobreEquipes = (texto: string | null): { has_tie: boolean; text?: string } => (texto === null ? { has_tie: false } : { has_tie: true, text: texto })

/** What a list of studies may have wrong => the spoiled list, and the field that the system must name. */
export const FORMACAO_ERRADA: Record<ErroFormacao, { estragar: (certas: Formacao[]) => Formacao[]; campo: string }> = {
  'formação sem escola': { estragar: ([um, ...resto]) => [{ ...um!, school: null }, ...resto], campo: 'items.0.school' },
  'ensino médio, que não se escolhe mais': { estragar: ([um, ...resto]) => [{ ...um!, level: 'medio' }, ...resto], campo: 'items.0.level' },
}

/** The cards that go in one request, each with the version that was on the screen. */
export function comVersao(cartoes: Cartao[], escrito: Escrito): Record<string, { version: string; data: Record<string, unknown> }> {
  return Object.fromEntries(Object.entries(escrito).map(([codigo, data]) => [codigo, { version: cartoes.find((c) => c.code === codigo)?.version ?? '', data }]))
}

/**
 * What the profile should ask of this person: no more, no less.
 *
 * @param paraInscricao signing up also asks, once, what they did at Baja; and a missing photo does not stop it
 * @param pedeFoto whether HR asks for a photo here
 */
export function oQueFalta(p: Pessoa, paraInscricao: boolean, pedeFoto: boolean): string[] {
  const jaTemos = p.chegada !== 'nova' && p.chegada !== 'repetida' // A "repetida" is a new record until HR joins the two.
  return [
    ...(jaTemos && p.telefone_no_cadastro === null ? [] : [`contact.phone: ${jaTemos ? 'wrong' : 'missing'}`]),
    'identity.cpf: missing',
    formacaoQueFalta(p.formacoes_no_cadastro),
    'teams.text: missing',
    ...(paraInscricao && p.historico !== 'registrado' ? ['history.facts: missing'] : []),
    ...(!paraInscricao && pedeFoto ? ['photo.photo: missing'] : []),
  ].sort()
}
/** Only the school, when the old spreadsheet had the rest. "Ensino médio" needs none. */
function formacaoQueFalta([primeira]: Formacao[]): string {
  if (primeira === undefined) return 'education.items: missing'
  return primeira.school === null && primeira.level !== 'medio' ? 'education.items.0.school: missing' : 'education.items: confirm'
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
    ['teams.has_tie', dados.teams?.has_tie, p.equipe.texto !== null],
    ['teams.text', dados.teams?.text, p.equipe.texto?.trim() ?? null],
  ]
  return certo.filter(([, veio, era]) => JSON.stringify(veio) !== JSON.stringify(era)).map(([campo]) => campo)
}
const emOrdem = (lista: unknown): unknown => (Array.isArray(lista) ? lista.map((i) => Object.fromEntries(Object.entries(i as object).sort())) : lista)

/** Only the last three digits, and in the same way for everybody: a CPF that is on another record must not look different. */
export function cpfEstaEscondido(mostrado: unknown, cpf: string | null): boolean {
  return cpf === null ? mostrado === null : mostrado === `•••.•••.••${cpf.slice(8, 9)}-${cpf.slice(9)}`
}
