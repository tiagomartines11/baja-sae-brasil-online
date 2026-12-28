/*
 * Tests for the screen where an organiser edits an event's links: what its
 * buttons do to the list (editing.ts), and how a change is told in words
 * (linkChanges.ts). Two lists of links are written here in short: a letter is a
 * link's name, and its address is made from it.
 */
import { describe, expect, it } from 'vitest';
import { change, inOrder, move, sameLinks, toSend, type EditedLink } from './editing';
import { linkChanges } from './linkChanges';
import type { StoredLink } from './linksApi';

const link = (section: StoredLink['section'], name: string, more: Partial<StoredLink> = {}): StoredLink => ({
	section,
	name,
	address: `https://example.org/${name}`,
	visible: true,
	...more
});
const edited = (...links: StoredLink[]): EditedLink[] => links.map((one, key) => ({ ...one, key }));
const names = (links: StoredLink[]) => links.map(({ name }) => name).join('');

describe('the buttons', () => {
	// Two bulletins and two maps. The keys are 0, 1, 2 and 3.
	const list = edited(link('bulletins', 'A'), link('bulletins', 'B'), link('maps', 'C'), link('maps', 'D'));

	it('move a link one place in its own section', () => {
		expect(names(move(list, 1, -1))).toBe('BACD');
		expect(names(move(list, 2, 1))).toBe('ABDC');
	});

	it('never take it out of the section', () => {
		expect(move(list, 0, -1)).toBe(list);
		expect(move(list, 1, 1)).toBe(list);
		expect(move(list, 2, -1)).toBe(list);
		expect(move(list, 9, 1)).toBe(list);
	});

	it('put a link that changes section at the end of the new one', () => {
		const moved = change(list, 2, { section: 'bulletins' });
		expect(names(moved)).toBe('ABCD');
		expect(moved.map(({ section }) => section)).toEqual(['bulletins', 'bulletins', 'bulletins', 'maps']);
	});

	it('change nothing else', () => {
		const hidden = change(list, 1, { visible: false });
		expect(hidden.map(({ visible }) => visible)).toEqual([true, false, true, true]);
		expect(names(hidden)).toBe('ABCD');
	});
});

it('what is sent has no spaces around it, and is the same after going and coming back', () => {
	const sent = toSend(edited(link('maps', ' A ', { address: ' https://example.org/a ' })));
	expect(sent).toEqual([{ section: 'maps', name: 'A', address: 'https://example.org/a', visible: true }]);
	expect(sameLinks(sent, structuredClone(sent))).toBe(true);
	expect(sameLinks(sent, [])).toBe(false);
	expect(sameLinks(sent, [{ ...sent[0], visible: false }])).toBe(false);
	expect(names(inOrder([link('other', 'Z'), link('regulation', 'A')]))).toBe('AZ');
});

describe('what changed, in words', () => {
	const before = [link('regulation', 'Regras'), link('bulletins', 'Um'), link('bulletins', 'Dois')];

	it('nothing', () => expect(linkChanges(before, structuredClone(before))).toEqual([]));

	it('one came and one went', () => {
		expect(linkChanges(before, [...before.slice(1), link('maps', 'Box', { visible: false })])).toEqual([
			'Saiu de Regulamento: “Regras”, https://example.org/Regras',
			'Entrou em Mapas: “Box”, https://example.org/Box, oculto'
		]);
	});

	it('the same link with another name, or another address, is still that link', () => {
		expect(linkChanges(before, [link('regulation', 'Regulamento', { address: before[0].address }), ...before.slice(1)])).toEqual(['Mudou o nome: “Regras” → “Regulamento”']);
		expect(linkChanges(before, [link('regulation', 'Regras', { address: 'https://example.org/v2' }), ...before.slice(1)])).toEqual([
			'Mudou o endereço de “Regras”: https://example.org/Regras → https://example.org/v2'
		]);
	});

	it('hidden, and in another section', () => {
		expect(linkChanges(before, [link('bulletins', 'Um'), link('bulletins', 'Dois', { visible: false }), link('other', 'Regras')])).toEqual([
			'“Dois” deixa de aparecer na página',
			'“Regras” foi de Regulamento para Outros'
		]);
	});

	it('only the order', () => {
		expect(linkChanges(before, [before[0], before[2], before[1]])).toEqual(['Nova ordem em Informativos: “Dois”, “Um”']);
	});

	it('two links with the same name and address are two links', () => {
		const twice = [link('maps', 'Box'), link('maps', 'Box')];
		expect(linkChanges(twice, twice.slice(0, 1))).toEqual(['Saiu de Mapas: “Box”, https://example.org/Box']);
	});
});
