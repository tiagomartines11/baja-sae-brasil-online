/**
 * Where the tree draws its matches and lines, in pixels.
 *
 * Each round is a column. The matches of a round share the height equally,
 * each in the middle of its share, so that a match is centred between the two
 * it comes from. A line leaves a match at its middle, turns half way to the
 * next column and enters the next match at its middle. The match for third
 * place is at the foot of the final's column.
 *
 * Adapted from BajaOvrLay's treeLayout.ts, which does the same for the stream:
 * https://github.com/jbresolin/bajaovrlay, packages/graphics/bracket/src
 *
 * Only the number of matches and the width of the window count here, never who
 * won: a result that arrives cannot move anything.
 */

/** The two cars of a match, 30px each, and the line between them. */
export const MATCH_HEIGHT = 61;
/** From one match of the first round to the next. */
const SHARE_HEIGHT = 76;
/** Above the matches: the name of the round. */
const TITLE_ROOM = 34;
const TITLE_HEIGHT = 25;
const PADDING = 8;
/** Under this a team and its school no longer fit beside the result: the tree slides sideways instead. */
const LEAST_COLUMN_WIDTH = 195;
const LEAST_GAP = 25;
/** The gap when there is room to spare. */
const WIDE_GAP = 44;

export interface PlacedMatch {
	left: number;
	top: number;
}

export interface TreeLayout {
	width: number;
	height: number;
	columnWidth: number;
	/** One per round: where its title and its matches are. */
	columns: { left: number; matches: PlacedMatch[] }[];
	/** The match for third place and its title; null without one. */
	thirdPlace: (PlacedMatch & { titleTop: number }) | null;
	/** From match `matchIndex` of column `columnIndex` to the next column, as an SVG path. */
	lines: { columnIndex: number; matchIndex: number; path: string }[];
}

/**
 * @param matchCounts the matches of each round: [4, 2, 1] from the quarter-finals
 * @param availableWidth the room on the page; the tree is wider when it does not fit
 */
export function layOutTree(matchCounts: number[], hasThirdPlace: boolean, availableWidth: number): TreeLayout {
	const count = matchCounts.length;
	const widthFor = (column: number, gap: number) => 2 * PADDING + count * column + (count - 1) * gap;
	const width = Math.max(availableWidth, widthFor(LEAST_COLUMN_WIDTH, LEAST_GAP));
	const gap = width >= widthFor(LEAST_COLUMN_WIDTH, WIDE_GAP) ? WIDE_GAP : LEAST_GAP;
	const columnWidth = Math.floor((width - 2 * PADDING - (count - 1) * gap) / count);

	// The final is in the middle of the height; under it there must be room
	// for the match for third place and its title.
	const roomForThirdPlace = 2 * (MATCH_HEIGHT / 2 + PADDING + TITLE_HEIGHT + MATCH_HEIGHT);
	const matchesHeight = Math.max((matchCounts[0] ?? 0) * SHARE_HEIGHT, hasThirdPlace ? roomForThirdPlace : 0);
	const height = Math.ceil(TITLE_ROOM + matchesHeight + PADDING);

	const columns = matchCounts.map((matchCount, columnIndex) => {
		const left = PADDING + columnIndex * (columnWidth + gap);
		const share = matchesHeight / matchCount;
		const matches = Array.from({ length: matchCount }, (_, index) => ({
			left,
			top: Math.round(TITLE_ROOM + (index + 0.5) * share - MATCH_HEIGHT / 2)
		}));
		return { left, matches };
	});

	const middle = (match: PlacedMatch) => match.top + Math.round(MATCH_HEIGHT / 2);
	const lines = columns.slice(0, -1).flatMap((column, columnIndex) =>
		column.matches.map((match, matchIndex) => {
			const next = columns[columnIndex + 1].matches[Math.floor(matchIndex / 2)];
			const start = match.left + columnWidth;
			return { columnIndex, matchIndex, path: `M${start} ${middle(match)}H${start + Math.floor(gap / 2)}V${middle(next)}H${next.left}` };
		})
	);

	const thirdPlaceTop = height - PADDING - MATCH_HEIGHT;
	const lastColumn = columns.at(-1);
	return {
		width,
		height,
		columnWidth,
		columns,
		lines,
		thirdPlace: hasThirdPlace && lastColumn ? { left: lastColumn.left, top: thirdPlaceTop, titleTop: thirdPlaceTop - TITLE_HEIGHT } : null
	};
}
