/** Is what HR asks for possible, and does it leave somebody waiting? A demand that everybody fits would test nothing. */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { diferentes, limite, umDia, type Opcoes } from '../necessidade.ts'

const opcoes: Opcoes = {
  days: ['2027-01-02', '2027-01-03'],
  activities: [1, 2, 3].map((id) => ({ id, name: `Atividade ${id}`, parent: null, level: 1, may_use: true })),
  ranks: [{ id: 7, name: 'Assessor' }, { id: 8, name: 'Juiz' }],
  credentials: [{ id: 9, name: 'Motorista' }],
}

test('there are fewer places than people, and at least four', () => {
  assert.equal(limite(300), 100)
  assert.equal(limite(8), 4)
})

test('a day asks for fewer people than the limit, and for at least one in each line', () => {
  const linhas = umDia(opcoes, limite(300))
  assert.ok(linhas.reduce((soma, l) => soma + l.people, 0) < 100)
  assert.ok(linhas.every((l) => l.people > 0 && l.day === '2027-01-02'))
  assert.deepEqual(linhas.map((l) => l.rank), [8, null, null], 'only the first wants experience')
})

test('there is a line at night, which nobody can do, and one that asks for a credential, when there is any', () => {
  assert.ok(diferentes(opcoes).some((l) => l.hours?.from === '22:00'))
  assert.ok(diferentes(opcoes).some((l) => l.credential === 9))
  assert.ok(diferentes({ ...opcoes, credentials: [] }).every((l) => l.credential === null))
})

test('an event with one activity and one day works too', () => {
  const um: Opcoes = { ...opcoes, days: ['2027-01-02'], activities: opcoes.activities.slice(0, 1) }
  assert.deepEqual(diferentes(um)[0]!.activities, [1], 'the same activity is not written twice')
  assert.equal(umDia(um, 5).length, 1)
})
