import { blank, right, wrong, type Checked } from './checked.ts';

const OLDEST = 1940;
/** A course being taken now ends within this many years. */
const LONGEST_COURSE = 10;

/**
 * The year a course ended, or is expected to end.
 *
 * @param isFinished whether the person said that the course is finished
 * @param thisYear given by tests, so that they do not fail next year
 */
export function checkGraduationYear(typed: string, isFinished: boolean, thisYear = new Date().getFullYear()): Checked {
	const text = typed.trim();
	if (text === '') return blank;
	if (!/^\d{4}$/.test(text)) return wrong('Escreva o ano com 4 números.');
	const year = Number(text);
	if (year < OLDEST) return wrong('Confira o ano.');
	if (isFinished && year > thisYear) return wrong('Este ano ainda não chegou. Se o curso não terminou, marque "Ainda não".');
	if (!isFinished && year < thisYear) return wrong('Este ano já passou. Se o curso terminou, marque "Sim".');
	if (!isFinished && year > thisYear + LONGEST_COURSE) return wrong('Confira o ano.');
	return right(text);
}
