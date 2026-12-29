import { expect, it, vi } from 'vitest';
import { session } from '#lib/session/session.svelte.ts';
import { SignupList } from './signupList.svelte.ts';

// How a list searches and turns pages is tested in registrationList.spec.ts:
// both are a PagedList.

it('the spreadsheet has the same filters as the list on the screen, and the search is not in the address', async () => {
	const send = vi.spyOn(session, 'send').mockResolvedValue({ items: [], total: 0, page: 1, pages: 1 });
	const list = new SignupList('BAJA', 3);
	await list.filter({ text: 'Ana', day: '2099-03-20' });
	await list.export(false);
	const filters = { text: 'Ana', day: '2099-03-20', state: 'enviada' };
	expect(send.mock.calls).toEqual([
		['POST', '/manage/volunteers/event/signups?prog=BAJA', { event: 3, filters, page: 1 }],
		['POST', '/manage/volunteers/event/signups/export?prog=BAJA', { event: 3, filters, with_contacts: false }]
	]);
});
