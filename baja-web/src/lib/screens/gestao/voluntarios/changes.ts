/** The list of changes of an allocation (BAJAAPP-174), in words. */
import type { components } from '#lib/api/app-api.d.ts';
import { hoursOf } from './allocation.ts';
import { PagedList } from './pagedList.svelte.ts';

export type ChangeMade = components['schemas']['AllocationChangeMade'];
export type ChangesEmail = components['schemas']['ChangesEmail'];
type Place = ChangeMade['from'];

/** The columns, by the name the server sorts them by. */
export const COLUMNS = [
	{ code: 'when', label: 'Quando' },
	{ code: 'who', label: 'Quem mudou' },
	{ code: 'person', label: 'Pessoa' },
	{ code: 'day', label: 'Dia' },
	{ code: 'from', label: 'De' },
	{ code: 'to', label: 'Para' }
];
export const MADE_BY: Record<ChangeMade['made_by'], string> = { hr: 'RH', leader: 'Quem lidera', waitlist: 'RH, da lista de espera', person: 'A própria pessoa' };

/** "leo (quem lidera)". Without a name when the person did it, or the account is gone. */
export const whoLine = ({ by, made_by }: Pick<ChangeMade, 'by' | 'made_by'>) => (by === null ? MADE_BY[made_by] : `${by} (${made_by === 'leader' ? 'quem lidera' : MADE_BY[made_by]})`);

/** The two places. The hours are there only when they are what changed, or nobody would see a difference. */
export function placesOf({ from, to, left_event }: Pick<ChangeMade, 'from' | 'to' | 'left_event'>): { from: string; to: string } {
	const isSameName = from !== null && to !== null && from.name === to.name;
	const text = (place: Place, without: string) => (place === null ? without : [place.name, isSameName ? hoursOf(place) : ''].filter((part) => part !== '').join(', '));
	return { from: text(from, 'Nenhuma atividade'), to: text(to, left_event ? 'Saiu do evento' : 'Nenhuma atividade') };
}

/** Does this person get the e-mail about changes? Where, or why not and what to do. */
export function emailLine({ is_on, address, why_not, event }: ChangesEmail): string {
	if (why_not === 'no_role') return 'Quando outra pessoa muda a alocação, o site avisa por e-mail. Você não recebe: ele vai só para quem tem o papel “RH de voluntários” e para quem lidera uma atividade.';
	if (why_not === 'no_record') return 'Quando outra pessoa muda a alocação, o site avisa por e-mail. Você não recebe porque não tem um cadastro de voluntário ligado à sua conta, e é dele que vem o endereço. Para receber, crie o seu cadastro. Não precisa se inscrever em nenhum evento.';
	if (why_not === 'no_address') return 'Quando outra pessoa muda a alocação, o site avisa por e-mail. Você não recebe porque o seu cadastro está sem e-mail. Para receber, escreva um no seu perfil.';
	if (why_not === 'no_text') return 'O site ainda não avisa por e-mail quando outra pessoa muda a alocação. Falta o RH escrever o texto, em “Evento”: “Mudanças na alocação”.';
	return is_on ? `Quando outra pessoa muda a alocação, um e-mail com o número de mudanças vai para ${address}, no máximo um a cada 30 minutos.` : `Você desligou o e-mail sobre mudanças de ${event}.`;
}

export const changesOf = (address: string, round: number) => new PagedList<ChangeMade, { made_by: string }>(address, { made_by: '' }, { round });
