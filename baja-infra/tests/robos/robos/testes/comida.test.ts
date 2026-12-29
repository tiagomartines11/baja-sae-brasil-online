/**
 * The caterer's list. Do the robots count right, and do they notice a wrong
 * number?
 *
 * The event of these tests has two days, "sex" and "sab". The form asks what
 * they cannot eat, and "Outra" opens "Qual?", to be answered in their own words.
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { errosDaLista, lerComida, listaCerta, raraDe, type Prato } from '../comida.ts'
import { preencher, type Formulario, type Pergunta, type Respostas } from '../formulario.ts'
import { inventarPlano } from '../pessoas.ts'
import { Sorte } from '../sorte.ts'

const nada = { required: false, show_if: null, min: null, max: null, options: null, first_day: null, last_day: null, sensitive: true, is_cpf: false }
const dieta: Pergunta = { ...nada, code: 'dieta', type: 'varias', text: 'O que você não come?', options: [['carne', 'Vegetariana'], ['leite', 'Sem lactose'], ['trigo', 'Sem glúten'], ['outra', 'Outra']].map(([code, label]) => ({ code: code!, label: label! })) }
const qual: Pergunta = { ...nada, code: 'qual', type: 'texto_curto', text: 'Qual?', required: true, show_if: { pergunta: 'dieta', um_de: ['outra'] } }
const form: Formulario = { version_id: 1, sections: [{ show_if: null, questions: [dieta, qual] }] }

/** What somebody answered, as the page sends it. */
const disse = (marcou: string[] | null, texto?: string): Respostas => ({
  ...(marcou === null ? {} : { dieta: { valor: marcou, consentimento: true } }),
  ...(texto === undefined ? {} : { qual: { valor: texto, consentimento: true } }),
})
const soNaInscricao = (r: Respostas): Prato => ({ inscricao: lerComida(form, r), item: {} })
const dias = ['sex', 'sab']
const naLista = (nome: string, conta: string, lista: ReturnType<typeof listaCerta>): string => {
  const c = lista.restrictions.find((r) => r.name === nome)?.count
  return `${conta}: ${c?.people ?? 0} ${c?.days ?? ''} ${c?.no_day ?? ''}`
}

test('counts each restriction on the days that each person works, also when it is one person', () => {
  const pratos = new Map([['ana', soNaInscricao(disse(['carne']))], ['bia', soNaInscricao(disse(['carne', 'leite']))], ['caio', soNaInscricao(disse(['carne']))]])
  const l = listaCerta(dias, [{ conta: 'ana', dias: new Set(dias) }, { conta: 'bia', dias: new Set(['sab']) }, { conta: 'caio', dias: new Set() }], pratos, new Map())
  assert.deepEqual(l.everybody, { people: 3, days: [1, 2], no_day: 1 })
  assert.equal(naLista('vegetariana', 'three people', l), 'three people: 3 1,2 1')
  assert.equal(naLista('sem lactose', 'only Bia, on Saturday', l), 'only Bia, on Saturday: 1 0,1 0')
})

test('what they say after the result counts, and not what they had said when signing up', () => {
  const mudou: Prato = { inscricao: lerComida(form, disse(['carne', 'outra'], 'nozes')), item: lerComida(form, disse(['leite'])) }
  const l = listaCerta(dias, [{ conta: 'ana', dias: new Set(dias) }], new Map([['ana', mudou]]), new Map())
  assert.deepEqual(l.restrictions.map((r) => r.name), ['sem lactose'])
  assert.deepEqual([l.unnamed.people, l.unconfirmed], [0, 0], 'the nuts of before are gone')
})

test('a blank when signing up says nothing; after the result it says "nothing"', () => {
  const quem = [{ conta: 'ana', dias: new Set(dias) }]
  const calada = listaCerta(dias, quem, new Map([['ana', soNaInscricao(disse(null))]]), new Map())
  const comeDeTudo = listaCerta(dias, quem, new Map([['ana', { inscricao: {}, item: lerComida(form, disse(null)) }]]), new Map())
  const incluida = listaCerta(dias, quem, new Map(), new Map())
  assert.deepEqual([calada.silent.people, comeDeTudo.silent.people, incluida.silent.people], [1, 0, 1], 'who never signed up was never asked')
})

test('their own words wait for a name, and then count under it', () => {
  const quem = ['ana', 'bia'].map((conta) => ({ conta, dias: new Set(dias) }))
  const pratos = new Map(quem.map(({ conta }) => [conta, soNaInscricao(disse(['outra'], 'nozes'))]))
  const antes = listaCerta(dias, quem, pratos, new Map())
  assert.deepEqual([antes.unnamed.people, antes.untold.people, antes.restrictions.length, antes.unconfirmed], [2, 0, 0, 2], '"Outra" by itself is never a line of the list')
  const depois = listaCerta(dias, quem, pratos, new Map([['ana qual', ['Amendoim', 'Nozes']], ['bia qual', ['amendoim']]]))
  assert.equal(naLista('amendoim', 'the same thing, written in two ways', depois), 'the same thing, written in two ways: 2 2,2 0')
  assert.deepEqual([depois.unnamed.people, depois.restrictions.length], [0, 2])
})

test('notices one wrong number, one line that is missing, and one too many', () => {
  const certa = listaCerta(dias, [{ conta: 'ana', dias: new Set(['sab']) }], new Map([['ana', soNaInscricao(disse(['trigo']))]]), new Map())
  assert.deepEqual(errosDaLista({ ...certa, restrictions: [{ name: 'Sem glúten', count: certa.restrictions[0]!.count }] }, certa), [], 'capitals make no difference')
  const comConta = (people: number, days: number[]): typeof certa => ({ ...certa, restrictions: [{ name: 'Sem glúten', count: { people, days, no_day: 0 } }] })
  assert.deepEqual(errosDaLista(comConta(1, [1, 0]), certa), ['"sem glúten": 1 (por dia: 1, 0; sem dia: 0), e devia ser 1 (por dia: 0, 1; sem dia: 0)'], 'the right number, on the wrong day')
  assert.match(errosDaLista({ ...certa, restrictions: [] }, certa)[0]!, /não está lá, e devia ser 1/)
  assert.equal(errosDaLista({ ...certa, restrictions: [...certa.restrictions, { name: 'Outra', count: certa.everybody }] }, certa).length, 1)
  assert.match(errosDaLista({ ...certa, restrictions: [...certa.restrictions, ...certa.restrictions] }, certa).join(), /duas linhas/)
  assert.match(errosDaLista({ ...certa, unconfirmed: 0 }, certa).join(), /sem confirmar: 0, e devia ser 1/)
})

/** So that there is always a number 1 on the list: nobody ticks "Sem glúten" by chance, and one person ticks only that. */
test('one restriction is left for one person only', () => {
  assert.equal(raraDe(form, dieta), 'trigo', 'the last one that says by itself what it is')
  const robos = inventarPlano(1, 100).pessoas
  const marcaram = (soDela: boolean): Set<string> => new Set(robos.flatMap((p) => ((preencher(form, {}, p, new Sorte(1, p.conta), soDela).dieta as { valor: string[] } | undefined)?.valor ?? [])))
  assert.deepEqual([...marcaram(false)].sort(), ['carne', 'leite', 'outra'])
  assert.deepEqual([...marcaram(true)], ['trigo'])
})
