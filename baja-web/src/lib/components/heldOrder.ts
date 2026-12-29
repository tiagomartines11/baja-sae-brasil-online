/**
 * Keeps rows where they are while fresh data arrives.
 *
 * Rule of this interface: nothing changes place unless the visitor asks.
 * During a live event the table is fetched again every few seconds and teams
 * overtake each other. We update the numbers inside each row at once, but keep
 * the rows in the order the visitor is looking at. The results page also offers
 * a "Reordenar" button when that order is out of date.
 */

/**
 * The order to draw rows in after fresh data arrived.
 *
 * @param shownKeys row keys in the order currently on screen
 * @param freshKeys row keys in the order the API now sends (the true ranking)
 * @returns rows still present keep their on-screen order; rows that are new go
 *          to the end, where adding them moves nothing that was already there
 */
export function keepShownOrder<Key>(shownKeys: readonly Key[], freshKeys: readonly Key[]): Key[] {
	const stillPresent = new Set(freshKeys);
	const alreadyShown = new Set(shownKeys);
	const keptRows = shownKeys.filter((key) => stillPresent.has(key));
	const newRows = freshKeys.filter((key) => !alreadyShown.has(key));
	return [...keptRows, ...newRows];
}

/** True when what is on screen is no longer the true ranking. */
export function isOrderOutOfDate(shownKeys: readonly string[], freshKeys: readonly string[]): boolean {
	if (shownKeys.length !== freshKeys.length) return true;
	return shownKeys.some((key, index) => key !== freshKeys[index]);
}
