/**
 * Scrolls a list just enough for one of its items to be visible.
 * Only the list itself is scrolled, never the page around it (which is what
 * the browser's own scrollIntoView could also do).
 */
export function revealInside(scrollingList: HTMLElement, item: HTMLElement): void {
	const list = scrollingList.getBoundingClientRect();
	const itemBox = item.getBoundingClientRect();
	if (itemBox.top < list.top) scrollingList.scrollTop -= list.top - itemBox.top;
	else if (itemBox.bottom > list.bottom) scrollingList.scrollTop += itemBox.bottom - list.bottom;
}
