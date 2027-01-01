/**
 * "Seleção em números", in words (BAJAAPP-176): what the newest run of the
 * selection did with the people and the demand there were WHEN IT RAN. Somebody
 * who signed up later, or a place added later, is not in any of these numbers.
 */
import type { components } from '#lib/api/app-api.d.ts';
import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { RESULT, type Result } from './selection.ts';

type Schemas = components['schemas'];
export type SelectionOverview = Schemas['SelectionOverview'];
export type RunOverview = Schemas['SelectionRunOverview'];
type Reason = RunOverview['reasons'][number];
type Day = RunOverview['days'][number];
export type AreaNumbers = RunOverview['areas'][number];

/** "Rodou em 14/01 às 10:20, por rh_teste." */
export const ranWords = ({ at, by }: Pick<RunOverview, 'at' | 'by'>) => `Rodou${at === null ? '' : ` em ${momentLabel(at)}`}${by === null ? '' : `, por ${by}`}.`;

/** The four results, with how many people. "Com lugar" says of how many the round takes. */
export function totalsOf({ counts, limit }: Pick<RunOverview, 'counts' | 'limit'>): { result: Result; name: string; people: number; note: string }[] {
	return [
		{ result: 'selecionado', name: 'Com lugar', people: counts.selecionado, note: `de até ${limit}` },
		{ result: 'lista_de_espera', name: RESULT.lista_de_espera.text, people: counts.lista_de_espera, note: '' },
		{ result: 'nao_elegivel', name: RESULT.nao_elegivel.tab, people: counts.nao_elegivel, note: '' },
		{ result: 'decidir', name: RESULT.decidir.text, people: counts.decidir, note: '' }
	];
}

// ---- "Dá para encher cada dia?" ------------------------------------------------

export interface DayBars {
	day: string;
	/** Each with its length, in percent of the longest of all days: the days can be compared with each other. */
	bars: { name: string; people: number; percent: number }[];
	answer: string;
	isShort: boolean;
	/** Who waits on the default activity of the day. Apart from the bars: they are never too many. */
	besides: string;
}

/**
 * Who could come, who got a place, and how many places there were. The answer is
 * about people: with fewer people than places no rule could have filled the day.
 */
export function dayBars(days: Day[]): DayBars[] {
	const longest = Math.max(1, ...days.flatMap(({ could_come, placed, asked }) => [could_come, placed, asked]));
	const bar = (name: string, people: number) => ({ name, people, percent: Math.round((people / longest) * 100) });
	return days.map(({ day, could_come, placed, default: waiting, asked, missing }) => ({
		day,
		bars: [bar('Podem vir', could_come), bar('Colocados', placed), bar('Vagas', asked)],
		besides: waiting === 0 ? '' : waiting === 1 ? 'Mais 1 pessoa no lugar padrão do dia' : `Mais ${waiting} pessoas no lugar padrão do dia`,
		...answerOf({ could_come, asked, missing })
	}));
}

function answerOf({ could_come, asked, missing }: Pick<Day, 'could_come' | 'asked' | 'missing'>): { answer: string; isShort: boolean } {
	if (asked === 0) return { answer: 'Nada pedido neste dia', isShort: false };
	if (missing === 0) return { answer: 'Encheu', isShort: false };
	const empty = missing === 1 ? 'Sobrou 1 vaga' : `Sobraram ${missing} vagas`;
	return { answer: could_come < asked ? `${empty}: menos gente que vagas` : `${empty}, com gente que podia vir`, isShort: true };
}

// ---- "O que pediram e o que precisa" ---------------------------------------------

/** What a column sorts by. */
export const areaValue = ({ name, asked_for_it, first_choice, needs }: AreaNumbers, column: string): string | number => (column === 'name' ? name : column === 'asked' ? asked_for_it : column === 'first' ? first_choice : needs);
/** Fewer people asked for it than it needs: HR will have to send others there. */
export const isWantedLess = ({ asked_for_it, needs }: Pick<AreaNumbers, 'asked_for_it' | 'needs'>) => asked_for_it < needs;

// ---- "Por que não entraram" --------------------------------------------------------

/** The codes of the selection. What each one means is above Motor::PORQUES, on the server. */
const WHY: Record<NonNullable<Reason['reason']>, string> = {
	ocupados: 'Os lugares em que cabiam foram para quem veio antes',
	limite: 'A rodada chegou ao limite de pessoas',
	cargo: 'Os lugares pedem outro cargo',
	credencial: 'Falta uma credencial que os lugares pedem',
	dias: 'Não podem nos dias ou horários dos lugares',
	sem_dias: 'Não disseram nenhum dia em que podem',
	minimo: 'Podem em menos dias que o mínimo das regras',
	equipe: 'Só cabiam perto de uma equipe com que têm vínculo',
	vinculo: 'Têm vínculo com uma equipe, avaliado pelo RH',
	regra: 'Não cumprem uma regra publicada',
	decisao_rh: 'O RH decidiu',
	falta_decidir: 'O RH ainda precisa decidir'
};
/** Before this page existed, the selection kept the reason only as a sentence. */
export const whyWords = (reason: Reason['reason']) => (reason === null ? 'Motivo não registrado' : WHY[reason]);

/** Who got no place, by what became of them, the commonest reason first. */
export function reasonGroups(reasons: Reason[]): { result: Reason['result']; name: string; people: number; reasons: { text: string; people: number }[] }[] {
	return (['lista_de_espera', 'nao_elegivel', 'decidir'] as const).flatMap((result) => {
		const own = reasons.filter((one) => one.result === result).sort((a, b) => b.people - a.people);
		if (own.length === 0) return [];
		return [{ result, name: RESULT[result].text, people: own.reduce((sum, { people }) => sum + people, 0), reasons: own.map(({ reason, people }) => ({ text: whyWords(reason), people })) }];
	});
}

// ---- "Desde a última vez que a seleção rodou" ----------------------------------------

/** "Vagas abertas: 9 antes, 4 agora", and whether that is good news. */
export function missingSince(before: number, now: number): { text: string; change: string } {
	return { text: `${before} antes, ${now} agora`, change: now === before ? 'igual' : now < before ? `${before - now} a menos` : `${now - before} a mais` };
}
