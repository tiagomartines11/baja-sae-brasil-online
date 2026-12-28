/*
 * The rules of the score form, in the browser.
 *
 * The first test goes through the list of cases PHP is tested with too
 * (EntryValidatorCasesTest.php explains why). The others are about what only
 * the browser has: commas, locked fields, and the blocks of a repeated group.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
	displayValue,
	formParts,
	formProblems,
	isChanged,
	isComplete,
	lockedFields,
	repetitionStates,
	toSent,
	toSentText,
	typedFromSent,
	typedFromStored,
	type Form,
	type ScoreField,
	type Sent
} from './scoreForm.ts';

const fixture = (name: string) => JSON.parse(readFileSync(new URL(`../../../../../baja-php/tests/fixtures/${name}`, import.meta.url), 'utf8'));
const cases: { why: string; values: Sent; wrong: string[] }[] = fixture('score-form-cases.json').cases;
const forms: Form[] = fixture('score-form-fields.json');

/** A field as the API gives it; a test says only what matters to it. */
function field(code: string, more: Partial<ScoreField> = {}): ScoreField {
	return { code, name: code, type: 'number', options: [], multiple: false, negative: false, precision: 0, pass: '1', xor: null, counted: false, repetition: null, ...more };
}
function form(fields: ScoreField[], kind: Form['kind'] = 'normal'): Form {
	return { kind, fields, passes: ['1', '2', '3'] };
}

describe('the cases shared with the server', () => {
	it.each(cases.map((one, index) => ({ ...one, form: forms[index] })))('$why', ({ form, values, wrong }) => {
		expect(Object.keys(formProblems(form, values)).sort()).toEqual(wrong);
	});
});

describe('what the judge types becomes what the server reads', () => {
	const time = field('T', { precision: 2 });
	it.each([
		['4,35', '4.35'], // the comma of a Brazilian keypad
		['4.35', '4.35'],
		[' 12 ', '12'],
		['12,', '12'], // about to type decimals, and there were none
		['−1,5', '-1.5'], // some keypads write a longer minus sign
		['', '']
	])('"%s" is sent as "%s"', (typed, sent) => expect(toSentText(time, typed)).toBe(sent));

	it('several options go in the order of the list, and none is not sent at all', () => {
		// Sent as "", an empty list would count as a change on the server.
		const items = field('I', { type: 'enum', multiple: true, options: ['A', 'B', 'C'].map((value) => ({ label: value, value })) });
		expect(toSent(form([items]), { I: 'C,A' })).toEqual({ I: ['A', 'C'] });
		expect(toSent(form([items]), { I: '' })).toEqual({});
	});

	it('the lap counting fields are never sent', () => {
		expect(toSent(form([field('VOLTAS', { counted: true }), field('P')], 'laps'), { VOLTAS: '3', P: '1' })).toEqual({ P: '1' });
	});

	it('what was sent can be shown again as it was typed', () => {
		const one = form([time, field('H', { type: 'time' })]);
		const typed = { T: '4,35', H: '10:30' };
		expect(typedFromSent(one, toSent(one, typed))).toEqual(typed);
	});

	it('retyping the same number is not a change', () => {
		const one = form([time]);
		const shown = typedFromStored(one, { T: '4.35' });
		expect(shown).toEqual({ T: '4,35' });
		expect(isChanged(one, { T: ' 4.35' }, shown)).toBe(false);
		expect(isChanged(one, { T: '4,36' }, shown)).toBe(true);
	});
});

it('a stored value is shown as people read it', () => {
	const grade = field('N', { type: 'enum', options: [{ label: 'Bom', value: '10' }] });
	expect(displayValue(grade, '10')).toBe('Bom');
	expect(displayValue(grade, '7')).toBe('7'); // an option that no longer exists is still shown
	expect(displayValue(field('T'), '4.35')).toBe('4,35');
	expect(displayValue(field('T'), undefined)).toBe('');
});

describe('locked fields', () => {
	const xor = form([field('T', { xor: 'A', name: 'Tempo' }), field('D', { xor: 'A' })]);
	it('filling one of a pair locks the other, and says which', () => {
		expect(lockedFields(xor, { T: '1' })).toEqual({ D: 'Travado: "Tempo" está preenchido.' });
		expect(lockedFields(xor, {})).toEqual({});
	});

	it('a field with a value is never locked: it could not be corrected', () => {
		const passes = form([field('A'), field('B', { pass: '2' }), field('C', { pass: '2' })]);
		expect(Object.keys(lockedFields(passes, { B: '5' }))).toEqual(['C']);
	});
});

describe('a repeated group', () => {
	const place = (number: number) => ({ group: 1, number, total: 3, title: `Tentativa ${number}` });
	const tries = form([
		field('X'),
		...[1, 2, 3].flatMap((number) => [
			field(`T_${number}`, { repetition: place(number), pass: '3' }),
			field(`C_${number}`, { repetition: place(number), pass: '3' })
		])
	]);

	it('says the state of each try: a try waits for the one before it', () => {
		expect(repetitionStates(tries, { T_1: '1', C_1: '0', T_2: '1' }, 1)).toEqual(['complete', 'partial', 'locked']);
		expect(repetitionStates(tries, {}, 1)).toEqual(['empty', 'locked', 'locked']);
	});

	it('is drawn as one block, in its place', () => {
		const parts = formParts(tries);
		expect(parts.map((part) => part.kind)).toEqual(['field', 'group']);
		expect(parts[1].kind === 'group' && parts[1].repetitions.map((fields) => fields.map((one) => one.code))).toEqual([
			['T_1', 'C_1'],
			['T_2', 'C_2'],
			['T_3', 'C_3']
		]);
	});
});

it('a car is complete when nothing is missing, counting the locked half of a pair as filled', () => {
	const pair = form([field('T', { xor: 'A' }), field('D', { xor: 'A' }), field('P', { pass: '2' })]);
	expect(isComplete(pair, { T: '1', P: '0' })).toBe(true);
	expect(isComplete(pair, { T: '1' })).toBe(false);
});
