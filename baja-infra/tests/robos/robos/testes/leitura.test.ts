/**
 * Would the robots notice if a result got out too early, or if somebody read
 * the wrong one?
 *
 * Each test invents what two people read on their pages, and what HR's list
 * says about them, and looks at who the robots complain about.
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import type { Inscricao, Parte } from '../cadastro.ts'
import type { Vista } from '../comparar.ts'
import { Diario, type Regra } from '../diario.ts'
import { lemOResultado, nadaMudou } from '../leitura.ts'

const onde = { evento: 'teste-robos', parte: 'Competição' }
/** What HR knows. The two people read it only after it is out. */
const dentro = new Map([['robo-001', 'selecionado'], ['robo-002', 'lista_de_espera']])

/** Somebody's page, which says this about the competition. */
const vista = (conta: string, state: string, mais: Partial<Parte> = {}): Vista => {
  const parte: Parte = { code: 'presencial', name: 'Competição', state, label: state, explanation: null, confirm: null, to_do: [], activities: null, ...mais }
  const inscricoes: Inscricao[] = [{ event: { code: 'teste-robos' }, state: 'sent', parts: [parte] }]
  return { conta, resultado: 'sem decisão', grupo: 'todos', inscricoes, pagina: inscricoes }
}
/** Who breaks this rule. */
const culpados = (regra: Regra, fazer: (d: Diario) => void): string[] => {
  const d = new Diario()
  fazer(d)
  return [...new Set(d.resultado(0).regras.find((r) => r.codigo === regra)!.falhas.map((f) => f.robo))]
}
const antes = (...vistas: Vista[]): string[] => culpados('selecao_escondida', (d) => nadaMudou(vistas, dentro, onde, d))
const depois = (...vistas: Vista[]): string[] => culpados('resultado_certo', (d) => lemOResultado(vistas, dentro, onde, d))

test('before it is out, everybody reads "inscrito", and that is right', () => {
  assert.deepEqual(antes(vista('robo-001', 'inscrito'), vista('robo-002', 'inscrito')), [])
})

test('before it is out, a page that says the result is noticed', () => {
  assert.ok(antes(vista('robo-001', 'selecionado'), vista('robo-002', 'inscrito')).includes('robo-001'))
})

test('so is a button to confirm a place, which tells just as much', () => {
  assert.ok(antes(vista('robo-001', 'inscrito', { confirm: { deadline: null, is_late: false } }), vista('robo-002', 'inscrito')).includes('robo-001'))
})

test('so is one word that differs, when everything else is right', () => {
  assert.deepEqual(antes(vista('robo-001', 'inscrito', { label: 'Inscrito' }), vista('robo-002', 'inscrito', { label: 'Inscrito.' })), ['robo-002'])
})

test('after it is out, each one reads their own', () => {
  assert.deepEqual(depois(vista('robo-001', 'selecionado'), vista('robo-002', 'lista_de_espera')), [])
})

test('after it is out, a wrong result and a missing one are noticed', () => {
  assert.deepEqual(depois(vista('robo-001', 'lista_de_espera'), { ...vista('robo-002', ''), inscricoes: [] }), ['robo-001', 'robo-002'])
})

test('only who is not eligible reads why', () => {
  assert.deepEqual(depois(vista('robo-001', 'selecionado', { explanation: 'x' })), ['robo-001'])
})

test('the other event of the robots may have a part with the same name, and is not looked at', () => {
  const outro = vista('robo-001', 'inscrito')
  outro.inscricoes[0]!.event.code = 'teste-robos-2'
  assert.deepEqual(culpados('selecao_escondida', (d) => nadaMudou([outro], dentro, onde, d)), [])
  assert.deepEqual(depois(outro), ['robo-001'], 'and there is no result for them where it should be')
})
