/** What the config editor says, in Portuguese, where it takes more than a fixed sentence. */
import type { ConfigAnswer, ConfigPage, HistoryLine, Problem } from './configApi.ts';
import type { Use } from './provaModel.ts';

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
