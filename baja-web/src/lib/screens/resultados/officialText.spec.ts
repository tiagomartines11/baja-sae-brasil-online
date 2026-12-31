import { describe, expect, it } from 'vitest';
import { officialText } from './officialText';

describe('officialText', () => {
	it('says only that it is official when nothing was corrected', () => {
		expect(officialText(null)).toBe('Resultado oficial');
		expect(officialText(undefined)).toBe('Resultado oficial'); // an answer from before the field
		expect(officialText({ version: 2, saved_at_ms: 1_800_000_000_000, corrected_at_ms: null })).toBe('Resultado oficial');
	});

	it("says the day of the correction, in Brasília's time", () => {
		const at = Date.UTC(2027, 3, 6, 1, 30); // still 5 April there
		expect(officialText({ version: 2, saved_at_ms: at, corrected_at_ms: at })).toBe('Resultado oficial, corrigido em 05/04/2027');
	});
});
