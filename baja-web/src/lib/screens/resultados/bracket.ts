/**
 * Turns a tournament, as the API sends it, into what the page draws: a tree
 * from the quarter-finals to the final, a board for each round before them,
 * the links to each round and the placings.
 *
 * The rules of what a match shows (a tick, the races won, "W.O.", a dash) and
 * of when a round is a board and when it is part of the tree come from
 * BajaOvrLay's bracket, which shows the same data on the stream:
 * https://github.com/jbresolin/bajaovrlay, packages/graphics/bracket
 * (matchResults.ts and bracketSteps.ts).
 *
 * The API sends every round from the moment the bracket is made, with the
 * undecided places marked as "winner of match 97". So the page has its final
 * size from the start, and nothing moves when a result arrives.
 *
 * Seeds are not read here at all: while spoilers apply they would give the
 * hidden scores away.
 */
import type { TournamentAnswer, TournamentMatch, TournamentSlot } from '#lib/api/types.ts';
import { cleanName } from './formatting';

/** A round with more matches than this is a board; the others make the tree. */
const MOST_MATCHES_IN_TREE = 4;

const FINAL = 0;
const SEMIFINALS = 1;
const THIRD_PLACE = -1;

/** The API's round numbers: what each is called as a title, on a link, and as the origin of a car. */
const ROUND_NAMES: Record<number, { title: string; link: string; origin: string }> = {
	[-1]: { title: 'Disputa de 3º lugar', link: '3º lugar', origin: '3º lugar' },
	0: { title: 'Final', link: 'Final', origin: 'Final' },
	1: { title: 'Semifinais', link: 'Semis', origin: 'Semifinal' },
	2: { title: 'Quartas de final', link: 'Quartas', origin: 'Quartas' },
	3: { title: 'Oitavas de final', link: 'Oitavas', origin: 'Oitavas' },
	4: { title: '16 avos de final', link: '16 avos', origin: '16 avos' },
	5: { title: '32 avos de final', link: '32 avos', origin: '32 avos' },
	6: { title: '64 avos de final', link: '64 avos', origin: '64 avos' }
};

export interface BracketCar {
	carNumber: number;
	teamName: string;
	/** Empty when the event has no short name for the school. */
	schoolName: string;
}

export type Outcome = 'winner' | 'loser' | 'undecided';

/** What is written beside a car: its result in the match. */
export type MatchResult =
	/** The winner of a single race. */
	| { kind: 'tick' }
	/** The races won, in a "Melhor de 3". */
	| { kind: 'wins'; wins: number }
	/** Went through without racing. */
	| { kind: 'walkover' }
	/** Not decided yet. */
	| { kind: 'dash' }
	/** The loser of a single race: the tick on the other side says it. */
	| { kind: 'blank' };

export type BracketSlot =
	| { kind: 'car'; car: BracketCar; outcome: Outcome; result: MatchResult }
	/** Nobody: the other car goes through without racing. */
	| { kind: 'bye' }
	/** Not known yet. The text says where the car comes from. */
	| { kind: 'open'; text: string };

export interface BracketMatch {
	matchId: number;
	/** 1 for the first match of its round: the number in "Vencedor de Quartas 2". */
	position: number;
	slots: [BracketSlot, BracketSlot];
	/** The car that won, or null while it is undecided. */
	winner: number | null;
}

export interface BracketRound {
	/** The API's number: 0 is the final, 1 the semifinals, 2 the quarter-finals... */
	round: number;
	title: string;
	/** The matches to draw, in order. */
	matches: BracketMatch[];
	/** Cars that went through a first round without an opponent: shown as a list apart. */
	passedDirectly: BracketCar[];
}

export interface RoundLink {
	round: number;
	name: string;
	decided: number;
	total: number;
	/** The round being raced: the earliest one with a match to decide. */
	isCurrent: boolean;
}

export interface Placing {
	/** "1º", or "3º-4º" for both semifinal losers when there is no match for third place. */
	label: string;
	/** 1, 2 or 3 to colour it; null for the others. */
	podiumPlace: 1 | 2 | 3 | null;
	/** Null until the final is decided: its place on the page is kept. */
	car: BracketCar | null;
}

export interface Bracket {
	/** The rounds of the tree, first one first. Empty when they do not make a tree. */
	tree: BracketRound[];
	/** Drawn at the foot of the tree. Null without a tree, or without that match. */
	thirdPlace: BracketRound | null;
	/** The rounds drawn as boards, the latest first. */
	boards: BracketRound[];
	links: RoundLink[];
	placings: Placing[];
	/** Every car of the bracket, by its number. */
	carsByNumber: Map<number, BracketCar>;
}

type ApiRound = TournamentAnswer['rounds'][number];

// ---- One match ---------------------------------------------------------------

function carOf(slot: TournamentSlot): BracketCar | null {
	if (slot.type !== 'team' || !slot.team) return null;
	const { number, short_name, school_short } = slot.team;
	return {
		carNumber: number,
		teamName: cleanName(short_name ?? '') || `Carro ${number}`,
		schoolName: cleanName(school_short ?? '')
	};
}

function resultOf(match: TournamentMatch, slot: TournamentSlot, outcome: Outcome): MatchResult {
	if (match.slots.some((other) => other.type === 'bye')) {
		return outcome === 'winner' ? { kind: 'walkover' } : { kind: 'dash' };
	}
	// "0 x 0" would look like a result. So the races won are shown from the
	// first race on; a "Melhor de 3" given to a car without racing has a tick.
	const someRaceWasWon = match.slots.some((other) => (other.wins ?? 0) > 0);
	if (match.best_of !== null && someRaceWasWon) return { kind: 'wins', wins: slot.wins ?? 0 };
	if (outcome === 'winner') return { kind: 'tick' };
	return { kind: outcome === 'loser' ? 'blank' : 'dash' };
}

/** "Quartas 2", for each match id: how the page speaks of a match. */
function originNames(rounds: ApiRound[]): Map<number, string> {
	const names = new Map<number, string>();
	for (const { round, name, matches } of rounds) {
		matches.forEach((match, index) => {
			const origin = ROUND_NAMES[round]?.origin ?? name;
			// The non-breaking spaces (\u00a0) keep the name in one piece when the text wraps.
			names.set(match.match_id, `${origin} ${index + 1}`.replaceAll(' ', '\u00a0'));
		});
	}
	return names;
}

function buildSlot(match: TournamentMatch, slot: TournamentSlot | undefined, origins: Map<number, string>): BracketSlot {
	if (slot === undefined) return { kind: 'open', text: 'A definir' };
	if (slot.type === 'bye') return { kind: 'bye' };
	const car = carOf(slot);
	if (car) {
		const outcome = match.winner === null ? 'undecided' : match.winner === car.carNumber ? 'winner' : 'loser';
		return { kind: 'car', car, outcome, result: resultOf(match, slot, outcome) };
	}
	const origin = slot.from_match === undefined ? undefined : origins.get(slot.from_match);
	if (slot.type !== 'pending' || origin === undefined) return { kind: 'open', text: 'A definir' };
	return { kind: 'open', text: `${slot.takes === 'loser' ? 'Perdedor' : 'Vencedor'} de ${origin}` };
}

function buildRound({ round, name, matches }: ApiRound, isFirst: boolean, isBoard: boolean, origins: Map<number, string>): BracketRound {
	const all = matches.map((match, index): BracketMatch => ({
		matchId: match.match_id,
		position: index + 1,
		slots: [buildSlot(match, match.slots[0], origins), buildSlot(match, match.slots[1], origins)],
		winner: match.winner
	}));
	// Only in the first round, where every car is known from the start: in a
	// later one, a match would jump to the list when its car arrives.
	const isListedApart = (match: BracketMatch) => isBoard && isFirst && hasBye(match) && carsOf(match).length > 0;
	return {
		round,
		title: ROUND_NAMES[round]?.title ?? name,
		matches: all.filter((match) => !isListedApart(match)),
		passedDirectly: all.filter(isListedApart).flatMap(carsOf)
	};
}

function hasBye(match: BracketMatch): boolean {
	return match.slots.some((slot) => slot.kind === 'bye');
}

/** The cars already known in a match: two, one or none. */
export function carsOf(match: BracketMatch): BracketCar[] {
	return match.slots.flatMap((slot) => (slot.kind === 'car' ? [slot.car] : []));
}

// ---- Do the rounds make a tree? ------------------------------------------------

/** Whether a slot can hold who comes out of a match, as far as it is known. */
function canComeFrom(slot: TournamentSlot, feeder: TournamentMatch): boolean {
	if (slot.type === 'pending') return slot.from_match === feeder.match_id && slot.takes !== 'loser';
	const car = carOf(slot);
	if (car === null) return true;
	// The winner, or either car while there is none: a judge who undoes a
	// result saves the two matches one after the other, and in between the
	// tree must not disappear from the page.
	if (feeder.winner !== null) return feeder.winner === car.carNumber;
	return feeder.slots.some((other) => carOf(other)?.carNumber === car.carNumber);
}

/**
 * Whether match i of each round receives the winners of matches 2i and 2i + 1
 * of the round before, counting from 0. The lines of the tree say exactly
 * that, so a bracket where it is not true must not be drawn as one.
 */
export function roundsMakeATree(rounds: ApiRound[]): boolean {
	const last = rounds.at(-1);
	if (last?.round !== FINAL || last.matches.length !== 1) return false;
	return rounds.slice(1).every((round, index) => {
		const before = rounds[index];
		if (before.round !== round.round + 1 || before.matches.length !== round.matches.length * 2) return false;
		return round.matches.every(({ slots: [one, other] }, i) => {
			const first = before.matches[2 * i];
			const second = before.matches[2 * i + 1];
			if (one === undefined || other === undefined) return false;
			return (canComeFrom(one, first) && canComeFrom(other, second)) || (canComeFrom(one, second) && canComeFrom(other, first));
		});
	});
}

// ---- The placings ---------------------------------------------------------------

/** The winner and the loser of a decided match, or two nulls. */
function winnerAndLoser(match: BracketMatch | undefined): [BracketCar | null, BracketCar | null] {
	if (!match || match.winner === null) return [null, null];
	const cars = carsOf(match);
	return [
		cars.find((car) => car.carNumber === match.winner) ?? null,
		cars.find((car) => car.carNumber !== match.winner) ?? null
	];
}

function buildPlacings(rounds: BracketRound[]): Placing[] {
	const matchesOf = (number: number) => rounds.find(({ round }) => round === number)?.matches ?? [];
	const [first, second] = winnerAndLoser(matchesOf(FINAL)[0]);
	// All of them appear together, once the final is decided.
	const isOver = first !== null;

	const placings: Placing[] = [
		{ label: '1º', podiumPlace: 1, car: first },
		{ label: '2º', podiumPlace: 2, car: second }
	];
	const thirdPlace = matchesOf(THIRD_PLACE)[0];
	if (thirdPlace) {
		const [third, fourth] = isOver ? winnerAndLoser(thirdPlace) : [null, null];
		placings.push({ label: '3º', podiumPlace: 3, car: third }, { label: '4º', podiumPlace: null, car: fourth });
	} else {
		// Nobody raced for third place: the two are equal, and the page says so.
		for (const semifinal of matchesOf(SEMIFINALS)) {
			placings.push({ label: '3º-4º', podiumPlace: null, car: isOver ? winnerAndLoser(semifinal)[1] : null });
		}
	}
	return placings;
}

// ---- The whole bracket ------------------------------------------------------------

export function buildBracket(apiRounds: ApiRound[]): Bracket {
	const origins = originNames(apiRounds);
	// The first round first, then the final; the match for third place last.
	const inOrder = [...apiRounds].sort((a, b) => b.round - a.round);
	const mainRounds = inOrder.filter(({ round }) => round !== THIRD_PLACE);

	const smallRounds = mainRounds.filter(({ matches }) => matches.length <= MOST_MATCHES_IN_TREE);
	const hasTree = roundsMakeATree(smallRounds);
	const isBoard = (round: ApiRound) => !hasTree || !(smallRounds.includes(round) || round.round === THIRD_PLACE);

	const rounds = inOrder.map((round) => buildRound(round, round === inOrder[0], isBoard(round), origins));
	const boardNumbers = new Set(inOrder.filter(isBoard).map(({ round }) => round));

	// Boards: the latest round first. The tree's links come first, in its order.
	const boards = rounds.filter(({ round }) => boardNumbers.has(round)).sort((a, b) => a.round - b.round);
	const tree = rounds.filter(({ round }) => round !== THIRD_PLACE && !boardNumbers.has(round));
	const thirdPlace = rounds.find(({ round }) => round === THIRD_PLACE && !boardNumbers.has(round)) ?? null;

	const isOpen = ({ matches }: BracketRound) => matches.some(({ winner }) => winner === null);
	const current = rounds.find((round) => round.round !== THIRD_PLACE && isOpen(round));

	const carsByNumber = new Map<number, BracketCar>();
	for (const slot of apiRounds.flatMap(({ matches }) => matches).flatMap(({ slots }) => slots)) {
		const car = carOf(slot);
		if (car) carsByNumber.set(car.carNumber, car);
	}

	return {
		tree,
		thirdPlace,
		boards,
		links: [...tree, ...boards].map((round) => ({
			round: round.round,
			name: ROUND_NAMES[round.round]?.link ?? round.title,
			decided: round.matches.filter(({ winner }) => winner !== null).length,
			total: round.matches.length,
			isCurrent: round === current
		})),
		placings: buildPlacings(rounds),
		carsByNumber
	};
}

// ---- One team's way, for the team page ------------------------------------------------

export interface TeamMatch {
	matchId: number;
	roundName: string;
	outcome: Outcome;
	/** Who it raced against: a car, nobody, or whoever wins another match. */
	opponent: BracketSlot;
	/** "2 × 1" in a "Melhor de 3", its own races first. */
	score: string | null;
}

export interface TeamTournament {
	/** The team, or null when it is not in the tournament. */
	car: BracketCar | null;
	/** "2º lugar", once the final is decided and the team is among the first four. */
	placing: string | null;
	/** In the order they are raced. */
	matches: TeamMatch[];
}

export function teamInTournament(apiRounds: ApiRound[], carNumber: number): TeamTournament {
	const origins = originNames(apiRounds);
	const matches = [...apiRounds]
		.sort((a, b) => b.round - a.round)
		.flatMap(({ round, name, matches: ofRound }) =>
			ofRound.flatMap((match): TeamMatch[] => {
				const slots = match.slots.map((slot) => buildSlot(match, slot, origins));
				const own = slots.find((slot) => slot.kind === 'car' && slot.car.carNumber === carNumber);
				const opponent = slots.find((slot) => slot !== own);
				if (own?.kind !== 'car' || !opponent) return [];
				const bothWins = opponent.kind === 'car' && own.result.kind === 'wins' && opponent.result.kind === 'wins';
				return [{
					matchId: match.match_id,
					roundName: ROUND_NAMES[round]?.origin ?? name,
					outcome: own.outcome,
					opponent,
					score: bothWins ? `${(own.result as { wins: number }).wins} × ${(opponent.result as { wins: number }).wins}` : null
				}];
			})
		);
	const { placings, carsByNumber } = buildBracket(apiRounds);
	const placing = placings.find(({ car }) => car?.carNumber === carNumber);
	return { car: carsByNumber.get(carNumber) ?? null, placing: placing ? `${placing.label} lugar` : null, matches };
}
