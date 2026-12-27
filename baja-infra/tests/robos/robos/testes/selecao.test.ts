/** Would the robots notice if a result got out too early, or if somebody read the wrong one? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import type { Vista } from '../comparar.ts'
import { Diario, Parou, type Regra } from '../diario.ts'
import { inventarPlano } from '../pessoas.ts'
import { lemOResultado, nadaMudou, selecionar, type Passo } from '../selecao.ts'

/** Somebody's page, which says this about the competition. */
const vista = (conta: string, state: string, label = state): Vista => {
  const inscricoes = [{ state: 'sent', parts: [{ code: 'presencial', state, label }] }]
  return { conta, resultado: 'sem decisão', grupo: 'todos', inscricoes, pagina: inscricoes }
}
const falhas = (regra: Regra, fazer: (d: Diario) => void): string[] => {
  const d = new Diario()
  fazer(d)
  return d.resultado(0).regras.find((r) => r.codigo === regra)!.falhas.map((f) => f.robo)
}
const dentro = { 'robo-001': 'selecionado', 'robo-002': 'lista_de_espera' }

test('before it is out, a page that says the result is noticed', () => {
  assert.deepEqual(falhas('selecao_escondida', (d) => nadaMudou([vista('robo-001', 'inscrito'), vista('robo-002', 'inscrito')], dentro, 'presencial', d)), [])
  assert.ok(falhas('selecao_escondida', (d) => nadaMudou([vista('robo-001', 'selecionado'), vista('robo-002', 'inscrito')], dentro, 'presencial', d)).includes('robo-001'))
})

test('so is one word that differs, when the state is the right one', () => {
  const f = falhas('selecao_escondida', (d) => nadaMudou([vista('robo-001', 'inscrito', 'Inscrito'), vista('robo-002', 'inscrito', 'Inscrito.')], dentro, 'presencial', d))
  assert.deepEqual(f, ['robo-002'])
})

test('after it is out, a wrong result and a missing one are noticed', () => {
  assert.deepEqual(falhas('resultado_certo', (d) => lemOResultado([vista('robo-001', 'selecionado'), vista('robo-002', 'lista_de_espera')], dentro, 'presencial', d)), [])
  assert.deepEqual(falhas('resultado_certo', (d) => lemOResultado([vista('robo-001', 'lista_de_espera'), { ...vista('robo-002', ''), inscricoes: [] }], dentro, 'presencial', d)), ['robo-001', 'robo-002'])
})

test('somebody selected leaves, and who was called in their place looks again', async () => {
  const { pessoas } = inventarPlano(1, 20)
  const [sai, entra] = [pessoas[0]!.conta, pessoas[1]!.conta]
  const agora: Record<string, string> = {}
  const passo = (estados: Record<string, string>): Passo => ({ checagens: [{ regra: 'previa_certa', robo: '(RH)', passo: 'RH: x', certo: true, detalhe: '' }], feitos: { chamados: 2 }, tempos: [], parte: 'presencial', estados: { ...estados } })
  const saíram: string[] = []
  const olharam: number[] = []
  const diario = new Diario()
  await selecionar({
    diario, semente: 1, pessoas, contar: () => {},
    rh: async (qual) => {
      if (qual === 'publicar') Object.assign(agora, { [sai]: 'selecionado', [entra]: 'lista_de_espera' })
      if (qual === 'chamar') agora[entra] = 'selecionado'
      return passo(qual === 'escolher' ? { [sai]: 'selecionado', [entra]: 'lista_de_espera' } : agora)
    },
    olhar: async (quem) => {
      olharam.push(quem.length)
      return quem.map((p) => vista(p.conta, agora[p.conta] ?? 'inscrito'))
    },
    desistir: async (quem) => {
      for (const p of quem) {
        saíram.push(p.conta)
        agora[p.conta] = 'desistiu'
      }
    },
  })
  const r = diario.resultado(20)
  assert.deepEqual(saíram, [sai])
  assert.deepEqual(olharam, [20, 20, 2], 'the last time, only the two whose state changed')
  assert.deepEqual(r.regras.flatMap((x) => x.falhas), [])
  assert.equal(r.feitos.chamados, 6)
})

test('when a step fails on the other side, the report says which one and where, and the robots stop there', async () => {
  const diario = new Diario()
  const nada = async (): Promise<never> => assert.fail('nothing else may happen')
  const parou = selecionar({ diario, semente: 1, pessoas: [], contar: () => {}, rh: async () => ({ erro: 'recusado (estado) em Selecoes.php:1' }), olhar: nada, desistir: nada })
  await assert.rejects(parou, Parou)
  assert.deepEqual(diario.resultado(0).surpresas, [{ robo: '(RH)', passo: 'seleção: escolher', detalhe: 'recusado (estado) em Selecoes.php:1' }])
})
