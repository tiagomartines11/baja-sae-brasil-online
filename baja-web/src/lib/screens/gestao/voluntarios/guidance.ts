/** The words about the WhatsApp group and the recado of each activity. */
import type { components } from '#lib/api/app-api.d.ts';

export type Guidance = components['schemas']['Guidance'];
export type GuidedActivity = Guidance['activities'][number];

/** "Grupo de WhatsApp próprio", "Grupo de WhatsApp: usa o de Segurança", "Sem grupo de WhatsApp" */
export function groupLine({ read }: GuidedActivity): string {
	if (read.whatsapp === null) return 'Sem grupo de WhatsApp';
	return read.whatsapp_from === null ? 'Grupo de WhatsApp próprio' : `Grupo de WhatsApp: usa o de ${read.whatsapp_from}`;
}

export function noteLine({ read }: GuidedActivity): string {
	if (read.note === null) return 'Sem recado';
	return read.note_from === null ? 'Recado próprio:' : `Recado: usa o de ${read.note_from}:`;
}

/** An activity of this event and one under it, for the explanation: "Segurança" and "Tenda 1". Null: none is under another. */
export function nestedPair(activities: GuidedActivity[]): { above: string; under: string } | null {
	const index = activities.findIndex(({ level }, i) => i > 0 && level > activities[i - 1].level);
	return index === -1 ? null : { above: activities[index - 1].name, under: activities[index].name };
}
