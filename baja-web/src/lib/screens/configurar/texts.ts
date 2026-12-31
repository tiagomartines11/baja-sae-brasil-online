/** What the config editor says, in Portuguese, where it takes more than a fixed sentence. */
import type { ConfigAnswer, ConfigChanges, ConfigPage, HistoryLine, Problem } from './configApi.ts';
import { valueText, type FormulaGroup, type Preview, type Use } from './provaModel.ts';

/** "2026-03-08 14:02:11", São Paulo's time as the server sends it => "08/03/2026 14:02". */
export function when(time: string): string {
	const [, year, month, day, clock] = /^(\d{4})-(\d\d)-(\d\d) (\d\d:\d\d)/.exec(time) ?? [];
	return clock === undefined ? time : `${day}/${month}/${year} ${clock}`;
}

/** Typed on while the answer was on its way: what was checked is not what is in the editor. */
export const TYPED_MEANWHILE = 'O texto mudou enquanto era conferido. Confira de novo.';

export const count = (number: number, one: string, many: string) => `${number} ${number === 1 ? one : many}`;

export function historyText({ action, origin }: HistoryLine): string {
	switch (action) {
		case 'criar':
			return 'Criou';
		case 'copiar':
			return `Criou como cópia de ${origin}`;
		case 'restaurar':
			return `Voltou a uma versão anterior (${backupName(origin ?? '')})`;
		case 'salvar':
			return 'Salvou';
	}
}

/** The automatic backups are named "-1" to "-5", as on the old pages. */
export function backupName(name: string): string {
	return /^-[1-5]$/.test(name) ? (name === '-1' ? 'última versão antes desta' : `${name.slice(1)} versões atrás`) : name;
}

export function savedText(answer: ConfigAnswer, kind: ConfigPage['kind'], clock: string): string {
	if (answer.result === 'unchanged') return 'Já estava salvo assim: nada mudou.';
	if (!answer.recalculated) return `Salvo às ${clock}. Os pontos ainda estão sendo recalculados; em instantes os resultados mudam.`;
	return kind === 'menu' ? `Salvo às ${clock}.` : `Salvo às ${clock}, com os pontos já recalculados.`;
}

/** New errors, then old ones, then warnings; each from the top of the text down. */
export function inOrder(problems: Problem[]): Problem[] {
	const rank = (problem: Problem) => (problem.blocks ? 0 : problem.severity === 'error' ? 1 : problem.is_new ? 2 : 3);
	return problems.toSorted((a, b) => rank(a) - rank(b) || (a.line ?? 0) - (b.line ?? 0));
}

export function problemLabel(problem: Problem): string {
	if (problem.severity === 'warning') return 'Aviso';
	return problem.blocks ? 'Erro' : 'Erro antigo';
}

export function problemsSummary(problems: Problem[]): string {
	const errors = problems.filter((problem) => problem.blocks).length;
	const old = problems.filter((problem) => problem.severity === 'error' && !problem.blocks).length;
	const warnings = problems.length - errors - old;
	const parts = [
		errors > 0 && count(errors, 'erro', 'erros'),
		old > 0 && count(old, 'erro antigo', 'erros antigos'),
		warnings > 0 && count(warnings, 'aviso', 'avisos')
	].filter(Boolean);
	return parts.length === 0 ? 'Nenhum problema' : parts.join(', ');
}

// ---- The prova editor --------------------------------------------------------

const list = (parts: (string | false)[]) => new Intl.ListFormat('pt-BR').format(parts.filter((part) => part !== false));

/** "$T_1, $T_2 e $T_lista" */
export const namesList = (names: string[]) => list(names.map((name) => `$${name}`));

/** "T_3 (12 carros) e C_3 (1 carro)" */
export const scoresList = (scores: Use['scores']) => list(Object.entries(scores).map(([name, cars]) => `${name} (${count(cars, 'carro', 'carros')})`));

/** "1 resultado e 1 chaveamento" */
export function usePlaces(elsewhere: Use['elsewhere']): string {
	const of = (kind: Use['elsewhere'][number]['kind']) => elsewhere.filter((place) => place.kind === kind).length;
	return list([
		of('resultado') > 0 && count(of('resultado'), 'resultado', 'resultados'),
		of('prova') > 0 && count(of('prova'), 'chaveamento', 'chaveamentos'),
		of('contagem') > 0 && 'a contagem de voltas'
	]);
}

/** "Usado em 2 fórmulas e em 1 resultado. 38 carros têm nota nele." */
export function useText(use: Use, isField: boolean): string {
	const places = [use.formulas.length > 0 && count(use.formulas.length, 'fórmula', 'fórmulas'), use.elsewhere.length > 0 && usePlaces(use.elsewhere)].filter((part) => part !== false);
	const used = places.length === 0 ? 'Nada usa ainda.' : `Usad${isField ? 'o' : 'a'} em ${places.join(' e em ')}.`;
	if (!isField) return used;
	return `${used} ${use.cars === 0 ? 'Nenhum carro tem nota nele.' : `${count(use.cars, 'carro tem', 'carros têm')} nota nele.`}`;
}

/** "Provas que ele lê: MAN, SUS e mais 21". Short enough for one line of a phone. */
export function provasLine(provas: string[]): string {
	const said = provas.length === 0 ? 'nenhuma' : provas.length <= 3 ? list(provas) : `${provas.slice(0, 2).join(', ')} e mais ${provas.length - 2}`;
	return `Provas que ele lê: ${said}`;
}

/** "Usada em 2 fórmulas, na classificação e em 1 premiação." */
export function columnUseText({ formulas, ranking }: { formulas: unknown[]; ranking: boolean }, awards: number): string {
	const places = [formulas.length > 0 && `em ${count(formulas.length, 'fórmula', 'fórmulas')}`, ranking && 'na classificação', awards > 0 && `em ${count(awards, 'premiação', 'premiações')}`];
	return places.some(Boolean) ? `Usada ${list(places)}.` : 'Nada usa esta coluna.';
}

/** What an award loses with a save, one sentence for each thing. */
export function awardChangeLines({ lost, categories, reranked }: ConfigChanges['awards'][number]): string[] {
	const titles = list(lost.map((title) => `"${title}"`));
	return [
		lost.length > 0 && `${count(categories, 'categoria usa', 'categorias usam')} ${lost.length === 1 ? `a coluna ${titles}, que não existe` : `as colunas ${titles}, que não existem`} mais com este título.`,
		reranked > 0 && `${count(reranked, 'categoria segue', 'categorias seguem')} a classificação, que é calculada de outro jeito: o pódio pode ser outro.`
	].filter((line) => line !== false);
}

export type FormulaResults = NonNullable<Preview['formulas'][number]['results']>;

/** "Carro 12: 24,3" */
export function carResult(car: Preview['car'], group: FormulaGroup, name: string): string {
	if (car === null) return 'Nenhum carro para calcular.';
	const step = car.steps.find((one) => one.group === group && one.name === name);
	const said = () => {
		if (step !== undefined) return step.failed ? 'deu erro, fica vazio' : valueText(step.result);
		if (car.disqualified && group === 'pontos') return 'desclassificado, não recebe pontos';
		return car.steps.length === 0 ? 'não tem nota' : 'ainda não calculado';
	};
	return `Carro ${car.number}: ${said()}`;
}

/** "38 carros: de 0 a 30". Who has no value, or an error, comes after it as buttons. */
export function allResults({ cars, lowest, highest, texts }: FormulaResults): string {
	const numbers = lowest === null || highest === null ? '' : lowest === highest ? `sempre ${valueText(lowest)}` : `de ${valueText(lowest)} a ${valueText(highest)}`;
	const words = texts.length > 3 ? 'textos diferentes' : new Intl.ListFormat('pt-BR', { type: 'disjunction' }).format(texts);
	const said = [numbers, words].filter((part) => part !== '').join(', ou ');
	return `${count(cars, 'carro', 'carros')}${said === '' ? '' : `: ${said}`}`;
}
