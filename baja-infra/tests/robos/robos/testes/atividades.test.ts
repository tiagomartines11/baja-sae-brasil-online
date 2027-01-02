/**
 * "Minhas atividades". Do the robots notice when the page does something wrong?
 *
 * There is no site here. `site()` pretends to be one with a page and one
 * button, and each test says what is wrong with it. The robot writes in the
 * diary, and the test looks at how many times it complained.
 */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { Atividades, avisoCerto, compromisso, mesmosDias, type Dia, type Pagina } from '../atividades.ts'
import type { Cena } from '../cena.ts'
import { Diario, type Regra } from '../diario.ts'
import type { Pessoa } from '../pessoas.ts'
import type { Sessao } from '../sessao.ts'

const dia = (day: string, ...activities: string[]): Dia => ({ day, from: '08:00', to: '18:00', activities, tops: activities.map(() => null), done: [] })
const pagina: Pagina = { number: 1, sent_at: '2027-01-02T10:00:00', message: null, part: { state: 'selecionado' }, days: [{ ...dia('2027-01-02', 'Projeto'), guidance: [] }], changes: [], answer: null, may_answer: true }

/** @param errado what this site does differently from a good one, after an answer */
function site(errado: Partial<Pagina> = {}, { aceitaVelha = false, aceitaSemDia = false } = {}): { atividades: Atividades; queixas: (regra: Regra) => number } {
  let agora = structuredClone(pagina)
  const diario = new Diario()
  const pedir = async (_passo: string, metodo: string, caminho: string, corpo?: { number: number; days?: string[]; comment: string }): Promise<unknown> => {
    if (metodo === 'POST' && corpo !== undefined) {
      if (corpo.number !== agora.number && !aceitaVelha) return { status: 409, dados: {} }
      if (corpo.days?.length === 0 && !aceitaSemDia) return { status: 422, dados: {} }
      const confirma = caminho.includes('/confirm')
      agora = { ...agora, answer: { kind: confirma ? 'confirmed' : 'cannot', days: corpo.days ?? [], comment: corpo.comment }, part: { state: confirma ? 'confirmado' : agora.part.state }, ...errado }
    }
    return { status: 200, dados: structuredClone(agora) }
  }
  const cena = { diario, eventos: { primeiro: 'teste-robos', segundo: 'teste-robos-2' } } as unknown as Cena
  return {
    atividades: new Atividades(cena, { conta: 'robo-001' } as Pessoa, { pedir } as unknown as Sessao, 'presencial'),
    queixas: (regra) => diario.resultado(1).regras.find((r) => r.codigo === regra)!.falhas.length,
  }
}

test('a good page: both answers are kept, and the robot does not complain', async () => {
  const { atividades, queixas } = site()
  assert.deepEqual(await atividades.responder('cannot'), ['2027-01-02'], 'the first of their days')
  assert.deepEqual(await atividades.responder('confirm'), [])
  assert.equal(queixas('resposta_certa'), 0)
})

test('complains when the answer was not kept, or took the work away', async () => {
  for (const errado of [{ answer: null }, { days: [] }, { part: { state: 'selecionado' } }]) {
    const { atividades, queixas } = site(errado)
    await atividades.responder('confirm')
    assert.equal(queixas('resposta_certa'), 1, JSON.stringify(errado))
  }
})

test('complains when "não posso" is taken without saying which day', async () => {
  const { atividades, queixas } = site({}, { aceitaSemDia: true })
  await atividades.responder('cannot')
  assert.equal(queixas('resposta_certa'), 1)
})

/**
 * Who leads moves Ana from Projeto to Segurança, and reads one of three things
 * about her: she was told, "fale com ela", or there is nothing new for her to
 * read. Each is right only with one page of hers.
 */
test('what who leads read about telling somebody is what the page of that person says', () => {
  const le = (number: number, atividade: string): Pagina => ({ ...pagina, number, days: [{ ...dia('2027-01-02', atividade), guidance: [] }] })
  const agora = [dia('2027-01-02', 'Segurança')]
  const [avisada, fale, nada] = [{ told: true, cannot_tell: null }, { told: false, cannot_tell: 'Fale com ela.' }, { told: false, cannot_tell: null }]
  const quais = (antes: Pagina | null, depois: Pagina | null): boolean[] => [avisada, fale, nada].map((p) => avisoCerto(p, antes, depois, agora))

  assert.deepEqual(quais(le(1, 'Projeto'), le(2, 'Segurança')), [true, false, false], 'a new version, with the right activity: she was told')
  assert.deepEqual(quais(le(1, 'Projeto'), le(1, 'Projeto')), [false, true, false], 'her page still says Projeto: silence would be a fault of the site')
  assert.deepEqual(quais(null, null), [false, true, false], 'HR never told her anything: the same')
  // HR had moved her from Segurança to Projeto without telling her, and who leads put her back.
  assert.deepEqual(quais(le(1, 'Segurança'), le(1, 'Segurança')), [false, false, true], 'her page never stopped being right: nothing to send')
  assert.deepEqual(quais(le(1, 'Projeto'), le(2, 'Projeto')), [false, false, false], 'a new version with the old activity is never right')
})

test('complains when somebody confirms what an old page said', async () => {
  const { atividades, queixas } = site({}, { aceitaVelha: true })
  await atividades.responderComPaginaVelha({ ...pagina, number: 0 })
  assert.equal(queixas('pagina_velha'), 1)
})

test('after a move that keeps the answer, the old page is refused and the answer is still there', async () => {
  const { atividades, queixas } = site({ changes: [{ day: '2027-01-02' }] })
  await atividades.responder('confirm')
  const velha = (await atividades.ler())!
  await atividades.responderComPaginaVelha({ ...velha, number: 0 })
  assert.equal(queixas('pagina_velha'), 0)
  await atividades.responderComPaginaVelha({ ...velha, number: 0, answer: null })
  assert.equal(queixas('pagina_velha'), 1, 'an answer that was not there')
})

test('the same days are the same, and any difference is seen: the activity, the hour, and what was already done', () => {
  const um = [dia('2027-01-02', 'Projeto'), dia('2027-01-03', 'Final')]
  assert.ok(mesmosDias(um, structuredClone(um)))
  assert.ok(!mesmosDias(um, um.slice(0, 1)), 'a day is missing')
  assert.ok(!mesmosDias(um, [dia('2027-01-02', 'Final'), um[1]!]))
  assert.ok(!mesmosDias(um, [{ ...um[0]!, from: '09:00' }, um[1]!]))
  assert.ok(!mesmosDias(um, [{ ...um[0]!, tops: ['Segurança'] }, um[1]!]), 'the name of the one at the top')
  assert.ok(!mesmosDias(um, [{ ...um[0]!, done: [{ from: '08:00', to: '09:00', activities: ['Final'], tops: [null] }] }, um[1]!]))
})

/** Tenda 1 and Tenda 2 are both part of Segurança. */
test('an answer is about the day, the hours and the main activity, and not about the tent', () => {
  const tenda = (qual: string, mais: Partial<Dia> = {}): Dia => ({ ...dia('2027-01-02', qual), tops: ['Segurança'], ...mais })
  assert.equal(compromisso([tenda('Tenda 1')]), compromisso([tenda('Tenda 2')]))
  assert.equal(compromisso([tenda('Tenda 1')]), compromisso([dia('2027-01-02', 'Segurança')]))
  for (const outra of [tenda('Tenda 1', { day: '2027-01-03' }), tenda('Tenda 1', { from: '12:00' }), dia('2027-01-02', 'Projeto')]) assert.notEqual(compromisso([tenda('Tenda 1')]), compromisso([outra]))
})
