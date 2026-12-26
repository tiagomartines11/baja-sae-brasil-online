/**
 * Invents the people of a run: who they are and everything they will decide.
 * It talks to no server, so the whole season can be read, and repeated,
 * before anything happens.
 */
import { cpfInventado } from './cpf.ts'
import { VINCULOS, type Resultado, type Vinculo } from './equipes.ts'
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

export interface Pessoa {
  numero: number
  conta: string
  email: string
  /** The address on file, when it is not the one of the account. */
  email_no_cadastro: string | null
  nome: string
  telefone: string
  cpf: string | null
  chegada: Chegada
  formada: boolean
  dias: Dias
  equipe: { tipo: Vinculo; texto: string }
  faz: {
    rascunho_e_volta: boolean
    aperta_duas_vezes: boolean
    corrige: boolean
    duas_abas: boolean
    desiste_no_meio: boolean
    cancela: boolean
    erra_cpf: boolean
    usa_cpf_de: string | null
    sessao_cai: boolean
    bisbilhota: boolean
  }
  rh: { decisao: Decisao; equipe: Resultado | null; os_dois_juntos: boolean }
}

export interface Plano {
  semente: number
  pessoas: Pessoa[]
  /** The accounts of the HR robots. */
  rh: string[]
}

// Every name starts with "Robô" and ends with the robot's number, so that no real person has the same one
// (the system would show the two to HR as a possible duplicate), and so that anybody sees that it is a robot.
const NOMES = ['Abel', 'Bia', 'Caio', 'Dora', 'Enzo', 'Flora', 'Guto', 'Helena', 'Ivo', 'Joana', 'Kauã', 'Lia', 'Mário', 'Nina', 'Otto', 'Paula', 'Quirino', 'Rute', 'Saulo', 'Tainá', 'Ugo', 'Vera', 'Wilson', 'Xênia', 'Yara', 'Zeca']
const RH = ['robo-901', 'robo-902']

/** @param quantos from 20 (one of each kind) to 900 */
export function inventarPlano(semente: number, quantos: number): Plano {
  if (!Number.isInteger(semente) || semente < 0 || !Number.isInteger(quantos) || quantos < 20 || quantos > 900) {
    throw new Error('A semente é um número inteiro, e o número de robôs vai de 20 a 900.')
  }
  const s = new Sorte(semente, 'pessoas')
  const chegadas = s.repartir<Chegada>(quantos, { nova: 50, mesmo_email: 25, pede_link: 10, convidada: 10, repetida: 5 })
  const dias = s.repartir<Dias>(quantos, { todos: 45, alguns: 35, poucas_horas: 15, nenhum: 5 })
  const pesos = Object.fromEntries(Object.entries(VINCULOS).map(([tipo, v]) => [tipo, v.peso])) as Record<Vinculo, number>
  const vinculos = s.repartir<Vinculo>(quantos, pesos)
  const decisoes = s.repartir<Decisao>(quantos, { aprovar: 80, perguntar: 10, recusar: 4, deixar: 6 })
  const parte = (quanto: number): Set<number> => s.alguns(quantos, quanto)
  const [formadas, estrangeiras, voltam, duasVezes, corrigem, duasAbas, desistem, cancelam, erram, sessoes, curiosas, juntos] = [0.6, 0.03, 0.25, 0.2, 0.15, 0.08, 0.08, 0.06, 0.08, 0.05, 0.1, 0.05].map(parte) as Set<number>[]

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
      nome: `Robô ${eu.um(NOMES)} ${String(n).padStart(3, '0')}`,
      telefone: `11 90000-0${String(n).padStart(3, '0')}`,
      cpf,
      chegada,
      formada: formadas!.has(i),
      dias: dias[i]!,
      equipe: { tipo, texto: eu.um(VINCULOS[tipo].textos) },
      faz: {
        rascunho_e_volta: voltam!.has(i),
        aperta_duas_vezes: duasVezes!.has(i),
        corrige: corrigem!.has(i),
        duas_abas: duasAbas!.has(i),
        desiste_no_meio: desistem!.has(i),
        cancela: cancelam!.has(i),
        erra_cpf: erram!.has(i) && cpf !== null,
        usa_cpf_de: null,
        sessao_cai: sessoes!.has(i),
        bisbilhota: curiosas!.has(i),
      },
      rh: { decisao: decisoes[i]!, equipe: decisoes[i] === 'deixar' ? null : eu.um(VINCULOS[tipo].decisoes), os_dois_juntos: juntos!.has(i) && decisoes[i] === 'aprovar' },
    }
  })
  usarCpfAlheio(pessoas, s, Math.max(1, Math.round(quantos * 0.02)))
  return { semente, pessoas, rh: RH }
}

/**
 * Somebody types the CPF of another robot, who has already sent theirs. Both
 * people must be ordinary in everything else: here we want to see one thing.
 */
function usarCpfAlheio(pessoas: Pessoa[], s: Sorte, quantas: number): void {
  const comuns = s.embaralhar(pessoas.filter((p) => p.chegada === 'nova' && p.cpf !== null && !p.faz.desiste_no_meio && !p.faz.erra_cpf && p.rh.decisao === 'aprovar'))
  for (let i = 0; i < quantas && comuns.length >= 2; i++) {
    const [um, outro] = [comuns.pop()!, comuns.pop()!]
    // The victim is the one with the smaller number, who arrives first.
    const [dona, errada] = um.numero < outro.numero ? [um, outro] : [outro, um]
    errada.faz.usa_cpf_de = dona.conta
    errada.cpf = dona.cpf
    errada.rh = { decisao: 'perguntar', equipe: errada.rh.equipe, os_dois_juntos: false }
  }
}
