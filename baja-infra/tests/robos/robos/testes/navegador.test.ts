/** Does the robot's browser behave like one, and does it stay inside our site? */
import assert from 'node:assert/strict'
import http from 'node:http'
import type { AddressInfo } from 'node:net'
import { test } from 'node:test'
import { Navegador } from '../navegador.ts'

/** A tiny site that answers with the headers it received. */
async function comSite(testar: (n: Navegador) => Promise<void>): Promise<void> {
  const site = http.createServer((pedido, resposta) => {
    if (pedido.url === '/entra') resposta.setHeader('Set-Cookie', ['sid=1; Domain=.baja.local; Secure; HttpOnly', 'so_forum=2', 'ladrao=3; Domain=outro.local'])
    if (pedido.url === '/sai') resposta.setHeader('Set-Cookie', 'sid=x; Domain=baja.local; Expires=Thu, 01 Jan 1970 00:00:00 GMT')
    resposta.end(JSON.stringify(pedido.headers))
  })
  await new Promise<void>((pronto) => site.listen(0, '127.0.0.1', pronto))
  const n = new Navegador({ alvo: `http://127.0.0.1:${(site.address() as AddressInfo).port}`, dominio: 'baja.local', esquema: 'http' }, '192.0.2.7')
  try {
    await testar(n)
  } finally {
    n.fechar()
    site.close()
  }
}

test('gives each site its own cookies, and forgets the ones that ended', async () => {
  await comSite(async (n) => {
    const cookie = async (url: string): Promise<string | undefined> => JSON.parse((await n.pedir('GET', url)).corpo).cookie
    await n.pedir('GET', 'http://forum.baja.local/entra')
    assert.equal(await cookie('http://forum.baja.local/'), 'sid=1; so_forum=2')
    assert.equal(await cookie('http://app.baja.local/'), 'sid=1', "the forum's own cookie stays in the forum")
    await n.pedir('GET', 'http://forum.baja.local/sai')
    assert.equal(await cookie('http://app.baja.local/'), undefined)
  })
})

test('says which site it wants and which address it has, as Caddy would', async () => {
  await comSite(async (n) => {
    const recebido = JSON.parse((await n.pedir('POST', 'http://app.baja.local/x', 'ação')).corpo)
    assert.equal(recebido.host, 'app.baja.local')
    assert.equal(recebido['cf-connecting-ip'], '192.0.2.7')
    assert.equal(recebido['content-length'], '6', 'counted in bytes, not letters')
  })
})

test('refuses to leave our site', async () => {
  await comSite(async (n) => {
    for (const fora of ['https://bajasaebrasil.net/', 'http://exemplo.invalid/', 'http://baja.local.exemplo.invalid/', 'http://xbaja.local/']) {
      await assert.rejects(n.pedir('GET', fora), /sair do nosso site/)
    }
  })
})
