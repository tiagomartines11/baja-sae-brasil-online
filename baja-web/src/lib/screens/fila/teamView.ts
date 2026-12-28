/** What a team's screen says about one of its numbers. */
import type { TeamNumber, TeamQueue } from '#lib/api/appClient.ts';
import type { QueueAnswer } from '#lib/api/types.ts';
import { cars, timeLeft } from './texts.ts';

/**
 * Whether the team's own numbers, read some time ago, are still right, by the
 * queue as everybody sees it now. Only when they are not does the page ask for
 * them again: at the opening, every team takes a number within a minute, and
 * if each of these changes made every phone ask, the server would answer
 * thousands of questions about nothing.
 */
export function isTeamUpToDate(team: TeamQueue, queue: QueueAnswer): boolean {
	if (queue.version <= team.version) return true;
	const own = team.numbers.map(({ number, status, until_ms }) => `${number} ${status} ${until_ms}`);
	const seen = [
		...queue.at_door.filter(({ car }) => car === team.car).map(({ number, until_ms }) => `${number} at_door ${until_ms}`),
		...queue.waiting.filter(({ car }) => car === team.car).map(({ number }) => `${number} waiting null`)
	];
	return own.sort().join() === seen.sort().join();
}

export interface NumberView {
	title: string;
	detail: string;
	/** "door" is the moment they must not miss. */
	kind: 'line' | 'door' | 'late';
	/** Nobody is behind them: going to the end would change nothing. */
	isLast: boolean;
}

/**
 * @param queue the queue as everybody sees it. After the team's own press it may still
 *   be the one from before; then the place in line is not known yet.
 * @param ownVersion the version of the queue in which the team's number is as given
 */
export function numberView(own: TeamNumber, queue: QueueAnswer, ownVersion: number, nowMs: number): NumberView {
	if (own.status === 'at_door') {
		if (own.until_ms === null) return { title: 'É a sua vez!', detail: 'Venha para a porta da prova.', kind: 'door', isLast: false };
		const left = timeLeft(own.until_ms, nowMs);
		return left.isOver
			? { title: 'Tempo esgotado', detail: 'Venha já: quem cuida da fila pode chamar outro carro.', kind: 'late', isLast: false }
			: { title: 'É a sua vez!', detail: `Venha para a porta da prova. Tempo: ${left.text}`, kind: 'door', isLast: false };
	}
	const before = queue.version < ownVersion ? -1 : queue.waiting.findIndex(({ number }) => number === own.number);
	if (before === -1) return { title: 'Na fila', detail: 'Vendo o seu lugar…', kind: 'line', isLast: false };
	return {
		title: before === 0 ? 'Você é o próximo' : `${before + 1}º da fila`,
		detail: before === 0 ? 'Fique perto da porta da prova.' : before === 1 ? 'Falta 1 carro antes de você.' : `Faltam ${cars(before)} antes de você.`,
		kind: 'line',
		isLast: before === queue.waiting.length - 1
	};
}

/** What became of the last number, when there is no open one. */
export function endedText(last: TeamNumber | null): string {
	if (last === null) return 'Vocês ainda não têm senha nesta fila.';
	const number = `A senha ${last.number}`;
	switch (last.status) {
		case 'attended':
			return `${number} já foi atendida.`;
		case 'absent':
			return `${number} foi chamada e ninguém veio.`;
		case 'cancelled':
			return `${number} foi cancelada por quem cuida da fila.`;
		default:
			return `Vocês desistiram da senha ${last.number}.`;
	}
}
