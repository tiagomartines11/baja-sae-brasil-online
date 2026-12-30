/**
 * "Colunas prontas": the columns most resultados have. The person answers a
 * question or two and gets a column like any other, to be changed by hand.
 */
import { freeHeader, isWord, type ColumnItem, type ColumnKind, type ResultadoPreview } from './resultadoModel.ts';
import { isName, nextName } from './provaModel.ts';

export type ReadyColumn = 'identity' | 'attempts' | 'points' | 'sum';
export const READY_COLUMNS: { id: ReadyColumn; title: string; help: string }[] = [
	{ id: 'identity', title: 'Posição, número e equipe', help: 'As três primeiras de quase todo resultado. Só entram as que faltam.' },
	{ id: 'attempts', title: 'Tentativas, com a melhor em negrito', help: 'Uma linha para cada tentativa feita.' },
	{ id: 'points', title: 'Pontos, com duas casas', help: 'Quem não tem o valor fica com a coluna vazia.' },
	{ id: 'sum', title: 'Soma de várias provas', help: 'Soma o que você marcar, com duas casas. Um valor vazio conta como zero.' }
];

export interface ReadyAnswers {
	header: string;
	/** For 'attempts' the start of the names: "T_". */
	name: string;
	names: string[];
	best: 'lower' | 'higher';
}

/** Names that are numbered from 1 without a gap: T_1, T_2, T_3 => "T_", 3 times. */
export function attemptsIn(names: ResultadoPreview['names']): { start: string; times: number; help: string }[] {
	const all = new Map(names.map((one) => [one.name, one]));
	return names
		.filter(({ name }) => /^[A-Za-z_]\w*_1$/.test(name) && all.has(name.replace(/1$/, '2')))
		.map(({ name, help }) => {
			const start = name.slice(0, -1);
			let times = 2;
			while (times < 20 && all.has(start + (times + 1))) times++;
			return { start, times, help };
		});
}

/** What a sum or the points can start from. */
export const valuesIn = (names: ResultadoPreview['names']) => names.filter(({ name, provas }) => provas.length > 0 && isName(name));

/** The columns, already as JSON; null while an answer is missing. */
export function buildReady(id: ReadyColumn, answers: ReadyAnswers, items: ColumnItem[], names: ResultadoPreview['names']): string[] | null {
	const header = JSON.stringify(freeHeader(answers.header.trim(), items));
	if (id === 'identity') {
		const WANTED: [ColumnKind, string, string][] = [
			['position', 'Pos', 'Pos'],
			['number', '#', 'EquipeNum'],
			['team', 'Equipe', 'Equipe']
		];
		const missing = WANTED.filter(([kind]) => !items.some((item) => isWord(item.kind) && item.kind === kind));
		return missing.length === 0 ? null : missing.map(([, title, val]) => `{"header": ${JSON.stringify(freeHeader(title, items))}, "val": "${val}"}`);
	}
	if (answers.header.trim() === '') return null;
	if (id === 'attempts') {
		const found = attemptsIn(names).find((one) => one.start === answers.name);
		if (!found) return null;
		const all = Array.from({ length: found.times }, (_, index) => `$${found.start}${index + 1}`).join(', ');
		const best = `${answers.best === 'lower' ? 'MENOR' : 'MAIOR'}([${all}])`;
		const one = `$${found.start}{n}`;
		// 9999 is how the judges write "did not finish" in a time.
		const val = answers.best === 'lower' ? `${one} === null ? null : (${one} >= 9999 ? '---' : ROUND(${one}, 2))` : `${one} === null ? null : ROUND(${one}, 2)`;
		return [`{"header": ${header}, "repetir": ${found.times}, "val": ${JSON.stringify(val)}, "highlight": ${JSON.stringify(`${best} === null ? null : ROUND(${best}, 2)`)}}`];
	}
	if (id === 'points') return answers.name === '' ? null : [`{"header": ${header}, "val": ${JSON.stringify(`$${answers.name} === null ? null : ROUND($${answers.name}, 2)`)}}`];
	return answers.names.length === 0 ? null : [`{"header": ${header}, "val": ${JSON.stringify(`ROUND(${answers.names.map((name) => `$${name}`).join(' + ')}, 2)`)}}`];
}

/** A title formulas can read too: "TOTAL", then "TOTAL_2". */
export const suggestedHeader = (id: ReadyColumn, items: ColumnItem[]) => nextName({ identity: '', attempts: 'Tentativas', points: 'Pontos', sum: 'Total' }[id], items.map((item) => item.header));
