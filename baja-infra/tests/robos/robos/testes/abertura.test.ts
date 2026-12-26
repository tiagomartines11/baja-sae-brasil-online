/** Do people arrive as on a real opening day, and does the robot stop when the site is already down? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { abrir, Freio, horarios } from '../abertura.ts'
import { Diario } from '../diario.ts'

const esperar = (ms: number): Promise<void> => new Promise((pronto) => setTimeout(pronto, ms))

test('everybody arrives in the time asked, and half of them in its first quarter', () => {
  const quando = horarios(1, 300, 10)
  assert.equal(quando.length, 300)
  assert.ok(quando[0]! >= 0 && quando.at(-1)! <= 600_000)
  const cedo = quando.filter((ms) => ms <= 150_000).length
  assert.ok(cedo > 130 && cedo < 170, `${cedo} of 300`)
  assert.deepEqual(quando, horarios(1, 300, 10), 'the same seed, the same times')
})

// The mistake this looks for: robots that take turns would hide a slow site.
test('who arrives does not wait for who is still there', async () => {
  const diario = new Diario()
  await abrir([1, 2, 3, 4], [0, 5, 10, 15], async () => { await esperar(100); return true }, diario, () => {})
  assert.equal(diario.resultado(4).ao_mesmo_tempo, 4)
})

test('when most people cannot get in, nobody else is sent', async () => {
  const diario = new Diario()
  const pessoas = Array.from({ length: 60 }, (_, i) => i)
  const ficaram = await abrir(pessoas, pessoas.map((i) => i * 5), async () => false, diario, () => {})
  assert.ok(ficaram > 30, `${ficaram} never arrived`)
})

test('a few who give up are not a reason to stop', () => {
  const freio = new Freio()
  for (let i = 0; i < 100; i++) freio.terminou(i % 3 !== 0)
  assert.equal(freio.puxado, false)
})
