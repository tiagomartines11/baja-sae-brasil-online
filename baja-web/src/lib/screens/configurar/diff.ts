/**
 * What is another between two texts, line by line, as programmers' tools show
 * it: the lines that went, the lines that came, and a few around them.
 */
export type DiffLine =
	| { kind: 'same' | 'removed' | 'added'; text: string; line: number }
	/** Equal lines that are left out. */
	| { kind: 'gap'; count: number };

/** Equal lines shown before and after each difference. */
const AROUND = 2;
/** Comparing takes (lines before) x (lines after) steps. Beyond this, a changed stretch is shown as all removed and all added. */
const MOST_STEPS = 4_000_000;

export function diffLines(before: string, after: string): DiffLine[] {
	const old = before === '' ? [] : before.split('\n');
	const now = after === '' ? [] : after.split('\n');
	let start = 0;
	while (start < old.length && start < now.length && old[start] === now[start]) start++;
	let end = 0;
	while (end < old.length - start && end < now.length - start && old[old.length - 1 - end] === now[now.length - 1 - end]) end++;

	const all: DiffLine[] = [];
	const same = (from: number, to: number) => {
		for (let index = from; index < to; index++) all.push({ kind: 'same', text: now[index], line: index + 1 });
	};
	same(0, start);
	all.push(...changed(old.slice(start, old.length - end), now.slice(start, now.length - end), start));
	same(now.length - end, now.length);
	return withoutTheRest(all);
}

/** The part between the equal start and the equal end: the longest list of lines both have, in order, stays. */
function changed(old: string[], now: string[], offset: number): DiffLine[] {
	const removed = (index: number): DiffLine => ({ kind: 'removed', text: old[index], line: offset + index + 1 });
	const added = (index: number): DiffLine => ({ kind: 'added', text: now[index], line: offset + index + 1 });
	if (old.length * now.length > MOST_STEPS) return [...old.map((_, index) => removed(index)), ...now.map((_, index) => added(index))];

	// common[i][j]: how many lines old from i and now from j have in common.
	const width = now.length + 1;
	const common = new Uint16Array((old.length + 1) * width);
	for (let i = old.length - 1; i >= 0; i--) {
		for (let j = now.length - 1; j >= 0; j--) {
			common[i * width + j] = old[i] === now[j] ? common[(i + 1) * width + j + 1] + 1 : Math.max(common[(i + 1) * width + j], common[i * width + j + 1]);
		}
	}
	const lines: DiffLine[] = [];
	let [i, j] = [0, 0];
	while (i < old.length || j < now.length) {
		if (i < old.length && j < now.length && old[i] === now[j]) {
			lines.push({ kind: 'same', text: now[j], line: offset + j + 1 });
			i++;
			j++;
		} else if (j >= now.length || (i < old.length && common[(i + 1) * width + j] >= common[i * width + j + 1])) {
			lines.push(removed(i++));
		} else {
			lines.push(added(j++));
		}
	}
	return lines;
}

/** Leaves out equal lines far from any difference. */
function withoutTheRest(lines: DiffLine[]): DiffLine[] {
	const near = new Uint8Array(lines.length);
	lines.forEach((line, index) => {
		if (line.kind !== 'same') near.fill(1, Math.max(0, index - AROUND), index + AROUND + 1);
	});
	const shown: DiffLine[] = [];
	lines.forEach((line, index) => {
		const last = shown.at(-1);
		if (near[index]) shown.push(line);
		else if (last?.kind === 'gap') last.count++;
		else shown.push({ kind: 'gap', count: 1 });
	});
	return shown.some((line) => line.kind !== 'gap') ? shown : [];
}
