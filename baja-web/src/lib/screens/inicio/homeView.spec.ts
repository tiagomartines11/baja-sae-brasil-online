/* Tests for homeView.ts: what each person finds on the front page. */
import { describe, expect, it } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { eventGroups, homeView, volunteerPages } from './homeView';

const EVENT = { id: '26BR', title: 'Baja 2026', year: 2026 };
const NO_ROLES = { event: null, events: [], items: [], can_configure: false, can_notify: false };

describe('homeView', () => {
	it('waits while it does not know who is there, even if the list came first', () => {
		expect(homeView('loading', NO_ROLES, null).kind).toBe('loading');
		expect(homeView('loggedIn', null, null).kind).toBe('loading');
	});

	it('invites a visitor to log in, whatever the list answered', () => {
		// Both questions leave at the same time, so a visitor's list is refused.
		// That refusal is not an error to show.
		expect(homeView('loggedOut', null, new ApiError('Entre para continuar.', 401, 'not_logged_in')).kind).toBe('visitor');
	});

	it('does not treat a volunteer without roles as an error', () => {
		expect(homeView('loggedIn', NO_ROLES, null).kind).toBe('noRoles');
	});

	it('tells "you have no access" apart from "it did not work"', () => {
		expect(homeView('loggedIn', null, new ApiError('Sem acesso.', 403, 'forbidden')).kind).toBe('noAccess');
		expect(homeView('loggedIn', null, new ApiError('Tente de novo.', 503, 'unavailable'))).toEqual({
			kind: 'failed',
			message: 'Tente de novo.'
		});
		expect(homeView('unavailable', null, null).kind).toBe('failed');
	});

	it('shows the event, also when it has no links for this person', () => {
		expect(homeView('loggedIn', { event: EVENT, events: [EVENT], items: [], can_configure: false, can_notify: false }, null).kind).toBe('event');
	});
});

describe('volunteerPages', () => {
	/** The labels somebody with exactly these permissions finds. */
	const pagesWith = (...permissions: string[]) => volunteerPages((permission) => permissions.includes(permission)).map((page) => page.label);

	it('gives each role about the volunteers a way to its page', () => {
		// These pages are not in the server's list, and for a leader or a cook
		// they may be the only ones. Without them here, the front page would
		// say "there is nothing here for you" to somebody who has work to do.
		expect(pagesWith('voluntario.demand')).toEqual(['Atividades que lidero']);
		expect(pagesWith('voluntario.read_kitchen')).toEqual(['Lista da cozinha']);
		expect(pagesWith('voluntario.read_sensitive')).toEqual(['Lista da cozinha']);
	});

	it('gives HR one link to everything, and not the page of a leader too', () => {
		expect(pagesWith('voluntario.manage', 'voluntario.demand')).toEqual(['Voluntários']);
	});

	it('gives nothing to who has no such role, as a judge', () => {
		expect(pagesWith('prova.enter_scores')).toEqual([]);
	});
});

describe('eventGroups', () => {
	it('puts the events under their years, in the order they came', () => {
		const events = [EVENT, { id: '25BR', title: 'Baja 2025', year: 2025 }, { id: '25SE', title: 'Sudeste 2025', year: 2025 }];
		expect(eventGroups(events).map((group) => [group.title, group.entries.map((entry) => entry.value)])).toEqual([
			['2026', ['26BR']],
			['2025', ['25BR', '25SE']]
		]);
	});
});
