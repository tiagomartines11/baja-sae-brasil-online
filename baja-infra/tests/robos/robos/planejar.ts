/** Prints the people of a run, as JSON: node planejar.ts <semente> <quantos> [na-pilha] [sem-rh] */
import { inventarPlano } from './pessoas.ts'

const [semente, quantos, ...como] = process.argv.slice(2)
const plano = inventarPlano(Number(semente), Number(quantos), como.includes('na-pilha'))
console.log(JSON.stringify(como.includes('sem-rh') ? { ...plano, rh: [], leitor: null, cozinha: null, regional: null, incluida: null } : plano))
