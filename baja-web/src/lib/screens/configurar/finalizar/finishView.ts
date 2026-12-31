/** What the screen "Finalizar evento" says, where it takes more than a fixed sentence. */
import { count } from '../texts.ts';
import type { FinishCheck, FinishContents, FinishPage } from './finishApi.ts';

/** "A", "A e B", "A, B e C". */
export function together(names: string[]): string {
	return names.length < 2 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} e ${names.at(-1)}`;
}

/** "24 tabelas, 1 chave, 1 premiação e 1 corrida"; "" when there is nothing. */
export function contentsText({ tables, brackets, awards, races }: FinishContents): string {
	const parts: [number, string, string][] = [
		[tables, 'tabela', 'tabelas'],
		[brackets, 'chave', 'chaves'],
		[awards, 'premiação', 'premiações'],
		[races, 'corrida', 'corridas']
	];
	return together(parts.filter(([number]) => number > 0).map(([number, one, many]) => count(number, one, many)));
}

export const needsAChoice = (check: FinishCheck) => check.points !== null || check.laps.length > 0;

/** The first lines of the page: may the event end? */
export function standing({ check, busy }: FinishPage, isKept: boolean): { kind: 'ok' | 'stop'; title: string; text: string } {
	if (check === null) return { kind: 'stop', title: 'Ainda não dá para finalizar', text: busy ?? '' };
	const problems = check.problems.length;
	if (problems > 0) return { kind: 'stop', title: `Ainda não dá para finalizar: ${count(problems, 'problema', 'problemas')}`, text: 'Resolva e confira de novo.' };
	if (needsAChoice(check) && !isKept) return { kind: 'stop', title: 'Ainda não dá para finalizar', text: choiceText(check) };
	const warnings = check.warnings.length;
	return warnings === 0
		? { kind: 'ok', title: 'Pode finalizar', text: 'Nada para avisar.' }
		: { kind: 'ok', title: `Pode finalizar, com ${count(warnings, 'aviso', 'avisos')}`, text: 'Leia os avisos antes.' };
}

function choiceText({ points, laps }: FinishCheck): string {
	const said: string[] = [];
	if (points !== null) said.push(`O cálculo de agora dá outro resultado${points.cars > 0 ? ` em ${count(points.cars, 'carro', 'carros')}` : ''}.`);
	for (const prova of laps) said.push(`A contagem e as notas de ${prova.name} não batem em ${count(prova.cars.length, 'carro', 'carros')}.`);
	return `${said.join(' ')} Escolha qual vale.`;
}

/**
 * Everything that stays as it is when the person keeps what is published: every
 * prova, table and list, with every car. Never shortened, however many.
 */
export function keptLines({ points, laps }: FinishCheck): { name: string; what: string }[] {
	const cars = (numbers: number[]) => {
		const each = [...new Set(numbers)].sort((a, b) => a - b);
		return `${each.length === 1 ? 'carro' : 'carros'} ${together(each.map(String))}`;
	};
	return [
		...laps.map((prova) => ({ name: `${prova.name}, voltas`, what: cars(prova.cars) })),
		...(points?.groups ?? []).map(({ kind, name, rows }) => {
			const numbers = rows.flatMap(({ car }) => (car === null ? [] : [car]));
			const label = { prova: `${name}, pontos`, table: `Tabela ${name}`, awards: `Premiação ${name}`, other: name }[kind];
			return { name: label, what: numbers.length > 0 ? cars(numbers) : together(rows.map(({ what }) => what).filter((what) => what !== '')) };
		})
	];
}
