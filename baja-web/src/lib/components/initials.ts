/** Written in small letters inside a name. They say nothing about whose name it is. */
const SMALL_WORDS = new Set(['da', 'das', 'de', 'do', 'dos', 'e']);

/** "Ana Maria dos Santos" is "AS": the first name and the last one. For the box of somebody without a photo. */
export function initialsOf(name: string): string {
	const words = name.split(/\s+/).filter((word) => /^\p{L}/u.test(word) && !SMALL_WORDS.has(word.toLowerCase()));
	const chosen = words.length > 1 ? [words[0], words[words.length - 1]] : words;
	// [...word]: a letter may take two places in a text, and half of one is not a letter.
	return chosen.map((word) => [...word][0].toUpperCase()).join('');
}
