import { right, wrong, type Checked } from './checked.ts';

/** Nobody graduated longer ago than this, nor expects to later than that. */
const YEARS_BEFORE = 80;
const YEARS_AFTER = 10;
const FIRST_EVENT = 1990;

const TOO_OLD = wrong('Confira o ano: ele está muito no passado.');

/** The year typed, or what is wrong with it. */
function readYear(typed: string): number | Checked {
	const text = typed.trim();
	if (text === '') return wrong('Escreva o ano.');
	return /^\d{4}$/.test(text) ? Number(text) : wrong('Escreva o ano com 4 números, como 2024.');
}

/**
 * The year a course ended, or is expected to end.
 *
 * @param isFinished whether the person said that the course is finished
 * @param thisYear given by tests, so that they do not fail next year
 */
export function checkGraduationYear(typed: string, isFinished: boolean, thisYear = new Date().getFullYear()): Checked {
	const year = readYear(typed);
	if (typeof year !== 'number') return year;
	if (year < thisYear - YEARS_BEFORE) return TOO_OLD;
	if (isFinished && year > thisYear) return wrong('Este ano ainda não chegou. Se você não concluiu, marque isso.');
	if (!isFinished && year < thisYear) return wrong('Este ano já passou. Se você já concluiu, marque isso.');
	if (!isFinished && year > thisYear + YEARS_AFTER) return wrong('Confira o ano: ele está muito no futuro.');
	return right(String(year));
}

/** The year of an event somebody took part in. */
export function checkEventYear(typed: string, thisYear = new Date().getFullYear()): Checked {
	const year = readYear(typed);
	if (typeof year !== 'number') return year;
	if (year > thisYear) return wrong('Este ano ainda não chegou.');
	return year < FIRST_EVENT ? TOO_OLD : right(String(year));
}
