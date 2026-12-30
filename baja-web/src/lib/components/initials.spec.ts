/**
 * The letters shown in the place of a photo. HR reads lists of 160 people, many
 * without a photo: the letters have to be the ones somebody would expect.
 */
import { describe, expect, it } from 'vitest';
import { initialsOf } from './initials.ts';

describe('initialsOf', () => {
	it.each([
		// The first name and the last one, whatever is between them.
		['Ana Teste', 'AT'],
		['Ana Maria dos Santos', 'AS'],
		// Typed all in small letters: still capitals in the box.
		['bruno teste', 'BT'],
		// With an accent, the letter keeps it.
		['Érica de Ávila', 'ÉÁ'],
		// Only one name: one letter, and not the same one twice.
		['Duda', 'D'],
		// What is not a word, such as a dash or a number, is no initial.
		['Caio - 2', 'C'],
		// Nothing to show is an empty box, and never an error.
		['  ', '']
	])('%s is "%s"', (name, letters) => {
		expect(initialsOf(name)).toBe(letters);
	});
});
