/**
 * What HR reads for each of the API's words. The API keeps those of
 * docs/voluntarios.md; people read these.
 */
import type { components } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';

type Schemas = components['schemas'];
export type RegistrationItem = Schemas['RegistrationItem'];
export type Registration = Schemas['Registration'];
export type ManagedProgram = Schemas['ManagedProgram'];
export type RegistrationState = Schemas['VolunteerRegistrationState'];
type InternalState = Schemas['InternalState'];

export const registrationAddress = (program: string, id: number) => `${MANAGE_VOLUNTEERS_PATH}/cadastro?prog=${encodeURIComponent(program)}&id=${id}`;
export const API = '/manage/volunteers';

export const STATE: Record<RegistrationState, { text: string; flag: FlagKind }> = {
	rascunho: { text: 'Rascunho', flag: 'neutral' },
	em_analise: { text: 'Em análise', flag: 'info' },
	falta_informacao: { text: 'Falta informação', flag: 'warn' },
	aprovado: { text: 'Aprovado', flag: 'ok' },
	recusado: { text: 'Não aprovado', flag: 'danger' }
};

export const CPF: Record<RegistrationItem['cpf'], string> = {
	informado: 'Informado',
	nao_tem: 'Disse que não tem',
	em_conflito: 'Está em outro cadastro',
	nao_guardado: 'Não foi possível guardar',
	nao_informado: 'Ainda não informou'
};

/** Short, for the list; and what it means, for the record. */
export const TO_CHECK: Record<RegistrationItem['to_check'][number], { short: string; long: string }> = {
	never_sent: { short: 'Só importado', long: 'Veio de uma planilha antiga. A pessoa ainda não conferiu os dados.' },
	cpf_in_conflict: { short: 'CPF repetido', long: 'O CPF informado está em outro cadastro. Ou são a mesma pessoa, ou um dos números está errado. Não dá para aprovar antes de resolver.' },
	no_cpf: { short: 'Sem CPF', long: 'Não há CPF no cadastro. Peça à pessoa, ou confirme que ela não tem.' },
	duplicates: { short: 'Talvez repetido', long: 'Pode haver outro cadastro da mesma pessoa.' },
	no_rank: { short: 'Sem sugestão de cargo', long: 'A formação informada não basta para sugerir um cargo. Escolha um ao aprovar.' }
};

export const PART_STATE: Record<InternalState, string> = {
	inscrito: 'Inscrito', elegivel: 'Elegível', nao_elegivel: 'Não elegível', selecionado: 'Selecionado', lista_de_espera: 'Lista de espera',
	nao_selecionado: 'Não selecionado', recusado: 'Recusado', confirmado: 'Confirmado', desistiu: 'Desistiu', presente: 'Presente', ausente: 'Ausente',
	entregue: 'Entregue', entregue_atrasado: 'Entregue com atraso', nao_entregue: 'Não entregue'
};
export const STANDING: Record<Registration['standing']['state'], string> = { probatorio: 'Em período probatório', regular: 'Regular', observacao: 'Em observação', suspenso: 'Suspenso' };
export const CERTAINTY = { declarado: 'a pessoa contou', alocado: 'estava na escala', confirmado: 'confirmado' };
export const MEANS: Record<string, string> = { 'gov.br': 'gov.br', 'e-cpf': 'e-CPF', presencial: 'pessoalmente, com documento' };
export const SIGN: Record<string, string> = { nome: 'mesmo nome', email: 'mesmo e-mail', cpf: 'mesmo CPF', usuario: 'mesmo usuário do fórum' };
const LEVEL: Record<string, string> = { tecnico: 'Técnico', graduacao: 'Graduação', especializacao: 'Especialização', mestrado: 'Mestrado', doutorado: 'Doutorado' };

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
export function historyLine(h: Registration['history'][number]): string {
	const where = [h.event ?? 'evento não informado', h.day === null ? null : brDay(h.day)].filter(Boolean).join(', ');
	const result = h.result === null || h.result === 'presente' || h.result === 'entregue' ? '' : `, ${PART_STATE[h.result].toLowerCase()}`;
	return `${h.year}, ${where}: ${h.activity} (${CERTAINTY[h.certainty]}${result})`;
}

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
