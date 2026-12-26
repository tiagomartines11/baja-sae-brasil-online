/** Are the invented people always the same, are they all robots, and is every kind of person there? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { cpfErrado, cpfInventado } from '../cpf.ts'
import { inventarPlano } from '../pessoas.ts'

/** The rule of the check digits, written another way, to check the one that makes them. */
function cpfVale(cpf: string): boolean {
  const d = cpf.split('').map(Number)
  const confere = (ate: number): boolean => ((d.slice(0, ate).reduce((s, n, i) => s + n * (ate + 1 - i), 0) * 10) % 11) % 10 === d[ate]
  return d.length === 11 && confere(9) && confere(10)
}

test('the same seed invents the same people, and another seed invents others', () => {
  assert.deepEqual(inventarPlano(7, 300), inventarPlano(7, 300))
  assert.notDeepEqual(inventarPlano(7, 300), inventarPlano(8, 300))
})

test('nobody could be taken for a real person', () => {
  const { pessoas, rh } = inventarPlano(1, 300)
  for (const p of pessoas) {
    assert.match(p.conta, /^robo-\d{3}$/)
    assert.match(p.email, /^robo-\d{3}@robos\.invalid$/)
    assert.match(p.email_no_cadastro ?? p.email, /@robos\.invalid$/)
    assert.match(p.nome, /^Robô \S+ \d{3}$/)
  }
  assert.equal(new Set(pessoas.map((p) => p.nome)).size, 300, 'no two have the same name')
  assert.ok(rh.every((conta) => !pessoas.some((p) => p.conta === conta)), 'HR and volunteers are different robots')
})

test('even the smallest run has everybody we want to see', () => {
  for (const semente of [1, 2, 3, 4, 5]) {
    const { pessoas } = inventarPlano(semente, 20)
    assert.equal(pessoas.length, 20)
    assert.equal(new Set(pessoas.map((p) => p.chegada)).size, 5, 'the five ways to arrive')
    assert.equal(new Set(pessoas.map((p) => p.dias)).size, 4)
    assert.equal(new Set(pessoas.map((p) => p.equipe.tipo)).size, 8, 'the eight ways to answer about teams')
    assert.equal(new Set(pessoas.map((p) => p.rh.decisao)).size, 4)
    assert.ok(pessoas.some((p) => p.faz.usa_cpf_de !== null), "somebody uses another's CPF")
  }
})

test('with 300, the shares are the ones agreed', () => {
  const { pessoas } = inventarPlano(1, 300)
  const quantas = (qual: (p: (typeof pessoas)[number]) => boolean): number => pessoas.filter(qual).length
  assert.equal(quantas((p) => p.chegada === 'nova'), 150)
  assert.equal(quantas((p) => p.chegada === 'mesmo_email'), 75)
  assert.equal(quantas((p) => p.formada), 180)
  assert.equal(quantas((p) => p.faz.aperta_duas_vezes), 60)
  for (const r of ['sem_impedimento', 'restrito', 'nao_elegivel']) assert.ok(quantas((p) => p.rh.equipe === r) >= 5, `HR uses "${r}"`)
})

test('CPFs have the right check digits, except the one typed wrong', () => {
  const cpfs = Array.from({ length: 900 }, (_, n) => cpfInventado(42, n + 1))
  assert.ok(cpfs.every(cpfVale))
  assert.equal(new Set(cpfs).size, 900)
  assert.ok(!cpfVale(cpfErrado(cpfs[0]!)))
})

test('refuses a number of robots it cannot name', () => {
  for (const quantos of [0, 19, 901, 20.5, Number.NaN]) assert.throws(() => inventarPlano(1, quantos))
})
