/*
 * Tests for missingData.svelte.ts: what is missing from a profile, asked
 * together. The person fills it in once and presses one button, so what
 * matters is that nothing wrong is sent, that every error finds its field,
 * and that nothing they typed is lost. Every name and number is invented.
 */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import type { Card } from './cards.ts';
import { MissingData, type Missing } from './missingData.svelte.ts';

const required = { is_required: true, why: 'Porque sim.' };
const CONTACT: Card = { code: 'contact', version: 'c1', is_empty: true, fields: { phone: required }, problems: {}, data: { phone: null, phone_shown: null, emails: [] } };
const IDENTITY: Card = {
	code: 'identity', version: 'i1', is_empty: false, fields: { name: required, cpf: required }, problems: {},
	data: { name: 'Ana Teste', nickname: null, cpf: null, has_no_cpf: false, is_checked: false }
};
const TEAMS: Card = { code: 'teams', version: 't1', is_empty: true, fields: { text: required }, problems: {}, data: { has_tie: null, text: null, answered_at: null } };
const OLD_COURSE: Card = {
	code: 'education', version: 'e1', is_empty: false, fields: { items: required }, problems: { items: 'Continua igual?' },
	data: { items: [{ level: 'graduacao', course: null, school: 'Escola Exemplo', year: 2020, finished: true }], is_confirmed: false, levels: [{ code: 'graduacao', label: 'Graduação' }], old_levels: [] }
};
const PHOTO: Card = { code: 'photo', version: 'p1', is_empty: true, fields: { photo: required }, problems: { photo: 'Envie uma foto sua.' }, data: { photo: null, sent_at: null, removed: null, changed: null } };
const CARDS = [CONTACT, IDENTITY, OLD_COURSE, TEAMS];

const missing = (...paths: string[]): Missing[] => paths.map((path) => {
	const [card, ...field] = path.split('.');
	return { card: card as Card['code'], field: field.join('.'), reason: 'missing', message: '', why: '' };
});
const codes = (asked: MissingData) => asked.groups.map(({ code, only }) => `${code}: ${only.join()}`);

describe('what is asked', () => {
	it('is only what is missing, in the order of the profile', () => {
		expect(codes(new MissingData(CARDS, missing('teams.text', 'contact.phone', 'identity.cpf')))).toEqual(['contact: phone', 'identity: cpf', 'teams: text']);
	});

	it('is everything required when HR asked for something, because it may be any of it', () => {
		expect(codes(new MissingData(CARDS, [], true))).toEqual(['contact: phone', 'identity: name,cpf', 'education: items', 'teams: text']);
	});
});

describe('sending', () => {
	it('waits until all of it is right, and says everything that is wrong at once', () => {
		const asked = new MissingData(CARDS, missing('contact.phone', 'education.items'));
		expect(asked.checkAll()).toBe(false);
		expect(asked.groups[0].draft.errors).toHaveProperty('phone');
		expect(asked.groups[1].questionError).toBe('Diga se continua igual.');
	});

	it('has each card with the version that was on the screen, and no card without news', () => {
		const asked = new MissingData(CARDS, missing('contact.phone', 'identity.cpf', 'education.items'));
		const [contact, , education] = asked.groups;
		contact.draft.write('phone', '19 99999-9999');
		// "Continua igual" is one touch, and sends the same list again.
		education.answer(true);
		expect(education.isOpen).toBe(false);
		expect(asked.isDirty).toBe(true);
		expect(asked.body()).toEqual({
			contact: { version: 'c1', data: { phone: '+5519999999999' } },
			education: { version: 'e1', data: { items: [{ level: 'graduacao', course: null, school: 'Escola Exemplo', year: 2020, finished: true }] } }
		});
	});
});

describe('what the server refuses', () => {
	it('goes to its field, also when that field was not on the page', () => {
		const asked = new MissingData(CARDS, missing('contact.phone', 'education.items'));
		asked.groups[1].answer(true);
		asked.takeErrors({ 'contact.phone': 'Confira.', 'education.items.0.year': 'Confira o ano.', 'teams.text': 'Escreva.', motivation: 'Longo demais.' });
		expect(codes(asked)).toEqual(['contact: phone', 'education: items', 'teams: text']);
		const [contact, education, teams] = asked.groups;
		expect([contact.draft.errors, education.draft.errors, teams.draft.errors]).toEqual([{ phone: 'Confira.' }, { 'items.0.year': 'Confira o ano.' }, { text: 'Escreva.' }]);
		expect(education.isOpen, 'the field with the error is on the screen').toBe(true);
	});
});

describe('something saved on another device meanwhile', () => {
	it('asks only about the card that changed, and keeps what was typed in the others', () => {
		const asked = new MissingData(CARDS, missing('contact.phone', 'teams.text'));
		const [contact, teams] = asked.groups;
		contact.draft.write('phone', '19 99999-9999');
		teams.draft.write('has_tie', false);
		expect(asked.takeNewer([{ ...CONTACT, version: 'c2' }, IDENTITY, OLD_COURSE, TEAMS])).toBe(true);
		expect(contact.draft.newer?.version).toBe('c2');
		expect(teams.draft.newer).toBeNull();
		contact.draft.keepMine();
		expect(asked.body()).toEqual({ contact: { version: 'c2', data: { phone: '+5519999999999' } }, teams: { version: 't1', data: { has_tie: false } } });
	});

	it('has nothing to choose when nothing here changed', () => {
		expect(new MissingData(CARDS, missing('contact.phone')).takeNewer(CARDS)).toBe(false);
	});
});

describe('saving card by card, before a sign-up', () => {
	const send = vi.spyOn(session, 'send');
	const savedCards = () => send.mock.calls.map(([, address]) => address.split('=')[1]);
	beforeEach(() => void send.mockReset());

	it('does not save again what was saved a moment ago, when another card was refused', async () => {
		const asked = new MissingData(CARDS, missing('contact.phone', 'teams.text'));
		const [contact, teams] = asked.groups;
		contact.draft.write('phone', '19 99999-9999');
		teams.draft.write('has_tie', false);
		send.mockResolvedValueOnce({ card: { ...CONTACT, version: 'c2', data: { ...CONTACT.data, phone: '+5519999999999' } } });
		send.mockRejectedValueOnce(new ApiError('O servidor está indisponível.', 503, 'unavailable'));
		expect(await asked.save(7)).toBe(false);
		expect(asked.failure).toBe('O servidor está indisponível.');

		send.mockResolvedValueOnce({ card: { ...TEAMS, version: 't2', data: { ...TEAMS.data, has_tie: false } } });
		expect(await asked.save(7)).toBe(true);
		expect(savedCards()).toEqual(['contact', 'teams', 'teams']);
		expect(asked.isDirty, 'nothing would be lost by leaving').toBe(false);
	});

	it('does not open the fields of a card once "Continua igual" is saved: the page would jump', async () => {
		const asked = new MissingData(CARDS, missing('education.items'));
		asked.groups[0].answer(true);
		send.mockResolvedValueOnce({ card: { ...OLD_COURSE, version: 'e2', problems: {} } });
		expect(await asked.save(7)).toBe(true);
		expect(asked.groups[0].isOpen).toBe(false);
	});

	it('opens a card that "continua igual" when the server finds something wrong in it', async () => {
		const asked = new MissingData(CARDS, missing('education.items'));
		asked.groups[0].answer(true);
		send.mockRejectedValueOnce(new ApiError('', 422, 'invalid_fields', { 'items.0.year': 'Confira o ano.' }));
		expect(await asked.save(7)).toBe(false);
		expect(asked.groups[0].isOpen).toBe(true);
		expect(asked.groups[0].draft.errors).toEqual({ 'items.0.year': 'Confira o ano.' });
	});

	it('waits for the photo, which is saved by itself and not sent again', () => {
		const asked = new MissingData([PHOTO], missing('photo.photo'));
		const { draft } = asked.groups[0];
		expect(draft.errors).toEqual({}); // nobody pressed anything yet
		expect(asked.checkAll()).toBe(false);
		expect(draft.errors).toEqual({ photo: 'Envie uma foto sua.' });

		draft.replace({ ...PHOTO, version: 'p2', is_empty: false, problems: {}, data: { photo: 'a'.repeat(32), sent_at: '2099-01-10T10:00:00-03:00', removed: null, changed: null } });
		expect(asked.checkAll()).toBe(true);
		expect(asked.isDirty).toBe(false);
		expect(asked.body()).toEqual({});
	});
});
