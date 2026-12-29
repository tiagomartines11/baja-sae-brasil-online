/** The mailbox. A robot may only open its own, because Mailpit on staging may hold messages of other tests. */
import assert from 'node:assert/strict'
import { createServer } from 'node:http'
import type { AddressInfo } from 'node:net'
import { after, test } from 'node:test'
import { Correio } from '../correio.ts'

/** A Mailpit with one message, for robo-001. */
const pedidos: string[] = []
const mailpit = createServer((pedido, resposta) => {
  pedidos.push(decodeURIComponent(pedido.url!))
  const busca = pedidos.at(-1)!.includes('search')
  const corpo = busca ? { messages: pedidos.at(-1)!.includes('robo-001@') ? [{ ID: 'abc' }] : [] } : { Subject: 'Suas atividades', Text: 'Leve sapato fechado.' }
  resposta.end(JSON.stringify(corpo))
}).listen(0)
after(() => mailpit.close())
const correio = (): Correio => new Correio(`http://127.0.0.1:${(mailpit.address() as AddressInfo).port}`)

test('reads the subject and the text of every message of one robot', async () => {
  assert.deepEqual(await correio().textos('robo-001@robos.invalid'), ['Suas atividades\nLeve sapato fechado.'])
  assert.deepEqual(await correio().textos('robo-002@robos.invalid'), [])
})

test('says whether a text arrived, and does not wait for ever', async () => {
  assert.equal(await correio().esperarTexto('robo-001@robos.invalid', 'sapato fechado', 1), true)
  assert.equal(await correio().esperarTexto('robo-001@robos.invalid', 'outra coisa', 0.1), false)
})

test("refuses to open anybody else's mailbox, without even asking for it", async () => {
  const antes = pedidos.length
  await assert.rejects(correio().textos('pessoa@exemplo.invalid'), /caixa de outra pessoa/)
  assert.equal(pedidos.length, antes)
})
