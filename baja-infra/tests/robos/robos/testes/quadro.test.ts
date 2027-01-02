/**
 * HR's board of who works where. Do the robots read it well?
 *
 * The board of these tests has two days and three people: 1 and 2 work on the
 * first day, each on a line of their own, and 3 only on the second.
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { alguemComLugar, alguemDoLider, dupla, emDoisDias, emDoisLugares, emVoltaDeAgora, lugarDe, mudaram, parDoLider, souberam, type Aviso, type DoLider, type Lugar, type Quadro } from '../quadro.ts'

const linha = (id: number, day: string, ...pessoas: number[]): Lugar => ({ id, kind: 'asked', day, from: null, to: null, activities: [], is_closed: false, missing: 0, placed: pessoas.map((person) => ({ person, must_move: false })) })
const quadro = (...lines: Lugar[]): Quadro => ({ now: { day: '2027-01-02', time: '10:00' }, days: ['2027-01-02', '2027-01-03'], activities: [], lines, people: [1, 2, 3].map((id) => ({ id, name: `Robô ${id}`, has_confirmed: false, free: [], included: null })) })
const normal = quadro(linha(10, '2027-01-02', 1), linha(11, '2027-01-02', 2), linha(12, '2027-01-03', 3))

test('the same board twice: nobody moved', () => {
  assert.deepEqual(mudaram(normal, structuredClone(normal)), [])
})

test('sees who moved, who left, and who only now has something to do', () => {
  assert.deepEqual(mudaram(normal, quadro(linha(10, '2027-01-02', 2), linha(11, '2027-01-02', 1), linha(12, '2027-01-03', 3))), [1, 2], 'they changed places')
  assert.deepEqual(mudaram(normal, quadro(linha(10, '2027-01-02', 1), linha(11, '2027-01-02', 2), linha(12, '2027-01-03'))), [3], 'the third has nothing to do now')
  assert.deepEqual(mudaram(normal, quadro(linha(10, '2027-01-02', 1), linha(11, '2027-01-02', 2), linha(12, '2027-01-03', 3, 1))), [1], 'the first works on both days now')
})

test('two lines on one day are two places; on two days they are not', () => {
  assert.deepEqual(emDoisLugares(quadro(linha(10, '2027-01-02', 1), linha(11, '2027-01-02', 1))), [1])
  assert.deepEqual(emDoisLugares(quadro(linha(10, '2027-01-02', 1), linha(12, '2027-01-03', 1))), [])
})

test('finds where somebody is on a day', () => {
  assert.equal(lugarDe(normal, 3, '2027-01-03')?.id, 12)
  assert.equal(lugarDe(normal, 3, '2027-01-02'), undefined)
})

test('finds two people to change places: on one day, on two different lines', () => {
  assert.deepEqual(dupla(normal), { dia: '2027-01-02', um: 1, outro: 2, linhas: [10, 11] })
  assert.equal(dupla(quadro(linha(10, '2027-01-02', 1, 2), linha(12, '2027-01-03', 3))), null, 'two on the same line have nothing to change')
})

test('of all the pairs, takes one that people would notice, and any other when there is none', () => {
  const tres = quadro(linha(10, '2027-01-02', 1), linha(11, '2027-01-02', 2), linha(12, '2027-01-02', 3))
  assert.deepEqual(dupla(tres, new Set(), (d) => d.outro === 3), { dia: '2027-01-02', um: 1, outro: 3, linhas: [10, 12] })
  assert.deepEqual(dupla(tres, new Set(), (d) => d.um === 2), { dia: '2027-01-02', um: 2, outro: 3, linhas: [11, 12] })
  assert.deepEqual(dupla(tres, new Set(), () => false), dupla(tres))
  assert.deepEqual(dupla(tres, new Set([1]), () => false), { dia: '2027-01-02', um: 2, outro: 3, linhas: [11, 12] }, 'never one of those who must stay')
})

test('finds somebody to move: better one who was told, or nobody would notice a change that shows too early', () => {
  const quem = (fora: number[], melhor: number[]): [number, number] | null => {
    const achou = alguemComLugar(normal, new Set(fora), new Set(melhor))
    return achou === null ? null : [achou.pessoa, achou.lugar.id]
  }
  assert.deepEqual(quem([], [2]), [2, 11])
  assert.deepEqual(quem([], []), [3, 12], 'nobody was told: anybody, and the first day comes last')
  assert.deepEqual(quem([2], [2]), [3, 12], 'never one of those who must stay where they are')
  assert.equal(quem([1, 2, 3], [2]), null)
})

test('finds somebody who works on two days', () => {
  assert.equal(emDoisDias(normal), null)
  assert.deepEqual(emDoisDias(quadro(linha(10, '2027-01-02', 1, 2), linha(12, '2027-01-03', 2))), { pessoa: 2, linhas: [10, 12] })
})

const aviso = (id: number, told_at: string | null): Aviso => ({ id, name: `Robô ${id}`, situation: 'no_answer', mark: 'x', days: [], cannot_tell: null, told_at, answer: null })

test('sees who was told between two looks at the list: for the first time, or again', () => {
  const antes = [aviso(1, null), aviso(2, '2027-01-02T10:00:00'), aviso(3, '2027-01-02T10:00:00')]
  assert.deepEqual(souberam(antes, antes), [])
  assert.deepEqual(souberam(antes, [aviso(1, '2027-01-02T10:05:00'), aviso(2, '2027-01-02T10:05:00'), antes[2]!]), [1, 2])
  assert.deepEqual(souberam(antes, [aviso(1, null), aviso(2, null)]), [], 'nobody is told by losing their place')
})

test('an hour before and after now, always on the same day', () => {
  assert.deepEqual(emVoltaDeAgora('17:05'), { from: '16:05', to: '18:05' })
  assert.deepEqual(emVoltaDeAgora('00:20'), { from: '00:00', to: '01:20' })
  assert.deepEqual(emVoltaDeAgora('23:15'), { from: '22:15', to: '23:59' })
  assert.equal(emVoltaDeAgora('23:45'), null, 'too close to midnight to be sure')
})

// Somebody leads activities 1 and 2. Their page has two days, and the first one comes last, because its work may have begun.
const em = (linha: Lugar, atividade: number, horas: string | null = null): Lugar => ({ ...linha, from: horas, activities: [{ id: atividade, name: `Atividade ${atividade}` }] })
const doLider = (...pessoas: [string, number, number, number, string?][]): DoLider => ({
  why_not: null,
  activities: [1, 2].map((id) => ({ id, name: `Atividade ${id}`, is_led: true })),
  days: ['2027-01-02', '2027-01-03'].map((day) => ({ day, activities: pessoas.filter((p) => p[0] === day).map(([, id, person, line, why_not]) => ({ id, people: [{ person, line, why_not: why_not ?? null }] })) })),
})

test('who leads moves somebody to the other activity they lead', () => {
  const q = quadro(em(linha(10, '2027-01-02', 1), 1), em(linha(12, '2027-01-03', 3), 2))
  const pagina = doLider(['2027-01-02', 1, 1, 10], ['2027-01-03', 2, 3, 12])
  assert.deepEqual(alguemDoLider(pagina, q, new Set()), { kind: 'move', person: 3, line: 12, to: { kind: 'same_hours', activity: 1 } })
  assert.equal(alguemDoLider(pagina, q, new Set([3]))?.person, 1, 'never one of those who must stay')
  assert.equal(alguemDoLider(doLider(['2027-01-02', 1, 1, 10, 'Quem muda é o RH.']), q, new Set()), null, 'nor one the page says they may not move')
  assert.equal(alguemDoLider(pagina, q, new Set(), (de, para) => String(de) === '1' && para === 2)?.person, 1, 'only from one of these activities to that one')
})

test('who leads swaps two people on the same day, at the same hours, in two activities', () => {
  const pagina = doLider(['2027-01-02', 1, 1, 10], ['2027-01-02', 2, 2, 11], ['2027-01-03', 2, 3, 12])
  const board = (horas: string | null, outra = 2): Quadro => quadro(em(linha(10, '2027-01-02', 1), 1), em(linha(11, '2027-01-02', 2), outra, horas), em(linha(12, '2027-01-03', 3), 2))
  assert.deepEqual(parDoLider(pagina, board(null), new Set()), { kind: 'swap', person: 1, line: 10, other: 2, other_line: 11 })
  assert.equal(parDoLider(pagina, board('14:00'), new Set()), null, 'one of them begins later')
  assert.equal(parDoLider(pagina, board(null, 1), new Set()), null, 'both are in the same activity already')
})
