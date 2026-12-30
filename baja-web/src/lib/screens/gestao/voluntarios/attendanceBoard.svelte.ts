/**
 * The attendance of one round: the days that were loaded, with what is waiting
 * on this phone laid over them (outbox.svelte.ts).
 *
 * A day that was opened once stays in the page's memory, and only there. With
 * no signal it can be opened again, and says from when it is. The list of
 * names never changes under a finger: it is replaced only by opening a day.
 */
import { ApiError } from '#lib/api/client.ts';
import { outbox as theOutbox, type Outbox } from '#lib/attendance/outbox.svelte.ts';
import { keyOf, type Mark } from '#lib/attendance/pendingMarks.ts';
import { session as theSession, type Session } from '#lib/session/session.svelte.ts';
import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
import { countOf, dayText, rowOf, type ActivityRows, type AttendanceDay, type Row } from './attendance.ts';
import { API } from './words.ts';

/** With a list from before to show, a bad signal is not worth a long wait. */
const WAIT_MS = 20_000;
const WAIT_WITH_A_LIST_MS = 4_000;

interface Loaded {
	data: AttendanceDay;
	/** As performance.now(): compared with what the outbox heard. */
	askedAt: number;
	/** The same moment, on the clock. */
	time: number;
}

export class AttendanceBoard {
	readonly round: number;
	/** Only the activities they mark. Who also reads all of them (voluntario.read) has those on HR's page. */
	readonly isMine: boolean;
	day = $state<string | null>(null);
	isLoading = $state(false);
	/** Why the day that was asked for is not on the page. */
	error = $state.raw<ApiError | null>(null);
	/** The day shown is one from before, because it could not be loaded again. */
	isOld = $state(false);
	/** After "todos como Veio": who, to take it back. */
	undoable = $state.raw<{ activity: number; rows: Row[] } | null>(null);
	/** Counts the lists that arrived: each is a new one on the page. */
	readings = $state(0);

	#loaded = $state.raw<Record<string, Loaded>>({});
	#newest = $state.raw<Loaded | null>(null);
	#request = 0;
	#outbox: Outbox;
	#session: Pick<Session, 'get'>;

	constructor(round: number, isMine = false, outbox: Outbox = theOutbox, session: Pick<Session, 'get'> = theSession) {
		this.round = round;
		this.isMine = isMine;
		this.#outbox = outbox;
		this.#session = session;
	}

	/** @param day null: today, or the nearest day of the event */
	async open(day: string | null): Promise<void> {
		const request = ++this.#request;
		[this.day, this.isLoading, this.error, this.undoable] = [day, true, null, null];
		const askedAt = performance.now();
		const before = day === null ? undefined : this.#loaded[day];
		try {
			const patience = AbortSignal.timeout(before === undefined ? WAIT_MS : WAIT_WITH_A_LIST_MS);
			const data = await this.#session.get<AttendanceDay>(`${API}/attendance/day?round=${this.round}${day === null ? '' : `&day=${day}`}${this.isMine ? '&mine=1' : ''}`, patience);
			const loaded = { data, askedAt, time: Date.now() };
			this.#loaded = { ...this.#loaded, [data.day]: loaded };
			if (request !== this.#request) return;
			[this.#newest, this.day, this.isOld] = [loaded, data.day, false];
			this.readings++;
		} catch (cause) {
			if (request !== this.#request) return;
			// No answer, and there is one from before. A refusal is an answer.
			const hasNoAnswer = !(cause instanceof ApiError) || cause.httpStatus === 0 || cause.httpStatus >= 500;
			if (before !== undefined && hasNoAnswer) this.isOld = true;
			else this.error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir este dia. Tente de novo.', 0, null);
		} finally {
			if (request === this.#request) this.isLoading = false;
		}
	}

	get current(): Loaded | null {
		return this.day === null ? null : (this.#loaded[this.day] ?? null);
	}
	get isFuture(): boolean {
		return this.#newest?.data.days.find(({ day }) => day === this.day)?.is_future ?? false;
	}

	/** The day's activities, each with its people. */
	readonly activities = $derived.by((): ActivityRows[] => (this.day === null ? [] : this.#rowsOf(this.day)));

	#rowsOf(day: string): ActivityRows[] {
		const loaded = this.#loaded[day];
		if (loaded === undefined) return [];
		const waiting = Object.fromEntries(this.#outbox.list.map((one) => [keyOf(one), one]));
		return loaded.data.activities.map(({ id, name, may_mark, people }) => {
			const rows = people.map((person) => {
				const place = { round: this.round, day, person: person.id, activity: id };
				const key = keyOf(place);
				return rowOf(place, person, loaded.askedAt, { waiting: waiting[key], answer: this.#outbox.answers[key], held: this.#outbox.held[key] });
			});
			return { id, name, mayMark: may_mark, rows, count: countOf(rows) };
		});
	}

	/** For DayButtons. A day that was opened counts what is on this phone too. */
	readonly dayButtons = $derived.by(() =>
		(this.#newest?.data.days ?? []).map(({ day, is_future, places, unmarked }) => ({
			value: day,
			name: dayLabel(day),
			text: dayText(this.#loaded[day] === undefined ? { people: places, unmarked } : countOf(this.#rowsOf(day).flatMap(({ rows }) => rows)), is_future)
		}))
	);

	/** Who a mark is about, if a list with them was opened. */
	find(key: string): { person: string; activity: string } | null {
		for (const { data } of Object.values(this.#loaded)) {
			for (const activity of data.activities) {
				const person = activity.people.find(({ id }) => keyOf({ round: this.round, day: data.day, person: id, activity: activity.id }) === key);
				if (person !== undefined) return { person: person.name, activity: activity.name };
			}
		}
		return null;
	}

	// ---- Marking -----------------------------------------------------------

	mark(row: Row, mark: Mark | null): void {
		if (row.mark === mark && row.state !== 'refused') return;
		this.undoable = null;
		this.#press([row], mark);
	}
	/** Everybody nobody marked. A mark that is there, whoever made it, stays. */
	markRest({ id, rows }: ActivityRows): void {
		const left = rows.filter(({ mark, state }) => mark === null && state === 'none');
		if (left.length === 0) return;
		this.#press(left, 'came');
		this.undoable = { activity: id, rows: left };
	}
	undo(): void {
		const were = this.undoable?.rows.map(({ place }) => keyOf(place)) ?? [];
		this.undoable = null;
		// As they are now: perhaps they arrived meanwhile.
		const now = this.activities.flatMap(({ rows }) => rows).filter(({ place, mark, state }) => were.includes(keyOf(place)) && mark === 'came' && (state === 'phone' || state === 'saved'));
		this.#press(now, null);
	}
	#press(rows: Row[], mark: Mark | null): void {
		this.#outbox.press(rows.map(({ place, onServer }) => ({ place, mark, onServer })));
	}
}
