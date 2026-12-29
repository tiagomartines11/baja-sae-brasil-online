import type { NotificationSent as SentMessage } from '#lib/api/appClient.ts';

const ZONE = 'America/Sao_Paulo';
const WHEN = new Intl.DateTimeFormat('pt-BR', { timeZone: ZONE, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });

export const whenText = (atMs: number): string => WHEN.format(atMs).replace(',', '');

export const devicesText = (count: number): string => (count === 1 ? '1 aparelho' : `${count.toLocaleString('pt-BR')} aparelhos`);

export const KIND_NAMES: Record<SentMessage['kind'], string> = { queue: 'Fila', score: 'Pontuação', general: 'Geral', test: 'Teste' };

export function audienceText(teams: number[] | null): string {
	if (teams === null) return 'Quem segue o evento';
	return teams.length === 1 ? `Quem segue a equipe ${teams[0]}` : `Quem segue as equipes ${teams.join(', ')}`;
}

/** What became of a message, in a few words. The details are shown when its line is opened. */
export function resultText(message: SentMessage): string {
	if (message.state === 'cancelled') return 'Cancelada antes de sair';
	if (message.state === 'waiting') return 'Na fila, ainda não saiu';
	if (message.devices === 0) return message.state === 'sending' ? 'Saindo' : 'Ninguém seguia';
	const done = message.captured_mode && message.delivered === 0 ? `Capturada, não enviada: ${devicesText(message.captured)}` : `Entregue a ${message.delivered} de ${devicesText(message.devices)}`;
	return message.state === 'sending' ? `Saindo. ${done}` : done;
}

/** Each number of a message with what it means. Zeros are left out, except the total. */
export function resultDetails(message: SentMessage): { text: string; count: number }[] {
	return [
		{ text: 'Aparelhos que deviam receber', count: message.devices },
		{ text: 'Entregues ao serviço de notificações do navegador', count: message.delivered },
		{ text: 'Capturadas: seriam enviadas em produção', count: message.captured },
		{ text: 'De outro ambiente: não recebem daqui', count: message.other_keys },
		{ text: 'Tinham desligado as notificações: apagados da lista', count: message.removed },
		{ text: 'Não entregues depois de algumas tentativas', count: message.failed },
		{ text: 'Descartadas porque ficaram velhas antes de sair', count: message.dropped }
	].filter(({ count }, index) => index === 0 || count > 0);
}
