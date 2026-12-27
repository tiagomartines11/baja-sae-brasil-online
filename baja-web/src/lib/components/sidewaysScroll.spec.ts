// Tests for sidewaysScroll.ts.
//
// How to read a test file, if you have never seen one:
//  - "describe" names the thing being tested and groups its tests.
//  - "it" is one test: a sentence saying what should happen, then the code that checks it.
//  - "expect(a).toBe(b)" fails the test when a is not equal to b.
// Run them all with:  npm test

import { describe, expect, it } from 'vitest';
import { handlePlace, hasMoreToTheRight, scrollForHandleOffset, SMALLEST_HANDLE_PX } from './sidewaysScroll.ts';

describe('hasMoreToTheRight', () => {
	// Picture a table 900 pixels wide seen through a phone screen 400 pixels wide.

	it('is true at the start, when most of the table is still hidden', () => {
		// Not scrolled at all: pixels 400 to 900 are out of sight.
		expect(hasMoreToTheRight(0, 400, 900)).toBe(true);
	});

	it('is true halfway through', () => {
		// Scrolled by 200: the screen shows pixels 200 to 600, so 600 to 900 are hidden.
		expect(hasMoreToTheRight(200, 400, 900)).toBe(true);
	});

	it('is false once the visitor has scrolled to the end', () => {
		// Scrolled by 500: the screen shows pixels 500 to 900, which is the end.
		expect(hasMoreToTheRight(500, 400, 900)).toBe(false);
	});

	it('treats a fraction of a pixel short of the end as the end', () => {
		// Some phones report 499.6 instead of 500 at the end. Without the
		// tolerance the "there is more" mark would never go away there.
		expect(hasMoreToTheRight(499.6, 400, 900)).toBe(false);
	});

	it('is false when the whole table fits on the screen', () => {
		// A 300-pixel table on a 400-pixel screen: nothing is hidden.
		expect(hasMoreToTheRight(0, 400, 300)).toBe(false);
	});
});

describe('handlePlace', () => {
	// The sideways bar is a strip under the table with a handle in it. The
	// handle shows which part of the table is on screen, like the handle of
	// any scrollbar. These tests use a table 1000 pixels wide, seen through a
	// space 500 pixels wide, with a bar that is also 500 pixels wide.

	it('makes the handle as wide as the share of the table that is visible', () => {
		// Half the table is visible (500 of 1000), so the handle is half the bar: 250.
		expect(handlePlace(0, 500, 1000, 500).width).toBe(250);
	});

	it('puts the handle at the left end when the table is at its start', () => {
		expect(handlePlace(0, 500, 1000, 500).offset).toBe(0);
	});

	it('puts the handle at the right end when the table is at its end', () => {
		// The table can be scrolled by 500 at most (1000 - 500). At that point
		// the 250-wide handle must touch the bar's right end: 500 - 250 = 250.
		expect(handlePlace(500, 500, 1000, 500).offset).toBe(250);
	});

	it('puts the handle in the middle when the table is scrolled halfway', () => {
		// Halfway is 250 of 500, so the handle is at half of its 250 of travel: 125.
		expect(handlePlace(250, 500, 1000, 500).offset).toBe(125);
	});

	it('never makes the handle too small to grab', () => {
		// A huge table: only 1% is visible, which would give a 5-pixel handle.
		const place = handlePlace(0, 500, 50000, 500);
		expect(place.width).toBe(SMALLEST_HANDLE_PX);
	});

	it('fills the bar when the whole table already fits', () => {
		// Nothing to scroll: the handle is the whole bar and sits at the start.
		expect(handlePlace(0, 500, 400, 500)).toEqual({ width: 500, offset: 0 });
	});

	it('keeps the handle inside the bar if the browser reports a position past the end', () => {
		// Phones and trackpads can briefly "bounce" past the end (here 520 of 500).
		expect(handlePlace(520, 500, 1000, 500).offset).toBe(250);
		// ...or before the start (a negative position).
		expect(handlePlace(-20, 500, 1000, 500).offset).toBe(0);
	});
});

describe('scrollForHandleOffset', () => {
	// Dragging the handle is handlePlace backwards: from where the handle is,
	// work out how far the table must be scrolled. Same table and bar as above.

	it('scrolls the table to its start when the handle is at the left end', () => {
		expect(scrollForHandleOffset(0, 500, 1000, 500)).toBe(0);
	});

	it('scrolls the table to its end when the handle is at the right end', () => {
		expect(scrollForHandleOffset(250, 500, 1000, 500)).toBe(500);
	});

	it('scrolls the table halfway when the handle is halfway', () => {
		expect(scrollForHandleOffset(125, 500, 1000, 500)).toBe(250);
	});

	it('stops at the ends when the handle is dragged past them', () => {
		// The pointer can leave the bar while dragging; the table must not go further than its ends.
		expect(scrollForHandleOffset(-80, 500, 1000, 500)).toBe(0);
		expect(scrollForHandleOffset(900, 500, 1000, 500)).toBe(500);
	});

	it('undoes handlePlace: placing the handle and reading it back gives the same scroll', () => {
		// Scroll by 180, find where the handle goes, then ask what scroll that handle means.
		const place = handlePlace(180, 500, 1000, 500);
		expect(scrollForHandleOffset(place.offset, 500, 1000, 500)).toBeCloseTo(180);
	});

	it('is 0 when the whole table fits, as there is nowhere to scroll', () => {
		expect(scrollForHandleOffset(100, 500, 400, 500)).toBe(0);
	});
});
