/* Tests for themePreference.ts: which colour theme is painted. */
import { describe, expect, it } from 'vitest';
import { themeToApply } from './themePreference';

describe('themeToApply', () => {
	it('follows the device when the visitor chose "Sistema"', () => {
		const deviceWantsLight = true;
		expect(themeToApply('system', deviceWantsLight)).toBe('light');
	});

	it('is dark when the visitor chose "Sistema" and the device has no light preference', () => {
		expect(themeToApply('system', false)).toBe('dark');
	});

	it('obeys an explicit choice whatever the device says', () => {
		expect(themeToApply('dark', true)).toBe('dark');
		expect(themeToApply('light', false)).toBe('light');
	});
});
