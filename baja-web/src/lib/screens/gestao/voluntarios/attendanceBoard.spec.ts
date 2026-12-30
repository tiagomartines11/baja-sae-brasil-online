/*
 * Tests for attendanceBoard.svelte.ts: the days that were opened, and marking
 * everybody at once. The outbox and the server are small stand-ins: the real
 * outbox has tests of its own.
 */
import { beforeEach, expect, it } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import { decide, keyOf, type Mark, type Pending, type Place } from '#lib/attendance/pendingMarks.ts';
import type { AttendanceDay } from './attendance.ts';
import { AttendanceBoard } from './attendanceBoard.svelte.ts';

const answer = (day: string, marks: (Mark | null)[]): AttendanceDay => ({
	round: 12, name: 'Etapa', event_name: 'Nacional', from: '2027-03-17', to: '2027-03-18', today: '2027-03-18', until: null, day,
	days: ['2027-03-17', '2027-03-18'].map((one) => ({ day: one, is_future: false, activities: 1, checked: 0, places: 3, came: 0, part: 0, absent: 0, unmarked: 3 })),
	activities: [{ id: 5, name: 'Projeto', may_mark: true, people: marks.map((mark, i) => ({ id: i + 1, name: `Pessoa ${i + 1}`, hours: [], has_left: false, mark, by: null, at: null })) }]
});
let server: (path: string) => Promise<AttendanceDay>;
let outbox: { list: Pending[]; answers: object; held: object; press(marks: { place: Place; mark: Mark | null; onServer: Mark | null }[]): void };
let board: AttendanceBoard;
const shown = () => board.activities[0].rows.map(({ mark }) => mark);
const asRow = (i: number) => board.activities[0].rows[i];

beforeEach(() => {
	server = async (path) => answer(/day=(\S+)/.exec(path)?.[1] ?? '2027-03-18', [null, 'absent', null]);
	outbox = { list: [], answers: {}, held: {}, press: (marks) => marks.forEach(({ place, mark, onServer }) => (outbox.list = decide(outbox.list, place, mark, onServer))) };
	board = new AttendanceBoard(12, false, outbox as never, { get: (path: string) => server(path) } as never);
});

it('opens on the day the server chooses', async () => {
	await board.open(null);
	expect([board.day, board.error, shown()]).toEqual(['2027-03-18', null, [null, 'absent', null]]);
	expect(board.find(keyOf({ round: 12, day: '2027-03-18', person: 2, activity: 5 }))).toEqual({ person: 'Pessoa 2', activity: 'Projeto' });
});

// Somebody of SAE's staff may lead an activity too. Their own page has only that one: the server leaves out the others.
it('the page of who leads asks only for their activities, and HR’s for all', async () => {
	const asked: string[] = [];
	server = async (path) => { asked.push(path); return answer('2027-03-17', [null]); };
	await board.open('2027-03-17');
	await new AttendanceBoard(12, true, outbox as never, { get: (path: string) => server(path) } as never).open('2027-03-17');
	expect(asked.map((path) => path.includes('mine=1'))).toEqual([false, true]);
});

it('everybody at once never changes a mark that is there, and can be taken back', async () => {
	await board.open(null);
	board.markRest(board.activities[0]);
	expect(outbox.list.map(({ person, mark }) => [person, mark])).toEqual([[1, 'came'], [3, 'came']]);
	board.undo();
	expect([outbox.list, board.undoable]).toEqual([[], null]);
});

it('pressing what is chosen does nothing, and another press ends the taking back', async () => {
	await board.open(null);
	board.mark(asRow(1), 'absent');
	expect(outbox.list).toEqual([]);
	board.markRest(board.activities[0]);
	board.mark(asRow(1), 'part');
	expect(board.undoable).toBeNull();
});

it('without a signal, a day opened before opens again and says that it is old', async () => {
	await board.open('2027-03-17');
	await board.open('2027-03-18');
	server = async () => { throw new ApiError('Sem conexão.', 0, null); };
	await board.open('2027-03-17');
	expect([board.day, board.isOld, board.error, board.activities.length]).toEqual(['2027-03-17', true, null, 1]);
});

it('a day never opened says what is wrong, and so does a refusal', async () => {
	server = async () => { throw new ApiError('Sem conexão.', 0, null); };
	await board.open('2027-03-17');
	expect(board.error?.message).toBe('Sem conexão.');
	server = async () => answer('2027-03-17', [null]);
	await board.open('2027-03-17');
	expect(board.error).toBeNull();
	server = async () => { throw new ApiError('O prazo terminou.', 409, 'not_possible_now'); };
	await board.open('2027-03-17');
	expect(board.error?.message).toBe('O prazo terminou.');
});

it('a slow answer for a day they already left does not bring it back', async () => {
	let arrive = () => {};
	server = (path) => (path.includes('day=2027-03-17') ? new Promise((done) => (arrive = () => done(answer('2027-03-17', [null])))) : Promise.resolve(answer('2027-03-18', [null, null])));
	const first = board.open('2027-03-17');
	await board.open('2027-03-18');
	arrive();
	await first;
	expect([board.day, board.isLoading, shown().length]).toEqual(['2027-03-18', false, 2]);
});
