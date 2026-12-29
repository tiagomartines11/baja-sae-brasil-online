/** The words of the queue's screens. Times are always those of São Paulo, where the server is. */
import type { QueueChange, QueueStatus } from '#lib/api/appClient.ts';
import type { Queue } from '#lib/api/types.ts';

const ZONE = 'America/Sao_Paulo';
const TIME = new Intl.DateTimeFormat('pt-BR', { timeZone: ZONE, hour: '2-digit', minute: '2-digit' });
const TIME_WITH_SECONDS = new Intl.DateTimeFormat('pt-BR', { timeZone: ZONE, hour: '2-digit', minute: '2-digit', second: '2-digit' });
const DAY = new Intl.DateTimeFormat('pt-BR', { timeZone: ZONE, day: '2-digit', month: '2-digit' });

export const clockTime = (ms: number) => TIME.format(ms);
export const clockTimeWithSeconds = (ms: number) => TIME_WITH_SECONDS.format(ms);

export const STATUS_NAMES: Record<QueueStatus, string> = {
	waiting: 'Na fila',
	at_door: 'Na porta',
	attended: 'Atendida',
	absent: 'Ausente',
	gave_up: 'Desistiu',
	cancelled: 'Cancelada'
};

/** "8:00" today, "31/03, 08:00" on another day. */
function when(ms: number, nowMs: number): string {
	return DAY.format(ms) === DAY.format(nowMs) ? clockTime(ms) : `${DAY.format(ms)}, ${clockTime(ms)}`;
}

/** Whether numbers are being given, and until or from when. */
export function openingText(queue: Queue, nowMs: number): string {
	if (queue.event.finished) return 'Evento encerrado';
	if (queue.open) return queue.closes_at_ms === null ? 'Fila aberta' : `Fila aberta até ${when(queue.closes_at_ms, nowMs)}`;
	return queue.opens_at_ms === null ? 'Fila fechada' : `Fila fechada. Abre: ${when(queue.opens_at_ms, nowMs)}`;
}

export interface TimeLeft {
	text: string;
	isOver: boolean;
}

/** The time a called car still has, as "1:05", or how long ago it ended. */
export function timeLeft(untilMs: number, nowMs: number): TimeLeft {
	const isOver = nowMs >= untilMs;
	// Rounded so that "0:00" only appears when the time is over.
	const seconds = isOver ? Math.floor((nowMs - untilMs) / 1000) : Math.ceil((untilMs - nowMs) / 1000);
	const hours = Math.floor(seconds / 3600);
	const minutes = Math.floor(seconds / 60) % 60;
	const two = (value: number) => String(value).padStart(2, '0');
	const text = hours > 0 ? `${hours}:${two(minutes)}:${two(seconds % 60)}` : `${minutes}:${two(seconds % 60)}`;
	return { text, isOver };
}

export const cars = (count: number) => (count === 1 ? '1 carro' : `${count} carros`);

/** What a person did with a number, to be read after their name: "Ana chamou a senha 12 para a porta". */
function deed(change: QueueChange): string {
	const number = `senha ${change.number}`;
	switch (change.action) {
		case 'taken':
			return `tirou a ${number}`;
		case 'gave_up':
			return `desistiu da ${number}`;
		case 'swapped':
			return `trocou a ${number} pela ${change.new_number}`;
		case 'undone':
			return `desfez: a ${number} voltou para "${change.to === null ? '?' : STATUS_NAMES[change.to]}"`;
		case 'status':
			switch (change.to) {
				case 'at_door':
					return `pôs a ${number} em espera na porta`;
				case 'attended':
					return `atendeu a ${number}`;
				case 'absent':
					return `marcou a ${number} como ausente`;
				case 'gave_up':
					return `marcou que a ${number} desistiu`;
				case 'cancelled':
					return `cancelou a ${number}`;
				default:
					return `devolveu a ${number} à fila`;
			}
		case 'created':
			return 'criou a fila';
		case 'configured':
			return 'mudou a configuração da fila';
		case 'access':
			return 'mudou o acesso de uma equipe';
		default:
			return 'mudou a fila';
	}
}

/** @param me the person reading, who is called "Você" */
export function historySentence(change: QueueChange, me: string | null): string {
	const who = change.who === null ? 'Alguém' : change.who === me ? 'Você' : change.who;
	const car = change.car === null ? '' : ` (carro ${change.car})`;
	return `${who} ${deed(change)}${car}`;
}
