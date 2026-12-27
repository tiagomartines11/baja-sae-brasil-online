/*
 * Tests for cardDraft.svelte.ts: one card of the profile while it is edited.
 * `session.send` and `session.get` are replaced by stand-ins that answer what
 * each test says. Every name and number is invented.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import { CardDraft } from './cardDraft.svelte.ts';
import { cardRows, toConfirm, type CardOf, type Education } from './cards.ts';

const send = vi.spyOn(session, 'send');
const get = vi.spyOn(session, 'get');
beforeEach(() => {
	send.mockReset();
	get.mockReset();
});

const asked = (is_required = false) => ({ is_required, why: 'Porque sim.' });
const PRIVACY = 7;

function contact(phone: string | null, more: Partial<CardOf<'contact'>> = {}): CardOf<'contact'> {
	return { code: 'contact', version: 'v1', is_empty: phone === null, fields: { phone: asked(true) }, problems: {}, data: { phone, phone_shown: null, emails: [] }, ...more };
}
function identity(data: Partial<CardOf<'identity'>['data']> = {}, more: Partial<CardOf<'identity'>> = {}): CardOf<'identity'> {
	return {
		code: 'identity', version: 'v1', is_empty: false, problems: {},
		fields: { name: asked(true), nickname: asked(), cpf: asked(true) },
		data: { name: 'Ana Teste', nickname: null, cpf: '***.982.247-**', has_no_cpf: false, is_checked: false, ...data }, ...more
	};
}
const COURSE: Education = { level: 'graduacao', course: 'Engenharia', school: 'Escola Exemplo', year: 2020, finished: true };
function education(items: Education[]): CardOf<'education'> {
	return { code: 'education', version: 'v1', is_empty: items.length === 0, fields: { items: asked(true) }, problems: {}, data: { items, is_confirmed: false, levels: [{ code: 'graduacao', label: 'Graduação' }], old_levels: [{ code: 'medio', label: 'Ensino médio' }] } };
}
function teams(has_tie: boolean | null, text: string | null): CardOf<'teams'> {
	return { code: 'teams', version: 'v1', is_empty: has_tie === null && text === null, fields: { text: asked(true) }, problems: {}, data: { has_tie, text, answered_at: null } };
}
const saves = (card: unknown) => send.mockResolvedValue({ card, suggestions: {} });
const sentData = () => send.mock.calls[0][2].data;

describe('what is sent', () => {
	it('is only what changed, with the version that was on the screen', async () => {
		saves(identity({ nickname: 'Aninha' }, { version: 'v2' }));
		const draft = new CardDraft(identity());
		draft.write('nickname', ' Aninha ');
		expect(await draft.save(PRIVACY)).toMatchObject({ version: 'v2' });
		expect(send).toHaveBeenCalledWith('PUT', '/profile/card?card=identity', { version: 'v1', privacy_id: PRIVACY, data: { nickname: 'Aninha' } });
	});

	it('is the phone as it is stored, however it was typed', async () => {
		saves(contact('+5519999999999'));
		const draft = new CardDraft(contact(null));
		draft.write('phone', '(019) 99999-9999');
		await draft.save(PRIVACY);
		expect(sentData()).toEqual({ phone: '+5519999999999' });
	});

	it('is the whole list of courses, even the same one, which means that it is still right', async () => {
		saves(education([COURSE]));
		await new CardDraft(education([COURSE])).save(PRIVACY);
		expect(sentData()).toEqual({ items: [COURSE] });
	});

	it('never has a blank CPF: it would mean nothing, and the one on file stays', async () => {
		const draft = new CardDraft(identity());
		draft.write('cpf', '529.982.247-25');
		draft.write('cpf', '');
		expect(draft.data()).toEqual({});
	});

	it('says that a foreigner has no CPF, and forgets one typed before', () => {
		const draft = new CardDraft(identity({ cpf: null }));
		draft.write('cpf', '529');
		draft.write('has_no_cpf', true);
		expect(draft.checkAll()).toBeNull();
		expect(draft.data()).toEqual({ has_no_cpf: true });
	});
});

describe('what is wrong', () => {
	it('is said when they leave the field, and goes when they type again', () => {
		const draft = new CardDraft(contact(null));
		draft.write('phone', '99999-9999');
		expect(draft.errors).toEqual({});
		draft.leave('phone');
		expect(draft.errors.phone).toContain('Falta o DDD');
		draft.write('phone', '19 99999-9999');
		expect(draft.errors).toEqual({});
	});

	it('does not nag about a blank field before "Salvar"', async () => {
		const draft = new CardDraft(contact(null));
		draft.leave('phone');
		expect(draft.errors).toEqual({});
		expect(await draft.save(PRIVACY)).toBeNull();
		expect(draft.errors).toHaveProperty('phone');
		expect(send).not.toHaveBeenCalled();
	});

	it('on file since before does not stop another field from being saved', async () => {
		const old = { phone: asked(false) };
		const card = contact('19 3333', { fields: old, problems: { phone: 'Confira o telefone.' } });
		const draft = new CardDraft(card);
		expect(draft.read('phone')).toBe('19 3333');
		expect(draft.errors.phone).toBe('Confira o telefone.');
		expect(draft.checkAll()).toBeNull();
	});

	it('on file and required must be corrected', () => {
		const draft = new CardDraft(contact('19 3333', { problems: { phone: 'Confira o telefone.' } }));
		expect(draft.checkAll()).toBe('phone');
	});

	it('is shown next to the field when only the server knows it', async () => {
		send.mockRejectedValue(new ApiError('Confira os campos marcados.', 422, 'invalid_fields', { 'items.0.year': 'Confira o ano.' }));
		const draft = new CardDraft(education([COURSE]));
		expect(await draft.save(PRIVACY)).toBeNull();
		expect(draft.errors).toEqual({ 'items.0.year': 'Confira o ano.' });
	});

	it('is not said yet about what is only missing', () => {
		expect(new CardDraft(contact(null, { problems: { phone: 'Escreva o seu celular.' } })).errors).toEqual({});
	});

	it('is not what a course on file asks to confirm', () => {
		const card = { ...education([COURSE]), problems: { items: 'Confira se a sua formação continua igual.' } };
		expect(new CardDraft(card).errors).toEqual({});
		expect(toConfirm(card)).toContain('continua igual');
		expect(cardRows(card)[0].problem).toBeUndefined();
		// Something in it is wrong: that comes first.
		expect(toConfirm({ ...card, problems: { 'items.0.year': 'Confira o ano.' } })).toBeNull();
	});

	it('asks of a course the level, the school, whether it is finished and the year, and no more', () => {
		const draft = new CardDraft(education([]));
		expect(draft.checkAll()).toBe('items');
		draft.addCourse();
		draft.checkAll();
		expect(Object.keys(draft.errors)).toEqual(['items.0.level', 'items.0.school', 'items.0.finished', 'items.0.year']);
	});

	it('asks for no school in a course with a level that is not offered any more', () => {
		// "Ensino médio" can stay for who has it. We do not ask them for more now.
		const draft = new CardDraft(education([{ ...COURSE, level: 'medio', school: null }]));
		expect(draft.checkAll()).toBeNull();
		draft.write('items.0.level', 'graduacao');
		expect(draft.checkAll()).toBe('items.0.school');
	});

	it('looks at the year together with whether the course is finished', () => {
		const draft = new CardDraft(education([{ ...COURSE, year: 2020, finished: false }]));
		draft.write('items.0.year', '2019');
		draft.leave('items.0.year');
		expect(draft.errors['items.0.year']).toContain('já passou');
	});
});

it('suggests a name with capitals, and changes it only when they accept', () => {
	const draft = new CardDraft(identity());
	draft.write('name', 'ANA TESTE DA SILVA');
	draft.leave('name');
	expect(draft.read('name')).toBe('ANA TESTE DA SILVA');
	draft.acceptSuggestion('name');
	expect(draft.read('name')).toBe('Ana Teste da Silva');
	expect(draft.suggestions).toEqual({});
});

describe('the same card changed on another device', () => {
	const newer = identity({ name: 'Ana Teste Nova', nickname: 'Outra' }, { version: 'v2' });
	async function refused() {
		send.mockRejectedValueOnce(new ApiError('Mudou.', 409, 'out_of_date'));
		get.mockResolvedValueOnce(newer);
		const draft = new CardDraft(identity());
		draft.write('nickname', 'Minha');
		await draft.save(PRIVACY);
		return draft;
	}

	it('keeps what was typed, and shows the newer one', async () => {
		const draft = await refused();
		expect(draft.read('nickname')).toBe('Minha');
		expect(draft.newer).toBe(newer);
	});

	it('keepMine: saves what was typed over the newer one, and nothing else', async () => {
		const draft = await refused();
		draft.keepMine();
		expect(draft.read('name')).toBe('Ana Teste Nova');
		saves(newer);
		send.mockClear();
		await draft.save(PRIVACY);
		expect(send.mock.calls[0][2]).toMatchObject({ version: 'v2', data: { nickname: 'Minha' } });
	});

	it('takeNewer: forgets what was typed', async () => {
		const draft = await refused();
		draft.takeNewer();
		expect(draft.read('nickname')).toBe('Outra');
		expect(draft.changed).toEqual([]);
	});
});

describe('the question about teams', () => {
	it('is answered with "Não" alone: nobody writes "nenhuma" any more', () => {
		const draft = new CardDraft(teams(null, null));
		expect(draft.checkAll()).toBe('has_tie'); // and the page chooses nothing for them
		draft.write('has_tie', false);
		expect(draft.checkAll()).toBeNull();
		expect(draft.data()).toEqual({ has_tie: false });
	});

	it('with "Sim" asks for words, and "Não" after that does not send them', () => {
		const draft = new CardDraft(teams(null, null));
		draft.write('has_tie', true);
		expect(draft.checkAll()).toBe('text');
		draft.write('text', ' Oriento a Equipe Inventada. ');
		expect(draft.checkAll()).toBeNull();
		expect(draft.data()).toEqual({ has_tie: true, text: 'Oriento a Equipe Inventada.' });
		draft.write('has_tie', false);
		expect(draft.data()).toEqual({ has_tie: false });
	});

	it('answered long ago in words only is shown as it is, and "Não" is shown as "Não"', () => {
		expect(cardRows(teams(null, 'nenhuma'))[0].lines).toEqual(['nenhuma']);
		expect(new CardDraft(teams(null, 'nenhuma')).checkAll()).toBeNull(); // and is not asked again
		expect(cardRows(teams(false, null))[0].lines).toEqual(['Não']);
	});
});
