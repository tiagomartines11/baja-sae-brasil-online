/** Are the invented people always the same, are they all robots, and is every kind of person there? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { cpfInventado } from '../cpf.ts'
import { CPF_ERRADO, EMAIL_ERRADO, TELEFONE_ERRADO, cpfDoSeuJeito, emailDoSeuJeito, telefoneDoSeuJeito } from '../errados.ts'
import { robosCitados } from '../nome.ts'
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
    assert.match(p.nome, /^Robô \S+ \S+ \S+ \S+$/)
    assert.doesNotMatch(p.nome, /\d/, 'the profile does not take a name with digits')
    assert.deepEqual(robosCitados(p.nome), [p.conta.slice(-3)], 'the name says whose it is')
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
    const novas = pessoas.filter((p) => p.chegada === 'nova' || p.chegada === 'repetida')
    assert.equal(new Set(novas.map((p) => p.rh.decisao)).size, 4, 'HR approves, asks, refuses and leaves somebody who waits')
    assert.ok(pessoas.some((p) => p.rh.os_dois_juntos), 'the two of HR decide about somebody at once')
    for (const campo of ['cpf', 'telefone', 'email'] as const) assert.ok(pessoas.some((p) => p.erra[campo] !== null), `somebody types a wrong ${campo}`)
    assert.ok(pessoas.some((p) => p.telefone_no_cadastro !== null), 'somebody has a wrong phone on file')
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

test('with 20, the profile already meets everybody it must know how to treat', () => {
  for (const semente of [1, 2, 3, 4, 5]) {
    const { pessoas } = inventarPlano(semente, 20)
    assert.deepEqual(new Set(pessoas.map((p) => p.historico)), new Set(['registrado', 'nunca', 'da_lista', 'escrito']))
    assert.ok(pessoas.some((p) => p.formacao_no_cadastro), 'somebody only says "Continua igual"')
    assert.ok(pessoas.some((p) => p.formacoes.length === 2), 'a graduate who studies again')
    assert.ok(pessoas.some((p) => p.formacoes[0]!.level === 'medio'), 'somebody who never went to a university')
  }
})

test('CPFs have the right check digits', () => {
  const cpfs = Array.from({ length: 900 }, (_, n) => cpfInventado(42, n + 1))
  assert.ok(cpfs.every(cpfVale))
  assert.equal(new Set(cpfs).size, 900)
})

test('with 300, every kind of mistake is made by somebody', () => {
  const { pessoas } = inventarPlano(1, 300)
  assert.deepEqual(new Set(pessoas.map((p) => p.erra.cpf)), new Set([null, ...Object.keys(CPF_ERRADO)]))
  assert.deepEqual(new Set(pessoas.map((p) => p.erra.telefone)), new Set([null, ...Object.keys(TELEFONE_ERRADO)]))
  assert.deepEqual(new Set(pessoas.map((p) => p.erra.email)), new Set([null, ...Object.keys(EMAIL_ERRADO)]))
  assert.ok(pessoas.every((p) => p.erra.cpf === null || p.cpf !== null), 'a foreigner without a CPF does not type one')
})

// A "wrong" CPF that happens to be right would make the robots accuse the
// system of taking a wrong one.
test('a wrong CPF is always wrong, and a wrong phone never has the 11 or 13 digits of a right one with a real area code', () => {
  for (let n = 1; n <= 900; n++) {
    for (const [tipo, estragar] of Object.entries(CPF_ERRADO)) {
      const errado = estragar(cpfInventado(42, n)).replace(/[.\s-]/g, '')
      assert.ok(!cpfVale(errado) || /^(\d)\1+$/.test(errado), `${tipo}: ${n}`)
    }
  }
  for (const [tipo, estragar] of Object.entries(TELEFONE_ERRADO)) assert.doesNotMatch(estragar('11 90000-0012').replace(/\D/g, ''), /^(55)?119\d{8}$/, tipo)
})

// Even spoiled, an address must not become one that could exist: somebody
// real could receive the e-mail.
test('no wrong e-mail could reach anybody', () => {
  for (const estragar of Object.values(EMAIL_ERRADO)) {
    const errado = estragar('robo-012-antigo@robos.invalid')
    assert.ok(errado.endsWith('invalid') || errado.endsWith('@'), errado)
    assert.doesNotMatch(errado, /^[^@\s]+@[^@\s,]+\.[a-z]+$/, 'it is not a complete address')
  }
})

test('the same CPF, phone or e-mail, written in several ways, is still the same', () => {
  const [cpf, telefone] = [cpfInventado(1, 12), '11 90000-0012']
  for (let jeito = 0; jeito < 5; jeito++) {
    assert.equal(cpfDoSeuJeito(cpf, jeito).replace(/\D/g, ''), cpf)
    assert.equal(emailDoSeuJeito('robo-012@robos.invalid', jeito).replaceAll(' ', ''), 'robo-012@robos.invalid')
    assert.match(telefoneDoSeuJeito(telefone, jeito).replace(/\D/g, ''), /^(55|0)?11900000012$/)
  }
})

test('a few create their own forum account when asked, and nothing else changes', () => {
  const [sem, com] = [inventarPlano(3, 20), inventarPlano(3, 20, true)]
  assert.equal(com.pessoas.filter((p) => p.cria_conta).length, 3)
  assert.deepEqual(com.pessoas.map((p) => ({ ...p, cria_conta: false })), sem.pessoas)
})

test('refuses a number of robots it cannot name', () => {
  for (const quantos of [0, 19, 901, 20.5, Number.NaN]) assert.throws(() => inventarPlano(1, quantos))
})
