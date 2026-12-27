/** The square somebody chooses never leaves the picture, and always has enough pixels. */
import { describe, expect, it } from 'vitest';
import { closest, dragged, inside, sentSide, sideOf, startAt } from './crop.ts';

const TALL = { width: 3000, height: 4000 };
const WIDE = { width: 4000, height: 3000 };

const corners = (size: typeof TALL, crop: ReturnType<typeof startAt>) => {
	const half = sideOf(size, crop) / 2;
	return [crop.x - half, crop.y - half, crop.x + half, crop.y + half];
};

describe('the square', () => {
	it('starts as big as fits, and a little above the middle of a tall picture', () => {
		expect(corners(TALL, startAt(TALL))).toEqual([0, 100, 3000, 3100]);
		expect(corners(WIDE, startAt(WIDE))).toEqual([500, 0, 3500, 3000]);
	});

	it('goes the other way when the picture is dragged, and stops at its edge', () => {
		const start = startAt(TALL);
		// The finger goes up by a tenth of the square: more of what is below shows.
		expect(corners(TALL, dragged(TALL, start, 0, -0.1))).toEqual([0, 400, 3000, 3400]);
		expect(corners(TALL, dragged(TALL, start, 3, -3))).toEqual([0, 1000, 3000, 4000]);
	});

	// Near the edge and close, then far again: the square would hang over the edge.
	it('is brought back inside when somebody moves away again', () => {
		const near = dragged(TALL, inside(TALL, { ...startAt(TALL), zoom: 3 }), 9, 9);
		expect(corners(TALL, near)).toEqual([0, 0, 1000, 1000]);
		expect(corners(TALL, inside(TALL, { ...near, zoom: 1 }))).toEqual([0, 0, 3000, 3000]);
	});
});

describe('how many pixels', () => {
	it.each([
		['a photo of a phone', TALL, 5, 1200, 600],
		['a small one', { width: 512, height: 600 }, 2, 512, 256],
		// The server refuses less than 256, so there is no way to get closer.
		['the smallest one', { width: 256, height: 900 }, 1, 256, 256]
	])('%s', (_, size, most, far, near) => {
		expect(closest(size)).toBe(most);
		expect(sentSide(size, startAt(size))).toBe(far);
		expect(sentSide(size, inside(size, { ...startAt(size), zoom: 99 }))).toBe(near);
	});
});
