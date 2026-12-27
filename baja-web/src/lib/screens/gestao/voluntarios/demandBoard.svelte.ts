/**
 * The lines on the demand page, and what a person does to them.
 *
 * A LINE KEEPS ITS PLACE until the page is opened again: a changed one stays
 * where it was, a new one goes to the end, and a closed one stays there, crossed
 * out. A new one is there at once, "saving", and gets its number when the server
 * has answered, so nothing moves by itself.
 */
import { ApiError } from '#lib/api/client.ts';
import { session } from '#lib/session/session.svelte.ts';
import { copyOutcome, dataOf, lineName, placesOn, type Demand, type DemandLine, type DemandLineData, type DemandLines } from './demand.ts';
import { API } from './words.ts';

/** "&activity=12" for who leads that activity: their permission is only there. */
export const demandQuery = (program: string, activity: number | null) => `?prog=${encodeURIComponent(program)}${activity === null ? '' : `&activity=${activity}`}`;

export interface Row {
	/** Stays the same from "saving" to saved. */
	key: number;
	line: DemandLine;
	isSaving: boolean;
}

export class DemandBoard {
	readonly demand: Demand;
	readonly #query: string;
	rows = $state.raw<Row[]>([]);
	/** What the last button did, or what went wrong. */
	outcome = $state('');
	isError = $state(false);
	#lastKey = 0;

	constructor(demand: Demand, program: string, activity: number | null) {
		this.demand = demand;
		this.#query = demandQuery(program, activity);
		this.rows = demand.lines.map((line) => this.#row(line));
	}

	#row(line: DemandLine, isSaving = false): Row {
		return { key: ++this.#lastKey, line, isSaving };
	}
	get lines(): DemandLine[] {
		return this.rows.map(({ line }) => line);
	}
	places(day: string | null): number {
		return placesOn(this.lines, day);
	}

	say(text: string, isError = false): void {
		this.outcome = text;
		this.isError = isError;
	}
	#failed(cause: unknown): void {
		this.say(cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.', true);
	}
	#send(what: string, body: object): Promise<DemandLines> {
		return session.send<DemandLines>('POST', `${API}/round/demand/${what}${this.#query}`, { round: this.demand.id, ...body });
	}
	/** Each line takes the place it had; one that was not there goes to the end. */
	#put(lines: DemandLine[]): void {
		const kept = this.rows.map((row) => ({ ...row, line: lines.find(({ id }) => id === row.line.id) ?? row.line }));
		const added = lines.filter(({ id }) => !kept.some(({ line }) => line.id === id));
		this.rows = [...kept, ...added.map((line) => this.#row(line))];
	}

	/** The fast way. Shown at once; taken away again, with the reason, when it was refused. @returns whether it was saved */
	async add(data: DemandLineData): Promise<boolean> {
		const named = (id: number) => ({ id, name: this.demand.activities.find((one) => one.id === id)?.name ?? '' });
		const rank = this.demand.ranks.find(({ id }) => id === data.rank);
		const row = this.#row({
			id: -1, mark: '', day: data.day, hours: null, activities: data.activities.map(named), people: data.people,
			placed: null, is_closed: false, committee: data.committee ?? false, rank: rank === undefined ? null : { ...rank, only: data.rank_only ?? true }, credential: null, note: null, may_change: false
		}, true);
		this.rows = [...this.rows, row];
		this.say('');
		try {
			const { lines } = await this.#send('save', { line: null, data });
			this.rows = this.rows.map((one) => (one.key === row.key ? { key: row.key, line: lines[0], isSaving: false } : one));
			this.say(`Adicionada: ${lineName(lines[0])}, ${lines[0].people}.`);
			return true;
		} catch (cause) {
			this.rows = this.rows.filter(({ key }) => key !== row.key);
			this.#failed(cause);
			return false;
		}
	}

	/** Only the number, straight from the list. The list goes back to what is on file when it was refused. */
	async setPeople(row: Row, people: number): Promise<void> {
		if (people === row.line.people) return;
		if (!Number.isInteger(people)) return this.say('Escreva um número inteiro de pessoas.', true);
		const set = (change: Partial<Row>) => (this.rows = this.rows.map((one) => (one.key === row.key ? { ...one, ...change } : one)));
		set({ isSaving: true });
		try {
			const { lines } = await this.#send('save', { line: row.line.id, seen: row.line.mark, data: { ...dataOf(row.line), people } });
			set({ line: lines[0], isSaving: false });
			this.say(`Salvo: ${lineName(lines[0])}, ${lines[0].people}.`);
		} catch (cause) {
			set({ isSaving: false });
			this.#failed(cause);
		}
	}

	/** From the dialog, which stays open and says what went wrong. */
	async save(line: DemandLine | null, data: DemandLineData): Promise<void> {
		const { lines } = await this.#send('save', line === null ? { line: null, data } : { line: line.id, seen: line.mark, data });
		this.#put(lines);
		this.say(`Salvo: ${lineName(lines[0])}, ${lines[0].people}.`);
	}
	async setClosed(line: DemandLine, isClosed: boolean): Promise<void> {
		const { lines } = await this.#send(isClosed ? 'close' : 'reopen', { line: line.id, seen: line.mark });
		this.#put(lines);
		this.say(`${isClosed ? 'Fechada' : 'Aberta de novo'}: ${lineName(lines[0])}.`);
	}
	async copy(lines: DemandLine[], days: string[]): Promise<void> {
		const answer = await this.#send('copy', { lines: lines.map(({ id }) => id), days });
		this.#put(answer.lines);
		this.say(copyOutcome(answer));
	}
}
