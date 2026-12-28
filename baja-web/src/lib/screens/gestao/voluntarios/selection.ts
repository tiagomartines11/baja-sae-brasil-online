/** The selection of a round, in words: what HR reads about a run, a person and a decision. */
import type { components } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { counted } from './rounds.ts';

type Schemas = components['schemas'];
export type SelectionPage = Schemas['SelectionPage'];
export type SelectionRun = Schemas['SelectionRun'];
export type SelectionChanged = Schemas['SelectionChanged'];
export type Result = Schemas['SelectionResult'];
export type Candidate = Schemas['SelectionPeople']['items'][number];
export type DecisionKind = NonNullable<Candidate['decision']>['kind'];
export type Publication = Schemas['Publication'];

/** In the order of the work: first what needs a person. */
export const RESULT: Record<Result, { text: string; tab: string; flag: FlagKind }> = {
	decidir: {
		text: 'Precisa de decisão',
		tab: 'Precisa de decisão',
		flag: 'warn'
	},
	selecionado: { text: 'Selecionado', tab: 'Selecionados', flag: 'ok' },
	lista_de_espera: { text: 'Lista de espera', tab: 'Espera', flag: 'info' },
	nao_elegivel: { text: 'Não elegível', tab: 'Não elegíveis', flag: 'neutral' }
};
export const RESULTS = Object.keys(RESULT) as Result[];

export const DECISION: Record<DecisionKind, { text: string; what: string }> = {
	selecionar: {
		text: 'Selecionar',
		what: 'Tem lugar, antes de todos os outros.'
	},
	concorrer: {
		text: 'Deixar concorrer',
		what: 'Concorre com os outros, mesmo que falte algo ou que uma regra diga que não.'
	},
	espera: { text: 'Lista de espera', what: 'Fica no fim da lista.' },
	nao_elegivel: {
		text: 'Não elegível',
		what: 'Uma regra deixa a pessoa de fora.'
	}
};

/** "Qui, 20/03: Projeto". What has no day, like reports, is only its name. */
export const placeLine = ({ day, activities, is_default }: Candidate['places'][number]) => `${day === null ? '' : `${dayLabel(day)}: `}${activities.join(' ou ')}${is_default ? ' (padrão do dia)' : ''}`;

/** "3º da espera", or from where the person came when a decision just changed it. */
export function standingOf(person: Pick<Candidate, 'result' | 'position' | 'is_newcomer'>, before: Result | undefined): string {
	if (before !== undefined && before !== person.result) return `Antes: ${RESULT[before].text.toLowerCase()}`;
	if (person.result === 'lista_de_espera' && person.position !== null) return `${person.position}º da espera`;
	return person.result === 'selecionado' && person.is_newcomer ? 'Reserva para novatos' : '';
}

/**
 * The server's reason, without what the row says beside it: the places, and
 * what HR decided. A text it does not know is left whole.
 */
export function whyLine({ reason, decision }: Pick<Candidate, 'reason' | 'decision'>): string {
	if (decision !== null && reason.startsWith('Decisão de uma pessoa do RH')) return '';
	return reason.replace(/ Lugares: .*$/, '');
}

/** Where HR solves what is in the way, when that is what the person needs. */
export function wayOut({ result, blocks, registration }: Pick<Candidate, 'result' | 'blocks' | 'registration'>): string | null {
	if (registration === null || result !== 'decidir' || blocks.length === 0) return null;
	return blocks.includes('relacao') ? 'Avaliar o vínculo' : 'Abrir o cadastro';
}

export const ranLine = ({ at, by, rules }: Pick<SelectionRun, 'at' | 'by' | 'rules'>) =>
	`Rodou em ${momentLabel(at)}${by === null ? '' : ` por ${by}`}, com ${rules.is_published ? `a versão ${rules.number} das regras` : 'um rascunho das regras'}.`;

/** "Faltam 3 pessoas, em 2 linhas da demanda" */
export function gapsLine(gaps: SelectionRun['gaps']): string {
	const missing = gaps.reduce((sum, gap) => sum + gap.missing, 0);
	if (missing === 0) return 'Todas preenchidas';
	return `${missing === 1 ? 'Falta 1 pessoa' : `Faltam ${missing} pessoas`}, em ${counted(gaps.length, 'linha', 'linhas')}`;
}

type Gap = SelectionRun['gaps'][number];

/** "sex., 20/03, Motor: falta 1 de 2" */
export const gapLine = ({ day, activities, missing, people }: Gap) => `${day === null ? '' : `${dayLabel(day)}, `}${activities.join(' ou ')}: ${missing === 1 ? 'falta 1' : `faltam ${missing}`} de ${people}`;

/** An empty place, and somebody on the waitlist who fits there: a person has to look at it. */
export const hasWhoFits = (gaps: Gap[]) => gaps.some(({ fit_total }) => fit_total > 0);

export function fitsLine(gaps: Gap[]): string {
	if (gaps.length === 0) return 'Nenhum lugar específico ficou vazio.';
	const lines = gaps.filter(({ fit_total }) => fit_total > 0).length;
	if (lines === 0) return 'Ninguém da lista de espera cabe nos lugares vazios.';
	return `${lines === 1 ? 'Um lugar específico ficou vazio' : `Lugares específicos ficaram vazios em ${lines} linhas da demanda`}, e há quem caiba na lista de espera.`;
}

const NAMED = 5;
/** "Cabem: Eva Teste (4º da espera), Fábio Teste (9º da espera) e mais 3." */
export function whoFits({ fit, fit_total }: Gap): string {
	if (fit_total === 0) return 'Ninguém da lista de espera cabe aqui.';
	const named = fit.slice(0, NAMED).map(({ name, position }) => `${name} (${position}º da espera)`);
	const others = fit_total - named.length;
	return `${fit_total === 1 ? 'Cabe' : 'Cabem'}: ${others > 0 ? `${named.join(', ')} e mais ${others}` : named.join(', ')}.`;
}

/** "dom., 22/03: Enduro, 12 pessoas de no máximo 20" */
export const defaultDayLine = ({ day, activity, limit, people }: SelectionRun['default_days'][number]) => `${dayLabel(day)}: ${activity}, ${counted(people, 'pessoa', 'pessoas')}${limit === null ? '' : ` de no máximo ${limit}`}`;

/** Where the approval stands, in one line. */
export function approvalLine({ state, approvals, approvals_needed }: Pick<SelectionRun, 'state' | 'approvals' | 'approvals_needed'>): string {
	if (state === 'aprovada') return 'Aprovada';
	const valid = approvals.filter(({ counts }) => counts).length;
	const now = `${valid} de ${counted(approvals_needed, 'aprovação', 'aprovações')}`;
	return valid < approvals.length ? `${now}: o resultado mudou depois` : now;
}

/** Why this person cannot approve it now. Null: they can. */
export function whyNotApprove(run: SelectionRun, mayDecide: boolean): string | null {
	if (run.state === 'aprovada') return null;
	if (!mayDecide) return 'Quem aprova é o RH de voluntários.';
	if (run.counts.decidir > 0) return `${run.counts.decidir === 1 ? 'Falta decidir sobre 1 pessoa' : `Falta decidir sobre ${run.counts.decidir} pessoas`}.`;
	if (!run.rules.is_published) return 'Publique as regras e rode de novo.';
	if (run.out_of_date.length > 0) return 'Rode de novo antes de aprovar.';
	if (run.approved_by_me) return 'Você já aprovou. Falta outra pessoa.';
	return null;
}

/** What the list says after a decision. Whoever was not decided about is in `others`. */
export function outcomeOf(asked: { id: number }[], changed: SelectionChanged['changed']): { text: string; others: SelectionChanged['changed'] } {
	const others = changed.filter(({ id }) => !asked.some((person) => person.id === id));
	if (others.length === 0) return { text: 'Guardado. O resultado de mais ninguém mudou.', others };
	return {
		text: `Guardado. Isso mudou o resultado de mais ${counted(others.length, 'pessoa', 'pessoas')}.`,
		others
	};
}

/** The counts HR checks before publishing, without the empty ones that would only be noise. */
export function countsOf(counts: Publication['counts']): { name: string; count: number; note: string }[] {
	return [
		{ name: 'Selecionados', count: counts.selected, note: '' },
		{
			name: 'Lista de espera',
			count: counts.waitlist + counts.no_result,
			note: counts.no_result === 0 ? '' : `${counts.no_result === 1 ? '1 se inscreveu' : `${counts.no_result} se inscreveram`} depois da seleção e ${counts.no_result === 1 ? 'vai' : 'vão'} para a espera`
		},
		{ name: 'Não elegíveis', count: counts.not_eligible, note: '' },
		...(counts.refused === 0 ? [] : [{ name: 'Recusados', count: counts.refused, note: '' }])
	];
}
