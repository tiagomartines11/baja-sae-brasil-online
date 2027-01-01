/**
 * The shapes the public results API answers with.
 *
 * Written from docs/results-api.md in the main repository. Only the fields this
 * page uses are listed; the API may send more, and the contract says to ignore
 * fields we do not know.
 */

/** One entry of the list of all events (eventos.php). */
export interface EventListEntry {
	event: {
		id: string;
		name: string;
		title: string;
		year: number;
		/** "Nacional", "Sudeste", "Nordeste", "Sul"... */
		type: string;
		/** False for events the organisers keep out of menus. */
		listed: boolean;
		/** A test event: nothing in it counts. It is in no list. Missing in answers from before BAJAAPP-160. */
		test?: boolean;
	};
	status: { default_event: boolean; finished: boolean; spoilers_active: boolean };
}

export interface EventListAnswer {
	/** Newest first. */
	events: EventListEntry[];
}

export interface EventAnswer {
	event: {
		id: string;
		name: string;
		title: string;
		year: number;
		type: string;
		/** Whose event it is; "site" is the program at the top, whose site lists it. Missing in answers from before BAJAAPP-96. */
		program?: { id: string; name: string | null; site: string };
		/** Null for old events whose place or dates were never recorded. */
		location: string | null;
		dates: string | null;
		/** A test event: nothing in it counts. Missing in answers from before BAJAAPP-160. */
		test?: boolean;
	};
	status: { default_event: boolean; finished: boolean; spoilers_active: boolean };
	resultados: ResultadoSummary[];
	provas: ProvaSummary[];
	/** What the organisers put on the event's page, in its order. Missing in answers from before BAJAAPP-148. */
	links?: EventLink[];
}

export interface EventLink {
	/** Its title on the page: src/lib/eventLinks/sections.ts. */
	section: 'regulation' | 'bulletins' | 'almanac' | 'maps' | 'other' | string;
	/** Plain text, never HTML. */
	name: string;
	/** Always https:// */
	address: string;
}

/** One entry of the event's results menu. */
export interface ResultadoSummary {
	id: string;
	name: string;
	/** Submenu the entry sits under, or null at the top level. */
	group: string | null;
	type: 'table' | 'tournament' | string;
	provas: string[];
}

export interface ProvaSummary {
	id: string;
	name: string;
	status: 'partial' | 'final' | string;
	/** True when the prova has a live race to follow. */
	lap_counted: boolean;
}

/** A car of an event, in equipes.php. Only what the app uses. */
export interface EventTeamsAnswer {
	teams: {
		number: number;
		/** Its permanent team, when that has a page on this site. */
		permanent_team_id: number | null;
	}[];
}

/** A permanent team: one that comes back year after year (docs/equipes.md). */
export interface PublicTeam {
	id: number;
	name: string;
	short_name: string | null;
	active: boolean;
	school: string;
	school_short: string | null;
	school_initials: string | null;
	/** Only when the school has more than one. */
	campus: string | null;
	city: string;
	/** Null outside Brazil. */
	state: string | null;
	country: string;
}

export interface PublicTeamInList extends PublicTeam {
	/** How many it was in. */
	events: number;
	last_year: number;
}

export interface PublicTeamEvents {
	event: { id: string; title: string; year: number; type: string; location: string | null; dates: string | null };
	/** With the names they had there. */
	cars: { number: number; name: string }[];
}

export interface PublicTeamAnswer {
	team: PublicTeam & { founded: number | null; text: string | null; links: { kind: string; address: string }[] };
	/** The latest first. */
	events: PublicTeamEvents[];
}

export interface TeamInTable {
	number: number;
	name: string;
	school: string;
	state: string;
	disqualified: boolean;
}

export type ColumnKind = 'position' | 'team_number' | 'team' | 'formula' | 'list' | string;

export interface TableColumn {
	header: string | null;
	kind: ColumnKind;
	/** True for the column the table is ranked by. */
	ranking: boolean;
}

/** A cell's value for programs: a number, a text, a list of those, or nothing. */
export type RawCellValue = number | string | null | RawCellValue[];

export interface TableCell {
	/** The value that counts, for programs: used for sorting. */
	raw: RawCellValue;
	/**
	 * What the official page shows, sent because we ask with display=1.
	 * A number, or text that may contain HTML such as "<b>0</b><br /> <s>13.87</s>"
	 * (a discarded score is struck through). Never insert it as HTML:
	 * src/lib/screens/resultados/displayText.ts turns it into safe pieces.
	 */
	display?: number | string | null;
}

export interface TableRow {
	/** 1 for the best. Null when the team is not ranked (or spoilers hide it). */
	position: number | null;
	team: TeamInTable;
	/** One cell per column, in the same order as `columns`. */
	cells: TableCell[];
}

/** Where the judges are with the prova a table is made of. */
export interface ProvaState {
	prova_id: string;
	status: 'partial' | 'final' | string | null;
	/** Time since the prova's start when the answer was made. Null when unknown, or once it is over. */
	elapsed_ms: number | null;
	updated_at_ms: number | null;
}

/** The saved result an answer was read from. */
export interface Official {
	version: number;
	saved_at_ms: number;
	/** When this table, bracket or race was last corrected. Null when it never was. */
	corrected_at_ms: number | null;
}

export interface ResultTableAnswer {
	event_id: string;
	resultado_id: string;
	name: string;
	spoilers_active: boolean;
	/** Null for a table of several provas. Missing in answers from before BAJAAPP-147. */
	prova_state?: ProvaState | null;
	/** Null when it was calculated. Missing in answers from before BAJAAPP-160; also in the other two. */
	official?: Official | null;
	ranking: { by: string; order: 'asc' | 'desc' } | null;
	columns: TableColumn[];
	rows: TableRow[];
}

export interface RaceCar {
	position: number | null;
	number: number;
	team: string;
	school: string;
	laps: number;
	last_lap_ms: number | null;
	best_lap_ms: number | null;
	status: string;
}

export interface RaceAnswer {
	event_id: string;
	prova_id: string;
	name: string;
	/** True for a test race with simulated passes: never present it as real. */
	simulation: boolean;
	clock: {
		state: 'waiting' | 'running' | 'red_flag' | 'finished' | string;
		/** Race time at the moment `server_time_ms` was read. Null before the start. */
		elapsed_ms: number | null;
		server_time_ms: number;
	};
	cars: RaceCar[];
	official?: Official | null;
}

export interface TournamentSlot {
	type: 'team' | 'bye' | 'pending' | 'unknown' | string;
	/** Set for "team". An event may have no short names. */
	team?: { number: number; short_name: string | null; school_short: string | null };
	/** Races won, in a "best of 3" match. */
	wins?: number | null;
	/** Set for "pending": the match this car will come from, and whether as its winner or its loser. */
	from_match?: number;
	takes?: 'winner' | 'loser' | string;
}

export interface TournamentMatch {
	match_id: number;
	best_of: number | null;
	slots: TournamentSlot[];
	/** Car number of the winner, once decided. */
	winner: number | null;
}

export interface TournamentAnswer {
	resultado_id: string;
	name: string;
	rounds: { round: number; name: string; matches: TournamentMatch[] }[];
	official?: Official | null;
}

/** A queue (Fila), without its numbers. */
export interface Queue {
	event: { id: string; title: string; finished: boolean; test: boolean };
	id: number;
	name: string;
	open: boolean;
	/** When it opens or closes by itself, if it will. */
	opens_at_ms: number | null;
	closes_at_ms: number | null;
	allows_swap: boolean;
	allows_multiple: boolean;
	calls_while_waiting: boolean;
	/** How long a called car has to arrive. Null: no limit. */
	wait_seconds: number | null;
}

/** An entry of filas.php. The counts are only there when the list is of one event. */
export interface ListedQueue extends Queue {
	/** Cars in line. */
	waiting_count?: number;
	/** Cars called to the door and awaited. */
	at_door_count?: number;
}

export interface QueueListAnswer {
	queues: ListedQueue[];
}

export interface QueuedCar {
	number: number;
	car: number;
	team: string | null;
}

export interface QueueAnswer {
	queue: Queue;
	/** Goes up with every change of the queue. */
	version: number;
	/** The server's clock when it made this answer. */
	server_time_ms: number;
	/** The last one called, wherever the car is now. */
	called: (QueuedCar & { called_at_ms: number }) | null;
	at_door: (QueuedCar & { called_at_ms: number | null; until_ms: number | null })[];
	waiting: QueuedCar[];
}
