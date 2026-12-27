/** What the config editor says, in Portuguese, where it takes more than a fixed sentence. */
import type { ConfigAnswer, ConfigPage, HistoryLine, Problem } from './configApi.ts';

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
