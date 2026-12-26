import { right, tidy, wrong, type Checked } from './checked.ts';

/** Written in small letters inside a name: "Ana Maria dos Santos e Silva". The server's list is Nome::CONNECTIVES. */
const SMALL_WORDS = new Set(['da', 'das', 'de', 'do', 'dos', 'e']);
const LONGEST = 200;

/** The full name, as in a document. */
export function checkPersonName(typed: string): Checked {
	const name = tidy(typed);
	if (name === '') return wrong('Escreva o seu nome completo.');
	if (/\d/.test(name)) return wrong('O nome não pode ter números.');
	if (!/^[\p{L}\p{M}\s.'‘’-]+$/u.test(name)) return wrong('O nome só pode ter letras. Confira se há algum símbolo.');
	if (!/\p{L}.*\s.*\p{L}/u.test(name)) return wrong('Falta o sobrenome.');
	if ([...name].length > LONGEST) return wrong(`O nome pode ter até ${LONGEST} letras.`);

	// "ANA paula" is somebody's choice or mistake, and not one to guess at.
	const isOneCase = name === name.toUpperCase() || name === name.toLowerCase();
	const better = isOneCase ? withCapitals(name) : name;
	return right(name, name, better === name ? null : better);
}

const withCapitals = (name: string): string => name.split(' ').map(capitalize).join(' ');

function capitalize(word: string, index: number): string {
	const small = word.toLowerCase();
	if (index > 0 && SMALL_WORDS.has(small)) return small;
	// "III", at the end of a name, is already right.
	if (/^[IVXLCDM]+$/.test(word) && word !== 'I') return word;
	return small.replace(/(^|['‘’-])(\p{L})/gu, (_all, before: string, letter: string) => before + letter.toUpperCase());
}
