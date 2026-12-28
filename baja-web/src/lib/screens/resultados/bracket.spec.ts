/*
 * Tests for bracket.ts: what the page shows of a tournament.
 *
 * Two kinds of data:
 *  - bracket-fixtures/: the six real brackets of the development database, as
 *    the API sends them. 23SU, 24SU and 25SU have 16 places; 24BR, 25BR and
 *    26BR have 64. All are finished.
 *  - small invented ones, for situations no real bracket has.
 *
 * To test a bracket that is still running, `rewind` takes a real, finished one
 * back in time: it hides the results from a certain match on.
 */
import { describe, expect, it } from 'vitest';
import type { TournamentAnswer, TournamentMatch, TournamentSlot } from '#lib/api/types.ts';
import br24 from './bracket-fixtures/24BR.json';
import br25 from './bracket-fixtures/25BR.json';
import br26 from './bracket-fixtures/26BR.json';
import su23 from './bracket-fixtures/23SU.json';
import su24 from './bracket-fixtures/24SU.json';
import su25 from './bracket-fixtures/25SU.json';
import { buildBracket, carsOf, roundsMakeATree, teamInTournament, type BracketSlot } from './bracket';

type Rounds = TournamentAnswer['rounds'];

const seed: [string, Rounds][] = [
	['23SU', su23.rounds],
	['24SU', su24.rounds],
	['25SU', su25.rounds],
	['24BR', br24.rounds],
	['25BR', br25.rounds],
	['26BR', br26.rounds]
];

const team = (number: number, wins: number | null = null): TournamentSlot => ({
	type: 'team',
	team: { number, short_name: `Equipe ${number}`, school_short: `E${number}` },
	wins
});
const winnerOf = (matchId: number): TournamentSlot => ({ type: 'pending', from_match: matchId, takes: 'winner' });
const loserOf = (matchId: number): TournamentSlot => ({ type: 'pending', from_match: matchId, takes: 'loser' });
const match = (match_id: number, one: TournamentSlot, other: TournamentSlot, winner: number | null = null, best_of: number | null = null): TournamentMatch => ({
	match_id, best_of, slots: [one, other], winner
});

/**
 * The bracket as it was before match `from` was raced: that match and the ones
 * after it have no winner, and the places they fill say "winner of match N".
 */
function rewind(rounds: Rounds, from: number): Rounds {
	const main = rounds.filter(({ round }) => round >= 0);
	const semifinals = main.find(({ round }) => round === 1)!.matches;
	return rounds.map((round) => ({
		...round,
		matches: round.matches.map((original, index) => ({
			...original,
			winner: original.match_id < from ? original.winner : null,
			slots: original.slots.map((slot, side): TournamentSlot => {
				const before = main[main.indexOf(round) - 1]?.matches[2 * index + side];
				const feeder = round.round === -1 ? semifinals[side] : before;
				if (feeder && feeder.match_id >= from) return round.round === -1 ? loserOf(feeder.match_id) : winnerOf(feeder.match_id);
				return { ...slot, wins: original.best_of === null ? null : original.match_id < from ? slot.wins : 0 };
			})
		}))
	}));
}

/** A slot in a few characters, to compare whole matches at a glance. */
function short(slot: BracketSlot): string {
	if (slot.kind === 'bye') return 'sem adversário';
	if (slot.kind === 'open') return slot.text.replaceAll('\u00a0', ' ');
	const result = slot.result.kind === 'wins' ? slot.result.wins : { tick: '✓', walkover: 'W.O.', dash: '–', blank: '' }[slot.result.kind];
	return `${slot.car.carNumber} ${result}`.trim();
}

describe('the brackets of the development database', () => {
	it.each(seed)('%s: the quarter-finals, semifinals and final are a tree, the rounds before are boards', (_event, rounds) => {
		// A round with more than 4 matches would make the tree too tall to see at once.
		const bracket = buildBracket(rounds);
		expect(bracket.tree.map(({ matches }) => matches.length)).toEqual([4, 2, 1]);
		expect(bracket.thirdPlace?.matches).toHaveLength(1);
		// Latest round first: during the event, it is the one people look for.
		const latestFirst = bracket.boards.map(({ round }) => round);
		expect(latestFirst).toEqual(rounds.length === 5 ? [3] : [3, 4, 5]);
	});

	it.each(seed)('%s: every round, also the large ones, feeds the next as the tree draws it', (_event, rounds) => {
		// The page checks this on the rounds of the tree only. The whole
		// bracket follows the same rule, so "Oitavas 3" is where people expect it.
		expect(roundsMakeATree(rounds.filter(({ round }) => round >= 0))).toBe(true);
	});

	it.each(seed)('%s: no car is lost between the matches and the list of those who passed directly', (_event, rounds) => {
		// Without this, a car could vanish from the page and its team would
		// think it was left out of the tournament.
		const firstRound = buildBracket(rounds).boards.at(-1)!;
		const shown = [...firstRound.matches.flatMap(carsOf), ...firstRound.passedDirectly].map(({ carNumber }) => carNumber);
		const sent = rounds[0].matches.flatMap(({ slots }) => slots).flatMap((slot) => slot.team?.number ?? []);
		expect(shown.sort((a, b) => a - b)).toEqual(sent.sort((a, b) => a - b));
	});

	it('26BR: the 6 real matches are apart from the 26 cars without an opponent', () => {
		const firstRound = buildBracket(br26.rounds).boards.at(-1)!;
		expect(firstRound.title).toBe('32 avos de final');
		expect(firstRound.matches).toHaveLength(6);
		expect(firstRound.passedDirectly).toHaveLength(26);
		// Each match keeps its number in the whole round, which "Vencedor de
		// 32 avos 10" refers to.
		expect(firstRound.matches.map(({ position }) => position)).toEqual([2, 10, 14, 18, 26, 30]);
	});

	it('23SU: 16 cars for 16 places, so nobody passed directly', () => {
		expect(buildBracket(su23.rounds).boards[0].passedDirectly).toEqual([]);
	});
});

describe('what a match shows', () => {
	it('26BR: a tick for a single race, the races won for a "Melhor de 3"', () => {
		const { tree, thirdPlace } = buildBracket(br26.rounds);
		const [quarterFinals, semifinals, final] = tree.map(({ matches }) => matches.map(({ slots }) => slots.map(short)));
		expect(quarterFinals[0]).toEqual(['6', '9 ✓']);
		expect(semifinals).toEqual([['9 1', '7 2'], ['5 2', '8 0']]);
		expect(final).toEqual([['7 0', '5 2']]);
		expect(thirdPlace!.matches[0].slots.map(short)).toEqual(['9 2', '8 0']);
	});

	it('a "Melhor de 3" that has not begun shows dashes, not 0 x 0', () => {
		// "0 x 0" looks like the result of a race that was run.
		const rounds = [{ round: 0, name: 'Final', matches: [match(1, team(7, 0), team(5, 0), null, 3)] }];
		expect(buildBracket(rounds).tree[0].matches[0].slots.map(short)).toEqual(['7 –', '5 –']);
	});

	it('a "Melhor de 3" half way shows the races won so far, and no winner', () => {
		const rounds = [{ round: 0, name: 'Final', matches: [match(1, team(7, 1), team(5, 0), null, 3)] }];
		const [first] = buildBracket(rounds).tree[0].matches;
		expect(first.slots.map(short)).toEqual(['7 1', '5 0']);
		expect(first.slots.map((slot) => slot.kind === 'car' && slot.outcome)).toEqual(['undecided', 'undecided']);
	});

	it('a "Melhor de 3" with a winner and no race counted shows the tick', () => {
		// The situation: the opponent does not turn up, and the judge only
		// marks who goes on. "0 x 0" with a winner would make no sense.
		const rounds = [{ round: 0, name: 'Final', matches: [match(1, team(7, 0), team(5, 0), 7, 3)] }];
		expect(buildBracket(rounds).tree[0].matches[0].slots.map(short)).toEqual(['7 ✓', '5']);
	});

	it('a car without an opponent inside the tree has "W.O." beside it', () => {
		// The situation: a small event with 7 cars. Its first round is already
		// part of the tree, which has no list of cars that passed directly.
		const rounds = [
			{ round: 1, name: 'Semifinais', matches: [match(1, team(1), { type: 'bye' }, 1), match(2, team(2), team(3))] },
			{ round: 0, name: 'Final', matches: [match(3, team(1), winnerOf(2))] }
		];
		expect(buildBracket(rounds).tree[0].matches[0].slots.map(short)).toEqual(['1 W.O.', 'sem adversário']);
	});

	it('a team without short names is shown by its number', () => {
		// Older events have none. An empty box would look like a missing car.
		const nameless: TournamentSlot = { type: 'team', team: { number: 12, short_name: null, school_short: null } };
		const rounds = [{ round: 0, name: 'Final', matches: [match(1, nameless, team(5))] }];
		expect(buildBracket(rounds).carsByNumber.get(12)).toEqual({ carNumber: 12, teamName: 'Carro 12', schoolName: '' });
	});

	it('something the page does not know is "A definir", never a crash', () => {
		const rounds = [{ round: 0, name: 'Final', matches: [match(1, { type: 'unknown' }, winnerOf(999))] }];
		expect(buildBracket(rounds).tree[0].matches[0].slots.map(short)).toEqual(['A definir', 'A definir']);
	});
});

describe('a bracket that is still running', () => {
	it('not started: every open place says where its car will come from', () => {
		const { tree, thirdPlace, boards, links } = buildBracket(rewind(su23.rounds, 1));
		expect(boards[0].matches[0].slots.map(short)).toEqual(['5 –', '18 –']);
		expect(tree[0].matches[1].slots.map(short)).toEqual(['Vencedor de Oitavas 3', 'Vencedor de Oitavas 4']);
		expect(tree[1].matches[0].slots.map(short)).toEqual(['Vencedor de Quartas 1', 'Vencedor de Quartas 2']);
		expect(tree[2].matches[0].slots.map(short)).toEqual(['Vencedor de Semifinal 1', 'Vencedor de Semifinal 2']);
		expect(thirdPlace!.matches[0].slots.map(short)).toEqual(['Perdedor de Semifinal 1', 'Perdedor de Semifinal 2']);
		expect(links.map(({ name, decided, total }) => `${name} ${decided}/${total}`)).toEqual(['Quartas 0/4', 'Semis 0/2', 'Final 0/1', 'Oitavas 0/8']);
	});

	it('half done: the links count the results and mark the round being raced', () => {
		// 26BR's round of 16 is matches 113 to 120. Here 113 to 117 were raced.
		const { links, tree } = buildBracket(rewind(br26.rounds, 118));
		expect(links.map(({ name, decided, total }) => `${name} ${decided}/${total}`)).toEqual([
			'Quartas 0/4', 'Semis 0/2', 'Final 0/1', 'Oitavas 5/8', '16 avos 16/16', '32 avos 6/6'
		]);
		expect(links.filter(({ isCurrent }) => isCurrent).map(({ name }) => name)).toEqual(['Oitavas']);
		expect(tree[0].matches[2].slots.map(short)).toEqual(['5 –', 'Vencedor de Oitavas 6']);
	});

	it.each(seed)('%s: has the same rounds and matches at every moment, so nothing moves', (_event, rounds) => {
		// The page is drawn from these numbers alone. If one of them changed
		// when a result arrives, matches would jump while people read them.
		const shape = (moment: Rounds) => {
			const { tree, thirdPlace, boards, links, placings } = buildBracket(moment);
			return {
				rounds: [...tree, ...(thirdPlace ? [thirdPlace] : []), ...boards].map(({ round, matches, passedDirectly }) => [round, matches.map(({ matchId }) => matchId), passedDirectly.length]),
				links: links.map(({ name, total }) => [name, total]),
				placings: placings.map(({ label }) => label)
			};
		};
		// The matches of a first round with byes are decided from the start, so
		// going back begins with the second round.
		const startOfSecondRound = rounds[1].matches[0].match_id;
		const lastMatch = Math.max(...rounds.flatMap(({ matches }) => matches).map(({ match_id }) => match_id));
		for (let moment = startOfSecondRound; moment <= lastMatch; moment++) {
			expect(shape(rewind(rounds, moment)), `before match ${moment}`).toEqual(shape(rounds));
		}
	});

	it('nothing is marked as being raced once all is decided', () => {
		expect(buildBracket(br26.rounds).links.some(({ isCurrent }) => isCurrent)).toBe(false);
	});
});

describe('a bracket of 128 places', () => {
	it('has one more board, "64 avos de final"', () => {
		// The largest the judge area can make. No event has had one yet.
		let matchId = 1;
		const rounds: Rounds = [{ round: 6, name: '64 avos de Final', matches: Array.from({ length: 64 }, (_, i) => match(matchId++, team(2 * i + 1), team(2 * i + 2))) }];
		for (let round = 5; round >= 0; round--) {
			const before = rounds.at(-1)!.matches;
			rounds.push({ round, name: '', matches: Array.from({ length: 2 ** round }, (_, i) => match(matchId++, winnerOf(before[2 * i].match_id), winnerOf(before[2 * i + 1].match_id))) });
		}
		const { boards, tree, links } = buildBracket(rounds);
		expect(boards.map(({ title, matches }) => `${title}: ${matches.length}`)).toEqual([
			'Oitavas de final: 8', '16 avos de final: 16', '32 avos de final: 32', '64 avos de final: 64'
		]);
		expect(tree).toHaveLength(3);
		expect(links).toHaveLength(7);
	});
});

describe('rounds that do not make a tree', () => {
	// 4 cars. The final receives the winners of matches 1 and 2.
	const semifinals = { round: 1, name: 'Semifinais', matches: [match(1, team(1), team(2), 1), match(2, team(3), team(4), 4)] };

	it('are shown only as boards when a car comes from the wrong match', () => {
		// Car 3 lost, but is in the final. A line from match 2 to it would tell
		// a lie, so no line is drawn; the matches themselves are all there.
		const final = { round: 0, name: 'Final', matches: [match(3, team(1), team(3))] };
		const bracket = buildBracket([semifinals, final]);
		expect(bracket.tree).toEqual([]);
		expect(bracket.boards.map(({ title }) => title)).toEqual(['Final', 'Semifinais']);
	});

	it('show the match for third place as a board too', () => {
		const final = { round: 0, name: 'Final', matches: [match(3, team(1), team(3))] };
		const thirdPlace = { round: -1, name: 'Disputa 3° lugar', matches: [match(4, team(2), team(4))] };
		const bracket = buildBracket([semifinals, final, thirdPlace]);
		expect(bracket.thirdPlace).toBeNull();
		expect(bracket.boards.map(({ title }) => title)).toEqual(['Disputa de 3º lugar', 'Final', 'Semifinais']);
	});

	it('are not a tree when an open place points to a match that is not beside it', () => {
		const wrong = { round: 0, name: 'Final', matches: [match(3, winnerOf(1), winnerOf(1))] };
		expect(roundsMakeATree([semifinals, wrong])).toBe(false);
	});

	it('are still a tree while a judge undoes a result', () => {
		// The situation: match 2 lost its winner and car 4 is still in the
		// final for a moment. A tree that vanished and came back would move the
		// whole page.
		const undone = { ...semifinals, matches: [semifinals.matches[0], match(2, team(3), team(4))] };
		const final = { round: 0, name: 'Final', matches: [match(3, team(1), team(4))] };
		expect(roundsMakeATree([undone, final])).toBe(true);
	});
});

describe('the placings', () => {
	const read = (rounds: Rounds) => buildBracket(rounds).placings.map(({ label, car }) => `${label} ${car?.carNumber ?? '–'}`);

	it('26BR: 1st and 2nd from the final, 3rd and 4th from their own match', () => {
		expect(read(br26.rounds)).toEqual(['1º 5', '2º 7', '3º 9', '4º 8']);
	});

	it('have their places from the start, empty until the final is decided', () => {
		// 26BR's final is match 127.
		expect(read(rewind(br26.rounds, 127))).toEqual(['1º –', '2º –', '3º –', '4º –']);
	});

	it('leave 3rd and 4th open when the final comes before their match', () => {
		// The match for third place is 128: here only the final was raced.
		expect(read(rewind(br26.rounds, 128))).toEqual(['1º 5', '2º 7', '3º –', '4º –']);
	});

	it('give both semifinal losers "3º-4º" when nobody raced for third place', () => {
		// They are equal. Any order between them would be invented.
		const withoutThirdPlace = br26.rounds.filter(({ round }) => round !== -1);
		expect(read(withoutThirdPlace)).toEqual(['1º 5', '2º 7', '3º-4º 9', '3º-4º 8']);
	});
});

describe('one team, for its own page', () => {
	const read = (rounds: Rounds, car: number) =>
		teamInTournament(rounds, car).matches.map(({ roundName, outcome, opponent, score }) =>
			[roundName, outcome, opponent.kind === 'car' ? opponent.car.carNumber : short(opponent), score ?? ''].join(' ').trim()
		);

	it('26BR: car 7 went through to the final and lost it', () => {
		expect(read(br26.rounds, 7)).toEqual([
			'32 avos winner sem adversário',
			'16 avos winner 12',
			'Oitavas winner 14',
			'Quartas winner 2',
			'Semifinal winner 9 2 × 1',
			'Final loser 5 0 × 2'
		]);
		expect(teamInTournament(br26.rounds, 7).placing).toBe('2º lugar');
	});

	it('shows the next match, also when the opponent is not known yet', () => {
		expect(read(rewind(br26.rounds, 118), 5).at(-1)).toBe('Quartas undecided Vencedor de Oitavas 6');
	});

	it('has nothing for a team that was not in the tournament', () => {
		expect(teamInTournament(br26.rounds, 999)).toEqual({ car: null, placing: null, matches: [] });
	});
});
