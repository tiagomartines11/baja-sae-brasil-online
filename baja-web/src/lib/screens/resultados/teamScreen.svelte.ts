/**
 * Loads what the team page shows: one team's rows from every results table
 * of an event.
 *
 * TEMPORARY WAY OF GETTING THE DATA. The API has no "one team" endpoint yet,
 * so this fetches every table of the event (a few at a time) and keeps the
 * team's rows. That is about twenty requests per visit. Once the API can
 * answer for one team in a single request, only this file needs to change.
 * For the same reason the team page does not refresh itself during a live
 * event.
 */
import { fetchResultTable } from '#lib/api/client.ts';
import { runLimited } from '#lib/api/runLimited.ts';
import type { EventAnswer } from '#lib/api/types.ts';
import { buildDisplayTable } from './tableModel';
import {
	teamCountInTable,
	teamIdentityInTable,
	teamRowsInTable,
	type TeamIdentity,
	type TeamResultRow
} from './teamResults';

/** How many tables are requested at the same time. */
const REQUESTS_AT_ONCE = 4;

/** What is known about the team in one results table. */
export type TeamTableOutcome =
	| { status: 'loaded'; rows: TeamResultRow[]; teamCount: number }
	| { status: 'failed' };

export class TeamScreen {
	/** True once every table has been asked for (whether it worked or not). */
	isLoaded = $state(false);
	/** How many tables have answered so far, for the progress text. */
	tablesDone = $state(0);
	tablesTotal = $state(0);
	/** The team's name and school, from the first table that has the team. */
	identity = $state<TeamIdentity | null>(null);
	/** Outcome per resultado id. */
	outcomes = $state<Record<string, TeamTableOutcome>>({});

	async load(event: EventAnswer, carNumber: number, abortSignal: AbortSignal): Promise<void> {
		this.isLoaded = false;
		this.tablesDone = 0;
		this.identity = null;
		this.outcomes = {};

		// Tournaments are drawn as brackets, not tables: they are left out.
		const tables = event.resultados.filter((resultado) => resultado.type === 'table');
		this.tablesTotal = tables.length;

		// Collected here and shown all together at the end, so the page goes
		// from "loading" to complete in one step and nothing shifts as
		// answers trickle in.
		const collected: Record<string, TeamTableOutcome> = {};
		let foundIdentity: TeamIdentity | null = null;

		const jobs = tables.map((resultado) => async () => {
			try {
				const table = buildDisplayTable(await fetchResultTable(event.event.id, resultado.id, abortSignal));
				collected[resultado.id] = {
					status: 'loaded',
					rows: teamRowsInTable(table, carNumber),
					teamCount: teamCountInTable(table)
				};
				foundIdentity ??= teamIdentityInTable(table, carNumber);
			} catch {
				collected[resultado.id] = { status: 'failed' };
			}
			this.tablesDone += 1;
		});

		await runLimited(jobs, REQUESTS_AT_ONCE);
		if (abortSignal.aborted) return;

		this.outcomes = collected;
		this.identity = foundIdentity;
		this.isLoaded = true;
	}
}
