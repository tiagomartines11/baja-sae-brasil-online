/*
 * The comparison of two texts. "-" is a line that went, "+" one that came,
 * "…3" three equal lines left out.
 */
import { describe, expect, it } from 'vitest';
import { diffLines } from './diff.ts';

const show = (before: string, after: string) =>
	diffLines(before, after).map((line) => (line.kind === 'gap' ? `…${line.count}` : { same: ' ', removed: '-', added: '+' }[line.kind] + line.text));
const numbered = (count: number) => Array.from({ length: count }, (_, index) => `line ${index + 1}`);

describe('diffLines', () => {
	it('gives nothing for equal texts', () => {
		expect(show('a\nb', 'a\nb')).toEqual([]);
		expect(show('', '')).toEqual([]);
	});

	it('shows a changed line as one that went and one that came', () => {
		expect(show('a\nb\nc', 'a\nB\nc')).toEqual([' a', '-b', '+B', ' c']);
	});

	it('leaves out what is far from the change', () => {
		const lines = numbered(20);
		const after = lines.with(9, 'other');
		expect(show(lines.join('\n'), after.join('\n'))).toEqual(['…7', ' line 8', ' line 9', '-line 10', '+other', ' line 11', ' line 12', '…8']);
	});

	it('finds two changes with equal lines between them', () => {
		expect(show('a\nb\nc\nd', 'x\nb\nc\ny')).toEqual(['-a', '+x', ' b', ' c', '-d', '+y']);
	});

	it('starts and ends with nothing', () => {
		expect(show('', 'a')).toEqual(['+a']);
		expect(show('a', '')).toEqual(['-a']);
	});

	it('numbers the lines as each text has them', () => {
		expect(diffLines('a\nb\nc', 'a\nc').filter((line) => line.kind !== 'gap').map((line) => [line.kind, line.line])).toEqual([['same', 1], ['removed', 2], ['same', 2]]);
	});

	it('still answers when everything in a very long text changed', () => {
		const before = numbered(3000).map((line) => `old ${line}`).join('\n');
		expect(diffLines(before, numbered(3000).join('\n'))).toHaveLength(6000);
	});
});
