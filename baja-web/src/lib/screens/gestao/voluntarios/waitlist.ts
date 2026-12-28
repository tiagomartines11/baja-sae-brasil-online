/** After the result is out, in words: the open places, who waits for one, and what HR can write down about anybody. */
import type { components } from '#lib/api/app-api.d.ts';
import type { FlagKind } from '#lib/screens/resultados/labels.ts';
import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
import { placeLine } from './demand.ts';

type Schemas = components['schemas'];
export type OpenPlaces = Schemas['OpenPlaces'];
export type OpenPlace = OpenPlaces['open'][number];
export type WaitingPerson = Schemas['WaitingPeople']['items'][number];
export type RoundCandidate = Schemas['RoundCandidates']['items'][number];
export type State = Schemas['InternalState'];

/** "qui., 20/03, 13:00 às 18:00: Projeto. Faltam 2 de 10, 5 pessoas cabem" */
export function openPlaceLine(place: OpenPlace): string {
	const fit = place.fit === 0 ? 'ninguém da espera cabe' : place.fit === 1 ? '1 pessoa cabe' : `${place.fit} pessoas cabem`;
	return `${placeLine(place)}. ${place.missing === 1 ? 'Falta 1' : `Faltam ${place.missing}`} de ${place.people}, ${fit}`;
}

/** What helps HR to choose, in one line: "3º da espera. Já fez isto em 2 eventos. É a 1ª preferência" */
export function aboutWaiting({ position, experience, preference }: Pick<WaitingPerson, 'position' | 'experience' | 'preference'>): string {
	return [
		position === null ? 'Inscreveu-se depois da seleção' : `${position}º da espera`,
		experience === 0 ? null : `Já fez isto em ${experience === 1 ? '1 evento' : `${experience} eventos`}`,
		preference === null ? null : `É a ${preference}ª preferência`
	].filter((part) => part !== null).join('. ');
}

/** The other places somebody fits, by day: they can have one a day. */
export function byDay(places: WaitingPerson['other_places']): { day: string; places: WaitingPerson['other_places'] }[] {
	const days = [...new Set(places.map(({ day }) => day ?? ''))];
	return days.map((day) => ({ day: day === '' ? 'Sem dia' : dayLabel(day), places: places.filter((place) => (place.day ?? '') === day) }));
}

export const STATE_FLAG: Record<State, FlagKind> = {
	inscrito: 'neutral', elegivel: 'neutral', nao_elegivel: 'neutral', selecionado: 'ok', lista_de_espera: 'info', nao_selecionado: 'neutral',
	recusado: 'danger', confirmado: 'ok', desistiu: 'neutral', presente: 'done', ausente: 'warn', entregue: 'done', entregue_atrasado: 'warn', nao_entregue: 'warn'
};

/** What HR decides about one person. The API says which of these are possible now. */
export const BECOMES: Partial<Record<State, { text: string; what: string }>> = {
	confirmado: { text: 'Confirmou', what: 'A pessoa disse ao RH que vai.' },
	desistiu: { text: 'Desistiu', what: 'A pessoa disse ao RH que não vai. O lugar dela fica vazio.' },
	lista_de_espera: { text: 'Lista de espera', what: 'Perde o lugar, se tiver, e pode ser chamada depois.' },
	recusado: { text: 'Recusar', what: 'O RH não quer a pessoa neste evento. Ela lê “Recusado”, e não lê o motivo.' },
	inscrito: { text: 'Voltar a participar', what: 'Desfaz a recusa ou a desistência.' }
};

const ORIGIN = { pessoa: 'a própria pessoa', rh: 'RH', selecao: 'seleção' };
const BY = { pessoa: 'pela própria pessoa', rh: 'pelo RH', selecao: 'pela seleção' };
type Change = { from: State | null; to: State; origin: keyof typeof ORIGIN; by: string | null };
/** "De Selecionado para Confirmado, por rh (RH)" */
export function changeOf({ from, to, origin, by }: Change, names: Record<State, string>): string {
	const who = by === null ? BY[origin] : `por ${by} (${ORIGIN[origin]})`;
	return `${from === null ? names[to] : `De ${names[from]} para ${names[to]}`}, ${who}`;
}
