/*
 * Tests for pendingMarks.ts: marks of who came, on a phone with a bad signal.
 *
 * In every test Leo, who leads Projeto, marks Ana (person 1) on Wednesday.
 * The "server" is only what the test says it answered.
 */
import { describe, expect, it } from 'vitest';
import { choose, decide, markAsTried, nextToSend, parseStored, receive, type Mark, type MarkResult, type Pending } from './pendingMarks.ts';

const ANA = { round: 12, day: '2027-03-17', person: 1, activity: 5 };
const answer = (result: MarkResult['result'], mark: Mark | null, is_mine = result === 'saved'): MarkResult => ({
	person: 1, activity: 5, result, mark, is_mine, by: is_mine ? 'leo' : 'rh', at: null, reason: result === 'refused' ? 'Avise o RH.' : null
});
/** Sends what is waiting, as the outbox does. Gives the list as it is afterwards, and what was sent. */
const send = (list: Pending[]) => ({ list: markAsTried(list, list), sent: list[0] });

describe('deciding', () => {
	it('keeps what the server had when they first decided, however often they change their mind', () => {
		let list = decide([], ANA, 'came', null);
		list = decide(list, ANA, 'absent', null);
		expect(list).toEqual([{ ...ANA, mark: 'absent', seen: null, tried: [] }]);
	});

	it('has nothing to send when they go back to what the server has', () => {
		expect(decide(decide([], ANA, 'came', 'absent'), ANA, 'absent', 'absent')).toEqual([]);
	});

	it('still sends it when an earlier one may have arrived', () => {
		// "Veio" was sent and nobody knows if it arrived. "Desfazer" must then reach the server too.
		const { list } = send(decide([], ANA, 'came', null));
		expect(decide(list, ANA, null, null)).toEqual([{ ...ANA, mark: null, seen: null, tried: ['came'] }]);
	});
});

describe('the answer of the server', () => {
	it('saved: it leaves the phone', () => {
		const { list, sent } = send(decide([], ANA, 'came', null));
		expect(receive(list, sent, answer('saved', 'came'))).toEqual({ list: [], kind: 'done' });
	});

	it('saved, but they changed their mind while it was on its way: the new one goes next', () => {
		const { list, sent } = send(decide([], ANA, 'came', null));
		const after = receive(decide(list, ANA, 'absent', null), sent, answer('saved', 'came'));
		expect(after).toEqual({ list: [{ ...ANA, mark: 'absent', seen: 'came', tried: [] }], kind: 'done' });
	});

	it('somebody else marked something else: they choose, and nothing is lost meanwhile', () => {
		const { list, sent } = send(decide([], ANA, 'came', null));
		const after = receive(list, sent, answer('other', 'absent'));
		expect(after.kind).toBe('choose');
		expect(after.list).toHaveLength(1);
		// Mine: sent again, now saying that they saw the other one. Theirs: nothing to send.
		expect(choose(after.list, ANA, true, 'absent')).toEqual([{ ...ANA, mark: 'came', seen: 'absent', tried: [] }]);
		expect(choose(after.list, ANA, false, 'absent')).toEqual([]);
	});

	it('the other mark is our own, whose answer got lost: nobody is asked', () => {
		// "Veio" arrived, and the answer did not come back. Then Leo changed it to "Não veio".
		const lost = send(decide([], ANA, 'came', null));
		const { list, sent } = send(decide(lost.list, ANA, 'absent', null));
		expect(receive(list, sent, answer('other', 'came', true))).toEqual({ list: [{ ...ANA, mark: 'absent', seen: 'came', tried: [] }], kind: 'done' });
	});

	it('our own mark, made on another phone, is still a question', () => {
		const { list, sent } = send(decide([], ANA, 'came', null));
		expect(receive(list, sent, answer('other', 'absent', true)).kind).toBe('choose');
	});

	it('refused: it stays on the phone until they have read why', () => {
		const { list, sent } = send(decide([], ANA, 'came', null));
		expect(receive(list, sent, answer('refused', null))).toEqual({ list, kind: 'refused' });
	});
});

describe('what goes in one request', () => {
	const many = (day: string, people: number[]) => people.map((person): Pending => ({ ...ANA, day, person, mark: 'came', seen: null, tried: [] }));

	it('one day at a time, and not those that wait for the person', () => {
		const list = [...many('2027-03-17', [1, 2]), ...many('2027-03-18', [1])];
		expect(nextToSend(list, () => false).map(({ day, person }) => [day, person])).toEqual([['2027-03-17', 1], ['2027-03-17', 2]]);
		expect(nextToSend(list, ({ day }) => day === '2027-03-17').map(({ day }) => day)).toEqual(['2027-03-18']);
		expect(nextToSend(list, () => true)).toEqual([]);
	});

	it('not more than the server takes', () => {
		expect(nextToSend(many('2027-03-17', Array.from({ length: 130 }, (_, i) => i)), () => false)).toHaveLength(100);
	});
});

describe('what is stored in the browser', () => {
	it('comes back as it was', () => {
		const list = decide([], ANA, 'part', 'came');
		expect(parseStored(JSON.stringify(list))).toEqual(list);
	});

	it('is codes only', () => {
		expect(Object.keys(decide([], ANA, 'part', 'came')[0]).sort()).toEqual(['activity', 'day', 'mark', 'person', 'round', 'seen', 'tried']);
	});

	it('something broken does not stop the page, and the good ones stay', () => {
		const good = decide([], ANA, 'part', null)[0];
		expect(parseStored('{oops')).toEqual([]);
		expect(parseStored(null)).toEqual([]);
		expect(parseStored(JSON.stringify([good, { ...good, mark: 'maybe' }, null, 'x', { ...good, person: 'Ana' }]))).toEqual([good]);
	});
});
