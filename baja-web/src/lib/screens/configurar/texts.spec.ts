import { describe, expect, it } from 'vitest';
import type { ConfigAnswer, Problem } from './configApi.ts';
import { screenOf, sourceOf } from './configApi.ts';
import { backupName, inOrder, problemsSummary, savedText, when } from './texts.ts';

const problem = (changes: Partial<Problem>): Problem => ({ severity: 'error', code: 'x', where: '', message: 'm', line: 1, paths: [], blocks: true, is_new: true, ...changes });
const answer = (changes: Partial<ConfigAnswer>): ConfigAnswer => ({ result: 'saved', problems: [], changes: null, preview: null, conflict: null, page: null, recalculated: true, ...changes });

describe('what the editor says', () => {
	it('writes a time the way people do, without moving it to another time zone', () => {
		expect(when('2026-03-08 23:59:11')).toBe('08/03/2026 23:59');
	});

	it('puts what stops the save first, and then goes down the text', () => {
		const warning = problem({ severity: 'warning', blocks: false, line: 2 });
		const old = problem({ blocks: false, is_new: false, line: 1 });
		const [late, early] = [problem({ line: 9 }), problem({ line: 3 })];
		expect(inOrder([warning, old, late, early])).toEqual([early, late, old, warning]);
		expect(problemsSummary([warning, old, late, early])).toBe('2 erros, 1 erro antigo, 1 aviso');
		expect(problemsSummary([])).toBe('Nenhum problema');
	});

	it('does not say the points are ready when they are not', () => {
		expect(savedText(answer({}), 'prova', '10:32')).toContain('já recalculados');
		expect(savedText(answer({ recalculated: false }), 'prova', '10:32')).toContain('ainda estão sendo recalculados');
		expect(savedText(answer({}), 'menu', '10:32')).toBe('Salvo às 10:32.');
		expect(savedText(answer({ result: 'unchanged' }), 'prova', '10:32')).toContain('Já estava salvo');
	});

	it('names the automatic backups', () => {
		expect([backupName('-1'), backupName('-3'), backupName('antes')]).toEqual(['última versão antes desta', '3 versões atrás', 'antes']);
	});
});

describe('the address', () => {
	it('says which screen it is', () => {
		const of = (query: string) => screenOf(new URLSearchParams(query));
		expect(of('evt=26BR')).toEqual({ name: 'list' });
		expect(of('evt=26BR&tipo=prova&id=AVF')).toEqual({ name: 'edit', kind: 'prova', id: 'AVF' });
		expect(of('evt=26BR&tipo=menu')).toEqual({ name: 'edit', kind: 'menu', id: '' });
		expect(of('evt=26BR&tipo=resultado&novo=1&de=26BR_GER')).toEqual({ name: 'new', kind: 'resultado', from: '26BR_GER' });
		expect(of('evt=26BR&tipo=outro')).toEqual({ name: 'unknown' });
		expect(of('evt=26BR&tipo=prova')).toEqual({ name: 'unknown' });
	});

	it('names what is copied as the API knows it', () => {
		expect(sourceOf('26BR_AVF', 'prova')).toEqual({ event: '26BR', id: 'AVF' });
		expect(sourceOf('26BR_GER', 'resultado')).toEqual({ event: '26BR', id: '26BR_GER' });
		expect(sourceOf('x', 'prova')).toBeNull();
	});
});
