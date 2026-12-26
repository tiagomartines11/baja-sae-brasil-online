/** Prints the people of a run, as JSON: node planejar.ts <semente> <quantos> */
import { inventarPlano } from './pessoas.ts'

const [semente, quantos] = process.argv.slice(2).map(Number)
console.log(JSON.stringify(inventarPlano(semente!, quantos!)))
