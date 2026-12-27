/**
 * Turns raw API values into the text the page shows.
 *
 * The page never inserts HTML that came from the API. It reads the "raw"
 * values and formats them here, so nothing typed into a team name or a score
 * can run as code in a visitor's browser.
 */
import type { RawCellValue } from '#lib/api/types.ts';

const numberFormat = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 });

/** Shown where a cell has no value. */
export const EMPTY_CELL = '–';

/**
 * Text for one table cell.
 * Numbers get a decimal comma and at most two decimals (252.39999999999998 → "252,4").
 * A list becomes one line per entry.
 */
export function formatCellValue(value: RawCellValue): string {
	if (value === null || value === '') return EMPTY_CELL;
	if (typeof value === 'number') return numberFormat.format(value);
	if (Array.isArray(value)) return value.map(formatCellValue).join('\n');
	return cleanName(value);
}

/**
 * Names are sent as the organisers typed them, so they may carry a trailing
 * space or an HTML entity such as "&amp;". This returns the plain text.
 */
export function cleanName(storedName: string): string {
	return decodeHtmlEntities(storedName).trim();
}

const NAMED_ENTITIES: Record<string, string> = {
	amp: '&',
	lt: '<',
	gt: '>',
	quot: '"',
	apos: "'",
	nbsp: ' '
};

/** Replaces entities such as &amp; or &#233; with the character they stand for. */
export function decodeHtmlEntities(text: string): string {
	return text.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, (wholeEntity, body: string) => {
		if (body[0] === '#') {
			const isHexadecimal = body[1] === 'x' || body[1] === 'X';
			const codePoint = parseInt(body.slice(isHexadecimal ? 2 : 1), isHexadecimal ? 16 : 10);
			return Number.isFinite(codePoint) ? String.fromCodePoint(codePoint) : wholeEntity;
		}
		return NAMED_ENTITIES[body.toLowerCase()] ?? wholeEntity;
	});
}

/**
 * A position with the ordinal indicator: 1 → "1º".
 * Null (not ranked, or hidden by spoilers) → "–".
 */
export function formatPosition(position: number | null): string {
	return position === null ? EMPTY_CELL : `${position}º`;
}

function twoDigits(value: number): string {
	return String(value).padStart(2, '0');
}

/** A race clock: 6 452 000 ms → "01:47:32". */
export function formatRaceClock(elapsedMs: number): string {
	const totalSeconds = Math.max(0, Math.floor(elapsedMs / 1000));
	const hours = Math.floor(totalSeconds / 3600);
	const minutes = Math.floor((totalSeconds % 3600) / 60);
	return `${twoDigits(hours)}:${twoDigits(minutes)}:${twoDigits(totalSeconds % 60)}`;
}

/** A lap time: 112 318 ms → "1:52,318". Null (no lap yet) → "–". */
export function formatLapTime(lapMs: number | null): string {
	if (lapMs === null) return EMPTY_CELL;
	const minutes = Math.floor(lapMs / 60000);
	const seconds = Math.floor((lapMs % 60000) / 1000);
	const thousandths = String(Math.floor(lapMs % 1000)).padStart(3, '0');
	return `${minutes}:${twoDigits(seconds)},${thousandths}`;
}
