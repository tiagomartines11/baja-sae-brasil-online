/**
 * The form of a queue's settings: what is typed, and what is sent.
 *
 * The server checks everything (Baja\Fila\QueueSettings) and its messages go
 * beside the fields. Here is only the translation between the two shapes.
 */
import type { QueueValues } from '#lib/api/appClient.ts';

export interface SettingsForm {
	name: string;
	mode: QueueValues['mode'];
	/** As the browser's date and time field has it: "2027-03-31T08:00", or "". */
	opensAt: string;
	closesAt: string;
	allowsSwap: boolean;
	allowsMultiple: boolean;
	callsWhileWaiting: boolean;
	hasLimit: boolean;
	/** The number fields hold null when they are empty. */
	minutes: number | null;
	seconds: number | null;
}

export const MODES: { mode: QueueValues['mode']; label: string; help: string }[] = [
	{ mode: 'closed', label: 'Fechada', help: 'Ninguém tira senha. Quem já tem continua na fila e pode ser chamado.' },
	{ mode: 'open', label: 'Aberta', help: 'As equipes tiram senha agora, até alguém fechar.' },
	{ mode: 'opens_at', label: 'Abre na hora marcada', help: 'Abre sozinha, e fecha sozinha se houver uma hora para fechar.' },
	{ mode: 'closes_at', label: 'Aberta até a hora marcada', help: 'As equipes tiram senha agora, e a fila fecha sozinha.' }
];

export function formOf(values: QueueValues): SettingsForm {
	const seconds = values.wait_seconds;
	return {
		name: values.name,
		mode: values.mode,
		opensAt: values.opens_at ?? '',
		closesAt: values.closes_at ?? '',
		allowsSwap: values.allows_swap,
		allowsMultiple: values.allows_multiple,
		callsWhileWaiting: values.calls_while_waiting,
		hasLimit: seconds !== null,
		minutes: seconds === null ? 2 : Math.floor(seconds / 60),
		seconds: seconds === null ? 0 : seconds % 60
	};
}

export function valuesOf(form: SettingsForm): QueueValues {
	return {
		name: form.name.trim(),
		mode: form.mode,
		opens_at: form.opensAt === '' ? null : form.opensAt,
		closes_at: form.closesAt === '' ? null : form.closesAt,
		allows_swap: form.allowsSwap,
		allows_multiple: form.allowsMultiple,
		calls_while_waiting: form.callsWhileWaiting,
		wait_seconds: form.hasLimit ? Math.round((form.minutes ?? 0) * 60 + (form.seconds ?? 0)) : null
	};
}

/** "31/03/2027, 08:00" from the settings' own way of writing a time. */
function written(time: string | null): string {
	const [, year, month, day, clock] = time?.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2})$/) ?? [];
	return year === undefined ? 'sem hora' : `${day}/${month}/${year}, ${clock}`;
}

/** The mode in one line, for the list of queues. */
export function scheduleText({ mode, opens_at, closes_at }: QueueValues): string {
	switch (mode) {
		case 'open':
			return 'Aberta';
		case 'closed':
			return 'Fechada';
		case 'opens_at':
			return `Abre em ${written(opens_at)}${closes_at === null ? '' : ` e fecha em ${written(closes_at)}`}`;
		default:
			return `Aberta até ${written(closes_at)}`;
	}
}
