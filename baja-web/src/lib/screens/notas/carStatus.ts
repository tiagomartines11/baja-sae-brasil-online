/** What the list of cars says about each one. */
import type { Save } from './outbox.ts';
import { isComplete, typedFields, type Form } from './scoreForm.ts';

export interface CarStatus {
	kind: 'attention' | 'waiting' | 'draft' | 'complete' | 'partial' | 'empty';
	text: string;
}

/** The most urgent thing about the car: what is only on this device comes first. */
export function carStatus(form: Form, values: Record<string, string>, pending: Save | undefined, isStuck: boolean, hasDraft: boolean): CarStatus {
	if (pending?.status === 'attention') return { kind: 'attention', text: 'precisa de você' };
	if (pending) return { kind: 'waiting', text: isStuck ? 'envio parado' : 'não enviada' };
	if (hasDraft) return { kind: 'draft', text: 'digitada, não salva' };
	if (isComplete(form, values)) return { kind: 'complete', text: 'completa' };
	return typedFields(form).some((field) => (values[field.code] ?? '') !== '') ? { kind: 'partial', text: 'falta preencher' } : { kind: 'empty', text: 'sem nota' };
}
