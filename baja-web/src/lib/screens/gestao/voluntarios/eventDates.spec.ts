import { describe, expect, it } from 'vitest';
import { EventDatesEditor, type EventDates } from './eventDates.svelte.ts';

/* "Nacional 2027": one sign-up, in January, and the competition in March. */
const NOW: EventDates = {
	id: 1, name: 'Nacional 2027', may_rename: true,
	campaigns: [{
		id: 1, name: 'Nacional 2027', state: 'aberta', may_change: true, opens_at: '2027-01-07T09:00', closes_at: null,
		rounds: [{ id: 11, name: 'Competição', kind: 'presenca', from: '2027-03-18', to: '2027-03-21', items: [{ id: 110, name: 'Confirmar presença', kind: 'confirmacao', deadline: '2027-02-10T18:00' }, { id: 111, name: 'Hotel', kind: 'equipe', deadline: null }] }]
	}]
};
const page = () => new EventDatesEditor(NOW);

describe('the page "Datas e nomes"', () => {
	it('sends only what is different', () => {
		const editor = page();
		expect([editor.isDirty, editor.change]).toEqual([false, {}]);
		editor.set('to:11', '2027-03-22');
		editor.set('deadline:111', '2027-02-20T23:59');
		expect(editor.change).toEqual({ rounds: [{ id: 11, name: 'Competição', from: '2027-03-18', to: '2027-03-22' }], items: [{ id: 111, deadline: '2027-02-20T23:59' }] });
	});
	// Typed and put back: there is nothing to save, and nothing to ask when leaving.
	it('knows when everything is as it was', () => {
		const editor = page();
		editor.set('name:0', 'Outro');
		editor.set('name:0', 'Nacional 2027');
		editor.set('closes:1', '');
		expect([editor.isDirty, editor.problem]).toEqual([false, 'Nada mudou ainda.']);
	});
	it('takes a deadline away', () => {
		const editor = page();
		editor.set('deadline:110', '');
		expect(editor.change).toEqual({ items: [{ id: 110, deadline: null }] });
	});
	it('says what to correct before asking the server', () => {
		const wrong = (field: Parameters<EventDatesEditor['set']>[0], typed: string) => {
			const editor = page();
			editor.set(field, typed);
			return editor.problem;
		};
		expect(wrong('name:0', '  ')).toBe('Escreva o nome do evento.');
		expect(wrong('closes:1', '2027-01-01T00:00')).toBe('As inscrições fecham antes de abrir.');
		expect(wrong('to:11', '2027-03-01')).toBe('Competição: o último dia é antes do primeiro.');
		expect(wrong('from:11', '')).toBe('Competição: escolha o primeiro e o último dia.');
	});
});
