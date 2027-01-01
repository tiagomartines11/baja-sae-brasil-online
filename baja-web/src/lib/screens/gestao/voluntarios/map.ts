/**
 * What "Mapa", "Dia" and "Pessoas" say about who works where (BAJAAPP-176).
 * The three show one answer of the server in three ways, so everything they
 * say is decided here, once.
 *
 * HOW MANY PEOPLE THERE ARE is counted by the server (AllocationCell), and is
 * the same number for HR, for who leads the activity and for everybody else. An
 * extra person fills an empty place. Nothing here counts it again.
 *
 * An AREA is an activity with nothing above it: "Projeto", with "Suspensão" and
 * "Freio" under it.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { activitiesOf, dayOf, lineOf, linesOf, placeTarget, type AllocatedPerson, type Allocation, type AllocationChange, type AllocationLine } from './allocation.ts';
import { counted } from './rounds.ts';

type Schemas = components['schemas'];
export type AllocationMap = Schemas['AllocationMap'];
export type AllocationCell = Schemas['AllocationCell'];
export type PersonSummary = Schemas['PersonSummary'];

// ---- Areas ------------------------------------------------------------------

export interface Area {
	id: number;
	name: string;
	/** From 1 to 8, by its order in the event, so an area has the same colour on every page. 0: no colour of its own, from the ninth on. */
	colour: number;
}

const COLOURS = 8;
/** @param order its place among the areas of the event, from 0 */
export const colourOf = (order: number) => (order < COLOURS ? order + 1 : 0);

/** The area of each activity, by the number of the activity. They come in the order of the tree, so the area is the last one of the first level before it. */
export function areasOf(activities: Allocation['activities']): Map<number, Area> {
	const areas = new Map<number, Area>();
	let area: Area | null = null;
	let order = 0;
	for (const { id, name, level } of activities) {
		if (level === 0 || area === null) area = { id, name, colour: colourOf(order++) };
		areas.set(id, area);
	}
	return areas;
}

// ---- A cell: one activity on one day ------------------------------------------

/** How full, for the colour. The words say it too: nobody has to see the colour. */
export type Fullness = 'none' | 'full' | 'few' | 'quarter' | 'third' | 'over';

/** "−2 · 4/6", "✓ 4/4", "+1 · 5/4", "4/4, falta 1 juiz". `spoken` is for a screen reader. */
export interface CellWords {
	/** The short part, in big letters. */
	main: string;
	rest: string;
	spoken: string;
	fullness: Fullness;
}

const missingWords = (missing: AllocationCell['missing']) => (missing.length === 0 ? '' : `falta ${missing.map(({ count, what }) => `${count} ${what}`).join(' e ')}`);
/** People on the default activity of the day. Nobody asked for a number of them, so they are never too many. */
export const defaultWords = ({ default: people }: Pick<AllocationCell, 'default'>) => (people === 0 ? '' : `${people} no padrão`);

export function cellWords(cell: AllocationCell | undefined): CellWords {
	if (cell === undefined || (cell.asked === 0 && cell.people === 0)) {
		const standard = cell === undefined ? '' : defaultWords(cell);
		return { main: standard === '' ? '–' : String(cell?.default), rest: standard === '' ? '' : 'no padrão', spoken: standard || 'nada pedido', fullness: 'none' };
	}
	const { people, asked, missing } = cell;
	const standard = defaultWords(cell);
	const spoken = [cell.text ?? '', standard].filter((part) => part !== '').join(', ');
	const rest = (numbers: string) => [[numbers, missingWords(missing)].filter((part) => part !== '').join(', '), standard].filter((part) => part !== '').join(' · ');
	if (asked === 0) return { main: `+${people}`, rest: rest('sem pedido'), spoken, fullness: 'over' };
	const numbers = `${people}/${asked}`;
	if (people > asked) return { main: `+${people - asked}`, rest: rest(numbers), spoken, fullness: 'over' };
	if (people < asked) {
		const part = (asked - people) / asked;
		return { main: `−${asked - people}`, rest: rest(numbers), spoken, fullness: part >= 1 / 3 ? 'third' : part >= 1 / 4 ? 'quarter' : 'few' };
	}
	// The number is right, and somebody who was asked for is not among them: not complete.
	return missing.length > 0 ? { main: numbers, rest: rest(''), spoken, fullness: 'few' } : { main: '✓', rest: rest(numbers), spoken, fullness: 'full' };
}

/** Somebody is missing here, in number or of the kind that was asked for. */
export const isShort = (cell: AllocationCell | undefined) => cell !== undefined && (cell.people < cell.asked || cell.missing.length > 0);
/** For sorting a column: the emptiest first. Nothing asked for: null, and at the end. */
export const balanceOf = (cell: AllocationCell | undefined) => (cell === undefined || cell.asked === 0 ? null : cell.people - cell.asked - (cell.missing.length > 0 ? 0.5 : 0));

// ---- The rows of the map --------------------------------------------------------

export interface MapRow {
	id: number;
	name: string;
	area: Area;
	/** By day; '' for reports. */
	cells: Map<string, AllocationCell>;
}
export const keyOf = (day: string | null) => day ?? '';

/** Each activity with something on some day, in the order of the tree. */
export function rowsOf({ activities, cells }: Pick<Allocation, 'activities' | 'cells'>): MapRow[] {
	const areas = areasOf(activities);
	const byActivity = new Map<number, MapRow['cells']>();
	for (const cell of cells) byActivity.set(cell.activity, (byActivity.get(cell.activity) ?? new Map()).set(keyOf(cell.day), cell));
	return activities.flatMap(({ id, name }) => {
		const [area, own] = [areas.get(id), byActivity.get(id)];
		return area === undefined || own === undefined ? [] : [{ id, name, area, cells: own }];
	});
}

/** The rows under the name of their area. */
export function byArea<Row extends { area: Area }>(rows: Row[]): { area: Area; rows: Row[] }[] {
	const groups: { area: Area; rows: Row[] }[] = [];
	for (const row of rows) {
		const last = groups[groups.length - 1];
		if (last?.area.id === row.area.id) last.rows.push(row);
		else groups.push({ area: row.area, rows: [row] });
	}
	return groups;
}

// ---- A whole day ---------------------------------------------------------------

export interface DayTotal {
	/** Places the demand asks for. A place of two activities is one place. */
	asked: number;
	missing: number;
	/** Places with somebody, and not with who was asked for: "4/4, falta 1 juiz". */
	wrong: number;
	/** People who can come and have nothing to do. */
	free: number;
}

/** The sum of a day. Extra people fill empty places here too, each in their own activity. */
export function dayTotal(board: Pick<Allocation, 'lines' | 'cells' | 'people'>, day: string | null): DayTotal {
	const lines = board.lines.filter((line) => line.day === day && line.kind !== 'default');
	const open = lines.filter(({ kind, is_closed }) => kind === 'asked' && !is_closed).map((line) => ({ activities: line.activities.map(({ id }) => id), places: line.places ?? 0, missing: line.missing }));
	for (const line of lines.filter(({ kind, is_closed }) => kind === 'extra' || is_closed)) {
		for (let person = 0; person < line.placed.length; person++) {
			const empty = open.find(({ missing, activities }) => missing > 0 && line.activities.some(({ id }) => activities.includes(id)));
			if (empty !== undefined) empty.missing--;
		}
	}
	const sum = (numbers: number[]) => numbers.reduce((all, number) => all + number, 0);
	const right = board.cells.filter((cell) => cell.day === day && cell.asked > 0 && cell.people >= cell.asked);
	return {
		asked: sum(open.map(({ places }) => places)),
		missing: sum(open.map(({ missing }) => missing)),
		wrong: sum(right.flatMap(({ missing }) => missing.map(({ count }) => count))),
		free: day === null ? 0 : freeOn(board, day).length
	};
}

/** The head of a day: "−6", "✓". */
export function dayWords({ asked, missing, wrong }: DayTotal): { main: string; rest: string } {
	if (asked === 0) return { main: '–', rest: 'nada pedido' };
	const rest = `${asked - missing}/${asked}`;
	if (missing > 0) return { main: `−${missing}`, rest };
	return wrong > 0 ? { main: rest, rest: wrong === 1 ? 'falta 1 pessoa certa' : `faltam ${wrong} pessoas certas` } : { main: '✓', rest };
}
/** Under the button of a day, where there is room for a few words. */
export function dayLineOf(total: DayTotal): string {
	if (total.asked === 0) return 'sem demanda';
	if (total.missing > 0) return total.missing === 1 ? 'falta 1' : `faltam ${total.missing}`;
	return total.wrong > 0 ? 'falta a pessoa certa' : 'completo';
}

/** Who has something to do that day. */
export const busyOn = (board: Pick<Allocation, 'lines'>, day: string | null): Set<number> => new Set(board.lines.filter((line) => line.day === day).flatMap(({ placed }) => placed.map(({ person }) => person)));

/** Who can come that day and has nothing to do, in the order of the list. */
export const freeOn = (board: Pick<Allocation, 'lines' | 'people'>, day: string | null): AllocatedPerson[] => {
	const busy = busyOn(board, day);
	return board.people.filter((person) => !busy.has(person.id) && person.free.some((free) => free.day === day));
};

/**
 * A newer list of who could go, in the order HR is reading. It comes when they
 * may be about to press the next name, so nobody in it changes place, and
 * whoever is new goes to the end.
 */
export function inTheOrderOf<One extends { person: number }>(before: readonly One[], now: readonly One[]): One[] {
	const places = new Map(before.map(({ person }, place) => [person, place]));
	const placeOf = ({ person }: One) => places.get(person) ?? before.length;
	return now.toSorted((one, other) => placeOf(one) - placeOf(other));
}

// ---- What somebody asked for ------------------------------------------------------

/** Who asked for what, by person. */
export const askedBy = ({ asked }: Pick<AllocationMap, 'asked'>) => new Map(asked.map(({ person, activities }) => [person, activities]));

/** The area of their first choice, or null: they asked for nothing. */
export const firstArea = (asked: number[] | undefined, areas: Map<number, Area>): Area | null => (asked === undefined ? null : (areas.get(asked[0]) ?? null));

/**
 * "pediu Projeto", beside somebody who works outside every area they asked for.
 * '' for everybody else, and on the default activity: that is where whoever has
 * nothing goes, and nobody chose it for them.
 */
export function outsideWords(line: AllocationLine | null, asked: number[] | undefined, areas: Map<number, Area>): string {
	const first = firstArea(asked, areas);
	if (line === null || line.kind === 'default' || first === null) return '';
	const wanted = new Set(asked?.map((activity) => areas.get(activity)?.id));
	return line.activities.some(({ id }) => wanted.has(areas.get(id)?.id)) ? '' : `pediu ${first.name}`;
}

// ---- "Pessoas" ---------------------------------------------------------------------

export const PEOPLE_FILTERS = [
	{ value: 'todos', text: 'Todos' },
	{ value: 'livres', text: 'Livres em algum dia' },
	{ value: 'sem_lugar', text: 'Sem lugar nenhum' },
	{ value: 'fora', text: 'Fora da área que pediram' },
	{ value: 'incompletos', text: 'Falta completar o cadastro' }
] as const;
export type PeopleFilter = (typeof PEOPLE_FILTERS)[number]['value'];

export interface PersonRow {
	person: AllocatedPerson;
	/** The name of the area they asked for first, or null. */
	asked: string | null;
	days: { day: string | null; text: string; line: AllocationLine | null; canCome: boolean; area: Area | null; /** "pediu Projeto", or ''. */ outside: string }[];
	/** On how many days they have something to do. */
	busy: number;
}

export function peopleRows({ board, asked }: Pick<AllocationMap, 'board' | 'asked'>): PersonRow[] {
	const areas = areasOf(board.activities);
	const wanted = askedBy({ asked });
	const days = board.days.length === 0 ? [null] : board.days;
	return board.people.map((person) => {
		const theirs = wanted.get(person.id);
		const shown = days.map((day) => {
			const now = dayOf(board, person, day);
			return { day, ...now, area: now.line === null ? null : (areas.get(now.line.activities[0].id) ?? null), outside: outsideWords(now.line, theirs, areas) };
		});
		return { person, asked: firstArea(theirs, areas)?.name ?? null, days: shown, busy: shown.filter(({ line }) => line !== null).length };
	});
}

export function isInFilter({ person, days, busy }: PersonRow, filter: PeopleFilter): boolean {
	if (filter === 'livres') return days.some(({ line, canCome }) => line === null && canCome);
	if (filter === 'sem_lugar') return busy === 0;
	if (filter === 'fora') return days.some(({ outside }) => outside !== '');
	return filter === 'todos' || person.included?.must_complete === true;
}

/** What a column of "Pessoas" sorts by. null is at the end: who has no rank, who asked for nothing, who cannot come. */
export function personValue({ person, asked, days, busy }: PersonRow, column: string): string | number | null {
	if (column === 'name') return person.name;
	if (column === 'role') return person.role;
	if (column === 'asked') return asked;
	if (column === 'busy') return busy;
	const day = days.find((one) => keyOf(one.day) === column || (one.day === null && column === 'place'));
	return day === undefined || !day.canCome ? null : day.text;
}

// ---- "Dia" ----------------------------------------------------------------------------

export interface DaySection {
	key: string;
	name: string;
	area: Area | null;
	isDefault: boolean;
	lines: AllocationLine[];
	/** Null for a place of two activities, which counts in each of them. */
	cell: AllocationCell | null;
	/** Empty places still to fill, by line. An extra person already filled some. */
	empty: Map<number, number>;
}

/** The places of a day, one box for each activity, in the order of the areas. The default one comes last. */
export function sectionsOf(board: Pick<Allocation, 'activities' | 'cells' | 'lines'>, day: string | null): DaySection[] {
	const areas = areasOf(board.activities);
	const order = new Map(board.activities.map(({ id }, place) => [id, place]));
	const sections = new Map<string, DaySection>();
	for (const line of linesOf(board, day)) {
		const isDefault = line.kind === 'default';
		const key = `${isDefault ? 'default ' : ''}${line.activities.map(({ id }) => id).join(' ')}`;
		const section = sections.get(key) ?? {
			key, name: activitiesOf(line), area: areas.get(line.activities[0].id) ?? null, isDefault, lines: [], empty: new Map<number, number>(),
			cell: isDefault || line.activities.length > 1 ? null : (board.cells.find((cell) => cell.day === day && cell.activity === line.activities[0].id) ?? null)
		};
		section.lines.push(line);
		sections.set(key, section);
	}
	for (const section of sections.values()) {
		// How many are still missing in all: fewer than the lines say, when somebody is there on an extra place.
		let left = section.cell === null ? Infinity : Math.max(0, section.cell.asked - section.cell.people);
		for (const line of section.lines) {
			const empty = line.kind === 'asked' && !line.is_closed ? Math.min(line.missing, left) : 0;
			left -= empty;
			section.empty.set(line.id, empty);
		}
	}
	const placeOf = ({ isDefault, lines }: DaySection) => (isDefault ? Infinity : (order.get(lines[0].activities[0].id) ?? Infinity));
	return [...sections.values()].sort((a, b) => (placeOf(a) === placeOf(b) ? a.name.localeCompare(b.name, 'pt-BR') : placeOf(a) - placeOf(b)));
}

/** "vaga", "2 vagas": what an empty place says. */
export const emptyWords = (empty: number) => counted(empty, 'vaga', 'vagas');

/** Somebody HR picked up is put down on this place. Null: they are there already. */
export function changeTo(board: Pick<Allocation, 'lines' | 'hours'>, person: number, line: AllocationLine): AllocationChange | null {
	const now = lineOf(board, person, line.day);
	if (now?.id === line.id) return null;
	const to = placeTarget(line, board.hours);
	return now === undefined ? { kind: 'place', person, to } : { kind: 'move', person, line: now.id, to };
}

// ---- The card of a person -----------------------------------------------------------------

export interface SummaryDay {
	day: string | null;
	/** "Projeto", "Livre" or "Não pode vir". */
	text: string;
	hours: string;
}

/** Each day of the event, and what somebody does on it. @param wasIncluded HR put them there, and nobody asked when they can come */
export function summaryDays({ days, places, free }: Pick<PersonSummary, 'days' | 'places' | 'free'>, wasIncluded = false): SummaryDay[] {
	const ofPlace = ({ day, from, to, activities, is_default }: PersonSummary['places'][number]): SummaryDay => ({
		day, text: `${activities.join(' ou ')}${is_default ? ' (padrão do dia)' : ''}`, hours: from === null || to === null ? '' : `${from} às ${to}`
	});
	if (days.length === 0) return places.map(ofPlace);
	return days.flatMap((day) => {
		const theirs = places.filter((place) => place.day === day).map(ofPlace);
		return theirs.length > 0 ? theirs : [{ day, text: free.some((one) => one.day === day) ? 'Livre' : free.length === 0 && (wasIncluded || places.length === 0) ? 'Não disse se pode' : 'Não pode vir', hours: '' }];
	});
}
