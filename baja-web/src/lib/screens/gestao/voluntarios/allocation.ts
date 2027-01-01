/**
 * Who works where on each day, in words (BAJAAPP-131, part 5): what HR reads
 * on the board, before a change is saved, and in "Avisos".
 *
 * Two kinds of text are never mixed: what HR writes for itself (the reason),
 * and what the person will read. See components/ChangeReview.svelte.
 */
import type { components } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { withTops } from '#lib/screens/voluntarios/activities.ts';
import { dayLabel, momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { counted, roundAddress } from './rounds.ts';

type Schemas = components['schemas'];
export type Allocation = Schemas['Allocation'];
export type AllocationLine = Schemas['AllocationLine'];
export type AllocatedPerson = Schemas['AllocatedPerson'];
export type AllocationChange = Schemas['AllocationChange'];
export type AllocationTarget = Schemas['AllocationTarget'];
export type AllocationChanged = Schemas['AllocationChanged'];
export type ChangedPerson = AllocationChanged['people'][number];
export type AllocationDay = Schemas['AllocationDay'];
export type AllocationDayChange = Schemas['AllocationDayChange'];
export type AllocationMessage = Schemas['AllocationMessage'];
export type PersonAllocation = Schemas['PersonAllocation'];
export type Counts = Pick<Allocation, 'untold' | 'told'>;

/** The pages of the allocation, in the order of their links. "" is the board. */
export const ALLOCATION_PAGES = [
	{ page: '', name: 'Quem faz o quê', isToRead: true },
	{ page: 'pessoas', name: 'Pessoas', isToRead: true },
	{ page: 'avisos', name: 'Avisos', isToRead: false },
	{ page: 'mudancas', name: 'Mudanças', isToRead: false },
	{ page: 'preencher', name: 'Preencher lugares', isToRead: false },
	{ page: 'grupos', name: 'Grupos de WhatsApp', isToRead: false },
	{ page: 'papeis', name: 'Acesso à área dos juízes', isToRead: false },
	{ page: 'presenca', name: 'Presença', isToRead: true },
	{ page: 'historico', name: 'Depois do evento', isToRead: false }
] as const;
/** Who only reads has three of them: in the others everything is a change, or lets somebody in. */
export const allocationPages = (mayPrepare: boolean) => ALLOCATION_PAGES.filter(({ isToRead }) => mayPrepare || isToRead);
export type AllocationPage = (typeof ALLOCATION_PAGES)[number]['page'];
export const allocationAddress = (program: string, round: number, page: AllocationPage = '') => roundAddress(program, round, `alocacao${page === '' ? '' : `/${page}`}`);

// ---- People to be told ------------------------------------------------------

/** Always on the page, always of the same size: how many people still do not know what changed. */
export function untoldLine({ untold, told }: Counts): { text: string; link: string | null } {
	if (untold === 0) return { text: told === 0 ? 'Ninguém tem atividade ainda.' : 'Não há nada para avisar agora.', link: null };
	if (told === 0) return { text: 'Ninguém foi avisado ainda.', link: 'Avisar as pessoas' };
	return { text: untold === 1 ? '1 pessoa tem mudanças e ainda não foi avisada.' : `${untold} pessoas têm mudanças e ainda não foram avisadas.`, link: 'Ver quem' };
}

/** Who may tell people. Said to whoever may not. */
export const WHO_TELLS = 'Quem avisa as pessoas é quem tem o papel “RH de voluntários”.';

/** HR's first sending also lets the leaders move their people (BAJAAPP-174). Said before it, and never again. */
export const FIRST_SENDING = 'Depois deste envio, os líderes podem mudar as pessoas dentro das suas atividades.';

// ---- The board --------------------------------------------------------------

/** During the event the board opens on today. Before and after it, on the first day. */
export const openingDay = ({ days, now }: Pick<Allocation, 'days' | 'now'>): string | null => (days.includes(now.day) ? now.day : (days[0] ?? null));

export const activitiesOf = (line: Pick<AllocationLine, 'activities'>) => line.activities.map(({ name }) => name).join(' ou ');
export const hoursOf = ({ from, to }: { from: string | null; to: string | null }) => (from === null || to === null ? '' : `${from} às ${to}`);
/** "Suspensão, 08:00 às 12:00" */
export const placeName = (line: Pick<AllocationLine, 'activities' | 'from' | 'to'>) => [activitiesOf(line), hoursOf(line)].filter((part) => part !== '').join(', ');

/**
 * The places of a day: by hour, and an extra one right after what was asked
 * for there. The default activity comes last. What is no longer needed is only
 * there while somebody is on it.
 */
export function linesOf({ lines }: Pick<Allocation, 'lines'>, day: string | null): AllocationLine[] {
	const order = (line: AllocationLine) => [line.kind === 'default' ? '1' : '0', line.from ?? '', activitiesOf(line), line.kind === 'extra' ? '1' : '0'].join('|');
	return lines.filter((line) => line.day === day && (!line.is_closed || line.placed.length > 0)).sort((a, b) => order(a).localeCompare(order(b), 'pt-BR') || a.id - b.id);
}

/** Beside the name of a place: "3 de 4", "lugar extra", "11 pessoas". */
export function fullness({ kind, places, placed, is_closed }: AllocationLine): string {
	if (kind === 'extra') return 'lugar extra';
	if (kind === 'default') return places === null ? counted(placed.length, 'pessoa', 'pessoas') : `${placed.length} de até ${places}`;
	return is_closed ? 'não precisa mais' : `${placed.length} de ${places}`;
}

/** What a place asks for: "Só Juiz", "Juiz ou acima", "Com CNH". */
export function asksFor({ committee, rank, credential }: Pick<AllocationLine, 'committee' | 'rank' | 'credential'>): string {
	return [committee ? 'Comitê' : null, rank === null ? null : rank.only ? `Só ${rank.name}` : `${rank.name} ou acima`, credential === null ? null : `Com ${credential.name}`].filter((part) => part !== null).join(', ');
}

/** Under the button of a day: "faltam 3", or "completo". */
export function dayState({ lines }: Pick<Allocation, 'lines'>, day: string | null): string {
	const asked = lines.filter((line) => line.day === day && line.kind === 'asked' && !line.is_closed);
	if (asked.length === 0) return 'sem demanda';
	const missing = asked.reduce((sum, line) => sum + line.missing, 0);
	return missing === 0 ? 'completo' : missing === 1 ? 'falta 1' : `faltam ${missing}`;
}

export const hasProblem = (line: AllocationLine) => line.placed.some(({ warnings }) => warnings.length > 0);

/** The line somebody is on that day. */
export const lineOf = ({ lines }: Pick<Allocation, 'lines'>, person: number, day: string | null): AllocationLine | undefined =>
	lines.find((line) => line.day === day && line.placed.some((placed) => placed.person === person));

/** Beside a name on "Pessoas" and in a search, for one day. */
export function dayOf(board: Pick<Allocation, 'lines'>, person: AllocatedPerson, day: string | null): { text: string; line: AllocationLine | null; canCome: boolean } {
	const line = lineOf(board, person.id, day);
	if (line !== undefined) return { text: activitiesOf(line), line, canCome: true };
	const canCome = day === null || person.free.some((free) => free.day === day);
	// Whoever HR included was never asked: that is not a "no".
	return { text: canCome ? 'Livre' : person.free.length === 0 ? 'Não disse se pode' : 'Não pode vir', line: null, canCome };
}

const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
/** Part of the name or of the nickname. "jose" finds José. */
export const isCalled = ({ name, nickname }: { name: string; nickname: string | null }, text: string): boolean => plain(`${name} ${nickname ?? ''}`).includes(plain(text.trim()));

/** "Ana Teste" to "Ana": in a title or on a button. */
export const firstName = (name: string) => name.split(' ')[0];
/** "Ana", "Ana e Bruno", "Ana, Bruno e Caio" */
export const namesOf = (names: string[]) => (names.length < 2 ? names.join('') : `${names.slice(0, -1).join(', ')} e ${names[names.length - 1]}`);

// ---- A change ---------------------------------------------------------------

/** João's ready ones. "Outro" has a text of its own. */
export const REASONS = ['Faltou alguém', 'Mais trabalho que o previsto', 'Pedido do líder da atividade', 'A própria pessoa pediu'];
export const OTHER_REASON = 'Outro';

/** Where somebody goes who is put on this place. A full one, or an extra one, takes nobody else: an extra place opens beside it. */
export function placeTarget(place: AllocationLine, normal: Allocation['hours']): AllocationTarget {
	if (place.kind === 'default' && place.day !== null) return { kind: 'default', day: place.day };
	if (place.missing > 0) return { kind: 'line', line: place.id };
	const isNormal = place.from === normal?.from && place.to === normal?.to;
	return { kind: 'activity', activity: place.activities[0].id, day: place.day, hours: isNormal || place.from === null || place.to === null ? null : { from: place.from, to: place.to } };
}

/** "Ana e Bia", or "40 pessoas": a sentence with more than four names is not read by anybody. */
export const fewNames = (people: readonly { name: string }[]) => (people.length > 4 ? `${people.length} pessoas` : namesOf(people.map(({ name }) => firstName(name))));

/** Going on despite a warning always has a reason. */
export const needsReason = ({ confirm }: Pick<AllocationChanged, 'confirm'>) => confirm.length > 0;
/** For an extra place HR may say why, and does not have to. */
export const offersReason = (change: Pick<AllocationChanged, 'is_extra' | 'confirm'>) => change.is_extra || needsReason(change);

/** One day as the person reads it: "Motor (Segurança), das 10:42 às 12:00". Null: nothing to do. */
export function dayLine(day: AllocationDay | null): string {
	if (day === null || day.activities.length === 0) return 'Nenhuma atividade';
	return [withTops(day).join(' ou '), day.from === null || day.to === null ? '' : `das ${day.from} às ${day.to}`].filter((part) => part !== '').join(', ');
}
/** What they did before the change, on the same day: "Você fez: Suspensão, das 08:00 às 10:42" */
export const doneLines = (day: AllocationDay | null) => (day?.done ?? []).map((part) => `Já feito: ${withTops(part).join(' ou ')}, das ${part.from} às ${part.to}`);
/**
 * The days on which this person will read something new, as they will read them.
 * A day may have changed twice: earlier, without telling them, and now. They
 * read only the end of it, against what they were last told.
 */
export function willRead({ changes, earlier_changes }: Pick<ChangedPerson, 'changes' | 'earlier_changes'>): (AllocationDayChange & { isEarlier: boolean })[] {
	const days = new Map(earlier_changes.map((change) => [change.day, { ...change, isEarlier: true }]));
	for (const change of changes) days.set(change.day, { ...change, before: days.has(change.day) ? (days.get(change.day)?.before ?? null) : change.before, isEarlier: false });
	return [...days.values()].filter(({ before, now }) => JSON.stringify(before) !== JSON.stringify(now)).sort((a, b) => (a.day ?? '').localeCompare(b.day ?? ''));
}
export const whichDay = (day: string | null) => (day === null ? 'Relatórios' : dayLabel(day));

/** Whose message goes with the change, by person. An empty one is no message. */
export const messagesToSend = (messages: Record<number, string>, told: number[]) => Object.fromEntries(told.filter((person) => (messages[person] ?? '').trim() !== '').map((person) => [person, messages[person].trim()]));

/** A server that said nothing, or stopped in the middle: the change may have been saved or not. */
export const mayBeSaved = (httpStatus: number) => httpStatus === 0 || httpStatus >= 500;

// ---- "Avisos" ---------------------------------------------------------------

export const SITUATION: Record<AllocationMessage['situation'], { text: string; flag: FlagKind }> = {
	nothing_to_do: { text: 'Sem atividade', flag: 'neutral' },
	never_told: { text: 'Nunca avisada', flag: 'warn' },
	changed: { text: 'Mudou depois do aviso', flag: 'warn' },
	cannot: { text: 'Não pode', flag: 'danger' },
	no_answer: { text: 'Sem resposta', flag: 'info' },
	confirmed: { text: 'Confirmou', flag: 'ok' }
};
/** The choices of the list. "avisar" goes across the others: who said "não pode" may also have something to be told. */
export const FILTERS = [
	{ value: 'avisar', text: 'Falta avisar' },
	{ value: 'changed', text: 'Mudou depois do aviso' },
	{ value: 'no_answer', text: 'Sem resposta' },
	{ value: 'cannot', text: 'Não pode' },
	{ value: 'confirmed', text: 'Confirmou' },
	{ value: 'sem_email', text: 'O e-mail não chegou' },
	{ value: 'todos', text: 'Todas as pessoas' }
] as const;
export type Filter = (typeof FILTERS)[number]['value'];
export function isIn(person: Pick<AllocationMessage, 'situation' | 'is_untold' | 'email'>, filter: Filter): boolean {
	if (filter === 'todos') return true;
	if (filter === 'avisar') return person.is_untold;
	if (filter === 'sem_email') return person.email?.state === 'failed' || person.email?.state === 'unsure';
	return person.situation === filter;
}

type Email = NonNullable<AllocationMessage['email']>;
/** Why it did not go, and what HR can do. */
const NOT_SENT: Record<NonNullable<Email['why']>, string> = {
	refused: 'o servidor de e-mail recusou todas as tentativas. Avise a pessoa de outro jeito.',
	bad_address: 'o endereço não existe ou não recebe mensagens. Peça outro à pessoa.',
	no_address: 'a pessoa não tem e-mail no cadastro.',
	not_allowed: 'este site é de teste, e só escreve para os endereços da lista dele.',
	left: 'a pessoa saiu antes de ele ir.',
	no_place: 'a pessoa perdeu a vaga antes de ele ir.',
	other: 'algo deu errado no sistema. Avise quem cuida dele.'
};
/** What became of the e-mail of the last notice. isBad: HR has something to do. */
export function emailLine({ state, at, why }: Email): { text: string; isBad: boolean } {
	if (state === 'sent') return { text: `E-mail enviado${at === null ? '' : `, ${momentLabel(at)}`}`, isBad: false };
	if (state === 'queued') return { text: why === null ? 'E-mail na fila' : 'E-mail na fila: o servidor de e-mail recusou, e vamos tentar de novo', isBad: false };
	if (state === 'unsure') return { text: 'Não sabemos se o e-mail chegou. Confirme com a pessoa.', isBad: true };
	return { text: `O e-mail não foi enviado: ${NOT_SENT[why ?? 'other']}`, isBad: true };
}
