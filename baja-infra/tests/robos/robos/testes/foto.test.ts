/** The drawing that stands for a face: is it a real picture, and does it say whose it is? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { inflateSync } from 'node:zlib'
import { fotoDoRobo } from '../foto.ts'

const LADO = 400

/** Reads the marks in the bottom of the drawing as bastidores/FotoDeRobo.php does: ten squares, white is 1. */
function numeroNaFoto(png: Buffer): number {
  const partes: Buffer[] = []
  for (let i = 8; i < png.length; i += 12 + png.readUInt32BE(i)) if (png.toString('latin1', i + 4, i + 8) === 'IDAT') partes.push(png.subarray(i + 8, i + 8 + png.readUInt32BE(i)))
  const linha = inflateSync(Buffer.concat(partes)).subarray(Math.floor(LADO * 0.95) * (LADO * 3 + 1) + 1)
  return Array.from({ length: 10 }, (_, i) => (linha[Math.floor(((i + 0.5) / 10) * LADO) * 3 + 1]! > 127 ? 1 : 0)).reduce<number>((n, bit) => n * 2 + bit, 0)
}

test('is a PNG, and has the number of its robot', async () => {
  for (const numero of [1, 2, 299, 900]) {
    const png = await fotoDoRobo(numero, LADO)
    assert.equal(png.toString('latin1', 1, 4), 'PNG')
    assert.equal(numeroNaFoto(png), numero)
  }
})

test('the same robot always sends the same photo', async () => {
  assert.ok((await fotoDoRobo(12, LADO)).equals(await fotoDoRobo(12, LADO)))
})

test('weighs about as much as the one the page sends, so that opening day is as hard as the real one', async () => {
  const kb = (await fotoDoRobo(7)).length / 1024
  assert.ok(kb > 120 && kb < 400, `${Math.round(kb)} KB`)
})
