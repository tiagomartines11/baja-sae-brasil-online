/**
 * Loads what the team page shows: one team's rows from every results table
 * of an event, and its matches in every tournament.
 *
 * TEMPORARY WAY OF GETTING THE DATA. The API has no "one team" endpoint yet,
 * so this fetches every table of the event (a few at a time) and keeps the
 * team's rows. That is about twenty requests per visit. Once the API can
 * answer for one team in a single request, only this file needs to change.
 * For the same reason the team page does not refresh itself during a live
 * event.
 */
import { fetchEventTeams, fetchResultTable, fetchTournament } from '#lib/api/client.ts';
import { runLimited } from '#lib/api/runLimited.ts';
import type { EventAnswer } from '#lib/api/types.ts';
import { teamInTournament, type TeamTournament } from './bracket';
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

/** What is known about the team in one resultado. */
export type TeamOutcome =
	| { status: 'loaded'; rows: TeamResultRow[]; teamCount: number }
	| { status: 'tournament'; tournament: TeamTournament }
	| { status: 'failed' };

export class TeamScreen {
	/** True once every table has been asked for (whether it worked or not). */
	isLoaded = $state(false);
	/** How many tables have answered so far, for the progress text. */
	tablesDone = $state(0);
	tablesTotal = $state(0);
	/** The team's name and school, from the first table that has the team. */
	identity = $state<TeamIdentity | null>(null);
	/** The permanent team that brought this car, when it has a page. */
	permanentTeamId = $state<number | null>(null);
	/** Outcome per resultado id. */
	outcomes = $state<Record<string, TeamOutcome>>({});

	async load(event: EventAnswer, carNumber: number, abortSignal: AbortSignal): Promise<void> {
		this.isLoaded = false;
		this.tablesDone = 0;
		this.identity = null;
		this.permanentTeamId = null;
		this.outcomes = {};

		const tables = event.resultados.filter((resultado) => resultado.type === 'table');
		const tournaments = event.resultados.filter((resultado) => resultado.type === 'tournament');
		this.tablesTotal = tables.length + tournaments.length;

		// Collected here and shown all together at the end, so the page goes
		// from "loading" to complete in one step and nothing shifts as
		// answers trickle in.
		const collected: Record<string, TeamOutcome> = {};
		let foundIdentity: TeamIdentity | null = null;
		// Only for a team that is in no table: a tournament has just its short names.
		let shortIdentity: TeamIdentity | null = null;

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

		const tournamentJobs = tournaments.map((resultado) => async () => {
			try {
				const { rounds } = await fetchTournament(event.event.id, resultado.id, abortSignal);
				const tournament = teamInTournament(rounds, carNumber);
				collected[resultado.id] = { status: 'tournament', tournament };
				shortIdentity ??= tournament.car;
			} catch {
				collected[resultado.id] = { status: 'failed' };
			}
			this.tablesDone += 1;
		});

		let permanentTeamId: number | null = null;
		const teamJob = async () => {
			try {
				const { teams } = await fetchEventTeams(event.event.id, abortSignal);
				permanentTeamId = teams.find(({ number }) => number === carNumber)?.permanent_team_id ?? null;
			} catch {
				// The results matter here. Without this, only a link is missing.
			}
		};

		await runLimited([teamJob, ...jobs, ...tournamentJobs], REQUESTS_AT_ONCE);
		if (abortSignal.aborted) return;

		this.outcomes = collected;
		this.permanentTeamId = permanentTeamId;
		this.identity = foundIdentity ?? shortIdentity;
		this.isLoaded = true;
	}
}
