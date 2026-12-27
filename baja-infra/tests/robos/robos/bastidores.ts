/**
 * Asks for what a robot cannot do through the site, from the program that
 * runs beside the database (bastidores/robos.php selecao).
 *
 * robos.sh joins the two: a line this program prints is a request there, and
 * the answer comes back as a line of its input.
 */
import { createInterface } from 'node:readline'

const linhas = createInterface({ input: process.stdin })[Symbol.asyncIterator]()

/** The next line of the input; the first one is what the run is about. */
export async function lerLinha<T>(): Promise<T> {
  const { value, done } = await linhas.next()
  if (done) throw new Error('os bastidores pararam de responder')
  return JSON.parse(value as string) as T
}

export async function pedirAosBastidores<T>(pedido: Record<string, unknown>): Promise<T> {
  console.log(JSON.stringify(pedido))
  return lerLinha<T>()
}
