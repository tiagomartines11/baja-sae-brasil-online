/**
 * What the manager's screen works out from the queue.
 *
 * TWO PEOPLE MANAGE THE SAME DOOR, each on a phone, and teams change the queue
 * too. So the queue changes while a finger is on its way to a button. The
 * rule for everything here: what the buttons act on never changes by itself.
 * When somebody else changed it, its buttons turn off where they are, the
 * screen says what happened, and the person goes on when they have read it.
 */
import type { ManagedQueue, QueueChange, QueueStatus } from '#lib/api/appClient.ts';

export type Content = NonNullable<ManagedQueue['content']>;
export type ManagedNumber = Content['numbers'][number];

// ---- The next one -----------------------------------------------------------

export interface NextPanel {
	/** The number on the panel, or null when nobody is waiting. */
	shown: ManagedNumber | null;
	/** False when it is not the next one any more: the buttons are off. */
	isNext: boolean;
}

/** @param held the number on the panel until now; null when there was none, or to move on */
export function nextPanel(held: number | null, numbers: ManagedNumber[]): NextPanel {
	const next = numbers.find((number) => number.status === 'waiting') ?? null;
	const shown = held === null ? next : (numbers.find(({ number }) => number === held) ?? next);
	return { shown, isNext: shown !== null && shown.number === next?.number };
}

/** The line of the history that explains why the number on the panel is not the next one. */
export function whyNotNext(shown: ManagedNumber, { numbers, history }: Content): QueueChange | null {
	// Either something happened to it, or one before it came back to the line.
	const about = shown.status === 'waiting' ? numbers.find((number) => number.status === 'waiting')?.number : shown.number;
	return lastChangeOf(about ?? shown.number, history);
}

export function lastChangeOf(number: number, history: QueueChange[]): QueueChange | null {
	return history.find((change) => change.number === number) ?? null;
}

// ---- At the door --------------------------------------------------------------

/** How many places the screen always has at the door. */
export const DOOR_PLACES = 2;

/**
 * Gives each car at the door a place and leaves it there. When one leaves,
 * its place stays, and the next car called takes it. So no card moves up
 * under a finger that was going for another one.
 *
 * @param places the number in each place until now; one that left is still in it
 */
export function keepPlaces(places: (number | null)[], atDoor: number[]): (number | null)[] {
	const next = [...places];
	while (next.length < DOOR_PLACES) next.push(null);
	for (const number of atDoor) {
		if (next.includes(number)) continue;
		const free = next.findIndex((held) => held === null || !atDoor.includes(held));
		if (free === -1) next.push(number);
		else next[free] = number;
	}
	return next;
}

// ---- The list -------------------------------------------------------------------

export const isOpen = (status: QueueStatus) => status === 'waiting' || status === 'at_door';

/** The numbers a search finds: of a car, or part of a team's name. An empty search finds all. */
export function find(numbers: ManagedNumber[], search: string, onlyOpen: boolean): ManagedNumber[] {
	const wanted = plain(search.trim());
	return numbers.filter(
		(number) =>
			(!onlyOpen || isOpen(number.status)) &&
			(/^\d+$/.test(wanted) ? number.car === Number(wanted) || number.number === Number(wanted) : plain(number.team ?? '').includes(wanted))
	);
}

/** Without accents and capitals: "Equipe São João" is found by "sao joao". */
function plain(text: string): string {
	return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
}

/** Rows stay where they are, also those that left; new ones go to the end. */
export function keepRows(shown: number[], found: number[]): number[] {
	return [...shown, ...found.filter((number) => !shown.includes(number))];
}

/** How many rows would go away, or another place, if the list were brought up to date. */
export function outdatedRows(shown: number[], found: number[]): number {
	const gone = shown.filter((number) => !found.includes(number)).length;
	if (gone > 0) return gone;
	return shown.filter((number, index) => number !== found[index]).length;
}

// ---- Undoing ----------------------------------------------------------------------

/**
 * The last thing this person did to a number, and whether it can be undone:
 * only while nothing else happened to that number. After undoing, there is
 * nothing more to undo, so that a second press does not go further back.
 */
export function lastDeed(history: QueueChange[], me: string | null): { change: QueueChange; canUndo: boolean } | null {
	const change = history.find(({ who, action }) => who !== null && who === me && (action === 'status' || action === 'undone'));
	if (change === undefined || change.number === null) return null;
	return { change, canUndo: change.action === 'status' && lastChangeOf(change.number, history)?.id === change.id };
}

// ---- Correcting ------------------------------------------------------------------

export interface Correction {
	to: QueueStatus;
	label: string;
}

const CORRECTIONS: Correction[] = [
	{ to: 'waiting', label: 'Devolver à fila' },
	{ to: 'at_door', label: 'Pôr em espera' },
	{ to: 'attended', label: 'Atendida' },
	{ to: 'absent', label: 'Ausente' },
	{ to: 'gave_up', label: 'Desistiu' },
	{ to: 'cancelled', label: 'Cancelar a senha' }
];

/** What a number may become. The server has the same rule (Baja\Fila\Status). */
export function corrections(from: QueueStatus): Correction[] {
	return CORRECTIONS.filter(({ to }) => to !== from && (isOpen(from) || to !== 'at_door'));
}
