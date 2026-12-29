import { describe, expect, it } from 'vitest';
import { NO_RULES, publicTexts, RulesEditor, type Rules } from './rulesEditor.svelte.ts';

const RULES: Rules = {
	...NO_RULES,
	eligibility: [{ kind: 'formado_ha', years: 2, public_text: 'Quem se formou há menos de 2 anos não avalia relatórios.' }],
	priorities: [{ name: 'Comitê', formula: '$comite_nacional' }, { name: 'Local', formula: '$credencial_local' }, { name: 'Já veio', formula: '$eventos >= 1' }]
};
const names = (editor: RulesEditor) => editor.priorities.map(({ name }) => name);

describe('writing the rules', () => {
	// "Guardar" and the question before leaving depend on this. The keys of the blocks are ours, and not a change.
	it('knows whether there is something to save', () => {
		const editor = new RulesEditor(RULES, true);
		expect(editor.isDirty).toBe(false);
		expect(editor.rules()).toEqual(RULES);
		editor.priorities[0].name = 'Comitê nacional';
		expect(editor.isDirty).toBe(true);
		editor.priorities[0].name = 'Comitê';
		expect(editor.isDirty).toBe(false);
	});
	// Begun from version 2, version 3 is not on the server, although not a letter was typed yet.
	it('a version just begun is not saved, and nothing of it would be lost', () => {
		const editor = new RulesEditor(RULES, false);
		expect([editor.isDirty, editor.isTyped]).toEqual([true, false]);
		editor.newcomers_percent = 10;
		expect(editor.isTyped).toBe(true);
	});
	// On a slow connection HR goes on writing while the answer is on its way.
	it('what was typed during a save is still to save', () => {
		const editor = new RulesEditor(RULES, false);
		const sent = editor.rules();
		editor.newcomers_percent = 10;
		editor.saved(sent);
		expect(editor.isDirty).toBe(true);
		editor.newcomers_percent = 0;
		expect(editor.isDirty).toBe(false);
	});

	it('puts blocks in order, and stops at both ends', () => {
		const editor = new RulesEditor(RULES, true);
		editor.move('priorities', editor.priorities[2].key, -1);
		expect(names(editor)).toEqual(['Comitê', 'Já veio', 'Local']);
		editor.move('priorities', editor.priorities[0].key, -1);
		editor.move('priorities', editor.priorities[2].key, 1);
		expect(names(editor)).toEqual(['Comitê', 'Já veio', 'Local']);
	});

	// The server refuses the second priority. HR then moves it up: the message is about that block, wherever it goes.
	it('a message stays with its block', () => {
		const editor = new RulesEditor(RULES, true);
		const local = editor.priorities[1].key;
		expect(editor.refuse({ 'priorities.2': 'Não conheço o fato.', 'settings.least_days': 'De 1 a 4.' })).toBe(local);
		editor.move('priorities', local, -1);
		expect(editor.errors[editor.priorities[0].key]).toBe('Não conheço o fato.');
		expect(editor.errors['settings.least_days']).toBe('De 1 a 4.');
	});

	// Without a text a rule keeps nobody out, so spaces must not pass for one.
	it('a text of only spaces is no text', () => {
		const editor = new RulesEditor(RULES, true);
		editor.eligibility[0].public_text = '   ';
		expect(editor.rules().eligibility[0].public_text).toBeNull();
		expect(publicTexts(editor.rules())).toEqual([]);
	});

	it('adds and takes away', () => {
		const editor = new RulesEditor(NO_RULES, true);
		editor.add('tie_breakers', 'pedido_do_chefe');
		const formula = editor.add('tie_breakers', 'formula');
		expect(editor.rules().tie_breakers).toEqual([{ kind: 'pedido_do_chefe', limit: 5 }, { kind: 'formula', name: '', formula: '' }]);
		editor.remove('tie_breakers', formula);
		expect(editor.rules().tie_breakers).toHaveLength(1);
	});
	// Two editors begun from the same answer must not write into it, or into each other.
	it('leaves what it was given alone', () => {
		new RulesEditor(RULES, false).settings.scarce_days.push('2099-03-18');
		expect(RULES.settings.scarce_days).toEqual([]);
	});
});
