// See https://svelte.dev/docs/kit/types#app.d.ts
// for information about these interfaces
declare global {
	namespace App {
		/**
		 * Extra state kept with a browser-history entry (not in the address).
		 * See PickerSheet.svelte: an open menu sheet is "a step" in the
		 * history, so the phone's back button closes it. The value says which
		 * sheet is open.
		 */
		interface PageState {
			openSheet?: 'event' | 'result';
		}
	}
}

export {};
