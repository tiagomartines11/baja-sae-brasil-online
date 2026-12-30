/* Tests for homeView.ts: what each person finds on the front page. */
import { describe, expect, it } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { eventGroups, homeView } from './homeView';

const EVENT = { id: '26BR', title: 'Baja 2026', year: 2026, test: false };
const NO_ROLES = { event: null, events: [], items: [], can_configure: false, can_notify: false, can_manage_cars: false, teams_program: null };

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
		expect(homeView('loggedIn', { event: EVENT, events: [EVENT], items: [], can_configure: false, can_notify: false, can_manage_cars: false, teams_program: null }, null).kind).toBe('event');
	});
});

describe('eventGroups', () => {
	it('puts the events under their years, in the order they came', () => {
		const events = [EVENT, { id: '25BR', title: 'Baja 2025', year: 2025, test: false }, { id: '25SE', title: 'Sudeste 2025', year: 2025, test: false }];
		expect(eventGroups(events).map((group) => [group.title, group.entries.map((entry) => entry.value)])).toEqual([
			['2026', ['26BR']],
			['2025', ['25BR', '25SE']]
		]);
	});

	it('says which events are tests, and only those', () => {
		const events = [EVENT, { id: '26TT', title: 'Treino', year: 2026, test: true }];
		expect(eventGroups(events)[0].entries.map((entry) => entry.label)).toEqual(['Baja 2026', 'Treino (teste)']);
	});
});
