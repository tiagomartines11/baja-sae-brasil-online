/** Small pieces of text the score screens share. */
import type { SaveAction, SaveProblem } from './outbox.ts';

/** "1 nota", "3 notas". */
export function count(number: number, one: string, many: string): string {
	return `${number} ${number === 1 ? one : many}`;
}

/** "Carro 14", "Carros 14 e 22", "Carros 14, 22, 31 e mais 2". */
export function carsText(numbers: number[]): string {
	if (numbers.length === 1) return `Carro ${numbers[0]}`;
	const named = numbers.length > 4 ? [...numbers.slice(0, 3).map(String), `mais ${numbers.length - 3}`] : numbers.map(String);
	return `Carros ${named.slice(0, -1).join(', ')} e ${named.at(-1)}`;
}

/** When a save that is only on the device will reach the server. */
export function laterText(isConnected: boolean): string {
	return isConnected ? 'O servidor ainda não salvou; o app continua tentando.' : 'Vai para o servidor assim que houver conexão.';
}

/** The hour of a server time: "2026-03-20 10:32:05" is "10:32". */
export function hourOf(at: string | null): string {
	return at === null ? '' : at.slice(11, 16);
}

/** "20/03 10:32": when it happened may be another day. */
export function dayAndHourOf(at: string | null): string {
	return at === null ? 'sem hora' : `${at.slice(8, 10)}/${at.slice(5, 7)} ${hourOf(at)}`;
}

/** The same, for the device's clock. */
export function hourOnDevice(milliseconds: number): string {
	const date = new Date(milliseconds);
	return [date.getHours(), date.getMinutes()].map((part) => String(part).padStart(2, '0')).join(':');
}

/** How long ago a phone was heard: "agora", "sem contato há 12 min". */
export function contactText(secondsAgo: number): string {
	// It calls every 10 seconds; one lost call is nothing to report.
	if (secondsAgo < 30) return 'em contato agora';
	if (secondsAgo < 60) return 'sem contato há menos de 1 min';
	const minutes = Math.floor(secondsAgo / 60);
	if (minutes < 60) return `sem contato há ${minutes} min`;
	const hours = Math.floor(minutes / 60);
	return hours < 24 ? `sem contato há ${hours} h` : `sem contato há ${count(Math.floor(hours / 24), 'dia', 'dias')}`;
}

export const ACTION_NAMES: Record<SaveAction, string> = {
	save: 'Nota',
	clear: 'Limpar a nota',
	add: 'Lançamento',
	correct: 'Correção de lançamento',
	remove: 'Remoção de lançamento'
};

/** Why a save was refused, in one line. */
export function problemTitle(problem: SaveProblem): string {
	switch (problem.reason) {
		case 'conflict':
			return problem.conflict?.deleted ? 'Outra pessoa apagou antes' : 'Outra pessoa salvou antes';
		case 'form_changed':
			return 'Os campos da prova mudaram';
		case 'invalid':
			return 'O servidor não aceitou';
		default:
			return 'Não foi possível salvar';
	}
}

/** What happened and what to do about it. */
export function problemText(problem: SaveProblem): string {
	const { conflict } = problem;
	switch (problem.reason) {
		case 'conflict': {
			const who = conflict?.by ?? 'Outra pessoa';
			const when = conflict?.at ? ` em ${dayAndHourOf(conflict.at)}` : '';
			return `${who} ${conflict?.deleted ? 'apagou' : 'salvou'}${when}, depois que você abriu. Nada foi trocado. Compare e decida o que fica.`;
		}
		case 'form_changed':
			return 'A prova foi reconfigurada depois que você digitou. Nada foi salvo. Confira os valores nos campos de agora e salve de novo.';
		case 'invalid':
			return ['Nada foi salvo. Corrija e salve de novo.', ...Object.values(problem.errors)].join(' ');
		default:
			return `${problem.message} O que você digitou continua neste aparelho.`;
	}
}
