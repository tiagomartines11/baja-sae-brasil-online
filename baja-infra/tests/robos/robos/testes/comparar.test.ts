/** Would the robots notice if a person's page gave away what HR decided about teams? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { compararPaginas, type Vista } from '../comparar.ts'
import { Diario } from '../diario.ts'

const vista = (conta: string, resultado: string, label: string): Vista => ({ conta, resultado, grupo: 'aprovado', pagina: { registration: { label } }, inscricoes: [] })
const regra = (vistas: Vista[]) => {
  const d = new Diario()
  compararPaginas(vistas, d)
  return d.resultado(vistas.length).regras.find((r) => r.codigo === 'resultado_escondido')!
}

test('a page that says something else to who may not take part is noticed, and where', () => {
  const r = regra([vista('robo-001', 'sem_impedimento', 'Aprovado'), vista('robo-002', 'nao_elegivel', 'Aprovado, com pendência')])
  assert.deepEqual(r.falhas.map((f) => f.robo), ['robo-002'])
  assert.match(r.falhas[0]!.detalhe, /página\.registration\.label/)
  assert.doesNotMatch(r.falhas[0]!.detalhe, /pendência/, 'the text itself is not repeated')
})

test('equal pages are fine, and a group with only one kind of decision proves nothing', () => {
  assert.equal(regra([vista('robo-001', 'restrito', 'Aprovado'), vista('robo-002', 'sem_impedimento', 'Aprovado')]).falhas.length, 0)
  assert.equal(regra([vista('robo-001', 'restrito', 'Aprovado'), vista('robo-002', 'restrito', 'Aprovado')]).vezes, 0)
})
