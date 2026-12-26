/**
 * The visitor's choice of colour theme.
 *
 * Three choices: follow the device ("system"), always dark, always light.
 * The choice is kept in the browser's localStorage, never in a cookie, so
 * every visitor receives the same page from the cache.
 *
 * NOTE: src/app.html has a few lines that do the same thing before the page
 * first paints (so there is no flash of the wrong theme). Keep the storage
 * key and the rule in sync with it.
 */
export type ThemePreference = 'system' | 'dark' | 'light';
export type AppliedTheme = 'dark' | 'light';

export const THEME_STORAGE_KEY = 'baja-theme';

/** Which theme to paint for a preference. With no device preference, dark. */
export function themeToApply(preference: ThemePreference, deviceWantsLight: boolean): AppliedTheme {
	if (preference === 'system') return deviceWantsLight ? 'light' : 'dark';
	return preference;
}

export function readStoredPreference(): ThemePreference {
	try {
		const stored = localStorage.getItem(THEME_STORAGE_KEY);
		if (stored === 'dark' || stored === 'light') return stored;
	} catch {
		// Storage can be blocked (private mode, strict settings). Fall through.
	}
	return 'system';
}

export function storeAndApplyPreference(preference: ThemePreference): void {
	try {
		if (preference === 'system') localStorage.removeItem(THEME_STORAGE_KEY);
		else localStorage.setItem(THEME_STORAGE_KEY, preference);
	} catch {
		// The choice still applies to this visit; it just will not be remembered.
	}
	const deviceWantsLight = window.matchMedia('(prefers-color-scheme: light)').matches;
	document.documentElement.dataset.theme = themeToApply(preference, deviceWantsLight);
}
