/** Prints the people of a run, as JSON: node planejar.ts <semente> <quantos> [pelo-forum | sem-rh] */
import { inventarPlano } from './pessoas.ts'

const [semente, quantos] = process.argv.slice(2).map(Number)
const plano = inventarPlano(semente!, quantos!, process.argv[4] === 'pelo-forum')
console.log(JSON.stringify(process.argv[4] === 'sem-rh' ? { ...plano, rh: [] } : plano))
