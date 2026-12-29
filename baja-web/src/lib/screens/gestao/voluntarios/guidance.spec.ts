/* Tests for guidance.ts: whose WhatsApp group and whose recado each activity uses, in words. */
import { describe, expect, it } from 'vitest';
import { groupLine, nestedPair, noteLine, type GuidedActivity } from './guidance';

const activity = (name: string, level: number, read: Partial<GuidedActivity['read']> = {}): GuidedActivity => ({
	id: 1, name, level, whatsapp: null, note: null, read: { whatsapp: null, note: null, whatsapp_from: null, note_from: null, ...read }
});

describe('what each activity uses', () => {
	it('says the name of the activity it comes from', () => {
		// Before, it said "vem da atividade acima", and nobody knew which.
		const tent = activity('Tenda 1', 1, { whatsapp: 'https://…', whatsapp_from: 'Segurança', note: 'Traga boné', note_from: 'Segurança' });
		expect(groupLine(tent)).toBe('Grupo de WhatsApp: usa o de Segurança');
		expect(noteLine(tent)).toBe('Recado: usa o de Segurança:');
	});

	it('says that it is its own, or that there is none', () => {
		expect(groupLine(activity('Segurança', 0, { whatsapp: 'https://…' }))).toBe('Grupo de WhatsApp próprio');
		expect([groupLine(activity('Final', 0)), noteLine(activity('Final', 0))]).toEqual(['Sem grupo de WhatsApp', 'Sem recado']);
	});
});

describe('the example in the explanation', () => {
	it('uses two activities of this event, one inside the other', () => {
		expect(nestedPair([activity('Final', 0), activity('Segurança', 0), activity('Tenda 1', 1)])).toEqual({ above: 'Segurança', under: 'Tenda 1' });
	});

	it('is left out when no activity is inside another', () => {
		expect(nestedPair([activity('Final', 0), activity('Segurança', 0)])).toBeNull();
		// Somebody who leads only Tenda 1 does not see what is above it.
		expect(nestedPair([activity('Tenda 1', 1)])).toBeNull();
	});
});
