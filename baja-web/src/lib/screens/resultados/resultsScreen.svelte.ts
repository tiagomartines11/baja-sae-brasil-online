/**
 * Everything the results page knows at a given moment, and how it loads it.
 *
 * The page (src/routes/+page.svelte) decides WHEN to load: on arrival, when
 * the visitor picks something, and every few seconds during a live event.
 * This class does the loading and keeps the outcome in one place.
 *
 * The file name ends in ".svelte.ts" because it uses $state, Svelte's way of
 * marking values that the screen must follow.
 */
import {
	ApiError,
	fetchEvent,
	fetchEventList,
	fetchRace,
	fetchResultTable,
	fetchTournament
} from '#lib/api/client.ts';
import type { EventAnswer, EventListEntry, ProvaState, RaceCar } from '#lib/api/types.ts';
import { site } from '#site';
import { buildBracket, type Bracket } from './bracket';
import { eventNotLoaded, eventOfAnotherProgram, unknownEvent, type EventProblem } from './eventProblems';
import { isOrderOutOfDate, keepShownOrder } from './heldOrder';
import type { Selection } from './menu';
import type { ClockReading } from './raceClock';
import { OFFICIAL_ORDER, sortRowKeys, type SortChoice } from './sorting';
import { buildDisplayTable, type DisplayRow, type ValueColumn } from './tableModel';

/** What is currently loaded in the main area of the page. */
export type LoadedView =
	| {
			kind: 'table';
			valueColumns: ValueColumn[];
			rowsByKey: Map<string, DisplayRow>;
			spoilersActive: boolean;
			/** Null when the table is made of several provas. */
			provaState: ProvaState | null;
	  }
	| { kind: 'race'; carsByKey: Map<string, RaceCar>; clockReading: ClockReading; isSimulation: boolean }
	| { kind: 'tournament'; bracket: Bracket };

function isCancelled(cause: unknown): boolean {
	return cause instanceof DOMException && cause.name === 'AbortError';
}

function messageOf(cause: unknown): string {
	return cause instanceof ApiError ? cause.message : 'Algo inesperado aconteceu ao carregar os resultados.';
}

export class ResultsScreen {
	/** Every event, for the event menu. Null until loaded. */
	eventList = $state<EventListEntry[] | null>(null);
	/** True when the list could not be loaded; the page then works without the menu. */
	eventListFailed = $state(false);

	event = $state<EventAnswer | null>(null);
	/** Set when the event cannot be shown: it did not load, or belongs to another site. */
	eventError = $state<EventProblem | null>(null);

	view = $state<LoadedView | null>(null);
	/** Set when the first load of a view failed (there is nothing to show). */
	viewError = $state<string | null>(null);
	/** Set when a refresh failed: the previous data stays on screen. */
	refreshError = $state<string | null>(null);
	lastUpdatedAt = $state<Date | null>(null);

	/** Row keys in the order drawn on screen. */
	shownOrder = $state<string[]>([]);
	/** Row keys in the up-to-date order: the official ranking, sorted the way the visitor chose. */
	trueOrder = $state<string[]>([]);
	/** Row keys in the official ranking, as last sent by the API. */
	private rankingOrder: string[] = [];
	/** The column the visitor sorted a table by. */
	sortChoice = $state<SortChoice>(OFFICIAL_ORDER);
	/** The visitor ticked "Reordenar sozinho": rows follow the ranking at once. */
	reordersByItself = $state(false);

	get isOrderOutOfDate(): boolean {
		return isOrderOutOfDate(this.shownOrder, this.trueOrder);
	}

	/** The visitor pressed "Reordenar". */
	reorderNow(): void {
		this.shownOrder = this.trueOrder;
	}

	setReordersByItself(enabled: boolean): void {
		this.reordersByItself = enabled;
		if (enabled) this.reorderNow();
	}

	/**
	 * The visitor chose another column or direction.
	 * This is their request, so the rows move at once.
	 */
	setSortChoice(choice: SortChoice): void {
		this.sortChoice = choice;
		this.trueOrder = this.sortedOrder();
		this.shownOrder = this.trueOrder;
	}

	private sortedOrder(): string[] {
		if (this.view?.kind !== 'table') return this.rankingOrder;
		return sortRowKeys(this.view.rowsByKey, this.rankingOrder, this.sortChoice);
	}

	async loadEventList(abortSignal: AbortSignal): Promise<void> {
		try {
			this.eventList = (await fetchEventList(abortSignal)).events;
		} catch (cause) {
			if (!isCancelled(cause)) this.eventListFailed = true;
		}
	}

	async loadEvent(eventId: string, abortSignal: AbortSignal): Promise<void> {
		this.event = null;
		this.eventError = null;
		this.clearView();
		try {
			const event = await fetchEvent(eventId, abortSignal);
			this.eventError = eventOfAnotherProgram(event, site);
			if (this.eventError === null) this.event = event;
		} catch (cause) {
			if (isCancelled(cause)) return;
			const eventDoesNotExist = cause instanceof ApiError && cause.httpStatus === 404;
			this.eventError = eventDoesNotExist ? unknownEvent(eventId, site) : eventNotLoaded(eventId, messageOf(cause));
		}
	}

	/** Forgets the loaded view, for when the visitor opens something else. */
	clearView(): void {
		this.view = null;
		this.viewError = null;
		this.refreshError = null;
		this.lastUpdatedAt = null;
		this.shownOrder = [];
		this.trueOrder = [];
		this.rankingOrder = [];
		this.sortChoice = OFFICIAL_ORDER;
	}

	/**
	 * Loads (or refreshes) what the visitor chose.
	 * On a refresh, values update in place and rows keep their place unless
	 * the visitor asked for automatic reordering.
	 */
	async loadView(eventId: string, selection: Selection, abortSignal: AbortSignal): Promise<void> {
		const isRefresh = this.view !== null;
		try {
			if (selection.kind === 'race') {
				await this.loadRace(eventId, selection.provaId, isRefresh, abortSignal);
			} else if (selection.kind === 'tournament' || this.view?.kind === 'tournament') {
				await this.loadTournament(eventId, selection.resultadoId, abortSignal);
			} else {
				await this.loadTable(eventId, selection.resultadoId, isRefresh, abortSignal);
			}
			// Replaced on every answer, never changed in place.
			// eslint-disable-next-line svelte/prefer-svelte-reactivity
			this.lastUpdatedAt = new Date();
			this.refreshError = null;
		} catch (cause) {
			if (isCancelled(cause)) return;
			if (isRefresh) this.refreshError = messageOf(cause);
			else this.viewError = messageOf(cause);
		}
	}

	private async loadTable(eventId: string, resultadoId: string, isRefresh: boolean, abortSignal: AbortSignal): Promise<void> {
		let answer;
		try {
			answer = await fetchResultTable(eventId, resultadoId, abortSignal);
		} catch (cause) {
			// The menu says which resultados are tournaments. One that the
			// organisers left out of the menu can still be opened by its
			// address; then it is the API that says what it is.
			if (cause instanceof ApiError && cause.code === 'wrong_type') return this.loadTournament(eventId, resultadoId, abortSignal);
			throw cause;
		}
		const table = buildDisplayTable(answer);
		this.view = {
			kind: 'table',
			valueColumns: table.valueColumns,
			rowsByKey: table.rowsByKey,
			spoilersActive: answer.spoilers_active,
			provaState: answer.prova_state ?? null
		};
		this.acceptOrder(table.rankingOrder, isRefresh);
	}

	private async loadRace(eventId: string, provaId: string, isRefresh: boolean, abortSignal: AbortSignal): Promise<void> {
		const answer = await fetchRace(eventId, provaId, abortSignal);
		this.view = {
			kind: 'race',
			// Replaced as a whole on every answer, never changed in place.
			// eslint-disable-next-line svelte/prefer-svelte-reactivity
			carsByKey: new Map(answer.cars.map((car) => [String(car.number), car])),
			clockReading: {
				state: answer.clock.state,
				elapsedMsAtAnswer: answer.clock.elapsed_ms,
				answerArrivedAtMs: Date.now()
			},
			isSimulation: answer.simulation
		};
		this.acceptOrder(answer.cars.map((car) => String(car.number)), isRefresh);
	}

	private async loadTournament(eventId: string, resultadoId: string, abortSignal: AbortSignal): Promise<void> {
		const answer = await fetchTournament(eventId, resultadoId, abortSignal);
		this.view = { kind: 'tournament', bracket: buildBracket(answer.rounds) };
	}

	private acceptOrder(freshRankingOrder: string[], isRefresh: boolean): void {
		this.rankingOrder = freshRankingOrder;
		this.trueOrder = this.sortedOrder();
		const followsAtOnce = !isRefresh || this.reordersByItself;
		this.shownOrder = followsAtOnce ? this.trueOrder : keepShownOrder(this.shownOrder, this.trueOrder);
	}
}
