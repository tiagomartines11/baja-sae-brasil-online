/**
 * The countries of a phone, and how a number is written in each.
 *
 * It brings a library with it (libphonenumber-js, about 34 kB on the way to the
 * browser), so nothing imports this file directly: PhoneField.svelte asks for
 * it when a page has a phone to fill in.
 *
 * IT NEVER SAYS WHETHER A PHONE IS RIGHT. That is checkPhone (phone.ts), which
 * agrees with the server. This only writes the same digits in another way.
 */
import { AsYouType, getCountries, getCountryCallingCode, type CountryCode } from 'libphonenumber-js/min';
import metadata from 'libphonenumber-js/min/metadata';

export type { CountryCode };

export interface PhoneEntry {
	/** Null: a "+" and a code that no country has. */
	country: CountryCode | null;
	/** What is in the field: without the country's code, which is in the list beside it. */
	text: string;
	/** The whole phone, for checkPhone. Blank when nothing was typed. */
	value: string;
}

const names = new Intl.DisplayNames(['pt-BR'], { type: 'region' });

/** Brazil first, and the others by name. */
export const COUNTRIES: { code: CountryCode; label: string }[] = getCountries()
	.map((code) => ({ code, label: `${names.of(code) ?? code} (+${getCountryCallingCode(code)})` }))
	.sort((one, other) => Number(other.code === 'BR') - Number(one.code === 'BR') || one.label.localeCompare(other.label, 'pt-BR'));

const digitsOf = (text: string): string => text.replace(/\D/g, '');
/** Letters and the like, or no digit at all. It stays as it was typed, and checkPhone says what is wrong. */
const hasMistake = (typed: string): boolean => /[^+\d\s().\-\u200B\u2010-\u2015]/.test(typed) || digitsOf(typed) === '';

/** What is typed with this country chosen. With a "+", the country is the one typed. */
export function entryOf(country: CountryCode | null, typed: string): PhoneEntry {
	const asTyped = { country, text: typed, value: typed };
	if (typed.trim().startsWith('+')) {
		const whole = entryOfWhole(typed);
		return whole.country === null ? asTyped : whole; // "+3" is no country yet
	}
	const digits = digitsOf(typed);
	if (typed.trim() === '') return { country: country ?? 'BR', text: '', value: '' };
	if (country === null || hasMistake(typed)) return asTyped;

	const typing = new AsYouType(country);
	const national = typing.input(digits);
	// Brazil's is read by our own check, which knows (019) and 55 too.
	if (country === 'BR') return { country, text: national, value: national };
	const code = getCountryCallingCode(country);
	// Without the 0 (or 8, or 1) that some countries put before a number at home.
	const value = typing.getNumberValue() ?? `+${code}${digits}`;
	const hasTrunk = value !== `+${code}${digits}`;
	return { country, text: hasTrunk ? national : withoutCode(value, code), value };
}

/** A phone with its country: from the server, pasted, or filled in by the browser. */
function entryOfWhole(whole: string): PhoneEntry {
	const asIs = { country: null, text: whole, value: whole };
	if (hasMistake(whole)) return asIs;
	const typing = new AsYouType();
	typing.input(`+${digitsOf(whole)}`);
	const code = typing.getCallingCode();
	const country = code === undefined ? undefined : (typing.getCountry() ?? metadata.country_calling_codes[code]?.[0]);
	if (code === undefined || country === undefined) return asIs;
	return entryOf(country, digitsOf(whole).slice(code.length));
}

/** What to show for a value that was not typed here. */
export function entryOfValue(value: string): PhoneEntry {
	return value.trim().startsWith('+') ? entryOfWhole(value) : { country: 'BR', text: value, value };
}

/** "+351912345678" to "912 345 678". */
const withoutCode = (value: string, code: string): string => new AsYouType().input(value).slice(code.length + 1).trim();

/**
 * One key later. Taking away a ")" or a space takes the digit before it too:
 * otherwise it would come back at once, and nothing could be deleted.
 */
export function entryAfter(before: PhoneEntry, typed: string): PhoneEntry {
	const isDeletingMark = typed.length < before.text.length && before.text.startsWith(typed) && digitsOf(typed) === digitsOf(before.text);
	return entryOf(before.country, isDeletingMark ? typed.replace(/\d\D*$/, '') : typed);
}
