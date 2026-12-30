import { describe, expect, it } from 'vitest';
import { campaignsOf, emailLine, inserted, scopesOf, writtenFor, type EventEmail, type EventTexts } from './eventTexts.ts';
import { RoundActivities } from './roundActivities.svelte.ts';

/* Two sign-ups. The program has an invitation, and the graduates (1) have their own. */
const email: EventEmail = { code: 'convite', name: 'Convite', fields: [], only_program: false, mark: 'x', program: { subject: 'De todos', body: 'a' }, own: [{ campaign: 1, subject: 'Dos graduados', body: 'b' }] };
const texts: EventTexts = { id: 1, name: 'Nacional 2027', may_decide: true, emails: [email], texts: [], campaigns: [{ id: 1, name: 'Graduados', may_change: true }, { id: 2, name: 'Comissários', may_change: true }] };

describe('for whom an e-mail is written', () => {
	it('one sign-up, the whole event or every event', () => {
		expect(scopesOf(email, texts).map(({ value }) => value)).toEqual(['event', 1, 2, 'program']);
		expect([campaignsOf('event', texts), campaignsOf(2, texts), campaignsOf('program', texts)]).toEqual([[1, 2], [2], []]);
	});
	// Whoever only prepares cannot change what every other event sends. Nor a sign-up that is open.
	it('offers only what this person may save', () => {
		const manager = { ...texts, may_decide: false, campaigns: [{ ...texts.campaigns[0], may_change: false }, texts.campaigns[1]] };
		expect(scopesOf(email, manager).map(({ value }) => value)).toEqual([2]);
		expect(scopesOf({ ...email, only_program: true }, manager)).toEqual([]);
	});
	it('starts from the text it sends today', () => {
		expect([writtenFor(email, 1).subject, writtenFor(email, 2).subject, writtenFor(email, 'program').subject]).toEqual(['Dos graduados', 'De todos', 'De todos']);
		expect(writtenFor({ ...email, program: null, own: [] }, 'program')).toEqual({ subject: '', body: '' });
	});
	it('says in the list which one people get', () => {
		expect(emailLine(email, texts)).toBe('Próprio em Graduados. Nas outras inscrições, o do programa, igual em todos os eventos.');
		expect(emailLine({ ...email, own: [], program: null }, texts)).toBe('Falta escrever.');
	});
});

describe('putting a field where the cursor is', () => {
	it('changes nothing around it', () => expect(inserted('Oi, !', 'nome', 4, 4)).toBe('Oi, {nome}!'));
	// Glued to a word or a full stop, some e-mail programs open the wrong address.
	it('leaves a link alone, with a space on each side where there was none', () => {
		expect(inserted('Entre:.', 'link', 6, 6)).toBe('Entre: {link} .');
		expect(inserted('Pare: \nTchau', 'link_parar', 6, 6)).toBe('Pare: {link_parar}\nTchau');
		expect(inserted('', 'link', 0, 0)).toBe('{link}');
	});
});

describe('ticking the activities of a round', () => {
	const activity = (id: number, is_in_round: boolean) => ({ id, name: `A${id}`, level: 0, is_in_round, is_shown: true, judges_teams: false, held_by: null });
	it('counts what is different, and sends all that stay', () => {
		const [first, second] = [activity(1, true), activity(2, false)];
		const editor = new RoundActivities([first, second]);
		editor.change(second, { is_in_round: true });
		editor.change(first, { judges_teams: true });
		expect([editor.changes, editor.chosen]).toEqual([2, [{ id: 1, is_shown: true, judges_teams: true }, { id: 2, is_shown: true, judges_teams: false }]]);
		// Unticked again: as it was, whatever was ticked beside it meanwhile.
		editor.change(second, { is_shown: false });
		editor.change(second, { is_in_round: false });
		editor.change(first, { judges_teams: false });
		expect(editor.changes).toBe(0);
	});
});
