/**
 * What HR reads for each of the API's words. The API keeps those of
 * docs/voluntarios.md; people read these.
 */
import type { components, paths } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
import { activityName } from '#lib/screens/perfil/history.ts';
import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';

type Schemas = components['schemas'];
export type RegistrationItem = Schemas['RegistrationItem'];
export type Registration = Schemas['Registration'];
export type ManagedProgram = Schemas['ManagedProgram'];
export type RegistrationState = Schemas['VolunteerRegistrationState'];
type InternalState = Schemas['InternalState'];
export type ManagedEvent = Schemas['ManagedEvent'];
export type EventProgress = Schemas['EventProgress'];
export type SignupItem = Schemas['SignupItem'];
export type RoleCount = Schemas['RoleCount'];
export type ComparedRecord = Schemas['ComparedRecord'];
export type RelationResult = Schemas['RelationResult'];
export type RelationEvaluation = Schemas['RelationEvaluation'];
export type Audience = Schemas['Audience'];
export type EventExceptions = Schemas['EventExceptions'];

export const registrationAddress = (program: string, id: number) => `${MANAGE_VOLUNTEERS_PATH}/cadastro?prog=${encodeURIComponent(program)}&id=${id}`;
export const pairAddress = (program: string, pair: number) => `${MANAGE_VOLUNTEERS_PATH}/repetidos/par?prog=${encodeURIComponent(program)}&par=${pair}`;
export const API = '/manage/volunteers';

export const STATE: Record<RegistrationState, { text: string; flag: FlagKind }> = {
	rascunho: { text: 'Rascunho', flag: 'neutral' },
	em_analise: { text: 'Em análise', flag: 'info' },
	falta_informacao: { text: 'Falta informação', flag: 'warn' },
	aprovado: { text: 'Aprovado', flag: 'ok' },
	recusado: { text: 'Não aprovado', flag: 'danger' }
};

export const CPF: Record<NonNullable<RegistrationItem['cpf']>, string> = {
	informado: 'Informado',
	nao_tem: 'Disse que não tem',
	em_conflito: 'Já foi conferido com outra pessoa',
	nao_guardado: 'Não foi possível guardar',
	de_novo: 'Pedimos para escrever de novo',
	nao_informado: 'Ainda não informou'
};

/** Short, for the list; and what it means, for the record. */
export const TO_CHECK: Record<RegistrationItem['to_check'][number], { short: string; long: string }> = {
	never_sent: { short: 'Só importado', long: 'Veio de uma planilha antiga. A pessoa ainda não conferiu os dados.' },
	cpf_in_conflict: { short: 'CPF repetido', long: 'O CPF informado já foi conferido com outra pessoa. Ou são a mesma, ou o número está errado. Não dá para aprovar antes de resolver.' },
	no_cpf: { short: 'Sem CPF', long: 'Não há CPF no cadastro. Peça à pessoa, ou confirme que ela não tem.' },
	duplicates: { short: 'Talvez repetido', long: 'Pode haver outro cadastro da mesma pessoa.' },
	no_rank: { short: 'Sem sugestão de cargo', long: 'A formação informada não basta para sugerir um cargo. Escolha um ao aprovar.' },
	rank_elsewhere: { short: 'Cargo com o RH principal', long: 'Uma planilha antiga sugere um cargo para esta pessoa. Quem decide o cargo, e aprova o cadastro, é o RH do programa principal. Ela já aparece para ele entre quem precisa de atenção.' },
	name_changed: { short: 'Nome mudou', long: 'O nome mudou depois que a identidade foi conferida.' },
	relation: { short: 'Vínculo por avaliar', long: 'Ninguém avaliou ainda o que a pessoa respondeu sobre equipes.' }
};

/** What each means for the program asked about: HR of a regional chooses no rank, and asks the person for the education. */
export const toCheckLine = (reason: keyof typeof TO_CHECK, { registrations_of }: Pick<ManagedProgram, 'registrations_of'>): string =>
	reason === 'no_rank' && registrations_of !== null ? 'Falta a formação, que diz com qual cargo a pessoa começa. Peça a ela antes de aprovar.' : TO_CHECK[reason].long;

/** Ready to send when HR of a regional cannot approve for want of it. They may change it. */
export const ASK_EDUCATION = 'Para aprovar o seu cadastro, falta a sua formação: o nível, o curso, a escola e o ano de conclusão. Preencha a parte “Formação” do seu perfil e envie o cadastro de novo.';

/** One choice of the list: people who need somebody to do something. */
export const ATTENTION = {
	phone: 'Telefone que não funciona, ou nenhum',
	email: 'E-mail que não funciona, ou nenhum',
	name: 'Nome mudou depois da conferência',
	history: 'Apontou um erro no histórico',
	rank: 'Espera o cargo, e um regional não pode decidir'
};

/** Who an event is for. */
export const AUDIENCE: Record<Audience, string> = {
	todos: 'Todas as pessoas',
	nao_formados: 'Quem ainda não é formado',
	formados: 'Quem já é formado'
};

/**
 * What is missing or looks wrong in the profile: "contact.phone" to what HR
 * reads beside it. The person reads the same about what is wrong.
 */
export function profileProblems({ missing, wrong }: Pick<Registration, 'missing' | 'wrong'>): Map<string, string> {
	const problems = new Map(wrong.map(({ field, message }) => [field, message]));
	for (const { card, field, reason } of missing) {
		if (reason !== 'wrong') problems.set(`${card}.${field}`, reason === 'missing' ? 'Falta no perfil' : 'A pessoa ainda não confirmou se continua igual');
	}
	return problems;
}
/** The problem of a field, or of something inside it ("education.items.1.year"). */
export const problemOf = (problems: Map<string, string>, field: string): string | undefined => [...problems].find(([key]) => key === field || key.startsWith(`${field}.`))?.[1];

/** What HR decided about somebody's relation with a team. Null: nobody read it yet. */
export const RELATION: Record<RelationResult, { text: string; flag: FlagKind }> = {
	sem_impedimento: { text: 'Sem impedimento', flag: 'ok' },
	restrito: { text: 'Com restrição', flag: 'warn' },
	nao_elegivel: { text: 'Não elegível enquanto durar', flag: 'danger' }
};
type Relation = NonNullable<RegistrationItem['relation']>;
/** A "Não" waits for HR only when it took the place of another answer. Where the page has only the "Não", this says so. */
export const tookItBack = ({ has_tie, is_waiting }: Pick<Relation, 'has_tie' | 'is_waiting'>): string | null => (has_tie === false && is_waiting ? 'Antes a pessoa tinha respondido outra coisa. Veja na ficha.' : null);
/** A plain "Não" needs nobody: it never waited, and has no result. */
export function relationState({ is_waiting, result }: Pick<Relation, 'is_waiting' | 'result'>): { text: string; flag: FlagKind } {
	if (is_waiting) return { text: 'Por avaliar', flag: 'info' };
	return result === null ? { text: 'Não precisa avaliar', flag: 'neutral' } : RELATION[result];
}

export const PART_STATE: Record<InternalState, string> = {
	inscrito: 'Inscrito', elegivel: 'Elegível', nao_elegivel: 'Não elegível', selecionado: 'Selecionado', lista_de_espera: 'Lista de espera',
	nao_selecionado: 'Não selecionado', recusado: 'Recusado', confirmado: 'Confirmado', desistiu: 'Desistiu', presente: 'Presente', ausente: 'Ausente',
	entregue: 'Entregue', entregue_atrasado: 'Entregue com atraso', nao_entregue: 'Não entregue'
};
export const STANDING: Record<Registration['standing']['state'], string> = { probatorio: 'Em período probatório', regular: 'Regular', observacao: 'Em observação', suspenso: 'Suspenso' };
export const CERTAINTY = { declarado: 'a pessoa contou', alocado: 'estava na escala', confirmado: 'confirmado' };
export const MEANS: Record<string, string> = { 'gov.br': 'Pelo gov.br', 'e-cpf': 'Por e-CPF', presencial: 'Pessoalmente, com documento' };
export const SIGN: Record<string, string> = { nome: 'mesmo nome', email: 'mesmo e-mail', cpf: 'mesmo CPF', usuario_forum: 'mesmo usuário do fórum' };
const LEVEL: Record<string, string> = { medio: 'Ensino médio', tecnico: 'Técnico', graduacao: 'Graduação', especializacao: 'Especialização', mestrado: 'Mestrado', doutorado: 'Doutorado' };

const joined = (parts: (string | number | null)[]) => parts.filter((part) => part !== null && part !== '').join(', ');
const brDay = (day: string) => day.split('-').reverse().join('/');

export function educationLine(e: Schemas['Education']): string {
	return joined([LEVEL[e.level] ?? e.level, e.course, e.school, e.year, e.finished === false ? 'em andamento' : null]);
}

export function teamLine(t: Registration['teams'][number]): string {
	const when = t.from === null && t.to === null ? null : `${t.from === null ? '?' : t.from.slice(0, 4)} a ${t.to === null ? 'hoje' : t.to.slice(0, 4)}`;
	return joined([t.kind, t.team, t.school, when]);
}

/** "2026, Nacional: Projeto (confirmado)", and what came of it when it was not the usual. */
export function historyLine(h: HistoryFact): string {
	const where = [h.event ?? 'evento não informado', h.day === null ? null : brDay(h.day)].filter(Boolean).join(', ');
	return `${h.year}, ${where}: ${activityName(h)} (${howWeKnow(h)})`;
}
/** Under the name of the event: "Projeto, 05/03/2026 (confirmado)". */
export const factLine = (h: Omit<HistoryFact, 'event' | 'year'>) => `${activityName(h)}${h.day === null ? '' : `, ${brDay(h.day)}`} (${howWeKnow(h)})`;
type HistoryFact = Pick<Registration['history'][number], 'year' | 'day' | 'event' | 'activity' | 'detail' | 'certainty' | 'result'>;
const howWeKnow = ({ certainty, result }: Pick<HistoryFact, 'certainty' | 'result'>) =>
	`${CERTAINTY[certainty]}${result === null || result === 'presente' || result === 'entregue' ? '' : `, ${PART_STATE[result].toLowerCase()}`}`;

/** "Comitê nacional (Coordenador), desde 01/01/2026" */
export const seatLine = (seat: Registration['committees'][number]) => `${seat.name} (${seat.position}), desde ${brDay(seat.from)}${seat.to === null ? '' : `, até ${brDay(seat.to)}`}`;

export function standingLine(s: Registration['standing']): string {
	const since = s.since === null ? '' : `, desde ${brDay(s.since)}`;
	return `${STANDING[s.state]}${since}${s.until === null ? '' : `, até ${brDay(s.until)}`}`;
}

/** "3 pessoas viram Assessor Técnico" for the question before approving many. */
export function ranksOf(items: RegistrationItem[]): string[] {
	const counts = new Map<string, number>();
	for (const item of items) {
		const rank = item.rank?.name ?? item.suggested_rank?.name ?? '';
		counts.set(rank, (counts.get(rank) ?? 0) + 1);
	}
	return [...counts].map(([rank, count]) => `${rank}: ${count} ${count === 1 ? 'pessoa' : 'pessoas'}`);
}

/** "mesmo nome, mesmo e-mail". A CPF that somebody only typed says less than one HR checked, so the line says so. */
export const signsLine = (signs: string[], isCpfUnchecked = false) =>
	signs.map((sign) => `${SIGN[sign] ?? sign}${sign === 'cpf' && isCpfUnchecked ? ' (só digitado, ninguém conferiu)' : ''}`).join(', ');

export type WaitingPair = NonNullable<Pair['waiting']>;
export type Pair = paths['/api/app/manage/volunteers/duplicate']['get']['responses']['200']['content']['application/json'];
/** What became of the last link of a pair that waits for the person. "name" is whose record it is about. */
export function linkLine({ state, email, valid_until }: WaitingPair, name: string): string {
	if (state === 'no_address' || email === null) return `O cadastro de ${name} não tem e-mail para receber o link. Escreva um em "Corrigir o e-mail".`;
	if (state === 'queued') return `O link vai para ${email} em instantes.`;
	if (state === 'sent') return `O link foi para ${email}${valid_until === null ? '' : ` e vale até ${momentLabel(valid_until)}`}.`;
	if (state === 'not_sent') return `Não foi possível mandar o link para ${email}. Confira se o e-mail está certo.`;
	return `O link que foi para ${email} venceu. Mande outro.`;
}

/** The e-mails, by the code of their text. */
export const EMAIL: Record<string, string> = {
	convite: 'Convite', link_conta: 'Link para entrar', conta_ligada: 'Conta ligada ao cadastro', email_corrigido: 'E-mail do cadastro mudado', cadastro_novidade: 'Novidade no cadastro',
	inscricao_recebida: 'Inscrição recebida', lembrete: 'Lembrete'
};

/** Without one in the address: the newest that HR is not still setting up. */
export function chooseEvent<Event extends Pick<ManagedEvent, 'id' | 'state'>>(events: Event[], asked: string | null): Event | undefined {
	return asked === null ? (events.find(({ state }) => state !== 'rascunho') ?? events[0]) : events.find(({ id }) => String(id) === asked);
}

/** Is this event taking sign-ups? In words, with the date that matters. */
export function eventState(event: Pick<ManagedEvent, 'state' | 'opens_at' | 'closes_at'>, now: Date): string {
	if (event.state !== 'aberta') return event.state === 'encerrada' ? 'Inscrições encerradas' : 'Ainda em preparação';
	if (event.opens_at !== null && now < new Date(event.opens_at)) return `As inscrições abrem em ${momentLabel(event.opens_at)}`;
	if (event.closes_at === null) return 'Inscrições abertas';
	return now <= new Date(event.closes_at) ? `Inscrições abertas até ${momentLabel(event.closes_at)}` : `As inscrições fecharam em ${momentLabel(event.closes_at)}`;
}

/** "20/03, 12:00 às 24:00", or from one day to another: "20/03 12:00 até 22/03 24:00". */
export function periodLine({ from, to, note }: SignupItem['rounds'][number]['available'][number]): string {
	const [start, end] = [from, to].map((moment) => momentLabel(moment).split(' às '));
	// What ends at midnight ends on the day before, at 24:00.
	if (end[1] === '00:00') [end[0], end[1]] = [momentLabel(new Date(new Date(to).getTime() - 60_000).toISOString()).split(' às ')[0], '24:00'];
	const when = start[0] === end[0] ? `${start[0]}, ${start[1]} às ${end[1]}` : `${start.join(' ')} até ${end.join(' ')}`;
	return note === null || note === '' ? when : `${when} (${note})`;
}

/** What people are at an event, in order: the ranks, "Comitê", and "Sem cargo" for who has neither. */
export const roleName = (role: RoleCount) => role.name ?? 'Sem cargo';

/**
 * A line of two records being compared. The server gives some with its own
 * words: "graduacao, Mecânica", "BAJA (em_analise)", "25/12/2026, importacao".
 */
export function comparedLine(field: keyof ComparedRecord['says'], line: string): string {
	if (field === 'education') return line.replace(/^[a-z]+/, (level) => LEVEL[level] ?? level);
	if (field === 'registrations') return line.replace(/\((\w+)\)$/, (all, state: RegistrationState) => (STATE[state] === undefined ? all : `(${STATE[state].text})`));
	if (field === 'created') return line.replace(/\w+$/, (origin) => ORIGIN[origin] ?? origin);
	return line;
}
const ORIGIN: Record<string, string> = { inscricao: 'pela própria pessoa', importacao: 'de uma planilha', manual: 'pelo RH' };
