/**
 * Names of robots: "Robô Bia Zero Um Dois" is robo-012.
 *
 * The number is there so that no real person has the same name (the system
 * would show the two to HR as a possible duplicate), and so that a name that
 * reaches the wrong person says whose it is. It is in words because the
 * profile, rightly, does not take a name with digits.
 */
const PALAVRAS = ['Zero', 'Um', 'Dois', 'Três', 'Quatro', 'Cinco', 'Seis', 'Sete', 'Oito', 'Nove']
const UMA = PALAVRAS.join('|')
const NOME = new RegExp(`Robô [\\p{L}'’-]+ ((?:${UMA}) (?:${UMA}) (?:${UMA}))(?!\\p{L})`, 'gu')

export function nomeDeRobo(primeiro: string, numero: number): string {
  return `Robô ${primeiro} ${[...String(numero).padStart(3, '0')].map((d) => PALAVRAS[Number(d)]).join(' ')}`
}

/** The numbers of every robot named in a text, by name or by account: ["012", "017"]. */
export function robosCitados(texto: string): string[] {
  const contas = [...texto.matchAll(/robo-(\d{3})/g)].map((m) => m[1]!)
  const nomes = [...texto.matchAll(NOME)].map((m) => m[1]!.split(' ').map((p) => PALAVRAS.indexOf(p)).join(''))
  return [...contas, ...nomes]
}
