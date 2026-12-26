/**
 * An invented CPF whose check digits are right, because the system refuses a
 * wrong one. All start with 900. An invented number may still be somebody's:
 * bastidores/Preparo.php refuses to start if it is on file.
 */
export function cpfInventado(semente: number, numero: number): string {
  const digitos = `900${String(semente % 1000).padStart(3, '0')}${String(numero % 1000).padStart(3, '0')}`.split('').map(Number)
  for (const peso of [10, 11]) {
    const resto = digitos.reduce((soma, d, i) => soma + d * (peso - i), 0) % 11
    digitos.push(resto < 2 ? 0 : 11 - resto)
  }
  return digitos.join('')
}

/** The same, with the last digit wrong: somebody typed it badly. */
export function cpfErrado(cpf: string): string {
  return cpf.slice(0, 10) + ((Number(cpf[10]) + 1) % 10)
}
