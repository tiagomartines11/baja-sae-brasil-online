import { beforeEach, describe, expect, it, vi } from 'vitest';
import { session } from '#lib/session/session.svelte.ts';
import { canApproveWithOthers, clearedOf, outcomeOf, RegistrationList } from './registrationList.svelte.ts';
import type { RegistrationItem } from './words.ts';

// The list of people waiting for HR. The server is replaced here by answers
// written in the test, so that they can also arrive late or out of order.

const person = (id: number, name: string, to_check: string[] = [], state = 'em_analise') => ({ id, name, to_check, state, sent_at: `day ${id}` }) as unknown as RegistrationItem;
const page = (...items: RegistrationItem[]) => ({ items, total: items.length, page: 1, pages: 1 });

const send = vi.spyOn(session, 'send');
beforeEach(() => void send.mockReset());

describe('approving several', () => {
	it('marks only those with nothing to look at, however the person marks them', async () => {
		send.mockResolvedValue(page(person(1, 'Ana'), person(2, 'Bia', ['no_cpf']), person(3, 'Caio', [], 'aprovado')));
		const list = new RegistrationList('BAJA');
		await list.load();
		list.markAll(true);
		list.mark(2, true); // no box on the screen does this
		expect(list.markedItems.map((item) => item.name)).toEqual(['Ana']);
		expect(canApproveWithOthers(person(3, 'Caio', [], 'aprovado'))).toBe(false);
	});

	it('sends when each was sent, so that a newer version is not approved unread', async () => {
		send.mockResolvedValueOnce(page(person(1, 'Ana'), person(2, 'Bia')));
		const list = new RegistrationList('BAJA');
		await list.load();
		list.mark(1, true);
		send.mockResolvedValueOnce({ results: [{ id: 1, approved: true, problem: null }] }).mockResolvedValueOnce(page(person(2, 'Bia')));
		await list.approveMarked();
		expect(send.mock.calls[1]).toEqual(['POST', '/manage/volunteers/registrations/approve?prog=BAJA', { items: [{ id: 1, sent_at: 'day 1' }] }]);
		expect(list.outcome).toBe('1 cadastro aprovado.');
		expect(list.marked).toEqual([]);
	});

	it('says who was left out', () => {
		const [ana, bia] = [person(1, 'Ana'), person(2, 'Bia')];
		expect(outcomeOf([ana, bia], [{ id: 1, approved: true, problem: null }, { id: 2, approved: false, problem: 'x' }])).toBe('1 cadastro aprovado. Não aprovado: Bia. Abra para ver por quê.');
		expect(outcomeOf([ana], [{ id: 1, approved: false, problem: 'x' }])).toMatch(/^Nenhum cadastro aprovado\./);
	});
});

it('is sorted by the server, from the first page, and searching keeps the order', async () => {
	// Sorting only the 50 people of this page would put on top somebody who is
	// not the first of the list.
	send.mockResolvedValue({ ...page(person(1, 'Ana')), page: 3, pages: 4 });
	const list = new RegistrationList('BAJA');
	await list.load(3);
	expect(send.mock.lastCall![2]).toEqual({ filters: { state: 'em_analise' }, page: 3 });
	await list.sortBy('-name');
	expect(send.mock.lastCall![2]).toEqual({ filters: { state: 'em_analise' }, sort: '-name', page: 1 });
	await list.filter({ text: 'ana' });
	expect(send.mock.lastCall![2]).toMatchObject({ sort: '-name', page: 1 });
});

describe('what people answered about teams', () => {
	const answered = (id: number, name: string, result: string | null = null) => ({ ...person(id, name, ['relation'], 'aprovado'), relation: { id: id * 10, has_tie: null, text: 'Não', is_waiting: result === null, result } }) as unknown as RegistrationItem;

	it('looks in every state, with nothing marked beforehand, and marks only those waiting', async () => {
		send.mockResolvedValue(page(answered(1, 'Ana'), answered(2, 'Bia', 'restrito')));
		const list = new RegistrationList('BAJA');
		await list.filterRelation('aguarda');
		expect(send.mock.calls[0][2]).toEqual({ filters: { relation: 'aguarda' }, page: 1 });
		expect(list.marked).toEqual([]);
		list.markAll(true);
		expect(list.markedItems.map((item) => item.name)).toEqual(['Ana']);
		await list.filterRelation('');
		expect(send.mock.calls[1][2]).toEqual({ filters: { state: 'em_analise' }, page: 1 });
		expect(list.canBeMarked).toEqual([]);
	});

	it('sends which answer was read', async () => {
		send.mockResolvedValueOnce(page(answered(1, 'Ana')));
		const list = new RegistrationList('BAJA');
		await list.filterRelation('aguarda');
		list.mark(1, true);
		send.mockResolvedValueOnce({ results: [{ id: 1, marked: true, problem: null }] }).mockResolvedValueOnce(page());
		await list.clearMarked();
		expect(send.mock.calls[1]).toEqual(['POST', '/manage/volunteers/relations/clear?prog=BAJA', { items: [{ id: 1, relation: 10 }] }]);
		expect(list.outcome).toBe('1 resposta sem impedimento.');
	});

	it('says who was left out, and why', () => {
		const items = [answered(1, 'Ana'), answered(2, 'Bia'), answered(3, 'Caio')];
		expect(clearedOf(items, [{ id: 1, marked: true, problem: null }, { id: 2, marked: false, problem: 'mudou a resposta' }, { id: 3, marked: false, problem: 'já foi avaliada: Com restrição' }])).toBe(
			'1 resposta sem impedimento. Ficaram de fora: Bia (mudou a resposta), Caio (já foi avaliada: Com restrição).'
		);
		expect(clearedOf(items, [{ id: 2, marked: false, problem: 'mudou a resposta' }])).toBe('Nada foi marcado. Ficou de fora: Bia (mudou a resposta).');
	});
});

describe('searching', () => {
	it('looks for who needs attention in every state: most were approved long ago', async () => {
		send.mockResolvedValue(page());
		const list = new RegistrationList('BAJA');
		await list.filterAttention('phone');
		expect(send.mock.calls[0][2]).toEqual({ filters: { attention: 'phone' }, page: 1 });
		await list.filterAttention('');
		expect(send.mock.calls[1][2]).toEqual({ filters: { state: 'em_analise' }, page: 1 });
	});

	it('sends the name in the body, never in the address', async () => {
		send.mockResolvedValue(page());
		await new RegistrationList('BAJA').filter({ text: 'Ana' });
		const [, address, body] = send.mock.calls[0];
		expect(address).not.toContain('Ana');
		expect(body).toEqual({ filters: { state: 'em_analise', text: 'Ana' }, page: 1 });
	});

	it('ignores the answer to an older search that arrives last', async () => {
		let answerFirst: (value: unknown) => void = () => {};
		send.mockReturnValueOnce(new Promise((resolve) => (answerFirst = resolve))).mockResolvedValueOnce(page(person(2, 'Bia')));
		const list = new RegistrationList('BAJA');
		const first = list.filter({ text: 'A' });
		await list.filter({ text: 'Bia' });
		answerFirst(page(person(1, 'Ana')));
		await first;
		expect(list.current?.items[0].name).toBe('Bia');
		expect(list.isLoading).toBe(false);
	});

	it('goes back a page when the last one became empty', async () => {
		send.mockResolvedValueOnce({ items: [], total: 50, page: 2, pages: 1 }).mockResolvedValueOnce(page(person(1, 'Ana')));
		const list = new RegistrationList('BAJA');
		await list.load(2);
		expect(list.current?.items).toHaveLength(1);
	});
});
