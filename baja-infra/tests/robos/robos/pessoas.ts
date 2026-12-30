/**
 * Invents the people of a run: who they are and everything they will decide.
 * It talks to no server, so the whole season can be read, and repeated,
 * before anything happens.
 */
import { cpfInventado } from './cpf.ts'
import { CPF_ERRADO, EMAIL_ERRADO, TELEFONE_ERRADO, type ErroCpf, type ErroEmail, type ErroTelefone } from './errados.ts'
import { VINCULOS, type Resultado, type Vinculo } from './equipes.ts'
import { FOTO_ERRADA, type ErroFoto } from './foto.ts'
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
/** The robots' two events, open at the same time: the first is for everybody, the second only for who has not graduated. */
export type Evento = 'primeiro' | 'segundo'
export type ErroFormacao = 'formação sem escola' | 'ensino médio, que não se escolhe mais'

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
  /**
   * What an old spreadsheet had about their education; empty: nothing. The
   * page only asks if it is still the same, or also for the school, when it
   * is not there.
   */
  formacoes_no_cadastro: Formacao[]
  /** Which of the two events they sign up for, in this order. */
  eventos: Evento[]
  historico: Historico
  /** What is on record is of an event of the regional: its HR sees this person. Only on the test stack. */
  na_regional: boolean
  dias: Dias
  /** texto: null is "não"; trocou: they had said "sim" before it. */
  equipe: { tipo: Vinculo; texto: string | null; trocou: boolean }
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
    /** After sending everything, says "não" about teams instead of "sim". */
    vira_nao: boolean
    /** Graduated, and tries the event that is only for who has not. */
    tenta_o_outro_evento: boolean
    /** Takes one of the names that the page suggests for the course and the school; the others write their own. */
    usa_sugestao: boolean
  }
  /** What they type wrong the first time, before getting it right. */
  erra: {
    cpf: ErroCpf | null
    telefone: ErroTelefone | null
    email: ErroEmail | null
    foto: ErroFoto | null
    formacao: ErroFormacao | null
    /** Presses "enviar" before sending the photo, or before the tick on the rules. */
    sem_foto: boolean
    sem_regras: boolean
  }
  /** equipe: null when HR has nothing to decide ("não"), or leaves it. tira_foto: HR removes the photo, and asks for another. */
  rh: { decisao: Decisao; equipe: Resultado | null; os_dois_juntos: boolean; tira_foto: boolean; /** The activities HR kept them away from, by name: rh.ts writes them. */ longe_de: string[]; /** The CPF was another person's, HR checked it with them, and this one has not written their own yet. */ pede_cpf: boolean }
}

export interface Plano {
  semente: number
  pessoas: Pessoa[]
  /** The accounts of the HR robots. */
  rh: string[]
  /** One more of HR, who may also read sensitive answers. Only on the test stack: see robos.sh. */
  leitor: string | null
  /** The caterer: only the list of how many people cannot eat what, and only of the robots' event. See cozinha.ts. */
  cozinha: string | null
  /** HR of a regional. Only on the test stack: see regional.ts. */
  regional: { conta: string; programa: string } | null
  /** Never signs up. In a whole season HR includes them in the last days: see inclusao.ts. */
  incluida: Pessoa | null
}

const NOMES = ['Abel', "D'Ávila", 'Ana-Lia', 'Bia', 'Caio', 'Dora', 'Enzo', 'Flora', 'Guto', 'Helena', 'Ivo', 'Joana', 'Kauã', 'Lia', 'Mário', 'Nina', 'Otto', 'Paula', 'Quirino', 'Rute', 'Saulo', 'Tainá', 'Ugo', 'Vera', 'Wilson', 'Xênia', 'Yara', 'Zeca']
const RH = ['robo-901', 'robo-902']
const LEITOR = 'robo-903'
const COZINHA = 'robo-904'
const REGIONAL = { conta: 'robo-905', programa: 'BAJA_SU' }
const INCLUIDA = 950

/**
 * @param quantos from 20 (one of each kind) to 900
 * @param naPilha on the test stack: a few create their own forum account, one more of HR may read sensitive answers, and another is of a regional. The rest of the plan is the same either way
 */
export function inventarPlano(semente: number, quantos: number, naPilha = false): Plano {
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
  /** Never went to a university. */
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
      ...estudos(n, formadas!.has(i), semFaculdade.has(i), !espera(chegada) && !semFormacao.has(i)),
      eventos: ['primeiro'],
      historico: (espera(chegada) ? dosNovos : dosAntigos).pop()!,
      na_regional: false,
      dias: dias[i]!,
      equipe: { tipo, texto: VINCULOS[tipo].textos.length === 0 ? null : eu.um(VINCULOS[tipo].textos), trocou: false },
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
        vira_nao: false,
        tenta_o_outro_evento: false,
        usa_sugestao: eu.numero() < 0.4,
      },
      erra: { cpf: null, telefone: null, email: null, foto: null, formacao: null, sem_foto: false, sem_regras: false },
      rh: { decisao: decisoes[i]!, equipe: decisoes[i] === 'deixar' || VINCULOS[tipo].decisoes.length === 0 ? null : eu.um(VINCULOS[tipo].decisoes), os_dois_juntos: false, tira_foto: false, longe_de: [], pede_cpf: false },
    }
  })
  digitarErrado(pessoas, new Sorte(semente, 'erros'))
  escolherEventos(pessoas, new Sorte(semente, 'eventos'))
  mudarDeIdeia(pessoas, new Sorte(semente, 'mudanças'))
  usarCpfAlheio(pessoas, s, Math.max(1, Math.round(quantos * 0.02)))
  // The two of HR press at the same moment, about somebody who waits for them.
  const disputadas = s.embaralhar(pessoas.filter((p) => p.chegada === 'nova' && p.rh.decisao === 'aprovar'))
  for (const p of disputadas.slice(0, Math.max(1, Math.round(quantos * 0.03)))) p.rh.os_dois_juntos = true
  // Of somebody in no other trouble, so that they come back only for this.
  const semProblema = pessoas.filter((p) => p.chegada === 'nova' && p.rh.decisao === 'aprovar' && !p.faz.desiste_no_meio)
  for (const p of s.embaralhar(semProblema).slice(0, Math.max(1, Math.round(quantos * 0.03)))) p.rh.tira_foto = true
  if (naPilha) {
    // Two newcomers, and one whose address is on file: connected only because the forum confirmed it.
    const quem = [...pessoas.filter((p) => p.chegada === 'nova').slice(0, 2), pessoas.find((p) => p.chegada === 'mesmo_email')!]
    for (const p of quem) p.cria_conta = true
    // Every other one, so that there is always somebody the regional does not reach. First those with an answer for its HR to evaluate.
    const deixaAvaliar = (p: Pessoa): number => Number(p.rh.equipe !== null && p.rh.equipe !== 'restrito' && !p.faz.vira_nao && !p.faz.desiste_no_meio)
    pessoas.filter((p) => p.historico === 'registrado').sort((a, b) => deixaAvaliar(b) - deixaAvaliar(a)).forEach((p, i) => { p.na_regional = i % 2 === 0 })
  }
  return { semente, pessoas, rh: RH, leitor: naPilha ? LEITOR : null, cozinha: COZINHA, regional: naPilha ? REGIONAL : null, incluida: quemNuncaVeio(semente) }
}

/** Does everything right, and quietly. HR types their other address, so that only the link can tell whose account it is. */
function quemNuncaVeio(semente: number): Pessoa {
  const conta = `robo-${INCLUIDA}`
  return {
    numero: INCLUIDA,
    conta,
    email: `${conta}@robos.invalid`,
    email_no_cadastro: `${conta}-antigo@robos.invalid`,
    nome: nomeDeRobo('Zilda', INCLUIDA),
    telefone: `11 90000-0${INCLUIDA}`,
    telefone_no_cadastro: null,
    cpf: cpfInventado(semente, INCLUIDA),
    chegada: 'convidada',
    cria_conta: false,
    formada: true,
    ...estudos(INCLUIDA, true, false, false),
    eventos: [],
    historico: 'nunca',
    na_regional: false,
    dias: 'todos',
    equipe: { tipo: 'nao', texto: null, trocou: false },
    faz: { rascunho_e_volta: false, aperta_duas_vezes: false, corrige: false, duas_abas: false, desiste_no_meio: false, cancela: false, usa_cpf_de: null, sessao_cai: false, bisbilhota: false, vira_nao: false, tenta_o_outro_evento: false, usa_sugestao: false },
    erra: { cpf: null, telefone: null, email: null, foto: null, formacao: null, sem_foto: false, sem_regras: false },
    rh: { decisao: 'deixar', equipe: null, os_dois_juntos: false, tira_foto: false, longe_de: [], pede_cpf: false },
  }
}

/**
 * Graduates of several years, some of them studying again; students; and
 * people who never went to a university.
 *
 * @param noCadastro whether an old spreadsheet had it too
 */
function estudos(n: number, formada: boolean, semFaculdade: boolean, noCadastro: boolean): Pick<Pessoa, 'formacoes' | 'formacoes_no_cadastro'> {
  const [curso, escola, este] = ['Engenharia de Robôs', 'Universidade Inventada', new Date().getFullYear()]
  const formacoes: Formacao[] = []
  if (formada) {
    formacoes.push({ level: 'graduacao', course: curso, school: escola, finished: true, year: 2010 + (n % 15) })
    if (n % 5 === 0) formacoes.push({ level: 'mestrado', course: null, school: escola, finished: false, year: este + 1 })
  } else if (!semFaculdade) {
    formacoes.push({ level: 'graduacao', course: curso, school: escola, finished: false, year: este + 1 + (n % 4) })
  } else {
    // "Ensino médio" can no longer be chosen, but who has it on file keeps it, without a school.
    formacoes.push(noCadastro
      ? { level: 'medio', course: null, school: null, finished: true, year: 2005 + (n % 15) }
      : { level: 'tecnico', course: 'Robótica Inventada', school: 'Escola Técnica Inventada', finished: true, year: 2005 + (n % 15) })
  }
  // The old spreadsheet did not ask for the school, and in half of them it is not there.
  const semEscola = (f: Formacao, i: number): Formacao => (i === 0 && n % 2 === 0 ? { ...f, school: null } : f)
  return { formacoes, formacoes_no_cadastro: noCadastro ? formacoes.map(semEscola) : [] }
}

/** Who has not graduated may go to both events, and some do. */
function escolherEventos(pessoas: Pessoa[], s: Sorte): void {
  const estudantes = pessoas.filter((p) => !p.formada)
  const escolhas = s.repartir<'um' | 'outro' | 'os_dois'>(estudantes.length, { um: 30, outro: 25, os_dois: 45 })
  estudantes.forEach((p, i) => { p.eventos = { um: ['primeiro'], outro: ['segundo'], os_dois: ['primeiro', 'segundo'] }[escolhas[i]!] as Evento[] })
  // At least one of these leaves one of the two events: the other must stay as it is.
  const vaiAosDois = estudantes.find((p) => p.eventos.length === 2 && !p.faz.desiste_no_meio)
  if (vaiAosDois !== undefined) vaiAosDois.faz.cancela = true
  const formadas = s.embaralhar(pessoas.filter((p) => p.formada && !p.faz.desiste_no_meio))
  for (const p of formadas.slice(0, Math.max(1, Math.round(formadas.length * 0.1)))) p.faz.tenta_o_outro_evento = true
}

/** "Sim" about teams, and later "não": this one HR has to look at, because of what was said before. */
function mudarDeIdeia(pessoas: Pessoa[], s: Sorte): void {
  const quem = s.embaralhar(pessoas.filter((p) => p.equipe.texto !== null && !p.faz.desiste_no_meio && p.rh.equipe !== null))
  for (const p of quem.slice(0, Math.max(1, Math.round(quem.length * 0.1)))) {
    p.faz.vira_nao = true
    p.rh.equipe = 'sem_impedimento'
  }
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
  escolher(pessoas, 0.1, FOTO_ERRADA, (p, tipo) => { p.erra.foto = tipo })
  // The only ones who write about their education, instead of finding it there.
  escolher(pessoas.filter((p) => p.formacoes_no_cadastro.length === 0), 0.12, { 'formação sem escola': 0, 'ensino médio, que não se escolhe mais': 0 } satisfies Record<ErroFormacao, 0>, (p, tipo) => { p.erra.formacao = tipo })
  // Only who sends a registration is stopped without a photo.
  const mandam = pessoas.filter((p) => p.chegada === 'nova' || p.chegada === 'repetida')
  for (const p of s.embaralhar(mandam).slice(0, Math.max(1, Math.round(mandam.length * 0.15)))) p.erra.sem_foto = true
  for (const p of s.embaralhar(pessoas).slice(0, Math.max(2, Math.round(pessoas.length * 0.15)))) p.erra.sem_regras = true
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
    errada.rh = { ...errada.rh, decisao: 'perguntar' }
  }
}
