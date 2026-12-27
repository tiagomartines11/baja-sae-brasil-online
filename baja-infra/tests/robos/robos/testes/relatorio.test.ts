/** Does the report tell the truth, also when the news is bad, and does it keep quiet about people? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { Diario } from '../diario.ts'
import { relatorio, type Tudo } from '../relatorio.ts'

const tudo = (d: Diario, banco: Tudo['banco'] = []): Tudo => ({ semente: 7, modo: 'temporada', lugar: 'pilha de teste', comecou: '02/01/2027 10:00', minutos: 3, robos: d.resultado(20), banco, medidas: null })

test('a rule nobody checked is not shown as one that held', () => {
  const d = new Diario()
  d.conferir('nota_interna', 'robo-001', 'abrir', true, '')
  const [valeram, semTeste] = relatorio(tudo(d)).split('## Regras que ninguém chegou a testar')
  assert.match(valeram!, /não chegou à pessoa \(1\)/)
  assert.match(semTeste!, /erro do sistema \(500\)/)
})

test('a broken rule comes first, with the robot and the step', () => {
  const d = new Diario()
  d.conferir('sem_erro_500', 'robo-004', 'enviar cadastro', false, 'resposta 500')
  const texto = relatorio(tudo(d, [{ frase: 'Cada pessoa tem um só cadastro', vezes: 20, falhas: [{ robo: 'robo-009', passo: 'no fim', detalhe: 'tem 2' }] }]))
  assert.match(texto, /❌ 2 regra\(s\)/)
  assert.match(texto, /enviar cadastro: resposta 500 — robo-004/)
  assert.match(texto, /no fim: tem 2 — robo-009/)
  assert.ok(texto.indexOf('NÃO valeram') < texto.indexOf('## Regras que valeram'))
})

test('many robots with the same trouble are one line', () => {
  const comProblema = (quantos: number): string => {
    const d = new Diario()
    for (let n = 1; n <= quantos; n++) d.surpresa(`robo-${String(n).padStart(3, '0')}`, 'chegar', 'resposta 429 (rate_limited)')
    return relatorio(tudo(d))
  }
  const texto = comProblema(200)
  assert.match(texto, /robo-005 e mais 195/)
  assert.equal(texto.split('\n').length, comProblema(1).split('\n').length, 'as long as with one robot')
})

test('the typical time is the one in the middle, not the average', () => {
  const d = new Diario()
  for (const ms of [100, 100, 100, 100, 9000]) d.tempo('enviar cadastro', ms)
  assert.match(relatorio(tudo(d)), /típico 0,1 s, 19 de cada 20 até 9,0 s, pior 9,0 s \(5 vezes\)/)
})

test('opening day says what got slow, minute by minute, and that the server was not measured', () => {
  const d = new Diario()
  d.abriu()
  d.chegou()
  for (const ms of [100, 100, 3000]) d.tempo('entrar pelo fórum', ms)
  const texto = relatorio({ ...tudo(d), modo: 'abertura' })
  assert.match(texto, /🟡 Ficou lento.*\n- entrar pelo fórum/)
  assert.match(texto, /1º: 1 chegaram, 3 pedidos/)
  assert.match(texto, /o servidor não foi medido/)
  assert.doesNotMatch(relatorio(tudo(d)), /Como o site aguentou/, 'only on opening day')
})

test('a run that has no selection says so in one line, and a season shows each rule nobody tried', () => {
  const regra = { frase: 'Ninguém está em duas linhas no mesmo dia', vezes: 0, falhas: [], da_selecao: true }
  const popular = relatorio({ ...tudo(new Diario(), [regra]), modo: 'popular' })
  assert.match(popular, /As \d+ sobre a seleção, a que o modo "popular" não chega/)
  assert.doesNotMatch(popular, /duas linhas/)
  assert.match(relatorio(tudo(new Diario(), [regra])), /duas linhas/)
})
