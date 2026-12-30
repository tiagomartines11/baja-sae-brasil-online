/**
 * One prova open on the screen, for one person: its fields, its cars, and
 * what other judges save in it.
 *
 * It asks the server again every 10 seconds. New VALUES appear at once: they
 * change inside cells of a fixed size. What would move the page, another car
 * in the list or another field in the form, waits in `isOutdated` until the
 * person asks for it with adopt().
 */
import { ApiError } from '#lib/api/client.ts';
import type { components, paths } from '#lib/api/app-api.d.ts';
import { session } from '#lib/session/session.svelte.ts';
import { newSaveId, phoneId } from './device.ts';
import { countSaves, FORMAT, isStuck, type Save, type SaveAction } from './outbox.ts';
import { outbox, savesOfCar } from './outbox.svelte.ts';
import { chosenOptions, displayValue, typedFields, type ScoreSheet, type Sent, type StoredScore, type Typed } from './scoreForm.ts';
import { sheetKey, type Draft } from './store.ts';

type ScoresAnswer = paths['/api/app/scores']['get']['responses']['200']['content']['application/json'];
export type Car = ScoreSheet['cars'][number];
export type JudgePhone = components['schemas']['JudgePhone'];

const POLL_EVERY_MS = 10_000;
const ANSWER_WAIT_MS = 15_000;

/** What decides where things are on the page. */
interface Layout {
	name: string;
	kind: ScoreSheet['kind'];
	form: string;
	fields: ScoreSheet['fields'];
	passes: string[];
	oldPageUrl: string;
	/** The cars, in the order they are shown. */
	numbers: number[];
}

function layoutOf(sheet: ScoreSheet): Layout {
	const { name, kind, form, fields, passes, old_page_url: oldPageUrl, cars } = sheet;
	return { name, kind, form, fields, passes, oldPageUrl, numbers: cars.map((car) => car.number) };
}

export class ProvaModel {
	/** Null until the first answer, from the server or from the device. */
	layout = $state.raw<Layout | null>(null);
	phones = $state.raw<JudgePhone[]>([]);
	/** Why the prova could not be loaded, or loaded again. */
	error = $state.raw<ApiError | null>(null);
	/** When the server last answered, by the device's clock. Null: what is shown was kept on the device. */
	answeredAt = $state<number | null>(null);
	/** Typed and not saved, by car number. */
	drafts = $state.raw<Record<number, Draft>>({});

	#sheet = $state.raw<ScoreSheet | null>(null);
	#cars = $derived<Record<number, Car>>(Object.fromEntries((this.#sheet?.cars ?? []).map((car) => [car.number, car])));
	/** Of the cars shown that are no longer present: what was last known. */
	#gone: Record<number, Car> = {};
	#state: string | null = null;
	#changes = 0;
	#isAsking = false;
	#timer: ReturnType<typeof setTimeout> | undefined;
	#isStopped = false;
	#deviceRead: Promise<void> | null = null;

	constructor(
		readonly user: string,
		readonly evt: string,
		readonly p: string
	) {}

	isOutdated = $derived.by(() => {
		if (this.#sheet === null || this.layout === null) return false;
		return JSON.stringify(layoutOf(this.#sheet)) !== JSON.stringify(this.layout);
	});

	/** Shows the cars and fields as they are now. Only when the person asks. */
	adopt(): void {
		if (this.#sheet) this.layout = layoutOf(this.#sheet);
	}

	car(number: number): Car | undefined {
		return this.#cars[number] ?? this.#gone[number];
	}

	isPresent(number: number): boolean {
		return number in this.#cars;
	}

	/** The event has ended: nothing can be saved until somebody reopens it. A sheet kept by an older app does not say. */
	get hasEnded(): boolean {
		return this.#sheet?.finished === true;
	}

	/** A test event: nothing in it counts. */
	get isTest(): boolean {
		return this.#sheet?.test === true;
	}

	/** Every car, by number. */
	get cars(): Car[] {
		return this.#sheet?.cars ?? [];
	}

	/** This person's saves of the prova that are still on the device. */
	saves = $derived(outbox.saves.filter((save) => save.user === this.user && save.evt === this.evt && save.p === this.p));

	/** The last thing this person saved of the whole car, when the server does not have it yet. */
	pending(car: number): Save | undefined {
		return savesOfCar(this.saves, { ...this.#place(), car }).findLast((save) => save.action === 'save' || save.action === 'clear');
	}

	/** Whether the server keeps failing on a save of this car. */
	isStuck(car: number): boolean {
		return this.saves.some((save) => save.car === car && isStuck(save));
	}

	// ---- Loading -------------------------------------------------------------------

	start(): () => void {
		const stopListening = outbox.onJudged(({ save, answer }) => {
			if (answer && save.evt === this.evt && save.p === this.p) this.#receiveCar(save.car, answer.stored);
		});
		const onReturn = () => {
			if (!document.hidden) void this.refresh();
		};
		document.addEventListener('visibilitychange', onReturn);
		void this.#openFromDevice();
		void this.refresh();
		return () => {
			this.#isStopped = true;
			clearTimeout(this.#timer);
			stopListening();
			document.removeEventListener('visibilitychange', onReturn);
		};
	}

	/**
	 * Reads this person's waiting saves and drafts, once. No form may open
	 * before this: it would show what is stored on the server as if nothing
	 * had been typed here, and the next key would write over the draft.
	 */
	#readDevice(): Promise<void> {
		return (this.#deviceRead ??= (async () => {
			await outbox.read();
			const drafts = await (await outbox.store).drafts(this.#key());
			this.drafts = Object.fromEntries(drafts.map((draft) => [draft.car, draft]));
		})().catch(() => {})); // the device keeps nothing: there is nothing to wait for
	}

	async #openFromDevice(): Promise<void> {
		await this.#readDevice();
		try {
			const store = await outbox.store;
			const kept = await store.sheet(this.#key());
			if (kept && this.#sheet === null) this.#receive(kept.sheet);
		} catch {
			// Only a help: the server is being asked at the same time.
		}
	}

	/** Asks the server now, and every 10 seconds from here on while the page is seen. */
	async refresh(): Promise<void> {
		if (this.#isAsking || this.#isStopped) return;
		this.#isAsking = true;
		clearTimeout(this.#timer);
		const changesBefore = this.#changes;
		try {
			// Opened without signal: first find out who is here now.
			if (session.status !== 'loggedIn' && session.problem === null) await session.ask();
			if (session.status !== 'loggedIn' || session.user?.username !== this.user) {
				if (session.status === 'unavailable') throw new ApiError('Sem conexão com o servidor. Verifique sua internet e tente de novo.', 0, null);
				return;
			}
			if (session.problem !== null) return;
			const { waiting, attention } = countSaves(this.saves);
			const place = `evt=${encodeURIComponent(this.evt)}&p=${encodeURIComponent(this.p)}`;
			const state = this.#state === null ? '' : `&state=${this.#state}`;
			const answer = await session.get<ScoresAnswer>(`/scores?${place}&phone=${phoneId()}&waiting=${waiting}&attention=${attention}${state}`, AbortSignal.timeout(ANSWER_WAIT_MS));
			await this.#readDevice();
			this.error = null;
			this.answeredAt = Date.now();
			this.phones = answer.phones ?? this.phones;
			// Saved here while the answer was on its way: it may be older than that.
			if (changesBefore === this.#changes) {
				this.#state = answer.state;
				if (answer.sheet) this.#receive(answer.sheet);
			}
			const wasDisconnected = !outbox.isConnected;
			outbox.isConnected = true;
			if (wasDisconnected || waiting > attention) void outbox.send();
		} catch (cause) {
			this.error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir a prova.', 0, null);
			if (this.error.httpStatus === 0) outbox.isConnected = false;
		} finally {
			this.#isAsking = false;
			if (!this.#isStopped && !document.hidden) this.#timer = setTimeout(() => void this.refresh(), POLL_EVERY_MS);
		}
	}

	#receive(sheet: ScoreSheet): void {
		for (const car of this.cars) this.#gone[car.number] = car;
		this.#sheet = sheet;
		this.layout ??= layoutOf(sheet);
		void outbox.store.then((store) => store.keepSheet({ key: this.#key(), user: this.user, at: Date.now(), sheet })).catch(() => {});
	}

	/** What the server says is stored for one car, right after a save. */
	#receiveCar(number: number, stored: StoredScore): void {
		this.#changes++;
		this.#state = null; // the next question brings the whole sheet
		if (!this.#sheet) return;
		const { version, exists, values, entries } = stored;
		this.#receive({ ...this.#sheet, cars: this.#sheet.cars.map((car) => (car.number === number ? { ...car, version, exists, values, entries } : car)) });
	}

	// ---- Saving and drafts --------------------------------------------------------------

	#key(): string {
		return sheetKey(this.user, this.evt, this.p);
	}

	#place() {
		return { user: this.user, evt: this.evt, p: this.p };
	}

	/** A save ready for the outbox. */
	newSave(what: { car: number; action: SaveAction; version: number | null; entry?: string | null; values: Sent }): Save {
		const layout = this.layout!;
		return {
			format: FORMAT,
			id: newSaveId(),
			order: 0,
			...this.#place(),
			provaName: layout.name,
			form: layout.form,
			entry: null,
			...what,
			summary: typedFields(layout)
				.filter((field) => (what.values[field.code] ?? '') !== '')
				.map((field) => {
					const value = what.values[field.code];
					return { name: field.name, value: displayValue(field, Array.isArray(value) ? chosenOptions(field, value.join(',')).join(',') : value) };
				}),
			createdAt: Date.now(),
			tries: 0,
			failures: 0,
			status: 'waiting',
			problem: null
		};
	}

	keepDraft(car: number, typed: Typed, shown: Typed, version: number): void {
		const draft: Draft = { key: `${this.#key()}|${car}`, sheetKey: this.#key(), user: this.user, at: Date.now(), car, typed, shown, version };
		this.drafts = { ...this.drafts, [car]: draft };
		void outbox.store.then((store) => store.keepDraft(draft)).catch(() => {});
	}

	dropDraft(car: number): void {
		if (!(car in this.drafts)) return;
		const { [car]: dropped, ...others } = this.drafts;
		this.drafts = others;
		void outbox.store.then((store) => store.dropDraft(dropped.key)).catch(() => {});
	}
}
