/**
 * Invents the people of a run: who they are and everything they will decide.
 * It talks to no server, so the whole season can be read, and repeated,
 * before anything happens.
 */
import { cpfInventado } from './cpf.ts'
import { CPF_ERRADO, EMAIL_ERRADO, TELEFONE_ERRADO, type ErroCpf, type ErroEmail, type ErroTelefone } from './errados.ts'
import { VINCULOS, type Resultado, type Vinculo } from './equipes.ts'
import { nomeDeRobo } from './nome.ts'
import { Sorte } from './sorte.ts'

/** How they get to the system. */
export type Chegada =
  | 'nova' // never volunteered
  | 'mesmo_email' // on file, with the address of their forum account: connected by itself
  | 'pede_link' // on file with an old address: asks for a link
  | 'convidada' // on file with an old address: got an invitation
  | 'repetida' // on file, but says "é minha primeira vez": HR will see two records
export type Dias = 'todos' | 'alguns' | 'poucas_horas' | 'nenhum'
export type Decisao = 'aprovar' | 'perguntar' | 'recusar' | 'deixar'

/** A course, as the profile keeps it. For one not finished, the year they expect to. */
export interface Formacao {
  level: string
  course: string | null
  school: string | null
  finished: boolean
  year: number
}
/** What they did at Baja before: on record, never, one of the events of the list, or one that is not there. */
export type Historico = 'registrado' | 'nunca' | 'da_lista' | 'escrito'

export interface Pessoa {
  numero: number
  conta: string
  email: string
  /** The address on file, when it is not the one of the account. */
  email_no_cadastro: string | null
  nome: string
  telefone: string
  /** The old spreadsheet had it wrong, and the person will see it so. */
  telefone_no_cadastro: string | null
  cpf: string | null
  chegada: Chegada
  /** Creates the forum account on the forum's page, instead of finding it ready. */
  cria_conta: boolean
  formada: boolean
  formacoes: Formacao[]
  /** An old spreadsheet had their education: the page only asks if it is still the same. */
  formacao_no_cadastro: boolean
  historico: Historico
  dias: Dias
  equipe: { tipo: Vinculo; texto: string }
  faz: {
    rascunho_e_volta: boolean
    aperta_duas_vezes: boolean
    corrige: boolean
    duas_abas: boolean
    desiste_no_meio: boolean
    cancela: boolean
    usa_cpf_de: string | null
    sessao_cai: boolean
    bisbilhota: boolean
  }
  /** What they type wrong the first time, before getting it right. */
  erra: { cpf: ErroCpf | null; telefone: ErroTelefone | null; email: ErroEmail | null }
  rh: { decisao: Decisao; equipe: Resultado | null; os_dois_juntos: boolean }
}

export interface Plano {
  semente: number
  pessoas: Pessoa[]
  /** The accounts of the HR robots. */
  rh: string[]
}

const NOMES = ['Abel', "D'Ávila", 'Ana-Lia', 'Bia', 'Caio', 'Dora', 'Enzo', 'Flora', 'Guto', 'Helena', 'Ivo', 'Joana', 'Kauã', 'Lia', 'Mário', 'Nina', 'Otto', 'Paula', 'Quirino', 'Rute', 'Saulo', 'Tainá', 'Ugo', 'Vera', 'Wilson', 'Xênia', 'Yara', 'Zeca']
const RH = ['robo-901', 'robo-902']

/**
 * @param quantos from 20 (one of each kind) to 900
 * @param peloForum whether a few create their own forum account; the rest of the plan is the same either way
 */
export function inventarPlano(semente: number, quantos: number, peloForum = false): Plano {
  if (!Number.isInteger(semente) || semente < 0 || !Number.isInteger(quantos) || quantos < 20 || quantos > 900) {
    throw new Error('A semente é um número inteiro, e o número de robôs vai de 20 a 900.')
  }
  const s = new Sorte(semente, 'pessoas')
  const chegadas = s.repartir<Chegada>(quantos, { nova: 50, mesmo_email: 25, pede_link: 10, convidada: 10, repetida: 5 })
  const dias = s.repartir<Dias>(quantos, { todos: 45, alguns: 35, poucas_horas: 15, nenhum: 5 })
  const pesos = Object.fromEntries(Object.entries(VINCULOS).map(([tipo, v]) => [tipo, v.peso])) as Record<Vinculo, number>
  const vinculos = s.repartir<Vinculo>(quantos, pesos)
  // Only new records wait for HR's approval. The others were approved years ago, and HR reads their answer about teams.
  const espera = (c: Chegada): boolean => c === 'nova' || c === 'repetida'
  const daFila = s.repartir<Decisao>(chegadas.filter(espera).length, { aprovar: 80, perguntar: 10, recusar: 4, deixar: 6 })
  const decisoes = chegadas.map((c): Decisao => (espera(c) ? daFila.pop()! : s.numero() < 0.06 ? 'deixar' : 'aprovar'))
  const h = new Sorte(semente, 'histórico')
  const novos = chegadas.filter(espera).length
  const dosNovos = h.repartir<Historico>(novos, { registrado: 0, nunca: 50, da_lista: 25, escrito: 25 })
  const dosAntigos = h.repartir<Historico>(quantos - novos, { registrado: 70, nunca: 30, da_lista: 0, escrito: 0 })
  const semFormacao = h.alguns(quantos, 0.4)
  const parte = (quanto: number): Set<number> => s.alguns(quantos, quanto)
  const [formadas, estrangeiras, voltam, duasVezes, corrigem, duasAbas, desistem, cancelam, sessoes, curiosas] = [0.6, 0.03, 0.25, 0.2, 0.15, 0.08, 0.08, 0.06, 0.05, 0.1].map(parte) as Set<number>[]
  const semFaculdade = new Set(h.embaralhar(chegadas.map((_, i) => i).filter((i) => !formadas!.has(i))).slice(0, Math.max(1, Math.round(quantos * 0.08))))

  const pessoas = chegadas.map((chegada, i): Pessoa => {
    const n = i + 1
    const eu = new Sorte(semente, `pessoa ${n}`)
    const conta = `robo-${String(n).padStart(3, '0')}`
    const tipo = vinculos[i]!
    const outroEmail = chegada === 'pede_link' || chegada === 'convidada' || chegada === 'repetida'
    const cpf = estrangeiras!.has(i) ? null : cpfInventado(semente, n)
    return {
      numero: n,
      conta,
      email: `${conta}@robos.invalid`,
      email_no_cadastro: outroEmail ? `${conta}-antigo@robos.invalid` : null,
      nome: nomeDeRobo(eu.um(NOMES), n),
      telefone: `11 90000-0${String(n).padStart(3, '0')}`,
      telefone_no_cadastro: null,
      cpf,
      chegada,
      cria_conta: false,
      formada: formadas!.has(i),
      formacoes: estudos(n, formadas!.has(i), semFaculdade.has(i)),
      formacao_no_cadastro: !espera(chegada) && !semFormacao.has(i),
      historico: (espera(chegada) ? dosNovos : dosAntigos).pop()!,
      dias: dias[i]!,
      equipe: { tipo, texto: eu.um(VINCULOS[tipo].textos) },
      faz: {
        rascunho_e_volta: voltam!.has(i),
        aperta_duas_vezes: duasVezes!.has(i),
        corrige: corrigem!.has(i),
        duas_abas: duasAbas!.has(i),
        desiste_no_meio: desistem!.has(i),
        cancela: cancelam!.has(i),
        usa_cpf_de: null,
        sessao_cai: sessoes!.has(i),
        bisbilhota: curiosas!.has(i),
      },
      erra: { cpf: null, telefone: null, email: null },
      rh: { decisao: decisoes[i]!, equipe: decisoes[i] === 'deixar' ? null : eu.um(VINCULOS[tipo].decisoes), os_dois_juntos: false },
    }
  })
  digitarErrado(pessoas, new Sorte(semente, 'erros'))
  usarCpfAlheio(pessoas, s, Math.max(1, Math.round(quantos * 0.02)))
  // The two of HR press at the same moment, about somebody who waits for them.
  const disputadas = s.embaralhar(pessoas.filter((p) => p.chegada === 'nova' && p.rh.decisao === 'aprovar'))
  for (const p of disputadas.slice(0, Math.max(1, Math.round(quantos * 0.03)))) p.rh.os_dois_juntos = true
  if (peloForum) {
    // Two newcomers, and one whose address is on file: connected only because the forum confirmed it.
    const quem = [...pessoas.filter((p) => p.chegada === 'nova').slice(0, 2), pessoas.find((p) => p.chegada === 'mesmo_email')!]
    for (const p of quem) p.cria_conta = true
  }
  return { semente, pessoas, rh: RH }
}

/** Graduates of several years, some of them studying again; students; and people who never went to a university. */
function estudos(n: number, formada: boolean, semFaculdade: boolean): Formacao[] {
  const [curso, escola, este] = ['Engenharia de Robôs', 'Universidade Inventada', new Date().getFullYear()]
  if (!formada) {
    return semFaculdade
      ? [{ level: 'medio', course: null, school: null, finished: true, year: 2005 + (n % 15) }]
      : [{ level: 'graduacao', course: curso, school: n % 2 === 0 ? escola : null, finished: false, year: este + 1 + (n % 4) }]
  }
  const graduacao = { level: 'graduacao', course: curso, school: escola, finished: true, year: 2010 + (n % 15) }
  return n % 5 === 0 ? [graduacao, { level: 'mestrado', course: null, school: escola, finished: false, year: este + 1 }] : [graduacao]
}

/**
 * Chooses who types what wrong. Each kind of mistake goes round, so that with
 * 300 people every kind is there several times, and with 20 at least one
 * person gets each of CPF, phone and e-mail wrong.
 */
function digitarErrado(pessoas: Pessoa[], s: Sorte): void {
  const escolher = <T extends string>(quem: Pessoa[], quanto: number, tipos: Record<T, unknown>, marcar: (p: Pessoa, tipo: T) => void): void => {
    const nomes = s.embaralhar(Object.keys(tipos) as T[])
    s.embaralhar(quem).slice(0, Math.max(1, Math.round(quem.length * quanto))).forEach((p, i) => marcar(p, nomes[i % nomes.length]!))
  }
  escolher(pessoas.filter((p) => p.cpf !== null), 0.12, CPF_ERRADO, (p, tipo) => { p.erra.cpf = tipo })
  escolher(pessoas, 0.12, TELEFONE_ERRADO, (p, tipo) => { p.erra.telefone = tipo })
  // The only ones who type an address: they ask for a link to the one on file.
  escolher(pessoas.filter((p) => p.chegada === 'pede_link'), 0.5, EMAIL_ERRADO, (p, tipo) => { p.erra.email = tipo })
  escolher(pessoas.filter((p) => p.chegada !== 'nova'), 0.2, TELEFONE_ERRADO, (p, tipo) => { p.telefone_no_cadastro = TELEFONE_ERRADO[tipo](p.telefone) })
}

/**
 * Somebody types the CPF of another robot, who has already sent theirs. Both
 * people must be ordinary in everything else: here we want to see one thing.
 */
function usarCpfAlheio(pessoas: Pessoa[], s: Sorte, quantas: number): void {
  const comuns = s.embaralhar(pessoas.filter((p) => p.chegada === 'nova' && p.cpf !== null && !p.faz.desiste_no_meio && p.erra.cpf === null && p.rh.decisao === 'aprovar'))
  for (let i = 0; i < quantas && comuns.length >= 2; i++) {
    const [um, outro] = [comuns.pop()!, comuns.pop()!]
    // The victim is the one with the smaller number, who arrives first.
    const [dona, errada] = um.numero < outro.numero ? [um, outro] : [outro, um]
    errada.faz.usa_cpf_de = dona.conta
    errada.cpf = dona.cpf
    errada.rh = { decisao: 'perguntar', equipe: errada.rh.equipe, os_dois_juntos: false }
  }
}
