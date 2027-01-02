/**
 * One change of the allocation, without a browser and without a server: the
 * "server" of each test is a list of answers, given one after the other. What
 * was sent is kept, to look at.
 *
 * WHY IT MATTERS. HR does this standing, in a hurry, often with a bad signal.
 * Saving twice, telling somebody who should not be told, or sending HR's
 * reason to a volunteer cannot be undone.
 */
import { describe, expect, it } from 'vitest';
import { ApiError } from '#lib/api/client.ts';
import type { AllocationChange, AllocationChanged, ChangedPerson } from './allocation.ts';
import { Change } from './allocationChange.svelte.ts';

const [ANA, BIA] = [7, 8];
const WANTED: AllocationChange = { kind: 'swap', person: ANA, line: 1, other: BIA, other_line: 2 };
const person = (id: number, name: string, change: Partial<ChangedPerson> = {}): ChangedPerson => ({
	person: id, name, nickname: null, photo: null, phone: null, changes: [], earlier_changes: [], confirm: [], worked_until: null, would_be_told: true, told: false, cannot_tell: null, ...change
});
const answer = (change: Partial<AllocationChanged> = {}): AllocationChanged => ({
	saved: false, mark: 'm1', at: '2099-03-18T10:42:00-03:00', time: '10:42', confirm: [], is_extra: false, people: [person(ANA, 'Ana Teste'), person(BIA, 'Bia Teste')], board: null, ...change
});
const saved = (told: number[] = [ANA, BIA]) => answer({ saved: true, people: [person(ANA, 'Ana Teste', { told: told.includes(ANA) }), person(BIA, 'Bia Teste', { told: told.includes(BIA) })] });
const LOST = new ApiError('Sem conexão', 0, null);

/** A change whose server gives these answers, in this order. An ApiError among them is thrown. */
function withAnswers(...answers: unknown[]) {
	const sent: { path: string; body: Record<string, unknown> }[] = [];
	const change = new Change(async <Answer>(path: string, body: Record<string, unknown>) => {
		sent.push({ path, body: JSON.parse(JSON.stringify(body)) });
		const next = answers.shift();
		if (next instanceof Error) throw next;
		return next as Answer;
	});
	return { change, sent };
}

describe('the usual change', () => {
	it('is shown first, and saved with the mark of what was shown', async () => {
		const { change, sent } = withAnswers(answer(), saved());
		await change.rehearse(WANTED);
		expect([change.step, sent[0].body.rehearsal]).toEqual(['review', true]);
		change.messages[ANA] = ' Leve sapato fechado. ';
		await change.save(true);
		expect(sent[1].body).toMatchObject({ change: WANTED, rehearsal: false, mark: 'm1', tell: true, messages: { [ANA]: 'Leve sapato fechado.' }, reason: '', confirmed: false });
		expect([change.step, change.told]).toEqual(['done', [ANA, BIA]]);
	});
	it('without telling, sends no message, even one that was written', async () => {
		const { change, sent } = withAnswers(answer(), saved([]));
		await change.rehearse(WANTED);
		change.messages[ANA] = 'Leve sapato fechado.';
		expect(change.hasMessage).toBe(true); // the page says that it will not go
		await change.save(false);
		expect(sent[1].body).toMatchObject({ tell: false, messages: {} });
	});
});

describe('the reason', () => {
	it('is asked for when something is not right, and nothing is sent without it', async () => {
		const { change, sent } = withAnswers(answer({ confirm: ['Fora do horário.'] }), saved());
		await change.rehearse(WANTED);
		await change.save(true);
		expect([sent.length, change.error]).toEqual([1, 'Escolha o motivo.']);
		change.reason = 'Outro';
		await change.save(true);
		expect([sent.length, change.error]).toEqual([1, 'Escreva o motivo.']);
		change.otherReason = 'MOTIVO-SO-DO-RH';
		await change.save(true);
		expect(sent[1].body).toMatchObject({ reason: 'MOTIVO-SO-DO-RH', confirmed: true });
		// The most important line of this file: it is never in what the person reads.
		expect(JSON.stringify(sent[1].body.messages)).not.toContain('MOTIVO');
	});
	it('may be said for an extra place, and does not have to be', async () => {
		for (const [reason, goes] of [['', ''], ['Faltou alguém', 'Faltou alguém']]) {
			const { change, sent } = withAnswers(answer({ is_extra: true }), saved());
			await change.rehearse(WANTED);
			expect([change.asksReason, change.mustSayWhy]).toEqual([true, false]);
			change.reason = reason;
			await change.save(true);
			expect([change.step, sent[1].body.reason]).toEqual(['done', goes]);
		}
	});
	it('does not stay for the next change', async () => {
		const { change } = withAnswers(answer({ is_extra: true }), answer());
		await change.rehearse(WANTED);
		[change.reason, change.messages[ANA]] = ['Faltou alguém', 'Oi'];
		await change.rehearse({ kind: 'remove', person: ANA, line: 1, to: { kind: 'nowhere' } });
		expect([change.reason, change.hasMessage]).toEqual(['', false]);
	});
});

describe('a place that has started', () => {
	it('asks until when, with the hour filled in, and shows again what changes', async () => {
		const { change, sent } = withAnswers(answer({ people: [person(ANA, 'Ana Teste', { worked_until: '10:42' }), person(BIA, 'Bia Teste')] }), answer({ people: [person(ANA, 'Ana Teste', { worked_until: '10:42' })] }), saved());
		await change.rehearse(WANTED);
		expect([change.step, change.until[ANA]]).toEqual(['until', '10:42']);
		change.until[ANA] = '10:3';
		await change.giveHours();
		expect([sent.length, change.error]).toEqual([1, 'Escreva a hora assim: 12:30.']);
		change.until[ANA] = '10:30';
		await change.giveHours();
		expect([change.step, sent[1].body.worked_until]).toEqual(['review', { [ANA]: '10:30' }]);
		await change.save(false);
		expect(sent[2].body.worked_until).toEqual({ [ANA]: '10:30' });
	});
	it('knows "Não trabalhou"', async () => {
		const late = answer({ people: [person(ANA, 'Ana Teste', { worked_until: '10:42' })] });
		const { change, sent } = withAnswers(late, late);
		await change.rehearse(WANTED);
		change.absent[ANA] = true;
		await change.giveHours();
		expect(sent[1].body.worked_until).toEqual({ [ANA]: false });
	});
	it('stays there when the server refuses the hour', async () => {
		const { change } = withAnswers(answer({ people: [person(ANA, 'Ana Teste', { worked_until: '10:42' })] }), new ApiError('Confira os campos.', 422, 'invalid_fields', { worked_until: 'Esta hora ainda não chegou.' }));
		await change.rehearse(WANTED);
		await change.giveHours();
		expect([change.step, change.error]).toEqual(['until', 'Esta hora ainda não chegou.']);
	});
});

describe('somebody who cannot be told', () => {
	const why = 'A pessoa está numa atividade de que o RH decidiu que ela fica fora.';
	const people = [person(ANA, 'Ana Teste', { would_be_told: false, cannot_tell: why }), person(BIA, 'Bia Teste')];
	it('is changed and not told, and the others are', async () => {
		const { change, sent } = withAnswers(answer({ people }), saved([BIA]));
		await change.rehearse(WANTED);
		change.messages[ANA] = 'Oi'; // written before HR saw it: it must not go, or everything would be refused
		await change.save(true);
		expect(sent[1].body).toMatchObject({ tell: true, without_telling: [ANA], messages: {} });
	});
	it('when it only shows at the last moment, nothing was saved, and HR reads who', async () => {
		const { change } = withAnswers(answer(), answer({ people }));
		await change.rehearse(WANTED);
		await change.save(true);
		expect(change.step).toBe('review');
		expect(change.error).toBe('Nada foi salvo: Ana não pode receber o aviso agora. Veja acima.');
		expect(change.untellable.map(({ cannot_tell }) => cannot_tell)).toEqual([why]);
	});
});

describe('when it goes wrong', () => {
	it('a colleague was faster: nothing was saved, and it cannot be pressed again', async () => {
		const { change } = withAnswers(answer(), new ApiError('Algo mudou enquanto você conferia.', 409, 'out_of_date'));
		await change.rehearse(WANTED);
		await change.save(true);
		expect([change.step, change.error]).toEqual(['old', 'Algo mudou enquanto você conferia.']);
	});
	it('a colleague already took the person away: refused with other words, and it is still "a colleague was faster"', async () => {
		const { change } = withAnswers(answer(), new ApiError('Esta pessoa não está mais neste lugar.', 409, 'conflict'));
		await change.rehearse(WANTED);
		await change.save(true);
		expect([change.step, change.boardMayBeOld]).toEqual(['old', true]);
	});
	it('refused before anything was shown: HR may choose something else, and the board is read again afterwards', async () => {
		const { change } = withAnswers(new ApiError('Esta pessoa não está mais neste lugar.', 409, 'conflict'));
		await change.rehearse(WANTED);
		expect([change.step, change.error, change.boardMayBeOld]).toEqual(['choosing', 'Esta pessoa não está mais neste lugar.', true]);
	});
	it('the answer was lost, and it had been saved', async () => {
		const board = { id: 1 };
		const { change, sent } = withAnswers(answer(), LOST, { saved: true, told_people: [ANA], board });
		await change.rehearse(WANTED);
		await change.save(true);
		expect(sent[2]).toEqual({ path: 'was-saved', body: { since: '2099-03-18T10:42:00-03:00', people: [ANA, BIA] } });
		expect([change.step, change.told, change.board]).toEqual(['done', [ANA], board]);
	});
	it('the answer was lost, and nothing had been saved: what was typed is still there', async () => {
		const { change } = withAnswers(answer(), LOST, { saved: false, told_people: [], board: {} });
		await change.rehearse(WANTED);
		change.messages[ANA] = 'Oi';
		await change.save(true);
		expect([change.step, change.error, change.messages[ANA]]).toEqual(['review', 'A conexão caiu e nada foi salvo. Tente de novo.', 'Oi']);
	});
	it('still no signal: it does not say that it was saved, nor that it was not', async () => {
		const { change } = withAnswers(answer(), LOST, LOST, { saved: true, told_people: [], board: {} });
		await change.rehearse(WANTED);
		await change.save(false);
		expect(change.step).toBe('unknown');
		await change.check(); // HR presses the button when the signal is back
		expect(change.step).toBe('done');
	});
	it('a double press saves once', async () => {
		const { change, sent } = withAnswers(answer(), saved());
		await change.rehearse(WANTED);
		await Promise.all([change.save(true), change.save(true)]);
		expect(sent.length).toBe(2); // the rehearsal, and one change
	});
});

describe('somebody who never signed up (inclusion.ts)', () => {
	it('HR always says why, also when nothing is unusual', async () => {
		const change = new Change(async <Answer>() => answer() as Answer, true);
		await change.rehearse(WANTED);
		expect(change.asksReason).toBe(true);
		await change.save(false);
		expect([change.step, change.error]).toEqual(['review', 'Escolha o motivo.']);
	});
	it('what was typed wrong is said field by field, and forgotten at the next try', async () => {
		const answers: unknown[] = [new ApiError('Confira os campos.', 422, null, { phone: 'Escreva com o DDD.' }), answer()];
		const change = new Change(async <Answer>() => {
			const next = answers.shift();
			if (next instanceof ApiError) throw next;
			return next as Answer;
		}, true);
		await change.rehearse(WANTED);
		expect([change.step, change.fields]).toEqual(['choosing', { phone: 'Escreva com o DDD.' }]);
		await change.rehearse(WANTED);
		expect([change.step, change.fields]).toEqual(['review', {}]);
	});
});
