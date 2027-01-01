/*
 * Tests for activities.ts: what somebody reads about their work at the event.
 * A wrong word here sends a person to the wrong place, or on the wrong day.
 */
import { describe, expect, it } from 'vitest';
import { activitiesPath, answerText, changeText, daysToAnswer, guidanceOf, hoursOf, inShortText, isWaitingForThem, namesOf, titleOf, withTops, type Activities, type InShort, type PlainDay } from './activities';

const WED = '2099-03-18';
const THU = '2099-03-19';
const day = (change: Partial<PlainDay> = {}): PlainDay => ({ day: WED, from: '08:00', to: '18:00', activities: ['Projeto'], tops: (change.activities ?? ['Projeto']).map(() => null), done: [], ...change });
const page = (change: Partial<Activities> = {}): Activities => ({
	event: { code: 'nacional', name: 'Nacional' }, part: { code: 'presencial', name: 'Competição', state: 'confirmado' },
	number: 1, sent_at: '2099-01-10T10:00:00-03:00', message: null, earlier_messages: [], days: [{ ...day(), guidance: [] }], changes: [],
	answer: null, may_answer: true, deadline: null, is_late: false, ...change
});
const short = (change: Partial<InShort> = {}): InShort => ({ sent_at: '2099-01-10T10:00:00-03:00', answer: null, may_answer: true, has_changed: false, deadline: null, is_late: false, ...change });
const DEADLINE = '2099-02-20T23:59:59-03:00';

describe('a day in words', () => {
	it('has the weekday, so nobody has to look it up', () => {
		expect(titleOf(WED)).toBe('quarta-feira, 18 de março');
		expect(titleOf(null)).toBe('Em qualquer dia, de casa');
	});
	it('joins names and hours the way people say them', () => {
		expect(namesOf(['Projeto'])).toBe('Projeto');
		expect(namesOf(['Projeto', 'Final', 'Segurança'])).toBe('Projeto, Final e Segurança');
		expect(withTops({ activities: ['Tenda 1', 'Final'], tops: ['Segurança', null] })).toEqual(['Tenda 1 (Segurança)', 'Final']);
		expect(hoursOf(day())).toBe('Das 08:00 às 18:00');
		expect(hoursOf({ from: null, to: null })).toBeNull();
	});
});

describe('groups and notes', () => {
	const group = { activity: 'Projeto', whatsapp: 'https://chat.whatsapp.com/Um', note: null };
	const { activity: _, ...link } = group;
	it('the same on two days is there once, with both days', () => {
		expect(guidanceOf([{ ...day(), guidance: [group] }, { ...day({ day: THU }), guidance: [group] }])).toEqual([{ ...link, activities: ['Projeto'], days: [WED, THU] }]);
	});
	it('two activities with the same group are one line: nobody has to wonder whether it is another group', () => {
		const tents = ['Tenda 1', 'Tenda 2'].map((activity) => ({ ...group, activity }));
		expect(guidanceOf([{ ...day(), guidance: tents }, { ...day({ day: THU }), guidance: [tents[1]] }])).toEqual([{ ...link, activities: ['Tenda 1', 'Tenda 2'], days: [WED, THU] }]);
	});
	it('another group under the same name stays apart: they need the right one on each day', () => {
		const other = { ...group, whatsapp: 'https://chat.whatsapp.com/Dois' };
		expect(guidanceOf([{ ...day(), guidance: [group] }, { ...day({ day: THU }), guidance: [other] }]).map(({ days }) => days)).toEqual([[WED], [THU]]);
	});
});

describe('what changed', () => {
	it('says how it was and how it is', () => {
		expect(changeText({ day: WED, before: day({ activities: ['Tenda 1'], tops: ['Segurança'] }), now: day({ activities: ['Tenda 2'], tops: ['Segurança'] }) })).toEqual({ before: 'Tenda 1 (Segurança), das 08:00 às 18:00', now: 'Tenda 2 (Segurança), das 08:00 às 18:00' });
		expect(changeText({ day: WED, before: day(), now: day({ activities: ['Final'], from: '13:00' }) })).toEqual({ before: 'Projeto, das 08:00 às 18:00', now: 'Final, das 13:00 às 18:00' });
	});
	it('a new day has no "before", and a day that is gone says so', () => {
		expect(changeText({ day: WED, before: null, now: day() }).before).toBeNull();
		expect(changeText({ day: WED, before: day(), now: null }).now).toBe('Você não tem mais atividade.');
	});
	it('in the middle of a day, says first what was already done', () => {
		const done = [{ from: '08:00', to: '12:00', activities: ['Projeto'], tops: [null] }];
		expect(changeText({ day: WED, before: day(), now: day({ done, from: '12:00', activities: ['Final'] }) }).now).toBe('Projeto, das 08:00 às 12:00; Final, das 12:00 às 18:00');
		expect(changeText({ day: WED, before: day(), now: day({ done, from: null, to: null, activities: [] }) }).now).toBe('Projeto, das 08:00 às 12:00. Depois disso, nada mais.');
	});
});

describe('the answer', () => {
	it('can say no only to days with something still to do', () => {
		const days = [day(), day({ day: THU, activities: [] }), day({ day: null })].map((d) => ({ ...d, guidance: [] }));
		expect(daysToAnswer(page({ days }))).toEqual([WED]);
	});
	it('says until when, and that late is not too late', () => {
		expect(answerText(page({ deadline: DEADLINE }))).toBe('Responda até 20/02 às 23:59.');
		expect(answerText(page({ deadline: DEADLINE, is_late: true }))).toContain('você ainda pode');
	});
	it('after a "no", tells them that they did not lose their place', () => {
		expect(answerText(page({ answer: { kind: 'cannot', days: [WED], comment: null, at: DEADLINE } }))).toContain('A sua vaga continua sua');
	});
	it('does not ask who has nothing to do, nor once it is over', () => {
		expect(answerText(page({ days: [], may_answer: false }))).toBe('Não há nada para confirmar agora.');
		expect(answerText(page({ may_answer: false }))).toContain('Já passou');
	});
});

describe('in the list of their sign-ups', () => {
	it('waits for them only while there is something to answer', () => {
		expect([null, short(), short({ answer: 'confirmed' }), short({ answer: 'cannot' }), short({ may_answer: false })].map(isWaitingForThem)).toEqual([false, true, false, false, false]);
	});
	it('says whether it is new or changed', () => {
		expect(inShortText(short())).toBe('As suas atividades estão prontas. Falta responder.');
		expect(inShortText(short({ has_changed: true, deadline: DEADLINE }))).toBe('As suas atividades mudaram. Responda até 20/02 às 23:59.');
		expect(inShortText(short({ may_answer: false }))).toBe('Veja o que você faz no evento.');
	});
	it('the way there has only the codes HR gave', () => {
		expect(activitiesPath('nacional', 'presencial')).toBe('/voluntarios/atividades?evento=nacional&parte=presencial');
	});
});
