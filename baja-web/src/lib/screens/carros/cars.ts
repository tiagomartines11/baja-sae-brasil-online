/** What the screens of an event's cars work out. No drawing and no requests. */
import type { CarHistoryLine, CarSave, CarTeam, EventCar, FilledCar, NewCar } from '#lib/api/appClient.ts';
import { STATES } from '#lib/screens/equipes/forms.ts';
import type { TeamChoice } from '#lib/screens/equipes/registry.ts';

export const HIGHEST_NUMBER = 999;

export const ABROAD = 'EX';

/** The states a car may have, and the one it has: old cars may have something else, which stays until somebody changes it. */
export const stateOptions = (stored: string | null) => [...STATES, ABROAD, ...(stored === null || stored === ABROAD || STATES.includes(stored) ? [] : [stored])];

// ---- The form of one car --------------------------------------------------------

const TEXTS = ['name', 'short_name', 'school', 'short_school', 'city', 'state'] as const;
type TextField = (typeof TEXTS)[number];

/** The fields as the page holds them: '' is what the API calls null. */
export interface CarForm extends Record<TextField, string> {
	number: number | null;
	team_id: number | null;
	present: boolean;
	disqualified: boolean;
}

type Start = Pick<FilledCar, 'number' | 'team_id' | TextField>;

export const EMPTY: Start = { number: null, name: '', short_name: null, school: null, short_school: null, city: null, state: null, team_id: null };

const texts = (car: Start) => Object.fromEntries(TEXTS.map((field) => [field, car[field] ?? ''])) as Record<TextField, string>;

export const carForm = (car: Start & Partial<Pick<EventCar, 'present' | 'disqualified'>>): CarForm => ({
	...texts(car),
	number: car.number,
	team_id: car.team_id,
	present: car.present ?? true,
	disqualified: car.disqualified ?? false
});

const orNull = (text: string) => (text === '' ? null : text);

/** Text goes as it is on the page: PHP cleans it, and accepts whatever was already stored. */
const values = (form: CarForm) => ({
	name: form.name,
	short_name: orNull(form.short_name),
	school: orNull(form.school),
	short_school: orNull(form.short_school),
	city: orNull(form.city),
	state: orNull(form.state),
	team_id: form.team_id,
	present: form.present
});

/** "number" is 0 when none was typed: PHP then says what to do beside the field, as with any other problem. */
export const newCar = (form: CarForm): NewCar => ({ number: form.number ?? 0, ...values(form) });

export const carSave = (form: CarForm, reason: string): Omit<CarSave, 'version'> => ({ ...values(form), name: orNull(form.name), disqualified: form.disqualified, reason: orNull(reason.trim()) });

/** What a car of this team starts from: one of its last event, better one whose number is free here. */
export function startOf(team: CarTeam, taken: ReadonlySet<number>): FilledCar {
	const isFree = ({ number }: FilledCar) => number !== null && !taken.has(number);
	const last = team.last_cars.find(isFree);
	// Its number is somebody else's here: the person chooses one.
	return last ?? { ...team.last_cars[0]!, number: null };
}

/**
 * The form after another team is chosen. What the person typed stays: only
 * what is empty, or still as the last choice filled it, is replaced.
 */
export function refilled(form: CarForm, before: Start, now: Start): CarForm {
	const [was, is] = [carForm(before), carForm(now)];
	const result = { ...form, team_id: now.team_id };
	for (const field of TEXTS) if (form[field] === '' || form[field] === was[field]) result[field] = is[field];
	if (form.number === null || form.number === was.number) result.number = is.number;
	return result;
}

export const teamChoices = (teams: CarTeam[]): (CarTeam & TeamChoice)[] =>
	teams.map((team) => {
		const school = team.campus === null ? team.school : `${team.school}, campus ${team.campus}`;
		return { ...team, school, text: [team.name, school, team.city].join(' ') };
	});

// ---- Adding many ------------------------------------------------------------------

/** A car of the other event, and what the person decided about it here. */
export interface Row {
	/** Its place in the other event's list: it never changes. */
	id: number;
	car: FilledCar;
	number: number | null;
	isChosen: boolean;
	/** Says that the team, or a car just like it, is here already. */
	note: string;
}

/** All chosen, but for those that seem to be here already. */
export function rowsToRepeat(cars: FilledCar[], here: EventCar[]): Row[] {
	return cars.map((car, id) => {
		const same = here.find((one) => (car.team_id === null ? one.number === car.number && one.name === car.name : one.team_id === car.team_id));
		return { id, car, number: car.number, isChosen: same === undefined, note: same === undefined ? '' : car.team_id === null ? 'Já está neste evento' : `A equipe já tem o carro ${same.number}` };
	});
}

/** What is wrong with the number of each chosen row, by its id. */
export function numberProblems(rows: Row[], here: EventCar[]): Map<number, string> {
	const names = new Map(here.map(({ number, name }) => [number, name]));
	const times = new Map<number | null, number>();
	const chosen = rows.filter(({ isChosen }) => isChosen);
	for (const { number } of chosen) times.set(number, (times.get(number) ?? 0) + 1);
	const problems = new Map<number, string>();
	for (const { id, number } of chosen) {
		if (number === null || !Number.isInteger(number) || number < 1 || number > HIGHEST_NUMBER) problems.set(id, `Use um número de 1 a ${HIGHEST_NUMBER}`);
		else if (names.has(number)) problems.set(id, `Já é de ${names.get(number) ?? 'outro carro'}`);
		else if (times.get(number)! > 1) problems.set(id, 'Repetido nesta lista');
	}
	return problems;
}

export const carsToAdd = (rows: Row[]): NewCar[] => rows.filter(({ isChosen }) => isChosen).map(({ car, number }) => newCar({ ...carForm(car), number }));

/** PHP answers "3.number" for the fourth car sent. Gives each problem to its row, by the row's id. */
export function problemsByRow(wrong: Record<string, string>, rows: Row[]): Map<number, string> {
	const sent = rows.filter(({ isChosen }) => isChosen);
	const problems = new Map<number, string>();
	for (const [field, message] of Object.entries(wrong)) {
		const row = sent[Number(/^(\d+)\./.exec(field)?.[1] ?? NaN)];
		if (row !== undefined) problems.set(row.id, [problems.get(row.id), message].filter(Boolean).join(' '));
	}
	return problems;
}

// ---- The history --------------------------------------------------------------------

export function carActionText({ action, team }: CarHistoryLine): string {
	switch (action) {
		case 'criar':
			return 'adicionou o carro';
		case 'apagar':
			return 'apagou o carro';
		case 'desvincular':
			return `desligou o carro da equipe ${team ?? ''}`.trim();
		case 'vincular':
		case 'importar':
			return `ligou o carro à equipe ${team ?? ''}`.trim();
		default:
			return 'mudou os dados';
	}
}

export const countText = (count: number, one: string, many: string) => `${count} ${count === 1 ? one : many}`;
