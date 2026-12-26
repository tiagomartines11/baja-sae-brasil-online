import { blank, right, tidy, wrong, type Checked } from './checked.ts';

/** Written in small letters in the middle of a name: "Ana Maria dos Santos e Silva". */
const SMALL_WORDS = new Set(['da', 'das', 'de', 'do', 'dos', 'e', 'di', 'del', 'von', 'van']);

/** The full name, as in a document. */
export function checkPersonName(typed: string): Checked {
	const text = tidy(typed);
	if (text === '') return blank;
	if (/\d/.test(text)) return wrong('O nome não pode ter números.');
	if (!/^[\p{L}\p{M}'’.\- ]+$/u.test(text)) return wrong('O nome só pode ter letras.');
	if (!text.includes(' ')) return wrong('Escreva o nome completo, com sobrenome.');
	const isOneCase = text === text.toUpperCase() || text === text.toLowerCase();
	return right(text, text, isOneCase ? withCapitals(text) : null);
}

function withCapitals(name: string): string {
	return name
		.toLowerCase()
		.split(' ')
		.map((word, index) => (index > 0 && SMALL_WORDS.has(word) ? word : word.replace(/(^|['’-])(\p{L})/gu, (_all, before: string, letter: string) => before + letter.toUpperCase())))
		.join(' ');
}
