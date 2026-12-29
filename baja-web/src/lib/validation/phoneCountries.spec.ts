/*
 * Tests for the phone field: choosing the country, and the number that gets
 * its marks while somebody types.
 *
 * WHAT COULD GO WRONG. Two programs read the same phone: a library writes it
 * nicely, and our own check (here and on the server) says whether it is right.
 * If the library changed a digit, or wrote a mark that our check does not
 * know, somebody would see a perfect number and be refused.
 *
 * How to read them: "19999999999" is typed one key at a time, as a person does.
 * The numbers are the library's own examples, or invented.
 */
import examples from 'libphonenumber-js/mobile/examples';
import { getCountryCallingCode } from 'libphonenumber-js/min';
import { describe, expect, it } from 'vitest';
import { checkPhone } from './phone';
import { COUNTRIES, entryAfter, entryOf, entryOfValue, type CountryCode, type PhoneEntry } from './phoneCountries';

const blank = (country: CountryCode): PhoneEntry => ({ country, text: '', value: '' });
/** One key at a time, each on top of what the field shows by then. */
const type = (keys: string, start: PhoneEntry = blank('BR')): PhoneEntry => [...keys].reduce((entry, key) => entryAfter(entry, entry.text + key), start);
const backspace = (entry: PhoneEntry): PhoneEntry => entryAfter(entry, entry.text.slice(0, -1));

describe('the list of countries', () => {
	it('has Brazil first, and the others by name, in Portuguese', () => {
		expect(COUNTRIES[0]).toEqual({ code: 'BR', label: 'Brasil (+55)' });
		expect(COUNTRIES[1].label).toMatch(/^Afeganistão/);
		expect(COUNTRIES.map(({ label }) => label)).toContain('Alemanha (+49)');
		expect(COUNTRIES.length).toBeGreaterThan(200);
	});
});

describe('a Brazilian number', () => {
	it('gets its marks while it is typed', () => {
		expect(type('199').text).toBe('(19) 9');
		expect(type('19999999999')).toEqual({ country: 'BR', text: '(19) 99999-9999', value: '(19) 99999-9999' });
	});
	it('can be deleted, marks and all', () => {
		// "(19)" without its last character is "(19", the same digits: with its
		// marks back it would be "(19)" again, for ever.
		let entry = type('199');
		for (const text of ['(19)', '1', '']) expect((entry = backspace(entry)).text).toBe(text);
	});
	it('may have the 0 or the country before it, as people write them', () => {
		for (const typed of ['019999999999', '5519999999999']) expect(checkPhone(type(typed).value).stored).toBe('+5519999999999');
	});
	it('with a letter in it stays as typed, and the check says why', () => {
		const entry = entryOf('BR', '19 9999O-9999');
		expect(entry.text).toBe('19 9999O-9999');
		expect(checkPhone(entry.value).error).toBe('O telefone só tem números. Confira o que você digitou.');
	});
});

describe('another country', () => {
	it('shows the number without the code, which the list has', () => {
		expect(type('912345678', blank('PT'))).toEqual({ country: 'PT', text: '912 345 678', value: '+351912345678' });
		expect(entryOfValue('+351912345678')).toEqual({ country: 'PT', text: '912 345 678', value: '+351912345678' });
	});
	it('drops the 0 that is only for calls inside the country', () => {
		// 07911... is how somebody in the United Kingdom knows their own number.
		// With +44 before it, that 0 makes a number that does not exist.
		const entry = type('07400123456', blank('GB'));
		expect(entry.text).toBe('07400 123456');
		expect(entry.value).toBe('+447400123456');
	});
	it('is chosen by itself when the number is pasted, or typed, with a "+"', () => {
		expect(entryOf('BR', '+351 912-345-678')).toMatchObject({ country: 'PT', text: '912 345 678' });
		expect(type('+351912345678')).toMatchObject({ country: 'PT', text: '912 345 678' });
		expect(entryOf('PT', '+55 19 99999-9999')).toMatchObject({ country: 'BR', text: '(19) 99999-9999' });
	});
	it('keeps the digits when they notice only later that the country is another', () => {
		expect(entryOf('PT', type('912345678').text).value).toBe('+351912345678');
	});
	it('that no country has is shown whole', () => {
		expect(entryOfValue('+999123456789')).toEqual({ country: null, text: '+999123456789', value: '+999123456789' });
		// Emptied, the field starts again in Brazil.
		expect(entryOf(null, '')).toEqual(blank('BR'));
	});
});

describe('what the field shows and what our check says', () => {
	// Every country, with a number that exists there: typed key by key, stored,
	// opened again.
	// Tokelau and Tristan da Cunha have 7 digits with the country's code, and the
	// server wants 8 at least: about 2,000 people live there, all told.
	const TOO_SHORT = ['TK', 'TA'];
	const known = COUNTRIES.filter(({ code }) => code !== 'BR' && !TOO_SHORT.includes(code) && examples[code] !== undefined);

	it.each(known)('$label', ({ code }) => {
		const stored = `+${getCountryCallingCode(code)}${examples[code]}`;
		const entry = type(examples[code], blank(code));
		expect(entry.country).toBe(code);
		expect(checkPhone(entry.value)).toMatchObject({ stored, error: null });
		// Only marks that the server knows too: a new one would be "O telefone só tem números".
		expect(entry.text).toMatch(/^[\d ().-]+$/);

		const again = entryOfValue(stored);
		expect(again.value).toBe(stored);
		expect(again.text.replace(/\D/g, '')).toBe(examples[code]);
	});
});
