/**
 * "Quando você pode trabalhar?", one day at a time.
 *
 * On the screen the person touches a day and says which part of it: the whole
 * day, the morning, the afternoon or other hours, less the hours they cannot,
 * with a note. The API wants periods: "from 2027-03-19 00:00 to 2027-03-20
 * 00:00". This file goes from one to the other and back.
 */
import { dayAfter, dayLabel } from './dates.ts';

export type DayPart = 'all' | 'morning' | 'afternoon' | 'other';

/** From one hour to another, as an <input type="time"> writes them: "14:00". */
export interface Hours {
	from: string;
	to: string;
}

export interface DayPlan extends Hours {
	day: string;
	part: DayPart;
	/** The hours of that day the person cannot. */
	except: Hours[];
	note: string;
}

/** What the API takes, and gives back without "exceto": the periods are then already cut. */
export interface Availability {
	periodos: { inicio: string; fim: string; nota?: string | null }[];
	exceto?: { inicio: string; fim: string }[];
}

export const DAY_PARTS: { part: DayPart; label: string }[] = [
	{ part: 'all', label: 'Dia todo' },
	{ part: 'morning', label: 'Manhã' },
	{ part: 'afternoon', label: 'Tarde' },
	{ part: 'other', label: 'Outro horário' }
];

const MIDDAY = '12:00';
/** The end of the day. On a clock it reads 00:00, which is what a person types. */
const MIDNIGHT = '24:00';

export function newDay(day: string): DayPlan {
	return { day, part: 'all', from: '', to: '', except: [], note: '' };
}

/** The hours a day covers, before the exceptions. */
function hoursOf(plan: DayPlan): Hours {
	switch (plan.part) {
		case 'all':
			return { from: '00:00', to: MIDNIGHT };
		case 'morning':
			return { from: '00:00', to: MIDDAY };
		case 'afternoon':
			return { from: MIDDAY, to: MIDNIGHT };
		case 'other':
			return { from: plan.from, to: endOfDay(plan.to) };
	}
}

function endOfDay(time: string): string {
	return time === '00:00' ? MIDNIGHT : time;
}

function isComplete({ from, to }: Hours): boolean {
	return from !== '' && to !== '' && from < endOfDay(to);
}

/** An exception opened and left blank says nothing. */
function isBlank({ from, to }: Hours): boolean {
	return from === '' && to === '';
}

/** What is still wrong, in words for the person, or null. */
export function availabilityProblem(plans: DayPlan[]): string | null {
	for (const plan of plans) {
		if (!isComplete(hoursOf(plan))) return `${dayLabel(plan.day)}: diga de que horas até que horas.`;
		if (plan.except.some((hours) => !isBlank(hours) && !isComplete(hours))) {
			return `${dayLabel(plan.day)}: complete o horário em que você não pode.`;
		}
	}
	return null;
}

/** The answer for the API. Hours only half filled in are left out: availabilityProblem() names them. */
export function toAvailability(plans: DayPlan[]): Availability | null {
	const period = (day: string, { from, to }: Hours) => ({
		inicio: `${day} ${from}`,
		fim: endOfDay(to) === MIDNIGHT ? `${dayAfter(day)} 00:00` : `${day} ${to}`
	});
	const complete = plans.filter((plan) => isComplete(hoursOf(plan)));
	if (complete.length === 0) return null;
	return {
		periodos: complete.map((plan) => ({ ...period(plan.day, hoursOf(plan)), nota: plan.note.trim() || null })),
		exceto: complete.flatMap((plan) => plan.except.filter(isComplete).map((hours) => period(plan.day, hours)))
	};
}

/**
 * From saved periods back to days. The hours between two periods of one day
 * are an exception: "8 to 12 and 14 to 18" is "8 to 18, except 12 to 14".
 */
export function fromAvailability({ periodos }: Availability, days: string[]): DayPlan[] {
	return days.flatMap((day) => {
		const start = `${day} 00:00`;
		const end = `${dayAfter(day)} 00:00`;
		const pieces = periodos
			.map((p) => ({ from: p.inicio.slice(0, 16).replace('T', ' '), to: p.fim.slice(0, 16).replace('T', ' '), note: p.nota ?? '' }))
			.filter((p) => p.from < end && p.to > start)
			// One period may cover several days: only this day's piece of it.
			.map((p) => ({ from: p.from < start ? '00:00' : p.from.slice(11), to: p.to >= end ? MIDNIGHT : p.to.slice(11), note: p.note }))
			.sort((a, b) => (a.from < b.from ? -1 : 1));
		if (pieces.length === 0) return [];

		const from = pieces[0].from;
		const to = pieces[pieces.length - 1].to;
		const except = pieces
			.slice(1)
			.map((piece, i) => ({ from: pieces[i].to, to: piece.from }))
			.filter((hours) => hours.from < hours.to);
		const part: DayPart =
			from === '00:00' && to === MIDNIGHT ? 'all' : from === '00:00' && to === MIDDAY ? 'morning' : from === MIDDAY && to === MIDNIGHT ? 'afternoon' : 'other';
		return [
			{
				day,
				part,
				from: part === 'other' ? from : '',
				to: part === 'other' ? (to === MIDNIGHT ? '00:00' : to) : '',
				except,
				note: [...new Set(pieces.map((piece) => piece.note).filter((note) => note !== ''))].join('; ')
			}
		];
	});
}

/** "sex., 19/03: dia todo, menos das 14:00 às 15:00 (chego de ônibus)" */
export function describeDay(plan: DayPlan): string {
	const hours = ({ from, to }: Hours) => `das ${from} às ${to}`;
	const what = plan.part === 'other' ? hours(plan) : DAY_PARTS.find(({ part }) => part === plan.part)!.label.toLowerCase();
	const less = plan.except.filter(isComplete).map((exception) => `, menos ${hours(exception)}`);
	return `${dayLabel(plan.day)}: ${what}${less.join('')}${plan.note.trim() === '' ? '' : ` (${plan.note.trim()})`}`;
}
