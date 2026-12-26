/* Tests for themePreference.ts: which colour theme is painted. */
import { describe, expect, it } from 'vitest';
import { preferenceFrom, themeToApply } from './themePreference';

describe('preferenceFrom (what the visitor chose on an earlier visit)', () => {
	it('is the site\'s default for somebody who never chose', () => {
		// Fórmula's logo has a white box around it, which shows on a dark bar,
		// so its site opens in the light theme until there is a white logo.
		expect(preferenceFrom(null, 'light')).toBe('light');
		expect(preferenceFrom(null, 'system')).toBe('system');
	});

	it('is the visitor\'s own choice when there is one, whatever the site prefers', () => {
		expect(preferenceFrom('dark', 'light')).toBe('dark');
		// "Sistema" is a choice too, on a site whose default is not that.
		expect(preferenceFrom('system', 'light')).toBe('system');
	});

	it('ignores a stored text it does not know', () => {
		expect(preferenceFrom('purple', 'light')).toBe('light');
	});
});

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
