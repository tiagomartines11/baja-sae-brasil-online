/*
 * What happens to a save between the judge's press and the server's answer.
 *
 * The rule behind all of it: a save leaves the device only when the server
 * has judged it, and a refused one only when the person decided. These tests
 * work on plain lists, without network or browser; the same situations with
 * a real server are in tests/browser/notas-sem-sinal.spec.ts.
 */
import { describe, expect, it } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import {
	addSave,
	afterAnswer,
	afterRefusal,
	countFailure,
	countSaves,
	countTry,
	isAboutOneSave,
	isBehindAnother,
	isStuck,
	isWorthRetrying,
	nextToSend,
	othersText,
	readSave,
	retryDelay,
	sendAgain,
	type Save,
	type SaveAnswer
} from './outbox.ts';
import { memoryStore } from './store.ts';

/** A save of car 14, unless the test says otherwise. */
function save(id: string, more: Partial<Save> = {}): Save {
	return {
		format: 1, id, order: 0, user: 'ana', evt: '26BR', p: 'AVF', provaName: 'Aceleração', car: 14, action: 'save', form: 'f', version: 3,
		entry: null, values: { T: id }, summary: [], createdAt: 0, tries: 0, failures: 0, status: 'waiting', problem: null, ...more
	};
}
function answer(result: SaveAnswer['result'], version: number | null = null): SaveAnswer {
	return { result, version, now: '2026-03-20 10:00:00', errors: {}, conflict: null, stored: { version: 9, exists: true, values: {}, entries: [] } };
}
const listOf = (...saves: Save[]) => saves.reduce((list, one) => addSave(list, one), [] as Save[]);
const ids = (saves: Save[]) => saves.map((one) => one.id);

describe('saving the same car again before the first save was sent', () => {
	it('never tried: only the last one is kept', () => {
		expect(ids(listOf(save('a'), save('b')))).toEqual(['b']);
	});

	it('already tried: the server may have the first, so both go, in order', () => {
		const list = addSave(countTry(listOf(save('a')), 'a'), save('b'));
		expect(ids(list)).toEqual(['a', 'b']);
		expect(nextToSend(list, 'ana')?.id).toBe('a');
	});

	it('the second was typed knowing the first, so it is no conflict with it', () => {
		// Both were typed on version 3. The first makes it 4: without this, the
		// server would refuse the second as made on an old version.
		const list = addSave(countTry(listOf(save('a')), 'a'), save('b'));
		expect(afterAnswer(list, 'a', answer('saved', 4))[0]).toMatchObject({ id: 'b', version: 4 });
	});

	it('but somebody else saved in between: then it stays on the old version, and the server refuses it', () => {
		const list = addSave(countTry(listOf(save('a')), 'a'), save('b'));
		expect(afterAnswer(list, 'a', answer('saved', 6))[0]).toMatchObject({ id: 'b', version: 3 });
	});

	it('the first is refused: the last one takes its place instead of both asking the person', () => {
		const list = addSave(countTry(listOf(save('a')), 'a'), save('b'));
		expect(afterAnswer(list, 'a', answer('conflict'))).toMatchObject([{ id: 'b', status: 'waiting' }]);
	});

	it('other cars, provas and people are left alone', () => {
		const others = [save('b', { car: 15 }), save('c', { p: 'SKD' }), save('d', { user: 'bia' })];
		expect(ids(listOf(save('a'), ...others))).toEqual(['a', 'b', 'c', 'd']);
	});

	it('entries of a rolling prova never replace each other', () => {
		expect(listOf(save('a', { action: 'add' }), save('b', { action: 'add' }))).toHaveLength(2);
	});
});

describe('a refused save', () => {
	it.each(['invalid', 'conflict', 'form_changed'] as const)('%s: it stays with what was typed, and is not sent again', (result) => {
		const [refused] = afterAnswer(listOf(save('a')), 'a', answer(result));
		expect(refused).toMatchObject({ status: 'attention', values: { T: 'a' }, problem: { reason: result } });
		expect(nextToSend([refused], 'ana')).toBeUndefined();
	});

	it('does not hold back the saves of other cars', () => {
		const list = afterAnswer(listOf(save('a'), save('b', { car: 15 })), 'a', answer('conflict'));
		expect(nextToSend(list, 'ana')?.id).toBe('b');
	});

	it('leaves when the person saves the car again, having decided', () => {
		const list = afterAnswer(listOf(save('a')), 'a', answer('conflict'));
		expect(ids(addSave(list, save('b', { version: 9 })))).toEqual(['b']);
	});

	it('in a rolling prova, the new save names the one it solves', () => {
		const list = afterAnswer(listOf(save('a', { action: 'correct' }), save('b', { action: 'add' })), 'a', answer('conflict'));
		expect(ids(addSave(list, save('c', { action: 'correct' }), 'a'))).toEqual(['b', 'c']);
	});

	it('without permission any more: the sentence of the server is kept, and it can be tried again', () => {
		const list = afterRefusal(listOf(save('a')), 'a', 'Você não tem acesso.');
		expect(list[0].problem?.message).toBe('Você não tem acesso.');
		expect(sendAgain(list, 'a')[0]).toMatchObject({ status: 'waiting', problem: null });
	});

	it('the event has ended: the save stays here with what was typed, and goes again when somebody asks', () => {
		const ended = 'Este evento terminou: nada mais pode ser alterado nele.';
		expect(isWorthRetrying(new ApiError(ended, 409, 'event_finished'))).toBe(false);
		const typed = save('a');
		const [kept] = afterRefusal(listOf(typed), 'a', ended);
		expect(kept).toMatchObject({ status: 'attention', problem: { message: ended } });
		expect(kept.values).toEqual(typed.values);
		expect(sendAgain([kept], 'a')[0]).toMatchObject({ id: 'a', status: 'waiting', problem: null });
	});
});

describe('the server keeps failing on one save', () => {
	// An error of the server on car 14 must not hold back cars 15 and 16 for
	// ever: the judge would go home with scores nobody else has.
	const fail = (list: Save[], id: string, times: number) => Array.from({ length: times }).reduce<Save[]>((now) => countFailure(now, id), list);
	const three = listOf(save('a'), save('b', { car: 15 }), save('c', { car: 16 }));

	it('the first failures change nothing: it may be a moment of the server', () => {
		expect(nextToSend(fail(three, 'a', 2), 'ana')?.id).toBe('a');
	});

	it('after three, the other cars go first, and it comes after them', () => {
		const list = fail(three, 'a', 3);
		expect(isStuck(list[0])).toBe(true);
		expect(nextToSend(list, 'ana')?.id).toBe('b');
		expect(nextToSend(list.filter((one) => one.id === 'a'), 'ana')?.id).toBe('a');
	});

	it('in one round, what failed is not tried again', () => {
		const list = fail([three[0]], 'a', 3);
		expect(nextToSend(list, 'ana', ['a'])).toBeUndefined();
	});

	it('a later save of the same car waits for it, also in a round where the first already failed', () => {
		const list = fail(addSave(countTry(three, 'a'), save('a2')), 'a', 3);
		expect(ids(list)).toEqual(['a', 'b', 'c', 'a2']);
		expect(nextToSend(list, 'ana', ['a'])?.id).toBe('b');
		expect(nextToSend(list, 'ana', ['a', 'b', 'c'])).toBeUndefined();
		expect(isBehindAnother(list, list[3])).toBe(true);
	});

	it('entries of a rolling prova keep their order within the car too', () => {
		const list = fail(listOf(save('a', { action: 'add' }), save('a2', { action: 'add' }), save('b', { action: 'add', car: 15 })), 'a', 3);
		expect(nextToSend(list, 'ana', ['a'])?.id).toBe('b');
		expect(nextToSend(list, 'ana', ['a', 'b'])).toBeUndefined();
	});

	it('the same car number in another prova is another car', () => {
		const list = fail(listOf(save('a'), save('b', { p: 'SKD' })), 'a', 3);
		expect(nextToSend(list, 'ana')?.id).toBe('b');
	});

	it('only an error while saving is about one save; a server that is down stops them all', () => {
		// 500: the API could not save it. 503: the API without its database.
		// 502 and 504: nginx without the API. 0: no signal. 401: no login.
		const about = (status: number) => isAboutOneSave(new ApiError('', status, null));
		expect(about(500)).toBe(true);
		expect([0, 401, 408, 429, 502, 503, 504].map(about)).toEqual([false, false, false, false, false, false, false]);
	});
});

it('a prova that is busy with the lap counting: the save just waits', () => {
	const list = listOf(save('a'));
	expect(afterAnswer(list, 'a', answer('busy'))).toBe(list);
});

it('only failures that may go away by themselves are tried again', () => {
	const failure = (status: number, code: string | null = null) => isWorthRetrying(new ApiError('', status, code));
	expect([0, 401, 408, 429, 500, 503].map((status) => failure(status))).toEqual([true, true, true, true, true, true]);
	expect(failure(403, 'csrf')).toBe(true);
	expect([400, 403, 404, 422].map((status) => failure(status))).toEqual([false, false, false, false]);
});

it('waits longer after each failure, and never more than half a minute', () => {
	expect([1, 2, 3, 4, 5, 50].map(retryDelay)).toEqual([2000, 4000, 8000, 16000, 30000, 30000]);
});

it("counts the person's saves, and says whose the others are", () => {
	const list = [save('a'), save('b', { car: 15, status: 'attention' }), save('c', { user: 'bia' })];
	expect(countSaves(list.slice(0, 2))).toEqual({ waiting: 2, attention: 1 });
	expect(othersText(list, 'ana')).toBe('1 de bia');
	expect(othersText(list, null)).toBe('2 de ana e 1 de bia');
});

describe('an update of the app while saves wait on the phone', () => {
	// The next version will want something different of a save. Here a made-up
	// format 2 called "car" "carNumber", and a format 3 added a field.
	const upgrades = {
		1: ({ car, ...rest }: Record<string, unknown>) => ({ ...rest, carNumber: car }),
		2: (old: Record<string, unknown>) => ({ ...old, place: 'pista' })
	};

	it('a save of an old version is read step by step, and keeps its id: it still counts once', () => {
		const read = readSave(save('a'), upgrades, 3);
		expect(read).toMatchObject({ format: 3, id: 'a', carNumber: 14, place: 'pista', values: { T: 'a' } });
	});

	it('one of a newer version, after going back, is not touched and is counted', async () => {
		const fromTheFuture = { ...save('b'), format: 2 };
		const store = memoryStore([save('a'), fromTheFuture]);
		expect(await store.changeSaves((saves) => saves.filter(() => false))).toEqual({ saves: [], unreadable: 1 });
		expect((await store.changeSaves((saves) => saves)).unreadable).toBe(1);
	});
});
