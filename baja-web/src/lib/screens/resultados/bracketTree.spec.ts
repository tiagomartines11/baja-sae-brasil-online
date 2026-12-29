/*
 * Tests for bracketTree.ts: where the tree draws each match and each line.
 *
 * Every number is in pixels, from the tree's top left corner. The usual tree
 * has 4 quarter-finals, 2 semifinals and the final, with the match for third
 * place under the final.
 */
import { describe, expect, it } from 'vitest';
import { layOutTree, MATCH_HEIGHT } from './bracketTree';

const PHONE = 326;
const COMPUTER = 1068;
const middle = ({ top }: { top: number }) => top + MATCH_HEIGHT / 2;

describe('layOutTree', () => {
	it('puts each match in the middle of the two it comes from', () => {
		// That is what makes a tree readable without following the lines.
		const [quarterFinals, semifinals, [final]] = layOutTree([4, 2, 1], true, COMPUTER).columns.map(({ matches }) => matches);
		semifinals.forEach((semifinal, i) => {
			const between = (middle(quarterFinals[2 * i]) + middle(quarterFinals[2 * i + 1])) / 2;
			expect(Math.abs(middle(semifinal) - between)).toBeLessThanOrEqual(1);
		});
		expect(Math.abs(middle(final) - (middle(semifinals[0]) + middle(semifinals[1])) / 2)).toBeLessThanOrEqual(1);
	});

	it.each([[[4, 2, 1]], [[2, 1]], [[1]]])('nothing covers anything else, with %j matches', (matchCounts) => {
		const layout = layOutTree(matchCounts, true, COMPUTER);
		for (const { matches } of layout.columns) {
			for (let i = 1; i < matches.length; i++) expect(matches[i].top).toBeGreaterThan(matches[i - 1].top + MATCH_HEIGHT);
			expect(matches.at(-1)!.top + MATCH_HEIGHT).toBeLessThanOrEqual(layout.height);
		}
		// The title of the match for third place starts under the final.
		expect(layout.thirdPlace!.titleTop).toBeGreaterThan(layout.columns.at(-1)!.matches[0].top + MATCH_HEIGHT);
		expect(layout.thirdPlace!.top + MATCH_HEIGHT).toBeLessThanOrEqual(layout.height);
	});

	it('uses the whole width on a computer', () => {
		const layout = layOutTree([4, 2, 1], true, COMPUTER);
		expect(layout.width).toBe(COMPUTER);
		const rightEnd = layout.columns[2].left + layout.columnWidth;
		expect(COMPUTER - rightEnd).toBeGreaterThanOrEqual(8);
		expect(COMPUTER - rightEnd).toBeLessThan(12);
	});

	it('is wider than a phone, to slide sideways, instead of squeezing the names', () => {
		const layout = layOutTree([4, 2, 1], true, PHONE);
		expect(layout.width).toBeGreaterThan(PHONE);
		expect(layout.columnWidth).toBeGreaterThanOrEqual(195);
	});

	it('draws one line from each match to the one its winner goes to', () => {
		const { lines, columns } = layOutTree([4, 2, 1], true, COMPUTER);
		expect(lines.map(({ columnIndex, matchIndex }) => `${columnIndex}.${matchIndex}`)).toEqual(['0.0', '0.1', '0.2', '0.3', '1.0', '1.1']);
		// Each ends exactly where the next column begins.
		for (const { path, columnIndex } of lines) expect(path.endsWith(`H${columns[columnIndex + 1].left}`)).toBe(true);
	});

	it('has no place for third without that match', () => {
		expect(layOutTree([4, 2, 1], false, COMPUTER).thirdPlace).toBeNull();
	});
});
