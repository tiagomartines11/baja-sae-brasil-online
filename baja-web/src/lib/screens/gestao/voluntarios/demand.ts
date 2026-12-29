/** The demand of a round, in words and numbers: what a line says, and how many people each day takes. */
import type { components } from '#lib/api/app-api.d.ts';
import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
import { counted, hoursLine } from './rounds.ts';

type Schemas = components['schemas'];
export type Demand = Schemas['Demand'];
export type DemandLine = Schemas['DemandLine'];
export type DemandLineData = Schemas['DemandLineData'];
export type DemandLines = Schemas['DemandLines'];
export type DemandChanges = Schemas['DemandChanges'];
export type MyDemand = Schemas['MyDemand'];
export type ActivityPerson = Schemas['ActivityPeople']['items'][number];
export type Leaders = Schemas['Leaders'];
export type LeaderCandidates = Schemas['LeaderCandidates'];
type Then = Schemas['DemandLineThen'];

/** "Projeto → Final": one after the other, by the same people. */
export const activitiesLine = (line: Pick<DemandLine, 'activities'>) => line.activities.map(({ name }) => name).join(' → ');
export const lineHours = ({ hours }: Pick<DemandLine, 'hours'>) => (hours === null ? 'Dia normal' : `${hours.from} às ${hours.to}`);

const COMMITTEE = 'Comitê';
/** Who may be on the line: "Assessor Técnico ou acima, com CNH", "Comitê". Empty when anybody may. */
export function askedFor({ committee, rank, credential }: Pick<DemandLine, 'committee' | 'rank' | 'credential'>): string {
	const role = committee ? COMMITTEE : rank === null ? null : rank.only ? `Só ${rank.name}` : `${rank.name} ou acima`;
	return [role, credential === null ? null : `${role === null ? 'Com' : 'com'} ${credential.name}`].filter((part) => part !== null).join(', ');
}
/** Which line it is. The same activity may have one line for each rank: "Projeto (Só Juiz)". */
export function lineName(line: Pick<DemandLine, 'activities' | 'committee' | 'rank' | 'credential'>): string {
	const asked = askedFor(line);
	return asked === '' ? activitiesLine(line) : `${activitiesLine(line)} (${asked})`;
}

/** What a line may ask people to be: a rank, by its number, whoever is in the event's committee, or nothing. */
export type Role = number | 'committee' | null;
/** The choices, in the order of the event's table: the committee, and then the highest rank first. */
export function roleChoices({ committee_name, ranks }: Pick<Demand, 'committee_name' | 'ranks'>): { value: Role; name: string }[] {
	return [
		{ value: null, name: 'Qualquer' },
		{ value: 'committee', name: committee_name },
		...ranks.map(({ id, name }) => ({ value: id, name })).reverse()
	];
}
export const roleOf = ({ committee, rank }: Pick<Required<DemandLineData>, 'committee' | 'rank'>): Role => (committee ? 'committee' : rank);
/** @param only this rank, and not the ones above it */
export function dataOfRole(role: Role, only = true): Pick<Required<DemandLineData>, 'committee' | 'rank' | 'rank_only'> {
	return role === 'committee' ? { committee: true, rank: null, rank_only: false } : { committee: false, rank: role, rank_only: role !== null && only };
}

/** The same in one list, for the quick form: what each choice says is what the line will ask for. */
export function quickChoices(demand: Pick<Demand, 'committee_name' | 'ranks'>): { name: string; data: ReturnType<typeof dataOfRole> }[] {
	const roles = roleChoices(demand);
	const ranks = roles.filter(({ value }) => typeof value === 'number');
	return [
		...roles.map(({ value, name }) => ({ name: typeof value === 'number' ? `Só ${name}` : name, data: dataOfRole(value) })),
		// Nobody is above the highest one.
		...ranks.slice(1).map(({ value, name }) => ({ name: `${name} ou acima`, data: dataOfRole(value, false) }))
	];
}

/** What the table of a day is sorted by: see DemandTable.svelte. Who may be there goes from anybody to the highest rank, and then the committee. */
export function lineValue(demand: Pick<Demand, 'ranks'>, line: DemandLine, column: string): string | number | null {
	switch (column) {
		case 'people':
			return line.people;
		case 'hours':
			return line.hours === null ? '' : line.hours.from;
		case 'who':
			return line.committee ? demand.ranks.length : demand.ranks.findIndex(({ id }) => id === line.rank?.id);
		case 'note':
			return line.note === '' ? null : line.note;
		default:
			return activitiesLine(line);
	}
}

/** What is sent to write this line again. */
export function dataOf(line: DemandLine): Required<DemandLineData> {
	return {
		activities: line.activities.map(({ id }) => id), people: line.people, day: line.day, hours: line.hours,
		committee: line.committee, rank: line.rank?.id ?? null, rank_only: line.rank?.only ?? false, credential: line.credential?.id ?? null, note: line.note
	};
}

type Counted = Pick<DemandLine, 'day' | 'people' | 'is_closed'>;
/** The places of one day. A closed line needs nobody. */
export const placesOn = (lines: Counted[], day: string | null) => lines.reduce((sum, line) => (line.day === day && !line.is_closed ? sum + line.people : sum), 0);

/** "sáb., 20/03: 171 lugares, 11 acima do limite de 160" */
export function dayTotal(places: number, day: string | null, limit: number | null): string {
	const over = limit === null ? 0 : places - limit;
	return `${day === null ? 'No total' : dayLabel(day)}: ${counted(places, 'lugar', 'lugares')}${over > 0 ? `, ${over} acima do limite de ${limit}` : limit === null ? '' : `, de até ${limit}`}`;
}

/**
 * Activities by days. A line with two activities counts in both, because the
 * same people do both, so a column may add up to more than its day's total.
 * Only the activities somebody is needed for.
 */
export function everyDay(demand: Pick<Demand, 'activities' | 'days'>, lines: DemandLine[]): { id: number; name: string; level: number; people: number[] }[] {
	return demand.activities
		.map(({ id, name, level }) => ({ id, name, level, people: demand.days.map((day) => placesOn(lines.filter(({ activities }) => activities.some((one) => one.id === id)), day)) }))
		.filter(({ people }) => people.some((n) => n > 0));
}

/** What a copy did: "4 linhas copiadas. 2 já estavam lá." */
export function copyOutcome({ lines, skipped }: Pick<DemandLines, 'lines' | 'skipped'>): string {
	const there = skipped === 0 ? '' : skipped === 1 ? '1 já estava lá.' : `${skipped} já estavam lá.`;
	if (lines.length === 0) return `Nada a copiar: ${there}`;
	return `${counted(lines.length, 'linha copiada', 'linhas copiadas')}. ${there}`.trim();
}

const SAID: [string, (line: Then) => string][] = [
	['Atividades', (line) => line.activities.join(' → ')],
	['Dia', (line) => (line.day === null ? 'nenhum' : dayLabel(line.day))],
	['Pessoas', (line) => String(line.people)],
	['Horas', (line) => (line.hours === null ? 'dia normal' : hoursLine(line.hours))],
	['Cargo', (line) => (line.committee ? COMMITTEE : line.rank === null ? 'qualquer' : line.rank_only ? `só ${line.rank}` : `${line.rank} ou acima`)],
	['Credencial', (line) => line.credential ?? 'nenhuma'],
	['Observação', (line) => line.note ?? 'nenhuma']
];

/** What happened to a line: "Criada, com 6 pessoas", "Pessoas: de 6 para 8", "Fechada". */
export function changeLines({ before, after }: DemandChanges['changes'][number]): string[] {
	if (before === null) return [`Criada, com ${counted(after.people, 'pessoa', 'pessoas')}`];
	const changed = SAID.filter(([, said]) => said(before) !== said(after)).map(([name, said]) => `${name}: de ${said(before)} para ${said(after)}`);
	if (before.is_closed !== after.is_closed) changed.push(after.is_closed ? 'Fechada' : 'Aberta de novo');
	return changed;
}

/** "sáb., 20/03, 08:00 às 18:00: Projeto → Final" */
export function placeLine({ day, from, to, activities, is_default = false }: ActivityPerson['places'][number] & { is_default?: boolean }): string {
	const when = [day === null ? null : dayLabel(day), from === null ? null : `${from} às ${to}`].filter((part) => part !== null).join(', ');
	return `${when === '' ? '' : `${when}: `}${activities.join(' → ')}${is_default ? ' (padrão do dia)' : ''}`;
}

/** Why somebody who leads an activity cannot open the page, and what HR does about it. */
export const NO_ACCESS: Record<NonNullable<Leaders['activities'][number]['leaders'][number]['problem']>, { text: string; again: boolean }> = {
	no_account: { text: 'Ainda sem acesso: o cadastro não tem conta do fórum. Peça que a pessoa entre no site com a conta dela e abra “Voluntários”. Depois, nomeie de novo.', again: true },
	no_role: { text: 'Ainda sem acesso: a conta do fórum foi ligada depois da nomeação. Nomeie de novo.', again: true },
	taken_away: { text: 'Sem acesso: alguém tirou o papel na página “Papéis”. Nomear de novo devolve o acesso.', again: true },
	ended: { text: 'O acesso terminou com a rodada.', again: false }
};
