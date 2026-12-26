/** Does the robot know what the profile should ask of it, and notice when the profile shows something else? */
import assert from 'node:assert/strict'
import { test } from 'node:test'
import { robosCitados } from '../nome.ts'
import { cpfEstaEscondido, diferentesNoPerfil, oQueFalta, type Cartao } from '../perfil.ts'
import { inventarPlano, type Pessoa } from '../pessoas.ts'

const [alguem] = inventarPlano(1, 20).pessoas
const nova: Pessoa = { ...alguem!, chegada: 'nova', historico: 'nunca', telefone: '11 90000-0012', cpf: '90000100101' }
const antiga: Pessoa = { ...nova, chegada: 'mesmo_email', historico: 'registrado', telefone_no_cadastro: null, formacao_no_cadastro: true }

test('a newcomer is asked for everything, and for the history only when signing up', () => {
  assert.deepEqual(oQueFalta(nova, false), ['contact.phone: missing', 'education.items: missing', 'identity.cpf: missing', 'teams.text: missing'])
  assert.ok(oQueFalta(nova, true).includes('history.facts: missing'))
})

test('who is on file is not asked again for what we have', () => {
  assert.deepEqual(oQueFalta(antiga, true), ['education.items: confirm', 'identity.cpf: missing', 'teams.text: missing'])
  assert.ok(oQueFalta({ ...antiga, telefone_no_cadastro: '9111-11' }, true).includes('contact.phone: wrong'))
})

const perfil = (mais: Record<string, unknown> = {}): Cartao[] =>
  Object.entries({ contact: { phone: '+5511900000012' }, identity: { name: nova.nome, has_no_cpf: false }, education: { items: nova.formacoes }, teams: { text: nova.equipe.texto.trim() }, ...mais }).map(([code, data]) => ({ code, version: 'x', fields: {}, problems: {}, data: data as Record<string, unknown> }))

test('a phone typed in any way comes back in one format, and another number is noticed', () => {
  assert.deepEqual(diferentesNoPerfil(nova, perfil()), [])
  assert.deepEqual(diferentesNoPerfil(nova, perfil({ contact: { phone: '+5511900000013' } })), ['contact.phone'])
  assert.deepEqual(diferentesNoPerfil(nova, perfil({ education: { items: [] } })), ['education.items'])
})

test('a CPF shows only its end, always in the same way', () => {
  assert.ok(cpfEstaEscondido('•••.•••.••1-01', '90000100101'))
  for (const errado of ['900.001.001-01', '•••.•••.•••-••', '•••.•••.••2-01', null]) assert.ok(!cpfEstaEscondido(errado, '90000100101'), String(errado))
  assert.ok(cpfEstaEscondido(null, null))
})

test("finds another robot's name or account in the middle of a page", () => {
  assert.deepEqual(robosCitados(`{"a":"Robô D'Ávila Zero Um Dois","b":"robo-017-antigo@robos.invalid"}`), ['017', '012'])
  assert.deepEqual(robosCitados('Teste com robôs (não se inscreva), Robô Um'), [])
})
