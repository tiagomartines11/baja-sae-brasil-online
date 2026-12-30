/**
 * Who came to work, in words (BAJAAPP-154): what one row says, and how many
 * are left. What the server has and what still is only on this phone are two
 * things, and a row always says which one it shows.
 *
 * Nobody marked it is "Não conferido". It is never "faltou".
 */
import type { components } from '#lib/api/app-api.d.ts';
import type { Held, Known } from '#lib/attendance/outbox.svelte.ts';
import type { Mark, Pending, Place } from '#lib/attendance/pendingMarks.ts';
import { sortRows } from '#lib/components/sorting.svelte.ts';
import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
import type { MyDemand } from './demand.ts';

export type AttendanceDay = components['schemas']['AttendanceDay'];
export type AttendanceRounds = components['schemas']['AttendanceRounds'];
export type Attendee = AttendanceDay['activities'][number]['people'][number];

export const MARKS: { mark: Mark; name: string }[] = [
	{ mark: 'came', name: 'Veio' },
	{ mark: 'part', name: 'Parte do dia' },
	{ mark: 'absent', name: 'Não veio' }
];
export const markName = (mark: Mark | null) => MARKS.find((one) => one.mark === mark)?.name ?? 'Sem marca';

// ---- One row ----------------------------------------------------------------

export interface Row {
	place: Place;
	person: Attendee;
	/** What is shown as chosen. */
	mark: Mark | null;
	/** What the server has, as far as we know. */
	onServer: Mark | null;
	/** phone: on the way. choose: somebody else marked something else. refused: it cannot be saved. */
	state: 'none' | 'saved' | 'phone' | 'choose' | 'refused';
	by: string | null;
	at: string | null;
	/** For "choose": mine is waiting.mark. */
	theirs: Known | null;
	waiting: Pending | null;
}

/**
 * @param askedAt when the list was asked for, as performance.now(). What the server said of a mark after that is newer than the list
 */
export function rowOf(place: Place, person: Attendee, askedAt: number, about: { waiting?: Pending; answer?: Known; held?: Held }): Row {
	const { waiting = null, held } = about;
	const { mark: onServer, by, at } = about.answer !== undefined && about.answer.heard > askedAt ? about.answer : person;
	const row = { place, person, onServer, by, at, waiting, theirs: null };
	if (waiting === null) return { ...row, mark: onServer, state: onServer === null ? 'none' : 'saved' };
	if (held === undefined) return { ...row, mark: waiting.mark, state: 'phone' };
	// Until they choose, only the server's one counts.
	return held.kind === 'choose' ? { ...row, mark: held.theirs.mark, state: 'choose', theirs: held.theirs } : { ...row, mark: onServer, state: 'refused' };
}

/** The line under the name. It never says "salvo" about something that is not. */
export function rowStatus({ state, by, at }: Row, isOffline: boolean): string {
	if (state === 'none') return 'Não conferido';
	if (state === 'phone') return isOffline ? 'Só neste aparelho' : 'Salvando…';
	if (state === 'choose') return 'Já havia outra marca. Qual fica?';
	if (state === 'refused') return 'Não foi salvo';
	return [by === null ? 'Salvo' : `Salvo por ${by}`, at === null ? null : momentLabel(at)].filter((part) => part !== null).join(', ');
}

/** The same row for who only reads: "Veio. Marcado por ana, 18/03 às 09:10". */
export function rowReading({ mark, by, at }: Pick<Row, 'mark' | 'by' | 'at'>): string {
	if (mark === null) return 'Não conferido';
	const who = [by === null ? null : `por ${by}`, at === null ? null : momentLabel(at)].filter((part) => part !== null).join(', ');
	return `${markName(mark)}${who === '' ? '' : `. Marcado ${who}`}`;
}

/** "08:00 às 12:00 e 14:00 às 18:00" */
export const hoursLine = ({ hours }: Pick<Attendee, 'hours'>) => hours.map(({ from, to }) => `${from} às ${to}`).join(' e ');

// ---- Counting ---------------------------------------------------------------

export interface Count {
	people: number;
	came: number;
	part: number;
	absent: number;
	unmarked: number;
}
export function countOf(rows: Row[]): Count {
	const having = (mark: Mark | null) => rows.filter((row) => row.mark === mark).length;
	return { people: rows.length, came: having('came'), part: having('part'), absent: having('absent'), unmarked: having(null) };
}

/** Under the button of a day. */
export function dayText({ people, unmarked }: Pick<Count, 'people' | 'unmarked'>, isFuture: boolean): string {
	if (people === 0) return 'ninguém';
	if (isFuture) return people === 1 ? '1 pessoa' : `${people} pessoas`;
	return unmarked === 0 ? 'conferido' : unmarked === 1 ? 'falta 1' : `faltam ${unmarked}`;
}

/** The button for everybody at once. */
export const restLabel = (left: number) => (left === 0 ? 'Todos conferidos' : left === 1 ? 'Marcar o que falta como Veio' : `Marcar os ${left} que faltam como Veio`);

export interface ActivityRows {
	id: number;
	name: string;
	/** False for who only reads: the marks are text, and there is no button. */
	mayMark: boolean;
	rows: Row[];
	count: Count;
}
/** What HR reads first comes first: on a phone the last columns are beyond the edge. */
export const COLUMNS: { code: keyof Count; label: string }[] = [
	{ code: 'unmarked', label: 'Não conferido' },
	{ code: 'absent', label: 'Não veio' },
	{ code: 'part', label: 'Parte do dia' },
	{ code: 'came', label: 'Veio' },
	{ code: 'people', label: 'Pessoas' }
];
export const sortActivities = (activities: ActivityRows[], sort: string) => sortRows(activities, sort, ({ name, count }, column) => (column === 'name' ? name : count[column as keyof Count]));

// ---- The line that is always on the page ------------------------------------

const marks = (count: number) => (count === 1 ? '1 marca' : `${count} marcas`);
export interface BarState {
	unsent: number;
	held: number;
	status: 'saved' | 'waiting' | 'sending' | 'offline';
	/** Their session ended, or somebody else logged in. */
	hasNoSession: boolean;
	isKept: boolean;
	/** "14:32" */
	savedAt: string | null;
}
export function barLine({ unsent, held, status, hasNoSession, isKept, savedAt }: BarState): { text: string; action: 'login' | 'retry' | 'held' | null; isWarning: boolean } {
	const one = unsent === 1;
	if (unsent > 0 && hasNoSession) return { text: `${marks(unsent)} só neste aparelho. Entre de novo para enviar.`, action: 'login', isWarning: true };
	if (unsent > 0 && !isKept) return { text: `${marks(unsent)} não ${one ? 'salva' : 'salvas'}. Não feche esta página: este aparelho não guarda marcas.`, action: status === 'offline' ? 'retry' : null, isWarning: true };
	if (unsent > 0 && status === 'offline') return { text: `Sem conexão: ${marks(unsent)} só neste aparelho. ${one ? 'Vai sozinha' : 'Vão sozinhas'} quando ela voltar.`, action: 'retry', isWarning: true };
	if (unsent > 0) return { text: `Salvando ${marks(unsent)}…`, action: null, isWarning: false };
	if (held > 0) return { text: held === 1 ? '1 marca não foi salva e precisa de você.' : `${held} marcas não foram salvas e precisam de você.`, action: 'held', isWarning: true };
	return { text: savedAt === null ? 'Cada marca é salva na hora.' : `Tudo salvo às ${savedAt}.`, action: null, isWarning: false };
}

// ---- The leader's page ------------------------------------------------------

export type Led = { id: number; name: string; event_name: string; from: string; to: string; /** Null once the event is over. */ mine: MyDemand['rounds'][number] | null; /** They may mark until this day. Null: not now. */ until: string | null; canMark: boolean };

/**
 * Two lists in one: where they lead something, and where they may mark who
 * came. An event that is over is only in the second. Who is of HR may mark in
 * every event; here only the ones they lead are wanted.
 */
export function ledRounds({ rounds }: MyDemand, attendance: AttendanceRounds): Led[] {
	const led = rounds.map((mine): Led => {
		const marking = attendance.rounds.find(({ id }) => id === mine.id);
		return { ...pick(mine), mine, until: marking?.until ?? null, canMark: marking !== undefined };
	});
	const over = attendance.rounds.filter(({ id, until }) => until !== null && !rounds.some((mine) => mine.id === id));
	return [...over.map((round): Led => ({ ...pick(round), mine: null, until: round.until, canMark: true })), ...led];
}
const pick = ({ id, name, event_name, from, to }: AttendanceRounds['rounds'][number] | MyDemand['rounds'][number]) => ({ id, name, event_name, from: from ?? '', to: to ?? '' });
