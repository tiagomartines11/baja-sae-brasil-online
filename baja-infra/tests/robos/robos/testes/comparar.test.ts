/** Would the robots notice if a person's page gave away what HR decided about teams? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { aVista, compararPaginas, type Vista } from '../comparar.ts'
import { Diario } from '../diario.ts'
import { inventarPlano, type Pessoa } from '../pessoas.ts'

const vista = (conta: string, resultado: string, label: string): Vista => ({ conta, resultado, grupo: 'aprovado', inscricoes: [], pagina: { registration: { label } } })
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

// The page of three robots with the same registration. One of them reads that the CPF is missing.
const [um, dois, tres] = inventarPlano(1, 20).pessoas.map((p, i): Pessoa => ({ ...p, chegada: 'nova', faz: { ...p.faz, desiste_no_meio: false }, rh: { ...p.rh, equipe: i === 0 ? 'restrito' : 'sem_impedimento' } }))
const comPerfil = (p: Pessoa, problems: Record<string, string>) => aVista(p, [{ state: 'falta_informacao', sent_at: true }, [], [{ code: 'identity', problems }]])

test('who was asked for their CPF again reads one thing more, and that says nothing about teams', () => {
  const pedida = { ...dois!, rh: { ...dois!.rh, pede_cpf: true } }
  const r = regra([comPerfil(um!, {}), comPerfil(pedida, { cpf: 'missing' }), comPerfil(tres!, {})])
  assert.equal(r.falhas.length, 0)
  assert.equal(r.vezes, 2, 'the other two are still compared')
})

test('but whoever reads it without having been asked is noticed', () => {
  const r = regra([comPerfil(um!, {}), comPerfil(dois!, { cpf: 'missing' })])
  assert.deepEqual(r.falhas.map((f) => f.robo), [dois!.conta])
})
