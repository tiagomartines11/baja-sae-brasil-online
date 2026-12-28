/** Do the robots answer what is asked, and only what is on the screen? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { diasEntre, outrosDias, preencher, vale, type Formulario, type Pergunta } from '../formulario.ts'
import { inventarPlano } from '../pessoas.ts'
import { Sorte } from '../sorte.ts'

const pergunta = (code: string, type: string, mais: Partial<Pergunta> = {}): Pergunta => ({
  code, type, text: code, required: true, show_if: null, min: null, max: null, options: null, first_day: null, last_day: null, sensitive: false, is_cpf: false, ...mais,
})
const formulario = (...questions: Pergunta[]): Formulario => ({ version_id: 1, sections: [{ show_if: null, questions }] })
const opcoes = ['a', 'b', 'c'].map((code) => ({ code, label: code }))
const [robo] = inventarPlano(1, 20).pessoas
const sorte = (): Sorte => new Sorte(1, 'teste')

test('answers what it knows about itself, wherever HR put the question', () => {
  const r = preencher(formulario(pergunta('x1', 'texto_curto'), pergunta('x2', 'texto_longo')), { x1: 'pessoa.nome', x2: 'relacao_equipes' }, { ...robo!, equipe: { tipo: 'outra', texto: 'Já ajudei.', trocou: false } }, sorte())
  assert.deepEqual(r, { x1: robo!.nome, x2: 'Já ajudei.' })
})

test('does not answer a question that is not on the screen', () => {
  const f = formulario(pergunta('tem', 'sim_nao'), pergunta('qual', 'texto_curto', { show_if: { pergunta: 'tem', igual: true } }))
  const semCpf = { ...robo!, cpf: null }
  assert.deepEqual(preencher(f, { tem: 'pessoa.tem_cpf', qual: 'pessoa.cpf' }, semCpf, sorte()), { tem: false })
  assert.deepEqual(preencher(f, { tem: 'pessoa.tem_cpf', qual: 'pessoa.cpf' }, { ...robo!, cpf: '90000000000' }, sorte()), { tem: true, qual: '900.000.000-00' })
})

test('asks for consent before a sensitive answer', () => {
  const r = preencher(formulario(pergunta('dieta', 'escolha', { options: opcoes, sensitive: true })), {}, robo!, sorte())
  assert.equal((r.dieta as { consentimento: boolean }).consentimento, true)
})

test('"Which one?" also comes after a sensitive answer, and says whose it is', () => {
  const f = formulario(pergunta('dieta', 'varias', { options: [{ code: 'outra', label: '' }], sensitive: true }), pergunta('qual', 'texto_curto', { sensitive: true, show_if: { pergunta: 'dieta', um_de: ['outra'] } }))
  assert.deepEqual(preencher(f, {}, robo!, sorte()).qual, { valor: 'comida do robo-001', consentimento: true })
})

test('knows every type of question there is', () => {
  const tipos = ['texto_curto', 'texto_longo', 'escolha', 'varias', 'ordem', 'sim_nao', 'numero', 'data', 'dias', 'disponibilidade', 'aceite']
  const f = formulario(...tipos.map((t) => pergunta(t, t, { options: opcoes, first_day: '2027-03-18', last_day: '2027-03-21' })))
  assert.deepEqual(Object.keys(preencher(f, {}, robo!, sorte())), tipos)
  assert.throws(() => preencher(formulario(pergunta('novo', 'desenho')), {}, robo!, sorte()), /não conhecem/)
})

test('who has no free day only takes part from home', () => {
  const f = formulario(pergunta('rodadas', 'varias', { options: [{ code: 'presencial', label: '' }, { code: 'relatorios', label: '' }] }))
  assert.deepEqual(preencher(f, { rodadas: 'rodadas' }, { ...robo!, dias: 'nenhum' }, sorte()), { rodadas: ['relatorios'] })
})

test('conditions mean what they mean on the page', () => {
  const r = { n: 3, lista: ['a', 'b'], sim: true }
  assert.ok(vale({ pergunta: 'n', maior_que: 2 }, r) && !vale({ pergunta: 'n', menor_que: 3 }, r))
  assert.ok(vale({ pergunta: 'lista', um_de: ['b', 'z'] }, r) && !vale({ pergunta: 'lista', um_de: ['z'] }, r))
  assert.ok(vale({ pergunta: 'nada', respondida: false }, r) && !vale({ pergunta: 'nada', igual: true }, r))
  assert.ok(vale({ todas: [{ pergunta: 'sim', igual: true }, { qualquer: [{ pergunta: 'n', igual: 9 }, { pergunta: 'n', igual: 3 }] }] }, r))
})

test('the answers for an event on other days differ only in the days', () => {
  const f = formulario(pergunta('quando', 'disponibilidade'), pergunta('nascimento', 'data'))
  const dadas = { quando: { periodos: [{ inicio: '2027-02-27 08:00', fim: '2027-02-27 18:00' }] }, nascimento: '2000-01-01' }
  assert.deepEqual(outrosDias(f, dadas, 2), { quando: { periodos: [{ inicio: '2027-03-01 08:00', fim: '2027-03-01 18:00' }] }, nascimento: '2000-01-01' })
})

test('the days between two dates include both', () => {
  assert.deepEqual(diasEntre('2027-02-27', '2027-03-01'), ['2027-02-27', '2027-02-28', '2027-03-01'])
})
