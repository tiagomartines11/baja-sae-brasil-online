/**
 * CPFs, phones and e-mails as people really type them: wrong in the usual
 * ways, or right but each in their own way.
 *
 * EVEN A WRONG ONE MUST BE NOBODY'S. So no e-mail here has a domain that
 * could exist ("gmial.com" does), and no phone is one that could ring. The
 * usual e-mail typos are for the shared list of BAJAAPP-135, which sends
 * nothing to anybody.
 */

/** Kind of mistake, in the words of the report => how to spoil a right one. */
type Erros = Record<string, (certo: string) => string>

export const CPF_ERRADO = {
  'falta um número': (cpf) => cpf.slice(0, 10),
  'sobra um número': (cpf) => `${cpf}0`,
  'último número trocado': (cpf) => cpf.slice(0, 10) + ((Number(cpf[10]) + 1) % 10),
  'todos os números iguais': () => '111.111.111-11',
  'letra O no lugar do zero': (cpf) => cpf.replace('0', 'O'),
} satisfies Erros

export const TELEFONE_ERRADO = {
  'sem DDD': (telefone) => telefone.slice(3),
  'DDD que não existe': (telefone) => `20 ${telefone.slice(3)}`,
  'falta um número': (telefone) => telefone.slice(0, -1),
  'sem o 9 na frente': (telefone) => telefone.replace(' 9', ' '),
  'não é um telefone': () => 'não tenho',
} satisfies Erros

export const EMAIL_ERRADO = {
  'sem arroba': (email) => email.replace('@', ''),
  'duas arrobas': (email) => email.replace('@', '@@'),
  'vírgula no lugar do ponto': (email) => email.replace('.invalid', ',invalid'),
  'parou na arroba': (email) => email.slice(0, email.indexOf('@') + 1),
} satisfies Erros

export type ErroCpf = keyof typeof CPF_ERRADO
export type ErroTelefone = keyof typeof TELEFONE_ERRADO
export type ErroEmail = keyof typeof EMAIL_ERRADO

/** All of these are right, and the system must take them. `jeito` is any number: the robot's own. */
export function cpfDoSeuJeito(cpf: string, jeito: number): string {
  const partes = [cpf.slice(0, 3), cpf.slice(3, 6), cpf.slice(6, 9), cpf.slice(9)]
  const jeitos = [cpf, `${partes[0]}.${partes[1]}.${partes[2]}-${partes[3]}`, partes.join(' '), ` ${cpf} `]
  return jeitos[jeito % jeitos.length]!
}

/** The system takes the spaces out by itself, as a phone's keyboard often puts one there. */
export function emailDoSeuJeito(email: string, jeito: number): string {
  const jeitos = [email, ` ${email} `, email.replace('@', ' @')]
  return jeitos[jeito % jeitos.length]!
}

/** @param telefone as in Pessoa: "11 90000-0012" */
export function telefoneDoSeuJeito(telefone: string, jeito: number): string {
  const [ddd, numero] = telefone.split(' ') as [string, string]
  const jeitos = [telefone, `(${ddd}) ${numero}`, `+55 ${telefone}`, `0${ddd} ${numero}`, telefone.replace(/\D/g, '')]
  return jeitos[jeito % jeitos.length]!
}
