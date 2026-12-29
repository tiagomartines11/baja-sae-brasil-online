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
			/** The activity whose attendance HR has open (AttendanceScreen.svelte). 0: all of them. */
			attendance?: number;
		}
		/** What a page's own +page.ts says about it. */
		interface PageData {
			/**
			 * True for a page that is of no use without a login. When it opens
			 * and nobody is logged in, but the person once ticked "Lembrar-me",
			 * the browser goes to the forum and comes straight back, logged in.
			 * Not for public pages, which should open at once.
			 */
			mayLeaveToResume?: boolean;
		}
	}
}

export {};
