/**
 * Helpers for a table that is wider than the screen and scrolls sideways.
 */

/**
 * Browsers report scroll positions with fractions on some screens, so a
 * table scrolled "to the end" can be a fraction of a pixel short of it.
 * Anything within this many pixels of the end counts as the end.
 */
const END_TOLERANCE_PX = 1;

/**
 * Tells whether part of the table is still hidden past the right edge.
 *
 * @param scrolledBy   how far the table has been scrolled, in pixels (0 at the start)
 * @param visibleWidth how wide the window onto the table is, in pixels
 * @param fullWidth    how wide the whole table is, in pixels
 */
export function hasMoreToTheRight(scrolledBy: number, visibleWidth: number, fullWidth: number): boolean {
	const hiddenOnTheRight = fullWidth - visibleWidth - scrolledBy;
	return hiddenOnTheRight > END_TOLERANCE_PX;
}

/** The handle of the sideways bar is never drawn narrower than this, so it stays easy to grab. */
export const SMALLEST_HANDLE_PX = 48;

/** Where the handle of the sideways bar is drawn, in pixels along the bar. */
export interface HandlePlace {
	width: number;
	/** Distance from the bar's left end to the handle's left end. */
	offset: number;
}

/**
 * Works out the handle of the sideways bar: a bar as wide as the window onto
 * the table, with a handle showing which part of the table is in view.
 *
 * The handle's width is the share of the table that is visible (half the
 * table visible, handle half the bar), and it travels from the bar's left
 * end (table at its start) to the bar's right end (table at its end).
 *
 * @param scrolledBy   how far the table has been scrolled, in pixels
 * @param visibleWidth how wide the window onto the table is, in pixels
 * @param fullWidth    how wide the whole table is, in pixels
 * @param barWidth     how wide the bar is, in pixels
 */
export function handlePlace(scrolledBy: number, visibleWidth: number, fullWidth: number, barWidth: number): HandlePlace {
	const furthestScroll = fullWidth - visibleWidth;
	if (furthestScroll <= 0 || barWidth <= 0) return { width: Math.max(barWidth, 0), offset: 0 };

	const width = Math.min(barWidth, Math.max(SMALLEST_HANDLE_PX, (visibleWidth / fullWidth) * barWidth));
	const shareScrolled = Math.min(1, Math.max(0, scrolledBy / furthestScroll));
	return { width, offset: shareScrolled * (barWidth - width) };
}

/**
 * The opposite of handlePlace: how far the table must be scrolled for the
 * handle to sit at a given offset. Used while the visitor drags the handle.
 * Offsets outside the bar are brought back to its nearest end.
 */
export function scrollForHandleOffset(handleOffset: number, visibleWidth: number, fullWidth: number, barWidth: number): number {
	const furthestScroll = fullWidth - visibleWidth;
	if (furthestScroll <= 0) return 0;

	const handleTravel = barWidth - handlePlace(0, visibleWidth, fullWidth, barWidth).width;
	if (handleTravel <= 0) return 0;

	const shareScrolled = Math.min(1, Math.max(0, handleOffset / handleTravel));
	return shareScrolled * furthestScroll;
}
