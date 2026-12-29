/**
 * "Fórmulas prontas": the calculations that the competitions use most. The
 * person answers a few questions and gets a formula like any other, to be
 * read and changed by hand. Nothing says later that it came from here.
 *
 * What every one of them keeps:
 *
 *   - a car with no value gets no points, and no error: to PHP an empty value
 *     is smaller than any time, so it is always asked about first;
 *   - the same goes for 9999, which some provas write for "não completou";
 *   - when the best and the worst are the same, whoever has a value gets all
 *     the points. Nothing is ever divided by zero.
 *
 * baja-php/tests/fixtures/ready-formulas.json has, for each one, answers, the
 * formula they give, and what it is worth for several cars. The formula is
 * tested here, and its value with the server's own engine, in ReadyFormulasTest.php.
 */
import { codesOf, isName, isOn, optionRows, type FieldItem, type FormulaGroup, type FormulaItem } from './provaModel.ts';

/** Something of a car that a formula can read. */
export interface Source {
	name: string;
	/** What it is, for people: a field's name. */
	help: string;
	isNumber: boolean;
	/** What is stored for each option of a choice; empty for anything else. */
	options: string[];
	/** It only takes zero or less: a penalty that is added, not taken away. */
	isNegative: boolean;
	/** One of "2. Comparar os carros": it has a best and a worst. */
	isCompared: boolean;
	/** It can have them: it is worked out before the cars are compared. */
	canCompare: boolean;
}

export type Answers = Record<string, string | string[] | Record<string, string>>;

export type Question =
	/** One name. `compared`: when it has no best and worst yet, using it creates them. */
	| { key: string; label: string; kind: 'name'; numbersOnly?: boolean; compared?: boolean }
	/** Several names, ticked. */
	| { key: string; label: string; kind: 'names' }
	/** A number next to each name; left empty, the name is not used. */
	| { key: string; label: string; kind: 'weights' }
	/** An option next to each choice; left empty, it is not used. */
	| { key: string; label: string; kind: 'conditions' }
	| { key: string; label: string; kind: 'number' | 'numbers'; start: string; isOptional?: boolean }
	| { key: string; label: string; kind: 'choice'; choices: [value: string, label: string][] };

export interface Built {
	formula: string;
	/** Has to be in "2. Comparar os carros" too. */
	compare: string | null;
}

export interface ReadyFormula {
	id: string;
	title: string;
	help: string;
	group: FormulaGroup;
	/** The name it gets. */
	name: string;
	questions: Question[];
	/** Null while an answer is missing or wrong. */
	build: (answers: Answers, sources: Source[]) => Built | null;
}

const LOWER = 'lower';
const BEST: Question = { key: 'best', label: 'O melhor é', kind: 'choice', choices: [[LOWER, 'o menor (tempo)'], ['higher', 'o maior (distância, nota)']] };
const POINTS: Question = { key: 'points', label: 'Pontos do melhor', kind: 'number', start: '' };

// ---- Reading the answers -------------------------------------------------------

const text = (answers: Answers, key: string) => (typeof answers[key] === 'string' ? answers[key] : '');
const listOf = (answers: Answers, key: string) => (Array.isArray(answers[key]) ? answers[key] : []);
const rows = (answers: Answers, key: string): [string, string][] => (typeof answers[key] === 'object' && !Array.isArray(answers[key]) ? Object.entries(answers[key]).filter(([, value]) => value !== '') : []);

/** "1,5" => "1.5"; null when it is not a number above zero. */
function amount(typed: string): string | null {
	const number = typed.trim().replace(',', '.');
	return /^(?:0|[1-9]\d*)(?:\.\d+)?$/.test(number) && Number(number) > 0 ? number : null;
}
/** A text inside a formula. */
const quoted = (value: string) => `'${value.replace(/[\\']/g, '\\$&')}'`;
const find = (sources: Source[], name: string) => sources.find((source) => source.name === name);
const compareIfNew = (sources: Source[], name: string) => (find(sources, name)?.isCompared ? null : name);
const less = (sources: Source[], name: string) => (find(sources, name)?.isNegative ? `+ $${name}` : `- $${name}`);

export const READY_FORMULAS: ReadyFormula[] = [
	{
		id: 'melhor',
		title: 'Melhor tentativa',
		help: 'O melhor valor de cada carro, sem contar as tentativas vazias.',
		group: 'min_max',
		name: 'MELHOR',
		questions: [{ key: 'from', label: 'Tentativas', kind: 'names' }, BEST],
		build(answers) {
			const from = listOf(answers, 'from');
			if (from.length === 0) return null;
			return { formula: `${text(answers, 'best') === LOWER ? 'MENOR' : 'MAIOR'}([${from.map((name) => `$${name}`).join(', ')}])`, compare: null };
		}
	},
	{
		id: 'penalidades',
		title: 'Tempo com penalidades',
		help: 'O tempo mais alguns segundos para cada cone, porta... Sem tempo, fica vazio.',
		group: 'vars',
		name: 'TC',
		questions: [
			{ key: 'time', label: 'Tempo', kind: 'name', numbersOnly: true },
			{ key: 'each', label: 'Segundos a mais para cada', kind: 'weights' }
		],
		build(answers) {
			const time = text(answers, 'time');
			const each = rows(answers, 'each').map(([name, seconds]) => [name, amount(seconds)] as const);
			if (time === '' || each.length === 0 || each.some(([name, seconds]) => seconds === null || name === time)) return null;
			// 9999 plus a cone would no longer be 9999, and would look like a time.
			return { formula: `$${time} === null || $${time} == 9999 ? $${time} : $${time} + ${each.map(([name, seconds]) => `${seconds} * $${name}`).join(' + ')}`, compare: null };
		}
	},
	{
		id: 'entre',
		title: 'Pontos entre o pior e o melhor',
		help: 'O melhor carro ganha tudo, o pior ganha zero, e os outros ficam entre os dois.',
		group: 'pontos',
		name: 'PTS',
		questions: [
			{ key: 'value', label: 'Valor comparado', kind: 'name', numbersOnly: true, compared: true },
			BEST,
			POINTS,
			{ key: 'limit', label: 'Limite: zero pontos a partir de quantas vezes o melhor (vazio: o pior carro)', kind: 'number', start: '', isOptional: true }
		],
		build(answers, sources) {
			const [value, points, typedLimit] = [text(answers, 'value'), amount(text(answers, 'points')), text(answers, 'limit').trim()];
			const limit = typedLimit === '' ? '' : amount(typedLimit);
			if (value === '' || points === null || limit === null || (limit !== '' && Number(limit) <= 1)) return null;
			const [min, max] = [`$${value}min`, `$${value}max`];
			const compare = compareIfNew(sources, value);
			if (text(answers, 'best') === LOWER) {
				const worst = limit === '' ? max : `MIN(${max}, ${limit} * ${min})`;
				return { formula: `$${value} > 0 ? ($${value} <= ${min} ? ${points} : ($${value} >= ${worst} ? 0 : ${points} * (${worst} - $${value}) / (${worst} - ${min}))) : 0`, compare };
			}
			const worst = limit === '' ? min : `MAX(${min}, ${max} / ${limit})`;
			return { formula: `$${value} === null || $${value} == 9999 ? 0 : ($${value} >= ${max} ? ${points} : ($${value} <= ${worst} ? 0 : ${points} * ($${value} - ${worst}) / (${max} - ${worst})))`, compare };
		}
	},
	{
		id: 'proporcional',
		title: 'Proporcional ao melhor',
		help: 'O melhor carro ganha tudo; quem fez metade ganha metade.',
		group: 'pontos',
		name: 'PTS',
		questions: [{ key: 'value', label: 'Valor comparado', kind: 'name', numbersOnly: true, compared: true }, BEST, POINTS],
		build(answers, sources) {
			const [value, points] = [text(answers, 'value'), amount(text(answers, 'points'))];
			if (value === '' || points === null) return null;
			const formula = text(answers, 'best') === LOWER ? `${points} * $${value}min / $${value}` : `${points} * $${value} / $${value}max`;
			return { formula: `$${value} > 0 && $${value} != 9999 ? ${formula} : 0`, compare: compareIfNew(sources, value) };
		}
	},
	{
		id: 'zero',
		title: 'Zero se faltou, atrasou ou foi desclassificado',
		help: 'Zero quando qualquer uma das escolhas for a que você disser; senão, os pontos.',
		group: 'pontos',
		name: 'PTS',
		questions: [
			{ key: 'when', label: 'Zero quando', kind: 'conditions' },
			{ key: 'value', label: 'Senão, os pontos são', kind: 'name', numbersOnly: true }
		],
		build(answers) {
			const [when, value] = [rows(answers, 'when'), text(answers, 'value')];
			if (value === '' || when.length === 0) return null;
			return { formula: `${[...when.map(([name, option]) => `$${name} == ${quoted(option)}`), `$${value} === null`].join(' || ')} ? 0 : $${value}`, compare: null };
		}
	},
	{
		id: 'soma',
		title: 'Soma de itens ou de penalidades',
		help: 'Soma os campos marcados. Um campo vazio conta como zero.',
		group: 'pontos',
		name: 'PTS',
		questions: [
			{ key: 'from', label: 'Itens', kind: 'names' },
			{ key: 'sign', label: 'O total', kind: 'choice', choices: [['plus', 'soma pontos'], ['minus', 'tira pontos (fica negativo)']] }
		],
		build(answers, sources) {
			const from = listOf(answers, 'from');
			if (from.length === 0) return null;
			return { formula: text(answers, 'sign') === 'minus' ? `0 ${from.map((name) => less(sources, name)).join(' ')}` : from.map((name) => `$${name}`).join(' + '), compare: null };
		}
	},
	{
		id: 'colocacao',
		title: 'Pontos por colocação',
		help: 'Uma quantidade de pontos para o 1º, outra para o 2º...',
		group: 'pontos',
		name: 'PTS',
		questions: [
			{ key: 'place', label: 'Colocação', kind: 'name', numbersOnly: true },
			{ key: 'points', label: 'Pontos do 1º, do 2º... (com ; entre eles)', kind: 'numbers', start: '' },
			{ key: 'others', label: 'Pontos das outras colocações (vazio: zero)', kind: 'number', start: '', isOptional: true }
		],
		build(answers) {
			const place = text(answers, 'place');
			const points = text(answers, 'points').split(';').map((one) => (one.trim() === '0' ? '0' : amount(one)));
			const typedOthers = text(answers, 'others').trim();
			const others = typedOthers === '' ? '0' : amount(typedOthers);
			if (place === '' || others === null || points.includes(null)) return null;
			const steps = points.reduceRight((rest, one, index) => `$${place} == ${index + 1} ? ${one} : ${rest === others ? rest : `(${rest})`}`, others);
			return { formula: others === '0' ? steps! : `$${place} > 0 ? (${steps}) : 0`, compare: null };
		}
	},
	{
		id: 'aprovado',
		title: 'Aprovado ou reprovado',
		help: 'REPROVADO assim que uma escolha for outra; APROVADO quando todas forem as que você disser. Até lá, vazio.',
		group: 'pontos',
		name: 'STATUS',
		questions: [{ key: 'when', label: 'Aprovado quando', kind: 'conditions' }],
		build(answers) {
			const when = rows(answers, 'when');
			if (when.length === 0) return null;
			// != '' is false for an empty value too, and true for a zero.
			const isWrong = when.map(([name, option]) => `($${name} != '' && $${name} != ${quoted(option)})`).join(' || ');
			const isRight = when.map(([name, option]) => `$${name} == ${quoted(option)}`).join(' && ');
			return { formula: `${isWrong} ? 'REPROVADO' : (${isRight} ? 'APROVADO' : null)`, compare: null };
		}
	},
	{
		id: 'menos',
		title: 'Pontos menos penalidades',
		help: 'Tira as penalidades dos pontos, nunca abaixo de zero, com duas casas.',
		group: 'pontos',
		name: 'TOTAL',
		questions: [
			{ key: 'value', label: 'Pontos', kind: 'name', numbersOnly: true },
			{ key: 'from', label: 'Penalidades', kind: 'names' }
		],
		build(answers, sources) {
			const [value, from] = [text(answers, 'value'), listOf(answers, 'from')];
			if (value === '' || from.length === 0 || from.includes(value)) return null;
			return { formula: `ROUND(MAX($${value} ${from.map((name) => less(sources, name)).join(' ')}, 0), 2)`, compare: null };
		}
	}
];

/** What a formula of this group can start from: what already has a value when it is worked out. */
export function sourcesFor(group: FormulaGroup, fields: FieldItem[], formulas: FormulaItem[], positions: string[]): Source[] {
	const found = new Map<string, Source>();
	const add = (source: Partial<Source> & { name: string; help: string }) => isName(source.name) && found.set(source.name, { isNumber: true, options: [], isNegative: false, isCompared: false, canCompare: true, ...source });
	for (const field of fields) {
		const options = field.type.startsWith('enum') ? (optionRows(field) ?? []).map(({ label, value }) => (field.type === 'enum' ? label : value)) : [];
		const isNumber = field.type === 'number' || (field.type === 'enum-assoc' && options.every((option) => option !== '' && !Number.isNaN(Number(option))));
		for (const code of codesOf(field, fields)) {
			if (field.isInner && code.endsWith('_lista')) continue;
			// With several options chosen, the value is a list of them.
			add({ name: code, help: field.name, isNumber, options: isOn(field.values.multiple) ? [] : options, isNegative: isOn(field.values.negative) });
		}
	}
	const seen: FormulaGroup[] = { vars: ['vars' as const], min_max: ['vars' as const, 'min_max' as const], pontos: ['vars' as const, 'min_max' as const, 'pontos' as const] }[group];
	for (const formula of formulas) if (seen.includes(formula.group)) add({ name: formula.name, help: 'uma fórmula', isCompared: formula.group === 'min_max', canCompare: formula.group !== 'pontos' });
	if (group === 'pontos') for (const name of positions) add({ name, help: 'uma colocação', canCompare: false });
	return [...found.values()];
}
