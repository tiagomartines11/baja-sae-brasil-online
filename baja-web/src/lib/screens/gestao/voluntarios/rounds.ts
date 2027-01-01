/**
 * Preparing a selection, in words: what each step of a round says, and what a
 * change would do before anybody confirms it.
 */
import type { components } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';

type Schemas = components['schemas'];
export type RoundHead = Schemas['RoundHead'];
export type RoundOverview = Schemas['RoundOverview'];
export type RoundSettings = Schemas['RoundSettings'];
export type HeadJudgeRequests = Schemas['HeadJudgeRequests'];
export type RoundPeople = Schemas['RoundPeople'];
export type LinkableEvents = Schemas['LinkableEvents'];
type DayHours = Schemas['DayHours'];

export const SELECTION_PATH = `${MANAGE_VOLUNTEERS_PATH}/selecao`;
/** @param step "" for the page with every step */
export const roundAddress = (program: string, round: number, step = '') => `${SELECTION_PATH}${step === '' ? '' : `/${step}`}?prog=${encodeURIComponent(program)}&rodada=${round}`;

export const roundName = (round: Pick<RoundHead, 'event_name' | 'name'>) => `${round.event_name}: ${round.name}`;

/** Without one in the address: the newest whose result is not out yet. Next year's event, still being set up, is not what HR works on. */
export function chooseRound(rounds: RoundHead[], asked: string | null): RoundHead | undefined {
	if (asked !== null) return rounds.find(({ id }) => String(id) === asked);
	const real = rounds.filter(({ is_draft }) => !is_draft);
	return real.find(({ published_at }) => published_at === null) ?? real[0] ?? rounds[0];
}

/** Most names have the year already: "Nacional 2027". */
export const linkableName = ({ name, year }: LinkableEvents['events'][number]) => (year === null || name.includes(String(year)) ? name : `${name} (${year})`);

export const counted = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;
export const hoursLine = ({ from, to }: DayHours) => `das ${from} às ${to}`;

export interface Step {
	name: string;
	/** Its page. */
	page: string;
	flag: FlagKind;
	state: string;
	text: string;
}

/** @param today "2099-03-18", on Brasília's clock: during the event "Alocação" opens the day of today, and not the map of all days */
export function stepsOf(round: RoundOverview, today = dayInBrasilia(new Date())): Step[] {
	const isHappening = round.kind === 'presenca' && round.published_at !== null && round.from <= today && today <= round.to;
	return allStepsOf(round).map((step) => (isHappening && step.page === 'alocacao' ? { ...step, page: 'alocacao/dia' } : step));
}
/** Sweden writes its dates as the server does. */
const dayInBrasilia = (moment: Date) => new Intl.DateTimeFormat('sv-SE', { timeZone: 'America/Sao_Paulo' }).format(moment);

function allStepsOf(round: RoundOverview): Step[] {
	const { requests, rules } = round;
	// Who only reads gets neither: the settings, the head judges' requests and the rules are not theirs to see.
	if (requests === null || rules === null) return [demandStep(round), selectionStep(round), publishingStep(round), ...afterStepsToRead(round)];
	return [settingsStep(round), demandStep(round), requestsStep({ requests, rules }), rulesStep({ rules }), selectionStep(round), publishingStep(round), allocationStep(round), waitlistStep(round), itemsStep(round), peopleStep()];
}

/** The same steps as below, without telling anybody to do something. */
function afterStepsToRead({ published_at }: RoundOverview): Step[] {
	const now = published_at === null ? ({ flag: 'neutral', state: 'Depois da publicação' } as const) : ({ flag: 'info', state: 'Em uso' } as const);
	return [
		{ name: 'Alocação', page: 'alocacao', ...now, text: 'Quem faz o quê em cada dia, e a presença.' },
		{ name: 'Lista de espera', page: 'espera', ...now, text: 'Os lugares vazios, e quem cabe em cada um.' },
		{ name: 'Pendências', page: 'pendencias', ...now, text: 'O que cada pessoa com lugar já fez, e o que falta.' },
		{ name: 'Pessoas da rodada', page: 'pessoas', flag: 'neutral', state: 'Quando precisar', text: 'Todas as pessoas que se inscreveram, em qualquer situação.' }
	];
}

type ForHr = { requests: NonNullable<RoundOverview['requests']>; rules: NonNullable<RoundOverview['rules']> };

function settingsStep({ kind, hours, limit }: RoundOverview): Step {
	// Reports have no day, so they need no hours.
	const missing = [kind === 'presenca' && hours === null ? 'as horas de um dia normal' : null, limit === null ? 'o limite de pessoas' : null].filter((what) => what !== null);
	const step = { name: 'Ajustes', page: 'ajustes' };
	if (missing.length > 0) return { ...step, flag: 'warn', state: 'Falta', text: `Informe ${missing.join(' e ')}.` };
	const day = hours === null ? '' : `Dia normal ${hoursLine(hours)}. `;
	return { ...step, flag: 'ok', state: 'Pronto', text: `${day}Até ${counted(limit ?? 0, 'pessoa', 'pessoas')}.` };
}

function demandStep({ demand, limit }: RoundOverview): Step {
	const step = { name: 'Demanda', page: 'demanda' };
	if (demand.lines === 0) return { ...step, flag: 'warn', state: 'Falta', text: 'Nenhuma linha ainda.' };
	const fullest = demand.days.reduce((most, day) => (day.people > most.people ? day : most));
	const places = counted(fullest.people, 'lugar', 'lugares');
	const line = `${counted(demand.lines, 'linha', 'linhas')}. ${fullest.day === null ? `${places} no total` : `Dia mais cheio: ${dayLabel(fullest.day)}, com ${places}`}`;
	const over = limit === null ? 0 : fullest.people - limit;
	return over > 0 ? { ...step, flag: 'warn', state: 'Acima do limite', text: `${line}, ${over} acima do limite.` } : { ...step, flag: 'ok', state: 'Pronto', text: `${line}.` };
}

function requestsStep({ requests, rules }: ForHr): Step {
	return {
		name: 'Pedidos de chefes',
		page: 'pedidos',
		flag: 'neutral',
		state: requests.count === 0 ? 'Nenhum' : counted(requests.count, 'pedido', 'pedidos'),
		text: requestsLine(requests.limit, rules.draft !== null || rules.published !== null)
	};
}

/** What a request is worth: that is for the rules to say. */
export function requestsLine(limit: number | null, hasRules: boolean): string {
	if (!hasRules) return 'As regras vão dizer quantos pedidos valem.';
	if (limit === null) return 'As regras não olham para os pedidos: eles não mudam nada na seleção.';
	return `Pelas regras, ${limit === 1 ? 'vale 1 pedido' : `valem até ${limit} pedidos`}, e só para desempatar.`;
}

function rulesStep({ rules: { draft, published } }: Pick<ForHr, 'rules'>): Step {
	const step = { name: 'Regras', page: 'regras' };
	if (draft === null && published === null) return { ...step, flag: 'warn', state: 'Falta', text: 'Ainda não foram escritas.' };
	const now = published === null ? 'Nenhuma versão vale ainda' : `Vale a versão ${published.number}`;
	if (draft !== null) return { ...step, flag: 'warn', state: 'Rascunho', text: `Versão ${draft.number}, de ${momentLabel(draft.updated_at)}, ainda não publicada. ${now}.` };
	return { ...step, flag: 'ok', state: 'Publicadas', text: `${now}, publicada em ${momentLabel(published?.published_at ?? '')}.` };
}

function selectionStep({ selection }: RoundOverview): Step {
	const step = { name: 'Seleção', page: 'resultado' };
	if (selection === null) return { ...step, flag: 'neutral', state: 'Ainda não rodou', text: '' };
	const when = `Rodou em ${momentLabel(selection.at)}${selection.by === null ? '' : ` por ${selection.by}`}.`;
	return selection.state === 'aprovada' ? { ...step, flag: 'ok', state: 'Aprovada', text: when } : { ...step, flag: 'info', state: 'Proposta', text: `${when} Falta aprovar.` };
}

function publishingStep({ published_at }: RoundOverview): Step {
	const step = { name: 'Publicação', page: 'publicar' };
	return published_at === null
		? { ...step, flag: 'neutral', state: 'Não publicada', text: 'Quem se inscreveu ainda lê só “Inscrito”.' }
		: { ...step, flag: 'done', state: 'Publicada', text: `Em ${momentLabel(published_at)}.` };
}

/** The ones of after the result. They are used until the event ends, so none is ever "done". */
function allocationStep({ published_at }: RoundOverview): Step {
	const step = { name: 'Alocação', page: 'alocacao', flag: 'neutral' } as const;
	return published_at === null ? { ...step, state: 'Depois da publicação', text: 'Para dizer quem faz o quê em cada dia, e avisar as pessoas.' } : { ...step, flag: 'info', state: 'Em uso', text: 'Veja e mude quem faz o quê em cada dia, e avise as pessoas.' };
}

function waitlistStep({ published_at }: RoundOverview): Step {
	const step = { name: 'Lista de espera', page: 'espera', flag: 'neutral' } as const;
	return published_at === null ? { ...step, state: 'Depois da publicação', text: 'Para chamar alguém quando faltar gente.' } : { ...step, flag: 'info', state: 'Em uso', text: 'Chame alguém para cada lugar vazio.' };
}

function itemsStep({ published_at }: RoundOverview): Step {
	const step = { name: 'Pendências', page: 'pendencias', flag: 'neutral' } as const;
	return published_at === null ? { ...step, state: 'Depois da publicação', text: 'Para ver o que falta a cada pessoa com lugar.' } : { ...step, flag: 'info', state: 'Em uso', text: 'Veja quem não respondeu, e anote camisetas e documentos recebidos.' };
}

const peopleStep = (): Step => ({ name: 'Pessoas da rodada', page: 'pessoas', flag: 'neutral', state: 'Quando precisar', text: 'Recuse alguém, ou anote quem desistiu ou confirmou por telefone.' });

// ---- Settings ---------------------------------------------------------------

const UNDOES = 'A aprovação da seleção deixa de valer: será preciso rodar e aprovar de novo.';

/** What saving other hours, or another limit, does besides changing them. Said before it is saved. */
export function effectsOf(settings: Pick<RoundSettings, 'lines_with_normal_hours' | 'has_approval'>, what: 'hours' | 'limit'): string[] {
	const lines = settings.lines_with_normal_hours;
	const demand = lines === 0 ? 'Nenhuma linha da demanda usa estas horas ainda.' : `${lines === 1 ? 'Muda 1 linha da demanda, que não tem' : `Muda ${lines} linhas da demanda, que não têm`} horas próprias.`;
	return [...(what === 'hours' ? [demand] : []), ...(settings.has_approval ? [UNDOES] : [])];
}
export { UNDOES as UNDOES_APPROVAL };

type DefaultDay = RoundSettings['default_days'][number];

/** "Enduro, até 20 pessoas. 12 estão lá." */
export function defaultLine({ current, people }: Pick<DefaultDay, 'current' | 'people'>): string {
	if (current === null) return 'Nenhuma';
	const start = `${current.name}, ${current.limit === null ? 'sem máximo' : `até ${counted(current.limit, 'pessoa', 'pessoas')}`}`;
	return people === 0 ? start : `${start}. ${people === 1 ? '1 está' : `${people} estão`} lá.`;
}

/** The one of before keeps its people until HR moves them. Null: there is nobody. */
export const earlierLine = (earlier: DefaultDay['earlier']): string | null =>
	earlier.length === 0 ? null : `Ainda em ${earlier.map(({ name, people }) => `${name}: ${counted(people, 'pessoa', 'pessoas')}`).join('; ')}.`;

const FIELD = { horas: 'Horas de um dia normal', limite_pessoas: 'Limite de pessoas', aprovacoes_necessarias: 'Aprovações necessárias' };

/** "Limite de pessoas: de 150 para 160" */
export function changeLine({ field, from, to }: RoundSettings['changes'][number]): string {
	const said = (value: string | null) => (value === null ? 'nada' : value.replace('-', ' às '));
	return from === null ? `${FIELD[field]}: ${said(to)}` : `${FIELD[field]}: de ${said(from)} para ${said(to)}`;
}

/** After linking to an event of the site: the activities whose prova or queue has no equal there. */
export function notFoundLine(missing: { activity: string; kind: 'prova' | 'fila' | null; name_before: string | null }[]): string {
	if (missing.length === 0) return '';
	const list = missing.map(({ activity, kind, name_before }) => (kind === null ? activity : `${activity} (${kind}${name_before === null ? '' : ` ${name_before}`})`)).join('; ');
	return `Vinculado. Não achei lá, com o mesmo código: ${list}. Enquanto isso, quem avaliar estas atividades teria acesso ao evento inteiro. Fale com quem cuida do sistema para ligá-las.`;
}
