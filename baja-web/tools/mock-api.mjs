/**
 * A stand-in for the results API, for trying the page without the real one.
 *
 *   npm run mock-api            (listens on http://localhost:8787)
 *   npm run dev:mock            (in another terminal)
 *
 * SITE=formula before both commands gives Fórmula's site and its events.
 *
 * It serves made-up events with the same shapes as docs/results-api.md:
 *   26BR  a finished event: overall table, enduro table, a tournament.
 *         Some "Dinâmicas" cells carry a discarded (struck-through) score.
 *   00NE  a RUNNING event: scores, the live race and a tournament change every
 *         few seconds, so you can see how the page behaves during an event
 *   18BR  an old finished event with no recorded dates or place
 *   97FO  Fórmula's: two classes, each with its own provas and overall
 *
 * All teams, schools and scores are invented.
 */
import { createServer } from 'node:http';

const PORT = Number(process.env.PORT ?? 8787);
const startedAtMs = Date.now();

const SCHOOLS = ['Universidade Federal do Vale Verde', 'Instituto Tecnológico da Serra', 'Faculdade de Engenharia do Litoral', 'Universidade Estadual do Planalto', 'Centro Universitário das Araucárias'];
const NAMES = ['Araucária', 'Sabiá', 'Jangada', 'Minuano', 'Ipê', 'Tucano', 'Carcará', 'Mandacaru', 'Pequi', 'Jatobá', 'Capivara', 'Tatu', 'Quero-Quero'];

function makeTeams(count) {
	return Array.from({ length: count }, (_, index) => ({
		number: index + 1,
		name: `${NAMES[index % NAMES.length]} Baja${index >= NAMES.length ? ' ' + (Math.floor(index / NAMES.length) + 1) : ''}`,
		school: SCHOOLS[index % SCHOOLS.length],
		state: ['SP', 'MG', 'RS', 'PE', 'PR'][index % 5],
		disqualified: false
	}));
}

/** A repeatable "random" number between 0 and 1 for a team and a purpose. */
function pseudoRandom(seed) {
	const x = Math.sin(seed * 12.9898) * 43758.5453;
	return x - Math.floor(x);
}

function overallTable(eventId, teams, isRunning, ending = 'GER', name = 'Geral') {
	// While running, each team's enduro score creeps up at its own pace, so
	// the ranking changes from time to time.
	const minutesRunning = isRunning ? (Date.now() - startedAtMs) / 60000 : 0;
	const scored = teams.map((team) => {
		const safety = Math.round(pseudoRandom(team.number) * 10) * -1;
		const design = Math.round((120 + pseudoRandom(team.number + 100) * 140) * 100) / 100;
		const dynamics = Math.round((90 + pseudoRandom(team.number + 200) * 160) * 100) / 100;
		const enduroPace = 20 + pseudoRandom(team.number + 300) * 60;
		const enduro = Math.round((isRunning ? Math.min(400, minutesRunning * enduroPace) : 100 + pseudoRandom(team.number + 400) * 300) * 100) / 100;
		const total = Math.round((safety + design + dynamics + enduro) * 100) / 100;
		return { team, values: [team.state, null, safety, design, dynamics, enduro, total], total };
	});
	scored.sort((a, b) => b.total - a.total);
	return {
		event_id: eventId,
		resultado_id: `${eventId}_${ending}`,
		name,
		spoilers_active: false,
		prova_state: null,
		ranking: { by: 'Total', order: 'desc' },
		columns: [
			{ header: 'Pos', kind: 'position', ranking: false },
			{ header: '#', kind: 'team_number', ranking: false },
			{ header: 'Equipe', kind: 'team', ranking: false },
			...['Região', 'Penalidade', 'Segurança', 'Projeto', 'Dinâmicas', 'Enduro'].map((header) => ({ header, kind: 'formula', ranking: false })),
			{ header: 'Total', kind: 'formula', ranking: true }
		],
		rows: scored.map((entry, index) => ({
			position: index + 1,
			team: entry.team,
			cells: [
				...[index + 1, entry.team.number, entry.team.name].map((raw) => ({ raw, display: raw })),
				...entry.values.map((raw, valueIndex) => ({ raw, display: displayFor(raw, valueIndex, entry.team.number) }))
			]
		}))
	};
}

/**
 * What the official page would show for a value of the overall table.
 * The total is bold; every third team has a discarded second attempt in
 * "Dinâmicas" (value 4), struck through under the one that counts.
 */
function displayFor(raw, valueIndex, teamNumber) {
	const isTotal = valueIndex === 6;
	const isDynamics = valueIndex === 4;
	if (isTotal) return `<b>${raw}</b>`;
	if (isDynamics && teamNumber % 3 === 0) return `<b>${raw}</b><br /> <s>${(raw - 31.5).toFixed(2)}</s>`;
	return raw;
}

/** The state of the prova a table is made of. A running one began 85 minutes before the mock did. */
function provaState(provaId, isRunning) {
	return {
		prova_id: provaId,
		status: isRunning ? 'partial' : 'final',
		elapsed_ms: isRunning ? 85 * 60000 + Date.now() - startedAtMs : null,
		updated_at_ms: isRunning ? Date.now() - 20000 : Date.UTC(2026, 2, 28, 13, 0)
	};
}

function enduroTable(eventId, teams, ending = 'END') {
	const scored = teams.map((team) => ({ team, laps: 30 + Math.floor(pseudoRandom(team.number + 500) * 30) }));
	scored.sort((a, b) => b.laps - a.laps);
	return {
		event_id: eventId, resultado_id: `${eventId}_${ending}`, name: 'Enduro', spoilers_active: false,
		prova_state: provaState(ending, eventId === '00NE'),
		ranking: { by: 'Voltas', order: 'desc' },
		columns: [
			{ header: 'Pos', kind: 'position', ranking: false }, { header: '#', kind: 'team_number', ranking: false },
			{ header: 'Equipe', kind: 'team', ranking: false }, { header: 'Voltas', kind: 'formula', ranking: true },
			{ header: 'Pontos', kind: 'formula', ranking: false }
		],
		rows: scored.map((entry, index) => ({
			position: index + 1, team: entry.team,
			cells: [{ raw: index + 1 }, { raw: entry.team.number }, { raw: entry.team.name }, { raw: entry.laps }, { raw: Math.round(entry.laps * 6.7 * 100) / 100 }]
		}))
	};
}

/**
 * A dynamic event with several attempts per team, as the real
 * "Manobrabilidade": cones and gates are shown with <img class='cone'> and
 * <img class='gate'>, the best corrected time is bold, and a status is
 * coloured with a <span style='color:...'>.
 */
function manoeuvrabilityTable(eventId, teams) {
	const scored = teams.slice(0, 8).map((team) => {
		const attempts = [0, 1, 2].map((attempt) => {
			const time = Math.round((31 + pseudoRandom(team.number * 7 + attempt) * 12) * 100) / 100;
			const cones = Math.floor(pseudoRandom(team.number + attempt * 11) * 4) % 3;
			const gates = attempt === 0 && team.number % 3 === 0 ? 1 : 0;
			return { time, cones, gates, corrected: Math.round((time + cones * 2 + gates * 10) * 100) / 100 };
		});
		const best = Math.min(...attempts.map((attempt) => attempt.corrected));
		const penalties = (attempt) => {
			const parts = [];
			if (attempt.cones) parts.push(`${attempt.cones}<img class='cone'>`);
			if (attempt.gates) parts.push(`${attempt.gates}<img class='gate'>`);
			return parts.length ? ` (${parts.join('/')})` : '';
		};
		const approved = team.number % 4 !== 0;
		return {
			team, best,
			cells: [
				{ raw: attempts.map((a) => a.time), display: attempts.map((a) => `${a.time}${penalties(a)}`).join('<br /> ') },
				{ raw: attempts.map((a) => a.corrected), display: attempts.map((a) => (a.corrected === best ? `<b>${a.corrected}</b>` : `${a.corrected}`)).join('<br /> ') },
				{ raw: approved ? 'APROVADO' : 'NOK', display: `<span style='color:${approved ? 'green' : 'red'}; font-weight:bold'>${approved ? 'APROVADO' : 'NOK'}</span>` },
				{ raw: Math.round((60 - best) * 100) / 100, display: Math.round((60 - best) * 100) / 100 }
			]
		};
	});
	scored.sort((a, b) => a.best - b.best);
	return {
		event_id: eventId, resultado_id: `${eventId}_MAN`, name: 'Manobrabilidade', spoilers_active: false,
		prova_state: provaState('MAN', false),
		ranking: { by: 'Pontos', order: 'desc' },
		columns: [
			{ header: 'Pos', kind: 'position', ranking: false }, { header: '#', kind: 'team_number', ranking: false },
			{ header: 'Equipe', kind: 'team', ranking: false }, { header: 'Tempo', kind: 'list', ranking: false },
			{ header: 'Tempo Corrigido', kind: 'list', ranking: false }, { header: 'Inspeção', kind: 'formula', ranking: false },
			{ header: 'Pontos', kind: 'formula', ranking: true }
		],
		rows: scored.map((entry, index) => ({
			position: index + 1, team: entry.team,
			cells: [...[index + 1, entry.team.number, entry.team.name].map((raw) => ({ raw, display: raw })), ...entry.cells]
		}))
	};
}

function liveRace(eventId, teams) {
	const elapsedMs = 600000 + (Date.now() - startedAtMs) * 20; // the mock race runs 20x faster than real time
	const statuses = ['running', 'running', 'running', 'running', 'in_pit', 'running', 'late', 'running', 'stopped', 'running', 'fueling', 'out'];
	const cars = teams.map((team, index) => {
		const lapMs = 105000 + pseudoRandom(team.number + 600) * 30000;
		const laps = Math.floor(elapsedMs / lapMs);
		return { number: team.number, team: team.name, school: team.school, laps, last_lap_ms: Math.round(lapMs + pseudoRandom(laps + team.number) * 4000), best_lap_ms: Math.round(lapMs), status: statuses[index % statuses.length], lapMs };
	});
	cars.sort((a, b) => b.laps - a.laps || a.lapMs - b.lapMs);
	return {
		event_id: eventId, prova_id: 'ZZL', name: 'Enduro de teste', simulation: true,
		clock: { state: 'running', elapsed_ms: Math.round(elapsedMs), server_time_ms: Date.now() },
		cars: cars.map(({ lapMs: _lapMs, ...car }, index) => ({ position: car.laps > 0 ? index + 1 : null, ...car }))
	};
}

/** Who meets whom in the first round, so that the two best can only meet in the final: 1-16, 8-9, 4-13... */
function pairSeeds(places) {
	let order = [1];
	while (order.length < places) order = order.flatMap((seed) => [seed, order.length * 2 + 1 - seed]);
	return order;
}

const ROUND_NAMES = { 0: 'Final', 1: 'Semifinais', 2: 'Quartas de final', 3: 'Oitavas de Final', 4: '16 avos de Final', 5: '32 avos de Final' };

/**
 * A tournament with every car of the event. In a running event a race ends
 * every 6 seconds, and it starts over some time after the final.
 */
function tournament(eventId, teams, isRunning) {
	const places = 2 ** Math.ceil(Math.log2(teams.length));
	let racesLeft = isRunning ? Math.floor((Date.now() - startedAtMs) / 6000) % (places * 2) : Infinity;
	let matchId = 1;
	const slot = (team, wins = null) => ({
		type: 'team',
		team: { number: team.number, short_name: team.name.replace(' Baja', ''), school_short: `UF${team.state}` },
		// As the real API: none while the event runs.
		seed: isRunning ? null : team.number,
		wins
	});

	/** Races a match, if its two cars are known and there is a race left. A side is { team }, { bye } or { from, takes }. */
	function race([one, other], round) {
		const bestOf = round <= 1 ? 3 : null;
		const match = { match_id: matchId++, best_of: bestOf, slots: [], winner: null };
		const wins = [0, 0];
		let winner = null;
		if (other.bye) winner = one.team;
		else if (one.team && other.team) {
			while (winner === null && racesLeft > 0) {
				racesLeft--;
				const side = pseudoRandom(match.match_id * 7 + wins[0] + wins[1]) > 0.4 ? 0 : 1;
				wins[side]++;
				if (bestOf === null || wins[side] === 2) winner = [one, other][side].team;
			}
		}
		match.winner = winner?.number ?? null;
		match.slots = [one, other].map((side, index) => {
			if (side.bye) return { type: 'bye' };
			if (side.team) return slot(side.team, bestOf === null ? null : wins[index]);
			return { type: 'pending', from_match: side.from, takes: side.takes };
		});
		const loser = winner && [one, other].find((side) => side.team !== winner)?.team;
		const comesOut = (team, takes) => (team ? { team } : { from: match.match_id, takes });
		return { match, winner: comesOut(winner, 'winner'), loser: comesOut(loser, 'loser') };
	}

	const rounds = [];
	let sides = pairSeeds(places).map((seed) => (teams[seed - 1] ? { team: teams[seed - 1] } : { bye: true }));
	let losers = [];
	for (let round = Math.log2(places) - 1; round >= 0; round--) {
		// Raced before the final, but sent after it, as the real API does.
		const thirdPlace = round === 0 ? { round: -1, name: 'Disputa 3° lugar', matches: [race(losers, 0).match] } : null;
		const raced = [];
		for (let i = 0; i < sides.length; i += 2) raced.push(race([sides[i], sides[i + 1]], round));
		rounds.push({ round, name: ROUND_NAMES[round], matches: raced.map(({ match }) => match) });
		if (thirdPlace) rounds.push(thirdPlace);
		sides = raced.map(({ winner }) => winner);
		losers = raced.map(({ loser }) => loser);
	}
	return { event_id: eventId, resultado_id: `${eventId}_SPR`, name: 'Chaveamento Super Prime', spoilers_active: false, rounds };
}

const BAJA = { id: 'BAJA', name: 'Baja SAE BRASIL', site: 'BAJA' };
const FORMULA = { id: 'FORMULA', name: 'Fórmula SAE', site: 'FORMULA' };

/** Each site's address lists its own program's events. */
function eventList() {
	const entry = (id, name, year, isDefault) => ({
		event: { id, name, title: name, year, type: 'Nacional', location: null, dates: null, listed: true, test: false },
		status: { default_event: isDefault, finished: !EVENTS[id].isRunning, spoilers_active: false },
		url: `/resultados/evento.php?evt=${id}`
	});
	if (process.env.SITE === 'formula') return { events: [entry('97FO', 'Competição Fórmula de teste', 2097, true)] };
	return {
		events: [
			entry('26BR', '31ª Competição Baja SAE BRASIL', 2026, true),
			entry('00NE', 'Evento de teste em andamento', 2026, false),
			entry('18BR', '24ª Competição Baja SAE&nbsp;BRASIL - PETROBRAS', 2018, false)
		]
	};
}

/** Fórmula's two classes. Electric cars are stored as 100 + their number. */
const CLASSES = [
	{ name: 'Combustão', overall: 'GEC', enduro: 'ENC', hasTeam: (number) => number < 100 },
	{ name: 'Elétrico', overall: 'GEE', enduro: 'ENE', hasTeam: (number) => number >= 100 }
];

function formulaEventAnswer(eventId) {
	return {
		event: { id: eventId, name: 'Competição Fórmula de teste', title: 'Fórmula de teste', year: 2097, type: 'Nacional', program: FORMULA, location: 'em Lugar Nenhum - SP', dates: '1 a 4 de Agosto de 2097', test: false },
		status: { default_event: true, finished: true, spoilers_active: false },
		resultados: CLASSES.flatMap(({ name, overall, enduro }) => [
			{ id: `${eventId}_${overall}`, name: `Geral - ${name}`, group: name, type: 'table', provas: [enduro] },
			{ id: `${eventId}_${enduro}`, name: 'Enduro', group: name, type: 'table', provas: [enduro] }
		]),
		provas: []
	};
}

function formulaTable(eventId, teams, id) {
	for (const { name, overall, enduro, hasTeam } of CLASSES) {
		const classTeams = teams.filter((team) => hasTeam(team.number));
		if (id === `${eventId}_${overall}`) return overallTable(eventId, classTeams, false, overall, `Geral - ${name}`);
		if (id === `${eventId}_${enduro}`) return enduroTable(eventId, classTeams, enduro);
	}
	return null;
}

function eventAnswer(eventId, isRunning) {
	const table = (suffix, name, group) => ({ id: `${eventId}_${suffix}`, name, group, type: 'table', provas: [suffix] });
	return {
		event: eventId === '18BR'
			? { id: eventId, name: '24ª Competição Baja SAE&nbsp;BRASIL - PETROBRAS', title: 'Baja SAE BRASIL - PETROBRAS 2018', year: 2018, type: 'Nacional', program: BAJA, location: null, dates: null, test: false }
			: { id: eventId, name: isRunning ? 'Evento de teste em andamento' : '31ª Competição Baja SAE BRASIL', title: 'Baja SAE BRASIL', year: 2026, type: 'Nacional', program: BAJA, location: 'em São José dos Campos - SP', dates: '25 a 29 de Março de 2026', test: false },
		status: { default_event: !isRunning, finished: !isRunning, spoilers_active: false },
		resultados: [
			table('END', 'Enduro', 'Enduro'),
			...(isRunning ? [] : [table('MAN', 'Manobrabilidade', 'Dinâmicas')]),
			{ id: `${eventId}_SPR`, name: 'Super Prime', group: 'Dinâmicas', type: 'tournament', provas: ['SPR'] },
			table('GER', 'Geral', null)
		],
		provas: isRunning ? [{ id: 'ZZL', name: 'Enduro de teste', status: 'partial', lap_counted: true }] : [{ id: 'END', name: 'Enduro', status: 'final', lap_counted: false }]
	};
}

const EVENTS = {
	'26BR': { teams: makeTeams(51), isRunning: false },
	'00NE': { teams: makeTeams(12), isRunning: true },
	'18BR': { teams: makeTeams(20), isRunning: false },
	'97FO': {
		teams: [...makeTeams(14), ...makeTeams(6).map((team) => ({ ...team, number: team.number + 100 }))].map((team) => ({
			...team,
			name: team.name.replace('Baja', team.number >= 100 ? 'Racing Elétrico' : 'Racing')
		})),
		isRunning: false
	}
};

/** Every car number of the site's events is one permanent team, numbered the same. */
function permanentTeam(id) {
	const events = Object.entries(EVENTS)
		.filter(([eventId]) => (eventId === '97FO') === (process.env.SITE === 'formula'))
		.map(([eventId, { teams }]) => ({ event: eventList().events.find(({ event }) => event.id === eventId).event, car: teams.find(({ number }) => number === id) }))
		.filter(({ car }) => car);
	if (events.length === 0) return null;
	const { name, school, state } = events[0].car;
	const isAbroad = id % 17 === 0;
	return {
		team: {
			id, name, short_name: null, active: id % 9 !== 0, school, school_short: null, school_initials: null, campus: id % 5 === 0 ? 'Norte' : null,
			city: 'Cidade Inventada', state: isAbroad ? null : state, country: isAbroad ? 'AR' : 'BR', founded: 1990 + (id % 30),
			text: 'Uma equipe inventada.', links: [{ kind: 'site', address: 'https://example.org' }, { kind: 'instagram', address: 'https://example.org/instagram' }]
		},
		events: events.map(({ event, car }) => ({ event, cars: [{ number: id, name: car.name }] }))
	};
}

function permanentTeams() {
	return Array.from({ length: 120 }, (_, index) => permanentTeam(index + 1))
		.filter((answer) => answer !== null)
		.map(({ team: { founded: _founded, text: _text, links: _links, ...team }, events }) => ({ ...team, events: events.length, last_year: events[0].event.year }))
		.sort((one, other) => one.name.localeCompare(other.name, 'pt-BR'));
}

function answerFor(endpoint, query) {
	if (endpoint === 'eventos') return eventList();
	if (endpoint === 'equipespermanentes') return { teams: permanentTeams() };
	if (endpoint === 'equipepermanente') return permanentTeam(Number(query.get('id')));
	const eventId = query.get('evt');
	const event = EVENTS[eventId];
	if (!event) return null;
	if (endpoint === 'equipes') return { event_id: eventId, teams: event.teams.map((team) => ({ ...team, permanent_team_id: team.number })) };
	const id = query.get('id');
	if (eventId === '97FO') {
		if (endpoint === 'evento') return formulaEventAnswer(eventId);
		return endpoint === 'resultado' ? formulaTable(eventId, event.teams, id) : null;
	}
	if (endpoint === 'evento') return eventAnswer(eventId, event.isRunning);
	if (endpoint === 'resultado' && id === `${eventId}_GER`) return overallTable(eventId, event.teams, event.isRunning);
	if (endpoint === 'resultado' && id === `${eventId}_END`) return enduroTable(eventId, event.teams);
	if (endpoint === 'resultado' && id === `${eventId}_MAN` && !event.isRunning) return manoeuvrabilityTable(eventId, event.teams);
	if (endpoint === 'torneio' && id === `${eventId}_SPR`) return tournament(eventId, event.teams, event.isRunning);
	if (endpoint === 'corrida' && event.isRunning && query.get('p') === 'ZZL') return liveRace(eventId, event.teams);
	return null;
}

createServer((request, response) => {
	const url = new URL(request.url, 'http://localhost');
	const endpoint = /^\/resultados\/([a-z]+)\.php$/.exec(url.pathname)?.[1];
	const body = endpoint ? answerFor(endpoint, url.searchParams) : null;
	response.setHeader('Access-Control-Allow-Origin', '*');
	response.setHeader('Content-Type', 'application/json; charset=utf-8');
	if (body === null) {
		response.statusCode = 404;
		response.end(JSON.stringify({ success: false, error: 'Não encontrado.', code: 'not_found' }));
	} else {
		response.end(JSON.stringify(body));
	}
}).listen(PORT, () => console.log(`Mock results API on http://localhost:${PORT} (events 26BR, 00NE and 18BR; with SITE=formula, 97FO)`));
